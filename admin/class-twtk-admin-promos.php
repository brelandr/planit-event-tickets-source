<?php
/**
 * Promo codes admin: list, create, edit, delete.
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manage discount codes.
 */
class TWTK_Admin_Promos {

	const SLUG = 'twtk-promos';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_twtk_save_promo', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_twtk_delete_promo', array( __CLASS__, 'handle_delete' ) );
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
		wp_localize_script( 'twtk-admin', 'twtkAdmin', array( 'presets' => new stdClass() ) );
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
	 * Save a code.
	 *
	 * @return void
	 */
	public static function handle_save() {
		if ( ! isset( $_POST['twtk_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['twtk_nonce'] ) ), 'twtk_save_promo' ) ) {
			TWTK_Admin::deny( __( 'Security check failed.', 'planit-event-tickets' ) );
		}
		TWTK_Admin::require_cap();

		$id    = isset( $_POST['promo_id'] ) ? absint( wp_unslash( $_POST['promo_id'] ) ) : 0;
		$raw   = isset( $_POST['promo'] ) && is_array( $_POST['promo'] ) ? map_deep( wp_unslash( $_POST['promo'] ), 'sanitize_text_field' ) : array();
		$clean = TWTK_Promo::sanitize( $raw, $id );
		if ( ! empty( $clean['errors'] ) ) {
			TWTK_Admin::redirect(
				self::SLUG,
				'promo_error',
				array(
					'edit'        => $id,
					'twtk_detail' => implode( ' ', $clean['errors'] ),
				),
				'error'
			);
		}
		$result = TWTK_Promo::save( $clean['data'], $id );
		if ( is_wp_error( $result ) ) {
			TWTK_Admin::redirect(
				self::SLUG,
				'promo_error',
				array(
					'edit'        => $id,
					'twtk_detail' => $result->get_error_message(),
				),
				'error'
			);
		}
		TWTK_Admin::redirect( self::SLUG, 'promo_saved' );
	}

	/**
	 * Delete a code.
	 *
	 * @return void
	 */
	public static function handle_delete() {
		$id = isset( $_POST['promo_id'] ) ? absint( wp_unslash( $_POST['promo_id'] ) ) : 0;
		if ( ! isset( $_POST['twtk_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['twtk_nonce'] ) ), 'twtk_delete_promo_' . $id ) ) {
			TWTK_Admin::deny( __( 'Security check failed.', 'planit-event-tickets' ) );
		}
		TWTK_Admin::require_cap();
		TWTK_Promo::delete( $id );
		TWTK_Admin::redirect( self::SLUG, 'promo_deleted' );
	}

	/**
	 * Render list or editor.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! TWTK_Caps::can_manage() ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'planit-event-tickets' ), '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap twtk-admin">';
		$editing = isset( $_GET['edit'] ) ? absint( wp_unslash( $_GET['edit'] ) ) : -1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation.
		if ( $editing >= 0 ) {
			self::render_form( $editing );
		} else {
			self::render_list();
		}
		echo '</div>';
	}

	/**
	 * Date for a datetime-local input.
	 *
	 * @param mixed $gmt GMT MySQL datetime.
	 * @return string
	 */
	private static function local_value( $gmt ) {
		$ts = TWTK_DB::to_ts( $gmt );
		return $ts ? wp_date( 'Y-m-d\TH:i', $ts, wp_timezone() ) : '';
	}

	/**
	 * List.
	 *
	 * @return void
	 */
	private static function render_list() {
		$promos = TWTK_Promo::all();
		?>
		<h1 class="wp-heading-inline"><?php esc_html_e( 'Promo codes', 'planit-event-tickets' ); ?></h1>
		<a href="<?php echo esc_url( self::url( array( 'edit' => 0 ) ) ); ?>" class="page-title-action"><?php esc_html_e( 'Add new', 'planit-event-tickets' ); ?></a>
		<hr class="wp-header-end">
		<table class="widefat striped">
			<thead><tr>
				<th><?php esc_html_e( 'Code', 'planit-event-tickets' ); ?></th>
				<th><?php esc_html_e( 'Discount', 'planit-event-tickets' ); ?></th>
				<th><?php esc_html_e( 'Event', 'planit-event-tickets' ); ?></th>
				<th><?php esc_html_e( 'Used', 'planit-event-tickets' ); ?></th>
				<th><?php esc_html_e( 'Valid', 'planit-event-tickets' ); ?></th>
				<th><?php esc_html_e( 'Status', 'planit-event-tickets' ); ?></th>
				<th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'planit-event-tickets' ); ?></span></th>
			</tr></thead>
			<tbody>
			<?php if ( empty( $promos ) ) : ?>
				<tr><td colspan="7"><?php esc_html_e( 'No promo codes yet.', 'planit-event-tickets' ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( $promos as $promo ) : ?>
				<?php
				$from = self::local_value( $promo['valid_from_gmt'] );
				$to   = self::local_value( $promo['valid_to_gmt'] );
				?>
				<tr>
					<td><a href="<?php echo esc_url( self::url( array( 'edit' => (int) $promo['id'] ) ) ); ?>"><strong><?php echo esc_html( (string) $promo['code'] ); ?></strong></a></td>
					<td><?php echo esc_html( TWTK_Promo::describe( $promo ) ); ?></td>
					<td><?php echo (int) $promo['event_id'] > 0 ? esc_html( get_the_title( (int) $promo['event_id'] ) ) : esc_html__( 'All events', 'planit-event-tickets' ); ?></td>
					<td>
						<?php
						echo esc_html( (string) (int) $promo['used_count'] );
						echo (int) $promo['max_uses'] > 0 ? esc_html( ' / ' . (int) $promo['max_uses'] ) : '';
						?>
					</td>
					<td><?php echo esc_html( '' === $from && '' === $to ? __( 'Always', 'planit-event-tickets' ) : trim( str_replace( 'T', ' ', $from ) . ' - ' . str_replace( 'T', ' ', $to ), ' -' ) ); ?></td>
					<td><?php echo 'active' === $promo['status'] ? esc_html__( 'Active', 'planit-event-tickets' ) : esc_html__( 'Disabled', 'planit-event-tickets' ); ?></td>
					<td><a href="<?php echo esc_url( self::url( array( 'edit' => (int) $promo['id'] ) ) ); ?>"><?php esc_html_e( 'Edit', 'planit-event-tickets' ); ?></a></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Editor.
	 *
	 * @param int $id Promo ID (0 = new).
	 * @return void
	 */
	private static function render_form( $id ) {
		$promo = $id > 0 ? TWTK_Promo::get( $id ) : null;
		if ( $id > 0 && ! $promo ) {
			echo '<p>' . esc_html__( 'That promo code was not found.', 'planit-event-tickets' ) . '</p>';
			return;
		}
		$currency = $promo && 'fixed' === $promo['discount_type'] ? (string) $promo['currency'] : TWTK_Gateway_Stripe::currency();
		$v        = array(
			'code'          => $promo ? (string) $promo['code'] : '',
			'event_id'      => $promo ? (int) $promo['event_id'] : 0,
			'discount_type' => $promo ? (string) $promo['discount_type'] : 'percent',
			'amount'        => $promo ? ( 'fixed' === $promo['discount_type'] ? TWTK_Money::to_decimal( (int) $promo['amount'], $currency ) : TWTK_Adjustments::bps_to_percent( (int) $promo['amount'] ) ) : '',
			'max_uses'      => $promo ? (int) $promo['max_uses'] : 0,
			'min_subtotal'  => $promo && (int) $promo['min_subtotal_minor'] > 0 ? TWTK_Money::to_decimal( (int) $promo['min_subtotal_minor'], $currency ) : '',
			'valid_from'    => $promo ? self::local_value( $promo['valid_from_gmt'] ) : '',
			'valid_to'      => $promo ? self::local_value( $promo['valid_to_gmt'] ) : '',
			'type_ids'      => $promo ? (string) $promo['type_ids'] : '',
			'status'        => $promo ? (string) $promo['status'] : 'active',
		);
		$events   = get_posts(
			array(
				'post_type'      => 'twec_event',
				'post_status'    => array( 'publish', 'draft', 'future', 'private' ),
				'posts_per_page' => 200,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'no_found_rows'  => true,
			)
		);
		?>
		<h1><?php echo $promo ? esc_html__( 'Edit promo code', 'planit-event-tickets' ) : esc_html__( 'Add promo code', 'planit-event-tickets' ); ?></h1>
		<p><a href="<?php echo esc_url( self::url() ); ?>">&larr; <?php esc_html_e( 'Back to promo codes', 'planit-event-tickets' ); ?></a></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="twtk_save_promo">
			<input type="hidden" name="twtk_nonce" value="<?php echo esc_attr( wp_create_nonce( 'twtk_save_promo' ) ); ?>">
			<input type="hidden" name="promo_id" value="<?php echo esc_attr( (string) $id ); ?>">
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="twtk-promo-code"><?php esc_html_e( 'Code', 'planit-event-tickets' ); ?></label></th>
					<td>
						<input type="text" id="twtk-promo-code" name="promo[code]" value="<?php echo esc_attr( $v['code'] ); ?>" class="regular-text" maxlength="40" required>
						<p class="description"><?php esc_html_e( 'Letters, numbers, dash and underscore. Buyers can type it in any case.', 'planit-event-tickets' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="twtk-promo-type"><?php esc_html_e( 'Discount', 'planit-event-tickets' ); ?></label></th>
					<td>
						<select id="twtk-promo-type" name="promo[discount_type]">
							<option value="percent" <?php selected( $v['discount_type'], 'percent' ); ?>><?php esc_html_e( 'Percentage off', 'planit-event-tickets' ); ?></option>
							<option value="fixed" <?php selected( $v['discount_type'], 'fixed' ); ?>><?php esc_html_e( 'Fixed amount off', 'planit-event-tickets' ); ?></option>
						</select>
						<input type="text" name="promo[amount]" value="<?php echo esc_attr( $v['amount'] ); ?>" class="small-text" required aria-label="<?php esc_attr_e( 'Discount amount', 'planit-event-tickets' ); ?>">
						<p class="description">
							<?php
							printf(
								/* translators: %s: currency code */
								esc_html__( 'For a percentage enter 10 for 10%%. For a fixed amount enter it in %s, for example 5.00.', 'planit-event-tickets' ),
								esc_html( strtoupper( $currency ) )
							);
							?>
						</p>
						<input type="hidden" name="promo[currency]" value="<?php echo esc_attr( $currency ); ?>">
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="twtk-promo-event"><?php esc_html_e( 'Event', 'planit-event-tickets' ); ?></label></th>
					<td>
						<select id="twtk-promo-event" name="promo[event_id]">
							<option value="0"><?php esc_html_e( 'All events', 'planit-event-tickets' ); ?></option>
							<?php foreach ( $events as $event ) : ?>
								<option value="<?php echo esc_attr( (string) (int) $event->ID ); ?>" <?php selected( $v['event_id'], (int) $event->ID ); ?>><?php echo esc_html( get_the_title( $event ) ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="twtk-promo-types"><?php esc_html_e( 'Only these ticket types', 'planit-event-tickets' ); ?></label></th>
					<td>
						<input type="text" id="twtk-promo-types" name="promo[type_ids]" value="<?php echo esc_attr( $v['type_ids'] ); ?>" class="regular-text">
						<p class="description"><?php esc_html_e( 'Optional. Ticket type IDs separated by commas (shown on the Ticket Types screen). Empty means every ticket. Add-ons are never discounted.', 'planit-event-tickets' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="twtk-promo-max"><?php esc_html_e( 'Maximum uses', 'planit-event-tickets' ); ?></label></th>
					<td>
						<input type="number" id="twtk-promo-max" name="promo[max_uses]" value="<?php echo esc_attr( (string) $v['max_uses'] ); ?>" min="0" class="small-text">
						<p class="description"><?php esc_html_e( '0 means unlimited. A use is given back if checkout is abandoned.', 'planit-event-tickets' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="twtk-promo-min"><?php esc_html_e( 'Minimum order', 'planit-event-tickets' ); ?></label></th>
					<td><input type="text" id="twtk-promo-min" name="promo[min_subtotal]" value="<?php echo esc_attr( $v['min_subtotal'] ); ?>" class="small-text"></td>
				</tr>
				<tr>
					<th scope="row"><label for="twtk-promo-from"><?php esc_html_e( 'Valid from', 'planit-event-tickets' ); ?></label></th>
					<td><input type="datetime-local" id="twtk-promo-from" name="promo[valid_from]" value="<?php echo esc_attr( $v['valid_from'] ); ?>"></td>
				</tr>
				<tr>
					<th scope="row"><label for="twtk-promo-to"><?php esc_html_e( 'Valid until', 'planit-event-tickets' ); ?></label></th>
					<td><input type="datetime-local" id="twtk-promo-to" name="promo[valid_to]" value="<?php echo esc_attr( $v['valid_to'] ); ?>"></td>
				</tr>
				<tr>
					<th scope="row"><label for="twtk-promo-status"><?php esc_html_e( 'Status', 'planit-event-tickets' ); ?></label></th>
					<td>
						<select id="twtk-promo-status" name="promo[status]">
							<option value="active" <?php selected( $v['status'], 'active' ); ?>><?php esc_html_e( 'Active', 'planit-event-tickets' ); ?></option>
							<option value="disabled" <?php selected( $v['status'], 'disabled' ); ?>><?php esc_html_e( 'Disabled', 'planit-event-tickets' ); ?></option>
						</select>
					</td>
				</tr>
			</table>
			<?php submit_button( $promo ? __( 'Save promo code', 'planit-event-tickets' ) : __( 'Add promo code', 'planit-event-tickets' ) ); ?>
		</form>
		<?php if ( $promo ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="twtk_delete_promo">
				<input type="hidden" name="promo_id" value="<?php echo esc_attr( (string) $id ); ?>">
				<input type="hidden" name="twtk_nonce" value="<?php echo esc_attr( wp_create_nonce( 'twtk_delete_promo_' . $id ) ); ?>">
				<button type="submit" class="button button-link-delete" data-twtk-confirm="<?php echo esc_attr__( 'Delete this promo code? Orders that used it keep the code text.', 'planit-event-tickets' ); ?>"><?php esc_html_e( 'Delete this code', 'planit-event-tickets' ); ?></button>
			</form>
		<?php endif; ?>
		<?php
	}
}
