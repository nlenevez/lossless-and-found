<?php
declare(strict_types=1);

namespace Laf\Scan;

use Laf\Db;

/**
 * Library health: where the folder path and the tags disagree, and other
 * problems worth fixing in the files. Informational only; never changes
 * browsing. Issues marked ignored stay ignored.
 */
final class Health
{
    private const VARIOUS = ['various', 'variousartists', 'va'];

    /** Re-check the given folders; returns the number of open (non-ignored) issues found. */
    public static function check(int $mfId, array $folderIds, string $root, array $extraArt = []): int
    {
        $total = 0;
        foreach ($folderIds as $fid) {
            $total += self::folder((int) $fid, array_key_exists((int) $fid, $extraArt) ? $extraArt[(int) $fid] : null);
        }
        return $total;
    }

    /** Whole-library checks: run once per scan (at the end), not per folder. */
    public static function library(int $mfId): int
    {
        return self::collectionCandidates($mfId) + self::emptyFolders($mfId);
    }

    /**
     * Leftover folders with no audio anywhere beneath them (empty, or only artwork/.nfo
     * left after a move). Only the topmost such folder is listed.
     */
    private static function emptyFolders(int $mfId): int
    {
        $rows = Db::all('SELECT id, parent_id, track_count, name FROM folder WHERE music_folder_id = ? AND present = 1', [$mfId]);
        $by = [];
        $kids = [];
        foreach ($rows as $r) {
            $by[(int) $r['id']] = $r;
            if ($r['parent_id'] !== null) {
                $kids[(int) $r['parent_id']][] = (int) $r['id'];
            }
        }
        $audio = [];
        $sum = static function (int $id) use (&$sum, &$audio, $by, $kids): int {
            if (isset($audio[$id])) {
                return $audio[$id];
            }
            $n = (int) $by[$id]['track_count'];
            foreach ($kids[$id] ?? [] as $k) {
                $n += $sum($k);
            }
            return $audio[$id] = $n;
        };
        $want = [];
        foreach ($by as $id => $r) {
            if ($r['parent_id'] === null || $sum($id) > 0) {
                continue;   // the music-folder root, or has audio somewhere below
            }
            $parent = (int) $r['parent_id'];
            if ($by[$parent]['parent_id'] !== null && $sum($parent) === 0) {
                continue;   // the parent will be listed instead
            }
            $want[$id] = isset($kids[$id]) ? 'no audio in this folder or its subfolders' : 'no audio files';
        }
        $now = Db::now();
        $open = 0;
        $existing = [];
        foreach (Db::all("SELECT h.id, h.folder_id, h.ignored FROM health_issue h JOIN folder f ON f.id = h.folder_id WHERE f.music_folder_id = ? AND h.check_name = 'empty_folder'", [$mfId]) as $e) {
            $existing[(int) $e['folder_id']] = $e;
        }
        foreach ($want as $fid => $detail) {
            if (isset($existing[$fid])) {
                Db::run('UPDATE health_issue SET tag_value = ?, last_seen = ? WHERE id = ?', [$detail, $now, $existing[$fid]['id']]);
                $open += $existing[$fid]['ignored'] ? 0 : 1;
                unset($existing[$fid]);
            } else {
                Db::run("INSERT INTO health_issue (folder_id, track_id, check_name, path_value, tag_value, first_seen, last_seen) VALUES (?, NULL, 'empty_folder', ?, ?, ?, ?)", [$fid, $by[$fid]['name'], $detail, $now, $now]);
                $open++;
            }
        }
        foreach ($existing as $e) {
            if (!$e['ignored']) {
                Db::run('DELETE FROM health_issue WHERE id = ?', [$e['id']]);
            }
        }
        return $open;
    }

    /**
     * Suggest collection folders: a top-level folder (not already configured) with at least
     * 3 albums where most albums' album artist doesn't match the folder name.
     */
    private static function collectionCandidates(int $mfId): int
    {
        // Map every folder to its top-level ancestor via parent links (no path-prefix joins).
        $folders = Db::all('SELECT id, parent_id, name FROM folder WHERE music_folder_id = ? AND present = 1', [$mfId]);
        $parent = [];
        $name = [];
        $root = null;
        foreach ($folders as $f) {
            $parent[(int) $f['id']] = $f['parent_id'] === null ? null : (int) $f['parent_id'];
            $name[(int) $f['id']] = (string) $f['name'];
            if ($f['parent_id'] === null) {
                $root = (int) $f['id'];
            }
        }
        $top = static function (int $id) use (&$parent, $root): ?int {
            $prev = null;
            while ($id !== $root && $id !== null) {
                $prev = $id;
                $id = $parent[$id] ?? null;
            }
            return $prev;
        };
        $by = [];
        foreach (Db::all('SELECT a.folder_id, a.artist FROM album a JOIN folder f ON f.id = a.folder_id WHERE f.music_folder_id = ? AND f.present = 1', [$mfId]) as $a) {
            $t = $top((int) $a['folder_id']);
            if ($t === null || $t === (int) $a['folder_id']) {
                continue;   // album directly under root (flagged elsewhere)
            }
            $by[$t]['name'] = $name[$t];
            $by[$t]['artists'][] = (string) $a['artist'];
        }
        $now = Db::now();
        $open = 0;
        foreach ($by as $fid => $x) {
            $n = count($x['artists']);
            $mismatch = count(array_filter($x['artists'], static fn ($a) => PathInfo::norm($a) !== PathInfo::norm($x['name'])
                && !str_contains(PathInfo::norm($a), PathInfo::norm($x['name']))));
            $want = !PathInfo::isCollection($x['name']) && $n >= 3 && $mismatch / $n >= 0.6;
            $ex = Db::one("SELECT id, ignored FROM health_issue WHERE folder_id = ? AND track_id IS NULL AND check_name = 'possible_collection'", [$fid]);
            if ($want) {
                $detail = "$mismatch of $n albums by other artists";
                if ($ex) {
                    Db::run('UPDATE health_issue SET tag_value = ?, last_seen = ? WHERE id = ?', [$detail, $now, $ex['id']]);
                    $open += $ex['ignored'] ? 0 : 1;
                } else {
                    Db::run("INSERT INTO health_issue (folder_id, track_id, check_name, path_value, tag_value, first_seen, last_seen) VALUES (?, NULL, 'possible_collection', ?, ?, ?, ?)", [$fid, $x['name'], $detail, $now, $now]);
                    $open++;
                }
            } elseif ($ex && !$ex['ignored']) {
                Db::run('DELETE FROM health_issue WHERE id = ?', [$ex['id']]);
            }
        }
        return $open;
    }

    /** @param list<string>|null $extraArt images besides the front cover (null = not listed this run: keep the old finding) */
    private static function folder(int $fid, ?array $extraArt = null): int
    {
        $f = Db::one('SELECT f.id, f.name, f.path, f.cover_id, f.parent_id, p.name AS parent_name, p.path AS parent_path, g.name AS grand_name, g.path AS grand_path
                      FROM folder f LEFT JOIN folder p ON p.id = f.parent_id LEFT JOIN folder g ON g.id = p.parent_id WHERE f.id = ?', [$fid]);
        $tracks = Db::all('SELECT id, filename, suffix, codec, title, artist, album_artist, album, track_no, disc_no, year, compilation, duration_s, tags_json
                           FROM track WHERE folder_id = ? AND present = 1 ORDER BY filename', [$fid]);
        $issues = [];   // [track_id|null, check, path_value, tag_value]

        if ($tracks) {
            // Which folder names stand for album and artist: Artist/Album/ or Artist/Album/CD1/.
            $albumName = $f['name'];
            $artistName = ($f['parent_path'] ?? '') !== '' ? $f['parent_name'] : null;
            if (PathInfo::isDiscFolder((string) $f['name'])) {
                $albumName = $f['parent_name'];
                $artistName = ($f['grand_path'] ?? '') !== '' ? $f['grand_name'] : null;
            }
            $p = PathInfo::album((string) $albumName);
            $collection = PathInfo::isCollection(PathInfo::topLevel((string) $f['path']));
            if ($collection) {
                // Compilations/Soundtracks: "Artist - Album" folder names; no artist folder to compare.
                $aa = PathInfo::artistAlbum($p['album']);
                $p['album'] = $aa['album'];
                $artistName = $aa['artist'];
            }
            $isVarious = $collection || ($artistName !== null && in_array(PathInfo::norm($artistName), self::VARIOUS, true));

            // Naming convention: album folder "Album (YYYY) [FMT]", tracks inside an album folder.
            if (($f['parent_path'] ?? null) === '' || $f['parent_id'] === null) {
                $issues[] = [null, 'audio_outside_album', (string) $f['name'], 'audio files directly in a top-level folder'];
            } else {
                $probs = PathInfo::albumNameProblems((string) $albumName);
                if ($probs) {
                    $issues[] = [null, 'album_folder_name', (string) $albumName, implode('; ', $probs)];
                }
            }
            $compilation = (bool) array_filter($tracks, static fn ($t) => (int) $t['compilation'] === 1);

            $mode = static function (string $col) use ($tracks): ?string {
                $c = [];
                foreach ($tracks as $t) {
                    if ($t[$col] !== null && $t[$col] !== '') {
                        $c[(string) $t[$col]] = ($c[(string) $t[$col]] ?? 0) + 1;
                    }
                }
                arsort($c);
                return $c ? (string) array_key_first($c) : null;
            };

            $albumArtists = array_unique(array_filter(array_map(static fn ($t) => $t['album_artist'] ?? $t['artist'], $tracks)));
            $tagArtist = $mode('album_artist') ?? $mode('artist');
            if ($artistName !== null && !$isVarious && !$compilation && $tagArtist !== null && PathInfo::norm($artistName) !== PathInfo::norm($tagArtist)) {
                $issues[] = [null, 'artist_folder_vs_tag', $artistName, $tagArtist];
            }
            $tagAlbum = $mode('album');
            if ($tagAlbum !== null && PathInfo::norm($p['album']) !== PathInfo::norm($tagAlbum)
                && PathInfo::norm((string) $albumName) !== PathInfo::norm($tagAlbum)) {
                $issues[] = [null, 'album_folder_vs_tag', $p['album'], $tagAlbum];
            }
            $tagYear = $mode('year');
            if ($p['year'] !== null && $tagYear !== null && (int) $tagYear !== $p['year']) {
                $issues[] = [null, 'year_folder_vs_tag', (string) $p['year'], $tagYear];
            }
            if ($p['format'] !== null) {
                $suffixes = array_unique(array_map(static fn ($t) => strtoupper($t['suffix']), $tracks));
                $want = ['FLAC' => ['FLAC'], 'MP3' => ['MP3'], 'AAC' => ['M4A', 'AAC'], 'M4A' => ['M4A'], 'ALAC' => ['M4A'], 'WAV' => ['WAV'], 'OGG' => ['OGG', 'OGA'], 'OPUS' => ['OPUS']][$p['format']] ?? null;
                if ($want !== null && array_diff($suffixes, $want)) {
                    $issues[] = [null, 'format_folder_vs_files', $p['format'], implode(',', $suffixes)];
                }
            }
            if (!$isVarious && !$compilation && count($albumArtists) > 1) {
                $issues[] = [null, 'mixed_album_artist', null, implode(' | ', array_slice($albumArtists, 0, 5))];
            }
            $seen = [];
            foreach ($tracks as $t) {
                $tid = (int) $t['id'];
                [$fileNo, $fileDisc] = preg_match('/^[A-Z]\d{1,2}\b/', (string) $t['filename']) ? [null, null] : PathInfo::trackNo((string) $t['filename']);
                $raw4 = $fileNo !== null && $fileDisc !== null ? sprintf('%d%02d', $fileDisc, $fileNo) : null;
                if ($fileNo !== null && $t['track_no'] !== null && $fileNo !== (int) $t['track_no']
                    && ($raw4 === null || (int) $raw4 !== (int) $t['track_no'])) {   // "203" may also be a plain track 203
                    $issues[] = [$tid, 'track_no_filename_vs_tag', (string) $fileNo, (string) $t['track_no']];
                }
                // Naming convention: "NN - Artist - Title.ext", and the name agrees with the tags.
                $fc = PathInfo::fileNameCheck((string) $t['filename']);
                if ($fc['problems']) {
                    $issues[] = [$tid, 'track_file_name', (string) $t['filename'], implode('; ', $fc['problems'])];
                }
                if ($fc['artist'] !== null && !PathInfo::looseMatch($fc['artist'], $t['artist'])) {
                    $issues[] = [$tid, 'file_artist_vs_tag', $fc['artist'], (string) $t['artist']];
                }
                if ($fc['title'] !== null && !PathInfo::looseMatch($fc['title'], $t['title'])) {
                    $issues[] = [$tid, 'file_title_vs_tag', $fc['title'], (string) $t['title']];
                }

                $missing = [];
                foreach (['title', 'artist', 'album', 'track_no'] as $k) {
                    if ($t[$k] === null || $t[$k] === '') {
                        $missing[] = $k;
                    }
                }
                if ($missing) {
                    $issues[] = [$tid, 'missing_tags', null, implode(',', $missing)];
                }
                if ($t['track_no'] !== null) {
                    $key = ($t['disc_no'] ?? 1) . ':' . $t['track_no'];
                    if (isset($seen[$key])) {
                        $issues[] = [$tid, 'duplicate_track_no', null, "disc {$t['disc_no']} track {$t['track_no']}"];
                    }
                    $seen[$key] = true;
                }
                $raw = json_decode((string) $t['tags_json'], true) ?: [];
                if (isset($raw['_getid3_error']) || (int) $t['duration_s'] === 0) {
                    $issues[] = [$tid, 'unreadable', null, (string) ($raw['_getid3_error'] ?? 'zero duration')];
                }
            }
            // Album-level numbering: 2 digits single-disc, 3 digits multi-disc, consistent.
            $digits = [];
            $discs = [];
            $tagDiscs = [];
            foreach ($tracks as $t) {
                $fc = PathInfo::fileNameCheck((string) $t['filename']);
                if ($fc['digits'] !== null) {
                    $digits[$fc['digits']] = true;
                    if ($fc['disc'] !== null) {
                        $discs[$fc['disc']] = true;
                        if ($t['disc_no'] !== null && (int) $t['disc_no'] !== $fc['disc']) {
                            $issues[] = [(int) $t['id'], 'file_disc_vs_tag', (string) $fc['disc'], (string) $t['disc_no']];
                        }
                    }
                }
                if ($t['disc_no'] !== null) {
                    $tagDiscs[(int) $t['disc_no']] = true;
                }
            }
            $multiByTags = count($tagDiscs) > 1;
            $maxDisc = max(array_keys($discs + $tagDiscs) ?: [1]);
            if (count($digits) > 1) {
                $issues[] = [null, 'track_numbering', null, isset($digits['side'])
                    ? 'mixed vinyl side numbers (A1, B1…) and plain numbers in one album'
                    : 'mixed ' . implode('/', array_keys($digits)) . '-digit track numbers in one album'];
            } elseif (isset($digits[4]) && $maxDisc < 10) {
                $issues[] = [null, 'track_numbering', null, "4-digit numbers but only $maxDisc discs; expected 3 (101, 102…)"];
            } elseif (isset($digits[3]) && $maxDisc >= 10) {
                $issues[] = [null, 'track_numbering', null, "$maxDisc discs need 4-digit numbers (0101 … {$maxDisc}01) to sort correctly"];
            } elseif (isset($digits[2]) && $multiByTags) {
                $issues[] = [null, 'track_numbering', null, 'multi-disc album (discs ' . implode(',', array_keys($tagDiscs)) . ') uses 2-digit numbers; expected 3 (101, 102…)'];
            } elseif (isset($digits[3]) && count($discs) === 1 && !$multiByTags) {
                $issues[] = [null, 'track_numbering', null, 'single-disc album uses 3-digit numbers; expected 2 (01, 02…)'];
            }

            if ($f['cover_id'] === null) {
                $issues[] = [null, 'missing_art', null, null];
            }
        }

        // Extra artwork (anything but the front cover). Only known when the folder was
        // listed this run; otherwise the previous finding stands untouched.
        if ($extraArt) {
            sort($extraArt);
            $issues[] = [null, 'extra_artwork', implode(' | ', array_slice($extraArt, 0, 20)), count($extraArt) . ' image(s) besides the front cover'];
        }
        $keepChecks = $extraArt === null ? ['extra_artwork'] : [];

        // Write: keep ignored rows, refresh last_seen, add new, drop resolved.
        $now = Db::now();
        $existing = [];
        foreach (Db::all('SELECT id, track_id, check_name, ignored FROM health_issue WHERE folder_id = ?', [$fid]) as $r) {
            $existing[($r['track_id'] ?? '-') . '|' . $r['check_name']] = $r;
        }
        $open = 0;
        foreach ($issues as [$tid, $check, $pv, $tv]) {
            $key = ($tid ?? '-') . "|$check";
            $pv = $pv === null ? null : mb_substr($pv, 0, 500);
            $tv = $tv === null ? null : mb_substr($tv, 0, 500);
            if (isset($existing[$key])) {
                Db::run('UPDATE health_issue SET path_value = ?, tag_value = ?, last_seen = ? WHERE id = ?', [$pv, $tv, $now, $existing[$key]['id']]);
                if (!$existing[$key]['ignored']) {
                    $open++;
                }
                unset($existing[$key]);
            } else {
                Db::run('INSERT INTO health_issue (folder_id, track_id, check_name, path_value, tag_value, first_seen, last_seen) VALUES (?,?,?,?,?,?,?)', [$fid, $tid, $check, $pv, $tv, $now, $now]);
                $open++;
            }
        }
        foreach ($existing as $r) {
            if (!$r['ignored'] && !in_array($r['check_name'], $keepChecks, true)) {
                Db::run('DELETE FROM health_issue WHERE id = ?', [$r['id']]);
            }
        }
        return $open;
    }
}
