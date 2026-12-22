<?php
declare(strict_types=1);

// Import playlists from a Subsonic server through its REST API (read-only calls only:
// getPlaylists, getPlaylist). Songs are matched by path (folder + filename, relative to
// the music folder), falling back to title + artist + duration.
//
//   php bin/import-subsonic-playlists.php <subsonic-url> <subsonic-user> <owner> [--apply] [--only=ID,ID] [--private]
//
// --private imports as private even if Subsonic shows the playlist as public (e.g. one made
// public temporarily just so it could be read).
//
// The Subsonic password is read from stdin (never an argument). Without --apply it only
// reports what would be imported and how well songs match. Public playlists become
// 'shared'; private stay private. A playlist whose name already exists for the owner is
// skipped, so re-running is safe.

use Laf\Config;
use Laf\Db;
use Laf\Web\Playlists;

require dirname(__DIR__) . '/vendor/autoload.php';
Config::load();

$args = array_values(array_filter(array_slice($argv, 1), static fn ($a) => !str_starts_with($a, '--')));
[$base, $suser, $ownerName] = array_pad($args, 3, null);
$apply = in_array('--apply', $argv, true);
$forcePrivate = in_array('--private', $argv, true);
$only = null;
foreach ($argv as $a) {
    if (str_starts_with($a, '--only=')) {
        $only = array_map('trim', explode(',', substr($a, 7)));
    }
}
if (!$base || !$suser || !$ownerName) {
    fwrite(STDERR, "usage: php bin/import-subsonic-playlists.php <subsonic-url> <subsonic-user> <owner> [--apply] [--only=ID,ID]  (password on stdin)\n");
    exit(1);
}
$owner = Db::one('SELECT id FROM user WHERE username = ?', [$ownerName]);
if (!$owner) {
    fwrite(STDERR, "No Lossless and Found user '$ownerName'.\n");
    exit(1);
}
$pw = rtrim((string) fgets(STDIN), "\r\n");

$call = static function (string $method, array $params = []) use ($base, $suser, $pw): array {
    $salt = bin2hex(random_bytes(6));
    $q = http_build_query($params + ['u' => $suser, 't' => md5($pw . $salt), 's' => $salt, 'v' => '1.16.1', 'c' => 'laf-import', 'f' => 'json']);
    $raw = @file_get_contents(rtrim($base, '/') . "/rest/$method.view?$q", false, stream_context_create(['http' => ['timeout' => 60]]));
    $r = json_decode((string) $raw, true)['subsonic-response'] ?? null;
    if (!$r || ($r['status'] ?? '') !== 'ok') {
        throw new RuntimeException("$method failed: " . ($r['error']['message'] ?? 'no response'));
    }
    return $r;
};

$byPath = static function (string $path): ?int {
    $dir = dirname($path);
    $dir = $dir === '.' ? '' : $dir;
    $id = Db::value('SELECT t.id FROM track t JOIN folder f ON f.id = t.folder_id WHERE f.path = ? AND t.filename = ? AND t.present = 1', [$dir, basename($path)]);
    return $id === null ? null : (int) $id;
};
$byTags = static function (array $e): ?int {
    $rows = Db::all('SELECT id, duration_s FROM track WHERE present = 1 AND title = ? AND (artist = ? OR album_artist = ?)', [$e['title'] ?? '', $e['artist'] ?? '', $e['artist'] ?? '']);
    $rows = array_values(array_filter($rows, static fn ($r) => abs((int) $r['duration_s'] - (int) ($e['duration'] ?? 0)) <= 2));
    return count($rows) === 1 ? (int) $rows[0]['id'] : null;
};

$lists = $call('getPlaylists')['playlists']['playlist'] ?? [];
$total = $matched = 0;
foreach ($lists as $pl) {
    if ($only !== null && !in_array((string) $pl['id'], $only, true)) {
        continue;
    }
    $entries = $call('getPlaylist', ['id' => $pl['id']])['playlist']['entry'] ?? [];
    $ids = [];
    $miss = [];
    $viaTags = 0;
    foreach ($entries as $e) {
        $id = isset($e['path']) ? $byPath((string) $e['path']) : null;
        if ($id === null && ($id = $byTags($e)) !== null) {
            $viaTags++;
        }
        if ($id === null) {
            $miss[] = ($e['path'] ?? ($e['artist'] ?? '?') . ' - ' . ($e['title'] ?? '?'));
        } else {
            $ids[] = $id;
        }
    }
    $total += count($entries);
    $matched += count($ids);
    $exists = Db::value('SELECT id FROM playlist WHERE owner_id = ? AND name = ?', [$owner['id'], $pl['name']]);
    printf("#%s %-28s %4d songs: %4d matched (%d by tags), %d unmatched%s\n", $pl['id'], '"' . $pl['name'] . '"', count($entries), count($ids), $viaTags, count($miss),
        $exists ? '  [already in Lossless and Found: skipped]' : '');
    foreach (array_slice($miss, 0, 5) as $m) {
        echo "      unmatched: $m\n";
    }
    if ($apply && !$exists) {
        $vis = (!empty($pl['public']) && !$forcePrivate) ? 'shared' : 'private';
        $new = Playlists::create((int) $owner['id'], (string) $pl['name'], $vis, $ids);
        if (!empty($pl['comment'])) {
            Db::run('UPDATE playlist SET comment = ? WHERE id = ?', [mb_substr((string) $pl['comment'], 0, 1000), $new]);
        }
        echo "      imported as Lossless and Found playlist $new ($vis)\n";
    }
}
printf("Total: %d of %d songs matched.%s\n", $matched, $total, $apply ? '' : ' (dry run: nothing written; add --apply)');
