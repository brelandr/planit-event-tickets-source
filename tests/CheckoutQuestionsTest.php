<?php
/**
 * Checkout with question sets and waivers (acceptance test 9): the server blocks an incomplete order whatever the form did.
 */
class CheckoutQuestionsTest extends TWTK_DB_Test_Case {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['twtk_test_posts']                = array(
			10 => (object) array(
				'post_type'   => 'twec_event',
				'post_status' => 'publish',
			),
		);
		$GLOBALS['twtk_test_filters']['twtk_is_licensed'] = array(
			static function () {
				return true;
			},
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['twtk_test_posts'], $GLOBALS['twtk_test_filters']['twtk_is_licensed'] );
	}

	/**
	 * A free ticket type with a required question and a waiver.
	 *
	 * @return array{type:int,waiver:int,set:int}
	 */
	private function setup_type(): array {
		$set = TWTK_Questions::save_set(
			0,
			'Registration',
			TWTK_Questions::normalize_definition(
				array(
					array( 'id' => 'shirt', 'type' => 'select', 'label' => 'Shirt size', 'options' => array( 'S', 'M' ), 'required' => true, 'door' => true ),
					array( 'id' => 'diet', 'type' => 'text', 'label' => 'Dietary needs', 'scope' => 'order' ),
				)
			)['questions']
		);
		$this->assertIsInt( $set );
		$waiver = TWTK_Waivers::save( array( 'title' => 'Release', 'body_html' => '<p>Risks.</p>' ) );
		$this->assertIsInt( $waiver );
		$type = $this->make_type( array( 'price_minor' => 0, 'capacity' => 20, 'question_set_id' => $set, 'waiver_id' => $waiver ) );
		return array(
			'type'   => $type,
			'waiver' => $waiver,
			'set'    => $set,
		);
	}

	/**
	 * Complete, valid input for two tickets.
	 *
	 * @param array<string,int> $f Fixture IDs.
	 * @return array<string,mixed>
	 */
	private function full_input( array $f ): array {
		return array(
			'event_id'  => 10,
			'items'     => array( $f['type'] => 2 ),
			'buyer'     => array( 'name' => 'Pat Buyer', 'email' => 'pat@example.com' ),
			'attendees' => array(
				$f['type'] => array(
					array( 'name' => 'Pat', 'answers' => array( 'shirt' => 'M' ) ),
					array( 'name' => 'Sam', 'answers' => array( 'shirt' => 'S', 'is_admin' => '1' ) ),
				),
			),
			'answers'   => array( $f['set'] => array( 'diet' => 'None' ) ),
			'waivers'   => array( $f['waiver'] => '1' ),
		);
	}

	public function test_complete_order_validates_and_extra_keys_are_dropped() {
		$f = $this->setup_type();
		$v = TWTK_Checkout::validate( $this->full_input( $f ) );
		$this->assertIsArray( $v, is_wp_error( $v ) ? implode( ' ', $v->get_error_messages() ) : '' );

		$people = $v['lines'][ $f['type'] ]['attendees'];
		$this->assertSame( array( 'shirt' => 'M' ), $people[0]['answers'] );
		$this->assertSame( array( 'shirt' => 'S' ), $people[1]['answers'], 'Unknown keys are dropped.' );
		$this->assertSame( array( 'diet' => 'None' ), $v['order_answers'][ $f['set'] ]['a'] );
		$this->assertCount( 1, $v['acceptances'] );
	}

	public function test_missing_required_answer_blocks_the_order() {
		$f     = $this->setup_type();
		$input = $this->full_input( $f );
		unset( $input['attendees'][ $f['type'] ][1]['answers']['shirt'] );
		$res = TWTK_Checkout::validate( $input );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertContains( 'twtk_q_' . $f['type'] . '_1_shirt', $res->get_error_codes() );
	}

	public function test_missing_waiver_blocks_the_order() {
		$f     = $this->setup_type();
		$input = $this->full_input( $f );
		unset( $input['waivers'] );
		$res = TWTK_Checkout::validate( $input );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertContains( 'twtk_waiver_' . $f['waiver'], $res->get_error_codes() );
	}

	public function test_preview_step_does_not_demand_answers_or_waivers() {
		$f   = $this->setup_type();
		$res = TWTK_Checkout::validate(
			array(
				'event_id' => 10,
				'items'    => array( $f['type'] => 2 ),
				'preview'  => true,
			)
		);
		$this->assertIsArray( $res );
	}

	public function test_acceptances_are_stored_for_the_created_order() {
		$f = $this->setup_type();
		$v = TWTK_Checkout::validate( $this->full_input( $f ) );
		$this->assertIsArray( $v );
		$order_id = TWTK_Orders::create(
			array(
				'event_id'         => 10,
				'buyer_name'       => 'Pat Buyer',
				'buyer_email'      => 'pat@example.com',
				'currency'         => 'usd',
				'subtotal_minor'   => 0,
				'total_minor'      => 0,
				'gateway'          => 'none',
				'answers_json'     => wp_json_encode( array( 'sets' => $v['order_answers'] ) ),
				'hold_expires_gmt' => TWTK_DB::now_gmt( time() + 1800 ),
			),
			array_values( $v['lines'] )
		);
		$this->assertIsInt( $order_id );
		$this->assertSame( 1, TWTK_Waivers::record_for_order( $order_id, $v['acceptances'], array_values( $v['lines'] ) ) );
		$this->assertCount( 1, TWTK_Waivers::for_order( $order_id ) );

		$tickets = TWTK_Tickets::get_by_order( $order_id );
		$this->assertSame( array( 'shirt' => 'M' ), json_decode( $tickets[0]['answers_json'], true ) );
		$this->assertSame( array( 'shirt' => 'S' ), json_decode( $tickets[1]['answers_json'], true ) );
	}
}
