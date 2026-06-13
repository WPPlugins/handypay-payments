<?php
/**
 * Admin → HandyPay → Disputes: list chargebacks and submit evidence to contest
 * them. The heavy lifting (Stripe dispute + evidence APIs) lives in the HandyPay
 * backend; this screen talks to it through Handypay_Api_Client. When the backend
 * endpoints aren't available yet, the page degrades to a friendly explainer.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Admin_Disputes {

	const MENU_SLUG = 'handypay-disputes';

	/** Stripe evidence fields we expose as plain-text inputs. label => is_textarea. */
	private static function evidence_fields() {
		return array(
			'product_description'      => array( __( 'Product or service description', 'handypay-payments'), true ),
			'customer_name'            => array( __( 'Customer name', 'handypay-payments'), false ),
			'customer_email_address'   => array( __( 'Customer email', 'handypay-payments'), false ),
			'billing_address'          => array( __( 'Billing address', 'handypay-payments'), false ),
			'customer_communication'   => array( __( 'Customer communication (paste emails/texts)', 'handypay-payments'), true ),
			'shipping_carrier'         => array( __( 'Shipping carrier', 'handypay-payments'), false ),
			'shipping_tracking_number' => array( __( 'Tracking number', 'handypay-payments'), false ),
			'shipping_address'         => array( __( 'Shipping address', 'handypay-payments'), false ),
			'refund_policy_disclosure' => array( __( 'Refund policy disclosure', 'handypay-payments'), true ),
			'uncategorized_text'       => array( __( 'Anything else (additional notes)', 'handypay-payments'), true ),
		);
	}

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 21 );
		add_action( 'admin_post_handypay_dispute_evidence', array( $this, 'handle_evidence' ) );
	}

	/** Hidden submenu — reached from the Payments header link. */
	public function register_menu() {
		$hook = add_submenu_page(
			'', // no parent → not shown in the WP menu (the app-shell has its own nav).
			__( 'Disputes', 'handypay-payments'),
			__( 'Disputes', 'handypay-payments'),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_page' )
		);
		// Hidden pages leave WP's $title global unset → strip_tags(null) deprecation
		// in admin-header.php on PHP 8.1+. Set it before the header renders.
		if ( $hook ) {
			add_action(
				"load-{$hook}",
				static function () {
					$GLOBALS['title'] = __( 'Disputes', 'handypay-payments' );
				}
			);
		}
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification
		$id = isset( $_GET['dispute'] ) ? sanitize_text_field( wp_unslash( $_GET['dispute'] ) ) : '';
		if ( $id ) {
			$this->render_detail( $id );
			return;
		}
		$this->render_list();
	}

	private function render_list() {
		$client     = new Handypay_Api_Client();
		$configured = $client->is_configured();
		$disputes   = array();
		$error      = '';
		if ( $configured ) {
			$resp = $client->list_disputes();
			if ( is_wp_error( $resp ) ) {
				$error = $resp->get_error_message();
			} elseif ( is_array( $resp ) ) {
				$disputes = isset( $resp['data'] ) && is_array( $resp['data'] ) ? $resp['data'] : $resp;
			}
		}
		?>
		<div class="wrap hp-page-wrap">
			<header class="hp-page-head">
				<h1 class="hp-page-head__title"><?php esc_html_e( 'Disputes', 'handypay-payments'); ?></h1>
				<div class="hp-page-head__actions">
					<a class="hp-link" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Handypay_Admin_Payments::MENU_SLUG ) ); ?>">&larr; <?php esc_html_e( 'Payments', 'handypay-payments'); ?></a>
				</div>
			</header>

			<?php $this->maybe_notice(); ?>

			<?php if ( ! $configured ) : ?>
				<div class="hp-tablecard"><div class="hp-empty-state">
					<span class="hp-empty-state__icon"><?php Handypay_Icons::e( 'warning-circle', 24 ); ?></span>
					<span class="hp-empty-state__title"><?php esc_html_e( 'Connect HandyPay first', 'handypay-payments'); ?></span>
					<span class="hp-empty-state__hint"><?php esc_html_e( 'Add your API key in Settings to see disputes and respond with evidence.', 'handypay-payments'); ?></span>
					<a class="hp-btn hp-btn--primary" style="margin-top:12px" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Handypay_Settings::MENU_SLUG ) ); ?>"><?php esc_html_e( 'Finish setup', 'handypay-payments'); ?></a>
				</div></div>
			<?php elseif ( $error ) : ?>
				<div class="hp-tablecard"><div class="hp-empty-state">
					<span class="hp-empty-state__icon"><?php Handypay_Icons::e( 'warning-circle', 24 ); ?></span>
					<span class="hp-empty-state__title"><?php esc_html_e( 'Disputes aren’t available yet', 'handypay-payments'); ?></span>
					<span class="hp-empty-state__hint"><?php echo esc_html( $error ); ?></span>
				</div></div>
			<?php elseif ( empty( $disputes ) ) : ?>
				<div class="hp-tablecard"><div class="hp-empty-state">
					<span class="hp-empty-state__icon"><?php Handypay_Icons::e( 'receipt', 24 ); ?></span>
					<span class="hp-empty-state__title"><?php esc_html_e( 'No disputes', 'handypay-payments'); ?></span>
					<span class="hp-empty-state__hint"><?php esc_html_e( 'Chargebacks raised by a customer’s bank will show up here, with the deadline to respond.', 'handypay-payments'); ?></span>
				</div></div>
			<?php else : ?>
				<div class="hp-tablecard">
					<table class="hp-table">
						<thead><tr>
							<th><?php esc_html_e( 'Amount', 'handypay-payments'); ?></th>
							<th><?php esc_html_e( 'Reason', 'handypay-payments'); ?></th>
							<th><?php esc_html_e( 'Status', 'handypay-payments'); ?></th>
							<th><?php esc_html_e( 'Respond by', 'handypay-payments'); ?></th>
							<th></th>
						</tr></thead>
						<tbody>
						<?php foreach ( $disputes as $d ) : ?>
							<?php
							$status = (string) ( $d['status'] ?? 'needs_response' );
							$amount = isset( $d['amount_cents'] ) ? (int) $d['amount_cents'] : (int) ( $d['amount'] ?? 0 );
							$due    = ! empty( $d['evidence_due_by'] ) ? (int) $d['evidence_due_by'] : 0;
							$did    = (string) ( $d['id'] ?? '' );
							?>
							<tr>
								<td class="hp-table__amount"><?php echo esc_html( self::money( $amount, $d['currency'] ?? 'USD' ) ); ?></td>
								<td><?php echo esc_html( ucwords( str_replace( '_', ' ', (string) ( $d['reason'] ?? '—' ) ) ) ); ?></td>
								<td><span class="handypay-status handypay-status--disputed"><?php echo esc_html( str_replace( '_', ' ', $status ) ); ?></span></td>
								<td><?php echo $due ? esc_html( date_i18n( get_option( 'date_format' ), $due ) ) : '—'; ?></td>
								<td class="hp-table__actions"><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&dispute=' . rawurlencode( $did ) ) ); ?>"><?php esc_html_e( 'Respond', 'handypay-payments'); ?></a></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	private function render_detail( $id ) {
		$client = new Handypay_Api_Client();
		$resp   = $client->is_configured() ? $client->get_dispute( $id ) : new WP_Error( 'handypay_not_configured', __( 'Connect HandyPay first.', 'handypay-payments') );

		?>
		<div class="wrap hp-page-wrap">
			<header class="hp-page-head">
				<h1 class="hp-page-head__title"><?php esc_html_e( 'Respond to dispute', 'handypay-payments'); ?></h1>
				<div class="hp-page-head__actions">
					<a class="hp-link" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG ) ); ?>">&larr; <?php esc_html_e( 'All disputes', 'handypay-payments'); ?></a>
				</div>
			</header>

			<?php $this->maybe_notice(); ?>

			<?php if ( is_wp_error( $resp ) ) : ?>
				<div class="hp-tablecard"><div class="hp-empty-state">
					<span class="hp-empty-state__icon"><?php Handypay_Icons::e( 'warning-circle', 24 ); ?></span>
					<span class="hp-empty-state__title"><?php esc_html_e( 'Couldn’t load this dispute', 'handypay-payments'); ?></span>
					<span class="hp-empty-state__hint"><?php echo esc_html( $resp->get_error_message() ); ?></span>
				</div></div>
			<?php else : ?>
				<?php
				$dispute  = is_array( $resp ) ? $resp : array();
				$amount   = isset( $dispute['amount_cents'] ) ? (int) $dispute['amount_cents'] : (int) ( $dispute['amount'] ?? 0 );
				$due      = ! empty( $dispute['evidence_due_by'] ) ? (int) $dispute['evidence_due_by'] : 0;
				$evidence = isset( $dispute['evidence'] ) && is_array( $dispute['evidence'] ) ? $dispute['evidence'] : array();
				$reason   = ucwords( str_replace( '_', ' ', (string) ( $dispute['reason'] ?? '' ) ) );
				?>
				<section class="handypay-card hp-dispute-summary">
					<div class="hp-dispute-summary__grid">
						<div><span class="hp-dispute-summary__label"><?php esc_html_e( 'Amount', 'handypay-payments'); ?></span><strong><?php echo esc_html( self::money( $amount, $dispute['currency'] ?? 'USD' ) ); ?></strong></div>
						<div><span class="hp-dispute-summary__label"><?php esc_html_e( 'Reason', 'handypay-payments'); ?></span><strong><?php echo esc_html( $reason ?: '—' ); ?></strong></div>
						<div><span class="hp-dispute-summary__label"><?php esc_html_e( 'Status', 'handypay-payments'); ?></span><span class="handypay-status handypay-status--disputed"><?php echo esc_html( str_replace( '_', ' ', (string) ( $dispute['status'] ?? 'needs_response' ) ) ); ?></span></div>
						<div><span class="hp-dispute-summary__label"><?php esc_html_e( 'Respond by', 'handypay-payments'); ?></span><strong><?php echo $due ? esc_html( date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $due ) ) : '—'; ?></strong></div>
					</div>
				</section>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="handypay-card hp-evidence-form">
					<?php wp_nonce_field( 'handypay_dispute_evidence_' . $id ); ?>
					<input type="hidden" name="action" value="handypay_dispute_evidence" />
					<input type="hidden" name="dispute" value="<?php echo esc_attr( $id ); ?>" />
					<h2 class="hp-evidence-form__title"><?php esc_html_e( 'Evidence', 'handypay-payments'); ?></h2>
					<p class="description"><?php esc_html_e( 'Fill in what you can — the more relevant detail, the stronger your case. Save a draft any time; submit before the deadline to send it to the bank.', 'handypay-payments'); ?></p>
					<?php foreach ( self::evidence_fields() as $key => $cfg ) : ?>
						<?php list( $label, $is_textarea ) = $cfg; $val = (string) ( $evidence[ $key ] ?? '' ); ?>
						<div class="hp-field">
							<label for="hp-ev-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label>
							<?php if ( $is_textarea ) : ?>
								<textarea id="hp-ev-<?php echo esc_attr( $key ); ?>" name="evidence[<?php echo esc_attr( $key ); ?>]" rows="3"><?php echo esc_textarea( $val ); ?></textarea>
							<?php else : ?>
								<input type="text" id="hp-ev-<?php echo esc_attr( $key ); ?>" name="evidence[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $val ); ?>" />
							<?php endif; ?>
						</div>
					<?php endforeach; ?>
					<div class="hp-evidence-form__actions">
						<button type="submit" name="submit_mode" value="draft" class="hp-btn"><?php esc_html_e( 'Save draft', 'handypay-payments'); ?></button>
						<button type="submit" name="submit_mode" value="submit" class="hp-btn hp-btn--primary" onclick="event.preventDefault(); var f=this.form; window.HandypayConfirm ? HandypayConfirm({ message: '<?php echo esc_js( __( 'Submit evidence to the bank? You can’t edit it after submitting.', 'handypay-payments') ); ?>', confirmText: '<?php echo esc_js( __( 'Submit', 'handypay-payments') ); ?>', danger: true }).then(function(ok){ if(ok){ var i=document.createElement('input'); i.type='hidden'; i.name='submit_mode'; i.value='submit'; f.appendChild(i); f.__hpOk=true; f.submit(); } }) : f.submit();"><?php esc_html_e( 'Submit to bank', 'handypay-payments'); ?></button>
					</div>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/** admin-post: save draft / submit dispute evidence. */
	public function handle_evidence() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		$id = isset( $_POST['dispute'] ) ? sanitize_text_field( wp_unslash( $_POST['dispute'] ) ) : '';
		check_admin_referer( 'handypay_dispute_evidence_' . $id );

		$back = admin_url( 'admin.php?page=' . self::MENU_SLUG . '&dispute=' . rawurlencode( $id ) );
		$submit = isset( $_POST['submit_mode'] ) && 'submit' === $_POST['submit_mode'];

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- array; each element is sanitized with sanitize_textarea_field() in the loop below.
		$raw      = isset( $_POST['evidence'] ) && is_array( $_POST['evidence'] ) ? wp_unslash( $_POST['evidence'] ) : array();
		$allowed  = array_keys( self::evidence_fields() );
		$evidence = array();
		foreach ( $allowed as $key ) {
			if ( isset( $raw[ $key ] ) && '' !== trim( (string) $raw[ $key ] ) ) {
				$evidence[ $key ] = sanitize_textarea_field( (string) $raw[ $key ] );
			}
		}

		$client = new Handypay_Api_Client();
		if ( ! $client->is_configured() ) {
			self::flash( 'error', __( 'Connect HandyPay before submitting evidence.', 'handypay-payments') );
			wp_safe_redirect( $back );
			exit;
		}

		$resp = $client->submit_dispute_evidence( $id, $evidence, $submit );
		if ( is_wp_error( $resp ) ) {
			self::flash( 'error', sprintf( /* translators: %s: error detail */ __( 'Could not save evidence: %s', 'handypay-payments'), $resp->get_error_message() ) );
		} else {
			self::flash( 'success', $submit ? __( 'Evidence submitted to the bank.', 'handypay-payments') : __( 'Draft saved.', 'handypay-payments') );
		}
		wp_safe_redirect( $back );
		exit;
	}

	private function maybe_notice() {
		// Feedback is now shown as a toast via Handypay_App_Shell::flash().
	}

	private static function flash( $type, $message ) {
		Handypay_App_Shell::flash( $message, $type );
	}

	private static function money( $cents, $currency ) {
		return number_format( (int) $cents / 100, 2 ) . ' ' . strtoupper( (string) $currency );
	}
}
