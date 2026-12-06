<?php
/**
 * Lets PlanIt Premium's door-scan page check in PlanIt Event Tickets QR codes (R-065, SPEC §12).
 *
 * Premium offers every scan string it does not recognise to `twec_resolve_scan_payload`. This class answers for
 * `planit1t:` codes only, checks that the signed-in user may scan at this event, records the entry in this plugin's own
 * tables and hands Premium a short answer. Every other string is returned untouched.
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Premium scan resolver.
 */
class TWTK_Scan_Bridge {

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		// The hook is PlanIt Premium's; it does not carry this plugin's prefix.
		add_filter( 'twec_resolve_scan_payload', array( __CLASS__, 'resolve' ), 10, 3 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Intentional: PlanIt Premium's resolver hook.
	}

	/**
	 * Resolve a scan string.
	 *
	 * @param array<string,mixed>|null $resolved Result so far (null = nobody has answered).
	 * @param string                   $scan     Scan string from the door page.
	 * @param mixed                    $request  REST request (unused).
	 * @return array<string,mixed>|null
	 */
	public static function resolve( $resolved, $scan, $request = null ) {
		unset( $request );
		if ( null !== $resolved || ! is_string( $scan ) || 0 !== strpos( trim( $scan ), TWTK_Tickets::QR_PREFIX ) ) {
			return $resolved;
		}
		$scan = trim( $scan );

		// Who may scan? Premium's per-event rule when it is loaded, otherwise this plugin's door capability.
		$parsed = TWTK_Tickets::parse_payload( $scan );
		$ticket = $parsed ? TWTK_Tickets::get( (int) $parsed['id'] ) : null;
		$event  = $ticket ? (int) $ticket['event_id'] : 0;
		if ( ! self::may_scan( $event ) ) {
			return array(
				'ok'       => false,
				'event_id' => 0,
				'message'  => __( 'You cannot check in guests for this event.', 'planit-event-tickets' ),
			);
		}

		$result = TWTK_Checkin::check_in( $scan, 0, get_current_user_id(), 'scan' );
		$label  = '';
		if ( ! empty( $result['attendee'] ) ) {
			$label = (string) $result['attendee'];
		}
		if ( ! empty( $result['type'] ) ) {
			$label = '' !== $label ? $label . ' - ' . $result['type'] : (string) $result['type'];
		}
		$code = isset( $result['result'] ) ? (string) $result['result'] : 'invalid';
		return array(
			'ok'       => in_array( $code, array( 'ok', 'duplicate', 'limit' ), true ),
			'event_id' => isset( $result['event_id'] ) ? (int) $result['event_id'] : $event,
			'label'    => $label,
			'message'  => isset( $result['message'] ) ? (string) $result['message'] : '',
			'already'  => in_array( $code, array( 'duplicate', 'limit' ), true ),
		);
	}

	/**
	 * May the signed-in user check guests in at this event?
	 *
	 * @param int $event_id Event ID (0 when the ticket is unknown).
	 * @return bool
	 */
	private static function may_scan( $event_id ) {
		if ( $event_id > 0 && class_exists( 'TWEC_Premium_Pillars', false ) && is_callable( array( 'TWEC_Premium_Pillars', 'user_can_checkin_for_event' ) ) ) {
			return (bool) call_user_func( array( 'TWEC_Premium_Pillars', 'user_can_checkin_for_event' ), $event_id );
		}
		return TWTK_Checkin::can_scan();
	}
}
