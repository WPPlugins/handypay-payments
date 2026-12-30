<?php
/**
 * First-run setup wizard.
 *
 * On activation we set a one-time redirect flag; the merchant lands on a clean
 * welcome screen with a getting-started checklist (connect → style → embed).
 * The connect step returns to the wizard so the checklist updates in place.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Setup_Wizard {

	const MENU_SLUG       = 'handypay-setup';
	const REDIRECT_FLAG   = 'handypay_do_setup_redirect';
	const DISMISSED_OPTION = 'handypay_setup_dismissed';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_page' ) );
		add_action( 'admin_init', array( $this, 'maybe_redirect' ) );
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

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$connected = Handypay_Settings::is_configured();
		$has_button = ( class_exists( 'Handypay_Links_Db' ) && Handypay_Links_Db::count_all() > 0 );

		// Connect URL returns to THIS wizard so the checklist updates in place.
		$urls        = Handypay_Settings::portal_urls();
		$state       = Handypay_Settings::issue_connect_state();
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

		$dashboard_url = admin_url( 'admin.php?page=' . Handypay_Dashboard::MENU_SLUG );
		$settings_url  = admin_url( 'admin.php?page=' . Handypay_Settings::MENU_SLUG );
		$buttons_url   = admin_url( 'admin.php?page=' . Handypay_Admin_Links::MENU_SLUG . '&action=new' );
		// Progress: the first incomplete step is "current".
		$current_step = $connected ? ( $has_button ? 3 : 2 ) : 1;
		$all_done     = $connected && $has_button;
		?>
		<div class="hp-wizard">
			<div class="hp-wizard__top">
				<span class="hp-wizard__brand">
					<img class="hp-wizard__logo" src="<?php echo esc_url( HANDYPAY_PLUGIN_URL . 'assets/img/logo-mark.svg' ); ?>" alt="" width="26" height="26" />
					<span class="hp-wizard__mark">HandyPay</span>
				</span>
				<a class="hp-wizard__skip" href="<?php echo esc_url( $dashboard_url ); ?>"><?php esc_html_e( 'Skip setup', 'handypay-payments'); ?></a>
			</div>

			<div class="hp-wizard__body">
				<?php settings_errors( Handypay_Settings::OPTION_NAME ); ?>
				<header class="hp-wizard__head">
					<h1 class="hp-wizard__title"><?php esc_html_e( 'Welcome to HandyPay', 'handypay-payments'); ?></h1>
					<p class="hp-wizard__lede"><?php esc_html_e( 'Three quick steps to start accepting payments on your site.', 'handypay-payments'); ?></p>

					<div class="hp-wizard__progress" role="img" aria-label="<?php echo esc_attr( sprintf( /* translators: %d = step number */ __( 'Step %d of 3', 'handypay-payments'), $current_step ) ); ?>">
						<span class="hp-wizard__seg <?php echo $current_step >= 1 ? 'is-on' : ''; ?>"></span>
						<span class="hp-wizard__seg <?php echo $current_step >= 2 ? 'is-on' : ''; ?>"></span>
						<span class="hp-wizard__seg <?php echo $current_step >= 3 ? 'is-on' : ''; ?>"></span>
					</div>
					<p class="hp-wizard__progress-label">
						<?php
						printf(
							/* translators: %d = step number */
							esc_html__( 'Step %d of 3', 'handypay-payments'),
							(int) $current_step
						);
						?>
					</p>
				</header>

				<ol class="hp-wizard__steps">
					<!-- Step 1: connect -->
					<li class="hp-wstep <?php echo esc_attr( $connected ? 'is-done' : 'is-active' ); ?>">
						<span class="hp-wstep__check" aria-hidden="true"><?php echo esc_html( $connected ? '✓' : '1' ); ?></span>
						<div class="hp-wstep__body">
							<strong><?php esc_html_e( 'Connect your HandyPay account', 'handypay-payments'); ?></strong>
							<p><?php esc_html_e( 'One click — we create the API key and register the webhook for you.', 'handypay-payments'); ?></p>
							<?php if ( ! $connected ) : ?>
								<div class="hp-wstep__cta">
									<a class="hp-btn hp-btn--primary" href="<?php echo esc_url( $connect_url ); ?>"><?php esc_html_e( 'Connect HandyPay', 'handypay-payments'); ?> <span aria-hidden="true">→</span></a>
									<a class="hp-link" href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'or paste a key manually', 'handypay-payments'); ?></a>
								</div>
								<p class="hp-wstep__signup">
									<?php esc_html_e( 'New to HandyPay?', 'handypay-payments'); ?>
									<a href="<?php echo esc_url( $urls['signup'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Create a free account', 'handypay-payments'); ?> ↗</a>
								</p>
							<?php else : ?>
								<span class="hp-wstep__ok"><?php esc_html_e( 'Connected', 'handypay-payments'); ?></span>
							<?php endif; ?>
						</div>
					</li>

					<!-- Step 2: style -->
					<li class="hp-wstep <?php echo esc_attr( $connected && ! $has_button ? 'is-active' : 'is-pending' ); ?>">
						<span class="hp-wstep__check" aria-hidden="true">2</span>
						<div class="hp-wstep__body">
							<strong><?php esc_html_e( 'Make the button yours', 'handypay-payments'); ?></strong>
							<p><?php esc_html_e( 'Pick your colors, font, and size. Defaults to HandyPay green.', 'handypay-payments'); ?></p>
							<?php if ( $connected ) : ?>
								<div class="hp-wstep__cta">
									<a class="hp-btn hp-btn--primary" href="<?php echo esc_url( $settings_url ); ?>#hp-appearance"><?php esc_html_e( 'Customize appearance', 'handypay-payments'); ?> <span aria-hidden="true">→</span></a>
								</div>
							<?php else : ?>
								<a class="hp-link" href="<?php echo esc_url( $settings_url ); ?>#hp-appearance"><?php esc_html_e( 'Customize appearance', 'handypay-payments'); ?> →</a>
							<?php endif; ?>
						</div>
					</li>

					<!-- Step 3: add a button -->
					<li class="hp-wstep <?php echo esc_attr( $has_button ? 'is-done' : 'is-pending' ); ?>">
						<span class="hp-wstep__check" aria-hidden="true"><?php echo esc_html( $has_button ? '✓' : '3' ); ?></span>
						<div class="hp-wstep__body">
							<strong><?php esc_html_e( 'Create your first payment button', 'handypay-payments'); ?></strong>
							<p><?php esc_html_e( 'One button per service or product. Embed it, share a link, or both.', 'handypay-payments'); ?></p>
							<a class="hp-link" href="<?php echo esc_url( $buttons_url ); ?>"><?php esc_html_e( 'Create a payment button', 'handypay-payments'); ?> →</a>
						</div>
					</li>
				</ol>

				<div class="hp-wizard__foot">
					<?php if ( $all_done ) : ?>
						<a class="hp-btn hp-btn--primary" href="<?php echo esc_url( $dashboard_url ); ?>"><?php esc_html_e( 'Go to dashboard', 'handypay-payments'); ?> <span aria-hidden="true">→</span></a>
					<?php else : ?>
						<a class="hp-wizard__later" href="<?php echo esc_url( $dashboard_url ); ?>"><?php esc_html_e( 'I\'ll do this later — take me to the dashboard', 'handypay-payments'); ?> →</a>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}
}
