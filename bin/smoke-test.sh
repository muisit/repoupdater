#!/usr/bin/env bash
# Smoke test against a running wp-env (npm run env:start):
# activates RepoUpdater, loads the front end and wp-admin, and fails if
# anything was written to debug.log (notices, warnings, deprecations).
set -euo pipefail

wp_env() { npx --no-install wp-env "$@"; }
cli() { wp_env run cli --env-cwd=/var/www/html "$@"; }

echo "== Clearing debug.log"
cli bash -c 'rm -f wp-content/debug.log'

echo "== Activating plugin"
cli wp plugin deactivate repoupdater --quiet || true
cli wp plugin activate repoupdater

echo "== Plugin status"
cli wp plugin get repoupdater --fields=name,status,version

echo "== Loading front end and wp-admin"
port="${WP_ENV_PORT:-8888}"
curl -fsS -o /dev/null "http://localhost:${port}/"
cookie_jar="$(mktemp)"
trap 'rm -f "$cookie_jar"' EXIT
curl -fsS -o /dev/null -c "$cookie_jar" -b "$cookie_jar" \
	--data-urlencode log=admin --data-urlencode pwd=password \
	--data-urlencode redirect_to="http://localhost:${port}/wp-admin/" \
	"http://localhost:${port}/wp-login.php"
plugins_page="$(curl -fsS -b "$cookie_jar" "http://localhost:${port}/wp-admin/plugins.php")"
if ! grep -q 'data-slug="repoupdater"' <<<"$plugins_page"; then
	echo "Not logged in to wp-admin, or RepoUpdater is missing from the plugins page." >&2
	exit 1
fi
curl -fsS -o /dev/null -b "$cookie_jar" "http://localhost:${port}/wp-admin/update-core.php"

echo "== Checking debug.log"
log="$(cli bash -c 'cat wp-content/debug.log 2>/dev/null || true')"
if [ -n "$log" ]; then
	echo "debug.log is not empty:" >&2
	echo "$log" >&2
	exit 1
fi
echo "OK: no notices, warnings or errors."
