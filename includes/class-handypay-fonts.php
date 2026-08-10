<?php
/**
 * Font registry.
 *
 * Owns the list of fonts the merchant can pick from for the button:
 *   - "system"   → OS UI font, no download
 *   - "inter"    → the Inter family bundled with the plugin (default)
 *   - "google:*" → popular Google Fonts
 *   - "custom:*" → fonts the merchant uploaded via the Fonts admin screen
 *
 * Stores uploaded fonts as an array option: handypay_fonts
 *   [ id => [ id, label, family, file_url, weight, style ], ... ]
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Fonts {

	const OPTION       = 'handypay_fonts';
	const UPLOAD_SUBDIR = 'handypay/fonts';

	/** Common fallback stack appended to every choice. */
	const FALLBACK = '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif';

	public function __construct() {
		// SECURITY: do NOT add these filters globally. They widen WP's mime
		// allowlist and would let any user with `upload_files` cap drop font
		// binaries into wp-content/uploads. We only want them active when our
		// admin upload screen is actively handling an upload — which is why
		// Handypay_Admin_Fonts::handle_upload() temporarily attaches them
		// itself and removes them on the way out.
		//
		// This constructor is intentionally empty.
	}

	// ── Catalog ─────────────────────────────────────────────────────────────

	/** Built-in (no upload) options. Filterable. */
	public static function builtin() {
		$bundled_url = HANDYPAY_PLUGIN_URL . 'assets/css/handypay-fonts.css?ver=' . HANDYPAY_VERSION;
		$defaults = array(
			'system' => array(
				'id'         => 'system',
				'label'      => __( 'System UI (default OS font)', 'handypay-payments'),
				'family'     => self::FALLBACK,
				'stylesheet' => null,
			),
			'inter' => array(
				'id'         => 'inter',
				'label'      => __( 'Inter — bundled (recommended)', 'handypay-payments'),
				'family'     => "'Inter', " . self::FALLBACK,
				'stylesheet' => $bundled_url,
			),
		);
		return apply_filters( 'handypay_builtin_fonts', $defaults );
	}

	/** Curated Google Fonts shortcuts. Filterable. */
	public static function google() {
		$weights = '400;500;600;700';
		$defaults = array(
			// 'inter' is intentionally omitted here — Inter ships bundled (built-in)
			// above, so it doesn't need to be fetched from the Google Fonts CDN.
			'roboto'        => array( 'family' => 'Roboto',            'weights' => '400;500;700' ),
			'poppins'       => array( 'family' => 'Poppins',           'weights' => $weights ),
			'manrope'       => array( 'family' => 'Manrope',           'weights' => $weights ),
			'dm-sans'       => array( 'family' => 'DM Sans',           'weights' => '400;500;700' ),
			'plus-jakarta'  => array( 'family' => 'Plus Jakarta Sans', 'weights' => $weights ),
			'work-sans'     => array( 'family' => 'Work Sans',         'weights' => $weights ),
			'space-grotesk' => array( 'family' => 'Space Grotesk',     'weights' => '400;500;600;700' ),
		);
		return apply_filters( 'handypay_google_fonts', $defaults );
	}

	/** Custom (uploaded) fonts saved in the option. */
	public static function custom() {
		$rows = get_option( self::OPTION, array() );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The full picker list: array of { id, label, group } that the settings dropdown renders.
	 */
	public static function all_choices() {
		$out = array();
		foreach ( self::builtin() as $id => $entry ) {
			$out[] = array( 'id' => $id, 'label' => $entry['label'], 'group' => __( 'Built-in', 'handypay-payments') );
		}
		foreach ( self::google() as $id => $entry ) {
			$out[] = array(
				'id'    => 'google:' . $id,
				'label' => $entry['family'],
				'group' => __( 'Google Fonts', 'handypay-payments'),
			);
		}
		foreach ( self::custom() as $id => $entry ) {
			$out[] = array(
				'id'    => 'custom:' . $id,
				'label' => $entry['label'] ?? $entry['family'] ?? $id,
				'group' => __( 'Your uploaded fonts', 'handypay-payments'),
			);
		}
		return $out;
	}

	/**
	 * Resolve a font ID into { family_css, stylesheet_url|null, css_inline|null }.
	 * Used by the shortcode and settings preview.
	 */
	public static function resolve( $id ) {
		$id = (string) $id;

		// Back-compat: the bundled UI font was changed from the proprietary Matter
		// to the open-source Inter. Map any saved 'matter' id onto 'inter'.
		if ( 'matter' === $id ) {
			$id = 'inter';
		}

		// Custom uploaded font.
		if ( 0 === strpos( $id, 'custom:' ) ) {
			$slug   = substr( $id, 7 );
			$custom = self::custom();
			if ( isset( $custom[ $slug ] ) ) {
				$row = $custom[ $slug ];
				$family = "'" . str_replace( "'", "", (string) $row['family'] ) . "', " . self::FALLBACK;
				$inline = self::custom_font_face_css( $row );
				return array( 'family' => $family, 'stylesheet' => null, 'css_inline' => $inline );
			}
		}

		// Google font.
		if ( 0 === strpos( $id, 'google:' ) ) {
			$slug = substr( $id, 7 );
			$g    = self::google();
			if ( isset( $g[ $slug ] ) ) {
				$entry = $g[ $slug ];
				$family_param = str_replace( ' ', '+', $entry['family'] );
				$css_url = sprintf(
					'https://fonts.googleapis.com/css2?family=%s:wght@%s&display=swap',
					rawurlencode( $family_param ),
					rawurlencode( $entry['weights'] )
				);
				return array(
					'family'     => "'" . $entry['family'] . "', " . self::FALLBACK,
					'stylesheet' => $css_url,
					'css_inline' => null,
				);
			}
		}

		// Built-in.
		$builtin = self::builtin();
		if ( isset( $builtin[ $id ] ) ) {
			$entry = $builtin[ $id ];
			return array( 'family' => $entry['family'], 'stylesheet' => $entry['stylesheet'], 'css_inline' => null );
		}

		// Fallback to system.
		$sys = $builtin['system'];
		return array( 'family' => $sys['family'], 'stylesheet' => null, 'css_inline' => null );
	}

	// ── Custom font CRUD ────────────────────────────────────────────────────

	/**
	 * Register an uploaded font file under a friendly name. Returns the slug or WP_Error.
	 *
	 * @param array $data { label, family, file_url, weight, style }
	 */
	public static function save_custom( array $data ) {
		$label = sanitize_text_field( $data['label'] ?? '' );
		if ( '' === $label ) {
			return new WP_Error( 'handypay_fonts_no_label', __( 'Please name the font.', 'handypay-payments') );
		}
		$family = sanitize_text_field( $data['family'] ?? $label );
		$slug   = sanitize_title( $data['slug'] ?? $label );
		if ( '' === $slug ) {
			return new WP_Error( 'handypay_fonts_bad_slug', __( 'Invalid font slug.', 'handypay-payments') );
		}

		$file_url = esc_url_raw( (string) ( $data['file_url'] ?? '' ) );
		if ( '' === $file_url ) {
			return new WP_Error( 'handypay_fonts_no_file', __( 'Missing font file.', 'handypay-payments') );
		}

		$weight = (int) ( $data['weight'] ?? 400 );
		if ( $weight < 100 || $weight > 900 ) {
			$weight = 400;
		}
		$style = in_array( ( $data['style'] ?? 'normal' ), array( 'normal', 'italic' ), true ) ? $data['style'] : 'normal';

		$current = self::custom();
		$current[ $slug ] = array(
			'id'        => $slug,
			'slug'      => $slug,
			'label'     => $label,
			'family'    => $family,
			'file_url'  => $file_url,
			'weight'    => $weight,
			'style'     => $style,
			'added_at'  => current_time( 'mysql', true ),
		);
		update_option( self::OPTION, $current );
		return $slug;
	}

	public static function delete_custom( $slug ) {
		$current = self::custom();
		if ( ! isset( $current[ $slug ] ) ) {
			return false;
		}
		$row = $current[ $slug ];
		unset( $current[ $slug ] );
		update_option( self::OPTION, $current );

		// Try to delete the physical file (best-effort; ignore failures).
		if ( ! empty( $row['file_url'] ) ) {
			$uploads = wp_get_upload_dir();
			if ( ! empty( $uploads['baseurl'] ) && 0 === strpos( $row['file_url'], $uploads['baseurl'] ) ) {
				$rel  = ltrim( substr( $row['file_url'], strlen( $uploads['baseurl'] ) ), '/\\' );
				$path = trailingslashit( $uploads['basedir'] ) . $rel;
				if ( file_exists( $path ) ) {
					wp_delete_file( $path );
				}
			}
		}
		return true;
	}

	/** Build an @font-face block for a single custom font. */
	public static function custom_font_face_css( array $row ) {
		// Family lands inside raw CSS: allow only characters a font name needs,
		// so braces/semicolons can't break out of the declaration.
		$family   = preg_replace( '/[^A-Za-z0-9 _-]/', '', (string) $row['family'] );
		$file_url = esc_url( $row['file_url'] );
		$weight   = (int) ( $row['weight'] ?? 400 );
		$style    = $row['style'] ?? 'normal';

		// Pick a sensible `format()` hint from the extension.
		$ext = strtolower( pathinfo( wp_parse_url( $file_url, PHP_URL_PATH ) ?: '', PATHINFO_EXTENSION ) );
		$format = array(
			'woff2' => 'woff2',
			'woff'  => 'woff',
			'ttf'   => 'truetype',
			'otf'   => 'opentype',
		)[ $ext ] ?? 'truetype';

		return sprintf(
			"@font-face{font-family:'%s';src:url('%s') format('%s');font-weight:%d;font-style:%s;font-display:swap;}",
			$family,
			$file_url,
			$format,
			$weight,
			$style
		);
	}

	/** Concatenated @font-face block for every custom font. */
	public static function all_custom_font_face_css() {
		$out = '';
		foreach ( self::custom() as $row ) {
			$out .= self::custom_font_face_css( $row );
		}
		return $out;
	}

	// ── Mime allowlist (so wp_handle_upload accepts .woff/.woff2/.ttf/.otf) ──

	public static function allow_font_mimes( $mimes ) {
		$mimes['woff']  = 'font/woff';
		$mimes['woff2'] = 'font/woff2';
		$mimes['ttf']   = 'font/ttf';
		$mimes['otf']   = 'font/otf';
		return $mimes;
	}

	/** WP's "real mime" check is strict on fonts; relax just for our extensions. */
	public static function allow_font_real_mime( $data, $file, $filename, $mimes ) {
		$ext = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
		if ( in_array( $ext, array( 'woff', 'woff2', 'ttf', 'otf' ), true ) ) {
			$data['ext']             = $ext;
			$data['type']            = 'font/' . $ext;
			$data['proper_filename'] = $filename;
		}
		return $data;
	}
}
