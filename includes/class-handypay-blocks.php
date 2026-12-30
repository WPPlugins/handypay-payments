<?php
/**
 * Builder integrations for the HandyPay pay button:
 *   • Gutenberg block  (handypay/pay-button) — dynamic, server-rendered
 *   • Elementor widget (Handypay_Elementor_Widget)
 *   • Bricks element   (Handypay_Bricks_Element)
 *
 * All three render the same button by delegating to the [handypay_pay]
 * shortcode, so payment/AJAX/appearance logic lives in one place.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Blocks {

	const BLOCK = 'handypay/pay-button';

	public function __construct() {
		add_action( 'init', array( $this, 'register_block' ) );
		add_action( 'elementor/widgets/register', array( $this, 'register_elementor' ) );
		add_action( 'init', array( $this, 'register_bricks' ) );
	}

	/**
	 * Normalise builder field values into a safe [handypay_pay ...] shortcode
	 * string. Only non-empty fields are emitted so the shortcode's own defaults
	 * and saved-link hydration still apply.
	 *
	 * @param array $a Raw field values.
	 * @return string
	 */
	public static function build_shortcode( array $a ) {
		$out = array();

		$link = isset( $a['link'] ) ? sanitize_title( $a['link'] ) : '';
		if ( '' !== $link ) {
			$out['link'] = $link;
		}

		if ( ! empty( $a['amount'] ) ) {
			$out['amount'] = preg_replace( '/[^0-9.]/', '', (string) $a['amount'] );
		}
		if ( ! empty( $a['currency'] ) ) {
			$out['currency'] = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $a['currency'] ) );
		}
		foreach ( array( 'description', 'button_text' ) as $k ) {
			if ( ! empty( $a[ $k ] ) ) {
				$out[ $k ] = sanitize_text_field( (string) $a[ $k ] );
			}
		}
		foreach ( array( 'bg_color', 'text_color', 'hover_bg' ) as $k ) {
			if ( ! empty( $a[ $k ] ) ) {
				$hex = sanitize_hex_color( (string) $a[ $k ] );
				if ( $hex ) {
					$out[ $k ] = $hex;
				}
			}
		}
		// Numeric appearance fields (px / weight) — digits only.
		foreach ( array( 'radius', 'padding_x', 'padding_y', 'font_size', 'font_weight' ) as $k ) {
			if ( isset( $a[ $k ] ) && '' !== $a[ $k ] ) {
				$num = preg_replace( '/[^0-9]/', '', (string) $a[ $k ] );
				if ( '' !== $num ) {
					$out[ $k ] = $num;
				}
			}
		}
		// Font id (e.g. inter, google:roboto, custom:my-font).
		if ( ! empty( $a['font'] ) ) {
			$font = preg_replace( '/[^A-Za-z0-9:_-]/', '', (string) $a['font'] );
			if ( '' !== $font ) {
				$out['font'] = $font;
			}
		}
		if ( ! empty( $a['size'] ) && in_array( $a['size'], array( 'sm', 'md', 'lg' ), true ) ) {
			$out['size'] = $a['size'];
		}

		$str = '[handypay_pay';
		foreach ( $out as $k => $v ) {
			// esc_attr() leaves square brackets alone, so a "]" in a builder text
			// field would terminate the shortcode early — strip both brackets.
			$str .= ' ' . $k . '="' . esc_attr( str_replace( array( '[', ']' ), '', (string) $v ) ) . '"';
		}
		$str .= ']';
		return $str;
	}

	// ── Gutenberg block ─────────────────────────────────────────────────────
	public function register_block() {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		wp_register_script(
			'handypay-block',
			HANDYPAY_PLUGIN_URL . 'assets/js/handypay-block.js',
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n' ),
			HANDYPAY_VERSION,
			true
		);
		// Make the font registry available to the editor control.
		$fonts = array( array( 'value' => '', 'label' => __( 'Default (theme/settings)', 'handypay-payments') ) );
		if ( class_exists( 'Handypay_Fonts' ) ) {
			foreach ( Handypay_Fonts::all_choices() as $f ) {
				$fonts[] = array( 'value' => $f['id'], 'label' => $f['label'] . ' (' . $f['group'] . ')' );
			}
		}
		wp_localize_script(
			'handypay-block',
			'HandypayBlockData',
			array(
				'fonts'           => $fonts,
				'currency'        => Handypay_Settings::default_currency(),
				'currencyOptions' => Handypay_Settings::currency_codes(),
			)
		);

		register_block_type(
			self::BLOCK,
			array(
				'api_version'     => 2,
				'editor_script'   => 'handypay-block',
				'render_callback' => array( $this, 'render_block' ),
				'attributes'      => array(
					'amount'      => array( 'type' => 'string', 'default' => '' ),
					// No real default: the editor leaves out a value that equals the
					// default, and a page must always say what it charges.
					'currency'    => array( 'type' => 'string', 'default' => '' ),
					'description' => array( 'type' => 'string', 'default' => '' ),
					'buttonText'  => array( 'type' => 'string', 'default' => '' ),
					'link'        => array( 'type' => 'string', 'default' => '' ),
					'size'        => array( 'type' => 'string', 'default' => '' ),
					'bgColor'     => array( 'type' => 'string', 'default' => '' ),
					'textColor'   => array( 'type' => 'string', 'default' => '' ),
					'hoverBg'     => array( 'type' => 'string', 'default' => '' ),
					'radius'      => array( 'type' => 'string', 'default' => '' ),
					'paddingX'    => array( 'type' => 'string', 'default' => '' ),
					'paddingY'    => array( 'type' => 'string', 'default' => '' ),
					'fontSize'    => array( 'type' => 'string', 'default' => '' ),
					'fontWeight'  => array( 'type' => 'string', 'default' => '' ),
					'font'        => array( 'type' => 'string', 'default' => '' ),
					'align'       => array( 'type' => 'string', 'default' => '' ),
				),
			)
		);
	}

	/** Dynamic block render callback. */
	public function render_block( $attrs ) {
		$sc = self::build_shortcode(
			array(
				'amount'      => $attrs['amount'] ?? '',
				'currency'    => $attrs['currency'] ?? '',
				'description' => $attrs['description'] ?? '',
				'button_text' => $attrs['buttonText'] ?? '',
				'link'        => $attrs['link'] ?? '',
				'size'        => $attrs['size'] ?? '',
				'bg_color'    => $attrs['bgColor'] ?? '',
				'text_color'  => $attrs['textColor'] ?? '',
				'hover_bg'    => $attrs['hoverBg'] ?? '',
				'radius'      => $attrs['radius'] ?? '',
				'padding_x'   => $attrs['paddingX'] ?? '',
				'padding_y'   => $attrs['paddingY'] ?? '',
				'font_size'   => $attrs['fontSize'] ?? '',
				'font_weight' => $attrs['fontWeight'] ?? '',
				'font'        => $attrs['font'] ?? '',
			)
		);
		$align = ! empty( $attrs['align'] ) ? ' has-text-align-' . sanitize_html_class( $attrs['align'] ) : '';
		return '<div class="wp-block-handypay-pay-button' . esc_attr( $align ) . '">' . do_shortcode( $sc ) . '</div>';
	}

	// ── Elementor ─────────────────────────────────────────────────────────────
	public function register_elementor( $widgets_manager ) {
		if ( ! class_exists( '\Elementor\Widget_Base' ) ) {
			return;
		}
		require_once HANDYPAY_PLUGIN_DIR . 'includes/class-handypay-elementor-widget.php';
		$widgets_manager->register( new Handypay_Elementor_Widget() );
	}

	// ── Bricks ──────────────────────────────────────────────────────────────
	public function register_bricks() {
		if ( ! class_exists( '\Bricks\Elements' ) ) {
			return;
		}
		\Bricks\Elements::register_element( HANDYPAY_PLUGIN_DIR . 'includes/class-handypay-bricks-element.php' );
	}
}
