<?php
/**
 * Order lifecycle against a real database: paid once, holds released once, late payments.
 */
class OrdersTest extends TWTK_DB_Test_Case {

	/**
	 * Create a pending order holding $qty seats of a fresh type.
	 *
	 * @return array{order:int,type:int}
	 */
	private function pending_order( int $capacity = 5, int $qty = 2, int $hold_minutes = 30 ): array {
		global $wpdb;
		$type_id = $this->make_type( array( 'capacity' => $capacity ) );
		$this->assertTrue( TWTK_Capacity::reserve( $type_id, $qty ) );
		$type     = TWTK_Ticket_Types::get( $type_id );
		$order_id = TWTK_Orders::create(
			array(
				'event_id'           => 10,
				'buyer_name'         => 'Pat Buyer',
				'buyer_email'        => 'pat@example.com',
				'currency'           => 'usd',
				'subtotal_minor'     => 1000 * $qty,
				'total_minor'        => 1000 * $qty,
				'gateway'            => 'stripe',
				'hold_expires_gmt'   => TWTK_DB::now_gmt( time() + $hold_minutes * 60 ),
			),
			array(
				array(
					'type'             => $type,
					'qty'              => $qty,
					'unit_price_minor' => 1000,
					'attendees'        => array( array( 'name' => 'A' ), array( 'name' => 'B' ) ),
				),
			)
		);
		$this->assertIsInt( $order_id );
		return array(
			'order' => $order_id,
			'type'  => $type_id,
		);
	}

	public function test_paid_is_idempotent_and_issues_tickets_once() {
		$o = $this->pending_order();
		$this->assertSame( 'paid', TWTK_Orders::mark_paid( $o['order'], array( 'notify' => false, 'gateway_payment_id' => 'pi_1' ) ) );
		$this->assertSame( 'already', TWTK_Orders::mark_paid( $o['order'], array( 'notify' => false ) ) );

		$c = $this->counters( $o['type'] );
		$this->assertSame( 0, $c['reserved'] );
		$this->assertSame( 2, $c['sold'], 'Sold must be counted exactly once.' );

		$tickets = TWTK_Tickets::get_by_order( $o['order'] );
		$this->assertCount( 2, $tickets );
		foreach ( $tickets as $ticket ) {
			$this->assertSame( 'valid', $ticket['status'] );
		}
		$order = TWTK_Orders::get( $o['order'] );
		$this->assertSame( 'paid', $order['status'] );
		$this->assertSame( 'pi_1', $order['gateway_payment_id'] );
	}

	public function test_pending_order_tickets_are_not_valid() {
		$o = $this->pending_order();
		foreach ( TWTK_Tickets::get_by_order( $o['order'] ) as $ticket ) {
			$this->assertSame( 'pending', $ticket['status'] );
		}
	}

	public function test_sweep_releases_expired_holds_once() {
		$o = $this->pending_order( 5, 2 );
		$this->assertSame( 2, $this->counters( $o['type'] )['reserved'] );

		$future = time() + 3600;
		$this->assertSame( 1, TWTK_Orders::sweep_expired( $future ) );
		$this->assertSame( 0, TWTK_Orders::sweep_expired( $future ), 'A second sweep must not release again.' );

		$this->assertSame( 0, $this->counters( $o['type'] )['reserved'] );
		$this->assertSame( 'expired', TWTK_Orders::get( $o['order'] )['status'] );
		foreach ( TWTK_Tickets::get_by_order( $o['order'] ) as $ticket ) {
			$this->assertNotSame( 'valid', $ticket['status'] );
		}
	}

	public function test_sweep_leaves_unexpired_holds_alone() {
		$o = $this->pending_order();
		$this->assertSame( 0, TWTK_Orders::sweep_expired( time() ) );
		$this->assertSame( 'pending', TWTK_Orders::get( $o['order'] )['status'] );
	}

	public function test_paid_order_is_never_expired_by_sweep() {
		$o = $this->pending_order();
		TWTK_Orders::mark_paid( $o['order'], array( 'notify' => false ) );
		$this->assertSame( 0, TWTK_Orders::sweep_expired( time() + 7200 ) );
		$this->assertSame( 2, $this->counters( $o['type'] )['sold'] );
	}

	public function test_late_payment_honoured_when_capacity_remains() {
		$o = $this->pending_order( 5, 2 );
		TWTK_Orders::end_hold( $o['order'], 'expired' );
		$this->assertSame( 'late_honoured', TWTK_Orders::mark_paid( $o['order'], array( 'notify' => false ) ) );
		$this->assertSame( 2, $this->counters( $o['type'] )['sold'] );
		$this->assertSame( 'paid', TWTK_Orders::get( $o['order'] )['status'] );
	}

	public function test_late_payment_conflict_when_seats_were_resold() {
		$o = $this->pending_order( 2, 2 );
		TWTK_Orders::end_hold( $o['order'], 'expired' );
		$this->assertTrue( TWTK_Capacity::reserve( $o['type'], 2 ), 'Someone else takes the freed seats.' );
		$this->assertSame( 'late_conflict', TWTK_Orders::mark_paid( $o['order'], array( 'notify' => false ) ) );
		$this->assertSame( 'expired', TWTK_Orders::get( $o['order'] )['status'], 'Order stays unpaid and is flagged.' );
		$this->assertContains( 'twtk_late_payment_conflict', $GLOBALS['twtk_test_actions'] );
		$this->assertSame( 0, $this->counters( $o['type'] )['sold'] );
	}

	public function test_illegal_transition_is_refused() {
		$o = $this->pending_order();
		$this->assertFalse( TWTK_Orders::transition( $o['order'], 'paid', 'refunded' ), 'Order is pending, not paid.' );
		$this->assertSame( 'pending', TWTK_Orders::get( $o['order'] )['status'] );
	}

	/**
	 * Two processes confirm the same payment at once; exactly one wins and issues tickets.
	 */
	public function test_concurrent_paid_confirmations_issue_tickets_once() {
		if ( ! function_exists( 'pcntl_fork' ) ) {
			$this->markTestSkipped( 'pcntl is required.' );
		}
		$o   = $this->pending_order( 5, 2 );
		$tmp = sys_get_temp_dir() . '/twtk-paid-' . getmypid();
		@mkdir( $tmp );
		$pids = array();
		for ( $w = 0; $w < 6; $w++ ) {
			$pid = pcntl_fork();
			if ( 0 === $pid ) {
				$GLOBALS['twtk_parent_wpdb'] = $GLOBALS['wpdb'];
				$GLOBALS['wpdb']             = TWTK_Test_Wpdb::connect_from_env();
				file_put_contents( $tmp . '/' . $w, TWTK_Orders::mark_paid( $o['order'], array( 'notify' => false ) ) );
				// Skip destructors: closing the inherited socket would drop the parent's DB connection.
				posix_kill( posix_getpid(), SIGKILL );
			}
			$pids[] = $pid;
		}
		foreach ( $pids as $pid ) {
			pcntl_waitpid( $pid, $status );
		}
		$results = array();
		foreach ( glob( $tmp . '/*' ) as $file ) {
			$results[] = file_get_contents( $file );
			unlink( $file );
		}
		@rmdir( $tmp );

		$this->assertCount( 1, array_keys( $results, 'paid', true ), 'Exactly one caller may report paid.' );
		$this->assertSame( 2, $this->counters( $o['type'] )['sold'] );
		$this->assertSame( 0, $this->counters( $o['type'] )['reserved'] );
	}
}
