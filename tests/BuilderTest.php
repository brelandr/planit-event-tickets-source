<?php
/**
 * Recipe builder: validation, idempotent apply, export, duplicate, templates (R-100 to R-102, acceptance test 12).
 */
class BuilderTest extends TWTK_DB_Test_Case {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['twtk_test_posts']     = array();
		$GLOBALS['twtk_test_post_meta'] = array();
		unset( $GLOBALS['twtk_test_get_posts'] );
		$GLOBALS['twtk_test_next_post'] = 1000;
	}

	private function car_show(): array {
		$recipe = TWTK_Builder::build_from_template(
			'car-show',
			array(
				'title' => 'Spring Corvette Classic 2027',
				'start' => '2027-04-24T09:00:00',
				'end'   => '2027-04-24T16:00:00',
				'venue' => array(
					'name'    => 'City Park',
					'address' => '100 Main St, Jackson MS',
				),
			)
		);
		$this->assertIsArray( $recipe );
		return $recipe;
	}

	private function type_rows( int $event_id ): array {
		global $wpdb;
		$table = TWTK_DB::table( 'ticket_types' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE event_id = %d ORDER BY id", $event_id ), ARRAY_A );
	}

	public function test_every_shipped_template_validates_once_given_an_event() {
		foreach ( array_keys( TWTK_Builder::templates() ) as $slug ) {
			$recipe = TWTK_Builder::build_from_template(
				$slug,
				array(
					'title' => 'Test ' . $slug,
					'start' => '2027-05-01',
					'end'   => '2027-05-01',
				)
			);
			$this->assertSame( array(), TWTK_Builder::validate( $recipe ), $slug );
		}
		$this->assertCount( 5, TWTK_Builder::templates(), 'Car show, trail run, charity ride, vendor and sponsor day, meeting or banquet.' );
	}

	public function test_validation_reports_precise_locations() {
		$recipe                                        = $this->car_show();
		$recipe['schema']                              = 2;
		$recipe['event']['title']                      = '';
		$recipe['event']['end']                        = '2027-04-23T09:00:00';
		$recipe['ticket_types'][0]['price_minor']      = 12.5;
		$recipe['ticket_types'][1]['key']              = 'show-car';
		$recipe['ticket_types'][0]['question_set']     = 'nope';
		$recipe['ticket_types'][0]['waiver']           = 'missing';
		$recipe['ticket_types'][0]['sale_start']       = '2027-02-30';
		$recipe['addons'][0]['price_minor']            = -5;
		$recipe['question_sets'][0]['preset_fields'][] = 'not-a-preset';
		$recipe['emails']                              = array( 'notify' => array( 'nobody' ) );
		$recipe['publish']                             = 'now';

		$errors = TWTK_Builder::validate( $recipe );
		$text   = implode( "\n", $errors );
		foreach ( array(
			'schema:',
			'event.title:',
			'event.end:',
			'ticket_types[0].price_minor:',
			'ticket_types[1].key:',
			'ticket_types[0].question_set:',
			'ticket_types[0].waiver:',
			'ticket_types[0].sale_start:',
			'addons[0].price_minor:',
			'question_sets[0]:',
			'emails.notify[0]:',
			'publish:',
		) as $needle ) {
			$this->assertStringContainsString( $needle, $text, $needle );
		}
		$this->assertSame( array( 'schema: ' . $errors[0] ), array( 'schema: ' . $errors[0] ) );
	}

	public function test_non_arrays_and_missing_pieces_are_reported() {
		$this->assertNotEmpty( TWTK_Builder::validate( 'x' ) );
		$errors = implode( "\n", TWTK_Builder::validate( array( 'schema' => 1 ) ) );
		$this->assertStringContainsString( 'event:', $errors );
		$this->assertStringContainsString( 'ticket_types:', $errors );
	}

	public function test_money_must_be_whole_minor_units() {
		$recipe                                   = $this->car_show();
		$recipe['ticket_types'][0]['price_minor'] = '30.00';
		$this->assertStringContainsString( 'ticket_types[0].price_minor', implode( "\n", TWTK_Builder::validate( $recipe ) ) );
		$recipe['ticket_types'][0]['price_minor'] = '3000';
		$this->assertSame( array(), TWTK_Builder::validate( $recipe ) );
	}

	/**
	 * Acceptance test 12: applying the car-show recipe twice gives one event and no duplicate types.
	 */
	public function test_apply_twice_creates_one_event_and_no_duplicates() {
		global $wpdb;
		$recipe = $this->car_show();

		$first = TWTK_Builder::apply( $recipe, array( 'allow_publish' => false ) );
		$this->assertIsArray( $first, is_wp_error( $first ) ? implode( ' ', (array) $first->get_error_data()['errors'] ) : '' );
		$this->assertTrue( $first['created'] );
		$this->assertSame( 'draft', $first['status'] );
		$this->assertSame( array(), $first['warnings'] );
		$event_id = $first['event_id'];

		$types_after_first = $this->type_rows( $event_id );
		$sets_after_first  = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . TWTK_DB::table( 'question_sets' ) );
		$waivers_after     = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . TWTK_DB::table( 'waivers' ) );
		$this->assertCount( 3, $types_after_first, 'Show car, spectator, T-shirt.' );

		$second = TWTK_Builder::apply( $recipe, array( 'allow_publish' => false ) );
		$this->assertFalse( $second['created'] );
		$this->assertSame( $event_id, $second['event_id'] );
		$this->assertCount( 1, array_filter( $GLOBALS['twtk_test_posts'], static fn( $p ) => 'twec_event' === $p->post_type ) );
		$this->assertSame( array_column( $types_after_first, 'id' ), array_column( $this->type_rows( $event_id ), 'id' ), 'Same rows, no duplicates.' );
		$this->assertSame( $sets_after_first, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . TWTK_DB::table( 'question_sets' ) ) );
		$this->assertSame( $waivers_after, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . TWTK_DB::table( 'waivers' ) ) );
	}

	public function test_apply_builds_the_whole_event() {
		$recipe                       = $this->car_show();
		$recipe['event']['capacity']  = 300;
		$recipe['emails']             = array(
			'confirmation_intro' => 'Thanks for registering.',
			'notify'             => array( 'treasurer@example.org' ),
		);
		$recipe['refund_policy_text'] = 'Refunds until 14 days before.';
		$recipe['ticket_types'][0]['price_tiers'] = array(
			array(
				'until'       => '2027-03-01',
				'price_minor' => 2500,
			),
		);
		$recipe['ticket_types'][0]['sale_start'] = '2027-01-15';
		$recipe['ticket_types'][0]['sale_end']   = '2027-04-20';

		$result   = TWTK_Builder::apply( $recipe, array( 'allow_publish' => false ) );
		$event_id = $result['event_id'];
		$meta     = $GLOBALS['twtk_test_post_meta'][ $event_id ];

		$this->assertSame( '2027-04-24 09:00:00', $meta['_twec_event_start_date'] );
		$this->assertSame( '2027-04-24 16:00:00', $meta['_twec_event_end_date'] );
		$this->assertSame( '0', $meta['_twec_event_all_day'] );
		$this->assertSame( 'car-show', $meta['_twtk_recipe_template'] );
		$this->assertSame( 'Thanks for registering.', $meta[ TWTK_Settings::EVENT_INTRO_META ] );
		$this->assertSame( 'treasurer@example.org', $meta[ TWTK_Settings::EVENT_NOTIFY_META ] );
		$this->assertSame( 'Refunds until 14 days before.', $meta[ TWTK_Refunds::EVENT_POLICY_META ] );
		$this->assertSame( array( 'treasurer@example.org' ), TWTK_Settings::notify_recipients( $event_id ) );
		$this->assertSame( 300, TWTK_Capacity::event_limit( $event_id )['capacity'] );

		$venue = $GLOBALS['twtk_test_posts'][ $meta['_twec_event_venue'] ];
		$this->assertSame( 'twec_venue', $venue->post_type );
		$this->assertSame( 'City Park', $venue->post_title );

		$rows = array();
		foreach ( $this->type_rows( $event_id ) as $row ) {
			$rows[ $row['name'] ] = $row;
		}
		$show = $rows['Show car registration'];
		$this->assertSame( 3000, (int) $show['price_minor'] );
		$this->assertSame( 2, (int) $show['admits'] );
		$this->assertSame( 150, (int) $show['capacity'] );
		$this->assertSame( 'ticket', $show['kind'] );
		$this->assertGreaterThan( 0, (int) $show['question_set_id'] );
		$this->assertGreaterThan( 0, (int) $show['waiver_id'] );
		$this->assertSame( '2027-01-15 00:00:00', gmdate( 'Y-m-d H:i:s', strtotime( $show['sale_start_gmt'] ) ) );
		$this->assertSame( '2027-04-20 23:59:59', $show['sale_end_gmt'] );
		$this->assertSame( '2027-03-01T23:59:59Z', TWTK_Ticket_Types::tiers( $show )[0]['until'] );
		$this->assertSame( 'addon', $rows['Event T-shirt']['kind'] );
		$this->assertSame( 0, (int) $rows['Event T-shirt']['admits'] );
		$this->assertGreaterThan( 0, (int) $rows['Event T-shirt']['question_set_id'] );
		$this->assertSame( 0, (int) $rows['Spectator']['waiver_id'] );
	}

	public function test_all_day_events_use_whole_days() {
		$recipe                   = $this->car_show();
		$recipe['event']['start'] = '2027-04-24';
		$recipe['event']['end']   = '2027-04-25';
		$result                   = TWTK_Builder::apply( $recipe, array( 'allow_publish' => false ) );
		$meta                     = $GLOBALS['twtk_test_post_meta'][ $result['event_id'] ];
		$this->assertSame( '1', $meta['_twec_event_all_day'] );
		$this->assertSame( '2027-04-24 00:00:00', $meta['_twec_event_start_date'] );
		$this->assertSame( '2027-04-25 23:59:59', $meta['_twec_event_end_date'] );
	}

	public function test_always_a_draft_unless_the_caller_may_publish() {
		$recipe            = $this->car_show();
		$recipe['publish'] = 'publish';

		$denied = TWTK_Builder::apply( $recipe, array( 'allow_publish' => false ) );
		$this->assertSame( 'draft', $denied['status'] );

		$recipe['event']['title'] = 'Another one';
		$allowed                  = TWTK_Builder::apply( $recipe, array( 'allow_publish' => true ) );
		$this->assertSame( 'publish', $allowed['status'] );
	}

	public function test_invalid_recipe_is_refused_with_the_error_list() {
		$recipe          = $this->car_show();
		$recipe['event'] = array();
		$result          = TWTK_Builder::apply( $recipe );
		$this->assertTrue( is_wp_error( $result ) );
		$this->assertNotEmpty( $result->get_error_data()['errors'] );
		$this->assertSame( array(), $GLOBALS['twtk_test_posts'], 'Nothing is created from a bad recipe.' );
	}

	public function test_reapplying_updates_and_keeps_sales_intact() {
		$recipe = $this->car_show();
		$first  = TWTK_Builder::apply( $recipe, array( 'allow_publish' => false ) );
		$show   = $first['types']['show-car'];
		TWTK_Capacity::reserve( $show, 10 );
		TWTK_Capacity::commit( $show, 10 );

		$recipe['ticket_types'][0]['price_minor'] = 3500;
		$recipe['ticket_types'][0]['capacity']    = 5; // Below the 10 already sold.
		$again                                    = TWTK_Builder::apply( $recipe, array( 'allow_publish' => false ) );
		$row                                      = TWTK_Ticket_Types::get( $show );
		$this->assertSame( 3500, (int) $row['price_minor'], 'Other changes are saved.' );
		$this->assertSame( 150, (int) $row['capacity'], 'Capacity never drops below what is sold.' );
		$this->assertSame( 10, (int) $row['sold'] );
		$this->assertNotEmpty( $again['warnings'] );
	}

	public function test_a_changed_waiver_gets_a_new_version_in_the_same_family() {
		global $wpdb;
		$recipe = $this->car_show();
		TWTK_Builder::apply( $recipe, array( 'allow_publish' => false ) );
		$recipe['waivers'][0]['body_html'] = '<p>New terms.</p>';
		TWTK_Builder::apply( $recipe, array( 'allow_publish' => false ) );
		$rows = $wpdb->get_results( 'SELECT family_id, version FROM ' . TWTK_DB::table( 'waivers' ) . ' ORDER BY id', ARRAY_A );
		$this->assertCount( 2, $rows );
		$this->assertSame( $rows[0]['family_id'], $rows[1]['family_id'] );
		$this->assertSame( '2', $rows[1]['version'] );
	}

	public function test_export_round_trips_to_an_identical_event() {
		$recipe              = $this->car_show();
		$recipe['event']['capacity'] = 300;
		$recipe['ticket_types'][0]['price_tiers'] = array(
			array(
				'until'       => '2027-03-01',
				'price_minor' => 2500,
			),
		);
		$recipe['ticket_types'][0]['sale_end'] = '2027-04-20';
		$first    = TWTK_Builder::apply( $recipe, array( 'allow_publish' => false ) );
		$exported = TWTK_Builder::export( $first['event_id'] );

		$this->assertSame( 1, $exported['schema'] );
		$this->assertSame( array(), TWTK_Builder::validate( $exported ), 'An export is always a valid recipe.' );
		$this->assertSame( 'Spring Corvette Classic 2027', $exported['event']['title'] );
		$this->assertSame( '2027-04-24T09:00:00', $exported['event']['start'] );
		$this->assertSame( 'City Park', $exported['event']['venue']['name'] );
		$this->assertSame( 300, $exported['event']['capacity'] );
		$keys = array_column( $exported['ticket_types'], 'key' );
		$this->assertSame( array( 'show-car', 'spectator' ), $keys, 'Keys survive because the map stores them.' );
		$this->assertSame( 'tshirt', $exported['addons'][0]['key'] );
		$this->assertSame( '2027-03-01', $exported['ticket_types'][0]['price_tiers'][0]['until'] );
		$this->assertSame( '2027-04-20', $exported['ticket_types'][0]['sale_end'] );
		$this->assertSame( 'draft', $exported['publish'] );

		// Applying the export elsewhere builds the same shape.
		$exported['event']['key'] = 'elsewhere';
		$copy                     = TWTK_Builder::apply( $exported, array( 'allow_publish' => false ) );
		$this->assertNotSame( $first['event_id'], $copy['event_id'] );
		$a = array_map( static fn( $r ) => array( $r['name'], $r['kind'], $r['price_minor'], $r['capacity'], $r['admits'] ), $this->type_rows( $first['event_id'] ) );
		$b = array_map( static fn( $r ) => array( $r['name'], $r['kind'], $r['price_minor'], $r['capacity'], $r['admits'] ), $this->type_rows( $copy['event_id'] ) );
		$this->assertSame( $a, $b );
	}

	public function test_duplicate_shifts_dates_and_resets_counters() {
		global $wpdb;
		$recipe                                  = $this->car_show();
		$recipe['ticket_types'][0]['sale_start'] = '2027-01-15';
		$recipe['ticket_types'][0]['sale_end']   = '2027-04-20';
		$recipe['ticket_types'][0]['price_tiers'] = array(
			array(
				'until'       => '2027-03-01',
				'price_minor' => 2500,
			),
		);
		$first = TWTK_Builder::apply( $recipe, array( 'allow_publish' => false ) );
		$show  = $first['types']['show-car'];
		TWTK_Capacity::reserve( $show, 4 );
		TWTK_Capacity::commit( $show, 3 );
		$sets_before    = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . TWTK_DB::table( 'question_sets' ) );
		$waivers_before = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . TWTK_DB::table( 'waivers' ) );

		$copy = TWTK_Builder::duplicate( $first['event_id'], array( 'shift' => '+1 year' ) );
		$this->assertIsArray( $copy );
		$this->assertTrue( $copy['created'] );
		$this->assertNotSame( $first['event_id'], $copy['event_id'] );
		$this->assertSame( 'draft', $copy['status'] );

		$meta = $GLOBALS['twtk_test_post_meta'][ $copy['event_id'] ];
		$this->assertSame( '2028-04-24 09:00:00', $meta['_twec_event_start_date'] );
		$this->assertSame( 'Spring Corvette Classic 2027 (copy)', $GLOBALS['twtk_test_posts'][ $copy['event_id'] ]->post_title );

		$new_show = TWTK_Ticket_Types::get( $copy['types']['show-car'] );
		$this->assertSame( 0, (int) $new_show['reserved'] );
		$this->assertSame( 0, (int) $new_show['sold'] );
		$this->assertSame( 3000, (int) $new_show['price_minor'] );
		$this->assertSame( '2028-04-20 23:59:59', $new_show['sale_end_gmt'] );
		$this->assertSame( '2028-03-01T23:59:59Z', TWTK_Ticket_Types::tiers( $new_show )[0]['until'] );

		$this->assertSame( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . TWTK_DB::table( 'orders' ) . ' WHERE event_id = ' . (int) $copy['event_id'] ) );
		$this->assertSame( $sets_before, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . TWTK_DB::table( 'question_sets' ) ), 'Question sets are shared, not cloned.' );
		$this->assertSame( $waivers_before, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . TWTK_DB::table( 'waivers' ) ), 'Waivers are shared, not cloned.' );
		$this->assertSame( (int) TWTK_Ticket_Types::get( $show )['question_set_id'], (int) $new_show['question_set_id'] );
		$this->assertSame( 3, (int) TWTK_Ticket_Types::get( $show )['sold'], 'The original keeps its sales.' );
	}

	public function test_duplicate_rejects_a_bad_shift_and_a_missing_event() {
		$this->assertSame( 'twtk_shift', TWTK_Builder::duplicate( 5, array( 'shift' => 'next tuesday; drop table' ) )->get_error_code() );
		$this->assertSame( 'twtk_event', TWTK_Builder::duplicate( 99999 )->get_error_code() );
	}

	public function test_template_filter_can_add_a_template() {
		add_filter(
			'twtk_recipe_templates',
			static function ( $templates ) {
				$templates['mine'] = array(
					'label'       => 'Mine',
					'description' => 'x',
					'recipe'      => array( 'schema' => 1 ),
				);
				return $templates;
			}
		);
		$this->assertArrayHasKey( 'mine', TWTK_Builder::templates() );
		$this->assertTrue( is_wp_error( TWTK_Builder::build_from_template( 'nope', array() ) ) );
		unset( $GLOBALS['twtk_test_filters']['twtk_recipe_templates'] );
	}
}
