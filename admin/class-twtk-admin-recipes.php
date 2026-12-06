<?php
/**
 * Event templates screen: start a ticketed event from a template, or copy an event with its tickets (R-101, R-102).
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin side of the recipe builder: nonce first, capability second, then the builder.
 */
class TWTK_Admin_Recipes {

	const SLUG = 'twtk-templates';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_twtk_apply_template', array( __CLASS__, 'handle_template' ) );
		add_action( 'admin_post_twtk_duplicate_event', array( __CLASS__, 'handle_duplicate' ) );
		add_filter( 'post_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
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
	 * "Duplicate with tickets" on the event list. It opens the screen below, where the dates are chosen.
	 *
	 * @param string[] $actions Row actions.
	 * @param WP_Post  $post    Post.
	 * @return string[]
	 */
	public static function row_actions( $actions, $post ) {
		if ( $post && 'twec_event' === $post->post_type && TWTK_Caps::can_manage() && TWTK_Ticket_Types::event_has_types( (int) $post->ID ) ) {
			$actions['twtk_duplicate'] = '<a href="' . esc_url( self::url( array( 'copy' => (int) $post->ID ) ) . '#twtk-duplicate' ) . '">' . esc_html__( 'Duplicate with tickets', 'planit-event-tickets' ) . '</a>';
		}
		return $actions;
	}

	/**
	 * Create an event from a template.
	 *
	 * @return void
	 */
	public static function handle_template() {
		if ( ! isset( $_POST['twtk_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['twtk_nonce'] ) ), 'twtk_apply_template' ) ) {
			TWTK_Admin::deny( __( 'Security check failed.', 'planit-event-tickets' ) );
		}
		TWTK_Admin::require_cap();

		$slug    = isset( $_POST['twtk_template'] ) ? sanitize_key( wp_unslash( $_POST['twtk_template'] ) ) : '';
		$all_day = isset( $_POST['twtk_all_day'] ) && '1' === sanitize_key( wp_unslash( $_POST['twtk_all_day'] ) );
		$start   = isset( $_POST['twtk_start'] ) ? sanitize_text_field( wp_unslash( $_POST['twtk_start'] ) ) : '';
		$end     = isset( $_POST['twtk_end'] ) ? sanitize_text_field( wp_unslash( $_POST['twtk_end'] ) ) : '';
		if ( '' === $end ) {
			$end = $start;
		}
		if ( $all_day ) {
			$start = substr( $start, 0, 10 );
			$end   = substr( $end, 0, 10 );
		}
		$event = array(
			'title' => isset( $_POST['twtk_title'] ) ? sanitize_text_field( wp_unslash( $_POST['twtk_title'] ) ) : '',
			'start' => $start,
			'end'   => $end,
			'key'   => 'tpl-' . strtolower( wp_generate_password( 10, false ) ),
		);
		$venue = isset( $_POST['twtk_venue'] ) ? sanitize_text_field( wp_unslash( $_POST['twtk_venue'] ) ) : '';
		if ( '' !== $venue ) {
			$event['venue'] = array(
				'name'    => $venue,
				'address' => isset( $_POST['twtk_venue_address'] ) ? sanitize_text_field( wp_unslash( $_POST['twtk_venue_address'] ) ) : '',
			);
		}
		if ( isset( $_POST['twtk_capacity'] ) && '' !== trim( sanitize_text_field( wp_unslash( $_POST['twtk_capacity'] ) ) ) ) {
			$event['capacity'] = absint( wp_unslash( $_POST['twtk_capacity'] ) );
		}

		$recipe = TWTK_Builder::build_from_template( $slug, $event );
		if ( is_wp_error( $recipe ) ) {
			TWTK_Admin::redirect( self::SLUG, 'recipe_failed', array( 'twtk_detail' => $recipe->get_error_message() ), 'error' );
		}
		self::finish( TWTK_Builder::apply( $recipe, array( 'allow_publish' => false ) ), 'recipe_applied' );
	}

	/**
	 * Copy an event with its tickets.
	 *
	 * @return void
	 */
	public static function handle_duplicate() {
		if ( ! isset( $_POST['twtk_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['twtk_nonce'] ) ), 'twtk_duplicate_event' ) ) {
			TWTK_Admin::deny( __( 'Security check failed.', 'planit-event-tickets' ) );
		}
		TWTK_Admin::require_cap();

		$event_id = isset( $_POST['twtk_event'] ) ? absint( wp_unslash( $_POST['twtk_event'] ) ) : 0;
		$amount   = isset( $_POST['twtk_shift_amount'] ) ? (int) sanitize_text_field( wp_unslash( $_POST['twtk_shift_amount'] ) ) : 1;
		$unit     = isset( $_POST['twtk_shift_unit'] ) ? sanitize_key( wp_unslash( $_POST['twtk_shift_unit'] ) ) : 'years';
		if ( ! in_array( $unit, array( 'days', 'weeks', 'months', 'years' ), true ) ) {
			$unit = 'years';
		}
		$amount = max( -999, min( 999, $amount ) );
		$title  = isset( $_POST['twtk_title'] ) ? sanitize_text_field( wp_unslash( $_POST['twtk_title'] ) ) : '';

		self::finish(
			TWTK_Builder::duplicate(
				$event_id,
				array(
					'shift' => ( $amount < 0 ? '' : '+' ) . $amount . ' ' . $unit,
					'title' => $title,
				)
			),
			'duplicated'
		);
	}

	/**
	 * Redirect to the new event, or back with the reasons.
	 *
	 * @param array<string,mixed>|WP_Error $result Builder result.
	 * @param string                       $code   Success notice code.
	 * @return void
	 */
	private static function finish( $result, $code ) {
		if ( is_wp_error( $result ) ) {
			$data   = $result->get_error_data();
			$detail = $result->get_error_message();
			if ( is_array( $data ) && ! empty( $data['errors'] ) ) {
				$detail .= ' ' . implode( ' ', array_slice( $data['errors'], 0, 3 ) );
			}
			TWTK_Admin::redirect( self::SLUG, 'recipe_failed', array( 'twtk_detail' => substr( $detail, 0, 400 ) ), 'error' );
		}
		$args = array(
			'post'        => (int) $result['event_id'],
			'action'      => 'edit',
			'twtk_notice' => $code,
			'twtk_type'   => 'success',
		);
		if ( ! empty( $result['warnings'] ) ) {
			$args['twtk_detail'] = substr( implode( ' ', $result['warnings'] ), 0, 400 );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'post.php' ) ) );
		exit;
	}

	/**
	 * Screen.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! TWTK_Caps::can_manage() ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'planit-event-tickets' ), '', array( 'response' => 403 ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only preselection of the event to copy.
		$copy      = isset( $_GET['copy'] ) ? absint( wp_unslash( $_GET['copy'] ) ) : 0;
		$templates = TWTK_Builder::templates();
		$events    = TWTK_Events::pick_list( 200 );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Event Templates', 'planit-event-tickets' ); ?></h1>

			<h2><?php esc_html_e( 'Start a ticketed event', 'planit-event-tickets' ); ?></h2>
			<p><?php esc_html_e( 'Pick a template, give the event a name and dates, and the tickets, questions and waiver are set up for you. The event is saved as a draft so you can check everything first. Prices are examples: change them under Ticket Types.', 'planit-event-tickets' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="twtk_apply_template">
				<?php wp_nonce_field( 'twtk_apply_template', 'twtk_nonce' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="twtk-template"><?php esc_html_e( 'Template', 'planit-event-tickets' ); ?></label></th>
						<td>
							<select id="twtk-template" name="twtk_template">
								<?php foreach ( $templates as $slug => $template ) : ?>
									<option value="<?php echo esc_attr( (string) $slug ); ?>"><?php echo esc_html( $template['label'] . ' - ' . $template['description'] ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="twtk-title"><?php esc_html_e( 'Event name', 'planit-event-tickets' ); ?></label></th>
						<td><input type="text" class="regular-text" id="twtk-title" name="twtk_title" required maxlength="200"></td>
					</tr>
					<tr>
						<th scope="row"><label for="twtk-start"><?php esc_html_e( 'Starts', 'planit-event-tickets' ); ?></label></th>
						<td><input type="datetime-local" id="twtk-start" name="twtk_start" required></td>
					</tr>
					<tr>
						<th scope="row"><label for="twtk-end"><?php esc_html_e( 'Ends', 'planit-event-tickets' ); ?></label></th>
						<td>
							<input type="datetime-local" id="twtk-end" name="twtk_end">
							<label><input type="checkbox" name="twtk_all_day" value="1"> <?php esc_html_e( 'All-day event', 'planit-event-tickets' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="twtk-venue"><?php esc_html_e( 'Venue', 'planit-event-tickets' ); ?></label></th>
						<td>
							<input type="text" class="regular-text" id="twtk-venue" name="twtk_venue" maxlength="190">
							<input type="text" class="regular-text" name="twtk_venue_address" maxlength="190" placeholder="<?php esc_attr_e( 'Address (optional)', 'planit-event-tickets' ); ?>" aria-label="<?php esc_attr_e( 'Venue address', 'planit-event-tickets' ); ?>">
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="twtk-capacity"><?php esc_html_e( 'Overall ticket limit', 'planit-event-tickets' ); ?></label></th>
						<td><input type="number" min="0" step="1" class="small-text" id="twtk-capacity" name="twtk_capacity"> <?php esc_html_e( 'Leave blank for no overall limit.', 'planit-event-tickets' ); ?></td>
					</tr>
				</table>
				<?php submit_button( __( 'Create draft event', 'planit-event-tickets' ) ); ?>
			</form>

			<hr>
			<h2 id="twtk-duplicate"><?php esc_html_e( 'Duplicate an event with its tickets', 'planit-event-tickets' ); ?></h2>
			<p><?php esc_html_e( 'Copies the ticket types, add-ons, questions and waivers into a new draft and moves the event and sale dates. Sales, orders and tickets are not copied.', 'planit-event-tickets' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="twtk_duplicate_event">
				<?php wp_nonce_field( 'twtk_duplicate_event', 'twtk_nonce' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="twtk-copy-event"><?php esc_html_e( 'Event to copy', 'planit-event-tickets' ); ?></label></th>
						<td>
							<select id="twtk-copy-event" name="twtk_event" required>
								<?php foreach ( $events as $id => $title ) : ?>
									<option value="<?php echo esc_attr( (string) $id ); ?>" <?php selected( $copy, (int) $id ); ?>><?php echo esc_html( $title ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="twtk-copy-title"><?php esc_html_e( 'Title for the copy', 'planit-event-tickets' ); ?></label></th>
						<td><input type="text" class="regular-text" id="twtk-copy-title" name="twtk_title" maxlength="200" placeholder="<?php esc_attr_e( 'Leave blank to add "(copy)"', 'planit-event-tickets' ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="twtk-shift-amount"><?php esc_html_e( 'Move dates by', 'planit-event-tickets' ); ?></label></th>
						<td>
							<input type="number" class="small-text" id="twtk-shift-amount" name="twtk_shift_amount" value="1" step="1" min="-999" max="999">
							<select name="twtk_shift_unit" aria-label="<?php esc_attr_e( 'Unit', 'planit-event-tickets' ); ?>">
								<option value="days"><?php esc_html_e( 'days', 'planit-event-tickets' ); ?></option>
								<option value="weeks"><?php esc_html_e( 'weeks', 'planit-event-tickets' ); ?></option>
								<option value="months"><?php esc_html_e( 'months', 'planit-event-tickets' ); ?></option>
								<option value="years" selected><?php esc_html_e( 'years', 'planit-event-tickets' ); ?></option>
							</select>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Create draft copy', 'planit-event-tickets' ), 'secondary' ); ?>
			</form>
		</div>
		<?php
	}
}
