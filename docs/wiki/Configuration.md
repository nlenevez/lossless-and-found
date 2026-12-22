# Configuration

Most settings are in the browser, in [**Settings > Server**](#in-the-browser) and [**Settings > Libraries**](Music-libraries). The ones that say where things are on the server stay in a file, [`config/config.php`](#in-configphp).

## In the browser

![Settings, Server: scanning, a check of the server, and the settings](images/server.png)

**Settings > Server** is for admins. To change something, first confirm it's you on the **Devices** page. Changes work straight away and are listed in **Settings > Audit**.

| Setting | At first | What it does |
|---|---|---|
| Look | Shelf | The [look](Looks-and-settings) for people who haven't chosen one, and for the login and share pages |
| Time zone | `UTC` | For the Audit page and for what counts as "today" in statistics |
| Sonos conversion | FLAC | What to convert songs to when a [Sonos S1](Sonos-S1) speaker can't play them |
| Songs one person can play, or download, an hour | 300 and 1500 | [More about limits](Users-and-permissions#limits) |
| Stay logged in for | 90 days | Counted from each person's last visit |
| Ask again to confirm it's you after | 15 minutes | For changes to security, users and these settings |
| Stop a scan if more than this much of a library is gone | 10% | [Protects your library](Scanning) when a disk is missing |
| Folders that hold albums by many artists | `Compilations`, `Soundtracks` | Albums in these top-level folders are by "Various Artists" unless their tags say otherwise. The next scan sorts them again |
| Where you find a library on your own network | None | Shown on [Library health](Library-health#show-the-path-from-your-own-computer) |

**Scan now** and a check of the music folders, ffmpeg, storage and address are on the same page.

If a setting says "Set in the config file", its value comes from `config.php`, which always wins. Take the line out of the file to change it in the browser.

## In config.php

Start from `config/config.example.php`, which has short notes. With Docker, most of this comes from [`.env`](Docker) instead.

The file is PHP: keep the quotes and the comma at the end of each line. This checks it for typing mistakes:

```sh
sudo php -l /var/www/laf/config/config.php
```

## After a change

| You changed | Do this |
|---|---|
| Anything | `sudo systemctl reload php8.5-fpm` |
| `media_roots` or `music_folders` | Also run `sudo -u www-data php bin/migrate.php` |
| `collection_folders`, if you set it here | Also run `sudo -u www-data php bin/scan.php --rederive` |

Run the `php bin/…` commands from `/var/www/laf`.

## The settings you need

| Setting | What it is |
|---|---|
| `db` | How to reach MySQL: `dsn` (server, port and database name), `user` and `pass` |
| `media_roots` | The folders on the server that hold music. See [below](#music-folders) |
| `base_url` | The address people use, such as `https://music.example.com`. Starting with `https` also makes the login cookie HTTPS-only and turns on HSTS, which tells browsers never to use plain `http` for this address |
| `secret_key_file` | The key that protects app passwords and two-factor secrets. Default `config/secret.key`. [Back it up](Backups-and-upgrades) |
| `var_dir` | Where Lossless and Found keeps covers and its scan lock. PHP must be able to write here. Never put it inside a library |

## Music folders

`media_roots` lists folders, each with how to tell that it is really there. Admins then make [libraries](Music-libraries) inside them in the browser. [Music libraries](Music-libraries#music-folders) shows how to add one.

| For each folder | What it is |
|---|---|
| `library_id` | The text inside the [marker file](Music-libraries#the-marker-file) |
| `local` | `true` if the music is on the same disk as the server's system. Leave it out for a mounted disk or share |
| `marker` | The full path of the marker file, if it isn't directly inside the folder |
| `library` | Makes the whole folder a library with this name, the first time only. Add `'kind' => 'extra'` for an [additional](Music-libraries#main-and-additional-libraries) one |

Older setups may have `music_folders` instead, which lists the libraries themselves. It still works, and [can be switched](Music-libraries#if-your-libraries-are-in-configphp).

## Optional settings

| Setting | Default | What it does |
|---|---|---|
| `trusted_proxies` | None | The addresses of your [reverse proxy](Reverse-proxies). Without it, everyone behind the proxy looks like one visitor |
| `ffmpeg` | `/usr/bin/ffmpeg` | Where ffmpeg is. On FreeBSD, `/usr/local/bin/ffmpeg` |
| `scan.preflight_timeout_s` | `60` | How many seconds to wait for a library that doesn't answer |
| `hsts` | `max-age=31536000` | The HSTS header sent when `base_url` is `https`. Use `'max-age=31536000; includeSubDomains'` only if every subdomain has HTTPS. `''` turns it off |
| `accel` | `/_files/` and `/_covers/` | Internal nginx locations. Only change them if you change `nginx.conf` to match |

The settings in the browser can be set here too, which stops them being changed there: `default_look`, `timezone`, `sonos.transcode`, `limits.tracks_per_hour`, `limits.downloads_per_hour`, `sessions.lifetime_days`, `sessions.sensitive_recheck_minutes`, `scan.min_top_level_ratio` (such as `0.90`: the share of folders that must still be there), `collection_folders` and `library_share_paths`.

A name with a dot is a setting inside a group: `scan.min_top_level_ratio` is `min_top_level_ratio` inside `'scan' => [ … ]`.

## Keeping the file somewhere else

Set the environment variable `LAF_CONFIG` to the file's full path. Both PHP-FPM and your scheduled commands need it.
