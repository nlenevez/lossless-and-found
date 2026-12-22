<?php
declare(strict_types=1);

// Scan the music folders. Safe by design: a library that is unmounted or empty
// (preflight) makes the scan abort without changing anything. Otherwise files that
// are gone are marked missing (never deleted; un-marked when they come back).
//
//   php bin/scan.php                    incremental (cron, hourly)
//   php bin/scan.php --verify           re-stat every folder and file (weekly)
//   php bin/scan.php --dry-run          report what would change; write nothing
//   php bin/scan.php --rederive         also rebuild albums + health for every folder (after config/rule changes)
//
// Exit codes: 0 ok, 1 error, 2 preflight failed.

use Laf\Config;
use Laf\Scan\Scanner;

require dirname(__DIR__) . '/vendor/autoload.php';
Config::load();
\Laf\Settings::useTimezone();
ini_set('memory_limit', '1G');

$opts = getopt('', ['verify', 'dry-run', 'quiet', 'rederive']);
$quiet = isset($opts['quiet']);
$scanner = new Scanner(
    dryRun: isset($opts['dry-run']),
    verify: isset($opts['verify']),
    rederive: isset($opts['rederive']),
    log: static function (string $m) use ($quiet): void {
        if (!$quiet || str_starts_with($m, 'scan ') || str_contains($m, 'ABORTED') || str_contains($m, 'FAIL')) {
            echo date('Y-m-d H:i:s '), $m, "\n";
        }
    },
);
exit($scanner->run());
