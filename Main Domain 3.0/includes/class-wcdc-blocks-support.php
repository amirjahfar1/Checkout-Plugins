<?php
/**
 * Block checkout support for the gateway.
 *
 * @package MainDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Exposes the gateway to the WooCommerce Checkout block.
 */
final class WCDC_Blocks_Support extends AbstractPaymentMethodType {

	/**
	 * Must match the gateway ID.
	 *
	 * @var string
	 */
	protected $name = 'wcdc_gateway';

	/**
	 * Nothing to load, settings come from WCDC_Settings.
	 */
	public function initialize() {}

	/**
	 * Whether the method is shown in the block checkout.
	 *
	 * @return bool
	 */
	public function is_active() {
		return 'yes' === WCDC_Settings::get( 'use_custom_gateway' ) && WCDC_Settings::is_configured() && ! WCDC_Settings::payment_currency_mismatch();
	}

	/**
	 * Script handles for the editor and the storefront.
	 *
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		wp_register_script(
			'wcdc-blocks',
			WCDC_URL . 'assets/js/blocks.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			WCDC_VERSION,
			true
		);
		return array( 'wcdc-blocks' );
	}

	/**
	 * Data passed to the script through getSetting( 'wcdc_gateway_data' ).
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		return array(
			'title'       => WCDC_Settings::get( 'gateway_name' ),
			'description' => WCDC_Settings::get( 'gateway_description' ),
			'supports'    => array( 'products' ),
		);
	}
}
