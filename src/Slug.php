<?php
declare(strict_types=1);

namespace Laf;

/** Folder slugs and sort names for friendly URLs and the index. */
final class Slug
{
    /** Top-level URL segments owned by the app; a top-level folder slug may not take these. */
    public const RESERVED = [
        'home', 'index', 'playing', 'starred', 'playlists', 'playlist', 'search', 'stats',
        'settings', 'login', 'logout', 'rest', 's', 'api', 'assets', 'cover', 'stream',
        'queue', 'partial', 'healthz', 'lib', 'share', 'shares', 'library', '_media', '_files', '_covers', 'setup', 'sonos', 'ws', 'sidebar', 'favicon.ico', 'robots.txt',
    ];

    private const ARTICLES = ['the ', 'a ', 'an '];

    public static function make(string $name): string
    {
        static $tr = null;
        $tr ??= \Transliterator::create('Any-Latin; Latin-ASCII; Lower()');
        $s = $tr ? $tr->transliterate($name) : strtolower($name);
        $s = str_replace(['&', '+'], [' and ', ' plus '], (string) $s);
        $s = str_replace(["'", '’', '`'], '', $s);   // "that's" → "thats", not "that-s"
        $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
        $s = trim($s, '-');
        if ($s === '') {
            $s = 'item';
        }
        return substr($s, 0, 200);
    }

    /** Make $base unique against $taken (a set of slugs in use among siblings). */
    public static function unique(string $base, array $taken, bool $topLevel): string
    {
        $slug = $base;
        $n = 2;
        while (isset($taken[$slug]) || ($topLevel && in_array($slug, self::RESERVED, true))) {
            $slug = "$base-$n";
            $n++;
        }
        return $slug;
    }

    /** Sort key: lowercased, leading article dropped ("The Ataris" sorts under A). */
    public static function sortName(string $name): string
    {
        $s = mb_strtolower(trim($name));
        foreach (self::ARTICLES as $a) {
            if (str_starts_with($s, $a) && mb_strlen($s) > strlen($a)) {
                return mb_substr($s, strlen($a));
            }
        }
        return $s;
    }

    /** Index letter for a sort name: A–Z, or '#'. */
    public static function letter(string $sortName): string
    {
        $c = strtoupper(substr(self::make($sortName), 0, 1));
        return ctype_alpha($c) ? $c : '#';
    }
}
