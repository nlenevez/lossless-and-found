<?php
declare(strict_types=1);

namespace Laf\Scan;

use Laf\Db;
use Laf\Slug;

/**
 * Data derived from the folder tree and tags: effective covers, albums
 * (one per folder that holds tracks) and artists (distinct album artists).
 * Derived rows are updated in place and never deleted, so stars on albums and
 * artists survive a folder going missing.
 */
final class Derive
{
    /**
     * Effective cover per folder:
     *   own art, else the parent's own art (multi-disc CD1/ under an album folder),
     *   else the first child's own art (album folder whose art is in CD1/, artist folder).
     */
    public static function covers(int $mfId): void
    {
        // Ordered by the stored sort_name, so children arrive sorted (no per-comparison work).
        $rows = Db::all('SELECT id, parent_id, own_cover_id, cover_id, track_count FROM folder WHERE music_folder_id = ? AND present = 1 ORDER BY sort_name, id', [$mfId]);
        $byId = [];
        $kids = [];
        foreach ($rows as $r) {
            $byId[(int) $r['id']] = $r;
            if ($r['parent_id'] !== null) {
                $kids[(int) $r['parent_id']][] = $r;
            }
        }

        foreach ($byId as $id => $r) {
            $eff = $r['own_cover_id'];
            if ($eff === null && $r['parent_id'] !== null && (int) $r['track_count'] > 0) {
                $eff = $byId[(int) $r['parent_id']]['own_cover_id'] ?? null;
            }
            if ($eff === null) {
                foreach ($kids[$id] ?? [] as $k) {
                    if ($k['own_cover_id'] !== null) {
                        $eff = $k['own_cover_id'];
                        break;
                    }
                }
            }
            if ((string) $eff !== (string) $r['cover_id']) {
                Db::run('UPDATE folder SET cover_id = ? WHERE id = ?', [$eff, $id]);
            }
        }
        Db::run('UPDATE album a JOIN folder f ON f.id = a.folder_id SET a.cover_id = f.cover_id WHERE f.music_folder_id = ? AND NOT (a.cover_id <=> f.cover_id)', [$mfId]);
    }

    /** Upsert albums for the given (changed) folders. */
    public static function albums(int $mfId, array $folderIds): void
    {
        foreach (array_chunk($folderIds, 200) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $folders = Db::all("SELECT f.id, f.name, f.path, f.cover_id, f.created_at, p.name AS parent_name, p.path AS parent_path FROM folder f LEFT JOIN folder p ON p.id = f.parent_id WHERE f.id IN ($in)", $chunk);
            foreach ($folders as $f) {
                $agg = Db::one('SELECT COUNT(*) n, COALESCE(SUM(duration_s),0) d FROM track WHERE folder_id = ? AND present = 1', [$f['id']]);
                if ((int) $agg['n'] === 0) {
                    continue;
                }
                $mode = static fn (string $col) => Db::value("SELECT $col FROM track WHERE folder_id = ? AND present = 1 AND $col IS NOT NULL AND $col <> '' GROUP BY $col ORDER BY COUNT(*) DESC, $col LIMIT 1", [$f['id']]);
                $parsed = PathInfo::album((string) $f['name']);
                $collection = PathInfo::isCollection(PathInfo::topLevel((string) $f['path']));
                if ($collection) {
                    // Compilations/Soundtracks: the parent is a category, not an artist.
                    $aa = PathInfo::artistAlbum($parsed['album']);
                    $name = $mode('album') ?? $aa['album'];
                    $distinct = (int) Db::value('SELECT COUNT(DISTINCT artist) FROM track WHERE folder_id = ? AND present = 1', [$f['id']]);
                    $artist = $mode('album_artist') ?? ($distinct <= 1 ? ($mode('artist') ?? $aa['artist']) : null) ?? $aa['artist'] ?? 'Various Artists';
                } else {
                    $name = $mode('album') ?? $parsed['album'];
                    $artist = $mode('album_artist') ?? $mode('artist') ?? (($f['parent_path'] ?? '') !== '' ? $f['parent_name'] : null);
                }
                $year = $mode('year') ?? $parsed['year'];
                $genre = $mode('genre');
                $existing = Db::value('SELECT id FROM album WHERE folder_id = ?', [$f['id']]);
                if ($existing) {
                    Db::run('UPDATE album SET name = ?, artist = ?, year = ?, genre = ?, cover_id = ?, song_count = ?, duration_s = ? WHERE id = ?',
                        [mb_substr((string) $name, 0, 500), $artist, $year, $genre, $f['cover_id'], $agg['n'], $agg['d'], $existing]);
                } else {
                    // "Added" = when the files arrived (oldest audio mtime), like Subsonic; set once.
                    $added = Db::value('SELECT FROM_UNIXTIME(MIN(mtime)) FROM track WHERE folder_id = ?', [$f['id']]) ?? $f['created_at'];
                    Db::run('INSERT INTO album (folder_id, name, artist, year, genre, cover_id, song_count, duration_s, created_at) VALUES (?,?,?,?,?,?,?,?,?)',
                        [$f['id'], mb_substr((string) $name, 0, 500), $artist, $year, $genre, $f['cover_id'], $agg['n'], $agg['d'], $added]);
                }
            }
        }
    }

    /** Artists = distinct album artists of present albums. Rows are never deleted. */
    public static function artists(): void
    {
        $names = Db::all('SELECT DISTINCT a.artist FROM album a JOIN folder f ON f.id = a.folder_id WHERE f.present = 1 AND a.artist IS NOT NULL');
        foreach ($names as $r) {
            $name = (string) $r['artist'];
            Db::run('INSERT IGNORE INTO artist (name, name_hash, sort_name) VALUES (?, ?, ?)', [$name, sha1(mb_strtolower($name), true), Slug::sortName($name)]);
        }
        Db::run('UPDATE album a JOIN artist ar ON ar.name_hash = UNHEX(SHA1(LOWER(a.artist))) SET a.artist_id = ar.id WHERE NOT (a.artist_id <=> ar.id)');
        Db::run('UPDATE artist ar SET album_count = (SELECT COUNT(*) FROM album a JOIN folder f ON f.id = a.folder_id WHERE a.artist_id = ar.id AND f.present = 1)');
        // Artist image: artist.* in the album's parent folder, else that folder's effective cover.
        Db::run('UPDATE artist ar SET image_cover_id = (
                    SELECT COALESCE(p.artist_image_id, p.cover_id) FROM album a JOIN folder f ON f.id = a.folder_id JOIN folder p ON p.id = f.parent_id
                    WHERE a.artist_id = ar.id AND f.present = 1 AND COALESCE(p.artist_image_id, p.cover_id) IS NOT NULL
                    ORDER BY p.artist_image_id IS NULL, a.year DESC LIMIT 1)');
    }
}
