<?php
/**
 * Refund panel and handlers on the order screen (R-070..R-072).
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin side of refunds: nonce first, capability second, then the refund engine.
 */
class TWTK_Admin_Refunds {

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_twtk_refund_order', array( __CLASS__, 'handle_refund' ) );
		add_action( 'admin_post_twtk_map_refund', array( __CLASS__, 'handle_map' ) );
	}

	/**
	 * Refund / void form submission.
	 *
	 * @return void
	 */
	public static function handle_refund() {
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only builds the nonce action name; verified on the next line.
		if ( ! isset( $_POST['twtk_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['twtk_nonce'] ) ), 'twtk_refund_order_' . $order_id ) ) {
			TWTK_Admin::deny( __( 'Security check failed.', 'planit-event-tickets' ) );
		}
		TWTK_Admin::require_cap();

		$order = TWTK_Orders::get( $order_id );
		if ( ! $order ) {
			wp_die( esc_html__( 'Order not found.', 'planit-event-tickets' ) );
		}
		$do         = isset( $_POST['twtk_do'] ) ? sanitize_key( wp_unslash( $_POST['twtk_do'] ) ) : '';
		$ticket_ids = isset( $_POST['twtk_tickets'] ) && is_array( $_POST['twtk_tickets'] ) ? array_map( 'absint', wp_unslash( $_POST['twtk_tickets'] ) ) : array();
		$release    = isset( $_POST['twtk_release'] ) && 'yes' === sanitize_key( wp_unslash( $_POST['twtk_release'] ) );
		$notify     = isset( $_POST['twtk_notify'] ) && 'yes' === sanitize_key( wp_unslash( $_POST['twtk_notify'] ) );
		$reason     = isset( $_POST['twtk_reason'] ) ? sanitize_key( wp_unslash( $_POST['twtk_reason'] ) ) : 'requested_by_customer';
		$note       = isset( $_POST['twtk_refund_note'] ) ? sanitize_text_field( wp_unslash( $_POST['twtk_refund_note'] ) ) : '';
		$amount_raw = isset( $_POST['twtk_amount'] ) ? sanitize_text_field( wp_unslash( $_POST['twtk_amount'] ) ) : '';
		$user_id    = get_current_user_id();
		$back       = array( 'view' => $order_id );

		if ( 'void' === $do ) {
			$result = TWTK_Refunds::cancel_tickets( $order_id, $ticket_ids, $release, $user_id, $note );
			if ( is_wp_error( $result ) ) {
				TWTK_Admin::redirect( 'twtk-orders', 'refund_failed', array_merge( $back, array( 'twtk_detail' => $result->get_error_message() ) ), 'error' );
			}
			TWTK_Admin::redirect(
				'twtk-orders',
				'voided',
				array_merge(
					$back,
					array(
						'twtk_detail' => sprintf( /* translators: %d: tickets voided */ _n( '%d ticket voided.', '%d tickets voided.', (int) $result, 'planit-event-tickets' ), (int) $result ),
					)
				)
			);
		}

		if ( ! in_array( $do, array( 'refund', 'refund_all' ), true ) ) {
			TWTK_Admin::redirect( 'twtk-orders', 'bulk_done', $back );
		}

		$amount = null;
		if ( 'refund' === $do && '' !== trim( $amount_raw ) ) {
			$amount = TWTK_Money::to_minor( $amount_raw, (string) $order['currency'] );
			if ( null === $amount ) {
				TWTK_Admin::redirect( 'twtk-orders', 'refund_failed', array_merge( $back, array( 'twtk_detail' => __( 'That amount is not valid.', 'planit-event-tickets' ) ) ), 'error' );
			}
		}
		$result = TWTK_Refunds::refund(
			$order_id,
			array(
				'ticket_ids'       => $ticket_ids,
				'amount_minor'     => $amount,
				'full'             => 'refund_all' === $do,
				'reason_code'      => array_key_exists( $reason, TWTK_Refunds::reasons() ) ? $reason : 'other',
				'note'             => $note,
				'release_capacity' => $release,
				'notify'           => $notify,
				'user_id'          => $user_id,
			)
		);
		if ( is_wp_error( $result ) ) {
			TWTK_Admin::redirect( 'twtk-orders', 'refund_failed', array_merge( $back, array( 'twtk_detail' => $result->get_error_message() ) ), 'error' );
		}
		TWTK_Admin::redirect(
			'twtk-orders',
			'refunded',
			array_merge(
				$back,
				array(
					'twtk_detail' => sprintf(
						/* translators: 1: amount, 2: number of tickets voided */
						__( '%1$s refunded; %2$d ticket(s) voided.', 'planit-event-tickets' ),
						TWTK_Money::format( (int) $result['amount_minor'], (string) $order['currency'], true ),
						(int) $result['voided']
					),
				)
			)
		);
	}

	/**
	 * Assign a dashboard refund to tickets.
	 *
	 * @return void
	 */
	public static function handle_map() {
		$refund_id = isset( $_POST['refund_id'] ) ? absint( wp_unslash( $_POST['refund_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only builds the nonce action name; verified on the next line.
		if ( ! isset( $_POST['twtk_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['twtk_nonce'] ) ), 'twtk_map_refund_' . $refund_id ) ) {
			TWTK_Admin::deny( __( 'Security check failed.', 'planit-event-tickets' ) );
		}
		TWTK_Admin::require_cap();

		$refund = TWTK_Refunds::get( $refund_id );
		if ( ! $refund ) {
			wp_die( esc_html__( 'Refund not found.', 'planit-event-tickets' ) );
		}
		$ticket_ids = isset( $_POST['twtk_tickets'] ) && is_array( $_POST['twtk_tickets'] ) ? array_map( 'absint', wp_unslash( $_POST['twtk_tickets'] ) ) : array();
		$release    = isset( $_POST['twtk_release'] ) && 'yes' === sanitize_key( wp_unslash( $_POST['twtk_release'] ) );
		$result     = TWTK_Refunds::map_to_tickets( $refund_id, $ticket_ids, $release, get_current_user_id() );
		$back       = array( 'view' => (int) $refund['order_id'] );
		if ( is_wp_error( $result ) ) {
			TWTK_Admin::redirect( 'twtk-orders', 'refund_failed', array_merge( $back, array( 'twtk_detail' => $result->get_error_message() ) ), 'error' );
		}
		TWTK_Admin::redirect(
			'twtk-orders',
			'refund_mapped',
			array_merge(
				$back,
				array(
					'twtk_detail' => sprintf( /* translators: %d: tickets voided */ _n( '%d ticket voided.', '%d tickets voided.', (int) $result, 'planit-event-tickets' ), (int) $result ),
				)
			)
		);
	}

	/**
	 * Render the refund history and forms on the order screen.
	 *
	 * @param array<string,mixed>            $order   Order row.
	 * @param array<int,array<string,mixed>> $tickets Order tickets.
	 * @param callable                       $fmt     Date formatter.
	 * @return void
	 */
	public static function render_panel( array $order, array $tickets, callable $fmt ) {
		wp_enqueue_script( 'twtk-admin', TWTK_PLUGIN_URL . 'assets/js/twtk-admin.js', array(), TWTK_VERSION, true );

		$order_id = (int) $order['id'];
		$cur      = (string) $order['currency'];
		$refunds  = TWTK_Refunds::for_order( $order_id );
		$values   = TWTK_Refunds::ticket_values( $order_id );
		$valid    = array();
		foreach ( $tickets as $ticket ) {
			if ( 'valid' === $ticket['status'] ) {
				$valid[] = $ticket;
			}
		}
		$left       = TWTK_Refunds::refundable_minor( $order );
		$can_refund = in_array( $order['status'], TWTK_Refunds::REFUNDABLE, true ) && $left > 0 && (int) $order['total_minor'] > 0 && '' !== (string) $order['gateway_payment_id'];
		$can_void   = in_array( $order['status'], array( 'paid', 'partially_refunded', 'refunded' ), true ) && ! empty( $valid );

		if ( empty( $refunds ) && ! $can_refund && ! $can_void ) {
			return;
		}

		echo '<h2>' . esc_html__( 'Refunds', 'planit-event-tickets' ) . '</h2>';

		if ( (int) $order['refunded_minor'] > 0 || (int) $order['total_minor'] > 0 ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: 1: refunded amount, 2: total, 3: amount left */
					__( 'Refunded %1$s of %2$s. Left to refund: %3$s.', 'planit-event-tickets' ),
					TWTK_Money::format( (int) $order['refunded_minor'], $cur, true ),
					TWTK_Money::format( (int) $order['total_minor'], $cur, true ),
					TWTK_Money::format( $left, $cur, true )
				)
			) . '</p>';
		}

		if ( ! empty( $refunds ) ) {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'When', 'planit-event-tickets' ) . '</th><th>' . esc_html__( 'Amount', 'planit-event-tickets' ) . '</th><th>' . esc_html__( 'Source', 'planit-event-tickets' ) . '</th><th>' . esc_html__( 'Status', 'planit-event-tickets' ) . '</th><th>' . esc_html__( 'Reason', 'planit-event-tickets' ) . '</th><th>' . esc_html__( 'Tickets', 'planit-event-tickets' ) . '</th></tr></thead><tbody>';
			foreach ( $refunds as $refund ) {
				$ids  = array_filter( array_map( 'absint', explode( ',', (string) $refund['ticket_ids'] ) ) );
				$what = ! empty( $ids ) ? '#' . implode( ', #', $ids ) : ( (int) $refund['mapped'] ? __( 'None (money only)', 'planit-event-tickets' ) : __( 'Not assigned yet', 'planit-event-tickets' ) );
				echo '<tr><td>' . esc_html( $fmt( $refund['created_gmt'] ) ) . '</td><td>' . esc_html( TWTK_Money::format( (int) $refund['amount_minor'], $cur, true ) ) . '</td><td>' . esc_html( (string) $refund['source'] ) . '</td><td>' . esc_html( (string) $refund['status'] ) . '</td><td>' . esc_html( (string) $refund['reason'] ) . '</td><td>' . esc_html( $what ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}

		foreach ( $refunds as $refund ) {
			if ( (int) $refund['mapped'] || 'succeeded' !== $refund['status'] ) {
				continue;
			}
			self::render_map_form( $refund, $valid, $values, $cur );
		}

		if ( $can_refund || $can_void ) {
			self::render_refund_form( $order, $valid, $values, $left, $can_refund, $can_void );
		}
	}

	/**
	 * Form to choose the tickets a dashboard refund covers.
	 *
	 * @param array<string,mixed>            $refund Refund row.
	 * @param array<int,array<string,mixed>> $valid  Valid tickets.
	 * @param array<int,int>                 $values Ticket values.
	 * @param string                         $cur    Currency.
	 * @return void
	 */
	private static function render_map_form( array $refund, array $valid, array $values, $cur ) {
		$id = (int) $refund['id'];
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="twtk-actions-form twtk-map-refund">
			<input type="hidden" name="action" value="twtk_map_refund">
			<input type="hidden" name="refund_id" value="<?php echo esc_attr( (string) $id ); ?>">
			<input type="hidden" name="twtk_nonce" value="<?php echo esc_attr( wp_create_nonce( 'twtk_map_refund_' . $id ) ); ?>">
			<div class="notice notice-warning inline">
				<p>
					<strong>
						<?php
						if ( 'paypal' === $refund['source'] ) {
							printf(
								/* translators: %s: refunded amount */
								esc_html__( 'A refund of %s was made in PayPal. Which tickets does it cover?', 'planit-event-tickets' ),
								esc_html( TWTK_Money::format( (int) $refund['amount_minor'], $cur, true ) )
							);
						} else {
							printf(
								/* translators: %s: refunded amount */
								esc_html__( 'A refund of %s was made in the Stripe dashboard. Which tickets does it cover?', 'planit-event-tickets' ),
								esc_html( TWTK_Money::format( (int) $refund['amount_minor'], $cur, true ) )
							);
						}
						?>
					</strong>
				</p>
				<?php self::render_ticket_checkboxes( $valid, $values, $cur ); ?>
				<p><label><input type="checkbox" name="twtk_release" value="yes" checked> <?php esc_html_e( 'Give the seats back', 'planit-event-tickets' ); ?></label></p>
				<p><button type="submit" class="button button-primary" data-twtk-confirm="<?php echo esc_attr__( 'Void the selected tickets? Their QR codes will stop working.', 'planit-event-tickets' ); ?>"><?php esc_html_e( 'Void selected tickets', 'planit-event-tickets' ); ?></button></p>
			</div>
		</form>
		<?php
	}

	/**
	 * Ticket checkboxes with their price.
	 *
	 * @param array<int,array<string,mixed>> $valid  Valid tickets.
	 * @param array<int,int>                 $values Ticket values.
	 * @param string                         $cur    Currency.
	 * @return void
	 */
	private static function render_ticket_checkboxes( array $valid, array $values, $cur ) {
		if ( empty( $valid ) ) {
			echo '<p class="description">' . esc_html__( 'No valid tickets are left on this order.', 'planit-event-tickets' ) . '</p>';
			return;
		}
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Tickets', 'planit-event-tickets' ) . '</legend>';
		foreach ( $valid as $ticket ) {
			$tid   = (int) $ticket['id'];
			$price = isset( $values[ $tid ] ) ? $values[ $tid ] : 0;
			echo '<label style="display:block;margin:2px 0;"><input type="checkbox" name="twtk_tickets[]" value="' . esc_attr( (string) $tid ) . '"> ' . esc_html( $ticket['ticket_code'] . ' - ' . ( '' !== (string) $ticket['attendee_name'] ? $ticket['attendee_name'] : __( 'Unnamed', 'planit-event-tickets' ) ) . ' (' . TWTK_Money::format( $price, $cur, true ) . ')' ) . '</label>';
		}
		echo '</fieldset>';
	}

	/**
	 * The main refund / void form.
	 *
	 * @param array<string,mixed>            $order      Order row.
	 * @param array<int,array<string,mixed>> $valid      Valid tickets.
	 * @param array<int,int>                 $values     Ticket values.
	 * @param int                            $left       Refundable amount.
	 * @param bool                           $can_refund Show refund buttons.
	 * @param bool                           $can_void   Show the void button.
	 * @return void
	 */
	private static function render_refund_form( array $order, array $valid, array $values, $left, $can_refund, $can_void ) {
		$order_id = (int) $order['id'];
		$cur      = (string) $order['currency'];
		$notify   = 'yes' === TWTK_Settings::get( 'refund_email', 'yes' );
		?>
		<h3><?php esc_html_e( 'Refund or void', 'planit-event-tickets' ); ?></h3>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="twtk-actions-form twtk-refund-form">
			<input type="hidden" name="action" value="twtk_refund_order">
			<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $order_id ); ?>">
			<input type="hidden" name="twtk_nonce" value="<?php echo esc_attr( wp_create_nonce( 'twtk_refund_order_' . $order_id ) ); ?>">

			<?php self::render_ticket_checkboxes( $valid, $values, $cur ); ?>

			<?php if ( $can_refund ) : ?>
				<p>
					<label for="twtk-refund-amount"><?php esc_html_e( 'Amount to refund (optional)', 'planit-event-tickets' ); ?></label><br>
					<input type="text" id="twtk-refund-amount" name="twtk_amount" inputmode="decimal" class="small-text" placeholder="<?php echo esc_attr( TWTK_Money::to_decimal( $left, $cur ) ); ?>" autocomplete="off">
					<span class="description"><?php echo esc_html( strtoupper( $cur ) ); ?>. <?php esc_html_e( 'Leave empty to refund the price of the selected tickets.', 'planit-event-tickets' ); ?></span>
				</p>
				<p>
					<label for="twtk-refund-reason"><?php esc_html_e( 'Reason', 'planit-event-tickets' ); ?></label><br>
					<select id="twtk-refund-reason" name="twtk_reason">
						<?php foreach ( TWTK_Refunds::reasons() as $code => $label ) : ?>
							<option value="<?php echo esc_attr( $code ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</p>
			<?php endif; ?>
			<p>
				<label for="twtk-refund-note"><?php esc_html_e( 'Note (kept on the timeline)', 'planit-event-tickets' ); ?></label><br>
				<input type="text" id="twtk-refund-note" name="twtk_refund_note" class="regular-text" maxlength="150">
			</p>
			<p><label><input type="checkbox" name="twtk_release" value="yes" checked> <?php esc_html_e( 'Give the seats back for sale', 'planit-event-tickets' ); ?></label></p>
			<?php if ( $can_refund ) : ?>
				<p><label><input type="checkbox" name="twtk_notify" value="yes" <?php checked( $notify ); ?>> <?php esc_html_e( 'Email the buyer', 'planit-event-tickets' ); ?></label></p>
			<?php endif; ?>
			<p>
				<?php if ( $can_refund ) : ?>
					<button type="submit" name="twtk_do" value="refund" class="button button-primary" data-twtk-confirm="<?php echo esc_attr__( 'Send this refund to Stripe? This cannot be undone.', 'planit-event-tickets' ); ?>"><?php esc_html_e( 'Refund', 'planit-event-tickets' ); ?></button>
					<button type="submit" name="twtk_do" value="refund_all" class="button" data-twtk-confirm="<?php echo esc_attr__( 'Refund everything that is left and void every ticket on this order?', 'planit-event-tickets' ); ?>">
						<?php
						printf(
							/* translators: %s: amount */
							esc_html__( 'Refund everything left (%s)', 'planit-event-tickets' ),
							esc_html( TWTK_Money::format( $left, $cur, true ) )
						);
						?>
					</button>
				<?php endif; ?>
				<?php if ( $can_void ) : ?>
					<button type="submit" name="twtk_do" value="void" class="button" data-twtk-confirm="<?php echo esc_attr__( 'Void the selected tickets without refunding any money?', 'planit-event-tickets' ); ?>"><?php esc_html_e( 'Void selected tickets (no refund)', 'planit-event-tickets' ); ?></button>
				<?php endif; ?>
			</p>
		</form>
		<?php
	}
}
