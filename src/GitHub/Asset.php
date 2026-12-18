<?php
/**
 * A file attached to a GitHub release.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\GitHub;

/**
 * Immutable release asset.
 */
final class Asset {

	/**
	 * Constructor.
	 *
	 * @param int    $id           Asset id.
	 * @param string $name         File name.
	 * @param string $api_url      REST API URL (download with Accept: application/octet-stream).
	 * @param string $download_url Public browser download URL.
	 * @param int    $size         Size in bytes.
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $name,
		public readonly string $api_url,
		public readonly string $download_url,
		public readonly int $size
	) {
	}

	/**
	 * Builds an asset from cached/normalized data.
	 *
	 * @param array<string, mixed> $data Normalized asset data.
	 */
	public static function from_array( array $data ): self {
		return new self(
			(int) ( $data['id'] ?? 0 ),
			(string) ( $data['name'] ?? '' ),
			(string) ( $data['api_url'] ?? '' ),
			(string) ( $data['download_url'] ?? '' ),
			(int) ( $data['size'] ?? 0 )
		);
	}
}
