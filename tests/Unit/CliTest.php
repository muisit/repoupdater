<?php
/**
 * Tests for the WP-CLI commands.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use RepoUpdater\Cli\Command;
use RepoUpdater\Cli\TokenCommand;
use RepoUpdater\GitHub\GitHubProvider;
use RepoUpdater\GitHub\ReleaseSelector;
use RepoUpdater\Http\Response;
use RepoUpdater\Storage\Log;
use RepoUpdater\Storage\TokenVault;
use RepoUpdater\Tests\Unit\Fakes\FakeClient;
use RepoUpdater\Tests\Unit\Fakes\FakeRegistry;
use RepoUpdater\Tests\Unit\Fakes\InMemoryReleaseCache;
use RepoUpdater\Updater\ManualCheck;

/**
 * Tests for RepoUpdater\Cli.
 */
#[CoversClass( Command::class )]
#[CoversClass( TokenCommand::class )]
#[CoversClass( ManualCheck::class )]
final class CliTest extends TestCase {
	use PackageTestHelper;

	private FakeClient $client;
	private GitHubProvider $provider;
	private TokenVault $tokens;

	/** @var array<string, mixed> */
	private array $constants = array();

	/** @var array<string, mixed> */
	private array $options = array();

	protected function setUp(): void {
		parent::setUp();
		\WP_CLI::$output = array();
		$this->constants = array( 'REPOUPDATER_KEY' => 'key' );
		$this->options   = array();
		$this->client    = new FakeClient();
		$this->tokens    = new TokenVault( fn( string $name ): mixed => $this->constants[ $name ] ?? null );
		$this->provider  = new GitHubProvider( $this->client, new InMemoryReleaseCache(), new ReleaseSelector(), $this->tokens );

		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'get_option' )->alias( fn( string $key, $fallback = false ) => $this->options[ $key ] ?? $fallback );
		Functions\when( 'update_option' )->alias(
			function ( string $key, $value ): bool {
				$this->options[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_site_transient' )->justReturn( true );
		Functions\when( 'wp_update_plugins' )->justReturn( null );
		Functions\when( 'wp_update_themes' )->justReturn( null );
	}

	private function command(): Command {
		$registry = new FakeRegistry( array( 'my-plugin/my-plugin.php' => self::plugin_data() ), array( 'my-theme' => self::theme_data() ) );
		return new Command( $registry, $this->provider, new ManualCheck( $this->provider ) );
	}

	private function token_command( string $stdin = '' ): TokenCommand {
		return new TokenCommand( $this->tokens, $this->provider, new Log(), static fn(): string => $stdin );
	}

	private function releases(): Response {
		return new Response( 200, (string) file_get_contents( __DIR__ . '/../fixtures/github-releases.json' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/**
	 * Runs a callback that must end in WP_CLI::error().
	 */
	private function assert_cli_error( string $message, callable $callback ): void {
		try {
			$callback();
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( $message, $e->getMessage() );
			return;
		}
		$this->fail( 'Expected WP_CLI::error().' );
	}

	public function test_list_does_not_call_github(): void {
		$this->command()->list_( array(), array( 'fields' => 'slug,type,installed,status' ) );

		$this->assertCount( 0, $this->client->requests );
		$this->assertSame( array( 'slug', 'type', 'installed', 'status' ), \WP_CLI::$output[0]['fields'] );
		$this->assertSame( array( 'my-plugin', 'my-theme' ), array_column( \WP_CLI::$output[0]['items'], 'slug' ) );
		$this->assertSame( array( 'unchecked', 'unchecked' ), array_column( \WP_CLI::$output[0]['items'], 'status' ) );
		$this->assert_cli_error( 'Unknown field(s): x', fn() => $this->command()->list_( array(), array( 'fields' => 'slug,x' ) ) );
	}

	public function test_check_one_slug_and_force(): void {
		$this->client->queue[] = $this->releases();
		$this->command()->check( array( 'my-plugin' ), array() );
		$this->command()->check( array( 'my-plugin' ), array() );
		$this->assertCount( 1, $this->client->requests, 'fresh cache is reused without --force' );
		$this->assertSame( '1.2.0', \WP_CLI::$output[0]['items'][0]['latest'] );
		$this->assertSame( 'update-available', \WP_CLI::$output[0]['items'][0]['status'] );

		$this->client->queue[] = new Response( 500, '' );
		$this->assert_cli_error( '1 of 1 checks failed', fn() => $this->command()->check( array( 'my-plugin' ), array( 'force' => true ) ) );
		$this->assert_cli_error( 'No managed plugin or theme "nope"', fn() => $this->command()->check( array( 'nope' ), array() ) );
	}

	public function test_token_set(): void {
		$this->token_command( "github_pat_x\n" )->set( array(), array( 'repo' => 'Acme/My-Plugin' ) );

		$this->assertSame( 'github_pat_x', $this->tokens->token( 'acme/my-plugin' ) );
		$this->assertStringNotContainsString( 'github_pat_x', (string) json_encode( array( \WP_CLI::$output, $this->options ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
	}

	public function test_token_set_rejects_bad_input(): void {
		$this->assert_cli_error( 'Invalid token', fn() => $this->token_command( "\n" )->set( array(), array() ) );
		$this->assert_cli_error( 'Use --repo', fn() => $this->token_command( 'x' )->set( array(), array( 'repo' => '' ) ) );
		$this->assert_cli_error( 'Use --repo', fn() => $this->token_command( 'x' )->set( array(), array( 'repo' => 'a/b/c' ) ) );
		$this->constants['REPOUPDATER_GITHUB_TOKEN'] = 'const';
		$this->assert_cli_error( 'wp-config.php', fn() => $this->token_command( 'x' )->set( array(), array() ) );
		$this->assertSame( array(), $this->tokens->database_scopes() );
	}

	public function test_token_test(): void {
		$this->assert_cli_error( 'No tokens', fn() => $this->token_command()->test( array(), array() ) );

		// The owner's token is the one this repository uses.
		$this->constants['REPOUPDATER_TOKENS'] = array( 'acme' => 'owner-token' );
		$this->client->queue[]                 = new Response( 200, '{}' );
		$this->token_command()->test( array(), array( 'repo' => 'acme/my-plugin' ) );
		$this->assertSame( 'https://api.github.com/repos/acme/my-plugin', $this->client->requests[0]['url'] );
		$this->assertSame( 'Bearer owner-token', $this->client->requests[0]['headers']['Authorization'] );

		$this->client->queue[] = new Response( 401, '{}' );
		$this->assert_cli_error( '1 of 1 tokens failed', fn() => $this->token_command()->test( array(), array() ) );
	}
}
