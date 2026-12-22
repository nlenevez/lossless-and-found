<?php
declare(strict_types=1);

// Print the code for the setup page of a new install. Nothing to show once there is an account.
//   php bin/setup-code.php [--quiet]     --quiet: say nothing if it is set up already

use Laf\Config;
use Laf\Web\SetupPage;

require dirname(__DIR__) . '/vendor/autoload.php';
Config::load();

if (!SetupPage::needed()) {
    if (!in_array('--quiet', $argv, true)) {
        echo "Already set up. To add a user: php bin/user-add.php <username>\n";
    }
    exit;
}
$code = SetupPage::code();
echo "Set up your server at\n\n  " . rtrim((string) Config::get('base_url'), '/') . "/setup?code=$code\n\nSetup code: $code\n";
