<?php
declare(strict_types=1);

namespace Laf\Scan;

/**
 * Artist, title and track number from a file name, for untagged tracks in additional
 * libraries so they are not all "Unknown". Handles common patterns:
 *   "16 - X-Ite - Down Down Down", "[11] Universe - Everybody Is A Star", "17. Hooked - Heavy",
 *   "10-driver_&_face_-_love_and_peace", "Skitz Mix 13 -15- Marc Aurel - Running",
 *   "Guitar Hero 3 - 10 - Rage Against The Machine - Bulls On Parade", "Cream - Crossroads".
 * Without an " - " separator there is no artist (the title is the cleaned name).
 */
final class NameGuess
{
    /** @return array{artist:?string, title:string, track:?int} */
    public static function parse(string $name): array
    {
        $s = trim($name);
        // underscore_style names
        if (substr_count($s, '_') > substr_count($s, ' ')) {
            $s = str_replace('_', ' ', $s);
        }
        $s = preg_replace('/\(\d{5}\)$/', '', $s) ?? $s;          // "(00001)" duplicate markers
        $s = trim(preg_replace('/\s+/', ' ', $s) ?? $s);
        $track = null;

        // "Artist - 02 - Title" (no further " - " after the number: the left part is the artist)
        if (preg_match('/^(.+?)\s-\s(\d{1,3})\s-\s(.+)$/u', $s, $m) && !str_contains($m[3], ' - ')) {
            return ['artist' => trim($m[1]), 'title' => trim($m[3], " -."), 'track' => ((int) $m[2]) ?: null];
        }
        // "<collection prefix> -15- Artist - Title" / "Guitar Hero 3 - 10 - Artist - Title"
        if (preg_match('/^(.{1,60}?)\s-\s?(\d{1,3})\s?-\s?(.+\s-\s.+)$/u', $s, $m) && !preg_match('/^\d{1,3}$/', trim($m[1]))) {
            $track = (int) $m[2];
            $s = $m[3];
        }
        // Leading track number: "16 - ", "[11] ", "17. ", "12.-", "19.", "10-". Needs a
        // separator or brackets: "3 Doors Down - Kryptonite" is an artist, not track 3.
        if (preg_match('/^(?:[\[(](\d{1,3})[\])]\s*|(\d{1,3})\s*[-.]+\s*)(.+)$/u', $s, $m)) {
            $track ??= (int) ($m[1] !== '' ? $m[1] : $m[2]);
            $s = $m[3];
        }
        if ($track === 0) {
            $track = null;
        }
        $s = trim($s, " -.\t");
        // Artist - Title (also "Artist -Title", "Artist- Title" with one side spaced)
        if (preg_match('/^(.+?)\s+-\s*(.+)$/u', $s, $m) || preg_match('/^(.+?)\s*-\s+(.+)$/u', $s, $m)) {
            $artist = trim($m[1], " -.");
            $title = trim($m[2], " -.");
            if ($artist !== '' && $title !== '') {
                return ['artist' => $artist, 'title' => $title, 'track' => $track];
            }
        }
        return ['artist' => null, 'title' => $s !== '' ? $s : $name, 'track' => $track];
    }

    /** Album from the folder: "CD1", "Disc 2", "disc 1" folders use their parent's name. */
    public static function album(string $folderPath): ?string
    {
        $parts = array_values(array_filter(explode('/', $folderPath), static fn ($p) => $p !== ''));
        if (!$parts) {
            return null;
        }
        $name = (string) array_pop($parts);
        if (preg_match('/^(cd|disc|disk)\s*\d{1,2}$/i', $name) && $parts) {
            $name = (string) array_pop($parts);
        }
        $name = substr_count($name, '_') > substr_count($name, ' ') ? str_replace('_', ' ', $name) : $name;
        return trim($name);
    }
}
