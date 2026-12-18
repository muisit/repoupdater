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

	public const CHANNEL_STABLE = 'stable';
	public const CHANNEL_BETA   = 'beta';

	/**
	 * Constructor.
	 *
	 * @param string      $type          One of the TYPE_* constants.
	 * @param string      $id            Plugin basename ("my-plugin/my-plugin.php").
	 * @param string      $slug          Directory name ("my-plugin").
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
		$update_uri = self::header( $data, 'UpdateURI' );
		$repo       = RepoUrl::parse( $update_uri );
		if ( null === $repo ) {
			return null;
		}

		// Single-file plugins in the plugins root cannot be installed from a zip with a folder.
		$slug = dirname( str_replace( '\\', '/', $plugin_file ) );
		if ( '.' === $slug || '..' === $slug || 1 !== preg_match( '/^[A-Za-z0-9._-]+$/', $slug ) ) {
			return null;
		}

		$channel = strtolower( self::header( $data, 'Update Channel' ) );
		if ( self::CHANNEL_BETA !== $channel ) {
			$channel = self::CHANNEL_STABLE;
		}

		$asset_pattern = self::header( $data, 'Release Asset' );

		return new self(
			self::TYPE_PLUGIN,
			$plugin_file,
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
