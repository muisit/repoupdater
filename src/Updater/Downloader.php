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
use RepoUpdater\Http\TokenSafeClient;
use RepoUpdater\Package\Package;
use RepoUpdater\Package\PackageRegistry;
use RepoUpdater\Package\RepoUrl;
use RepoUpdater\Storage\Log;

/**
 * Hooks upgrader_pre_download for managed packages.
 *
 * The package URL is the REST API asset URL. GitHub answers it with a redirect to its
 * storage host; TokenSafeClient follows that without sending the token along. The zip is then
 * verified against the release's SHA-256 checksums, if it has any.
 */
class Downloader {

	/**
	 * REST API asset URL: owner, repo, asset id.
	 */
	public const ASSET_URL_PATTERN = '#^https://api\.github\.com/repos/([^/?\#]+)/([^/?\#]+)/releases/assets/(\d+)$#';

	private const TIMEOUT = 300;

	/**
	 * HTTP client that never sends the token outside api.github.com.
	 *
	 * @var TokenSafeClient
	 */
	private readonly TokenSafeClient $http;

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
		Client $client,
		?callable $tempfile = null,
		private readonly ?Log $log = null
	) {
		$this->http     = new TokenSafeClient( $client );
		$this->tempfile = $tempfile ?? static fn( string $name ): string => wp_tempnam( $name );
	}

	/**
	 * Registers the hooks.
	 */
	public function register(): void {
		add_filter( 'upgrader_pre_download', array( $this, 'filter_download' ), 10, 4 );
	}

	/**
	 * Filter callback: downloads the package of a managed plugin or theme.
	 *
	 * @param mixed $reply      False, or the result of an earlier filter.
	 * @param mixed $package    Package URL.
	 * @param mixed $upgrader   The WP_Upgrader instance.
	 * @param mixed $hook_extra Extra arguments; contains 'plugin' or 'theme' when updating.
	 * @return mixed Path of the downloaded file, WP_Error, or $reply unchanged.
	 */
	public function filter_download( $reply, $package, $upgrader = null, $hook_extra = array() ) {
		if ( false !== $reply || ! is_string( $package ) ) {
			return $reply;
		}
		$managed = $this->registry->from_hook_extra( $hook_extra );
		$repo    = self::repo_from_asset_url( $package );
		if ( null === $managed || null === $repo || $repo->key() !== $managed->repo->key() ) {
			return $reply;
		}

		if ( $upgrader instanceof \WP_Upgrader ) {
			$upgrader->skin->feedback( 'downloading_package', $package );
		}

		try {
			$file = $this->download( $repo, $package );
			$this->verify( $managed, (int) basename( $package ), $file );
			/* translators: %s: asset id. */
			$this->log?->debug( $repo->full_name(), sprintf( __( 'Downloaded release asset %s.', 'repoupdater' ), basename( $package ) ) );
			return $file;
		} catch ( HttpException $e ) {
			$this->log?->error( $repo->full_name(), __( 'Download failed:', 'repoupdater' ) . ' ' . $e->getMessage() );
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
			$response = $this->http->get(
				$url,
				$this->provider->api_headers( $repo, 'application/octet-stream' ),
				array(
					'filename' => $file,
					'timeout'  => self::TIMEOUT,
				)
			);
			if ( 200 !== $response->status ) {
				throw new HttpException( self::error_message( $response->status ) );
			}
			self::assert_zip( $file );
			return $file;
		} catch ( HttpException $e ) {
			wp_delete_file( $file );
			throw $e;
		}//end try
	}

	/**
	 * Verifies a downloaded zip against every checksum of its release; deletes it when it cannot be trusted.
	 *
	 * @param Package $package  The package being updated.
	 * @param int     $asset_id Asset id of the zip.
	 * @param string  $file     Path of the downloaded zip.
	 * @throws HttpException When a checksum does not match or cannot be read.
	 */
	private function verify( Package $package, int $asset_id, string $file ): void {
		try {
			$release = $this->provider->release_for_asset( $package, $asset_id );
			if ( null === $release ) {
				throw new HttpException( __( 'Could not find the release of this download on GitHub, so it cannot be verified. Check for updates again.', 'repoupdater' ) );
			}
			$checksums = $this->provider->checksums( $package, $release );
			$actual    = array() === $checksums ? '' : (string) hash_file( 'sha256', $file );
			foreach ( $checksums as $expected ) {
				if ( ! hash_equals( $expected, $actual ) ) {
					throw new HttpException( __( 'The SHA-256 checksum of the download does not match the release. The update was not installed.', 'repoupdater' ) );
				}
			}
		} catch ( HttpException $e ) {
			wp_delete_file( $file );
			throw $e;
		}
		if ( array() !== $checksums ) {
			/* translators: %s: release tag. */
			$this->log?->debug( $package->repo->full_name(), sprintf( __( 'Verified the SHA-256 checksum of release %s.', 'repoupdater' ), $release->tag ) );
		}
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
	 * Checks the download is a zip file (and not, say, a JSON error page).
	 *
	 * @param string $file Path.
	 * @throws HttpException When it is not.
	 */
	private static function assert_zip( string $file ): void {
		if ( ! is_readable( $file ) ) {
			throw new HttpException( __( 'The downloaded release asset could not be read.', 'repoupdater' ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads 4 bytes of a local temp file.
		$magic = (string) file_get_contents( $file, false, null, 0, 4 );
		if ( "PK\x03\x04" !== $magic && "PK\x05\x06" !== $magic ) {
			throw new HttpException( __( 'The downloaded release asset is not a zip file.', 'repoupdater' ) );
		}
	}

	/**
	 * Message for a failed download.
	 *
	 * @param int $status HTTP status.
	 */
	private static function error_message( int $status ): string {
		return match ( $status ) {
			401     => __( 'GitHub rejected the token (HTTP 401) while downloading; it may be expired or revoked.', 'repoupdater' ),
			403     => __( 'GitHub refused the download (HTTP 403); the token may lack access, or the rate limit was reached.', 'repoupdater' ),
			404     => __( 'Release asset not found (HTTP 404); for a private repository a token with access is required.', 'repoupdater' ),
			default => sprintf( /* translators: %d: HTTP status code. */ __( 'Download failed: HTTP %d.', 'repoupdater' ), $status ),
		};
	}
}
