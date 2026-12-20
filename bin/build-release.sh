#!/usr/bin/env bash
# Builds the release assets of a WordPress plugin or theme in dist/:
#
#   <slug>.zip          one folder <slug>/ with the committed files, without those marked
#                       export-ignore in .gitattributes, plus the BUILD_PATHS (without
#                       the documentation and tooling files of bundled packages)
#   <slug>.zip.sha256   its checksum
#   info.json           requirements (from the headers) and checksum, read by RepoUpdater
#
# Part of the release template, see "Releasing your own plugins and themes" in README.md.
#
# Usage: bin/build-release.sh [version or tag]
#   With a version, the build fails unless it equals the Version header.
#
# Settings (environment variables):
#   SLUG           folder name of the plugin or theme (default: name of the repository folder)
#   BUILD_COMMAND  run in a clean checkout before packing
#                  (default: composer install without dev packages, if there is a composer.json)
#   BUILD_PATHS    generated, uncommitted paths to add to the zip (default: "vendor vendor-prefixed")
#
# Only committed files end up in the zip. Needs git, zip and php (and composer or docker, if
# there is a composer.json).
set -euo pipefail

root="$(git rev-parse --show-toplevel)"
cd "$root"
slug="${SLUG:-$(basename "$root")}"
expected="${1:-}"
expected="${expected#[vV]}"
build_paths="${BUILD_PATHS-vendor vendor-prefixed}"
if [ -z "${BUILD_COMMAND+set}" ]; then
	BUILD_COMMAND=""
	if [ -f composer.json ]; then
		composer=composer
		if ! command -v composer >/dev/null || ! php -r 'exit( extension_loaded( "mbstring" ) ? 0 : 1 );'; then
			echo "No usable local Composer (it needs PHP with mbstring); using Docker." >&2
			composer="docker run --rm -u $(id -u):$(id -g) -e COMPOSER_HOME=/tmp/composer -v \"\$PWD\":/app -w /app composer:2 composer"
		fi
		BUILD_COMMAND="$composer install --no-dev --optimize-autoloader --no-interaction --no-progress"
	fi
fi

fail() { echo "Error: $*" >&2; exit 1; }
[[ "$slug" =~ ^[A-Za-z0-9._-]+$ ]] || fail "invalid slug '$slug'"

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
package="$work/package/$slug"
mkdir -p "$package"

# The main file: style.css of a theme, or the PHP file with the plugin header.
git archive HEAD | tar -x -C "$package"
main=""
if [ -f "$package/style.css" ] && grep -qiE '^[ \t/*#@]*Theme Name:' "$package/style.css"; then
	main="$package/style.css"
else
	for file in "$package"/*.php; do
		if [ -f "$file" ] && head -c 8192 "$file" | grep -iE '^[ \t/*#@]*Plugin Name:' >/dev/null; then
			main="$file"
			break
		fi
	done
fi
[ -n "$main" ] || fail "no plugin main file or theme style.css found in the root of the repository"

header() {
	head -c 8192 "$main" | tr -d '\r' | sed -nE "s/^[ \t\/*#@]*$1:[ \t]*(.*)$/\1/Ip" | head -n 1 | sed -E 's/[ \t]*(\*\/.*)?$//'
}
version="$(header 'Version')"
[ -n "$version" ] || fail "no Version header in $(basename "$main")"
if [ -n "$expected" ] && [ "$version" != "$expected" ]; then
	fail "the tag says $expected, but $(basename "$main") says version $version"
fi
header 'Update URI' | grep -q '^https://github\.com/' || fail "no GitHub 'Update URI' header in $(basename "$main")"

if [ -n "$BUILD_COMMAND" ]; then
	# A clean checkout, so your working copy (with dev packages) stays as it is.
	git clone --quiet --depth 1 "file://$root" "$work/source"
	(cd "$work/source" && bash -euo pipefail -c "$BUILD_COMMAND")
	for path in $build_paths; do
		if [ -e "$work/source/$path" ]; then
			mkdir -p "$(dirname "$package/$path")"
			rm -rf "${package:?}/$path"
			cp -R "$work/source/$path" "$package/$path"
			# Documentation and tooling of bundled packages. Licenses stay: they must be distributed.
			find "$package/$path" \( -name .github -o -iname 'readme*.md' -o -iname 'changelog*.md' \
				-o -name composer.json -o -name composer.lock -o -name .gitignore -o -name .gitattributes \
				-o -name 'phpunit.xml*' -o -name 'phpstan*.neon*' \) -prune -exec rm -rf {} +
		fi
	done
fi

rm -rf dist
mkdir dist
(cd "$work/package" && zip -qrX "$root/dist/$slug.zip" "$slug")
cd dist
sha256sum "$slug.zip" > "$slug.zip.sha256"

INFO_VERSION="$version" \
INFO_REQUIRES="$(header 'Requires at least')" \
INFO_REQUIRES_PHP="$(header 'Requires PHP')" \
INFO_TESTED="$(header 'Tested up to')" \
INFO_SHA256="$(cut -d ' ' -f 1 "$slug.zip.sha256")" \
	php -r '
		$info = array();
		foreach ( array( "version", "requires", "requires_php", "tested", "sha256" ) as $key ) {
			$value = (string) getenv( "INFO_" . strtoupper( $key ) );
			if ( "" !== $value ) {
				$info[ $key ] = $value;
			}
		}
		echo json_encode( $info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ), "\n";
	' > info.json

echo "Built $slug $version:"
ls -l
cat info.json
