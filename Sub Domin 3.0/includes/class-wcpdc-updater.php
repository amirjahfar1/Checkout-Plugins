<?php
/**
 * Updates this plugin from the releases of its GitHub repository, and passes store plugin releases to connected stores.
 *
 * @package SubDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Releases are tagged "sub-v1.2.3" and carry a zip whose top folder is the plugin folder.
 */
final class WCPDC_Updater {

	const REPO       = 'amirjahfar1/Checkout-Plugins';
	const TAG_PREFIX = 'sub-v';
	const ASSET      = 'sub-domain-checkout.zip';
	const SLUG       = 'sub-domain-checkout';
	const CACHE      = 'wcpdc_release';
	const TOKEN_OPT  = 'wcpdc_github_token';
	const AUTO_OPT   = 'wcpdc_auto_update';

	/**
	 * The store plugin's releases.
	 */
	const STORE_PREFIX = 'main-v';
	const STORE_ASSET  = 'main-domain-checkout.zip';
	const STORE_CACHE  = 'wcpdc_store_release';

	/**
	 * Hook into WordPress.
	 */
	public function register() {
		add_filter( 'update_plugins_github.com', array( $this, 'offer_update' ), 10, 3 );
		add_filter( 'plugins_api', array( $this, 'details' ), 10, 3 );
		add_filter( 'upgrader_pre_download', array( $this, 'download' ), 10, 4 );
		add_filter( 'auto_update_plugin', array( $this, 'auto_update' ), 20, 2 );
		add_action( 'admin_post_wcpdc_check_update', array( $this, 'handle_check' ) );
		add_action( 'admin_post_wcpdc_save_update', array( $this, 'handle_save' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Access token for a private repository: the wp-config.php constant wins over the saved one.
	 *
	 * @return string
	 */
	private static function token() {
		return defined( 'WCPDC_GITHUB_TOKEN' ) ? (string) WCPDC_GITHUB_TOKEN : (string) get_option( self::TOKEN_OPT, '' );
	}

	/**
	 * Request headers for GitHub.
	 *
	 * @param string $accept Accept header.
	 * @return array
	 */
	private static function headers( $accept ) {
		$headers = array(
			'Accept'     => $accept,
			'User-Agent' => 'WordPress-Plugin-Updater',
		);
		if ( '' !== self::token() ) {
			$headers['Authorization'] = 'Bearer ' . self::token();
		}
		return $headers;
	}

	/**
	 * Newest release of this plugin, remembered for a few hours.
	 *
	 * @param bool $force Ask GitHub again.
	 * @return array version, package, notes, date; or error.
	 */
	public static function release( $force = false ) {
		return self::fetch( self::TAG_PREFIX, self::ASSET, self::CACHE, $force );
	}

	/**
	 * Newest release with a tag prefix.
	 *
	 * @param string $prefix Tag prefix.
	 * @param string $zip    Name of the zip attached to the release.
	 * @param string $cache  Transient name.
	 * @param bool   $force  Ask GitHub again.
	 * @return array version, package, notes, date; or error.
	 */
	private static function fetch( $prefix, $zip, $cache, $force ) {
		$cached = get_site_transient( $cache );
		if ( ! $force && is_array( $cached ) ) {
			return $cached;
		}

		$response = wp_remote_get(
			'https://api.github.com/repos/' . self::REPO . '/releases?per_page=50',
			array(
				'timeout' => 15,
				'headers' => self::headers( 'application/vnd.github+json' ),
			)
		);
		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$list = 200 === $code ? json_decode( wp_remote_retrieve_body( $response ), true ) : null;

		if ( ! is_array( $list ) ) {
			if ( is_wp_error( $response ) ) {
				$error = $response->get_error_message();
			} elseif ( in_array( $code, array( 401, 403, 404 ), true ) ) {
				$error = __( 'GitHub refused the request. Add or renew the access token below.', 'sub-domain-checkout' );
			} else {
				/* translators: %d: HTTP status. */
				$error = sprintf( __( 'GitHub answered with HTTP %d.', 'sub-domain-checkout' ), $code );
			}
			$result = array( 'error' => $error );
			set_site_transient( $cache, $result, 15 * MINUTE_IN_SECONDS );
			return $result;
		}

		$best = array( 'error' => __( 'No release has been published yet.', 'sub-domain-checkout' ) );
		foreach ( $list as $release ) {
			$tag = isset( $release['tag_name'] ) ? (string) $release['tag_name'] : '';
			if ( ! empty( $release['draft'] ) || ! empty( $release['prerelease'] ) || 0 !== strpos( $tag, $prefix ) ) {
				continue;
			}
			$version = substr( $tag, strlen( $prefix ) );
			if ( isset( $best['version'] ) && ! version_compare( $version, $best['version'], '>' ) ) {
				continue;
			}
			foreach ( isset( $release['assets'] ) ? (array) $release['assets'] : array() as $asset ) {
				if ( isset( $asset['name'], $asset['url'] ) && $zip === $asset['name'] ) {
					$best = array(
						'version' => $version,
						'package' => (string) $asset['url'],
						'notes'   => isset( $release['body'] ) ? (string) $release['body'] : '',
						'date'    => isset( $release['published_at'] ) ? (string) $release['published_at'] : '',
					);
				}
			}
		}

		set_site_transient( $cache, $best, 6 * HOUR_IN_SECONDS );
		return $best;
	}

	/**
	 * Route that connected stores ask for their updates.
	 */
	public function register_routes() {
		register_rest_route(
			'wcpdc/v1',
			'/update',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'store_update' ),
				// The signed token is the authentication, checked in the callback.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Tell a connected store about its newest release and, when it is installing, where to download it. Stores need no
	 * GitHub access of their own: the download address GitHub returns works by itself for a few minutes.
	 *
	 * @param WP_REST_Request $request Request with a "token" parameter.
	 * @return WP_REST_Response|WP_Error
	 */
	public function store_update( WP_REST_Request $request ) {
		if ( WCPDC_Settings::rate_limited( 'update', 60 ) ) {
			return new WP_Error( 'wcpdc_rate_limited', 'Too many requests.', array( 'status' => 429 ) );
		}

		$token = (string) $request->get_param( 'token' );
		$store = WCPDC_Settings::find_store( WCPDC_Signer::peek( $token, 'origin' ) );
		if ( ! $store ) {
			return new WP_Error( 'wcpdc_unknown_store', 'This store is not registered.', array( 'status' => 404 ) );
		}
		$data = WCPDC_Signer::decode( $token, WCPDC_Settings::store_secrets( $store ) );
		if ( is_wp_error( $data ) || ! isset( $data['action'] ) || 'update' !== $data['action'] ) {
			return new WP_Error( 'wcpdc_unauthorized', 'Invalid token.', array( 'status' => 401 ) );
		}

		$download = ! empty( $data['download'] );
		$release  = self::fetch( self::STORE_PREFIX, self::STORE_ASSET, self::STORE_CACHE, $download || ! empty( $data['force'] ) );
		$result   = array( 'action' => 'update_result' );

		if ( isset( $release['error'] ) ) {
			$result['error'] = $release['error'];
		} else {
			$result['version'] = $release['version'];
			$result['notes']   = mb_substr( $release['notes'], 0, 5000 );
			$result['date']    = $release['date'];
			if ( $download ) {
				$response = wp_remote_get(
					$release['package'],
					array(
						'timeout'     => 30,
						'redirection' => 0,
						'headers'     => self::headers( 'application/octet-stream' ),
					)
				);
				$result['url'] = is_wp_error( $response ) ? '' : (string) wp_remote_retrieve_header( $response, 'location' );
			}
		}

		return rest_ensure_response( array( 'token' => WCPDC_Signer::encode( $result, $store['secret'] ) ) );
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
		if ( plugin_basename( WCPDC_FILE ) !== $plugin_file ) {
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
			'name'          => 'Sub Domain Checkout',
			'slug'          => self::SLUG,
			'version'       => $release['version'],
			'last_updated'  => $release['date'],
			'download_link' => $release['package'],
			'sections'      => array( 'changelog' => nl2br( esc_html( $release['notes'] ) ) ),
		);
	}

	/**
	 * Fetch the release zip. GitHub answers with a redirect to a signed address that must be opened without the token.
	 *
	 * @param mixed       $reply      False to let WordPress download.
	 * @param string      $package    Package address.
	 * @param WP_Upgrader $upgrader   Upgrader.
	 * @param array       $hook_extra What is being updated.
	 * @return mixed Path of the downloaded file, or an error.
	 */
	public function download( $reply, $package, $upgrader, $hook_extra = array() ) {
		if ( false !== $reply || ! isset( $hook_extra['plugin'] ) || plugin_basename( WCPDC_FILE ) !== $hook_extra['plugin'] || 0 !== strpos( (string) $package, 'https://api.github.com/repos/' . self::REPO . '/releases/assets/' ) ) {
			return $reply;
		}

		$response = wp_remote_get(
			$package,
			array(
				'timeout'     => 60,
				'redirection' => 0,
				'headers'     => self::headers( 'application/octet-stream' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code     = (int) wp_remote_retrieve_response_code( $response );
		$location = (string) wp_remote_retrieve_header( $response, 'location' );
		if ( $code >= 300 && $code < 400 && '' !== $location ) {
			return download_url( $location, 300 );
		}
		if ( 200 === $code ) {
			$file = wp_tempnam( self::ASSET );
			if ( $file && false !== file_put_contents( $file, wp_remote_retrieve_body( $response ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				return $file;
			}
		}

		return new WP_Error( 'wcpdc_download', __( 'The update could not be downloaded from GitHub.', 'sub-domain-checkout' ) );
	}

	/**
	 * Install new releases automatically unless switched off.
	 *
	 * @param bool|null $update Current decision.
	 * @param object    $item   Update offer.
	 * @return bool|null
	 */
	public function auto_update( $update, $item ) {
		if ( ! isset( $item->plugin ) || plugin_basename( WCPDC_FILE ) !== $item->plugin ) {
			return $update;
		}
		return 'no' !== get_option( self::AUTO_OPT, 'yes' );
	}

	/**
	 * Save the automatic-update switch and the token.
	 */
	public function handle_save() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'sub-domain-checkout' ) );
		}
		check_admin_referer( 'wcpdc_save_update' );

		update_option( self::AUTO_OPT, isset( $_POST['auto_update'] ) ? 'yes' : 'no' );

		// The saved token is never printed back, so an empty field keeps it.
		$token = isset( $_POST['github_token'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['github_token'] ) ) ) : '';
		if ( isset( $_POST['remove_token'] ) ) {
			delete_option( self::TOKEN_OPT );
		} elseif ( '' !== $token ) {
			update_option( self::TOKEN_OPT, $token, false );
		}
		delete_site_transient( self::CACHE );

		$this->finish( __( 'Update settings saved.', 'sub-domain-checkout' ), true );
	}

	/**
	 * "Check for updates": ask GitHub now and install a newer release straight away.
	 */
	public function handle_check() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'sub-domain-checkout' ) );
		}
		check_admin_referer( 'wcpdc_check_update' );

		$release = self::release( true );
		if ( isset( $release['error'] ) ) {
			$this->finish( $release['error'], false );
		}
		if ( ! version_compare( $release['version'], WCPDC_VERSION, '>' ) ) {
			/* translators: %s: version. */
			$this->finish( sprintf( __( 'You already have the latest version (%s).', 'sub-domain-checkout' ), WCPDC_VERSION ), true );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		$plugin  = plugin_basename( WCPDC_FILE );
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
			$this->finish( is_wp_error( $reason ) ? $reason->get_error_message() : __( 'The update could not be installed. Try it from the Plugins screen.', 'sub-domain-checkout' ), false );
		}

		/* translators: %s: version. */
		$this->finish( sprintf( __( 'Updated to version %s.', 'sub-domain-checkout' ), $release['version'] ), true );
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
		$here = ( $screen && in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) ) || ( 'wcpdc-settings' === $page && 'updates' !== $tab );
		if ( ! $here ) {
			return;
		}
		$release = self::release();
		if ( empty( $release['version'] ) || ! version_compare( $release['version'], WCPDC_VERSION, '>' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p>';
		/* translators: %s: version. */
		echo esc_html( sprintf( __( 'Sub Domain Checkout %s is available.', 'sub-domain-checkout' ), $release['version'] ) ) . ' ';
		echo '<input type="hidden" name="action" value="wcpdc_check_update" />';
		wp_nonce_field( 'wcpdc_check_update' );
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Update now', 'sub-domain-checkout' ) . '</button></p></form></div>';
	}

	/**
	 * Go back to the Updates tab with a message.
	 *
	 * @param string $message Message.
	 * @param bool   $ok      Whether it went well.
	 */
	private function finish( $message, $ok ) {
		set_transient( 'wcpdc_update_notice', array( $message, $ok ? 'success' : 'error' ), MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=wcpdc-settings&tab=updates' ) );
		exit;
	}

	/**
	 * The Updates tab.
	 */
	public static function render_tab() {
		$notice = get_transient( 'wcpdc_update_notice' );
		if ( is_array( $notice ) ) {
			delete_transient( 'wcpdc_update_notice' );
			printf( '<div class="notice notice-%1$s inline"><p>%2$s</p></div>', esc_attr( $notice[1] ), esc_html( $notice[0] ) );
		}

		$release = self::release();
		$has     = '' !== self::token();
		?>
		<section class="wcpdc-card">
			<h2><?php esc_html_e( 'Updates', 'sub-domain-checkout' ); ?></h2>
			<p class="wcpdc-card__desc">
				<?php
				/* translators: %s: version. */
				echo esc_html( sprintf( __( 'Installed version: %s.', 'sub-domain-checkout' ), WCPDC_VERSION ) ) . ' ';
				/* translators: %s: version or error message. */
				echo esc_html( isset( $release['version'] ) ? sprintf( __( 'Latest release: %s.', 'sub-domain-checkout' ), $release['version'] ) : $release['error'] );
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="wcpdc_check_update" />
				<?php wp_nonce_field( 'wcpdc_check_update' ); ?>
				<button type="submit" class="wcpdc-btn wcpdc-btn--primary">
					<?php echo esc_html( isset( $release['version'] ) && version_compare( $release['version'], WCPDC_VERSION, '>' ) ? __( 'Update now', 'sub-domain-checkout' ) : __( 'Check for updates', 'sub-domain-checkout' ) ); ?>
				</button>
			</form>
		</section>

		<section class="wcpdc-card">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="wcpdc_save_update" />
				<?php wp_nonce_field( 'wcpdc_save_update' ); ?>
				<label class="wcpdc-switch"><input type="checkbox" name="auto_update" value="yes" <?php checked( 'no' !== get_option( self::AUTO_OPT, 'yes' ) ); ?> /><span class="wcpdc-switch__track"></span><span class="wcpdc-switch__text"><strong><?php esc_html_e( 'Update automatically', 'sub-domain-checkout' ); ?></strong><span><?php esc_html_e( 'WordPress installs a new release by itself, usually within a day.', 'sub-domain-checkout' ); ?></span></span></label>
				<?php if ( ! defined( 'WCPDC_GITHUB_TOKEN' ) ) : ?>
					<p><label class="wcpdc-label" for="wcpdc-github-token"><?php esc_html_e( 'GitHub access token', 'sub-domain-checkout' ); ?></label>
					<input type="password" id="wcpdc-github-token" name="github_token" autocomplete="off" placeholder="<?php echo esc_attr( $has ? __( 'Saved. Leave empty to keep it.', 'sub-domain-checkout' ) : '' ); ?>" /></p>
					<p class="wcpdc-hint"><?php esc_html_e( 'Needed while the repository is private. Use a fine-grained token limited to this repository with "Contents: Read-only".', 'sub-domain-checkout' ); ?></p>
					<?php if ( $has ) : ?>
						<p><label><input type="checkbox" name="remove_token" value="1" /> <?php esc_html_e( 'Remove the saved token', 'sub-domain-checkout' ); ?></label></p>
					<?php endif; ?>
				<?php endif; ?>
				<p><button type="submit" class="wcpdc-btn"><?php esc_html_e( 'Save changes', 'sub-domain-checkout' ); ?></button></p>
			</form>
		</section>
		<?php
	}
}
