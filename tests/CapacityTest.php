<?php
/**
 * Capacity: atomic holds, rollback, floor guard, concurrency (R-020 to R-025).
 */
class CapacityTest extends TWTK_DB_Test_Case {

	public function test_reserve_until_full_then_refuse() {
		$id = $this->make_type( array( 'capacity' => 3 ) );
		$this->assertTrue( TWTK_Capacity::reserve( $id, 2 ) );
		$this->assertTrue( TWTK_Capacity::reserve( $id, 1 ) );
		$this->assertFalse( TWTK_Capacity::reserve( $id, 1 ) );
		$this->assertSame( 3, $this->counters( $id )['reserved'] );
	}

	public function test_request_larger_than_remaining_reserves_nothing() {
		$id = $this->make_type( array( 'capacity' => 3 ) );
		$this->assertTrue( TWTK_Capacity::reserve( $id, 2 ) );
		$this->assertFalse( TWTK_Capacity::reserve( $id, 2 ) );
		$this->assertSame( 2, $this->counters( $id )['reserved'] );
	}

	public function test_unlimited_capacity() {
		$id = $this->make_type( array( 'capacity' => 0 ) );
		$this->assertTrue( TWTK_Capacity::reserve( $id, 500 ) );
	}

	public function test_inactive_type_cannot_be_reserved() {
		$id = $this->make_type( array( 'status' => 'hidden' ) );
		$this->assertFalse( TWTK_Capacity::reserve( $id, 1 ) );
	}

	public function test_release_never_goes_negative() {
		$id = $this->make_type();
		TWTK_Capacity::reserve( $id, 1 );
		TWTK_Capacity::release( $id, 5 );
		$this->assertSame( 0, $this->counters( $id )['reserved'] );
	}

	public function test_commit_moves_hold_to_sold() {
		$id = $this->make_type( array( 'capacity' => 2 ) );
		TWTK_Capacity::reserve( $id, 2 );
		TWTK_Capacity::commit( $id, 2 );
		$c = $this->counters( $id );
		$this->assertSame( 0, $c['reserved'] );
		$this->assertSame( 2, $c['sold'] );
		$this->assertFalse( TWTK_Capacity::reserve( $id, 1 ) );
	}

	public function test_reserve_many_rolls_back_on_failure() {
		$a = $this->make_type( array( 'capacity' => 5 ) );
		$b = $this->make_type( array( 'capacity' => 1 ) );
		$result = TWTK_Capacity::reserve_many( array( $a => 2, $b => 2 ) );
		$this->assertSame( $b, $result );
		$this->assertSame( 0, $this->counters( $a )['reserved'], 'First line must be released when the second fails.' );
		$this->assertSame( 0, $this->counters( $b )['reserved'] );
	}

	public function test_reserve_many_success() {
		$a = $this->make_type( array( 'capacity' => 5 ) );
		$b = $this->make_type( array( 'capacity' => 5 ) );
		$this->assertTrue( TWTK_Capacity::reserve_many( array( $a => 2, $b => 3 ) ) );
		$this->assertSame( 2, $this->counters( $a )['reserved'] );
		$this->assertSame( 3, $this->counters( $b )['reserved'] );
	}

	public function test_capacity_cannot_drop_below_held_plus_sold() {
		$id = $this->make_type( array( 'capacity' => 10 ) );
		TWTK_Capacity::reserve( $id, 4 );
		TWTK_Capacity::commit( $id, 1 );
		$this->assertFalse( TWTK_Capacity::set_capacity( $id, 3 ) );
		$this->assertSame( 10, $this->counters( $id )['capacity'] );
		$this->assertTrue( TWTK_Capacity::set_capacity( $id, 4 ) );
		$this->assertSame( 4, $this->counters( $id )['capacity'] );
		$this->assertTrue( TWTK_Capacity::set_capacity( $id, 0 ), 'Unlimited is always allowed.' );
	}

	/**
	 * Acceptance test 4: many simultaneous buyers, never more than capacity.
	 */
	public function test_concurrent_reservations_never_oversell() {
		if ( ! function_exists( 'pcntl_fork' ) ) {
			$this->markTestSkipped( 'pcntl is required for the concurrency test.' );
		}
		global $wpdb;
		$capacity = 10;
		$workers  = 12;
		$per      = 3; // 12 workers x 3 attempts of 1 seat = 36 attempts for 10 seats.
		$id       = $this->make_type( array( 'capacity' => $capacity ) );
		$tmp      = sys_get_temp_dir() . '/twtk-cap-' . getmypid();
		@mkdir( $tmp );

		$pids = array();
		for ( $w = 0; $w < $workers; $w++ ) {
			$pid = pcntl_fork();
			if ( -1 === $pid ) {
				$this->fail( 'fork failed' );
			}
			if ( 0 === $pid ) {
				$GLOBALS['twtk_parent_wpdb'] = $GLOBALS['wpdb'];
				$GLOBALS['wpdb']             = TWTK_Test_Wpdb::connect_from_env();
				$won = 0;
				for ( $i = 0; $i < $per; $i++ ) {
					if ( TWTK_Capacity::reserve( $id, 1 ) ) {
						++$won;
					}
				}
				file_put_contents( $tmp . '/' . $w, (string) $won );
				// Skip destructors: closing the inherited socket would drop the parent's DB connection.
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

		$this->assertSame( $capacity, $total, 'Exactly capacity seats must be won across all workers.' );
		$this->assertSame( $capacity, $this->counters( $id )['reserved'] );
	}
}
