#!/usr/bin/env bash
# Runs inside the wp-env cli container (see bin/e2e-test.sh), in /var/www/html.
#
# 1. Public repo:  RU Test Plugin 1.0.0 → 1.1.0 without a token.
# 2. Private repo: RU Private Plugin is not offered without a token; with a token stored
#    (encrypted) in the database it updates 1.0.0 → 1.1.0.
# 3. The token reached only api.github.com, never the storage host.
# 4. Theme: RU Test Theme 1.0.0 → 1.1.0 while it is the active theme; it stays active.
# 5. Beta channel: RU Beta Plugin 1.0.0 → 2.0.0-beta.1.
# 6. Checksum: RU Bad Plugin is not updated, because its zip does not match the .sha256.
# 7. WP-CLI commands.
# 8. debug.log stays empty.
set -euo pipefail

fail() { echo "FAIL: $*" >&2; exit 1; }
offered() {
	wp eval "\$u = get_site_transient( 'update_plugins' ); echo \$u->response['$1/$1.php']->new_version ?? 'none';"
}
check_updates() {
	wp transient delete --all >/dev/null
	wp transient delete update_plugins --network >/dev/null 2>&1 || true
	wp transient delete update_themes --network >/dev/null 2>&1 || true
	wp eval 'wp_update_plugins(); wp_update_themes();' >/dev/null
}
assert_updated() {
	local slug="$1" expected="${2:-1.1.0}" version status
	version="$(wp plugin get "$slug" --field=version)"
	status="$(wp plugin get "$slug" --field=status)"
	echo "$slug: $version ($status)"
	[ "$version" = "$expected" ] || fail "$slug: expected $expected after update, got '$version'"
	[ "$status" = "active" ] || fail "$slug: not active after the update"
	[ -f "wp-content/plugins/$slug/$slug.php" ] || fail "$slug: not in folder $slug/"
	[ ! -e "wp-content/plugins/$slug-$expected" ] || fail "$slug: release folder was not renamed"
}

build=wp-content/repoupdater-e2e/build
slugs=(ru-test-plugin ru-private-plugin ru-beta-plugin ru-bad-plugin)
token=e2e-secret-token

echo "== Preparing site"
rm -f wp-content/debug.log
previous_theme="$(wp option get stylesheet)"
if [ "$previous_theme" = "ru-test-theme" ]; then
	previous_theme="$(wp theme list --status=inactive --field=name | grep -v ru-test-theme | head -1)"
	wp theme activate "$previous_theme" >/dev/null
fi
if wp theme is-installed ru-test-theme; then wp theme delete ru-test-theme >/dev/null; fi
wp plugin is-active repoupdater || wp plugin activate repoupdater >/dev/null
for slug in "${slugs[@]}"; do
	if wp plugin is-installed "$slug"; then wp plugin deactivate "$slug" --quiet; wp plugin delete "$slug" >/dev/null; fi
done
wp eval '\RepoUpdater\Plugin::instance()->tokens()->delete( "repoupdater-e2e/ru-private-plugin" );'
wp option delete repoupdater_e2e_log >/dev/null 2>&1 || true
for slug in "${slugs[@]}"; do wp plugin install "$build/$slug-1.0.0.zip" --activate >/dev/null; done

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
echo "$token" | wp repoupdater token set --repo=repoupdater-e2e/ru-private-plugin
wp repoupdater token test
wp repoupdater token test --repo=repoupdater-e2e/ru-private-plugin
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

echo "== Beta channel"
beta_offer="$(offered ru-beta-plugin)"
echo "beta: $beta_offer"
[ "$beta_offer" = "2.0.0-beta.1" ] || fail "beta: expected 2.0.0-beta.1 to be offered, got '$beta_offer'"
wp plugin update ru-beta-plugin
assert_updated ru-beta-plugin 2.0.0-beta.1

echo "== Metadata from info.json"
requires="$(wp eval '$u = get_site_transient( "update_plugins" ); echo $u->response["ru-bad-plugin/ru-bad-plugin.php"]->requires ?? "none";')"
[ "$requires" = "6.2" ] || fail "info.json: expected requires 6.2, got '$requires'"

echo "== Wrong checksum"
if out="$(wp plugin update ru-bad-plugin 2>&1)"; then fail "bad checksum: the update should fail"; fi
echo "$out"
grep -q "SHA-256 checksum of the download does not match" <<<"$out" || fail "bad checksum: no clear message"
[ "$(wp plugin get ru-bad-plugin --field=version)" = "1.0.0" ] || fail "bad checksum: the plugin was updated anyway"

echo "== WP-CLI"
wp repoupdater check --force
wp repoupdater check ru-beta-plugin
[ "$(wp repoupdater list --format=json | php -r '
	$rows = array_column( json_decode( stream_get_contents( STDIN ), true ), null, "slug" );
	echo $rows["ru-test-plugin"]["status"], " ", $rows["ru-beta-plugin"]["channel"], " ", $rows["ru-bad-plugin"]["status"];
')" = "up-to-date beta update-available" ] || fail "wp repoupdater list: unexpected output"
if wp repoupdater check no-such-plugin 2>/dev/null; then fail "check: an unknown slug must be an error"; fi

echo "== Theme"
wp theme install "$build/ru-test-theme-1.0.0.zip" --activate >/dev/null
check_updates
theme_offer="$(wp eval '$u = get_site_transient( "update_themes" ); echo $u->response["ru-test-theme"]["new_version"] ?? "none";')"
echo "theme: $theme_offer"
[ "$theme_offer" = "1.1.0" ] || fail "theme: expected 1.1.0 to be offered, got '$theme_offer'"
wp theme update ru-test-theme
theme_version="$(wp theme get ru-test-theme --field=version)"
echo "ru-test-theme: $theme_version (active theme: $(wp option get stylesheet))"
[ "$theme_version" = "1.1.0" ] || fail "theme: expected 1.1.0 after update, got '$theme_version'"
[ "$(wp option get stylesheet)" = "ru-test-theme" ] || fail "theme: no longer the active theme"
[ -f wp-content/themes/ru-test-theme/style.css ] || fail "theme: not in folder ru-test-theme/"
[ ! -e wp-content/themes/ru-test-theme-1.1.0 ] || fail "theme: release folder was not renamed"

echo "== Checking debug.log"
if [ -s wp-content/debug.log ]; then
	cat wp-content/debug.log >&2
	fail "debug.log is not empty"
fi

echo "== Cleaning up"
wp theme activate "$previous_theme" >/dev/null
wp theme delete ru-test-theme >/dev/null
wp plugin deactivate "${slugs[@]}" --quiet
wp plugin delete "${slugs[@]}" >/dev/null
wp eval '\RepoUpdater\Plugin::instance()->tokens()->delete( "repoupdater-e2e/ru-private-plugin" );'
wp option delete repoupdater_e2e_log >/dev/null
echo "OK: public, private and beta plugins and a theme updated through RepoUpdater; the token never left api.github.com."
