<?php
/**
 * A GitHub repository reference parsed from an Update URI header.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Package;

/**
 * Immutable owner/repo pair on github.com.
 */
final class RepoUrl {

	/**
	 * GitHub owner names: alphanumerics and single hyphens, max 39 characters.
	 */
	private const OWNER_PATTERN = '[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})';

	/**
	 * GitHub repository names: alphanumerics, '.', '_' and '-', max 100 characters.
	 */
	private const REPO_PATTERN = '[A-Za-z0-9._-]{1,100}';

	/**
	 * Constructor.
	 *
	 * @param string $owner Repository owner (user or organisation).
	 * @param string $repo  Repository name.
	 */
	private function __construct(
		public readonly string $owner,
		public readonly string $repo
	) {
	}

	/**
	 * Parses an Update URI. Only https://github.com/<owner>/<repo> is accepted,
	 * optionally with a trailing slash or a .git suffix.
	 *
	 * @param string $uri The Update URI header value.
	 * @return self|null Null when the URI is not a GitHub repository URL.
	 */
	public static function parse( string $uri ): ?self {
		$pattern = '#^https://github\.com/(' . self::OWNER_PATTERN . ')/(' . self::REPO_PATTERN . ')/?$#';
		if ( 1 !== preg_match( $pattern, trim( $uri ), $matches ) ) {
			return null;
		}

		$repo = $matches[2];
		if ( str_ends_with( strtolower( $repo ), '.git' ) ) {
			$repo = substr( $repo, 0, -4 );
		}
		if ( '' === $repo || '.' === $repo || '..' === $repo ) {
			return null;
		}

		return new self( $matches[1], $repo );
	}

	/**
	 * Returns "owner/repo".
	 */
	public function full_name(): string {
		return $this->owner . '/' . $this->repo;
	}

	/**
	 * Returns the repository's web URL.
	 */
	public function html_url(): string {
		return 'https://github.com/' . $this->full_name();
	}

	/**
	 * Returns the REST API URL of the repository, optionally with a sub path.
	 *
	 * @param string $path Path below the repository, e.g. "releases".
	 */
	public function api_url( string $path = '' ): string {
		$url = 'https://api.github.com/repos/' . rawurlencode( $this->owner ) . '/' . rawurlencode( $this->repo );
		return '' === $path ? $url : $url . '/' . ltrim( $path, '/' );
	}

	/**
	 * Case-insensitive key, usable for caches.
	 */
	public function key(): string {
		return strtolower( $this->full_name() );
	}
}
