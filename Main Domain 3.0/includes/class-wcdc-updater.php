<?php
/**
 * Updates this plugin from the releases of its GitHub repository.
 *
 * @package MainDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Releases are tagged "main-v1.2.3" and carry a zip whose top folder is the plugin folder.
 */
final class WCDC_Updater {

	const REPO       = 'amirjahfar1/Checkout-Plugins';
	const TAG_PREFIX = 'main-v';
	const ASSET      = 'main-domain-checkout.zip';
	const SLUG       = 'main-domain-checkout';
	const CACHE      = 'wcdc_release';
	const AUTO_OPT   = 'wcdc_auto_update';

	/**
	 * Hook into WordPress.
	 */
	public function register() {
		// Earlier versions kept a GitHub token here; the public repository needs none.
		delete_option( 'wcdc_github_token' );
		add_filter( 'update_plugins_github.com', array( $this, 'offer_update' ), 10, 3 );
		add_filter( 'plugins_api', array( $this, 'details' ), 10, 3 );
		add_filter( 'auto_update_plugin', array( $this, 'auto_update' ), 20, 2 );
		add_action( 'admin_post_wcdc_check_update', array( $this, 'handle_check' ) );
		add_action( 'admin_post_wcdc_save_update', array( $this, 'handle_save' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
	}

	/**
	 * Newest release of this plugin, remembered for a few hours.
	 *
	 * @param bool $force Ask GitHub again.
	 * @return array version, package, notes, date; or error.
	 */
	public static function release( $force = false ) {
		$cached = get_site_transient( self::CACHE );
		if ( ! $force && is_array( $cached ) ) {
			return $cached;
		}

		$response = wp_remote_get(
			'https://api.github.com/repos/' . self::REPO . '/releases?per_page=50',
			array(
				'timeout' => 15,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'WordPress-Plugin-Updater',
				),
			)
		);
		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$list = 200 === $code ? json_decode( wp_remote_retrieve_body( $response ), true ) : null;

		if ( ! is_array( $list ) ) {
			if ( is_wp_error( $response ) ) {
				$error = $response->get_error_message();
			} elseif ( in_array( $code, array( 403, 429 ), true ) ) {
				$error = __( 'GitHub is limiting requests from this server. Try again in an hour.', 'main-domain-checkout' );
			} else {
				/* translators: %d: HTTP status. */
				$error = sprintf( __( 'GitHub answered with HTTP %d.', 'main-domain-checkout' ), $code );
			}
			$result = array( 'error' => $error );
			set_site_transient( self::CACHE, $result, 15 * MINUTE_IN_SECONDS );
			return $result;
		}

		$result = array( 'error' => __( 'No release has been published yet.', 'main-domain-checkout' ) );
		foreach ( $list as $release ) {
			$tag = isset( $release['tag_name'] ) ? (string) $release['tag_name'] : '';
			if ( ! empty( $release['draft'] ) || ! empty( $release['prerelease'] ) || 0 !== strpos( $tag, self::TAG_PREFIX ) ) {
				continue;
			}
			$version = substr( $tag, strlen( self::TAG_PREFIX ) );
			if ( isset( $result['version'] ) && ! version_compare( $version, $result['version'], '>' ) ) {
				continue;
			}
			foreach ( isset( $release['assets'] ) ? (array) $release['assets'] : array() as $asset ) {
				if ( isset( $asset['name'], $asset['browser_download_url'] ) && self::ASSET === $asset['name']
					// Nothing from outside this plugin's own repository can be installed through an update.
					&& 0 === strpos( $asset['browser_download_url'], 'https://github.com/' . self::REPO . '/releases/download/' ) ) {
					$result = array(
						'version' => $version,
						'package' => (string) $asset['browser_download_url'],
						'notes'   => isset( $release['body'] ) ? (string) $release['body'] : '',
						'date'    => isset( $release['published_at'] ) ? (string) $release['published_at'] : '',
					);
				}
			}
		}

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
