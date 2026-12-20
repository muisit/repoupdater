<?php
/**
 * What RepoUpdater knows about a package.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Updater;

use RepoUpdater\GitHub\Release;

/**
 * Immutable result of the last check of a package, for the overview, notices and WP-CLI.
 */
final class PackageStatus {

	public const ERROR      = 'error';
	public const UNCHECKED  = 'unchecked';
	public const NO_RELEASE = 'no-release';
	public const UPDATE     = 'update-available';
	public const CURRENT    = 'up-to-date';

	/**
	 * Constructor.
	 *
	 * @param string       $state      One of the constants.
	 * @param Release|null $latest     Newest installable release, if known (also after an error).
	 * @param int          $checked_at Unix timestamp of the last check; 0 for never.
	 * @param string       $error      Last error; empty unless the state is ERROR.
	 */
	public function __construct(
		public readonly string $state,
		public readonly ?Release $latest = null,
		public readonly int $checked_at = 0,
		public readonly string $error = ''
	) {
	}
}
