#!/usr/bin/env bash
# End-to-end update test against a running wp-env (npm run env:start).
#
# Installs RU Test Plugin 1.0.0, lets RepoUpdater find release 1.1.0 of the
# fictional repo repoupdater-e2e/ru-test-plugin (answered by the mock mu-plugin
# in tests/e2e/mock-github.php), updates it with WordPress' own updater and checks:
# the new version is installed in the right folder, still active, beta not offered,
# and nothing was written to debug.log.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cli() { npx --no-install wp-env run cli --env-cwd=/var/www/html "$@" 2>/dev/null; }
fail() { echo "FAIL: $*" >&2; exit 1; }

echo "== Building fixtures"
python3 "$root/tests/e2e/build-fixtures.py"

echo "== Preparing site"
cli bash -c 'rm -f wp-content/debug.log'
cli wp plugin activate repoupdater >/dev/null
cli wp plugin delete ru-test-plugin >/dev/null 2>&1 || true
cli wp transient delete --all >/dev/null
cli wp plugin install wp-content/repoupdater-e2e/build/ru-test-plugin-1.0.0.zip --activate >/dev/null
[ "$(cli wp plugin get ru-test-plugin --field=version)" = "1.0.0" ] || fail "1.0.0 not installed"

echo "== Checking for updates"
cli wp transient delete update_plugins --network >/dev/null
cli wp eval 'wp_update_plugins();' >/dev/null
offered="$(cli wp eval '$u = get_site_transient( "update_plugins" ); echo $u->response["ru-test-plugin/ru-test-plugin.php"]->new_version ?? "none";')"
echo "offered version: $offered"
[ "$offered" = "1.1.0" ] || fail "expected update 1.1.0 to be offered, got '$offered'"

echo "== Updating with WordPress' updater"
cli wp plugin update ru-test-plugin

echo "== Verifying"
version="$(cli wp plugin get ru-test-plugin --field=version)"
status="$(cli wp plugin get ru-test-plugin --field=status)"
echo "installed: $version ($status)"
[ "$version" = "1.1.0" ] || fail "expected 1.1.0 after update, got '$version'"
[ "$status" = "active" ] || fail "plugin is not active after the update"
cli test -f wp-content/plugins/ru-test-plugin/ru-test-plugin.php || fail "plugin not in folder ru-test-plugin/"
cli test ! -e wp-content/plugins/ru-test-plugin-1.1.0 || fail "release folder was not renamed"

after="$(cli wp eval 'wp_update_plugins(); $u = get_site_transient( "update_plugins" ); echo isset( $u->response["ru-test-plugin/ru-test-plugin.php"] ) ? "update" : "none";')"
[ "$after" = "none" ] || fail "an update is still offered after updating"

echo "== Checking debug.log"
log="$(cli bash -c 'cat wp-content/debug.log 2>/dev/null || true')"
if [ -n "$log" ]; then
	echo "$log" >&2
	fail "debug.log is not empty"
fi

echo "== Cleaning up"
cli wp plugin delete ru-test-plugin >/dev/null
echo "OK: RU Test Plugin was updated from 1.0.0 to 1.1.0 through RepoUpdater."
