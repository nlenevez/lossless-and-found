# Troubleshooting

## Where to look first

| Where | What it tells you |
|---|---|
| **Settings > Audit > Problems** | Failed scans, lockouts and songs that wouldn't play |
| `curl http://localhost/healthz` on the server | `{"ok":true}` means nginx, PHP and Lossless and Found are running |
| `/var/log/nginx/error.log` | Problems in nginx, and errors from PHP |
| `/var/log/php8.5-fpm.log` | PHP-FPM not starting, or errors in Lossless and Found |
| `sudo journalctl -t laf` | Lossless and Found's [alerts](Security-and-audit#alerts) |

## Logging in

### The login page comes back without an error

`base_url` starts with `https`, but you opened Lossless and Found over plain `http`. The login cookie is then HTTPS-only, and your browser won't keep it.

Use the `https` address. If you haven't set up HTTPS yet, change `base_url` to `http://…` and run `sudo systemctl reload php8.5-fpm`.

### Too many wrong passwords

Wait 15 minutes. If it happens to several people at once, Lossless and Found is probably behind a [reverse proxy](Reverse-proxies) it doesn't know about. If it keeps happening to one person, look for an app that is still using an old password.

### I forgot my password, or lost my phone

Ask an admin for a **Temporary password**, or use a [recovery code](Two-factor-login). If you are the only admin, [reset it on the server](Command-line-tools#reset-a-password-or-two-factor).

### The two-factor code is always wrong

The codes depend on the time. Check that the clock is right on both your phone and the server (`timedatectl` shows the server's).

## Music

### New music doesn't show up

See [Music that doesn't appear](Scanning#music-that-doesnt-appear).

### Songs are listed but won't play

- **None of them play.** The `/_files/…/` line in `nginx.conf` for your music folder is missing or wrong. The path must match `media_roots` in `config.php` exactly, capitals included, and `alias` must end with a slash. `/var/log/nginx/error.log` shows the file nginx looked for.
- **None in one library play.** Its folder may be missing from `open_basedir`. See [Music folders](Music-libraries#music-folders).
- **Songs in one format don't play.** Formats such as Apple Lossless and WMA are converted by ffmpeg while you listen. Check that `ffmpeg` in `config.php` points to it: `which ffmpeg` shows where it is.
- **One song doesn't play.** Look for it under "Unreadable files" in [Library health](Library-health).

### Everything stops after a lot of songs

You may have reached a [limit](Users-and-permissions#limits). **Settings > Audit** shows it.

### Covers are missing

- Is there a `cover.jpg` in the album folder, or a picture in the songs? "No cover art" in [Library health](Library-health) lists albums with neither.
- Can PHP write to `/var/www/laf/var`? It should belong to `www-data`.
- After adding a cover, wait for the next scan or [run one](Scanning#when-scans-run).
- Did you move Lossless and Found to a new server? The next scan makes the covers again. With a lot of music it can take a while.

### Search doesn't find short words

The two MySQL settings in [step 3 of Installing](Installing#3-set-up-mysql) were missing when the database was made. Add them and restart MySQL, then rebuild the search indexes:

```sh
sudo mysql laf <<'EOF'
ALTER TABLE track DROP INDEX ft_track;
ALTER TABLE track ADD FULLTEXT KEY ft_track (title, artist, album_artist, album, composer, genre, label);
ALTER TABLE album DROP INDEX ft_album;
ALTER TABLE album ADD FULLTEXT KEY ft_album (name, artist);
ALTER TABLE artist DROP INDEX ft_artist;
ALTER TABLE artist ADD FULLTEXT KEY ft_artist (name);
ALTER TABLE lib_artist DROP INDEX ft_lib_artist;
ALTER TABLE lib_artist ADD FULLTEXT KEY ft_lib_artist (name);
ALTER TABLE lib_album DROP INDEX ft_lib_album;
ALTER TABLE lib_album ADD FULLTEXT KEY ft_lib_album (name);
EOF
```

## The server

### A setting in Settings > Server can't be changed

Either you haven't confirmed it's you yet, or the value is in `config.php`, which wins. Take the line out of the file and reload PHP.

### A change to config.php does nothing

Reload PHP: `sudo systemctl reload php8.5-fpm`. Changes to `media_roots` also need `migrate.php`. See [After a change](Configuration#after-a-change).

### 502 Bad Gateway

nginx can't reach PHP. Check that it is running with `sudo systemctl status php8.5-fpm`, and check its files with `sudo php-fpm8.5 -t`. If it won't start, a typing mistake in `/etc/php/8.5/fpm/pool.d/laf.conf` is the usual reason.

### 500, or an error page

Check `config.php` for typing mistakes with `sudo php -l config/config.php`. Then look in the logs above. After an update, make sure you ran [every command](Backups-and-upgrades#update-lossless-and-found).

### nginx says "too many requests" (429)

`nginx.conf` limits how fast one address can log in and use the API. Wait a moment. If it affects everyone, nginx also needs to know about your [reverse proxy](Reverse-proxies#2-tell-lossless-and-found-about-it).

## Apps and speakers

- Subsonic apps: [Subsonic apps](Subsonic-apps)
- Speakers: [Sonos S1](Sonos-S1)

## Still stuck?

Open an issue on the project's GitHub page. Say which version you have (at the bottom of **Settings > Personal**), what you did, what you saw, and any error from the logs. Take out passwords, addresses and names first. If it is a security problem, don't open an issue: follow `SECURITY.md` instead.
