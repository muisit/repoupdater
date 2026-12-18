<?php
/**
 * Reacts to finished updates.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Updater;

use RepoUpdater\Package\PackageRegistry;
use RepoUpdater\Storage\Log;

/**
 * Logs completed updates of managed plugins and fires repoupdater/updated.
 */
class UpdateListener {

	/**
	 * Constructor.
	 *
	 * @param PackageRegistry $registry Managed packages.
	 * @param Log             $log      Activity log.
	 */
	public function __construct(
		private readonly PackageRegistry $registry,
		private readonly Log $log
	) {
	}

	/**
	 * Registers the hooks.
	 */
	public function register(): void {
		add_action( 'upgrader_process_complete', array( $this, 'on_complete' ), 10, 2 );
	}

	/**
	 * Action callback.
	 *
	 * @param mixed $upgrader   The upgrader.
	 * @param mixed $hook_extra Details: type, action, plugins.
	 */
	public function on_complete( $upgrader, $hook_extra ): void {
		if ( ! is_array( $hook_extra ) || 'plugin' !== ( $hook_extra['type'] ?? '' ) || 'update' !== ( $hook_extra['action'] ?? '' ) ) {
			return;
		}

		$plugins = isset( $hook_extra['plugins'] ) && is_array( $hook_extra['plugins'] ) ? $hook_extra['plugins'] : array();
		if ( isset( $hook_extra['plugin'] ) && is_string( $hook_extra['plugin'] ) ) {
			$plugins[] = $hook_extra['plugin'];
		}

		// Read the headers fresh: the files just changed.
		wp_clean_plugins_cache( false );

		foreach ( array_unique( $plugins ) as $plugin_file ) {
			$package = is_string( $plugin_file ) ? $this->registry->plugin( $plugin_file ) : null;
			if ( null === $package ) {
				continue;
			}
			$this->log->info( $package->repo->full_name(), sprintf( 'Updated %s to version %s.', $package->name, $package->version ) );

			/**
			 * Fires after RepoUpdater-managed plugin was updated.
			 *
			 * @param \RepoUpdater\Package\Package $package The package, with its new version.
			 */
			do_action( 'repoupdater/updated', $package );
		}
	}
}
