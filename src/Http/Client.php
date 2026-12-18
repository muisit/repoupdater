<?php
/**
 * Thin wrapper around the WordPress HTTP API.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Http;

/**
 * Performs GET requests with sane defaults and returns Response objects.
 */
class Client {

	public const TIMEOUT = 10;

	/**
	 * Performs a GET request.
	 *
	 * @param string                $url     URL.
	 * @param array<string, string> $headers Request headers.
	 * @throws HttpException On transport errors.
	 */
	public function get( string $url, array $headers = array() ): Response {
		$args = array(
			'timeout'     => self::TIMEOUT,
			'redirection' => 3,
			'user-agent'  => 'RepoUpdater/' . ( defined( 'REPOUPDATER_VERSION' ) ? REPOUPDATER_VERSION : 'dev' ),
			'headers'     => $headers,
		);

		/**
		 * Filters the arguments of RepoUpdater's HTTP requests.
		 *
		 * @param array<string, mixed> $args Arguments for wp_safe_remote_get().
		 * @param string               $url  Request URL.
		 */
		$args = (array) apply_filters( 'repoupdater/http_args', $args, $url );

		$result = wp_safe_remote_get( $url, $args );
		if ( is_wp_error( $result ) ) {
			throw new HttpException( $result->get_error_message() );
		}

		// An array or a (Requests) CaseInsensitiveDictionary; both are iterable.
		$headers_out = array();
		foreach ( wp_remote_retrieve_headers( $result ) as $name => $value ) {
			$headers_out[ strtolower( (string) $name ) ] = is_array( $value ) ? (string) end( $value ) : (string) $value;
		}

		return new Response(
			(int) wp_remote_retrieve_response_code( $result ),
			wp_remote_retrieve_body( $result ),
			$headers_out
		);
	}
}
