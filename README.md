# RepoUpdater

WordPress plugin to update your own plugins and themes from GitHub releases instead of wordpress.org.

> Under development. See [PLAN.md](PLAN.md) for the design and roadmap.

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
pre-releases).

The zip may contain the files in a folder with any name (e.g. `my-plugin-1.2.3/`) or
directly in its root; RepoUpdater installs them in the existing folder. It must contain the
plugin's main file, or a theme's `style.css`.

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

## Development

The PHP tooling runs in Docker, so your local PHP version and extensions do not matter.

```bash
bin/dev composer install   # install dependencies
bin/dev check              # PHPCS + PHPStan + PHPUnit on PHP 8.1
bin/dev lint | analyse | test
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
npm run e2e         # update a public and a private test plugin and a test theme through RepoUpdater
npm run e2e:ui      # click through every tab of Settings → RepoUpdater
npm run env:stop
```

The E2E test does not call GitHub: the must-use plugin `tests/e2e/mock-github.php` answers
requests for the fictional repository `repoupdater-e2e/ru-test-plugin` with fixtures that
`tests/e2e/build-fixtures.py` builds. All other requests pass through unchanged.
