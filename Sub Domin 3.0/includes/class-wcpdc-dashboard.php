<?php
/**
 * Dashboard widget and admin notice.
 *
 * @package SubDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shows the last 7 days per store on the WordPress dashboard, and warns when a store was not told about a payment.
 */
final class WCPDC_Dashboard {

	/**
	 * Hook into WordPress.
	 */
	public function register() {
		add_action( 'wp_dashboard_setup', array( $this, 'add_widget' ) );
		add_action( 'admin_notices', array( $this, 'maybe_warn' ) );
	}

	/**
	 * Register the widget for shop managers.
	 */
	public function add_widget() {
		if ( current_user_can( WCPDC_Transactions_Page::CAP ) ) {
			wp_add_dashboard_widget( 'wcpdc_widget', __( 'Store payments, last 7 days', 'sub-domain-checkout' ), array( $this, 'render_widget' ) );
		}
	}

	/**
	 * Widget body.
	 */
	public function render_widget() {
		$from    = wp_date( 'Y-m-d', time() - 6 * DAY_IN_SECONDS );
		$summary = WCPDC_Ledger::summary( array( 'from' => $from ) );
		$url     = admin_url( 'admin.php?page=' . WCPDC_Transactions_Page::SLUG );

		if ( empty( $summary ) ) {
			echo '<p>' . esc_html__( 'No store payments in the last 7 days.', 'sub-domain-checkout' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Store', 'sub-domain-checkout' ) . '</th><th>' . esc_html__( 'Paid', 'sub-domain-checkout' ) . '</th><th>' . esc_html__( 'Received', 'sub-domain-checkout' ) . '</th><th>' . esc_html__( 'Not paid', 'sub-domain-checkout' ) . '</th></tr></thead><tbody>';
			foreach ( $summary as $row ) {
				printf(
					'<tr><td>%1$s</td><td>%2$d</td><td>%3$s</td><td>%4$d</td></tr>',
					esc_html( $row->store_name ),
					(int) $row->paid_orders,
					wp_kses_post( wc_price( $row->paid_total, array( 'currency' => $row->currency ) ) ),
					(int) $row->started_orders + (int) $row->failed_orders
				);
			}
			echo '</tbody></table>';
		}

		$unconfirmed = WCPDC_Ledger::unconfirmed_count();
		if ( $unconfirmed > 0 ) {
			printf(
				'<p style="color:#b32d2e;"><strong>%s</strong></p>',
				esc_html(
					sprintf(
						/* translators: %d: number of orders. */
						_n( '%d paid order has not been confirmed to its store.', '%d paid orders have not been confirmed to their stores.', $unconfirmed, 'sub-domain-checkout' ),
						$unconfirmed
					)
				)
			);
		}

		printf( '<p><a href="%s">%s</a></p>', esc_url( $url ), esc_html__( 'Open all transactions', 'sub-domain-checkout' ) );
	}

	/**
	 * Warn on WooCommerce screens when a store could not be told about a payment.
	 */
	public function maybe_warn() {
		if ( ! current_user_can( WCPDC_Transactions_Page::CAP ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || ( false === strpos( $screen->id, 'woocommerce' ) && 'dashboard' !== $screen->id ) ) {
			return;
		}

		$count = WCPDC_Ledger::unconfirmed_count();
		if ( $count < 1 ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %d: number of orders. */
					_n( '%d paid order could not be confirmed to its store.', '%d paid orders could not be confirmed to their stores.', $count, 'sub-domain-checkout' ),
					$count
				)
			),
			esc_url( admin_url( 'admin.php?page=' . WCPDC_Transactions_Page::SLUG . '&status=unconfirmed' ) ),
			esc_html__( 'Review and resend', 'sub-domain-checkout' )
		);
	}
}
