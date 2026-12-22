<?php
declare(strict_types=1);

namespace Laf\Api;

use Laf\Db;
use Laf\Slug;

/** Browsing: the real folder tree (getIndexes / getMusicDirectory) and the ID3 views. */
final class Browse
{
    /** Slug::sortName drops these (leading articles are ignored). */
    public const IGNORED_ARTICLES = 'The A An';

    public static function musicFolders(): array
    {
        $rows = Db::all('SELECT id, name FROM music_folder WHERE id IN (' . Lib::mfIn() . ') ORDER BY sort_order, id');
        return ['musicFolders' => ['musicFolder' => array_map(static fn ($m) => ['id' => (int) $m['id'], 'name' => (string) $m['name']], $rows)]];
    }

    private static function mfParam(Request $r): ?int
    {
        return $r->has('musicFolderId') && $r->get('musicFolderId') !== '' ? $r->int('musicFolderId', -1) : null;
    }

    /** When the visible library last changed, in ms (for ifModifiedSince). */
    private static function lastModified(): int
    {
        $t = Db::value("SELECT UNIX_TIMESTAMP(MAX(finished_at)) FROM scan_run WHERE outcome = 'ok'
                        AND (folders_changed + tracks_added + tracks_changed + tracks_missing) > 0");
        $t ??= Db::value('SELECT UNIX_TIMESTAMP(MAX(created_at)) FROM folder');
        return (int) round((float) $t * 1000);
    }

    /** Group rows by index letter: A–Z in order, then '#'. */
    private static function byLetter(array $rows, callable $entry): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[Slug::letter((string) $row['sort_name'])][] = $entry($row);
        }
        uksort($groups, static fn ($a, $b) => ($a === '#') <=> ($b === '#') ?: strcmp($a, $b));
        $out = [];
        foreach ($groups as $letter => $items) {
            $out[] = ['name' => (string) $letter, 'artist' => $items];
        }
        return $out;
    }

    public static function indexes(Request $r): array
    {
        $mf = self::mfParam($r);
        $last = self::lastModified();
        $head = ['lastModified' => $last, 'ignoredArticles' => self::IGNORED_ARTICLES];
        if ($r->has('ifModifiedSince') && $r->int('ifModifiedSince') >= $last) {
            return ['indexes' => $head];
        }
        $u = Lib::$uid;
        $rows = Db::all("SELECT f.id, f.name, f.sort_name, f.cover_id, f.artist_image_id, s.starred_at, r.rating
            FROM folder f JOIN folder p ON p.id = f.parent_id AND p.path = ''
            LEFT JOIN star s ON s.user_id = $u AND s.kind = 'folder' AND s.ref_id = f.id
            LEFT JOIN rating r ON r.user_id = $u AND r.kind = 'folder' AND r.ref_id = f.id
            WHERE f.present = 1 AND f.music_folder_id IN (" . Lib::mfIn($mf) . ') ORDER BY f.sort_name, f.name');
        $mfWhere = $mf !== null ? ' AND f.music_folder_id = ' . (int) $mf : '';
        return ['indexes' => $head + [
            'index' => self::byLetter($rows, [Lib::class, 'folderArtist']),
            'child' => Lib::songs("f.path = ''$mfWhere"),
        ]];
    }

    public static function directory(Request $r): array
    {
        $id = Lib::parseDir($r->require('id'), true);
        $f = $id !== null ? Lib::folder($id) : null;
        if (!$f) {
            throw ApiError::notFound('Directory not found');
        }
        $name = $f['path'] === '' ? (string) Db::value('SELECT name FROM music_folder WHERE id = ?', [$f['music_folder_id']]) : (string) $f['name'];
        return ['directory' => [
            'id' => Lib::dirId($id),
            'parent' => Lib::parentId($f['parent_id']),
            'name' => $name,
            'starred' => Lib::date($f['starred_at']),
            'userRating' => $f['rating'] !== null ? (int) $f['rating'] : null,
            'playCount' => (int) ($f['play_count'] ?? 0),
            'child' => array_merge(Lib::subfolders('f.parent_id = ?', [$id]), Lib::songs('t.folder_id = ?', [$id])),
        ]];
    }

    public static function genres(): array
    {
        $rows = Db::all('SELECT t.genre, COUNT(*) AS songs, COUNT(DISTINCT t.folder_id) AS albums FROM track t JOIN folder f ON f.id = t.folder_id
                         WHERE ' . Lib::songVisible() . " AND t.genre IS NOT NULL AND t.genre <> '' GROUP BY t.genre ORDER BY t.genre");
        return ['genres' => ['genre' => array_map(static fn ($g) => ['songCount' => (int) $g['songs'], 'albumCount' => (int) $g['albums'], '#text' => (string) $g['genre']], $rows)]];
    }

    public static function artists(Request $r): array
    {
        $rows = Lib::artistRows(mf: self::mfParam($r));
        return ['artists' => ['ignoredArticles' => self::IGNORED_ARTICLES, 'index' => self::byLetter($rows, [Lib::class, 'artist'])]];
    }

    public static function artist(Request $r): array
    {
        $id = Lib::parseNum($r->require('id'));
        $row = $id !== null ? (Lib::artistRows('ar.id = ?', [$id])[0] ?? null) : null;
        if (!$row) {
            throw ApiError::notFound('Artist not found');
        }
        $albums = Lib::albumRows('a.artist_id = ?', [$id], 'COALESCE(a.year, 0), a.name');
        return ['artist' => Lib::artist($row) + ['album' => array_map([Lib::class, 'album'], $albums)]];
    }

    /** Album row by album id, or by its folder ("d123") for clients that mix the two. */
    private static function albumRow(string $raw): ?array
    {
        if (($n = Lib::parseNum($raw)) !== null) {
            return Lib::albumRows('a.id = ?', [$n])[0] ?? null;
        }
        if (($d = Lib::parseDir($raw)) !== null) {
            return Lib::albumRows('a.folder_id = ?', [$d])[0] ?? null;
        }
        return null;
    }

    public static function album(Request $r): array
    {
        $a = self::albumRow($r->require('id'));
        if (!$a) {
            throw ApiError::notFound('Album not found');
        }
        return ['album' => Lib::album($a) + ['song' => Lib::songs('t.folder_id = ?', [$a['folder_id']])]];
    }

    public static function song(Request $r): array
    {
        $id = Lib::parseNum($r->require('id'));
        $s = $id !== null ? (Lib::songs('t.id = ?', [$id])[0] ?? null) : null;
        if (!$s) {
            throw ApiError::notFound('Song not found');
        }
        return ['song' => $s];
    }

    // --- *Info: the local image and an empty biography (no Last.fm yet) ----

    private static function images(?int $coverId): array
    {
        return $coverId ? [
            '=smallImageUrl' => MediaApi::signedCoverUrl($coverId, 160),
            '=mediumImageUrl' => MediaApi::signedCoverUrl($coverId, 300),
            '=largeImageUrl' => MediaApi::signedCoverUrl($coverId, 600),
        ] : [];
    }

    private static function info(Request $r, string $wrap, string $similarChild): array
    {
        $raw = $r->require('id');
        $cover = null;
        $mbid = null;
        if (($d = Lib::parseDir($raw)) !== null) {
            $f = Lib::folder($d);
            if (!$f) {
                throw ApiError::notFound();
            }
            $cover = $f['artist_image_id'] ?? $f['cover_id'];
        } elseif (($n = Lib::parseNum($raw)) !== null) {
            $row = Lib::artistRows('ar.id = ?', [$n])[0] ?? null;
            if (!$row) {
                throw ApiError::notFound('Artist not found');
            }
            $cover = $row['image_cover_id'];
            $mbid = Db::value('SELECT t.mb_artist_id FROM track t JOIN album a ON a.folder_id = t.folder_id WHERE a.artist_id = ? AND t.mb_artist_id IS NOT NULL LIMIT 1', [$n]);
        } else {
            throw ApiError::notFound();
        }
        return [$wrap => ['=biography' => '', '=musicBrainzId' => $mbid] + self::images($cover ? (int) $cover : null) + [$similarChild => []]];
    }

    public static function artistInfo(Request $r): array
    {
        return self::info($r, 'artistInfo', 'similarArtist');
    }

    public static function artistInfo2(Request $r): array
    {
        return self::info($r, 'artistInfo2', 'similarArtist');
    }

    public static function albumInfo(Request $r): array
    {
        $a = self::albumRow($r->require('id'));
        if (!$a) {
            throw ApiError::notFound('Album not found');
        }
        $mbid = Db::value('SELECT mb_album_id FROM track WHERE folder_id = ? AND mb_album_id IS NOT NULL LIMIT 1', [$a['folder_id']]);
        return ['albumInfo' => ['=notes' => '', '=musicBrainzId' => $mbid] + self::images($a['cover_id'] ? (int) $a['cover_id'] : null)];
    }

    // --- Similar and top songs: from the local library and play stats -------

    private static function similarFor(string $artist, ?string $genre, int $count, int $excludeId): array
    {
        $genreSql = $genre !== null ? ' OR t.genre = ?' : '';
        $params = $genre !== null ? [$artist, $artist, $genre, $excludeId] : [$artist, $artist, $excludeId];
        return Lib::songs("(t.album_artist = ? OR t.artist = ?$genreSql) AND t.id <> ?", $params, 'RAND()', 'LIMIT ' . $count);
    }

    public static function similar(Request $r): array
    {
        $raw = $r->require('id');
        $count = $r->int('count', 50, 1, 500);
        if (($d = Lib::parseDir($raw)) !== null) {
            $a = Lib::albumRows('a.folder_id = ?', [$d])[0] ?? null;
            $seed = $a ? ['artist' => $a['artist'], 'genre' => $a['genre'], 'id' => 0] : null;
        } else {
            $s = ($n = Lib::parseNum($raw)) !== null ? (Lib::songs('t.id = ?', [$n])[0] ?? null) : null;
            $seed = $s ? ['artist' => $s['artist'], 'genre' => $s['genre'], 'id' => (int) $s['id']] : null;
        }
        if (!$seed) {
            throw ApiError::notFound();
        }
        return ['similarSongs' => ['song' => self::similarFor((string) $seed['artist'], $seed['genre'], $count, $seed['id'])]];
    }

    public static function similar2(Request $r): array
    {
        $n = Lib::parseNum($r->require('id'));
        $row = $n !== null ? (Lib::artistRows('ar.id = ?', [$n])[0] ?? null) : null;
        if (!$row) {
            throw ApiError::notFound('Artist not found');
        }
        $genre = Db::value('SELECT genre FROM album WHERE artist_id = ? AND genre IS NOT NULL GROUP BY genre ORDER BY COUNT(*) DESC LIMIT 1', [$n]);
        return ['similarSongs2' => ['song' => self::similarFor((string) $row['name'], $genre, $r->int('count', 50, 1, 500), 0)]];
    }

    public static function topSongs(Request $r): array
    {
        $artist = $r->require('artist');
        $count = $r->int('count', 50, 1, 500);
        $songs = Lib::songs('(t.album_artist = ? OR t.artist = ?) AND tp.n > 0', [$artist, $artist],
            'tp.n DESC, t.title', 'LIMIT ' . $count, 'JOIN (SELECT track_id, SUM(play_count) AS n FROM play_stat GROUP BY track_id) tp ON tp.track_id = t.id');
        return ['topSongs' => ['song' => $songs]];
    }
}
