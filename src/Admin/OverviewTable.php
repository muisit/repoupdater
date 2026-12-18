<?php
/**
 * Table of managed plugins.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Admin;

use RepoUpdater\GitHub\GitHubProvider;
use RepoUpdater\Package\Package;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Lists managed plugins with their versions and check status. Reads the cache only; never calls GitHub.
 */
class OverviewTable extends \WP_List_Table {

	/**
	 * Constructor.
	 *
	 * @param array<string, Package> $packages Managed packages.
	 * @param GitHubProvider         $provider GitHub source (cache reads only).
	 */
	public function __construct(
		private readonly array $packages,
		private readonly GitHubProvider $provider
	) {
		parent::__construct(
			array(
				'singular' => 'repoupdater-package',
				'plural'   => 'repoupdater-packages',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Column definitions.
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'name'      => __( 'Name', 'repoupdater' ),
			'repo'      => __( 'Repository', 'repoupdater' ),
			'installed' => __( 'Installed', 'repoupdater' ),
			'latest'    => __( 'Latest release', 'repoupdater' ),
			'channel'   => __( 'Channel', 'repoupdater' ),
			'checked'   => __( 'Last check', 'repoupdater' ),
			'status'    => __( 'Status', 'repoupdater' ),
		);
	}

	/**
	 * Loads the rows.
	 */
	public function prepare_items(): void {
		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$this->items           = array_values( $this->packages );
	}

	/**
	 * Message when there are no managed plugins.
	 */
	public function no_items(): void {
		echo esc_html__( 'No plugins or themes have an Update URI that points to GitHub yet. Add "Update URI: https://github.com/owner/repo" to the header of a plugin\'s main file or a theme\'s style.css.', 'repoupdater' );
	}

	/**
	 * Plugin name with the "Check now" row action.
	 *
	 * @param Package $item Row.
	 */
	public function column_name( $item ): string {
		$check_url = wp_nonce_url(
			add_query_arg(
				array(
					'action'  => 'repoupdater_check',
					'package' => rawurlencode( $item->key() ),
				),
				admin_url( 'admin-post.php' )
			),
			'repoupdater_check'
		);
		$actions   = array(
			'check' => sprintf( '<a href="%s">%s</a>', esc_url( $check_url ), esc_html__( 'Check now', 'repoupdater' ) ),
		);
		$type      = $item->is_theme() ? __( 'Theme', 'repoupdater' ) : __( 'Plugin', 'repoupdater' );
		return sprintf( '<strong>%1$s</strong> <span class="repoupdater-type">%2$s</span>', esc_html( $item->name ), esc_html( $type ) ) . $this->row_actions( $actions );
	}

	/**
	 * Default column output.
	 *
	 * @param Package $item        Row.
	 * @param string  $column_name Column.
	 */
	public function column_default( $item, $column_name ): string {
		switch ( $column_name ) {
			case 'repo':
				return sprintf(
					'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
					esc_url( $item->repo->html_url() ),
					esc_html( $item->repo->full_name() )
				);
			case 'installed':
				return esc_html( $item->version );
			case 'latest':
				$release = $this->provider->cached_release( $item );
				return null === $release
					? '&mdash;'
					: sprintf( '<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>', esc_url( $release->html_url ), esc_html( $release->version ) );
			case 'channel':
				return Package::CHANNEL_BETA === $item->channel ? esc_html__( 'Beta', 'repoupdater' ) : esc_html__( 'Stable', 'repoupdater' );
			case 'checked':
				$status = $this->provider->status( $item->repo );
				if ( null === $status || 0 === $status['checked_at'] ) {
					return esc_html__( 'Never', 'repoupdater' );
				}
				return esc_html(
					sprintf(
						/* translators: %s: human readable time difference, e.g. "5 mins". */
						__( '%s ago', 'repoupdater' ),
						human_time_diff( $status['checked_at'] )
					)
				);
			case 'status':
				return $this->status( $item );
		}//end switch
		return '';
	}

	/**
	 * Status column.
	 *
	 * @param Package $item Row.
	 */
	private function status( Package $item ): string {
		$status = $this->provider->status( $item->repo );
		if ( null !== $status && '' !== $status['error'] ) {
			return sprintf( '<span class="repoupdater-status repoupdater-status--error">%s</span>', esc_html( $status['error'] ) );
		}
		if ( null === $status ) {
			return esc_html__( 'Not checked yet', 'repoupdater' );
		}
		$release = $this->provider->cached_release( $item );
		if ( null === $release ) {
			return sprintf( '<span class="repoupdater-status repoupdater-status--warning">%s</span>', esc_html__( 'No installable release (a release with a zip asset) found', 'repoupdater' ) );
		}
		if ( version_compare( $release->version, $item->version, '>' ) ) {
			return sprintf(
				'<span class="repoupdater-status repoupdater-status--update">%1$s</span> <a href="%2$s">%3$s</a>',
				esc_html__( 'Update available', 'repoupdater' ),
				esc_url( self_admin_url( 'update-core.php' ) ),
				esc_html__( 'Go to updates', 'repoupdater' )
			);
		}
		return sprintf( '<span class="repoupdater-status repoupdater-status--ok">%s</span>', esc_html__( 'Up to date', 'repoupdater' ) );
	}

	/**
	 * Hides the bulk actions/pagination bar above and below the table.
	 *
	 * @param string $which top or bottom.
	 */
	protected function display_tablenav( $which ): void {
		unset( $which );
	}
}
