# Credits

Lossless and Found is built on other people's open source work. Thank you to everyone who made it.

## Included in Lossless and Found

These files are in this repository, unchanged apart from file names, under their own licences.

| What | Made by | Used for | Licence |
|---|---|---|---|
| [Signalsmith Stretch](https://signalsmith-audio.co.uk/code/stretch/) 1.3.2 | Geraint Luff / Signalsmith Audio Ltd. | Keeps the pitch when you change the playback speed | [MIT](public/assets/js/vendor/signalsmith-stretch-LICENSE.txt) |
| [Emscripten](https://emscripten.org/) runtime | The Emscripten authors | Part of the Signalsmith Stretch file | [MIT or NCSA](public/assets/js/vendor/emscripten-LICENSE.txt) |
| [Instrument Sans](https://github.com/Instrument/instrument-sans) | The Instrument Sans Project Authors | Font | [SIL OFL 1.1](public/assets/fonts/instrument-sans-LICENSE.txt) |
| [Hanken Grotesk](https://github.com/marcologous/hanken-grotesk) | Alfredo Marco Pradil and the Hanken Grotesk Project Authors | Font | [SIL OFL 1.1](public/assets/fonts/hanken-grotesk-LICENSE.txt) |
| [Bricolage Grotesque](https://github.com/ateliertriay/bricolage) | Mathieu Triay and the Bricolage Grotesque Project Authors | Font | [SIL OFL 1.1](public/assets/fonts/bricolage-grotesque-LICENSE.txt) |
| [Bagel Fat One](https://github.com/JAMO-TYPEFACE/BagelFat) | The Bagel Fat Project Authors | The lettering in the README's logo, as shapes; the font itself isn't included | SIL OFL 1.1 |

## In the Docker image

The image is made from [Alpine Linux](https://www.alpinelinux.org/) packages: [PHP](https://www.php.net/) with
[APCu](https://github.com/krakjoe/apcu), nginx, ICU, [LAME](https://lame.sourceforge.io/), [Opus](https://opus-codec.org/),
su-exec, BusyBox and the libraries they need. [FFmpeg](https://ffmpeg.org/) (LGPL 2.1 or later),
[ImageMagick](https://imagemagick.org/) and [Imagick](https://github.com/Imagick/imagick) are built from Alpine's sources
with only the parts used here. Every program keeps its own licence. `/licences.txt` in the image lists them all.
The image we publish also has their licence texts, in `/licences`, and the complete source of all of it is published
next to it: see [Docker](../../wiki/Docker#what-is-in-the-image).

## Installed by Composer

| What | Made by | Used for | Licence |
|---|---|---|---|
| [getID3](https://www.getid3.org/) | James Heinrich and contributors | Reads the tags, length and pictures in music files | Offered under several licences; Lossless and Found uses it under the [MPL 2.0](https://www.mozilla.org/MPL/2.0/) |

## Needed to run it

You install these yourself. They are separate programs, not part of Lossless and Found.

| What | Used for | Licence |
|---|---|---|
| [PHP](https://www.php.net/) | Runs Lossless and Found | PHP License 3.01 (up to 8.5), BSD 3-Clause (8.6) |
| [MySQL](https://www.mysql.com/) | The database | GPL 2.0 |
| [nginx](https://nginx.org/) | The web server, which also sends the music | BSD 2-Clause |
| [FFmpeg](https://ffmpeg.org/) | Converts formats that browsers and speakers can't play | LGPL 2.1 or GPL 2.0, depending on the build |
| [ImageMagick](https://imagemagick.org/) and [Imagick](https://github.com/Imagick/imagick) | Cover art sizes | ImageMagick License, PHP License 3.01 |
| [libsodium](https://doc.libsodium.org/) | Encryption, through PHP | ISC |
| [ICU](https://icu.unicode.org/) | Sorting and accents, through PHP | Unicode License |
| [APCu](https://github.com/krakjoe/apcu) | Caching (optional) | PHP License 3.01 |
| [Composer](https://getcomposer.org/) | Installs getID3 | MIT |

## Used for development

Not needed to run Lossless and Found: [Docker](https://www.docker.com/) with the official PHP, MySQL, nginx and Composer
images, the [DejaVu fonts](https://dejavu-fonts.github.io/), and [Playwright](https://playwright.dev/)
(Apache 2.0) for browser tests. On GitHub, the [OpenSSF Scorecard](https://github.com/ossf/scorecard-action) action
(Apache 2.0) and GitHub's own checkout, upload-artifact and CodeQL actions (MIT).

## Works with

- The [Subsonic API](https://www.subsonic.org/pages/api.jsp), designed by Sindre Mehus, is what lets Subsonic
  apps play from Lossless and Found. Lossless and Found has its own implementation and contains no Subsonic code.
- Sonos speakers, through Sonos's music service interface (SMAPI). Lossless and Found contains no Sonos code.

Lossless and Found is not connected with or endorsed by Subsonic, Sonos or any of the projects above. Their names
belong to their owners.

Is something missing or wrong here? Please open an issue.
