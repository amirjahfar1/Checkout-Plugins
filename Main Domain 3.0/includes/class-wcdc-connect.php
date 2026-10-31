<?php
/**
 * One-click connection with the payment site.
 *
 * @package MainDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Connects to the payment site without copying keys.
 *
 * begin():   sends the admin to the payment site with this store's address, a challenge and a state value.
 * finish():  the payment site sends the admin back with a one-time code. This site exchanges it, server to server, for the
 *            secret, proving it knows the verifier that matches the challenge. The secret never appears in a URL.
 */
final class WCDC_Connect {

	const TTL = 900;

	/**
	 * Hook into WordPress.
	 */
	public function register() {
		add_action( 'admin_init', array( $this, 'maybe_handle' ) );
		add_action( 'admin_post_wcdc_connect_start', array( $this, 'handle_start' ) );
	}

	/**
	 * Transient that remembers the handshake for the current admin.
	 *
	 * @return string
	 */
	private static function key() {
		return 'wcdc_connect_' . get_current_user_id();
	}

	/**
	 * Messages for the Connection tab, keyed by the "connect" query argument.
	 *
	 * @return array type and text.
	 */
	public static function messages() {
		return array(
			'ok'        => array( 'ok', __( 'Connected! The keys were exchanged automatically.', 'main-domain-checkout' ) ),
			'disconnected' => array( 'ok', __( 'Disconnected. Customers will not be sent to the payment site until you connect again.', 'main-domain-checkout' ) ),
			'cancelled' => array( 'error', __( 'The connection was cancelled on the payment site.', 'main-domain-checkout' ) ),
			'expired'   => array( 'error', __( 'That connection attempt expired or does not belong to this browser. Please start again.', 'main-domain-checkout' ) ),
			'bad_url'   => array( 'error', __( 'That payment site address is not valid. Enter the full address, for example https://pay.example.com/.', 'main-domain-checkout' ) ),
			'currency'  => array( 'error', __( 'Connected, but the payment site uses a different currency than this store, so customers cannot pay until both use the same one.', 'main-domain-checkout' ) ),
			'failed'    => array( 'error', __( 'The payment site did not accept the connection. Make sure Sub Domain Checkout is up to date there, then try again.', 'main-domain-checkout' ) ),
		);
	}

	/**
	 * Handle the two ways the Connection tab can be opened with connection parameters.
	 */
	public function maybe_handle() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- protected by the one-time state, checked in finish(); begin() only redirects.
		if ( wp_doing_ajax() || ! isset( $_GET['page'] ) || WCDC_Settings::PAGE !== sanitize_key( wp_unslash( $_GET['page'] ) ) || ! current_user_can( WCDC_Settings::CAP ) ) {
			return;
		}

		// A link from the payment site (wcdc_connect_to) is NOT followed automatically: anyone could send an admin such a
		// link and point the store at their own site. The Connection tab shows it and asks for a confirming click instead.
		if ( isset( $_GET['wcdc_auth'] ) || isset( $_GET['wcdc_error'] ) ) {
			$this->finish();
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Connection tab form: "Connect automatically".
	 */
	public function handle_start() {
		if ( ! current_user_can( WCDC_Settings::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'main-domain-checkout' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'wcdc_connect_start' );

		$url    = isset( $_POST['payment_url'] ) ? sanitize_text_field( wp_unslash( $_POST['payment_url'] ) ) : '';
		$intent = isset( $_POST['intent'] ) ? sanitize_text_field( wp_unslash( $_POST['intent'] ) ) : '';
		$this->begin( $url, $intent );
	}

	/**
	 * Send the admin to the payment site to approve this store.
	 *
	 * @param string $payment_url Payment site address.
	 * @param string $intent      One-time intent from the payment site, if it started the connection (lets it skip its approval screen).
	 */
	private function begin( $payment_url, $intent ) {
		$url = self::clean_url( $payment_url );
		if ( '' === $url ) {
			$this->back( 'bad_url' );
		}

		$state    = wp_generate_password( 32, false );
		$verifier = wp_generate_password( 64, false );
		set_transient(
			self::key(),
			array(
				'state'       => $state,
				'verifier'    => $verifier,
				'payment_url' => $url,
				// Where the admin should end up: back on the payment site if it started the connection.
				'from'        => preg_match( '/^[A-Za-z0-9]{16,64}$/', $intent ) ? 'payment' : 'store',
			),
			self::TTL
		);

		$args = array(
			'page'          => 'wcpdc-settings',
			'tab'           => 'stores',
			'wcpdc_connect' => 1,
			'store_url'     => home_url( '/' ),
			'store_name'    => get_bloginfo( 'name' ),
			'return_url'    => WCDC_Admin::tab_url( 'connection' ),
			'challenge'     => hash( 'sha256', $verifier ),
			'state'         => $state,
			'store_currency' => get_woocommerce_currency(),
		);
		if ( preg_match( '/^[A-Za-z0-9]{16,64}$/', $intent ) ) {
			$args['intent'] = $intent;
		}

		wp_redirect( add_query_arg( $args, $url . 'wp-admin/admin.php' ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the payment site address the admin entered.
		exit;
	}

	/**
	 * The payment site sent the admin back: exchange the code for the keys.
	 */
	private function finish() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the one-time state below is the check.
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['wcdc_auth'] ) ? sanitize_text_field( wp_unslash( $_GET['wcdc_auth'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$data = get_transient( self::key() );
		delete_transient( self::key() );

		if ( ! is_array( $data ) || '' === $state || ! hash_equals( (string) $data['state'], $state ) ) {
			$this->back( 'expired' );
		}
		if ( ! isset( $_GET['wcdc_auth'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see above.
			$this->back( 'cancelled' );
		}
		if ( ! preg_match( '/^[A-Za-z0-9]{48}$/', $code ) ) {
			$this->back( 'failed' );
		}

		$response = wp_remote_post(
			add_query_arg( 'rest_route', '/wcpdc/v1/exchange', $data['payment_url'] ),
			array(
				'timeout' => 20,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'auth_code' => $code,
						'verifier'  => $data['verifier'],
						'store_url' => home_url( '/' ),
					)
				),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			WCDC_Plugin::log( 'Automatic connection failed: ' . ( is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $response ) ) );
			$this->back( 'failed' );
		}

		$body   = json_decode( wp_remote_retrieve_body( $response ), true );
		$secret = is_array( $body ) && isset( $body['secret'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', (string) $body['secret'] ) : '';
		if ( ! is_array( $body ) || empty( $body['ok'] ) || strlen( $secret ) < 32 ) {
			$this->back( 'failed' );
		}

		// Use the address the payment site reports for itself, as long as it is the same host we contacted.
		$reported = isset( $body['payment_url'] ) ? self::clean_url( (string) $body['payment_url'] ) : '';
		$url      = ( '' !== $reported && self::same_host( $reported, $data['payment_url'] ) ) ? $reported : $data['payment_url'];

		WCDC_Settings::save_connection( $url, $secret );

		if ( ! empty( $body['currency'] ) ) {
			WCDC_Settings::remember_payment_currency( (string) $body['currency'] );
		}

		if ( isset( $body['info'] ) ) {
			WCDC_Settings::remember_payment_info( $body['info'] );
		}

		$mismatch = WCDC_Settings::payment_currency_mismatch();

		// Started on the payment site? Finish there, so the admin lands where they began.
		if ( isset( $data['from'] ) && 'payment' === $data['from'] ) {
			wp_redirect( // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the payment site address the admin approved.
				add_query_arg(
					array(
						'page'            => 'wcpdc-settings',
						'tab'             => 'stores',
						'msg'             => $mismatch ? 'connected_currency' : 'connected',
						'connected_store' => home_url( '/' ),
						'store_currency'  => get_woocommerce_currency(),
					),
					trailingslashit( $url ) . 'wp-admin/admin.php'
				)
			);
			exit;
		}

		$this->back( $mismatch ? 'currency' : 'ok' );
	}

	/**
	 * Back to the Connection tab with a result message.
	 *
	 * @param string $result Key from messages().
	 */
	private function back( $result ) {
		wp_safe_redirect( add_query_arg( 'connect', $result, WCDC_Admin::tab_url( 'connection' ) ) );
		exit;
	}

	/**
	 * Clean an address typed by an admin: "pay.example.com" becomes https://pay.example.com/.
	 *
	 * @param string $url Raw input.
	 * @return string Empty if invalid.
	 */
	public static function clean_url( $url ) {
		$url = trim( (string) $url );
		if ( ! preg_match( '#^https?://#i', $url ) && preg_match( '/^([a-z0-9-]+(\.[a-z0-9-]+)+|localhost)(:\d+)?(\/.*)?$/i', $url ) ) {
			$url = ( preg_match( '/^localhost(:\d+)?(\/|$)/i', $url ) ? 'http://' : 'https://' ) . $url;
		}

		$host = wp_parse_url( $url, PHP_URL_HOST );
		$url  = ( is_string( $host ) && preg_match( '/^[a-z0-9.-]+$/i', $host ) ) ? esc_url_raw( $url, array( 'http', 'https' ) ) : '';

		return '' === $url ? '' : trailingslashit( $url );
	}

	/**
	 * Whether two URLs share a host (ignoring "www.").
	 *
	 * @param string $a First URL.
	 * @param string $b Second URL.
	 * @return bool
	 */
	private static function same_host( $a, $b ) {
		$host_a = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $a, PHP_URL_HOST ) ) );
		$host_b = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $b, PHP_URL_HOST ) ) );

		return '' !== $host_a && $host_a === $host_b;
	}
}
