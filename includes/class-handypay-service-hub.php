<?php
/**
 * Service hub cards for the HandyPay dashboard: live system status, the
 * latest product updates from the shared changelog feed, help & support
 * entry points, and the merchant's bank-account state with the right
 * next step. Everything is transient-cached so the dashboard never waits
 * on the network twice in a row.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Service_Hub {

	const STATUS_TRANSIENT    = 'handypay_system_status';
	const CHANGELOG_TRANSIENT = 'handypay_changelog_feed';
	const ACCOUNT_TRANSIENT   = 'handypay_account_summary';

	const STATUS_PAGE_URL     = 'https://merchant.handypay.me/status';
	const CHANGELOG_PAGE_URL  = 'https://tryhandypay.com/changelog';
	const SUPPORT_EMAIL       = 'support@tryhandypay.com';
	const BANK_SETTINGS_URL   = 'https://merchant.handypay.me/dashboard/settings/bank-accounts?source=wp-plugin';

	/**
	 * Probe the platform health endpoint (5-minute cache).
	 *
	 * @return array{state:string, checked_at:int}  state: ok|degraded|unknown
	 */
	public static function system_status() {
		$cached = get_transient( self::STATUS_TRANSIENT );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$base   = rtrim( (string) Handypay_Settings::get( 'api_base', HANDYPAY_API_BASE_DEFAULT ), '/' );
		$resp   = wp_remote_get( $base . '/app/health', array( 'timeout' => 5 ) );
		$code   = is_wp_error( $resp ) ? 0 : (int) wp_remote_retrieve_response_code( $resp );
		$state  = ( $code >= 200 && $code < 300 ) ? 'ok' : ( $code > 0 ? 'degraded' : 'unknown' );
		$result = array(
			'state'      => $state,
			'checked_at' => time(),
		);
		set_transient( self::STATUS_TRANSIENT, $result, 5 * MINUTE_IN_SECONDS );
		return $result;
	}

	/** The last known answer, without asking: 'ok', 'degraded' or 'unknown'. For the sidebar, which is on every screen. */
	public static function known_status() {
		$cached = get_transient( self::STATUS_TRANSIENT );
		return is_array( $cached ) ? (string) $cached['state'] : 'unknown';
	}

	/**
	 * The merchant's account summary from /v1/account (15-minute cache):
	 * bank account on file and live-onboarding state.
	 *
	 * @return array{bank:?array, onboarding_completed:?bool}|null  null when not connected.
	 */
	public static function account_summary() {
		if ( ! Handypay_Settings::active_api_key() ) {
			return null;
		}
		$cached = get_transient( self::ACCOUNT_TRANSIENT );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		if ( get_transient( self::ACCOUNT_TRANSIENT . '_wait' ) ) {
			return null;
		}
		$client  = new Handypay_Api_Client();
		$account = $client->get_account();
		if ( is_wp_error( $account ) || ! is_array( $account ) ) {
			$data = is_wp_error( $account ) ? $account->get_error_data() : null;
			// Do not make every page wait for an answer, but remember what it was.
			set_transient(
				self::ACCOUNT_TRANSIENT . '_wait',
				array( 'code' => is_wp_error( $account ) ? $account->get_error_code() : '', 'status' => is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0 ),
				2 * MINUTE_IN_SECONDS
			);
			return null;
		}
		$summary = array(
			'email'                => (string) ( $account['email'] ?? '' ),
			'bank'                 => isset( $account['bankAccount'] ) && is_array( $account['bankAccount'] ) ? $account['bankAccount'] : null,
			'onboarding_completed' => isset( $account['onboardingCompleted'] ) ? (bool) $account['onboardingCompleted'] : null,
			// Null when HandyPay did not say.
			'charges_enabled'      => isset( $account['chargesEnabled'] ) ? (bool) $account['chargesEnabled'] : null,
			'payouts_enabled'      => isset( $account['payoutsEnabled'] ) ? (bool) $account['payoutsEnabled'] : null,
		);
		set_transient( self::ACCOUNT_TRANSIENT, $summary, 15 * MINUTE_IN_SECONDS );
		return $summary;
	}

	/**
	 * Can customers pay on this site right now?
	 *
	 * @param bool $ask False to use only what is remembered, for places that are on every screen.
	 * @return string ready | unfinished | paused | refused | suspended | unreachable | unknown | none (no key)
	 */
	public static function account_state( $ask = true ) {
		if ( '' === (string) Handypay_Settings::active_api_key() ) {
			return 'none';
		}
		$summary = $ask ? self::account_summary() : get_transient( self::ACCOUNT_TRANSIENT );
		if ( Handypay_Api_Client::is_suspended() ) {
			return 'suspended';
		}
		if ( is_array( $summary ) ) {
			if ( Handypay_Settings::is_test_mode() || false !== ( $summary['charges_enabled'] ?? null ) ) {
				return 'ready';
			}
			return ! empty( $summary['onboarding_completed'] ) ? 'paused' : 'unfinished';
		}
		$answer = get_transient( self::ACCOUNT_TRANSIENT . '_wait' );
		return is_array( $answer ) ? self::error_state( $answer['code'], $answer['status'] ) : 'unknown';
	}

	/** The same for an error answer. @param int $status HTTP status, 0 for no answer. */
	public static function error_state( $code, $status ) {
		if ( 'account_setup_incomplete' === $code ) {
			return 'unfinished';
		}
		if ( 'handypay_suspended' === $code ) {
			return 'suspended';
		}
		if ( in_array( (int) $status, array( 401, 403 ), true ) ) {
			return 'refused';
		}
		return 0 === (int) $status ? 'unreachable' : 'unknown';
	}

	/** What a state means and what to do, as plain text. '' when all is well or nothing is known. */
	public static function state_text( $state ) {
		if ( 'refused' === $state && Handypay_Settings::is_test_mode() ) {
			// Connecting brings a live key, so it does not help here.
			return __( 'HandyPay does not accept the test key of this site, so test payments do not work. Create a new test key in the HandyPay portal and paste it in Settings, or go live.', 'handypay-payments' );
		}
		$texts = array(
			'unfinished'  => __( 'This site is linked, but your HandyPay account is not finished, so customers cannot pay yet. Finish it in the HandyPay portal, then press Test connection in Settings. You do not need to connect again.', 'handypay-payments' ),
			'paused'      => __( 'Your HandyPay account cannot take payments right now. The HandyPay portal shows what is needed.', 'handypay-payments' ),
			'refused'     => __( 'HandyPay does not accept the key of this site, so customers cannot pay. Is your HandyPay account new? Then finish its setup in the HandyPay portal first. Otherwise press Connect again in Settings.', 'handypay-payments' ),
			'suspended'   => __( 'HandyPay has suspended this account, so customers cannot pay. Please write to support@tryhandypay.com.', 'handypay-payments' ),
			'unreachable' => __( 'This website could not reach HandyPay, so customers cannot pay right now. Press Test connection in Settings in a few minutes. If it stays like this, ask your hosting company to allow outgoing connections to api.handypay.me.', 'handypay-payments' ),
		);
		return $texts[ $state ] ?? '';
	}

	/** Bookings up to 1.2.2 prints this on its dashboard. */
	public static function render_cards() {
		echo '<p>' . esc_html__( 'Questions? Write to', 'handypay-payments' ) . ' <a href="mailto:' . esc_attr( self::SUPPORT_EMAIL ) . '">' . esc_html( self::SUPPORT_EMAIL ) . '</a> · <a href="' . esc_url( self::STATUS_PAGE_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'System status', 'handypay-payments' ) . '</a></p>';
	}
}
