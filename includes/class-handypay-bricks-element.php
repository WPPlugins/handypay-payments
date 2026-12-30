<?php
/**
 * Bricks builder element for the HandyPay pay button. Registered only when
 * Bricks is active (via Handypay_Blocks::register_bricks). Renders through the
 * [handypay_pay] shortcode.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( '\Bricks\Element' ) ) {
	return;
}

class Handypay_Bricks_Element extends \Bricks\Element {

	public $category = 'general';
	public $name     = 'handypay-pay';
	public $icon     = 'ti-credit-card';

	public function get_label() {
		return esc_html__( 'HandyPay Button', 'handypay-payments');
	}

	public function set_controls() {
		$this->controls['link'] = array(
			'tab'         => 'content',
			'label'       => esc_html__( 'Saved link slug', 'handypay-payments'),
			'type'        => 'text',
			'description' => esc_html__( 'Optional. Overrides the amount fields below.', 'handypay-payments'),
		);
		$this->controls['amount'] = array(
			'tab'         => 'content',
			'label'       => esc_html__( 'Amount', 'handypay-payments'),
			'type'        => 'text',
			'placeholder' => '50.00',
		);
		$this->controls['currency'] = array(
			'tab'     => 'content',
			'label'   => esc_html__( 'Currency', 'handypay-payments'),
			'type'    => 'select',
			'options' => array_combine(
				Handypay_Settings::currency_codes(),
				Handypay_Settings::currency_codes()
			),
			'default' => Handypay_Settings::default_currency(),
		);
		$this->controls['description'] = array(
			'tab'   => 'content',
			'label' => esc_html__( 'Description', 'handypay-payments'),
			'type'  => 'text',
		);
		$this->controls['button_text'] = array(
			'tab'   => 'content',
			'label' => esc_html__( 'Button text', 'handypay-payments'),
			'type'  => 'text',
		);
		$this->controls['size'] = array(
			'tab'     => 'content',
			'label'   => esc_html__( 'Size', 'handypay-payments'),
			'type'    => 'select',
			'options' => array(
				'sm' => esc_html__( 'Small', 'handypay-payments'),
				'md' => esc_html__( 'Medium', 'handypay-payments'),
				'lg' => esc_html__( 'Large', 'handypay-payments'),
			),
		);
		$this->controls['bg_color'] = array(
			'tab'   => 'content',
			'label' => esc_html__( 'Background colour', 'handypay-payments'),
			'type'  => 'color',
		);
		$this->controls['text_color'] = array(
			'tab'   => 'content',
			'label' => esc_html__( 'Text colour', 'handypay-payments'),
			'type'  => 'color',
		);
		$this->controls['hover_bg'] = array(
			'tab'   => 'content',
			'label' => esc_html__( 'Hover background', 'handypay-payments'),
			'type'  => 'color',
		);
		$this->controls['radius'] = array(
			'tab'   => 'content',
			'label' => esc_html__( 'Corner radius (px)', 'handypay-payments'),
			'type'  => 'number',
		);
		$this->controls['padding_x'] = array(
			'tab'   => 'content',
			'label' => esc_html__( 'Padding X (px)', 'handypay-payments'),
			'type'  => 'number',
		);
		$this->controls['padding_y'] = array(
			'tab'   => 'content',
			'label' => esc_html__( 'Padding Y (px)', 'handypay-payments'),
			'type'  => 'number',
		);
		$this->controls['font_size'] = array(
			'tab'   => 'content',
			'label' => esc_html__( 'Font size (px)', 'handypay-payments'),
			'type'  => 'number',
		);
		$this->controls['font_weight'] = array(
			'tab'     => 'content',
			'label'   => esc_html__( 'Font weight', 'handypay-payments'),
			'type'    => 'select',
			'options' => array(
				'400' => '400',
				'500' => '500',
				'600' => '600',
				'700' => '700',
				'800' => '800',
			),
		);
		$this->controls['font'] = array(
			'tab'     => 'content',
			'label'   => esc_html__( 'Font', 'handypay-payments'),
			'type'    => 'select',
			'options' => self::font_options(),
		);
	}

	private static function font_options() {
		$opts = array();
		if ( class_exists( 'Handypay_Fonts' ) ) {
			foreach ( Handypay_Fonts::all_choices() as $f ) {
				$opts[ $f['id'] ] = $f['label'] . ' (' . $f['group'] . ')';
			}
		}
		return $opts;
	}

	public function render() {
		$s    = $this->settings;
		$args = array(
			'link'        => $s['link'] ?? '',
			'amount'      => $s['amount'] ?? '',
			'currency'    => $s['currency'] ?? '',
			'description' => $s['description'] ?? '',
			'button_text' => $s['button_text'] ?? '',
			'size'        => $s['size'] ?? '',
			'bg_color'    => isset( $s['bg_color']['hex'] ) ? $s['bg_color']['hex'] : '',
			'text_color'  => isset( $s['text_color']['hex'] ) ? $s['text_color']['hex'] : '',
			'hover_bg'    => isset( $s['hover_bg']['hex'] ) ? $s['hover_bg']['hex'] : '',
			'radius'      => $s['radius'] ?? '',
			'padding_x'   => $s['padding_x'] ?? '',
			'padding_y'   => $s['padding_y'] ?? '',
			'font_size'   => $s['font_size'] ?? '',
			'font_weight' => $s['font_weight'] ?? '',
			'font'        => $s['font'] ?? '',
		);
		// phpcs:ignore WordPress.Security.EscapeOutput
		echo "<div {$this->render_attributes( '_root' )}>" . do_shortcode( Handypay_Blocks::build_shortcode( $args ) ) . '</div>';
	}
}
