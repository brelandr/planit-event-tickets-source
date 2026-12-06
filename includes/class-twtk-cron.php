<?php
/**
 * Scheduled work: expire stale holds (R-021).
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WP-Cron sweep every 5 minutes. Stripe's `checkout.session.expired` is the primary release path;
 * this catches anything the webhook missed.
 */
class TWTK_Cron {

	const HOOK        = 'twtk_sweep_holds';
	const SCHEDULE    = 'twtk_five_minutes';
	const HOOK_HOURLY = 'twtk_hourly_maintenance';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'add_schedule' ) );
		add_action( 'init', array( __CLASS__, 'maybe_schedule' ), 20 );
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( self::HOOK_HOURLY, array( __CLASS__, 'run_hourly' ) );
	}

	/**
	 * Register the 5 minute interval.
	 *
	 * @param array<string,array<string,mixed>> $schedules Schedules.
	 * @return array<string,array<string,mixed>>
	 */
	public static function add_schedule( $schedules ) {
		$schedules[ self::SCHEDULE ] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 5 minutes (PlanIt Tickets)', 'planit-event-tickets' ),
		);
		return $schedules;
	}

	/**
	 * Schedule once.
	 *
	 * @return void
	 */
	public static function maybe_schedule() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 60, self::SCHEDULE, self::HOOK );
		}
		if ( ! wp_next_scheduled( self::HOOK_HOURLY ) ) {
			wp_schedule_event( time() + 300, 'hourly', self::HOOK_HOURLY );
		}
	}

	/**
	 * Cron callback (no user context).
	 *
	 * @return void
	 */
	public static function run() {
		TWTK_Orders::sweep_expired();
		TWTK_Applications::sweep_expired();
	}

	/**
	 * Hourly maintenance: reminder emails (R-056) and answer retention (R-092). No user context.
	 *
	 * @return void
	 */
	public static function run_hourly() {
		TWTK_Reminders::run();
		TWTK_Privacy::run_retention();
	}
}
