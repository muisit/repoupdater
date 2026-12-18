<?php
/**
 * Runs Strauss (https://github.com/BrianHenryIE/strauss) to prefix bundled dependencies,
 * so RepoUpdater's copy of Parsedown cannot clash with another plugin's copy.
 *
 * Downloads a pinned strauss.phar once into .tools/ and verifies its SHA-256.
 * Called from the Composer scripts in composer.json.
 *
 * @package RepoUpdater
 */

// phpcs:disable -- Build tool, runs outside WordPress.

const STRAUSS_VERSION = '0.32.0';
const STRAUSS_SHA256  = '9315eda6276c0dc1bf4f485109762346e240c52ca874fde600876d132a061a93';

$root = dirname( __DIR__ );
$phar = $root . '/.tools/strauss-' . STRAUSS_VERSION . '.phar';

if ( ! is_file( $phar ) || hash_file( 'sha256', $phar ) !== STRAUSS_SHA256 ) {
	@mkdir( dirname( $phar ), 0777, true );
	$url = 'https://github.com/BrianHenryIE/strauss/releases/download/' . STRAUSS_VERSION . '/strauss.phar';
	fwrite( STDERR, "Downloading Strauss " . STRAUSS_VERSION . "...\n" );
	$data = @file_get_contents( $url );
	if ( false === $data ) {
		fwrite( STDERR, "Could not download $url\n" );
		exit( 1 );
	}
	if ( hash( 'sha256', $data ) !== STRAUSS_SHA256 ) {
		fwrite( STDERR, "Checksum mismatch for strauss.phar; refusing to run it.\n" );
		exit( 1 );
	}
	file_put_contents( $phar, $data );
}

passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $phar ) . ' --no-interaction', $code );
exit( $code );
