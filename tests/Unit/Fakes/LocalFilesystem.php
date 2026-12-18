<?php
/**
 * Filesystem implementation on the real local disk, for tests.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Tests\Unit\Fakes;

use RepoUpdater\Filesystem\Filesystem;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Tests run without WordPress.

/**
 * Local disk filesystem.
 */
final class LocalFilesystem implements Filesystem {

	public function exists( string $path ): bool {
		return file_exists( $path );
	}

	public function is_dir( string $path ): bool {
		return is_dir( $path );
	}

	public function mkdir( string $path ): bool {
		return mkdir( $path );
	}

	public function move( string $from, string $to ): bool {
		if ( file_exists( $to ) ) {
			return false;
		}
		return rename( $from, $to );
	}

	public function list( string $path ): array {
		return array_values( array_diff( (array) scandir( $path ), array( '.', '..' ) ) );
	}
}
