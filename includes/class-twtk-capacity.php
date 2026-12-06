<?php
/**
 * Atomic capacity reservation (SPEC §6, R-020/R-022/R-025).
 *
 * @package PlanIt_Event_Tickets
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned custom table; table name comes from $wpdb->prefix, all values go through prepare().

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reserve, release and commit capacity with single conditional UPDATE statements.
 * Never read-then-write: the capacity check and the increment are one atomic statement.
 */
class TWTK_Capacity {

	/**
	 * Reserve seats for a pending order.
	 *
	 * @param int $type_id Ticket type ID.
	 * @param int $qty     Quantity (> 0).
	 * @return bool True when the whole quantity was reserved.
	 */
	public static function reserve( $type_id, $qty ) {
		global $wpdb;
		$type_id = (int) $type_id;
		$qty     = (int) $qty;
		if ( $type_id <= 0 || $qty <= 0 ) {
			return false;
		}
		$event_id = self::counted_event( $type_id );
		if ( $event_id > 0 && ! self::event_take( $event_id, $qty ) ) {
			return false; // The event-wide limit is reached.
		}
		$table = esc_sql( TWTK_DB::table( 'ticket_types' ) );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET reserved = reserved + %d WHERE id = %d AND status = 'active' AND ( capacity = 0 OR reserved + sold + %d <= capacity )",
				$qty,
				$type_id,
				$qty
			)
		);
		if ( 1 !== (int) $wpdb->rows_affected ) {
			if ( $event_id > 0 ) {
				self::event_give_back( $event_id, $qty );
			}
			return false;
		}
		return true;
	}

	/**
	 * Release a hold (expired, cancelled or failed order). Never goes below zero.
	 *
	 * @param int $type_id Ticket type ID.
	 * @param int $qty     Quantity.
	 * @return void
	 */
	public static function release( $type_id, $qty ) {
		global $wpdb;
		$qty = (int) $qty;
		if ( (int) $type_id <= 0 || $qty <= 0 ) {
			return;
		}
		$table = esc_sql( TWTK_DB::table( 'ticket_types' ) );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET reserved = GREATEST( reserved - %d, 0 ) WHERE id = %d",
				$qty,
				(int) $type_id
			)
		);
		$event_id = self::counted_event( (int) $type_id );
		if ( $event_id > 0 ) {
			self::event_give_back( $event_id, $qty );
		}
	}

	/**
	 * Turn a hold into a sale after payment.
	 *
	 * @param int $type_id Ticket type ID.
	 * @param int $qty     Quantity.
	 * @return void
	 */
	public static function commit( $type_id, $qty ) {
		global $wpdb;
		$qty = (int) $qty;
		if ( (int) $type_id <= 0 || $qty <= 0 ) {
			return;
		}
		$table = esc_sql( TWTK_DB::table( 'ticket_types' ) );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET reserved = GREATEST( reserved - %d, 0 ), sold = sold + %d WHERE id = %d",
				$qty,
				$qty,
				(int) $type_id
			)
		);
	}

	/**
	 * Sell directly without a prior hold (late payment after expiry). Honoured only if capacity remains.
	 *
	 * @param int $type_id Ticket type ID.
	 * @param int $qty     Quantity.
	 * @return bool
	 */
	public static function sell_without_hold( $type_id, $qty ) {
		global $wpdb;
		$qty = (int) $qty;
		if ( (int) $type_id <= 0 || $qty <= 0 ) {
			return false;
		}
		$event_id = self::counted_event( (int) $type_id );
		if ( $event_id > 0 && ! self::event_take( $event_id, $qty ) ) {
			return false;
		}
		$table = esc_sql( TWTK_DB::table( 'ticket_types' ) );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET sold = sold + %d WHERE id = %d AND ( capacity = 0 OR reserved + sold + %d <= capacity )",
				$qty,
				(int) $type_id,
				$qty
			)
		);
		if ( 1 !== (int) $wpdb->rows_affected ) {
			if ( $event_id > 0 ) {
				self::event_give_back( $event_id, $qty );
			}
			return false;
		}
		return true;
	}

	/**
	 * Undo a sale (refund with "make available again", or a failed multi-line late sale).
	 *
	 * @param int $type_id Ticket type ID.
	 * @param int $qty     Quantity.
	 * @return void
	 */
	public static function unsell( $type_id, $qty ) {
		global $wpdb;
		$qty = (int) $qty;
		if ( (int) $type_id <= 0 || $qty <= 0 ) {
			return;
		}
		$table = esc_sql( TWTK_DB::table( 'ticket_types' ) );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET sold = GREATEST( sold - %d, 0 ) WHERE id = %d",
				$qty,
				(int) $type_id
			)
		);
		$event_id = self::counted_event( (int) $type_id );
		if ( $event_id > 0 ) {
			self::event_give_back( $event_id, $qty );
		}
	}

	/**
	 * Reserve several lines; on any failure release the lines already reserved (R-022).
	 *
	 * @param array<int,int> $lines Map of ticket_type_id => qty.
	 * @return true|int The failing ticket type ID on failure.
	 */
	public static function reserve_many( array $lines ) {
		$done = array();
		foreach ( $lines as $type_id => $qty ) {
			if ( ! self::reserve( (int) $type_id, (int) $qty ) ) {
				foreach ( $done as $done_id => $done_qty ) {
					self::release( $done_id, $done_qty );
				}
				return (int) $type_id;
			}
			$done[ (int) $type_id ] = (int) $qty;
		}
		return true;
	}

	/**
	 * Change a ticket type's capacity without dropping below what is already held or sold (R-025).
	 *
	 * @param int $type_id  Ticket type ID.
	 * @param int $capacity New capacity (0 = unlimited).
	 * @return bool
	 */
	public static function set_capacity( $type_id, $capacity ) {
		global $wpdb;
		$type_id  = (int) $type_id;
		$capacity = max( 0, (int) $capacity );
		$table    = esc_sql( TWTK_DB::table( 'ticket_types' ) );
		$current  = $wpdb->get_var( $wpdb->prepare( "SELECT capacity FROM {$table} WHERE id = %d", $type_id ) );
		if ( null === $current ) {
			return false;
		}
		if ( (int) $current === $capacity ) {
			return true;
		}
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET capacity = %d WHERE id = %d AND ( %d = 0 OR reserved + sold <= %d )",
				$capacity,
				$type_id,
				$capacity,
				$capacity
			)
		);
		return 1 === (int) $wpdb->rows_affected;
	}

	/**
	 * Seats left for a type row (null = unlimited).
	 *
	 * @param array<string,mixed>|object $type Ticket type row.
	 * @return int|null
	 */
	public static function remaining( $type ) {
		$type     = (array) $type;
		$capacity = (int) ( isset( $type['capacity'] ) ? $type['capacity'] : 0 );
		if ( $capacity <= 0 ) {
			return null;
		}
		$used = (int) ( isset( $type['reserved'] ) ? $type['reserved'] : 0 ) + (int) ( isset( $type['sold'] ) ? $type['sold'] : 0 );
		return max( 0, $capacity - $used );
	}

	// ------------------------------------------------------------ Event-wide capacity (R-015).

	/**
	 * Event ID when this ticket type counts toward an event-wide limit that is set, else 0.
	 * Add-ons never count, and neither do events without a limit.
	 *
	 * @param int $type_id Ticket type ID.
	 * @return int
	 */
	private static function counted_event( $type_id ) {
		global $wpdb;
		$types = esc_sql( TWTK_DB::table( 'ticket_types' ) );
		$cap   = esc_sql( TWTK_DB::table( 'event_capacity' ) );
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT c.event_id FROM {$types} t INNER JOIN {$cap} c ON c.event_id = t.event_id WHERE t.id = %d AND t.kind = 'ticket' AND c.capacity > 0",
				(int) $type_id
			)
		);
	}

	/**
	 * Take seats from the event-wide limit in one conditional UPDATE.
	 *
	 * @param int $event_id Event ID.
	 * @param int $qty      Seats.
	 * @return bool
	 */
	private static function event_take( $event_id, $qty ) {
		global $wpdb;
		$cap = esc_sql( TWTK_DB::table( 'event_capacity' ) );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$cap} SET held = held + %d WHERE event_id = %d AND capacity > 0 AND held + %d <= capacity",
				(int) $qty,
				(int) $event_id,
				(int) $qty
			)
		);
		return 1 === (int) $wpdb->rows_affected;
	}

	/**
	 * Return seats to the event-wide limit. Never goes below zero.
	 *
	 * @param int $event_id Event ID.
	 * @param int $qty      Seats.
	 * @return void
	 */
	private static function event_give_back( $event_id, $qty ) {
		global $wpdb;
		$cap = esc_sql( TWTK_DB::table( 'event_capacity' ) );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$cap} SET held = GREATEST( held - %d, 0 ) WHERE event_id = %d",
				(int) $qty,
				(int) $event_id
			)
		);
	}

	/**
	 * Seats held or sold across the event's ticket types (add-ons excluded), counted from the types.
	 *
	 * @param int $event_id Event ID.
	 * @return int
	 */
	public static function event_counted( $event_id ) {
		global $wpdb;
		$types = esc_sql( TWTK_DB::table( 'ticket_types' ) );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(reserved + sold),0) FROM {$types} WHERE event_id = %d AND kind = 'ticket'", (int) $event_id ) );
	}

	/**
	 * The event-wide limit: capacity, seats held or sold, and seats left.
	 *
	 * @param int $event_id Event ID.
	 * @return array{capacity:int,held:int,remaining:int}|null Null when the event has no overall limit.
	 */
	public static function event_limit( $event_id ) {
		global $wpdb;
		$cap = esc_sql( TWTK_DB::table( 'event_capacity' ) );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT capacity, held FROM {$cap} WHERE event_id = %d AND capacity > 0", (int) $event_id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		return array(
			'capacity'  => (int) $row['capacity'],
			'held'      => (int) $row['held'],
			'remaining' => max( 0, (int) $row['capacity'] - (int) $row['held'] ),
		);
	}

	/**
	 * Set or clear the event-wide limit. Refuses a limit below what is already held or sold.
	 * Re-counts the held seats from the ticket types so any drift is repaired.
	 *
	 * @param int $event_id Event ID.
	 * @param int $capacity Limit (0 = no overall limit).
	 * @return bool
	 */
	public static function set_event_capacity( $event_id, $capacity ) {
		global $wpdb;
		$event_id = (int) $event_id;
		$capacity = max( 0, (int) $capacity );
		$cap      = esc_sql( TWTK_DB::table( 'event_capacity' ) );
		if ( $event_id < 1 ) {
			return false;
		}
		if ( 0 === $capacity ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$cap} WHERE event_id = %d", $event_id ) );
			return true;
		}
		$counted = self::event_counted( $event_id );
		if ( $capacity < $counted ) {
			return false;
		}
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$cap} (event_id, capacity, held, updated_gmt) VALUES (%d, %d, %d, %s) ON DUPLICATE KEY UPDATE capacity = VALUES(capacity), held = VALUES(held), updated_gmt = VALUES(updated_gmt)",
				$event_id,
				$capacity,
				$counted,
				TWTK_DB::now_gmt()
			)
		);
		return true;
	}

	/**
	 * Seats left for a ticket type: its own limit, and the event-wide limit when the event has one.
	 *
	 * @param array<string,mixed>|object $type Ticket type row.
	 * @return int|null Null = unlimited.
	 */
	public static function remaining_for( $type ) {
		$type = (array) $type;
		$left = self::remaining( $type );
		if ( isset( $type['kind'], $type['event_id'] ) && 'ticket' === $type['kind'] ) {
			$limit = self::event_limit( (int) $type['event_id'] );
			if ( null !== $limit ) {
				$left = null === $left ? $limit['remaining'] : min( $left, $limit['remaining'] );
			}
		}
		return $left;
	}
}
