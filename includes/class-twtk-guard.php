<?php
/**
 * Bot and abuse protection for the public checkout (R-037, SPEC §15).
 *
 * @package PlanIt_Event_Tickets
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned custom table; names from $wpdb->prefix, values prepared.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Honeypot, signed form timestamp, throttling, hold caps and optional PlanIt captcha.
 */
class TWTK_Guard {

	const MIN_FILL_SECONDS  = 3;
	const MAX_FORM_AGE      = DAY_IN_SECONDS;
	const MAX_PENDING_HOLDS = 3;

	/**
	 * Client IP (REMOTE_ADDR only, so a spoofed forwarding header cannot dodge limits).
	 * Sites behind a trusted proxy can map it with the `twtk_client_ip` filter.
	 *
	 * @return string
	 */
	public static function client_ip() {
		$raw = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip  = (string) apply_filters( 'twtk_client_ip', $raw );
		return (string) preg_replace( '/[^0-9a-fA-F:.]/', '', $ip );
	}

	/**
	 * Value stored on orders for the buyer IP: hashed by default, raw only if the setting says so.
	 *
	 * @return string
	 */
	public static function ip_for_storage() {
		$ip = self::client_ip();
		if ( '' === $ip ) {
			return '';
		}
		if ( 'raw' === TWTK_Settings::get( 'ip_mode', 'hash' ) ) {
			return substr( $ip, 0, 64 );
		}
		return substr( hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) ), 0, 32 );
	}

	/**
	 * Hash form used for comparisons (matches ip_for_storage in hash mode).
	 *
	 * @return string
	 */
	public static function ip_hash() {
		$ip = self::client_ip();
		return '' === $ip ? '' : substr( hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) ), 0, 32 );
	}

	/**
	 * Hidden form token proving when the form was rendered: "timestamp.hmac".
	 *
	 * @param int|null $ts Timestamp.
	 * @return string
	 */
	public static function form_token( $ts = null ) {
		$ts = null === $ts ? time() : (int) $ts;
		return $ts . '.' . substr( hash_hmac( 'sha256', 'twtk-form|' . $ts, wp_salt( 'nonce' ) ), 0, 24 );
	}

	/**
	 * Validate a form token: authentic, not a bot-fast submit, not ancient.
	 *
	 * @param string   $token Posted token.
	 * @param int|null $now   Current time (tests).
	 * @return bool
	 */
	public static function check_form_token( $token, $now = null ) {
		$now = null === $now ? time() : (int) $now;
		if ( ! preg_match( '/^(\d{9,11})\.([a-f0-9]{24})$/', (string) $token, $m ) ) {
			return false;
		}
		$expected = substr( hash_hmac( 'sha256', 'twtk-form|' . $m[1], wp_salt( 'nonce' ) ), 0, 24 );
		if ( ! hash_equals( $expected, $m[2] ) ) {
			return false;
		}
		$age = $now - (int) $m[1];
		return $age >= self::MIN_FILL_SECONDS && $age <= self::MAX_FORM_AGE;
	}

	/**
	 * Count an attempt in a bucket and report whether it is still within the limit.
	 *
	 * @param string $bucket Bucket name (include the actor, e.g. "co_ip_" . $hash).
	 * @param int    $limit  Max attempts in the window.
	 * @param int    $window Window in seconds.
	 * @return bool True when allowed.
	 */
	public static function throttle( $bucket, $limit, $window ) {
		$key   = 'twtk_rl_' . md5( (string) $bucket );
		$count = (int) get_transient( $key );
		if ( $count >= (int) $limit ) {
			return false;
		}
		set_transient( $key, $count + 1, (int) $window );
		return true;
	}

	/**
	 * Cap simultaneous pending holds per buyer email and per IP (R-024).
	 *
	 * @param string $email   Buyer email.
	 * @param string $ip_hash IP hash as stored on orders.
	 * @return bool True when the buyer may start another checkout.
	 */
	public static function holds_allowed( $email, $ip_hash ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'orders' ) );
		$max   = (int) apply_filters( 'twtk_max_pending_holds', self::MAX_PENDING_HOLDS );
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE status = 'pending' AND ( buyer_email = %s OR ( ip_hash <> '' AND ip_hash = %s ) )",
				$email,
				$ip_hash
			)
		);
		return $count < $max;
	}

	/**
	 * Optional PlanIt captcha (Turnstile / reCAPTCHA) when PlanIt Premium's spam guard is ready.
	 *
	 * @param array<string,mixed> $params Posted params (token fields are read from here).
	 * @return true|WP_Error
	 */
	public static function verify_captcha( array $params ) {
		if ( ! class_exists( 'TWEC_Spam_Guard', false ) || ! is_callable( array( 'TWEC_Spam_Guard', 'verify_request' ) ) ) {
			return true;
		}
		return TWEC_Spam_Guard::verify_request( $params, 'rsvp' );
	}

	/**
	 * Run every cheap check for a checkout attempt.
	 *
	 * @param array<string,mixed> $params Posted params (honeypot, token, captcha fields).
	 * @param string              $email  Buyer email.
	 * @return true|WP_Error
	 */
	public static function check_checkout( array $params, $email ) {
		$deny = new WP_Error( 'twtk_blocked', __( 'We could not process that request. Please reload the page and try again.', 'planit-event-tickets' ), array( 'status' => 400 ) );

		if ( ! empty( $params['twtk_website'] ) ) {
			return $deny; // Honeypot filled.
		}
		if ( empty( $params['twtk_form_token'] ) || ! self::check_form_token( (string) $params['twtk_form_token'] ) ) {
			return $deny;
		}
		$ip = self::ip_hash();
		if ( ! self::throttle( 'co_ip_' . $ip, 10, 10 * MINUTE_IN_SECONDS ) ) {
			return new WP_Error( 'twtk_rate_limited', __( 'Too many attempts. Please wait a few minutes and try again.', 'planit-event-tickets' ), array( 'status' => 429 ) );
		}
		if ( '' !== $email && ! self::throttle( 'co_em_' . strtolower( $email ), 5, 10 * MINUTE_IN_SECONDS ) ) {
			return new WP_Error( 'twtk_rate_limited', __( 'Too many attempts. Please wait a few minutes and try again.', 'planit-event-tickets' ), array( 'status' => 429 ) );
		}
		return self::verify_captcha( $params );
	}
}
