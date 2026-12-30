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

	/**
	 * Limits for a payment whose customer also pays HandyPay's fee. HandyPay
	 * charges ( price + fixed fee ) / ( 1 - rate ), with a rate of at most 5.9% and
	 * US$0.40 in the payment's currency. The rate and the fixed fee here are about
	 * twice that, so a changed fee or exchange rate never leaves a paid payment
	 * unconfirmed.
	 */
	const FEE_RATE_LIMIT  = 0.1;
	const FIXED_FEE_LIMIT = array( 'USD' => 80, 'CAD' => 110, 'JMD' => 13000, 'TTD' => 550, 'XCD' => 220, 'BSD' => 80, 'DOP' => 5000, 'GYD' => 17000, 'ZAR' => 1500, 'EUR' => 80, 'GBP' => 80, 'AUD' => 125, 'BBD' => 160 );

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
		$saved      = true;
		$session_id = self::pluck_session_id( $type, $data );
		if ( 0 === strpos( $type, 'charge.' ) ) {
			$saved = self::money_back( $type, $data, $livemode );
		} elseif ( $session_id ) {
			$status = self::map_event_to_status( $type );
			// Delayed-notification methods (bank debits etc.): the session
			// completes before money moves. The row stays pending until the
			// async_payment_succeeded / async_payment_failed event settles it.
			if ( 'checkout.session.completed' === $type && 'unpaid' === (string) ( $data['payment_status'] ?? '' ) ) {
				$status = 'pending';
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
				$extra = $row ? self::found_out( $data, $row ) : array();
				$meta  = $row ? self::row_meta( $row ) : array();
				if ( 'paid' === $status && ! empty( $meta['pass_fees'] ) ) {
					// The row keeps the price, which is what the merchant receives.
					$extra['metadata'] = wp_json_encode( array( 'customer_paid_cents' => (int) $data['amount_total'] ) + $meta );
				}
				// Reports can come late or twice. A payment only moves forward: one that
				// was refunded or disputed since is not simply "paid" again.
				$from = 'paid' === $status ? array( 'pending', 'failed', 'expired' ) : array( 'pending', 'failed' );
				if ( $row && ! in_array( $row['status'], $from, true ) ) {
					$status = $row['status'];
				}
				$newly_paid = 'paid' === $status && $row && 'paid' !== $row['status'];
				$saved = false !== Handypay_Db::update_status_by_session( $session_id, $status, $extra );
				if ( ! $saved && isset( $extra['payment_intent'] ) ) {
					// The new column may not be there yet. That somebody paid matters more.
					unset( $extra['payment_intent'] );
					$saved = false !== Handypay_Db::update_status_by_session( $session_id, $status, $extra );
				}
				// If this session belonged to a payment link and just got paid,
				// bump the link's use_count so one-time / capped links retire correctly.
				// Trying a link out with a test card does not use it up.
				if ( $saved && $newly_paid && 1 === $livemode && ! empty( $row['link_id'] ) ) {
					Handypay_Links_Db::increment_use_count( (int) $row['link_id'] );
				}
				if ( $saved && $newly_paid ) {
					self::catch_up( self::id_of( $data['payment_intent'] ?? null ), $livemode );
				}
			}
		}

		if ( ! $saved && ! Handypay_Db::table_missing() ) {
			// Not written down: HandyPay sends it again after an error. Without a table
			// that would not help, and orders and bookings have been dealt with above.
			return new WP_REST_Response( array( 'error' => 'not_saved' ), 500 );
		}

		// Mark the event processed only after the work is done — a fatal above
		// leaves the marker unset, so the backend's retry can complete the job.
		// A week (not a day) so a late replay of a captured delivery is inert.
		set_transient( $dedupe_key, 1, WEEK_IN_SECONDS );

		return new WP_REST_Response( array( 'received' => true ), 200 );
	}

	/**
	 * A refund or dispute, wherever it was started: this site, the portal, the
	 * app or the customer's bank. Payments confirmed before 1.3.0 did not store
	 * their payment id and are not found.
	 *
	 * @return bool False when it could not be saved.
	 */
	private static function money_back( $type, array $data, $livemode ) {
		$pi     = self::id_of( $data['payment_intent'] ?? null );
		$closed = 'handypay_dispute_closed_' . md5( (string) ( $data['id'] ?? '' ) );
		$row    = Handypay_Db::find_by_payment_intent( $pi, $livemode );
		if ( ! $row || ! in_array( $row['status'], array( 'paid', 'refunded', 'disputed', 'dispute_lost' ), true ) ) {
			// Reports can overtake each other. Keep it in case this payment is confirmed here later.
			if ( '' !== $pi ) {
				$early   = self::early( $pi, $livemode );
				$early[] = array( $type, array( 'payment_intent' => $pi ) + array_intersect_key( $data, array_flip( array( 'id', 'status', 'refunded', 'amount_refunded' ) ) ) );
				set_transient( self::early_key( $pi, $livemode ), array_slice( $early, -10 ), WEEK_IN_SECONDS );
			}
			return true;
		}
		$price  = (int) $row['amount_cents'];
		$back   = (int) $row['amount_refunded_cents'];
		$status = $row['status'];
		if ( 'charge.refunded' === $type ) {
			// The event says how much was given back in total. When the customer
			// also paid the fee that can be more than the price.
			$all  = ! empty( $data['refunded'] ) || (int) ( $data['amount_refunded'] ?? 0 ) >= $price;
			$back = $all ? $price : max( $back, (int) ( $data['amount_refunded'] ?? 0 ) );
			if ( $all && 'paid' === $status ) {
				$status = 'refunded';
			}
		} elseif ( 'charge.dispute.created' === $type && 'paid' === $status && ! get_transient( $closed ) ) {
			$status = 'disputed';
		} elseif ( 'charge.dispute.closed' === $type && in_array( $status, array( 'paid', 'disputed' ), true ) ) {
			// The report that it was opened may still be on its way, and must not open it again.
			set_transient( $closed, 1, WEEK_IN_SECONDS );
			$lost   = 'lost' === (string) ( $data['status'] ?? '' );
			$status = $lost ? 'dispute_lost' : ( $back >= $price ? 'refunded' : 'paid' );
			$back   = $lost ? $price : $back;
		}
		if ( $status === $row['status'] && $back === (int) $row['amount_refunded_cents'] ) {
			return true;
		}
		return false !== Handypay_Db::update_status_by_session( $row['session_id'], $status, array( 'amount_refunded_cents' => $back ) );
	}

	private static function early_key( $payment_intent, $livemode ) {
		return 'handypay_early_' . md5( (int) $livemode . $payment_intent );
	}

	/** Refunds and disputes that came before their payment was confirmed. */
	private static function early( $payment_intent, $livemode ) {
		$early = get_transient( self::early_key( $payment_intent, $livemode ) );
		return is_array( $early ) ? $early : array();
	}

	private static function catch_up( $payment_intent, $livemode ) {
		$early = '' === $payment_intent ? array() : self::early( $payment_intent, $livemode );
		foreach ( $early as $report ) {
			self::money_back( $report[0], $report[1], $livemode );
		}
		if ( $early ) {
			delete_transient( self::early_key( $payment_intent, $livemode ) );
		}
	}

	/** What a finished checkout tells us that we did not know: HandyPay's payment id and who paid. */
	private static function found_out( array $data, array $row ) {
		$new = array();
		$pi  = self::id_of( $data['payment_intent'] ?? null );
		if ( '' !== $pi && empty( $row['payment_intent'] ) ) {
			$new['payment_intent'] = $pi;
		}
		$email = sanitize_email( (string) ( $data['customer_details']['email'] ?? ( $data['customer_email'] ?? '' ) ) );
		if ( '' !== $email && empty( $row['customer_email'] ) ) {
			$new['customer_email'] = $email;
		}
		return $new;
	}

	// ── Helpers ─────────────────────────────────────────────────────────────

	/** A string id, or the id of an expanded object. */
	private static function id_of( $value ) {
		return is_array( $value ) ? (string) ( $value['id'] ?? '' ) : (string) $value;
	}

	/**
	 * Does a (signature-valid) event actually describe the local row? Compares
	 * amount, currency, and — when present — the originating site, each only
	 * when the event carries the field. Sessions deliver the raw Stripe object,
	 * so amount_total / currency / metadata.wp_home are all on `$data`.
	 * When the customer also pays the fee, both amount and currency must be there
	 * and the amount may lie between the price and the price with fees.
	 */
	private static function event_matches_row( array $data, array $row ) {
		if ( ! empty( self::row_meta( $row )['pass_fees'] ) ) {
			$paid = isset( $data['amount_total'] ) && is_numeric( $data['amount_total'] ) ? (int) $data['amount_total'] : 0;
			if ( $paid < (int) $row['amount_cents'] || $paid > self::most_with_fees( (int) $row['amount_cents'], (string) $row['currency'] ) || empty( $data['currency'] ) ) {
				return false;
			}
		} elseif ( isset( $data['amount_total'] ) && is_numeric( $data['amount_total'] )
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

	/** What this site stored about a payment when it was started. */
	private static function row_meta( array $row ) {
		$meta = json_decode( (string) ( $row['metadata'] ?? '' ), true );
		return is_array( $meta ) ? $meta : array();
	}

	/** The most a customer can have been charged for a price when they also pay the fee, in cents. */
	private static function most_with_fees( $cents, $currency ) {
		$fixed = self::FIXED_FEE_LIMIT[ strtoupper( $currency ) ] ?? max( self::FIXED_FEE_LIMIT );
		return (int) ceil( ( $cents + $fixed ) / ( 1 - self::FEE_RATE_LIMIT ) );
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
			default:
				return null;
		}
	}
}
