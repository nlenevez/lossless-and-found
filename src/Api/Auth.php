<?php
declare(strict_types=1);

namespace Laf\Api;

use Laf\Audit;
use Laf\Auth\Users;
use Laf\Crypto;
use Laf\Db;
use Laf\Net;

/**
 * Subsonic authentication: u+p (plain or enc:hex), u+t+s (t = md5(password+salt)),
 * or apiKey. The password is one of the user's app passwords, never the account
 * password. Same lockout as web logins.
 */
final class Auth
{
    /** Throttle for last_used_at writes: the player makes many requests per track. */
    private const TOUCH_EVERY_S = 60;

    /** @return array user row plus 'scope' (stream|stream_download) and 'client' */
    public static function authenticate(Request $req): array
    {
        $u = $req->get('u');
        $key = $req->get('apiKey');
        $client = mb_substr((string) $req->get('c', 'unknown'), 0, 100);
        if ($key !== null) {
            if ($u !== null || $req->has('p') || $req->has('t')) {
                throw new ApiError(ApiError::AUTH_CONFLICT, 'Multiple conflicting authentication mechanisms provided');
            }
            return self::apiKey($key, $client);
        }
        if ($u === null || $u === '') {
            throw new ApiError(ApiError::MISSING, 'Required parameter is missing: u');
        }
        $p = $req->get('p');
        $t = $req->get('t');
        $s = $req->get('s');
        if ($p === null && ($t === null || $s === null)) {
            throw new ApiError(ApiError::MISSING, 'Required parameter is missing: p, or t and s');
        }
        if ($p !== null && $t !== null) {
            throw new ApiError(ApiError::AUTH_CONFLICT, 'Multiple conflicting authentication mechanisms provided');
        }
        if (Users::lockedOut($u)) {
            throw new ApiError(ApiError::BAD_AUTH, 'Too many failed attempts; try again in 15 minutes');
        }
        if ($p !== null && str_starts_with($p, 'enc:')) {
            $hex = substr($p, 4);
            $p = ctype_xdigit($hex) && strlen($hex) % 2 === 0 ? (string) hex2bin($hex) : '';
        }
        $user = Db::one('SELECT * FROM user WHERE username = ? AND disabled_at IS NULL', [$u]);
        $match = self::matchAppPassword($user, $p, $t, $s);
        if (!$user || !$match) {
            Users::recordFailure($u, 'api');
            throw new ApiError(ApiError::BAD_AUTH, 'Wrong username or password');
        }
        self::touch('app_password', $match, (int) $user['id'], $client);
        return $user + ['scope' => $match['scope'], 'client' => $client];
    }

    /**
     * Username + plain app password (Sonos getSessionId). Same lockout as every other login.
     * @return ?array user row plus 'scope', 'client' and 'app_password_id'; null when wrong
     */
    public static function checkAppPassword(string $u, string $p, string $client): ?array
    {
        if ($u === '' || $p === '' || Users::lockedOut($u)) {
            return null;
        }
        $user = Db::one('SELECT * FROM user WHERE username = ? AND disabled_at IS NULL', [$u]);
        $match = self::matchAppPassword($user, $p, null, null);
        if (!$user || !$match) {
            Users::recordFailure($u, 'api');
            return null;
        }
        self::touch('app_password', $match, (int) $user['id'], $client);
        return $user + ['scope' => $match['scope'], 'client' => $client, 'app_password_id' => (int) $match['id']];
    }

    /**
     * A credential handed out earlier (a Sonos session): still valid only while its user is
     * enabled and its app password unrevoked, so revoking the app password signs Sonos out.
     */
    public static function byAppPasswordId(int $userId, int $appPasswordId, string $client): ?array
    {
        $user = Db::one('SELECT * FROM user WHERE id = ? AND disabled_at IS NULL', [$userId]);
        $ap = $user ? Db::one('SELECT id, scope, last_used_at, last_used_ip FROM app_password WHERE id = ? AND user_id = ? AND revoked_at IS NULL', [$appPasswordId, $userId]) : null;
        if (!$user || !$ap) {
            return null;
        }
        self::touch('app_password', $ap, $userId, $client);
        return $user + ['scope' => $ap['scope'], 'client' => $client, 'app_password_id' => (int) $ap['id']];
    }

    /** The user's unrevoked app password matching p (plain) or t+s (token). */
    private static function matchAppPassword(?array $user, ?string $p, ?string $t, ?string $s): ?array
    {
        $match = null;
        foreach ($user ? Db::all('SELECT id, secret_enc, scope, last_used_at, last_used_ip FROM app_password WHERE user_id = ? AND revoked_at IS NULL', [$user['id']]) : [] as $ap) {
            $plain = Crypto::decrypt((string) $ap['secret_enc']);
            if ($plain === null) {
                continue;
            }
            $ok = $p !== null ? hash_equals($plain, $p) : hash_equals(md5($plain . $s), strtolower((string) $t));
            if ($ok) {
                $match = $ap;
                break;
            }
        }
        return $match;
    }

    private static function apiKey(string $key, string $client): array
    {
        if (Users::lockedOut(Users::API_KEY_NAME)) {
            throw new ApiError(ApiError::BAD_API_KEY, 'Too many failed attempts; try again in 15 minutes');
        }
        $row = Db::one('SELECT k.id, k.scope, k.last_used_at, NULL AS last_used_ip, k.user_id FROM api_key k JOIN user u ON u.id = k.user_id
                        WHERE k.key_hash = ? AND k.revoked_at IS NULL AND u.disabled_at IS NULL', [hash('sha256', $key, true)]);
        if (!$row) {
            Users::recordFailure(Users::API_KEY_NAME, 'api_key');
            throw new ApiError(ApiError::BAD_API_KEY, 'Invalid API key');
        }
        $user = Db::one('SELECT * FROM user WHERE id = ?', [$row['user_id']]);
        self::touch('api_key', $row, (int) $user['id'], $client);
        return $user + ['scope' => $row['scope'], 'client' => $client];
    }

    private static function touch(string $table, array $cred, int $uid, string $client): void
    {
        $ip = Net::clientIp();
        // Sonos: the app (phone) and the speakers use the same credential from different
        // addresses, so a new-IP event would fire on every switch.
        $newIp = $table === 'app_password' && $client !== 'sonos' && $cred['last_used_ip'] !== $ip;
        $stale = $cred['last_used_at'] === null || strtotime($cred['last_used_at'] . ' UTC') < time() - self::TOUCH_EVERY_S;
        if (!$newIp && !$stale) {
            return;
        }
        if ($table === 'app_password') {
            Db::run('UPDATE app_password SET last_used_at = ?, last_used_ip = ? WHERE id = ?', [Db::now(), $ip, $cred['id']]);
        } else {
            Db::run('UPDATE api_key SET last_used_at = ? WHERE id = ?', [Db::now(), $cred['id']]);
        }
        if ($newIp) {
            Audit::log('app_password_new_ip', $uid, ['app_password' => (int) $cred['id'], 'client' => $client]);
        }
    }
}
