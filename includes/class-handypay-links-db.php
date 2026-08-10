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
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

	const TABLE = 'handypay_links';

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
	 * Insert a link. Returns inserted row ID or WP_Error.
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

		$ok = $wpdb->insert( self::table_name(), $row );
		if ( ! $ok ) {
			$msg = $wpdb->last_error ?: __( 'Could not save link.', 'handypay-payments');
			return new WP_Error( 'handypay_links_insert_failed', $msg );
		}
		return (int) $wpdb->insert_id;
	}

	public static function update( $id, array $data ) {
		global $wpdb;
		$row = self::prepare_row( $data, $id );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		$row['updated_at'] = current_time( 'mysql', true );
		$ok = $wpdb->update( self::table_name(), $row, array( 'id' => (int) $id ) );
		return false === $ok ? new WP_Error( 'handypay_links_update_failed', $wpdb->last_error ?: 'update failed' ) : true;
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

	public static function list_all( $limit = 100, $offset = 0 ) {
		global $wpdb;
		$table  = self::table_name();
		$limit  = max( 1, min( 200, (int) $limit ) );
		$offset = max( 0, (int) $offset );
		return $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} ORDER BY created_at DESC LIMIT %d OFFSET %d", $limit, $offset ),
			ARRAY_A
		);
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

	// ── Internal ────────────────────────────────────────────────────────────

	/** Sanitize + slug-uniqueness check. Returns array or WP_Error. */
	private static function prepare_row( array $data, $existing_id = null ) {
		global $wpdb;
		$name = trim( (string) ( $data['name'] ?? '' ) );
		if ( '' === $name ) {
			return new WP_Error( 'handypay_links_missing_name', __( 'Name is required.', 'handypay-payments') );
		}

		$slug = trim( (string) ( $data['slug'] ?? '' ) );
		if ( '' === $slug ) {
			// Auto slugs get a random suffix: /pay/<slug> is a public page that
			// shows the name, description, and amount, so name-derived slugs
			// ("invoice-acme-corp", plus -2/-3 series) are guessable. A merchant
			// who types a custom slug keeps exactly what they typed.
			$slug = sanitize_title( $name . '-' . strtolower( wp_generate_password( 6, false ) ) );
		} else {
			$slug = sanitize_title( $slug );
		}
		if ( '' === $slug ) {
			return new WP_Error( 'handypay_links_bad_slug', __( 'Invalid slug.', 'handypay-payments') );
		}

		// Ensure uniqueness.
		$table = self::table_name();
		$clash = $existing_id
			? $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE slug = %s AND id != %d LIMIT 1", $slug, (int) $existing_id ) )
			: $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE slug = %s LIMIT 1", $slug ) );
		if ( $clash ) {
			// Append -N until unique.
			$base = $slug;
			$i    = 2;
			while ( true ) {
				$candidate = $base . '-' . $i;
				$exists    = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE slug = %s LIMIT 1", $candidate ) );
				if ( ! $exists ) {
					$slug = $candidate;
					break;
				}
				$i++;
				if ( $i > 999 ) {
					return new WP_Error( 'handypay_links_slug_clash', __( 'Could not generate a unique slug.', 'handypay-payments') );
				}
			}
		}

		$amount_cents = isset( $data['amount_cents'] )
			? max( 0, (int) $data['amount_cents'] )
			: 0;
		if ( $amount_cents <= 0 ) {
			return new WP_Error( 'handypay_links_bad_amount', __( 'Amount must be greater than 0.', 'handypay-payments') );
		}

		$reusable = ! empty( $data['reusable'] ) ? 1 : 0;
		$max_uses = null;
		if ( $reusable && isset( $data['max_uses'] ) && '' !== $data['max_uses'] && (int) $data['max_uses'] > 0 ) {
			$max_uses = (int) $data['max_uses'];
		} elseif ( ! $reusable ) {
			$max_uses = 1; // Non-reusable links cap at 1 use.
		}

		$expires_at = null;
		if ( ! empty( $data['expires_at'] ) ) {
			$ts = strtotime( (string) $data['expires_at'] );
			if ( $ts ) {
				$expires_at = gmdate( 'Y-m-d H:i:s', $ts );
			}
		}

		$row = array(
			'slug'             => $slug,
			'name'             => $name,
			'amount_cents'     => $amount_cents,
			'currency'         => strtoupper( sanitize_text_field( $data['currency'] ?? 'USD' ) ),
			'description'      => isset( $data['description'] ) ? wp_kses_post( $data['description'] ) : null,
			'button_text'      => isset( $data['button_text'] ) && '' !== $data['button_text']
				? sanitize_text_field( $data['button_text'] )
				: null,
			'reusable'         => $reusable,
			'max_uses'         => $max_uses,
			'active'           => isset( $data['active'] ) ? ( $data['active'] ? 1 : 0 ) : 1,
			'require_email'    => ! empty( $data['require_email'] ) ? 1 : 0,
			'expires_at'       => $expires_at,
			'button_bg'        => isset( $data['button_bg'] ) && '' !== $data['button_bg']
				? Handypay_Settings::sanitize_color( $data['button_bg'], '' )
				: null,
			'button_text_color' => isset( $data['button_text_color'] ) && '' !== $data['button_text_color']
				? Handypay_Settings::sanitize_color( $data['button_text_color'], '' )
				: null,
			'button_hover_bg'  => isset( $data['button_hover_bg'] ) && '' !== $data['button_hover_bg']
				? Handypay_Settings::sanitize_color( $data['button_hover_bg'], '' )
				: null,
			'button_radius'    => isset( $data['button_radius'] ) && '' !== $data['button_radius']
				? max( 0, min( 40, (int) $data['button_radius'] ) )
				: null,
		);
		return $row;
	}
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
}
