#!/usr/bin/env bash
# Sets the version of the plugin or theme, commits that, and adds the matching tag.
#
# Usage: bin/release.sh <version|patch|minor|major> [--push]
#
#   bin/release.sh patch          1.0.0 -> 1.0.1
#   bin/release.sh 1.1.0-beta.1   an exact version; with a hyphen it becomes a pre-release
#   bin/release.sh 1.0.0          the current version: only adds the tag
#
# Updates the Version header and, in the same file, a define( '..._VERSION', '...' ).
# Without --push everything stays local. Pushing the tag starts .github/workflows/release.yml.
set -euo pipefail

cd "$(git rev-parse --show-toplevel)"
fail() { echo "Error: $*" >&2; exit 1; }

target=""
push=false
for arg in "$@"; do
	case "$arg" in
		--push) push=true ;;
		-*) fail "unknown option $arg" ;;
		*) [ -z "$target" ] || fail "give one version"; target="$arg" ;;
	esac
done
[ -n "$target" ] || fail "usage: bin/release.sh <version|patch|minor|major> [--push]"

branch="$(git symbolic-ref --quiet --short HEAD)" || fail "not on a branch"
[ -z "$(git status --porcelain)" ] || fail "there are uncommitted changes; commit them first"

main="$(git grep -lIiE '^[ 	/*#@]*(Plugin|Theme) Name:' -- ':(glob)*.php' ':(glob)style.css' | head -n 1 || true)"
[ -n "$main" ] || fail "no plugin main file or theme style.css found"
current="$(sed -nE 's/^[ \t\/*#@]*Version:[ \t]*([^ \t\r]+).*$/\1/Ip' "$main" | head -n 1)"
[ -n "$current" ] || fail "no Version header in $main"

case "$target" in
	patch|minor|major)
		[[ "$current" =~ ^([0-9]+)\.([0-9]+)\.([0-9]+)$ ]] || fail "cannot raise '$current' automatically; give the exact version"
		x="${BASH_REMATCH[1]}" y="${BASH_REMATCH[2]}" z="${BASH_REMATCH[3]}"
		case "$target" in
			patch) new="$x.$y.$((z + 1))" ;;
			minor) new="$x.$((y + 1)).0" ;;
			major) new="$((x + 1)).0.0" ;;
		esac
		;;
	*) new="${target#[vV]}" ;;
esac
[[ "$new" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]] || fail "'$new' is not a version like 1.2.3 or 1.2.3-beta.1"
php -r 'exit( version_compare( $argv[1], $argv[2], ">=" ) ? 0 : 1 );' "$new" "$current" || fail "$new is lower than the current version $current"

tag="v$new"
if git rev-parse --quiet --verify "refs/tags/$tag" >/dev/null; then fail "tag $tag already exists"; fi

if [ "$new" != "$current" ]; then
	old="${current//./\\.}"
	sed -i -E \
		-e "s/^([ \t\/*#@]*Version:[ \t]*)$old([ \t\r]*)$/\1$new\2/I" \
		-e "s/(define\([ \t]*['\"][A-Za-z0-9_]*VERSION['\"][ \t]*,[ \t]*['\"])$old(['\"])/\1$new\2/" "$main"
	git diff --quiet -- "$main" && fail "could not change the version in $main"
	git --no-pager diff -U0 -- "$main"
	git commit --quiet -m "Version $new" -- "$main"
fi
git tag -a "$tag" -m "Version $new"
echo "Created tag $tag on $branch ($current -> $new)."

if $push; then
	git push --atomic origin "$branch" "refs/tags/$tag"
else
	echo "Publish it with: git push --atomic origin $branch $tag"
	echo "Or undo it with: git tag -d $tag$([ "$new" = "$current" ] || echo ' && git reset --hard HEAD~1')"
fi
