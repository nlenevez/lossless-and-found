<?php
// Copy to config/config.php and edit. Make it readable by the web server's user only, and never
// commit it or secret.key.
//
// Limits, time zone, look, session length and more are in the browser: Settings > Server. They can be
// set here too, and then the browser can't change them. The wiki page Configuration lists them all.
return [
    'db' => [
        'dsn'  => 'mysql:host=127.0.0.1;port=3306;dbname=laf;charset=utf8mb4',
        'user' => 'laf',
        'pass' => 'REPLACE_ME',
    ],

    // The folders on this server that hold music: path => how to tell it is there. Admins add
    // libraries inside them in Settings > Libraries. Each needs a /_files/ line in nginx.conf and a
    // place in PHP's open_basedir. After a change here, run: php bin/migrate.php
    //
    // Lossless and Found never writes to these folders, so mount them read-only if you can. Each
    // needs one small file that proves it is really there, so that a missing disk is never taken for
    // an empty library:
    //   echo my-music > /srv/music/.laf-library
    // 'library_id' must be the same text. Scans stop if the file is missing or different.
    //
    //   'local'   => true    the music is on the server's own disk, not a mount or a second disk.
    //                        Without it the scan takes it for a mount that is missing.
    //   'marker'  => '...'   the path of that file, when it isn't directly inside the folder.
    //   'library' => '...'   make the whole folder a library with this name, the first time only.
    'media_roots' => [
        '/srv/music' => ['library_id' => 'my-music', 'local' => true, 'library' => 'Music'],
    ],

    // Where Lossless and Found keeps covers and its scan lock. Writable, and never inside a library.
    'var_dir' => __DIR__ . '/../var',

    // Encrypts app passwords and two-factor secrets. Back it up: they can't be read without it.
    // Create it with: php bin/keygen.php > config/secret.key && chmod 0400 config/secret.key
    'secret_key_file' => __DIR__ . '/secret.key',

    'ffmpeg' => '/usr/bin/ffmpeg',   // FreeBSD: /usr/local/bin/ffmpeg

    // The address people use. https here turns on secure cookies and HSTS.
    'base_url' => 'https://music.example.com',

    // Internal nginx locations. They must match nginx.conf.
    'accel' => [
        'files_prefix'  => '/_files/',   // + <full path of the song>
        'covers_prefix' => '/_covers/',  // + <sha1>/<size>.jpg
    ],

    // HTTPS only (HSTS), for this host. To cover its subdomains as well, and only if every one of
    // them has HTTPS: 'max-age=31536000; includeSubDomains'. '' turns it off.
    'hsts' => 'max-age=31536000',

    // Behind a reverse proxy (nginx, Caddy, Traefik, most Docker setups)? List its address or
    // range here, e.g. ['127.0.0.1', '172.18.0.0/16']. Without it every visitor has the proxy's
    // address, and one person's wrong passwords lock everyone out. List only your own proxies:
    // whoever is listed can claim any address. The proxy must send X-Forwarded-For.
    'trusted_proxies' => [],
];
