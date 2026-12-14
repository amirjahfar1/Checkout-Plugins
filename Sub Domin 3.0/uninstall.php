<?php
/**
 * Remove plugin data on uninstall.
 *
 * @package SubDomainCheckout
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// The wcpdc_transactions table is kept on purpose: it is a financial record. Drop it manually if you really want it gone.
if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $blog_id ) {
		switch_to_blog( $blog_id );
		delete_option( 'wcpdc_settings' );
		delete_option( 'wcpdc_db_version' );
		delete_option( 'wcpdc_recent_log' );
		delete_option( 'wcpdc_github_token' );
		delete_option( 'wcpdc_auto_update' );
		delete_option( 'wcpdc_last_refusal' );
		restore_current_blog();
	}
} else {
	delete_option( 'wcpdc_settings' );
	delete_option( 'wcpdc_db_version' );
	delete_option( 'wcpdc_recent_log' );
	delete_option( 'wcpdc_github_token' );
	delete_option( 'wcpdc_auto_update' );
	delete_option( 'wcpdc_last_refusal' );
}
