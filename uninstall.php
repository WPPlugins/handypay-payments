<?php
/**
 * Fires only when the plugin is *deleted* (not deactivated) from the Plugins screen.
 * Removes options + the custom tables — on every site of a multisite network.
 *
 * To preserve data on uninstall, define HANDYPAY_PRESERVE_DATA in wp-config.php.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( defined( 'HANDYPAY_PRESERVE_DATA' ) && HANDYPAY_PRESERVE_DATA ) {
	return;
}

/** Remove the current site's options, transients, and tables. */
function handypay_uninstall_site() {
	global $wpdb;

	// Delete options.
	delete_option( 'handypay_settings' );
	delete_option( 'handypay_plan' );
	delete_option( 'handypay_fonts' );
	delete_option( 'handypay_version' );
	delete_option( 'handypay_setup_dismissed' );
	delete_option( 'handypay_webhook_events_rev' ); // up to 1.2.0
	delete_option( 'handypay_webhook_state' );
	delete_option( 'handypay_currency_review' );
	delete_option( 'handypay_first_currency' );
	delete_option( 'handypay_admin_notices' );
	delete_option( 'handypay_setup_look' );
	// handypay_branding belongs to the HandyPay Pro add-on, which removes it itself.
	delete_option( 'handypay_plan_dev_override' ); // legacy (pre-release dev toggle)
	delete_option( 'handypay_account_suspended' ); // cached banned-merchant flag

	// Named transients.
	delete_transient( 'handypay_connection_status' );
	delete_transient( 'handypay_do_setup_redirect' );
	delete_transient( 'handypay_wh_rev_lock' );
	delete_transient( 'handypay_fb_rate_lock' );
	delete_transient( 'handypay_app_flash' ); // legacy pre-per-user key

	// Pattern-keyed transients (webhook event dedupe, per-user flashes,
	// rate-limit buckets, refund locks, connect states). Transients live in
	// wp_options as _transient_{key} / _transient_timeout_{key}.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time uninstall cleanup.
	$wpdb->query(
		"DELETE FROM {$wpdb->options}
		 WHERE option_name LIKE '\\_transient\\_handypay\\_%'
		    OR option_name LIKE '\\_transient\\_timeout\\_handypay\\_%'
		    OR option_name LIKE 'handypay\\_lock\\_%'"
	);

	// When each person last looked at Payments, kept per site.
	delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . 'handypay_payments_seen', '', true );
	delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . 'handypay_connect_request', '', true );

	// Drop our custom tables. The table names are derived from $wpdb->prefix (never
	// user input). esc_sql() is applied to satisfy the static analyser even though
	// the identifiers are already trusted.
	$handypay_tables = array(
		esc_sql( $wpdb->prefix . 'handypay_payments' ),
		esc_sql( $wpdb->prefix . 'handypay_links' ),
	);
	foreach ( $handypay_tables as $handypay_table ) {
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name derived from $wpdb->prefix and run through esc_sql(); one-time uninstall cleanup.
		$wpdb->query( "DROP TABLE IF EXISTS `{$handypay_table}`" );
	}
}

// Per-user flags are network-wide already (delete_metadata with $delete_all).
delete_metadata( 'user', 0, 'handypay_upgrade_dismissed', '', true );

if ( is_multisite() ) {
	$handypay_site_ids = get_sites( array( 'fields' => 'ids', 'number' => 0 ) );
	foreach ( $handypay_site_ids as $handypay_site_id ) {
		switch_to_blog( (int) $handypay_site_id );
		handypay_uninstall_site();
		restore_current_blog();
	}
} else {
	handypay_uninstall_site();
}
