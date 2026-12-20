<?php
/**
 * WP-CLI: wp repoupdater token.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Cli;

use RepoUpdater\GitHub\GitHubProvider;
use RepoUpdater\Http\HttpException;
use RepoUpdater\Package\RepoUrl;
use RepoUpdater\Storage\Log;
use RepoUpdater\Storage\TokenVault;

/**
 * Stores and tests GitHub tokens.
 */
final class TokenCommand {

	/**
	 * Reads one line from STDIN.
	 *
	 * @var callable(): string
	 */
	private $read_line;

	/**
	 * Constructor.
	 *
	 * @param TokenVault              $tokens    Token store.
	 * @param GitHubProvider          $provider  GitHub source.
	 * @param Log                     $log       Activity log.
	 * @param callable(): string|null $read_line Reads the token; injectable for tests.
	 */
	public function __construct(
		private readonly TokenVault $tokens,
		private readonly GitHubProvider $provider,
		private readonly Log $log,
		?callable $read_line = null
	) {
		$this->read_line = $read_line ?? static fn(): string => (string) fgets( STDIN );
	}

	/**
	 * Stores a token, encrypted, in the database. The token is read from STDIN, so it stays out of your shell history.
	 *
	 * ## OPTIONS
	 *
	 * [--repo=<repo>]
	 * : "owner/repo" for one repository or "owner" for all repositories of a user or organisation.
	 * Default: all repositories on github.com.
	 *
	 * ## EXAMPLES
	 *
	 *     wp repoupdater token set --repo=acme/my-plugin < token.txt
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function set( array $args, array $assoc_args ): void {
		unset( $args );
		$scope = self::scope( $assoc_args ) ?? '';
		if ( in_array( $scope, $this->tokens->constant_scopes(), true ) ) {
			\WP_CLI::error( 'wp-config.php already defines a token for this scope, and it would take precedence. Change it there.' );
		}

		try {
			$this->tokens->set( $scope, ( $this->read_line )() );
		} catch ( \Exception $e ) {
			// InvalidArgumentException for an empty or malformed token, RuntimeException without an encryption key.
			\WP_CLI::error( $e->getMessage() );
		}
		$this->log->info( self::label( $scope ), __( 'Token saved.', 'repoupdater' ) );
		\WP_CLI::success( sprintf( 'Token saved for %s. Check it with "wp repoupdater token test".', self::label( $scope ) ) );
	}

	/**
	 * Tests tokens against GitHub. Exits with an error when one does not work.
	 *
	 * ## OPTIONS
	 *
	 * [--repo=<repo>]
	 * : Test whether the token RepoUpdater uses for this "owner/repo" can read it, or test the token of an "owner".
	 * Default: test every configured token.
	 *
	 * ## EXAMPLES
	 *
	 *     wp repoupdater token test
	 *     wp repoupdater token test --repo=acme/my-plugin
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function test( array $args, array $assoc_args ): void {
		unset( $args );
		$scope  = self::scope( $assoc_args );
		$scopes = null !== $scope
			? array( $scope )
			: array_values( array_unique( array_merge( $this->tokens->constant_scopes(), $this->tokens->database_scopes() ) ) );
		if ( array() === $scopes ) {
			\WP_CLI::error( 'No tokens configured.' );
		}

		$failed = 0;
		foreach ( $scopes as $item ) {
			$repo  = str_contains( $item, '/' ) ? RepoUrl::parse( 'https://github.com/' . $item ) : null;
			$token = null !== $scope && null !== $repo ? $this->tokens->token_for( $repo ) : $this->tokens->token( $item );
			if ( null === $token ) {
				++$failed;
				\WP_CLI::warning( self::label( $item ) . ': no readable token. If the WordPress salts changed, enter the token again.' );
				continue;
			}
			try {
				\WP_CLI::log( self::label( $item ) . ': ' . $this->provider->test_token( $token, $repo ) );
			} catch ( HttpException $e ) {
				++$failed;
				\WP_CLI::warning( self::label( $item ) . ': ' . $e->getMessage() );
			}
		}

		if ( $failed > 0 ) {
			\WP_CLI::error( sprintf( '%d of %d tokens failed.', $failed, count( $scopes ) ) );
		}
		\WP_CLI::success( 'All tested tokens work.' );
	}

	/**
	 * The scope from --repo; null when the option is missing.
	 *
	 * @param array<string, string> $assoc_args Options.
	 */
	private static function scope( array $assoc_args ): ?string {
		if ( ! isset( $assoc_args['repo'] ) ) {
			return null;
		}
		$scope = TokenVault::normalize_scope( (string) $assoc_args['repo'] );
		// An empty value (such as an unset shell variable) must not silently mean "all of github.com".
		if ( '' === $scope || ! TokenVault::is_valid_scope( $scope ) ) {
			\WP_CLI::error( 'Use --repo=<owner/repo> or --repo=<owner>.' );
		}
		return $scope;
	}

	/**
	 * Human readable scope.
	 *
	 * @param string $scope Scope.
	 */
	private static function label( string $scope ): string {
		return '' === $scope ? 'all repositories on github.com' : $scope;
	}
}
