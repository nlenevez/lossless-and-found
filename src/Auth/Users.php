<?php
declare(strict_types=1);

namespace Laf\Auth;

use Laf\Audit;
use Laf\Crypto;
use Laf\Db;
use Laf\Net;
use Laf\Scan\Alerts;

/** Accounts: Argon2id passwords, lockouts, TOTP enrolment, app passwords. */
final class Users
{
    public const MIN_PASSWORD = 12;
    private const FAIL_WINDOW_S = 600;
    private const FAIL_LIMIT_USER_IP = 10;
    private const FAIL_LIMIT_IP = 30;
    /** From anywhere, so guessing from many addresses is limited too. */
    private const FAIL_LIMIT_USER = 50;
    private const LOCK_S = 900;
    /** The name API-key failures are recorded under; it is nobody's account. */
    public const API_KEY_NAME = 'apikey';

    public static function hash(string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID, ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 1]);
    }

    public static function create(string $username, string $password, string $role = 'user'): int
    {
        if (!preg_match('/^[a-z0-9._-]{2,64}$/i', $username)) {
            throw new \InvalidArgumentException('username: 2-64 of letters, digits, . _ -');
        }
        if (mb_strlen($password) < self::MIN_PASSWORD) {
            throw new \InvalidArgumentException('password must be at least ' . self::MIN_PASSWORD . ' characters');
        }
        $id = Db::insert('INSERT INTO user (username, password_hash, role, can_playlist, created_at) VALUES (?, ?, ?, 1, ?)',
            [$username, self::hash($password), $role, Db::now()]);
        // Main libraries only; additional libraries are granted per user (Settings > Users).
        $all = array_column(Db::all("SELECT id FROM music_folder WHERE kind = 'main'"), 'id');
        foreach ($all as $mf) {
            Db::run('INSERT IGNORE INTO user_folder (user_id, music_folder_id) VALUES (?, ?)', [$id, $mf]);
        }
        Audit::log('user_created', $id, ['username' => $username, 'role' => $role]);
        return $id;
    }

    /** Is this username/IP currently locked out? */
    public static function lockedOut(string $username): bool
    {
        $since = gmdate('Y-m-d H:i:s', time() - max(self::FAIL_WINDOW_S, self::LOCK_S));
        // IPv6 clients are counted per /64, so rotating addresses inside a prefix doesn't reset the count.
        $ip = Net::clientNet();
        $name = self::accountName($username);
        $userIp = (int) Db::value('SELECT COUNT(*) FROM login_failure WHERE username = ? AND ip = ? AND at > ?', [$name, $ip, $since]);
        $ipAll = (int) Db::value('SELECT COUNT(*) FROM login_failure WHERE ip = ? AND at > ?', [$ip, $since]);
        if ($userIp >= self::FAIL_LIMIT_USER_IP || $ipAll >= self::FAIL_LIMIT_IP) {
            return true;
        }
        $user = $name === self::API_KEY_NAME ? 0 : (int) Db::value('SELECT COUNT(*) FROM login_failure WHERE username = ? AND at > ?', [$name, $since]);
        return $user >= self::FAIL_LIMIT_USER && !self::knownAddress($name, $ip);
    }

    /** One spelling per account: MySQL finds the user whatever the case or accents, so failures must count together. */
    private static function accountName(string $username): string
    {
        return mb_strtolower((string) (Db::value('SELECT username FROM user WHERE username = ?', [$username]) ?? mb_substr($username, 0, 64)));
    }

    /** Is the user signed in from here already? Then a stranger's guessing elsewhere mustn't lock them out. */
    private static function knownAddress(string $username, string $net): bool
    {
        $ips = array_column(Db::all('SELECT s.ip FROM session s JOIN user u ON u.id = s.user_id WHERE u.username = ? AND s.revoked_at IS NULL AND s.expires_at > UTC_TIMESTAMP()
                                     UNION SELECT a.last_used_ip FROM app_password a JOIN user u ON u.id = a.user_id WHERE u.username = ? AND a.revoked_at IS NULL AND a.last_used_ip IS NOT NULL',
            [$username, $username]), 'ip');
        return in_array($net, array_map(Net::net(...), $ips), true);
    }

    public static function recordFailure(string $username, string $why): void
    {
        Db::run('INSERT INTO login_failure (username, ip, at) VALUES (?, ?, ?)', [self::accountName($username), Net::clientNet(), Db::now()]);
        Audit::log('login_failed', null, ['username' => mb_substr($username, 0, 64), 'why' => $why]);
        if (self::lockedOut($username)) {
            Alerts::record('Login lockout', "Too many failed logins for '" . mb_substr($username, 0, 64) . "' from " . Net::clientIp() . '. Locked for 15 minutes.', 'lockout');
        }
    }

    /** Check username + password. Constant-ish time whether or not the user exists. */
    public static function checkPassword(string $username, string $password): ?array
    {
        $u = Db::one('SELECT * FROM user WHERE username = ? AND disabled_at IS NULL', [$username]);
        static $dummy = null;
        $dummy ??= self::hash(random_bytes(16));   // same cost as a real check, so absent users aren't faster
        $hash = $u['password_hash'] ?? $dummy;
        $ok = password_verify($password, $hash);
        if (!$u || !$ok) {
            return null;
        }
        if (password_needs_rehash($u['password_hash'], PASSWORD_ARGON2ID, ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 1])) {
            Db::run('UPDATE user SET password_hash = ? WHERE id = ?', [self::hash($password), $u['id']]);
        }
        return $u;
    }

    /** Verify a TOTP code for a user, rejecting replays. */
    public static function checkTotp(array $user, string $code): bool
    {
        if (!$user['totp_enabled'] || $user['totp_secret_enc'] === null) {
            return false;
        }
        $secret = Crypto::decrypt((string) $user['totp_secret_enc']);
        if ($secret === null) {
            return false;
        }
        $last = Db::value('SELECT totp_last_step FROM user WHERE id = ?', [$user['id']]);
        $step = Totp::verify($secret, $code, $last === null ? null : (int) $last);
        if ($step === null) {
            return false;
        }
        Db::run('UPDATE user SET totp_last_step = ? WHERE id = ?', [$step, $user['id']]);
        return true;
    }

    /** Start TOTP enrolment or rotation: the new secret is PENDING; 2FA (if on) stays on with the old one. */
    public static function beginTotp(int $userId): string
    {
        $secret = Totp::newSecret();
        Db::run('UPDATE user SET totp_pending_enc = ? WHERE id = ?', [Crypto::encrypt($secret), $userId]);
        return $secret;
    }

    /** The secret being set up, if any. */
    public static function pendingTotp(int $userId): ?string
    {
        $enc = Db::value('SELECT totp_pending_enc FROM user WHERE id = ?', [$userId]);
        return $enc === null ? null : Crypto::decrypt((string) $enc);
    }

    /** Confirm the pending secret with a code from the new authenticator; only then does it replace the old one. */
    public static function confirmTotp(int $userId, string $code): bool
    {
        $secret = self::pendingTotp($userId);
        if ($secret === null || ($step = Totp::verify($secret, $code)) === null) {
            return false;
        }
        Db::run('UPDATE user SET totp_secret_enc = totp_pending_enc, totp_pending_enc = NULL, totp_enabled = 1, totp_last_step = ? WHERE id = ?', [$step, $userId]);
        Audit::log('totp_enabled', $userId);
        return true;
    }

    /** Ten new one-time codes, replacing any earlier ones. Shown once; only keyed hashes are kept. @return list<string> */
    public static function newRecoveryCodes(int $userId): array
    {
        $codes = [];
        Db::tx(static function () use ($userId, &$codes): void {
            Db::run('DELETE FROM recovery_code WHERE user_id = ?', [$userId]);
            for ($i = 0; $i < 10; $i++) {
                $c = strtolower(Crypto::randomString(12));
                Db::run('INSERT INTO recovery_code (user_id, code_hash) VALUES (?, ?)', [$userId, self::recoveryHash($userId, $c)]);
                $codes[] = implode('-', str_split($c, 4));
            }
        });
        Audit::log('recovery_codes_created', $userId);
        return $codes;
    }

    public static function recoveryCodesLeft(int $userId): int
    {
        return (int) Db::value('SELECT COUNT(*) FROM recovery_code WHERE user_id = ? AND used_at IS NULL', [$userId]);
    }

    /** Spend a recovery code. Each works once, even if sent twice at the same moment. */
    public static function useRecoveryCode(array $user, string $code): bool
    {
        $code = strtolower(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
        if (!$user['totp_enabled'] || Db::run('UPDATE recovery_code SET used_at = ? WHERE user_id = ? AND code_hash = ? AND used_at IS NULL',
            [Db::now(), $user['id'], self::recoveryHash((int) $user['id'], $code)])->rowCount() !== 1) {
            return false;
        }
        Alerts::record('Recovery code used', "User '{$user['username']}' logged in with a recovery code from " . Net::clientIp() . '; ' . self::recoveryCodesLeft((int) $user['id']) . ' left.', 'recovery_code_used');
        return true;
    }

    private static function recoveryHash(int $userId, string $code): string
    {
        return Crypto::mac('recovery-code', "$userId:$code");
    }

    /** From the server only (bin/user-password.php): two-factor off, codes gone, signed out everywhere. */
    public static function resetTotp(int $userId): void
    {
        Db::run('UPDATE user SET totp_enabled = 0, totp_secret_enc = NULL, totp_pending_enc = NULL, totp_last_step = NULL WHERE id = ?', [$userId]);
        Db::run('DELETE FROM recovery_code WHERE user_id = ?', [$userId]);
        Session::revokeAllForUser($userId, false);
        Audit::log('totp_reset', $userId);
    }

    /** Every app password and API key: Subsonic apps and Sonos sign out. */
    public static function revokeAllApps(int $userId): void
    {
        Db::run('UPDATE app_password SET revoked_at = ? WHERE user_id = ? AND revoked_at IS NULL', [Db::now(), $userId]);
        Db::run('UPDATE api_key SET revoked_at = ? WHERE user_id = ? AND revoked_at IS NULL', [Db::now(), $userId]);
    }

    public static function setPassword(int $userId, string $password): void
    {
        if (mb_strlen($password) < self::MIN_PASSWORD) {
            throw new \InvalidArgumentException('password must be at least ' . self::MIN_PASSWORD . ' characters');
        }
        Db::run('UPDATE user SET password_hash = ?, must_change_password = 0 WHERE id = ?', [self::hash($password), $userId]);
        Audit::log('password_changed', $userId);
    }

    /**
     * A user changing their own password. Returns an error message, or null on success.
     * Other sessions are signed out; app passwords are revoked only if asked.
     */
    public static function changeOwnPassword(array $session, string $current, string $new, string $again, bool $revokeApps): ?string
    {
        $user = Db::one('SELECT * FROM user WHERE id = ?', [$session['user_id']]);
        if (!$user || self::lockedOut((string) $user['username'])) {
            return 'Too many attempts. Try again in 15 minutes.';
        }
        if (self::checkPassword((string) $user['username'], $current) === null) {
            self::recordFailure((string) $user['username'], 'password_change');
            return "Your current password didn't match.";
        }
        if ($new !== $again) {
            return "The new passwords don't match.";
        }
        if (mb_strlen($new) < self::MIN_PASSWORD) {
            return 'The new password must be at least ' . self::MIN_PASSWORD . ' characters.';
        }
        if (hash_equals($current, $new)) {
            return 'Choose a password different from the current one.';
        }
        if (stripos($new, (string) $user['username']) !== false) {
            return "The new password mustn't contain your username.";
        }
        self::setPassword((int) $user['id'], $new);
        Session::revokeAllForUser((int) $user['id'], true);
        if ($revokeApps) {
            self::revokeAllApps((int) $user['id']);
        }
        Alerts::record('Password changed', "User '{$user['username']}' changed their password from " . Net::clientIp() . ($revokeApps ? ' and revoked all app passwords' : '') . '. Other browser sessions were signed out.', 'password_changed_alert');
        return null;
    }

    /** Admin: a temporary password the user must change at next login. Signs the user out everywhere. */
    public static function adminTemporaryPassword(int $userId, int $byUserId, bool $revokeApps = false): string
    {
        $temp = Crypto::randomString(16);
        Db::run('UPDATE user SET password_hash = ?, must_change_password = 1 WHERE id = ?', [self::hash($temp), $userId]);
        Session::revokeAllForUser($userId, false);
        if ($revokeApps) {
            self::revokeAllApps($userId);
        }
        Audit::log('password_reset_by_admin', $byUserId, ['user' => $userId, 'app_passwords_revoked' => $revokeApps]);
        return $temp;
    }

    public static function adminCreate(string $username, string $role, int $byUserId): string
    {
        $temp = Crypto::randomString(16);
        $id = self::create($username, $temp, $role === 'admin' ? 'admin' : 'user');
        Db::run('UPDATE user SET must_change_password = 1 WHERE id = ?', [$id]);
        Audit::log('user_created_by_admin', $byUserId, ['user' => $id, 'role' => $role]);
        return $temp;
    }

    public static function adminSetFlag(int $userId, string $what, bool $on, int $byUserId): void
    {
        match ($what) {
            'must_change' => Db::run('UPDATE user SET must_change_password = ? WHERE id = ?', [$on ? 1 : 0, $userId]),
            'disabled' => Db::run('UPDATE user SET disabled_at = ? WHERE id = ?', [$on ? Db::now() : null, $userId]),
            'can_download' => Db::run('UPDATE user SET can_download = ? WHERE id = ?', [$on ? 1 : 0, $userId]),
            'can_share' => Db::run('UPDATE user SET can_share = ? WHERE id = ?', [$on ? 1 : 0, $userId]),
        };
        if ($what === 'disabled' && $on) {
            Session::revokeAllForUser($userId, false);
        }
        Audit::log("admin_{$what}_" . ($on ? 'on' : 'off'), $byUserId, ['user' => $userId]);
    }

    /** Admin: which libraries (music folders) a user may browse and play. */
    public static function adminSetLibraries(int $userId, array $musicFolderIds, int $byUserId): void
    {
        // Library ids in; every music folder of those libraries granted (one library may span several paths).
        $ids = \Laf\Libraries::expand($musicFolderIds);
        Db::tx(static function () use ($userId, $ids): void {
            // Not those of hidden libraries, which the page doesn't list.
            Db::run('DELETE uf FROM user_folder uf JOIN music_folder m ON m.id = uf.music_folder_id WHERE uf.user_id = ? AND m.enabled = 1', [$userId]);
            foreach ($ids as $mf) {
                Db::run('INSERT INTO user_folder (user_id, music_folder_id) VALUES (?, ?)', [$userId, $mf]);
            }
        });
        Audit::log('admin_libraries', $byUserId, ['user' => $userId, 'music_folders' => $ids]);
    }

    // App passwords: per-device credentials for Subsonic clients ---------------

    /** Create an app password; returns the plaintext (shown once). */
    public static function createAppPassword(int $userId, string $name, string $scope = 'stream'): string
    {
        $plain = Crypto::randomString(24);
        Db::insert('INSERT INTO app_password (user_id, name, secret_enc, scope, created_at) VALUES (?, ?, ?, ?, ?)',
            [$userId, mb_substr(trim($name) !== '' ? trim($name) : 'Device', 0, 100), Crypto::encrypt($plain), $scope, Db::now()]);
        // Alerts::record writes the audit row too.
        Alerts::record('New app password', "An app password named '$name' was created for user #$userId from " . Net::clientIp() . '.', 'app_password_created');
        return $plain;
    }

    public static function revokeAppPassword(int $userId, int $id): void
    {
        Db::run('UPDATE app_password SET revoked_at = ? WHERE id = ? AND user_id = ? AND revoked_at IS NULL', [Db::now(), $id, $userId]);
        Audit::log('app_password_revoked', $userId, ['id' => $id]);
    }
}
