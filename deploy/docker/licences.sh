#!/bin/sh
# What is installed in the image besides Lossless and Found: name, version, licence, home page, and
# where the source of that exact build is. Written to /licences.txt when the image is built.
cat <<'T'
Lossless and Found's own licence and credits: /app/LICENSE, /app/NOTICE and /app/CREDITS.md.
PHP, imagick and APCu: PHP License 3.01, https://www.php.net/, https://github.com/Imagick/imagick,
https://github.com/krakjoe/apcu.

The programs below are Alpine Linux packages, separate from Lossless and Found and under their own
licences. FFmpeg and some others are GPL. The build recipe of each, with where its source comes from:
  https://gitlab.alpinelinux.org/alpine/aports/-/tree/<commit>
Alpine keeps the source archives at https://distfiles.alpinelinux.org/

T
for db in /usr/lib/apk/db/installed /lib/apk/db/installed; do [ -f "$db" ] && break; done
awk -F: '{ k = substr($0, 1, 1); v = substr($0, 3) }
  /^$/ { if (p) printf "%s %s\n  licence: %s\n  home:    %s\n  commit:  %s (%s)\n", p, ver, lic, url, c, o; p = "" }
  k == "P" { p = v } k == "V" { ver = v } k == "L" { lic = v } k == "U" { url = v } k == "c" { c = v } k == "o" { o = v }' "$db"
