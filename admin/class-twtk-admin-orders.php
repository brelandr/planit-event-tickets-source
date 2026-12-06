<?php
/**
 * Orders admin: list, detail, actions.
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Orders list and detail. Refund forms live in TWTK_Admin_Refunds.
 */
class TWTK_Admin_Orders {

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'maybe_bulk' ) );
		add_action( 'admin_post_twtk_order_action', array( __CLASS__, 'handle_action' ) );
	}

	/**
	 * Screen URL.
	 *
	 * @param array<string,mixed> $args Extra args.
	 * @return string
	 */
	private static function url( array $args = array() ) {
		return add_query_arg(
			array_merge(
				array(
					'post_type' => 'twec_event',
					'page'      => 'twtk-orders',
				),
				$args
			),
			admin_url( 'edit.php' )
		);
	}

	/**
	 * Bulk actions from the list table.
	 *
	 * @return void
	 */
	public static function maybe_bulk() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Gate only; the nonce is verified below before anything happens.
		if ( ! isset( $_REQUEST['page'] ) || 'twtk-orders' !== sanitize_key( wp_unslash( $_REQUEST['page'] ) ) ) {
			return;
		}
		$action = '';
		foreach ( array( 'action', 'action2' ) as $field ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Gate only; verified below.
			if ( isset( $_REQUEST[ $field ] ) && '-1' !== $_REQUEST[ $field ] && '' !== $_REQUEST[ $field ] ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Gate only; verified below.
				$action = sanitize_key( wp_unslash( $_REQUEST[ $field ] ) );
			}
		}
		if ( ! in_array( $action, array( 'resend', 'release_holds' ), true ) ) {
			return;
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'bulk-orders' ) ) {
			TWTK_Admin::deny( __( 'Security check failed.', 'planit-event-tickets' ) );
		}
		TWTK_Admin::require_cap();

		$ids = isset( $_GET['order_ids'] ) && is_array( $_GET['order_ids'] ) ? array_map( 'absint', wp_unslash( $_GET['order_ids'] ) ) : array();
		$ok  = 0;
		foreach ( array_slice( array_filter( $ids ), 0, 100 ) as $id ) {
			if ( 'resend' === $action ) {
				$ok += TWTK_Email::resend( $id ) ? 1 : 0;
			} else {
				$order = TWTK_Orders::get( $id );
				if ( $order && 'pending' === $order['status'] ) {
					$ok += TWTK_Checkout::cancel_pending( $order ) ? 1 : 0;
				}
			}
		}
		TWTK_Admin::redirect(
			'twtk-orders',
			'bulk_done',
			array( 'twtk_detail' => sprintf( /* translators: %d: number of orders processed */ _n( '%d order processed.', '%d orders processed.', $ok, 'planit-event-tickets' ), $ok ) )
		);
	}

	/**
	 * Single-order actions: resend, add note, release hold.
	 *
	 * @return void
	 */
	public static function handle_action() {
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only builds the nonce action name; verified on the next line.
		if ( ! isset( $_POST['twtk_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['twtk_nonce'] ) ), 'twtk_order_action_' . $order_id ) ) {
			TWTK_Admin::deny( __( 'Security check failed.', 'planit-event-tickets' ) );
		}
		TWTK_Admin::require_cap();

		$order = TWTK_Orders::get( $order_id );
		if ( ! $order ) {
			wp_die( esc_html__( 'Order not found.', 'planit-event-tickets' ) );
		}
		$do = isset( $_POST['twtk_do'] ) ? sanitize_key( wp_unslash( $_POST['twtk_do'] ) ) : '';

		if ( 'resend' === $do ) {
			$ok = TWTK_Email::resend( $order_id );
			TWTK_Admin::redirect( 'twtk-orders', $ok ? 'resent' : 'resend_failed', array( 'view' => $order_id ), $ok ? 'success' : 'error' );
		}
		if ( 'note' === $do ) {
			$note = isset( $_POST['twtk_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['twtk_note'] ) ) : '';
			if ( '' !== $note ) {
				TWTK_Orders::add_event( $order_id, 'note', $note, get_current_user_id() );
			}
			TWTK_Admin::redirect( 'twtk-orders', 'note_added', array( 'view' => $order_id ) );
		}
		if ( 'release' === $do ) {
			$released = TWTK_Checkout::cancel_pending( $order );
			TWTK_Admin::redirect( 'twtk-orders', $released ? 'hold_released' : 'hold_kept', array( 'view' => $order_id ), $released ? 'success' : 'error' );
		}
		TWTK_Admin::redirect( 'twtk-orders', 'bulk_done', array( 'view' => $order_id ) );
	}

	/**
	 * Render the list or detail screen.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! TWTK_Caps::can_manage() ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'planit-event-tickets' ), '', array( 'response' => 403 ) );
		}
		$view = isset( $_GET['view'] ) ? absint( wp_unslash( $_GET['view'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation.
		echo '<div class="wrap twtk-admin">';
		if ( $view > 0 ) {
			self::render_detail( $view );
		} else {
			self::render_list();
		}
		echo '</div>';
	}

	/**
	 * Orders list.
	 *
	 * @return void
	 */
	private static function render_list() {
		if ( ! class_exists( 'WP_List_Table' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		}
		$table = new TWTK_Admin_Orders_Table();
		$table->prepare_items();
		?>
		<h1 class="wp-heading-inline"><?php esc_html_e( 'Ticket Orders', 'planit-event-tickets' ); ?></h1>
		<hr class="wp-header-end">
		<?php $table->views(); ?>
		<form method="get">
			<input type="hidden" name="post_type" value="twec_event">
			<input type="hidden" name="page" value="twtk-orders">
			<?php
			$table->search_box( __( 'Search orders', 'planit-event-tickets' ), 'twtk-order' );
			$table->display();
			?>
		</form>
		<?php
	}

	/**
	 * Order detail.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	private static function render_detail( $order_id ) {
		$order = TWTK_Orders::get( $order_id );
		if ( ! $order ) {
			echo '<h1>' . esc_html__( 'Order not found', 'planit-event-tickets' ) . '</h1>';
			echo '<p><a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Back to orders', 'planit-event-tickets' ) . '</a></p>';
			return;
		}
		$items   = TWTK_Orders::get_items( $order_id );
		$tickets = TWTK_Tickets::get_by_order( $order_id );
		$events  = TWTK_Orders::get_events( $order_id );
		$labels  = TWTK_Admin_Orders_Table::statuses();
		$cur     = (string) $order['currency'];
		$nonce   = wp_create_nonce( 'twtk_order_action_' . $order_id );
		$fmt     = static function ( $gmt ) {
			$ts = TWTK_DB::to_ts( $gmt );
			return $ts ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) : '';
		};
		?>
		<h1>
			<?php
			/* translators: %d: order number */
			echo esc_html( sprintf( __( 'Order #%d', 'planit-event-tickets' ), $order_id ) );
			?>
		</h1>
		<p><a href="<?php echo esc_url( self::url() ); ?>">&larr; <?php esc_html_e( 'Back to orders', 'planit-event-tickets' ); ?></a></p>

		<table class="widefat striped twtk-detail">
			<tbody>
				<tr><th><?php esc_html_e( 'Status', 'planit-event-tickets' ); ?></th><td><?php echo esc_html( isset( $labels[ $order['status'] ] ) ? $labels[ $order['status'] ] : $order['status'] ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Event', 'planit-event-tickets' ); ?></th><td><a href="<?php echo esc_url( (string) get_edit_post_link( (int) $order['event_id'] ) ); ?>"><?php echo esc_html( get_the_title( (int) $order['event_id'] ) ); ?></a></td></tr>
				<tr><th><?php esc_html_e( 'Buyer', 'planit-event-tickets' ); ?></th><td><?php echo esc_html( $order['buyer_name'] ); ?> &lt;<?php echo esc_html( $order['buyer_email'] ); ?>&gt; <?php echo esc_html( $order['buyer_phone'] ); ?></td></tr>
				<?php foreach ( TWTK_Adjustments::breakdown( $order ) as $adj ) : ?>
					<tr><th><?php echo esc_html( $adj['label'] ); ?></th><td><?php echo esc_html( TWTK_Money::format( (int) $adj['minor'], $cur ) ); ?><?php echo '' !== $adj['note'] ? ' (' . esc_html( $adj['note'] ) . ')' : ''; ?></td></tr>
				<?php endforeach; ?>
				<tr><th><?php esc_html_e( 'Total', 'planit-event-tickets' ); ?></th><td><?php echo esc_html( TWTK_Money::format( (int) $order['total_minor'], $cur, true ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Created', 'planit-event-tickets' ); ?></th><td><?php echo esc_html( $fmt( $order['created_gmt'] ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Paid', 'planit-event-tickets' ); ?></th><td><?php echo esc_html( $fmt( $order['paid_at_gmt'] ) ); ?></td></tr>
				<?php if ( '' !== (string) $order['gateway_session_id'] ) : ?>
					<tr><th>
						<?php
						if ( 'paypal' === $order['gateway'] ) {
							esc_html_e( 'PayPal order', 'planit-event-tickets' );
						} elseif ( 'square' === $order['gateway'] ) {
							esc_html_e( 'Square link and order', 'planit-event-tickets' );
						} else {
							esc_html_e( 'Stripe session', 'planit-event-tickets' );
						}
						?>
					</th><td><code><?php echo esc_html( $order['gateway_session_id'] ); ?></code></td></tr>
				<?php endif; ?>
				<?php if ( '' !== (string) $order['gateway_payment_id'] ) : ?>
					<tr><th>
						<?php
						if ( 'paypal' === $order['gateway'] ) {
							esc_html_e( 'PayPal capture', 'planit-event-tickets' );
						} elseif ( 'square' === $order['gateway'] ) {
							esc_html_e( 'Square payment', 'planit-event-tickets' );
						} else {
							esc_html_e( 'Stripe payment', 'planit-event-tickets' );
						}
						?>
					</th><td><code><?php echo esc_html( $order['gateway_payment_id'] ); ?></code></td></tr>
				<?php endif; ?>
				<tr><th><?php esc_html_e( 'Buyer link', 'planit-event-tickets' ); ?></th><td><a href="<?php echo esc_url( TWTK_Orders::order_url( $order ) ); ?>"><?php esc_html_e( 'Open ticket page', 'planit-event-tickets' ); ?></a></td></tr>
			</tbody>
		</table>

		<h2><?php esc_html_e( 'Items', 'planit-event-tickets' ); ?></h2>
		<table class="widefat striped">
			<thead><tr><th><?php esc_html_e( 'Item', 'planit-event-tickets' ); ?></th><th><?php esc_html_e( 'Qty', 'planit-event-tickets' ); ?></th><th><?php esc_html_e( 'Unit', 'planit-event-tickets' ); ?></th><th><?php esc_html_e( 'Line total', 'planit-event-tickets' ); ?></th></tr></thead>
			<tbody>
			<?php foreach ( $items as $item ) : ?>
				<tr>
					<td><?php echo esc_html( $item['name_snapshot'] ); ?></td>
					<td><?php echo esc_html( (string) (int) $item['qty'] ); ?></td>
					<td><?php echo esc_html( TWTK_Money::format( (int) $item['unit_price_minor'], $cur, true ) ); ?></td>
					<td><?php echo esc_html( TWTK_Money::format( (int) $item['line_total_minor'], $cur, true ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>

		<h2><?php esc_html_e( 'Tickets', 'planit-event-tickets' ); ?></h2>
		<table class="widefat striped">
			<thead><tr><th><?php esc_html_e( 'Code', 'planit-event-tickets' ); ?></th><th><?php esc_html_e( 'Attendee', 'planit-event-tickets' ); ?></th><th><?php esc_html_e( 'Status', 'planit-event-tickets' ); ?></th><th><?php esc_html_e( 'Check-ins', 'planit-event-tickets' ); ?></th></tr></thead>
			<tbody>
			<?php if ( empty( $tickets ) ) : ?>
				<tr><td colspan="4"><?php esc_html_e( 'No tickets.', 'planit-event-tickets' ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( $tickets as $ticket ) : ?>
				<tr>
					<td><code><?php echo esc_html( $ticket['ticket_code'] ); ?></code></td>
					<td><?php echo esc_html( $ticket['attendee_name'] ); ?> <span class="description"><?php echo esc_html( $ticket['attendee_email'] ); ?></span></td>
					<td><?php echo esc_html( ucfirst( (string) $ticket['status'] ) ); ?></td>
					<td><?php echo esc_html( (int) $ticket['checkins_used'] . ' / ' . (int) $ticket['checkins_allowed'] ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>

		<?php self::render_answers( $order, $tickets, $fmt ); ?>

		<?php TWTK_Admin_Refunds::render_panel( $order, $tickets, $fmt ); ?>

		<h2><?php esc_html_e( 'Actions', 'planit-event-tickets' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="twtk-actions-form">
			<input type="hidden" name="action" value="twtk_order_action">
			<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $order_id ); ?>">
			<input type="hidden" name="twtk_nonce" value="<?php echo esc_attr( $nonce ); ?>">
			<?php if ( in_array( $order['status'], array( 'paid', 'partially_refunded' ), true ) ) : ?>
				<button type="submit" name="twtk_do" value="resend" class="button"><?php esc_html_e( 'Resend tickets email', 'planit-event-tickets' ); ?></button>
			<?php endif; ?>
			<?php if ( 'pending' === $order['status'] ) : ?>
				<button type="submit" name="twtk_do" value="release" class="button"><?php esc_html_e( 'Release hold', 'planit-event-tickets' ); ?></button>
			<?php endif; ?>
			<p>
				<label for="twtk-note" class="screen-reader-text"><?php esc_html_e( 'Add a note', 'planit-event-tickets' ); ?></label>
				<textarea id="twtk-note" name="twtk_note" rows="2" class="large-text" placeholder="<?php esc_attr_e( 'Add a private note...', 'planit-event-tickets' ); ?>"></textarea>
			</p>
			<button type="submit" name="twtk_do" value="note" class="button"><?php esc_html_e( 'Add note', 'planit-event-tickets' ); ?></button>
		</form>

		<h2><?php esc_html_e( 'Timeline', 'planit-event-tickets' ); ?></h2>
		<table class="widefat striped">
			<tbody>
			<?php if ( empty( $events ) ) : ?>
				<tr><td><?php esc_html_e( 'Nothing yet.', 'planit-event-tickets' ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( $events as $event ) : ?>
				<?php $user = (int) $event['user_id'] > 0 ? get_userdata( (int) $event['user_id'] ) : false; ?>
				<tr>
					<td class="twtk-when"><?php echo esc_html( $fmt( $event['created_gmt'] ) ); ?></td>
					<td><code><?php echo esc_html( $event['type'] ); ?></code></td>
					<td><?php echo esc_html( $event['message'] ); ?><?php echo $user ? ' <span class="description">(' . esc_html( $user->display_name ) . ')</span>' : ''; ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Attendee answers, order answers and waiver acceptances (all read-only).
	 *
	 * @param array<string,mixed>            $order   Order row.
	 * @param array<int,array<string,mixed>> $tickets Tickets.
	 * @param callable                       $fmt     Date formatter.
	 * @return void
	 */
	private static function render_answers( array $order, array $tickets, callable $fmt ) {
		$types   = array();
		$printed = false;
		foreach ( $tickets as $ticket ) {
			$answers = json_decode( (string) $ticket['answers_json'], true );
			if ( ! is_array( $answers ) || empty( $answers ) ) {
				continue;
			}
			$tid = (int) $ticket['ticket_type_id'];
			if ( ! isset( $types[ $tid ] ) ) {
				$types[ $tid ] = TWTK_Ticket_Types::get( $tid );
			}
			$set_id = $types[ $tid ] ? (int) $types[ $tid ]['question_set_id'] : 0;
			if ( ! $printed ) {
				echo '<h2>' . esc_html__( 'Attendee answers', 'planit-event-tickets' ) . '</h2>';
				$printed = true;
			}
			echo '<table class="widefat striped twtk-answers"><thead><tr><th colspan="2">' . esc_html( $ticket['attendee_name'] . ' (' . $ticket['ticket_code'] . ')' ) . '</th></tr></thead><tbody>';
			foreach ( TWTK_Questions::describe_answers( $set_id, $answers ) as $label => $value ) {
				echo '<tr><th>' . esc_html( (string) $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}

		$order_answers = json_decode( (string) $order['answers_json'], true );
		if ( is_array( $order_answers ) && ! empty( $order_answers['sets'] ) && is_array( $order_answers['sets'] ) ) {
			echo '<h2>' . esc_html__( 'Order answers', 'planit-event-tickets' ) . '</h2>';
			foreach ( $order_answers['sets'] as $set_id => $entry ) {
				// Stored as { v: question set version, a: answers }.
				$answers = is_array( $entry ) && isset( $entry['a'] ) ? $entry['a'] : $entry;
				if ( ! is_array( $answers ) || empty( $answers ) ) {
					continue;
				}
				echo '<table class="widefat striped twtk-answers"><tbody>';
				foreach ( TWTK_Questions::describe_answers( (int) $set_id, $answers ) as $label => $value ) {
					echo '<tr><th>' . esc_html( (string) $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
				}
				echo '</tbody></table>';
			}
		}

		$records = TWTK_Waivers::for_order( (int) $order['id'] );
		if ( ! empty( $records ) ) {
			echo '<h2>' . esc_html__( 'Waivers accepted', 'planit-event-tickets' ) . '</h2>';
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Waiver', 'planit-event-tickets' ) . '</th><th>' . esc_html__( 'Ticket', 'planit-event-tickets' ) . '</th><th>' . esc_html__( 'Signed name', 'planit-event-tickets' ) . '</th><th>' . esc_html__( 'Accepted', 'planit-event-tickets' ) . '</th></tr></thead><tbody>';
			foreach ( $records as $rec ) {
				echo '<tr><td>' . esc_html( (string) $rec['waiver_title'] ) . '</td><td>' . ( (int) $rec['ticket_id'] > 0 ? esc_html( '#' . (int) $rec['ticket_id'] ) : esc_html__( 'Whole order', 'planit-event-tickets' ) ) . '</td><td>' . esc_html( (string) $rec['typed_name'] ) . '</td><td>' . esc_html( $fmt( $rec['accepted_gmt'] ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
	}
}
