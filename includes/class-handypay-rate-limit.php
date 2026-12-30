<?php
/**
 * Small transient-backed rate limiter for the public (nopriv) endpoints.
 *
 * Checkout-session creation hits the HandyPay API and inserts a local row, so
 * an anonymous loop would flood the merchant's dashboard and burn outbound
 * requests. A real customer clicks once or twice; these ceilings are generous.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Rate_Limit {

	/** Cloudflare's published IPv6 ranges as leading hex digits (cloudflare.com/ips-v6). */
	const CLOUDFLARE_IPV6 = array( '2400cb00', '26064700', '2803f800', '2405b500', '24058100', '2a0698c', '2c0ff248' );

	/**
	 * Check-and-count one hit against a per-visitor bucket.
	 *
	 * @param string $bucket    Endpoint identifier, e.g. 'session' or 'link'.
	 * @param int    $per_min   Allowed hits per minute (default 6).
	 * @param int    $per_hour  Allowed hits per hour (default 30).
	 * @return bool  True when the request is allowed.
	 */
	public static function allow( $bucket, $per_min = 6, $per_hour = 30 ) {
		$ip = self::client_key();
		if ( '' === $ip ) {
			return true; // no address to key on (CLI/test) — don't block
		}
		$id = md5( $bucket . '|' . $ip . '|' . wp_salt( 'nonce' ) );

		$minute = 'handypay_rl_m_' . $id;
		$hour   = 'handypay_rl_h_' . $id;

		list( $m, $m_left ) = self::count( $minute, MINUTE_IN_SECONDS );
		list( $h, $h_left ) = self::count( $hour, HOUR_IN_SECONDS );
		if ( $m >= $per_min || $h >= $per_hour ) {
			return false;
		}
		set_transient( $minute, array( $m + 1, time() + $m_left ), $m_left );
		set_transient( $hour, array( $h + 1, time() + $h_left ), $h_left );
		return true;
	}

	/**
	 * Hits so far and seconds until the count starts again. The end is fixed by
	 * the first hit; moving it with every hit would never let a busy address go.
	 */
	private static function count( $key, $length ) {
		$saved = get_transient( $key );
		$left  = is_array( $saved ) ? (int) $saved[1] - time() : 0;
		return $left > 0 ? array( (int) $saved[0], min( $left, $length ) ) : array( 0, $length );
	}

	/**
	 * The address a visitor is counted under. One IPv6 connection owns a whole
	 * /64 network, so those count as one visitor.
	 */
	private static function client_key() {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- used only inside a hash.
		/**
		 * Visitor address for rate limits. Sites behind a proxy or CDN that does
		 * not restore it can return the real one here. Read it only from a header
		 * your own proxy sets, because visitors can send any header they like.
		 *
		 * @param string $remote Address of the connection (REMOTE_ADDR).
		 */
		$ip = (string) apply_filters( 'handypay_client_ip', $remote );
		$ip = filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : $remote;
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return $ip;
		}
		$packed = inet_pton( $ip );
		if ( 0 === strpos( $packed, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			return inet_ntop( substr( $packed, 12 ) ); // IPv4 written as IPv6
		}
		// Cloudflare's own servers share networks. On a site where the visitor's
		// address is not restored, grouping them would count everybody as one.
		foreach ( self::CLOUDFLARE_IPV6 as $network ) {
			if ( 0 === strpos( bin2hex( $packed ), $network ) ) {
				return $ip;
			}
		}
		return bin2hex( substr( $packed, 0, 8 ) ) . '/64';
	}

	/** Standard JSON refusal for a throttled request. */
	public static function refuse() {
		wp_send_json_error(
			array( 'message' => __( 'Too many attempts from your connection — please wait a moment and try again.', 'handypay-payments') ),
			429
		);
	}
}
