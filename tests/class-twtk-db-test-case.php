<?php
/**
 * Base class for tests that need the database.
 *
 * @package PlanIt_Event_Tickets
 */

use PHPUnit\Framework\TestCase;

abstract class TWTK_DB_Test_Case extends TestCase {

	/**
	 * Skip unless a DB is configured, then (re)create the schema.
	 */
	protected function setUp(): void {
		global $wpdb;
		if ( ! $wpdb->has_db() ) {
			$this->markTestSkipped( 'No test database configured (see tests/run-db-tests.sh).' );
		}
		foreach ( TWTK_Install::table_names() as $short ) {
			$wpdb->raw( 'DROP TABLE IF EXISTS `' . TWTK_DB::table( $short ) . '`' );
		}
		TWTK_Install::create_tables();
		$GLOBALS['twtk_test_options'] = array();
		TWTK_Settings::flush_cache();
	}

	/**
	 * Insert a ticket type and return its ID.
	 *
	 * @param array<string,mixed> $overrides Column overrides.
	 * @return int
	 */
	protected function make_type( array $overrides = array() ): int {
		global $wpdb;
		$now = TWTK_DB::now_gmt();
		$row = array_merge(
			array(
				'event_id'         => 10,
				'kind'             => 'ticket',
				'name'             => 'General',
				'price_minor'      => 1000,
				'currency'         => 'usd',
				'capacity'         => 5,
				'min_per_order'    => 1,
				'max_per_order'    => 10,
				'admits'           => 1,
				'checkins_allowed' => 1,
				'status'           => 'active',
				'created_gmt'      => $now,
				'updated_gmt'      => $now,
			),
			$overrides
		);
		$wpdb->insert( TWTK_DB::table( 'ticket_types' ), $row );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Read counters of a ticket type.
	 *
	 * @param int $id Type ID.
	 * @return array<string,int>
	 */
	protected function counters( int $id ): array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT capacity, reserved, sold FROM ' . TWTK_DB::table( 'ticket_types' ) . ' WHERE id = %d', $id ), ARRAY_A );
		return array_map( 'intval', $row );
	}
}
