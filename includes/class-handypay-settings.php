<?php
/**
 * Settings page: HandyPay → Settings.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Settings {

	const OPTION_GROUP   = 'handypay_settings';
	const OPTION_NAME    = 'handypay_settings';
	const MENU_SLUG      = 'handypay-settings';
	const PARENT_SLUG    = 'handypay';

	const CONNECTION_TRANSIENT = 'handypay_connection_status';

	/**
	 * Bump this when webhook_events() changes, or to make every site check its
	 * registration again on the next admin page load (Handypay_Webhook_Setup,
	 * which keeps the revision per mode).
	 */
	const WEBHOOK_EVENTS_REV = 4;

	/** Default currency of a site that has not saved Settings yet; see keep_currency(). */
	const CURRENCY_OPTION = 'handypay_first_currency';

	/** One-off notices waiting to be dismissed: id => 1. */
	const NOTICES_OPTION = 'handypay_admin_notices';

	/** Setting => constant in wp-config.php that overrides it. */
	const CONSTANTS = array(
		'api_base'       => 'HANDYPAY_API_BASE',
		'api_key'        => 'HANDYPAY_API_KEY',
		'test_api_key'   => 'HANDYPAY_TEST_API_KEY',
		'webhook_secret' => 'HANDYPAY_WEBHOOK_SECRET',
	);

	/** Settings that are stored encrypted, and never printed. */
	const SECRETS = array( 'api_key', 'test_api_key', 'webhook_secret', 'test_webhook_secret' );

	/** What somebody typed that could not be saved, per user; see keep_typed(). */
	const TYPED = 'handypay_typed_';

	/** True while the plugin saves its own settings (see save()). */
	private static $saving = false;

	/** Currencies available across HandyPay's enabled merchant countries. */
	public static function currencies() {
		return array(
			'USD' => 'USD - US Dollar',
			'CAD' => 'CAD - Canadian Dollar',
			'JMD' => 'JMD - Jamaican Dollar',
			'TTD' => 'TTD - Trinidad & Tobago Dollar',
			'XCD' => 'XCD - East Caribbean Dollar',
			'BSD' => 'BSD - Bahamian Dollar',
			'DOP' => 'DOP - Dominican Peso',
			'GYD' => 'GYD - Guyanese Dollar',
			'ZAR' => 'ZAR - South African Rand',
			'EUR' => 'EUR - Euro',
			'GBP' => 'GBP - Pound Sterling',
			'AUD' => 'AUD - Australian Dollar',
			'BBD' => 'BBD - Barbados Dollar',
		);
	}

	public static function currency_codes() {
		return array_keys( self::currencies() );
	}

	/**
	 * The currency a button charges when it names none of its own. Saved once
	 * (see fix_default_currency) and changed only in Settings, so a button never
	 * changes currency because of what the site happened to sell.
	 */
	public static function default_currency() {
		$saved = (string) self::get( 'default_currency', '' );
		if ( in_array( $saved, self::currency_codes(), true ) ) {
			return $saved;
		}
		// A new site: fixed when its first button without a currency was shown.
		$used = (string) get_option( self::CURRENCY_OPTION, '' );
		if ( in_array( $used, self::currency_codes(), true ) ) {
			return $used;
		}
		// An existing site whose upgrade has not run yet: what it charges today.
		if ( HANDYPAY_VERSION !== get_option( 'handypay_version', '' ) ) {
			return Handypay_Db::primary_currency();
		}
		// A new site before that: the shop's own currency, which may still change.
		$shop = (string) get_option( 'woocommerce_currency', '' );
		return in_array( $shop, self::currency_codes(), true ) ? $shop : 'USD';
	}

	/**
	 * A button without a currency of its own was just shown to customers. On a
	 * new site that fixes the default from now on, whatever happens to the shop.
	 */
	public static function keep_currency( $currency ) {
		if ( '' === (string) self::get( 'default_currency', '' ) && HANDYPAY_VERSION === get_option( 'handypay_version', '' ) ) {
			add_option( self::CURRENCY_OPTION, $currency ); // does nothing when there is one already
		}
	}

	/** Upgrade step: save the default currency as whatever the site charges today. */
	public static function fix_default_currency() {
		$opt = get_option( self::OPTION_NAME, self::defaults() );
		if ( is_array( $opt ) && empty( $opt['default_currency'] ) ) {
			$opt['default_currency'] = Handypay_Db::primary_currency();
			self::save( $opt );
		}
	}

	/** Country-aware symbol for display; the ISO code should remain visible nearby. */
	public static function currency_symbol( $currency ) {
		$symbols = array(
			'USD' => '$', 'CAD' => 'CA$', 'JMD' => 'J$', 'TTD' => 'TT$',
			'XCD' => 'EC$', 'BSD' => 'B$', 'DOP' => 'RD$', 'GYD' => 'G$',
			'ZAR' => 'R', 'EUR' => '€', 'GBP' => '£', 'AUD' => 'A$', 'BBD' => 'Bds$',
		);
		$code = strtoupper( (string) $currency );
		return $symbols[ $code ] ?? ( $code . ' ' );
	}

	/** Format a minor-unit amount without assuming the US dollar symbol. */
	public static function format_money( $cents, $currency, $decimals = 2 ) {
		$code = strtoupper( (string) $currency );
		return self::currency_symbol( $code ) . number_format( (int) $cents / 100, (int) $decimals ) . ' ' . $code;
	}

	/** URLs into the HandyPay merchant portal. Filterable so staging/self-hosted can override. */
	public static function portal_urls() {
		$defaults = array(
			'signup'   => 'https://merchant.handypay.me/onboarding?source=wp-plugin',
			'login'    => 'https://merchant.handypay.me/login?source=wp-plugin',
			'api_keys' => 'https://merchant.handypay.me/dashboard/api-keys?source=wp-plugin',
			'webhooks' => 'https://merchant.handypay.me/dashboard/webhooks?source=wp-plugin',
			/**
			 * One-click connect page in the merchant portal. The plugin appends
			 * &return_url=<wp-admin-url>&state=<nonce>&site_name=&site_url= at call
			 * time; the page creates an API key and redirects back with it.
			 */
			'connect'  => 'https://merchant.handypay.me/connect-wp',
		);
		return apply_filters( 'handypay_portal_urls', $defaults );
	}

	/** The connect request under way, kept per person and site. */
	const CONNECT_META = 'handypay_connect_request';

	/** Default option shape. */
	public static function defaults() {
		return array(
			'api_base'         => HANDYPAY_API_BASE_DEFAULT,
			'api_key'          => '',
			'test_api_key'     => '',
			'webhook_secret'   => '',
			'test_webhook_secret' => '',
			'test_mode'        => 0,
			// '' = never chose; 'live' | 'test' = the admin's explicit pick.
			// The onboarding-based default only applies while this is ''.
			'mode_choice'      => '',
			// Charged by buttons that name no currency. '' only until the first
			// upgrade step has saved one.
			'default_currency' => '',
			'success_page_id'  => 0,
			'cancel_page_id'   => 0,
			'button_text'      => __( 'Pay with HandyPay', 'handypay-payments'),
			// Appearance — HandyPay green is the brand default.
			'button_bg'           => '#11ac35',
			'button_text_color'   => '#ffffff',
			'button_hover_bg'     => '#0b8e2a',
			'button_radius'       => 10,
			'button_padding_y'    => 12,
			'button_padding_x'    => 20,
			'button_font_size'    => 15,
			'button_font_weight'  => 600,
			'button_font_family'  => 'inter', // id from Handypay_Fonts
			// Attribution on the hosted payment page. Opt-in and OFF by default
			// (WordPress.org: no front-end credit without explicit admin consent).
			'show_powered_by'     => 0,
		);
	}

	/** Size presets used by the "Small / Medium / Large" quick buttons. */
	public static function size_presets() {
		return array(
			'sm' => array( 'padding_y' => 8,  'padding_x' => 14, 'font_size' => 13, 'radius' => 8 ),
			'md' => array( 'padding_y' => 12, 'padding_x' => 20, 'font_size' => 15, 'radius' => 10 ),
			'lg' => array( 'padding_y' => 16, 'padding_x' => 28, 'font_size' => 17, 'radius' => 12 ),
		);
	}

	public static function seed_defaults() {
		if ( false === get_option( self::OPTION_NAME ) ) {
			add_option( self::OPTION_NAME, self::defaults() );
		}
	}

	/**
	 * Save the whole settings array from code. sanitize() also runs on these
	 * saves; there it treats blanks as "keep what is stored", which is right for
	 * the form but would undo a deliberate change made here.
	 */
	public static function save( array $opt ) {
		$was          = self::$saving;
		self::$saving = true;
		update_option( self::OPTION_NAME, $opt );
		self::$saving = $was;
	}

	/** Get a single setting (with fallback to defaults). */
	public static function get( $key, $fallback = null ) {
		$all = get_option( self::OPTION_NAME, self::defaults() );
		// Constants in wp-config.php win (preferred for prod).
		if ( self::is_fixed( $key ) ) {
			return constant( self::CONSTANTS[ $key ] );
		}
		$value = isset( $all[ $key ] ) ? $all[ $key ] : $fallback;
		// Transparently decrypt secrets if encryption was applied at save-time.
		if ( in_array( $key, self::SECRETS, true ) ) {
			if ( ! class_exists( 'Handypay_Crypto' ) ) {
				require_once HANDYPAY_PLUGIN_DIR . 'includes/class-handypay-crypto.php';
			}
			return Handypay_Crypto::decrypt( (string) $value );
		}
		return $value;
	}

	/** Set in wp-config.php, so nothing on this site can change it. */
	private static function is_fixed( $key ) {
		return isset( self::CONSTANTS[ $key ] ) && defined( self::CONSTANTS[ $key ] );
	}

	/** Whether the whole integration runs against the merchant's test account. */
	public static function is_test_mode() {
		return (bool) self::get( 'test_mode', 0 );
	}

	/** The key every API call should use for the current mode. */
	public static function active_api_key() {
		return self::is_test_mode()
			? (string) self::get( 'test_api_key', '' )
			: (string) self::get( 'api_key', '' );
	}

	/** The webhook signing secret slot for the current mode. */
	public static function active_webhook_secret_key() {
		return self::is_test_mode() ? 'test_webhook_secret' : 'webhook_secret';
	}

	/**
	 * One-time migration: installs that pasted an hp_test_ key into the single
	 * key slot get it moved to the test slot with test mode switched on, so
	 * the dual-slot model never breaks an existing connection.
	 */
	public static function maybe_migrate_key_modes() {
		if ( get_option( 'handypay_key_modes_migrated' ) ) {
			return;
		}
		$live = (string) self::get( 'api_key', '' );
		if ( 0 === strpos( $live, 'hp_test_' ) && ! self::get( 'test_api_key', '' ) ) {
			$opt = get_option( self::OPTION_NAME, self::defaults() );
			if ( ! class_exists( 'Handypay_Crypto' ) ) {
				require_once HANDYPAY_PLUGIN_DIR . 'includes/class-handypay-crypto.php';
			}
			$opt['test_api_key'] = Handypay_Crypto::encrypt( $live );
			$opt['api_key']      = '';
			$opt['test_mode']    = 1;
			// Their webhook endpoint was registered with the test key, so the
			// stored secret belongs to the test slot.
			if ( ! empty( $opt['webhook_secret'] ) ) {
				$opt['test_webhook_secret'] = $opt['webhook_secret'];
				$opt['webhook_secret']      = '';
			}
			self::save( $opt );
		}
		update_option( 'handypay_key_modes_migrated', 1, false );
	}

	/**
	 * Upgrade step. Before 1.1.0 the test mode box was saved but did nothing, so
	 * a store with only a live key could have it ticked and still take real
	 * payments. Now the box is real and such a store takes none, so switch it off
	 * again and say so. An admin who picked test mode since then is left alone
	 * and sees a warning instead.
	 */
	public static function maybe_repair_test_mode() {
		if ( ! self::is_test_mode() || self::get( 'test_api_key', '' ) || ! self::get( 'api_key', '' ) ) {
			return;
		}
		$opt = get_option( self::OPTION_NAME, self::defaults() );
		if ( 'test' === (string) ( $opt['mode_choice'] ?? '' ) ) {
			return;
		}
		$opt['test_mode'] = 0;
		self::save( $opt );
		self::flag_notice( 'test_mode_repaired' );
	}

	/**
	 * Sandbox Everywhere: keep the merchant's live-onboarding state cached and
	 * apply the defaulting rule. Until onboarding completes, merchants who
	 * never chose a mode run in test mode, where everything works; completing
	 * onboarding flips the default to live once, loudly. Runs at most hourly.
	 */
	public static function maybe_sync_onboarding_default() {
		if ( ! current_user_can( 'manage_options' ) || get_transient( 'handypay_onboarding_sync' ) ) {
			return;
		}
		if ( '' === self::active_api_key() && '' === (string) self::get( 'test_api_key', '' ) && '' === (string) self::get( 'api_key', '' ) ) {
			return;
		}
		set_transient( 'handypay_onboarding_sync', 1, HOUR_IN_SECONDS );

		if ( ! class_exists( 'Handypay_Api_Client' ) ) {
			require_once HANDYPAY_PLUGIN_DIR . 'includes/class-handypay-api-client.php';
		}
		$key     = self::active_api_key();
		$client  = new Handypay_Api_Client( null, '' !== $key ? $key : (string) self::get( 'test_api_key', '' ) );
		$account = $client->get_account();
		if ( is_wp_error( $account ) || ! is_array( $account ) ) {
			return;
		}
		$completed = ! empty( $account['onboardingCompleted'] );
		$previous  = get_option( 'handypay_onboarding_completed', null );
		update_option( 'handypay_onboarding_completed', $completed ? 1 : 0, false );

		$opt = get_option( self::OPTION_NAME, self::defaults() );
		$choice = isset( $opt['mode_choice'] ) ? (string) $opt['mode_choice'] : '';
		if ( $completed && '' === $choice && empty( $opt['test_mode'] ) && '' !== (string) self::get( 'api_key', '' ) ) {
			// Live and finished: from here on only the merchant changes the mode.
			$opt['mode_choice'] = 'live';
			self::save( $opt );
			return;
		}

		if ( ! $completed && '' === $choice && empty( $opt['test_mode'] ) && '' !== (string) self::get( 'test_api_key', '' ) ) {
			$opt['test_mode'] = 1;
			self::save( $opt );
			set_transient( 'handypay_mode_defaulted_notice', 'test', 5 * MINUTE_IN_SECONDS );
		}
		if ( $completed && null !== $previous && ! (int) $previous && '' === $choice && ! empty( $opt['test_mode'] ) && '' !== (string) self::get( 'api_key', '' ) ) {
			$opt['test_mode'] = 0;
			// Going live happens once: if HandyPay later reports onboarding as
			// unfinished again, a selling store must not fall back to test mode.
			$opt['mode_choice'] = 'live';
			self::save( $opt );
			set_transient( 'handypay_mode_defaulted_notice', 'live', 5 * MINUTE_IN_SECONDS );
		}
	}

	/** Screens where a merchant could mistake a test payment for a real one. */
	private static function shows_test_mode_banner() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';
		if ( false !== strpos( $id, 'handypay' ) || 'dashboard' === $id ) {
			return current_user_can( 'manage_options' );
		}
		// WooCommerce orders (both storages) and settings: also for shop managers, who ship the orders.
		return in_array( $id, array( 'edit-shop_order', 'shop_order', 'woocommerce_page_wc-orders', 'woocommerce_page_wc-settings' ), true )
			&& ( current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' ) );
	}

	/** Said once after the plugin switched from test to live by itself. */
	public static function maybe_render_went_live_notice() {
		if ( ! self::is_test_mode() && 'live' === get_transient( 'handypay_mode_defaulted_notice' ) && current_user_can( 'manage_options' ) ) {
			delete_transient( 'handypay_mode_defaulted_notice' );
			echo '<div class="notice notice-success"><p><strong>HandyPay:</strong> ' . esc_html__( 'You are live. Payments now settle to your real account.', 'handypay-payments' ) . '</p></div>';
		}
	}

	/** Offer "Go live"? Not while HandyPay cannot take real payments for this account yet. */
	public static function can_go_live() {
		return '' !== (string) self::get( 'api_key', '' ) && ( '' === (string) self::get( 'test_api_key', '' ) || get_option( 'handypay_onboarding_completed', 0 ) );
	}

	/** Orange strip whenever test mode is on: HandyPay screens, the main dashboard, WooCommerce orders and settings. */
	public static function maybe_render_test_mode_banner() {
		if ( ! self::is_test_mode() ) {
			self::maybe_render_went_live_notice();
			return;
		}
		if ( ! self::shows_test_mode_banner() ) {
			return;
		}
		$has_live = '' !== (string) self::get( 'api_key', '' );
		$has_test = '' !== (string) self::get( 'test_api_key', '' );
		echo '<div class="notice" style="border-left-color:#f97316;background:#fff7ed;"><p><strong style="color:#c2410c;">' . esc_html__( 'HandyPay test mode', 'handypay-payments' ) . '</strong> · ';
		if ( $has_test ) {
			echo esc_html__( 'Payments use test cards only. No real money moves, so do not ship orders paid now. Pay with card 4242 4242 4242 4242, any future expiry, any CVC.', 'handypay-payments' );
		} else {
			echo esc_html__( 'Test mode is on but there is no test API key, so nobody can pay on this site. Add a test key in Settings, or go live.', 'handypay-payments' );
		}
		if ( current_user_can( 'manage_options' ) ) {
			if ( self::can_go_live() ) {
				echo ' ' . esc_html__( 'Ready for real payments?', 'handypay-payments' ) . ' <a class="button button-small" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=handypay_go_live' ), 'handypay_go_live' ) ) . '">' . esc_html__( 'Go live', 'handypay-payments' ) . '</a>';
			} elseif ( $has_live ) {
				echo ' ' . esc_html__( 'Finish HandyPay onboarding to go live.', 'handypay-payments' );
			} else {
				echo ' <a href="' . esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG ) ) . '">' . esc_html__( 'Connect HandyPay in Settings to go live.', 'handypay-payments' ) . '</a>';
			}
		}
		echo '</p></div>';
	}

	/** admin-post.php handler for the "Go live" button. */
	public static function handle_go_live() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		check_admin_referer( 'handypay_go_live' );
		if ( self::get( 'api_key', '' ) ) {
			$opt                = get_option( self::OPTION_NAME, self::defaults() );
			$opt['test_mode']   = 0;
			$opt['mode_choice'] = 'live';
			self::save( $opt );
			add_settings_error( self::OPTION_NAME, 'handypay_live', __( 'You are live. Payments now settle to your real account.', 'handypay-payments' ), 'updated' );
		} else {
			add_settings_error( self::OPTION_NAME, 'handypay_live', __( 'Connect HandyPay or add your live API key first.', 'handypay-payments' ), 'error' );
		}
		set_transient( 'settings_errors', get_settings_errors(), 30 );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&settings-updated=1' ) );
		exit;
	}

	// ── One-off notices ─────────────────────────────────────────────────────

	/** Queue a one-off notice until an admin dismisses it. */
	public static function flag_notice( $id ) {
		$flags        = get_option( self::NOTICES_OPTION, array() );
		$flags        = is_array( $flags ) ? $flags : array();
		$flags[ $id ] = 1;
		update_option( self::NOTICES_OPTION, $flags );
	}

	public static function dismiss_url( $id ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=handypay_dismiss_notice&notice=' . $id ), 'handypay_dismiss_notice_' . $id );
	}

	/** admin-post.php handler for the Dismiss links. */
	public static function handle_dismiss_notice() {
		$id = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : '';
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		check_admin_referer( 'handypay_dismiss_notice_' . $id );
		if ( 'currency' === $id ) {
			Handypay_Currency_Check::dismiss();
		} else {
			$flags = get_option( self::NOTICES_OPTION, array() );
			if ( is_array( $flags ) ) {
				unset( $flags[ $id ] );
				update_option( self::NOTICES_OPTION, $flags );
			}
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=handypay' ) );
		exit;
	}

	/** Changes the plugin made by itself that the merchant should know about. */
	public static function maybe_render_flagged_notices() {
		$flags = get_option( self::NOTICES_OPTION, array() );
		if ( ! $flags || ! is_array( $flags ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$texts = array(
			'test_mode_repaired' => __( 'Test mode was ticked in Settings although this site has no test API key. Because of that, HandyPay could not take payments here. The plugin has switched test mode off and real payments work again.', 'handypay-payments' ),
			'webhook_restored'   => __( 'HandyPay had stopped sending payment confirmations to this site. The plugin has switched them on again. Payments made in between may still show as pending here. Compare them with your HandyPay portal.', 'handypay-payments' ),
			'webhook_moved'      => __( 'Payment confirmations now come to this address. Payments made since the move may still show as pending here. Compare them with your HandyPay portal.', 'handypay-payments' ),
		);
		foreach ( $texts as $id => $text ) {
			if ( ! empty( $flags[ $id ] ) ) {
				echo '<div class="notice notice-warning"><p><strong>HandyPay:</strong> ' . esc_html( $text ) . ' <a href="' . esc_url( self::dismiss_url( $id ) ) . '">' . esc_html__( 'Dismiss', 'handypay-payments' ) . '</a></p></div>';
			}
		}
	}

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_init', array( $this, 'maybe_capture_return_url' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'update_option_' . self::OPTION_NAME, array( __CLASS__, 'forget_account' ), 5, 2 );
		add_action( 'admin_post_handypay_test_connection', array( $this, 'handle_test_connection' ) );
		add_action( 'admin_post_handypay_disconnect', array( __CLASS__, 'handle_disconnect' ) );
		add_action( 'admin_notices', array( $this, 'maybe_render_setup_notice' ) );
		add_action( 'admin_notices', array( $this, 'maybe_warn_api_base_changed' ) );
		add_action( 'admin_notices', array( __CLASS__, 'maybe_render_suspended_notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'maybe_render_crypto_notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'maybe_render_webhook_missing_notice' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_migrate_key_modes' ), 5 );
		add_action( 'admin_init', array( __CLASS__, 'maybe_sync_onboarding_default' ), 20 );
		add_action( 'admin_notices', array( __CLASS__, 'maybe_render_test_mode_banner' ), 5 );
		add_action( 'admin_notices', array( __CLASS__, 'maybe_render_flagged_notices' ) );
		add_action( 'admin_post_handypay_go_live', array( __CLASS__, 'handle_go_live' ) );
		add_action( 'admin_post_handypay_dismiss_notice', array( __CLASS__, 'handle_dismiss_notice' ) );
		add_filter( 'removable_query_args', array( __CLASS__, 'removable_query_args' ) );
	}

	/**
	 * Warn loudly when secrets-at-rest encryption is unavailable (no OpenSSL,
	 * or AUTH_KEY left at the placeholder) — the API key would otherwise sit
	 * in wp_options as plaintext with no one the wiser.
	 */
	public static function maybe_render_crypto_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! class_exists( 'Handypay_Crypto' ) ) {
			require_once HANDYPAY_PLUGIN_DIR . 'includes/class-handypay-crypto.php';
		}
		if ( Handypay_Crypto::available() ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>HandyPay:</strong> ';
		echo esc_html__( 'Your server cannot encrypt stored secrets (OpenSSL missing, or WordPress security keys are placeholders), so the API key is stored unencrypted. Set unique keys in wp-config.php (see the WordPress salt generator) and confirm the OpenSSL PHP extension is enabled.', 'handypay-payments' );
		echo '</p></div>';
	}

	/**
	 * Payment confirmations are not reaching this site. HandyPay screens and the
	 * main dashboard also cover "not set up yet" and a changed web address;
	 * elsewhere only a real failure is shown.
	 */
	public static function maybe_render_webhook_missing_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$mode = Handypay_Webhook_Setup::active_mode();
		if ( ! self::get( Handypay_Webhook_Setup::key_slot( $mode ), '' ) ) {
			return;
		}
		$state   = Handypay_Webhook_Setup::state( $mode );
		if ( Handypay_Api_Client::is_suspended() || 'suspended' === $state['cause'] ) {
			return; // the notice about the suspension says it
		}
		$screen  = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$on_hp   = $screen && ( 'dashboard' === $screen->id || false !== strpos( (string) $screen->id, 'handypay' ) );
		$failing = 'failed' === $state['status'];
		// An old failure says little about today: Settings still shows it, with its date.
		$blocked = 'ok' === $state['status'] && '' !== $state['last_error'] && (int) $state['last_error_at'] > time() - 14 * DAY_IN_SECONDS;
		$unset   = ! self::get( Handypay_Webhook_Setup::secret_slot( $mode ), '' ) && 'local' !== $state['status'];
		if ( ! $failing && ! ( $on_hp && ( $unset || $blocked || in_array( $state['status'], array( 'moved', 'partial' ), true ) ) ) ) {
			return;
		}
		// Just said by the button that was pressed.
		foreach ( get_settings_errors() as $error ) {
			if ( preg_match( '/^handypay_(wh_|connected|fail)/', (string) $error['code'] ) ) {
				return;
			}
		}
		echo '<div class="notice notice-warning"><p><strong>HandyPay:</strong> ' . esc_html( Handypay_Webhook_Setup::problem_text( $mode, $state ) );
		if ( $failing && '' !== $state['cause'] ) {
			// Repairing cannot help while HandyPay refuses the key or cannot be reached.
			echo ' <a class="button button-small" href="' . esc_url( self::tab_url() ) . '">' . esc_html__( 'Open HandyPay settings', 'handypay-payments' ) . '</a></p></div>';
			return;
		}
		echo ' <a class="button button-small" href="' . esc_url( Handypay_Webhook_Setup::repair_url() ) . '">' . esc_html__( 'Repair connection', 'handypay-payments' ) . '</a></p></div>';
	}

	/**
	 * Neutral admin notice shown when the cached suspended flag is set, i.e. the
	 * backend has reported this merchant account as suspended. Rendered on every
	 * admin screen so the merchant sees it even outside the HandyPay pages. On the
	 * HandyPay app screens (where the app-shell strips admin_notices) the shell
	 * calls this same renderer directly, so it still appears there.
	 */
	public static function maybe_render_suspended_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! class_exists( 'Handypay_Api_Client' ) || ! Handypay_Api_Client::is_suspended() ) {
			return;
		}
		echo '<div class="notice notice-error"><p><strong>HandyPay:</strong> ';
		echo esc_html__( 'Your HandyPay account has been suspended. Please contact support@tryhandypay.com.', 'handypay-payments' );
		echo '</p></div>';
	}

	/**
	 * Loud admin warning if api_base was changed away from handypay.me.
	 * An attacker with admin access could otherwise silently redirect API calls
	 * (and exfiltrate the API key) to a server they control.
	 */
	public static function maybe_warn_api_base_changed() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$base = (string) self::get( 'api_base', HANDYPAY_API_BASE_DEFAULT );
		if ( '' === $base ) {
			return;
		}
		$host = wp_parse_url( $base, PHP_URL_HOST );
		if ( ! $host ) {
			return;
		}
		$allowed = array( 'api.handypay.me', 'handypay-backend.handypay.workers.dev' );
		$allowed = apply_filters( 'handypay_api_base_allowlist', $allowed );
		if ( in_array( $host, $allowed, true ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p><strong>HandyPay security:</strong> ';
		printf(
			/* translators: %s = host */
			esc_html__( 'API base URL is pointed at %s, which is not an official HandyPay address. If you did not change this on purpose, reset it now under HandyPay → Settings → Advanced. Your API key is being sent to that host on every transaction.', 'handypay-payments'),
			'<code>' . esc_html( $host ) . '</code>'
		);
		echo '</p></div>';
	}

	/** True if minimum config (api base + api key) is present. */
	public static function is_configured() {
		return self::get( 'api_base', '' ) && self::get( 'api_key', '' );
	}

	/** True if config + webhook secret are present. */
	public static function is_fully_configured() {
		return self::is_configured() && self::get( 'webhook_secret', '' );
	}

	/**
	 * Auto-fill api_key / webhook_secret from a return-URL.
	 * Supports a future OAuth-style flow where merchant.handypay.me redirects back
	 * with ?handypay_api_key=... &handypay_webhook_secret=... &handypay_state=<nonce>.
	 */
	public function maybe_capture_return_url() {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['handypay_api_key'] ) && empty( $_GET['handypay_webhook_secret'] ) ) {
			return;
		}
		$state = isset( $_GET['handypay_state'] ) ? sanitize_text_field( wp_unslash( $_GET['handypay_state'] ) ) : '';
		if ( ! $state || ! self::consume_connect_state( $state ) ) {
			$connected = '' !== (string) self::get( 'api_key', '' );
			$message   = $connected
				? esc_html__( 'This site is still connected to HandyPay and nothing was changed. The link you used had expired or was used before.', 'handypay-payments' )
				: esc_html__( 'HandyPay is not connected yet: the connection request had expired, so nothing was saved. Please press Connect again.', 'handypay-payments' );
			// Anyone can write such a link, so say exactly which key is meant: the
			// one in use here has the same name.
			$unused = isset( $_GET['handypay_api_key'] ) ? sanitize_text_field( wp_unslash( $_GET['handypay_api_key'] ) ) : '';
			if ( preg_match( '/^hp_(live|test)_[\w-]{12,}$/', $unused ) && $unused !== (string) self::get( 'api_key', '' ) && $unused !== (string) self::get( 'test_api_key', '' ) ) {
				$message .= ' ' . sprintf(
					/* translators: 1: last four characters of an API key, 2: link to the API keys page */
					esc_html__( 'HandyPay had already created an API key for that request, which is not used here. If your %2$s lists a key ending in %1$s, delete that one and no other.', 'handypay-payments' ),
					'<code>' . esc_html( substr( $unused, -4 ) ) . '</code>',
					'<a href="' . esc_url( self::portal_urls()['api_keys'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'HandyPay API keys page', 'handypay-payments' ) . '</a>'
				);
			}
			add_settings_error( self::OPTION_NAME, 'handypay_state', $message, 'error' );
			self::redirect_without_secrets();
		}

		$existing = get_option( self::OPTION_NAME, self::defaults() );
		$mode     = 'live';
		if ( ! empty( $_GET['handypay_api_key'] ) ) {
			$key  = sanitize_text_field( wp_unslash( $_GET['handypay_api_key'] ) );
			$mode = 0 === strpos( $key, 'hp_test_' ) ? 'test' : 'live';
			// Encrypt before storing (sanitize() also does this on the form path).
			$existing[ Handypay_Webhook_Setup::key_slot( $mode ) ] = Handypay_Crypto::encrypt( $key );
		}
		// The connect flow may also pass a secret directly; otherwise saving the
		// new key registers the webhook (Handypay_Webhook_Setup::on_settings_saved).
		if ( ! empty( $_GET['handypay_webhook_secret'] ) ) {
			$existing[ Handypay_Webhook_Setup::secret_slot( $mode ) ] = Handypay_Crypto::encrypt( sanitize_text_field( wp_unslash( $_GET['handypay_webhook_secret'] ) ) );
		}
		// Test mode without a test key cannot take any payment, so connecting a
		// live key ends it.
		$left_test_mode = 'live' === $mode && ! empty( $existing['test_mode'] ) && ! self::get( 'test_api_key', '' );
		if ( $left_test_mode ) {
			$existing['test_mode']   = 0;
			$existing['mode_choice'] = 'live';
		}
		// This page says itself how it went, in one message instead of two that disagree.
		Handypay_Webhook_Setup::$quiet = true;
		self::save( $existing );
		Handypay_Webhook_Setup::$quiet = false;
		delete_transient( self::CONNECTION_TRANSIENT );
		// Fresh connect = potentially a different account; drop any stale suspended flag
		// and the cached plan (a previously-Pro state must not carry over).
		if ( class_exists( 'Handypay_Api_Client' ) ) {
			update_option( Handypay_Api_Client::SUSPENDED_OPTION, 0, false );
		}
		if ( class_exists( 'Handypay_Plan' ) ) {
			delete_option( Handypay_Plan::OPTION );
		}

		$account = Handypay_Service_Hub::account_state();
		$problem = Handypay_Service_Hub::state_text( 'refused' === $account ? 'unfinished' : $account ); // a key made a moment ago is not wrong
		if ( self::is_test_mode() ) {
			add_settings_error( self::OPTION_NAME, 'handypay_connected', __( 'HandyPay connected. You are still in test mode, so only test cards work. Turn off test mode in Settings when you are ready for real payments.', 'handypay-payments' ), 'warning' );
		} elseif ( '' !== $problem ) {
			add_settings_error( self::OPTION_NAME, 'handypay_connected', esc_html( $problem ), 'warning' );
		} else {
			$text = __( 'HandyPay connected.', 'handypay-payments' );
			if ( $left_test_mode ) {
				$text .= ' ' . __( 'Test mode was switched off because this site has no test API key.', 'handypay-payments' );
			}
			if ( 'ready' === $account ) {
				$text .= ' ' . __( 'Your payment button is ready to use.', 'handypay-payments' );
			}
			add_settings_error( self::OPTION_NAME, 'handypay_connected', $text, 'updated' );
			Handypay_Webhook_Setup::tell( $mode, Handypay_Webhook_Setup::state( $mode ) );
		}
		self::redirect_without_secrets();
		// phpcs:enable
	}

	/**
	 * Never leave the API key or webhook secret sitting in the URL (browser
	 * history, server access logs, Referer headers), whether connecting worked
	 * or not. Persist the messages, then redirect to the same page without them.
	 */
	private static function redirect_without_secrets() {
		set_transient( 'settings_errors', get_settings_errors(), 30 );
		wp_safe_redirect( add_query_arg( 'settings-updated', 'true', remove_query_arg( self::removable_query_args( array() ) ) ) );
		exit;
	}

	/** Second safeguard: WordPress also strips these from the address bar on admin pages. */
	public static function removable_query_args( $args ) {
		return array_merge( (array) $args, array( 'handypay_api_key', 'handypay_webhook_secret', 'handypay_state' ) );
	}

	/**
	 * Event names to subscribe to. Every entry must be in the backend's
	 * SUPPORTED_EVENT_TYPES (src/types/ecommerce.ts) — since 2026-07-14 the API
	 * rejects the whole registration with 400 on any unknown type, which is why
	 * the old pro-subscription.* entries are gone. The async pair covers
	 * delayed-notification payment methods on the hosted page.
	 */
	public static function webhook_events() {
		return array(
			'checkout.session.completed',
			'checkout.session.expired',
			'checkout.session.async_payment_succeeded',
			'checkout.session.async_payment_failed',
			'payment_intent.succeeded',
			'payment_intent.payment_failed',
			// Subscription lifecycle (HandyPay for WooCommerce): signup and
			// cancellation arrive as customer.subscription.*, every renewal and
			// every failed renewal as an invoice event. Requires an API that
			// accepts invoice.* (September 2026 or newer).
			'customer.subscription.created',
			'customer.subscription.updated',
			'customer.subscription.deleted',
			'invoice.paid',
			'invoice.payment_failed',
			'charge.refunded',
			'charge.dispute.created',
			'charge.dispute.closed',
		);
	}

	/**
	 * The secret word that ties a connect request to this person and site. It is
	 * random, works once and ends a day after it was made, whatever happens. A
	 * second tab or a reload gets the same one. When little time is left a new
	 * one is made, and the one that may be under way still works until its end.
	 */
	public static function issue_connect_state() {
		$open = self::connect_requests();
		$last = end( $open );
		if ( ! $last || $last['until'] < time() + 12 * HOUR_IN_SECONDS ) {
			$last = array( 'state' => wp_generate_password( 32, false ), 'until' => time() + DAY_IN_SECONDS );
			update_user_option( get_current_user_id(), self::CONNECT_META, array_slice( array_merge( $open, array( $last ) ), -2 ) );
		}
		return $last['state'];
	}

	/** @return array<int,array{state:string,until:int}> This person's requests that have not ended, oldest first. */
	private static function connect_requests() {
		$saved = get_user_option( self::CONNECT_META, get_current_user_id() );
		return array_values(
			array_filter(
				is_array( $saved ) ? $saved : array(),
				function ( $request ) { return is_array( $request ) && ! empty( $request['state'] ) && (int) ( $request['until'] ?? 0 ) >= time(); }
			)
		);
	}

	/** Check a connect request that comes back. Using one ends them all. */
	private static function consume_connect_state( $state ) {
		foreach ( self::connect_requests() as $request ) {
			if ( hash_equals( (string) $request['state'], (string) $state ) ) {
				delete_user_option( get_current_user_id(), self::CONNECT_META );
				return true;
			}
		}
		return false;
	}

	/** Show a sitewide admin notice until the plugin is configured. */
	public function maybe_render_setup_notice() {
		$lost = self::key_unreadable();
		// In test mode without a test key the orange strip already says what to do.
		$connected = '' !== (string) self::active_api_key() || ( self::is_test_mode() && '' !== (string) self::get( 'api_key', '' ) );
		if ( ( $connected && ! $lost ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// HandyPay's own screens show how to connect themselves.
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && strpos( (string) $screen->id, 'handypay' ) !== false ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>HandyPay:</strong> ' . esc_html( $lost ? self::unreadable_text() : __( 'Connect your account to start taking payments.', 'handypay-payments' ) )
			. ' <a class="button button-small" href="' . esc_url( admin_url( 'admin.php?page=handypay-setup' ) ) . '">' . esc_html__( 'Connect HandyPay', 'handypay-payments' ) . '</a></p></div>';
	}

	/** admin-post.php handler for the "Test connection" button. */
	public function handle_test_connection() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		check_admin_referer( 'handypay_test_connection' );

		if ( ! class_exists( 'Handypay_Api_Client' ) ) {
			require_once HANDYPAY_PLUGIN_DIR . 'includes/class-handypay-api-client.php';
		}
		delete_transient( Handypay_Service_Hub::ACCOUNT_TRANSIENT );
		delete_transient( Handypay_Service_Hub::ACCOUNT_TRANSIENT . '_wait' );
		$client = new Handypay_Api_Client();
		$result = $client->verify();

		if ( true === $result ) {
			set_transient(
				self::CONNECTION_TRANSIENT,
				array( 'ok' => true, 'checked_at' => time() ),
				HOUR_IN_SECONDS
			);
			$problem = Handypay_Service_Hub::state_text( Handypay_Service_Hub::account_state() );
			if ( '' !== $problem ) {
				add_settings_error( self::OPTION_NAME, 'handypay_fail', esc_html( $problem ), 'warning' );
			} else {
				add_settings_error( self::OPTION_NAME, 'handypay_ok', __( 'Connected to HandyPay successfully.', 'handypay-payments' ), 'updated' );
			}
			Handypay_Webhook_Setup::report( 'check' );
		} else {
			$msg  = is_wp_error( $result ) ? $result->get_error_message() : __( 'Unknown error.', 'handypay-payments' );
			$data = is_wp_error( $result ) ? $result->get_error_data() : null;
			$text = is_wp_error( $result ) && 'handypay_not_configured' !== $result->get_error_code() ? Handypay_Service_Hub::state_text( Handypay_Service_Hub::error_state( $result->get_error_code(), is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0 ) ) : '';
			$msg  = '' === $text ? $msg : ( 'handypay_suspended' === $result->get_error_code() ? $text : $text . ' (' . $msg . ')' );
			set_transient(
				self::CONNECTION_TRANSIENT,
				array( 'ok' => false, 'checked_at' => time(), 'error' => $msg ),
				HOUR_IN_SECONDS
			);
			add_settings_error( self::OPTION_NAME, 'handypay_fail', /* translators: %s = error */ sprintf( __( 'Connection failed: %s', 'handypay-payments'), $msg ), 'error' );
		}

		set_transient( 'settings_errors', get_settings_errors(), 30 );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&settings-updated=1' ) );
		exit;
	}

	public static function get_connection_status() {
		$status = get_transient( self::CONNECTION_TRANSIENT );
		return is_array( $status ) ? $status : null;
	}

	public function register_menu() {
		// Dashboard owns the top-level menu; we just add ourselves underneath it.
		add_submenu_page(
			self::PARENT_SLUG,
			__( 'HandyPay Settings', 'handypay-payments'),
			__( 'Settings', 'handypay-payments'),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * No 'default' here: with one, WordPress treats settings that are still the
	 * defaults as missing and "adds" them, without the update_option hook that
	 * sets up payment confirmations. That is every new site's first connection.
	 */
	public function register_settings() {
		register_setting(
			self::OPTION_GROUP,
			self::OPTION_NAME,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
			)
		);
	}

	// ── Sanitization ────────────────────────────────────────────────────────

	public function sanitize( $input ) {
		$out = self::defaults();
		if ( ! is_array( $input ) ) {
			return $out;
		}
		$existing = get_option( self::OPTION_NAME, self::defaults() );
		$existing = is_array( $existing ) ? $existing : self::defaults();
		// Each tab of the Settings screen sends only its own fields, with their names
		// in _fields. An unticked box among them means "off"; everything that was not
		// on the tab stays as it is (blank secrets are put back further down).
		if ( ! self::$saving && isset( $input['_fields'] ) ) {
			$shown = array_flip( explode( ',', (string) $input['_fields'] ) );
			$input = array_intersect_key( $input, $shown ) + array_diff_key( array_merge( $out, $existing ), $shown, array_flip( self::SECRETS ) );
		}
		if ( isset( $input['api_base'] ) ) {
			// The API key rides in an Authorization header on every request, so
			// the base URL must be HTTPS and one of HandyPay's own hosts —
			// otherwise a typo (or a tampered import) ships the key elsewhere.
			$candidate = esc_url_raw( trim( (string) $input['api_base'] ) );
			$host      = strtolower( (string) wp_parse_url( $candidate, PHP_URL_HOST ) );
			$allowed   = apply_filters( 'handypay_api_base_allowlist', array( 'api.handypay.me', 'handypay-backend.handypay.workers.dev' ) );
			if ( $candidate && 0 === strpos( $candidate, 'https://' ) && in_array( $host, (array) $allowed, true ) ) {
				$out['api_base'] = $candidate;
			} else {
				self::keep_typed( array( 'api_base' => sanitize_text_field( (string) $input['api_base'] ) ) );
				add_settings_error( self::OPTION_NAME, 'handypay_api_base', __( 'The API base URL must be an official HandyPay HTTPS address. The previous one was kept.', 'handypay-payments'), 'error' );
			}
		}
		$out['api_key']         = isset( $input['api_key'] ) ? sanitize_text_field( $input['api_key'] ) : '';
		$out['test_api_key']    = isset( $input['test_api_key'] ) ? sanitize_text_field( $input['test_api_key'] ) : '';
		$out['webhook_secret']  = isset( $input['webhook_secret'] ) ? sanitize_text_field( $input['webhook_secret'] ) : '';
		$out['test_webhook_secret'] = isset( $input['test_webhook_secret'] ) ? sanitize_text_field( $input['test_webhook_secret'] ) : '';
		$out['test_mode']       = ! empty( $input['test_mode'] ) ? 1 : 0;
		// A key pasted into the wrong slot silently breaks the mode switch, so
		// swap it into the right one by its prefix.
		if ( 0 === strpos( $out['api_key'], 'hp_test_' ) && '' === $out['test_api_key'] ) {
			$out['test_api_key'] = $out['api_key'];
			$out['api_key']      = '';
			add_settings_error( self::OPTION_NAME, 'handypay_key_slot', __( 'That key is a test key, so it was saved as your Test API key.', 'handypay-payments'), 'info' );
		}
		if ( 0 === strpos( $out['test_api_key'], 'hp_live_' ) && '' === $out['api_key'] ) {
			$out['api_key']      = $out['test_api_key'];
			$out['test_api_key'] = '';
			add_settings_error( self::OPTION_NAME, 'handypay_key_slot2', __( 'That key is a live key, so it was saved as your Live API key.', 'handypay-payments'), 'info' );
		}
		// A field missing from the save keeps what is stored.
		$out['success_page_id'] = absint( $input['success_page_id'] ?? ( $existing['success_page_id'] ?? 0 ) );
		$out['cancel_page_id']  = absint( $input['cancel_page_id'] ?? ( $existing['cancel_page_id'] ?? 0 ) );
		$currency                = strtoupper( sanitize_text_field( (string) ( $input['default_currency'] ?? '' ) ) );
		$out['default_currency'] = in_array( $currency, self::currency_codes(), true ) ? $currency : (string) ( $existing['default_currency'] ?? '' );
		$out['button_text']      = isset( $input['button_text'] ) ? sanitize_text_field( $input['button_text'] ) : $out['button_text'];
		$out['button_bg']        = isset( $input['button_bg'] ) ? self::sanitize_color( $input['button_bg'], $out['button_bg'] ) : $out['button_bg'];
		$out['button_text_color'] = isset( $input['button_text_color'] ) ? self::sanitize_color( $input['button_text_color'], $out['button_text_color'] ) : $out['button_text_color'];
		$out['button_hover_bg']  = isset( $input['button_hover_bg'] ) ? self::sanitize_color( $input['button_hover_bg'], $out['button_hover_bg'] ) : $out['button_hover_bg'];
		$out['button_radius']      = isset( $input['button_radius'] ) ? max( 0, min( 40, (int) $input['button_radius'] ) ) : $out['button_radius'];
		$out['button_padding_y']   = isset( $input['button_padding_y'] ) ? max( 0, min( 40, (int) $input['button_padding_y'] ) ) : $out['button_padding_y'];
		$out['button_padding_x']   = isset( $input['button_padding_x'] ) ? max( 0, min( 80, (int) $input['button_padding_x'] ) ) : $out['button_padding_x'];
		$out['button_font_size']   = isset( $input['button_font_size'] ) ? max( 10, min( 28, (int) $input['button_font_size'] ) ) : $out['button_font_size'];
		$valid_weights             = array( 400, 500, 600, 700, 800 );
		$out['button_font_weight'] = isset( $input['button_font_weight'] ) && in_array( (int) $input['button_font_weight'], $valid_weights, true )
			? (int) $input['button_font_weight']
			: $out['button_font_weight'];

		if ( isset( $input['button_font_family'] ) ) {
			$picked = (string) $input['button_font_family'];
			// Validate against the catalog so we never store an arbitrary value.
			$valid_ids = array_map( function ( $c ) { return $c['id']; }, Handypay_Fonts::all_choices() );
			$out['button_font_family'] = in_array( $picked, $valid_ids, true ) ? $picked : $out['button_font_family'];
		}

		$out['show_powered_by'] = ! empty( $input['show_powered_by'] ) ? 1 : 0;

		// If the admin pasted a fresh API key, clear the cached suspended flag:
		// a new key likely points at a different (non-banned) account, and the
		// next verify()/API call will re-set the flag if that account is suspended too.
		if ( ! empty( $out['api_key'] ) && class_exists( 'Handypay_Api_Client' ) && Handypay_Api_Client::is_suspended() ) {
			update_option( Handypay_Api_Client::SUSPENDED_OPTION, 0, false );
		}

		// Don't overwrite a stored key or secret with an empty value (so users can
		// save other fields without re-pasting their secrets). A save made by the
		// plugin itself means exactly what it says, blanks included.
		if ( ! self::$saving ) {
			foreach ( self::SECRETS as $slot ) {
				if ( empty( $out[ $slot ] ) && ! empty( $existing[ $slot ] ) ) {
					$out[ $slot ] = $existing[ $slot ];
				}
			}
		}

		$out['mode_choice'] = isset( $existing['mode_choice'] ) ? (string) $existing['mode_choice'] : '';
		if ( self::$saving ) {
			$out['mode_choice'] = (string) ( $input['mode_choice'] ?? $out['mode_choice'] );
		} else {
			// Without a test key nobody could pay at all, so test mode needs one to
			// be turned on. Where it is on already, only the merchant ends it:
			// saving another setting must not start real payments.
			if ( $out['test_mode'] && empty( $existing['test_mode'] ) && empty( $out['test_api_key'] ) && ! defined( 'HANDYPAY_TEST_API_KEY' ) ) {
				$out['test_mode'] = 0;
				self::keep_typed( array( 'test_mode' => 1 ) );
				add_settings_error( self::OPTION_NAME, 'handypay_test_mode', __( 'Test mode was not turned on, because it needs a test API key and none is saved. Create one in the HandyPay portal, paste it under Test API key and try again.', 'handypay-payments' ), 'error' );
			}
			// Flipping the toggle by hand is an explicit choice; the onboarding
			// default must never override it again (in either direction).
			if ( $out['test_mode'] !== ( ! empty( $existing['test_mode'] ) ? 1 : 0 ) ) {
				$out['mode_choice'] = $out['test_mode'] ? 'test' : 'live';
			}
		}

		// Encrypt at rest. Plain values entering this function get wrapped;
		// already-wrapped values (kept from $existing) pass through untouched.
		if ( ! class_exists( 'Handypay_Crypto' ) ) {
			require_once HANDYPAY_PLUGIN_DIR . 'includes/class-handypay-crypto.php';
		}
		$out['api_key']             = Handypay_Crypto::encrypt( (string) $out['api_key'] );
		$out['test_api_key']        = Handypay_Crypto::encrypt( (string) $out['test_api_key'] );
		$out['webhook_secret']      = Handypay_Crypto::encrypt( (string) $out['webhook_secret'] );
		$out['test_webhook_secret'] = Handypay_Crypto::encrypt( (string) $out['test_webhook_secret'] );

		return $out;
	}

	/** Accepts #rgb / #rrggbb / rgba()… Falls back to $default if invalid. */
	public static function sanitize_color( $value, $default = '' ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return $default;
		}
		// 3- or 6-digit hex.
		if ( preg_match( '/^#([A-Fa-f0-9]{3}|[A-Fa-f0-9]{6})$/', $value ) ) {
			return $value;
		}
		// rgba() / rgb()
		if ( preg_match( '/^rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}\s*(,\s*(0|1|0?\.\d+))?\s*\)$/i', $value ) ) {
			return $value;
		}
		return $default;
	}

	// ── Typed values that could not be saved ────────────────────────────────

	/** Keep what was typed when saving failed, so the form can show it once more. Never for keys or secrets. */
	public static function keep_typed( array $fields ) {
		$name  = self::TYPED . get_current_user_id();
		$typed = get_transient( $name );
		set_transient( $name, array_merge( is_array( $typed ) ? $typed : array(), $fields ), MINUTE_IN_SECONDS );
	}

	/** What keep_typed() kept, one time. */
	private static function take_typed() {
		$name  = self::TYPED . get_current_user_id();
		$typed = get_transient( $name );
		delete_transient( $name );
		return is_array( $typed ) ? $typed : array();
	}

	// ── Disconnect ──────────────────────────────────────────────────────────

	/** A key or the mode changed: what was remembered about the account may be about another one. */
	public static function forget_account( $old, $new ) {
		foreach ( array( 'api_key', 'test_api_key', 'test_mode' ) as $key ) {
			if ( ( is_array( $old ) ? $old[ $key ] ?? '' : '' ) !== ( is_array( $new ) ? $new[ $key ] ?? '' : '' ) ) {
				delete_transient( self::CONNECTION_TRANSIENT );
				delete_transient( Handypay_Service_Hub::ACCOUNT_TRANSIENT );
				delete_transient( Handypay_Service_Hub::ACCOUNT_TRANSIENT . '_wait' );
				return;
			}
		}
	}

	/**
	 * admin-post.php handler for Disconnect. HandyPay stops sending confirmations
	 * to this site, and the keys and signing secrets are removed from it. Payment
	 * records stay. The key itself can only be deleted in the portal.
	 */
	public static function handle_disconnect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		check_admin_referer( 'handypay_disconnect' );
		if ( self::is_fixed( 'api_key' ) || self::is_fixed( 'test_api_key' ) ) {
			add_settings_error( self::OPTION_NAME, 'handypay_disconnect', __( 'Not disconnected: the API key is set in wp-config.php. Remove that line first.', 'handypay-payments' ), 'error' );
			self::back_to_settings();
		}
		$opt    = get_option( self::OPTION_NAME, self::defaults() );
		$ends   = array();
		$failed = false;
		foreach ( array( 'live', 'test' ) as $mode ) {
			$key = (string) self::get( Handypay_Webhook_Setup::key_slot( $mode ), '' );
			if ( '' !== $key ) {
				$failed = is_wp_error( Handypay_Webhook_Setup::remove( $mode ) ) || $failed;
				// A copy of a shop holds the shop's own key. Deleting it would stop the shop.
				if ( ! Handypay_Webhook_Setup::is_copy( $mode ) ) {
					$ends[] = '<code>' . esc_html( substr( $key, -4 ) ) . '</code>';
				}
			}
		}
		foreach ( self::SECRETS as $slot ) {
			$opt[ $slot ] = '';
		}
		// The next account starts from the beginning, whatever was chosen for this one.
		$opt['test_mode']   = 0;
		$opt['mode_choice'] = '';
		self::save( $opt );
		update_option( Handypay_Api_Client::SUSPENDED_OPTION, 0, false );
		delete_option( 'handypay_onboarding_completed' );
		delete_transient( 'handypay_onboarding_sync' );
		delete_option( Handypay_Plan::OPTION );
		delete_metadata( 'user', 0, $GLOBALS['wpdb']->get_blog_prefix() . self::CONNECT_META, '', true ); // open connect requests of everybody

		$urls = self::portal_urls();
		$text = esc_html__( 'This site is disconnected from HandyPay and can no longer take payments. Your payment records are still here.', 'handypay-payments' );
		if ( $ends ) {
			$text .= ' ' . sprintf(
				/* translators: 1: link to the API keys page, 2: last four characters of the API key or keys */
				esc_html( _n( 'If no other website uses it, open your %1$s and delete the key ending in %2$s. A copy of a shop uses the same key as the shop: then keep it.', 'If no other website uses them, open your %1$s and delete the keys ending in %2$s. A copy of a shop uses the same keys as the shop: then keep them.', count( $ends ), 'handypay-payments' ) ),
				'<a href="' . esc_url( $urls['api_keys'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'HandyPay API keys', 'handypay-payments' ) . '</a>',
				implode( ', ', $ends )
			);
		}
		if ( $failed ) {
			$text .= ' ' . sprintf(
				/* translators: %s: link to the webhooks page */
				esc_html__( 'HandyPay did not answer when asked to stop sending payment confirmations here. Please delete this site under %s too.', 'handypay-payments' ),
				'<a href="' . esc_url( $urls['webhooks'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'webhooks', 'handypay-payments' ) . '</a>'
			);
		}
		add_settings_error( self::OPTION_NAME, 'handypay_disconnect', $text, $failed ? 'warning' : 'updated' );
		self::back_to_settings();
	}

	private static function back_to_settings() {
		set_transient( 'settings_errors', get_settings_errors(), 30 );
		wp_safe_redirect( self::tab_url() . '&settings-updated=1' );
		exit;
	}

	// ── Screen ──────────────────────────────────────────────────────────────

	/** Tab => its name. */
	private static function tabs() {
		return array(
			'connection' => __( 'Connection', 'handypay-payments' ),
			'checkout'   => __( 'Checkout', 'handypay-payments' ),
			'button'     => __( 'Button look', 'handypay-payments' ),
			'fonts'      => __( 'Fonts', 'handypay-payments' ),
			'advanced'   => __( 'Advanced', 'handypay-payments' ),
		);
	}

	public static function tab_url( $tab = 'connection' ) {
		return admin_url( 'admin.php?page=' . self::MENU_SLUG . ( 'connection' === $tab ? '' : '&tab=' . $tab ) );
	}

	/** The name of this website as people read it, or its address when it has none. */
	private static function site_name() {
		$name = trim( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
		return '' !== $name ? $name : (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}

	/** Said next to every Connect button. */
	public static function connect_hint() {
		return __( 'You approve this site in the HandyPay portal and come straight back. New to HandyPay? You can create a free account there; have your ID and bank details ready.', 'handypay-payments' );
	}

	/** There is a key, but the security keys in wp-config.php changed since it was saved. */
	public static function key_unreadable() {
		$saved = get_option( self::OPTION_NAME, array() );
		return ! self::is_fixed( 'api_key' ) && is_array( $saved ) && 0 === strpos( (string) ( $saved['api_key'] ?? '' ), 'hpenc1:' ) && 0 !== strpos( (string) self::get( 'api_key', '' ), 'hp_' );
	}

	public static function unreadable_text() {
		return __( 'The security keys of this website changed, so the saved HandyPay key can no longer be read and customers cannot pay. Press Connect HandyPay to fix it. Is this a copy of your shop? Then do nothing.', 'handypay-payments' );
	}

	/** Portal page where the merchant approves this site; it sends them back to $page with a key. */
	public static function connect_url( $page ) {
		return add_query_arg(
			array(
				'return_url' => rawurlencode( admin_url( 'admin.php?page=' . $page ) ),
				'state'      => self::issue_connect_state(),
				'site_name'  => rawurlencode( self::site_name() ),
				// Built like return_url: a shop can have its WordPress on another address than its pages.
				'site_url'   => rawurlencode( site_url( '/', 'admin' ) ),
			),
			self::portal_urls()['connect']
		);
	}

	/** The pay button's real styles and the merchant's own fonts, for the previews here and in the setup steps. */
	public static function assets() {
		if ( ! Handypay_App_Shell::is_app_screen() || ! in_array( Handypay_App_Shell::current_page(), array( self::MENU_SLUG, Handypay_Setup_Wizard::MENU_SLUG ), true ) ) {
			return;
		}
		Handypay_Plugin::register_frontend_assets();
		wp_enqueue_style( 'handypay' );
		wp_add_inline_style( 'handypay', Handypay_Fonts::all_custom_font_face_css() );
		wp_enqueue_script( 'handypay-settings', HANDYPAY_PLUGIN_URL . 'assets/js/handypay-settings.js', array(), HANDYPAY_VERSION, true );
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tabs = array();
		foreach ( self::tabs() as $key => $name ) {
			$tabs[ $key ] = array( $name, self::tab_url( $key ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which tab to show.
		$tab   = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		$tab   = isset( $tabs[ $tab ] ) ? $tab : 'connection';
		$typed = self::take_typed();

		Handypay_UI::page_start( __( 'Settings', 'handypay-payments' ), __( 'Your HandyPay connection, and how paying looks and works on this site.', 'handypay-payments' ), '', array( 'narrow' => true ) );
		settings_errors();
		echo '<div>' . Handypay_UI::tabs( $tabs, $tab, __( 'Settings', 'handypay-payments' ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by tabs().
		switch ( $tab ) {
			case 'checkout':
				$this->checkout_tab();
				break;
			case 'button':
				$this->button_tab();
				break;
			case 'fonts':
				Handypay_Admin_Fonts::render_tab( $typed );
				break;
			case 'advanced':
				$this->advanced_tab( $typed );
				break;
			default:
				$this->connection_tab( $typed );
		}
		Handypay_UI::page_end();
	}

	// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Handypay_UI and the field helpers below return escaped markup; everything else is escaped where it is printed.

	// ── Form parts ──────────────────────────────────────────────────────────

	/** Form of one tab. $fields are the settings on it; see sanitize() for what happens to the others. */
	private static function form_start( $title, $text, array $fields ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'options.php' ) ) . '" class="hpu-card">';
		settings_fields( self::OPTION_GROUP );
		echo '<input type="hidden" name="' . esc_attr( self::name( '_fields' ) ) . '" value="' . esc_attr( implode( ',', array_diff( $fields, array_filter( $fields, array( __CLASS__, 'is_fixed' ) ) ) ) ) . '">'
			. '<div class="hpu-card__head"><div><h2>' . esc_html( $title ) . '</h2><p class="hpu-card__sub">' . esc_html( $text ) . '</p></div></div>';
	}

	private static function form_end() {
		echo '<div class="hpu-card__foot">' . Handypay_UI::button( __( 'Save changes', 'handypay-payments' ), array( 'type' => 'submit', 'variant' => 'primary' ) ) . '</div></form>';
	}

	private static function name( $key ) {
		return self::OPTION_NAME . '[' . $key . ']';
	}

	/** Input with its label, help and, after a failed save, what was wrong with it. */
	private static function text_field( $key, $label, $help, array $attrs = array(), $error = '' ) {
		if ( self::is_fixed( $key ) ) {
			/* translators: %s: name of a constant */
			$help  = sprintf( __( 'Set by %s in wp-config.php.', 'handypay-payments' ), '<code>' . self::CONSTANTS[ $key ] . '</code>' );
			$attrs = array( 'disabled' => true ) + $attrs;
		}
		$id      = 'hp-' . $key;
		$control = Handypay_UI::input(
			$attrs + array(
				'id'               => $id,
				'name'             => self::name( $key ),
				'value'            => (string) self::get( $key, self::defaults()[ $key ] ),
				'aria-describedby' => trim( ( '' !== $error ? "$id-error " : '' ) . ( '' !== $help ? "$id-help" : '' ) ),
				'aria-invalid'     => '' !== $error ? 'true' : false,
			)
		);
		return Handypay_UI::field( $id, $label, $control . self::error_line( $id, $error ), $help );
	}

	private static function error_line( $id, $error ) {
		return '' === $error ? '' : '<p class="hpu-error" id="' . esc_attr( $id ) . '-error">' . esc_html( $error ) . '</p>';
	}

	/** A key or signing secret. What is stored is never printed. */
	private static function secret_field( $key, $label, $help ) {
		return self::text_field(
			$key,
			$label,
			$help,
			array(
				'type'         => 'password',
				'value'        => '',
				'autocomplete' => 'off',
				'placeholder'  => '' !== (string) self::get( $key, '' ) ? __( 'Saved. Leave empty to keep it.', 'handypay-payments' ) : '',
			)
		);
	}

	/** Colour as text, with a picker beside it that fills it in. */
	public static function color_field( $key, $label, $help = '' ) {
		$value   = (string) self::get( $key, self::defaults()[ $key ] );
		$hex     = preg_match( '/^#[0-9a-f]{3}$/i', $value ) ? '#' . $value[1] . $value[1] . $value[2] . $value[2] . $value[3] . $value[3] : $value;
		$id      = 'hp-' . $key;
		$control = '<div class="hpu-inputrow">' . Handypay_UI::input(
			array(
				'type'          => 'color',
				'class'         => 'hpu-swatch',
				'value'         => preg_match( '/^#[0-9a-f]{6}$/i', $hex ) ? strtolower( $hex ) : self::defaults()[ $key ],
				'data-hp-color' => $id,
				/* translators: %s: name of the field, for example "Button colour" */
				'aria-label'    => sprintf( __( '%s: pick', 'handypay-payments' ), $label ),
			)
		) . Handypay_UI::input(
			array(
				'id'               => $id,
				'name'             => self::name( $key ),
				'value'            => $value,
				'required'         => true,
				'spellcheck'       => 'false',
				'pattern'          => '#([A-Fa-f0-9]{3}|[A-Fa-f0-9]{6})|rgba?\([0-9., ]+\)',
				'title'            => __( 'A colour like #11ac35', 'handypay-payments' ),
				'data-hp-look'     => $key,
				'aria-describedby' => '' !== $help ? "$id-help" : false,
			)
		) . '</div>';
		return Handypay_UI::field( $id, $label, $control, $help );
	}

	/** Text on the button. */
	public static function button_text_field() {
		return self::text_field( 'button_text', __( 'Text', 'handypay-payments' ), __( 'Used by every button that has no text of its own.', 'handypay-payments' ), array( 'required' => true, 'data-hp-look' => 'button_text' ) );
	}

	/** The pay button as customers see it; handypay-settings.js keeps it up to date with the fields. */
	public static function button_preview() {
		$look  = array();
		foreach ( self::defaults() as $key => $default ) {
			$look[ $key ] = self::get( $key, $default );
		}
		$font  = Handypay_Fonts::resolve( (string) $look['button_font_family'] );
		$style = sprintf(
			'--handypay-bg:%s;--handypay-text:%s;--handypay-hover-bg:%s;--handypay-radius:%dpx;--handypay-padding-y:%dpx;--handypay-padding-x:%dpx;--handypay-font-size:%dpx;--handypay-font-weight:%d;--handypay-font-family:%s;',
			$look['button_bg'],
			$look['button_text_color'],
			$look['button_hover_bg'],
			$look['button_radius'],
			$look['button_padding_y'],
			$look['button_padding_x'],
			$look['button_font_size'],
			$look['button_font_weight'],
			$font['family']
		);
		return '<div class="hpu-stage"><div class="handypay-pay" data-hp-preview style="' . esc_attr( $style ) . '"><button type="button" class="handypay-button" tabindex="-1"><span class="handypay-button__label">' . esc_html( $look['button_text'] ) . '</span></button></div>'
			. '<p class="hpu-help">' . esc_html__( 'Preview. It follows what you change here; nothing is saved yet.', 'handypay-payments' ) . '</p></div>';
	}

	// ── Connection ──────────────────────────────────────────────────────────

	private function connection_tab( array $typed ) {
		$live = '' !== (string) self::get( 'api_key', '' );
		$test = '' !== (string) self::get( 'test_api_key', '' );
		$urls = self::portal_urls();
		$keys = '<a class="hpu-link" href="' . esc_url( $urls['api_keys'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'API keys in the HandyPay portal', 'handypay-payments' ) . '</a>';

		if ( ! $live ) {
			echo '<section class="hpu-card">' . Handypay_UI::empty_state(
				'link',
				$test ? __( 'Connect HandyPay for real payments', 'handypay-payments' ) : __( 'Connect your HandyPay account', 'handypay-payments' ),
				self::key_unreadable() ? self::unreadable_text() : ( $test ? __( 'This site has a test key only, so nobody can pay for real yet.', 'handypay-payments' ) . ' ' : '' ) . self::connect_hint(),
				Handypay_UI::button( __( 'Connect HandyPay', 'handypay-payments' ), array( 'href' => self::connect_url( self::MENU_SLUG ), 'variant' => 'primary' ) )
			) . '</section>';
		}
		// With a test key only and test mode off there is nothing to report: the card above says it.
		if ( $live || ( $test && self::is_test_mode() ) ) {
			$this->health_card();
		}

		self::form_start(
			__( 'Keys and test mode', 'handypay-payments' ),
			$live ? __( 'Connect fills in the live key. The test key is only needed for test mode.', 'handypay-payments' ) : __( 'Prefer to do it by hand? Paste a key from the HandyPay portal.', 'handypay-payments' ),
			array( 'api_key', 'test_api_key', 'test_mode' )
		);
		$errors = array_column( get_settings_errors( self::OPTION_NAME ), 'message', 'code' );
		$error  = $errors['handypay_test_mode'] ?? '';
		echo '<div class="hpu-card__body hpu-stack"><div class="hpu-formgrid">'
			/* translators: %s: link to the API keys page */
			. self::secret_field( 'api_key', __( 'Live key', 'handypay-payments' ), sprintf( __( 'Starts with hp_live_. Find it under %s.', 'handypay-payments' ), $keys ) )
			. self::secret_field( 'test_api_key', __( 'Test key', 'handypay-payments' ), __( 'Starts with hp_test_. Create it in the same place.', 'handypay-payments' ) )
			. '</div><div>'
			. Handypay_UI::checkbox(
				array(
					'name'             => self::name( 'test_mode' ),
					'checked'          => self::is_test_mode() || ! empty( $typed['test_mode'] ),
					'aria-describedby' => '' !== $error ? 'hp-test_mode-error' : false,
					'aria-invalid'     => '' !== $error ? 'true' : false,
				),
				__( 'Test mode', 'handypay-payments' ),
				__( 'Try the whole checkout without real money: only test cards work, on every button and in WooCommerce. Customers cannot pay while it is on.', 'handypay-payments' )
			) . self::error_line( 'hp-test_mode', $error ) . '</div></div>';
		self::form_end();

		if ( $live || $test ) {
			$this->disconnect_card();
		}
	}

	/** One line of the health list: what, how it is, and what that means. */
	private static function health_row( $what, $word, $tone, $text ) {
		return '<li><div><strong>' . esc_html( $what ) . '</strong><p class="hpu-muted">' . esc_html( $text ) . '</p></div>' . Handypay_UI::badge( '', $word, $tone ) . '</li>';
	}

	private function health_card() {
		$account = Handypay_Service_Hub::account_summary();
		$test    = self::is_test_mode();
		$email   = (string) ( $account['email'] ?? '' );
		$state   = Handypay_Service_Hub::account_state();
		$stopped = in_array( $state, array( 'none', 'unfinished', 'paused', 'refused', 'suspended', 'unreachable' ), true );
		if ( $test ) {
			$badge = Handypay_UI::badge( 'test', __( 'Test mode', 'handypay-payments' ) );
		} elseif ( $stopped ) {
			$badge = Handypay_UI::badge( '', __( 'Not taking payments', 'handypay-payments' ), 'danger' );
		} elseif ( 'ready' === $state ) {
			$badge = Handypay_UI::badge( 'active', __( 'Taking live payments', 'handypay-payments' ) );
		} else {
			$badge = Handypay_UI::badge( '', __( 'Not checked yet', 'handypay-payments' ) );
		}
		echo '<section class="hpu-card"><div class="hpu-card__head"><div><h2>' . esc_html( $stopped ? __( 'HandyPay connection', 'handypay-payments' ) : __( 'Connected to HandyPay', 'handypay-payments' ) ) . '</h2>'
			/* translators: %s: email address of the HandyPay account */
			. ( '' !== $email ? '<p class="hpu-card__sub">' . esc_html( sprintf( __( 'Account: %s', 'handypay-payments' ), $email ) ) . '</p>' : '' ) . '</div>'
			. $badge . '</div><div class="hpu-card__body"><ul class="hpu-rows">';

		$check = self::get_connection_status();
		$words = array(
			'unfinished'  => __( 'Account not finished', 'handypay-payments' ),
			'paused'      => __( 'Payments paused', 'handypay-payments' ),
			'refused'     => __( 'Not accepted', 'handypay-payments' ),
			'suspended'   => __( 'Suspended', 'handypay-payments' ),
			'unreachable' => __( 'No connection', 'handypay-payments' ),
		);
		if ( 'none' === $state ) {
			$row = array( __( 'Missing', 'handypay-payments' ), 'danger', __( 'Nobody can pay on this site without it. Add it below.', 'handypay-payments' ) );
		} elseif ( isset( $words[ $state ] ) ) {
			$row = array( $words[ $state ], 'danger', Handypay_Service_Hub::state_text( $state ) );
		} elseif ( 'ready' !== $state && $check && empty( $check['ok'] ) ) {
			$row = array( __( 'Not working', 'handypay-payments' ), 'danger', (string) ( $check['error'] ?? '' ) );
		} elseif ( $check && ! empty( $check['ok'] ) ) {
			/* translators: %s: how long ago, for example "5 minutes" */
			$row = array( __( 'Working', 'handypay-payments' ), 'success', sprintf( __( 'Checked %s ago.', 'handypay-payments' ), human_time_diff( (int) $check['checked_at'] ) ) );
		} elseif ( 'ready' === $state ) {
			$row = array( __( 'Working', 'handypay-payments' ), 'success', __( 'HandyPay accepts the key.', 'handypay-payments' ) );
		} else {
			$row = array( __( 'Not checked yet', 'handypay-payments' ), '', __( 'HandyPay has not answered so far. Press Test connection to ask again.', 'handypay-payments' ) );
		}
		echo self::health_row( $test ? __( 'Test key', 'handypay-payments' ) : __( 'Live key', 'handypay-payments' ), $row[0], $row[1], $row[2] );
		foreach ( array( 'live' => __( 'Confirmations of live payments', 'handypay-payments' ), 'test' => __( 'Confirmations of test payments', 'handypay-payments' ) ) as $mode => $what ) {
			if ( '' !== (string) self::get( Handypay_Webhook_Setup::key_slot( $mode ), '' ) ) {
				$row = self::confirmations( $mode );
				echo self::health_row( $what, $row[0], $row[1], $row[2] );
			}
		}
		echo '</ul></div><div class="hpu-card__foot"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="handypay_test_connection">';
		wp_nonce_field( 'handypay_test_connection' );
		echo Handypay_UI::button( __( 'Test connection', 'handypay-payments' ), array( 'type' => 'submit' ) ) . '</form>'
			. ( in_array( $state, array( 'refused', 'none', 'suspended' ), true ) ? '' : Handypay_UI::button( __( 'Repair connection', 'handypay-payments' ), array( 'href' => Handypay_Webhook_Setup::repair_url() ) ) )
			. ( in_array( $state, array( 'unfinished', 'paused' ), true ) ? Handypay_UI::button( __( 'Open HandyPay portal', 'handypay-payments' ), array( 'href' => 'https://merchant.handypay.me/dashboard', 'new_tab' => true, 'variant' => 'primary' ) ) : '' )
			. ( self::is_fixed( 'api_key' ) || 'suspended' === $state || '' === (string) self::get( 'api_key', '' ) ? '' : Handypay_UI::button( __( 'Connect again', 'handypay-payments' ), array( 'href' => self::connect_url( self::MENU_SLUG ), 'variant' => 'refused' === $state && ! $test ? 'primary' : '' ) ) ) . '</div></section>';
	}

	/** What the plugin really knows about payment confirmations. @return array{0:string,1:string,2:string} Word, tone, meaning. */
	private static function confirmations( $mode ) {
		$state = Handypay_Webhook_Setup::state( $mode );
		if ( 'local' === $state['status'] ) {
			return array( __( 'Not set up', 'handypay-payments' ), '', Handypay_Webhook_Setup::local_text( $mode ) );
		}
		if ( '' === $state['status'] || 'working' === $state['status'] ) {
			return array( __( 'Not checked yet', 'handypay-payments' ), '', __( 'Press Repair connection to check now.', 'handypay-payments' ) );
		}
		if ( 'ok' !== $state['status'] ) {
			return array( __( 'Needs attention', 'handypay-payments' ), 'failed' === $state['status'] ? 'danger' : 'warning', Handypay_Webhook_Setup::problem_text( $mode, $state ) );
		}
		if ( '' !== $state['last_error'] ) {
			return array( __( 'Needs attention', 'handypay-payments' ), 'warning', Handypay_Webhook_Setup::problem_text( $mode, $state ) );
		}
		/* translators: %s: how long ago, for example "5 minutes" */
		return array( __( 'Set up', 'handypay-payments' ), 'success', sprintf( __( 'HandyPay tells this site when somebody has paid. Checked %s ago.', 'handypay-payments' ), human_time_diff( (int) $state['checked_at'] ) ) );
	}

	private function disconnect_card() {
		echo '<section class="hpu-card"><div class="hpu-card__head"><div><h2>' . esc_html__( 'Disconnect this site', 'handypay-payments' ) . '</h2><p class="hpu-card__sub">'
			. esc_html__( 'Customers can no longer pay here, and HandyPay stops sending confirmations. Your payment records stay, and your HandyPay account is not changed.', 'handypay-payments' ) . '</p></div></div><div class="hpu-card__body">';
		if ( self::is_fixed( 'api_key' ) || self::is_fixed( 'test_api_key' ) ) {
			echo '<p>' . esc_html__( 'The key is set in wp-config.php. Remove that line there to disconnect.', 'handypay-payments' ) . '</p>';
		} else {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . Handypay_UI::attrs(
				array(
					'data-hpu-confirm-title' => __( 'Disconnect HandyPay?', 'handypay-payments' ),
					'data-hpu-confirm'       => __( 'Nobody can pay on this site until you connect again. Subscriptions keep renewing at HandyPay, but this site will not hear about it.', 'handypay-payments' ),
					'data-hpu-confirm-ok'    => __( 'Disconnect', 'handypay-payments' ),
				)
			) . '><input type="hidden" name="action" value="handypay_disconnect">';
			wp_nonce_field( 'handypay_disconnect' );
			echo Handypay_UI::button( __( 'Disconnect', 'handypay-payments' ), array( 'type' => 'submit' ) ) . '</form>';
		}
		echo '</div></section>';
	}

	// ── Checkout ────────────────────────────────────────────────────────────

	private function checkout_tab() {
		self::form_start(
			__( 'Checkout', 'handypay-payments' ),
			__( 'What happens before and after a customer pays with one of your buttons.', 'handypay-payments' ),
			array( 'success_page_id', 'cancel_page_id', 'default_currency', 'show_powered_by' )
		);
		echo '<div class="hpu-card__body hpu-formgrid">';
		foreach ( array(
			'success_page_id' => array( __( 'Page after paying', 'handypay-payments' ), __( 'For example a page that says thank you.', 'handypay-payments' ) ),
			'cancel_page_id'  => array( __( 'Page after cancelling', 'handypay-payments' ), __( 'Shown when a customer goes back without paying.', 'handypay-payments' ) ),
		) as $key => $words ) {
			echo '<div class="hpu-field"><label for="hp-' . esc_attr( $key ) . '">' . esc_html( $words[0] ) . '</label>';
			$this->field_page( array( 'key' => $key ) );
			echo '<p class="hpu-help">' . esc_html( $words[1] ) . '</p></div>';
		}
		echo Handypay_UI::field(
			'hp-default_currency',
			__( 'Default currency', 'handypay-payments' ),
			Handypay_UI::select( array( 'id' => 'hp-default_currency', 'name' => self::name( 'default_currency' ), 'aria-describedby' => 'hp-default_currency-help' ), self::currencies(), self::default_currency() ),
			__( 'Buttons without a currency of their own charge in this one. If you change it, check the prices on your pages.', 'handypay-payments' ),
			'is-wide'
		) . '<div class="is-wide">' . Handypay_UI::checkbox(
			array( 'name' => self::name( 'show_powered_by' ), 'checked' => (bool) self::get( 'show_powered_by', 0 ) ),
			__( 'Show "Secure checkout powered by HandyPay" on payment pages', 'handypay-payments' ),
			__( 'A small line under the button. Off unless you turn it on.', 'handypay-payments' )
		) . '</div></div>';
		self::form_end();
	}

	/** Menu of the site's pages. */
	public function field_page( $args ) {
		$menu = wp_dropdown_pages(
			array(
				'echo'              => 0,
				'id'                => 'hp-' . esc_attr( $args['key'] ),
				'class'             => 'hpu-input',
				'name'              => esc_attr( self::name( $args['key'] ) ),
				'selected'          => (int) self::get( $args['key'], 0 ),
				'show_option_none'  => esc_html__( 'Home page', 'handypay-payments' ),
				'option_none_value' => 0,
			)
		);
		// wp_kses_post() would strip the whole menu, so allow exactly what wp_dropdown_pages() builds.
		echo $menu ? wp_kses(
			$menu,
			array(
				'select' => array( 'name' => true, 'id' => true, 'class' => true ),
				'option' => array( 'value' => true, 'selected' => true, 'class' => true ),
			)
		) : '<p class="hpu-muted">' . esc_html__( 'This site has no published pages yet, so customers return to the home page.', 'handypay-payments' ) . '</p>';
	}

	// ── Button look ─────────────────────────────────────────────────────────

	private function button_tab() {
		$sizes   = array(
			'button_padding_y' => array( __( 'Space above and below', 'handypay-payments' ), 0, 40 ),
			'button_padding_x' => array( __( 'Space left and right', 'handypay-payments' ), 0, 80 ),
			'button_font_size' => array( __( 'Text size', 'handypay-payments' ), 10, 28 ),
			'button_radius'    => array( __( 'Round corners', 'handypay-payments' ), 0, 40 ),
		);
		$presets = array( 'sm' => __( 'Small', 'handypay-payments' ), 'md' => __( 'Medium', 'handypay-payments' ), 'lg' => __( 'Large', 'handypay-payments' ) );

		self::form_start(
			__( 'Button look', 'handypay-payments' ),
			__( 'For every pay button on this site. A button can still have colours of its own.', 'handypay-payments' ),
			array_merge( array( 'button_text', 'button_bg', 'button_text_color', 'button_hover_bg', 'button_font_weight', 'button_font_family' ), array_keys( $sizes ) )
		);
		echo self::button_preview() . '<div class="hpu-card__body hpu-formgrid"><div class="is-wide">' . self::button_text_field() . '</div>'
			. self::color_field( 'button_bg', __( 'Button colour', 'handypay-payments' ) )
			. self::color_field( 'button_text_color', __( 'Text colour', 'handypay-payments' ) )
			. self::color_field( 'button_hover_bg', __( 'Colour when pointed at', 'handypay-payments' ), __( 'A little darker than the button colour works best.', 'handypay-payments' ) )
			. '<div class="hpu-field" role="group" aria-labelledby="hp-size"><span class="hpu-label" id="hp-size">' . esc_html__( 'Size', 'handypay-payments' ) . '</span><div class="hpu-actions">';
		foreach ( self::size_presets() as $key => $size ) {
			$values = array( 'button_padding_y' => $size['padding_y'], 'button_padding_x' => $size['padding_x'], 'button_font_size' => $size['font_size'], 'button_radius' => $size['radius'] );
			echo Handypay_UI::button( $presets[ $key ], array( 'data-hp-preset' => wp_json_encode( $values ), 'aria-pressed' => 'false' ) );
		}
		echo '</div><p class="hpu-help">' . esc_html__( 'Fills in the exact sizes below.', 'handypay-payments' ) . '</p></div>'
			. '<details class="hpu-details is-wide"><summary>' . esc_html__( 'Exact sizes', 'handypay-payments' ) . '</summary><div class="hpu-formgrid">';
		foreach ( $sizes as $key => $size ) {
			echo self::text_field( $key, $size[0], __( 'Pixels', 'handypay-payments' ), array( 'type' => 'number', 'min' => $size[1], 'max' => $size[2], 'step' => 1, 'required' => true, 'data-hp-look' => $key ) );
		}
		echo '</div></details>' . Handypay_UI::field( 'hp-button_font_family', __( 'Font', 'handypay-payments' ), self::font_menu(), sprintf( /* translators: %s: link to the Fonts tab */ __( 'Your own fonts are added under %s.', 'handypay-payments' ), '<a class="hpu-link" href="' . esc_url( self::tab_url( 'fonts' ) ) . '">' . esc_html__( 'Fonts', 'handypay-payments' ) . '</a>' ) )
			. Handypay_UI::field(
				'hp-button_font_weight',
				__( 'Thickness', 'handypay-payments' ),
				Handypay_UI::select(
					array( 'id' => 'hp-button_font_weight', 'name' => self::name( 'button_font_weight' ), 'data-hp-look' => 'button_font_weight' ),
					array( 400 => __( 'Regular', 'handypay-payments' ), 500 => __( 'Medium', 'handypay-payments' ), 600 => __( 'Semibold', 'handypay-payments' ), 700 => __( 'Bold', 'handypay-payments' ), 800 => __( 'Extra bold', 'handypay-payments' ) ),
					(string) self::get( 'button_font_weight', 600 )
				)
			) . '</div>';
		self::form_end();
	}

	/** Every font, grouped; each option carries what the preview needs to show it. */
	private static function font_menu() {
		$groups = array();
		foreach ( Handypay_Fonts::all_choices() as $font ) {
			$look = Handypay_Fonts::resolve( $font['id'] );
			$groups[ $font['group'] ] = ( $groups[ $font['group'] ] ?? '' ) . '<option' . Handypay_UI::attrs(
				array(
					'value'           => $font['id'],
					'selected'        => (string) self::get( 'button_font_family', 'inter' ) === (string) $font['id'],
					'data-family'     => $look['family'],
					'data-stylesheet' => (string) $look['stylesheet'],
				)
			) . '>' . esc_html( $font['label'] ) . '</option>';
		}
		$html = '<select class="hpu-input" id="hp-button_font_family" name="' . esc_attr( self::name( 'button_font_family' ) ) . '" data-hp-look="button_font_family" aria-describedby="hp-button_font_family-help">';
		foreach ( $groups as $name => $options ) {
			$html .= '<optgroup label="' . esc_attr( $name ) . '">' . $options . '</optgroup>';
		}
		return $html . '</select>';
	}

	// ── Advanced ────────────────────────────────────────────────────────────

	private function advanced_tab( array $typed ) {
		self::form_start(
			__( 'Technical settings', 'handypay-payments' ),
			__( 'HandyPay fills these in by itself. Change them only if HandyPay support asks you to.', 'handypay-payments' ),
			array( 'api_base', 'webhook_secret', 'test_webhook_secret' )
		);
		$errors = array_column( get_settings_errors( self::OPTION_NAME ), 'message', 'code' );
		$attrs  = array( 'type' => 'url', 'placeholder' => HANDYPAY_API_BASE_DEFAULT ) + ( isset( $typed['api_base'] ) ? array( 'value' => $typed['api_base'] ) : array() );
		echo '<div class="hpu-card__body hpu-formgrid"><div class="is-wide">'
			. self::text_field( 'api_base', __( 'API address', 'handypay-payments' ), __( 'Where this site reaches HandyPay. Only official HandyPay addresses are accepted.', 'handypay-payments' ), $attrs, $errors['handypay_api_base'] ?? '' ) . '</div>'
			. self::secret_field( 'webhook_secret', __( 'Signing secret, live', 'handypay-payments' ), __( 'Proves that a confirmation really comes from HandyPay.', 'handypay-payments' ) )
			. self::secret_field( 'test_webhook_secret', __( 'Signing secret, test', 'handypay-payments' ), __( 'The same for test payments.', 'handypay-payments' ) ) . '</div>';
		self::form_end();

		$example = '[handypay_pay amount="50.00" currency="USD" description="Consulting hour" button_text="Pay now"]';
		$parts   = array(
			'amount'         => __( 'The price, for example 50.00. Needed unless you use link.', 'handypay-payments' ),
			'currency'       => __( 'Three letters, for example JMD. Without it, the default currency is charged.', 'handypay-payments' ),
			'description'    => __( 'What the customer pays for. They see it at checkout.', 'handypay-payments' ),
			'button_text'    => __( 'Text on this button, instead of the usual one.', 'handypay-payments' ),
			'quantity'       => __( 'How many. 1 when left out.', 'handypay-payments' ),
			'customer_email' => __( 'Fills in the email address at checkout.', 'handypay-payments' ),
			'link'           => __( 'The short name of a saved payment button. It brings its own price and look.', 'handypay-payments' ),
		);
		echo '<section class="hpu-card"><div class="hpu-card__head"><div><h2>' . esc_html__( 'Pay button as a shortcode', 'handypay-payments' ) . '</h2><p class="hpu-card__sub">' . esc_html__( 'Paste this into any page or post. In the block editor you can also add the HandyPay block.', 'handypay-payments' ) . '</p></div>'
			. Handypay_UI::button( __( 'Copy', 'handypay-payments' ), array( 'size' => 'sm', 'icon' => 'copy', 'data-hpu-copy' => $example ) ) . '</div><div class="hpu-card__body hpu-stack"><code class="hpu-mono">' . esc_html( $example ) . '</code><dl class="hpu-facts hpu-facts--text">';
		foreach ( $parts as $name => $text ) {
			echo '<dt><code class="hpu-mono">' . esc_html( $name ) . '</code></dt><dd>' . esc_html( $text ) . '</dd>';
		}
		echo '</dl></div></section>';
	}
	// phpcs:enable
}
