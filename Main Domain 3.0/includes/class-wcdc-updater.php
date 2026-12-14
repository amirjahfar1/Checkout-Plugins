<?php
/**
 * Updates this plugin with the releases the connected payment site passes on. The store holds no GitHub token.
 *
 * @package MainDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * The payment site reads the GitHub releases and hands out a short-lived download address.
 */
final class WCDC_Updater {

	const REPO       = 'amirjahfar1/Checkout-Plugins';
	const REPO_ID    = '1440374401';
	const SLUG       = 'main-domain-checkout';
	const CACHE      = 'wcdc_release';
	const AUTO_OPT   = 'wcdc_auto_update';

	/**
	 * Hook into WordPress.
	 */
	public function register() {
		// Earlier versions kept a GitHub token here; stores no longer need one.
		delete_option( 'wcdc_github_token' );
		add_filter( 'update_plugins_github.com', array( $this, 'offer_update' ), 10, 3 );
		add_filter( 'plugins_api', array( $this, 'details' ), 10, 3 );
		add_filter( 'upgrader_pre_download', array( $this, 'download' ), 10, 4 );
		add_filter( 'auto_update_plugin', array( $this, 'auto_update' ), 20, 2 );
		add_action( 'admin_post_wcdc_check_update', array( $this, 'handle_check' ) );
		add_action( 'admin_post_wcdc_save_update', array( $this, 'handle_save' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
	}

	/**
	 * Ask the payment site about this plugin, signed with the shared secret of the connection.
	 *
	 * @param bool $download Whether a download address is wanted.
	 * @param bool $force    Whether the payment site should ask GitHub again.
	 * @return array|WP_Error version, notes, date and url.
	 */
	private static function ask( $download, $force = false ) {
		if ( ! WCDC_Settings::is_configured() ) {
			return new WP_Error( 'wcdc_update', __( 'Connect this store to the payment site first.', 'main-domain-checkout' ) );
		}

		$token    = WCDC_Signer::encode(
			array(
				'action'   => 'update',
				'origin'   => home_url( '/' ),
				'download' => (bool) $download,
				'force'    => (bool) $force,
			),
			WCDC_Settings::get( 'shared_secret' )
		);
		$response = wp_safe_remote_post(
			add_query_arg( 'rest_route', '/wcpdc/v1/update', WCDC_Settings::get( 'payment_url' ) ),
			array(
				'timeout'     => 45,
				'redirection' => 2,
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => wp_json_encode( array( 'token' => $token ) ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $body ) || empty( $body['token'] ) ) {
			/* translators: %d: HTTP status. */
			return new WP_Error( 'wcdc_update', sprintf( __( 'The payment site did not answer the update check (HTTP %d). Check the connection and update the payment site plugin first.', 'main-domain-checkout' ), $code ) );
		}

		$answer = WCDC_Signer::decode( (string) $body['token'], WCDC_Settings::secrets() );
		if ( is_wp_error( $answer ) || ! isset( $answer['action'] ) || 'update_result' !== $answer['action'] ) {
			return new WP_Error( 'wcdc_update', __( 'The payment site answered, but its reply could not be verified.', 'main-domain-checkout' ) );
		}
		if ( ! empty( $answer['error'] ) || empty( $answer['version'] ) ) {
			return new WP_Error( 'wcdc_update', __( 'The payment site could not read the releases. Open its Updates tab.', 'main-domain-checkout' ) );
		}
		return $answer;
	}

	/**
	 * Newest release of this plugin, remembered for a few hours.
	 *
	 * @param bool $force Ask again.
	 * @return array version, package, notes, date; or error.
	 */
	public static function release( $force = false ) {
		$cached = get_site_transient( self::CACHE );
		if ( ! $force && is_array( $cached ) ) {
			return $cached;
		}

		$answer = self::ask( false, $force );
		if ( is_wp_error( $answer ) ) {
			$result = array( 'error' => $answer->get_error_message() );
			set_site_transient( self::CACHE, $result, 15 * MINUTE_IN_SECONDS );
			return $result;
		}

		$version = preg_replace( '/[^0-9A-Za-z.\-]/', '', (string) $answer['version'] );
		$result  = array(
			'version' => $version,
			// Only names the version; the real download address is asked for when installing, as it expires quickly.
			'package' => 'https://github.com/' . self::REPO . '/releases/download/main-v' . $version . '/main-domain-checkout.zip',
			'notes'   => isset( $answer['notes'] ) ? (string) $answer['notes'] : '',
			'date'    => isset( $answer['date'] ) ? (string) $answer['date'] : '',
		);
		set_site_transient( self::CACHE, $result, 6 * HOUR_IN_SECONDS );
		return $result;
	}

	/**
	 * Tell WordPress about the newest release. WordPress compares the versions itself.
	 *
	 * @param array|false $update      Update data.
	 * @param array       $plugin_data Plugin headers.
	 * @param string      $plugin_file Plugin basename.
	 * @return array|false
	 */
	public function offer_update( $update, $plugin_data, $plugin_file ) {
		if ( plugin_basename( WCDC_FILE ) !== $plugin_file ) {
			return $update;
		}
		$release = self::release();
		if ( empty( $release['version'] ) ) {
			return $update;
		}
		return array(
			'id'      => 'https://github.com/' . self::REPO,
			'slug'    => self::SLUG,
			'version' => $release['version'],
			'url'     => 'https://github.com/' . self::REPO,
			'package' => $release['package'],
		);
	}

	/**
	 * The "View details" window.
	 *
	 * @param mixed  $result Result.
	 * @param string $action API action.
	 * @param object $args   Arguments.
	 * @return mixed
	 */
	public function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! isset( $args->slug ) || self::SLUG !== $args->slug ) {
			return $result;
		}
		$release = self::release();
		if ( empty( $release['version'] ) ) {
			return $result;
		}
		return (object) array(
			'name'          => 'Main Domain Checkout',
			'slug'          => self::SLUG,
			'version'       => $release['version'],
			'last_updated'  => $release['date'],
			'download_link' => $release['package'],
			'sections'      => array( 'changelog' => nl2br( esc_html( $release['notes'] ) ) ),
		);
	}

	/**
	 * Fetch the release zip. The address must be a file of this plugin's own repository on GitHub, so nothing else can
	 * be installed through an update.
	 *
	 * @param mixed       $reply      False to let WordPress download.
	 * @param string      $package    Package address.
	 * @param WP_Upgrader $upgrader   Upgrader.
	 * @param array       $hook_extra What is being updated.
	 * @return mixed Path of the downloaded file, or an error.
	 */
	public function download( $reply, $package, $upgrader, $hook_extra = array() ) {
		if ( false !== $reply || ! isset( $hook_extra['plugin'] ) || plugin_basename( WCDC_FILE ) !== $hook_extra['plugin'] || 0 !== strpos( (string) $package, 'https://github.com/' . self::REPO . '/releases/download/' ) ) {
			return $reply;
		}

		$answer = self::ask( true );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}

		$url   = isset( $answer['url'] ) ? (string) $answer['url'] : '';
		$parts = wp_parse_url( $url );
		if ( ! isset( $parts['scheme'], $parts['host'], $parts['path'] ) || 'https' !== $parts['scheme']
			|| ! in_array( $parts['host'], array( 'release-assets.githubusercontent.com', 'objects.githubusercontent.com' ), true )
			|| 0 !== strpos( $parts['path'], '/github-production-release-asset/' . self::REPO_ID . '/' ) ) {
			return new WP_Error( 'wcdc_download', __( 'The update could not be downloaded from GitHub.', 'main-domain-checkout' ) );
		}

		return download_url( $url, 300 );
	}

	/**
	 * Install new releases automatically unless switched off.
	 *
	 * @param bool|null $update Current decision.
	 * @param object    $item   Update offer.
	 * @return bool|null
	 */
	public function auto_update( $update, $item ) {
		if ( ! isset( $item->plugin ) || plugin_basename( WCDC_FILE ) !== $item->plugin ) {
			return $update;
		}
		return 'no' !== get_option( self::AUTO_OPT, 'yes' );
	}

	/**
	 * Save the automatic-update switch.
	 */
	public function handle_save() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'main-domain-checkout' ) );
		}
		check_admin_referer( 'wcdc_save_update' );

		update_option( self::AUTO_OPT, isset( $_POST['auto_update'] ) ? 'yes' : 'no' );
		delete_site_transient( self::CACHE );

		$this->finish( __( 'Update settings saved.', 'main-domain-checkout' ), true );
	}

	/**
	 * "Check for updates": ask GitHub now and install a newer release straight away.
	 */
	public function handle_check() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'main-domain-checkout' ) );
		}
		check_admin_referer( 'wcdc_check_update' );

		$release = self::release( true );
		if ( isset( $release['error'] ) ) {
			$this->finish( $release['error'], false );
		}
		if ( ! version_compare( $release['version'], WCDC_VERSION, '>' ) ) {
			/* translators: %s: version. */
			$this->finish( sprintf( __( 'You already have the latest version (%s).', 'main-domain-checkout' ), WCDC_VERSION ), true );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		$plugin  = plugin_basename( WCDC_FILE );
		$active  = is_plugin_active( $plugin );
		$network = is_plugin_active_for_network( $plugin );

		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
		$skin     = new Automatic_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$result   = $upgrader->upgrade( $plugin );

		// WordPress switches a plugin off while replacing it from a screen like this one.
		if ( $active && ! is_plugin_active( $plugin ) ) {
			activate_plugin( $plugin, '', $network, true );
		}

		if ( true !== $result ) {
			$reason = is_wp_error( $result ) ? $result : $skin->result;
			$this->finish( is_wp_error( $reason ) ? $reason->get_error_message() : __( 'The update could not be installed. Try it from the Plugins screen.', 'main-domain-checkout' ), false );
		}

		/* translators: %s: version. */
		$this->finish( sprintf( __( 'Updated to version %s.', 'main-domain-checkout' ), $release['version'] ), true );
	}

	/**
	 * "Update now" on the dashboard, the Plugins screen and this plugin's own pages while a newer release is out.
	 */
	public function notice() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only decides where to show the notice.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$here = ( $screen && in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) ) || ( 'wcdc-settings' === $page && 'updates' !== $tab );
		if ( ! $here ) {
			return;
		}
		$release = self::release();
		if ( empty( $release['version'] ) || ! version_compare( $release['version'], WCDC_VERSION, '>' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p>';
		/* translators: %s: version. */
		echo esc_html( sprintf( __( 'Main Domain Checkout %s is available.', 'main-domain-checkout' ), $release['version'] ) ) . ' ';
		echo '<input type="hidden" name="action" value="wcdc_check_update" />';
		wp_nonce_field( 'wcdc_check_update' );
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Update now', 'main-domain-checkout' ) . '</button></p></form></div>';
	}

	/**
	 * Go back to the Updates tab with a message.
	 *
	 * @param string $message Message.
	 * @param bool   $ok      Whether it went well.
	 */
	private function finish( $message, $ok ) {
		set_transient( 'wcdc_update_notice', array( $message, $ok ? 'success' : 'error' ), MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=wcdc-settings&tab=updates' ) );
		exit;
	}

	/**
	 * The Updates tab.
	 */
	public static function render_tab() {
		$notice = get_transient( 'wcdc_update_notice' );
		if ( is_array( $notice ) ) {
			delete_transient( 'wcdc_update_notice' );
			printf( '<div class="notice notice-%1$s inline"><p>%2$s</p></div>', esc_attr( $notice[1] ), esc_html( $notice[0] ) );
		}

		$release = self::release();
		?>
		<section class="wcdc-card">
			<h2><?php esc_html_e( 'Updates', 'main-domain-checkout' ); ?></h2>
			<p class="wcdc-card__desc">
				<?php
				/* translators: %s: version. */
				echo esc_html( sprintf( __( 'Installed version: %s.', 'main-domain-checkout' ), WCDC_VERSION ) ) . ' ';
				/* translators: %s: version or error message. */
				echo esc_html( isset( $release['version'] ) ? sprintf( __( 'Latest release: %s.', 'main-domain-checkout' ), $release['version'] ) : $release['error'] );
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="wcdc_check_update" />
				<?php wp_nonce_field( 'wcdc_check_update' ); ?>
				<button type="submit" class="wcdc-btn wcdc-btn--primary">
					<?php echo esc_html( isset( $release['version'] ) && version_compare( $release['version'], WCDC_VERSION, '>' ) ? __( 'Update now', 'main-domain-checkout' ) : __( 'Check for updates', 'main-domain-checkout' ) ); ?>
				</button>
			</form>
		</section>

		<section class="wcdc-card">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="wcdc_save_update" />
				<?php wp_nonce_field( 'wcdc_save_update' ); ?>
				<label class="wcdc-switch"><input type="checkbox" name="auto_update" value="yes" <?php checked( 'no' !== get_option( self::AUTO_OPT, 'yes' ) ); ?> /><span class="wcdc-switch__track"></span><span class="wcdc-switch__text"><strong><?php esc_html_e( 'Update automatically', 'main-domain-checkout' ); ?></strong><span><?php esc_html_e( 'WordPress installs a new release by itself, usually within a day.', 'main-domain-checkout' ); ?></span></span></label>
				<p><button type="submit" class="wcdc-btn"><?php esc_html_e( 'Save changes', 'main-domain-checkout' ); ?></button></p>
			</form>
		</section>
		<?php
	}
}
