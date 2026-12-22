<?php
declare(strict_types=1);

// Create a user from the host. Admins need two-factor: set it up here, or at first login.
//   php bin/user-add.php <username> [--admin]
// The password is read from the terminal without echo (or from stdin when piped).

use Laf\Auth\Totp;
use Laf\Auth\Users;
use Laf\Config;
use Laf\Qr;

require dirname(__DIR__) . '/vendor/autoload.php';
Config::load();

$args = array_values(array_filter(array_slice($argv, 1), static fn ($a) => $a !== '--admin'));
$admin = in_array('--admin', $argv, true);
if (count($args) !== 1) {
    fwrite(STDERR, "usage: php bin/user-add.php <username> [--admin]\n");
    exit(1);
}
$username = $args[0];

$ask = static function (string $prompt): string {
    fwrite(STDERR, $prompt);
    $tty = posix_isatty(STDIN);
    if ($tty) {
        shell_exec('stty -echo 2>/dev/null');
    }
    $v = rtrim((string) fgets(STDIN), "\r\n");
    if ($tty) {
        shell_exec('stty echo 2>/dev/null');
        fwrite(STDERR, "\n");
    }
    return $v;
};

$p1 = $ask('Password (min ' . Users::MIN_PASSWORD . ' chars): ');
$p2 = posix_isatty(STDIN) ? $ask('Again: ') : $p1;
if ($p1 !== $p2) {
    fwrite(STDERR, "Passwords differ.\n");
    exit(1);
}
try {
    $id = Users::create($username, $p1, $admin ? 'admin' : 'user');
} catch (\Throwable $e) {
    fwrite(STDERR, 'Cannot create user: ' . $e->getMessage() . "\n");
    exit(1);
}
echo "Created user #$id '$username'" . ($admin ? ' (admin)' : '') . ".\n";

if ($admin) {
    $secret = Users::beginTotp($id);
    echo "\nAdmins need two-factor. Scan this with your authenticator app, or type in the secret:\n\n";
    echo Qr::terminal(Totp::uri($secret, $username)) . "\n";
    echo "  Secret: " . trim(chunk_split($secret, 4, ' ')) . "\n";
    echo "  URI:    " . Totp::uri($secret, $username) . "\n\n";
    for ($i = 0; $i < 3; $i++) {
        $code = $ask('Enter the 6-digit code from the app: ');
        if (Users::confirmTotp($id, $code)) {
            echo "Two-factor enabled.\n\nRecovery codes, shown only now. Each logs you in once if you lose your authenticator:\n\n  "
            . implode("\n  ", Users::newRecoveryCodes($id)) . "\n";
            exit(0);
        }
        fwrite(STDERR, "That code didn't match; try the next one.\n");
    }
    fwrite(STDERR, "Two-factor isn't set up yet. Log in with the password and Lossless and Found will ask for it.\n");
}
