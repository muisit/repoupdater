<?php
/**
 * Fills the "View details" popup for managed plugins.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Updater;

use RepoUpdater\GitHub\GitHubProvider;
use RepoUpdater\Package\Package;
use RepoUpdater\Package\PackageRegistry;
use RepoUpdater\Support\Markdown;

/**
 * Answers plugins_api( 'plugin_information' ) for managed plugins, so WordPress does not ask wordpress.org.
 */
class InfoProvider {

	/**
	 * Constructor.
	 *
	 * @param PackageRegistry $registry Managed packages.
	 * @param GitHubProvider  $provider GitHub source.
	 */
	public function __construct(
		private readonly PackageRegistry $registry,
		private readonly GitHubProvider $provider
	) {
	}

	/**
	 * Registers the hooks.
	 */
	public function register(): void {
		add_filter( 'plugins_api', array( $this, 'filter_plugins_api' ), 10, 3 );
	}

	/**
	 * Filter callback.
	 *
	 * @param mixed $result Result from an earlier filter, or false.
	 * @param mixed $action API action.
	 * @param mixed $args   Request arguments; ->slug is the plugin folder.
	 * @return mixed Plugin information object, or $result unchanged.
	 */
	public function filter_plugins_api( $result, $action, $args ) {
		if ( false !== $result || 'plugin_information' !== $action || ! is_object( $args ) || ! isset( $args->slug ) || ! is_string( $args->slug ) ) {
			return $result;
		}

		$package = $this->find( $args->slug );
		if ( null === $package ) {
			return $result;
		}

		try {
			return $this->information( $package );
		} catch ( \Throwable $e ) {
			return $result;
		}
	}

	/**
	 * Builds the plugin information object.
	 *
	 * @param Package $package The package.
	 */
	public function information( Package $package ): \stdClass {
		$releases = $this->provider->recent_releases( $package );
		$latest   = $releases[0] ?? null;
		$repo_url = $package->repo->html_url();

		$readme      = Markdown::to_html( $this->provider->readme( $package->repo ) );
		$description = '' !== $readme
			? $readme
			: '<p>' . sprintf(
				/* translators: %s: link to the GitHub repository. */
				esc_html__( 'See the repository on GitHub: %s', 'repoupdater' ),
				'<a href="' . esc_url( $repo_url ) . '">' . esc_html( $package->repo->full_name() ) . '</a>'
			) . '</p>';

		$changelog = '';
		foreach ( $releases as $release ) {
			$date       = '' !== $release->published_at ? gmdate( 'Y-m-d', (int) strtotime( $release->published_at ) ) : '';
			$changelog .= '<h4>' . esc_html( $release->version ) . ( '' !== $date ? ' &ndash; ' . esc_html( $date ) : '' ) . '</h4>';
			$changelog .= Markdown::to_html( $release->body );
		}

		$info                = new \stdClass();
		$info->name          = $package->name;
		$info->slug          = $package->slug;
		$info->version       = null !== $latest ? $latest->version : $package->version;
		$info->homepage      = $repo_url;
		$info->author        = '<a href="' . esc_url( 'https://github.com/' . $package->repo->owner ) . '">' . esc_html( $package->repo->owner ) . '</a>';
		$info->requires      = $package->requires;
		$info->tested        = $package->tested;
		$info->requires_php  = $package->requires_php;
		$info->last_updated  = null !== $latest ? $latest->published_at : '';
		$info->download_link = null !== $latest ? $this->provider->package_url( $package, $latest ) : '';
		$info->external      = true;
		$info->banners       = array();
		$info->sections      = array_filter(
			array(
				'description' => $description,
				'changelog'   => $changelog,
			)
		);
		return $info;
	}

	/**
	 * Finds a managed plugin by folder slug.
	 *
	 * @param string $slug Plugin folder.
	 */
	private function find( string $slug ): ?Package {
		foreach ( $this->registry->plugins() as $package ) {
			if ( $package->slug === $slug ) {
				return $package;
			}
		}
		return null;
	}
}
