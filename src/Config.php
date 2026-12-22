<?php
declare(strict_types=1);

namespace Laf;

final class Config
{
    private static ?array $data = null;

    public static function load(?string $file = null): array
    {
        if (self::$data !== null && $file === null) {
            return self::$data;
        }
        $file ??= getenv('LAF_CONFIG') ?: dirname(__DIR__) . '/config/config.php';
        if (!is_file($file)) {
            throw new \RuntimeException("Config file not found: $file");
        }
        $cfg = require $file;
        if (!is_array($cfg)) {
            throw new \RuntimeException("Config file must return an array: $file");
        }
        date_default_timezone_set($cfg['timezone'] ?? 'UTC');
        return self::$data = $cfg;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        [$found, $value] = self::file($key);
        return $found ? $value : (array_key_exists($key, Settings::DEFAULTS) ? Settings::get($key) : $default);
    }

    /** Is it set in config.php? Then it can't be changed in the browser. */
    public static function inFile(string $key): bool
    {
        return self::file($key)[0];
    }

    /** @return array{0:bool, 1:mixed} */
    private static function file(string $key): array
    {
        $node = self::load();
        foreach (explode('.', $key) as $part) {
            if (!is_array($node) || !array_key_exists($part, $node)) {
                return [false, null];
            }
            $node = $node[$part];
        }
        return [true, $node];
    }

    public static function varDir(string $sub = ''): string
    {
        $dir = rtrim((string) self::get('var_dir'), '/');
        return $sub === '' ? $dir : "$dir/" . ltrim($sub, '/');
    }
}
