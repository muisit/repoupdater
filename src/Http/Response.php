<?php
/**
 * HTTP response value object.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Http;

/**
 * Immutable HTTP response.
 */
final class Response {

	/**
	 * Constructor.
	 *
	 * @param int                   $status  HTTP status code.
	 * @param string                $body    Response body.
	 * @param array<string, string> $headers Headers, lower-case names.
	 */
	public function __construct(
		public readonly int $status,
		public readonly string $body,
		public readonly array $headers = array()
	) {
	}

	/**
	 * Returns a header value, or an empty string.
	 *
	 * @param string $name Header name, case-insensitive.
	 */
	public function header( string $name ): string {
		return $this->headers[ strtolower( $name ) ] ?? '';
	}
}
