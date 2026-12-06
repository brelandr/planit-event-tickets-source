<?php
/**
 * Buyer-facing order page: processing, tickets, and failure messages.
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Looked up by the unguessable order key in the URL.
 */
class TWTK_Ticket_Page {

	/**
	 * Render the order page.
	 *
	 * @param string              $order_key Order key.
	 * @param array<string,mixed> $state     Request state from TWTK_Public.
	 * @return string
	 */
	public static function render( $order_key, array $state = array() ) {
		$order = TWTK_Orders::get_by_key( $order_key );
		if ( ! $order ) {
			return '<div class="twtk twtk-order"><p class="twtk-errors" role="alert">' . esc_html__( 'We could not find that order. Check the link in your email.', 'planit-event-tickets' ) . '</p></div>';
		}

		$tickets = array();
		$rows    = array();
		if ( in_array( $order['status'], array( 'paid', 'partially_refunded', 'disputed' ), true ) ) {
			$tickets = TWTK_Tickets::get_by_order( (int) $order['id'] );
			foreach ( $tickets as $ticket ) {
				if ( (int) $ticket['admits'] <= 0 ) {
					continue;
				}
				$type   = TWTK_Ticket_Types::get( (int) $ticket['ticket_type_id'] );
				$rows[] = array(
					'ticket'    => $ticket,
					'type_name' => $type ? (string) $type['name'] : '',
					'svg'       => 'valid' === $ticket['status'] ? TWTK_QR::svg( TWTK_Tickets::build_payload( $ticket ) ) : '',
				);
			}
		}

		return TWTK_Public::render_template(
			'order-view',
			array(
				'order'  => $order,
				'event'  => TWTK_Events::summary( (int) $order['event_id'] ),
				'items'  => TWTK_Orders::get_items( (int) $order['id'] ),
				'rows'   => $rows,
				'notice' => isset( $state['cancel_notice'] ) ? (string) $state['cancel_notice'] : '',
			)
		);
	}
}
