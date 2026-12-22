#!/bin/sh
# Makes what the tests need, in a fresh clone: vendor/ and the test music in dev/library/.
set -eu
cd "$(dirname "$0")/.."
me="$(id -u):$(id -g)"
[ -d vendor ] || docker run --rm -u "$me" -e COMPOSER_HOME=/tmp -v "$PWD:/app" composer:2 install -q --no-dev --optimize-autoloader --ignore-platform-reqs
if [ ! -d dev/library/Music ]; then
  docker build -q -t laf-dev-php dev > /dev/null
  docker run --rm -e HOME=/tmp -u "$me" -v "$PWD:/app" -w /app laf-dev-php sh dev/make-fixtures.sh
fi
