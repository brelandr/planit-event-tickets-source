<?php
/**
 * Uninstall: remove data only when the owner opted in (Settings > "Delete all data on uninstall").
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$twtk_settings = get_option( 'twtk_settings', array() );
$twtk_delete   = is_array( $twtk_settings ) && isset( $twtk_settings['delete_on_uninstall'] ) && 'yes' === $twtk_settings['delete_on_uninstall'];

// Always remove scheduled events and the capability; these are not user data.
wp_clear_scheduled_hook( 'twtk_sweep_holds' );
wp_clear_scheduled_hook( 'twtk_hourly_maintenance' );
wp_clear_scheduled_hook( 'twtk_daily_license_validation' );

$twtk_role = get_role( 'administrator' );
if ( $twtk_role ) {
	$twtk_role->remove_cap( 'manage_planit_tickets' );
}

if ( ! $twtk_delete ) {
	return;
}

global $wpdb;

foreach ( array( 'ticket_types', 'orders', 'order_items', 'tickets', 'checkins', 'question_sets', 'waivers', 'acceptances', 'webhook_events', 'order_events', 'refunds', 'event_capacity', 'promo_codes', 'applications' ) as $twtk_short ) {
	$twtk_table = esc_sql( $wpdb->prefix . 'twtk_' . $twtk_short );
	$wpdb->query( "DROP TABLE IF EXISTS `{$twtk_table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is built from the prefix and a fixed list.
}

foreach ( array(
	'twtk_settings',
	'twtk_stripe_webhook_secret',
	'twtk_paypal_webhook_id',
	'twtk_square_sandbox_token',
	'twtk_square_live_token',
	'twtk_square_sandbox_location',
	'twtk_square_live_location',
	'twtk_square_webhook_key',
	'twtk_square_webhook_url',
	'twtk_db_version',
	'twtk_qr_key',
	'twtk_license_key',
	'twtk_license_status',
	'twtk_license_message',
	'twtk_license_last_check',
) as $twtk_option ) {
	delete_option( $twtk_option );
}

// Event default waiver.
delete_post_meta_by_key( '_twtk_default_waiver_id' );
delete_post_meta_by_key( '_twtk_refund_policy' );
delete_post_meta_by_key( '_twtk_skip_reminders' );
delete_post_meta_by_key( '_twtk_retention_done' );

// Transients created by the rate limiter and notices.
$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup on uninstall.
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_twtk_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_twtk_' ) . '%'
	)
);
