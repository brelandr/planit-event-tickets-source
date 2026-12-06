<?php
/**
 * Sales and capacity reports (R-084). Aggregate queries only, so cost does not grow with order count.
 *
 * "Gross" is the total of orders that were paid (including ones later refunded or disputed). "Net" is gross minus
 * the amount refunded. All money is integer minor units per currency, never mixed across currencies.
 *
 * @package PlanIt_Event_Tickets
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Plugin-owned custom tables; names from $wpdb->prefix, values bound.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Report queries.
 */
class TWTK_Reports {

	/**
	 * Order statuses that count as a completed sale.
	 */
	const SALE_STATUSES = array( 'paid', 'partially_refunded', 'refunded', 'disputed' );

	/**
	 * Quoted status list for SQL (fixed values).
	 *
	 * @return string
	 */
	private static function sale_list() {
		return "'" . implode( "','", self::SALE_STATUSES ) . "'";
	}

	/**
	 * Totals per currency for one event.
	 *
	 * @param int $event_id Event ID.
	 * @return array<string,array{orders:int,gross:int,refunded:int,net:int}> Currency => totals.
	 */
	public static function totals( $event_id ) {
		global $wpdb;
		$orders = esc_sql( TWTK_DB::table( 'orders' ) );
		$list   = self::sale_list();
		$rows   = $wpdb->get_results(
			$wpdb->prepare( "SELECT currency, COUNT(*) AS orders, COALESCE(SUM(total_minor),0) AS gross, COALESCE(SUM(refunded_minor),0) AS refunded FROM {$orders} WHERE event_id = %d AND status IN ({$list}) GROUP BY currency ORDER BY currency", (int) $event_id ),
			ARRAY_A
		);
		$out    = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (string) $row['currency'] ] = array(
				'orders'   => (int) $row['orders'],
				'gross'    => (int) $row['gross'],
				'refunded' => (int) $row['refunded'],
				'net'      => (int) $row['gross'] - (int) $row['refunded'],
			);
		}
		return $out;
	}

	/**
	 * Orders in a state that needs a person (disputed, or a dashboard refund nobody mapped to tickets).
	 *
	 * @param int $event_id Event ID.
	 * @return array{disputed:int,unmapped_refunds:int}
	 */
	public static function attention( $event_id ) {
		global $wpdb;
		$orders  = esc_sql( TWTK_DB::table( 'orders' ) );
		$refunds = esc_sql( TWTK_DB::table( 'refunds' ) );
		return array(
			'disputed'         => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$orders} WHERE event_id = %d AND status = 'disputed'", (int) $event_id ) ),
			'unmapped_refunds' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$refunds} r INNER JOIN {$orders} o ON o.id = r.order_id WHERE o.event_id = %d AND r.mapped = 0 AND r.status = 'succeeded'", (int) $event_id ) ),
		);
	}

	/**
	 * Sales per day (UTC), newest first.
	 *
	 * @param int $event_id Event ID.
	 * @param int $limit    Maximum days returned.
	 * @return array<int,array{day:string,currency:string,orders:int,tickets:int,gross:int,refunded:int,net:int}>
	 */
	public static function sales_by_day( $event_id, $limit = 120 ) {
		global $wpdb;
		$orders = esc_sql( TWTK_DB::table( 'orders' ) );
		$items  = esc_sql( TWTK_DB::table( 'order_items' ) );
		$list   = self::sale_list();
		$limit  = max( 1, min( 1000, (int) $limit ) );

		$rows    = $wpdb->get_results(
			$wpdb->prepare( "SELECT DATE(paid_at_gmt) AS day, currency, COUNT(*) AS orders, COALESCE(SUM(total_minor),0) AS gross, COALESCE(SUM(refunded_minor),0) AS refunded FROM {$orders} WHERE event_id = %d AND status IN ({$list}) AND paid_at_gmt IS NOT NULL GROUP BY DATE(paid_at_gmt), currency ORDER BY day DESC LIMIT %d", (int) $event_id, $limit ),
			ARRAY_A
		);
		$tickets = array();
		$counts  = $wpdb->get_results(
			$wpdb->prepare( "SELECT DATE(o.paid_at_gmt) AS day, o.currency AS currency, COALESCE(SUM(i.qty),0) AS tickets FROM {$items} i INNER JOIN {$orders} o ON o.id = i.order_id WHERE o.event_id = %d AND o.status IN ({$list}) AND o.paid_at_gmt IS NOT NULL GROUP BY DATE(o.paid_at_gmt), o.currency", (int) $event_id ),
			ARRAY_A
		);
		foreach ( is_array( $counts ) ? $counts : array() as $row ) {
			$tickets[ $row['day'] . '|' . $row['currency'] ] = (int) $row['tickets'];
		}
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$key   = $row['day'] . '|' . $row['currency'];
			$out[] = array(
				'day'      => (string) $row['day'],
				'currency' => (string) $row['currency'],
				'orders'   => (int) $row['orders'],
				'tickets'  => isset( $tickets[ $key ] ) ? $tickets[ $key ] : 0,
				'gross'    => (int) $row['gross'],
				'refunded' => (int) $row['refunded'],
				'net'      => (int) $row['gross'] - (int) $row['refunded'],
			);
		}
		return $out;
	}

	/**
	 * Capacity and revenue per ticket type.
	 *
	 * @param int $event_id Event ID.
	 * @return array<int,array<string,mixed>> Rows: id, name, status, currency, capacity, sold, reserved, remaining (null = unlimited), qty, gross.
	 */
	public static function capacity( $event_id ) {
		global $wpdb;
		$orders = esc_sql( TWTK_DB::table( 'orders' ) );
		$items  = esc_sql( TWTK_DB::table( 'order_items' ) );
		$list   = self::sale_list();
		$rows   = $wpdb->get_results(
			$wpdb->prepare( "SELECT i.ticket_type_id AS type_id, COALESCE(SUM(i.qty),0) AS qty, COALESCE(SUM(i.line_total_minor),0) AS gross FROM {$items} i INNER JOIN {$orders} o ON o.id = i.order_id WHERE o.event_id = %d AND o.status IN ({$list}) GROUP BY i.ticket_type_id", (int) $event_id ),
			ARRAY_A
		);
		$sales  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$sales[ (int) $row['type_id'] ] = $row;
		}
		$out = array();
		foreach ( TWTK_Ticket_Types::get_for_event( (int) $event_id, array( 'active', 'hidden', 'archived' ) ) as $type ) {
			$id    = (int) $type['id'];
			$out[] = array(
				'id'        => $id,
				'name'      => (string) $type['name'],
				'kind'      => (string) $type['kind'],
				'status'    => (string) $type['status'],
				'currency'  => (string) $type['currency'],
				'capacity'  => (int) $type['capacity'],
				'sold'      => (int) $type['sold'],
				'reserved'  => (int) $type['reserved'],
				'remaining' => TWTK_Capacity::remaining_for( $type ),
				'qty'       => isset( $sales[ $id ] ) ? (int) $sales[ $id ]['qty'] : 0,
				'gross'     => isset( $sales[ $id ] ) ? (int) $sales[ $id ]['gross'] : 0,
			);
		}
		return $out;
	}

	/**
	 * Per-event overview, newest event first: valid tickets and money per currency.
	 *
	 * @param int $limit Maximum events.
	 * @return array<int,array{event_id:int,tickets:int,money:array<string,array{orders:int,gross:int,refunded:int,net:int}>}>
	 */
	public static function overview( $limit = 100 ) {
		global $wpdb;
		$orders  = esc_sql( TWTK_DB::table( 'orders' ) );
		$tickets = esc_sql( TWTK_DB::table( 'tickets' ) );
		$list    = self::sale_list();
		$limit   = max( 1, min( 500, (int) $limit ) );

		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT event_id, currency, COUNT(*) AS orders, COALESCE(SUM(total_minor),0) AS gross, COALESCE(SUM(refunded_minor),0) AS refunded FROM {$orders} WHERE status IN ({$list}) GROUP BY event_id, currency ORDER BY event_id DESC LIMIT %d", $limit * 3 ),
			ARRAY_A
		);
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$eid = (int) $row['event_id'];
			if ( ! isset( $out[ $eid ] ) ) {
				if ( count( $out ) >= $limit ) {
					continue;
				}
				$out[ $eid ] = array(
					'event_id' => $eid,
					'tickets'  => 0,
					'money'    => array(),
				);
			}
			$out[ $eid ]['money'][ (string) $row['currency'] ] = array(
				'orders'   => (int) $row['orders'],
				'gross'    => (int) $row['gross'],
				'refunded' => (int) $row['refunded'],
				'net'      => (int) $row['gross'] - (int) $row['refunded'],
			);
		}
		if ( ! empty( $out ) ) {
			$ids    = array_keys( $out );
			$marks  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$counts = $wpdb->get_results( $wpdb->prepare( "SELECT event_id, COUNT(*) AS tickets FROM {$tickets} WHERE status = 'valid' AND event_id IN ({$marks}) GROUP BY event_id", $ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders built from a fixed %d list.
			foreach ( is_array( $counts ) ? $counts : array() as $row ) {
				$out[ (int) $row['event_id'] ]['tickets'] = (int) $row['tickets'];
			}
		}
		return array_values( $out );
	}
}
