<?php
/**
 * Attendees screen: everyone holding a ticket for an event, with filters and manual check-in.
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One event at a time. The list never shows unpaid (pending) tickets unless asked.
 */
class TWTK_Admin_Attendees {

	const SLUG = 'twtk-attendees';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_twtk_manual_checkin', array( __CLASS__, 'handle_manual_checkin' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Reason-prompt script on this screen only.
	 *
	 * @param string $hook Hook suffix.
	 * @return void
	 */
	public static function enqueue( $hook ) {
		if ( false === strpos( (string) $hook, self::SLUG ) ) {
			return;
		}
		wp_enqueue_script( 'twtk-admin', TWTK_PLUGIN_URL . 'assets/js/twtk-admin.js', array(), TWTK_VERSION, true );
	}

	/**
	 * Screen URL.
	 *
	 * @param array<string,mixed> $args Extra args.
	 * @return string
	 */
	public static function url( array $args = array() ) {
		return add_query_arg(
			array_merge(
				array(
					'post_type' => 'twec_event',
					'page'      => self::SLUG,
				),
				$args
			),
			admin_url( 'edit.php' )
		);
	}

	/**
	 * Manual check-in from a row link. Records the reason in the log.
	 *
	 * @return void
	 */
	public static function handle_manual_checkin() {
		$ticket_id = isset( $_GET['ticket'] ) ? absint( wp_unslash( $_GET['ticket'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Builds the nonce action only; verified on the next line.
		TWTK_Admin::authorize_get( '_wpnonce', 'twtk_manual_checkin_' . $ticket_id );

		$ticket = TWTK_Tickets::get( $ticket_id );
		if ( ! $ticket ) {
			wp_die( esc_html__( 'Ticket not found.', 'planit-event-tickets' ) );
		}
		$reason = isset( $_GET['reason'] ) ? sanitize_text_field( wp_unslash( $_GET['reason'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified by authorize_get() above.
		if ( '' === $reason ) {
			$reason = __( 'Manual check-in from the attendees list', 'planit-event-tickets' );
		}
		$result = TWTK_Checkin::check_in( (string) $ticket['ticket_code'], (int) $ticket['event_id'], get_current_user_id(), 'manual', $reason );
		TWTK_Admin::redirect(
			self::SLUG,
			'checkin_done',
			array(
				'event'       => (int) $ticket['event_id'],
				'twtk_detail' => (string) $result['message'],
			),
			$result['ok'] ? 'success' : 'error'
		);
	}

	/**
	 * Render.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! TWTK_Caps::can_manage() ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'planit-event-tickets' ), '', array( 'response' => 403 ) );
		}
		if ( ! class_exists( 'WP_List_Table' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		}
		$events   = TWTK_Admin_Checkin::events();
		$event_id = isset( $_GET['event'] ) ? absint( wp_unslash( $_GET['event'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
		if ( ! isset( $events[ $event_id ] ) ) {
			$event_id = 0;
		}
		?>
		<div class="wrap twtk-admin">
			<h1><?php esc_html_e( 'Attendees', 'planit-event-tickets' ); ?></h1>
			<form method="get" class="twtk-ci-pick">
				<input type="hidden" name="post_type" value="twec_event">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
				<label for="twtk-att-event"><?php esc_html_e( 'Event', 'planit-event-tickets' ); ?></label>
				<select id="twtk-att-event" name="event">
					<option value="0"><?php esc_html_e( 'Choose an event…', 'planit-event-tickets' ); ?></option>
					<?php foreach ( $events as $id => $title ) : ?>
						<option value="<?php echo esc_attr( (string) $id ); ?>"<?php selected( $event_id, $id ); ?>><?php echo esc_html( $title ); ?></option>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="button"><?php esc_html_e( 'Open', 'planit-event-tickets' ); ?></button>
			</form>
			<?php
			if ( $event_id < 1 ) {
				echo '<p>' . esc_html__( 'Choose an event to see who is coming.', 'planit-event-tickets' ) . '</p></div>';
				return;
			}
			$table = new TWTK_Admin_Attendees_Table( $event_id );
			$table->prepare_items();
			$counts = TWTK_Checkin::counts( $event_id );
			?>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: valid tickets, 2: people admitted by them, 3: tickets checked in */
						__( '%1$s valid tickets admitting %2$s people. %3$s tickets checked in.', 'planit-event-tickets' ),
						number_format_i18n( $counts['tickets'] ),
						number_format_i18n( $counts['people'] ),
						number_format_i18n( $counts['checked_in'] )
					)
				);
				?>
				<a href="
				<?php
				echo esc_url(
					add_query_arg(
						array(
							'post_type' => 'twec_event',
							'page'      => TWTK_Admin_Checkin::SLUG,
							'event'     => $event_id,
						),
						admin_url( 'edit.php' )
					)
				);
				?>
							"><?php esc_html_e( 'Open the check-in screen', 'planit-event-tickets' ); ?></a>
				| <a href="<?php echo esc_url( TWTK_Admin_Reports::export_url( 'attendees', $event_id ) ); ?>"><?php esc_html_e( 'Download attendees (CSV)', 'planit-event-tickets' ); ?></a>
				| <a href="<?php echo esc_url( TWTK_Admin_Reports::roster_url( $event_id ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Printable roster', 'planit-event-tickets' ); ?></a>
			</p>
			<form method="get">
				<input type="hidden" name="post_type" value="twec_event">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
				<input type="hidden" name="event" value="<?php echo esc_attr( (string) $event_id ); ?>">
				<?php
				$table->filters_form();
				$table->search_box( __( 'Search attendees', 'planit-event-tickets' ), 'twtk-attendee' );
				$table->display();
				?>
			</form>
		</div>
		<?php
	}
}
