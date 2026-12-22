# Configuration

All server settings are in one file, `config/config.php`. There is no settings page for them in the browser. Start from `config/config.example.php`, which holds the same settings with short notes.

The file is PHP: keep the quotes and the comma at the end of each line. This checks it for typing mistakes:

```sh
sudo php -l /var/www/laf/config/config.php
```

## After a change

| You changed | Do this |
|---|---|
| Anything | `sudo systemctl reload php8.5-fpm` |
| `music_folders` | Also run `sudo -u www-data php bin/migrate.php`, then scan. Until you do, Lossless and Found keeps using the old libraries |
| `collection_folders` | Also run `sudo -u www-data php bin/scan.php --rederive` |

Run the `php bin/…` commands from `/var/www/laf`.

## The settings you need

| Setting | What it is |
|---|---|
| `db` | How to reach MySQL: `dsn` (server, port and database name), `user` and `pass` |
| `music_folders` | Your libraries. See [below](#libraries) |
| `base_url` | The address people use, such as `https://music.example.com`. Starting with `https` also makes the login cookie HTTPS-only and turns on HSTS, which tells browsers never to use plain `http` for this address |
| `timezone` | For the Audit page and for what counts as "today" in statistics. [A name from this list](https://www.php.net/manual/en/timezones.php), such as `Europe/London`. Default `UTC` |
| `secret_key_file` | The key that protects app passwords and two-factor secrets. Default `config/secret.key`. [Back it up](Backups-and-upgrades) |
| `var_dir` | Where Lossless and Found keeps covers and its scan lock. PHP must be able to write here. Never put it inside a library |

## Libraries

`music_folders` is a list of names, each with where the music is. [Music libraries](Music-libraries) shows how to add one.

| Inside a library | What it is |
|---|---|
| `path` | The folder |
| `paths` | Several folders that make up one library, instead of `path`: `['/srv/mp3', '/srv/more-mp3']` |
| `library_id` | The text inside the [marker file](Music-libraries#the-marker-file) |
| `local` | `true` if the music is on the same disk as the server's system. Leave it out for a mounted disk or share |
| `marker` | The full path of the marker file, if it isn't directly inside `path` |
| `kind` | `'extra'` for an [additional library](Music-libraries#main-and-additional-libraries). Leave it out for a main one |

## Optional settings

| Setting | Default | What it does |
|---|---|---|
| `default_look` | `classic` (the example file says `shelf`) | The [look](Looks-and-settings) for people who haven't chosen one, and for the login and share pages: `classic`, `marigold`, `shelf` or `sleeve` |
| `trusted_proxies` | None | The addresses of your [reverse proxy](Reverse-proxies). Without it, everyone behind the proxy looks like one visitor |
| `collection_folders` | `Compilations`, `Soundtracks` | Top-level folders that hold albums by many artists. Albums in them are by "Various Artists" unless their tags say otherwise |
| `library_share_paths` | None | Where you find each library from your own computer, shown on [Library health](Library-health#show-the-path-from-your-own-computer) |
| `limits` | 300 and 1500 | Songs one person can fetch in an hour: `tracks_per_hour` for listening, `downloads_per_hour` for downloads. `0` means no limit. [More about limits](Users-and-permissions#limits) |
| `scan.min_top_level_ratio` | `0.90` | A scan stops if fewer than this share of the last scan's top-level folders are there |
| `scan.preflight_timeout_s` | `60` | How many seconds to wait for a library that doesn't answer |
| `ffmpeg` | `/usr/bin/ffmpeg` | Where ffmpeg is. On FreeBSD, `/usr/local/bin/ffmpeg` |
| `sonos.transcode` | `flac` | What to convert songs to when a [Sonos S1](Sonos-S1) speaker can't play them: `flac` or `mp3` |
| `sessions.lifetime_days` | `90` | How long people stay logged in, counted from their last visit |
| `sessions.sensitive_recheck_minutes` | `15` | How long after you confirm it's you before security changes ask again |
| `hsts` | `max-age=31536000` | The HSTS header sent when `base_url` is `https`. Use `'max-age=31536000; includeSubDomains'` only if every subdomain has HTTPS. `''` turns it off |
| `accel` | `/_media/` and `/_covers/` | Internal nginx locations. Only change them if you change `nginx.conf` to match |

A name with a dot is a setting inside a group: `scan.min_top_level_ratio` is `min_top_level_ratio` inside `'scan' => [ … ]`.

## Keeping the file somewhere else

Set the environment variable `LAF_CONFIG` to the file's full path. Both PHP-FPM and your scheduled commands need it.
