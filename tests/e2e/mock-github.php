<?php
/**
 * Plugin Name: RepoUpdater E2E GitHub mock
 * Description: Test-only must-use plugin. Answers GitHub requests for the fictional repository repoupdater-e2e/ru-test-plugin with local fixtures; all other requests pass through.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test fixture, runs inside wp-env only.

add_filter(
	'pre_http_request',
	static function ( $response, $args, $url ) {
		$api      = 'https://api.github.com/repos/repoupdater-e2e/ru-test-plugin/releases';
		$download = 'https://github.com/repoupdater-e2e/ru-test-plugin/releases/download/';
		$build    = WP_CONTENT_DIR . '/repoupdater-e2e/build/';

		if ( str_starts_with( $url, $api ) ) {
			$releases = file_get_contents( $build . 'releases.json' );
			return array(
				'headers'  => array( 'etag' => '"e2e-' . md5( (string) $releases ) . '"' ),
				'body'     => (string) $releases,
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		}

		if ( str_starts_with( $url, $download ) ) {
			$file = $build . basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
			if ( ! is_readable( $file ) ) {
				return new WP_Error( 'e2e_missing', 'E2E fixture missing: ' . $file );
			}
			if ( ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ) {
				copy( $file, $args['filename'] );
				$body = '';
			} else {
				$body = (string) file_get_contents( $file );
			}
			return array(
				'headers'  => array( 'content-type' => 'application/zip' ),
				'body'     => $body,
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => $args['filename'] ?? null,
			);
		}

		return $response;
	},
	10,
	3
);
