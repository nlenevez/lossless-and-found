<?php
declare(strict_types=1);

namespace Laf\Web;

use Laf\Auth\Session;
use Laf\Db;
use Laf\Http\Response;

/** Stats page: plays over time and top artists / albums / tracks, from the play log. */
final class Stats
{
    /** slug => [label, interval SQL or null for all time, bucket] */
    public const PERIODS = [
        '7-days' => ['7 days', 'INTERVAL 7 DAY', 'day'],
        '30-days' => ['30 days', 'INTERVAL 30 DAY', 'day'],
        '12-months' => ['12 months', 'INTERVAL 12 MONTH', 'month'],
        'all-time' => ['All time', null, 'month'],
    ];

    public static function show(string $period, bool $everyone): Response
    {
        $s = Session::current();
        if (!isset(self::PERIODS[$period])) {
            return Response::notFound();
        }
        $everyone = $everyone && ($s['role'] ?? '') === 'admin';
        [$label, $interval, $bucket] = self::PERIODS[$period];
        $mfs = implode(',', Library::folders((int) $s['user_id']) ?: [0]);
        $where = 'f.music_folder_id IN (' . $mfs . ')' . ($interval ? " AND p.played_at >= UTC_TIMESTAMP() - $interval" : '') . ($everyone ? '' : ' AND p.user_id = ' . (int) $s['user_id']);
        $from = 'FROM play p JOIN track t ON t.id = p.track_id JOIN folder f ON f.id = t.folder_id';

        $totals = Db::one("SELECT COUNT(*) plays, COALESCE(SUM(t.duration_s), 0) secs, COUNT(DISTINCT t.folder_id) albums,
                                  COUNT(DISTINCT COALESCE(t.album_artist, t.artist)) artists $from WHERE $where");
        $fmt = $bucket === 'day' ? '%Y-%m-%d' : '%Y-%m';
        $series = array_column(Db::all("SELECT DATE_FORMAT(p.played_at, '$fmt') b, COUNT(*) n $from WHERE $where GROUP BY b ORDER BY b"), 'n', 'b');
        $topArtists = Db::all("SELECT COALESCE(t.album_artist, t.artist) name, COUNT(*) n $from WHERE $where AND COALESCE(t.album_artist, t.artist) IS NOT NULL GROUP BY COALESCE(t.album_artist, t.artist) ORDER BY n DESC, COALESCE(t.album_artist, t.artist) LIMIT 15");
        $topAlbums = Db::all("SELECT f.id, f.name, f.url_path, cv.sha1, a.artist, COUNT(*) n $from LEFT JOIN cover cv ON cv.id = f.cover_id LEFT JOIN album a ON a.folder_id = f.id
                              WHERE $where GROUP BY f.id, f.name, f.url_path, cv.sha1, a.artist ORDER BY n DESC LIMIT 12");
        $topTracks = Db::all("SELECT t.id, t.title, t.artist, f.url_path, COUNT(*) n $from WHERE $where GROUP BY t.id, t.title, t.artist, f.url_path ORDER BY n DESC LIMIT 20");

        return Page::render('page_stats', [
            'period' => $period, 'label' => $label, 'everyone' => $everyone, 'bucket' => $bucket,
            'totals' => $totals, 'series' => self::fill($series, $bucket, $interval),
            'topArtists' => $topArtists, 'topAlbums' => $topAlbums, 'topTracks' => $topTracks,
        ], 'Stats', 'stats');
    }

    /** Continuous buckets (missing days/months as 0), so gaps in listening show as gaps. */
    private static function fill(array $series, string $bucket, ?string $interval): array
    {
        if (!$series && !$interval) {
            return [];
        }
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $step = $bucket === 'day' ? 'P1D' : 'P1M';
        $fmt = $bucket === 'day' ? 'Y-m-d' : 'Y-m';
        $start = match (true) {
            $interval === 'INTERVAL 7 DAY' => $now->modify('-6 days'),
            $interval === 'INTERVAL 30 DAY' => $now->modify('-29 days'),
            $interval === 'INTERVAL 12 MONTH' => $now->modify('first day of this month')->modify('-11 months'),
            default => new \DateTimeImmutable(array_key_first($series) . ($bucket === 'month' ? '-01' : ''), new \DateTimeZone('UTC')),
        };
        $out = [];
        for ($d = $start; $d->format($fmt) <= $now->format($fmt); $d = $d->add(new \DateInterval($step))) {
            $out[$d->format($fmt)] = (int) ($series[$d->format($fmt)] ?? 0);
        }
        return $out;
    }
}
