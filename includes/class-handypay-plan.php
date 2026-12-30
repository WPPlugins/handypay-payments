<?php
/**
 * Plan / subscription state for this merchant on this WordPress site.
 *
 * Source of truth lives in the HandyPay backend (Stripe subscription on the
 * merchant's account). This class:
 *   - Caches the latest known plan in an option for fast reads
 *   - Updates the cache when subscription webhooks arrive
 *   - Provides is_pro() / status() helpers used to gate features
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

	/**
	 * Refresh the cached plan from GET /v1/account.
	 *
	 * The backend team is adding a `plan` object to the account response
	 * ({ status: free|pro|past_due, subscription_id?, interval? }); until it
	 * ships, the call still succeeds and we simply keep the cached state, so
	 * this is safe to expose behind a "Refresh status" button today.
	 *
	 * @return array|WP_Error  The (possibly updated) plan state.
	 */
	public static function refresh_from_api() {
		if ( ! class_exists( 'Handypay_Api_Client' ) ) {
			require_once HANDYPAY_PLUGIN_DIR . 'includes/class-handypay-api-client.php';
		}
		$client = new Handypay_Api_Client();
		if ( ! $client->is_configured() ) {
			return new WP_Error( 'handypay_not_configured', __( 'Connect HandyPay first.', 'handypay-payments') );
		}

		$account = $client->get_account();
		if ( is_wp_error( $account ) ) {
			return $account;
		}

		if ( isset( $account['plan'] ) && is_array( $account['plan'] ) ) {
			$status = (string) ( $account['plan']['status'] ?? '' );
			if ( in_array( $status, array( 'free', 'pro', 'past_due' ), true ) ) {
				self::update_state(
					array(
						'status'          => $status,
						'subscription_id' => (string) ( $account['plan']['subscription_id'] ?? '' ),
						'plan_interval'   => (string) ( $account['plan']['interval'] ?? '' ),
					)
				);
			}
		}

		return self::state();
	}

	/** URL to send the merchant to in order to upgrade. */
	public static function upgrade_url() {
		return 'https://merchant.handypay.me/dashboard/upgrade?source=wp-plugin';
	}
	public static function manage_url() {
		return 'https://merchant.handypay.me/dashboard/settings?source=wp-plugin&tab=billing';
	}

	// ─── Fee rates ──────────────────────────────────────────────────────────
	// Filterable so the HandyPay team can change them in one place without a
	// plugin redeploy. Defaults match common platform rates; update with real
	// HandyPay rates via wp-config: define('HANDYPAY_FREE_PCT', 2.9); etc.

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

	/** Format a rate array as a human string. */
	public static function format_rate( array $rate ) {
		return sprintf( '%s%% + %d¢', rtrim( rtrim( number_format( $rate['pct'], 2 ), '0' ), '.' ), (int) $rate['flat_cents'] );
	}

	/** Compute fees on a transaction given a rate. Returns cents. */
	public static function fee_cents_for( $amount_cents, array $rate ) {
		return (int) round( ( $amount_cents * $rate['pct'] ) / 100 ) + (int) $rate['flat_cents'];
	}

	/**
	 * Aggregate revenue + fees over the last N days from the local payments table.
	 * Returns: { volume_cents, count, fees_free_cents, fees_pro_cents, savings_cents, avg_fee_cents }
	 */
	public static function usage_summary( $days = 30 ) {
		if ( ! class_exists( 'Handypay_Db' ) ) {
			return null;
		}
		global $wpdb;
		$table = Handypay_Db::table_name();
		$since = gmdate( 'Y-m-d H:i:s', time() - ( (int) $days * DAY_IN_SECONDS ) );

		// {$table} is derived from $wpdb->prefix (not user input); the value param is prepared. Real-time usage read — caching N/A.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT amount_cents, currency, livemode FROM {$table} WHERE status = 'paid' AND created_at >= %s",
				$since
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$free = self::free_fee_rate();
		$pro  = self::pro_fee_rate();

		$volume     = 0;
		$count      = 0;
		$fees_free  = 0;
		$fees_pro   = 0;
		$real_usd   = true;
		foreach ( $rows as $r ) {
			$amt = (int) $r['amount_cents'];
			$real_usd   = $real_usd && 'USD' === $r['currency'] && (int) $r['livemode'];
			$volume    += $amt;
			$count     += 1;
			$fees_free += self::fee_cents_for( $amt, $free );
			$fees_pro  += self::fee_cents_for( $amt, $pro );
		}

		return array(
			'volume_cents'    => $volume,
			'count'           => $count,
			'fees_free_cents' => $fees_free,
			'fees_pro_cents'  => $fees_pro,
			// Compared with a price in US dollars, so only real US dollar sales count.
			'savings_cents'   => $real_usd ? max( 0, $fees_free - $fees_pro ) : 0,
			'avg_fee_cents'   => $count > 0 ? (int) round( $fees_free / $count ) : 0,
		);
	}
}
