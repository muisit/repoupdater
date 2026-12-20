<?php
/**
 * Tells WordPress about new versions on GitHub.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Updater;

use RepoUpdater\GitHub\ProviderInterface;
use RepoUpdater\GitHub\Release;
use RepoUpdater\GitHub\ReleaseMetadata;
use RepoUpdater\Package\Package;
use RepoUpdater\Package\PackageRegistry;

/**
 * Answers WordPress' update_plugins_github.com filter.
 */
class UpdateChecker {

	/**
	 * Whether the current request asked for a fresh check.
	 *
	 * @var bool
	 */
	private bool $force = false;

	/**
	 * Constructor.
	 *
	 * @param PackageRegistry   $registry Managed packages.
	 * @param ProviderInterface $provider Update source.
	 */
	public function __construct(
		private readonly PackageRegistry $registry,
		private readonly ProviderInterface $provider
	) {
	}

	/**
	 * Registers the hooks.
	 */
	public function register(): void {
		add_filter( 'update_plugins_github.com', array( $this, 'filter_plugin_update' ), 10, 4 );
		add_filter( 'update_themes_github.com', array( $this, 'filter_theme_update' ), 10, 4 );
		// Before wp_update_plugins(), which runs on the same action at priority 10.
		add_action( 'load-update-core.php', array( $this, 'detect_force_check' ), 1 );
	}

	/**
	 * Bypasses the release cache when the user clicks "Check again" on Dashboard → Updates.
	 */
	public function detect_force_check(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only flag, as in WordPress core; it only skips our cache.
		if ( ! empty( $_GET['force-check'] ) && ( current_user_can( 'update_plugins' ) || current_user_can( 'update_themes' ) ) ) {
			$this->force = true;
		}
	}

	/**
	 * Supplies update data for a plugin whose Update URI points to github.com.
	 *
	 * @param mixed $update      Update data from an earlier filter, or false.
	 * @param mixed $plugin_data Plugin header data.
	 * @param mixed $plugin_file Plugin basename.
	 * @param mixed $locales     Installed locales (unused).
	 * @return mixed Update data array, or $update unchanged.
	 */
	public function filter_plugin_update( $update, $plugin_data, $plugin_file, $locales = array() ) {
		unset( $locales );
		if ( ! empty( $update ) || ! is_array( $plugin_data ) || ! is_string( $plugin_file ) ) {
			return $update;
		}

		try {
			$package = $this->registry->from_plugin_data( $plugin_file, $plugin_data );
			$release = null === $package ? null : $this->provider->latest_release( $package, $this->force );
			if ( null === $package || null === $release ) {
				return $update;
			}
			$metadata = $this->metadata( $package, $release );

			return array(
				'slug'         => $package->slug,
				'version'      => $release->version,
				'url'          => $package->repo->html_url(),
				'package'      => $this->provider->package_url( $package, $release ),
				'tested'       => '' !== $metadata->tested ? $metadata->tested : $package->tested,
				'requires'     => '' !== $metadata->requires ? $metadata->requires : $package->requires,
				'requires_php' => '' !== $metadata->requires_php ? $metadata->requires_php : $package->requires_php,
				'icons'        => array(),
				'banners'      => array(),
				'banners_rtl'  => array(),
				'translations' => array(),
			);
		} catch ( \Throwable $e ) {
			// An update check must never break wp-admin.
			return $update;
		}//end try
	}

	/**
	 * Supplies update data for a theme whose Update URI points to github.com.
	 *
	 * WordPress passes only a few headers here, so the theme is read again for RepoUpdater's own headers.
	 *
	 * @param mixed $update           Update data from an earlier filter, or false.
	 * @param mixed $theme_data       Theme data (Name, Version, UpdateURI, ...).
	 * @param mixed $theme_stylesheet Theme directory.
	 * @param mixed $locales          Installed locales (unused).
	 * @return mixed Update data array, or $update unchanged.
	 */
	public function filter_theme_update( $update, $theme_data, $theme_stylesheet, $locales = array() ) {
		unset( $locales );
		if ( ! empty( $update ) || ! is_array( $theme_data ) || ! is_string( $theme_stylesheet ) ) {
			return $update;
		}

		try {
			$package = $this->registry->theme( $theme_stylesheet );
			$release = null === $package ? null : $this->provider->latest_release( $package, $this->force );
			if ( null === $package || null === $release ) {
				return $update;
			}
			$metadata = $this->metadata( $package, $release );

			return array(
				'theme'        => $package->id,
				'version'      => $release->version,
				// Opened by WordPress in an iframe ("View version x details"); GitHub refuses to be framed.
				'url'          => self::details_url( $package->key() ),
				'package'      => $this->provider->package_url( $package, $release ),
				'requires'     => '' !== $metadata->requires ? $metadata->requires : $package->requires,
				'requires_php' => '' !== $metadata->requires_php ? $metadata->requires_php : $package->requires_php,
				'translations' => array(),
			);
		} catch ( \Throwable $e ) {
			return $update;
		}//end try
	}

	/**
	 * Metadata of a release, only fetched when it is an update: for the installed version its own headers are right.
	 *
	 * @param Package $package The package.
	 * @param Release $release The release.
	 */
	private function metadata( Package $package, Release $release ): ReleaseMetadata {
		return version_compare( $release->version, $package->version, '>' )
			? $this->provider->metadata( $package, $release )
			: new ReleaseMetadata();
	}

	/**
	 * URL of RepoUpdater's details page for a package (README and changelog), suitable for an iframe.
	 *
	 * @param string $key Package::key().
	 */
	public static function details_url( string $key ): string {
		return add_query_arg(
			array(
				'action'  => InfoProvider::DETAILS_ACTION,
				'package' => rawurlencode( $key ),
			),
			admin_url( 'admin-post.php' )
		);
	}
}
