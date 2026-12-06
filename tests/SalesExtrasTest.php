<?php
/**
 * Fees and tax, promo codes and approve-then-pay applications.
 */
class SalesExtrasTest extends TWTK_DB_Test_Case {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['twtk_test_mails']   = array();
		$GLOBALS['twtk_sq_calls']     = array();
		$GLOBALS['twtk_test_posts']   = array(
			10 => (object) array(
				'ID'          => 10,
				'post_type'   => 'twec_event',
				'post_status' => 'publish',
				'post_title'  => 'Vendor Market',
			),
		);
		$GLOBALS['twtk_test_filters'] = array(
			'twtk_is_licensed' => array(
				static function () {
					return true;
				},
			),
		);
		$GLOBALS['twtk_test_options']['twec_settings']                = array(
			'payment_mode'    => 'test',
			'stripe_currency' => 'usd',
		);
		$GLOBALS['twtk_test_options']['twtk_square_sandbox_token']    = 'EAAAtesttoken1234567890';
		$GLOBALS['twtk_test_options']['twtk_square_sandbox_location'] = 'LOC12345';
		$this->settings( array( 'gateway' => 'square' ) );
		$this->square_answers();
	}

	protected function tearDown(): void {
		$GLOBALS['twtk_test_filters'] = array();
		parent::tearDown();
	}

	/**
	 * @param array<string,mixed> $values Settings to save.
	 */
	private function settings( array $values ): void {
		$GLOBALS['twtk_test_options']['twtk_settings'] = array_merge(
			(array) ( $GLOBALS['twtk_test_options']['twtk_settings'] ?? array() ),
			$values
		);
		TWTK_Settings::flush_cache();
	}

	/**
	 * Answer every Square call with a payment link and keep the request bodies.
	 */
	private function square_answers(): void {
		$GLOBALS['twtk_sq_calls']                                = array();
		$GLOBALS['twtk_test_filters']['twtk_square_pre_request'] = array(
			static function ( $pre, $method, $path, $body ) {
				$GLOBALS['twtk_sq_calls'][] = array(
					'method' => $method,
					'path'   => $path,
					'body'   => $body,
				);
				return array(
					'code' => 200,
					'body' => array(
						'payment_link' => array(
							'id'       => 'LINK' . count( $GLOBALS['twtk_sq_calls'] ),
							'order_id' => 'SQORDER' . count( $GLOBALS['twtk_sq_calls'] ),
							'url'      => 'https://square.link/u/test',
						),
					),
				);
			},
		);
	}

	/**
	 * @param array<string,mixed> $input Extra checkout input.
	 * @return array<string,mixed>
	 */
	private function input( int $type, int $qty, array $input = array() ): array {
		return array_merge(
			array(
				'event_id'  => 10,
				'items'     => array( $type => $qty ),
				'buyer'     => array( 'name' => 'Pat Buyer', 'email' => 'pat@example.com' ),
				'attendees' => array( $type => array_fill( 0, $qty, array( 'name' => 'Guest' ) ) ),
				'guard'     => array( 'twtk_form_token' => TWTK_Guard::form_token( time() - 120 ) ),
			),
			$input
		);
	}

	/**
	 * @param array<string,mixed> $over Column overrides.
	 */
	private function make_promo( array $over = array() ): int {
		$clean = TWTK_Promo::sanitize(
			array_merge(
				array(
					'code'          => 'save10',
					'discount_type' => 'percent',
					'amount'        => '10',
				),
				$over
			)
		);
		$this->assertSame( array(), $clean['errors'] );
		$id = TWTK_Promo::save( $clean['data'] );
		$this->assertIsInt( $id );
		return $id;
	}

	// ---- Fees and tax -------------------------------------------------------------------------

	public function test_percent_parsing_round_trips() {
		$this->assertSame( 825, TWTK_Adjustments::percent_to_bps( '8.25' ) );
		$this->assertSame( 300, TWTK_Adjustments::percent_to_bps( '3' ) );
		$this->assertSame( 0, TWTK_Adjustments::percent_to_bps( '' ) );
		$this->assertNull( TWTK_Adjustments::percent_to_bps( '8.255' ) );
		$this->assertNull( TWTK_Adjustments::percent_to_bps( '-1' ) );
		$this->assertNull( TWTK_Adjustments::percent_to_bps( '51' ) );
		$this->assertSame( '8.25', TWTK_Adjustments::bps_to_percent( 825 ) );
		$this->assertSame( '3', TWTK_Adjustments::bps_to_percent( 300 ) );
		$this->assertSame( '', TWTK_Adjustments::bps_to_percent( 0 ) );
	}

	public function test_exclusive_tax_and_fee_use_integer_half_up_math() {
		$cfg = array(
			'fee_bps'    => 300,
			'fee_fixed'  => 30,
			'tax_mode'   => 'exclusive',
			'tax_bps'    => 825,
			'tax_on_fee' => true,
		);
		$res = TWTK_Adjustments::compute( 10000, $cfg );
		$this->assertSame( 330, $res['fee'] );
		$this->assertSame( 852, $res['tax'], '8.25% of 103.30 is 8.52225, rounded half up.' );
		$this->assertSame( 10000 + 330 + 852, $res['total'] );
		$this->assertFalse( $res['tax_included'] );

		$cfg['tax_on_fee'] = false;
		$this->assertSame( 825, TWTK_Adjustments::compute( 10000, $cfg )['tax'] );
	}

	public function test_inclusive_tax_is_reported_but_not_added() {
		$res = TWTK_Adjustments::compute(
			10000,
			array(
				'tax_mode' => 'inclusive',
				'tax_bps'  => 1000,
			)
		);
		$this->assertSame( 909, $res['tax'] );
		$this->assertSame( 10000, $res['total'] );
		$this->assertTrue( $res['tax_included'] );
	}

	public function test_free_orders_carry_no_fee_or_tax() {
		$res = TWTK_Adjustments::compute(
			0,
			array(
				'fee_bps'   => 300,
				'fee_fixed' => 30,
				'tax_mode'  => 'exclusive',
				'tax_bps'   => 825,
			)
		);
		$this->assertSame( 0, $res['total'] );
		$this->assertSame( 0, $res['fee'] );
		$this->assertSame( 0, $res['tax'] );
	}

	public function test_gateway_lines_itemise_only_when_exact() {
		$order = array(
			'discount_minor' => 0,
			'fee_minor'      => 330,
			'tax_minor'      => 852,
			'tax_included'   => 0,
			'total_minor'    => 11182,
		);
		$items = array(
			array(
				'name_snapshot'    => 'General',
				'qty'              => 2,
				'unit_price_minor' => 5000,
			),
		);
		$lines = TWTK_Adjustments::gateway_lines( $order, $items );
		$this->assertCount( 3, $lines );
		$this->assertSame( 11182, array_sum( array_map( static fn( $l ) => $l['unit'] * $l['qty'], $lines ) ) );

		$order['discount_minor'] = 500;
		$this->assertSame( array(), TWTK_Adjustments::gateway_lines( $order, $items ), 'A discount cannot be itemised, so the gateway gets one line.' );
	}

	public function test_checkout_adds_fee_and_tax_and_the_gateway_gets_the_total() {
		$this->settings(
			array(
				'fee_percent' => '3',
				'fee_fixed'   => '0.30',
				'tax_mode'    => 'exclusive',
				'tax_percent' => '8.25',
			)
		);
		$type = $this->make_type( array( 'price_minor' => 5000, 'capacity' => 10 ) );
		$res  = TWTK_Checkout::process( $this->input( $type, 2 ) );
		$this->assertIsArray( $res, is_wp_error( $res ) ? $res->get_error_message() : '' );

		$order = TWTK_Orders::get( $res['order_id'] );
		$this->assertSame( 10000, (int) $order['subtotal_minor'] );
		$this->assertSame( 330, (int) $order['fee_minor'] );
		$this->assertSame( 852, (int) $order['tax_minor'] );
		$this->assertSame( 11182, (int) $order['total_minor'] );

		$lines = $GLOBALS['twtk_sq_calls'][0]['body']['order']['line_items'];
		$sum   = 0;
		foreach ( $lines as $line ) {
			$sum += (int) $line['quantity'] * (int) $line['base_price_money']['amount'];
		}
		$this->assertSame( 11182, $sum, 'Itemised lines add up to what Square charges.' );
	}

	public function test_suggested_refund_values_scale_with_what_was_paid() {
		$this->settings( array( 'tax_mode' => 'exclusive', 'tax_percent' => '10' ) );
		$type = $this->make_type( array( 'price_minor' => 5000, 'capacity' => 10 ) );
		$res  = TWTK_Checkout::process( $this->input( $type, 2 ) );
		$this->assertIsArray( $res );
		$values = TWTK_Refunds::ticket_values( $res['order_id'] );
		$this->assertSame( array( 5500, 5500 ), array_values( $values ), 'Each ticket refunds its price plus its share of tax.' );
	}

	// ---- Promo codes --------------------------------------------------------------------------

	public function test_codes_are_normalised_and_unique() {
		$this->assertSame( 'SAVE-10_A', TWTK_Promo::normalize( ' save-10_a! ' ) );
		$this->make_promo();
		$again = TWTK_Promo::sanitize( array( 'code' => 'SAVE10', 'discount_type' => 'percent', 'amount' => '5' ) );
		$this->assertNotEmpty( $again['errors'], 'A duplicate code is refused.' );
		$bad = TWTK_Promo::sanitize( array( 'code' => 'ab', 'discount_type' => 'percent', 'amount' => '0' ) );
		$this->assertCount( 2, $bad['errors'] );
	}

	public function test_percent_and_fixed_discounts_only_cover_tickets() {
		$ticket = $this->make_type( array( 'price_minor' => 5000, 'capacity' => 10 ) );
		$addon  = $this->make_type( array( 'kind' => 'addon', 'name' => 'Parking', 'price_minor' => 1000, 'admits' => 0, 'capacity' => 10 ) );
		$this->make_promo();
		$this->make_promo( array( 'code' => 'FIVEOFF', 'discount_type' => 'fixed', 'amount' => '5.00' ) );

		$input = $this->input( $ticket, 2 );
		$input['items'][ $addon ] = 1;
		$input['promo_code']      = 'save10';
		$v = TWTK_Checkout::validate( $input );
		$this->assertIsArray( $v, is_wp_error( $v ) ? $v->get_error_message() : '' );
		$this->assertSame( 11000, $v['subtotal'] );
		$this->assertSame( 1000, $v['discount'], '10% of the 100.00 of tickets; the add-on is not discounted.' );
		$this->assertSame( 10000, $v['total'] );
		$this->assertSame( 'SAVE10', $v['promo_code'] );

		$input['promo_code'] = 'FIVEOFF';
		$v                   = TWTK_Checkout::validate( $input );
		$this->assertSame( 500, $v['discount'] );
	}

	public function test_promo_rules_are_enforced() {
		$ticket = $this->make_type( array( 'price_minor' => 5000, 'capacity' => 10 ) );
		$this->make_promo( array( 'code' => 'WINTER', 'valid_to' => gmdate( 'Y-m-d\TH:i', time() - 3600 ) ) );
		$this->make_promo( array( 'code' => 'BIGONLY', 'min_subtotal' => '500' ) );
		$this->make_promo( array( 'code' => 'OFF', 'status' => 'disabled' ) );
		$this->make_promo( array( 'code' => 'OTHEREVENT', 'event_id' => 99 ) );
		$this->make_promo( array( 'code' => 'ONLYOTHER', 'type_ids' => '9999' ) );

		foreach ( array( 'WINTER', 'BIGONLY', 'OFF', 'OTHEREVENT', 'ONLYOTHER', 'NOSUCHCODE' ) as $code ) {
			$v = TWTK_Checkout::validate( $this->input( $ticket, 1, array( 'promo_code' => $code ) ) );
			$this->assertInstanceOf( WP_Error::class, $v, $code );
			$this->assertSame( 'twtk_promo', $v->get_error_code(), $code );
		}

		// In the preview step a bad code never blocks, it just reports.
		$v = TWTK_Checkout::validate( $this->input( $ticket, 1, array( 'promo_code' => 'WINTER', 'preview' => true ) ) );
		$this->assertIsArray( $v );
		$this->assertNotSame( '', $v['promo_error'] );
		$this->assertSame( 0, $v['discount'] );
	}

	public function test_the_last_use_goes_to_one_buyer_only() {
		$id = $this->make_promo( array( 'max_uses' => '1' ) );
		$this->assertTrue( TWTK_Promo::redeem( $id ) );
		$this->assertFalse( TWTK_Promo::redeem( $id ), 'The counter is claimed with one conditional UPDATE.' );
		TWTK_Promo::release( $id );
		$this->assertTrue( TWTK_Promo::redeem( $id ) );
		$this->assertSame( 1, (int) TWTK_Promo::get( $id )['used_count'] );
	}

	public function test_process_redeems_a_use_and_giving_up_returns_it() {
		$type  = $this->make_type( array( 'price_minor' => 5000, 'capacity' => 10 ) );
		$promo = $this->make_promo( array( 'max_uses' => '1' ) );
		$res   = TWTK_Checkout::process( $this->input( $type, 1, array( 'promo_code' => 'SAVE10' ) ) );
		$this->assertIsArray( $res, is_wp_error( $res ) ? $res->get_error_message() : '' );

		$order = TWTK_Orders::get( $res['order_id'] );
		$this->assertSame( 500, (int) $order['discount_minor'] );
		$this->assertSame( 4500, (int) $order['total_minor'] );
		$this->assertSame( 'SAVE10', $order['promo_code'] );
		$this->assertSame( 1, (int) TWTK_Promo::get( $promo )['used_count'] );
		$this->assertSame( 1, count( $GLOBALS['twtk_sq_calls'][0]['body']['order']['line_items'] ), 'A discounted order is sent as one line.' );
		$this->assertSame( 4500, (int) $GLOBALS['twtk_sq_calls'][0]['body']['order']['line_items'][0]['base_price_money']['amount'] );

		// The code is used up while the first checkout is open.
		$second = TWTK_Checkout::process( $this->input( $type, 1, array( 'promo_code' => 'SAVE10', 'buyer' => array( 'name' => 'Sam', 'email' => 'sam@example.com' ) ) ) );
		$this->assertInstanceOf( WP_Error::class, $second );
		$this->assertSame( 'twtk_promo', $second->get_error_code() );

		// First buyer gives up: capacity and the promo use come back.
		$this->assertTrue( TWTK_Orders::end_hold( $res['order_id'], 'cancelled', 'test' ) );
		TWTK_Promo::on_hold_ended( $res['order_id'] );
		$this->assertSame( 0, (int) TWTK_Promo::get( $promo )['used_count'] );
		$this->assertSame( 0, $this->counters( $type )['reserved'] );
	}

	public function test_a_failed_second_step_gives_the_promo_use_back() {
		$type  = $this->make_type( array( 'price_minor' => 5000, 'capacity' => 10 ) );
		$promo = $this->make_promo();
		$GLOBALS['twtk_test_filters']['twtk_square_pre_request'] = array(
			static function () {
				return array(
					'code' => 400,
					'body' => array( 'errors' => array( array( 'code' => 'BAD_REQUEST' ) ) ),
				);
			},
		);
		$res = TWTK_Checkout::process( $this->input( $type, 1, array( 'promo_code' => 'SAVE10' ) ) );
		$this->assertInstanceOf( WP_Error::class, $res );
		// end_hold ran inside process(); the hook is a no-op in this harness, so run its listener the way WordPress would.
		$orders = $GLOBALS['wpdb']->get_col( 'SELECT id FROM ' . TWTK_DB::table( 'orders' ) );
		$this->assertCount( 1, $orders );
		TWTK_Promo::on_hold_ended( (int) $orders[0] );
		$this->assertSame( 0, (int) TWTK_Promo::get( $promo )['used_count'] );
		$this->assertSame( 0, $this->counters( $type )['reserved'] );
	}

	// ---- Applications -------------------------------------------------------------------------

	/**
	 * A vendor space that needs approval.
	 */
	private function vendor_type( int $capacity = 3, int $price = 5000 ): int {
		return $this->make_type(
			array(
				'name'             => 'Vendor booth',
				'price_minor'      => $price,
				'capacity'         => $capacity,
				'application_mode' => 1,
				'max_per_order'    => 3,
			)
		);
	}

	/**
	 * @param array<string,mixed> $over Overrides.
	 * @return int|WP_Error
	 */
	private function apply( int $type, array $over = array() ) {
		return TWTK_Applications::submit(
			array_merge(
				array(
					'event_id'       => 10,
					'ticket_type_id' => $type,
					'qty'            => 1,
					'buyer'          => array( 'name' => 'Vera Vendor', 'email' => 'Vera@Example.com', 'phone' => '555 0100' ),
					'organization'   => 'Vera Crafts',
					'message'        => 'Handmade candles',
					'guard'          => array( 'twtk_form_token' => TWTK_Guard::form_token( time() - 120 ) ),
				),
				$over
			)
		);
	}

	public function test_application_only_types_cannot_be_bought_directly() {
		$type = $this->vendor_type();
		$v    = TWTK_Checkout::validate( $this->input( $type, 1 ) );
		$this->assertInstanceOf( WP_Error::class, $v );
		$this->assertContains( 'twtk_application_' . $type, $v->get_error_codes() );
	}

	public function test_apply_approve_pay_flow_holds_the_space_once() {
		$type = $this->vendor_type( 3, 5000 );
		$id   = $this->apply( $type );
		$this->assertIsInt( $id, is_wp_error( $id ) ? $id->get_error_message() : '' );

		$app = TWTK_Applications::get( $id );
		$this->assertSame( 'pending', $app['status'] );
		$this->assertSame( 'vera@example.com', $app['buyer_email'] );
		$this->assertSame( 0, $this->counters( $type )['reserved'], 'Applying holds nothing.' );
		$this->assertCount( 2, $GLOBALS['twtk_test_mails'], 'A receipt to the applicant and a note to the organisers.' );

		$this->assertTrue( TWTK_Applications::has_open( 10, $type, 'VERA@example.com' ) );
		$dup = $this->apply( $type );
		$this->assertInstanceOf( WP_Error::class, $dup );

		$app = TWTK_Applications::approve( $id, 'Welcome', 1 );
		$this->assertIsArray( $app, is_wp_error( $app ) ? $app->get_error_message() : '' );
		$this->assertSame( 'approved', $app['status'] );
		$this->assertSame( 1, $this->counters( $type )['reserved'] );
		$this->assertStringContainsString( 'twtk_application=' . $app['app_key'], TWTK_Applications::pay_url( $app ) );
		$last = end( $GLOBALS['twtk_test_mails'] );
		$this->assertSame( 'vera@example.com', $last['to'] );
		$this->assertStringContainsString( $app['app_key'], $last['message'] );

		$res = TWTK_Checkout::process( $this->input( $type, 1, array( 'application' => $app ) ) );
		$this->assertIsArray( $res, is_wp_error( $res ) ? $res->get_error_message() : '' );
		$this->assertSame( 1, $this->counters( $type )['reserved'], 'The space the application held is not reserved a second time.' );

		$app = TWTK_Applications::get( $id );
		$this->assertSame( 'ordered', $app['status'] );
		$this->assertSame( $res['order_id'], (int) $app['order_id'] );
		$this->assertSame( 0, (int) $app['seats_held'] );

		TWTK_Applications::on_order_paid( $res['order_id'] );
		$this->assertSame( 'paid', TWTK_Applications::get( $id )['status'] );
	}

	public function test_an_abandoned_payment_lapses_the_application_and_frees_the_space() {
		$type = $this->vendor_type();
		$id   = $this->apply( $type );
		$app  = TWTK_Applications::approve( $id );
		$res  = TWTK_Checkout::process( $this->input( $type, 1, array( 'application' => $app ) ) );
		$this->assertIsArray( $res );

		$this->assertTrue( TWTK_Orders::end_hold( $res['order_id'], 'expired', 'test' ) );
		TWTK_Applications::on_order_hold_ended( $res['order_id'] );
		$this->assertSame( 'lapsed', TWTK_Applications::get( $id )['status'] );
		$this->assertSame( 0, $this->counters( $type )['reserved'] );

		// An organiser can approve it again.
		$again = TWTK_Applications::approve( $id );
		$this->assertIsArray( $again );
		$this->assertSame( 1, $this->counters( $type )['reserved'] );
	}

	public function test_covers_requires_the_exact_approved_line_before_it_expires() {
		$type = $this->vendor_type();
		$id   = $this->apply( $type, array( 'qty' => 2 ) );
		$app  = TWTK_Applications::approve( $id );
		$this->assertTrue( TWTK_Applications::covers( $app, 10, $type, 2 ) );
		$this->assertFalse( TWTK_Applications::covers( $app, 10, $type, 1 ), 'Another quantity is not covered.' );
		$this->assertFalse( TWTK_Applications::covers( $app, 11, $type, 2 ) );
		$this->assertFalse( TWTK_Applications::covers( $app, 10, $type + 1, 2 ) );
		$this->assertFalse( TWTK_Applications::covers( $app, 10, $type, 2, time() + 30 * DAY_IN_SECONDS ), 'Expired.' );
		$this->assertFalse( TWTK_Applications::covers( null, 10, $type, 2 ) );
		$this->assertFalse( TWTK_Applications::covers( array_merge( $app, array( 'status' => 'pending' ) ), 10, $type, 2 ) );

		// A forged row with the wrong quantity cannot slip through checkout.
		$v = TWTK_Checkout::validate( $this->input( $type, 1, array( 'application' => $app ) ) );
		$this->assertInstanceOf( WP_Error::class, $v );
	}

	public function test_decline_releases_held_spaces_and_cannot_be_paid() {
		$type = $this->vendor_type();
		$id   = $this->apply( $type );
		$app  = TWTK_Applications::approve( $id );
		$this->assertSame( 1, $this->counters( $type )['reserved'] );

		$declined = TWTK_Applications::decline( $id, 'Sorry' );
		$this->assertSame( 'declined', $declined['status'] );
		$this->assertSame( 0, $this->counters( $type )['reserved'] );
		$this->assertFalse( TWTK_Applications::covers( TWTK_Applications::get( $id ), 10, $type, 1 ) );
		$this->assertInstanceOf( WP_Error::class, TWTK_Applications::decline( $id ), 'Already declined.' );
		unset( $app );
	}

	public function test_unpaid_approvals_expire_and_release_the_space() {
		$type = $this->vendor_type();
		$id   = $this->apply( $type );
		TWTK_Applications::approve( $id );
		$this->assertSame( 0, TWTK_Applications::sweep_expired() );

		$this->assertSame( 1, TWTK_Applications::sweep_expired( time() + 30 * DAY_IN_SECONDS ) );
		$this->assertSame( 'expired', TWTK_Applications::get( $id )['status'] );
		$this->assertSame( 0, $this->counters( $type )['reserved'] );
		$this->assertSame( 0, TWTK_Applications::sweep_expired( time() + 30 * DAY_IN_SECONDS ), 'Releases once.' );
	}

	public function test_cannot_approve_when_there_is_no_capacity_left() {
		$type = $this->vendor_type( 1 );
		$a    = $this->apply( $type );
		$b    = $this->apply( $type, array( 'buyer' => array( 'name' => 'Walt', 'email' => 'walt@example.com' ) ) );
		$this->assertIsArray( TWTK_Applications::approve( $a ) );
		$res = TWTK_Applications::approve( $b );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 'pending', TWTK_Applications::get( $b )['status'], 'A failed approval leaves the application as it was.' );
		$this->assertSame( 1, $this->counters( $type )['reserved'] );
	}

	public function test_submit_rejects_bad_requests() {
		$normal = $this->make_type();
		$vendor = $this->vendor_type();
		$this->assertInstanceOf( WP_Error::class, $this->apply( $normal ), 'Not an application type.' );
		$this->assertInstanceOf( WP_Error::class, $this->apply( $vendor, array( 'qty' => 9 ) ), 'Over the per-order limit.' );
		$this->assertInstanceOf( WP_Error::class, $this->apply( $vendor, array( 'buyer' => array( 'name' => '', 'email' => 'bad' ) ) ) );
		$this->assertInstanceOf( WP_Error::class, $this->apply( $vendor, array( 'guard' => array( 'twtk_website' => 'spam' ) ) ), 'Honeypot.' );
		$this->assertInstanceOf( WP_Error::class, $this->apply( $vendor, array( 'event_id' => 77 ) ) );
	}

	public function test_privacy_exporter_and_eraser_cover_applications() {
		$type = $this->vendor_type();
		$id   = $this->apply( $type );
		$data = TWTK_Privacy::export_applications( 'vera@example.com' );
		$this->assertCount( 1, $data['data'] );
		$this->assertTrue( $data['done'] );

		$res = TWTK_Privacy::erase_applications( 'vera@example.com' );
		$this->assertTrue( $res['items_removed'] );
		$app = TWTK_Applications::get( $id );
		$this->assertSame( '', $app['buyer_email'] );
		$this->assertSame( '', $app['organization'] );
		$this->assertSame( 'Anonymised', $app['buyer_name'] );
		$this->assertSame( array(), TWTK_Privacy::export_applications( 'vera@example.com' )['data'] );
	}

	// ---- PDF tickets --------------------------------------------------------------------------

	/**
	 * A paid order of two tickets.
	 *
	 * @return array<string,mixed>
	 */
	private function paid_order(): array {
		$type = $this->make_type( array( 'price_minor' => 5000, 'capacity' => 10 ) );
		$res  = TWTK_Checkout::process( $this->input( $type, 2 ) );
		$this->assertIsArray( $res );
		return array( 'id' => (int) $res['order_id'] );
	}

	public function test_pdf_is_built_only_for_paid_orders() {
		if ( ! TWTK_Pdf::available() ) {
			$this->markTestSkipped( 'QR library not loadable.' );
		}
		$o = $this->paid_order();
		$this->assertSame( '', TWTK_Ticket_Pdf::build_for_order( TWTK_Orders::get( $o['id'] ) ), 'A pending order has no tickets to print.' );

		$this->assertSame( 'paid', TWTK_Orders::mark_paid( $o['id'], array( 'notify' => false, 'gateway_payment_id' => 'pay_1' ) ) );
		$pdf = TWTK_Ticket_Pdf::build_for_order( TWTK_Orders::get( $o['id'] ) );
		$this->assertStringStartsWith( '%PDF-1.4', $pdf );
		$this->assertSame( 2, preg_match_all( '#/Type /Page /Parent#', $pdf ), 'One page per ticket.' );
		$this->assertMatchesRegularExpression( '/^ticket-[a-z0-9-]*order' . $o['id'] . '\.pdf$/', TWTK_Ticket_Pdf::filename( TWTK_Orders::get( $o['id'] ) ) );

		// A voided ticket is not printed.
		$tickets = TWTK_Tickets::get_by_order( $o['id'] );
		$GLOBALS['wpdb']->update( TWTK_DB::table( 'tickets' ), array( 'status' => 'void' ), array( 'id' => (int) $tickets[0]['id'] ) );
		$pdf = TWTK_Ticket_Pdf::build_for_order( TWTK_Orders::get( $o['id'] ) );
		$this->assertSame( 1, preg_match_all( '#/Type /Page /Parent#', $pdf ) );
	}

	public function test_pdf_is_attached_to_the_email_only_when_asked() {
		if ( ! TWTK_Pdf::available() ) {
			$this->markTestSkipped( 'QR library not loadable.' );
		}
		$o = $this->paid_order();
		TWTK_Orders::mark_paid( $o['id'], array( 'notify' => false, 'gateway_payment_id' => 'pay_1' ) );
		$order   = TWTK_Orders::get( $o['id'] );
		$tickets = TWTK_Tickets::get_by_order( $o['id'] );

		$this->assertSame( array(), TWTK_Email::build( $order, $tickets )['attachments'], 'Off by default.' );
		$this->assertTrue( TWTK_Ticket_Pdf::enabled() );
		$this->assertFalse( TWTK_Ticket_Pdf::attach_enabled() );

		$this->settings( array( 'pdf_attach' => 'yes' ) );
		$parts = TWTK_Email::build( $order, $tickets );
		$this->assertCount( 1, $parts['attachments'] );
		$this->assertStringStartsWith( '%PDF', (string) reset( $parts['attachments'] ) );

		$this->settings( array( 'pdf_tickets' => 'no' ) );
		$this->assertFalse( TWTK_Ticket_Pdf::enabled() );
		$this->assertSame( array(), TWTK_Email::build( $order, $tickets )['attachments'], 'Switching PDFs off also stops the attachment.' );
	}
}
