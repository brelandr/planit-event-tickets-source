<?php
use PHPUnit\Framework\TestCase;

class StripeTest extends TestCase {

	private function sign( string $payload, string $secret, int $t ): string {
		return 't=' . $t . ',v1=' . hash_hmac( 'sha256', $t . '.' . $payload, $secret );
	}

	public function test_valid_signature() {
		$now = 1800000000;
		$this->assertTrue( TWTK_Gateway_Stripe::verify_signature( '{"a":1}', $this->sign( '{"a":1}', 'whsec_x', $now ), 'whsec_x', $now ) );
	}

	public function test_wrong_secret_or_body_fails() {
		$now = 1800000000;
		$sig = $this->sign( '{"a":1}', 'whsec_x', $now );
		$this->assertFalse( TWTK_Gateway_Stripe::verify_signature( '{"a":1}', $sig, 'whsec_y', $now ) );
		$this->assertFalse( TWTK_Gateway_Stripe::verify_signature( '{"a":2}', $sig, 'whsec_x', $now ) );
	}

	public function test_replay_outside_tolerance_fails() {
		$now = 1800000000;
		$sig = $this->sign( 'body', 'whsec_x', $now - 301 );
		$this->assertFalse( TWTK_Gateway_Stripe::verify_signature( 'body', $sig, 'whsec_x', $now ) );
		$sig = $this->sign( 'body', 'whsec_x', $now - 299 );
		$this->assertTrue( TWTK_Gateway_Stripe::verify_signature( 'body', $sig, 'whsec_x', $now ) );
	}

	public function test_missing_pieces_fail() {
		$this->assertFalse( TWTK_Gateway_Stripe::verify_signature( '', 't=1,v1=a', 'whsec_x', 1 ) );
		$this->assertFalse( TWTK_Gateway_Stripe::verify_signature( 'body', '', 'whsec_x', 1 ) );
		$this->assertFalse( TWTK_Gateway_Stripe::verify_signature( 'body', 't=1,v1=a', '', 1 ) );
		$this->assertFalse( TWTK_Gateway_Stripe::verify_signature( 'body', 'garbage', 'whsec_x', 1 ) );
	}

	public function test_one_of_several_v1_signatures_may_match() {
		$now = 1800000000;
		$good = hash_hmac( 'sha256', $now . '.body', 'whsec_x' );
		$this->assertTrue( TWTK_Gateway_Stripe::verify_signature( 'body', 't=' . $now . ',v1=deadbeef,v1=' . $good, 'whsec_x', $now ) );
	}

	/**
	 * R-032: ticket sessions must never look like PlanIt featured-listing payments.
	 */
	public function test_session_params_are_isolated_from_planit_featured_payments() {
		$order  = array(
			'id'          => 42,
			'event_id'    => 7,
			'currency'    => 'usd',
			'buyer_email' => 'a@example.com',
		);
		$items  = array(
			array( 'qty' => 2, 'unit_price_minor' => 1500, 'name_snapshot' => 'General' ),
			array( 'qty' => 1, 'unit_price_minor' => 0, 'name_snapshot' => 'Free add-on' ),
		);
		$params = TWTK_Gateway_Stripe::build_session_params( $order, $items, 'Show', 'https://x/ok', 'https://x/no', 1800000000 );

		$this->assertArrayNotHasKey( 'client_reference_id', $params );
		$this->assertArrayNotHasKey( 'twec_event_id', $params['metadata'] );
		$this->assertSame( '42', $params['metadata']['twtk_order_id'] );
		$this->assertSame( 'payment', $params['mode'] );
		$this->assertCount( 1, $params['line_items'], 'Zero-priced lines are not sent to Stripe.' );
		$this->assertSame( 1500, $params['line_items'][0]['price_data']['unit_amount'] );
		$this->assertSame( 2, $params['line_items'][0]['quantity'] );
		$this->assertSame( 1800000000, $params['expires_at'] );
	}
}
