<?php
/**
 * Customers: the people who paid on this website, by email address.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Admin_Customers {

	const MENU_SLUG = 'handypay-customers';
	const PER_PAGE  = 25;

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 20 );
		add_action( 'admin_post_handypay_export_customers', array( $this, 'handle_export' ) );
	}

	public function register_menu() {
		add_submenu_page( Handypay_Settings::PARENT_SLUG, __( 'HandyPay customers', 'handypay-payments' ), __( 'Customers', 'handypay-payments' ), 'manage_options', self::MENU_SLUG, array( $this, 'render_page' ) );
	}

	/** Address of this screen. @param array $args s, customer (an email address), paged. */
	public static function url( array $args = array() ) {
		return add_query_arg( array_map( 'rawurlencode', array_filter( $args, 'strlen' ) ), admin_url( 'admin.php?page=' . self::MENU_SLUG ) );
	}

	private static function asked( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- who to show.
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
	}

	/** Dismissing a payment only tidies the Payments list, so a customer keeps all of theirs here. */
	private static function filter( $search ) {
		return array( 'dismissed' => null, 'search' => $search, 'search_in' => 'email' );
	}

	// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Handypay_UI returns escaped markup; everything else is escaped where it is printed.

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$email = self::asked( 'customer' );
		if ( '' !== $email ) {
			$this->customer( $email );
			return;
		}
		$search = self::asked( 's' );
		$filter = self::filter( $search );
		$total  = Handypay_Payments::count_customers( $filter );
		$page   = min( max( 1, absint( self::asked( 'paged' ) ) ), max( 1, (int) ceil( $total / self::PER_PAGE ) ) );
		$people = $total ? Handypay_Payments::customers( $filter, self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE ) : array();
		$export = add_query_arg( array( 's' => rawurlencode( $search ), '_wpnonce' => wp_create_nonce( 'handypay_export_customers' ) ), admin_url( 'admin-post.php?action=handypay_export_customers' ) );

		Handypay_UI::page_start(
			__( 'Customers', 'handypay-payments' ),
			__( 'People who paid on this website. Those from all your channels are in the <a href="https://merchant.handypay.me/dashboard/customers" target="_blank" rel="noopener">HandyPay portal</a>.', 'handypay-payments' ),
			$total ? Handypay_UI::button( __( 'Export CSV', 'handypay-payments' ), array( 'href' => $export, 'icon' => 'download' ) ) : ''
		);
		$unknown = self::without_email();
		if ( ! $total && '' === $search ) {
			echo '<section class="hpu-card">' . Handypay_UI::empty_state(
				'customers',
				Handypay_Settings::is_test_mode() ? __( 'No test customers yet', 'handypay-payments' ) : __( 'No customers yet', 'handypay-payments' ),
				$unknown ? __( 'You have payments, but nobody left an email address. Ask for the email on your payment buttons to see who paid.', 'handypay-payments' ) : __( 'When someone pays and leaves an email address, they appear here with everything they paid.', 'handypay-payments' ),
				Handypay_UI::button( __( 'Payment buttons', 'handypay-payments' ), array( 'href' => admin_url( 'admin.php?page=' . Handypay_Admin_Links::MENU_SLUG ), 'variant' => 'primary' ) )
			) . '</section>';
			Handypay_UI::page_end();
			return;
		}

		/* translators: %s: number of customers */
		echo '<div class="hpu-stack"><div class="hpu-toolbar"><span class="hpu-muted">' . esc_html( sprintf( _n( '%s customer', '%s customers', $total, 'handypay-payments' ), number_format_i18n( $total ) ) ) . '</span>'
			. '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( self::MENU_SLUG ) . '"><div class="hpu-search">' . Handypay_UI::icon( 'search' )
			. '<label class="hpu-sr" for="hpc-search">' . esc_html__( 'Search by email', 'handypay-payments' ) . '</label>' . Handypay_UI::input( array( 'id' => 'hpc-search', 'type' => 'search', 'name' => 's', 'value' => $search, 'placeholder' => __( 'Search by email', 'handypay-payments' ) ) ) . '</div></form></div>';
		if ( $people ) {
			echo '<div class="hpu-tablewrap"><table class="hpu-table"><thead><tr><th>' . esc_html__( 'Customer', 'handypay-payments' ) . '</th><th class="is-end">' . esc_html__( 'Payments', 'handypay-payments' ) . '</th><th>' . esc_html__( 'First payment', 'handypay-payments' ) . '</th><th>' . esc_html__( 'Last payment', 'handypay-payments' ) . '</th><th class="is-end">' . esc_html__( 'Paid, after refunds', 'handypay-payments' ) . '</th></tr></thead><tbody>';
			foreach ( $people as $person ) {
				$totals = array();
				foreach ( $person['totals'] as $currency => $cents ) {
					$totals[] = Handypay_UI::money_html( $cents, $currency );
				}
				echo '<tr><td><a class="hpu-rowlink hpu-wrap" href="' . esc_url( self::url( array( 'customer' => $person['email'] ) ) ) . '">' . esc_html( $person['email'] ) . '</a></td>'
					. '<td class="is-end" data-label="' . esc_attr__( 'Payments', 'handypay-payments' ) . '"><span class="hpu-num">' . esc_html( number_format_i18n( $person['count'] ) ) . '</span></td>'
					. '<td data-label="' . esc_attr__( 'First payment', 'handypay-payments' ) . '">' . esc_html( Handypay_UI::when( $person['first'], false ) ) . '</td>'
					. '<td data-label="' . esc_attr__( 'Last payment', 'handypay-payments' ) . '">' . esc_html( Handypay_UI::when( $person['last'], false ) ) . '</td>'
					. '<td class="is-end" data-label="' . esc_attr__( 'Paid, after refunds', 'handypay-payments' ) . '"><span>' . implode( '<br>', $totals ) . '</span></td></tr>';
			}
			echo '</tbody></table></div>' . Handypay_UI::pager( $page, self::PER_PAGE, $total, self::url( array( 's' => $search ) ) );
		} else {
			echo '<section class="hpu-card">' . Handypay_UI::empty_state( 'search', __( 'No customers found', 'handypay-payments' ), __( 'Nobody who paid has an email address like that.', 'handypay-payments' ), Handypay_UI::button( __( 'Show all customers', 'handypay-payments' ), array( 'href' => self::url() ) ) ) . '</section>';
		}
		if ( $unknown ) {
			/* translators: %s: number of payments */
			echo '<p class="hpu-muted">' . esc_html( sprintf( _n( '%s payment came without an email address, so the person who made it is not listed here.', '%s payments came without an email address, so the people who made them are not listed here.', $unknown, 'handypay-payments' ), number_format_i18n( $unknown ) ) ) . '</p>';
		}
		echo '</div>';
		Handypay_UI::page_end();
	}

	/** One customer: what they paid, and every payment they started. */
	private function customer( $email ) {
		$mine   = array( 'email' => $email, 'dismissed' => null );
		$totals = Handypay_Payments::totals( $mine );
		$count  = Handypay_Payments::count( $mine );
		$back   = array( self::url(), __( 'Customers', 'handypay-payments' ) );
		if ( ! $count ) {
			Handypay_UI::page_start( __( 'Customer', 'handypay-payments' ), '', '', array( 'back' => $back ) );
			echo '<section class="hpu-card">' . Handypay_UI::empty_state( 'customers', __( 'Nobody with this email address', 'handypay-payments' ), Handypay_Settings::is_test_mode() ? __( 'There is no test payment from them. The website is in test mode, so live customers are not shown.', 'handypay-payments' ) : __( 'There is no payment from them on this website.', 'handypay-payments' ), Handypay_UI::button( __( 'Show all customers', 'handypay-payments' ), array( 'href' => self::url() ) ) ) . '</section>';
			Handypay_UI::page_end();
			return;
		}
		$paid = Handypay_Payments::customers( $mine, 1 );
		$paid = reset( $paid );
		$page = min( max( 1, absint( self::asked( 'paged' ) ) ), (int) ceil( $count / self::PER_PAGE ) );
		$rows = Handypay_Payments::rows( $mine, self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE );
		Handypay_UI::page_start(
			$email,
			/* translators: 1: date, 2: date */
			$paid ? esc_html( sprintf( __( 'First payment %1$s, last payment %2$s.', 'handypay-payments' ), Handypay_UI::when( $paid['first'], false ), Handypay_UI::when( $paid['last'], false ) ) ) : __( 'Has not finished a payment yet.', 'handypay-payments' ),
			Handypay_UI::button( __( 'Copy email', 'handypay-payments' ), array( 'icon' => 'copy', 'data-hpu-copy' => $email ) ) . Handypay_UI::button( __( 'Email customer', 'handypay-payments' ), array( 'icon' => 'mail', 'href' => Handypay_Admin_Payments::mailto( $email ) ) ),
			array( 'back' => $back )
		);
		if ( $totals ) {
			echo '<div class="hpu-kpis">';
			foreach ( $totals as $currency => $t ) {
				/* translators: %s: number of payments */
				$sub = sprintf( _n( '%s payment', '%s payments', $t['count'], 'handypay-payments' ), number_format_i18n( $t['count'] ) );
				/* translators: %s: amount */
				$sub .= $t['returned'] ? ', ' . sprintf( __( '%s refunded', 'handypay-payments' ), Handypay_UI::money( $t['returned'], $currency ) ) : '';
				/* translators: %s: currency code */
				echo '<div class="hpu-card hpu-kpi"><div class="hpu-kpi__label">' . esc_html( sprintf( __( 'Paid in %s, after refunds', 'handypay-payments' ), $currency ) ) . '</div><div class="hpu-kpi__value">' . esc_html( Handypay_UI::money( $t['net'], $currency ) ) . '</div><div class="hpu-kpi__sub">' . esc_html( $sub ) . '</div></div>';
			}
			echo '</div>';
		}
		echo '<section class="hpu-stack"><div class="hpu-toolbar"><h2 class="hpu-h2">' . esc_html__( 'Payments', 'handypay-payments' ) . '</h2><div class="hpu-actions">'
			. Handypay_UI::button( __( 'Export CSV', 'handypay-payments' ), array( 'href' => Handypay_Admin_Payments::export_url( array( 'email' => $email ) ), 'size' => 'sm', 'icon' => 'download' ) )
			. Handypay_UI::button( __( 'Open in Payments', 'handypay-payments' ), array( 'href' => Handypay_Admin_Payments::url( array( 'email' => $email ) ), 'size' => 'sm' ) ) . '</div></div>'
			. '<div class="hpu-tablewrap"><table class="hpu-table"><thead><tr><th>' . esc_html__( 'Payment', 'handypay-payments' ) . '</th><th>' . esc_html__( 'Status', 'handypay-payments' ) . '</th><th>' . esc_html__( 'Date', 'handypay-payments' ) . '</th><th class="is-end">' . esc_html__( 'Amount', 'handypay-payments' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><td><a class="hpu-rowlink" href="' . esc_url( Handypay_Admin_Payments::url( array( 'email' => $email, 'payment' => $row['id'] ) ) ) . '">' . esc_html( Handypay_Admin_Payments::name( $row ) ) . '</a></td>'
				. '<td data-label="' . esc_attr__( 'Status', 'handypay-payments' ) . '">' . Handypay_UI::badge( Handypay_Payments::state( $row ) ) . '</td>'
				. '<td data-label="' . esc_attr__( 'Date', 'handypay-payments' ) . '"><span class="hpu-num">' . esc_html( Handypay_UI::when( $row['created_at'] ) ) . '</span></td>'
				. '<td class="is-end" data-label="' . esc_attr__( 'Amount', 'handypay-payments' ) . '">' . Handypay_UI::money_html( $row['amount_cents'], $row['currency'] ) . '</td></tr>';
		}
		echo '</tbody></table></div>' . Handypay_UI::pager( $page, self::PER_PAGE, $count, self::url( array( 'customer' => $email ) ) ) . '</section>';
		Handypay_UI::page_end();
	}

	// phpcs:enable

	/** Payments that came in without an email address. */
	private static function without_email() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table; its name comes from $wpdb.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Handypay_Db::table_name() . " WHERE livemode = %d AND (customer_email IS NULL OR customer_email = '') AND " . Handypay_Payments::TAKEN, Handypay_Settings::is_test_mode() ? 0 : 1 ) );
	}

	/** The customers the search shows, all of them, with one column of totals per currency. */
	public function handle_export() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		check_admin_referer( 'handypay_export_customers' );
		$filter     = array( 'until' => current_time( 'mysql', true ) ) + self::filter( self::asked( 's' ) );
		$currencies = array_keys( Handypay_Payments::totals( $filter ) );
		$mode       = Handypay_Settings::is_test_mode() ? __( 'Test', 'handypay-payments' ) : __( 'Live', 'handypay-payments' );
		$head       = array( __( 'Customer', 'handypay-payments' ), __( 'Payments', 'handypay-payments' ), __( 'First payment', 'handypay-payments' ), __( 'Last payment', 'handypay-payments' ), __( 'Mode', 'handypay-payments' ) );
		foreach ( $currencies as $currency ) {
			/* translators: %s: currency code */
			$head[] = sprintf( __( 'Paid in %s, after refunds', 'handypay-payments' ), $currency );
		}
		Handypay_Admin_Payments::send_csv(
			'handypay-customers',
			$head,
			function ( $offset, $limit ) use ( $filter, $currencies, $mode ) {
				$lines = array();
				foreach ( Handypay_Payments::customers( $filter, $limit, $offset ) as $person ) {
					$line = array( $person['email'], $person['count'], Handypay_Admin_Payments::csv_time( $person['first'] ), Handypay_Admin_Payments::csv_time( $person['last'] ), $mode );
					foreach ( $currencies as $currency ) {
						$line[] = number_format( ( $person['totals'][ $currency ] ?? 0 ) / 100, 2, '.', '' );
					}
					$lines[] = $line;
				}
				return $lines;
			}
		);
	}
}
