<?php
/**
 * A plugin (later also theme) that RepoUpdater manages.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Package;

/**
 * Immutable description of an installed package with a GitHub Update URI.
 */
final class Package {

	public const TYPE_PLUGIN = 'plugin';
	public const TYPE_THEME  = 'theme';

	public const CHANNEL_STABLE = 'stable';
	public const CHANNEL_BETA   = 'beta';

	/**
	 * Constructor.
	 *
	 * @param string      $type          One of the TYPE_* constants.
	 * @param string      $id            Plugin basename ("my-plugin/my-plugin.php") or theme stylesheet ("my-theme").
	 * @param string      $slug          Directory name ("my-plugin", "my-theme").
	 * @param string      $name          Human readable name.
	 * @param string      $version       Installed version.
	 * @param RepoUrl     $repo          Source repository.
	 * @param string      $update_uri    The raw Update URI header.
	 * @param string      $channel       One of the CHANNEL_* constants.
	 * @param string|null $asset_pattern Release asset file name pattern, or null for the default.
	 * @param string      $requires      Minimum WordPress version, may be empty.
	 * @param string      $requires_php  Minimum PHP version, may be empty.
	 * @param string      $tested        Tested up to WordPress version, may be empty.
	 */
	public function __construct(
		public readonly string $type,
		public readonly string $id,
		public readonly string $slug,
		public readonly string $name,
		public readonly string $version,
		public readonly RepoUrl $repo,
		public readonly string $update_uri,
		public readonly string $channel = self::CHANNEL_STABLE,
		public readonly ?string $asset_pattern = null,
		public readonly string $requires = '',
		public readonly string $requires_php = '',
		public readonly string $tested = ''
	) {
	}

	/**
	 * Builds a package from plugin header data as returned by get_plugins().
	 *
	 * @param string               $plugin_file Plugin basename.
	 * @param array<string, mixed> $data        Plugin header data.
	 * @return self|null Null when the plugin has no usable GitHub Update URI.
	 */
	public static function from_plugin_data( string $plugin_file, array $data ): ?self {
		// Single-file plugins in the plugins root cannot be installed from a zip with a folder.
		$slug = dirname( str_replace( '\\', '/', $plugin_file ) );
		return self::from_data( self::TYPE_PLUGIN, $plugin_file, $slug, $data );
	}

	/**
	 * Builds a package from theme header data (see PackageRegistry::theme_headers()).
	 *
	 * @param string               $stylesheet Theme directory name.
	 * @param array<string, mixed> $data       Theme header data.
	 * @return self|null Null when the theme has no usable GitHub Update URI.
	 */
	public static function from_theme_data( string $stylesheet, array $data ): ?self {
		return self::from_data( self::TYPE_THEME, $stylesheet, $stylesheet, $data );
	}

	/**
	 * Unique key across types, e.g. "plugin:my-plugin/my-plugin.php" or "theme:my-theme".
	 */
	public function key(): string {
		return $this->type . ':' . $this->id;
	}

	/**
	 * The file that must exist in the package folder: the plugin's main file, or style.css.
	 */
	public function main_file(): string {
		return self::TYPE_THEME === $this->type ? 'style.css' : basename( $this->id );
	}

	/**
	 * Whether this is a theme.
	 */
	public function is_theme(): bool {
		return self::TYPE_THEME === $this->type;
	}

	/**
	 * Shared construction for plugins and themes.
	 *
	 * @param string               $type One of the TYPE_* constants.
	 * @param string               $id   Plugin basename or theme stylesheet.
	 * @param string               $slug Directory name.
	 * @param array<string, mixed> $data Header data.
	 */
	private static function from_data( string $type, string $id, string $slug, array $data ): ?self {
		$update_uri = self::header( $data, 'UpdateURI' );
		$repo       = RepoUrl::parse( $update_uri );
		if ( null === $repo ) {
			return null;
		}

		if ( '.' === $slug || '..' === $slug || 1 !== preg_match( '/^[A-Za-z0-9._-]+$/', $slug ) ) {
			return null;
		}

		$channel = strtolower( self::header( $data, 'Update Channel' ) );
		if ( self::CHANNEL_BETA !== $channel ) {
			$channel = self::CHANNEL_STABLE;
		}

		$asset_pattern = self::header( $data, 'Release Asset' );

		return new self(
			$type,
			$id,
			$slug,
			self::header( $data, 'Name' ),
			self::header( $data, 'Version' ),
			$repo,
			$update_uri,
			$channel,
			'' === $asset_pattern ? null : $asset_pattern,
			self::header( $data, 'RequiresWP' ),
			self::header( $data, 'RequiresPHP' ),
			self::header( $data, 'Tested up to' )
		);
	}

	/**
	 * Reads a header as a trimmed string.
	 *
	 * @param array<string, mixed> $data Header data.
	 * @param string               $key  Header key.
	 */
	private static function header( array $data, string $key ): string {
		$value = $data[ $key ] ?? '';
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}
}
