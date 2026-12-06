<?php
/**
 * The checkout gate on every public route (R-105, acceptance test 13) and the Premium scan resolver (R-065).
 */
class GateAndScanTest extends TWTK_DB_Test_Case {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['twtk_test_posts']      = array(
			10 => (object) array(
				'ID'          => 10,
				'post_type'   => 'twec_event',
				'post_status' => 'publish',
				'post_title'  => 'Gated event',
			),
		);
		$GLOBALS['twtk_test_filters']    = array(
			'twtk_is_licensed' => array(
				static function () {
					return true;
				},
			),
		);
	}

	protected function tearDown(): void {
		$GLOBALS['twtk_test_filters'] = array();
		parent::tearDown();
	}

	public function test_a_closed_gate_refuses_checkout_with_403() {
		$type = $this->make_type( array( 'capacity' => 5 ) );
		add_filter(
			'twtk_checkout_allowed',
			static function () {
				return false;
			}
		);

		$input = array(
			'event_id' => 10,
			'items'    => array( $type => 1 ),
			'buyer'    => array(
				'name'  => 'A Buyer',
				'email' => 'buyer@example.org',
			),
			'guard'    => array( 'twtk_form_token' => TWTK_Guard::form_token( time() - 60 ) ), // A real visitor passes the bot guard; the gate is what stops them.
		);
		foreach ( array( 'validate', 'process' ) as $method ) {
			$result = TWTK_Checkout::$method( $input );
			$this->assertTrue( is_wp_error( $result ), $method );
			$this->assertSame( 'twtk_not_allowed', $result->get_error_code(), $method );
			$this->assertSame( 403, $result->get_error_data()['status'], $method );
		}
		$this->assertSame( 0, $this->counters( $type )['reserved'], 'A refused checkout holds no seats.' );
	}

	public function test_the_gate_message_can_be_replaced_and_preview_is_gated_too() {
		$type = $this->make_type();
		$GLOBALS['twtk_test_filters']['twtk_checkout_allowed']       = array(
			static function () {
				return false;
			},
		);
		$GLOBALS['twtk_test_filters']['twtk_checkout_denied_message'] = array(
			static function () {
				return 'Ticketing is part of the Club Pro plan.';
			},
		);
		$result = TWTK_Checkout::validate(
			array(
				'event_id' => 10,
				'items'    => array( $type => 1 ),
				'preview'  => true,
			)
		);
		$this->assertSame( 'Ticketing is part of the Club Pro plan.', $result->get_error_message() );
	}

	public function test_the_gate_receives_the_event_and_cart() {
		$type = $this->make_type();
		$seen = array();
		$GLOBALS['twtk_test_filters']['twtk_checkout_allowed'] = array(
			static function ( $allowed, $event_id, $cart ) use ( &$seen ) {
				$seen = array( $event_id, $cart );
				return true;
			},
		);
		TWTK_Checkout::validate(
			array(
				'event_id' => 10,
				'items'    => array( $type => 2 ),
				'preview'  => true,
			)
		);
		$this->assertSame( 10, $seen[0] );
		$this->assertSame( array( $type => 2 ), $seen[1] );
	}

	// ------------------------------------------------------------------ Scan bridge.

	private function issue_ticket( int $allowed = 1 ): array {
		global $wpdb;
		$GLOBALS['twtk_test_options'][ TWTK_Install::OPT_QR_KEY ] = 'test-signing-key';
		$type = $this->make_type( array( 'admits' => 1 ) );
		$now  = TWTK_DB::now_gmt();
		$wpdb->insert(
			TWTK_DB::table( 'orders' ),
			array(
				'order_key'   => str_repeat( 'a', 32 ),
				'event_id'    => 10,
				'status'      => 'paid',
				'currency'    => 'usd',
				'buyer_name'  => 'Pat',
				'buyer_email' => 'pat@example.org',
				'created_gmt' => $now,
				'updated_gmt' => $now,
			)
		);
		$wpdb->insert(
			TWTK_DB::table( 'tickets' ),
			array(
				'order_id'         => (int) $wpdb->insert_id,
				'event_id'         => 10,
				'ticket_type_id'   => $type,
				'ticket_code'      => 'ABCDEFGHJK',
				'secret'           => TWTK_Tickets::generate_secret(),
				'attendee_name'    => 'Pat Doe',
				'status'           => 'valid',
				'admits'           => 1,
				'checkins_allowed' => $allowed,
				'checkins_used'    => 0,
				'created_gmt'      => $now,
			)
		);
		$ticket = TWTK_Tickets::get( (int) $wpdb->insert_id );
		$this->assertIsArray( $ticket );
		return array( $ticket, TWTK_Tickets::build_payload( $ticket ) );
	}

	protected function scanner( bool $allowed ): void {
		$GLOBALS['twtk_scan_allowed'] = $allowed;
	}

	public function test_other_scan_strings_are_left_alone() {
		$this->assertNull( TWTK_Scan_Bridge::resolve( null, 'planit1w:something' ) );
		$this->assertNull( TWTK_Scan_Bridge::resolve( null, 'https://example.org' ) );
		$already = array( 'ok' => true );
		$this->assertSame( $already, TWTK_Scan_Bridge::resolve( $already, 'planit1t:whatever' ), 'An earlier answer wins.' );
	}

	public function test_a_user_who_cannot_scan_gets_a_refusal_and_no_entry_is_recorded() {
		list( $ticket, $payload ) = $this->issue_ticket();
		$this->scanner( false );
		$answer = TWTK_Scan_Bridge::resolve( null, $payload );
		$this->assertFalse( $answer['ok'] );
		$this->assertSame( 0, (int) TWTK_Tickets::get( (int) $ticket['id'] )['checkins_used'], 'Nothing is recorded without permission.' );
	}

	public function test_a_permitted_scan_checks_the_ticket_in_once() {
		list( $ticket, $payload ) = $this->issue_ticket();
		$this->scanner( true );

		$first = TWTK_Scan_Bridge::resolve( null, $payload );
		$this->assertTrue( $first['ok'] );
		$this->assertFalse( $first['already'] );
		$this->assertSame( 10, $first['event_id'] );
		$this->assertStringContainsString( 'Pat Doe', $first['label'] );
		$this->assertSame( 1, (int) TWTK_Tickets::get( (int) $ticket['id'] )['checkins_used'] );

		$second = TWTK_Scan_Bridge::resolve( null, $payload );
		$this->assertTrue( $second['already'], 'A second read is reported as already checked in.' );
		$this->assertSame( 1, (int) TWTK_Tickets::get( (int) $ticket['id'] )['checkins_used'], 'It is never counted twice.' );
	}

	public function test_a_forged_code_is_refused() {
		list( , $payload ) = $this->issue_ticket();
		$this->scanner( true );
		$answer = TWTK_Scan_Bridge::resolve( null, substr( $payload, 0, -3 ) . 'xxx' );
		$this->assertFalse( $answer['ok'] );
	}

	public function test_a_void_ticket_is_refused() {
		global $wpdb;
		list( $ticket, $payload ) = $this->issue_ticket();
		$wpdb->update( TWTK_DB::table( 'tickets' ), array( 'status' => 'void' ), array( 'id' => $ticket['id'] ) );
		$this->scanner( true );
		$answer = TWTK_Scan_Bridge::resolve( null, $payload );
		$this->assertFalse( $answer['ok'] );
		$this->assertSame( 0, (int) TWTK_Tickets::get( (int) $ticket['id'] )['checkins_used'] );
	}
}

if ( ! class_exists( 'TWEC_Premium_Pillars', false ) ) {
	/** Stand-in for PlanIt Premium's per-event door rule; tests flip $GLOBALS['twtk_scan_allowed']. */
	class TWEC_Premium_Pillars {
		public static function user_can_checkin_for_event( $event_id ) {
			return ! empty( $GLOBALS['twtk_scan_allowed'] ) && $event_id > 0;
		}
	}
}
