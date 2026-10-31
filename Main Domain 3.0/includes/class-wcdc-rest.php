<?php
/**
 * REST endpoint the payment domain calls to confirm payments.
 *
 * @package MainDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * POST /wp-json/wcdc/v1/notify - signed, server-to-server payment confirmation.
 *
 * This is what completes the order even if the customer closes the browser before returning.
 */
final class WCDC_Rest {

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
			'wcdc/v1',
			'/notify',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'notify' ),
				// Public on purpose: the request is authenticated by its HMAC signature, not by a WordPress login.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Handle a notification.
	 *
	 * @param WP_REST_Request $request Request with a "token" parameter.
	 * @return WP_REST_Response|WP_Error
	 */
	public function notify( WP_REST_Request $request ) {
		if ( WCDC_Settings::rate_limited( 'notify', 240 ) ) {
			return new WP_Error( 'wcdc_rate_limited', 'Too many requests.', array( 'status' => 429 ) );
		}

		$token = (string) $request->get_param( 'token' );

		$data = WCDC_Signer::decode( $token, WCDC_Settings::secrets() );
		if ( is_wp_error( $data ) ) {
			WCDC_Plugin::log_throttled( 'Rejected notification: ' . $data->get_error_message() );
			return new WP_Error( 'wcdc_unauthorized', 'Invalid token.', array( 'status' => 401 ) );
		}

		if ( ! isset( $data['action'], $data['order_id'], $data['order_key'] ) || 'notify' !== $data['action'] ) {
			return new WP_Error( 'wcdc_bad_request', 'Missing fields.', array( 'status' => 400 ) );
		}

		// The same token delivered twice (a retry after a lost response) is answered, not re-applied.
		if ( ! WCDC_Signer::claim( $data ) ) {
			return rest_ensure_response(
				array(
					'ok'        => true,
					'duplicate' => true,
				)
			);
		}

		$order = wc_get_order( absint( $data['order_id'] ) );
		if ( ! $order || ! hash_equals( $order->get_order_key(), (string) $data['order_key'] ) ) {
			return new WP_Error( 'wcdc_not_found', 'Order not found.', array( 'status' => 404 ) );
		}

		$result = WCDC_Order_Sync::apply( $order, $data );
		if ( is_wp_error( $result ) ) {
			WCDC_Plugin::log( sprintf( 'Notification for order %d not applied: %s', $order->get_id(), $result->get_error_message() ) );
			return $result;
		}

		return rest_ensure_response(
			array(
				'ok'      => true,
				'outcome' => $result,
				'status'  => $order->get_status(),
			)
		);
	}
}
