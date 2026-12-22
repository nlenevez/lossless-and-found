# Scanning

A scan looks through your libraries and updates Lossless and Found's index. New music appears, changed tags are read again, and files that have gone stop being shown. A scan never changes your music.

## When scans run

If you followed [Installing](Installing#7-scan-and-add-yourself), they run by themselves:

- **Every hour**, looking for new and changed files.
- **Every Sunday morning**, checking every folder and file, to catch changes the hourly scan can't see.
- **Within a minute of being asked for.** Some Subsonic apps have a "scan" button. It works for admins only.

To scan now, press **Scan now** in [**Settings > Server**](Configuration#in-the-browser). Or, on the server:

```sh
cd /var/www/laf
sudo -u www-data php bin/scan.php
```

It says what it is doing and ends with a line like this:

```text
scan ok (incremental) in 1.9s: folders 61 seen / 2 changed, tracks +12 ~0 missing 0, covers 1, …
```

`+12` is new songs, `~0` changed songs, and `missing 0` songs that are no longer there. **Settings > Audit** shows when the last scan finished.

Other ways to scan are under [Command-line tools](Command-line-tools#scan).

## When files disappear

Songs that are gone from the disk are marked as missing and hidden, not deleted. If they come back, so do their stars, ratings, play counts and places in playlists.

To clear out songs that have been missing for more than 30 days, see [`purge.php`](Command-line-tools#clear-out-missing-songs).

## Safety checks

Before reading a library, a scan makes sure it is really there. If a check fails, it stops and changes nothing, so a missing disk can't empty your library.

![The notice on Home](images/home-notice.png)

Admins then see a notice on Home. It also appears when no scan has started for three days, which usually means the scheduled scans aren't running. The link opens **Settings > Audit**, which gives the reason:

| Reason | What to do |
|---|---|
| "… is missing or cannot be read" | Check that the disk or share is mounted, that `path` is right, that the folder is in `open_basedir`, and that `www-data` can read it |
| "on the system disk, so probably not mounted" | Mount the disk. If the music really is on the server's own disk, add `'local' => true` to the library and run `migrate.php` |
| "marker file missing" | Create the [marker file](Music-libraries#the-marker-file), if you are sure this is the right folder |
| "contents '…' do not match config" | The marker file and `library_id` must hold the same text |
| "found 12 top-level folders, last good scan had 40" | Part of the library is missing. See below if you removed the folders yourself |
| "preflight timed out" | The disk or share isn't answering |
| "No scan has run since …" | Check `/etc/cron.d/laf` and that cron is running |

The notice goes away after the next good scan.

### You removed a lot of music on purpose

A scan stops when more than a tenth of a library's top-level folders have gone. To let one through:

1. In **Settings > Server**, raise "Stop a scan if more than this much of a library is gone" to 90%.
2. Press **Scan now**, and wait for the scan to finish.
3. Put it back to 10%.

## Music that doesn't appear

- Has a scan finished since you added it? Check **Settings > Audit**.
- Is it in one of the [formats Lossless and Found reads](Requirements#your-music)?
- Can the web server read it? `sudo -u www-data ls "/srv/music/Artist/Album"` should list the files.
- In the main library, is it inside an artist and album folder? [Library health](Library-health) lists songs that aren't, under "Audio outside an album".
