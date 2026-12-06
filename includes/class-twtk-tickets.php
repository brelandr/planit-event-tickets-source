<?php
/**
 * Tickets: rows, codes, signed QR payloads (SPEC §10).
 *
 * @package PlanIt_Event_Tickets
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned custom table; table name from $wpdb->prefix, values prepared.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One row per admitted ticket (and per add-on unit, with admits = 0).
 */
class TWTK_Tickets {

	const QR_PREFIX  = 'planit1t:';
	const CODE_CHARS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

	/**
	 * URL-safe base64 without padding.
	 *
	 * @param string $bin Binary string.
	 * @return string
	 */
	public static function b64url( $bin ) {
		return rtrim( strtr( base64_encode( $bin ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe encoding of a MAC for the QR payload, not obfuscation.
	}

	/**
	 * Short public ticket code, e.g. K7M2P-9QXWD. Unambiguous characters only.
	 *
	 * @return string
	 */
	public static function generate_code() {
		$chars = self::CODE_CHARS;
		$max   = strlen( $chars ) - 1;
		$code  = '';
		for ( $i = 0; $i < 10; $i++ ) {
			$code .= $chars[ random_int( 0, $max ) ];
		}
		return substr( $code, 0, 5 ) . '-' . substr( $code, 5 );
	}

	/**
	 * Random per-ticket secret (22 URL-safe characters).
	 *
	 * @return string
	 */
	public static function generate_secret() {
		return self::b64url( random_bytes( 16 ) );
	}

	/**
	 * HMAC for a ticket: SHA-256 over "id|event_id|secret|planit1t", truncated to 16 bytes, base64url.
	 *
	 * @param int    $ticket_id Ticket ID.
	 * @param int    $event_id  Event ID.
	 * @param string $secret    Ticket secret.
	 * @param string $key       Site signing key.
	 * @return string
	 */
	public static function compute_mac( $ticket_id, $event_id, $secret, $key ) {
		$message = (int) $ticket_id . '|' . (int) $event_id . '|' . $secret . '|planit1t';
		return self::b64url( substr( hash_hmac( 'sha256', $message, (string) $key, true ), 0, 16 ) );
	}

	/**
	 * Site signing key (generated at install; not derived from WP salts).
	 *
	 * @return string
	 */
	public static function signing_key() {
		return (string) get_option( TWTK_Install::OPT_QR_KEY, '' );
	}

	/**
	 * QR payload for a ticket row.
	 *
	 * @param array<string,mixed> $ticket Ticket row (id, event_id, secret).
	 * @param string|null         $key    Signing key override (tests).
	 * @return string
	 */
	public static function build_payload( array $ticket, $key = null ) {
		$key = null === $key ? self::signing_key() : $key;
		$mac = self::compute_mac( (int) $ticket['id'], (int) $ticket['event_id'], (string) $ticket['secret'], $key );
		return self::QR_PREFIX . (int) $ticket['id'] . '.' . $ticket['secret'] . '.' . $mac;
	}

	/**
	 * Split a scanned payload.
	 *
	 * @param string $payload Scanned text.
	 * @return array{id:int,secret:string,mac:string}|null
	 */
	public static function parse_payload( $payload ) {
		$payload = trim( (string) $payload );
		if ( 0 !== strpos( $payload, self::QR_PREFIX ) ) {
			return null;
		}
		$body = substr( $payload, strlen( self::QR_PREFIX ) );
		if ( ! preg_match( '/^(\d{1,18})\.([A-Za-z0-9_-]{16,40})\.([A-Za-z0-9_-]{16,40})$/', $body, $m ) ) {
			return null;
		}
		return array(
			'id'     => (int) $m[1],
			'secret' => $m[2],
			'mac'    => $m[3],
		);
	}

	/**
	 * Constant-time check of a scanned payload against the stored ticket row.
	 *
	 * @param string              $payload Scanned text.
	 * @param array<string,mixed> $ticket  Ticket row.
	 * @param string|null         $key     Signing key override (tests).
	 * @return bool
	 */
	public static function verify_payload( $payload, array $ticket, $key = null ) {
		$parsed = self::parse_payload( $payload );
		if ( null === $parsed || (int) $parsed['id'] !== (int) $ticket['id'] ) {
			return false;
		}
		$key      = null === $key ? self::signing_key() : $key;
		$expected = self::compute_mac( (int) $ticket['id'], (int) $ticket['event_id'], (string) $ticket['secret'], $key );
		return hash_equals( $expected, $parsed['mac'] ) && hash_equals( (string) $ticket['secret'], $parsed['secret'] );
	}

	/**
	 * Create a pending ticket row for one unit.
	 *
	 * @param int                 $order_id Order ID.
	 * @param int                 $item_id  Order item ID.
	 * @param array<string,mixed> $type     Ticket type row.
	 * @param array<string,mixed> $attendee Attendee data (name, email, answers).
	 * @return int|WP_Error Ticket ID.
	 */
	public static function create_pending( $order_id, $item_id, array $type, array $attendee ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'tickets' ) );
		$row   = array(
			'order_id'             => (int) $order_id,
			'item_id'              => (int) $item_id,
			'event_id'             => (int) $type['event_id'],
			'ticket_type_id'       => (int) $type['id'],
			'secret'               => self::generate_secret(),
			'status'               => 'pending',
			'attendee_name'        => isset( $attendee['name'] ) ? (string) $attendee['name'] : '',
			'attendee_email'       => isset( $attendee['email'] ) ? (string) $attendee['email'] : '',
			'answers_json'         => isset( $attendee['answers'] ) && ! empty( $attendee['answers'] ) ? wp_json_encode( $attendee['answers'] ) : null,
			'question_set_version' => isset( $attendee['question_set_version'] ) ? (int) $attendee['question_set_version'] : 0,
			'admits'               => (int) $type['admits'],
			'checkins_allowed'     => (int) $type['checkins_allowed'],
			'checkins_used'        => 0,
			'created_gmt'          => TWTK_DB::now_gmt(),
		);
		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			$row['ticket_code'] = self::generate_code();
			$suppress           = $wpdb->suppress_errors( true );
			$ok                 = $wpdb->insert( $table, $row );
			$wpdb->suppress_errors( $suppress );
			if ( false !== $ok ) {
				return (int) $wpdb->insert_id;
			}
			// A duplicate ticket_code is the only expected failure; anything else will repeat and end below.
		}
		return new WP_Error( 'twtk_db', __( 'Could not create a ticket record.', 'planit-event-tickets' ) );
	}

	/**
	 * One ticket row.
	 *
	 * @param int $id Ticket ID.
	 * @return array<string,mixed>|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'tickets' ) );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * All tickets of an order (including add-on units).
	 *
	 * @param int $order_id Order ID.
	 * @return array<int,array<string,mixed>>
	 */
	public static function get_by_order( $order_id ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'tickets' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE order_id = %d ORDER BY id ASC", (int) $order_id ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Move an order's pending/expired tickets to valid (payment confirmed).
	 *
	 * @param int $order_id Order ID.
	 * @return int Rows changed.
	 */
	public static function activate_for_order( $order_id ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'tickets' ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'valid' WHERE order_id = %d AND status IN ('pending','expired')", (int) $order_id ) );
		return (int) $wpdb->rows_affected;
	}

	/**
	 * Mark an order's unpaid tickets expired (hold released).
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function expire_for_order( $order_id ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'tickets' ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'expired' WHERE order_id = %d AND status = 'pending'", (int) $order_id ) );
	}
}
