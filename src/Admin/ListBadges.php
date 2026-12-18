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
 * Adds "Updates via GitHub: owner/repo" to managed plugins (row meta) and themes (details overlay).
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
		add_filter( 'wp_prepare_themes_for_js', array( $this, 'filter_themes_for_js' ) );
	}

	/**
	 * Filter callback: adds the badge to the description in the theme details overlay.
	 *
	 * Themes.php has no row meta; the description is rendered as HTML ({{{ data.description }}}).
	 *
	 * @param mixed $themes Prepared themes, keyed by stylesheet.
	 * @return mixed
	 */
	public function filter_themes_for_js( $themes ) {
		if ( ! is_array( $themes ) ) {
			return $themes;
		}
		foreach ( $themes as $stylesheet => $data ) {
			if ( ! is_array( $data ) ) {
				continue;
			}
			$package = $this->registry->theme( (string) $stylesheet );
			if ( null === $package ) {
				continue;
			}
			$themes[ $stylesheet ]['description'] = ( isset( $data['description'] ) && is_string( $data['description'] ) ? $data['description'] : '' )
				. '</p><p class="repoupdater-badge">' . $this->badge( $package );
		}
		return $themes;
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

		$meta[] = '<span class="repoupdater-badge">' . $this->badge( $package ) . '</span>';
		return $meta;
	}

	/**
	 * "Updates via GitHub: owner/repo" with a link to the repository.
	 *
	 * @param \RepoUpdater\Package\Package $package The package.
	 */
	private function badge( \RepoUpdater\Package\Package $package ): string {
		return sprintf(
			'%1$s <a href="%2$s" target="_blank" rel="noopener noreferrer">%3$s</a>',
			esc_html__( 'Updates via GitHub:', 'repoupdater' ),
			esc_url( $package->repo->html_url() ),
			esc_html( $package->repo->full_name() )
		);
	}
}
