# RepoUpdater

WordPress plugin to update your own plugins and themes from GitHub releases instead of wordpress.org.

See [PLAN.md](PLAN.md) for the design (in Dutch). The admin screens are available in English and Dutch.

Install `repoupdater.zip` from the [latest release](https://github.com/muisit/repoupdater/releases/latest).
After that, RepoUpdater updates itself the same way it updates your own plugins.

## Requirements

- WordPress 6.1 or later (developed and tested on 7.2)
- PHP 8.1 or later
- Single site; multisite is not supported

## Usage

Add an `Update URI` header to your plugin's main file, and attach the plugin zip to each
GitHub release (tag `v1.2.3` or `1.2.3`):

```php
/**
 * Plugin Name: My Plugin
 * Version:     1.2.3
 * Update URI:  https://github.com/acme/my-plugin
 */
```

For a theme, put the same header in `style.css`:

```css
/*
Theme Name: My Theme
Version:    1.2.3
Update URI: https://github.com/acme/my-theme
*/
```

Optional headers: `Release Asset: my-plugin-*.zip` (which asset to install; default
`my-plugin.zip` / `my-theme.zip` or the only zip) and `Update Channel: beta` (also offer
releases that are marked as pre-release on GitHub).

The zip may contain the files in a folder with any name (e.g. `my-plugin-1.2.3/`) or
directly in its root; RepoUpdater installs them in the existing folder. It must contain the
plugin's main file, or a theme's `style.css`.

### Requirements and checksums

A release can have two more assets. Both are optional, but recommended:

- `info.json` tells WordPress the requirements of the *new* version, so it does not offer an
  update the site cannot run. Without it, the headers of the installed version are used.

  ```json
  {
      "requires": "6.5",
      "requires_php": "8.2",
      "tested": "7.2",
      "sha256": "<SHA-256 of the zip>"
  }
  ```

- `<zip name>.sha256`, such as `my-plugin.zip.sha256`: the output of `sha256sum my-plugin.zip`.

If a release has a checksum, in either file or both, RepoUpdater verifies the zip before
installing it. It refuses the update when a checksum does not match or cannot be read.
A checksum detects damaged or mixed-up files; it does not protect against someone who can
change your releases, since they can change the checksum as well.

### Releasing your own plugins and themes

The release workflow of this repository is also a template. It builds the zip, `info.json` and
the checksum, and publishes them as a GitHub release when you push a version tag:

1. Copy [.github/workflows/release.yml](.github/workflows/release.yml) and
   [bin/build-release.sh](bin/build-release.sh) (keep it executable) to your repository.
2. In `release.yml`, set `SLUG` to the folder name of your plugin or theme if the repository has
   another name, and remove the `ci` job (and `needs: ci`) if you have no `ci.yml` that can be
   called.
3. List files that do not belong in the zip in `.gitattributes`, such as
   `/tests export-ignore`, `/bin export-ignore` and `/.github export-ignore`.
4. Change the `Version` header, commit, and push a tag with the same version. The script
   [bin/release.sh](bin/release.sh) does all of that; copy it too:

   ```bash
   bin/release.sh 1.2.3 --push
   ```

A version with a hyphen, such as `v2.0.0-beta.1`, becomes a pre-release for the beta channel.
If there is a `composer.json`, its packages are installed without dev packages. For another
build, such as npm, set `BUILD_COMMAND` and `BUILD_PATHS`; see the top of `build-release.sh`.

If you publish releases by hand, upload all files while the release is still a draft.

### Private repositories

Create a fine-grained personal access token with **Contents: read-only** on the repositories,
and add it to `wp-config.php`:

```php
// One token for all repositories on github.com:
define( 'REPOUPDATER_GITHUB_TOKEN', 'github_pat_...' );

// Or per owner / per repository (the most specific one wins):
define( 'REPOUPDATER_TOKENS', array(
	'acme'           => 'github_pat_...',
	'acme/my-plugin' => 'github_pat_...',
) );
```

Or store it in wp-admin under **Settings → RepoUpdater → Tokens**: it is tested against
GitHub, stored encrypted, and never shown again. A token in `wp-config.php` wins over one in
the database for the same scope.

The token is only ever sent to `api.github.com`, never to the storage host GitHub redirects
downloads to.

### Settings → RepoUpdater

- **Overview**: managed plugins and themes, installed and latest version, last check, errors, and
  "Check now" / "Check all now" (asks GitHub right away and refreshes the Updates screen).
- **Tokens**: add, test and delete tokens; shows which token each repository uses.
- **Settings**: how long release data is reused (1–168 hours, default 6) and a debug log.
- **Log**: the last 50 checks, downloads, updates and errors.

"View details" on the Plugins, Themes and Updates screens shows the repository's README and
the release notes, instead of asking wordpress.org. On the Themes screen, a theme's details
show "Updates via GitHub" with a link to the repository.

### WP-CLI

```bash
wp repoupdater list                       # managed plugins and themes, and their last check
wp repoupdater check [<slug>] [--force]   # check for updates; --force skips the cache
wp repoupdater token set [--repo=<owner/repo>] < token.txt
wp repoupdater token test [--repo=<owner/repo>]
```

`list` and `check` support `--format=json` and `--fields`. `check` and `token test` exit with an
error when something fails. Install updates with `wp plugin update` and `wp theme update`.

### Hooks for developers

| Hook | Type | Purpose |
|---|---|---|
| `repoupdater/release` | filter | The release to offer (`Release` or `null`), `Package` |
| `repoupdater/asset_pattern` | filter | File name pattern of the zip (or `null` for the default), `Package` |
| `repoupdater/cache_ttl` | filter | Seconds that release data is reused |
| `repoupdater/http_args` | filter | Arguments of a request to GitHub, URL |
| `repoupdater/updated` | action | After an update; gets the `Package` with its new version |

## Development

The PHP tooling runs in Docker, so your local PHP version and extensions do not matter.

```bash
bin/dev composer install   # install dependencies
bin/dev check              # PHPCS + PHPStan + PHPUnit on PHP 8.1
bin/dev lint | analyse | test
bin/dev i18n               # update languages/ after changing texts; then translate the .po and run it again
PHP_IMAGE=php:8.4-cli bin/dev test   # tests on another PHP version
```

With a local PHP 8.1+ (with the dom, mbstring and xml extensions) you can also use
`composer install` and `composer check` directly.

`composer install` also runs [Strauss](https://github.com/BrianHenryIE/strauss) (pinned
version, checksum verified, see `bin/strauss.php`). It copies Parsedown into
`vendor-prefixed/` as `RepoUpdater_Vendor_Parsedown`, so it cannot clash with another
plugin's Parsedown.

### WordPress test site (wp-env)

```bash
npm install
npm run env:start   # WordPress 7.2 on http://localhost:8888 (admin / password)
npm run smoke       # activate the plugin and fail on any notice in debug.log
npm run e2e         # update test plugins (public, private, beta, bad checksum) and a theme through RepoUpdater
npm run e2e:ui      # click through every tab of Settings → RepoUpdater
npm run e2e:self-update   # build release zips and let RepoUpdater update itself, in a separate site
npm run env:stop
```

The E2E test does not call GitHub: the must-use plugin `tests/e2e/mock-github.php` answers
requests for the fictional owner `repoupdater-e2e` with fixtures that
`tests/e2e/build-fixtures.py` builds. All other requests pass through unchanged.

Do not update RepoUpdater itself in the wp-env site: its plugin folder is your working copy, and
WordPress would replace it.

### Releasing RepoUpdater

```bash
bin/release.sh patch          # or minor, major, or an exact version such as 1.1.0-beta.1
```

This sets the version in `repoupdater.php`, commits it and adds the tag. With `--push` it also
pushes both. The release workflow runs all checks and publishes the release.
