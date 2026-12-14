<?php
/**
 * Catches up with the payment site when a confirmation was lost.
 *
 * @package MainDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Asks the payment site what happened to an order. Used by the "Check payment status" order action and by an hourly
 * safety net, so a customer who paid but never came back still ends up with a paid order.
 */
final class WCDC_Status_Sync {

	const HOOK = 'wcdc_check_stuck';

	/**
	 * Hook into WordPress.
	 */
	public function register() {
		add_action( self::HOOK, array( $this, 'run_stuck' ) );
		add_action( self::HOOK, array( $this, 'run_reminders' ), 20 );
		add_filter( 'woocommerce_cancel_unpaid_order', array( $this, 'mark_auto_cancelled' ), 99, 2 );
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 600, 'hourly', self::HOOK );
		}

		add_filter( 'woocommerce_order_actions', array( $this, 'add_order_action' ), 20, 2 );
		add_action( 'woocommerce_order_action_wcdc_check_payment', array( $this, 'handle_order_action' ) );
	}

	/**
	 * Offer the check on orders that were sent to the payment site and are not paid.
	 *
	 * @param array $actions Order actions.
	 * @param mixed $order   Order (WooCommerce 9.7+ passes it).
	 * @return array
	 */
	public function add_order_action( $actions, $order = null ) {
		if ( ! $order instanceof WC_Order ) {
			global $theorder;
			$order = $theorder instanceof WC_Order ? $theorder : null;
		}
		if ( $order && ! $order->is_paid() && '' !== $order->get_meta( '_wcdc_redirected_at' ) ) {
			$actions['wcdc_check_payment'] = __( 'Check payment on the payment site', 'main-domain-checkout' );
		}
		return $actions;
	}

	/**
	 * Run the check from the order screen and leave the answer as an order note.
	 *
	 * @param WC_Order $order Order.
	 */
	public function handle_order_action( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$result = self::check( $order );
		$order->add_order_note( $result['message'] );
	}

	/**
	 * Hourly: look at orders that went to the payment site a while ago and are still unpaid.
	 */
	public function run_stuck() {
		if ( ! WCDC_Settings::is_configured() ) {
			return;
		}

		$recovered = 0;
		$errors    = array();

		foreach ( self::stuck_orders( 20 ) as $order ) {
			$checks = (int) $order->get_meta( '_wcdc_status_checks' );
			$order->update_meta_data( '_wcdc_status_checks', $checks + 1 );
			$order->save();

			$result = self::check( $order );
			if ( 'paid' === $result['state'] ) {
				++$recovered;
				$order->add_order_note( __( 'Found paid on the payment site by the automatic check.', 'main-domain-checkout' ) );
			} elseif ( 'error' === $result['state'] ) {
				$errors[] = $result['message'];
				break; // The payment site is not answering; no point asking again for every order.
			}
		}

		$to = apply_filters( 'wcdc_alert_email', get_option( 'admin_email' ) );
		if ( $recovered > 0 ) {
			wp_mail(
				$to,
				/* translators: %s: site name. */
				sprintf( __( '[%s] Missed payments were recovered', 'main-domain-checkout' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
				/* translators: %d: number of orders. */
				sprintf( _n( '%d order had been paid on the payment site but this store was not told. It has now been marked as paid.', '%d orders had been paid on the payment site but this store was not told. They have now been marked as paid.', $recovered, 'main-domain-checkout' ), $recovered )
			);
		}
		if ( ! empty( $errors ) && false === get_transient( 'wcdc_alert_unreachable' ) ) {
			set_transient( 'wcdc_alert_unreachable', 1, 6 * HOUR_IN_SECONDS );
			wp_mail(
				$to,
				/* translators: %s: site name. */
				sprintf( __( '[%s] The payment site is not answering', 'main-domain-checkout' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
				/* translators: 1: error, 2: health check URL. */
				sprintf( __( "This store could not reach the payment site to check on unpaid orders.\n\nProblem: %1\$s\n\nOpen the Health check tab to see what is wrong:\n%2\$s", 'main-domain-checkout' ), $errors[0], WCDC_Admin::tab_url( 'health' ) )
			);
		}
	}

	/**
	 * Remember that WooCommerce (not a person) cancelled an order that had gone to the payment site, so its payment
	 * link can still reopen it.
	 *
	 * @param bool     $cancel Whether WooCommerce is about to cancel it.
	 * @param WC_Order $order  Order.
	 * @return bool
	 */
	public function mark_auto_cancelled( $cancel, $order ) {
		if ( $cancel && $order instanceof WC_Order && '' !== $order->get_meta( '_wcdc_redirected_at' ) ) {
			$order->update_meta_data( '_wcdc_auto_cancelled', 1 );
			$order->save();
		}
		return $cancel;
	}

	/**
	 * Hourly, when switched on: one email to customers who went to pay and did not finish.
	 */
	public function run_reminders() {
		if ( 'yes' !== WCDC_Settings::get( 'send_reminder' ) || ! WCDC_Settings::is_configured() ) {
			return;
		}

		$delay  = max( 1, (int) WCDC_Settings::get( 'reminder_hours' ) ) * HOUR_IN_SECONDS;
		$orders = wc_get_orders(
			array(
				'status'       => array( 'pending', 'failed', 'cancelled' ),
				'limit'        => 20,
				'orderby'      => 'date',
				'order'        => 'ASC',
				'date_created' => '>' . ( time() - 3 * DAY_IN_SECONDS ),
				'meta_query'   => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => '_wcdc_redirected_at',
						'value'   => time() - $delay,
						'compare' => '<',
						'type'    => 'NUMERIC',
					),
					array(
						'key'     => '_wcdc_reminded_at',
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);

		foreach ( is_array( $orders ) ? $orders : array() as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}

			// Never chase someone who has in fact paid, or whose offline payment is being waited for.
			$state = self::check( $order )['state'];
			if ( 'error' === $state ) {
				break; // Ask again next hour.
			}

			$email = $order->get_billing_email();
			$skip  = in_array( $state, array( 'paid', 'on-hold' ), true )
				|| ! is_email( $email )
				|| ( $order->has_status( 'cancelled' ) && ! $order->get_meta( '_wcdc_auto_cancelled' ) )
				|| self::bought_since( $email, $order );

			$order->update_meta_data( '_wcdc_reminded_at', time() );
			$order->save();

			if ( ! $skip && self::send_reminder( $order ) ) {
				$order->add_order_note( __( 'Payment reminder emailed to the customer.', 'main-domain-checkout' ) );
			}
		}
	}

	/**
	 * Whether the customer already paid for a later order (they simply started again).
	 *
	 * @param string   $email Billing email.
	 * @param WC_Order $order Unpaid order.
	 * @return bool
	 */
	private static function bought_since( $email, WC_Order $order ) {
		$later = wc_get_orders(
			array(
				'billing_email' => $email,
				'status'        => wc_get_is_paid_statuses(),
				'date_created'  => '>' . $order->get_date_created()->getTimestamp(),
				'limit'         => 1,
				'return'        => 'ids',
			)
		);
		return ! empty( $later );
	}

	/**
	 * The reminder itself, in the store's own WooCommerce email design.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private static function send_reminder( WC_Order $order ) {
		$store = WCDC_Settings::brand();
		$store = isset( $store['name'] ) ? $store['name'] : wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );

		/* translators: %s: store name. */
		$subject = sprintf( __( 'Complete your order at %s', 'main-domain-checkout' ), $store );
		$body    = sprintf(
			'<p>%1$s</p><p>%2$s</p><p><a href="%3$s">%4$s</a></p><p>%5$s</p>',
			/* translators: %s: customer first name. */
			esc_html( trim( sprintf( __( 'Hi %s,', 'main-domain-checkout' ), $order->get_billing_first_name() ) ) ),
			/* translators: 1: order number, 2: order total, 3: store name. */
			esc_html( sprintf( __( 'Your order #%1$s (%2$s) at %3$s is waiting for payment.', 'main-domain-checkout' ), $order->get_order_number(), html_entity_decode( wp_strip_all_tags( wc_price( $order->get_total(), array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' ), $store ) ),
			esc_url( WCDC_Checkout::get_redirect_url( $order ) ),
			esc_html__( 'Complete payment', 'main-domain-checkout' ),
			esc_html__( 'If you no longer want this order, you can ignore this email.', 'main-domain-checkout' )
		);

		$mailer = WC()->mailer();
		return (bool) $mailer->send( $order->get_billing_email(), $subject, $mailer->wrap_message( $subject, $body ) );
	}

	/**
	 * Orders sent to the payment site more than 15 minutes ago, still unpaid, from the last 3 days.
	 *
	 * @param int $limit Maximum number of orders.
	 * @return WC_Order[]
	 */
	public static function stuck_orders( $limit = 20 ) {
		$orders = wc_get_orders(
			array(
				'status'       => array( 'pending', 'failed', 'on-hold' ),
				'limit'        => absint( $limit ),
				'orderby'      => 'date',
				'order'        => 'ASC',
				'date_created' => '>' . ( time() - 3 * DAY_IN_SECONDS ),
				'meta_query'   => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => '_wcdc_redirected_at',
						'value'   => time() - 15 * MINUTE_IN_SECONDS,
						'compare' => '<',
						'type'    => 'NUMERIC',
					),
					// Orders that used up their checks must not keep newer ones out of the list.
					array(
						'relation' => 'OR',
						array(
							'key'     => '_wcdc_status_checks',
							'compare' => 'NOT EXISTS',
						),
						array(
							'key'     => '_wcdc_status_checks',
							'value'   => 6,
							'compare' => '<',
							'type'    => 'NUMERIC',
						),
					),
				),
			)
		);

		return is_array( $orders ) ? array_filter( $orders, static function ( $order ) {
			return $order instanceof WC_Order;
		} ) : array();
	}

	/**
	 * Ask the payment site about one order and apply the answer.
	 *
	 * @param WC_Order $order Store order.
	 * @return array state (paid|failed|pending|unknown|error) and a message for the admin.
	 */
	public static function check( WC_Order $order ) {
		$fail = static function ( $message ) {
			return array(
				'state'   => 'error',
				'message' => $message,
			);
		};

		if ( ! WCDC_Settings::is_configured() ) {
			return $fail( __( 'The payment site is not connected.', 'main-domain-checkout' ) );
		}

		$token    = WCDC_Signer::encode(
			array(
				'action'    => 'status',
				'origin'    => home_url( '/' ),
				'order_id'  => $order->get_id(),
				'order_key' => $order->get_order_key(),
			),
			WCDC_Settings::get( 'shared_secret' )
		);
		$response = wp_safe_remote_post(
			add_query_arg( 'rest_route', '/wcpdc/v1/status', WCDC_Settings::get( 'payment_url' ) ),
			array(
				'timeout'     => 15,
				'redirection' => 2,
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => wp_json_encode( array( 'token' => $token ) ),
			)
		);

		if ( is_wp_error( $response ) ) {
			/* translators: %s: error message. */
			return $fail( sprintf( __( 'Could not reach the payment site: %s', 'main-domain-checkout' ), $response->get_error_message() ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 404 === $code || 401 === $code ) {
			return $fail( __( 'The payment site did not accept this store. Check the connection on the Connection tab.', 'main-domain-checkout' ) );
		}
		if ( 200 !== $code || ! is_array( $body ) || empty( $body['token'] ) ) {
			/* translators: %d: HTTP status. */
			return $fail( sprintf( __( 'Unexpected answer from the payment site (HTTP %d). It may need the latest Sub Domain Checkout update.', 'main-domain-checkout' ), $code ) );
		}

		$answer = WCDC_Signer::decode( (string) $body['token'], WCDC_Settings::secrets() );
		if ( is_wp_error( $answer ) || ! isset( $answer['action'], $answer['state'] ) || 'status_result' !== $answer['action'] ) {
			return $fail( __( 'The payment site answered, but its reply could not be verified.', 'main-domain-checkout' ) );
		}

		$state = sanitize_key( (string) $answer['state'] );

		if ( 'paid' === $state ) {
			$applied = WCDC_Order_Sync::apply(
				$order,
				array(
					'event'     => 'paid',
					'reference' => isset( $answer['reference'] ) ? (string) $answer['reference'] : '',
					'billing'   => isset( $answer['billing'] ) && is_array( $answer['billing'] ) ? $answer['billing'] : array(),
					'shipping'  => isset( $answer['shipping'] ) && is_array( $answer['shipping'] ) ? $answer['shipping'] : array(),
				)
			);
			if ( is_wp_error( $applied ) ) {
				return $fail( $applied->get_error_message() );
			}
			return array(
				'state'   => 'paid',
				'message' => __( 'Paid on the payment site. The order has been marked as paid.', 'main-domain-checkout' ),
			);
		}

		$messages = array(
			'failed'  => __( 'The payment site reports that the payment failed or was cancelled.', 'main-domain-checkout' ),
			'pending' => __( 'The payment site has this order but it is not paid yet.', 'main-domain-checkout' ),
		);

		return array(
			'state'   => isset( $messages[ $state ] ) ? $state : 'unknown',
			'message' => isset( $messages[ $state ] ) ? $messages[ $state ] : __( 'The payment site has no record of this order (the customer may never have reached it).', 'main-domain-checkout' ),
		);
	}
}
