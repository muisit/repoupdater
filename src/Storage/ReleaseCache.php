<?php
/**
 * Stores fetched release lists per repository.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Storage;

use RepoUpdater\Package\RepoUrl;

/**
 * Transient-backed cache of GitHub release lists.
 *
 * An entry outlives its freshness: when it is stale we still have its ETag for a
 * conditional request, and its data as fallback when GitHub is unreachable.
 *
 * @phpstan-type CacheEntry array{
 *     releases: array<int, array<string, mixed>>,
 *     etag: string,
 *     fresh_until: int,
 *     checked_at: int,
 *     error: string
 * }
 */
class ReleaseCache {

	public const PREFIX = 'repoupdater_rel_';

	/**
	 * How long an entry is kept at all (stale entries included).
	 */
	private const KEEP = 30 * 86400;

	private const RATE_LIMIT_KEY = 'repoupdater_github_blocked_until';

	/**
	 * Returns the cached entry for a repository.
	 *
	 * @param RepoUrl $repo Repository.
	 * @return CacheEntry|null
	 */
	public function get( RepoUrl $repo ): ?array {
		$entry = get_transient( $this->key( $repo ) );
		if ( ! is_array( $entry ) || ! isset( $entry['releases'] ) || ! is_array( $entry['releases'] ) ) {
			return null;
		}
		return array(
			'releases'    => $entry['releases'],
			'etag'        => (string) ( $entry['etag'] ?? '' ),
			'fresh_until' => (int) ( $entry['fresh_until'] ?? 0 ),
			'checked_at'  => (int) ( $entry['checked_at'] ?? 0 ),
			'error'       => (string) ( $entry['error'] ?? '' ),
		);
	}

	/**
	 * Stores an entry.
	 *
	 * @param RepoUrl              $repo  Repository.
	 * @param array<string, mixed> $entry Entry.
	 * @phpstan-param CacheEntry $entry
	 */
	public function set( RepoUrl $repo, array $entry ): void {
		set_transient( $this->key( $repo ), $entry, self::KEEP );
	}

	/**
	 * Removes the entry of a repository.
	 *
	 * @param RepoUrl $repo Repository.
	 */
	public function delete( RepoUrl $repo ): void {
		delete_transient( $this->key( $repo ) );
	}

	/**
	 * Returns the time until which GitHub asked us not to call the API, or 0.
	 */
	public function blocked_until(): int {
		return (int) get_transient( self::RATE_LIMIT_KEY );
	}

	/**
	 * Records that the API may not be called until the given time.
	 *
	 * @param int $until Unix timestamp.
	 */
	public function block_until( int $until ): void {
		set_transient( self::RATE_LIMIT_KEY, $until, max( 1, $until - time() ) );
	}

	/**
	 * Transient key for a repository (max 172 characters; md5 keeps it short and safe).
	 *
	 * @param RepoUrl $repo Repository.
	 */
	private function key( RepoUrl $repo ): string {
		return self::PREFIX . md5( $repo->key() );
	}
}
