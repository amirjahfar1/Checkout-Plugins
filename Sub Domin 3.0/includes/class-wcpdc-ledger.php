<?php
/**
 * Transaction ledger: one row per store order, kept in sync with the WooCommerce order.
 *
 * @package SubDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores and queries the per-store transaction history shown under Sub Domain Checkout > Transactions.
 *
 * One row per (store, store order). A row starts as "started" when the customer arrives from the
 * store, then follows the payment order. The WooCommerce order stays the source of truth for
 * everything except "started" rows and delivery tracking (notify_*), so the rest can be rebuilt.
 */
final class WCPDC_Ledger {

	const DB_VERSION = '2';
	const DB_OPTION  = 'wcpdc_db_version';

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'wcpdc_transactions';
	}

	/**
	 * Create or update the table.
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			store_ref char(32) NOT NULL,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			store_key varchar(191) NOT NULL,
			store_url varchar(255) NOT NULL,
			store_name varchar(100) NOT NULL DEFAULT '',
			store_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'started',
			total decimal(19,4) NOT NULL DEFAULT 0,
			refunded decimal(19,4) NOT NULL DEFAULT 0,
			currency varchar(10) NOT NULL DEFAULT '',
			customer_name varchar(200) NOT NULL DEFAULT '',
			customer_email varchar(100) NOT NULL DEFAULT '',
			payment_method varchar(100) NOT NULL DEFAULT '',
			reference varchar(100) NOT NULL DEFAULT '',
			returned_at datetime DEFAULT NULL,
			notify_status varchar(10) NOT NULL DEFAULT '',
			notify_attempts smallint(5) unsigned NOT NULL DEFAULT 0,
			notify_next datetime DEFAULT NULL,
			notify_error varchar(255) NOT NULL DEFAULT '',
			notified_at datetime DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY store_ref (store_ref),
			KEY order_id (order_id),
			KEY store_key (store_key),
			KEY status (status),
			KEY notify_status (notify_status),
			KEY created_at (created_at)
		) {$charset};"
		);

		update_option( self::DB_OPTION, self::DB_VERSION );
	}

	/**
	 * Create or upgrade the table when the plugin was updated without being reactivated.
	 *
	 * Version 1 keyed rows by payment order. The table only holds derived data, so it is dropped
	 * and rebuilt from orders.
	 */
	public static function maybe_upgrade() {
		global $wpdb;

		$version = get_option( self::DB_OPTION );
		if ( self::DB_VERSION === $version ) {
			return;
		}

		// Two requests must not upgrade at once.
		if ( false !== get_transient( 'wcpdc_db_upgrade_lock' ) ) {
			return;
		}
		set_transient( 'wcpdc_db_upgrade_lock', 1, MINUTE_IN_SECONDS );

		if ( '1' === $version ) {
			$table = self::table();
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			self::install();
			self::rebuild();
			return;
		}

		self::install();
	}

	/**
	 * Keep the ledger in step with orders.
	 */
	public function register() {
		// On init, not plugins_loaded: the upgrade queries orders and needs WooCommerce fully loaded.
		add_action( 'init', array( __CLASS__, 'maybe_upgrade' ), 5 );

		add_action( 'woocommerce_new_order', array( __CLASS__, 'sync_order' ), 20 );
		add_action( 'woocommerce_update_order', array( __CLASS__, 'sync_order' ), 20 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'sync_order' ), 20 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'sync_order' ), 20 );
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'sync_order' ), 20 );
	}

	/**
	 * Link that opens a store order in the store's admin (WooCommerce redirects to the new orders screen if needed).
	 *
	 * @param string $store_url      Store URL.
	 * @param int    $store_order_id Store order ID.
	 * @return string
	 */
	public static function store_order_url( $store_url, $store_order_id ) {
		return trailingslashit( (string) $store_url ) . 'wp-admin/post.php?post=' . absint( $store_order_id ) . '&action=edit';
	}

	/**
	 * One ledger row by its reference.
	 *
	 * @param string $ref Value from ref().
	 * @return object|null
	 */
	public static function get_by_ref( $ref ) {
		global $wpdb;

		$table = self::table();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE store_ref = %s", $ref ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Stable key for "order N on store S".
	 *
	 * @param string $store_url      Store URL.
	 * @param int    $store_order_id Store order ID.
	 * @return string
	 */
	public static function ref( $store_url, $store_order_id ) {
		return md5( WCPDC_Settings::normalize( $store_url ) . '#' . absint( $store_order_id ) );
	}

	/**
	 * Record that a customer arrived from a store, before any payment order exists.
	 *
	 * @param array $store    Registered store.
	 * @param array $checkout Clean payload from the handoff.
	 */
	public static function record_started( array $store, array $checkout ) {
		global $wpdb;

		$ref   = self::ref( $store['url'], $checkout['order_id'] );
		$table = self::table();
		$now   = current_time( 'mysql', true );

		$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE store_ref = %s", $ref ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $existing ) {
			// Already known (a retry or a payment order exists). Only touch the clock.
			$wpdb->update( $table, array( 'updated_at' => $now ), array( 'id' => (int) $existing ), array( '%s' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return;
		}

		$billing = isset( $checkout['billing'] ) && is_array( $checkout['billing'] ) ? $checkout['billing'] : array();
		$name    = trim( ( isset( $billing['first_name'] ) ? $billing['first_name'] : '' ) . ' ' . ( isset( $billing['last_name'] ) ? $billing['last_name'] : '' ) );

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$table,
			array(
				'store_ref'      => $ref,
				'store_key'      => WCPDC_Settings::normalize( $store['url'] ),
				'store_url'      => $store['url'],
				'store_name'     => mb_substr( isset( $checkout['brand']['name'] ) ? $checkout['brand']['name'] : (string) wp_parse_url( $store['url'], PHP_URL_HOST ), 0, 100 ),
				'store_order_id' => absint( $checkout['order_id'] ),
				'status'         => 'started',
				'total'          => $checkout['total'],
				'currency'       => isset( $checkout['currency'] ) ? $checkout['currency'] : get_woocommerce_currency(),
				'customer_name'  => mb_substr( $name, 0, 200 ),
				'customer_email' => mb_substr( isset( $billing['email'] ) ? $billing['email'] : '', 0, 100 ),
				'created_at'     => $now,
				'updated_at'     => $now,
			),
			array( '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Insert or update the row for a payment order. Orders that did not come from a store are ignored.
	 *
	 * @param int|WC_Order $order Order or order ID.
	 */
	public static function sync_order( $order ) {
		global $wpdb;

		if ( is_numeric( $order ) ) {
			$order = wc_get_order( $order );
		}
		// Block-checkout drafts are not real orders yet.
		if ( ! $order instanceof WC_Order || $order->has_status( 'checkout-draft' ) ) {
			return;
		}

		$store_url      = (string) $order->get_meta( '_wcpdc_store_url' );
		$store_order_id = absint( $order->get_meta( '_wcpdc_store_order_id' ) );
		if ( '' === $store_url || ! $store_order_id ) {
			return;
		}

		$brand    = $order->get_meta( '_wcpdc_brand' );
		$name     = is_array( $brand ) && ! empty( $brand['name'] ) ? (string) $brand['name'] : (string) wp_parse_url( $store_url, PHP_URL_HOST );
		$created  = $order->get_date_created();
		$returned = (int) $order->get_meta( '_wcpdc_returned_at' );
		$now      = current_time( 'mysql', true );
		$ref      = self::ref( $store_url, $store_order_id );

		$row = array(
			'order_id'       => $order->get_id(),
			'store_key'      => WCPDC_Settings::normalize( $store_url ),
			'store_url'      => $store_url,
			'store_name'     => mb_substr( $name, 0, 100 ),
			'store_order_id' => $store_order_id,
			'status'         => $order->get_status(),
			'total'          => $order->get_total(),
			'refunded'       => $order->get_total_refunded(),
			'currency'       => $order->get_currency(),
			'customer_name'  => mb_substr( trim( $order->get_formatted_billing_full_name() ), 0, 200 ),
			'customer_email' => mb_substr( (string) $order->get_billing_email(), 0, 100 ),
			'payment_method' => mb_substr( (string) $order->get_payment_method_title(), 0, 100 ),
			'reference'      => mb_substr( (string) $order->get_transaction_id(), 0, 100 ),
			'returned_at'    => $returned ? gmdate( 'Y-m-d H:i:s', $returned ) : null,
			'updated_at'     => $now,
		);
		$formats = array( '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' );

		$table = self::table();
		$known = $wpdb->get_row( $wpdb->prepare( "SELECT id, order_id, status FROM {$table} WHERE store_ref = %s", $ref ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$id    = $known ? $known->id : 0;

		// A stale or duplicate payment order (say, an abandoned one cancelled by WooCommerce later) must not
		// overwrite the row of the order that was actually paid.
		if ( $known && (int) $known->order_id && (int) $known->order_id !== $order->get_id() ) {
			$row_is_paid = in_array( $known->status, array_merge( self::paid_statuses(), array( 'refunded' ) ), true );
			if ( $row_is_paid && ! $order->is_paid() ) {
				return;
			}
		}

		if ( $id ) {
			// Keep created_at: it is when the customer first arrived.
			$wpdb->update( $table, $row, array( 'id' => (int) $id ), $formats, array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return;
		}

		$row['store_ref']  = $ref;
		$row['created_at'] = gmdate( 'Y-m-d H:i:s', $created ? $created->getTimestamp() : time() );
		$formats[]         = '%s';
		$formats[]         = '%s';
		$wpdb->insert( $table, $row, $formats ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Whether a different payment order for the same store order has already been paid.
	 *
	 * @param WC_Order $order Payment order.
	 * @return bool
	 */
	public static function has_paid_sibling( WC_Order $order ) {
		global $wpdb;

		$ref   = self::ref( $order->get_meta( '_wcpdc_store_url' ), $order->get_meta( '_wcpdc_store_order_id' ) );
		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT order_id, status FROM {$table} WHERE store_ref = %s", $ref ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $row && (int) $row->order_id !== $order->get_id() && in_array( $row->status, array_merge( self::paid_statuses(), array( 'refunded' ) ), true );
	}

	/**
	 * Update delivery-tracking columns for a store order.
	 *
	 * @param string $ref    Value from ref().
	 * @param array  $fields notify_status, notify_attempts, notify_next, notify_error, notified_at.
	 */
	public static function set_notify( $ref, array $fields ) {
		global $wpdb;

		$allowed = array(
			'notify_status'   => '%s',
			'notify_attempts' => '%d',
			'notify_next'     => '%s',
			'notify_error'    => '%s',
			'notified_at'     => '%s',
		);
		$data    = array_intersect_key( $fields, $allowed );
		if ( empty( $data ) ) {
			return;
		}
		if ( isset( $data['notify_error'] ) ) {
			$data['notify_error'] = mb_substr( (string) $data['notify_error'], 0, 255 );
		}

		$formats = array();
		foreach ( array_keys( $data ) as $column ) {
			$formats[] = $allowed[ $column ];
		}

		$wpdb->update( self::table(), $data, array( 'store_ref' => $ref ), $formats, array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Rebuild the ledger from existing orders.
	 *
	 * @param int $batch Orders per query.
	 * @return int Orders processed.
	 */
	public static function rebuild( $batch = 200 ) {
		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( 0 );
		}

		$page  = 1;
		$count = 0;

		do {
			$ids = wc_get_orders(
				array(
					'limit'      => $batch,
					'paged'      => $page,
					'orderby'    => 'ID',
					'order'      => 'ASC',
					'return'     => 'ids',
					'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						array(
							'key'     => '_wcpdc_store_url',
							'compare' => 'EXISTS',
						),
					),
				)
			);

			foreach ( $ids as $id ) {
				self::sync_order( $id );
				++$count;
			}
			++$page;
		} while ( count( $ids ) === $batch );

		return $count;
	}

	/**
	 * Statuses that count as money received.
	 *
	 * @return string[]
	 */
	public static function paid_statuses() {
		return array_map( 'sanitize_key', wc_get_is_paid_statuses() );
	}

	/**
	 * Statuses behind a filter name.
	 *
	 * @param string $group started|paid|pending|failed|refunded.
	 * @return string[]
	 */
	public static function group_statuses( $group ) {
		switch ( $group ) {
			case 'started':
				return array( 'started' );
			case 'paid':
				return self::paid_statuses();
			case 'pending':
				return array( 'pending', 'on-hold' );
			case 'failed':
				return array( 'failed', 'cancelled' );
			case 'refunded':
				return array( 'refunded' );
		}
		return array();
	}

	/**
	 * Readable status, including our own "started".
	 *
	 * @param string $status Status slug.
	 * @return string
	 */
	public static function status_label( $status ) {
		if ( 'started' === $status ) {
			return __( 'Started (not paid)', 'sub-domain-checkout' );
		}
		return wc_get_order_status_name( $status );
	}

	/**
	 * Quoted, escaped list for a SQL IN() clause. Only ever fed internal status slugs.
	 *
	 * @param string[] $statuses Status slugs.
	 * @return string
	 */
	private static function in_list( array $statuses ) {
		return "'" . implode( "','", array_map( 'esc_sql', $statuses ) ) . "'";
	}

	/**
	 * Build a WHERE clause from filters.
	 *
	 * @param array $filters store, status, from, to, s.
	 * @return array{0:string,1:array} SQL and parameters.
	 */
	private static function where( array $filters ) {
		global $wpdb;

		$where  = array( '1=1' );
		$params = array();

		if ( ! empty( $filters['store'] ) ) {
			$where[]  = 'store_key = %s';
			$params[] = $filters['store'];
		}

		if ( ! empty( $filters['status'] ) ) {
			if ( 'unconfirmed' === $filters['status'] ) {
				$where[] = "notify_status = 'failed'";
			} else {
				$statuses = self::group_statuses( $filters['status'] );
				if ( $statuses ) {
					$where[] = 'status IN (' . self::in_list( $statuses ) . ')';
				}
			}
		}

		if ( ! empty( $filters['from'] ) ) {
			$where[]  = 'created_at >= %s';
			$params[] = get_gmt_from_date( $filters['from'] . ' 00:00:00' );
		}
		if ( ! empty( $filters['to'] ) ) {
			$where[]  = 'created_at <= %s';
			$params[] = get_gmt_from_date( $filters['to'] . ' 23:59:59' );
		}

		if ( ! empty( $filters['s'] ) ) {
			$like = '%' . $wpdb->esc_like( $filters['s'] ) . '%';
			if ( ctype_digit( $filters['s'] ) ) {
				$where[]  = '(store_order_id = %d OR order_id = %d OR customer_email LIKE %s OR customer_name LIKE %s OR reference LIKE %s)';
				$params[] = (int) $filters['s'];
				$params[] = (int) $filters['s'];
			} else {
				$where[] = '(customer_email LIKE %s OR customer_name LIKE %s OR reference LIKE %s)';
			}
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		return array( implode( ' AND ', $where ), $params );
	}

	/**
	 * Prepare a query only when it has parameters.
	 *
	 * @param string $query  SQL.
	 * @param array  $params Parameters.
	 * @return string
	 */
	private static function prepare( $query, array $params ) {
		global $wpdb;
		return $params ? $wpdb->prepare( $query, $params ) : $query; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Transactions matching the filters.
	 *
	 * @param array  $filters Filters.
	 * @param string $orderby Column key.
	 * @param string $order   ASC|DESC.
	 * @param int    $limit   Rows.
	 * @param int    $offset  Offset.
	 * @return object[]
	 */
	public static function get_rows( array $filters, $orderby = 'created_at', $order = 'DESC', $limit = 20, $offset = 0 ) {
		global $wpdb;

		$columns = array( 'created_at', 'store_name', 'store_order_id', 'status', 'total' );
		$orderby = in_array( $orderby, $columns, true ) ? $orderby : 'created_at';
		$order   = 'ASC' === strtoupper( $order ) ? 'ASC' : 'DESC';

		list( $where, $params ) = self::where( $filters );
		$params[]               = absint( $limit );
		$params[]               = absint( $offset );

		$table = self::table();
		$sql   = "SELECT * FROM {$table} WHERE {$where} ORDER BY {$orderby} {$order}, id DESC LIMIT %d OFFSET %d";

		return (array) $wpdb->get_results( self::prepare( $sql, $params ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Number of transactions matching the filters.
	 *
	 * @param array $filters Filters.
	 * @return int
	 */
	public static function count_rows( array $filters ) {
		global $wpdb;

		list( $where, $params ) = self::where( $filters );

		$table = self::table();
		return (int) $wpdb->get_var( self::prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $params ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * One transaction by ledger ID.
	 *
	 * @param int $id Ledger ID.
	 * @return object|null
	 */
	public static function get_row( $id ) {
		global $wpdb;

		$table = self::table();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Per-store totals for the summary table.
	 *
	 * @param array $filters Uses from and to only.
	 * @return object[]
	 */
	public static function summary( array $filters ) {
		global $wpdb;

		list( $where, $params ) = self::where( array_intersect_key( $filters, array_flip( array( 'from', 'to' ) ) ) );

		$paid    = self::in_list( self::paid_statuses() );
		$gross   = self::in_list( array_merge( self::paid_statuses(), array( 'refunded' ) ) );
		$pending = self::in_list( self::group_statuses( 'pending' ) );
		$failed  = self::in_list( self::group_statuses( 'failed' ) );
		$table   = self::table();

		$sql = "SELECT store_key, MAX(currency) AS currency, MAX(store_url) AS store_url, MAX(store_name) AS store_name, COUNT(*) AS orders,
			SUM(status = 'started') AS started_orders,
			SUM(status IN ({$paid})) AS paid_orders,
			SUM(status IN ({$pending})) AS pending_orders,
			SUM(status IN ({$failed})) AS failed_orders,
			SUM(notify_status = 'failed') AS unconfirmed_orders,
			SUM(CASE WHEN status IN ({$gross}) THEN total ELSE 0 END) AS paid_total,
			SUM(refunded) AS refunded_total,
			MAX(created_at) AS last_order,
			MAX(notified_at) AS last_confirmed
			FROM {$table} WHERE {$where}
			GROUP BY store_key
			ORDER BY paid_total DESC, orders DESC";

		return (array) $wpdb->get_results( self::prepare( $sql, $params ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Every store that has at least one transaction, for the filter dropdown.
	 *
	 * @return object[]
	 */
	public static function stores() {
		global $wpdb;

		$table = self::table();
		return (array) $wpdb->get_results( "SELECT store_key, MAX(store_name) AS store_name FROM {$table} GROUP BY store_key ORDER BY store_name ASC" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Number of paid orders whose store could not be told, cached for a minute.
	 *
	 * @return int
	 */
	public static function unconfirmed_count() {
		$cached = get_transient( 'wcpdc_unconfirmed_count' );
		if ( false !== $cached ) {
			return (int) $cached;
		}

		$count = self::count_rows( array( 'status' => 'unconfirmed' ) );
		set_transient( 'wcpdc_unconfirmed_count', $count, MINUTE_IN_SECONDS );

		return $count;
	}
}
