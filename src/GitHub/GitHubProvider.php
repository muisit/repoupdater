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
use RepoUpdater\Http\TokenSafeClient;
use RepoUpdater\Package\Package;
use RepoUpdater\Package\RepoUrl;
use RepoUpdater\Storage\Log;
use RepoUpdater\Storage\ReleaseCache;
use RepoUpdater\Storage\TokenVault;
use RepoUpdater\Updater\PackageStatus;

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
	 * How long info.json is kept. Asset ids are never reused, so its contents cannot change.
	 */
	private const METADATA_TTL = 30 * 86400;

	/**
	 * HTTP client that never sends the token outside api.github.com.
	 *
	 * @var TokenSafeClient
	 */
	private readonly TokenSafeClient $http;

	/**
	 * Repositories whose release list was downloaded (not cached or unchanged) in this request.
	 *
	 * @var array<string, true>
	 */
	private array $downloaded = array();

	/**
	 * Packages for which releases without a zip were already logged in this request.
	 *
	 * @var array<string, true>
	 */
	private array $reported = array();

	/**
	 * Constructor.
	 *
	 * @param Client          $client   HTTP client.
	 * @param ReleaseCache    $cache    Release cache.
	 * @param ReleaseSelector $selector Release selection logic.
	 * @param TokenVault      $tokens   GitHub tokens.
	 * @param Log|null        $log      Activity log.
	 */
	public function __construct(
		Client $client,
		private readonly ReleaseCache $cache,
		private readonly ReleaseSelector $selector,
		private readonly TokenVault $tokens,
		private readonly ?Log $log = null
	) {
		$this->http = new TokenSafeClient( $client );
	}

	/**
	 * Returns the release the cache knows about, without calling GitHub. For display only.
	 *
	 * @param Package $package The package.
	 */
	public function cached_release( Package $package ): ?Release {
		$entry = $this->cache->get( $package->repo );
		return null === $entry ? null : $this->select( $entry['releases'], $package );
	}

	/**
	 * Returns when a repository was last checked and the last error, without calling GitHub.
	 *
	 * @param RepoUrl $repo Repository.
	 * @return array{checked_at: int, error: string}|null Null when it was never checked.
	 */
	public function status( RepoUrl $repo ): ?array {
		$entry = $this->cache->get( $repo );
		if ( null === $entry ) {
			return null;
		}
		return array(
			'checked_at' => $entry['checked_at'],
			'error'      => $entry['error'],
		);
	}

	/**
	 * Returns the result of the last check of a package, without calling GitHub.
	 *
	 * @param Package $package The package.
	 */
	public function package_status( Package $package ): PackageStatus {
		$status = $this->status( $package->repo );
		if ( null === $status ) {
			return new PackageStatus( PackageStatus::UNCHECKED );
		}
		$latest = $this->cached_release( $package );
		$state  = match ( true ) {
			'' !== $status['error'] => PackageStatus::ERROR,
			null === $latest        => PackageStatus::NO_RELEASE,
			version_compare( $latest->version, $package->version, '>' ) => PackageStatus::UPDATE,
			default                 => PackageStatus::CURRENT,
		};
		return new PackageStatus( $state, $latest, $status['checked_at'], $status['error'] );
	}

	/**
	 * Returns the installable releases for the package's channel, newest first (for the changelog).
	 *
	 * @param Package $package The package.
	 * @param int     $limit   Maximum number of releases.
	 * @return array<int, Release>
	 */
	public function recent_releases( Package $package, int $limit = 10 ): array {
		return array_slice( $this->selector->eligible( $this->releases( $package->repo ), $package ), 0, $limit );
	}

	/**
	 * Returns the repository's README as Markdown, cached like the releases; empty when unavailable.
	 *
	 * @param RepoUrl $repo Repository.
	 */
	public function readme( RepoUrl $repo ): string {
		$key    = 'repoupdater_readme_' . md5( $repo->key() );
		$cached = get_transient( $key );
		if ( is_string( $cached ) ) {
			return $cached;
		}

		$readme = '';
		$ttl    = $this->ttl();
		try {
			$response = $this->http->get( $repo->api_url( 'readme' ), $this->api_headers( $repo, 'application/vnd.github.raw+json' ) );
			if ( 200 === $response->status ) {
				$readme = $response->body;
			} elseif ( 404 !== $response->status ) {
				$ttl = min( self::ERROR_RETRY, $ttl );
			}
		} catch ( HttpException $e ) {
			$ttl = min( self::ERROR_RETRY, $ttl );
		}

		set_transient( $key, $readme, $ttl );
		return $readme;
	}

	/**
	 * Checks a token against GitHub and describes the result.
	 *
	 * With a repository: checks the token can read it. Without: checks the token is valid.
	 *
	 * @param string       $token The token to test (not necessarily stored yet).
	 * @param RepoUrl|null $repo  Repository to check access to, or null.
	 * @return string Human readable success message.
	 * @throws HttpException When the token does not work.
	 */
	public function test_token( string $token, ?RepoUrl $repo = null ): string {
		$headers  = array(
			'Accept'               => 'application/vnd.github+json',
			'X-GitHub-Api-Version' => '2022-11-28',
			'Authorization'        => 'Bearer ' . $token,
		);
		$url      = null === $repo ? 'https://api.github.com/rate_limit' : $repo->api_url();
		$response = $this->http->get( $url, $headers );

		if ( 401 === $response->status ) {
			throw new HttpException( __( 'GitHub rejected the token (HTTP 401); it may be expired, revoked or mistyped.', 'repoupdater' ) );
		}
		if ( null !== $repo && 404 === $response->status ) {
			/* translators: %s: repository. */
			throw new HttpException( sprintf( __( 'The token is valid, but has no access to %s.', 'repoupdater' ), $repo->full_name() ) );
		}
		if ( 200 !== $response->status ) {
			/* translators: %d: HTTP status code. */
			throw new HttpException( sprintf( __( 'Unexpected response from GitHub: HTTP %d.', 'repoupdater' ), $response->status ) );
		}

		$remaining = $response->header( 'x-ratelimit-remaining' );
		$limit     = $response->header( 'x-ratelimit-limit' );
		$rate      = '' !== $remaining && '' !== $limit ? ' ' . sprintf( /* translators: 1: requests left, 2: limit. */ __( '%1$s of %2$s API requests left this hour.', 'repoupdater' ), $remaining, $limit ) : '';

		return null === $repo
			? __( 'The token works.', 'repoupdater' ) . $rate
			: sprintf( /* translators: %s: repository. */ __( 'The token works and can read %s.', 'repoupdater' ), $repo->full_name() ) . $rate;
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
		return self::asset_url( $package->repo, $release->asset );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Package $package The package.
	 * @param Release $release The release.
	 */
	public function metadata( Package $package, Release $release ): ReleaseMetadata {
		if ( null === $release->info ) {
			return new ReleaseMetadata();
		}

		$key    = 'repoupdater_info_' . md5( self::asset_url( $package->repo, $release->info ) );
		$cached = get_transient( $key );
		if ( is_string( $cached ) ) {
			return ReleaseMetadata::from_json( $cached ) ?? new ReleaseMetadata();
		}
		if ( $this->cache->blocked_until() > time() ) {
			return new ReleaseMetadata();
		}

		try {
			$json     = $this->asset_body( $package->repo, $release->info );
			$metadata = ReleaseMetadata::from_json( $json );
			if ( null === $metadata ) {
				$this->log?->error( $package->repo->full_name(), self::invalid_info_message( $release ) );
			}
			set_transient( $key, $json, self::METADATA_TTL );
			return $metadata ?? new ReleaseMetadata();
		} catch ( HttpException $e ) {
			$this->log?->error( $package->repo->full_name(), $e->getMessage() );
			// An empty object: no metadata until the next attempt.
			set_transient( $key, '{}', self::ERROR_RETRY );
			return new ReleaseMetadata();
		}
	}

	/**
	 * Returns the SHA-256 checksums the zip of a release must match, from info.json and "<zip>.sha256".
	 *
	 * Always asks GitHub. Throws when a checksum may exist but cannot be read: the installation must not go on
	 * unverified then.
	 *
	 * @param Package $package The package.
	 * @param Release $release The release.
	 * @return array<int, string> Lower-case hex checksums; empty when the release has none.
	 * @throws HttpException When info.json or the checksum file cannot be read.
	 */
	public function checksums( Package $package, Release $release ): array {
		$checksums = array();

		if ( null !== $release->info ) {
			$metadata = ReleaseMetadata::from_json( $this->asset_body( $package->repo, $release->info ) );
			if ( null === $metadata ) {
				throw new HttpException( self::invalid_info_message( $release ) );
			}
			if ( '' !== $metadata->sha256 ) {
				$checksums[] = $metadata->sha256;
			}
		}

		if ( null !== $release->checksum ) {
			// "<hash>" or the output of sha256sum: "<hash>  <file>".
			$checksum = strtolower( (string) strtok( trim( $this->asset_body( $package->repo, $release->checksum ) ), " \t\r\n" ) );
			// A leading backslash is how sha256sum marks an escaped file name.
			$checksums[] = ltrim( $checksum, '\\' );
		}

		foreach ( $checksums as $checksum ) {
			if ( 1 !== preg_match( '/^[0-9a-f]{64}$/', $checksum ) ) {
				/* translators: %s: release tag. */
				throw new HttpException( sprintf( __( 'Release %s has an invalid SHA-256 checksum.', 'repoupdater' ), $release->tag ) );
			}
		}
		return $checksums;
	}

	/**
	 * Finds the release a zip asset belongs to, among those RepoUpdater would offer for the package.
	 *
	 * @param Package $package  The package.
	 * @param int     $asset_id Asset id.
	 */
	public function release_for_asset( Package $package, int $asset_id ): ?Release {
		// First the offered release, which can come from the repoupdater/release filter.
		$latest = $this->latest_release( $package );
		if ( null !== $latest && $latest->asset->id === $asset_id ) {
			return $latest;
		}
		foreach ( $this->selector->eligible( $this->releases( $package->repo ), $package ) as $release ) {
			if ( $release->asset->id === $asset_id ) {
				return $release;
			}
		}
		return null;
	}

	/**
	 * Download URL of an asset.
	 *
	 * Built from the package's own repository, so it also works when GitHub reports the
	 * repository under a new name (GitHub redirects the old one).
	 *
	 * @param RepoUrl $repo  Repository.
	 * @param Asset   $asset Asset.
	 */
	private static function asset_url( RepoUrl $repo, Asset $asset ): string {
		return $asset->id > 0 ? $repo->api_url( 'releases/assets/' . $asset->id ) : $asset->download_url;
	}

	/**
	 * Downloads a small text asset.
	 *
	 * @param RepoUrl $repo  Repository.
	 * @param Asset   $asset Asset.
	 * @throws HttpException When it cannot be downloaded.
	 */
	private function asset_body( RepoUrl $repo, Asset $asset ): string {
		$response = $this->http->get( self::asset_url( $repo, $asset ), $this->api_headers( $repo, 'application/octet-stream' ) );
		$this->assert_not_rate_limited( $response, time() );
		if ( 200 !== $response->status ) {
			/* translators: 1: file name, 2: HTTP status code. */
			throw new HttpException( sprintf( __( 'Could not download %1$s from GitHub: HTTP %2$d.', 'repoupdater' ), $asset->name, $response->status ) );
		}
		return $response->body;
	}

	/**
	 * Message for an info.json that is not a JSON object.
	 *
	 * @param Release $release The release.
	 */
	private static function invalid_info_message( Release $release ): string {
		/* translators: %s: release tag. */
		return sprintf( __( 'The info.json of release %s is not valid JSON.', 'repoupdater' ), $release->tag );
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
		$releases = $this->releases( $package->repo, $force );

		// Once per change on GitHub, not on every check.
		if ( isset( $this->downloaded[ $package->repo->key() ] ) && ! isset( $this->reported[ $package->key() ] ) ) {
			$this->reported[ $package->key() ] = true;
			foreach ( $this->selector->without_asset( $releases, $package ) as $tag ) {
				/* translators: 1: release tag, 2: plugin or theme name. */
				$this->log?->info( $package->repo->full_name(), sprintf( __( 'Skipped release %1$s: it has no matching zip for %2$s.', 'repoupdater' ), $tag, $package->name ) );
			}
		}

		return $this->select( $releases, $package );
	}

	/**
	 * Picks the release to offer from a release list.
	 *
	 * @param array<int, array<string, mixed>> $releases Normalized releases.
	 * @param Package                          $package  The package.
	 */
	private function select( array $releases, Package $package ): ?Release {
		$release = $this->selector->select( $releases, $package );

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
			$response = $this->http->get( $repo->api_url( 'releases?per_page=' . self::PER_PAGE ), $headers );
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
			$this->log?->debug( $repo->full_name(), __( 'Checked GitHub: no changes.', 'repoupdater' ) );
			return $entry['releases'];
		}

		$this->assert_not_rate_limited( $response, $now );

		if ( 401 === $response->status ) {
			throw new HttpException( __( 'GitHub rejected the token (HTTP 401); it may be expired or revoked.', 'repoupdater' ) );
		}

		if ( 404 === $response->status ) {
			throw new HttpException(
				null === $this->tokens->token_for( $repo )
					? __( 'Repository not found, or it is private and needs a token.', 'repoupdater' )
					: __( 'Repository not found, or the token has no access to it.', 'repoupdater' )
			);
		}

		if ( 200 !== $response->status ) {
			/* translators: %d: HTTP status code. */
			throw new HttpException( sprintf( __( 'Unexpected response from GitHub: HTTP %d.', 'repoupdater' ), $response->status ) );
		}

		$data = json_decode( $response->body, true );
		if ( ! is_array( $data ) || ! array_is_list( $data ) ) {
			throw new HttpException( __( 'GitHub returned an invalid release list.', 'repoupdater' ) );
		}

		$releases = self::normalize_releases( $data );

		$this->downloaded[ $repo->key() ] = true;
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
		/* translators: %d: number of releases. */
		$this->log?->info( $repo->full_name(), sprintf( __( 'Checked GitHub: %d release(s).', 'repoupdater' ), count( $releases ) ) );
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
		$this->log?->error( $repo->full_name(), $message );

		return $entry['releases'];
	}

	/**
	 * Stops and blocks further API requests when a response says we reached the rate limit.
	 *
	 * @param Response $response API response.
	 * @param int      $now      Current time.
	 * @throws HttpException When the rate limit was reached.
	 */
	private function assert_not_rate_limited( Response $response, int $now ): void {
		if ( 403 !== $response->status && 429 !== $response->status ) {
			return;
		}
		$until = $this->rate_limit_reset( $response, $now );
		if ( null !== $until ) {
			$this->cache->block_until( $until );
			/* translators: %s: date and time. */
			throw new HttpException( sprintf( __( 'GitHub rate limit reached; retrying after %s UTC.', 'repoupdater' ), gmdate( 'Y-m-d H:i', $until ) ) );
		}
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
