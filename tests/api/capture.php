<?php
declare(strict_types=1);

// Capture a fixed set of READ-ONLY Subsonic calls, XML and JSON, into a directory.
// Used against the live Subsonic 6.1 (reference) and against Lossless and Found, then
// tests/api/compare.php diffs the shapes. In tests/api/reference/ only the structure is Subsonic's:
// every name, number and date in it is invented.
//
//   php tests/api/capture.php <base-url> <user> <password-file> <out-dir> [artist-name]
//
// Only read calls are listed here. Never add a call that writes (star, scrobble,
// createPlaylist, savePlayQueue, ...): this runs against the live server.

[$_, $base, $user, $pwFile, $out] = array_pad($argv, 5, null);
$artistName = $argv[5] ?? '40 Paper Boats';
if (!$base || !$user || !$pwFile || !$out) {
    fwrite(STDERR, "usage: php tests/api/capture.php <base-url> <user> <password-file> <out-dir> [artist-name]\n");
    exit(1);
}
$pw = rtrim((string) file_get_contents($pwFile), "\r\n");
@mkdir($out, 0755, true);

$call = static function (string $method, array $params, string $f) use ($base, $user, $pw): string {
    $salt = bin2hex(random_bytes(6));
    $q = http_build_query($params + ['u' => $user, 't' => md5($pw . $salt), 's' => $salt, 'v' => '1.16.1', 'c' => 'laf-conformance', 'f' => $f]);
    $ctx = stream_context_create(['http' => ['timeout' => 30, 'ignore_errors' => true], 'ssl' => ['verify_peer' => true]]);
    $body = @file_get_contents(rtrim($base, '/') . "/rest/$method.view?$q", false, $ctx);
    if ($body === false) {
        throw new RuntimeException("$method: request failed");
    }
    return $body;
};
$json = static fn (string $m, array $p = []) => json_decode($call($m, $p, 'json'), true)['subsonic-response'] ?? [];

// Scrub: usernames other than the capture user, emails, licence keys.
$scrubXml = static function (string $x) use ($user): string {
    $x = preg_replace_callback('/\b(owner|username|changedBy)="([^"]*)"/', static fn ($m) => $m[2] === $user ? $m[0] : "{$m[1]}=\"user1\"", $x);
    $x = preg_replace('/\b(email)="[^"]*"/', '$1="scrubbed@example.invalid"', $x);
    $x = preg_replace('/\b(key)="[^"]*"/', '$1="scrubbed"', $x);
    return preg_replace('/<allowedUser>(?!' . preg_quote($user, '/') . '<)[^<]*<\/allowedUser>/', '<allowedUser>user1</allowedUser>', $x);
};
$scrubJson = static function (array $j) use (&$scrubJson, $user): array {
    foreach ($j as $k => $v) {
        if (is_array($v)) {
            $j[$k] = $scrubJson($v);
        } elseif (in_array($k, ['owner', 'username', 'changedBy'], true) && $v !== $user) {
            $j[$k] = 'user1';
        } elseif ($k === 'email') {
            $j[$k] = 'scrubbed@example.invalid';
        } elseif ($k === 'key') {
            $j[$k] = 'scrubbed';
        } elseif ($k === 'allowedUser' && $v !== $user) {
            $j[$k] = 'user1';
        }
    }
    return $j;
};

// Pick IDs from the library itself so the same script works on both servers.
$idx = $json('getIndexes');
$artistDir = null;
foreach ($idx['indexes']['index'] ?? [] as $i) {
    foreach ($i['artist'] ?? [] as $a) {
        if (strcasecmp($a['name'], $artistName) === 0) {
            $artistDir = $a['id'];
        }
    }
}
$dir = $artistDir ? $json('getMusicDirectory', ['id' => $artistDir]) : [];
$albumDir = null;
foreach ($dir['directory']['child'] ?? [] as $c) {
    if (!empty($c['isDir'])) {
        $albumDir = $c['id'];
        break;
    }
}
$artistId = null;
foreach ($json('getArtists')['artists']['index'] ?? [] as $i) {
    foreach ($i['artist'] ?? [] as $a) {
        if (strcasecmp($a['name'], $artistName) === 0) {
            $artistId = $a['id'];
        }
    }
}
$artist = $artistId ? $json('getArtist', ['id' => $artistId]) : [];
$albumId = $artist['artist']['album'][0]['id'] ?? null;
$album = $albumId ? $json('getAlbum', ['id' => $albumId]) : [];
$songId = $album['album']['song'][0]['id'] ?? null;

$calls = [
    'ping' => ['ping', []],
    'getLicense' => ['getLicense', []],
    'getMusicFolders' => ['getMusicFolders', []],
    'getIndexes' => ['getIndexes', []],
    'getMusicDirectory-artist' => ['getMusicDirectory', ['id' => $artistDir]],
    'getMusicDirectory-album' => ['getMusicDirectory', ['id' => $albumDir]],
    'getAlbumList2' => ['getAlbumList2', ['type' => 'alphabeticalByName', 'size' => 5]],
    'getArtists' => ['getArtists', []],
    'getArtist' => ['getArtist', ['id' => $artistId]],
    'getAlbum' => ['getAlbum', ['id' => $albumId]],
    'getSong' => ['getSong', ['id' => $songId]],
    'search3' => ['search3', ['query' => $artistName, 'artistCount' => 5, 'albumCount' => 5, 'songCount' => 5]],
    'getPlaylists' => ['getPlaylists', []],
    'getStarred2' => ['getStarred2', []],
    'getUser' => ['getUser', ['username' => $user]],
];
foreach ($calls as $name => [$m, $p]) {
    if (in_array(null, $p, true)) {
        fwrite(STDERR, "skip $name: no id found\n");
        continue;
    }
    $xml = $scrubXml($call($m, $p, 'xml'));
    $j = json_decode($call($m, $p, 'json'), true);
    if ($m === 'getPlaylists') {   // playlist names can be people's names
        $xml = preg_replace('/(<playlist id="(\d+)") name="[^"]*"/', '$1 name="Playlist $2"', $xml);
        foreach ($j['subsonic-response']['playlists']['playlist'] ?? [] as $i => $pl) {
            $j['subsonic-response']['playlists']['playlist'][$i]['name'] = 'Playlist ' . $pl['id'];
        }
    }
    file_put_contents("$out/$name.xml", $xml);
    file_put_contents("$out/$name.json", json_encode($scrubJson($j ?? []), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    echo "$name\n";
}
