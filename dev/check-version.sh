#!/bin/sh
# Has anything that ships changed since the release named in VERSION? Then it needs a new version.
# Compares the working copy with the tag v<VERSION>; passes if that release isn't tagged yet.
set -eu
cd "$(dirname "$0")/.."
v=$(cat VERSION)
grep -q "^## $v " CHANGELOG.md || { echo "CHANGELOG.md has no entry for $v"; exit 1; }
git rev-parse -q --verify "refs/tags/v$v" >/dev/null 2>&1 || { echo "version $v: not tagged yet"; exit 0; }
SHIPS="VERSION Dockerfile compose.yaml compose.build.yaml .env.example .dockerignore deploy/docker bin composer.json composer.lock config deploy/example migrations public src templates"
changed=$( { git diff --name-only "v$v" -- $SHIPS; git ls-files --others --exclude-standard -- $SHIPS; } | sort -u)
[ -z "$changed" ] || { echo "Changed since v$v, so bump VERSION and add to CHANGELOG.md:"; echo "$changed" | sed 's/^/  /'; exit 1; }
echo "version $v: nothing changed since its tag"
