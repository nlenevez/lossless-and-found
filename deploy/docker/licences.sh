#!/bin/sh
# What is installed in the image besides Lossless and Found: name, version, licence, home page, and
# where the source of that exact build is. Written to /licences.txt when the image is built.
#   licences.sh [<image with the sources>]
cat <<'T'
Lossless and Found's own licence and credits: /app/LICENSE, /app/NOTICE and /app/CREDITS.md.

This product includes PHP software, freely available from <http://www.php.net/software/>.
This software is based in part on the work of the Independent JPEG Group.
This software uses libraries from the FFmpeg project under the LGPLv2.1.

The programs below are separate from Lossless and Found and under their own licences. They are Alpine
Linux packages, except FFmpeg, ImageMagick and Imagick, which are built from Alpine's sources with
fewer parts (/app/deploy/docker/media.sh). Some are under the GPL or LGPL.
The build recipe of each, with where its source comes from:
  https://gitlab.alpinelinux.org/alpine/aports/-/tree/<commit>
T
if [ -n "${1:-}" ]; then cat <<T
The licence texts are in /licences. The complete source of all of it, with Alpine's changes and the
scripts it was built with, is published next to this image:
  $1
T
else echo 'Alpine keeps the source archives at https://distfiles.alpinelinux.org/'; fi
echo
{ cat /lib/apk/db/installed; echo; cat /usr/share/laf-built/*; } | awk -F: '{ k = substr($0, 1, 1); v = substr($0, 3) }
  /^$/ { if (p) printf "%s %s\n  licence: %s\n  home:    %s\n  commit:  %s (%s)\n", p, ver, lic, url, c, o; p = "" }
  k == "P" { p = v } k == "V" { ver = v } k == "L" { lic = v } k == "U" { url = v } k == "c" { c = v } k == "o" { o = v }'
