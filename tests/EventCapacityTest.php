<?php
/**
 * Event-wide capacity across ticket types (R-015).
 */
class EventCapacityTest extends TWTK_DB_Test_Case {

	private function held( int $event_id = 10 ): int {
		$limit = TWTK_Capacity::event_limit( $event_id );
		return null === $limit ? -1 : $limit['held'];
	}

	public function test_limit_is_shared_by_all_ticket_types() {
		$a = $this->make_type( array( 'name' => 'A', 'capacity' => 0 ) );
		$b = $this->make_type( array( 'name' => 'B', 'capacity' => 0 ) );
		$this->assertTrue( TWTK_Capacity::set_event_capacity( 10, 3 ) );

		$this->assertTrue( TWTK_Capacity::reserve( $a, 2 ) );
		$this->assertTrue( TWTK_Capacity::reserve( $b, 1 ) );
		$this->assertFalse( TWTK_Capacity::reserve( $a, 1 ), 'Three seats are gone event-wide.' );
		$this->assertSame( 3, $this->held() );
		$this->assertSame( 0, TWTK_Capacity::remaining_for( TWTK_Ticket_Types::get( $a ) ) );
		$this->assertSame( 'sold_out', TWTK_Ticket_Types::sale_state( TWTK_Ticket_Types::get( $b ) ) );

		TWTK_Capacity::release( $a, 1 );
		$this->assertSame( 2, $this->held() );
		$this->assertTrue( TWTK_Capacity::reserve( $b, 1 ) );
	}

	public function test_a_type_with_its_own_lower_limit_still_wins() {
		$a = $this->make_type( array( 'capacity' => 2 ) );
		TWTK_Capacity::set_event_capacity( 10, 10 );
		$this->assertTrue( TWTK_Capacity::reserve( $a, 2 ) );
		$this->assertFalse( TWTK_Capacity::reserve( $a, 1 ) );
		$this->assertSame( 2, $this->held(), 'A refused reservation leaves the event count unchanged.' );
		$this->assertSame( 0, TWTK_Capacity::remaining_for( TWTK_Ticket_Types::get( $a ) ) );
	}

	public function test_addons_and_other_events_are_not_counted() {
		$ticket = $this->make_type( array( 'capacity' => 0 ) );
		$addon  = $this->make_type( array( 'kind' => 'addon', 'name' => 'Shirt', 'capacity' => 0 ) );
		$other  = $this->make_type( array( 'event_id' => 11, 'capacity' => 0 ) );
		TWTK_Capacity::set_event_capacity( 10, 1 );

		$this->assertTrue( TWTK_Capacity::reserve( $addon, 5 ), 'Add-ons do not use ticket seats.' );
		$this->assertTrue( TWTK_Capacity::reserve( $other, 5 ), 'Another event has no limit.' );
		$this->assertSame( 0, $this->held() );
		$this->assertTrue( TWTK_Capacity::reserve( $ticket, 1 ) );
		$this->assertFalse( TWTK_Capacity::reserve( $ticket, 1 ) );
		$this->assertNull( TWTK_Capacity::remaining_for( TWTK_Ticket_Types::get( $other ) ) );
		$this->assertNull( TWTK_Capacity::remaining_for( TWTK_Ticket_Types::get( $addon ) ) );
	}

	public function test_a_multi_line_cart_that_fails_gives_the_event_seats_back() {
		$a = $this->make_type( array( 'name' => 'A', 'capacity' => 0 ) );
		$b = $this->make_type( array( 'name' => 'B', 'capacity' => 1 ) );
		TWTK_Capacity::set_event_capacity( 10, 10 );

		$result = TWTK_Capacity::reserve_many( array( $a => 3, $b => 2 ) );
		$this->assertSame( $b, $result, 'Line B fails on its own limit.' );
		$this->assertSame( 0, $this->held(), 'Line A\'s seats went back to the event.' );
		$this->assertSame( 0, $this->counters( $a )['reserved'] );
	}

	public function test_commit_unsell_and_late_sale_keep_the_count_right() {
		$a = $this->make_type( array( 'capacity' => 0 ) );
		TWTK_Capacity::set_event_capacity( 10, 2 );

		$this->assertTrue( TWTK_Capacity::reserve( $a, 2 ) );
		TWTK_Capacity::commit( $a, 2 );
		$this->assertSame( 2, $this->held(), 'Paying turns a hold into a sale; the event count does not change.' );
		$this->assertFalse( TWTK_Capacity::sell_without_hold( $a, 1 ), 'A late payment cannot exceed the event limit.' );
		$this->assertSame( 2, $this->held() );

		TWTK_Capacity::unsell( $a, 1 );
		$this->assertSame( 1, $this->held() );
		$this->assertTrue( TWTK_Capacity::sell_without_hold( $a, 1 ) );
		$this->assertSame( 2, $this->held() );
	}

	public function test_limit_cannot_drop_below_whats_taken_and_recount_repairs_drift() {
		global $wpdb;
		$a = $this->make_type( array( 'capacity' => 0 ) );
		TWTK_Capacity::set_event_capacity( 10, 5 );
		TWTK_Capacity::reserve( $a, 3 );

		$this->assertFalse( TWTK_Capacity::set_event_capacity( 10, 2 ) );
		$this->assertSame( 5, TWTK_Capacity::event_limit( 10 )['capacity'] );

		$wpdb->update( TWTK_DB::table( 'event_capacity' ), array( 'held' => 0 ), array( 'event_id' => 10 ) );
		$this->assertTrue( TWTK_Capacity::set_event_capacity( 10, 5 ) );
		$this->assertSame( 3, $this->held(), 'Saving the limit re-counts from the ticket types.' );

		$this->assertTrue( TWTK_Capacity::set_event_capacity( 10, 0 ) );
		$this->assertNull( TWTK_Capacity::event_limit( 10 ), 'Zero removes the overall limit.' );
		$this->assertTrue( TWTK_Capacity::reserve( $a, 50 ) );
	}

	public function test_setting_a_limit_on_an_event_with_existing_sales_counts_them() {
		$a = $this->make_type( array( 'capacity' => 0 ) );
		TWTK_Capacity::reserve( $a, 2 );
		TWTK_Capacity::commit( $a, 1 );
		$this->assertTrue( TWTK_Capacity::set_event_capacity( 10, 4 ) );
		$this->assertSame( 2, $this->held() );
		$this->assertSame( 2, TWTK_Capacity::event_limit( 10 )['remaining'] );
	}

	/**
	 * Buyers of different ticket types race for the last seat: exactly one wins.
	 */
	public function test_concurrent_buyers_of_different_types_never_exceed_the_event_limit() {
		if ( ! function_exists( 'pcntl_fork' ) ) {
			$this->markTestSkipped( 'pcntl is required for the concurrency test.' );
		}
		$types = array(
			$this->make_type( array( 'name' => 'A', 'capacity' => 0 ) ),
			$this->make_type( array( 'name' => 'B', 'capacity' => 0 ) ),
			$this->make_type( array( 'name' => 'C', 'capacity' => 0 ) ),
		);
		TWTK_Capacity::set_event_capacity( 10, 7 );
		$tmp = sys_get_temp_dir() . '/twtk-evcap-' . getmypid();
		@mkdir( $tmp );

		$pids = array();
		for ( $w = 0; $w < 12; $w++ ) {
			$pid = pcntl_fork();
			if ( -1 === $pid ) {
				$this->fail( 'fork failed' );
			}
			if ( 0 === $pid ) {
				$GLOBALS['twtk_parent_wpdb'] = $GLOBALS['wpdb']; // Keeps the parent's connection object alive in the child.
				$GLOBALS['wpdb']             = TWTK_Test_Wpdb::connect_from_env();
				$won                         = 0;
				for ( $i = 0; $i < 3; $i++ ) {
					if ( TWTK_Capacity::reserve( $types[ ( $w + $i ) % 3 ], 1 ) ) {
						++$won;
					}
				}
				file_put_contents( $tmp . '/' . $w, (string) $won );
				posix_kill( posix_getpid(), SIGKILL );
			}
			$pids[] = $pid;
		}
		foreach ( $pids as $pid ) {
			pcntl_waitpid( $pid, $status );
		}
		$total = 0;
		foreach ( glob( $tmp . '/*' ) as $file ) {
			$total += (int) file_get_contents( $file );
			unlink( $file );
		}
		@rmdir( $tmp );

		$reserved = 0;
		foreach ( $types as $id ) {
			$reserved += $this->counters( $id )['reserved'];
		}
		$this->assertSame( 7, $total, 'Exactly the event limit is won.' );
		$this->assertSame( 7, $reserved, 'The per-type counters agree.' );
		$this->assertSame( 7, $this->held(), 'And so does the event counter.' );
	}
}
