<?php
/**
 * Webhook idempotency ledger (R-033).
 *
 * @package PlanIt_Event_Tickets
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned custom table; name from $wpdb->prefix, values prepared.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Records every gateway event ID once so a replay never repeats side effects.
 */
class TWTK_Webhooks {

	/**
	 * Claim an event for processing.
	 *
	 * @param string $gateway  stripe | paypal | square.
	 * @param string $event_id Gateway event ID.
	 * @param string $type     Event type.
	 * @return string new | duplicate | retry
	 *                new       first time we see it.
	 *                duplicate already processed; do nothing.
	 *                retry     seen but never finished (an earlier attempt failed); process again.
	 */
	public static function claim( $gateway, $event_id, $type ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'webhook_events' ) );
		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$table} ( gateway, gateway_event_id, event_type, received_gmt ) VALUES ( %s, %s, %s, %s )",
				$gateway,
				$event_id,
				substr( (string) $type, 0, 80 ),
				TWTK_DB::now_gmt()
			)
		);
		if ( 1 === (int) $wpdb->rows_affected ) {
			return 'new';
		}
		$processed = $wpdb->get_var(
			$wpdb->prepare( "SELECT processed_gmt FROM {$table} WHERE gateway = %s AND gateway_event_id = %s", $gateway, $event_id )
		);
		return empty( $processed ) ? 'retry' : 'duplicate';
	}

	/**
	 * Mark an event processed.
	 *
	 * @param string $gateway  Gateway.
	 * @param string $event_id Event ID.
	 * @param string $result   Short result code.
	 * @return void
	 */
	public static function finish( $gateway, $event_id, $result ) {
		global $wpdb;
		$wpdb->update(
			TWTK_DB::table( 'webhook_events' ),
			array(
				'processed_gmt' => TWTK_DB::now_gmt(),
				'result'        => substr( (string) $result, 0, 60 ),
			),
			array(
				'gateway'          => $gateway,
				'gateway_event_id' => $event_id,
			)
		);
	}
}
