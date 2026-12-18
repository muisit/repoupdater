<?php
/**
 * Builds packages for tests.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Tests\Unit;

use RepoUpdater\Package\Package;

/**
 * Factory for test packages.
 */
trait PackageTestHelper {

	/**
	 * @param array<string, mixed> $headers Header overrides.
	 * @return array<string, mixed>
	 */
	protected static function plugin_data( array $headers = array() ): array {
		return array_merge(
			array(
				'Name'        => 'My Plugin',
				'Version'     => '1.0.0',
				'UpdateURI'   => 'https://github.com/acme/my-plugin',
				'RequiresWP'  => '6.1',
				'RequiresPHP' => '8.1',
			),
			$headers
		);
	}

	/**
	 * @param array<string, mixed> $headers Header overrides.
	 */
	protected static function package( array $headers = array(), string $file = 'my-plugin/my-plugin.php' ): Package {
		$package = Package::from_plugin_data( $file, self::plugin_data( $headers ) );
		if ( null === $package ) {
			throw new \LogicException( 'Invalid test package.' );
		}
		return $package;
	}
}
