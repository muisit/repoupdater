<?php
/**
 * Filesystem adapter on top of WordPress' $wp_filesystem.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Filesystem;

/**
 * Uses the filesystem the upgrader already initialized (direct, FTP, SSH…).
 */
final class WpFilesystem implements Filesystem {

	/**
	 * Returns the global WP_Filesystem instance.
	 *
	 * @throws \RuntimeException When the upgrader did not initialize it.
	 */
	private function fs(): \WP_Filesystem_Base {
		global $wp_filesystem;
		if ( ! $wp_filesystem instanceof \WP_Filesystem_Base ) {
			throw new \RuntimeException( 'The WordPress filesystem is not available.' );
		}
		return $wp_filesystem;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $path Path.
	 */
	public function exists( string $path ): bool {
		return (bool) $this->fs()->exists( $path );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $path Path.
	 */
	public function is_dir( string $path ): bool {
		return (bool) $this->fs()->is_dir( $path );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $path Path.
	 */
	public function mkdir( string $path ): bool {
		return (bool) $this->fs()->mkdir( $path, FS_CHMOD_DIR );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $from Source path.
	 * @param string $to   Destination path.
	 */
	public function move( string $from, string $to ): bool {
		return (bool) $this->fs()->move( $from, $to, false );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $path Directory path.
	 * @return array<int, string>
	 */
	public function list( string $path ): array {
		$list = $this->fs()->dirlist( $path, true, false );
		return is_array( $list ) ? array_map( 'strval', array_keys( $list ) ) : array();
	}
}
