<?php
/**
 * Building blocks for HandyPay admin screens, matched to the merchant portal.
 *
 * Every method that returns markup returns it escaped and ready to print. The
 * look lives in assets/css/handypay-ui.css, behaviour in assets/js/handypay-ui.js.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_UI {

	/** Lucide icons (ISC licence, https://lucide.dev), 24 x 24, drawn with a 2px line. */
	private static $icons = array(
		'home'          => '<rect width="7" height="9" x="3" y="3" rx="1"/><rect width="7" height="5" x="14" y="3" rx="1"/><rect width="7" height="9" x="14" y="12" rx="1"/><rect width="7" height="5" x="3" y="16" rx="1"/>',
		'payments'      => '<path d="M4 2v20l2-1 2 1 2-1 2 1 2-1 2 1 2-1 2 1V2l-2 1-2-1-2 1-2-1-2 1-2-1-2 1Z"/><path d="M14 8H8"/><path d="M16 12H8"/><path d="M13 16H8"/>',
		'customers'     => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
		'repeat'        => '<path d="m17 2 4 4-4 4"/><path d="M3 11v-1a4 4 0 0 1 4-4h14"/><path d="m7 22-4-4 4-4"/><path d="M21 13v1a4 4 0 0 1-4 4H3"/>',
		'shield'        => '<path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="M12 8v4"/><path d="M12 16h.01"/>',
		'button'        => '<path d="M14 4.1 12 6"/><path d="m5.1 8-2.9-.8"/><path d="m6 12-1.9 2"/><path d="M7.2 2.2 8 5.1"/><path d="M9.037 9.69a.498.498 0 0 1 .653-.653l11 4.5a.5.5 0 0 1-.074.949l-4.349 1.041a1 1 0 0 0-.74.739l-1.04 4.35a.5.5 0 0 1-.95.074z"/>',
		'qr'            => '<rect width="5" height="5" x="3" y="3" rx="1"/><rect width="5" height="5" x="16" y="3" rx="1"/><rect width="5" height="5" x="3" y="16" rx="1"/><path d="M21 16h-3a2 2 0 0 0-2 2v3"/><path d="M21 21v.01"/><path d="M12 7v3a2 2 0 0 1-2 2H7"/><path d="M3 12h.01"/><path d="M12 3h.01"/><path d="M12 16v.01"/><path d="M16 12h1"/><path d="M21 12v.01"/><path d="M12 21v-1"/>',
		'chart'         => '<path d="M3 3v16a2 2 0 0 0 2 2h16"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/>',
		'plan'          => '<path d="M9.937 15.5A2 2 0 0 0 8.5 14.063l-6.135-1.582a.5.5 0 0 1 0-.962L8.5 9.936A2 2 0 0 0 9.937 8.5l1.582-6.135a.5.5 0 0 1 .963 0L14.063 8.5A2 2 0 0 0 15.5 9.937l6.135 1.581a.5.5 0 0 1 0 .964L15.5 14.063a2 2 0 0 0-1.437 1.437l-1.582 6.135a.5.5 0 0 1-.963 0z"/>',
		'addons'        => '<path d="m7.5 4.27 9 5.15"/><path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z"/><path d="m3.3 7 8.7 5 8.7-5"/><path d="M12 22V12"/>',
		'settings'      => '<path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/>',
		'exit'          => '<path d="m12 19-7-7 7-7"/><path d="M19 12H5"/>',
		'calendar'      => '<path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/>',
		'store'         => '<path d="m2 7 4.41-4.41A2 2 0 0 1 7.83 2h8.34a2 2 0 0 1 1.42.59L22 7"/><path d="M4 12v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8"/><path d="M15 22v-4a2 2 0 0 0-2-2h-2a2 2 0 0 0-2 2v4"/><path d="M2 7h20"/><path d="M22 7v3a2 2 0 0 1-2 2a2.7 2.7 0 0 1-1.59-.63.7.7 0 0 0-.82 0A2.7 2.7 0 0 1 16 12a2.7 2.7 0 0 1-1.59-.63.7.7 0 0 0-.82 0A2.7 2.7 0 0 1 12 12a2.7 2.7 0 0 1-1.59-.63.7.7 0 0 0-.82 0A2.7 2.7 0 0 1 8 12a2.7 2.7 0 0 1-1.59-.63.7.7 0 0 0-.82 0A2.7 2.7 0 0 1 4 12a2 2 0 0 1-2-2V7"/>',
		'tools'         => '<path d="M15.39 4.39a1 1 0 0 0 1.68-.474 2.5 2.5 0 1 1 3.014 3.015 1 1 0 0 0-.474 1.68l1.683 1.682a2.414 2.414 0 0 1 0 3.414L19.61 15.39a1 1 0 0 1-1.68-.474 2.5 2.5 0 1 0-3.014 3.015 1 1 0 0 1 .474 1.68l-1.683 1.682a2.414 2.414 0 0 1-3.414 0L8.61 19.61a1 1 0 0 0-1.68.474 2.5 2.5 0 1 1-3.014-3.015 1 1 0 0 0 .474-1.68l-1.683-1.682a2.414 2.414 0 0 1 0-3.414L4.39 8.61a1 1 0 0 1 1.68.474 2.5 2.5 0 1 0 3.014-3.015 1 1 0 0 1-.474-1.68l1.683-1.682a2.414 2.414 0 0 1 3.414 0z"/>',
		'updown'        => '<path d="m7 15 5 5 5-5"/><path d="m7 9 5-5 5 5"/>',
		'down'          => '<path d="m6 9 6 6 6-6"/>',
		'panel'         => '<rect width="18" height="18" x="3" y="3" rx="2"/><path d="M9 3v18"/>',
		'support'       => '<circle cx="12" cy="12" r="10"/><path d="m4.93 4.93 4.24 4.24"/><path d="m14.83 9.17 4.24-4.24"/><path d="m14.83 14.83 4.24 4.24"/><path d="m9.17 14.83-4.24 4.24"/><circle cx="12" cy="12" r="4"/>',
		'user'          => '<path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
		'logout'        => '<path d="m16 17 5-5-5-5"/><path d="M21 12H9"/><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/>',
		'menu'          => '<path d="M4 12h16"/><path d="M4 6h16"/><path d="M4 18h16"/>',
		'search'        => '<circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>',
		'plus'          => '<path d="M5 12h14"/><path d="M12 5v14"/>',
		'x'             => '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>',
		'check'         => '<path d="M20 6 9 17l-5-5"/>',
		'left'          => '<path d="m15 18-6-6 6-6"/>',
		'right'         => '<path d="m9 18 6-6-6-6"/>',
		'external'      => '<path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/>',
		'copy'          => '<rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/>',
		'download'      => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m7 10 5 5 5-5"/><path d="M12 15V3"/>',
		'print'         => '<path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 9V3a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v6"/><rect x="6" y="14" width="12" height="8" rx="1"/>',
		'mail'          => '<rect width="20" height="16" x="2" y="4" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/>',
		'refresh'       => '<path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/><path d="M8 16H3v5"/>',
		'alert'         => '<circle cx="12" cy="12" r="10"/><path d="M12 8v4"/><path d="M12 16h.01"/>',
		'info'          => '<circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/>',
		'edit'          => '<path d="M21.174 6.812a1 1 0 0 0-3.986-3.987L3.842 16.174a2 2 0 0 0-.5.83l-1.321 4.352a.5.5 0 0 0 .623.622l4.353-1.32a2 2 0 0 0 .83-.497z"/><path d="m15 5 4 4"/>',
		'trash'         => '<path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/>',
		'link'          => '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>',
		'undo'          => '<path d="M9 14 4 9l5-5"/><path d="M4 9h10.5a5.5 5.5 0 0 1 5.5 5.5a5.5 5.5 0 0 1-5.5 5.5H11"/>',
		'bank'          => '<path d="M3 22h18"/><path d="M6 18v-7"/><path d="M10 18v-7"/><path d="M14 18v-7"/><path d="M18 18v-7"/><path d="m12 2 8 5H4z"/>',
		'help'          => '<circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><path d="M12 17h.01"/>',
		'message'       => '<path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/>',
	);

	public static function icon( $name, $size = 16 ) {
		if ( ! isset( self::$icons[ $name ] ) ) {
			return '';
		}
		return '<svg width="' . (int) $size . '" height="' . (int) $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . self::$icons[ $name ] . '</svg>';
	}

	// ── Page ────────────────────────────────────────────────────────────────

	/**
	 * Open a screen: title, one line that says what it is for, and its actions.
	 *
	 * @param string $title    Plain text.
	 * @param string $subtitle Text; <a> and <strong> are allowed.
	 * @param string $actions  Markup from button() and friends.
	 * @param array  $args     back => array( url, label ), badge => markup, narrow => bool.
	 */
	public static function page_start( $title, $subtitle = '', $actions = '', array $args = array() ) {
		echo '<div class="wrap hpu-page' . ( empty( $args['narrow'] ) ? '' : ' hpu-page--narrow' ) . '"><header class="hpu-head"><div>';
		if ( ! empty( $args['back'] ) ) {
			echo '<a class="hpu-head__back" href="' . esc_url( $args['back'][0] ) . '">' . self::icon( 'left', 14 ) . esc_html( $args['back'][1] ) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() is static markup.
		}
		echo '<div class="hpu-head__title"><h1>' . esc_html( $title ) . '</h1>' . ( $args['badge'] ?? '' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge() is escaped.
		if ( '' !== $subtitle ) {
			echo '<p class="hpu-head__sub">' . wp_kses( $subtitle, self::inline_tags() ) . '</p>';
		}
		echo '</div>' . ( '' !== $actions ? '<div class="hpu-actions">' . $actions . '</div>' : '' ) . '</header>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by button().
	}

	public static function page_end() {
		echo '</div>';
	}

	private static function inline_tags() {
		return array( 'a' => array( 'href' => true, 'target' => true, 'rel' => true, 'class' => true ), 'strong' => array(), 'code' => array() );
	}

	// ── Parts ───────────────────────────────────────────────────────────────

	/** Attribute string from a map; true prints a bare attribute, false and null leave it out. */
	public static function attrs( array $attrs ) {
		$html = '';
		foreach ( $attrs as $name => $value ) {
			if ( false === $value || null === $value ) {
				continue;
			}
			$html .= ' ' . esc_attr( $name ) . ( true === $value ? '' : '="' . ( in_array( $name, array( 'href', 'action', 'src' ), true ) ? esc_url( $value ) : esc_attr( $value ) ) . '"' );
		}
		return $html;
	}

	/**
	 * A link that looks like a button when 'href' is given, a button otherwise.
	 *
	 * @param string $label Plain text.
	 * @param array  $args  href, variant (primary|danger|ghost|''), size (sm|icon|''), icon, new_tab, plus any HTML attribute.
	 */
	public static function button( $label, array $args = array() ) {
		$variant = $args['variant'] ?? '';
		$size    = $args['size'] ?? '';
		$icon    = isset( $args['icon'] ) ? self::icon( $args['icon'] ) : '';
		$new_tab = ! empty( $args['new_tab'] );
		$attrs   = array_diff_key( $args, array_flip( array( 'variant', 'size', 'icon', 'new_tab', 'class' ) ) );
		$attrs['class'] = trim( 'hpu-btn' . ( $variant ? " hpu-btn--$variant" : '' ) . ( $size ? " hpu-btn--$size" : '' ) . ' ' . ( $args['class'] ?? '' ) );
		$text = esc_html( $label );
		if ( 'icon' === $size ) {
			$attrs += array( 'aria-label' => $label, 'title' => $label );
			$text = '';
		}
		if ( $new_tab ) {
			$attrs += array( 'target' => '_blank', 'rel' => 'noopener' );
			$text  .= '<span class="hpu-sr"> ' . esc_html__( '(opens in a new tab)', 'handypay-payments' ) . '</span>';
		}
		$tag = isset( $args['href'] ) ? 'a' : 'button';
		if ( 'button' === $tag ) {
			$attrs += array( 'type' => 'button' );
		}
		return '<' . $tag . self::attrs( $attrs ) . '>' . $icon . $text . ( $new_tab && 'icon' !== $size && ! $icon ? self::icon( 'external', 14 ) : '' ) . '</' . $tag . '>';
	}

	/** Every state a payment, dispute, subscription or button can be in: label and tone. */
	private static function states() {
		return array(
			'paid'                   => array( __( 'Paid', 'handypay-payments' ), 'success' ),
			'pending'                => array( __( 'Pending', 'handypay-payments' ), 'warning' ),
			'failed'                 => array( __( 'Failed', 'handypay-payments' ), 'danger' ),
			'expired'                => array( __( 'Expired', 'handypay-payments' ), '' ),
			'refunded'               => array( __( 'Refunded', 'handypay-payments' ), 'info' ),
			'partially_refunded'     => array( __( 'Partly refunded', 'handypay-payments' ), 'info' ),
			'disputed'               => array( __( 'Disputed', 'handypay-payments' ), 'danger' ),
			'dispute_lost'           => array( __( 'Dispute lost', 'handypay-payments' ), 'danger' ),
			'active'                 => array( __( 'Active', 'handypay-payments' ), 'success' ),
			'inactive'               => array( __( 'Off', 'handypay-payments' ), '' ),
			'used_up'                => array( __( 'Used up', 'handypay-payments' ), '' ),
			'trialing'               => array( __( 'Trial', 'handypay-payments' ), 'info' ),
			'past_due'               => array( __( 'Past due', 'handypay-payments' ), 'warning' ),
			'unpaid'                 => array( __( 'Unpaid', 'handypay-payments' ), 'danger' ),
			'canceled'               => array( __( 'Cancelled', 'handypay-payments' ), '' ),
			'incomplete'             => array( __( 'Incomplete', 'handypay-payments' ), 'warning' ),
			'incomplete_expired'     => array( __( 'Expired', 'handypay-payments' ), '' ),
			'paused'                 => array( __( 'Paused', 'handypay-payments' ), '' ),
			'needs_response'         => array( __( 'Needs response', 'handypay-payments' ), 'danger' ),
			'warning_needs_response' => array( __( 'Needs response', 'handypay-payments' ), 'danger' ),
			'under_review'           => array( __( 'Under review', 'handypay-payments' ), 'warning' ),
			'warning_under_review'   => array( __( 'Under review', 'handypay-payments' ), 'warning' ),
			'warning_closed'         => array( __( 'Closed', 'handypay-payments' ), '' ),
			'won'                    => array( __( 'Won', 'handypay-payments' ), 'success' ),
			'lost'                   => array( __( 'Lost', 'handypay-payments' ), 'danger' ),
			'test'                   => array( __( 'Test', 'handypay-payments' ), 'warning' ),
		);
	}

	public static function state_label( $state ) {
		$states = self::states();
		return $states[ $state ][0] ?? ucfirst( str_replace( '_', ' ', (string) $state ) );
	}

	/** Status badge. A second argument overrides the word, a third the tone. */
	public static function badge( $state, $label = null, $tone = null ) {
		$tone = null !== $tone ? $tone : ( self::states()[ $state ][1] ?? '' );
		return '<span class="hpu-badge' . ( $tone ? ' hpu-badge--' . esc_attr( $tone ) : '' ) . '">' . esc_html( null !== $label ? $label : self::state_label( $state ) ) . '</span>';
	}

	/** "J$1,234.50" as plain text. */
	public static function money( $cents, $currency ) {
		$cents = (int) $cents;
		return ( $cents < 0 ? '-' : '' ) . Handypay_Settings::currency_symbol( $currency ) . number_format_i18n( abs( $cents ) / 100, 2 );
	}

	/** Money with its currency code, for tables and totals. */
	public static function money_html( $cents, $currency ) {
		return '<span class="hpu-num">' . esc_html( self::money( $cents, $currency ) ) . ' <small class="hpu-muted">' . esc_html( strtoupper( (string) $currency ) ) . '</small></span>';
	}

	/** A database time (UTC) in the site's own time zone and formats, as plain text. */
	public static function when( $utc, $with_time = true ) {
		$time = $utc ? strtotime( $utc . ' UTC' ) : 0;
		return $time ? wp_date( get_option( 'date_format' ) . ( $with_time ? ', ' . get_option( 'time_format' ) : '' ), $time ) : '';
	}

	/** @param string $action Markup from button(). */
	public static function empty_state( $icon, $title, $text, $action = '' ) {
		return '<div class="hpu-empty"><span class="hpu-empty__icon">' . self::icon( $icon, 20 ) . '</span><h2>' . esc_html( $title ) . '</h2><p>' . esc_html( $text ) . '</p>' . ( $action ? '<div class="hpu-actions">' . $action . '</div>' : '' ) . '</div>';
	}

	/** @param string $text Text; <a>, <strong> and <code> are allowed. @param string $action Markup from button(). */
	public static function notice( $tone, $text, $action = '' ) {
		return '<div class="hpu-notice hpu-notice--' . esc_attr( $tone ) . '"' . ( 'danger' === $tone ? ' role="alert"' : '' ) . '>' . self::icon( 'info' === $tone ? 'info' : 'alert', 18 ) . '<div class="hpu-notice__text">' . wp_kses( $text, self::inline_tags() ) . '</div>' . $action . '</div>';
	}

	/**
	 * Tabs that are links.
	 *
	 * @param array  $tabs    key => array( label, url, count|null ).
	 * @param string $current Key of the open tab.
	 * @param string $name    What the tabs switch, for screen readers.
	 */
	public static function tabs( array $tabs, $current, $name ) {
		$html = '<nav class="hpu-tabs" aria-label="' . esc_attr( $name ) . '">';
		foreach ( $tabs as $key => $tab ) {
			$html .= '<a href="' . esc_url( $tab[1] ) . '"' . ( (string) $key === (string) $current ? ' aria-current="page"' : '' ) . '>' . esc_html( $tab[0] ) . ( isset( $tab[2] ) ? ' <small>' . esc_html( number_format_i18n( $tab[2] ) ) . '</small>' : '' ) . '</a>';
		}
		return $html . '</nav>';
	}

	/** "1 to 25 of 240" with previous and next. $url gets the page number as 'paged'. */
	public static function pager( $page, $per_page, $total, $url ) {
		$pages = max( 1, (int) ceil( $total / $per_page ) );
		if ( $total < 1 ) {
			return '';
		}
		$page = min( max( 1, (int) $page ), $pages );
		$step = function ( $to, $label, $icon ) use ( $url, $pages ) {
			$off = $to < 1 || $to > $pages;
			return self::button( $label, array( 'size' => 'icon', 'icon' => $icon ) + ( $off ? array( 'disabled' => true ) : array( 'href' => add_query_arg( 'paged', $to, $url ) ) ) );
		};
		return '<div class="hpu-pager"><span>' . esc_html(
			sprintf(
				/* translators: 1: first row, 2: last row, 3: number of rows */
				__( '%1$s to %2$s of %3$s', 'handypay-payments' ),
				number_format_i18n( ( $page - 1 ) * $per_page + 1 ),
				number_format_i18n( min( $total, $page * $per_page ) ),
				number_format_i18n( $total )
			)
		) . '</span><span class="hpu-pager__nav">' . $step( $page - 1, __( 'Previous page', 'handypay-payments' ), 'left' ) . $step( $page + 1, __( 'Next page', 'handypay-payments' ), 'right' ) . '</span></div>';
	}

	/** Label, control and help text tied together. $control is escaped markup whose id is $id. */
	public static function field( $id, $label, $control, $help = '', $class = '' ) {
		return '<div class="hpu-field ' . esc_attr( $class ) . '"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>' . $control . ( '' !== $help ? '<p class="hpu-help" id="' . esc_attr( $id ) . '-help">' . wp_kses( $help, self::inline_tags() ) . '</p>' : '' ) . '</div>';
	}

	/** @param array $attrs id, name, type, value and any other attribute. */
	public static function input( array $attrs ) {
		return '<input' . self::attrs( $attrs + array( 'type' => 'text', 'class' => 'hpu-input' ) ) . '>';
	}

	/** @param array $options value => label. */
	public static function select( array $attrs, array $options, $selected ) {
		$html = '<select' . self::attrs( $attrs + array( 'class' => 'hpu-input' ) ) . '>';
		foreach ( $options as $value => $label ) {
			$html .= '<option value="' . esc_attr( $value ) . '"' . selected( (string) $selected, (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $html . '</select>';
	}

	/** A checkbox with its explanation. */
	public static function checkbox( array $attrs, $label, $help = '' ) {
		return '<label class="hpu-check"><input' . self::attrs( $attrs + array( 'type' => 'checkbox', 'value' => '1' ) ) . '><span>' . esc_html( $label ) . ( '' !== $help ? '<span class="hpu-help">' . wp_kses( $help, self::inline_tags() ) . '</span>' : '' ) . '</span></label>';
	}

	/** One-shot message shown as a toast on the next HandyPay screen this person opens. */
	public static function flash( $message, $type = 'success' ) {
		Handypay_App_Shell::flash( $message, $type );
	}
}
