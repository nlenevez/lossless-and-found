#!/bin/sh
# Check a Docker image of Lossless and Found: licences, first start, a scan and the API checks.
#   sh dev/test-image.sh <image>             one you built yourself
#   sh dev/test-image.sh <image> release     one to publish: with its licence texts too
# Needs dev/library/ (dev/prepare-tests.sh). Uses its own containers and a throwaway database.
set -eu
cd "$(dirname "$0")/.."
img=$1; n=laf-image-test; t=$(mktemp -d); chmod 755 "$t"
clean() { docker rm -fv $n-app $n-db > /dev/null 2>&1 || true; docker network rm $n > /dev/null 2>&1 || true; }
trap 'clean; rm -rf "$t"' EXIT
clean

# What must never get in: FFmpeg under the GPL, or a GPL library loaded into PHP.
docker run --rm -i --entrypoint sh "$img" -s "${2:-}" <<'IN'
set -eu
ffmpeg -L 2> /dev/null | grep -q 'GNU Lesser General Public' || { echo "FAIL FFmpeg isn't LGPL"; exit 1; }
{ ldd /usr/sbin/php-fpm; for m in /usr/lib/php*/modules/*.so; do ldd "$m" || true; done; } 2> /dev/null | sed -n 's/.*=> \([^ ]*\) .*/\1/p' | sort -u > /tmp/libs
[ "$(wc -l < /tmp/libs)" -gt 15 ] || { echo "FAIL could not list what PHP loads"; exit 1; }
while read -r l; do
  p=$(apk info -W "$l" 2> /dev/null | sed -n 's/.* owned by \(.*\)-[^-]*-r[0-9]*$/\1/p')
  [ -n "$p" ] || case $l in */libMagick*) continue ;; *) echo "FAIL whose is $l?"; exit 1 ;; esac
  lic=$(awk -v p="$p" '/^P:/ { n = substr($0, 3) } /^L:/ && n == p { print substr($0, 3) }' /lib/apk/db/installed)
  # libgcc has an exception for this, liblzma (xz) is 0BSD, and the library of acl is LGPL.
  case "$p: $lic" in libgcc:*|libstdc++:*|xz-libs:*|acl-libs:*) ;; *LGPL*|*" OR "*) ;; *GPL*) echo "FAIL PHP loads $p, which is $lic"; exit 1 ;; esac
done < /tmp/libs
for m in $(sed -n 's/^ *"ext-\(.*\)": .*/\1/p' /app/composer.json); do php -m | grep -qix "$m" || { echo "FAIL PHP has no $m"; exit 1; }; done
grep -q '^ffmpeg ' /licences.txt && grep -q '^imagemagick ' /licences.txt || { echo "FAIL /licences.txt"; exit 1; }
if [ "$1" = release ]; then
  for f in ffmpeg/COPYING.LGPLv2.1 php85/LICENSE nginx/LICENSE standard/ImageMagick.txt standard/GPL-2.0-only.txt; do [ -s "/licences/$f" ] || { echo "FAIL no /licences/$f"; exit 1; }; done
  grep -q -- '-sources$' /licences.txt || { echo "FAIL /licences.txt doesn't say where the source is"; exit 1; }
fi
echo "ok   licences"
IN

cat > "$t/config.php" <<'IN'
<?php
return array_intersect_key(require '/data/dev-config.php', ['music_folders' => 1, 'collection_folders' => 1, 'library_share_paths' => 1]);
IN
sed "s#require __DIR__ . '/../config/config.example.php'#[]#; s#'/library/#'/libraries/#g" dev/config.dev.php > "$t/dev-config.php"
chmod 644 "$t"/*.php
docker network create $n > /dev/null
docker run -d --name $n-db --network $n --network-alias db --tmpfs /var/lib/mysql \
  -e MYSQL_RANDOM_ROOT_PASSWORD=yes -e MYSQL_DATABASE=laf -e MYSQL_USER=laf -e MYSQL_PASSWORD=devpass \
  mysql:8.4 --innodb-ft-min-token-size=1 --innodb-ft-enable-stopword=0 --skip-name-resolve --disable-log-bin > /dev/null
docker run -d --name $n-app --network $n -p 127.0.0.1::80 -e LAF_DB_PASSWORD=devpass -e LAF_TIMEZONE=Australia/Sydney \
  -v "$PWD/dev/library:/libraries:ro" -v "$t/config.php:/data/config.php:ro" -v "$t/dev-config.php:/data/dev-config.php:ro" "$img" > /dev/null
i=0; until docker logs $n-app 2>&1 | grep -q 'scan ok'; do
  i=$((i + 1)); [ $i -lt 120 ] || { docker logs $n-app 2>&1 | tail -20; echo "FAIL no scan"; exit 1; }; sleep 1
done
echo "ok   first start and scan"
docker exec -i -u www-data $n-app php > "$t/pw" <<'PHP'
<?php
require '/app/vendor/autoload.php';
use Laf\{Auth\Users, Config, Db};
Config::load();
$u = Users::create('smoke', bin2hex(random_bytes(12)));
foreach (Db::all('SELECT id FROM music_folder') as $f) {
    Db::run('INSERT IGNORE INTO user_folder (user_id, music_folder_id) VALUES (?, ?)', [$u, $f['id']]);
}
echo Users::createAppPassword($u, 'smoke');
PHP
r=0; sh tests/api/smoke.sh "http://$(docker port $n-app 80 | head -1)" smoke "$t/pw" > "$t/out" 2>&1 || r=1
grep -v '^ok ' "$t/out" || true
echo "$(grep -c '^ok ' "$t/out") API checks passed"
if docker logs $n-app 2>&1 | grep -E 'PHP (Warning|Deprecated|Notice|Fatal|Parse)|Fatal error'; then r=1; fi
exit $r
