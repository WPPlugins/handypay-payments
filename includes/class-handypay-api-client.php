<?php
/**
 * Thin REST client for api.handypay.me.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Api_Client {

	/**
	 * Option that caches whether the merchant account is suspended (banned).
	 * Set true when any API call returns the suspended gate (HTTP 403 +
	 * error code "account_suspended"); set false on a successful verify().
	 * Cached so the admin can reflect the state without an extra request per page.
	 */
	const SUSPENDED_OPTION = 'handypay_account_suspended';

	private $base;
	private $key;

	public function __construct( $base = null, $key = null ) {
		$this->base = rtrim( $base ?: Handypay_Settings::get( 'api_base', HANDYPAY_API_BASE_DEFAULT ), '/' );
		// The mode toggle decides which world every call operates in.
		$this->key  = $key ?: Handypay_Settings::active_api_key();
	}

	/** Cached: true when the backend has reported this account as suspended. */
	public static function is_suspended() {
		return (bool) get_option( self::SUSPENDED_OPTION, false );
	}

	/** Update the cached suspended flag (only writes when the value changes). */
	private static function set_suspended( $suspended ) {
		$suspended = (bool) $suspended;
		if ( self::is_suspended() === $suspended ) {
			return;
		}
		update_option( self::SUSPENDED_OPTION, $suspended ? 1 : 0, false );
	}

	/** Whether the client is configured enough to attempt a call. */
	public function is_configured() {
		return ! empty( $this->base ) && ! empty( $this->key );
	}

	/**
	 * POST /v1/payment-sessions
	 *
	 * @param array $args  See README for shape; minimally: amount, currency, name, success_url, cancel_url.
	 * @return array|WP_Error  Decoded body on success.
	 */
	public function create_payment_session( array $args ) {
		$line_items = array(
			array(
				'amount'   => (int) $args['amount_cents'],
				'currency' => strtoupper( (string) $args['currency'] ),
				'name'     => (string) $args['name'],
				'quantity' => max( 1, (int) ( $args['quantity'] ?? 1 ) ),
			),
		);

		$body = array(
			'line_items'  => $line_items,
			'success_url' => $args['success_url'],
			'cancel_url'  => $args['cancel_url'],
			'metadata'    => $args['metadata'] ?? array(),
		);

		if ( ! empty( $args['customer_email'] ) ) {
			$body['customer_email'] = (string) $args['customer_email'];
		}
		// HandyPay adds its fee as a line of its own, so the customer pays more
		// than amount_cents and the merchant receives all of it.
		if ( ! empty( $args['pass_fees_to_customer'] ) ) {
			$body['pass_fees_to_customer'] = true;
		}

		return $this->request( 'POST', '/v1/payment-sessions', $body );
	}

	/** GET /v1/payment-sessions/:id */
	public function get_payment_session( $session_id ) {
		return $this->request( 'GET', '/v1/payment-sessions/' . rawurlencode( (string) $session_id ) );
	}

	/**
	 * POST /v1/subscription-sessions — hosted Checkout in subscription mode.
	 * Recurring billing then runs entirely on HandyPay's rails (renewal
	 * invoices, receipts, dunning, customer cancel links).
	 *
	 * @param array $args amount_cents, currency, interval (day|week|month|year),
	 *                    interval_count?, name, quantity?, customer_email?,
	 *                    success_url, cancel_url, metadata?
	 * @return array|WP_Error  Decoded body on success ({ id, url, ... }).
	 */
	public function create_subscription_session( array $args ) {
		$body = array(
			'amount_cents'   => (int) $args['amount_cents'],
			'currency'       => strtoupper( (string) $args['currency'] ),
			'interval'       => (string) $args['interval'],
			'interval_count' => max( 1, (int) ( $args['interval_count'] ?? 1 ) ),
			'name'           => (string) $args['name'],
			'quantity'       => max( 1, (int) ( $args['quantity'] ?? 1 ) ),
			'success_url'    => $args['success_url'],
			'cancel_url'     => $args['cancel_url'],
			'metadata'       => $args['metadata'] ?? array(),
		);

		if ( ! empty( $args['customer_id'] ) ) {
			$body['customer_id'] = (string) $args['customer_id'];
		} elseif ( ! empty( $args['customer_email'] ) ) {
			$body['customer_email'] = (string) $args['customer_email'];
		}
		if ( isset( $args['trial_period_days'] ) && (int) $args['trial_period_days'] > 0 ) {
			$body['trial_period_days'] = (int) $args['trial_period_days'];
		}
		// One-time charges billed on the first invoice only (sign-up fee,
		// shipping charged once). Each: name, amount_cents, optional quantity.
		if ( ! empty( $args['setup_items'] ) && is_array( $args['setup_items'] ) ) {
			$body['setup_items'] = array_values( $args['setup_items'] );
		}

		return $this->request( 'POST', '/v1/subscription-sessions', $body );
	}

	/**
	 * GET /v1/subscriptions/{id} — one subscription, any status.
	 */
	public function get_subscription( $subscription_id ) {
		return $this->request( 'GET', '/v1/subscriptions/' . rawurlencode( (string) $subscription_id ) );
	}

	/**
	 * GET /v1/subscriptions — list. Args: status (active|past_due|canceled|
	 * trialing|unpaid|all), customer (cus_…), limit, starting_after,
	 * page (the next_page mark of the answer before).
	 */
	public function list_subscriptions( array $args = array() ) {
		$query = array();
		foreach ( array( 'status', 'customer', 'limit', 'starting_after', 'page' ) as $key ) {
			if ( isset( $args[ $key ] ) && '' !== (string) $args[ $key ] ) {
				$query[ $key ] = (string) $args[ $key ];
			}
		}
		$path = '/v1/subscriptions' . ( $query ? '?' . http_build_query( $query ) : '' );
		return $this->request( 'GET', $path );
	}

	/** GET /v1/customers: id, name and email, newest first. Args: limit, starting_after (cus_...). */
	public function list_customers( array $args = array() ) {
		return $this->request( 'GET', '/v1/customers?' . http_build_query( array_filter( $args ) ) );
	}

	/** GET /v1/subscription-products: the account's plans, newest first. Args: limit, starting_after (price_...). */
	public function list_subscription_products( array $args = array() ) {
		return $this->request( 'GET', '/v1/subscription-products?' . http_build_query( array_filter( $args ) ) );
	}

	/**
	 * POST /v1/subscriptions/{id}/cancel — at period end by default; pass
	 * false to end the subscription immediately.
	 */
	public function cancel_subscription( $subscription_id, $at_period_end = true ) {
		return $this->request(
			'POST',
			'/v1/subscriptions/' . rawurlencode( (string) $subscription_id ) . '/cancel',
			array( 'at_period_end' => (bool) $at_period_end )
		);
	}

	/** POST /v1/subscriptions/{id}/resume — undo a scheduled cancellation. */
	public function resume_subscription( $subscription_id ) {
		return $this->request( 'POST', '/v1/subscriptions/' . rawurlencode( (string) $subscription_id ) . '/resume', array() );
	}

	/**
	 * POST /v1/subscriptions/{id}/portal-session — a signed "manage my
	 * subscription" URL (update card, cancel) for the subscription's customer.
	 * Returns array{ url: string }.
	 */
	public function create_subscription_portal_session( $subscription_id, $return_url = '' ) {
		$body = array();
		if ( $return_url ) {
			$body['return_url'] = (string) $return_url;
		}
		return $this->request( 'POST', '/v1/subscriptions/' . rawurlencode( (string) $subscription_id ) . '/portal-session', $body );
	}

	/**
	 * POST /v1/payment-intents — create a PaymentIntent on the merchant's
	 * connected account for embedded (Stripe Elements) checkout. Returns
	 * { client_secret, publishable_key, stripe_account, payment_intent_id }.
	 *
	 * @param array $args amount_cents, currency, description?, customer_email?, metadata?
	 * @return array|WP_Error
	 */
	public function create_payment_intent( array $args ) {
		$body = array(
			'amount'         => (int) $args['amount_cents'],
			'currency'       => strtoupper( (string) $args['currency'] ),
			'description'    => (string) ( $args['description'] ?? '' ),
			'customer_email' => (string) ( $args['customer_email'] ?? '' ),
			'metadata'       => $args['metadata'] ?? array(),
		);
		return $this->request( 'POST', '/v1/payment-intents', $body );
	}

	/**
	 * POST /v1/webhook-endpoints — register this site's webhook + get its
	 * signing secret. Called right after the connect flow hands us a key, so the
	 * merchant never has to copy a webhook secret by hand.
	 *
	 * @return array|WP_Error  Decoded record on success (includes `secret`).
	 */
	public function register_webhook( $url, array $events ) {
		return $this->request(
			'POST',
			'/v1/webhook-endpoints',
			array(
				'url'    => (string) $url,
				'events' => array_values( $events ),
			)
		);
	}

	/**
	 * GET /v1/webhook-endpoints — this account's registered endpoints.
	 * Note: `secret` is only returned at registration, never here.
	 *
	 * @return array|WP_Error
	 */
	public function list_webhook_endpoints() {
		return $this->request( 'GET', '/v1/webhook-endpoints' );
	}

	/**
	 * DELETE /v1/webhook-endpoints/{id} — deactivate an endpoint.
	 *
	 * @return array|WP_Error
	 */
	public function delete_webhook_endpoint( $id ) {
		return $this->request( 'DELETE', '/v1/webhook-endpoints/' . rawurlencode( (string) $id ) );
	}

	/**
	 * POST /v1/webhook-endpoints/{id}/rotate-secret: a new signing secret for an
	 * active endpoint, for when this site does not hold the current one.
	 *
	 * @return array|WP_Error  The record including `secret`.
	 */
	public function rotate_webhook_secret( $id ) {
		return $this->request( 'POST', '/v1/webhook-endpoints/' . rawurlencode( (string) $id ) . '/rotate-secret', array() );
	}

	/**
	 * POST /v1/refunds — refund a payment in full or in part. The backend
	 * resolves the PaymentIntent / charge from the checkout session, so the
	 * plugin only needs the session id (+ optional amount for a partial refund).
	 *
	 * @param array $args session_id (required), amount_cents? (0/omitted = full), reason?
	 * @return array|WP_Error  { id, status, amount_cents, currency } on success.
	 */
	public function create_refund( array $args ) {
		$body = array();
		if ( ! empty( $args['session_id'] ) ) {
			$body['session_id'] = (string) $args['session_id'];
		}
		// Renewal charges have no checkout session; refund by PaymentIntent.
		if ( ! empty( $args['payment_intent_id'] ) ) {
			$body['payment_intent'] = (string) $args['payment_intent_id'];
		}
		if ( ! empty( $args['amount_cents'] ) ) {
			$body['amount'] = (int) $args['amount_cents'];
		}
		if ( ! empty( $args['reason'] ) ) {
			$body['reason'] = (string) $args['reason'];
		}
		// Caller-supplied key (derived from session+amount+prior state) makes
		// duplicate submits replay the same refund instead of creating a new one.
		$idempotency_key = ! empty( $args['idempotency_key'] ) ? (string) $args['idempotency_key'] : null;
		return $this->request( 'POST', '/v1/refunds', $body, $idempotency_key );
	}

	/**
	 * GET /v1/disputes — list disputes (chargebacks) for the connected account.
	 *
	 * @return array|WP_Error  { data: [ { id, status, reason, amount_cents, currency, evidence_due_by, session_id, ... } ] }
	 */
	public function list_disputes( $limit = 50 ) {
		return $this->request( 'GET', '/v1/disputes?limit=' . (int) $limit );
	}

	/**
	 * GET /v1/disputes/{id} — a single dispute with evidence + deadline details.
	 *
	 * @return array|WP_Error
	 */
	public function get_dispute( $id ) {
		return $this->request( 'GET', '/v1/disputes/' . rawurlencode( (string) $id ) );
	}

	/**
	 * POST /v1/disputes/{id}/evidence — submit evidence to contest a dispute.
	 *
	 * @param string $id      Dispute id.
	 * @param array  $evidence Stripe evidence fields (product_description, customer_communication,
	 *                         receipt, shipping_documentation, uncategorized_text, etc.).
	 * @param bool   $submit  When true, finalises/submits to the bank; false saves a draft.
	 * @return array|WP_Error
	 */
	public function submit_dispute_evidence( $id, array $evidence, $submit = true ) {
		return $this->request(
			'POST',
			'/v1/disputes/' . rawurlencode( (string) $id ) . '/evidence',
			array(
				'evidence' => $evidence,
				'submit'   => (bool) $submit,
			)
		);
	}

	/**
	 * GET /v1/account — the connected account's state: payoutsEnabled,
	 * chargesEnabled, detailsSubmitted, bankAccount, and (when the backend
	 * exposes it) the merchant's HandyPay plan.
	 *
	 * @return array|WP_Error
	 */
	public function get_account() {
		return $this->request( 'GET', '/v1/account' );
	}

	/**
	 * Cheap connectivity check — succeeds iff the key is valid and the host is reachable.
	 *
	 * @return true|WP_Error  true on success, WP_Error with code/message on failure.
	 */
	public function verify() {
		if ( ! $this->is_configured() ) {
			return new WP_Error( 'handypay_not_configured', __( 'Add an API base URL and API key first.', 'handypay-payments') );
		}
		$resp = $this->request( 'GET', '/v1/products?limit=1' );
		if ( is_wp_error( $resp ) ) {
			// request() already refreshes the suspended flag when it sees the
			// suspended gate; a non-suspended failure here doesn't tell us the
			// account is fine, so leave the cached flag untouched in that case.
			return $resp;
		}
		// A clean success means the account is in good standing — clear any
		// stale suspended flag so the admin UI recovers without a page refresh.
		self::set_suspended( false );
		return true;
	}

	// ── Low-level ───────────────────────────────────────────────────────────

	private function request( $method, $path, $body = null, $idempotency_key = null ) {
		if ( ! $this->is_configured() ) {
			return new WP_Error( 'handypay_not_configured', __( 'HandyPay API key or base URL is not configured.', 'handypay-payments') );
		}

		$args = array(
			'method'  => $method,
			'timeout' => 15,
			'headers' => array(
				'Authorization' => 'Bearer ' . $this->key,
				'Accept'        => 'application/json',
				'User-Agent'    => 'HandyPay-WP/' . HANDYPAY_VERSION . '; ' . home_url( '/' ),
			),
		);

		// Idempotency-Key on mutating requests — same pattern Stripe uses on
		// every POST. Callers pass a deterministic key when a duplicate submit
		// must replay the original response (refunds); otherwise a fresh UUID
		// covers transport-level retries.
		if ( in_array( strtoupper( $method ), array( 'POST', 'PUT', 'DELETE' ), true ) ) {
			$args['headers']['Idempotency-Key'] = $idempotency_key ? $idempotency_key : wp_generate_uuid4();
		}

		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$url      = $this->base . $path;
		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( '[HandyPay] HTTP error: ' . $response->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
			return $response;
		}

		$code    = wp_remote_retrieve_response_code( $response );
		$raw     = wp_remote_retrieve_body( $response );
		$decoded = json_decode( $raw, true );

		// Banned-merchant gate: the API-key middleware returns HTTP 403 with the
		// error code "account_suspended". Surface a distinct WP_Error and cache
		// the state so the admin / checkout can react without re-querying.
		$err_code = is_array( $decoded ) && isset( $decoded['error'] ) && is_array( $decoded['error'] ) && isset( $decoded['error']['code'] )
			? (string) $decoded['error']['code']
			: '';
		if ( 403 === (int) $code && 'account_suspended' === $err_code ) {
			self::set_suspended( true );
			return self::suspended_error();
		}

		// HandyPay's response envelope: { success: bool, data?: ..., error?: { code, message } }.
		if ( is_array( $decoded ) && array_key_exists( 'success', $decoded ) ) {
			if ( ! empty( $decoded['success'] ) ) {
				self::set_suspended( false ); // HandyPay refuses everything of a suspended account
				return is_array( $decoded['data'] ) ? $decoded['data'] : $decoded;
			}
			$err = isset( $decoded['error'] ) && is_array( $decoded['error'] ) ? $decoded['error'] : array();
			return new WP_Error(
				isset( $err['code'] ) ? sanitize_key( $err['code'] ) : 'handypay_api_error',
				isset( $err['message'] ) ? (string) $err['message'] : __( 'HandyPay API returned an error.', 'handypay-payments'),
				array( 'status' => $code )
			);
		}

		if ( $code >= 200 && $code < 300 ) {
			return is_array( $decoded ) ? $decoded : array();
		}

		return new WP_Error(
			'handypay_http_' . $code,
			sprintf( /* translators: %d HTTP status */ __( 'HandyPay returned HTTP %d.', 'handypay-payments'), $code ),
			array( 'status' => $code, 'body' => $raw )
		);
	}

	/** The canonical WP_Error returned whenever the account is suspended. */
	private static function suspended_error() {
		return new WP_Error(
			'handypay_suspended',
			__( 'Your HandyPay account has been suspended. Please contact support@tryhandypay.com.', 'handypay-payments' ),
			array( 'status' => 403 )
		);
	}
}
