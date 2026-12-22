#!/bin/sh
# What the container runs: set up on first start, then php-fpm, nginx and the scans. If php-fpm or
# nginx stops, so does the container, and Docker starts it again.
set -eu
cd /app
say() { echo "laf: $*"; }
[ -n "${LAF_DB_PASSWORD:-}" ] || [ -f /data/config.php ] || { say "set LAF_DB_PASSWORD in .env"; exit 1; }

mkdir -p /data/var
if [ ! -s /data/secret.key ]; then
  (umask 077; php bin/keygen.php > /data/secret.key.new); mv /data/secret.key.new /data/secret.key
  say "made /data/secret.key; back it up with the database"
fi
chown www-data:www-data /data/secret.key /data/var; chmod 400 /data/secret.key
php deploy/docker/setup.php
nginx -t -q

i=0
until php -r 'require "vendor/autoload.php"; Laf\Db::value("SELECT 1");' >/dev/null 2>&1; do
  i=$((i + 1)); [ $i -lt 60 ] || { say "can't reach the database:"; php -r 'require "vendor/autoload.php"; Laf\Db::value("SELECT 1");' 2>&1 | head -3; exit 1; }
  sleep 1
done
su-exec www-data php bin/migrate.php

scan() { su-exec www-data php bin/scan.php --quiet "$@" || true; }
scans() {
  scan
  last=
  while sleep 10; do
    if [ -f /data/var/scan.request ]; then rm -f /data/var/scan.request; scan; fi
    now=$(date +%u%H%M)
    [ "$now" != "$last" ] || continue
    last=$now
    case $now in 70440) scan --verify ;; ???20) scan ;; esac
  done
}
php-fpm -F & fpm=$!
nginx -g 'daemon off;' & web=$!
scans & scans=$!
trap 'trap "" TERM INT; kill -QUIT $fpm $web 2>/dev/null; kill $scans 2>/dev/null; exit 0' TERM INT
say "ready at $(php -r 'require "vendor/autoload.php"; echo Laf\Config::get("base_url");')"
php bin/setup-code.php --quiet
alive() { case $(cut -d' ' -f3 "/proc/$1/stat" 2>/dev/null) in ''|Z) return 1 ;; esac; }
while alive $fpm && alive $web; do sleep 2 & wait $! || true; done
say "php-fpm or nginx stopped"
exit 1
