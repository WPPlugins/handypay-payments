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

	/**
	 * Check-and-count one hit against a per-IP bucket.
	 *
	 * @param string $bucket    Endpoint identifier, e.g. 'session' or 'link'.
	 * @param int    $per_min   Allowed hits per minute (default 6).
	 * @param int    $per_hour  Allowed hits per hour (default 30).
	 * @return bool  True when the request is allowed.
	 */
	public static function allow( $bucket, $per_min = 6, $per_hour = 30 ) {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- used only inside a hash.
		if ( '' === $ip ) {
			return true; // no address to key on (CLI/test) — don't block
		}
		$id = md5( $bucket . '|' . $ip . '|' . wp_salt( 'nonce' ) );

		$minute = 'handypay_rl_m_' . $id;
		$hour   = 'handypay_rl_h_' . $id;

		$m = (int) get_transient( $minute );
		$h = (int) get_transient( $hour );
		if ( $m >= $per_min || $h >= $per_hour ) {
			return false;
		}
		set_transient( $minute, $m + 1, MINUTE_IN_SECONDS );
		set_transient( $hour, $h + 1, HOUR_IN_SECONDS );
		return true;
	}

	/** Standard JSON refusal for a throttled request. */
	public static function refuse() {
		wp_send_json_error(
			array( 'message' => __( 'Too many attempts from your connection — please wait a moment and try again.', 'handypay-payments') ),
			429
		);
	}
}
