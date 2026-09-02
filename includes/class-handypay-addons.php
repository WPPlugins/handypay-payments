<?php
/**
 * "Add-ons" screen — cross-promotes the rest of the HandyPay plugin family
 * with smart Active / Activate / Get-it actions.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Addons {

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ), 30 );
	}

	public function menu() {
		add_submenu_page(
			Handypay_Dashboard::MENU_SLUG,
			__( 'Add-ons', 'handypay-payments'),
			__( 'Add-ons', 'handypay-payments'),
			'manage_options',
			'handypay-addons',
			array( $this, 'render' )
		);
	}

	/** The HandyPay plugin family. */
	public static function ecosystem() {
		$logo = HANDYPAY_PLUGIN_URL . 'assets/img/logo-mark.svg';
		return array(
			array( 'file' => 'handypay/handypay.php', 'name' => 'HandyPay Payments', 'desc' => __( 'Pay buttons, payment links & a branded checkout — paid to your local bank.', 'handypay-payments'), 'dash' => admin_url( 'admin.php?page=handypay' ), 'logo' => $logo ),
			array( 'file' => 'handypay-bookings/handypay-bookings.php', 'name' => 'HandyPay Bookings', 'desc' => __( 'Appointments with deposits and a drag-and-drop calendar.', 'handypay-payments'), 'dash' => admin_url( 'admin.php?page=hpb' ), 'logo' => $logo ),
			array( 'file' => 'handypay-for-woocommerce/handypay-for-woocommerce.php', 'name' => 'HandyPay for WooCommerce', 'desc' => __( 'Accept HandyPay at WooCommerce checkout, one-time and subscriptions, on the hosted payment page.', 'handypay-payments'), 'dash' => admin_url( 'admin.php?page=wc-settings&tab=checkout&section=handypay' ), 'logo' => $logo ),
		);
	}

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$installed = get_plugins();
		$self      = 'handypay/handypay.php';
		?>
		<div class="wrap hp-page-wrap">
			<header class="hp-page-head"><div>
				<h1 class="hp-page-head__title"><?php esc_html_e( 'Add-ons', 'handypay-payments'); ?></h1>
				<p class="hp-muted"><?php esc_html_e( 'More from HandyPay — one merchant account powers all of them.', 'handypay-payments'); ?></p>
			</div></header>
			<div class="handypay-addons">
				<?php foreach ( self::ecosystem() as $p ) :
					if ( $p['file'] === $self ) { continue; }
					$active = is_plugin_active( $p['file'] );
					$exists = isset( $installed[ $p['file'] ] );
					?>
					<div class="handypay-addon">
						<div class="handypay-addon__row">
							<span class="handypay-addon__logo"><img src="<?php echo esc_url( $p['logo'] ); ?>" width="24" height="24" alt="" /></span>
							<div>
								<div class="handypay-addon__name"><?php echo esc_html( $p['name'] ); ?><?php echo $active ? ' <span class="handypay-addon__badge">' . esc_html__( 'Active', 'handypay-payments') . '</span>' : ''; ?></div>
								<div class="hp-muted"><?php echo esc_html( $p['desc'] ); ?></div>
							</div>
						</div>
						<div class="handypay-addon__cta">
							<?php if ( $active ) : ?>
								<a class="hp-link" href="<?php echo esc_url( $p['dash'] ); ?>"><?php esc_html_e( 'Open →', 'handypay-payments'); ?></a>
							<?php elseif ( $exists ) : ?>
								<a class="hp-btn hp-btn--primary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( $p['file'] ) ), 'activate-plugin_' . $p['file'] ) ); ?>"><?php esc_html_e( 'Activate', 'handypay-payments'); ?></a>
							<?php else : ?>
								<a class="hp-btn hp-btn--primary" href="https://handypay.me" target="_blank" rel="noopener"><?php esc_html_e( 'Get it →', 'handypay-payments'); ?></a>
							<?php endif; ?>
						</div>
					</div>
				<?php endforeach; ?>
			</div>

			<h2 class="hp-page-head__title" style="font-size:16px;margin:28px 0 12px"><?php esc_html_e( 'Coming soon & Pro', 'handypay-payments'); ?></h2>
			<div class="handypay-addons">
				<?php
				$soon = array(
					array( 'icon' => 'whatsapp-logo', 'name' => __( 'WhatsApp notifications', 'handypay-payments'), 'desc' => __( 'Receipts & payment alerts sent over WhatsApp.', 'handypay-payments'), 'badge' => __( 'Soon', 'handypay-payments') ),
					array( 'icon' => 'arrows-clockwise', 'name' => __( 'Subscriptions', 'handypay-payments'), 'desc' => __( 'Recurring billing & memberships, paid locally. Mark any WooCommerce product as a HandyPay subscription.', 'handypay-payments'), 'badge' => __( 'New', 'handypay-payments'), 'link' => 'https://wordpress.org/plugins/handypay-for-woocommerce/', 'cta' => __( 'Get HandyPay for WooCommerce →', 'handypay-payments') ),
					array( 'icon' => 'cursor-click', 'name' => __( 'Triggers & workflows', 'handypay-payments'), 'desc' => __( 'Fire webhooks, emails & actions when a payment event happens — connect Zapier and more.', 'handypay-payments'), 'badge' => __( 'Soon', 'handypay-payments') ),
					array( 'icon' => 'sparkle', 'name' => __( 'White-label branding', 'handypay-payments'), 'desc' => __( 'Your logo & colours on the checkout and emails.', 'handypay-payments'), 'badge' => __( 'Pro', 'handypay-payments'), 'link' => admin_url( 'admin.php?page=handypay-plan' ) ),
				);
				foreach ( $soon as $u ) :
					$pro = ( __( 'Pro', 'handypay-payments') === $u['badge'] );
					?>
					<div class="handypay-addon"<?php echo empty( $u['link'] ) ? ' style="opacity:.72"' : ''; ?>>
						<div class="handypay-addon__row">
							<span class="handypay-addon__logo"><?php Handypay_Icons::e( $u['icon'], 22 ); ?></span>
							<div>
								<div class="handypay-addon__name"><?php echo esc_html( $u['name'] ); ?> <span class="handypay-addon__badge handypay-addon__badge--<?php echo $pro ? 'pro' : ( __( 'New', 'handypay-payments') === $u['badge'] ? 'new' : 'soon' ); ?>"><?php echo esc_html( $u['badge'] ); ?></span></div>
								<div class="hp-muted"><?php echo esc_html( $u['desc'] ); ?></div>
							</div>
						</div>
						<?php if ( ! empty( $u['link'] ) ) : ?>
							<div class="handypay-addon__cta"><a class="hp-link" href="<?php echo esc_url( $u['link'] ); ?>"><?php echo esc_html( ! empty( $u['cta'] ) ? $u['cta'] : __( 'Upgrade →', 'handypay-payments') ); ?></a></div>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}
}
