<?php
declare(strict_types=1);

namespace Laf\Api;

use Laf\Db;
use Laf\Media\Stream;

/**
 * Library queries and Subsonic entity builders, scoped to the authenticated
 * user: only present rows, only the music folders in user_folder.
 *
 * ID scheme:
 *   track "123" · folder "d123" · album "123" · artist "123" · playlist "123"
 *   music folder 1 (int) · coverArt "c123" (cover.id; also accepts d/al-/ar-/pl- forms)
 *
 * Stars and ratings on albums are stored on the album's FOLDER (kind 'folder'),
 * so starring in folder view (d123) and in ID3 view (albumId) is the same star.
 */
final class Lib
{
    public static array $user = [];
    public static int $uid = 0;
    /** @var list<int> music_folder ids this user may see */
    public static array $mf = [];

    public static function init(array $user): void
    {
        self::$user = $user;
        self::$uid = (int) $user['id'];
        self::$mf = array_map('intval', array_column(Db::all('SELECT uf.music_folder_id FROM user_folder uf JOIN music_folder mf ON mf.id = uf.music_folder_id WHERE uf.user_id = ? AND mf.enabled = 1 AND mf.kind = \'main\' ORDER BY mf.sort_order, mf.id', [self::$uid]), 'music_folder_id'));
    }

    /** SQL list of visible music folders, optionally narrowed by a musicFolderId param. */
    public static function mfIn(?int $only = null): string
    {
        $ids = $only !== null ? array_values(array_intersect(self::$mf, [$only])) : self::$mf;
        return $ids ? implode(',', $ids) : '0';
    }

    public static function admin(): bool
    {
        return (self::$user['role'] ?? '') === 'admin';
    }

    // --- IDs ---------------------------------------------------------------

    public static function dirId(int $folderId): string
    {
        return "d$folderId";
    }

    public static function coverId(mixed $coverId): ?string
    {
        return $coverId ? 'c' . (int) $coverId : null;
    }

    /** Folder id from "d123" (or a bare number where only a folder makes sense). */
    public static function parseDir(?string $id, bool $allowBare = false): ?int
    {
        $id = trim((string) $id);
        if (preg_match('/^d(\d{1,10})$/', $id, $m) || ($allowBare && preg_match('/^(\d{1,10})$/', $id, $m))) {
            return (int) $m[1];
        }
        return null;
    }

    public static function parseNum(?string $id): ?int
    {
        $id = trim((string) $id);
        return preg_match('/^(\d{1,10})$/', $id, $m) ? (int) $m[1] : null;
    }

    public static function date(?string $dt): ?string
    {
        return $dt ? str_replace(' ', 'T', $dt) . '.000Z' : null;
    }

    // --- Songs -------------------------------------------------------------

    private const SONG_COLS = 't.id, t.folder_id, t.filename, t.size, t.suffix, t.content_type, t.codec, t.title, t.artist, t.album_artist, t.album,
        t.track_no, t.disc_no, t.year, t.genre, t.duration_s, t.bitrate_kbps, t.sample_rate, t.bit_depth, t.channels, t.created_at,
        t.mb_track_id, t.isrc, t.title_sort, t.composer, t.rg_track_gain, t.rg_track_peak, t.rg_album_gain, t.rg_album_peak,
        f.path AS f_path, f.parent_id AS f_parent, f.cover_id AS f_cover, a.id AS a_id, a.name AS a_name, a.artist_id AS a_artist_id,
        s.starred_at, r.rating, ps.play_count, ps.last_played';

    public static function songFrom(): string
    {
        $u = self::$uid;
        return "FROM track t JOIN folder f ON f.id = t.folder_id
            LEFT JOIN album a ON a.folder_id = t.folder_id
            LEFT JOIN star s ON s.user_id = $u AND s.kind = 'track' AND s.ref_id = t.id
            LEFT JOIN rating r ON r.user_id = $u AND r.kind = 'track' AND r.ref_id = t.id
            LEFT JOIN play_stat ps ON ps.user_id = $u AND ps.track_id = t.id";
    }

    public static function songVisible(?int $mf = null): string
    {
        return 't.present = 1 AND f.present = 1 AND f.music_folder_id IN (' . self::mfIn($mf) . ')';
    }

    /** @return list<array> song entries */
    public static function songs(string $where, array $params = [], string $order = 't.sort_key, t.filename', string $limit = '', string $join = ''): array
    {
        $rows = Db::all('SELECT ' . self::SONG_COLS . ' ' . self::songFrom() . " $join WHERE " . self::songVisible() . " AND ($where) ORDER BY $order $limit", $params);
        return array_map([self::class, 'song'], $rows);
    }

    /** N random visible song ids matching $where, sampled in PHP (no ORDER BY RAND()). */
    public static function randomSongIds(string $where, array $params, int $n): array
    {
        // Ids only: just track + folder (the filters use t.* and f.music_folder_id), not the
        // star/rating/play_stat joins that songFrom() adds for full song entries.
        // The id list only changes when a scan runs: cache it in APCu for 5 minutes.
        $key = 'ts:randids:' . sha1(self::songVisible() . "|$where|" . json_encode($params));
        $all = function_exists('apcu_fetch') ? apcu_fetch($key) : false;
        if (!is_array($all)) {
            $ids = Db::pdo()->prepare('SELECT t.id FROM track t JOIN folder f ON f.id = t.folder_id WHERE ' . self::songVisible() . " AND ($where)");
            $ids->execute($params);
            $all = $ids->fetchAll(\PDO::FETCH_COLUMN);
            if (function_exists('apcu_store')) {
                apcu_store($key, $all, 300);
            }
        }
        if (!$all) {
            return [];
        }
        $pick = (array) array_rand($all, min($n, count($all)));
        shuffle($pick);
        return array_map(static fn ($i) => (int) $all[$i], $pick);
    }

    /** Songs by id, in the order given (playlists, queues). Unknown/invisible ids are dropped. */
    public static function songsByIds(array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) {
            return [];
        }
        $byId = [];
        foreach (array_chunk(array_unique($ids), 1000) as $chunk) {
            foreach (self::songs('t.id IN (' . implode(',', $chunk) . ')') as $s) {
                $byId[$s['id']] = $s;
            }
        }
        $out = [];
        foreach ($ids as $id) {
            if (isset($byId[(string) $id])) {
                $out[] = $byId[(string) $id];
            }
        }
        return $out;
    }

    public static function song(array $t): array
    {
        $trans = Stream::transcodedSuffix($t, 'api');
        $isrc = $t['isrc'] ? [$t['isrc']] : [];
        $rg = array_filter([
            'trackGain' => $t['rg_track_gain'] !== null ? (float) $t['rg_track_gain'] : null,
            'albumGain' => $t['rg_album_gain'] !== null ? (float) $t['rg_album_gain'] : null,
            'trackPeak' => $t['rg_track_peak'] !== null ? (float) $t['rg_track_peak'] : null,
            'albumPeak' => $t['rg_album_peak'] !== null ? (float) $t['rg_album_peak'] : null,
        ], static fn ($v) => $v !== null);
        return [
            'id' => (string) $t['id'],
            'parent' => self::dirId((int) $t['folder_id']),
            'isDir' => false,
            'title' => (string) $t['title'],
            'album' => $t['album'] ?? $t['a_name'],
            'artist' => $t['artist'] ?? $t['album_artist'],
            'track' => $t['track_no'] !== null ? (int) $t['track_no'] : null,
            'year' => $t['year'] !== null ? (int) $t['year'] : null,
            'genre' => $t['genre'],
            'coverArt' => self::coverId($t['f_cover']),
            'size' => (int) $t['size'],
            'contentType' => (string) $t['content_type'],
            'suffix' => (string) $t['suffix'],
            'transcodedContentType' => $trans ? Stream::FORMATS[$trans]['type'] : null,
            'transcodedSuffix' => $trans,
            'duration' => (int) $t['duration_s'],
            'bitRate' => $t['bitrate_kbps'] !== null ? (int) $t['bitrate_kbps'] : null,
            'bitDepth' => $t['bit_depth'] !== null ? (int) $t['bit_depth'] : null,
            'samplingRate' => $t['sample_rate'] !== null ? (int) $t['sample_rate'] : null,
            'channelCount' => $t['channels'] !== null ? (int) $t['channels'] : null,
            'path' => ($t['f_path'] !== '' ? $t['f_path'] . '/' : '') . $t['filename'],
            'playCount' => (int) ($t['play_count'] ?? 0),
            'played' => self::date($t['last_played']),
            'discNumber' => $t['disc_no'] !== null ? (int) $t['disc_no'] : null,
            'created' => self::date($t['created_at']),
            'albumId' => $t['a_id'] !== null ? (string) $t['a_id'] : null,
            'artistId' => $t['a_artist_id'] !== null ? (string) $t['a_artist_id'] : null,
            'type' => 'music',
            'mediaType' => 'song',
            'isVideo' => false,
            'starred' => self::date($t['starred_at']),
            'userRating' => $t['rating'] !== null ? (int) $t['rating'] : null,
            'musicBrainzId' => $t['mb_track_id'],
            'sortName' => $t['title_sort'],
            'displayArtist' => $t['artist'] ?? $t['album_artist'],
            'displayComposer' => $t['composer'],
            'isrc' => $isrc,
            'replayGain' => $rg ?: null,
        ];
    }

    // --- Albums (ID3) and album folders -------------------------------------

    public static function albumFrom(): string
    {
        $u = self::$uid;
        return "FROM album a JOIN folder f ON f.id = a.folder_id
            LEFT JOIN star s ON s.user_id = $u AND s.kind = 'folder' AND s.ref_id = a.folder_id
            LEFT JOIN rating r ON r.user_id = $u AND r.kind = 'folder' AND r.ref_id = a.folder_id";
    }

    public static function albumVisible(?int $mf = null): string
    {
        return 'f.present = 1 AND a.song_count > 0 AND f.music_folder_id IN (' . self::mfIn($mf) . ')';
    }

    private static function albumCols(): string
    {
        $u = self::$uid;
        return "a.id, a.folder_id, a.name, a.artist, a.artist_id, a.year, a.genre, a.cover_id, a.song_count, a.duration_s, a.created_at,
            f.name AS f_name, f.parent_id AS f_parent, f.sort_name AS f_sort, s.starred_at, r.rating,
            (SELECT SUM(ps.play_count) FROM play_stat ps JOIN track t ON t.id = ps.track_id WHERE ps.user_id = $u AND t.folder_id = a.folder_id) AS play_count,
            (SELECT MAX(ps.last_played) FROM play_stat ps JOIN track t ON t.id = ps.track_id WHERE ps.user_id = $u AND t.folder_id = a.folder_id) AS played";
    }

    /** @return list<array> raw album rows */
    public static function albumRows(string $where, array $params = [], string $order = 'a.name', string $limit = '', string $join = '', ?int $mf = null): array
    {
        return Db::all('SELECT ' . self::albumCols() . ' ' . self::albumFrom() . " $join WHERE " . self::albumVisible($mf) . " AND ($where) ORDER BY $order $limit", $params);
    }

    /** AlbumID3 entry. */
    public static function album(array $a): array
    {
        return [
            'id' => (string) $a['id'],
            'name' => (string) $a['name'],
            'artist' => $a['artist'],
            'artistId' => $a['artist_id'] !== null ? (string) $a['artist_id'] : null,
            'coverArt' => self::coverId($a['cover_id']),
            'songCount' => (int) $a['song_count'],
            'duration' => (int) $a['duration_s'],
            'playCount' => (int) ($a['play_count'] ?? 0),
            'played' => self::date($a['played'] ?? null),
            'created' => self::date($a['created_at']),
            'year' => $a['year'] !== null ? (int) $a['year'] : null,
            'genre' => $a['genre'],
            'starred' => self::date($a['starred_at']),
            'userRating' => $a['rating'] !== null ? (int) $a['rating'] : null,
            'genres' => $a['genre'] !== null ? [['name' => $a['genre']]] : [],
        ];
    }

    /** The same album as a folder-view child (getAlbumList, getStarred, search2). */
    public static function albumDir(array $a): array
    {
        return [
            'id' => self::dirId((int) $a['folder_id']),
            'parent' => self::parentId($a['f_parent']),
            'isDir' => true,
            'title' => (string) $a['f_name'],
            'album' => (string) $a['name'],
            'artist' => $a['artist'],
            'year' => $a['year'] !== null ? (int) $a['year'] : null,
            'genre' => $a['genre'],
            'coverArt' => self::coverId($a['cover_id']),
            'playCount' => (int) ($a['play_count'] ?? 0),
            'created' => self::date($a['created_at']),
            'starred' => self::date($a['starred_at']),
            'userRating' => $a['rating'] !== null ? (int) $a['rating'] : null,
        ];
    }

    /** Parent dir id, or null for top-level folders (Subsonic shows no parent for them). */
    public static function parentId(mixed $parentId): ?string
    {
        static $roots = null;
        $roots ??= array_flip(array_map('intval', array_column(Db::all("SELECT id FROM folder WHERE path = ''"), 'id')));
        return $parentId === null || isset($roots[(int) $parentId]) ? null : self::dirId((int) $parentId);
    }

    // --- Artists (ID3) -----------------------------------------------------

    /** @return list<array> raw artist rows with visible album counts */
    public static function artistRows(string $where = '1', array $params = [], string $order = 'ar.sort_name', string $limit = '', ?int $mf = null): array
    {
        $u = self::$uid;
        return Db::all("SELECT ar.id, ar.name, ar.sort_name, ar.image_cover_id, COUNT(a.id) AS n, s.starred_at, r.rating
            FROM artist ar JOIN album a ON a.artist_id = ar.id JOIN folder f ON f.id = a.folder_id
            LEFT JOIN star s ON s.user_id = $u AND s.kind = 'artist' AND s.ref_id = ar.id
            LEFT JOIN rating r ON r.user_id = $u AND r.kind = 'artist' AND r.ref_id = ar.id
            WHERE " . self::albumVisible($mf) . " AND ($where)
            GROUP BY ar.id, ar.name, ar.sort_name, ar.image_cover_id, s.starred_at, r.rating ORDER BY $order $limit", $params);
    }

    public static function artist(array $r): array
    {
        return [
            'id' => (string) $r['id'],
            'name' => (string) $r['name'],
            'coverArt' => self::coverId($r['image_cover_id']),
            'albumCount' => (int) $r['n'],
            'starred' => self::date($r['starred_at']),
            'userRating' => $r['rating'] !== null ? (int) $r['rating'] : null,
            'sortName' => (string) $r['sort_name'],
        ];
    }

    // --- Folders -----------------------------------------------------------

    /** A visible folder row, with its album (if it holds tracks), or null. */
    public static function folder(int $id): ?array
    {
        $u = self::$uid;
        return Db::one('SELECT f.*, a.id AS a_id, a.name AS a_name, a.artist AS a_artist, a.year AS a_year, a.genre AS a_genre, s.starred_at, r.rating,
                (SELECT SUM(ps.play_count) FROM play_stat ps JOIN track t ON t.id = ps.track_id WHERE ps.user_id = ' . $u . ' AND t.folder_id = f.id) AS play_count
            FROM folder f LEFT JOIN album a ON a.folder_id = f.id
            LEFT JOIN star s ON s.user_id = ' . $u . " AND s.kind = 'folder' AND s.ref_id = f.id
            LEFT JOIN rating r ON r.user_id = $u AND r.kind = 'folder' AND r.ref_id = f.id
            WHERE f.id = ? AND f.present = 1 AND f.music_folder_id IN (" . self::mfIn() . ')', [$id]);
    }

    /** Child folders of a folder, as directory children: albums by year (as Subsonic), others by name. */
    public static function subfolders(string $where, array $params = [], string $order = 'COALESCE(a.year, 0), f.sort_name'): array
    {
        $u = self::$uid;
        $rows = Db::all('SELECT f.id, f.parent_id, f.name, f.cover_id, f.created_at, a.name AS a_name, a.artist AS a_artist, a.year AS a_year, a.genre AS a_genre,
                s.starred_at, r.rating,
                (SELECT SUM(ps.play_count) FROM play_stat ps JOIN track t ON t.id = ps.track_id WHERE ps.user_id = ' . $u . ' AND t.folder_id = f.id) AS play_count
            FROM folder f LEFT JOIN album a ON a.folder_id = f.id
            LEFT JOIN star s ON s.user_id = ' . $u . " AND s.kind = 'folder' AND s.ref_id = f.id
            LEFT JOIN rating r ON r.user_id = $u AND r.kind = 'folder' AND r.ref_id = f.id
            WHERE f.present = 1 AND f.music_folder_id IN (" . self::mfIn() . ") AND ($where) ORDER BY $order", $params);
        return array_map(static fn (array $f) => [
            'id' => self::dirId((int) $f['id']),
            'parent' => self::parentId($f['parent_id']),
            'isDir' => true,
            'title' => (string) $f['name'],
            'album' => $f['a_name'],
            'artist' => $f['a_artist'],
            'year' => $f['a_year'] !== null ? (int) $f['a_year'] : null,
            'genre' => $f['a_genre'],
            'coverArt' => self::coverId($f['cover_id']),
            'playCount' => (int) ($f['play_count'] ?? 0),
            'created' => self::date($f['created_at']),
            'starred' => self::date($f['starred_at']),
            'userRating' => $f['rating'] !== null ? (int) $f['rating'] : null,
        ], $rows);
    }

    /** Top-level folders ("artists" in folder view) as index artist entries. */
    public static function folderArtist(array $f): array
    {
        return [
            'id' => self::dirId((int) $f['id']),
            'name' => (string) $f['name'],
            'coverArt' => self::coverId($f['artist_image_id'] ?? $f['cover_id']),
            'starred' => self::date($f['starred_at'] ?? null),
            'userRating' => isset($f['rating']) ? (int) $f['rating'] : null,
        ];
    }
}
