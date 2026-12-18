# RepoUpdater

WordPress plugin to update your own plugins and themes from GitHub releases instead of wordpress.org.

> Under development. See [PLAN.md](PLAN.md) for the design and roadmap.

## Requirements

- WordPress 6.1 or later (developed and tested on 7.2)
- PHP 8.1 or later
- Single site; multisite is not supported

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
