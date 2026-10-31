<?php
/**
 * Health check: finds problems before a customer does.
 *
 * @package MainDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Runs a list of checks and returns what is wrong in plain words, with what to do about it.
 */
final class WCDC_Health {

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

		$https = 0 === strpos( home_url(), 'https://' );
		$add( __( 'Secure connection (HTTPS)', 'main-domain-checkout' ), $https ? 'ok' : 'error', $https ? __( 'This store uses HTTPS.', 'main-domain-checkout' ) : __( 'This store is not on HTTPS. Customers and payment sites expect it. Install an SSL certificate and use https:// addresses.', 'main-domain-checkout' ) );

		$pretty = '' !== (string) get_option( 'permalink_structure' );
		$add( __( 'Permalinks', 'main-domain-checkout' ), $pretty ? 'ok' : 'warn', $pretty ? __( 'Pretty permalinks are on.', 'main-domain-checkout' ) : __( 'Permalinks are set to "Plain". Choose "Post name" in Settings, Permalinks so payment confirmations reach this store reliably.', 'main-domain-checkout' ) );

		$cron_off = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$add( __( 'Background tasks (cron)', 'main-domain-checkout' ), $cron_off ? 'warn' : 'ok', $cron_off ? __( 'WP-Cron is disabled. The hourly check for missed payments needs a real server cron that calls wp-cron.php.', 'main-domain-checkout' ) : __( 'WP-Cron is on, so missed payments are looked for every hour.', 'main-domain-checkout' ) );

		// Connection.
		if ( ! WCDC_Settings::is_configured() ) {
			$add( __( 'Payment site', 'main-domain-checkout' ), 'error', __( 'Not connected. Open the Connection tab and connect your payment site.', 'main-domain-checkout' ) );
			return $checks;
		}

		$ping = get_transient( 'wcdc_health_ping' );
		if ( false === $ping ) {
			$ping = WCDC_Settings::run_connection_test();
			set_transient( 'wcdc_health_ping', $ping, 5 * MINUTE_IN_SECONDS );
		}
		$add( __( 'Payment site connection', 'main-domain-checkout' ), $ping['ok'] ? 'ok' : 'error', $ping['message'] );

		if ( $ping['ok'] ) {
			$theirs = (string) get_option( 'wcdc_payment_version', '' );
			if ( '' !== $theirs ) {
				$same = self::minor( $theirs ) === self::minor( WCDC_VERSION );
				$add(
					__( 'Plugin versions', 'main-domain-checkout' ),
					$same ? 'ok' : 'warn',
					sprintf(
						/* translators: 1: this plugin's version, 2: payment plugin's version. */
						$same ? __( 'Store plugin %1$s and payment plugin %2$s match.', 'main-domain-checkout' ) : __( 'Store plugin %1$s and payment plugin %2$s are different releases. Update both plugins to the latest version so they behave the same.', 'main-domain-checkout' ),
						WCDC_VERSION,
						$theirs
					)
				);
			}

			$refusal = WCDC_Settings::refusal_from_payment_site( 0.0, get_woocommerce_currency() );
			$add(
				__( 'Payments for this store', 'main-domain-checkout' ),
				$refusal ? 'error' : 'ok',
				$refusal ? sprintf( /* translators: %s: message shown to customers. */ __( 'The payment site is turning this store\'s customers away right now. Customers are told: "%s" Change the store\'s limits, pause or date on the payment site (Stores tab).', 'main-domain-checkout' ), $refusal['message'] ) : __( 'The payment site is accepting this store\'s payments.', 'main-domain-checkout' )
			);

			$calc = WCDC_Settings::calc_check();
			if ( $calc ) {
				$add( __( 'Tax and shipping', 'main-domain-checkout' ), empty( $calc['notes'] ) ? 'ok' : 'warn', empty( $calc['notes'] ) ? __( 'Tax and shipping settings are consistent on both sites.', 'main-domain-checkout' ) : implode( ' ', $calc['notes'] ) );
			}
		}

		// Can the payment site reach us? Ask our own confirmation address from here.
		$self = get_transient( 'wcdc_health_self' );
		if ( false === $self ) {
			$response = wp_remote_post( add_query_arg( 'rest_route', '/wcdc/v1/notify', home_url( '/' ) ), array( 'timeout' => 8, 'sslverify' => apply_filters( 'https_local_ssl_verify', false ), 'body' => array( 'token' => 'health' ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$self     = array(
				'ok'   => in_array( $code, array( 400, 401 ), true ),
				'code' => $code,
			);
			set_transient( 'wcdc_health_self', $self, 10 * MINUTE_IN_SECONDS );
		}
		$add(
			__( 'Payment confirmations can reach this store', 'main-domain-checkout' ),
			$self['ok'] ? 'ok' : 'error',
			$self['ok'] ? __( 'The address the payment site calls answers.', 'main-domain-checkout' ) : sprintf( /* translators: %d: HTTP status. */ __( 'The confirmation address did not answer properly (HTTP %d). A security plugin or firewall may be blocking /wp-json/. Allow it, otherwise paid orders are only completed by the hourly check.', 'main-domain-checkout' ), (int) $self['code'] )
		);

		// Checkout.
		$custom = 'yes' === WCDC_Settings::get( 'use_custom_gateway' );
		$add( __( 'Checkout mode', 'main-domain-checkout' ), 'ok', $custom ? __( 'Customers choose the payment method on the checkout page.', 'main-domain-checkout' ) : __( 'Every order goes to the payment site automatically.', 'main-domain-checkout' ) );

		// Orders waiting.
		$stuck = count( WCDC_Status_Sync::stuck_orders( 50 ) );
		$add(
			__( 'Orders waiting for payment', 'main-domain-checkout' ),
			$stuck > 0 ? 'warn' : 'ok',
			$stuck > 0 ? sprintf( /* translators: %d: number of orders. */ _n( '%d order went to the payment site and is still unpaid (usually an abandoned checkout). It is re-checked every hour; or open it and use "Check payment on the payment site".', '%d orders went to the payment site and are still unpaid (usually abandoned checkouts). They are re-checked every hour; or open one and use "Check payment on the payment site".', $stuck, 'main-domain-checkout' ), $stuck ) : __( 'No order is waiting for payment confirmation.', 'main-domain-checkout' )
		);

		return $checks;
	}

	/**
	 * Major.minor of a version.
	 *
	 * @param string $version Version.
	 * @return string
	 */
	private static function minor( $version ) {
		$parts = explode( '.', (string) $version );
		return ( isset( $parts[0] ) ? $parts[0] : '0' ) . '.' . ( isset( $parts[1] ) ? $parts[1] : '0' );
	}

	/**
	 * Forget cached results so the next run checks everything again.
	 */
	public static function reset() {
		delete_transient( 'wcdc_health_ping' );
		delete_transient( 'wcdc_health_self' );
	}
}
