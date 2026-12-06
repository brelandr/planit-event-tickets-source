<?php
/**
 * Waivers: immutable versions, required-for-cart resolution, per-order and per-ticket acceptance, insert-only records
 * (acceptance test 9, waiver half).
 */
class WaiversTest extends TWTK_DB_Test_Case {

	/**
	 * Create a waiver family and return the first row ID.
	 *
	 * @param array<string,mixed> $overrides Fields.
	 * @return int
	 */
	private function make_waiver( array $overrides = array() ): int {
		$id = TWTK_Waivers::save(
			array_merge(
				array(
					'title'        => 'Release of liability',
					'body_html'    => '<p>I accept the risks.</p>',
					'require_name' => true,
				),
				$overrides
			)
		);
		$this->assertIsInt( $id );
		return $id;
	}

	/**
	 * A one-line cart.
	 *
	 * @param int $waiver_id Waiver on the type (0 for none).
	 * @param int $qty       Tickets.
	 * @return array<int,array<string,mixed>>
	 */
	private function cart( int $waiver_id, int $qty = 2 ): array {
		$type_id = $this->make_type( array( 'waiver_id' => $waiver_id, 'capacity' => 20 ) );
		return array(
			$type_id => array(
				'type' => TWTK_Ticket_Types::get( $type_id ),
				'qty'  => $qty,
			),
		);
	}

	public function test_editing_creates_a_new_version_and_never_rewrites_the_old_one() {
		$first = $this->make_waiver();
		$v1    = TWTK_Waivers::get( $first );
		$this->assertSame( 1, (int) $v1['version'] );

		$second = TWTK_Waivers::save(
			array(
				'title'        => 'Release of liability',
				'body_html'    => '<p>I accept the risks. Updated.</p>',
				'require_name' => true,
			),
			(int) $v1['family_id']
		);
		$this->assertNotSame( $first, $second );
		$this->assertSame( 2, (int) TWTK_Waivers::get( $second )['version'] );

		$old = TWTK_Waivers::get( $first );
		$this->assertSame( $v1['body_html'], $old['body_html'], 'Version 1 must be untouched.' );
		$this->assertSame( $v1['content_hash'], $old['content_hash'] );
		$this->assertSame( (int) $second, (int) TWTK_Waivers::current( $first )['id'], 'current() resolves to the newest in the family.' );
		$this->assertCount( 2, TWTK_Waivers::versions( (int) $v1['family_id'] ) );
	}

	public function test_saving_without_changes_does_not_create_a_version() {
		$first = $this->make_waiver();
		$again = TWTK_Waivers::save(
			array(
				'title'        => 'Release of liability',
				'body_html'    => '<p>I accept the risks.</p>',
				'require_name' => true,
			),
			(int) TWTK_Waivers::get( $first )['family_id']
		);
		$this->assertSame( $first, $again );
		$this->assertCount( 1, TWTK_Waivers::versions( $first ) );
	}

	public function test_waiver_needs_text_or_pdf_and_a_title() {
		$this->assertInstanceOf( WP_Error::class, TWTK_Waivers::save( array( 'title' => '', 'body_html' => '<p>x</p>' ) ) );
		$this->assertInstanceOf( WP_Error::class, TWTK_Waivers::save( array( 'title' => 'T', 'body_html' => '' ) ) );
	}

	public function test_type_waiver_wins_over_event_default_and_addons_are_skipped() {
		$default = $this->make_waiver( array( 'title' => 'Event default' ) );
		$own     = $this->make_waiver( array( 'title' => 'Type waiver' ) );
		$GLOBALS['twtk_test_post_meta'] = array( 10 => array( TWTK_Waivers::EVENT_META => $default ) );

		$lines   = $this->cart( 0 );
		$needed  = TWTK_Waivers::required_for_cart( 10, $lines );
		$this->assertSame( array( $default ), array_keys( $needed ), 'No type waiver: the event default applies.' );

		$lines  = $this->cart( $own );
		$needed = TWTK_Waivers::required_for_cart( 10, $lines );
		$this->assertSame( array( $own ), array_keys( $needed ), 'A type waiver replaces the default.' );

		$type_id = $this->make_type( array( 'kind' => 'addon', 'admits' => 0, 'checkins_allowed' => 0 ) );
		$addon   = array(
			$type_id => array(
				'type' => TWTK_Ticket_Types::get( $type_id ),
				'qty'  => 1,
			),
		);
		$this->assertSame( array(), TWTK_Waivers::required_for_cart( 10, $addon ) );
		unset( $GLOBALS['twtk_test_post_meta'] );
	}

	public function test_unaccepted_or_unsigned_order_waiver_blocks_checkout() {
		$id     = $this->make_waiver();
		$lines  = $this->cart( $id );
		$need   = TWTK_Waivers::required_for_cart( 10, $lines );

		$errors = new WP_Error();
		TWTK_Waivers::validate_acceptances( $need, $lines, array(), $errors );
		$this->assertNotEmpty( $errors->get_error_messages(), 'Not ticked.' );

		$errors = new WP_Error();
		TWTK_Waivers::validate_acceptances( $need, $lines, array( 'waivers' => array( $id => '1' ) ), $errors );
		$this->assertNotEmpty( $errors->get_error_messages(), 'Ticked but the waiver requires a typed name.' );

		$errors  = new WP_Error();
		$records = TWTK_Waivers::validate_acceptances( $need, $lines, array( 'waivers' => array( $id => '1' ), 'waiver_names' => array( $id => 'Pat Buyer' ) ), $errors );
		$this->assertSame( array(), $errors->get_error_messages() );
		$this->assertCount( 1, $records );
		$this->assertSame( 'Pat Buyer', $records[0]['typed_name'] );
	}

	public function test_per_ticket_waiver_needs_every_attendee_to_accept() {
		$id    = $this->make_waiver( array( 'per_ticket' => true, 'require_name' => false ) );
		$lines = $this->cart( $id, 2 );
		$tid   = (int) array_key_first( $lines );
		$need  = TWTK_Waivers::required_for_cart( 10, $lines );

		$errors = new WP_Error();
		TWTK_Waivers::validate_acceptances(
			$need,
			$lines,
			array( 'attendees' => array( $tid => array( array( 'waivers' => array( $id => '1' ) ), array() ) ) ),
			$errors
		);
		$this->assertCount( 1, $errors->get_error_messages(), 'The second attendee did not accept.' );

		$errors  = new WP_Error();
		$records = TWTK_Waivers::validate_acceptances(
			$need,
			$lines,
			array( 'attendees' => array( $tid => array( array( 'waivers' => array( $id => '1' ) ), array( 'waivers' => array( $id => 'on' ) ) ) ) ),
			$errors
		);
		$this->assertSame( array(), $errors->get_error_messages() );
		$this->assertCount( 2, $records );
	}

	public function test_acceptance_is_stored_against_the_version_seen_and_survives_later_edits() {
		global $wpdb;
		$first = $this->make_waiver( array( 'require_name' => false ) );
		$lines = $this->cart( $first, 1 );
		$need  = TWTK_Waivers::required_for_cart( 10, $lines );

		$errors  = new WP_Error();
		$records = TWTK_Waivers::validate_acceptances( $need, $lines, array( 'waivers' => array( $first => '1' ) ), $errors );

		$type_id  = (int) array_key_first( $lines );
		$order_id = TWTK_Orders::create(
			array(
				'event_id'         => 10,
				'buyer_name'       => 'Pat',
				'buyer_email'      => 'pat@example.com',
				'currency'         => 'usd',
				'subtotal_minor'   => 1000,
				'total_minor'      => 1000,
				'gateway'          => 'stripe',
				'hold_expires_gmt' => TWTK_DB::now_gmt( time() + 1800 ),
			),
			array(
				array(
					'type'             => $lines[ $type_id ]['type'],
					'qty'              => 1,
					'unit_price_minor' => 1000,
					'attendees'        => array( array( 'name' => 'Pat' ) ),
				),
			)
		);
		$this->assertSame( 1, TWTK_Waivers::record_for_order( $order_id, $records, array_values( $lines ) ) );

		// The waiver is edited afterwards.
		$v1   = TWTK_Waivers::get( $first );
		$v2   = TWTK_Waivers::save( array( 'title' => 'Release of liability', 'body_html' => '<p>New terms.</p>' ), (int) $v1['family_id'] );
		$rows = TWTK_Waivers::for_order( $order_id );
		$this->assertCount( 1, $rows );
		$this->assertSame( $first, (int) $rows[0]['waiver_id'], 'The acceptance still points at the version the buyer saw.' );
		$this->assertSame( $v1['content_hash'], $rows[0]['content_hash'] );
		$this->assertSame( 1, (int) $rows[0]['version'] );
		$this->assertNotSame( $v2, (int) $rows[0]['waiver_id'] );
		$this->assertSame( 1, TWTK_Waivers::acceptance_count( (int) $v1['family_id'] ) );
	}
}
