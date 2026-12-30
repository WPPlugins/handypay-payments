<?php
/**
 * Reading the payments taken on this site, for the admin screens.
 *
 * All screens ask here, so they agree with each other: days are days in the
 * site's own time zone, live and test payments never mix, and amounts in
 * different currencies are never added together.
 *
 * A filter is an array with any of:
 *   live      1 or 0; the site's current mode when left out
 *   status    paid | pending | failed | refunded | disputed (see groups())
 *   from, to  days in the site's time zone, 'Y-m-d', both included
 *   search    text in the description, email or payment id
 *   search_in 'email' to look at the email only
 *   email     exactly this customer
 *   link_id   exactly this payment button
 *   currency  ISO code
 *   dismissed true for dismissed rows only, null for all; without it lists leave dismissed rows
 *             out, while totals and series count them: dismissing hides a row, not the money
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Payments {

	// This class reads the plugin's own table. Table names come from $wpdb, values are prepared, and figures must be current.
	// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter

	/** Money came in, whatever happened to it later. */
	const TAKEN = "status IN ('paid','refunded','disputed','dispute_lost')";

	/** What was given back. Older rows only carry the status. */
	const GIVEN_BACK = "CASE WHEN status = 'refunded' AND amount_refunded_cents = 0 THEN amount_cents ELSE amount_refunded_cents END";

	/** Tab => the stored statuses it covers. */
	public static function groups() {
		return array(
			'paid'     => array( 'paid' ),
			'pending'  => array( 'pending' ),
			'failed'   => array( 'failed', 'expired' ),
			'refunded' => array( 'refunded' ),
			'disputed' => array( 'disputed', 'dispute_lost' ),
		);
	}

	/** First moment of a site day as a database (UTC) time. $shift moves it by whole days. */
	public static function day_start( $day, $shift = 0 ) {
		$date = date_create_immutable( $day, wp_timezone() );
		if ( ! $date ) {
			$date = date_create_immutable( 'today', wp_timezone() );
		}
		return $date->setTime( 0, 0 )->modify( ( (int) $shift >= 0 ? '+' : '' ) . (int) $shift . ' days' )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/** Today in the site's time zone, moved by whole days, as 'Y-m-d'. */
	public static function day( $shift = 0 ) {
		return date_create_immutable( 'today', wp_timezone() )->modify( ( (int) $shift >= 0 ? '+' : '' ) . (int) $shift . ' days' )->format( 'Y-m-d' );
	}

	/** @return array{0:string,1:array} SQL condition and its values. */
	private static function where( array $filter ) {
		global $wpdb;
		$sql    = array( 'livemode = %d' );
		$values = array( isset( $filter['live'] ) ? (int) (bool) $filter['live'] : ( Handypay_Settings::is_test_mode() ? 0 : 1 ) );
		$groups = self::groups();
		if ( ! empty( $filter['status'] ) && isset( $groups[ $filter['status'] ] ) ) {
			$sql[]  = 'status IN (' . implode( ',', array_fill( 0, count( $groups[ $filter['status'] ] ), '%s' ) ) . ')';
			$values = array_merge( $values, $groups[ $filter['status'] ] );
		}
		if ( ! empty( $filter['from'] ) ) {
			$sql[]    = 'created_at >= %s';
			$values[] = self::day_start( $filter['from'] );
		}
		if ( ! empty( $filter['to'] ) ) {
			$sql[]    = 'created_at < %s';
			$values[] = self::day_start( $filter['to'], 1 );
		}
		if ( ! empty( $filter['until'] ) ) { // an exact database time, for "the same time yesterday"
			$sql[]    = 'created_at < %s';
			$values[] = $filter['until'];
		}
		$search = trim( (string) ( $filter['search'] ?? '' ) );
		if ( '' !== $search ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			if ( 'email' === ( $filter['search_in'] ?? '' ) ) {
				$sql[]    = 'customer_email LIKE %s';
				$values[] = $like;
			} else {
				$sql[] = '(description LIKE %s OR customer_email LIKE %s OR session_id LIKE %s)';
				array_push( $values, $like, $like, $like );
			}
		}
		foreach ( array( 'email' => 'customer_email', 'currency' => 'currency' ) as $key => $column ) {
			if ( ! empty( $filter[ $key ] ) ) {
				$sql[]    = "$column = %s";
				$values[] = (string) $filter[ $key ];
			}
		}
		if ( ! empty( $filter['link_id'] ) ) {
			$sql[]    = 'link_id = %d';
			$values[] = (int) $filter['link_id'];
		}
		if ( ! array_key_exists( 'dismissed', $filter ) ) {
			$sql[] = 'dismissed_at IS NULL';
		} elseif ( null !== $filter['dismissed'] ) {
			$sql[] = $filter['dismissed'] ? 'dismissed_at IS NOT NULL' : 'dismissed_at IS NULL';
		}
		return array( implode( ' AND ', $sql ), $values );
	}

	// ── Lists ───────────────────────────────────────────────────────────────

	/** Newest first. @return array<int,array> Rows of the payments table. */
	public static function rows( array $filter = array(), $limit = 25, $offset = 0 ) {
		global $wpdb;
		list( $where, $values ) = self::where( $filter );
		array_push( $values, max( 1, (int) $limit ), max( 0, (int) $offset ) );
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Handypay_Db::table_name() . " WHERE $where ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", $values ), ARRAY_A );
	}

	public static function count( array $filter = array() ) {
		global $wpdb;
		list( $where, $values ) = self::where( $filter );
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Handypay_Db::table_name() . " WHERE $where", $values ) );
	}

	/** Payments that turned paid after a moment (UTC), in the site's current mode. */
	public static function count_paid_since( $utc ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Handypay_Db::table_name() . " WHERE status = 'paid' AND amount_refunded_cents = 0 AND dismissed_at IS NULL AND livemode = %d AND updated_at > %s", Handypay_Settings::is_test_mode() ? 0 : 1, $utc ) );
	}

	/** Disputes still running, in the site's current mode. */
	public static function count_open_disputes() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Handypay_Db::table_name() . " WHERE status = 'disputed' AND dismissed_at IS NULL AND livemode = %d", Handypay_Settings::is_test_mode() ? 0 : 1 ) );
	}

	/** Rows per tab for the same filter, plus 'all'. @return array<string,int> */
	public static function counts( array $filter = array() ) {
		global $wpdb;
		unset( $filter['status'] );
		list( $where, $values ) = self::where( $filter );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM ' . Handypay_Db::table_name() . " WHERE $where GROUP BY status", $values ), ARRAY_A );
		$found = array_column( $rows, 'n', 'status' );
		$out   = array( 'all' => (int) array_sum( $found ) );
		foreach ( self::groups() as $group => $statuses ) {
			$out[ $group ] = (int) array_sum( array_intersect_key( $found, array_flip( $statuses ) ) );
		}
		return $out;
	}

	public static function find( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Handypay_Db::table_name() . ' WHERE id = %d', (int) $id ), ARRAY_A );
		return $row ? $row : null;
	}

	/** What a row should be called: a paid payment with something given back is its own state. */
	public static function state( array $row ) {
		if ( 'paid' === $row['status'] && (int) $row['amount_refunded_cents'] > 0 ) {
			return 'partially_refunded';
		}
		return (string) $row['status'];
	}

	/** Cents that can still be refunded. */
	public static function refundable( array $row ) {
		return 'paid' === $row['status'] ? max( 0, (int) $row['amount_cents'] - (int) $row['amount_refunded_cents'] ) : 0;
	}

	// ── Totals ──────────────────────────────────────────────────────────────

	/**
	 * Per currency, the currency with the most payments first.
	 *
	 * @return array<string,array{taken:int,returned:int,net:int,count:int,customers:int}>
	 */
	public static function totals( array $filter = array() ) {
		global $wpdb;
		$filter += array( 'dismissed' => null );
		list( $where, $values ) = self::where( $filter );
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT currency, SUM(amount_cents) AS taken, SUM(' . self::GIVEN_BACK . ") AS returned, COUNT(*) AS n, COUNT(DISTINCT CASE WHEN customer_email <> '' THEN LOWER(customer_email) END) AS customers
				 FROM " . Handypay_Db::table_name() . " WHERE $where AND " . self::TAKEN . ' GROUP BY currency ORDER BY n DESC, currency ASC',
				$values
			),
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $r ) {
			$out[ strtoupper( $r['currency'] ) ] = array(
				'taken'     => (int) $r['taken'],
				'returned'  => (int) $r['returned'],
				'net'       => (int) $r['taken'] - (int) $r['returned'],
				'count'     => (int) $r['n'],
				'customers' => (int) $r['customers'],
			);
		}
		return $out;
	}

	/**
	 * Money taken per day or month, without gaps.
	 *
	 * @param string $from 'Y-m-d'. @param string $to 'Y-m-d', included.
	 * @return array{unit:string,points:array<string,int>} 'day' keyed Y-m-d, or 'month' keyed Y-m for more than 120 days.
	 */
	public static function series( array $filter, $currency, $from, $to ) {
		global $wpdb;
		$filter = array_merge( array( 'dismissed' => null ), $filter, array( 'currency' => $currency, 'from' => $from, 'to' => $to ) );
		list( $where, $values ) = self::where( $filter );
		// Ten-minute buckets in UTC, put into the site's days here: databases do not all know time zones.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT SUBSTR(created_at, 1, 15) AS slot, SUM(amount_cents) AS cents FROM ' . Handypay_Db::table_name() . " WHERE $where AND " . self::TAKEN . ' GROUP BY slot', $values ), ARRAY_A );
		$zone   = wp_timezone();
		$first  = date_create_immutable( $from, $zone );
		$last   = date_create_immutable( $to, $zone );
		$months = $first->diff( $last )->days > 120;
		$format = $months ? 'Y-m' : 'Y-m-d';
		$points = array();
		// Days are compared, not moments: where clocks change at midnight a day can start at 01:00.
		for ( $d = $months ? $first->modify( 'first day of this month' ) : $first; $d->format( $format ) <= $last->format( $format ); $d = $d->modify( $months ? '+1 month' : '+1 day' ) ) {
			$points[ $d->format( $format ) ] = 0;
		}
		foreach ( $rows as $r ) {
			$key = date_create_immutable( $r['slot'] . '0', new DateTimeZone( 'UTC' ) )->setTimezone( $zone )->format( $format );
			if ( isset( $points[ $key ] ) ) {
				$points[ $key ] += (int) $r['cents'];
			}
		}
		return array( 'unit' => $months ? 'month' : 'day', 'points' => $points );
	}

	/**
	 * Sales per payment button, best first. Payments without a button have link_id 0.
	 *
	 * @return array<int,array{link_id:string,n:string,taken:string,returned:string}>
	 */
	public static function by_button( array $filter, $limit = 10 ) {
		global $wpdb;
		list( $where, $values ) = self::where( $filter + array( 'dismissed' => null ) );
		$values[] = (int) $limit;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT COALESCE(link_id, 0) AS link_id, COUNT(*) AS n, SUM(amount_cents) AS taken, SUM(' . self::GIVEN_BACK . ') AS returned FROM ' . Handypay_Db::table_name() . " WHERE $where AND " . self::TAKEN . ' GROUP BY COALESCE(link_id, 0) ORDER BY taken DESC, link_id ASC LIMIT %d', $values ), ARRAY_A );
	}

	/** Day of the first payment in the site's time zone, or today. */
	public static function first_day( array $filter = array() ) {
		global $wpdb;
		$filter += array( 'dismissed' => null );
		list( $where, $values ) = self::where( $filter );
		$first = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(created_at) FROM ' . Handypay_Db::table_name() . " WHERE $where", $values ) );
		return $first ? wp_date( 'Y-m-d', strtotime( $first . ' UTC' ) ) : self::day();
	}

	// ── Customers ───────────────────────────────────────────────────────────

	/**
	 * People who paid, by email address, latest first. Totals come per currency.
	 *
	 * @return array<string,array{email:string,count:int,first:string,last:string,totals:array<string,int>}>
	 */
	public static function customers( array $filter = array(), $limit = 25, $offset = 0 ) {
		global $wpdb;
		$table                  = Handypay_Db::table_name();
		list( $where, $values ) = self::where( $filter );
		$where .= " AND customer_email <> '' AND " . self::TAKEN;
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( "SELECT LOWER(customer_email) AS email, COUNT(*) AS n, MIN(created_at) AS first_at, MAX(created_at) AS last_at FROM $table WHERE $where GROUP BY LOWER(customer_email) ORDER BY last_at DESC, email ASC LIMIT %d OFFSET %d", array_merge( $values, array( max( 1, (int) $limit ), max( 0, (int) $offset ) ) ) ), ARRAY_A );
		$out    = array();
		foreach ( $rows as $r ) {
			$out[ $r['email'] ] = array( 'email' => $r['email'], 'count' => (int) $r['n'], 'first' => $r['first_at'], 'last' => $r['last_at'], 'totals' => array() );
		}
		if ( $out ) {
			$marks = implode( ',', array_fill( 0, count( $out ), '%s' ) );
			$sums  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT LOWER(customer_email) AS email, currency, SUM(amount_cents - " . self::GIVEN_BACK . ") AS cents FROM $table WHERE $where AND LOWER(customer_email) IN ($marks) GROUP BY LOWER(customer_email), currency", array_merge( $values, array_keys( $out ) ) ), ARRAY_A );
			foreach ( $sums as $r ) {
				$out[ $r['email'] ]['totals'][ strtoupper( $r['currency'] ) ] = (int) $r['cents'];
			}
		}
		return $out;
	}

	public static function count_customers( array $filter = array() ) {
		global $wpdb;
		list( $where, $values ) = self::where( $filter );
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT LOWER(customer_email)) FROM ' . Handypay_Db::table_name() . " WHERE $where AND customer_email <> '' AND " . self::TAKEN, $values ) );
	}
	// phpcs:enable
}
