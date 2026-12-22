#!/bin/sh
# Alpine's build recipes and sources, for building our own FFmpeg and ImageMagick and for the source
# image. Used while building only.
#   aports.sh commit <package>             the commit a package in Alpine's index was built from
#   aports.sh recipe <commit> <name> <to>  copy the recipe of <name> at that commit to the folder <to>
#   aports.sh fetch <folder>               download that recipe's sources and check their checksums
set -eu
repo=https://github.com/alpinelinux/aports.git   # Alpine's own mirror
export SRCDEST=/var/cache/distfiles
export DISTFILES_MIRROR="https://distfiles.alpinelinux.org/distfiles/v$(cut -d. -f1,2 /etc/alpine-release)/"
again() { "$@" || { sleep 5; "$@"; } || { sleep 20; "$@"; }; }
case $1 in
commit)
  apk update -q
  for f in /var/cache/apk/APKINDEX*.tar.gz; do tar xzOf "$f" APKINDEX; done |
    awk -v p="$2" 'BEGIN { RS = ""; FS = "\n" }
      { n = c = ""; for (i = 1; i <= NF; i++) { k = substr($i, 1, 2); if (k == "P:") n = substr($i, 3); if (k == "c:") c = substr($i, 3) } if (n == p) last = c }
      END { if (last == "") exit 1; print last }' ;;
recipe)
  git=/var/cache/aports; [ -d $git ] || { git init -q $git; git -C $git remote add origin $repo; }
  again git -C $git fetch -q --depth 1 --filter=blob:none origin "$2"
  dir=$(git -C $git ls-tree -d --name-only "$2" "main/$3" "community/$3" | head -1)
  [ -n "$dir" ] || { echo "$3: no recipe at $2" >&2; exit 1; }
  mkdir -p "$4"; again git -C $git archive -o /tmp/recipe.tar "$2:$dir"; tar xf /tmp/recipe.tar -C "$4" ;;
fetch)
  mkdir -p $SRCDEST; cd "$2"; again abuild -F fetch; abuild -F verify ;;
esac
