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

	/** @var array<int, array{url: string, headers: array<string, string>}> */
	public array $requests = array();

	public function get( string $url, array $headers = array() ): Response {
		$this->requests[] = array(
			'url'     => $url,
			'headers' => $headers,
		);
		$next             = array_shift( $this->queue );
		if ( null === $next ) {
			throw new \LogicException( 'No response queued for ' . $url );
		}
		if ( $next instanceof HttpException ) {
			throw $next;
		}
		return $next;
	}
}
