<?php
declare(strict_types=1);

namespace Laf\Api;

use Laf\Db;

/** Album and song lists, starred, now playing, search. */
final class Lists
{
    private static function mf(Request $r): ?int
    {
        return $r->has('musicFolderId') && $r->get('musicFolderId') !== '' ? $r->int('musicFolderId', -1) : null;
    }

    /** @return list<array> album rows for getAlbumList / getAlbumList2 */
    private static function albumRowsFor(Request $r): array
    {
        $type = $r->require('type');
        $size = $r->int('size', 10, 1, 500);
        $offset = $r->int('offset', 0, 0);
        $limit = "LIMIT $size OFFSET $offset";
        $mf = self::mf($r);
        $u = Lib::$uid;
        $plays = "JOIN (SELECT t.folder_id, SUM(ps.play_count) AS n, MAX(ps.last_played) AS lp FROM play_stat ps JOIN track t ON t.id = ps.track_id
                   WHERE ps.user_id = $u GROUP BY t.folder_id) pl ON pl.folder_id = a.folder_id";
        return match ($type) {
            'random' => Lib::albumRows('1', [], 'RAND()', $limit, '', $mf),
            'newest' => Lib::albumRows('1', [], 'a.created_at DESC, a.id DESC', $limit, '', $mf),
            'alphabeticalByName' => Lib::albumRows('1', [], 'a.name, a.id', $limit, '', $mf),
            'alphabeticalByArtist' => Lib::albumRows('1', [], 'a.artist, a.year, a.name, a.id', $limit, '', $mf),
            'starred' => Lib::albumRows('s.starred_at IS NOT NULL', [], 's.starred_at DESC', $limit, '', $mf),
            'frequent' => Lib::albumRows('1', [], 'pl.n DESC, a.id', $limit, $plays, $mf),
            'recent' => Lib::albumRows('1', [], 'pl.lp DESC, a.id', $limit, $plays, $mf),
            'highest' => Lib::albumRows('1', [], 'hr.avg DESC, a.id', $limit,
                "JOIN (SELECT ref_id, AVG(rating) AS avg FROM rating WHERE kind = 'folder' GROUP BY ref_id) hr ON hr.ref_id = a.folder_id", $mf),
            'byYear' => self::byYear($r, $limit, $mf),
            'byGenre' => Lib::albumRows('a.genre = ?', [$r->require('genre')], 'a.name, a.id', $limit, '', $mf),
            default => throw new ApiError(ApiError::GENERIC, "Unknown list type: " . mb_substr($type, 0, 40)),
        };
    }

    private static function byYear(Request $r, string $limit, ?int $mf): array
    {
        $from = (int) $r->require('fromYear');
        $to = (int) $r->require('toYear');
        return $from <= $to
            ? Lib::albumRows('a.year BETWEEN ? AND ?', [$from, $to], 'a.year, a.name, a.id', $limit, '', $mf)
            : Lib::albumRows('a.year BETWEEN ? AND ?', [$to, $from], 'a.year DESC, a.name, a.id', $limit, '', $mf);
    }

    public static function albumList(Request $r): array
    {
        return ['albumList' => ['album' => array_map([Lib::class, 'albumDir'], self::albumRowsFor($r))]];
    }

    public static function albumList2(Request $r): array
    {
        return ['albumList2' => ['album' => array_map([Lib::class, 'album'], self::albumRowsFor($r))]];
    }

    private static function songFilters(Request $r): array
    {
        $w = ['1'];
        $p = [];
        if (($g = $r->get('genre')) !== null && $g !== '') {
            $w[] = 't.genre = ?';
            $p[] = $g;
        }
        if ($r->has('fromYear')) {
            $w[] = 't.year >= ?';
            $p[] = $r->int('fromYear');
        }
        if ($r->has('toYear')) {
            $w[] = 't.year <= ?';
            $p[] = $r->int('toYear');
        }
        if (($mf = self::mf($r)) !== null) {
            $w[] = 'f.music_folder_id = ?';
            $p[] = $mf;
        }
        return [implode(' AND ', $w), $p];
    }

    public static function randomSongs(Request $r): array
    {
        [$w, $p] = self::songFilters($r);
        // Not ORDER BY RAND() (sorts every visible row with all columns: ~360 ms on 38k
        // tracks). Fetch visible ids only, sample in PHP, then load just those songs.
        return ['randomSongs' => ['song' => Lib::songsByIds(Lib::randomSongIds($w, $p, $r->int('size', 10, 1, 500)))]];
    }

    public static function songsByGenre(Request $r): array
    {
        $r->require('genre');
        [$w, $p] = self::songFilters($r);
        $limit = 'LIMIT ' . $r->int('count', 10, 1, 500) . ' OFFSET ' . $r->int('offset', 0, 0);
        return ['songsByGenre' => ['song' => Lib::songs($w, $p, 't.album, t.folder_id, t.sort_key, t.filename', $limit)]];
    }

    public static function nowPlaying(): array
    {
        $rows = Db::all('SELECT np.user_id, np.client, np.track_id, np.started_at, u.username, TIMESTAMPDIFF(MINUTE, np.started_at, UTC_TIMESTAMP()) AS mins
            FROM now_playing np JOIN user u ON u.id = np.user_id JOIN track t ON t.id = np.track_id
            WHERE np.started_at > UTC_TIMESTAMP() - INTERVAL (t.duration_s + 600) SECOND
              AND (np.user_id = ? OR COALESCE(JSON_EXTRACT(u.settings_json, \'$.share_playing\'), true) = true)
            ORDER BY np.started_at DESC', [Lib::$uid]);
        $entries = [];
        foreach ($rows as $i => $np) {
            $song = Lib::songsByIds([(int) $np['track_id']])[0] ?? null;
            if ($song) {
                $entries[] = $song + ['username' => (string) $np['username'], 'minutesAgo' => (int) $np['mins'], 'playerId' => $i + 1, 'playerName' => (string) $np['client']];
            }
        }
        return ['nowPlaying' => ['entry' => $entries]];
    }

    public static function starred(Request $r): array
    {
        $mf = self::mf($r);
        $u = Lib::$uid;
        // Starred folders that aren't albums show as "artists" in folder view.
        $dirs = Db::all("SELECT f.id, f.name, f.cover_id, f.artist_image_id, s.starred_at, rt.rating FROM star s JOIN folder f ON f.id = s.ref_id
            LEFT JOIN album a ON a.folder_id = f.id LEFT JOIN rating rt ON rt.user_id = $u AND rt.kind = 'folder' AND rt.ref_id = f.id
            WHERE s.user_id = $u AND s.kind = 'folder' AND a.id IS NULL AND f.present = 1 AND f.music_folder_id IN (" . Lib::mfIn($mf) . ') ORDER BY s.starred_at DESC');
        return ['starred' => [
            'artist' => array_map([Lib::class, 'folderArtist'], $dirs),
            'album' => array_map([Lib::class, 'albumDir'], Lib::albumRows('s.starred_at IS NOT NULL', [], 's.starred_at DESC', '', '', $mf)),
            'song' => self::starredSongs($mf),
        ]];
    }

    public static function starred2(Request $r): array
    {
        $mf = self::mf($r);
        return ['starred2' => [
            'artist' => array_map([Lib::class, 'artist'], Lib::artistRows('s.starred_at IS NOT NULL', [], 's.starred_at DESC', '', $mf)),
            'album' => array_map([Lib::class, 'album'], Lib::albumRows('s.starred_at IS NOT NULL', [], 's.starred_at DESC', '', '', $mf)),
            'song' => self::starredSongs($mf),
        ]];
    }

    private static function starredSongs(?int $mf): array
    {
        return Lib::songs('s.starred_at IS NOT NULL' . ($mf !== null ? ' AND f.music_folder_id = ' . (int) $mf : ''), [], 's.starred_at DESC');
    }

    // --- Search ------------------------------------------------------------

    /**
     * Turn a query into SQL: every word must match. Plain words use the FULLTEXT index
     * (prefix match); words with inner punctuation fall back to LIKE.
     * @return array{0: string, 1: list<mixed>, 2: ?string} where, params, FULLTEXT expression
     */
    private static function terms(string $q, array $likeCols, ?string $ftCols): array
    {
        $q = trim($q);
        $q = trim($q, '"* ');
        if ($q === '') {
            return ['1', [], null];
        }
        $ft = [];
        $where = [];
        $params = [];
        foreach (preg_split('/\s+/u', $q) ?: [] as $word) {
            $clean = trim((string) preg_replace('/[+\-<>()~*"@]+/u', ' ', $word));
            if ($clean === '') {
                continue;
            }
            // FULLTEXT indexes every plain word (innodb_ft_min_token_size=1, stopwords off:
            // "Set up MySQL" in the install guide). Only words with inner punctuation (AC/DC, P!nk, blink-182),
            // which FULLTEXT would split, need LIKE.
            if ($ftCols !== null && preg_match('/^[\p{L}\p{N}]+$/u', $word)) {
                $ft[] = '+' . $clean . '*';
                continue;
            }
            $where[] = 'CONCAT_WS(\' \', ' . implode(', ', $likeCols) . ') LIKE ?';
            $params[] = '%' . addcslashes($word, '%_\\') . '%';
        }
        $expr = null;
        if ($ft) {
            $expr = implode(' ', $ft);
            array_unshift($where, "MATCH($ftCols) AGAINST (? IN BOOLEAN MODE)");
            array_unshift($params, $expr);
        }
        return [$where ? implode(' AND ', $where) : '1', $params, $expr];
    }

    private static function searchSongs(string $q, int $count, int $offset, ?int $mf): array
    {
        if ($count <= 0) {
            return [];
        }
        [$w, $p, $ft] = self::terms($q, ['t.title', 't.artist', 't.album_artist', 't.album', 't.composer', 't.genre', 't.label'],
            't.title, t.artist, t.album_artist, t.album, t.composer, t.genre, t.label');
        if ($mf !== null) {
            $w .= ' AND f.music_folder_id = ' . (int) $mf;
        }
        $order = 't.id';
        if ($ft !== null) {
            $order = 'MATCH(t.title, t.artist, t.album_artist, t.album, t.composer, t.genre, t.label) AGAINST (? IN BOOLEAN MODE) DESC, t.id';
            $p[] = $ft;
        }
        return Lib::songs($w, $p, $order, "LIMIT $count OFFSET $offset");
    }

    private static function searchAlbums(string $q, int $count, int $offset, ?int $mf): array
    {
        if ($count <= 0) {
            return [];
        }
        [$w, $p] = self::terms($q, ['a.name', 'a.artist', 'f.name'], null);
        return Lib::albumRows($w, $p, 'a.name, a.id', "LIMIT $count OFFSET $offset", '', $mf);
    }

    private static function counts(Request $r, string $k, int $default = 20): array
    {
        return [$r->int("{$k}Count", $default, 0, 500), $r->int("{$k}Offset", 0, 0)];
    }

    public static function search3(Request $r): array
    {
        $q = (string) $r->get('query', '');
        $mf = self::mf($r);
        [$ac, $ao] = self::counts($r, 'artist');
        [$bc, $bo] = self::counts($r, 'album');
        [$sc, $so] = self::counts($r, 'song');
        [$w, $p] = self::terms($q, ['ar.name'], null);
        return ['searchResult3' => [
            'artist' => $ac > 0 ? array_map([Lib::class, 'artist'], Lib::artistRows($w, $p, 'ar.sort_name, ar.id', "LIMIT $ac OFFSET $ao", $mf)) : [],
            'album' => array_map([Lib::class, 'album'], self::searchAlbums($q, $bc, $bo, $mf)),
            'song' => self::searchSongs($q, $sc, $so, $mf),
        ]];
    }

    public static function search2(Request $r): array
    {
        $q = (string) $r->get('query', '');
        $mf = self::mf($r);
        [$ac, $ao] = self::counts($r, 'artist');
        [$bc, $bo] = self::counts($r, 'album');
        [$sc, $so] = self::counts($r, 'song');
        // Folder view: "artists" are the top-level folders, matched on their names.
        $artists = [];
        if ($ac > 0) {
            [$w, $p] = self::terms($q, ['f.name'], null);
            $artists = Db::all("SELECT f.id, f.name, f.cover_id, f.artist_image_id FROM folder f JOIN folder pr ON pr.id = f.parent_id AND pr.path = ''
                WHERE f.present = 1 AND f.music_folder_id IN (" . Lib::mfIn($mf) . ") AND ($w) ORDER BY f.sort_name LIMIT $ac OFFSET $ao", $p);
        }
        return ['searchResult2' => [
            'artist' => array_map([Lib::class, 'folderArtist'], $artists),
            'album' => array_map([Lib::class, 'albumDir'], self::searchAlbums($q, $bc, $bo, $mf)),
            'song' => self::searchSongs($q, $sc, $so, $mf),
        ]];
    }

    /** Legacy search (API 1.0): songs only. */
    public static function search1(Request $r): array
    {
        $q = trim(implode(' ', array_filter([$r->get('any'), $r->get('artist'), $r->get('album'), $r->get('title')])));
        $count = $r->int('count', 20, 0, 500);
        $offset = $r->int('offset', 0, 0);
        $songs = $q === '' ? [] : self::searchSongs($q, $count, $offset, null);
        return ['searchResult' => ['offset' => $offset, 'totalHits' => count($songs) + $offset, 'match' => $songs]];
    }
}
