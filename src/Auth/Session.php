<?php
declare(strict_types=1);

namespace Laf\Auth;

use Laf\Config;
use Laf\Db;
use Laf\Net;

/**
 * Long-lived, server-side, revocable device sessions: 90 days sliding; the cookie holds a random token, the DB only its
 * SHA-256. Sensitive actions need a TOTP check within the last 15 minutes.
 */
final class Session
{
    private static ?array $current = null;
    private static bool $loaded = false;

    public static function cookieName(): string
    {
        return Net::isHttps() ? '__Host-ts' : 'ts';
    }

    public static function start(int $userId, bool $totpVerified): void
    {
        $token = random_bytes(32);
        $days = (int) Config::get('sessions.lifetime_days', 90);
        $now = Db::now();
        Db::run('INSERT INTO session (id_hash, user_id, created_at, last_seen_at, expires_at, totp_at, ip, user_agent, label, csrf_token) VALUES (?,?,?,?,?,?,?,?,?,?)', [
            hash('sha256', $token, true), $userId, $now, $now, gmdate('Y-m-d H:i:s', time() + $days * 86400),
            $totpVerified ? $now : null, Net::clientIp(), Net::userAgent(), self::deviceLabel(Net::userAgent()), bin2hex(random_bytes(32)),
        ]);
        self::setCookie(sodium_bin2base64($token, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING), time() + $days * 86400);
        self::$loaded = false;
        self::$current = null;
        $_COOKIE[self::cookieName()] = sodium_bin2base64($token, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    /** @return array|null session row joined with user (id, username, role, …) */
    public static function current(): ?array
    {
        if (self::$loaded) {
            return self::$current;
        }
        self::$loaded = true;
        $raw = $_COOKIE[self::cookieName()] ?? '';
        if ($raw === '' || strlen($raw) > 100) {
            return null;
        }
        try {
            $token = sodium_base642bin($raw, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (\SodiumException) {
            return null;
        }
        $row = Db::one('SELECT s.id_hash, s.user_id, s.expires_at, s.totp_at, s.csrf_token, s.last_seen_at, u.username, u.role, u.totp_enabled, u.must_change_password, u.settings_json
                        FROM session s JOIN user u ON u.id = s.user_id
                        WHERE s.id_hash = ? AND s.revoked_at IS NULL AND s.expires_at > UTC_TIMESTAMP() AND u.disabled_at IS NULL',
            [hash('sha256', $token, true)]);
        if (!$row) {
            return null;
        }
        // Slide the expiry, at most once every 5 minutes.
        if (strtotime($row['last_seen_at'] . ' UTC') < time() - 300) {
            $days = (int) Config::get('sessions.lifetime_days', 90);
            Db::run('UPDATE session SET last_seen_at = ?, expires_at = ?, ip = ? WHERE id_hash = ?',
                [Db::now(), gmdate('Y-m-d H:i:s', time() + $days * 86400), Net::clientIp(), $row['id_hash']]);
            self::setCookie($raw, time() + $days * 86400);
        }
        return self::$current = $row;
    }

    /** Save the signed-in user's personal settings, so this request's own page already uses them. */
    public static function saveSettings(array $settings): void
    {
        $json = json_encode($settings);
        Db::run('UPDATE user SET settings_json = ? WHERE id = ?', [$json, self::current()['user_id']]);
        self::$current['settings_json'] = $json;
    }

    public static function csrf(): string
    {
        return (string) (self::current()['csrf_token'] ?? '');
    }

    public static function checkCsrf(?string $token): bool
    {
        $want = self::csrf();
        return $want !== '' && is_string($token) && hash_equals($want, $token);
    }

    /** True if the user passed TOTP recently enough for a sensitive action. */
    public static function recentTotp(): bool
    {
        $s = self::current();
        if (!$s) {
            return false;
        }
        // totp_at records the last re-authentication: a TOTP code, or the password for
        // users without 2FA (they used to skip it entirely).
        $mins = (int) Config::get('sessions.sensitive_recheck_minutes', 15);
        return $s['totp_at'] !== null && strtotime($s['totp_at'] . ' UTC') >= time() - $mins * 60;
    }

    /** An admin who hasn't set up two-factor yet: nothing else is allowed until they do. */
    public static function mustEnrol(array $s): bool
    {
        return $s['role'] === 'admin' && !$s['totp_enabled'];
    }

    public static function markTotp(): void
    {
        if ($s = self::current()) {
            Db::run('UPDATE session SET totp_at = ? WHERE id_hash = ?', [Db::now(), $s['id_hash']]);
            self::$loaded = false;
        }
    }

    public static function end(): void
    {
        if ($s = self::current()) {
            Db::run('UPDATE session SET revoked_at = ? WHERE id_hash = ?', [Db::now(), $s['id_hash']]);
        }
        self::setCookie('', time() - 3600);
        self::$current = null;
    }

    public static function revokeAllForUser(int $userId, bool $exceptCurrent): void
    {
        $keep = $exceptCurrent ? (self::current()['id_hash'] ?? '') : '';
        Db::run('UPDATE session SET revoked_at = ? WHERE user_id = ? AND revoked_at IS NULL AND id_hash <> ?', [Db::now(), $userId, $keep]);
    }

    private static function setCookie(string $value, int $expires): void
    {
        if (PHP_SAPI === 'cli' || headers_sent()) {
            return;
        }
        setcookie(self::cookieName(), $value, [
            'expires' => $expires, 'path' => '/', 'secure' => Net::isHttps(), 'httponly' => true, 'samesite' => 'Lax',
        ]);
    }

    private static function deviceLabel(string $ua): string
    {
        $os = match (true) {
            str_contains($ua, 'iPhone') => 'iPhone', str_contains($ua, 'iPad') => 'iPad', str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Mac OS X') => 'Mac', str_contains($ua, 'Windows') => 'Windows', str_contains($ua, 'Linux') => 'Linux', default => 'Unknown',
        };
        $br = match (true) {
            str_contains($ua, 'Edg/') => 'Edge', str_contains($ua, 'Firefox/') => 'Firefox', str_contains($ua, 'Chrome/') => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari', default => 'Browser',
        };
        return "$br on $os";
    }
}
