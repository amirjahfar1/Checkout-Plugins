<?php
/**
 * Checkout side: button text, loader, and the hand-off URL.
 *
 * @package MainDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Handles everything that happens before the customer leaves for the payment domain.
 */
final class WCDC_Checkout {

	/**
	 * Hook into WordPress and WooCommerce.
	 */
	public function register() {
		add_filter( 'woocommerce_order_button_text', array( $this, 'order_button_text' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'the_content', array( $this, 'show_notice_on_cart_and_checkout' ), 5 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'block_store_api_when_not_accepting' ), 5, 2 );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'block_when_not_accepting' ), 20, 2 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'redirect_classic_checkout' ), 20, 3 );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( $this, 'render_admin_order_info' ) );
	}

	/**
	 * Custom place-order button text.
	 *
	 * @param string $text Default text.
	 * @return string
	 */
	public function order_button_text( $text ) {
		$custom = WCDC_Settings::get( 'button_text' );
		return '' !== $custom ? $custom : $text;
	}

	/**
	 * Load the redirect loader on the classic checkout.
	 */
	public function enqueue_assets() {
		if ( 'yes' !== WCDC_Settings::get( 'show_loader' ) || ! WCDC_Settings::is_configured() ) {
			return;
		}
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() ) {
			return;
		}

		wp_enqueue_style( 'wcdc-checkout', WCDC_URL . 'assets/css/checkout.css', array(), WCDC_VERSION );
		// The block checkout reports its progress through wp.data, so the loader can follow it.
		$deps = array( 'jquery' );
		if ( function_exists( 'has_block' ) && has_block( 'woocommerce/checkout' ) ) {
			$deps[] = 'wp-data';
		}
		wp_enqueue_script( 'wcdc-checkout', WCDC_URL . 'assets/js/checkout.js', $deps, WCDC_VERSION, true );
		wp_localize_script(
			'wcdc-checkout',
			'wcdcCheckout',
			array(
				'message' => __( 'Redirecting to payment page…', 'main-domain-checkout' ),
			)
		);
	}

	/**
	 * Say it at the top of the cart and checkout pages when the payment site is not accepting this store's payments,
	 * so the customer knows before filling anything in. Works for the classic and the block pages.
	 *
	 * @param string $content Page content.
	 * @return string
	 */
	public function show_notice_on_cart_and_checkout( $content ) {
		if ( is_admin() || ! in_the_loop() || ! is_main_query() || ! WCDC_Settings::is_configured() || ! function_exists( 'is_checkout' ) || ! ( is_cart() || ( is_checkout() && ! is_order_received_page() ) ) ) {
			return $content;
		}

		$refusal = WCDC_Settings::refusal_from_payment_site( WC()->cart ? (float) WC()->cart->get_total( 'edit' ) : 0.0, get_woocommerce_currency() );
		if ( ! $refusal ) {
			return $content;
		}

		return '<div class="woocommerce-error wcdc-notice" role="alert" style="margin:0 0 1.5em;padding:12px 16px;list-style:none;">' . esc_html( $refusal['message'] ) . '</div>' . $content;
	}

	/**
	 * Block checkout: refuse the order before it is created, with the same message.
	 *
	 * @param WC_Order        $order   Order.
	 * @param WP_REST_Request $request Checkout request.
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When the payment site is not accepting this payment.
	 */
	public function block_store_api_when_not_accepting( $order, $request ) {
		if ( ! class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) || ! WCDC_Settings::is_configured() || ! $order instanceof WC_Order ) {
			return;
		}
		$method = is_object( $request ) && method_exists( $request, 'get_param' ) ? (string) $request->get_param( 'payment_method' ) : '';
		if ( 'wcdc_gateway' !== $method ) {
			return;
		}

		$refusal = WCDC_Settings::refusal_from_payment_site( (float) $order->get_total(), (string) $order->get_currency() );
		if ( $refusal ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'wcdc_not_accepting', esc_html( $refusal['message'] ), 400 );
		}
	}

	/**
	 * Tell the customer before the order is created when the payment site is not accepting payments for this store.
	 *
	 * @param array    $data   Posted checkout data.
	 * @param WP_Error $errors Validation errors.
	 */
	public function block_when_not_accepting( $data, $errors ) {
		if ( 'yes' === WCDC_Settings::get( 'use_custom_gateway' ) || ! WCDC_Settings::is_configured() ) {
			return;
		}
		$refusal = WCDC_Settings::refusal_from_payment_site( WC()->cart ? (float) WC()->cart->get_total( 'edit' ) : 0.0, get_woocommerce_currency() );
		if ( $refusal ) {
			$errors->add( 'wcdc_not_accepting', $refusal['message'] );
		}
	}

	/**
	 * Redirect every classic-checkout order when the custom gateway is not used.
	 *
	 * @param int      $order_id    Order ID.
	 * @param array    $posted_data Posted checkout data.
	 * @param WC_Order $order       Order.
	 */
	public function redirect_classic_checkout( $order_id, $posted_data = array(), $order = null ) {
		if ( 'yes' === WCDC_Settings::get( 'use_custom_gateway' ) || ! WCDC_Settings::is_configured() || WCDC_Settings::payment_currency_mismatch() ) {
			return;
		}

		// Only the classic checkout AJAX request can answer with this JSON shape.
		if ( ! isset( $_GET['wc-ajax'] ) || 'checkout' !== sanitize_key( wp_unslash( $_GET['wc-ajax'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order || ! $order->needs_payment() ) {
			return;
		}

		wp_send_json(
			array(
				'result'   => 'success',
				'redirect' => self::get_redirect_url( $order ),
			)
		);
	}

	/**
	 * URL that sends the customer to the payment domain.
	 *
	 * It is a short link on this site. When opened it builds a fresh signed token and POSTs the
	 * customer on, so no order data ever appears in a URL.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function get_redirect_url( WC_Order $order ) {
		return add_query_arg(
			array(
				'wcdc_go' => $order->get_id(),
				'key'     => $order->get_order_key(),
			),
			home_url( '/' )
		);
	}

	/**
	 * Data the payment domain needs to charge the customer.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function build_payload( WC_Order $order ) {
		$items = array();

		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$product  = $item->get_product();
			$quantity = max( 1, (int) $item->get_quantity() );

			// Everything the customer chose for this line: variation attributes and any option or add-on a plugin saved.
			$meta = array();
			foreach ( $item->get_formatted_meta_data() as $entry ) {
				if ( count( $meta ) >= 40 ) {
					break;
				}
				$meta[] = array(
					'key'   => mb_substr( wp_strip_all_tags( (string) $entry->display_key ), 0, 200 ),
					'value' => mb_substr( trim( wp_strip_all_tags( (string) $entry->display_value ) ), 0, 1000 ),
				);
			}

			$items[] = array(
				'meta'         => $meta,
				'product_id'   => $item->get_product_id(),
				'variation_id' => $item->get_variation_id(),
				'name'         => $item->get_name(),
				'sku'          => $product ? $product->get_sku() : '',
				'quantity'     => $quantity,
				'unit_price'   => wc_format_decimal( $item->get_subtotal() / $quantity ),
			);
		}

		$payload = array(
			'v'              => 2,
			'action'         => 'checkout',
			'origin'         => home_url( '/' ),
			'return_url'     => home_url( '/' ),
			'cart_url'       => wc_get_cart_url(),
			'notify_url'     => rest_url( 'wcdc/v1/notify' ),
			'order_id'       => $order->get_id(),
			'order_key'      => $order->get_order_key(),
			'currency'       => $order->get_currency(),
			'items'          => $items,
			'coupons'        => $order->get_coupon_codes(),
			'discount_total' => wc_format_decimal( $order->get_discount_total() ),
			'shipping_total' => wc_format_decimal( $order->get_shipping_total() ),
			'shipping_tax'   => wc_format_decimal( $order->get_shipping_tax() ),
			'total'          => wc_format_decimal( $order->get_total() ),
			'brand'          => WCDC_Settings::brand(),
		);

		if ( 'yes' === WCDC_Settings::get( 'send_customer_data' ) ) {
			$payload['billing']  = $order->get_address( 'billing' );
			$payload['shipping'] = $order->get_address( 'shipping' );
		}

		/**
		 * Filter the data sent to the payment domain.
		 *
		 * @param array    $payload Payload.
		 * @param WC_Order $order   Order.
		 */
		return apply_filters( 'wcdc_checkout_payload', $payload, $order );
	}

	/**
	 * Show the payment reference on the order screen.
	 *
	 * @param WC_Order $order Order.
	 */
	public function render_admin_order_info( $order ) {
		$reference = $order->get_meta( '_wcdc_payment_reference' );
		if ( '' === $reference ) {
			return;
		}
		printf(
			'<p class="form-field form-field-wide"><strong>%s</strong> %s</p>',
			esc_html__( 'Payment domain reference:', 'main-domain-checkout' ),
			esc_html( $reference )
		);
	}
}
