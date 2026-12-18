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
}
