<?php
/**
 * Admin → HandyPay → Payments: simple list of recent payment sessions.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Admin_Payments {

	const MENU_SLUG = 'handypay-payments';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 20 );
		add_action( 'admin_post_handypay_refund', array( $this, 'handle_refund' ) );
		add_action( 'admin_post_handypay_dismiss_payment', array( $this, 'handle_dismiss' ) );
	}

	/** Dismiss or restore one payment row (declutter, exactly like the portal). */
	public function handle_dismiss() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		$id      = isset( $_POST['payment_id'] ) ? (int) $_POST['payment_id'] : 0;
		$restore = ! empty( $_POST['restore'] );
		check_admin_referer( 'handypay_dismiss_' . $id );
		Handypay_Db::set_dismissed( $id, ! $restore );
		self::flash( 'success', $restore ? __( 'Payment restored.', 'handypay-payments') : __( 'Payment dismissed.', 'handypay-payments') );
		$back = wp_get_referer() ?: admin_url( 'admin.php?page=' . self::MENU_SLUG );
		wp_safe_redirect( $back );
		exit;
	}

	public function register_menu() {
		add_submenu_page(
			Handypay_Settings::PARENT_SLUG,
			__( 'HandyPay Payments', 'handypay-payments'),
			__( 'Payments', 'handypay-payments'),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_page' )
		);
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$paged    = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1; // phpcs:ignore
		// phpcs:ignore WordPress.Security.NonceVerification
		$search   = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$per_page = 25;
		$offset   = ( $paged - 1 ) * $per_page;
		// phpcs:ignore WordPress.Security.NonceVerification
		$show_dismissed = ! empty( $_GET['dismissed'] );
		$rows     = Handypay_Db::list_recent( $per_page, $offset, $search, $show_dismissed );
		$total    = Handypay_Db::count_all( $search, $show_dismissed );
		$dismissed_count = Handypay_Db::count_dismissed();
		$pages    = max( 1, (int) ceil( $total / $per_page ) );
		?>
		<div class="wrap hp-page-wrap">
			<header class="hp-page-head">
				<h1 class="hp-page-head__title"><?php esc_html_e( 'Payments', 'handypay-payments'); ?></h1>
				<div class="hp-page-head__actions">
					<form class="hp-search" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
						<input type="hidden" name="page" value="<?php echo esc_attr( self::MENU_SLUG ); ?>" />
						<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search payments…', 'handypay-payments'); ?>" />
					</form>
					<a class="hp-link" href="<?php echo esc_url( admin_url( 'admin.php?page=handypay-disputes' ) ); ?>"><?php esc_html_e( 'Disputes', 'handypay-payments'); ?></a>
					<?php if ( $show_dismissed ) : ?>
						<a class="hp-link" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG ) ); ?>"><?php esc_html_e( 'Back to payments', 'handypay-payments'); ?></a>
					<?php elseif ( $dismissed_count > 0 ) : ?>
						<a class="hp-link" href="<?php echo esc_url( add_query_arg( 'dismissed', 1, admin_url( 'admin.php?page=' . self::MENU_SLUG ) ) ); ?>"><?php echo esc_html( sprintf( /* translators: %d: count */ __( 'Dismissed (%d)', 'handypay-payments'), $dismissed_count ) ); ?></a>
					<?php endif; ?>
				</div>
			</header>

			<?php if ( 0 === $total && '' === $search ) : ?>
				<div class="hp-tablecard">
					<div class="hp-empty-state">
						<span class="hp-empty-state__icon"><?php Handypay_Icons::e( 'receipt', 24 ); ?></span>
						<span class="hp-empty-state__title"><?php esc_html_e( 'No payments yet', 'handypay-payments'); ?></span>
						<span class="hp-empty-state__hint"><?php esc_html_e( 'Add a HandyPay button or the [handypay_pay] shortcode to a page and make a test purchase.', 'handypay-payments'); ?></span>
					</div>
				</div>
			<?php else : ?>
				<div class="hp-tablecard">
					<table class="hp-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Payment', 'handypay-payments'); ?></th>
								<th><?php esc_html_e( 'Customer', 'handypay-payments'); ?></th>
								<th><?php esc_html_e( 'Amount', 'handypay-payments'); ?></th>
								<th><?php esc_html_e( 'Status', 'handypay-payments'); ?></th>
								<th><?php esc_html_e( 'Created', 'handypay-payments'); ?></th>
								<th></th>
							</tr>
						</thead>
						<tbody>
							<?php if ( empty( $rows ) ) : ?>
								<tr><td colspan="6"><span class="hp-muted"><?php esc_html_e( 'No payments match your search.', 'handypay-payments'); ?></span></td></tr>
							<?php endif; ?>
							<?php foreach ( $rows as $row ) : ?>
								<tr>
									<td class="hp-cellhead"><?php echo esc_html( $row['description'] ?: __( 'Payment', 'handypay-payments') ); ?><?php if ( isset( $row['livemode'] ) && ! (int) $row['livemode'] ) : ?> <span class="handypay-status handypay-status--test"><?php esc_html_e( 'TEST', 'handypay-payments'); ?></span><?php endif; ?><br><span class="hp-muted"><code><?php echo esc_html( $row['session_id'] ); ?></code></span></td>
									<td><?php echo esc_html( $row['customer_email'] ?: '—' ); ?></td>
									<td class="hp-table__amount"><?php echo esc_html( self::format_amount( (int) $row['amount_cents'], $row['currency'] ) ); ?></td>
									<td><span class="handypay-status handypay-status--<?php echo esc_attr( $row['status'] ); ?>"><?php echo esc_html( $row['status'] ); ?></span></td>
									<td><?php echo esc_html( $row['created_at'] ); ?> UTC</td>
									<td class="hp-table__actions"><?php $this->row_actions( $row ); ?> <?php $this->dismiss_action( $row, $show_dismissed ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>

				<?php if ( $pages > 1 ) : ?>
					<div class="hp-pagination">
						<?php
						echo paginate_links( // phpcs:ignore
							array(
								'base'    => add_query_arg(
									array(
										'paged' => '%#%',
										's'     => ( '' !== $search ) ? rawurlencode( $search ) : false,
									),
									admin_url( 'admin.php?page=' . self::MENU_SLUG )
								),
								'format'  => '',
								'current' => $paged,
								'total'   => $pages,
							)
						);
						?>
					</div>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/** Per-row actions cell: refund control for paid payments. */
	/** One-click dismiss (or restore, in the dismissed view). */
	private function dismiss_action( $row, $in_dismissed_view ) {
		$id = (int) $row['id'];
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
			<?php wp_nonce_field( 'handypay_dismiss_' . $id ); ?>
			<input type="hidden" name="action" value="handypay_dismiss_payment" />
			<input type="hidden" name="payment_id" value="<?php echo esc_attr( $id ); ?>" />
			<?php if ( $in_dismissed_view ) : ?>
				<input type="hidden" name="restore" value="1" />
				<button type="submit" class="hp-linkbtn"><?php esc_html_e( 'Restore', 'handypay-payments'); ?></button>
			<?php else : ?>
				<button type="submit" class="hp-linkbtn" title="<?php esc_attr_e( 'Hide from this list', 'handypay-payments'); ?>"><?php esc_html_e( 'Dismiss', 'handypay-payments'); ?></button>
			<?php endif; ?>
		</form>
		<?php
	}

	private function row_actions( $row ) {
		$status   = (string) $row['status'];
		$total    = (int) $row['amount_cents'];
		$refunded = (int) ( $row['amount_refunded_cents'] ?? 0 );

		if ( $refunded >= $total && $total > 0 ) {
			echo '<span class="hp-muted">' . esc_html__( 'Refunded', 'handypay-payments') . '</span>';
			return;
		}
		if ( 'paid' !== $status ) {
			echo '<span class="hp-muted">—</span>';
			return;
		}

		$remaining = max( 0, $total - $refunded );
		$max       = number_format( $remaining / 100, 2, '.', '' );
		$form_id   = 'hp-rf-' . (int) $row['id'];
		?>
		<button type="button" class="hp-linkbtn hp-link-danger" onclick="document.getElementById('<?php echo esc_attr( $form_id ); ?>').classList.toggle('is-open');">
			<?php echo $refunded > 0 ? esc_html__( 'Refund more', 'handypay-payments') : esc_html__( 'Refund', 'handypay-payments'); ?>
		</button>
		<form id="<?php echo esc_attr( $form_id ); ?>" class="hp-refund" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-handypay-confirm="<?php esc_attr_e( 'Issue this refund? Refunds cannot be undone.', 'handypay-payments'); ?>" data-handypay-confirm-ok="<?php esc_attr_e( 'Refund', 'handypay-payments'); ?>">
			<?php wp_nonce_field( 'handypay_refund_' . $row['session_id'] ); ?>
			<input type="hidden" name="action" value="handypay_refund" />
			<input type="hidden" name="session_id" value="<?php echo esc_attr( $row['session_id'] ); ?>" />
			<input type="number" name="amount" step="0.01" min="0.01" max="<?php echo esc_attr( $max ); ?>" placeholder="<?php echo esc_attr( $max ); ?>" aria-label="<?php esc_attr_e( 'Refund amount (blank = full)', 'handypay-payments'); ?>" />
			<button type="submit" class="hp-refund__go"><?php esc_html_e( 'Refund', 'handypay-payments'); ?></button>
		</form>
		<?php
	}

	/** admin-post handler: issue a (full or partial) refund via the HandyPay API. */
	public function handle_refund() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		$session = isset( $_POST['session_id'] ) ? sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) : '';
		check_admin_referer( 'handypay_refund_' . $session );

		$redirect = admin_url( 'admin.php?page=' . self::MENU_SLUG );
		$row      = $session ? Handypay_Db::find_by_session( $session ) : null;
		if ( ! $row ) {
			self::flash( 'error', __( 'Payment not found.', 'handypay-payments') );
			wp_safe_redirect( $redirect );
			exit;
		}

		// Parse the amount defensively: an empty field means "refund the rest",
		// but anything the merchant DID type must parse to a positive number.
		// Without this, "10,00" (comma-decimal locales), "-5", or "abc" all cast
		// to 0 — which the API treats as a FULL refund. Never guess with money.
		$raw_amount = isset( $_POST['amount'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['amount'] ) ) ) : '';
		if ( '' === $raw_amount ) {
			$amount_cents = 0; // explicit empty field = refund remaining balance
		} else {
			$normalized = str_replace( ',', '.', $raw_amount );
			if ( ! is_numeric( $normalized ) || (float) $normalized <= 0 ) {
				self::flash( 'error', __( 'Enter a valid refund amount (or leave the field empty to refund the remaining balance).', 'handypay-payments') );
				wp_safe_redirect( $redirect );
				exit;
			}
			$amount_cents = (int) round( (float) $normalized * 100 );
		}
		$already   = (int) ( $row['amount_refunded_cents'] ?? 0 );
		$remaining = max( 0, (int) $row['amount_cents'] - $already );
		if ( $amount_cents > $remaining || $remaining <= 0 ) {
			self::flash( 'error', __( 'Refund amount exceeds the remaining balance.', 'handypay-payments') );
			wp_safe_redirect( $redirect );
			exit;
		}

		// Serialize concurrent submits for the same session (double-click, two tabs).
		$lock_key = 'handypay_refund_lock_' . md5( $session );
		if ( get_transient( $lock_key ) ) {
			self::flash( 'error', __( 'A refund for this payment is already being processed. Check the payment before retrying.', 'handypay-payments') );
			wp_safe_redirect( $redirect );
			exit;
		}
		set_transient( $lock_key, 1, 30 );

		$client = new Handypay_Api_Client();
		if ( ! $client->is_configured() ) {
			delete_transient( $lock_key );
			self::flash( 'error', __( 'Connect HandyPay (add your API key) before issuing refunds.', 'handypay-payments') );
			wp_safe_redirect( $redirect );
			exit;
		}

		$resp = $client->create_refund(
			array(
				'session_id'   => $session,
				'amount_cents' => $amount_cents,
				// Deterministic per (session, amount, prior-refunds): a retried or
				// duplicated request replays the SAME refund instead of a new one.
				'idempotency_key' => hash( 'sha256', $session . '|' . $amount_cents . '|' . $already ),
			)
		);
		if ( is_wp_error( $resp ) ) {
			delete_transient( $lock_key );
			self::flash( 'error', sprintf( /* translators: %s: error detail */ __( 'Refund failed: %s', 'handypay-payments'), $resp->get_error_message() ) );
			wp_safe_redirect( $redirect );
			exit;
		}

		// A failed refund must not touch the ledger; the API's status is the truth.
		$api_status = isset( $resp['status'] ) ? (string) $resp['status'] : '';
		if ( 'failed' === $api_status || 'canceled' === $api_status ) {
			delete_transient( $lock_key );
			self::flash( 'error', __( 'The refund did not go through. Nothing was recorded; try again or refund from the HandyPay portal.', 'handypay-payments') );
			wp_safe_redirect( $redirect );
			exit;
		}

		// Trust the API's answer over our own input: if the backend clamped or
		// adjusted the amount, the local ledger must reflect what actually happened.
		$applied = isset( $resp['amount_cents'] ) && is_numeric( $resp['amount_cents'] )
			? (int) $resp['amount_cents']
			: ( $amount_cents > 0 ? $amount_cents : $remaining );
		$total_refunded = min( (int) $row['amount_cents'], $already + max( 0, $applied ) );
		$new_status     = $total_refunded >= (int) $row['amount_cents'] ? 'refunded' : 'paid';
		Handypay_Db::update_status_by_session( $session, $new_status, array( 'amount_refunded_cents' => $total_refunded ) );
		delete_transient( $lock_key );

		$msg = 'pending' === $api_status
			? sprintf( /* translators: %s: amount */ __( 'Refund of %s submitted. It completes shortly.', 'handypay-payments'), self::format_amount( $applied, $row['currency'] ) )
			: sprintf( /* translators: %s: amount */ __( 'Refunded %s.', 'handypay-payments'), self::format_amount( $applied, $row['currency'] ) );
		self::flash( 'success', $msg );
		wp_safe_redirect( $redirect );
		exit;
	}

	/** Surface action feedback as a toast on the next load. */
	private static function flash( $type, $message ) {
		Handypay_App_Shell::flash( $message, $type );
	}

	private static function format_amount( $cents, $currency ) {
		return number_format( $cents / 100, 2 ) . ' ' . strtoupper( (string) $currency );
	}
}
