<?php
/**
 * Payment gateway limits and load balancing for store payments.
 *
 * @package SubDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Lets the admin cap how many orders / how much money each gateway takes in a time window of their choice, and spread customers across
 * several gateways. With nothing configured every gateway behaves exactly as before.
 */
final class WCPDC_Gateways {

	const OPTION   = 'wcpdc_gateways';
	const DB_OPT   = 'wcpdc_usage_db';
	const RESERVED = 30; // Minutes an unpaid order keeps its place in a gateway's limit.

	/**
	 * Usage table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'wcpdc_gateway_usage';
	}

	/**
	 * Create the usage table.
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_id bigint(20) unsigned NOT NULL,
			gateway varchar(100) NOT NULL DEFAULT '',
			amount decimal(19,4) NOT NULL DEFAULT 0,
			currency varchar(10) NOT NULL DEFAULT '',
			state varchar(10) NOT NULL DEFAULT 'reserved',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY order_id (order_id),
			KEY gateway_created (gateway, created_at)
		) {$charset};"
		);

		update_option( self::DB_OPT, '1' );
	}

	/**
	 * Create the table when the plugin was updated without being reactivated.
	 */
	public static function maybe_install() {
		if ( '1' !== get_option( self::DB_OPT ) ) {
			self::install();
		}
	}

	/**
	 * Hook into WooCommerce.
	 */
	public function register() {
		add_action( 'init', array( __CLASS__, 'maybe_install' ), 6 );
		add_filter( 'woocommerce_available_payment_gateways', array( $this, 'filter_gateways' ), 90 );
		add_filter( 'woocommerce_no_available_payment_methods_message', array( $this, 'no_methods_message' ) );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'sync' ), 30 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'sync_order' ), 30 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'sync' ), 30 );
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'sync' ), 30 );
	}

	/**
	 * Saved settings: load-balancing mode and one entry per gateway.
	 *
	 * @return array
	 */
	public static function settings() {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();

		$saved = wp_parse_args(
			$saved,
			array(
				'mode'     => 'off',
				'gateways' => array(),
			)
		);
		if ( ! in_array( $saved['mode'], array( 'off', 'round_robin', 'least_used', 'priority' ), true ) ) {
			$saved['mode'] = 'off';
		}
		$saved['gateways'] = is_array( $saved['gateways'] ) ? $saved['gateways'] : array();

		return $saved;
	}

	/**
	 * Settings of one gateway.
	 *
	 * @param string $id Gateway ID.
	 * @return array use (bool), orders (int, 0 = no limit), amount (float, 0 = no limit), priority (int).
	 */
	public static function config( $id ) {
		$all = self::settings();
		$one = isset( $all['gateways'][ $id ] ) && is_array( $all['gateways'][ $id ] ) ? $all['gateways'][ $id ] : array();

		return array(
			'use'      => ! isset( $one['use'] ) || ! empty( $one['use'] ),
			'orders'   => isset( $one['orders'] ) ? absint( $one['orders'] ) : 0,
			'amount'   => isset( $one['amount'] ) ? max( 0.0, (float) $one['amount'] ) : 0.0,
			'priority' => isset( $one['priority'] ) ? (int) $one['priority'] : 10,
			'window_n' => isset( $one['window_n'] ) ? max( 1, (int) $one['window_n'] ) : 24,
			'window_unit' => isset( $one['window_unit'] ) && in_array( $one['window_unit'], WCPDC_Rules::UNITS, true ) ? $one['window_unit'] : 'hours',
		);
	}

	/**
	 * Gateways switched on in WooCommerce.
	 *
	 * @return string[] ID => title.
	 */
	public static function enabled() {
		$out = array();
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return $out;
		}
		foreach ( WC()->payment_gateways()->payment_gateways() as $id => $gateway ) {
			if ( 'yes' === $gateway->enabled ) {
				$out[ (string) $id ] = wp_strip_all_tags( $gateway->get_method_title() );
			}
		}
		return $out;
	}

	/**
	 * What a gateway has taken inside its time window (paid orders plus recent unpaid ones that are still being completed).
	 *
	 * @param string $id       Gateway ID.
	 * @param string $currency Currency the amount is counted in. Orders in other currencies count as orders only.
	 * @return array orders (int), amount (float).
	 */
	public static function usage( $id, $currency ) {
		global $wpdb;

		$config = self::config( $id );

		// The order this visitor is paying right now is not "already taken": counting it would hide its own gateway.
		$own     = 0;
		$pending = 0;
		if ( function_exists( 'WC' ) && WC()->session ) {
			$handoff = WCPDC_Handoff::get();
			$own     = isset( $handoff['pay_order'] ) ? (int) $handoff['pay_order'] : 0;
			$pending = (int) WC()->session->get( 'order_awaiting_payment' );
		}

		$table = self::table();
		$row   = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) AS orders, COALESCE(SUM(CASE WHEN currency = %s THEN amount ELSE 0 END), 0) AS amount FROM {$table} WHERE gateway = %s AND order_id NOT IN (%d, %d) AND created_at > %s AND (state = 'paid' OR (state = 'reserved' AND created_at > %s))", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				strtoupper( (string) $currency ),
				(string) $id,
				$own,
				$pending,
				gmdate( 'Y-m-d H:i:s', WCPDC_Rules::window_start( $config['window_n'], $config['window_unit'] ) ),
				gmdate( 'Y-m-d H:i:s', time() - self::RESERVED * MINUTE_IN_SECONDS )
			)
		);

		return array(
			'orders' => $row ? (int) $row->orders : 0,
			'amount' => $row ? (float) $row->amount : 0.0,
		);
	}

	/**
	 * Whether one more order of this size still fits inside a gateway's limits.
	 *
	 * @param string $id       Gateway ID.
	 * @param float  $total    Order total.
	 * @param string $currency Order currency.
	 * @return bool
	 */
	public static function fits( $id, $total, $currency ) {
		$config = self::config( $id );
		if ( $config['orders'] < 1 && $config['amount'] <= 0 ) {
			return true;
		}

		$usage = self::usage( $id, $currency );
		if ( $config['orders'] > 0 && $usage['orders'] + 1 > $config['orders'] ) {
			return false;
		}
		if ( $config['amount'] > 0 && $usage['amount'] + (float) $total > $config['amount'] + 0.00001 ) {
			return false;
		}
		return true;
	}

	/**
	 * Gateways that may take this payment: used for store payments, allowed for the store, and inside their limits.
	 * Ordered by priority.
	 *
	 * @param array    $store      Store.
	 * @param float    $total      Order total.
	 * @param string   $currency   Order currency.
	 * @param string[] $candidates Gateway IDs to choose from.
	 * @return string[]
	 */
	public static function eligible( array $store, $total, $currency, array $candidates ) {
		$allowed = WCPDC_Rules::get( $store );
		$allowed = $allowed['gateways'];
		$list    = array();

		foreach ( $candidates as $id ) {
			$id     = (string) $id;
			$config = self::config( $id );
			if ( ! $config['use'] || ( ! empty( $allowed ) && ! in_array( $id, $allowed, true ) ) || ! self::fits( $id, $total, $currency ) ) {
				continue;
			}
			$list[ $id ] = $config['priority'];
		}

		asort( $list, SORT_NUMERIC );
		return array_map( 'strval', array_keys( $list ) );
	}

	/**
	 * Choose one gateway from the eligible ones.
	 *
	 * @param string[] $ids      Eligible gateway IDs, best priority first.
	 * @param string   $mode     round_robin, least_used or priority.
	 * @param string   $currency Currency for amount usage.
	 * @return string
	 */
	public static function pick( array $ids, $mode, $currency ) {
		if ( empty( $ids ) ) {
			return '';
		}

		if ( 'round_robin' === $mode ) {
			$last  = (string) get_option( 'wcpdc_rr_last', '' );
			$index = array_search( $last, $ids, true );
			$next  = false === $index ? $ids[0] : $ids[ ( (int) $index + 1 ) % count( $ids ) ];
			update_option( 'wcpdc_rr_last', $next, false );
			return $next;
		}

		if ( 'least_used' === $mode ) {
			$best  = $ids[0];
			$score = null;
			foreach ( $ids as $id ) {
				$config = self::config( $id );
				$usage  = self::usage( $id, $currency );
				$ratios = array();
				if ( $config['orders'] > 0 ) {
					$ratios[] = $usage['orders'] / $config['orders'];
				}
				if ( $config['amount'] > 0 ) {
					$ratios[] = $usage['amount'] / $config['amount'];
				}
				// Gateways without a limit are compared by how many orders they took.
				$value = empty( $ratios ) ? $usage['orders'] / 1000 : max( $ratios );
				if ( null === $score || $value < $score ) {
					$score = $value;
					$best  = $id;
				}
			}
			return $best;
		}

		return $ids[0];
	}

	/**
	 * Show store customers only the gateways that may take their payment right now.
	 *
	 * @param array $gateways Available gateways, ID => gateway.
	 * @return array
	 */
	public function filter_gateways( $gateways ) {
		if ( ! is_array( $gateways ) || ( is_admin() && ! wp_doing_ajax() ) ) {
			return $gateways;
		}

		$handoff = WCPDC_Handoff::get();
		$store   = $handoff && ! empty( $handoff['store_url'] ) ? WCPDC_Settings::find_store( $handoff['store_url'] ) : null;
		if ( ! $store ) {
			return $gateways;
		}

		if ( WCPDC_Rules::is_paused( $store ) ) {
			return array();
		}

		$total    = isset( $handoff['total'] ) ? (float) $handoff['total'] : 0.0;
		$currency = isset( $handoff['currency'] ) ? (string) $handoff['currency'] : get_woocommerce_currency();
		$ids      = self::eligible( $store, $total, $currency, array_keys( $gateways ) );
		$settings = self::settings();

		if ( ! empty( $ids ) && 'off' !== $settings['mode'] ) {
			// Keep the customer on the same gateway while it stays eligible, so the page does not change on reload.
			$chosen = isset( $handoff['gateway'] ) && in_array( $handoff['gateway'], $ids, true ) ? $handoff['gateway'] : self::pick( $ids, $settings['mode'], $currency );
			if ( ! isset( $handoff['gateway'] ) || $handoff['gateway'] !== $chosen ) {
				WCPDC_Handoff::remember( array( 'gateway' => $chosen ) );
			}
			$ids = array( $chosen );
		}

		return array_intersect_key( $gateways, array_flip( $ids ) );
	}

	/**
	 * Message when no gateway is left for a store customer.
	 *
	 * @param string $message Default message.
	 * @return string
	 */
	public function no_methods_message( $message ) {
		return WCPDC_Handoff::get() ? __( 'Sorry, no payment method is available right now. Please go back to the store and try again later, or contact customer support.', 'sub-domain-checkout' ) : $message;
	}

	/**
	 * Record an order against its gateway (or update it) from an order ID.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function sync( $order_id ) {
		$order = wc_get_order( absint( $order_id ) );
		if ( $order instanceof WC_Order ) {
			self::sync_order( $order );
		}
	}

	/**
	 * Record an order against its gateway (or update it).
	 *
	 * @param WC_Order $order Order.
	 */
	public static function sync_order( $order ) {
		global $wpdb;

		if ( ! $order instanceof WC_Order || '' === $order->get_meta( '_wcpdc_store_url' ) || $order->has_status( 'checkout-draft' ) ) {
			return;
		}
		$gateway = (string) $order->get_payment_method();
		if ( '' === $gateway ) {
			return;
		}

		// Remember which order this visitor is paying, so it is left out of its own limit check.
		if ( ! $order->is_paid() && WCPDC_Handoff::get() ) {
			WCPDC_Handoff::remember( array( 'pay_order' => $order->get_id() ) );
		}

		if ( $order->is_paid() || $order->has_status( array( 'on-hold', 'refunded' ) ) ) {
			$state = 'paid';
		} elseif ( $order->has_status( array( 'failed', 'cancelled', 'trash' ) ) ) {
			$state = 'released';
		} else {
			$state = 'reserved';
		}

		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'INSERT INTO ' . self::table() . ' (order_id, gateway, amount, currency, state, created_at, updated_at) VALUES (%d, %s, %f, %s, %s, %s, %s) ON DUPLICATE KEY UPDATE gateway = VALUES(gateway), amount = VALUES(amount), currency = VALUES(currency), state = VALUES(state), updated_at = VALUES(updated_at)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$order->get_id(),
				$gateway,
				(float) $order->get_total(),
				strtoupper( (string) $order->get_currency() ),
				$state,
				$now,
				$now
			)
		);
	}

	/**
	 * Forget old rows (a window can be up to 10 years, so keep a generous 400 days).
	 */
	public static function prune() {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE created_at < %s', gmdate( 'Y-m-d H:i:s', time() - 400 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}
}
