<?php
// Copy to config/config.php and edit. Make it readable by the web server's user only, and never
// commit it or secret.key.
return [
    'db' => [
        'dsn'  => 'mysql:host=127.0.0.1;port=3306;dbname=laf;charset=utf8mb4',
        'user' => 'laf',
        'pass' => 'REPLACE_ME',
    ],

    // Your music: name => where it is. After any change here, run: php bin/migrate.php
    //
    // Lossless and Found never writes to these folders, so mount them read-only if you can. Each library
    // needs one small file that proves it is really there, so that a missing disk is never taken
    // for an empty library:
    //   echo my-music > /srv/music/.laf-library
    // 'library_id' must be the same text. Scans stop if the file is missing or different.
    //
    //   'local'  => true    the music is on the server's own disk, not a mount or a second disk.
    //                       Without it the scan takes it for a mount that is missing.
    //   'marker' => '...'   the path of that file, when it isn't directly inside 'path'.
    'music_folders' => [
        // The first library is the main one: folders laid out as Artist/Album/tracks. It is what
        // Subsonic apps and Sonos see.
        'Music' => ['path' => '/srv/music', 'library_id' => 'my-music', 'local' => true],

        // More libraries, in any layout: 'kind' => 'extra' builds the index from tags instead of
        // folders. They appear in the web player only, for the people you allow in
        // Settings > Users. Each needs its own /_media/<name>/ block in nginx.conf.
        // 'Singles' => ['path' => '/srv/singles', 'library_id' => 'my-singles', 'local' => true, 'kind' => 'extra'],

        // One library over several folders: 'paths'. In nginx.conf they are /_media/Mixed/,
        // /_media/Mixed-2/ and so on.
        // 'Mixed' => ['paths' => ['/srv/mp3', '/srv/more-mp3'], 'library_id' => 'my-mixed', 'local' => true, 'kind' => 'extra'],
    ],

    // Top-level folders that hold albums by many artists rather than one artist. Albums in them
    // are by 'Various Artists' unless their tags say otherwise.
    'collection_folders' => ['Compilations', 'Soundtracks'],

    // Where you reach each library from your own computer, so that Library health can show the
    // folder to fix. Display only.
    'library_share_paths' => [
        // 'Music' => '\\\\nas\\music',
    ],

    // Songs one person can fetch per hour before being refused (0 = no limit). Normal listening
    // is about 15 an hour. Downloads are for apps that keep songs offline, so they come in bursts.
    'limits' => ['tracks_per_hour' => 300, 'downloads_per_hour' => 1500],

    'scan' => [
        'min_top_level_ratio' => 0.90,  // refuse a library with fewer top-level folders than this share of the last scan's
        'preflight_timeout_s' => 60,    // give up on a library that doesn't answer
    ],

    // Where Lossless and Found keeps covers and its scan lock. Writable, and never inside a library.
    'var_dir' => __DIR__ . '/../var',

    // Encrypts app passwords and two-factor secrets. Back it up: they can't be read without it.
    // Create it with: php bin/keygen.php > config/secret.key && chmod 0400 config/secret.key
    'secret_key_file' => __DIR__ . '/secret.key',

    'ffmpeg' => '/usr/bin/ffmpeg',   // FreeBSD: /usr/local/bin/ffmpeg

    // Sonos S1 speakers can't play every format (24-bit, over 48 kHz, DSD, DTS, Opus and others).
    // Those songs are converted to 'flac' (16-bit, 44.1 or 48 kHz, lossless) or 'mp3' (320k).
    'sonos' => ['transcode' => 'flac'],

    // The address people use. https here turns on secure cookies and HSTS.
    'base_url' => 'https://music.example.com',

    // Internal nginx locations. They must match nginx.conf.
    'accel' => [
        'media_prefix'  => '/_media/',   // + <library name>/<path>
        'covers_prefix' => '/_covers/',  // + <sha1>/<size>.jpg
    ],

    'sessions' => [
        'lifetime_days' => 90,               // since the last visit
        'sensitive_recheck_minutes' => 15,   // ask for the password again before security changes
    ],

    // HTTPS only (HSTS), for this host. To cover its subdomains as well, and only if every one of
    // them has HTTPS: 'max-age=31536000; includeSubDomains'. '' turns it off.
    'hsts' => 'max-age=31536000',

    // Behind a reverse proxy (nginx, Caddy, Traefik, most Docker setups)? List its address or
    // range here, e.g. ['127.0.0.1', '172.18.0.0/16']. Without it every visitor has the proxy's
    // address, and one person's wrong passwords lock everyone out. List only your own proxies:
    // whoever is listed can claim any address. The proxy must send X-Forwarded-For.
    'trusted_proxies' => [],

    // Look for people who haven't chosen one, and for the login and share pages:
    // classic, marigold, shelf or sleeve. Without this line it is classic.
    'default_look' => 'shelf',

    // https://www.php.net/manual/en/timezones.php
    'timezone' => 'UTC',
];
