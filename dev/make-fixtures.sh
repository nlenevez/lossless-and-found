#!/bin/sh
# Build a small fixture library in dev/library/Music shaped like a real one:
#   Artist/Album (Year) [FORMAT]/NN - Artist - Title.ext, cover.jpg, artist.png
# Covers the awkward cases: leading "The", accents, multi-disc with art only at
# the album level, embedded art only, no art at all, FLAC/MP3 editions of the
# same album (slug clash), and a top-level name that collides with a route.
#
# Run inside the dev php image (has ffmpeg + ImageMagick):
#   docker run --rm -e HOME=/tmp -u "$(id -u):$(id -g)" -v "$PWD:/app" -w /app laf-dev-php sh dev/make-fixtures.sh
set -eu
OUT="${1:-dev/library/Music}"
rm -rf "$OUT"
mkdir -p "$OUT"

cover() { # file colour label
  magick -size 600x600 "xc:$2" -font /usr/share/fonts/dejavu/DejaVuSans.ttf -gravity center -pointsize 44 -fill white -annotate 0 "$3" "$1"
}

track() { # dir n artist title album year genre ext [embedded-cover]
  d="$1"; n="$2"; f="$d/$(printf %02d "$n") - $3 - $4.$8"
  set -- "$@"
  if [ "${9:-}" != "" ]; then
    ffmpeg -loglevel error -y -f lavfi -i "sine=frequency=$((220 + n * 40)):duration=3" -i "$9" \
      -map 0:a -map 1:v -c:v mjpeg -disposition:v attached_pic \
      -metadata title="$4" -metadata artist="$3" -metadata album_artist="$3" -metadata album="$5" \
      -metadata date="$6" -metadata genre="$7" -metadata track="$n" "$f"
  else
    ffmpeg -loglevel error -y -f lavfi -i "sine=frequency=$((220 + n * 40)):duration=3" \
      -metadata title="$4" -metadata artist="$3" -metadata album_artist="$3" -metadata album="$5" \
      -metadata date="$6" -metadata genre="$7" -metadata track="$n" "$f"
  fi
}

album() { # artist album year fmt genre colour titles...
  artist="$1"; name="$2"; year="$3"; fmt="$4"; genre="$5"; colour="$6"; shift 6
  ext=$(echo "$fmt" | tr 'A-Z' 'a-z')
  d="$OUT/$artist/$name ($year) [$fmt]"
  mkdir -p "$d"
  [ "$colour" != "none" ] && [ "$colour" != "embedded" ] && cover "$d/cover.jpg" "$colour" "$name"
  n=1
  emb=""
  if [ "$colour" = "embedded" ]; then cover /tmp/emb.jpg "#8a2be2" "$name"; emb=/tmp/emb.jpg; fi
  for t in "$@"; do track "$d" "$n" "$artist" "$t" "$name" "$year" "$genre" "$ext" "$emb"; n=$((n + 1)); done
}

album "40 Paper Boats" "Ditch to Sea" 1978 FLAC Rock "#1f4e8c" "Drainpipe Disaster" "Soggy" "Culvert"
album "40 Paper Boats" "Every Boat for Itself" 1977 FLAC Rock "#b03030" "Go!" "We Sank the Bathtub"
cover "$OUT/40 Paper Boats/artist.png" "#333333" "40 Paper Boats"

album "The Paper Ferries" "So Long, Harbour" 2003 MP3 Punk "#d08000" "Paper Captain" "Little Flags"
album "Éloïse" "Marmalade" 2016 FLAC "R&B" "#c9a227" "Good Jumper" "Motel Kettle"
album "ON⁄OFF" "Fuse Box" 1980 FLAC Rock "#111111" "Trip Switch" "Bare Wires"
album "Velvet Abacus" "Compound Interest" 1996 FLAC Funk embedded "Double Entry" "Petty Cash"
album "Polly Quill" "Ink Weather" 2018 FLAC Pop none "Blot" "Cursive"

# Same album in two formats: both slug to 'kerb-1996-…', distinct by format suffix.
album "Dunmarrow" "Kerb" 1996 FLAC Rock "#225522" "Peat" "Cairn"
album "Dunmarrow" "Kerb" 1996 MP3 Rock "#225522" "Peat" "Cairn"

# Multi-disc: art only at album level, tracks in CD1/CD2.
md="$OUT/Various/That's a Lot of Songs 58 (2004) [FLAC]"
mkdir -p "$md/CD1" "$md/CD2"
cover "$md/folder.jpg" "#e0218a" "LOTS 58"
track "$md/CD1" 1 "Various" "Opening Track" "Lots 58" 2004 Pop flac
track "$md/CD1" 2 "Various" "Second Track" "Lots 58" 2004 Pop flac
track "$md/CD2" 1 "Various" "Disc Two Opener" "Lots 58" 2004 Pop flac

# Top-level name that collides with an app route.
album "Playlists" "Greatest Hits" 2001 MP3 Pop "#555599" "Shuffle"

# Non-audio clutter that must be ignored.
echo "ripped with EAC" > "$OUT/40 Paper Boats/Ditch to Sea (1978) [FLAC]/00. 40 Paper Boats - Ditch to Sea.nfo"
printf 'x' > "$OUT/Thumbs.db"

# Library marker checked by the scanner preflight .
echo "dev-fixtures" > "$OUT/.laf-library"

find "$OUT" -type f | wc -l | xargs echo "fixture files:"

# Additional library fixture (kind 'extra'): flat folder, tags only, one loose file per song.
SINGLES="$(dirname "$OUT")/Singles"
mkdir -p "$SINGLES"; echo "dev-singles" > "$SINGLES/.laf-library"
COVER=$(find "$OUT" -name cover.jpg | head -1)
single() { # file artist album_artist album track title compilation(0|1) art(0|1)  (POSIX sh: no arrays)
  f=$1 ar=$2 aa=$3 al=$4 tn=$5 ti=$6 co=$7 art=$8
  set -- -hide_banner -loglevel error -y -f lavfi -i "sine=frequency=440:duration=3"
  [ "$art" = 1 ] && set -- "$@" -i "$COVER" -map 0 -map 1 -c:v mjpeg -disposition:v attached_pic
  set -- "$@" -c:a aac -b:a 64k -metadata date=2002
  [ -n "$ar" ] && set -- "$@" -metadata "artist=$ar"
  [ -n "$aa" ] && set -- "$@" -metadata "album_artist=$aa"
  [ -n "$al" ] && set -- "$@" -metadata "album=$al"
  [ -n "$tn" ] && set -- "$@" -metadata "track=$tn"
  [ -n "$ti" ] && set -- "$@" -metadata "title=$ti"
  [ "$co" = 1 ] && set -- "$@" -metadata compilation=1
  ffmpeg "$@" "$SINGLES/$f"
}
# The same album spelt two ways, a year as an artist name, compilations, an accent that the
# file name leaves out, and a file with no tags at all.
single "3 Tin Lanterns - Away From the Quay - 01 Causeway.m4a" "3 Tin Lanterns" "" "Away from the Quay" 1 "Causeway" 0 1
single "3 Tin Lanterns - Away From the Quay - 02 Away from the Quay.m4a" "3 Tin Lanterns" "" "Away From the Quay" 2 "Away from the Quay" 0 1
single "3 Tin Lanterns - Away From the Quay - 06 Eleven Lamps.m4a" "3 Tin Lanterns" "" "Away from the Quay" 6 "Eleven Lamps" 0 0
single "3 Tin Lanterns - Seventeen Tides - 02 It's Not the Tide.m4a" "3 Tin Lanterns" "" "Seventeen Tides" 2 "It's Not the Tide" 0 0
single "1961 - The Ultimate Shed Songs (Volume 4) - 10 That's My Spanner.m4a" "1961" "" "The Ultimate Shed Songs (Volume 4)" 10 "That's My Spanner" 1 0
single "40 Paper Boats - Legendary Puddles - 05 Bailing Out.m4a" "40 Paper Boats" "" "Legendary Puddles" 5 "Bailing Out" 1 0
single "Eloise - Marmalade Days - 03 Toast.m4a" "Éloïse" "Éloïse" "Marmalade Days" 3 "Toast Again" 0 0
single "QXZT.m4a" "" "" "" "" "" 0 0
ls "$SINGLES" | wc -l | xargs echo "Singles fixture files:"

# Misc: one library over two folders (like MP3 + "MP3 #4"), flat loose MP3s.
# Choir: "Song-Part.mp3" names, indexed by song from the file name.
# Both are listed in dev/config.dev.php: without them the scan preflight refuses to run.
LIB="$(dirname "$OUT")"
mp3() { # file title artist
  ffmpeg -hide_banner -loglevel error -y -f lavfi -i "sine=frequency=330:duration=3" -c:a libmp3lame -b:a 96k \
    -metadata title="$2" -metadata artist="$3" "$1"
}
for d in "MP3" "MP3 #4"; do
  rm -rf "$LIB/$d"; mkdir -p "$LIB/$d"; echo "dev-misc" > "$LIB/$d/.laf-library"
done
mp3 "$LIB/MP3/Nine Acre Radio - Tractor Moon.mp3" "Tractor Moon" "Nine Acre Radio"
mp3 "$LIB/MP3/Unknown Track.mp3" "" ""
mp3 "$LIB/MP3 #4/Low Tide Telegraph - Over and Out.mp3" "Over and Out" "Low Tide Telegraph"
rm -rf "$LIB/Choir"; mkdir -p "$LIB/Choir"; echo "dev-choir" > "$LIB/Choir/.laf-library"
for f in "Bells Without Hurry-Soprano" "Bells Without Hurry-Alto" "Bells Without Hurry-Full" "The Extra Day-Tenor"; do
  mp3 "$LIB/Choir/$f.mp3" "$f" "Choir"
done
echo "Misc and Choir fixture files: $(find "$LIB/MP3" "$LIB/MP3 #4" "$LIB/Choir" -name '*.mp3' | wc -l)"
