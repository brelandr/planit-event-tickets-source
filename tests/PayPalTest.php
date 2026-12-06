<?php
/**
 * PayPal Orders v2: order creation, capture, webhooks, refunds, disputes (M4, R-039, acceptance tests 1-7 with PayPal).
 */
class PayPalTest extends TWTK_DB_Test_Case {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['twtk_test_mails']   = array();
		$GLOBALS['twtk_test_calls']   = array();
		$GLOBALS['twtk_pp_calls']     = array();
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
		$GLOBALS['twtk_test_options']['twec_settings'] = array(
			'payment_mode'              => 'test',
			'paypal_test_client_id'     => 'client-id',
			'paypal_test_client_secret' => 'client-secret',
			'stripe_currency'           => 'usd',
		);
	}

	protected function tearDown(): void {
		$GLOBALS['twtk_test_filters'] = array();
		parent::tearDown();
	}

	/**
	 * Answer PayPal API calls from a queue and record every call.
	 *
	 * @param array<int,mixed> $responses Each: array{code,body} or WP_Error.
	 */
	private function http( array $responses ): void {
		$GLOBALS['twtk_pp_calls'] = array();
		$queue                    = $responses;
		$GLOBALS['twtk_test_filters']['twtk_paypal_pre_request'] = array(
			static function ( $pre, $method, $path, $body, $headers = array() ) use ( &$queue ) {
				$GLOBALS['twtk_pp_calls'][] = array(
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

	private function ok( array $body, int $code = 201 ): array {
		return array(
			'code' => $code,
			'body' => $body,
		);
	}

	private function pp_error( int $code, string $issue ): array {
		return array(
			'code' => $code,
			'body' => array(
				'name'    => 'UNPROCESSABLE_ENTITY',
				'details' => array( array( 'issue' => $issue ) ),
			),
		);
	}

	/**
	 * A pending PayPal order holding $qty $10 seats.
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
				'gateway'          => 'paypal',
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
		TWTK_Orders::set_gateway_session( $order_id, 'PPORDER1', 'paypal' );
		return array(
			'order' => $order_id,
			'type'  => $type_id,
		);
	}

	private function capture( int $order_id, string $status = 'COMPLETED', string $value = '10.00', string $id = 'CAP00001', string $currency = 'USD' ): array {
		return array(
			'id'                 => $id,
			'status'             => $status,
			'custom_id'          => 'twtk-' . $order_id,
			'amount'             => array(
				'currency_code' => $currency,
				'value'         => $value,
			),
			'supplementary_data' => array( 'related_ids' => array( 'order_id' => 'PPORDER1' ) ),
		);
	}

	private function paypal_order_body( int $order_id, string $status = 'COMPLETED', string $value = '10.00' ): array {
		return array(
			'id'             => 'PPORDER1',
			'status'         => 'COMPLETED',
			'purchase_units' => array(
				array(
					'custom_id' => 'twtk-' . $order_id,
					'payments'  => array( 'captures' => array( $this->capture( $order_id, $status, $value ) ) ),
				),
			),
		);
	}

	/** A paid PayPal order (settled through the return flow). */
	private function paid_order( int $qty = 2 ): array {
		$o = $this->pending_order( $qty );
		$this->http( array( $this->ok( $this->paper( $o['order'], $qty ) ) ) );
		$this->assertSame( 'order_paid', TWTK_Gateway_PayPal::handle_return( TWTK_Orders::get( $o['order'] ), 'PPORDER1' ) );
		return $o;
	}

	private function paper( int $order_id, int $qty ): array {
		return $this->paypal_order_body( $order_id, 'COMPLETED', number_format( 10 * $qty, 2, '.', '' ) );
	}

	private function statuses( int $order_id ): array {
		return array_map(
			static function ( $t ) {
				return $t['status'];
			},
			TWTK_Tickets::get_by_order( $order_id )
		);
	}

	private function refund_resource( string $id, string $value, ?string $custom = null, string $status = 'COMPLETED' ): array {
		$r = array(
			'id'     => $id,
			'status' => $status,
			'amount' => array(
				'currency_code' => 'USD',
				'value'         => $value,
			),
			'links'  => array(
				array(
					'rel'  => 'self',
					'href' => 'https://api.sandbox.paypal.com/v2/payments/refunds/' . $id,
				),
				array(
					'rel'  => 'up',
					'href' => 'https://api.sandbox.paypal.com/v2/payments/captures/CAP00001',
				),
			),
		);
		if ( null !== $custom ) {
			$r['custom_id'] = $custom;
		}
		return $r;
	}

	// ---- Request body (R-032) ----------------------------------------------------------------

	public function test_order_request_never_looks_like_a_planit_featured_payment() {
		$order = array(
			'id'          => 77,
			'event_id'    => 10,
			'currency'    => 'usd',
			'total_minor' => 2500,
			'order_key'   => 'abcdefgh12345678',
		);
		$items = array(
			array(
				'unit_price_minor' => 1000,
				'qty'              => 2,
				'name_snapshot'    => 'General',
			),
			array(
				'unit_price_minor' => 500,
				'qty'              => 1,
				'name_snapshot'    => 'T-shirt',
			),
			array(
				'unit_price_minor' => 0,
				'qty'              => 1,
				'name_snapshot'    => 'Free sticker',
			),
		);
		$p    = TWTK_Gateway_PayPal::build_order_params( $order, $items, 'Trail Ride', 'https://example.test/r', 'https://example.test/c' );
		$unit = $p['purchase_units'][0];

		$this->assertSame( 'CAPTURE', $p['intent'] );
		$this->assertSame( 'twtk-77', $unit['custom_id'] );
		$this->assertSame( 0, (int) $unit['custom_id'], 'A numeric custom_id would read as a PlanIt event ID.' );
		$this->assertStringStartsWith( 'twtk-77-', $unit['invoice_id'] );
		$this->assertDoesNotMatchRegularExpression( '/^twec-/', $unit['invoice_id'] );
		$this->assertSame( '25.00', $unit['amount']['value'] );
		$this->assertSame( 'USD', $unit['amount']['currency_code'] );
		$this->assertSame( '25.00', $unit['amount']['breakdown']['item_total']['value'] );
		$this->assertCount( 2, $unit['items'], 'The free line is not sent to PayPal.' );
		$this->assertSame( '2', $unit['items'][0]['quantity'] );
		$this->assertSame( '10.00', $unit['items'][0]['unit_amount']['value'] );
		$exp = $p['payment_source']['paypal']['experience_context'];
		$this->assertSame( 'https://example.test/r', $exp['return_url'] );
		$this->assertSame( 'https://example.test/c', $exp['cancel_url'] );
		$this->assertSame( 'NO_SHIPPING', $exp['shipping_preference'] );
	}

	public function test_items_are_left_out_when_they_do_not_add_up_to_the_total() {
		$order = array(
			'id'          => 1,
			'event_id'    => 10,
			'currency'    => 'usd',
			'total_minor' => 999,
			'order_key'   => 'abcdefgh12345678',
		);
		$items = array(
			array(
				'unit_price_minor' => 1000,
				'qty'              => 1,
				'name_snapshot'    => 'General',
			),
		);
		$unit = TWTK_Gateway_PayPal::build_order_params( $order, $items, 'X', 'r', 'c' )['purchase_units'][0];
		$this->assertArrayNotHasKey( 'items', $unit );
		$this->assertArrayNotHasKey( 'breakdown', $unit['amount'] );
		$this->assertSame( '9.99', $unit['amount']['value'], 'The order total is what is charged.' );
	}

	public function test_zero_decimal_currency_has_no_fraction() {
		$order = array(
			'id'          => 1,
			'event_id'    => 10,
			'currency'    => 'jpy',
			'total_minor' => 1500,
			'order_key'   => 'abcdefgh12345678',
		);
		$unit = TWTK_Gateway_PayPal::build_order_params( $order, array(), 'X', 'r', 'c' )['purchase_units'][0];
		$this->assertSame( '1500', $unit['amount']['value'] );
		$this->assertSame( 'JPY', $unit['amount']['currency_code'] );
	}

	public function test_currencies_paypal_and_stripe_disagree_about_are_refused() {
		$this->assertTrue( TWTK_Gateway_PayPal::supports_currency( 'usd' ) );
		$this->assertTrue( TWTK_Gateway_PayPal::supports_currency( 'JPY' ) );
		$this->assertFalse( TWTK_Gateway_PayPal::supports_currency( 'huf' ), 'PayPal treats HUF as whole units; Stripe settings as two decimals.' );
		$this->assertFalse( TWTK_Gateway_PayPal::supports_currency( 'twd' ) );
		$this->assertFalse( TWTK_Gateway_PayPal::supports_currency( 'kwd' ) );
	}

	public function test_order_ids_are_read_only_from_our_custom_id() {
		$this->assertSame( 42, TWTK_Gateway_PayPal::order_id_from_custom_id( 'twtk-42' ) );
		$this->assertSame( 0, TWTK_Gateway_PayPal::order_id_from_custom_id( '10' ), 'A PlanIt featured-listing payment.' );
		$this->assertSame( 0, TWTK_Gateway_PayPal::order_id_from_custom_id( 'twec-10' ) );
		$this->assertSame( 0, TWTK_Gateway_PayPal::order_id_from_custom_id( 'twtk-42; DROP' ) );
		$this->assertSame( 0, TWTK_Gateway_PayPal::order_id_from_custom_id( null ) );
	}

	// ---- Creating the PayPal order -----------------------------------------------------------

	public function test_create_order_returns_the_approval_link() {
		$o = $this->pending_order();
		$this->http(
			array(
				$this->ok(
					array(
						'id'    => 'PPNEW123',
						'links' => array(
							array(
								'rel'  => 'self',
								'href' => 'https://api.sandbox.paypal.com/v2/checkout/orders/PPNEW123',
							),
							array(
								'rel'  => 'payer-action',
								'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=PPNEW123',
							),
						),
					)
				),
			)
		);
		$order  = TWTK_Orders::get( $o['order'] );
		$result = TWTK_Gateway_PayPal::create_order( $order, TWTK_Orders::get_items( $o['order'] ) );

		$this->assertSame( 'PPNEW123', $result['id'] );
		$this->assertSame( 'https://www.sandbox.paypal.com/checkoutnow?token=PPNEW123', $result['url'] );
		$call = $GLOBALS['twtk_pp_calls'][0];
		$this->assertSame( '/v2/checkout/orders', $call['path'] );
		$this->assertSame( 'twtk_order_' . $o['order'] . '_' . substr( $order['order_key'], 0, 8 ), $call['headers']['PayPal-Request-Id'], 'A retry reuses the key, so PayPal cannot create two orders.' );
		$this->assertSame( 'twtk-' . $o['order'], $call['body']['purchase_units'][0]['custom_id'] );
	}

	public function test_create_order_refuses_an_approval_link_that_is_not_paypal() {
		$o = $this->pending_order();
		$this->http(
			array(
				$this->ok(
					array(
						'id'    => 'PPNEW123',
						'links' => array(
							array(
								'rel'  => 'payer-action',
								'href' => 'https://evil.example/paypal.com',
							),
						),
					)
				),
			)
		);
		$result = TWTK_Gateway_PayPal::create_order( TWTK_Orders::get( $o['order'] ), TWTK_Orders::get_items( $o['order'] ) );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertFalse( TWTK_Gateway_PayPal::is_paypal_url( 'https://paypal.com.evil.example/x' ) );
		$this->assertFalse( TWTK_Gateway_PayPal::is_paypal_url( 'http://www.paypal.com/x' ) );
		$this->assertTrue( TWTK_Gateway_PayPal::is_paypal_url( 'https://www.paypal.com/checkoutnow?token=X' ) );
	}

	public function test_checkout_refuses_paypal_until_it_is_configured() {
		$type = $this->make_type();
		$GLOBALS['twtk_test_options']['twtk_settings'] = array( 'gateway' => 'paypal' );
		TWTK_Settings::flush_cache();
		unset( $GLOBALS['twtk_test_options']['twec_settings']['paypal_test_client_secret'] );

		$result = TWTK_Checkout::validate(
			array(
				'event_id' => 10,
				'items'    => array( $type => 1 ),
				'buyer'    => array(
					'name'  => 'A Buyer',
					'email' => 'buyer@example.org',
				),
			)
		);
		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'twtk_paypal_config', $result->get_error_code() );
	}

	// ---- Return flow and capture -------------------------------------------------------------

	public function test_buyer_return_captures_and_issues_tickets() {
		$o = $this->pending_order( 2 );
		$this->http( array( $this->ok( $this->paper( $o['order'], 2 ) ) ) );

		$this->assertSame( 'order_paid', TWTK_Gateway_PayPal::handle_return( TWTK_Orders::get( $o['order'] ), 'PPORDER1' ) );

		$order = TWTK_Orders::get( $o['order'] );
		$this->assertSame( 'paid', $order['status'] );
		$this->assertSame( 'CAP00001', $order['gateway_payment_id'] );
		$this->assertSame( 'paypal', $order['gateway'] );
		$this->assertSame( array( 'valid', 'valid' ), $this->statuses( $o['order'] ) );
		$this->assertSame( 2, $this->counters( $o['type'] )['sold'] );
		$this->assertSame( 'POST', $GLOBALS['twtk_pp_calls'][0]['method'] );
		$this->assertSame( '/v2/checkout/orders/PPORDER1/capture', $GLOBALS['twtk_pp_calls'][0]['path'] );
		$this->assertSame( 'twtk_cap_' . $o['order'], $GLOBALS['twtk_pp_calls'][0]['headers']['PayPal-Request-Id'] );
	}

	public function test_a_forged_return_url_captures_nothing() {
		$o = $this->pending_order();
		$this->http( array() );
		$this->assertSame( 'skip', TWTK_Gateway_PayPal::handle_return( TWTK_Orders::get( $o['order'] ), 'SOMEONEELSE' ), 'The token must be the PayPal order we created.' );
		$this->assertSame( 'skip', TWTK_Gateway_PayPal::handle_return( TWTK_Orders::get( $o['order'] ), '' ) );
		$this->assertCount( 0, $GLOBALS['twtk_pp_calls'] );
		$this->assertSame( 'pending', TWTK_Orders::get( $o['order'] )['status'] );
	}

	public function test_return_for_a_stripe_order_is_ignored() {
		$o = $this->pending_order();
		TWTK_Orders::set_gateway_session( $o['order'], 'PPORDER1', 'stripe' );
		$this->http( array() );
		$this->assertSame( 'skip', TWTK_Gateway_PayPal::handle_return( TWTK_Orders::get( $o['order'] ), 'PPORDER1' ) );
		$this->assertCount( 0, $GLOBALS['twtk_pp_calls'] );
	}

	public function test_wrong_amount_or_currency_never_issues_tickets() {
		$o = $this->pending_order( 2 );
		$this->http( array( $this->ok( $this->paypal_order_body( $o['order'], 'COMPLETED', '1.00' ) ) ) );
		$this->assertSame( 'mismatch', TWTK_Gateway_PayPal::handle_return( TWTK_Orders::get( $o['order'] ), 'PPORDER1' ) );
		$order = TWTK_Orders::get( $o['order'] );
		$this->assertSame( 'pending', $order['status'] );
		$this->assertSame( 'CAP00001', $order['gateway_payment_id'], 'Kept so the money can be found and refunded.' );
		$this->assertNotContains( 'valid', $this->statuses( $o['order'] ), 'No ticket becomes valid.' );

		$o2   = $this->pending_order( 1 );
		$body = $this->paypal_order_body( $o2['order'] );
		$body['purchase_units'][0]['payments']['captures'][0]['amount']['currency_code'] = 'EUR';
		$this->http( array( $this->ok( $body ) ) );
		$this->assertSame( 'mismatch', TWTK_Gateway_PayPal::handle_return( TWTK_Orders::get( $o2['order'] ), 'PPORDER1' ) );
	}

	public function test_declined_payment_releases_the_hold() {
		$o = $this->pending_order( 2 );
		$this->http( array( $this->pp_error( 422, 'INSTRUMENT_DECLINED' ) ) );
		$this->assertSame( 'declined', TWTK_Gateway_PayPal::handle_return( TWTK_Orders::get( $o['order'] ), 'PPORDER1' ) );
		$this->assertSame( 'failed', TWTK_Orders::get( $o['order'] )['status'] );
		$this->assertSame( 0, $this->counters( $o['type'] )['reserved'] );
	}

	public function test_a_network_failure_leaves_the_order_pending_and_a_retry_completes_it() {
		$o = $this->pending_order();
		$this->http( array( new WP_Error( 'twtk_paypal_http', 'down' ) ) );
		$this->assertSame( 'capture_retry', TWTK_Gateway_PayPal::handle_return( TWTK_Orders::get( $o['order'] ), 'PPORDER1' ) );
		$this->assertSame( 'pending', TWTK_Orders::get( $o['order'] )['status'] );
		$this->assertSame( 1, $this->counters( $o['type'] )['reserved'], 'The seat is still held.' );

		$this->http( array( $this->ok( $this->paypal_order_body( $o['order'] ) ) ) );
		$this->assertSame( 'order_paid', TWTK_Gateway_PayPal::handle_return( TWTK_Orders::get( $o['order'] ), 'PPORDER1' ) );
	}

	public function test_already_captured_is_read_back_instead_of_charged_again() {
		$o = $this->pending_order();
		$this->http(
			array(
				$this->pp_error( 422, 'ORDER_ALREADY_CAPTURED' ),
				$this->ok( $this->paypal_order_body( $o['order'] ), 200 ),
			)
		);
		$this->assertSame( 'order_paid', TWTK_Gateway_PayPal::handle_return( TWTK_Orders::get( $o['order'] ), 'PPORDER1' ) );
		$this->assertSame( 'GET', $GLOBALS['twtk_pp_calls'][1]['method'] );
		$this->assertSame( '/v2/checkout/orders/PPORDER1', $GLOBALS['twtk_pp_calls'][1]['path'] );
	}

	public function test_a_pending_capture_waits_then_the_webhook_completes_it() {
		$o = $this->pending_order();
		$this->http( array( $this->ok( $this->paypal_order_body( $o['order'], 'PENDING' ) ) ) );
		$this->assertSame( 'awaiting', TWTK_Gateway_PayPal::handle_return( TWTK_Orders::get( $o['order'] ), 'PPORDER1' ) );
		$this->assertSame( 'pending', TWTK_Orders::get( $o['order'] )['status'] );

		$result = TWTK_Gateway_PayPal::handle_event(
			array(
				'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
				'resource'   => $this->capture( $o['order'] ),
			)
		);
		$this->assertSame( 'order_paid', $result );
		$this->assertSame( 'paid', TWTK_Orders::get( $o['order'] )['status'] );
	}

	// ---- Webhooks ----------------------------------------------------------------------------

	public function test_approved_webhook_captures_when_the_buyer_never_came_back() {
		$o = $this->pending_order();
		$this->http( array( $this->ok( $this->paypal_order_body( $o['order'] ) ) ) );
		$result = TWTK_Gateway_PayPal::handle_event(
			array(
				'event_type' => 'CHECKOUT.ORDER.APPROVED',
				'resource'   => array(
					'id'             => 'PPORDER1',
					'purchase_units' => array( array( 'custom_id' => 'twtk-' . $o['order'] ) ),
				),
			)
		);
		$this->assertSame( 'order_paid', $result );
		$this->assertSame( 'paid', TWTK_Orders::get( $o['order'] )['status'] );
	}

	public function test_approved_webhook_never_captures_for_an_order_that_lost_its_seats() {
		$o = $this->pending_order();
		$this->assertTrue( TWTK_Orders::end_hold( $o['order'], 'cancelled', 'cancelled' ) );
		$this->http( array() );
		$result = TWTK_Gateway_PayPal::handle_event(
			array(
				'event_type' => 'CHECKOUT.ORDER.APPROVED',
				'resource'   => array(
					'id'             => 'PPORDER1',
					'purchase_units' => array( array( 'custom_id' => 'twtk-' . $o['order'] ) ),
				),
			)
		);
		$this->assertSame( 'no_change', $result );
		$this->assertCount( 0, $GLOBALS['twtk_pp_calls'], 'No money is taken for a cancelled hold.' );
	}

	public function test_approved_webhook_asks_paypal_to_retry_when_capture_cannot_be_confirmed() {
		$o = $this->pending_order();
		$this->http( array( $this->pp_error( 500, 'INTERNAL_SERVICE_ERROR' ) ) );
		$result = TWTK_Gateway_PayPal::handle_event(
			array(
				'event_type' => 'CHECKOUT.ORDER.APPROVED',
				'resource'   => array(
					'id'             => 'PPORDER1',
					'purchase_units' => array( array( 'custom_id' => 'twtk-' . $o['order'] ) ),
				),
			)
		);
		$this->assertSame( '_retry', substr( $result, -6 ), 'Ends in _retry so the webhook answers 500 and PayPal redelivers.' );
	}

	public function test_capture_completed_replay_changes_nothing() {
		$o     = $this->paid_order( 1 );
		$event = array(
			'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
			'resource'   => $this->capture( $o['order'] ),
		);
		$this->assertSame( 'order_already', TWTK_Gateway_PayPal::handle_event( $event ) );
		$this->assertSame( 1, $this->counters( $o['type'] )['sold'] );
	}

	public function test_captures_that_are_not_ours_are_ignored() {
		$this->assertSame(
			'not_ticket',
			TWTK_Gateway_PayPal::handle_event(
				array(
					'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
					'resource'   => array(
						'id'        => 'PLANITCAP',
						'status'    => 'COMPLETED',
						'custom_id' => '10',
						'amount'    => array(
							'currency_code' => 'USD',
							'value'         => '25.00',
						),
					),
				)
			),
			'PlanIt featured-listing payments (custom_id = event ID) are none of our business.'
		);
		$o = $this->pending_order();
		$c = $this->capture( $o['order'] );
		$c['supplementary_data']['related_ids']['order_id'] = 'SOMEOTHERORDER';
		$this->assertSame( 'not_ticket', TWTK_Gateway_PayPal::handle_event( array( 'event_type' => 'PAYMENT.CAPTURE.COMPLETED', 'resource' => $c ) ) );
		$this->assertSame( 'ignored', TWTK_Gateway_PayPal::handle_event( array( 'event_type' => 'BILLING.SUBSCRIPTION.CREATED', 'resource' => array() ) ) );
		$this->assertSame( 'pending', TWTK_Orders::get( $o['order'] )['status'] );
	}

	public function test_denied_capture_releases_the_hold() {
		$o = $this->pending_order();
		$this->assertSame(
			'released',
			TWTK_Gateway_PayPal::handle_event(
				array(
					'event_type' => 'PAYMENT.CAPTURE.DENIED',
					'resource'   => $this->capture( $o['order'], 'DENIED' ),
				)
			)
		);
		$this->assertSame( 'failed', TWTK_Orders::get( $o['order'] )['status'] );
	}

	public function test_webhook_signature_is_verified_by_paypal_with_the_raw_body() {
		$raw     = '{"id":"WH-1","event_type":"PAYMENT.CAPTURE.COMPLETED","resource":{"amount":{"value":"10.00"},"note":"caf\u00e9 \/ slash"}}';
		$headers = array(
			'id'        => 'tx-1',
			'time'      => '2026-12-05T10:00:00Z',
			'sig'       => 'SIG',
			'cert_url'  => 'https://api.paypal.com/cert.pem',
			'auth_algo' => 'SHA256withRSA',
		);
		$this->http( array( $this->ok( array( 'verification_status' => 'SUCCESS' ), 200 ) ) );
		$this->assertTrue( TWTK_Gateway_PayPal::verify_webhook( $headers, $raw, 'WEBHOOKID123' ) );
		$sent = $GLOBALS['twtk_pp_calls'][0];
		$this->assertSame( '/v1/notifications/verify-webhook-signature', $sent['path'] );
		$this->assertStringContainsString( '"webhook_event":' . $raw . '}', $sent['body'], 'Embedded byte for byte; re-encoding could break the signature.' );
		$this->assertStringContainsString( '"webhook_id":"WEBHOOKID123"', $sent['body'] );

		$this->http( array( $this->ok( array( 'verification_status' => 'FAILURE' ), 200 ) ) );
		$this->assertFalse( TWTK_Gateway_PayPal::verify_webhook( $headers, $raw, 'WEBHOOKID123' ) );

		$this->http( array() );
		$headers['sig'] = '';
		$this->assertFalse( TWTK_Gateway_PayPal::verify_webhook( $headers, $raw, 'WEBHOOKID123' ), 'A missing header fails without asking PayPal.' );
		$headers['sig'] = 'SIG';
		$this->assertFalse( TWTK_Gateway_PayPal::verify_webhook( $headers, $raw, '' ), 'No webhook ID configured.' );
		$this->assertFalse( TWTK_Gateway_PayPal::verify_webhook( $headers, 'not json', 'WEBHOOKID123' ) );
		$this->assertCount( 0, $GLOBALS['twtk_pp_calls'] );
	}

	// ---- Late payment ------------------------------------------------------------------------

	public function test_late_payment_with_no_seats_is_refunded_through_paypal() {
		$o = $this->pending_order();
		$this->assertTrue( TWTK_Orders::end_hold( $o['order'], 'expired', 'expired' ) );
		$this->assertTrue( TWTK_Capacity::reserve( $o['type'], 5 ), 'Others buy every seat.' );
		TWTK_Capacity::commit( $o['type'], 5 );

		$this->http( array( $this->ok( array( 'id' => 'REFUND_LATE1', 'status' => 'COMPLETED' ) ) ) );
		$result = TWTK_Gateway_PayPal::handle_event(
			array(
				'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
				'resource'   => $this->capture( $o['order'], 'COMPLETED', '10.00', 'CAPLATE' ),
			)
		);

		$this->assertSame( 'late_refunded', $result );
		$order = TWTK_Orders::get( $o['order'] );
		$this->assertSame( 'refunded', $order['status'] );
		$this->assertSame( 'CAPLATE', $order['gateway_payment_id'] );
		$call = $GLOBALS['twtk_pp_calls'][0];
		$this->assertSame( '/v2/payments/captures/CAPLATE/refund', $call['path'] );
		$this->assertSame( '10.00', $call['body']['amount']['value'] );
		$this->assertSame( 'USD', $call['body']['amount']['currency_code'] );
		$this->assertSame( 'twtk_refund_late_' . $o['order'], $call['headers']['PayPal-Request-Id'], 'One late refund per order, so a retry cannot refund twice.' );
		$this->assertStringStartsWith( 'twtk-refund-', $call['body']['custom_id'] );
		$this->assertSame( 5, $this->counters( $o['type'] )['sold'], 'The other buyers keep their seats.' );
	}

	// ---- Refunds -----------------------------------------------------------------------------

	public function test_admin_refund_goes_to_paypal_and_its_own_webhook_is_not_counted_again() {
		$o = $this->paid_order( 2 );
		$this->http( array( $this->ok( array( 'id' => 'REFUND_A', 'status' => 'COMPLETED' ) ) ) );
		$res = TWTK_Refunds::refund( $o['order'], array( 'full' => true, 'notify' => false ) );

		$this->assertIsArray( $res );
		$this->assertSame( 2000, $res['amount_minor'] );
		$call = $GLOBALS['twtk_pp_calls'][0];
		$this->assertSame( '/v2/payments/captures/CAP00001/refund', $call['path'] );
		$this->assertSame( '20.00', $call['body']['amount']['value'] );
		$this->assertSame( 'twtk-refund-' . $res['refund_id'], $call['body']['custom_id'] );
		$this->assertSame( 'twtk_refund_' . $res['refund_id'], $call['headers']['PayPal-Request-Id'] );
		$this->assertSame( 'refunded', TWTK_Orders::get( $o['order'] )['status'] );
		$this->assertSame( 0, $this->counters( $o['type'] )['sold'] );

		// PayPal then tells us about the refund we just made: by custom_id and by ID, both are recognised.
		$this->assertSame( 'own', TWTK_Refunds::reconcile_paypal_refund( $this->refund_resource( 'REFUND_A', '20.00', 'twtk-refund-' . $res['refund_id'] ) ) );
		$this->assertSame( 'noop', TWTK_Refunds::reconcile_paypal_refund( $this->refund_resource( 'REFUND_A', '20.00' ) ) );
		$this->assertSame( 2000, (int) TWTK_Orders::get( $o['order'] )['refunded_minor'], 'Never counted twice.' );
		$this->assertCount( 1, TWTK_Refunds::for_order( $o['order'] ) );
	}

	public function test_paypal_refusing_a_refund_leaves_the_order_untouched() {
		$o = $this->paid_order( 1 );
		$this->http( array( $this->pp_error( 422, 'CAPTURE_FULLY_REFUNDED' ) ) );
		$res = TWTK_Refunds::refund( $o['order'], array( 'full' => true, 'notify' => false ) );
		$this->assertInstanceOf( WP_Error::class, $res );
		$order = TWTK_Orders::get( $o['order'] );
		$this->assertSame( 'paid', $order['status'] );
		$this->assertSame( 0, (int) $order['refunded_minor'] );
		$this->assertSame( array( 'valid' ), $this->statuses( $o['order'] ) );
	}

	public function test_dashboard_partial_refund_waits_for_a_ticket_choice_then_the_rest_voids_everything() {
		$o = $this->paid_order( 2 );

		$this->assertSame( 'partial_unmapped', TWTK_Refunds::reconcile_paypal_refund( $this->refund_resource( 'REFUND_D1', '10.00' ) ) );
		$order = TWTK_Orders::get( $o['order'] );
		$this->assertSame( 'partially_refunded', $order['status'] );
		$this->assertSame( 1000, (int) $order['refunded_minor'] );
		$this->assertSame( array( 'valid', 'valid' ), $this->statuses( $o['order'] ), 'Nothing is voided until an admin chooses.' );
		$this->assertSame( 1, TWTK_Refunds::unmapped_count() );

		$this->assertSame( 'noop', TWTK_Refunds::reconcile_paypal_refund( $this->refund_resource( 'REFUND_D1', '10.00' ) ), 'Redelivery is a no-op.' );
		$this->assertSame( 1000, (int) TWTK_Orders::get( $o['order'] )['refunded_minor'] );

		$this->assertSame( 'refunded', TWTK_Refunds::reconcile_paypal_refund( $this->refund_resource( 'REFUND_D2', '10.00' ) ) );
		$this->assertSame( 'refunded', TWTK_Orders::get( $o['order'] )['status'] );
		$this->assertSame( array( 'refunded', 'refunded' ), $this->statuses( $o['order'] ) );
		$this->assertSame( 0, $this->counters( $o['type'] )['sold'] );
		$this->assertSame( 'paypal', TWTK_Refunds::for_order( $o['order'] )[0]['source'] );
	}

	public function test_a_refund_larger_than_the_order_is_capped() {
		$o = $this->paid_order( 1 );
		$this->assertSame( 'refunded', TWTK_Refunds::reconcile_paypal_refund( $this->refund_resource( 'REFUND_BIG', '99.00' ) ) );
		$this->assertSame( 1000, (int) TWTK_Orders::get( $o['order'] )['refunded_minor'] );
	}

	public function test_refund_events_that_cannot_be_matched_are_ignored() {
		$this->paid_order( 1 );
		$other = $this->refund_resource( 'REFUND_X', '5.00' );
		$other['links'][1]['href'] = 'https://api.sandbox.paypal.com/v2/payments/captures/UNKNOWN';
		$this->assertSame( 'no_order', TWTK_Refunds::reconcile_paypal_refund( $other ) );
		$this->assertSame( 'noop', TWTK_Refunds::reconcile_paypal_refund( $this->refund_resource( 'REFUND_P', '5.00', null, 'PENDING' ) ) );
		$eur                      = $this->refund_resource( 'REFUND_E', '5.00' );
		$eur['amount']['currency_code'] = 'EUR';
		$this->assertSame( 'noop', TWTK_Refunds::reconcile_paypal_refund( $eur ) );
		$this->assertSame( 'ignored', TWTK_Refunds::reconcile_paypal_refund( array( 'status' => 'COMPLETED' ) ) );
	}

	public function test_a_dashboard_refund_waits_while_our_own_refund_is_in_flight() {
		global $wpdb;
		$o = $this->paid_order( 2 );
		$wpdb->insert(
			TWTK_DB::table( 'refunds' ),
			array(
				'order_id'     => $o['order'],
				'gateway'      => 'paypal',
				'amount_minor' => 1000,
				'currency'     => 'usd',
				'reason'       => 'x',
				'source'       => 'admin',
				'status'       => 'pending',
				'ticket_ids'   => '',
				'mapped'       => 1,
				'created_gmt'  => TWTK_DB::now_gmt(),
			)
		);
		$this->assertSame( 'inflight_retry', TWTK_Refunds::reconcile_paypal_refund( $this->refund_resource( 'REFUND_Z', '10.00' ) ), 'PayPal redelivers after our row is complete.' );
		$this->assertSame( 0, (int) TWTK_Orders::get( $o['order'] )['refunded_minor'] );
		$this->assertSame( 'refund_inflight_retry', TWTK_Gateway_PayPal::handle_event( array( 'event_type' => 'PAYMENT.CAPTURE.REFUNDED', 'resource' => $this->refund_resource( 'REFUND_Z', '10.00' ) ) ) );
	}

	// ---- Disputes ----------------------------------------------------------------------------

	private function dispute( string $outcome = '', string $status = 'OPEN' ): array {
		$d = array(
			'dispute_id'            => 'PP-D-0001',
			'status'                => $status,
			'disputed_transactions' => array( array( 'seller_transaction_id' => 'CAP00001' ) ),
		);
		if ( '' !== $outcome ) {
			$d['dispute_outcome'] = array( 'outcome_code' => $outcome );
		}
		return $d;
	}

	public function test_dispute_disables_tickets_and_winning_restores_them() {
		$o = $this->paid_order( 2 );
		$this->assertSame( 'dispute_disputed', TWTK_Gateway_PayPal::handle_event( array( 'event_type' => 'CUSTOMER.DISPUTE.CREATED', 'resource' => $this->dispute() ) ) );
		$this->assertSame( 'disputed', TWTK_Orders::get( $o['order'] )['status'] );
		$this->assertSame( array( 'disputed', 'disputed' ), $this->statuses( $o['order'] ) );

		$this->assertSame(
			'dispute_closed_restored',
			TWTK_Gateway_PayPal::handle_event( array( 'event_type' => 'CUSTOMER.DISPUTE.RESOLVED', 'resource' => $this->dispute( 'RESOLVED_SELLER_FAVOUR', 'RESOLVED' ) ) )
		);
		$this->assertSame( 'paid', TWTK_Orders::get( $o['order'] )['status'] );
		$this->assertSame( array( 'valid', 'valid' ), $this->statuses( $o['order'] ) );
	}

	public function test_losing_a_dispute_voids_the_tickets_and_releases_the_seats() {
		$o = $this->paid_order( 2 );
		TWTK_Gateway_PayPal::handle_event( array( 'event_type' => 'CUSTOMER.DISPUTE.CREATED', 'resource' => $this->dispute() ) );
		$this->assertSame(
			'dispute_closed_lost',
			TWTK_Gateway_PayPal::handle_event( array( 'event_type' => 'CUSTOMER.DISPUTE.RESOLVED', 'resource' => $this->dispute( 'RESOLVED_BUYER_FAVOUR', 'RESOLVED' ) ) )
		);
		$this->assertSame( array( 'void', 'void' ), $this->statuses( $o['order'] ) );
		$this->assertSame( 0, $this->counters( $o['type'] )['sold'] );
	}

	public function test_an_undecided_resolution_changes_nothing() {
		$o = $this->paid_order( 1 );
		TWTK_Gateway_PayPal::handle_event( array( 'event_type' => 'CUSTOMER.DISPUTE.CREATED', 'resource' => $this->dispute() ) );
		$this->assertSame(
			'dispute_undecided',
			TWTK_Gateway_PayPal::handle_event( array( 'event_type' => 'CUSTOMER.DISPUTE.RESOLVED', 'resource' => $this->dispute( 'DENIED', 'RESOLVED' ) ) )
		);
		$this->assertSame( 'disputed', TWTK_Orders::get( $o['order'] )['status'] );
		$this->assertSame( 'not_ticket', TWTK_Gateway_PayPal::handle_event( array( 'event_type' => 'CUSTOMER.DISPUTE.CREATED', 'resource' => array() ) ) );
	}

	public function test_a_reversed_capture_is_treated_as_a_lost_dispute() {
		$o = $this->paid_order( 1 );
		$this->assertSame( 'reversed_disputed_lost', TWTK_Gateway_PayPal::handle_event( array( 'event_type' => 'PAYMENT.CAPTURE.REVERSED', 'resource' => array( 'id' => 'CAP00001' ) ) ) );
		$this->assertSame( array( 'void' ), $this->statuses( $o['order'] ) );
		$this->assertSame( 0, $this->counters( $o['type'] )['sold'] );
	}

	// ---- Cancel ------------------------------------------------------------------------------

	public function test_cancelling_a_paypal_order_releases_the_hold_without_calling_paypal() {
		$o = $this->pending_order( 2 );
		$this->http( array() );
		$this->assertTrue( TWTK_Checkout::cancel_pending( TWTK_Orders::get( $o['order'] ) ) );
		$this->assertSame( 'cancelled', TWTK_Orders::get( $o['order'] )['status'] );
		$this->assertSame( 0, $this->counters( $o['type'] )['reserved'] );
		$this->assertCount( 0, $GLOBALS['twtk_pp_calls'] );
	}
}
