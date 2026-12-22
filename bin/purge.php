<?php
declare(strict_types=1);

// Permanently remove tracks and folders that have been missing for more than
// --days (default 30). Manual only: cron never runs this.
//
//   php bin/purge.php            show what would be removed
//   php bin/purge.php --yes      remove it
//
// Refuses to run unless the most recent scan passed preflight, so a library
// that is currently unmounted can never be purged.

use Laf\Config;
use Laf\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
Config::load();

$opts = getopt('', ['yes', 'days:']);
$days = max(30, (int) ($opts['days'] ?? 30));
$cutoff = gmdate('Y-m-d H:i:s', time() - $days * 86400);

$last = Db::one('SELECT id, started_at, outcome FROM scan_run ORDER BY id DESC LIMIT 1');
if (!$last || $last['outcome'] !== 'ok') {
    fwrite(STDERR, "Refusing to purge: the most recent scan did not complete OK (" . ($last['outcome'] ?? 'no scans') . ").\n");
    exit(2);
}

$tracks = Db::all('SELECT t.id, f.path, t.filename, t.missing_since FROM track t JOIN folder f ON f.id = t.folder_id WHERE t.present = 0 AND t.missing_since < ? ORDER BY f.path, t.filename', [$cutoff]);
$folders = Db::all('SELECT id, path, missing_since FROM folder WHERE present = 0 AND missing_since < ? ORDER BY path', [$cutoff]);
printf("Missing for more than %d days: %d tracks, %d folders.\n", $days, count($tracks), count($folders));
foreach (array_slice($tracks, 0, 50) as $t) {
    printf("  track  %s/%s  (missing since %s)\n", $t['path'], $t['filename'], $t['missing_since']);
}
if (count($tracks) > 50) {
    printf("  … and %d more tracks\n", count($tracks) - 50);
}
foreach (array_slice($folders, 0, 50) as $f) {
    printf("  folder %s  (missing since %s)\n", $f['path'], $f['missing_since']);
}
if (!isset($opts['yes'])) {
    echo "Nothing removed. Re-run with --yes to remove these rows (stars, ratings, playlist entries and play history for them go too).\n";
    exit(0);
}

Db::tx(static function () use ($tracks, $folders): void {
    foreach (array_chunk(array_column($tracks, 'id'), 500) as $ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        foreach (['playlist_track', 'play', 'play_stat', 'bookmark', 'play_queue_track', 'now_playing'] as $tbl) {
            Db::run("DELETE FROM $tbl WHERE track_id IN ($in)", $ids);
        }
        Db::run("DELETE FROM star WHERE kind = 'track' AND ref_id IN ($in)", $ids);
        Db::run("DELETE FROM rating WHERE kind = 'track' AND ref_id IN ($in)", $ids);
        Db::run("DELETE FROM track WHERE id IN ($in)", $ids);
    }
    // Children before parents.
    $ids = array_column($folders, 'id');
    usort($folders, static fn ($a, $b) => substr_count($b['path'], '/') <=> substr_count($a['path'], '/'));
    foreach ($folders as $f) {
        Db::run('DELETE FROM album WHERE folder_id = ?', [$f['id']]);
        Db::run("DELETE FROM star WHERE kind = 'folder' AND ref_id = ?", [$f['id']]);
        Db::run('DELETE FROM folder WHERE id = ? AND NOT EXISTS (SELECT 1 FROM (SELECT id FROM folder WHERE parent_id = ?) c)', [$f['id'], $f['id']]);
    }
});
Db::run('INSERT INTO audit (at, event, detail) VALUES (?, ?, ?)', [Db::now(), 'purge', json_encode(['tracks' => count($tracks), 'folders' => count($folders)])]);
echo "Removed.\n";
