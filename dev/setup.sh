#!/bin/sh
# A local copy to work on: test music, database, and two accounts. Needs only Docker.
#   sh dev/setup.sh        then open http://127.0.0.1:18080
# Run it again any time; it keeps what is there. To start over:
#   docker compose -f dev/docker-compose.yml down -v && sudo rm -rf dev/data dev/library var
set -eu
cd "$(dirname "$0")/.."
dc() { docker compose -f dev/docker-compose.yml "$@"; }
me="$(id -u):$(id -g)"
mkdir -p var dev/library

dc build -q php
[ -f vendor/autoload.php ] || docker run --rm -u "$me" -e COMPOSER_HOME=/tmp -v "$PWD:/app" composer:2 install -q --ignore-platform-reqs
[ -d dev/library/Music ] || docker run --rm -u "$me" -e HOME=/tmp -v "$PWD:/app" -w /app laf-dev-php sh dev/make-fixtures.sh
dc up -d --wait
dc exec -T php sh -c 'chown www-data var && chmod 755 var'
www() { dc exec -T -u www-data php "$@"; }
www sh -c '[ -s var/dev-secret.key ] || php bin/keygen.php > var/dev-secret.key'
www php bin/migrate.php
www php bin/scan.php --quiet
www php <<'PHP'
<?php
require '/app/vendor/autoload.php';
use Laf\{Auth\Users, Config, Db};
Config::load();
foreach (['admin' => 'admin', 'listener' => 'user'] as $name => $role) {
    if (!Db::value('SELECT 1 FROM user WHERE username = ?', [$name])) {
        Users::create($name, 'lossless-dev', $role);
    }
}
PHP
echo
echo "http://127.0.0.1:18080   users: admin, listener   password: lossless-dev"
echo "admin sets up two-factor at first login, so have an authenticator app ready."
