<?php
/**
 * Dashboard page — modelled after the HandyPay merchant dashboard.
 *
 * Data source is the local wp_handypay_payments table (everything reconciled
 * via webhook), so this reflects payments-via-this-WordPress-site, not the
 * merchant's full HandyPay account. For account-wide reporting we deep-link
 * out to the HandyPay portal.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Dashboard {

	const MENU_SLUG = 'handypay';

	/** Per-user meta key: hides the Pro upgrade banner once dismissed. */
	const UPGRADE_DISMISSED_META = 'handypay_upgrade_dismissed';

	public function __construct() {
		// Lowest priority — Dashboard registers the TOP-LEVEL menu so Settings/Payments hang underneath.
		add_action( 'admin_menu', array( $this, 'register_menu' ), 5 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_post_handypay_dismiss_upgrade', array( $this, 'handle_dismiss_upgrade' ) );
	}

	/** Persist the per-user dismissal of the Pro upgrade banner. */
	public function handle_dismiss_upgrade() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		check_admin_referer( 'handypay_dismiss_upgrade' );
		update_user_meta( get_current_user_id(), self::UPGRADE_DISMISSED_META, 1 );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG ) );
		exit;
	}

	/** Enqueue Chart.js + the revenue chart on the dashboard screen only. */
	public function assets( $hook ) {
		if ( 'toplevel_page_' . self::MENU_SLUG !== $hook ) {
			return;
		}
		$currency = Handypay_Db::primary_currency();
		$series = Handypay_Db::daily_revenue_series( 30, $currency );
		$labels = array();
		$values = array();
		foreach ( $series as $p ) {
			$labels[] = date_i18n( 'M j', strtotime( $p['date'] ) );
			$values[] = round( ( (int) $p['revenue_cents'] ) / 100, 2 );
		}
		wp_enqueue_script( 'handypay-chartjs', HANDYPAY_PLUGIN_URL . 'assets/vendor/chart.umd.js', array(), '4.5.1', true );
		wp_enqueue_script( 'handypay-chart', HANDYPAY_PLUGIN_URL . 'assets/js/handypay-chart.js', array( 'handypay-chartjs' ), HANDYPAY_VERSION, true );
		wp_localize_script(
			'handypay-chart',
			'HandypayChart',
			array(
				'labels'   => $labels,
				'values'   => $values,
				'symbol'   => self::currency_symbol( $currency ),
				'currency' => $currency,
			)
		);
	}

	public function register_menu() {
		add_menu_page(
			__( 'HandyPay', 'handypay-payments'),
			__( 'HandyPay', 'handypay-payments'),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_page' ),
			'dashicons-money-alt',
			56
		);

		// Make the top-level entry land on the Dashboard.
		add_submenu_page(
			self::MENU_SLUG,
			__( 'Dashboard', 'handypay-payments'),
			__( 'Dashboard', 'handypay-payments'),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_page' )
		);
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// KPI windows (UTC).
		$today_start = gmdate( 'Y-m-d 00:00:00' );
		$week_start  = gmdate( 'Y-m-d 00:00:00', time() - 6 * DAY_IN_SECONDS );
		$month_start = gmdate( 'Y-m-d 00:00:00', time() - 29 * DAY_IN_SECONDS );

		$site_currency = Handypay_Db::primary_currency();
		$today    = Handypay_Db::aggregate_paid( $today_start, $site_currency );
		$week     = Handypay_Db::aggregate_paid( $week_start, $site_currency );
		$month    = Handypay_Db::aggregate_paid( $month_start, $site_currency );
		$all_time = Handypay_Db::aggregate_paid( null, $site_currency );

		// Previous windows (same length, immediately before) for period-over-period
		// deltas — derived by subtraction so no extra query shapes are needed.
		$since_1d  = Handypay_Db::aggregate_paid( gmdate( 'Y-m-d 00:00:00', time() - DAY_IN_SECONDS ), $site_currency );
		$since_14d = Handypay_Db::aggregate_paid( gmdate( 'Y-m-d 00:00:00', time() - 13 * DAY_IN_SECONDS ), $site_currency );
		$since_60d = Handypay_Db::aggregate_paid( gmdate( 'Y-m-d 00:00:00', time() - 59 * DAY_IN_SECONDS ), $site_currency );
		$prev_today = max( 0, (int) $since_1d['revenue_cents'] - (int) $today['revenue_cents'] );
		$prev_week  = max( 0, (int) $since_14d['revenue_cents'] - (int) $week['revenue_cents'] );
		$prev_month = max( 0, (int) $since_60d['revenue_cents'] - (int) $month['revenue_cents'] );

		$recent     = Handypay_Db::list_recent( 8, 0 );
		$breakdown  = Handypay_Db::status_breakdown();
		$series     = Handypay_Db::daily_revenue_series( 30, $site_currency );
		$user       = wp_get_current_user();
		$portal     = Handypay_Settings::portal_urls();
		$is_setup   = Handypay_Settings::is_configured();
		$is_suspended = class_exists( 'Handypay_Api_Client' ) && Handypay_Api_Client::is_suspended();
		?>
		<div class="wrap hp-page-wrap hp-dash-wrap">
			<header class="hp-page-head">
				<div class="hp-page-head__titles">
					<h1 class="hp-page-head__title"><?php esc_html_e( 'Dashboard', 'handypay-payments'); ?></h1>
					<?php if ( $is_suspended ) : ?>
						<span class="hp-live-chip hp-live-chip--off"><span class="hp-live-chip__dot" aria-hidden="true"></span><?php esc_html_e( 'Suspended', 'handypay-payments'); ?></span>
					<?php elseif ( Handypay_Settings::is_test_mode() ) : ?>
						<span class="hp-live-chip hp-live-chip--test"><span class="hp-live-chip__dot" aria-hidden="true"></span><?php esc_html_e( 'Test mode', 'handypay-payments'); ?></span>
					<?php elseif ( $is_setup ) : ?>
						<span class="hp-live-chip"><span class="hp-live-chip__dot" aria-hidden="true"></span><?php esc_html_e( 'Live', 'handypay-payments'); ?></span>
					<?php else : ?>
						<span class="hp-live-chip hp-live-chip--off"><span class="hp-live-chip__dot" aria-hidden="true"></span><?php esc_html_e( 'Not connected', 'handypay-payments'); ?></span>
					<?php endif; ?>
				</div>
				<?php if ( $is_setup ) : ?>
					<div class="hp-page-head__actions">
						<a class="hp-link" href="<?php echo esc_url( $portal['api_keys'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open portal', 'handypay-payments'); ?> <span aria-hidden="true">↗</span></a>
						<a class="hp-btn hp-btn--primary hp-btn--head" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Handypay_Admin_Links::MENU_SLUG . '&action=new' ) ); ?>">
							<?php esc_html_e( 'New payment button', 'handypay-payments'); ?>
						</a>
					</div>
				<?php endif; ?>
			</header>

			<?php if ( ! $is_setup ) : ?>

				<!-- Not connected: keep the full dashboard visible (zeros sell the
				     product better than a blank hero) with one clear connect CTA. -->
				<div class="hp-callout hp-callout--bar">
					<div class="hp-callout__body">
						<p class="hp-callout__line"><strong><?php esc_html_e( 'Connect HandyPay to start accepting payments.', 'handypay-payments'); ?></strong></p>
						<p class="hp-callout__sub">
							<?php esc_html_e( 'Everything below goes live the moment you connect — revenue, recent payments, and status.', 'handypay-payments'); ?>
							<a href="https://merchant.handypay.me/onboarding?source=wp-plugin" target="_blank" rel="noopener"><?php esc_html_e( 'New? Create a free account', 'handypay-payments'); ?> ↗</a>
						</p>
					</div>
					<a class="hp-btn hp-btn--primary" href="<?php echo esc_url( admin_url( 'admin.php?page=handypay-setup' ) ); ?>">
						<?php esc_html_e( 'Connect HandyPay', 'handypay-payments'); ?> <span aria-hidden="true">→</span>
					</a>
				</div>

			<?php else : ?>

				<?php if ( ! Handypay_Plan::is_pro() && ! get_user_meta( get_current_user_id(), self::UPGRADE_DISMISSED_META, true ) ) : ?>
					<div class="hp-callout hp-callout--bar">
						<div class="hp-callout__body">
							<p class="hp-callout__line"><strong><?php esc_html_e( 'Get reduced fees and your own branding for US$14.99/mo.', 'handypay-payments'); ?></strong></p>
							<p class="hp-callout__sub"><?php esc_html_e( 'Upgrade to HandyPay Pro.', 'handypay-payments'); ?></p>
						</div>
						<a class="hp-btn hp-btn--primary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Handypay_Admin_Plan::MENU_SLUG ) ); ?>">
							<?php esc_html_e( 'See plan', 'handypay-payments'); ?>
						</a>
						<a
							class="hp-callout__dismiss"
							href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=handypay_dismiss_upgrade' ), 'handypay_dismiss_upgrade' ) ); ?>"
							aria-label="<?php esc_attr_e( 'Dismiss', 'handypay-payments'); ?>"
							title="<?php esc_attr_e( 'Dismiss', 'handypay-payments'); ?>"
						>&times;</a>
					</div>
				<?php endif; ?>

			<?php endif; // $is_setup ?>

				<!-- Volume snapshot ────────────────────────────────────────── -->
			<section class="hp-section">
				<header class="hp-section__head">
					<h2 class="hp-section__title"><?php esc_html_e( 'Volume', 'handypay-payments'); ?></h2>
					<span class="hp-muted hp-section__meta"><?php esc_html_e( 'Paid only', 'handypay-payments'); ?></span>
				</header>
				<div class="hp-panel hp-panel--metric">
					<?php
					self::render_kpi( __( 'Today', 'handypay-payments'),        $today,    $site_currency, $prev_today );
					self::render_kpi( __( 'Last 7 days', 'handypay-payments'),  $week,     $site_currency, $prev_week );
					self::render_kpi( __( 'Last 30 days', 'handypay-payments'), $month,    $site_currency, $prev_month );
					self::render_kpi( __( 'All time', 'handypay-payments'),     $all_time, $site_currency, null );
					?>
				</div>
			</section>

			<!-- Revenue chart ──────────────────────────────────────────── -->
			<section class="hp-section">
				<?php $sum = array_sum( array_column( $series, 'revenue_cents' ) ); ?>
				<div class="hp-panel hp-chart-panel">
					<header class="hp-chart-head">
						<div>
							<div class="hp-chart-head__label"><?php esc_html_e( 'Gross volume', 'handypay-payments'); ?></div>
							<div class="hp-chart-head__value"><?php self::the_money( (int) $sum, $site_currency ); ?></div>
						</div>
						<span class="hp-chart-head__meta"><?php esc_html_e( 'Last 30 days', 'handypay-payments'); ?></span>
					</header>
					<?php if ( $sum > 0 ) : ?>
						<div class="hp-chart" style="position:relative;height:240px">
							<canvas id="handypay-revenue-chart"></canvas>
							<noscript><?php self::render_sparkline( $series ); ?></noscript>
						</div>
					<?php else : ?>
						<div class="hp-chart-empty"><?php esc_html_e( 'No revenue in the last 30 days yet.', 'handypay-payments'); ?></div>
					<?php endif; ?>
				</div>
			</section>

			<!-- Recent payments + status side-by-side ─────────────────── -->
			<div class="hp-dash-grid">
				<section class="hp-section hp-dash-grid__main">
					<header class="hp-section__head">
						<h2 class="hp-section__title"><?php esc_html_e( 'Recent payments', 'handypay-payments'); ?></h2>
						<a class="hp-link" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Handypay_Admin_Payments::MENU_SLUG ) ); ?>">
							<?php esc_html_e( 'View all', 'handypay-payments'); ?> <span aria-hidden="true">→</span>
						</a>
					</header>

					<?php if ( empty( $recent ) ) : ?>
						<div class="hp-panel hp-panel--empty">
							<p><?php esc_html_e( 'No payments yet.', 'handypay-payments'); ?></p>
							<p class="hp-muted"><?php esc_html_e( 'Once a customer pays through a HandyPay button, it\'ll show up here.', 'handypay-payments'); ?></p>
						</div>
					<?php else : ?>
						<div class="hp-panel hp-panel--list">
							<?php foreach ( $recent as $row ) : ?>
								<div class="hp-row">
									<div class="hp-row__lead">
										<div class="hp-row__title"><?php echo esc_html( $row['description'] ?: __( 'Payment', 'handypay-payments') ); ?></div>
										<div class="hp-row__sub">
											<?php echo esc_html( $row['customer_email'] ?: __( 'Guest', 'handypay-payments') ); ?>
											· <?php echo esc_html( human_time_diff( strtotime( $row['created_at'] . ' UTC' ) ) ); ?> <?php esc_html_e( 'ago', 'handypay-payments'); ?>
										</div>
									</div>
									<div class="hp-row__trail">
										<span class="hp-row__amount"><?php self::the_money( (int) $row['amount_cents'], $row['currency'] ); ?></span>
										<span class="hp-status-pill hp-status-pill--<?php echo esc_attr( $row['status'] ); ?>"><?php echo esc_html( $row['status'] ); ?></span>
									</div>
								</div>
							<?php endforeach; ?>
						</div>
					<?php endif; ?>
				</section>

				<section class="hp-section hp-dash-grid__side">
					<header class="hp-section__head">
						<h2 class="hp-section__title"><?php esc_html_e( 'By status', 'handypay-payments'); ?></h2>
					</header>
					<?php if ( empty( $breakdown ) ) : ?>
						<div class="hp-panel hp-panel--empty">
							<p class="hp-muted"><?php esc_html_e( 'No data yet.', 'handypay-payments'); ?></p>
						</div>
					<?php else : ?>
						<div class="hp-panel">
							<ul class="hp-breakdown">
								<?php
								$total = array_sum( $breakdown );
								foreach ( $breakdown as $status => $cnt ) :
									$pct = $total > 0 ? round( ( $cnt / $total ) * 100 ) : 0;
									?>
									<li class="hp-breakdown__row">
										<span class="hp-breakdown__name"><span class="hp-dot hp-dot--<?php echo esc_attr( $status ); ?>" aria-hidden="true"></span><?php echo esc_html( $status ); ?></span>
										<span class="hp-breakdown__bar" aria-hidden="true">
											<span style="width: <?php echo (int) $pct; ?>%"></span>
										</span>
										<span class="hp-breakdown__num"><?php echo esc_html( (string) $cnt ); ?></span>
									</li>
								<?php endforeach; ?>
							</ul>
						</div>
					<?php endif; ?>
				</section>
			</div>

			<?php Handypay_Service_Hub::render_cards(); ?>

			<!-- Quick links ────────────────────────────────────────────── -->
			<section class="hp-section">
				<header class="hp-section__head">
					<h2 class="hp-section__title"><?php esc_html_e( 'Open in HandyPay portal', 'handypay-payments'); ?></h2>
				</header>
				<div class="hp-panel hp-quicklinks">
					<a class="hp-quicklink" href="<?php echo esc_url( $portal['api_keys'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'API keys', 'handypay-payments'); ?> <span aria-hidden="true">↗</span></a>
					<a class="hp-quicklink" href="https://merchant.handypay.me/dashboard/transactions" target="_blank" rel="noopener"><?php esc_html_e( 'Transactions', 'handypay-payments'); ?> <span aria-hidden="true">↗</span></a>
					<a class="hp-quicklink" href="https://merchant.handypay.me/dashboard/payouts" target="_blank" rel="noopener"><?php esc_html_e( 'Payouts', 'handypay-payments'); ?> <span aria-hidden="true">↗</span></a>
					<a class="hp-quicklink" href="https://merchant.handypay.me/dashboard/customers" target="_blank" rel="noopener"><?php esc_html_e( 'Customers', 'handypay-payments'); ?> <span aria-hidden="true">↗</span></a>
					<a class="hp-quicklink" href="https://merchant.handypay.me/dashboard/payment-links" target="_blank" rel="noopener"><?php esc_html_e( 'Payment links', 'handypay-payments'); ?> <span aria-hidden="true">↗</span></a>
					<a class="hp-quicklink" href="https://merchant.handypay.me/dashboard/settings/bank-accounts" target="_blank" rel="noopener"><?php esc_html_e( 'Bank account', 'handypay-payments'); ?> <span aria-hidden="true">↗</span></a>
					<a class="hp-quicklink" href="https://merchant.handypay.me/dashboard/settings" target="_blank" rel="noopener"><?php esc_html_e( 'Settings', 'handypay-payments'); ?> <span aria-hidden="true">↗</span></a>
				</div>
			</section>
			<?php if ( class_exists( "Handypay_Settings" ) ) { Handypay_Settings::render_app_download(); } ?>
		</div>
		<?php
	}

	// ── Renderers ───────────────────────────────────────────────────────────

	/**
	 * One KPI block: micro label, big tabular value with de-emphasized cents +
	 * currency code, payment count, and a period-over-period delta chip.
	 *
	 * @param int|null $prev_cents Revenue of the equally-sized previous window,
	 *                             or null to omit the delta (e.g. "All time").
	 */
	private static function render_kpi( $label, array $data, $currency, $prev_cents = null ) {
		$cents = (int) $data['revenue_cents'];
		?>
		<div class="hp-metric">
			<div class="hp-metric__label"><?php echo esc_html( $label ); ?></div>
			<div class="hp-metric__value"><?php self::the_money( $cents, $currency ); ?></div>
			<div class="hp-metric__sub">
				<?php
				printf(
					/* translators: %d = number of payments */
					esc_html( _n( '%d payment', '%d payments', (int) $data['count'], 'handypay-payments') ),
					(int) $data['count']
				);
				if ( null !== $prev_cents ) {
					self::the_delta( $cents, (int) $prev_cents );
				}
				?>
			</div>
		</div>
		<?php
	}

	/** Print a fintech-style money figure: $1,234 with smaller cents + muted code. */
	private static function the_money( $cents, $currency ) {
		$negative = $cents < 0;
		$cents    = abs( (int) $cents );
		$whole    = number_format( (int) floor( $cents / 100 ) );
		$fraction = str_pad( (string) ( $cents % 100 ), 2, '0', STR_PAD_LEFT );
		?>
		<span class="hp-money"><?php
			echo esc_html( ( $negative ? '-' : '' ) . self::currency_symbol( $currency ) . $whole );
		?><span class="hp-money__cents">.<?php echo esc_html( $fraction ); ?></span> <span class="hp-money__cur"><?php echo esc_html( strtoupper( (string) $currency ) ); ?></span></span>
		<?php
	}

	private static function currency_symbol( $currency ) {
		return Handypay_Settings::currency_symbol( $currency );
	}

	/** Print a period-over-period delta chip: ▲ 12% / ▼ 8% / — vs the prior window. */
	private static function the_delta( $current_cents, $prev_cents ) {
		if ( 0 === $prev_cents && 0 === $current_cents ) {
			return; // nothing to compare — keep the row quiet
		}
		if ( 0 === $prev_cents ) {
			?>
			<span class="hp-delta hp-delta--up" title="<?php esc_attr_e( 'No revenue in the previous period', 'handypay-payments'); ?>">▲ <?php esc_html_e( 'New', 'handypay-payments'); ?></span>
			<?php
			return;
		}
		$pct = (int) round( ( ( $current_cents - $prev_cents ) / $prev_cents ) * 100 );
		if ( 0 === $pct ) {
			?>
			<span class="hp-delta hp-delta--flat" title="<?php esc_attr_e( 'Unchanged vs the previous period', 'handypay-payments'); ?>">—</span>
			<?php
			return;
		}
		$up = $pct > 0;
		?>
		<span
			class="hp-delta <?php echo $up ? 'hp-delta--up' : 'hp-delta--down'; ?>"
			title="<?php echo esc_attr( $up ? __( 'Up vs the previous period', 'handypay-payments') : __( 'Down vs the previous period', 'handypay-payments') ); ?>"
		><?php echo $up ? '▲' : '▼'; ?> <?php echo esc_html( (string) abs( $pct ) ); ?>%</span>
		<?php
	}

	private static function render_sparkline( array $series ) {
		if ( empty( $series ) ) {
			echo '<p class="handypay-empty">' . esc_html__( 'No data yet.', 'handypay-payments') . '</p>';
			return;
		}
		$max = max( 1, max( array_column( $series, 'revenue_cents' ) ) );
		$w   = 800;
		$h   = 140;
		$pad = 4;
		$n   = count( $series );
		$step = $n > 1 ? ( ( $w - $pad * 2 ) / ( $n - 1 ) ) : 0;

		$points = array();
		$bars   = array();
		foreach ( $series as $i => $point ) {
			$x = $pad + $i * $step;
			$y = $h - $pad - ( ( $point['revenue_cents'] / $max ) * ( $h - $pad * 2 ) );
			$points[] = round( $x, 2 ) . ',' . round( $y, 2 );
			$bar_h = ( $point['revenue_cents'] / $max ) * ( $h - $pad * 2 );
			$bars[] = sprintf(
				'<rect x="%.2f" y="%.2f" width="%.2f" height="%.2f" rx="2" />',
				$x - 2,
				$h - $pad - $bar_h,
				4,
				$bar_h
			);
		}
		$path = 'M ' . implode( ' L ', $points );
		$area = 'M ' . $pad . ',' . ( $h - $pad ) . ' L ' . implode( ' L ', $points ) . ' L ' . ( $w - $pad ) . ',' . ( $h - $pad ) . ' Z';

		echo '<svg class="handypay-spark" viewBox="0 0 ' . esc_attr( (string) $w ) . ' ' . esc_attr( (string) $h ) . '" preserveAspectRatio="none" role="img" aria-label="' . esc_attr__( 'Revenue last 30 days', 'handypay-payments') . '">';
		echo '<defs><linearGradient id="handypay-spark-grad" x1="0" x2="0" y1="0" y2="1"><stop offset="0%" stop-color="#11ac35" stop-opacity="0.25"/><stop offset="100%" stop-color="#11ac35" stop-opacity="0"/></linearGradient></defs>';
		echo '<path class="handypay-spark__area" d="' . esc_attr( $area ) . '" fill="url(#handypay-spark-grad)" />';
		echo '<path class="handypay-spark__line" d="' . esc_attr( $path ) . '" fill="none" stroke="#11ac35" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />';
		echo '<g class="handypay-spark__bars" fill="#11ac35" opacity="0">' . implode( '', $bars ) . '</g>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '</svg>';
	}

}
