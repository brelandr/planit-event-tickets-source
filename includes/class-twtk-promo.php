<?php
/**
 * Promo codes: percentage or fixed discounts with limits, dates and an atomic redemption counter.
 *
 * @package PlanIt_Event_Tickets
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned custom tables; names from $wpdb->prefix, values prepared.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A code takes a discount off the ticket lines it covers. The `amount` column holds basis points for
 * `percent` codes (1000 = 10%) and minor units of `currency` for `fixed` codes.
 */
class TWTK_Promo {

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'twtk_order_hold_ended', array( __CLASS__, 'on_hold_ended' ), 10, 1 );
	}

	/**
	 * Normalise a code typed by a buyer or admin: upper case letters, digits, dash and underscore only.
	 *
	 * @param mixed $code Raw code.
	 * @return string
	 */
	public static function normalize( $code ) {
		$code = strtoupper( preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $code ) );
		return substr( $code, 0, 40 );
	}

	/**
	 * One code by ID.
	 *
	 * @param int $id Promo ID.
	 * @return array<string,mixed>|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'promo_codes' ) );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * One code by its text.
	 *
	 * @param string $code Code.
	 * @return array<string,mixed>|null
	 */
	public static function get_by_code( $code ) {
		global $wpdb;
		$code = self::normalize( $code );
		if ( '' === $code ) {
			return null;
		}
		$table = esc_sql( TWTK_DB::table( 'promo_codes' ) );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE code = %s", $code ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * All codes, newest first.
	 *
	 * @param int $limit Max rows.
	 * @return array<int,array<string,mixed>>
	 */
	public static function all( $limit = 500 ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'promo_codes' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", max( 1, (int) $limit ) ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Clean admin input into column values.
	 *
	 * @param array<string,mixed> $in       Raw input.
	 * @param int                 $self_id  ID being edited (0 for new), for the uniqueness check.
	 * @return array{data:array<string,mixed>,errors:string[]}
	 */
	public static function sanitize( array $in, $self_id = 0 ) {
		$errors = array();
		$code   = self::normalize( isset( $in['code'] ) ? $in['code'] : '' );
		if ( strlen( $code ) < 3 ) {
			$errors[] = __( 'The code needs at least 3 letters or numbers.', 'planit-event-tickets' );
		} else {
			$other = self::get_by_code( $code );
			if ( $other && (int) $other['id'] !== (int) $self_id ) {
				$errors[] = __( 'That code already exists.', 'planit-event-tickets' );
			}
		}

		$type     = isset( $in['discount_type'] ) && 'fixed' === $in['discount_type'] ? 'fixed' : 'percent';
		$currency = '';
		$amount   = 0;
		if ( 'percent' === $type ) {
			$bps = TWTK_Adjustments::percent_to_bps( isset( $in['amount'] ) ? $in['amount'] : '' );
			if ( null === $bps || $bps < 1 ) {
				$errors[] = __( 'Enter a percentage between 0.01 and 50.', 'planit-event-tickets' );
			} else {
				$amount = $bps;
			}
		} else {
			$currency = TWTK_Money::normalize_currency( isset( $in['currency'] ) && '' !== (string) $in['currency'] ? $in['currency'] : TWTK_Gateway_Stripe::currency() );
			$minor    = TWTK_Money::to_minor( isset( $in['amount'] ) ? (string) $in['amount'] : '', $currency );
			if ( null === $minor || $minor < 1 ) {
				$errors[] = __( 'Enter a discount amount such as 10.00.', 'planit-event-tickets' );
			} else {
				$amount = $minor;
			}
		}

		$min_sub = TWTK_Money::to_minor( isset( $in['min_subtotal'] ) ? (string) $in['min_subtotal'] : '', '' === $currency ? TWTK_Gateway_Stripe::currency() : $currency );
		if ( null === $min_sub ) {
			$errors[] = __( 'The minimum order amount is not valid.', 'planit-event-tickets' );
			$min_sub  = 0;
		}

		$tz   = wp_timezone();
		$from = TWTK_Ticket_Types::local_to_gmt( isset( $in['valid_from'] ) ? (string) $in['valid_from'] : '', $tz );
		$to   = TWTK_Ticket_Types::local_to_gmt( isset( $in['valid_to'] ) ? (string) $in['valid_to'] : '', $tz );
		if ( $from && $to && strcmp( $from, $to ) >= 0 ) {
			$errors[] = __( 'The end date must be after the start date.', 'planit-event-tickets' );
		}

		$type_ids = array();
		if ( isset( $in['type_ids'] ) ) {
			$raw = is_array( $in['type_ids'] ) ? $in['type_ids'] : preg_split( '/[\s,]+/', (string) $in['type_ids'] );
			foreach ( (array) $raw as $one ) {
				$one = absint( $one );
				if ( $one > 0 ) {
					$type_ids[ $one ] = $one;
				}
			}
		}

		$status = isset( $in['status'] ) && 'disabled' === $in['status'] ? 'disabled' : 'active';

		return array(
			'data'   => array(
				'code'               => $code,
				'event_id'           => isset( $in['event_id'] ) ? absint( $in['event_id'] ) : 0,
				'discount_type'      => $type,
				'amount'             => $amount,
				'currency'           => $currency,
				'max_uses'           => isset( $in['max_uses'] ) ? max( 0, min( 1000000, (int) $in['max_uses'] ) ) : 0,
				'min_subtotal_minor' => (int) $min_sub,
				'valid_from_gmt'     => $from,
				'valid_to_gmt'       => $to,
				'type_ids'           => implode( ',', array_values( $type_ids ) ),
				'status'             => $status,
			),
			'errors' => $errors,
		);
	}

	/**
	 * Insert or update a code from sanitised data.
	 *
	 * @param array<string,mixed> $data Data from sanitize().
	 * @param int                 $id   Existing ID (0 to insert).
	 * @return int|WP_Error Promo ID.
	 */
	public static function save( array $data, $id = 0 ) {
		global $wpdb;
		$now   = TWTK_DB::now_gmt();
		$table = TWTK_DB::table( 'promo_codes' );
		if ( (int) $id > 0 ) {
			$data['updated_gmt'] = $now;
			if ( false === $wpdb->update( $table, $data, array( 'id' => (int) $id ) ) ) {
				return new WP_Error( 'twtk_db', __( 'Could not save the promo code.', 'planit-event-tickets' ) );
			}
			return (int) $id;
		}
		$data['created_gmt'] = $now;
		$data['updated_gmt'] = $now;
		if ( false === $wpdb->insert( $table, $data ) ) {
			return new WP_Error( 'twtk_db', __( 'Could not save the promo code.', 'planit-event-tickets' ) );
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Delete a code. Orders keep the code text they used.
	 *
	 * @param int $id Promo ID.
	 * @return void
	 */
	public static function delete( $id ) {
		global $wpdb;
		$wpdb->delete( TWTK_DB::table( 'promo_codes' ), array( 'id' => (int) $id ) );
	}

	/**
	 * Which cart lines does a code cover? Add-ons are never discounted; a code can be limited to some types.
	 *
	 * @param array<string,mixed>            $promo Promo row.
	 * @param array<int,array<string,mixed>> $lines Validated lines keyed by ticket type ID.
	 * @return int Eligible subtotal in minor units.
	 */
	public static function eligible_subtotal( array $promo, array $lines ) {
		$only = '' === (string) $promo['type_ids'] ? array() : array_map( 'intval', explode( ',', (string) $promo['type_ids'] ) );
		$sum  = 0;
		foreach ( $lines as $type_id => $line ) {
			if ( 'ticket' !== $line['type']['kind'] ) {
				continue;
			}
			if ( ! empty( $only ) && ! in_array( (int) $type_id, $only, true ) ) {
				continue;
			}
			$sum += (int) $line['unit_price_minor'] * (int) $line['qty'];
		}
		return $sum;
	}

	/**
	 * Discount a code gives on an eligible subtotal. Never more than the subtotal.
	 *
	 * @param array<string,mixed> $promo    Promo row.
	 * @param int                 $eligible Eligible subtotal.
	 * @return int
	 */
	public static function discount_for( array $promo, $eligible ) {
		$eligible = max( 0, (int) $eligible );
		if ( 'fixed' === $promo['discount_type'] ) {
			return min( $eligible, max( 0, (int) $promo['amount'] ) );
		}
		return min( $eligible, TWTK_Adjustments::percent_of( $eligible, (int) $promo['amount'] ) );
	}

	/**
	 * Check a code against a cart. Read-only; the counter is claimed later by redeem().
	 *
	 * @param string                         $code     Typed code.
	 * @param int                            $event_id Event ID.
	 * @param array<int,array<string,mixed>> $lines    Validated lines.
	 * @param int                            $subtotal Cart subtotal.
	 * @param string                         $currency Cart currency.
	 * @param int|null                       $now      Timestamp (tests).
	 * @return array<string,mixed>|WP_Error Promo row with `discount` added.
	 */
	public static function check( $code, $event_id, array $lines, $subtotal, $currency, $now = null ) {
		$bad   = new WP_Error( 'twtk_promo', __( 'That promo code is not valid.', 'planit-event-tickets' ), array( 'status' => 400 ) );
		$promo = self::get_by_code( $code );
		if ( ! $promo || 'active' !== $promo['status'] ) {
			return $bad;
		}
		if ( (int) $promo['event_id'] > 0 && (int) $promo['event_id'] !== (int) $event_id ) {
			return $bad;
		}
		$ts = null === $now ? time() : (int) $now;
		$from = TWTK_DB::to_ts( $promo['valid_from_gmt'] );
		$to   = TWTK_DB::to_ts( $promo['valid_to_gmt'] );
		if ( $from && $ts < $from ) {
			return new WP_Error( 'twtk_promo', __( 'That promo code is not active yet.', 'planit-event-tickets' ), array( 'status' => 400 ) );
		}
		if ( $to && $ts > $to ) {
			return new WP_Error( 'twtk_promo', __( 'That promo code has expired.', 'planit-event-tickets' ), array( 'status' => 400 ) );
		}
		if ( (int) $promo['max_uses'] > 0 && (int) $promo['used_count'] >= (int) $promo['max_uses'] ) {
			return new WP_Error( 'twtk_promo', __( 'That promo code has been used up.', 'planit-event-tickets' ), array( 'status' => 400 ) );
		}
		if ( 'fixed' === $promo['discount_type'] && TWTK_Money::normalize_currency( $promo['currency'] ) !== TWTK_Money::normalize_currency( $currency ) ) {
			return $bad;
		}
		if ( (int) $promo['min_subtotal_minor'] > 0 && (int) $subtotal < (int) $promo['min_subtotal_minor'] ) {
			return new WP_Error(
				'twtk_promo',
				sprintf(
					/* translators: %s: minimum order amount */
					__( 'That promo code needs an order of at least %s.', 'planit-event-tickets' ),
					TWTK_Money::format( (int) $promo['min_subtotal_minor'], $currency )
				),
				array( 'status' => 400 )
			);
		}
		$eligible = self::eligible_subtotal( $promo, $lines );
		$discount = self::discount_for( $promo, $eligible );
		if ( $discount < 1 ) {
			return new WP_Error( 'twtk_promo', __( 'That promo code does not apply to the tickets in your cart.', 'planit-event-tickets' ), array( 'status' => 400 ) );
		}
		$promo['discount'] = $discount;
		return $promo;
	}

	/**
	 * Claim one use. One conditional UPDATE, so two buyers can never both take the last use.
	 *
	 * @param int $promo_id Promo ID.
	 * @return bool
	 */
	public static function redeem( $promo_id ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'promo_codes' ) );
		$rows  = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET used_count = used_count + 1 WHERE id = %d AND status = 'active' AND ( max_uses = 0 OR used_count < max_uses )",
				(int) $promo_id
			)
		);
		return 1 === (int) $rows;
	}

	/**
	 * Give a use back (the order never completed).
	 *
	 * @param int $promo_id Promo ID.
	 * @return void
	 */
	public static function release( $promo_id ) {
		global $wpdb;
		if ( (int) $promo_id <= 0 ) {
			return;
		}
		$table = esc_sql( TWTK_DB::table( 'promo_codes' ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET used_count = GREATEST( used_count - 1, 0 ) WHERE id = %d", (int) $promo_id ) );
	}

	/**
	 * A pending order lost its hold (expired, cancelled, failed): return its promo use.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function on_hold_ended( $order_id ) {
		$order = TWTK_Orders::get( (int) $order_id );
		if ( $order && (int) $order['promo_id'] > 0 ) {
			self::release( (int) $order['promo_id'] );
		}
	}

	/**
	 * Human text for a code's discount ("10%" or "$5.00 off").
	 *
	 * @param array<string,mixed> $promo Promo row.
	 * @return string
	 */
	public static function describe( array $promo ) {
		if ( 'fixed' === $promo['discount_type'] ) {
			return sprintf(
				/* translators: %s: amount */
				__( '%s off', 'planit-event-tickets' ),
				TWTK_Money::format( (int) $promo['amount'], (string) $promo['currency'] )
			);
		}
		return TWTK_Adjustments::bps_to_percent( (int) $promo['amount'] ) . '%';
	}
}
