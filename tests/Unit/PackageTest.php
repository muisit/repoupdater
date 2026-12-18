<?php
/**
 * Tests for Package and PackageRegistry.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use RepoUpdater\Package\Package;
use RepoUpdater\Package\PackageRegistry;
use RepoUpdater\Tests\Unit\Fakes\FakeRegistry;

/**
 * Tests for RepoUpdater\Package\Package and PackageRegistry.
 */
#[CoversClass( Package::class )]
#[CoversClass( PackageRegistry::class )]
final class PackageTest extends TestCase {
	use PackageTestHelper;

	public function test_from_plugin_data(): void {
		$package = self::package(
			array(
				'Release Asset'  => 'my-plugin-*.zip',
				'Update Channel' => 'Beta',
				'Tested up to'   => '7.2',
			)
		);

		$this->assertSame( Package::TYPE_PLUGIN, $package->type );
		$this->assertSame( 'my-plugin/my-plugin.php', $package->id );
		$this->assertSame( 'my-plugin', $package->slug );
		$this->assertSame( '1.0.0', $package->version );
		$this->assertSame( 'acme/my-plugin', $package->repo->full_name() );
		$this->assertSame( Package::CHANNEL_BETA, $package->channel );
		$this->assertSame( 'my-plugin-*.zip', $package->asset_pattern );
		$this->assertSame( '6.1', $package->requires );
		$this->assertSame( '8.1', $package->requires_php );
		$this->assertSame( '7.2', $package->tested );
	}

	public function test_defaults(): void {
		$package = self::package( array( 'Update Channel' => 'nightly' ) );

		$this->assertSame( Package::CHANNEL_STABLE, $package->channel );
		$this->assertNull( $package->asset_pattern );
		$this->assertSame( '', $package->tested );
	}

	public function test_ignores_plugins_without_github_uri(): void {
		$this->assertNull( Package::from_plugin_data( 'a/a.php', self::plugin_data( array( 'UpdateURI' => '' ) ) ) );
		$this->assertNull( Package::from_plugin_data( 'a/a.php', self::plugin_data( array( 'UpdateURI' => 'https://example.com/a' ) ) ) );
	}

	public function test_ignores_single_file_plugins(): void {
		$this->assertNull( Package::from_plugin_data( 'hello.php', self::plugin_data() ) );
	}

	public function test_registry_lists_managed_plugins_only(): void {
		$registry = new FakeRegistry(
			array(
				'my-plugin/my-plugin.php' => self::plugin_data(),
				'other/other.php'         => self::plugin_data( array( 'UpdateURI' => '' ) ),
			)
		);

		$this->assertSame( array( 'my-plugin/my-plugin.php' ), array_keys( $registry->plugins() ) );
		$this->assertNotNull( $registry->plugin( 'my-plugin/my-plugin.php' ) );
		$this->assertNull( $registry->plugin( 'other/other.php' ) );
		$this->assertNull( $registry->plugin( 'missing/missing.php' ) );
	}

	public function test_registry_adds_extra_headers(): void {
		$headers = ( new PackageRegistry() )->add_extra_headers( array( 'Some Header', 'Update Channel' ) );

		$this->assertSame( array( 'Some Header', 'Update Channel', 'Release Asset', 'Tested up to' ), $headers );
	}
}
