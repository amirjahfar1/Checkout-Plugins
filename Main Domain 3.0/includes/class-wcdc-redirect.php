<?php
/**
 * Opens the hand-off to the payment domain.
 *
 * @package MainDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Handles ?wcdc_go=ORDER_ID&key=ORDER_KEY by POSTing a freshly signed token to the payment domain.
 */
final class WCDC_Redirect {

	/**
	 * Hook into WordPress.
	 */
	public function register() {
		add_action( 'template_redirect', array( $this, 'maybe_go' ), 1 );
		add_action( 'template_redirect', array( $this, 'maybe_resume_from_pay_page' ), 2 );
	}

	/**
	 * "Pay" links (My account, order emails) open the store's pay page, which cannot take this payment. Send orders
	 * that went to the payment site back there.
	 */
	public function maybe_resume_from_pay_page() {
		if ( ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'order-pay' ) || ! WCDC_Settings::is_configured() || WCDC_Settings::payment_currency_mismatch() ) {
			return;
		}

		$key   = isset( $_GET['key'] ) ? wc_clean( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the order key is the credential.
		$order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );
		if ( ! $order || '' === $key || ! hash_equals( $order->get_order_key(), (string) $key ) ) {
			return;
		}
		if ( '' === $order->get_meta( '_wcdc_redirected_at' ) || ! $order->has_status( array( 'pending', 'failed' ) ) ) {
			return;
		}
		// With the separate payment method, a customer who switched to another one keeps the normal pay page.
		if ( 'yes' === WCDC_Settings::get( 'use_custom_gateway' ) && 'wcdc_gateway' !== $order->get_payment_method() ) {
			return;
		}

		wp_safe_redirect( WCDC_Checkout::get_redirect_url( $order ) );
		exit;
	}

	/**
	 * Send the customer to the payment domain for the order named in the link.
	 */
	public function maybe_go() {
		// The order key in the link is the credential, like WooCommerce's own pay and thank-you links.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['wcdc_go'], $_GET['key'] ) ) {
			return;
		}
		$order_id = absint( $_GET['wcdc_go'] );
		$key      = wc_clean( wp_unslash( $_GET['key'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$order = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order || '' === $key || ! hash_equals( $order->get_order_key(), (string) $key ) ) {
			$this->back_to_cart( __( 'We could not find your order. Please try again.', 'main-domain-checkout' ) );
		}

		if ( $order->is_paid() ) {
			wp_safe_redirect( $order->get_checkout_order_received_url() );
			exit;
		}
		// WooCommerce cancelled it for not being paid in time, and the customer has now come back to pay.
		if ( $order->has_status( 'cancelled' ) && $order->get_meta( '_wcdc_auto_cancelled' ) && $order->get_date_created() && $order->get_date_created()->getTimestamp() > time() - 3 * DAY_IN_SECONDS ) {
			$order->delete_meta_data( '_wcdc_auto_cancelled' );
			$order->update_status( 'pending', __( 'Reopened: the customer came back to pay.', 'main-domain-checkout' ) );
		}
		if ( WCDC_Settings::payment_currency_mismatch() ) {
			WCDC_Plugin::log( 'Not sending the customer to the payment site: its currency differs from this store\'s.' );
			$this->back_to_cart( __( 'Payment is temporarily unavailable. Please contact us.', 'main-domain-checkout' ) );
		}
		$refusal = WCDC_Settings::refusal_from_payment_site( (float) $order->get_total(), (string) $order->get_currency() );
		if ( $refusal ) {
			$this->back_to_cart( $refusal['message'] );
		}
		if ( ! WCDC_Settings::is_configured() || ! $order->has_status( array( 'pending', 'failed', 'on-hold' ) ) ) {
			$this->back_to_cart( __( 'This order cannot be paid right now. Please contact us.', 'main-domain-checkout' ) );
		}

		$token = WCDC_Signer::encode( WCDC_Checkout::build_payload( $order ), WCDC_Settings::get( 'shared_secret' ) );

		if ( '' === $order->get_meta( '_wcdc_redirected_at' ) ) {
			$order->add_order_note( __( 'Customer sent to the payment domain.', 'main-domain-checkout' ) );
		}
		$order->update_meta_data( '_wcdc_redirected_at', time() );
		$order->save();

		WCDC_Post_Page::render(
			WCDC_Settings::get( 'payment_url' ),
			array(
				'wcdc_action' => 'checkout',
				'wcdc_token'  => $token,
			),
			__( 'Redirecting to secure payment…', 'main-domain-checkout' ),
			wc_get_cart_url(),
			__( 'Back to cart', 'main-domain-checkout' ),
			WCDC_Settings::brand()
		);
	}

	/**
	 * Show a notice and go back to the cart.
	 *
	 * @param string $message Notice text.
	 */
	private function back_to_cart( $message ) {
		wc_add_notice( $message, 'error' );
		wp_safe_redirect( wc_get_cart_url() );
		exit;
	}
}
