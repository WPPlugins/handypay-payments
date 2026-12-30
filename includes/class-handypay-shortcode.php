<?php
/**
 * [handypay_pay] shortcode + AJAX endpoint that creates a checkout session.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Shortcode {

	const SHORTCODE = 'handypay_pay';
	const AJAX_ACTION = 'handypay_create_session';

	public function __construct() {
		add_shortcode( self::SHORTCODE, array( $this, 'render' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'ajax_create_session' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX_ACTION, array( $this, 'ajax_create_session' ) );
	}

	/**
	 * Render the pay button. Validates attrs, NEVER trusts the amount client-side after this:
	 * the AJAX handler re-reads the original args server-side via a signed payload token.
	 */
	public function render( $atts, $content = null ) {
		$atts = shortcode_atts(
			array(
				'amount'         => '',     // decimal, e.g. "50.00"
				'currency'       => '',     // blank = the default currency from Settings
				'description'    => '',
				'quantity'       => 1,
				'customer_email' => '',
				'button_text'    => '',
				'class'          => '',
				// Use a saved Payment Link instead of amount/currency/description.
				'link'           => '', // slug of a row in wp_handypay_links
				// Appearance overrides (fall back to settings if blank).
				'bg_color'       => '',
				'text_color'     => '',
				'hover_bg'       => '',
				'radius'         => '',
				'padding_y'      => '',
				'padding_x'      => '',
				'font_size'      => '',
				'font_weight'    => '',
				'font'           => '', // font id from Handypay_Fonts (e.g. inter, google:roboto, custom:my-font)
				'size'           => '', // 'sm' | 'md' | 'lg' — fills the others if blank
			),
			$atts,
			self::SHORTCODE
		);

		// link="slug" shows a saved button: its price, currency and look. The AJAX
		// handler reads the saved button again before every payment, so its price and
		// how often it can be paid also hold for a copy of this page kept in a cache.
		$link_row = null;
		if ( '' !== $atts['link'] ) {
			$link_row = Handypay_Links_Db::find_by_slug( sanitize_title( $atts['link'] ) );
			if ( ! $link_row ) {
				if ( current_user_can( 'edit_posts' ) ) {
					return '<div class="handypay-error">' . esc_html( sprintf( /* translators: %s slug */ __( 'HandyPay: payment button "%s" not found.', 'handypay-payments'), $atts['link'] ) ) . '</div>';
				}
				return '';
			}
			if ( ! Handypay_Links_Db::is_payable( $link_row ) ) {
				return '<div class="handypay-error">' . esc_html__( 'This payment is not available right now.', 'handypay-payments') . '</div>';
			}
			// Hydrate fields the shortcode would otherwise need.
			$atts['amount']      = number_format( ( (int) $link_row['amount_cents'] ) / 100, 2, '.', '' );
			$atts['currency']    = $link_row['currency'];
			$atts['description'] = $atts['description'] !== '' ? $atts['description'] : (string) ( $link_row['name'] ?? '' );
			$atts['button_text'] = $atts['button_text'] !== '' ? $atts['button_text'] : (string) ( $link_row['button_text'] ?? '' );
			// Appearance overrides from the link only fill when the shortcode hasn't set them.
			$atts['bg_color']    = $atts['bg_color']    !== '' ? $atts['bg_color']    : (string) ( $link_row['button_bg']         ?? '' );
			$atts['text_color']  = $atts['text_color']  !== '' ? $atts['text_color']  : (string) ( $link_row['button_text_color'] ?? '' );
			$atts['hover_bg']    = $atts['hover_bg']    !== '' ? $atts['hover_bg']    : (string) ( $link_row['button_hover_bg']   ?? '' );
			if ( '' === $atts['radius'] && isset( $link_row['button_radius'] ) && '' !== $link_row['button_radius'] ) {
				$atts['radius'] = (string) $link_row['button_radius'];
			}
		}

		// Where the customer chooses the amount, the button opens its payment page.
		$to_page = $link_row && ! empty( $link_row['custom_amount'] );
		$unnamed = '' === trim( (string) $atts['currency'] );
		if ( $unnamed ) {
			$atts['currency'] = Handypay_Settings::default_currency();
		}

		$amount_cents = self::to_cents( $atts['amount'], $atts['currency'] );
		if ( $amount_cents <= 0 && ! $to_page ) {
			if ( current_user_can( 'edit_posts' ) ) {
				return '<div class="handypay-error">' . esc_html__( 'HandyPay: invalid or missing amount.', 'handypay-payments') . '</div>';
			}
			return '';
		}

		if ( $unnamed && ! is_admin() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) { // not for previews in the editor
			Handypay_Settings::keep_currency( $atts['currency'] );
		}

		// Build a signed payload so the AJAX handler can trust the amount/currency/etc
		// without re-deriving them or letting the client tamper with them.
		$payload = array(
			'amount_cents'   => $amount_cents,
			'currency'       => strtoupper( sanitize_text_field( $atts['currency'] ) ),
			'description'    => sanitize_text_field( $atts['description'] ),
			'quantity'       => max( 1, (int) $atts['quantity'] ),
			'customer_email' => sanitize_email( $atts['customer_email'] ),
		) + ( $link_row ? array( 'link_id' => (int) $link_row['id'] ) : array() );
		$token = $to_page ? '' : self::sign_payload( $payload );

		$button_text = $atts['button_text'] !== ''
			? $atts['button_text']
			: Handypay_Settings::get( 'button_text', __( 'Pay with HandyPay', 'handypay-payments') );

		// If size="sm|md|lg" is set, that preset fills any unset numeric attrs.
		$preset = array();
		if ( isset( $atts['size'] ) && '' !== $atts['size'] ) {
			$presets = Handypay_Settings::size_presets();
			if ( isset( $presets[ $atts['size'] ] ) ) {
				$preset = $presets[ $atts['size'] ];
			}
		}

		// Resolve appearance: shortcode attr → preset → setting → built-in default.
		$bg       = Handypay_Settings::sanitize_color( $atts['bg_color'], '' )
			?: Handypay_Settings::get( 'button_bg', '#111111' );
		$txt      = Handypay_Settings::sanitize_color( $atts['text_color'], '' )
			?: Handypay_Settings::get( 'button_text_color', '#ffffff' );
		$hover_bg = Handypay_Settings::sanitize_color( $atts['hover_bg'], '' )
			?: Handypay_Settings::get( 'button_hover_bg', '#222222' );

		$num = function ( $attr_val, $preset_key, $setting_key, $default, $min, $max ) use ( $atts, $preset ) {
			if ( '' !== $attr_val && is_numeric( $attr_val ) ) {
				return max( $min, min( $max, (int) $attr_val ) );
			}
			if ( isset( $preset[ $preset_key ] ) ) {
				return (int) $preset[ $preset_key ];
			}
			return (int) Handypay_Settings::get( $setting_key, $default );
		};

		$radius      = $num( $atts['radius'],      'radius',    'button_radius',      10,  0, 40 );
		$padding_y   = $num( $atts['padding_y'],   'padding_y', 'button_padding_y',   12,  0, 40 );
		$padding_x   = $num( $atts['padding_x'],   'padding_x', 'button_padding_x',   20,  0, 80 );
		$font_size   = $num( $atts['font_size'],   'font_size', 'button_font_size',   15, 10, 28 );
		$font_weight = $atts['font_weight'] !== '' && is_numeric( $atts['font_weight'] )
			? max( 400, min( 800, (int) $atts['font_weight'] ) )
			: (int) Handypay_Settings::get( 'button_font_weight', 600 );

		// Font: shortcode attr → setting → bundled Inter.
		$font_id  = $atts['font'] !== '' ? sanitize_text_field( $atts['font'] ) : (string) Handypay_Settings::get( 'button_font_family', 'inter' );
		$font     = Handypay_Fonts::resolve( $font_id );

		// Enqueue the chosen font's stylesheet (Google) if any.
		if ( ! empty( $font['stylesheet'] ) ) {
			$handle = 'handypay-font-' . md5( $font['stylesheet'] );
			if ( ! wp_style_is( $handle, 'registered' ) ) {
				wp_register_style( $handle, $font['stylesheet'], array(), HANDYPAY_VERSION );
			}
			wp_enqueue_style( $handle );
		}

		// Emit @font-face for custom uploaded fonts (once per page).
		if ( ! empty( $font['css_inline'] ) ) {
			static $inline_emitted = array();
			$key = md5( $font['css_inline'] );
			if ( ! isset( $inline_emitted[ $key ] ) ) {
				wp_register_style( 'handypay-inline-fonts', false, array(), HANDYPAY_VERSION );
				wp_enqueue_style( 'handypay-inline-fonts' );
				wp_add_inline_style( 'handypay-inline-fonts', $font['css_inline'] );
				$inline_emitted[ $key ] = true;
			}
		}

		$style = sprintf(
			'--handypay-bg:%s;--handypay-text:%s;--handypay-hover-bg:%s;--handypay-radius:%dpx;--handypay-padding-y:%dpx;--handypay-padding-x:%dpx;--handypay-font-size:%dpx;--handypay-font-weight:%d;--handypay-font-family:%s;',
			esc_attr( $bg ),
			esc_attr( $txt ),
			esc_attr( $hover_bg ),
			(int) $radius,
			(int) $padding_y,
			(int) $padding_x,
			(int) $font_size,
			(int) $font_weight,
			esc_attr( $font['family'] )
		);

		wp_enqueue_script( 'handypay' );
		wp_enqueue_style( 'handypay' );

		// sanitize_html_class() collapses "a b" to "ab" — sanitize per class instead.
		$extra   = implode( ' ', array_filter( array_map( 'sanitize_html_class', preg_split( '/\s+/', (string) $atts['class'] ) ) ) );
		$classes = trim( 'handypay-button ' . $extra );

		ob_start();
		?>
		<div class="handypay-pay" data-handypay style="<?php echo esc_attr( $style ); ?>">
			<?php if ( $to_page ) : ?>
			<a class="<?php echo esc_attr( $classes ); ?>" style="color:var(--handypay-text,#fff);text-decoration:none" href="<?php echo esc_url( Handypay_Admin_Links::public_url( $link_row['slug'] ) ); ?>"><span class="handypay-button__label"><?php echo esc_html( $button_text ); ?></span></a>
			<?php else : ?>
			<button
				type="button"
				class="<?php echo esc_attr( $classes ); ?>"
				data-handypay-token="<?php echo esc_attr( $token ); ?>"
				data-handypay-amount="<?php echo esc_attr( $payload['amount_cents'] ); ?>"
				data-handypay-currency="<?php echo esc_attr( $payload['currency'] ); ?>"
			>
				<span class="handypay-button__label"><?php echo esc_html( $button_text ); ?></span>
				<span class="handypay-button__spinner" aria-hidden="true"></span>
			</button>
			<?php endif; ?>
			<div class="handypay-message" role="alert" aria-live="polite"></div>
		</div>
		<?php
		return ob_get_clean();
	}

	// ── AJAX ────────────────────────────────────────────────────────────────

	public function ajax_create_session() {
		check_ajax_referer( 'handypay_create_session', 'nonce' );

		if ( ! Handypay_Rate_Limit::allow( 'session' ) ) {
			Handypay_Rate_Limit::refuse();
		}

		$token = isset( $_POST['token'] ) ? wp_unslash( $_POST['token'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$payload = self::verify_payload( $token );
		if ( ! $payload ) {
			wp_send_json_error( array( 'message' => __( 'Invalid request.', 'handypay-payments') ), 400 );
		}

		// A saved button may have been changed, switched off or used up since this
		// page was made.
		$link = empty( $payload['link_id'] ) ? null : Handypay_Links_Db::find( (int) $payload['link_id'] );
		if ( ! empty( $payload['link_id'] ) ) {
			if ( ! $link || ! Handypay_Links_Db::is_payable( $link ) ) {
				wp_send_json_error( array( 'message' => __( 'This payment is not available right now.', 'handypay-payments') ), 410 );
			}
			if ( ! empty( $link['custom_amount'] ) ) {
				wp_send_json_success( array( 'checkout_url' => Handypay_Admin_Links::public_url( $link['slug'] ) ) );
			}
			$payload['amount_cents'] = (int) $link['amount_cents'];
			$payload['currency']     = $link['currency'];
		}
		$fees = $link && ! empty( $link['pass_fees'] );

		$client = new Handypay_Api_Client();
		if ( ! $client->is_configured() ) {
			wp_send_json_error( array( 'message' => current_user_can( 'manage_options' ) ? __( 'HandyPay is not configured. Add an API key in HandyPay → Settings.', 'handypay-payments' ) : __( 'Payments are temporarily unavailable.', 'handypay-payments' ) ), 500 );
		}

		$resp = $client->create_payment_session(
			Handypay_Link_Page::return_urls() + array(
				'amount_cents'          => $payload['amount_cents'],
				'currency'              => $payload['currency'],
				'name'                  => $payload['description'] !== '' ? $payload['description'] : __( 'Payment', 'handypay-payments'),
				'quantity'              => $payload['quantity'],
				'customer_email'        => $payload['customer_email'] ?: null,
				'pass_fees_to_customer' => $fees,
				'metadata'              => array(
					'source'         => 'wp-handypay',
					'order_type'     => 'pay_button',
					'wp_home'        => home_url( '/' ),
					'site_url'       => home_url( '/' ),
					'plugin'         => 'handypay-payments',
					'plugin_version' => HANDYPAY_VERSION,
					'customer_email' => $payload['customer_email'] ?: '',
				) + ( $link ? array( 'wp_link_slug' => $link['slug'], 'wp_link_id' => (string) $link['id'] ) : array() ),
			)
		);

		if ( is_wp_error( $resp ) ) {
			Handypay_Link_Page::refuse( $resp, 'create_payment_session' );
		}

		$session_id   = (string) ( $resp['id'] ?? '' );
		$checkout_url = (string) ( $resp['url'] ?? $resp['checkout_url'] ?? '' );

		if ( ! $session_id || ! $checkout_url ) {
			// SECURITY: don't dump the full response — it may contain keys/PII
			// in some error shapes. Log only the shape (top-level keys).
			$shape = is_array( $resp ) ? array_keys( $resp ) : array( gettype( $resp ) );
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( '[HandyPay] unexpected response keys: ' . implode( ',', array_map( 'strval', $shape ) ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
			wp_send_json_error( array( 'message' => __( 'Checkout could not start. Please try again.', 'handypay-payments') ), 502 );
		}

		Handypay_Db::insert_pending(
			array(
				'session_id'     => $session_id,
				'link_id'        => $link ? (int) $link['id'] : null,
				// The whole charge, so the confirmation (and a refund) matches this row.
				'amount_cents'   => $payload['amount_cents'] * $payload['quantity'],
				'currency'       => $payload['currency'],
				'description'    => $payload['description'],
				'customer_email' => $payload['customer_email'],
				// pass_fees tells the confirmation to expect the price plus HandyPay's fee.
				'metadata'       => array( 'quantity' => $payload['quantity'] ) + ( $link ? array( 'link_slug' => $link['slug'] ) : array() ) + ( $fees ? array( 'pass_fees' => 1 ) : array() ),
			)
		);

		wp_send_json_success(
			array(
				'session_id'   => $session_id,
				'checkout_url' => $checkout_url,
			)
		);
	}

	// ── Helpers ─────────────────────────────────────────────────────────────

	/** Convert a decimal amount string to integer minor units (cents). */
	public static function to_cents( $amount, $currency = 'USD' ) {
		if ( '' === $amount || null === $amount ) {
			return 0;
		}
		// Strip everything except digits, dot, minus.
		$normalized = preg_replace( '/[^0-9\.\-]/', '', (string) $amount );
		if ( '' === $normalized || ! is_numeric( $normalized ) ) {
			return 0;
		}
		// Most currencies are 2-decimal. Zero-decimal currencies (JPY, KRW etc) are
		// rare on HandyPay v1 so we keep this simple — extend here if needed.
		return (int) round( ( (float) $normalized ) * 100 );
	}

	/** Server-signed payload TTL. Long enough to survive page caches, short
	 *  enough that a scraped token can't be replayed forever. */
	const TOKEN_TTL_SECONDS = 1800; // 30 min

	/**
	 * Domain-separation prefix for the button-token HMAC, so the signature can
	 * never collide with anything else derived from wp_salt('auth').
	 */
	const TOKEN_HMAC_CONTEXT = 'handypay/paybtn/v1|';

	private static function sign_payload( array $payload ) {
		// Stamp the payload at sign time. verify_payload() rejects stale tokens.
		$payload['iat'] = time();
		$payload['exp'] = time() + self::TOKEN_TTL_SECONDS;
		$json = wp_json_encode( $payload );
		$sig  = hash_hmac( 'sha256', self::TOKEN_HMAC_CONTEXT . $json, wp_salt( 'auth' ) );
		return rtrim( strtr( base64_encode( $json ), '+/', '-_' ), '=' ) . '.' . $sig;
	}

	private static function verify_payload( $token ) {
		if ( ! is_string( $token ) || strpos( $token, '.' ) === false ) {
			return null;
		}
		list( $b64, $sig ) = explode( '.', $token, 2 );
		$json = base64_decode( strtr( $b64, '-_', '+/' ), true );
		if ( false === $json ) {
			return null;
		}
		$expected = hash_hmac( 'sha256', self::TOKEN_HMAC_CONTEXT . $json, wp_salt( 'auth' ) );
		if ( ! hash_equals( $expected, (string) $sig ) ) {
			return null;
		}
		$payload = json_decode( $json, true );
		if ( ! is_array( $payload ) ) {
			return null;
		}
		if ( isset( $payload['exp'] ) && (int) $payload['exp'] < time() ) {
			return null; // expired
		}
		return $payload;
	}
}
