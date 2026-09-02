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

	const CHANGELOG_FEED_URL  = 'https://tryhandypay.com/api/changelog';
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

	/**
	 * The latest releases from the shared changelog feed (6-hour cache),
	 * in the wp-admin locale (Spanish admins get Spanish entries).
	 *
	 * @return array<array{title:string, date:string}>
	 */
	public static function latest_updates( $limit = 3 ) {
		$locale = 0 === strpos( get_locale(), 'es' ) ? 'es' : 'en';
		$cached = get_transient( self::CHANGELOG_TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['locale'] ) && $cached['locale'] === $locale ) {
			return array_slice( $cached['items'], 0, $limit );
		}
		$resp = wp_remote_get(
			add_query_arg( 'locale', $locale, self::CHANGELOG_FEED_URL ),
			array( 'timeout' => 6 )
		);
		if ( is_wp_error( $resp ) || 200 !== (int) wp_remote_retrieve_response_code( $resp ) ) {
			return array();
		}
		$body  = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
		$items = array();
		foreach ( (array) ( $body['releases'] ?? array() ) as $release ) {
			if ( empty( $release['title'] ) || empty( $release['date'] ) ) {
				continue;
			}
			$items[] = array(
				'title' => (string) $release['title'],
				'date'  => (string) $release['date'],
			);
			if ( count( $items ) >= 6 ) {
				break;
			}
		}
		set_transient(
			self::CHANGELOG_TRANSIENT,
			array(
				'locale' => $locale,
				'items'  => $items,
			),
			6 * HOUR_IN_SECONDS
		);
		return array_slice( $items, 0, $limit );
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
		if ( ! class_exists( 'Handypay_Api_Client' ) ) {
			require_once HANDYPAY_PLUGIN_DIR . 'includes/class-handypay-api-client.php';
		}
		$client  = new Handypay_Api_Client();
		$account = $client->get_account();
		if ( is_wp_error( $account ) || ! is_array( $account ) ) {
			return null;
		}
		$summary = array(
			'bank'                 => isset( $account['bankAccount'] ) && is_array( $account['bankAccount'] ) ? $account['bankAccount'] : null,
			'onboarding_completed' => isset( $account['onboardingCompleted'] ) ? (bool) $account['onboardingCompleted'] : null,
		);
		set_transient( self::ACCOUNT_TRANSIENT, $summary, 15 * MINUTE_IN_SECONDS );
		return $summary;
	}

	/** Render the hub cards (status + updates + support + bank). */
	public static function render_cards() {
		$status  = self::system_status();
		$updates = self::latest_updates();
		$summary = self::account_summary();

		$dot_color = 'ok' === $status['state'] ? '#11ac35' : ( 'degraded' === $status['state'] ? '#f59e0b' : '#9ca3af' );
		$dot_label = 'ok' === $status['state']
			? __( 'All systems operational', 'handypay-payments' )
			: ( 'degraded' === $status['state']
				? __( 'Some systems degraded', 'handypay-payments' )
				: __( 'Status unknown', 'handypay-payments' ) );
		?>
		<section class="hp-section">
			<header class="hp-section__head">
				<h2 class="hp-section__title"><?php esc_html_e( 'HandyPay service', 'handypay-payments' ); ?></h2>
			</header>
			<div class="hp-panel" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:16px;padding:16px;background:#ffffff;border:1px solid #e5e7eb;border-radius:12px;">

				<div>
					<h3 style="margin:0 0 8px;font-size:13px;"><?php esc_html_e( 'System status', 'handypay-payments' ); ?></h3>
					<p style="margin:0 0 6px;display:flex;align-items:center;gap:7px;">
						<span style="width:9px;height:9px;border-radius:50%;background:<?php echo esc_attr( $dot_color ); ?>;display:inline-block;"></span>
						<?php echo esc_html( $dot_label ); ?>
					</p>
					<a class="hp-link" href="<?php echo esc_url( self::STATUS_PAGE_URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View status page', 'handypay-payments' ); ?> <span aria-hidden="true">↗</span></a>
				</div>

				<div>
					<h3 style="margin:0 0 8px;font-size:13px;"><?php esc_html_e( 'Latest updates', 'handypay-payments' ); ?></h3>
					<?php if ( $updates ) : ?>
						<ul style="margin:0 0 6px;padding:0;list-style:none;">
							<?php foreach ( $updates as $update ) : ?>
								<li style="margin:0 0 5px;font-size:12.5px;line-height:1.4;">
									<span class="hp-muted"><?php echo esc_html( date_i18n( 'M j', strtotime( $update['date'] ) ) ); ?></span>
									· <?php echo esc_html( $update['title'] ); ?>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php else : ?>
						<p class="hp-muted" style="margin:0 0 6px;"><?php esc_html_e( 'Updates could not be loaded right now.', 'handypay-payments' ); ?></p>
					<?php endif; ?>
					<a class="hp-link" href="<?php echo esc_url( self::CHANGELOG_PAGE_URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'See all updates', 'handypay-payments' ); ?> <span aria-hidden="true">↗</span></a>
				</div>

				<div>
					<h3 style="margin:0 0 8px;font-size:13px;"><?php esc_html_e( 'Help & support', 'handypay-payments' ); ?></h3>
					<p style="margin:0 0 6px;font-size:12.5px;">
						<a class="hp-link" href="mailto:<?php echo esc_attr( self::SUPPORT_EMAIL ); ?>"><?php echo esc_html( self::SUPPORT_EMAIL ); ?></a>
					</p>
					<p class="hp-muted" style="margin:0;font-size:12px;">
						<?php esc_html_e( 'Or use the Feedback button on any HandyPay screen to reach us with a screenshot attached.', 'handypay-payments' ); ?>
					</p>
				</div>

				<div>
					<h3 style="margin:0 0 8px;font-size:13px;"><?php esc_html_e( 'Bank account', 'handypay-payments' ); ?></h3>
					<?php if ( null === $summary ) : ?>
						<p class="hp-muted" style="margin:0 0 6px;"><?php esc_html_e( 'Connect HandyPay to see your payout account here.', 'handypay-payments' ); ?></p>
					<?php elseif ( $summary['bank'] ) : ?>
						<p style="margin:0 0 6px;font-size:12.5px;">
							<?php echo esc_html( trim( ( $summary['bank']['bankName'] ?? '' ) . ' ····' . ( $summary['bank']['last4'] ?? '' ) ) ); ?>
							<?php if ( ! empty( $summary['bank']['currency'] ) ) : ?>
								<span class="hp-muted">(<?php echo esc_html( $summary['bank']['currency'] ); ?>)</span>
							<?php endif; ?>
						</p>
						<a class="hp-link" href="<?php echo esc_url( self::BANK_SETTINGS_URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Manage bank account', 'handypay-payments' ); ?> <span aria-hidden="true">↗</span></a>
					<?php else : ?>
						<p style="margin:0 0 6px;font-size:12.5px;color:#b45309;">
							<?php esc_html_e( 'No bank account on file yet, so payouts cannot reach you.', 'handypay-payments' ); ?>
						</p>
						<a class="hp-link" href="<?php echo esc_url( self::BANK_SETTINGS_URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Add your bank account', 'handypay-payments' ); ?> <span aria-hidden="true">↗</span></a>
					<?php endif; ?>
				</div>

			</div>
		</section>
		<?php
	}
}
