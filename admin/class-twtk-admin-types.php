<?php
/**
 * Ticket types admin screen.
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pick an event, list its ticket types, add / edit / delete.
 */
class TWTK_Admin_Types {

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_twtk_save_type', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_twtk_delete_type', array( __CLASS__, 'handle_delete' ) );
	}

	/**
	 * URL of this screen.
	 *
	 * @param array<string,mixed> $args Extra args.
	 * @return string
	 */
	private static function url( array $args = array() ) {
		return add_query_arg(
			array_merge(
				array(
					'post_type' => 'twec_event',
					'page'      => 'twtk-types',
				),
				$args
			),
			admin_url( 'edit.php' )
		);
	}

	/**
	 * Save (create or update) a ticket type.
	 *
	 * @return void
	 */
	public static function handle_save() {
		if ( ! isset( $_POST['twtk_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['twtk_nonce'] ) ), 'twtk_save_type' ) ) {
			TWTK_Admin::deny( __( 'Security check failed.', 'planit-event-tickets' ) );
		}
		TWTK_Admin::require_cap();

		$event_id = isset( $_POST['event_id'] ) ? absint( wp_unslash( $_POST['event_id'] ) ) : 0;
		$type_id  = isset( $_POST['type_id'] ) ? absint( wp_unslash( $_POST['type_id'] ) ) : 0;
		if ( $event_id <= 0 || 'twec_event' !== get_post_type( $event_id ) ) {
			wp_die( esc_html__( 'Choose an event first.', 'planit-event-tickets' ) );
		}
		$raw = isset( $_POST['type'] ) && is_array( $_POST['type'] ) ? map_deep( wp_unslash( $_POST['type'] ), 'wp_kses_post' ) : array();

		$existing = $type_id > 0 ? TWTK_Ticket_Types::get( $type_id ) : null;
		if ( $type_id > 0 && ( ! $existing || (int) $existing['event_id'] !== $event_id ) ) {
			wp_die( esc_html__( 'That ticket type does not belong to this event.', 'planit-event-tickets' ) );
		}
		if ( ! $existing && ! TWTK_License::can_sell() ) {
			TWTK_Admin::redirect( 'twtk-types', 'unlicensed', array( 'event' => $event_id ), 'error' );
		}

		$currency = $existing ? (string) $existing['currency'] : TWTK_Gateway_Stripe::currency();
		$clean    = TWTK_Ticket_Types::sanitize( $raw, $currency );
		// Only accept a question set or waiver that exists.
		if ( ! empty( $clean['data']['question_set_id'] ) && ! TWTK_Questions::get_set( (int) $clean['data']['question_set_id'] ) ) {
			$clean['data']['question_set_id'] = 0;
		}
		if ( ! empty( $clean['data']['waiver_id'] ) && ! TWTK_Waivers::get( (int) $clean['data']['waiver_id'] ) ) {
			$clean['data']['waiver_id'] = 0;
		}
		if ( ! empty( $clean['errors'] ) ) {
			TWTK_Admin::redirect(
				'twtk-types',
				'type_error',
				array(
					'event'       => $event_id,
					'type'        => $type_id,
					'twtk_detail' => implode( ' ', $clean['errors'] ),
				),
				'error'
			);
		}

		if ( $existing ) {
			$result = TWTK_Ticket_Types::update( $type_id, $clean['data'] );
			if ( is_wp_error( $result ) ) {
				$code = 'twtk_capacity_floor' === $result->get_error_code() ? 'floor' : 'type_error';
				TWTK_Admin::redirect( 'twtk-types', $code, array( 'event' => $event_id ), 'error' );
			}
		} else {
			$created = TWTK_Ticket_Types::create( $event_id, $clean['data'] );
			if ( is_wp_error( $created ) ) {
				TWTK_Admin::redirect( 'twtk-types', 'type_error', array( 'event' => $event_id ), 'error' );
			}
		}
		TWTK_Admin::redirect( 'twtk-types', 'type_saved', array( 'event' => $event_id ) );
	}

	/**
	 * Delete (or archive) a ticket type.
	 *
	 * @return void
	 */
	public static function handle_delete() {
		$type_id = isset( $_GET['type_id'] ) ? absint( wp_unslash( $_GET['type_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Used only to build the nonce action; verified on the next line.
		TWTK_Admin::authorize_get( '_wpnonce', 'twtk_delete_type_' . $type_id );

		$type = TWTK_Ticket_Types::get( $type_id );
		if ( ! $type ) {
			wp_die( esc_html__( 'Ticket type not found.', 'planit-event-tickets' ) );
		}
		$result = TWTK_Ticket_Types::delete_or_archive( $type_id );
		TWTK_Admin::redirect( 'twtk-types', 'deleted' === $result ? 'type_deleted' : 'type_archived', array( 'event' => (int) $type['event_id'] ) );
	}

	/**
	 * Render the screen.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! TWTK_Caps::can_manage() ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'planit-event-tickets' ), '', array( 'response' => 403 ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only navigation arguments.
		$event_id = isset( $_GET['event'] ) ? absint( wp_unslash( $_GET['event'] ) ) : 0;
		$edit_id  = isset( $_GET['type'] ) ? absint( wp_unslash( $_GET['type'] ) ) : 0;
		// phpcs:enable
		?>
		<div class="wrap twtk-admin">
			<h1><?php esc_html_e( 'Ticket Types', 'planit-event-tickets' ); ?></h1>
			<?php
			self::render_picker( $event_id );
			if ( $event_id > 0 && 'twec_event' === get_post_type( $event_id ) ) {
				self::render_list( $event_id );
				self::render_form( $event_id, $edit_id );
			}
			?>
		</div>
		<?php
	}

	/**
	 * Event picker.
	 *
	 * @param int $event_id Selected event.
	 * @return void
	 */
	private static function render_picker( $event_id ) {
		$events = TWTK_Events::pick_list( 200 );
		?>
		<form method="get" action="<?php echo esc_url( admin_url( 'edit.php' ) ); ?>" class="twtk-picker">
			<input type="hidden" name="post_type" value="twec_event">
			<input type="hidden" name="page" value="twtk-types">
			<label for="twtk-event-pick"><?php esc_html_e( 'Event', 'planit-event-tickets' ); ?></label>
			<select id="twtk-event-pick" name="event">
				<option value="0"><?php esc_html_e( 'Choose an event...', 'planit-event-tickets' ); ?></option>
				<?php foreach ( $events as $id => $title ) : ?>
					<option value="<?php echo esc_attr( (string) $id ); ?>" <?php selected( $event_id, $id ); ?>><?php echo esc_html( $title ); ?></option>
				<?php endforeach; ?>
			</select>
			<button type="submit" class="button"><?php esc_html_e( 'Go', 'planit-event-tickets' ); ?></button>
		</form>
		<?php
	}

	/**
	 * List of ticket types for an event.
	 *
	 * @param int $event_id Event ID.
	 * @return void
	 */
	private static function render_list( $event_id ) {
		$types = TWTK_Ticket_Types::get_for_event( $event_id, array( 'active', 'hidden', 'archived' ) );
		?>
		<h2><?php echo esc_html( get_the_title( $event_id ) ); ?></h2>
		<table class="widefat striped twtk-types-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Name', 'planit-event-tickets' ); ?></th>
					<th><?php esc_html_e( 'Kind', 'planit-event-tickets' ); ?></th>
					<th><?php esc_html_e( 'Price now', 'planit-event-tickets' ); ?></th>
					<th><?php esc_html_e( 'Sold / held / capacity', 'planit-event-tickets' ); ?></th>
					<th><?php esc_html_e( 'Status', 'planit-event-tickets' ); ?></th>
					<th><?php esc_html_e( 'Actions', 'planit-event-tickets' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php if ( empty( $types ) ) : ?>
				<tr><td colspan="6"><?php esc_html_e( 'No ticket types yet. Add one below.', 'planit-event-tickets' ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( $types as $type ) : ?>
				<tr>
					<td><strong><?php echo esc_html( $type['name'] ); ?></strong></td>
					<td><?php echo esc_html( 'addon' === $type['kind'] ? __( 'Add-on', 'planit-event-tickets' ) : __( 'Ticket', 'planit-event-tickets' ) ); ?></td>
					<td><?php echo esc_html( TWTK_Money::format( TWTK_Ticket_Types::price_at( $type ), $type['currency'], true ) ); ?></td>
					<td>
						<?php
						echo esc_html(
							(int) $type['sold'] . ' / ' . (int) $type['reserved'] . ' / ' . ( (int) $type['capacity'] > 0 ? (int) $type['capacity'] : "\u{221E}" )
						);
						?>
					</td>
					<td><?php echo esc_html( ucfirst( (string) $type['status'] ) ); ?></td>
					<td>
						<a href="
						<?php
						echo esc_url(
							self::url(
								array(
									'event' => $event_id,
									'type'  => (int) $type['id'],
								)
							) . '#twtk-type-form'
						);
						?>
									"><?php esc_html_e( 'Edit', 'planit-event-tickets' ); ?></a>
						|
						<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=twtk_delete_type&type_id=' . (int) $type['id'] ), 'twtk_delete_type_' . (int) $type['id'] ) ); ?>" onclick="return confirm('<?php echo esc_js( __( 'Delete this ticket type? Types that already have orders are archived instead.', 'planit-event-tickets' ) ); ?>');"><?php esc_html_e( 'Delete', 'planit-event-tickets' ); ?></a>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Add / edit form.
	 *
	 * @param int $event_id Event ID.
	 * @param int $edit_id  Ticket type being edited (0 = new).
	 * @return void
	 */
	private static function render_form( $event_id, $edit_id ) {
		$type = $edit_id > 0 ? TWTK_Ticket_Types::get( $edit_id ) : null;
		if ( $type && (int) $type['event_id'] !== $event_id ) {
			$type = null;
		}
		if ( ! $type && ! TWTK_License::can_sell() ) {
			echo '<p><strong>' . esc_html__( 'New ticket types need an active licence.', 'planit-event-tickets' ) . '</strong></p>';
			return;
		}
		$tz       = wp_timezone();
		$currency = $type ? (string) $type['currency'] : TWTK_Gateway_Stripe::currency();
		$v        = array(
			'kind'             => $type ? $type['kind'] : 'ticket',
			'name'             => $type ? $type['name'] : '',
			'description'      => $type ? $type['description'] : '',
			'price'            => $type ? TWTK_Money::to_decimal( (int) $type['price_minor'], $currency ) : '0',
			'tiers'            => $type ? TWTK_Pricing::to_text( TWTK_Ticket_Types::tiers( $type ), $currency, $tz ) : '',
			'capacity'         => $type ? (int) $type['capacity'] : 0,
			'min_per_order'    => $type ? (int) $type['min_per_order'] : 1,
			'max_per_order'    => $type ? (int) $type['max_per_order'] : 10,
			'admits'           => $type ? (int) $type['admits'] : 1,
			'checkins_allowed' => $type ? (int) $type['checkins_allowed'] : 1,
			'sale_start'       => ( $type && TWTK_DB::to_ts( $type['sale_start_gmt'] ) ) ? wp_date( 'Y-m-d\TH:i', TWTK_DB::to_ts( $type['sale_start_gmt'] ), $tz ) : '',
			'sale_end'         => ( $type && TWTK_DB::to_ts( $type['sale_end_gmt'] ) ) ? wp_date( 'Y-m-d\TH:i', TWTK_DB::to_ts( $type['sale_end_gmt'] ), $tz ) : '',
			'status'           => $type ? $type['status'] : 'active',
			'sort_order'       => $type ? (int) $type['sort_order'] : 0,
			'question_set_id'  => $type ? (int) $type['question_set_id'] : 0,
			'waiver_id'        => $type ? (int) $type['waiver_id'] : 0,
			'application_mode' => $type && ! empty( $type['application_mode'] ) ? 1 : 0,
		);
		$sets     = TWTK_Questions::all_sets();
		$waivers  = TWTK_Waivers::all_current();
		?>
		<h2 id="twtk-type-form"><?php echo $type ? esc_html__( 'Edit ticket type', 'planit-event-tickets' ) : esc_html__( 'Add ticket type', 'planit-event-tickets' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="twtk_save_type">
			<input type="hidden" name="twtk_nonce" value="<?php echo esc_attr( wp_create_nonce( 'twtk_save_type' ) ); ?>">
			<input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $event_id ); ?>">
			<input type="hidden" name="type_id" value="<?php echo esc_attr( (string) ( $type ? (int) $type['id'] : 0 ) ); ?>">
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="twtk-kind"><?php esc_html_e( 'Kind', 'planit-event-tickets' ); ?></label></th>
					<td>
						<select id="twtk-kind" name="type[kind]">
							<option value="ticket" <?php selected( $v['kind'], 'ticket' ); ?>><?php esc_html_e( 'Ticket (admits people)', 'planit-event-tickets' ); ?></option>
							<option value="addon" <?php selected( $v['kind'], 'addon' ); ?>><?php esc_html_e( 'Add-on (no entry, e.g. parking or a t-shirt)', 'planit-event-tickets' ); ?></option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="twtk-name"><?php esc_html_e( 'Name', 'planit-event-tickets' ); ?></label></th>
					<td><input type="text" id="twtk-name" name="type[name]" value="<?php echo esc_attr( (string) $v['name'] ); ?>" class="regular-text" required></td>
				</tr>
				<tr>
					<th scope="row"><label for="twtk-desc"><?php esc_html_e( 'Description', 'planit-event-tickets' ); ?></label></th>
					<td><textarea id="twtk-desc" name="type[description]" rows="3" class="large-text"><?php echo esc_textarea( (string) $v['description'] ); ?></textarea></td>
				</tr>
				<tr>
					<th scope="row"><label for="twtk-price">
						<?php
						/* translators: %s: currency code */
						echo esc_html( sprintf( __( 'Price (%s)', 'planit-event-tickets' ), strtoupper( $currency ) ) );
						?>
					</label></th>
					<td>
						<input type="text" id="twtk-price" name="type[price]" value="<?php echo esc_attr( (string) $v['price'] ); ?>" class="small-text" inputmode="decimal">
						<p class="description"><?php esc_html_e( '0 makes the ticket free.', 'planit-event-tickets' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="twtk-tiers"><?php esc_html_e( 'Early-bird pricing', 'planit-event-tickets' ); ?></label></th>
					<td>
						<textarea id="twtk-tiers" name="type[price_tiers_text]" rows="3" class="large-text code" placeholder="2027-03-01 = 15.00"><?php echo esc_textarea( (string) $v['tiers'] ); ?></textarea>
						<p class="description"><?php esc_html_e( 'One line per tier: "until date = price". Until that date (site time) the tier price applies instead of the price above. A date alone means the end of that day.', 'planit-event-tickets' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="twtk-capacity"><?php esc_html_e( 'Capacity', 'planit-event-tickets' ); ?></label></th>
					<td>
						<input type="number" id="twtk-capacity" name="type[capacity]" value="<?php echo esc_attr( (string) $v['capacity'] ); ?>" min="0" class="small-text">
						<p class="description"><?php esc_html_e( '0 means unlimited. It cannot go below what is already sold or on hold.', 'planit-event-tickets' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Per order', 'planit-event-tickets' ); ?></th>
					<td>
						<label><?php esc_html_e( 'Min', 'planit-event-tickets' ); ?> <input type="number" name="type[min_per_order]" value="<?php echo esc_attr( (string) $v['min_per_order'] ); ?>" min="1" class="small-text"></label>
						<label><?php esc_html_e( 'Max', 'planit-event-tickets' ); ?> <input type="number" name="type[max_per_order]" value="<?php echo esc_attr( (string) $v['max_per_order'] ); ?>" min="1" class="small-text"></label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Entry', 'planit-event-tickets' ); ?></th>
					<td>
						<label><?php esc_html_e( 'Admits (people per ticket)', 'planit-event-tickets' ); ?> <input type="number" name="type[admits]" value="<?php echo esc_attr( (string) $v['admits'] ); ?>" min="1" class="small-text"></label>
						<label><?php esc_html_e( 'Check-ins allowed', 'planit-event-tickets' ); ?> <input type="number" name="type[checkins_allowed]" value="<?php echo esc_attr( (string) $v['checkins_allowed'] ); ?>" min="1" class="small-text"></label>
						<p class="description"><?php esc_html_e( 'Ignored for add-ons.', 'planit-event-tickets' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Sale window (site time)', 'planit-event-tickets' ); ?></th>
					<td>
						<label><?php esc_html_e( 'Starts', 'planit-event-tickets' ); ?> <input type="datetime-local" name="type[sale_start]" value="<?php echo esc_attr( (string) $v['sale_start'] ); ?>"></label>
						<label><?php esc_html_e( 'Ends', 'planit-event-tickets' ); ?> <input type="datetime-local" name="type[sale_end]" value="<?php echo esc_attr( (string) $v['sale_end'] ); ?>"></label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="twtk-status"><?php esc_html_e( 'Status', 'planit-event-tickets' ); ?></label></th>
					<td>
						<select id="twtk-status" name="type[status]">
							<option value="active" <?php selected( $v['status'], 'active' ); ?>><?php esc_html_e( 'Active (on sale)', 'planit-event-tickets' ); ?></option>
							<option value="hidden" <?php selected( $v['status'], 'hidden' ); ?>><?php esc_html_e( 'Hidden', 'planit-event-tickets' ); ?></option>
							<option value="archived" <?php selected( $v['status'], 'archived' ); ?>><?php esc_html_e( 'Archived', 'planit-event-tickets' ); ?></option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="twtk-qset"><?php esc_html_e( 'Question set', 'planit-event-tickets' ); ?></label></th>
					<td>
						<select id="twtk-qset" name="type[question_set_id]">
							<option value="0"><?php esc_html_e( 'None', 'planit-event-tickets' ); ?></option>
							<?php foreach ( $sets as $set ) : ?>
								<option value="<?php echo esc_attr( (string) (int) $set['id'] ); ?>" <?php selected( $v['question_set_id'], (int) $set['id'] ); ?>><?php echo esc_html( (string) $set['name'] ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description">
							<?php esc_html_e( 'Questions asked for each ticket of this type (and for the order, if the set has order-level questions).', 'planit-event-tickets' ); ?>
							<a href="
							<?php
							echo esc_url(
								add_query_arg(
									array(
										'post_type' => 'twec_event',
										'page'      => 'twtk-questions',
									),
									admin_url( 'edit.php' )
								)
							);
							?>
										"><?php esc_html_e( 'Manage question sets', 'planit-event-tickets' ); ?></a>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Approval', 'planit-event-tickets' ); ?></th>
					<td>
						<input type="hidden" name="type[application_mode]" value="0">
						<label><input type="checkbox" name="type[application_mode]" value="1" <?php checked( 1, (int) $v['application_mode'] ); ?>> <?php esc_html_e( 'Requires an application (approve, then pay)', 'planit-event-tickets' ); ?></label>
						<p class="description"><?php esc_html_e( 'For vendor, sponsor and similar spaces. Buyers send an application instead of paying; you approve it under Tickets > Applications, which holds the spaces and emails them a payment link. Tickets only.', 'planit-event-tickets' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="twtk-waiver"><?php esc_html_e( 'Waiver', 'planit-event-tickets' ); ?></label></th>
					<td>
						<select id="twtk-waiver" name="type[waiver_id]">
							<option value="0"><?php esc_html_e( 'Use the event default (if any)', 'planit-event-tickets' ); ?></option>
							<?php foreach ( $waivers as $waiver ) : ?>
								<option value="<?php echo esc_attr( (string) (int) $waiver['id'] ); ?>" <?php selected( $v['waiver_id'], (int) $waiver['id'] ); ?>><?php echo esc_html( (string) $waiver['title'] ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description">
							<?php esc_html_e( 'Buyers must accept this waiver to buy this ticket.', 'planit-event-tickets' ); ?>
							<a href="
							<?php
							echo esc_url(
								add_query_arg(
									array(
										'post_type' => 'twec_event',
										'page'      => 'twtk-waivers',
									),
									admin_url( 'edit.php' )
								)
							);
							?>
										"><?php esc_html_e( 'Manage waivers', 'planit-event-tickets' ); ?></a>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="twtk-sort"><?php esc_html_e( 'Sort order', 'planit-event-tickets' ); ?></label></th>
					<td><input type="number" id="twtk-sort" name="type[sort_order]" value="<?php echo esc_attr( (string) $v['sort_order'] ); ?>" class="small-text"></td>
				</tr>
			</table>
			<?php submit_button( $type ? __( 'Save ticket type', 'planit-event-tickets' ) : __( 'Add ticket type', 'planit-event-tickets' ) ); ?>
		</form>
		<?php
	}
}
