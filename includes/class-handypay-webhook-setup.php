<?php
/**
 * Keeps this site's payment confirmations (the HandyPay webhook) registered.
 *
 * HandyPay holds at most one active endpoint per URL and returns its signing
 * secret only when the endpoint is created or its secret is rotated. Live and
 * test are separate worlds: each has its own key, endpoint, secret and state.
 *
 * Nothing here runs for visitors. A check happens when a key is saved, when an
 * admin asks for one, and once a day on an admin page load.
 *
 * @package Handypay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Handypay_Webhook_Setup {

	/**
	 * Per-mode state: status, message, url, endpoint_id, rev, checked_at,
	 * next_check, renewed_at, last_error, plus
	 *  - home:    fingerprint of this site's address when url was registered or
	 *             confirmed. Not the address itself: tools that copy a shop
	 *             rewrite every address they find in the database, and the copy
	 *             would then pass for the shop;
	 *  - seen:    the same for the last check;
	 *  - halfway: a run began to replace the secret or endpoint and did not
	 *             finish, so what we hold may be wrong.
	 */
	const STATE_OPTION = 'handypay_webhook_state';

	const REPAIR_ACTION = 'handypay_repair_webhook';

	/** True while this class saves settings itself, so its own save never starts another sync. */
	private static $busy = false;

	/** True while a key is saved by a page that tells the merchant itself how it went. */
	public static $quiet = false;

	/** The run in progress began on a site whose confirmations went to another address. */
	private static $was_moved = false;

	public static function init() {
		add_action( 'update_option_' . Handypay_Settings::OPTION_NAME, array( __CLASS__, 'on_settings_saved' ), 10, 2 );
		add_action( 'admin_init', array( __CLASS__, 'maybe_check' ), 30 );
		add_action( 'admin_post_' . self::REPAIR_ACTION, array( __CLASS__, 'handle_repair' ) );
	}

	// ── State ───────────────────────────────────────────────────────────────

	/** Settings key that holds the API key for a mode. */
	public static function key_slot( $mode ) {
		return 'test' === $mode ? 'test_api_key' : 'api_key';
	}

	/** Settings key that holds the signing secret for a mode. */
	public static function secret_slot( $mode ) {
		return 'test' === $mode ? 'test_webhook_secret' : 'webhook_secret';
	}

	/** The mode the site takes payments in right now. */
	public static function active_mode() {
		return Handypay_Settings::is_test_mode() ? 'test' : 'live';
	}

	/** @return array{status:string,message:string,url:string,endpoint_id:string,rev:int,checked_at:int,next_check:int,renewed_at:int,last_error:string,home:string,seen:string,halfway:int,tried_rev:int} */
	public static function state( $mode ) {
		$all = get_option( self::STATE_OPTION, array() );
		return array_merge(
			array(
				'status'      => '', // '' | ok | partial | working | failed | moved | local ('unknown' is only returned, never saved)
				'message'     => '',
				'url'         => '',
				'endpoint_id' => '',
				'rev'         => 0,
				'checked_at'  => 0,
				'next_check'  => 0,
				'renewed_at'  => 0,
				'last_error'  => '',
				'home'        => '',
				'seen'        => '',
				'halfway'     => 0,
				'tried_rev'   => 0,
				'cause'       => '', // why HandyPay did not answer, see Handypay_Service_Hub::error_state(), or 'address' for one HandyPay cannot reach
				'last_error_at' => 0,
			),
			is_array( $all ) && isset( $all[ $mode ] ) && is_array( $all[ $mode ] ) ? $all[ $mode ] : array()
		);
	}

	private static function save_state( $mode, array $fields ) {
		$all          = get_option( self::STATE_OPTION, array() );
		$all          = is_array( $all ) ? $all : array();
		$all[ $mode ] = array_merge( self::state( $mode ), $fields, array( 'seen' => self::site_home() ) );
		update_option( self::STATE_OPTION, $all, false );
		return $all[ $mode ];
	}

	private static function fail( $mode, $message, $status = 'failed', $retry_in = HOUR_IN_SECONDS, $cause = '' ) {
		return self::save_state(
			$mode,
			array(
				'status'     => $status,
				'message'    => (string) $message,
				'cause'      => $cause,
				'checked_at' => time(),
				'next_check' => time() + $retry_in,
			)
		);
	}

	/**
	 * HandyPay could not be asked. That says nothing about the confirmations
	 * themselves, so a connection last seen working is not reported as broken
	 * and, above all, not replaced. Only a refused key is a real answer.
	 */
	private static function not_answered( $mode, WP_Error $error ) {
		$data  = $error->get_error_data();
		$code  = is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
		$state = self::state( $mode );
		// Right after an update there is no state yet, but a stored secret says
		// that confirmations were set up before.
		$was_fine = in_array( $state['status'], array( 'ok', 'partial', 'moved' ), true ) || ( '' === $state['status'] && '' !== (string) Handypay_Settings::get( self::secret_slot( $mode ), '' ) );
		if ( ! $was_fine || in_array( $code, array( 401, 403 ), true ) ) {
			$cause = Handypay_Service_Hub::error_state( $error->get_error_code(), $code );
			return self::fail( $mode, $error->get_error_message(), 'failed', HOUR_IN_SECONDS, 'unknown' === $cause ? '' : $cause );
		}
		self::save_state( $mode, array( 'tried_rev' => Handypay_Settings::WEBHOOK_EVENTS_REV, 'next_check' => time() + HOUR_IN_SECONDS ) );
		return array_merge( $state, array( 'status' => 'unknown', 'message' => $error->get_error_message() ) );
	}

	private static function done( $mode, $url, $row, $rev = Handypay_Settings::WEBHOOK_EVENTS_REV ) {
		return self::save_state(
			$mode,
			array(
				'status'      => 'ok',
				'message'     => '',
				'cause'       => '',
				'url'         => $url,
				'home'        => self::site_home(),
				'halfway'     => 0,
				'endpoint_id' => (string) ( $row['id'] ?? '' ),
				'rev'         => $rev,
				'checked_at'  => time(),
				'next_check'  => time() + DAY_IN_SECONDS,
			)
		);
	}

	// ── When to sync ────────────────────────────────────────────────────────

	/**
	 * A key was saved. A new key may belong to another account, whose events the
	 * stored secret would still accept, so that mode's old secret is dropped and
	 * the endpoint is set up again with the new key.
	 */
	public static function on_settings_saved( $old, $new ) {
		if ( self::$busy || ! is_array( $new ) ) {
			return;
		}
		$old = is_array( $old ) ? $old : array();
		foreach ( array( 'live', 'test' ) as $mode ) {
			$key_slot    = self::key_slot( $mode );
			$secret_slot = self::secret_slot( $mode );
			if ( ! self::changed( $old, $new, $key_slot ) ) {
				continue;
			}
			// A secret saved together with the key belongs to it and stays.
			if ( ! empty( $new[ $secret_slot ] ) && ! self::changed( $old, $new, $secret_slot ) ) {
				self::store_secret( $mode, '' );
			}
			// Forget the old account's endpoint; the next admin load sets up the new one.
			self::save_state(
				$mode,
				array( 'status' => '', 'message' => '', 'url' => '', 'home' => '', 'halfway' => 0, 'endpoint_id' => '', 'rev' => 0, 'next_check' => 0, 'last_error' => '', 'last_error_at' => 0, 'cause' => '' )
			);
			if ( ! self::can_call_api() || '' === (string) Handypay_Settings::get( $key_slot, '' ) ) {
				continue;
			}
			$state = self::sync( $mode, 'setup' );
			if ( ! self::$quiet ) {
				self::tell( $mode, $state );
			}
		}
	}

	/** Say what is wrong with the confirmations after a key was saved. Nothing when they are set up. */
	public static function tell( $mode, array $state ) {
		if ( 'local' === $state['status'] ) {
			add_settings_error( Handypay_Settings::OPTION_NAME, 'handypay_wh_local', esc_html( self::local_text( $mode ) ), 'info' );
		} elseif ( 'ok' !== $state['status'] ) {
			add_settings_error( Handypay_Settings::OPTION_NAME, 'handypay_wh_' . $mode, esc_html( self::problem_text( $mode, $state ) ), 'warning' );
		}
	}

	private static function changed( array $old, array $new, $slot ) {
		$before = (string) ( $old[ $slot ] ?? '' );
		$after  = (string) ( $new[ $slot ] ?? '' );
		return $before !== $after && Handypay_Crypto::decrypt( $before ) !== Handypay_Crypto::decrypt( $after );
	}

	/** Only an admin's own page load may talk to the API; visitors never wait for it. */
	private static function can_call_api() {
		return did_action( 'admin_init' ) && ! wp_doing_ajax() && current_user_can( 'manage_options' );
	}

	/** Daily check on an admin page load, one mode at a time. Cost when nothing is due: one option read. */
	public static function maybe_check() {
		if ( ! self::can_call_api() ) {
			return;
		}
		foreach ( array( 'live', 'test' ) as $mode ) {
			if ( self::is_due( $mode ) && '' !== (string) Handypay_Settings::get( self::key_slot( $mode ), '' ) ) {
				self::sync( $mode, 'auto' );
				return;
			}
		}
	}

	private static function is_due( $mode ) {
		$state = self::state( $mode );
		if ( 'production' !== wp_get_environment_type() ) {
			return time() >= (int) $state['next_check']; // run() only postpones the check there
		}
		return time() >= (int) $state['next_check']
			// Moved to another address, for example from a developer's computer to the real site.
			|| ( '' !== $state['seen'] && self::site_home() !== $state['seen'] )
			|| ( ( 'local' === $state['status'] || 'address' === $state['cause'] ) && self::is_public_url( rest_url( 'handypay/v1/webhook' ) ) )
			// The suspension was lifted.
			|| ( 'suspended' === $state['cause'] && ! Handypay_Api_Client::is_suspended() )
			// A plugin update changed the event list: at once, then hourly while HandyPay does not answer.
			|| ( 'ok' === $state['status'] && max( (int) $state['rev'], (int) $state['tried_rev'] ) < Handypay_Settings::WEBHOOK_EVENTS_REV );
	}

	public static function repair_url() {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::REPAIR_ACTION ), self::REPAIR_ACTION );
	}

	/** admin-post.php handler for "Repair connection". */
	public static function handle_repair() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( -1 );
		}
		check_admin_referer( self::REPAIR_ACTION );
		self::report( 'repair' );
		set_transient( 'settings_errors', get_settings_errors(), 30 );
		wp_safe_redirect( admin_url( 'admin.php?page=' . Handypay_Settings::MENU_SLUG . '&settings-updated=1' ) );
		exit;
	}

	/** Sync every mode that has a key and add the result to the settings messages. */
	public static function report( $how ) {
		foreach ( array( 'live', 'test' ) as $mode ) {
			if ( '' === (string) Handypay_Settings::get( self::key_slot( $mode ), '' ) ) {
				continue;
			}
			$state = self::sync( $mode, $how );
			$code  = 'handypay_wh_' . $mode;
			if ( 'ok' === $state['status'] && '' === $state['last_error'] ) {
				$text = 'test' === $mode
					? __( 'Payment confirmations are set up for test mode.', 'handypay-payments' )
					: __( 'Payment confirmations are set up for live payments.', 'handypay-payments' );
				add_settings_error( Handypay_Settings::OPTION_NAME, $code, $text, 'updated' );
			} elseif ( 'local' === $state['status'] ) {
				add_settings_error( Handypay_Settings::OPTION_NAME, 'handypay_wh_local', esc_html( self::local_text( $mode ) ), 'info' );
			} else {
				add_settings_error( Handypay_Settings::OPTION_NAME, $code, esc_html( self::problem_text( $mode, $state ) ), 'error' );
			}
		}
	}

	/** Do the settings come from another address, so this is a copy of a shop that has the same key? */
	public static function is_copy( $mode ) {
		$home = self::state( $mode )['home'];
		return '' !== $home && self::site_home() !== $home;
	}

	/**
	 * Take this site's own endpoints off HandyPay, before its key is removed
	 * (Disconnect in Settings). Endpoints of other sites are left alone.
	 *
	 * @param string $mode 'live' | 'test'.
	 * @return true|WP_Error
	 */
	public static function remove( $mode ) {
		$key = (string) Handypay_Settings::get( self::key_slot( $mode ), '' );
		if ( '' === $key ) {
			return true;
		}
		$client = new Handypay_Api_Client( null, $key );
		$list   = $client->list_webhook_endpoints();
		if ( is_wp_error( $list ) ) {
			return $list;
		}
		$rows   = isset( $list['data'] ) && is_array( $list['data'] ) ? $list['data'] : $list;
		$ours   = self::site_urls( rest_url( 'handypay/v1/webhook' ), self::state( $mode ) );
		$result = true;
		foreach ( (array) $rows as $row ) {
			if ( ! is_array( $row ) || empty( $row['id'] ) || empty( $row['url'] ) || ( isset( $row['isActive'] ) && ! $row['isActive'] )
				|| ! in_array( untrailingslashit( (string) $row['url'] ), $ours, true ) ) {
				continue;
			}
			$gone = $client->delete_webhook_endpoint( $row['id'] );
			if ( is_wp_error( $gone ) ) {
				$result = $gone;
			}
		}
		return $result;
	}

	// ── Sync ────────────────────────────────────────────────────────────────

	/**
	 * Make sure HandyPay has one active endpoint for this site, with the current
	 * event list, whose secret we hold.
	 *
	 * @param string $mode 'live' | 'test'.
	 * @param string $how  'auto' (daily) and 'check' never adopt a new web address;
	 *                     'setup' (new key) does; 'repair' also renews the secret.
	 * @return array The mode's state.
	 */
	public static function sync( $mode, $how = 'check' ) {
		if ( ! Handypay_Db::lock( 'webhook_' . $mode, 2 * MINUTE_IN_SECONDS ) ) {
			return array_merge( self::state( $mode ), array( 'status' => 'failed', 'message' => __( 'Another check is running. Try again in two minutes.', 'handypay-payments' ) ) );
		}
		// Another page load may have finished this job after ours began: read again.
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( Handypay_Settings::OPTION_NAME, 'options' );
		wp_cache_delete( self::STATE_OPTION, 'options' );
		$state = 'auto' === $how && ! self::is_due( $mode ) ? self::state( $mode ) : self::run( $mode, $how );
		Handypay_Db::unlock( 'webhook_' . $mode );
		return $state;
	}

	private static function run( $mode, $how ) {
		$url = rest_url( 'handypay/v1/webhook' );
		if ( ! self::is_public_url( $url ) ) {
			if ( self::is_local( $url ) ) {
				return self::fail( $mode, '', 'local', DAY_IN_SECONDS );
			}
			// Set up before, or by hand: this page was opened over http, or a proxy adds the https.
			if ( '' !== (string) Handypay_Settings::get( self::secret_slot( $mode ), '' ) ) {
				$old = in_array( self::state( $mode )['cause'], array( 'address', 'suspended' ), true ) ? array( 'status' => '', 'message' => '', 'cause' => '' ) : array(); // no longer true
				return self::save_state( $mode, $old + array( 'next_check' => time() + HOUR_IN_SECONDS ) );
			}
			// A real shop: customers pay real money here, so this is a fault and not a detail.
			return self::fail(
				$mode,
				0 === strpos( $url, 'https://' )
					? __( 'HandyPay can only reach this site on the standard https port.', 'handypay-payments' )
					: __( 'WordPress is set to an http address, and HandyPay sends confirmations over https only. If your shop opens with https, change both addresses under Settings > General to https. If not, ask your hosting company for https.', 'handypay-payments' ),
				'failed',
				HOUR_IN_SECONDS,
				'address'
			);
		}
		if ( 'auto' === $how && 'production' !== wp_get_environment_type() ) {
			return self::save_state( $mode, array( 'next_check' => time() + DAY_IN_SECONDS ) );
		}
		$state  = self::state( $mode );
		self::$was_moved = 'moved' === $state['status'];
		$secret = (string) Handypay_Settings::get( self::secret_slot( $mode ), '' );
		$client = new Handypay_Api_Client( null, (string) Handypay_Settings::get( self::key_slot( $mode ), '' ) );

		$list = $client->list_webhook_endpoints();
		if ( is_wp_error( $list ) ) {
			return self::not_answered( $mode, $list );
		}
		$rows = isset( $list['data'] ) && is_array( $list['data'] ) ? $list['data'] : $list;

		// Only rows for this site's own address are ever touched.
		$ours    = self::site_urls( $url, $state );
		$active  = array();
		$off     = array();
		$others  = false;
		foreach ( (array) $rows as $row ) {
			if ( ! is_array( $row ) || empty( $row['id'] ) || empty( $row['url'] ) ) {
				continue;
			}
			$is_active = ! isset( $row['isActive'] ) || ! empty( $row['isActive'] );
			if ( ! in_array( untrailingslashit( (string) $row['url'] ), $ours, true ) ) {
				$others = $others || ( $is_active && false !== strpos( (string) $row['url'], 'handypay/v1/webhook' ) );
			} elseif ( $is_active ) {
				$active[] = $row;
			} else {
				$off[] = $row;
			}
		}

		$restored = $off && ! $active; // HandyPay had stopped sending

		// A copy of the site holds the same key. Never let it sign itself up on
		// its own, or it would start acting on the real shop's payments.
		if ( in_array( $how, array( 'auto', 'check' ), true ) && ! $active ) {
			$moved = '' !== $state['home'] ? self::site_home() !== $state['home'] : ( '' !== $secret && $others && ! $off );
			if ( $moved ) {
				return self::fail( $mode, '', 'moved', DAY_IN_SECONDS );
			}
		}

		// A secret fixed in wp-config.php cannot be replaced from here.
		if ( 'live' === $mode && defined( 'HANDYPAY_WEBHOOK_SECRET' ) ) {
			return $active
				? self::done( $mode, $url, $active[0] )
				: self::fail( $mode, __( 'HANDYPAY_WEBHOOK_SECRET is set in wp-config.php, but HandyPay has no active connection for this site. Remove that line, then press Repair connection.', 'handypay-payments' ) );
		}

		$keep  = null;
		$stale = array();
		foreach ( $active as $row ) {
			if ( self::has_all_events( $row ) && ( null === $keep || (string) $row['id'] === $state['endpoint_id'] ) ) {
				$keep = $row;
			}
		}
		foreach ( $active as $row ) {
			if ( ! $keep || $row['id'] !== $keep['id'] ) {
				$stale[] = $row;
			}
		}

		$renew = 'repair' === $how
			|| '' === $secret
			|| $state['halfway']
			|| $stale
			|| ( '' !== $state['endpoint_id'] && $keep && (string) $keep['id'] !== $state['endpoint_id'] )
			|| ( $keep && self::signature_rejected( $keep, (int) $state['renewed_at'] ) );

		self::save_state( $mode, 'repair' === $how ? array( 'last_error' => '', 'last_error_at' => 0 ) : self::last_error( $state, $keep, $active ? array() : $off ) );
		if ( $keep && ! $renew ) {
			return self::done( $mode, (string) $keep['url'], $keep );
		}

		// From here a crash could leave the site half connected, so say so first:
		// the next admin load after five minutes picks it up.
		self::save_state( $mode, array( 'status' => 'working', 'message' => '', 'halfway' => 1, 'next_check' => time() + 5 * MINUTE_IN_SECONDS ) );

		if ( $keep ) {
			$resp = $client->rotate_webhook_secret( $keep['id'] );
			if ( ! is_wp_error( $resp ) ) {
				if ( ! self::keep_secret( $mode, $resp ) ) {
					return self::fail( $mode, __( 'The signing secret could not be saved on this site.', 'handypay-payments' ) );
				}
				foreach ( $stale as $row ) {
					$client->delete_webhook_endpoint( $row['id'] );
				}
				return self::done( $mode, (string) $keep['url'], $keep );
			}
			if ( 'webhook_not_found' !== $resp->get_error_code() ) {
				// The secret may have changed although the answer got lost.
				return self::fail( $mode, $resp->get_error_message(), 'failed', 5 * MINUTE_IN_SECONDS );
			}
			$restored = true; // switched off between the list and the rotate
		}

		// HandyPay refuses a second active endpoint for the same address, so an
		// outdated one has to go before its replacement can be registered.
		foreach ( $stale as $row ) {
			$gone = $client->delete_webhook_endpoint( $row['id'] );
			if ( is_wp_error( $gone ) ) {
				return self::fail( $mode, $gone->get_error_message() );
			}
		}
		$rev  = Handypay_Settings::WEBHOOK_EVENTS_REV;
		$resp = $client->register_webhook( $url, Handypay_Settings::webhook_events() );
		if ( is_wp_error( $resp ) && $stale ) {
			// The old endpoint is gone. Put its own event list back rather than
			// leave the site with nothing.
			$retry = $client->register_webhook( $url, (array) $stale[0]['events'] );
			if ( ! is_wp_error( $retry ) ) {
				$resp = $retry;
				$rev  = 0;
			}
		}
		if ( is_wp_error( $resp ) ) {
			return self::fail( $mode, $resp->get_error_message(), 'failed', $stale ? 5 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS );
		}
		if ( ! self::keep_secret( $mode, $resp ) ) {
			return self::fail( $mode, __( 'The signing secret could not be saved on this site.', 'handypay-payments' ) );
		}
		$state = self::done( $mode, $url, $resp, $rev );
		if ( 0 === $rev ) {
			$state = self::fail( $mode, '', 'partial' );
		}
		if ( 'live' === $mode && 'repair' === $how && self::$was_moved ) {
			Handypay_Settings::flag_notice( 'webhook_moved' );
		} elseif ( $restored && '' !== $secret && 'live' === $mode ) {
			Handypay_Settings::flag_notice( 'webhook_restored' );
		}
		return $state;
	}

	/** Store the secret from a create or rotate answer and confirm it reads back. */
	private static function keep_secret( $mode, array $resp ) {
		$secret = (string) ( $resp['secret'] ?? '' );
		if ( '' === $secret ) {
			return false;
		}
		self::store_secret( $mode, $secret );
		self::save_state( $mode, array( 'renewed_at' => time() ) );
		return hash_equals( $secret, (string) Handypay_Settings::get( self::secret_slot( $mode ), '' ) );
	}

	private static function store_secret( $mode, $secret ) {
		$opt                                = get_option( Handypay_Settings::OPTION_NAME, Handypay_Settings::defaults() );
		$opt[ self::secret_slot( $mode ) ] = Handypay_Crypto::encrypt( (string) $secret );
		$was_busy                           = self::$busy;
		self::$busy                         = true;
		Handypay_Settings::save( $opt );
		self::$busy = $was_busy;
	}

	// ── Helpers ─────────────────────────────────────────────────────────────

	/** Fingerprint of this site's own address, before translation plugins change it per language. */
	private static function site_home() {
		return md5( strtolower( untrailingslashit( preg_replace( '#^https?://#i', '', (string) get_option( 'home' ) ) ) ) );
	}

	/**
	 * Addresses that count as this site's endpoint: today's, and the one we
	 * registered from this same address if it is in the same permalink style
	 * (translation plugins can change it with the language). A copy of the shop
	 * in a subfolder has the shop's settings but another address, and must never
	 * take the shop's endpoint for its own.
	 */
	private static function site_urls( $url, array $state ) {
		$urls = array( untrailingslashit( $url ) );
		if ( '' !== $state['url'] && self::site_home() === $state['home']
			&& ( false === strpos( $state['url'], 'rest_route=' ) ) === ( false === strpos( $url, 'rest_route=' ) ) ) {
			$urls[] = untrailingslashit( $state['url'] );
		}
		return $urls;
	}

	/** HandyPay delivers only to public https addresses on the standard port. */
	private static function is_public_url( $url ) {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$port = (int) wp_parse_url( $url, PHP_URL_PORT );
		if ( 0 !== strpos( $url, 'https://' ) || ( $port && 443 !== $port ) || 'localhost' === $host || '[::1]' === $host || '127.0.0.1' === $host ) {
			return false;
		}
		return ! preg_match( '/\.(local|test|localhost|internal)$/', $host );
	}

	/** A developer's computer or a test server, where nobody pays for real. */
	private static function is_local( $url ) {
		$host = trim( strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ), '[]' );
		return 'production' !== wp_get_environment_type() || false === strpos( $host, '.' ) || preg_match( '/\.(local|test|localhost|internal)$/', $host )
			|| ( filter_var( $host, FILTER_VALIDATE_IP ) && ! filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) );
	}

	private static function has_all_events( array $row ) {
		return isset( $row['events'] ) && is_array( $row['events'] )
			&& ! array_diff( Handypay_Settings::webhook_events(), $row['events'] );
	}

	/** True when this site itself refused the last delivery because the secret did not match. */
	private static function signature_rejected( array $row, $renewed_at ) {
		return 'failed' === (string) ( $row['lastDeliveryStatus'] ?? '' )
			&& false !== strpos( (string) ( $row['lastDeliveryResponseBody'] ?? '' ), 'invalid_signature' )
			&& (int) strtotime( (string) ( $row['lastDeliveryAt'] ?? '' ) ) > $renewed_at;
	}

	/**
	 * What stopped HandyPay's last message. A new registration has no history,
	 * so what stopped the one before it counts until a message gets through.
	 *
	 * @param array[] $off Our registrations that HandyPay switched off, when none is active.
	 */
	private static function last_error( array $state, $keep, array $off ) {
		$as_before = array( 'last_error' => $state['last_error'], 'last_error_at' => (int) $state['last_error_at'] );
		usort( $off, function ( $a, $b ) { return strcmp( (string) ( $b['lastDeliveryAt'] ?? '' ), (string) ( $a['lastDeliveryAt'] ?? '' ) ); } );
		$row = $keep ? $keep : ( $off ? $off[0] : null );
		if ( ! $row || empty( $row['lastDeliveryStatus'] ) ) {
			return $as_before;
		}
		$at    = (int) strtotime( (string) ( $row['lastDeliveryAt'] ?? '' ) );
		$error = $keep && $at && $at <= (int) $state['renewed_at'] ? '' : self::delivery_error( $row );
		return array( 'last_error' => $error, 'last_error_at' => '' === $error ? 0 : ( $at ? $at : time() ) );
	}

	/** What stopped the last delivery, for the Settings page. '' when it arrived. */
	private static function delivery_error( array $row ) {
		// Answers of this plugin itself mean that the message got here. It mends those by renewing the secret.
		if ( 'failed' !== (string) ( $row['lastDeliveryStatus'] ?? '' ) || preg_match( '/invalid_signature|webhook_not_configured/', (string) ( $row['lastDeliveryResponseBody'] ?? '' ) ) ) {
			return '';
		}
		$code = (int) ( $row['lastDeliveryResponseStatus'] ?? 0 );
		return $code ? 'HTTP ' . $code : __( 'no answer', 'handypay-payments' );
	}

	// ── Messages (plain text; escape on output) ─────────────────────────────

	public static function local_text( $mode ) {
		$text = __( 'Payment confirmations need a public https address, so they are not set up on this site.', 'handypay-payments' );
		return $text . ' ' . ( 'test' === $mode
			? __( 'Checkout still works for testing.', 'handypay-payments' )
			: __( 'Payments made here with a real card are real. To try the checkout, add a test key and switch on test mode.', 'handypay-payments' ) );
	}

	public static function problem_text( $mode, array $state ) {
		if ( 'moved' === $state['status'] ) {
			return __( 'HandyPay sends payment confirmations to a different web address, not to this site. If this is your real shop, press Repair connection. If this is a copy of your shop, do nothing.', 'handypay-payments' );
		}
		if ( 'partial' === $state['status'] ) {
			return __( 'Payments are confirmed on this site, but subscription updates may be missing. The plugin tries again within the hour.', 'handypay-payments' );
		}
		if ( 'unknown' === $state['status'] ) {
			return __( 'HandyPay did not answer, so the connection could not be checked. Nothing was changed. Please try again in a few minutes.', 'handypay-payments' );
		}
		if ( 'ok' === $state['status'] && '' !== $state['last_error'] ) {
			$what = $state['last_error'] . ( $state['last_error_at'] ? ', ' . wp_date( get_option( 'date_format' ), (int) $state['last_error_at'] ) : '' );
			/* translators: 1: what the site answered and when, e.g. "HTTP 403, 3 May 2026", 2: web address */
			return sprintf( __( 'The last message from HandyPay did not get through (%1$s), so payments may stay pending here. A security plugin or firewall on this site may be blocking HandyPay. Allow this address there: %2$s', 'handypay-payments' ), $what, rest_url( 'handypay/v1/webhook' ) );
		}
		$why = 'failed' === $state['status'] ? Handypay_Service_Hub::state_text( $state['cause'] ) : '';
		if ( '' !== $why ) {
			return '' !== $state['message'] && 'suspended' !== $state['cause'] ? $why . ' (' . $state['message'] . ')' : $why;
		}
		$text = 'test' === $mode
			? __( 'Test payments are not being confirmed on this site.', 'handypay-payments' )
			: __( 'Payments are not being confirmed on this site: customers can still pay, but their payments, bookings and subscription renewals may stay unconfirmed here.', 'handypay-payments' );
		return '' !== $state['message'] ? $text . ' ' . $state['message'] : $text;
	}
}
