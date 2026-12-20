<?php
/**
 * Tests for GitHubProvider.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Tests\Unit;

use Brain\Monkey\Filters;
use PHPUnit\Framework\Attributes\CoversClass;
use RepoUpdater\GitHub\GitHubProvider;
use RepoUpdater\GitHub\ReleaseSelector;
use RepoUpdater\Http\HttpException;
use RepoUpdater\Http\Response;
use RepoUpdater\Package\RepoUrl;
use RepoUpdater\Storage\TokenVault;
use RepoUpdater\Tests\Unit\Fakes\FakeClient;
use RepoUpdater\Tests\Unit\Fakes\InMemoryReleaseCache;

/**
 * Tests for RepoUpdater\GitHub\GitHubProvider.
 */
#[CoversClass( GitHubProvider::class )]
final class GitHubProviderTest extends TestCase {
	use PackageTestHelper;

	private FakeClient $client;
	private InMemoryReleaseCache $cache;
	private GitHubProvider $provider;
	private RepoUrl $repo;

	/** @var array<string, mixed> */
	private array $constants = array();

	protected function setUp(): void {
		parent::setUp();
		$this->client    = new FakeClient();
		$this->cache     = new InMemoryReleaseCache();
		$this->constants = array();
		$tokens          = new TokenVault( fn( string $name ): mixed => $this->constants[ $name ] ?? null );
		$this->provider  = new GitHubProvider( $this->client, $this->cache, new ReleaseSelector(), $tokens );
		$this->repo      = self::package()->repo;
		\Brain\Monkey\Functions\when( 'get_option' )->justReturn( array() );
		\Brain\Monkey\Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
	}

	private static function fixture(): string {
		return (string) file_get_contents( __DIR__ . '/../fixtures/github-releases.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	private function ok(): Response {
		return new Response( 200, self::fixture(), array( 'etag' => 'W/"abc"' ) );
	}

	public function test_fetches_and_selects_latest_release(): void {
		$this->client->queue[] = $this->ok();

		$release = $this->provider->latest_release( self::package() );

		$this->assertNotNull( $release );
		$this->assertSame( '1.2.0', $release->version );
		$this->assertCount( 1, $this->client->requests );
		$this->assertSame( 'https://api.github.com/repos/acme/my-plugin/releases?per_page=30', $this->client->requests[0]['url'] );
		$this->assertSame( 'application/vnd.github+json', $this->client->requests[0]['headers']['Accept'] );
		$this->assertArrayNotHasKey( 'If-None-Match', $this->client->requests[0]['headers'] );
		$this->assertSame( 'W/"abc"', $this->cache->get( $this->repo )['etag'] ?? null );
	}

	public function test_uses_fresh_cache_without_request(): void {
		$this->client->queue[] = $this->ok();
		$this->provider->releases( $this->repo );
		$this->provider->releases( $this->repo );

		$this->assertCount( 1, $this->client->requests );
	}

	public function test_force_bypasses_fresh_cache_with_conditional_request(): void {
		$this->client->queue[] = $this->ok();
		$this->client->queue[] = new Response( 304, '' );

		$this->provider->releases( $this->repo );
		$releases = $this->provider->releases( $this->repo, true );

		$this->assertCount( 2, $this->client->requests );
		$this->assertSame( 'W/"abc"', $this->client->requests[1]['headers']['If-None-Match'] );
		$this->assertCount( 6, $releases, '304 keeps the cached releases' );
	}

	public function test_stale_cache_triggers_conditional_request_and_304_refreshes_it(): void {
		$this->client->queue[] = $this->ok();
		$this->provider->releases( $this->repo );
		$entry                                  = (array) $this->cache->get( $this->repo );
		$entry['fresh_until']                   = time() - 1;
		$this->cache->entries['acme/my-plugin'] = $entry;

		$this->client->queue[] = new Response( 304, '' );
		$this->provider->releases( $this->repo );

		$this->assertSame( 'W/"abc"', $this->client->requests[1]['headers']['If-None-Match'] );
		$this->assertGreaterThan( time(), $this->cache->get( $this->repo )['fresh_until'] ?? 0 );
	}

	public function test_transport_error_returns_stale_data_and_records_error(): void {
		$this->client->queue[] = $this->ok();
		$this->provider->releases( $this->repo );
		$this->cache->entries['acme/my-plugin']['fresh_until'] = 0;

		$this->client->queue[] = new HttpException( 'cURL error 28: timed out' );
		$releases              = $this->provider->releases( $this->repo );

		$this->assertCount( 6, $releases );
		$this->assertSame( 'cURL error 28: timed out', $this->provider->last_error( $this->repo ) );
		$this->assertLessThanOrEqual( time() + GitHubProvider::ERROR_RETRY, $this->cache->get( $this->repo )['fresh_until'] ?? 0 );
	}

	public function test_error_without_cache_returns_nothing_and_does_not_retry_immediately(): void {
		$this->client->queue[] = new Response( 500, 'oops' );

		$this->assertNull( $this->provider->latest_release( self::package() ) );
		$this->assertSame( 'Unexpected response from GitHub: HTTP 500.', $this->provider->last_error( $this->repo ) );

		// The next call within the retry window does not hit GitHub.
		$this->assertNull( $this->provider->latest_release( self::package() ) );
		$this->assertCount( 1, $this->client->requests );
	}

	public function test_not_found_mentions_private_repos(): void {
		$this->client->queue[] = new Response( 404, '{"message":"Not Found"}' );

		$this->provider->releases( $this->repo );

		$this->assertStringContainsString( 'private', $this->provider->last_error( $this->repo ) );
	}

	public function test_invalid_json_is_an_error(): void {
		$this->client->queue[] = new Response( 200, '{"message":"not a list"}' );

		$this->assertSame( array(), $this->provider->releases( $this->repo ) );
		$this->assertSame( 'GitHub returned an invalid release list.', $this->provider->last_error( $this->repo ) );
	}

	public function test_rate_limit_blocks_until_reset(): void {
		$reset                 = time() + 1800;
		$this->client->queue[] = new Response(
			403,
			'{"message":"API rate limit exceeded"}',
			array(
				'x-ratelimit-remaining' => '0',
				'x-ratelimit-reset'     => (string) $reset,
			)
		);

		$this->provider->releases( $this->repo );

		$this->assertSame( $reset, $this->cache->blocked );
		$this->assertStringContainsString( 'rate limit', $this->provider->last_error( $this->repo ) );

		// While blocked, even a forced check does not call GitHub.
		$this->provider->releases( $this->repo, true );
		$this->assertCount( 1, $this->client->requests );
	}

	public function test_retry_after_is_respected(): void {
		$this->client->queue[] = new Response( 429, '', array( 'retry-after' => '120' ) );

		$this->provider->releases( $this->repo );

		$this->assertEqualsWithDelta( time() + 120, $this->cache->blocked, 2 );
	}

	public function test_plain_403_is_not_treated_as_rate_limit(): void {
		$this->client->queue[] = new Response( 403, '{"message":"Forbidden"}', array( 'x-ratelimit-remaining' => '42' ) );

		$this->provider->releases( $this->repo );

		$this->assertSame( 0, $this->cache->blocked );
		$this->assertSame( 'Unexpected response from GitHub: HTTP 403.', $this->provider->last_error( $this->repo ) );
	}

	public function test_successful_request_clears_error(): void {
		$this->client->queue[] = new Response( 500, '' );
		$this->provider->releases( $this->repo );
		$this->client->queue[] = $this->ok();

		$this->provider->releases( $this->repo, true );

		$this->assertSame( '', $this->provider->last_error( $this->repo ) );
	}

	public function test_ttl_is_filterable(): void {
		Filters\expectApplied( 'repoupdater/cache_ttl' )->andReturn( 600 );
		$this->client->queue[] = $this->ok();

		$this->provider->releases( $this->repo );

		$this->assertEqualsWithDelta( time() + 600, $this->cache->get( $this->repo )['fresh_until'] ?? 0, 2 );
	}

	public function test_anonymous_requests_have_no_authorization_header(): void {
		$this->client->queue[] = $this->ok();

		$this->provider->releases( $this->repo );

		$this->assertArrayNotHasKey( 'Authorization', $this->client->requests[0]['headers'] );
	}

	public function test_token_is_sent_to_the_api(): void {
		$this->constants['REPOUPDATER_TOKENS'] = array( 'acme/my-plugin' => 'github_pat_secret' );
		$this->client->queue[]                 = $this->ok();

		$this->provider->releases( $this->repo );

		$this->assertSame( 'Bearer github_pat_secret', $this->client->requests[0]['headers']['Authorization'] );
		$this->assertStringStartsWith( 'https://api.github.com/', $this->client->requests[0]['url'] );
	}

	public function test_unauthorized_token_error(): void {
		$this->constants['REPOUPDATER_GITHUB_TOKEN'] = 'expired';
		$this->client->queue[]                       = new Response( 401, '{"message":"Bad credentials"}' );

		$this->provider->releases( $this->repo );

		$this->assertStringContainsString( 'rejected the token', $this->provider->last_error( $this->repo ) );
	}

	public function test_not_found_with_token_mentions_access(): void {
		$this->constants['REPOUPDATER_GITHUB_TOKEN'] = 'ghp_x';
		$this->client->queue[]                       = new Response( 404, '{"message":"Not Found"}' );

		$this->provider->releases( $this->repo );

		$this->assertStringContainsString( 'token has no access', $this->provider->last_error( $this->repo ) );
	}

	public function test_package_url_is_the_api_asset_url(): void {
		$this->client->queue[] = $this->ok();
		$release               = $this->provider->latest_release( self::package() );
		$this->assertNotNull( $release );

		$this->assertSame( 'https://api.github.com/repos/acme/my-plugin/releases/assets/30', $this->provider->package_url( self::package(), $release ) );
	}

	public function test_cache_only_reads_do_not_call_github(): void {
		$this->assertNull( $this->provider->cached_release( self::package() ) );
		$this->assertNull( $this->provider->status( $this->repo ) );
		$this->assertCount( 0, $this->client->requests );

		$this->client->queue[] = $this->ok();
		$this->provider->releases( $this->repo );

		$this->assertSame( '1.2.0', $this->provider->cached_release( self::package() )?->version );
		$this->assertSame( '', $this->provider->status( $this->repo )['error'] ?? null );
		$this->assertCount( 1, $this->client->requests );
	}

	public function test_recent_releases_newest_first(): void {
		$this->client->queue[] = $this->ok();

		$versions = array_map( static fn( $r ) => $r->version, $this->provider->recent_releases( self::package( array( 'Update Channel' => 'beta' ) ) ) );

		$this->assertSame( array( '2.0.0-beta.1', '1.2.0', '1.1.0' ), $versions );
	}

	public function test_token_test_messages(): void {
		$this->client->queue[] = new Response(
			200,
			'{}',
			array(
				'x-ratelimit-remaining' => '4999',
				'x-ratelimit-limit'     => '5000',
			)
		);
		$this->assertSame( 'The token works. 4999 of 5000 API requests left this hour.', $this->provider->test_token( 'ghp_x' ) );
		$this->assertSame( 'https://api.github.com/rate_limit', $this->client->requests[0]['url'] );
		$this->assertSame( 'Bearer ghp_x', $this->client->requests[0]['headers']['Authorization'] );

		$this->client->queue[] = new Response( 200, '{}' );
		$this->assertSame( 'The token works and can read acme/my-plugin.', $this->provider->test_token( 'ghp_x', $this->repo ) );
		$this->assertSame( 'https://api.github.com/repos/acme/my-plugin', $this->client->requests[1]['url'] );
	}

	public function test_token_test_failures(): void {
		$this->client->queue[] = new Response( 401, '{}' );
		try {
			$this->provider->test_token( 'bad' );
			$this->fail( 'expected exception' );
		} catch ( HttpException $e ) {
			$this->assertStringContainsString( 'rejected', $e->getMessage() );
		}

		$this->client->queue[] = new Response( 404, '{}' );
		$this->expectExceptionMessage( 'no access to acme/my-plugin' );
		$this->provider->test_token( 'ghp_x', $this->repo );
	}

	public function test_normalize_skips_malformed_items(): void {
		$releases = GitHubProvider::normalize_releases(
			array(
				'not an array',
				array( 'name' => 'no tag' ),
				array(
					'tag_name' => 'v1.0.0',
					'assets'   => array( 'bad', array( 'id' => 1 ), array( 'name' => 'a.zip' ) ),
				),
			)
		);

		$this->assertCount( 1, $releases );
		$this->assertSame( 'v1.0.0', $releases[0]['tag'] );
		$this->assertCount( 1, (array) $releases[0]['assets'] );
	}
}
