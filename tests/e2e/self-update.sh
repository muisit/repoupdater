#!/usr/bin/env bash
# Runs inside the wp-env cli container (see bin/self-update-test.sh), in /var/www/html.
# Usage: self-update.sh <installed version> <new version>
#
# Creates a second WordPress in /tmp, with its own table prefix, so the repository mounted
# in the normal site is never touched.
set -euo pipefail

fail() { echo "FAIL: $*" >&2; exit 1; }
old="$1"
new="$2"
site=/tmp/repoupdater-self-update
e2e=/var/www/html/wp-content/repoupdater-e2e

echo "== Preparing a separate site"
rm -rf "$site"
mkdir -p "$site/wp-content/plugins" "$site/wp-content/themes" "$site/wp-content/mu-plugins"
cp -R wp-admin wp-includes ./*.php "$site/"
rm -f "$site/wp-config.php"
ln -s "$e2e" "$site/wp-content/repoupdater-e2e"
cp "$e2e/mock-github.php" "$site/wp-content/mu-plugins/"
constant() { wp config get "$1"; }
db=(--dbname="$(constant DB_NAME)" --dbuser="$(constant DB_USER)" --dbpass="$(constant DB_PASSWORD)" --dbhost="$(constant DB_HOST)")
cd "$site"
wp config create "${db[@]}" --dbprefix=ruself_ --skip-check --extra-php >/dev/null <<'PHP'
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'FS_METHOD', 'direct' );
define( 'REPOUPDATER_E2E_SELF', true );
PHP
cleanup() {
	cd "$site" && wp db query "DROP TABLE IF EXISTS $(wp db tables --all-tables-with-prefix --format=csv)" --skip-plugins --skip-themes >/dev/null || true
	rm -rf "$site"
}
trap cleanup EXIT
wp core install --url=http://self-update.test --title=Self --admin_user=admin --admin_password=password --admin_email=admin@example.com --skip-email >/dev/null

echo "== Installing RepoUpdater $old from its release zip"
wp plugin install "$e2e/build/repoupdater-installed.zip" --activate
[ "$(wp plugin get repoupdater --field=version)" = "$old" ] || fail "expected $old to be installed"
for file in tests bin .github PLAN.md README.md composer.json languages/repoupdater.pot vendor/php-stubs vendor-prefixed/erusev/parsedown/README.md; do
	[ ! -e "wp-content/plugins/repoupdater/$file" ] || fail "$file does not belong in the release zip"
done

echo "== Updating itself to $new"
wp repoupdater check repoupdater --force
wp plugin update repoupdater
[ "$(wp plugin get repoupdater --field=version)" = "$new" ] || fail "expected $new after the update"
[ "$(wp plugin get repoupdater --field=status)" = "active" ] || fail "no longer active after the update"
# The new version works, and is up to date.
[ "$(wp repoupdater check repoupdater --force --format=csv --fields=installed,latest,status | tail -n 1)" = "$new,$new,up-to-date" ] || fail "the new version does not work"
[ "$(wp eval 'echo \RepoUpdater\Support\Markdown::to_html( "**ok**" );')" = "<p><strong>ok</strong></p>" ] || fail "bundled Parsedown does not work"
[ "$(wp eval 'switch_to_locale( "nl_NL" ); load_textdomain( "repoupdater", REPOUPDATER_DIR . "/languages/repoupdater-nl_NL.mo" ); echo __( "Up to date", "repoupdater" );')" = "Bijgewerkt" ] || fail "the Dutch translation is missing"

if [ -s wp-content/debug.log ]; then
	cat wp-content/debug.log >&2
	fail "debug.log is not empty"
fi
echo "OK: RepoUpdater updated itself from $old to $new."
