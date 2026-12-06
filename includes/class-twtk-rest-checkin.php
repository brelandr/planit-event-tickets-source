<?php
/**
 * REST routes used by the door check-in screen. Logged-in staff only.
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cookie-authenticated routes: WordPress rejects them without a valid X-WP-Nonce header.
 */
class TWTK_Rest_Checkin {

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Routes.
	 *
	 * @return void
	 */
	public static function register_routes() {
		$event_arg = array(
			'required'          => true,
			'validate_callback' => static function ( $value ) {
				return is_numeric( $value ) && (int) $value > 0;
			},
			'sanitize_callback' => 'absint',
		);

		register_rest_route(
			TWTK_Rest::NAMESPACE_V1,
			'/checkin',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_checkin' ),
				'permission_callback' => array( __CLASS__, 'permission_scan' ),
				'args'                => array(
					'event_id' => $event_arg,
					'code'     => array(
						'required'          => true,
						'validate_callback' => static function ( $value ) {
							return is_string( $value ) && strlen( $value ) <= 200;
						},
						'sanitize_callback' => 'sanitize_text_field',
					),
					'source'   => array(
						'required'          => false,
						'default'           => 'scan',
						'sanitize_callback' => 'sanitize_key',
					),
					'note'     => array(
						'required'          => false,
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			TWTK_Rest::NAMESPACE_V1,
			'/checkin/search',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_search' ),
				'permission_callback' => array( __CLASS__, 'permission_scan' ),
				'args'                => array(
					'event_id' => $event_arg,
					'q'        => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			TWTK_Rest::NAMESPACE_V1,
			'/checkin/summary',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_summary' ),
				'permission_callback' => array( __CLASS__, 'permission_scan' ),
				'args'                => array(
					'event_id' => $event_arg,
				),
			)
		);

		register_rest_route(
			TWTK_Rest::NAMESPACE_V1,
			'/checkin/undo',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_undo' ),
				'permission_callback' => array( __CLASS__, 'permission_undo' ),
				'args'                => array(
					'checkin_id' => array(
						'required'          => true,
						'validate_callback' => static function ( $value ) {
							return is_numeric( $value ) && (int) $value > 0;
						},
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * Staff who may scan.
	 *
	 * @return bool
	 */
	public static function permission_scan() {
		return TWTK_Checkin::can_scan();
	}

	/**
	 * Administrators who may reverse an entry.
	 *
	 * @return bool
	 */
	public static function permission_undo() {
		return TWTK_Checkin::can_undo();
	}

	/**
	 * Rate limit per staff member. A busy door scans a few tickets a second at most.
	 *
	 * @return bool
	 */
	private static function allowed() {
		return TWTK_Guard::throttle( 'ci_' . get_current_user_id(), 300, MINUTE_IN_SECONDS );
	}

	/**
	 * POST /checkin
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_checkin( $request ) {
		if ( ! self::allowed() ) {
			return new WP_Error( 'twtk_rate_limited', __( 'Too many scans. Wait a moment.', 'planit-event-tickets' ), array( 'status' => 429 ) );
		}
		$result            = TWTK_Checkin::check_in(
			(string) $request->get_param( 'code' ),
			(int) $request->get_param( 'event_id' ),
			get_current_user_id(),
			(string) $request->get_param( 'source' ),
			(string) $request->get_param( 'note' )
		);
		$result['summary'] = TWTK_Checkin::counts( (int) $request->get_param( 'event_id' ) );
		return rest_ensure_response( $result );
	}

	/**
	 * GET /checkin/search
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_search( $request ) {
		if ( ! self::allowed() ) {
			return new WP_Error( 'twtk_rate_limited', __( 'Too many requests. Wait a moment.', 'planit-event-tickets' ), array( 'status' => 429 ) );
		}
		$out = array();
		foreach ( TWTK_Checkin::search( (int) $request->get_param( 'event_id' ), (string) $request->get_param( 'q' ) ) as $row ) {
			$out[] = array(
				'code'      => (string) $row['ticket_code'],
				'attendee'  => (string) $row['attendee_name'],
				'email'     => (string) $row['attendee_email'],
				'type'      => (string) $row['type_name'],
				'status'    => (string) $row['status'],
				'used'      => (int) $row['checkins_used'],
				'allowed'   => (int) $row['checkins_allowed'],
				'remaining' => max( 0, (int) $row['checkins_allowed'] - (int) $row['checkins_used'] ),
			);
		}
		return rest_ensure_response( array( 'results' => $out ) );
	}

	/**
	 * GET /checkin/summary
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function rest_summary( $request ) {
		return rest_ensure_response( TWTK_Checkin::counts( (int) $request->get_param( 'event_id' ) ) );
	}

	/**
	 * POST /checkin/undo
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_undo( $request ) {
		if ( ! TWTK_Checkin::undo( (int) $request->get_param( 'checkin_id' ), get_current_user_id() ) ) {
			return new WP_Error( 'twtk_undo_failed', __( 'That entry could not be reversed.', 'planit-event-tickets' ), array( 'status' => 409 ) );
		}
		return rest_ensure_response( array( 'ok' => true ) );
	}
}
