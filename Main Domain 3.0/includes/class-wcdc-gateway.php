<?php
/**
 * Payment gateway that redirects to the payment domain.
 *
 * @package MainDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Dedicated payment method, enabled from the plugin settings.
 */
class WCDC_Gateway extends WC_Payment_Gateway {

	/**
	 * Set up the gateway.
	 */
	public function __construct() {
		$this->id                 = 'wcdc_gateway';
		$this->icon               = '';
		$this->has_fields         = false;
		$this->supports           = array( 'products' );
		$this->method_title       = __( 'Main Domain Checkout', 'main-domain-checkout' );
		$this->method_description = __( 'Redirects the customer to the payment domain. Configure it in the Main Domain Checkout menu.', 'main-domain-checkout' );

		$this->title       = WCDC_Settings::get( 'gateway_name' );
		$this->description = WCDC_Settings::get( 'gateway_description' );
		$this->enabled     = 'yes' === WCDC_Settings::get( 'use_custom_gateway' ) ? 'yes' : 'no';
	}

	/**
	 * Settings live on the plugin page, not here.
	 */
	public function admin_options() {
		printf(
			'<p>%s <a href="%s">%s</a></p>',
			esc_html__( 'This payment method is managed from the plugin settings.', 'main-domain-checkout' ),
			esc_url( admin_url( 'admin.php?page=' . WCDC_Settings::PAGE ) ),
			esc_html__( 'Open settings', 'main-domain-checkout' )
		);
	}

	/**
	 * Only offer the method once the connection is configured.
	 *
	 * @return bool
	 */
	public function is_available() {
		return parent::is_available() && WCDC_Settings::is_configured() && ! WCDC_Settings::payment_currency_mismatch();
	}

	/**
	 * Create the redirect to the payment domain.
	 *
	 * @param int $order_id Order ID.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wc_add_notice( __( 'Order not found.', 'main-domain-checkout' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$refusal = WCDC_Settings::refusal_from_payment_site( (float) $order->get_total(), (string) $order->get_currency() );
		if ( $refusal ) {
			wc_add_notice( $refusal['message'], 'error' );
			return array( 'result' => 'failure' );
		}

		$url = WCDC_Checkout::get_redirect_url( $order );
		if ( is_wp_error( $url ) ) {
			WCDC_Plugin::log( $url->get_error_message() );
			wc_add_notice( __( 'Payment could not be started. Please try again or contact us.', 'main-domain-checkout' ), 'error' );
			return array( 'result' => 'failure' );
		}

		return array(
			'result'   => 'success',
			'redirect' => $url,
		);
	}
}
