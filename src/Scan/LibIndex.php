<?php
declare(strict_types=1);

namespace Laf\Scan;

use Laf\Db;
use Laf\Slug;

/**
 * The index of an additional ('extra') library, built from tags, not folders: these
 * libraries have no strict layout (one can be a flat folder of thousands of files).
 *
 *   artist = album artist, else 'Various Artists' for compilations, else the track artist
 *   album  = album tag; tracks without one go in 'Unknown album' under their artist
 *
 * Grouping ignores case ("Away From the Sun" and "Away from the Sun" are one album).
 * Rebuilt from the database after each scan of the library (no file reads, except
 * embedded art for albums that have no cover yet). Rows are never deleted: an album
 * whose tracks are gone keeps its id and URL with song_count 0, and is hidden.
 */
final class LibIndex
{
    public const UNKNOWN_ARTIST = 'Unknown artist';
    public const UNKNOWN_ALBUM = 'Unknown album';
    public const VARIOUS = 'Various Artists';

    /**
     * @param array $lib a library from \Laf\Libraries::all(): its primary id owns the
     *                   index rows; tracks come from all its music folders (mf_ids).
     * @return int albums without cover art
     */
    public static function build(array $lib, Covers $covers, TagReader $tags, bool $recheckCovers = false): int
    {
        $mfId = (int) $lib['id'];
        $libSlug = (string) $lib['slug'];
        $in = implode(',', array_map('intval', $lib['mf_ids']));
        $roots = array_map(static fn ($p) => rtrim((string) $p, '/'), array_column(Db::all("SELECT id, path FROM music_folder WHERE id IN ($in)"), 'path', 'id'));
        $tracks = Db::all("SELECT t.id, t.folder_id, t.filename, f.path AS folder_path, f.music_folder_id, t.artist, t.album_artist, t.album, t.compilation, t.year, t.genre,
                                  t.disc_no, t.track_no, t.title, t.duration_s, t.mtime, t.has_embedded_art, t.lib_album_id
                           FROM track t JOIN folder f ON f.id = t.folder_id
                           WHERE f.music_folder_id IN ($in) AND t.present = 1 AND f.present = 1");

        // Untagged tracks: artist, title and track number from the file name (NameGuess),
        // saved on the track (its raw tags stay in tags_json); album from the folder name.
        foreach ($tracks as &$t) {
            if (self::clean($t['artist']) === null && self::clean($t['album_artist']) === null) {
                $stem = pathinfo((string) $t['filename'], PATHINFO_FILENAME);
                $g = NameGuess::parse(str_contains((string) $t['title'], ' - ') ? (string) $t['title'] : $stem);
                $title = ($g['artist'] !== null || $t['title'] === $stem) ? mb_substr($g['title'], 0, 500) : (string) $t['title'];
                $trackNo = $t['track_no'] ?? $g['track'];
                if ($g['artist'] !== null || $title !== $t['title']) {
                    Db::run('UPDATE track SET artist = ?, title = ?, track_no = ? WHERE id = ?', [$g['artist'] === null ? null : mb_substr($g['artist'], 0, 500), $title, $trackNo, $t['id']]);
                    [$t['artist'], $t['title'], $t['track_no']] = [$g['artist'], $title, $trackNo];
                }
            }
            $t['album_guess'] = self::clean($t['album']) ?? NameGuess::album((string) $t['folder_path']);
        }
        unset($t);

        // Compilations without tags saying so: a folder album where most tracks have
        // different artists (and no album artist) goes under Various Artists, as one album.
        $artistsPerAlbum = [];
        foreach ($tracks as $t) {
            if (self::clean($t['album_artist']) === null && $t['album_guess'] !== null) {
                $k = $t['folder_id'] . "\0" . mb_strtolower((string) $t['album_guess']);
                $artistsPerAlbum[$k]['n'] = ($artistsPerAlbum[$k]['n'] ?? 0) + 1;
                $artistsPerAlbum[$k]['a'][mb_strtolower((string) self::clean($t['artist']))] = true;
            }
        }

        // Group: artist key => [names], album key => tracks.
        $groups = [];
        foreach ($tracks as $t) {
            $k = $t['folder_id'] . "\0" . mb_strtolower((string) $t['album_guess']);
            $various = isset($artistsPerAlbum[$k]) && count($artistsPerAlbum[$k]['a']) >= 3 && count($artistsPerAlbum[$k]['a']) * 2 > $artistsPerAlbum[$k]['n'];
            $artist = self::clean($t['album_artist']) ?? ($t['compilation'] || $various ? self::VARIOUS : null) ?? self::clean($t['artist']) ?? self::UNKNOWN_ARTIST;
            $album = $t['album_guess'] ?? self::UNKNOWN_ALBUM;
            $ak = mb_strtolower($artist);
            $bk = $ak . "\0" . mb_strtolower($album);
            $groups[$ak]['names'][] = $artist;
            $groups[$ak]['albums'][$bk]['names'][] = $album;
            $groups[$ak]['albums'][$bk]['tracks'][] = $t;
        }

        $artists = [];
        foreach (Db::all('SELECT id, name_hash, slug FROM lib_artist WHERE music_folder_id = ?', [$mfId]) as $r) {
            $artists[$r['name_hash']] = $r;
        }
        $artistSlugs = array_flip(array_column($artists, 'slug')) + ['folders' => true];   // /lib/<lib>/folders is the folder view
        $albums = [];
        $albumSlugs = [];   // lib_artist_id => set
        foreach (Db::all('SELECT id, lib_artist_id, name_hash, slug, url_path, cover_id FROM lib_album WHERE music_folder_id = ?', [$mfId]) as $r) {
            $albums[$r['name_hash']] = $r;
            $albumSlugs[(int) $r['lib_artist_id']][$r['slug']] = true;
        }

        $seenAlbums = [];
        foreach ($groups as $ak => $g) {
            $ak = (string) $ak;   // PHP turns numeric keys ("112", "1927") into ints
            $name = (string) self::mode($g['names']);
            $hash = sha1($ak, true);
            if (isset($artists[$hash])) {
                $artistId = (int) $artists[$hash]['id'];
                Db::run('UPDATE lib_artist SET name = ?, sort_name = ? WHERE id = ? AND name <> ?', [$name, Slug::sortName($name), $artistId, $name]);
            } else {
                $slug = Slug::unique(Slug::make($name), $artistSlugs, false);
                $artistSlugs[$slug] = true;
                $artistId = Db::insert('INSERT INTO lib_artist (music_folder_id, name, name_hash, sort_name, slug, url_path) VALUES (?,?,?,?,?,?)',
                    [$mfId, mb_substr($name, 0, 500), $hash, Slug::sortName($name), $slug, "lib/$libSlug/$slug"]);
                $artists[$hash] = ['id' => $artistId, 'slug' => $slug];
            }
            $artistSlug = (string) $artists[$hash]['slug'];

            foreach ($g['albums'] as $bk => $b) {
                $bk = (string) $bk;
                $aname = (string) self::mode($b['names']);
                $bhash = sha1($bk, true);
                usort($b['tracks'], static fn ($x, $y) => [(int) $x['disc_no'], (int) $x['track_no'], (string) $x['title']] <=> [(int) $y['disc_no'], (int) $y['track_no'], (string) $y['title']]);
                $ts = $b['tracks'];
                $year = self::mode(array_filter(array_column($ts, 'year')));
                $genre = self::mode(array_filter(array_map(static fn ($v) => self::clean($v), array_column($ts, 'genre'))));
                $dur = array_sum(array_map('intval', array_column($ts, 'duration_s')));
                if (isset($albums[$bhash])) {
                    $albumId = (int) $albums[$bhash]['id'];
                    Db::run('UPDATE lib_album SET name = ?, sort_name = ?, lib_artist_id = ?, year = ?, genre = ?, song_count = ?, duration_s = ? WHERE id = ?',
                        [mb_substr($aname, 0, 500), Slug::sortName($aname), $artistId, $year, $genre, count($ts), $dur, $albumId]);
                } else {
                    $slug = Slug::unique(Slug::make($aname), $albumSlugs[$artistId] ?? [], false);
                    $albumSlugs[$artistId][$slug] = true;
                    $url = "lib/$libSlug/$artistSlug/$slug";
                    $added = gmdate('Y-m-d H:i:s', min(array_map('intval', array_column($ts, 'mtime'))) ?: time());
                    $albumId = Db::insert('INSERT INTO lib_album (music_folder_id, lib_artist_id, name, name_hash, sort_name, slug, url_path, url_hash, year, genre, song_count, duration_s, created_at)
                                           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
                        [$mfId, $artistId, mb_substr($aname, 0, 500), $bhash, Slug::sortName($aname), $slug, $url, sha1($url, true), $year, $genre, count($ts), $dur, $added]);
                    $albums[$bhash] = ['id' => $albumId, 'cover_id' => null];
                }
                $seenAlbums[$albumId] = true;
                $move = array_map(static fn ($t) => (int) $t['id'], array_filter($ts, static fn ($t) => (int) $t['lib_album_id'] !== $albumId));
                foreach (array_chunk($move, 500) as $chunk) {
                    Db::run('UPDATE track SET lib_album_id = ? WHERE id IN (' . implode(',', $chunk) . ')', [$albumId]);
                }
                if ($albums[$bhash]['cover_id'] === null || $recheckCovers || isset($covers->lost[(int) $albums[$bhash]['cover_id']])) {
                    $cover = self::cover($roots, $ts, $covers, $tags);
                    if ($cover !== null && (string) $cover !== (string) $albums[$bhash]['cover_id']) {
                        Db::run('UPDATE lib_album SET cover_id = ? WHERE id = ?', [$cover, $albumId]);
                    }
                }
            }
        }

        // Albums with no present tracks: hidden, kept.
        $gone = array_diff(array_map(static fn ($a) => (int) $a['id'], $albums), array_keys($seenAlbums));
        foreach (array_chunk(array_values($gone), 500) as $chunk) {
            Db::run('UPDATE lib_album SET song_count = 0, duration_s = 0 WHERE id IN (' . implode(',', $chunk) . ')');
        }
        Db::run('UPDATE lib_artist ar SET
                   album_count = (SELECT COUNT(*) FROM lib_album a WHERE a.lib_artist_id = ar.id AND a.song_count > 0),
                   track_count = (SELECT COALESCE(SUM(a.song_count), 0) FROM lib_album a WHERE a.lib_artist_id = ar.id),
                   cover_id = (SELECT a.cover_id FROM lib_album a WHERE a.lib_artist_id = ar.id AND a.song_count > 0 AND a.cover_id IS NOT NULL ORDER BY a.year DESC, a.id DESC LIMIT 1)
                 WHERE ar.music_folder_id = ?', [$mfId]);
        return (int) Db::value('SELECT COUNT(*) FROM lib_album WHERE music_folder_id = ? AND song_count > 0 AND cover_id IS NULL', [$mfId]);
    }

    /**
     * Album cover: embedded art of the first track that has some, else the folder's own
     * image when every track in that folder belongs to this album (a tidy album folder).
     */
    private static function cover(array $roots, array $tracks, Covers $covers, TagReader $tags): ?int
    {
        foreach ($tracks as $t) {
            if (!$t['has_embedded_art']) {
                continue;
            }
            $tmf = (int) $t['music_folder_id'];
            $rel = ($t['folder_path'] === '' ? '' : $t['folder_path'] . '/') . $t['filename'];
            $pic = $tags->read($roots[$tmf] . "/$rel")['picture'] ?? null;
            if ($pic !== null && ($id = $covers->fromBytes($tmf, $rel, $pic, (int) $t['mtime'])) !== null) {
                return $id;
            }
        }
        $folders = array_unique(array_map(static fn ($t) => (int) $t['folder_id'], $tracks));
        if (count($folders) === 1) {
            $fid = $folders[0];
            $f = Db::one('SELECT own_cover_id, track_count FROM folder WHERE id = ?', [$fid]);
            if ($f && $f['own_cover_id'] !== null && (int) $f['track_count'] === count($tracks)) {
                return (int) $f['own_cover_id'];
            }
        }
        return null;
    }

    private static function clean(mixed $v): ?string
    {
        $v = trim((string) $v);
        return $v === '' ? null : $v;
    }

    /** Most common value (first seen wins ties), or null. */
    private static function mode(array $values): mixed
    {
        if (!$values) {
            return null;
        }
        $n = [];
        foreach ($values as $v) {
            $n[(string) $v] = ($n[(string) $v] ?? 0) + 1;
        }
        arsort($n);
        $top = (string) array_key_first($n);
        foreach ($values as $v) {
            if ((string) $v === $top) {
                return $v;
            }
        }
        return null;
    }
}
