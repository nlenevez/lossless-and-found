#!/bin/sh
# Smoke test of the Subsonic API against a Lossless and Found instance (local dev stack).
#   sh tests/api/smoke.sh <base-url> <user> <app-password-file>
# Uses token auth (t = md5(password + salt)). Writes (star, playlist, scrobble, queue)
# are made and undone, so run it against a dev instance only, never the live Subsonic.
set -eu
BASE="${1:?base url}"; U="${2:?user}"; PW="$(cat "${3:?password file}")"
S=$(head -c 6 /dev/urandom | od -An -tx1 | tr -d ' \n')
T=$(printf '%s' "$PW$S" | md5sum | cut -d' ' -f1)
A="u=$U&t=$T&s=$S&v=1.16.1&c=smoke&f=json"
TMP=$(mktemp -d); trap 'rm -rf "$TMP"' EXIT
fail=0

get() { curl -s "$BASE/rest/$1?$A&$2"; }
# ok <method> <params> [jq-ish python expression that must be true on the response]
ok() {
  out=$(get "$1" "${2:-}")
  if printf '%s' "$out" | python3 -c "
import json,sys
r=json.load(sys.stdin)['subsonic-response']
assert r['status']=='ok', r.get('error')
${3:+assert $3, 'check failed'}
" 2>"$TMP/err"; then echo "ok   $1 ${2:-}"; else echo "FAIL $1 ${2:-}: $(tail -1 "$TMP/err")"; fail=1; fi
}
err() { # err <method> <params> <code>
  code=$(get "$1" "${2:-}" | python3 -c "import json,sys; print(json.load(sys.stdin)['subsonic-response'].get('error',{}).get('code'))")
  if [ "$code" = "$3" ]; then echo "ok   $1 ${2:-} -> error $3"; else echo "FAIL $1 ${2:-}: expected error $3, got $code"; fail=1; fi
}
val() { get "$1" "$2" | python3 -c "import json,sys; r=json.load(sys.stdin)['subsonic-response']; print($3)"; }

# Auth forms
pass_hex=$(printf '%s' "$PW" | od -An -tx1 | tr -d ' \n')
for q in "u=$U&p=$PW" "u=$U&p=enc:$pass_hex"; do
  r=$(curl -s "$BASE/rest/ping.view?$q&v=1.16.1&c=smoke&f=json" | python3 -c "import json,sys; print(json.load(sys.stdin)['subsonic-response']['status'])")
  [ "$r" = ok ] && echo "ok   ping (${q%%&*}&p=...)" || { echo "FAIL ping with p="; fail=1; }
done
c=$(curl -s "$BASE/rest/ping?u=$U&p=wrong-password&v=1.16.1&c=smoke&f=json" | python3 -c "import json,sys; print(json.load(sys.stdin)['subsonic-response']['error']['code'])")
[ "$c" = 40 ] && echo "ok   wrong password -> 40" || { echo "FAIL wrong password: $c"; fail=1; }
c=$(curl -s -X POST -d "u=$U&t=$T&s=$S&v=1.16.1&c=smoke&f=json" "$BASE/rest/ping" | python3 -c "import json,sys; print(json.load(sys.stdin)['subsonic-response']['status'])")
[ "$c" = ok ] && echo "ok   ping via formPost" || { echo "FAIL formPost"; fail=1; }
ok getOpenSubsonicExtensions

# Browsing
ok getMusicFolders
ok getIndexes "" "len(r['indexes']['index'])>0"
LM=$(val getIndexes "" "r['indexes']['lastModified']")
ok getIndexes "ifModifiedSince=$LM" "'index' not in r['indexes']"
ART=$(val getIndexes "" "[a['id'] for i in r['indexes']['index'] for a in i['artist'] if a['name']=='40 Paper Boats'][0]")
ok getMusicDirectory "id=$ART" "len(r['directory']['child'])>=1 and all(c['isDir'] for c in r['directory']['child'])"
ALBDIR=$(val getMusicDirectory "id=$ART" "r['directory']['child'][0]['id']")
ok getMusicDirectory "id=$ALBDIR" "r['directory']['child'][0]['isDir'] is False"
ok getArtists
ARID=$(val getArtists "" "[a['id'] for i in r['artists']['index'] for a in i['artist'] if a['name']=='40 Paper Boats'][0]")
ok getArtist "id=$ARID" "r['artist']['albumCount']==len(r['artist']['album'])>=1"
ALB=$(val getArtist "id=$ARID" "r['artist']['album'][0]['id']")
ok getAlbum "id=$ALB" "[s['track'] for s in r['album']['song']]==sorted(s['track'] for s in r['album']['song'])"
SONG=$(val getAlbum "id=$ALB" "r['album']['song'][0]['id']")
ok getSong "id=$SONG" "'/' in r['song']['path'] and not r['song']['path'].startswith('/')"
ok getGenres
ok getArtistInfo2 "id=$ARID"
ok getAlbumInfo2 "id=$ALB"
ok getSimilarSongs "id=$SONG"
ok getTopSongs "artist=40%20Paper%20Boats"
err getMusicDirectory "id=d999999" 70

# Lists and search
for t in random newest highest frequent recent alphabeticalByName alphabeticalByArtist starred; do ok getAlbumList2 "type=$t"; done
ok getAlbumList2 "type=byYear&fromYear=2020&toYear=1970" "len(r['albumList2']['album'])>0"
ok getAlbumList "type=byGenre&genre=Rock" "all(a['isDir'] for a in r['albumList']['album'])"
ok getRandomSongs "size=5" "len(r['randomSongs']['song'])==5"
ok getSongsByGenre "genre=Rock"
ok search3 "query=drainpipe" "r['searchResult3']['song'][0]['title']=='Drainpipe Disaster'"
ok search3 "query=" "len(r['searchResult3'].get('song',[]))>10"
ok search2 "query=40%20paper%20boats" "len(r['searchResult2']['artist'])==1"

# Annotation, stars, scrobble, now playing
ok star "id=$SONG&albumId=$ALB&artistId=$ARID"
ok getStarred2 "" "len(r['starred2']['song'])==1 and len(r['starred2']['album'])==1 and len(r['starred2']['artist'])==1"
ok getStarred "" "r['starred']['album'][0]['id']=='$ALBDIR'"
ok unstar "id=$SONG&id=$ALBDIR&artistId=$ARID"
ok getStarred2 "" "r['starred2']=={}"
ok setRating "id=$SONG&rating=4"
ok getSong "id=$SONG" "r['song']['userRating']==4"
ok setRating "id=$SONG&rating=0"
ok scrobble "id=$SONG&submission=false"
ok getNowPlaying "" "r['nowPlaying']['entry'][0]['id']=='$SONG'"
ok scrobble "id=$SONG&submission=true"
ok getSong "id=$SONG" "r['song']['playCount']>=1"

# Playlists, bookmarks, queue
PL=$(val createPlaylist "name=smoke&songId=$SONG&songId=$SONG" "r['playlist']['id']")
ok updatePlaylist "playlistId=$PL&public=true&songIndexToRemove=0"
ok getPlaylist "id=$PL" "r['playlist']['songCount']==1 and r['playlist']['public']"
ok getPlaylists "" "any(p['id']=='$PL' for p in r['playlists']['playlist'])"
ok deletePlaylist "id=$PL"
ok createBookmark "id=$SONG&position=12000"
ok getBookmarks "" "r['bookmarks']['bookmark'][0]['position']==12000"
ok deleteBookmark "id=$SONG"
ok savePlayQueue "id=$SONG&current=$SONG&position=500"
ok getPlayQueue "" "r['playQueue']['current']=='$SONG'"
ok savePlayQueue ""

# Media
code=$(curl -s -o /dev/null -w '%{http_code} %{content_type}' -r 0-99 "$BASE/rest/stream?$A&id=$SONG")
[ "$code" = "206 audio/flac" ] && echo "ok   stream original (Range -> $code)" || { echo "FAIL stream original: $code"; fail=1; }
code=$(curl -s -o "$TMP/mp3" -w '%{http_code} %{content_type}' "$BASE/rest/stream?$A&id=$SONG&format=mp3&maxBitRate=128")
[ "$code" = "200 audio/mpeg" ] && [ -s "$TMP/mp3" ] && echo "ok   stream transcode mp3 ($(wc -c <"$TMP/mp3") bytes)" || { echo "FAIL transcode: $code"; fail=1; }
err download "id=$SONG" 50
err stream "id=$SONG&format=raw" 50
COV=$(val getSong "id=$SONG" "r['song']['coverArt']")
code=$(curl -s -o /dev/null -w '%{http_code} %{content_type}' "$BASE/rest/getCoverArt?$A&id=$COV&size=150")
[ "$code" = "200 image/jpeg" ] && echo "ok   getCoverArt" || { echo "FAIL getCoverArt: $code"; fail=1; }
ok getLyricsBySongId "id=$SONG"
ok getUser "username=$U"
err getUsers "" 50
err createUser "username=x&password=y&email=z" 50
err jukeboxControl "action=status" 50
ok getPodcasts
ok getScanStatus
exit $fail
