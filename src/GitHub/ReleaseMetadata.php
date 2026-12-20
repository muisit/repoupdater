<?php
/**
 * Optional metadata of a release, from its info.json asset.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\GitHub;

/**
 * Immutable contents of info.json. Empty strings mean "not specified".
 */
final class ReleaseMetadata {

	/**
	 * Constructor.
	 *
	 * @param string $requires     Minimum WordPress version.
	 * @param string $requires_php Minimum PHP version.
	 * @param string $tested       Tested up to WordPress version.
	 * @param string $sha256       Expected SHA-256 of the zip, as written in the file (not validated).
	 */
	public function __construct(
		public readonly string $requires = '',
		public readonly string $requires_php = '',
		public readonly string $tested = '',
		public readonly string $sha256 = ''
	) {
	}

	/**
	 * Parses info.json. Unknown keys and values that are not versions are ignored.
	 *
	 * @param string $json File contents.
	 * @return self|null Null when the file is not a JSON object.
	 */
	public static function from_json( string $json ): ?self {
		// Some editors save JSON with a byte order mark, which json_decode() rejects.
		$data = json_decode( str_starts_with( $json, "\xEF\xBB\xBF" ) ? substr( $json, 3 ) : $json, true );
		if ( ! is_array( $data ) || ( array() !== $data && array_is_list( $data ) ) ) {
			return null;
		}
		$sha256 = $data['sha256'] ?? '';
		return new self(
			self::version( $data, 'requires' ),
			self::version( $data, 'requires_php' ),
			self::version( $data, 'tested' ),
			// Keep malformed values: a checksum that cannot match must block the installation, not be skipped.
			is_string( $sha256 ) ? strtolower( trim( $sha256 ) ) : 'invalid'
		);
	}

	/**
	 * Reads a version such as "6.1" or "8.1.0"; empty when missing or malformed.
	 *
	 * @param array<mixed> $data Decoded file.
	 * @param string       $key  Key.
	 */
	private static function version( array $data, string $key ): string {
		$value = $data[ $key ] ?? '';
		$value = is_string( $value ) ? trim( $value ) : '';
		return 1 === preg_match( '/^\d+(?:\.\d+)*(?:-[0-9A-Za-z.]+)?$/', $value ) ? $value : '';
	}
}
