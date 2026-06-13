<?php
/**
 * Symmetric crypto for secrets stored in wp_options.
 *
 * Why: API keys and webhook signing secrets are otherwise readable to anyone
 * with database access — a stolen backup, a poorly-isolated shared host, an
 * SQL-injection vuln in another plugin. We encrypt at rest with a key derived
 * from constants in wp-config.php (which live OUTSIDE the database). If the DB
 * is dumped without wp-config.php, the secrets stay opaque.
 *
 * Format on disk: "hpenc1:<base64( iv || ciphertext )>"
 * Old plaintext values are still readable (decrypt() returns them as-is).
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Crypto {

	const PREFIX = 'hpenc1:';

	/** Derive a 32-byte key from WP secret-keys. Constants live in wp-config.php. */
	private static function key() {
		$material  = ( defined( 'AUTH_KEY' )     ? AUTH_KEY     : '' )
			. '|' . ( defined( 'AUTH_SALT' )    ? AUTH_SALT    : '' )
			. '|' . ( defined( 'SECURE_AUTH_KEY' ) ? SECURE_AUTH_KEY : '' );
		// Domain-separate from other plugins that might do the same.
		return hash_hmac( 'sha256', 'handypay/v1', $material, true );
	}

	public static function available() {
		return function_exists( 'openssl_encrypt' )
			&& function_exists( 'random_bytes' )
			&& defined( 'AUTH_KEY' )
			&& AUTH_KEY
			&& ! preg_match( '/put your unique phrase here/i', (string) AUTH_KEY );
	}

	public static function is_encrypted( $value ) {
		return is_string( $value ) && 0 === strpos( $value, self::PREFIX );
	}

	public static function encrypt( $plaintext ) {
		if ( ! is_string( $plaintext ) || '' === $plaintext ) {
			return '';
		}
		if ( self::is_encrypted( $plaintext ) ) {
			// Already encrypted — don't double-wrap.
			return $plaintext;
		}
		if ( ! self::available() ) {
			// Fail open: store plaintext rather than lock the merchant out.
			// SECURITY.md tells admins how to enable AUTH_KEY to get encryption.
			return $plaintext;
		}
		$iv  = random_bytes( 16 );
		$ct  = openssl_encrypt( $plaintext, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv );
		if ( false === $ct ) {
			return $plaintext;
		}
		return self::PREFIX . base64_encode( $iv . $ct );
	}

	public static function decrypt( $stored ) {
		if ( ! is_string( $stored ) || '' === $stored ) {
			return '';
		}
		if ( ! self::is_encrypted( $stored ) ) {
			// Legacy plaintext — return as-is.
			return $stored;
		}
		if ( ! self::available() ) {
			return '';
		}
		$blob = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true );
		if ( false === $blob || strlen( $blob ) < 17 ) {
			return '';
		}
		$iv  = substr( $blob, 0, 16 );
		$ct  = substr( $blob, 16 );
		$pt  = openssl_decrypt( $ct, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv );
		return false === $pt ? '' : $pt;
	}
}
