<?php
/**
 * Reports — range-scoped analytics over the plugin's local payments table.
 *
 * Date-range presets (or custom), per-currency summary cards, a status
 * breakdown, a trend chart, the payments in range, and a CSV export. All data
 * comes from {prefix}handypay_payments via Handypay_Db (no API round-trip).
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Admin_Reports {

	const MENU_SLUG = 'handypay-reports';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 6 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_post_handypay_export_report', array( $this, 'handle_export' ) );
	}

	public function register_menu() {
		add_submenu_page(
			Handypay_Settings::PARENT_SLUG,
			__( 'HandyPay Reports', 'handypay-payments' ),
			__( 'Reports', 'handypay-payments' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_page' )
		);
	}

	/** Range presets → [start, end) UTC datetimes + a human label. */
	private function resolve_range() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filter from GET.
		$range = isset( $_GET['range'] ) ? sanitize_key( wp_unslash( $_GET['range'] ) ) : '30d';
		$start = isset( $_GET['start'] ) ? sanitize_text_field( wp_unslash( $_GET['start'] ) ) : '';
		$end   = isset( $_GET['end'] ) ? sanitize_text_field( wp_unslash( $_GET['end'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$now           = time();
		$tomorrow_start = gmdate( 'Y-m-d 00:00:00', $now + DAY_IN_SECONDS ); // include all of today
		$end_mysql      = $tomorrow_start;
		$start_mysql    = gmdate( 'Y-m-d 00:00:00', $now - 29 * DAY_IN_SECONDS );
		$label          = __( 'Last 30 days', 'handypay-payments' );

		switch ( $range ) {
			case '7d':
				$start_mysql = gmdate( 'Y-m-d 00:00:00', $now - 6 * DAY_IN_SECONDS );
				$label       = __( 'Last 7 days', 'handypay-payments' );
				break;
			case '90d':
				$start_mysql = gmdate( 'Y-m-d 00:00:00', $now - 89 * DAY_IN_SECONDS );
				$label       = __( 'Last 90 days', 'handypay-payments' );
				break;
			case 'mtd':
				$start_mysql = gmdate( 'Y-m-01 00:00:00', $now );
				$label       = __( 'Month to date', 'handypay-payments' );
				break;
			case 'last_month':
				$first_this  = gmdate( 'Y-m-01 00:00:00', $now );
				$start_mysql = gmdate( 'Y-m-01 00:00:00', strtotime( $first_this ) - DAY_IN_SECONDS );
				$end_mysql   = $first_this;
				$label       = __( 'Last month', 'handypay-payments' );
				break;
			case 'ytd':
				$start_mysql = gmdate( 'Y-01-01 00:00:00', $now );
				$label       = __( 'Year to date', 'handypay-payments' );
				break;
			case 'all':
				$min         = Handypay_Db::report_min_date();
				$start_mysql = $min ? gmdate( 'Y-m-d 00:00:00', strtotime( $min ) ) : gmdate( 'Y-m-d 00:00:00', $now - 29 * DAY_IN_SECONDS );
				$label       = __( 'All time', 'handypay-payments' );
				break;
			case 'custom':
				$s = $start && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $start ) ? $start : gmdate( 'Y-m-d', $now - 29 * DAY_IN_SECONDS );
				$e = $end && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $end ) ? $end : gmdate( 'Y-m-d', $now );
				if ( strtotime( $e ) < strtotime( $s ) ) { $tmp = $s; $s = $e; $e = $tmp; }
				$start_mysql = $s . ' 00:00:00';
				$end_mysql   = gmdate( 'Y-m-d 00:00:00', strtotime( $e ) + DAY_IN_SECONDS );
				$label       = sprintf( /* translators: 1: start date 2: end date */ __( '%1$s – %2$s', 'handypay-payments' ), $s, $e );
				break;
		}

		return array(
			'range'  => $range,
			'start'  => $start_mysql,
			'end'    => $end_mysql,
			'label'  => $label,
			'in_s'   => $start, // echo back into custom inputs
			'in_e'   => $end,
		);
	}

	/** Chart.js + the trend chart, on the Reports screen only. */
	public function assets( $hook ) {
		if ( 'handypay_page_' . self::MENU_SLUG !== $hook ) {
			return;
		}
		$r      = $this->resolve_range();
		$currency = Handypay_Db::primary_currency();
		$series   = Handypay_Db::report_series( $r['start'], $r['end'], $currency );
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
				'symbol'   => Handypay_Settings::currency_symbol( $currency ),
				'currency' => $currency,
			)
		);
	}

	private static function money( $cents, $currency ) {
		return esc_html( Handypay_Settings::format_money( $cents, $currency ) );
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$r          = $this->resolve_range();
		$primary_currency = Handypay_Db::primary_currency();
		$by_currency = Handypay_Db::report_by_currency( $r['start'], $r['end'] );
		$by_status   = Handypay_Db::report_by_status( $r['start'], $r['end'] );
		$rows        = Handypay_Db::report_rows( $r['start'], $r['end'], 100, 0 );
		$total_rows  = Handypay_Db::report_count( $r['start'], $r['end'] );

		$presets = array(
			'7d'         => __( '7 days', 'handypay-payments' ),
			'30d'        => __( '30 days', 'handypay-payments' ),
			'90d'        => __( '90 days', 'handypay-payments' ),
			'mtd'        => __( 'This month', 'handypay-payments' ),
			'last_month' => __( 'Last month', 'handypay-payments' ),
			'ytd'        => __( 'Year', 'handypay-payments' ),
			'all'        => __( 'All time', 'handypay-payments' ),
		);

		$base_url   = admin_url( 'admin.php?page=' . self::MENU_SLUG );
		$export_url = wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'handypay_export_report',
					'range'  => $r['range'],
					'start'  => $r['in_s'],
					'end'    => $r['in_e'],
				),
				admin_url( 'admin-post.php' )
			),
			'handypay_export_report'
		);
		?>
		<div class="wrap handypay-wrap hp-reports">
			<header class="hp-page-head">
				<div class="hp-page-head__titles">
					<h1 class="hp-page-head__title"><?php esc_html_e( 'Reports', 'handypay-payments' ); ?></h1>
					<span class="hp-page-head__sub"><?php echo esc_html( $r['label'] ); ?></span>
				</div>
				<a class="hp-btn hp-btn--head" href="<?php echo esc_url( $export_url ); ?>">
					<span aria-hidden="true">↓</span> <?php esc_html_e( 'Export CSV', 'handypay-payments' ); ?>
				</a>
			</header>

			<!-- Range selector -->
			<div class="hp-reports-range">
				<div class="hp-reports-range__presets">
					<?php foreach ( $presets as $key => $name ) : ?>
						<a class="hp-chip<?php echo $r['range'] === $key ? ' is-on' : ''; ?>"
							href="<?php echo esc_url( add_query_arg( 'range', $key, $base_url ) ); ?>"><?php echo esc_html( $name ); ?></a>
					<?php endforeach; ?>
				</div>
				<form class="hp-reports-range__custom" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
					<input type="hidden" name="page" value="<?php echo esc_attr( self::MENU_SLUG ); ?>" />
					<input type="hidden" name="range" value="custom" />
					<input type="date" name="start" value="<?php echo esc_attr( $r['in_s'] ); ?>" aria-label="<?php esc_attr_e( 'Start date', 'handypay-payments' ); ?>" />
					<span class="hp-reports-range__dash">→</span>
					<input type="date" name="end" value="<?php echo esc_attr( $r['in_e'] ); ?>" aria-label="<?php esc_attr_e( 'End date', 'handypay-payments' ); ?>" />
					<button type="submit" class="hp-btn"><?php esc_html_e( 'Apply', 'handypay-payments' ); ?></button>
				</form>
			</div>

			<!-- Per-currency summary -->
			<?php if ( empty( $by_currency ) ) : ?>
				<div class="hp-panel hp-empty-state">
					<div class="hp-empty-state__title"><?php esc_html_e( 'No payments in this range', 'handypay-payments' ); ?></div>
					<div class="hp-empty-state__hint"><?php esc_html_e( 'Pick a wider date range, or once payments come in they’ll show here.', 'handypay-payments' ); ?></div>
				</div>
			<?php else : ?>
				<div class="hp-metric-grid">
					<?php foreach ( $by_currency as $c ) :
						$avg = $c['paid_count'] > 0 ? (int) round( $c['revenue_cents'] / $c['paid_count'] ) : 0; ?>
						<div class="hp-panel hp-metric">
							<div class="hp-metric__label"><?php echo esc_html( sprintf( /* translators: %s currency code */ __( 'Gross volume · %s', 'handypay-payments' ), $c['currency'] ) ); ?></div>
							<div class="hp-metric__value"><?php echo wp_kses_post( self::money( $c['revenue_cents'], $c['currency'] ) ); ?></div>
							<div class="hp-metric__sub">
								<span><?php echo esc_html( sprintf( /* translators: %d count */ _n( '%d payment', '%d payments', $c['paid_count'], 'handypay-payments' ), $c['paid_count'] ) ); ?></span>
								<span class="hp-dot-sep">·</span>
								<span><?php echo esc_html( __( 'avg', 'handypay-payments' ) . ' ' ); ?><?php echo wp_kses_post( self::money( $avg, $c['currency'] ) ); ?></span>
								<?php if ( $c['refunded_cents'] > 0 ) : ?>
									<span class="hp-dot-sep">·</span>
									<span class="hp-metric__refund"><?php echo esc_html__( 'refunded', 'handypay-payments' ) . ' '; ?><?php echo wp_kses_post( self::money( $c['refunded_cents'], $c['currency'] ) ); ?></span>
								<?php endif; ?>
							</div>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<!-- Trend chart -->
			<section class="hp-section">
				<div class="hp-panel hp-chart-panel">
					<header class="hp-chart-head">
						<div>
							<div class="hp-chart-head__label"><?php echo esc_html( sprintf( /* translators: %s: currency code. */ __( 'Gross volume · %s', 'handypay-payments' ), $primary_currency ) ); ?></div>
							<div class="hp-chart-head__meta"><?php echo esc_html( $r['label'] ); ?></div>
						</div>
					</header>
					<div class="hp-chart" style="position:relative;height:240px;">
						<canvas id="handypay-revenue-chart"></canvas>
					</div>
				</div>
			</section>

			<div class="hp-grid-2">
				<!-- By status -->
				<section class="hp-section">
					<header class="hp-section__head"><h2 class="hp-section__title"><?php esc_html_e( 'By status', 'handypay-payments' ); ?></h2></header>
					<div class="hp-panel">
						<?php if ( empty( $by_status ) ) : ?>
							<p class="hp-muted" style="padding:14px;"><?php esc_html_e( 'Nothing in this range.', 'handypay-payments' ); ?></p>
						<?php else : ?>
							<?php foreach ( $by_status as $s ) : ?>
								<div class="hp-row">
									<span class="hp-row__main">
										<span class="hp-dot hp-dot--<?php echo esc_attr( sanitize_html_class( $s['status'] ) ); ?>"></span>
										<?php echo esc_html( ucfirst( $s['status'] ) ); ?>
									</span>
									<span class="hp-row__meta"><?php echo esc_html( number_format_i18n( $s['count'] ) ); ?></span>
								</div>
							<?php endforeach; ?>
						<?php endif; ?>
					</div>
				</section>

				<!-- Quick totals -->
				<section class="hp-section">
					<header class="hp-section__head"><h2 class="hp-section__title"><?php esc_html_e( 'In this range', 'handypay-payments' ); ?></h2></header>
					<div class="hp-panel hp-totals">
						<div class="hp-row"><span class="hp-row__main"><?php esc_html_e( 'Total records', 'handypay-payments' ); ?></span><span class="hp-row__meta"><?php echo esc_html( number_format_i18n( $total_rows ) ); ?></span></div>
						<div class="hp-row"><span class="hp-row__main"><?php esc_html_e( 'Currencies', 'handypay-payments' ); ?></span><span class="hp-row__meta"><?php echo esc_html( (string) count( $by_currency ) ); ?></span></div>
						<div class="hp-row"><span class="hp-row__main"><?php esc_html_e( 'Showing below', 'handypay-payments' ); ?></span><span class="hp-row__meta"><?php echo esc_html( number_format_i18n( min( 100, count( $rows ) ) ) ); ?></span></div>
					</div>
				</section>
			</div>

			<!-- Payments in range -->
			<section class="hp-section">
				<header class="hp-section__head">
					<h2 class="hp-section__title"><?php esc_html_e( 'Payments', 'handypay-payments' ); ?></h2>
					<?php if ( $total_rows > 100 ) : ?>
						<span class="hp-muted"><?php echo esc_html( sprintf( /* translators: %s total */ __( 'Showing first 100 of %s — export for the full set.', 'handypay-payments' ), number_format_i18n( $total_rows ) ) ); ?></span>
					<?php endif; ?>
				</header>
				<div class="hp-panel hp-table-wrap">
					<table class="hp-table">
						<thead><tr>
							<th><?php esc_html_e( 'Date', 'handypay-payments' ); ?></th>
							<th><?php esc_html_e( 'Status', 'handypay-payments' ); ?></th>
							<th><?php esc_html_e( 'Customer', 'handypay-payments' ); ?></th>
							<th class="hp-num"><?php esc_html_e( 'Amount', 'handypay-payments' ); ?></th>
						</tr></thead>
						<tbody>
						<?php if ( empty( $rows ) ) : ?>
							<tr><td colspan="4" class="hp-muted" style="text-align:center;padding:22px;"><?php esc_html_e( 'No payments in this range.', 'handypay-payments' ); ?></td></tr>
						<?php else : foreach ( $rows as $row ) : ?>
							<tr>
								<td><?php echo esc_html( date_i18n( 'M j, Y', strtotime( $row['created_at'] ) ) ); ?></td>
								<td><span class="hp-dot hp-dot--<?php echo esc_attr( sanitize_html_class( $row['status'] ) ); ?>"></span> <?php echo esc_html( ucfirst( $row['status'] ) ); ?></td>
								<td><?php echo esc_html( $row['customer_email'] ? $row['customer_email'] : '—' ); ?></td>
								<td class="hp-num"><?php echo wp_kses_post( self::money( (int) $row['amount_cents'], $row['currency'] ) ); ?></td>
							</tr>
						<?php endforeach; endif; ?>
						</tbody>
					</table>
				</div>
			</section>
		</div>
		<?php
	}

	/** Stream the selected range as CSV. */
	public function handle_export() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		check_admin_referer( 'handypay_export_report' );

		$r    = $this->resolve_range();
		$rows = Handypay_Db::report_rows( $r['start'], $r['end'], 5000, 0 );

		$filename = 'handypay-report-' . gmdate( 'Y-m-d' ) . '.csv';
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . $filename );

		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, array( 'Date (UTC)', 'Status', 'Amount', 'Currency', 'Refunded', 'Customer', 'Description', 'Session ID' ) );
		foreach ( (array) $rows as $row ) {
			fputcsv(
				$out,
				array(
					(string) $row['created_at'],
					(string) $row['status'],
					number_format( ( (int) $row['amount_cents'] ) / 100, 2, '.', '' ),
					strtoupper( (string) $row['currency'] ),
					number_format( ( (int) ( $row['amount_refunded_cents'] ?? 0 ) ) / 100, 2, '.', '' ),
					self::csv_safe( (string) ( $row['customer_email'] ?? '' ) ),
					self::csv_safe( (string) ( $row['description'] ?? '' ) ),
					(string) ( $row['session_id'] ?? '' ),
				)
			);
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * Neutralize spreadsheet formula injection: payer-supplied text starting
	 * with = + - @ (or a tab/CR) executes as a formula when the merchant opens
	 * the export in Excel/Sheets. A leading apostrophe forces plain text.
	 */
	private static function csv_safe( $value ) {
		if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			return "'" . $value;
		}
		return $value;
	}
}
