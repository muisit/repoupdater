<?php
/**
 * Tests for UpdateChecker.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use RepoUpdater\GitHub\Asset;
use RepoUpdater\GitHub\ProviderInterface;
use RepoUpdater\GitHub\Release;
use RepoUpdater\Package\Package;
use RepoUpdater\Package\PackageRegistry;
use RepoUpdater\Updater\UpdateChecker;

/**
 * Tests for RepoUpdater\Updater\UpdateChecker.
 */
#[CoversClass( UpdateChecker::class )]
final class UpdateCheckerTest extends TestCase {
	use PackageTestHelper;

	/**
	 * Provider that returns a fixed release and records calls.
	 */
	private function provider( ?Release $release, ?\Throwable $error = null ): ProviderInterface {
		return new class( $release, $error ) implements ProviderInterface {
			/** @var array<int, bool> */
			public array $forced = array();

			public function __construct( private ?Release $release, private ?\Throwable $error ) {
			}

			public function latest_release( Package $package, bool $force = false ): ?Release {
				$this->forced[] = $force;
				if ( null !== $this->error ) {
					throw $this->error;
				}
				return $this->release;
			}

			public function package_url( Package $package, Release $release ): string {
				return $release->asset->api_url;
			}
		};
	}

	private static function release(): Release {
		return new Release(
			'1.2.0',
			'v1.2.0',
			false,
			'https://github.com/acme/my-plugin/releases/tag/v1.2.0',
			'Notes',
			'2026-12-01T10:00:00Z',
			new Asset( 30, 'my-plugin.zip', 'https://api.github.com/repos/acme/my-plugin/releases/assets/30', 'https://github.com/acme/my-plugin/releases/download/v1.2.0/my-plugin.zip', 1900 )
		);
	}

	public function test_returns_update_data_for_managed_plugin(): void {
		$checker = new UpdateChecker( new PackageRegistry(), $this->provider( self::release() ) );

		$update = $checker->filter_plugin_update( false, self::plugin_data( array( 'Tested up to' => '7.2' ) ), 'my-plugin/my-plugin.php', array() );

		$this->assertIsArray( $update );
		$this->assertSame( 'my-plugin', $update['slug'] );
		$this->assertSame( '1.2.0', $update['version'] );
		$this->assertSame( 'https://github.com/acme/my-plugin', $update['url'] );
		$this->assertSame( 'https://api.github.com/repos/acme/my-plugin/releases/assets/30', $update['package'] );
		$this->assertSame( '7.2', $update['tested'] );
		$this->assertSame( '6.1', $update['requires'] );
		$this->assertSame( '8.1', $update['requires_php'] );
	}

	public function test_returns_update_data_for_managed_theme(): void {
		Functions\when( 'admin_url' )->alias( static fn( string $path ): string => 'https://example.com/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn( array $args, string $url ): string => $url . '?' . http_build_query( $args ) );
		$registry = new \RepoUpdater\Tests\Unit\Fakes\FakeRegistry( array(), array( 'my-theme' => self::theme_data() ) );
		$checker  = new UpdateChecker( $registry, $this->provider( self::release() ) );

		// WordPress passes only a few headers for themes.
		$update = $checker->filter_theme_update(
			false,
			array(
				'Name'      => 'My Theme',
				'Version'   => '2.0.0',
				'UpdateURI' => 'https://github.com/acme/my-theme',
			),
			'my-theme'
		);

		$this->assertIsArray( $update );
		$this->assertSame( 'my-theme', $update['theme'] );
		$this->assertSame( '1.2.0', $update['version'] );
		$this->assertSame( 'https://api.github.com/repos/acme/my-plugin/releases/assets/30', $update['package'] );
		$this->assertSame( '8.1', $update['requires_php'] );
		$this->assertStringContainsString( 'admin-post.php?action=repoupdater_details&package=theme%253Amy-theme', $update['url'] );
	}

	public function test_leaves_unmanaged_themes_alone(): void {
		$registry = new \RepoUpdater\Tests\Unit\Fakes\FakeRegistry();
		$checker  = new UpdateChecker( $registry, $this->provider( self::release() ) );

		$this->assertFalse( $checker->filter_theme_update( false, array( 'Version' => '1' ), 'twentytwentyseven' ) );
		$this->assertSame( array( 'version' => 'x' ), $checker->filter_theme_update( array( 'version' => 'x' ), array(), 'my-theme' ) );
	}

	public function test_leaves_unmanaged_plugins_alone(): void {
		$checker = new UpdateChecker( new PackageRegistry(), $this->provider( self::release() ) );

		$this->assertFalse( $checker->filter_plugin_update( false, self::plugin_data( array( 'UpdateURI' => 'https://github.com/acme' ) ), 'my-plugin/my-plugin.php' ) );
	}

	public function test_respects_earlier_filter_result(): void {
		$checker = new UpdateChecker( new PackageRegistry(), $this->provider( self::release() ) );
		$earlier = array( 'version' => '9.0.0' );

		$this->assertSame( $earlier, $checker->filter_plugin_update( $earlier, self::plugin_data(), 'my-plugin/my-plugin.php' ) );
	}

	public function test_no_release_means_no_update(): void {
		$checker = new UpdateChecker( new PackageRegistry(), $this->provider( null ) );

		$this->assertFalse( $checker->filter_plugin_update( false, self::plugin_data(), 'my-plugin/my-plugin.php' ) );
	}

	public function test_exceptions_never_escape(): void {
		$checker = new UpdateChecker( new PackageRegistry(), $this->provider( null, new \RuntimeException( 'boom' ) ) );

		$this->assertFalse( $checker->filter_plugin_update( false, self::plugin_data(), 'my-plugin/my-plugin.php' ) );
	}

	public function test_force_check_on_updates_screen(): void {
		$provider = $this->provider( self::release() );
		$checker  = new UpdateChecker( new PackageRegistry(), $provider );
		Functions\when( 'current_user_can' )->justReturn( true );

		$checker->filter_plugin_update( false, self::plugin_data(), 'my-plugin/my-plugin.php' );
		$_GET['force-check'] = '1';
		try {
			$checker->detect_force_check();
		} finally {
			unset( $_GET['force-check'] );
		}
		$checker->filter_plugin_update( false, self::plugin_data(), 'my-plugin/my-plugin.php' );

		$this->assertSame( array( false, true ), $provider->forced ); // @phpstan-ignore property.notFound
	}

	public function test_registers_hooks(): void {
		$checker = new UpdateChecker( new PackageRegistry(), $this->provider( null ) );
		$checker->register();

		$this->assertNotFalse( has_filter( 'update_plugins_github.com', array( $checker, 'filter_plugin_update' ) ) );
		$this->assertNotFalse( has_filter( 'update_themes_github.com', array( $checker, 'filter_theme_update' ) ) );
		$this->assertSame( 1, has_action( 'load-update-core.php', array( $checker, 'detect_force_check' ) ) );
	}
}
