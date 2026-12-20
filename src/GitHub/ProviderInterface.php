<?php
/**
 * Contract for an update source.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\GitHub;

use RepoUpdater\Package\Package;

/**
 * An update source. GitHub is the only implementation; the interface keeps other hosts possible.
 */
interface ProviderInterface {

	/**
	 * Returns the newest installable release for the package, or null when there is none.
	 *
	 * Never throws: errors are recorded and result in null (or stale cached data).
	 *
	 * @param Package $package The package.
	 * @param bool    $force   Bypass the freshness of the cache.
	 */
	public function latest_release( Package $package, bool $force = false ): ?Release;

	/**
	 * Returns the URL WordPress should treat as the package to download.
	 *
	 * @param Package $package The package.
	 * @param Release $release The release.
	 */
	public function package_url( Package $package, Release $release ): string;

	/**
	 * Returns the release's optional metadata (requirements); empty when there is none.
	 *
	 * Never throws, like latest_release().
	 *
	 * @param Package $package The package.
	 * @param Release $release The release.
	 */
	public function metadata( Package $package, Release $release ): ReleaseMetadata;
}
