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

Optional headers: `Release Asset: my-plugin-*.zip` (which asset to install; default
`my-plugin.zip` or the only zip) and `Update Channel: beta` (also offer pre-releases).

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

The token is only ever sent to `api.github.com`, never to the storage host GitHub redirects
downloads to. Storing tokens encrypted in the database from wp-admin comes in a later version.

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

### WordPress test site (wp-env)

```bash
npm install
npm run env:start   # WordPress 7.2 on http://localhost:8888 (admin / password)
npm run smoke       # activate the plugin and fail on any notice in debug.log
npm run e2e         # update a test plugin 1.0.0 → 1.1.0 through RepoUpdater
npm run env:stop
```

The E2E test does not call GitHub: the must-use plugin `tests/e2e/mock-github.php` answers
requests for the fictional repository `repoupdater-e2e/ru-test-plugin` with fixtures that
`tests/e2e/build-fixtures.py` builds. All other requests pass through unchanged.
