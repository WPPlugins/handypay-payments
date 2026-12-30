<?php
/**
 * "Feedback" button on every HandyPay admin screen, bottom right as in the
 * merchant portal. It opens a small panel (kind, message, email) and submits
 * to the HandyPay support-feedback API (POST {api_base}/support/feedback),
 * which files a case and returns a case id.
 *
 * The browser talks only to admin-ajax; this class relays the payload
 * server-side, so no CORS and nothing new is exposed publicly. The endpoint is
 * HandyPay's public feedback intake — rate-limited and honeypotted on both ends.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Feedback {

	const AJAX_ACTION = 'handypay_feedback';

	public function __construct() {
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_footer', array( $this, 'render_widget' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'handle_submit' ) );
	}

	/** Fallback contact shown when the API can't be reached. */
	public static function support_email() {
		return apply_filters( 'handypay_feedback_email', 'support@tryhandypay.com' );
	}

	/** On screens inside the HandyPay frame, but not during the setup steps. */
	private static function is_widget_screen() {
		return Handypay_App_Shell::is_app_screen() && Handypay_Setup_Wizard::MENU_SLUG !== Handypay_App_Shell::current_page();
	}

	public function assets() {
		if ( ! self::is_widget_screen() ) {
			return;
		}
		wp_enqueue_style( 'handypay-feedback', HANDYPAY_PLUGIN_URL . 'assets/css/handypay-feedback.css', array( 'handypay-ui' ), HANDYPAY_VERSION );
		wp_enqueue_script( 'handypay-feedback', HANDYPAY_PLUGIN_URL . 'assets/js/handypay-feedback.js', array( 'handypay-ui' ), HANDYPAY_VERSION, true );
		wp_localize_script(
			'handypay-feedback',
			'HandypayFeedback',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( self::AJAX_ACTION ),
				'action'   => self::AJAX_ACTION,
				// Deep links (e.g. from the WooCommerce settings) can pop the panel open.
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
				'autoOpen' => ! empty( $_GET['hp_feedback'] ) ? '1' : '', // sent to the browser as text, where '0' would count as yes
				'mailto'   => self::support_email(),
				'i18n'     => array(
					'tooShort'    => __( 'Please add a little more detail (at least 10 characters).', 'handypay-payments'),
					'rateLimited' => __( 'That is a lot of messages at once. Please wait a minute and try again.', 'handypay-payments' ),
					'generic'     => __( 'Your message was not sent. Try again, or write to us:', 'handypay-payments' ),
				),
			)
		);
	}

	/** The button and its panel, a native <dialog>; handypay-ui.js opens and closes it. */
	public function render_widget() {
		if ( ! self::is_widget_screen() ) {
			return;
		}
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Handypay_UI returns escaped markup.
		?>
		<div class="hpfb hpu-noprint">
			<?php echo Handypay_UI::button( __( 'Feedback', 'handypay-payments' ), array( 'icon' => 'message', 'id' => 'hpfb-trigger', 'data-hpu-open' => 'hpfb-panel', 'aria-haspopup' => 'dialog', 'aria-label' => __( 'Feedback', 'handypay-payments' ) ) ); ?>
		</div>
		<dialog class="hpu-dialog hpfb-panel" id="hpfb-panel" aria-labelledby="hpfb-title">
			<form class="hpu-dialog__body" id="hpfb-form">
				<div class="hpfb-head"><h2 id="hpfb-title"><?php esc_html_e( 'Feedback', 'handypay-payments' ); ?></h2><?php echo Handypay_UI::button( __( 'Close', 'handypay-payments' ), array( 'size' => 'icon', 'icon' => 'x', 'variant' => 'ghost', 'data-hpu-close' => true ) ); ?></div>
				<p class="hpu-muted"><?php esc_html_e( 'Found a problem, or have an idea? This goes straight to the HandyPay team.', 'handypay-payments' ); ?></p>
				<?php
				echo Handypay_UI::field( 'hpfb-type', __( 'What is it about?', 'handypay-payments' ), Handypay_UI::select( array( 'id' => 'hpfb-type' ), array( 'issue' => __( 'Something is broken', 'handypay-payments' ), 'idea' => __( 'Idea or improvement', 'handypay-payments' ), 'other' => __( 'Something else', 'handypay-payments' ) ), 'issue' ) )
					. Handypay_UI::field(
						'hpfb-message',
						__( 'Message', 'handypay-payments' ),
						'<textarea class="hpu-input" id="hpfb-message" rows="5" minlength="10" maxlength="4000" required autofocus aria-describedby="hpfb-error hpfb-message-help"></textarea><p class="hpu-error" id="hpfb-error" role="alert" hidden></p>',
						__( 'Tell us which screen it is about, and what you expected.', 'handypay-payments' )
					)
					. Handypay_UI::field( 'hpfb-email', __( 'Your email (optional)', 'handypay-payments' ), Handypay_UI::input( array( 'id' => 'hpfb-email', 'type' => 'email', 'maxlength' => 254, 'value' => wp_get_current_user()->user_email, 'aria-describedby' => 'hpfb-email-help' ) ), __( 'So that we can answer you.', 'handypay-payments' ) );
				?>
				<div class="hpfb-hp" aria-hidden="true"><label for="hpfb-website">Website</label><input type="text" id="hpfb-website" name="website" tabindex="-1" autocomplete="off"></div>
				<div class="hpu-dialog__foot"><?php echo Handypay_UI::button( __( 'Cancel', 'handypay-payments' ), array( 'data-hpu-close' => true ) ) . Handypay_UI::button( __( 'Send', 'handypay-payments' ), array( 'type' => 'submit', 'variant' => 'primary', 'id' => 'hpfb-submit' ) ); ?></div>
			</form>
			<div class="hpu-dialog__body" id="hpfb-success" tabindex="-1" hidden>
				<h2><?php esc_html_e( 'Thank you, we got it', 'handypay-payments' ); ?></h2>
				<p class="hpu-muted"><?php esc_html_e( 'We read everything. If we need to know more, we write to your email address.', 'handypay-payments' ); ?></p>
				<p class="hpu-small hpu-muted" id="hpfb-case" hidden><?php esc_html_e( 'Your reference:', 'handypay-payments' ); ?> <code class="hpu-mono" id="hpfb-ref"></code></p>
				<div class="hpu-dialog__foot"><?php echo Handypay_UI::button( __( 'Send another', 'handypay-payments' ), array( 'id' => 'hpfb-again' ) ) . Handypay_UI::button( __( 'Done', 'handypay-payments' ), array( 'variant' => 'primary', 'data-hpu-close' => true ) ); ?></div>
			</div>
		</dialog>
		<?php
		// phpcs:enable
	}

	/** admin-ajax relay → POST {api_base}/support/feedback. */
	public function handle_submit() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'handypay-payments') ), 403 );
		}
		check_ajax_referer( self::AJAX_ACTION, 'nonce' );

		if ( ! Handypay_Rate_Limit::allow( 'feedback', 2, 10 ) ) {
			wp_send_json_error( array( 'code' => 'rate_limited' ), 429 );
		}

		// Honeypot filled = bot. Mirror the backend: swallow silently as success.
		if ( ! empty( $_POST['website'] ) ) {
			wp_send_json_success( array( 'caseId' => '' ) );
		}

		$allowed = array( 'issue', 'idea', 'other' );
		$type    = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : 'other';
		$type    = in_array( $type, $allowed, true ) ? $type : 'other';

		$message = isset( $_POST['message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['message'] ) ) : '';
		$message = function_exists( 'mb_substr' ) ? mb_substr( $message, 0, 4000 ) : substr( $message, 0, 4000 );
		if ( strlen( trim( $message ) ) < 10 ) {
			wp_send_json_error( array( 'message' => __( 'Please add a little more detail (at least 10 characters).', 'handypay-payments') ), 400 );
		}

		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		if ( ! is_email( $email ) ) {
			$email = '';
		}

		$screen   = isset( $_POST['screen'] ) ? sanitize_key( wp_unslash( $_POST['screen'] ) ) : '';
		$viewport = isset( $_POST['viewport'] ) ? preg_replace( '/[^0-9x]/', '', (string) wp_unslash( $_POST['viewport'] ) ) : '';
		$locale   = isset( $_POST['locale'] ) ? sanitize_text_field( wp_unslash( $_POST['locale'] ) ) : get_locale();

		// Client-minted idempotency key: a network retry of the same attempt
		// files one case, not two. Constrained to UUID-ish characters.
		$idem = isset( $_POST['idem'] ) ? preg_replace( '/[^A-Za-z0-9\-]/', '', (string) wp_unslash( $_POST['idem'] ) ) : '';
		if ( '' === $idem || strlen( $idem ) > 64 ) {
			$idem = wp_generate_uuid4();
		}

		$host    = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$payload = array(
			'type'    => $type,
			'message' => $message,
			'email'   => $email,
			// Identifies the merchant site + screen in the case (schema max 500).
			'page'    => substr( $host . '/wp-admin/' . ( $screen ? $screen : 'handypay' ), 0, 500 ),
			'website' => '',
			'context' => array(
				'timestamp'     => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'appVersion'    => substr( 'wp-plugin/' . HANDYPAY_VERSION, 0, 50 ),
				'userAgent'     => substr( isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : 'wp-admin', 0, 1000 ),
				'viewport'      => substr( $viewport, 0, 50 ),
				'locale'        => substr( $locale, 0, 50 ),
				'authenticated' => true,
			),
		);

		$base = rtrim( (string) Handypay_Settings::get( 'api_base', HANDYPAY_API_BASE_DEFAULT ), '/' );
		$resp = wp_remote_post(
			$base . '/support/feedback',
			array(
				'timeout' => 15,
				'headers' => array(
					'Content-Type'    => 'application/json',
					'Idempotency-Key' => $idem,
					'User-Agent'      => 'HandyPay-WP/' . HANDYPAY_VERSION . '; ' . home_url( '/' ),
				),
				'body'    => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $resp ) ) {
			wp_send_json_error( array( 'message' => __( 'Could not reach HandyPay.', 'handypay-payments') ), 502 );
		}

		$code = (int) wp_remote_retrieve_response_code( $resp );
		$body = json_decode( wp_remote_retrieve_body( $resp ), true );

		if ( 429 === $code ) {
			wp_send_json_error( array( 'code' => 'rate_limited' ), 429 );
		}
		if ( $code >= 200 && $code < 300 && is_array( $body ) && ! empty( $body['success'] ) ) {
			$case_id = isset( $body['data']['caseId'] ) ? (string) $body['data']['caseId'] : '';
			wp_send_json_success( array( 'caseId' => $case_id ) );
		}

		$detail = is_array( $body ) && ! empty( $body['message'] ) ? (string) $body['message'] : '';
		wp_send_json_error( array( 'message' => $detail ? $detail : __( 'Could not send right now.', 'handypay-payments') ), 502 );
	}
}
