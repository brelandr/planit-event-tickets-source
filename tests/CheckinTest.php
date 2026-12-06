<?php
/**
 * Door check-in (acceptance test 8): allowed entries, void tickets, wrong event, bad codes, undo.
 */
class CheckinTest extends TWTK_DB_Test_Case {

	/**
	 * Issue one valid ticket for a fresh type.
	 *
	 * @param array<string,mixed> $type_overrides Type columns.
	 * @param int                 $event_id       Event.
	 * @return array<string,mixed> Ticket row.
	 */
	private function valid_ticket( array $type_overrides = array(), int $event_id = 10 ): array {
		global $wpdb;
		$type_id  = $this->make_type( array_merge( array( 'event_id' => $event_id, 'capacity' => 20 ), $type_overrides ) );
		$type     = TWTK_Ticket_Types::get( $type_id );
		$order_id = TWTK_Orders::create(
			array(
				'event_id'         => $event_id,
				'buyer_name'       => 'Pat Buyer',
				'buyer_email'      => 'pat@example.com',
				'currency'         => 'usd',
				'subtotal_minor'   => 1000,
				'total_minor'      => 1000,
				'gateway'          => 'stripe',
				'hold_expires_gmt' => TWTK_DB::now_gmt( time() + 1800 ),
			),
			array(
				array(
					'type'             => $type,
					'qty'              => 1,
					'unit_price_minor' => 1000,
					'attendees'        => array( array( 'name' => 'Alex Attendee' ) ),
				),
			)
		);
		$this->assertIsInt( $order_id );
		TWTK_Capacity::reserve( $type_id, 1 );
		TWTK_Orders::mark_paid( $order_id, array( 'notify' => false ) );
		$tickets = TWTK_Tickets::get_by_order( $order_id );
		$this->assertCount( 1, $tickets );
		return $tickets[0];
	}

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['twtk_test_filters']['twtk_checkin_dedupe_seconds'] = array(
			static function () {
				return 0;
			},
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['twtk_test_filters']['twtk_checkin_dedupe_seconds'] );
	}

	public function test_two_entries_allowed_then_limit() {
		$ticket  = $this->valid_ticket( array( 'checkins_allowed' => 2 ) );
		$payload = TWTK_Tickets::build_payload( $ticket );

		$first = TWTK_Checkin::check_in( $payload, 10, 5 );
		$this->assertSame( 'ok', $first['result'] );
		$this->assertSame( 1, $first['remaining'] );

		$second = TWTK_Checkin::check_in( $payload, 10, 5 );
		$this->assertSame( 'ok', $second['result'] );
		$this->assertSame( 0, $second['remaining'] );

		$third = TWTK_Checkin::check_in( $payload, 10, 5 );
		$this->assertSame( 'limit', $third['result'] );
		$this->assertFalse( $third['ok'] );
		$this->assertSame( 2, TWTK_Tickets::get( (int) $ticket['id'] )['checkins_used'] + 0 );
	}

	public function test_quick_rescan_is_a_duplicate_and_costs_nothing() {
		unset( $GLOBALS['twtk_test_filters']['twtk_checkin_dedupe_seconds'] );
		$ticket  = $this->valid_ticket( array( 'checkins_allowed' => 2 ) );
		$payload = TWTK_Tickets::build_payload( $ticket );

		$this->assertSame( 'ok', TWTK_Checkin::check_in( $payload, 10, 5 )['result'] );
		$this->assertSame( 'duplicate', TWTK_Checkin::check_in( $payload, 10, 5 )['result'] );
		$this->assertSame( 1, (int) TWTK_Tickets::get( (int) $ticket['id'] )['checkins_used'] );
	}

	public function test_refunded_and_void_tickets_are_refused() {
		global $wpdb;
		$ticket = $this->valid_ticket();
		$wpdb->update( TWTK_DB::table( 'tickets' ), array( 'status' => 'refunded' ), array( 'id' => $ticket['id'] ) );
		$res = TWTK_Checkin::check_in( TWTK_Tickets::build_payload( $ticket ), 10, 5 );
		$this->assertSame( 'void', $res['result'] );

		$wpdb->update( TWTK_DB::table( 'tickets' ), array( 'status' => 'void' ), array( 'id' => $ticket['id'] ) );
		$this->assertSame( 'void', TWTK_Checkin::check_in( TWTK_Tickets::build_payload( $ticket ), 10, 5 )['result'] );
		$this->assertSame( 0, (int) TWTK_Tickets::get( (int) $ticket['id'] )['checkins_used'] );
	}

	public function test_ticket_for_another_event_is_refused() {
		$ticket = $this->valid_ticket( array(), 10 );
		$res    = TWTK_Checkin::check_in( TWTK_Tickets::build_payload( $ticket ), 11, 5 );
		$this->assertSame( 'wrong_event', $res['result'] );
		$this->assertSame( 0, (int) TWTK_Tickets::get( (int) $ticket['id'] )['checkins_used'] );
	}

	public function test_forged_and_unknown_codes_are_invalid() {
		$ticket = $this->valid_ticket();
		$forged = substr( TWTK_Tickets::build_payload( $ticket ), 0, -3 ) . 'xxx';
		$this->assertSame( 'invalid', TWTK_Checkin::check_in( $forged, 10, 5 )['result'] );
		$this->assertSame( 'invalid', TWTK_Checkin::check_in( 'hello', 10, 5 )['result'] );
		$this->assertSame( 'invalid', TWTK_Checkin::check_in( 'ZZZZZ-ZZZZZ', 10, 5 )['result'] );
		$this->assertSame( 0, (int) TWTK_Tickets::get( (int) $ticket['id'] )['checkins_used'] );
	}

	public function test_typed_code_checks_in_with_a_reason_and_every_attempt_is_logged() {
		global $wpdb;
		$ticket = $this->valid_ticket();
		$typed  = strtolower( str_replace( '-', ' ', $ticket['ticket_code'] ) );
		$res    = TWTK_Checkin::check_in( $typed, 10, 5, 'manual', 'Phone dead' );
		$this->assertSame( 'ok', $res['result'] );

		$log = TWTK_DB::table( 'checkins' );
		$row = $wpdb->get_row( "SELECT * FROM {$log} ORDER BY id DESC LIMIT 1", ARRAY_A );
		$this->assertSame( 'manual', $row['source'] );
		$this->assertSame( 'Phone dead', $row['note'] );
		$this->assertSame( 'ok', $row['result'] );

		TWTK_Checkin::check_in( 'nonsense', 10, 5 );
		$this->assertSame( 2, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$log}" ), 'Failed attempts are logged too.' );
	}

	public function test_undo_reverses_one_entry_once() {
		$ticket = $this->valid_ticket( array( 'checkins_allowed' => 2 ) );
		$res    = TWTK_Checkin::check_in( TWTK_Tickets::build_payload( $ticket ), 10, 5 );
		$this->assertTrue( TWTK_Checkin::undo( (int) $res['checkin_id'], 1 ) );
		$this->assertFalse( TWTK_Checkin::undo( (int) $res['checkin_id'], 1 ), 'An entry can only be reversed once.' );
		$this->assertSame( 0, (int) TWTK_Tickets::get( (int) $ticket['id'] )['checkins_used'] );
	}

	public function test_counts_and_search() {
		$ticket = $this->valid_ticket();
		TWTK_Checkin::check_in( TWTK_Tickets::build_payload( $ticket ), 10, 5 );
		$counts = TWTK_Checkin::counts( 10 );
		$this->assertSame( 1, $counts['tickets'] );
		$this->assertSame( 1, $counts['checked_in'] );

		$this->assertCount( 1, TWTK_Checkin::search( 10, 'alex' ) );
		$this->assertCount( 1, TWTK_Checkin::search( 10, $ticket['ticket_code'] ) );
		$this->assertCount( 0, TWTK_Checkin::search( 11, 'alex' ) );
	}

	public function test_last_check_in_slot_goes_to_exactly_one_of_two_scanners() {
		if ( ! function_exists( 'pcntl_fork' ) ) {
			$this->markTestSkipped( 'pcntl is not available.' );
		}
		global $wpdb;
		$ticket  = $this->valid_ticket();
		$payload = TWTK_Tickets::build_payload( $ticket );

		$pids = array();
		for ( $i = 0; $i < 2; $i++ ) {
			$pid = pcntl_fork();
			if ( 0 === $pid ) {
				$GLOBALS['twtk_parent_wpdb'] = $GLOBALS['wpdb'];
				$GLOBALS['wpdb']             = TWTK_Test_Wpdb::connect_from_env();
				TWTK_Checkin::check_in( $payload, 10, 5 );
				posix_kill( posix_getpid(), SIGKILL );
			}
			$pids[] = $pid;
		}
		foreach ( $pids as $pid ) {
			pcntl_waitpid( $pid, $status );
		}
		$this->assertSame( 1, (int) TWTK_Tickets::get( (int) $ticket['id'] )['checkins_used'] );
		$log = TWTK_DB::table( 'checkins' );
		$this->assertSame( 1, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$log} WHERE result = 'ok'" ) );
	}
}
