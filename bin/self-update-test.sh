#!/usr/bin/env bash
# Tests the release build and RepoUpdater's self-update against a running wp-env (npm run env:start):
# builds the working copy, installs that zip in a separate WordPress, and updates it to the next
# patch version, also built by bin/build-release.sh, through the GitHub mock.
#
# Not in the normal wp-env site: there the plugin folder is this repository, and an update would replace it.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

echo "== Building the current version"
# A temporary clone with the working copy on top, so uncommitted changes are tested too.
git clone --quiet --depth 1 "file://$root" "$work/repoupdater"
cd "$work/repoupdater"
git rm -rq --cached .
find . -mindepth 1 -maxdepth 1 ! -name .git -exec rm -rf {} +
(cd "$root" && git ls-files -z --cached --others --exclude-standard | while IFS= read -r -d '' f; do [ ! -e "$f" ] || printf '%s\0' "$f"; done | tar -c --null -T -) | tar -x
git config user.name test
git config user.email test@example.com
git add -A
git commit --quiet --allow-empty -m "Working copy"
# Reuse the verified strauss.phar.
if [ -d "$root/.tools" ]; then cp -R "$root/.tools" .tools; fi
export SLUG=repoupdater
composer=composer
if ! command -v composer >/dev/null || ! php -m | grep -qx mbstring; then
	# Like bin/dev: the local PHP does not matter.
	composer="docker run --rm -u $(id -u):$(id -g) -e COMPOSER_HOME=/tmp/composer -v \"\$PWD\":/app -w /app composer:2 composer"
fi
export BUILD_COMMAND="[ ! -d '$work/repoupdater/.tools' ] || cp -R '$work/repoupdater/.tools' .tools
$composer install --no-dev --optimize-autoloader --no-interaction --no-progress"
bin/build-release.sh
mv dist "$work/old"
old="$(php -r 'echo json_decode( file_get_contents( $argv[1] ) )->version;' "$work/old/info.json")"
new="${old%.*}.$((${old##*.} + 1))"

echo "== Building $new"
sed -i "s/$old/$new/" repoupdater.php
git commit --quiet -am "Version $new"
bin/build-release.sh "v$new"
mv dist "$work/new"

cd "$root"
python3 tests/e2e/build-fixtures.py self-update "$work/old" "$work/new"
npx --no-install wp-env run cli --env-cwd=/var/www/html bash wp-content/repoupdater-e2e/self-update.sh "$old" "$new"
