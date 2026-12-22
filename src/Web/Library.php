<?php
declare(strict_types=1);

namespace Laf\Web;

use Laf\Db;
use Laf\Slug;

/** Read-side queries for the web UI (folder-first, Subsonic 6.1 layout). */
final class Library
{
    /** Music folder ids the user may see. */
    public static function folders(int $userId): array
    {
        return array_map('intval', array_column(Db::all('SELECT uf.music_folder_id FROM user_folder uf JOIN music_folder m ON m.id = uf.music_folder_id WHERE uf.user_id = ? AND m.enabled = 1', [$userId]), 'music_folder_id'));
    }

    /**
     * Those of these tracks that are in the user's libraries, in the given order, repeats kept. For ids
     * sent by a browser. Files missing right now still count: a playlist keeps its place for them.
     */
    public static function ownIds(int $userId, array $trackIds): array
    {
        $ids = array_values(array_filter(array_map('intval', $trackIds), static fn ($x) => $x > 0));
        $ok = [];
        foreach (array_chunk(array_unique($ids), 1000) as $chunk) {
            $ok += array_column(Db::all('SELECT t.id FROM track t JOIN folder f ON f.id = t.folder_id WHERE t.id IN (' . implode(',', $chunk) . ')
                                         AND f.music_folder_id IN (' . self::in(self::folders($userId)) . ')'), 'id', 'id');
        }
        return array_values(array_filter($ids, static fn ($t) => isset($ok[$t])));
    }

    private static array $libCache = [];

    /** Libraries the user may use, in config order (see \Laf\Libraries: one may span several paths). */
    public static function libraries(int $userId): array
    {
        return self::$libCache[$userId] ??= \Laf\Libraries::forUser($userId);
    }

    /**
     * The library the index, home lists and search target: the user's choice (personal
     * setting 'library', set by the switcher), else their first. Null if they have none.
     */
    public static function current(int $userId): ?array
    {
        $libs = self::libraries($userId);
        $want = (int) (json_decode((string) Db::value('SELECT settings_json FROM user WHERE id = ?', [$userId]), true)['library'] ?? 0);
        foreach ($libs as $l) {
            if ($l['id'] === $want) {
                return $l;
            }
        }
        return $libs[0] ?? null;
    }

    /** An additional library by URL slug, if the user may use it. */
    public static function extraBySlug(int $userId, string $slug): ?array
    {
        foreach (self::libraries($userId) as $l) {
            if ($l['kind'] === 'extra' && $l['slug'] === $slug) {
                return $l;
            }
        }
        return null;
    }

    private static function in(array $ids): string
    {
        return $ids ? implode(',', array_map('intval', $ids)) : '0';
    }

    /** Top-level folders of the user's music folders, grouped by index letter (cached in APCu). */
    public static function index(int $userId, ?array $lib = null): array
    {
        $lib ??= self::current($userId);
        if ($lib === null) {
            return [];
        }
        $stamp = (string) Db::value('SELECT MAX(finished_at) FROM scan_run WHERE outcome = ?', ['ok']);
        $key = 'ts:index3:' . $lib['id'] . ':' . $stamp;   // index2: '#' first; index3: per library
        if (function_exists('apcu_fetch') && is_array($hit = apcu_fetch($key))) {
            return $hit;
        }
        // Main libraries: top-level folders. Additional libraries: artists from tags.
        $rows = $lib['kind'] === 'extra'
            ? Db::all('SELECT id, name, sort_name, url_path FROM lib_artist WHERE music_folder_id = ? AND album_count > 0 ORDER BY sort_name', [$lib['id']])
            : Db::all('SELECT c.id, c.name, c.sort_name, c.url_path FROM folder r JOIN folder c ON c.parent_id = r.id
                       WHERE r.parent_id IS NULL AND r.music_folder_id IN (' . self::in($lib['mf_ids']) . ') AND c.present = 1 ORDER BY c.sort_name');
        $out = [];
        foreach ($rows as $r) {
            $out[Slug::letter((string) $r['sort_name'])][] = $r;
        }
        // Numbered artists (10cc, 2Pac, 30 Seconds To Mars…) first, then A–Z.
        uksort($out, static fn ($a, $b) => ($b === '#') <=> ($a === '#') ?: strcmp($a, $b));
        if (function_exists('apcu_store')) {
            apcu_store($key, $out, 3600);
        }
        return $out;
    }

    /** Does an additional library have any subfolders? (A flat one gets no folder view links.) */
    public static function hasFolders(array $lib): bool
    {
        return (bool) Db::value('SELECT 1 FROM folder r JOIN folder c ON c.parent_id = r.id
                                 WHERE r.parent_id IS NULL AND r.music_folder_id IN (' . self::in($lib['mf_ids']) . ') AND c.present = 1 LIMIT 1');
    }

    /**
     * Sidebar folder index for an additional library ("Browse folders"
     * switches the left index to folders): top-level folders of every path of the
     * library, A–Z like the artist index. A flat library gets its root only.
     */
    public static function folderIndex(array $lib): array
    {
        $in = self::in($lib['mf_ids']);
        $rows = Db::all("SELECT c.id, c.name, c.sort_name, c.url_path FROM folder r JOIN folder c ON c.parent_id = r.id
                         WHERE r.parent_id IS NULL AND r.music_folder_id IN ($in) AND c.present = 1 ORDER BY c.sort_name");
        $out = [];
        foreach ($rows as $r) {
            $out[Slug::letter((string) $r['sort_name'])][] = $r;
        }
        uksort($out, static fn ($a, $b) => ($b === '#') <=> ($a === '#') ?: strcmp($a, $b));
        // Loose files at the top of each path (or a flat library): one entry per path.
        $roots = Db::all("SELECT r.url_path, m.path, r.track_count FROM folder r JOIN music_folder m ON m.id = r.music_folder_id
                          WHERE r.parent_id IS NULL AND r.music_folder_id IN ($in) AND r.present = 1 AND r.track_count > 0 ORDER BY m.sort_order");
        if ($roots) {
            $multi = count($lib['mf_ids']) > 1;
            $out = ['📁' => array_map(static fn ($r) => ['name' => $multi ? basename((string) $r['path']) . ' (loose files)' : 'All files', 'url_path' => $r['url_path']], $roots)] + $out;
        }
        return $out;
    }

    /** A folder by its URL path (or a 301 target from folder_slug_old). */
    public static function folderByUrl(string $urlPath, int $userId): array
    {
        $mfs = self::in(self::folders($userId));
        $f = Db::one("SELECT * FROM folder WHERE url_hash = ? AND present = 1 AND music_folder_id IN ($mfs)", [sha1($urlPath, true)]);
        if ($f) {
            return ['folder' => $f];
        }
        $old = Db::one("SELECT f.url_path FROM folder_slug_old o JOIN folder f ON f.id = o.folder_id WHERE o.url_hash = ? AND f.present = 1 AND f.music_folder_id IN ($mfs)", [sha1($urlPath, true)]);
        return $old ? ['redirect' => '/' . $old['url_path']] : [];
    }

    /** Breadcrumb from the music-folder root down to (not including) this folder. */
    public static function crumbs(array $folder): array
    {
        $out = [];
        $pid = $folder['parent_id'];
        while ($pid !== null) {
            $p = Db::one('SELECT id, parent_id, name, url_path FROM folder WHERE id = ?', [$pid]);
            if (!$p) {
                break;
            }
            array_unshift($out, $p);
            $pid = $p['parent_id'];
        }
        return $out;
    }

    /** Subfolders with cover, year (from the album) and track counts. */
    public static function children(int $folderId): array
    {
        return Db::all('SELECT f.id, f.name, f.sort_name, f.url_path, f.cover_id, cv.sha1, a.year, a.artist, a.song_count, a.duration_s
                        FROM folder f LEFT JOIN cover cv ON cv.id = f.cover_id LEFT JOIN album a ON a.folder_id = f.id
                        WHERE f.parent_id = ? AND f.present = 1 ORDER BY f.sort_name', [$folderId]);
    }

    /** Tracks of a folder in album order, with the user's star / play count. */
    /** Folder view sort orders (additional libraries). */
    public const FOLDER_SORTS = ['file' => 'File name', 'title' => 'Title', 'artist' => 'Artist'];

    /** @param ?string $sort a FOLDER_SORTS key (additional libraries' folder view), null = album order */
    public static function tracks(int $folderId, int $userId, ?string $sort = null, int $limit = 0, int $offset = 0): array
    {
        $order = match ($sort) {
            'file' => 't.filename',
            'title' => 't.title, t.artist, t.filename',
            'artist' => "COALESCE(t.artist, '') = '', t.artist, t.title, t.filename",   // no artist last
            default => 't.sort_key, t.filename',
        };
        return Db::all('SELECT t.id, t.title, t.artist, t.album_artist, t.album, t.track_no, t.disc_no, t.year, t.genre, t.duration_s, t.bitrate_kbps,
                               t.sample_rate, t.bit_depth, t.suffix, t.size, t.codec, t.filename, t.sort_key,
                               s.starred_at, COALESCE(ps.play_count, 0) AS plays
                        FROM track t
                        LEFT JOIN star s ON s.user_id = ? AND s.kind = \'track\' AND s.ref_id = t.id
                        LEFT JOIN play_stat ps ON ps.user_id = ? AND ps.track_id = t.id
                        WHERE t.folder_id = ? AND t.present = 1 ORDER BY ' . $order
                        . ($limit > 0 ? ' LIMIT ' . $limit . ' OFFSET ' . max(0, $offset) : ''), [$userId, $userId, $folderId]);
    }

    public static function album(int $folderId): ?array
    {
        return Db::one('SELECT a.*, cv.sha1 FROM album a LEFT JOIN cover cv ON cv.id = a.cover_id WHERE a.folder_id = ?', [$folderId]);
    }

    public static function coverSha(?int $coverId): ?string
    {
        return $coverId ? (Db::value('SELECT sha1 FROM cover WHERE id = ?', [$coverId]) ?: null) : null;
    }

    /** Folder-level play summary: total plays and last played by this user. */
    public static function folderPlays(int $folderId, int $userId): array
    {
        return Db::one('SELECT COALESCE(SUM(ps.play_count),0) plays, MAX(ps.last_played) last FROM play_stat ps JOIN track t ON t.id = ps.track_id WHERE t.folder_id = ? AND ps.user_id = ?', [$folderId, $userId]) ?? ['plays' => 0, 'last' => null];
    }

    /** Home album lists (Subsonic tabs). @return list<array> albums with folder url + cover */
    public static function albumList(string $type, int $userId, int $limit, int $offset): array
    {
        $lib = self::current($userId);
        if ($lib === null) {
            return [];
        }
        if ($lib['kind'] === 'extra') {
            return self::libAlbumList($type, $userId, (int) $lib['id'], $limit, $offset);
        }
        $mfs = self::in($lib['mf_ids']);
        $base = "SELECT a.id, a.name, a.artist, a.year, a.created_at, f.url_path, f.name AS folder_name, cv.sha1
                 FROM album a JOIN folder f ON f.id = a.folder_id LEFT JOIN cover cv ON cv.id = a.cover_id";
        $vis = "f.present = 1 AND f.music_folder_id IN ($mfs)";
        $lim = 'LIMIT ' . (int) $limit . ' OFFSET ' . (int) $offset;
        return match ($type) {
            'recently-added' => Db::all("$base WHERE $vis ORDER BY a.created_at DESC, a.id DESC $lim"),
            'random' => self::randomAlbums($base, $vis, $limit),
            'most-played' => Db::all("$base JOIN (SELECT t.folder_id, SUM(ps.play_count) n FROM play_stat ps JOIN track t ON t.id = ps.track_id WHERE ps.user_id = ? GROUP BY t.folder_id) p ON p.folder_id = a.folder_id WHERE $vis ORDER BY p.n DESC $lim", [$userId]),
            'recently-played' => Db::all("$base JOIN (SELECT t.folder_id, MAX(ps.last_played) l FROM play_stat ps JOIN track t ON t.id = ps.track_id WHERE ps.user_id = ? GROUP BY t.folder_id) p ON p.folder_id = a.folder_id WHERE $vis ORDER BY p.l DESC $lim", [$userId]),
            'starred' => Db::all("$base JOIN star s ON s.user_id = ? AND s.kind = 'folder' AND s.ref_id = a.folder_id WHERE $vis ORDER BY s.starred_at DESC $lim", [$userId]),
            'a-z' => Db::all("$base WHERE $vis ORDER BY a.name, a.id $lim"),
            'by-artist' => Db::all("$base WHERE $vis ORDER BY a.artist, a.year, a.name $lim"),
            default => [],
        };
    }

    /** Home lists for an additional library (tag albums; no album stars there). */
    private static function libAlbumList(string $type, int $userId, int $mfId, int $limit, int $offset): array
    {
        $base = "SELECT a.id, a.name, ar.name AS artist, a.year, a.created_at, a.url_path, a.name AS folder_name, cv.sha1
                 FROM lib_album a JOIN lib_artist ar ON ar.id = a.lib_artist_id LEFT JOIN cover cv ON cv.id = a.cover_id";
        $vis = 'a.song_count > 0 AND a.music_folder_id = ' . $mfId;
        $lim = 'LIMIT ' . (int) $limit . ' OFFSET ' . (int) $offset;
        $played = static fn (string $agg) => "JOIN (SELECT t.lib_album_id, $agg v FROM play_stat ps JOIN track t ON t.id = ps.track_id WHERE ps.user_id = ? AND t.lib_album_id IS NOT NULL GROUP BY t.lib_album_id) p ON p.lib_album_id = a.id";
        return match ($type) {
            'recently-added' => Db::all("$base WHERE $vis ORDER BY a.created_at DESC, a.id DESC $lim"),
            'random' => (static function () use ($base, $vis, $limit): array {
                $ids = array_map('intval', array_column(Db::all("SELECT a.id FROM lib_album a WHERE $vis"), 'id'));
                if (!$ids) {
                    return [];
                }
                $pick = (array) array_rand(array_flip($ids), min($limit, count($ids)));
                shuffle($pick);
                $by = array_column(Db::all("$base WHERE a.id IN (" . implode(',', $pick) . ')'), null, 'id');
                return array_values(array_filter(array_map(static fn ($i) => $by[$i] ?? null, $pick)));
            })(),
            'most-played' => Db::all("$base " . $played('SUM(ps.play_count)') . " WHERE $vis ORDER BY p.v DESC $lim", [$userId]),
            'recently-played' => Db::all("$base " . $played('MAX(ps.last_played)') . " WHERE $vis ORDER BY p.v DESC $lim", [$userId]),
            'a-z' => Db::all("$base WHERE $vis ORDER BY a.sort_name, a.id $lim"),
            'by-artist' => Db::all("$base WHERE $vis ORDER BY ar.sort_name, a.year, a.sort_name $lim"),
            default => [],
        };
    }

    private static function randomAlbums(string $base, string $vis, int $limit): array
    {
        $ids = array_map('intval', array_column(Db::all("SELECT a.id FROM album a JOIN folder f ON f.id = a.folder_id WHERE $vis"), 'id'));
        if (!$ids) {
            return [];
        }
        $pick = (array) array_rand(array_flip($ids), min($limit, count($ids)));
        shuffle($pick);
        $rows = Db::all("$base WHERE a.id IN (" . implode(',', $pick) . ')');
        $by = array_column($rows, null, 'id');
        return array_values(array_filter(array_map(static fn ($i) => $by[$i] ?? null, $pick)));
    }

    // --- Track rows from anywhere (search, starred, playlists) -------------------

    /**
     * Visible tracks with their folder url + cover, the user's star and play count.
     * @param string $where SQL over t (track), f (folder); $order e.g. 't.sort_key'
     */
    /** @param ?list<int> $onlyFolders restrict to these music folders (a library's), still within the user's access */
    public static function trackRows(int $userId, string $where, array $params, string $order, string $limit = '', string $join = '', string $extraCols = '', ?array $onlyFolders = null): array
    {
        $mine = self::folders($userId);
        $mfs = self::in($onlyFolders !== null ? array_values(array_intersect($mine, $onlyFolders)) : $mine);
        // Tracks of additional libraries link to (and show the cover of) their tag album.
        return Db::all("SELECT t.id, t.title, t.artist, t.album_artist, t.album, t.track_no, t.disc_no, t.year, t.genre, t.duration_s, t.bitrate_kbps,
                               t.sample_rate, t.bit_depth, t.suffix, t.size, t.codec, t.filename, t.sort_key, t.folder_id,
                               COALESCE(la.url_path, f.url_path) AS url_path, COALESCE(la.name, f.name) AS folder_name, COALESCE(lcv.sha1, cv.sha1) AS sha1,
                               s.starred_at, COALESCE(ps.play_count, 0) AS plays $extraCols
                        FROM track t JOIN folder f ON f.id = t.folder_id LEFT JOIN cover cv ON cv.id = f.cover_id
                        LEFT JOIN lib_album la ON la.id = t.lib_album_id LEFT JOIN cover lcv ON lcv.id = la.cover_id
                        LEFT JOIN star s ON s.user_id = ? AND s.kind = 'track' AND s.ref_id = t.id
                        LEFT JOIN play_stat ps ON ps.user_id = ? AND ps.track_id = t.id
                        $join
                        WHERE t.present = 1 AND f.present = 1 AND f.music_folder_id IN ($mfs) AND ($where)
                        ORDER BY $order $limit", array_merge([$userId, $userId], $params));
    }

    /** Songs of a folder and everything below it (multi-disc albums keep CD1/, CD2/). */
    public static function tracksBelow(int $folderId, int $userId, int $limit, bool $random = false): array
    {
        $f = Db::one('SELECT id, music_folder_id, path FROM folder WHERE id = ? AND present = 1', [$folderId]);
        if (!$f) {
            return [];
        }
        $like = $f['path'] === '' ? '%' : addcslashes((string) $f['path'], '%_\\') . '/%';
        return self::trackRows($userId, '(f.id = ? OR (f.music_folder_id = ? AND f.path LIKE ?))', [$folderId, $f['music_folder_id'], $like],
            $random ? 'RAND()' : 'f.path, t.sort_key, t.filename', 'LIMIT ' . $limit);
    }

    /** Player objects for rows from trackRows() (each row carries its own folder/cover). */
    public static function playerTracksFromRows(array $rows): array
    {
        return array_map(static function ($t) {
            $sha = $t['sha1'] ?? null;
            return [
                'id' => (int) $t['id'], 'format' => (string) $t['suffix'], 'duration' => (int) $t['duration_s'],
                'sampleRate' => $t['sample_rate'] ? (int) $t['sample_rate'] : null,
                'title' => (string) $t['title'], 'artist' => (string) ($t['artist'] ?? ''), 'album' => (string) ($t['album'] ?? $t['folder_name']),
                'artwork' => $sha ? [['src' => "/cover/$sha/300", 'sizes' => '300x300', 'type' => 'image/jpeg']] : [],
                'cover' => $sha ? "/cover/$sha/80" : null, 'url' => '/' . $t['url_path'], 'starred' => $t['starred_at'] !== null,
            ];
        }, $rows);
    }

    /**
     * Search: every word must match. Plain words use FULLTEXT (prefix, min token 1, no
     * stopwords: "Set up MySQL" in the install guide); words with inner punctuation (AC/DC, P!nk) use LIKE.
     * @return array{0:string,1:array}
     */
    private static function terms(string $q, string $ftCols, array $likeCols): array
    {
        $ft = [];
        $where = [];
        $params = [];
        foreach (preg_split('/\s+/u', trim($q)) ?: [] as $w) {
            $w = trim($w, "\"'*+-<>()~@ ");
            if ($w === '') {
                continue;
            }
            if (preg_match('/^[\p{L}\p{N}]+$/u', $w)) {
                $ft[] = '+' . $w . '*';
            } else {
                $where[] = 'CONCAT_WS(\' \', ' . implode(', ', $likeCols) . ') LIKE ?';
                $params[] = '%' . addcslashes($w, '%_\\') . '%';
            }
        }
        if ($ft) {
            array_unshift($where, "MATCH($ftCols) AGAINST (? IN BOOLEAN MODE)");
            array_unshift($params, implode(' ', $ft));
        }
        return [$where ? implode(' AND ', $where) : '0', $params];
    }

    /** @return array{folders:list<array>, albums:list<array>, songs:list<array>} */
    public static function search(string $q, int $userId): array
    {
        $lib = self::current($userId);
        if ($lib === null) {
            return ['folders' => [], 'albums' => [], 'songs' => []];
        }
        if ($lib['kind'] === 'extra') {
            return self::libSearch($q, $userId, $lib);
        }
        $mfs = self::in($lib['mf_ids']);
        // Folders: name LIKE every word (artist and other top-level folders first).
        $fw = [];
        $fp = [];
        // Word-prefix match (like FULLTEXT): "ac" finds "AC/DC", not "Nickelback" or "[FLAC]".
        foreach (preg_split('/\s+/u', trim($q)) ?: [] as $w) {
            if ($w !== '') {
                $fw[] = 'f.name REGEXP ?';
                $fp[] = '(^|[^[:alnum:]])' . preg_quote($w);
            }
        }
        $folders = $fw ? Db::all("SELECT f.id, f.name, f.url_path, cv.sha1, (p.parent_id IS NULL) AS top FROM folder f JOIN folder p ON p.id = f.parent_id LEFT JOIN cover cv ON cv.id = COALESCE(f.artist_image_id, f.cover_id)
                                  WHERE f.present = 1 AND f.track_count = 0 AND f.music_folder_id IN ($mfs) AND " . implode(' AND ', $fw) . ' ORDER BY top DESC, f.sort_name LIMIT 12', $fp) : [];
        [$aw, $ap] = self::terms($q, 'a.name, a.artist', ['a.name', 'a.artist', 'f.name']);
        $albums = Db::all("SELECT a.id, a.name, a.artist, a.year, f.url_path, cv.sha1 FROM album a JOIN folder f ON f.id = a.folder_id LEFT JOIN cover cv ON cv.id = a.cover_id
                           WHERE f.present = 1 AND f.music_folder_id IN ($mfs) AND ($aw) ORDER BY a.name LIMIT 30", $ap);
        [$sw, $sp] = self::terms($q, 't.title, t.artist, t.album_artist, t.album, t.composer, t.genre, t.label', ['t.title', 't.artist', 't.album_artist', 't.album']);
        $songs = self::trackRows($userId, $sw, $sp, 't.title, t.artist', 'LIMIT 100', '', '', $lib['mf_ids']);
        return ['folders' => $folders, 'albums' => $albums, 'songs' => $songs];
    }

    /** Search an additional library: artists and albums from tags, songs. */
    private static function libSearch(string $q, int $userId, array $lib): array
    {
        $mfId = (int) $lib['id'];
        $fw = [];
        $fp = [];
        foreach (preg_split('/\s+/u', trim($q)) ?: [] as $w) {
            if ($w !== '') {
                $fw[] = 'ar.name REGEXP ?';
                $fp[] = '(^|[^[:alnum:]])' . preg_quote($w);
            }
        }
        $artists = $fw ? Db::all('SELECT ar.id, ar.name, ar.url_path, cv.sha1, 1 AS top FROM lib_artist ar LEFT JOIN cover cv ON cv.id = ar.cover_id
                                  WHERE ar.music_folder_id = ? AND ar.album_count > 0 AND ' . implode(' AND ', $fw) . ' ORDER BY ar.sort_name LIMIT 12', array_merge([$mfId], $fp)) : [];
        [$aw, $ap] = self::terms($q, 'a.name', ['a.name', 'ar.name']);
        $albums = Db::all("SELECT a.id, a.name, ar.name AS artist, a.year, a.url_path, cv.sha1 FROM lib_album a JOIN lib_artist ar ON ar.id = a.lib_artist_id LEFT JOIN cover cv ON cv.id = a.cover_id
                           WHERE a.music_folder_id = ? AND a.song_count > 0 AND ($aw) ORDER BY a.sort_name LIMIT 30", array_merge([$mfId], $ap));
        // Album words may also be artist words ("3 doors down away"): match albums on either.
        if (!$albums) {
            [$aw2, $ap2] = self::terms($q, 'ar.name', ['a.name', 'ar.name']);
            $albums = Db::all("SELECT a.id, a.name, ar.name AS artist, a.year, a.url_path, cv.sha1 FROM lib_album a JOIN lib_artist ar ON ar.id = a.lib_artist_id LEFT JOIN cover cv ON cv.id = a.cover_id
                               WHERE a.music_folder_id = ? AND a.song_count > 0 AND ($aw2) ORDER BY ar.sort_name, a.year LIMIT 30", array_merge([$mfId], $ap2));
        }
        [$sw, $sp] = self::terms($q, 't.title, t.artist, t.album_artist, t.album, t.composer, t.genre, t.label', ['t.title', 't.artist', 't.album_artist', 't.album']);
        $songs = self::trackRows($userId, $sw, $sp, 't.title, t.artist', 'LIMIT 100', '', '', $lib['mf_ids']);
        // File names too: tags are often missing or wrong. Every word
        // must appear in the file name; tag matches first, then file-name-only matches.
        $fw = [];
        $fp = [];
        foreach (preg_split('/\s+/u', trim($q)) ?: [] as $w) {
            $w = trim($w);
            if ($w !== '') {
                $fw[] = 't.filename LIKE ?';
                $fp[] = '%' . addcslashes($w, '%_\\') . '%';
            }
        }
        if ($fw && count($songs) < 100) {
            $seen = array_flip(array_column($songs, 'id'));
            foreach (self::trackRows($userId, implode(' AND ', $fw), $fp, 't.filename', 'LIMIT 100', '', '', $lib['mf_ids']) as $r) {
                if (!isset($seen[$r['id']]) && count($songs) < 100) {
                    $songs[] = $r;
                }
            }
        }
        return ['folders' => $artists, 'albums' => $albums, 'songs' => $songs];
    }

    // --- Additional libraries: tag artists and albums ------------------------

    public static function libArtist(int $mfId, string $slug): ?array
    {
        return Db::one('SELECT ar.*, cv.sha1 FROM lib_artist ar LEFT JOIN cover cv ON cv.id = ar.cover_id WHERE ar.music_folder_id = ? AND ar.slug = ? AND ar.album_count > 0', [$mfId, $slug]);
    }

    public static function libAlbums(int $artistId): array
    {
        return Db::all('SELECT a.id, a.name, a.year, a.url_path, a.song_count, cv.sha1 FROM lib_album a LEFT JOIN cover cv ON cv.id = a.cover_id
                        WHERE a.lib_artist_id = ? AND a.song_count > 0 ORDER BY a.year IS NULL, a.year, a.sort_name', [$artistId]);
    }

    public static function libAlbum(int $mfId, int $artistId, string $slug): ?array
    {
        return Db::one('SELECT a.*, cv.sha1 FROM lib_album a LEFT JOIN cover cv ON cv.id = a.cover_id WHERE a.music_folder_id = ? AND a.lib_artist_id = ? AND a.slug = ? AND a.song_count > 0', [$mfId, $artistId, $slug]);
    }

    /** Tracks of a tag album in disc/track order. */
    public static function libTracks(int $albumId, int $userId, array $mfIds): array
    {
        return self::trackRows($userId, 't.lib_album_id = ?', [$albumId], 'COALESCE(t.disc_no, 0), COALESCE(t.track_no, 0), t.title', '', '', '', $mfIds);
    }

    /** Starred folders/albums (as cards) and starred tracks. */
    public static function starred(int $userId): array
    {
        $mfs = self::in(self::folders($userId));
        $folders = Db::all("SELECT f.id, f.name, f.url_path, cv.sha1, a.artist, a.year FROM star s JOIN folder f ON f.id = s.ref_id LEFT JOIN cover cv ON cv.id = f.cover_id LEFT JOIN album a ON a.folder_id = f.id
                            WHERE s.user_id = ? AND s.kind = 'folder' AND f.present = 1 AND f.music_folder_id IN ($mfs) ORDER BY s.starred_at DESC", [$userId]);
        $songs = self::trackRows($userId, 's.starred_at IS NOT NULL', [], 's.starred_at DESC');
        return ['folders' => $folders, 'songs' => $songs];
    }

    /** Who is playing what (last 30 minutes), newest first. */
    public static function nowPlaying(int $userId): array
    {
        $mfs = self::in(self::folders($userId));
        return Db::all("SELECT u.username, n.client, n.started_at, t.id, t.title, t.artist, t.album, t.duration_s, COALESCE(la.url_path, f.url_path) AS url_path, COALESCE(lcv.sha1, cv.sha1) AS sha1
                        FROM now_playing n JOIN user u ON u.id = n.user_id JOIN track t ON t.id = n.track_id JOIN folder f ON f.id = t.folder_id
                        LEFT JOIN cover cv ON cv.id = f.cover_id LEFT JOIN lib_album la ON la.id = t.lib_album_id LEFT JOIN cover lcv ON lcv.id = la.cover_id
                        WHERE n.started_at > UTC_TIMESTAMP() - INTERVAL 30 MINUTE AND f.music_folder_id IN ($mfs)
                          AND (n.user_id = ? OR COALESCE(JSON_EXTRACT(u.settings_json, '$.share_playing'), true) = true)
                        ORDER BY n.started_at DESC", [$userId]);
    }

    /** Player track objects. */
    public static function playerTracks(array $tracks, ?string $coverSha, array $folder): array
    {
        $art = $coverSha ? [['src' => "/cover/$coverSha/300", 'sizes' => '300x300', 'type' => 'image/jpeg']] : [];
        return array_map(static fn ($t) => [
            'id' => (int) $t['id'],
            'format' => (string) $t['suffix'],
            'duration' => (int) $t['duration_s'],
            'sampleRate' => $t['sample_rate'] ? (int) $t['sample_rate'] : null,
            'title' => (string) $t['title'],
            'artist' => (string) ($t['artist'] ?? ''),
            'album' => (string) ($t['album'] ?? $folder['name']),
            'artwork' => $art,
            'cover' => $coverSha ? "/cover/$coverSha/80" : null,
            'url' => '/' . $folder['url_path'],
            'starred' => $t['starred_at'] !== null,
        ], $tracks);
    }
}
