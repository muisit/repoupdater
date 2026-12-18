<?php
/**
 * Minimal filesystem operations used while installing.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Filesystem;

/**
 * The few filesystem operations SourceFixer needs; lets tests use a real temp dir.
 */
interface Filesystem {

	/**
	 * Whether a file or directory exists.
	 *
	 * @param string $path Path.
	 */
	public function exists( string $path ): bool;

	/**
	 * Whether the path is a directory.
	 *
	 * @param string $path Path.
	 */
	public function is_dir( string $path ): bool;

	/**
	 * Creates a directory.
	 *
	 * @param string $path Path.
	 */
	public function mkdir( string $path ): bool;

	/**
	 * Moves a file or directory; fails when the destination exists.
	 *
	 * @param string $from Source path.
	 * @param string $to   Destination path.
	 */
	public function move( string $from, string $to ): bool;

	/**
	 * Lists the entry names in a directory.
	 *
	 * @param string $path Directory path.
	 * @return array<int, string>
	 */
	public function list( string $path ): array;
}
