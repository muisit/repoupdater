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

global $wpdb;

// Cached release data: transients named repoupdater_*. With an external object cache they expire on their own.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup of our own rows.
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_repoupdater_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_repoupdater_' ) . '%'
	)
);

// Encrypted GitHub tokens.
delete_option( 'repoupdater_tokens' );

// Settings and activity log.
delete_option( 'repoupdater_settings' );
delete_option( 'repoupdater_log' );
