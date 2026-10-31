<?php
/**
 * Per-store rules: order size, volume limits, allowed gateways and automatic pause.
 *
 * @package SubDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether a store's customer may pay here right now, and says why not in plain words.
 */
final class WCPDC_Rules {

	/**
	 * Units a time window can be set in.
	 *
	 * @var string[]
	 */
	const UNITS = array( 'minutes', 'hours', 'days', 'months' );

	/**
	 * Clean a window typed in a form.
	 *
	 * @param mixed  $number  Amount of time.
	 * @param mixed  $unit    One of UNITS.
	 * @param int    $default Default amount.
	 * @param string $fallback Default unit.
	 * @return array n (int), unit (string).
	 */
	public static function clean_window( $number, $unit, $default, $fallback ) {
		$unit   = is_scalar( $unit ) && in_array( (string) $unit, self::UNITS, true ) ? (string) $unit : $fallback;
		$number = is_scalar( $number ) ? absint( $number ) : 0;
		$number = $number < 1 ? (int) $default : $number;

		return array(
			'n'    => min( $number, 'months' === $unit ? 120 : 9999 ),
			'unit' => $unit,
		);
	}

	/**
	 * Start of a rolling window that ends now.
	 *
	 * @param int    $n    Amount of time.
	 * @param string $unit Unit.
	 * @return int Unix timestamp.
	 */
	public static function window_start( $n, $unit ) {
		$n = max( 1, (int) $n );

		switch ( $unit ) {
			case 'minutes':
				return time() - $n * MINUTE_IN_SECONDS;
			case 'hours':
				return time() - $n * HOUR_IN_SECONDS;
			case 'months':
				$start = strtotime( '-' . $n . ' months' );
				return false !== $start ? $start : time() - $n * 30 * DAY_IN_SECONDS;
		}
		return time() - $n * DAY_IN_SECONDS;
	}

	/**
	 * A window in words, for example "24 hours" or "1 month".
	 *
	 * @param int    $n    Amount of time.
	 * @param string $unit Unit.
	 * @return string
	 */
	public static function window_label( $n, $unit ) {
		$n = max( 1, (int) $n );

		switch ( $unit ) {
			case 'minutes':
				/* translators: %d: number of minutes. */
				return sprintf( _n( '%d minute', '%d minutes', $n, 'sub-domain-checkout' ), $n );
			case 'hours':
				/* translators: %d: number of hours. */
				return sprintf( _n( '%d hour', '%d hours', $n, 'sub-domain-checkout' ), $n );
			case 'months':
				/* translators: %d: number of months. */
				return sprintf( _n( '%d month', '%d months', $n, 'sub-domain-checkout' ), $n );
		}
		/* translators: %d: number of days. */
		return sprintf( _n( '%d day', '%d days', $n, 'sub-domain-checkout' ), $n );
	}

	/**
	 * Unit names for a dropdown.
	 *
	 * @return string[]
	 */
	public static function unit_names() {
		return array(
			'minutes' => __( 'minutes', 'sub-domain-checkout' ),
			'hours'   => __( 'hours', 'sub-domain-checkout' ),
			'days'    => __( 'days', 'sub-domain-checkout' ),
			'months'  => __( 'months', 'sub-domain-checkout' ),
		);
	}

	/**
	 * Default rules: nothing limited.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'min'          => 0.0,
			'max'          => 0.0,
			'day_orders'   => 0,
			'day_amount'   => 0.0,
			'day_n'        => 24,
			'day_unit'     => 'hours',
			'month_orders' => 0,
			'month_amount' => 0.0,
			'month_n'      => 30,
			'month_unit'   => 'days',
			'gateways'     => array(),
			'pause_on'     => '',
			'limit_message' => '',
		);
	}

	/**
	 * Rules of a store, with defaults filled in.
	 *
	 * @param array $store Store.
	 * @return array
	 */
	public static function get( array $store ) {
		$saved = isset( $store['rules'] ) && is_array( $store['rules'] ) ? $store['rules'] : array();
		$rules = wp_parse_args( $saved, self::defaults() );

		$rules['gateways'] = is_array( $rules['gateways'] ) ? array_values( array_map( 'strval', $rules['gateways'] ) ) : array();
		return $rules;
	}

	/**
	 * Clean the rules form.
	 *
	 * @param array $input Raw form values (already unslashed).
	 * @return array
	 */
	public static function sanitize( array $input ) {
		$amount = static function ( $key ) use ( $input ) {
			return isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? max( 0.0, (float) wc_format_decimal( (string) $input[ $key ] ) ) : 0.0;
		};
		$count  = static function ( $key ) use ( $input ) {
			return isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? absint( $input[ $key ] ) : 0;
		};

		$date = isset( $input['pause_on'] ) && is_scalar( $input['pause_on'] ) ? trim( (string) $input['pause_on'] ) : '';
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			$date = '';
		}

		$gateways = isset( $input['gateways'] ) && is_array( $input['gateways'] ) ? array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $input['gateways'] ) ) ) ) : array();

		$first  = self::clean_window( isset( $input['day_n'] ) ? $input['day_n'] : 0, isset( $input['day_unit'] ) ? $input['day_unit'] : '', 24, 'hours' );
		$second = self::clean_window( isset( $input['month_n'] ) ? $input['month_n'] : 0, isset( $input['month_unit'] ) ? $input['month_unit'] : '', 30, 'days' );

		return array(
			'day_n'        => $first['n'],
			'day_unit'     => $first['unit'],
			'month_n'      => $second['n'],
			'month_unit'   => $second['unit'],
			'min'          => $amount( 'min' ),
			'max'          => $amount( 'max' ),
			'day_orders'   => $count( 'day_orders' ),
			'day_amount'   => $amount( 'day_amount' ),
			'month_orders' => $count( 'month_orders' ),
			'month_amount' => $amount( 'month_amount' ),
			'gateways'     => $gateways,
			'pause_on'     => $date,
			'limit_message' => isset( $input['limit_message'] ) && is_scalar( $input['limit_message'] ) ? mb_substr( sanitize_text_field( (string) $input['limit_message'] ), 0, 200 ) : '',
		);
	}

	/**
	 * Whether the automatic pause date has been reached (start of that day, site time zone).
	 *
	 * @param array $store Store.
	 * @return bool
	 */
	public static function auto_paused( array $store ) {
		$rules = self::get( $store );
		if ( '' === $rules['pause_on'] ) {
			return false;
		}
		$start = date_create( $rules['pause_on'] . ' 00:00:00', wp_timezone() );
		return $start && time() >= $start->getTimestamp();
	}

	/**
	 * Whether a store is paused, by hand or by its date.
	 *
	 * @param array $store Store.
	 * @return bool
	 */
	public static function is_paused( array $store ) {
		return ! empty( $store['paused'] ) || self::auto_paused( $store );
	}

	/**
	 * What a store has paid here since a moment.
	 *
	 * @param array $store Store.
	 * @param int   $since Unix timestamp the window starts at.
	 * @return array orders (int), amount (float).
	 */
	public static function usage( array $store, $since ) {
		global $wpdb;

		$statuses = array_merge( WCPDC_Ledger::paid_statuses(), array( 'refunded' ) );
		$marks    = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$table    = WCPDC_Ledger::table();

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) AS orders, COALESCE(SUM(total), 0) AS amount FROM {$table} WHERE store_key = %s AND created_at > %s AND status IN ({$marks})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.UnfinishedPrepare
				array_merge( array( WCPDC_Settings::normalize( $store['url'] ), gmdate( 'Y-m-d H:i:s', (int) $since ) ), $statuses )
			)
		);

		return array(
			'orders' => $row ? (int) $row->orders : 0,
			'amount' => $row ? (float) $row->amount : 0.0,
		);
	}

	/**
	 * Why this store's customer cannot pay right now. Empty when they can.
	 *
	 * @param array  $store    Store.
	 * @param float  $total    Order total (0 when not known yet).
	 * @param string $currency Order currency.
	 * @return string
	 */
	public static function refusal( array $store, $total = 0.0, $currency = '' ) {
		if ( self::is_paused( $store ) ) {
			return WCPDC_Settings::pause_message( $store );
		}

		$rules    = self::get( $store );
		$total    = (float) $total;
		$currency = '' !== $currency ? $currency : get_woocommerce_currency();
		$money    = static function ( $amount ) use ( $currency ) {
			return html_entity_decode( wp_strip_all_tags( wc_price( $amount, array( 'currency' => $currency ) ) ), ENT_QUOTES, 'UTF-8' );
		};

		if ( $total > 0 ) {
			if ( $rules['min'] > 0 && $total < $rules['min'] ) {
				/* translators: %s: minimum order amount. */
				return sprintf( __( 'The minimum order amount for this payment is %s. Please add more to your cart.', 'sub-domain-checkout' ), $money( $rules['min'] ) );
			}
			if ( $rules['max'] > 0 && $total > $rules['max'] ) {
				/* translators: %s: maximum order amount. */
				return sprintf( __( 'The maximum order amount for this payment is %s. Please reduce your order or contact customer support.', 'sub-domain-checkout' ), $money( $rules['max'] ) );
			}
		}

		$busy = '' !== $rules['limit_message'] ? $rules['limit_message'] : __( 'Sorry, we cannot take more payments for this store right now. Please try again later or contact customer support.', 'sub-domain-checkout' );

		if ( $rules['day_orders'] > 0 || $rules['day_amount'] > 0 ) {
			$day = self::usage( $store, self::window_start( $rules['day_n'], $rules['day_unit'] ) );
			if ( ( $rules['day_orders'] > 0 && $day['orders'] + 1 > $rules['day_orders'] ) || ( $rules['day_amount'] > 0 && $day['amount'] + $total > $rules['day_amount'] + 0.00001 ) ) {
				/* translators: %s: time window such as "24 hours". */
				self::alert_admin( $store, 'day', sprintf( __( 'its first limit (per %s)', 'sub-domain-checkout' ), self::window_label( $rules['day_n'], $rules['day_unit'] ) ) );
				return $busy;
			}
		}
		if ( $rules['month_orders'] > 0 || $rules['month_amount'] > 0 ) {
			$month = self::usage( $store, self::window_start( $rules['month_n'], $rules['month_unit'] ) );
			if ( ( $rules['month_orders'] > 0 && $month['orders'] + 1 > $rules['month_orders'] ) || ( $rules['month_amount'] > 0 && $month['amount'] + $total > $rules['month_amount'] + 0.00001 ) ) {
				/* translators: %s: time window such as "30 days". */
				self::alert_admin( $store, 'month', sprintf( __( 'its second limit (per %s)', 'sub-domain-checkout' ), self::window_label( $rules['month_n'], $rules['month_unit'] ) ) );
				return $busy;
			}
		}

		// Is there still a payment gateway that can take this payment?
		$enabled = array_keys( WCPDC_Gateways::enabled() );
		if ( ! empty( $enabled ) && empty( WCPDC_Gateways::eligible( $store, $total, $currency, $enabled ) ) ) {
			self::alert_admin( $store, 'gateways', __( 'the limits of every payment gateway it may use', 'sub-domain-checkout' ) );
			return '' !== $rules['limit_message'] ? $rules['limit_message'] : __( 'Sorry, no payment method is available right now. Please try again later or contact customer support.', 'sub-domain-checkout' );
		}

		return '';
	}

	/**
	 * What is happening with a store right now, in words for the admin.
	 *
	 * @param array $store Store.
	 * @return array code (ok|paused|auto|day|month|gateways) and text.
	 */
	public static function state( array $store ) {
		if ( ! empty( $store['paused'] ) ) {
			return array(
				'code' => 'paused',
				'text' => __( 'Paused by you. Its customers are told payments are unavailable.', 'sub-domain-checkout' ),
			);
		}
		if ( self::auto_paused( $store ) ) {
			$rules = self::get( $store );
			return array(
				'code' => 'auto',
				/* translators: %s: date. */
				'text' => sprintf( __( 'Paused automatically since %s.', 'sub-domain-checkout' ), $rules['pause_on'] ),
			);
		}

		$rules = self::get( $store );
		$day   = self::usage( $store, self::window_start( $rules['day_n'], $rules['day_unit'] ) );
		if ( ( $rules['day_orders'] > 0 && $day['orders'] >= $rules['day_orders'] ) || ( $rules['day_amount'] > 0 && $day['amount'] >= $rules['day_amount'] ) ) {
			return array(
				'code' => 'day',
				/* translators: %s: time window such as "24 hours". */
				'text' => sprintf( __( 'The first limit (per %s) is reached. New payments from this store are refused until it drops.', 'sub-domain-checkout' ), self::window_label( $rules['day_n'], $rules['day_unit'] ) ),
			);
		}
		$month = self::usage( $store, self::window_start( $rules['month_n'], $rules['month_unit'] ) );
		if ( ( $rules['month_orders'] > 0 && $month['orders'] >= $rules['month_orders'] ) || ( $rules['month_amount'] > 0 && $month['amount'] >= $rules['month_amount'] ) ) {
			return array(
				'code' => 'month',
				/* translators: %s: time window such as "30 days". */
				'text' => sprintf( __( 'The second limit (per %s) is reached. New payments from this store are refused until it drops.', 'sub-domain-checkout' ), self::window_label( $rules['month_n'], $rules['month_unit'] ) ),
			);
		}

		$enabled = array_keys( WCPDC_Gateways::enabled() );
		if ( ! empty( $enabled ) && empty( WCPDC_Gateways::eligible( $store, 0.0, get_woocommerce_currency(), $enabled ) ) ) {
			return array(
				'code' => 'gateways',
				'text' => __( 'Every gateway this store may use has reached its limit, or none is allowed. New payments are refused.', 'sub-domain-checkout' ),
			);
		}

		return array(
			'code' => 'ok',
			'text' => '',
		);
	}

	/**
	 * Email the admin once in a while when a store's customers are being turned away.
	 *
	 * @param array  $store Store.
	 * @param string $kind  Which limit.
	 * @param string $what  Description of the limit.
	 */
	private static function alert_admin( array $store, $kind, $what ) {
		if ( 'yes' !== WCPDC_Settings::get( 'alerts_enabled' ) ) {
			return;
		}
		$key = 'wcpdc_limit_alert_' . md5( $store['url'] . '|' . $kind );
		if ( false !== get_transient( $key ) ) {
			return;
		}
		set_transient( $key, 1, 12 * HOUR_IN_SECONDS );

		$to   = WCPDC_Settings::get( 'alert_email' );
		$name = '' !== $store['name'] ? $store['name'] : (string) wp_parse_url( $store['url'], PHP_URL_HOST );
		wp_mail(
			'' !== $to ? $to : get_option( 'admin_email' ),
			/* translators: 1: site name, 2: store name. */
			sprintf( __( '[%1$s] %2$s is being turned away', 'sub-domain-checkout' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), $name ),
			sprintf(
				/* translators: 1: store name, 2: which limit, 3: Stores tab URL. */
				__( "Customers of %1\$s were told payments are not available, because of %2\$s.

Review the limits on the Stores tab:
%3\$s

(You get at most one of these emails every 12 hours per limit.)", 'sub-domain-checkout' ),
				$name,
				$what,
				WCPDC_Admin::tab_url( 'stores' )
			)
		);
	}
}
