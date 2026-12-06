<?php
/**
 * Emails: receipt with QR tickets, admin notice, resend links (R-051, R-053..R-055).
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds and sends the ticket emails. QR codes are embedded as CID attachments because Gmail
 * strips data: URIs.
 */
class TWTK_Email {

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		// Reserved for future hooks (reminders in M3).
	}

	/**
	 * After payment: buyer receipt + tickets, attendee copies, admin notification.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function send_paid_emails( $order_id ) {
		$order = TWTK_Orders::get( $order_id );
		if ( ! $order ) {
			return;
		}
		self::send_buyer_tickets( $order );
		self::send_attendee_copies( $order );
		self::send_admin_notice( $order );
	}

	/**
	 * Resend the buyer email (admin action).
	 *
	 * @param int $order_id Order ID.
	 * @return bool
	 */
	public static function resend( $order_id ) {
		$order = TWTK_Orders::get( $order_id );
		if ( ! $order || ! in_array( $order['status'], array( 'paid', 'partially_refunded' ), true ) ) {
			return false;
		}
		$ok = self::send_buyer_tickets( $order );
		TWTK_Orders::add_event( (int) $order['id'], 'resend', $ok ? __( 'Tickets email resent to the buyer.', 'planit-event-tickets' ) : __( 'Resend failed.', 'planit-event-tickets' ) );
		return $ok;
	}

	/**
	 * Replace {event} and {order} in a subject template.
	 *
	 * @param string              $template Subject template.
	 * @param array<string,mixed> $order    Order row.
	 * @param string              $event    Event title.
	 * @return string
	 */
	public static function subject( $template, array $order, $event ) {
		if ( '' === trim( (string) $template ) ) {
			/* translators: %s: event title */
			$template = __( 'Your tickets for %s', 'planit-event-tickets' );
			return sprintf( $template, $event );
		}
		return str_replace(
			array( '{event}', '{order}' ),
			array( $event, '#' . (int) $order['id'] ),
			wp_strip_all_tags( (string) $template )
		);
	}

	/**
	 * Common headers (HTML, optional From).
	 *
	 * @return string[]
	 */
	private static function headers() {
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		$name    = (string) TWTK_Settings::get( 'email_from_name', '' );
		$addr    = (string) TWTK_Settings::get( 'email_from_address', '' );
		if ( '' !== $addr && is_email( $addr ) ) {
			$from      = '' !== $name ? str_replace( array( "\r", "\n", '"', '<', '>' ), '', $name ) : get_bloginfo( 'name' );
			$headers[] = 'From: ' . $from . ' <' . $addr . '>';
		}
		return $headers;
	}

	/**
	 * Valid, QR-bearing tickets of an order.
	 *
	 * @param int $order_id Order ID.
	 * @return array<int,array<string,mixed>>
	 */
	private static function valid_tickets( $order_id ) {
		$out = array();
		foreach ( TWTK_Tickets::get_by_order( $order_id ) as $t ) {
			if ( 'valid' === $t['status'] ) {
				$out[] = $t;
			}
		}
		return $out;
	}

	/**
	 * Build the email body parts for a set of tickets.
	 *
	 * @param array<string,mixed>            $order   Order row.
	 * @param array<int,array<string,mixed>> $tickets Tickets to include.
	 * @param string                         $intro   Optional intro override.
	 * @return array{html:string,text:string,embeds:array<string,string>,attachments:array<string,string>}
	 */
	public static function build( array $order, array $tickets, $intro = '' ) {
		$event  = TWTK_Events::summary( (int) $order['event_id'] );
		$embeds = array();
		$view   = array();
		foreach ( $tickets as $t ) {
			$entry = array(
				'ticket'  => $t,
				'cid'     => '',
				'payload' => '',
			);
			if ( (int) $t['admits'] > 0 ) {
				$entry['payload'] = TWTK_Tickets::build_payload( $t );
				$png              = TWTK_QR::png( $entry['payload'], 6 );
				if ( '' !== $png ) {
					$cid            = 'twtk-qr-' . (int) $t['id'];
					$embeds[ $cid ] = $png;
					$entry['cid']   = $cid;
				}
			}
			$view[] = $entry;
		}

		$logo_id  = (int) TWTK_Settings::get( 'email_logo_id', 0 );
		$logo_url = $logo_id > 0 ? (string) wp_get_attachment_image_url( $logo_id, 'medium' ) : '';
		$vars     = array(
			'order'       => $order,
			'event'       => $event,
			'rows'        => $view,
			'items'       => TWTK_Orders::get_items( (int) $order['id'] ),
			'order_url'   => TWTK_Orders::order_url( $order ),
			'logo_url'    => $logo_url,
			'intro_html'  => '' !== $intro ? $intro : self::event_intro( (int) $order['event_id'] ),
			'footer_html' => (string) TWTK_Settings::get( 'email_footer', '' ),
			'policy_text' => TWTK_Refunds::policy_for_event( (int) $order['event_id'] ),
		);
		/**
		 * Filter the template variables for the tickets email.
		 *
		 * @param array<string,mixed> $vars Template variables.
		 */
		$vars = (array) apply_filters( 'twtk_email_args', $vars );

		ob_start();
		include TWTK_PLUGIN_DIR . 'templates/email-tickets.php';
		$html = (string) ob_get_clean();

		$attachments = array();
		if ( TWTK_Ticket_Pdf::attach_enabled() ) {
			$pdf = TWTK_Ticket_Pdf::build_for_order( $order, $tickets );
			if ( '' !== $pdf ) {
				$attachments[ TWTK_Ticket_Pdf::filename( $order ) ] = $pdf;
			}
		}

		return array(
			'html'        => $html,
			'text'        => self::build_text( $vars ),
			'embeds'      => $embeds,
			'attachments' => $attachments,
		);
	}

	/**
	 * Intro for an event's ticket email: the event's own text (plain text, set by a recipe), else the global intro.
	 *
	 * @param int $event_id Event ID.
	 * @return string HTML.
	 */
	private static function event_intro( $event_id ) {
		$own = trim( (string) get_post_meta( (int) $event_id, TWTK_Settings::EVENT_INTRO_META, true ) );
		if ( '' !== $own ) {
			return '<p>' . esc_html( $own ) . '</p>';
		}
		return (string) TWTK_Settings::get( 'email_intro', '' );
	}

	/**
	 * Plain text alternative.
	 *
	 * @param array<string,mixed> $v Template variables.
	 * @return string
	 */
	private static function build_text( array $v ) {
		$o     = $v['order'];
		$lines = array();
		/* translators: %d: order number */
		$lines[] = sprintf( __( 'Order #%d', 'planit-event-tickets' ), (int) $o['id'] );
		$lines[] = $v['event']['title'];
		if ( '' !== $v['event']['when'] ) {
			$lines[] = $v['event']['when'];
		}
		if ( '' !== $v['event']['venue'] ) {
			$lines[] = $v['event']['venue'];
		}
		$lines[] = '';
		foreach ( $v['items'] as $item ) {
			$lines[] = (int) $item['qty'] . ' x ' . $item['name_snapshot'] . ' - ' . TWTK_Money::format( (int) $item['line_total_minor'], $o['currency'], true );
		}
		foreach ( TWTK_Adjustments::breakdown( $o ) as $adj ) {
			$lines[] = $adj['label'] . ( '' !== $adj['note'] ? ' (' . $adj['note'] . ')' : '' ) . ': ' . TWTK_Money::format( (int) $adj['minor'], $o['currency'] );
		}
		$lines[] = __( 'Total', 'planit-event-tickets' ) . ': ' . TWTK_Money::format( (int) $o['total_minor'], $o['currency'], true );
		$lines[] = '';
		foreach ( $v['rows'] as $row ) {
			$t = $row['ticket'];
			if ( (int) $t['admits'] <= 0 ) {
				continue;
			}
			$lines[] = $t['attendee_name'] . ' - ' . $t['ticket_code'];
		}
		if ( ! empty( $v['policy_text'] ) ) {
			$lines[] = '';
			$lines[] = __( 'Refund policy', 'planit-event-tickets' ) . ': ' . $v['policy_text'];
		}
		$lines[] = '';
		$lines[] = __( 'Your tickets (show the QR code at the door):', 'planit-event-tickets' );
		$lines[] = $v['order_url'];
		return wp_strip_all_tags( implode( "\n", $lines ) );
	}

	/**
	 * Send mail with CID-embedded images and a plain text alternative.
	 *
	 * @param string              $to      Recipient.
	 * @param string              $subject Subject.
	 * @param array<string,mixed> $parts   From build().
	 * @param int                 $order_id Order for timeline logging.
	 * @return bool
	 */
	private static function deliver( $to, $subject, array $parts, $order_id ) {
		$embeds      = $parts['embeds'];
		$alt         = $parts['text'];
		$attachments = isset( $parts['attachments'] ) ? (array) $parts['attachments'] : array();
		$init        = static function ( $phpmailer ) use ( $embeds, $alt, $attachments ) {
			foreach ( $embeds as $cid => $bytes ) {
				$phpmailer->addStringEmbeddedImage( $bytes, $cid, $cid . '.png', 'base64', 'image/png' );
			}
			foreach ( $attachments as $name => $bytes ) {
				$phpmailer->addStringAttachment( $bytes, (string) $name, 'base64', 'application/pdf' );
			}
			$phpmailer->AltBody = $alt; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
		};
		$failed = static function ( $error ) use ( $order_id ) {
			$msg = is_wp_error( $error ) ? $error->get_error_message() : '';
			TWTK_Orders::add_event( $order_id, 'email_failed', substr( wp_strip_all_tags( (string) $msg ), 0, 200 ), 0 );
		};
		add_action( 'phpmailer_init', $init );
		add_action( 'wp_mail_failed', $failed );
		$args = (array) apply_filters(
			'twtk_mail_args',
			array(
				'to'      => $to,
				'subject' => $subject,
				'message' => $parts['html'],
				'headers' => self::headers(),
			),
			$order_id
		);
		$sent = wp_mail( $args['to'], $args['subject'], $args['message'], $args['headers'] );
		if ( ! $sent ) {
			// R-058: the failure is on the order timeline (wp_mail_failed above); try once more.
			$sent = wp_mail( $args['to'], $args['subject'], $args['message'], $args['headers'] );
		}
		remove_action( 'phpmailer_init', $init );
		remove_action( 'wp_mail_failed', $failed );
		return (bool) $sent;
	}

	/**
	 * Receipt and tickets to the buyer.
	 *
	 * @param array<string,mixed> $order Order row.
	 * @return bool
	 */
	public static function send_buyer_tickets( array $order ) {
		$tickets = self::valid_tickets( (int) $order['id'] );
		$parts   = self::build( $order, $tickets );
		$event   = get_the_title( (int) $order['event_id'] );
		$subject = self::subject( (string) TWTK_Settings::get( 'email_subject', '' ), $order, $event );
		$ok      = self::deliver( $order['buyer_email'], $subject, $parts, (int) $order['id'] );
		TWTK_Orders::add_event( (int) $order['id'], $ok ? 'email_sent' : 'email_failed', $ok ? __( 'Tickets email sent to the buyer.', 'planit-event-tickets' ) : __( 'Tickets email could not be sent.', 'planit-event-tickets' ), 0 );
		return $ok;
	}

	/**
	 * Separate copies to attendees whose email differs from the buyer's.
	 *
	 * @param array<string,mixed> $order Order row.
	 * @return void
	 */
	public static function send_attendee_copies( array $order ) {
		$by_email = array();
		foreach ( self::valid_tickets( (int) $order['id'] ) as $t ) {
			$email = strtolower( (string) $t['attendee_email'] );
			if ( '' === $email || strtolower( (string) $order['buyer_email'] ) === $email || (int) $t['admits'] <= 0 ) {
				continue;
			}
			$by_email[ $email ][] = $t;
		}
		foreach ( $by_email as $email => $tickets ) {
			$parts   = self::build( $order, $tickets );
			$subject = self::subject( (string) TWTK_Settings::get( 'email_subject', '' ), $order, get_the_title( (int) $order['event_id'] ) );
			self::deliver( $email, $subject, $parts, (int) $order['id'] );
		}
	}

	/**
	 * Notify organisers of a paid order (R-055).
	 *
	 * @param array<string,mixed> $order Order row.
	 * @return void
	 */
	public static function send_admin_notice( array $order ) {
		$event = get_the_title( (int) $order['event_id'] );
		$admin = admin_url( 'edit.php?post_type=twec_event&page=twtk-orders&order=' . (int) $order['id'] );
		$lines = array();
		/* translators: 1: order number, 2: event title */
		$lines[] = sprintf( __( 'New paid order #%1$d for %2$s.', 'planit-event-tickets' ), (int) $order['id'], $event );
		$lines[] = '';
		$lines[] = __( 'Buyer', 'planit-event-tickets' ) . ': ' . $order['buyer_name'] . ' <' . $order['buyer_email'] . '>';
		foreach ( TWTK_Orders::get_items( (int) $order['id'] ) as $item ) {
			$lines[] = (int) $item['qty'] . ' x ' . $item['name_snapshot'];
		}
		foreach ( TWTK_Adjustments::breakdown( $order ) as $adj ) {
			$lines[] = $adj['label'] . ': ' . TWTK_Money::format( (int) $adj['minor'], $order['currency'] );
		}
		$lines[] = __( 'Total', 'planit-event-tickets' ) . ': ' . TWTK_Money::format( (int) $order['total_minor'], $order['currency'], true );
		$lines[] = '';
		$lines[] = $admin;
		$subject = sprintf(
			/* translators: 1: order number, 2: event title */
			__( '[Tickets] New order #%1$d - %2$s', 'planit-event-tickets' ),
			(int) $order['id'],
			$event
		);
		wp_mail( TWTK_Settings::notify_recipients( (int) $order['event_id'] ), $subject, wp_strip_all_tags( implode( "\n", $lines ) ) );
	}

	/**
	 * Reminder before the event: the same QR tickets with a short intro (R-056).
	 *
	 * @param array<string,mixed> $order Order row.
	 * @return bool
	 */
	public static function send_reminder( array $order ) {
		$tickets = self::valid_tickets( (int) $order['id'] );
		if ( empty( $tickets ) ) {
			return false;
		}
		$summary = TWTK_Events::summary( (int) $order['event_id'] );
		$intro   = '<p>' . esc_html(
			sprintf(
				/* translators: 1: event title, 2: date and time */
				__( 'A reminder: %1$s is coming up (%2$s). Your tickets are below. Please show the QR code at the door.', 'planit-event-tickets' ),
				$summary['title'],
				'' !== $summary['when'] ? $summary['when'] : __( 'see the event page', 'planit-event-tickets' )
			)
		) . '</p>';
		$parts   = self::build( $order, $tickets, $intro );
		$subject = sprintf(
			/* translators: %s: event title */
			__( 'Reminder: %s is coming up', 'planit-event-tickets' ),
			$summary['title']
		);
		return self::deliver( $order['buyer_email'], $subject, $parts, (int) $order['id'] );
	}

	/**
	 * Plain text mail to the buyer about a refund (R-074), with the refund policy (R-075).
	 *
	 * @param array<string,mixed>|null $order  Order row.
	 * @param array<string,mixed>      $refund Refund row.
	 * @param int                      $voided Tickets voided by this refund.
	 * @return bool
	 */
	public static function send_refund_notice( $order, array $refund, $voided = 0 ) {
		if ( ! is_array( $order ) || ! is_email( (string) $order['buyer_email'] ) ) {
			return false;
		}
		$event = get_the_title( (int) $order['event_id'] );
		$lines = array();
		/* translators: %s: buyer name */
		$lines[] = sprintf( __( 'Hello %s,', 'planit-event-tickets' ), $order['buyer_name'] );
		$lines[] = '';
		$lines[] = sprintf(
			/* translators: 1: amount, 2: event title, 3: order number */
			__( 'We have refunded %1$s for %2$s (order #%3$d). It can take a few days to appear on your statement.', 'planit-event-tickets' ),
			TWTK_Money::format( (int) $refund['amount_minor'], $order['currency'], true ),
			$event,
			(int) $order['id']
		);
		if ( (int) $voided > 0 ) {
			$lines[] = __( 'The refunded tickets can no longer be used to enter the event.', 'planit-event-tickets' );
		}
		$policy = TWTK_Refunds::policy_for_event( (int) $order['event_id'] );
		if ( '' !== $policy ) {
			$lines[] = '';
			$lines[] = __( 'Refund policy', 'planit-event-tickets' ) . ': ' . $policy;
		}
		$lines[] = '';
		$lines[] = TWTK_Orders::order_url( $order );
		$ok      = wp_mail(
			$order['buyer_email'],
			sprintf(
				/* translators: %s: event title */
				__( 'Your refund for %s', 'planit-event-tickets' ),
				$event
			),
			wp_strip_all_tags( implode( "\n", $lines ) )
		);
		TWTK_Orders::add_event( (int) $order['id'], $ok ? 'email_sent' : 'email_failed', $ok ? __( 'Refund email sent to the buyer.', 'planit-event-tickets' ) : __( 'Refund email could not be sent.', 'planit-event-tickets' ), 0 );
		return (bool) $ok;
	}

	/**
	 * A late payment that could not be honoured was refunded: tell the buyer and the organisers (R-023).
	 *
	 * @param array<string,mixed>|null $order Order row.
	 * @return void
	 */
	public static function send_late_refund_notices( $order ) {
		if ( ! is_array( $order ) ) {
			return;
		}
		$event = get_the_title( (int) $order['event_id'] );
		if ( is_email( (string) $order['buyer_email'] ) ) {
			wp_mail(
				$order['buyer_email'],
				sprintf(
					/* translators: %s: event title */
					__( 'Your payment for %s was refunded', 'planit-event-tickets' ),
					$event
				),
				wp_strip_all_tags(
					sprintf(
						/* translators: 1: buyer name, 2: event title, 3: amount */
						__( "Hello %1\$s,\n\nYour payment arrived after your reservation for %2\$s had expired, and the tickets sold out in the meantime. We have refunded %3\$s in full, so you have not been charged. It can take a few days to appear on your statement.\n\nWe are sorry for the trouble.", 'planit-event-tickets' ),
						$order['buyer_name'],
						$event,
						TWTK_Money::format( (int) $order['total_minor'], $order['currency'], true )
					)
				)
			);
		}
		self::send_admin_alert(
			sprintf(
				/* translators: %d: order number */
				__( '[Tickets] Late payment on order #%d was refunded automatically', 'planit-event-tickets' ),
				(int) $order['id']
			),
			array( __( 'The payment arrived after the hold expired and no seats were left, so it was refunded in full and the buyer was emailed.', 'planit-event-tickets' ) ),
			(int) $order['id']
		);
	}

	/**
	 * Plain text message using the configured From name and address.
	 *
	 * @param string|string[] $to      Recipient(s).
	 * @param string          $subject Subject.
	 * @param string[]        $lines   Lines of text (empty string = blank line).
	 * @return bool
	 */
	public static function send_plain( $to, $subject, array $lines ) {
		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );
		$name    = (string) TWTK_Settings::get( 'email_from_name', '' );
		$addr    = (string) TWTK_Settings::get( 'email_from_address', '' );
		if ( '' !== $addr && is_email( $addr ) ) {
			$from      = '' !== $name ? str_replace( array( "\r", "\n", '"', '<', '>' ), '', $name ) : get_bloginfo( 'name' );
			$headers[] = 'From: ' . $from . ' <' . $addr . '>';
		}
		return (bool) wp_mail( $to, wp_strip_all_tags( $subject ), wp_strip_all_tags( implode( "\n", $lines ) ), $headers );
	}

	/**
	 * Short plain text alert to the organisers.
	 *
	 * @param string   $subject  Subject.
	 * @param string[] $lines    Paragraphs.
	 * @param int      $order_id Order the alert is about (adds a link).
	 * @return void
	 */
	public static function send_admin_alert( $subject, array $lines, $order_id = 0 ) {
		if ( $order_id > 0 ) {
			$lines[] = '';
			$lines[] = admin_url( 'edit.php?post_type=twec_event&page=twtk-orders&view=' . (int) $order_id );
		}
		$event_id = 0;
		if ( $order_id > 0 ) {
			$order    = TWTK_Orders::get( (int) $order_id );
			$event_id = $order ? (int) $order['event_id'] : 0;
		}
		wp_mail( TWTK_Settings::notify_recipients( $event_id ), $subject, wp_strip_all_tags( implode( "\n", $lines ) ) );
	}

	/**
	 * "Email me my tickets again": one message with links to the buyer's recent paid orders.
	 *
	 * The caller must show the same response whether or not anything was sent.
	 *
	 * @param string $email    Buyer email.
	 * @param int    $event_id Optional event filter.
	 * @return void
	 */
	public static function send_resend_links( $email, $event_id = 0 ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'orders' ) );
		if ( $event_id > 0 ) {
			$orders = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE buyer_email = %s AND status IN ('paid','partially_refunded') AND event_id = %d ORDER BY id DESC LIMIT 5", $email, (int) $event_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Table name from $wpdb->prefix; custom table.
		} else {
			$orders = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE buyer_email = %s AND status IN ('paid','partially_refunded') ORDER BY id DESC LIMIT 5", $email ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Table name from $wpdb->prefix; custom table.
		}
		if ( empty( $orders ) ) {
			return;
		}
		$lines = array( __( 'Here are the links to your tickets:', 'planit-event-tickets' ), '' );
		foreach ( $orders as $o ) {
			$lines[] = get_the_title( (int) $o['event_id'] ) . ' (#' . (int) $o['id'] . '): ' . TWTK_Orders::order_url( $o );
		}
		wp_mail( $email, __( 'Your tickets', 'planit-event-tickets' ), wp_strip_all_tags( implode( "\n", $lines ) ) );
	}
}
