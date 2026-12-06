<?php
/**
 * Ticket types: CRUD, sale windows, price at checkout.
 *
 * @package PlanIt_Event_Tickets
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned custom table; table name from $wpdb->prefix, values prepared.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Data access and rules for twtk_ticket_types.
 */
class TWTK_Ticket_Types {

	/**
	 * One row by ID.
	 *
	 * @param int $id Ticket type ID.
	 * @return array<string,mixed>|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'ticket_types' ) );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Rows by IDs, keyed by ID (one query).
	 *
	 * @param int[] $ids IDs.
	 * @return array<int,array<string,mixed>>
	 */
	public static function get_many( array $ids ) {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		$table        = esc_sql( TWTK_DB::table( 'ticket_types' ) );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows         = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE id IN ({$placeholders})", $ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders built from a fixed %d list.
		$out          = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['id'] ] = $row;
		}
		return $out;
	}

	/**
	 * Types for an event.
	 *
	 * @param int      $event_id       Event post ID.
	 * @param string[] $statuses       Statuses to include.
	 * @param bool     $apply_filters  Whether to run the public filter (front end).
	 * @return array<int,array<string,mixed>>
	 */
	public static function get_for_event( $event_id, array $statuses = array( 'active' ), $apply_filters = false ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'ticket_types' ) );
		$list  = array_values( array_intersect( $statuses, array( 'active', 'hidden', 'archived' ) ) );
		if ( empty( $list ) ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $list ), '%s' ) );
		$args         = array_merge( array( (int) $event_id ), $list );
		$rows         = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE event_id = %d AND status IN ({$placeholders}) ORDER BY sort_order ASC, id ASC", $args ), // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders built from a fixed %s list.
			ARRAY_A
		);
		$rows         = is_array( $rows ) ? $rows : array();
		if ( $apply_filters ) {
			/**
			 * Filter the ticket types shown for an event on the front end.
			 *
			 * @param array<int,array<string,mixed>> $rows     Ticket type rows.
			 * @param int                            $event_id Event ID.
			 */
			$rows = (array) apply_filters( 'twtk_ticket_types_for_event', $rows, (int) $event_id );
		}
		return $rows;
	}

	/**
	 * Whether any non-archived ticket type exists for an event.
	 *
	 * @param int $event_id Event ID.
	 * @return bool
	 */
	public static function event_has_types( $event_id ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'ticket_types' ) );
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE event_id = %d AND status = 'active' LIMIT 1", (int) $event_id ) );
	}

	/**
	 * Clean user input into column values.
	 *
	 * @param array<string,mixed> $in       Raw data (already unslashed).
	 * @param string              $currency Currency code.
	 * @return array{data:array<string,mixed>,errors:string[]}
	 */
	public static function sanitize( array $in, $currency ) {
		$errors   = array();
		$currency = TWTK_Money::normalize_currency( $currency );
		$tz       = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );

		$name = isset( $in['name'] ) ? sanitize_text_field( (string) $in['name'] ) : '';
		if ( '' === $name ) {
			$errors[] = __( 'Ticket name is required.', 'planit-event-tickets' );
		}

		$price = 0;
		if ( isset( $in['price'] ) && '' !== trim( (string) $in['price'] ) ) {
			$price = TWTK_Money::to_minor( (string) $in['price'], $currency );
			if ( null === $price ) {
				$errors[] = __( 'Price is not a valid amount.', 'planit-event-tickets' );
				$price    = 0;
			}
		} elseif ( isset( $in['price_minor'] ) ) {
			$price = max( 0, (int) $in['price_minor'] );
		}

		$tiers = array();
		if ( isset( $in['price_tiers_text'] ) ) {
			$parsed = TWTK_Pricing::parse_text( (string) $in['price_tiers_text'], $currency, $tz );
			$tiers  = $parsed['tiers'];
			$errors = array_merge( $errors, $parsed['errors'] );
		} elseif ( isset( $in['price_tiers'] ) && is_array( $in['price_tiers'] ) ) {
			$tiers = $in['price_tiers'];
		}

		$kind   = isset( $in['kind'] ) && 'addon' === $in['kind'] ? 'addon' : 'ticket';
		$status = isset( $in['status'] ) && in_array( $in['status'], array( 'active', 'hidden', 'archived' ), true ) ? $in['status'] : 'active';

		$admits = isset( $in['admits'] ) ? max( 0, (int) $in['admits'] ) : 1;
		if ( 'addon' === $kind ) {
			$admits = 0;
		} elseif ( 0 === $admits ) {
			$admits = 1;
		}
		$checkins = isset( $in['checkins_allowed'] ) && '' !== (string) $in['checkins_allowed'] ? max( 0, (int) $in['checkins_allowed'] ) : $admits;
		if ( 'addon' === $kind ) {
			$checkins = 0;
		}

		$min = isset( $in['min_per_order'] ) ? max( 0, (int) $in['min_per_order'] ) : 1;
		$max = isset( $in['max_per_order'] ) ? max( 0, (int) $in['max_per_order'] ) : 10;
		if ( 0 === $max ) {
			$max = 10;
		}
		if ( $min > $max ) {
			$errors[] = __( 'Minimum per order cannot be more than the maximum.', 'planit-event-tickets' );
		}

		$start = self::local_to_gmt( isset( $in['sale_start'] ) ? (string) $in['sale_start'] : '', $tz );
		$end   = self::local_to_gmt( isset( $in['sale_end'] ) ? (string) $in['sale_end'] : '', $tz );
		if ( $start && $end && strcmp( $start, $end ) >= 0 ) {
			$errors[] = __( 'The sale end must be after the sale start.', 'planit-event-tickets' );
		}

		$data = array(
			'kind'             => $kind,
			'name'             => $name,
			'description'      => isset( $in['description'] ) ? wp_kses_post( (string) $in['description'] ) : '',
			'price_minor'      => $price,
			'currency'         => $currency,
			'price_tiers_json' => empty( $tiers ) ? null : wp_json_encode( array_values( $tiers ) ),
			'capacity'         => isset( $in['capacity'] ) ? max( 0, (int) $in['capacity'] ) : 0,
			'min_per_order'    => $min,
			'max_per_order'    => $max,
			'admits'           => $admits,
			'checkins_allowed' => $checkins,
			'sale_start_gmt'   => $start,
			'sale_end_gmt'     => $end,
			'status'           => $status,
			'sort_order'       => isset( $in['sort_order'] ) ? (int) $in['sort_order'] : 0,
		);
		// Only touched when the form posts them, so callers that omit the keys keep the stored values.
		if ( isset( $in['question_set_id'] ) ) {
			$data['question_set_id'] = absint( $in['question_set_id'] );
		}
		if ( isset( $in['waiver_id'] ) ) {
			$data['waiver_id'] = absint( $in['waiver_id'] );
		}
		if ( isset( $in['application_mode'] ) ) {
			// Only tickets can need an application; an add-on rides on an order that already exists.
			$data['application_mode'] = ( 'ticket' === $kind && ! empty( $in['application_mode'] ) ) ? 1 : 0;
		}
		return array(
			'data'   => $data,
			'errors' => $errors,
		);
	}

	/**
	 * Convert a datetime-local value in the site timezone to a GMT MySQL datetime (null when empty/invalid).
	 *
	 * @param string       $value Local datetime ("2027-03-01T09:00" or "2027-03-01 09:00").
	 * @param DateTimeZone $tz    Site timezone.
	 * @return string|null
	 */
	public static function local_to_gmt( $value, DateTimeZone $tz ) {
		$value = trim( str_replace( 'T', ' ', (string) $value ) );
		if ( '' === $value ) {
			return null;
		}
		try {
			$dt = new DateTimeImmutable( $value, $tz );
		} catch ( Exception $e ) {
			return null;
		}
		return $dt->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Create a ticket type.
	 *
	 * @param int                 $event_id Event ID.
	 * @param array<string,mixed> $data     Sanitised column data (see sanitize()).
	 * @return int|WP_Error New ID.
	 */
	public static function create( $event_id, array $data ) {
		global $wpdb;
		$now  = TWTK_DB::now_gmt();
		$data = array_merge(
			$data,
			array(
				'event_id'    => (int) $event_id,
				'created_gmt' => $now,
				'updated_gmt' => $now,
			)
		);
		$ok   = $wpdb->insert( TWTK_DB::table( 'ticket_types' ), $data );
		if ( false === $ok ) {
			return new WP_Error( 'twtk_db', __( 'Could not save the ticket type.', 'planit-event-tickets' ) );
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Update a ticket type. Capacity is changed atomically and never below reserved + sold (R-025).
	 *
	 * @param int                 $id   Ticket type ID.
	 * @param array<string,mixed> $data Sanitised column data.
	 * @return true|WP_Error
	 */
	public static function update( $id, array $data ) {
		global $wpdb;
		$capacity = null;
		if ( array_key_exists( 'capacity', $data ) ) {
			$capacity = (int) $data['capacity'];
			unset( $data['capacity'] );
		}
		$data['updated_gmt'] = TWTK_DB::now_gmt();
		$ok                  = $wpdb->update( TWTK_DB::table( 'ticket_types' ), $data, array( 'id' => (int) $id ) );
		if ( false === $ok ) {
			return new WP_Error( 'twtk_db', __( 'Could not save the ticket type.', 'planit-event-tickets' ) );
		}
		if ( null !== $capacity && ! TWTK_Capacity::set_capacity( (int) $id, $capacity ) ) {
			return new WP_Error( 'twtk_capacity_floor', __( 'Capacity cannot be lower than the tickets already sold or on hold. Other changes were saved.', 'planit-event-tickets' ) );
		}
		return true;
	}

	/**
	 * Delete a ticket type that has never been ordered; otherwise archive it.
	 *
	 * @param int $id Ticket type ID.
	 * @return string 'deleted' or 'archived'.
	 */
	public static function delete_or_archive( $id ) {
		global $wpdb;
		$items = esc_sql( TWTK_DB::table( 'order_items' ) );
		$used  = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$items} WHERE ticket_type_id = %d LIMIT 1", (int) $id ) );
		if ( $used ) {
			$wpdb->update(
				TWTK_DB::table( 'ticket_types' ),
				array(
					'status'      => 'archived',
					'updated_gmt' => TWTK_DB::now_gmt(),
				),
				array( 'id' => (int) $id )
			);
			return 'archived';
		}
		$wpdb->delete( TWTK_DB::table( 'ticket_types' ), array( 'id' => (int) $id ) );
		return 'deleted';
	}

	/**
	 * Decoded price tiers.
	 *
	 * @param array<string,mixed> $type Ticket type row.
	 * @return array<int,array<string,mixed>>
	 */
	public static function tiers( array $type ) {
		if ( empty( $type['price_tiers_json'] ) ) {
			return array();
		}
		$decoded = json_decode( (string) $type['price_tiers_json'], true );
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Price in effect right now (tier-aware), before member filters.
	 *
	 * @param array<string,mixed> $type Ticket type row.
	 * @param int|null            $ts   Timestamp (default now).
	 * @return int Minor units.
	 */
	public static function price_at( array $type, $ts = null ) {
		return TWTK_Pricing::resolve( (int) $type['price_minor'], self::tiers( $type ), null === $ts ? time() : (int) $ts );
	}

	/**
	 * Price a buyer pays at checkout start; this value is snapshotted on the order item.
	 *
	 * @param array<string,mixed> $type  Ticket type row.
	 * @param array<string,mixed> $buyer Buyer context (name, email, user_id).
	 * @return int
	 */
	public static function checkout_price( array $type, array $buyer = array() ) {
		$price = self::price_at( $type );
		/**
		 * Filter the unit price (minor units), e.g. for member pricing.
		 *
		 * @param int                 $price  Unit price in minor units.
		 * @param array<string,mixed> $type   Ticket type row.
		 * @param array<string,mixed> $buyer  Buyer context.
		 */
		$price = apply_filters( 'twtk_ticket_price_minor', $price, $type, $buyer );
		return max( 0, (int) $price );
	}

	/**
	 * Sale state used for messaging (R-012).
	 *
	 * @param array<string,mixed> $type Ticket type row.
	 * @param int|null            $ts   Timestamp (default now).
	 * @return string One of: hidden, upcoming, ended, sold_out, on_sale.
	 */
	public static function sale_state( array $type, $ts = null ) {
		$ts = null === $ts ? time() : (int) $ts;
		if ( 'active' !== $type['status'] ) {
			return 'hidden';
		}
		$start = TWTK_DB::to_ts( isset( $type['sale_start_gmt'] ) ? $type['sale_start_gmt'] : '' );
		$end   = TWTK_DB::to_ts( isset( $type['sale_end_gmt'] ) ? $type['sale_end_gmt'] : '' );
		if ( $start && $ts < $start ) {
			return 'upcoming';
		}
		if ( $end && $ts >= $end ) {
			return 'ended';
		}
		$left = TWTK_Capacity::remaining_for( $type );
		if ( null !== $left && $left <= 0 ) {
			return 'sold_out';
		}
		return 'on_sale';
	}
}
