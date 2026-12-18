<?php
/**
 * Tests for the plugin bootstrap.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use RepoUpdater\Plugin;

/**
 * Tests for RepoUpdater\Plugin.
 */
#[CoversClass( Plugin::class )]
final class PluginTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Plugin::reset_for_tests();
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'plugin_basename' )->justReturn( 'repoupdater/repoupdater.php' );
	}

	public function test_admin_screens_only_in_admin(): void {
		Functions\when( 'is_multisite' )->justReturn( false );
		Plugin::instance()->boot();

		$this->assertFalse( has_action( 'admin_menu' ) );
		$this->assertNotFalse( has_filter( 'update_plugins_github.com' ) );
		$this->assertNotFalse( has_filter( 'upgrader_pre_download' ) );
		$this->assertNotFalse( has_filter( 'plugins_api' ) );
	}

	public function test_admin_screens_in_admin(): void {
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'is_admin' )->justReturn( true );
		Plugin::instance()->boot();

		$this->assertNotFalse( has_action( 'admin_menu' ) );
		$this->assertNotFalse( has_action( 'admin_post_repoupdater_save_token' ) );
		$this->assertNotFalse( has_filter( 'plugin_row_meta' ) );
	}

	public function test_instance_is_shared(): void {
		$this->assertSame( Plugin::instance(), Plugin::instance() );
	}

	public function test_boot_registers_textdomain_hook(): void {
		Functions\when( 'is_multisite' )->justReturn( false );

		$plugin = Plugin::instance();
		$plugin->boot();

		$this->assertNotFalse( has_action( 'init', array( $plugin, 'load_textdomain' ) ) );
		$this->assertFalse( has_action( 'admin_notices', array( $plugin, 'render_multisite_notice' ) ) );
	}

	public function test_boot_runs_only_once(): void {
		Functions\expect( 'is_multisite' )->once()->andReturn( false );

		$plugin = Plugin::instance();
		$plugin->boot();
		$plugin->boot();
	}

	public function test_multisite_registers_warning(): void {
		Functions\when( 'is_multisite' )->justReturn( true );

		$plugin = Plugin::instance();
		$plugin->boot();

		$this->assertNotFalse( has_action( 'admin_notices', array( $plugin, 'render_multisite_notice' ) ) );
		$this->assertNotFalse( has_action( 'network_admin_notices', array( $plugin, 'render_multisite_notice' ) ) );
	}

	public function test_multisite_notice_is_rendered_for_admins(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'esc_html__' )->returnArg();

		$this->expectOutputRegex( '/notice-warning.*multisite/s' );
		Plugin::instance()->render_multisite_notice();
	}

	public function test_multisite_notice_is_hidden_for_non_admins(): void {
		Functions\when( 'current_user_can' )->justReturn( false );

		$this->expectOutputString( '' );
		Plugin::instance()->render_multisite_notice();
	}
}
