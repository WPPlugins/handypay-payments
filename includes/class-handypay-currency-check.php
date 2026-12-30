<?php
/**
 * Lists the pages whose HandyPay button names no currency.
 *
 * Up to 1.2.0 such a button charged in whatever currency the site sold in most,
 * and the block editor left the currency out whenever it matched that. The
 * currency is fixed now (Handypay_Settings::default_currency), but only the
 * merchant knows which one each button was meant to charge.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Currency_Check {

	/** Post ids to look at; false = not searched yet; empty = nothing (left) to show. */
	const OPTION = 'handypay_currency_review';

	const MAX_PAGES = 1000;

	/** Stands for the site's widgets in the list of post ids. */
	const WIDGETS = -1;

	/** Search once, on an admin page load: it reads every page of the site. */
	public static function maybe_scan() {
		if ( wp_doing_ajax() || ! current_user_can( 'manage_options' ) || false !== get_option( self::OPTION ) ) {
			return;
		}
		// Written first, so a second tab or a timeout never repeats the search.
		add_option( self::OPTION, array(), '', false );
		update_option( self::OPTION, self::find_posts(), false );
	}

	public static function dismiss() {
		update_option( self::OPTION, array(), false );
	}

	/** @return int[] */
	private static function find_posts() {
		global $wpdb;
		// One search after the upgrade, never repeated, so there is nothing to cache.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				 WHERE post_status IN ('publish','private','future','draft','pending') AND post_type <> 'revision'
				   AND ( post_content LIKE %s OR post_content LIKE %s OR post_excerpt LIKE %s )
				 ORDER BY ID DESC LIMIT %d",
				'%' . $wpdb->esc_like( 'wp:' . Handypay_Blocks::BLOCK ) . '%',
				'%' . $wpdb->esc_like( '[' . Handypay_Shortcode::SHORTCODE ) . '%',
				'%' . $wpdb->esc_like( '[' . Handypay_Shortcode::SHORTCODE ) . '%',
				self::MAX_PAGES
			)
		);
		$built = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT p.ID FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id
				 WHERE p.post_status IN ('publish','private','future','draft','pending') AND p.post_type <> 'revision'
				   AND ( m.meta_key = '_elementor_data' OR m.meta_key LIKE %s ) AND m.meta_value LIKE %s
				 ORDER BY p.ID DESC LIMIT %d",
				$wpdb->esc_like( '_bricks_page_' ) . '%',
				'%' . $wpdb->esc_like( 'handypay' ) . '%',
				self::MAX_PAGES
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = array_unique( array_map( 'intval', array_merge( array( self::WIDGETS ), (array) $ids, (array) $built ) ) );
		return array_values( array_filter( $ids, array( __CLASS__, 'post_needs_review' ) ) );
	}

	/** Does this post still hold a button without a currency? */
	public static function post_needs_review( $post_id ) {
		if ( self::WIDGETS === (int) $post_id ) {
			return self::widgets_need_review();
		}
		$post = get_post( $post_id );
		if ( ! $post || 'trash' === $post->post_status ) {
			return false;
		}
		// The excerpt is where WooCommerce keeps a product's short description.
		if ( self::content_needs_review( (string) $post->post_content ) || self::content_needs_review( (string) $post->post_excerpt ) ) {
			return true;
		}
		$elementor = get_post_meta( $post_id, '_elementor_data', true );
		$elementor = is_string( $elementor ) ? json_decode( $elementor, true ) : $elementor;
		if ( is_array( $elementor ) && self::builder_needs_review( $elementor ) ) {
			return true;
		}
		foreach ( array( 'content', 'header', 'footer' ) as $area ) {
			$bricks = get_post_meta( $post_id, '_bricks_page_' . $area . '_2', true );
			if ( is_array( $bricks ) && self::builder_needs_review( $bricks ) ) {
				return true;
			}
		}
		return false;
	}

	/** Sidebars and footers: block, text and HTML widgets. */
	private static function widgets_need_review() {
		foreach ( array( 'widget_block' => 'content', 'widget_text' => 'text', 'widget_custom_html' => 'content' ) as $option => $field ) {
			foreach ( (array) get_option( $option, array() ) as $widget ) {
				if ( is_array( $widget ) && self::content_needs_review( (string) ( $widget[ $field ] ?? '' ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Post content: blocks and shortcodes. A saved link brings its own currency. */
	public static function content_needs_review( $content ) {
		if ( false !== strpos( $content, 'wp:' . Handypay_Blocks::BLOCK ) && self::blocks_need_review( parse_blocks( $content ) ) ) {
			return true;
		}
		if ( preg_match_all( '/\[' . Handypay_Shortcode::SHORTCODE . '\b([^\]]*)\]/', $content, $found ) ) {
			foreach ( $found[1] as $attributes ) {
				if ( ! preg_match( '/\b(currency|link)\s*=\s*[\\\\"\']*\w/', $attributes ) ) {
					return true;
				}
			}
		}
		return false;
	}

	private static function blocks_need_review( array $blocks ) {
		foreach ( $blocks as $block ) {
			$attrs = (array) ( $block['attrs'] ?? array() );
			if ( Handypay_Blocks::BLOCK === ( $block['blockName'] ?? '' ) && ! empty( $attrs['amount'] ) && empty( $attrs['currency'] ) && empty( $attrs['link'] ) ) {
				return true;
			}
			if ( ! empty( $block['innerBlocks'] ) && self::blocks_need_review( $block['innerBlocks'] ) ) {
				return true;
			}
		}
		return false;
	}

	/** Elementor and Bricks store nested lists of elements with a settings array. */
	private static function builder_needs_review( array $nodes ) {
		$type = (string) ( $nodes['widgetType'] ?? ( isset( $nodes['name'] ) && is_string( $nodes['name'] ) ? $nodes['name'] : '' ) );
		if ( in_array( $type, array( 'handypay_pay', 'handypay-pay' ), true ) ) {
			$set = (array) ( $nodes['settings'] ?? array() );
			return ! empty( $set['amount'] ) && empty( $set['currency'] ) && empty( $set['link'] );
		}
		foreach ( $nodes as $node ) {
			if ( is_array( $node ) ? self::builder_needs_review( $node ) : ( is_string( $node ) && self::content_needs_review( $node ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** On HandyPay screens and the main dashboard, until every page is checked or the list is dismissed. */
	public static function maybe_render_notice() {
		$ids = get_option( self::OPTION );
		if ( ! $ids || ! is_array( $ids ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';
		if ( 'dashboard' !== $id && false === strpos( $id, 'handypay' ) ) {
			return;
		}
		$left = array_values( array_filter( $ids, array( __CLASS__, 'post_needs_review' ) ) );
		if ( $left !== $ids ) {
			update_option( self::OPTION, $left, false );
		}
		if ( ! $left ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>HandyPay:</strong> ';
		echo esc_html(
			sprintf(
				/* translators: %s: currency code */
				__( 'Check the currency on these pages. They have a pay button with no currency written in it, so it charges in your default currency, %s. In earlier versions such a button could change currency by itself. Open each page, pick the right currency for the button and update the page.', 'handypay-payments' ),
				Handypay_Settings::default_currency()
			)
		);
		echo '</p><ul style="list-style:disc;margin:0 0 8px 20px;">';
		foreach ( array_slice( $left, 0, 20 ) as $post_id ) {
			$widgets = self::WIDGETS === (int) $post_id;
			$title   = $widgets ? __( 'Widgets (sidebar or footer)', 'handypay-payments' ) : get_the_title( $post_id );
			$title   = '' !== $title ? $title : '#' . $post_id;
			$edit    = $widgets ? admin_url( 'widgets.php' ) : get_edit_post_link( $post_id );
			echo '<li>' . ( $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title ) ) . '</li>';
		}
		echo '</ul><p>';
		if ( count( $left ) > 20 ) {
			/* translators: %d: number of pages */
			echo esc_html( sprintf( __( 'And %d more.', 'handypay-payments' ), count( $left ) - 20 ) ) . ' ';
		}
		echo '<a href="' . esc_url( admin_url( 'admin.php?page=' . Handypay_Settings::MENU_SLUG ) ) . '">' . esc_html__( 'Change the default currency', 'handypay-payments' ) . '</a> · ';
		echo '<a href="' . esc_url( Handypay_Settings::dismiss_url( 'currency' ) ) . '">' . esc_html__( 'I have checked them, dismiss', 'handypay-payments' ) . '</a></p></div>';
	}
}
