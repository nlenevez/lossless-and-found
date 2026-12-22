# Requirements

Lossless and Found runs on one Linux or FreeBSD server. The [installation steps](Installing) are written for and tested on Ubuntu 26.04, whose own packages cover everything below.

| You need | Version | What for |
|---|---|---|
| PHP, with php-fpm | 8.2 to 8.6 | Lossless and Found itself |
| MySQL | 8.4 | The index, users, playlists and history |
| nginx | Any current version | Serving the pages and the music |
| ffmpeg | Any current version | Converting songs a browser, app or speaker can't play, and lowering the quality when an app asks |
| ImageMagick, through PHP's Imagick | 6 or 7 | Cover art |
| Composer | 2 | Installing and updating |

**nginx is required.** It sends the music files itself once Lossless and Found has checked that you may hear them, so Apache or Caddy can't take its place. They can sit [in front of it](Reverse-proxies).

**MariaDB** isn't supported. Use MySQL.

**PHP extensions:** pdo_mysql, mbstring, intl, dom, imagick, sodium, pcntl and posix. APCu is optional and makes some pages quicker. The packages listed in [Installing](Installing#1-install-the-packages) include them all.

## Your music

- The server must be able to read the music as ordinary files: on its own disk, a second disk or a network share. It never writes to it, so a read-only mount is a good idea.
- The main library should be arranged as [Artist/Album/tracks](Music-libraries#how-to-arrange-the-main-library). Other libraries can be in any order.

These formats are read: FLAC, MP3, M4A, AAC, OGG, OGA, Opus, WAV, AIFF, WMA, APE, MPC, WavPack, DSF, DFF and DTS.

## Your browser and address

Any up-to-date browser works. To use Lossless and Found away from home you need a name such as `music.example.com` that points to your server, and an HTTPS certificate. [Sonos S1 speakers](Sonos-S1#certificates-for-s1-speakers) are particular about the certificate.
