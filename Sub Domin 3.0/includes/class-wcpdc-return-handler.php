<?php
/**
 * Sends the customer back to the store after payment.
 *
 * @package SubDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Watches the order-received page and returns the customer with a signed result, POSTed to the store.
 */
final class WCPDC_Return_Handler {

	/**
	 * Hook into WordPress.
	 */
	public function register() {
		add_action( 'template_redirect', array( $this, 'maybe_return' ), 5 );
	}

	/**
	 * On the order-received page, send paid (or failed) store orders back to their store.
	 */
	public function maybe_return() {
		if ( ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'order-received' ) ) {
			return;
		}

		$order_id = absint( get_query_var( 'order-received' ) );
		$key      = isset( $_GET['key'] ) ? wc_clean( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the order key is the credential.
		$order    = $order_id ? wc_get_order( $order_id ) : false;

		if ( ! $order || '' === $key || ! hash_equals( $order->get_order_key(), (string) $key ) ) {
			return;
		}

		if ( '' === $order->get_meta( '_wcpdc_store_url' ) ) {
			return;
		}

		if ( $order->is_paid() ) {
			self::send_back( $order, 'paid' );
		} elseif ( $order->has_status( array( 'failed', 'cancelled' ) ) ) {
			self::send_back( $order, 'failed' );
		}
		// Anything else (on-hold, pending) is still being paid: show the normal thank-you page.
	}

	/**
	 * POST a signed result to the store. Stops the request when it can.
	 *
	 * @param WC_Order $order  Payment-domain order.
	 * @param string   $status paid|failed.
	 */
	public static function send_back( WC_Order $order, $status ) {
		$store = WCPDC_Settings::find_store( $order->get_meta( '_wcpdc_store_url' ) );
		if ( ! $store ) {
			WCPDC_Plugin::log( sprintf( 'Cannot return order %d: its store is no longer registered.', $order->get_id() ) );
			return;
		}

		$return_url = esc_url_raw( (string) $order->get_meta( '_wcpdc_return_url' ), array( 'http', 'https' ) );
		if ( '' === $return_url || ! WCPDC_Settings::same_host( $return_url, $store['url'] ) ) {
			$return_url = $store['url'];
		}

		$status  = 'paid' === $status ? 'paid' : 'failed';
		$payload = array(
			'action'    => 'return',
			'event'     => $status,
			'status'    => $status,
			'order_id'  => (int) $order->get_meta( '_wcpdc_store_order_id' ),
			'order_key' => (string) $order->get_meta( '_wcpdc_store_order_key' ),
			'reference' => self::reference( $order ),
		);

		// The customer may have corrected their details on the payment page, so the store gets the final ones.
		if ( 'paid' === $status ) {
			$payload['billing']  = $order->get_address( 'billing' );
			$payload['shipping'] = $order->get_address( 'shipping' );
		}

		$token = WCPDC_Signer::encode( $payload, $store['secret'] );

		if ( '' === $order->get_meta( '_wcpdc_returned_at' ) ) {
			$order->update_meta_data( '_wcpdc_returned_at', time() );
			$order->add_order_note( __( 'Customer sent back to the store.', 'sub-domain-checkout' ) );
			$order->save();
		}

		WCPDC_Handoff::clear();

		$brand = $order->get_meta( '_wcpdc_brand' );
		$name  = is_array( $brand ) && ! empty( $brand['name'] ) ? (string) $brand['name'] : (string) wp_parse_url( $store['url'], PHP_URL_HOST );
		if ( is_array( $brand ) && ! empty( $brand['hide_name'] ) ) {
			$name = __( 'the store', 'sub-domain-checkout' );
		}

		WCPDC_Post_Page::render(
			$return_url,
			array(
				'wcdc_action' => 'return',
				'wcdc_token'  => $token,
			),
			/* translators: %s: store name. */
			sprintf( __( 'Returning to %s…', 'sub-domain-checkout' ), $name ),
			$store['url'],
			/* translators: %s: store name. */
			sprintf( __( 'Return to %s', 'sub-domain-checkout' ), $name )
		);
	}

	/**
	 * Payment reference: the gateway's transaction ID, or this site's order number.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function reference( WC_Order $order ) {
		$reference = $order->get_transaction_id();
		return '' !== $reference ? $reference : (string) $order->get_order_number();
	}
}
