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

	private $base;
	private $key;

	public function __construct( $base = null, $key = null ) {
		$this->base = rtrim( $base ?: Handypay_Settings::get( 'api_base', HANDYPAY_API_BASE_DEFAULT ), '/' );
		$this->key  = $key ?: Handypay_Settings::get( 'api_key', '' );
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

		return $this->request( 'POST', '/v1/payment-sessions', $body );
	}

	/** GET /v1/payment-sessions/:id */
	public function get_payment_session( $session_id ) {
		return $this->request( 'GET', '/v1/payment-sessions/' . rawurlencode( (string) $session_id ) );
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
	 * POST /v1/refunds — refund a payment in full or in part. The backend
	 * resolves the PaymentIntent / charge from the checkout session, so the
	 * plugin only needs the session id (+ optional amount for a partial refund).
	 *
	 * @param array $args session_id (required), amount_cents? (0/omitted = full), reason?
	 * @return array|WP_Error  { id, status, amount_cents, currency } on success.
	 */
	public function create_refund( array $args ) {
		$body = array(
			'session_id' => (string) ( $args['session_id'] ?? '' ),
		);
		if ( ! empty( $args['amount_cents'] ) ) {
			$body['amount'] = (int) $args['amount_cents'];
		}
		if ( ! empty( $args['reason'] ) ) {
			$body['reason'] = (string) $args['reason'];
		}
		return $this->request( 'POST', '/v1/refunds', $body );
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
	 * Cheap connectivity check — succeeds iff the key is valid and the host is reachable.
	 * TODO: replace with GET /v1/me once the backend exposes it (returns merchant identity).
	 *
	 * @return true|WP_Error  true on success, WP_Error with code/message on failure.
	 */
	public function verify() {
		if ( ! $this->is_configured() ) {
			return new WP_Error( 'handypay_not_configured', __( 'Add an API base URL and API key first.', 'handypay-payments') );
		}
		$resp = $this->request( 'GET', '/v1/products?limit=1' );
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}
		return true;
	}

	// ── Low-level ───────────────────────────────────────────────────────────

	private function request( $method, $path, $body = null ) {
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
		// every POST. If a request times out and we retry, the backend returns
		// the original response instead of creating a duplicate session.
		if ( in_array( strtoupper( $method ), array( 'POST', 'PUT', 'DELETE' ), true ) ) {
			$args['headers']['Idempotency-Key'] = wp_generate_uuid4();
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

		// HandyPay's response envelope: { success: bool, data?: ..., error?: { code, message } }.
		if ( is_array( $decoded ) && array_key_exists( 'success', $decoded ) ) {
			if ( ! empty( $decoded['success'] ) ) {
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
}
