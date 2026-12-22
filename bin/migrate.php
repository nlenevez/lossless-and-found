<?php
declare(strict_types=1);

// Apply pending database migrations, then make sure the configured music folders exist.

use Laf\Config;
use Laf\Db;
use Laf\Migrator;
use Laf\Slug;

require dirname(__DIR__) . '/vendor/autoload.php';
Config::load();

$n = Migrator::run(static fn (string $m) => print("$m\n"));
echo $n === 0 ? "schema up to date\n" : "$n migration(s) applied\n";

// Without 'music_folders' in config.php, libraries are managed in the browser. This only adds the
// ones a new media root comes with, once.
if (!\Laf\LibraryAdmin::fixed()) {
    \Laf\Libraries::detachRemoved();
    foreach (\Laf\LibraryAdmin::addFirst() as $added) {
        echo "library added: $added\n";
    }
    \Laf\Libraries::fixFolderUrls();
    exit;
}

// Sync music_folder rows with config. The first configured folder is the default,
// served at the URL root (slug ''); others get /<slug>/ prefixes.
$first = true;
$order = 0;
$names = [];
foreach ((array) Config::get('music_folders', []) as $name => $mf) {
    // 'paths' => [...]: one library over several folders. Each path is
    // its own music folder, named <library>, <library>-2, …; nginx needs /_media/<that name>/.
    $paths = isset($mf['paths']) ? array_values((array) $mf['paths']) : [(string) $mf['path']];
    $libraryId = (string) $mf['library_id'];
    $markerPath = isset($mf['marker']) && $mf['marker'] !== '' ? (string) $mf['marker'] : null;
    // 'kind' => 'extra': an additional library (tag index, web UI only, no health checks).
    $kind = ($mf['kind'] ?? 'main') === 'extra' ? 'extra' : 'main';
    $local = !empty($mf['local']) ? 1 : 0;   // on the server's own disk, not a mount
    foreach ($paths as $i => $p) {
        $path = rtrim((string) $p, '/');
        $mfName = $i === 0 ? (string) $name : $name . '-' . ($i + 1);
        $library = count($paths) > 1 ? (string) $name : null;
        $slug = $first ? '' : Slug::make($mfName);
        $names[] = $mfName;
        $row = Db::one('SELECT id FROM music_folder WHERE name = ?', [$mfName]);
        if ($row) {
            Db::run('UPDATE music_folder SET path = ?, slug = ?, sort_order = ?, library_id = ?, marker_path = ?, kind = ?, library = ?, local_disk = ?, enabled = 1 WHERE id = ?', [$path, $slug, $order, $libraryId, $markerPath, $kind, $library, $local, $row['id']]);
        } else {
            Db::run('INSERT INTO music_folder (name, slug, path, sort_order, library_id, marker_path, kind, library, local_disk) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [$mfName, $slug, $path, $order, $libraryId, $markerPath, $kind, $library, $local]);
            echo "music folder added: $mfName => $path ($kind" . ($library !== null ? ", library $library" : '') . ($kind === 'extra' ? '; grant access per user in Settings > Users' : '') . ")\n";
        }
        $first = false;
        $order++;
    }
}
// Music folders no longer in config are disabled, never deleted.
if ($names) {
    $in = implode(',', array_fill(0, count($names), '?'));
    Db::run("UPDATE music_folder SET enabled = 0 WHERE name NOT IN ($in)", $names);
}
\Laf\Libraries::detachRemoved();
// Additional libraries: folder-tree URLs follow the library (lib/<library>/folders/...).
if (($moved = \Laf\Libraries::fixFolderUrls()) > 0) {
    echo "folder URLs re-pointed for $moved music folder(s)\n";
}
