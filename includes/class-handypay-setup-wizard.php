<?php
/**
 * First-run setup: connect, choose the look of the button, create a button.
 *
 * On activation we set a one-time redirect flag; the merchant lands here. Every
 * step comes back to this page, which always opens the first one not done yet.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Setup_Wizard {

	const MENU_SLUG     = 'handypay-setup';
	const REDIRECT_FLAG = 'handypay_do_setup_redirect';

	/** 1 once the merchant has settled on a button look here, the standard one included. */
	const LOOK_OPTION = 'handypay_setup_look';

	/** The settings asked for in step 2. */
	const LOOK_FIELDS = array( 'button_text', 'button_bg', 'button_text_color' );

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_page' ) );
		add_action( 'admin_init', array( $this, 'maybe_redirect' ) );
		add_action( 'admin_post_handypay_setup_look', array( $this, 'handle_look' ) );
	}

	/** Called from the activation hook. */
	public static function arm_redirect() {
		set_transient( self::REDIRECT_FLAG, 1, 60 );
	}

	/** Hidden admin page (accessible by URL, not shown in any menu). */
	public function register_page() {
		$hook = add_submenu_page(
			'', // no parent → not in the menu
			__( 'HandyPay Setup', 'handypay-payments'),
			__( 'HandyPay Setup', 'handypay-payments'),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render' )
		);
		// Hidden pages (empty parent) leave WP's $title global unset, which trips a
		// strip_tags(null) deprecation in admin-header.php on PHP 8.1+. Set it early.
		if ( $hook ) {
			add_action(
				"load-{$hook}",
				static function () {
					$GLOBALS['title'] = __( 'HandyPay Setup', 'handypay-payments' );
				}
			);
		}
	}

	public function maybe_redirect() {
		if ( ! get_transient( self::REDIRECT_FLAG ) ) {
			return;
		}
		delete_transient( self::REDIRECT_FLAG );

		// Don't hijack bulk activations, AJAX, or non-admins.
		if ( wp_doing_ajax() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( isset( $_GET['activate-multi'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG ) );
		exit;
	}

	/** admin-post.php handler for "Save and continue" in step 2. */
	public function handle_look() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		check_admin_referer( 'handypay_setup_look' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Handypay_Settings::sanitize() runs on every save of this option.
		$input = isset( $_POST[ Handypay_Settings::OPTION_NAME ] ) ? (array) wp_unslash( $_POST[ Handypay_Settings::OPTION_NAME ] ) : array();
		$input = array_intersect_key( $input, array_flip( self::LOOK_FIELDS ) );
		$new   = Handypay_Settings::sanitize_color( $input['button_bg'] ?? '' );
		if ( '' !== $new && strtolower( $new ) !== strtolower( (string) Handypay_Settings::get( 'button_bg' ) ) ) {
			// Pointing at the button darkens it a little, whatever its colour. #abc is short for #aabbcc.
			$hex = preg_replace( '/^#(.)(.)(.)$/', '#$1$1$2$2$3$3', $new );
			$input['button_hover_bg'] = '#' !== $hex[0] ? $new : vsprintf( '#%02x%02x%02x', array_map( function ( $part ) { return (int) round( hexdec( $part ) * 0.82 ); }, str_split( substr( $hex, 1 ), 2 ) ) );
		}
		$input['_fields'] = implode( ',', array_keys( $input ) );
		update_option( Handypay_Settings::OPTION_NAME, $input );
		update_option( self::LOOK_OPTION, 1, false );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG ) );
		exit;
	}

	/** The look was chosen here, or changed in Settings. */
	private static function has_look() {
		if ( get_option( self::LOOK_OPTION ) ) {
			return true;
		}
		$defaults = Handypay_Settings::defaults();
		foreach ( self::LOOK_FIELDS as $key ) {
			if ( (string) Handypay_Settings::get( $key, $defaults[ $key ] ) !== (string) $defaults[ $key ] ) {
				return true;
			}
		}
		return false;
	}

	// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Handypay_UI and the field helpers of Handypay_Settings return escaped markup; everything else is escaped where it is printed.

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$test     = Handypay_Settings::is_test_mode();
		$in_shop  = class_exists( 'Handypay_WC_Gateway' ) && self::is_in_shop();
		$buttons  = Handypay_Links_Db::count_all() > 0;
		$overview = admin_url( 'admin.php?page=' . Handypay_Dashboard::MENU_SLUG );
		$steps    = array(
			array(
				'done'  => '' !== (string) Handypay_Settings::active_api_key() && ! Handypay_Settings::key_unreadable(),
				'title' => __( 'Connect your HandyPay account', 'handypay-payments' ),
				'text'  => Handypay_Settings::key_unreadable() ? Handypay_Settings::unreadable_text() : Handypay_Settings::connect_hint(),
				'body'  => array( $this, 'connect_step' ),
				'after' => $test ? __( 'Connected in test mode: only test cards work until you go live.', 'handypay-payments' ) : __( 'Connected.', 'handypay-payments' ),
				'link'  => Handypay_Settings::tab_url(),
			),
			array(
				'done'  => self::has_look(),
				'title' => __( 'Choose how your button looks', 'handypay-payments' ),
				'text'  => __( 'This is the button your customers press to pay.', 'handypay-payments' ),
				'body'  => array( $this, 'look_step' ),
				'after' => __( 'Saved. Font and size are in Settings too.', 'handypay-payments' ),
				'link'  => Handypay_Settings::tab_url( 'button' ),
			),
			array(
				'done'  => $buttons || $in_shop,
				'title' => __( 'Create your first payment button', 'handypay-payments' ),
				'text'  => __( 'Give it a name and a price. You get a payment page to share, and a button for any page of your site.', 'handypay-payments' ),
				'body'  => array( $this, 'button_step' ),
				'after' => $buttons ? __( 'Your first button is ready.', 'handypay-payments' ) : __( 'Not needed: HandyPay is switched on at your WooCommerce checkout.', 'handypay-payments' ),
				'link'  => $buttons ? admin_url( 'admin.php?page=' . Handypay_Admin_Links::MENU_SLUG ) : self::shop_url(),
			),
		);
		$done = array_column( $steps, 'done' );
		$open = array_search( false, $done, true );

		// All steps done does not mean that HandyPay takes payments for this account yet.
		$account = false === $open ? Handypay_Service_Hub::account_state() : '';
		$problem = Handypay_Service_Hub::state_text( $account );
		if ( false !== $open ) {
			$title = __( 'Set up HandyPay', 'handypay-payments' );
			/* translators: 1: steps done, 2: number of steps */
			$text = sprintf( __( 'Three short steps. %1$d of %2$d done.', 'handypay-payments' ), count( array_filter( $done ) ), count( $steps ) );
		} elseif ( '' !== $problem ) {
			$title = 'suspended' === $account ? __( 'Your HandyPay account', 'handypay-payments' ) : __( 'Almost there', 'handypay-payments' );
			$text  = $problem;
		} elseif ( 'ready' !== $account ) {
			$title = __( 'Setup is done', 'handypay-payments' );
			$text  = __( 'HandyPay did not answer just now, so we could not check your account. Press Test connection in Settings in a few minutes.', 'handypay-payments' );
		} else {
			$title = $test ? __( 'You are ready to test', 'handypay-payments' ) : __( 'You are ready to take payments', 'handypay-payments' );
			$text  = $buttons ? __( 'Put your button on a page, or send its link to a customer.', 'handypay-payments' ) : __( 'Customers can choose HandyPay at your checkout.', 'handypay-payments' );
		}
		echo '<div class="wrap hpu-page hpu-setup"><header class="hpu-setup__head"><img src="' . esc_url( HANDYPAY_PLUGIN_URL . 'assets/img/logo-mark.svg' ) . '" alt="HandyPay" width="40" height="40"><h1>'
			. esc_html( $title ) . '</h1><p class="hpu-muted">' . esc_html( $text ) . '</p></header>';
		settings_errors( Handypay_Settings::OPTION_NAME );
		echo '<ol class="hpu-card hpu-setup__steps">';
		foreach ( $steps as $i => $step ) {
			echo '<li class="' . ( $step['done'] ? 'is-done' : '' ) . '"' . ( $i === $open ? ' aria-current="step"' : '' ) . '><span class="hpu-steps__mark" aria-hidden="true">' . ( $step['done'] ? Handypay_UI::icon( 'check', 14 ) : (int) $i + 1 ) . '</span><div class="hpu-setup__step"><h2>' . esc_html( $step['title'] )
				. ( $step['done'] ? '<span class="hpu-sr"> ' . esc_html__( '(done)', 'handypay-payments' ) . '</span>' : '' ) . '</h2>';
			if ( $step['done'] ) {
				echo '<p class="hpu-muted">' . esc_html( $step['after'] ) . ' <a class="hpu-link" href="' . esc_url( $step['link'] ) . '">' . esc_html__( 'Change', 'handypay-payments' ) . '</a></p>';
			} elseif ( $i === $open ) {
				echo '<p class="hpu-muted">' . esc_html( $step['text'] ) . '</p>';
				call_user_func( $step['body'] );
			}
			echo '</div></li>';
		}
		echo '</ol><p class="hpu-setup__foot">' . Handypay_UI::button( false === $open ? __( 'Go to Overview', 'handypay-payments' ) : __( 'Do this later', 'handypay-payments' ), array( 'href' => $overview, 'variant' => false === $open ? 'primary' : 'ghost' ) ) . '</p></div>';
	}

	private function connect_step() {
		echo '<div class="hpu-actions">' . Handypay_UI::button( __( 'Connect HandyPay', 'handypay-payments' ), array( 'href' => Handypay_Settings::connect_url( self::MENU_SLUG ), 'variant' => 'primary' ) )
			. '</div><p><a class="hpu-link" href="' . esc_url( Handypay_Settings::tab_url() ) . '">' . esc_html__( 'Paste a key by hand instead', 'handypay-payments' ) . '</a></p>';
	}

	private function look_step() {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="handypay_setup_look">';
		wp_nonce_field( 'handypay_setup_look' );
		echo Handypay_Settings::button_preview() . '<div class="hpu-formgrid"><div class="is-wide">' . Handypay_Settings::button_text_field() . '</div>'
			. Handypay_Settings::color_field( 'button_bg', __( 'Button colour', 'handypay-payments' ) )
			. Handypay_Settings::color_field( 'button_text_color', __( 'Text colour', 'handypay-payments' ) )
			. '</div><div class="hpu-actions">' . Handypay_UI::button( __( 'Save and continue', 'handypay-payments' ), array( 'type' => 'submit', 'variant' => 'primary' ) ) . '</div></form>';
	}

	private function button_step() {
		echo '<div class="hpu-actions">' . Handypay_UI::button( __( 'Create a payment button', 'handypay-payments' ), array( 'href' => admin_url( 'admin.php?page=' . Handypay_Admin_Links::MENU_SLUG . '&action=new' ), 'variant' => 'primary' ) ) . '</div>';
		if ( class_exists( 'Handypay_WC_Gateway' ) ) {
			echo '<p>' . esc_html__( 'Selling with WooCommerce? HandyPay is not switched on at your checkout yet.', 'handypay-payments' ) . ' <a class="hpu-link" href="' . esc_url( self::shop_url() ) . '">' . esc_html__( 'Switch it on', 'handypay-payments' ) . '</a></p>';
		}
	}

	/** Can customers choose HandyPay at the WooCommerce checkout? */
	private static function is_in_shop() {
		$gateway = get_option( 'woocommerce_handypay_settings', array() );
		return is_array( $gateway ) && 'yes' === ( $gateway['enabled'] ?? 'no' );
	}

	private static function shop_url() {
		return admin_url( 'admin.php?page=wc-settings&tab=checkout&section=handypay' );
	}
	// phpcs:enable
}
