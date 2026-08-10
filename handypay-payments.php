<?php
/**
 * Plugin Name:       HandyPay Payments
 * Plugin URI:        https://handypay.me
 * Description:       Accept card payments on your WordPress site and get paid to a local bank account — built for the Caribbean: Jamaica, Trinidad &amp; Tobago, St. Lucia, Antigua, Guyana and the Bahamas (plus major markets). Add pay buttons, payment links and a branded checkout via [handypay_pay] or the Gutenberg / Elementor / Bricks widgets.
 * Version:           1.0.1
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            HandyPay
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       handypay-payments
 * Domain Path:       /languages
 */

// Block direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ── Constants ───────────────────────────────────────────────────────────────

define( 'HANDYPAY_VERSION', '1.0.1' );
define( 'HANDYPAY_PLUGIN_FILE', __FILE__ );
define( 'HANDYPAY_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'HANDYPAY_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'HANDYPAY_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

// Default API base. Override via the settings page or the HANDYPAY_API_BASE constant in wp-config.php.
// NOTE: the public REST API ( /v1/* ) is served under the /api prefix on api.handypay.me.
if ( ! defined( 'HANDYPAY_API_BASE_DEFAULT' ) ) {
	define( 'HANDYPAY_API_BASE_DEFAULT', 'https://api.handypay.me/api' );
}

// Brand this plugin's row in the Plugins list with the HandyPay logo.
add_action(
	'admin_enqueue_scripts',
	function ( $hook ) {
		if ( 'plugins.php' !== $hook ) {
			return;
		}
		// Inline-only style: a srcless registered handle is the vehicle for wp_add_inline_style().
		wp_register_style( 'handypay-plugins-row', false, array(), HANDYPAY_VERSION );
		wp_enqueue_style( 'handypay-plugins-row' );
		$css = sprintf(
			'tr[data-plugin="%s"] .plugin-title strong::before{content:"";display:inline-block;width:22px;height:22px;margin-right:9px;vertical-align:-6px;background:url(%s) center/contain no-repeat;}',
			esc_attr( HANDYPAY_PLUGIN_BASENAME ),
			esc_url( HANDYPAY_PLUGIN_URL . 'assets/img/logo-mark.svg' )
		);
		wp_add_inline_style( 'handypay-plugins-row', $css );
	}
);

// ── Version guard ───────────────────────────────────────────────────────────

if ( version_compare( PHP_VERSION, '7.4', '<' ) ) {
	add_action(
		'admin_notices',
		function () {
			echo '<div class="notice notice-error"><p><strong>HandyPay:</strong> PHP 7.4 or higher is required. You are running ' . esc_html( PHP_VERSION ) . '.</p></div>';
		}
	);
	return;
}

// ── Autoloader ──────────────────────────────────────────────────────────────

spl_autoload_register(
	function ( $class ) {
		// Only autoload our own classes.
		if ( strpos( $class, 'Handypay_' ) !== 0 ) {
			return;
		}

		// Handypay_Foo_Bar  →  class-handypay-foo-bar.php
		$slug = strtolower( str_replace( '_', '-', $class ) );
		$file = HANDYPAY_PLUGIN_DIR . 'includes/class-' . $slug . '.php';

		if ( file_exists( $file ) ) {
			require_once $file;
		}
	}
);

// ── Activation / Deactivation ───────────────────────────────────────────────

register_activation_hook(
	__FILE__,
	function () {
		// Create custom DB tables (payments + links).
		Handypay_Db::create_table();

		// Seed default options.
		Handypay_Settings::seed_defaults();

		// Register the public /handypay/pay/<slug> rewrite, then flush.
		( new Handypay_Link_Page() )->register_rewrite();
		flush_rewrite_rules();

		// Send the merchant to the setup wizard on first activation.
		if ( ! get_option( 'handypay_setup_dismissed' ) ) {
			Handypay_Setup_Wizard::arm_redirect();
		}
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		flush_rewrite_rules();
		// Intentionally NOT deleting the table or settings on deactivate — see uninstall.php.
	}
);

// ── Bootstrap ───────────────────────────────────────────────────────────────

add_action(
	'plugins_loaded',
	function () {
		Handypay_Plugin::instance();
	}
);
