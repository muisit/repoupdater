<?php
/**
 * Fetches releases from the GitHub REST API.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\GitHub;

use RepoUpdater\Http\Client;
use RepoUpdater\Http\HttpException;
use RepoUpdater\Http\Response;
use RepoUpdater\Package\Package;
use RepoUpdater\Package\RepoUrl;
use RepoUpdater\Storage\ReleaseCache;
use RepoUpdater\Storage\TokenVault;

/**
 * GitHub update source with caching, conditional requests and rate-limit handling.
 *
 * @phpstan-import-type CacheEntry from ReleaseCache
 */
class GitHubProvider implements ProviderInterface {

	public const DEFAULT_TTL = 6 * 3600;

	/**
	 * After a failed request, wait this long before trying again.
	 */
	public const ERROR_RETRY = 3600;

	/**
	 * Releases fetched per request; enough to find the newest stable release behind a series of pre-releases.
	 */
	private const PER_PAGE = 30;

	/**
	 * Constructor.
	 *
	 * @param Client          $client   HTTP client.
	 * @param ReleaseCache    $cache    Release cache.
	 * @param ReleaseSelector $selector Release selection logic.
	 * @param TokenVault      $tokens   GitHub tokens.
	 */
	public function __construct(
		private readonly Client $client,
		private readonly ReleaseCache $cache,
		private readonly ReleaseSelector $selector,
		private readonly TokenVault $tokens
	) {
	}

	/**
	 * {@inheritDoc}
	 *
	 * Always the REST API asset URL: it works for public and private repositories and is
	 * downloaded by Downloader, which handles the token and the redirect to GitHub's storage.
	 *
	 * @param Package $package The package.
	 * @param Release $release The release.
	 */
	public function package_url( Package $package, Release $release ): string {
		return '' !== $release->asset->api_url ? $release->asset->api_url : $release->asset->download_url;
	}

	/**
	 * Headers for GitHub REST API requests, with the token when one is configured.
	 *
	 * Only use these for requests to https://api.github.com.
	 *
	 * @param RepoUrl $repo   Repository.
	 * @param string  $accept Accept header.
	 * @return array<string, string>
	 */
	public function api_headers( RepoUrl $repo, string $accept = 'application/vnd.github+json' ): array {
		$headers = array(
			'Accept'               => $accept,
			'X-GitHub-Api-Version' => '2022-11-28',
		);
		$token   = $this->tokens->token_for( $repo );
		if ( null !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}
		return $headers;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Package $package The package.
	 * @param bool    $force   Bypass the freshness of the cache.
	 */
	public function latest_release( Package $package, bool $force = false ): ?Release {
		$release = $this->selector->select( $this->releases( $package->repo, $force ), $package );

		/**
		 * Filters the release RepoUpdater offers for a package.
		 *
		 * @param Release|null $release The selected release, or null.
		 * @param Package      $package The package.
		 */
		$release = apply_filters( 'repoupdater/release', $release, $package );
		return $release instanceof Release ? $release : null;
	}

	/**
	 * Returns the normalized releases of a repository, from cache when fresh.
	 *
	 * Falls back to stale cached data (or an empty list) when GitHub cannot be reached.
	 *
	 * @param RepoUrl $repo  Repository.
	 * @param bool    $force Bypass the freshness of the cache.
	 * @return array<int, array<string, mixed>>
	 */
	public function releases( RepoUrl $repo, bool $force = false ): array {
		$now   = time();
		$entry = $this->cache->get( $repo );

		if ( null !== $entry && ! $force && $entry['fresh_until'] > $now ) {
			return $entry['releases'];
		}

		$blocked_until = $this->cache->blocked_until();
		if ( $blocked_until > $now ) {
			return null === $entry ? array() : $entry['releases'];
		}

		$headers = $this->api_headers( $repo );
		if ( null !== $entry && '' !== $entry['etag'] ) {
			$headers['If-None-Match'] = $entry['etag'];
		}

		try {
			$response = $this->client->get( $repo->api_url( 'releases?per_page=' . self::PER_PAGE ), $headers );
			return $this->handle_response( $repo, $response, $entry, $now );
		} catch ( HttpException $e ) {
			return $this->record_error( $repo, $entry, $now, $e->getMessage() );
		}
	}

	/**
	 * Returns the last error for a repository, or an empty string.
	 *
	 * @param RepoUrl $repo Repository.
	 */
	public function last_error( RepoUrl $repo ): string {
		$entry = $this->cache->get( $repo );
		return null === $entry ? '' : $entry['error'];
	}

	/**
	 * Processes an API response and updates the cache.
	 *
	 * @param RepoUrl         $repo     Repository.
	 * @param Response        $response API response.
	 * @param CacheEntry|null $entry    Current cache entry.
	 * @param int             $now      Current time.
	 * @return array<int, array<string, mixed>>
	 * @throws HttpException On unexpected responses.
	 */
	private function handle_response( RepoUrl $repo, Response $response, ?array $entry, int $now ): array {
		if ( 304 === $response->status && null !== $entry ) {
			$entry['fresh_until'] = $now + $this->ttl();
			$entry['checked_at']  = $now;
			$entry['error']       = '';
			$this->cache->set( $repo, $entry );
			return $entry['releases'];
		}

		if ( 403 === $response->status || 429 === $response->status ) {
			$until = $this->rate_limit_reset( $response, $now );
			if ( null !== $until ) {
				$this->cache->block_until( $until );
				throw new HttpException( sprintf( 'GitHub rate limit reached; retrying after %s UTC.', gmdate( 'Y-m-d H:i', $until ) ) );
			}
		}

		if ( 401 === $response->status ) {
			throw new HttpException( 'GitHub rejected the token (HTTP 401); it may be expired or revoked.' );
		}

		if ( 404 === $response->status ) {
			throw new HttpException(
				null === $this->tokens->token_for( $repo )
					? 'Repository not found, or it is private and needs a token.'
					: 'Repository not found, or the token has no access to it.'
			);
		}

		if ( 200 !== $response->status ) {
			throw new HttpException( sprintf( 'Unexpected response from GitHub: HTTP %d.', $response->status ) );
		}

		$data = json_decode( $response->body, true );
		if ( ! is_array( $data ) || ! array_is_list( $data ) ) {
			throw new HttpException( 'GitHub returned an invalid release list.' );
		}

		$releases = self::normalize_releases( $data );
		$this->cache->set(
			$repo,
			array(
				'releases'    => $releases,
				'etag'        => $response->header( 'etag' ),
				'fresh_until' => $now + $this->ttl(),
				'checked_at'  => $now,
				'error'       => '',
			)
		);
		return $releases;
	}

	/**
	 * Stores an error and returns the best data still available.
	 *
	 * @param RepoUrl         $repo    Repository.
	 * @param CacheEntry|null $entry   Current cache entry.
	 * @param int             $now     Current time.
	 * @param string          $message Error message.
	 * @return array<int, array<string, mixed>>
	 */
	private function record_error( RepoUrl $repo, ?array $entry, int $now, string $message ): array {
		$entry = $entry ?? array(
			'releases'    => array(),
			'etag'        => '',
			'fresh_until' => 0,
			'checked_at'  => 0,
		);

		$entry['fresh_until'] = $now + min( self::ERROR_RETRY, $this->ttl() );
		$entry['checked_at']  = $now;
		$entry['error']       = $message;
		$this->cache->set( $repo, $entry );

		return $entry['releases'];
	}

	/**
	 * Works out until when a 403/429 response blocks us; null if it is not a rate-limit response.
	 *
	 * @param Response $response API response.
	 * @param int      $now      Current time.
	 */
	private function rate_limit_reset( Response $response, int $now ): ?int {
		$retry_after = $response->header( 'retry-after' );
		if ( '' !== $retry_after && ctype_digit( $retry_after ) ) {
			return $now + max( 1, (int) $retry_after );
		}
		if ( '0' === $response->header( 'x-ratelimit-remaining' ) ) {
			$reset = (int) $response->header( 'x-ratelimit-reset' );
			return $reset > $now ? $reset : $now + 60;
		}
		if ( 429 === $response->status ) {
			return $now + 60;
		}
		return null;
	}

	/**
	 * Cache time-to-live in seconds.
	 */
	private function ttl(): int {
		/**
		 * Filters how long RepoUpdater trusts cached release data, in seconds.
		 *
		 * @param int $ttl Default 6 hours.
		 */
		return max( 60, (int) apply_filters( 'repoupdater/cache_ttl', self::DEFAULT_TTL ) );
	}

	/**
	 * Keeps only the fields RepoUpdater needs from the GitHub API response.
	 *
	 * @param array<int, mixed> $data Decoded API response.
	 * @return array<int, array<string, mixed>>
	 */
	public static function normalize_releases( array $data ): array {
		$releases = array();
		foreach ( $data as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['tag_name'] ) || ! is_string( $item['tag_name'] ) ) {
				continue;
			}

			$assets = array();
			foreach ( (array) ( $item['assets'] ?? array() ) as $asset ) {
				if ( ! is_array( $asset ) || ! isset( $asset['name'] ) || ! is_string( $asset['name'] ) ) {
					continue;
				}
				$assets[] = array(
					'id'           => (int) ( $asset['id'] ?? 0 ),
					'name'         => $asset['name'],
					'api_url'      => self::string_field( $asset, 'url' ),
					'download_url' => self::string_field( $asset, 'browser_download_url' ),
					'size'         => (int) ( $asset['size'] ?? 0 ),
				);
			}

			$releases[] = array(
				'tag'          => $item['tag_name'],
				'draft'        => ! empty( $item['draft'] ),
				'prerelease'   => ! empty( $item['prerelease'] ),
				'html_url'     => self::string_field( $item, 'html_url' ),
				'body'         => self::string_field( $item, 'body' ),
				'published_at' => self::string_field( $item, 'published_at' ),
				'assets'       => $assets,
			);
		}//end foreach
		return $releases;
	}

	/**
	 * Reads a string field.
	 *
	 * @param array<mixed> $data Source.
	 * @param string       $key  Key.
	 */
	private static function string_field( array $data, string $key ): string {
		return isset( $data[ $key ] ) && is_string( $data[ $key ] ) ? $data[ $key ] : '';
	}
}
