<?php
declare(strict_types=1);

namespace Laf\Media;

use Laf\Audit;
use Laf\Config;
use Laf\Db;
use Laf\Scan\Alerts;

/**
 * Daily volume accounting, caps and scrape detection. Counts TRACKS and BYTES, never requests: a track is charged once
 * per user, day and kind however many Range requests the player makes for it.
 *
 * Every first touch is charged the ORIGINAL file size,
 * whatever form it is served in (a zero-byte transcode estimate used to make the
 * original free afterwards), and the cap check + charge are one locked transaction.
 */
final class Usage
{
    public static function charge(array $user, int $trackId, int $originalBytes, string $kind): void
    {
        $uid = (int) $user['id'];
        $day = date('Y-m-d');
        if (Db::value('SELECT 1 FROM usage_track_day WHERE user_id = ? AND day = ? AND kind = ? AND track_id = ?', [$uid, $day, $kind, $trackId])) {
            return;   // already charged today, at full size: seeking, re-requests, Range chunks
        }
        $col = $kind === 'download' ? 'bytes_downloaded' : 'bytes_streamed';
        $capMb = (int) ($kind === 'download' ? ($user['daily_download_cap_mb'] ?? 0) : ($user['daily_stream_cap_mb'] ?? 0));
        // Separate hourly guards: listening (~15/h) vs offline downloads (an album or playlist sync).
        $perHour = $kind === 'download' ? (int) Config::get('limits.downloads_per_hour', 1500) : (int) Config::get('limits.tracks_per_hour', 300);

        $alert = null;
        $deny = null;   // decided inside the transaction, thrown after it commits (so alert flags persist)
        Db::tx(static function () use ($uid, $day, $kind, $trackId, $originalBytes, $col, $capMb, $perHour, &$alert, &$deny): void {
            // Lock this user's day row so parallel requests are checked one at a time.
            // Not INSERT IGNORE: on an existing row that takes a shared lock, and two requests at
            // once then deadlock on the FOR UPDATE below (a stream failed with a 500).
            Db::run('INSERT INTO usage_day (user_id, day) VALUES (?, ?) AS n ON DUPLICATE KEY UPDATE user_id = n.user_id', [$uid, $day]);
            $row = Db::one("SELECT $col AS used, cap_alerted_at, scrape_alerted_at FROM usage_day WHERE user_id = ? AND day = ? FOR UPDATE", [$uid, $day]);
            if (Db::value('SELECT 1 FROM usage_track_day WHERE user_id = ? AND day = ? AND kind = ? AND track_id = ?', [$uid, $day, $kind, $trackId])) {
                return;   // a parallel request charged it while we waited for the lock
            }
            if ($capMb > 0 && (int) $row['used'] + $originalBytes > $capMb * 1048576) {
                if ($row['cap_alerted_at'] === null) {
                    Db::run('UPDATE usage_day SET cap_alerted_at = ? WHERE user_id = ? AND day = ?', [Db::now(), $uid, $day]);
                    $alert = ['Daily cap reached', "the daily $kind cap of $capMb MB", 'cap_hit'];
                }
                $deny = "Daily $kind limit reached";
                return;
            }
            // Scrape detection: far more distinct tracks in an hour than anyone listens to.
            $recent = (int) Db::value('SELECT COUNT(*) FROM usage_track_day WHERE user_id = ? AND kind = ? AND charged_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR', [$uid, $kind]);
            if ($perHour > 0 && $recent >= $perHour) {
                if ($row['scrape_alerted_at'] === null || strtotime($row['scrape_alerted_at'] . ' UTC') < time() - 3600) {
                    Db::run('UPDATE usage_day SET scrape_alerted_at = ? WHERE user_id = ? AND day = ?', [Db::now(), $uid, $day]);
                    $alert = ['Possible bulk download', "$recent different tracks ($kind) in the last hour (limit $perHour); further tracks are refused for now", 'scrape_throttled'];
                }
                $deny = 'Too many different tracks in the last hour; try again later';
                return;
            }
            Db::run('INSERT INTO usage_track_day (user_id, day, kind, track_id, bytes, charged_at) VALUES (?, ?, ?, ?, ?, ?)', [$uid, $day, $kind, $trackId, $originalBytes, Db::now()]);
            Db::run("UPDATE usage_day SET $col = $col + ?, requests = requests + 1 WHERE user_id = ? AND day = ?", [$originalBytes, $uid, $day]);
        });
        if ($alert !== null) {
            // Outside the transaction: an alert must not hold the row lock.
            Alerts::record($alert[0], "User '" . ($user['username'] ?? "#$uid") . "' hit {$alert[1]}.", $alert[2]);
        }
        if ($deny !== null) {
            throw MediaException::notAuthorised($deny);
        }
        if ($kind === 'download') {
            Audit::log('download', $uid, ['track' => $trackId, 'bytes' => $originalBytes]);
        }
    }
}
