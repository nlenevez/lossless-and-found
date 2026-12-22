<?php
declare(strict_types=1);

namespace Laf\Media;

use Laf\Db;

/**
 * Playback stats, shared by the Subsonic scrobble call and the web player
 *: every play goes into `play`, `play_stat` is the
 * per-user rollup, `now_playing` is one row per user and client.
 */
final class Plays
{
    /** Record a play. Duplicates within 30 s (client retries) are ignored. @return bool recorded */
    public static function record(int $userId, int $trackId, string $client, ?int $atUnix = null): bool
    {
        $at = gmdate('Y-m-d H:i:s', $atUnix !== null && $atUnix > 0 && $atUnix <= time() + 300 ? $atUnix : time());
        $client = mb_substr($client, 0, 100);
        if (Db::value('SELECT 1 FROM play WHERE user_id = ? AND track_id = ? AND played_at BETWEEN ? - INTERVAL 30 SECOND AND ? + INTERVAL 30 SECOND LIMIT 1', [$userId, $trackId, $at, $at])) {
            return false;
        }
        Db::tx(static function () use ($userId, $trackId, $at, $client): void {
            Db::run('INSERT INTO play (user_id, track_id, played_at, client) VALUES (?, ?, ?, ?)', [$userId, $trackId, $at, $client]);
            Db::run('INSERT INTO play_stat (user_id, track_id, play_count, last_played) VALUES (?, ?, 1, ?) AS n
                     ON DUPLICATE KEY UPDATE play_count = play_stat.play_count + 1, last_played = GREATEST(play_stat.last_played, n.last_played)', [$userId, $trackId, $at]);
        });
        return true;
    }

    public static function nowPlaying(int $userId, int $trackId, string $client): void
    {
        Db::run('INSERT INTO now_playing (user_id, client, track_id, started_at) VALUES (?, ?, ?, ?) AS n
                 ON DUPLICATE KEY UPDATE track_id = n.track_id, started_at = n.started_at', [$userId, mb_substr($client, 0, 100), $trackId, Db::now()]);
    }
}
