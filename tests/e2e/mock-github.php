<?php
/**
 * Plugin Name: RepoUpdater E2E GitHub mock
 * Description: Test-only must-use plugin. Plays GitHub for the fictional owner "repoupdater-e2e" (and, in the self-update test, for muisit/repoupdater); all other requests pass through.
 *
 * Repositories:
 * - repoupdater-e2e/ru-test-plugin     public
 * - repoupdater-e2e/ru-private-plugin  private: needs "Authorization: Bearer e2e-secret-token"
 * - and the other ones in build-fixtures.py, public
 * - muisit/repoupdater                 only when the constant REPOUPDATER_E2E_SELF is defined
 *
 * Like GitHub, an asset URL with Accept: application/octet-stream answers with a 302 to a
 * signed URL on objects.githubusercontent.com. That host rejects requests that carry an
 * Authorization header. Every request is logged in the option repoupdater_e2e_log.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test fixture, runs inside wp-env only.

const REPOUPDATER_E2E_TOKEN   = 'e2e-secret-token';
const REPOUPDATER_E2E_PRIVATE = array( 'ru-private-plugin' );

/**
 * Builds a WP_Http-style response array.
 *
 * @param int                   $code    Status.
 * @param string                $body    Body.
 * @param array<string, string> $headers Headers.
 * @param array<string, mixed>  $args    Request args (for streaming).
 * @return array<string, mixed>
 */
function repoupdater_e2e_response( int $code, string $body = '', array $headers = array(), array $args = array() ): array {
	$filename = null;
	if ( ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ) {
		file_put_contents( $args['filename'], $body );
		$filename = $args['filename'];
		$body     = '';
	}
	return array(
		'headers'  => $headers,
		'body'     => $body,
		'response' => array(
			'code'    => $code,
			'message' => (string) get_status_header_desc( $code ),
		),
		'cookies'  => array(),
		'filename' => $filename,
	);
}

add_filter(
	'pre_http_request',
	static function ( $response, $args, $url ) {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );

		$self       = '/repos/muisit/repoupdater';
		$is_self    = defined( 'REPOUPDATER_E2E_SELF' ) && ( $path === $self || str_starts_with( $path, $self . '/' ) );
		$api_prefix = $is_self ? '/repos/muisit/' : '/repos/repoupdater-e2e/';
		$is_api     = 'api.github.com' === $host && str_starts_with( $path, $api_prefix );
		$is_storage = 'objects.githubusercontent.com' === $host && str_starts_with( $path, '/e2e/' );
		if ( ! $is_api && ! $is_storage ) {
			return $response;
		}

		$headers = array_change_key_case( (array) ( $args['headers'] ?? array() ), CASE_LOWER );
		$auth    = isset( $headers['authorization'] ) ? (string) $headers['authorization'] : '';

		$log   = (array) get_option( 'repoupdater_e2e_log', array() );
		$log[] = array(
			'host' => $host,
			'path' => $path,
			'auth' => '' !== $auth,
		);
		update_option( 'repoupdater_e2e_log', $log, false );

		$build = WP_CONTENT_DIR . '/repoupdater-e2e/build/';

		if ( $is_storage ) {
			if ( '' !== $auth ) {
				return repoupdater_e2e_response( 400, '<Error>Only one auth mechanism allowed; Authorization header leaked</Error>' );
			}
			$file = $build . basename( $path );
			return is_readable( $file )
				? repoupdater_e2e_response( 200, (string) file_get_contents( $file ), array( 'content-type' => 'application/octet-stream' ), $args )
				: repoupdater_e2e_response( 404, 'missing fixture' );
		}

		// api.github.com/repos/repoupdater-e2e/<repo>/...
		$rest = explode( '/', substr( $path, strlen( $api_prefix ) ) );
		$repo = $rest[0];
		if ( in_array( $repo, REPOUPDATER_E2E_PRIVATE, true ) && 'Bearer ' . REPOUPDATER_E2E_TOKEN !== $auth ) {
			return repoupdater_e2e_response( 404, '{"message":"Not Found"}' );
		}

		if ( array( $repo ) === $rest ) {
			return repoupdater_e2e_response( 200, '{"full_name":"repoupdater-e2e/' . $repo . '","private":' . ( in_array( $repo, REPOUPDATER_E2E_PRIVATE, true ) ? 'true' : 'false' ) . '}' );
		}

		if ( array( $repo, 'readme' ) === $rest ) {
			return repoupdater_e2e_response( 200, "# E2E README\n\nThis plugin is **only for tests**.\n\n<script>alert('xss')</script>\n" );
		}

		if ( array( $repo, 'releases' ) === $rest ) {
			$json = (string) file_get_contents( $build . $repo . '-releases.json' );
			return repoupdater_e2e_response( 200, $json, array( 'etag' => '"' . md5( $json ) . '"' ) );
		}

		if ( 4 === count( $rest ) && 'releases' === $rest[1] && 'assets' === $rest[2] ) {
			if ( 'application/octet-stream' !== ( $headers['accept'] ?? '' ) ) {
				return repoupdater_e2e_response( 200, '{"id":' . (int) $rest[3] . ',"note":"asset metadata, not the file"}' );
			}
			$signed = 'https://objects.githubusercontent.com/e2e/' . rawurlencode( $repo ) . '/asset-' . (int) $rest[3] . '?X-Amz-Signature=e2e';
			return repoupdater_e2e_response( 302, '', array( 'location' => $signed ) );
		}

		return repoupdater_e2e_response( 404, '{"message":"Not Found"}' );
	},
	10,
	3
);
