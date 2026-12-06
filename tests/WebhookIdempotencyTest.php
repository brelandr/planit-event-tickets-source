<?php
/**
 * Webhook ledger (R-033 / acceptance test 3).
 */
class WebhookIdempotencyTest extends TWTK_DB_Test_Case {

	public function test_first_seen_then_duplicate_after_finish() {
		$this->assertSame( 'new', TWTK_Webhooks::claim( 'stripe', 'evt_1', 'checkout.session.completed' ) );
		TWTK_Webhooks::finish( 'stripe', 'evt_1', 'paid' );
		$this->assertSame( 'duplicate', TWTK_Webhooks::claim( 'stripe', 'evt_1', 'checkout.session.completed' ) );
	}

	public function test_unfinished_event_is_retried() {
		$this->assertSame( 'new', TWTK_Webhooks::claim( 'stripe', 'evt_2', 'checkout.session.completed' ) );
		$this->assertSame( 'retry', TWTK_Webhooks::claim( 'stripe', 'evt_2', 'checkout.session.completed' ) );
	}

	public function test_same_id_on_other_gateway_is_independent() {
		$this->assertSame( 'new', TWTK_Webhooks::claim( 'stripe', 'evt_3', 'x' ) );
		$this->assertSame( 'new', TWTK_Webhooks::claim( 'paypal', 'evt_3', 'x' ) );
	}
}
