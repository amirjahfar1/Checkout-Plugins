<?php
/**
 * Settings storage and the connection test.
 *
 * @package MainDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers the settings page (the Main Domain Checkout menu) via the Settings API.
 */
final class WCDC_Settings {

	const OPTION        = 'wcdc_settings';
	const INFO_OPTION   = 'wcdc_payment_info';
	const LEGACY_OPTION = 'cuschkcart_admin_settings';
	const GROUP         = 'wcdc_settings_group';
	const PAGE          = 'wcdc-settings';
	const CAP           = 'manage_options';

	/**
	 * Default values.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'payment_url'         => '',
			'shared_secret'       => '',
			'previous_secret'     => '',
			'previous_until'      => '',
			'payment_currency'    => '',
			'button_text'         => '',
			'show_loader'         => 'yes',
			'send_customer_data'  => 'yes',
			'use_custom_gateway'  => 'no',
			'send_reminder'       => 'no',
			'reminder_hours'      => '1',
			'gateway_name'        => __( 'Online Payment', 'main-domain-checkout' ),
			'gateway_description' => __( 'You will be redirected to our secure payment page.', 'main-domain-checkout' ),
			'store_name'          => '',
			'logo_id'             => '',
			'accent_color'        => '',
			'support_email'       => '',
			'show_name'           => 'yes',
			'show_logo'           => 'yes',
			'show_icon'           => 'yes',
			'show_accent'         => 'no',
			'show_email'          => 'yes',
		);
	}

	/**
	 * Branding sent to the payment domain so its checkout looks like this site.
	 *
	 * Falls back to the site title, theme logo and site icon. Empty values are dropped.
	 *
	 * @return array
	 */
	public static function brand() {
		$name = self::get( 'store_name' );
		if ( '' === $name ) {
			$name = get_bloginfo( 'name' );
		}

		$logo    = '';
		$logo_id = absint( self::get( 'logo_id' ) );
		if ( ! $logo_id ) {
			$logo_id = absint( get_theme_mod( 'custom_logo' ) );
		}
		if ( $logo_id ) {
			$logo = (string) wp_get_attachment_image_url( $logo_id, 'full' );
		}

		$icon = (string) get_site_icon_url( 192 );
		if ( '' === $logo ) {
			$logo = $icon;
		}

		// Only what is switched on in the Branding tab is sent.
		$brand = array(
			'name'          => $name,
			'hide_name'     => 'yes' === self::get( 'show_name' ) ? '' : '1',
			'logo_url'      => 'yes' === self::get( 'show_logo' ) ? $logo : '',
			'icon_url'      => 'yes' === self::get( 'show_icon' ) ? $icon : '',
			'accent'        => 'yes' === self::get( 'show_accent' ) ? self::get( 'accent_color' ) : '',
			'support_email' => 'yes' === self::get( 'show_email' ) ? self::get( 'support_email' ) : '',
		);

		return array_filter(
			$brand,
			static function ( $value ) {
				return '' !== $value;
			}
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
	 * One setting.
	 *
	 * @param string $key Setting key.
	 * @return string
	 */
	public static function get( $key ) {
		$all = self::get_all();
		return isset( $all[ $key ] ) ? (string) $all[ $key ] : '';
	}

	/**
	 * Secrets accepted when verifying incoming tokens: the current one, plus the previous one for 24 hours after a change.
	 *
	 * @return string[]
	 */
	public static function secrets() {
		$secrets = array( self::get( 'shared_secret' ) );
		if ( '' !== self::get( 'previous_secret' ) && (int) self::get( 'previous_until' ) > time() ) {
			$secrets[] = self::get( 'previous_secret' );
		}
		return array_values( array_filter( $secrets ) );
	}

	/**
	 * Save a new connection (from the automatic flow). The old secret keeps working for 24 hours.
	 *
	 * @param string $url    Payment site address.
	 * @param string $secret New secret.
	 */
	public static function save_connection( $url, $secret ) {
		$settings = self::get_all();

		if ( '' !== $settings['shared_secret'] && $settings['shared_secret'] !== $secret ) {
			$settings['previous_secret'] = $settings['shared_secret'];
			$settings['previous_until']  = (string) ( time() + DAY_IN_SECONDS );
		}

		$settings['payment_url']      = $url;
		$settings['shared_secret']    = $secret;
		$settings['payment_currency'] = '';
		update_option( self::OPTION, $settings );
		delete_option( self::INFO_OPTION );
	}

	/**
	 * The connection code for the saved connection, in the same format the payment site shows.
	 *
	 * @return string Empty if not connected.
	 */
	public static function saved_connection_code() {
		if ( ! self::is_configured() ) {
			return '';
		}
		return 'wcpdc1.' . WCDC_Signer::base64url_encode(
			wp_json_encode(
				array(
					'u' => self::get( 'payment_url' ),
					's' => self::get( 'shared_secret' ),
				)
			)
		);
	}

	/**
	 * Whether the payment site is known to use a different currency than this store.
	 *
	 * The payment site refuses checkouts in another currency (it could not charge the right amount), so customers must
	 * not be sent there while this is true.
	 *
	 * @return bool
	 */
	public static function payment_currency_mismatch() {
		// The payment site charges in this store's currency for each customer, so a different site currency is fine.
		return false;
	}

	/**
	 * Remember the payment site's currency (learned from the connection test or the automatic connection).
	 *
	 * @param string $currency ISO code.
	 */
	public static function remember_payment_currency( $currency ) {
		$settings                     = self::get_all();
		$settings['payment_currency'] = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $currency ) );
		update_option( self::OPTION, $settings );
	}

	/**
	 * Remember the payment site's tax and shipping settings (learned from the connection test or the automatic connection).
	 *
	 * @param mixed $info Array with tax, shipping and incl flags, as sent by the payment site.
	 */
	public static function remember_payment_info( $info ) {
		if ( ! is_array( $info ) ) {
			return;
		}
		update_option(
			self::INFO_OPTION,
			array(
				'tax'      => ! empty( $info['tax'] ),
				'shipping' => ! empty( $info['shipping'] ),
				'incl'     => ! empty( $info['incl'] ),
			),
			false
		);
	}

	/**
	 * Compare tax and shipping settings of both sites.
	 *
	 * Totals always match, because the payment site charges this store's exact amounts. Switching a feature on over
	 * there only makes its own order details and reports complete.
	 *
	 * @return array|null Null until the payment site has reported. Otherwise store/payment flags and a list of notes.
	 */
	public static function calc_check() {
		$theirs = get_option( self::INFO_OPTION, null );
		if ( ! is_array( $theirs ) ) {
			return null;
		}

		$mine  = array(
			'tax'      => (bool) wc_tax_enabled(),
			'shipping' => (bool) wc_shipping_enabled(),
		);
		$notes = array();

		if ( $mine['tax'] && empty( $theirs['tax'] ) ) {
			$notes[] = __( 'Taxes are enabled on this store but not on the payment site. Enable them there too (WooCommerce, Settings, General, Enable taxes) so its orders show the tax separately.', 'main-domain-checkout' );
		}
		if ( $mine['shipping'] && empty( $theirs['shipping'] ) ) {
			$notes[] = __( 'Shipping is enabled on this store but not on the payment site. Enable it there too (WooCommerce, Settings, Shipping, Shipping options) so its orders show the shipping method.', 'main-domain-checkout' );
		}

		return array(
			'mine'   => $mine,
			'theirs' => $theirs,
			'notes'  => $notes,
		);
	}

	/**
	 * Whether the payment site is accepting this store's customers right now.
	 *
	 * Asks the payment site (cached for a minute). If it cannot be asked, or is an older version, customers are let
	 * through: only a clear "not accepting" answer blocks them.
	 *
	 * @param float  $total    Order total, so the payment site can apply minimum / maximum amounts and limits.
	 * @param string $currency Order currency.
	 * @return array|null accepting (bool) and message (string) when the payment site said no. Null otherwise.
	 */
	public static function refusal_from_payment_site( $total = 0.0, $currency = '' ) {
		if ( ! self::is_configured() ) {
			return null;
		}

		$total    = round( (float) $total, 2 );
		$currency = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $currency ) );
		$cache    = 'wcdc_avail_' . md5( $total . '|' . $currency );
		$cached   = get_transient( $cache );
		if ( false !== $cached ) {
			return is_array( $cached ) ? $cached : null;
		}

		$result   = null;
		$token    = WCDC_Signer::encode(
			array(
				'action'   => 'availability',
				'origin'   => home_url( '/' ),
				'total'    => $total,
				'currency' => $currency,
			),
			self::get( 'shared_secret' )
		);
		$response = wp_safe_remote_post(
			add_query_arg( 'rest_route', '/wcpdc/v1/availability', self::get( 'payment_url' ) ),
			array(
				'timeout'     => 4,
				'redirection' => 2,
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => wp_json_encode( array( 'token' => $token ) ),
			)
		);

		if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( is_array( $body ) && ! empty( $body['token'] ) ) {
				$answer = WCDC_Signer::decode( (string) $body['token'], self::secrets() );
				if ( ! is_wp_error( $answer ) && isset( $answer['action'] ) && 'availability_result' === $answer['action'] && isset( $answer['accepting'] ) && ! $answer['accepting'] ) {
					$message = isset( $answer['message'] ) ? sanitize_text_field( (string) $answer['message'] ) : '';
					$result  = array(
						'accepting' => false,
						'message'   => '' !== $message ? $message : __( 'Sorry, we are not accepting payments right now. Please contact customer support.', 'main-domain-checkout' ),
					);
				}
			}
		}

		set_transient( $cache, null === $result ? 'ok' : $result, MINUTE_IN_SECONDS );
		return $result;
	}

	/**
	 * Simple per-caller limit for public endpoints, so a script cannot hammer them.
	 *
	 * @param string $bucket Name of the endpoint.
	 * @param int    $limit  Requests allowed per window.
	 * @param int    $window Window in seconds.
	 * @return bool Whether the caller is over the limit.
	 */
	public static function rate_limited( $bucket, $limit, $window = 60 ) {
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key   = 'wcdc_rl_' . md5( $bucket . '|' . $ip );
		$count = (int) get_transient( $key );

		if ( $count >= (int) $limit ) {
			return true;
		}
		set_transient( $key, $count + 1, (int) $window );
		return false;
	}

	/**
	 * Whether the payment domain URL and shared secret are both set.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		return '' !== self::get( 'payment_url' ) && '' !== self::get( 'shared_secret' );
	}

	/**
	 * Activation: create settings, import the pre-2.0 option, make sure a secret exists.
	 */
	public static function install() {
		$settings = get_option( self::OPTION, null );

		if ( ! is_array( $settings ) ) {
			$settings = self::import_legacy( get_option( self::LEGACY_OPTION, array() ) );
		}

		// No secret is invented here: one the payment domain has never seen would only break checkouts.
		// Pair with a connection code (or enter both values) instead.
		update_option( self::OPTION, wp_parse_args( $settings, self::defaults() ) );
	}

	/**
	 * Map the old cuschkcart_* option onto the new keys.
	 *
	 * @param mixed $legacy Old option value.
	 * @return array
	 */
	private static function import_legacy( $legacy ) {
		if ( ! is_array( $legacy ) || empty( $legacy ) ) {
			return array();
		}

		$map    = array(
			'cuschkcart_order_btn_txt'            => 'button_text',
			'cuschkcart_mdomain_url'              => 'payment_url',
			'cuschkcart_order_gateway_name'       => 'gateway_name',
			'cuschkcart_order_gateway_description' => 'gateway_description',
		);
		$result = array();

		foreach ( $map as $old => $new ) {
			if ( isset( $legacy[ $old ] ) && '' !== $legacy[ $old ] ) {
				$result[ $new ] = sanitize_text_field( $legacy[ $old ] );
			}
		}
		if ( ! empty( $result['payment_url'] ) ) {
			$result['payment_url'] = esc_url_raw( $result['payment_url'], array( 'http', 'https' ) );
		}

		$result['show_loader']        = ( isset( $legacy['cuschkcart_order_redirect_popup'] ) && 'off' === $legacy['cuschkcart_order_redirect_popup'] ) ? 'no' : 'yes';
		$result['use_custom_gateway'] = ( isset( $legacy['cuschkcart_order_custom_gateway'] ) && 'on' === $legacy['cuschkcart_order_custom_gateway'] ) ? 'yes' : 'no';
		$result['send_customer_data'] = ( isset( $legacy['cuschkcart_order_checkout_fields'] ) && 'off' === $legacy['cuschkcart_order_checkout_fields'] ) ? 'no' : 'yes';

		return $result;
	}

	/**
	 * Parse a connection code from the payment domain: "wcpdc1." + base64url({"u":url,"s":secret}).
	 *
	 * @param string $code Pasted code.
	 * @return array|null {u: string, s: string} or null if invalid.
	 */
	public static function decode_connection_code( $code ) {
		$code = trim( $code );
		if ( 0 !== strpos( $code, 'wcpdc1.' ) ) {
			return null;
		}

		$json = WCDC_Signer::base64url_decode( substr( $code, 7 ) );
		$data = false === $json ? null : json_decode( $json, true );
		if ( ! is_array( $data ) || empty( $data['u'] ) || empty( $data['s'] ) || ! is_string( $data['u'] ) || ! is_string( $data['s'] ) ) {
			return null;
		}

		$url    = esc_url_raw( $data['u'], array( 'http', 'https' ) );
		$secret = preg_replace( '/[^A-Za-z0-9]/', '', $data['s'] );
		if ( '' === $url || strlen( $secret ) < 32 ) {
			return null;
		}

		return array(
			'u' => $url,
			's' => $secret,
		);
	}

	/**
	 * Ask the payment domain to confirm it knows this store and agrees on the secret.
	 *
	 * @return array {ok: bool, message: string, warnings: string[]}
	 */
	public static function run_connection_test() {
		$fail = static function ( $message ) {
			return array(
				'ok'       => false,
				'message'  => $message,
				'warnings' => array(),
			);
		};

		if ( ! self::is_configured() ) {
			return $fail( __( 'Enter the payment domain URL and shared secret first.', 'main-domain-checkout' ) );
		}

		$token    = WCDC_Signer::encode(
			array(
				'action'   => 'ping',
				'origin'   => home_url( '/' ),
				'currency' => get_woocommerce_currency(),
			),
			self::get( 'shared_secret' )
		);
		$response = wp_safe_remote_post(
			add_query_arg( 'rest_route', '/wcpdc/v1/ping', self::get( 'payment_url' ) ),
			array(
				'timeout'     => 15,
				'redirection' => 2,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( array( 'token' => $token ) ),
			)
		);

		if ( is_wp_error( $response ) ) {
			/* translators: %s: error message. */
			return $fail( sprintf( __( 'Could not reach the payment domain: %s', 'main-domain-checkout' ), $response->get_error_message() ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 401 === $code ) {
			return $fail( __( 'The payment domain rejected the secret. Check that both sides use the same shared secret.', 'main-domain-checkout' ) );
		}
		if ( 404 === $code && is_array( $body ) && isset( $body['code'] ) && 'wcpdc_unknown_store' === $body['code'] ) {
			/* translators: %s: this site's URL. */
			return $fail( sprintf( __( 'The payment domain does not have this store registered. Add %s under its Sub Domain Checkout settings.', 'main-domain-checkout' ), home_url( '/' ) ) );
		}
		if ( 200 !== $code || ! is_array( $body ) || empty( $body['token'] ) ) {
			/* translators: %d: HTTP status code. */
			return $fail( sprintf( __( 'Unexpected answer from the payment domain (HTTP %d). Is the Sub Domain Checkout plugin active there?', 'main-domain-checkout' ), $code ) );
		}

		$pong = WCDC_Signer::decode( (string) $body['token'], self::secrets() );
		if ( is_wp_error( $pong ) || ! isset( $pong['action'] ) || 'pong' !== $pong['action'] ) {
			return $fail( __( 'The payment domain answered, but its reply could not be verified.', 'main-domain-checkout' ) );
		}

		$warnings = array();
		if ( isset( $pong['currency'] ) ) {
			self::remember_payment_currency( (string) $pong['currency'] );
		}
		if ( isset( $pong['version'] ) ) {
			update_option( 'wcdc_payment_version', preg_replace( '/[^0-9A-Za-z.\-]/', '', (string) $pong['version'] ), false );
		}
		if ( isset( $pong['info'] ) ) {
			self::remember_payment_info( $pong['info'] );
			$check = self::calc_check();
			if ( $check ) {
				$warnings = array_merge( $warnings, $check['notes'] );
			}
		}
		return array(
			'ok'       => true,
			/* translators: %s: payment domain site name. */
			'message'  => sprintf( __( 'Connected to %s. The secret matches and this store is registered.', 'main-domain-checkout' ), isset( $pong['site'] ) ? sanitize_text_field( (string) $pong['site'] ) : __( 'the payment domain', 'main-domain-checkout' ) ),
			'warnings' => $warnings,
		);
	}
}
