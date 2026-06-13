<?php
/**
 * REST endpoint that receives HandyPay webhook events.
 * Route: POST /wp-json/handypay/v1/webhook
 *
 * Signature scheme matches the backend's webhook-delivery.ts:
 *   HMAC-SHA256( raw_body, endpoint_secret ) → hex, sent as "X-HandyPay-Signature: sha256=<hex>"
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Webhook {

	const NAMESPACE = 'handypay/v1';
	const ROUTE     = '/webhook';

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
	}

	public function register_route() {
		register_rest_route(
			self::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => '__return_true', // auth is via signature header
			)
		);
	}

	public function handle( WP_REST_Request $request ) {
		$secret = (string) Handypay_Settings::get( 'webhook_secret', '' );
		if ( '' === $secret ) {
			return new WP_REST_Response( array( 'error' => 'webhook_not_configured' ), 503 );
		}

		$raw = $request->get_body();
		$sig_header = (string) $request->get_header( 'x_handypay_signature' );

		if ( ! self::verify_signature( $raw, $sig_header, $secret ) ) {
			return new WP_REST_Response( array( 'error' => 'invalid_signature' ), 401 );
		}

		$event = json_decode( $raw, true );
		if ( ! is_array( $event ) || empty( $event['type'] ) ) {
			return new WP_REST_Response( array( 'error' => 'invalid_payload' ), 400 );
		}

		$type = (string) $event['type'];
		$data = isset( $event['data'] ) && is_array( $event['data'] ) ? $event['data'] : array();

		// Defense-in-depth: dedupe by event ID via transient cache.
		// (The backend should already dedupe, but a retry storm shouldn't
		// double-increment use_count or fire 'paid' actions twice.)
		$event_id = isset( $event['id'] ) ? (string) $event['id'] : '';
		if ( '' !== $event_id ) {
			$key = 'handypay_evt_' . md5( $event_id );
			if ( get_transient( $key ) ) {
				return new WP_REST_Response( array( 'received' => true, 'dedup' => true ), 200 );
			}
			set_transient( $key, 1, DAY_IN_SECONDS );
		}

		// Allow other plugins to hook in (the booking plugin will use this).
		do_action( 'handypay_webhook_event', $type, $data, $event );
		do_action( 'handypay_webhook_event_' . $type, $data, $event );

		// Update plan cache when subscription events arrive.
		if ( 0 === strpos( (string) $type, 'pro-subscription.' ) || 0 === strpos( (string) $type, 'subscription.' ) ) {
			Handypay_Plan::handle_webhook( $type, $data );
		}

		// Built-in handling: reconcile our payments table.
		$session_id = self::pluck_session_id( $type, $data );
		if ( $session_id ) {
			$status = self::map_event_to_status( $type );
			if ( $status ) {
				Handypay_Db::update_status_by_session( $session_id, $status );
				// If this session belonged to a payment link and just got paid,
				// bump the link's use_count so one-time / capped links retire correctly.
				if ( 'paid' === $status ) {
					$row = Handypay_Db::find_by_session( $session_id );
					if ( $row && ! empty( $row['link_id'] ) ) {
						Handypay_Links_Db::increment_use_count( (int) $row['link_id'] );
					}
				}
			}
		}

		return new WP_REST_Response( array( 'received' => true ), 200 );
	}

	// ── Helpers ─────────────────────────────────────────────────────────────

	/**
	 * Constant-time signature verification. Accepts either "sha256=<hex>" or bare "<hex>".
	 */
	public static function verify_signature( $raw_body, $header_value, $secret ) {
		if ( ! is_string( $header_value ) || '' === $header_value ) {
			return false;
		}
		$provided = $header_value;
		if ( stripos( $header_value, 'sha256=' ) === 0 ) {
			$provided = substr( $header_value, 7 );
		}
		$expected = hash_hmac( 'sha256', (string) $raw_body, (string) $secret );
		return is_string( $provided ) && hash_equals( $expected, $provided );
	}

	private static function pluck_session_id( $type, array $data ) {
		// Try a few common shapes; HandyPay's payment events typically include the session id.
		if ( ! empty( $data['session_id'] ) ) {
			return (string) $data['session_id'];
		}
		if ( ! empty( $data['id'] ) && false !== strpos( $type, 'payment-session' ) ) {
			return (string) $data['id'];
		}
		if ( isset( $data['object'] ) && is_array( $data['object'] ) ) {
			if ( ! empty( $data['object']['id'] ) ) {
				return (string) $data['object']['id'];
			}
		}
		return null;
	}

	private static function map_event_to_status( $type ) {
		switch ( $type ) {
			case 'payment-session.completed':
			case 'checkout.session.completed':
			case 'payment_intent.succeeded':
				return 'paid';
			case 'payment-session.expired':
			case 'checkout.session.expired':
				return 'expired';
			case 'payment-session.failed':
			case 'payment_intent.payment_failed':
				return 'failed';
			case 'charge.refunded':
			case 'payment_intent.refunded':
				return 'refunded';
			case 'charge.dispute.created':
				return 'disputed';
			default:
				return null;
		}
	}
}
