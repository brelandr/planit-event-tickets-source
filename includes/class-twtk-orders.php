<?php
/**
 * Orders and the order state machine (R-034).
 *
 * @package PlanIt_Event_Tickets
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned custom tables; names from $wpdb->prefix, values prepared.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Order CRUD, atomic status transitions and payment side effects.
 */
class TWTK_Orders {

	/**
	 * Allowed transitions: from => list of to.
	 *
	 * Expired/cancelled may become paid when a late payment is honoured, or refunded when it cannot be (R-023).
	 * Disputed may return to paid when a dispute is won (R-073).
	 *
	 * @var array<string,string[]>
	 */
	const TRANSITIONS = array(
		'pending'            => array( 'paid', 'expired', 'cancelled', 'failed' ),
		'paid'               => array( 'partially_refunded', 'refunded', 'disputed' ),
		'partially_refunded' => array( 'partially_refunded', 'refunded', 'disputed' ),
		'expired'            => array( 'paid', 'refunded' ),
		'cancelled'          => array( 'paid', 'refunded' ),
		'failed'             => array(),
		'refunded'           => array(),
		'disputed'           => array( 'paid', 'refunded', 'partially_refunded' ),
	);

	/**
	 * Columns that transition() may update alongside the status.
	 *
	 * @var array<string,string> column => placeholder
	 */
	const EXTRA_COLUMNS = array(
		'paid_at_gmt'        => '%s',
		'gateway_payment_id' => '%s',
		'gateway_session_id' => '%s',
		'hold_expires_gmt'   => '%s',
		'refunded_minor'     => '%d',
	);

	/**
	 * Whether a status change is allowed.
	 *
	 * @param string $from Current status.
	 * @param string $to   Target status.
	 * @return bool
	 */
	public static function can_transition( $from, $to ) {
		return isset( self::TRANSITIONS[ $from ] ) && in_array( $to, self::TRANSITIONS[ $from ], true );
	}

	/**
	 * New unguessable order key (32 hex characters).
	 *
	 * @return string
	 */
	public static function new_order_key() {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * Is this a well-formed order key?
	 *
	 * @param string $key Candidate.
	 * @return bool
	 */
	public static function is_valid_key( $key ) {
		return (bool) preg_match( '/^[a-f0-9]{32}$/', (string) $key );
	}

	/**
	 * Order by ID.
	 *
	 * @param int $id Order ID.
	 * @return array<string,mixed>|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'orders' ) );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Order by public key.
	 *
	 * @param string $key Order key.
	 * @return array<string,mixed>|null
	 */
	public static function get_by_key( $key ) {
		global $wpdb;
		if ( ! self::is_valid_key( $key ) ) {
			return null;
		}
		$table = esc_sql( TWTK_DB::table( 'orders' ) );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE order_key = %s", $key ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Order by gateway session ID.
	 *
	 * @param string $session_id Stripe Checkout Session ID.
	 * @return array<string,mixed>|null
	 */
	public static function get_by_session( $session_id ) {
		global $wpdb;
		if ( '' === (string) $session_id ) {
			return null;
		}
		$table = esc_sql( TWTK_DB::table( 'orders' ) );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE gateway_session_id = %s LIMIT 1", $session_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Order by gateway payment ID (Stripe PaymentIntent). Used to map refunds and disputes.
	 *
	 * @param string $payment_id Payment ID.
	 * @return array<string,mixed>|null
	 */
	public static function get_by_payment( $payment_id ) {
		global $wpdb;
		if ( '' === (string) $payment_id ) {
			return null;
		}
		$table = esc_sql( TWTK_DB::table( 'orders' ) );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE gateway_payment_id = %s LIMIT 1", $payment_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Items of an order.
	 *
	 * @param int $order_id Order ID.
	 * @return array<int,array<string,mixed>>
	 */
	public static function get_items( $order_id ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'order_items' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE order_id = %d ORDER BY id ASC", (int) $order_id ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Create an order, its items and its pending tickets in one go.
	 *
	 * Capacity must already be reserved by the caller. On failure everything inserted here is removed
	 * and a WP_Error is returned; the caller releases the reservation.
	 *
	 * @param array<string,mixed>            $order Order columns (no id/key/timestamps).
	 * @param array<int,array<string,mixed>> $lines Each: type (row), qty, unit_price_minor, attendees (list).
	 * @return int|WP_Error Order ID.
	 */
	public static function create( array $order, array $lines ) {
		global $wpdb;
		$now   = TWTK_DB::now_gmt();
		$order = array_merge(
			array(
				'status'         => 'pending',
				'discount_minor' => 0,
				'refunded_minor' => 0,
			),
			$order,
			array(
				'order_key'   => self::new_order_key(),
				'created_gmt' => $now,
				'updated_gmt' => $now,
			)
		);
		if ( false === $wpdb->insert( TWTK_DB::table( 'orders' ), $order ) ) {
			return new WP_Error( 'twtk_db', __( 'Could not create the order.', 'planit-event-tickets' ) );
		}
		$order_id = (int) $wpdb->insert_id;

		foreach ( $lines as $line ) {
			$type = $line['type'];
			$qty  = (int) $line['qty'];
			$ok   = $wpdb->insert(
				TWTK_DB::table( 'order_items' ),
				array(
					'order_id'         => $order_id,
					'ticket_type_id'   => (int) $type['id'],
					'name_snapshot'    => (string) $type['name'],
					'qty'              => $qty,
					'unit_price_minor' => (int) $line['unit_price_minor'],
					'line_total_minor' => (int) $line['unit_price_minor'] * $qty,
				)
			);
			if ( false === $ok ) {
				self::delete_rows( $order_id );
				return new WP_Error( 'twtk_db', __( 'Could not create the order.', 'planit-event-tickets' ) );
			}
			$item_id   = (int) $wpdb->insert_id;
			$attendees = isset( $line['attendees'] ) && is_array( $line['attendees'] ) ? array_values( $line['attendees'] ) : array();
			for ( $i = 0; $i < $qty; $i++ ) {
				$attendee  = isset( $attendees[ $i ] ) && is_array( $attendees[ $i ] ) ? $attendees[ $i ] : array();
				$ticket_id = TWTK_Tickets::create_pending( $order_id, $item_id, $type, $attendee );
				if ( is_wp_error( $ticket_id ) ) {
					self::delete_rows( $order_id );
					return $ticket_id;
				}
			}
		}

		self::add_event( $order_id, 'created', __( 'Order created; capacity held.', 'planit-event-tickets' ), 0 );
		/**
		 * Fires after a pending order and its held tickets exist.
		 *
		 * @param int                 $order_id Order ID.
		 * @param array<string,mixed> $order    Order columns inserted.
		 */
		do_action( 'twtk_order_created', $order_id, $order );
		return $order_id;
	}

	/**
	 * Remove an order and its dependants (only used to roll back a failed create()).
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	private static function delete_rows( $order_id ) {
		global $wpdb;
		$wpdb->delete( TWTK_DB::table( 'tickets' ), array( 'order_id' => (int) $order_id ) );
		$wpdb->delete( TWTK_DB::table( 'order_items' ), array( 'order_id' => (int) $order_id ) );
		$wpdb->delete( TWTK_DB::table( 'order_events' ), array( 'order_id' => (int) $order_id ) );
		$wpdb->delete( TWTK_DB::table( 'orders' ), array( 'id' => (int) $order_id ) );
	}

	/**
	 * Atomic status change: only succeeds if the order is still in one of the expected statuses.
	 *
	 * The caller that wins this UPDATE owns the side effects (release capacity, issue tickets),
	 * which is what makes duplicate webhooks and racing sweeps harmless.
	 *
	 * @param int                 $order_id Order ID.
	 * @param string|string[]     $from     Expected current status(es).
	 * @param string              $to       Target status.
	 * @param array<string,mixed> $extra    Extra columns to set (see EXTRA_COLUMNS).
	 * @return bool True when this call changed the status.
	 */
	public static function transition( $order_id, $from, $to, array $extra = array() ) {
		global $wpdb;
		$from    = array_values( (array) $from );
		$allowed = array();
		foreach ( $from as $status ) {
			if ( self::can_transition( $status, $to ) ) {
				$allowed[] = $status;
			}
		}
		if ( empty( $allowed ) ) {
			self::add_event(
				$order_id,
				'illegal_transition',
				sprintf(
					/* translators: 1: list of statuses, 2: target status */
					__( 'Rejected status change from %1$s to %2$s.', 'planit-event-tickets' ),
					implode( '/', $from ),
					$to
				),
				0
			);
			return false;
		}

		$sets = array( 'status = %s', 'updated_gmt = %s' );
		$args = array( $to, TWTK_DB::now_gmt() );
		foreach ( $extra as $column => $value ) {
			if ( ! isset( self::EXTRA_COLUMNS[ $column ] ) ) {
				continue;
			}
			$sets[] = $column . ' = ' . self::EXTRA_COLUMNS[ $column ];
			$args[] = $value;
		}
		$args[] = (int) $order_id;
		$ph     = implode( ',', array_fill( 0, count( $allowed ), '%s' ) );
		$args   = array_merge( $args, $allowed );
		$table  = esc_sql( TWTK_DB::table( 'orders' ) );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET " . implode( ', ', $sets ) . " WHERE id = %d AND status IN ({$ph})", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- SET list built from a fixed column whitelist.
				$args
			)
		);
		return 1 === (int) $wpdb->rows_affected;
	}

	/**
	 * Store the gateway and session on an order after the session is created.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $session_id Gateway session ID.
	 * @param string $gateway    Gateway slug.
	 * @return bool
	 */
	public static function set_gateway_session( $order_id, $session_id, $gateway = 'stripe' ) {
		global $wpdb;
		$ok = $wpdb->update(
			TWTK_DB::table( 'orders' ),
			array(
				'gateway'            => $gateway,
				'gateway_session_id' => $session_id,
				'updated_gmt'        => TWTK_DB::now_gmt(),
			),
			array( 'id' => (int) $order_id )
		);
		return false !== $ok;
	}

	/**
	 * Remember the gateway payment ID (needed to refund) without changing the status.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $payment_id Payment ID.
	 * @return void
	 */
	public static function set_payment_id( $order_id, $payment_id ) {
		global $wpdb;
		$wpdb->update(
			TWTK_DB::table( 'orders' ),
			array(
				'gateway_payment_id' => (string) $payment_id,
				'updated_gmt'        => TWTK_DB::now_gmt(),
			),
			array( 'id' => (int) $order_id )
		);
	}

	/**
	 * Append to the order timeline.
	 *
	 * @param int      $order_id Order ID.
	 * @param string   $type     Short type (created, paid, note, email_failed, ...).
	 * @param string   $message  Message. Never put secrets or full payloads here (R-094).
	 * @param int|null $user_id  Acting user (null = current user, 0 = system).
	 * @return void
	 */
	public static function add_event( $order_id, $type, $message, $user_id = null ) {
		global $wpdb;
		if ( null === $user_id ) {
			$user_id = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		}
		$wpdb->insert(
			TWTK_DB::table( 'order_events' ),
			array(
				'order_id'    => (int) $order_id,
				'type'        => substr( sanitize_key( $type ), 0, 30 ),
				'message'     => (string) $message,
				'user_id'     => (int) $user_id,
				'created_gmt' => TWTK_DB::now_gmt(),
			)
		);
	}

	/**
	 * Timeline rows, newest first.
	 *
	 * @param int $order_id Order ID.
	 * @return array<int,array<string,mixed>>
	 */
	public static function get_events( $order_id ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'order_events' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE order_id = %d ORDER BY id DESC", (int) $order_id ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Sum quantities per ticket type for an order.
	 *
	 * @param int $order_id Order ID.
	 * @return array<int,int> ticket_type_id => qty
	 */
	public static function lines_by_type( $order_id ) {
		$out = array();
		foreach ( self::get_items( $order_id ) as $item ) {
			$tid         = (int) $item['ticket_type_id'];
			$out[ $tid ] = ( isset( $out[ $tid ] ) ? $out[ $tid ] : 0 ) + (int) $item['qty'];
		}
		return $out;
	}

	/**
	 * Payment confirmed. Idempotent: only the first caller issues tickets and sends email.
	 *
	 * @param int                 $order_id Order ID.
	 * @param array<string,mixed> $args     gateway_payment_id (string), notify (bool, default true).
	 * @return string paid | already | late_honoured | late_conflict | missing | conflict
	 */
	public static function mark_paid( $order_id, array $args = array() ) {
		$order = self::get( $order_id );
		if ( ! $order ) {
			return 'missing';
		}
		$notify = ! isset( $args['notify'] ) || $args['notify'];
		$extra  = array( 'paid_at_gmt' => TWTK_DB::now_gmt() );
		if ( ! empty( $args['gateway_payment_id'] ) ) {
			$extra['gateway_payment_id'] = (string) $args['gateway_payment_id'];
		}

		if ( in_array( $order['status'], array( 'paid', 'partially_refunded', 'refunded', 'disputed' ), true ) ) {
			return 'already';
		}

		if ( 'pending' === $order['status'] ) {
			if ( ! self::transition( $order_id, 'pending', 'paid', $extra ) ) {
				$fresh     = self::get( $order_id );
				$paid_like = array( 'paid', 'partially_refunded', 'refunded', 'disputed' );
				return ( $fresh && in_array( $fresh['status'], $paid_like, true ) ) ? 'already' : 'conflict';
			}
			foreach ( self::lines_by_type( $order_id ) as $type_id => $qty ) {
				TWTK_Capacity::commit( $type_id, $qty );
			}
			TWTK_Tickets::activate_for_order( $order_id );
			self::add_event( $order_id, 'paid', __( 'Payment confirmed; tickets issued.', 'planit-event-tickets' ), 0 );
			self::fire_paid( $order_id, $notify );
			return 'paid';
		}

		if ( in_array( $order['status'], array( 'expired', 'cancelled' ), true ) ) {
			$done = array();
			foreach ( self::lines_by_type( $order_id ) as $type_id => $qty ) {
				if ( ! TWTK_Capacity::sell_without_hold( $type_id, $qty ) ) {
					foreach ( $done as $done_id => $done_qty ) {
						TWTK_Capacity::unsell( $done_id, $done_qty );
					}
					self::add_event( $order_id, 'late_payment_conflict', __( 'Payment arrived after the hold expired and capacity is gone. The buyer must be refunded in the payment dashboard.', 'planit-event-tickets' ), 0 );
					/**
					 * Fires when a payment arrives for an order whose seats are no longer available.
					 *
					 * @param int $order_id Order ID.
					 */
					do_action( 'twtk_late_payment_conflict', $order_id );
					return 'late_conflict';
				}
				$done[ $type_id ] = $qty;
			}
			if ( ! self::transition( $order_id, array( 'expired', 'cancelled' ), 'paid', $extra ) ) {
				foreach ( $done as $done_id => $done_qty ) {
					TWTK_Capacity::unsell( $done_id, $done_qty );
				}
				return 'conflict';
			}
			TWTK_Tickets::activate_for_order( $order_id );
			self::add_event( $order_id, 'paid_late', __( 'Payment arrived after the hold expired; capacity was still available, so the order was honoured.', 'planit-event-tickets' ), 0 );
			self::fire_paid( $order_id, $notify );
			return 'late_honoured';
		}

		return 'conflict';
	}

	/**
	 * Fire the paid action and send emails.
	 *
	 * @param int  $order_id Order ID.
	 * @param bool $notify   Send emails.
	 * @return void
	 */
	private static function fire_paid( $order_id, $notify ) {
		/**
		 * Fires once when an order becomes paid and its tickets are valid.
		 *
		 * @param int $order_id Order ID.
		 */
		do_action( 'twtk_order_paid', $order_id );
		if ( $notify && class_exists( 'TWTK_Email', false ) ) {
			TWTK_Email::send_paid_emails( $order_id );
		}
	}

	/**
	 * Release the hold on an order that will not be paid, and mark it. Only the caller that wins the
	 * transition releases capacity.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $to       expired | cancelled | failed.
	 * @param string $message  Timeline message.
	 * @return bool True when this call ended the hold.
	 */
	public static function end_hold( $order_id, $to, $message = '' ) {
		if ( ! in_array( $to, array( 'expired', 'cancelled', 'failed' ), true ) ) {
			return false;
		}
		if ( ! self::transition( $order_id, 'pending', $to ) ) {
			return false;
		}
		foreach ( self::lines_by_type( $order_id ) as $type_id => $qty ) {
			TWTK_Capacity::release( $type_id, $qty );
		}
		TWTK_Tickets::expire_for_order( $order_id );
		if ( '' !== $message ) {
			self::add_event( $order_id, $to, $message, 0 );
		}
		/**
		 * Fires after a pending order lost its hold (expired, cancelled or failed) and capacity was released.
		 *
		 * @param int    $order_id Order ID.
		 * @param string $to       New status.
		 */
		do_action( 'twtk_order_hold_ended', $order_id, $to );
		if ( 'expired' === $to ) {
			/**
			 * Fires when a pending order's hold expires.
			 *
			 * @param int $order_id Order ID.
			 */
			do_action( 'twtk_order_expired', $order_id );
		}
		return true;
	}

	/**
	 * Expire every pending order whose hold has passed (cron sweep).
	 *
	 * @param int|null $now   Timestamp (tests).
	 * @param int      $limit Max orders per run.
	 * @return int Orders expired.
	 */
	public static function sweep_expired( $now = null, $limit = 100 ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'orders' ) );
		$ids   = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE status = 'pending' AND hold_expires_gmt IS NOT NULL AND hold_expires_gmt < %s ORDER BY id ASC LIMIT %d",
				TWTK_DB::now_gmt( $now ),
				(int) $limit
			)
		);
		$count = 0;
		foreach ( (array) $ids as $id ) {
			if ( self::end_hold( (int) $id, 'expired', __( 'Hold expired; capacity released.', 'planit-event-tickets' ) ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Base URL of the page that shows an order (settings page or the event permalink).
	 *
	 * @param array<string,mixed> $order Order row.
	 * @return string
	 */
	public static function order_url( array $order ) {
		$page_id = (int) TWTK_Settings::get( 'order_page_id', 0 );
		$base    = $page_id > 0 ? get_permalink( $page_id ) : '';
		if ( ! $base ) {
			$base = get_permalink( (int) $order['event_id'] );
		}
		if ( ! $base ) {
			$base = home_url( '/' );
		}
		return add_query_arg( 'twtk_order', $order['order_key'], $base );
	}
}
