<?php
/**
 * Makes sure an unpacked release lands in the right folder.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Updater;

use RepoUpdater\Filesystem\Filesystem;
use RepoUpdater\Package\Package;
use RepoUpdater\Package\PackageRegistry;
use RepoUpdater\Storage\Log;

/**
 * Hooks upgrader_source_selection: renames the unpacked folder to the plugin's slug and validates it.
 */
class SourceFixer {

	/**
	 * Constructor.
	 *
	 * @param PackageRegistry $registry   Managed packages.
	 * @param Filesystem      $filesystem Filesystem used by the upgrader.
	 * @param Log|null        $log        Activity log.
	 */
	public function __construct(
		private readonly PackageRegistry $registry,
		private readonly Filesystem $filesystem,
		private readonly ?Log $log = null
	) {
	}

	/**
	 * Registers the hooks.
	 */
	public function register(): void {
		add_filter( 'upgrader_source_selection', array( $this, 'filter_source' ), 10, 4 );
	}

	/**
	 * Filter callback.
	 *
	 * @param mixed $source        Path of the unpacked package, or WP_Error.
	 * @param mixed $remote_source Path of the working directory the package was unpacked in.
	 * @param mixed $upgrader      The WP_Upgrader instance.
	 * @param mixed $hook_extra    Extra arguments; contains 'plugin' when updating a plugin.
	 * @return mixed The (possibly renamed) source path, or WP_Error.
	 */
	public function filter_source( $source, $remote_source, $upgrader = null, $hook_extra = array() ) {
		if ( is_wp_error( $source ) || ! is_string( $source ) || ! is_string( $remote_source ) ) {
			return $source;
		}
		if ( ! is_array( $hook_extra ) || ! isset( $hook_extra['plugin'] ) || ! is_string( $hook_extra['plugin'] ) ) {
			return $source;
		}

		$package = $this->registry->plugin( $hook_extra['plugin'] );
		if ( null === $package ) {
			return $source;
		}

		try {
			$new_source = $this->fix( $source, $remote_source, $package );
		} catch ( \RuntimeException $e ) {
			// SourceException for a bad zip layout; a plain RuntimeException when $wp_filesystem is missing.
			// The upgrader prints WP_Error messages without escaping, and they can contain names from the zip.
			$code = $e instanceof SourceException ? 'repoupdater_invalid_package' : 'repoupdater_fs_error';
			$this->log?->error( $package->repo->full_name(), 'Installation failed: ' . $e->getMessage() );
			return new \WP_Error( $code, esc_html( $e->getMessage() ) );
		}

		$this->warn_on_version_mismatch( $new_source, $package, $upgrader );
		return $new_source;
	}

	/**
	 * Moves the unpacked files to "<remote_source>/<slug>/" and checks the main plugin file is there.
	 *
	 * @param string  $source        Path WordPress picked as package root.
	 * @param string  $remote_source Working directory the zip was unpacked in.
	 * @param Package $package       The package being updated.
	 * @return string The new source path, with trailing slash.
	 * @throws SourceException When the package layout is not usable.
	 */
	public function fix( string $source, string $remote_source, Package $package ): string {
		$source        = self::slash( $source );
		$remote_source = self::slash( $remote_source );
		$target        = $remote_source . $package->slug . '/';

		if ( $source === $target ) {
			// Already right.
			$this->assert_main_file( $target, $package );
			return $target;
		}

		if ( ! str_starts_with( $source, $remote_source ) ) {
			throw new SourceException( 'Unexpected package location.' );
		}

		if ( $this->filesystem->exists( self::unslash( $target ) ) ) {
			throw new SourceException(
				sprintf( 'The zip contains a "%s" folder next to other files; put everything inside that folder.', $package->slug )
			);
		}

		if ( $source === $remote_source ) {
			// Files sit in the root of the zip: wrap them in a folder.
			$entries = $this->filesystem->list( $remote_source );
			if ( ! $this->filesystem->mkdir( self::unslash( $target ) ) ) {
				throw new SourceException( 'Could not create the plugin folder.' );
			}
			foreach ( $entries as $entry ) {
				if ( ! $this->filesystem->move( $remote_source . $entry, $target . $entry ) ) {
					throw new SourceException( sprintf( 'Could not move "%s" into the plugin folder.', $entry ) );
				}
			}
		} elseif ( ! $this->filesystem->move( self::unslash( $source ), self::unslash( $target ) ) ) {
			// One folder with another name (e.g. "my-plugin-1.2.0"): rename it.
			throw new SourceException( 'Could not rename the unpacked folder.' );
		}

		$this->assert_main_file( $target, $package );
		return $target;
	}

	/**
	 * Fails when the plugin's main file is missing from the package.
	 *
	 * @param string  $target  Package folder, with trailing slash.
	 * @param Package $package The package.
	 * @throws SourceException When the file is missing.
	 */
	private function assert_main_file( string $target, Package $package ): void {
		$main_file = basename( $package->id );
		if ( ! $this->filesystem->exists( $target . $main_file ) ) {
			throw new SourceException(
				sprintf( 'The release does not contain %s/%s; is it the right zip?', $package->slug, $main_file )
			);
		}
	}

	/**
	 * Shows a notice in the upgrader output when the zip's Version header differs from the release.
	 *
	 * Not an error: the update itself is fine, but WordPress would offer it again.
	 *
	 * @param string  $source   New source path.
	 * @param Package $package  The package.
	 * @param mixed   $upgrader The WP_Upgrader instance.
	 */
	private function warn_on_version_mismatch( string $source, Package $package, $upgrader ): void {
		$updates = get_site_transient( 'update_plugins' );
		$offered = is_object( $updates ) && isset( $updates->response[ $package->id ]->new_version )
			? (string) $updates->response[ $package->id ]->new_version
			: '';
		if ( '' === $offered || ! $upgrader instanceof \WP_Upgrader ) {
			return;
		}

		$file = $source . basename( $package->id );
		if ( ! is_readable( $file ) ) {
			return;
		}
		$headers = get_file_data( $file, array( 'Version' => 'Version' ) );
		$version = trim( $headers['Version'] );
		if ( '' !== $version && $version !== $offered ) {
			$upgrader->skin->feedback(
				sprintf(
					/* translators: 1: version in the plugin file, 2: release version. */
					esc_html__( 'Warning: the plugin file says version %1$s, but the GitHub release is %2$s.', 'repoupdater' ),
					esc_html( $version ),
					esc_html( $offered )
				)
			);
		}
	}

	/**
	 * Adds one trailing slash.
	 *
	 * @param string $path Path.
	 */
	private static function slash( string $path ): string {
		return rtrim( $path, '/\\' ) . '/';
	}

	/**
	 * Removes trailing slashes.
	 *
	 * @param string $path Path.
	 */
	private static function unslash( string $path ): string {
		return rtrim( $path, '/\\' );
	}
}
