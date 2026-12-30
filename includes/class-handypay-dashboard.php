<?php
/**
 * Overview: the first HandyPay screen. How the site is selling, what needs
 * attention, and what to do next.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Dashboard {

	const MENU_SLUG = 'handypay';

	/** Period => number of days, today included. */
	const PERIODS = array( '7d' => 7, '30d' => 30, '90d' => 90, '12m' => 365 );

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 5 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
	}

	public function register_menu() {
		add_menu_page( __( 'HandyPay', 'handypay-payments' ), __( 'HandyPay', 'handypay-payments' ), 'manage_options', self::MENU_SLUG, array( $this, 'render_page' ), 'dashicons-money-alt', 56 );
		add_submenu_page( self::MENU_SLUG, __( 'HandyPay overview', 'handypay-payments' ), __( 'Overview', 'handypay-payments' ), 'manage_options', self::MENU_SLUG, array( $this, 'render_page' ) );
	}

	private static function period() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which figures to show.
		$period = isset( $_GET['period'] ) ? sanitize_key( wp_unslash( $_GET['period'] ) ) : '30d';
		return isset( self::PERIODS[ $period ] ) ? $period : '30d';
	}

	/** The currency most payments came in, or the default for a site without sales. */
	private static function main_currency() {
		$all = Handypay_Payments::totals();
		return $all ? key( $all ) : Handypay_Settings::default_currency();
	}

	public function assets( $hook ) {
		if ( 'toplevel_page_' . self::MENU_SLUG !== $hook ) {
			return;
		}
		$days = self::PERIODS[ self::period() ];
		self::chart( Handypay_Payments::series( array(), self::main_currency(), Handypay_Payments::day( 1 - $days ), Handypay_Payments::day() ), self::main_currency() );
	}

	/** Load the chart script with its figures. Shared with Reports. */
	public static function chart( array $series, $currency ) {
		$labels = array();
		foreach ( array_keys( $series['points'] ) as $key ) {
			$time     = date_create_immutable( 'month' === $series['unit'] ? $key . '-01' : $key, wp_timezone() );
			$labels[] = wp_date( 'month' === $series['unit'] ? 'M Y' : 'j M', $time->getTimestamp() );
		}
		wp_enqueue_script( 'handypay-chartjs', HANDYPAY_PLUGIN_URL . 'assets/vendor/chart.umd.js', array(), '4.5.1', true );
		wp_enqueue_script( 'handypay-chart', HANDYPAY_PLUGIN_URL . 'assets/js/handypay-chart.js', array( 'handypay-chartjs' ), HANDYPAY_VERSION, true );
		wp_localize_script(
			'handypay-chart',
			'HandypayChart',
			array(
				'labels'   => $labels,
				'values'   => array_map( function ( $cents ) { return round( $cents / 100, 2 ); }, array_values( $series['points'] ) ),
				'symbol'   => Handypay_Settings::currency_symbol( $currency ),
				'currency' => $currency,
			)
		);
	}

	/** Chart card with the same figures as a table for screen readers. */
	public static function chart_card( $title, $sub, $has_data, $empty ) {
		echo '<section class="hpu-card"><div class="hpu-card__head"><div><h2>' . esc_html( $title ) . '</h2><p class="hpu-card__sub">' . esc_html( $sub ) . '</p></div></div><div class="hpu-card__body">';
		if ( $has_data ) {
			echo '<div style="position:relative;height:260px"><canvas id="handypay-revenue-chart" role="img" aria-label="' . esc_attr( $title . '. ' . $sub ) . '"></canvas></div>';
		} else {
			echo '<div class="hpu-empty"><span class="hpu-empty__icon">' . Handypay_UI::icon( 'chart', 20 ) . '</span><p>' . esc_html( $empty ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static icon.
		}
		echo '</div></section>';
	}

	// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Handypay_UI returns escaped markup; everything else is escaped where it is printed.

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$connected = '' !== (string) Handypay_Settings::active_api_key();
		$new       = Handypay_UI::button( __( 'New payment button', 'handypay-payments' ), array( 'href' => admin_url( 'admin.php?page=' . Handypay_Admin_Links::MENU_SLUG . '&action=new' ), 'variant' => 'primary', 'icon' => 'plus' ) );
		Handypay_UI::page_start(
			__( 'Overview', 'handypay-payments' ),
			__( 'Payments taken on this website. Sales from all your channels are in the <a href="https://merchant.handypay.me/dashboard" target="_blank" rel="noopener">HandyPay portal</a>.', 'handypay-payments' ),
			$connected ? $new : ''
		);

		if ( ! $connected ) {
			echo '<section class="hpu-card">' . Handypay_UI::empty_state(
				'link',
				__( 'Connect HandyPay to take payments', 'handypay-payments' ),
				Handypay_Settings::key_unreadable() ? Handypay_Settings::unreadable_text() : Handypay_Settings::connect_hint(),
				Handypay_UI::button( __( 'Connect HandyPay', 'handypay-payments' ), array( 'href' => Handypay_Settings::connect_url( 'handypay-setup' ), 'variant' => 'primary' ) )
			) . '</section>';
			Handypay_UI::page_end();
			return;
		}

		$account = Handypay_Service_Hub::account_summary();
		$this->account_notice( $account, Handypay_Service_Hub::account_state() );
		$this->figures();

		$recent = Handypay_Payments::rows( array(), 6 );
		echo '<div class="hpu-cols"><section class="hpu-card"><div class="hpu-card__head"><h2>' . esc_html__( 'Recent payments', 'handypay-payments' ) . '</h2>'
			. ( $recent ? Handypay_UI::button( __( 'View all', 'handypay-payments' ), array( 'href' => admin_url( 'admin.php?page=' . Handypay_Admin_Payments::MENU_SLUG ), 'size' => 'sm' ) ) : '' ) . '</div>';
		if ( $recent ) {
			echo '<div class="hpu-card__body"><div class="hpu-tablewrap"><table class="hpu-table"><thead><tr><th>' . esc_html__( 'Payment', 'handypay-payments' ) . '</th><th>' . esc_html__( 'Status', 'handypay-payments' ) . '</th><th class="is-end">' . esc_html__( 'Amount', 'handypay-payments' ) . '</th></tr></thead><tbody>';
			foreach ( $recent as $row ) {
				echo '<tr><td><a class="hpu-rowlink" href="' . esc_url( admin_url( 'admin.php?page=' . Handypay_Admin_Payments::MENU_SLUG . '&payment=' . (int) $row['id'] ) ) . '">' . esc_html( $row['description'] ? $row['description'] : __( 'Payment', 'handypay-payments' ) ) . '</a>'
					. '<span class="hpu-table__sub">' . esc_html( ( $row['customer_email'] ? $row['customer_email'] : __( 'No email', 'handypay-payments' ) ) . ' · ' . Handypay_UI::when( $row['created_at'] ) ) . '</span></td>'
					. '<td data-label="' . esc_attr__( 'Status', 'handypay-payments' ) . '">' . Handypay_UI::badge( Handypay_Payments::state( $row ) ) . '</td>'
					. '<td class="is-end" data-label="' . esc_attr__( 'Amount', 'handypay-payments' ) . '">' . Handypay_UI::money_html( $row['amount_cents'], $row['currency'] ) . '</td></tr>';
			}
			echo '</tbody></table></div></div>';
		} else {
			echo Handypay_UI::empty_state( 'payments', __( 'No payments yet', 'handypay-payments' ), __( 'Create a payment button, put it on a page or share its link, and payments appear here.', 'handypay-payments' ), $new );
		}
		echo '</section><div class="hpu-stack">';
		$this->next_steps( $recent );
		$this->bank_card( $account );
		$this->service_card();
		echo '</div></div>';
		Handypay_UI::page_end();
	}

	/** Something HandyPay stopped on the account comes before every figure. */
	private function account_notice( $account, $state ) {
		if ( ! $account && in_array( $state, array( 'unfinished', 'refused', 'unreachable' ), true ) ) {
			echo Handypay_UI::notice( 'danger', esc_html( Handypay_Service_Hub::state_text( $state ) ), Handypay_UI::button( __( 'Open Settings', 'handypay-payments' ), array( 'href' => Handypay_Settings::tab_url(), 'size' => 'sm' ) ) );
		}
		if ( ! $account || Handypay_Settings::is_test_mode() ) {
			return;
		}
		$open = Handypay_UI::button( __( 'See what is needed', 'handypay-payments' ), array( 'href' => 'https://merchant.handypay.me/dashboard', 'size' => 'sm', 'new_tab' => true ) );
		if ( false === ( $account['charges_enabled'] ?? null ) ) {
			echo Handypay_UI::notice( 'danger', __( '<strong>Your HandyPay account cannot take card payments right now.</strong> Customers on this site may see an error when they pay.', 'handypay-payments' ), $open );
		} elseif ( false === ( $account['payouts_enabled'] ?? null ) ) {
			echo Handypay_UI::notice( 'warning', __( '<strong>Payouts to your bank are paused.</strong> You can still take payments; the money waits in your HandyPay balance.', 'handypay-payments' ), $open );
		}
	}

	private function figures() {
		$period   = self::period();
		$days     = self::PERIODS[ $period ];
		$currency = self::main_currency();
		$filter   = array( 'from' => Handypay_Payments::day( 1 - $days ), 'to' => Handypay_Payments::day() );
		$now      = Handypay_Payments::totals( $filter );
		// The period before, up to the same time of day, so a morning is not compared with a full day.
		$before = Handypay_Payments::totals( array( 'from' => Handypay_Payments::day( 1 - 2 * $days ), 'until' => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
		$none   = array( 'taken' => 0, 'returned' => 0, 'net' => 0, 'count' => 0, 'customers' => 0 );
		$a      = $now[ $currency ] ?? $none;
		$b      = $before[ $currency ] ?? $none;
		$count  = array_sum( array_column( $now, 'count' ) );

		$names = array( '7d' => __( '7 days', 'handypay-payments' ), '30d' => __( '30 days', 'handypay-payments' ), '90d' => __( '90 days', 'handypay-payments' ), '12m' => __( '12 months', 'handypay-payments' ) );
		$tabs  = array();
		foreach ( $names as $key => $name ) {
			$tabs[ $key ] = array( $name, admin_url( 'admin.php?page=' . self::MENU_SLUG . '&period=' . $key ) );
		}
		echo '<div class="hpu-stack"><div class="hpu-toolbar">' . Handypay_UI::tabs( $tabs, $period, __( 'Period', 'handypay-payments' ) );
		$others = array_diff_key( $now, array( $currency => 1 ) );
		if ( $others ) {
			$list = array();
			foreach ( $others as $code => $t ) {
				$list[] = Handypay_UI::money( $t['taken'], $code ) . ' ' . $code;
			}
			/* translators: %s: amounts in other currencies */
			echo '<span class="hpu-muted">' . esc_html( sprintf( __( 'Also taken: %s', 'handypay-payments' ), implode( ', ', $list ) ) ) . '</span>';
		}
		echo '</div><div class="hpu-kpis">';
		$this->kpi( __( 'Revenue', 'handypay-payments' ), Handypay_UI::money( $a['taken'], $currency ), $currency, self::change( $a['taken'], $b['taken'] ) );
		/* translators: %s: amount */
		$this->kpi( __( 'After refunds', 'handypay-payments' ), Handypay_UI::money( $a['net'], $currency ), $currency, $a['returned'] ? sprintf( __( '%s refunded', 'handypay-payments' ), Handypay_UI::money( $a['returned'], $currency ) ) : __( 'No refunds', 'handypay-payments' ) );
		$this->kpi( __( 'Payments', 'handypay-payments' ), number_format_i18n( $count ), '', self::change( $count, array_sum( array_column( $before, 'count' ) ) ) );
		$this->kpi( __( 'Average payment', 'handypay-payments' ), $a['count'] ? Handypay_UI::money( (int) round( $a['taken'] / $a['count'] ), $currency ) : '-', $a['count'] ? $currency : '', '' );
		echo '</div>';
		/* translators: %s: currency code */
		self::chart_card( __( 'Revenue', 'handypay-payments' ), sprintf( __( 'Paid in %s, before refunds and fees', 'handypay-payments' ), $currency ), $a['taken'] > 0, __( 'No revenue in this period yet.', 'handypay-payments' ) );
		echo '</div>';
	}

	private function kpi( $label, $value, $unit, $sub ) {
		echo '<div class="hpu-card hpu-kpi"><div class="hpu-kpi__label">' . esc_html( $label ) . '</div><div class="hpu-kpi__value">' . esc_html( $value ) . ( $unit ? ' <small>' . esc_html( $unit ) . '</small>' : '' ) . '</div><div class="hpu-kpi__sub">' . esc_html( $sub ? $sub : "\u{00a0}" ) . '</div></div>';
	}

	/** "12% more than the period before", in words. */
	private static function change( $now, $before ) {
		if ( ! $before ) {
			return $now ? __( 'Nothing in the period before', 'handypay-payments' ) : '';
		}
		$pct = (int) round( ( $now - $before ) / $before * 100 );
		if ( 0 === $pct ) {
			return __( 'Same as the period before', 'handypay-payments' );
		}
		/* translators: %s: percentage */
		return sprintf( $pct > 0 ? __( '%s more than the period before', 'handypay-payments' ) : __( '%s less than the period before', 'handypay-payments' ), number_format_i18n( abs( $pct ) ) . '%' );
	}

	/** What is left to set up. Gone once everything is done. */
	private function next_steps( array $recent ) {
		$paid  = $recent && Handypay_Payments::count( array( 'status' => 'paid' ) ) > 0;
		$ready = 'ok' === Handypay_Webhook_Setup::state( Handypay_Webhook_Setup::active_mode() )['status'];
		$steps = array(
			array( true, __( 'Connect HandyPay', 'handypay-payments' ), '' ),
			array( $ready, __( 'Set up payment confirmations', 'handypay-payments' ), admin_url( 'admin.php?page=' . Handypay_Settings::MENU_SLUG ) ),
			array( Handypay_Links_Db::count_all() > 0, __( 'Create a payment button', 'handypay-payments' ), admin_url( 'admin.php?page=' . Handypay_Admin_Links::MENU_SLUG . '&action=new' ) ),
			array( $paid, __( 'Get your first payment', 'handypay-payments' ), '' ),
		);
		$done = count( array_filter( array_column( $steps, 0 ) ) );
		if ( $done === count( $steps ) ) {
			return;
		}
		/* translators: 1: steps done, 2: number of steps */
		echo '<section class="hpu-card"><div class="hpu-card__head"><h2>' . esc_html__( 'Get started', 'handypay-payments' ) . '</h2><span class="hpu-muted">' . esc_html( sprintf( __( '%1$d of %2$d', 'handypay-payments' ), $done, count( $steps ) ) ) . '</span></div><ul class="hpu-card__body hpu-steps">';
		foreach ( $steps as $step ) {
			echo '<li class="' . ( $step[0] ? 'is-done' : '' ) . '"><span class="hpu-steps__mark">' . ( $step[0] ? Handypay_UI::icon( 'check', 12 ) : '' ) . '</span>'
				. ( ! $step[0] && $step[2] ? '<a class="hpu-link" href="' . esc_url( $step[2] ) . '">' . esc_html( $step[1] ) . '</a>' : '<span>' . esc_html( $step[1] ) . '</span>' )
				. ( $step[0] ? '<span class="hpu-sr">' . esc_html__( '(done)', 'handypay-payments' ) . '</span>' : '' ) . '</li>';
		}
		echo '</ul></section>';
	}

	private function bank_card( $account ) {
		echo '<section class="hpu-card"><div class="hpu-card__head"><h2>' . esc_html__( 'Payout account', 'handypay-payments' ) . '</h2></div><div class="hpu-card__body hpu-stack">';
		if ( null === $account ) {
			echo '<p class="hpu-muted">' . esc_html__( 'HandyPay did not answer just now. Your payout account is in the portal.', 'handypay-payments' ) . '</p>';
		} elseif ( $account['bank'] ) {
			echo '<p><strong>' . esc_html( $account['bank']['bankName'] ?? __( 'Bank account', 'handypay-payments' ) ) . '</strong><br><span class="hpu-muted">' . esc_html( trim( '•••• ' . ( $account['bank']['last4'] ?? '' ) . ' ' . ( $account['bank']['currency'] ?? '' ) ) ) . '</span></p>';
		} else {
			echo '<p>' . esc_html__( 'No bank account yet, so payouts cannot reach you.', 'handypay-payments' ) . '</p>';
		}
		echo '<div class="hpu-actions">' . Handypay_UI::button( __( 'Balance and payouts', 'handypay-payments' ), array( 'href' => 'https://merchant.handypay.me/dashboard/payouts', 'size' => 'sm', 'new_tab' => true ) )
			. Handypay_UI::button( $account && $account['bank'] ? __( 'Change bank', 'handypay-payments' ) : __( 'Add bank', 'handypay-payments' ), array( 'href' => Handypay_Service_Hub::BANK_SETTINGS_URL, 'size' => 'sm', 'new_tab' => true ) ) . '</div></div></section>';
	}

	private function service_card() {
		$status = Handypay_Service_Hub::system_status();
		$words  = array( 'ok' => array( __( 'All systems working', 'handypay-payments' ), 'success' ), 'degraded' => array( __( 'Some problems reported', 'handypay-payments' ), 'warning' ) );
		$word   = $words[ $status['state'] ] ?? array( __( 'Not known right now', 'handypay-payments' ), '' );
		echo '<section class="hpu-card"><div class="hpu-card__head"><h2>' . esc_html__( 'Help', 'handypay-payments' ) . '</h2>' . Handypay_UI::badge( '', $word[0], $word[1] ) . '</div><div class="hpu-card__body"><p class="hpu-muted">'
			. wp_kses( sprintf( /* translators: %s: email link */ __( 'Questions? Write to %s or use the Feedback button on any HandyPay screen.', 'handypay-payments' ), '<a class="hpu-link" href="mailto:' . Handypay_Service_Hub::SUPPORT_EMAIL . '">' . Handypay_Service_Hub::SUPPORT_EMAIL . '</a>' ), array( 'a' => array( 'href' => true, 'class' => true ) ) )
			. '</p><p style="margin-top:8px"><a class="hpu-link" href="' . esc_url( Handypay_Service_Hub::CHANGELOG_PAGE_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'What is new', 'handypay-payments' ) . '</a> · <a class="hpu-link" href="' . esc_url( Handypay_Service_Hub::STATUS_PAGE_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'System status', 'handypay-payments' ) . '</a></p></div></section>';
	}
	// phpcs:enable
}
