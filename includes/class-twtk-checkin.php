<?php
/**
 * Door check-in: verify a scanned QR code or a typed ticket code, count the entry, log every attempt (SPEC §10).
 *
 * @package PlanIt_Event_Tickets
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned custom tables; table names from $wpdb->prefix, values prepared.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Result codes: ok, duplicate, void, wrong_event, limit, invalid (and undone for reversed entries).
 */
class TWTK_Checkin {

	/**
	 * Seconds during which a second read of the same ticket is treated as the camera seeing it twice.
	 */
	const DEDUPE_SECONDS = 3;

	/**
	 * May the current user scan tickets at the door?
	 *
	 * Uses PlanIt's door capability, the filterable menu capability PlanIt exposes, or ticket management.
	 *
	 * @return bool
	 */
	public static function can_scan() {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		if ( TWTK_Caps::can_manage() || current_user_can( 'twec_door_checkin' ) ) {
			return true;
		}
		$cap = (string) apply_filters( 'twec_door_scan_menu_cap', 'twec_door_checkin' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Intentionally the free plugin's door-scan filter, so one filter governs both scanners.
		return '' !== $cap && current_user_can( $cap );
	}

	/**
	 * May the current user reverse a check-in? (administrators only)
	 *
	 * @return bool
	 */
	public static function can_undo() {
		return TWTK_Caps::can_manage();
	}

	/**
	 * Normalise a typed ticket code: uppercase, no spaces, hyphen after the fifth character.
	 *
	 * @param string $raw Raw input.
	 * @return string Empty when the input is not shaped like a code.
	 */
	public static function normalize_code( $raw ) {
		$code = strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', (string) $raw ) );
		if ( 10 !== strlen( $code ) ) {
			return '';
		}
		return substr( $code, 0, 5 ) . '-' . substr( $code, 5 );
	}

	/**
	 * Ticket row by public code.
	 *
	 * @param string $code Normalised code.
	 * @return array<string,mixed>|null
	 */
	public static function ticket_by_code( $code ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'tickets' ) );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE ticket_code = %s", $code ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Check a ticket in.
	 *
	 * @param string $input    Scanned payload (`planit1t:…`) or a typed ticket code.
	 * @param int    $event_id Event being worked (0 accepts any event and reports which one it was).
	 * @param int    $user_id  Staff user.
	 * @param string $source   `scan` or `manual`.
	 * @param string $note     Reason for a manual entry.
	 * @return array<string,mixed> result, ok, message, event_id, and (when known) ticket, attendee, type, remaining, door, last.
	 */
	public static function check_in( $input, $event_id, $user_id, $source = 'scan', $note = '' ) {
		global $wpdb;
		$input    = trim( (string) $input );
		$event_id = (int) $event_id;
		$source   = 'manual' === $source ? 'manual' : 'scan';
		$note     = substr( sanitize_text_field( (string) $note ), 0, 190 );

		$ticket = null;
		if ( 0 === strpos( $input, TWTK_Tickets::QR_PREFIX ) ) {
			$parsed = TWTK_Tickets::parse_payload( $input );
			$found  = $parsed ? TWTK_Tickets::get( (int) $parsed['id'] ) : null;
			if ( $found && TWTK_Tickets::verify_payload( $input, $found ) ) {
				$ticket = $found;
			}
		} else {
			$code = self::normalize_code( $input );
			if ( '' !== $code ) {
				$ticket = self::ticket_by_code( $code );
			}
		}

		if ( ! $ticket ) {
			self::log( 0, $event_id, $user_id, $source, 'invalid', $note );
			return self::result( 'invalid', __( 'This code is not a valid ticket.', 'planit-event-tickets' ), $event_id );
		}

		$ticket_event = (int) $ticket['event_id'];
		if ( $event_id > 0 && $ticket_event !== $event_id ) {
			self::log( (int) $ticket['id'], $event_id, $user_id, $source, 'wrong_event', $note );
			return self::result(
				'wrong_event',
				sprintf(
					/* translators: %s: event title */
					__( 'This ticket is for a different event: %s.', 'planit-event-tickets' ),
					get_the_title( $ticket_event )
				),
				$ticket_event,
				$ticket
			);
		}
		$event_id = $ticket_event;

		if ( 'valid' !== $ticket['status'] || (int) $ticket['admits'] < 1 ) {
			self::log( (int) $ticket['id'], $event_id, $user_id, $source, 'void', $note );
			$message = (int) $ticket['admits'] < 1 && 'valid' === $ticket['status']
				? __( 'This is an add-on, not an entry ticket.', 'planit-event-tickets' )
				: self::void_message( (string) $ticket['status'] );
			return self::result( 'void', $message, $event_id, $ticket );
		}

		if ( self::seen_recently( (int) $ticket['id'] ) ) {
			self::log( (int) $ticket['id'], $event_id, $user_id, $source, 'duplicate', $note );
			return self::result( 'duplicate', __( 'Scanned a moment ago. Scan again in a few seconds if another guest is entering on this ticket.', 'planit-event-tickets' ), $event_id, $ticket );
		}

		// Atomic: the winner of this UPDATE owns the entry, so two scanners cannot both pass the last slot.
		$table = esc_sql( TWTK_DB::table( 'tickets' ) );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET checkins_used = checkins_used + 1 WHERE id = %d AND status = 'valid' AND checkins_used < checkins_allowed",
				(int) $ticket['id']
			)
		);
		if ( 1 !== (int) $wpdb->rows_affected ) {
			self::log( (int) $ticket['id'], $event_id, $user_id, $source, 'limit', $note );
			$fresh = TWTK_Tickets::get( (int) $ticket['id'] );
			return self::result( 'limit', __( 'All check-ins for this ticket have been used.', 'planit-event-tickets' ), $event_id, $fresh ? $fresh : $ticket );
		}

		$log_id = self::log( (int) $ticket['id'], $event_id, $user_id, $source, 'ok', $note );
		$fresh  = TWTK_Tickets::get( (int) $ticket['id'] );

		/**
		 * Fires after a successful check-in.
		 *
		 * @param int    $ticket_id Ticket ID.
		 * @param int    $event_id  Event ID.
		 * @param int    $user_id   Staff user ID.
		 * @param string $source    `scan` or `manual`.
		 */
		do_action( 'twtk_ticket_checked_in', (int) $ticket['id'], $event_id, (int) $user_id, $source );

		$done               = self::result( 'ok', __( 'Valid ticket. Welcome in.', 'planit-event-tickets' ), $event_id, $fresh ? $fresh : $ticket );
		$done['checkin_id'] = $log_id;
		return $done;
	}

	/**
	 * Was this ticket checked in a moment ago?
	 *
	 * @param int $ticket_id Ticket ID.
	 * @return bool
	 */
	private static function seen_recently( $ticket_id ) {
		global $wpdb;
		$window = (int) apply_filters( 'twtk_checkin_dedupe_seconds', self::DEDUPE_SECONDS );
		if ( $window < 1 ) {
			return false;
		}
		$table = esc_sql( TWTK_DB::table( 'checkins' ) );
		$since = TWTK_DB::now_gmt( time() - $window );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE ticket_id = %d AND result = 'ok' AND scanned_gmt >= %s", (int) $ticket_id, $since ) ) > 0;
	}

	/**
	 * Reason a non-valid ticket is refused.
	 *
	 * @param string $status Ticket status.
	 * @return string
	 */
	private static function void_message( $status ) {
		switch ( $status ) {
			case 'refunded':
				return __( 'This ticket was refunded.', 'planit-event-tickets' );
			case 'disputed':
				return __( 'This ticket is on hold because the payment is disputed.', 'planit-event-tickets' );
			case 'pending':
				return __( 'This ticket has not been paid for yet.', 'planit-event-tickets' );
			case 'expired':
				return __( 'This ticket was never paid for and has expired.', 'planit-event-tickets' );
			default:
				return __( 'This ticket has been cancelled.', 'planit-event-tickets' );
		}
	}

	/**
	 * Append a row to the check-in log (every attempt, successful or not).
	 *
	 * @param int    $ticket_id Ticket ID (0 when the code matched nothing).
	 * @param int    $event_id  Event ID.
	 * @param int    $user_id   Staff user ID.
	 * @param string $source    scan|manual.
	 * @param string $result    Result code.
	 * @param string $note      Optional note.
	 * @return int Log row ID.
	 */
	private static function log( $ticket_id, $event_id, $user_id, $source, $result, $note ) {
		global $wpdb;
		$wpdb->insert(
			TWTK_DB::table( 'checkins' ),
			array(
				'ticket_id'   => (int) $ticket_id,
				'event_id'    => (int) $event_id,
				'scanned_gmt' => TWTK_DB::now_gmt(),
				'scanned_by'  => (int) $user_id,
				'source'      => $source,
				'result'      => $result,
				'note'        => $note,
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Reverse one successful check-in (administrators). The log row is kept and marked `undone`.
	 *
	 * @param int $checkin_id Log row ID.
	 * @param int $user_id    Administrator.
	 * @return bool True when an entry was reversed.
	 */
	public static function undo( $checkin_id, $user_id ) {
		global $wpdb;
		$log = esc_sql( TWTK_DB::table( 'checkins' ) );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$log} WHERE id = %d", (int) $checkin_id ), ARRAY_A );
		if ( ! is_array( $row ) || 'ok' !== $row['result'] ) {
			return false;
		}
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$log} SET result = 'undone', note = %s WHERE id = %d AND result = 'ok'",
				substr( trim( (string) $row['note'] . ' ' . sprintf( /* translators: %d: user ID */ __( '[undone by user %d]', 'planit-event-tickets' ), (int) $user_id ) ), 0, 190 ),
				(int) $checkin_id
			)
		);
		if ( 1 !== (int) $wpdb->rows_affected ) {
			return false;
		}
		$tickets = esc_sql( TWTK_DB::table( 'tickets' ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$tickets} SET checkins_used = checkins_used - 1 WHERE id = %d AND checkins_used > 0", (int) $row['ticket_id'] ) );
		return true;
	}

	/**
	 * Find tickets for the manual lookup box.
	 *
	 * @param int    $event_id Event ID.
	 * @param string $term     Code, name or email.
	 * @param int    $limit    Maximum rows.
	 * @return array<int,array<string,mixed>>
	 */
	public static function search( $event_id, $term, $limit = 20 ) {
		global $wpdb;
		$term = trim( (string) $term );
		if ( '' === $term ) {
			return array();
		}
		$tickets = esc_sql( TWTK_DB::table( 'tickets' ) );
		$types   = esc_sql( TWTK_DB::table( 'ticket_types' ) );
		$like    = '%' . $wpdb->esc_like( $term ) . '%';
		$code    = self::normalize_code( $term );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.*, ty.name AS type_name FROM {$tickets} t
				LEFT JOIN {$types} ty ON ty.id = t.ticket_type_id
				WHERE t.event_id = %d AND t.admits > 0 AND t.status <> 'pending'
				AND ( t.attendee_name LIKE %s OR t.attendee_email LIKE %s OR t.ticket_code = %s )
				ORDER BY t.attendee_name ASC LIMIT %d",
				(int) $event_id,
				$like,
				$like,
				$code,
				max( 1, min( 50, (int) $limit ) )
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Entry counts for an event.
	 *
	 * @param int $event_id Event ID.
	 * @return array{tickets:int,people:int,checked_in:int,entries:int}
	 */
	public static function counts( $event_id ) {
		global $wpdb;
		$tickets = esc_sql( TWTK_DB::table( 'tickets' ) );
		$row     = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS tickets, COALESCE(SUM(admits),0) AS people, COALESCE(SUM(CASE WHEN checkins_used > 0 THEN 1 ELSE 0 END),0) AS checked_in, COALESCE(SUM(checkins_used),0) AS entries
				FROM {$tickets} WHERE event_id = %d AND status = 'valid' AND admits > 0",
				(int) $event_id
			),
			ARRAY_A
		);
		return array(
			'tickets'    => isset( $row['tickets'] ) ? (int) $row['tickets'] : 0,
			'people'     => isset( $row['people'] ) ? (int) $row['people'] : 0,
			'checked_in' => isset( $row['checked_in'] ) ? (int) $row['checked_in'] : 0,
			'entries'    => isset( $row['entries'] ) ? (int) $row['entries'] : 0,
		);
	}

	/**
	 * Recent log rows for an event with ticket details.
	 *
	 * @param int $event_id Event ID.
	 * @param int $limit    Rows.
	 * @return array<int,array<string,mixed>>
	 */
	public static function recent( $event_id, $limit = 10 ) {
		global $wpdb;
		$log     = esc_sql( TWTK_DB::table( 'checkins' ) );
		$tickets = esc_sql( TWTK_DB::table( 'tickets' ) );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.*, t.attendee_name, t.ticket_code FROM {$log} c LEFT JOIN {$tickets} t ON t.id = c.ticket_id WHERE c.event_id = %d ORDER BY c.id DESC LIMIT %d",
				(int) $event_id,
				max( 1, min( 100, (int) $limit ) )
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Door-visible answers ("show at door") for a ticket.
	 *
	 * @param array<string,mixed> $ticket Ticket row.
	 * @return array<string,string> label => value
	 */
	public static function door_answers( array $ticket ) {
		$answers = json_decode( (string) ( $ticket['answers_json'] ?? '' ), true );
		if ( ! is_array( $answers ) || empty( $answers ) ) {
			return array();
		}
		$type = TWTK_Ticket_Types::get( (int) $ticket['ticket_type_id'] );
		$set  = $type && ! empty( $type['question_set_id'] ) ? TWTK_Questions::get_set( (int) $type['question_set_id'] ) : null;
		if ( ! $set ) {
			return array();
		}
		$out = array();
		foreach ( $set['questions'] as $q ) {
			if ( ! empty( $q['door'] ) && isset( $answers[ $q['id'] ] ) ) {
				$out[ (string) $q['label'] ] = TWTK_Questions::display_value( $q, $answers[ $q['id'] ] );
			}
		}
		return $out;
	}

	/**
	 * Build the result payload shared by the REST route and the admin screen.
	 *
	 * @param string                   $code     Result code.
	 * @param string                   $message  Staff-facing sentence.
	 * @param int                      $event_id Event ID.
	 * @param array<string,mixed>|null $ticket   Ticket row, when one was identified.
	 * @return array<string,mixed>
	 */
	private static function result( $code, $message, $event_id, $ticket = null ) {
		$out = array(
			'result'   => $code,
			'ok'       => 'ok' === $code,
			'message'  => $message,
			'event_id' => (int) $event_id,
		);
		if ( $ticket ) {
			$type             = TWTK_Ticket_Types::get( (int) $ticket['ticket_type_id'] );
			$out['ticket_id'] = (int) $ticket['id'];
			$out['code']      = (string) $ticket['ticket_code'];
			$out['attendee']  = (string) $ticket['attendee_name'];
			$out['type']      = $type ? (string) $type['name'] : '';
			$out['used']      = (int) $ticket['checkins_used'];
			$out['allowed']   = (int) $ticket['checkins_allowed'];
			$out['remaining'] = max( 0, (int) $ticket['checkins_allowed'] - (int) $ticket['checkins_used'] );
			$out['door']      = self::door_answers( $ticket );
			$out['last']      = self::last_entry( (int) $ticket['id'] );
		}
		return $out;
	}

	/**
	 * When and by whom a ticket was last admitted.
	 *
	 * @param int $ticket_id Ticket ID.
	 * @return array{time:string,by:string}|null
	 */
	private static function last_entry( $ticket_id ) {
		global $wpdb;
		$log = esc_sql( TWTK_DB::table( 'checkins' ) );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT scanned_gmt, scanned_by FROM {$log} WHERE ticket_id = %d AND result = 'ok' ORDER BY id DESC LIMIT 1", (int) $ticket_id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		$user = (int) $row['scanned_by'] > 0 ? get_userdata( (int) $row['scanned_by'] ) : false;
		return array(
			'time' => (string) $row['scanned_gmt'],
			'by'   => $user ? (string) $user->display_name : '',
		);
	}
}
