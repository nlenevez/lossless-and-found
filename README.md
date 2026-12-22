# ![Lossless and Found](docs/wiki/images/logo.svg)

A music server you run yourself. It plays the music files you already own in a web browser, in
[Subsonic](https://www.subsonic.org/) apps, and on Sonos S1 speakers.

![Home: album covers, with the player along the bottom](docs/wiki/images/home.png)

**Your folders are the library.** You browse Artist/Album just as they are on disk, whatever the tags
say. Lossless and Found only reads your music: it never changes, moves or deletes a file.

## Why it exists

I used Subsonic for years, but it has been abandoned. I tried its forks too, but many of those have since
been abandoned as well. I also wanted to move away from Java, to something simpler and easier to secure. So I
built Lossless and Found, with just the parts I use.

It works with the phone and computer apps made for Subsonic: point them at your server and log in with an app
password. It isn't a copy of Subsonic, though. Playlists can be brought across, but accounts, stars and play
history start fresh, and there are no podcasts, internet radio or video.

## What it does

- **Web player:** gapless playback, a queue that is still there when you come back, loop a section
  (A to B), and slower or faster playback at the same pitch.
- **Plays almost anything:** FLAC, MP3, AAC, Ogg, Opus, WAV, AIFF, WMA, APE, Musepack, WavPack, DSD
  and DTS. What your browser or app can't play is converted on the way.
- **Subsonic apps** for phones and computers, each with its own password that you can revoke.
- **Sonos S1:** browse and search from the Sonos app.
- **For a household:** separate accounts, private and shared playlists, stars, statistics, and
  permission per person for downloads, share links and extra libraries.
- **Share links** to an album, folder or playlist, with an end date if you want one.
- **Library health:** finds missing covers and tags, unreadable files and odd names.
- **Four looks,** each in light and dark:

| Classic | Marigold |
|---|---|
| ![Classic](docs/wiki/images/look-classic.png) | ![Marigold](docs/wiki/images/look-marigold.png) |
| **Shelf** | **Sleeve** |
| ![Shelf](docs/wiki/images/look-shelf.png) | ![Sleeve](docs/wiki/images/look-sleeve.png) |

## Safe to put on the internet

- Two-factor login with recovery codes. Admins must use it.
- Lockout after repeated wrong passwords, and limits on how much one person can fetch.
- An audit page showing logins, account changes and problems.
- A missing or empty disk never empties your library: the scan stops and tells you.
- No tracking and no calls home, and it never sends email.

Found a security problem? See [SECURITY.md](SECURITY.md).

## Install

**With Docker:**

```sh
mkdir lossless-and-found && cd lossless-and-found
curl -fLO https://raw.githubusercontent.com/nlenevez/lossless-and-found/main/compose.yaml
curl -fL -o .env https://raw.githubusercontent.com/nlenevez/lossless-and-found/main/.env.example
nano .env                 # your music folder and a database password
docker compose up -d --wait
docker compose exec app php bin/setup-code.php
```

The last command prints a link to the setup page, where you make your account. More in [Docker](../../wiki/Docker).

**Without Docker,** on Linux or FreeBSD: PHP 8.2 to 8.6, MySQL 8.4 (not MariaDB), nginx and ffmpeg.
Follow [Installing](../../wiki/Installing); it takes about half an hour.

The wiki also covers [configuration](../../wiki/Configuration), [libraries](../../wiki/Music-libraries)
and [updating](../../wiki/Backups-and-upgrades).

## Good to know first

- The main library expects folders like `Artist/Album (Year) [FLAC]/01 - Artist - Title.flac`. Others
  play fine, but Library health will list the names it doesn't like.
- Music in any other arrangement can be added as an extra library, indexed by tags. Extra libraries are
  in the web player only, not in Subsonic apps or on Sonos.
- Newer Sonos speakers that need the S2 app are untested.

## Development

With Docker installed:

```sh
sh dev/setup.sh       # test music, database and accounts, on http://127.0.0.1:18080
sh dev/test-php.sh    # the checks, on every supported PHP version
```

Plain PHP and JavaScript, with no framework and no build step. Every change gets a new version: see
[CHANGELOG.md](CHANGELOG.md).

## How it was made

Lossless and Found was written with [Claude Code](https://claude.com/claude-code), Anthropic's AI coding tool: I
decided what to build and tried it out, and Claude wrote the code, the tests and the documentation. The
security reviews were done with Claude too, so there has been no independent one. If you find a problem, see
[SECURITY.md](SECURITY.md).

## Licence

Apache 2.0: see [LICENSE](LICENSE) and [NOTICE](NOTICE).

Lossless and Found stands on other open source projects, among them getID3, Signalsmith Stretch, FFmpeg, PHP, MySQL,
nginx and ImageMagick. [CREDITS.md](CREDITS.md) lists them all, with their authors and licences. Anything new
that Lossless and Found includes or depends on goes in there too.

Lossless and Found is not connected with Subsonic or Sonos.
