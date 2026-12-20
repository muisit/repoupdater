<?php
/**
 * Plugin Name:       RepoUpdater
 * Plugin URI:        https://github.com/muisit/repoupdater
 * Description:       Update your own plugins and themes from GitHub releases instead of wordpress.org.
 * Version:           1.0.0
 * Requires at least: 6.1
 * Requires PHP:      8.1
 * Tested up to:      7.2
 * Author:            muisit
 * License:           Apache-2.0
 * License URI:       https://www.apache.org/licenses/LICENSE-2.0
 * Text Domain:       repoupdater
 * Domain Path:       /languages
 * Update URI:        https://github.com/muisit/repoupdater
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'REPOUPDATER_VERSION', '1.0.0' );
define( 'REPOUPDATER_FILE', __FILE__ );
define( 'REPOUPDATER_DIR', __DIR__ );

$repoupdater_autoload = __DIR__ . '/vendor/autoload.php';
if ( ! is_readable( $repoupdater_autoload ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			echo '<div class="notice notice-error"><p>'
				. esc_html__( 'RepoUpdater is not installed correctly: vendor/autoload.php is missing. Install it from a release zip or run "composer install".', 'repoupdater' )
				. '</p></div>';
		}
	);
	return;
}
require_once $repoupdater_autoload;
unset( $repoupdater_autoload );

// Dependencies prefixed by Strauss (Parsedown), see composer.json.
if ( is_readable( __DIR__ . '/vendor-prefixed/autoload.php' ) ) {
	require_once __DIR__ . '/vendor-prefixed/autoload.php';
}

\RepoUpdater\Plugin::instance()->boot();
