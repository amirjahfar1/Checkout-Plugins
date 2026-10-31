<?php
/**
 * Health check: finds problems before a customer does.
 *
 * @package SubDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Runs a list of checks and returns what is wrong in plain words, with what to do about it.
 */
final class WCPDC_Health {

	/**
	 * Run every check.
	 *
	 * @return array[] Each: label, status (ok|warn|error), detail.
	 */
	public static function run() {
		$checks = array();
		$add    = static function ( $label, $status, $detail ) use ( &$checks ) {
			$checks[] = array(
				'label'  => $label,
				'status' => $status,
				'detail' => $detail,
			);
		};

		// Site basics.
		$add( __( 'Secure connection (HTTPS)', 'sub-domain-checkout' ), is_ssl() || 0 === strpos( home_url(), 'https://' ) ? 'ok' : 'error', is_ssl() || 0 === strpos( home_url(), 'https://' ) ? __( 'This site uses HTTPS.', 'sub-domain-checkout' ) : __( 'This site is not on HTTPS. Payment gateways and browsers require it. Install an SSL certificate and use https:// addresses.', 'sub-domain-checkout' ) );

		$pretty = '' !== (string) get_option( 'permalink_structure' );
		$add( __( 'Permalinks', 'sub-domain-checkout' ), $pretty ? 'ok' : 'warn', $pretty ? __( 'Pretty permalinks are on.', 'sub-domain-checkout' ) : __( 'Permalinks are set to "Plain". Stores can still connect, but choose "Post name" in Settings, Permalinks for the most reliable results.', 'sub-domain-checkout' ) );

		$cron_off = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$add( __( 'Background tasks (cron)', 'sub-domain-checkout' ), $cron_off ? 'warn' : 'ok', $cron_off ? __( 'WP-Cron is disabled. Confirmations to stores are sent by background tasks, so make sure a real server cron calls wp-cron.php every minute.', 'sub-domain-checkout' ) : __( 'WP-Cron is on, so confirmations and retries run by themselves.', 'sub-domain-checkout' ) );

		$has_as = function_exists( 'as_schedule_single_action' );
		$add( __( 'Task scheduler', 'sub-domain-checkout' ), $has_as ? 'ok' : 'error', $has_as ? __( 'WooCommerce Action Scheduler is available.', 'sub-domain-checkout' ) : __( 'Action Scheduler is missing. Update WooCommerce.', 'sub-domain-checkout' ) );

		global $wpdb;
		$table_ok = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( WCPDC_Ledger::table() ) ) ) === WCPDC_Ledger::table(); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$add( __( 'Transactions table', 'sub-domain-checkout' ), $table_ok ? 'ok' : 'error', $table_ok ? __( 'The transactions table exists.', 'sub-domain-checkout' ) : __( 'The transactions table is missing. Deactivate and activate the plugin once to create it.', 'sub-domain-checkout' ) );

		$carrier = WCPDC_Settings::placeholder_product_id();
		$add( __( 'Built-in product', 'sub-domain-checkout' ), $carrier ? 'ok' : 'error', $carrier ? __( 'The hidden product used to carry store orders exists.', 'sub-domain-checkout' ) : __( 'The hidden product could not be created. Check that WooCommerce can create products.', 'sub-domain-checkout' ) );

		// Payment gateways.
		$enabled = array();
		if ( function_exists( 'WC' ) && WC()->payment_gateways() ) {
			foreach ( WC()->payment_gateways()->payment_gateways() as $gateway ) {
				if ( 'yes' === $gateway->enabled ) {
					$enabled[] = $gateway->get_method_title();
				}
			}
		}
		$add(
			__( 'Payment gateways', 'sub-domain-checkout' ),
			empty( $enabled ) ? 'error' : 'ok',
			empty( $enabled ) ? __( 'No payment gateway is enabled in WooCommerce, Settings, Payments. Customers could not pay.', 'sub-domain-checkout' ) : sprintf(
				/* translators: %s: gateway names. */
				__( 'Enabled: %s. Each customer pays in the currency of their store, so the gateway must support it; gateways that do not hide themselves.', 'sub-domain-checkout' ),
				implode( ', ', $enabled )
			)
		);

		// Gateways that have reached their limit.
		$full = array();
		foreach ( array_keys( WCPDC_Gateways::enabled() ) as $gateway_id ) {
			$config = WCPDC_Gateways::config( $gateway_id );
			if ( ( $config['orders'] > 0 || $config['amount'] > 0 ) && ! WCPDC_Gateways::fits( $gateway_id, 0.0, get_woocommerce_currency() ) ) {
				$full[] = $gateway_id;
			}
		}
		if ( ! empty( $full ) ) {
			$add( __( 'Gateway limits', 'sub-domain-checkout' ), 'warn', sprintf( /* translators: %s: gateway IDs. */ __( 'These gateways have reached their limit and are not offered to customers right now: %s.', 'sub-domain-checkout' ), implode( ', ', $full ) ) );
		}

		// Stores.
		$stores = WCPDC_Settings::get_stores();
		$add( __( 'Connected stores', 'sub-domain-checkout' ), empty( $stores ) ? 'warn' : 'ok', empty( $stores ) ? __( 'No store is connected yet. Add one on the Stores tab.', 'sub-domain-checkout' ) : sprintf( /* translators: %d: number of stores. */ _n( '%d store is connected.', '%d stores are connected.', count( $stores ), 'sub-domain-checkout' ), count( $stores ) ) );

		foreach ( $stores as $store ) {
			$host = (string) wp_parse_url( $store['url'], PHP_URL_HOST );
			if ( WCPDC_Rules::is_paused( $store ) ) {
				$add( $host, 'warn', __( 'Paused: customers of this store cannot pay here until you resume it on the Stores tab.', 'sub-domain-checkout' ) );
			} elseif ( strlen( (string) $store['secret'] ) < 32 ) {
				$add( $host, 'error', __( 'The secret is missing or too short. Generate a new secret on the Stores tab.', 'sub-domain-checkout' ) );
			} else {
				$add( $host, 'ok', __( 'Ready to take payments.', 'sub-domain-checkout' ) );
			}
		}

		// Payments the store was not told about.
		$unconfirmed = WCPDC_Ledger::unconfirmed_count();
		$add(
			__( 'Payments confirmed to stores', 'sub-domain-checkout' ),
			$unconfirmed > 0 ? 'error' : 'ok',
			$unconfirmed > 0 ? sprintf( /* translators: %d: number of orders. */ _n( '%d paid order could not be confirmed to its store. Open Transactions and use Resend.', '%d paid orders could not be confirmed to their stores. Open Transactions and use Resend.', $unconfirmed, 'sub-domain-checkout' ), $unconfirmed ) : __( 'Every paid order has been confirmed to its store.', 'sub-domain-checkout' )
		);

		// The REST API must answer, because stores call it.
		$rest = get_transient( 'wcpdc_health_rest' );
		if ( false === $rest ) {
			$response = wp_remote_get( add_query_arg( 'rest_route', '/wcpdc/v1/ping', home_url( '/' ) ), array( 'timeout' => 8, 'sslverify' => apply_filters( 'https_local_ssl_verify', false ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			// Any answer from our route (even "method not allowed") proves the API is reachable.
			$rest = array(
				'ok'   => in_array( $code, array( 200, 400, 401, 404, 405 ), true ),
				'code' => $code,
			);
			set_transient( 'wcpdc_health_rest', $rest, 10 * MINUTE_IN_SECONDS );
		}
		$add(
			__( 'Connection API', 'sub-domain-checkout' ),
			$rest['ok'] ? 'ok' : 'error',
			$rest['ok'] ? __( 'The address stores call to reach this site answers.', 'sub-domain-checkout' ) : sprintf( /* translators: %d: HTTP status. */ __( 'The connection API did not answer properly (HTTP %d). A security plugin or firewall may be blocking /wp-json/. Allow it, then check again.', 'sub-domain-checkout' ), (int) $rest['code'] )
		);

		// Last refusal.
		$refusal = WCPDC_Settings::last_refusal();
		if ( $refusal && ( time() - (int) $refusal['time'] ) < DAY_IN_SECONDS ) {
			$add( __( 'Last refused checkout', 'sub-domain-checkout' ), 'warn', sprintf( /* translators: 1: time ago, 2: reason. */ __( '%1$s ago: %2$s', 'sub-domain-checkout' ), human_time_diff( (int) $refusal['time'] ), (string) $refusal['reason'] ) );
		}

		return $checks;
	}

	/**
	 * Forget cached results so the next run checks everything again.
	 */
	public static function reset() {
		delete_transient( 'wcpdc_health_rest' );
	}
}
