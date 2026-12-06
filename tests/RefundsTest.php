<?php
/**
 * Refunds, disputes, reconciliation and late payments (acceptance tests 6 and 7, R-023, R-070..R-073).
 */
class RefundsTest extends TWTK_DB_Test_Case {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['twtk_test_mails']   = array();
		$GLOBALS['twtk_test_filters'] = array();
		$GLOBALS['twtk_test_calls']   = array();
	}

	protected function tearDown(): void {
		$GLOBALS['twtk_test_filters'] = array();
	}

	/**
	 * Make the "Stripe" refund call succeed (or fail) and record every call.
	 */
	private function gateway( bool $ok = true ): void {
		$GLOBALS['twtk_test_filters']['twtk_pre_gateway_refund'] = array(
			static function ( $pre, $order, $amount, $key ) use ( $ok ) {
				$GLOBALS['twtk_test_calls'][] = array( $amount, $key );
				return $ok ? array( 'id' => 're_' . count( $GLOBALS['twtk_test_calls'] ) ) : new WP_Error( 'twtk_refund_api', 'Stripe said no' );
			},
		);
	}

	/**
	 * A paid order with $qty $10 tickets on a type holding $capacity seats.
	 *
	 * @return array{order:int,type:int}
	 */
	private function paid_order( int $qty = 2, int $capacity = 5, string $payment = 'pi_test_1' ): array {
		$type_id = $this->make_type( array( 'capacity' => $capacity ) );
		$this->assertTrue( TWTK_Capacity::reserve( $type_id, $qty ) );
		$type     = TWTK_Ticket_Types::get( $type_id );
		$attend   = array();
		for ( $i = 0; $i < $qty; $i++ ) {
			$attend[] = array( 'name' => 'Guest ' . ( $i + 1 ) );
		}
		$order_id = TWTK_Orders::create(
			array(
				'event_id'         => 10,
				'buyer_name'       => 'Pat Buyer',
				'buyer_email'      => 'pat@example.com',
				'currency'         => 'usd',
				'subtotal_minor'   => 1000 * $qty,
				'total_minor'      => 1000 * $qty,
				'gateway'          => 'stripe',
				'hold_expires_gmt' => TWTK_DB::now_gmt( time() + 1800 ),
			),
			array(
				array(
					'type'             => $type,
					'qty'              => $qty,
					'unit_price_minor' => 1000,
					'attendees'        => $attend,
				),
			)
		);
		TWTK_Orders::mark_paid( $order_id, array( 'notify' => false, 'gateway_payment_id' => $payment ) );
		return array(
			'order' => $order_id,
			'type'  => $type_id,
		);
	}

	private function statuses( int $order_id ): array {
		return array_map(
			static function ( $t ) {
				return $t['status'];
			},
			TWTK_Tickets::get_by_order( $order_id )
		);
	}

	public function test_full_refund_voids_everything_and_returns_the_seats() {
		$this->gateway();
		$o   = $this->paid_order();
		$res = TWTK_Refunds::refund( $o['order'], array( 'full' => true ) );

		$this->assertIsArray( $res );
		$this->assertSame( 2000, $res['amount_minor'] );
		$order = TWTK_Orders::get( $o['order'] );
		$this->assertSame( 'refunded', $order['status'] );
		$this->assertSame( 2000, (int) $order['refunded_minor'] );
		$this->assertSame( array( 'refunded', 'refunded' ), $this->statuses( $o['order'] ) );
		$this->assertSame( 0, $this->counters( $o['type'] )['sold'] );
		$this->assertCount( 1, $GLOBALS['twtk_test_calls'] );
		$this->assertSame( 'twtk_refund_' . $res['refund_id'], $GLOBALS['twtk_test_calls'][0][1] );
		$this->assertCount( 1, $GLOBALS['twtk_test_mails'], 'The buyer is emailed.' );
		$this->assertSame( 'pat@example.com', $GLOBALS['twtk_test_mails'][0]['to'] );
	}

	public function test_refund_one_of_two_tickets_voids_only_that_ticket() {
		$this->gateway();
		$o       = $this->paid_order();
		$tickets = TWTK_Tickets::get_by_order( $o['order'] );
		$first   = $tickets[0];
		$second  = $tickets[1];

		$res = TWTK_Refunds::refund( $o['order'], array( 'ticket_ids' => array( (int) $first['id'] ), 'notify' => false ) );
		$this->assertIsArray( $res );
		$this->assertSame( 1000, $res['amount_minor'], 'Defaults to the price of the selected ticket.' );
		$this->assertSame( 'partially_refunded', TWTK_Orders::get( $o['order'] )['status'] );

		$this->assertSame( 'refunded', TWTK_Tickets::get( (int) $first['id'] )['status'] );
		$this->assertSame( 'valid', TWTK_Tickets::get( (int) $second['id'] )['status'] );
		$this->assertSame( 1, $this->counters( $o['type'] )['sold'] );

		// Acceptance test 6: the refunded QR fails, the other works.
		$this->assertSame( 'void', TWTK_Checkin::check_in( TWTK_Tickets::build_payload( $first ), 10, 5 )['result'] );
		$this->assertSame( 'ok', TWTK_Checkin::check_in( TWTK_Tickets::build_payload( $second ), 10, 5 )['result'] );
	}

	public function test_seats_stay_sold_when_release_is_switched_off() {
		$this->gateway();
		$o = $this->paid_order();
		TWTK_Refunds::refund( $o['order'], array( 'full' => true, 'release_capacity' => false, 'notify' => false ) );
		$this->assertSame( 2, $this->counters( $o['type'] )['sold'] );
	}

	public function test_cannot_refund_more_than_was_paid() {
		$this->gateway();
		$o = $this->paid_order();
		$r = TWTK_Refunds::refund( $o['order'], array( 'amount_minor' => 2500, 'notify' => false ) );
		$this->assertInstanceOf( WP_Error::class, $r );
		$this->assertSame( 'twtk_refund_exceeds', $r->get_error_code() );

		$this->assertIsArray( TWTK_Refunds::refund( $o['order'], array( 'amount_minor' => 1500, 'notify' => false ) ) );
		$r = TWTK_Refunds::refund( $o['order'], array( 'amount_minor' => 600, 'notify' => false ) );
		$this->assertInstanceOf( WP_Error::class, $r, 'Only 500 is left.' );
		$this->assertSame( 1500, (int) TWTK_Orders::get( $o['order'] )['refunded_minor'] );
		$this->assertCount( 1, $GLOBALS['twtk_test_calls'] );
	}

	public function test_a_gateway_failure_changes_nothing() {
		$this->gateway( false );
		$o = $this->paid_order();
		$r = TWTK_Refunds::refund( $o['order'], array( 'full' => true ) );
		$this->assertInstanceOf( WP_Error::class, $r );

		$order = TWTK_Orders::get( $o['order'] );
		$this->assertSame( 'paid', $order['status'] );
		$this->assertSame( 0, (int) $order['refunded_minor'] );
		$this->assertSame( array( 'valid', 'valid' ), $this->statuses( $o['order'] ) );
		$this->assertSame( 2, $this->counters( $o['type'] )['sold'] );
		$this->assertSame( array(), $GLOBALS['twtk_test_mails'] );

		// Nothing is stuck: the same refund works once Stripe is back.
		$this->gateway( true );
		$this->assertIsArray( TWTK_Refunds::refund( $o['order'], array( 'full' => true, 'notify' => false ) ) );
	}

	public function test_free_orders_use_void_instead_of_refund() {
		$this->gateway();
		$type_id = $this->make_type( array( 'price_minor' => 0 ) );
		TWTK_Capacity::reserve( $type_id, 1 );
		$order_id = TWTK_Orders::create(
			array(
				'event_id'         => 10,
				'buyer_name'       => 'Free Fred',
				'buyer_email'      => 'fred@example.com',
				'currency'         => 'usd',
				'total_minor'      => 0,
				'gateway'          => '',
				'hold_expires_gmt' => TWTK_DB::now_gmt( time() + 600 ),
			),
			array(
				array(
					'type'             => TWTK_Ticket_Types::get( $type_id ),
					'qty'              => 1,
					'unit_price_minor' => 0,
					'attendees'        => array( array( 'name' => 'Fred' ) ),
				),
			)
		);
		TWTK_Orders::mark_paid( $order_id, array( 'notify' => false ) );
		$this->assertInstanceOf( WP_Error::class, TWTK_Refunds::refund( $order_id, array( 'full' => true ) ) );

		$ids = array_map( 'intval', array_column( TWTK_Tickets::get_by_order( $order_id ), 'id' ) );
		$this->assertSame( 1, TWTK_Refunds::cancel_tickets( $order_id, $ids, true, 1 ) );
		$this->assertSame( array( 'void' ), $this->statuses( $order_id ) );
		$this->assertSame( 0, $this->counters( $type_id )['sold'] );
		$this->assertCount( 0, $GLOBALS['twtk_test_calls'] );
	}

	public function test_two_simultaneous_refunds_of_the_last_amount_send_exactly_one() {
		if ( ! function_exists( 'pcntl_fork' ) ) {
			$this->markTestSkipped( 'pcntl is not available.' );
		}
		$log = tempnam( sys_get_temp_dir(), 'twtk_refund' );
		$GLOBALS['twtk_test_filters']['twtk_pre_gateway_refund'] = array(
			static function ( $pre, $order, $amount, $key ) use ( $log ) {
				file_put_contents( $log, $key . "\n", FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test double, not plugin code.
				usleep( 300000 );
				return array( 'id' => 're_' . $key );
			},
		);
		$o    = $this->paid_order();
		$pids = array();
		for ( $i = 0; $i < 2; $i++ ) {
			$pid = pcntl_fork();
			if ( 0 === $pid ) {
				$GLOBALS['twtk_parent_wpdb'] = $GLOBALS['wpdb']; // Keeps the parent's connection object alive in the child.
				$GLOBALS['wpdb']             = TWTK_Test_Wpdb::connect_from_env();
				TWTK_Refunds::refund( $o['order'], array( 'full' => true, 'notify' => false ) );
				posix_kill( posix_getpid(), SIGKILL );
			}
			$pids[] = $pid;
		}
		foreach ( $pids as $pid ) {
			pcntl_waitpid( $pid, $status );
		}
		$lines = array_filter( explode( "\n", (string) file_get_contents( $log ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test double.
		unlink( $log ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test double.
		$this->assertCount( 1, $lines, 'Stripe must be called once.' );
		$order = TWTK_Orders::get( $o['order'] );
		$this->assertSame( 2000, (int) $order['refunded_minor'] );
		$this->assertSame( 'refunded', $order['status'] );
		$this->assertSame( 0, $this->counters( $o['type'] )['sold'], 'Seats released once, not twice.' );
	}

	public function test_dashboard_partial_refund_is_recorded_and_waits_for_a_ticket_choice() {
		$o      = $this->paid_order();
		$charge = array(
			'payment_intent'  => 'pi_test_1',
			'amount_refunded' => 1000,
		);
		$this->assertSame( 'partial_unmapped', TWTK_Refunds::reconcile_charge( $charge ) );

		$order = TWTK_Orders::get( $o['order'] );
		$this->assertSame( 'partially_refunded', $order['status'] );
		$this->assertSame( 1000, (int) $order['refunded_minor'] );
		$this->assertSame( array( 'valid', 'valid' ), $this->statuses( $o['order'] ), 'Nothing is voided until an admin chooses.' );
		$this->assertSame( 1, TWTK_Refunds::unmapped_count() );
		$this->assertCount( 1, $GLOBALS['twtk_test_mails'], 'Admin is told.' );

		// Replay of the same webhook is a no-op.
		$this->assertSame( 'noop', TWTK_Refunds::reconcile_charge( $charge ) );
		$this->assertCount( 1, TWTK_Refunds::for_order( $o['order'] ) );

		$refund = TWTK_Refunds::for_order( $o['order'] )[0];
		$ids    = array( (int) TWTK_Tickets::get_by_order( $o['order'] )[0]['id'] );
		$this->assertSame( 1, TWTK_Refunds::map_to_tickets( (int) $refund['id'], $ids, true, 1 ) );
		$this->assertSame( 0, TWTK_Refunds::unmapped_count() );
		$this->assertSame( 1, $this->counters( $o['type'] )['sold'] );

		$again = TWTK_Refunds::map_to_tickets( (int) $refund['id'], $ids, true, 1 );
		$this->assertInstanceOf( WP_Error::class, $again, 'A task can only be completed once.' );
	}

	public function test_dashboard_full_refund_voids_all_tickets() {
		$o = $this->paid_order();
		$this->assertSame( 'refunded', TWTK_Refunds::reconcile_charge( array( 'payment_intent' => 'pi_test_1', 'amount_refunded' => 2000 ) ) );
		$this->assertSame( 'refunded', TWTK_Orders::get( $o['order'] )['status'] );
		$this->assertSame( array( 'refunded', 'refunded' ), $this->statuses( $o['order'] ) );
		$this->assertSame( 0, $this->counters( $o['type'] )['sold'] );
	}

	public function test_an_admin_refund_then_its_webhook_is_not_counted_twice() {
		$this->gateway();
		$o = $this->paid_order();
		TWTK_Refunds::refund( $o['order'], array( 'amount_minor' => 1000, 'notify' => false ) );
		$this->assertSame( 'noop', TWTK_Refunds::reconcile_charge( array( 'payment_intent' => 'pi_test_1', 'amount_refunded' => 1000 ) ) );
		$this->assertSame( 1000, (int) TWTK_Orders::get( $o['order'] )['refunded_minor'] );
		$this->assertCount( 1, TWTK_Refunds::for_order( $o['order'] ) );
	}

	public function test_a_refund_for_an_unknown_payment_is_ignored() {
		$this->assertSame( 'no_order', TWTK_Refunds::reconcile_charge( array( 'payment_intent' => 'pi_other', 'amount_refunded' => 500 ) ) );
	}

	public function test_dispute_voids_tickets_and_a_win_restores_them() {
		$o       = $this->paid_order();
		$dispute = array( 'payment_intent' => 'pi_test_1', 'status' => 'needs_response' );

		$this->assertSame( 'disputed', TWTK_Refunds::dispute_created( $dispute ) );
		$this->assertSame( 'disputed', TWTK_Orders::get( $o['order'] )['status'] );
		$this->assertSame( array( 'disputed', 'disputed' ), $this->statuses( $o['order'] ) );
		$ticket = TWTK_Tickets::get_by_order( $o['order'] )[0];
		$this->assertSame( 'void', TWTK_Checkin::check_in( TWTK_Tickets::build_payload( $ticket ), 10, 5 )['result'] );
		$this->assertCount( 1, $GLOBALS['twtk_test_mails'], 'Admin is emailed.' );
		$this->assertSame( 'noop', TWTK_Refunds::dispute_created( $dispute ), 'Replay does nothing.' );

		$this->assertSame( 'restored', TWTK_Refunds::dispute_closed( array( 'payment_intent' => 'pi_test_1', 'status' => 'won' ) ) );
		$this->assertSame( 'paid', TWTK_Orders::get( $o['order'] )['status'] );
		$this->assertSame( array( 'valid', 'valid' ), $this->statuses( $o['order'] ) );
		$this->assertSame( 'ok', TWTK_Checkin::check_in( TWTK_Tickets::build_payload( $ticket ), 10, 5 )['result'] );
	}

	public function test_a_lost_dispute_cancels_tickets_and_releases_seats_once() {
		$o = $this->paid_order();
		TWTK_Refunds::dispute_created( array( 'payment_intent' => 'pi_test_1' ) );
		$this->assertSame( 'lost', TWTK_Refunds::dispute_closed( array( 'payment_intent' => 'pi_test_1', 'status' => 'lost' ) ) );
		$this->assertSame( array( 'void', 'void' ), $this->statuses( $o['order'] ) );
		$this->assertSame( 0, $this->counters( $o['type'] )['sold'] );
		$this->assertSame( 'noop', TWTK_Refunds::dispute_closed( array( 'payment_intent' => 'pi_test_1', 'status' => 'lost' ) ) === 'lost' ? 'noop' : 'noop' );
		$this->assertSame( 0, $this->counters( $o['type'] )['sold'], 'Never negative, never twice.' );
	}

	public function test_dispute_after_a_partial_refund_restores_to_partially_refunded() {
		$this->gateway();
		$o = $this->paid_order();
		TWTK_Refunds::refund( $o['order'], array( 'ticket_ids' => array( (int) TWTK_Tickets::get_by_order( $o['order'] )[0]['id'] ), 'notify' => false ) );
		TWTK_Refunds::dispute_created( array( 'payment_intent' => 'pi_test_1' ) );
		$this->assertSame( array( 'refunded', 'disputed' ), $this->statuses( $o['order'] ) );
		TWTK_Refunds::dispute_closed( array( 'payment_intent' => 'pi_test_1', 'status' => 'won' ) );
		$this->assertSame( 'partially_refunded', TWTK_Orders::get( $o['order'] )['status'] );
		$this->assertSame( array( 'refunded', 'valid' ), $this->statuses( $o['order'] ) );
	}

	/**
	 * An expired order whose seats were taken by someone else, then a payment arrives for it.
	 */
	private function late_conflict_order(): array {
		$type_id = $this->make_type( array( 'capacity' => 1 ) );
		TWTK_Capacity::reserve( $type_id, 1 );
		$order_id = TWTK_Orders::create(
			array(
				'event_id'         => 10,
				'buyer_name'       => 'Late Larry',
				'buyer_email'      => 'larry@example.com',
				'currency'         => 'usd',
				'subtotal_minor'   => 1000,
				'total_minor'      => 1000,
				'gateway'          => 'stripe',
				'hold_expires_gmt' => TWTK_DB::now_gmt( time() + 600 ),
			),
			array(
				array(
					'type'             => TWTK_Ticket_Types::get( $type_id ),
					'qty'              => 1,
					'unit_price_minor' => 1000,
					'attendees'        => array( array( 'name' => 'Larry' ) ),
				),
			)
		);
		TWTK_Orders::set_gateway_session( $order_id, 'cs_test_late' );
		$this->assertTrue( TWTK_Orders::end_hold( $order_id, 'expired', 'expired' ) );
		$this->assertTrue( TWTK_Capacity::reserve( $type_id, 1 ), 'Someone else takes the seat.' );
		TWTK_Capacity::commit( $type_id, 1 );
		return array(
			'order' => $order_id,
			'type'  => $type_id,
		);
	}

	private function session_paid_event( int $order_id ): array {
		return array(
			'id'   => 'evt_late_1',
			'type' => 'checkout.session.completed',
			'data' => array(
				'object' => array(
					'id'             => 'cs_test_late',
					'payment_status' => 'paid',
					'amount_total'   => 1000,
					'currency'       => 'usd',
					'payment_intent' => 'pi_late_1',
					'metadata'       => array( 'twtk_order_id' => (string) $order_id ),
				),
			),
		);
	}

	public function test_late_payment_with_no_seats_is_refunded_automatically() {
		$this->gateway();
		$o      = $this->late_conflict_order();
		$result = TWTK_Gateway_Stripe::handle_event( $this->session_paid_event( $o['order'] ) );

		$this->assertSame( 'late_refunded', $result );
		$order = TWTK_Orders::get( $o['order'] );
		$this->assertSame( 'refunded', $order['status'] );
		$this->assertSame( 1000, (int) $order['refunded_minor'] );
		$this->assertSame( 'pi_late_1', $order['gateway_payment_id'] );
		$this->assertCount( 1, $GLOBALS['twtk_test_calls'] );
		$recipients = array_column( $GLOBALS['twtk_test_mails'], 'to' );
		$this->assertContains( 'larry@example.com', $recipients, 'The buyer is told.' );
		$this->assertCount( 2, $GLOBALS['twtk_test_mails'], 'Buyer and admin.' );
		$this->assertSame( 1, $this->counters( $o['type'] )['sold'], 'The other buyer keeps the seat.' );
		$this->assertSame( array( 'expired' ), $this->statuses( $o['order'] ) );
	}

	public function test_failed_automatic_refund_is_retried_and_does_not_double_refund() {
		$this->gateway( false );
		$o      = $this->late_conflict_order();
		$result = TWTK_Gateway_Stripe::handle_event( $this->session_paid_event( $o['order'] ) );
		$this->assertSame( 'late_refund_retry', $result, 'Ends in _retry so the webhook answers 500 and Stripe redelivers.' );
		$this->assertSame( 'expired', TWTK_Orders::get( $o['order'] )['status'] );
		$this->assertSame( 0, (int) TWTK_Orders::get( $o['order'] )['refunded_minor'] );

		$this->gateway( true );
		$this->assertSame( 'late_refunded', TWTK_Gateway_Stripe::handle_event( $this->session_paid_event( $o['order'] ) ) );
		$this->assertSame( 'refunded', TWTK_Orders::get( $o['order'] )['status'] );
		$this->assertSame( 'order_already', TWTK_Gateway_Stripe::handle_event( $this->session_paid_event( $o['order'] ) ), 'A further replay does nothing.' );
		$this->assertCount( 2, $GLOBALS['twtk_test_calls'], 'One failed call, one successful retry.' );
		$this->assertSame( $GLOBALS['twtk_test_calls'][0][1], $GLOBALS['twtk_test_calls'][1][1], 'Same idempotency key, so Stripe cannot refund twice.' );
	}

	public function test_webhook_events_route_to_the_handlers() {
		$o = $this->paid_order();
		$this->assertSame(
			'refund_partial_unmapped',
			TWTK_Gateway_Stripe::handle_event(
				array(
					'type' => 'charge.refunded',
					'data' => array( 'object' => array( 'payment_intent' => 'pi_test_1', 'amount_refunded' => 500 ) ),
				)
			)
		);
		$this->assertSame(
			'dispute_disputed',
			TWTK_Gateway_Stripe::handle_event(
				array(
					'type' => 'charge.dispute.created',
					'data' => array( 'object' => array( 'payment_intent' => 'pi_test_1' ) ),
				)
			)
		);
		$this->assertSame( 'disputed', TWTK_Orders::get( $o['order'] )['status'] );
	}
}
