<?php
/**
 * The merchant's own fonts for the pay button: the Fonts tab in Settings, and
 * the upload and delete behind it.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Admin_Fonts {

	const MENU_SLUG = 'handypay-fonts';

	/** Largest font file accepted, if the server allows that much. */
	const MAX_BYTES = 5 * MB_IN_BYTES;

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 18 );
		add_action( 'admin_post_handypay_upload_font', array( $this, 'handle_upload' ) );
		add_action( 'admin_post_handypay_delete_font', array( $this, 'handle_delete' ) );
	}

	/** Fonts used to be a page of its own. Its address still works and opens the tab. */
	public function register_menu() {
		$hook = add_submenu_page( '', __( 'Fonts', 'handypay-payments' ), __( 'Fonts', 'handypay-payments' ), 'manage_options', self::MENU_SLUG, '__return_null' );
		add_action( 'load-' . $hook, array( __CLASS__, 'back_to_tab' ) );
	}

	public static function back_to_tab() {
		wp_safe_redirect( Handypay_Settings::tab_url( 'fonts' ) );
		exit;
	}

	private static function weights() {
		return array(
			300 => __( 'Light', 'handypay-payments' ),
			400 => __( 'Regular', 'handypay-payments' ),
			500 => __( 'Medium', 'handypay-payments' ),
			600 => __( 'Semibold', 'handypay-payments' ),
			700 => __( 'Bold', 'handypay-payments' ),
			800 => __( 'Extra bold', 'handypay-payments' ),
		);
	}

	/**
	 * The Fonts tab. Its @font-face rules are added in Handypay_Settings::assets().
	 *
	 * @param array $typed What was typed when an upload failed, and font_error with the reason.
	 */
	public static function render_tab( array $typed ) {
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Handypay_UI returns escaped markup; everything else is escaped where it is printed.
		$rows    = Handypay_Fonts::custom();
		$weights = self::weights();
		$styles  = array( 'normal' => __( 'Upright', 'handypay-payments' ), 'italic' => __( 'Italic', 'handypay-payments' ) );
		echo '<section class="hpu-card"><div class="hpu-card__head"><div><h2>' . esc_html__( 'Your fonts', 'handypay-payments' ) . '</h2><p class="hpu-card__sub">'
			/* translators: %s: link to the Button look tab */
			. wp_kses( sprintf( __( 'Pick one for the pay button under %s.', 'handypay-payments' ), '<a class="hpu-link" href="' . esc_url( Handypay_Settings::tab_url( 'button' ) ) . '">' . esc_html__( 'Button look', 'handypay-payments' ) . '</a>' ), array( 'a' => array( 'href' => true, 'class' => true ) ) ) . '</p></div></div>';
		if ( $rows ) {
			echo '<div class="hpu-card__body"><div class="hpu-tablewrap"><table class="hpu-table"><thead><tr><th>' . esc_html__( 'Name', 'handypay-payments' ) . '</th><th>' . esc_html__( 'Kind', 'handypay-payments' ) . '</th><th>' . esc_html__( 'Looks like', 'handypay-payments' ) . '</th><th>' . esc_html__( 'Name in shortcodes', 'handypay-payments' ) . '</th><th><span class="hpu-sr">' . esc_html__( 'Actions', 'handypay-payments' ) . '</span></th></tr></thead><tbody>';
			foreach ( $rows as $row ) {
				$delete = array(
					'href'                   => wp_nonce_url( admin_url( 'admin-post.php?action=handypay_delete_font&slug=' . rawurlencode( $row['slug'] ) ), 'handypay_delete_font_' . $row['slug'] ),
					'size'                   => 'sm',
					/* translators: %s: name of a font */
					'data-hpu-confirm-title' => sprintf( __( 'Delete "%s"?', 'handypay-payments' ), $row['label'] ),
					'data-hpu-confirm'       => __( 'Buttons that use it change to a standard font. The file is removed from this site.', 'handypay-payments' ),
					'data-hpu-confirm-ok'    => __( 'Delete font', 'handypay-payments' ),
					'data-hpu-danger'        => true,
				);
				echo '<tr><td><span class="hpu-table__main">' . esc_html( $row['label'] ) . '</span>' . ( $row['family'] !== $row['label'] ? '<span class="hpu-table__sub">' . esc_html( $row['family'] ) . '</span>' : '' ) . '</td>'
					. '<td data-label="' . esc_attr__( 'Kind', 'handypay-payments' ) . '">' . esc_html( ( $weights[ (int) $row['weight'] ] ?? (int) $row['weight'] ) . ( 'italic' === $row['style'] ? ', ' . $styles['italic'] : '' ) ) . '</td>'
					. '<td data-label="' . esc_attr__( 'Looks like', 'handypay-payments' ) . '"><span style="' . esc_attr( "font-family:'" . preg_replace( '/[^A-Za-z0-9 _-]/', '', $row['family'] ) . "',sans-serif;font-weight:" . (int) $row['weight'] . ';font-style:' . $row['style'] . ';font-size:16px' ) . '">' . esc_html__( 'Pay with HandyPay', 'handypay-payments' ) . '</span></td>'
					. '<td data-label="' . esc_attr__( 'Name in shortcodes', 'handypay-payments' ) . '"><code class="hpu-mono">custom:' . esc_html( $row['slug'] ) . '</code></td>'
					. '<td><div class="hpu-table__actions">' . Handypay_UI::button( __( 'Delete', 'handypay-payments' ), $delete ) . '</div></td></tr>';
			}
			echo '</tbody></table></div></div>';
		} else {
			echo Handypay_UI::empty_state( 'edit', __( 'No fonts of your own yet', 'handypay-payments' ), __( 'You can already pick the built-in font or a Google font. Add your own below if your brand has one.', 'handypay-payments' ) );
		}
		echo '</section><form class="hpu-card" method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="handypay_upload_font">';
		wp_nonce_field( 'handypay_upload_font' );
		$error = (string) ( $typed['font_error'] ?? '' );
		echo '<div class="hpu-card__head"><div><h2>' . esc_html__( 'Add a font', 'handypay-payments' ) . '</h2><p class="hpu-card__sub">' . esc_html__( 'Only use fonts you are allowed to use on a website.', 'handypay-payments' ) . '</p></div></div><div class="hpu-card__body hpu-formgrid">'
			. '<div class="is-wide">' . Handypay_UI::field(
				'hp-font-file',
				__( 'Font file', 'handypay-payments' ),
				Handypay_UI::input( array( 'id' => 'hp-font-file', 'type' => 'file', 'name' => 'font_file', 'accept' => '.woff2,.woff,.ttf,.otf', 'required' => true, 'aria-describedby' => trim( ( $error ? 'hp-font-error ' : '' ) . 'hp-font-file-help' ), 'aria-invalid' => $error ? 'true' : false ) )
				. ( $error ? '<p class="hpu-error" id="hp-font-error">' . esc_html( $error ) . '</p>' : '' ),
				/* translators: %s: file size, for example "5 MB" */
				sprintf( __( 'A .woff2, .woff, .ttf or .otf file of up to %s. The .woff2 kind loads fastest.', 'handypay-payments' ), size_format( min( self::MAX_BYTES, wp_max_upload_size() ) ) )
			) . '</div>'
			. Handypay_UI::field( 'hp-font-label', __( 'Name', 'handypay-payments' ), Handypay_UI::input( array( 'id' => 'hp-font-label', 'name' => 'label', 'value' => $typed['font_label'] ?? '', 'required' => true, 'aria-describedby' => 'hp-font-label-help' ) ), __( 'What it is called in the font list. A font with the same name is replaced.', 'handypay-payments' ) )
			. Handypay_UI::field( 'hp-font-family', __( 'CSS name (optional)', 'handypay-payments' ), Handypay_UI::input( array( 'id' => 'hp-font-family', 'name' => 'family', 'value' => $typed['font_family'] ?? '', 'aria-describedby' => 'hp-font-family-help' ) ), __( 'Only if your theme needs an exact name. Otherwise the name above is used.', 'handypay-payments' ) )
			. Handypay_UI::field( 'hp-font-weight', __( 'Thickness', 'handypay-payments' ), Handypay_UI::select( array( 'id' => 'hp-font-weight', 'name' => 'weight' ), $weights, $typed['font_weight'] ?? 400 ) )
			. Handypay_UI::field( 'hp-font-style', __( 'Style', 'handypay-payments' ), Handypay_UI::select( array( 'id' => 'hp-font-style', 'name' => 'style' ), $styles, $typed['font_style'] ?? 'normal' ) )
			. '</div><div class="hpu-card__foot">' . Handypay_UI::button( __( 'Add font', 'handypay-payments' ), array( 'type' => 'submit', 'variant' => 'primary' ) ) . '</div></form>';
		// phpcs:enable
	}

	// ── Upload handler ──────────────────────────────────────────────────────

	public function handle_upload() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		check_admin_referer( 'handypay_upload_font' );

		if ( empty( $_FILES['font_file'] ) || empty( $_FILES['font_file']['name'] ) ) {
			$this->fail_redirect( __( 'Choose a font file first.', 'handypay-payments' ) );
		}
		$label = sanitize_text_field( wp_unslash( $_POST['label'] ?? '' ) );
		if ( '' === sanitize_title( $label ) ) { // before the file is stored
			$this->fail_redirect( __( 'Give the font a name with letters or numbers.', 'handypay-payments' ) );
		}

		$file = $_FILES['font_file']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$ext  = strtolower( pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array( 'woff', 'woff2', 'ttf', 'otf' ), true ) ) {
			$this->fail_redirect( __( 'This is not a font file. Choose a .woff2, .woff, .ttf or .otf file.', 'handypay-payments' ) );
		}

		if ( (int) $file['size'] > self::MAX_BYTES ) {
			$this->fail_redirect( __( 'This file is larger than 5 MB. The .woff2 kind of the same font is usually much smaller.', 'handypay-payments' ) );
		}

		// Route the upload into a HandyPay-specific subfolder.
		add_filter( 'upload_dir', array( $this, 'filter_upload_dir' ) );
		// Temporarily relax mime + real-mime checks just for this upload, so
		// .woff/.woff2/.ttf/.otf are accepted without site-wide allowlist changes.
		add_filter( 'upload_mimes', array( 'Handypay_Fonts', 'allow_font_mimes' ) );
		add_filter( 'wp_check_filetype_and_ext', array( 'Handypay_Fonts', 'allow_font_real_mime' ), 10, 4 );
		require_once ABSPATH . 'wp-admin/includes/file.php';

		$overrides = array(
			'test_form' => false,
			'mimes'     => Handypay_Fonts::allow_font_mimes( array() ),
		);
		$upload = wp_handle_upload( $file, $overrides );
		remove_filter( 'wp_check_filetype_and_ext', array( 'Handypay_Fonts', 'allow_font_real_mime' ), 10 );
		remove_filter( 'upload_mimes', array( 'Handypay_Fonts', 'allow_font_mimes' ) );
		remove_filter( 'upload_dir', array( $this, 'filter_upload_dir' ) );

		if ( isset( $upload['error'] ) ) {
			$this->fail_redirect( $upload['error'] );
		}

		$family = sanitize_text_field( wp_unslash( $_POST['family'] ?? '' ) );
		$family = '' !== $family ? $family : $label;
		$weight = absint( wp_unslash( $_POST['weight'] ?? 400 ) );
		$style  = isset( $_POST['style'] ) ? sanitize_key( wp_unslash( $_POST['style'] ) ) : 'normal';
		$style  = in_array( $style, array( 'normal', 'italic' ), true ) ? $style : 'normal';

		$result = Handypay_Fonts::save_custom(
			array(
				'label'    => $label,
				'family'   => $family,
				'slug'     => $label,
				'file_url' => $upload['url'],
				'weight'   => $weight,
				'style'    => $style,
			)
		);
		if ( is_wp_error( $result ) ) {
			$this->fail_redirect( $result->get_error_message() );
		}

		Handypay_UI::flash( __( 'Font added. You can pick it under Button look now.', 'handypay-payments' ) );
		self::back_to_tab();
	}

	public function handle_delete() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		$slug = isset( $_GET['slug'] ) ? sanitize_title( wp_unslash( $_GET['slug'] ) ) : '';
		check_admin_referer( 'handypay_delete_font_' . $slug );

		Handypay_Fonts::delete_custom( $slug );
		Handypay_UI::flash( __( 'Font deleted.', 'handypay-payments' ) );
		self::back_to_tab();
	}

	/** Drop our uploads into wp-content/uploads/handypay/fonts/. */
	public function filter_upload_dir( $dirs ) {
		$dirs['subdir'] = '/' . Handypay_Fonts::UPLOAD_SUBDIR;
		$dirs['path']   = $dirs['basedir'] . $dirs['subdir'];
		$dirs['url']    = $dirs['baseurl'] . $dirs['subdir'];
		return $dirs;
	}

	/** Back to the form with what was typed. The file itself has to be chosen again: browsers do not allow filling it in. */
	private function fail_redirect( $msg ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in handle_upload().
		Handypay_Settings::keep_typed(
			array(
				'font_error'  => $msg,
				'font_label'  => sanitize_text_field( wp_unslash( $_POST['label'] ?? '' ) ),
				'font_family' => sanitize_text_field( wp_unslash( $_POST['family'] ?? '' ) ),
				'font_weight' => absint( wp_unslash( $_POST['weight'] ?? 400 ) ),
				'font_style'  => sanitize_key( wp_unslash( $_POST['style'] ?? '' ) ),
			)
		);
		// phpcs:enable
		Handypay_UI::flash( $msg, 'error' );
		self::back_to_tab();
	}
}
