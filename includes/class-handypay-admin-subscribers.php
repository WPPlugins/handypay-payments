<?php
/**
 * Subscribers: every subscription of the HandyPay account, wherever it was sold.
 *
 * The list is read from HandyPay page by page. An account may read 60 times a
 * minute, and this site's checkouts need some of that, so a page is kept for a
 * minute and the names of customers and plans for a day.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Admin_Subscribers {

	const MENU_SLUG = 'handypay-subscribers';
	const ACTION    = 'handypay_subscriber';
	const PER_PAGE  = 25;
	const PLANS_URL = 'https://merchant.handypay.me/dashboard/subscriptions';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 20 );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	public function register_menu() {
		add_submenu_page( Handypay_Dashboard::MENU_SLUG, __( 'HandyPay subscribers', 'handypay-payments' ), __( 'Subscribers', 'handypay-payments' ), 'manage_options', self::MENU_SLUG, array( $this, 'render_page' ) );
	}

	// ── Where we are ────────────────────────────────────────────────────────

	/** Tab, in HandyPay's own word for the state => label. */
	private static function tabs() {
		return array(
			'active'   => __( 'Active', 'handypay-payments' ),
			'trialing' => __( 'Trial', 'handypay-payments' ),
			'past_due' => __( 'Past due', 'handypay-payments' ),
			'canceled' => __( 'Cancelled', 'handypay-payments' ),
			'all'      => __( 'All', 'handypay-payments' ),
		);
	}

	/**
	 * The open tab, and the marks of the pages up to this one, so that Previous
	 * works: HandyPay itself only knows how to go forward.
	 *
	 * @return array{0:string,1:array<int,string>}
	 */
	private static function view( array $from ) {
		$tab   = isset( $from['status'] ) && is_string( $from['status'] ) ? sanitize_key( $from['status'] ) : '';
		$marks = isset( $from['after'] ) && is_string( $from['after'] ) ? preg_replace( '/[^\w=+\/.:,-]/', '', $from['after'] ) : '';
		return array( isset( self::tabs()[ $tab ] ) ? $tab : 'active', array_values( array_filter( explode( ',', $marks ) ) ) );
	}

	private static function url( $tab, array $marks = array() ) {
		$args = array( 'page' => self::MENU_SLUG, 'status' => $tab );
		if ( $marks ) {
			$args['after'] = rawurlencode( implode( ',', $marks ) );
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	// ── Reading from HandyPay ───────────────────────────────────────────────

	/** Name of a stored value. Another key is another account or mode, so it gets its own. */
	private static function store( $what ) {
		return 'handypay_subs_' . $what . '_' . substr( md5( Handypay_Settings::active_api_key() ), 0, 12 );
	}

	/**
	 * One page of the list.
	 *
	 * @param string $mark Where it starts: the last subscription of the page before, or HandyPay's own page mark.
	 * @return array{rows:array<int,array>,next:string,at:int}|WP_Error
	 */
	private static function page( $tab, $mark ) {
		$kept = get_transient( self::store( 'pages' ) );
		$kept = array_filter( is_array( $kept ) ? $kept : array(), function ( $page ) { return $page['at'] > time() - MINUTE_IN_SECONDS; } );
		$slot = $tab . '|' . $mark;
		if ( isset( $kept[ $slot ] ) ) {
			return $kept[ $slot ];
		}
		$client = new Handypay_Api_Client();
		$args   = array( 'status' => $tab, 'limit' => self::PER_PAGE );
		if ( '' !== $mark ) {
			$args[ 0 === strpos( $mark, 'sub_' ) ? 'starting_after' : 'page' ] = $mark;
		}
		$list = $client->list_subscriptions( $args );
		if ( is_wp_error( $list ) ) {
			return $list;
		}
		if ( ! isset( $list['data'] ) || ! is_array( $list['data'] ) ) {
			return new WP_Error( 'handypay_unreadable', '' );
		}
		$rows    = self::with_names( array_map( array( __CLASS__, 'row' ), array_values( $list['data'] ) ), $client );
		$changed = get_transient( self::store( 'changed' ) );
		foreach ( is_array( $changed ) ? $rows : array() as $i => $row ) {
			$rows[ $i ] = array_merge( $row, $changed[ $row['id'] ] ?? array() );
		}
		$next = '';
		if ( ! empty( $list['has_more'] ) && $rows ) {
			$next = ! empty( $list['next_page'] ) ? (string) $list['next_page'] : $rows[ count( $rows ) - 1 ]['id'];
		}
		$kept[ $slot ] = array( 'rows' => $rows, 'next' => $next, 'at' => time() );
		set_transient( self::store( 'pages' ), $kept, MINUTE_IN_SECONDS );
		return $kept[ $slot ];
	}

	/** What the screen needs of a subscription. */
	private static function row( array $sub ) {
		$meta  = is_array( $sub['metadata'] ?? null ) ? $sub['metadata'] : array();
		$order = self::order( (int) ( $meta['wc_order_id'] ?? 0 ), (string) $sub['id'] );
		return array(
			'id'        => (string) $sub['id'],
			'customer'  => (string) ( $sub['customer'] ?? '' ),
			// Sales from a WooCommerce store carry the buyer with them.
			'name'      => $order ? trim( $order->get_formatted_billing_full_name() ) : (string) ( $meta['customer_name'] ?? '' ),
			'email'     => $order ? $order->get_billing_email() : (string) ( $meta['customer_email'] ?? '' ),
			'plan_id'   => (string) ( $sub['items'][0]['product_id'] ?? '' ),
			'plan'      => $order ? Handypay_WC_Subscription::record( $order )['product_name'] : '',
			'order'     => $order ? $order->get_order_number() : '',
			'order_url' => $order ? $order->get_edit_order_url() : '',
			'amount'    => isset( $sub['amount'] ) ? (int) $sub['amount'] : null,
			'currency'  => (string) ( $sub['currency'] ?? '' ),
			'every'     => self::every( (string) ( $sub['interval'] ?? '' ), (int) ( $sub['interval_count'] ?? 1 ) ),
			'started'   => (int) ( $sub['created'] ?? 0 ),
			// Customers and plans kept on HandyPay's side cannot be looked up by a merchant.
			'elsewhere' => 'platform' === ( $meta['handypay_hosted_on'] ?? '' ),
		) + self::state( $sub );
	}

	/** The part of a row that cancelling and resuming change. */
	private static function state( array $sub ) {
		$until  = (int) ( $sub['current_period_end'] ?? 0 );
		$ends   = (int) ( $sub['cancel_at'] ?? 0 );
		$at_end = ! empty( $sub['cancel_at_period_end'] );
		$status = (string) ( $sub['status'] ?? '' );
		if ( in_array( $status, array( 'canceled', 'incomplete_expired' ), true ) ) {
			// A cancellation asked for in March that took effect in April ended in April.
			$ends = $ends && $ends <= time() ? $ends : (int) ( $sub['canceled_at'] ?? 0 );
		} elseif ( ! $ends && $at_end ) {
			$ends = $until;
		}
		return array( 'status' => $status, 'ends' => $ends, 'at_end' => $at_end, 'until' => $until, 'trial_end' => (int) ( $sub['trial_end'] ?? 0 ) );
	}

	/** The WooCommerce order of this website a subscription was sold with, or null. */
	private static function order( $order_id, $subscription_id ) {
		if ( ! $order_id || ! class_exists( 'Handypay_WC_Subscription' ) ) {
			return null;
		}
		$order = wc_get_order( $order_id );
		return $order instanceof WC_Order && $subscription_id === (string) $order->get_meta( Handypay_WC_Subscription::META_ID ) ? $order : null;
	}

	/** Names for the ids HandyPay sends. What it does not say stays empty. */
	private static function with_names( array $rows, Handypay_Api_Client $client ) {
		$people = array();
		$plans  = array();
		foreach ( $rows as $row ) {
			if ( ! $row['elsewhere'] && $row['customer'] && '' === $row['name'] . $row['email'] ) {
				$people[] = $row['customer'];
			}
			if ( ! $row['elsewhere'] && $row['plan_id'] && '' === $row['plan'] ) {
				$plans[] = $row['plan_id'];
			}
		}
		$people = $people ? self::people( $people, $client ) : array();
		$plans  = $plans ? self::plans( $plans, $client ) : array();
		foreach ( $rows as &$row ) {
			if ( '' === $row['name'] . $row['email'] && isset( $people[ $row['customer'] ] ) ) {
				list( $row['name'], $row['email'] ) = $people[ $row['customer'] ];
			}
			if ( '' === $row['plan'] ) {
				$row['plan'] = $plans[ $row['plan_id'] ] ?? '';
			}
		}
		return $rows;
	}

	/**
	 * Name and email by customer id. There is no way to ask for certain people, so
	 * they are read a hundred at a time: the newest first, then on from where an
	 * earlier visit stopped. Four reads at most.
	 */
	private static function people( array $ids, Handypay_Api_Client $client ) {
		$known = get_transient( self::store( 'people' ) );
		$known = is_array( $known ) ? $known : array( 'people' => array(), 'after' => '' );
		$from  = '';
		for ( $reads = 0; $reads < 4 && null !== $from && array_diff( $ids, array_keys( $known['people'] ) ); $reads++ ) {
			$list = $client->list_customers( array( 'limit' => 100, 'starting_after' => $from ) );
			if ( is_wp_error( $list ) || ! isset( $list['data'] ) || ! is_array( $list['data'] ) ) {
				break;
			}
			$last = null;
			foreach ( $list['data'] as $person ) {
				$last                     = (string) $person['id'];
				$known['people'][ $last ] = array( (string) ( $person['name'] ?? '' ), (string) ( $person['email'] ?? '' ) );
			}
			if ( $from === $known['after'] ) { // further than any visit before
				$known['after'] = ! empty( $list['has_more'] ) && count( $known['people'] ) < 2000 ? $last : null;
			}
			$from = $known['after'];
			set_transient( self::store( 'people' ), $known, DAY_IN_SECONDS );
		}
		return $known['people'];
	}

	/** Plan name by product id. One read, and only when a plan is new here. */
	private static function plans( array $ids, Handypay_Api_Client $client ) {
		$known = get_transient( self::store( 'plans' ) );
		$known = is_array( $known ) ? $known : array();
		if ( array_diff( $ids, array_keys( $known ) ) ) {
			$list = $client->list_subscription_products( array( 'limit' => 100 ) );
			if ( ! is_wp_error( $list ) && isset( $list['data'] ) && is_array( $list['data'] ) ) {
				$known = array_column( $list['data'], 'name', 'id' ) + $known + array_fill_keys( $ids, '' );
				set_transient( self::store( 'plans' ), $known, DAY_IN_SECONDS );
			}
		}
		return $known;
	}

	/** Remember what was just changed for two minutes: HandyPay's list can take a moment to know. */
	private static function remember( $id, array $state ) {
		$changed        = get_transient( self::store( 'changed' ) );
		$changed        = is_array( $changed ) ? $changed : array();
		$changed[ $id ] = $state;
		set_transient( self::store( 'changed' ), $changed, 2 * MINUTE_IN_SECONDS );
		delete_transient( self::store( 'pages' ) );
	}

	// ── Words ───────────────────────────────────────────────────────────────

	private static function every( $unit, $count ) {
		$count = max( 1, $count );
		switch ( $unit ) {
			case 'day':
				/* translators: %d: number of days */
				return 1 === $count ? __( 'every day', 'handypay-payments' ) : sprintf( _n( 'every %d day', 'every %d days', $count, 'handypay-payments' ), $count );
			case 'week':
				/* translators: %d: number of weeks */
				return 1 === $count ? __( 'every week', 'handypay-payments' ) : sprintf( _n( 'every %d week', 'every %d weeks', $count, 'handypay-payments' ), $count );
			case 'month':
				/* translators: %d: number of months */
				return 1 === $count ? __( 'every month', 'handypay-payments' ) : sprintf( _n( 'every %d month', 'every %d months', $count, 'handypay-payments' ), $count );
			case 'year':
				/* translators: %d: number of years */
				return 1 === $count ? __( 'every year', 'handypay-payments' ) : sprintf( _n( 'every %d year', 'every %d years', $count, 'handypay-payments' ), $count );
		}
		return '';
	}

	/** A HandyPay time as a day in the site's time zone. */
	private static function day( $time ) {
		return $time ? Handypay_UI::when( gmdate( 'Y-m-d H:i:s', $time ), false ) : '';
	}

	/** What to call the customer: name, else email, else the number HandyPay gave them. */
	private static function who( array $row ) {
		foreach ( array( 'name', 'email', 'customer', 'id' ) as $key ) {
			if ( ! empty( $row[ $key ] ) ) {
				return $row[ $key ];
			}
		}
		return __( 'This customer', 'handypay-payments' );
	}

	private static function is_over( array $row ) {
		return in_array( $row['status'], array( 'canceled', 'incomplete_expired' ), true );
	}

	/** The line under the state, if there is something to add. */
	private static function state_note( array $row ) {
		if ( $row['ends'] ) {
			/* translators: %s: date */
			return sprintf( self::is_over( $row ) ? __( 'Ended %s', 'handypay-payments' ) : __( 'Ends %s', 'handypay-payments' ), self::day( $row['ends'] ) );
		}
		if ( 'trialing' === $row['status'] && $row['trial_end'] ) {
			/* translators: %s: date */
			return sprintf( __( 'Until %s', 'handypay-payments' ), self::day( $row['trial_end'] ) );
		}
		return 'past_due' === $row['status'] ? __( 'Card refused', 'handypay-payments' ) : '';
	}

	private static function next_payment( array $row ) {
		if ( ! $row['ends'] && in_array( $row['status'], array( 'active', 'trialing' ), true ) ) {
			return self::day( 'trialing' === $row['status'] && $row['trial_end'] ? $row['trial_end'] : $row['until'] );
		}
		return 'past_due' === $row['status'] && ! $row['ends'] ? __( 'Trying again', 'handypay-payments' ) : __( 'None', 'handypay-payments' );
	}

	/**
	 * What went wrong, what to do, and whether that is in Settings.
	 *
	 * @param bool $changing Something was being changed, so say what may have become of it.
	 * @return array{0:string,1:string,2:bool}
	 */
	private static function problem( WP_Error $error, $changing = false ) {
		$data   = $error->get_error_data();
		$status = is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
		if ( 'handypay_suspended' === $error->get_error_code() ) {
			return array( __( 'Your HandyPay account is suspended', 'handypay-payments' ), $error->get_error_message(), false );
		}
		if ( 401 === $status || 403 === $status ) {
			return array( __( 'HandyPay did not accept this website\'s key', 'handypay-payments' ), __( 'The key may have been deleted in the portal. Connect HandyPay again in Settings. Your subscribers are safe and keep paying.', 'handypay-payments' ), true );
		}
		if ( 429 === $status ) {
			return array( __( 'HandyPay is busy', 'handypay-payments' ), __( 'There were too many requests in the last minute. Wait a minute, then try again.', 'handypay-payments' ), false );
		}
		if ( 404 === $status ) {
			return array( __( 'HandyPay does not know this subscription', 'handypay-payments' ), __( 'It may belong to another HandyPay account, or to test mode. Refresh the list and try again.', 'handypay-payments' ), false );
		}
		if ( 400 === $status && '' !== $error->get_error_message() ) {
			return array( __( 'HandyPay refused this', 'handypay-payments' ), $error->get_error_message(), false );
		}
		return array(
			__( 'HandyPay did not answer', 'handypay-payments' ),
			$changing ? __( 'It is not certain that this went through. Refresh the list before you try again.', 'handypay-payments' ) : __( 'This is usually over in a moment. Try again shortly.', 'handypay-payments' ),
			false,
		);
	}

	// ── Actions ─────────────────────────────────────────────────────────────

	public function handle() {
		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$id = isset( $_POST['subscription'] ) ? sanitize_text_field( wp_unslash( $_POST['subscription'] ) ) : '';
		check_admin_referer( self::ACTION . "_{$op}_$id" );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage subscribers.', 'handypay-payments' ) );
		}
		if ( 'refresh' === $op ) {
			delete_transient( self::store( 'pages' ) );
		} elseif ( preg_match( '/^sub_\w+$/', $id ) ) {
			self::act( $op, $id, isset( $_POST['who'] ) ? sanitize_text_field( wp_unslash( $_POST['who'] ) ) : $id );
		}
		list( $tab, $marks ) = self::view( wp_unslash( $_POST ) );
		wp_safe_redirect( self::url( $tab, $marks ) );
		exit;
	}

	/** Ask HandyPay, then keep the list and the store's order in step with the answer. $who is only for the message. */
	private static function act( $op, $id, $who ) {
		$client = new Handypay_Api_Client();
		if ( 'cancel' === $op || 'cancel_now' === $op ) {
			$answer = $client->cancel_subscription( $id, 'cancel' === $op );
		} elseif ( 'resume' === $op ) {
			$answer = $client->resume_subscription( $id );
		} elseif ( 'link' === $op ) {
			$answer = $client->create_subscription_portal_session( $id );
		} else {
			return;
		}
		if ( ! is_wp_error( $answer ) && empty( $answer[ 'link' === $op ? 'url' : 'status' ] ) ) {
			$answer = new WP_Error( 'handypay_unreadable', '' );
		}
		if ( is_wp_error( $answer ) ) {
			list( $title, $text ) = self::problem( $answer, true );
			Handypay_UI::flash( $title . '. ' . $text, 'error' );
			return;
		}
		if ( 'link' === $op ) {
			set_transient( 'handypay_subs_link_' . get_current_user_id(), array( 'url' => (string) $answer['url'], 'who' => $who ), 5 * MINUTE_IN_SECONDS );
			return;
		}
		$state = self::state( $answer );
		self::remember( $id, $state );
		if ( self::is_over( $state ) ) {
			/* translators: %s: customer */
			$said = sprintf( __( '%s: the subscription has ended. No more payments are taken.', 'handypay-payments' ), $who );
		} elseif ( $state['ends'] ) {
			/* translators: 1: customer, 2: date */
			$said = sprintf( __( '%1$s: the subscription ends on %2$s. No more payments are taken.', 'handypay-payments' ), $who, self::day( $state['ends'] ) );
		} else {
			/* translators: 1: customer, 2: date */
			$said = sprintf( __( '%1$s: the subscription goes on. Next payment on %2$s.', 'handypay-payments' ), $who, self::day( $state['until'] ) );
		}
		$order = class_exists( 'Handypay_WC_Subscription' ) ? Handypay_WC_Subscription::find_order_by_subscription( $id ) : null;
		if ( $order ) {
			Handypay_WC_Subscription::attach_from_api( $order, $answer );
			/* translators: 1: person, 2: what happened */
			$order->add_order_note( sprintf( __( 'Changed by %1$s on the HandyPay Subscribers screen. %2$s', 'handypay-payments' ), wp_get_current_user()->display_name, $said ) );
		}
		Handypay_UI::flash( $said );
	}

	/**
	 * One button that posts. Its nonce is good for this action on this subscription only.
	 *
	 * @param array $row    The subscription, or nothing for the list as a whole.
	 * @param array $button Arguments for Handypay_UI::button().
	 * @param array $ask    data-hpu-confirm attributes, for what cannot be taken back.
	 */
	private function form( $op, array $row, $label, array $button = array(), array $ask = array() ) {
		$id                  = $row['id'] ?? '';
		list( $tab, $marks ) = self::view( wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- where to come back to.
		$fields = array( 'action' => self::ACTION, 'op' => $op, 'subscription' => $id, 'who' => $row ? self::who( $row ) : '', 'status' => $tab, 'after' => implode( ',', $marks ), '_wpnonce' => wp_create_nonce( self::ACTION . "_{$op}_$id" ) );
		$html   = '<form' . Handypay_UI::attrs( array( 'method' => 'post', 'action' => admin_url( 'admin-post.php' ) ) + $ask ) . '>';
		foreach ( $fields as $name => $value ) {
			$html .= '<input' . Handypay_UI::attrs( array( 'type' => 'hidden', 'name' => $name, 'value' => $value ) ) . '>';
		}
		return $html . Handypay_UI::button( $label, $button + array( 'type' => 'submit', 'size' => 'sm' ) ) . '</form>';
	}

	// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Handypay_UI and form() return escaped markup; everything else is escaped where it is printed.

	// ── Screen ──────────────────────────────────────────────────────────────

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$connected = '' !== (string) Handypay_Settings::active_api_key();
		Handypay_UI::page_start(
			__( 'Subscribers', 'handypay-payments' ),
			__( 'Everyone who pays you regularly through your HandyPay account, on this website or anywhere else.', 'handypay-payments' ),
			$connected ? Handypay_UI::button( __( 'Create a plan', 'handypay-payments' ), array( 'href' => self::PLANS_URL, 'new_tab' => true ) ) : ''
		);
		if ( ! $connected ) {
			echo '<section class="hpu-card">' . Handypay_UI::empty_state( 'link', __( 'Connect HandyPay to see your subscribers', 'handypay-payments' ), __( 'It takes about a minute.', 'handypay-payments' ), Handypay_UI::button( __( 'Connect HandyPay', 'handypay-payments' ), array( 'href' => admin_url( 'admin.php?page=handypay-setup' ), 'variant' => 'primary' ) ) ) . '</section>';
			Handypay_UI::page_end();
			return;
		}
		list( $tab, $marks ) = self::view( wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which part of the list to show.
		$page                = self::page( $tab, $marks ? end( $marks ) : '' );

		$this->manage_link();
		$tabs = array();
		foreach ( self::tabs() as $key => $label ) {
			$tabs[ $key ] = array( $label, self::url( $key ) );
		}
		echo '<div class="hpu-toolbar">' . Handypay_UI::tabs( $tabs, $tab, __( 'State', 'handypay-payments' ) );
		if ( ! is_wp_error( $page ) ) {
			/* translators: %s: time of day */
			echo '<div class="hpu-actions"><span class="hpu-muted hpu-small">' . esc_html( sprintf( __( 'Updated %s', 'handypay-payments' ), wp_date( get_option( 'time_format' ), $page['at'] ) ) ) . '</span>' . $this->form( 'refresh', array(), __( 'Refresh', 'handypay-payments' ), array( 'icon' => 'refresh' ) ) . '</div>';
		}
		echo '</div>';

		if ( is_wp_error( $page ) ) {
			list( $title, $text, $in_settings ) = self::problem( $page );
			echo '<section class="hpu-card" role="alert">' . Handypay_UI::empty_state(
				'alert',
				$title,
				$text,
				Handypay_UI::button( __( 'Try again', 'handypay-payments' ), array( 'href' => self::url( $tab, $marks ), 'icon' => 'refresh' ) )
				. ( $marks ? Handypay_UI::button( __( 'Back to the first page', 'handypay-payments' ), array( 'href' => self::url( $tab ) ) ) : '' )
				. ( $in_settings ? Handypay_UI::button( __( 'Open Settings', 'handypay-payments' ), array( 'href' => admin_url( 'admin.php?page=' . Handypay_Settings::MENU_SLUG ), 'variant' => 'primary' ) ) : '' )
			) . '</section>';
		} elseif ( ! $page['rows'] ) {
			echo '<section class="hpu-card">' . $this->empty_tab( $tab, (bool) $marks ) . '</section>';
		} else {
			$this->table( $page['rows'] );
			$this->pager( $tab, $marks, $page );
			array_map( array( $this, 'drawer' ), $page['rows'] );
		}
		if ( class_exists( 'Handypay_WC_Admin' ) ) {
			/* translators: %s: link to the Store subscriptions screen */
			echo '<p class="hpu-muted">' . wp_kses( sprintf( __( 'Looking for a subscription you sold in this store? You also find it under %s.', 'handypay-payments' ), '<a class="hpu-link" href="' . esc_url( admin_url( 'admin.php?page=handypay-wc-subscriptions' ) ) . '">' . esc_html__( 'Store subscriptions', 'handypay-payments' ) . '</a>' ), array( 'a' => array( 'href' => true, 'class' => true ) ) ) . '</p>';
		}
		Handypay_UI::page_end();
	}

	/** The address asked for with "Manage link", shown once. */
	private function manage_link() {
		$link = get_transient( 'handypay_subs_link_' . get_current_user_id() );
		if ( ! is_array( $link ) ) {
			return;
		}
		delete_transient( 'handypay_subs_link_' . get_current_user_id() );
		echo Handypay_UI::notice(
			'info',
			/* translators: %s: customer */
			sprintf( __( '<strong>Manage link for %s.</strong> Send it to the customer. They confirm their email address, then change their card or cancel by themselves.', 'handypay-payments' ), esc_html( $link['who'] ) ),
			'<div class="hpu-actions">' . Handypay_UI::button( __( 'Copy link', 'handypay-payments' ), array( 'data-hpu-copy' => $link['url'], 'size' => 'sm', 'icon' => 'copy' ) ) . Handypay_UI::button( __( 'Open', 'handypay-payments' ), array( 'href' => $link['url'], 'size' => 'sm', 'new_tab' => true ) ) . '</div>'
		);
	}

	private function empty_tab( $tab, $later_page ) {
		if ( $later_page ) {
			return Handypay_UI::empty_state( 'repeat', __( 'Nothing more', 'handypay-payments' ), __( 'You have seen the whole list.', 'handypay-payments' ), Handypay_UI::button( __( 'Back to the first page', 'handypay-payments' ), array( 'href' => self::url( $tab ) ) ) );
		}
		switch ( $tab ) {
			case 'trialing':
				return Handypay_UI::empty_state( 'repeat', __( 'Nobody is on a trial', 'handypay-payments' ), __( 'People in a free trial show here until their first payment.', 'handypay-payments' ) );
			case 'past_due':
				return Handypay_UI::empty_state( 'check', __( 'No payment is overdue', 'handypay-payments' ), __( 'When a card is refused, the customer shows here while HandyPay tries again.', 'handypay-payments' ) );
			case 'canceled':
				return Handypay_UI::empty_state( 'repeat', __( 'Nobody has cancelled', 'handypay-payments' ), __( 'Subscriptions that have ended show here.', 'handypay-payments' ) );
		}
		return Handypay_UI::empty_state(
			'repeat',
			'all' === $tab ? __( 'No subscribers yet', 'handypay-payments' ) : __( 'No active subscribers', 'handypay-payments' ),
			class_exists( 'Handypay_WC_Admin' )
				? __( 'Sell a product as a subscription in your store, or create a plan in the HandyPay portal and share its link.', 'handypay-payments' )
				: __( 'Create a plan in the HandyPay portal and share its link. Everyone who signs up shows here.', 'handypay-payments' ),
			Handypay_UI::button( __( 'Create a plan', 'handypay-payments' ), array( 'href' => self::PLANS_URL, 'variant' => 'primary', 'new_tab' => true ) )
		);
	}

	private static function amount( array $row ) {
		return null === $row['amount'] ? '-' : Handypay_UI::money_html( $row['amount'], $row['currency'] );
	}

	private static function plan( array $row ) {
		return '' !== $row['plan'] ? $row['plan'] : __( 'Subscription', 'handypay-payments' );
	}

	private static function order_link( array $row ) {
		/* translators: %s: order number */
		return $row['order_url'] ? '<a class="hpu-link" href="' . esc_url( $row['order_url'] ) . '">' . esc_html( sprintf( __( 'Store order #%s', 'handypay-payments' ), $row['order'] ) ) . '</a>' : '';
	}

	private function table( array $rows ) {
		$heads = array( __( 'Customer', 'handypay-payments' ), __( 'Plan', 'handypay-payments' ), __( 'Amount', 'handypay-payments' ), __( 'Status', 'handypay-payments' ), __( 'Next payment', 'handypay-payments' ), __( 'Started', 'handypay-payments' ) );
		echo '<div class="hpu-tablewrap"><table class="hpu-table"><thead><tr>';
		foreach ( $heads as $i => $head ) {
			echo '<th scope="col"' . ( 2 === $i ? ' class="is-end"' : '' ) . '>' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$who  = self::who( $row );
			$note = self::state_note( $row );
			$sub  = function ( $html ) { return '' !== $html ? '<span class="hpu-table__sub">' . $html . '</span>' : ''; };
			$cell = array(
				'<span><button type="button" class="hpu-rowlink" aria-haspopup="dialog" data-hpu-open="hpu-' . esc_attr( $row['id'] ) . '">' . esc_html( $who ) . '</button>' . $sub( $who !== $row['email'] ? esc_html( $row['email'] ) : '' ) . '</span>',
				'<span>' . esc_html( self::plan( $row ) ) . $sub( self::order_link( $row ) ) . '</span>',
				'<span>' . self::amount( $row ) . $sub( esc_html( $row['every'] ) ) . '</span>',
				'<span>' . Handypay_UI::badge( $row['status'] ) . $sub( esc_html( $note ) ) . '</span>',
				'<span class="hpu-num">' . esc_html( self::next_payment( $row ) ) . '</span>',
				'<span class="hpu-num">' . esc_html( self::day( $row['started'] ) ) . '</span>',
			);
			echo '<tr>';
			foreach ( $cell as $i => $html ) {
				echo '<td' . ( 2 === $i ? ' class="is-end"' : '' ) . ( $i ? ' data-label="' . esc_attr( $heads[ $i ] ) . '"' : '' ) . '>' . $html . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}

	/** HandyPay does not say how many there are in all, so neither does this. */
	private function pager( $tab, array $marks, array $page ) {
		if ( ! $marks && '' === $page['next'] ) {
			return;
		}
		$first = count( $marks ) * self::PER_PAGE + 1;
		$step  = function ( $label, $icon, $to ) {
			return Handypay_UI::button( $label, array( 'size' => 'icon', 'icon' => $icon ) + ( null === $to ? array( 'disabled' => true ) : array( 'href' => $to ) ) );
		};
		/* translators: 1: first row, 2: last row */
		echo '<div class="hpu-pager"><span>' . esc_html( sprintf( __( '%1$s to %2$s', 'handypay-payments' ), number_format_i18n( $first ), number_format_i18n( $first + count( $page['rows'] ) - 1 ) ) ) . '</span><span class="hpu-pager__nav">'
			. $step( __( 'Previous page', 'handypay-payments' ), 'left', $marks ? self::url( $tab, array_slice( $marks, 0, -1 ) ) : null )
			. $step( __( 'Next page', 'handypay-payments' ), 'right', '' !== $page['next'] ? self::url( $tab, array_merge( $marks, array( $page['next'] ) ) ) : null ) . '</span></div>';
	}

	/** Everything about one subscription, and what can be done with it. */
	private function drawer( array $row ) {
		$id    = 'hpu-' . $row['id'];
		$who   = self::who( $row );
		$facts = array(
			__( 'Email', 'handypay-payments' )           => $row['email'] ? '<a class="hpu-link" href="' . esc_url( 'mailto:' . $row['email'] ) . '">' . esc_html( $row['email'] ) . '</a>' : '',
			__( 'Plan', 'handypay-payments' )            => esc_html( self::plan( $row ) ),
			__( 'Amount', 'handypay-payments' )          => self::amount( $row ) . ' ' . esc_html( $row['every'] ),
			__( 'Next payment', 'handypay-payments' )    => esc_html( self::next_payment( $row ) ),
			__( 'Started', 'handypay-payments' )         => esc_html( self::day( $row['started'] ) ),
			__( 'Order', 'handypay-payments' )           => self::order_link( $row ),
			__( 'Subscription ID', 'handypay-payments' ) => '<code class="hpu-mono">' . esc_html( $row['id'] ) . '</code>',
			__( 'Customer ID', 'handypay-payments' )     => $row['customer'] ? '<code class="hpu-mono">' . esc_html( $row['customer'] ) . '</code>' : '',
		);
		echo '<dialog class="hpu-drawer" id="' . esc_attr( $id ) . '" aria-labelledby="' . esc_attr( $id ) . '-title"><div class="hpu-drawer__head"><h2 id="' . esc_attr( $id ) . '-title">' . esc_html( $who ) . '</h2>'
			. Handypay_UI::button( __( 'Close', 'handypay-payments' ), array( 'size' => 'icon', 'icon' => 'x', 'variant' => 'ghost', 'data-hpu-close' => true ) ) . '</div><div class="hpu-drawer__body">'
			. '<div class="hpu-actions">' . Handypay_UI::badge( $row['status'] ) . '<span class="hpu-muted">' . esc_html( self::state_note( $row ) ) . '</span></div>';
		if ( 'past_due' === $row['status'] ) {
			echo Handypay_UI::notice( 'warning', __( 'The last payment did not go through. HandyPay tries the card again for some days. Send the customer their manage link so they can change the card.', 'handypay-payments' ) );
		}
		echo '<dl class="hpu-facts">';
		foreach ( array_filter( $facts ) as $label => $value ) {
			echo '<dt>' . esc_html( $label ) . '</dt><dd>' . $value . '</dd>';
		}
		echo '</dl></div>';
		if ( ! self::is_over( $row ) ) {
			echo '<div class="hpu-drawer__foot">' . $this->form( 'link', $row, __( 'Manage link', 'handypay-payments' ), array( 'icon' => 'link' ) );
			if ( $row['at_end'] ) {
				echo $this->form( 'resume', $row, __( 'Resume', 'handypay-payments' ), array( 'variant' => 'primary' ) );
			} elseif ( ! $row['ends'] ) {
				echo $this->form(
					'cancel',
					$row,
					__( 'Cancel at period end', 'handypay-payments' ),
					array(),
					array(
						'data-hpu-confirm-title' => __( 'Cancel at the end of the period?', 'handypay-payments' ),
						/* translators: 1: customer, 2: date */
						'data-hpu-confirm'       => sprintf( __( '%1$s keeps the subscription until %2$s and is not charged again. You can resume it until then.', 'handypay-payments' ), $who, self::day( $row['until'] ) ),
						'data-hpu-confirm-ok'    => __( 'Cancel at period end', 'handypay-payments' ),
						'data-hpu-confirm-no'    => __( 'Go back', 'handypay-payments' ),
					)
				);
			}
			echo $this->form(
				'cancel_now',
				$row,
				__( 'Cancel now', 'handypay-payments' ),
				array(),
				array(
					'data-hpu-confirm-title' => __( 'End this subscription now?', 'handypay-payments' ),
					/* translators: %s: customer */
					'data-hpu-confirm'       => sprintf( __( '%s loses the subscription today and is not charged again. Money already paid is not given back. This cannot be undone.', 'handypay-payments' ), $who ),
					'data-hpu-confirm-ok'    => __( 'End it now', 'handypay-payments' ),
					'data-hpu-confirm-no'    => __( 'Go back', 'handypay-payments' ),
				)
			) . '</div>';
		}
		echo '</dialog>';
	}
	// phpcs:enable
}
