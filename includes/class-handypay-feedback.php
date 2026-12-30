<?php
/**
 * Floating "Feedback" button on every HandyPay admin screen — the same widget
 * the merchant portal shows bottom-right. Opens a small panel (issue / idea /
 * other + message + email), and submits to the HandyPay support-feedback API
 * (POST {api_base}/support/feedback), which files a case and returns a case id.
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

	/** The widget lives on HandyPay screens only (not the fullscreen wizard). */
	private static function is_widget_screen( $page ) {
		return 0 === strpos( $page, 'handypay' ) && 'handypay-setup' !== $page;
	}

	private static function current_page() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing context only.
		return isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
	}

	public function assets( $hook ) {
		if ( ! self::is_widget_screen( self::current_page() ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_enqueue_style( 'handypay-feedback', HANDYPAY_PLUGIN_URL . 'assets/css/handypay-feedback.css', array(), HANDYPAY_VERSION );
		wp_enqueue_script( 'handypay-feedback', HANDYPAY_PLUGIN_URL . 'assets/js/handypay-feedback.js', array(), HANDYPAY_VERSION, true );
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
					'sending'     => __( 'Sending…', 'handypay-payments'),
					'send'        => __( 'Send feedback', 'handypay-payments'),
					'tooShort'    => __( 'Please add a little more detail (at least 10 characters).', 'handypay-payments'),
					'rateLimited' => __( 'Too many messages in a row — please wait a minute and try again.', 'handypay-payments'),
					'generic'     => __( 'Could not send right now. Email us instead:', 'handypay-payments'),
				),
			)
		);
	}

	/** The button + panel markup (hidden panel; all behavior in the enqueued JS). */
	public function render_widget() {
		if ( ! self::is_widget_screen( self::current_page() ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$user_email = wp_get_current_user()->user_email;
		?>
		<div class="hpfb-root" id="hpfb-root">
			<button type="button" class="hpfb-trigger" id="hpfb-trigger" aria-expanded="false" aria-controls="hpfb-panel">
				<?php echo Handypay_Icons::svg( 'chat-circle-dots', 18, 'hpfb-trigger__icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed allowlisted SVG map. ?>
				<span class="hpfb-trigger__label"><?php esc_html_e( 'Feedback', 'handypay-payments'); ?></span>
			</button>

			<div class="hpfb-panel" id="hpfb-panel" hidden>
				<div class="hpfb-panel__head">
					<div>
						<h2 class="hpfb-panel__title"><?php esc_html_e( 'Feedback', 'handypay-payments'); ?></h2>
						<p class="hpfb-panel__sub"><?php esc_html_e( 'Spotted a problem or have an idea? It goes straight to the HandyPay team.', 'handypay-payments'); ?></p>
					</div>
					<button type="button" class="hpfb-close" id="hpfb-close" aria-label="<?php esc_attr_e( 'Close', 'handypay-payments'); ?>">&times;</button>
				</div>

				<form class="hpfb-form" id="hpfb-form">
					<label class="hpfb-label" for="hpfb-type"><?php esc_html_e( 'Type', 'handypay-payments'); ?></label>
					<select id="hpfb-type" class="hpfb-input">
						<option value="issue"><?php esc_html_e( 'Something is broken', 'handypay-payments'); ?></option>
						<option value="idea"><?php esc_html_e( 'Idea or improvement', 'handypay-payments'); ?></option>
						<option value="other"><?php esc_html_e( 'Other', 'handypay-payments'); ?></option>
					</select>

					<div class="hpfb-row">
						<label class="hpfb-label" for="hpfb-message"><?php esc_html_e( 'Message', 'handypay-payments'); ?></label>
						<span class="hpfb-count" id="hpfb-count" aria-hidden="true">0/4000</span>
					</div>
					<textarea id="hpfb-message" class="hpfb-input hpfb-textarea" rows="5" minlength="10" maxlength="4000" required placeholder="<?php esc_attr_e( 'What happened, or what would make HandyPay better for you?', 'handypay-payments'); ?>"></textarea>

					<label class="hpfb-label" for="hpfb-email"><?php esc_html_e( 'Reply-to email (optional)', 'handypay-payments'); ?></label>
					<input type="email" id="hpfb-email" class="hpfb-input" maxlength="254" value="<?php echo esc_attr( $user_email ); ?>" />

					<div class="hpfb-hp" aria-hidden="true">
						<label for="hpfb-website">Website</label>
						<input type="text" id="hpfb-website" name="website" tabindex="-1" autocomplete="off" />
					</div>

					<p class="hpfb-error" id="hpfb-error" role="alert" hidden></p>

					<button type="submit" class="hpfb-submit" id="hpfb-submit"><?php esc_html_e( 'Send feedback', 'handypay-payments'); ?></button>
				</form>

				<div class="hpfb-success" id="hpfb-success" hidden>
					<div class="hpfb-success__badge" aria-hidden="true">✓</div>
					<h3 class="hpfb-success__title"><?php esc_html_e( 'Thanks — received!', 'handypay-payments'); ?></h3>
					<p class="hpfb-success__body"><?php esc_html_e( 'We read everything. If we need more detail, we\'ll reply to your email.', 'handypay-payments'); ?></p>
					<p class="hpfb-success__ref" id="hpfb-ref"></p>
					<div class="hpfb-success__actions">
						<button type="button" class="hpfb-again" id="hpfb-again"><?php esc_html_e( 'Send another', 'handypay-payments'); ?></button>
						<button type="button" class="hpfb-done" id="hpfb-done"><?php esc_html_e( 'Done', 'handypay-payments'); ?></button>
					</div>
				</div>
			</div>
		</div>
		<?php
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
