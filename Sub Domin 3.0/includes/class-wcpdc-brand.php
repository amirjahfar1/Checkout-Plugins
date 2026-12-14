<?php
/**
 * Makes the payment pages look like the store the customer came from.
 *
 * @package SubDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Applies the store's name, logo and icon to checkout, and keeps this site's own emails out of the way.
 */
final class WCPDC_Brand {

	/**
	 * Customer emails WooCommerce sends from order context.
	 *
	 * @var string[]
	 */
	private static $customer_emails = array(
		'customer_on_hold_order',
		'customer_processing_order',
		'customer_completed_order',
		'customer_refunded_order',
		'customer_partially_refunded_order',
		'customer_cancelled_order',
		'customer_failed_order',
		'customer_invoice',
		'customer_note',
	);

	/**
	 * Hook into WordPress and WooCommerce.
	 */
	public function register() {
		// Render at the very end of template_redirect and stop, so block themes and classic themes behave the same.
		add_action( 'template_redirect', array( $this, 'render_branded_page' ), PHP_INT_MAX );
		add_filter( 'pre_get_document_title', array( $this, 'document_title' ), 99 );
		add_filter( 'get_site_icon_url', array( $this, 'site_icon' ), 99 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		foreach ( self::$customer_emails as $email_id ) {
			add_filter( 'woocommerce_email_enabled_' . $email_id, array( $this, 'maybe_suppress_email' ), 10, 2 );
		}
	}

	/**
	 * Clean the branding a store sent.
	 *
	 * @param mixed  $raw       Payload "brand" value.
	 * @param string $store_url Registered store URL.
	 * @return array
	 */
	public static function clean( $raw, $store_url ) {
		$raw  = is_array( $raw ) ? $raw : array();
		$name = isset( $raw['name'] ) ? mb_substr( sanitize_text_field( (string) $raw['name'] ), 0, 100 ) : '';
		if ( '' === $name ) {
			$name = (string) wp_parse_url( $store_url, PHP_URL_HOST );
		}

		return array(
			'name'          => $name,
			// The name is still kept for this site's own records when the store does not want it shown.
			'hide_name'     => ! empty( $raw['hide_name'] ),
			'logo_url'      => self::clean_url( isset( $raw['logo_url'] ) ? $raw['logo_url'] : '' ),
			'icon_url'      => self::clean_url( isset( $raw['icon_url'] ) ? $raw['icon_url'] : '' ),
			'accent'        => isset( $raw['accent'] ) ? (string) sanitize_hex_color( (string) $raw['accent'] ) : '',
			'support_email' => isset( $raw['support_email'] ) ? sanitize_email( (string) $raw['support_email'] ) : '',
			'store_url'     => $store_url,
		);
	}

	/**
	 * Accept only http(s) image URLs.
	 *
	 * @param mixed $url Candidate.
	 * @return string
	 */
	private static function clean_url( $url ) {
		return is_string( $url ) ? esc_url_raw( $url, array( 'http', 'https' ) ) : '';
	}

	/**
	 * Branding for the current request: the live handoff, or the one saved on the order being viewed.
	 *
	 * @return array|null
	 */
	public static function current() {
		$handoff = WCPDC_Handoff::get();
		if ( $handoff && ! empty( $handoff['brand'] ) ) {
			return $handoff['brand'];
		}

		// After payment the cart is empty, so fall back to the order's own copy (order-pay / order-received pages).
		if ( ! function_exists( 'is_wc_endpoint_url' ) ) {
			return null;
		}

		$order_id = 0;
		if ( is_wc_endpoint_url( 'order-received' ) ) {
			$order_id = absint( get_query_var( 'order-received' ) );
		} elseif ( is_wc_endpoint_url( 'order-pay' ) ) {
			$order_id = absint( get_query_var( 'order-pay' ) );
		}
		if ( ! $order_id ) {
			return null;
		}

		$key   = isset( $_GET['key'] ) ? wc_clean( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the order key is the credential.
		$order = wc_get_order( $order_id );
		if ( ! $order || '' === $key || ! hash_equals( $order->get_order_key(), (string) $key ) ) {
			return null;
		}

		$brand = $order->get_meta( '_wcpdc_brand' );
		return is_array( $brand ) && ! empty( $brand['name'] ) ? $brand : null;
	}

	/**
	 * Replace the theme with the minimal branded checkout page, then stop.
	 */
	public function render_branded_page() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || ! self::current() ) {
			return;
		}

		/**
		 * Filter the branded checkout template, e.g. to use a theme override.
		 *
		 * @param string $path Template path.
		 */
		$path = apply_filters( 'wcpdc_branded_template', WCPDC_PATH . 'templates/checkout-page.php' );
		if ( ! file_exists( $path ) ) {
			return;
		}

		// Core adds links that name this site (feeds, REST, oEmbed). The customer should only see the store.
		remove_action( 'wp_head', 'feed_links', 2 );
		remove_action( 'wp_head', 'feed_links_extra', 3 );
		remove_action( 'wp_head', 'rsd_link' );
		remove_action( 'wp_head', 'wlwmanifest_link' );
		remove_action( 'wp_head', 'wp_generator' );
		remove_action( 'wp_head', 'rest_output_link_wp_head' );
		remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
		remove_action( 'wp_head', 'wp_shortlink_wp_head' );
		// The template prints its own <title>, so it works the same with or without theme title-tag support.
		remove_action( 'wp_head', '_wp_render_title_tag', 1 );

		status_header( 200 );
		nocache_headers();
		include $path;
		exit;
	}

	/**
	 * "Secure checkout - Store name" instead of this site's title.
	 *
	 * @param string $title Document title.
	 * @return string
	 */
	public function document_title( $title ) {
		$brand = self::current();
		if ( ! $brand || ! is_checkout() ) {
			return $title;
		}
		/* translators: %s: store name. */
		return empty( $brand['hide_name'] ) ? sprintf( __( 'Secure checkout - %s', 'sub-domain-checkout' ), $brand['name'] ) : __( 'Secure checkout', 'sub-domain-checkout' );
	}

	/**
	 * Use the store's icon as the favicon.
	 *
	 * @param string $url Icon URL.
	 * @return string
	 */
	public function site_icon( $url ) {
		$brand = function_exists( 'is_checkout' ) && is_checkout() ? self::current() : null;
		return $brand && '' !== $brand['icon_url'] ? $brand['icon_url'] : $url;
	}

	/**
	 * Styles for the page around the checkout (header and store links).
	 */
	public function enqueue_assets() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return;
		}
		$brand = self::current();
		if ( ! $brand ) {
			return;
		}

		wp_enqueue_style( 'wcpdc-brand', WCPDC_URL . 'assets/css/brand.css', array(), WCPDC_VERSION );
		// A colour arrives only when the store switched it on; otherwise the button keeps this site's default.
		// !important is needed to win against theme button styles.
		if ( ! empty( $brand['accent'] ) ) {
			wp_add_inline_style( 'wcpdc-brand', '.wcpdc-branded #place_order,.wcpdc-branded .button.alt,.wcpdc-branded .wc-block-components-button:not(.is-link){background:' . $brand['accent'] . '!important;border-color:' . $brand['accent'] . '!important;color:#fff!important}' );
		}
	}

	/**
	 * Do not email customers from this domain for store orders: the store sends its own emails after they return.
	 *
	 * @param bool          $enabled Whether the email is enabled.
	 * @param WC_Order|null $order   Order the email is about.
	 * @return bool
	 */
	public function maybe_suppress_email( $enabled, $order = null ) {
		if ( ! $enabled || 'yes' !== WCPDC_Settings::get( 'suppress_customer_emails' ) ) {
			return $enabled;
		}
		if ( $order instanceof WC_Order && '' !== $order->get_meta( '_wcpdc_store_url' ) ) {
			return false;
		}
		return $enabled;
	}
}
