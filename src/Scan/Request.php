<?php
declare(strict_types=1);

namespace Laf\Scan;

use Laf\Audit;
use Laf\Config;

/** Asks for a scan. PHP-FPM never scans: the flag file is picked up within a minute by cron. */
final class Request
{
    public static function waiting(): bool
    {
        return is_file(Config::varDir('scan.request'));
    }

    public static function add(int $userId, string $username, string $via): void
    {
        if (!self::waiting()) {
            @file_put_contents(Config::varDir('scan.request'), json_encode(['by' => $username, 'at' => gmdate('c'), 'via' => $via]) . "\n", LOCK_EX);
            Audit::log('scan_requested', $userId, ['via' => $via]);
        }
    }
}
