<?php
/**
 * Plugin bootstrap.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater;

use RepoUpdater\Admin\ListBadges;
use RepoUpdater\Admin\Notices;
use RepoUpdater\Admin\SettingsPage;
use RepoUpdater\Cli\Command;
use RepoUpdater\Cli\TokenCommand;
use RepoUpdater\Filesystem\WpFilesystem;
use RepoUpdater\GitHub\GitHubProvider;
use RepoUpdater\GitHub\ReleaseSelector;
use RepoUpdater\Http\Client;
use RepoUpdater\Package\PackageRegistry;
use RepoUpdater\Storage\Log;
use RepoUpdater\Storage\ReleaseCache;
use RepoUpdater\Storage\Settings;
use RepoUpdater\Storage\TokenVault;
use RepoUpdater\Updater\Downloader;
use RepoUpdater\Updater\InfoProvider;
use RepoUpdater\Updater\ManualCheck;
use RepoUpdater\Updater\SourceFixer;
use RepoUpdater\Updater\UpdateChecker;
use RepoUpdater\Updater\UpdateListener;

/**
 * Central entry point: registers all hooks.
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Whether boot() already ran.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * GitHub token store.
	 *
	 * @var TokenVault|null
	 */
	private ?TokenVault $tokens = null;

	/**
	 * Returns the shared instance.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Registers the plugin's hooks. Safe to call more than once.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		add_action( 'init', array( $this, 'load_textdomain' ) );

		$settings = new Settings();
		$log      = new Log( $settings );
		$client   = new Client();
		$registry = new PackageRegistry();
		$provider = new GitHubProvider( $client, new ReleaseCache(), new ReleaseSelector(), $this->tokens(), $log );
		$checker  = new ManualCheck( $provider );

		// The configured TTL is the default; later filters can still change it.
		add_filter( 'repoupdater/cache_ttl', array( $settings, 'cache_ttl' ), 5, 0 );
		add_filter( 'extra_plugin_headers', array( $registry, 'add_extra_headers' ) );
		add_filter( 'extra_theme_headers', array( $registry, 'add_extra_headers' ) );

		( new UpdateChecker( $registry, $provider ) )->register();
		( new InfoProvider( $registry, $provider ) )->register();
		( new Downloader( $registry, $provider, $client, null, $log ) )->register();
		( new SourceFixer( $registry, new WpFilesystem(), $log ) )->register();
		( new UpdateListener( $registry, $log ) )->register();

		if ( is_admin() ) {
			( new SettingsPage( $registry, $provider, $this->tokens(), $log, new Notices(), $checker ) )->register();
			( new ListBadges( $registry ) )->register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'repoupdater', new Command( $registry, $provider, $checker ) );
			\WP_CLI::add_command( 'repoupdater token', new TokenCommand( $this->tokens(), $provider, $log ) );
		}

		if ( is_multisite() ) {
			add_action( 'admin_notices', array( $this, 'render_multisite_notice' ) );
			add_action( 'network_admin_notices', array( $this, 'render_multisite_notice' ) );
		}
	}

	/**
	 * Returns the token store.
	 */
	public function tokens(): TokenVault {
		if ( null === $this->tokens ) {
			$this->tokens = new TokenVault();
		}
		return $this->tokens;
	}

	/**
	 * Loads translations from the plugin's languages folder.
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain( 'repoupdater', false, dirname( plugin_basename( REPOUPDATER_FILE ) ) . '/languages' );
	}

	/**
	 * Warns administrators that multisite is not supported.
	 */
	public function render_multisite_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>'
			. esc_html__( 'RepoUpdater does not support WordPress multisite. It may not work as expected on this installation.', 'repoupdater' )
			. '</p></div>';
	}

	/**
	 * Resets the singleton. Only for tests.
	 *
	 * @internal
	 */
	public static function reset_for_tests(): void {
		self::$instance = null;
	}
}
