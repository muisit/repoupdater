<?php
/**
 * Checks packages on request.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Updater;

use RepoUpdater\GitHub\GitHubProvider;
use RepoUpdater\Package\Package;

/**
 * "Check now" in wp-admin and "wp repoupdater check".
 */
class ManualCheck {

	/**
	 * Constructor.
	 *
	 * @param GitHubProvider $provider GitHub source.
	 */
	public function __construct( private readonly GitHubProvider $provider ) {
	}

	/**
	 * Checks packages against GitHub and refreshes WordPress' update information.
	 *
	 * @param array<int, Package> $packages Packages.
	 * @param bool                $force    Ask GitHub even when the cached release data is still fresh.
	 * @return array<string, PackageStatus> Results by Package::key().
	 */
	public function run( array $packages, bool $force = true ): array {
		$checked = array();
		foreach ( $packages as $package ) {
			if ( isset( $checked[ $package->repo->key() ] ) ) {
				continue;
			}
			$checked[ $package->repo->key() ] = true;
			$this->provider->releases( $package->repo, $force );
		}

		// Let WordPress pick up the fresh data on the Updates screen right away.
		$types = array_unique( array_map( static fn( Package $package ): string => $package->type, $packages ) );
		if ( in_array( Package::TYPE_PLUGIN, $types, true ) ) {
			delete_site_transient( 'update_plugins' );
			wp_update_plugins();
		}
		if ( in_array( Package::TYPE_THEME, $types, true ) ) {
			delete_site_transient( 'update_themes' );
			wp_update_themes();
		}

		$results = array();
		foreach ( $packages as $package ) {
			$results[ $package->key() ] = $this->provider->package_status( $package );
		}
		return $results;
	}
}
