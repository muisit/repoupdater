<?php
/**
 * Fills the "View details" popups for managed plugins and themes.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Updater;

use RepoUpdater\GitHub\GitHubProvider;
use RepoUpdater\GitHub\ReleaseMetadata;
use RepoUpdater\Package\Package;
use RepoUpdater\Package\PackageRegistry;
use RepoUpdater\Support\Markdown;

/**
 * Answers plugins_api / themes_api for managed packages (so WordPress does not ask wordpress.org),
 * and renders the details page that theme update notices open in an iframe.
 */
class InfoProvider {

	public const DETAILS_ACTION = 'repoupdater_details';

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
		add_filter( 'themes_api', array( $this, 'filter_themes_api' ), 10, 3 );
		add_action( 'admin_post_' . self::DETAILS_ACTION, array( $this, 'render_details_page' ) );
	}

	/**
	 * Filter callback for plugins_api.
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
		$package = $this->find_plugin( $args->slug );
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
	 * Filter callback for themes_api.
	 *
	 * @param mixed $result Result from an earlier filter, or false.
	 * @param mixed $action API action.
	 * @param mixed $args   Request arguments; ->slug is the theme folder.
	 * @return mixed Theme information object, or $result unchanged.
	 */
	public function filter_themes_api( $result, $action, $args ) {
		if ( false !== $result || 'theme_information' !== $action || ! is_object( $args ) || ! isset( $args->slug ) || ! is_string( $args->slug ) ) {
			return $result;
		}
		$package = $this->registry->theme( $args->slug );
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
	 * Builds the information object WordPress expects from plugins_api / themes_api.
	 *
	 * @param Package $package The package.
	 */
	public function information( Package $package ): \stdClass {
		$releases = $this->provider->recent_releases( $package );
		$latest   = $releases[0] ?? null;
		$metadata = null !== $latest && version_compare( $latest->version, $package->version, '>' )
			? $this->provider->metadata( $package, $latest )
			: new ReleaseMetadata();

		$info                = new \stdClass();
		$info->name          = $package->name;
		$info->slug          = $package->slug;
		$info->version       = null !== $latest ? $latest->version : $package->version;
		$info->homepage      = $package->repo->html_url();
		$info->author        = '<a href="' . esc_url( 'https://github.com/' . $package->repo->owner ) . '">' . esc_html( $package->repo->owner ) . '</a>';
		$info->requires      = '' !== $metadata->requires ? $metadata->requires : $package->requires;
		$info->tested        = '' !== $metadata->tested ? $metadata->tested : $package->tested;
		$info->requires_php  = '' !== $metadata->requires_php ? $metadata->requires_php : $package->requires_php;
		$info->last_updated  = null !== $latest ? $latest->published_at : '';
		$info->download_link = null !== $latest ? $this->provider->package_url( $package, $latest ) : '';
		$info->external      = true;
		$info->banners       = array();
		$info->sections      = $this->sections( $package, $releases );
		return $info;
	}

	/**
	 * Description (README) and changelog (release notes) as sanitized HTML.
	 *
	 * @param Package                                 $package  The package.
	 * @param array<int, \RepoUpdater\GitHub\Release> $releases Releases, newest first.
	 * @return array<string, string>
	 */
	public function sections( Package $package, array $releases ): array {
		$readme      = Markdown::to_html( $this->provider->readme( $package->repo ) );
		$description = '' !== $readme
			? $readme
			: '<p>' . sprintf(
				/* translators: %s: link to the GitHub repository. */
				esc_html__( 'See the repository on GitHub: %s', 'repoupdater' ),
				'<a href="' . esc_url( $package->repo->html_url() ) . '">' . esc_html( $package->repo->full_name() ) . '</a>'
			) . '</p>';

		$changelog = '';
		foreach ( $releases as $release ) {
			$date       = '' !== $release->published_at ? gmdate( 'Y-m-d', (int) strtotime( $release->published_at ) ) : '';
			$changelog .= '<h4>' . esc_html( $release->version ) . ( '' !== $date ? ' &ndash; ' . esc_html( $date ) : '' ) . '</h4>';
			$changelog .= Markdown::to_html( $release->body );
		}

		return array_filter(
			array(
				'description' => $description,
				'changelog'   => $changelog,
			)
		);
	}

	/**
	 * Renders the details page (admin-post.php?action=repoupdater_details&package=theme:x) for the update iframe.
	 */
	public function render_details_page(): void {
		if ( ! current_user_can( 'update_plugins' ) && ! current_user_can( 'update_themes' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to view this.', 'repoupdater' ), 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page.
		$key     = isset( $_GET['package'] ) ? rawurldecode( sanitize_text_field( wp_unslash( $_GET['package'] ) ) ) : '';
		$package = $this->registry->get( $key );
		if ( null === $package ) {
			wp_die( esc_html__( 'This plugin or theme is not managed by RepoUpdater.', 'repoupdater' ), 404 );
		}

		$info = $this->information( $package );

		// admin-post.php sets up no admin screen; iframe_header() needs one (and $hook_suffix for the body class).
		$GLOBALS['hook_suffix'] = 'repoupdater-details'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Not set on admin-post.php.
		set_current_screen( 'repoupdater-details' );
		iframe_header( $package->name );
		echo '<div class="wrap repoupdater-details" style="padding: 0 20px 20px;">';
		printf(
			'<h1>%1$s <small>%2$s</small></h1>',
			esc_html( $package->name ),
			esc_html( $info->version )
		);
		printf(
			'<p><a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a></p>',
			esc_url( $package->repo->html_url() ),
			esc_html( $package->repo->full_name() )
		);
		$titles = array(
			'changelog'   => __( 'Changelog', 'repoupdater' ),
			'description' => __( 'Description', 'repoupdater' ),
		);
		foreach ( $titles as $section => $title ) {
			if ( isset( $info->sections[ $section ] ) ) {
				echo '<h2>' . esc_html( $title ) . '</h2>';
				echo wp_kses_post( $info->sections[ $section ] );
			}
		}
		echo '</div>';
		iframe_footer();
		exit;
	}

	/**
	 * Finds a managed plugin by folder slug.
	 *
	 * @param string $slug Plugin folder.
	 */
	private function find_plugin( string $slug ): ?Package {
		foreach ( $this->registry->plugins() as $package ) {
			if ( $package->slug === $slug ) {
				return $package;
			}
		}
		return null;
	}
}
