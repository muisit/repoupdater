<?php
/**
 * Removes RepoUpdater's data when the plugin is deleted.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Options, transients and tokens are added in later phases; their cleanup goes here.
