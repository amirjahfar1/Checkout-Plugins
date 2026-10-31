<?php
/**
 * One-click connection with a store.
 *
 * @package SubDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Connects a store without copying keys by hand.
 *
 * The store sends the admin here with a request (its address, a PKCE-style challenge and a state value). The admin approves,
 * this site creates the store and returns a one-time code in the redirect. The store then exchanges the code for the secret
 * with a server-to-server call that also proves it knows the verifier, so the secret never appears in a URL.
 *
 * Started from this site instead, an "intent" (a one-time random value created by an admin here) lets the approval be
 * automatic, so the whole thing is one click.
 */
final class WCPDC_Connect {

	const TTL = 600;

	/**
	 * Hook into WordPress.
	 */
	public function register() {
		add_action( 'admin_init', array( $this, 'maybe_auto_approve' ) );
		add_action( 'admin_post_wcpdc_approve_connect', array( $this, 'handle_approve' ) );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the exchange route.
	 */
	public function register_routes() {
		register_rest_route(
			'wcpdc/v1',
			'/exchange',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'exchange' ),
				// Public on purpose: it is protected by a one-time code plus the verifier only the store knows.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Read and validate a connect request.
	 *
	 * @param array $src Unslashed $_GET or $_POST.
	 * @return array|WP_Error store_url, name, return_url, challenge, state, intent.
	 */
	public static function parse( array $src ) {
		$store_url = isset( $src['store_url'] ) ? WCPDC_Settings::clean_store_url( (string) $src['store_url'] ) : '';
		if ( '' === $store_url ) {
			return new WP_Error( 'wcpdc_bad_request', __( 'The store address in this link is not valid.', 'sub-domain-checkout' ) );
		}

		$return_url = isset( $src['return_url'] ) ? esc_url_raw( (string) $src['return_url'], array( 'http', 'https' ) ) : '';
		// The customer is sent back only to the store being connected, never to another site.
		if ( '' === $return_url || ! WCPDC_Settings::same_host( $return_url, $store_url ) ) {
			return new WP_Error( 'wcpdc_bad_request', __( 'The return address does not belong to that store.', 'sub-domain-checkout' ) );
		}

		$challenge = isset( $src['challenge'] ) ? (string) $src['challenge'] : '';
		$state     = isset( $src['state'] ) ? (string) $src['state'] : '';
		$intent    = isset( $src['intent'] ) ? (string) $src['intent'] : '';
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $challenge ) || ! preg_match( '/^[A-Za-z0-9]{16,64}$/', $state ) || ( '' !== $intent && ! preg_match( '/^[A-Za-z0-9]{16,64}$/', $intent ) ) ) {
			return new WP_Error( 'wcpdc_bad_request', __( 'This connection link is incomplete or damaged. Start again from the store.', 'sub-domain-checkout' ) );
		}

		return array(
			'store_url'  => $store_url,
			'currency'   => isset( $src['store_currency'] ) ? strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $src['store_currency'] ) ) : '',
			'name'       => isset( $src['store_name'] ) ? mb_substr( sanitize_text_field( (string) $src['store_name'] ), 0, 100 ) : '',
			'return_url' => $return_url,
			'challenge'  => $challenge,
			'state'      => $state,
			'intent'     => $intent,
		);
	}

	/**
	 * Start the connection from this site: remember an intent and send the admin to the store.
	 *
	 * @param string $store_url Store address typed by the admin.
	 * @return string|WP_Error URL to redirect the browser to.
	 */
	public static function start_remote( $store_url ) {
		$store_url = WCPDC_Settings::clean_store_url( $store_url );
		if ( '' === $store_url ) {
			return new WP_Error( 'wcpdc_bad_url', 'Invalid store URL.' );
		}

		$intent = wp_generate_password( 48, false );
		set_transient( 'wcpdc_intent_' . md5( $intent ), array( 'store' => WCPDC_Settings::normalize( $store_url ) ), self::TTL );

		return add_query_arg(
			array(
				'page'            => 'wcdc-settings',
				'tab'             => 'connection',
				'wcdc_connect_to' => home_url( '/' ),
				'wcdc_intent'     => $intent,
			),
			$store_url . 'wp-admin/admin.php'
		);
	}

	/**
	 * Use up an intent. It is valid once, for the store it was created for.
	 *
	 * @param array $request Parsed request.
	 * @return bool
	 */
	private static function consume_intent( array $request ) {
		if ( '' === $request['intent'] ) {
			return false;
		}
		$key  = 'wcpdc_intent_' . md5( $request['intent'] );
		$data = get_transient( $key );
		delete_transient( $key );

		return is_array( $data ) && isset( $data['store'] ) && WCPDC_Settings::normalize( $request['store_url'] ) === $data['store'];
	}

	/**
	 * Create (or find) the store and return the URL that sends the browser back with a one-time code.
	 *
	 * @param array $request Parsed request.
	 * @return string|WP_Error
	 */
	private static function approve( array $request ) {
		$store = WCPDC_Settings::find_store( $request['store_url'] );
		if ( ! $store ) {
			$store = WCPDC_Settings::add_store( $request['store_url'], $request['name'] );
			if ( is_wp_error( $store ) ) {
				return $store;
			}
		}

		if ( '' !== $request['currency'] ) {
			WCPDC_Settings::note_store_currency( $store['url'], $request['currency'] );
		}

		$code = wp_generate_password( 48, false );
		set_transient(
			'wcpdc_auth_' . md5( $code ),
			array(
				'id'        => WCPDC_Settings::store_id( $store['url'] ),
				'challenge' => $request['challenge'],
				'store'     => WCPDC_Settings::normalize( $request['store_url'] ),
			),
			self::TTL
		);

		return add_query_arg(
			array(
				'wcdc_auth' => $code,
				'state'     => $request['state'],
			),
			$request['return_url']
		);
	}

	/**
	 * Skip the approval screen when the admin already started the connection from this site.
	 */
	public function maybe_auto_approve() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- guarded by a one-time intent created by an admin.
		if ( wp_doing_ajax() || ! isset( $_GET['page'], $_GET['wcpdc_connect'] ) || WCPDC_Settings::PAGE !== sanitize_key( wp_unslash( $_GET['page'] ) ) || ! current_user_can( WCPDC_Settings::CAP ) ) {
			return;
		}
		$request = self::parse( wp_unslash( $_GET ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( is_wp_error( $request ) || ! self::consume_intent( $request ) ) {
			return;
		}

		$url = self::approve( $request );
		if ( ! is_wp_error( $url ) ) {
			wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- host checked against the store being connected.
			exit;
		}
	}

	/**
	 * Admin pressed "Approve and connect".
	 */
	public function handle_approve() {
		if ( ! current_user_can( WCPDC_Settings::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'sub-domain-checkout' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'wcpdc_approve_connect' );

		$request = self::parse( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		if ( is_wp_error( $request ) ) {
			wp_die( esc_html( $request->get_error_message() ), '', array( 'response' => 400 ) );
		}

		$url = self::approve( $request );
		if ( is_wp_error( $url ) ) {
			wp_safe_redirect( WCPDC_Admin::tab_url( 'stores', array( 'msg' => 'bad_url' ) ) );
			exit;
		}

		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- host checked against the store being connected.
		exit;
	}

	/**
	 * Store exchanges its one-time code for the secret.
	 *
	 * @param WP_REST_Request $request Request with auth_code, verifier and store_url.
	 * @return WP_REST_Response|WP_Error
	 */
	public function exchange( WP_REST_Request $request ) {
		$code      = (string) $request->get_param( 'auth_code' );
		$verifier  = (string) $request->get_param( 'verifier' );
		$store_url = (string) $request->get_param( 'store_url' );

		$denied = new WP_Error( 'wcpdc_denied', 'Invalid or expired code.', array( 'status' => 401 ) );

		if ( ! preg_match( '/^[A-Za-z0-9]{48}$/', $code ) || ! preg_match( '/^[A-Za-z0-9]{64}$/', $verifier ) ) {
			return new WP_Error( 'wcpdc_bad_request', 'Malformed request.', array( 'status' => 400 ) );
		}

		// One try only: the code is burnt even if the checks below fail.
		$key  = 'wcpdc_auth_' . md5( $code );
		$data = get_transient( $key );
		delete_transient( $key );

		if ( ! is_array( $data ) || ! hash_equals( (string) $data['challenge'], hash( 'sha256', $verifier ) ) || WCPDC_Settings::normalize( $store_url ) !== $data['store'] ) {
			return $denied;
		}

		$store = WCPDC_Settings::find_store_by_id( $data['id'] );
		if ( ! $store ) {
			return new WP_Error( 'wcpdc_gone', 'Store not found.', array( 'status' => 404 ) );
		}

		return rest_ensure_response(
			array(
				'ok'          => true,
				'payment_url' => home_url( '/' ),
				'secret'      => $store['secret'],
				'site'        => get_bloginfo( 'name' ),
				'currency'    => get_woocommerce_currency(),
				'info'        => WCPDC_Settings::calc_info(),
			)
		);
	}
}
