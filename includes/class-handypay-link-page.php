<?php
/**
 * The public page of a payment button: /handypay/pay/{slug}
 *
 * One page of its own, without the theme, so it looks the same on every site.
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

		$link   = Handypay_Links_Db::find_by_slug( $slug );
		$status = $link ? Handypay_Links_Db::status( $link ) : 'missing';
		if ( 'active' === $status ) {
			self::pay_page( $link );
		} else {
			status_header( $link ? 410 : 404 );
			self::closed_page( $status, $link ? $link : array() );
		}
		exit;
	}

	// ── Render ──────────────────────────────────────────────────────────────

	/** The payment page as a string, for the preview beside the button form. Holds every part; those not in use are hidden. */
	public static function preview( array $link ) {
		Handypay_Plugin::register_frontend_assets();
		ob_start();
		self::pay_page( $link, true );
		return ob_get_clean();
	}

	/**
	 * Everything up to the content. Branding comes from the separate HandyPay Pro
	 * add-on through these filters; without it the page has the merchant's site
	 * name and button colours.
	 */
	private static function page_start( $title, array $link, $preview = false ) {
		$style  = (string) apply_filters( 'handypay_pay_body_style', '', $link );
		$class  = (string) apply_filters( 'handypay_pay_body_class', 'handypay-link-page', $link );
		$header = (string) apply_filters( 'handypay_pay_header_html', '<a class="handypay-link-card__site" href="' . esc_url( home_url( '/' ) ) . '">' . esc_html( get_bloginfo( 'name' ) ) . '</a>', $link );
		$sheets = array( 'handypay-fonts', 'handypay', 'handypay-link-page' );
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( str_replace( '_', '-', get_locale() ) ); ?>">
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>" />
	<meta name="viewport" content="width=device-width, initial-scale=1" />
	<meta name="robots" content="noindex,nofollow" />
	<title><?php echo esc_html( $title . ' | ' . get_bloginfo( 'name' ) ); ?></title>
		<?php
		if ( $preview ) { // WordPress prints a stylesheet once per page, and the admin page around the preview has had these.
			$printer       = clone wp_styles();
			$printer->done = array();
			$printer->do_items( $sheets );
		} else {
			wp_print_styles( $sheets );
		}
		?>
</head>
<body class="<?php echo esc_attr( $class ); ?>" style="<?php echo esc_attr( $style ); ?>">
	<main class="handypay-link-card">
		<header class="handypay-link-card__head"><?php echo wp_kses_post( $header ); ?></header>
		<?php
	}

	private static function pay_page( array $link, $preview = false ) {
		$custom   = ! empty( $link['custom_amount'] );
		$quick    = Handypay_Links_Db::quick_amounts( $link );
		$currency = strtoupper( (string) $link['currency'] );
		$amount   = (int) $link['amount_cents'];
		$look     = self::look( $link );
		$footer   = (string) apply_filters( 'handypay_pay_footer_text', '', $link );
		// Print a part when it is in use, and in the preview always, hidden when it is not.
		$part = function ( $name, $used ) use ( $preview ) {
			return $preview ? ' data-part="' . esc_attr( $name ) . '"' . ( $used ? '' : ' hidden' ) : '';
		};

		if ( ! $preview ) {
			wp_enqueue_script( 'handypay-link-page' );
			wp_localize_script(
				'handypay-link-page',
				'HandypayLinkConfig',
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( 'handypay_create_link_session' ),
					'slug'    => $link['slug'],
					'i18n'    => array(
						'paying' => __( 'Opening checkout', 'handypay-payments' ),
						'error'  => __( 'Something went wrong. Please try again.', 'handypay-payments' ),
					),
				)
			);
		}

		self::page_start( (string) $link['name'], $link, $preview );
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- $part() returns a fixed attribute.
		if ( Handypay_Settings::is_test_mode() ) {
			echo '<p class="handypay-link-card__test">' . esc_html__( 'Test mode. No real money moves.', 'handypay-payments' ) . '</p>';
		}
		?>
		<h1 class="handypay-link-card__title" data-part="name"><?php echo esc_html( $link['name'] ); ?></h1>
		<?php if ( $preview || ! empty( $link['description'] ) ) : ?>
			<div class="handypay-link-card__desc"<?php echo $part( 'description', ! empty( $link['description'] ) ); ?>><?php echo wp_kses_post( self::description( (string) $link['description'] ) ); ?></div>
		<?php endif; ?>

		<?php if ( $preview || ! $custom ) : ?>
			<p class="handypay-link-card__amount"<?php echo $part( 'fixed', ! $custom ); ?>>
				<span class="handypay-link-card__amount-value"><?php echo esc_html( Handypay_UI::money( $amount, $currency ) ); ?></span>
				<span class="handypay-link-card__amount-currency"><?php echo esc_html( $currency ); ?></span>
			</p>
		<?php endif; ?>

		<form class="handypay-link-card__form" method="post" data-handypay-link-form>
			<?php if ( $preview || $custom ) : ?>
				<div class="handypay-link-card__field"<?php echo $part( 'custom', $custom ); ?>>
					<?php if ( $preview || $quick ) : ?>
						<div class="handypay-link-card__quick" role="group" aria-label="<?php esc_attr_e( 'Choose an amount', 'handypay-payments' ); ?>"<?php echo $part( 'quick', (bool) $quick ); ?>>
							<?php foreach ( $quick as $cents ) : ?>
								<button type="button" data-handypay-amount="<?php echo esc_attr( number_format( $cents / 100, 2, '.', '' ) ); ?>" aria-pressed="<?php echo $cents === $amount ? 'true' : 'false'; ?>"><?php echo esc_html( self::short_money( $cents, $currency ) ); ?></button>
							<?php endforeach; ?>
						</div>
					<?php endif; ?>
					<label for="handypay-amount"><?php esc_html_e( 'Amount you want to pay', 'handypay-payments' ); ?></label>
					<span class="handypay-link-card__money">
						<span aria-hidden="true" data-part="symbol"><?php echo esc_html( trim( Handypay_Settings::currency_symbol( $currency ) ) ); ?></span>
						<input type="text" inputmode="decimal" autocomplete="off" id="handypay-amount" name="amount" required placeholder="0.00" value="<?php echo esc_attr( $custom && $amount ? number_format( $amount / 100, 2, '.', '' ) : '' ); ?>" aria-describedby="handypay-amount-help" />
						<span aria-hidden="true" data-part="currency"><?php echo esc_html( $currency ); ?></span>
					</span>
					<small id="handypay-amount-help" data-part="min">
						<?php
						/* translators: %s: smallest amount with currency */
						echo esc_html( sprintf( __( '%s or more', 'handypay-payments' ), Handypay_UI::money( (int) ( $link['min_cents'] ?? 0 ), $currency ) . ' ' . $currency ) );
						?>
					</small>
				</div>
			<?php endif; ?>

			<?php if ( $preview || ! empty( $link['require_email'] ) ) : ?>
				<div class="handypay-link-card__field"<?php echo $part( 'email', ! empty( $link['require_email'] ) ); ?>>
					<label for="handypay-email"><?php esc_html_e( 'Your email', 'handypay-payments' ); ?></label>
					<input type="email" id="handypay-email" name="email" required autocomplete="email" placeholder="you@example.com" />
				</div>
			<?php endif; ?>

			<div class="handypay-pay" data-handypay style="<?php echo esc_attr( $look['style'] ); ?>">
				<button type="submit" class="handypay-button">
					<span class="handypay-button__label"><?php echo esc_html( $look['text'] ); ?></span>
					<span class="handypay-button__spinner" aria-hidden="true"></span>
				</button>
				<div class="handypay-message" role="alert" aria-live="polite"></div>
			</div>
		</form>

		<footer class="handypay-link-card__foot">
			<?php if ( $preview || ! empty( $link['pass_fees'] ) ) : ?>
				<p<?php echo $part( 'fees', ! empty( $link['pass_fees'] ) ); ?>><?php esc_html_e( 'A processing fee is added on the next page. You see the total before you pay.', 'handypay-payments' ); ?></p>
			<?php endif; ?>
			<p><?php esc_html_e( 'You enter your card details on a secure payment page.', 'handypay-payments' ); ?></p>
			<?php
			if ( '' !== $footer ) {
				echo '<p>' . esc_html( $footer ) . '</p>';
			}
			// Attribution is opt-in and off by default (WordPress.org guideline).
			if ( Handypay_Settings::get( 'show_powered_by', 0 ) ) {
				echo '<p>' . esc_html__( 'Secure checkout powered by HandyPay.', 'handypay-payments' ) . '</p>';
			}
			?>
		</footer>
	</main>
	<?php
		// phpcs:enable
		if ( ! $preview ) {
			wp_print_scripts( array( 'handypay-link-page' ) );
		}
		echo "\n</body>\n</html>\n";
	}

	/** Why nobody can pay here, and what the customer can do. */
	private static function closed_page( $status, array $link ) {
		$site = get_bloginfo( 'name' );
		if ( 'missing' === $status ) {
			$title = __( 'This payment page was not found', 'handypay-payments' );
			/* translators: %s: site name */
			$text = sprintf( __( 'Check the link, or ask %s for a new one.', 'handypay-payments' ), $site );
		} elseif ( 'used_up' === $status ) {
			$title = 1 === (int) $link['max_uses'] || empty( $link['reusable'] ) ? __( 'This has already been paid', 'handypay-payments' ) : __( 'No more payments are taken here', 'handypay-payments' );
			/* translators: %s: site name */
			$text = sprintf( __( 'Ask %s if you still need to pay.', 'handypay-payments' ), $site );
		} elseif ( 'expired' === $status ) {
			$title = __( 'This payment page has closed', 'handypay-payments' );
			/* translators: 1: date and time, 2: site name */
			$text = sprintf( __( 'Payments were taken until %1$s. Ask %2$s if you still need to pay.', 'handypay-payments' ), Handypay_UI::when( $link['expires_at'] ), $site );
		} else {
			$title = __( 'Payments are paused here', 'handypay-payments' );
			/* translators: %s: site name */
			$text = sprintf( __( 'Try again later, or ask %s for another way to pay.', 'handypay-payments' ), $site );
		}
		self::page_start( $title, $link );
		?>
		<h1 class="handypay-link-card__title"><?php echo esc_html( $title ); ?></h1>
		<p class="handypay-link-card__desc"><?php echo esc_html( $text ); ?></p>
		<p><a class="handypay-link-card__back" href="<?php echo esc_url( home_url( '/' ) ); ?>">
			<?php
			/* translators: %s: site name */
			echo esc_html( sprintf( __( 'Go to %s', 'handypay-payments' ), $site ) );
			?>
		</a></p>
	</main>
</body>
</html>
		<?php
	}

	/** Text and colours of the pay button: the button's own, or those from Settings. @return array{text:string,style:string} */
	private static function look( array $link ) {
		$own = function ( $key, $default ) use ( $link ) {
			return isset( $link[ $key ] ) && '' !== (string) $link[ $key ] ? $link[ $key ] : Handypay_Settings::get( $key, $default );
		};
		return array(
			'text'  => (string) $own( 'button_text', __( 'Pay now', 'handypay-payments' ) ),
			'style' => sprintf(
				'--handypay-bg:%s;--handypay-text:%s;--handypay-hover-bg:%s;--handypay-radius:%dpx;--handypay-padding-y:%dpx;--handypay-padding-x:%dpx;--handypay-font-size:%dpx;--handypay-font-weight:%d;',
				$own( 'button_bg', '#111' ),
				$own( 'button_text_color', '#fff' ),
				$own( 'button_hover_bg', '#222' ),
				(int) $own( 'button_radius', 10 ),
				(int) Handypay_Settings::get( 'button_padding_y', 14 ),
				(int) Handypay_Settings::get( 'button_padding_x', 24 ),
				(int) Handypay_Settings::get( 'button_font_size', 16 ),
				(int) Handypay_Settings::get( 'button_font_weight', 600 )
			),
		);
	}

	/** Typed line breaks stay line breaks unless the text brings its own markup. */
	private static function description( $text ) {
		return false === strpos( $text, '<' ) ? nl2br( $text ) : $text;
	}

	/** J$500 instead of J$500.00, for small buttons. */
	private static function short_money( $cents, $currency ) {
		return Handypay_Settings::currency_symbol( $currency ) . number_format_i18n( $cents / 100, $cents % 100 ? 2 : 0 );
	}

	// ── AJAX: create checkout session for a specific link ───────────────────

	public function ajax_create_session() {
		if ( ! check_ajax_referer( 'handypay_create_link_session', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'This page has been open for a long time. Reload it and try again.', 'handypay-payments' ) ), 403 );
		}

		if ( ! Handypay_Rate_Limit::allow( 'link' ) ) {
			Handypay_Rate_Limit::refuse();
		}

		$slug = isset( $_POST['slug'] ) ? sanitize_title( wp_unslash( $_POST['slug'] ) ) : '';
		$link = $slug ? Handypay_Links_Db::find_by_slug( $slug ) : null;
		if ( ! $link || ! Handypay_Links_Db::is_payable( $link ) ) {
			wp_send_json_error( array( 'message' => __( 'This payment page is closed. Reload it to see why.', 'handypay-payments' ) ), 410 );
		}

		// Price and currency come from the saved button. Only a button that lets the
		// customer choose reads an amount from the request, and checks it.
		$amount = (int) $link['amount_cents'];
		if ( ! empty( $link['custom_amount'] ) ) {
			$amount = Handypay_Links_Db::customer_amount( $link, isset( $_POST['amount'] ) ? sanitize_text_field( wp_unslash( $_POST['amount'] ) ) : '' );
			if ( is_wp_error( $amount ) ) {
				wp_send_json_error( array( 'message' => $amount->get_error_message(), 'field' => 'amount' ), 400 );
			}
		}

		$client = new Handypay_Api_Client();
		if ( ! $client->is_configured() ) {
			wp_send_json_error( array( 'message' => current_user_can( 'manage_options' ) ? __( 'HandyPay is not configured on this site.', 'handypay-payments' ) : __( 'Payments are temporarily unavailable.', 'handypay-payments' ) ), 500 );
		}

		$email = '';
		if ( ! empty( $link['require_email'] ) ) {
			$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
			if ( ! $email || ! is_email( $email ) ) {
				wp_send_json_error( array( 'message' => __( 'Please enter a valid email.', 'handypay-payments'), 'field' => 'email' ), 400 );
			}
		}

		$fees = ! empty( $link['pass_fees'] );
		$resp = $client->create_payment_session(
			self::return_urls() + array(
				'amount_cents'          => $amount,
				'currency'              => $link['currency'],
				'name'                  => $link['name'],
				'quantity'              => 1,
				'customer_email'        => $email ?: null,
				'pass_fees_to_customer' => $fees,
				'metadata'              => array(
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
			self::refuse( $resp, 'link session for ' . $slug );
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
				'amount_cents'   => $amount,
				'currency'       => $link['currency'],
				'description'    => $link['name'],
				'customer_email' => $email,
				// pass_fees tells the confirmation to expect the price plus HandyPay's fee.
				'metadata'       => array( 'link_slug' => $link['slug'] ) + ( $fees ? array( 'pass_fees' => 1 ) : array() ),
			)
		);

		wp_send_json_success(
			array(
				'session_id'   => $session_id,
				'checkout_url' => $checkout_url,
			)
		);
	}

	/** Answer the customer when HandyPay did not open a checkout. Details that are only for the merchant go to the log, and to a merchant who is trying the button. */
	public static function refuse( WP_Error $error, $what ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( '[HandyPay] ' . $what . ' failed: ' . $error->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
		if ( 'handypay_suspended' === $error->get_error_code() ) {
			wp_send_json_error( array( 'message' => __( 'Payments are temporarily unavailable.', 'handypay-payments') ), 403 );
		}
		$plain = 'amount_too_small' === $error->get_error_code() || current_user_can( 'manage_options' );
		wp_send_json_error( array( 'message' => $plain ? $error->get_error_message() : __( 'The payment page could not be opened. Please wait a moment and try again.', 'handypay-payments' ) ), 502 );
	}

	/** Where HandyPay sends the customer afterwards: the pages picked in Settings, or the home page. */
	public static function return_urls() {
		$url = function ( $setting ) {
			$page = (int) Handypay_Settings::get( $setting, 0 );
			$link = $page > 0 ? get_permalink( $page ) : '';
			return $link ? $link : home_url( '/' );
		};
		$success = $url( 'success_page_id' );
		return array(
			'success_url' => $success . ( false === strpos( $success, '?' ) ? '?' : '&' ) . 'handypay_session={CHECKOUT_SESSION_ID}',
			'cancel_url'  => $url( 'cancel_page_id' ),
		);
	}
}
