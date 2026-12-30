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
			// No dedicated /webhooks page in the portal yet — point users at api-keys
			// since that's the integration hub. Update once the portal grows a real
			// webhooks management screen.
			'webhooks' => 'https://merchant.handypay.me/dashboard/api-keys?source=wp-plugin&tab=webhooks',
			/**
			 * One-click connect page in the merchant portal. The plugin appends
			 * &return_url=<wp-admin-url>&state=<nonce>&site_name=&site_url= at call
			 * time; the page creates an API key and redirects back with it.
			 */
			'connect'  => 'https://merchant.handypay.me/connect-wp',
		);
		return apply_filters( 'handypay_portal_urls', $defaults );
	}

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
		// Allow constant overrides from wp-config.php (preferred for prod).
		if ( 'api_base' === $key && defined( 'HANDYPAY_API_BASE' ) ) {
			return HANDYPAY_API_BASE;
		}
		if ( 'api_key' === $key && defined( 'HANDYPAY_API_KEY' ) ) {
			return HANDYPAY_API_KEY;
		}
		if ( 'test_api_key' === $key && defined( 'HANDYPAY_TEST_API_KEY' ) ) {
			return HANDYPAY_TEST_API_KEY;
		}
		if ( 'webhook_secret' === $key && defined( 'HANDYPAY_WEBHOOK_SECRET' ) ) {
			return HANDYPAY_WEBHOOK_SECRET;
		}
		$value = isset( $all[ $key ] ) ? $all[ $key ] : $fallback;
		// Transparently decrypt secrets if encryption was applied at save-time.
		if ( in_array( $key, array( 'api_key', 'test_api_key', 'webhook_secret', 'test_webhook_secret' ), true ) ) {
			if ( ! class_exists( 'Handypay_Crypto' ) ) {
				require_once HANDYPAY_PLUGIN_DIR . 'includes/class-handypay-crypto.php';
			}
			return Handypay_Crypto::decrypt( (string) $value );
		}
		return $value;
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
		$client  = new Handypay_Api_Client();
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

	/** Orange strip whenever test mode is on: HandyPay screens, the main dashboard, WooCommerce orders and settings. */
	public static function maybe_render_test_mode_banner() {
		if ( ! self::is_test_mode() ) {
			if ( 'live' === get_transient( 'handypay_mode_defaulted_notice' ) && current_user_can( 'manage_options' ) ) {
				delete_transient( 'handypay_mode_defaulted_notice' );
				echo '<div class="notice notice-success"><p><strong>HandyPay:</strong> ' . esc_html__( 'You are live. Payments now settle to your real account.', 'handypay-payments' ) . '</p></div>';
			}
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
			if ( $has_live && ( ! $has_test || get_option( 'handypay_onboarding_completed', 0 ) ) ) {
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
			'webhook_restored'   => __( 'HandyPay had stopped sending payment confirmations to this site, and they are on again now. Payments made in between may still show as pending here. Compare them with your HandyPay portal.', 'handypay-payments' ),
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
		add_action( 'admin_post_handypay_test_connection', array( $this, 'handle_test_connection' ) );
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
		$screen  = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$on_hp   = $screen && ( 'dashboard' === $screen->id || false !== strpos( (string) $screen->id, 'handypay' ) );
		$failing = 'failed' === $state['status'];
		$unset   = ! self::get( Handypay_Webhook_Setup::secret_slot( $mode ), '' ) && 'local' !== $state['status'];
		if ( ! $failing && ! ( $on_hp && ( $unset || in_array( $state['status'], array( 'moved', 'partial' ), true ) ) ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>HandyPay:</strong> ' . esc_html( Handypay_Webhook_Setup::problem_text( $mode, $state ) );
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
			esc_html__( 'API base URL is pointed at %s — not an official HandyPay endpoint. If you didn\'t change this on purpose, reset it in HandyPay → Settings immediately. Your API key is being sent to that host on every transaction.', 'handypay-payments'),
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
		self::save( $existing );
		delete_transient( self::CONNECTION_TRANSIENT );
		// Fresh connect = potentially a different account; drop any stale suspended flag
		// and the cached plan (a previously-Pro state must not carry over).
		if ( class_exists( 'Handypay_Api_Client' ) ) {
			update_option( Handypay_Api_Client::SUSPENDED_OPTION, 0, false );
		}
		if ( class_exists( 'Handypay_Plan' ) ) {
			delete_option( Handypay_Plan::OPTION );
		}

		if ( self::is_test_mode() ) {
			add_settings_error( self::OPTION_NAME, 'handypay_connected', __( 'HandyPay connected. You are still in test mode, so only test cards work. Turn off test mode in Settings when you are ready for real payments.', 'handypay-payments' ), 'warning' );
		} elseif ( $left_test_mode ) {
			add_settings_error( self::OPTION_NAME, 'handypay_connected', __( 'HandyPay connected. Test mode was switched off because this site has no test API key. Your payment button is ready to use.', 'handypay-payments' ), 'updated' );
		} else {
			add_settings_error( self::OPTION_NAME, 'handypay_connected', __( 'HandyPay connected. Your payment button is ready to use.', 'handypay-payments'), 'updated' );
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
	 * Random single-use connect state, bound to the current admin (15-minute
	 * TTL). Unlike a WP nonce it is consumed on use, so a state that leaks via
	 * the portal round-trip (access logs, Referer) cannot be replayed to swap
	 * in a different account's API key.
	 */
	public static function issue_connect_state() {
		$state = wp_generate_password( 32, false );
		set_transient( 'handypay_connect_state_' . get_current_user_id(), $state, 15 * MINUTE_IN_SECONDS );
		return $state;
	}

	/** Validate + burn a connect state. Falls back to the legacy nonce for connects started pre-update. */
	private static function consume_connect_state( $state ) {
		$key    = 'handypay_connect_state_' . get_current_user_id();
		$stored = (string) get_transient( $key );
		if ( '' !== $stored && is_string( $state ) && hash_equals( $stored, (string) $state ) ) {
			delete_transient( $key );
			return true;
		}
		return $state && false !== wp_verify_nonce( $state, 'handypay_connect' );
	}

	/** Show a sitewide admin notice until the plugin is configured. */
	public function maybe_render_setup_notice() {
		if ( self::is_fully_configured() ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// Don't double-notice on our own settings page (we render the empty state there).
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && strpos( (string) $screen->id, 'handypay' ) !== false ) {
			return;
		}
		$url = esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG ) );
		echo '<div class="notice notice-warning"><p><strong>HandyPay:</strong> ';
		printf(
			/* translators: %s = settings link */
			esc_html__( 'finish setup to start accepting payments. %s', 'handypay-payments'),
			'<a href="' . esc_attr( $url ) . '">' . esc_html__( 'Open HandyPay settings →', 'handypay-payments') . '</a>'
		);
		echo '</p></div>';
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
		$client = new Handypay_Api_Client();
		$result = $client->verify();

		if ( true === $result ) {
			set_transient(
				self::CONNECTION_TRANSIENT,
				array( 'ok' => true, 'checked_at' => time() ),
				HOUR_IN_SECONDS
			);
			add_settings_error( self::OPTION_NAME, 'handypay_ok', __( 'Connected to HandyPay successfully.', 'handypay-payments'), 'updated' );
			Handypay_Webhook_Setup::report( 'check' );
		} else {
			$msg = is_wp_error( $result ) ? $result->get_error_message() : __( 'Unknown error.', 'handypay-payments');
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

	public function register_settings() {
		register_setting(
			self::OPTION_GROUP,
			self::OPTION_NAME,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);

		add_settings_section(
			'handypay_api',
			__( 'API connection', 'handypay-payments'),
			function () {
				echo '<p>' . esc_html__( 'Connect your HandyPay merchant account. Create an API key in your HandyPay merchant portal under Settings → API keys.', 'handypay-payments') . '</p>';
			},
			self::MENU_SLUG
		);

		add_settings_field(
			'api_base',
			__( 'API base URL', 'handypay-payments'),
			array( $this, 'field_text' ),
			self::MENU_SLUG,
			'handypay_api',
			array( 'key' => 'api_base', 'type' => 'url', 'placeholder' => HANDYPAY_API_BASE_DEFAULT )
		);

		add_settings_field(
			'api_key',
			__( 'Live API key', 'handypay-payments'),
			array( $this, 'field_secret' ),
			self::MENU_SLUG,
			'handypay_api',
			array( 'key' => 'api_key' )
		);

		add_settings_field(
			'test_api_key',
			__( 'Test API key', 'handypay-payments'),
			array( $this, 'field_secret' ),
			self::MENU_SLUG,
			'handypay_api',
			array( 'key' => 'test_api_key' )
		);

		add_settings_field(
			'test_mode',
			__( 'Test mode', 'handypay-payments'),
			array( $this, 'field_checkbox' ),
			self::MENU_SLUG,
			'handypay_api',
			array( 'key' => 'test_mode', 'label' => __( 'Run in test mode: checkout uses your test key, so only test cards work and no real money moves', 'handypay-payments') )
		);

		add_settings_section(
			'handypay_webhook',
			__( 'Payment confirmations (webhook)', 'handypay-payments'),
			array( __CLASS__, 'render_webhook_status' ),
			self::MENU_SLUG
		);

		add_settings_section(
			'handypay_advanced',
			__( 'Advanced', 'handypay-payments'),
			function () {
				echo '<p class="hp-muted">' . esc_html__( 'Leave these empty. HandyPay fills them in by itself. Paste a signing secret only if you created the webhook by hand in the HandyPay portal.', 'handypay-payments') . '</p>';
			},
			self::MENU_SLUG
		);
		add_settings_field(
			'webhook_secret',
			__( 'Signing secret', 'handypay-payments'),
			array( $this, 'field_secret' ),
			self::MENU_SLUG,
			'handypay_advanced',
			array( 'key' => 'webhook_secret' )
		);
		add_settings_field(
			'test_webhook_secret',
			__( 'Test signing secret', 'handypay-payments'),
			array( $this, 'field_secret' ),
			self::MENU_SLUG,
			'handypay_advanced',
			array( 'key' => 'test_webhook_secret' )
		);

		add_settings_section(
			'handypay_currency',
			__( 'Currency', 'handypay-payments'),
			function () {
				echo '<p>' . esc_html__( 'Buttons that name no currency of their own charge in this one. Changing it changes what those buttons charge, so check your pages afterwards.', 'handypay-payments') . '</p>';
			},
			self::MENU_SLUG
		);
		add_settings_field(
			'default_currency',
			__( 'Default currency', 'handypay-payments'),
			array( $this, 'field_select' ),
			self::MENU_SLUG,
			'handypay_currency',
			array( 'key' => 'default_currency', 'value' => self::default_currency(), 'options' => self::currencies() )
		);

		add_settings_section(
			'handypay_pages',
			__( 'Redirect pages', 'handypay-payments'),
			function () {
				echo '<p>' . esc_html__( 'Where customers go after a successful or cancelled payment. If unset, they return to the home page.', 'handypay-payments') . '</p>';
			},
			self::MENU_SLUG
		);

		add_settings_field(
			'success_page_id',
			__( 'Success page', 'handypay-payments'),
			array( $this, 'field_page' ),
			self::MENU_SLUG,
			'handypay_pages',
			array( 'key' => 'success_page_id' )
		);

		add_settings_field(
			'cancel_page_id',
			__( 'Cancel page', 'handypay-payments'),
			array( $this, 'field_page' ),
			self::MENU_SLUG,
			'handypay_pages',
			array( 'key' => 'cancel_page_id' )
		);

		add_settings_section(
			'handypay_appearance',
			__( 'Appearance', 'handypay-payments'),
			'__return_false',
			self::MENU_SLUG
		);

		add_settings_field(
			'button_text',
			__( 'Default button text', 'handypay-payments'),
			array( $this, 'field_text' ),
			self::MENU_SLUG,
			'handypay_appearance',
			array( 'key' => 'button_text', 'type' => 'text', 'placeholder' => 'Pay with HandyPay' )
		);

		add_settings_field(
			'button_bg',
			__( 'Button background', 'handypay-payments'),
			array( $this, 'field_color' ),
			self::MENU_SLUG,
			'handypay_appearance',
			array( 'key' => 'button_bg' )
		);

		add_settings_field(
			'button_text_color',
			__( 'Button text color', 'handypay-payments'),
			array( $this, 'field_color' ),
			self::MENU_SLUG,
			'handypay_appearance',
			array( 'key' => 'button_text_color' )
		);

		add_settings_field(
			'button_hover_bg',
			__( 'Button hover background', 'handypay-payments'),
			array( $this, 'field_color' ),
			self::MENU_SLUG,
			'handypay_appearance',
			array( 'key' => 'button_hover_bg' )
		);

		add_settings_field(
			'button_radius',
			__( 'Corner radius (px)', 'handypay-payments'),
			array( $this, 'field_number' ),
			self::MENU_SLUG,
			'handypay_appearance',
			array( 'key' => 'button_radius', 'min' => 0, 'max' => 40, 'step' => 1 )
		);

		add_settings_field(
			'_size_presets',
			__( 'Quick size', 'handypay-payments'),
			array( $this, 'field_size_presets' ),
			self::MENU_SLUG,
			'handypay_appearance'
		);

		add_settings_field(
			'button_padding_y',
			__( 'Vertical padding (px)', 'handypay-payments'),
			array( $this, 'field_number' ),
			self::MENU_SLUG,
			'handypay_appearance',
			array( 'key' => 'button_padding_y', 'min' => 0, 'max' => 40, 'step' => 1 )
		);

		add_settings_field(
			'button_padding_x',
			__( 'Horizontal padding (px)', 'handypay-payments'),
			array( $this, 'field_number' ),
			self::MENU_SLUG,
			'handypay_appearance',
			array( 'key' => 'button_padding_x', 'min' => 0, 'max' => 80, 'step' => 1 )
		);

		add_settings_field(
			'button_font_size',
			__( 'Font size (px)', 'handypay-payments'),
			array( $this, 'field_number' ),
			self::MENU_SLUG,
			'handypay_appearance',
			array( 'key' => 'button_font_size', 'min' => 10, 'max' => 28, 'step' => 1 )
		);

		add_settings_field(
			'button_font_weight',
			__( 'Font weight', 'handypay-payments'),
			array( $this, 'field_select' ),
			self::MENU_SLUG,
			'handypay_appearance',
			array(
				'key'     => 'button_font_weight',
				'options' => array(
					400 => __( 'Regular (400)', 'handypay-payments'),
					500 => __( 'Medium (500)', 'handypay-payments'),
					600 => __( 'Semibold (600)', 'handypay-payments'),
					700 => __( 'Bold (700)', 'handypay-payments'),
					800 => __( 'Extra bold (800)', 'handypay-payments'),
				),
			)
		);

		add_settings_field(
			'button_font_family',
			__( 'Font', 'handypay-payments'),
			array( $this, 'field_font' ),
			self::MENU_SLUG,
			'handypay_appearance'
		);

		add_settings_field(
			'show_powered_by',
			__( 'Payment-page credit', 'handypay-payments'),
			array( $this, 'field_checkbox' ),
			self::MENU_SLUG,
			'handypay_appearance',
			array(
				'key'   => 'show_powered_by',
				'label' => __( 'Show “Secure checkout powered by HandyPay” on your payment pages', 'handypay-payments'),
			)
		);

		add_settings_field(
			'_preview',
			__( 'Live preview', 'handypay-payments'),
			array( $this, 'field_preview' ),
			self::MENU_SLUG,
			'handypay_appearance'
		);
	}

	/** What the plugin really knows about payment confirmations, per mode. */
	public static function render_webhook_status() {
		$shown = false;
		foreach ( array( 'live' => __( 'Live', 'handypay-payments' ), 'test' => __( 'Test', 'handypay-payments' ) ) as $mode => $label ) {
			if ( ! self::get( Handypay_Webhook_Setup::key_slot( $mode ), '' ) ) {
				continue;
			}
			$shown = true;
			$state = Handypay_Webhook_Setup::state( $mode );
			$ok    = 'ok' === $state['status'];
			if ( $ok ) {
				/* translators: %s: how long ago */
				$text = sprintf( __( 'Working. Last checked %s ago.', 'handypay-payments' ), human_time_diff( (int) $state['checked_at'] ) );
				if ( '' !== $state['last_error'] ) {
					/* translators: %s: what the site answered, e.g. "HTTP 403" */
					$text .= ' ' . sprintf( __( 'The last message from HandyPay did not get through (%s). A security plugin or firewall on this site may be blocking HandyPay.', 'handypay-payments' ), $state['last_error'] );
				}
			} elseif ( 'local' === $state['status'] ) {
				$text = Handypay_Webhook_Setup::local_text();
			} elseif ( '' === $state['status'] || 'working' === $state['status'] ) {
				$text = __( 'Not checked yet. Press Repair connection to check now.', 'handypay-payments' );
			} else {
				$text = Handypay_Webhook_Setup::problem_text( $mode, $state );
			}
			echo '<p class="' . ( $ok ? 'hp-inline-ok' : 'hp-muted' ) . '"><span class="hp-status-dot hp-status-dot--' . ( $ok ? 'on' : 'off' ) . '"></span><strong>' . esc_html( $label ) . ':</strong> ' . esc_html( $text ) . '</p>';
		}
		if ( $shown ) {
			echo '<p><a class="button" href="' . esc_url( Handypay_Webhook_Setup::repair_url() ) . '">' . esc_html__( 'Repair connection', 'handypay-payments' ) . '</a></p>';
		} else {
			echo '<p class="hp-muted">' . esc_html__( 'HandyPay tells this site when a payment goes through. This is set up for you when you connect or save an API key.', 'handypay-payments' ) . '</p>';
		}
	}

	// ── Sanitization ────────────────────────────────────────────────────────

	public function sanitize( $input ) {
		$out = self::defaults();
		if ( ! is_array( $input ) ) {
			return $out;
		}
		$existing = get_option( self::OPTION_NAME, self::defaults() );
		$existing = is_array( $existing ) ? $existing : self::defaults();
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
				add_settings_error( self::OPTION_NAME, 'handypay_api_base', __( 'API base URL must be an official HandyPay HTTPS endpoint — keeping the previous value.', 'handypay-payments'), 'error' );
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
			foreach ( array( 'api_key', 'test_api_key', 'webhook_secret', 'test_webhook_secret' ) as $slot ) {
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

	// ── Field renderers ─────────────────────────────────────────────────────

	public function field_text( $args ) {
		$value = self::get( $args['key'], '' );
		printf(
			'<input type="%s" name="%s[%s]" value="%s" placeholder="%s" class="regular-text handypay-input" data-handypay-field="%s" />',
			esc_attr( $args['type'] ?? 'text' ),
			esc_attr( self::OPTION_NAME ),
			esc_attr( $args['key'] ),
			esc_attr( (string) $value ),
			esc_attr( $args['placeholder'] ?? '' ),
			esc_attr( $args['key'] )
		);
	}

	public function field_secret( $args ) {
		$value = self::get( $args['key'], '' );
		$masked = $value ? str_repeat( '•', 8 ) : '';
		printf(
			'<input type="password" name="%s[%s]" value="" placeholder="%s" autocomplete="off" class="regular-text" />',
			esc_attr( self::OPTION_NAME ),
			esc_attr( $args['key'] ),
			esc_attr( $masked ? __( 'Leave blank to keep existing value', 'handypay-payments') : '' )
		);
		if ( $value ) {
			echo ' <span class="description">' . esc_html__( 'A value is stored. Leave blank to keep it.', 'handypay-payments') . '</span>';
		}
	}

	public function field_checkbox( $args ) {
		$value = self::get( $args['key'], 0 );
		printf(
			'<label><input type="checkbox" name="%s[%s]" value="1" %s /> %s</label>',
			esc_attr( self::OPTION_NAME ),
			esc_attr( $args['key'] ),
			checked( 1, (int) $value, false ),
			esc_html( $args['label'] ?? '' )
		);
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

	public function field_color( $args ) {
		$value = (string) self::get( $args['key'], '' );
		printf(
			'<input type="text" class="handypay-color-picker handypay-input" name="%s[%s]" value="%s" data-default-color="%s" data-handypay-field="%s" />',
			esc_attr( self::OPTION_NAME ),
			esc_attr( $args['key'] ),
			esc_attr( $value ),
			esc_attr( self::defaults()[ $args['key'] ] ?? '' ),
			esc_attr( $args['key'] )
		);
	}

	public function field_number( $args ) {
		$value = (string) self::get( $args['key'], '' );
		printf(
			'<input type="number" name="%s[%s]" value="%s" min="%s" max="%s" step="%s" class="small-text handypay-input" data-handypay-field="%s" /> px',
			esc_attr( self::OPTION_NAME ),
			esc_attr( $args['key'] ),
			esc_attr( $value ),
			esc_attr( (string) ( $args['min'] ?? 0 ) ),
			esc_attr( (string) ( $args['max'] ?? 100 ) ),
			esc_attr( (string) ( $args['step'] ?? 1 ) ),
			esc_attr( $args['key'] )
		);
	}

	public function field_select( $args ) {
		$value   = (string) ( $args['value'] ?? self::get( $args['key'], '' ) );
		$options = $args['options'] ?? array();
		printf(
			'<select name="%s[%s]" class="handypay-input" data-handypay-field="%s">',
			esc_attr( self::OPTION_NAME ),
			esc_attr( $args['key'] ),
			esc_attr( $args['key'] )
		);
		foreach ( $options as $opt_val => $opt_label ) {
			printf(
				'<option value="%s" %s>%s</option>',
				esc_attr( (string) $opt_val ),
				selected( (string) $value, (string) $opt_val, false ),
				esc_html( (string) $opt_label )
			);
		}
		echo '</select>';
	}

	public function field_size_presets() {
		$presets = self::size_presets();
		echo '<div class="handypay-presets">';
		foreach ( $presets as $key => $vals ) {
			$labels = array( 'sm' => __( 'Small', 'handypay-payments'), 'md' => __( 'Medium', 'handypay-payments'), 'lg' => __( 'Large', 'handypay-payments') );
			printf(
				'<button type="button" class="button handypay-preset" data-handypay-preset="%s" data-padding-y="%d" data-padding-x="%d" data-font-size="%d" data-radius="%d">%s</button> ',
				esc_attr( $key ),
				(int) $vals['padding_y'],
				(int) $vals['padding_x'],
				(int) $vals['font_size'],
				(int) $vals['radius'],
				esc_html( $labels[ $key ] )
			);
		}
		echo '</div>';
		echo '<p class="description">' . esc_html__( 'Fills in the padding, font size, and radius below. You can still tweak each value after picking a preset.', 'handypay-payments') . '</p>';
	}

	public function field_font() {
		$value = (string) self::get( 'button_font_family', 'inter' );
		$choices = Handypay_Fonts::all_choices();

		// Group by group label for the optgroups.
		$grouped = array();
		foreach ( $choices as $c ) {
			$grouped[ $c['group'] ][] = $c;
		}

		echo '<select name="' . esc_attr( self::OPTION_NAME ) . '[button_font_family]" class="handypay-input" data-handypay-field="button_font_family">';
		foreach ( $grouped as $group_label => $items ) {
			echo '<optgroup label="' . esc_attr( $group_label ) . '">';
			foreach ( $items as $c ) {
				printf(
					'<option value="%s" %s>%s</option>',
					esc_attr( $c['id'] ),
					selected( $value, $c['id'], false ),
					esc_html( $c['label'] )
				);
			}
			echo '</optgroup>';
		}
		echo '</select>';
		echo ' <a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . Handypay_Admin_Fonts::MENU_SLUG ) ) . '">' . esc_html__( 'Manage uploaded fonts →', 'handypay-payments') . '</a>';
		echo '<p class="description">' . esc_html__( 'Pick a built-in, a Google Font, or one you uploaded. Need a custom one? Upload it via Fonts.', 'handypay-payments') . '</p>';
	}

	public function field_preview() {
		$bg     = (string) self::get( 'button_bg', '#111111' );
		$txt    = (string) self::get( 'button_text_color', '#ffffff' );
		$hover  = (string) self::get( 'button_hover_bg', '#222222' );
		$rad    = (int) self::get( 'button_radius', 10 );
		$py     = (int) self::get( 'button_padding_y', 12 );
		$px     = (int) self::get( 'button_padding_x', 20 );
		$fs     = (int) self::get( 'button_font_size', 15 );
		$fw     = (int) self::get( 'button_font_weight', 600 );
		$label  = (string) self::get( 'button_text', __( 'Pay with HandyPay', 'handypay-payments') );

		$font_id = (string) self::get( 'button_font_family', 'inter' );
		$font    = Handypay_Fonts::resolve( $font_id );

		$style  = sprintf(
			'--handypay-bg:%s;--handypay-text:%s;--handypay-hover-bg:%s;--handypay-radius:%dpx;--handypay-padding-y:%dpx;--handypay-padding-x:%dpx;--handypay-font-size:%dpx;--handypay-font-weight:%d;--handypay-font-family:%s;',
			esc_attr( $bg ),
			esc_attr( $txt ),
			esc_attr( $hover ),
			$rad, $py, $px, $fs, $fw,
			esc_attr( $font['family'] )
		);

		// Map each font ID → metadata the JS needs to swap fonts live.
		$font_map = array();
		foreach ( Handypay_Fonts::all_choices() as $c ) {
			$r = Handypay_Fonts::resolve( $c['id'] );
			$font_map[ $c['id'] ] = array(
				'family'     => $r['family'],
				'stylesheet' => $r['stylesheet'],
			);
		}
		// Feed the live-preview font data to handypay-admin.js, which creates the
		// preview <link>/<style> elements itself. No inline <link>/<style>/<script>
		// tags are emitted here (WordPress.org requires assets be enqueued).
		$preview_js = sprintf(
			'window.HandypayFontMap = %s; window.HandypayCustomFontCss = %s; window.HandypayCurrentFont = %s;',
			wp_json_encode( $font_map ),
			wp_json_encode( Handypay_Fonts::all_custom_font_face_css() ),
			wp_json_encode( $font_id )
		);
		wp_add_inline_script( 'handypay-admin', $preview_js, 'before' );
		?>
		<div class="handypay-preview" id="handypay-preview-host">
			<div class="handypay-pay" data-handypay-preview style="<?php echo esc_attr( $style ); ?>">
				<button type="button" class="handypay-button" data-handypay-preview-btn>
					<span class="handypay-button__label" data-handypay-preview-label><?php echo esc_html( $label ); ?></span>
					<span class="handypay-button__spinner" aria-hidden="true"></span>
				</button>
			</div>
			<p class="description"><?php esc_html_e( 'Updates as you change settings above. Hover to see the hover state.', 'handypay-payments'); ?></p>
		</div>
		<?php
	}

	public function field_page( $args ) {
		$value = (int) self::get( $args['key'], 0 );
		$args_dropdown = array(
			'echo'              => 0,
			'name'              => esc_attr( self::OPTION_NAME . '[' . $args['key'] . ']' ),
			'selected'          => $value,
			'show_option_none'  => __( '— None —', 'handypay-payments'),
			'option_none_value' => 0,
		);
		// wp_kses_post() would strip the whole menu, so allow exactly what wp_dropdown_pages() builds.
		echo wp_kses(
			wp_dropdown_pages( $args_dropdown ),
			array(
				'select' => array( 'name' => true, 'id' => true, 'class' => true ),
				'option' => array( 'value' => true, 'selected' => true, 'class' => true ),
			)
		);
	}

	// ── Page render ─────────────────────────────────────────────────────────

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap hp-page-wrap hp-settings-wrap">
			<header class="hp-page-head">
				<h1 class="hp-page-head__title"><?php esc_html_e( 'Settings', 'handypay-payments'); ?></h1>
				<?php if ( self::is_configured() ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="hp-page-head__actions">
						<?php wp_nonce_field( 'handypay_test_connection' ); ?>
						<input type="hidden" name="action" value="handypay_test_connection" />
						<button type="submit" class="hp-link"><?php esc_html_e( 'Test connection', 'handypay-payments'); ?></button>
					</form>
				<?php endif; ?>
			</header>

			<?php settings_errors(); ?>

			<?php $this->render_status_panel(); ?>

			<?php if ( ! self::is_configured() ) : ?>
				<?php $this->render_onboarding_wizard(); ?>
			<?php endif; ?>

			<form method="post" action="options.php" class="hp-settings-form">
				<?php
				settings_fields( self::OPTION_GROUP );
				do_settings_sections( self::MENU_SLUG );
				submit_button( null, 'primary hp-btn hp-btn--primary' );
				?>
			</form>

			<section class="hp-section">
				<header class="hp-section__head">
					<h2 class="hp-section__title"><?php esc_html_e( 'Fonts', 'handypay-payments'); ?></h2>
				</header>
				<div class="hp-panel">
					<p class="hp-muted" style="margin-top:0"><?php esc_html_e( 'Use a built-in, Google, or your own uploaded font for the pay button and checkout.', 'handypay-payments'); ?></p>
					<a class="hp-btn hp-btn--primary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Handypay_Admin_Fonts::MENU_SLUG ) ); ?>"><?php esc_html_e( 'Manage fonts →', 'handypay-payments'); ?></a>
				</div>
			</section>

			<section class="hp-section">
				<header class="hp-section__head">
					<h2 class="hp-section__title"><?php esc_html_e( 'Shortcode reference', 'handypay-payments'); ?></h2>
				</header>
				<div class="hp-panel">
					<p class="hp-muted" style="margin-top:0"><?php esc_html_e( 'Drop this into any post or page:', 'handypay-payments'); ?></p>
					<pre class="hp-code"><code>[handypay_pay amount="50.00" currency="USD" description="Consulting hour" button_text="Pay now"]</code></pre>
					<dl class="hp-key-value" style="margin-top:14px">
						<dt><code>amount</code></dt>     <dd><?php esc_html_e( 'Required. Decimal, e.g. 50.00', 'handypay-payments'); ?></dd>
						<dt><code>currency</code></dt>   <dd><?php esc_html_e( 'ISO code; defaults to the Default currency set above', 'handypay-payments'); ?></dd>
						<dt><code>description</code></dt><dd><?php esc_html_e( 'Shown to the customer at checkout', 'handypay-payments'); ?></dd>
						<dt><code>button_text</code></dt><dd><?php esc_html_e( 'Overrides the default below', 'handypay-payments'); ?></dd>
						<dt><code>customer_email</code></dt><dd><?php esc_html_e( 'Pre-fills the checkout email', 'handypay-payments'); ?></dd>
						<dt><code>quantity</code></dt>   <dd><?php esc_html_e( 'Integer, defaults to 1', 'handypay-payments'); ?></dd>
						<dt><code>link</code></dt>       <dd><?php esc_html_e( 'Use a saved Payment Button by slug', 'handypay-payments'); ?></dd>
					</dl>
				</div>
			</section>

			<?php self::render_app_download(); ?>
		</div>
		<?php
	}

	// ── Onboarding UI ───────────────────────────────────────────────────────

	private function render_status_panel() {
		$status = self::get_connection_status();
		if ( ! self::is_configured() ) {
			return;
		}
		$suspended = class_exists( 'Handypay_Api_Client' ) && Handypay_Api_Client::is_suspended();
		// A suspended account always shows the suspended state, regardless of any
		// stale "ok" from a connection test taken before the ban.
		$state = $suspended ? 'suspended'
			: ( $status && ! empty( $status['ok'] ) ? 'ok'
			: ( $status && empty( $status['ok'] ) ? 'err' : 'idle' ) );
		?>
		<div class="hp-conn hp-conn--<?php echo esc_attr( $state ); ?>">
			<span class="hp-status-dot hp-status-dot--<?php echo 'ok' === $state ? 'on' : 'off'; ?>" aria-hidden="true"></span>
			<?php if ( 'suspended' === $state ) : ?>
				<strong><?php esc_html_e( 'Account suspended.', 'handypay-payments'); ?></strong>
				<span class="hp-muted"><?php esc_html_e( 'Your HandyPay account has been suspended. Please contact support@tryhandypay.com.', 'handypay-payments'); ?></span>
			<?php elseif ( 'ok' === $state ) : ?>
				<strong><?php esc_html_e( 'Connected to HandyPay.', 'handypay-payments'); ?></strong>
				<span class="hp-muted">
					<?php
					/* translators: %s = relative time */
					printf( esc_html__( 'Last verified %s ago.', 'handypay-payments'), esc_html( human_time_diff( (int) $status['checked_at'] ) ) );
					?>
				</span>
			<?php elseif ( 'err' === $state ) : ?>
				<strong><?php esc_html_e( 'Connection failed.', 'handypay-payments'); ?></strong>
				<span class="hp-muted"><?php echo esc_html( $status['error'] ?? '' ); ?></span>
			<?php else : ?>
				<strong><?php esc_html_e( 'Saved, not yet verified.', 'handypay-payments'); ?></strong>
				<span class="hp-muted"><?php esc_html_e( 'Click "Test connection" above to confirm your API key works.', 'handypay-payments'); ?></span>
			<?php endif; ?>
		</div>
		<?php
	}

	private function render_onboarding_wizard() {
		$urls        = self::portal_urls();
		$state       = self::issue_connect_state();
		$return_url  = admin_url( 'admin.php?page=' . self::MENU_SLUG );
		$connect_url = add_query_arg(
			array(
				'return_url' => rawurlencode( $return_url ),
				'state'      => $state,
				'site_name'  => rawurlencode( get_bloginfo( 'name' ) ),
				'site_url'   => rawurlencode( home_url( '/' ) ),
			),
			$urls['connect']
		);
		?>
		<div class="hp-onboard">
			<h2 class="hp-onboard__title"><?php esc_html_e( 'Connect your HandyPay account', 'handypay-payments'); ?></h2>
			<p class="hp-onboard__lede">
				<?php esc_html_e( 'One click. We create the API key and register the webhook for you — no copy-pasting, no secrets to manage.', 'handypay-payments'); ?>
			</p>
			<div class="hp-onboard__cta">
				<a href="<?php echo esc_url( $connect_url ); ?>" class="hp-btn hp-btn--primary">
					<?php esc_html_e( 'Connect HandyPay', 'handypay-payments'); ?> <span aria-hidden="true">→</span>
				</a>
				<a href="<?php echo esc_url( $urls['signup'] ); ?>" class="hp-link" target="_blank" rel="noopener">
					<?php esc_html_e( 'Create an account', 'handypay-payments'); ?>
				</a>
			</div>
			<p class="hp-onboard__manual">
				<?php
				echo wp_kses_post(
					__( 'Prefer to do it by hand? Paste an API key under <strong>API connection</strong> below.', 'handypay-payments')
				);
				?>
			</p>
		</div>
		<?php
	}

	/** "Get the app" section with App Store + Google Play badges. Reusable. */
	public static function render_app_download() {
		$ios     = apply_filters( 'handypay_ios_app_url', 'https://apps.apple.com/app/handypay/id6751820310' );
		$android = apply_filters( 'handypay_android_app_url', 'https://play.google.com/store/apps/details?id=com.handypay.mobile' );

		$apple_svg = '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M17.05 12.04c-.03-2.84 2.32-4.2 2.43-4.27-1.32-1.94-3.38-2.2-4.11-2.23-1.75-.18-3.41 1.03-4.3 1.03-.88 0-2.25-1-3.7-.98-1.9.03-3.66 1.1-4.64 2.8-1.98 3.43-.5 8.5 1.42 11.28.94 1.36 2.06 2.89 3.53 2.83 1.42-.06 1.96-.91 3.67-.91 1.71 0 2.2.91 3.7.88 1.53-.03 2.5-1.39 3.43-2.76 1.08-1.58 1.53-3.11 1.55-3.19-.03-.01-2.98-1.14-3.01-4.51zM14.6 4.5c.78-.95 1.31-2.27 1.16-3.58-1.13.05-2.49.75-3.3 1.7-.72.83-1.36 2.17-1.19 3.45 1.26.1 2.55-.64 3.33-1.57z"/></svg>';
		$play_svg  = '<svg viewBox="0 0 24 24" aria-hidden="true"><path fill="#00d3ff" d="M3.6 2.3c-.2.2-.3.5-.3.9v17.6c0 .4.1.7.3.9l.1.1L13.5 12v-.2L3.7 2.2z"/><path fill="#ffce00" d="M17 15.3l-3.5-3.5v-.2L17 8.1l.1.1 4.1 2.3c1.2.7 1.2 1.8 0 2.5L17 15.3z"/><path fill="#00f076" d="M17.1 15.2 13.5 11.6 3.6 21.5c.4.4 1 .5 1.8.1l11.8-6.4"/><path fill="#ff3a44" d="M17.1 8.2 5.4 1.8c-.8-.5-1.4-.4-1.8 0l9.9 9.8 3.6-3.4z"/></svg>';
		?>
		<section class="hp-section">
			<header class="hp-section__head">
				<h2 class="hp-section__title"><?php esc_html_e( 'Get the HandyPay app', 'handypay-payments'); ?></h2>
			</header>
			<div class="hp-panel hp-app">
				<div class="hp-app__copy">
					<strong><?php esc_html_e( 'Run your business from your phone', 'handypay-payments'); ?></strong>
					<p class="hp-muted"><?php esc_html_e( 'Track sales, send payment links, and get paid on the go.', 'handypay-payments'); ?></p>
				</div>
				<div class="hp-app__badges">
					<a class="hp-store" href="<?php echo esc_url( $ios ); ?>" target="_blank" rel="noopener" aria-label="<?php esc_attr_e( 'Download on the App Store', 'handypay-payments'); ?>">
						<span class="hp-store__icon"><?php echo $apple_svg; // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
						<span class="hp-store__text"><small><?php esc_html_e( 'Download on the', 'handypay-payments'); ?></small><strong><?php esc_html_e( 'App Store', 'handypay-payments'); ?></strong></span>
					</a>
					<a class="hp-store" href="<?php echo esc_url( $android ); ?>" target="_blank" rel="noopener" aria-label="<?php esc_attr_e( 'Get it on Google Play', 'handypay-payments'); ?>">
						<span class="hp-store__icon"><?php echo $play_svg; // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
						<span class="hp-store__text"><small><?php esc_html_e( 'GET IT ON', 'handypay-payments'); ?></small><strong><?php esc_html_e( 'Google Play', 'handypay-payments'); ?></strong></span>
					</a>
				</div>
			</div>
		</section>
		<?php
	}
}
