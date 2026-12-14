<?php
/**
 * Plugin Name:          Main Domain Checkout
 * Plugin URI:           https://aamirali.com/
 * Description:          Sends WooCommerce checkout to a separate payment domain and completes the order when the customer returns.
 * Version:              2.13.0
 * Update URI:           https://github.com/amirjahfar1/Checkout-Plugins
 * Requires at least:    6.0
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 7.0
 * Author:               Aamir Ali
 * Author URI:           https://aamirali.com/
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          main-domain-checkout
 *
 * @package MainDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

define( 'WCDC_VERSION', '2.13.0' );
define( 'WCDC_FILE', __FILE__ );
define( 'WCDC_PATH', plugin_dir_path( __FILE__ ) );
define( 'WCDC_URL', plugin_dir_url( __FILE__ ) );

require_once WCDC_PATH . 'includes/class-wcdc-settings.php';
require_once WCDC_PATH . 'includes/class-wcdc-signer.php';
require_once WCDC_PATH . 'includes/class-wcdc-admin.php';
require_once WCDC_PATH . 'includes/class-wcdc-post-page.php';
require_once WCDC_PATH . 'includes/class-wcdc-order-sync.php';
require_once WCDC_PATH . 'includes/class-wcdc-checkout.php';
require_once WCDC_PATH . 'includes/class-wcdc-redirect.php';
require_once WCDC_PATH . 'includes/class-wcdc-return-handler.php';
require_once WCDC_PATH . 'includes/class-wcdc-rest.php';
require_once WCDC_PATH . 'includes/class-wcdc-connect.php';
require_once WCDC_PATH . 'includes/class-wcdc-status-sync.php';
require_once WCDC_PATH . 'includes/class-wcdc-health.php';
require_once WCDC_PATH . 'includes/class-wcdc-updater.php';
require_once WCDC_PATH . 'includes/class-wcdc-plugin.php';

register_activation_hook( __FILE__, array( 'WCDC_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WCDC_Plugin', 'deactivate' ) );

// Declare compatibility with High-Performance Order Storage and the block checkout.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', WCDC_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', WCDC_FILE, true );
		}
	}
);

add_action( 'plugins_loaded', array( 'WCDC_Plugin', 'boot' ) );
