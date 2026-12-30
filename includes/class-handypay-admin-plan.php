<?php
/**
 * Plan: what HandyPay costs, about how much that was lately, and where to
 * change it.
 *
 * Plans are bought and enforced at HandyPay, and the API does not say which one
 * a merchant is on. So this screen compares them and never claims to know.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Admin_Plan {

	const MENU_SLUG = 'handypay-plan';

	/** Days the fee estimate looks back, today included. */
	const DAYS = 30;

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 16 );
		add_action( 'admin_post_handypay_refresh_plan', array( $this, 'handle_refresh_plan' ) );
	}

	public function register_menu() {
		add_submenu_page( Handypay_Settings::PARENT_SLUG, __( 'HandyPay plan', 'handypay-payments' ), __( 'Plan', 'handypay-payments' ), 'manage_options', self::MENU_SLUG, array( $this, 'render_page' ) );
	}

	/** "Refresh status" of version 1.2 and older, pressed on a page that was still open during the update. */
	public function handle_refresh_plan() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		check_admin_referer( 'handypay_refresh_plan' );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG ) );
		exit;
	}

	// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Handypay_UI returns escaped markup; everything else is escaped where it is printed.

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		Handypay_UI::page_start(
			__( 'Plan', 'handypay-payments' ),
			__( 'What HandyPay costs. Your own plan is shown, and changed, in the HandyPay portal.', 'handypay-payments' ),
			Handypay_UI::button( __( 'See my plan', 'handypay-payments' ), array( 'href' => Handypay_Plan::manage_url(), 'variant' => 'primary', 'new_tab' => true ) )
		);
		echo '<div class="hpu-plans">';
		foreach ( Handypay_Plan::plans() as $key => $plan ) {
			$this->plan_card( $key, $plan );
		}
		echo '</div>';
		$this->estimate_card();
		$this->branding_card();
		Handypay_UI::page_end();
	}

	/** "US$14.99", without cents when there are none. */
	private static function dollars( $cents ) {
		return 'US$' . number_format_i18n( $cents / 100, $cents % 100 ? 2 : 0 );
	}

	private function plan_card( $key, array $plan ) {
		echo '<section class="hpu-card hpu-plan"><h2>' . esc_html( $plan['name'] ) . '</h2><p class="hpu-kpi__value">' . esc_html( self::dollars( $plan['monthly'] ) ) . ' <small>' . esc_html__( 'a month', 'handypay-payments' ) . '</small></p><p class="hpu-muted">'
			/* translators: %s: price, for example "US$149" */
			. ( $plan['yearly'] ? esc_html( sprintf( __( 'or %s a year', 'handypay-payments' ), self::dollars( $plan['yearly'] ) ) ) : esc_html__( 'No monthly cost', 'handypay-payments' ) )
			/* translators: %s: fee, for example "4.9% + US$0.40" */
			. '</p><p><strong>' . esc_html( Handypay_Plan::format_rate( $plan['rate'] ) ) . '</strong><br><span class="hpu-muted">' . esc_html__( 'for each payment', 'handypay-payments' ) . '</span></p><ul class="hpu-ticks">';
		foreach ( $plan['gives'] as $line ) {
			echo '<li>' . Handypay_UI::icon( 'check', 14 ) . '<span>' . esc_html( $line ) . '</span></li>';
		}
		echo '</ul>';
		if ( 'free' !== $key ) {
			/* translators: %s: name of a plan */
			echo Handypay_UI::button( sprintf( __( 'Choose %s', 'handypay-payments' ), $plan['name'] ), array( 'href' => Handypay_Plan::upgrade_url(), 'new_tab' => true ) );
		}
		echo '</section>';
	}

	/** HandyPay fees for this site's real sales, worked out from the public rates. */
	private function estimate_card() {
		$plans  = Handypay_Plan::plans();
		$totals = Handypay_Payments::totals( array( 'live' => 1, 'from' => Handypay_Payments::day( 1 - self::DAYS ), 'to' => Handypay_Payments::day() ) );
		echo '<section class="hpu-card"><div class="hpu-card__head"><div><h2>' . esc_html__( 'Estimated fees, last 30 days', 'handypay-payments' ) . '</h2><p class="hpu-card__sub">'
			. esc_html__( 'Worked out from the rates above and the real payments taken with the buttons on this website. The exact fees are in the HandyPay portal.', 'handypay-payments' ) . '</p></div></div>';
		if ( ! $totals ) {
			echo Handypay_UI::empty_state( 'chart', __( 'No real payments in the last 30 days', 'handypay-payments' ), __( 'Once customers pay on this website, you can compare here what each plan would cost you.', 'handypay-payments' ) ) . '</section>';
			return;
		}
		$heads = array(
			__( 'Payments', 'handypay-payments' ),
			__( 'Taken', 'handypay-payments' ),
			__( 'On Free or Brand', 'handypay-payments' ),
			__( 'On Pro', 'handypay-payments' ),
		);
		echo '<div class="hpu-card__body hpu-stack"><div class="hpu-tablewrap"><table class="hpu-table"><thead><tr><th>' . esc_html__( 'Currency', 'handypay-payments' ) . '</th>';
		foreach ( $heads as $head ) {
			echo '<th class="is-end">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $totals as $code => $total ) {
			$cells = array( esc_html( number_format_i18n( $total['count'] ) ), esc_html( Handypay_UI::money( $total['taken'], $code ) ) );
			foreach ( array( 'free', 'pro' ) as $key ) {
				/* translators: %s: amount of money */
				$cells[] = esc_html( sprintf( __( 'about %s', 'handypay-payments' ), Handypay_UI::money( Handypay_Plan::estimate_cents( $total['taken'], $total['count'], $code, $plans[ $key ]['rate'] ), $code ) ) )
					. ( 'USD' === $code ? '' : '<span class="hpu-table__sub">' . esc_html__( 'plus the fixed part', 'handypay-payments' ) . '</span>' );
			}
			echo '<tr><td><span class="hpu-table__main">' . esc_html( $code ) . '</span></td>';
			foreach ( $cells as $i => $cell ) {
				echo '<td class="is-end" data-label="' . esc_attr( $heads[ $i ] ) . '"><span class="hpu-num">' . $cell . '</span></td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div><p class="hpu-help">';
		if ( array_diff_key( $totals, array( 'USD' => 1 ) ) ) {
			/* translators: %s: amount, for example "US$0.40" */
			echo esc_html( sprintf( __( 'The fixed part of %s for each payment is changed into the currency of the payment at the rate of that day, so it is not added to other currencies here.', 'handypay-payments' ), 'US$' . number_format( $plans['free']['rate']['flat_cents'] / 100, 2 ) ) ) . ' ';
		}
		$less = $plans['free']['rate']['pct'] - $plans['pro']['rate']['pct'];
		if ( $less > 0 && $plans['free']['rate']['flat_cents'] === $plans['pro']['rate']['flat_cents'] ) {
			/* translators: 1: percentage, 2: amount of sales, 3: price of Pro */
			echo esc_html( sprintf( __( 'Pro takes %1$s less of every payment. That makes up for its price of %3$s once you sell for about %2$s a month, over all your channels together.', 'handypay-payments' ), round( $less, 2 ) . '%', self::dollars( (int) ( ceil( $plans['pro']['monthly'] / $less ) * 100 ) ), self::dollars( $plans['pro']['monthly'] ) ) );
		}
		echo '</p></div></section>';
	}

	/** The look of the payment pages on this website comes with the HandyPay Pro add-on. */
	private function branding_card() {
		$installed = class_exists( 'Handypay_Pro' );
		echo '<section class="hpu-card"><div class="hpu-card__head"><div><h2>' . esc_html__( 'Your brand on payment pages', 'handypay-payments' ) . '</h2><p class="hpu-card__sub">'
			. ( $installed ? esc_html__( 'HandyPay Pro is installed. Set the logo, colours and footer of the payment pages on this website.', 'handypay-payments' ) : esc_html__( 'Payment pages on this website can carry your logo, colours and footer with the HandyPay Pro add-on. It is a separate plugin from HandyPay.', 'handypay-payments' ) )
			. '</p></div>' . Handypay_UI::button( $installed ? __( 'Open branding', 'handypay-payments' ) : __( 'About add-ons', 'handypay-payments' ), array( 'href' => admin_url( 'admin.php?page=' . ( $installed ? 'handypay-pro-branding' : 'handypay-addons' ) ) ) ) . '</div></section>';
	}
	// phpcs:enable
}
