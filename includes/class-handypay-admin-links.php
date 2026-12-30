<?php
/**
 * HandyPay > Payment buttons: the list, the form with its preview, and the
 * screen to share a button (link, QR code, shortcode, email, WhatsApp).
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Admin_Links {

	const MENU_SLUG = 'handypay-links';
	const PER_PAGE  = 25;

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 15 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ), 20 );
		add_action( 'admin_post_handypay_save_link', array( $this, 'handle_save' ) );
		add_action( 'admin_post_handypay_delete_link', array( $this, 'handle_delete' ) );
		add_action( 'admin_post_handypay_toggle_link', array( $this, 'handle_toggle' ) );
		add_action( 'admin_post_handypay_duplicate_link', array( $this, 'handle_duplicate' ) );
	}

	public function register_menu() {
		add_submenu_page(
			Handypay_Settings::PARENT_SLUG,
			__( 'Payment buttons', 'handypay-payments' ),
			__( 'Payment buttons', 'handypay-payments' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_page' )
		);
	}

	private static function view() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which view is open.
		return isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
	}

	public function assets() {
		if ( self::MENU_SLUG !== Handypay_App_Shell::current_page() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( 'share' === self::view() ) {
			wp_enqueue_script( 'handypay-qr', HANDYPAY_PLUGIN_URL . 'assets/js/handypay-qr.js', array(), HANDYPAY_VERSION, true );
		} elseif ( in_array( self::view(), array( 'new', 'edit' ), true ) ) {
			wp_enqueue_script( 'handypay-link-form', HANDYPAY_PLUGIN_URL . 'assets/js/handypay-link-form.js', array(), HANDYPAY_VERSION, true );
		}
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$view = self::view();
		if ( ! in_array( $view, array( 'new', 'edit', 'share' ), true ) ) {
			$this->render_list();
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which button to show.
		$row = 'new' === $view ? array() : Handypay_Links_Db::find( isset( $_GET['id'] ) ? (int) $_GET['id'] : 0 );
		if ( null === $row ) {
			Handypay_UI::page_start( __( 'Payment button', 'handypay-payments' ), '', '', array( 'back' => self::back() ) );
			echo '<section class="hpu-card">' . Handypay_UI::empty_state( 'button', __( 'This button does not exist', 'handypay-payments' ), __( 'It may have been deleted. The other buttons are in the list.', 'handypay-payments' ), Handypay_UI::button( __( 'See all buttons', 'handypay-payments' ), array( 'href' => self::url() ) ) ) . '</section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Handypay_UI returns escaped markup.
			Handypay_UI::page_end();
		} elseif ( 'share' === $view ) {
			$this->render_share( $row );
		} else {
			$this->render_form( $row );
		}
	}

	// ── Addresses ───────────────────────────────────────────────────────────

	/** Address customers pay at. */
	public static function public_url( $slug ) {
		// Plain permalinks have no address rules, so /handypay/pay/... would be "not found".
		if ( '' === (string) get_option( 'permalink_structure' ) ) {
			return home_url( '/?' . Handypay_Link_Page::QUERY_VAR . '=' . str_replace( '%', '%25', $slug ) );
		}
		return home_url( '/handypay/pay/' . $slug );
	}

	/** An address of this screen. */
	private static function url( $view = '', $id = 0 ) {
		return admin_url( 'admin.php?page=' . self::MENU_SLUG . ( $view ? '&action=' . $view : '' ) . ( $id ? '&id=' . (int) $id : '' ) );
	}

	/** Address that does something to one button. */
	private static function do_url( $what, $id ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=handypay_' . $what . '_link&id=' . (int) $id ), 'handypay_' . $what . '_link_' . (int) $id );
	}

	private static function back() {
		return array( self::url(), __( 'Payment buttons', 'handypay-payments' ) );
	}

	private static function shortcode( array $row ) {
		return '[handypay_pay link="' . $row['slug'] . '"]';
	}

	/** "J$2,500.00 JMD", or what customers can choose from, as text for customers. */
	private static function price( array $row ) {
		$currency = strtoupper( (string) $row['currency'] );
		$price    = Handypay_UI::money( empty( $row['custom_amount'] ) ? $row['amount_cents'] : $row['min_cents'], $currency ) . ' ' . $currency;
		if ( ! empty( $row['custom_amount'] ) ) {
			/* translators: %s: smallest amount with currency */
			$price = sprintf( __( 'Any amount from %s', 'handypay-payments' ), $price );
		}
		/* translators: %s: price */
		return empty( $row['pass_fees'] ) ? $price : sprintf( __( '%s, plus a processing fee', 'handypay-payments' ), $price );
	}

	// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Handypay_UI returns escaped markup; everything else is escaped where it is printed.

	// ── List ────────────────────────────────────────────────────────────────

	private function render_list() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- which rows to show.
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$state  = isset( $_GET['state'] ) ? sanitize_key( wp_unslash( $_GET['state'] ) ) : '';
		$page   = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$state  = in_array( $state, array( 'active', 'done' ), true ) ? $state : '';
		$counts = Handypay_Links_Db::counts( $search );
		$total  = $counts[ '' === $state ? 'all' : $state ];
		$page   = min( $page, max( 1, (int) ceil( $total / self::PER_PAGE ) ) );
		$rows   = Handypay_Links_Db::rows( $state, $search, self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE );
		$new    = Handypay_UI::button( __( 'New payment button', 'handypay-payments' ), array( 'href' => self::url( 'new' ), 'variant' => 'primary', 'icon' => 'plus' ) );
		$any    = $counts['all'] || '' !== $search;

		Handypay_UI::page_start( __( 'Payment buttons', 'handypay-payments' ), __( 'One button for each thing you sell. Share its link or QR code, or put it on a page.', 'handypay-payments' ), $any ? $new : '' );
		if ( ! $any ) {
			echo '<section class="hpu-card">' . Handypay_UI::empty_state( 'button', __( 'No payment buttons yet', 'handypay-payments' ), __( 'Give it a name and a price. You get a link, a QR code and a shortcode to use anywhere.', 'handypay-payments' ), $new ) . '</section>';
			Handypay_UI::page_end();
			return;
		}

		$at   = function ( $to ) use ( $search ) {
			return add_query_arg( array_filter( array( 'state' => $to, 's' => rawurlencode( $search ) ), 'strlen' ), self::url() );
		};
		$tabs = array(
			''       => array( __( 'All', 'handypay-payments' ), $at( '' ), $counts['all'] ),
			'active' => array( __( 'Active', 'handypay-payments' ), $at( 'active' ), $counts['active'] ),
			'done'   => array( __( 'Off or used up', 'handypay-payments' ), $at( 'done' ), $counts['done'] ),
		);
		echo '<div class="hpu-stack"><div class="hpu-toolbar">' . Handypay_UI::tabs( $tabs, $state, __( 'Which buttons', 'handypay-payments' ) )
			. '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" role="search"><input type="hidden" name="page" value="' . esc_attr( self::MENU_SLUG ) . '">'
			. ( '' !== $state ? '<input type="hidden" name="state" value="' . esc_attr( $state ) . '">' : '' )
			. '<label class="hpu-sr" for="hpu-links-search">' . esc_html__( 'Search buttons', 'handypay-payments' ) . '</label><span class="hpu-search">' . Handypay_UI::icon( 'search' )
			. Handypay_UI::input( array( 'type' => 'search', 'id' => 'hpu-links-search', 'name' => 's', 'value' => $search, 'placeholder' => __( 'Search by name', 'handypay-payments' ) ) ) . '</span></form></div>';

		if ( ! $rows ) {
			$text = '' !== $search
				/* translators: %s: what was searched for */
				? sprintf( __( 'Nothing matches "%s" here. Try another word or another tab.', 'handypay-payments' ), $search )
				: ( 'active' === $state ? __( 'Every button is off, used up or past its date.', 'handypay-payments' ) : __( 'Customers can pay with all your buttons.', 'handypay-payments' ) );
			echo '<section class="hpu-card">' . Handypay_UI::empty_state( 'search', __( 'No buttons here', 'handypay-payments' ), $text, Handypay_UI::button( __( 'Show all buttons', 'handypay-payments' ), array( 'href' => self::url() ) ) ) . '</section></div>';
			Handypay_UI::page_end();
			return;
		}

		echo '<div class="hpu-tablewrap"><table class="hpu-table"><thead><tr><th>' . esc_html__( 'Name', 'handypay-payments' ) . '</th><th>' . esc_html__( 'Price', 'handypay-payments' ) . '</th><th>' . esc_html__( 'Times paid', 'handypay-payments' ) . '</th><th>' . esc_html__( 'State', 'handypay-payments' ) . '</th><th class="is-end">' . esc_html__( 'Link', 'handypay-payments' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$this->list_row( $row );
		}
		echo '</tbody></table></div>' . ( $total > self::PER_PAGE ? Handypay_UI::pager( $page, self::PER_PAGE, $total, $at( $state ) ) : '' ) . '</div>';
		Handypay_UI::page_end();
	}

	private function list_row( array $row ) {
		$id  = (int) $row['id'];
		$url = self::public_url( $row['slug'] );
		// What a screen reader adds to "Edit" and the others, so ten of them can be told apart.
		$whose   = '<span class="hpu-sr"> ' . esc_html( $row['name'] ) . '</span>';
		$actions = array(
			'<a href="' . esc_url( self::url( 'edit', $id ) ) . '">' . esc_html__( 'Edit', 'handypay-payments' ) . $whose . '</a>',
			'<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open', 'handypay-payments' ) . $whose . '<span class="hpu-sr"> ' . esc_html__( '(opens in a new tab)', 'handypay-payments' ) . '</span></a>',
			'<button type="button" data-hpu-copy="' . esc_attr( self::shortcode( $row ) ) . '">' . esc_html__( 'Copy shortcode', 'handypay-payments' ) . $whose . '</button>',
			'<a href="' . esc_url( self::do_url( 'duplicate', $id ) ) . '">' . esc_html__( 'Duplicate', 'handypay-payments' ) . $whose . '</a>',
			'<a href="' . esc_url( self::do_url( 'toggle', $id ) ) . '">' . ( empty( $row['active'] ) ? esc_html__( 'Turn on', 'handypay-payments' ) : esc_html__( 'Turn off', 'handypay-payments' ) ) . $whose . '</a>',
			'<a class="is-danger" href="' . esc_url( self::do_url( 'delete', $id ) ) . '" data-hpu-danger data-hpu-confirm-title="' . esc_attr__( 'Delete this button?', 'handypay-payments' ) . '" data-hpu-confirm-ok="' . esc_attr__( 'Delete button', 'handypay-payments' ) . '" data-hpu-confirm="'
				/* translators: %s: button name */
				. esc_attr( sprintf( __( '"%s" stops working everywhere: its link, its QR code and pages it is on. This cannot be undone. Payments already made are kept.', 'handypay-payments' ), $row['name'] ) ) . '">' . esc_html__( 'Delete', 'handypay-payments' ) . $whose . '</a>',
		);
		$limit = empty( $row['reusable'] ) ? 1 : (int) $row['max_uses'];
		/* translators: 1: times paid, 2: times it can be paid */
		$uses  = $limit ? sprintf( __( '%1$s of %2$s', 'handypay-payments' ), number_format_i18n( $row['use_count'] ), number_format_i18n( $limit ) ) : number_format_i18n( $row['use_count'] );
		$uses  = '<span class="hpu-num">' . esc_html( $uses ) . '</span>';
		if ( (int) $row['use_count'] > 0 ) {
			$uses = '<a class="hpu-rowlink" href="' . esc_url( admin_url( 'admin.php?page=' . Handypay_Admin_Payments::MENU_SLUG . '&link=' . $id ) ) . '">' . $uses . '<span class="hpu-sr"> ' . esc_html__( 'See these payments', 'handypay-payments' ) . '</span></a>';
		}
		$until = '';
		if ( ! empty( $row['expires_at'] ) ) {
			/* translators: %s: date */
			$until = '<span class="hpu-table__sub">' . esc_html( sprintf( __( 'Until %s', 'handypay-payments' ), Handypay_UI::when( $row['expires_at'], false ) ) ) . '</span>';
		}

		echo '<tr><td><div><a class="hpu-rowlink" href="' . esc_url( self::url( 'edit', $id ) ) . '">' . esc_html( $row['name'] ) . '</a><div class="hpu-rowactions">' . implode( '', $actions ) . '</div></div></td>'
			. '<td data-label="' . esc_attr__( 'Price', 'handypay-payments' ) . '"><span>' . ( empty( $row['custom_amount'] )
				? Handypay_UI::money_html( $row['amount_cents'], $row['currency'] )
				/* translators: %s: smallest amount */
				: esc_html__( 'Customer chooses', 'handypay-payments' ) . '<span class="hpu-table__sub">' . sprintf( esc_html__( 'from %s', 'handypay-payments' ), Handypay_UI::money_html( $row['min_cents'], $row['currency'] ) ) . '</span>' )
			. ( empty( $row['pass_fees'] ) ? '' : '<span class="hpu-table__sub">' . esc_html__( 'plus the HandyPay fee', 'handypay-payments' ) . '</span>' ) . '</span></td>'
			. '<td data-label="' . esc_attr__( 'Times paid', 'handypay-payments' ) . '">' . $uses . '</td>'
			. '<td data-label="' . esc_attr__( 'State', 'handypay-payments' ) . '"><span>' . Handypay_UI::badge( Handypay_Links_Db::status( $row ) ) . $until . '</span></td>'
			. '<td class="is-end" data-label="' . esc_attr__( 'Link', 'handypay-payments' ) . '"><div class="hpu-table__actions">'
			. Handypay_UI::button( __( 'Copy link', 'handypay-payments' ), array( 'size' => 'sm', 'data-hpu-copy' => $url ) )
			. Handypay_UI::button( __( 'Share', 'handypay-payments' ), array( 'size' => 'sm', 'href' => self::url( 'share', $id ) ) ) . '</div></td></tr>';
	}

	// ── Share ───────────────────────────────────────────────────────────────

	private function render_share( array $row ) {
		$id     = (int) $row['id'];
		$url    = self::public_url( $row['slug'] );
		$price  = self::price( $row );
		$status = Handypay_Links_Db::status( $row );
		/* translators: 1: what is sold, 2: link */
		$text = sprintf( __( 'You can pay for "%1$s" here: %2$s', 'handypay-payments' ), $row['name'], $url );
		/* translators: %s: site name */
		$subject = sprintf( __( 'Payment to %s', 'handypay-payments' ), get_bloginfo( 'name' ) );

		Handypay_UI::page_start(
			$row['name'],
			'active' === $status ? __( 'Ready to share. Send the link, print the QR code or put the button on a page.', 'handypay-payments' ) : __( 'Everything you need to share this button.', 'handypay-payments' ),
			Handypay_UI::button( __( 'Edit', 'handypay-payments' ), array( 'href' => self::url( 'edit', $id ), 'icon' => 'edit' ) )
				. Handypay_UI::button( __( 'New payment button', 'handypay-payments' ), array( 'href' => self::url( 'new' ), 'icon' => 'plus' ) ),
			array( 'back' => self::back(), 'badge' => Handypay_UI::badge( $status ), 'narrow' => true )
		);
		if ( 'active' !== $status ) {
			$why = array(
				'inactive' => __( 'This button is off, so nobody can pay with it yet.', 'handypay-payments' ),
				'used_up'  => __( 'This button has been paid as often as you allowed. Edit it to take more payments.', 'handypay-payments' ),
				'expired'  => __( 'The last day to pay with this button has passed. Edit it to pick a later one.', 'handypay-payments' ),
			);
			echo Handypay_UI::notice( 'warning', esc_html( $why[ $status ] ), 'inactive' === $status
				? Handypay_UI::button( __( 'Turn on', 'handypay-payments' ), array( 'size' => 'sm', 'href' => self::do_url( 'toggle', $id ) ) )
				: Handypay_UI::button( __( 'Edit', 'handypay-payments' ), array( 'size' => 'sm', 'href' => self::url( 'edit', $id ) ) ) );
		}

		$copy = function ( $field, $label, $value, $help ) {
			return Handypay_UI::field( $field, $label, '<div class="hpu-inputrow">' . Handypay_UI::input( array( 'id' => $field, 'value' => $value, 'readonly' => true, 'aria-describedby' => $field . '-help' ) )
				. Handypay_UI::button( __( 'Copy', 'handypay-payments' ), array( 'icon' => 'copy', 'data-hpu-copy' => $value, 'aria-label' => __( 'Copy', 'handypay-payments' ) . ': ' . $label ) ) . '</div>', $help );
		};
		echo '<div class="hpu-cols hpu-cols--even hpu-share"><section class="hpu-card hpu-noprint"><div class="hpu-card__head"><h2>' . esc_html__( 'Send or publish', 'handypay-payments' ) . '</h2></div><div class="hpu-card__body hpu-stack">'
			. $copy( 'hpu-share-link', __( 'Link', 'handypay-payments' ), $url, __( 'For messages, emails, invoices and social media.', 'handypay-payments' ) )
			. '<div class="hpu-actions">' . Handypay_UI::button( __( 'Open page', 'handypay-payments' ), array( 'href' => $url, 'new_tab' => true, 'icon' => 'external', 'size' => 'sm' ) )
			. Handypay_UI::button( __( 'Email', 'handypay-payments' ), array( 'href' => 'mailto:?subject=' . rawurlencode( $subject ) . '&body=' . rawurlencode( $text ), 'icon' => 'mail', 'size' => 'sm' ) )
			. Handypay_UI::button( __( 'WhatsApp', 'handypay-payments' ), array( 'href' => 'https://wa.me/?text=' . rawurlencode( $text ), 'new_tab' => true, 'icon' => 'message', 'size' => 'sm' ) ) . '</div>'
			. $copy( 'hpu-share-code', __( 'Shortcode', 'handypay-payments' ), self::shortcode( $row ), empty( $row['custom_amount'] )
				? __( 'Paste it into any page or post of this website. Customers go straight to checkout.', 'handypay-payments' )
				: __( 'Paste it into any page or post of this website. The button opens the payment page, where customers choose the amount.', 'handypay-payments' ) )
			. '</div></section>'
			. '<section class="hpu-card"><div class="hpu-card__head hpu-noprint"><h2>' . esc_html__( 'QR code', 'handypay-payments' ) . '</h2></div><div class="hpu-card__body hpu-stack">'
			. '<div class="hpu-poster"><p class="hpu-poster__who">' . esc_html( get_bloginfo( 'name' ) ) . '</p>'
			. '<div class="hpu-poster__qr" data-handypay-qr="' . esc_attr( $url ) . '" data-label="' . esc_attr__( 'QR code that opens the payment page', 'handypay-payments' ) . '" data-too-long="' . esc_attr__( 'This link is too long for a QR code. Give the button a shorter link ending.', 'handypay-payments' ) . '"></div>'
			. '<p class="hpu-poster__what">' . esc_html( $row['name'] ) . '</p><p class="hpu-poster__price">' . esc_html( $price ) . '</p><p class="hpu-muted">' . esc_html__( 'Scan with your phone camera to pay', 'handypay-payments' ) . '</p></div>'
			. '<div class="hpu-actions hpu-poster__actions hpu-noprint" data-handypay-qr-file="' . esc_attr( 'qr-' . rawurldecode( $row['slug'] ) ) . '">'
			. Handypay_UI::button( __( 'Print', 'handypay-payments' ), array( 'icon' => 'print', 'data-hpu-print' => true ) )
			. Handypay_UI::button( __( 'PNG', 'handypay-payments' ), array( 'icon' => 'download', 'data-handypay-qr-save' => 'png', 'aria-label' => __( 'Download the QR code as PNG', 'handypay-payments' ) ) )
			. Handypay_UI::button( __( 'SVG', 'handypay-payments' ), array( 'icon' => 'download', 'data-handypay-qr-save' => 'svg', 'aria-label' => __( 'Download the QR code as SVG', 'handypay-payments' ) ) ) . '</div></div></section></div>';
		Handypay_UI::page_end();
	}

	// ── Form ────────────────────────────────────────────────────────────────

	/** Where a form that could not be saved waits for its page: what was typed, and the problems. */
	private static function draft_key() {
		return 'handypay_link_draft_' . get_current_user_id();
	}

	/** The form fields of a stored button. */
	private static function fields_of( array $row ) {
		$row   += array( 'name' => '', 'slug' => '', 'description' => '', 'currency' => Handypay_Settings::default_currency(), 'amount_cents' => 0, 'custom_amount' => 0, 'min_cents' => 0, 'quick_amounts' => '', 'reusable' => 1, 'max_uses' => 0, 'expires_at' => '', 'active' => 1, 'require_email' => 0, 'pass_fees' => 0, 'button_text' => '', 'button_bg' => '', 'button_text_color' => '', 'button_hover_bg' => '', 'button_radius' => '' );
		$typed  = function ( $cents ) {
			return (int) $cents > 0 ? number_format( $cents / 100, 2, '.', '' ) : '';
		};
		$custom = ! empty( $row['custom_amount'] );
		return array(
			'amount'     => $custom ? '' : $typed( $row['amount_cents'] ),
			'suggested'  => $custom ? $typed( $row['amount_cents'] ) : '',
			'min'        => $typed( $row['min_cents'] ),
			'quick'      => array_map( $typed, Handypay_Links_Db::quick_amounts( $row ) ),
			'times'      => empty( $row['reusable'] ) ? 'once' : ( (int) $row['max_uses'] ? 'limited' : 'always' ),
			'max_uses'   => (int) $row['max_uses'] && ! empty( $row['reusable'] ) ? (string) (int) $row['max_uses'] : '',
			'expires_at' => $row['expires_at'] ? wp_date( 'Y-m-d\TH:i', strtotime( $row['expires_at'] . ' UTC' ) ) : '',
		) + $row;
	}

	private function render_form( array $row ) {
		$id     = (int) ( $row['id'] ?? 0 );
		$f      = self::fields_of( $row );
		$errors = array();
		$draft  = get_transient( self::draft_key() );
		if ( is_array( $draft ) && $id === $draft['id'] ) {
			delete_transient( self::draft_key() );
			$f      = $draft['fields'] + $f;
			$errors = $draft['errors'];
		}
		// A label, its control, help and error tied together.
		$field = function ( $key, $label, $control, $help = '', $class = '' ) use ( $errors ) {
			$about = trim( ( $help ? "hpu-$key-help " : '' ) . ( isset( $errors[ $key ] ) ? "hpu-$key-error" : '' ) );
			return Handypay_UI::field(
				"hpu-$key",
				$label,
				$control( array( 'id' => "hpu-$key", 'aria-describedby' => $about ? $about : null, 'aria-invalid' => isset( $errors[ $key ] ) ? 'true' : null ) )
					. ( isset( $errors[ $key ] ) ? '<p class="hpu-error" id="' . esc_attr( "hpu-$key-error" ) . '">' . esc_html( $errors[ $key ] ) . '</p>' : '' ),
				$help,
				$class
			);
		};
		$input = function ( $key, $label, $help = '', array $more = array(), $class = '' ) use ( $field, $f ) {
			return $field(
				$key,
				$label,
				function ( $attrs ) use ( $key, $more, $f ) {
					return Handypay_UI::input( $attrs + $more + array( 'name' => $key, 'value' => (string) $f[ $key ] ) );
				},
				$help,
				$class
			);
		};
		$money  = array( 'inputmode' => 'decimal', 'autocomplete' => 'off', 'placeholder' => '0.00' );
		$public = explode( '|', self::public_url( '|' ) )[0];
		// The real payment page of the stored button; the script keeps it in step with the form.
		$preview = Handypay_Link_Page::preview( self::fields_of( $row ) );

		Handypay_UI::page_start(
			$id ? __( 'Edit payment button', 'handypay-payments' ) : __( 'New payment button', 'handypay-payments' ),
			$id ? __( 'Changes count from the next payment on. Its link and QR code stay the same.', 'handypay-payments' ) : __( 'Only a name and a price are needed. You can change everything later.', 'handypay-payments' ),
			$id ? Handypay_UI::button( __( 'Share', 'handypay-payments' ), array( 'href' => self::url( 'share', $id ), 'icon' => 'qr' ) ) : '',
			array( 'back' => self::back(), 'badge' => $id ? Handypay_UI::badge( Handypay_Links_Db::status( $row ) ) : '' )
		);
		if ( $errors ) {
			echo Handypay_UI::notice( 'danger', isset( $errors['save'] ) ? esc_html( $errors['save'] ) : esc_html__( 'The button was not saved. Correct the marked fields and save again.', 'handypay-payments' ) );
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="hpu-cols hpu-linkform">';
		wp_nonce_field( 'handypay_save_link' );
		echo '<input type="hidden" name="action" value="handypay_save_link"><input type="hidden" name="id" value="' . (int) $id . '"><div class="hpu-stack">';

		// What you sell.
		$currencies = Handypay_Settings::currencies() + array( $f['currency'] => $f['currency'] ); // or one the list no longer offers
		echo $this->section_start( __( 'What you sell', 'handypay-payments' ) )
			. $input( 'name', __( 'Name', 'handypay-payments' ), __( 'Customers see it on the payment page and at checkout.', 'handypay-payments' ), array( 'required' => true, 'maxlength' => 191, 'placeholder' => __( 'For example: Haircut', 'handypay-payments' ) ), 'is-wide' )
			. $field( 'description', __( 'Description (optional)', 'handypay-payments' ), function ( $attrs ) use ( $f ) {
				return '<textarea class="hpu-input" name="description" rows="3"' . Handypay_UI::attrs( $attrs ) . '>' . esc_textarea( (string) $f['description'] ) . '</textarea>';
			}, __( 'Shown under the name on the payment page.', 'handypay-payments' ), 'is-wide' )
			. $this->choices( 'custom_amount', __( 'How the price is set', 'handypay-payments' ), $f['custom_amount'] ? '1' : '0', array( '0' => array( __( 'Fixed price', 'handypay-payments' ), '' ), '1' => array( __( 'The customer chooses the amount', 'handypay-payments' ), __( 'For tips, donations and paying off a balance.', 'handypay-payments' ) ) ) )
			. $input( 'amount', __( 'Price', 'handypay-payments' ), '', $money, 'is-fixed' )
			. $input( 'min', __( 'Smallest amount', 'handypay-payments' ), '', $money, 'is-custom' )
			. $field( 'currency', __( 'Currency', 'handypay-payments' ), function ( $attrs ) use ( $f, $currencies ) {
				return Handypay_UI::select( $attrs + array( 'name' => 'currency' ), $currencies, $f['currency'] );
			} )
			. $input( 'suggested', __( 'Suggested amount (optional)', 'handypay-payments' ), __( 'Already filled in when the page opens. Customers can change it.', 'handypay-payments' ), $money, 'is-wide is-custom' );
		echo '<fieldset class="hpu-field is-wide is-custom"><legend class="hpu-label">' . esc_html__( 'Quick amounts (optional)', 'handypay-payments' ) . '</legend><div class="hpu-quick">';
		for ( $i = 0; $i < 4; $i++ ) {
			/* translators: %d: 1 to 4 */
			echo Handypay_UI::input( $money + array( 'name' => 'quick[]', 'value' => (string) ( $f['quick'][ $i ] ?? '' ), 'aria-label' => sprintf( __( 'Quick amount %d', 'handypay-payments' ), $i + 1 ), 'aria-describedby' => 'hpu-quick-help', 'aria-invalid' => isset( $errors['quick'] ) ? 'true' : null ) );
		}
		echo '</div>' . ( isset( $errors['quick'] ) ? '<p class="hpu-error">' . esc_html( $errors['quick'] ) . '</p>' : '' ) . '<p class="hpu-help" id="hpu-quick-help">' . esc_html__( 'Up to four buttons customers can tap instead of typing.', 'handypay-payments' ) . '</p></fieldset></div></section>';

		// How often.
		echo $this->section_start( __( 'How often it can be paid', 'handypay-payments' ) )
			. $this->choices( 'times', __( 'Number of payments', 'handypay-payments' ), $f['times'], array(
				'always'  => array( __( 'As often as customers like', 'handypay-payments' ), '' ),
				'once'    => array( __( 'Once', 'handypay-payments' ), __( 'For one customer, like an invoice or a deposit.', 'handypay-payments' ) ),
				'limited' => array( __( 'Up to a number of times', 'handypay-payments' ), __( 'For a limited number of tickets or places.', 'handypay-payments' ) ),
			) )
			. $input( 'max_uses', __( 'Number of times', 'handypay-payments' ), '', array( 'type' => 'number', 'min' => 1, 'step' => 1 ), 'is-limited' )
			. $input( 'expires_at', __( 'Last day to pay (optional)', 'handypay-payments' ), sprintf( /* translators: %s: time zone of the site */ __( 'In the time zone of this website: %s.', 'handypay-payments' ), wp_timezone_string() ), array( 'type' => 'datetime-local' ), 'is-wide' )
			. '<div class="is-wide">' . Handypay_UI::checkbox( array( 'name' => 'active', 'checked' => ! empty( $f['active'] ) ), __( 'Customers can pay with this button', 'handypay-payments' ), __( 'Take this off to pause the button without deleting it.', 'handypay-payments' ) ) . '</div></div></section>';

		// At checkout.
		echo $this->section_start( __( 'At checkout', 'handypay-payments' ) )
			. $this->choices( 'pass_fees', __( 'Who pays the HandyPay fee', 'handypay-payments' ), $f['pass_fees'] ? '1' : '0', array(
				'0' => array( __( 'I do', 'handypay-payments' ), __( 'Customers pay your price. The fee comes out of what you receive.', 'handypay-payments' ) ),
				'1' => array( __( 'My customer', 'handypay-payments' ), __( 'The fee is added at checkout as a line of its own. You receive your full price.', 'handypay-payments' ) ),
			) )
			. '<div class="is-wide">' . Handypay_UI::checkbox( array( 'name' => 'require_email', 'checked' => ! empty( $f['require_email'] ) ), __( 'Ask for an email on the payment page', 'handypay-payments' ), __( 'You then see it in Payments even when the customer does not finish. A button placed on your own page skips this question.', 'handypay-payments' ) ) . '</div></div></section>';

		// Look and link, closed until needed.
		$own   = '' . $f['button_text'] . $f['button_bg'] . $f['button_text_color'] . $f['button_hover_bg'] . $f['button_radius'];
		$bad   = array_intersect_key( $errors, array_flip( array( 'button_bg', 'button_text_color', 'button_hover_bg' ) ) );
		$color = function ( $key, $label, $fallback ) use ( $field, $f ) {
			$default = (string) Handypay_Settings::get( $key, $fallback );
			return $field( $key, $label, function ( $attrs ) use ( $key, $label, $default, $f ) {
				$value = (string) $f[ $key ];
				return '<div class="hpu-inputrow hpu-color"><input type="color" value="' . esc_attr( sanitize_hex_color( $value ) && 7 === strlen( $value ) ? $value : ( 7 === strlen( $default ) ? $default : '#000000' ) ) . '" data-color-for="' . esc_attr( "hpu-$key" ) . '" aria-label="'
					/* translators: %s: name of the colour setting */
					. esc_attr( sprintf( __( 'Pick: %s', 'handypay-payments' ), $label ) ) . '">' . Handypay_UI::input( $attrs + array( 'name' => $key, 'value' => $value, 'placeholder' => $default, 'maxlength' => 32 ) ) . '</div>';
			} );
		};
		echo '<details class="hpu-card hpu-more"' . ( '' !== $own || $bad ? ' open' : '' ) . '><summary><h2>' . esc_html__( 'Look', 'handypay-payments' ) . '</h2><span class="hpu-muted">' . esc_html__( 'Text and colours', 'handypay-payments' ) . '</span></summary><div class="hpu-card__body hpu-formgrid"><p class="hpu-help is-wide">'
			. esc_html__( 'Empty fields use the look from Settings.', 'handypay-payments' ) . '</p>'
			. $input( 'button_text', __( 'Button text', 'handypay-payments' ), '', array( 'maxlength' => 191, 'placeholder' => (string) Handypay_Settings::get( 'button_text', '' ) ), 'is-wide' )
			. $color( 'button_bg', __( 'Button colour', 'handypay-payments' ), '#11ac35' ) . $color( 'button_text_color', __( 'Text colour', 'handypay-payments' ), '#ffffff' ) . $color( 'button_hover_bg', __( 'Colour under the mouse', 'handypay-payments' ), '#0b8e2a' )
			. $input( 'button_radius', __( 'Round corners, 0 to 40', 'handypay-payments' ), '', array( 'type' => 'number', 'min' => 0, 'max' => 40, 'placeholder' => (string) (int) Handypay_Settings::get( 'button_radius', 10 ) ) ) . '</div></details>';
		echo '<details class="hpu-card hpu-more"' . ( isset( $errors['slug'] ) ? ' open' : '' ) . '><summary><h2>' . esc_html__( 'Link', 'handypay-payments' ) . '</h2><span class="hpu-muted">' . esc_html__( 'Choose how it ends', 'handypay-payments' ) . '</span></summary><div class="hpu-card__body hpu-formgrid">'
			. $input( 'slug', __( 'Link ending', 'handypay-payments' ), esc_html( $public ) . '<strong>' . esc_html( $f['slug'] ? $f['slug'] : '...' ) . '</strong>. ' . ( $id
				? esc_html__( 'If you change it, links, QR codes and page buttons you already shared stop working.', 'handypay-payments' )
				: esc_html__( 'Leave it empty for one that is hard to guess.', 'handypay-payments' ) ), array( 'maxlength' => 60 ), 'is-wide' ) . '</div></details></div>';

		// Save and preview.
		$look = array(
			'symbols' => array(),
			'point'   => $GLOBALS['wp_locale']->number_format['decimal_point'],
			'comma'   => $GLOBALS['wp_locale']->number_format['thousands_sep'],
			/* translators: %s: smallest amount with currency */
			'min'     => __( '%s or more', 'handypay-payments' ),
			'name'    => __( 'Name of your button', 'handypay-payments' ),
		);
		foreach ( array_keys( $currencies ) as $code ) {
			$look['symbols'][ $code ] = Handypay_Settings::currency_symbol( $code );
		}
		// htmlspecialchars() and not esc_attr(): the page's own &lt; must survive being an attribute.
		echo '<aside class="hpu-stack hpu-linkform__side"><div class="hpu-actions">' . Handypay_UI::button( $id ? __( 'Save changes', 'handypay-payments' ) : __( 'Create button', 'handypay-payments' ), array( 'type' => 'submit', 'variant' => 'primary' ) )
			. Handypay_UI::button( __( 'Cancel', 'handypay-payments' ), array( 'href' => self::url() ) ) . '</div><section class="hpu-card"><div class="hpu-card__head"><h2>' . esc_html__( 'What customers see', 'handypay-payments' ) . '</h2></div><div class="hpu-card__body">'
			. '<iframe class="hpu-preview" title="' . esc_attr__( 'Preview of the payment page', 'handypay-payments' ) . '" tabindex="-1" inert sandbox="allow-same-origin" srcdoc="' . htmlspecialchars( $preview, ENT_QUOTES, 'UTF-8' ) . '" data-handypay-preview-of="' . esc_attr( wp_json_encode( $look ) ) . '"></iframe></div></section></aside></form>';
		Handypay_UI::page_end();
	}

	private function section_start( $title ) {
		return '<section class="hpu-card"><div class="hpu-card__head"><h2>' . esc_html( $title ) . '</h2></div><div class="hpu-card__body hpu-formgrid">';
	}

	/** Radio buttons with an explanation each. @param array $options value => array( label, help ). */
	private function choices( $name, $label, $current, array $options ) {
		$html = '<fieldset class="hpu-field is-wide"><legend class="hpu-label">' . esc_html( $label ) . '</legend>';
		foreach ( $options as $value => $option ) {
			$html .= Handypay_UI::checkbox( array( 'type' => 'radio', 'name' => $name, 'value' => (string) $value, 'checked' => (string) $value === (string) $current ), $option[0], $option[1] );
		}
		return $html . '</fieldset>';
	}
	// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped

	// ── Saving ──────────────────────────────────────────────────────────────

	public function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		check_admin_referer( 'handypay_save_link' );

		$text = function ( $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above.
			return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		};
		$id = (int) $text( 'id' );
		$f  = array();
		foreach ( array( 'name', 'custom_amount', 'amount', 'min', 'suggested', 'currency', 'times', 'max_uses', 'expires_at', 'active', 'pass_fees', 'require_email', 'button_text', 'button_bg', 'button_text_color', 'button_hover_bg', 'button_radius' ) as $key ) {
			$f[ $key ] = $text( $key );
		}
		// Not as text: that takes the %xx out of a link with an emoji or letters of another alphabet.
		$f['slug']        = isset( $_POST['slug'] ) && is_string( $_POST['slug'] ) ? sanitize_title( wp_unslash( $_POST['slug'] ) ) : '';
		$f['description'] = isset( $_POST['description'] ) && is_string( $_POST['description'] ) ? wp_kses_post( wp_unslash( $_POST['description'] ) ) : '';
		$f['quick']       = isset( $_POST['quick'] ) && is_array( $_POST['quick'] ) ? array_values( array_filter( array_map( 'sanitize_text_field', wp_unslash( $_POST['quick'] ) ), 'strlen' ) ) : array();

		$stored = $id ? Handypay_Links_Db::find( $id ) : null;
		if ( $id && ! $stored ) {
			Handypay_UI::flash( __( 'This button was deleted in the meantime.', 'handypay-payments' ), 'error' );
			wp_safe_redirect( self::url() );
			exit;
		}

		$expires = '' !== $f['expires_at'] ? date_create_immutable( $f['expires_at'], wp_timezone() ) : null;
		$data    = array(
			'amount_cents'  => Handypay_Links_Db::parse_amount( $f['custom_amount'] ? $f['suggested'] : $f['amount'] ),
			'min_cents'     => Handypay_Links_Db::parse_amount( $f['min'] ),
			'quick_amounts' => implode( ',', array_map( array( 'Handypay_Links_Db', 'parse_amount' ), $f['quick'] ) ),
			'reusable'      => 'once' !== $f['times'],
			'max_uses'      => 'limited' === $f['times'] ? ( (int) $f['max_uses'] > 0 ? (int) $f['max_uses'] : -1 ) : 0,
			'expires_at'    => $expires ? $expires->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ) : $f['expires_at'],
		) + $f;
		$known   = Handypay_Settings::currency_codes();
		$result  = in_array( $f['currency'], $known, true ) || ( $stored && $f['currency'] === $stored['currency'] )
			? ( $id ? Handypay_Links_Db::update( $id, $data ) : Handypay_Links_Db::insert( $data ) )
			: new WP_Error( 'currency', __( 'Pick a currency from the list.', 'handypay-payments' ) );

		if ( is_wp_error( $result ) ) {
			$errors = array();
			foreach ( $result->get_error_codes() as $code ) {
				$errors[ $code ] = $result->get_error_message( $code );
			}
			set_transient( self::draft_key(), array( 'id' => $id, 'fields' => $f, 'errors' => $errors ), 5 * MINUTE_IN_SECONDS );
			wp_safe_redirect( $id ? self::url( 'edit', $id ) : self::url( 'new' ) );
			exit;
		}
		Handypay_UI::flash( $id ? __( 'Changes saved.', 'handypay-payments' ) : __( 'Button created.', 'handypay-payments' ) );
		wp_safe_redirect( self::url( 'share', $id ? $id : (int) $result ) );
		exit;
	}

	// ── One-click actions ───────────────────────────────────────────────────

	/** Check the request and find its button, or go back to the list. */
	private static function requested( $what ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		$id = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0;
		check_admin_referer( 'handypay_' . $what . '_link_' . $id );
		$row = Handypay_Links_Db::find( $id );
		if ( ! $row ) {
			self::done( __( 'This button was already deleted.', 'handypay-payments' ), 'error' );
		}
		return $row;
	}

	/** Say what happened and return to where the click came from: the same tab, search and page of the list. */
	private static function done( $message, $type = 'success', $to = '' ) {
		Handypay_UI::flash( $message, $type );
		$from = (string) wp_get_referer();
		wp_safe_redirect( $to ? $to : ( false !== strpos( $from, 'page=' . self::MENU_SLUG ) ? $from : self::url() ) );
		exit;
	}

	public function handle_delete() {
		$row = self::requested( 'delete' );
		if ( ! Handypay_Links_Db::delete( $row['id'] ) ) {
			self::done( __( 'The button could not be deleted. Please try again.', 'handypay-payments' ), 'error' );
		}
		/* translators: %s: button name */
		self::done( sprintf( __( '"%s" was deleted.', 'handypay-payments' ), $row['name'] ) );
	}

	public function handle_toggle() {
		$row = self::requested( 'toggle' );
		$on  = empty( $row['active'] );
		if ( ! Handypay_Links_Db::set_active( $row['id'], $on ) ) {
			self::done( __( 'The button could not be changed. Please try again.', 'handypay-payments' ), 'error' );
		}
		$said = $on
			/* translators: %s: button name */
			? __( '"%s" is on. Customers can pay.', 'handypay-payments' )
			/* translators: %s: button name */
			: __( '"%s" is off. Nobody can pay with it until you turn it on.', 'handypay-payments' );
		self::done( sprintf( $said, $row['name'] ) );
	}

	public function handle_duplicate() {
		$row  = self::requested( 'duplicate' );
		$copy = Handypay_Links_Db::duplicate( $row );
		if ( is_wp_error( $copy ) ) {
			self::done( $copy->get_error_message(), 'error' );
		}
		self::done( __( 'Copy made, with a link of its own. Change what is different and save.', 'handypay-payments' ), 'success', self::url( 'edit', $copy ) );
	}
}
