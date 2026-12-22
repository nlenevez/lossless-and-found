#!/bin/sh
# Check Lossless and Found on every supported PHP version:
#   sh dev/test-php.sh            all of them
#   sh dev/test-php.sh 8.3 8.4    just these
# For each: lint, migrate an empty database, scan the fixture library, then run the API smoke
# test. Any PHP warning or deprecation fails it. Uses its own containers and a throwaway
# database; the dev stack is not touched. Needs vendor/ and dev/library/ (dev/make-fixtures.sh).
#
# Supported versions: https://www.php.net/supported-versions. When the list changes, update
# VERSIONS here, "php" and "platform" in composer.json, and the install guide.
set -eu
VERSIONS="${*:-8.2 8.3 8.4 8.5 8.6}"
cd "$(dirname "$0")/.."
sh dev/check-version.sh || exit 1
[ -d vendor ] && [ -d dev/library/Music ] || { echo "run composer install and dev/make-fixtures.sh first"; exit 1; }
mkdir -p var
# Images one at a time (compiling is slow, but only the first time), then the checks side by side.
for v in $VERSIONS; do
  docker build -q --build-arg PHP="$v" -t "laf-dev-php:$v" dev >/dev/null 2>&1 || { echo "PHP $v: image build failed"; exit 1; }
done

check() {
  v=$1; n="ts-php$v"; img="laf-dev-php:$v"; t=$(mktemp -d); chmod 755 "$t"
  clean() { docker rm -fv "$n-web" "$n-php" "$n-db" >/dev/null 2>&1 || true; docker network rm "$n" >/dev/null 2>&1 || true; docker volume rm "$n-var" >/dev/null 2>&1 || true; }
  clean
  docker network create "$n" >/dev/null
  docker run -d --name "$n-db" --network "$n" --network-alias db --tmpfs /var/lib/mysql \
    -e MYSQL_ROOT_PASSWORD=devroot -e MYSQL_DATABASE=laf -e MYSQL_USER=laf -e MYSQL_PASSWORD=devpass \
    mysql:8.4 --innodb-ft-min-token-size=1 --innodb-ft-enable-stopword=0 --skip-name-resolve --disable-log-bin >/dev/null
  printf 'error_reporting = E_ALL\nlog_errors = On\nerror_log = /dev/stderr\n' > "$t/errors.ini"
  docker run -d --name "$n-php" --network "$n" --network-alias php -e LAF_CONFIG=/app/dev/config.dev.php \
    -v "$PWD:/app:ro" -v "$PWD/dev/library:/library:ro" -v "$n-var:/app/var" \
    -v "$t/errors.ini:/usr/local/etc/php/conf.d/zz-errors.ini:ro" "$img" >/dev/null
  docker run -d --name "$n-web" --network "$n" -p 127.0.0.1::80 --volumes-from "$n-php" \
    -v "$PWD/dev/nginx.conf:/etc/nginx/conf.d/default.conf:ro" nginx:1.30-alpine >/dev/null
  php() { docker exec -i -u www-data "$n-php" php "$@"; }
  i=0; until docker exec "$n-db" mysql -h127.0.0.1 -ulaf -pdevpass laf -e 'SELECT 1' >/dev/null 2>&1; do i=$((i+1)); [ $i -lt 60 ] || break; sleep 1; done
  if (
    set -e
    docker exec "$n-php" sh -c 'find /app/src /app/bin /app/templates /app/public /app/config -name "*.php" -print0 | xargs -0 -n1 -P4 php -l' > "$t/lint" 2>&1
    docker exec "$n-php" chown www-data /app/var
    docker exec -u www-data "$n-php" sh -c 'php /app/bin/keygen.php > /app/var/dev-secret.key'
    php /app/bin/migrate.php; php /app/bin/scan.php --quiet
    # The setup page: closed without the code, makes one admin, then closes for good.
    web="http://$(docker port "$n-web" 80 | head -1)"; code=$(php /app/bin/setup-code.php | sed -n 's/^Setup code: //p')
    st() { want=$1; shift; got=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' "$@"); [ "$got" = "$want" ] || { echo "setup page: got '$got', not '$want'"; exit 1; }; }
    st "302 $web/setup" "$web/"
    st "302 $web/setup" "$web/login"
    st '401 ' -d 'code=AAAA-AAAA-AAAA&username=thief&password=long-enough-pw&again=long-enough-pw' "$web/setup"
    st '422 ' -d "code=$code&username=boss&password=short&again=short" "$web/setup"
    st "302 $web/settings/security" -d "code=$code&username=boss&password=long-enough-pw&again=long-enough-pw" "$web/setup"
    st "302 $web/login" -d "code=$code&username=second&password=long-enough-pw&again=long-enough-pw" "$web/setup"
    st "302 $web/login" "$web/"
    echo "ok   setup page"
    php > "$t/pw" <<'PHP'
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
    sh tests/api/smoke.sh "http://$(docker port "$n-web" 80 | head -1)" smoke "$t/pw"
  ) > "$t/out" 2>&1; then r=ok; else r=FAILED; fi
  docker logs "$n-php" > "$t/log" 2>&1 || true
  cat "$t/log" "$t/out" "$t/lint" | grep -E 'PHP (Warning|Deprecated|Notice|Fatal|Parse)|(Deprecated|Warning|Fatal error|Parse error):' | sort | uniq -c > "$t/bad"
  [ ! -s "$t/bad" ] || r=FAILED
  echo "PHP $(docker exec "$n-php" php -r 'echo PHP_VERSION;'): $r, $(grep -c '^ok ' "$t/out" || true) API checks passed"
  if [ $r != ok ]; then grep -v '^ok ' "$t/out" | tail -8; head -8 "$t/bad"; fi
  clean; rm -rf "$t"
  [ $r = ok ]
}
pids=
for v in $VERSIONS; do check "$v" & pids="$pids $!"; done
fail=0
for p in $pids; do wait "$p" || fail=1; done
exit $fail
