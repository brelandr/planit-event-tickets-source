<?php
/**
 * LandTech licence client (R-003).
 *
 * Unlicensed behaviour: existing orders, tickets, check-in and refunds keep working; only NEW
 * ticket sales and new ticket types are blocked.
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Licence activation against the LandTech LMFWC store, status cache and sales gate.
 *
 * Credentials: define TWTK_CONSUMER_KEY and TWTK_CONSUMER_SECRET in wp-config.php, or let the
 * `twtk_license_credentials` filter supply them. When PlanIt Premium is active its store credentials are reused.
 */
class TWTK_License {

	const OPT_KEY       = 'twtk_license_key';
	const OPT_STATUS    = 'twtk_license_status';
	const OPT_MESSAGE   = 'twtk_license_message';
	const OPT_CHECKED   = 'twtk_license_last_check';
	const CRON_DAILY    = 'twtk_daily_license_validation';
	const DEFAULT_STORE = 'https://landtechwebdesigns.com';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_schedule' ), 20 );
		add_action( self::CRON_DAILY, array( __CLASS__, 'cron_validate' ) );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
	}

	/**
	 * Schedule the daily validation once.
	 *
	 * @return void
	 */
	public static function maybe_schedule() {
		if ( ! wp_next_scheduled( self::CRON_DAILY ) ) {
			wp_schedule_event( time() + wp_rand( 300, 3600 ), 'daily', self::CRON_DAILY );
		}
	}

	/**
	 * Store base URL.
	 *
	 * @return string
	 */
	public static function store_url() {
		$url = defined( 'TWTK_STORE_URL' ) ? (string) constant( 'TWTK_STORE_URL' ) : self::DEFAULT_STORE;
		return rtrim( esc_url_raw( (string) apply_filters( 'twtk_license_store_url', $url ) ), '/' );
	}

	/**
	 * Hostnames that count as demo/staging sites and are always licensed.
	 *
	 * @return bool
	 */
	public static function is_demo_environment() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$host = is_string( $host ) ? strtolower( $host ) : '';
		$demo = '' !== $host && (bool) preg_match( '/\.demo\.wedding\.landtechsvc\.com$/', $host );
		return (bool) apply_filters( 'twtk_is_demo_environment', $demo, $host );
	}

	/**
	 * Forced via wp-config (local/staging).
	 *
	 * @return bool
	 */
	public static function is_forced() {
		return ( defined( 'TWTK_FORCE_LICENSED' ) && constant( 'TWTK_FORCE_LICENSED' ) ) || ( defined( 'PLANIT_FORCE_LICENSED' ) && constant( 'PLANIT_FORCE_LICENSED' ) );
	}

	/**
	 * Is this site licensed?
	 *
	 * @return bool
	 */
	public static function is_licensed() {
		$licensed = self::is_forced() || self::is_demo_environment() || 'valid' === get_option( self::OPT_STATUS );
		/**
		 * Filter licence state (e.g. agency keys on managed club sites).
		 *
		 * @param bool $licensed Licensed.
		 */
		return (bool) apply_filters( 'twtk_is_licensed', $licensed );
	}

	/**
	 * May new tickets be sold and new ticket types created?
	 *
	 * @return bool
	 */
	public static function can_sell() {
		return self::is_licensed();
	}

	/**
	 * Stored (or wp-config) licence key.
	 *
	 * @return string
	 */
	public static function get_key() {
		if ( defined( 'TWTK_LICENSE_KEY' ) && '' !== (string) constant( 'TWTK_LICENSE_KEY' ) ) {
			return trim( (string) constant( 'TWTK_LICENSE_KEY' ) );
		}
		return trim( (string) get_option( self::OPT_KEY, '' ) );
	}

	/**
	 * Store REST credentials (consumer key/secret).
	 *
	 * @return array{key:string,secret:string}
	 */
	private static function credentials() {
		$key    = defined( 'TWTK_CONSUMER_KEY' ) ? trim( (string) constant( 'TWTK_CONSUMER_KEY' ) ) : '';
		$secret = defined( 'TWTK_CONSUMER_SECRET' ) ? trim( (string) constant( 'TWTK_CONSUMER_SECRET' ) ) : '';
		if ( ( '' === $key || '' === $secret ) && function_exists( 'twec_get_consumer_key' ) && function_exists( 'twec_get_consumer_secret' ) ) {
			$key    = trim( (string) twec_get_consumer_key() );
			$secret = trim( (string) twec_get_consumer_secret() );
		}
		$creds = (array) apply_filters(
			'twtk_license_credentials',
			array(
				'key'    => $key,
				'secret' => $secret,
			)
		);
		return array(
			'key'    => isset( $creds['key'] ) ? (string) $creds['key'] : '',
			'secret' => isset( $creds['secret'] ) ? (string) $creds['secret'] : '',
		);
	}

	/**
	 * Call an LMFWC endpoint.
	 *
	 * @param string $action  activate | validate | deactivate.
	 * @param string $license Licence key.
	 * @return array{ok:bool,body:array<string,mixed>,error:string}
	 */
	private static function call( $action, $license ) {
		$creds = self::credentials();
		if ( '' === $creds['key'] || '' === $creds['secret'] ) {
			return array(
				'ok'    => false,
				'body'  => array(),
				'error' => __( 'Licence server credentials are not configured on this site.', 'planit-event-tickets' ),
			);
		}
		$segment = str_replace( '.', '%2E', rawurlencode( $license ) );
		$url     = self::store_url() . '/wp-json/lmfwc/v2/licenses/' . $action . '/' . $segment;
		$resp    = wp_safe_remote_get(
			$url,
			array(
				'timeout' => 20,
				'headers' => array( 'Authorization' => 'Basic ' . base64_encode( $creds['key'] . ':' . $creds['secret'] ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth header, not obfuscation.
			)
		);
		if ( is_wp_error( $resp ) ) {
			return array(
				'ok'    => false,
				'body'  => array(),
				'error' => __( 'Could not reach the licence server.', 'planit-event-tickets' ),
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $resp );
		$body = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
		$body = is_array( $body ) ? $body : array();
		return array(
			'ok'    => 200 === $code && ! empty( $body['success'] ),
			'body'  => $body,
			'error' => isset( $body['message'] ) ? sanitize_text_field( (string) $body['message'] ) : '',
		);
	}

	/**
	 * Activate a key.
	 *
	 * @param string $license_key Key.
	 * @return array{success:bool,message:string}
	 */
	public static function activate( $license_key ) {
		$license_key = trim( (string) $license_key );
		if ( '' === $license_key ) {
			return array(
				'success' => false,
				'message' => __( 'A licence key is required.', 'planit-event-tickets' ),
			);
		}
		$r = self::call( 'activate', $license_key );
		if ( $r['ok'] ) {
			update_option( self::OPT_KEY, $license_key, false );
			update_option( self::OPT_STATUS, 'valid', false );
			update_option( self::OPT_MESSAGE, '', false );
			return array(
				'success' => true,
				'message' => __( 'Licence activated.', 'planit-event-tickets' ),
			);
		}
		$message = '' !== $r['error'] ? $r['error'] : __( 'Licence activation failed.', 'planit-event-tickets' );
		update_option( self::OPT_MESSAGE, $message, false );
		return array(
			'success' => false,
			'message' => $message,
		);
	}

	/**
	 * Deactivate (always clears locally).
	 *
	 * @return array{success:bool,message:string}
	 */
	public static function deactivate() {
		$key = self::get_key();
		if ( '' !== $key ) {
			self::call( 'deactivate', $key );
		}
		delete_option( self::OPT_KEY );
		update_option( self::OPT_STATUS, 'invalid', false );
		update_option( self::OPT_MESSAGE, '', false );
		return array(
			'success' => true,
			'message' => __( 'Licence deactivated on this site.', 'planit-event-tickets' ),
		);
	}

	/**
	 * Re-check the stored key. A network failure keeps the last known status.
	 *
	 * @return bool|null True valid, false invalid, null unknown.
	 */
	public static function validate() {
		$key = self::get_key();
		if ( '' === $key ) {
			return false;
		}
		$r = self::call( 'validate', $key );
		update_option( self::OPT_CHECKED, time(), false );
		if ( '' !== $r['error'] && empty( $r['body'] ) ) {
			return null; // Could not talk to the server: do not lock existing customers out.
		}
		$valid = ! empty( $r['body']['success'] );
		if ( isset( $r['body']['data']['valid'] ) ) {
			$valid = ! empty( $r['body']['data']['valid'] );
		} elseif ( isset( $r['body']['data']['status'] ) ) {
			$status = $r['body']['data']['status'];
			$valid  = is_numeric( $status ) ? in_array( (int) $status, array( 1, 2 ), true ) : in_array( sanitize_key( (string) $status ), array( 'active', 'valid' ), true );
		}
		update_option( self::OPT_STATUS, $valid ? 'valid' : 'invalid', false );
		return $valid;
	}

	/**
	 * Daily cron.
	 *
	 * @return void
	 */
	public static function cron_validate() {
		if ( self::is_forced() || self::is_demo_environment() || '' === self::get_key() ) {
			return;
		}
		self::validate();
	}

	/**
	 * Admin notice on the plugin's own screens when sales are blocked.
	 *
	 * @return void
	 */
	public static function admin_notice() {
		if ( self::is_licensed() || ! TWTK_Caps::can_manage() ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, 'twtk' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>';
		echo esc_html__( 'PlanIt Event Tickets is not licensed. Existing orders, tickets, check-in and refunds keep working, but new ticket sales and new ticket types are paused.', 'planit-event-tickets' );
		echo ' <a href="' . esc_url( admin_url( 'edit.php?post_type=twec_event&page=twtk-settings#twtk-license' ) ) . '">' . esc_html__( 'Enter your licence key', 'planit-event-tickets' ) . '</a>';
		echo '</p></div>';
	}
}
