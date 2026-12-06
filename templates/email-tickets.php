<?php
/**
 * Tickets email (HTML). Variables come from TWTK_Email::build() as $vars.
 *
 * Email clients ignore external CSS, so styles are inline. This is an HTML email body,
 * not a front-end page, which is why there are no enqueued assets here.
 *
 * @package PlanIt_Event_Tickets
 *
 * @var array<string,mixed> $vars
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$twtk_order  = $vars['order'];
$twtk_event  = $vars['event'];
$twtk_cur    = $twtk_order['currency'];
$twtk_border = 'border:1px solid #dcdcde;';
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo esc_html( $twtk_event['title'] ); ?></title>
</head>
<body style="margin:0;padding:0;background:#f0f0f1;font-family:Arial,Helvetica,sans-serif;color:#1d2327;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f0f0f1;padding:24px 0;">
<tr><td align="center">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;<?php echo esc_attr( $twtk_border ); ?>">
	<?php if ( '' !== $vars['logo_url'] ) : ?>
	<tr><td style="padding:20px 24px 0;"><img src="<?php echo esc_url( $vars['logo_url'] ); ?>" alt="" style="max-width:200px;height:auto;"></td></tr>
	<?php endif; ?>
	<tr><td style="padding:20px 24px 8px;">
		<h1 style="margin:0 0 8px;font-size:22px;line-height:1.3;"><?php echo esc_html( $twtk_event['title'] ); ?></h1>
		<?php if ( '' !== $twtk_event['when'] ) : ?>
			<p style="margin:0;font-size:15px;"><?php echo esc_html( $twtk_event['when'] ); ?></p>
		<?php endif; ?>
		<?php if ( '' !== $twtk_event['venue'] ) : ?>
			<p style="margin:0;font-size:15px;"><?php echo esc_html( $twtk_event['venue'] ); ?></p>
		<?php endif; ?>
	</td></tr>
	<?php if ( '' !== trim( (string) $vars['intro_html'] ) ) : ?>
	<tr><td style="padding:8px 24px;font-size:15px;line-height:1.5;"><?php echo wp_kses_post( wpautop( $vars['intro_html'] ) ); ?></td></tr>
	<?php endif; ?>
	<tr><td style="padding:8px 24px;">
		<p style="margin:0 0 6px;font-size:14px;color:#50575e;">
			<?php
			/* translators: %d: order number */
			echo esc_html( sprintf( __( 'Order #%d', 'planit-event-tickets' ), (int) $twtk_order['id'] ) );
			?>
		</p>
		<table role="presentation" width="100%" cellpadding="6" cellspacing="0" style="font-size:14px;">
			<?php foreach ( $vars['items'] as $twtk_item ) : ?>
			<tr>
				<td style="border-bottom:1px solid #dcdcde;"><?php echo esc_html( (int) $twtk_item['qty'] . ' x ' . $twtk_item['name_snapshot'] ); ?></td>
				<td align="right" style="border-bottom:1px solid #dcdcde;"><?php echo esc_html( TWTK_Money::format( (int) $twtk_item['line_total_minor'], $twtk_cur, true ) ); ?></td>
			</tr>
			<?php endforeach; ?>
			<?php foreach ( TWTK_Adjustments::breakdown( $twtk_order ) as $twtk_adj ) : ?>
			<tr>
				<td style="border-bottom:1px solid #dcdcde;">
					<?php echo esc_html( $twtk_adj['label'] ); ?>
					<?php if ( '' !== $twtk_adj['note'] ) : ?>
						<span style="color:#50575e;font-size:12px;">(<?php echo esc_html( $twtk_adj['note'] ); ?>)</span>
					<?php endif; ?>
				</td>
				<td align="right" style="border-bottom:1px solid #dcdcde;"><?php echo esc_html( TWTK_Money::format( (int) $twtk_adj['minor'], $twtk_cur ) ); ?></td>
			</tr>
			<?php endforeach; ?>
			<tr>
				<td><strong><?php esc_html_e( 'Total', 'planit-event-tickets' ); ?></strong></td>
				<td align="right"><strong><?php echo esc_html( TWTK_Money::format( (int) $twtk_order['total_minor'], $twtk_cur, true ) ); ?></strong></td>
			</tr>
		</table>
	</td></tr>

	<?php foreach ( $vars['rows'] as $twtk_row ) : ?>
		<?php
		$twtk_ticket = $twtk_row['ticket'];
		if ( (int) $twtk_ticket['admits'] <= 0 ) {
			continue;
		}
		?>
	<tr><td style="padding:12px 24px;">
		<table role="presentation" width="100%" cellpadding="12" cellspacing="0" style="<?php echo esc_attr( $twtk_border ); ?>">
			<tr>
				<td style="font-size:15px;line-height:1.5;">
					<strong><?php echo esc_html( '' !== $twtk_ticket['attendee_name'] ? $twtk_ticket['attendee_name'] : $twtk_order['buyer_name'] ); ?></strong><br>
					<?php
					$twtk_types = TWTK_Ticket_Types::get( (int) $twtk_ticket['ticket_type_id'] );
					echo esc_html( $twtk_types ? $twtk_types['name'] : '' );
					?>
					<br>
					<span style="font-family:monospace;font-size:16px;letter-spacing:1px;"><?php echo esc_html( $twtk_ticket['ticket_code'] ); ?></span>
				</td>
				<?php if ( '' !== $twtk_row['cid'] ) : ?>
				<td width="170" align="right">
					<img src="cid:<?php echo esc_attr( $twtk_row['cid'] ); ?>" width="150" height="150" alt="<?php echo esc_attr( sprintf( /* translators: %s: ticket code */ __( 'QR code for ticket %s', 'planit-event-tickets' ), $twtk_ticket['ticket_code'] ) ); ?>" style="display:block;background:#ffffff;">
				</td>
				<?php endif; ?>
			</tr>
		</table>
	</td></tr>
	<?php endforeach; ?>

	<tr><td style="padding:12px 24px 20px;font-size:15px;">
		<p style="margin:0 0 12px;"><?php esc_html_e( 'Show your QR code at the door. You can also open and print your tickets here:', 'planit-event-tickets' ); ?></p>
		<p style="margin:0;"><a href="<?php echo esc_url( $vars['order_url'] ); ?>" style="display:inline-block;background:#2271b1;color:#ffffff;text-decoration:none;padding:10px 18px;border-radius:3px;"><?php esc_html_e( 'View my tickets', 'planit-event-tickets' ); ?></a></p>
	</td></tr>
	<?php if ( ! empty( $vars['policy_text'] ) ) : ?>
	<tr><td style="padding:0 24px 12px;font-size:13px;color:#50575e;line-height:1.5;"><strong><?php esc_html_e( 'Refund policy', 'planit-event-tickets' ); ?>:</strong> <?php echo esc_html( $vars['policy_text'] ); ?></td></tr>
	<?php endif; ?>
	<?php if ( '' !== trim( (string) $vars['footer_html'] ) ) : ?>
	<tr><td style="padding:0 24px 20px;font-size:13px;color:#50575e;line-height:1.5;"><?php echo wp_kses_post( wpautop( $vars['footer_html'] ) ); ?></td></tr>
	<?php endif; ?>
</table>
</td></tr>
</table>
</body>
</html>
