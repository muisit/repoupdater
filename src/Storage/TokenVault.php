<?php
/**
 * Stores and resolves GitHub tokens.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Storage;

use RepoUpdater\Package\RepoUrl;

/**
 * Resolves the token for a repository from wp-config.php constants or the encrypted database store.
 *
 * Scopes, from specific to general: "owner/repo", "owner", "" (all of github.com).
 * The most specific scope that has a token wins; within one scope a constant beats the database.
 *
 * Constants:
 *   define( 'REPOUPDATER_GITHUB_TOKEN', '...' );                       // scope ""
 *   define( 'REPOUPDATER_TOKENS', array( 'acme' => '...', 'acme/x' => '...' ) );
 *   define( 'REPOUPDATER_KEY', '...' );  // optional encryption key; default derived from AUTH_KEY + SECURE_AUTH_SALT
 *
 * Database: option repoupdater_tokens (not autoloaded), scope => "v1:" . base64( nonce . ciphertext ),
 * encrypted with XChaCha20-Poly1305 and the scope as associated data.
 */
class TokenVault {

	public const OPTION = 'repoupdater_tokens';

	public const SOURCE_CONSTANT = 'constant';
	public const SOURCE_DATABASE = 'database';

	private const FORMAT = 'v1:';

	/**
	 * Returns the value of a constant, or null when it is not defined.
	 *
	 * @var callable(string): mixed
	 */
	private $constant;

	/**
	 * Constructor.
	 *
	 * @param callable(string): mixed|null $constant_lookup Reads constants; injectable for tests.
	 */
	public function __construct( ?callable $constant_lookup = null ) {
		$this->constant = $constant_lookup ?? static fn( string $name ): mixed => defined( $name ) ? constant( $name ) : null;
	}

	/**
	 * Returns the token to use for a repository, or null for anonymous access.
	 *
	 * @param RepoUrl $repo Repository.
	 */
	public function token_for( RepoUrl $repo ): ?string {
		foreach ( self::scopes_for( $repo ) as $scope ) {
			$token = $this->token( $scope );
			if ( null !== $token ) {
				return $token;
			}
		}
		return null;
	}

	/**
	 * Returns the token stored for exactly this scope (constant first, then database).
	 *
	 * @param string $scope "owner/repo", "owner" or "".
	 */
	public function token( string $scope ): ?string {
		$scope = self::normalize_scope( $scope );
		return $this->constant_token( $scope ) ?? $this->database_token( $scope );
	}

	/**
	 * Tells where the token of a scope comes from: SOURCE_CONSTANT, SOURCE_DATABASE or null.
	 *
	 * @param string $scope Scope.
	 */
	public function source( string $scope ): ?string {
		$scope = self::normalize_scope( $scope );
		if ( null !== $this->constant_token( $scope ) ) {
			return self::SOURCE_CONSTANT;
		}
		return null !== $this->database_token( $scope ) ? self::SOURCE_DATABASE : null;
	}

	/**
	 * Returns the scope whose token token_for() would use for a repository, or null for anonymous access.
	 *
	 * @param RepoUrl $repo Repository.
	 */
	public function scope_for( RepoUrl $repo ): ?string {
		foreach ( self::scopes_for( $repo ) as $scope ) {
			if ( null !== $this->token( $scope ) ) {
				return $scope;
			}
		}
		return null;
	}

	/**
	 * Lists the scopes that have a valid token in wp-config.php.
	 *
	 * @return array<int, string>
	 */
	public function constant_scopes(): array {
		$scopes = array();
		if ( null !== $this->constant_token( '' ) ) {
			$scopes[] = '';
		}
		$tokens = ( $this->constant )( 'REPOUPDATER_TOKENS' );
		if ( is_array( $tokens ) ) {
			foreach ( array_keys( $tokens ) as $key ) {
				$scope = self::normalize_scope( (string) $key );
				if ( '' !== $scope && self::is_valid_scope( $scope ) && null !== $this->constant_token( $scope ) ) {
					$scopes[] = $scope;
				}
			}
		}
		return array_values( array_unique( $scopes ) );
	}

	/**
	 * Lists the scopes that have a token in the database.
	 *
	 * @return array<int, string>
	 */
	public function database_scopes(): array {
		return array_map( 'strval', array_keys( $this->stored() ) );
	}

	/**
	 * Encrypts and stores a token in the database.
	 *
	 * Also throws a RuntimeException (from key()) when no encryption key is available.
	 *
	 * @param string $scope Scope.
	 * @param string $token The token.
	 * @throws \InvalidArgumentException When the scope or token is not valid.
	 */
	public function set( string $scope, string $token ): void {
		$scope = self::normalize_scope( $scope );
		$token = trim( $token );
		if ( ! self::is_valid_scope( $scope ) ) {
			throw new \InvalidArgumentException( __( 'Invalid scope; use "owner/repo", "owner" or an empty string.', 'repoupdater' ) );
		}
		if ( ! self::is_valid_token( $token ) ) {
			throw new \InvalidArgumentException( __( 'Invalid token.', 'repoupdater' ) );
		}

		$nonce  = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
		$cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $token, $scope, $nonce, $this->key() );

		$stored           = $this->stored();
		$stored[ $scope ] = self::FORMAT . base64_encode( $nonce . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary ciphertext storage.
		update_option( self::OPTION, $stored, false );
	}

	/**
	 * Removes the database token of a scope. Constants cannot be removed here.
	 *
	 * @param string $scope Scope.
	 */
	public function delete( string $scope ): void {
		$scope  = self::normalize_scope( $scope );
		$stored = $this->stored();
		if ( ! array_key_exists( $scope, $stored ) ) {
			return;
		}
		unset( $stored[ $scope ] );
		if ( array() === $stored ) {
			delete_option( self::OPTION );
		} else {
			update_option( self::OPTION, $stored, false );
		}
	}

	/**
	 * Scopes to try for a repository, most specific first.
	 *
	 * @param RepoUrl $repo Repository.
	 * @return array<int, string>
	 */
	public static function scopes_for( RepoUrl $repo ): array {
		return array( $repo->key(), strtolower( $repo->owner ), '' );
	}

	/**
	 * Lower-cases and trims a scope.
	 *
	 * @param string $scope Scope.
	 */
	public static function normalize_scope( string $scope ): string {
		return strtolower( trim( $scope, " \t\n\r\0\x0B/" ) );
	}

	/**
	 * Whether a (normalized) scope is "", "owner" or "owner/repo".
	 *
	 * @param string $scope Scope.
	 */
	public static function is_valid_scope( string $scope ): bool {
		if ( '' === $scope ) {
			return true;
		}
		$parts = explode( '/', $scope );
		if ( count( $parts ) > 2 ) {
			return false;
		}
		$uri = 'https://github.com/' . $parts[0] . '/' . ( $parts[1] ?? 'x' );
		return null !== RepoUrl::parse( $uri );
	}

	/**
	 * Whether a token looks usable: printable ASCII without spaces, so it cannot inject headers.
	 *
	 * @param string $token Token.
	 */
	public static function is_valid_token( string $token ): bool {
		return 1 === preg_match( '/^[\x21-\x7E]{1,255}$/', $token );
	}

	/**
	 * Token from REPOUPDATER_GITHUB_TOKEN / REPOUPDATER_TOKENS.
	 *
	 * @param string $scope Normalized scope.
	 */
	private function constant_token( string $scope ): ?string {
		if ( '' === $scope ) {
			$value = ( $this->constant )( 'REPOUPDATER_GITHUB_TOKEN' );
		} else {
			$value  = null;
			$tokens = ( $this->constant )( 'REPOUPDATER_TOKENS' );
			if ( is_array( $tokens ) ) {
				foreach ( $tokens as $key => $token ) {
					if ( self::normalize_scope( (string) $key ) === $scope ) {
						$value = $token;
						break;
					}
				}
			}
		}
		if ( ! is_string( $value ) ) {
			return null;
		}
		$value = trim( $value );
		return self::is_valid_token( $value ) ? $value : null;
	}

	/**
	 * Decrypted database token; null when missing or when it cannot be decrypted (e.g. after the salts changed).
	 *
	 * @param string $scope Normalized scope.
	 */
	private function database_token( string $scope ): ?string {
		$stored = $this->stored();
		if ( ! isset( $stored[ $scope ] ) || ! str_starts_with( $stored[ $scope ], self::FORMAT ) ) {
			return null;
		}

		$raw = base64_decode( substr( $stored[ $scope ], strlen( self::FORMAT ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary ciphertext storage.
		$len = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
		if ( false === $raw || strlen( $raw ) <= $len ) {
			return null;
		}

		try {
			$token = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( substr( $raw, $len ), $scope, substr( $raw, 0, $len ), $this->key() );
		} catch ( \Throwable $e ) {
			return null;
		}
		return is_string( $token ) && self::is_valid_token( $token ) ? $token : null;
	}

	/**
	 * Stored ciphertexts by scope.
	 *
	 * @return array<string, string>
	 */
	private function stored(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$out = array();
		foreach ( $stored as $scope => $value ) {
			if ( is_string( $value ) ) {
				$out[ (string) $scope ] = $value;
			}
		}
		return $out;
	}

	/**
	 * The 32-byte encryption key.
	 *
	 * @throws \RuntimeException When neither REPOUPDATER_KEY nor usable WordPress salts are defined.
	 */
	private function key(): string {
		$secret = ( $this->constant )( 'REPOUPDATER_KEY' );
		if ( ! is_string( $secret ) || '' === $secret ) {
			$auth_key = ( $this->constant )( 'AUTH_KEY' );
			$salt     = ( $this->constant )( 'SECURE_AUTH_SALT' );
			if ( ! is_string( $auth_key ) || ! is_string( $salt ) || strlen( $auth_key . $salt ) < 32
				|| str_contains( $auth_key . $salt, 'put your unique phrase here' ) ) {
				throw new \RuntimeException( __( 'No encryption key: define REPOUPDATER_KEY or set unique AUTH_KEY and SECURE_AUTH_SALT values in wp-config.php.', 'repoupdater' ) );
			}
			$secret = $auth_key . '|' . $salt;
		}
		return sodium_crypto_generichash( 'repoupdater-token-vault|' . $secret, '', SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES );
	}
}
