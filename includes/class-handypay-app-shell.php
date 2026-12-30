<?php
/**
 * Full-screen admin "app shell" for the HandyPay (Payments) plugin: a
 * secondary sidebar + canvas that takes over wp-admin on HandyPay screens, so
 * it matches the merchant portal / Bookings plugin look. Injected via hooks —
 * no per-page edits.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_App_Shell {

	public function __construct() {
		add_filter( 'admin_body_class', array( $this, 'body_class' ) );
		add_action( 'in_admin_header', array( $this, 'app_nav' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
	}

	/**
	 * True on Payments screens. Their screen IDs contain "handypay" but never
	 * "hpb" — which is what every Bookings screen contains — so this stays
	 * exclusive and the two shells never collide.
	 */
	private function is_app_screen() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return false;
		}
		$id = (string) $screen->id;
		// Payments screen IDs contain "handypay" (the menu slug); Bookings use "hpb".
		return strpos( $id, 'handypay' ) !== false && strpos( $id, 'hpb' ) === false;
	}

	public function assets( $hook ) {
		if ( ! $this->is_app_screen() ) {
			return;
		}
		wp_enqueue_style( 'handypay-app', HANDYPAY_PLUGIN_URL . 'assets/css/handypay-app.css', array(), HANDYPAY_VERSION );

		wp_enqueue_script( 'handypay-app', HANDYPAY_PLUGIN_URL . 'assets/js/handypay-app.js', array(), HANDYPAY_VERSION, true );
		$flash = get_transient( 'handypay_app_flash_' . get_current_user_id() );
		if ( $flash ) {
			delete_transient( 'handypay_app_flash_' . get_current_user_id() );
		}
		wp_localize_script(
			'handypay-app',
			'HandypayApp',
			array(
				'i18n'  => array(
					'confirm'      => __( 'Confirm', 'handypay-payments'),
					'cancel'       => __( 'Cancel', 'handypay-payments'),
					'confirmTitle' => __( 'Are you sure?', 'handypay-payments'),
				),
				'flash' => $flash ? $flash : null,
			)
		);

		// Sidebar collapse toggle + tooltips + mobile off-canvas drawer.
		$expand_label = wp_json_encode( __( 'Expand sidebar', 'handypay-payments' ) );
		$nav_js = '(function(){var B=document.body,K="handypayNavCollapsed";function tips(on){document.querySelectorAll("#handypay-appnav .handypay-appnav__item").forEach(function(a){var s=a.querySelector("span");if(on&&s){a.title=s.textContent.trim();}else{a.removeAttribute("title");}});var cb=document.querySelector(".handypay-appnav__collapse");if(cb){if(on){cb.title=' . $expand_label . ';}else{cb.removeAttribute("title");}}}try{if(localStorage.getItem(K)==="1")B.classList.add("handypay-nav-collapsed");}catch(e){}tips(B.classList.contains("handypay-nav-collapsed"));var b=document.querySelector(".handypay-appnav__collapse");if(b)b.addEventListener("click",function(){var c=B.classList.toggle("handypay-nav-collapsed");try{localStorage.setItem(K,c?"1":"0");}catch(e){}tips(c);});'
			// Mobile drawer: hamburger opens, scrim/Escape closes.
			. 'var mb=document.querySelector(".handypay-mobilebar__menu"),sc=document.querySelector(".handypay-scrim");function setOpen(o){B.classList.toggle("handypay-nav-open",o);if(mb)mb.setAttribute("aria-expanded",o?"true":"false");}if(mb)mb.addEventListener("click",function(){setOpen(!B.classList.contains("handypay-nav-open"));});if(sc)sc.addEventListener("click",function(){setOpen(false);});document.addEventListener("keydown",function(e){if("Escape"===e.key)setOpen(false);});'
			// Instant nav feedback: move the active state on click + run a top
			// progress bar while the next admin page loads (cleared on bfcache restore).
			. 'document.querySelectorAll("#handypay-appnav .handypay-appnav__item").forEach(function(a){a.addEventListener("click",function(e){if(e.metaKey||e.ctrlKey||e.shiftKey||1===e.button)return;var cur=document.querySelector("#handypay-appnav .handypay-appnav__item.is-active");if(cur&&cur!==a)cur.classList.remove("is-active");a.classList.add("is-active");B.classList.add("hp-navigating");});});window.addEventListener("pageshow",function(e){if(e.persisted)B.classList.remove("hp-navigating");});})();';
		wp_add_inline_script( 'handypay-app', $nav_js );
	}

	/** Stash a one-shot toast shown on the next app-shell page load. Keyed per
	 *  user so one admin's "Refunded $500" toast never renders for another. */
	public static function flash( $message, $type = 'success' ) {
		set_transient( 'handypay_app_flash_' . get_current_user_id(), array( 'message' => (string) $message, 'type' => (string) $type ), 30 );
	}

	/** True on the first-run setup wizard — a distraction-free fullscreen page. */
	private function is_wizard_screen() {
		// phpcs:ignore WordPress.Security.NonceVerification
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		return 'handypay-setup' === $page;
	}

	public function body_class( $classes ) {
		if ( $this->is_app_screen() ) {
			$classes .= ' handypay-app';
			if ( $this->is_wizard_screen() ) {
				// Fullscreen wizard: no sidebar, no exit button, centered canvas.
				$classes .= ' handypay-wizard-full';
			}
		}
		return $classes;
	}

	public function app_nav() {
		if ( ! $this->is_app_screen() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// Focused-app view: suppress other plugins' admin notices here.
		remove_all_actions( 'admin_notices' );
		remove_all_actions( 'all_admin_notices' );

		// Re-render OUR OWN safety-critical notices, since the strip above would
		// otherwise hide them exactly where they matter most: suspended account,
		// API base pointing off-platform, secrets stored unencrypted, a missing
		// webhook registration, test mode, and changes the plugin made or needs
		// checked. Wrapped so they sit in the app canvas.
		if ( class_exists( 'Handypay_Settings' ) ) {
			ob_start();
			Handypay_Settings::maybe_render_suspended_notice();
			Handypay_Settings::maybe_warn_api_base_changed();
			Handypay_Settings::maybe_render_crypto_notice();
			Handypay_Settings::maybe_render_test_mode_banner();
			Handypay_Settings::maybe_render_webhook_missing_notice();
			Handypay_Settings::maybe_render_flagged_notices();
			Handypay_Currency_Check::maybe_render_notice();
			$shell_notices = trim( (string) ob_get_clean() );
			// WordPress moves every notice on the page to just after this marker.
			// Without it they land inside the page title's row and squash it.
			echo '<div class="handypay-shell-notice"><hr class="wp-header-end">' . $shell_notices . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built exclusively from our own escaped notice renderers.
		}

		// The setup wizard is a distraction-free fullscreen page (LatePoint-style):
		// it draws its own top bar + Skip link, so no sidebar / exit button here.
		if ( $this->is_wizard_screen() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : 'handypay';
		$logo = HANDYPAY_PLUGIN_URL . 'assets/img/logo-mark.svg';

		$groups = array(
			__( 'Main', 'handypay-payments')    => array(
				array( 'handypay',          __( 'Dashboard', 'handypay-payments'), 'squares-four' ),
				array( 'handypay-payments', __( 'Payments', 'handypay-payments'),  'receipt' ),
				array( 'handypay-links',    __( 'Buttons', 'handypay-payments'),   'cursor-click' ),
			),
			__( 'Account', 'handypay-payments') => array(
				array( 'handypay-plan', __( 'Plan & Branding', 'handypay-payments'), 'sparkle' ),
			),
		);
		$bookings_active = class_exists( 'Hpb_Plugin' ) || class_exists( 'Hpb_Admin' );
		?>
		<div class="handypay-mobilebar">
			<button type="button" class="handypay-mobilebar__menu" aria-label="<?php esc_attr_e( 'Open menu', 'handypay-payments'); ?>" aria-controls="handypay-appnav" aria-expanded="false">
				<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true" focusable="false"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
			</button>
			<span class="handypay-mobilebar__brand">
				<img src="<?php echo esc_url( $logo ); ?>" alt="" width="20" height="20" />
				<img src="<?php echo esc_url( HANDYPAY_PLUGIN_URL . 'assets/img/logo-wordmark.svg' ); ?>" alt="HandyPay" class="hp-shell__wordmark">
			</span>
		</div>
		<nav id="handypay-appnav" aria-label="<?php esc_attr_e( 'HandyPay', 'handypay-payments'); ?>">
			<a class="handypay-appnav__brand" href="<?php echo esc_url( admin_url( 'admin.php?page=handypay' ) ); ?>">
				<span class="handypay-appnav__mark"><img src="<?php echo esc_url( $logo ); ?>" alt="" width="20" height="20" /></span>
				<span class="handypay-appnav__name"><?php esc_html_e( 'HandyPay', 'handypay-payments'); ?><small><?php esc_html_e( 'Payments', 'handypay-payments'); ?></small></span>
			</a>
			<div class="handypay-appnav__scroll">
				<?php foreach ( $groups as $label => $items ) : ?>
					<div class="handypay-appnav__group">
						<div class="handypay-appnav__glabel"><?php echo esc_html( $label ); ?></div>
						<ul class="handypay-appnav__list">
							<?php foreach ( $items as $it ) : ?>
								<li>
									<a class="handypay-appnav__item<?php echo $page === $it[0] ? ' is-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=' . $it[0] ) ); ?>">
										<?php Handypay_Icons::e( $it[2], 18 ); ?><span><?php echo esc_html( $it[1] ); ?></span>
									</a>
								</li>
							<?php endforeach; ?>
						</ul>
					</div>
				<?php endforeach; ?>
			</div>
			<div class="handypay-appnav__foot">
				<a class="handypay-appnav__item<?php echo 'handypay-settings' === $page ? ' is-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=handypay-settings' ) ); ?>">
					<?php Handypay_Icons::e( 'gear-six', 18 ); ?><span><?php esc_html_e( 'Settings', 'handypay-payments'); ?></span>
				</a>
				<a class="handypay-appnav__item<?php echo 'handypay-addons' === $page ? ' is-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=handypay-addons' ) ); ?>">
					<?php Handypay_Icons::e( 'storefront', 18 ); ?><span><?php esc_html_e( 'Add-ons', 'handypay-payments'); ?></span>
				</a>
				<?php if ( $bookings_active ) : ?>
					<a class="handypay-appnav__item" href="<?php echo esc_url( admin_url( 'admin.php?page=hpb' ) ); ?>">
						<?php Handypay_Icons::e( 'calendar-dots', 18 ); ?><span><?php esc_html_e( 'Bookings', 'handypay-payments'); ?></span>
					</a>
				<?php endif; ?>
				<a class="handypay-appnav__item handypay-appnav__exit" href="<?php echo esc_url( admin_url( 'index.php' ) ); ?>">
					<svg class="hp-i" width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><path d="M21.469 6.825c.84 1.537 1.318 3.3 1.318 5.175 0 3.979-2.156 7.456-5.363 9.325l3.295-9.527c.615-1.54.82-2.771.82-3.864 0-.405-.026-.78-.07-1.11m-7.981.105c.647-.03 1.232-.105 1.232-.105.582-.075.514-.93-.067-.899 0 0-1.755.135-2.88.135-1.064 0-2.85-.15-2.85-.15-.585-.03-.661.855-.075.885 0 0 .54.061 1.125.09l1.68 4.605-2.37 7.08L5.354 6.9c.649-.03 1.234-.1 1.234-.1.585-.075.516-.93-.065-.896 0 0-1.746.138-2.874.138-.2 0-.438-.008-.69-.015C4.911 3.15 8.235 1.215 12 1.215c2.809 0 5.365 1.072 7.286 2.833-.046-.003-.091-.009-.141-.009-1.06 0-1.812.923-1.812 1.914 0 .89.513 1.643 1.06 2.531.411.72.89 1.643.89 2.977 0 .915-.354 1.994-.821 3.479l-1.075 3.585-3.9-11.61.001.014zM12 22.784c-1.059 0-2.081-.153-3.048-.437l3.237-9.406 3.315 9.087c.024.053.05.101.078.149-1.12.393-2.325.609-3.582.609M1.211 12c0-1.564.336-3.05.935-4.39L7.29 21.709C3.694 19.96 1.212 16.271 1.211 12M12 0C5.385 0 0 5.385 0 12s5.385 12 12 12 12-5.385 12-12S18.615 0 12 0"/></svg><span><?php esc_html_e( 'Exit to WordPress', 'handypay-payments'); ?></span>
				</a>
				<button type="button" class="handypay-appnav__collapse" aria-label="<?php esc_attr_e( 'Collapse sidebar', 'handypay-payments'); ?>">
					<span class="handypay-appnav__chev" aria-hidden="true">&laquo;</span><span class="handypay-appnav__clabel"><?php esc_html_e( 'Collapse', 'handypay-payments'); ?></span>
				</button>
			</div>
		</nav>
		<div class="handypay-scrim" aria-hidden="true"></div>
		<a class="handypay-fab-wp" href="<?php echo esc_url( admin_url( 'index.php' ) ); ?>" aria-label="<?php esc_attr_e( 'Exit to WordPress', 'handypay-payments'); ?>" title="<?php esc_attr_e( 'Exit to WordPress', 'handypay-payments'); ?>">
			<svg width="22" height="22" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><path d="M21.469 6.825c.84 1.537 1.318 3.3 1.318 5.175 0 3.979-2.156 7.456-5.363 9.325l3.295-9.527c.615-1.54.82-2.771.82-3.864 0-.405-.026-.78-.07-1.11m-7.981.105c.647-.03 1.232-.105 1.232-.105.582-.075.514-.93-.067-.899 0 0-1.755.135-2.88.135-1.064 0-2.85-.15-2.85-.15-.585-.03-.661.855-.075.885 0 0 .54.061 1.125.09l1.68 4.605-2.37 7.08L5.354 6.9c.649-.03 1.234-.1 1.234-.1.585-.075.516-.93-.065-.896 0 0-1.746.138-2.874.138-.2 0-.438-.008-.69-.015C4.911 3.15 8.235 1.215 12 1.215c2.809 0 5.365 1.072 7.286 2.833-.046-.003-.091-.009-.141-.009-1.06 0-1.812.923-1.812 1.914 0 .89.513 1.643 1.06 2.531.411.72.89 1.643.89 2.977 0 .915-.354 1.994-.821 3.479l-1.075 3.585-3.9-11.61.001.014zM12 22.784c-1.059 0-2.081-.153-3.048-.437l3.237-9.406 3.315 9.087c.024.053.05.101.078.149-1.12.393-2.325.609-3.582.609M1.211 12c0-1.564.336-3.05.935-4.39L7.29 21.709C3.694 19.96 1.212 16.271 1.211 12M12 0C5.385 0 0 5.385 0 12s5.385 12 12 12 12-5.385 12-12S18.615 0 12 0"/></svg>
		</a>
		<a class="handypay-topexit" href="<?php echo esc_url( admin_url( 'index.php' ) ); ?>" aria-label="<?php esc_attr_e( 'Exit to WordPress', 'handypay-payments'); ?>" data-hp-tip="<?php esc_attr_e( 'Exit to WordPress', 'handypay-payments'); ?>">
			<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6L6 18"/></svg>
		</a>
		<?php
		// The sidebar collapse JS is enqueued in assets() (handypay-app), not inlined here.
	}
}
