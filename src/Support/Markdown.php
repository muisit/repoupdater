<?php
/**
 * Markdown rendering for README files and release notes.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Support;

/**
 * Converts untrusted Markdown into safe HTML: Parsedown in safe mode, then wp_kses_post().
 */
final class Markdown {

	/**
	 * Renders Markdown to sanitized HTML.
	 *
	 * @param string $markdown Markdown from GitHub (untrusted).
	 */
	public static function to_html( string $markdown ): string {
		if ( '' === trim( $markdown ) ) {
			return '';
		}
		$parser = new \RepoUpdater_Vendor_Parsedown();
		$parser->setSafeMode( true );
		return wp_kses_post( (string) $parser->text( $markdown ) );
	}
}
