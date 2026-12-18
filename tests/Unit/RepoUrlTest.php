<?php
/**
 * Tests for RepoUrl.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use RepoUpdater\Package\RepoUrl;

/**
 * Tests for RepoUpdater\Package\RepoUrl.
 */
#[CoversClass( RepoUrl::class )]
final class RepoUrlTest extends TestCase {

	/**
	 * @return array<string, array{string, string, string}>
	 */
	public static function valid_uris(): array {
		return array(
			'plain'          => array( 'https://github.com/acme/my-plugin', 'acme', 'my-plugin' ),
			'trailing slash' => array( 'https://github.com/acme/my-plugin/', 'acme', 'my-plugin' ),
			'.git suffix'    => array( 'https://github.com/acme/my-plugin.git', 'acme', 'my-plugin' ),
			'whitespace'     => array( '  https://github.com/Acme-Org/my_plugin.v2 ', 'Acme-Org', 'my_plugin.v2' ),
		);
	}

	#[DataProvider( 'valid_uris' )]
	public function test_parses_github_urls( string $uri, string $owner, string $repo ): void {
		$url = RepoUrl::parse( $uri );

		$this->assertNotNull( $url );
		$this->assertSame( $owner, $url->owner );
		$this->assertSame( $repo, $url->repo );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function invalid_uris(): array {
		return array(
			'empty'          => array( '' ),
			'http'           => array( 'http://github.com/acme/my-plugin' ),
			'other host'     => array( 'https://gitlab.com/acme/my-plugin' ),
			'lookalike host' => array( 'https://github.com.evil.example/acme/my-plugin' ),
			'subdomain'      => array( 'https://api.github.com/acme/my-plugin' ),
			'owner only'     => array( 'https://github.com/acme' ),
			'deeper path'    => array( 'https://github.com/acme/my-plugin/releases' ),
			'query'          => array( 'https://github.com/acme/my-plugin?x=1' ),
			'dot dot repo'   => array( 'https://github.com/acme/..' ),
			'only .git'      => array( 'https://github.com/acme/.git' ),
			'wordpress.org'  => array( 'https://wordpress.org/plugins/my-plugin/' ),
			'non-url'        => array( 'my-plugin' ),
			'bad owner char' => array( 'https://github.com/ac_me/my-plugin' ),
		);
	}

	#[DataProvider( 'invalid_uris' )]
	public function test_rejects_other_uris( string $uri ): void {
		$this->assertNull( RepoUrl::parse( $uri ) );
	}

	public function test_urls(): void {
		$url = RepoUrl::parse( 'https://github.com/Acme/My-Plugin' );
		$this->assertNotNull( $url );

		$this->assertSame( 'Acme/My-Plugin', $url->full_name() );
		$this->assertSame( 'https://github.com/Acme/My-Plugin', $url->html_url() );
		$this->assertSame( 'https://api.github.com/repos/Acme/My-Plugin/releases', $url->api_url( 'releases' ) );
		$this->assertSame( 'acme/my-plugin', $url->key() );
	}
}
