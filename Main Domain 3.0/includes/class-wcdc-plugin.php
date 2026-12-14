<?php
/**
 * Plugin bootstrap.
 *
 * @package MainDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin together once WooCommerce is available.
 */
final class WCDC_Plugin {

	const LOG_SOURCE = 'main-domain-checkout';

	/**
	 * Activation: settings, then a one-time redirect to the settings page.
	 */
	public static function activate() {
		WCDC_Settings::install();
		set_transient( 'wcdc_activation_redirect', 1, 60 );
	}

	/**
	 * Deactivation: stop the hourly check for missed payments.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( WCDC_Status_Sync::HOOK );
	}

	/**
	 * Open the settings page once after the plugin is activated from the Plugins screen.
	 */
	public static function maybe_redirect_after_activation() {
		if ( false === get_transient( 'wcdc_activation_redirect' ) ) {
			return;
		}
		delete_transient( 'wcdc_activation_redirect' );

		// Not for AJAX, bulk activation, or visitors who cannot open the page.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only checks whether this was a bulk activation.
		if ( wp_doing_ajax() || is_network_admin() || isset( $_GET['activate-multi'] ) || ! current_user_can( WCDC_Settings::CAP ) ) {
			return;
		}

		wp_safe_redirect( WCDC_Admin::tab_url( 'connection' ) );
		exit;
	}

	/**
	 * Boot the plugin on plugins_loaded.
	 */
	public static function boot() {
		add_action( 'init', array( __CLASS__, 'load_textdomain' ) );
		( new WCDC_Updater() )->register();

		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'missing_woocommerce_notice' ) );
			return;
		}

		require_once WCDC_PATH . 'includes/class-wcdc-gateway.php';

		add_action( 'admin_init', array( __CLASS__, 'maybe_redirect_after_activation' ) );

		( new WCDC_Admin() )->register();
		( new WCDC_Checkout() )->register();
		( new WCDC_Redirect() )->register();
		( new WCDC_Return_Handler() )->register();
		( new WCDC_Rest() )->register();
		( new WCDC_Connect() )->register();
		( new WCDC_Status_Sync() )->register();

		add_filter( 'woocommerce_payment_gateways', array( __CLASS__, 'register_gateway' ) );
		add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'register_blocks_support' ) );
	}

	/**
	 * Load translations.
	 */
	public static function load_textdomain() {
		load_plugin_textdomain( 'main-domain-checkout', false, dirname( plugin_basename( WCDC_FILE ) ) . '/languages' );
	}

	/**
	 * Tell the admin why nothing works without WooCommerce.
	 */
	public static function missing_woocommerce_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__( 'Main Domain Checkout requires WooCommerce to be installed and active.', 'main-domain-checkout' )
		);
	}

	/**
	 * Add the payment gateway to WooCommerce.
	 *
	 * @param string[] $gateways Registered gateway classes.
	 * @return string[]
	 */
	public static function register_gateway( $gateways ) {
		$gateways[] = 'WCDC_Gateway';
		return $gateways;
	}

	/**
	 * Register the gateway with the block-based checkout.
	 */
	public static function register_blocks_support() {
		if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			return;
		}

		require_once WCDC_PATH . 'includes/class-wcdc-blocks-support.php';

		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			static function ( $registry ) {
				$registry->register( new WCDC_Blocks_Support() );
			}
		);
	}

	/**
	 * Log at most once a minute. Public endpoints use this so garbage requests cannot flood the log.
	 *
	 * @param string $message Message.
	 */
	public static function log_throttled( $message ) {
		if ( false !== get_transient( 'wcdc_log_throttle' ) ) {
			return;
		}
		set_transient( 'wcdc_log_throttle', 1, MINUTE_IN_SECONDS );
		self::log( $message . ' (further identical warnings are suppressed for a minute)' );
	}

	/**
	 * Write to the WooCommerce log.
	 *
	 * @param string $message Message.
	 * @param string $level   PSR-3 level.
	 */
	public static function log( $message, $level = 'warning' ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message, array( 'source' => self::LOG_SOURCE ) );
		}

		// Keep the latest entries where the admin can read them without opening log files.
		$recent   = self::recent_log();
		$recent[] = array(
			'time'    => time(),
			'level'   => (string) $level,
			'message' => mb_substr( (string) $message, 0, 400 ),
		);
		update_option( 'wcdc_recent_log', array_slice( $recent, -40 ), false );
	}

	/**
	 * The latest log entries, oldest first.
	 *
	 * @return array[]
	 */
	public static function recent_log() {
		$recent = get_option( 'wcdc_recent_log', array() );
		return is_array( $recent ) ? $recent : array();
	}
}
