<?php
declare(strict_types=1);

// Reset a user's password from the server.
//   php bin/user-password.php <username>              set a new password (prompted)
//   php bin/user-password.php <username> --temporary  generate a temporary one they must change at next login
//        add --revoke-apps to also revoke their app passwords (Subsonic apps, Sonos)
//   php bin/user-password.php <username> --reset-2fa      lost authenticator and recovery codes: two-factor off;
//                                                         an admin sets it up again at next login
//   php bin/user-password.php <username> --force-change   only require a change at next login

use Laf\Auth\Users;
use Laf\Auth\Session;
use Laf\Config;
use Laf\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
Config::load();
$name = $argv[1] ?? '';
$u = $name !== '' ? Db::one('SELECT id, username FROM user WHERE username = ?', [$name]) : null;
if (!$u) {
    fwrite(STDERR, "usage: php bin/user-password.php <username> [--temporary [--revoke-apps]|--reset-2fa|--force-change]\n");
    exit(1);
}
$id = (int) $u['id'];
if (in_array('--force-change', $argv, true)) {
    Users::adminSetFlag($id, 'must_change', true, 0);
    echo "$name must change their password at next login.\n";
    exit(0);
}
if (in_array('--reset-2fa', $argv, true)) {
    Users::resetTotp($id);
    echo "Two-factor is off for $name and they are signed out. Until it is set up again, the password alone logs in.\n";
    exit(0);
}
if (in_array('--temporary', $argv, true)) {
    echo "Temporary password for $name (must be changed at next login): " . Users::adminTemporaryPassword($id, 0, in_array('--revoke-apps', $argv, true)) . "\n";
    exit(0);
}
fwrite(STDERR, 'New password (min ' . Users::MIN_PASSWORD . ' chars): ');
$tty = posix_isatty(STDIN);
if ($tty) { shell_exec('stty -echo 2>/dev/null'); }
$pw = rtrim((string) fgets(STDIN), "\r\n");
if ($tty) { shell_exec('stty echo 2>/dev/null'); fwrite(STDERR, "\n"); }
try {
    Users::setPassword($id, $pw);
    Session::revokeAllForUser($id, false);
    echo "Password set for $name; their browser sessions were signed out.\n";
} catch (\InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
