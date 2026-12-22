<?php
declare(strict_types=1);

namespace Laf;

use Laf\Scan\Preflight;

/**
 * Adding and changing libraries in the browser (Settings > Libraries), when config.php doesn't list
 * them itself in 'music_folders'. Folders must be inside one of config.php's 'media_roots', so an
 * admin login can't reach the rest of the server. Nothing is ever deleted: a library is hidden.
 */
final class LibraryAdmin
{
    /** config.php lists the libraries, so they can't be changed here. */
    public static function fixed(): bool
    {
        return Config::inFile('music_folders');
    }

    /** @return array<string, array> path => library_id, marker, local, and maybe library and kind (see addFirst) */
    public static function roots(): array
    {
        $out = [];
        foreach ((array) Config::get('media_roots', []) as $path => $r) {
            $out[rtrim((string) $path, '/')] = (array) $r;
        }
        unset($out['']);   // never the whole server
        return $out;
    }

    /** The media root a folder is in, or null. */
    public static function rootOf(string $path): ?string
    {
        $in = null;   // the innermost, when one is inside another: it may be a disk of its own
        foreach (self::roots() as $root => $_) {
            if (self::overlap($path, $root) && strlen($path) >= strlen($root) && strlen($root) > strlen((string) $in)) {
                $in = $root;
            }
        }
        return $in;
    }

    /** The internal nginx address of a file: by its full path inside a media root, else by library name. */
    public static function accelUri(string $libraryPath, string $libraryName, string $rel): string
    {
        $path = rtrim($libraryPath, '/');
        $base = self::rootOf($path) !== null
            ? rtrim((string) Config::get('accel.files_prefix', '/_files/'), '/') . $path
            : rtrim((string) Config::get('accel.media_prefix', '/_media/'), '/') . '/' . $libraryName;
        return implode('/', array_map('rawurlencode', explode('/', "$base/$rel")));
    }

    /**
     * Every library, hidden ones too.
     * @return array<int, array{id:int, name:string, kind:string, slug:string, hidden:bool, folders:array<int,string>, songs:int}> by id
     */
    public static function all(): array
    {
        $songs = array_column(Db::all('SELECT f.music_folder_id id, COUNT(*) n FROM track t JOIN folder f ON f.id = t.folder_id WHERE t.present = 1 AND f.present = 1 GROUP BY 1'), 'n', 'id');
        $groups = [];
        foreach (Db::all('SELECT id, name, slug, path, kind, library, enabled FROM music_folder ORDER BY sort_order, id') as $r) {
            $key = mb_strtolower((string) ($r['library'] ?? $r['name']));
            $groups[$key] ??= ['id' => (int) $r['id'], 'name' => (string) ($r['library'] ?? $r['name']), 'kind' => (string) $r['kind'], 'slug' => (string) $r['slug'],
                'hidden' => !$r['enabled'], 'folders' => [], 'songs' => 0];
            $groups[$key]['folders'][(int) $r['id']] = (string) $r['path'];
            $groups[$key]['songs'] += (int) ($songs[$r['id']] ?? 0);
        }
        return array_column($groups, null, 'id');
    }

    /** Folders to offer: the media roots and what is directly inside them. @return list<string> */
    public static function suggestions(): array
    {
        $out = [];
        foreach (self::roots() as $root => $_) {
            $out[] = $root;
            foreach (@scandir($root) ?: [] as $e) {
                if (count($out) < 500 && mb_check_encoding($e, 'UTF-8') && !\Laf\Scan\Walker::skipName($e) && is_dir("$root/$e")) {
                    $out[] = "$root/$e";
                }
            }
        }
        return $out;
    }

    /** @throws \InvalidArgumentException with a message for the admin */
    public static function add(string $name, string $kind, string $folder, bool $everyone, int $byUserId): int
    {
        self::changeable();
        $name = self::checkName($name);
        $kind = $kind === 'extra' ? 'extra' : 'main';
        $path = self::checkFolder($folder, ['kind' => $kind]);
        $id = Db::tx(static function () use ($name, $kind, $path, $everyone, $byUserId): int {
            $id = self::insert($name, $kind, $path, null);
            Db::run('INSERT IGNORE INTO user_folder (user_id, music_folder_id) SELECT id, ? FROM user WHERE id = ? OR ?', [$id, $byUserId, $everyone ? 1 : 0]);
            return $id;
        });
        Audit::log('library_added', $byUserId, ['name' => $name, 'kind' => $kind, 'folder' => $path, 'everyone' => $everyone]);
        return $id;
    }

    /**
     * @param array<int, string> $folders the library's own folders by id; '' takes one out
     * @throws \InvalidArgumentException with a message for the admin
     */
    public static function change(int $id, string $name, array $folders, string $extraFolder, int $byUserId): void
    {
        self::changeable();
        $lock = self::noScan();
        $lib = self::all()[$id] ?? throw new \InvalidArgumentException('That library is gone.');
        $move = [];
        $remove = [];
        foreach ($lib['folders'] as $mf => $old) {
            $new = (string) ($folders[$mf] ?? $old);
            if (trim($new) === '') {
                if ($mf === $id) {
                    throw new \InvalidArgumentException("The first folder can't be empty. To stop using the library, hide it.");
                }
                $remove[] = $mf;
            } elseif (rtrim($new, '/') !== $old && rtrim(trim($new), '/') !== $old) {
                $move[$mf] = self::checkFolder($new, Db::one('SELECT * FROM music_folder WHERE id = ?', [$mf]) ?? [], array_values(array_diff_key($lib['folders'], [$mf => 1])));
            }
        }
        $keep = array_keys(array_diff_key($lib['folders'], array_flip($remove)));
        $name = self::checkName($name, $keep, array_keys($lib['folders']));
        $add = trim($extraFolder) === '' ? null : self::checkFolder($extraFolder, ['kind' => $lib['kind']], array_values($lib['folders']));
        $all = [...array_values($move + array_intersect_key($lib['folders'], array_flip($keep))), ...($add === null ? [] : [$add])];
        foreach ($all as $i => $a) {
            foreach (array_slice($all, $i + 1) as $b) {
                if (self::overlap($a, $b)) {
                    throw new \InvalidArgumentException("$a and $b overlap.");
                }
            }
        }
        if ($name === $lib['name'] && !$move && !$remove && $add === null) {
            return;
        }
        Db::tx(static function () use ($id, $lib, $name, $move, $remove, $keep, $add): void {
            foreach ($move as $mf => $path) {
                Db::run('UPDATE music_folder SET path = ? WHERE id = ?', [$path, $mf]);
            }
            foreach ($remove as $mf) {   // becomes a hidden library of its own, so its stars and plays are kept
                Db::run('UPDATE music_folder SET library = NULL, enabled = 0 WHERE id = ?', [$mf]);
            }
            if ($name !== $lib['name']) {
                foreach ($keep as $mf) {   // out of the way first: the new name may be one of theirs
                    Db::run("UPDATE music_folder SET name = CONCAT('renaming:', id) WHERE id = ?", [$mf]);
                }
                foreach ($keep as $mf) {
                    Db::run('UPDATE music_folder SET name = ? WHERE id = ?', [$mf === $id ? $name : self::freeName($name), $mf]);
                }
                self::renameSharePath($lib['name'], $name);
            }
            if ($add !== null) {
                $new = self::insert(self::freeName($name), $lib['kind'], $add, $name);
                Db::run('INSERT IGNORE INTO user_folder (user_id, music_folder_id) SELECT user_id, ? FROM user_folder WHERE music_folder_id = ?', [$new, $id]);
                Db::run('UPDATE music_folder SET enabled = ? WHERE id = ?', [$lib['hidden'] ? 0 : 1, $new]);
            }
            $several = count($keep) + ($add === null ? 0 : 1) > 1;
            Db::run('UPDATE music_folder SET library = ? WHERE id IN (' . implode(',', $keep) . ')', [$several ? $name : null]);
            self::applyRoots();
            Libraries::fixFolderUrls();
        });
        Audit::log('library_changed', $byUserId, ['name' => $lib['name']] + ($name !== $lib['name'] ? ['renamed' => $name] : [])
            + ['folders' => (self::all()[$id] ?? $lib)['folders']]);
    }

    /** @throws \InvalidArgumentException with a message for the admin */
    public static function setHidden(int $id, bool $hidden, int $byUserId): void
    {
        self::changeable();
        $lock = self::noScan();
        $lib = self::all()[$id] ?? throw new \InvalidArgumentException('That library is gone.');
        if ($hidden && $lib['slug'] === '') {
            throw new \InvalidArgumentException("The first library can't be hidden, because Home and the apps use it. You can change its name and folder.");
        }
        if (!$hidden) {
            foreach ($lib['folders'] as $mf => $path) {
                self::checkFolder($path, Db::one('SELECT * FROM music_folder WHERE id = ?', [$mf]) ?? [], array_values(array_diff_key($lib['folders'], [$mf => 1])));
            }
        }
        Db::tx(static function () use ($lib, $hidden): void {
            Db::run('UPDATE music_folder SET enabled = ? WHERE id IN (' . implode(',', array_keys($lib['folders'])) . ')', [$hidden ? 0 : 1]);
            Libraries::fixFolderUrls();
        });
        Audit::log($hidden ? 'library_hidden' : 'library_shown', $byUserId, ['name' => $lib['name']]);
    }

    /**
     * bin/migrate.php: a media root with a 'library' name becomes a library the first time it is
     * seen. After that it is the admin's: renamed, moved or hidden, it isn't added again.
     * @return list<string> what was added
     */
    public static function addFirst(): array
    {
        $added = [];
        foreach (self::roots() as $root => $r) {
            $seen = Settings::seenRoots();
            if (($r['library'] ?? '') === '' || in_array($root, $seen, true)) {
                continue;
            }
            if (!array_filter(array_column(Db::all('SELECT path FROM music_folder'), 'path'), static fn (string $p): bool => self::overlap($p, $root))) {
                $name = self::freeName((string) $r['library'], false);
                self::insert($name, ($r['kind'] ?? 'main') === 'extra' ? 'extra' : 'main', $root, null);
                $added[] = "$name => $root";
            }
            Settings::rootSeen($root);
        }
        self::applyRoots();
        return $added;
    }

    /** The marker and disk type of a library are those of the media root it is in. */
    private static function applyRoots(): void
    {
        $roots = self::roots();
        foreach (Db::all('SELECT id, path FROM music_folder') as $mf) {
            if (($root = self::rootOf((string) $mf['path'])) !== null) {
                Db::run('UPDATE music_folder SET library_id = ?, marker_path = ?, local_disk = ? WHERE id = ?', [...self::proof($root, $roots[$root]), $mf['id']]);
            }
        }
    }

    /** @return array{0:string, 1:string, 2:int} library_id, marker_path, local_disk */
    private static function proof(string $root, array $r): array
    {
        return [(string) ($r['library_id'] ?? ''), (string) ($r['marker'] ?? '') !== '' ? (string) $r['marker'] : "$root/" . Preflight::MARKER, empty($r['local']) ? 0 : 1];
    }

    private static function insert(string $name, string $kind, string $path, ?string $library): int
    {
        // The first library is served at /, other main ones at /<slug>, which no artist in the first
        // may have, and additional ones at /lib/<slug>.
        $first = !Db::value("SELECT 1 FROM music_folder WHERE slug = ''") && $kind === 'main';
        $taken = array_fill_keys(array_column(Db::all('SELECT slug FROM music_folder'), 'slug'), true)
            + ($kind === 'extra' ? [] : array_fill_keys(array_column(Db::all("SELECT f.url_path FROM folder f JOIN folder p ON p.id = f.parent_id WHERE p.parent_id IS NULL AND p.url_path = ''"), 'url_path'), true));
        $root = (string) self::rootOf($path);
        return Db::insert('INSERT INTO music_folder (name, slug, path, sort_order, kind, library, library_id, marker_path, local_disk)
                           SELECT ?, ?, ?, COALESCE(MAX(sort_order), -1) + 1, ?, ?, ?, ?, ? FROM music_folder',
            [$name, $first ? '' : Slug::unique(Slug::make($name), $taken, $kind === 'main'), $path, $kind, $library, ...self::proof($root, self::roots()[$root])]);
    }

    private static function changeable(): void
    {
        if (self::fixed()) {
            throw new \InvalidArgumentException('The libraries are set in the config file.');
        }
    }

    /** Is one folder the other, or inside it? */
    private static function overlap(string $a, string $b): bool
    {
        return str_starts_with("$a/", "$b/") || str_starts_with("$b/", "$a/");
    }

    /**
     * Keeps scans out while a library is changed: a scan works from the folders and addresses it
     * read at its start. Released with the returned handle.
     * @return resource
     */
    private static function noScan()
    {
        $file = Config::varDir('scan.lock');
        $lock = @fopen($file, 'c') ?: @fopen($file, 'r');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new \InvalidArgumentException('A scan is running. Try again when it has finished.');
        }
        return $lock;
    }

    /**
     * @param list<int> $keep music folders whose names may be reused
     * @param list<int> $own all those of the library, with any being taken out
     */
    private static function checkName(string $name, array $keep = [0], array $own = [0]): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if (!preg_match('~^[^\x00-\x1f/\\\\]{1,60}$~uD', $name)) {
            throw new \InvalidArgumentException('Give it a name of up to 60 characters, without slashes.');
        }
        // The database decides what is the same: it ignores capitals and accents.
        $same = Db::value('SELECT name FROM music_folder WHERE (name = ? AND id NOT IN (' . implode(',', $keep) . ')) OR (library = ? AND id NOT IN (' . implode(',', $own) . ')) LIMIT 1', [$name, $name]);
        if ($same !== null) {
            throw new \InvalidArgumentException("There is already a library called \u{201C}$same\u{201D}. It may be hidden.");
        }
        return $name;
    }

    /** $base, or $base-2, $base-3… ($plain false: the name itself is taken by the library). */
    private static function freeName(string $base, bool $grouped = true): string
    {
        $name = $base;
        for ($n = 2; $grouped || Db::value('SELECT 1 FROM music_folder WHERE name = ?', [$name]); $n++) {
            $name = "$base-$n";
            $grouped = false;
        }
        return $name;
    }

    /**
     * The folder, if it may be used: inside a media root, not shared with another library, and
     * passing the same checks as before a scan (so a move can't make the library look empty).
     * @param array $mf the music_folder row it is for, or just its kind
     * @param list<string> $also other folders of the same library
     */
    private static function checkFolder(string $path, array $mf, array $also = []): string
    {
        if (!mb_check_encoding($path, 'UTF-8')) {
            throw new \InvalidArgumentException("That folder's name has characters that can't be used.");
        }
        $path = rtrim($path, '/');
        $path = self::rootOf($path) !== null && @is_dir($path) ? $path : rtrim(trim($path), '/');   // a name may end in a space
        $root = self::rootOf($path);
        $real = $root === null || preg_match('~(^|/)\.\.?(/|$)|//|[\x00-\x1f]~', $path) ? false : @realpath($path);
        $rootReal = $root === null ? false : @realpath($root);
        if ($root === null || $path === '') {
            throw new \InvalidArgumentException('Choose a folder in ' . (implode(' or ', array_keys(self::roots())) ?: "one of the config file's media_roots, of which there are none yet") . '.');
        }
        if ($real === false || $rootReal === false || !is_dir($real) || ($real !== $rootReal && !str_starts_with($real, "$rootReal/"))) {
            throw new \InvalidArgumentException("Lossless and Found can't find or read $path.");
        }
        foreach (Db::all('SELECT id, name, path, enabled FROM music_folder') as $r) {
            $other = (string) $r['path'];
            if ((int) $r['id'] === (int) ($mf['id'] ?? 0)) {
                continue;
            }
            if ($other === $path && !$r['enabled'] && !in_array($other, $also, true)) {
                throw new \InvalidArgumentException("The hidden library \u{201C}{$r['name']}\u{201D} uses $path. Show that one instead.");
            }
            if (($r['enabled'] || in_array($other, $also, true)) && (self::overlap($other, $path) || self::overlap(@realpath($other) ?: $other, $real))) {
                throw new \InvalidArgumentException("$path overlaps with $other, which is in the library \u{201C}{$r['name']}\u{201D}.");
            }
        }
        [$id, $marker, $local] = self::proof($root, self::roots()[$root]);
        $r = Preflight::check(['path' => $path, 'library_id' => $id, 'marker_path' => $marker, 'local_disk' => $local] + $mf);
        foreach ($r['checks'] as $c) {
            if (!$c['ok']) {
                throw new \InvalidArgumentException($c['check'] === 'top_level_count' && $r['top_count'] === 0 ? "$path is empty."
                    : ucfirst($c['detail']) . '.' . ($c['check'] === 'top_level_count' ? ' If that is right, allow more to be gone in Settings > Server first.' : ''));
            }
        }
        return $path;
    }

    private static function renameSharePath(string $from, string $to): void
    {
        $paths = (array) Config::get('library_share_paths');
        if (isset($paths[$from]) && !Config::inFile('library_share_paths')) {
            $paths[$to] = $paths[$from];
            unset($paths[$from]);
            Settings::save(['library_share_paths' => $paths]);
        }
    }
}
