#!/usr/bin/env bash
# Runs inside the wp-env cli container (see bin/e2e-test.sh), in /var/www/html.
#
# 1. Public repo:  RU Test Plugin 1.0.0 → 1.1.0 without a token.
# 2. Private repo: RU Private Plugin is not offered without a token; with a token stored
#    (encrypted) in the database it updates 1.0.0 → 1.1.0.
# 3. The token reached only api.github.com, never the storage host.
# 4. debug.log stays empty.
set -euo pipefail

fail() { echo "FAIL: $*" >&2; exit 1; }
offered() {
	wp eval "\$u = get_site_transient( 'update_plugins' ); echo \$u->response['$1/$1.php']->new_version ?? 'none';"
}
check_updates() {
	wp transient delete --all >/dev/null
	wp transient delete update_plugins --network >/dev/null 2>&1 || true
	wp eval 'wp_update_plugins();' >/dev/null
}
assert_updated() {
	local slug="$1" version status
	version="$(wp plugin get "$slug" --field=version)"
	status="$(wp plugin get "$slug" --field=status)"
	echo "$slug: $version ($status)"
	[ "$version" = "1.1.0" ] || fail "$slug: expected 1.1.0 after update, got '$version'"
	[ "$status" = "active" ] || fail "$slug: not active after the update"
	[ -f "wp-content/plugins/$slug/$slug.php" ] || fail "$slug: not in folder $slug/"
	[ ! -e "wp-content/plugins/$slug-1.1.0" ] || fail "$slug: release folder was not renamed"
}

build=wp-content/repoupdater-e2e/build
token=e2e-secret-token

echo "== Preparing site"
rm -f wp-content/debug.log
wp plugin is-active repoupdater || wp plugin activate repoupdater >/dev/null
for slug in ru-test-plugin ru-private-plugin; do
	if wp plugin is-installed "$slug"; then wp plugin deactivate "$slug" --quiet; wp plugin delete "$slug" >/dev/null; fi
done
wp eval '\RepoUpdater\Plugin::instance()->tokens()->delete( "repoupdater-e2e/ru-private-plugin" );'
wp option delete repoupdater_e2e_log >/dev/null 2>&1 || true
wp plugin install "$build/ru-test-plugin-1.0.0.zip" "$build/ru-private-plugin-1.0.0.zip" --activate >/dev/null

echo "== Without token"
check_updates
public_offer="$(offered ru-test-plugin)"
private_offer="$(offered ru-private-plugin)"
echo "public: $public_offer, private: $private_offer"
[ "$public_offer" = "1.1.0" ] || fail "public: expected 1.1.0 to be offered (not the beta), got '$public_offer'"
[ "$private_offer" = "none" ] || fail "private: must not be offered without a token, got '$private_offer'"

echo "== Updating the public plugin"
wp plugin update ru-test-plugin
assert_updated ru-test-plugin

echo "== Storing the token (encrypted)"
wp eval "\RepoUpdater\Plugin::instance()->tokens()->set( 'repoupdater-e2e/ru-private-plugin', '$token' );"
if wp option get repoupdater_tokens --format=json | grep -q "$token"; then
	fail "token is stored in plain text"
fi

echo "== With token"
check_updates
private_offer="$(offered ru-private-plugin)"
echo "private: $private_offer"
[ "$private_offer" = "1.1.0" ] || fail "private: expected 1.1.0 with a token, got '$private_offer'"

echo "== Updating the private plugin"
wp option delete repoupdater_e2e_log >/dev/null
wp plugin update ru-private-plugin
assert_updated ru-private-plugin

echo "== Checking where the token went"
wp eval '
	$log      = (array) get_option( "repoupdater_e2e_log", array() );
	$api_auth = false;
	$storage  = 0;
	foreach ( $log as $entry ) {
		printf( "  %-32s %-55s %s\n", $entry["host"], $entry["path"], $entry["auth"] ? "WITH token" : "no token" );
		if ( "api.github.com" !== $entry["host"] && $entry["auth"] ) {
			WP_CLI::error( "Token leaked to " . $entry["host"] );
		}
		$api_auth = $api_auth || ( "api.github.com" === $entry["host"] && $entry["auth"] && str_contains( $entry["path"], "/assets/" ) );
		$storage += "objects.githubusercontent.com" === $entry["host"] ? 1 : 0;
	}
	if ( ! $api_auth || 0 === $storage ) {
		WP_CLI::error( "Expected an authenticated asset request and a redirect to the storage host." );
	}
	WP_CLI::log( "  OK: token only sent to api.github.com" );
'

echo "== Checking debug.log"
if [ -s wp-content/debug.log ]; then
	cat wp-content/debug.log >&2
	fail "debug.log is not empty"
fi

echo "== Cleaning up"
wp plugin deactivate ru-test-plugin ru-private-plugin --quiet
wp plugin delete ru-test-plugin ru-private-plugin >/dev/null
wp eval '\RepoUpdater\Plugin::instance()->tokens()->delete( "repoupdater-e2e/ru-private-plugin" );'
wp option delete repoupdater_e2e_log >/dev/null
echo "OK: public and private plugins updated through RepoUpdater; the token never left api.github.com."
