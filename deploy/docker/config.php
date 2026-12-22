<?php
// Settings in Docker. They come from .env (see .env.example). For the rest, put a config.php in the
// data volume that returns only what you want to change; the wiki page Configuration lists it all.
$env = static fn (string $k, string $default = ''): string => ($v = getenv($k)) === false || $v === '' ? $default : $v;
$id = static fn (string $name): array => ['library_id' => $name, 'marker' => "/data/markers/$name", 'local' => true];

// Each folder in /libraries is an additional library.
$libraries = ['Music' => ['path' => '/music'] + $id('Music')];
foreach (glob('/libraries/*', GLOB_ONLYDIR) ?: [] as $dir) {
    $name = basename($dir);
    if (preg_match('/^[A-Za-z0-9][A-Za-z0-9 _-]*$/D', $name) && $name !== 'Music') {
        $libraries[$name] = ['path' => $dir, 'kind' => 'extra'] + $id($name);
    }
}

$config = [
    'db' => [
        'dsn'  => 'mysql:host=' . $env('LAF_DB_HOST', 'db') . ';port=3306;dbname=' . $env('LAF_DB_NAME', 'laf') . ';charset=utf8mb4',
        'user' => $env('LAF_DB_USER', 'laf'),
        'pass' => $env('LAF_DB_PASSWORD'),
    ],
    'music_folders' => $libraries,
    'var_dir' => '/data/var',
    'secret_key_file' => '/data/secret.key',
    'ffmpeg' => '/usr/bin/ffmpeg',
    'base_url' => rtrim($env('LAF_URL', 'http://localhost:8080'), '/'),
    'accel' => ['media_prefix' => '/_media/', 'covers_prefix' => '/_covers/'],
    'hsts' => 'max-age=31536000',
    'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', $env('LAF_TRUSTED_PROXIES'))))),
    'timezone' => $env('LAF_TIMEZONE', 'UTC'),
];
return is_file('/data/config.php') ? array_replace($config, require '/data/config.php') : $config;
