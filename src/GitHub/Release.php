<?php
/**
 * A GitHub release that can be installed.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\GitHub;

/**
 * Immutable release with the asset that will be installed.
 */
final class Release {

	/**
	 * Constructor.
	 *
	 * @param string     $version      Version derived from the tag ("1.2.3").
	 * @param string     $tag          Original tag name ("v1.2.3").
	 * @param bool       $prerelease   Whether GitHub marks it as pre-release.
	 * @param string     $html_url     Release page URL.
	 * @param string     $body         Release notes (Markdown).
	 * @param string     $published_at ISO-8601 publication date, may be empty.
	 * @param Asset      $asset        The zip asset to install.
	 * @param Asset|null $info     The info.json asset with metadata, if any.
	 * @param Asset|null $checksum The "<zip>.sha256" asset, if any.
	 */
	public function __construct(
		public readonly string $version,
		public readonly string $tag,
		public readonly bool $prerelease,
		public readonly string $html_url,
		public readonly string $body,
		public readonly string $published_at,
		public readonly Asset $asset,
		public readonly ?Asset $info = null,
		public readonly ?Asset $checksum = null
	) {
	}
}
