<?php
declare(strict_types=1);

namespace Laf\Scan;

use Laf\Config;
use Laf\Db;

/**
 * Cover art: choose the source for a folder, register it by content hash, and
 * pre-generate fixed sizes under var/covers/<sha1>/ for nginx to serve.
 * Never writes into the library.
 */
final class Covers
{
    public const SIZES = [80, 160, 300, 600];
    public const ORIG_MAX = 1500;
    private const PRIORITY = ['cover', 'folder', 'front', 'album'];
    private const ARTIST = ['artist'];

    public int $generated = 0;
    /** Covers in the database whose files are gone (var/ not restored, or cleaned out): cover id => true. */
    public array $lost = [];

    public function findLost(): int
    {
        $dir = Config::varDir('covers');
        $this->lost = [];
        foreach (Db::all('SELECT id, sha1 FROM cover') as $c) {
            if (!is_file("$dir/" . self::relPath($c['sha1'], self::SIZES[0]))) {
                $this->lost[(int) $c['id']] = true;
            }
        }
        return count($this->lost);
    }

    /** Pick the album cover file among a folder's images (artist.* excluded). */
    public static function pickAlbumImage(array $images): ?string
    {
        return self::pick($images, self::PRIORITY, true);
    }

    /** Pick the artist image (artist.*), if any. */
    public static function pickArtistImage(array $images): ?string
    {
        return self::pick($images, self::ARTIST, false);
    }

    /** Words that mark a scan as NOT the front cover. */
    private const NOT_FRONT = ['back', 'inlay', 'inside', 'tray', 'cd', 'disc', 'disk', 'booklet', 'spine', 'label', 'matrix', 'obi', 'rear', 'artist', 'proof', 'tracklist', 'scan', 'scans', 'sticker', 'media'];

    private static function pick(array $images, array $stems, bool $fallbackLargest): ?string
    {
        $words = static fn (string $name): array => preg_split('/[^a-z0-9]+/', strtolower(pathinfo($name, PATHINFO_FILENAME)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        // 1. Exact stem (cover.jpg, folder.jpg, …) in priority order.
        foreach ($stems as $stem) {
            foreach ($images as $name => $st) {
                if (strtolower(pathinfo($name, PATHINFO_FILENAME)) === $stem && $st['size'] > 0) {
                    return $name;
                }
            }
        }
        // 2. Stem as a word in a longer name ("00. Artist - [Album] - Cd-Front.jpg"), largest first.
        foreach ($stems as $stem) {
            $best = null;
            foreach ($images as $name => $st) {
                $w = $words($name);
                if ($st['size'] > 0 && in_array($stem, $w, true) && ($stem !== 'front' || !array_intersect(['back', 'rear'], $w))
                    && ($best === null || $st['size'] > $images[$best]['size'])) {
                    $best = $name;
                }
            }
            if ($best !== null) {
                return $best;
            }
        }
        if (!$fallbackLargest) {
            return null;
        }
        // 3. Largest image that isn't obviously a back/inlay/disc/artist scan.
        $best = null;
        foreach ($images as $name => $st) {
            if ($st['size'] === 0 || array_intersect($words($name), self::NOT_FRONT)) {
                continue;
            }
            if ($best === null || $st['size'] > $images[$best]['size']) {
                $best = $name;
            }
        }
        return $best;
    }

    /** Register an image file; returns cover id. Regenerates sizes if new. */
    public function fromFile(int $musicFolderId, string $absPath, string $relPath, array $st): ?int
    {
        $existing = Db::one('SELECT id, source_mtime, source_size FROM cover WHERE music_folder_id = ? AND source_path = ? AND embedded = 0', [$musicFolderId, $relPath]);
        if ($existing && !isset($this->lost[(int) $existing['id']]) && (int) $existing['source_mtime'] === $st['mtime'] && (int) $existing['source_size'] === $st['size']) {
            return (int) $existing['id'];
        }
        $bytes = @file_get_contents($absPath);
        if ($bytes === false || $bytes === '') {
            return null;
        }
        return $this->register($musicFolderId, $relPath, $bytes, false, $st['mtime'], $st['size']);
    }

    /** Register embedded art extracted from a track. */
    public function fromBytes(int $musicFolderId, string $relTrackPath, string $bytes, int $mtime): ?int
    {
        return $this->register($musicFolderId, $relTrackPath, $bytes, true, $mtime, strlen($bytes));
    }

    private function register(int $mfId, string $rel, string $bytes, bool $embedded, int $mtime, int $size): ?int
    {
        $sha1 = sha1($bytes);
        $row = Db::one('SELECT id FROM cover WHERE sha1 = ?', [$sha1]);
        $dims = $this->generate($sha1, $bytes);
        if ($dims === null) {
            return $row ? (int) $row['id'] : null;
        }
        if ($row) {
            // The same image in a main and an additional library stays owned by the main one,
            // or the Subsonic API (main libraries only) would lose the main album's cover.
            $owner = Db::one('SELECT c.music_folder_id, mf.kind FROM cover c JOIN music_folder mf ON mf.id = c.music_folder_id WHERE c.id = ?', [$row['id']]);
            if ($owner && (int) $owner['music_folder_id'] !== $mfId && $owner['kind'] === 'main') {
                return (int) $row['id'];
            }
            Db::run('UPDATE cover SET source_path = ?, music_folder_id = ?, embedded = ?, source_mtime = ?, source_size = ? WHERE id = ?',
                [$rel, $mfId, $embedded ? 1 : 0, $mtime, $size, $row['id']]);
            return (int) $row['id'];
        }
        return Db::insert('INSERT INTO cover (sha1, source_path, music_folder_id, embedded, width, height, source_mtime, source_size, generated_at) VALUES (?,?,?,?,?,?,?,?,?)',
            [$sha1, $rel, $mfId, $embedded ? 1 : 0, $dims[0], $dims[1], $mtime, $size, Db::now()]);
    }

    /** Write the size set for a hash (skipped if present). @return array{int,int}|null source dimensions */
    private function generate(string $sha1, string $bytes): ?array
    {
        $dir = Config::varDir('covers/' . substr($sha1, 0, 2) . '/' . $sha1);
        try {
            self::limitImagick();
            // Only decode real raster images, chosen by magic bytes: never let ImageMagick
            // sniff the type (SVG/MVG/MSL coders could read local files).
            $fmt = self::sniff($bytes);
            if ($fmt === null) {
                fwrite(STDERR, "cover: not a JPEG/PNG/GIF/WebP/BMP image ($sha1), skipped\n");
                return null;
            }
            $img = new \Imagick();
            $img->setFormat($fmt);
            // Let libjpeg decode at reduced size: we never need more than ORIG_MAX.
            $img->setOption('jpeg:size', self::ORIG_MAX . 'x' . self::ORIG_MAX);
            $img->readImageBlob($bytes);
            $img->setIteratorIndex(0);
            $first = $img->getImage();     // first frame only (GIF/multi-page)
            $img->clear();
            $img = $first;
            $w = $img->getImageWidth();
            $h = $img->getImageHeight();
            if (is_file("$dir/" . self::SIZES[0] . '.jpg')) {   // the last one written
                $img->clear();
                return [$w, $h];
            }
            if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new \RuntimeException("cannot create $dir");
            }
            $img->setImageColorspace(\Imagick::COLORSPACE_SRGB);
            $img->stripImage();
            $img->setImageFormat('jpeg');
            $img->setImageCompressionQuality(88);
            // Shrink once, then derive every size from the small copy.
            if (max($img->getImageWidth(), $img->getImageHeight()) > self::ORIG_MAX) {
                $img->thumbnailImage(self::ORIG_MAX, self::ORIG_MAX, true);
            }
            $img->writeImage("$dir/orig.jpg");
            foreach (array_reverse(self::SIZES) as $s) {
                // Square tile like Subsonic's grid: fill, then centre-crop.
                $img->cropThumbnailImage($s, $s);
                $img->setImagePage(0, 0, 0, 0);
                $img->writeImage("$dir/$s.jpg");
            }
            $img->clear();
            $this->generated++;
            return [$w, $h];
        } catch (\Throwable $e) {
            fwrite(STDERR, "cover: cannot process image ($sha1): {$e->getMessage()}\n");
            return null;
        }
    }

    private static function sniff(string $b): ?string
    {
        return match (true) {
            str_starts_with($b, "\xFF\xD8\xFF") => 'JPEG',
            str_starts_with($b, "\x89PNG\r\n\x1A\n") => 'PNG',
            str_starts_with($b, 'GIF87a'), str_starts_with($b, 'GIF89a') => 'GIF',
            str_starts_with($b, 'RIFF') && substr($b, 8, 4) === 'WEBP' => 'WEBP',
            str_starts_with($b, 'BM') => 'BMP',
            default => null,
        };
    }

    /** Keep ImageMagick's pixel cache small; larger images spill to disk instead of RAM. */
    private static function limitImagick(): void
    {
        static $done = false;
        if (!$done) {
            \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_MEMORY, 256 * 1024 * 1024);
            \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_MAP, 512 * 1024 * 1024);
            \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_AREA, 128 * 1024 * 1024);
            \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_THREAD, 1);
            $done = true;
        }
    }

    /** Path under var/covers for a hash and requested size (smallest stored >= size). */
    public static function relPath(string $sha1, ?int $size): string
    {
        $pick = 'orig';
        if ($size !== null && $size > 0) {
            foreach (self::SIZES as $s) {
                if ($s >= $size) {
                    $pick = (string) $s;
                    break;
                }
            }
        }
        return substr($sha1, 0, 2) . "/$sha1/$pick.jpg";
    }
}
