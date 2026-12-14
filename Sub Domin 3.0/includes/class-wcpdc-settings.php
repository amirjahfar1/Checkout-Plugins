<?php
/**
 * Settings storage.
 *
 * @package SubDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the plugin's settings and the list of stores. The admin screens live in WCPDC_Admin.
 */
final class WCPDC_Settings {

	const OPTION             = 'wcpdc_settings';
	const LEGACY_OPTION      = 'cuschkcart_admin_settings';
	const PLACEHOLDER_OPTION = 'wcpdc_placeholder_product';
	const GROUP              = 'wcpdc_settings_group';
	const PAGE               = 'wcpdc-settings';
	const CAP                = 'manage_options';
	const CURRENCY_FLAGS     = 'wcpdc_currency_flags';

	/**
	 * Default values.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'stores'                   => array(),
			'hide_customer_fields'     => 'yes',
			'suppress_customer_emails' => 'yes',
			'alerts_enabled'           => 'yes',
			'alert_email'              => '',
			'page_header'              => 'none',
		);
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @return array
	 */
	public static function get_all() {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	/**
	 * Registered store sites.
	 *
	 * Each store: url, secret, previous_secret, previous_until, products (int[]).
	 *
	 * @return array[]
	 */
	public static function get_stores() {
		$all    = self::get_all();
		$stores = array();

		foreach ( is_array( $all['stores'] ) ? $all['stores'] : array() as $store ) {
			if ( is_array( $store ) && ! empty( $store['url'] ) ) {
				$stores[] = wp_parse_args(
					$store,
					array(
						'url'             => '',
						'name'            => '',
						'secret'          => '',
						'previous_secret' => '',
						'previous_until'  => 0,
						'products'        => array(),
						'paused'          => false,
						'pause_message'   => '',
						'rules'           => array(),
					)
				);
			}
		}

		return $stores;
	}

	/**
	 * One scalar setting.
	 *
	 * @param string $key Setting key.
	 * @return string
	 */
	public static function get( $key ) {
		$all = self::get_all();
		return isset( $all[ $key ] ) && is_scalar( $all[ $key ] ) ? (string) $all[ $key ] : '';
	}

	/**
	 * Find the registered store for a URL (scheme, "www." and trailing slash are ignored).
	 *
	 * @param string $url Store URL.
	 * @return array|null
	 */
	public static function find_store( $url ) {
		$wanted = self::normalize( $url );
		if ( '' === $wanted ) {
			return null;
		}
		foreach ( self::get_stores() as $store ) {
			if ( self::normalize( $store['url'] ) === $wanted ) {
				return $store;
			}
		}
		return null;
	}

	/**
	 * Secrets accepted from a store: the current one, plus the previous one for 24 hours after a change.
	 *
	 * @param array $store Store.
	 * @return string[]
	 */
	public static function store_secrets( array $store ) {
		$secrets = array( $store['secret'] );
		if ( '' !== $store['previous_secret'] && (int) $store['previous_until'] > time() ) {
			$secrets[] = $store['previous_secret'];
		}
		return array_values( array_filter( $secrets ) );
	}

	/**
	 * Comparable form of a URL.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function normalize( $url ) {
		$parts = wp_parse_url( strtolower( trim( (string) $url ) ) );
		if ( empty( $parts['host'] ) ) {
			return '';
		}
		$host = preg_replace( '/^www\./', '', $parts['host'] );
		$port = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$path = isset( $parts['path'] ) ? untrailingslashit( $parts['path'] ) : '';

		return $host . $port . $path;
	}

	/**
	 * Comparable host of a URL: lowercase, without "www.".
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function host_key( $url ) {
		$host = wp_parse_url( strtolower( trim( (string) $url ) ), PHP_URL_HOST );
		return is_string( $host ) ? preg_replace( '/^www\./', '', $host ) : '';
	}

	/**
	 * Whether two URLs are on the same host (ignoring "www.").
	 *
	 * @param string $a First URL.
	 * @param string $b Second URL.
	 * @return bool
	 */
	public static function same_host( $a, $b ) {
		$host = self::host_key( $a );
		return '' !== $host && $host === self::host_key( $b );
	}

	/**
	 * Code the store admin pastes into Main Domain Checkout to connect.
	 *
	 * @param array $store Store.
	 * @return string
	 */
	public static function connection_code( array $store ) {
		return 'wcpdc1.' . WCPDC_Signer::base64url_encode(
			wp_json_encode(
				array(
					'u' => home_url( '/' ),
					's' => $store['secret'],
				)
			)
		);
	}

	/**
	 * ID of the hidden product every store item is added to the cart as. Created on first use.
	 *
	 * Store items carry their own name and price, so this product only needs to exist and be purchasable.
	 *
	 * @return int 0 if it could not be created.
	 */
	public static function placeholder_product_id() {
		$id = absint( get_option( self::PLACEHOLDER_OPTION ) );
		if ( $id ) {
			$product = wc_get_product( $id );
			if ( $product && 'trash' !== $product->get_status() ) {
				return $id;
			}
		}

		if ( ! class_exists( 'WC_Product_Simple' ) ) {
			return 0;
		}

		$product = new WC_Product_Simple();
		$product->set_name( __( 'Store checkout item (used by Sub Domain Checkout, do not delete)', 'sub-domain-checkout' ) );
		$product->set_status( 'publish' );
		$product->set_catalog_visibility( 'hidden' );
		$product->set_virtual( true );
		$product->set_regular_price( '0' );
		$product->set_tax_status( 'none' );
		$product->set_manage_stock( false );
		$product->set_sold_individually( false );
		$product->update_meta_data( '_wcpdc_placeholder', '1' );

		$id = (int) $product->save();
		if ( $id ) {
			update_option( self::PLACEHOLDER_OPTION, $id, false );
		}

		return $id;
	}

	/**
	 * Tax and shipping settings of this site, shared with stores so they can compare calculations.
	 *
	 * @return array tax, shipping, incl (prices entered including tax).
	 */
	public static function calc_info() {
		return array(
			'tax'      => (bool) wc_tax_enabled(),
			'shipping' => (bool) wc_shipping_enabled(),
			'incl'     => (bool) wc_prices_include_tax(),
		);
	}

	/**
	 * Remember why the latest checkout was refused, so the admin can see it on the Stores tab.
	 *
	 * @param string $reason Technical reason.
	 */
	public static function record_refusal( $reason ) {
		update_option(
			'wcpdc_last_refusal',
			array(
				'time'   => time(),
				'reason' => mb_substr( (string) $reason, 0, 200 ),
			),
			false
		);
	}

	/**
	 * The latest refused checkout, if any.
	 *
	 * @return array|null time and reason.
	 */
	public static function last_refusal() {
		$last = get_option( 'wcpdc_last_refusal' );
		return is_array( $last ) && ! empty( $last['time'] ) ? $last : null;
	}

	/**
	 * Activation: create settings, import the pre-2.0 option, create the placeholder product.
	 */
	public static function install() {
		$settings = get_option( self::OPTION, null );

		if ( ! is_array( $settings ) ) {
			$settings = self::import_legacy( get_option( self::LEGACY_OPTION, array() ) );
		}

		self::save_all( wp_parse_args( $settings, self::defaults() ) );

		if ( class_exists( 'WooCommerce' ) ) {
			self::placeholder_product_id();
		}
	}

	/**
	 * Convert the old cuschkcart_subdomain_itms list into stores with fresh secrets.
	 *
	 * @param mixed $legacy Old option value.
	 * @return array
	 */
	private static function import_legacy( $legacy ) {
		if ( ! is_array( $legacy ) || empty( $legacy['cuschkcart_subdomain_itms'] ) || ! is_array( $legacy['cuschkcart_subdomain_itms'] ) ) {
			return array();
		}

		$stores = array();
		foreach ( $legacy['cuschkcart_subdomain_itms'] as $item ) {
			$url = isset( $item['url'] ) ? esc_url_raw( trim( (string) $item['url'] ), array( 'http', 'https' ) ) : '';
			if ( '' === $url ) {
				continue;
			}
			$stores[] = array(
				'url'             => $url,
				'secret'          => wp_generate_password( 64, false ),
				'previous_secret' => '',
				'previous_until'  => 0,
				'products'        => isset( $item['products'] ) ? array_values( array_filter( array_map( 'absint', (array) $item['products'] ) ) ) : array(),
			);
		}

		return array( 'stores' => $stores );
	}

	/**
	 * Record what currency a store uses. A store whose currency differs from this site's is flagged, and the flag is
	 * cleared as soon as they match again.
	 *
	 * @param string $store_url Store URL.
	 * @param string $currency  ISO code the store reported.
	 */
	public static function note_store_currency( $store_url, $currency ) {
		$currency = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $currency ) );
		if ( 3 !== strlen( $currency ) ) {
			return;
		}

		$flags = get_option( self::CURRENCY_FLAGS, array() );
		$flags = is_array( $flags ) ? $flags : array();
		$key   = self::normalize( $store_url );

		if ( strtoupper( get_woocommerce_currency() ) === $currency ) {
			if ( isset( $flags[ $key ] ) ) {
				unset( $flags[ $key ] );
				update_option( self::CURRENCY_FLAGS, $flags, false );
			}
		} elseif ( ! isset( $flags[ $key ] ) || $flags[ $key ] !== $currency ) {
			$flags[ $key ] = $currency;
			update_option( self::CURRENCY_FLAGS, $flags, false );
		}
	}

	/**
	 * The currency a store uses, if it is known to differ from this site's. Empty otherwise.
	 *
	 * @param string $store_url Store URL.
	 * @return string
	 */
	public static function store_currency_issue( $store_url ) {
		// Every store now pays in its own currency, so a difference is no longer a problem.
		return '';
	}

	/**
	 * What customers of a paused store are told.
	 *
	 * @param array $store Store.
	 * @return string
	 */
	public static function pause_message( array $store ) {
		$message = isset( $store['pause_message'] ) ? trim( (string) $store['pause_message'] ) : '';
		return '' !== $message ? $message : __( 'Sorry, we are not accepting payments for this store right now. Please contact customer support.', 'sub-domain-checkout' );
	}

	/**
	 * Simple per-visitor limit for public endpoints, so a script cannot hammer them.
	 *
	 * @param string $bucket Name of the endpoint.
	 * @param int    $limit  Requests allowed per window.
	 * @param int    $window Window in seconds.
	 * @return bool Whether the caller is over the limit.
	 */
	public static function rate_limited( $bucket, $limit, $window = 60 ) {
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key   = 'wcpdc_rl_' . md5( $bucket . '|' . $ip . '|' . floor( time() / max( 1, (int) $window ) ) );
		$count = (int) get_transient( $key );

		if ( $count >= (int) $limit ) {
			return true;
		}
		set_transient( $key, $count + 1, (int) $window );
		return false;
	}

	/**
	 * Short stable ID for a store, used in admin links and forms.
	 *
	 * @param string $url Store URL.
	 * @return string
	 */
	public static function store_id( $url ) {
		return substr( md5( self::normalize( $url ) ), 0, 12 );
	}

	/**
	 * Find a store by its ID.
	 *
	 * @param string $id Value from store_id().
	 * @return array|null
	 */
	public static function find_store_by_id( $id ) {
		foreach ( self::get_stores() as $store ) {
			if ( self::store_id( $store['url'] ) === $id ) {
				return $store;
			}
		}
		return null;
	}

	/**
	 * Save the list of stores, keeping every other setting.
	 *
	 * @param array[] $stores Stores.
	 */
	public static function save_stores( array $stores ) {
		$all           = self::get_all();
		$all['stores'] = array_values( $stores );
		self::save_all( $all );
	}

	/**
	 * Whether the plugin itself is writing the option (the form sanitizer must then leave the value alone).
	 *
	 * @var bool
	 */
	private static $internal_save = false;

	/**
	 * Write the whole option without the settings-form sanitizer rewriting it.
	 *
	 * @param array $all All settings.
	 */
	public static function save_all( array $all ) {
		self::$internal_save = true;
		update_option( self::OPTION, $all );
		self::$internal_save = false;
	}

	/**
	 * Whether the current write comes from save_all().
	 *
	 * @return bool
	 */
	public static function is_internal_save() {
		return self::$internal_save;
	}

	/**
	 * Turn what an admin typed into a clean store URL, or an empty string.
	 *
	 * "mystore.com" is fine, "not a url" is not. esc_url_raw() would happily turn the latter into http://not a url.
	 *
	 * @param string $url Raw input.
	 * @return string
	 */
	public static function clean_store_url( $url ) {
		$url = trim( (string) $url );
		if ( ! preg_match( '#^https?://#i', $url ) && preg_match( '/^([a-z0-9-]+(\.[a-z0-9-]+)+|localhost)(:\d+)?(\/.*)?$/i', $url ) ) {
			// Local development hosts rarely have HTTPS.
			$url = ( preg_match( '/^localhost(:\\d+)?(\\/|$)/i', $url ) ? 'http://' : 'https://' ) . $url;
		}

		$host = wp_parse_url( $url, PHP_URL_HOST );
		$url  = ( is_string( $host ) && preg_match( '/^[a-z0-9.-]+$/i', $host ) ) ? esc_url_raw( $url, array( 'http', 'https' ) ) : '';

		return '' === $url || '' === self::normalize( $url ) ? '' : trailingslashit( $url );
	}

	/**
	 * Create a store with a fresh secret.
	 *
	 * @param string $url  Store URL.
	 * @param string $name Optional display name.
	 * @return array|WP_Error The new store, or an error with code wcpdc_bad_url or wcpdc_duplicate.
	 */
	public static function add_store( $url, $name = '' ) {
		$url = self::clean_store_url( $url );
		if ( '' === $url ) {
			return new WP_Error( 'wcpdc_bad_url', 'Invalid store URL.' );
		}
		if ( self::find_store( $url ) ) {
			return new WP_Error( 'wcpdc_duplicate', 'Store already exists.' );
		}

		$store = array(
			'url'             => trailingslashit( $url ),
			'name'            => sanitize_text_field( (string) $name ),
			'secret'          => wp_generate_password( 64, false ),
			'previous_secret' => '',
			'previous_until'  => 0,
			'products'        => array(),
		);

		$stores   = self::get_stores();
		$stores[] = $store;
		self::save_stores( $stores );

		return $store;
	}
}
