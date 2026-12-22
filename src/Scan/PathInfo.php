<?php
declare(strict_types=1);

namespace Laf\Scan;

/** What a folder or file name says, for album fallbacks and health checks. */
final class PathInfo
{
    /** "Bloody Tourists (1978) [FLAC]" → album "Bloody Tourists", year 1978, format FLAC. */
    public static function album(string $folder): array
    {
        $album = $folder;
        $format = null;
        $year = null;
        if (preg_match('/\s*\[([^\]]+)\]\s*$/', $album, $m)) {
            $format = strtoupper(trim($m[1]));
            $album = substr($album, 0, -strlen($m[0]));
        }
        if (preg_match('/\s*\((\d{4})\)\s*$/', $album, $m)) {
            $year = (int) $m[1];
            $album = substr($album, 0, -strlen($m[0]));
        }
        return ['album' => trim($album) !== '' ? trim($album) : $folder, 'year' => $year, 'format' => $format];
    }

    /**
     * Leading track number in a filename: "03 - 10cc - Title.flac" → 3; "1-03 Title" → 3;
     * box-set style "203 - Artist - Title" → disc 2, track 3 (returned as [track, disc]).
     * @return array{0:?int,1:?int}
     */
    public static function trackNo(string $file): array
    {
        if (preg_match('/^\s*(\d{1,2})[-.](\d{1,3})\b/', $file, $m)) {
            return [(int) $m[2], (int) $m[1]];
        }
        if (preg_match('/^\s*(\d{1,4})\b/', $file, $m)) {
            $n = (int) $m[1];
            return strlen($m[1]) >= 3 && $n >= 100 ? [$n % 100, intdiv($n, 100)] : [$n, null];
        }
        return [null, null];
    }

    /** "Tim & Neil Finn - She Will Have Her Way" → ['artist' => 'Tim & Neil Finn', 'album' => 'She Will Have Her Way']. */
    public static function artistAlbum(string $album): array
    {
        if (preg_match('/^(.+?)\s+-\s+(.+)$/u', $album, $m)) {
            return ['artist' => trim($m[1]), 'album' => trim($m[2])];
        }
        return ['artist' => null, 'album' => $album];
    }

    /** Is this top-level folder name a configured collection (Compilations, Soundtracks, …)? */
    public static function isCollection(?string $topLevelName): bool
    {
        if ($topLevelName === null) {
            return false;
        }
        foreach ((array) \Laf\Config::get('collection_folders', []) as $c) {
            if (strcasecmp((string) $c, $topLevelName) === 0) {
                return true;
            }
        }
        return false;
    }

    /** First path segment of a relative folder path ('' for the root). */
    public static function topLevel(string $relPath): ?string
    {
        return $relPath === '' ? null : explode('/', $relPath, 2)[0];
    }

    /**
     * The naming convention: album folders
     * "Album (YYYY) [FMT]", tracks "NN - Artist - Title.ext" where NN is 2 digits on
     * single-disc albums and 3 digits (disc + 2-digit track) on multi-disc albums;
     * 4 digits (zero-padded disc) when an album has 10+ discs. Vinyl archives use
     * side + track: "B1 - Title.ext". Lowercase extensions.
     * @return list<string> what's wrong with an album folder name (empty = fine)
     */
    public static function albumNameProblems(string $name): array
    {
        if (preg_match('/^.+ \(\d{4}\) \[[A-Z0-9][^\]]*\]$/', $name)) {
            return [];
        }
        $p = [];
        if (preg_match('/\((FLAC|MP3|M4A|AAC|ALAC|WAV|DSD)[^)]*\)\s*$/i', $name)) {
            $p[] = 'format in ( ) not [ ]';
        } elseif (!preg_match('/\[[^\]]+\]\s*$/', $name)) {
            $p[] = 'no [FORMAT]';
        }
        if (preg_match('/\[(\d{4})\]/', $name)) {
            $p[] = 'year in [ ] not ( )';
        } elseif (!preg_match('/\(\d{4}\)/', $name)) {
            $p[] = 'no (year)';
        }
        if (preg_match('/\((cd|disc|disk)\s*\d+\)/i', $name)) {
            $p[] = 'disc number in the album name';
        }
        return $p ?: ['not "Album (YYYY) [FORMAT]"'];
    }

    /** @return array{problems:list<string>, artist:?string, title:?string, digits:?int, disc:?int, track:?int} */
    public static function fileNameCheck(string $file): array
    {
        $ext = pathinfo($file, PATHINFO_EXTENSION);
        $stem = pathinfo($file, PATHINFO_FILENAME);
        $p = [];
        if ($ext !== strtolower($ext)) {
            $p[] = 'uppercase extension';
        }
        // Vinyl archives: side + track, "B1 - Title" (or "B1 - Artist - Title").
        if (preg_match('/^([A-Z])(\d{1,2}) - (.+)$/u', $stem, $m)) {
            $parts = explode(' - ', $m[3], 2);
            return ['problems' => $p, 'artist' => count($parts) === 2 ? $parts[0] : null, 'title' => end($parts),
                'digits' => 'side', 'disc' => null, 'track' => null, 'side' => $m[1] . $m[2]];
        }
        if (preg_match('/^([A-Z])(\d{1,2})\s*[.\-_]\s*\S/u', $stem) || preg_match('/^([A-Z])(\d{1,2}) (?!-)/u', $stem)) {
            $p[] = 'vinyl side/track: use "B1 - Title"';
            return ['problems' => $p, 'artist' => null, 'title' => null, 'digits' => 'side', 'disc' => null, 'track' => null, 'side' => null];
        }
        if (preg_match('/^(\d{2,4}) - (.+?) - (.+)$/u', $stem, $m)) {
            $d = strlen($m[1]);
            $n = (int) $m[1];
            $disc = $d >= 3 ? intdiv($n, 100) : null;
            return ['problems' => $p, 'artist' => $m[2], 'title' => $m[3], 'digits' => $d, 'disc' => $disc, 'track' => $d >= 3 ? $n % 100 : $n, 'side' => null];
        }
        if (preg_match('/^\d{1,4}[-_]\S/', $stem) && str_contains($stem, '_')) {
            $p[] = 'underscores / no spaces';
        } elseif (preg_match('/^\d{1,4} - [^-]+$/u', $stem)) {
            $p[] = 'no artist (expected "NN - Artist - Title")';
        } elseif (preg_match('/^\d{1,4} (?!-)/', $stem)) {
            $p[] = 'missing " - " after the number';
        } elseif (preg_match('/^\d - /', $stem)) {
            $p[] = 'single-digit track number';
        } elseif (!preg_match('/^\d/', $stem)) {
            $p[] = 'no track number';
        } else {
            $p[] = 'not "NN - Artist - Title"';
        }
        return ['problems' => $p, 'artist' => null, 'title' => null, 'digits' => null, 'disc' => null, 'track' => null, 'side' => null];
    }

    /** Loose equality for names that went through a filesystem (":" "/" "?" replaced, feat. dropped…). */
    public static function looseMatch(?string $a, ?string $b): bool
    {
        $x = self::norm($a);
        $y = self::norm($b);
        if ($x === '' || $y === '') {
            return true;   // nothing to compare
        }
        return $x === $y || str_contains($x, $y) || str_contains($y, $x);
    }

    /**
     * Album order key: vinyl side+track from the filename (A1 < A2 < B1), else disc/track
     * tags, else the number in the filename (203 = disc 2 track 3), else 0.
     */
    public static function sortKey(string $file, ?int $discTag, ?int $trackTag): int
    {
        if (preg_match('/^([A-Z])(\d{1,2})\b/', $file, $m)) {
            return (ord($m[1]) - 64) * 1000 + (int) $m[2];
        }
        if ($trackTag !== null) {
            return max(1, $discTag ?? 1) * 1000 + $trackTag;
        }
        [$n, $disc] = self::trackNo($file);
        return $n !== null ? max(1, $disc ?? 1) * 1000 + $n : 0;
    }

    /** "CD1", "Disc 2", "CD 03" etc. */
    public static function isDiscFolder(string $name): bool
    {
        return (bool) preg_match('/^(cd|disc|disk)\s*\d+\b/i', trim($name));
    }

    /** Normalise for comparisons: case, accents, punctuation, &/and, leading article. */
    public static function norm(?string $s): string
    {
        if ($s === null) {
            return '';
        }
        static $tr = null;
        $tr ??= \Transliterator::create('Any-Latin; Latin-ASCII; Lower()');
        $s = $tr ? (string) $tr->transliterate($s) : strtolower($s);
        $s = str_replace('&', ' and ', $s);
        $s = preg_replace('/^(the|a|an)\s+/', '', $s) ?? $s;
        return preg_replace('/[^a-z0-9]+/', '', $s) ?? $s;
    }
}
