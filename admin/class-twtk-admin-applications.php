<?php
/**
 * Applications admin: review, approve (holds the spaces and emails a pay link) or decline.
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Review screen for vendor and sponsor applications.
 */
class TWTK_Admin_Applications {

	const SLUG = 'twtk-applications';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_twtk_decide_application', array( __CLASS__, 'handle_decide' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Confirm prompts, on this screen only.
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
	private static function url( array $args = array() ) {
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
	 * Labels by status.
	 *
	 * @return array<string,string>
	 */
	public static function status_labels() {
		return array(
			'pending'  => __( 'Waiting for review', 'planit-event-tickets' ),
			'approved' => __( 'Approved, waiting for payment', 'planit-event-tickets' ),
			'declined' => __( 'Declined', 'planit-event-tickets' ),
			'expired'  => __( 'Approval expired', 'planit-event-tickets' ),
			'ordered'  => __( 'Paying now', 'planit-event-tickets' ),
			'paid'     => __( 'Paid', 'planit-event-tickets' ),
			'lapsed'   => __( 'Payment not completed', 'planit-event-tickets' ),
		);
	}

	/**
	 * Approve or decline.
	 *
	 * @return void
	 */
	public static function handle_decide() {
		$id = isset( $_POST['application_id'] ) ? absint( wp_unslash( $_POST['application_id'] ) ) : 0;
		if ( ! isset( $_POST['twtk_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['twtk_nonce'] ) ), 'twtk_decide_application_' . $id ) ) {
			TWTK_Admin::deny( __( 'Security check failed.', 'planit-event-tickets' ) );
		}
		TWTK_Admin::require_cap();

		$decision = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '';
		$note     = isset( $_POST['admin_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['admin_note'] ) ) : '';
		if ( 'approve' === $decision ) {
			$result = TWTK_Applications::approve( $id, $note, get_current_user_id() );
		} elseif ( 'decline' === $decision ) {
			$result = TWTK_Applications::decline( $id, $note, get_current_user_id() );
		} else {
			$result = new WP_Error( 'twtk_app', __( 'Choose approve or decline.', 'planit-event-tickets' ) );
		}
		if ( is_wp_error( $result ) ) {
			TWTK_Admin::redirect(
				self::SLUG,
				'app_error',
				array(
					'view'        => $id,
					'twtk_detail' => $result->get_error_message(),
				),
				'error'
			);
		}
		TWTK_Admin::redirect( self::SLUG, 'approve' === $decision ? 'app_approved' : 'app_declined', array( 'view' => $id ) );
	}

	/**
	 * Render list or one application.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! TWTK_Caps::can_manage() ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'planit-event-tickets' ), '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap twtk-admin">';
		$view = isset( $_GET['view'] ) ? absint( wp_unslash( $_GET['view'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation.
		if ( $view > 0 ) {
			self::render_one( $view );
		} else {
			self::render_list();
		}
		echo '</div>';
	}

	/**
	 * Format a GMT datetime for display.
	 *
	 * @param mixed $gmt GMT MySQL datetime.
	 * @return string
	 */
	private static function fmt( $gmt ) {
		$ts = TWTK_DB::to_ts( $gmt );
		return $ts ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) : '';
	}

	/**
	 * List.
	 *
	 * @return void
	 */
	private static function render_list() {
		$labels = self::status_labels();
		$filter = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
		$apps   = TWTK_Applications::query( $filter );
		?>
		<h1 class="wp-heading-inline"><?php esc_html_e( 'Applications', 'planit-event-tickets' ); ?></h1>
		<hr class="wp-header-end">
		<p class="description"><?php esc_html_e( 'Applications for ticket types that need approval. Approving holds the spaces and emails the applicant a private payment link.', 'planit-event-tickets' ); ?></p>
		<ul class="subsubsub">
			<li><a href="<?php echo esc_url( self::url() ); ?>" <?php echo '' === $filter ? 'class="current"' : ''; ?>><?php esc_html_e( 'All', 'planit-event-tickets' ); ?></a> |</li>
			<?php foreach ( $labels as $status => $label ) : ?>
				<li><a href="<?php echo esc_url( self::url( array( 'status' => $status ) ) ); ?>" <?php echo $filter === $status ? 'class="current"' : ''; ?>><?php echo esc_html( $label ); ?></a><?php echo 'lapsed' === $status ? '' : ' |'; ?></li>
			<?php endforeach; ?>
		</ul>
		<table class="widefat striped">
			<thead><tr>
				<th><?php esc_html_e( 'Received', 'planit-event-tickets' ); ?></th>
				<th><?php esc_html_e( 'Applicant', 'planit-event-tickets' ); ?></th>
				<th><?php esc_html_e( 'Event', 'planit-event-tickets' ); ?></th>
				<th><?php esc_html_e( 'Wants', 'planit-event-tickets' ); ?></th>
				<th><?php esc_html_e( 'Status', 'planit-event-tickets' ); ?></th>
				<th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'planit-event-tickets' ); ?></span></th>
			</tr></thead>
			<tbody>
			<?php if ( empty( $apps ) ) : ?>
				<tr><td colspan="6"><?php esc_html_e( 'No applications.', 'planit-event-tickets' ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( $apps as $app ) : ?>
				<?php $type = TWTK_Ticket_Types::get( (int) $app['ticket_type_id'] ); ?>
				<tr>
					<td><?php echo esc_html( self::fmt( $app['created_gmt'] ) ); ?></td>
					<td>
						<a href="<?php echo esc_url( self::url( array( 'view' => (int) $app['id'] ) ) ); ?>"><strong><?php echo esc_html( (string) $app['buyer_name'] ); ?></strong></a>
						<?php echo '' !== (string) $app['organization'] ? '<br>' . esc_html( (string) $app['organization'] ) : ''; ?>
					</td>
					<td><?php echo esc_html( get_the_title( (int) $app['event_id'] ) ); ?></td>
					<td><?php echo esc_html( (int) $app['qty'] . ' x ' . ( $type ? $type['name'] : '' ) ); ?></td>
					<td><?php echo esc_html( isset( $labels[ $app['status'] ] ) ? $labels[ $app['status'] ] : (string) $app['status'] ); ?></td>
					<td><a href="<?php echo esc_url( self::url( array( 'view' => (int) $app['id'] ) ) ); ?>"><?php esc_html_e( 'Review', 'planit-event-tickets' ); ?></a></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * One application with the decision form.
	 *
	 * @param int $id Application ID.
	 * @return void
	 */
	private static function render_one( $id ) {
		$app = TWTK_Applications::get( $id );
		if ( ! $app ) {
			echo '<p>' . esc_html__( 'That application was not found.', 'planit-event-tickets' ) . '</p>';
			return;
		}
		$labels = self::status_labels();
		$type   = TWTK_Ticket_Types::get( (int) $app['ticket_type_id'] );
		$can_ok = in_array( $app['status'], array( 'pending', 'declined', 'expired', 'lapsed' ), true );
		$can_no = in_array( $app['status'], array( 'pending', 'approved' ), true );
		?>
		<h1>
			<?php
			/* translators: %d: application number */
			echo esc_html( sprintf( __( 'Application #%d', 'planit-event-tickets' ), $id ) );
			?>
		</h1>
		<p><a href="<?php echo esc_url( self::url() ); ?>">&larr; <?php esc_html_e( 'Back to applications', 'planit-event-tickets' ); ?></a></p>
		<table class="widefat striped twtk-detail">
			<tbody>
				<tr><th><?php esc_html_e( 'Status', 'planit-event-tickets' ); ?></th><td><?php echo esc_html( isset( $labels[ $app['status'] ] ) ? $labels[ $app['status'] ] : (string) $app['status'] ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Event', 'planit-event-tickets' ); ?></th><td><?php echo esc_html( get_the_title( (int) $app['event_id'] ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Wants', 'planit-event-tickets' ); ?></th><td><?php echo esc_html( (int) $app['qty'] . ' x ' . ( $type ? $type['name'] : '' ) ); ?><?php echo $type ? esc_html( ' (' . TWTK_Money::format( TWTK_Ticket_Types::checkout_price( $type ), (string) $type['currency'], true ) . ' each)' ) : ''; ?></td></tr>
				<tr><th><?php esc_html_e( 'Applicant', 'planit-event-tickets' ); ?></th><td><?php echo esc_html( (string) $app['buyer_name'] ); ?> (<a href="<?php echo esc_url( 'mailto:' . $app['buyer_email'] ); ?>"><?php echo esc_html( (string) $app['buyer_email'] ); ?></a>) <?php echo esc_html( (string) $app['buyer_phone'] ); ?></td></tr>
				<?php if ( '' !== (string) $app['organization'] ) : ?>
					<tr><th><?php esc_html_e( 'Organisation', 'planit-event-tickets' ); ?></th><td><?php echo esc_html( (string) $app['organization'] ); ?></td></tr>
				<?php endif; ?>
				<tr><th><?php esc_html_e( 'Message', 'planit-event-tickets' ); ?></th><td><?php echo nl2br( esc_html( (string) $app['message'] ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Received', 'planit-event-tickets' ); ?></th><td><?php echo esc_html( self::fmt( $app['created_gmt'] ) ); ?></td></tr>
				<?php if ( 'approved' === $app['status'] ) : ?>
					<tr><th><?php esc_html_e( 'Spaces held until', 'planit-event-tickets' ); ?></th><td><?php echo esc_html( self::fmt( $app['expires_gmt'] ) ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Payment link', 'planit-event-tickets' ); ?></th><td><code><?php echo esc_html( TWTK_Applications::pay_url( $app ) ); ?></code></td></tr>
				<?php endif; ?>
				<?php if ( (int) $app['order_id'] > 0 ) : ?>
					<tr><th><?php esc_html_e( 'Order', 'planit-event-tickets' ); ?></th><td><a href="<?php echo esc_url( admin_url( 'edit.php?post_type=twec_event&page=twtk-orders&view=' . (int) $app['order_id'] ) ); ?>">#<?php echo esc_html( (string) (int) $app['order_id'] ); ?></a></td></tr>
				<?php endif; ?>
				<?php if ( '' !== (string) $app['admin_note'] ) : ?>
					<tr><th><?php esc_html_e( 'Your note', 'planit-event-tickets' ); ?></th><td><?php echo nl2br( esc_html( (string) $app['admin_note'] ) ); ?></td></tr>
				<?php endif; ?>
			</tbody>
		</table>

		<?php if ( $can_ok || $can_no ) : ?>
			<h2><?php esc_html_e( 'Decision', 'planit-event-tickets' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="twtk_decide_application">
				<input type="hidden" name="application_id" value="<?php echo esc_attr( (string) $id ); ?>">
				<input type="hidden" name="twtk_nonce" value="<?php echo esc_attr( wp_create_nonce( 'twtk_decide_application_' . $id ) ); ?>">
				<p>
					<label for="twtk-app-note"><?php esc_html_e( 'Note to the applicant (optional, included in the email)', 'planit-event-tickets' ); ?></label><br>
					<textarea id="twtk-app-note" name="admin_note" rows="3" class="large-text"></textarea>
				</p>
				<p>
					<?php if ( $can_ok ) : ?>
						<button type="submit" name="decision" value="approve" class="button button-primary" data-twtk-confirm="<?php echo esc_attr__( 'Approve this application? The spaces are held and the applicant is emailed a payment link.', 'planit-event-tickets' ); ?>"><?php esc_html_e( 'Approve and email payment link', 'planit-event-tickets' ); ?></button>
					<?php endif; ?>
					<?php if ( $can_no ) : ?>
						<button type="submit" name="decision" value="decline" class="button" data-twtk-confirm="<?php echo esc_attr__( 'Decline this application and email the applicant?', 'planit-event-tickets' ); ?>"><?php esc_html_e( 'Decline', 'planit-event-tickets' ); ?></button>
					<?php endif; ?>
				</p>
			</form>
		<?php endif; ?>
		<?php
	}
}
