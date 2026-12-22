#!/bin/sh
# For the image we publish: the source of everything in it (/out/sources), as the GPL and LGPL ask, and
# the licence texts that have to come with it (/out/licences), which Alpine leaves out of its packages.
# Stops the build if the source or licence of anything can't be found.
set -eu
list=/laf/packages; out=/out; tmp=/tmp/unpacked
{ cat /laf/installed; echo; cat /laf/built/*; } |
  awk -F: '{ k = substr($0, 1, 1); v = substr($0, 3) }
    /^$/ { if (p != "") printf "%s\t%s\t%s\t%s\n", o, ver, c, l; p = "" }
    k == "P" { p = v } k == "V" { ver = v } k == "L" { l = v } k == "o" { o = v } k == "c" { c = v }' | sort -u > $list
mkdir -p $out/sources $out/licences

# One folder for each recipe: the recipe with Alpine's patches, and the original source.
cut -f1-3 $list | sort -u > /tmp/recipes
while IFS="$(printf '\t')" read -r name ver commit <&3; do
  [ -n "$commit" ] || { echo "$name: no commit" >&2; exit 1; }
  d="$out/sources/$name-$ver"; [ ! -d "$d" ] || continue
  sh /laf/aports.sh recipe "$commit" "$name" "$d"
  sh /laf/aports.sh fetch "$d" > /tmp/fetch.log 2>&1 || { cat /tmp/fetch.log >&2; exit 1; }
  (
    cd "$d"; set +u; . ./APKBUILD > /dev/null 2>&1 || true; set -eu
    for s in ${source:-}; do
      case $s in *::*) f=${s%%::*} ;; *://*) f=${s##*/} ;; *) continue ;; esac
      cp "/var/cache/distfiles/$f" .
    done
  )
  rm -rf $tmp; mkdir -p $tmp
  for f in "$d"/*; do case $f in *.tar.*|*.tgz|*.tbz2|*.txz) tar xf "$f" -C $tmp ;; *.zip) unzip -qo "$f" -d $tmp ;; esac; done
  # Texts near the top of the source: LICENSE, COPYING.LIB, NOTICE, LICENSES/MIT.txt...
  (cd $tmp; find . -mindepth 1 -maxdepth 4 -type f \( -iname 'licen[sc]e*' -o -iname 'copying*' -o -iname 'copyright*' -o -iname 'notice*' -o -iname 'patents*' -o -ipath '*/licenses/*' \) \
    ! -name '*.[ch]' ! -name '*.py' ! -name '*.pl' ! -name '*.sh' ! -name '*.cpp' ! -name '*.m4' -size -200k) | while read -r f; do
    p=${f#./}; case $p in */*) p=${p#*/} ;; esac   # without the folder most archives have
    to="$out/licences/$name/$p"; mkdir -p "$(dirname "$to")"; cp "$tmp/$f" "$to"
  done
done 3< /tmp/recipes

# And the standard text of every licence named, for the programs whose source has none of its own.
mkdir -p $out/licences/standard
cut -f1,4 $list | sort -u > /tmp/named
while IFS="$(printf '\t')" read -r name l <&3; do
  for id in $(echo "$l" | tr '()' '  '); do
    case $id in AND|OR|WITH|custom|Public|Domain|Public-Domain|"") continue ;; esac
    json=$(find /usr/share/spdx -name "$id.json" | head -1)
    if [ -n "$json" ]; then [ -s "$out/licences/standard/$id.txt" ] || jq -r '.licenseText // .licenseExceptionText' "$json" > "$out/licences/standard/$id.txt"
    elif [ ! -d "$out/licences/$name" ]; then echo "$name: no text for its licence, $id" >&2; exit 1; fi
  done
done 3< /tmp/named
echo "$(ls $out/sources | wc -l) sources, $(find $out/licences -type f | wc -l) licence texts"
