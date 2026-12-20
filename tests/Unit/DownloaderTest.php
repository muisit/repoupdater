<?php
/**
 * Tests for Downloader.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use RepoUpdater\GitHub\GitHubProvider;
use RepoUpdater\GitHub\ReleaseSelector;
use RepoUpdater\Http\HttpException;
use RepoUpdater\Http\Response;
use RepoUpdater\Storage\TokenVault;
use RepoUpdater\Tests\Unit\Fakes\FakeClient;
use RepoUpdater\Tests\Unit\Fakes\FakeRegistry;
use RepoUpdater\Tests\Unit\Fakes\InMemoryReleaseCache;
use RepoUpdater\Updater\Downloader;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Tests run without WordPress.

/**
 * Tests for RepoUpdater\Updater\Downloader.
 */
#[CoversClass( Downloader::class )]
final class DownloaderTest extends TestCase {
	use PackageTestHelper;

	private const ASSET_URL = 'https://api.github.com/repos/acme/my-plugin/releases/assets/30';
	private const SIGNED    = 'https://objects.githubusercontent.com/github-production-release-asset/123?X-Amz-Signature=abc';
	private const ZIP       = "PK\x03\x04rest-of-zip";
	private const TOKEN     = 'github_pat_SECRET';

	private FakeClient $client;
	private InMemoryReleaseCache $cache;
	private Downloader $downloader;

	/** @var array<string, mixed> */
	private array $constants = array();

	/** @var array<int, string> */
	private array $files = array();

	protected function setUp(): void {
		parent::setUp();
		$this->client = new FakeClient();
		$this->cache  = new InMemoryReleaseCache();
		$this->cache_release( 'acme/my-plugin', 'my-plugin.zip' );
		$this->constants = array();
		$tokens          = new TokenVault( fn( string $name ): mixed => $this->constants[ $name ] ?? null );
		$provider        = new GitHubProvider( $this->client, $this->cache, new ReleaseSelector(), $tokens );
		$registry        = new FakeRegistry( array( 'my-plugin/my-plugin.php' => self::plugin_data() ) );

		$this->downloader = new Downloader(
			$registry,
			$provider,
			$this->client,
			function (): string {
				$file          = (string) tempnam( sys_get_temp_dir(), 'ru-dl-' );
				$this->files[] = $file;
				return $file;
			}
		);

		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_delete_file' )->alias(
			static function ( string $file ): void {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
		);
		Functions\when( 'esc_html' )->alias( static fn( string $text ): string => htmlspecialchars( $text, ENT_QUOTES ) );
	}

	protected function tearDown(): void {
		foreach ( $this->files as $file ) {
			if ( file_exists( $file ) ) {
				unlink( $file );
			}
		}
		parent::tearDown();
	}

	/**
	 * Puts a release with this zip (asset 30) in the cache, optionally with a .sha256 asset (32).
	 */
	private function cache_release( string $repo, string $zip, bool $checksum = false, int $zip_id = 30 ): void {
		$assets = array(
			array(
				'id'   => $zip_id,
				'name' => $zip,
			),
		);
		if ( $checksum ) {
			$assets[] = array(
				'id'   => 32,
				'name' => $zip . '.sha256',
			);
		}
		$this->cache->entries[ $repo ] = array(
			'releases'    => array(
				array(
					'tag'    => 'v1.2.0',
					'assets' => $assets,
				),
			),
			'etag'        => '',
			'fresh_until' => time() + 1000,
			'checked_at'  => time(),
			'error'       => '',
		);
	}

	private function hook_extra(): array {
		return array( 'plugin' => 'my-plugin/my-plugin.php' );
	}

	/**
	 * Asserts that no request except those to api.github.com carried the token, in any header.
	 */
	private function assert_token_only_sent_to_api(): void {
		foreach ( $this->client->requests as $request ) {
			$host = (string) parse_url( $request['url'], PHP_URL_HOST );
			if ( 'api.github.com' === $host ) {
				continue;
			}
			$this->assertArrayNotHasKey( 'Authorization', $request['headers'], 'Authorization sent to ' . $host );
			$this->assertStringNotContainsString( self::TOKEN, (string) json_encode( $request['headers'] ), 'Token sent to ' . $host );
		}
	}

	public function test_private_download_follows_redirect_without_token(): void {
		$this->constants['REPOUPDATER_GITHUB_TOKEN'] = self::TOKEN;
		$this->client->queue[]                       = new Response( 302, '', array( 'location' => self::SIGNED ) );
		$this->client->queue[]                       = new Response( 200, self::ZIP );

		$file = $this->downloader->filter_download( false, self::ASSET_URL, null, $this->hook_extra() );

		$this->assertIsString( $file );
		$this->assertSame( self::ZIP, file_get_contents( $file ) );
		$this->assertCount( 2, $this->client->requests );

		$api = $this->client->requests[0];
		$this->assertSame( self::ASSET_URL, $api['url'] );
		$this->assertSame( 'Bearer ' . self::TOKEN, $api['headers']['Authorization'] );
		$this->assertSame( 'application/octet-stream', $api['headers']['Accept'] );
		$this->assertSame( 0, $api['options']['redirection'], 'redirects must not be followed automatically' );

		$storage = $this->client->requests[1];
		$this->assertSame( self::SIGNED, $storage['url'] );
		$this->assertSame( 0, $storage['options']['redirection'] );
		$this->assert_token_only_sent_to_api();
	}

	public function test_public_download_sends_no_token(): void {
		$this->client->queue[] = new Response( 302, '', array( 'location' => self::SIGNED ) );
		$this->client->queue[] = new Response( 200, self::ZIP );

		$file = $this->downloader->filter_download( false, self::ASSET_URL, null, $this->hook_extra() );

		$this->assertIsString( $file );
		$this->assertArrayNotHasKey( 'Authorization', $this->client->requests[0]['headers'] );
	}

	public function test_lookalike_host_does_not_get_the_token(): void {
		$this->constants['REPOUPDATER_GITHUB_TOKEN'] = self::TOKEN;
		$this->client->queue[]                       = new Response( 302, '', array( 'location' => 'https://api.github.com.evil.example/steal' ) );
		$this->client->queue[]                       = new Response( 302, '', array( 'location' => 'https://evil.example/api.github.com/x' ) );
		$this->client->queue[]                       = new Response( 200, self::ZIP );

		$this->downloader->filter_download( false, self::ASSET_URL, null, $this->hook_extra() );

		$this->assertCount( 3, $this->client->requests );
		$this->assert_token_only_sent_to_api();
	}

	public function test_relative_redirect_on_api_host_keeps_token(): void {
		$this->constants['REPOUPDATER_GITHUB_TOKEN'] = self::TOKEN;
		$this->client->queue[]                       = new Response( 307, '', array( 'location' => '/repositories/1/releases/assets/30' ) );
		$this->client->queue[]                       = new Response( 200, self::ZIP );

		$this->downloader->filter_download( false, self::ASSET_URL, null, $this->hook_extra() );

		$this->assertSame( 'https://api.github.com/repositories/1/releases/assets/30', $this->client->requests[1]['url'] );
		$this->assertSame( 'Bearer ' . self::TOKEN, $this->client->requests[1]['headers']['Authorization'] );
	}

	public function test_http_redirect_is_refused(): void {
		$this->client->queue[] = new Response( 302, '', array( 'location' => 'http://objects.githubusercontent.com/x' ) );

		$result = $this->downloader->filter_download( false, self::ASSET_URL, null, $this->hook_extra() );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'non-HTTPS', $result->get_error_message() );
		$this->assertCount( 1, $this->client->requests );
	}

	public function test_redirect_loop_stops(): void {
		for ( $i = 0; $i < 10; $i++ ) {
			$this->client->queue[] = new Response( 302, '', array( 'location' => self::SIGNED ) );
		}

		$result = $this->downloader->filter_download( false, self::ASSET_URL, null, $this->hook_extra() );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'Too many redirects', $result->get_error_message() );
		$this->assertCount( 6, $this->client->requests );
	}

	public function test_failure_returns_error_and_removes_temp_file(): void {
		$this->client->queue[] = new Response( 404, '{"message":"Not Found"}' );

		$result = $this->downloader->filter_download( false, self::ASSET_URL, null, $this->hook_extra() );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'repoupdater_download_failed', $result->get_error_code() );
		$this->assertStringContainsString( 'token', $result->get_error_message() );
		$this->assertFileDoesNotExist( $this->files[0] );
	}

	public function test_non_zip_download_is_an_error(): void {
		$this->client->queue[] = new Response( 200, '{"message":"this is json"}' );

		$result = $this->downloader->filter_download( false, self::ASSET_URL, null, $this->hook_extra() );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'not a zip', $result->get_error_message() );
		$this->assertFileDoesNotExist( $this->files[0] );
	}

	public function test_transport_error_is_an_error(): void {
		$this->client->queue[] = new HttpException( 'cURL error 28' );

		$result = $this->downloader->filter_download( false, self::ASSET_URL, null, $this->hook_extra() );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertFileDoesNotExist( $this->files[0] );
	}

	public function test_matching_checksum(): void {
		$this->constants['REPOUPDATER_GITHUB_TOKEN'] = self::TOKEN;
		$this->cache_release( 'acme/my-plugin', 'my-plugin.zip', true );
		$this->client->queue[] = new Response( 302, '', array( 'location' => self::SIGNED ) );
		$this->client->queue[] = new Response( 200, self::ZIP );
		$this->client->queue[] = new Response( 302, '', array( 'location' => self::SIGNED ) );
		$this->client->queue[] = new Response( 200, hash( 'sha256', self::ZIP ) . "  my-plugin.zip\n" );

		$this->assertIsString( $this->downloader->filter_download( false, self::ASSET_URL, null, $this->hook_extra() ) );
		$this->assertSame( 'https://api.github.com/repos/acme/my-plugin/releases/assets/32', $this->client->requests[2]['url'] );
		$this->assert_token_only_sent_to_api();
	}

	public function test_wrong_checksum_stops_the_update(): void {
		$this->cache_release( 'acme/my-plugin', 'my-plugin.zip', true );
		$this->client->queue[] = new Response( 200, self::ZIP );
		$this->client->queue[] = new Response( 200, hash( 'sha256', 'something else' ) );

		$result = $this->downloader->filter_download( false, self::ASSET_URL, null, $this->hook_extra() );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'does not match', $result->get_error_message() );
		$this->assertFileDoesNotExist( $this->files[0] );
	}

	public function test_unavailable_checksum_stops_the_update(): void {
		$this->cache_release( 'acme/my-plugin', 'my-plugin.zip', true );
		$this->client->queue[] = new Response( 200, self::ZIP );
		$this->client->queue[] = new Response( 500, '' );

		$this->assertInstanceOf( \WP_Error::class, $this->downloader->filter_download( false, self::ASSET_URL, null, $this->hook_extra() ) );
		$this->assertFileDoesNotExist( $this->files[0] );
	}

	public function test_asset_of_an_unknown_release_stops_the_update(): void {
		$this->client->queue[] = new Response( 200, self::ZIP );

		$result = $this->downloader->filter_download( false, 'https://api.github.com/repos/acme/my-plugin/releases/assets/99', null, $this->hook_extra() );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'cannot be verified', $result->get_error_message() );
	}

	public function test_theme_download(): void {
		$this->cache_release( 'acme/my-theme', 'my-theme.zip', false, 7 );
		$downloader            = new Downloader(
			new FakeRegistry( array(), array( 'my-theme' => self::theme_data() ) ),
			new GitHubProvider( $this->client, $this->cache, new ReleaseSelector(), new TokenVault( static fn(): mixed => null ) ),
			$this->client,
			function (): string {
				$file          = (string) tempnam( sys_get_temp_dir(), 'ru-dl-' );
				$this->files[] = $file;
				return $file;
			}
		);
		$this->client->queue[] = new Response( 302, '', array( 'location' => self::SIGNED ) );
		$this->client->queue[] = new Response( 200, self::ZIP );

		$file = $downloader->filter_download( false, 'https://api.github.com/repos/acme/my-theme/releases/assets/7', null, array( 'theme' => 'my-theme' ) );

		$this->assertIsString( $file );
		$this->assertSame( self::ZIP, file_get_contents( $file ) );
	}

	public function test_leaves_other_downloads_alone(): void {
		$cases = array(
			'earlier reply'    => array( 'path/to/file.zip', self::ASSET_URL, $this->hook_extra() ),
			'unmanaged plugin' => array( false, self::ASSET_URL, array( 'plugin' => 'other/other.php' ) ),
			'no plugin'        => array( false, self::ASSET_URL, array( 'theme' => 'x' ) ),
			'other repo'       => array( false, 'https://api.github.com/repos/evil/repo/releases/assets/1', $this->hook_extra() ),
			'not an asset url' => array( false, 'https://downloads.wordpress.org/plugin/x.zip', $this->hook_extra() ),
		);

		foreach ( $cases as $name => [ $reply, $url, $extra ] ) {
			$this->assertSame( $reply, $this->downloader->filter_download( $reply, $url, null, $extra ), $name );
		}
		$this->assertCount( 0, $this->client->requests );
	}

	public function test_repo_from_asset_url(): void {
		$this->assertSame( 'acme/my-plugin', Downloader::repo_from_asset_url( self::ASSET_URL )?->full_name() );
		$this->assertNull( Downloader::repo_from_asset_url( self::ASSET_URL . '?x=1' ) );
		$this->assertNull( Downloader::repo_from_asset_url( 'https://api.github.com.evil.example/repos/acme/my-plugin/releases/assets/30' ) );
	}
}
