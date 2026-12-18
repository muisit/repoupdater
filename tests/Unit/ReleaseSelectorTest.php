<?php
/**
 * Tests for ReleaseSelector.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use RepoUpdater\GitHub\Asset;
use RepoUpdater\GitHub\GitHubProvider;
use RepoUpdater\GitHub\Release;
use RepoUpdater\GitHub\ReleaseSelector;

/**
 * Tests for RepoUpdater\GitHub\ReleaseSelector.
 */
#[CoversClass( ReleaseSelector::class )]
#[CoversClass( Release::class )]
#[CoversClass( Asset::class )]
final class ReleaseSelectorTest extends TestCase {
	use PackageTestHelper;

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private static function releases(): array {
		$data = json_decode( (string) file_get_contents( __DIR__ . '/../fixtures/github-releases.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return GitHubProvider::normalize_releases( (array) $data );
	}

	public function test_stable_channel_picks_highest_stable_release_with_zip(): void {
		$release = ( new ReleaseSelector() )->select( self::releases(), self::package() );

		// v9.9.9 is a draft, v2.0.0-beta.1 a pre-release and v1.3.0 has no zip.
		$this->assertNotNull( $release );
		$this->assertSame( '1.2.0', $release->version );
		$this->assertSame( 'v1.2.0', $release->tag );
		$this->assertFalse( $release->prerelease );
		$this->assertSame( 'my-plugin.zip', $release->asset->name );
		$this->assertSame( 30, $release->asset->id );
		$this->assertSame( 'https://github.com/acme/my-plugin/releases/download/v1.2.0/my-plugin.zip', $release->asset->download_url );
		$this->assertSame( "## Changes\n- Fixed things.", $release->body );
	}

	public function test_beta_channel_includes_prereleases(): void {
		$release = ( new ReleaseSelector() )->select( self::releases(), self::package( array( 'Update Channel' => 'beta' ) ) );

		$this->assertNotNull( $release );
		$this->assertSame( '2.0.0-beta.1', $release->version );
		$this->assertTrue( $release->prerelease );
	}

	public function test_asset_pattern_restricts_assets(): void {
		$release = ( new ReleaseSelector() )->select( self::releases(), self::package( array( 'Release Asset' => 'my-plugin-*.zip' ) ) );

		$this->assertNotNull( $release );
		$this->assertSame( '1.1.0', $release->version );
		$this->assertSame( 'my-plugin-1.1.0.zip', $release->asset->name );
	}

	public function test_no_release_when_nothing_matches(): void {
		$this->assertNull( ( new ReleaseSelector() )->select( self::releases(), self::package( array( 'Release Asset' => 'nope.zip' ) ) ) );
		$this->assertNull( ( new ReleaseSelector() )->select( array(), self::package() ) );
	}

	/**
	 * @return array<string, array{string, string|null}>
	 */
	public static function tags(): array {
		return array(
			'v prefix'   => array( 'v1.2.3', '1.2.3' ),
			'V prefix'   => array( 'V1.2', '1.2' ),
			'no prefix'  => array( '1.2.3', '1.2.3' ),
			'single'     => array( '3', '3' ),
			'prerelease' => array( 'v2.0.0-rc.1', '2.0.0-rc.1' ),
			'build'      => array( '1.0.0+20261218', '1.0.0+20261218' ),
			'word'       => array( 'nightly', null ),
			'release-x'  => array( 'release-1.0', null ),
			'empty'      => array( '', null ),
			'only v'     => array( 'v', null ),
		);
	}

	#[DataProvider( 'tags' )]
	public function test_version_from_tag( string $tag, ?string $expected ): void {
		$this->assertSame( $expected, ReleaseSelector::version_from_tag( $tag ) );
	}

	public function test_default_asset_prefers_slug_zip_then_single_zip(): void {
		$asset = static fn( string $name ): Asset => new Asset( 1, $name, '', 'https://example.com/' . $name, 1 );

		$package = self::package();
		$this->assertSame( 'my-plugin.zip', ReleaseSelector::match_asset( array( $asset( 'other.zip' ), $asset( 'my-plugin.zip' ) ), $package )?->name );
		$this->assertSame( 'build.ZIP', ReleaseSelector::match_asset( array( $asset( 'info.json' ), $asset( 'build.ZIP' ) ), $package )?->name );
		$this->assertNull( ReleaseSelector::match_asset( array( $asset( 'a.zip' ), $asset( 'b.zip' ) ), $package ) );
		$this->assertNull( ReleaseSelector::match_asset( array( $asset( 'info.json' ) ), $package ) );
	}

	public function test_asset_pattern_is_not_a_regex(): void {
		$asset   = new Asset( 1, 'my-plugin-1.0.zip', '', '', 1 );
		$package = self::package( array( 'Release Asset' => 'my-plugin-1?0.zip' ) );
		$this->assertNotNull( ReleaseSelector::match_asset( array( $asset ), $package ) );

		$package = self::package( array( 'Release Asset' => 'my-plugin-1.0.zip|.*' ) );
		$this->assertNull( ReleaseSelector::match_asset( array( $asset ), $package ) );
	}
}
