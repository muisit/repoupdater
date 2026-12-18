<?php
/**
 * Release cache that keeps everything in memory.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Tests\Unit\Fakes;

use RepoUpdater\Package\RepoUrl;
use RepoUpdater\Storage\ReleaseCache;

/**
 * In-memory ReleaseCache.
 */
final class InMemoryReleaseCache extends ReleaseCache {

	/** @var array<string, array<string, mixed>> */
	public array $entries = array();

	public int $blocked = 0;

	public function get( RepoUrl $repo ): ?array {
		// @phpstan-ignore return.type
		return $this->entries[ $repo->key() ] ?? null;
	}

	public function set( RepoUrl $repo, array $entry ): void {
		$this->entries[ $repo->key() ] = $entry;
	}

	public function delete( RepoUrl $repo ): void {
		unset( $this->entries[ $repo->key() ] );
	}

	public function blocked_until(): int {
		return $this->blocked;
	}

	public function block_until( int $until ): void {
		$this->blocked = $until;
	}
}
