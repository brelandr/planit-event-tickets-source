<?php
/**
 * Database helpers.
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Table names and small DB utilities.
 */
class TWTK_DB {

	/**
	 * Full table name for a short name (ticket_types, orders, ...).
	 *
	 * @param string $short Short table name without prefix.
	 * @return string
	 */
	public static function table( $short ) {
		global $wpdb;
		return $wpdb->prefix . 'twtk_' . $short;
	}

	/**
	 * Current time as a GMT MySQL datetime.
	 *
	 * @param int|null $ts Optional timestamp.
	 * @return string
	 */
	public static function now_gmt( $ts = null ) {
		return gmdate( 'Y-m-d H:i:s', null === $ts ? time() : (int) $ts );
	}

	/**
	 * Parse a GMT MySQL datetime into a timestamp (0 for empty/zero dates).
	 *
	 * @param string|null $gmt Datetime string.
	 * @return int
	 */
	public static function to_ts( $gmt ) {
		if ( empty( $gmt ) || '0000-00-00 00:00:00' === $gmt ) {
			return 0;
		}
		$ts = strtotime( $gmt . ' UTC' );
		return false === $ts ? 0 : (int) $ts;
	}
}
