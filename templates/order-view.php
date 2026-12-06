<?php
/**
 * Order page: processing, tickets, or a status message.
 *
 * @package PlanIt_Event_Tickets
 *
 * @var array<string,mixed> $vars Provided by TWTK_Ticket_Page::render().
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$twtk_order  = $vars['order'];
$twtk_event  = $vars['event'];
$twtk_rows   = $vars['rows'];
$twtk_items  = $vars['items'];
$twtk_notice = (string) $vars['notice'];
$twtk_status = (string) $twtk_order['status'];
$twtk_cur    = (string) $twtk_order['currency'];
$twtk_paid   = in_array( $twtk_status, array( 'paid', 'partially_refunded', 'disputed' ), true );
?>
<div class="twtk twtk-order" data-twtk-status="<?php echo esc_attr( $twtk_status ); ?>">
	<h2 class="twtk-heading"><?php echo esc_html( $twtk_event['title'] ); ?></h2>
	<p class="twtk-event-meta">
		<?php echo esc_html( trim( $twtk_event['when'] . ( '' !== $twtk_event['venue'] ? ' - ' . $twtk_event['venue'] : '' ) ) ); ?>
	</p>

	<?php if ( 'released' === $twtk_notice ) : ?>
		<div class="twtk-notice" role="status"><?php esc_html_e( 'Checkout cancelled. Your held tickets have been released.', 'planit-event-tickets' ); ?></div>
	<?php endif; ?>

	<?php if ( 'pending' === $twtk_status && 'released' !== $twtk_notice ) : ?>
		<div class="twtk-processing" role="status" aria-live="polite" data-twtk-poll="<?php echo esc_attr( $twtk_order['order_key'] ); ?>">
			<p><strong><?php esc_html_e( 'Confirming your payment...', 'planit-event-tickets' ); ?></strong></p>
			<p class="twtk-processing-text"><?php esc_html_e( 'This page updates by itself as soon as your payment clears. Your tickets will also be emailed to you.', 'planit-event-tickets' ); ?></p>
			<noscript>
				<p><a href="<?php echo esc_url( TWTK_Orders::order_url( $twtk_order ) ); ?>"><?php esc_html_e( 'Reload this page to check again.', 'planit-event-tickets' ); ?></a></p>
			</noscript>
		</div>
	<?php elseif ( $twtk_paid ) : ?>
		<?php if ( 'disputed' === $twtk_status ) : ?>
			<div class="twtk-notice" role="status"><?php esc_html_e( 'This order is under review. Please contact the organiser if you have questions.', 'planit-event-tickets' ); ?></div>
		<?php endif; ?>
		<p class="twtk-thanks">
			<?php
			echo esc_html(
				sprintf(
					/* translators: %d: order number */
					__( 'Thank you! Order #%d is confirmed.', 'planit-event-tickets' ),
					(int) $twtk_order['id']
				)
			);
			?>
		</p>

		<div class="twtk-tickets">
			<?php foreach ( $twtk_rows as $twtk_row ) : ?>
				<?php $twtk_ticket = $twtk_row['ticket']; ?>
				<div class="twtk-ticket twtk-ticket-<?php echo esc_attr( $twtk_ticket['status'] ); ?>">
					<div class="twtk-ticket-body">
						<div class="twtk-ticket-type"><?php echo esc_html( $twtk_row['type_name'] ); ?></div>
						<div class="twtk-ticket-name"><?php echo esc_html( '' !== $twtk_ticket['attendee_name'] ? $twtk_ticket['attendee_name'] : $twtk_order['buyer_name'] ); ?></div>
						<div class="twtk-ticket-code"><?php echo esc_html( $twtk_ticket['ticket_code'] ); ?></div>
						<?php if ( 'valid' !== $twtk_ticket['status'] ) : ?>
							<div class="twtk-ticket-void"><?php echo esc_html( 'void' === $twtk_ticket['status'] ? __( 'Cancelled', 'planit-event-tickets' ) : __( 'Not valid', 'planit-event-tickets' ) ); ?></div>
						<?php endif; ?>
					</div>
					<?php if ( '' !== $twtk_row['svg'] ) : ?>
						<div class="twtk-ticket-qr" role="img" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: ticket code */ __( 'QR code for ticket %s', 'planit-event-tickets' ), $twtk_ticket['ticket_code'] ) ); ?>">
							<?php echo wp_kses( $twtk_row['svg'], TWTK_QR::svg_allowed_html() ); ?>
						</div>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
		</div>

		<table class="twtk-table twtk-order-lines">
			<tbody>
			<?php foreach ( $twtk_items as $twtk_item ) : ?>
				<tr>
					<td><?php echo esc_html( (int) $twtk_item['qty'] . ' x ' . $twtk_item['name_snapshot'] ); ?></td>
					<td class="twtk-amount"><?php echo esc_html( TWTK_Money::format( (int) $twtk_item['line_total_minor'], $twtk_cur, true ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
			<tfoot>
				<?php foreach ( TWTK_Adjustments::breakdown( $twtk_order ) as $twtk_adj ) : ?>
					<tr class="<?php echo esc_attr( 'twtk-row-' . $twtk_adj['key'] ); ?>">
						<th scope="row">
							<?php echo esc_html( $twtk_adj['label'] ); ?>
							<?php if ( '' !== $twtk_adj['note'] ) : ?>
								<small>(<?php echo esc_html( $twtk_adj['note'] ); ?>)</small>
							<?php endif; ?>
						</th>
						<td class="twtk-amount"><?php echo esc_html( TWTK_Money::format( (int) $twtk_adj['minor'], $twtk_cur ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Total', 'planit-event-tickets' ); ?></th>
					<td class="twtk-amount"><strong><?php echo esc_html( TWTK_Money::format( (int) $twtk_order['total_minor'], $twtk_cur, true ) ); ?></strong></td>
				</tr>
			</tfoot>
		</table>

		<p class="twtk-actions">
			<button type="button" class="twtk-button" data-twtk-print hidden><?php esc_html_e( 'Print tickets', 'planit-event-tickets' ); ?></button>
			<?php if ( TWTK_Ticket_Pdf::enabled() ) : ?>
				<a class="twtk-button twtk-pdf-link" href="<?php echo esc_url( TWTK_Ticket_Pdf::url( $twtk_order ) ); ?>"><?php esc_html_e( 'Download PDF tickets', 'planit-event-tickets' ); ?></a>
			<?php endif; ?>
		</p>
	<?php elseif ( 'expired' === $twtk_status ) : ?>
		<div class="twtk-errors" role="alert"><?php esc_html_e( 'Your hold on these tickets expired before payment completed. Please choose your tickets again.', 'planit-event-tickets' ); ?></div>
	<?php elseif ( 'failed' === $twtk_status ) : ?>
		<div class="twtk-errors" role="alert"><?php esc_html_e( 'The payment did not go through, so no tickets were issued. Please try again.', 'planit-event-tickets' ); ?></div>
	<?php elseif ( 'refunded' === $twtk_status ) : ?>
		<div class="twtk-notice" role="status"><?php esc_html_e( 'This order has been refunded.', 'planit-event-tickets' ); ?></div>
	<?php elseif ( 'cancelled' === $twtk_status && 'released' !== $twtk_notice ) : ?>
		<div class="twtk-notice" role="status"><?php esc_html_e( 'This order was cancelled.', 'planit-event-tickets' ); ?></div>
	<?php endif; ?>

	<?php if ( '' !== $twtk_event['url'] && ! $twtk_paid ) : ?>
		<p><a href="<?php echo esc_url( $twtk_event['url'] ); ?>"><?php esc_html_e( 'Back to the event', 'planit-event-tickets' ); ?></a></p>
	<?php endif; ?>
</div>
