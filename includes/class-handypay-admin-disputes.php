<?php
/**
 * Disputes: payments a customer asked their bank to take back, and the form to
 * answer the bank with. HandyPay holds the disputes and the evidence.
 *
 * HandyPay's API lists the disputes of the merchant's own Stripe account only.
 * Live payments from this plugin are charged on HandyPay's account, so theirs
 * may be missing here. The screen says so and never claims there are none.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Admin_Disputes {

	const MENU_SLUG = 'handypay-disputes';

	/** States in which the bank still takes evidence. */
	const OPEN = array( 'needs_response', 'warning_needs_response' );

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 21 );
		add_action( 'admin_post_handypay_dispute_evidence', array( $this, 'handle_evidence' ) );
	}

	/** Not in the WordPress menu; the HandyPay sidebar links here. */
	public function register_menu() {
		$hook = add_submenu_page( '', __( 'Disputes', 'handypay-payments' ), __( 'Disputes', 'handypay-payments' ), 'manage_options', self::MENU_SLUG, array( $this, 'render_page' ) );
		// Hidden pages leave WordPress's $title unset, which PHP 8.1 and newer complain about in admin-header.php.
		if ( $hook ) {
			add_action(
				"load-{$hook}",
				static function () {
					$GLOBALS['title'] = __( 'Disputes', 'handypay-payments' );
				}
			);
		}
	}

	private static function url( $id = '' ) {
		return admin_url( 'admin.php?page=' . self::MENU_SLUG . ( '' !== $id ? '&dispute=' . rawurlencode( $id ) : '' ) );
	}

	/** Evidence the form asks for: label, help, and whether it is a long text. */
	private static function evidence_fields() {
		return array(
			'product_description'      => array( __( 'What you sold', 'handypay-payments' ), __( 'Describe the product or service, as the customer saw it.', 'handypay-payments' ), true ),
			'customer_name'            => array( __( 'Customer name', 'handypay-payments' ), '', false ),
			'customer_email_address'   => array( __( 'Customer email', 'handypay-payments' ), '', false ),
			'billing_address'          => array( __( 'Billing address', 'handypay-payments' ), '', false ),
			'shipping_address'         => array( __( 'Delivery address', 'handypay-payments' ), '', false ),
			'shipping_carrier'         => array( __( 'Delivery company', 'handypay-payments' ), '', false ),
			'shipping_tracking_number' => array( __( 'Tracking number', 'handypay-payments' ), '', false ),
			'customer_communication'   => array( __( 'Messages with the customer', 'handypay-payments' ), __( 'Paste emails, texts or chat messages about this payment.', 'handypay-payments' ), true ),
			'refund_policy_disclosure' => array( __( 'Refund policy', 'handypay-payments' ), __( 'Your policy, and where the customer could read it before paying.', 'handypay-payments' ), true ),
			'uncategorized_text'       => array( __( 'Anything else', 'handypay-payments' ), __( 'For example when they came in, or proof that they used what they bought.', 'handypay-payments' ), true ),
		);
	}

	/** The bank's reason, in the customer's words. */
	private static function reason( $reason ) {
		$words = array(
			'fraudulent'            => __( 'They say they did not make this payment', 'handypay-payments' ),
			'unrecognized'          => __( 'They do not recognise this payment', 'handypay-payments' ),
			'product_not_received'  => __( 'They say they never got what they paid for', 'handypay-payments' ),
			'product_unacceptable'  => __( 'They say it was broken or not as described', 'handypay-payments' ),
			'duplicate'             => __( 'They say they were charged twice', 'handypay-payments' ),
			'credit_not_processed'  => __( 'They say a promised refund never came', 'handypay-payments' ),
			'subscription_canceled' => __( 'They say they had cancelled', 'handypay-payments' ),
		);
		return $words[ $reason ] ?? ( $reason && 'general' !== $reason ? ucfirst( str_replace( '_', ' ', $reason ) ) : __( 'The bank gave no reason', 'handypay-payments' ) );
	}

	/** One dispute as HandyPay sent it, with every key this screen reads. */
	private static function read( $d ) {
		$d = is_array( $d ) ? $d : array();
		return array(
			'id'       => (string) ( $d['id'] ?? '' ),
			'status'   => (string) ( $d['status'] ?? '' ),
			'reason'   => (string) ( $d['reason'] ?? '' ),
			'cents'    => (int) ( $d['amount_cents'] ?? $d['amount'] ?? 0 ),
			'currency' => (string) ( $d['currency'] ?? 'USD' ),
			'due'      => (int) ( $d['evidence_due_by'] ?? 0 ),
			'created'  => (int) ( $d['created'] ?? 0 ),
			'sent'     => (int) ( $d['submission_count'] ?? 0 ),
			'payment'  => (string) ( $d['payment_intent'] ?? '' ),
			'evidence' => isset( $d['evidence'] ) && is_array( $d['evidence'] ) ? array_filter( $d['evidence'], 'is_string' ) : array(),
		);
	}

	private static function can_answer( array $dispute ) {
		return in_array( $dispute['status'], self::OPEN, true ) && ( ! $dispute['due'] || $dispute['due'] > time() );
	}

	private static function when( $timestamp, $with_time = false ) {
		return $timestamp ? Handypay_UI::when( gmdate( 'Y-m-d H:i:s', $timestamp ), $with_time ) : '';
	}

	/** "3 days left". */
	private static function left( $timestamp ) {
		/* translators: %s: time, for example "3 days" */
		return sprintf( __( '%s left', 'handypay-payments' ), human_time_diff( time(), $timestamp ) );
	}

	/** Transient with evidence that was typed but did not reach HandyPay. */
	private static function typed_key( $id ) {
		return 'handypay_evidence_' . get_current_user_id() . '_' . md5( $id );
	}

	// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Handypay_UI and the helpers below return escaped markup; everything else is escaped where it is printed.

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which dispute to show.
		$id = isset( $_GET['dispute'] ) && is_string( $_GET['dispute'] ) ? sanitize_text_field( wp_unslash( $_GET['dispute'] ) ) : '';
		if ( '' !== $id ) {
			$this->render_detail( $id );
		} else {
			$this->render_list();
		}
		Handypay_UI::page_end();
	}

	/** What this screen cannot see. Shown in live mode, whatever the list says. */
	private static function live_note() {
		return Handypay_UI::notice(
			'info',
			/* translators: %s: support email address */
			sprintf( __( '<strong>Disputes of live payments may not show here.</strong> HandyPay tells you about each one with a notice in your <a class="hpu-link" href="https://merchant.handypay.me/dashboard/transactions" target="_blank" rel="noopener">portal</a> and in the HandyPay app. If it is not in the list below, answer it in time by writing to %s.', 'handypay-payments' ), self::support_link() )
		);
	}

	private static function support_link() {
		return '<a class="hpu-link" href="mailto:' . Handypay_Service_Hub::SUPPORT_EMAIL . '">' . Handypay_Service_Hub::SUPPORT_EMAIL . '</a>';
	}

	private static function error( $title, WP_Error $error, $retry_url ) {
		return Handypay_UI::notice( 'danger', '<strong>' . esc_html( $title ) . '</strong> ' . esc_html( $error->get_error_message() ), Handypay_UI::button( __( 'Try again', 'handypay-payments' ), array( 'href' => $retry_url, 'size' => 'sm', 'icon' => 'refresh' ) ) );
	}

	private static function connect() {
		return '<section class="hpu-card">' . Handypay_UI::empty_state( 'link', __( 'Connect HandyPay first', 'handypay-payments' ), __( 'Then you can see disputes here and answer the bank.', 'handypay-payments' ), Handypay_UI::button( __( 'Connect HandyPay', 'handypay-payments' ), array( 'href' => Handypay_Settings::connect_url( 'handypay-setup' ), 'variant' => 'primary' ) ) ) . '</section>';
	}

	private function render_list() {
		Handypay_UI::page_start( __( 'Disputes', 'handypay-payments' ), __( 'When a customer asks their bank to take a payment back, you have a few days to show that it was right.', 'handypay-payments' ) );
		$client = new Handypay_Api_Client();
		if ( ! $client->is_configured() ) {
			echo self::connect();
			return;
		}
		$live     = ! Handypay_Settings::is_test_mode();
		$resp     = $client->list_disputes( 100 );
		$disputes = is_wp_error( $resp ) ? array() : array_map( array( __CLASS__, 'read' ), (array) ( $resp['data'] ?? array() ) );
		$marked   = Handypay_Payments::rows( array( 'status' => 'disputed', 'dismissed' => null ), 100 );
		// Those that wait for an answer first, the shortest time left on top; then the newest.
		usort(
			$disputes,
			function ( $a, $b ) {
				$a_open = self::can_answer( $a );
				$b_open = self::can_answer( $b );
				if ( $a_open !== $b_open ) {
					return $a_open ? -1 : 1;
				}
				return $a_open ? ( $a['due'] ? $a['due'] : PHP_INT_MAX ) <=> ( $b['due'] ? $b['due'] : PHP_INT_MAX ) : $b['created'] <=> $a['created'];
			}
		);

		if ( $live ) {
			echo self::live_note();
		}
		if ( is_wp_error( $resp ) ) {
			echo self::error( __( 'We could not load your disputes.', 'handypay-payments' ), $resp, self::url() );
		} elseif ( $disputes ) {
			$this->table( $disputes, ! empty( $resp['has_more'] ) );
		} elseif ( $live ) {
			echo '<section class="hpu-card">' . Handypay_UI::empty_state(
				'shield',
				__( 'Nothing to answer on this screen', 'handypay-payments' ),
				__( 'This list is empty, but a dispute of a live payment can still be open. See the note above.', 'handypay-payments' )
			) . '</section>';
		} else {
			echo '<section class="hpu-card">' . Handypay_UI::empty_state( 'shield', __( 'No test disputes', 'handypay-payments' ), __( 'Pay with card 4000 0000 0000 0259 in test mode to see what a dispute looks like.', 'handypay-payments' ) ) . '</section>';
		}
		if ( $marked ) {
			$this->marked( $marked );
		}
	}

	private function table( array $disputes, $has_more ) {
		echo '<section class="hpu-stack"><div class="hpu-tablewrap"><table class="hpu-table"><thead><tr><th>' . esc_html__( 'Answer by', 'handypay-payments' ) . '</th><th>' . esc_html__( 'Status', 'handypay-payments' ) . '</th><th>' . esc_html__( 'What the customer says', 'handypay-payments' ) . '</th><th class="is-end">' . esc_html__( 'Amount', 'handypay-payments' ) . '</th><th><span class="hpu-sr">' . esc_html__( 'Open', 'handypay-payments' ) . '</span></th></tr></thead><tbody>';
		foreach ( $disputes as $d ) {
			$open = self::can_answer( $d );
			if ( $open ) {
				$first = $d['due'] ? '<span class="hpu-table__main">' . esc_html( self::when( $d['due'] ) ) . '</span><span class="hpu-table__sub' . ( $d['due'] < time() + 3 * DAY_IN_SECONDS ? ' hpu-error' : '' ) . '">' . esc_html( self::left( $d['due'] ) ) . '</span>' : '<span class="hpu-table__main">' . esc_html__( 'As soon as you can', 'handypay-payments' ) . '</span>';
			} else {
				/* translators: %s: date */
				$first = '<span class="hpu-muted">' . esc_html__( 'No answer needed', 'handypay-payments' ) . '</span>' . ( $d['created'] ? '<span class="hpu-table__sub">' . esc_html( sprintf( __( 'Opened %s', 'handypay-payments' ), self::when( $d['created'] ) ) ) . '</span>' : '' );
			}
			echo '<tr><td><span>' . $first . '</span></td>'
				. '<td data-label="' . esc_attr__( 'Status', 'handypay-payments' ) . '">' . self::badge( $d ) . '</td>'
				. '<td data-label="' . esc_attr__( 'What the customer says', 'handypay-payments' ) . '">' . esc_html( self::reason( $d['reason'] ) ) . '</td>'
				. '<td class="is-end" data-label="' . esc_attr__( 'Amount', 'handypay-payments' ) . '">' . Handypay_UI::money_html( $d['cents'], $d['currency'] ) . '</td>'
				. '<td data-label=""><span class="hpu-table__actions">' . Handypay_UI::button( $open ? __( 'Answer', 'handypay-payments' ) : __( 'View', 'handypay-payments' ), array( 'href' => self::url( $d['id'] ), 'size' => 'sm', 'variant' => $open ? 'primary' : '' ) ) . '</span></td></tr>';
		}
		echo '</tbody></table></div>' . ( $has_more ? '<p class="hpu-muted">' . esc_html__( 'These are the 100 newest disputes.', 'handypay-payments' ) . '</p>' : '' ) . '</section>';
	}

	/** This site's own payments that were reported as disputed. */
	private function marked( array $rows ) {
		echo '<section class="hpu-stack"><div><h2 class="hpu-h2">' . esc_html__( 'Disputed payments on this website', 'handypay-payments' ) . '</h2><p class="hpu-card__sub">' . esc_html__( 'The status changes when the bank has decided. Payments from before version 1.3.0 stay marked as disputed.', 'handypay-payments' ) . '</p></div>'
			. '<div class="hpu-tablewrap"><table class="hpu-table"><thead><tr><th>' . esc_html__( 'Payment', 'handypay-payments' ) . '</th><th>' . esc_html__( 'Customer', 'handypay-payments' ) . '</th><th>' . esc_html__( 'Paid on', 'handypay-payments' ) . '</th><th>' . esc_html__( 'Status', 'handypay-payments' ) . '</th><th class="is-end">' . esc_html__( 'Amount', 'handypay-payments' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><td><a class="hpu-rowlink" href="' . esc_url( Handypay_Admin_Payments::url( array( 'payment' => $row['id'] ) ) ) . '">' . esc_html( Handypay_Admin_Payments::name( $row ) ) . '</a></td>'
				. '<td data-label="' . esc_attr__( 'Customer', 'handypay-payments' ) . '"><span class="hpu-wrap">' . esc_html( $row['customer_email'] ? $row['customer_email'] : __( 'No email', 'handypay-payments' ) ) . '</span></td>'
				. '<td data-label="' . esc_attr__( 'Paid on', 'handypay-payments' ) . '">' . esc_html( Handypay_UI::when( $row['created_at'], false ) ) . '</td>'
				. '<td data-label="' . esc_attr__( 'Status', 'handypay-payments' ) . '">' . Handypay_UI::badge( Handypay_Payments::state( $row ) ) . '</td>'
				. '<td class="is-end" data-label="' . esc_attr__( 'Amount', 'handypay-payments' ) . '">' . Handypay_UI::money_html( $row['amount_cents'], $row['currency'] ) . '</td></tr>';
		}
		echo '</tbody></table></div></section>';
	}

	/** The state, or that the time to answer ran out while it still says "needs response". */
	private static function badge( array $d ) {
		return in_array( $d['status'], self::OPEN, true ) && ! self::can_answer( $d ) ? Handypay_UI::badge( '', __( 'Too late to answer', 'handypay-payments' ), 'danger' ) : Handypay_UI::badge( $d['status'] );
	}

	private function render_detail( $id ) {
		$client = new Handypay_Api_Client();
		$ready  = $client->is_configured();
		$resp   = $ready ? $client->get_dispute( $id ) : null;
		$d      = self::read( is_wp_error( $resp ) ? null : $resp );
		$found  = '' !== $d['id'];
		$typed  = get_transient( self::typed_key( $id ) );
		Handypay_UI::page_start(
			$found && self::can_answer( $d ) ? __( 'Answer a dispute', 'handypay-payments' ) : __( 'Dispute', 'handypay-payments' ),
			__( 'Tell the bank why the payment was right. The bank decides who keeps the money.', 'handypay-payments' ),
			'',
			array( 'back' => array( self::url(), __( 'All disputes', 'handypay-payments' ) ), 'badge' => $found ? self::badge( $d ) : '', 'narrow' => true )
		);
		if ( ! $ready ) {
			echo self::connect();
			return;
		}
		if ( ! $found ) {
			echo self::error( __( 'We could not load this dispute.', 'handypay-payments' ), is_wp_error( $resp ) ? $resp : new WP_Error( 'handypay_empty', __( 'HandyPay sent an empty answer.', 'handypay-payments' ) ), self::url( $id ) );
			if ( is_array( $typed ) ) {
				echo '<p>' . esc_html__( 'What you typed is kept on this website for a day and comes back as soon as the dispute loads.', 'handypay-payments' ) . '</p>';
			}
			return;
		}

		$facts = array(
			array( __( 'Amount', 'handypay-payments' ), Handypay_UI::money_html( $d['cents'], $d['currency'] ) ),
			array( __( 'What the customer says', 'handypay-payments' ), esc_html( self::reason( $d['reason'] ) ) ),
		);
		if ( self::can_answer( $d ) && $d['due'] ) {
			$facts[] = array( __( 'Answer by', 'handypay-payments' ), '<strong>' . esc_html( self::when( $d['due'], true ) ) . '</strong><br>' . esc_html( self::left( $d['due'] ) ) );
		}
		if ( $d['created'] ) {
			$facts[] = array( __( 'Opened', 'handypay-payments' ), esc_html( self::when( $d['created'] ) ) );
		}
		if ( '' !== $d['payment'] ) {
			$facts[] = array( __( 'HandyPay payment', 'handypay-payments' ), '<span class="hpu-copy"><code class="hpu-mono">' . esc_html( $d['payment'] ) . '</code>' . Handypay_UI::button( __( 'Copy ID', 'handypay-payments' ), array( 'size' => 'icon', 'variant' => 'ghost', 'icon' => 'copy', 'data-hpu-copy' => $d['payment'] ) ) . '</span>' );
		}
		echo '<section class="hpu-card"><dl class="hpu-card__body hpu-facts">';
		foreach ( $facts as $fact ) {
			echo '<dt>' . esc_html( $fact[0] ) . '</dt><dd>' . $fact[1] . '</dd>';
		}
		echo '</dl></section>';

		if ( self::can_answer( $d ) ) {
			$this->form( $id, $d, is_array( $typed ) ? $typed : array() );
		} else {
			$this->outcome( $d );
		}
	}

	/** Where a dispute stands once nothing more can be sent, and what was sent. */
	private function outcome( array $d ) {
		$words = array(
			'under_review'         => __( 'The bank has your answer. There is nothing to do until it decides, which often takes two to three months.', 'handypay-payments' ),
			'warning_under_review' => __( 'The bank has your answer. There is nothing to do unless it asks for more.', 'handypay-payments' ),
			'won'                  => __( 'The bank decided for you. The money is yours.', 'handypay-payments' ),
			'lost'                 => __( 'The bank decided for the customer. The money went back to them.', 'handypay-payments' ),
			'warning_closed'       => __( 'The bank closed its question. The payment stays as it is.', 'handypay-payments' ),
		);
		if ( isset( $words[ $d['status'] ] ) ) {
			$text = $words[ $d['status'] ];
		} elseif ( in_array( $d['status'], self::OPEN, true ) ) {
			/* translators: 1: date, 2: support email address */
			$text = sprintf( __( 'The last day to answer was %1$s. If you still have something to show, write to %2$s.', 'handypay-payments' ), esc_html( self::when( $d['due'] ) ), self::support_link() );
		} else {
			/* translators: %s: support email address */
			$text = sprintf( __( 'This dispute no longer takes an answer. Questions? Write to %s.', 'handypay-payments' ), self::support_link() );
		}
		echo Handypay_UI::notice( 'info', $text );
		$sent = array_intersect_key( $d['evidence'], self::evidence_fields() );
		$sent = array_filter( array_map( 'trim', $sent ), 'strlen' );
		if ( ! $sent ) {
			return;
		}
		echo '<section class="hpu-card"><div class="hpu-card__head"><h2>' . ( $d['sent'] ? esc_html__( 'What you sent', 'handypay-payments' ) : esc_html__( 'Your draft, never sent', 'handypay-payments' ) ) . '</h2></div><div class="hpu-card__body hpu-stack">';
		foreach ( array_intersect_key( self::evidence_fields(), $sent ) as $key => $field ) {
			echo '<div><h3 class="hpu-muted">' . esc_html( $field[0] ) . '</h3><p class="hpu-prewrap">' . esc_html( $sent[ $key ] ) . '</p></div>';
		}
		echo '</div></section>';
	}

	private function form( $id, array $d, array $typed ) {
		$values = array_merge( $d['evidence'], (array) ( $typed['evidence'] ?? array() ) );
		if ( $typed ) {
			echo Handypay_UI::notice( 'danger', '<strong>' . esc_html__( 'Not sent.', 'handypay-payments' ) . '</strong> ' . esc_html( $typed['error'] ) . ' ' . esc_html__( 'What you typed is still in the form below: save or send it again.', 'handypay-payments' ) );
		}
		echo '<form id="hpd-form" class="hpu-card" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. '<input type="hidden" name="action" value="handypay_dispute_evidence"><input type="hidden" name="dispute" value="' . esc_attr( $id ) . '"><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'handypay_dispute_evidence_' . $id ) ) . '">'
			. '<div class="hpu-card__head"><div><h2>' . esc_html__( 'Your evidence', 'handypay-payments' ) . '</h2><p class="hpu-card__sub">' . esc_html__( 'Fill in what you have; every field is optional. Save a draft as often as you like. Nothing goes to the bank until you send it.', 'handypay-payments' ) . '</p></div></div><div class="hpu-card__body hpu-formgrid">';
		foreach ( self::evidence_fields() as $key => $field ) {
			$attrs   = array( 'id' => 'hpd-' . $key, 'name' => 'evidence[' . $key . ']' ) + ( $field[1] ? array( 'aria-describedby' => 'hpd-' . $key . '-help' ) : array() );
			$value   = (string) ( $values[ $key ] ?? '' );
			$control = $field[2] ? '<textarea class="hpu-input" rows="4"' . Handypay_UI::attrs( $attrs ) . '>' . esc_textarea( $value ) . '</textarea>' : Handypay_UI::input( $attrs + array( 'value' => $value ) );
			echo Handypay_UI::field( 'hpd-' . $key, $field[0], $control, $field[1], $field[2] ? 'is-wide' : '' );
		}
		if ( array_filter( $d['evidence'], 'strlen' ) ) {
			echo '<p class="hpu-help is-wide">' . esc_html__( 'To take back something you saved before, write over it. An empty field keeps the saved text.', 'handypay-payments' ) . '</p>';
		}
		echo '</div><div class="hpu-card__foot">' . Handypay_UI::button( __( 'Save draft', 'handypay-payments' ), array( 'type' => 'submit', 'name' => 'submit_mode', 'value' => 'draft' ) )
			. Handypay_UI::button( __( 'Send to the bank', 'handypay-payments' ), array( 'variant' => 'primary', 'data-hpu-open' => 'hpd-send' ) ) . '</div></form>'
			. '<dialog class="hpu-dialog" id="hpd-send" aria-labelledby="hpd-send-title"><div class="hpu-dialog__body"><h2 id="hpd-send-title">' . esc_html__( 'Send your evidence to the bank?', 'handypay-payments' ) . '</h2><p class="hpu-muted">' . esc_html__( 'You can send it once. After that you cannot change it or add to it, so check that everything is in.', 'handypay-payments' ) . '</p>'
			. '<div class="hpu-dialog__foot">' . Handypay_UI::button( __( 'Not yet', 'handypay-payments' ), array( 'data-hpu-close' => true, 'autofocus' => true ) ) . Handypay_UI::button( __( 'Send to the bank', 'handypay-payments' ), array( 'type' => 'submit', 'form' => 'hpd-form', 'name' => 'submit_mode', 'value' => 'submit', 'variant' => 'primary' ) ) . '</div></div></dialog>';
	}

	// phpcs:enable

	/** Save a draft or send the evidence. What was typed stays in the form until HandyPay has it. */
	public function handle_evidence() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		$id = isset( $_POST['dispute'] ) ? sanitize_text_field( wp_unslash( $_POST['dispute'] ) ) : '';
		check_admin_referer( 'handypay_dispute_evidence_' . $id );
		$submit = isset( $_POST['submit_mode'] ) && 'submit' === $_POST['submit_mode'];

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- an array; each text is sanitized below.
		$raw   = isset( $_POST['evidence'] ) && is_array( $_POST['evidence'] ) ? wp_unslash( $_POST['evidence'] ) : array();
		$typed = array();
		foreach ( array_keys( self::evidence_fields() ) as $key ) {
			$typed[ $key ] = isset( $raw[ $key ] ) && is_string( $raw[ $key ] ) ? trim( sanitize_textarea_field( $raw[ $key ] ) ) : '';
		}
		$evidence = array_filter( $typed, 'strlen' );

		$client = new Handypay_Api_Client();
		$resp   = $client->get_dispute( $id );
		if ( ! is_wp_error( $resp ) ) {
			$dispute = self::read( $resp );
			if ( ! self::can_answer( $dispute ) ) {
				$resp = new WP_Error( 'handypay_dispute_closed', __( 'The bank no longer takes an answer for this dispute.', 'handypay-payments' ) );
			} elseif ( $submit && ! $evidence && ! array_filter( $dispute['evidence'], 'strlen' ) ) {
				$resp = new WP_Error( 'handypay_no_evidence', __( 'Fill in at least one field first. An empty answer cannot win.', 'handypay-payments' ) );
			} else {
				$resp = $client->submit_dispute_evidence( $id, $evidence, $submit );
			}
		}
		if ( is_wp_error( $resp ) ) {
			set_transient( self::typed_key( $id ), array( 'evidence' => $typed, 'error' => $resp->get_error_message() ), DAY_IN_SECONDS );
			Handypay_UI::flash( $submit ? __( 'Your evidence was not sent', 'handypay-payments' ) : __( 'Your draft was not saved', 'handypay-payments' ), 'error' );
		} else {
			delete_transient( self::typed_key( $id ) );
			Handypay_UI::flash( $submit ? __( 'Evidence sent to the bank', 'handypay-payments' ) : __( 'Draft saved', 'handypay-payments' ) );
		}
		wp_safe_redirect( self::url( $id ) );
		exit;
	}
}
