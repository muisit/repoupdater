<?php
/**
 * Tests for TokenSafeClient.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use RepoUpdater\Http\Response;
use RepoUpdater\Http\TokenSafeClient;
use RepoUpdater\Tests\Unit\Fakes\FakeClient;

/**
 * Tests for RepoUpdater\Http\TokenSafeClient. Redirects of downloads are covered by DownloaderTest.
 */
#[CoversClass( TokenSafeClient::class )]
final class TokenSafeClientTest extends TestCase {

	private const API = array(
		'Authorization' => 'Bearer x',
		'Accept'        => 'application/vnd.github+json',
	);

	public function test_headers_for_host(): void {
		$this->assertSame( self::API, TokenSafeClient::headers_for_host( 'api.github.com', self::API ) );
		$this->assertSame( array( 'Accept' => 'application/octet-stream' ), TokenSafeClient::headers_for_host( 'objects.githubusercontent.com', self::API ) );
	}

	public function test_renamed_repository_keeps_the_token_only_on_the_api_host(): void {
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		$client        = new FakeClient();
		$client->queue = array(
			new Response( 301, '', array( 'location' => 'https://api.github.com/repositories/1/releases' ) ),
			new Response( 302, '', array( 'location' => 'https://elsewhere.example/releases' ) ),
			new Response( 200, '[]' ),
		);

		$response = ( new TokenSafeClient( $client ) )->get( 'https://api.github.com/repos/acme/old/releases', self::API );

		$this->assertSame( 200, $response->status );
		$this->assertSame( 'Bearer x', $client->requests[1]['headers']['Authorization'] );
		$this->assertArrayNotHasKey( 'Authorization', $client->requests[2]['headers'] );
		foreach ( $client->requests as $request ) {
			$this->assertSame( 0, $request['options']['redirection'] );
		}
	}
}
