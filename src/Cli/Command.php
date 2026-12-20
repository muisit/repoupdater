<?php
/**
 * WP-CLI: wp repoupdater.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Cli;

use RepoUpdater\GitHub\GitHubProvider;
use RepoUpdater\Package\Package;
use RepoUpdater\Package\PackageRegistry;
use RepoUpdater\Updater\ManualCheck;
use RepoUpdater\Updater\PackageStatus;

/**
 * Lists and checks plugins and themes that are updated from GitHub.
 *
 * To install updates, use "wp plugin update" and "wp theme update".
 */
final class Command {

	private const FIELDS = array( 'slug', 'type', 'repo', 'installed', 'latest', 'channel', 'checked', 'status', 'error' );

	/**
	 * Constructor.
	 *
	 * @param PackageRegistry $registry Managed packages.
	 * @param GitHubProvider  $provider GitHub source.
	 * @param ManualCheck     $checker  Checks packages.
	 */
	public function __construct(
		private readonly PackageRegistry $registry,
		private readonly GitHubProvider $provider,
		private readonly ManualCheck $checker
	) {
	}

	/**
	 * Lists the managed plugins and themes with the result of their last check. Does not call GitHub.
	 *
	 * ## OPTIONS
	 *
	 * [--fields=<fields>]
	 * : Comma-separated fields to show: slug, type, repo, installed, latest, channel, checked, status, error.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp repoupdater list
	 *     wp repoupdater list --fields=slug,installed,latest --format=json
	 *
	 * @subcommand list
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function list_( array $args, array $assoc_args ): void {
		unset( $args );
		$rows = array();
		foreach ( $this->registry->all() as $package ) {
			$rows[] = self::row( $package, $this->provider->package_status( $package ) );
		}
		self::print_rows( $rows, $assoc_args );
	}

	/**
	 * Checks GitHub for new releases and refreshes WordPress' list of available updates.
	 *
	 * Exits with an error when a check failed.
	 *
	 * ## OPTIONS
	 *
	 * [<slug>]
	 * : Folder name of the plugin or theme. Default: all managed plugins and themes.
	 *
	 * [--force]
	 * : Ask GitHub even when the cached release data is still fresh.
	 *
	 * [--fields=<fields>]
	 * : Comma-separated fields to show: slug, type, repo, installed, latest, channel, checked, status, error.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp repoupdater check
	 *     wp repoupdater check my-plugin --force
	 *
	 * @param array<int, string>         $args       Positional arguments.
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	public function check( array $args, array $assoc_args ): void {
		$packages = array_values( $this->registry->all() );
		if ( isset( $args[0] ) ) {
			$slug     = $args[0];
			$packages = array_values( array_filter( $packages, static fn( Package $package ): bool => $package->slug === $slug ) );
			if ( array() === $packages ) {
				\WP_CLI::error( sprintf( 'No managed plugin or theme "%s"; see "wp repoupdater list".', $slug ) );
			}
		}

		$results = $this->checker->run( $packages, ! empty( $assoc_args['force'] ) );
		$rows    = array();
		$failed  = 0;
		foreach ( $packages as $package ) {
			$status  = $results[ $package->key() ];
			$failed += PackageStatus::ERROR === $status->state ? 1 : 0;
			$rows[]  = self::row( $package, $status );
		}
		self::print_rows( $rows, $assoc_args );

		if ( $failed > 0 ) {
			\WP_CLI::error( sprintf( '%d of %d checks failed.', $failed, count( $packages ) ) );
		}
	}

	/**
	 * Output row for a package.
	 *
	 * @param Package       $package The package.
	 * @param PackageStatus $status  Its status.
	 * @return array<string, string>
	 */
	private static function row( Package $package, PackageStatus $status ): array {
		return array(
			'slug'      => $package->slug,
			'type'      => $package->type,
			'repo'      => $package->repo->full_name(),
			'installed' => $package->version,
			'latest'    => null === $status->latest ? '' : $status->latest->version,
			'channel'   => $package->channel,
			'checked'   => 0 === $status->checked_at ? '' : gmdate( 'Y-m-d\TH:i:s\Z', $status->checked_at ),
			'status'    => $status->state,
			'error'     => $status->error,
		);
	}

	/**
	 * Prints rows in the requested format.
	 *
	 * @param array<int, array<string, string>> $rows       Rows.
	 * @param array<string, string|bool>        $assoc_args Options: fields and format.
	 */
	private static function print_rows( array $rows, array $assoc_args ): void {
		$fields = isset( $assoc_args['fields'] ) ? array_map( 'trim', explode( ',', (string) $assoc_args['fields'] ) ) : self::FIELDS;
		$wrong  = array_diff( $fields, self::FIELDS );
		if ( array() !== $wrong ) {
			\WP_CLI::error( sprintf( 'Unknown field(s): %s.', implode( ', ', $wrong ) ) );
		}
		\WP_CLI\Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), $rows, $fields );
	}
}
