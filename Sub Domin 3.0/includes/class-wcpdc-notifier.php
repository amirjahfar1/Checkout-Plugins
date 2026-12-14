<?php
/**
 * Server-to-server confirmation to the store.
 *
 * @package SubDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Tells the store about paid, failed and refunded orders, retrying until it answers.
 *
 * This is what completes the store's order when the customer closes the browser before returning.
 * Each run sends whatever the store has not yet been told, in order: paid (or failed), then refunds.
 */
final class WCPDC_Notifier {

	const HOOK         = 'wcpdc_send_notify';
	const GROUP        = 'sub-domain-checkout';
	const MAX_ATTEMPTS = 8;

	/**
	 * Seconds to wait after the 1st, 2nd, ... failed attempt.
	 *
	 * @var int[]
	 */
	private static $backoff = array( 60, 300, 1800, 7200, 21600, 43200, 86400 );

	/**
	 * Whether the last failed delivery will never succeed by retrying (the store refused the request itself).
	 *
	 * @var bool
	 */
	private $permanent = false;

	/**
	 * Hook into WooCommerce.
	 */
	public function register() {
		add_action( 'woocommerce_payment_complete', array( $this, 'queue' ), 30 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_status_changed' ), 30, 3 );
		add_action( 'woocommerce_order_refunded', array( $this, 'queue' ), 30 );
		add_action( self::HOOK, array( $this, 'send' ), 10, 1 );
		add_action( 'admin_post_wcpdc_resend', array( $this, 'handle_resend' ) );
		add_action( 'wcpdc_requeue_stuck', array( $this, 'requeue_stuck' ) );
		if ( ! wp_next_scheduled( 'wcpdc_requeue_stuck' ) ) {
			wp_schedule_event( time() + 300, 'hourly', 'wcpdc_requeue_stuck' );
		}
	}

	/**
	 * Safety net, hourly: a paid order whose confirmation was never sent (the background task died or was lost) is queued again.
	 */
	public function requeue_stuck() {
		global $wpdb;

		WCPDC_Gateways::prune();

		$table = WCPDC_Ledger::table();
		$paid  = implode( ',', array_map( static function ( $status ) {
			return "'" . esc_sql( $status ) . "'";
		}, WCPDC_Ledger::paid_statuses() ) );
		$limit = gmdate( 'Y-m-d H:i:s', time() - 30 * MINUTE_IN_SECONDS );

		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT order_id FROM {$table} WHERE status IN ({$paid}) AND notify_status IN ('', 'pending') AND order_id > 0 AND updated_at < %s AND (notify_next IS NULL OR notify_next < %s) ORDER BY id ASC LIMIT 20", $limit, $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		foreach ( (array) $ids as $order_id ) {
			$order = wc_get_order( (int) $order_id );
			if ( $order instanceof WC_Order && '' !== $order->get_meta( '_wcpdc_store_url' ) ) {
				$ref = WCPDC_Ledger::ref( $order->get_meta( '_wcpdc_store_url' ), $order->get_meta( '_wcpdc_store_order_id' ) );
				if ( '' === $order->get_meta( '_wcpdc_notify_url' ) ) {
					WCPDC_Ledger::set_notify( $ref, array( 'notify_status' => 'failed', 'notify_error' => 'The store sent no notify address.' ) );
					continue;
				}
				if ( empty( self::pending_events( $order ) ) ) {
					WCPDC_Ledger::set_notify( $ref, array( 'notify_status' => 'sent' ) );
					continue;
				}
			}
			WCPDC_Plugin::log( sprintf( 'Re-queued the confirmation for payment order %d (it had not been sent).', $order_id ), 'info' );
			$this->queue( (int) $order_id );
		}
	}

	/**
	 * Queue a notification when an order reaches a status the store cares about.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $from     Old status.
	 * @param string $to       New status.
	 */
	public function on_status_changed( $order_id, $from, $to ) {
		unset( $from );
		if ( in_array( $to, array_merge( WCPDC_Ledger::paid_statuses(), array( 'failed', 'cancelled', 'refunded' ) ), true ) ) {
			$this->queue( $order_id );
		}
	}

	/**
	 * Queue a background send for a store order.
	 *
	 * @param int $order_id Order ID.
	 */
	public function queue( $order_id ) {
		$order_id = absint( $order_id );
		if ( ! $order_id || ! self::is_store_order( $order_id ) ) {
			return;
		}

		// A new event starts a fresh cycle: forget old retries so attempts are not burnt twice or inherited.
		$order = wc_get_order( $order_id );
		if ( $order instanceof WC_Order && (int) $order->get_meta( '_wcpdc_notify_attempts' ) >= self::MAX_ATTEMPTS ) {
			$order->update_meta_data( '_wcpdc_notify_attempts', 0 );
			$order->save();
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array( $order_id ), self::GROUP );
		}

		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK, array( $order_id ), self::GROUP, false );
		} else {
			wp_schedule_single_event( time(), self::HOOK, array( $order_id ) );
		}
	}

	/**
	 * Whether an order came from a store.
	 *
	 * @param int $order_id Order ID.
	 * @return bool
	 */
	private static function is_store_order( $order_id ) {
		$order = wc_get_order( $order_id );
		return $order instanceof WC_Order && '' !== $order->get_meta( '_wcpdc_store_url' ) && '' !== $order->get_meta( '_wcpdc_notify_url' );
	}

	/**
	 * Work out what the store has not been told yet.
	 *
	 * @param WC_Order $order Order.
	 * @return string[] Events in the order they must be sent: paid|failed, then refunded.
	 */
	private static function pending_events( WC_Order $order ) {
		$events    = array();
		$sent_paid = '1' === $order->get_meta( '_wcpdc_sent_paid' );
		$paid_now  = $order->is_paid() || $order->has_status( 'refunded' );

		if ( $paid_now ) {
			if ( ! $sent_paid ) {
				$events[] = 'paid';
			}
			$refunded_sent = (float) $order->get_meta( '_wcpdc_sent_refunded' );
			if ( (float) $order->get_total_refunded() - $refunded_sent > 0.00001 ) {
				$events[] = 'refunded';
			}
		} elseif ( $order->has_status( array( 'failed', 'cancelled' ) ) && ! $sent_paid && '1' !== $order->get_meta( '_wcpdc_sent_failed' ) && ! WCPDC_Ledger::has_paid_sibling( $order ) ) {
			$events[] = 'failed';
		}

		return $events;
	}

	/**
	 * Send everything pending for an order. Runs from Action Scheduler.
	 *
	 * @param int $order_id Order ID.
	 */
	public function send( $order_id ) {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof WC_Order || '' === $order->get_meta( '_wcpdc_store_url' ) ) {
			return;
		}

		$ref    = WCPDC_Ledger::ref( $order->get_meta( '_wcpdc_store_url' ), $order->get_meta( '_wcpdc_store_order_id' ) );
		$events = self::pending_events( $order );

		if ( empty( $events ) ) {
			return;
		}

		$store      = WCPDC_Settings::find_store( $order->get_meta( '_wcpdc_store_url' ) );
		$notify_url = esc_url_raw( (string) $order->get_meta( '_wcpdc_notify_url' ), array( 'http', 'https' ) );

		if ( ! $store || '' === $notify_url || ! WCPDC_Settings::same_host( $notify_url, $store['url'] ) ) {
			$this->give_up( $order, $ref, 'Store is not registered or has no valid notify URL.' );
			return;
		}

		foreach ( $events as $event ) {
			$this->permanent = false;
			$error           = $this->deliver( $order, $store, $notify_url, $event );
			if ( null !== $error ) {
				if ( $this->permanent ) {
					// The store understood and refused (bad request, unknown order, order in a state that cannot take
					// this event). Retrying cannot change that, so report it now instead of after a day.
					$this->give_up( $order, $ref, $error, (int) $order->get_meta( '_wcpdc_notify_attempts' ) + 1 );
				} else {
					$this->fail( $order, $ref, $error );
				}
				return;
			}
		}

		$order->update_meta_data( '_wcpdc_notify_attempts', 0 );
		$order->save();

		WCPDC_Ledger::set_notify(
			$ref,
			array(
				'notify_status'   => 'sent',
				'notify_attempts' => 0,
				'notify_next'     => null,
				'notify_error'    => '',
				'notified_at'     => current_time( 'mysql', true ),
			)
		);
		delete_transient( 'wcpdc_unconfirmed_count' );
	}

	/**
	 * POST one event to the store.
	 *
	 * @param WC_Order $order      Order.
	 * @param array    $store      Registered store.
	 * @param string   $notify_url Store endpoint.
	 * @param string   $event      paid|failed|refunded.
	 * @return string|null Error message, or null on success.
	 */
	private function deliver( WC_Order $order, array $store, $notify_url, $event ) {
		$payload = array(
			'action'    => 'notify',
			'event'     => $event,
			'order_id'  => (int) $order->get_meta( '_wcpdc_store_order_id' ),
			'order_key' => (string) $order->get_meta( '_wcpdc_store_order_key' ),
			'reference' => WCPDC_Return_Handler::reference( $order ),
		);

		if ( 'paid' === $event ) {
			$payload['billing']  = $order->get_address( 'billing' );
			$payload['shipping'] = $order->get_address( 'shipping' );
		}
		if ( 'refunded' === $event ) {
			$payload['refunded_total'] = wc_format_decimal( $order->get_total_refunded() );
		}

		$response = wp_remote_post(
			$notify_url,
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( array( 'token' => WCPDC_Signer::encode( $payload, $store['secret'] ) ) ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response->get_error_message();
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 || ! is_array( $body ) || empty( $body['ok'] ) ) {
			// "Failed" that the store cannot apply (409) means the order is already settled there: nothing to do.
			if ( 409 === $code && 'failed' === $event ) {
				$order->update_meta_data( '_wcpdc_sent_failed', '1' );
				$order->save();
				return null;
			}

			$this->permanent = in_array( $code, array( 400, 404, 409 ), true );
			$message         = is_array( $body ) && isset( $body['message'] ) ? (string) $body['message'] : '';
			return sprintf( 'HTTP %d %s', $code, $message );
		}

		// Remember what the store now knows, so a later run only sends what is new.
		if ( 'paid' === $event ) {
			$order->update_meta_data( '_wcpdc_sent_paid', '1' );
			$order->delete_meta_data( '_wcpdc_sent_failed' );
		} elseif ( 'failed' === $event ) {
			$order->update_meta_data( '_wcpdc_sent_failed', '1' );
		} else {
			$order->update_meta_data( '_wcpdc_sent_refunded', wc_format_decimal( $order->get_total_refunded() ) );
		}
		$order->save();

		return null;
	}

	/**
	 * A delivery failed: back off and retry, or give up after the last attempt.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $ref   Ledger reference.
	 * @param string   $error Error text.
	 */
	private function fail( WC_Order $order, $ref, $error ) {
		$attempts = (int) $order->get_meta( '_wcpdc_notify_attempts' ) + 1;
		$order->update_meta_data( '_wcpdc_notify_attempts', $attempts );
		$order->save();

		WCPDC_Plugin::log( sprintf( 'Notify attempt %d for order %d failed: %s', $attempts, $order->get_id(), $error ) );

		if ( $attempts >= self::MAX_ATTEMPTS ) {
			$this->give_up( $order, $ref, $error, $attempts );
			return;
		}

		$delay = self::$backoff[ min( $attempts, count( self::$backoff ) ) - 1 ];
		$next  = time() + $delay;

		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array( $order->get_id() ), self::GROUP );
		}
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( $next, self::HOOK, array( $order->get_id() ), self::GROUP );
		} else {
			wp_schedule_single_event( $next, self::HOOK, array( $order->get_id() ) );
		}

		WCPDC_Ledger::set_notify(
			$ref,
			array(
				'notify_status'   => 'pending',
				'notify_attempts' => $attempts,
				'notify_next'     => gmdate( 'Y-m-d H:i:s', $next ),
				'notify_error'    => $error,
			)
		);
	}

	/**
	 * Stop retrying, mark the ledger row and alert the admin.
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $ref      Ledger reference.
	 * @param string   $error    Error text.
	 * @param int      $attempts Attempts made.
	 */
	private function give_up( WC_Order $order, $ref, $error, $attempts = 0 ) {
		WCPDC_Ledger::set_notify(
			$ref,
			array(
				'notify_status'   => 'failed',
				'notify_attempts' => $attempts,
				'notify_next'     => null,
				'notify_error'    => $error,
			)
		);
		delete_transient( 'wcpdc_unconfirmed_count' );

		$order->add_order_note(
			/* translators: %s: error message. */
			sprintf( __( 'Could not confirm this order to its store: %s', 'sub-domain-checkout' ), $error )
		);

		if ( 'yes' !== WCPDC_Settings::get( 'alerts_enabled' ) ) {
			return;
		}

		$to = WCPDC_Settings::get( 'alert_email' );
		wp_mail(
			'' !== $to ? $to : get_option( 'admin_email' ),
			/* translators: %s: site name. */
			sprintf( __( '[%s] A store was not told about a payment', 'sub-domain-checkout' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
			sprintf(
				/* translators: 1: payment order number, 2: store URL, 3: error, 4: transactions page URL. */
				__( "Payment order #%1\$s from %2\$s could not be confirmed to the store after several tries.\n\nLast error: %3\$s\n\nThe customer has paid. Open the Transactions page and use Resend once the problem is fixed:\n%4\$s", 'sub-domain-checkout' ),
				$order->get_order_number(),
				$order->get_meta( '_wcpdc_store_url' ),
				$error,
				admin_url( 'admin.php?page=' . WCPDC_Transactions_Page::SLUG . '&status=unconfirmed' )
			)
		);
	}

	/**
	 * URL of the "Resend" action for an order.
	 *
	 * @param int $order_id Payment order ID.
	 * @return string
	 */
	public static function resend_url( $order_id ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'   => 'wcpdc_resend',
					'order_id' => absint( $order_id ),
				),
				admin_url( 'admin-post.php' )
			),
			'wcpdc_resend_' . absint( $order_id )
		);
	}

	/**
	 * Admin action: forget past failures and send again now.
	 */
	public function handle_resend() {
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified on the next line.

		if ( ! current_user_can( WCPDC_Transactions_Page::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'sub-domain-checkout' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'wcpdc_resend_' . $order_id );

		$order = $order_id ? wc_get_order( $order_id ) : false;
		if ( $order instanceof WC_Order && '' !== $order->get_meta( '_wcpdc_store_url' ) ) {
			// Start over: previous failures should not count against the new run, and everything is sent again.
			$order->update_meta_data( '_wcpdc_notify_attempts', 0 );
			$order->delete_meta_data( '_wcpdc_sent_paid' );
			$order->delete_meta_data( '_wcpdc_sent_failed' );
			$order->delete_meta_data( '_wcpdc_sent_refunded' );
			$order->save();
			$this->send( $order_id );
		}

		wp_safe_redirect( add_query_arg( array( 'page' => WCPDC_Transactions_Page::SLUG, 'resent' => 1 ), admin_url( 'admin.php' ) ) );
		exit;
	}
}
