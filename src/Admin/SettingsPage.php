<?php
/**
 * Settings → RepoUpdater.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Admin;

use RepoUpdater\GitHub\GitHubProvider;
use RepoUpdater\Http\HttpException;
use RepoUpdater\Package\Package;
use RepoUpdater\Package\PackageRegistry;
use RepoUpdater\Package\RepoUrl;
use RepoUpdater\Storage\Log;
use RepoUpdater\Storage\Settings;
use RepoUpdater\Storage\TokenVault;

/**
 * The admin page: Overview, Tokens, Settings and Log tabs, plus the form handlers (admin-post.php).
 */
class SettingsPage {

	public const SLUG = 'repoupdater';

	public const CAPABILITY = 'manage_options';

	private const TABS = array( 'overview', 'tokens', 'settings', 'log' );

	/**
	 * Constructor.
	 *
	 * @param PackageRegistry $registry Managed packages.
	 * @param GitHubProvider  $provider GitHub source.
	 * @param TokenVault      $tokens   Token store.
	 * @param Log             $log      Activity log.
	 * @param Notices         $notices  Notices across redirects.
	 */
	public function __construct(
		private readonly PackageRegistry $registry,
		private readonly GitHubProvider $provider,
		private readonly TokenVault $tokens,
		private readonly Log $log,
		private readonly Notices $notices
	) {
	}

	/**
	 * Registers the hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( REPOUPDATER_FILE ), array( $this, 'add_action_link' ) );

		add_action( 'admin_post_repoupdater_check', array( $this, 'handle_check' ) );
		add_action( 'admin_post_repoupdater_check_all', array( $this, 'handle_check_all' ) );
		add_action( 'admin_post_repoupdater_save_token', array( $this, 'handle_save_token' ) );
		add_action( 'admin_post_repoupdater_delete_token', array( $this, 'handle_delete_token' ) );
		add_action( 'admin_post_repoupdater_test_token', array( $this, 'handle_test_token' ) );
		add_action( 'admin_post_repoupdater_clear_log', array( $this, 'handle_clear_log' ) );
	}

	/**
	 * Adds the page under Settings.
	 */
	public function add_menu(): void {
		add_options_page(
			__( 'RepoUpdater', 'repoupdater' ),
			__( 'RepoUpdater', 'repoupdater' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Adds a "Settings" link on the plugins screen.
	 *
	 * @param mixed $links Action links.
	 * @return mixed
	 */
	public function add_action_link( $links ) {
		if ( ! is_array( $links ) ) {
			return $links;
		}
		array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( self::url() ), esc_html__( 'Settings', 'repoupdater' ) ) );
		return $links;
	}

	/**
	 * Registers the Settings tab with the Settings API.
	 */
	public function register_settings(): void {
		register_setting(
			self::SLUG,
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( Settings::class, 'sanitize' ),
				'default'           => Settings::sanitize( array() ),
				'show_in_rest'      => false,
			)
		);

		add_settings_section( 'repoupdater_general', '', '__return_false', self::SLUG );

		add_settings_field(
			'repoupdater_cache_ttl_hours',
			__( 'Check GitHub every', 'repoupdater' ),
			array( $this, 'render_ttl_field' ),
			self::SLUG,
			'repoupdater_general',
			array( 'label_for' => 'repoupdater_cache_ttl_hours' )
		);
		add_settings_field(
			'repoupdater_debug_log',
			__( 'Debug log', 'repoupdater' ),
			array( $this, 'render_debug_field' ),
			self::SLUG,
			'repoupdater_general',
			array( 'label_for' => 'repoupdater_debug_log' )
		);
	}

	/**
	 * URL of the page, optionally on a tab.
	 *
	 * @param string $tab Tab.
	 */
	public static function url( string $tab = 'overview' ): string {
		return add_query_arg(
			array(
				'page' => self::SLUG,
				'tab'  => $tab,
			),
			admin_url( 'options-general.php' )
		);
	}

	/**
	 * Renders the page.
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Tab selection only.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		$tab = in_array( $tab, self::TABS, true ) ? $tab : 'overview';

		$labels = array(
			'overview' => __( 'Overview', 'repoupdater' ),
			'tokens'   => __( 'Tokens', 'repoupdater' ),
			'settings' => __( 'Settings', 'repoupdater' ),
			'log'      => __( 'Log', 'repoupdater' ),
		);

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'RepoUpdater', 'repoupdater' ) . '</h1>';
		$this->notices->render();

		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'RepoUpdater sections', 'repoupdater' ) . '">';
		foreach ( $labels as $key => $label ) {
			printf(
				'<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>',
				esc_url( self::url( $key ) ),
				$key === $tab ? ' nav-tab-active' : '',
				$key === $tab ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';

		switch ( $tab ) {
			case 'tokens':
				$this->render_tokens();
				break;
			case 'settings':
				$this->render_settings();
				break;
			case 'log':
				$this->render_log();
				break;
			default:
				$this->render_overview();
		}

		echo '</div>';
		$this->render_styles();
	}

	/**
	 * Overview tab.
	 */
	private function render_overview(): void {
		echo '<p>' . esc_html__( 'Plugins and themes whose Update URI points to a GitHub repository. WordPress offers their updates on the normal Updates screen.', 'repoupdater' ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="repoupdater-actions">';
		echo '<input type="hidden" name="action" value="repoupdater_check_all">';
		wp_nonce_field( 'repoupdater_check_all' );
		submit_button( __( 'Check all now', 'repoupdater' ), 'secondary', 'submit', false );
		echo '</form>';

		$table = new OverviewTable( $this->registry->all(), $this->provider );
		$table->prepare_items();
		$table->display();
	}

	/**
	 * Tokens tab.
	 */
	private function render_tokens(): void {
		$packages = $this->registry->all();
		$constant = $this->tokens->constant_scopes();
		$scopes   = array_values( array_unique( array_merge( $constant, $this->tokens->database_scopes() ) ) );
		sort( $scopes );

		echo '<h2>' . esc_html__( 'Stored tokens', 'repoupdater' ) . '</h2>';
		echo '<p>' . esc_html__( 'A token is needed for private repositories, and raises GitHub\'s limit from 60 to 5,000 requests per hour. Use a fine-grained personal access token with read-only access to "Contents". The most specific token wins: repository, then owner, then all of github.com.', 'repoupdater' ) . '</p>';

		echo '<table class="widefat striped"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Applies to', 'repoupdater' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Stored in', 'repoupdater' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Actions', 'repoupdater' ) . '</th>';
		echo '</tr></thead><tbody>';
		if ( array() === $scopes ) {
			echo '<tr><td colspan="3">' . esc_html__( 'No tokens yet. Public repositories work without one.', 'repoupdater' ) . '</td></tr>';
		}
		foreach ( $scopes as $scope ) {
			$in_config = in_array( $scope, $constant, true );
			$actions   = $this->action_link( 'repoupdater_test_token', array( 'scope' => $scope ), __( 'Test', 'repoupdater' ) );
			if ( ! $in_config ) {
				$actions .= ' | ' . $this->action_link( 'repoupdater_delete_token', array( 'scope' => $scope ), __( 'Delete', 'repoupdater' ), 'repoupdater-delete' );
			}
			printf(
				'<tr><td>%1$s</td><td>%2$s</td><td>%3$s</td></tr>',
				esc_html( self::scope_label( $scope ) ),
				$in_config ? esc_html__( 'wp-config.php (edit it there)', 'repoupdater' ) : esc_html__( 'Database, encrypted', 'repoupdater' ),
				$actions // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts in action_link().
			);
		}
		echo '</tbody></table>';

		$this->render_token_form( $packages );

		if ( array() !== $packages ) {
			echo '<h2>' . esc_html__( 'Which token each repository uses', 'repoupdater' ) . '</h2>';
			echo '<table class="widefat striped"><thead><tr>';
			echo '<th scope="col">' . esc_html__( 'Repository', 'repoupdater' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'Token', 'repoupdater' ) . '</th>';
			echo '</tr></thead><tbody>';
			$seen = array();
			foreach ( $packages as $package ) {
				if ( isset( $seen[ $package->repo->key() ] ) ) {
					continue;
				}
				$seen[ $package->repo->key() ] = true;
				$scope                         = $this->tokens->scope_for( $package->repo );
				printf(
					'<tr><td>%1$s</td><td>%2$s</td></tr>',
					esc_html( $package->repo->full_name() ),
					null === $scope ? esc_html__( 'None (public access)', 'repoupdater' ) : esc_html( self::scope_label( $scope ) )
				);
			}
			echo '</tbody></table>';
		}//end if

		echo '<h2>' . esc_html__( 'Tokens in wp-config.php', 'repoupdater' ) . '</h2>';
		echo '<p>' . esc_html__( 'Instead of storing tokens here, you can define them in wp-config.php. Those take precedence over a database token for the same scope:', 'repoupdater' ) . '</p>';
		echo '<pre class="repoupdater-code">' . esc_html( "define( 'REPOUPDATER_GITHUB_TOKEN', 'github_pat_...' );\ndefine( 'REPOUPDATER_TOKENS', array(\n\t'owner'      => 'github_pat_...',\n\t'owner/repo' => 'github_pat_...',\n) );" ) . '</pre>';
	}

	/**
	 * The "Add or replace a token" form.
	 *
	 * @param array<string, Package> $packages Managed packages, for scope suggestions.
	 */
	private function render_token_form( array $packages ): void {
		$suggestions = array();
		foreach ( $packages as $package ) {
			$suggestions[] = $package->repo->full_name();
			$suggestions[] = $package->repo->owner;
		}
		$suggestions = array_values( array_unique( $suggestions ) );
		?>
		<h2><?php esc_html_e( 'Add or replace a token', 'repoupdater' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" autocomplete="off">
			<input type="hidden" name="action" value="repoupdater_save_token">
			<?php wp_nonce_field( 'repoupdater_save_token' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="repoupdater_scope"><?php esc_html_e( 'Applies to', 'repoupdater' ); ?></label></th>
					<td>
						<input type="text" id="repoupdater_scope" name="scope" class="regular-text" list="repoupdater_scopes" placeholder="owner/repo" aria-describedby="repoupdater_scope_help">
						<datalist id="repoupdater_scopes">
							<?php foreach ( $suggestions as $suggestion ) : ?>
								<option value="<?php echo esc_attr( $suggestion ); ?>"></option>
							<?php endforeach; ?>
						</datalist>
						<p class="description" id="repoupdater_scope_help"><?php esc_html_e( '"owner/repo" for one repository, "owner" for all repositories of a user or organisation, or leave empty for all of github.com.', 'repoupdater' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="repoupdater_token"><?php esc_html_e( 'Token', 'repoupdater' ); ?></label></th>
					<td>
						<input type="password" id="repoupdater_token" name="token" class="regular-text" required autocomplete="new-password" spellcheck="false">
						<p class="description"><?php esc_html_e( 'Stored encrypted. It is never shown again.', 'repoupdater' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Check', 'repoupdater' ); ?></th>
					<td>
						<label><input type="checkbox" name="test" value="1" checked> <?php esc_html_e( 'Test the token with GitHub before saving', 'repoupdater' ); ?></label>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Save token', 'repoupdater' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Settings tab.
	 */
	private function render_settings(): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'options.php' ) ) . '">';
		settings_fields( self::SLUG );
		do_settings_sections( self::SLUG );
		submit_button();
		echo '</form>';
	}

	/**
	 * The cache TTL field.
	 */
	public function render_ttl_field(): void {
		$settings = Settings::sanitize( get_option( Settings::OPTION, array() ) );
		printf(
			'<input type="number" id="repoupdater_cache_ttl_hours" name="%1$s[cache_ttl_hours]" value="%2$d" min="%3$d" max="%4$d" step="1" class="small-text" aria-describedby="repoupdater_ttl_help"> %5$s',
			esc_attr( Settings::OPTION ),
			(int) $settings['cache_ttl_hours'],
			(int) Settings::MIN_TTL_HOURS,
			(int) Settings::MAX_TTL_HOURS,
			esc_html__( 'hours', 'repoupdater' )
		);
		echo '<p class="description" id="repoupdater_ttl_help">' . esc_html__( 'How long release information from GitHub is reused before asking again. "Check now" and "Check again" on the Updates screen always ask GitHub.', 'repoupdater' ) . '</p>';
	}

	/**
	 * The debug log field.
	 */
	public function render_debug_field(): void {
		$settings = Settings::sanitize( get_option( Settings::OPTION, array() ) );
		printf(
			'<label><input type="checkbox" id="repoupdater_debug_log" name="%1$s[debug_log]" value="1"%2$s> %3$s</label>',
			esc_attr( Settings::OPTION ),
			checked( $settings['debug_log'], true, false ),
			esc_html__( 'Also log unchanged checks and successful downloads', 'repoupdater' )
		);
	}

	/**
	 * Log tab.
	 */
	private function render_log(): void {
		$entries = $this->log->entries();
		echo '<p>' . esc_html( sprintf( /* translators: %d: number of entries. */ __( 'The last %d checks, downloads, updates and errors, newest first.', 'repoupdater' ), Log::MAX_ENTRIES ) ) . '</p>';

		echo '<table class="widefat striped"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Time', 'repoupdater' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Level', 'repoupdater' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Repository', 'repoupdater' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Message', 'repoupdater' ) . '</th>';
		echo '</tr></thead><tbody>';
		if ( array() === $entries ) {
			echo '<tr><td colspan="4">' . esc_html__( 'Nothing logged yet.', 'repoupdater' ) . '</td></tr>';
		}
		foreach ( $entries as $entry ) {
			printf(
				'<tr class="repoupdater-log--%1$s"><td>%2$s</td><td>%3$s</td><td>%4$s</td><td>%5$s</td></tr>',
				esc_attr( $entry['level'] ),
				esc_html( (string) wp_date( 'Y-m-d H:i:s', $entry['time'] ) ),
				esc_html( $entry['level'] ),
				esc_html( $entry['subject'] ),
				esc_html( $entry['message'] )
			);
		}
		echo '</tbody></table>';

		if ( array() !== $entries ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="repoupdater-actions">';
			echo '<input type="hidden" name="action" value="repoupdater_clear_log">';
			wp_nonce_field( 'repoupdater_clear_log' );
			submit_button( __( 'Clear log', 'repoupdater' ), 'secondary', 'submit', false );
			echo '</form>';
		}
	}

	/**
	 * Handler: check one package now.
	 */
	public function handle_check(): void {
		$this->guard( 'repoupdater_check' );
		$id      = isset( $_GET['package'] ) ? rawurldecode( sanitize_text_field( wp_unslash( $_GET['package'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified in guard().
		$package = $this->registry->get( $id );
		if ( null === $package ) {
			$this->notices->add( 'error', __( 'That plugin or theme is not managed by RepoUpdater.', 'repoupdater' ) );
		} else {
			$this->check( array( $package ) );
		}
		$this->redirect( 'overview' );
	}

	/**
	 * Handler: check all packages now.
	 */
	public function handle_check_all(): void {
		$this->guard( 'repoupdater_check_all' );
		$packages = $this->registry->all();
		if ( array() === $packages ) {
			$this->notices->add( 'info', __( 'There are no plugins or themes to check.', 'repoupdater' ) );
		} else {
			$this->check( array_values( $packages ) );
		}
		$this->redirect( 'overview' );
	}

	/**
	 * Handler: save a token.
	 */
	public function handle_save_token(): void {
		$this->guard( 'repoupdater_save_token' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in guard().
		$scope = TokenVault::normalize_scope( isset( $_POST['scope'] ) ? sanitize_text_field( wp_unslash( $_POST['scope'] ) ) : '' );
		// Tokens are not text to sanitize: any change would corrupt them. TokenVault validates the format.
		$token = isset( $_POST['token'] ) ? trim( (string) wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$test  = ! empty( $_POST['test'] );
		// phpcs:enable

		if ( ! TokenVault::is_valid_scope( $scope ) ) {
			$this->notices->add( 'error', __( 'Use "owner/repo", "owner" or leave the field empty.', 'repoupdater' ) );
			$this->redirect( 'tokens' );
		}
		if ( ! TokenVault::is_valid_token( $token ) ) {
			$this->notices->add( 'error', __( 'That does not look like a GitHub token.', 'repoupdater' ) );
			$this->redirect( 'tokens' );
		}
		if ( in_array( $scope, $this->tokens->constant_scopes(), true ) ) {
			$this->notices->add( 'error', __( 'wp-config.php already defines a token for this scope, and it would take precedence. Change it there.', 'repoupdater' ) );
			$this->redirect( 'tokens' );
		}

		if ( $test ) {
			try {
				$message = $this->provider->test_token( $token, self::scope_repo( $scope ) );
			} catch ( HttpException $e ) {
				$this->notices->add( 'error', __( 'The token was not saved:', 'repoupdater' ) . ' ' . $e->getMessage() );
				$this->redirect( 'tokens' );
			}
		}

		try {
			$this->tokens->set( $scope, $token );
		} catch ( \Exception $e ) {
			// InvalidArgumentException for bad input, RuntimeException when no encryption key is available.
			$this->notices->add( 'error', __( 'The token was not saved:', 'repoupdater' ) . ' ' . $e->getMessage() );
			$this->redirect( 'tokens' );
		}

		$this->log->info( self::scope_label( $scope ), 'Token saved.' );
		$this->notices->add(
			'success',
			sprintf(
				/* translators: %s: what the token applies to. */
				__( 'Token saved for %s.', 'repoupdater' ),
				self::scope_label( $scope )
			) . ( isset( $message ) ? ' ' . $message : '' )
		);
		$this->redirect( 'tokens' );
	}

	/**
	 * Handler: delete a database token.
	 */
	public function handle_delete_token(): void {
		$this->guard( 'repoupdater_delete_token' );
		$scope = TokenVault::normalize_scope( isset( $_GET['scope'] ) ? sanitize_text_field( wp_unslash( $_GET['scope'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified in guard().
		$this->tokens->delete( $scope );
		$this->log->info( self::scope_label( $scope ), 'Token deleted.' );
		$this->notices->add(
			'success',
			sprintf(
				/* translators: %s: what the token applied to. */
				__( 'Token deleted for %s.', 'repoupdater' ),
				self::scope_label( $scope )
			)
		);
		$this->redirect( 'tokens' );
	}

	/**
	 * Handler: test a stored token.
	 */
	public function handle_test_token(): void {
		$this->guard( 'repoupdater_test_token' );
		$scope = TokenVault::normalize_scope( isset( $_GET['scope'] ) ? sanitize_text_field( wp_unslash( $_GET['scope'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified in guard().
		$token = $this->tokens->token( $scope );
		if ( null === $token ) {
			$this->notices->add( 'error', __( 'No readable token for this scope. If the WordPress salts changed, enter the token again.', 'repoupdater' ) );
			$this->redirect( 'tokens' );
		}
		try {
			$this->notices->add( 'success', self::scope_label( $scope ) . ': ' . $this->provider->test_token( (string) $token, self::scope_repo( $scope ) ) );
		} catch ( HttpException $e ) {
			$this->notices->add( 'error', self::scope_label( $scope ) . ': ' . $e->getMessage() );
		}
		$this->redirect( 'tokens' );
	}

	/**
	 * Handler: clear the log.
	 */
	public function handle_clear_log(): void {
		$this->guard( 'repoupdater_clear_log' );
		$this->log->clear();
		$this->notices->add( 'success', __( 'Log cleared.', 'repoupdater' ) );
		$this->redirect( 'log' );
	}

	/**
	 * Checks packages against GitHub now and refreshes WordPress' update information.
	 *
	 * @param array<int, Package> $packages Packages.
	 */
	private function check( array $packages ): void {
		$checked = array();
		foreach ( $packages as $package ) {
			if ( isset( $checked[ $package->repo->key() ] ) ) {
				continue;
			}
			$checked[ $package->repo->key() ] = true;
			$this->provider->releases( $package->repo, true );
		}

		// Let WordPress pick up the fresh data on the Updates screen right away.
		$types = array_unique( array_map( static fn( Package $package ): string => $package->type, $packages ) );
		if ( in_array( Package::TYPE_PLUGIN, $types, true ) ) {
			delete_site_transient( 'update_plugins' );
			wp_update_plugins();
		}
		if ( in_array( Package::TYPE_THEME, $types, true ) ) {
			delete_site_transient( 'update_themes' );
			wp_update_themes();
		}

		foreach ( $packages as $package ) {
			$status  = $this->provider->status( $package->repo );
			$release = $this->provider->cached_release( $package );
			if ( null !== $status && '' !== $status['error'] ) {
				$this->notices->add( 'error', $package->name . ': ' . $status['error'] );
			} elseif ( null === $release ) {
				$this->notices->add( 'warning', $package->name . ': ' . __( 'no installable release (a release with a zip asset) found.', 'repoupdater' ) );
			} elseif ( version_compare( $release->version, $package->version, '>' ) ) {
				/* translators: 1: plugin name, 2: version. */
				$this->notices->add( 'success', sprintf( __( '%1$s: version %2$s is available on the Updates screen.', 'repoupdater' ), $package->name, $release->version ) );
			} else {
				/* translators: 1: plugin name, 2: version. */
				$this->notices->add( 'success', sprintf( __( '%1$s is up to date (%2$s).', 'repoupdater' ), $package->name, $package->version ) );
			}
		}
	}

	/**
	 * Checks capability and nonce of a form handler; stops the request when they fail.
	 *
	 * @param string $action Nonce action.
	 */
	private function guard( string $action ): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'repoupdater' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * Redirects back to a tab and ends the request.
	 *
	 * @param string $tab Tab.
	 */
	private function redirect( string $tab ): never {
		wp_safe_redirect( self::url( $tab ) );
		exit;
	}

	/**
	 * A nonce-protected link to an admin-post action.
	 *
	 * @param string                $action Action (also the nonce action).
	 * @param array<string, string> $args   Extra query arguments.
	 * @param string                $label  Link text.
	 * @param string                $css_class CSS class.
	 */
	private function action_link( string $action, array $args, string $label, string $css_class = '' ): string {
		$url = wp_nonce_url( add_query_arg( array_merge( array( 'action' => $action ), array_map( 'rawurlencode', $args ) ), admin_url( 'admin-post.php' ) ), $action );
		return sprintf( '<a href="%1$s" class="%2$s">%3$s</a>', esc_url( $url ), esc_attr( $css_class ), esc_html( $label ) );
	}

	/**
	 * Human readable scope.
	 *
	 * @param string $scope Scope.
	 */
	public static function scope_label( string $scope ): string {
		return '' === $scope ? __( 'all repositories on github.com', 'repoupdater' ) : $scope;
	}

	/**
	 * The repository of an "owner/repo" scope, or null.
	 *
	 * @param string $scope Scope.
	 */
	private static function scope_repo( string $scope ): ?RepoUrl {
		return str_contains( $scope, '/' ) ? RepoUrl::parse( 'https://github.com/' . $scope ) : null;
	}

	/**
	 * A few styles for the page.
	 */
	private function render_styles(): void {
		?>
		<style>
			.repoupdater-actions { margin: 1em 0; }
			.repoupdater-status--error { color: #b32d2e; }
			.repoupdater-status--warning { color: #996800; }
			.repoupdater-status--update { color: #2271b1; font-weight: 600; }
			.repoupdater-status--ok { color: #00a32a; }
			.repoupdater-log--error td { color: #b32d2e; }
			.repoupdater-code { background: #fff; border: 1px solid #c3c4c7; padding: 1em; overflow: auto; }
			.repoupdater-delete { color: #b32d2e; }
			.repoupdater-type { color: #646970; font-size: 12px; margin-left: 4px; }
		</style>
		<?php
	}
}
