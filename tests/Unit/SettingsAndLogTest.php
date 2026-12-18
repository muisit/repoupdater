<?php
/**
 * Tests for Settings and Log.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use RepoUpdater\Storage\Log;
use RepoUpdater\Storage\Settings;

/**
 * Tests for RepoUpdater\Storage\Settings and Log.
 */
#[CoversClass( Settings::class )]
#[CoversClass( Log::class )]
final class SettingsAndLogTest extends TestCase {

	/** @var array<string, mixed> */
	private array $options = array();

	protected function setUp(): void {
		parent::setUp();
		$this->options = array();
		Functions\when( 'get_option' )->alias( fn( string $name, $fallback = false ) => $this->options[ $name ] ?? $fallback );
		Functions\when( 'update_option' )->alias(
			function ( string $name, $value ): bool {
				$this->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( string $name ): bool {
				unset( $this->options[ $name ] );
				return true;
			}
		);
	}

	public function test_settings_defaults(): void {
		$settings = new Settings();

		$this->assertSame( 6 * 3600, $settings->cache_ttl() );
		$this->assertFalse( $settings->debug_log() );
	}

	public function test_settings_sanitize_clamps_and_casts(): void {
		$this->assertSame(
			array(
				'cache_ttl_hours' => 1,
				'debug_log'       => true,
			),
			Settings::sanitize(
				array(
					'cache_ttl_hours' => '0',
					'debug_log'       => '1',
					'evil'            => '<script>',
				)
			)
		);
		$this->assertSame( 168, Settings::sanitize( array( 'cache_ttl_hours' => 99999 ) )['cache_ttl_hours'] );
		$this->assertSame( 6, Settings::sanitize( array( 'cache_ttl_hours' => 'abc' ) )['cache_ttl_hours'] );
		$this->assertSame( 6, Settings::sanitize( 'not an array' )['cache_ttl_hours'] );
	}

	public function test_settings_from_option(): void {
		$this->options[ Settings::OPTION ] = array(
			'cache_ttl_hours' => 12,
			'debug_log'       => true,
		);

		$this->assertSame( 12 * 3600, ( new Settings() )->cache_ttl() );
		$this->assertTrue( ( new Settings() )->debug_log() );
	}

	public function test_log_is_a_ring_buffer_newest_first(): void {
		$log = new Log();
		for ( $i = 1; $i <= Log::MAX_ENTRIES + 5; $i++ ) {
			$log->info( 'acme/x', 'entry ' . $i );
		}

		$entries = $log->entries();
		$this->assertCount( Log::MAX_ENTRIES, $entries );
		$this->assertSame( 'entry ' . ( Log::MAX_ENTRIES + 5 ), $entries[0]['message'] );
		$this->assertSame( 'entry 6', $entries[ Log::MAX_ENTRIES - 1 ]['message'] );
	}

	public function test_log_levels_and_debug_setting(): void {
		$log = new Log( new Settings() );
		$log->error( 'acme/x', 'broken' );
		$log->debug( 'acme/x', 'verbose' );
		$this->assertCount( 1, $log->entries() );
		$this->assertSame( Log::ERROR, $log->entries()[0]['level'] );

		$this->options[ Settings::OPTION ] = array( 'debug_log' => true );
		$log->debug( 'acme/x', 'verbose' );
		$this->assertSame( Log::DEBUG, $log->entries()[0]['level'] );
	}

	public function test_log_clear_and_garbage(): void {
		$log = new Log();
		$log->info( 'a', 'b' );
		$log->clear();
		$this->assertSame( array(), $log->entries() );

		$this->options[ Log::OPTION ] = array( 'garbage', array( 'message' => 'kept' ) );
		$this->assertSame( 'kept', $log->entries()[0]['message'] );
	}
}
