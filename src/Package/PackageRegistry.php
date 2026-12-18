<?php
/**
 * Finds the installed packages that RepoUpdater manages.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Package;

/**
 * Knows which installed plugins and themes have a GitHub Update URI.
 */
class PackageRegistry {

	/**
	 * Extra plugin and theme headers RepoUpdater reads.
	 */
	public const EXTRA_HEADERS = array( 'Release Asset', 'Update Channel', 'Tested up to' );

	/**
	 * Theme headers RepoUpdater needs, read through WP_Theme::get().
	 */
	private const THEME_HEADERS = array( 'Name', 'Version', 'UpdateURI', 'RequiresWP', 'RequiresPHP', 'Release Asset', 'Update Channel', 'Tested up to' );

	/**
	 * Adds RepoUpdater's headers to the ones WordPress reads from plugin and theme files.
	 *
	 * Hooked to extra_plugin_headers and extra_theme_headers.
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
	 * Looks up a managed theme by its stylesheet (directory name).
	 *
	 * @param string $stylesheet Theme directory.
	 */
	public function theme( string $stylesheet ): ?Package {
		$headers = $this->theme_headers( $stylesheet );
		return null === $headers ? null : Package::from_theme_data( $stylesheet, $headers );
	}

	/**
	 * Returns all managed themes, keyed by stylesheet.
	 *
	 * @return array<string, Package>
	 */
	public function themes(): array {
		$packages = array();
		foreach ( $this->installed_theme_names() as $stylesheet ) {
			$package = $this->theme( $stylesheet );
			if ( null !== $package ) {
				$packages[ $package->id ] = $package;
			}
		}
		return $packages;
	}

	/**
	 * Returns all managed plugins and themes, keyed by Package::key().
	 *
	 * @return array<string, Package>
	 */
	public function all(): array {
		$packages = array();
		foreach ( array_merge( array_values( $this->plugins() ), array_values( $this->themes() ) ) as $package ) {
			$packages[ $package->key() ] = $package;
		}
		return $packages;
	}

	/**
	 * Looks up a package by type and id.
	 *
	 * @param string $type Package::TYPE_PLUGIN or Package::TYPE_THEME.
	 * @param string $id   Plugin basename or theme stylesheet.
	 */
	public function find( string $type, string $id ): ?Package {
		return match ( $type ) {
			Package::TYPE_PLUGIN => $this->plugin( $id ),
			Package::TYPE_THEME  => $this->theme( $id ),
			default              => null,
		};
	}

	/**
	 * Looks up a package by Package::key().
	 *
	 * @param string $key "plugin:<basename>" or "theme:<stylesheet>".
	 */
	public function get( string $key ): ?Package {
		$parts = explode( ':', $key, 2 );
		return 2 === count( $parts ) ? $this->find( $parts[0], $parts[1] ) : null;
	}

	/**
	 * Finds the package an upgrader works on, from its hook_extra argument.
	 *
	 * @param mixed $hook_extra Upgrader hook_extra: contains 'plugin' or 'theme' when updating.
	 */
	public function from_hook_extra( $hook_extra ): ?Package {
		if ( ! is_array( $hook_extra ) ) {
			return null;
		}
		if ( isset( $hook_extra['plugin'] ) && is_string( $hook_extra['plugin'] ) ) {
			return $this->plugin( $hook_extra['plugin'] );
		}
		if ( isset( $hook_extra['theme'] ) && is_string( $hook_extra['theme'] ) ) {
			return $this->theme( $hook_extra['theme'] );
		}
		return null;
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

	/**
	 * Directory names of the installed themes.
	 *
	 * @return array<int, string>
	 */
	protected function installed_theme_names(): array {
		return array_map( 'strval', array_keys( wp_get_themes() ) );
	}

	/**
	 * Header data of an installed theme, or null when it does not exist.
	 *
	 * @param string $stylesheet Theme directory.
	 * @return array<string, mixed>|null
	 */
	protected function theme_headers( string $stylesheet ): ?array {
		$theme = wp_get_theme( $stylesheet );
		if ( ! $theme->exists() ) {
			return null;
		}
		$headers = array();
		foreach ( self::THEME_HEADERS as $header ) {
			$value              = $theme->get( $header );
			$headers[ $header ] = is_string( $value ) ? $value : '';
		}
		return $headers;
	}
}
