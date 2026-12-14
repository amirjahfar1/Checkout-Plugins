<?php
/**
 * REST endpoint stores use to test their connection.
 *
 * @package SubDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * POST /wp-json/wcpdc/v1/ping - signed check that a store is registered and shares the secret.
 */
final class WCPDC_Rest {

	/**
	 * Hook into WordPress.
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register routes.
	 */
	public function register_routes() {
		register_rest_route(
			'wcpdc/v1',
			'/ping',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'ping' ),
				// Public on purpose: the request is authenticated by its HMAC signature, not by a WordPress login.
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			'wcpdc/v1',
			'/availability',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'availability' ),
				// Public on purpose: authenticated by its HMAC signature, like the ping.
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			'wcpdc/v1',
			'/status',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'status' ),
				// Public on purpose: authenticated by its HMAC signature, like the ping.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Tell a store whether it is currently accepted here, so it can warn its customers before sending them over.
	 *
	 * @param WP_REST_Request $request Request with a "token" parameter.
	 * @return WP_REST_Response|WP_Error
	 */
	public function availability( WP_REST_Request $request ) {
		if ( WCPDC_Settings::rate_limited( 'availability', 240 ) ) {
			return new WP_Error( 'wcpdc_rate_limited', 'Too many requests.', array( 'status' => 429 ) );
		}

		$token = (string) $request->get_param( 'token' );
		$store = WCPDC_Settings::find_store( WCPDC_Signer::peek( $token, 'origin' ) );
		if ( ! $store ) {
			return new WP_Error( 'wcpdc_unknown_store', 'This store is not registered.', array( 'status' => 404 ) );
		}

		$data = WCPDC_Signer::decode( $token, WCPDC_Settings::store_secrets( $store ) );
		if ( is_wp_error( $data ) || ! isset( $data['action'] ) || 'availability' !== $data['action'] ) {
			return new WP_Error( 'wcpdc_unauthorized', 'Invalid token.', array( 'status' => 401 ) );
		}

		$total   = isset( $data['total'] ) && is_numeric( $data['total'] ) ? (float) $data['total'] : 0.0;
		$message = WCPDC_Rules::refusal( $store, $total, isset( $data['currency'] ) ? strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $data['currency'] ) ) : '' );
		$paused  = '' !== $message;

		return rest_ensure_response(
			array(
				'ok'    => true,
				'token' => WCPDC_Signer::encode(
					array(
						'action'    => 'availability_result',
						'accepting' => ! $paused,
						'message'   => $message,
					),
					$store['secret']
				),
			)
		);
	}

	/**
	 * Tell a store what happened to one of its orders here, so it can catch up if a confirmation was lost.
	 *
	 * @param WP_REST_Request $request Request with a "token" parameter.
	 * @return WP_REST_Response|WP_Error
	 */
	public function status( WP_REST_Request $request ) {
		if ( WCPDC_Settings::rate_limited( 'status', 120 ) ) {
			return new WP_Error( 'wcpdc_rate_limited', 'Too many requests.', array( 'status' => 429 ) );
		}

		$token = (string) $request->get_param( 'token' );
		$store = WCPDC_Settings::find_store( WCPDC_Signer::peek( $token, 'origin' ) );
		if ( ! $store ) {
			return new WP_Error( 'wcpdc_unknown_store', 'This store is not registered.', array( 'status' => 404 ) );
		}

		$data = WCPDC_Signer::decode( $token, WCPDC_Settings::store_secrets( $store ) );
		if ( is_wp_error( $data ) ) {
			return new WP_Error( 'wcpdc_unauthorized', 'Invalid token.', array( 'status' => 401 ) );
		}
		if ( ! isset( $data['action'], $data['order_id'], $data['order_key'] ) || 'status' !== $data['action'] ) {
			return new WP_Error( 'wcpdc_bad_request', 'Unexpected action.', array( 'status' => 400 ) );
		}

		$result = array(
			'action' => 'status_result',
			'state'  => 'unknown',
		);

		$row = WCPDC_Ledger::get_by_ref( WCPDC_Ledger::ref( $store['url'], absint( $data['order_id'] ) ) );
		if ( $row ) {
			$order = (int) $row->order_id ? wc_get_order( (int) $row->order_id ) : false;

			if ( $order && hash_equals( (string) $order->get_meta( '_wcpdc_store_order_key' ), (string) $data['order_key'] ) ) {
				if ( in_array( $row->status, array_merge( WCPDC_Ledger::paid_statuses(), array( 'refunded' ) ), true ) ) {
					$result['state']     = 'paid';
					$result['reference'] = WCPDC_Return_Handler::reference( $order );
					$result['billing']   = $order->get_address( 'billing' );
					$result['shipping']  = $order->get_address( 'shipping' );
				} elseif ( in_array( $row->status, WCPDC_Ledger::group_statuses( 'failed' ), true ) ) {
					$result['state'] = 'failed';
				} elseif ( $order->has_status( 'on-hold' ) ) {
					// Waiting for an offline payment: the store must not remind the customer to pay again.
					$result['state'] = 'on-hold';
				} else {
					$result['state'] = 'pending';
				}
			} elseif ( ! $order ) {
				$result['state'] = 'pending';
			}
		}

		return rest_ensure_response(
			array(
				'ok'    => true,
				'token' => WCPDC_Signer::encode( $result, $store['secret'] ),
			)
		);
	}

	/**
	 * Answer a store's ping with a signed pong.
	 *
	 * @param WP_REST_Request $request Request with a "token" parameter.
	 * @return WP_REST_Response|WP_Error
	 */
	public function ping( WP_REST_Request $request ) {
		if ( WCPDC_Settings::rate_limited( 'ping', 120 ) ) {
			return new WP_Error( 'wcpdc_rate_limited', 'Too many requests.', array( 'status' => 429 ) );
		}

		$token = (string) $request->get_param( 'token' );

		$store = WCPDC_Settings::find_store( WCPDC_Signer::peek( $token, 'origin' ) );
		if ( ! $store ) {
			return new WP_Error( 'wcpdc_unknown_store', 'This store is not registered.', array( 'status' => 404 ) );
		}

		$data = WCPDC_Signer::decode( $token, WCPDC_Settings::store_secrets( $store ) );
		if ( is_wp_error( $data ) ) {
			return new WP_Error( 'wcpdc_unauthorized', 'Invalid token.', array( 'status' => 401 ) );
		}
		if ( ! isset( $data['action'] ) || 'ping' !== $data['action'] ) {
			return new WP_Error( 'wcpdc_bad_request', 'Unexpected action.', array( 'status' => 400 ) );
		}

		// The store tells us its currency, so a mismatch shows up on the Stores tab right away.
		if ( isset( $data['currency'] ) && is_string( $data['currency'] ) ) {
			WCPDC_Settings::note_store_currency( $store['url'], $data['currency'] );
		}

		return rest_ensure_response(
			array(
				'ok'    => true,
				'token' => WCPDC_Signer::encode(
					array(
						'action'   => 'pong',
						'currency' => get_woocommerce_currency(),
						'info'     => WCPDC_Settings::calc_info(),
						'site'     => get_bloginfo( 'name' ),
						'version'  => WCPDC_VERSION,
					),
					$store['secret']
				),
			)
		);
	}
}
