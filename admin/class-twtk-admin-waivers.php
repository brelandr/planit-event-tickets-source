<?php
/**
 * Waivers admin: list, edit (every edit becomes a new immutable version), version history.
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Accepted waivers are never rewritten: editing text creates version N+1 and past acceptances stay tied to the
 * version (and content hash) the buyer actually saw.
 */
class TWTK_Admin_Waivers {

	const SLUG = 'twtk-waivers';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_twtk_save_waiver', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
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
	 * Media picker for the optional PDF, on this screen only.
	 *
	 * @param string $hook Hook suffix.
	 * @return void
	 */
	public static function enqueue( $hook ) {
		if ( false === strpos( (string) $hook, self::SLUG ) ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_script( 'twtk-admin', TWTK_PLUGIN_URL . 'assets/js/twtk-admin.js', array(), TWTK_VERSION, true );
		wp_localize_script(
			'twtk-admin',
			'twtkAdmin',
			array(
				'presets' => new stdClass(),
				'media'   => array(
					'title'  => __( 'Choose the waiver PDF', 'planit-event-tickets' ),
					'button' => __( 'Use this file', 'planit-event-tickets' ),
				),
			)
		);
	}

	/**
	 * Save a waiver (a new version when editing).
	 *
	 * @return void
	 */
	public static function handle_save() {
		if ( ! isset( $_POST['twtk_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['twtk_nonce'] ) ), 'twtk_save_waiver' ) ) {
			TWTK_Admin::deny( __( 'Security check failed.', 'planit-event-tickets' ) );
		}
		TWTK_Admin::require_cap();

		$family_id = isset( $_POST['family_id'] ) ? absint( wp_unslash( $_POST['family_id'] ) ) : 0;
		$attach_id = isset( $_POST['waiver_attachment_id'] ) ? absint( wp_unslash( $_POST['waiver_attachment_id'] ) ) : 0;
		if ( $attach_id > 0 && 'application/pdf' !== get_post_mime_type( $attach_id ) ) {
			$attach_id = 0;
		}
		$data = array(
			'title'          => isset( $_POST['waiver_title'] ) ? sanitize_text_field( wp_unslash( $_POST['waiver_title'] ) ) : '',
			'body_html'      => isset( $_POST['waiver_body'] ) ? wp_kses( wp_unslash( $_POST['waiver_body'] ), TWTK_Waivers::allowed_html() ) : '',
			'checkbox_label' => isset( $_POST['waiver_label'] ) ? sanitize_text_field( wp_unslash( $_POST['waiver_label'] ) ) : '',
			'attachment_id'  => $attach_id,
			'per_ticket'     => isset( $_POST['waiver_per_ticket'] ),
			'require_name'   => isset( $_POST['waiver_require_name'] ),
		);

		$result = TWTK_Waivers::save( $data, $family_id );
		if ( is_wp_error( $result ) ) {
			TWTK_Admin::redirect(
				self::SLUG,
				'waiver_error',
				array(
					'edit'        => $family_id,
					'twtk_detail' => $result->get_error_message(),
				),
				'error'
			);
		}
		TWTK_Admin::redirect( self::SLUG, 'waiver_saved' );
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
	 * List.
	 *
	 * @return void
	 */
	private static function render_list() {
		$waivers = TWTK_Waivers::all_current();
		?>
		<h1 class="wp-heading-inline"><?php esc_html_e( 'Waivers', 'planit-event-tickets' ); ?></h1>
		<a href="<?php echo esc_url( self::url( array( 'edit' => 0 ) ) ); ?>" class="page-title-action"><?php esc_html_e( 'Add new', 'planit-event-tickets' ); ?></a>
		<hr class="wp-header-end">
		<p class="description"><?php esc_html_e( 'This plugin records who accepted which version of a waiver, when, and from where. It does not provide legal advice: have your own lawyer review your waiver text.', 'planit-event-tickets' ); ?></p>
		<table class="widefat striped">
			<thead><tr>
				<th><?php esc_html_e( 'Title', 'planit-event-tickets' ); ?></th>
				<th><?php esc_html_e( 'Version', 'planit-event-tickets' ); ?></th>
				<th><?php esc_html_e( 'Asked', 'planit-event-tickets' ); ?></th>
				<th><?php esc_html_e( 'Acceptances', 'planit-event-tickets' ); ?></th>
				<th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'planit-event-tickets' ); ?></span></th>
			</tr></thead>
			<tbody>
			<?php if ( empty( $waivers ) ) : ?>
				<tr><td colspan="5"><?php esc_html_e( 'No waivers yet.', 'planit-event-tickets' ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( $waivers as $waiver ) : ?>
				<?php $family = (int) $waiver['family_id'] > 0 ? (int) $waiver['family_id'] : (int) $waiver['id']; ?>
				<tr>
					<td><a href="<?php echo esc_url( self::url( array( 'edit' => $family ) ) ); ?>"><strong><?php echo esc_html( (string) $waiver['title'] ); ?></strong></a></td>
					<td><?php echo esc_html( (string) (int) $waiver['version'] ); ?></td>
					<td><?php echo ! empty( $waiver['per_ticket'] ) ? esc_html__( 'Once per ticket', 'planit-event-tickets' ) : esc_html__( 'Once per order', 'planit-event-tickets' ); ?></td>
					<td><?php echo esc_html( (string) TWTK_Waivers::acceptance_count( $family ) ); ?></td>
					<td><a href="<?php echo esc_url( self::url( array( 'edit' => $family ) ) ); ?>"><?php esc_html_e( 'Edit', 'planit-event-tickets' ); ?></a></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Editor with version history.
	 *
	 * @param int $family_id Family (0 = new).
	 * @return void
	 */
	private static function render_form( $family_id ) {
		$current = $family_id > 0 ? TWTK_Waivers::current( $family_id ) : null;
		$vals    = array(
			'title'         => $current ? (string) $current['title'] : '',
			'body'          => $current ? (string) $current['body_html'] : '',
			'label'         => $current ? (string) $current['checkbox_label'] : '',
			'attachment_id' => $current ? (int) $current['attachment_id'] : 0,
			'per_ticket'    => $current ? ! empty( $current['per_ticket'] ) : false,
			'require_name'  => $current ? ! empty( $current['require_name'] ) : false,
		);
		$file    = $vals['attachment_id'] > 0 ? (string) get_the_title( $vals['attachment_id'] ) : '';
		$fmt     = static function ( $gmt ) {
			$ts = TWTK_DB::to_ts( $gmt );
			return $ts ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) : '';
		};
		?>
		<h1><?php echo $current ? esc_html__( 'Edit waiver', 'planit-event-tickets' ) : esc_html__( 'Add waiver', 'planit-event-tickets' ); ?></h1>
		<p><a href="<?php echo esc_url( self::url() ); ?>">&larr; <?php esc_html_e( 'Back to waivers', 'planit-event-tickets' ); ?></a></p>
		<?php if ( $current && TWTK_Waivers::acceptance_count( $family_id ) > 0 ) : ?>
			<div class="notice notice-info inline"><p><?php esc_html_e( 'People have already accepted this waiver. Saving changes creates a new version. Past acceptances stay linked to the version they saw.', 'planit-event-tickets' ); ?></p></div>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="twtk_save_waiver">
			<input type="hidden" name="twtk_nonce" value="<?php echo esc_attr( wp_create_nonce( 'twtk_save_waiver' ) ); ?>">
			<input type="hidden" name="family_id" value="<?php echo esc_attr( (string) $family_id ); ?>">
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="twtk-waiver-title"><?php esc_html_e( 'Title', 'planit-event-tickets' ); ?></label></th>
					<td><input type="text" id="twtk-waiver-title" name="waiver_title" value="<?php echo esc_attr( $vals['title'] ); ?>" class="regular-text" required></td>
				</tr>
				<tr>
					<th scope="row"><label for="twtk_waiver_body"><?php esc_html_e( 'Waiver text', 'planit-event-tickets' ); ?></label></th>
					<td>
						<?php
						wp_editor(
							$vals['body'],
							'twtk_waiver_body',
							array(
								'textarea_name' => 'waiver_body',
								'media_buttons' => false,
								'teeny'         => true,
								'textarea_rows' => 14,
							)
						);
						?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'PDF (optional)', 'planit-event-tickets' ); ?></th>
					<td>
						<input type="hidden" id="twtk-waiver-attachment" name="waiver_attachment_id" value="<?php echo esc_attr( (string) $vals['attachment_id'] ); ?>">
						<button type="button" class="button" id="twtk-waiver-pick"><?php esc_html_e( 'Choose PDF', 'planit-event-tickets' ); ?></button>
						<button type="button" class="button-link" id="twtk-waiver-clear"><?php esc_html_e( 'Remove', 'planit-event-tickets' ); ?></button>
						<span id="twtk-waiver-file" class="description"><?php echo esc_html( $file ); ?></span>
						<p class="description"><?php esc_html_e( 'Buyers get a link to open it. Replace it and the waiver becomes a new version.', 'planit-event-tickets' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="twtk-waiver-label"><?php esc_html_e( 'Checkbox label', 'planit-event-tickets' ); ?></label></th>
					<td>
						<input type="text" id="twtk-waiver-label" name="waiver_label" value="<?php echo esc_attr( $vals['label'] ); ?>" class="large-text" placeholder="<?php esc_attr_e( 'I have read and accept this waiver', 'planit-event-tickets' ); ?>">
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'How it is asked', 'planit-event-tickets' ); ?></th>
					<td>
						<fieldset>
							<label><input type="checkbox" name="waiver_per_ticket" value="1" <?php checked( $vals['per_ticket'] ); ?>> <?php esc_html_e( 'Ask for every ticket (each attendee accepts for themselves). Otherwise the buyer accepts once for the order.', 'planit-event-tickets' ); ?></label><br>
							<label><input type="checkbox" name="waiver_require_name" value="1" <?php checked( $vals['require_name'] ); ?>> <?php esc_html_e( 'Require a typed full name as a signature', 'planit-event-tickets' ); ?></label>
						</fieldset>
					</td>
				</tr>
			</table>
			<?php submit_button( $current ? __( 'Save as a new version', 'planit-event-tickets' ) : __( 'Add waiver', 'planit-event-tickets' ) ); ?>
		</form>

		<?php if ( $current ) : ?>
			<h2><?php esc_html_e( 'Version history', 'planit-event-tickets' ); ?></h2>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Version', 'planit-event-tickets' ); ?></th><th><?php esc_html_e( 'Saved', 'planit-event-tickets' ); ?></th><th><?php esc_html_e( 'Content hash', 'planit-event-tickets' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( TWTK_Waivers::versions( $family_id ) as $version ) : ?>
					<tr>
						<td><?php echo esc_html( (string) (int) $version['version'] ); ?></td>
						<td><?php echo esc_html( $fmt( $version['created_gmt'] ) ); ?></td>
						<td><code><?php echo esc_html( substr( (string) $version['content_hash'], 0, 16 ) ); ?></code></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php
	}
}
