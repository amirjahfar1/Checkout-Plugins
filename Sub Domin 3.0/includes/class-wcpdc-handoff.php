<?php
/**
 * Receives a signed checkout from a store site and turns it into a cart.
 *
 * @package SubDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds the cart from a verified store payload and keeps its totals exactly as the store calculated them.
 */
final class WCPDC_Handoff {

	const SESSION_KEY = 'wcpdc_handoff';
	const RESUME_KEY  = 'wcpdc_resume';
	const MAX_AGE     = 7200;

	/**
	 * Address fields copied to the customer.
	 *
	 * @var string[]
	 */
	private static $address_fields = array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'email', 'phone' );

	/**
	 * Hook into WordPress and WooCommerce.
	 */
	public function register() {
		add_action( 'template_redirect', array( $this, 'maybe_start' ), 5 );
		add_action( 'template_redirect', array( $this, 'redirect_cart_page' ), 6 );
		add_action( 'template_redirect', array( $this, 'resume_at_store' ), 7 );
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'apply_item_prices' ), 20 );
		add_action( 'woocommerce_cart_calculate_fees', array( $this, 'add_fees' ) );
		add_filter( 'woocommerce_cart_item_name', array( $this, 'cart_item_name' ), 10, 2 );
		add_filter( 'woocommerce_get_item_data', array( $this, 'item_data' ), 20, 2 );
		add_filter( 'woocommerce_currency', array( $this, 'store_currency' ), 99 );
		add_filter( 'wc_get_price_decimals', array( $this, 'store_decimals' ), 99 );
		add_filter( 'woocommerce_get_cart_item_from_session', array( $this, 'restore_item_from_session' ), 20, 2 );
		add_action( 'woocommerce_cart_loaded_from_session', array( $this, 'drop_expired_cart' ) );
		add_action( 'woocommerce_add_to_cart', array( $this, 'leave_for_own_shopping' ), 10, 6 );
		add_filter( 'woocommerce_can_reduce_order_stock', array( $this, 'skip_stock_reduction' ), 10, 2 );
		add_filter( 'woocommerce_checkout_registration_enabled', array( $this, 'no_signup' ) );
		add_filter( 'woocommerce_checkout_registration_required', array( $this, 'no_signup' ) );
		add_filter( 'pre_option_woocommerce_enable_signup_and_login_from_checkout', array( $this, 'signup_option_off' ) );
		add_filter( 'pre_option_woocommerce_enable_guest_checkout', array( $this, 'guest_option_on' ) );
		add_filter( 'woocommerce_cart_needs_shipping', array( $this, 'disable_shipping' ) );
		add_filter( 'woocommerce_coupons_enabled', array( $this, 'disable_coupons' ) );
		add_filter( 'woocommerce_checkout_get_value', array( $this, 'prefill_value' ), 10, 2 );
		add_filter( 'woocommerce_cart_needs_shipping_address', array( $this, 'needs_shipping_address' ) );
		add_filter( 'woocommerce_ship_to_different_address_checked', array( $this, 'ship_to_different_checked' ) );
		add_action( 'template_redirect', array( $this, 'redirect_failed_pay_page' ), 6 );
		add_filter( 'woocommerce_get_cart_url', array( $this, 'filter_cart_url' ), 99 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'tag_order' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'tag_order' ), 10, 1 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'name_order_item' ), 10, 3 );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( $this, 'render_admin_order_info' ) );
		add_filter( 'body_class', array( $this, 'body_class' ) );
		add_action( 'woocommerce_checkout_before_customer_details', array( $this, 'render_details_summary' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * The active handoff for this visitor, if any.
	 *
	 * @return array|null
	 */
	public static function get() {
		if ( ! function_exists( 'WC' ) || ! WC()->session || ! WC()->cart ) {
			return null;
		}

		$handoff = WC()->session->get( self::SESSION_KEY );
		if ( ! is_array( $handoff ) || empty( $handoff['created'] ) || time() - (int) $handoff['created'] > self::MAX_AGE ) {
			return null;
		}
		if ( WC()->cart->is_empty() ) {
			return null;
		}

		return $handoff;
	}

	/**
	 * A cart of store items must never outlive its hand-off. Without the hand-off the discount, shipping and tax
	 * lines are gone and the customer would be charged the wrong amount for an order the store never hears about.
	 *
	 * @param WC_Cart $cart Cart just loaded from the session.
	 */
	public function drop_expired_cart( $cart ) {
		if ( ! $cart instanceof WC_Cart || ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}

		$has_store_items = false;
		foreach ( $cart->get_cart() as $cart_item ) {
			if ( ! empty( $cart_item['wcpdc_item'] ) ) {
				$has_store_items = true;
				break;
			}
		}
		if ( ! $has_store_items ) {
			return;
		}

		$handoff = WC()->session->get( self::SESSION_KEY );
		if ( ! is_array( $handoff ) || empty( $handoff['created'] ) || time() - (int) $handoff['created'] > self::MAX_AGE ) {
			$cart->empty_cart( false );
			self::clear();
			// The store can start this payment again with a fresh link.
			if ( is_array( $handoff ) && ! empty( $handoff['store_url'] ) && ! empty( $handoff['order_id'] ) && ! empty( $handoff['order_key'] ) ) {
				WC()->session->set(
					self::RESUME_KEY,
					add_query_arg(
						array(
							'wcdc_go' => (int) $handoff['order_id'],
							'key'     => rawurlencode( $handoff['order_key'] ),
						),
						trailingslashit( $handoff['store_url'] )
					)
				);
			}
		}
	}

	/**
	 * A customer who left and came back after the hand-off expired would find an empty checkout on a site they do not
	 * know. Send them to their store once, which brings them straight back with the same order.
	 */
	public function resume_at_store() {
		if ( ! function_exists( 'is_checkout' ) || ! ( is_checkout() || is_cart() ) || is_wc_endpoint_url() || ! WC()->session || ! WC()->cart || ! WC()->cart->is_empty() ) {
			return;
		}
		$url = WC()->session->get( self::RESUME_KEY );
		if ( ! is_string( $url ) || '' === $url ) {
			return;
		}
		WC()->session->set( self::RESUME_KEY, null );
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- address of the registered store.
		exit;
	}

	/**
	 * A visitor who came from a store and then adds one of this site's own products is shopping here now: take the
	 * store's items out and end the hand-off, so the two are never paid together and this checkout behaves normally.
	 *
	 * @param string $key            Cart item key.
	 * @param int    $product_id     Product ID.
	 * @param int    $quantity       Quantity.
	 * @param int    $variation_id   Variation ID.
	 * @param array  $variation      Variation attributes.
	 * @param array  $cart_item_data Extra cart item data.
	 */
	public function leave_for_own_shopping( $key, $product_id, $quantity, $variation_id, $variation, $cart_item_data ) {
		if ( ! empty( $cart_item_data['wcpdc_item'] ) || ! WC()->session || ! is_array( WC()->session->get( self::SESSION_KEY ) ) ) {
			return;
		}

		foreach ( WC()->cart->get_cart() as $item_key => $cart_item ) {
			if ( ! empty( $cart_item['wcpdc_item'] ) ) {
				WC()->cart->remove_cart_item( $item_key );
			}
		}
		self::clear();
		// The unpaid store order must not be reused for this site's own purchase.
		WC()->session->set( 'order_awaiting_payment', null );
	}

	/**
	 * Zero-decimal currencies (no cents), which must not be shown or charged with decimals.
	 *
	 * @var string[]
	 */
	const ZERO_DECIMAL = array( 'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF' );

	/**
	 * While a store's customer checks out here, this site works in the store's currency (per visitor, not site-wide).
	 *
	 * @param string $currency Site currency.
	 * @return string
	 */
	public function store_currency( $currency ) {
		$handoff = self::get();
		return ( $handoff && ! empty( $handoff['currency'] ) ) ? $handoff['currency'] : $currency;
	}

	/**
	 * Decimals for the store's currency.
	 *
	 * @param int $decimals Site setting.
	 * @return int
	 */
	public function store_decimals( $decimals ) {
		$handoff = self::get();
		if ( $handoff && ! empty( $handoff['currency'] ) && in_array( $handoff['currency'], self::ZERO_DECIMAL, true ) ) {
			return 0;
		}
		return $decimals;
	}

	/**
	 * The items are the store's, not this site's stock, so paying here must not reduce this site's inventory.
	 *
	 * @param bool     $can   Whether stock may be reduced.
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public function skip_stock_reduction( $can, $order ) {
		return ( $order instanceof WC_Order && '' !== $order->get_meta( '_wcpdc_store_url' ) ) ? false : $can;
	}

	/**
	 * No accounts are created for store customers (that would also email them from this site).
	 *
	 * @param bool $value Current value.
	 * @return bool
	 */
	public function no_signup( $value ) {
		return self::get() ? false : $value;
	}

	/**
	 * Same, for the option the block checkout reads.
	 *
	 * @param mixed $pre Pre-filter value (false to use the stored option).
	 * @return mixed
	 */
	public function signup_option_off( $pre ) {
		return self::get() ? 'no' : $pre;
	}

	/**
	 * Store customers always check out as guests.
	 *
	 * @param mixed $pre Pre-filter value (false to use the stored option).
	 * @return mixed
	 */
	public function guest_option_on( $pre ) {
		return self::get() ? 'yes' : $pre;
	}

	/**
	 * Add values to the active hand-off (for example the gateway chosen by load balancing).
	 *
	 * @param array $extra Values to merge.
	 */
	public static function remember( array $extra ) {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		$handoff = WC()->session->get( self::SESSION_KEY );
		if ( is_array( $handoff ) ) {
			WC()->session->set( self::SESSION_KEY, array_merge( $handoff, $extra ) );
		}
	}

	/**
	 * Forget the handoff (after the customer has been sent back).
	 */
	public static function clear() {
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( self::SESSION_KEY, null );
			WC()->session->set( self::RESUME_KEY, null );
		}
	}

	/**
	 * Handle a POST of wcdc_action=checkout with a signed wcdc_token, sent by a store site to any page.
	 */
	public function maybe_start() {
		// The signed token is the authentication here, a nonce cannot exist for a cross-site request.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( ! isset( $_SERVER['REQUEST_METHOD'], $_POST['wcdc_action'], $_POST['wcdc_token'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] || 'checkout' !== sanitize_key( wp_unslash( $_POST['wcdc_action'] ) ) ) {
			return;
		}
		$token = sanitize_text_field( wp_unslash( $_POST['wcdc_token'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( WCPDC_Settings::rate_limited( 'handoff', 60 ) ) {
			$this->refuse( 'Too many checkout requests from one address.' );
		}

		$store = WCPDC_Settings::find_store( WCPDC_Signer::peek( $token, 'origin' ) );
		if ( ! $store ) {
			$this->refuse( 'Unknown store.' );
		}
		if ( WCPDC_Rules::is_paused( $store ) ) {
			WCPDC_Plugin::log( 'A customer of a paused store tried to pay.', 'info' );
			$this->unavailable( WCPDC_Settings::pause_message( $store ), $store['url'] );
		}

		$data = WCPDC_Signer::decode( $token, WCPDC_Settings::store_secrets( $store ) );
		if ( is_wp_error( $data ) ) {
			$this->refuse( 'Checkout token rejected: ' . $data->get_error_message(), 'wcpdc_expired' === $data->get_error_code() );
		}

		$checkout = $this->validate( $data, $store );
		if ( is_wp_error( $checkout ) ) {
			$this->refuse( $checkout->get_error_message() );
		}

		WCPDC_Ledger::record_started( $store, $checkout );

		// A store order that is already paid must never be charged twice.
		$existing = $this->find_existing_order( $store, $checkout['order_id'], $checkout['order_key'] );
		if ( $existing && $existing->is_paid() ) {
			WCPDC_Return_Handler::send_back( $existing, 'paid' );
		}
		// Waiting for an offline payment: show that order instead of starting another.
		if ( $existing && $existing->has_status( 'on-hold' ) ) {
			wp_safe_redirect( $existing->get_checkout_order_received_url() );
			exit;
		}

		// Order size, volume limits and gateway limits of this store.
		$refusal = WCPDC_Rules::refusal( $store, $checkout['total'], $checkout['currency'] );
		if ( '' !== $refusal ) {
			WCPDC_Plugin::log( 'A store payment was turned away by its rules: ' . $refusal, 'info' );
			$this->unavailable( $refusal, $store['url'] );
		}

		if ( ! WC()->cart ) {
			wc_load_cart();
		}
		WC()->session->set_customer_session_cookie( true );

		$error = $this->build_cart( $checkout, $store );
		if ( is_wp_error( $error ) ) {
			$this->refuse( $error->get_error_message() );
		}

		$this->fill_customer( $checkout );

		// "attempted" means the customer already tried to pay, so the details form must stay visible and editable.
		WC()->session->set(
			self::SESSION_KEY,
			array_merge(
				$checkout,
				array(
					'created'   => time(),
					'attempted' => (bool) $existing,
				)
			)
		);

		// Retrying: let WooCommerce reuse the unpaid order instead of creating a duplicate.
		if ( $existing && $existing->has_status( array( 'pending', 'failed' ) ) ) {
			WC()->session->set( 'order_awaiting_payment', $existing->get_id() );
		}

		wp_safe_redirect( wc_get_checkout_url() );
		exit;
	}

	/**
	 * Check the payload shape and clean every value we will use.
	 *
	 * @param array $data  Verified payload.
	 * @param array $store Registered store.
	 * @return array|WP_Error
	 */
	private function validate( array $data, array $store ) {
		if ( ! isset( $data['action'], $data['order_id'], $data['order_key'], $data['currency'], $data['total'] ) || 'checkout' !== $data['action'] ) {
			return new WP_Error( 'wcpdc_invalid', 'Checkout payload is missing required fields.' );
		}
		WCPDC_Settings::note_store_currency( $store['url'], (string) $data['currency'] );
		// The store's currency is used for this customer's checkout, so it only has to be a currency WooCommerce knows.
		$currency = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $data['currency'] ) );
		if ( ! array_key_exists( $currency, get_woocommerce_currencies() ) ) {
			return new WP_Error( 'wcpdc_currency', 'Store currency is not supported.' );
		}
		if ( empty( $data['items'] ) || ! is_array( $data['items'] ) || ! is_numeric( $data['total'] ) ) {
			return new WP_Error( 'wcpdc_invalid', 'Checkout payload has no valid items or total.' );
		}

		$items = array();
		foreach ( $data['items'] as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['unit_price'] ) || ! is_numeric( $item['unit_price'] ) || (float) $item['unit_price'] < 0 ) {
				return new WP_Error( 'wcpdc_invalid', 'Checkout payload contains an invalid item.' );
			}
			$meta = array();
			foreach ( isset( $item['meta'] ) && is_array( $item['meta'] ) ? array_slice( $item['meta'], 0, 40 ) : array() as $entry ) {
				if ( is_array( $entry ) && isset( $entry['key'], $entry['value'] ) && is_scalar( $entry['key'] ) && is_scalar( $entry['value'] ) && '' !== trim( (string) $entry['key'] ) ) {
					$meta[] = array(
						'key'   => mb_substr( wc_clean( (string) $entry['key'] ), 0, 200 ),
						'value' => mb_substr( wc_clean( (string) $entry['value'] ), 0, 1000 ),
					);
				}
			}
			$items[] = array(
				'meta'     => $meta,
				'name'     => isset( $item['name'] ) ? mb_substr( wc_clean( (string) $item['name'] ), 0, 200 ) : '',
				'sku'      => isset( $item['sku'] ) ? mb_substr( wc_clean( (string) $item['sku'] ), 0, 100 ) : '',
				'quantity' => max( 1, isset( $item['quantity'] ) ? absint( $item['quantity'] ) : 1 ),
				'price'    => (float) $item['unit_price'],
			);
		}

		$store_url = $store['url'];

		return array(
			'currency'       => $currency,
			'store_url'      => $store_url,
			'order_id'       => absint( $data['order_id'] ),
			'order_key'      => wc_clean( (string) $data['order_key'] ),
			'notify_url'     => $this->same_host_url( isset( $data['notify_url'] ) ? $data['notify_url'] : '', $store_url, '' ),
			'return_url'     => $this->same_host_url( isset( $data['return_url'] ) ? $data['return_url'] : '', $store_url, $store_url ),
			'cart_url'       => $this->same_host_url( isset( $data['cart_url'] ) ? $data['cart_url'] : '', $store_url, trailingslashit( $store_url ) . 'cart/' ),
			'items'          => $items,
			'discount_total' => isset( $data['discount_total'] ) && is_numeric( $data['discount_total'] ) ? (float) $data['discount_total'] : 0.0,
			'shipping_total' => isset( $data['shipping_total'] ) && is_numeric( $data['shipping_total'] ) ? (float) $data['shipping_total'] : 0.0,
			'shipping_tax'   => isset( $data['shipping_tax'] ) && is_numeric( $data['shipping_tax'] ) ? (float) $data['shipping_tax'] : 0.0,
			'total'          => (float) $data['total'],
			'brand'          => WCPDC_Brand::clean( isset( $data['brand'] ) ? $data['brand'] : array(), $store_url ),
			'billing'        => $this->clean_address( isset( $data['billing'] ) ? $data['billing'] : array() ),
			'shipping'       => $this->clean_address( isset( $data['shipping'] ) ? $data['shipping'] : array() ),
		);
	}

	/**
	 * Accept a URL only if it lives on the same host as the registered store.
	 *
	 * @param mixed  $url      Candidate URL.
	 * @param string $store    Registered store URL.
	 * @param string $fallback Used when the candidate is not acceptable.
	 * @return string
	 */
	private function same_host_url( $url, $store, $fallback ) {
		$url = is_string( $url ) ? esc_url_raw( $url, array( 'http', 'https' ) ) : '';
		if ( '' !== $url && WCPDC_Settings::same_host( $url, $store ) ) {
			return $url;
		}
		return $fallback;
	}

	/**
	 * Keep only known address keys, as plain text.
	 *
	 * @param mixed $address Raw address.
	 * @return array
	 */
	private function clean_address( $address ) {
		$clean = array();
		if ( ! is_array( $address ) ) {
			return $clean;
		}
		foreach ( self::$address_fields as $field ) {
			if ( isset( $address[ $field ] ) && is_scalar( $address[ $field ] ) ) {
				$clean[ $field ] = mb_substr( wc_clean( (string) $address[ $field ] ), 0, 200 );
			}
		}
		return $clean;
	}

	/**
	 * Look for an order already created for this store order.
	 *
	 * @param array  $store     Registered store.
	 * @param int    $order_id  Store order ID.
	 * @param string $order_key Store order key. An order with a different key is a different order (for example
	 *                          after the store's database was restored), so it is not a match.
	 * @return WC_Order|null
	 */
	private function find_existing_order( array $store, $order_id, $order_key ) {
		$orders = wc_get_orders(
			array(
				'limit'      => 10,
				'orderby'    => 'date',
				'order'      => 'DESC',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'   => '_wcpdc_store_ref',
						'value' => self::store_ref( $store['url'], $order_id ),
					),
				),
			)
		);

		$newest = null;
		foreach ( (array) $orders as $order ) {
			if ( ! $order instanceof WC_Order || ! hash_equals( (string) $order->get_meta( '_wcpdc_store_order_key' ), (string) $order_key ) ) {
				continue;
			}
			if ( $order->is_paid() ) {
				return $order;
			}
			if ( null === $newest ) {
				$newest = $order;
			}
		}

		return $newest;
	}

	/**
	 * Stable reference for "order N on store S".
	 *
	 * @param string $store_url Store URL.
	 * @param int    $order_id  Store order ID.
	 * @return string
	 */
	private static function store_ref( $store_url, $order_id ) {
		return WCPDC_Ledger::ref( $store_url, $order_id );
	}

	/**
	 * Replace the cart with placeholder products carrying the store's names and prices.
	 *
	 * @param array $checkout Clean payload.
	 * @param array $store    Registered store.
	 * @return true|WP_Error
	 */
	private function build_cart( array $checkout, array $store ) {
		WC()->cart->empty_cart( false );
		wc_clear_notices();

		$ref     = self::store_ref( $store['url'], $checkout['order_id'] );
		$default = WCPDC_Settings::placeholder_product_id();

		foreach ( $checkout['items'] as $index => $item ) {
			// A real product of this site (one assigned to the store, else any), chosen the same way on every retry.
			$choice = WCPDC_Products::pick( $store, $ref . '|' . $index );
			if ( ! $choice ) {
				WC()->cart->empty_cart( false );
				return new WP_Error( 'wcpdc_no_products', 'No product is available to carry this order.' );
			}

			$item_data = array(
				'wcpdc_item' => array(
					'name'  => $item['name'],
					'sku'   => $item['sku'],
					'meta'  => $item['meta'],
					'price' => $item['price'],
					// Stable per store order and line, so a retry produces the same cart hash and WooCommerce reuses the order.
					'uid'   => md5( $ref . '|' . $index ),
				),
			);

			$added = WC()->cart->add_to_cart( $choice['product_id'], $item['quantity'], $choice['variation_id'], $choice['attributes'], $item_data );

			// The chosen product refused (stock, limits): the built-in product never does.
			if ( ! $added && $default && $choice['product_id'] !== $default ) {
				wc_clear_notices();
				$added = WC()->cart->add_to_cart( $default, $item['quantity'], 0, array(), $item_data );
			}

			if ( ! $added ) {
				WC()->cart->empty_cart( false );
				return new WP_Error( 'wcpdc_add_failed', sprintf( 'Product %d could not be added to the cart (stock or limits).', $choice['product_id'] ) );
			}
		}

		wc_clear_notices();

		return true;
	}

	/**
	 * Copy the store's customer details to the WooCommerce customer so checkout is prefilled.
	 *
	 * @param array $checkout Clean payload.
	 */
	private function fill_customer( array $checkout ) {
		$customer = WC()->customer;
		if ( ! $customer ) {
			return;
		}

		foreach ( array(
			'billing'  => $checkout['billing'],
			'shipping' => $checkout['shipping'],
		) as $type => $address ) {
			foreach ( $address as $field => $value ) {
				$setter = "set_{$type}_{$field}";
				if ( is_callable( array( $customer, $setter ) ) ) {
					$customer->$setter( $value );
				}
			}
		}

		$customer->save();
	}

	/**
	 * Stop with a plain message and log the reason.
	 *
	 * Only an old link is the customer's to fix. Everything else is a set-up problem on our side, so the customer is
	 * told payment is unavailable (not that their link is bad), and the admin sees the reason on the Stores tab.
	 *
	 * @param string $reason  Technical reason for the log and the admin.
	 * @param bool   $expired Whether the link simply got too old.
	 */
	private function refuse( $reason, $expired = false ) {
		WCPDC_Plugin::log( $reason );
		WCPDC_Settings::record_refusal( $reason );

		$message = $expired
			? __( 'This checkout link has expired. Please go back to the store and try again.', 'sub-domain-checkout' )
			: __( 'Payment is temporarily unavailable. Please go back to the store and try again in a few minutes, or contact the store.', 'sub-domain-checkout' );

		wp_die(
			esc_html( $message ),
			esc_html__( 'Checkout unavailable', 'sub-domain-checkout' ),
			array( 'response' => $expired ? 400 : 503 )
		);
	}

	/**
	 * Stop with a friendly page that says what happened and links back to the store.
	 *
	 * @param string $message   What to tell the customer.
	 * @param string $store_url Store to link back to.
	 */
	private function unavailable( $message, $store_url ) {
		$html = '<p>' . esc_html( $message ) . '</p>';
		if ( '' !== $store_url ) {
			$html .= '<p><a class="button" href="' . esc_url( $store_url ) . '">' . esc_html__( 'Back to the store', 'sub-domain-checkout' ) . '</a></p>';
		}
		wp_die( wp_kses_post( $html ), esc_html__( 'Payment unavailable', 'sub-domain-checkout' ), array( 'response' => 503 ) );
	}

	/**
	 * Charge the store's price for each line, not the placeholder product's price.
	 *
	 * @param WC_Cart $cart Cart.
	 */
	public function apply_item_prices( $cart ) {
		if ( ( is_admin() && ! wp_doing_ajax() ) || ! $cart instanceof WC_Cart ) {
			return;
		}

		foreach ( $cart->get_cart() as $cart_item ) {
			if ( empty( $cart_item['wcpdc_item'] ) ) {
				continue;
			}
			$cart_item['data']->set_price( (float) $cart_item['wcpdc_item']['price'] );
			$cart_item['data']->set_tax_status( 'none' );
			$this->apply_item_name( $cart_item );
		}
	}

	/**
	 * Add discount, shipping and tax lines so the cart total equals the store's total.
	 *
	 * @param WC_Cart $cart Cart.
	 */
	public function add_fees( $cart ) {
		$handoff = self::get();
		if ( ! $handoff ) {
			return;
		}

		$items_sum = 0.0;
		foreach ( $cart->get_cart() as $cart_item ) {
			if ( ! empty( $cart_item['wcpdc_item'] ) ) {
				// WooCommerce rounds each line to the shop's decimals, so the correcting line must too.
				$items_sum += round( (float) $cart_item['wcpdc_item']['price'] * (int) $cart_item['quantity'], wc_get_price_decimals() );
			}
		}

		$discount = (float) $handoff['discount_total'];
		$shipping = (float) $handoff['shipping_total'] + (float) $handoff['shipping_tax'];

		if ( $discount > 0 ) {
			$cart->add_fee( __( 'Discount', 'sub-domain-checkout' ), -$discount, false );
		}
		if ( $shipping > 0 ) {
			$cart->add_fee( __( 'Shipping', 'sub-domain-checkout' ), $shipping, false );
		}

		// Whatever is left is the store's tax (or rounding), so the customer pays exactly the store total.
		$difference = round( (float) $handoff['total'] - ( $items_sum - $discount + $shipping ), wc_get_price_decimals() );
		if ( 0.0 !== $difference ) {
			$cart->add_fee( __( 'Tax', 'sub-domain-checkout' ), $difference, false );
		}
	}

	/**
	 * Give the cart's product object the store's item name, so classic checkout, block checkout, orders and emails all show it.
	 *
	 * @param array $cart_item Cart item.
	 */
	private function apply_item_name( array $cart_item ) {
		if ( ! empty( $cart_item['wcpdc_item']['name'] ) && $cart_item['data'] instanceof WC_Product ) {
			$cart_item['data']->set_name( $cart_item['wcpdc_item']['name'] );
		}
	}

	/**
	 * Re-apply the store's name when the cart is loaded from the session.
	 *
	 * @param array $session_data Cart item being restored.
	 * @param array $values       Stored values.
	 * @return array
	 */
	public function restore_item_from_session( $session_data, $values ) {
		if ( ! empty( $values['wcpdc_item'] ) ) {
			$session_data['wcpdc_item'] = $values['wcpdc_item'];
			$this->apply_item_name( $session_data );
		}
		return $session_data;
	}

	/**
	 * Show the store's item name instead of the placeholder product's.
	 *
	 * @param string $name      Product name HTML.
	 * @param array  $cart_item Cart item.
	 * @return string
	 */
	public function cart_item_name( $name, $cart_item ) {
		if ( ! empty( $cart_item['wcpdc_item']['name'] ) ) {
			return esc_html( $cart_item['wcpdc_item']['name'] );
		}
		return $name;
	}

	/**
	 * Show the store's choices (variation, add-ons) under the item, instead of the carrier product's own.
	 *
	 * @param array $item_data Rows shown under the item.
	 * @param array $cart_item Cart item.
	 * @return array
	 */
	public function item_data( $item_data, $cart_item ) {
		if ( empty( $cart_item['wcpdc_item'] ) ) {
			return $item_data;
		}

		$rows = array();
		foreach ( isset( $cart_item['wcpdc_item']['meta'] ) ? (array) $cart_item['wcpdc_item']['meta'] : array() as $entry ) {
			$rows[] = array(
				'key'   => $entry['key'],
				'value' => $entry['value'],
			);
		}
		return $rows;
	}

	/**
	 * Shipping was already decided by the store.
	 *
	 * @param bool $needs Whether the cart needs shipping.
	 * @return bool
	 */
	public function disable_shipping( $needs ) {
		return self::get() ? false : $needs;
	}

	/**
	 * Discounts were already applied by the store.
	 *
	 * @param bool $enabled Whether coupons are enabled.
	 * @return bool
	 */
	public function disable_coupons( $enabled ) {
		return self::get() ? false : $enabled;
	}

	/**
	 * Point "cart" links back to the store's cart.
	 *
	 * @param string $url Cart URL.
	 * @return string
	 */
	public function filter_cart_url( $url ) {
		$handoff = self::get();
		return $handoff ? $handoff['cart_url'] : $url;
	}

	/**
	 * The cart here is read-only, so send visitors to the store's cart instead.
	 */
	public function redirect_cart_page() {
		if ( ! function_exists( 'is_cart' ) || ! is_cart() ) {
			return;
		}
		$handoff = self::get();
		if ( $handoff ) {
			wp_redirect( $handoff['cart_url'] ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- host checked against the registered store.
			exit;
		}
	}

	/**
	 * Remember which store order this order pays for.
	 *
	 * @param WC_Order $order Order being created.
	 */
	public function tag_order( $order ) {
		$handoff = self::get();
		if ( ! $handoff || ! $order instanceof WC_Order ) {
			return;
		}

		$order->update_meta_data( '_wcpdc_store_url', $handoff['store_url'] );
		$order->update_meta_data( '_wcpdc_store_order_id', $handoff['order_id'] );
		$order->update_meta_data( '_wcpdc_store_order_key', $handoff['order_key'] );
		$order->update_meta_data( '_wcpdc_return_url', $handoff['return_url'] );
		$order->update_meta_data( '_wcpdc_notify_url', $handoff['notify_url'] );
		if ( '' === $handoff['notify_url'] ) {
			WCPDC_Plugin::log( sprintf( 'Store %s sent no usable notify URL (it must be on the same host as the store), so payments for it cannot be confirmed server-to-server.', $handoff['store_url'] ) );
		}
		$order->update_meta_data( '_wcpdc_store_ref', self::store_ref( $handoff['store_url'], $handoff['order_id'] ) );
		$order->update_meta_data( '_wcpdc_brand', $handoff['brand'] );

		// Safety net (e.g. block checkout has no shipping form): record the store's shipping address.
		if ( '' === $order->get_shipping_address_1() && ! empty( $handoff['shipping']['address_1'] ) ) {
			$shipping = $handoff['shipping'];
			unset( $shipping['email'] );
			$order->set_address( $shipping, 'shipping' );
		}

		// From now on this is a retry if the customer lands on checkout again.
		if ( empty( $handoff['attempted'] ) && function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( self::SESSION_KEY, array_merge( $handoff, array( 'attempted' => true ) ) );
		}
	}

	/**
	 * Fill checkout fields from the store's details, until the customer has made a first attempt.
	 *
	 * After an attempt the customer's own (possibly corrected) values win.
	 *
	 * @param mixed  $value Current value, null to let WooCommerce decide.
	 * @param string $input Field name, e.g. billing_city.
	 * @return mixed
	 */
	public function prefill_value( $value, $input ) {
		$handoff = self::get();
		if ( null !== $value || ! $handoff || ! empty( $handoff['attempted'] ) ) {
			return $value;
		}

		foreach ( array( 'billing', 'shipping' ) as $type ) {
			if ( 0 === strpos( $input, $type . '_' ) ) {
				$field = substr( $input, strlen( $type ) + 1 );
				if ( isset( $handoff[ $type ][ $field ] ) ) {
					return $handoff[ $type ][ $field ];
				}
			}
		}

		return $value;
	}

	/**
	 * Show the shipping address form when the store order had a shipping address.
	 *
	 * Shipping itself stays disabled, this only keeps the address editable.
	 *
	 * @param bool $needs Whether the address form is needed.
	 * @return bool
	 */
	public function needs_shipping_address( $needs ) {
		$handoff = self::get();
		return $handoff ? ! empty( $handoff['shipping']['address_1'] ) : $needs;
	}

	/**
	 * Tick "ship to a different address" only when the store's shipping address differs from billing.
	 *
	 * @param bool $checked Default state.
	 * @return bool
	 */
	public function ship_to_different_checked( $checked ) {
		$handoff = self::get();
		if ( ! $handoff || ! empty( $handoff['attempted'] ) || empty( $handoff['shipping']['address_1'] ) ) {
			return $checked;
		}

		return $this->shipping_differs( $handoff );
	}

	/**
	 * A failed order's "pay for order" page cannot edit details, so send the customer back to the full checkout.
	 */
	public function redirect_failed_pay_page() {
		if ( ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'order-pay' ) || ! self::get() ) {
			return;
		}

		$key   = isset( $_GET['key'] ) ? wc_clean( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the order key is the credential.
		$order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );

		if ( ! $order || '' === $key || ! hash_equals( $order->get_order_key(), (string) $key ) ) {
			return;
		}
		if ( '' === $order->get_meta( '_wcpdc_store_url' ) || ! $order->has_status( 'failed' ) ) {
			return;
		}

		wc_add_notice( __( 'Your payment did not go through. Please check your details and try again.', 'sub-domain-checkout' ), 'error' );
		wp_safe_redirect( wc_get_checkout_url() );
		exit;
	}

	/**
	 * Use the store's item name on the order line.
	 *
	 * @param WC_Order_Item_Product $item          Order item.
	 * @param string                $cart_item_key Cart item key.
	 * @param array                 $values        Cart item values.
	 */
	public function name_order_item( $item, $cart_item_key, $values ) {
		if ( empty( $values['wcpdc_item'] ) ) {
			return;
		}
		if ( '' !== $values['wcpdc_item']['name'] ) {
			$item->set_name( $values['wcpdc_item']['name'] );
		}

		// The product here is only a carrier: drop its own variation details and keep what the customer chose in the store.
		$item->set_variation( array() );
		foreach ( $item->get_meta_data() as $meta ) {
			if ( 0 !== strpos( (string) $meta->key, '_' ) ) {
				$item->delete_meta_data_by_mid( $meta->id );
			}
		}
		foreach ( isset( $values['wcpdc_item']['meta'] ) ? (array) $values['wcpdc_item']['meta'] : array() as $entry ) {
			$item->add_meta_data( $entry['key'], $entry['value'] );
		}
		if ( '' !== $values['wcpdc_item']['sku'] ) {
			$item->add_meta_data( __( 'Store SKU', 'sub-domain-checkout' ), $values['wcpdc_item']['sku'], true );
		}
	}

	/**
	 * Show where the order came from.
	 *
	 * @param WC_Order $order Order.
	 */
	public function render_admin_order_info( $order ) {
		$store_url = $order->get_meta( '_wcpdc_store_url' );
		if ( '' === $store_url ) {
			return;
		}
		printf(
			'<p class="form-field form-field-wide"><strong>%1$s</strong> <a href="%2$s" target="_blank" rel="noopener">%3$s</a> &mdash; #%4$s</p>',
			esc_html__( 'Store:', 'sub-domain-checkout' ),
			esc_url( $store_url ),
			esc_html( $store_url ),
			esc_html( $order->get_meta( '_wcpdc_store_order_id' ) )
		);
	}

	/**
	 * Mark the page while a handoff is active.
	 *
	 * @param string[] $classes Body classes.
	 * @return string[]
	 */
	public function body_class( $classes ) {
		$handoff = self::get();
		if ( $handoff ) {
			$classes[] = 'wcpdc-handoff';
			// Hidden only on the first visit; after any attempt (e.g. a declined card) the form stays open for corrections.
			if ( $this->should_hide_fields( $handoff ) ) {
				$classes[] = 'wcpdc-hide-fields';
			}
		}
		return $classes;
	}

	/**
	 * Whether the store sent enough billing data to skip the form.
	 *
	 * @param array $handoff Handoff data.
	 * @return bool
	 */
	private function details_complete( array $handoff ) {
		// Anything else the checkout needs is validated on submit; an error reopens the form automatically.
		foreach ( array( 'first_name', 'email' ) as $field ) {
			if ( empty( $handoff['billing'][ $field ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether the billing form starts collapsed behind the one-line summary.
	 *
	 * @param array $handoff Handoff data.
	 * @return bool
	 */
	private function should_hide_fields( array $handoff ) {
		return empty( $handoff['attempted'] ) && 'yes' === WCPDC_Settings::get( 'hide_customer_fields' ) && $this->details_complete( $handoff );
	}

	/**
	 * One line per address the store sent, with an Edit button that opens the full form.
	 *
	 * The shipping line appears only when the shipping address differs from billing.
	 */
	public function render_details_summary() {
		$handoff = self::get();
		if ( ! $handoff || ! $this->should_hide_fields( $handoff ) ) {
			return;
		}

		$billing = $this->address_line( $handoff['billing'], true );
		$ship    = $this->shipping_differs( $handoff ) ? $this->address_line( $handoff['shipping'], false ) : '';

		echo '<div class="wcpdc-summary">';
		printf(
			'<div class="wcpdc-summary__row"><div class="wcpdc-summary__body"><strong class="wcpdc-summary__title">%1$s</strong><span class="wcpdc-summary__text">%2$s</span></div> <button type="button" class="wcpdc-summary__edit">%3$s</button></div>',
			esc_html__( 'Billing details', 'sub-domain-checkout' ),
			esc_html( $billing ),
			esc_html__( 'Edit', 'sub-domain-checkout' )
		);
		if ( '' !== $ship ) {
			printf(
				'<div class="wcpdc-summary__row"><div class="wcpdc-summary__body"><strong class="wcpdc-summary__title">%1$s</strong><span class="wcpdc-summary__text">%2$s</span></div></div>',
				esc_html__( 'Shipping details', 'sub-domain-checkout' ),
				esc_html( $ship )
			);
		}
		echo '</div>';
	}

	/**
	 * Address as one line of text.
	 *
	 * @param array $address      Address fields.
	 * @param bool  $with_contact Include email and phone.
	 * @return string
	 */
	private function address_line( array $address, $with_contact ) {
		$parts = array( trim( ( isset( $address['first_name'] ) ? $address['first_name'] : '' ) . ' ' . ( isset( $address['last_name'] ) ? $address['last_name'] : '' ) ) );
		$keys  = $with_contact ? array( 'email', 'phone', 'address_1', 'city', 'postcode', 'country' ) : array( 'address_1', 'city', 'postcode', 'country' );
		foreach ( $keys as $key ) {
			if ( ! empty( $address[ $key ] ) ) {
				$parts[] = $address[ $key ];
			}
		}
		return implode( ', ', array_filter( array_map( 'wc_clean', $parts ) ) );
	}

	/**
	 * Whether the store sent a shipping address that differs from billing.
	 *
	 * @param array $handoff Handoff data.
	 * @return bool
	 */
	private function shipping_differs( array $handoff ) {
		if ( empty( $handoff['shipping']['address_1'] ) ) {
			return false;
		}
		foreach ( array( 'first_name', 'last_name', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ) as $field ) {
			$billing  = isset( $handoff['billing'][ $field ] ) ? $handoff['billing'][ $field ] : '';
			$shipping = isset( $handoff['shipping'][ $field ] ) ? $handoff['shipping'][ $field ] : '';
			if ( $billing !== $shipping ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Front-end styles and script for the handoff checkout.
	 */
	public function enqueue_assets() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || ! self::get() ) {
			return;
		}
		wp_enqueue_style( 'wcpdc-checkout', WCPDC_URL . 'assets/css/checkout.css', array(), WCPDC_VERSION );
		wp_enqueue_script( 'wcpdc-checkout', WCPDC_URL . 'assets/js/checkout.js', array( 'jquery' ), WCPDC_VERSION, true );
	}
}
