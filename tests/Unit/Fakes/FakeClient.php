<?php
/**
 * HTTP client that returns queued responses.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Tests\Unit\Fakes;

use RepoUpdater\Http\Client;
use RepoUpdater\Http\HttpException;
use RepoUpdater\Http\Response;

/**
 * Records requests and replays queued responses or exceptions.
 */
final class FakeClient extends Client {

	/** @var array<int, Response|HttpException> */
	public array $queue = array();

	/** @var array<int, array{url: string, headers: array<string, string>, options: array<string, mixed>}> */
	public array $requests = array();

	public function get( string $url, array $headers = array(), array $options = array() ): Response {
		$this->requests[] = array(
			'url'     => $url,
			'headers' => $headers,
			'options' => $options,
		);
		$next             = array_shift( $this->queue );
		if ( null === $next ) {
			throw new \LogicException( 'No response queued for ' . $url );
		}
		if ( $next instanceof HttpException ) {
			throw $next;
		}
		if ( isset( $options['filename'] ) ) {
			// Like WP_Http with stream => true: the body goes to the file.
			file_put_contents( $options['filename'], $next->body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return new Response( $next->status, '', $next->headers );
		}
		return $next;
	}
}
