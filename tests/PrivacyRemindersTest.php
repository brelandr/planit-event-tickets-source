<?php
/**
 * Reminders (R-056), email retry (R-058), privacy exporter/eraser/retention (R-090..R-092, acceptance test 10).
 */
class PrivacyRemindersTest extends TWTK_DB_Test_Case {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['twtk_test_mails']         = array();
		$GLOBALS['twtk_test_post_meta']     = array();
		$GLOBALS['twtk_test_get_posts']     = array( 10 );
		$GLOBALS['twtk_test_mail_fail']     = 0;
		$GLOBALS['twtk_test_mail_attempts'] = 0;
		$GLOBALS['twtk_test_filters']       = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['twtk_test_get_posts'], $GLOBALS['twtk_test_mail_fail'], $GLOBALS['twtk_test_mail_attempts'] );
		$GLOBALS['twtk_test_filters']   = array();
		$GLOBALS['twtk_test_post_meta'] = array();
	}

	private function settings( array $values ): void {
		$GLOBALS['twtk_test_options']['twtk_settings'] = $values;
		TWTK_Settings::flush_cache();
	}

	/**
	 * A paid order of one ticket for event 10, paid $paid_ago seconds before $now.
	 */
	private function paid_order( int $now, int $paid_ago, string $email = 'pat@example.com', array $answers = array() ): int {
		global $wpdb;
		$type_id = $this->make_type( array( 'capacity' => 0 ) );
		$type    = TWTK_Ticket_Types::get( $type_id );
		TWTK_Capacity::sell_without_hold( $type_id, 1 );
		$order_id = TWTK_Orders::create(
			array(
				'event_id'         => 10,
				'buyer_name'       => 'Pat Buyer',
				'buyer_email'      => $email,
				'buyer_phone'      => '555-0100',
				'ip_hash'          => 'hash123',
				'currency'         => 'usd',
				'subtotal_minor'   => 1000,
				'total_minor'      => 1000,
				'gateway'          => 'stripe',
				'hold_expires_gmt' => TWTK_DB::now_gmt( $now + 1800 ),
			),
			array(
				array(
					'type'             => $type,
					'qty'              => 1,
					'unit_price_minor' => 1000,
					'attendees'        => array(
						array( 'name' => 'Guest One', 'email' => $email, 'answers' => $answers ),
					),
				),
			)
		);
		TWTK_Orders::mark_paid( $order_id, array( 'notify' => false, 'gateway_payment_id' => 'pi_keep_me' ) );
		$wpdb->update( TWTK_DB::table( 'orders' ), array( 'paid_at_gmt' => TWTK_DB::now_gmt( $now - $paid_ago ) ), array( 'id' => $order_id ) );
		return $order_id;
	}

	private function event_starts( int $at ): void {
		$GLOBALS['twtk_test_post_meta'][10] = array(
			'_twec_event_start_date' => gmdate( 'Y-m-d', $at ),
			'_twec_event_start_time' => gmdate( 'H:i', $at ),
		);
	}

	// ------------------------------------------------------------ Reminders.

	public function test_reminder_goes_once_and_only_to_paid_orders_that_paid_before_the_window() {
		$now = 1800000000;
		$this->settings( array( 'reminder_days' => 2 ) );
		$this->event_starts( $now + DAY_IN_SECONDS ); // Tomorrow.

		$early  = $this->paid_order( $now, 5 * DAY_IN_SECONDS, 'early@example.com' );
		$late   = $this->paid_order( $now, 60, 'late@example.com' ); // Paid after the window opened: the receipt was the reminder.
		$refund = $this->paid_order( $now, 5 * DAY_IN_SECONDS, 'refunded@example.com' );
		global $wpdb;
		$wpdb->update( TWTK_DB::table( 'orders' ), array( 'status' => 'refunded' ), array( 'id' => $refund ) );

		$this->assertSame( 1, TWTK_Reminders::run( $now ) );
		$this->assertCount( 1, $GLOBALS['twtk_test_mails'] );
		$this->assertSame( 'early@example.com', $GLOBALS['twtk_test_mails'][0]['to'] );

		$this->assertSame( 0, TWTK_Reminders::run( $now ), 'A second run does not send again.' );
		$this->assertNotNull( TWTK_Orders::get( $early )['reminder_sent_gmt'] );
		$this->assertNull( TWTK_Orders::get( $late )['reminder_sent_gmt'] );
	}

	public function test_two_simultaneous_claims_send_one_reminder() {
		$now = 1800000000;
		$this->settings( array( 'reminder_days' => 2 ) );
		$this->event_starts( $now + DAY_IN_SECONDS );
		$order = $this->paid_order( $now, 5 * DAY_IN_SECONDS );

		$this->assertTrue( TWTK_Reminders::send_for_order( $order, $now ) );
		$this->assertFalse( TWTK_Reminders::send_for_order( $order, $now ), 'The second caller loses the claim.' );
		$this->assertCount( 1, $GLOBALS['twtk_test_mails'] );
	}

	public function test_skip_flag_zero_days_and_started_events_send_nothing() {
		$now = 1800000000;
		$this->paid_order( $now, 5 * DAY_IN_SECONDS );

		$this->settings( array( 'reminder_days' => 2 ) );
		$this->event_starts( $now + DAY_IN_SECONDS );
		$GLOBALS['twtk_test_post_meta'][10][ TWTK_Reminders::SKIP_META ] = 'yes';
		$this->assertSame( 0, TWTK_Reminders::run( $now ), 'The per-event skip flag is respected.' );

		unset( $GLOBALS['twtk_test_post_meta'][10][ TWTK_Reminders::SKIP_META ] );
		$this->settings( array( 'reminder_days' => 0 ) );
		$this->assertSame( 0, TWTK_Reminders::run( $now ), 'Zero days turns reminders off.' );

		$this->settings( array( 'reminder_days' => 2 ) );
		$this->event_starts( $now - HOUR_IN_SECONDS );
		$this->assertSame( 0, TWTK_Reminders::run( $now ), 'No reminder once the event has started.' );
		$this->assertCount( 0, $GLOBALS['twtk_test_mails'] );
	}

	public function test_a_filter_can_skip_a_reminder() {
		$now = 1800000000;
		$this->settings( array( 'reminder_days' => 2 ) );
		$this->event_starts( $now + DAY_IN_SECONDS );
		$this->paid_order( $now, 5 * DAY_IN_SECONDS );
		$GLOBALS['twtk_test_filters']['twtk_send_reminder'] = array(
			static function () {
				return false;
			},
		);
		$this->assertSame( 0, TWTK_Reminders::run( $now ) );
		$this->assertCount( 0, $GLOBALS['twtk_test_mails'] );
	}

	// ------------------------------------------------------------ Email retry.

	public function test_a_failed_email_is_retried_once() {
		$now   = 1800000000;
		$order = TWTK_Orders::get( $this->paid_order( $now, 100 ) );

		$GLOBALS['twtk_test_mail_fail'] = 1;
		$this->assertTrue( TWTK_Email::send_reminder( $order ), 'The second attempt succeeds.' );
		$this->assertSame( 2, $GLOBALS['twtk_test_mail_attempts'] );
		$this->assertCount( 1, $GLOBALS['twtk_test_mails'] );

		$GLOBALS['twtk_test_mail_fail']     = 5;
		$GLOBALS['twtk_test_mail_attempts'] = 0;
		$this->assertFalse( TWTK_Email::send_reminder( $order ), 'Two failures report failure.' );
		$this->assertSame( 2, $GLOBALS['twtk_test_mail_attempts'], 'Exactly one retry, never a loop.' );
	}

	// ------------------------------------------------------------ Privacy.

	public function test_exporter_returns_the_persons_data_and_nobody_elses() {
		$now  = 1800000000;
		$mine = $this->paid_order( $now, 100, 'pat@example.com' );
		$this->paid_order( $now, 100, 'other@example.com' );

		$export = TWTK_Privacy::export( 'pat@example.com', 1 );
		$this->assertTrue( $export['done'] );
		$this->assertCount( 1, $export['data'] );
		$this->assertSame( 'twtk-order-' . $mine, $export['data'][0]['item_id'] );
		$flat = wp_json_encode( $export['data'] );
		$this->assertStringContainsString( 'Pat Buyer', $flat );
		$this->assertStringContainsString( '555-0100', $flat );
		$this->assertStringNotContainsString( 'other@example.com', $flat );
	}

	public function test_exporter_pages_through_many_orders() {
		$now = 1800000000;
		for ( $i = 0; $i < TWTK_Privacy::PER_PAGE + 2; $i++ ) {
			$this->paid_order( $now, 100, 'many@example.com' );
		}
		$first = TWTK_Privacy::export( 'many@example.com', 1 );
		$this->assertFalse( $first['done'] );
		$this->assertCount( TWTK_Privacy::PER_PAGE, $first['data'] );
		$second = TWTK_Privacy::export( 'many@example.com', 2 );
		$this->assertTrue( $second['done'] );
		$this->assertCount( 2, $second['data'] );
	}

	/**
	 * Acceptance test 10: erase a person; amounts and references stay, identity goes.
	 */
	public function test_eraser_removes_identity_and_keeps_the_money_trail() {
		global $wpdb;
		$now   = 1800000000;
		$keep  = $this->paid_order( $now, 100, 'erase@example.com', array( 'diet' => 'Vegan' ) );
		$other = $this->paid_order( $now, 100, 'stay@example.com' );
		$wpdb->insert( TWTK_DB::table( 'waivers' ), array( 'title' => 'W', 'version' => 1, 'content_hash' => str_repeat( 'd', 64 ), 'created_gmt' => TWTK_DB::now_gmt() ) );
		$wpdb->insert(
			TWTK_DB::table( 'acceptances' ),
			array(
				'order_id'        => $keep,
				'waiver_id'       => (int) $wpdb->insert_id,
				'version'         => 1,
				'accepted_gmt'    => TWTK_DB::now_gmt(),
				'typed_name'      => 'Pat Buyer',
				'ip_value'        => '203.0.113.9',
				'user_agent_hash' => str_repeat( 'e', 64 ),
			)
		);
		$wpdb->insert( TWTK_DB::table( 'refunds' ), array( 'order_id' => $keep, 'gateway' => 'stripe', 'amount_minor' => 200, 'currency' => 'usd', 'status' => 'succeeded', 'created_gmt' => TWTK_DB::now_gmt() ) );

		$result = TWTK_Privacy::erase( 'erase@example.com', 1 );
		$this->assertTrue( $result['items_removed'] );
		$this->assertTrue( $result['items_retained'], 'The eraser reports that financial records were kept.' );
		$this->assertTrue( $result['done'] );

		$order = TWTK_Orders::get( $keep );
		$this->assertSame( TWTK_Privacy::ERASED_NAME, $order['buyer_name'] );
		$this->assertSame( '', $order['buyer_email'] );
		$this->assertSame( '', $order['buyer_phone'] );
		$this->assertSame( '', $order['ip_hash'] );
		$this->assertSame( 1000, (int) $order['total_minor'], 'Amount stays.' );
		$this->assertSame( 'usd', $order['currency'] );
		$this->assertSame( 'pi_keep_me', $order['gateway_payment_id'], 'Payment reference stays.' );
		$this->assertSame( 'paid', $order['status'] );

		$ticket = TWTK_Tickets::get_by_order( $keep )[0];
		$this->assertSame( TWTK_Privacy::ERASED_NAME, $ticket['attendee_name'] );
		$this->assertSame( '', $ticket['attendee_email'] );
		$this->assertNull( $ticket['answers_json'] );
		$this->assertSame( 'valid', $ticket['status'], 'The ticket row itself is not deleted.' );

		$accept = TWTK_Waivers::for_order( $keep )[0];
		$this->assertSame( '', $accept['typed_name'] );
		$this->assertSame( '', $accept['ip_value'] );
		$this->assertSame( str_repeat( 'd', 64 ), (string) $wpdb->get_var( 'SELECT content_hash FROM ' . TWTK_DB::table( 'waivers' ) . ' LIMIT 1' ), 'The waiver text itself is untouched.' );

		$this->assertSame( 200, (int) $wpdb->get_var( 'SELECT amount_minor FROM ' . TWTK_DB::table( 'refunds' ) . ' WHERE order_id = ' . (int) $keep ), 'Refund records stay.' );

		$this->assertSame( array(), TWTK_Privacy::export( 'erase@example.com', 1 )['data'], 'Nothing is left to export for that email.' );
		$this->assertSame( 'stay@example.com', TWTK_Orders::get( $other )['buyer_email'], 'Other people are untouched.' );
	}

	public function test_erasing_an_attendee_on_someone_elses_order_blanks_only_their_ticket() {
		global $wpdb;
		$now   = 1800000000;
		$order = $this->paid_order( $now, 100, 'buyer@example.com' );
		$wpdb->update( TWTK_DB::table( 'tickets' ), array( 'attendee_email' => 'friend@example.com', 'attendee_name' => 'Friend' ), array( 'order_id' => $order ) );

		$result = TWTK_Privacy::erase( 'friend@example.com', 1 );
		$this->assertTrue( $result['items_removed'] );
		$this->assertSame( 'buyer@example.com', TWTK_Orders::get( $order )['buyer_email'], 'The buyer is not erased.' );
		$this->assertSame( TWTK_Privacy::ERASED_NAME, TWTK_Tickets::get_by_order( $order )[0]['attendee_name'] );
	}

	public function test_policy_text_and_registration() {
		$exporters = TWTK_Privacy::register_exporter( array() );
		$erasers   = TWTK_Privacy::register_eraser( array() );
		$this->assertArrayHasKey( 'planit-event-tickets', $exporters );
		$this->assertArrayHasKey( 'planit-event-tickets', $erasers );
		$this->assertIsCallable( $exporters['planit-event-tickets']['callback'] );
		$this->assertIsCallable( $erasers['planit-event-tickets']['callback'] );
	}

	// ------------------------------------------------------------ Retention.

	public function test_retention_blanks_answers_and_waiver_identity_after_the_window() {
		global $wpdb;
		$now   = 1800000000;
		$order = $this->paid_order( $now, 100, 'pat@example.com', array( 'diet' => 'Vegan' ) );
		$wpdb->update( TWTK_DB::table( 'orders' ), array( 'answers_json' => '{"sets":{}}' ), array( 'id' => $order ) );
		$wpdb->insert( TWTK_DB::table( 'waivers' ), array( 'title' => 'W', 'version' => 1, 'content_hash' => str_repeat( 'f', 64 ), 'created_gmt' => TWTK_DB::now_gmt() ) );
		$wpdb->insert( TWTK_DB::table( 'acceptances' ), array( 'order_id' => $order, 'waiver_id' => (int) $wpdb->insert_id, 'version' => 1, 'accepted_gmt' => TWTK_DB::now_gmt(), 'typed_name' => 'Pat', 'ip_value' => '203.0.113.9' ) );

		$this->settings( array( 'retention_days' => 0 ) );
		$this->assertSame( 0, TWTK_Privacy::run_retention( $now ), 'Retention is off by default.' );
		$this->assertNotNull( TWTK_Tickets::get_by_order( $order )[0]['answers_json'] );

		$this->settings( array( 'retention_days' => 30 ) );
		$this->assertSame( 1, TWTK_Privacy::run_retention( $now ) );

		$this->assertNull( TWTK_Tickets::get_by_order( $order )[0]['answers_json'] );
		$this->assertNull( TWTK_Orders::get( $order )['answers_json'] );
		$accept = TWTK_Waivers::for_order( $order )[0];
		$this->assertSame( '', $accept['typed_name'] );
		$this->assertSame( '', $accept['ip_value'] );
		$this->assertSame( 'pat@example.com', TWTK_Orders::get( $order )['buyer_email'], 'Retention keeps the order identity; erasure on request removes it.' );
		$this->assertSame( 'yes', $GLOBALS['twtk_test_post_meta'][10][ TWTK_Privacy::RETENTION_FLAG ] );
	}
}
