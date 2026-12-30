<?php
/**
 * Public-facing payment link page.
 * URL: /handypay/pay/{slug}
 *
 * Renders a minimal, self-contained HTML page (no theme chrome) so it looks
 * consistent across every merchant's site — same vibe as a hosted Stripe link.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Link_Page {

	const QUERY_VAR = 'handypay_link';
	const AJAX_ACTION = 'handypay_create_link_session';

	public function __construct() {
		add_action( 'init', array( $this, 'register_rewrite' ) );
		add_filter( 'query_vars', array( $this, 'register_query_var' ) );
		add_action( 'template_redirect', array( $this, 'maybe_render' ) );

		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'ajax_create_session' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX_ACTION, array( $this, 'ajax_create_session' ) );
	}

	public function register_rewrite() {
		add_rewrite_rule( '^handypay/pay/([^/]+)/?$', 'index.php?' . self::QUERY_VAR . '=$matches[1]', 'top' );
	}

	public function register_query_var( $vars ) {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	public function maybe_render() {
		$slug = get_query_var( self::QUERY_VAR );
		if ( ! $slug ) {
			return;
		}

		// The page embeds a per-visitor nonce and reflects the link's live
		// status, so caches/CDNs must not store it — and there is no reason
		// to let another site frame a payment page (clickjacking).
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
		header( 'X-Frame-Options: SAMEORIGIN' );

		// This page prints itself and exits, so wp_enqueue_scripts never runs.
		Handypay_Plugin::register_frontend_assets();

		$link = Handypay_Links_Db::find_by_slug( $slug );
		if ( ! $link ) {
			status_header( 404 );
			$this->render_error( __( 'Payment link not found', 'handypay-payments'), __( 'This payment link doesn\'t exist or has been removed.', 'handypay-payments') );
			exit;
		}

		$status = Handypay_Links_Db::status( $link );
		if ( 'active' !== $status ) {
			status_header( 410 ); // Gone
			$this->render_error(
				$this->status_title( $status ),
				$this->status_message( $status )
			);
			exit;
		}

		$this->render_pay_page( $link );
		exit;
	}

	// ── Render ──────────────────────────────────────────────────────────────

	private function render_pay_page( array $link ) {
		$bg     = $link['button_bg']         ?: Handypay_Settings::get( 'button_bg', '#111' );
		$txt    = $link['button_text_color'] ?: Handypay_Settings::get( 'button_text_color', '#fff' );
		$hover  = $link['button_hover_bg']   ?: Handypay_Settings::get( 'button_hover_bg', '#222' );
		$radius = isset( $link['button_radius'] ) && '' !== $link['button_radius']
			? (int) $link['button_radius']
			: (int) Handypay_Settings::get( 'button_radius', 10 );

		$button_text = $link['button_text'] ?: Handypay_Settings::get( 'button_text', __( 'Pay now', 'handypay-payments') );
		$amount      = number_format( ( (int) $link['amount_cents'] ) / 100, 2 );
		$currency    = strtoupper( (string) $link['currency'] );
		$site_name   = get_bloginfo( 'name' );
		$site_home   = home_url( '/' );
		$nonce       = wp_create_nonce( 'handypay_create_link_session' );
		$require_email = ! empty( $link['require_email'] );

		$ajax_url  = admin_url( 'admin-ajax.php' );

		// Enqueue the standalone page's styles/scripts (registered in Handypay_Plugin::register_frontend_assets).
		wp_enqueue_style( 'handypay-fonts' );
		wp_enqueue_style( 'handypay' );
		wp_enqueue_style( 'handypay-link-page' );
		wp_enqueue_script( 'handypay-link-page' );
		wp_localize_script(
			'handypay-link-page',
			'HandypayLinkConfig',
			array(
				'ajaxUrl' => $ajax_url,
				'nonce'   => $nonce,
				'slug'    => $link['slug'],
				'i18n'    => array(
					'paying' => __( 'Redirecting…', 'handypay-payments'),
					'error'  => __( 'Something went wrong. Please try again.', 'handypay-payments'),
				),
			)
		);

		// Branding is provided by the separate HandyPay Pro add-on (not bundled in
		// this free plugin) via these filters. With no add-on active, the page
		// renders in its default, unbranded style.
		$site_link  = '<a class="handypay-link-card__site" href="' . esc_url( $site_home ) . '">' . esc_html( $site_name ) . '</a>';
		$body_style = (string) apply_filters( 'handypay_pay_body_style', '', $link );
		$body_class = (string) apply_filters( 'handypay_pay_body_class', 'handypay-link-page', $link );
		$header_html = (string) apply_filters( 'handypay_pay_header_html', $site_link, $link );
		$footer_text = (string) apply_filters( 'handypay_pay_footer_text', '', $link );
		// Attribution is opt-in and off by default (WordPress.org guideline).
		$show_powered_by = (int) Handypay_Settings::get( 'show_powered_by', 0 );

		$style = sprintf(
			'--handypay-bg:%s;--handypay-text:%s;--handypay-hover-bg:%s;--handypay-radius:%dpx;--handypay-padding-y:%dpx;--handypay-padding-x:%dpx;--handypay-font-size:%dpx;--handypay-font-weight:%d;',
			esc_attr( $bg ),
			esc_attr( $txt ),
			esc_attr( $hover ),
			(int) $radius,
			(int) Handypay_Settings::get( 'button_padding_y', 14 ),
			(int) Handypay_Settings::get( 'button_padding_x', 24 ),
			(int) Handypay_Settings::get( 'button_font_size', 16 ),
			(int) Handypay_Settings::get( 'button_font_weight', 600 )
		);
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_locale() ); ?>">
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>" />
	<meta name="viewport" content="width=device-width, initial-scale=1" />
	<meta name="robots" content="noindex,nofollow" />
	<title><?php echo esc_html( $link['name'] . ' — ' . $site_name ); ?></title>
	<?php wp_print_styles( array( 'handypay-fonts', 'handypay', 'handypay-link-page' ) ); ?>
</head>
<body class="<?php echo esc_attr( $body_class ); ?>" style="<?php echo esc_attr( $body_style ); ?>">
	<main class="handypay-link-card">
		<header class="handypay-link-card__head">
			<?php echo wp_kses_post( $header_html ); ?>
		</header>

		<h1 class="handypay-link-card__title"><?php echo esc_html( $link['name'] ); ?></h1>

		<?php if ( ! empty( $link['description'] ) ) : ?>
			<div class="handypay-link-card__desc"><?php echo wp_kses_post( $link['description'] ); ?></div>
		<?php endif; ?>

		<div class="handypay-link-card__amount">
			<span class="handypay-link-card__amount-value"><?php echo esc_html( $amount ); ?></span>
			<span class="handypay-link-card__amount-currency"><?php echo esc_html( $currency ); ?></span>
		</div>

		<form class="handypay-link-card__form" method="post" data-handypay-link-form>
			<?php if ( $require_email ) : ?>
				<label class="handypay-link-card__email">
					<span><?php esc_html_e( 'Your email', 'handypay-payments'); ?></span>
					<input type="email" name="email" required autocomplete="email" placeholder="you@example.com" />
				</label>
			<?php endif; ?>

			<div class="handypay-pay" data-handypay style="<?php echo esc_attr( $style ); ?>">
				<button type="submit" class="handypay-button">
					<span class="handypay-button__label"><?php echo esc_html( $button_text ); ?></span>
					<span class="handypay-button__spinner" aria-hidden="true"></span>
				</button>
				<div class="handypay-message" role="alert" aria-live="polite"></div>
			</div>
		</form>

		<footer class="handypay-link-card__foot">
			<?php
			if ( '' !== $footer_text ) {
				echo esc_html( $footer_text );
			}
			if ( $show_powered_by ) {
				if ( '' !== $footer_text ) {
					echo ' · ';
				}
				esc_html_e( 'Secure checkout powered by HandyPay.', 'handypay-payments');
			}
			?>
		</footer>
	</main>

	<?php wp_print_scripts( array( 'handypay-link-page' ) ); ?>
</body>
</html>
		<?php
	}

	private function render_error( $title, $message ) {
		$site_name = get_bloginfo( 'name' );
		wp_enqueue_style( 'handypay-fonts' );
		wp_enqueue_style( 'handypay-link-page' );
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_locale() ); ?>">
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>" />
	<meta name="viewport" content="width=device-width, initial-scale=1" />
	<meta name="robots" content="noindex,nofollow" />
	<title><?php echo esc_html( $title . ' — ' . $site_name ); ?></title>
	<?php wp_print_styles( array( 'handypay-fonts', 'handypay-link-page' ) ); ?>
</head>
<body class="handypay-link-page">
	<main class="handypay-link-card handypay-link-card--error">
		<h1 class="handypay-link-card__title"><?php echo esc_html( $title ); ?></h1>
		<p class="handypay-link-card__desc"><?php echo esc_html( $message ); ?></p>
		<p><a class="handypay-link-card__back" href="<?php echo esc_url( home_url( '/' ) ); ?>">← <?php echo esc_html( $site_name ); ?></a></p>
	</main>
</body>
</html>
		<?php
	}

	private function status_title( $status ) {
		switch ( $status ) {
			case 'inactive': return __( 'Payment link unavailable', 'handypay-payments');
			case 'used_up':  return __( 'Payment link already used', 'handypay-payments');
			case 'expired':  return __( 'Payment link expired', 'handypay-payments');
			default:         return __( 'Payment link unavailable', 'handypay-payments');
		}
	}

	private function status_message( $status ) {
		switch ( $status ) {
			case 'inactive': return __( 'The merchant has temporarily disabled this link.', 'handypay-payments');
			case 'used_up':  return __( 'This was a one-time link and has already been paid.', 'handypay-payments');
			case 'expired':  return __( 'This link is past its expiration date.', 'handypay-payments');
			default:         return __( 'Please contact the merchant for a new link.', 'handypay-payments');
		}
	}

	// ── AJAX: create checkout session for a specific link ───────────────────

	public function ajax_create_session() {
		check_ajax_referer( 'handypay_create_link_session', 'nonce' );

		if ( ! Handypay_Rate_Limit::allow( 'link' ) ) {
			Handypay_Rate_Limit::refuse();
		}

		$slug = isset( $_POST['slug'] ) ? sanitize_title( wp_unslash( $_POST['slug'] ) ) : '';
		if ( ! $slug ) {
			wp_send_json_error( array( 'message' => __( 'Missing link.', 'handypay-payments') ), 400 );
		}

		$link = Handypay_Links_Db::find_by_slug( $slug );
		if ( ! $link || ! Handypay_Links_Db::is_payable( $link ) ) {
			wp_send_json_error( array( 'message' => __( 'This payment link is not available.', 'handypay-payments') ), 410 );
		}

		$client = new Handypay_Api_Client();
		if ( ! $client->is_configured() ) {
			wp_send_json_error( array( 'message' => __( 'HandyPay is not configured on this site.', 'handypay-payments') ), 500 );
		}

		$email = '';
		if ( ! empty( $link['require_email'] ) ) {
			$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
			if ( ! $email || ! is_email( $email ) ) {
				wp_send_json_error( array( 'message' => __( 'Please enter a valid email.', 'handypay-payments') ), 400 );
			}
		}

		$success_url = self::resolve_redirect_url( 'success_page_id' );
		$success_url .= ( strpos( $success_url, '?' ) === false ? '?' : '&' ) . 'handypay_session={CHECKOUT_SESSION_ID}';
		$cancel_url  = self::resolve_redirect_url( 'cancel_page_id' );

		$resp = $client->create_payment_session(
			array(
				'amount_cents'   => (int) $link['amount_cents'],
				'currency'       => $link['currency'],
				'name'           => $link['name'],
				'quantity'       => 1,
				'customer_email' => $email ?: null,
				'success_url'    => $success_url,
				'cancel_url'     => $cancel_url,
				'metadata'       => array(
					'source'         => 'wp-handypay-link',
					'order_type'     => 'payment_link',
					'order_ref'      => (string) $link['id'],
					'wp_link_slug'   => $link['slug'],
					'wp_link_id'     => (string) $link['id'],
					'wp_home'        => home_url( '/' ),
					'site_url'       => home_url( '/' ),
					'plugin'         => 'handypay-payments',
					'plugin_version' => HANDYPAY_VERSION,
				),
			)
		);

		if ( is_wp_error( $resp ) ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( '[HandyPay] link session failed for ' . $slug . ': ' . $resp->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
			// Suspended merchant: clean, neutral copy for the payer (no redirect).
			if ( 'handypay_suspended' === $resp->get_error_code() ) {
				wp_send_json_error( array( 'message' => __( 'Payments are temporarily unavailable.', 'handypay-payments') ), 403 );
			}
			wp_send_json_error( array( 'message' => $resp->get_error_message() ), 502 );
		}

		$session_id   = (string) ( $resp['id'] ?? '' );
		$checkout_url = (string) ( $resp['url'] ?? $resp['checkout_url'] ?? '' );
		if ( ! $session_id || ! $checkout_url ) {
			wp_send_json_error( array( 'message' => __( 'Checkout could not start.', 'handypay-payments') ), 502 );
		}

		Handypay_Db::insert_pending(
			array(
				'session_id'     => $session_id,
				'link_id'        => (int) $link['id'],
				'amount_cents'   => (int) $link['amount_cents'],
				'currency'       => $link['currency'],
				'description'    => $link['name'],
				'customer_email' => $email,
				'metadata'       => array( 'link_slug' => $link['slug'] ),
			)
		);

		wp_send_json_success(
			array(
				'session_id'   => $session_id,
				'checkout_url' => $checkout_url,
			)
		);
	}

	private static function resolve_redirect_url( $option_key ) {
		$page_id = (int) Handypay_Settings::get( $option_key, 0 );
		if ( $page_id > 0 ) {
			$url = get_permalink( $page_id );
			if ( $url ) {
				return $url;
			}
		}
		return home_url( '/' );
	}
}
