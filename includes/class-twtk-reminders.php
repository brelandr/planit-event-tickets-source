<?php
/**
 * Reminder emails before an event (R-056).
 *
 * @package PlanIt_Event_Tickets
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned custom tables; names from $wpdb->prefix, values prepared.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One reminder per paid order, sent N days before the event, to orders that existed before the window
 * opened (people who buy inside the window just got their receipt).
 */
class TWTK_Reminders {

	const SKIP_META = '_twtk_skip_reminders';

	/**
	 * Events starting between today and today + N days (site time), capped.
	 *
	 * @param int      $days Days ahead.
	 * @param int|null $now  Timestamp (tests).
	 * @return int[] Event IDs.
	 */
	public static function upcoming_event_ids( $days, $now = null ) {
		$now  = null === $now ? time() : (int) $now;
		$from = wp_date( 'Y-m-d', $now );
		$to   = wp_date( 'Y-m-d', $now + (int) $days * DAY_IN_SECONDS );
		$ids  = get_posts(
			array(
				'post_type'      => 'twec_event',
				'post_status'    => 'publish',
				'posts_per_page' => 50,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Small, capped, hourly query on a date meta key.
					array(
						'key'     => '_twec_event_start_date',
						'value'   => array( $from, $to ),
						'compare' => 'BETWEEN',
						'type'    => 'DATE',
					),
				),
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Start of the event as a timestamp (site time), or 0.
	 *
	 * @param int $event_id Event ID.
	 * @return int
	 */
	public static function event_start_ts( $event_id ) {
		$date = (string) get_post_meta( (int) $event_id, '_twec_event_start_date', true );
		$time = (string) get_post_meta( (int) $event_id, '_twec_event_start_time', true );
		if ( '' === $date ) {
			return 0;
		}
		$ts = strtotime( $date . ( '' !== $time ? ' ' . $time : '' ) . ' ' . wp_timezone_string() );
		return false === $ts ? 0 : (int) $ts;
	}

	/**
	 * Send due reminders.
	 *
	 * @param int|null $now   Timestamp (tests).
	 * @param int      $limit Max emails per run.
	 * @return int Reminders sent.
	 */
	public static function run( $now = null, $limit = 50 ) {
		global $wpdb;
		$days = (int) TWTK_Settings::get( 'reminder_days', 2 );
		if ( $days <= 0 ) {
			return 0;
		}
		$now    = null === $now ? time() : (int) $now;
		$orders = esc_sql( TWTK_DB::table( 'orders' ) );
		$sent   = 0;
		foreach ( self::upcoming_event_ids( $days, $now ) as $event_id ) {
			if ( 'yes' === get_post_meta( $event_id, self::SKIP_META, true ) ) {
				continue;
			}
			$start = self::event_start_ts( $event_id );
			if ( $start > 0 && $start < $now ) {
				continue; // Already started.
			}
			$window_opened = ( $start > 0 ? $start : $now ) - $days * DAY_IN_SECONDS;
			$rows          = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id FROM {$orders} WHERE event_id = %d AND status IN ('paid','partially_refunded') AND reminder_sent_gmt IS NULL AND paid_at_gmt < %s ORDER BY id ASC LIMIT %d",
					$event_id,
					TWTK_DB::now_gmt( $window_opened ),
					max( 1, (int) $limit - $sent )
				),
				ARRAY_A
			);
			foreach ( (array) $rows as $row ) {
				if ( self::send_for_order( (int) $row['id'], $now ) ) {
					++$sent;
				}
			}
			if ( $sent >= $limit ) {
				break;
			}
		}
		return $sent;
	}

	/**
	 * Claim and send one order's reminder. Only the caller that wins the claim sends.
	 *
	 * @param int      $order_id Order ID.
	 * @param int|null $now      Timestamp (tests).
	 * @return bool True when a reminder was sent.
	 */
	public static function send_for_order( $order_id, $now = null ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'orders' ) );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET reminder_sent_gmt = %s WHERE id = %d AND reminder_sent_gmt IS NULL AND status IN ('paid','partially_refunded')",
				TWTK_DB::now_gmt( $now ),
				(int) $order_id
			)
		);
		if ( 1 !== (int) $wpdb->rows_affected ) {
			return false;
		}
		$order = TWTK_Orders::get( $order_id );
		if ( ! $order || ! class_exists( 'TWTK_Email', false ) ) {
			return false;
		}
		/**
		 * Whether to send this reminder (return false to skip, for example for a custom segment).
		 *
		 * @param bool                $send  Default true.
		 * @param array<string,mixed> $order Order row.
		 */
		if ( ! apply_filters( 'twtk_send_reminder', true, $order ) ) {
			return false;
		}
		$ok = TWTK_Email::send_reminder( $order );
		TWTK_Orders::add_event( $order_id, $ok ? 'reminder_sent' : 'email_failed', $ok ? __( 'Reminder email sent.', 'planit-event-tickets' ) : __( 'Reminder email could not be sent.', 'planit-event-tickets' ), 0 );
		return $ok;
	}
}
