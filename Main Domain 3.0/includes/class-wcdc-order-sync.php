<?php
/**
 * Applies a verified result from the payment domain to a store order.
 *
 * @package MainDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * One idempotent code path for both the browser return and the server-to-server notification.
 */
final class WCDC_Order_Sync {

	/**
	 * Apply a verified payload to an order.
	 *
	 * @param WC_Order $order Store order, already matched by ID and key.
	 * @param array    $data  Verified payload with "event" (paid|failed|refunded) or "status" (paid|failed).
	 * @return string|WP_Error Outcome label, or an error.
	 */
	public static function apply( WC_Order $order, array $data ) {
		// The browser return and the server notification usually arrive together, so work one at a time per order.
		$lock = self::acquire_lock( $order->get_id() );

		// Re-read the order now that we hold the lock: the other request may just have changed it. This request
		// already loaded the order once, so its cached copy has to be dropped first or the re-read would be stale.
		self::forget_cached_order( $order->get_id() );
		$fresh = wc_get_order( $order->get_id() );
		if ( $fresh instanceof WC_Order ) {
			$order = $fresh;
		}

		$result = self::apply_locked( $order, $data );

		if ( $lock ) {
			self::release_lock( $order->get_id() );
		}

		return $result;
	}

	/**
	 * Drop every cached copy of an order (post storage and High-Performance Order Storage).
	 *
	 * @param int $order_id Order ID.
	 */
	private static function forget_cached_order( $order_id ) {
		clean_post_cache( $order_id );
		wp_cache_delete( $order_id, 'orders' );
		wp_cache_delete( $order_id, 'post_meta' );
		wp_cache_delete( $order_id, 'order_meta' );
		if ( class_exists( 'WC_Cache_Helper' ) ) {
			WC_Cache_Helper::invalidate_cache_group( 'orders' );
		}
	}

	/**
	 * Take a short per-order lock with a plain INSERT: the unique key on option_name makes a second INSERT fail,
	 * on any database, and it bypasses the options cache that could hide another request's lock.
	 *
	 * @param int $order_id Order ID.
	 * @return bool Whether the lock was obtained (false after waiting about 5 seconds).
	 */
	private static function acquire_lock( $order_id ) {
		global $wpdb;

		$name = 'wcdc_lock_' . absint( $order_id );

		for ( $i = 0; $i < 50; $i++ ) {
			$previous = $wpdb->suppress_errors( true );
			$inserted = $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %d, 'no')", $name, time() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->suppress_errors( $previous );

			if ( 1 === $inserted ) {
				return true;
			}

			// A lock older than 30 seconds belongs to a crashed request.
			$taken = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $taken && time() - $taken > 30 ) {
				$wpdb->delete( $wpdb->options, array( 'option_name' => $name ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				continue;
			}
			usleep( 100000 );
		}

		return false;
	}

	/**
	 * Release the per-order lock.
	 *
	 * @param int $order_id Order ID.
	 */
	private static function release_lock( $order_id ) {
		global $wpdb;

		$wpdb->delete( $wpdb->options, array( 'option_name' => 'wcdc_lock_' . absint( $order_id ) ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Apply the event. Callers hold the order lock.
	 *
	 * @param WC_Order $order Fresh order.
	 * @param array    $data  Verified payload.
	 * @return string|WP_Error
	 */
	private static function apply_locked( WC_Order $order, array $data ) {
		$event = '';
		if ( isset( $data['event'] ) ) {
			$event = sanitize_key( (string) $data['event'] );
		} elseif ( isset( $data['status'] ) ) {
			$event = sanitize_key( (string) $data['status'] );
		}

		$reference = isset( $data['reference'] ) ? sanitize_text_field( (string) $data['reference'] ) : '';

		switch ( $event ) {
			case 'paid':
				return self::mark_paid( $order, $data, $reference );
			case 'failed':
				return self::mark_failed( $order );
			case 'refunded':
				return self::mark_refunded( $order, $data );
		}

		return new WP_Error( 'wcdc_unknown_event', 'Unknown event.', array( 'status' => 400 ) );
	}

	/**
	 * Payment succeeded.
	 *
	 * @param WC_Order $order     Order.
	 * @param array    $data      Payload.
	 * @param string   $reference Payment reference.
	 * @return string|WP_Error
	 */
	private static function mark_paid( WC_Order $order, array $data, $reference ) {
		if ( $order->is_paid() ) {
			return 'already-paid';
		}
		// "cancelled" is allowed: WooCommerce cancels unpaid orders after the stock-hold time, but if the customer
		// really paid we must not leave them charged with a cancelled order.
		if ( ! $order->has_status( array( 'pending', 'on-hold', 'failed', 'cancelled' ) ) ) {
			return new WP_Error( 'wcdc_conflict', sprintf( 'Order is %s and cannot be marked paid.', $order->get_status() ), array( 'status' => 409 ) );
		}

		if ( $order->has_status( 'cancelled' ) ) {
			$order->add_order_note( __( 'The order had been cancelled, but payment was received on the payment domain, so it was reinstated.', 'main-domain-checkout' ) );
		}

		self::apply_addresses( $order, $data );

		$order->update_meta_data( '_wcdc_payment_reference', $reference );
		$order->add_order_note( __( 'Payment confirmed by the payment domain.', 'main-domain-checkout' ) );
		$order->payment_complete( $reference );

		return 'paid';
	}

	/**
	 * Payment failed or was abandoned. Never overrides an order that is already paid.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private static function mark_failed( WC_Order $order ) {
		if ( $order->is_paid() ) {
			return 'ignored';
		}
		if ( $order->has_status( array( 'pending', 'on-hold' ) ) ) {
			$order->update_status( 'failed', __( 'Payment was not completed on the payment domain.', 'main-domain-checkout' ) );
		}
		return 'failed';
	}

	/**
	 * Refund made on the payment domain. "refunded_total" is cumulative, so repeats are harmless.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $data  Payload.
	 * @return string|WP_Error
	 */
	private static function mark_refunded( WC_Order $order, array $data ) {
		if ( ! isset( $data['refunded_total'] ) || ! is_numeric( $data['refunded_total'] ) || (float) $data['refunded_total'] < 0 ) {
			return new WP_Error( 'wcdc_bad_refund', 'Missing refunded_total.', array( 'status' => 400 ) );
		}
		if ( ! $order->is_paid() && ! $order->has_status( 'refunded' ) ) {
			return new WP_Error( 'wcdc_conflict', 'Only paid orders can be refunded.', array( 'status' => 409 ) );
		}

		$decimals = wc_get_price_decimals();
		$diff     = round( (float) $data['refunded_total'] - (float) $order->get_total_refunded(), $decimals );
		$diff     = min( $diff, round( (float) $order->get_remaining_refund_amount(), $decimals ) );
		if ( $diff <= 0 ) {
			return 'refund-already-applied';
		}

		$refund = wc_create_refund(
			array(
				'amount'         => $diff,
				'reason'         => __( 'Refunded on the payment domain.', 'main-domain-checkout' ),
				'order_id'       => $order->get_id(),
				'refund_payment' => false,
				'restock_items'  => false,
			)
		);

		if ( is_wp_error( $refund ) ) {
			return $refund;
		}

		// A fully refunded order must read "refunded". Check on a fresh copy, since the refund was created elsewhere.
		self::forget_cached_order( $order->get_id() );
		$current = wc_get_order( $order->get_id() );
		if ( $current instanceof WC_Order && ! $current->has_status( 'refunded' ) && (float) $current->get_remaining_refund_amount() <= 0 ) {
			$current->update_status( 'refunded', __( 'Fully refunded on the payment domain.', 'main-domain-checkout' ) );
		}

		return 'refunded';
	}

	/**
	 * Copy billing/shipping details the customer corrected on the payment page onto this order.
	 *
	 * Only fields the order already has are touched, and key fields are never blanked.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $data  Verified payload.
	 */
	private static function apply_addresses( WC_Order $order, array $data ) {
		$required = array( 'email', 'first_name', 'last_name', 'address_1', 'city', 'country' );
		$changed  = false;

		foreach ( array( 'billing', 'shipping' ) as $type ) {
			if ( empty( $data[ $type ] ) || ! is_array( $data[ $type ] ) ) {
				continue;
			}

			$current = $order->get_address( $type );
			$merged  = $current;

			foreach ( $current as $field => $old_value ) {
				if ( ! isset( $data[ $type ][ $field ] ) || ! is_scalar( $data[ $type ][ $field ] ) ) {
					continue;
				}
				$new_value = 'email' === $field ? sanitize_email( (string) $data[ $type ][ $field ] ) : wc_clean( (string) $data[ $type ][ $field ] );
				if ( '' === $new_value && in_array( $field, $required, true ) ) {
					continue;
				}
				$merged[ $field ] = $new_value;
			}

			if ( $merged !== $current ) {
				$order->set_address( $merged, $type );
				$changed = true;
			}
		}

		if ( $changed ) {
			$order->add_order_note( __( 'Billing or shipping details were corrected by the customer on the payment page.', 'main-domain-checkout' ) );
		}
	}
}
