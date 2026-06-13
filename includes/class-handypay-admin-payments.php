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
		$rows     = Handypay_Db::list_recent( $per_page, $offset, $search );
		$total    = Handypay_Db::count_all( $search );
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
									<td class="hp-cellhead"><?php echo esc_html( $row['description'] ?: __( 'Payment', 'handypay-payments') ); ?><br><span class="hp-muted"><code><?php echo esc_html( $row['session_id'] ); ?></code></span></td>
									<td><?php echo esc_html( $row['customer_email'] ?: '—' ); ?></td>
									<td class="hp-table__amount"><?php echo esc_html( self::format_amount( (int) $row['amount_cents'], $row['currency'] ) ); ?></td>
									<td><span class="handypay-status handypay-status--<?php echo esc_attr( $row['status'] ); ?>"><?php echo esc_html( $row['status'] ); ?></span></td>
									<td><?php echo esc_html( $row['created_at'] ); ?> UTC</td>
									<td class="hp-table__actions"><?php $this->row_actions( $row ); ?></td>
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
								'base'    => add_query_arg( 'paged', '%#%' ),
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

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- numeric value sanitized by the (float) cast and round() below.
		$dollars      = isset( $_POST['amount'] ) ? (float) wp_unslash( $_POST['amount'] ) : 0;
		$amount_cents = $dollars > 0 ? (int) round( $dollars * 100 ) : 0; // 0 = full refund
		$remaining    = max( 0, (int) $row['amount_cents'] - (int) ( $row['amount_refunded_cents'] ?? 0 ) );
		if ( $amount_cents > $remaining ) {
			self::flash( 'error', __( 'Refund amount exceeds the remaining balance.', 'handypay-payments') );
			wp_safe_redirect( $redirect );
			exit;
		}

		$client = new Handypay_Api_Client();
		if ( ! $client->is_configured() ) {
			self::flash( 'error', __( 'Connect HandyPay (add your API key) before issuing refunds.', 'handypay-payments') );
			wp_safe_redirect( $redirect );
			exit;
		}

		$resp = $client->create_refund( array( 'session_id' => $session, 'amount_cents' => $amount_cents ) );
		if ( is_wp_error( $resp ) ) {
			self::flash( 'error', sprintf( /* translators: %s: error detail */ __( 'Refund failed: %s', 'handypay-payments'), $resp->get_error_message() ) );
			wp_safe_redirect( $redirect );
			exit;
		}

		$applied        = $amount_cents > 0 ? $amount_cents : $remaining;
		$total_refunded = (int) ( $row['amount_refunded_cents'] ?? 0 ) + $applied;
		$new_status     = $total_refunded >= (int) $row['amount_cents'] ? 'refunded' : 'paid';
		Handypay_Db::update_status_by_session( $session, $new_status, array( 'amount_refunded_cents' => $total_refunded ) );

		self::flash( 'success', sprintf( /* translators: %s: amount */ __( 'Refunded %s.', 'handypay-payments'), self::format_amount( $applied, $row['currency'] ) ) );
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
