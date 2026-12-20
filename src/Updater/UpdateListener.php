<?php
/**
 * Reacts to finished updates.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Updater;

use RepoUpdater\Package\Package;
use RepoUpdater\Package\PackageRegistry;
use RepoUpdater\Storage\Log;

/**
 * Logs completed updates of managed plugins and themes and fires repoupdater/updated.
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
	 * @param mixed $hook_extra Details: type (plugin/theme), action, plugin(s) or theme(s).
	 */
	public function on_complete( $upgrader, $hook_extra ): void {
		if ( ! is_array( $hook_extra ) || 'update' !== ( $hook_extra['action'] ?? '' ) ) {
			return;
		}
		$type = $hook_extra['type'] ?? '';
		if ( Package::TYPE_PLUGIN !== $type && Package::TYPE_THEME !== $type ) {
			return;
		}

		// "plugins" / "themes" for bulk updates, "plugin" / "theme" for single ones.
		$ids = isset( $hook_extra[ $type . 's' ] ) && is_array( $hook_extra[ $type . 's' ] ) ? $hook_extra[ $type . 's' ] : array();
		if ( isset( $hook_extra[ $type ] ) && is_string( $hook_extra[ $type ] ) ) {
			$ids[] = $hook_extra[ $type ];
		}

		// Read the headers fresh: the files just changed.
		if ( Package::TYPE_THEME === $type ) {
			wp_clean_themes_cache( false );
		} else {
			wp_clean_plugins_cache( false );
		}

		foreach ( array_unique( $ids ) as $id ) {
			$package = is_string( $id ) ? $this->registry->find( $type, $id ) : null;
			if ( null === $package ) {
				continue;
			}
			/* translators: 1: plugin or theme name, 2: version. */
			$this->log->info( $package->repo->full_name(), sprintf( __( 'Updated %1$s to version %2$s.', 'repoupdater' ), $package->name, $package->version ) );

			/**
			 * Fires after a RepoUpdater-managed plugin or theme was updated.
			 *
			 * @param \RepoUpdater\Package\Package $package The package, with its new version.
			 */
			do_action( 'repoupdater/updated', $package );
		}
	}
}
