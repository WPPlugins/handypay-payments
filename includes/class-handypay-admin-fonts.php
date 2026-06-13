<?php
/**
 * Admin → HandyPay → Fonts
 * Upload .woff2/.woff/.ttf/.otf files and name them so they appear in the
 * font dropdown on the Settings page.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Admin_Fonts {

	const MENU_SLUG = 'handypay-fonts';

	/** @var string Page hook for this screen (set in register_menu). */
	private $page_hook = '';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 18 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_handypay_upload_font', array( $this, 'handle_upload' ) );
		add_action( 'admin_post_handypay_delete_font', array( $this, 'handle_delete' ) );
	}

	public function register_menu() {
		$this->page_hook = (string) add_submenu_page(
			Handypay_Settings::PARENT_SLUG,
			__( 'Fonts', 'handypay-payments'),
			__( 'Fonts', 'handypay-payments'),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Inject the @font-face declarations for uploaded fonts as an enqueued inline
	 * style (head-timed) so the preview cells render — replaces an inline <style>.
	 */
	public function enqueue_assets( $hook ) {
		if ( $hook !== $this->page_hook ) {
			return;
		}
		$css = (string) Handypay_Fonts::all_custom_font_face_css();
		if ( '' === trim( $css ) ) {
			return;
		}
		wp_register_style( 'handypay-fonts-preview', false, array(), HANDYPAY_VERSION );
		wp_enqueue_style( 'handypay-fonts-preview' );
		wp_add_inline_style( 'handypay-fonts-preview', $css );
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$rows = Handypay_Fonts::custom();
		?>
		<div class="wrap handypay-wrap">
			<h1><?php esc_html_e( 'Fonts', 'handypay-payments'); ?></h1>

			<?php settings_errors( 'handypay_fonts' ); ?>

			<p class="description">
				<?php esc_html_e( 'Upload your own fonts (.woff2, .woff, .ttf, .otf) to use on the HandyPay button. After uploading, pick it from the font dropdown on the Settings → Appearance section.', 'handypay-payments'); ?>
			</p>

			<div class="handypay-card">
				<div class="handypay-card__head"><h2><?php esc_html_e( 'Upload a font file', 'handypay-payments'); ?></h2></div>
				<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'handypay_upload_font' ); ?>
					<input type="hidden" name="action" value="handypay_upload_font" />

					<table class="form-table" role="presentation">
						<tr>
							<th><label for="hp-font-label"><?php esc_html_e( 'Display name', 'handypay-payments'); ?></label></th>
							<td>
								<input id="hp-font-label" type="text" name="label" class="regular-text" required placeholder="<?php esc_attr_e( 'Brand Headline', 'handypay-payments'); ?>" />
								<p class="description"><?php esc_html_e( 'Shown to you in the picker. Any name works.', 'handypay-payments'); ?></p>
							</td>
						</tr>
						<tr>
							<th><label for="hp-font-family"><?php esc_html_e( 'CSS font family', 'handypay-payments'); ?></label></th>
							<td>
								<input id="hp-font-family" type="text" name="family" class="regular-text" placeholder="<?php esc_attr_e( '(defaults to the display name)', 'handypay-payments'); ?>" />
								<p class="description"><?php esc_html_e( 'The font-family the browser uses. If your font file expects a specific name, put it here exactly (e.g. "Inter Display"). Otherwise leave blank.', 'handypay-payments'); ?></p>
							</td>
						</tr>
						<tr>
							<th><label for="hp-font-weight"><?php esc_html_e( 'Weight', 'handypay-payments'); ?></label></th>
							<td>
								<select id="hp-font-weight" name="weight">
									<?php foreach ( array( 300 => 'Light', 400 => 'Regular', 500 => 'Medium', 600 => 'Semibold', 700 => 'Bold', 800 => 'Extra bold' ) as $w => $name ) : ?>
										<option value="<?php echo (int) $w; ?>" <?php selected( 400, $w ); ?>><?php echo (int) $w; ?> — <?php echo esc_html( $name ); ?></option>
									<?php endforeach; ?>
								</select>
								<select name="style">
									<option value="normal"><?php esc_html_e( 'Normal', 'handypay-payments'); ?></option>
									<option value="italic"><?php esc_html_e( 'Italic', 'handypay-payments'); ?></option>
								</select>
							</td>
						</tr>
						<tr>
							<th><label for="hp-font-file"><?php esc_html_e( 'Font file', 'handypay-payments'); ?></label></th>
							<td>
								<input id="hp-font-file" type="file" name="font_file" accept=".woff2,.woff,.ttf,.otf" required />
								<p class="description"><?php esc_html_e( 'Accepted: .woff2 (smallest, recommended), .woff, .ttf, .otf. Max 5 MB.', 'handypay-payments'); ?></p>
							</td>
						</tr>
					</table>

					<p><?php submit_button( __( 'Upload font', 'handypay-payments'), 'primary', 'submit', false ); ?></p>
				</form>
			</div>

			<div class="handypay-card">
				<div class="handypay-card__head"><h2><?php esc_html_e( 'Your uploaded fonts', 'handypay-payments'); ?></h2></div>
				<?php if ( empty( $rows ) ) : ?>
					<p class="handypay-empty"><?php esc_html_e( 'You haven\'t uploaded any custom fonts yet.', 'handypay-payments'); ?></p>
				<?php else : ?>
					<?php // @font-face for these previews is enqueued via enqueue_assets() (handypay-fonts-preview). ?>
					<table class="wp-list-table widefat fixed striped">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Name', 'handypay-payments'); ?></th>
								<th><?php esc_html_e( 'Family', 'handypay-payments'); ?></th>
								<th><?php esc_html_e( 'Weight / Style', 'handypay-payments'); ?></th>
								<th><?php esc_html_e( 'Preview', 'handypay-payments'); ?></th>
								<th><?php esc_html_e( 'Picker ID', 'handypay-payments'); ?></th>
								<th></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $rows as $row ) : ?>
								<tr>
									<td><strong><?php echo esc_html( $row['label'] ); ?></strong></td>
									<td><code><?php echo esc_html( $row['family'] ); ?></code></td>
									<td><?php echo (int) $row['weight']; ?> · <?php echo esc_html( $row['style'] ); ?></td>
									<td style="font-family: '<?php echo esc_attr( $row['family'] ); ?>', sans-serif; font-weight: <?php echo (int) $row['weight']; ?>; font-style: <?php echo esc_attr( $row['style'] ); ?>; font-size: 16px;">
										<?php echo esc_html__( 'Pay with HandyPay', 'handypay-payments'); ?>
									</td>
									<td><code>custom:<?php echo esc_html( $row['slug'] ); ?></code></td>
									<td>
										<?php
										$del_url = wp_nonce_url(
											admin_url( 'admin-post.php?action=handypay_delete_font&slug=' . rawurlencode( $row['slug'] ) ),
											'handypay_delete_font_' . $row['slug']
										);
										?>
										<a class="button" href="<?php echo esc_url( $del_url ); ?>" onclick="return confirm('<?php echo esc_js( __( 'Delete this font?', 'handypay-payments') ); ?>');"><?php esc_html_e( 'Delete', 'handypay-payments'); ?></a>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	// ── Upload handler ──────────────────────────────────────────────────────

	public function handle_upload() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		check_admin_referer( 'handypay_upload_font' );

		if ( empty( $_FILES['font_file'] ) || ! isset( $_FILES['font_file']['name'] ) ) {
			$this->fail_redirect( __( 'No file uploaded.', 'handypay-payments') );
		}

		$file = $_FILES['font_file']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$ext  = strtolower( pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array( 'woff', 'woff2', 'ttf', 'otf' ), true ) ) {
			$this->fail_redirect( __( 'Unsupported file type. Use .woff2, .woff, .ttf, or .otf.', 'handypay-payments') );
		}

		if ( (int) $file['size'] > 5 * 1024 * 1024 ) {
			$this->fail_redirect( __( 'File is larger than 5 MB. Convert to .woff2 to shrink it dramatically.', 'handypay-payments') );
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

		$label = sanitize_text_field( wp_unslash( $_POST['label'] ?? '' ) );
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

		add_settings_error( 'handypay_fonts', 'handypay_fonts_ok', __( 'Font uploaded. Pick it in Settings → Appearance → Font.', 'handypay-payments'), 'updated' );
		set_transient( 'settings_errors', get_settings_errors(), 30 );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG ) );
		exit;
	}

	public function handle_delete() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		$slug = isset( $_GET['slug'] ) ? sanitize_title( wp_unslash( $_GET['slug'] ) ) : '';
		check_admin_referer( 'handypay_delete_font_' . $slug );

		Handypay_Fonts::delete_custom( $slug );
		add_settings_error( 'handypay_fonts', 'handypay_fonts_deleted', __( 'Font deleted.', 'handypay-payments'), 'updated' );
		set_transient( 'settings_errors', get_settings_errors(), 30 );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG ) );
		exit;
	}

	/** Drop our uploads into wp-content/uploads/handypay/fonts/. */
	public function filter_upload_dir( $dirs ) {
		$dirs['subdir'] = '/' . Handypay_Fonts::UPLOAD_SUBDIR;
		$dirs['path']   = $dirs['basedir'] . $dirs['subdir'];
		$dirs['url']    = $dirs['baseurl'] . $dirs['subdir'];
		return $dirs;
	}

	private function fail_redirect( $msg ) {
		add_settings_error( 'handypay_fonts', 'handypay_fonts_err', $msg, 'error' );
		set_transient( 'settings_errors', get_settings_errors(), 30 );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG ) );
		exit;
	}
}
