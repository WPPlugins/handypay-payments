<?php
/**
 * Custom table: {prefix}_handypay_payments
 * Tracks payment sessions the plugin created so we can reconcile via webhook.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Db {

	// This class is the dedicated data-access layer for the plugin's own custom
	// table ({prefix}handypay_payments). Every query targets that table directly
	// with prepared value params; the only interpolated identifier is the table
	// name, which is derived from $wpdb->prefix (never user input). Caching is not
	// appropriate here — these are real-time payment/reconciliation reads.
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

	const TABLE = 'handypay_payments';

	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	public static function create_table() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table_name();
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			session_id VARCHAR(191) NOT NULL,
			link_id BIGINT UNSIGNED NULL,
			status VARCHAR(32) NOT NULL DEFAULT 'pending',
			amount_cents BIGINT NOT NULL DEFAULT 0,
			amount_refunded_cents BIGINT NOT NULL DEFAULT 0,
			currency VARCHAR(8) NOT NULL DEFAULT 'USD',
			description TEXT NULL,
			customer_email VARCHAR(191) NULL,
			metadata LONGTEXT NULL,
			payment_intent VARCHAR(191) NULL,
			livemode TINYINT(1) NOT NULL DEFAULT 1,
			dismissed_at DATETIME NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY session_id (session_id),
			KEY link_id_idx (link_id),
			KEY status_idx (status),
			KEY created_at_idx (created_at),
			KEY payment_intent_idx (payment_intent)
		) {$charset};";

		dbDelta( $sql );

		// Sibling table: payment links.
		Handypay_Links_Db::create_table();
	}

	/** Do both tables have the columns this version writes? */
	public static function is_current() {
		global $wpdb;
		$links = Handypay_Links_Db::table_name();
		return in_array( 'payment_intent', (array) $wpdb->get_col( 'SHOW COLUMNS FROM ' . self::table_name() ), true )
			&& in_array( 'pass_fees', (array) $wpdb->get_col( "SHOW COLUMNS FROM {$links}" ), true );
	}

	/** Is there no payments table at all? False when the database does not answer. */
	public static function table_missing() {
		global $wpdb;
		return 0 === $wpdb->query( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::table_name() ) ) );
	}

	public static function drop_table() {
		global $wpdb;
		$table = self::table_name();
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	}

	/**
	 * Insert a pending payment row.
	 *
	 * @return int|false  Row ID on success.
	 */
	public static function insert_pending( array $data ) {
		global $wpdb;
		$now = current_time( 'mysql', true );

		$row = array(
			'session_id'     => (string) ( $data['session_id'] ?? '' ),
			'link_id'        => isset( $data['link_id'] ) && $data['link_id'] ? (int) $data['link_id'] : null,
			'status'         => 'pending',
			'amount_cents'   => (int) ( $data['amount_cents'] ?? 0 ),
			'currency'       => strtoupper( (string) ( $data['currency'] ?? 'USD' ) ),
			'description'    => isset( $data['description'] ) ? (string) $data['description'] : null,
			'customer_email' => isset( $data['customer_email'] ) ? (string) $data['customer_email'] : null,
			'metadata'       => isset( $data['metadata'] ) ? wp_json_encode( $data['metadata'] ) : null,
			// Which world minted this session; reports and KPIs only count live.
			'livemode'       => Handypay_Settings::is_test_mode() ? 0 : 1,
			'created_at'     => $now,
			'updated_at'     => $now,
		);

		$ok = $wpdb->insert( self::table_name(), $row );
		return $ok ? (int) $wpdb->insert_id : false;
	}

	public static function update_status_by_session( $session_id, $status, array $extra = array() ) {
		global $wpdb;
		$data = array_merge(
			array(
				'status'     => sanitize_text_field( $status ),
				'updated_at' => current_time( 'mysql', true ),
			),
			$extra
		);
		return $wpdb->update(
			self::table_name(),
			$data,
			array( 'session_id' => (string) $session_id )
		);
	}

	public static function find_by_session( $session_id ) {
		global $wpdb;
		$table = self::table_name();
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE session_id = %s LIMIT 1", $session_id ),
			ARRAY_A
		);
	}

	/**
	 * The payment a refund or dispute is about. Those events name HandyPay's
	 * payment id only; it is stored when the payment is confirmed.
	 */
	public static function find_by_payment_intent( $payment_intent, $livemode ) {
		global $wpdb;
		$table = self::table_name();
		return '' === (string) $payment_intent ? null : $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE payment_intent = %s AND livemode = %d LIMIT 1", $payment_intent, (int) $livemode ),
			ARRAY_A
		);
	}

	public static function set_dismissed( $id, $dismissed ) {
		global $wpdb;
		return $wpdb->update(
			self::table_name(),
			array(
				'dismissed_at' => $dismissed ? current_time( 'mysql', true ) : null,
				'updated_at'   => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $id )
		);
	}

	/**
	 * Take a named lock that only one request at a time can hold. A lock left
	 * behind by a crashed request can be taken over after $ttl seconds.
	 */
	public static function lock( $name, $ttl ) {
		global $wpdb;
		$option = 'handypay_lock_' . $name;
		$now    = time();
		if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $option, $now ) ) ) {
			return true;
		}
		$since = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) );
		if ( $since > $now - $ttl ) {
			return false;
		}
		return (bool) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $now, $option, $since ) );
	}

	public static function unlock( $name ) {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => 'handypay_lock_' . $name ) );
	}

	/**
	 * The currency the site has sold in most, for the dashboard's KPI and chart
	 * views. Never use it to decide what a button charges: it changes with every
	 * sale. That is Handypay_Settings::default_currency().
	 */
	public static function primary_currency() {
		global $wpdb;
		$table = self::table_name();
		$value = $wpdb->get_var(
			"SELECT currency FROM {$table} WHERE status = 'paid' AND livemode = 1 GROUP BY currency ORDER BY COUNT(*) DESC, MAX(created_at) DESC LIMIT 1"
		);
		if ( ! $value && function_exists( 'get_woocommerce_currency' ) ) {
			// The store's own currency, not the one a currency switcher shows this visitor.
			$value = get_option( 'woocommerce_currency' );
		}
		$value = strtoupper( preg_replace( '/[^A-Z]/', '', (string) ( $value ?: 'USD' ) ) );
		return in_array( $value, Handypay_Settings::currency_codes(), true ) ? $value : 'USD';
	}

}
