<?php
/**
 * Requests to the GitHub API that may be redirected elsewhere.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Http;

/**
 * Follows redirects one hop at a time and only sends the API headers (with the token) to api.github.com.
 *
 * GitHub redirects asset downloads to its storage host (objects.githubusercontent.com or similar)
 * with a short-lived signed URL, and API requests for renamed repositories to another API URL.
 */
final class TokenSafeClient {

	/**
	 * The only host that ever receives the token.
	 */
	public const TOKEN_HOST = 'api.github.com';

	private const MAX_HOPS = 5;

	/**
	 * Constructor.
	 *
	 * @param Client $client HTTP client.
	 */
	public function __construct( private readonly Client $client ) {
	}

	/**
	 * Performs a GET request and follows redirects safely. Returns the first response that is not a redirect.
	 *
	 * @param string                                  $url         URL, normally on api.github.com.
	 * @param array<string, string>                   $api_headers Headers for api.github.com, may contain the token.
	 * @param array{filename?: string, timeout?: int} $options     Request options, see Client::get().
	 * @throws HttpException On transport errors, non-HTTPS URLs and too many redirects.
	 */
	public function get( string $url, array $api_headers, array $options = array() ): Response {
		$options['redirection'] = 0;

		for ( $hop = 0; $hop <= self::MAX_HOPS; $hop++ ) {
			$parts = wp_parse_url( $url );
			if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) ) {
				throw new HttpException( __( 'Refusing to download from a non-HTTPS URL.', 'repoupdater' ) );
			}

			$response = $this->client->get( $url, self::headers_for_host( strtolower( $parts['host'] ), $api_headers ), $options );
			if ( ! in_array( $response->status, array( 301, 302, 303, 307, 308 ), true ) ) {
				return $response;
			}
			$url = self::resolve_location( $response->header( 'location' ), $parts );
		}

		throw new HttpException( __( 'Too many redirects from GitHub.', 'repoupdater' ) );
	}

	/**
	 * Request headers for a hop: the API headers (with token) for api.github.com, none of them elsewhere.
	 *
	 * @param string                $host        Lower-case host of the request.
	 * @param array<string, string> $api_headers Headers for api.github.com.
	 * @return array<string, string>
	 */
	public static function headers_for_host( string $host, array $api_headers ): array {
		if ( self::TOKEN_HOST === $host ) {
			return $api_headers;
		}
		return array( 'Accept' => 'application/octet-stream' );
	}

	/**
	 * Turns a Location header into an absolute URL.
	 *
	 * @param string               $location Location header.
	 * @param array<string, mixed> $current  Parsed URL of the request that redirected.
	 * @throws HttpException When the header is missing.
	 */
	private static function resolve_location( string $location, array $current ): string {
		$location = trim( $location );
		if ( '' === $location ) {
			throw new HttpException( __( 'GitHub sent a redirect without a location.', 'repoupdater' ) );
		}
		if ( str_starts_with( $location, '//' ) ) {
			return 'https:' . $location;
		}
		if ( str_starts_with( $location, '/' ) ) {
			return 'https://' . $current['host'] . $location;
		}
		return $location;
	}
}
