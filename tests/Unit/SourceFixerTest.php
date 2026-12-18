<?php
/**
 * Tests for SourceFixer.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use RepoUpdater\Tests\Unit\Fakes\FakeRegistry;
use RepoUpdater\Tests\Unit\Fakes\LocalFilesystem;
use RepoUpdater\Updater\SourceException;
use RepoUpdater\Updater\SourceFixer;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Tests run without WordPress.

/**
 * Tests for RepoUpdater\Updater\SourceFixer.
 */
#[CoversClass( SourceFixer::class )]
final class SourceFixerTest extends TestCase {
	use PackageTestHelper;

	private string $remote;
	private SourceFixer $fixer;

	protected function setUp(): void {
		parent::setUp();
		$this->remote = sys_get_temp_dir() . '/repoupdater-test-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->remote );
		$this->fixer = new SourceFixer(
			new FakeRegistry( array( 'my-plugin/my-plugin.php' => self::plugin_data() ) ),
			new LocalFilesystem()
		);
		Functions\when( 'is_wp_error' )->alias( static fn( $thing ): bool => $thing instanceof \WP_Error );
		Functions\when( 'get_site_transient' )->justReturn( false );
		Functions\when( 'esc_html' )->alias( static fn( string $text ): string => htmlspecialchars( $text, ENT_QUOTES ) );
	}

	protected function tearDown(): void {
		self::remove( $this->remote );
		parent::tearDown();
	}

	private static function remove( string $path ): void {
		if ( is_dir( $path ) && ! is_link( $path ) ) {
			foreach ( array_diff( (array) scandir( $path ), array( '.', '..' ) ) as $entry ) {
				self::remove( $path . '/' . $entry );
			}
			rmdir( $path );
		} elseif ( file_exists( $path ) ) {
			unlink( $path );
		}
	}

	/**
	 * Creates files below the remote source dir.
	 *
	 * @param array<int, string> $files Relative file paths.
	 */
	private function unpack( array $files ): void {
		foreach ( $files as $file ) {
			$path = $this->remote . '/' . $file;
			if ( ! is_dir( dirname( $path ) ) ) {
				mkdir( dirname( $path ), 0777, true );
			}
			file_put_contents( $path, '<?php // ' . $file );
		}
	}

	private function hook_extra(): array {
		return array(
			'plugin' => 'my-plugin/my-plugin.php',
			'type'   => 'plugin',
			'action' => 'update',
		);
	}

	public function test_correct_folder_is_kept(): void {
		$this->unpack( array( 'my-plugin/my-plugin.php' ) );

		$result = $this->fixer->filter_source( $this->remote . '/my-plugin/', $this->remote . '/', null, $this->hook_extra() );

		$this->assertSame( $this->remote . '/my-plugin/', $result );
	}

	public function test_wrongly_named_folder_is_renamed(): void {
		$this->unpack( array( 'my-plugin-1.2.0/my-plugin.php', 'my-plugin-1.2.0/src/A.php' ) );

		$result = $this->fixer->filter_source( $this->remote . '/my-plugin-1.2.0/', $this->remote . '/', null, $this->hook_extra() );

		$this->assertSame( $this->remote . '/my-plugin/', $result );
		$this->assertFileExists( $this->remote . '/my-plugin/my-plugin.php' );
		$this->assertFileExists( $this->remote . '/my-plugin/src/A.php' );
		$this->assertDirectoryDoesNotExist( $this->remote . '/my-plugin-1.2.0' );
	}

	public function test_files_in_zip_root_are_wrapped_in_folder(): void {
		$this->unpack( array( 'my-plugin.php', 'readme.txt', 'src/A.php' ) );

		$result = $this->fixer->filter_source( $this->remote . '/', $this->remote . '/', null, $this->hook_extra() );

		$this->assertSame( $this->remote . '/my-plugin/', $result );
		$this->assertFileExists( $this->remote . '/my-plugin/my-plugin.php' );
		$this->assertFileExists( $this->remote . '/my-plugin/readme.txt' );
		$this->assertFileExists( $this->remote . '/my-plugin/src/A.php' );
		$this->assertSame( array( 'my-plugin' ), array_values( array_diff( (array) scandir( $this->remote ), array( '.', '..' ) ) ) );
	}

	public function test_missing_main_file_is_an_error(): void {
		$this->unpack( array( 'something-else/other.php' ) );

		$result = $this->fixer->filter_source( $this->remote . '/something-else/', $this->remote . '/', null, $this->hook_extra() );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'repoupdater_invalid_package', $result->get_error_code() );
		$this->assertStringContainsString( 'my-plugin/my-plugin.php', $result->get_error_message() );
	}

	public function test_error_messages_are_escaped(): void {
		// A filesystem that cannot move a file whose name (from the zip) contains HTML.
		$filesystem = new class() implements \RepoUpdater\Filesystem\Filesystem {
			public function exists( string $path ): bool {
				return false;
			}

			public function is_dir( string $path ): bool {
				return true;
			}

			public function mkdir( string $path ): bool {
				return true;
			}

			public function move( string $from, string $to ): bool {
				return false;
			}

			public function list( string $path ): array {
				return array( '<img src=x onerror=alert(1)>.php' );
			}
		};
		$fixer      = new SourceFixer( new FakeRegistry( array( 'my-plugin/my-plugin.php' => self::plugin_data() ) ), $filesystem );

		$result = $fixer->filter_source( $this->remote . '/', $this->remote . '/', null, $this->hook_extra() );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( '&lt;img', $result->get_error_message() );
		$this->assertStringNotContainsString( '<img', $result->get_error_message() );
	}

	public function test_slug_folder_next_to_other_files_is_an_error(): void {
		$this->unpack( array( 'my-plugin/my-plugin.php', 'README.md' ) );

		$this->expectException( SourceException::class );
		$this->fixer->fix( $this->remote . '/', $this->remote . '/', self::package() );
	}

	public function test_source_outside_remote_source_is_an_error(): void {
		$this->expectException( SourceException::class );
		$this->fixer->fix( '/etc/', $this->remote . '/', self::package() );
	}

	public function test_theme_folder_is_renamed_and_needs_style_css(): void {
		$fixer = new SourceFixer( new FakeRegistry( array(), array( 'my-theme' => self::theme_data() ) ), new LocalFilesystem() );
		$this->unpack( array( 'my-theme-2.1.0/style.css', 'my-theme-2.1.0/functions.php' ) );

		$result = $fixer->filter_source(
			$this->remote . '/my-theme-2.1.0/',
			$this->remote . '/',
			null,
			array(
				'theme'  => 'my-theme',
				'type'   => 'theme',
				'action' => 'update',
			)
		);

		$this->assertSame( $this->remote . '/my-theme/', $result );
		$this->assertFileExists( $this->remote . '/my-theme/style.css' );
	}

	public function test_theme_without_style_css_is_an_error(): void {
		$fixer = new SourceFixer( new FakeRegistry( array(), array( 'my-theme' => self::theme_data() ) ), new LocalFilesystem() );
		$this->unpack( array( 'my-theme/index.php' ) );

		$result = $fixer->filter_source( $this->remote . '/my-theme/', $this->remote . '/', null, array( 'theme' => 'my-theme' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'my-theme/style.css', $result->get_error_message() );
	}

	public function test_other_plugins_and_installs_are_untouched(): void {
		$source = $this->remote . '/whatever/';

		$this->assertSame( $source, $this->fixer->filter_source( $source, $this->remote . '/', null, array( 'plugin' => 'other/other.php' ) ) );
		$this->assertSame(
			$source,
			$this->fixer->filter_source(
				$source,
				$this->remote . '/',
				null,
				array(
					'type'   => 'plugin',
					'action' => 'install',
				)
			)
		);
		$this->assertSame( $source, $this->fixer->filter_source( $source, $this->remote . '/', null, array( 'theme' => 'x' ) ) );
	}

	public function test_errors_from_earlier_filters_pass_through(): void {
		$error = new \WP_Error( 'earlier', 'failed' );

		$this->assertSame( $error, $this->fixer->filter_source( $error, $this->remote . '/', null, $this->hook_extra() ) );
	}
}
