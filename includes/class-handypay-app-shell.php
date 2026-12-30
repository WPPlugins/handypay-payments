<?php
/**
 * Frame around every HandyPay admin screen: sidebar, header bar, test mode
 * strip and notices, laid out like the merchant portal.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_App_Shell {

	const FLASH = 'handypay_app_flash_';

	/** When this person last opened Payments on this site (UTC), for the number in the sidebar. */
	const SEEN_META = 'handypay_payments_seen';

	public function __construct() {
		add_filter( 'admin_body_class', array( $this, 'body_class' ) );
		// Last, so a snippet that clears all notices there cannot take our bar and menu with it.
		add_action( 'in_admin_header', array( $this, 'frame' ), PHP_INT_MAX );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ), 5 );
	}

	// ── Which screens ───────────────────────────────────────────────────────

	/**
	 * Pages drawn inside the frame. Add-ons name theirs through the filter; a
	 * screen that is not listed stays an ordinary WordPress page.
	 */
	private static function screens() {
		return (array) apply_filters(
			'handypay_app_screens',
			array(
				'handypay', 'handypay-payments', 'handypay-customers', 'handypay-subscribers', 'handypay-disputes',
				'handypay-links', 'handypay-reports', 'handypay-plan', 'handypay-addons', 'handypay-settings',
				'handypay-fonts', 'handypay-setup', 'handypay-pro-branding', 'handypay-wc-subscriptions',
			)
		);
	}

	public static function current_page() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which screen is open.
		return isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
	}

	/** The frame replaces the WordPress menu, so only people who can use its links get it. */
	public static function is_app_screen() {
		global $pagenow;
		return 'admin.php' === $pagenow && current_user_can( 'manage_options' ) && in_array( self::current_page(), self::screens(), true );
	}

	private static function is_wizard() {
		return 'handypay-setup' === self::current_page();
	}

	public function body_class( $classes ) {
		if ( self::is_app_screen() ) {
			$classes .= ' handypay-app hpu-app' . ( self::is_wizard() ? ' hpu-wizard' : '' );
		}
		return $classes;
	}

	public function assets() {
		if ( ! self::is_app_screen() ) {
			return;
		}
		wp_enqueue_style( 'handypay-ui', HANDYPAY_PLUGIN_URL . 'assets/css/handypay-ui.css', array(), HANDYPAY_VERSION );
		wp_enqueue_script( 'handypay-ui', HANDYPAY_PLUGIN_URL . 'assets/js/handypay-ui.js', array(), HANDYPAY_VERSION, true );
		$flash = get_transient( self::FLASH . get_current_user_id() );
		if ( $flash ) {
			delete_transient( self::FLASH . get_current_user_id() );
		}
		wp_localize_script(
			'handypay-ui',
			'HandypayApp',
			array(
				'i18n'  => array(
					'confirm'      => __( 'Confirm', 'handypay-payments' ),
					'cancel'       => __( 'Cancel', 'handypay-payments' ),
					'close'        => __( 'Close', 'handypay-payments' ),
					'copied'       => __( 'Copied', 'handypay-payments' ),
					'confirmTitle' => __( 'Are you sure?', 'handypay-payments' ),
				),
				'flash' => $flash ? $flash : null,
			)
		);
	}

	/**
	 * Message shown as a toast on the next HandyPay screen this person opens.
	 * Kept per user, so one admin's "Refunded $500" never shows for another.
	 */
	public static function flash( $message, $type = 'success' ) {
		set_transient( self::FLASH . get_current_user_id(), array( 'message' => (string) $message, 'type' => (string) $type ), 60 );
	}

	// ── Frame ───────────────────────────────────────────────────────────────

	/** Printed before the page. Sidebar now; the bar goes to the top of the page panel. */
	public function frame() {
		if ( ! self::is_app_screen() ) {
			return;
		}
		// Other plugins' notices stay out of here; ours follow in panel_top().
		remove_all_actions( 'admin_notices' );
		remove_all_actions( 'all_admin_notices' );
		add_action( 'all_admin_notices', array( $this, 'panel_top' ) );
		if ( ! self::is_wizard() ) {
			$this->sidebar();
		}
	}

	/**
	 * Sidebar groups. Payments and disputes carry a number when something new
	 * is waiting, like the portal's.
	 *
	 * @return array<string,array{label:string,icon:string,items:array<string,string>}>
	 */
	private function menu() {
		$menu = array(
			'main'    => array(
				'label' => __( 'Main', 'handypay-payments' ),
				'icon'  => 'home',
				'items' => array(
					'handypay'             => __( 'Overview', 'handypay-payments' ),
					'handypay-payments'    => __( 'Payments', 'handypay-payments' ),
					'handypay-customers'   => __( 'Customers', 'handypay-payments' ),
					'handypay-subscribers' => __( 'Subscribers', 'handypay-payments' ),
					'handypay-disputes'    => __( 'Disputes', 'handypay-payments' ),
				),
			),
			'tools'   => array(
				'label' => __( 'Tools', 'handypay-payments' ),
				'icon'  => 'tools',
				'items' => array(
					'handypay-links'   => __( 'Payment buttons', 'handypay-payments' ),
					'handypay-reports' => __( 'Reports', 'handypay-payments' ),
				),
			),
			'account' => array(
				'label' => __( 'Account', 'handypay-payments' ),
				'icon'  => 'plan',
				'items' => array(
					'handypay-plan'   => __( 'Plan', 'handypay-payments' ),
					'handypay-addons' => __( 'Add-ons', 'handypay-payments' ),
				),
			),
		);
		if ( class_exists( 'Handypay_WC_Admin' ) ) {
			$menu['tools']['items']['handypay-wc-subscriptions'] = __( 'Store subscriptions', 'handypay-payments' );
		}
		if ( class_exists( 'Hpb_Plugin' ) || class_exists( 'Hpb_Admin' ) ) {
			$menu['tools']['items']['hpb'] = __( 'Bookings', 'handypay-payments' );
		}
		/**
		 * Sidebar of the HandyPay screens.
		 *
		 * @param array $menu Group => label, icon (see Handypay_UI::icon()), items (page slug => label).
		 */
		return (array) apply_filters( 'handypay_app_menu', $menu );
	}

	/** Page that is lit up. Screens without an entry of their own belong to another one. */
	private static function active_page() {
		$parents = array( 'handypay-fonts' => 'handypay-settings' );
		return $parents[ self::current_page() ] ?? self::current_page();
	}

	/** Numbers beside the entries: page slug => how many are new. */
	private static function counts() {
		$user = get_current_user_id();
		$seen = (string) get_user_option( self::SEEN_META, $user );
		if ( '' === $seen || 'handypay-payments' === self::current_page() ) {
			update_user_option( $user, self::SEEN_META, current_time( 'mysql', true ) );
			$new = 0;
		} else {
			$new = Handypay_Payments::count_paid_since( $seen );
		}
		return array( 'handypay-payments' => $new, 'handypay-disputes' => Handypay_Payments::count_open_disputes() );
	}

	private static function count_badge( $count, $class = '' ) {
		if ( $count < 1 ) {
			return '';
		}
		/* translators: %s: number of new entries */
		$words = sprintf( _n( '%s new', '%s new', $count, 'handypay-payments' ), number_format_i18n( $count ) );
		return '<span class="hpu-nav__count ' . esc_attr( $class ) . '" title="' . esc_attr( $words ) . '"><span aria-hidden="true">' . ( $count > 99 ? '99+' : (int) $count ) . '</span><span class="hpu-sr">' . esc_html( $words ) . '</span></span>';
	}

	/** One entry at the foot of the sidebar or in one of its menus. */
	private static function entry( $label, $url, $mark, $new_tab = false, $current = false ) {
		return '<a class="hpu-nav__item" href="' . esc_url( $url ) . '"' . ( $current ? ' aria-current="page"' : '' ) . ( $new_tab ? ' target="_blank" rel="noopener"' : '' ) . '>' . $mark . '<span>' . esc_html( $label ) . '</span>'
			. ( $new_tab ? '<span class="hpu-sr"> ' . esc_html__( '(opens in a new tab)', 'handypay-payments' ) . '</span>' : '' ) . '</a>';
	}

	private function sidebar() {
		$counts = self::counts();
		$active = self::active_page();
		$user   = wp_get_current_user();
		$icon   = get_site_icon_url( 64 );
		$status = Handypay_Service_Hub::known_status();
		$words  = array( 'ok' => __( 'Everything is working', 'handypay-payments' ), 'degraded' => __( 'Problems reported', 'handypay-payments' ) );
		// The choice of the last visit applies before anything is drawn, so nothing jumps.
		wp_print_inline_script_tag( 'try{if("0"===localStorage.getItem("hpuNav"))document.body.classList.add("hpu-nav-hidden");}catch(e){}' );
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- icon(), entry() and count_badge() return escaped markup.
		?>
		<aside class="hpu-nav" id="hpu-nav">
			<div class="hpu-nav__head">
				<details class="hpu-menu">
					<summary class="hpu-nav__shop">
						<span class="hpu-nav__logo"><img src="<?php echo esc_url( $icon ? $icon : HANDYPAY_PLUGIN_URL . 'assets/img/logo-mark.svg' ); ?>" alt=""></span>
						<span class="hpu-nav__name"><?php echo esc_html( get_bloginfo( 'name' ) ? get_bloginfo( 'name' ) : 'HandyPay' ); ?></span>
						<?php echo Handypay_UI::icon( 'updown' ); ?>
					</summary>
					<div class="hpu-menu__pop">
						<?php
						echo self::entry( __( 'View your site', 'handypay-payments' ), home_url( '/' ), Handypay_UI::icon( 'store' ), true );
						echo self::entry( __( 'HandyPay portal', 'handypay-payments' ), 'https://merchant.handypay.me/dashboard', Handypay_UI::icon( 'external' ), true );
						echo self::entry( __( 'Back to WordPress', 'handypay-payments' ), admin_url(), Handypay_UI::icon( 'exit' ) );
						?>
					</div>
				</details>
			</div>
			<nav class="hpu-nav__scroll" aria-label="<?php esc_attr_e( 'HandyPay', 'handypay-payments' ); ?>">
				<?php foreach ( $this->menu() as $key => $group ) : ?>
					<details class="hpu-nav__group" data-hpu-group="<?php echo esc_attr( $key ); ?>" open>
						<summary>
							<?php echo Handypay_UI::icon( $group['icon'] ); ?><span><?php echo esc_html( $group['label'] ); ?></span>
							<?php echo self::count_badge( array_sum( array_intersect_key( $counts, $group['items'] ) ), 'is-sum' ) . Handypay_UI::icon( 'down', 12 ); ?>
						</summary>
						<ul>
							<?php foreach ( $group['items'] as $page => $label ) : ?>
								<li><a class="hpu-nav__item" href="<?php echo esc_url( admin_url( 'admin.php?page=' . $page ) ); ?>"<?php echo $page === $active ? ' aria-current="page"' : ''; ?>><span><?php echo esc_html( $label ); ?></span><?php echo self::count_badge( $counts[ $page ] ?? 0 ); ?></a></li>
							<?php endforeach; ?>
						</ul>
					</details>
				<?php endforeach; ?>
			</nav>
			<div class="hpu-nav__foot">
				<?php
				echo self::entry( __( 'Settings', 'handypay-payments' ), admin_url( 'admin.php?page=handypay-settings' ), Handypay_UI::icon( 'settings' ), false, 'handypay-settings' === $active );
				echo self::entry( __( 'System status', 'handypay-payments' ), Handypay_Service_Hub::STATUS_PAGE_URL, '<span class="hpu-nav__status is-' . esc_attr( $status ) . '" title="' . esc_attr( $words[ $status ] ?? '' ) . '"></span>', true );
				echo self::entry( __( 'Support', 'handypay-payments' ), 'mailto:' . Handypay_Service_Hub::SUPPORT_EMAIL, Handypay_UI::icon( 'support' ) );
				?>
				<details class="hpu-menu hpu-menu--up">
					<summary class="hpu-nav__item hpu-nav__me">
						<span class="hpu-nav__initials" aria-hidden="true"><?php echo esc_html( self::initials( $user->display_name ) ); ?></span>
						<span><?php echo esc_html( $user->display_name ); ?></span><?php echo Handypay_UI::icon( 'down', 12 ); ?>
					</summary>
					<div class="hpu-menu__pop">
						<?php
						echo self::entry( __( 'Your WordPress profile', 'handypay-payments' ), admin_url( 'profile.php' ), Handypay_UI::icon( 'user' ) );
						echo self::entry( __( 'Back to WordPress', 'handypay-payments' ), admin_url(), Handypay_UI::icon( 'exit' ) );
						echo self::entry( __( 'Log out', 'handypay-payments' ), wp_logout_url(), Handypay_UI::icon( 'logout' ) );
						?>
					</div>
				</details>
			</div>
		</aside>
		<button type="button" class="hpu-scrim" tabindex="-1" aria-label="<?php esc_attr_e( 'Close menu', 'handypay-payments' ); ?>"></button>
		<?php
		// phpcs:enable
	}

	/** "Ann Brown" to "AB", "rigadmin" to "RI". */
	private static function initials( $name ) {
		$words = preg_split( '/\s+/u', trim( (string) $name ), -1, PREG_SPLIT_NO_EMPTY );
		$first = function ( $word, $count ) { return function_exists( 'mb_substr' ) ? mb_substr( $word, 0, $count ) : substr( $word, 0, $count ); };
		$text  = count( $words ) > 1 ? $first( $words[0], 1 ) . $first( end( $words ), 1 ) : $first( $words[0] ?? 'H', 2 );
		return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $text ) : strtoupper( $text );
	}

	/** Header bar, test mode strip and our own notices, inside the page panel. */
	public function panel_top() {
		if ( ! self::is_wizard() ) {
			$this->bar();
		}
		// These matter most exactly here, so they come back after the clean-out
		// above: account suspended, wrong API address, secrets not encrypted,
		// confirmations not arriving, and changes the plugin made or wants checked.
		ob_start();
		Handypay_Settings::maybe_render_went_live_notice();
		Handypay_Settings::maybe_render_suspended_notice();
		Handypay_Settings::maybe_warn_api_base_changed();
		Handypay_Settings::maybe_render_crypto_notice();
		Handypay_Settings::maybe_render_webhook_missing_notice();
		Handypay_Settings::maybe_render_flagged_notices();
		Handypay_Currency_Check::maybe_render_notice();
		/** Add-ons print their notices for HandyPay screens here. */
		do_action( 'handypay_app_notices' );
		$notices = trim( (string) ob_get_clean() );
		// WordPress moves every notice on the page to just after this marker.
		echo '<div class="hpu-notices"><hr class="wp-header-end">' . $notices . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by each notice.
	}

	private function bar() {
		$test  = Handypay_Settings::is_test_mode();
		$known = Handypay_Service_Hub::account_state( false );
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Handypay_UI returns escaped markup.
		echo '<div class="hpu-bar hpu-noprint">'
			. Handypay_UI::button( __( 'Show or hide the menu (Ctrl or Cmd and B)', 'handypay-payments' ), array( 'size' => 'icon', 'icon' => 'panel', 'variant' => 'ghost', 'class' => 'hpu-bar__toggle', 'aria-controls' => 'hpu-nav' ) )
			. '<span class="hpu-bar__line"></span><a class="hpu-bar__exit" href="' . esc_url( admin_url() ) . '" aria-label="' . esc_attr__( 'Back to WordPress', 'handypay-payments' ) . '">' . Handypay_UI::icon( 'exit', 14 ) . '<span>' . esc_html__( 'Back to WordPress', 'handypay-payments' ) . '</span></a><span class="hpu-bar__end">';
		if ( ! Handypay_Settings::is_configured() && ! $test ) {
			echo Handypay_UI::badge( 'inactive', __( 'Not connected', 'handypay-payments' ) );
		} elseif ( $test ) {
			echo Handypay_UI::badge( 'test', __( 'Test mode', 'handypay-payments' ) );
		} elseif ( in_array( $known, array( 'unfinished', 'paused', 'refused', 'suspended' ), true ) ) {
			echo Handypay_UI::badge( '', __( 'Not taking payments', 'handypay-payments' ), 'danger' );
		} elseif ( 'ready' === $known ) {
			echo Handypay_UI::badge( 'active', __( 'Live', 'handypay-payments' ) );
		} else {
			echo Handypay_UI::badge( '', __( 'Connected', 'handypay-payments' ) ); // not asked lately
		}
		echo Handypay_UI::button( __( 'Open portal', 'handypay-payments' ), array( 'href' => 'https://merchant.handypay.me/dashboard', 'size' => 'sm', 'variant' => 'ghost', 'new_tab' => true ) ) . '</span></div>';
		if ( $test ) {
			$has_key = '' !== (string) Handypay_Settings::get( 'test_api_key', '' );
			echo '<div class="hpu-teststrip hpu-noprint"><span>' . esc_html(
				$has_key
					? __( 'Test mode: no real money moves. Pay with card 4242 4242 4242 4242, any future date, any CVC. Do not ship orders paid now.', 'handypay-payments' )
					: __( 'Test mode is on but there is no test API key, so nobody can pay on this site.', 'handypay-payments' )
			) . '</span>';
			if ( Handypay_Settings::can_go_live() ) {
				echo '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=handypay_go_live' ), 'handypay_go_live' ) ) . '">' . esc_html__( 'Go live', 'handypay-payments' ) . '</a>';
			} elseif ( '' !== (string) Handypay_Settings::get( 'api_key', '' ) ) {
				echo '<span>' . esc_html__( 'Finish HandyPay onboarding to go live.', 'handypay-payments' ) . '</span>';
			}
			echo '</div>';
		}
		// phpcs:enable
	}
}
