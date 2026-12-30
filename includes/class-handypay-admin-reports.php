<?php
/**
 * Reports: how this website sold in a period, compared with the period before,
 * one currency at a time.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Admin_Reports {

	const MENU_SLUG = 'handypay-reports';

	/** Longest stretch for which Handypay_Payments::series() gives days instead of months. */
	const DAYS_PER_READ = 120;

	/** The figures of this request: read once, used by the chart and by the screen. */
	private $report = null;

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 6 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_post_handypay_export_report', array( $this, 'handle_export' ) );
	}

	public function register_menu() {
		add_submenu_page( Handypay_Settings::PARENT_SLUG, __( 'HandyPay reports', 'handypay-payments' ), __( 'Reports', 'handypay-payments' ), 'manage_options', self::MENU_SLUG, array( $this, 'render_page' ) );
	}

	private static function presets() {
		return array(
			'7d'         => __( '7 days', 'handypay-payments' ),
			'30d'        => __( '30 days', 'handypay-payments' ),
			'90d'        => __( '90 days', 'handypay-payments' ),
			'mtd'        => __( 'This month', 'handypay-payments' ),
			'last_month' => __( 'Last month', 'handypay-payments' ),
			'ytd'        => __( 'This year', 'handypay-payments' ),
			'all'        => __( 'All time', 'handypay-payments' ),
		);
	}

	// ── The period ──────────────────────────────────────────────────────────

	/** A day somebody typed or an old link carries, or '' when it is none. */
	private static function valid_day( $day ) {
		return preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $day : '';
	}

	/**
	 * The period asked for and the one before it. Days are the site's own.
	 *
	 * A period that is still running is compared with the same part of the one
	 * before: half a month with half a month, not with a full one.
	 *
	 * @return array{range:string,from:string,to:string,before:array} before is a filter for Handypay_Payments, empty for all time.
	 */
	private static function period() {
		$ask = array();
		foreach ( array( 'range', 'start', 'end' ) as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which figures to show.
			$ask[ $key ] = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
		}
		$today = Handypay_Payments::day();
		$date  = function ( $day, $move ) { return date_create_immutable( $day )->modify( $move )->format( 'Y-m-d' ); };
		$range = $ask['range'];
		$to    = $today;
		switch ( $range ) {
			case '7d':
			case '90d':
				$from  = $date( $today, ( 1 - (int) $range ) . ' days' );
				$prior = $date( $from, '-' . (int) $range . ' days' );
				break;
			case 'mtd':
				$from  = $date( $today, 'first day of this month' );
				$prior = $date( $from, '-1 month' );
				break;
			case 'last_month':
				$from  = $date( $today, 'first day of last month' );
				$to    = $date( $today, 'last day of last month' );
				$prior = $date( $from, '-1 month' );
				break;
			case 'ytd':
				$from  = substr( $today, 0, 4 ) . '-01-01';
				$prior = $date( $from, '-1 year' );
				break;
			case 'all':
				$from  = min( $today, Handypay_Payments::first_day() );
				$prior = '';
				break;
			case 'custom':
				$from = self::valid_day( $ask['start'] );
				$to   = self::valid_day( $ask['end'] );
				$to   = $to ? min( $to, $today ) : $today;
				$from = $from ? min( $from, $today ) : $date( $to, '-29 days' );
				if ( $from > $to ) {
					list( $from, $to ) = array( $to, $from );
				}
				$prior = $date( $from, '-' . ( date_create_immutable( $from )->diff( date_create_immutable( $to ) )->days + 1 ) . ' days' );
				break;
			default:
				$range = '30d';
				$from  = $date( $today, '-29 days' );
				$prior = $date( $from, '-30 days' );
		}
		$before = array();
		if ( '' !== $prior ) {
			$start  = strtotime( Handypay_Payments::day_start( $from ) . ' UTC' );
			$until  = $to === $today ? min( $start, strtotime( Handypay_Payments::day_start( $prior ) . ' UTC' ) + time() - $start ) : $start;
			$before = array( 'from' => $prior, 'until' => gmdate( 'Y-m-d H:i:s', $until ) );
		}
		return compact( 'range', 'from', 'to', 'before' );
	}

	/** Address of this screen for a preset or for chosen days. */
	private static function url( array $args = array() ) {
		return add_query_arg( array_map( 'rawurlencode', $args ), admin_url( 'admin.php?page=' . self::MENU_SLUG ) );
	}

	// ── Figures ─────────────────────────────────────────────────────────────

	private function report() {
		if ( null === $this->report ) {
			$r             = self::period();
			$r['filter']   = array( 'from' => $r['from'], 'to' => $r['to'] );
			$r['totals']   = Handypay_Payments::totals( $r['filter'] );
			$r['earlier']  = $r['before'] ? Handypay_Payments::totals( $r['before'] ) : array();
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which figures to show.
			$asked         = isset( $_GET['currency'] ) ? strtoupper( sanitize_key( wp_unslash( $_GET['currency'] ) ) ) : '';
			$r['currency'] = isset( $r['totals'][ $asked ] ) ? $asked : ( $r['totals'] ? key( $r['totals'] ) : Handypay_Settings::default_currency() );
			$this->report  = $r;
		}
		return $this->report;
	}

	public function assets() {
		if ( ! Handypay_App_Shell::is_app_screen() || self::MENU_SLUG !== Handypay_App_Shell::current_page() ) {
			return;
		}
		$r = $this->report();
		Handypay_Dashboard::chart( Handypay_Payments::series( array(), $r['currency'], $r['from'], $r['to'] ), $r['currency'] );
	}

	/** Days that brought in the most, best first. @return array<string,int> 'Y-m-d' => cents. */
	private static function best_days( $currency, $from, $to, $limit = 5 ) {
		$days = array();
		for ( $start = $from; $start <= $to; $start = $next ) {
			$next  = date_create_immutable( $start )->modify( '+' . self::DAYS_PER_READ . ' days' )->format( 'Y-m-d' );
			$last  = date_create_immutable( $next )->modify( '-1 day' )->format( 'Y-m-d' );
			$days += array_filter( Handypay_Payments::series( array(), $currency, $start, min( $to, $last ) )['points'] );
		}
		arsort( $days );
		return array_slice( $days, 0, $limit, true );
	}

	// ── Screen ──────────────────────────────────────────────────────────────

	// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Handypay_UI returns escaped markup; everything else is escaped where it is printed.

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$r      = $this->report();
		$counts = Handypay_Payments::counts( $r['filter'] + array( 'dismissed' => null ) );
		$asked  = 'custom' === $r['range'] ? array( 'range' => 'custom', 'start' => $r['from'], 'end' => $r['to'] ) : array( 'range' => $r['range'] );
		$export = wp_nonce_url( add_query_arg( array( 'action' => 'handypay_export_report' ) + $asked, admin_url( 'admin-post.php' ) ), 'handypay_export_report' );

		Handypay_UI::page_start(
			__( 'Reports', 'handypay-payments' ),
			class_exists( 'WooCommerce' ) ? __( 'What the payment buttons on this website brought in. WooCommerce orders have reports of their own.', 'handypay-payments' ) : __( 'What the payment buttons on this website brought in.', 'handypay-payments' ),
			$counts['all'] ? Handypay_UI::button( __( 'Export CSV', 'handypay-payments' ), array( 'href' => $export, 'icon' => 'download' ) ) : '',
			Handypay_Settings::is_test_mode() ? array( 'badge' => Handypay_UI::badge( 'test', __( 'Test payments only', 'handypay-payments' ) ) ) : array()
		);
		$this->period_bar( $r, $asked );

		if ( ! $counts['all'] ) {
			$some = 'all' !== $r['range'] && Handypay_Payments::count( array( 'dismissed' => null ) ) > 0;
			$none = Handypay_Settings::is_test_mode()
				? array( __( 'No test payments yet', 'handypay-payments' ), __( 'While test mode is on, reports show test payments only. Your real payments are back when you go live.', 'handypay-payments' ) )
				: array( __( 'No payments yet', 'handypay-payments' ), __( 'Once somebody pays with one of your buttons, the figures appear here.', 'handypay-payments' ) );
			echo '<section class="hpu-card">' . Handypay_UI::empty_state(
				'chart',
				$some ? __( 'No payments in this period', 'handypay-payments' ) : $none[0],
				$some ? __( 'Pick a longer period to see more.', 'handypay-payments' ) : $none[1],
				$some
					? Handypay_UI::button( __( 'Show all time', 'handypay-payments' ), array( 'href' => self::url( array( 'range' => 'all' ) ) ) )
					: Handypay_UI::button( __( 'Create a payment button', 'handypay-payments' ), array( 'href' => admin_url( 'admin.php?page=' . Handypay_Admin_Links::MENU_SLUG . '&action=new' ), 'variant' => 'primary' ) )
			) . '</section>';
			Handypay_UI::page_end();
			return;
		}

		$this->figures( $r, $asked );
		/* translators: %s: currency code */
		Handypay_Dashboard::chart_card( __( 'Taken', 'handypay-payments' ), sprintf( __( 'Paid in %s, before refunds and fees', 'handypay-payments' ), $r['currency'] ), isset( $r['totals'][ $r['currency'] ] ), __( 'Nobody has paid in this period yet.', 'handypay-payments' ) );
		echo '<div class="hpu-cols"><div class="hpu-stack">';
		$this->buttons_card( $r );
		echo '</div><div class="hpu-stack">';
		$this->status_card( $r, $counts );
		$this->days_card( $r );
		echo '</div></div>';
		Handypay_UI::page_end();
	}

	private function period_bar( array $r, array $asked ) {
		$tabs = array();
		foreach ( self::presets() as $key => $name ) {
			$tabs[ $key ] = array( $name, self::url( array( 'range' => $key, 'currency' => $r['currency'] ) ) );
		}
		$day = function ( $day ) { return wp_date( get_option( 'date_format' ), date_create_immutable( $day, wp_timezone() )->getTimestamp() ); };
		/* translators: 1: first day, 2: last day */
		$span = __( '%1$s to %2$s', 'handypay-payments' );
		$text = $r['from'] === $r['to'] ? $day( $r['from'] ) : sprintf( $span, $day( $r['from'] ), $day( $r['to'] ) );
		if ( $r['before'] ) {
			$last = wp_date( 'Y-m-d', strtotime( $r['before']['until'] . ' UTC' ) - 1 );
			/* translators: 1: period, for example "1 June to 30 June", 2: the period before it */
			$text = sprintf( __( '%1$s, compared with %2$s', 'handypay-payments' ), $text, $last === $r['before']['from'] ? $day( $last ) : sprintf( $span, $day( $r['before']['from'] ), $day( $last ) ) );
		}
		echo '<div class="hpu-stack"><div class="hpu-toolbar">' . Handypay_UI::tabs( $tabs, $r['range'], __( 'Period', 'handypay-payments' ) )
			. '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( self::MENU_SLUG ) . '"><input type="hidden" name="range" value="custom"><input type="hidden" name="currency" value="' . esc_attr( $r['currency'] ) . '">'
			. '<span class="hpu-dates"><label for="hp-report-from">' . esc_html__( 'From', 'handypay-payments' ) . '</label>' . Handypay_UI::input( array( 'id' => 'hp-report-from', 'type' => 'date', 'name' => 'start', 'class' => 'hpu-input hpu-date', 'value' => $r['from'], 'max' => Handypay_Payments::day(), 'required' => true ) ) . '</span>'
			. '<span class="hpu-dates"><label for="hp-report-to">' . esc_html__( 'To', 'handypay-payments' ) . '</label>' . Handypay_UI::input( array( 'id' => 'hp-report-to', 'type' => 'date', 'name' => 'end', 'class' => 'hpu-input hpu-date', 'value' => $r['to'], 'max' => Handypay_Payments::day(), 'required' => true ) ) . '</span>'
			. Handypay_UI::button( __( 'Show', 'handypay-payments' ), array( 'type' => 'submit' ) ) . '</form></div><p class="hpu-muted">' . esc_html( $text ) . '</p>';
		if ( count( $r['totals'] ) > 1 ) {
			$tabs = array();
			foreach ( $r['totals'] as $code => $total ) {
				$tabs[ $code ] = array( $code, self::url( $asked + array( 'currency' => $code ) ), $total['count'] );
			}
			echo '<div>' . Handypay_UI::tabs( $tabs, $r['currency'], __( 'Currency', 'handypay-payments' ) ) . '</div>';
		}
		echo '</div>';
	}

	private function figures( array $r, array $asked ) {
		$none  = array( 'taken' => 0, 'returned' => 0, 'net' => 0, 'count' => 0, 'customers' => 0 );
		$code  = $r['currency'];
		$now   = self::with_average( $r['totals'][ $code ] ?? $none );
		$then  = $r['before'] ? self::with_average( $r['earlier'][ $code ] ?? $none ) : null;
		$names = array(
			'taken'     => __( 'Taken', 'handypay-payments' ),
			'returned'  => __( 'Refunded', 'handypay-payments' ),
			'net'       => __( 'After refunds', 'handypay-payments' ),
			'count'     => __( 'Payments', 'handypay-payments' ),
			'average'   => __( 'Average payment', 'handypay-payments' ),
			'customers' => __( 'Customers', 'handypay-payments' ),
		);
		$print = function ( $key, $value, $code ) { return in_array( $key, array( 'count', 'customers' ), true ) ? number_format_i18n( $value ) : Handypay_UI::money( $value, $code ); };

		echo '<div class="hpu-stack"><div class="hpu-kpis hpu-kpis--3">';
		foreach ( $names as $key => $name ) {
			$sub = $then ? self::change( $now[ $key ], $then[ $key ], $print( $key, $then[ $key ], $code ) ) : '';
			echo '<div class="hpu-card hpu-kpi"><div class="hpu-kpi__label">' . esc_html( $name ) . '</div><div class="hpu-kpi__value">' . esc_html( $print( $key, $now[ $key ], $code ) )
				. ( in_array( $key, array( 'count', 'customers' ), true ) ? '' : ' <small>' . esc_html( $code ) . '</small>' ) . '</div>' . ( $then ? '<div class="hpu-kpi__sub">' . esc_html( $sub ) . '</div>' : '' ) . '</div>';
		}
		echo '</div><p class="hpu-help">' . esc_html__( 'HandyPay fees are not taken off. A refund counts on the day of the payment it belongs to. Customers are counted by email address.', 'handypay-payments' ) . '</p></div>';

		if ( count( $r['totals'] ) < 2 ) {
			return;
		}
		echo '<section class="hpu-card"><div class="hpu-card__head"><h2>' . esc_html__( 'All currencies', 'handypay-payments' ) . '</h2></div><div class="hpu-card__body"><div class="hpu-tablewrap"><table class="hpu-table"><thead><tr><th>' . esc_html__( 'Currency', 'handypay-payments' ) . '</th>';
		foreach ( $names as $name ) {
			echo '<th class="is-end">' . esc_html( $name ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $r['totals'] as $other => $total ) {
			$total = self::with_average( $total );
			echo '<tr><td><a class="hpu-rowlink" href="' . esc_url( self::url( $asked + array( 'currency' => $other ) ) ) . '">' . esc_html( $other ) . '</a></td>';
			foreach ( $names as $key => $name ) {
				echo '<td class="is-end" data-label="' . esc_attr( $name ) . '"><span class="hpu-num">' . esc_html( $print( $key, $total[ $key ], $other ) ) . '</span></td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div></div></section>';
	}

	private static function with_average( array $total ) {
		return $total + array( 'average' => $total['count'] ? (int) round( $total['taken'] / $total['count'] ) : 0 );
	}

	/** "12% more, was $1,200.00". @param string $was The earlier figure, ready to read. */
	private static function change( $now, $before, $was ) {
		if ( ! $before ) {
			return $now ? __( 'Nothing in the period before', 'handypay-payments' ) : __( 'The same as before', 'handypay-payments' );
		}
		$pct = (int) round( ( $now - $before ) / $before * 100 );
		if ( 0 === $pct ) {
			return __( 'About the same as before', 'handypay-payments' );
		}
		/* translators: 1: percentage, 2: the earlier figure */
		return sprintf( $pct > 0 ? __( '%1$s more, was %2$s', 'handypay-payments' ) : __( '%1$s less, was %2$s', 'handypay-payments' ), number_format_i18n( abs( $pct ) ) . '%', $was );
	}

	/** The payments behind a figure, on the Payments screen. Dismissed ones are part of the figure. */
	private static function payments_url( array $r, array $more ) {
		return Handypay_Admin_Payments::url( array( 'range' => 'custom', 'from' => $r['from'], 'to' => $r['to'], 'dismissed' => 'all' ) + $more );
	}

	private function buttons_card( array $r ) {
		$rows = Handypay_Payments::by_button( array( 'currency' => $r['currency'], 'from' => $r['from'], 'to' => $r['to'] ) );
		/* translators: %s: currency code */
		echo '<section class="hpu-card"><div class="hpu-card__head"><div><h2>' . esc_html__( 'By payment button', 'handypay-payments' ) . '</h2><p class="hpu-card__sub">' . esc_html( sprintf( __( 'Most money first, in %s', 'handypay-payments' ), $r['currency'] ) ) . '</p></div></div>';
		if ( ! $rows ) {
			echo '<p class="hpu-card__body hpu-muted">' . esc_html__( 'Nobody has paid in this period yet.', 'handypay-payments' ) . '</p></section>';
			return;
		}
		echo '<div class="hpu-card__body"><div class="hpu-tablewrap"><table class="hpu-table"><thead><tr><th>' . esc_html__( 'Button', 'handypay-payments' ) . '</th><th class="is-end">' . esc_html__( 'Payments', 'handypay-payments' ) . '</th><th class="is-end">' . esc_html__( 'Taken', 'handypay-payments' ) . '</th><th class="is-end">' . esc_html__( 'After refunds', 'handypay-payments' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$id   = (int) $row['link_id'];
			$link = $id ? Handypay_Links_Db::find( $id ) : null;
			if ( $link ) {
				$name = '<a class="hpu-rowlink" href="' . esc_url( self::payments_url( $r, array( 'link' => $id ) ) ) . '">' . esc_html( $link['name'] ) . '</a>';
			} else {
				$name = '<span class="hpu-table__main">' . ( $id ? esc_html__( 'Deleted button', 'handypay-payments' ) : esc_html__( 'Without a saved button', 'handypay-payments' ) ) . '</span>' . ( $id ? '' : '<span class="hpu-table__sub">' . esc_html__( 'Placed with a shortcode, a block or a page builder', 'handypay-payments' ) . '</span>' );
			}
			echo '<tr><td>' . $name . '</td><td class="is-end" data-label="' . esc_attr__( 'Payments', 'handypay-payments' ) . '"><span class="hpu-num">' . esc_html( number_format_i18n( (int) $row['n'] ) ) . '</span></td><td class="is-end" data-label="' . esc_attr__( 'Taken', 'handypay-payments' ) . '">' . Handypay_UI::money_html( $row['taken'], $r['currency'] ) . '</td><td class="is-end" data-label="' . esc_attr__( 'After refunds', 'handypay-payments' ) . '">' . Handypay_UI::money_html( $row['taken'] - $row['returned'], $r['currency'] ) . '</td></tr>';
		}
		echo '</tbody></table></div></div></section>';
	}

	private function status_card( array $r, array $counts ) {
		echo '<section class="hpu-card"><div class="hpu-card__head"><div><h2>' . esc_html__( 'By status', 'handypay-payments' ) . '</h2><p class="hpu-card__sub">' . esc_html__( 'Every checkout that was started, in all currencies', 'handypay-payments' ) . '</p></div></div><dl class="hpu-card__body hpu-facts">';
		foreach ( array_keys( Handypay_Payments::groups() ) as $group ) {
			if ( $counts[ $group ] ) {
				echo '<dt>' . Handypay_UI::badge( $group, 'failed' === $group ? __( 'Failed or expired', 'handypay-payments' ) : null ) . '</dt><dd><a class="hpu-link hpu-num" href="' . esc_url( self::payments_url( $r, array( 'status' => $group ) ) ) . '">' . esc_html( number_format_i18n( $counts[ $group ] ) ) . '</a></dd>';
			}
		}
		echo '</dl></section>';
	}

	private function days_card( array $r ) {
		$days = self::best_days( $r['currency'], $r['from'], $r['to'] );
		if ( count( $days ) < 2 ) {
			return;
		}
		echo '<section class="hpu-card"><div class="hpu-card__head"><h2>' . esc_html__( 'Best days', 'handypay-payments' ) . '</h2></div><dl class="hpu-card__body hpu-facts hpu-facts--sums">';
		foreach ( $days as $day => $cents ) {
			echo '<dt>' . esc_html( wp_date( 'l, ' . get_option( 'date_format' ), date_create_immutable( $day, wp_timezone() )->getTimestamp() ) ) . '</dt><dd>' . Handypay_UI::money_html( $cents, $r['currency'] ) . '</dd>';
		}
		echo '</dl></section>';
	}
	// phpcs:enable

	// ── Export ──────────────────────────────────────────────────────────────

	/** The payments of the period as a CSV file. The Payments screen writes it, so both files look the same. */
	public function handle_export() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		check_admin_referer( 'handypay_export_report' );
		$period = self::period();
		wp_safe_redirect( Handypay_Admin_Payments::export_url( array( 'range' => 'custom', 'from' => $period['from'], 'to' => $period['to'], 'dismissed' => 'all' ) ) );
		exit;
	}
}
