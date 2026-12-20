<?php
/**
 * Tests for InfoProvider, Markdown, ListBadges and UpdateListener.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Tests\Unit;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use RepoUpdater\Admin\ListBadges;
use RepoUpdater\GitHub\GitHubProvider;
use RepoUpdater\GitHub\ReleaseSelector;
use RepoUpdater\Http\Response;
use RepoUpdater\Storage\Log;
use RepoUpdater\Storage\TokenVault;
use RepoUpdater\Support\Markdown;
use RepoUpdater\Tests\Unit\Fakes\FakeClient;
use RepoUpdater\Tests\Unit\Fakes\FakeRegistry;
use RepoUpdater\Tests\Unit\Fakes\InMemoryReleaseCache;
use RepoUpdater\Updater\InfoProvider;
use RepoUpdater\Updater\UpdateListener;

/**
 * Tests for the "View details" popup and related display code.
 */
#[CoversClass( InfoProvider::class )]
#[CoversClass( Markdown::class )]
#[CoversClass( ListBadges::class )]
#[CoversClass( UpdateListener::class )]
final class InfoProviderTest extends TestCase {
	use PackageTestHelper;

	private FakeClient $client;
	private GitHubProvider $provider;
	private FakeRegistry $registry;

	/** @var array<string, mixed> */
	private array $transients = array();

	protected function setUp(): void {
		parent::setUp();
		$this->client     = new FakeClient();
		$this->transients = array();
		$this->provider   = new GitHubProvider( $this->client, new InMemoryReleaseCache(), new ReleaseSelector(), new TokenVault( static fn(): mixed => null ) );
		$this->registry   = new FakeRegistry(
			array(
				'my-plugin/my-plugin.php' => self::plugin_data( array( 'Tested up to' => '7.2' ) ),
				'other/other.php'         => self::plugin_data( array( 'UpdateURI' => '' ) ),
			)
		);

		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'get_transient' )->alias( fn( string $key ) => $this->transients[ $key ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( string $key, $value ): bool {
				$this->transients[ $key ] = $value;
				return true;
			}
		);
		// Stand-in for wp_kses_post: strip what kses would strip in these tests.
		Functions\when( 'wp_kses_post' )->alias( static fn( string $html ): string => (string) preg_replace( '#<script\b[^>]*>.*?</script>#is', '', $html ) );
		Functions\when( 'esc_url' )->alias( static fn( string $url ): string => htmlspecialchars( $url, ENT_QUOTES ) );
		Functions\when( 'esc_html' )->alias( static fn( string $text ): string => htmlspecialchars( $text, ENT_QUOTES ) );
		Functions\when( 'esc_html__' )->returnArg();
	}

	private function queue_github( bool $with_info = true ): void {
		$this->client->queue[] = new Response( 200, (string) file_get_contents( __DIR__ . '/../fixtures/github-releases.json' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( $with_info ) {
			$this->client->queue[] = new Response( 200, '{"requires":"6.5","tested":"7.3"}' );
		}
		$this->client->queue[] = new Response( 200, "# My Plugin\n\nDoes **things**. <script>alert(1)</script>" );
	}

	public function test_plugin_information(): void {
		$this->queue_github();
		$info = ( new InfoProvider( $this->registry, $this->provider ) )->filter_plugins_api( false, 'plugin_information', (object) array( 'slug' => 'my-plugin' ) );

		$this->assertInstanceOf( \stdClass::class, $info );
		$this->assertSame( 'My Plugin', $info->name );
		$this->assertSame( 'my-plugin', $info->slug );
		$this->assertSame( '1.2.0', $info->version );
		$this->assertSame( 'https://github.com/acme/my-plugin', $info->homepage );
		$this->assertSame( '7.3', $info->tested, 'from info.json' );
		$this->assertSame( '6.5', $info->requires );
		$this->assertSame( '8.1', $info->requires_php, 'from the installed plugin' );
		$this->assertSame( 'https://api.github.com/repos/acme/my-plugin/releases/assets/30', $info->download_link );

		$this->assertStringContainsString( '<strong>things</strong>', $info->sections['description'] );
		$this->assertStringNotContainsString( '<script', $info->sections['description'] );

		// Changelog: installable stable releases, newest first.
		$this->assertMatchesRegularExpression( '#<h4>1\.2\.0 &ndash; 2026-12-01</h4>.*<h2>Changes</h2>.*<h4>1\.1\.0#s', $info->sections['changelog'] );
		$this->assertStringNotContainsString( '2.0.0-beta.1', $info->sections['changelog'] );

		$this->assertSame( 'https://api.github.com/repos/acme/my-plugin/readme', $this->client->requests[2]['url'] );
		$this->assertSame( 'application/vnd.github.raw+json', $this->client->requests[2]['headers']['Accept'] );
	}

	public function test_readme_is_cached_and_missing_readme_falls_back(): void {
		$this->client->queue[] = new Response( 404, '{"message":"Not Found"}' );
		$this->assertSame( '', $this->provider->readme( self::package()->repo ) );
		$this->assertSame( '', $this->provider->readme( self::package()->repo ) );
		$this->assertCount( 1, $this->client->requests );

		$this->client->queue[] = new Response( 200, (string) file_get_contents( __DIR__ . '/../fixtures/github-releases.json' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->client->queue[] = new Response( 404, '' );
		$info                  = ( new InfoProvider( $this->registry, $this->provider ) )->information( self::package() );
		$this->assertStringContainsString( 'github.com/acme/my-plugin', $info->sections['description'] );
	}

	public function test_other_requests_are_untouched(): void {
		$provider = new InfoProvider( $this->registry, $this->provider );

		$this->assertFalse( $provider->filter_plugins_api( false, 'plugin_information', (object) array( 'slug' => 'akismet' ) ) );
		$this->assertFalse( $provider->filter_plugins_api( false, 'query_plugins', (object) array( 'slug' => 'my-plugin' ) ) );
		$earlier = (object) array( 'name' => 'x' );
		$this->assertSame( $earlier, $provider->filter_plugins_api( $earlier, 'plugin_information', (object) array( 'slug' => 'my-plugin' ) ) );
		$this->assertCount( 0, $this->client->requests );
	}

	public function test_markdown_is_safe(): void {
		$html = Markdown::to_html( "[x](javascript:alert(1)) <img src=x onerror=alert(1)>\n\n<script>alert(2)</script>" );

		$this->assertStringNotContainsString( 'javascript:', $html );
		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertSame( '', Markdown::to_html( "  \n" ) );
	}

	public function test_list_badge_for_managed_plugins_only(): void {
		$badges = new ListBadges( $this->registry );

		$meta = $badges->filter_row_meta( array( 'Version 1.0.0' ), 'my-plugin/my-plugin.php' );
		$this->assertIsArray( $meta );
		$this->assertCount( 2, $meta );
		$this->assertStringContainsString( 'https://github.com/acme/my-plugin', $meta[1] );

		$this->assertSame( array( 'Version 1.0.0' ), $badges->filter_row_meta( array( 'Version 1.0.0' ), 'other/other.php' ) );
	}

	public function test_update_listener_logs_and_fires_action(): void {
		Functions\when( 'wp_clean_plugins_cache' )->justReturn( null );
		$options = array();
		Functions\when( 'update_option' )->alias(
			function ( string $name, $value ) use ( &$options ): bool {
				$options[ $name ] = $value;
				return true;
			}
		);
		Actions\expectDone( 'repoupdater/updated' )->once();

		( new UpdateListener( $this->registry, new Log() ) )->on_complete(
			null,
			array(
				'type'    => 'plugin',
				'action'  => 'update',
				'plugins' => array( 'my-plugin/my-plugin.php', 'other/other.php' ),
			)
		);

		$this->assertStringContainsString( 'Updated My Plugin to version 1.0.0', (string) json_encode( $options ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
	}

	public function test_update_listener_ignores_installs_and_unmanaged(): void {
		Functions\when( 'wp_clean_themes_cache' )->justReturn( null );
		Actions\expectDone( 'repoupdater/updated' )->never();
		$listener = new UpdateListener( $this->registry, new Log() );

		$listener->on_complete(
			null,
			array(
				'type'   => 'plugin',
				'action' => 'install',
			)
		);
		$listener->on_complete(
			null,
			array(
				'type'   => 'theme',
				'action' => 'update',
				'themes' => array( 'x' ),
			)
		);
		$listener->on_complete(
			null,
			array(
				'type'   => 'translation',
				'action' => 'update',
			)
		);
		$this->addToAssertionCount( 1 );
	}

	public function test_update_listener_handles_themes(): void {
		Functions\when( 'wp_clean_themes_cache' )->justReturn( null );
		Functions\when( 'update_option' )->justReturn( true );
		Actions\expectDone( 'repoupdater/updated' )->once()->with( \Mockery::on( static fn( $p ): bool => 'theme:my-theme' === $p->key() ) );
		$registry = new FakeRegistry( array(), array( 'my-theme' => self::theme_data() ) );

		( new UpdateListener( $registry, new Log() ) )->on_complete(
			null,
			array(
				'type'   => 'theme',
				'action' => 'update',
				'theme'  => 'my-theme',
			)
		);
	}

	public function test_theme_information(): void {
		// The installed theme is newer than the release, so info.json is not requested.
		$this->queue_github( false );
		$registry = new FakeRegistry( array(), array( 'my-theme' => self::theme_data() ) );

		$info = ( new InfoProvider( $registry, $this->provider ) )->filter_themes_api( false, 'theme_information', (object) array( 'slug' => 'my-theme' ) );

		$this->assertInstanceOf( \stdClass::class, $info );
		$this->assertSame( 'My Theme', $info->name );
		$this->assertStringContainsString( '<strong>things</strong>', $info->sections['description'] );
		$this->assertFalse( ( new InfoProvider( $registry, $this->provider ) )->filter_themes_api( false, 'theme_information', (object) array( 'slug' => 'twentytwentyseven' ) ) );
	}

	public function test_theme_badge_in_details_overlay(): void {
		$badges = new ListBadges( new FakeRegistry( array(), array( 'my-theme' => self::theme_data() ) ) );

		$themes = $badges->filter_themes_for_js(
			array(
				'my-theme'          => array( 'description' => 'A theme.' ),
				'twentytwentyseven' => array( 'description' => 'Default.' ),
			)
		);

		$this->assertIsArray( $themes );
		$this->assertStringStartsWith( 'A theme.</p><p class="repoupdater-badge">Updates via GitHub:', $themes['my-theme']['description'] );
		$this->assertStringContainsString( 'https://github.com/acme/my-theme', $themes['my-theme']['description'] );
		$this->assertSame( 'Default.', $themes['twentytwentyseven']['description'] );
	}
}
