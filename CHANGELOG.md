# Changelog

Every change gets a new version: the number in `VERSION`, an entry here and a git tag (`v0.9.0`).

- **0.9.1:** a fix or small change. **0.10.0:** something new. **1.0.0:** the first public release;
  after it, the first number goes up when an update needs you to do something by hand.
- Database changes are files named after the release they ship in, such as
  `migrations/0.9.1_add_mood.sql`. `php bin/migrate.php` applies the ones a database doesn't have.
  Never edit one that has been released.
- `sh dev/check-version.sh` (part of `dev/test-php.sh`) fails if something changed without a new
  version.

## 0.14.0 (2026-12-22)

- A ready-made Docker image, for amd64 and 64-bit ARM: `ghcr.io/nlenevez/lossless-and-found`. It is built again
  every week for security updates. You can still build it yourself.
- The image is less than half the size. It uses Alpine Linux's own PHP, and FFmpeg and ImageMagick with only the parts
  needed here, so FFmpeg is now under the LGPL and there are no video encoders.
- The licence texts of everything in the published image are in it, and its complete source is published next to it.
- `LAF_TIMEZONE` now also sets when the weekly full scan runs in Docker. It ran in UTC.
- Tests, and the OpenSSF Scorecard, run on GitHub.
- **Docker, when updating from an older version:** run `git pull`, then `docker compose pull` and `docker compose up -d`.
  Leave out `--build`, unless you add the line for building it yourself to `.env`: see Docker in the wiki.

## 0.13.1 (2026-12-22)

Fixes from a review of everything since 0.10.0:

- Changing a library's folders could make later scans fail, or leave some folders with a wrong address.
  Addresses are now worked out afresh each time, and a library can't be changed while a scan is running.
- Renaming, moving or adding a folder failed with an error page when names or addresses clashed.
- With only one library, the Users page had no Save button to give someone access.
- Hiding a library could lose who had access to it, and its network path, if either page was then saved.
- When one of the `media_roots` is inside another, a library uses the marker file of the inner one.
- Two folders of a library that overlap, or a link to a folder already in use, are refused.
- A scan asked for while another is running now follows it, instead of waiting for the hourly one.
- While the first scan runs, only admins see how many songs it has found.
- Since 0.12.0, a `config.php` without `collection_folders` means Compilations and Soundtracks, not none.
  For none, add `'collection_folders' => []` or clear the list in Settings > Server.

## 0.13.0 (2026-12-22)

- **Settings > Libraries,** for admins: add, rename, move, hide and show libraries in the browser. A
  library can have several folders. Changes need a fresh two-factor code and are on the audit page.
- A folder is checked before it is saved: it must be there, hold music, and not overlap another library.
- Renaming or hiding a library keeps its playlists, stars, play counts and web addresses.
- `config.php` now has `media_roots`, the folders that hold music, with one `/_files/` line each in
  `nginx.conf`. Libraries listed in `music_folders` keep working as before, but can't be changed in the
  browser. Music libraries in the wiki shows how to switch.
- An artist folder called Setup, Sonos or Sidebar no longer clashes with a page of that name.

## 0.12.0 (2026-12-22)

- **Settings > Server,** for admins: change limits, time zone, how long people stay logged in, the look
  for new people, the Sonos format, folders with many artists, network paths and when a scan stops.
  Changes need a fresh two-factor code and are on the audit page.
- **Scan now,** and a check of the music folders, ffmpeg, storage and address, are on the same page.
- A value in `config.php` still wins, and shows on the page as set in the config file. To change it in
  the browser, take its line out of `config.php`.
- After changing the folders with many artists in the browser, the next scan sorts those albums again
  by itself.
- Without `default_look`, the look is now Shelf, as in the example config. It was Classic.

## 0.11.0 (2026-12-22)

- **Setup page:** a new server now opens on a page that checks the music folders, ffmpeg, cover art,
  storage and address, then makes your admin account. It needs a code that only someone with access
  to the server can read: `php bin/setup-code.php`, or the container's log.
- The home page shows how far the first scan has got.
- If you use our example `nginx.conf`, add `setup` to the list of login addresses in yours to limit
  guesses there too. Servers that already have an account don't need it.

## 0.10.0 (2026-12-22)

- **TrackStack is now called Lossless and Found**, L&F for short. A music company already uses the
  old name. Older entries below keep it.
- New logo: an umbrella with a music note for a handle.
- **Docker:** `docker compose up -d --build` runs it with its database. See Docker in the wiki.
- In the code, the PHP namespace is now `Laf`, and the `TRACKSTACK_CONFIG` environment variable is
  `LAF_CONFIG`.
- A library's marker file is now `.laf-library`. If yours is still `.trackstack-library`, rename it,
  or give its path as `marker` in `config.php`.
- Logins, app passwords, Sonos sign-ins, share links, databases and server addresses keep working.

## 0.9.3 (2026-12-22)

- Comments and example configs no longer mention documents that only existed on our own server. Nothing
  works differently.

## 0.9.2 (2026-12-22)

- The star in the player bar works, and matches the stars beside the songs.
- **Play all** and **Shuffle** work on artist pages and other folders of albums (up to 1,000 songs).
- Pressing play just after the page opens no longer leaves the player stuck at 0:00. Skipping a song while
  it loads no longer makes FLAC files start more slowly afterwards.
- Stats lists each top artist once.
- Lost cover art comes back at the next scan, so it doesn't need backing up.
- An expired or wrong share link says so.
- Confirming it's you brings you back to the page that asked.
- Smaller things: clearer missing tags in Library health, and no "Selected songs" menu on phones, where songs
  can't be ticked.
- CREDITS.md: every open source project TrackStack includes or relies on, with its authors and licence.

## 0.9.1 (2026-12-22)

- A README for new users, SECURITY.md, and `dev/setup.sh`: a working development copy in one step.
- The Composer package is called `trackstack/trackstack`.

## 0.9.0 (2026-12-22)

- First numbered version. The database's earlier update steps are merged into one schema.
- Settings > Audit for admins, and a notice on Home when scanning has a problem.
- An alert when a scan crashes, not only when a library is missing.
- The example config suits any install, and the time zone defaults to UTC.

## Before 0.9.0

TrackStack had no version numbers until 0.9.0. The versions below were worked out afterwards from the
commit history, so they show what was made and in which order, but there are no tags or downloads for them.
Security problems found along the way are listed too. The dates are right: most of the first version was
written in two days.

## 0.8.0 (2026-12-22)

Getting ready to be open source.

- Four looks to choose from: Classic, Marigold, Shelf and Sleeve, each light and dark. In Sleeve, the side
  menu can be pinned open.
- Works on PHP 8.2 to 8.6, and is licensed under Apache 2.0.
- Two-factor setup shows a QR code, in the browser and in the terminal, and gives you recovery codes.
- Music can be on the server's own disk, not only on a network share.
- `trusted_proxies`, for servers behind a reverse proxy. Without it, one visitor's failed logins could lock
  everyone out.
- TrackStack no longer sends email. Alerts go to the audit log and the system log.
- Security:
  - 50 failed logins from anywhere now lock an account, except where its owner is already signed in.
  - Playlists, the queue, plays and stars only accept songs from libraries you can use.
  - Library health's suggested commands are safe to paste when a file name contains curly quotes, and its
    CSV can't run formulas in a spreadsheet.
  - FFmpeg only opens self-contained audio files.
  - Sonos requests with a document type definition are refused.
  - getID3 1.9.29, which fixes running out of memory on a crafted ASF or FLV file.
- Fixed: a new admin couldn't log in to set up two-factor.
- Fixed: a song sometimes failed when two started at the same moment.
- Fixed: a change between light and dark showed only after the next one.

## 0.7.0 (2026-12-15)

- Sonos S1 speakers: browse, search and play from the Sonos app. Formats the speakers can't play are
  converted.
- Security: web server logs no longer contain the app passwords that Subsonic apps send in addresses. Logs
  are kept for 14 days.
- Fixed: installing on an empty database failed.

## 0.6.1 (2026-11-08)

- Library health's CSV suggests a PowerShell command for problems with a simple fix.
- Fixed: gaps between FLAC songs on iPhones. Safari says it can decode FLAC that way, then fails, so the
  player now switches to another decoder.
- Fixed: browsers could mix old and new parts of the player after an update.
- Problems in the player are recorded, so they can be looked into.

## 0.6.0 (2026-11-04)

- Loop part of a song between two points, **A** and **B**.
- Playback speed from 0.5× to 1.5× with the pitch kept, using Signalsmith Stretch.
- Settings open inside the player, so music keeps playing. So does switching library.
- Folders in additional libraries can be sorted by file name, title or artist, and search finds file names.
- DTS files, played in stereo.
- Larger, more modern type, and a tooltip on every icon button.
- A scan no longer stops because many songs are missing: they are marked missing and come back if the files
  do. It still refuses a library that isn't mounted.
- Fixed: a folder of thousands of songs froze the browser.
- Fixed: a new version of the player didn't reach browsers that had the old one.
- Fixed: one unreadable file could stop a scan.
- Fixed: the menu button on the iPhone home screen app was under the status bar.
- Fixed: the time, volume and queue could be cut off at the bottom of the window.

## 0.5.0 (2026-11-02)

- Additional libraries, browsed by tags or by folder, with access given to each user. Songs without tags get
  their artist and title from the file name.
- Share links: anyone with the link can listen, until it expires or you revoke it.
- A light theme, and a layout for phones.
- A panel showing who is listening to what.
- Downloads for offline listening in Subsonic apps, allowed per user.
- Changing your own password, temporary passwords, and a Users page for admins.
- A tool to import playlists from Subsonic.
- Security, from the first review:
  - The daily streaming limit could be avoided by asking for a converted copy first.
  - Confirming it's you had no limit on wrong tries.
  - Moving to a new authenticator turned two-factor off until the new one was confirmed.
  - Now playing in Subsonic apps ignored the setting that hides what you play.
  - Playing too many songs in an hour is refused and raises an alert.
- Fixed: the playing song jumped back when you opened another page.
- Fixed: tags in some older text encodings stopped a scan.
- Fixed: the player was hidden behind Safari's toolbar on iPhones.

## 0.4.0 (2026-11-02)

- The web player: home, index, artist and album pages, search, stars, playlists, a queue that is still there
  when you come back, keyboard shortcuts and personal settings. Music keeps playing as you browse.
- Statistics: plays over time, and top artists, albums and songs.
- Faster search that also finds short words, such as "U2".
- Random songs come up in about a hundredth of a second instead of a third, on a library of 38,000 songs.
- "Recently added" goes by the date of the files, not the first scan.

## 0.3.0 (2026-11-02)

- The gapless playback engine: albums that run together play without a break, in the browser.
- The Subsonic API, version 1.16.1, so existing apps can connect. Formats that they can't play are converted.
- Library health, for admins: tags that don't match file names, odd names, missing covers, leftover artwork
  and empty folders.
- Vinyl rips are ordered by side and track.

## 0.2.0 (2026-11-02)

- Accounts, with two-factor login required for admins.
- Browsers stay signed in for 90 days, and can be signed out from a list.
- A separate app password for each Subsonic app, so your own password is never used in one.
- Accounts lock after repeated failed logins, and every login is recorded.

## 0.1.0 (2026-11-02)

- The start: a replacement for Subsonic 6.1 that browses by folder.
- A scanner that reads tags and covers, and never changes your music. If a library isn't mounted it leaves
  everything as it was, instead of emptying the database.
- Scans pick up where they left off if interrupted.
- Renaming a folder keeps its stars, playlists and play history.
- Addresses you can read, such as `/artist/album`.
