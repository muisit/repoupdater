<?php
/**
 * Keeps the version numbers in repoupdater.php equal.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * The Version header is what WordPress reads, REPOUPDATER_VERSION is what the code uses.
 */
#[CoversNothing]
final class VersionTest extends TestCase {

	public function test_header_and_constant_are_equal(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/repoupdater.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		preg_match( '/^ \* Version:\s+(\S+)$/m', $source, $header );
		preg_match( "/REPOUPDATER_VERSION', '([^']+)'/", $source, $constant );

		$this->assertNotEmpty( $header );
		$this->assertSame( $header[1], $constant[1] ?? null );
	}
}
