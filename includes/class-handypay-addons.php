<?php
/**
 * Add-ons: the other HandyPay plugins and the mobile app, with their real
 * state on this site.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Addons {

	const MENU_SLUG = 'handypay-addons';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ), 30 );
	}

	public function menu() {
		add_submenu_page( Handypay_Dashboard::MENU_SLUG, __( 'HandyPay add-ons', 'handypay-payments' ), __( 'Add-ons', 'handypay-payments' ), 'manage_options', self::MENU_SLUG, array( $this, 'render' ) );
	}

	/** Plugins that work with this one. 'class' exists while the plugin runs, whatever its folder is called. */
	public static function ecosystem() {
		return array(
			array(
				'file'  => 'handypay-for-woocommerce/handypay-for-woocommerce.php',
				'class' => 'Handypay_WC_Admin',
				'name'  => 'HandyPay for WooCommerce',
				'icon'  => 'store',
				'desc'  => __( 'Take HandyPay payments at the WooCommerce checkout, one time or as a subscription.', 'handypay-payments' ),
				'open'  => admin_url( 'admin.php?page=wc-settings&tab=checkout&section=handypay' ),
				'get'   => 'https://wordpress.org/plugins/handypay-for-woocommerce/',
				'needs' => class_exists( 'WooCommerce' ) ? '' : __( 'Needs WooCommerce, which is not active on this site.', 'handypay-payments' ),
			),
			array(
				'file'  => 'handypay-bookings/handypay-bookings.php',
				'class' => 'Hpb_Admin',
				'name'  => 'HandyPay Bookings',
				'icon'  => 'calendar',
				'desc'  => __( 'Customers pick a service and a time, and pay a deposit or the full price.', 'handypay-payments' ),
				'open'  => admin_url( 'admin.php?page=hpb' ),
				'get'   => 'https://handypay.me',
				'needs' => '',
			),
			array(
				'file'  => 'handypay-pro/handypay-pro.php',
				'class' => 'Handypay_Pro',
				'name'  => 'HandyPay Pro',
				'icon'  => 'plan',
				'desc'  => __( 'Your logo, colours and footer on the payment pages of this website.', 'handypay-payments' ),
				'open'  => admin_url( 'admin.php?page=handypay-pro-branding' ),
				'get'   => 'https://handypay.me',
				'needs' => '',
			),
		);
	}

	// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Handypay_UI returns escaped markup; everything else is escaped where it is printed.

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$installed = get_plugins();
		Handypay_UI::page_start( __( 'Add-ons', 'handypay-payments' ), __( 'More from HandyPay. They all use the account this site is connected to.', 'handypay-payments' ), '', array( 'narrow' => true ) );
		echo '<section class="hpu-card"><ul class="hpu-card__body hpu-rows">';
		foreach ( self::ecosystem() as $p ) {
			$badge = '';
			if ( class_exists( $p['class'] ) || is_plugin_active( $p['file'] ) ) {
				$badge  = Handypay_UI::badge( 'active' );
				$action = Handypay_UI::button( __( 'Open', 'handypay-payments' ), array( 'href' => $p['open'], 'size' => 'sm' ) );
			} elseif ( isset( $installed[ $p['file'] ] ) ) {
				$badge  = Handypay_UI::badge( 'inactive', __( 'Installed, not active', 'handypay-payments' ) );
				$action = current_user_can( 'activate_plugin', $p['file'] ) ? Handypay_UI::button( __( 'Activate', 'handypay-payments' ), array( 'href' => wp_nonce_url( admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( $p['file'] ) ), 'activate-plugin_' . $p['file'] ), 'size' => 'sm', 'variant' => 'primary' ) ) : '';
			} else {
				$action = Handypay_UI::button( __( 'Get it', 'handypay-payments' ), array( 'href' => $p['get'], 'size' => 'sm', 'new_tab' => true ) );
			}
			echo '<li>' . Handypay_UI::icon( $p['icon'], 20 ) . '<div><strong>' . esc_html( $p['name'] ) . '</strong> ' . $badge . '<p class="hpu-muted">' . esc_html( $p['desc'] ) . '</p>' . ( $p['needs'] ? '<p class="hpu-help">' . esc_html( $p['needs'] ) . '</p>' : '' ) . '</div>' . $action . '</li>';
		}
		echo '</ul></section><section class="hpu-card"><div class="hpu-card__head"><div><h2>' . esc_html__( 'HandyPay on your phone', 'handypay-payments' ) . '</h2><p class="hpu-card__sub">' . esc_html__( 'See sales, send payment links and get paid on the go.', 'handypay-payments' ) . '</p></div><div class="hpu-actions">'
			. Handypay_UI::button( __( 'App Store', 'handypay-payments' ), array( 'href' => apply_filters( 'handypay_ios_app_url', 'https://apps.apple.com/app/handypay/id6751820310' ), 'size' => 'sm', 'new_tab' => true ) )
			. Handypay_UI::button( __( 'Google Play', 'handypay-payments' ), array( 'href' => apply_filters( 'handypay_android_app_url', 'https://play.google.com/store/apps/details?id=com.handypay.mobile' ), 'size' => 'sm', 'new_tab' => true ) ) . '</div></div></section>';
		Handypay_UI::page_end();
	}
	// phpcs:enable
}
