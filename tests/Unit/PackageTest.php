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

	public function test_theme_package(): void {
		$package = self::theme_package(
			array(
				'Update Channel' => 'beta',
				'Release Asset'  => 'theme-*.zip',
			)
		);

		$this->assertSame( Package::TYPE_THEME, $package->type );
		$this->assertTrue( $package->is_theme() );
		$this->assertSame( 'my-theme', $package->id );
		$this->assertSame( 'my-theme', $package->slug );
		$this->assertSame( 'theme:my-theme', $package->key() );
		$this->assertSame( 'style.css', $package->main_file() );
		$this->assertSame( Package::CHANNEL_BETA, $package->channel );
		$this->assertSame( 'theme-*.zip', $package->asset_pattern );
		$this->assertSame( '6.5', $package->requires );
	}

	public function test_plugin_key_and_main_file(): void {
		$package = self::package();

		$this->assertFalse( $package->is_theme() );
		$this->assertSame( 'plugin:my-plugin/my-plugin.php', $package->key() );
		$this->assertSame( 'my-plugin.php', $package->main_file() );
	}

	public function test_invalid_theme_directories_are_ignored(): void {
		$this->assertNull( Package::from_theme_data( '..', self::theme_data() ) );
		$this->assertNull( Package::from_theme_data( 'a/b', self::theme_data() ) );
		$this->assertNull( Package::from_theme_data( 'x', self::theme_data( array( 'UpdateURI' => '' ) ) ) );
	}

	public function test_registry_with_themes(): void {
		$registry = new FakeRegistry(
			array( 'my-plugin/my-plugin.php' => self::plugin_data() ),
			array(
				'my-theme'      => self::theme_data(),
				'twentytwenty7' => self::theme_data( array( 'UpdateURI' => '' ) ),
			)
		);

		$this->assertSame( array( 'my-theme' ), array_keys( $registry->themes() ) );
		$this->assertSame( array( 'plugin:my-plugin/my-plugin.php', 'theme:my-theme' ), array_keys( $registry->all() ) );
		$this->assertSame( 'my-theme', $registry->get( 'theme:my-theme' )?->id );
		$this->assertSame( 'my-plugin/my-plugin.php', $registry->get( 'plugin:my-plugin/my-plugin.php' )?->id );
		$this->assertNull( $registry->get( 'theme:twentytwenty7' ) );
		$this->assertNull( $registry->get( 'nonsense' ) );
		$this->assertNull( $registry->find( 'widget', 'x' ) );
	}

	public function test_registry_from_hook_extra(): void {
		$registry = new FakeRegistry( array( 'my-plugin/my-plugin.php' => self::plugin_data() ), array( 'my-theme' => self::theme_data() ) );

		$this->assertSame( 'my-plugin/my-plugin.php', $registry->from_hook_extra( array( 'plugin' => 'my-plugin/my-plugin.php' ) )?->id );
		$this->assertSame( 'my-theme', $registry->from_hook_extra( array( 'theme' => 'my-theme' ) )?->id );
		$this->assertNull( $registry->from_hook_extra( array( 'theme' => 'other' ) ) );
		$this->assertNull(
			$registry->from_hook_extra(
				array(
					'type'   => 'plugin',
					'action' => 'install',
				)
			)
		);
		$this->assertNull( $registry->from_hook_extra( 'not an array' ) );
	}

	public function test_registry_adds_extra_headers(): void {
		$headers = ( new PackageRegistry() )->add_extra_headers( array( 'Some Header', 'Update Channel' ) );

		$this->assertSame( array( 'Some Header', 'Update Channel', 'Release Asset', 'Tested up to' ), $headers );
	}
}
