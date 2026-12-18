<?php
/**
 * Tests for TokenVault.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use RepoUpdater\Package\RepoUrl;
use RepoUpdater\Storage\TokenVault;

/**
 * Tests for RepoUpdater\Storage\TokenVault.
 */
#[CoversClass( TokenVault::class )]
final class TokenVaultTest extends TestCase {

	/** @var array<string, mixed> */
	private array $constants = array();

	/** @var array<string, mixed> */
	private array $options = array();

	protected function setUp(): void {
		parent::setUp();
		$this->constants = array(
			'AUTH_KEY'         => str_repeat( 'a', 64 ),
			'SECURE_AUTH_SALT' => str_repeat( 'b', 64 ),
		);
		$this->options   = array();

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

	private function vault(): TokenVault {
		return new TokenVault( fn( string $name ): mixed => $this->constants[ $name ] ?? null );
	}

	private static function repo( string $full_name = 'acme/my-plugin' ): RepoUrl {
		$repo = RepoUrl::parse( 'https://github.com/' . $full_name );
		if ( null === $repo ) {
			throw new \LogicException( 'bad repo' );
		}
		return $repo;
	}

	public function test_no_token_by_default(): void {
		$this->assertNull( $this->vault()->token_for( self::repo() ) );
	}

	public function test_global_constant(): void {
		$this->constants['REPOUPDATER_GITHUB_TOKEN'] = ' ghp_global ';

		$this->assertSame( 'ghp_global', $this->vault()->token_for( self::repo() ) );
		$this->assertSame( TokenVault::SOURCE_CONSTANT, $this->vault()->source( '' ) );
	}

	public function test_scoped_constants_are_case_insensitive_and_most_specific_wins(): void {
		$this->constants['REPOUPDATER_GITHUB_TOKEN'] = 'global';
		$this->constants['REPOUPDATER_TOKENS']       = array(
			'ACME'           => 'owner',
			'Acme/My-Plugin' => 'repo',
		);

		$this->assertSame( 'repo', $this->vault()->token_for( self::repo() ) );
		$this->assertSame( 'owner', $this->vault()->token_for( self::repo( 'acme/other' ) ) );
		$this->assertSame( 'global', $this->vault()->token_for( self::repo( 'someone/else' ) ) );
	}

	public function test_database_roundtrip_is_encrypted(): void {
		$vault = $this->vault();
		$vault->set( 'acme/my-plugin', 'github_pat_SECRET123' );

		$this->assertSame( 'github_pat_SECRET123', $vault->token_for( self::repo() ) );
		$this->assertSame( TokenVault::SOURCE_DATABASE, $vault->source( 'acme/my-plugin' ) );
		$this->assertSame( array( 'acme/my-plugin' ), $vault->database_scopes() );

		$stored = (array) $this->options[ TokenVault::OPTION ];
		$this->assertStringStartsWith( 'v1:', (string) $stored['acme/my-plugin'] );
		$this->assertStringNotContainsString( 'SECRET123', (string) serialize( $this->options ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	}

	public function test_specific_database_token_beats_general_constant(): void {
		$this->constants['REPOUPDATER_GITHUB_TOKEN'] = 'global';
		$this->vault()->set( 'acme/my-plugin', 'repo-db' );

		$this->assertSame( 'repo-db', $this->vault()->token_for( self::repo() ) );
		$this->assertSame( 'global', $this->vault()->token_for( self::repo( 'acme/other' ) ) );
	}

	public function test_constant_beats_database_in_same_scope(): void {
		$this->vault()->set( '', 'from-db' );
		$this->constants['REPOUPDATER_GITHUB_TOKEN'] = 'from-config';

		$this->assertSame( 'from-config', $this->vault()->token( '' ) );
		$this->assertSame( TokenVault::SOURCE_CONSTANT, $this->vault()->source( '' ) );
	}

	public function test_ciphertext_moved_to_another_scope_does_not_decrypt(): void {
		$this->vault()->set( 'acme/my-plugin', 'secret' );
		$stored                              = (array) $this->options[ TokenVault::OPTION ];
		$stored['evil/repo']                 = $stored['acme/my-plugin'];
		$this->options[ TokenVault::OPTION ] = $stored;

		$this->assertNull( $this->vault()->token( 'evil/repo' ) );
	}

	public function test_changed_salts_make_tokens_unreadable_instead_of_failing(): void {
		$this->vault()->set( '', 'secret' );
		$this->constants['SECURE_AUTH_SALT'] = str_repeat( 'c', 64 );

		$this->assertNull( $this->vault()->token( '' ) );
	}

	public function test_repoupdater_key_survives_salt_changes(): void {
		$this->constants['REPOUPDATER_KEY'] = 'my own key';
		$this->vault()->set( '', 'secret' );
		$this->constants['SECURE_AUTH_SALT'] = str_repeat( 'c', 64 );

		$this->assertSame( 'secret', $this->vault()->token( '' ) );
	}

	public function test_default_salts_are_not_a_key(): void {
		$this->constants['AUTH_KEY']         = 'put your unique phrase here';
		$this->constants['SECURE_AUTH_SALT'] = 'put your unique phrase here';

		$this->expectException( \RuntimeException::class );
		$this->vault()->set( '', 'secret' );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function invalid_tokens(): array {
		return array(
			'empty'          => array( '' ),
			'header newline' => array( "ghp_x\r\nX-Evil: 1" ),
			'space'          => array( 'ghp x' ),
			'too long'       => array( str_repeat( 'x', 256 ) ),
			'non-ascii'      => array( 'ghp_é' ),
		);
	}

	#[DataProvider( 'invalid_tokens' )]
	public function test_invalid_tokens_are_rejected( string $token ): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->vault()->set( '', $token );
	}

	public function test_invalid_constant_tokens_are_ignored(): void {
		$this->constants['REPOUPDATER_GITHUB_TOKEN'] = "ghp_x\nX-Evil: 1";

		$this->assertNull( $this->vault()->token_for( self::repo() ) );
	}

	public function test_invalid_scopes_are_rejected(): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->vault()->set( 'a/b/c', 'token' );
	}

	public function test_scope_is_normalized(): void {
		$this->vault()->set( ' /Acme/My-Plugin/ ', 'secret' );

		$this->assertSame( array( 'acme/my-plugin' ), $this->vault()->database_scopes() );
	}

	public function test_scope_for_and_constant_scopes(): void {
		$this->constants['REPOUPDATER_GITHUB_TOKEN'] = 'global';
		$this->constants['REPOUPDATER_TOKENS']       = array(
			'Acme'     => 'owner',
			'bad/x/y'  => 'ignored',
			'acme/bad' => "invalid\ntoken",
		);
		$this->vault()->set( 'acme/my-plugin', 'repo' );

		$this->assertSame( 'acme/my-plugin', $this->vault()->scope_for( self::repo() ) );
		$this->assertSame( 'acme', $this->vault()->scope_for( self::repo( 'acme/other' ) ) );
		$this->assertSame( '', $this->vault()->scope_for( self::repo( 'x/y' ) ) );
		$this->assertSame( array( '', 'acme' ), $this->vault()->constant_scopes() );

		unset( $this->constants['REPOUPDATER_GITHUB_TOKEN'] );
		$this->assertNull( $this->vault()->scope_for( self::repo( 'x/y' ) ) );
	}

	public function test_delete(): void {
		$vault = $this->vault();
		$vault->set( 'acme', 'a' );
		$vault->set( 'acme/my-plugin', 'b' );

		$vault->delete( 'acme/my-plugin' );
		$this->assertSame( array( 'acme' ), $vault->database_scopes() );

		$vault->delete( 'acme' );
		$this->assertArrayNotHasKey( TokenVault::OPTION, $this->options );
		$this->assertNull( $vault->source( 'acme' ) );
	}
}
