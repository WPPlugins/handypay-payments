<?php
/**
 * Payment links — custom table CRUD.
 * Table: {prefix}_handypay_links
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Links_Db {

	// Dedicated data-access layer for the plugin's own custom table
	// ({prefix}handypay_links). Queries hit that table directly with prepared
	// value params; the only interpolated identifier is the table name, derived
	// from $wpdb->prefix (never user input). Real-time reads — caching N/A.
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

	const TABLE = 'handypay_links';

	/** The most HandyPay takes in one payment, in cents. */
	const MAX_CENTS = 99999999;

	/** Customers can pay with this button now. The same rules as status(), for lists. Takes one value: the time now. */
	const PAYABLE = '( active <> 0 AND ( expires_at IS NULL OR expires_at >= %s ) AND ( reusable <> 0 OR use_count < 1 ) AND ( max_uses IS NULL OR max_uses < 1 OR use_count < max_uses ) )';

	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	public static function create_table() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table_name();
		$charset = $wpdb->get_charset_collate();

		// Notes on portability for the Studio SQLite integration:
		// - dbDelta understands MySQL-style schemas and the SQLite drop-in
		//   translates them; we keep types conservative.
		// Where the customer chooses (custom_amount), amount_cents is the suggested
		// amount (0 = none), min_cents the smallest one taken, and quick_amounts up
		// to four amounts in cents, comma separated.
		$sql = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			slug VARCHAR(64) NOT NULL,
			name VARCHAR(191) NOT NULL,
			amount_cents BIGINT NOT NULL DEFAULT 0,
			currency VARCHAR(8) NOT NULL DEFAULT 'USD',
			description TEXT NULL,
			button_text VARCHAR(191) NULL,
			reusable TINYINT(1) NOT NULL DEFAULT 1,
			max_uses INT NULL,
			use_count INT NOT NULL DEFAULT 0,
			active TINYINT(1) NOT NULL DEFAULT 1,
			require_email TINYINT(1) NOT NULL DEFAULT 0,
			expires_at DATETIME NULL,
			button_bg VARCHAR(32) NULL,
			button_text_color VARCHAR(32) NULL,
			button_hover_bg VARCHAR(32) NULL,
			button_radius INT NULL,
			custom_amount TINYINT(1) NOT NULL DEFAULT 0,
			min_cents BIGINT NULL,
			quick_amounts VARCHAR(191) NULL,
			pass_fees TINYINT(1) NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY slug (slug),
			KEY active_idx (active),
			KEY created_at_idx (created_at)
		) {$charset};";

		dbDelta( $sql );
	}

	public static function drop_table() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::table_name() );
	}

	/**
	 * Save a new button. Problems come back as a WP_Error whose codes are the
	 * names of the fields they belong to.
	 *
	 * @return int|WP_Error Row ID.
	 */
	public static function insert( array $data ) {
		global $wpdb;
		$row = self::prepare_row( $data );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		$now = current_time( 'mysql', true );
		$row['created_at'] = $now;
		$row['updated_at'] = $now;
		return $wpdb->insert( self::table_name(), $row ) ? (int) $wpdb->insert_id : self::not_saved();
	}

	/** @return true|WP_Error Same errors as insert(). */
	public static function update( $id, array $data ) {
		global $wpdb;
		$row = self::prepare_row( $data, $id );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		$row['updated_at'] = current_time( 'mysql', true );
		return false === $wpdb->update( self::table_name(), $row, array( 'id' => (int) $id ) ) ? self::not_saved() : true;
	}

	private static function not_saved() {
		return new WP_Error( 'save', __( 'The button could not be saved. Please try again.', 'handypay-payments' ) );
	}

	/** Switch a button on or off. */
	public static function set_active( $id, $active ) {
		global $wpdb;
		return false !== $wpdb->update( self::table_name(), array( 'active' => $active ? 1 : 0, 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => (int) $id ) );
	}

	/**
	 * Copy a button, with a link of its own and no uses yet.
	 *
	 * @return int|WP_Error Row ID of the copy.
	 */
	public static function duplicate( array $row ) {
		if ( ! empty( $row['expires_at'] ) && strtotime( $row['expires_at'] . ' UTC' ) < time() ) {
			$row['expires_at'] = null;
		}
		/* translators: %s: name of the copied button */
		return self::insert( array_merge( $row, array( 'name' => sprintf( __( '%s (copy)', 'handypay-payments' ), $row['name'] ), 'slug' => '', 'active' => 1 ) ) );
	}

	public static function delete( $id ) {
		global $wpdb;
		return (bool) $wpdb->delete( self::table_name(), array( 'id' => (int) $id ) );
	}

	public static function find( $id ) {
		global $wpdb;
		$table = self::table_name();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $id ), ARRAY_A );
	}

	public static function find_by_slug( $slug ) {
		global $wpdb;
		$table = self::table_name();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE slug = %s LIMIT 1", $slug ), ARRAY_A );
	}

	/**
	 * Buttons, newest first.
	 *
	 * @param string $state  '' for all, 'active', or 'done' for off, used up and expired ones.
	 * @param string $search Text in the name, link or description.
	 */
	public static function rows( $state = '', $search = '', $limit = 25, $offset = 0 ) {
		global $wpdb;
		list( $where, $values ) = self::where( $search );
		if ( '' !== $state ) {
			$where   .= ' AND ' . ( 'done' === $state ? 'NOT ' : '' ) . self::PAYABLE;
			$values[] = current_time( 'mysql', true );
		}
		array_push( $values, max( 1, (int) $limit ), max( 0, (int) $offset ) );
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table_name() . " WHERE $where ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", $values ), ARRAY_A );
	}

	/** @return array{all:int,active:int,done:int} Buttons per tab for a search. */
	public static function counts( $search = '' ) {
		global $wpdb;
		list( $where, $values ) = self::where( $search );
		array_unshift( $values, current_time( 'mysql', true ) );
		$n = (array) $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS n, SUM( CASE WHEN ' . self::PAYABLE . ' THEN 1 ELSE 0 END ) AS active FROM ' . self::table_name() . " WHERE $where", $values ), ARRAY_A );
		return array( 'all' => (int) ( $n['n'] ?? 0 ), 'active' => (int) ( $n['active'] ?? 0 ), 'done' => (int) ( $n['n'] ?? 0 ) - (int) ( $n['active'] ?? 0 ) );
	}

	/** @return array{0:string,1:array} SQL condition and its values. */
	private static function where( $search ) {
		global $wpdb;
		$search = trim( (string) $search );
		$like   = '%' . $wpdb->esc_like( $search ) . '%';
		return '' === $search ? array( '1 = 1', array() ) : array( '( name LIKE %s OR slug LIKE %s OR description LIKE %s )', array( $like, $like, $like ) );
	}

	public static function count_all() {
		global $wpdb;
		$table = self::table_name();
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	}

	/** Atomically bump use_count when a payment via this link succeeds. */
	public static function increment_use_count( $id ) {
		global $wpdb;
		$table = self::table_name();
		return $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET use_count = use_count + 1, updated_at = %s WHERE id = %d", current_time( 'mysql', true ), $id ) );
	}

	// ── Status helpers ──────────────────────────────────────────────────────

	/** Returns one of: 'active', 'inactive', 'used_up', 'expired'. */
	public static function status( array $row ) {
		if ( empty( $row['active'] ) ) {
			return 'inactive';
		}
		if ( ! empty( $row['expires_at'] ) && strtotime( $row['expires_at'] . ' UTC' ) < time() ) {
			return 'expired';
		}
		if ( empty( $row['reusable'] ) && (int) $row['use_count'] >= 1 ) {
			return 'used_up';
		}
		if ( ! empty( $row['max_uses'] ) && (int) $row['use_count'] >= (int) $row['max_uses'] ) {
			return 'used_up';
		}
		return 'active';
	}

	public static function is_payable( array $row ) {
		return 'active' === self::status( $row );
	}

	// ── Amounts ─────────────────────────────────────────────────────────────

	/**
	 * Cents from typed money: 1200, 1200.5 or 1,200.50. Text that can mean two
	 * amounts, like 50,00 or 1.200, is refused instead of guessed.
	 *
	 * @return int Cents, 0 when nothing was typed, -1 when it is not an amount.
	 */
	public static function parse_amount( $typed ) {
		$typed = trim( (string) $typed );
		if ( '' === $typed ) {
			return 0;
		}
		if ( ! preg_match( '/^(\d{1,12}|[1-9]\d{0,2}(?:,\d{3})+)(?:\.(\d{1,2}))?$/', $typed, $m ) ) {
			return -1;
		}
		return (int) str_replace( ',', '', $m[1] ) * 100 + (int) str_pad( $m[2] ?? '', 2, '0' );
	}

	/** @return int[] Amounts in cents offered as buttons on the payment page. */
	public static function quick_amounts( array $row ) {
		return empty( $row['quick_amounts'] ) ? array() : array_map( 'intval', explode( ',', (string) $row['quick_amounts'] ) );
	}

	/**
	 * The amount a customer typed on the payment page, checked against the button.
	 *
	 * @return int|WP_Error Cents.
	 */
	public static function customer_amount( array $row, $typed ) {
		// Phones of many countries only offer a comma. One or two digits after it are cents: 7,50.
		$cents = self::parse_amount( preg_replace( '/^(\d+),(\d{1,2})$/', '$1.$2', trim( (string) $typed ) ) );
		$min   = max( 1, (int) ( $row['min_cents'] ?? 0 ) );
		if ( $cents < 1 ) {
			return new WP_Error( 'amount', self::amount_help() );
		}
		if ( $cents < $min ) {
			/* translators: %s: amount */
			return new WP_Error( 'amount', sprintf( __( 'The smallest amount is %s.', 'handypay-payments' ), Handypay_UI::money( $min, $row['currency'] ) ) );
		}
		if ( $cents > self::MAX_CENTS ) {
			return new WP_Error( 'amount', self::too_much( $row['currency'] ) );
		}
		return $cents;
	}

	private static function amount_help() {
		return __( 'Write the amount like 50 or 50.00, with a dot before the cents.', 'handypay-payments' );
	}

	private static function too_much( $currency ) {
		/* translators: %s: amount */
		return sprintf( __( 'The largest amount is %s.', 'handypay-payments' ), Handypay_UI::money( self::MAX_CENTS, $currency ) );
	}

	// ── Internal ────────────────────────────────────────────────────────────

	/** Check everything and turn it into a table row. @return array|WP_Error */
	private static function prepare_row( array $data, $existing_id = null ) {
		$errors   = new WP_Error();
		$name     = trim( (string) ( $data['name'] ?? '' ) );
		$name     = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 191 ) : substr( $name, 0, 191 );
		$currency = strtoupper( sanitize_text_field( $data['currency'] ?? 'USD' ) );
		if ( '' === $name ) {
			$errors->add( 'name', __( 'Give the button a name. Customers see it when they pay.', 'handypay-payments' ) );
		}

		// Prices.
		$custom = ! empty( $data['custom_amount'] );
		$amount = (int) ( $data['amount_cents'] ?? 0 );
		$min    = $custom ? (int) ( $data['min_cents'] ?? 0 ) : null;
		$quick  = $custom ? array_values( array_filter( self::quick_amounts( $data ) ) ) : array();
		$check  = array( 'amount' => array( $amount ) );
		if ( $custom ) {
			$check = array( 'min' => array( $min ), 'suggested' => array( $amount ), 'quick' => $quick );
		}
		foreach ( $check as $field => $list ) {
			foreach ( $list as $cents ) {
				if ( $cents < 0 ) {
					$errors->add( $field, self::amount_help() );
				} elseif ( $cents > self::MAX_CENTS ) {
					$errors->add( $field, self::too_much( $currency ) );
				} elseif ( $cents > 0 && $min > 0 && $cents < $min ) {
					$errors->add( $field, __( 'This is below the smallest amount.', 'handypay-payments' ) );
				} elseif ( 0 === $cents && 'suggested' !== $field ) {
					$errors->add( $field, 'min' === $field ? __( 'Set the smallest amount you take.', 'handypay-payments' ) : __( 'Set a price above 0.', 'handypay-payments' ) );
				}
			}
		}
		$quick = array_slice( array_unique( $quick ), 0, 4 );
		sort( $quick );

		$reusable = ! empty( $data['reusable'] );
		$max_uses = $reusable ? (int) ( $data['max_uses'] ?? 0 ) : 1;
		if ( $max_uses < 0 ) {
			$errors->add( 'max_uses', __( 'Write how many times it can be paid, 1 or more.', 'handypay-payments' ) );
		}

		$expires = trim( (string) ( $data['expires_at'] ?? '' ) );
		if ( '' !== $expires && ! strtotime( $expires . ' UTC' ) ) {
			$errors->add( 'expires_at', __( 'Pick a date and time.', 'handypay-payments' ) );
		}

		$colors = array();
		foreach ( array( 'button_bg', 'button_text_color', 'button_hover_bg' ) as $field ) {
			$typed            = trim( (string) ( $data[ $field ] ?? '' ) );
			$typed            = preg_match( '/^[0-9a-f]{6}$/i', $typed ) ? '#' . $typed : $typed;
			$colors[ $field ] = '' === $typed ? null : Handypay_Settings::sanitize_color( $typed, '' );
			if ( '' === $colors[ $field ] ) {
				$errors->add( $field, __( 'Write a colour like #11ac35.', 'handypay-payments' ) );
			}
		}

		// A stored button keeps its link unless somebody typed another one: it is shared and printed.
		$typed  = trim( (string) ( $data['slug'] ?? '' ) );
		$stored = $existing_id ? self::find( $existing_id ) : null;
		$slug   = $stored && in_array( $typed, array( '', (string) $stored['slug'] ), true ) ? (string) $stored['slug'] : self::free_slug( $typed, $name, (int) $existing_id );
		if ( '' === $slug ) {
			$errors->add( 'slug', __( 'Use letters and numbers for the link ending.', 'handypay-payments' ) );
		}
		if ( $errors->get_error_codes() ) {
			return $errors;
		}

		return $colors + array(
			'slug'          => $slug,
			'name'          => $name,
			'amount_cents'  => $amount,
			'currency'      => $currency,
			'description'   => isset( $data['description'] ) ? wp_kses_post( $data['description'] ) : null,
			'button_text'   => isset( $data['button_text'] ) && '' !== $data['button_text'] ? sanitize_text_field( $data['button_text'] ) : null,
			'reusable'      => $reusable ? 1 : 0,
			'max_uses'      => $max_uses ? $max_uses : null,
			'active'        => isset( $data['active'] ) ? ( $data['active'] ? 1 : 0 ) : 1,
			'require_email' => ! empty( $data['require_email'] ) ? 1 : 0,
			'expires_at'    => '' !== $expires ? gmdate( 'Y-m-d H:i:s', strtotime( $expires . ' UTC' ) ) : null,
			'button_radius' => isset( $data['button_radius'] ) && '' !== $data['button_radius'] ? max( 0, min( 40, (int) $data['button_radius'] ) ) : null,
			'custom_amount' => $custom ? 1 : 0,
			'min_cents'     => $min,
			'quick_amounts' => $quick ? implode( ',', $quick ) : null,
			'pass_fees'     => ! empty( $data['pass_fees'] ) ? 1 : 0,
		);
	}

	/** A link ending no other button has: the typed one, or one made from the name. '' when nothing usable was typed. */
	private static function free_slug( $typed, $name, $own_id ) {
		global $wpdb;
		// An automatic ending gets a random part: the page is public and shows the
		// price, so "invoice-acme" must not be guessable. A typed one stays as typed.
		$random = '' === $typed ? '-' . strtolower( wp_generate_password( 6, false ) ) : '';
		// The column holds 64 characters. Cut whole letters, also of other alphabets.
		$base  = rtrim( utf8_uri_encode( urldecode( sanitize_title( '' === $typed ? $name : $typed ) ), 64 - 4 - strlen( $random ) ), '-' );
		$base  = '' === $typed ? ltrim( $base . $random, '-' ) : $base;
		$slug  = $base;
		$table = self::table_name();
		for ( $i = 2; '' !== $slug && $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE slug = %s AND id <> %d LIMIT 1", $slug, $own_id ) ); $i++ ) {
			$slug = $i > 999 ? $base . strtolower( wp_generate_password( 4, false ) ) : $base . '-' . $i;
		}
		return $slug;
	}
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
}
