<?php
/**
 * Admin → HandyPay → Plan.
 * Shows the current plan, fee rates, usage/savings, and an upgrade CTA.
 *
 * Custom payment-page branding (logo, colors, footer) is NOT part of this free
 * plugin — it ships in the separate "HandyPay Pro" add-on distributed from
 * handypay.me. This page only surfaces the merchant's service plan + fees, which
 * are enforced by the HandyPay service (not locked plugin code).
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Admin_Plan {

	const MENU_SLUG = 'handypay-plan';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 16 );
		add_action( 'admin_post_handypay_refresh_plan', array( $this, 'handle_refresh_plan' ) );
	}

	/**
	 * Pull the latest plan state from the API — the merchant clicks this after
	 * subscribing on the HandyPay dashboard so the plugin reflects Pro without
	 * waiting for a webhook.
	 */
	public function handle_refresh_plan() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		check_admin_referer( 'handypay_refresh_plan' );

		$before = Handypay_Plan::status();
		$result = Handypay_Plan::refresh_from_api();

		if ( is_wp_error( $result ) ) {
			add_settings_error( 'handypay_plan', 'handypay_plan_refresh', sprintf( /* translators: %s: error detail */ __( 'Could not refresh the plan: %s', 'handypay-payments' ), $result->get_error_message() ), 'error' );
		} elseif ( Handypay_Plan::status() !== $before ) {
			add_settings_error( 'handypay_plan', 'handypay_plan_refresh', __( 'Plan status updated.', 'handypay-payments' ), 'updated' );
		} else {
			add_settings_error( 'handypay_plan', 'handypay_plan_refresh', __( 'Plan status checked — no change. If you just subscribed, give it a minute and refresh again, or manage billing from the HandyPay dashboard.', 'handypay-payments' ), 'info' );
		}

		set_transient( 'settings_errors', get_settings_errors(), 30 );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&settings-updated=1' ) );
		exit;
	}

	public function register_menu() {
		add_submenu_page(
			Handypay_Settings::PARENT_SLUG,
			__( 'Plan & Billing', 'handypay-payments' ),
			__( 'Plan & Billing', 'handypay-payments' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_page' )
		);
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$is_pro = Handypay_Plan::is_pro();
		$status = Handypay_Plan::status();

		$free_rate = Handypay_Plan::free_fee_rate();
		$pro_rate  = Handypay_Plan::pro_fee_rate();
		$usage     = Handypay_Plan::usage_summary( 30 );
		?>
		<div class="wrap hp-plan-wrap">
			<header class="hp-page-head">
				<h1 class="hp-page-head__title"><?php esc_html_e( 'Plan & Billing', 'handypay-payments' ); ?></h1>
				<?php if ( $is_pro || 'past_due' === $status ) : ?>
					<a class="hp-link" href="<?php echo esc_url( Handypay_Plan::manage_url() ); ?>" target="_blank" rel="noopener">
						<?php esc_html_e( 'Manage billing', 'handypay-payments' ); ?> <span aria-hidden="true">↗</span>
					</a>
				<?php endif; ?>
			</header>

			<?php settings_errors( 'handypay_plan' ); ?>

			<?php if ( 'past_due' === $status ) : ?>
				<div class="notice notice-warning inline"><p>
					<?php esc_html_e( 'Your Pro subscription payment is past due — update your payment method to keep Pro pricing.', 'handypay-payments' ); ?>
					<a href="<?php echo esc_url( Handypay_Plan::manage_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Fix billing →', 'handypay-payments' ); ?></a>
				</p></div>
			<?php endif; ?>

			<!-- Current plan ──────────────────────────────────────────────── -->
			<section class="hp-section">
				<header class="hp-section__head">
					<h2 class="hp-section__title"><?php esc_html_e( 'Current plan', 'handypay-payments' ); ?></h2>
				</header>
				<div class="hp-panel">
					<div class="hp-plan-row">
						<div class="hp-plan-row__name">
							<span class="hp-status-dot hp-status-dot--<?php echo $is_pro ? 'on' : 'off'; ?>" aria-hidden="true"></span>
							<strong><?php echo $is_pro ? esc_html__( 'Pro', 'handypay-payments' ) : esc_html__( 'Free', 'handypay-payments' ); ?></strong>
							<span class="hp-tag-quiet"><?php echo 'past_due' === $status ? esc_html__( 'Past due', 'handypay-payments' ) : esc_html__( 'Active', 'handypay-payments' ); ?></span>
						</div>
						<div class="hp-plan-row__price">
							<?php echo $is_pro ? esc_html__( 'US$14.99/mo', 'handypay-payments' ) : esc_html__( 'US$0/mo', 'handypay-payments' ); ?>
						</div>
					</div>
					<dl class="hp-key-value">
						<dt><?php esc_html_e( 'Transaction fee', 'handypay-payments' ); ?></dt>
						<dd><?php echo esc_html( Handypay_Plan::format_rate( $is_pro ? $pro_rate : $free_rate ) ); ?> <?php esc_html_e( 'per successful charge', 'handypay-payments' ); ?></dd>

						<dt><?php esc_html_e( 'Payment buttons', 'handypay-payments' ); ?></dt>
						<dd><?php esc_html_e( 'Unlimited', 'handypay-payments' ); ?></dd>
					</dl>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="hp-plan-refresh" style="margin-top:12px;display:flex;align-items:center;gap:10px;flex-wrap:wrap">
						<?php wp_nonce_field( 'handypay_refresh_plan' ); ?>
						<input type="hidden" name="action" value="handypay_refresh_plan" />
						<button type="submit" class="button"><?php esc_html_e( 'Refresh status', 'handypay-payments' ); ?></button>
						<span class="hp-muted"><?php esc_html_e( 'Subscribed or changed plans on the HandyPay dashboard? Pull the latest status.', 'handypay-payments' ); ?></span>
					</form>
				</div>
			</section>

			<!-- Usage + savings ──────────────────────────────────────────── -->
			<section class="hp-section">
				<header class="hp-section__head">
					<h2 class="hp-section__title"><?php esc_html_e( 'Last 30 days', 'handypay-payments' ); ?></h2>
				</header>

				<?php if ( $usage && $usage['count'] > 0 ) : ?>
					<div class="hp-panel hp-panel--metric">
						<div class="hp-metric">
							<div class="hp-metric__label"><?php esc_html_e( 'Volume', 'handypay-payments' ); ?></div>
							<div class="hp-metric__value"><?php echo esc_html( self::money( $usage['volume_cents'] ) ); ?></div>
						</div>
						<div class="hp-metric">
							<div class="hp-metric__label"><?php esc_html_e( 'Transactions', 'handypay-payments' ); ?></div>
							<div class="hp-metric__value"><?php echo esc_html( number_format( $usage['count'] ) ); ?></div>
						</div>
						<div class="hp-metric">
							<div class="hp-metric__label"><?php esc_html_e( 'Fees paid', 'handypay-payments' ); ?></div>
							<div class="hp-metric__value"><?php echo esc_html( self::money( $is_pro ? $usage['fees_pro_cents'] : $usage['fees_free_cents'] ) ); ?></div>
						</div>
						<div class="hp-metric">
							<div class="hp-metric__label"><?php esc_html_e( 'Average fee', 'handypay-payments' ); ?></div>
							<div class="hp-metric__value"><?php echo esc_html( self::money( $usage['avg_fee_cents'] ) ); ?></div>
						</div>
					</div>

					<?php if ( ! $is_pro && $usage['savings_cents'] > 0 ) : ?>
						<div class="hp-callout">
							<div class="hp-callout__body">
								<p class="hp-callout__line">
									<?php
									printf(
										/* translators: %s = dollar amount */
										wp_kses_post( __( 'On Pro you would have saved <strong>%s</strong> in fees this month.', 'handypay-payments' ) ),
										esc_html( self::money( $usage['savings_cents'] ) )
									);
									?>
								</p>
								<p class="hp-callout__sub">
									<?php
									printf(
										/* translators: 1: pro rate, 2: free rate */
										esc_html__( 'Pro charges %1$s instead of %2$s per transaction. The US$14.99 plan pays for itself once your monthly fee savings exceed US$14.99.', 'handypay-payments' ),
										esc_html( Handypay_Plan::format_rate( $pro_rate ) ),
										esc_html( Handypay_Plan::format_rate( $free_rate ) )
									);
									?>
								</p>
							</div>
							<a class="hp-btn hp-btn--primary" href="<?php echo esc_url( Handypay_Plan::upgrade_url() ); ?>" target="_blank" rel="noopener">
								<?php esc_html_e( 'Upgrade to Pro', 'handypay-payments' ); ?>
							</a>
						</div>
					<?php endif; ?>
				<?php else : ?>
					<div class="hp-panel hp-panel--empty">
						<p><?php esc_html_e( 'No payments yet.', 'handypay-payments' ); ?></p>
						<p class="hp-muted">
							<?php
							printf(
								/* translators: 1: pro rate, 2: free rate */
								esc_html__( 'Once you start taking payments, you\'ll see your volume, fees, and savings here. Pro charges %1$s instead of %2$s per transaction.', 'handypay-payments' ),
								esc_html( Handypay_Plan::format_rate( $pro_rate ) ),
								esc_html( Handypay_Plan::format_rate( $free_rate ) )
							);
							?>
						</p>
					</div>
				<?php endif; ?>
			</section>

			<!-- Compare plans ─────────────────────────────────────────────── -->
			<?php if ( ! $is_pro ) : ?>
			<section class="hp-section">
				<header class="hp-section__head">
					<h2 class="hp-section__title"><?php esc_html_e( 'Compare plans', 'handypay-payments' ); ?></h2>
					<a class="hp-link" href="https://www.handypay.me/#pricing" target="_blank" rel="noopener">
						<?php esc_html_e( 'Full pricing', 'handypay-payments' ); ?> <span aria-hidden="true">↗</span>
					</a>
				</header>
				<table class="hp-compare">
					<thead>
						<tr>
							<th></th>
							<th><?php esc_html_e( 'Free', 'handypay-payments' ); ?></th>
							<th><?php esc_html_e( 'Pro (US$14.99/mo)', 'handypay-payments' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<tr>
							<th scope="row"><?php esc_html_e( 'Transaction fee', 'handypay-payments' ); ?></th>
							<td><?php echo esc_html( Handypay_Plan::format_rate( $free_rate ) ); ?></td>
							<td class="hp-compare__pro"><?php echo esc_html( Handypay_Plan::format_rate( $pro_rate ) ); ?></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Payment buttons', 'handypay-payments' ); ?></th>
							<td><?php esc_html_e( 'Unlimited', 'handypay-payments' ); ?></td>
							<td class="hp-compare__pro"><?php esc_html_e( 'Unlimited', 'handypay-payments' ); ?></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Custom button fonts', 'handypay-payments' ); ?></th>
							<td><?php esc_html_e( 'Included', 'handypay-payments' ); ?></td>
							<td class="hp-compare__pro"><?php esc_html_e( 'Included', 'handypay-payments' ); ?></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Payment-page branding (Pro add-on)', 'handypay-payments' ); ?></th>
							<td class="hp-compare__no">—</td>
							<td class="hp-compare__pro"><?php echo wp_kses( self::tick(), self::svg_kses() ); ?></td>
						</tr>
					</tbody>
					<tfoot>
						<tr>
							<td></td>
							<td></td>
							<td class="hp-compare__pro">
								<a class="hp-btn hp-btn--primary" href="<?php echo esc_url( Handypay_Plan::upgrade_url() ); ?>" target="_blank" rel="noopener">
									<?php esc_html_e( 'Upgrade', 'handypay-payments' ); ?>
								</a>
							</td>
						</tr>
					</tfoot>
				</table>
				<p class="hp-muted">
					<?php esc_html_e( 'Custom logo, colors, and footer on your payment page are available through the HandyPay Pro add-on (installed separately).', 'handypay-payments' ); ?>
					<?php esc_html_e( 'Only want your own branding? HandyPay Brand is US$5.99/mo and keeps the Free transaction fee.', 'handypay-payments' ); ?>
				</p>
			</section>
			<?php endif; ?>

		</div>
		<?php
	}

	// ── Formatting helpers ─────────────────────────────────────────────────

	private static function money( $cents ) {
		return '$' . number_format( $cents / 100, 2 );
	}

	private static function tick() {
		return '<svg viewBox="0 0 16 16" width="14" height="14" aria-label="Yes"><path d="M3.5 8.5l3 3 6-7" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
	}

	/** Allowed SVG tags for wp_kses() when printing the inline tick mark. */
	private static function svg_kses() {
		return array(
			'svg'  => array( 'viewbox' => true, 'width' => true, 'height' => true, 'aria-label' => true ),
			'path' => array( 'd' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true ),
		);
	}

}
