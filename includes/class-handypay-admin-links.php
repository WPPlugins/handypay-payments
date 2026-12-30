<?php
/**
 * Admin → HandyPay → Payment Links.
 * List + create/edit form for reusable / one-time payment links.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Admin_Links {

	const MENU_SLUG = 'handypay-links';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 15 );
		add_action( 'admin_post_handypay_save_link', array( $this, 'handle_save' ) );
		add_action( 'admin_post_handypay_delete_link', array( $this, 'handle_delete' ) );
		add_action( 'admin_post_handypay_toggle_link', array( $this, 'handle_toggle' ) );
	}

	public function register_menu() {
		add_submenu_page(
			Handypay_Settings::PARENT_SLUG,
			__( 'Payment Buttons', 'handypay-payments'),
			__( 'Payment Buttons', 'handypay-payments'),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_page' )
		);
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		$id     = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0;
		// phpcs:enable

		if ( 'new' === $action || 'edit' === $action ) {
			$this->render_form( $id );
			return;
		}
		$this->render_list();
	}

	// ── List ────────────────────────────────────────────────────────────────

	private function render_list() {
		$rows  = Handypay_Links_Db::list_all( 100, 0 );
		$total = Handypay_Links_Db::count_all();
		$new_url = admin_url( 'admin.php?page=' . self::MENU_SLUG . '&action=new' );
		?>
		<div class="wrap handypay-wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Payment Buttons', 'handypay-payments'); ?></h1>
			<a href="<?php echo esc_url( $new_url ); ?>" class="page-title-action"><?php esc_html_e( 'Create new button', 'handypay-payments'); ?></a>

			<?php settings_errors( 'handypay_links' ); ?>

			<div class="handypay-intro-card">
				<div>
					<h2><?php esc_html_e( 'One button, three ways to use it', 'handypay-payments'); ?></h2>
					<p><?php esc_html_e( 'Create one payment button for each thing you sell — a haircut, a 1-hour consult, a deposit. Then use it however you want:', 'handypay-payments'); ?></p>
					<ul>
						<li><strong><?php esc_html_e( 'Embed on a page', 'handypay-payments'); ?></strong> — <code>[handypay_pay link="slug"]</code></li>
						<li><strong><?php esc_html_e( 'Share a URL', 'handypay-payments'); ?></strong> — paste in DMs, emails, social bios</li>
						<li><strong><?php esc_html_e( 'Drop on another site', 'handypay-payments'); ?></strong> — copy the raw HTML link</li>
					</ul>
					<p class="description"><?php esc_html_e( 'Each button has its own price, description, and (optionally) its own colors and font. Make as many as you need.', 'handypay-payments'); ?></p>
				</div>
			</div>

			<?php if ( 0 === $total ) : ?>
				<div class="hp-tablecard">
					<div class="hp-empty-state">
						<span class="hp-empty-state__icon"><?php Handypay_Icons::e( 'cursor-click', 24 ); ?></span>
						<span class="hp-empty-state__title"><?php esc_html_e( 'No buttons yet', 'handypay-payments'); ?></span>
						<span class="hp-empty-state__hint"><?php esc_html_e( 'Create your first payment button — takes about 20 seconds.', 'handypay-payments'); ?></span>
						<a class="hp-btn hp-btn--primary" style="margin-top:12px" href="<?php echo esc_url( $new_url ); ?>"><?php esc_html_e( 'Create payment button', 'handypay-payments'); ?></a>
					</div>
				</div>
			<?php else : ?>
				<div class="hp-tablecard">
				<table class="hp-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Name', 'handypay-payments'); ?></th>
							<th><?php esc_html_e( 'Amount', 'handypay-payments'); ?></th>
							<th><?php esc_html_e( 'Type', 'handypay-payments'); ?></th>
							<th><?php esc_html_e( 'Uses', 'handypay-payments'); ?></th>
							<th><?php esc_html_e( 'Status', 'handypay-payments'); ?></th>
							<th><?php esc_html_e( 'URL', 'handypay-payments'); ?></th>
							<th></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $row ) : ?>
							<?php
							$status = Handypay_Links_Db::status( $row );
							$edit   = admin_url( 'admin.php?page=' . self::MENU_SLUG . '&action=edit&id=' . (int) $row['id'] );
							$url    = self::public_url( $row['slug'] );
							$uses   = empty( $row['max_uses'] )
								? (int) $row['use_count']
								: (int) $row['use_count'] . ' / ' . (int) $row['max_uses'];
							?>
							<tr>
								<td>
									<strong><a href="<?php echo esc_url( $edit ); ?>"><?php echo esc_html( $row['name'] ); ?></a></strong>
									<div class="row-actions">
										<span><a href="<?php echo esc_url( $edit ); ?>"><?php esc_html_e( 'Edit', 'handypay-payments'); ?></a> | </span>
										<span><?php echo self::toggle_link_html( $row ); // phpcs:ignore WordPress.Security.EscapeOutput ?> | </span>
										<span class="delete"><?php echo self::delete_link_html( $row ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
									</div>
								</td>
								<td><?php echo esc_html( self::fmt_money( (int) $row['amount_cents'], $row['currency'] ) ); ?></td>
								<td>
									<?php echo empty( $row['reusable'] )
										? '<span class="handypay-pill">' . esc_html__( 'One-time', 'handypay-payments') . '</span>'
										: '<span class="handypay-pill handypay-pill--green">' . esc_html__( 'Reusable', 'handypay-payments') . '</span>'; ?>
								</td>
								<td><?php echo esc_html( $uses ); ?></td>
								<td><span class="handypay-status handypay-status--<?php echo esc_attr( $status ); ?>"><?php echo esc_html( $status ); ?></span></td>
								<td>
									<code class="handypay-url"><?php echo esc_html( $url ); ?></code>
									<div class="handypay-row-actions">
										<button class="button button-small handypay-copy" type="button" data-handypay-copy="<?php echo esc_attr( $url ); ?>" data-handypay-copy-success="<?php esc_attr_e( 'URL copied!', 'handypay-payments'); ?>"><?php esc_html_e( 'Copy URL', 'handypay-payments'); ?></button>
										<button class="button button-small handypay-copy" type="button" data-handypay-copy="<?php echo esc_attr( '[handypay_pay link="' . $row['slug'] . '"]' ); ?>" data-handypay-copy-success="<?php esc_attr_e( 'Shortcode copied!', 'handypay-payments'); ?>"><?php esc_html_e( 'Copy shortcode', 'handypay-payments'); ?></button>
									</div>
								</td>
								<td><a class="button" target="_blank" rel="noopener" href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Open ↗', 'handypay-payments'); ?></a></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	// ── Form (create / edit) ────────────────────────────────────────────────

	private function render_form( $id = 0 ) {
		$row = $id ? Handypay_Links_Db::find( $id ) : array();
		if ( $id && ! $row ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'Button not found', 'handypay-payments') . '</h1></div>';
			return;
		}
		$row = is_array( $row ) ? $row : array();
		$is_edit = ! empty( $row['id'] );

		// Field shortcuts.
		$v = function ( $key, $default = '' ) use ( $row ) {
			return $row[ $key ] ?? $default;
		};

		$amount_decimal = isset( $row['amount_cents'] ) && '' !== $row['amount_cents']
			? number_format( ( (int) $row['amount_cents'] ) / 100, 2, '.', '' )
			: '';
		?>
		<div class="wrap hp-page-wrap">
			<header class="hp-page-head">
				<h1 class="hp-page-head__title"><?php echo $is_edit ? esc_html__( 'Edit payment button', 'handypay-payments') : esc_html__( 'Create payment button', 'handypay-payments'); ?></h1>
				<div class="hp-page-head__actions">
					<a class="hp-link" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG ) ); ?>">&larr; <?php esc_html_e( 'Buttons', 'handypay-payments'); ?></a>
				</div>
			</header>

			<?php
			$d_bg    = Handypay_Settings::get( 'button_bg', '#11ac35' );
			$d_fg    = Handypay_Settings::get( 'button_text_color', '#ffffff' );
			$d_hover = Handypay_Settings::get( 'button_hover_bg', '#0b8e2a' );
			$d_rad   = (int) Handypay_Settings::get( 'button_radius', 10 );
			$d_text  = Handypay_Settings::get( 'button_text', 'Pay with HandyPay' );
			$cf      = function ( $key, $default ) use ( $v ) {
				$val = (string) $v( $key );
				$swatch = $val && preg_match( '/^#?[0-9a-fA-F]{6}$/', $val ) ? ( '#' === $val[0] ? $val : '#' . $val ) : $default;
				return array( 'val' => $val, 'swatch' => $swatch );
			};
			$c_bg    = $cf( 'button_bg', $d_bg );
			$c_fg    = $cf( 'button_text_color', $d_fg );
			$c_hover = $cf( 'button_hover_bg', $d_hover );
			?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="hp-form hp-form-grid">
				<?php wp_nonce_field( 'handypay_save_link' ); ?>
				<input type="hidden" name="action" value="handypay_save_link" />
				<?php if ( $is_edit ) : ?>
					<input type="hidden" name="id" value="<?php echo (int) $row['id']; ?>" />
				<?php endif; ?>

				<div class="hp-form-main">
					<section class="handypay-card hp-card-pad">
						<h2 class="hp-card-title"><?php esc_html_e( 'Details', 'handypay-payments'); ?></h2>
						<div class="hp-field">
							<label for="hp-name"><?php esc_html_e( 'Name', 'handypay-payments'); ?></label>
							<input id="hp-name" type="text" name="name" value="<?php echo esc_attr( (string) $v( 'name' ) ); ?>" required data-prev-name />
							<p class="hp-help"><?php esc_html_e( 'Customers see this name on the payment page and at checkout.', 'handypay-payments'); ?></p>
						</div>
						<div class="hp-field">
							<label for="hp-slug"><?php esc_html_e( 'Slug', 'handypay-payments'); ?></label>
							<input id="hp-slug" type="text" name="slug" value="<?php echo esc_attr( (string) $v( 'slug' ) ); ?>" placeholder="<?php esc_attr_e( 'auto-generated', 'handypay-payments'); ?>" />
							<?php // translators: %s is the public payment URL with a {slug} placeholder. ?>
							<p class="hp-help"><?php printf( esc_html__( 'Public URL: %s', 'handypay-payments'), '<code>' . esc_html( self::public_url( '{slug}' ) ) . '</code>' ); ?></p>
						</div>
						<div class="hp-grid-2">
							<div class="hp-field">
								<label for="hp-amount"><?php esc_html_e( 'Amount', 'handypay-payments'); ?></label>
								<input id="hp-amount" type="number" step="0.01" min="0" name="amount" value="<?php echo esc_attr( $amount_decimal ); ?>" required data-prev-amount />
							</div>
							<div class="hp-field">
								<label for="hp-cur"><?php esc_html_e( 'Currency', 'handypay-payments'); ?></label>
								<select id="hp-cur" name="currency" data-prev-cur>
									<?php foreach ( self::currencies() as $code ) : ?>
										<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $v( 'currency', Handypay_Settings::default_currency() ), $code ); ?>><?php echo esc_html( $code ); ?></option>
									<?php endforeach; ?>
								</select>
							</div>
						</div>
						<div class="hp-field">
							<label for="hp-desc"><?php esc_html_e( 'Description', 'handypay-payments'); ?></label>
							<textarea id="hp-desc" name="description" rows="3" data-prev-desc-src><?php echo esc_textarea( (string) $v( 'description' ) ); ?></textarea>
							<p class="hp-help"><?php esc_html_e( 'Shown on the public payment page above the button.', 'handypay-payments'); ?></p>
						</div>
						<div class="hp-field">
							<label for="hp-btn-text"><?php esc_html_e( 'Button text', 'handypay-payments'); ?></label>
							<input id="hp-btn-text" type="text" name="button_text" value="<?php echo esc_attr( (string) $v( 'button_text' ) ); ?>" placeholder="<?php echo esc_attr( $d_text ); ?>" data-prev-label data-default="<?php echo esc_attr( $d_text ); ?>" />
							<p class="hp-help"><?php esc_html_e( 'Leave blank to use the default from Settings.', 'handypay-payments'); ?></p>
						</div>
					</section>

					<section class="handypay-card hp-card-pad">
						<h2 class="hp-card-title"><?php esc_html_e( 'Behaviour', 'handypay-payments'); ?></h2>
						<label class="hp-switch">
							<input class="hp-switch__input" type="checkbox" name="reusable" value="1" <?php checked( 1, isset( $row['reusable'] ) ? (int) $row['reusable'] : 1 ); ?> data-handypay-reusable />
							<span class="hp-switch__track"></span>
							<span class="hp-switch__label"><?php esc_html_e( 'Reusable — can be paid more than once', 'handypay-payments'); ?></span>
						</label>
						<div class="hp-field" data-handypay-max-uses style="max-width:220px">
							<label for="hp-max"><?php esc_html_e( 'Max uses', 'handypay-payments'); ?></label>
							<input id="hp-max" type="number" min="1" name="max_uses" value="<?php echo esc_attr( (string) ( $v( 'max_uses' ) ?? '' ) ); ?>" placeholder="<?php esc_attr_e( 'Unlimited', 'handypay-payments'); ?>" />
						</div>
						<div class="hp-field" style="max-width:280px">
							<label for="hp-expires"><?php esc_html_e( 'Expires (UTC)', 'handypay-payments'); ?></label>
							<input id="hp-expires" type="datetime-local" name="expires_at" value="<?php echo esc_attr( self::to_local_dt( (string) $v( 'expires_at' ) ) ); ?>" />
							<p class="hp-help"><?php esc_html_e( 'Optional. Rejects payments after this date.', 'handypay-payments'); ?></p>
						</div>
						<label class="hp-switch">
							<input class="hp-switch__input" type="checkbox" name="require_email" value="1" <?php checked( 1, (int) $v( 'require_email', 0 ) ); ?> />
							<span class="hp-switch__track"></span>
							<span class="hp-switch__label"><?php esc_html_e( 'Ask for an email before paying', 'handypay-payments'); ?></span>
						</label>
						<label class="hp-switch">
							<input class="hp-switch__input" type="checkbox" name="active" value="1" <?php checked( 1, isset( $row['active'] ) ? (int) $row['active'] : 1 ); ?> />
							<span class="hp-switch__track"></span>
							<span class="hp-switch__label"><?php esc_html_e( 'Active — customers can pay', 'handypay-payments'); ?></span>
						</label>
					</section>

					<section class="handypay-card hp-card-pad">
						<h2 class="hp-card-title"><?php esc_html_e( 'Appearance', 'handypay-payments'); ?> <span class="hp-muted" style="font-weight:500;font-size:12.5px"><?php esc_html_e( '— optional, inherits Settings', 'handypay-payments'); ?></span></h2>
						<div class="hp-grid-2">
							<div class="hp-field">
								<label><?php esc_html_e( 'Button background', 'handypay-payments'); ?></label>
								<div class="hp-colorfield">
									<input type="color" value="<?php echo esc_attr( $c_bg['swatch'] ); ?>" data-color-for="hp-bg" />
									<input id="hp-bg" type="text" name="button_bg" value="<?php echo esc_attr( $c_bg['val'] ); ?>" placeholder="<?php echo esc_attr( $d_bg ); ?>" class="hp-color-hex" data-prev-bg data-default="<?php echo esc_attr( $d_bg ); ?>" />
								</div>
							</div>
							<div class="hp-field">
								<label><?php esc_html_e( 'Text colour', 'handypay-payments'); ?></label>
								<div class="hp-colorfield">
									<input type="color" value="<?php echo esc_attr( $c_fg['swatch'] ); ?>" data-color-for="hp-fg" />
									<input id="hp-fg" type="text" name="button_text_color" value="<?php echo esc_attr( $c_fg['val'] ); ?>" placeholder="<?php echo esc_attr( $d_fg ); ?>" class="hp-color-hex" data-prev-fg data-default="<?php echo esc_attr( $d_fg ); ?>" />
								</div>
							</div>
							<div class="hp-field">
								<label><?php esc_html_e( 'Hover background', 'handypay-payments'); ?></label>
								<div class="hp-colorfield">
									<input type="color" value="<?php echo esc_attr( $c_hover['swatch'] ); ?>" data-color-for="hp-hover" />
									<input id="hp-hover" type="text" name="button_hover_bg" value="<?php echo esc_attr( $c_hover['val'] ); ?>" placeholder="<?php echo esc_attr( $d_hover ); ?>" class="hp-color-hex" data-default="<?php echo esc_attr( $d_hover ); ?>" />
								</div>
							</div>
							<div class="hp-field">
								<label for="hp-rad"><?php esc_html_e( 'Corner radius (px)', 'handypay-payments'); ?></label>
								<input id="hp-rad" type="number" name="button_radius" value="<?php echo esc_attr( (string) ( $v( 'button_radius' ) ?? '' ) ); ?>" min="0" max="40" placeholder="<?php echo esc_attr( (string) $d_rad ); ?>" data-prev-rad data-default="<?php echo esc_attr( (string) $d_rad ); ?>" />
							</div>
						</div>
					</section>
				</div>

				<aside class="hp-form-aside">
					<section class="handypay-card hp-card-pad hp-preview-card">
						<h2 class="hp-card-title"><?php esc_html_e( 'Preview', 'handypay-payments'); ?></h2>
						<div class="hp-preview-stage">
							<p class="hp-preview-desc" data-prev-desc><?php echo esc_html( (string) $v( 'description' ) ); ?></p>
							<button type="button" class="hp-preview-btn" data-prev-btn
								style="background:<?php echo esc_attr( $c_bg['swatch'] ); ?>;color:<?php echo esc_attr( $c_fg['swatch'] ); ?>;border-radius:<?php echo (int) ( $v( 'button_radius' ) ?: $d_rad ); ?>px">
								<?php echo esc_html( $v( 'button_text' ) ?: $d_text ); ?>
							</button>
							<p class="hp-preview-amount" data-prev-amount-out></p>
						</div>
					</section>

					<div class="hp-form-actions">
						<button type="submit" class="hp-btn hp-btn--primary"><?php echo $is_edit ? esc_html__( 'Save changes', 'handypay-payments') : esc_html__( 'Create button', 'handypay-payments'); ?></button>
						<a class="hp-btn" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG ) ); ?>"><?php esc_html_e( 'Cancel', 'handypay-payments'); ?></a>
					</div>

					<?php if ( $is_edit ) : ?>
						<section class="handypay-card hp-card-pad">
							<h2 class="hp-card-title"><?php esc_html_e( 'Share', 'handypay-payments'); ?></h2>
							<div class="hp-field">
								<label><?php esc_html_e( 'Public link', 'handypay-payments'); ?></label>
								<div class="hp-share-row">
									<code><?php echo esc_html( self::public_url( $row['slug'] ) ); ?></code>
									<button class="hp-btn hp-btn--sm handypay-copy" type="button" data-handypay-copy="<?php echo esc_attr( self::public_url( $row['slug'] ) ); ?>" data-handypay-toast="<?php esc_attr_e( 'Link copied', 'handypay-payments'); ?>"><?php esc_html_e( 'Copy', 'handypay-payments'); ?></button>
								</div>
							</div>
							<div class="hp-field">
								<label><?php esc_html_e( 'Shortcode', 'handypay-payments'); ?></label>
								<div class="hp-share-row">
									<code>[handypay_pay link="<?php echo esc_attr( $row['slug'] ); ?>"]</code>
									<button class="hp-btn hp-btn--sm handypay-copy" type="button" data-handypay-copy="<?php echo esc_attr( '[handypay_pay link="' . $row['slug'] . '"]' ); ?>" data-handypay-toast="<?php esc_attr_e( 'Shortcode copied', 'handypay-payments'); ?>"><?php esc_html_e( 'Copy', 'handypay-payments'); ?></button>
								</div>
							</div>
						</section>
					<?php endif; ?>
				</aside>
			</form>
		</div>

		<?php
		// Link-editor form wiring + live preview (enqueued, not inlined).
		wp_enqueue_script( 'handypay-link-form', HANDYPAY_PLUGIN_URL . 'assets/js/handypay-link-form.js', array(), HANDYPAY_VERSION, true );
		?>
		<?php
	}

	// ── Form submission handlers ────────────────────────────────────────────

	public function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		check_admin_referer( 'handypay_save_link' );

		$id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		$data = array(
			'name'              => sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ),
			'slug'              => sanitize_title( wp_unslash( $_POST['slug'] ?? '' ) ),
			'amount_cents'      => Handypay_Shortcode::to_cents( sanitize_text_field( wp_unslash( $_POST['amount'] ?? '' ) ), sanitize_text_field( wp_unslash( $_POST['currency'] ?? Handypay_Settings::default_currency() ) ) ),
			'currency'          => sanitize_text_field( wp_unslash( $_POST['currency'] ?? Handypay_Settings::default_currency() ) ),
			'description'       => isset( $_POST['description'] ) ? wp_kses_post( wp_unslash( $_POST['description'] ) ) : '',
			'button_text'       => isset( $_POST['button_text'] ) ? sanitize_text_field( wp_unslash( $_POST['button_text'] ) ) : '',
			'reusable'          => ! empty( $_POST['reusable'] ),
			'max_uses'          => isset( $_POST['max_uses'] ) ? sanitize_text_field( wp_unslash( $_POST['max_uses'] ) ) : '',
			'active'            => ! empty( $_POST['active'] ),
			'require_email'     => ! empty( $_POST['require_email'] ),
			'expires_at'        => isset( $_POST['expires_at'] ) ? sanitize_text_field( wp_unslash( $_POST['expires_at'] ) ) : '',
			'button_bg'         => sanitize_text_field( wp_unslash( $_POST['button_bg'] ?? '' ) ),
			'button_text_color' => sanitize_text_field( wp_unslash( $_POST['button_text_color'] ?? '' ) ),
			'button_hover_bg'   => sanitize_text_field( wp_unslash( $_POST['button_hover_bg'] ?? '' ) ),
			'button_radius'     => sanitize_text_field( wp_unslash( $_POST['button_radius'] ?? '' ) ),
		);

		$result = $id ? Handypay_Links_Db::update( $id, $data ) : Handypay_Links_Db::insert( $data );

		if ( is_wp_error( $result ) ) {
			add_settings_error( 'handypay_links', 'handypay_links_failed', $result->get_error_message(), 'error' );
			set_transient( 'settings_errors', get_settings_errors(), 30 );
			$redirect = $id
				? admin_url( 'admin.php?page=' . self::MENU_SLUG . '&action=edit&id=' . $id )
				: admin_url( 'admin.php?page=' . self::MENU_SLUG . '&action=new' );
			wp_safe_redirect( $redirect );
			exit;
		}

		$new_id = $id ?: (int) $result;
		add_settings_error( 'handypay_links', 'handypay_links_saved', __( 'Payment link saved.', 'handypay-payments'), 'updated' );
		set_transient( 'settings_errors', get_settings_errors(), 30 );

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&action=edit&id=' . $new_id ) );
		exit;
	}

	public function handle_delete() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		$id = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0;
		check_admin_referer( 'handypay_delete_link_' . $id );
		Handypay_Links_Db::delete( $id );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG ) );
		exit;
	}

	public function handle_toggle() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		$id = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0;
		check_admin_referer( 'handypay_toggle_link_' . $id );
		$row = Handypay_Links_Db::find( $id );
		if ( $row ) {
			Handypay_Links_Db::update( $id, array_merge( $row, array( 'active' => empty( $row['active'] ) ) ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG ) );
		exit;
	}

	// ── Helpers ─────────────────────────────────────────────────────────────

	public static function public_url( $slug ) {
		// Plain permalinks have no address rules, so /handypay/pay/... would be "not found".
		if ( '' === (string) get_option( 'permalink_structure' ) ) {
			return home_url( '/?' . Handypay_Link_Page::QUERY_VAR . '=' . str_replace( '%', '%25', $slug ) );
		}
		return home_url( '/handypay/pay/' . $slug );
	}

	private static function fmt_money( $cents, $currency ) {
		return number_format( $cents / 100, 2 ) . ' ' . strtoupper( (string) $currency );
	}

	private static function currencies() {
		return Handypay_Settings::currency_codes();
	}

	private static function to_local_dt( $mysql_utc ) {
		if ( ! $mysql_utc ) {
			return '';
		}
		$ts = strtotime( $mysql_utc . ' UTC' );
		return $ts ? gmdate( 'Y-m-d\TH:i', $ts ) : '';
	}

	private static function toggle_link_html( array $row ) {
		$url = wp_nonce_url(
			admin_url( 'admin-post.php?action=handypay_toggle_link&id=' . (int) $row['id'] ),
			'handypay_toggle_link_' . (int) $row['id']
		);
		$label = empty( $row['active'] ) ? __( 'Activate', 'handypay-payments') : __( 'Deactivate', 'handypay-payments');
		return '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
	}

	private static function delete_link_html( array $row ) {
		$url = wp_nonce_url(
			admin_url( 'admin-post.php?action=handypay_delete_link&id=' . (int) $row['id'] ),
			'handypay_delete_link_' . (int) $row['id']
		);
		return '<a href="' . esc_url( $url ) . '" onclick="return confirm(\'' . esc_attr__( 'Delete this payment link?', 'handypay-payments') . '\');">' . esc_html__( 'Delete', 'handypay-payments') . '</a>';
	}
}
