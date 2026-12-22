<?php
declare(strict_types=1);

namespace Laf;

/**
 * Applies migrations/<version>_<name>.sql in version order, once each. <version> is the release
 * the change ships in (VERSION), so a database's record says which release its schema is from.
 */
final class Migrator
{
    /** 0.9.0 merged the numbered steps before it. A database with the last of them has it all. */
    private const BASELINE = '0.9.0_schema';
    private const LAST_BEFORE_BASELINE = '0013_recovery_codes';

    public static function run(callable $log): int
    {
        $pdo = Db::pdo();
        $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migration (version VARCHAR(50) PRIMARY KEY, applied_at DATETIME NOT NULL) ENGINE=InnoDB');
        $done = array_flip(array_column(Db::all('SELECT version FROM schema_migration'), 'version'));
        if (isset($done['0001_schema']) && !isset($done[self::BASELINE])) {
            if (!isset($done[self::LAST_BEFORE_BASELINE])) {
                throw new \RuntimeException('This database is from before 0.9.0 and was not fully updated. Run the migrate.php of the copy it came from first.');
            }
            self::record(self::BASELINE);
            $done[self::BASELINE] = true;
            $log('recorded ' . self::BASELINE . ' (this database already has it)');
        }
        $names = array_map(static fn (string $f): string => basename($f, '.sql'), glob(dirname(__DIR__) . '/migrations/*.sql') ?: []);
        usort($names, static fn (string $a, string $b): int => version_compare(self::release($a), self::release($b)) ?: strcmp($a, $b));
        foreach ($names as $name) {
            if (version_compare(self::release($name), Version::get(), '>')) {
                throw new \RuntimeException("migrations/$name.sql belongs to a later release than VERSION (" . Version::get() . ').');
            }
        }
        $applied = 0;
        foreach ($names as $name) {
            if (isset($done[$name])) {
                continue;
            }
            $sql = (string) file_get_contents(dirname(__DIR__) . "/migrations/$name.sql");
            // Strip comments, split on statement-ending semicolons.
            $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? '';
            foreach (array_filter(array_map('trim', explode(";\n", $sql))) as $stmt) {
                // query() + closeCursor(): a statement that returns rows (e.g. a no-op SELECT)
                // must not leave an unbuffered result open for the next one.
                $pdo->query(rtrim($stmt, ';'))->closeCursor();
            }
            self::record($name);
            $log("applied $name");
            $applied++;
        }
        return $applied;
    }

    private static function release(string $name): string
    {
        return explode('_', $name, 2)[0];
    }

    private static function record(string $name): void
    {
        Db::run('INSERT INTO schema_migration (version, applied_at) VALUES (?, ?)', [$name, Db::now()]);
    }
}
