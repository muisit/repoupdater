<?php
/**
 * Marks managed plugins on the plugins screen.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Admin;

use RepoUpdater\Package\PackageRegistry;

/**
 * Adds "Updates via GitHub: owner/repo" to the row meta of managed plugins.
 */
class ListBadges {

	/**
	 * Constructor.
	 *
	 * @param PackageRegistry $registry Managed packages.
	 */
	public function __construct( private readonly PackageRegistry $registry ) {
	}

	/**
	 * Registers the hooks.
	 */
	public function register(): void {
		add_filter( 'plugin_row_meta', array( $this, 'filter_row_meta' ), 10, 2 );
	}

	/**
	 * Filter callback.
	 *
	 * @param mixed $meta        Row meta links.
	 * @param mixed $plugin_file Plugin basename.
	 * @return mixed
	 */
	public function filter_row_meta( $meta, $plugin_file ) {
		if ( ! is_array( $meta ) || ! is_string( $plugin_file ) ) {
			return $meta;
		}
		$package = $this->registry->plugin( $plugin_file );
		if ( null === $package ) {
			return $meta;
		}

		$meta[] = sprintf(
			'<span class="repoupdater-badge">%1$s <a href="%2$s" target="_blank" rel="noopener noreferrer">%3$s</a></span>',
			esc_html__( 'Updates via GitHub:', 'repoupdater' ),
			esc_url( $package->repo->html_url() ),
			esc_html( $package->repo->full_name() )
		);
		return $meta;
	}
}
