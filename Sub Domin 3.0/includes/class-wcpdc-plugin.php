<?php
/**
 * Plugin bootstrap.
 *
 * @package SubDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin together once WooCommerce is available.
 */
final class WCPDC_Plugin {

	const LOG_SOURCE = 'sub-domain-checkout';

	/**
	 * Activation: settings and the transaction table.
	 */
	public static function activate() {
		WCPDC_Settings::install();
		WCPDC_Ledger::install();
		WCPDC_Gateways::install();

		// Send the admin to the settings page right after activation (see maybe_redirect_after_activation()).
		set_transient( 'wcpdc_activation_redirect', 1, 60 );
	}

	/**
	 * Deactivation: stop the hourly safety-net task.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( 'wcpdc_requeue_stuck' );
	}

	/**
	 * Open the settings page once after the plugin is activated from the Plugins screen.
	 */
	public static function maybe_redirect_after_activation() {
		if ( false === get_transient( 'wcpdc_activation_redirect' ) ) {
			return;
		}
		delete_transient( 'wcpdc_activation_redirect' );

		// Not for AJAX, bulk activation, or visitors who cannot open the page.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only checks whether this was a bulk activation.
		if ( wp_doing_ajax() || is_network_admin() || isset( $_GET['activate-multi'] ) || ! current_user_can( WCPDC_Settings::CAP ) ) {
			return;
		}

		wp_safe_redirect( WCPDC_Admin::tab_url( 'stores' ) );
		exit;
	}

	/**
	 * Boot the plugin on plugins_loaded.
	 */
	public static function boot() {
		add_action( 'init', array( __CLASS__, 'load_textdomain' ) );
		( new WCPDC_Updater() )->register();

		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'missing_woocommerce_notice' ) );
			return;
		}

		add_action( 'admin_init', array( __CLASS__, 'maybe_redirect_after_activation' ) );

		( new WCPDC_Admin() )->register();
		( new WCPDC_Handoff() )->register();
		( new WCPDC_Brand() )->register();
		( new WCPDC_Ledger() )->register();
		( new WCPDC_Notifier() )->register();
		( new WCPDC_Gateways() )->register();
		( new WCPDC_Limits_Admin() )->register();
		( new WCPDC_Rest() )->register();
		( new WCPDC_Connect() )->register();
		( new WCPDC_Dashboard() )->register();
		( new WCPDC_Transactions_Page() )->register();
		( new WCPDC_Return_Handler() )->register();
	}

	/**
	 * Load translations.
	 */
	public static function load_textdomain() {
		load_plugin_textdomain( 'sub-domain-checkout', false, dirname( plugin_basename( WCPDC_FILE ) ) . '/languages' );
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
			esc_html__( 'Sub Domain Checkout requires WooCommerce to be installed and active.', 'sub-domain-checkout' )
		);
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
		update_option( 'wcpdc_recent_log', array_slice( $recent, -40 ), false );
	}

	/**
	 * The latest log entries, oldest first.
	 *
	 * @return array[]
	 */
	public static function recent_log() {
		$recent = get_option( 'wcpdc_recent_log', array() );
		return is_array( $recent ) ? $recent : array();
	}
}
