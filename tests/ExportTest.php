<?php
/**
 * CSV exports, roster and reports (R-066, R-083, R-084, R-111).
 */
class ExportTest extends TWTK_DB_Test_Case {

	/**
	 * Parse CSV text into rows.
	 *
	 * @return array<int,array<int,string>>
	 */
	private function parse( string $csv ): array {
		$rows   = array();
		$stream = fopen( 'php://memory', 'w+' );
		fwrite( $stream, $csv );
		rewind( $stream );
		while ( false !== ( $row = fgetcsv( $stream, 0, ',', '"', '\\' ) ) ) {
			$rows[] = $row;
		}
		fclose( $stream );
		return $rows;
	}

	private function run_export( string $method, int $event_id ): string {
		$stream = fopen( 'php://memory', 'w+' );
		TWTK_Export::$method( $event_id, $stream );
		rewind( $stream );
		$csv = (string) stream_get_contents( $stream );
		fclose( $stream );
		return $csv;
	}

	/**
	 * Event 10 with a question set, one paid order of two tickets, a waiver and one check-in.
	 *
	 * @return array{order:int,type:int,tickets:array<int,array<string,mixed>>}
	 */
	private function seed_event(): array {
		global $wpdb;
		$set_id = TWTK_Questions::save_set(
			0,
			'Trail questions',
			array(
				array( 'id' => 'diet', 'type' => 'text', 'label' => 'Diet', 'scope' => 'ticket', 'door' => true ),
				array( 'id' => 'ref', 'type' => 'text', 'label' => 'Reference', 'scope' => 'order' ),
			)
		);
		$this->assertIsInt( $set_id );
		$type_id = $this->make_type( array( 'question_set_id' => $set_id, 'name' => 'Adult' ) );
		$this->assertTrue( TWTK_Capacity::reserve( $type_id, 2 ) );
		$type     = TWTK_Ticket_Types::get( $type_id );
		$order_id = TWTK_Orders::create(
			array(
				'event_id'         => 10,
				'buyer_name'       => 'Pat Buyer',
				'buyer_email'      => 'pat@example.com',
				'currency'         => 'usd',
				'subtotal_minor'   => 2000,
				'total_minor'      => 2000,
				'gateway'          => 'stripe',
				'hold_expires_gmt' => TWTK_DB::now_gmt( time() + 1800 ),
				'answers_json'     => wp_json_encode( array( 'sets' => array( $set_id => array( 'v' => 1, 'a' => array( 'ref' => 'R-1' ) ) ) ) ),
			),
			array(
				array(
					'type'             => $type,
					'qty'              => 2,
					'unit_price_minor' => 1000,
					'attendees'        => array(
						array( 'name' => '=HYPERLINK("http://evil.test","x")', 'answers' => array( 'diet' => '+cmd|calc' ) ),
						array( 'name' => 'Zed Guest', 'email' => 'zed@example.com', 'answers' => array( 'diet' => 'Vegan' ) ),
					),
				),
			)
		);
		TWTK_Orders::mark_paid( $order_id, array( 'notify' => false, 'gateway_payment_id' => 'pi_x' ) );

		$wpdb->insert( TWTK_DB::table( 'waivers' ), array( 'title' => 'Liability', 'version' => 3, 'content_hash' => str_repeat( 'a', 64 ), 'created_gmt' => TWTK_DB::now_gmt() ) );
		$waiver_id = (int) $wpdb->insert_id;
		$wpdb->insert( TWTK_DB::table( 'acceptances' ), array( 'order_id' => $order_id, 'waiver_id' => $waiver_id, 'version' => 3, 'accepted_gmt' => '2026-06-01 12:00:00', 'typed_name' => 'Pat Buyer' ) );

		$tickets = TWTK_Tickets::get_by_order( $order_id );
		$wpdb->insert( TWTK_DB::table( 'checkins' ), array( 'ticket_id' => (int) $tickets[1]['id'], 'event_id' => 10, 'scanned_gmt' => '2026-06-20 09:30:00', 'result' => 'ok' ) );
		$wpdb->update( TWTK_DB::table( 'tickets' ), array( 'checkins_used' => 1 ), array( 'id' => (int) $tickets[1]['id'] ) );

		return array(
			'order'   => $order_id,
			'type'    => $type_id,
			'tickets' => $tickets,
		);
	}

	public function test_cell_neutralises_spreadsheet_formulas() {
		foreach ( array( '=1+1', '+SUM(A1)', '-2+3', '@SUM(1)', "\tcmd", "\rcmd" ) as $evil ) {
			$this->assertSame( "'" . $evil, TWTK_Export::cell( $evil ), 'Starts a formula: ' . json_encode( $evil ) );
		}
		$this->assertSame( 'Normal text', TWTK_Export::cell( 'Normal text' ) );
		$this->assertSame( '', TWTK_Export::cell( '' ) );
		$this->assertSame( 5, TWTK_Export::cell( 5 ), 'Real numbers stay numbers.' );
		$this->assertSame( 'a=b', TWTK_Export::cell( 'a=b' ), 'Only a leading character matters.' );
	}

	public function test_attendee_export_has_a_column_per_question_waiver_and_checkin_data() {
		$this->seed_event();
		$rows = $this->parse( $this->run_export( 'stream_attendees', 10 ) );
		$head = array_shift( $rows );

		$this->assertContains( 'Diet', $head );
		$this->assertContains( 'Reference', $head, 'Order-level questions appear too.' );
		$this->assertCount( 2, $rows );

		$col = array_flip( $head );
		$by  = array();
		foreach ( $rows as $row ) {
			$by[ $row[ $col['Attendee email'] ] ] = $row;
		}
		$zed = $by['zed@example.com'];
		$this->assertSame( 'Vegan', $zed[ $col['Diet'] ] );
		$this->assertSame( 'R-1', $zed[ $col['Reference'] ] );
		$this->assertSame( 'Liability', $zed[ $col['Waiver'] ] );
		$this->assertSame( '3', $zed[ $col['Waiver version'] ] );
		$this->assertSame( '2026-06-01 12:00:00', $zed[ $col['Waiver accepted (UTC)'] ] );
		$this->assertSame( '2026-06-20 09:30:00', $zed[ $col['First check-in (UTC)'] ] );
		$this->assertSame( 'Adult', $zed[ $col['Ticket type'] ] );
		$this->assertSame( 'Pat Buyer', $zed[ $col['Buyer name'] ] );

		$other = $by[''];
		$this->assertSame( "'=HYPERLINK(\"http://evil.test\",\"x\")", $other[ $col['Attendee name'] ], 'A name that is a formula is neutralised.' );
		$this->assertSame( "'+cmd|calc", $other[ $col['Diet'] ] );
		$this->assertSame( '', $other[ $col['First check-in (UTC)'] ] );
	}

	public function test_orders_export_uses_decimal_money_and_skips_unpaid_checkouts() {
		$seed = $this->seed_event();
		global $wpdb;
		$wpdb->update( TWTK_DB::table( 'orders' ), array( 'status' => 'partially_refunded', 'refunded_minor' => 500 ), array( 'id' => $seed['order'] ) );
		$wpdb->insert( TWTK_DB::table( 'orders' ), array( 'order_key' => str_repeat( 'b', 32 ), 'event_id' => 10, 'status' => 'pending', 'created_gmt' => TWTK_DB::now_gmt(), 'updated_gmt' => TWTK_DB::now_gmt() ) );

		$rows = $this->parse( $this->run_export( 'stream_orders', 10 ) );
		$head = array_shift( $rows );
		$col  = array_flip( $head );
		$this->assertCount( 1, $rows, 'The pending checkout is not exported.' );
		$row = $rows[0];
		$this->assertSame( '20.00', $row[ $col['Total'] ] );
		$this->assertSame( '5.00', $row[ $col['Refunded'] ] );
		$this->assertSame( '15.00', $row[ $col['Net'] ] );
		$this->assertSame( 'USD', $row[ $col['Currency'] ] );
		$this->assertSame( '2 x Adult', $row[ $col['Tickets'] ] );
		$this->assertSame( 'pi_x', $row[ $col['Payment reference'] ] );
		$this->assertSame( 'R-1', $row[ $col['Reference'] ] );
	}

	public function test_roster_is_alphabetical_valid_tickets_only_with_door_notes() {
		$seed = $this->seed_event();
		global $wpdb;
		$wpdb->update( TWTK_DB::table( 'tickets' ), array( 'attendee_name' => 'Amy Adams' ), array( 'id' => (int) $seed['tickets'][1]['id'] ) );
		$wpdb->update( TWTK_DB::table( 'tickets' ), array( 'attendee_name' => 'Zoe Zane' ), array( 'id' => (int) $seed['tickets'][0]['id'] ) );

		$qc   = TWTK_Export::question_columns( 10 );
		$page = TWTK_Export::roster_page( 10, 0, 50, $qc, TWTK_Export::type_names( 10 ) );
		$this->assertSame( array( 'Amy Adams', 'Zoe Zane' ), array_column( $page, 'name' ) );
		$this->assertSame( array( 'Diet' => 'Vegan' ), $page[0]['door'] );
		$this->assertSame( 1, $page[0]['used'] );

		$wpdb->update( TWTK_DB::table( 'tickets' ), array( 'status' => 'void' ), array( 'id' => (int) $seed['tickets'][0]['id'] ) );
		$page = TWTK_Export::roster_page( 10, 0, 50, $qc, TWTK_Export::type_names( 10 ) );
		$this->assertSame( array( 'Amy Adams' ), array_column( $page, 'name' ), 'Void tickets are not on the roster.' );
	}

	public function test_reports_add_up() {
		$seed = $this->seed_event();
		global $wpdb;
		$wpdb->update( TWTK_DB::table( 'orders' ), array( 'status' => 'partially_refunded', 'refunded_minor' => 500, 'paid_at_gmt' => '2026-06-02 10:00:00' ), array( 'id' => $seed['order'] ) );

		$totals = TWTK_Reports::totals( 10 );
		$this->assertSame(
			array( 'orders' => 1, 'gross' => 2000, 'refunded' => 500, 'net' => 1500 ),
			$totals['usd']
		);

		$days = TWTK_Reports::sales_by_day( 10 );
		$this->assertCount( 1, $days );
		$this->assertSame( '2026-06-02', $days[0]['day'] );
		$this->assertSame( 2, $days[0]['tickets'] );
		$this->assertSame( 1500, $days[0]['net'] );

		$cap = TWTK_Reports::capacity( 10 );
		$this->assertSame( 2, $cap[0]['qty'] );
		$this->assertSame( 2000, $cap[0]['gross'] );
		$this->assertSame( 3, $cap[0]['remaining'], 'Capacity 5 with 2 reserved or sold.' );

		$over = TWTK_Reports::overview();
		$this->assertSame( 10, $over[0]['event_id'] );
		$this->assertSame( 2, $over[0]['tickets'] );
		$this->assertSame( 1500, $over[0]['money']['usd']['net'] );

		$this->assertSame( array( 'disputed' => 0, 'unmapped_refunds' => 0 ), TWTK_Reports::attention( 10 ) );
	}

	/**
	 * R-111: 5,000 orders must not cost a query per row.
	 */
	public function test_five_thousand_orders_do_not_run_a_query_per_row() {
		global $wpdb;
		$count   = 5000;
		$type_id = $this->make_type( array( 'capacity' => 0, 'name' => 'General' ) );
		$now     = TWTK_DB::now_gmt();
		$wpdb->insert( TWTK_DB::table( 'waivers' ), array( 'title' => 'Waiver', 'version' => 1, 'content_hash' => str_repeat( 'c', 64 ), 'created_gmt' => $now ) );
		$waiver_id = (int) $wpdb->insert_id;

		foreach ( array_chunk( range( 1, $count ), 1000 ) as $chunk ) {
			$orders = array();
			foreach ( $chunk as $i ) {
				$orders[] = sprintf( "(%d,'%s',20,'paid','Buyer %d','b%d@example.test','usd',1000,1000,'%s','%s','%s')", $i, md5( 'o' . $i ), $i, $i, $now, $now, $now );
			}
			$wpdb->raw( 'INSERT INTO `' . TWTK_DB::table( 'orders' ) . '` (id,order_key,event_id,status,buyer_name,buyer_email,currency,subtotal_minor,total_minor,paid_at_gmt,created_gmt,updated_gmt) VALUES ' . implode( ',', $orders ) );

			$items   = array();
			$tickets = array();
			$accept  = array();
			foreach ( $chunk as $i ) {
				$items[]   = sprintf( "(%d,%d,'General',1,1000,1000)", $i, $type_id );
				$tickets[] = sprintf( "(%d,20,%d,'%s','%s','valid','Guest %d','%s')", $i, $type_id, 'C' . str_pad( (string) $i, 4, '0', STR_PAD_LEFT ) . '-ABCD', 'secret' . $i, $i, $now );
				$accept[]  = sprintf( "(%d,%d,1,'%s')", $i, $waiver_id, $now );
			}
			$wpdb->raw( 'INSERT INTO `' . TWTK_DB::table( 'order_items' ) . '` (order_id,ticket_type_id,name_snapshot,qty,unit_price_minor,line_total_minor) VALUES ' . implode( ',', $items ) );
			$wpdb->raw( 'INSERT INTO `' . TWTK_DB::table( 'tickets' ) . '` (order_id,event_id,ticket_type_id,ticket_code,secret,status,attendee_name,created_gmt) VALUES ' . implode( ',', $tickets ) );
			$wpdb->raw( 'INSERT INTO `' . TWTK_DB::table( 'acceptances' ) . '` (order_id,waiver_id,version,accepted_gmt) VALUES ' . implode( ',', $accept ) );
		}

		$before = $wpdb->num_queries;
		$csv    = $this->run_export( 'stream_orders', 20 );
		$used   = $wpdb->num_queries - $before;
		$this->assertCount( $count + 1, $this->parse( $csv ) );
		$this->assertLessThan( 40, $used, "Orders export ran $used queries for $count orders." );

		$before = $wpdb->num_queries;
		$csv    = $this->run_export( 'stream_attendees', 20 );
		$used   = $wpdb->num_queries - $before;
		$this->assertCount( $count + 1, $this->parse( $csv ) );
		$this->assertLessThan( 80, $used, "Attendee export ran $used queries for $count tickets." );

		$before = $wpdb->num_queries;
		TWTK_Reports::totals( 20 );
		TWTK_Reports::sales_by_day( 20 );
		TWTK_Reports::capacity( 20 );
		TWTK_Reports::overview();
		TWTK_Reports::attention( 20 );
		$this->assertLessThan( 12, $wpdb->num_queries - $before, 'Reports are aggregate queries only.' );

		$qc     = TWTK_Export::question_columns( 20 );
		$types  = TWTK_Export::type_names( 20 );
		$before = $wpdb->num_queries;
		$page   = TWTK_Export::roster_page( 20, 0, 500, $qc, $types );
		$this->assertCount( 500, $page );
		$this->assertSame( 1, $wpdb->num_queries - $before, 'A roster page is one query.' );
	}
}
