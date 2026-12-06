<?php
/**
 * Refunds, dispute handling and reconciliation (R-070..R-075, R-023).
 *
 * Money rules:
 * - The refund amount is reserved on the order with one conditional UPDATE BEFORE the gateway is called,
 *   so two admins (or an admin and a webhook) can never refund more than was paid.
 * - The gateway call carries an idempotency key derived from our own refund row.
 * - A failed gateway call rolls the reservation back.
 * - Tickets are voided with per-ticket conditional UPDATEs; only the call that changes a row releases
 *   its capacity.
 *
 * @package PlanIt_Event_Tickets
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned custom tables; names from $wpdb->prefix, values prepared.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Refund engine.
 */
class TWTK_Refunds {

	const EVENT_POLICY_META = '_twtk_refund_policy';

	/**
	 * Statuses an order may be refunded from by an admin.
	 *
	 * @var string[]
	 */
	const REFUNDABLE = array( 'paid', 'partially_refunded' );

	/**
	 * Stripe only accepts three reason codes; the free-text reason stays on our own row.
	 *
	 * @return array<string,string> code => label
	 */
	public static function reasons() {
		return array(
			'requested_by_customer' => __( 'Requested by the buyer', 'planit-event-tickets' ),
			'duplicate'             => __( 'Duplicate payment', 'planit-event-tickets' ),
			'fraudulent'            => __( 'Fraudulent', 'planit-event-tickets' ),
			'other'                 => __( 'Other (explain in the note)', 'planit-event-tickets' ),
		);
	}

	/**
	 * One refund row.
	 *
	 * @param int $id Refund ID.
	 * @return array<string,mixed>|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'refunds' ) );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Refund rows of an order, oldest first.
	 *
	 * @param int $order_id Order ID.
	 * @return array<int,array<string,mixed>>
	 */
	public static function for_order( $order_id ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'refunds' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE order_id = %d ORDER BY id ASC", (int) $order_id ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Number of refunds (from the dashboard) that still need an admin to pick tickets.
	 *
	 * @return int
	 */
	public static function unmapped_count() {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'refunds' ) );
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE mapped = 0 AND status = 'succeeded'" );
	}

	/**
	 * Amount still refundable on an order.
	 *
	 * @param array<string,mixed> $order Order row.
	 * @return int Minor units.
	 */
	public static function refundable_minor( array $order ) {
		return max( 0, (int) $order['total_minor'] - (int) $order['refunded_minor'] );
	}

	/**
	 * What one ticket cost (its order line's unit price), for suggesting refund amounts.
	 *
	 * @param int $order_id Order ID.
	 * @return array<int,int> ticket_id => unit price in minor units.
	 */
	public static function ticket_values( $order_id ) {
		global $wpdb;
		$tickets = esc_sql( TWTK_DB::table( 'tickets' ) );
		$items   = esc_sql( TWTK_DB::table( 'order_items' ) );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.id, i.unit_price_minor FROM {$tickets} t LEFT JOIN {$items} i ON i.id = t.item_id WHERE t.order_id = %d",
				(int) $order_id
			),
			ARRAY_A
		);
		$out     = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['id'] ] = (int) $row['unit_price_minor'];
		}

		// A discount, fee or tax changes what was really paid: scale each ticket by total / subtotal (half up).
		$order = TWTK_Orders::get( (int) $order_id );
		if ( $order && (int) $order['subtotal_minor'] > 0 && (int) $order['total_minor'] !== (int) $order['subtotal_minor'] ) {
			$subtotal = (int) $order['subtotal_minor'];
			$total    = (int) $order['total_minor'];
			foreach ( $out as $ticket_id => $value ) {
				$out[ $ticket_id ] = intdiv( ( $value * $total * 2 ) + $subtotal, $subtotal * 2 );
			}
		}
		return $out;
	}

	/**
	 * Refund policy text for an event (event setting, then the global one).
	 *
	 * @param int $event_id Event ID.
	 * @return string Plain text.
	 */
	public static function policy_for_event( $event_id ) {
		$text = (string) get_post_meta( (int) $event_id, self::EVENT_POLICY_META, true );
		if ( '' === trim( $text ) ) {
			$text = (string) TWTK_Settings::get( 'refund_policy', '' );
		}
		return trim( wp_strip_all_tags( $text ) );
	}

	/**
	 * Admin refund (full, partial, or per ticket).
	 *
	 * @param int                 $order_id Order ID.
	 * @param array<string,mixed> $args     ticket_ids int[], amount_minor int|null (null = value of the tickets),
	 *                                      reason_code string, note string, release_capacity bool, notify bool,
	 *                                      full bool (refund everything left and void every valid ticket),
	 *                                      user_id int.
	 * @return array<string,mixed>|WP_Error refund_id, amount_minor, voided (int), status.
	 */
	public static function refund( $order_id, array $args = array() ) {
		$args = array_merge(
			array(
				'ticket_ids'       => array(),
				'amount_minor'     => null,
				'reason_code'      => 'requested_by_customer',
				'note'             => '',
				'release_capacity' => true,
				'notify'           => true,
				'full'             => false,
				'user_id'          => function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0,
				'source'           => 'admin',
			),
			$args
		);

		$order = TWTK_Orders::get( $order_id );
		if ( ! $order ) {
			return new WP_Error( 'twtk_refund_missing', __( 'Order not found.', 'planit-event-tickets' ) );
		}
		$late = 'late' === $args['source'];
		if ( ! $late && ! in_array( $order['status'], self::REFUNDABLE, true ) ) {
			return new WP_Error( 'twtk_refund_status', __( 'Only paid orders can be refunded.', 'planit-event-tickets' ) );
		}
		if ( $late && ! in_array( $order['status'], array( 'expired', 'cancelled' ), true ) ) {
			return new WP_Error( 'twtk_refund_status', __( 'This order is not waiting for a late-payment refund.', 'planit-event-tickets' ) );
		}
		if ( (int) $order['total_minor'] <= 0 || '' === (string) $order['gateway_payment_id'] ) {
			return new WP_Error( 'twtk_refund_nopay', __( 'This order has no payment to refund. Use "Void tickets" instead.', 'planit-event-tickets' ) );
		}

		$refundable = self::refundable_minor( $order );
		$tickets    = array();
		foreach ( TWTK_Tickets::get_by_order( $order_id ) as $ticket ) {
			$tickets[ (int) $ticket['id'] ] = $ticket;
		}
		$values = self::ticket_values( $order_id );

		$ticket_ids = array();
		if ( $args['full'] ) {
			foreach ( $tickets as $id => $ticket ) {
				if ( 'valid' === $ticket['status'] ) {
					$ticket_ids[] = $id;
				}
			}
			$amount = $refundable;
		} else {
			foreach ( array_unique( array_map( 'absint', (array) $args['ticket_ids'] ) ) as $id ) {
				if ( isset( $tickets[ $id ] ) && 'valid' === $tickets[ $id ]['status'] ) {
					$ticket_ids[] = $id;
				}
			}
			if ( null !== $args['amount_minor'] && '' !== $args['amount_minor'] ) {
				$amount = (int) $args['amount_minor'];
			} else {
				$amount = 0;
				foreach ( $ticket_ids as $id ) {
					$amount += isset( $values[ $id ] ) ? $values[ $id ] : 0;
				}
			}
		}
		if ( $late ) {
			$amount = $refundable;
		}
		if ( $amount <= 0 ) {
			return new WP_Error( 'twtk_refund_amount', __( 'Enter an amount to refund, or choose tickets that cost money.', 'planit-event-tickets' ) );
		}
		if ( $amount > $refundable ) {
			return new WP_Error(
				'twtk_refund_exceeds',
				sprintf(
					/* translators: %s: formatted maximum refundable amount */
					__( 'You can refund at most %s on this order.', 'planit-event-tickets' ),
					TWTK_Money::format( $refundable, $order['currency'], true )
				)
			);
		}

		global $wpdb;
		$refunds_table = esc_sql( TWTK_DB::table( 'refunds' ) );
		$wpdb->insert(
			$refunds_table,
			array(
				'order_id'         => (int) $order_id,
				'gateway'          => (string) $order['gateway'],
				'amount_minor'     => $amount,
				'currency'         => TWTK_Money::normalize_currency( $order['currency'] ),
				'reason'           => substr( self::reason_text( (string) $args['reason_code'], (string) $args['note'] ), 0, 190 ),
				'source'           => substr( (string) $args['source'], 0, 12 ),
				'status'           => 'pending',
				'ticket_ids'       => implode( ',', $ticket_ids ),
				'mapped'           => 1,
				'release_capacity' => $args['release_capacity'] ? 1 : 0,
				'created_by'       => (int) $args['user_id'],
				'created_gmt'      => TWTK_DB::now_gmt(),
			)
		);
		$refund_id = (int) $wpdb->insert_id;
		if ( $refund_id <= 0 ) {
			return new WP_Error( 'twtk_db', __( 'Could not record the refund.', 'planit-event-tickets' ) );
		}

		// 1. Reserve the money on the order (atomic). Nothing has left Stripe yet.
		if ( ! self::reserve_amount( $order_id, $amount, $late ? array( 'expired', 'cancelled' ) : self::REFUNDABLE ) ) {
			self::set_status( $refund_id, 'failed' );
			return new WP_Error( 'twtk_refund_race', __( 'Another refund was recorded at the same moment. Reload the order and check the amount left.', 'planit-event-tickets' ) );
		}

		// 2. Ask the gateway. The key is ours, so retrying the same refund row can never pay twice.
		$result = self::gateway_refund(
			$order,
			$amount,
			(string) $args['reason_code'],
			$late ? 'twtk_refund_late_' . (int) $order_id : 'twtk_refund_' . $refund_id, // A late refund is one-per-order, so a retry after a timeout reuses the key.
			array(
				'twtk_order_id'  => (string) (int) $order_id,
				'twtk_refund_id' => (string) $refund_id,
			)
		);
		if ( is_wp_error( $result ) ) {
			self::release_amount( $order_id, $amount );
			self::set_status( $refund_id, 'failed' );
			TWTK_Orders::add_event(
				$order_id,
				'refund_failed',
				sprintf(
					/* translators: 1: amount, 2: error message */
					__( 'Refund of %1$s failed: %2$s', 'planit-event-tickets' ),
					TWTK_Money::format( $amount, $order['currency'], true ),
					$result->get_error_message()
				),
				(int) $args['user_id']
			);
			return $result;
		}

		$wpdb->update(
			$refunds_table,
			array(
				'status'            => 'succeeded',
				'gateway_refund_id' => '' !== (string) $result['id'] ? (string) $result['id'] : null,
			),
			array( 'id' => $refund_id )
		);

		// 3. Local side effects.
		$voided = self::apply_to_order( $order_id, $ticket_ids, (bool) $args['release_capacity'], 'refunded' );
		self::sync_status( $order_id );
		TWTK_Orders::add_event(
			$order_id,
			'refund',
			sprintf(
				/* translators: 1: amount, 2: reason, 3: number of tickets voided */
				__( 'Refunded %1$s (%2$s). Tickets voided: %3$d.', 'planit-event-tickets' ),
				TWTK_Money::format( $amount, $order['currency'], true ),
				self::reason_text( (string) $args['reason_code'], (string) $args['note'] ),
				$voided
			),
			(int) $args['user_id']
		);

		$row = self::get( $refund_id );
		/**
		 * Fires after money has been refunded for an order.
		 *
		 * @param int                 $order_id Order ID.
		 * @param array<string,mixed> $row      Refund row.
		 */
		do_action( 'twtk_order_refunded', (int) $order_id, (array) $row );

		if ( $args['notify'] && 'yes' === TWTK_Settings::get( 'refund_email', 'yes' ) && class_exists( 'TWTK_Email', false ) ) {
			TWTK_Email::send_refund_notice( TWTK_Orders::get( $order_id ), (array) $row, $voided );
		}

		return array(
			'refund_id'    => $refund_id,
			'amount_minor' => $amount,
			'voided'       => $voided,
			'status'       => (string) TWTK_Orders::get( $order_id )['status'],
		);
	}

	/**
	 * Late payment that cannot be honoured: refund it in full, automatically (R-023).
	 *
	 * @param int $order_id Order ID (status expired or cancelled).
	 * @return string refunded | failed | skipped
	 */
	public static function refund_late_payment( $order_id ) {
		$order = TWTK_Orders::get( $order_id );
		if ( ! $order || ! in_array( $order['status'], array( 'expired', 'cancelled' ), true ) ) {
			return 'skipped';
		}
		$result = self::refund(
			$order_id,
			array(
				'source'      => 'late',
				'reason_code' => 'other',
				'note'        => __( 'Paid after the hold expired and the seats were gone', 'planit-event-tickets' ),
				'user_id'     => 0,
				'notify'      => false,
			)
		);
		if ( is_wp_error( $result ) ) {
			TWTK_Orders::add_event( $order_id, 'late_refund_failed', $result->get_error_message(), 0 );
			if ( class_exists( 'TWTK_Email', false ) ) {
				TWTK_Email::send_admin_alert(
					sprintf(
						/* translators: %d: order number */
						__( '[Tickets] ACTION NEEDED: late payment on order #%d could not be refunded', 'planit-event-tickets' ),
						(int) $order_id
					),
					array(
						__( 'A payment arrived after the hold expired and there was no capacity left. The automatic refund failed, so the buyer has paid for tickets that do not exist.', 'planit-event-tickets' ),
						$result->get_error_message(),
						__( 'Refund this payment in the payment provider dashboard.', 'planit-event-tickets' ),
					),
					(int) $order_id
				);
			}
			return 'failed';
		}
		if ( class_exists( 'TWTK_Email', false ) ) {
			$fresh = TWTK_Orders::get( $order_id );
			TWTK_Email::send_late_refund_notices( $fresh );
		}
		return 'refunded';
	}

	/**
	 * Void tickets without moving money (free orders, cash refunds, bad attendees).
	 *
	 * @param int    $order_id   Order ID.
	 * @param int[]  $ticket_ids Ticket IDs.
	 * @param bool   $release    Give the seats back.
	 * @param int    $user_id    Acting user.
	 * @param string $note       Optional reason for the timeline.
	 * @return int|WP_Error Tickets voided.
	 */
	public static function cancel_tickets( $order_id, array $ticket_ids, $release = true, $user_id = 0, $note = '' ) {
		$order = TWTK_Orders::get( $order_id );
		if ( ! $order || ! in_array( $order['status'], array( 'paid', 'partially_refunded', 'refunded' ), true ) ) {
			return new WP_Error( 'twtk_void_status', __( 'Only tickets of paid orders can be voided.', 'planit-event-tickets' ) );
		}
		$count = self::apply_to_order( $order_id, array_map( 'absint', $ticket_ids ), (bool) $release, 'void' );
		if ( $count > 0 ) {
			TWTK_Orders::add_event(
				$order_id,
				'tickets_voided',
				sprintf(
					/* translators: 1: number of tickets, 2: note */
					__( 'Voided %1$d ticket(s) without a refund. %2$s', 'planit-event-tickets' ),
					$count,
					$note
				),
				(int) $user_id
			);
		}
		return $count;
	}

	/**
	 * Admin picks the tickets for a refund that arrived from the Stripe dashboard (R-072).
	 *
	 * @param int   $refund_id  Refund row ID (must be unmapped).
	 * @param int[] $ticket_ids Tickets to void.
	 * @param bool  $release    Give the seats back.
	 * @param int   $user_id    Acting user.
	 * @return int|WP_Error Tickets voided.
	 */
	public static function map_to_tickets( $refund_id, array $ticket_ids, $release, $user_id ) {
		global $wpdb;
		$refund = self::get( $refund_id );
		if ( ! $refund || 'succeeded' !== $refund['status'] ) {
			return new WP_Error( 'twtk_refund_missing', __( 'Refund not found.', 'planit-event-tickets' ) );
		}
		$order_id = (int) $refund['order_id'];
		$valid    = array();
		foreach ( TWTK_Tickets::get_by_order( $order_id ) as $ticket ) {
			if ( 'valid' === $ticket['status'] ) {
				$valid[ (int) $ticket['id'] ] = true;
			}
		}
		$ids = array();
		foreach ( array_unique( array_map( 'absint', $ticket_ids ) ) as $id ) {
			if ( isset( $valid[ $id ] ) ) {
				$ids[] = $id;
			}
		}
		// Claim the task first so two admins cannot both apply it.
		$table = esc_sql( TWTK_DB::table( 'refunds' ) );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET mapped = 1, ticket_ids = %s, release_capacity = %d WHERE id = %d AND mapped = 0",
				implode( ',', $ids ),
				$release ? 1 : 0,
				(int) $refund_id
			)
		);
		if ( 1 !== (int) $wpdb->rows_affected ) {
			return new WP_Error( 'twtk_refund_claimed', __( 'This refund has already been assigned to tickets.', 'planit-event-tickets' ) );
		}
		$count = self::apply_to_order( $order_id, $ids, (bool) $release, 'refunded' );
		TWTK_Orders::add_event(
			$order_id,
			'refund_mapped',
			sprintf(
				/* translators: 1: amount, 2: tickets voided */
				__( 'Dashboard refund of %1$s assigned to tickets. Tickets voided: %2$d.', 'planit-event-tickets' ),
				TWTK_Money::format( (int) $refund['amount_minor'], $refund['currency'], true ),
				$count
			),
			(int) $user_id
		);
		return $count;
	}

	/**
	 * A refund made in the Stripe dashboard (charge.refunded) (R-072).
	 *
	 * Idempotent: it raises refunded_minor to Stripe's total once; replays and our own admin refunds
	 * (already reserved before the API call) change nothing.
	 *
	 * @param array<string,mixed> $charge Stripe charge object.
	 * @return string noop | refunded | partial_unmapped | no_order
	 */
	public static function reconcile_charge( array $charge ) {
		global $wpdb;
		$payment_id = isset( $charge['payment_intent'] ) && is_string( $charge['payment_intent'] ) ? $charge['payment_intent'] : '';
		$order      = TWTK_Orders::get_by_payment( $payment_id );
		if ( ! $order ) {
			return 'no_order';
		}
		$total_refunded = isset( $charge['amount_refunded'] ) ? (int) $charge['amount_refunded'] : 0;
		$orders_table   = esc_sql( TWTK_DB::table( 'orders' ) );
		$order_id       = (int) $order['id'];

		for ( $try = 0; $try < 3; $try++ ) {
			$order = TWTK_Orders::get( $order_id );
			if ( ! $order || ! in_array( $order['status'], array( 'paid', 'partially_refunded', 'disputed' ), true ) ) {
				return 'noop';
			}
			$delta = min( $total_refunded, (int) $order['total_minor'] ) - (int) $order['refunded_minor'];
			if ( $delta <= 0 ) {
				return 'noop';
			}
			$new = (int) $order['refunded_minor'] + $delta;
			// Optimistic lock: succeeds only if nobody changed refunded_minor since we read it.
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$orders_table} SET refunded_minor = %d, updated_gmt = %s WHERE id = %d AND refunded_minor = %d",
					$new,
					TWTK_DB::now_gmt(),
					$order_id,
					(int) $order['refunded_minor']
				)
			);
			if ( 1 === (int) $wpdb->rows_affected ) {
				break;
			}
			if ( 2 === $try ) {
				return 'noop';
			}
		}

		$full        = $new >= (int) $order['total_minor'];
		$refund_ref  = '';
		$charge_refs = isset( $charge['refunds']['data'] ) && is_array( $charge['refunds']['data'] ) ? $charge['refunds']['data'] : array();
		if ( 1 === count( $charge_refs ) && ! empty( $charge_refs[0]['id'] ) && is_string( $charge_refs[0]['id'] ) ) {
			$refund_ref = $charge_refs[0]['id'];
		}
		$wpdb->insert(
			TWTK_DB::table( 'refunds' ),
			array(
				'order_id'          => $order_id,
				'gateway'           => 'stripe',
				'gateway_refund_id' => '' !== $refund_ref ? $refund_ref : null,
				'amount_minor'      => $delta,
				'currency'          => TWTK_Money::normalize_currency( $order['currency'] ),
				'reason'            => __( 'Refunded in the Stripe dashboard', 'planit-event-tickets' ),
				'source'            => 'stripe',
				'status'            => 'succeeded',
				'ticket_ids'        => '',
				'mapped'            => $full ? 1 : 0,
				'release_capacity'  => 1,
				'created_by'        => 0,
				'created_gmt'       => TWTK_DB::now_gmt(),
			)
		);

		$voided = 0;
		if ( $full ) {
			$ids = array();
			foreach ( TWTK_Tickets::get_by_order( $order_id ) as $ticket ) {
				if ( 'valid' === $ticket['status'] ) {
					$ids[] = (int) $ticket['id'];
				}
			}
			$voided = self::apply_to_order( $order_id, $ids, true, 'refunded' );
		}
		if ( 'disputed' !== $order['status'] ) {
			self::sync_status( $order_id );
		}
		TWTK_Orders::add_event(
			$order_id,
			$full ? 'refund' : 'refund_unmapped',
			$full
				? sprintf(
					/* translators: %s: amount */
					__( 'Fully refunded in the Stripe dashboard (%s). All tickets voided.', 'planit-event-tickets' ),
					TWTK_Money::format( $delta, $order['currency'], true )
				)
				: sprintf(
					/* translators: %s: amount */
					__( 'Stripe dashboard refund of %s received. Choose which tickets it covers on this order.', 'planit-event-tickets' ),
					TWTK_Money::format( $delta, $order['currency'], true )
				),
			0
		);
		do_action(
			'twtk_order_refunded',
			$order_id,
			array(
				'amount_minor' => $delta,
				'source'       => 'stripe',
			)
		);
		if ( ! $full && class_exists( 'TWTK_Email', false ) ) {
			TWTK_Email::send_admin_alert(
				sprintf(
					/* translators: %d: order number */
					__( '[Tickets] Dashboard refund on order #%d needs tickets assigned', 'planit-event-tickets' ),
					$order_id
				),
				array(
					sprintf(
						/* translators: %s: amount */
						__( 'A partial refund of %s was made in Stripe. Open the order and choose which tickets it covers; until then those tickets still work.', 'planit-event-tickets' ),
						TWTK_Money::format( $delta, $order['currency'], true )
					),
				),
				$order_id
			);
		}
		return $full ? 'refunded' : 'partial_unmapped';
	}

	/**
	 * A refund made in the PayPal dashboard (PAYMENT.CAPTURE.REFUNDED) (R-072, R-039).
	 *
	 * PayPal sends one event per refund (not a running total like Stripe), so this adds that one amount.
	 * Refunds we sent ourselves are recognised and skipped: by the custom_id we attach, or by the refund
	 * ID already stored on our refund row. While one of our own refunds is still in flight the event is
	 * answered with a retry code, so PayPal redelivers it after our row is complete.
	 *
	 * @param array<string,mixed> $refund PayPal refund resource.
	 * @return string noop | own | refunded | partial_unmapped | no_order | ignored | inflight_retry
	 */
	public static function reconcile_paypal_refund( array $refund ) {
		global $wpdb;
		$refund_ref = isset( $refund['id'] ) && is_string( $refund['id'] ) ? $refund['id'] : '';
		if ( '' === $refund_ref ) {
			return 'ignored';
		}
		if ( 'COMPLETED' !== strtoupper( isset( $refund['status'] ) ? (string) $refund['status'] : '' ) ) {
			return 'noop';
		}
		$capture_id = '';
		if ( isset( $refund['links'] ) && is_array( $refund['links'] ) ) {
			foreach ( $refund['links'] as $link ) {
				if ( is_array( $link ) && isset( $link['rel'], $link['href'] ) && 'up' === $link['rel'] && preg_match( '#/payments/captures/([A-Za-z0-9_-]+)#', (string) $link['href'], $m ) ) {
					$capture_id = $m[1];
					break;
				}
			}
		}
		$custom = isset( $refund['custom_id'] ) ? (string) $refund['custom_id'] : '';
		$own_id = preg_match( '/^twtk-refund-(\d{1,12})$/', $custom, $m ) ? (int) $m[1] : 0;
		return self::reconcile_external_refund(
			'paypal',
			$refund_ref,
			$capture_id,
			isset( $refund['amount']['value'] ) ? (string) $refund['amount']['value'] : null,
			isset( $refund['amount']['currency_code'] ) ? (string) $refund['amount']['currency_code'] : '',
			$own_id
		);
	}

	/**
	 * A refund made outside this plugin, in a payment provider's dashboard (PayPal, Square), applied to its order.
	 *
	 * The logic is the one the PayPal handler always had; it now takes plain values so Square can share it.
	 *
	 * @param string          $gateway       paypal | square.
	 * @param string          $refund_ref    The provider's refund ID.
	 * @param string          $payment_id    The provider's payment ID (an order's gateway_payment_id).
	 * @param string|int|null $amount        Refund amount: a decimal string (PayPal) or an integer in minor units (Square).
	 * @param string          $currency_code Currency code reported by the provider.
	 * @param int             $own_row_id    Our refund row ID when the provider echoed it back (0 when unknown).
	 * @return string noop | own | refunded | partial_unmapped | no_order | inflight_retry
	 */
	public static function reconcile_external_refund( $gateway, $refund_ref, $payment_id, $amount, $currency_code, $own_row_id ) {
		global $wpdb;
		$label = 'square' === $gateway ? 'Square' : 'PayPal';
		$order = TWTK_Orders::get_by_payment( $payment_id );
		if ( ! $order ) {
			return 'no_order';
		}
		$order_id      = (int) $order['id'];
		$refunds_table = esc_sql( TWTK_DB::table( 'refunds' ) );

		// A refund we sent: the provider echoed the ID of our refund row.
		if ( $own_row_id > 0 ) {
			$row = self::get( (int) $own_row_id );
			if ( $row && (int) $row['order_id'] === $order_id ) {
				if ( empty( $row['gateway_refund_id'] ) ) {
					$wpdb->update( $refunds_table, array( 'gateway_refund_id' => $refund_ref ), array( 'id' => (int) $row['id'] ) );
				}
				return 'own';
			}
		}
		// Already recorded (our own, or this event arriving twice).
		$known = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$refunds_table} WHERE gateway = %s AND gateway_refund_id = %s LIMIT 1", $gateway, $refund_ref ) );
		if ( $known ) {
			return 'noop';
		}
		// One of our own refunds is being sent right now and has not stored PayPal's ID yet.
		$inflight = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$refunds_table} WHERE order_id = %d AND status = 'pending' AND created_gmt >= %s",
				$order_id,
				TWTK_DB::now_gmt( time() - ( 10 * MINUTE_IN_SECONDS ) )
			)
		);
		if ( $inflight > 0 ) {
			return 'inflight_retry';
		}

		$order_currency = TWTK_Money::normalize_currency( $order['currency'] );
		$currency       = '' !== (string) $currency_code ? TWTK_Money::normalize_currency( (string) $currency_code ) : '';
		if ( null !== $amount && ! is_int( $amount ) ) {
			$amount = TWTK_Money::to_minor( (string) $amount, $order_currency );
		}
		if ( null === $amount || $amount <= 0 || $currency !== $order_currency ) {
			return 'noop';
		}

		$orders_table = esc_sql( TWTK_DB::table( 'orders' ) );
		$delta        = 0;
		$new          = 0;
		for ( $try = 0; $try < 3; $try++ ) {
			$order = TWTK_Orders::get( $order_id );
			if ( ! $order || ! in_array( $order['status'], array( 'paid', 'partially_refunded', 'disputed' ), true ) ) {
				return 'noop';
			}
			$delta = min( $amount, (int) $order['total_minor'] - (int) $order['refunded_minor'] );
			if ( $delta <= 0 ) {
				return 'noop';
			}
			$new = (int) $order['refunded_minor'] + $delta;
			// Optimistic lock: succeeds only if nobody changed refunded_minor since we read it.
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$orders_table} SET refunded_minor = %d, updated_gmt = %s WHERE id = %d AND refunded_minor = %d",
					$new,
					TWTK_DB::now_gmt(),
					$order_id,
					(int) $order['refunded_minor']
				)
			);
			if ( 1 === (int) $wpdb->rows_affected ) {
				break;
			}
			if ( 2 === $try ) {
				return 'noop';
			}
		}

		$full = $new >= (int) $order['total_minor'];
		$wpdb->insert(
			$refunds_table,
			array(
				'order_id'          => $order_id,
				'gateway'           => $gateway,
				'gateway_refund_id' => $refund_ref,
				'amount_minor'      => $delta,
				'currency'          => $order_currency,
				/* translators: %s: payment provider name (PayPal, Square) */
				'reason'            => sprintf( __( 'Refunded in %s', 'planit-event-tickets' ), $label ),
				'source'            => $gateway,
				'status'            => 'succeeded',
				'ticket_ids'        => '',
				'mapped'            => $full ? 1 : 0,
				'release_capacity'  => 1,
				'created_by'        => 0,
				'created_gmt'       => TWTK_DB::now_gmt(),
			)
		);

		if ( $full ) {
			$ids = array();
			foreach ( TWTK_Tickets::get_by_order( $order_id ) as $ticket ) {
				if ( 'valid' === $ticket['status'] ) {
					$ids[] = (int) $ticket['id'];
				}
			}
			self::apply_to_order( $order_id, $ids, true, 'refunded' );
		}
		if ( 'disputed' !== $order['status'] ) {
			self::sync_status( $order_id );
		}
		TWTK_Orders::add_event(
			$order_id,
			$full ? 'refund' : 'refund_unmapped',
			$full
				? sprintf(
					/* translators: 1: payment provider name, 2: amount */
					__( 'Fully refunded in %1$s (%2$s). All tickets voided.', 'planit-event-tickets' ),
					$label,
					TWTK_Money::format( $delta, $order['currency'], true )
				)
				: sprintf(
					/* translators: 1: payment provider name, 2: amount */
					__( '%1$s refund of %2$s received. Choose which tickets it covers on this order.', 'planit-event-tickets' ),
					$label,
					TWTK_Money::format( $delta, $order['currency'], true )
				),
			0
		);
		/** This action is documented in includes/class-twtk-refunds.php. */
		do_action(
			'twtk_order_refunded',
			$order_id,
			array(
				'amount_minor' => $delta,
				'source'       => $gateway,
			)
		);
		if ( ! $full && class_exists( 'TWTK_Email', false ) ) {
			TWTK_Email::send_admin_alert(
				sprintf(
					/* translators: 1: payment provider name, 2: order number */
					__( '[Tickets] %1$s refund on order #%2$d needs tickets assigned', 'planit-event-tickets' ),
					$label,
					$order_id
				),
				array(
					sprintf(
						/* translators: 1: amount, 2: payment provider name */
						__( 'A partial refund of %1$s was made in %2$s. Open the order and choose which tickets it covers; until then those tickets still work.', 'planit-event-tickets' ),
						TWTK_Money::format( $delta, $order['currency'], true ),
						$label
					),
				),
				$order_id
			);
		}
		return $full ? 'refunded' : 'partial_unmapped';
	}

	/**
	 * Chargeback opened (R-073): void the tickets and flag the order.
	 *
	 * @param array<string,mixed> $dispute Stripe dispute object.
	 * @return string disputed | noop | no_order | refunded_order
	 */
	public static function dispute_created( array $dispute ) {
		$payment_id = isset( $dispute['payment_intent'] ) && is_string( $dispute['payment_intent'] ) ? $dispute['payment_intent'] : '';
		$order      = TWTK_Orders::get_by_payment( $payment_id );
		if ( ! $order ) {
			return 'no_order';
		}
		$order_id = (int) $order['id'];
		if ( 'refunded' === $order['status'] ) {
			TWTK_Orders::add_event( $order_id, 'dispute_on_refunded', __( 'A dispute was opened on an order that was already fully refunded. Respond in the payment provider dashboard.', 'planit-event-tickets' ), 0 );
			return 'refunded_order';
		}
		if ( ! TWTK_Orders::transition( $order_id, array( 'paid', 'partially_refunded' ), 'disputed' ) ) {
			return 'noop';
		}
		$count = self::set_ticket_status( $order_id, 'valid', 'disputed', false );
		TWTK_Orders::add_event(
			$order_id,
			'dispute',
			sprintf(
				/* translators: %d: number of tickets */
				__( 'Dispute opened. %d ticket(s) disabled until it is resolved.', 'planit-event-tickets' ),
				$count
			),
			0
		);
		/**
		 * Fires when a payment dispute is opened for an order.
		 *
		 * @param int $order_id Order ID.
		 */
		do_action( 'twtk_order_disputed', $order_id );
		if ( class_exists( 'TWTK_Email', false ) ) {
			TWTK_Email::send_admin_alert(
				sprintf(
					/* translators: %d: order number */
					__( '[Tickets] ACTION NEEDED: dispute on order #%d', 'planit-event-tickets' ),
					$order_id
				),
				array(
					__( 'The buyer disputed this payment with their bank. Its tickets have been disabled.', 'planit-event-tickets' ),
					__( 'Respond with evidence in the payment provider dashboard before the deadline.', 'planit-event-tickets' ),
				),
				$order_id
			);
		}
		return 'disputed';
	}

	/**
	 * Chargeback closed (R-073). Won (or an inquiry closed) restores the tickets; lost releases the seats.
	 *
	 * @param array<string,mixed> $dispute Stripe dispute object.
	 * @return string restored | lost | noop | no_order
	 */
	public static function dispute_closed( array $dispute ) {
		$payment_id = isset( $dispute['payment_intent'] ) && is_string( $dispute['payment_intent'] ) ? $dispute['payment_intent'] : '';
		$order      = TWTK_Orders::get_by_payment( $payment_id );
		if ( ! $order ) {
			return 'no_order';
		}
		$order_id = (int) $order['id'];
		if ( 'disputed' !== $order['status'] ) {
			return 'noop';
		}
		$outcome = isset( $dispute['status'] ) ? (string) $dispute['status'] : '';
		if ( in_array( $outcome, array( 'won', 'warning_closed' ), true ) ) {
			$back = (int) $order['refunded_minor'] > 0 ? 'partially_refunded' : 'paid';
			if ( ! TWTK_Orders::transition( $order_id, 'disputed', $back ) ) {
				return 'noop';
			}
			$count = self::set_ticket_status( $order_id, 'disputed', 'valid', false );
			TWTK_Orders::add_event(
				$order_id,
				'dispute_won',
				sprintf(
					/* translators: %d: number of tickets */
					__( 'Dispute closed in your favour. %d ticket(s) restored.', 'planit-event-tickets' ),
					$count
				),
				0
			);
			do_action( 'twtk_order_dispute_won', $order_id );
			if ( class_exists( 'TWTK_Email', false ) ) {
				TWTK_Email::send_admin_alert(
					sprintf(
						/* translators: %d: order number */
						__( '[Tickets] Dispute won on order #%d', 'planit-event-tickets' ),
						$order_id
					),
					array( __( 'The tickets are valid again.', 'planit-event-tickets' ) ),
					$order_id
				);
			}
			return 'restored';
		}
		if ( 'lost' === $outcome ) {
			$count = self::set_ticket_status( $order_id, 'disputed', 'void', true );
			TWTK_Orders::add_event(
				$order_id,
				'dispute_lost',
				sprintf(
					/* translators: %d: number of tickets */
					__( 'Dispute lost. %d ticket(s) cancelled and their seats released.', 'planit-event-tickets' ),
					$count
				),
				0
			);
			do_action( 'twtk_order_dispute_lost', $order_id );
			if ( class_exists( 'TWTK_Email', false ) ) {
				TWTK_Email::send_admin_alert(
					sprintf(
						/* translators: %d: order number */
						__( '[Tickets] Dispute lost on order #%d', 'planit-event-tickets' ),
						$order_id
					),
					array( __( 'The funds were returned to the buyer. The tickets stay cancelled.', 'planit-event-tickets' ) ),
					$order_id
				);
			}
			return 'lost';
		}
		return 'noop';
	}

	/**
	 * Human text for the reason on our own row.
	 *
	 * @param string $code Reason code.
	 * @param string $note Free text.
	 * @return string
	 */
	private static function reason_text( $code, $note ) {
		$reasons = self::reasons();
		$label   = isset( $reasons[ $code ] ) ? $reasons[ $code ] : $reasons['other'];
		$note    = trim( wp_strip_all_tags( $note ) );
		return '' !== $note ? $label . ': ' . $note : $label;
	}

	/**
	 * Add to refunded_minor only if it still fits and the order is in an allowed status.
	 *
	 * @param int      $order_id Order ID.
	 * @param int      $amount   Minor units.
	 * @param string[] $statuses Allowed statuses.
	 * @return bool
	 */
	private static function reserve_amount( $order_id, $amount, array $statuses ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'orders' ) );
		$ph    = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$args  = array_merge( array( (int) $amount, TWTK_DB::now_gmt(), (int) $order_id, (int) $amount ), $statuses );
		$sql   = "UPDATE {$table} SET refunded_minor = refunded_minor + %d, updated_gmt = %s WHERE id = %d AND refunded_minor + %d <= total_minor AND status IN ({$ph})";
		$wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholder list built from a fixed set; every value bound.
		return 1 === (int) $wpdb->rows_affected;
	}

	/**
	 * Undo reserve_amount() after a gateway failure.
	 *
	 * @param int $order_id Order ID.
	 * @param int $amount   Minor units.
	 * @return void
	 */
	private static function release_amount( $order_id, $amount ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'orders' ) );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET refunded_minor = GREATEST( refunded_minor - %d, 0 ) WHERE id = %d",
				(int) $amount,
				(int) $order_id
			)
		);
	}

	/**
	 * Set a refund row's status.
	 *
	 * @param int    $refund_id Refund ID.
	 * @param string $status    New status.
	 * @return void
	 */
	private static function set_status( $refund_id, $status ) {
		global $wpdb;
		$wpdb->update( TWTK_DB::table( 'refunds' ), array( 'status' => $status ), array( 'id' => (int) $refund_id ) );
	}

	/**
	 * Move the order to partially_refunded or refunded from its fresh refunded_minor.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	private static function sync_status( $order_id ) {
		$order = TWTK_Orders::get( $order_id );
		if ( ! $order || (int) $order['refunded_minor'] <= 0 ) {
			return;
		}
		$target = (int) $order['refunded_minor'] >= (int) $order['total_minor'] ? 'refunded' : 'partially_refunded';
		if ( $order['status'] === $target ) {
			return;
		}
		TWTK_Orders::transition( $order_id, array( 'paid', 'partially_refunded', 'expired', 'cancelled' ), $target );
	}

	/**
	 * Void tickets one by one; only the call that changes a ticket releases its seat.
	 *
	 * @param int    $order_id Order ID.
	 * @param int[]  $ids      Ticket IDs.
	 * @param bool   $release  Give the seats back.
	 * @param string $to       Target status (refunded | void).
	 * @return int Tickets changed.
	 */
	private static function apply_to_order( $order_id, array $ids, $release, $to ) {
		global $wpdb;
		$table   = esc_sql( TWTK_DB::table( 'tickets' ) );
		$changed = 0;
		foreach ( $ids as $id ) {
			$ticket = TWTK_Tickets::get( (int) $id );
			if ( ! $ticket || (int) $ticket['order_id'] !== (int) $order_id ) {
				continue;
			}
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET status = %s, voided_gmt = %s WHERE id = %d AND order_id = %d AND status IN ('valid','disputed')",
					$to,
					TWTK_DB::now_gmt(),
					(int) $id,
					(int) $order_id
				)
			);
			if ( 1 !== (int) $wpdb->rows_affected ) {
				continue;
			}
			++$changed;
			if ( $release ) {
				TWTK_Capacity::unsell( (int) $ticket['ticket_type_id'], 1 );
			}
			/**
			 * Fires when a ticket is voided (refund, cancellation or lost dispute).
			 *
			 * @param int    $ticket_id Ticket ID.
			 * @param int    $order_id  Order ID.
			 * @param string $status    New ticket status.
			 */
			do_action( 'twtk_ticket_voided', (int) $id, (int) $order_id, $to );
		}
		return $changed;
	}

	/**
	 * Move every ticket of an order from one status to another (disputes).
	 *
	 * @param int    $order_id Order ID.
	 * @param string $from     Current ticket status.
	 * @param string $to       New ticket status.
	 * @param bool   $release  Release seats for each changed ticket.
	 * @return int Tickets changed.
	 */
	private static function set_ticket_status( $order_id, $from, $to, $release ) {
		$ids = array();
		foreach ( TWTK_Tickets::get_by_order( $order_id ) as $ticket ) {
			if ( $from === $ticket['status'] ) {
				$ids[] = (int) $ticket['id'];
			}
		}
		if ( 'valid' === $to ) {
			global $wpdb;
			$table = esc_sql( TWTK_DB::table( 'tickets' ) );
			$count = 0;
			foreach ( $ids as $id ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'valid', voided_gmt = NULL WHERE id = %d AND status = %s", $id, $from ) );
				$count += (int) $wpdb->rows_affected;
			}
			return $count;
		}
		if ( 'disputed' === $to ) {
			global $wpdb;
			$table = esc_sql( TWTK_DB::table( 'tickets' ) );
			$count = 0;
			foreach ( $ids as $id ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'disputed' WHERE id = %d AND status = %s", $id, $from ) );
				$count += (int) $wpdb->rows_affected;
			}
			return $count;
		}
		return self::apply_to_order( $order_id, $ids, $release, $to );
	}

	/**
	 * Call the gateway. Tests and other gateways short-circuit through the filter.
	 *
	 * @param array<string,mixed>  $order    Order row.
	 * @param int                  $amount   Minor units.
	 * @param string               $reason   Reason code.
	 * @param string               $key      Idempotency key.
	 * @param array<string,string> $metadata Metadata.
	 * @return array{id:string}|WP_Error
	 */
	private static function gateway_refund( array $order, $amount, $reason, $key, array $metadata ) {
		/**
		 * Short-circuit the refund call (tests, other gateways).
		 *
		 * @param array<string,string>|WP_Error|null $result Null to continue to Stripe.
		 * @param array<string,mixed>                $order  Order row.
		 * @param int                                $amount Minor units.
		 * @param string                             $key    Idempotency key.
		 */
		$pre = apply_filters( 'twtk_pre_gateway_refund', null, $order, $amount, $key );
		if ( null !== $pre ) {
			return $pre;
		}
		if ( 'paypal' === $order['gateway'] ) {
			return TWTK_Gateway_PayPal::create_refund(
				(string) $order['gateway_payment_id'],
				$amount,
				(string) $order['currency'],
				$key,
				isset( $metadata['twtk_refund_id'] ) ? (int) $metadata['twtk_refund_id'] : 0
			);
		}
		if ( 'square' === $order['gateway'] ) {
			return TWTK_Gateway_Square::create_refund(
				(string) $order['gateway_payment_id'],
				$amount,
				(string) $order['currency'],
				$key,
				isset( $metadata['twtk_refund_id'] ) ? (int) $metadata['twtk_refund_id'] : 0
			);
		}
		if ( 'stripe' !== $order['gateway'] ) {
			return new WP_Error( 'twtk_refund_gateway', __( 'This payment method cannot be refunded from here. Refund it with the payment provider.', 'planit-event-tickets' ) );
		}
		return TWTK_Gateway_Stripe::create_refund( (string) $order['gateway_payment_id'], $amount, $reason, $key, $metadata );
	}
}
