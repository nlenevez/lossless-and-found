<?php
declare(strict_types=1);

namespace Laf\Scan;

use Laf\Config;

/**
 * Checks a music folder is really there before a scan may trust what it sees.
 * An unmounted NFS share looks like an empty directory; a scan that believed
 * it would mark the whole library missing. Every check must pass or the scan
 * writes nothing. A scan that finds nothing must never empty
 * the library.
 */
final class Preflight
{
    public const MARKER = '.laf-library';

    /**
     * @param array $mf music_folder row (path, library_id, last_good_top_count)
     * @return array{ok:bool, checks:list<array{check:string, ok:bool, detail:string}>, top_count:int}
     */
    public static function check(array $mf): array
    {
        $root = rtrim((string) $mf['path'], '/');
        $checks = [];
        $add = static function (string $check, bool $ok, string $detail) use (&$checks): bool {
            $checks[] = ['check' => $check, 'ok' => $ok, 'detail' => $detail];
            return $ok;
        };
        $topCount = 0;

        $timeout = (int) Config::get('scan.preflight_timeout_s', 60);
        $alarm = function_exists('pcntl_alarm') && function_exists('pcntl_signal');
        if ($alarm) {
            pcntl_async_signals(true);
            pcntl_signal(SIGALRM, static function (): never {
                throw new \RuntimeException('preflight timed out (library not responding)');
            });
            pcntl_alarm($timeout);
        }

        try {
            $there = is_dir($root) && is_readable($root);
            if (!$add('root_exists', $there, $there ? $root : "$root is missing or cannot be read")) {
                return self::result(false, $checks, 0);
            }

            // A missing mount leaves the bare mountpoint directory on the system disk. Folders that
            // really are on the system disk say so in config.php ('local' => true); for them the
            // marker and the entry count below still catch an empty or wrong folder.
            $local = (bool) ($mf['local_disk'] ?? false);
            $rootDev = @stat($root)['dev'] ?? null;
            $sysDev = @stat('/')['dev'] ?? null;
            if (!$add('separate_filesystem', $rootDev !== null && ($local || $rootDev !== $sysDev),
                "library dev=$rootDev, / dev=$sysDev" . ($local ? " (local disk, not a mount)" : ($rootDev === $sysDev
                    ? ": on the system disk, so probably not mounted. If the music really is stored there, add 'local' => true to this library in config.php and run bin/migrate.php" : '')))) {
                return self::result(false, $checks, 0);
            }

            // Marker: <root>/.laf-library by default, or an explicit path (e.g. the top
            // of the NFS mount when the music root is a subfolder of it). Same strict check.
            $markerPath = (string) ($mf['marker_path'] ?? '') !== '' ? (string) $mf['marker_path'] : "$root/" . self::MARKER;
            $marker = @file_get_contents($markerPath);
            $expected = (string) ($mf['library_id'] ?? '');
            $found = $marker === false ? null : trim($marker);
            if (!$add('marker', $found !== null && $expected !== '' && hash_equals($expected, $found),
                $found === null ? "marker file missing: $markerPath" : ($found === $expected ? 'matches' : "contents '$found' do not match config"))) {
                return self::result(false, $checks, 0);
            }

            $entries = @scandir($root);
            if (!$add('listable', $entries !== false, $entries === false ? 'scandir failed' : 'ok')) {
                return self::result(false, $checks, 0);
            }
            // Main libraries count top-level folders (artists). Additional libraries may be
            // flat (thousands of files in one folder), so they count every entry.
            $extra = ($mf['kind'] ?? 'main') === 'extra';
            foreach ($entries as $e) {
                if (!Walker::skipName($e) && ($extra || is_dir("$root/$e"))) {
                    $topCount++;
                }
            }
            $last = (int) ($mf['last_good_top_count'] ?? 0);
            $min = (float) Config::get('scan.min_top_level_ratio', 0.9);
            // Empty is allowed only for a library that has never held anything (a folder just
            // created for a new library); the mount and marker checks
            // above still apply. Once it has had tracks, empty means "not mounted" again.
            $neverFilled = $last === 0 && isset($mf['id']) && !\Laf\Db::value(
                'SELECT 1 FROM track t JOIN folder f ON f.id = t.folder_id WHERE f.music_folder_id = ? LIMIT 1', [(int) $mf['id']]);
            $ok = ($topCount > 0 || $neverFilled) && ($last === 0 || $topCount >= (int) floor($last * $min));
            $add('top_level_count', $ok, "found $topCount top-level " . ($extra ? 'entries' : 'folders') . ($last ? ", last good scan had $last" : ($topCount === 0 && $neverFilled ? ', new empty library' : ', first scan')));
            return self::result($ok, $checks, $topCount);
        } catch (\Throwable $e) {
            $add('exception', false, $e->getMessage());
            return self::result(false, $checks, $topCount);
        } finally {
            if ($alarm) {
                pcntl_alarm(0);
            }
        }
    }

    private static function result(bool $ok, array $checks, int $top): array
    {
        return ['ok' => $ok, 'checks' => $checks, 'top_count' => $top];
    }
}
