<?php
declare(strict_types=1);

namespace Laf\Scan;

/** Filesystem listing rules shared by the preflight and the scanner. */
final class Walker
{
    public const AUDIO = [
        'flac' => 'audio/flac', 'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'aac' => 'audio/aac',
        'ogg' => 'audio/ogg', 'oga' => 'audio/ogg', 'opus' => 'audio/ogg', 'wav' => 'audio/wav',
        'aif' => 'audio/aiff', 'aiff' => 'audio/aiff', 'wma' => 'audio/x-ms-wma', 'ape' => 'audio/x-ape',
        'mpc' => 'audio/x-musepack', 'wv' => 'audio/x-wavpack', 'dsf' => 'audio/x-dsf', 'dff' => 'audio/x-dff',
        'dts' => 'audio/vnd.dts',   // always transcoded (no browser decodes DTS); see Stream::playable
    ];

    public const IMAGE = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];

    /** Names never treated as library content (hidden, Synology/Windows/macOS clutter). */
    public static function skipName(string $name): bool
    {
        return $name === '.' || $name === '..' || $name[0] === '.'
            || $name === '@eaDir' || $name === '#recycle' || $name === '#snapshot'
            || strcasecmp($name, 'Thumbs.db') === 0 || strcasecmp($name, 'desktop.ini') === 0;
    }

    /**
     * List a directory: subdirectories, audio files and images (with stat).
     * Throws on read errors, so a failing mount aborts the scan, not "empties" a folder.
     * @return array{dirs:list<string>, audio:array<string,array{size:int,mtime:int}>, images:array<string,array{size:int,mtime:int}>}
     */
    public static function list(string $dir): array
    {
        $entries = @scandir($dir);
        if ($entries === false) {
            throw new \RuntimeException("cannot list directory: $dir");
        }
        $out = ['dirs' => [], 'audio' => [], 'images' => []];
        foreach ($entries as $e) {
            if (self::skipName($e)) {
                continue;
            }
            $p = "$dir/$e";
            $st = @stat($p);
            if ($st === false) {
                throw new \RuntimeException("cannot stat: $p");
            }
            if (($st['mode'] & 0170000) === 0040000) {
                $out['dirs'][] = $e;
                continue;
            }
            $ext = strtolower(pathinfo($e, PATHINFO_EXTENSION));
            if (isset(self::AUDIO[$ext])) {
                $out['audio'][$e] = ['size' => (int) $st['size'], 'mtime' => (int) $st['mtime']];
            } elseif (in_array($ext, self::IMAGE, true)) {
                $out['images'][$e] = ['size' => (int) $st['size'], 'mtime' => (int) $st['mtime']];
            }
        }
        return $out;
    }
}
