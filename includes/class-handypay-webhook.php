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
		$live_secret = (string) Handypay_Settings::get( 'webhook_secret', '' );
		$test_secret = (string) Handypay_Settings::get( 'test_webhook_secret', '' );
		if ( '' === $live_secret && '' === $test_secret ) {
			return new WP_REST_Response( array( 'error' => 'webhook_not_configured' ), 503 );
		}

		$raw = $request->get_body();
		$sig_header = (string) $request->get_header( 'x_handypay_signature' );

		// Live and test endpoints share this URL but sign with different
		// secrets; which secret verifies tells us which world sent the event.
		$livemode = null;
		if ( '' !== $live_secret && self::verify_signature( $raw, $sig_header, $live_secret ) ) {
			$livemode = 1;
		} elseif ( '' !== $test_secret && self::verify_signature( $raw, $sig_header, $test_secret ) ) {
			$livemode = 0;
		}
		if ( null === $livemode ) {
			return new WP_REST_Response( array( 'error' => 'invalid_signature' ), 401 );
		}

		$event = json_decode( $raw, true );
		if ( ! is_array( $event ) || empty( $event['type'] ) ) {
			return new WP_REST_Response( array( 'error' => 'invalid_payload' ), 400 );
		}

		$type = (string) $event['type'];
		$data = isset( $event['data'] ) && is_array( $event['data'] ) ? $event['data'] : array();

		// Defense-in-depth: dedupe by event ID. The backend always sends one;
		// an event without it can't be deduped, so it isn't processed at all.
		$event_id = isset( $event['id'] ) ? (string) $event['id'] : '';
		if ( '' === $event_id ) {
			return new WP_REST_Response( array( 'error' => 'missing_event_id' ), 400 );
		}
		$dedupe_key = 'handypay_evt_' . md5( $event_id );
		if ( get_transient( $dedupe_key ) ) {
			return new WP_REST_Response( array( 'received' => true, 'dedup' => true ), 200 );
		}

		// Allow other plugins to hook in (the booking plugin will use this).
		// The dynamic suffix is constrained to safe hook characters.
		// Fourth arg: 1 = live event, 0 = test event (derived from the secret).
		do_action( 'handypay_webhook_event', $type, $data, $event, $livemode );
		do_action( 'handypay_webhook_event_' . preg_replace( '/[^a-z0-9._-]/', '', strtolower( $type ) ), $data, $event );

		// Update the Pro plan cache only from this site's own billing events.
		// Merchant-customer subscription events (customer.subscription.*,
		// invoice.*, and the subscription.* aliases) belong to add-ons such as
		// HandyPay for WooCommerce and must never touch the plan status.
		if ( 0 === strpos( (string) $type, 'pro-subscription.' ) ) {
			Handypay_Plan::handle_webhook( $type, $data );
		}

		// Built-in handling: reconcile our payments table.
		$session_id = self::pluck_session_id( $type, $data );
		if ( $session_id ) {
			$status = self::map_event_to_status( $type );
			// Delayed-notification methods (bank debits etc.): the session
			// completes before money moves. Leave the row pending — the
			// async_payment_succeeded / async_payment_failed event settles it.
			if ( 'checkout.session.completed' === $type && 'unpaid' === (string) ( $data['payment_status'] ?? '' ) ) {
				$status = null;
			}
			if ( $status ) {
				$row = Handypay_Db::find_by_session( $session_id );
				// Before honouring a paid flip, check the event against the row
				// recorded at checkout: same amount, same currency, and — when
				// the metadata carries it — the same site. One HandyPay account
				// can serve several WP sites; every site's endpoint receives
				// every event, and each must only act on its own sessions.
				if ( $row && 'paid' === $status && ! self::event_matches_row( $data, $row ) ) {
					set_transient( $dedupe_key, 1, WEEK_IN_SECONDS );
					return new WP_REST_Response( array( 'received' => true, 'skipped' => 'mismatch' ), 200 );
				}
				// A test event must never flip a live row (or vice versa); the
				// worlds share this endpoint but nothing else.
				if ( $row && isset( $row['livemode'] ) && (int) $row['livemode'] !== (int) $livemode ) {
					set_transient( $dedupe_key, 1, WEEK_IN_SECONDS );
					return new WP_REST_Response( array( 'received' => true, 'skipped' => 'mode_mismatch' ), 200 );
				}
				Handypay_Db::update_status_by_session( $session_id, $status );
				// If this session belonged to a payment link and just got paid,
				// bump the link's use_count so one-time / capped links retire correctly.
				// Trying a link out with a test card does not use it up.
				if ( 'paid' === $status && 1 === $livemode && $row && ! empty( $row['link_id'] ) ) {
					Handypay_Links_Db::increment_use_count( (int) $row['link_id'] );
				}
			}
		}

		// Mark the event processed only after the work is done — a fatal above
		// leaves the marker unset, so the backend's retry can complete the job.
		// A week (not a day) so a late replay of a captured delivery is inert.
		set_transient( $dedupe_key, 1, WEEK_IN_SECONDS );

		return new WP_REST_Response( array( 'received' => true ), 200 );
	}

	// ── Helpers ─────────────────────────────────────────────────────────────

	/**
	 * Does a (signature-valid) event actually describe the local row? Compares
	 * amount, currency, and — when present — the originating site, each only
	 * when the event carries the field. Sessions deliver the raw Stripe object,
	 * so amount_total / currency / metadata.wp_home are all on `$data`.
	 */
	private static function event_matches_row( array $data, array $row ) {
		if ( isset( $data['amount_total'] ) && is_numeric( $data['amount_total'] )
			&& (int) $data['amount_total'] !== (int) $row['amount_cents'] ) {
			return false;
		}
		if ( ! empty( $data['currency'] ) && ! empty( $row['currency'] )
			&& strtoupper( (string) $data['currency'] ) !== strtoupper( (string) $row['currency'] ) ) {
			return false;
		}
		$meta = isset( $data['metadata'] ) && is_array( $data['metadata'] ) ? $data['metadata'] : array();
		if ( ! empty( $meta['wp_home'] ) && untrailingslashit( (string) $meta['wp_home'] ) !== untrailingslashit( home_url( '/' ) ) ) {
			return false;
		}
		return true;
	}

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
		// The backend delivers the raw Stripe object as `data`; for
		// checkout.session.* events that object IS the session, so its own id
		// (cs_…) is the session id.
		if ( ! empty( $data['id'] ) && 0 === strpos( $type, 'checkout.session.' ) ) {
			return (string) $data['id'];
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
			case 'checkout.session.async_payment_succeeded':
			case 'payment_intent.succeeded':
				return 'paid';
			case 'payment-session.expired':
			case 'checkout.session.expired':
				return 'expired';
			case 'payment-session.failed':
			case 'checkout.session.async_payment_failed':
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
