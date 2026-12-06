<?php
/**
 * CSV exports and roster data (R-066, R-083, R-111).
 *
 * Every export reads in keyset batches and adds the joined data (items, acceptances, orders, first check-ins) with
 * one query per batch, never one per row, so a 5,000 order event does a few dozen queries in total.
 *
 * @package PlanIt_Event_Tickets
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Plugin-owned custom tables; names from $wpdb->prefix, values bound, IN lists built from fixed placeholders.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds export rows.
 */
class TWTK_Export {

	/**
	 * Rows read per query.
	 */
	const BATCH = 500;

	/**
	 * Ticket statuses that appear in the attendee export (unpaid holds and expired holds do not).
	 */
	const TICKET_STATUSES = array( 'valid', 'void', 'refunded', 'disputed' );

	/**
	 * Neutralise spreadsheet formulas. A cell that starts with = + - @ tab or CR is prefixed with an apostrophe so
	 * Excel, Sheets and Numbers show it as text instead of running it.
	 *
	 * @param mixed $value Cell value.
	 * @return string|int|float
	 */
	public static function cell( $value ) {
		if ( is_int( $value ) || is_float( $value ) ) {
			return $value;
		}
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}
		$text = (string) $value;
		if ( '' !== $text && in_array( $text[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			return "'" . $text;
		}
		return $text;
	}

	/**
	 * Write one CSV row, every cell made formula-safe.
	 *
	 * @param resource         $out Open stream.
	 * @param array<int,mixed> $row Cells.
	 * @return void
	 */
	public static function write_row( $out, array $row ) {
		fputcsv( $out, array_map( array( __CLASS__, 'cell' ), $row ), ',', '"', '\\' );
	}

	/**
	 * File name for a download.
	 *
	 * @param int    $event_id Event ID.
	 * @param string $kind     `orders` or `attendees`.
	 * @return string
	 */
	public static function filename( $event_id, $kind ) {
		$title = function_exists( 'get_the_title' ) ? (string) get_the_title( (int) $event_id ) : '';
		$slug  = '' !== $title ? sanitize_title( $title ) : 'event-' . (int) $event_id;
		return sanitize_file_name( $slug . '-' . $kind . '-' . gmdate( 'Y-m-d' ) . '.csv' );
	}

	// ------------------------------------------------------------ Question columns.

	/**
	 * Question columns for an event: one per distinct question across the question sets of its ticket types.
	 *
	 * @param int $event_id Event ID.
	 * @return array{columns:array<string,array<string,mixed>>,map:array<int,array<string,array<string,string>>>,types:array<int,int>}
	 */
	public static function question_columns( $event_id ) {
		$columns = array();
		$map     = array();
		$types   = array();
		foreach ( TWTK_Ticket_Types::get_for_event( (int) $event_id, array( 'active', 'hidden', 'archived' ) ) as $type ) {
			$set_id                     = (int) $type['question_set_id'];
			$types[ (int) $type['id'] ] = $set_id;
			if ( $set_id < 1 || isset( $map[ $set_id ] ) ) {
				continue;
			}
			$set = TWTK_Questions::get_set( $set_id );
			if ( ! $set ) {
				continue;
			}
			$map[ $set_id ] = array(
				'ticket' => array(),
				'order'  => array(),
			);
			foreach ( TWTK_Questions::answerable( (array) $set['questions'] ) as $q ) {
				$scope  = isset( $q['scope'] ) && 'order' === $q['scope'] ? 'order' : 'ticket';
				$colkey = $scope . '|' . $q['id'] . '|' . $q['label'];
				if ( ! isset( $columns[ $colkey ] ) ) {
					$columns[ $colkey ] = array(
						'label' => (string) $q['label'],
						'scope' => $scope,
						'door'  => ! empty( $q['door'] ),
						'q'     => $q,
					);
				}
				$map[ $set_id ][ $scope ][ (string) $q['id'] ] = $colkey;
			}
		}
		return array(
			'columns' => $columns,
			'map'     => $map,
			'types'   => $types,
		);
	}

	/**
	 * Fill question cells from stored answers.
	 *
	 * @param array<string,mixed>  $qc      Result of question_columns().
	 * @param int                  $set_id  Question set of the ticket's type.
	 * @param string               $scope   `ticket` or `order`.
	 * @param array<string,mixed>  $answers Stored answers: qid => value.
	 * @param array<string,string> $cells   Cells by column key, filled in place.
	 * @return void
	 */
	private static function fill_answers( array $qc, $set_id, $scope, array $answers, array &$cells ) {
		if ( ! isset( $qc['map'][ $set_id ][ $scope ] ) ) {
			return;
		}
		foreach ( $answers as $qid => $value ) {
			$colkey = isset( $qc['map'][ $set_id ][ $scope ][ (string) $qid ] ) ? $qc['map'][ $set_id ][ $scope ][ (string) $qid ] : '';
			if ( '' !== $colkey && isset( $qc['columns'][ $colkey ] ) ) {
				$cells[ $colkey ] = TWTK_Questions::display_value( $qc['columns'][ $colkey ]['q'], $value );
			}
		}
	}

	/**
	 * Order-scope answers decoded from an order's `answers_json` for one question set.
	 *
	 * @param string $json   Stored JSON ({"sets":{"<id>":{"v":1,"a":{...}}}}).
	 * @param int    $set_id Set ID.
	 * @return array<string,mixed>
	 */
	private static function order_answers_for_set( $json, $set_id ) {
		$data = json_decode( (string) $json, true );
		if ( is_array( $data ) && isset( $data['sets'][ $set_id ]['a'] ) && is_array( $data['sets'][ $set_id ]['a'] ) ) {
			return $data['sets'][ $set_id ]['a'];
		}
		return array();
	}

	// ------------------------------------------------------------ Batch lookups.

	/**
	 * `%d,%d,...` for an ID list.
	 *
	 * @param int[] $ids IDs.
	 * @return string
	 */
	private static function in_ints( array $ids ) {
		return implode( ',', array_fill( 0, count( $ids ), '%d' ) );
	}

	/**
	 * Items of many orders, one query.
	 *
	 * @param int[] $order_ids Order IDs.
	 * @return array<int,string> Order ID => "2 x Adult; 1 x Child".
	 */
	private static function items_summary( array $order_ids ) {
		global $wpdb;
		if ( empty( $order_ids ) ) {
			return array();
		}
		$table = esc_sql( TWTK_DB::table( 'order_items' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT order_id, name_snapshot, qty FROM {$table} WHERE order_id IN (" . self::in_ints( $order_ids ) . ') ORDER BY id ASC', $order_ids ), ARRAY_A );
		$out   = array();
		foreach ( (array) $rows as $row ) {
			$oid         = (int) $row['order_id'];
			$out[ $oid ] = ( isset( $out[ $oid ] ) ? $out[ $oid ] . '; ' : '' ) . (int) $row['qty'] . ' x ' . $row['name_snapshot'];
		}
		return $out;
	}

	/**
	 * Waiver acceptances of many orders, one query.
	 *
	 * @param int[] $order_ids Order IDs.
	 * @return array<int,array<int,array<string,mixed>>> Order ID => acceptance rows (with waiver title).
	 */
	private static function acceptances_by_order( array $order_ids ) {
		global $wpdb;
		if ( empty( $order_ids ) ) {
			return array();
		}
		$a    = esc_sql( TWTK_DB::table( 'acceptances' ) );
		$w    = esc_sql( TWTK_DB::table( 'waivers' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT a.order_id, a.ticket_id, a.version, a.accepted_gmt, a.typed_name, w.title AS waiver_title FROM {$a} a LEFT JOIN {$w} w ON w.id = a.waiver_id WHERE a.order_id IN (" . self::in_ints( $order_ids ) . ') ORDER BY a.id ASC', $order_ids ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['order_id'] ][] = $row;
		}
		return $out;
	}

	/**
	 * Waiver cells for one ticket: order-wide acceptances plus those recorded for this ticket.
	 *
	 * @param array<int,array<string,mixed>> $accepted Acceptances of the ticket's order.
	 * @param int                            $ticket_id Ticket ID.
	 * @return array{0:string,1:string,2:string,3:string} Waiver titles, versions, accepted times, typed names.
	 */
	private static function waiver_cells( array $accepted, $ticket_id ) {
		$titles   = array();
		$versions = array();
		$times    = array();
		$names    = array();
		foreach ( $accepted as $row ) {
			$for = isset( $row['ticket_id'] ) ? (int) $row['ticket_id'] : 0;
			if ( 0 !== $for && $for !== (int) $ticket_id ) {
				continue;
			}
			$titles[]   = (string) $row['waiver_title'];
			$versions[] = (string) (int) $row['version'];
			$times[]    = (string) $row['accepted_gmt'];
			$names[]    = (string) $row['typed_name'];
		}
		return array( implode( '; ', $titles ), implode( '; ', $versions ), implode( '; ', $times ), implode( '; ', $names ) );
	}

	// ------------------------------------------------------------ Orders.

	/**
	 * Header row of the orders export.
	 *
	 * @param array<string,array<string,mixed>> $order_cols Order-scope question columns.
	 * @return array<int,string>
	 */
	public static function orders_header( array $order_cols ) {
		$head = array(
			'Order',
			'Status',
			'Buyer name',
			'Buyer email',
			'Buyer phone',
			'Created (UTC)',
			'Paid (UTC)',
			'Currency',
			'Subtotal',
			'Discount',
			'Promo code',
			'Fee',
			'Tax',
			'Total',
			'Refunded',
			'Net',
			'Tickets',
			'Gateway',
			'Payment reference',
		);
		foreach ( $order_cols as $col ) {
			$head[] = $col['label'];
		}
		return $head;
	}

	/**
	 * Stream the orders of an event (unpaid pending checkouts are left out).
	 *
	 * @param int      $event_id Event ID.
	 * @param resource $out      Open stream.
	 * @return int Rows written.
	 */
	public static function stream_orders( $event_id, $out ) {
		global $wpdb;
		$qc         = self::question_columns( $event_id );
		$order_cols = array_filter(
			$qc['columns'],
			static function ( $c ) {
				return 'order' === $c['scope'];
			}
		);
		self::write_row( $out, self::orders_header( $order_cols ) );

		$orders = esc_sql( TWTK_DB::table( 'orders' ) );
		$after  = 0;
		$count  = 0;
		$read   = 0;
		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT * FROM {$orders} WHERE event_id = %d AND status <> 'pending' AND id > %d ORDER BY id ASC LIMIT %d", (int) $event_id, $after, self::BATCH ),
				ARRAY_A
			);
			$rows = is_array( $rows ) ? $rows : array();
			if ( empty( $rows ) ) {
				break;
			}
			$ids   = array_map( 'intval', array_column( $rows, 'id' ) );
			$items = self::items_summary( $ids );
			foreach ( $rows as $o ) {
				$currency = (string) $o['currency'];
				$line     = array(
					(int) $o['id'],
					(string) $o['status'],
					(string) $o['buyer_name'],
					(string) $o['buyer_email'],
					(string) $o['buyer_phone'],
					(string) $o['created_gmt'],
					(string) $o['paid_at_gmt'],
					strtoupper( $currency ),
					TWTK_Money::to_decimal( (int) $o['subtotal_minor'], $currency ),
					TWTK_Money::to_decimal( (int) $o['discount_minor'], $currency ),
					(string) $o['promo_code'],
					TWTK_Money::to_decimal( (int) $o['fee_minor'], $currency ),
					TWTK_Money::to_decimal( (int) $o['tax_minor'], $currency ),
					TWTK_Money::to_decimal( (int) $o['total_minor'], $currency ),
					TWTK_Money::to_decimal( (int) $o['refunded_minor'], $currency ),
					TWTK_Money::to_decimal( (int) $o['total_minor'] - (int) $o['refunded_minor'], $currency ),
					isset( $items[ (int) $o['id'] ] ) ? $items[ (int) $o['id'] ] : '',
					(string) $o['gateway'],
					(string) $o['gateway_payment_id'],
				);
				$cells    = array();
				$data     = json_decode( (string) $o['answers_json'], true );
				if ( is_array( $data ) && ! empty( $data['sets'] ) && is_array( $data['sets'] ) ) {
					foreach ( $data['sets'] as $set_id => $group ) {
						if ( isset( $group['a'] ) && is_array( $group['a'] ) ) {
							self::fill_answers( $qc, (int) $set_id, 'order', $group['a'], $cells );
						}
					}
				}
				foreach ( array_keys( $order_cols ) as $colkey ) {
					$line[] = isset( $cells[ $colkey ] ) ? $cells[ $colkey ] : '';
				}
				self::write_row( $out, $line );
				++$count;
			}
			$read  = count( $rows );
			$after = (int) end( $ids );
		} while ( self::BATCH === $read );
		return $count;
	}

	// ------------------------------------------------------------ Attendees.

	/**
	 * Header row of the attendee export.
	 *
	 * @param array<string,array<string,mixed>> $columns All question columns.
	 * @return array<int,string>
	 */
	public static function attendees_header( array $columns ) {
		$head = array(
			'Ticket code',
			'Status',
			'Ticket type',
			'Attendee name',
			'Attendee email',
			'Order',
			'Buyer name',
			'Buyer email',
			'Admits',
			'Check-ins used',
			'Check-ins allowed',
			'First check-in (UTC)',
			'Waiver',
			'Waiver version',
			'Waiver accepted (UTC)',
			'Waiver signed name',
		);
		foreach ( $columns as $col ) {
			$head[] = $col['label'];
		}
		return $head;
	}

	/**
	 * One batch of attendee rows after a ticket ID, joined with one query per table.
	 *
	 * @param int                  $event_id Event ID.
	 * @param int                  $after    Last ticket ID already read.
	 * @param int                  $limit    Batch size.
	 * @param array<string,mixed>  $qc       Result of question_columns().
	 * @param array<string,string> $types    Ticket type ID => name.
	 * @return array{rows:array<int,array<int,mixed>>,last:int,read:int}
	 */
	public static function attendee_batch( $event_id, $after, $limit, array $qc, array $types ) {
		global $wpdb;
		$tickets = esc_sql( TWTK_DB::table( 'tickets' ) );
		$status  = "'" . implode( "','", self::TICKET_STATUSES ) . "'";
		$rows    = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$tickets} WHERE event_id = %d AND status IN ({$status}) AND id > %d ORDER BY id ASC LIMIT %d", (int) $event_id, (int) $after, (int) $limit ),
			ARRAY_A
		);
		$rows    = is_array( $rows ) ? $rows : array();
		if ( empty( $rows ) ) {
			return array(
				'rows' => array(),
				'last' => (int) $after,
				'read' => 0,
			);
		}
		$ticket_ids = array_map( 'intval', array_column( $rows, 'id' ) );
		$order_ids  = array_values( array_unique( array_map( 'intval', array_column( $rows, 'order_id' ) ) ) );

		$orders_t = esc_sql( TWTK_DB::table( 'orders' ) );
		$orders   = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, buyer_name, buyer_email, answers_json FROM {$orders_t} WHERE id IN (" . self::in_ints( $order_ids ) . ')', $order_ids ), ARRAY_A ) as $o ) {
			$orders[ (int) $o['id'] ] = $o;
		}
		$log_t = esc_sql( TWTK_DB::table( 'checkins' ) );
		$first = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT ticket_id, MIN(scanned_gmt) AS first_gmt FROM {$log_t} WHERE result = 'ok' AND ticket_id IN (" . self::in_ints( $ticket_ids ) . ') GROUP BY ticket_id', $ticket_ids ), ARRAY_A ) as $c ) {
			$first[ (int) $c['ticket_id'] ] = (string) $c['first_gmt'];
		}
		$accepted = self::acceptances_by_order( $order_ids );

		$out = array();
		foreach ( $rows as $t ) {
			$tid     = (int) $t['id'];
			$oid     = (int) $t['order_id'];
			$type_id = (int) $t['ticket_type_id'];
			$set_id  = isset( $qc['types'][ $type_id ] ) ? (int) $qc['types'][ $type_id ] : 0;
			$order   = isset( $orders[ $oid ] ) ? $orders[ $oid ] : array();
			$waiver  = self::waiver_cells( isset( $accepted[ $oid ] ) ? $accepted[ $oid ] : array(), $tid );
			$line    = array(
				(string) $t['ticket_code'],
				(string) $t['status'],
				isset( $types[ $type_id ] ) ? $types[ $type_id ] : '#' . $type_id,
				(string) $t['attendee_name'],
				(string) $t['attendee_email'],
				$oid,
				isset( $order['buyer_name'] ) ? (string) $order['buyer_name'] : '',
				isset( $order['buyer_email'] ) ? (string) $order['buyer_email'] : '',
				(int) $t['admits'],
				(int) $t['checkins_used'],
				(int) $t['checkins_allowed'],
				isset( $first[ $tid ] ) ? $first[ $tid ] : '',
				$waiver[0],
				$waiver[1],
				$waiver[2],
				$waiver[3],
			);
			$cells   = array();
			$answers = json_decode( (string) $t['answers_json'], true );
			if ( is_array( $answers ) ) {
				self::fill_answers( $qc, $set_id, 'ticket', $answers, $cells );
			}
			if ( ! empty( $order['answers_json'] ) ) {
				self::fill_answers( $qc, $set_id, 'order', self::order_answers_for_set( $order['answers_json'], $set_id ), $cells );
			}
			foreach ( array_keys( $qc['columns'] ) as $colkey ) {
				$line[] = isset( $cells[ $colkey ] ) ? $cells[ $colkey ] : '';
			}
			$out[] = $line;
		}
		return array(
			'rows' => $out,
			'last' => (int) end( $ticket_ids ),
			'read' => count( $rows ),
		);
	}

	/**
	 * Ticket type ID => name for an event, including archived types.
	 *
	 * @param int $event_id Event ID.
	 * @return array<int,string>
	 */
	public static function type_names( $event_id ) {
		$out = array();
		foreach ( TWTK_Ticket_Types::get_for_event( (int) $event_id, array( 'active', 'hidden', 'archived' ) ) as $type ) {
			$out[ (int) $type['id'] ] = (string) $type['name'];
		}
		return $out;
	}

	/**
	 * Stream the attendees of an event: one column per question.
	 *
	 * @param int      $event_id Event ID.
	 * @param resource $out      Open stream.
	 * @return int Rows written.
	 */
	public static function stream_attendees( $event_id, $out ) {
		$qc    = self::question_columns( $event_id );
		$types = self::type_names( $event_id );
		self::write_row( $out, self::attendees_header( $qc['columns'] ) );
		$after = 0;
		$count = 0;
		do {
			$batch = self::attendee_batch( $event_id, $after, self::BATCH, $qc, $types );
			foreach ( $batch['rows'] as $line ) {
				self::write_row( $out, $line );
				++$count;
			}
			$after = $batch['last'];
		} while ( self::BATCH === $batch['read'] );
		return $count;
	}

	// ------------------------------------------------------------ Roster.

	/**
	 * One page of the printable roster: valid tickets A to Z by attendee name.
	 *
	 * @param int                 $event_id Event ID.
	 * @param int                 $offset   Rows to skip.
	 * @param int                 $limit    Rows to read.
	 * @param array<string,mixed> $qc       Result of question_columns().
	 * @param array<int,string>   $types    Ticket type names.
	 * @return array<int,array<string,mixed>>
	 */
	public static function roster_page( $event_id, $offset, $limit, array $qc, array $types ) {
		global $wpdb;
		$tickets = esc_sql( TWTK_DB::table( 'tickets' ) );
		$rows    = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$tickets} WHERE event_id = %d AND status = 'valid' AND admits > 0 ORDER BY attendee_name ASC, id ASC LIMIT %d OFFSET %d", (int) $event_id, (int) $limit, (int) $offset ),
			ARRAY_A
		);
		$out     = array();
		foreach ( is_array( $rows ) ? $rows : array() as $t ) {
			$type_id = (int) $t['ticket_type_id'];
			$set_id  = isset( $qc['types'][ $type_id ] ) ? (int) $qc['types'][ $type_id ] : 0;
			$cells   = array();
			$answers = json_decode( (string) $t['answers_json'], true );
			if ( is_array( $answers ) ) {
				self::fill_answers( $qc, $set_id, 'ticket', $answers, $cells );
			}
			$door = array();
			foreach ( $cells as $colkey => $value ) {
				if ( ! empty( $qc['columns'][ $colkey ]['door'] ) && '' !== $value ) {
					$door[ $qc['columns'][ $colkey ]['label'] ] = $value;
				}
			}
			$out[] = array(
				'name'    => (string) $t['attendee_name'],
				'type'    => isset( $types[ $type_id ] ) ? $types[ $type_id ] : '',
				'code'    => (string) $t['ticket_code'],
				'admits'  => (int) $t['admits'],
				'used'    => (int) $t['checkins_used'],
				'allowed' => (int) $t['checkins_allowed'],
				'order'   => (int) $t['order_id'],
				'door'    => $door,
			);
		}
		return $out;
	}
}
