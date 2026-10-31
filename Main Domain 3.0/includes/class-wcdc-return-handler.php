<?php
/**
 * Handles the customer coming back from the payment domain.
 *
 * @package MainDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Verifies the signed return token (POSTed by the payment domain) and completes or fails the order.
 */
final class WCDC_Return_Handler {

	/**
	 * Hook into WordPress.
	 */
	public function register() {
		add_action( 'template_redirect', array( $this, 'maybe_handle_return' ), 5 );
	}

	/**
	 * Process a POST of wcdc_action=return with a signed wcdc_token.
	 */
	public function maybe_handle_return() {
		// The signed token is the authentication here, a nonce cannot exist for a cross-site return.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( ! isset( $_SERVER['REQUEST_METHOD'], $_POST['wcdc_action'], $_POST['wcdc_token'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] || 'return' !== sanitize_key( wp_unslash( $_POST['wcdc_action'] ) ) ) {
			return;
		}
		$token = sanitize_text_field( wp_unslash( $_POST['wcdc_token'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$data = WCDC_Signer::decode( $token, WCDC_Settings::secrets() );
		if ( is_wp_error( $data ) ) {
			WCDC_Plugin::log_throttled( 'Rejected return request: ' . $data->get_error_message() );
			$this->bail( __( 'We could not verify your payment return. Please contact us if you were charged.', 'main-domain-checkout' ) );
		}

		if ( ! isset( $data['action'], $data['order_id'], $data['order_key'] ) || 'return' !== $data['action'] ) {
			WCDC_Plugin::log( 'Rejected return request: missing fields.' );
			$this->bail( __( 'We could not verify your payment return. Please contact us if you were charged.', 'main-domain-checkout' ) );
		}

		$order = wc_get_order( absint( $data['order_id'] ) );
		if ( ! $order || ! hash_equals( $order->get_order_key(), (string) $data['order_key'] ) ) {
			WCDC_Plugin::log( 'Rejected return request: unknown order or key mismatch.' );
			$this->bail( __( 'We could not find your order. Please contact us if you were charged.', 'main-domain-checkout' ) );
		}

		// Reloading or pressing Back re-posts the same token. Applying it again is harmless.
		$result = WCDC_Order_Sync::apply( $order, $data );
		if ( is_wp_error( $result ) ) {
			WCDC_Plugin::log( sprintf( 'Return for order %d not applied: %s', $order->get_id(), $result->get_error_message() ) );
			$this->bail( __( 'This order can no longer be paid.', 'main-domain-checkout' ) );
		}

		// apply() works on a fresh copy of the order, so judge by its outcome, not by this (older) object.
		if ( in_array( $result, array( 'paid', 'already-paid' ), true ) ) {
			wp_safe_redirect( $order->get_checkout_order_received_url(), 303 );
			exit;
		}

		// Failed: send the customer straight back to the payment domain to try again. The store's own pay page
		// would run whatever other gateway is enabled here, which is not what the customer chose.
		wp_safe_redirect( WCDC_Checkout::get_redirect_url( $order ), 303 );
		exit;
	}

	/**
	 * Stop with a plain message and a way back.
	 *
	 * @param string $message Message.
	 */
	private function bail( $message ) {
		wp_die(
			'<p>' . esc_html( $message ) . '</p><p><a href="' . esc_url( wc_get_cart_url() ) . '">' . esc_html__( 'Back to cart', 'main-domain-checkout' ) . '</a></p>',
			esc_html__( 'Payment', 'main-domain-checkout' ),
			array( 'response' => 400 )
		);
	}
}
