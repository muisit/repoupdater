<?php
/**
 * Picks the release to offer as update.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\GitHub;

use RepoUpdater\Package\Package;

/**
 * Pure selection logic: channel, version parsing and asset matching.
 */
final class ReleaseSelector {

	/**
	 * Versions we accept in tags, after an optional leading "v": 1, 1.2, 1.2.3, 1.2.3-beta.1, 1.2.3+build.
	 */
	private const VERSION_PATTERN = '/^\d+(?:\.\d+)*(?:[-+][0-9A-Za-z.+-]+)?$/';

	/**
	 * Optional asset with metadata, see ReleaseMetadata.
	 */
	public const INFO_ASSET = 'info.json';

	/**
	 * Appended to the zip's name: optional asset with its SHA-256.
	 */
	public const CHECKSUM_SUFFIX = '.sha256';

	/**
	 * Returns the highest-versioned release that fits the package's channel and has a matching zip asset.
	 *
	 * @param array<int, array<string, mixed>> $releases Normalized releases (see GitHubProvider::normalize_releases()).
	 * @param Package                          $package  The package to select for.
	 */
	public function select( array $releases, Package $package ): ?Release {
		return $this->eligible( $releases, $package )[0] ?? null;
	}

	/**
	 * Returns all installable releases for the package's channel, highest version first.
	 *
	 * Skipped: drafts, pre-releases on the stable channel, tags that are not versions, releases without a matching zip.
	 *
	 * @param array<int, array<string, mixed>> $releases Normalized releases.
	 * @param Package                          $package  The package.
	 * @return array<int, Release>
	 */
	public function eligible( array $releases, Package $package ): array {
		$eligible = array();
		foreach ( self::candidates( $releases, $package ) as $candidate ) {
			$data  = $candidate['data'];
			$asset = self::match_asset( $candidate['assets'], $package );
			if ( null === $asset ) {
				continue;
			}

			$eligible[] = new Release(
				$candidate['version'],
				(string) ( $data['tag'] ?? '' ),
				! empty( $data['prerelease'] ),
				(string) ( $data['html_url'] ?? '' ),
				(string) ( $data['body'] ?? '' ),
				(string) ( $data['published_at'] ?? '' ),
				$asset,
				self::asset_by_name( $candidate['assets'], self::INFO_ASSET ),
				self::asset_by_name( $candidate['assets'], $asset->name . self::CHECKSUM_SUFFIX )
			);
		}

		usort( $eligible, static fn( Release $a, Release $b ): int => version_compare( $b->version, $a->version ) );
		return $eligible;
	}

	/**
	 * Returns the tags of releases newer than the installed version that are skipped for lack of a matching zip.
	 *
	 * @param array<int, array<string, mixed>> $releases Normalized releases.
	 * @param Package                          $package  The package.
	 * @return array<int, string>
	 */
	public function without_asset( array $releases, Package $package ): array {
		$tags = array();
		foreach ( self::candidates( $releases, $package ) as $candidate ) {
			if ( version_compare( $candidate['version'], $package->version, '>' ) && null === self::match_asset( $candidate['assets'], $package ) ) {
				$tags[] = (string) ( $candidate['data']['tag'] ?? '' );
			}
		}
		return $tags;
	}

	/**
	 * Releases that fit the package's channel and have a version, whatever their assets.
	 *
	 * @param array<int, array<string, mixed>> $releases Normalized releases.
	 * @param Package                          $package  The package.
	 * @return array<int, array{version: string, data: array<string, mixed>, assets: array<int, Asset>}>
	 */
	private static function candidates( array $releases, Package $package ): array {
		$candidates = array();
		foreach ( $releases as $data ) {
			if ( ! empty( $data['draft'] ) || ( ! empty( $data['prerelease'] ) && Package::CHANNEL_BETA !== $package->channel ) ) {
				continue;
			}
			$version = self::version_from_tag( (string) ( $data['tag'] ?? '' ) );
			if ( null === $version ) {
				continue;
			}

			$assets = array();
			foreach ( (array) ( $data['assets'] ?? array() ) as $asset ) {
				if ( is_array( $asset ) ) {
					$assets[] = Asset::from_array( $asset );
				}
			}
			$candidates[] = array(
				'version' => $version,
				'data'    => $data,
				'assets'  => $assets,
			);
		}//end foreach
		return $candidates;
	}

	/**
	 * Finds an asset by its exact name (case-insensitive).
	 *
	 * @param array<int, Asset> $assets Release assets.
	 * @param string            $name   File name.
	 */
	private static function asset_by_name( array $assets, string $name ): ?Asset {
		foreach ( $assets as $asset ) {
			if ( strtolower( $asset->name ) === strtolower( $name ) ) {
				return $asset;
			}
		}
		return null;
	}

	/**
	 * Turns a tag into a version: "v1.2.3" → "1.2.3". Returns null for tags that are not versions.
	 *
	 * @param string $tag Tag name.
	 */
	public static function version_from_tag( string $tag ): ?string {
		$version = trim( $tag );
		if ( '' !== $version && ( 'v' === $version[0] || 'V' === $version[0] ) ) {
			$version = substr( $version, 1 );
		}
		return 1 === preg_match( self::VERSION_PATTERN, $version ) ? $version : null;
	}

	/**
	 * Finds the zip asset for a package.
	 *
	 * With a Release Asset pattern: the first .zip asset (by name) that matches it.
	 * Without: "<slug>.zip", or else the only .zip asset in the release.
	 *
	 * @param array<int, Asset> $assets  Release assets.
	 * @param Package           $package The package.
	 */
	public static function match_asset( array $assets, Package $package ): ?Asset {
		usort( $assets, static fn( Asset $a, Asset $b ): int => strcmp( $a->name, $b->name ) );

		/**
		 * Filters the file name pattern (with * and ?) of the release asset to install.
		 *
		 * @param string|null $pattern The Release Asset header, or null for the default.
		 * @param Package     $package The package.
		 */
		$pattern = apply_filters( 'repoupdater/asset_pattern', $package->asset_pattern, $package );

		if ( is_string( $pattern ) && '' !== $pattern ) {
			$regex = self::pattern_to_regex( $pattern );
			foreach ( $assets as $asset ) {
				if ( str_ends_with( strtolower( $asset->name ), '.zip' ) && 1 === preg_match( $regex, $asset->name ) ) {
					return $asset;
				}
			}
			return null;
		}

		$zips = array();
		foreach ( $assets as $asset ) {
			if ( strtolower( $asset->name ) === strtolower( $package->slug . '.zip' ) ) {
				return $asset;
			}
			if ( str_ends_with( strtolower( $asset->name ), '.zip' ) ) {
				$zips[] = $asset;
			}
		}
		return 1 === count( $zips ) ? $zips[0] : null;
	}

	/**
	 * Converts a glob-like pattern (* and ?) into a case-insensitive regex.
	 *
	 * @param string $pattern Pattern such as "my-plugin-*.zip".
	 */
	private static function pattern_to_regex( string $pattern ): string {
		$regex = preg_quote( $pattern, '/' );
		$regex = str_replace( array( '\*', '\?' ), array( '.*', '.' ), $regex );
		return '/^' . $regex . '$/i';
	}
}
