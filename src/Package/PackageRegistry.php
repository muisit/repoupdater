<?php
/**
 * Finds the installed packages that RepoUpdater manages.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Package;

/**
 * Knows which installed plugins have a GitHub Update URI.
 */
class PackageRegistry {

	/**
	 * Extra plugin headers RepoUpdater reads.
	 */
	public const EXTRA_HEADERS = array( 'Release Asset', 'Update Channel', 'Tested up to' );

	/**
	 * Adds RepoUpdater's headers to the ones WordPress reads from plugin files.
	 *
	 * Hooked to extra_plugin_headers.
	 *
	 * @param mixed $headers Header names from other plugins.
	 * @return array<int|string, mixed>
	 */
	public function add_extra_headers( $headers ): array {
		$headers = is_array( $headers ) ? $headers : array();
		foreach ( self::EXTRA_HEADERS as $header ) {
			if ( ! in_array( $header, $headers, true ) ) {
				$headers[] = $header;
			}
		}
		return $headers;
	}

	/**
	 * Returns the managed package for a plugin, using header data WordPress already loaded.
	 *
	 * @param string               $plugin_file Plugin basename.
	 * @param array<string, mixed> $plugin_data Plugin header data.
	 */
	public function from_plugin_data( string $plugin_file, array $plugin_data ): ?Package {
		return Package::from_plugin_data( $plugin_file, $plugin_data );
	}

	/**
	 * Looks up a managed plugin by its basename.
	 *
	 * @param string $plugin_file Plugin basename.
	 */
	public function plugin( string $plugin_file ): ?Package {
		$plugins = $this->installed_plugins();
		if ( ! isset( $plugins[ $plugin_file ] ) ) {
			return null;
		}
		return Package::from_plugin_data( $plugin_file, $plugins[ $plugin_file ] );
	}

	/**
	 * Returns all managed plugins, keyed by basename.
	 *
	 * @return array<string, Package>
	 */
	public function plugins(): array {
		$packages = array();
		foreach ( $this->installed_plugins() as $file => $data ) {
			$package = Package::from_plugin_data( (string) $file, $data );
			if ( null !== $package ) {
				$packages[ $package->id ] = $package;
			}
		}
		return $packages;
	}

	/**
	 * Wraps get_plugins(), which only exists in admin context by default.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected function installed_plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return get_plugins();
	}
}
