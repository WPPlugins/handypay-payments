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
			livemode TINYINT(1) NOT NULL DEFAULT 1,
			dismissed_at DATETIME NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY session_id (session_id),
			KEY link_id_idx (link_id),
			KEY status_idx (status),
			KEY created_at_idx (created_at)
		) {$charset};";

		dbDelta( $sql );

		// Sibling table: payment links.
		Handypay_Links_Db::create_table();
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

	public static function list_recent( $limit = 50, $offset = 0, $search = '', $show_dismissed = false ) {
		global $wpdb;
		$table  = self::table_name();
		$limit  = max( 1, min( 200, (int) $limit ) );
		$offset = max( 0, (int) $offset );
		$search = trim( (string) $search );
		// Dismissed rows live in their own view, exactly like the portal.
		$vis = $show_dismissed ? 'dismissed_at IS NOT NULL' : 'dismissed_at IS NULL';
		if ( '' !== $search ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			return $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE {$vis} AND (description LIKE %s OR customer_email LIKE %s OR session_id LIKE %s) ORDER BY created_at DESC LIMIT %d OFFSET %d",
					$like, $like, $like, $limit, $offset
				),
				ARRAY_A
			);
		}
		return $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE {$vis} ORDER BY created_at DESC LIMIT %d OFFSET %d", $limit, $offset ),
			ARRAY_A
		);
	}

	public static function count_all( $search = '', $show_dismissed = false ) {
		global $wpdb;
		$table  = self::table_name();
		$search = trim( (string) $search );
		$vis    = $show_dismissed ? 'dismissed_at IS NOT NULL' : 'dismissed_at IS NULL';
		if ( '' !== $search ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			return (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$vis} AND (description LIKE %s OR customer_email LIKE %s OR session_id LIKE %s)", $like, $like, $like )
			);
		}
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$vis}" );
	}

	/** How many rows the admin has dismissed (for the toggle link). */
	public static function count_dismissed() {
		global $wpdb;
		$table = self::table_name();
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE dismissed_at IS NOT NULL" );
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

	/**
	 * Aggregate revenue + payment count over a window.
	 * Counts only rows with status = 'paid'.
	 *
	 * @param string|null $since_mysql  UTC datetime in 'Y-m-d H:i:s' format, or null for all time.
	 * @return array { revenue_cents:int, count:int }
	 */
	public static function aggregate_paid( $since_mysql = null, $currency = null ) {
		global $wpdb;
		$table = self::table_name();
		$currency = strtoupper( (string) ( $currency ?: self::primary_currency() ) );
		if ( $since_mysql ) {
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT COALESCE(SUM(amount_cents),0) AS revenue_cents, COUNT(*) AS cnt
					 FROM {$table}
						 WHERE status = 'paid' AND livemode = 1 AND currency = %s AND created_at >= %s",
					$currency, $since_mysql
				),
				ARRAY_A
			);
		} else {
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT COALESCE(SUM(amount_cents),0) AS revenue_cents, COUNT(*) AS cnt
					 FROM {$table}
					 WHERE status = 'paid' AND livemode = 1 AND currency = %s",
					$currency
				),
				ARRAY_A
			);
		}
		return array(
			'revenue_cents' => (int) ( $row['revenue_cents'] ?? 0 ),
			'count'         => (int) ( $row['cnt'] ?? 0 ),
		);
	}

	/**
	 * Daily paid-revenue series for the last N days (UTC). Used by the sparkline.
	 *
	 * @return array<array{date:string, revenue_cents:int, count:int}>
	 */
	public static function daily_revenue_series( $days = 30, $currency = null ) {
		global $wpdb;
		$table = self::table_name();
		$days  = max( 1, min( 365, (int) $days ) );
		$currency = strtoupper( (string) ( $currency ?: self::primary_currency() ) );

		// Compute the cutoff in PHP so this works on both MySQL and SQLite
		// (Studio uses SQLite; UTC_TIMESTAMP() / INTERVAL aren't portable).
		$since = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE(created_at) AS day, SUM(amount_cents) AS revenue_cents, COUNT(*) AS cnt
				 FROM {$table}
					 WHERE status = 'paid' AND livemode = 1 AND currency = %s AND created_at >= %s
				 GROUP BY DATE(created_at)
				 ORDER BY day ASC",
					$currency, $since
			),
			ARRAY_A
		);

		// Backfill missing days with zeros so the sparkline is continuous.
		$by_day = array();
		foreach ( $rows as $r ) {
			$by_day[ $r['day'] ] = array(
				'date'          => (string) $r['day'],
				'revenue_cents' => (int) $r['revenue_cents'],
				'count'         => (int) $r['cnt'],
			);
		}

		$series = array();
		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$day = gmdate( 'Y-m-d', time() - ( $i * DAY_IN_SECONDS ) );
			$series[] = $by_day[ $day ] ?? array( 'date' => $day, 'revenue_cents' => 0, 'count' => 0 );
		}
		return $series;
	}

	/** Count rows grouped by status. */
	public static function status_breakdown() {
		global $wpdb;
		$table = self::table_name();
		$rows  = $wpdb->get_results( "SELECT status, COUNT(*) AS cnt FROM {$table} GROUP BY status", ARRAY_A );
		$out   = array();
		foreach ( $rows as $r ) {
			$out[ (string) $r['status'] ] = (int) $r['cnt'];
		}
		return $out;
	}

	// ── Reports: range-scoped reads ─────────────────────────────────────────
	// All take a UTC [start, end) window ('Y-m-d H:i:s'); null = unbounded.

	/** Build the " AND created_at …" clause + push params (by reference). */
	private static function range_clause( $start, $end, array &$params ) {
		$parts = array();
		if ( $start ) { $parts[] = 'created_at >= %s'; $params[] = $start; }
		if ( $end )   { $parts[] = 'created_at < %s';  $params[] = $end; }
		return $parts ? ' AND ' . implode( ' AND ', $parts ) : '';
	}

	/**
	 * Paid totals + refunds + counts grouped by currency for the window.
	 * @return array<array{currency:string, revenue_cents:int, refunded_cents:int, paid_count:int, total_count:int}>
	 */
	public static function report_by_currency( $start = null, $end = null ) {
		global $wpdb;
		$table  = self::table_name();
		$params = array();
		$where  = self::range_clause( $start, $end, $params );
		$sql    = "SELECT currency,
				COALESCE(SUM(CASE WHEN status='paid' THEN amount_cents ELSE 0 END),0) AS revenue_cents,
				COALESCE(SUM(amount_refunded_cents),0) AS refunded_cents,
				SUM(CASE WHEN status='paid' THEN 1 ELSE 0 END) AS paid_count,
				COUNT(*) AS total_count
			FROM {$table}
			WHERE livemode = 1{$where}
			GROUP BY currency
			ORDER BY revenue_cents DESC";
		$rows = $params ? $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ) : $wpdb->get_results( $sql, ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array(
				'currency'       => strtoupper( (string) $r['currency'] ),
				'revenue_cents'  => (int) $r['revenue_cents'],
				'refunded_cents' => (int) $r['refunded_cents'],
				'paid_count'     => (int) $r['paid_count'],
				'total_count'    => (int) $r['total_count'],
			);
		}
		return $out;
	}

	/** Count + amount grouped by status for the window. */
	public static function report_by_status( $start = null, $end = null ) {
		global $wpdb;
		$table  = self::table_name();
		$params = array();
		$where  = self::range_clause( $start, $end, $params );
		$sql    = "SELECT status, COUNT(*) AS cnt, COALESCE(SUM(amount_cents),0) AS amount_cents
			FROM {$table} WHERE 1=1{$where} GROUP BY status ORDER BY cnt DESC";
		$rows = $params ? $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ) : $wpdb->get_results( $sql, ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array(
				'status'       => (string) $r['status'],
				'count'        => (int) $r['cnt'],
				'amount_cents' => (int) $r['amount_cents'],
			);
		}
		return $out;
	}

	/**
	 * Daily paid-revenue series across an explicit [start, end) window (UTC),
	 * zero-filled so the chart is continuous.
	 * @return array<array{date:string, revenue_cents:int, count:int}>
	 */
	public static function report_series( $start_mysql, $end_mysql, $currency = null ) {
		global $wpdb;
		$table = self::table_name();
		$currency = strtoupper( (string) ( $currency ?: self::primary_currency() ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE(created_at) AS day, SUM(amount_cents) AS revenue_cents, COUNT(*) AS cnt
				 FROM {$table}
				 WHERE status = 'paid' AND livemode = 1 AND created_at >= %s AND created_at < %s AND currency = %s
				 GROUP BY DATE(created_at) ORDER BY day ASC",
				$start_mysql, $end_mysql, $currency
			),
			ARRAY_A
		);
		$by_day = array();
		foreach ( (array) $rows as $r ) {
			$by_day[ (string) $r['day'] ] = array(
				'date'          => (string) $r['day'],
				'revenue_cents' => (int) $r['revenue_cents'],
				'count'         => (int) $r['cnt'],
			);
		}
		$series   = array();
		$cursor   = strtotime( gmdate( 'Y-m-d', strtotime( $start_mysql ) ) );
		$last_day = strtotime( gmdate( 'Y-m-d', strtotime( $end_mysql ) - 1 ) );
		// Cap at 366 buckets so an "all time" range can't explode the payload.
		$guard = 0;
		while ( $cursor <= $last_day && $guard < 366 ) {
			$day      = gmdate( 'Y-m-d', $cursor );
			$series[] = $by_day[ $day ] ?? array( 'date' => $day, 'revenue_cents' => 0, 'count' => 0 );
			$cursor  += DAY_IN_SECONDS;
			$guard++;
		}
		return $series;
	}

	/** Rows in the window (all statuses), newest first — for the table + CSV. */
	public static function report_rows( $start = null, $end = null, $limit = 100, $offset = 0 ) {
		global $wpdb;
		$table  = self::table_name();
		$limit  = max( 1, min( 5000, (int) $limit ) );
		$offset = max( 0, (int) $offset );
		$params = array();
		$where  = self::range_clause( $start, $end, $params );
		$params[] = $limit;
		$params[] = $offset;
		$sql = "SELECT * FROM {$table} WHERE 1=1{$where} ORDER BY created_at DESC LIMIT %d OFFSET %d";
		return $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );
	}

	/** Earliest payment timestamp ('Y-m-d H:i:s' UTC), or null if the table is empty. */
	public static function report_min_date() {
		global $wpdb;
		$table = self::table_name();
		$val   = $wpdb->get_var( "SELECT MIN(created_at) FROM {$table}" );
		return $val ? (string) $val : null;
	}

	/** Total row count in the window. */
	public static function report_count( $start = null, $end = null ) {
		global $wpdb;
		$table  = self::table_name();
		$params = array();
		$where  = self::range_clause( $start, $end, $params );
		$sql    = "SELECT COUNT(*) FROM {$table} WHERE 1=1{$where}";
		return (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $sql, $params ) ) : $wpdb->get_var( $sql ) );
	}
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
}
