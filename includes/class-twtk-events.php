<?php
/**
 * Read-only access to PlanIt event data (post meta owned by PlanIt Event Manager).
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Event summary for emails, ticket pages and admin screens.
 */
class TWTK_Events {

	/**
	 * Summary of an event.
	 *
	 * @param int $event_id Event post ID.
	 * @return array{id:int,title:string,url:string,when:string,venue:string}
	 */
	public static function summary( $event_id ) {
		$event_id = (int) $event_id;
		$title    = get_the_title( $event_id );
		$url      = get_permalink( $event_id );
		$start    = (string) get_post_meta( $event_id, '_twec_event_start_date', true );
		$stime    = (string) get_post_meta( $event_id, '_twec_event_start_time', true );
		$end      = (string) get_post_meta( $event_id, '_twec_event_end_date', true );
		$all_day  = (bool) get_post_meta( $event_id, '_twec_event_all_day', true );

		$when = '';
		if ( '' !== $start ) {
			$ts   = strtotime( $start . ( ( '' !== $stime && ! $all_day ) ? ' ' . $stime : '' ) );
			$when = false === $ts ? $start : wp_date( ( '' !== $stime && ! $all_day ) ? get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) : get_option( 'date_format' ), $ts );
			if ( '' !== $end && $end !== $start ) {
				$end_ts = strtotime( $end );
				if ( false !== $end_ts ) {
					$when .= ' - ' . wp_date( get_option( 'date_format' ), $end_ts );
				}
			}
		}

		$venue    = '';
		$venue_id = (int) get_post_meta( $event_id, '_twec_event_venue', true );
		if ( $venue_id > 0 ) {
			$venue = get_the_title( $venue_id );
		}

		return array(
			'id'    => $event_id,
			'title' => '' !== $title ? $title : __( 'Event', 'planit-event-tickets' ),
			'url'   => $url ? $url : '',
			'when'  => $when,
			'venue' => $venue,
		);
	}

	/**
	 * Published events for admin pickers (capped).
	 *
	 * @param int $limit Max events.
	 * @return array<int,string> ID => title
	 */
	public static function pick_list( $limit = 200 ) {
		$posts = get_posts(
			array(
				'post_type'      => 'twec_event',
				'post_status'    => array( 'publish', 'draft', 'future', 'private' ),
				'posts_per_page' => max( 1, (int) $limit ),
				'orderby'        => 'date',
				'order'          => 'DESC',
				'no_found_rows'  => true,
			)
		);
		$out   = array();
		foreach ( $posts as $post ) {
			$out[ (int) $post->ID ] = get_the_title( $post );
		}
		return $out;
	}
}
