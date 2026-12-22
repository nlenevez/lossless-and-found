<?php
// Local development config (docker compose in dev/). Not for production.
$base = require __DIR__ . '/../config/config.example.php';
return array_replace($base, [
    'db' => [
        'dsn'  => 'mysql:host=db;port=3306;dbname=laf;charset=utf8mb4',
        'user' => 'laf',
        'pass' => 'devpass',
    ],
    'music_folders' => [
        'Music' => ['path' => '/library/Music', 'library_id' => 'dev-fixtures', 'marker' => ''],
        // Additional library fixture: loose files, found by their tags.
        'Singles' => ['path' => '/library/Singles', 'library_id' => 'dev-singles', 'marker' => '', 'kind' => 'extra'],
        // One library over two folders.
        'Misc' => ['paths' => ['/library/MP3', '/library/MP3 #4'], 'library_id' => 'dev-misc', 'marker' => '', 'kind' => 'extra'],
        'Choir' => ['path' => '/library/Choir', 'library_id' => 'dev-choir', 'marker' => '', 'kind' => 'extra'],
    ],
    'collection_folders' => ['Compilations', 'Soundtracks'],
    'library_share_paths' => ['Music' => '\\\\nas\\music'],
    'timezone' => 'Australia/Sydney',
    'var_dir' => '/app/var',
    'secret_key_file' => '/app/var/dev-secret.key',
    'ffmpeg' => '/usr/bin/ffmpeg',
    'base_url' => 'http://127.0.0.1:18080',
]);
