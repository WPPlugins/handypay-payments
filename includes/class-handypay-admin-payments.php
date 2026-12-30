<?php
/**
 * Payments: every payment taken on this website, with filters, details,
 * refunds and a CSV export.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Admin_Payments {

	const MENU_SLUG = 'handypay-payments';
	const PER_PAGE  = 25;

	/** Transient, per user: a refund that did not go through, as it was typed. */
	const TYPED = 'handypay_refund_typed_';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 20 );
		add_action( 'admin_post_handypay_refund', array( $this, 'handle_refund' ) );
		add_action( 'admin_post_handypay_dismiss_payment', array( $this, 'handle_dismiss' ) );
		add_action( 'admin_post_handypay_export_payments', array( $this, 'handle_export' ) );
	}

	public function register_menu() {
		add_submenu_page( Handypay_Settings::PARENT_SLUG, __( 'HandyPay payments', 'handypay-payments' ), __( 'Payments', 'handypay-payments' ), 'manage_options', self::MENU_SLUG, array( $this, 'render_page' ) );
	}

	// ── What the address asks for ───────────────────────────────────────────

	/** Filters in the address, all as text; '' when not set. */
	private static function asked() {
		$asked = array();
		foreach ( array( 'status', 'range', 'from', 'to', 's', 'email', 'link', 'dismissed' ) as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which rows to show.
			$asked[ $key ] = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
		}
		if ( ! isset( Handypay_Payments::groups()[ $asked['status'] ] ) ) {
			$asked['status'] = '';
		}
		if ( ! isset( self::ranges()[ $asked['range'] ] ) ) {
			$asked['range'] = '';
		}
		if ( ! in_array( $asked['dismissed'], array( '', 'all' ), true ) ) {
			$asked['dismissed'] = '1';
		}
		list( $asked['from'], $asked['to'] ) = self::dates( $asked['range'], $asked['from'], $asked['to'] );
		return $asked;
	}

	private static function ranges() {
		return array(
			''           => __( 'Any date', 'handypay-payments' ),
			'7d'         => __( 'Last 7 days', 'handypay-payments' ),
			'30d'        => __( 'Last 30 days', 'handypay-payments' ),
			'90d'        => __( 'Last 90 days', 'handypay-payments' ),
			'this_month' => __( 'This month', 'handypay-payments' ),
			'last_month' => __( 'Last month', 'handypay-payments' ),
			'custom'     => __( 'Choose dates', 'handypay-payments' ),
		);
	}

	/** First and last day of a range, both included. @return array{0:string,1:string} '' for no limit. */
	private static function dates( $range, $from, $to ) {
		$today = Handypay_Payments::day();
		$month = date_create_immutable( substr( $today, 0, 8 ) . '01' );
		switch ( $range ) {
			case '7d':
			case '30d':
			case '90d':
				return array( Handypay_Payments::day( 1 - (int) $range ), $today );
			case 'this_month':
				return array( $month->format( 'Y-m-d' ), $today );
			case 'last_month':
				return array( $month->modify( '-1 month' )->format( 'Y-m-d' ), $month->modify( '-1 day' )->format( 'Y-m-d' ) );
			case 'custom':
				$from = self::valid_day( $from );
				$to   = self::valid_day( $to );
				if ( '' === $from . $to ) {
					return array( Handypay_Payments::day( -29 ), $today );
				}
				return '' !== $to && $from > $to ? array( $to, $from ) : array( $from, $to );
		}
		return array( '', '' );
	}

	private static function valid_day( $day ) {
		return preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $day : '';
	}

	/** The same filters in the words of Handypay_Payments. */
	private static function filter( array $asked ) {
		return array(
			'status'    => $asked['status'],
			'from'      => $asked['from'],
			'to'        => $asked['to'],
			'search'    => $asked['s'],
			'email'     => $asked['email'],
			'link_id'   => (int) $asked['link'],
			// '1' shows dismissed payments only, 'all' both. One customer's payments are always shown whole.
			'dismissed' => 'all' === $asked['dismissed'] || ( '' === $asked['dismissed'] && '' !== $asked['email'] ) ? null : '1' === $asked['dismissed'],
		);
	}

	/** Query arguments for a link, without the empty ones and without dates that follow from the range. */
	private static function query( array $asked ) {
		if ( isset( $asked['range'] ) && 'custom' !== $asked['range'] ) {
			unset( $asked['from'], $asked['to'] );
		}
		return array_map( 'rawurlencode', array_filter( array_map( 'strval', $asked ), 'strlen' ) );
	}

	/** Address of this screen. @param array $asked status, range, from, to, s, email, link, dismissed, paged, payment. */
	public static function url( array $asked = array() ) {
		return add_query_arg( self::query( $asked ), admin_url( 'admin.php?page=' . self::MENU_SLUG ) );
	}

	/** Address of the CSV file for the same filters. */
	public static function export_url( array $asked = array() ) {
		return add_query_arg( array( '_wpnonce' => wp_create_nonce( 'handypay_export_payments' ) ) + self::query( $asked ), admin_url( 'admin-post.php?action=handypay_export_payments' ) );
	}

	/** A mailto address. The email came from a customer, so nothing in it may add recipients. */
	public static function mailto( $email ) {
		/* translators: %s: website name */
		$subject = sprintf( __( 'Your payment to %s', 'handypay-payments' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
		return 'mailto:' . str_replace( '%40', '@', rawurlencode( $email ) ) . '?subject=' . rawurlencode( $subject );
	}

	// ── Screen ──────────────────────────────────────────────────────────────

	// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Handypay_UI and the helpers below return escaped markup; everything else is escaped where it is printed.

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$asked  = self::asked();
		$filter = self::filter( $asked );
		$counts = Handypay_Payments::counts( $filter );
		$total  = $counts[ $asked['status'] ? $asked['status'] : 'all' ];
		$hidden = Handypay_Payments::count( array( 'dismissed' => true ) );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- which rows to show.
		$page   = isset( $_GET['paged'] ) ? absint( wp_unslash( $_GET['paged'] ) ) : 1;
		$opened = isset( $_GET['payment'] ) ? absint( wp_unslash( $_GET['payment'] ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$page = min( max( 1, $page ), max( 1, (int) ceil( $total / self::PER_PAGE ) ) );
		$rows = Handypay_Payments::rows( $filter, self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE );
		$here = array( 'paged' => $page > 1 ? $page : '' ) + $asked;
		$open = $opened ? Handypay_Payments::find( $opened ) : null;

		Handypay_UI::page_start(
			__( 'Payments', 'handypay-payments' ),
			__( 'Payments taken on this website. Those from all your channels are in the <a href="https://merchant.handypay.me/dashboard/transactions" target="_blank" rel="noopener">HandyPay portal</a>.', 'handypay-payments' ),
			$total ? Handypay_UI::button( __( 'Export CSV', 'handypay-payments' ), array( 'href' => self::export_url( $asked ), 'icon' => 'download' ) ) : ''
		);
		if ( $opened && ! $open ) {
			echo Handypay_UI::notice( 'warning', __( 'The payment you asked for is not on this website.', 'handypay-payments' ) );
		}
		if ( ! $counts['all'] && ! $hidden && ! array_filter( array_diff_key( $asked, array( 'status' => 1 ) ) ) ) {
			$this->nothing_yet();
		} else {
			echo '<div class="hpu-stack">';
			$this->toolbar( $asked, $counts, $hidden );
			if ( $rows ) {
				$this->table( $rows, $asked );
				echo Handypay_UI::pager( $page, self::PER_PAGE, $total, self::url( $asked ) );
			} else {
				echo '<section class="hpu-card">' . Handypay_UI::empty_state( 'search', __( 'No payments found', 'handypay-payments' ), '1' === $asked['dismissed'] ? __( 'Payments you dismiss are kept here.', 'handypay-payments' ) : __( 'Nothing matches these filters.', 'handypay-payments' ), Handypay_UI::button( __( 'Show all payments', 'handypay-payments' ), array( 'href' => self::url() ) ) ) . '</section>';
			}
			echo '</div>';
		}

		if ( $open && ! in_array( $open['id'], array_column( $rows, 'id' ), true ) ) {
			$rows[] = $open;
		}
		$typed = get_transient( self::TYPED . get_current_user_id() );
		foreach ( $rows as $row ) {
			$show = $open && $open['id'] === $row['id'];
			$mine = $show && is_array( $typed ) && (int) $typed['id'] === (int) $row['id'] ? $typed : array();
			$this->drawer( $row, $show, $here );
			if ( self::can_refund( $row ) ) {
				$this->refund_dialog( $row, $mine, $here );
			}
			if ( $mine ) {
				delete_transient( self::TYPED . get_current_user_id() );
			}
		}
		$this->script();
		Handypay_UI::page_end();
	}

	/** A site without payments: what to do first. */
	private function nothing_yet() {
		if ( '' === (string) Handypay_Settings::active_api_key() ) {
			$action = Handypay_UI::button( __( 'Connect HandyPay', 'handypay-payments' ), array( 'href' => Handypay_Settings::connect_url( 'handypay-setup' ), 'variant' => 'primary' ) );
			$text   = __( 'Connect HandyPay first. Then payments made on this website appear here.', 'handypay-payments' );
		} else {
			$action = Handypay_UI::button( __( 'New payment button', 'handypay-payments' ), array( 'href' => admin_url( 'admin.php?page=' . Handypay_Admin_Links::MENU_SLUG . '&action=new' ), 'variant' => 'primary', 'icon' => 'plus' ) );
			$text   = __( 'Create a payment button, put it on a page or share its link, and payments appear here.', 'handypay-payments' );
		}
		echo '<section class="hpu-card">' . Handypay_UI::empty_state( 'payments', Handypay_Settings::is_test_mode() ? __( 'No test payments yet', 'handypay-payments' ) : __( 'No payments yet', 'handypay-payments' ), $text, $action ) . '</section>';
	}

	private function toolbar( array $asked, array $counts, $hidden ) {
		$tabs = array( '' => array( __( 'All', 'handypay-payments' ), self::url( array( 'status' => '' ) + $asked ), $counts['all'] ) );
		foreach ( array_keys( Handypay_Payments::groups() ) as $group ) {
			$tabs[ $group ] = array( Handypay_UI::state_label( $group ), self::url( array( 'status' => $group ) + $asked ), $counts[ $group ] );
		}
		echo '<div class="hpu-toolbar">' . Handypay_UI::tabs( $tabs, $asked['status'], __( 'Status', 'handypay-payments' ) );

		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">' . self::hidden( array( 'page' => self::MENU_SLUG ) + array_filter( array_intersect_key( $asked, array( 'status' => 1, 'email' => 1, 'link' => 1, 'dismissed' => 1 ) ), 'strlen' ) )
			. '<div class="hpu-search">' . Handypay_UI::icon( 'search' ) . '<label class="hpu-sr" for="hpp-search">' . esc_html__( 'Search payments', 'handypay-payments' ) . '</label>'
			. Handypay_UI::input( array( 'id' => 'hpp-search', 'type' => 'search', 'name' => 's', 'value' => $asked['s'], 'placeholder' => __( 'Search payments', 'handypay-payments' ) ) ) . '</div>'
			. '<label class="hpu-sr" for="hpp-range">' . esc_html__( 'Dates', 'handypay-payments' ) . '</label>' . Handypay_UI::select( array( 'id' => 'hpp-range', 'name' => 'range' ), self::ranges(), $asked['range'] );
		if ( 'custom' === $asked['range'] ) {
			echo '<label for="hpp-from">' . esc_html__( 'From', 'handypay-payments' ) . '</label>' . Handypay_UI::input( array( 'id' => 'hpp-from', 'type' => 'date', 'name' => 'from', 'value' => $asked['from'], 'class' => 'hpu-input hpu-input--date' ) )
				. '<label for="hpp-to">' . esc_html__( 'to', 'handypay-payments' ) . '</label>' . Handypay_UI::input( array( 'id' => 'hpp-to', 'type' => 'date', 'name' => 'to', 'value' => $asked['to'], 'class' => 'hpu-input hpu-input--date' ) );
		}
		echo Handypay_UI::button( __( 'Show', 'handypay-payments' ), array( 'type' => 'submit' ) );
		if ( $hidden && '1' !== $asked['dismissed'] ) {
			/* translators: %s: number of payments */
			echo Handypay_UI::button( sprintf( __( 'Dismissed (%s)', 'handypay-payments' ), number_format_i18n( $hidden ) ), array( 'href' => self::url( array( 'dismissed' => '1' ) ), 'variant' => 'ghost' ) );
		}
		echo '</form></div>';

		$all = Handypay_UI::button( __( 'Show all payments', 'handypay-payments' ), array( 'href' => self::url(), 'size' => 'sm' ) );
		if ( $hidden && 'all' === $asked['dismissed'] ) {
			echo Handypay_UI::notice( 'info', __( 'Payments you dismissed are listed here too, so this matches the figures in Reports.', 'handypay-payments' ), $all );
		} elseif ( '1' === $asked['dismissed'] ) {
			echo Handypay_UI::notice( 'info', __( 'These are payments you dismissed. That only hides them from the list; it did not cancel or refund them.', 'handypay-payments' ), $all );
		}
		if ( '' !== $asked['email'] ) {
			/* translators: %s: email address */
			echo Handypay_UI::notice( 'info', sprintf( __( 'Only payments from <strong>%s</strong>, also dismissed ones.', 'handypay-payments' ), esc_html( $asked['email'] ) ), $all );
		}
		if ( (int) $asked['link'] ) {
			/* translators: %s: name of a payment button */
			echo Handypay_UI::notice( 'info', sprintf( __( 'Only payments made with <strong>%s</strong>.', 'handypay-payments' ), esc_html( self::button_name( (int) $asked['link'] ) ) ), $all );
		}
	}

	private function table( array $rows, array $asked ) {
		$restore = '1' === $asked['dismissed'];
		$words   = array( __( 'Dismiss', 'handypay-payments' ), __( 'Restore', 'handypay-payments' ) );
		echo '<div class="hpu-tablewrap"><table class="hpu-table"><thead><tr>'
			. '<th><span class="hpu-pick"><input type="checkbox" data-hpp-all aria-label="' . esc_attr__( 'Select all payments on this page', 'handypay-payments' ) . '"><span>' . esc_html__( 'Payment', 'handypay-payments' ) . '</span></span></th>'
			. '<th>' . esc_html__( 'Customer', 'handypay-payments' ) . '</th><th>' . esc_html__( 'Status', 'handypay-payments' ) . '</th><th>' . esc_html__( 'Date', 'handypay-payments' ) . '</th><th class="is-end">' . esc_html__( 'Amount', 'handypay-payments' ) . '</th>'
			. '<th><span class="hpu-sr">' . esc_html( $words[ (int) $restore ] ) . '</span></th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$id   = (int) $row['id'];
			$name = self::name( $row );
			$back = self::given_back( $row );
			$gone = (bool) $row['dismissed_at'];
			/* translators: %s: what the payment was for */
			echo '<tr><td><span class="hpu-pick"><input type="checkbox" name="payment_ids[]" value="' . esc_attr( $id ) . '" form="hpp-many" aria-label="' . esc_attr( sprintf( __( 'Select %s', 'handypay-payments' ), $name ) ) . '">'
				. '<a class="hpu-rowlink" href="' . esc_url( self::url( array( 'payment' => $id ) + $asked ) ) . '" data-hpu-open="hpp-' . esc_attr( $id ) . '">' . esc_html( $name ) . '</a></span></td>'
				. '<td data-label="' . esc_attr__( 'Customer', 'handypay-payments' ) . '">' . ( $row['customer_email'] ? '<span class="hpu-wrap">' . esc_html( $row['customer_email'] ) . '</span>' : '<span class="hpu-muted">' . esc_html__( 'No email', 'handypay-payments' ) . '</span>' ) . '</td>'
				. '<td data-label="' . esc_attr__( 'Status', 'handypay-payments' ) . '">' . Handypay_UI::badge( Handypay_Payments::state( $row ) ) . '</td>'
				. '<td data-label="' . esc_attr__( 'Date', 'handypay-payments' ) . '"><span class="hpu-num">' . esc_html( Handypay_UI::when( $row['created_at'] ) ) . '</span></td>'
				. '<td class="is-end" data-label="' . esc_attr__( 'Amount', 'handypay-payments' ) . '"><span>' . Handypay_UI::money_html( $row['amount_cents'], $row['currency'] )
				/* translators: %s: amount */
				. ( 'partially_refunded' === Handypay_Payments::state( $row ) ? '<span class="hpu-table__sub">' . esc_html( sprintf( __( '%s refunded', 'handypay-payments' ), Handypay_UI::money( $back, $row['currency'] ) ) ) . '</span>' : '' ) . '</span></td>'
				. '<td data-label=""><span class="hpu-table__actions">' . Handypay_UI::button( $words[ (int) $gone ], array( 'type' => 'submit', 'form' => 'hpp-dismiss-' . $id, 'size' => 'icon', 'variant' => 'ghost', 'icon' => $gone ? 'undo' : 'x' ) ) . '</span></td></tr>';
		}
		echo '</tbody></table></div>';

		// Shown by the style sheet while at least one row is ticked.
		echo '<form class="hpu-many" id="hpp-many" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . self::hidden(
			array(
				'action'           => 'handypay_dismiss_payment',
				'many'             => '1',
				'_wpnonce'         => wp_create_nonce( 'handypay_dismiss_many' ),
				'_wp_http_referer' => self::url( $asked ),
			) + ( $restore ? array( 'restore' => '1' ) : array() )
		) . '<span data-hpp-count role="status">' . esc_html__( 'Selected payments', 'handypay-payments' ) . '</span><span class="hpu-actions">'
			. Handypay_UI::button( $words[ (int) $restore ], array( 'type' => 'submit', 'size' => 'sm' ) ) . Handypay_UI::button( __( 'Clear', 'handypay-payments' ), array( 'type' => 'reset', 'size' => 'sm', 'variant' => 'ghost' ) ) . '</span></form>';
	}

	/** Everything known about one payment. */
	private function drawer( array $row, $open, array $here ) {
		$id       = (int) $row['id'];
		$email    = (string) $row['customer_email'];
		$currency = $row['currency'];
		$back     = self::given_back( $row );
		$taken    = in_array( $row['status'], array( 'paid', 'refunded', 'disputed', 'dispute_lost' ), true );
		$fees     = self::paid_with_fees( $row );
		$facts    = array( array( __( 'For', 'handypay-payments' ), esc_html( self::name( $row ) ) ) );
		if ( $fees ) {
			$facts[] = array( __( 'Customer paid', 'handypay-payments' ), Handypay_UI::money_html( $fees, $currency ) . '<br><span class="hpu-small hpu-muted">' . esc_html__( 'with the HandyPay fee', 'handypay-payments' ) . '</span>' );
		}
		if ( $taken ) {
			$facts[] = array( 'dispute_lost' === $row['status'] ? __( 'Given back', 'handypay-payments' ) : __( 'Refunded so far', 'handypay-payments' ), Handypay_UI::money_html( $back, $currency ) );
			$facts[] = array( __( 'Left after refunds', 'handypay-payments' ), Handypay_UI::money_html( (int) $row['amount_cents'] - $back, $currency ) . ( $fees ? '' : '<br><span class="hpu-small hpu-muted">' . esc_html__( 'before HandyPay fees', 'handypay-payments' ) . '</span>' ) );
		}
		$who = '<span class="hpu-muted">' . esc_html__( 'No email', 'handypay-payments' ) . '</span>';
		if ( '' !== $email ) {
			$who = $taken ? '<a class="hpu-link" href="' . esc_url( Handypay_Admin_Customers::url( array( 'customer' => $email ) ) ) . '">' . esc_html( $email ) . '</a>' : esc_html( $email );
		}
		$facts[] = array( __( 'Customer', 'handypay-payments' ), $who );
		$facts[] = array( __( 'Payment button', 'handypay-payments' ), self::button_link( $row ) );
		$facts[] = array( __( 'Started', 'handypay-payments' ), esc_html( Handypay_UI::when( $row['created_at'] ) ) );
		$facts[] = array( __( 'Last change', 'handypay-payments' ), esc_html( Handypay_UI::when( $row['updated_at'] ) ) );
		if ( $row['dismissed_at'] ) {
			$facts[] = array( __( 'Dismissed', 'handypay-payments' ), esc_html( Handypay_UI::when( $row['dismissed_at'] ) ) );
		}
		$facts[] = array( __( 'Mode', 'handypay-payments' ), (int) $row['livemode'] ? Handypay_UI::badge( 'active', __( 'Live', 'handypay-payments' ) ) : Handypay_UI::badge( 'test' ) );
		$facts[] = array( __( 'HandyPay ID', 'handypay-payments' ), '<span class="hpu-copy"><code class="hpu-mono">' . esc_html( $row['session_id'] ) . '</code>' . Handypay_UI::button( __( 'Copy ID', 'handypay-payments' ), array( 'size' => 'icon', 'variant' => 'ghost', 'icon' => 'copy', 'data-hpu-copy' => $row['session_id'] ) ) . '</span>' );

		echo '<dialog class="hpu-drawer" id="hpp-' . esc_attr( $id ) . '" aria-labelledby="hpp-' . esc_attr( $id ) . '-title"' . ( $open ? ' data-hpp-show' : '' ) . '><div class="hpu-drawer__head"><h2 id="hpp-' . esc_attr( $id ) . '-title">' . esc_html__( 'Payment', 'handypay-payments' ) . '</h2>'
			. Handypay_UI::button( __( 'Close', 'handypay-payments' ), array( 'size' => 'icon', 'variant' => 'ghost', 'icon' => 'x', 'data-hpu-close' => true ) ) . '</div><div class="hpu-drawer__body">'
			. '<div class="hpu-drawer__sum"><span class="hpu-kpi__value">' . Handypay_UI::money_html( $row['amount_cents'], $currency ) . '</span>' . Handypay_UI::badge( Handypay_Payments::state( $row ) ) . '</div>' . self::note( $row ) . '<dl class="hpu-facts">';
		foreach ( $facts as $fact ) {
			echo '<dt>' . esc_html( $fact[0] ) . '</dt><dd>' . $fact[1] . '</dd>';
		}
		echo '</dl></div><div class="hpu-drawer__foot">';
		if ( '' !== $email ) {
			echo Handypay_UI::button( __( 'Email customer', 'handypay-payments' ), array( 'href' => self::mailto( $email ), 'icon' => 'mail' ) );
		}
		$restore = (bool) $row['dismissed_at'];
		echo '<form id="hpp-dismiss-' . esc_attr( $id ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . self::hidden(
			array(
				'action'           => 'handypay_dismiss_payment',
				'payment_id'       => $id,
				'_wpnonce'         => wp_create_nonce( 'handypay_dismiss_' . $id ),
				'_wp_http_referer' => self::url( $here ),
			) + ( $restore ? array( 'restore' => '1' ) : array() )
		) . Handypay_UI::button( $restore ? __( 'Restore', 'handypay-payments' ) : __( 'Dismiss', 'handypay-payments' ), array( 'type' => 'submit' ) ) . '</form>';
		if ( self::can_refund( $row ) ) {
			echo Handypay_UI::button( $back ? __( 'Refund more', 'handypay-payments' ) : __( 'Refund', 'handypay-payments' ), array( 'data-hpu-open' => 'hpp-refund-' . $id, 'icon' => 'undo' ) );
		}
		echo '</div></dialog>';
	}

	/** What a state means, where the word alone does not say what to do. */
	private static function note( array $row ) {
		$notes = array(
			'pending'  => __( 'The customer opened the payment page and has not paid yet. There is nothing to do: this changes by itself when they pay or the page closes.', 'handypay-payments' ),
			'expired'  => __( 'The customer opened the payment page and left without paying. No money was taken.', 'handypay-payments' ),
			'failed'   => __( 'The payment did not go through and no money was taken. The customer can try again, for example with another card.', 'handypay-payments' ),
			/* translators: %s: address of the Disputes screen */
			'disputed' => sprintf( __( 'The customer asked their bank to take this payment back, so it cannot be refunded here. <a class="hpu-link" href="%s">See what to do</a>', 'handypay-payments' ), esc_url( admin_url( 'admin.php?page=' . Handypay_Admin_Disputes::MENU_SLUG ) ) ),
			'dispute_lost' => __( 'The bank decided for the customer. The money went back to them.', 'handypay-payments' ),
		);
		$html = isset( $notes[ $row['status'] ] ) ? Handypay_UI::notice( in_array( $row['status'], array( 'disputed', 'dispute_lost' ), true ) ? 'warning' : 'info', $notes[ $row['status'] ] ) : '';
		if ( 'paid' === $row['status'] && ! self::same_mode( $row ) ) {
			$html .= Handypay_UI::notice( 'info', (int) $row['livemode'] ? __( 'This is a live payment and the website is in test mode. Go live to refund it.', 'handypay-payments' ) : __( 'This is a test payment and the website is live. Turn on test mode to refund it.', 'handypay-payments' ) );
		}
		return $html;
	}

	private function refund_dialog( array $row, array $typed, array $here ) {
		$id     = (int) $row['id'];
		$left   = Handypay_Payments::refundable( $row );
		$max    = number_format( $left / 100, 2, '.', '' );
		$error  = (string) ( $typed['error'] ?? '' );
		$amount = ! empty( $typed['amount_error'] );
		$who    = $row['customer_email'] ? $row['customer_email'] : __( 'the customer', 'handypay-payments' );
		// Focus starts on the title: a key held a little too long must not send money.
		echo '<dialog class="hpu-dialog" id="hpp-refund-' . esc_attr( $id ) . '" aria-labelledby="hpp-refund-' . esc_attr( $id ) . '-title"' . ( $typed ? ' data-hpp-show' : '' ) . '><form class="hpu-dialog__body" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. self::hidden( array( 'action' => 'handypay_refund', 'session_id' => $row['session_id'], 'seen' => (int) $row['amount_refunded_cents'], '_wpnonce' => wp_create_nonce( 'handypay_refund_' . $row['session_id'] ), '_wp_http_referer' => self::url( $here ) ) )
			. '<div><h2 id="hpp-refund-' . esc_attr( $id ) . '-title" tabindex="-1" autofocus>' . esc_html__( 'Refund payment', 'handypay-payments' ) . '</h2>'
			/* translators: 1: amount, 2: email address or "the customer" */
			. '<p class="hpu-muted">' . esc_html( sprintf( __( 'Give money back to %2$s. %1$s is left to refund.', 'handypay-payments' ), Handypay_UI::money( $left, $row['currency'] ) . ' ' . strtoupper( $row['currency'] ), $who ) ) . '</p></div>'
			. ( $error && ! $amount ? Handypay_UI::notice( 'danger', esc_html( $error ) ) : '' )
			. Handypay_UI::field(
				'hpp-amount-' . $id,
				/* translators: %s: currency code */
				sprintf( __( 'Amount in %s', 'handypay-payments' ), strtoupper( $row['currency'] ) ),
				Handypay_UI::input( array( 'id' => 'hpp-amount-' . $id, 'type' => 'number', 'name' => 'amount', 'step' => '0.01', 'min' => '0.01', 'max' => $max, 'required' => true, 'value' => $typed['amount'] ?? $max, 'aria-describedby' => ( $amount ? 'hpp-amount-' . $id . '-error ' : '' ) . 'hpp-amount-' . $id . '-help', 'aria-invalid' => $amount ? 'true' : false ) )
				. ( $amount ? '<p class="hpu-error" role="alert" id="hpp-amount-' . esc_attr( $id ) . '-error">' . esc_html( $error ) . '</p>' : '' ),
				self::paid_with_fees( $row ) ? __( 'Write a smaller amount to give back only a part. The full amount also gives back the HandyPay fee the customer paid.', 'handypay-payments' ) : __( 'Write a smaller amount to give back only a part.', 'handypay-payments' )
			)
			. Handypay_UI::field( 'hpp-reason-' . $id, __( 'Reason (optional)', 'handypay-payments' ), Handypay_UI::select( array( 'id' => 'hpp-reason-' . $id, 'name' => 'reason' ), self::reasons(), $typed['reason'] ?? '' ) )
			. Handypay_UI::notice( 'warning', __( '<strong>A refund cannot be undone.</strong> The money comes out of your HandyPay balance and goes back to the card that paid. That usually takes 5 to 10 working days.', 'handypay-payments' ) )
			. '<div class="hpu-dialog__foot">' . Handypay_UI::button( __( 'Cancel', 'handypay-payments' ), array( 'data-hpu-close' => true ) ) . Handypay_UI::button( __( 'Refund', 'handypay-payments' ), array( 'type' => 'submit', 'variant' => 'danger' ) ) . '</div></form></dialog>';
	}

	/** Opens what the address asks for, and the tick boxes. */
	private function script() {
		$words = array(
			/* translators: %d: number of ticked payments */
			'one'  => __( '%d payment selected', 'handypay-payments' ),
			/* translators: %d: number of ticked payments */
			'many' => __( '%d payments selected', 'handypay-payments' ),
		);
		wp_add_inline_script(
			'handypay-ui',
			'( function ( words ) {
	document.querySelectorAll( "[data-hpp-show]" ).forEach( function ( d ) { d.showModal(); } );
	var all = document.querySelector( "[data-hpp-all]" ), form = document.getElementById( "hpp-many" );
	if ( ! all ) { return; }
	var boxes = Array.prototype.slice.call( document.querySelectorAll( "input[form=hpp-many]" ) );
	function show() {
		var n = boxes.filter( function ( b ) { return b.checked; } ).length;
		all.checked = n === boxes.length;
		all.indeterminate = n > 0 && n < boxes.length;
		form.querySelector( "[data-hpp-count]" ).textContent = words[ 1 === n ? "one" : "many" ].replace( "%d", n );
	}
	all.addEventListener( "change", function () { boxes.forEach( function ( b ) { b.checked = all.checked; } ); show(); } );
	boxes.forEach( function ( b ) { b.addEventListener( "change", show ); } );
	form.addEventListener( "reset", function () { setTimeout( show, 0 ); } );
	show();
} )( ' . wp_json_encode( $words ) . ' );'
		);
	}

	// phpcs:enable

	// ── Small helpers ───────────────────────────────────────────────────────

	/** Hidden fields, escaped. */
	private static function hidden( array $fields ) {
		$html = '';
		foreach ( $fields as $name => $value ) {
			$html .= '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		return $html;
	}

	/** What a payment was for, as plain text. */
	public static function name( array $row ) {
		return $row['description'] ? $row['description'] : __( 'Payment', 'handypay-payments' );
	}

	/** Cents given back. Older rows only carry the status. */
	private static function given_back( array $row ) {
		$back = (int) $row['amount_refunded_cents'];
		return 'refunded' === $row['status'] && ! $back ? (int) $row['amount_cents'] : $back;
	}

	/** Cents the customer paid when they also paid HandyPay's fee, otherwise 0. The row itself keeps the price. */
	private static function paid_with_fees( array $row ) {
		$meta = json_decode( (string) $row['metadata'], true );
		return is_array( $meta ) && ! empty( $meta['pass_fees'] ) ? (int) ( $meta['customer_paid_cents'] ?? 0 ) : 0;
	}

	/** Name of the payment button with this id. */
	private static function button_name( $link_id ) {
		static $names = array();
		if ( ! isset( $names[ $link_id ] ) ) {
			$link              = Handypay_Links_Db::find( $link_id );
			$names[ $link_id ] = $link ? $link['name'] : '';
		}
		return '' !== $names[ $link_id ] ? $names[ $link_id ] : __( 'A deleted button', 'handypay-payments' );
	}

	/** The button a payment came from, as escaped markup. */
	private static function button_link( array $row ) {
		$link_id = (int) $row['link_id'];
		if ( ! $link_id ) {
			return esc_html__( 'A button placed on a page', 'handypay-payments' );
		}
		return '<a class="hpu-link" href="' . esc_url( admin_url( 'admin.php?page=' . Handypay_Admin_Links::MENU_SLUG . '&action=edit&id=' . $link_id ) ) . '">' . esc_html( self::button_name( $link_id ) ) . '</a>';
	}

	/** Live and test payments can only be refunded with the key of their own mode. */
	private static function same_mode( array $row ) {
		return ( Handypay_Settings::is_test_mode() ? 0 : 1 ) === (int) $row['livemode'];
	}

	/** HandyPay refuses refunds of disputed payments, so only paid ones have the button. */
	private static function can_refund( array $row ) {
		return 'paid' === $row['status'] && self::same_mode( $row ) && Handypay_Payments::refundable( $row ) > 0;
	}

	/** The reasons HandyPay accepts. */
	private static function reasons() {
		return array(
			''                      => __( 'No reason', 'handypay-payments' ),
			'requested_by_customer' => __( 'The customer asked for it', 'handypay-payments' ),
			'duplicate'             => __( 'The customer paid twice', 'handypay-payments' ),
			'fraudulent'            => __( 'The payment looks like fraud', 'handypay-payments' ),
		);
	}

	/** The list the form was sent from, or the plain list. */
	private static function back() {
		$back = wp_get_referer();
		return $back ? $back : self::url();
	}

	// ── Dismiss and restore ─────────────────────────────────────────────────

	/** Hide payments from the list, or bring them back: one row, or all ticked ones. */
	public function handle_dismiss() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		if ( ! empty( $_POST['many'] ) ) {
			check_admin_referer( 'handypay_dismiss_many' );
			$ids = isset( $_POST['payment_ids'] ) ? array_unique( array_filter( array_map( 'absint', (array) wp_unslash( $_POST['payment_ids'] ) ) ) ) : array();
		} else {
			$id = isset( $_POST['payment_id'] ) ? absint( wp_unslash( $_POST['payment_id'] ) ) : 0;
			check_admin_referer( 'handypay_dismiss_' . $id );
			$ids = array( $id );
		}
		$restore = ! empty( $_POST['restore'] );
		$done    = 0;
		foreach ( $ids as $id ) {
			$done += (int) Handypay_Db::set_dismissed( $id, ! $restore );
		}
		if ( ! $done ) {
			Handypay_UI::flash( $ids ? __( 'Nothing changed: the payment was not found.', 'handypay-payments' ) : __( 'Tick at least one payment first.', 'handypay-payments' ), 'error' );
		} elseif ( $restore ) {
			/* translators: %s: number of payments */
			Handypay_UI::flash( sprintf( _n( '%s payment restored', '%s payments restored', $done, 'handypay-payments' ), number_format_i18n( $done ) ) );
		} else {
			/* translators: %s: number of payments */
			Handypay_UI::flash( sprintf( _n( '%s payment dismissed', '%s payments dismissed', $done, 'handypay-payments' ), number_format_i18n( $done ) ) );
		}
		wp_safe_redirect( self::back() );
		exit;
	}

	// ── Refund ──────────────────────────────────────────────────────────────

	/** Send a full or partial refund to HandyPay and record what it says happened. */
	public function handle_refund() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		$session = isset( $_POST['session_id'] ) ? sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) : '';
		check_admin_referer( 'handypay_refund_' . $session );

		$row = $session ? Handypay_Db::find_by_session( $session ) : null;
		if ( ! $row ) {
			Handypay_UI::flash( __( 'That payment is not on this website.', 'handypay-payments' ), 'error' );
			wp_safe_redirect( self::back() );
			exit;
		}
		$typed  = isset( $_POST['amount'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['amount'] ) ) ) : '';
		$reason = isset( $_POST['reason'] ) ? sanitize_key( wp_unslash( $_POST['reason'] ) ) : '';
		$reason = isset( self::reasons()[ $reason ] ) ? $reason : '';

		// Nothing sent: open the same dialog again with what was typed.
		$fail = function ( $error, $amount_error = false ) use ( $row, $typed, $reason ) {
			$keep = array( 'id' => (int) $row['id'], 'reason' => $reason, 'error' => $error, 'amount_error' => $amount_error );
			set_transient( self::TYPED . get_current_user_id(), '' !== $typed ? $keep + array( 'amount' => $typed ) : $keep, 5 * MINUTE_IN_SECONDS );
			wp_safe_redirect( add_query_arg( 'payment', (int) $row['id'], self::back() ) );
			exit;
		};

		// An empty field means "refund the rest", but anything that WAS typed must
		// be a clear positive amount. "10,00", "-5" or "0.001" would otherwise turn
		// into 0, which HandyPay takes as a full refund, and "1,200" into 1.20.
		// Never guess with money.
		$amount_cents = 0;
		if ( '' !== $typed ) {
			$number       = str_replace( ',', '.', $typed );
			$amount_cents = is_numeric( $number ) && ! preg_match( '/,\d{3}$/', $typed ) ? (int) round( (float) $number * 100 ) : 0;
			if ( $amount_cents < 1 ) {
				$fail( __( 'Write the amount like 1200.50, or leave the field empty to refund everything that is left.', 'handypay-payments' ), true );
			}
		}
		if ( ! self::same_mode( $row ) ) {
			$fail( __( 'This payment belongs to the other mode (live or test). Switch the mode first.', 'handypay-payments' ) );
		}

		// One refund of a payment at a time (double click, two tabs).
		$lock = 'refund_' . (int) $row['id'];
		if ( ! Handypay_Db::lock( $lock, 30 ) ) {
			$fail( __( 'A refund for this payment is already being processed. Wait half a minute and check the payment before you try again.', 'handypay-payments' ) );
		}
		$stop = function ( $error, $amount_error = false ) use ( $lock, $fail ) {
			Handypay_Db::unlock( $lock );
			$fail( $error, $amount_error );
		};

		// Read again: a refund may have finished while this one waited for its turn.
		$row       = Handypay_Db::find_by_session( $session );
		$already   = (int) ( $row['amount_refunded_cents'] ?? 0 );
		$remaining = Handypay_Payments::refundable( $row );
		if ( 'paid' !== $row['status'] || $remaining <= 0 ) {
			$stop( __( 'There is nothing left to refund on this payment.', 'handypay-payments' ) );
		}
		// A form is good for one refund: the same one sent twice must not pay twice.
		if ( isset( $_POST['seen'] ) && absint( wp_unslash( $_POST['seen'] ) ) !== $already ) {
			/* translators: %s: amount */
			$stop( sprintf( __( 'This payment was refunded in part since you opened this form. %s is left now: check the amount before you send it again.', 'handypay-payments' ), Handypay_UI::money( $remaining, $row['currency'] ) ) );
		}
		if ( $amount_cents > $remaining ) {
			/* translators: %s: amount */
			$stop( sprintf( __( 'That is more than the %s left to refund.', 'handypay-payments' ), Handypay_UI::money( $remaining, $row['currency'] ) ), true );
		}

		if ( $amount_cents === $remaining && self::paid_with_fees( $row ) ) {
			$amount_cents = 0; // everything: without an amount HandyPay also returns the fee the customer paid
		}

		$client = new Handypay_Api_Client();
		if ( ! $client->is_configured() ) {
			$stop( __( 'Connect HandyPay in Settings before you refund.', 'handypay-payments' ) );
		}
		$resp = $client->create_refund(
			array(
				'session_id'      => $session,
				'amount_cents'    => $amount_cents,
				'reason'          => $reason,
				// Deterministic per (session, amount, prior refunds): a retried or
				// duplicated request replays the SAME refund instead of a new one.
				'idempotency_key' => hash( 'sha256', $session . '|' . $amount_cents . '|' . $already ),
			)
		);
		if ( is_wp_error( $resp ) ) {
			$data = $resp->get_error_data();
			if ( 'http_request_failed' === $resp->get_error_code() || ( is_array( $data ) && ( $data['status'] ?? 0 ) >= 500 ) ) {
				// Nobody knows whether it went through. The lock stays until it runs out.
				$fail( __( 'HandyPay did not answer, so this refund may or may not have gone through. Look for it in the HandyPay portal before you try again.', 'handypay-payments' ) );
			}
			/* translators: %s: reason given by HandyPay */
			$stop( sprintf( __( 'HandyPay did not make this refund: %s', 'handypay-payments' ), $resp->get_error_message() ) );
		}

		// A failed refund must not touch the ledger; the API's status is the truth.
		$status = isset( $resp['status'] ) ? (string) $resp['status'] : '';
		if ( 'failed' === $status || 'canceled' === $status ) {
			$stop( __( 'The refund did not go through and nothing was recorded. Try again, or refund it in the HandyPay portal.', 'handypay-payments' ) );
		}

		// Trust the API's answer over our own input: if the backend clamped or
		// adjusted the amount, the local ledger must reflect what actually happened.
		$applied    = isset( $resp['amount_cents'] ) && is_numeric( $resp['amount_cents'] ) ? (int) $resp['amount_cents'] : ( $amount_cents > 0 ? $amount_cents : $remaining );
		$refunded   = min( (int) $row['amount_cents'], $already + max( 0, $applied ) );
		$new_status = $refunded >= (int) $row['amount_cents'] ? 'refunded' : 'paid';
		Handypay_Db::update_status_by_session( $session, $new_status, array( 'amount_refunded_cents' => $refunded ) );
		Handypay_Db::unlock( $lock );

		$sum = Handypay_UI::money( $applied, $row['currency'] ) . ' ' . strtoupper( $row['currency'] );
		Handypay_UI::flash(
			'pending' === $status
				/* translators: %s: amount */
				? sprintf( __( 'Refund of %s sent. It completes shortly.', 'handypay-payments' ), $sum )
				/* translators: %s: amount */
				: sprintf( __( 'Refunded %s', 'handypay-payments' ), $sum )
		);
		wp_safe_redirect( self::back() );
		exit;
	}

	// ── CSV ─────────────────────────────────────────────────────────────────

	/** The payments the filters show, all of them, newest first. */
	public function handle_export() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		check_admin_referer( 'handypay_export_payments' );
		// Payments made while the file is written would shift the batches.
		$filter = array( 'until' => current_time( 'mysql', true ) ) + self::filter( self::asked() );
		self::send_csv(
			'handypay-payments',
			array(
				/* translators: %s: time zone */
				sprintf( __( 'Date (%s)', 'handypay-payments' ), wp_timezone_string() ),
				__( 'Payment', 'handypay-payments' ),
				__( 'Customer', 'handypay-payments' ),
				__( 'Status', 'handypay-payments' ),
				__( 'Mode', 'handypay-payments' ),
				__( 'Currency', 'handypay-payments' ),
				__( 'Amount', 'handypay-payments' ),
				__( 'Refunded', 'handypay-payments' ),
				__( 'Payment button', 'handypay-payments' ),
				__( 'HandyPay ID', 'handypay-payments' ),
			),
			function ( $offset, $limit ) use ( $filter ) {
				$lines = array();
				foreach ( Handypay_Payments::rows( $filter, $limit, $offset ) as $row ) {
					$lines[] = array(
						self::csv_time( $row['created_at'] ),
						self::name( $row ),
						(string) $row['customer_email'],
						Handypay_UI::state_label( Handypay_Payments::state( $row ) ),
						(int) $row['livemode'] ? __( 'Live', 'handypay-payments' ) : __( 'Test', 'handypay-payments' ),
						strtoupper( $row['currency'] ),
						number_format( (int) $row['amount_cents'] / 100, 2, '.', '' ),
						number_format( self::given_back( $row ) / 100, 2, '.', '' ),
						(int) $row['link_id'] ? self::button_name( (int) $row['link_id'] ) : '',
						$row['session_id'],
					);
				}
				return $lines;
			}
		);
	}

	/** A database time in the site's time zone, in a form spreadsheets understand. */
	public static function csv_time( $utc ) {
		return wp_date( 'Y-m-d H:i:s', strtotime( $utc . ' UTC' ) );
	}

	/**
	 * Send a CSV file in batches, so a long list does not fill the memory, and stop.
	 *
	 * @param string   $name  File name without the date.
	 * @param array    $head  Column titles.
	 * @param callable $batch Gets an offset and a limit; fewer lines than the limit end the file.
	 */
	public static function send_csv( $name, array $head, callable $batch ) {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . $name . '-' . Handypay_Payments::day() . '.csv' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- lets Excel read accents.
		$write  = function ( $line ) use ( $out ) {
			fputcsv( $out, array_map( array( __CLASS__, 'csv_safe' ), $line ), ',', '"', '' );
		};
		$offset = 0;
		$write( $head );
		do {
			$lines = $batch( $offset, 500 );
			array_walk( $lines, $write );
			flush();
			$offset += 500;
		} while ( 500 === count( $lines ) );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * Neutralize spreadsheet formula injection: customer-supplied text starting
	 * with = + - @ (or a tab/CR) executes as a formula when the merchant opens
	 * the export in Excel/Sheets. A leading apostrophe forces plain text.
	 */
	private static function csv_safe( $value ) {
		$value = (string) $value;
		return '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ? "'" . $value : $value;
	}
}
