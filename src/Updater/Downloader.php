<?php
/**
 * Downloads release assets, also from private repositories.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Updater;

use RepoUpdater\GitHub\GitHubProvider;
use RepoUpdater\Http\Client;
use RepoUpdater\Http\HttpException;
use RepoUpdater\Package\PackageRegistry;
use RepoUpdater\Package\RepoUrl;
use RepoUpdater\Storage\Log;

/**
 * Hooks upgrader_pre_download for managed packages.
 *
 * The package URL is the REST API asset URL. GitHub answers it with a redirect to its
 * storage host (objects.githubusercontent.com or similar) using a short-lived signed URL.
 * We follow redirects ourselves, one hop at a time, and only send the token to api.github.com.
 */
class Downloader {

	/**
	 * REST API asset URL: owner, repo, asset id.
	 */
	public const ASSET_URL_PATTERN = '#^https://api\.github\.com/repos/([^/?\#]+)/([^/?\#]+)/releases/assets/(\d+)$#';

	/**
	 * The only host that ever receives the token.
	 */
	public const TOKEN_HOST = 'api.github.com';

	private const MAX_HOPS = 5;

	private const TIMEOUT = 300;

	/**
	 * Creates a temporary file name for a download.
	 *
	 * @var callable(string): string
	 */
	private $tempfile;

	/**
	 * Constructor.
	 *
	 * @param PackageRegistry               $registry Managed packages.
	 * @param GitHubProvider                $provider Supplies API headers (with token).
	 * @param Client                        $client   HTTP client.
	 * @param callable(string): string|null $tempfile Temp file factory; defaults to wp_tempnam().
	 * @param Log|null                      $log      Activity log.
	 */
	public function __construct(
		private readonly PackageRegistry $registry,
		private readonly GitHubProvider $provider,
		private readonly Client $client,
		?callable $tempfile = null,
		private readonly ?Log $log = null
	) {
		$this->tempfile = $tempfile ?? static fn( string $name ): string => wp_tempnam( $name );
	}

	/**
	 * Registers the hooks.
	 */
	public function register(): void {
		add_filter( 'upgrader_pre_download', array( $this, 'filter_download' ), 10, 4 );
	}

	/**
	 * Filter callback: downloads the package of a managed plugin.
	 *
	 * @param mixed $reply      False, or the result of an earlier filter.
	 * @param mixed $package    Package URL.
	 * @param mixed $upgrader   The WP_Upgrader instance.
	 * @param mixed $hook_extra Extra arguments; contains 'plugin' when updating a plugin.
	 * @return mixed Path of the downloaded file, WP_Error, or $reply unchanged.
	 */
	public function filter_download( $reply, $package, $upgrader = null, $hook_extra = array() ) {
		if ( false !== $reply || ! is_string( $package ) ) {
			return $reply;
		}
		if ( ! is_array( $hook_extra ) || ! isset( $hook_extra['plugin'] ) || ! is_string( $hook_extra['plugin'] ) ) {
			return $reply;
		}

		$managed = $this->registry->plugin( $hook_extra['plugin'] );
		$repo    = self::repo_from_asset_url( $package );
		if ( null === $managed || null === $repo || $repo->key() !== $managed->repo->key() ) {
			return $reply;
		}

		if ( $upgrader instanceof \WP_Upgrader ) {
			$upgrader->skin->feedback( 'downloading_package', $package );
		}

		try {
			$file = $this->download( $repo, $package );
			$this->log?->debug( $repo->full_name(), 'Downloaded release asset ' . basename( $package ) . '.' );
			return $file;
		} catch ( HttpException $e ) {
			$this->log?->error( $repo->full_name(), 'Download failed: ' . $e->getMessage() );
			return new \WP_Error( 'repoupdater_download_failed', esc_html( $e->getMessage() ) );
		}
	}

	/**
	 * Downloads an asset to a temporary file.
	 *
	 * @param RepoUrl $repo Repository the asset belongs to.
	 * @param string  $url  REST API asset URL.
	 * @return string Path of the downloaded file.
	 * @throws HttpException When the download fails.
	 */
	public function download( RepoUrl $repo, string $url ): string {
		$file = ( $this->tempfile )( basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) . '.zip' );

		try {
			$api_headers = $this->provider->api_headers( $repo, 'application/octet-stream' );

			for ( $hop = 0; $hop <= self::MAX_HOPS; $hop++ ) {
				$parts = wp_parse_url( $url );
				if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) ) {
					throw new HttpException( 'Refusing to download from a non-HTTPS URL.' );
				}

				$response = $this->client->get(
					$url,
					self::headers_for_host( strtolower( $parts['host'] ), $api_headers ),
					array(
						'redirection' => 0,
						'filename'    => $file,
						'timeout'     => self::TIMEOUT,
					)
				);

				if ( in_array( $response->status, array( 301, 302, 303, 307, 308 ), true ) ) {
					$url = self::resolve_location( $response->header( 'location' ), $parts );
					continue;
				}

				if ( 200 === $response->status ) {
					self::assert_zip( $file );
					return $file;
				}

				throw new HttpException( self::error_message( $response->status ) );
			}//end for

			throw new HttpException( 'Too many redirects while downloading the release.' );
		} catch ( HttpException $e ) {
			wp_delete_file( $file );
			throw $e;
		}//end try
	}

	/**
	 * Extracts the repository from a REST API asset URL.
	 *
	 * @param string $url URL.
	 */
	public static function repo_from_asset_url( string $url ): ?RepoUrl {
		if ( 1 !== preg_match( self::ASSET_URL_PATTERN, $url, $m ) ) {
			return null;
		}
		return RepoUrl::parse( 'https://github.com/' . rawurldecode( $m[1] ) . '/' . rawurldecode( $m[2] ) );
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
			throw new HttpException( 'GitHub sent a redirect without a location.' );
		}
		if ( str_starts_with( $location, '//' ) ) {
			return 'https:' . $location;
		}
		if ( str_starts_with( $location, '/' ) ) {
			return 'https://' . $current['host'] . $location;
		}
		return $location;
	}

	/**
	 * Checks the download is a zip file (and not, say, a JSON error page).
	 *
	 * @param string $file Path.
	 * @throws HttpException When it is not.
	 */
	private static function assert_zip( string $file ): void {
		if ( ! is_readable( $file ) ) {
			throw new HttpException( 'The downloaded release asset could not be read.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads 4 bytes of a local temp file.
		$magic = (string) file_get_contents( $file, false, null, 0, 4 );
		if ( "PK\x03\x04" !== $magic && "PK\x05\x06" !== $magic ) {
			throw new HttpException( 'The downloaded release asset is not a zip file.' );
		}
	}

	/**
	 * Message for a failed download.
	 *
	 * @param int $status HTTP status.
	 */
	private static function error_message( int $status ): string {
		return match ( $status ) {
			401     => 'GitHub rejected the token (HTTP 401) while downloading; it may be expired or revoked.',
			403     => 'GitHub refused the download (HTTP 403); the token may lack access, or the rate limit was reached.',
			404     => 'Release asset not found (HTTP 404); for a private repository a token with access is required.',
			default => sprintf( 'Download failed: HTTP %d.', $status ),
		};
	}
}
