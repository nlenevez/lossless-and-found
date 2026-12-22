<?php
declare(strict_types=1);

namespace Laf;

/**
 * The server settings an admin may change in the browser. A value in config.php wins and can't be
 * changed here. Left out on purpose: anything that names a file, a program or a trusted machine,
 * or that could lock everyone out, so that a stolen admin login can't reach it.
 */
final class Settings
{
    /** Config key => its default. */
    public const DEFAULTS = [
        'default_look' => 'shelf',
        'timezone' => 'UTC',
        'limits.tracks_per_hour' => 300,
        'limits.downloads_per_hour' => 1500,
        'sessions.lifetime_days' => 90,
        'sessions.sensitive_recheck_minutes' => 15,
        'scan.min_top_level_ratio' => 0.9,
        'collection_folders' => ['Compilations', 'Soundtracks'],
        'library_share_paths' => [],
        'sonos.transcode' => 'flac',
    ];
    /** Set while albums have to be worked out again: a changed collection_folders. */
    private const REDERIVE = 'rederive';

    private static ?array $rows = null;

    public static function get(string $key): mixed
    {
        return self::rows()[$key] ?? self::DEFAULTS[$key];
    }

    public static function useTimezone(): void
    {
        date_default_timezone_set((string) Config::get('timezone'));
    }

    /** @param array<string, mixed> $values already checked */
    public static function save(array $values): void
    {
        $write = static function () use ($values): void {
            foreach ($values as $k => $v) {
                if (!array_key_exists($k, self::DEFAULTS)) {
                    throw new \InvalidArgumentException("not a setting: $k");
                }
                self::put($k, $v);
            }
            if (array_key_exists('collection_folders', $values)) {
                self::put(self::REDERIVE, bin2hex(random_bytes(8)));
            }
        };
        Db::pdo()->inTransaction() ? $write() : Db::tx($write);
        self::$rows = null;
    }

    /** A token to hand back to rederived(), or null if there is nothing to redo. */
    public static function rederiveToken(): ?string
    {
        return self::rows()[self::REDERIVE] ?? null;
    }

    /** Done, unless the folders were changed again meanwhile. */
    public static function rederived(string $token): void
    {
        Db::run('DELETE FROM setting WHERE name = ? AND JSON_UNQUOTE(value) = ?', [self::REDERIVE, $token]);
    }

    /** Media roots that have had their first library: see LibraryAdmin::addFirst(). @return list<string> */
    public static function seenRoots(): array
    {
        return (array) (self::rows()['roots_seen'] ?? []);
    }

    public static function rootSeen(string $root): void
    {
        self::put('roots_seen', [...self::seenRoots(), $root]);
        self::$rows = null;
    }

    private static function put(string $name, mixed $value): void
    {
        Db::run('INSERT INTO setting (name, value) VALUES (?, ?) AS n ON DUPLICATE KEY UPDATE value = n.value',
            [$name, json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
    }

    private static function rows(): array
    {
        if (self::$rows === null) {
            self::$rows = [];
            try {
                foreach (Db::all('SELECT name, value FROM setting') as $r) {
                    self::$rows[$r['name']] = json_decode((string) $r['value'], true);
                }
            } catch (\PDOException $e) {   // no table until migrate.php has run; or no database at all
                if ($e->getCode() !== '42S02') {
                    error_log('laf: settings not read: ' . $e->getMessage());
                }
            }
        }
        return self::$rows;
    }
}
