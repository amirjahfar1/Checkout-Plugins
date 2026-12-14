<?php
/**
 * Remove plugin data on uninstall.
 *
 * @package MainDomainCheckout
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $blog_id ) {
		switch_to_blog( $blog_id );
		delete_option( 'wcdc_settings' );
		delete_option( 'wcdc_payment_info' );
		delete_option( 'wcdc_payment_version' );
		delete_option( 'wcdc_recent_log' );
		delete_option( 'wcdc_github_token' );
		delete_option( 'wcdc_auto_update' );
		restore_current_blog();
	}
} else {
	delete_option( 'wcdc_settings' );
	delete_option( 'wcdc_payment_info' );
	delete_option( 'wcdc_payment_version' );
	delete_option( 'wcdc_recent_log' );
	delete_option( 'wcdc_github_token' );
	delete_option( 'wcdc_auto_update' );
}
