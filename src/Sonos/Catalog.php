<?php
declare(strict_types=1);

namespace Laf\Sonos;

use Laf\Api\ApiError;
use Laf\Api\Browse;
use Laf\Api\Lib;
use Laf\Api\Lists;
use Laf\Api\MediaApi;
use Laf\Api\Request;
use Laf\Api\Social;
use Laf\Config;
use Laf\Crypto;
use Laf\Db;
use Laf\Media\Stream;

/**
 * What the Sonos app browses, built from the Subsonic API's own handlers (src/Api), so
 * Sonos sees exactly what any other client of the same user sees (user_folder scoping,
 * main libraries only).
 *
 * IDs: root, folders, mf:N (music folder), dN (folder, as in the API),
 * artists, ar:N, al:N, recent, playlists, pl:N, starred, shuffle, t:N (track).
 *
 * Items are arrays with 'kind' => 'collection' | 'track'; Smapi turns them into XML.
 */
final class Catalog
{
    /** How long a stream URL handed to a player stays valid. */
    private const STREAM_TTL_S = 86400;
    private const COVER_SIZE = 600;
    /** Upper bound for "play this folder/artist": one getMetadata page can't be the whole library. */
    private const RECURSIVE_MAX = 1000;
    private const LIST_MAX = 500;

    private static function req(array $params): Request
    {
        return new Request(http_build_query($params), '');
    }

    /** @return array{total: int, items: list<array>} */
    public static function metadata(string $id, int $index, int $count, bool $recursive): array
    {
        $all = self::children($id, $recursive);
        return ['total' => count($all), 'items' => array_slice($all, $index, $count)];
    }

    /** @return list<array> */
    private static function children(string $id, bool $recursive): array
    {
        if ($id === 'root') {
            return [
                self::box('folders', 'Folders'),
                self::box('artists', 'Artists'),
                self::box('recent', 'Recently added', 'albumList'),
                self::box('playlists', 'Playlists'),
                self::box('starred', 'Starred'),
                self::box('shuffle', 'Shuffle', 'trackList', true, false),
            ];
        }
        if ($id === 'folders') {
            if (count(Lib::$mf) === 1) {
                return self::folderIndex(Lib::$mf[0]);
            }
            $out = [];
            foreach (Browse::musicFolders()['musicFolders']['musicFolder'] as $m) {
                $out[] = self::box('mf:' . $m['id'], (string) $m['name']);
            }
            return $out;
        }
        if (preg_match('/^mf:(\d{1,10})$/', $id, $m)) {
            if (!in_array((int) $m[1], Lib::$mf, true)) {
                throw ApiError::notFound();
            }
            return self::folderIndex((int) $m[1]);
        }
        if (($dir = Lib::parseDir($id)) !== null) {
            return $recursive ? self::folderTracks($dir) : self::folder($dir);
        }
        if ($id === 'artists') {
            $out = [];
            foreach (Browse::artists(self::req([]))['artists']['index'] ?? [] as $group) {
                foreach ($group['artist'] ?? [] as $a) {
                    $out[] = self::box('ar:' . $a['id'], (string) $a['name'], 'artist', true, true, $a['coverArt'] ?? null);
                }
            }
            return $out;
        }
        if (preg_match('/^ar:(\d{1,10})$/', $id, $m)) {
            $albums = Browse::artist(self::req(['id' => $m[1]]))['artist']['album'] ?? [];
            if ($recursive) {
                $songs = [];
                foreach ($albums as $al) {
                    array_push($songs, ...self::albumSongs((string) $al['id']));
                    if (count($songs) >= self::RECURSIVE_MAX) {
                        break;
                    }
                }
                return array_slice($songs, 0, self::RECURSIVE_MAX);
            }
            return array_map(self::album(...), $albums);
        }
        if (preg_match('/^al:(\d{1,10})$/', $id, $m)) {
            return self::albumSongs($m[1]);
        }
        if ($id === 'recent') {
            $list = Lists::albumList2(self::req(['type' => 'newest', 'size' => self::LIST_MAX]))['albumList2']['album'] ?? [];
            return array_map(self::album(...), $list);
        }
        if ($id === 'playlists') {
            $out = [];
            foreach (Social::playlists(self::req([]))['playlists']['playlist'] ?? [] as $p) {
                $out[] = self::box('pl:' . $p['id'], (string) $p['name'], 'playlist', true, true, $p['coverArt'] ?? null);
            }
            return $out;
        }
        if (preg_match('/^pl:(\d{1,10})$/', $id, $m)) {
            return array_map(self::track(...), Social::playlist(self::req(['id' => $m[1]]))['playlist']['entry'] ?? []);
        }
        if ($id === 'starred') {
            $s = Lists::starred2(self::req([]))['starred2'] ?? [];
            return array_merge(
                array_map(static fn ($a) => self::box('ar:' . $a['id'], (string) $a['name'], 'artist', true, true, $a['coverArt'] ?? null), $s['artist'] ?? []),
                array_map(self::album(...), $s['album'] ?? []),
                array_map(self::track(...), $s['song'] ?? []),
            );
        }
        if ($id === 'shuffle') {
            return array_map(self::track(...), Lists::randomSongs(self::req(['size' => 100]))['randomSongs']['song'] ?? []);
        }
        throw ApiError::notFound();
    }

    /** The top-level folders of one music folder (Subsonic's index, flattened), then its loose tracks. */
    private static function folderIndex(int $mf): array
    {
        $idx = Browse::indexes(self::req(['musicFolderId' => $mf]))['indexes'];
        $out = [];
        foreach ($idx['index'] ?? [] as $group) {
            foreach ($group['artist'] ?? [] as $a) {
                $out[] = self::box((string) $a['id'], (string) $a['name'], 'container', true, true, $a['coverArt'] ?? null);
            }
        }
        return array_merge($out, array_map(self::track(...), $idx['child'] ?? []));
    }

    private static function folder(int $dir): array
    {
        $out = [];
        foreach (Browse::directory(self::req(['id' => Lib::dirId($dir)]))['directory']['child'] ?? [] as $c) {
            $out[] = !empty($c['isDir'])
                ? self::box((string) $c['id'], (string) $c['title'], $c['album'] !== null ? 'album' : 'container', true, true, $c['coverArt'] ?? null, $c['artist'] ?? null)
                : self::track($c);
        }
        return $out;
    }

    /** Every track under a folder, in folder order (Sonos "Play" on a folder). */
    private static function folderTracks(int $dir): array
    {
        $f = Lib::folder($dir);
        if (!$f) {
            throw ApiError::notFound();
        }
        $like = $f['path'] === '' ? '%' : addcslashes((string) $f['path'], '\\%_') . '/%';
        $songs = Lib::songs('f.music_folder_id = ? AND (f.id = ? OR f.path LIKE ?)', [(int) $f['music_folder_id'], $dir, $like],
            'f.path, t.sort_key, t.filename', 'LIMIT ' . self::RECURSIVE_MAX);
        return array_map(self::track(...), $songs);
    }

    private static function albumSongs(string $albumId): array
    {
        return array_map(self::track(...), Browse::album(self::req(['id' => $albumId]))['album']['song'] ?? []);
    }

    /** @return array{0: list<array>, 1: bool} items and "there may be more" */
    public static function search(string $category, string $term, int $index, int $count): array
    {
        $term = trim($term);
        if ($term === '') {
            return [[], false];
        }
        if ($category === 'folders') {
            $words = array_slice(preg_split('/\s+/', $term) ?: [], 0, 6);
            $where = implode(' AND ', array_fill(0, count($words), 'f.name LIKE ?'));
            $params = array_map(static fn ($w) => '%' . addcslashes($w, '\\%_') . '%', $words);
            $rows = Db::all("SELECT f.id, f.name, f.cover_id FROM folder f WHERE f.present = 1 AND f.path <> '' AND f.music_folder_id IN (" . Lib::mfIn() . ") AND $where
                             ORDER BY (f.parent_id IN (SELECT id FROM folder WHERE path = '')) DESC, f.sort_name LIMIT " . ($count + 1) . ' OFFSET ' . $index, $params);
            $items = array_map(static fn ($r) => self::box(Lib::dirId((int) $r['id']), (string) $r['name'], 'container', true, true, Lib::coverId($r['cover_id'])), $rows);
            return [array_slice($items, 0, $count), count($items) > $count];
        }
        $kinds = ['artists' => ['artistCount', 'artistOffset', 'artist'], 'albums' => ['albumCount', 'albumOffset', 'album'], 'tracks' => ['songCount', 'songOffset', 'song']];
        if (!isset($kinds[$category])) {
            throw ApiError::notFound();
        }
        [$c, $o, $key] = $kinds[$category];
        $params = ['query' => $term, 'artistCount' => 0, 'albumCount' => 0, 'songCount' => 0];
        $params[$c] = $count + 1;
        $params[$o] = $index;
        $res = Lists::search3(self::req($params))['searchResult3'][$key] ?? [];
        $items = array_map(match ($category) {
            'artists' => static fn ($a) => self::box('ar:' . $a['id'], (string) $a['name'], 'artist', true, true, $a['coverArt'] ?? null),
            'albums' => self::album(...),
            'tracks' => self::track(...),
        }, $res);
        return [array_slice($items, 0, $count), count($items) > $count];
    }

    /** One track for getMediaMetadata. */
    public static function mediaMetadata(string $id): array
    {
        $tid = self::trackId($id);
        $song = $tid !== null ? (Lib::songsByIds([$tid])[0] ?? null) : null;
        if (!$song) {
            throw ApiError::notFound('Song not found');
        }
        return self::track($song);
    }

    /** Signed stream URL for getMediaURI: bound to the track, the user and the app password. */
    public static function mediaUri(string $id): string
    {
        $song = self::mediaMetadata($id);
        $tid = (int) substr($song['id'], 2);
        $sig = Crypto::sign('sonos-stream', ['p' => 'sonos-stream', 'st' => $tid, 'u' => Lib::$uid, 'ap' => (int) (Lib::$user['app_password_id'] ?? 0)], self::STREAM_TTL_S);
        return self::base() . "/sonos/stream/$tid.{$song['ext']}?s=" . rawurlencode($sig);
    }

    public static function trackId(string $id): ?int
    {
        return preg_match('/^t:(\d{1,10})$/', $id, $m) ? (int) $m[1] : null;
    }

    // --- Item builders -------------------------------------------------------

    private static function base(): string
    {
        return rtrim((string) Config::get('base_url', ''), '/');
    }

    private static function art(?string $coverArt): ?string
    {
        return $coverArt !== null && preg_match('/^c(\d{1,10})$/', $coverArt, $m) ? MediaApi::signedCoverUrl((int) $m[1], self::COVER_SIZE) : null;
    }

    private static function box(string $id, string $title, string $type = 'container', bool $canEnumerate = true, bool $canPlay = true, ?string $coverArt = null, ?string $artist = null): array
    {
        return ['kind' => 'collection', 'id' => $id, 'itemType' => $type, 'title' => $title, 'artist' => $artist,
                'canPlay' => $canPlay, 'canEnumerate' => $canEnumerate, 'albumArtURI' => self::art($coverArt)];
    }

    private static function album(array $a): array
    {
        $title = (string) $a['name'] . (isset($a['year']) && $a['year'] ? " ({$a['year']})" : '');
        return self::box('al:' . $a['id'], $title, 'album', true, true, $a['coverArt'] ?? null, $a['artist'] ?? null);
    }

    /** A Subsonic song entry (Lib::song) as a Sonos track, with the format getMediaURI will serve. */
    private static function track(array $s): array
    {
        $probe = ['suffix' => $s['suffix'] ?? '', 'sample_rate' => $s['samplingRate'] ?? null, 'bit_depth' => $s['bitDepth'] ?? null, 'channels' => $s['channelCount'] ?? null];
        $target = Stream::sonosPlayable($probe) ? null : Stream::sonosTarget();
        $suffix = strtolower((string) ($s['suffix'] ?? ''));
        $mime = $target !== null ? Stream::FORMATS[$target]['type'] : match ($suffix) {
            'flac' => 'audio/flac',
            'mp3' => 'audio/mpeg',
            'm4a', 'mp4' => 'audio/mp4',
            'aac' => 'audio/aac',
            'wav' => 'audio/wav',
            default => (string) ($s['contentType'] ?? 'application/octet-stream'),
        };
        return [
            'kind' => 'track',
            'id' => 't:' . $s['id'],
            'title' => (string) $s['title'],
            'mimeType' => $mime,
            'ext' => $target ?? ($suffix !== '' ? $suffix : 'bin'),
            'artist' => $s['artist'] ?? null,
            'album' => $s['album'] ?? null,
            'genre' => $s['genre'] ?? null,
            'duration' => (int) ($s['duration'] ?? 0),
            'albumArtURI' => self::art($s['coverArt'] ?? null),
            'trackNumber' => $s['track'] ?? null,
        ];
    }

    /** For getLastUpdate: changes when the library or this user's stars/playlists change. */
    public static function lastUpdate(): array
    {
        $catalog = (string) (Db::value("SELECT MAX(id) FROM scan_run WHERE outcome = 'ok' AND (folders_changed + tracks_added + tracks_changed + tracks_missing) > 0") ?? 0);
        $fav = Lib::$uid > 0
            ? (string) Db::value('SELECT CONCAT((SELECT COUNT(*) FROM star WHERE user_id = ?), ":", COALESCE((SELECT MAX(starred_at) FROM star WHERE user_id = ?), ""), ":",
                                 COALESCE((SELECT MAX(changed_at) FROM playlist WHERE owner_id = ? OR visibility = "shared"), ""))', [Lib::$uid, Lib::$uid, Lib::$uid])
            : '0';
        return ['catalog' => $catalog, 'favorites' => substr(sha1($fav), 0, 16)];
    }
}
