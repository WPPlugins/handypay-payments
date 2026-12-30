<?php
/**
 * Elementor widget for the HandyPay pay button. Loaded only when Elementor is
 * active (required from Handypay_Blocks::register_elementor). Renders through
 * the [handypay_pay] shortcode so all logic stays in one place.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Elementor_Widget extends \Elementor\Widget_Base {

	public function get_name() {
		return 'handypay_pay';
	}

	public function get_title() {
		return __( 'HandyPay Button', 'handypay-payments');
	}

	public function get_icon() {
		return 'eicon-button';
	}

	public function get_categories() {
		return array( 'basic' );
	}

	public function get_keywords() {
		return array( 'pay', 'payment', 'checkout', 'handypay', 'button' );
	}

	protected function register_controls() {
		$this->start_controls_section(
			'section_payment',
			array( 'label' => __( 'Payment', 'handypay-payments') )
		);

		$this->add_control(
			'link',
			array(
				'label'       => __( 'Saved link slug', 'handypay-payments'),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'description' => __( 'Optional. Use a Payment Button from HandyPay → Buttons. Overrides the fields below.', 'handypay-payments'),
			)
		);
		$this->add_control(
			'amount',
			array(
				'label'   => __( 'Amount', 'handypay-payments'),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => '',
				'placeholder' => '50.00',
			)
		);
		$this->add_control(
			'currency',
			array(
				'label'   => __( 'Currency', 'handypay-payments'),
				'type'    => \Elementor\Controls_Manager::SELECT,
				// Elementor does not save a choice that equals the default, so the
				// default is "none": every currency picked here is really stored.
				'default' => '',
				'options' => array_merge(
					/* translators: %s: currency code */
					array( '' => sprintf( __( 'Default currency (%s)', 'handypay-payments'), Handypay_Settings::default_currency() ) ),
					array_combine(
						Handypay_Settings::currency_codes(),
						Handypay_Settings::currency_codes()
					)
				),
			)
		);
		$this->add_control(
			'description',
			array(
				'label' => __( 'Description', 'handypay-payments'),
				'type'  => \Elementor\Controls_Manager::TEXT,
			)
		);
		$this->add_control(
			'button_text',
			array(
				'label' => __( 'Button text', 'handypay-payments'),
				'type'  => \Elementor\Controls_Manager::TEXT,
			)
		);
		$this->end_controls_section();

		$this->start_controls_section(
			'section_style',
			array(
				'label' => __( 'Appearance', 'handypay-payments'),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			)
		);
		$this->add_control(
			'size',
			array(
				'label'   => __( 'Size', 'handypay-payments'),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => '',
				'options' => array(
					''   => __( 'Default', 'handypay-payments'),
					'sm' => __( 'Small', 'handypay-payments'),
					'md' => __( 'Medium', 'handypay-payments'),
					'lg' => __( 'Large', 'handypay-payments'),
				),
			)
		);
		$this->add_control(
			'bg_color',
			array(
				'label' => __( 'Background colour', 'handypay-payments'),
				'type'  => \Elementor\Controls_Manager::COLOR,
			)
		);
		$this->add_control(
			'text_color',
			array(
				'label' => __( 'Text colour', 'handypay-payments'),
				'type'  => \Elementor\Controls_Manager::COLOR,
			)
		);
		$this->add_control(
			'hover_bg',
			array(
				'label' => __( 'Hover background', 'handypay-payments'),
				'type'  => \Elementor\Controls_Manager::COLOR,
			)
		);
		$this->add_control(
			'radius',
			array(
				'label'   => __( 'Corner radius (px)', 'handypay-payments'),
				'type'    => \Elementor\Controls_Manager::NUMBER,
				'min'     => 0,
				'max'     => 80,
			)
		);
		$this->add_control(
			'padding_x',
			array(
				'label' => __( 'Padding X (px)', 'handypay-payments'),
				'type'  => \Elementor\Controls_Manager::NUMBER,
				'min'   => 0,
			)
		);
		$this->add_control(
			'padding_y',
			array(
				'label' => __( 'Padding Y (px)', 'handypay-payments'),
				'type'  => \Elementor\Controls_Manager::NUMBER,
				'min'   => 0,
			)
		);
		$this->add_control(
			'font_size',
			array(
				'label' => __( 'Font size (px)', 'handypay-payments'),
				'type'  => \Elementor\Controls_Manager::NUMBER,
				'min'   => 8,
			)
		);
		$this->add_control(
			'font_weight',
			array(
				'label'   => __( 'Font weight', 'handypay-payments'),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => '',
				'options' => array(
					''    => __( 'Default', 'handypay-payments'),
					'400' => '400',
					'500' => '500',
					'600' => '600',
					'700' => '700',
					'800' => '800',
				),
			)
		);
		$this->add_control(
			'font',
			array(
				'label'   => __( 'Font', 'handypay-payments'),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => '',
				'options' => self::font_options(),
			)
		);
		$this->end_controls_section();
	}

	/** Build the font dropdown from the HandyPay font registry. */
	private static function font_options() {
		$opts = array( '' => __( 'Default (theme/settings)', 'handypay-payments') );
		if ( class_exists( 'Handypay_Fonts' ) ) {
			foreach ( Handypay_Fonts::all_choices() as $f ) {
				$opts[ $f['id'] ] = $f['label'] . ' (' . $f['group'] . ')';
			}
		}
		return $opts;
	}

	protected function render() {
		$s = $this->get_settings_for_display();
		echo do_shortcode( Handypay_Blocks::build_shortcode( $s ) ); // phpcs:ignore WordPress.Security.EscapeOutput
	}
}
