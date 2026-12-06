<?php
/**
 * Square: payment links, return flow, webhooks, refunds, disputes.
 */
class SquareTest extends TWTK_DB_Test_Case {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['twtk_test_mails']   = array();
		$GLOBALS['twtk_test_calls']   = array();
		$GLOBALS['twtk_sq_calls']     = array();
		$GLOBALS['twtk_test_posts']   = array(
			10 => (object) array(
				'ID'          => 10,
				'post_type'   => 'twec_event',
				'post_status' => 'publish',
				'post_title'  => 'Trail Ride',
			),
		);
		$GLOBALS['twtk_test_filters'] = array(
			'twtk_is_licensed' => array(
				static function () {
					return true;
				},
			),
		);
		$GLOBALS['twtk_test_options']['twec_settings']             = array(
			'payment_mode'    => 'test',
			'stripe_currency' => 'usd',
		);
		$GLOBALS['twtk_test_options']['twtk_square_sandbox_token']    = 'EAAAtesttoken1234567890';
		$GLOBALS['twtk_test_options']['twtk_square_sandbox_location'] = 'LOC12345';
	}

	protected function tearDown(): void {
		$GLOBALS['twtk_test_filters'] = array();
		parent::tearDown();
	}

	/**
	 * Answer Square API calls from a queue and record every call.
	 *
	 * @param array<int,mixed> $responses Each: array{code,body} or WP_Error.
	 */
	private function http( array $responses ): void {
		$GLOBALS['twtk_sq_calls'] = array();
		$queue                    = $responses;
		$GLOBALS['twtk_test_filters']['twtk_square_pre_request'] = array(
			static function ( $pre, $method, $path, $body, $headers = array() ) use ( &$queue ) {
				$GLOBALS['twtk_sq_calls'][] = array(
					'method'  => $method,
					'path'    => $path,
					'body'    => $body,
					'headers' => $headers,
				);
				$next = array_shift( $queue );
				return null === $next ? new WP_Error( 'twtk_test_http', 'No response queued' ) : $next;
			},
		);
	}

	private function ok( array $body, int $code = 200 ): array {
		return array(
			'code' => $code,
			'body' => $body,
		);
	}

	/**
	 * A pending Square order holding $qty $10 seats.
	 *
	 * @return array{order:int,type:int}
	 */
	private function pending_order( int $qty = 1, int $capacity = 5, int $unit = 1000 ): array {
		$type_id = $this->make_type( array( 'capacity' => $capacity, 'price_minor' => $unit ) );
		$this->assertTrue( TWTK_Capacity::reserve( $type_id, $qty ) );
		$attend = array();
		for ( $i = 0; $i < $qty; $i++ ) {
			$attend[] = array( 'name' => 'Guest ' . ( $i + 1 ) );
		}
		$order_id = TWTK_Orders::create(
			array(
				'event_id'         => 10,
				'buyer_name'       => 'Pat Buyer',
				'buyer_email'      => 'pat@example.com',
				'currency'         => 'usd',
				'subtotal_minor'   => $unit * $qty,
				'total_minor'      => $unit * $qty,
				'gateway'          => 'square',
				'hold_expires_gmt' => TWTK_DB::now_gmt( time() + 1800 ),
			),
			array(
				array(
					'type'             => TWTK_Ticket_Types::get( $type_id ),
					'qty'              => $qty,
					'unit_price_minor' => $unit,
					'attendees'        => $attend,
				),
			)
		);
		TWTK_Orders::set_gateway_session( $order_id, 'LINK12345:SQORDER1', 'square' );
		return array(
			'order' => $order_id,
			'type'  => $type_id,
		);
	}

	private function payment( string $status = 'COMPLETED', int $amount = 1000, string $id = 'PAY00001', string $currency = 'USD' ): array {
		return array(
			'id'           => $id,
			'status'       => $status,
			'order_id'     => 'SQORDER1',
			'location_id'  => 'LOC12345',
			'amount_money' => array(
				'amount'   => $amount,
				'currency' => $currency,
			),
			'total_money'  => array(
				'amount'   => $amount,
				'currency' => $currency,
			),
		);
	}

	/** Square order + payment answers for the return flow. */
	private function return_answers( int $amount, string $status = 'COMPLETED' ): array {
		return array(
			$this->ok( array( 'order' => array( 'id' => 'SQORDER1', 'tenders' => array( array( 'id' => 'PAY00001', 'payment_id' => 'PAY00001' ) ) ) ) ),
			$this->ok( array( 'payment' => $this->payment( $status, $amount ) ) ),
		);
	}

	private function paid_order( int $qty = 2 ): array {
		$o = $this->pending_order( $qty );
		$this->http( $this->return_answers( 1000 * $qty ) );
		$this->assertSame( 'order_paid', TWTK_Gateway_Square::handle_return( TWTK_Orders::get( $o['order'] ) ) );
		return $o;
	}

	private function statuses( int $order_id ): array {
		return array_map(
			static function ( $t ) {
				return $t['status'];
			},
			TWTK_Tickets::get_by_order( $order_id )
		);
	}

	private function event( string $type, array $object ): array {
		return array(
			'type'     => $type,
			'event_id' => 'EV-' . $type . '-' . mt_rand(),
			'data'     => array( 'object' => $object ),
		);
	}

	// ---- Payment link ------------------------------------------------------------------------

	public function test_link_request_never_looks_like_a_planit_featured_payment() {
		$order = array(
			'id'          => 77,
			'event_id'    => 10,
			'currency'    => 'usd',
			'total_minor' => 2500,
			'order_key'   => 'abcdefgh12345678',
			'buyer_email' => 'pat@example.com',
		);
		$items = array(
			array( 'unit_price_minor' => 1000, 'qty' => 2, 'name_snapshot' => 'General' ),
			array( 'unit_price_minor' => 500, 'qty' => 1, 'name_snapshot' => 'T-shirt' ),
			array( 'unit_price_minor' => 0, 'qty' => 1, 'name_snapshot' => 'Free sticker' ),
		);
		$p     = TWTK_Gateway_Square::build_link_params( $order, $items, 'Trail Ride', 'https://example.test/r' );

		$this->assertSame( 'twtk-77', $p['order']['reference_id'] );
		$this->assertSame( 0, (int) $p['order']['reference_id'], 'A numeric reference would read as a PlanIt event ID.' );
		$this->assertSame( 'LOC12345', $p['order']['location_id'] );
		$this->assertCount( 2, $p['order']['line_items'], 'The free line is not sent to Square.' );
		$this->assertSame( '2', $p['order']['line_items'][0]['quantity'] );
		$this->assertSame( 1000, $p['order']['line_items'][0]['base_price_money']['amount'] );
		$this->assertSame( 'USD', $p['order']['line_items'][0]['base_price_money']['currency'] );
		$this->assertSame( 'https://example.test/r', $p['checkout_options']['redirect_url'] );
		$this->assertSame( 'pat@example.com', $p['pre_populated_data']['buyer_email'] );
		$this->assertLessThanOrEqual( 192, strlen( $p['idempotency_key'] ) );
	}

	public function test_lines_that_do_not_add_up_become_one_line_for_the_total() {
		$order = array( 'id' => 5, 'event_id' => 10, 'currency' => 'usd', 'total_minor' => 1800, 'order_key' => 'abcdefgh12345678' );
		$items = array( array( 'unit_price_minor' => 1000, 'qty' => 2, 'name_snapshot' => 'General' ) );
		$p     = TWTK_Gateway_Square::build_link_params( $order, $items, 'Trail Ride', 'https://example.test/r' );
		$this->assertCount( 1, $p['order']['line_items'] );
		$this->assertSame( 1800, $p['order']['line_items'][0]['base_price_money']['amount'] );
	}

	public function test_create_link_returns_the_checkout_url_and_stores_link_and_order_ids() {
		$o = $this->pending_order();
		$this->http(
			array(
				$this->ok(
					array(
						'payment_link' => array(
							'id'       => 'LINK99999',
							'order_id' => 'SQORDER9',
							'url'      => 'https://square.link/u/abc123',
						),
					)
				),
			)
		);
		$res = TWTK_Gateway_Square::create_link( TWTK_Orders::get( $o['order'] ), TWTK_Orders::get_items( $o['order'] ) );
		$this->assertSame( 'LINK99999:SQORDER9', $res['id'] );
		$this->assertSame( 'https://square.link/u/abc123', $res['url'] );
		$this->assertSame( '/v2/online-checkout/payment-links', $GLOBALS['twtk_sq_calls'][0]['path'] );
	}

	public function test_create_link_refuses_a_url_that_is_not_square() {
		$o = $this->pending_order();
		$this->http( array( $this->ok( array( 'payment_link' => array( 'id' => 'LINK99999', 'order_id' => 'SQORDER9', 'url' => 'https://evil.example/square.link' ) ) ) ) );
		$res = TWTK_Gateway_Square::create_link( TWTK_Orders::get( $o['order'] ), TWTK_Orders::get_items( $o['order'] ) );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertTrue( TWTK_Gateway_Square::is_square_url( 'https://checkout.square.site/pay/x' ) );
		$this->assertFalse( TWTK_Gateway_Square::is_square_url( 'http://square.link/u/x' ) );
		$this->assertFalse( TWTK_Gateway_Square::is_square_url( 'https://notsquare.link/u/x' ) );
	}

	public function test_checkout_refuses_square_until_it_is_configured() {
		$type = $this->make_type();
		$GLOBALS['twtk_test_options']['twtk_settings'] = array( 'gateway' => 'square' );
		TWTK_Settings::flush_cache();
		unset( $GLOBALS['twtk_test_options']['twtk_square_sandbox_token'] );
		$result = TWTK_Checkout::validate(
			array(
				'event_id' => 10,
				'items'    => array( $type => 1 ),
				'buyer'    => array( 'name' => 'A Buyer', 'email' => 'buyer@example.org' ),
			)
		);
		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'twtk_square_config', $result->get_error_code() );
	}

	public function test_currency_support_and_mode() {
		$this->assertTrue( TWTK_Gateway_Square::supports_currency( 'USD' ) );
		$this->assertFalse( TWTK_Gateway_Square::supports_currency( 'sek' ) );
		$this->assertSame( 'https://connect.squareupsandbox.com', TWTK_Gateway_Square::api_base() );
		$GLOBALS['twtk_test_options']['twec_settings']['payment_mode'] = 'live';
		$this->assertSame( 'https://connect.squareup.com', TWTK_Gateway_Square::api_base() );
		$this->assertFalse( TWTK_Gateway_Square::is_configured(), 'Only sandbox credentials are saved.' );
	}

	// ---- Return flow -------------------------------------------------------------------------

	public function test_buyer_return_asks_square_and_issues_tickets() {
		$o = $this->pending_order( 2 );
		$this->http( $this->return_answers( 2000 ) );

		$this->assertSame( 'order_paid', TWTK_Gateway_Square::handle_return( TWTK_Orders::get( $o['order'] ) ) );

		$order = TWTK_Orders::get( $o['order'] );
		$this->assertSame( 'paid', $order['status'] );
		$this->assertSame( 'PAY00001', $order['gateway_payment_id'] );
		$this->assertSame( array( 'valid', 'valid' ), $this->statuses( $o['order'] ) );
		$this->assertSame( 2, $this->counters( $o['type'] )['sold'] );
		$this->assertSame( '/v2/orders/SQORDER1', $GLOBALS['twtk_sq_calls'][0]['path'] );
		$this->assertSame( '/v2/payments/PAY00001', $GLOBALS['twtk_sq_calls'][1]['path'] );
	}

	public function test_a_return_with_no_payment_changes_nothing() {
		$o = $this->pending_order();
		$this->http( array( $this->ok( array( 'order' => array( 'id' => 'SQORDER1' ) ) ) ) );
		$this->assertSame( 'not_paid', TWTK_Gateway_Square::handle_return( TWTK_Orders::get( $o['order'] ) ) );
		$this->assertSame( 'pending', TWTK_Orders::get( $o['order'] )['status'] );
	}

	public function test_return_for_other_gateways_or_settled_orders_is_ignored() {
		$o = $this->pending_order();
		TWTK_Orders::set_gateway_session( $o['order'], 'PPORDER1', 'paypal' );
		$this->http( array() );
		$this->assertSame( 'skip', TWTK_Gateway_Square::handle_return( TWTK_Orders::get( $o['order'] ) ) );
		$this->assertCount( 0, $GLOBALS['twtk_sq_calls'] );
	}

	public function test_wrong_amount_or_currency_never_issues_tickets() {
		$o = $this->pending_order( 2 );
		$this->http( $this->return_answers( 1000 ) );
		$this->assertSame( 'mismatch', TWTK_Gateway_Square::handle_return( TWTK_Orders::get( $o['order'] ) ) );
		$this->assertSame( 'pending', TWTK_Orders::get( $o['order'] )['status'] );
		$this->assertSame( 'mismatch', TWTK_Gateway_Square::settle_payment( TWTK_Orders::get( $o['order'] ), $this->payment( 'COMPLETED', 2000, 'PAY00001', 'CAD' ) ) );
		$this->assertSame( 'pending', TWTK_Orders::get( $o['order'] )['status'] );
	}

	public function test_a_payment_for_a_different_square_order_is_skipped() {
		$o       = $this->pending_order();
		$payment = $this->payment();
		$payment['order_id'] = 'OTHERORDER';
		$this->http(
			array(
				$this->ok( array( 'order' => array( 'id' => 'SQORDER1', 'tenders' => array( array( 'payment_id' => 'PAY00001' ) ) ) ) ),
				$this->ok( array( 'payment' => $payment ) ),
			)
		);
		$this->assertSame( 'not_paid', TWTK_Gateway_Square::handle_return( TWTK_Orders::get( $o['order'] ) ) );
		$this->assertSame( 'pending', TWTK_Orders::get( $o['order'] )['status'] );
	}

	public function test_a_network_failure_leaves_the_order_pending_and_a_retry_completes_it() {
		$o = $this->pending_order();
		$this->http( array( new WP_Error( 'twtk_square_http', 'down' ) ) );
		$this->assertSame( 'verify_retry', TWTK_Gateway_Square::handle_return( TWTK_Orders::get( $o['order'] ) ) );
		$this->assertSame( 'pending', TWTK_Orders::get( $o['order'] )['status'] );
		$this->http( $this->return_answers( 1000 ) );
		$this->assertSame( 'order_paid', TWTK_Gateway_Square::handle_return( TWTK_Orders::get( $o['order'] ) ) );
	}

	// ---- Webhooks ----------------------------------------------------------------------------

	public function test_payment_completed_webhook_issues_tickets_when_the_buyer_never_came_back() {
		$o = $this->pending_order();
		$this->assertSame( 'order_paid', TWTK_Gateway_Square::handle_event( $this->event( 'payment.updated', array( 'payment' => $this->payment() ) ) ) );
		$this->assertSame( 'paid', TWTK_Orders::get( $o['order'] )['status'] );
	}

	public function test_a_replayed_payment_event_changes_nothing() {
		$o = $this->pending_order();
		$e = $this->event( 'payment.updated', array( 'payment' => $this->payment() ) );
		TWTK_Gateway_Square::handle_event( $e );
		$this->assertSame( 'order_already', TWTK_Gateway_Square::handle_event( $e ) );
		$this->assertSame( 1, $this->counters( $o['type'] )['sold'] );
	}

	public function test_a_failed_attempt_does_not_release_the_hold() {
		$o = $this->pending_order();
		$this->assertSame( 'attempt_failed', TWTK_Gateway_Square::handle_event( $this->event( 'payment.updated', array( 'payment' => $this->payment( 'FAILED' ) ) ) ) );
		$this->assertSame( 'pending', TWTK_Orders::get( $o['order'] )['status'], 'The buyer can try another card on the same link.' );
		$this->assertSame( 1, $this->counters( $o['type'] )['reserved'] );
	}

	public function test_a_pending_payment_waits() {
		$o = $this->pending_order();
		$this->assertSame( 'awaiting', TWTK_Gateway_Square::handle_event( $this->event( 'payment.updated', array( 'payment' => $this->payment( 'PENDING' ) ) ) ) );
		$this->assertSame( 'pending', TWTK_Orders::get( $o['order'] )['status'] );
	}

	public function test_payments_that_are_not_ours_are_ignored() {
		$this->pending_order();
		$other             = $this->payment();
		$other['order_id'] = 'NOTOURS99';
		$this->assertSame( 'not_ticket', TWTK_Gateway_Square::handle_event( $this->event( 'payment.updated', array( 'payment' => $other ) ) ) );
		$elsewhere                = $this->payment();
		$elsewhere['location_id'] = 'OTHERLOC';
		$this->assertSame( 'not_ticket', TWTK_Gateway_Square::handle_event( $this->event( 'payment.updated', array( 'payment' => $elsewhere ) ) ) );
		$this->assertSame( 'ignored', TWTK_Gateway_Square::handle_event( $this->event( 'customer.created', array() ) ) );
		$this->assertSame( 'ignored', TWTK_Gateway_Square::handle_event( $this->event( 'payment.updated', array() ) ) );
	}

	public function test_signature_is_the_hmac_of_url_and_raw_body() {
		$raw  = '{"event_id":"E1","type":"payment.updated","note":"caf\u00e9"}';
		$url  = 'https://example.test/wp-json/planit-tickets/v1/square-webhook';
		$key  = 'sigkey-1234567890';
		$sig  = base64_encode( hash_hmac( 'sha256', $url . $raw, $key, true ) );

		$this->assertTrue( TWTK_Gateway_Square::verify_signature( $raw, $sig, $key, array( $url ) ) );
		$this->assertTrue( TWTK_Gateway_Square::verify_signature( $raw, $sig, $key, array( 'https://other.test/x', $url ) ) );
		$this->assertFalse( TWTK_Gateway_Square::verify_signature( $raw . ' ', $sig, $key, array( $url ) ), 'A changed body fails.' );
		$this->assertFalse( TWTK_Gateway_Square::verify_signature( $raw, $sig, 'otherkey-1234567890', array( $url ) ) );
		$this->assertFalse( TWTK_Gateway_Square::verify_signature( $raw, $sig, $key, array( 'https://other.test/x' ) ) );
		$this->assertFalse( TWTK_Gateway_Square::verify_signature( $raw, '', $key, array( $url ) ) );
		$this->assertFalse( TWTK_Gateway_Square::verify_signature( $raw, $sig, '', array( $url ) ) );
		$this->assertFalse( TWTK_Gateway_Square::verify_signature( $raw, $sig, $key, array() ) );
	}

	public function test_notification_url_defaults_to_the_rest_route_and_can_be_overridden() {
		$this->assertSame( array( 'https://example.test/wp-json/planit-tickets/v1/square-webhook' ), TWTK_Gateway_Square::notification_urls() );
		$GLOBALS['twtk_test_options']['twtk_square_webhook_url'] = 'https://shop.example/?rest_route=/planit-tickets/v1/square-webhook';
		$this->assertCount( 2, TWTK_Gateway_Square::notification_urls() );
	}

	// ---- Late payment ------------------------------------------------------------------------

	public function test_late_payment_with_no_seats_is_refunded_through_square() {
		$o = $this->pending_order();
		$this->assertTrue( TWTK_Orders::end_hold( $o['order'], 'expired', 'expired' ) );
		$this->assertTrue( TWTK_Capacity::reserve( $o['type'], 5 ), 'Others buy every seat.' );
		TWTK_Capacity::commit( $o['type'], 5 );

		$this->http( array( $this->ok( array( 'refund' => array( 'id' => 'SQREFUND_LATE1', 'status' => 'PENDING' ) ) ) ) );
		$result = TWTK_Gateway_Square::handle_event( $this->event( 'payment.updated', array( 'payment' => $this->payment() ) ) );

		$this->assertSame( 'late_refunded', $result );
		$order = TWTK_Orders::get( $o['order'] );
		$this->assertSame( 'refunded', $order['status'] );
		$call = $GLOBALS['twtk_sq_calls'][0];
		$this->assertSame( '/v2/refunds', $call['path'] );
		$this->assertSame( 1000, $call['body']['amount_money']['amount'] );
		$this->assertSame( 'PAY00001', $call['body']['payment_id'] );
		$this->assertLessThanOrEqual( 45, strlen( $call['body']['idempotency_key'] ), 'Square limits idempotency keys to 45 characters.' );
		$this->assertSame( 5, $this->counters( $o['type'] )['sold'] );
	}

	// ---- Refunds -----------------------------------------------------------------------------

	private function refund_object( string $id, int $amount, string $reason = '', string $status = 'COMPLETED' ): array {
		return array(
			'id'           => $id,
			'status'       => $status,
			'payment_id'   => 'PAY00001',
			'reason'       => $reason,
			'amount_money' => array( 'amount' => $amount, 'currency' => 'USD' ),
		);
	}

	public function test_admin_refund_goes_to_square_and_its_own_event_is_not_counted_again() {
		$o = $this->paid_order( 2 );
		$this->http( array( $this->ok( array( 'refund' => array( 'id' => 'SQREFUND_A', 'status' => 'PENDING' ) ) ) ) );
		$res = TWTK_Refunds::refund( $o['order'], array( 'full' => true, 'notify' => false ) );

		$this->assertIsArray( $res );
		$this->assertSame( 2000, $res['amount_minor'] );
		$call = $GLOBALS['twtk_sq_calls'][0];
		$this->assertSame( 2000, $call['body']['amount_money']['amount'] );
		$this->assertSame( 'twtk-refund-' . $res['refund_id'], $call['body']['reason'] );
		$this->assertSame( 'refunded', TWTK_Orders::get( $o['order'] )['status'] );
		$this->assertSame( 0, $this->counters( $o['type'] )['sold'] );

		$this->assertSame( 'refund_own', TWTK_Gateway_Square::handle_event( $this->event( 'refund.updated', array( 'refund' => $this->refund_object( 'SQREFUND_A', 2000, 'twtk-refund-' . $res['refund_id'] ) ) ) ) );
		$this->assertSame( 'refund_noop', TWTK_Gateway_Square::handle_event( $this->event( 'refund.updated', array( 'refund' => $this->refund_object( 'SQREFUND_A', 2000 ) ) ) ) );
		$this->assertSame( 2000, (int) TWTK_Orders::get( $o['order'] )['refunded_minor'], 'Never counted twice.' );
		$this->assertCount( 1, TWTK_Refunds::for_order( $o['order'] ) );
	}

	public function test_square_refusing_a_refund_leaves_the_order_untouched() {
		$o = $this->paid_order( 1 );
		$this->http( array( $this->ok( array( 'errors' => array( array( 'code' => 'REFUND_AMOUNT_INVALID' ) ) ), 400 ) ) );
		$res = TWTK_Refunds::refund( $o['order'], array( 'full' => true, 'notify' => false ) );
		$this->assertInstanceOf( WP_Error::class, $res );
		$order = TWTK_Orders::get( $o['order'] );
		$this->assertSame( 'paid', $order['status'] );
		$this->assertSame( 0, (int) $order['refunded_minor'] );
		$this->assertSame( array( 'valid' ), $this->statuses( $o['order'] ) );
	}

	public function test_dashboard_refunds_apply_once_and_a_full_one_voids_everything() {
		$o = $this->paid_order( 2 );
		$this->assertSame( 'refund_partial_unmapped', TWTK_Gateway_Square::handle_event( $this->event( 'refund.created', array( 'refund' => $this->refund_object( 'SQREFUND_D1', 1000 ) ) ) ) );
		$this->assertSame( 'partially_refunded', TWTK_Orders::get( $o['order'] )['status'] );
		$this->assertSame( array( 'valid', 'valid' ), $this->statuses( $o['order'] ), 'The admin picks which ticket it covers.' );
		$this->assertSame( 'refund_noop', TWTK_Gateway_Square::handle_event( $this->event( 'refund.updated', array( 'refund' => $this->refund_object( 'SQREFUND_D1', 1000 ) ) ) ), 'Same refund twice.' );
		$this->assertSame( 'refund_refunded', TWTK_Gateway_Square::handle_event( $this->event( 'refund.created', array( 'refund' => $this->refund_object( 'SQREFUND_D2', 1000 ) ) ) ) );
		$this->assertSame( 'refunded', TWTK_Orders::get( $o['order'] )['status'] );
		$this->assertSame( array( 'refunded', 'refunded' ), $this->statuses( $o['order'] ) );
	}

	public function test_pending_or_unmatched_refund_events_do_nothing() {
		$o = $this->paid_order( 1 );
		$this->assertSame( 'refund_noop', TWTK_Gateway_Square::handle_event( $this->event( 'refund.created', array( 'refund' => $this->refund_object( 'SQREFUND_P', 1000, '', 'PENDING' ) ) ) ) );
		$unknown               = $this->refund_object( 'SQREFUND_U', 1000 );
		$unknown['payment_id'] = 'NOTOURS';
		$this->assertSame( 'refund_no_order', TWTK_Gateway_Square::handle_event( $this->event( 'refund.created', array( 'refund' => $unknown ) ) ) );
		$wrong                         = $this->refund_object( 'SQREFUND_C', 1000 );
		$wrong['amount_money']['currency'] = 'CAD';
		$this->assertSame( 'refund_noop', TWTK_Gateway_Square::handle_event( $this->event( 'refund.created', array( 'refund' => $wrong ) ) ) );
		$this->assertSame( 0, (int) TWTK_Orders::get( $o['order'] )['refunded_minor'] );
	}

	// ---- Disputes ----------------------------------------------------------------------------

	private function dispute( string $state ): array {
		return array(
			'dispute_id'       => 'SQD-1',
			'state'            => $state,
			'disputed_payment' => array( 'payment_id' => 'PAY00001' ),
		);
	}

	public function test_dispute_disables_tickets_and_winning_restores_them() {
		$o = $this->paid_order( 2 );
		$this->assertSame( 'dispute_disputed', TWTK_Gateway_Square::handle_event( $this->event( 'dispute.created', array( 'dispute' => $this->dispute( 'INQUIRY_EVIDENCE_REQUIRED' ) ) ) ) );
		$this->assertSame( array( 'disputed', 'disputed' ), $this->statuses( $o['order'] ) );
		$this->assertSame( 'dispute_noop', TWTK_Gateway_Square::handle_event( $this->event( 'dispute.state.changed', array( 'dispute' => $this->dispute( 'PROCESSING' ) ) ) ), 'An intermediate state changes nothing.' );
		$this->assertSame( 'dispute_closed_restored', TWTK_Gateway_Square::handle_event( $this->event( 'dispute.state.changed', array( 'dispute' => $this->dispute( 'WON' ) ) ) ) );
		$this->assertSame( 'paid', TWTK_Orders::get( $o['order'] )['status'] );
		$this->assertSame( array( 'valid', 'valid' ), $this->statuses( $o['order'] ) );
	}

	public function test_losing_a_dispute_voids_the_tickets_and_releases_the_seats() {
		$o = $this->paid_order( 2 );
		TWTK_Gateway_Square::handle_event( $this->event( 'dispute.created', array( 'dispute' => $this->dispute( 'EVIDENCE_REQUIRED' ) ) ) );
		$this->assertSame( 'dispute_closed_lost', TWTK_Gateway_Square::handle_event( $this->event( 'dispute.state.changed', array( 'dispute' => $this->dispute( 'LOST' ) ) ) ) );
		$this->assertSame( array( 'void', 'void' ), $this->statuses( $o['order'] ) );
		$this->assertSame( 0, $this->counters( $o['type'] )['sold'] );
		$this->assertSame( 'not_ticket', TWTK_Gateway_Square::handle_event( $this->event( 'dispute.created', array( 'dispute' => array() ) ) ) );
		$this->assertSame( 'lost', TWTK_Gateway_Square::dispute_outcome( 'ACCEPTED' ) );
		$this->assertSame( '', TWTK_Gateway_Square::dispute_outcome( 'REPRESENTED' ) );
	}

	// ---- Cancel and expiry -------------------------------------------------------------------

	public function test_cancelling_closes_the_square_link_and_releases_the_hold() {
		$o = $this->pending_order( 2 );
		$this->http( array( $this->ok( array() ) ) );
		$this->assertTrue( TWTK_Checkout::cancel_pending( TWTK_Orders::get( $o['order'] ) ) );
		$this->assertSame( 'cancelled', TWTK_Orders::get( $o['order'] )['status'] );
		$this->assertSame( 0, $this->counters( $o['type'] )['reserved'] );
		$this->assertSame( 'DELETE', $GLOBALS['twtk_sq_calls'][0]['method'] );
		$this->assertSame( '/v2/online-checkout/payment-links/LINK12345', $GLOBALS['twtk_sq_calls'][0]['path'] );
	}

	public function test_cancelling_still_releases_the_hold_when_square_cannot_be_reached() {
		$o = $this->pending_order();
		$this->http( array( new WP_Error( 'twtk_square_http', 'down' ) ) );
		$this->assertTrue( TWTK_Checkout::cancel_pending( TWTK_Orders::get( $o['order'] ) ) );
		$this->assertSame( 'cancelled', TWTK_Orders::get( $o['order'] )['status'] );
	}

	public function test_session_ids_split_and_orders_are_found_by_square_order() {
		$this->assertSame( array( 'link' => 'LINK12345', 'order' => 'SQORDER1' ), TWTK_Gateway_Square::split_session( 'LINK12345:SQORDER1' ) );
		$this->assertSame( array( 'link' => '', 'order' => '' ), TWTK_Gateway_Square::split_session( 'garbage' ) );
		$o = $this->pending_order();
		$this->assertSame( $o['order'], (int) TWTK_Gateway_Square::order_by_square_order( 'SQORDER1' )['id'] );
		$this->assertNull( TWTK_Gateway_Square::order_by_square_order( 'ORDER1' ), 'A suffix of another ID is not a match.' );
		$this->assertNull( TWTK_Gateway_Square::order_by_square_order( '' ) );
	}
}
