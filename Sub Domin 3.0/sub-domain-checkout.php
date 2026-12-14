<?php
/**
 * Plugin Name:          Sub Domain Checkout
 * Plugin URI:           https://aamirali.com/
 * Description:          Install on the payment domain. Receives signed checkouts from your store sites, takes payment, then sends the customer back.
 * Version:              2.14.1
 * Update URI:           https://github.com/amirjahfar1/Checkout-Plugins
 * Requires at least:    6.0
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 7.0
 * Author:               Aamir Ali
 * Author URI:           https://aamirali.com/
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          sub-domain-checkout
 *
 * @package SubDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

define( 'WCPDC_VERSION', '2.14.1' );
define( 'WCPDC_FILE', __FILE__ );
define( 'WCPDC_PATH', plugin_dir_path( __FILE__ ) );
define( 'WCPDC_URL', plugin_dir_url( __FILE__ ) );

require_once WCPDC_PATH . 'includes/class-wcpdc-settings.php';
require_once WCPDC_PATH . 'includes/class-wcpdc-signer.php';
require_once WCPDC_PATH . 'includes/class-wcpdc-admin.php';
require_once WCPDC_PATH . 'includes/class-wcpdc-post-page.php';
require_once WCPDC_PATH . 'includes/class-wcpdc-ledger.php';
require_once WCPDC_PATH . 'includes/class-wcpdc-transactions-page.php';
require_once WCPDC_PATH . 'includes/class-wcpdc-brand.php';
require_once WCPDC_PATH . 'includes/class-wcpdc-products.php';
require_once WCPDC_PATH . 'includes/class-wcpdc-health.php';
require_once WCPDC_PATH . 'includes/class-wcpdc-rules.php';
require_once WCPDC_PATH . 'includes/class-wcpdc-gateways.php';
require_once WCPDC_PATH . 'includes/class-wcpdc-limits-admin.php';
require_once WCPDC_PATH . 'includes/class-wcpdc-handoff.php';
require_once WCPDC_PATH . 'includes/class-wcpdc-return-handler.php';
require_once WCPDC_PATH . 'includes/class-wcpdc-notifier.php';
require_once WCPDC_PATH . 'includes/class-wcpdc-rest.php';
require_once WCPDC_PATH . 'includes/class-wcpdc-connect.php';
require_once WCPDC_PATH . 'includes/class-wcpdc-dashboard.php';
require_once WCPDC_PATH . 'includes/class-wcpdc-updater.php';
require_once WCPDC_PATH . 'includes/class-wcpdc-plugin.php';

register_activation_hook( __FILE__, array( 'WCPDC_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WCPDC_Plugin', 'deactivate' ) );

// Declare compatibility with High-Performance Order Storage and the block checkout.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', WCPDC_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', WCPDC_FILE, true );
		}
	}
);

add_action( 'plugins_loaded', array( 'WCPDC_Plugin', 'boot' ) );
