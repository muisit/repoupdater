<?php
/**
 * Tests for info.json and checksum handling.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Tests\Unit;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use RepoUpdater\GitHub\Asset;
use RepoUpdater\GitHub\GitHubProvider;
use RepoUpdater\GitHub\Release;
use RepoUpdater\GitHub\ReleaseMetadata;
use RepoUpdater\GitHub\ReleaseSelector;
use RepoUpdater\Http\HttpException;
use RepoUpdater\Http\Response;
use RepoUpdater\Storage\Log;
use RepoUpdater\Storage\TokenVault;
use RepoUpdater\Tests\Unit\Fakes\FakeClient;
use RepoUpdater\Tests\Unit\Fakes\InMemoryReleaseCache;
use RepoUpdater\Updater\PackageStatus;

/**
 * Tests for release metadata, checksums and package status.
 */
#[CoversClass( ReleaseMetadata::class )]
#[CoversClass( GitHubProvider::class )]
#[CoversClass( ReleaseSelector::class )]
#[CoversClass( PackageStatus::class )]
final class ReleaseMetadataTest extends TestCase {
	use PackageTestHelper;

	private const HASH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

	private FakeClient $client;
	private InMemoryReleaseCache $cache;
	private GitHubProvider $provider;

	/** @var array<string, mixed> */
	private array $transients = array();

	/** @var array<string, mixed> */
	private array $options = array();

	protected function setUp(): void {
		parent::setUp();
		$this->client     = new FakeClient();
		$this->cache      = new InMemoryReleaseCache();
		$this->transients = array();
		$this->options    = array();
		$this->provider   = new GitHubProvider( $this->client, $this->cache, new ReleaseSelector(), new TokenVault( static fn(): mixed => null ), new Log() );

		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'get_option' )->alias( fn( string $key, $fallback = false ) => $this->options[ $key ] ?? $fallback );
		Functions\when( 'update_option' )->alias(
			function ( string $key, $value ): bool {
				$this->options[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'get_transient' )->alias( fn( string $key ) => $this->transients[ $key ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( string $key, $value ): bool {
				$this->transients[ $key ] = $value;
				return true;
			}
		);
	}

	private static function release( bool $info = true, bool $checksum = true ): Release {
		return new Release(
			'1.2.0',
			'v1.2.0',
			false,
			'',
			'',
			'',
			new Asset( 30, 'my-plugin.zip', '', '', 1 ),
			$info ? new Asset( 31, 'info.json', '', '', 1 ) : null,
			$checksum ? new Asset( 32, 'my-plugin.zip.sha256', '', '', 1 ) : null
		);
	}

	public function test_parses_info_json(): void {
		$metadata = ReleaseMetadata::from_json( "\xEF\xBB\xBF" . '{"requires":"6.5","requires_php":"8.2.1","tested":" 7.2 ","sha256":"' . strtoupper( self::HASH ) . '","extra":[1]}' );

		$this->assertNotNull( $metadata );
		$this->assertSame( array( '6.5', '8.2.1', '7.2', self::HASH ), array( $metadata->requires, $metadata->requires_php, $metadata->tested, $metadata->sha256 ) );
	}

	public function test_ignores_bad_values_but_not_a_bad_checksum(): void {
		$metadata = ReleaseMetadata::from_json( '{"requires":"<b>6","requires_php":8.1,"tested":null,"sha256":["x"]}' );

		$this->assertNotNull( $metadata );
		$this->assertSame( array( '', '', '', 'invalid' ), array( $metadata->requires, $metadata->requires_php, $metadata->tested, $metadata->sha256 ) );
		$this->assertNull( ReleaseMetadata::from_json( 'nope' ) );
		$this->assertNull( ReleaseMetadata::from_json( '["a"]' ) );
		$this->assertNull( ReleaseMetadata::from_json( '"a"' ) );
	}

	public function test_selector_finds_info_and_checksum_assets(): void {
		$releases = array(
			array(
				'tag'    => 'v1.2.0',
				'assets' => array(
					array(
						'id'   => 1,
						'name' => 'info.json',
					),
					array(
						'id'   => 2,
						'name' => 'my-plugin-1.2.0.zip',
					),
					array(
						'id'   => 3,
						'name' => 'my-plugin-1.2.0.zip.sha256',
					),
				),
			),
		);
		$release  = ( new ReleaseSelector() )->select( $releases, self::package( array( 'Release Asset' => '*' ) ) );

		$this->assertSame( 2, $release?->asset->id, 'a broad pattern still only matches zips' );
		$this->assertSame( 1, $release->info?->id );
		$this->assertSame( 3, $release->checksum?->id );
	}

	public function test_asset_pattern_filter(): void {
		$assets = array( new Asset( 1, 'free.zip', '', '', 1 ), new Asset( 2, 'pro.zip', '', '', 1 ) );
		$this->assertNull( ReleaseSelector::match_asset( $assets, self::package() ) );

		Filters\expectApplied( 'repoupdater/asset_pattern' )->andReturn( 'pro*.zip' );
		$this->assertSame( 2, ReleaseSelector::match_asset( $assets, self::package() )?->id );
	}

	public function test_metadata_is_fetched_once(): void {
		$this->client->queue[] = new Response( 302, '', array( 'location' => 'https://objects.githubusercontent.com/info' ) );
		$this->client->queue[] = new Response( 200, '{"requires":"6.5"}' );

		$this->assertSame( '6.5', $this->provider->metadata( self::package(), self::release() )->requires );
		$this->assertSame( '6.5', $this->provider->metadata( self::package(), self::release() )->requires );
		$this->assertCount( 2, $this->client->requests );
		$this->assertSame( 'https://api.github.com/repos/acme/my-plugin/releases/assets/31', $this->client->requests[0]['url'] );
		$this->assertSame( '', $this->provider->metadata( self::package(), self::release( false ) )->requires );
	}

	public function test_metadata_failure_is_harmless_and_not_retried_immediately(): void {
		$this->client->queue[] = new Response( 500, '' );

		$this->assertSame( '', $this->provider->metadata( self::package(), self::release() )->requires );
		$this->assertSame( '', $this->provider->metadata( self::package(), self::release() )->requires );
		$this->assertCount( 1, $this->client->requests );
	}

	public function test_metadata_respects_the_rate_limit(): void {
		$this->cache->blocked = time() + 100;
		$this->provider->metadata( self::package(), self::release() );
		$this->assertCount( 0, $this->client->requests );
	}

	public function test_checksums_from_both_files(): void {
		$other                 = str_repeat( 'b', 64 );
		$this->client->queue[] = new Response( 200, '{"sha256":"' . self::HASH . '"}' );
		$this->client->queue[] = new Response( 200, strtoupper( $other ) . "  dist/my-plugin.zip\n" );

		$this->assertSame( array( self::HASH, $other ), $this->provider->checksums( self::package(), self::release() ) );
	}

	public function test_no_checksums(): void {
		$this->client->queue[] = new Response( 200, '{"requires":"6.5"}' );

		$this->assertSame( array(), $this->provider->checksums( self::package(), self::release( true, false ) ) );
		$this->assertSame( array(), $this->provider->checksums( self::package(), self::release( false, false ) ) );
	}

	/**
	 * @return array<string, array{Response}>
	 */
	public static function unreadable_checksums(): array {
		return array(
			'server error' => array( new Response( 500, self::HASH ) ),
			'empty'        => array( new Response( 200, '' ) ),
			'too short'    => array( new Response( 200, 'abc  my-plugin.zip' ) ),
			'html'         => array( new Response( 200, '<html>' ) ),
		);
	}

	#[DataProvider( 'unreadable_checksums' )]
	public function test_unreadable_checksum_is_an_error( Response $response ): void {
		$this->client->queue[] = $response;

		$this->expectException( HttpException::class );
		$this->provider->checksums( self::package(), self::release( false, true ) );
	}

	public function test_invalid_info_json_blocks_verification(): void {
		$this->client->queue[] = new Response( 200, '<html>' );

		$this->expectException( HttpException::class );
		$this->provider->checksums( self::package(), self::release( true, false ) );
	}

	public function test_package_status_and_log_for_releases_without_zip(): void {
		$this->assertSame( PackageStatus::UNCHECKED, $this->provider->package_status( self::package() )->state );

		$this->client->queue[] = new Response( 200, (string) file_get_contents( __DIR__ . '/../fixtures/github-releases.json' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->provider->latest_release( self::package() );
		$this->provider->latest_release( self::package() );

		$this->assertSame( PackageStatus::UPDATE, $this->provider->package_status( self::package() )->state );
		$this->assertSame( PackageStatus::CURRENT, $this->provider->package_status( self::package( array( 'Version' => '1.2.0' ) ) )->state );
		$this->assertSame( PackageStatus::NO_RELEASE, $this->provider->package_status( self::package( array( 'Release Asset' => 'nope.zip' ) ) )->state );

		$messages = array_column( ( new Log() )->entries(), 'message' );
		$this->assertCount( 1, preg_grep( '/^Skipped release v1\.3\.0/', $messages ), 'logged once' );

		$this->client->queue[] = new Response( 500, '' );
		$this->provider->releases( self::package()->repo, true );
		$status = $this->provider->package_status( self::package() );
		$this->assertSame( PackageStatus::ERROR, $status->state );
		$this->assertSame( '1.2.0', $status->latest?->version );
	}
}
