<?php
/**
 * Applications: approve first, then pay (vendor and sponsor spaces).
 *
 * @package PlanIt_Event_Tickets
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned custom tables; names from $wpdb->prefix, values prepared.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A ticket type marked "requires an application" cannot be bought directly. A buyer applies, an organiser
 * approves (which holds the spaces), and the buyer pays through the normal checkout using a private link.
 *
 * Statuses: pending, approved (spaces held), declined, expired (hold ran out), ordered (checkout started,
 * the order now owns the hold), paid, lapsed (the order's hold ended unpaid).
 */
class TWTK_Applications {

	const STATUSES = array( 'pending', 'approved', 'declined', 'expired', 'ordered', 'paid', 'lapsed' );

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'twtk_order_paid', array( __CLASS__, 'on_order_paid' ), 10, 1 );
		add_action( 'twtk_order_hold_ended', array( __CLASS__, 'on_order_hold_ended' ), 10, 1 );
	}

	/**
	 * One application by ID.
	 *
	 * @param int $id Application ID.
	 * @return array<string,mixed>|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'applications' ) );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * One application by its private key.
	 *
	 * @param string $key 32 hex characters.
	 * @return array<string,mixed>|null
	 */
	public static function get_by_key( $key ) {
		global $wpdb;
		if ( ! preg_match( '/^[a-f0-9]{32}$/', (string) $key ) ) {
			return null;
		}
		$table = esc_sql( TWTK_DB::table( 'applications' ) );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE app_key = %s", (string) $key ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * List for the admin screen.
	 *
	 * @param string $status Status filter ('' = all).
	 * @param int    $limit  Max rows.
	 * @return array<int,array<string,mixed>>
	 */
	public static function query( $status = '', $limit = 200 ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'applications' ) );
		$limit = max( 1, (int) $limit );
		if ( in_array( $status, self::STATUSES, true ) ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = %s ORDER BY id DESC LIMIT %d", $status, $limit ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit ), ARRAY_A );
		}
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Count of applications waiting for a decision.
	 *
	 * @return int
	 */
	public static function pending_count() {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'applications' ) );
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'pending'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix; no user input.
	}

	/**
	 * Does an approved application allow buying exactly this line?
	 *
	 * @param array<string,mixed>|null $app      Application row (from the database, never from the request).
	 * @param int                      $event_id Event ID.
	 * @param int                      $type_id  Ticket type ID.
	 * @param int                      $qty      Quantity.
	 * @param int|null                 $now      Timestamp (tests).
	 * @return bool
	 */
	public static function covers( $app, $event_id, $type_id, $qty, $now = null ) {
		if ( ! is_array( $app ) || 'approved' !== $app['status'] || empty( $app['seats_held'] ) ) {
			return false;
		}
		if ( (int) $app['event_id'] !== (int) $event_id || (int) $app['ticket_type_id'] !== (int) $type_id || (int) $app['qty'] !== (int) $qty ) {
			return false;
		}
		$expires = TWTK_DB::to_ts( $app['expires_gmt'] );
		$ts      = null === $now ? time() : (int) $now;
		return $expires && $expires > $ts;
	}

	/**
	 * Private pay link for an approved application.
	 *
	 * @param array<string,mixed> $app Application row.
	 * @return string
	 */
	public static function pay_url( array $app ) {
		$base = get_permalink( (int) $app['event_id'] );
		if ( ! $base ) {
			$base = home_url( '/' );
		}
		return add_query_arg( 'twtk_application', (string) $app['app_key'], $base );
	}

	/**
	 * Submit an application from the public form.
	 *
	 * @param array<string,mixed> $in event_id, ticket_type_id, qty, buyer, organization, message, guard.
	 * @return int|WP_Error Application ID.
	 */
	public static function submit( array $in ) {
		$buyer = TWTK_Checkout::clean_buyer( isset( $in['buyer'] ) ? $in['buyer'] : array() );
		$guard = TWTK_Guard::check_checkout( isset( $in['guard'] ) && is_array( $in['guard'] ) ? $in['guard'] : array(), $buyer['email'] );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		if ( ! TWTK_License::can_sell() ) {
			return new WP_Error( 'twtk_license', __( 'Applications are not open right now.', 'planit-event-tickets' ), array( 'status' => 403 ) );
		}
		$event_id = isset( $in['event_id'] ) ? absint( $in['event_id'] ) : 0;
		$type_id  = isset( $in['ticket_type_id'] ) ? absint( $in['ticket_type_id'] ) : 0;
		$qty      = isset( $in['qty'] ) ? (int) $in['qty'] : 1;
		$event    = $event_id > 0 ? get_post( $event_id ) : null;
		if ( ! $event || 'twec_event' !== $event->post_type || 'publish' !== $event->post_status ) {
			return new WP_Error( 'twtk_event', __( 'That event could not be found.', 'planit-event-tickets' ), array( 'status' => 404 ) );
		}
		$type = $type_id > 0 ? TWTK_Ticket_Types::get( $type_id ) : null;
		if ( ! $type || (int) $type['event_id'] !== $event_id || empty( $type['application_mode'] ) || 'ticket' !== $type['kind'] ) {
			return new WP_Error( 'twtk_type', __( 'That option is not available for applications.', 'planit-event-tickets' ), array( 'status' => 400 ) );
		}
		$state = TWTK_Ticket_Types::sale_state( $type );
		if ( 'on_sale' !== $state ) {
			return new WP_Error( 'twtk_type', TWTK_Checkout::state_message( $state, $type ), array( 'status' => 400 ) );
		}
		$min = max( 1, (int) $type['min_per_order'] );
		$max = max( $min, (int) $type['max_per_order'] );
		if ( $qty < $min || $qty > $max ) {
			return new WP_Error(
				'twtk_qty',
				sprintf(
					/* translators: 1: minimum, 2: maximum */
					__( 'Please ask for between %1$d and %2$d.', 'planit-event-tickets' ),
					$min,
					$max
				),
				array( 'status' => 400 )
			);
		}
		$errors = new WP_Error();
		if ( '' === $buyer['name'] ) {
			$errors->add( 'twtk_buyer_name', __( 'Please enter your name.', 'planit-event-tickets' ) );
		}
		if ( '' === $buyer['email'] || ! is_email( $buyer['email'] ) ) {
			$errors->add( 'twtk_buyer_email', __( 'Please enter a valid email address.', 'planit-event-tickets' ) );
		}
		if ( $errors->has_errors() ) {
			$errors->add_data( array( 'status' => 400 ) );
			return $errors;
		}
		$left = TWTK_Capacity::remaining_for( $type );
		if ( null !== $left && $left < $qty ) {
			return new WP_Error( 'twtk_sold_out', TWTK_Checkout::state_message( 'sold_out', $type ), array( 'status' => 409 ) );
		}
		if ( self::has_open( $event_id, $type_id, $buyer['email'] ) ) {
			return new WP_Error( 'twtk_duplicate', __( 'You already have an application for this. We will email you when it has been reviewed.', 'planit-event-tickets' ), array( 'status' => 409 ) );
		}

		global $wpdb;
		$now = TWTK_DB::now_gmt();
		$ok  = $wpdb->insert(
			TWTK_DB::table( 'applications' ),
			array(
				'app_key'        => bin2hex( random_bytes( 16 ) ),
				'event_id'       => $event_id,
				'ticket_type_id' => $type_id,
				'qty'            => $qty,
				'buyer_name'     => $buyer['name'],
				'buyer_email'    => strtolower( $buyer['email'] ),
				'buyer_phone'    => $buyer['phone'],
				'organization'   => self::clip( isset( $in['organization'] ) ? sanitize_text_field( (string) $in['organization'] ) : '', 190 ),
				'message'        => self::clip( isset( $in['message'] ) ? sanitize_textarea_field( (string) $in['message'] ) : '', 4000 ),
				'status'         => 'pending',
				'ip_hash'        => TWTK_Guard::ip_for_storage(),
				'created_gmt'    => $now,
				'updated_gmt'    => $now,
			)
		);
		if ( false === $ok ) {
			return new WP_Error( 'twtk_db', __( 'Could not save your application. Please try again.', 'planit-event-tickets' ), array( 'status' => 500 ) );
		}
		$app_id = (int) $wpdb->insert_id;
		$app    = self::get( $app_id );

		/**
		 * Fires after an application is received.
		 *
		 * @param int                 $app_id Application ID.
		 * @param array<string,mixed> $app    Application row.
		 */
		do_action( 'twtk_application_received', $app_id, $app );
		self::mail_received( $app );
		return $app_id;
	}

	/**
	 * Is there already a pending or approved application from this email for this type?
	 *
	 * @param int    $event_id Event ID.
	 * @param int    $type_id  Ticket type ID.
	 * @param string $email    Applicant email.
	 * @return bool
	 */
	public static function has_open( $event_id, $type_id, $email ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'applications' ) );
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE event_id = %d AND ticket_type_id = %d AND buyer_email = %s AND status IN ('pending','approved','ordered')",
				(int) $event_id,
				(int) $type_id,
				strtolower( (string) $email )
			)
		);
		return $count > 0;
	}

	/**
	 * Approve: hold the spaces, set the payment window and email the pay link.
	 *
	 * @param int    $id      Application ID.
	 * @param string $note    Optional note to the applicant.
	 * @param int    $user_id Deciding user.
	 * @return array<string,mixed>|WP_Error The updated application.
	 */
	public static function approve( $id, $note = '', $user_id = 0 ) {
		global $wpdb;
		$app = self::get( $id );
		if ( ! $app ) {
			return new WP_Error( 'twtk_app', __( 'That application was not found.', 'planit-event-tickets' ) );
		}
		if ( ! in_array( $app['status'], array( 'pending', 'declined', 'expired', 'lapsed' ), true ) ) {
			return new WP_Error( 'twtk_app', __( 'This application cannot be approved from its current status.', 'planit-event-tickets' ) );
		}
		// Claim the status first so a double click cannot hold the spaces twice.
		$table = esc_sql( TWTK_DB::table( 'applications' ) );
		$claim = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'approved', seats_held = 0, updated_gmt = %s WHERE id = %d AND status = %s",
				TWTK_DB::now_gmt(),
				(int) $app['id'],
				(string) $app['status']
			)
		);
		if ( 1 !== (int) $claim ) {
			return new WP_Error( 'twtk_app', __( 'This application was just changed by someone else. Reload and check it.', 'planit-event-tickets' ) );
		}
		$reserved = TWTK_Capacity::reserve_many( array( (int) $app['ticket_type_id'] => (int) $app['qty'] ) );
		if ( true !== $reserved ) {
			$wpdb->update( TWTK_DB::table( 'applications' ), array( 'status' => $app['status'] ), array( 'id' => (int) $app['id'] ) );
			return new WP_Error( 'twtk_sold_out', __( 'There is not enough capacity left to approve this application.', 'planit-event-tickets' ) );
		}
		$hours = max( 1, (int) TWTK_Settings::get( 'application_hold_hours', 72 ) );
		$now   = time();
		$wpdb->update(
			TWTK_DB::table( 'applications' ),
			array(
				'seats_held'  => 1,
				'admin_note'  => self::clip( sanitize_textarea_field( (string) $note ), 4000 ),
				'decided_by'  => (int) $user_id,
				'decided_gmt' => TWTK_DB::now_gmt( $now ),
				'expires_gmt' => TWTK_DB::now_gmt( $now + ( $hours * HOUR_IN_SECONDS ) ),
				'updated_gmt' => TWTK_DB::now_gmt( $now ),
			),
			array( 'id' => (int) $app['id'] )
		);
		$app = self::get( (int) $app['id'] );
		/**
		 * Fires after an application is approved and its spaces are held.
		 *
		 * @param int                 $app_id Application ID.
		 * @param array<string,mixed> $app    Application row.
		 */
		do_action( 'twtk_application_approved', (int) $app['id'], $app );
		self::mail_decision( $app, true );
		return $app;
	}

	/**
	 * Decline (releases held spaces if there are any).
	 *
	 * @param int    $id      Application ID.
	 * @param string $note    Optional note to the applicant.
	 * @param int    $user_id Deciding user.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function decline( $id, $note = '', $user_id = 0 ) {
		global $wpdb;
		$app = self::get( $id );
		if ( ! $app ) {
			return new WP_Error( 'twtk_app', __( 'That application was not found.', 'planit-event-tickets' ) );
		}
		if ( ! in_array( $app['status'], array( 'pending', 'approved' ), true ) ) {
			return new WP_Error( 'twtk_app', __( 'This application cannot be declined from its current status.', 'planit-event-tickets' ) );
		}
		$table = esc_sql( TWTK_DB::table( 'applications' ) );
		$claim = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'declined', updated_gmt = %s WHERE id = %d AND status = %s",
				TWTK_DB::now_gmt(),
				(int) $app['id'],
				(string) $app['status']
			)
		);
		if ( 1 !== (int) $claim ) {
			return new WP_Error( 'twtk_app', __( 'This application was just changed by someone else. Reload and check it.', 'planit-event-tickets' ) );
		}
		self::release_seats( $app );
		$wpdb->update(
			TWTK_DB::table( 'applications' ),
			array(
				'admin_note'  => self::clip( sanitize_textarea_field( (string) $note ), 4000 ),
				'decided_by'  => (int) $user_id,
				'decided_gmt' => TWTK_DB::now_gmt(),
			),
			array( 'id' => (int) $app['id'] )
		);
		$app = self::get( (int) $app['id'] );
		/**
		 * Fires after an application is declined.
		 *
		 * @param int                 $app_id Application ID.
		 * @param array<string,mixed> $app    Application row.
		 */
		do_action( 'twtk_application_declined', (int) $app['id'], $app );
		self::mail_decision( $app, false );
		return $app;
	}

	/**
	 * Give held spaces back (once) and clear the flag.
	 *
	 * @param array<string,mixed> $app Application row as it was before the status change.
	 * @return void
	 */
	private static function release_seats( array $app ) {
		global $wpdb;
		if ( empty( $app['seats_held'] ) ) {
			return;
		}
		$table = esc_sql( TWTK_DB::table( 'applications' ) );
		$flag  = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET seats_held = 0 WHERE id = %d AND seats_held = 1", (int) $app['id'] ) );
		if ( 1 === (int) $flag ) {
			TWTK_Capacity::release( (int) $app['ticket_type_id'], (int) $app['qty'] );
		}
	}

	/**
	 * Cron: approved applications that were not paid in time lose their spaces.
	 *
	 * @param int|null $now   Timestamp (tests).
	 * @param int      $limit Max rows per run.
	 * @return int Applications expired.
	 */
	public static function sweep_expired( $now = null, $limit = 100 ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'applications' ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = 'approved' AND expires_gmt IS NOT NULL AND expires_gmt < %s ORDER BY id ASC LIMIT %d",
				TWTK_DB::now_gmt( $now ),
				(int) $limit
			),
			ARRAY_A
		);
		$count = 0;
		foreach ( (array) $rows as $app ) {
			$claim = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET status = 'expired', updated_gmt = %s WHERE id = %d AND status = 'approved'",
					TWTK_DB::now_gmt(),
					(int) $app['id']
				)
			);
			if ( 1 !== (int) $claim ) {
				continue;
			}
			self::release_seats( $app );
			++$count;
			/**
			 * Fires when an approved application ran out of time unpaid.
			 *
			 * @param int $app_id Application ID.
			 */
			do_action( 'twtk_application_expired', (int) $app['id'] );
		}
		return $count;
	}

	/**
	 * Checkout started from an approved application: the order now owns the hold.
	 *
	 * @param int $app_id   Application ID.
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function attach_order( $app_id, $order_id ) {
		global $wpdb;
		$wpdb->update(
			TWTK_DB::table( 'applications' ),
			array(
				'status'      => 'ordered',
				'seats_held'  => 0,
				'order_id'    => (int) $order_id,
				'updated_gmt' => TWTK_DB::now_gmt(),
			),
			array( 'id' => (int) $app_id )
		);
	}

	/**
	 * Find the application behind an order.
	 *
	 * @param int $order_id Order ID.
	 * @return array<string,mixed>|null
	 */
	public static function for_order( $order_id ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'applications' ) );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE order_id = %d", (int) $order_id ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * Order paid: close the application.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function on_order_paid( $order_id ) {
		global $wpdb;
		$app = self::for_order( (int) $order_id );
		if ( $app ) {
			$wpdb->update(
				TWTK_DB::table( 'applications' ),
				array(
					'status'      => 'paid',
					'updated_gmt' => TWTK_DB::now_gmt(),
				),
				array( 'id' => (int) $app['id'] )
			);
		}
	}

	/**
	 * Order lost its hold unpaid: the application lapses (an organiser can approve it again).
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function on_order_hold_ended( $order_id ) {
		global $wpdb;
		$app = self::for_order( (int) $order_id );
		if ( $app && 'ordered' === $app['status'] ) {
			$wpdb->update(
				TWTK_DB::table( 'applications' ),
				array(
					'status'      => 'lapsed',
					'updated_gmt' => TWTK_DB::now_gmt(),
				),
				array( 'id' => (int) $app['id'] )
			);
		}
	}

	/**
	 * Clip a string to a length (multibyte safe).
	 *
	 * @param string $value Text.
	 * @param int    $max   Max characters.
	 * @return string
	 */
	private static function clip( $value, $max ) {
		$value = (string) $value;
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
	}

	/**
	 * Receipt to the applicant and a note to the organisers.
	 *
	 * @param array<string,mixed> $app Application row.
	 * @return void
	 */
	private static function mail_received( array $app ) {
		$event = get_the_title( (int) $app['event_id'] );
		$type  = TWTK_Ticket_Types::get( (int) $app['ticket_type_id'] );
		$name  = $type ? (string) $type['name'] : '';
		TWTK_Email::send_plain(
			$app['buyer_email'],
			sprintf(
				/* translators: %s: event title */
				__( 'We received your application for %s', 'planit-event-tickets' ),
				$event
			),
			array(
				/* translators: %s: applicant name */
				sprintf( __( 'Hello %s,', 'planit-event-tickets' ), $app['buyer_name'] ),
				'',
				sprintf(
					/* translators: 1: quantity, 2: ticket name, 3: event title */
					__( 'Thank you. We received your application for %1$d x %2$s at %3$s.', 'planit-event-tickets' ),
					(int) $app['qty'],
					$name,
					$event
				),
				__( 'Nothing has been charged. We will email you when it has been reviewed. If it is approved, that email has a private link to pay.', 'planit-event-tickets' ),
			)
		);
		TWTK_Email::send_plain(
			TWTK_Settings::notify_recipients( (int) $app['event_id'] ),
			sprintf(
				/* translators: 1: applicant name, 2: event title */
				__( '[Tickets] New application from %1$s - %2$s', 'planit-event-tickets' ),
				$app['buyer_name'],
				$event
			),
			array(
				sprintf(
					/* translators: 1: quantity, 2: ticket name */
					__( 'Requested: %1$d x %2$s', 'planit-event-tickets' ),
					(int) $app['qty'],
					$name
				),
				__( 'Applicant', 'planit-event-tickets' ) . ': ' . $app['buyer_name'] . ' (' . $app['buyer_email'] . ')',
				'' !== (string) $app['organization'] ? __( 'Organisation', 'planit-event-tickets' ) . ': ' . $app['organization'] : '',
				'' !== (string) $app['message'] ? __( 'Message', 'planit-event-tickets' ) . ': ' . $app['message'] : '',
				'',
				admin_url( 'edit.php?post_type=twec_event&page=twtk-applications&view=' . (int) $app['id'] ),
			)
		);
	}

	/**
	 * Decision email to the applicant.
	 *
	 * @param array<string,mixed> $app      Application row.
	 * @param bool                $approved Approved or declined.
	 * @return void
	 */
	private static function mail_decision( array $app, $approved ) {
		$event = get_the_title( (int) $app['event_id'] );
		$lines = array(
			/* translators: %s: applicant name */
			sprintf( __( 'Hello %s,', 'planit-event-tickets' ), $app['buyer_name'] ),
			'',
		);
		if ( $approved ) {
			$hours   = max( 1, (int) TWTK_Settings::get( 'application_hold_hours', 72 ) );
			$lines[] = sprintf(
				/* translators: %s: event title */
				__( 'Good news: your application for %s was approved.', 'planit-event-tickets' ),
				$event
			);
			$lines[] = sprintf(
				/* translators: %d: hours */
				_n( 'We are holding your space for %d hour. Use your private link to pay and receive your tickets:', 'We are holding your space for %d hours. Use your private link to pay and receive your tickets:', $hours, 'planit-event-tickets' ),
				$hours
			);
			$lines[] = self::pay_url( $app );
			$subject = sprintf(
				/* translators: %s: event title */
				__( 'Your application for %s was approved', 'planit-event-tickets' ),
				$event
			);
		} else {
			$lines[] = sprintf(
				/* translators: %s: event title */
				__( 'Thank you for applying for %s. We are not able to offer you a space this time.', 'planit-event-tickets' ),
				$event
			);
			$subject = sprintf(
				/* translators: %s: event title */
				__( 'About your application for %s', 'planit-event-tickets' ),
				$event
			);
		}
		if ( '' !== trim( (string) $app['admin_note'] ) ) {
			$lines[] = '';
			$lines[] = (string) $app['admin_note'];
		}
		TWTK_Email::send_plain( $app['buyer_email'], $subject, $lines );
	}
}
