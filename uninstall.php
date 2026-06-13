<?php
/**
 * Fires only when the plugin is *deleted* (not deactivated) from the Plugins screen.
 * Removes options + the custom table.
 *
 * To preserve data on uninstall, define HANDYPAY_PRESERVE_DATA in wp-config.php.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( defined( 'HANDYPAY_PRESERVE_DATA' ) && HANDYPAY_PRESERVE_DATA ) {
	return;
}

// Delete options.
delete_option( 'handypay_settings' );
delete_option( 'handypay_plan' );
delete_option( 'handypay_fonts' );
delete_option( 'handypay_version' );
delete_option( 'handypay_setup_dismissed' );
delete_option( 'handypay_branding' );          // legacy (pre-1.0 builds)
delete_option( 'handypay_plan_dev_override' ); // legacy (pre-release dev toggle)

// Transients.
delete_transient( 'handypay_connection_status' );
delete_transient( 'handypay_app_flash' );
delete_transient( 'handypay_do_setup_redirect' );

// Per-user flags (e.g. the dismissed Pro upgrade banner).
delete_metadata( 'user', 0, 'handypay_upgrade_dismissed', '', true );

// Drop our custom tables. The table names are derived from $wpdb->prefix (never
// user input). esc_sql() is applied to satisfy the static analyser even though
// the identifiers are already trusted.
global $wpdb;
$handypay_tables = array(
	esc_sql( $wpdb->prefix . 'handypay_payments' ),
	esc_sql( $wpdb->prefix . 'handypay_links' ),
);
foreach ( $handypay_tables as $handypay_table ) {
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name derived from $wpdb->prefix and run through esc_sql(); one-time uninstall cleanup.
	$wpdb->query( "DROP TABLE IF EXISTS `{$handypay_table}`" );
}
