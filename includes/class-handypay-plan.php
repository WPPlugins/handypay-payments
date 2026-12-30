<?php
/**
 * HandyPay plans: what they cost, what they charge per payment, and the plan
 * state other plugins may read.
 *
 * The API does not tell a site which plan its merchant is on, so the state kept
 * here only knows what pro-subscription events once said. Never show it as a
 * fact: the merchant's plan is in the HandyPay portal.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Plan {

	const OPTION = 'handypay_plan';

	/** @return array { status: 'free'|'pro'|'past_due', updated_at: int, subscription_id?: string, plan_interval?: string } */
	public static function state() {
		$raw = get_option( self::OPTION, array() );
		$defaults = array(
			'status'         => 'free',
			'updated_at'     => 0,
			'subscription_id' => '',
			'plan_interval'  => '',
		);
		return is_array( $raw ) ? array_merge( $defaults, $raw ) : $defaults;
	}

	public static function update_state( array $partial ) {
		$state = array_merge( self::state(), $partial, array( 'updated_at' => time() ) );
		update_option( self::OPTION, $state );
	}

	/** True if the merchant has Pro features unlocked (active subscription). */
	public static function is_pro() {
		$state = self::state();
		return 'pro' === $state['status'];
	}

	public static function status() {
		return self::state()['status'];
	}

	/**
	 * Handle a webhook event that affects the plan. Called from Handypay_Webhook.
	 * Covers both the legacy pro-subscription.* names and the compact
	 * subscription.* events the backend's subscription pipeline actually emits
	 * (payload: { subscriptionId, status, ... } — subscription-webhooks.ts).
	 */
	public static function handle_webhook( $type, array $data ) {
		// Only pro-subscription.* events describe THIS merchant's plan. The
		// plain subscription.* names are the merchant's customers subscribing
		// to the merchant (HandyPay for WooCommerce) and are ignored here.
		if ( 0 !== strpos( (string) $type, 'pro-subscription.' ) ) {
			return;
		}
		switch ( $type ) {
			case 'pro-subscription.activated':
			case 'pro-subscription.renewed':
				self::update_state(
					array(
						'status'         => 'pro',
						'subscription_id' => (string) ( $data['subscriptionId'] ?? $data['subscription_id'] ?? $data['id'] ?? '' ),
						'plan_interval'  => (string) ( $data['plan_interval'] ?? '' ),
					)
				);
				break;

			case 'pro-subscription.cancelled':
			case 'pro-subscription.ended':
				self::update_state( array( 'status' => 'free' ) );
				break;

			case 'pro-subscription.past_due':
				self::update_state( array( 'status' => 'past_due' ) );
				break;
		}
	}

	/** URL to send the merchant to in order to upgrade. */
	public static function upgrade_url() {
		return 'https://merchant.handypay.me/dashboard/upgrade?source=wp-plugin';
	}
	public static function manage_url() {
		return 'https://merchant.handypay.me/dashboard/settings/billing?source=wp-plugin';
	}

	// ─── Fee rates ──────────────────────────────────────────────────────────
	// Filterable so the HandyPay team can change them in one place without a
	// plugin redeploy. Defaults are HandyPay's public rates; flat_cents are US
	// cents, which HandyPay converts into the currency of the payment.

	public static function free_fee_rate() {
		return apply_filters(
			'handypay_free_fee_rate',
			array(
				'pct'        => defined( 'HANDYPAY_FREE_PCT' )  ? (float) HANDYPAY_FREE_PCT  : 4.9,
				'flat_cents' => defined( 'HANDYPAY_FREE_FLAT' ) ? (int) HANDYPAY_FREE_FLAT : 40,
			)
		);
	}

	public static function pro_fee_rate() {
		return apply_filters(
			'handypay_pro_fee_rate',
			array(
				'pct'        => defined( 'HANDYPAY_PRO_PCT' )  ? (float) HANDYPAY_PRO_PCT  : 4.2,
				'flat_cents' => defined( 'HANDYPAY_PRO_FLAT' ) ? (int) HANDYPAY_PRO_FLAT : 40,
			)
		);
	}

	/** "4.9% + US$0.40". */
	public static function format_rate( array $rate ) {
		return sprintf( '%s%% + US$%s', rtrim( rtrim( number_format( $rate['pct'], 2 ), '0' ), '.' ), number_format( $rate['flat_cents'] / 100, 2 ) );
	}

	/**
	 * About how much HandyPay charges for a number of payments in one currency.
	 * The fixed part is in US cents and its exchange rate is not known here, so
	 * it is only added to US dollar sales.
	 */
	public static function estimate_cents( $taken_cents, $count, $currency, array $rate ) {
		return (int) round( $taken_cents * $rate['pct'] / 100 ) + ( 'USD' === $currency ? $count * (int) $rate['flat_cents'] : 0 );
	}

	/** The plans on sale, in US dollar cents. Same as the portal's plans page. */
	public static function plans() {
		return array(
			'free'  => array(
				'name'    => __( 'Free', 'handypay-payments' ),
				'monthly' => 0,
				'yearly'  => 0,
				'rate'    => self::free_fee_rate(),
				'gives'   => array( __( 'Payment buttons, links and QR codes without a limit', 'handypay-payments' ), __( 'Customers, reports and exports', 'handypay-payments' ), __( 'Receipts by email', 'handypay-payments' ) ),
			),
			'brand' => array(
				'name'    => __( 'Brand', 'handypay-payments' ),
				'monthly' => 599,
				'yearly'  => 5900,
				'rate'    => self::free_fee_rate(),
				'gives'   => array( __( 'Everything in Free', 'handypay-payments' ), __( 'Your logo, colour and name on checkout, invoices and emails', 'handypay-payments' ) ),
			),
			'pro'   => array(
				'name'    => __( 'Pro', 'handypay-payments' ),
				'monthly' => 1499,
				'yearly'  => 14900,
				'rate'    => self::pro_fee_rate(),
				'gives'   => array( __( 'Everything in Brand', 'handypay-payments' ), __( 'Lower fee on every payment', 'handypay-payments' ), __( 'Advanced analytics, team members and activity history', 'handypay-payments' ), __( 'Answers from support within 24 hours', 'handypay-payments' ) ),
			),
		);
	}
}
