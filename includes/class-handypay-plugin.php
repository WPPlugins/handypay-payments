<?php
/**
 * Main plugin bootstrapper. Wires up every subsystem.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Handypay_Plugin {

	/** @var Handypay_Plugin|null */
	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		// Translations: WordPress.org automatically loads translations for the
		// plugin's text domain ("handypay") since WP 4.6, so no manual
		// load_plugin_textdomain() call is required here.

		// One-time-per-version data migrations.
		add_action( 'admin_init', array( $this, 'maybe_upgrade' ) );
		// Re-register the webhook when the subscribed event list is outdated
		// (older installs subscribed to names the backend never emits).
		add_action( 'admin_init', array( 'Handypay_Settings', 'ensure_webhook_events_current' ) );

		// Eager-load the at-rest crypto helper so Handypay_Settings::get/sanitize
		// can use it without the autoloader race when secrets are touched early.
		require_once HANDYPAY_PLUGIN_DIR . 'includes/class-handypay-crypto.php';

		// Register subsystems.
		new Handypay_Fonts();          // font registry (mime filters scoped to upload screen)
		new Handypay_Dashboard();      // top-level "HandyPay" menu (priority 5 in admin_menu)
		new Handypay_Settings();       // Settings submenu
		new Handypay_Admin_Payments(); // Payments submenu
		new Handypay_Admin_Reports();  // Reports submenu (range analytics + CSV)
		new Handypay_Admin_Disputes(); // Disputes + evidence submission (hidden submenu)
		new Handypay_Admin_Links();    // Payment Buttons submenu
		new Handypay_Admin_Plan();     // Plan & Branding submenu
		new Handypay_Admin_Fonts();    // Fonts submenu
		new Handypay_Setup_Wizard();   // first-run wizard (hidden page)
		new Handypay_Link_Page();      // /handypay/pay/<slug> public route
		new Handypay_Shortcode();
		new Handypay_Blocks();         // Gutenberg block + Elementor/Bricks button widgets
		new Handypay_App_Shell();      // Full-screen admin sidebar + canvas (shadcn look)
		new Handypay_Addons();         // "Add-ons" cross-promo for the plugin family
		new Handypay_Feedback();       // Feedback submenu (emails HandyPay support)
		new Handypay_Webhook();

		// Frontend asset registration is centralised here.
		add_action( 'wp_enqueue_scripts', array( $this, 'register_frontend_assets' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'register_admin_assets' ) );

		// Convenience link on the Plugins screen.
		add_filter( 'plugin_action_links_' . HANDYPAY_PLUGIN_BASENAME, array( $this, 'plugin_action_links' ) );
	}

	/**
	 * Register (but don't enqueue) frontend assets so the shortcode can pull them in on demand.
	 */
	public function register_frontend_assets() {
		// Inter @font-face declarations (bundled UI typeface).
		wp_register_style(
			'handypay-fonts',
			HANDYPAY_PLUGIN_URL . 'assets/css/handypay-fonts.css',
			array(),
			HANDYPAY_VERSION
		);

		wp_register_style(
			'handypay',
			HANDYPAY_PLUGIN_URL . 'assets/css/handypay.css',
			array( 'handypay-fonts' ),
			HANDYPAY_VERSION
		);

		wp_register_script(
			'handypay',
			HANDYPAY_PLUGIN_URL . 'assets/js/handypay.js',
			array(),
			HANDYPAY_VERSION,
			true
		);

		wp_localize_script(
			'handypay',
			'HandypayConfig',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'handypay_create_session' ),
				'i18n'    => array(
					'paying'   => __( 'Redirecting…', 'handypay-payments'),
					'error'    => __( 'Something went wrong. Please try again.', 'handypay-payments'),
				),
			)
		);

		// Public payment-link page (standalone /handypay/pay/{slug} template).
		wp_register_style(
			'handypay-link-page',
			HANDYPAY_PLUGIN_URL . 'assets/css/handypay-link-page.css',
			array( 'handypay-fonts', 'handypay' ),
			HANDYPAY_VERSION
		);

		wp_register_script(
			'handypay-link-page',
			HANDYPAY_PLUGIN_URL . 'assets/js/handypay-link-page.js',
			array(),
			HANDYPAY_VERSION,
			true
		);
	}

	public function register_admin_assets( $hook ) {
		// Only load on our admin pages. HandyPay (Payments) screen hooks contain
		// "handypay" (the menu slug); Bookings screens use "hpb" and are excluded.
		if ( strpos( (string) $hook, 'handypay' ) === false || strpos( (string) $hook, 'hpb' ) !== false ) {
			return;
		}

		// The iris color picker (jQuery + CSS) is only used by the Settings
		// appearance form — keep every other screen lean. (The WP media library
		// is no longer needed at all: the logo picker lives in the Pro add-on.)
		$needs_picker = ( 'handypay_page_handypay-settings' === $hook );
		if ( $needs_picker ) {
			wp_enqueue_style( 'wp-color-picker' );
		}

		// Fonts (registered in register_frontend_assets, enqueued here for admin).
		wp_enqueue_style(
			'handypay-fonts',
			HANDYPAY_PLUGIN_URL . 'assets/css/handypay-fonts.css',
			array(),
			HANDYPAY_VERSION
		);

		// Load the frontend stylesheet so the live preview matches production.
		wp_enqueue_style(
			'handypay',
			HANDYPAY_PLUGIN_URL . 'assets/css/handypay.css',
			array( 'handypay-fonts' ),
			HANDYPAY_VERSION
		);

		wp_enqueue_style(
			'handypay-admin',
			HANDYPAY_PLUGIN_URL . 'assets/css/handypay-admin.css',
			array( 'handypay', 'handypay-fonts' ),
			HANDYPAY_VERSION
		);
		wp_enqueue_script(
			'handypay-admin',
			HANDYPAY_PLUGIN_URL . 'assets/js/handypay-admin.js',
			$needs_picker ? array( 'wp-color-picker', 'jquery' ) : array(),
			HANDYPAY_VERSION,
			true
		);
	}

	/**
	 * Runs once each time the stored version differs from the code version.
	 * Keep migrations idempotent and conservative.
	 */
	public function maybe_upgrade() {
		$installed = get_option( 'handypay_version', '' );
		if ( $installed === HANDYPAY_VERSION ) {
			return;
		}

		// Re-run dbDelta so new columns (e.g. amount_refunded_cents) land on existing installs.
		Handypay_Db::create_table();

		$settings = get_option( Handypay_Settings::OPTION_NAME, array() );
		if ( is_array( $settings ) ) {
			// The button defaults changed from slate (#111111 / #222222) to
			// HandyPay green. Migrate ONLY installs that never customised them,
			// so we don't clobber a merchant's deliberate black button.
			if ( isset( $settings['button_bg'] ) && '#111111' === strtolower( $settings['button_bg'] ) ) {
				$settings['button_bg'] = '#11ac35';
			}
			if ( isset( $settings['button_hover_bg'] ) && '#222222' === strtolower( $settings['button_hover_bg'] ) ) {
				$settings['button_hover_bg'] = '#0b8e2a';
			}
			update_option( Handypay_Settings::OPTION_NAME, $settings );
		}

		update_option( 'handypay_version', HANDYPAY_VERSION );
	}

	public function plugin_action_links( $links ) {
		$settings = '<a href="' . esc_url( admin_url( 'admin.php?page=handypay-settings' ) ) . '">' . esc_html__( 'Settings', 'handypay-payments') . '</a>';
		array_unshift( $links, $settings );
		return $links;
	}
}
