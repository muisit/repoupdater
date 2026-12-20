<?php
/**
 * PHPUnit bootstrap for unit tests (no WordPress loaded; WP functions are mocked with Brain Monkey).
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once dirname( __DIR__ ) . '/vendor-prefixed/autoload.php';
require_once __DIR__ . '/stubs/wordpress.php';
require_once __DIR__ . '/stubs/wp-cli.php';

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', '/tmp/wordpress/' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress core constant.
}
if ( ! defined( 'REPOUPDATER_FILE' ) ) {
	define( 'REPOUPDATER_FILE', dirname( __DIR__ ) . '/repoupdater.php' );
}
