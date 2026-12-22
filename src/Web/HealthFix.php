<?php
declare(strict_types=1);

namespace Laf\Web;

use Laf\Db;
use Laf\Scan\PathInfo;

/**
 * A suggested fix for a health issue, as a PowerShell command against the NAS path
 * or in the CSV export. Only where the fix is mechanical: deletes, and renames whose result
 * passes the same naming check. Tag edits and judgement calls (folder vs tag: the tag is
 * often the reissue) get no command, only a note. Every path is -LiteralPath, so the
 * [FLAC] in folder names isn't a wildcard. Review before running.
 */
final class HealthFix
{
    /** Names that don't make a folder "not empty". */
    private const JUNK = ['Thumbs.db', 'desktop.ini', '.DS_Store'];

    private const FORMATS = ['flac' => 'FLAC', 'mp3' => 'MP3', 'wav' => 'WAV', 'ogg' => 'OGG', 'opus' => 'OPUS'];

    /** @var array<int, array> folder id => facts used by several checks */
    private array $folders = [];

    /**
     * @param array  $r   issue row: check_name, path_value, tag_value, folder_id, name (folder), parent_name,
     *                    filename, artist, title, track_no, disc_no
     * @param string $nas NAS path of the issue's folder ('' when no share path is configured)
     * @return array{0:string, 1:string} [command, note]
     */
    public function suggest(array $r, string $nas): array
    {
        $check = (string) $r['check_name'];
        $handled = ['empty_folder', 'extra_artwork', 'album_folder_name', 'track_file_name', 'format_folder_vs_files'];
        if (!in_array($check, $handled, true)) {
            return ['', self::noteFor($check)];
        }
        if (!str_starts_with($nas, '\\\\')) {
            return ['', 'no NAS share path configured for this library'];
        }
        return match ($check) {
            'empty_folder'           => $this->emptyFolder($nas),
            'extra_artwork'          => $this->extraArtwork($r, $nas),
            'album_folder_name'      => $this->albumFolderName($r, $nas),
            'track_file_name'        => $this->trackFileName($r, $nas),
            'format_folder_vs_files' => $this->formatFolder($r, $nas),
        };
    }

    private static function noteFor(string $check): string
    {
        return match ($check) {
            'artist_folder_vs_tag', 'album_folder_vs_tag', 'year_folder_vs_tag'
                => 'decide which is right; tags are often the reissue/deluxe name',
            'file_artist_vs_tag', 'file_title_vs_tag', 'file_disc_vs_tag', 'track_no_filename_vs_tag'
                => 'fix the file name or the tag',
            'track_numbering' => 'renumber the files',
            'missing_art' => 'add cover.jpg',
            'unreadable' => 're-rip or replace',
            'audio_outside_album' => 'move the files into an album folder',
            'possible_collection' => 'add to collection_folders, or ignore',
            default => 'tag edit',
        };
    }

    /** Deletes the folder only if nothing but Windows/Synology clutter is left; else lists what is. */
    private function emptyFolder(string $nas): array
    {
        $p = self::q($nas);
        $junk = implode(',', array_map(self::q(...), self::JUNK));
        $cmd = "\$p=$p; \$left=@(Get-ChildItem -LiteralPath \$p -Recurse -File -Force | Where-Object { \$_.Name -notin $junk -and \$_.FullName -notmatch '[\\\\/]@eaDir[\\\\/]' }); "
            . "if (\$left) { Write-Warning \"\$p still has: \$((\$left | Select-Object -ExpandProperty Name) -join ', ')\" } else { Remove-Item -LiteralPath \$p -Recurse -Force }";
        return [$cmd, 'deletes only if empty apart from Thumbs.db/desktop.ini/@eaDir; otherwise lists what is left'];
    }

    private function extraArtwork(array $r, string $nas): array
    {
        $files = array_values(array_filter(array_map('trim', explode(' | ', (string) $r['path_value']))));
        if (!$files) {
            return ['', 'no file names recorded'];
        }
        $paths = array_map(static fn (string $f) => self::q($nas . '\\' . $f), $files);
        $total = (int) $r['tag_value'];
        // -Force: many files carry the DOS read-only attribute on the NAS, and without it
        // Remove-Item says "You do not have sufficient access rights".
        return ['Remove-Item -Force -LiteralPath ' . implode(',', $paths),
            $total > count($files) ? 'first ' . count($files) . " of $total images; rescan and repeat" : 'keeps the front cover'];
    }

    private function albumFolderName(array $r, string $nas): array
    {
        $old = (string) $r['path_value'];
        $target = $nas;
        if ($old !== (string) $r['name']) {   // a disc folder: the album folder is its parent
            if ($old !== (string) ($r['parent_name'] ?? '')) {
                return ['', 'folder layout not recognised'];
            }
            $target = substr($nas, 0, (int) strrpos($nas, '\\'));
        }
        $f = $this->folder((int) $r['folder_id']);

        $name = trim(preg_replace('/\s+/', ' ', $old) ?? $old);
        $format = null;
        if (preg_match('/\s*[\[(]\s*(FLAC|MP3|WAV|AAC|ALAC|M4A|OGG|OPUS|DSD|DSF|DFF)\s*[\])]\s*$/i', $name, $m)) {
            $format = strtoupper($m[1]);
            $name = substr($name, 0, -strlen($m[0]));
        }
        $year = null;
        if (preg_match('/\s*[(\[]\s*((?:19|20)\d{2})\s*[)\]]\s*$/', $name, $m)) {
            $year = (int) $m[1];
            $name = substr($name, 0, -strlen($m[0]));
        }
        $fromTags = $year === null && $f['year'] !== null;
        $album = trim($name);
        $year ??= $f['year'];
        $format ??= $f['format'];
        if ($album === '' || $year === null || $format === null) {
            return ['', $year === null ? 'no year in the folder name, and the tags have none (or disagree)' : 'files are in more than one format'];
        }
        $new = self::clean("$album ($year) [$format]");
        if ($new === $old || PathInfo::albumNameProblems($new)) {
            return ['', 'no safe automatic name'];
        }
        return ['Rename-Item -LiteralPath ' . self::q($target) . ' -NewName ' . self::q($new),
            $fromTags ? "year $year is from the tags: check it isn't a reissue year" : ''];
    }

    /** "NN - Artist - Title.ext". Keeps the file name's own number and title; tags fill gaps and fix case. */
    private function trackFileName(array $r, string $nas): array
    {
        $old = (string) $r['filename'];
        $ext = pathinfo($old, PATHINFO_EXTENSION);
        $stem = pathinfo($old, PATHINFO_FILENAME);
        $f = $this->folder((int) $r['folder_id']);
        $tagArtist = self::nz($r['artist']);
        $tagTitle = self::nz($r['title']);
        if ($tagTitle !== null && PathInfo::norm($tagTitle) === PathInfo::norm($stem)) {
            $tagTitle = null;   // untagged: the scanner used the file name as the title
        }

        // underscore_style or no-space names ("102-faithless-insomnia"): hyphens separate
        $underscored = substr_count($stem, '_') > substr_count($stem, ' ') || !str_contains(trim($stem), ' ');
        $s = $underscored ? str_replace('_', ' ', $stem) : $stem;
        $s = trim(preg_replace('/\s+/', ' ', $s) ?? $s);

        if (preg_match('/^([A-Z])(\d{1,2})\s*[.\-_ ]\s*(.+)$/u', $s, $m)) {
            // Vinyl side + track: "B1 - Title"
            $new = self::clean("{$m[1]}{$m[2]} - " . trim($m[3], ' -.'));
        } else {
            $num = null;
            if (preg_match('/^(\d{1,4})\s*[.\-]*\s*(.*)$/u', $s, $m)) {
                $num = strlen($m[1]) === 1 ? sprintf('%02d', (int) $m[1]) : $m[1];
                $rest = $m[2];
            } else {
                $rest = $s;
                if ($r['track_no'] !== null) {
                    $t = (int) $r['track_no'];
                    $num = $f['multi_disc'] && $t < 100 ? sprintf('%d%02d', max(1, (int) ($r['disc_no'] ?? 1)), $t) : sprintf('%02d', $t);
                }
            }
            if ($num === null) {
                return ['', 'no track number in the name or the tags'];
            }
            $rest = trim($rest, ' -.');
            // "Artist - Title"; a bare hyphen separates only in underscore_style names
            // (else "Spider-Man" would become artist "Spider").
            $parts = preg_split($underscored ? '/\s+-\s+|(?<=\S)-(?=\S)/u' : '/\s+-\s+/u', $rest, 2) ?: [$rest];
            $fileArtist = count($parts) === 2 ? trim($parts[0]) : null;
            $fileTitle = trim((string) end($parts));
            if ($fileArtist !== null && $tagArtist !== null && !PathInfo::looseMatch($fileArtist, $tagArtist)) {
                // The "Artist - Title" split didn't find the artist: the whole rest is the title.
                $fileArtist = null;
                $fileTitle = $rest;
            }
            $artist = $tagArtist ?? $fileArtist;
            // Same words, different case/punctuation: the tag. Different words: keep the file's.
            $title = $fileTitle === '' ? $tagTitle
                : ($tagTitle !== null && PathInfo::norm($fileTitle) === PathInfo::norm($tagTitle) ? $tagTitle : $fileTitle);
            // "Madonna , La Isla Bonita": the artist is already at the start of the title
            if ($artist !== null && $title !== null && ($pos = mb_stripos($title, $artist)) === 0) {
                $after = mb_substr($title, mb_strlen($artist));
                if (preg_match('/^\s*[,\-–:\/]\s*(\S.*)$/u', $after, $m)) {   // "Madonna / Holiday" title tags
                    $title = $m[1];
                }
            }
            if ($artist === null || $title === null || $title === '' || PathInfo::norm($title) === PathInfo::norm($artist)) {
                return ['', 'no artist or title in the name or the tags'];
            }
            $new = self::clean("$num - $artist - $title");
        }
        $new .= '.' . strtolower($ext);
        if ($new === $old || PathInfo::fileNameCheck($new)['problems']) {
            return ['', 'no safe automatic name'];
        }
        return ['Rename-Item -LiteralPath ' . self::q($nas . '\\' . $old) . ' -NewName ' . self::q($new), ''];
    }

    private function formatFolder(array $r, string $nas): array
    {
        $f = $this->folder((int) $r['folder_id']);
        $old = (string) $r['name'];
        if ($f['format'] === null || !preg_match('/\[[^\]]+\]\s*$/', $old)) {
            return ['', 'files are in more than one format'];
        }
        $new = (string) preg_replace('/\[[^\]]+\]\s*$/', '[' . $f['format'] . ']', $old);
        return $new === $old ? ['', 'no safe automatic name'] : ['Rename-Item -LiteralPath ' . self::q($nas) . ' -NewName ' . self::q($new), ''];
    }

    /** @return array{year:?int, format:?string, multi_disc:bool} */
    private function folder(int $fid): array
    {
        if (isset($this->folders[$fid])) {
            return $this->folders[$fid];
        }
        $years = $formats = $discs = [];
        foreach (Db::all('SELECT suffix, codec, year, disc_no FROM track WHERE folder_id = ? AND present = 1', [$fid]) as $t) {
            if ($t['year']) {
                $years[(int) $t['year']] = true;
            }
            $sfx = strtolower((string) $t['suffix']);
            $formats[$sfx === 'm4a' ? (strtolower((string) $t['codec']) === 'alac' ? 'ALAC' : 'AAC') : (self::FORMATS[$sfx] ?? '?')] = true;
            if ($t['disc_no']) {
                $discs[(int) $t['disc_no']] = true;
            }
        }
        // A year only when every dated track agrees.
        return $this->folders[$fid] = [
            'year' => count($years) === 1 ? (int) array_key_first($years) : null,
            'format' => count($formats) === 1 && !isset($formats['?']) ? (string) array_key_first($formats) : null,
            'multi_disc' => count($discs) > 1,
        ];
    }

    /** Windows/SMB-safe name. */
    private static function clean(string $s): string
    {
        $s = str_replace([':', '/', '\\', '?', '*', '"', '<', '>', '|'], [' -', '-', '-', '', '', "'", '', '', ''], $s);
        $s = preg_replace('/\s+/', ' ', $s) ?? $s;
        return rtrim(trim($s), ' .');
    }

    private static function nz(mixed $v): ?string
    {
        $v = trim((string) $v);
        return $v === '' ? null : $v;
    }

    /**
     * PowerShell single-quoted literal. PowerShell also ends the string at the curly quotes
     * U+2018, U+2019, U+201A and U+201B, so those are doubled too, or a file name could run code.
     */
    private static function q(string $s): string
    {
        return "'" . strtr($s, ["'" => "''", "\u{2018}" => "\u{2018}\u{2018}", "\u{2019}" => "\u{2019}\u{2019}",
            "\u{201A}" => "\u{201A}\u{201A}", "\u{201B}" => "\u{201B}\u{201B}"]) . "'";
    }
}
