<?php
declare(strict_types=1);

namespace Laf\Scan;

use Laf\Db;
use Laf\Net;

/** Security and safety alerts: a row in the audit table and a syslog warning. Lossless and Found sends no email. */
final class Alerts
{
    public static function record(string $subject, string $body, string $event = 'scan_alert'): void
    {
        try {
            Db::run('INSERT INTO audit (at, ip, event, detail) VALUES (?, ?, ?, ?)', [Db::now(), Net::clientIp(), $event, json_encode(['subject' => $subject, 'body' => $body])]);
        } catch (\Throwable) {
            // The alert itself must not fail because the DB is unhappy.
        }
        openlog('laf', LOG_PID, LOG_USER);
        syslog(LOG_WARNING, "$subject: " . str_replace("\n", ' / ', $body));
        closelog();
    }
}
