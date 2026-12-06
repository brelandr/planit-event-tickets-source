<?php
use PHPUnit\Framework\TestCase;

class TicketsTest extends TestCase {

	private function ticket( int $id = 77, int $event = 12 ): array {
		return array(
			'id'       => $id,
			'event_id' => $event,
			'secret'   => TWTK_Tickets::generate_secret(),
		);
	}

	public function test_code_format_has_no_ambiguous_characters() {
		for ( $i = 0; $i < 200; $i++ ) {
			$code = TWTK_Tickets::generate_code();
			$this->assertMatchesRegularExpression( '/^[A-Z2-9]{5}-[A-Z2-9]{5}$/', $code );
			$this->assertDoesNotMatchRegularExpression( '/[01OI]/', $code );
		}
	}

	public function test_payload_round_trip() {
		$ticket  = $this->ticket();
		$payload = TWTK_Tickets::build_payload( $ticket, 'k1' );
		$this->assertStringStartsWith( 'planit1t:', $payload );
		$this->assertTrue( TWTK_Tickets::verify_payload( $payload, $ticket, 'k1' ) );
	}

	public function test_payload_rejected_with_wrong_key() {
		$ticket  = $this->ticket();
		$payload = TWTK_Tickets::build_payload( $ticket, 'k1' );
		$this->assertFalse( TWTK_Tickets::verify_payload( $payload, $ticket, 'other-key' ) );
	}

	public function test_payload_bound_to_event_and_ticket() {
		$ticket  = $this->ticket( 77, 12 );
		$payload = TWTK_Tickets::build_payload( $ticket, 'k1' );
		$moved   = $ticket;
		$moved['event_id'] = 13;
		$this->assertFalse( TWTK_Tickets::verify_payload( $payload, $moved, 'k1' ) );
		$other = $ticket;
		$other['id'] = 78;
		$this->assertFalse( TWTK_Tickets::verify_payload( $payload, $other, 'k1' ) );
	}

	public function test_tampered_payload_rejected() {
		$ticket  = $this->ticket();
		$payload = TWTK_Tickets::build_payload( $ticket, 'k1' );
		$bad     = substr( $payload, 0, -2 ) . ( 'AA' === substr( $payload, -2 ) ? 'BB' : 'AA' );
		$this->assertFalse( TWTK_Tickets::verify_payload( $bad, $ticket, 'k1' ) );
	}

	public function test_parse_rejects_foreign_and_malformed_prefixes() {
		$this->assertNull( TWTK_Tickets::parse_payload( 'planit1:abc' ) );
		$this->assertNull( TWTK_Tickets::parse_payload( 'planit1w:abc' ) );
		$this->assertNull( TWTK_Tickets::parse_payload( 'planit1t:notvalid' ) );
		$this->assertNull( TWTK_Tickets::parse_payload( '' ) );
	}
}
