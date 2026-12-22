<?php
declare(strict_types=1);

namespace Laf;

/** Append-only audit log. Never throws: auditing must not break the request. */
final class Audit
{
    public static function log(string $event, ?int $userId = null, array $detail = []): void
    {
        try {
            Db::run('INSERT INTO audit (at, user_id, ip, event, detail) VALUES (?, ?, ?, ?, ?)',
                [Db::now(), $userId, Net::clientIp(), $event, $detail ? json_encode($detail, JSON_UNESCAPED_SLASHES) : null]);
        } catch (\Throwable $e) {
            error_log("laf audit failed ($event): " . $e->getMessage());
        }
    }
}
