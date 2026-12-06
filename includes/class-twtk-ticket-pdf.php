<?php
/**
 * Printable PDF tickets for an order: download link and optional email attachment.
 *
 * The PDF itself is drawn by TWTK_Pdf. This class decides who may get one (only a paid order's valid tickets),
 * collects the text for each page and sends the download.
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Order-level PDF tickets.
 */
class TWTK_Ticket_Pdf {

	/**
	 * Order statuses that may download tickets.
	 *
	 * @var string[]
	 */
	const PAID_STATUSES = array( 'paid', 'partially_refunded', 'disputed' );

	/**
	 * Is the PDF download switched on and possible on this server?
	 *
	 * @return bool
	 */
	public static function enabled() {
		return 'yes' === TWTK_Settings::get( 'pdf_tickets', 'yes' ) && TWTK_Pdf::available();
	}

	/**
	 * Should the PDF also be attached to the tickets email?
	 *
	 * @return bool
	 */
	public static function attach_enabled() {
		return self::enabled() && 'yes' === TWTK_Settings::get( 'pdf_attach', 'no' );
	}

	/**
	 * Download URL for an order's PDF.
	 *
	 * @param array<string,mixed> $order Order row.
	 * @return string
	 */
	public static function url( array $order ) {
		return add_query_arg( 'twtk_pdf', '1', TWTK_Orders::order_url( $order ) );
	}

	/**
	 * PDF bytes for the valid, admitting tickets of a paid order. Empty when there is nothing to print.
	 *
	 * @param array<string,mixed>                 $order   Order row.
	 * @param array<int,array<string,mixed>>|null $tickets Tickets to include (default: all valid ones).
	 * @return string
	 */
	public static function build_for_order( array $order, $tickets = null ) {
		if ( ! in_array( (string) $order['status'], self::PAID_STATUSES, true ) ) {
			return '';
		}
		if ( null === $tickets ) {
			$tickets = TWTK_Tickets::get_by_order( (int) $order['id'] );
		}
		$event  = TWTK_Events::summary( (int) $order['event_id'] );
		$footer = self::footer( $order );
		$pages  = array();
		foreach ( $tickets as $ticket ) {
			if ( 'valid' !== $ticket['status'] || (int) $ticket['admits'] <= 0 ) {
				continue;
			}
			$type    = TWTK_Ticket_Types::get( (int) $ticket['ticket_type_id'] );
			$pages[] = array(
				'event_title' => (string) $event['title'],
				'when'        => (string) $event['when'],
				'where'       => (string) $event['venue'],
				'type'        => $type ? (string) $type['name'] : '',
				'attendee'    => '' !== (string) $ticket['attendee_name'] ? (string) $ticket['attendee_name'] : (string) $order['buyer_name'],
				'code'        => (string) $ticket['ticket_code'],
				'payload'     => TWTK_Tickets::build_payload( $ticket ),
				'order_ref'   => '#' . (int) $order['id'],
				'footer'      => $footer,
			);
		}
		return array() === $pages ? '' : TWTK_Pdf::build( $pages );
	}

	/**
	 * File name for an order's download.
	 *
	 * @param array<string,mixed> $order Order row.
	 * @return string
	 */
	public static function filename( array $order ) {
		return TWTK_Pdf::filename( (string) get_the_title( (int) $order['event_id'] ), 'order' . (int) $order['id'] );
	}

	/**
	 * Footer text on every page: the organiser's email footer and the refund policy, as plain text.
	 *
	 * @param array<string,mixed> $order Order row.
	 * @return string
	 */
	private static function footer( array $order ) {
		$parts  = array();
		$footer = trim( wp_strip_all_tags( (string) TWTK_Settings::get( 'email_footer', '' ) ) );
		if ( '' !== $footer ) {
			$parts[] = $footer;
		}
		$policy = TWTK_Refunds::policy_for_event( (int) $order['event_id'] );
		if ( ! empty( $policy ) ) {
			$parts[] = __( 'Refund policy', 'planit-event-tickets' ) . ': ' . wp_strip_all_tags( (string) $policy );
		}
		return implode( "\n", $parts );
	}

	/**
	 * Send the download for the order named in the request and stop. Does nothing unless the order is paid.
	 *
	 * The unguessable order key in the URL is the capability, exactly as for the order page.
	 *
	 * @param array<string,mixed>|null $order Order row from the key.
	 * @return void
	 */
	public static function maybe_send( $order ) {
		if ( ! is_array( $order ) || ! self::enabled() ) {
			return;
		}
		$pdf = self::build_for_order( $order );
		if ( '' === $pdf ) {
			return;
		}
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Content-Type: application/pdf' );
			header( 'Content-Disposition: attachment; filename="' . self::filename( $order ) . '"' );
			header( 'Content-Length: ' . strlen( $pdf ) );
			header( 'X-Content-Type-Options: nosniff' );
		}
		echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary PDF bytes built by TWTK_Pdf; this is a file download, not HTML (escaping would corrupt it).
		exit;
	}
}
