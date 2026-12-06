<?php
/**
 * Question sets admin: list, edit (JSON definition with presets), delete.
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A question set is a JSON list of questions (SPEC §8). Editing bumps its version; answers already given keep
 * their stored keys and are labelled with the current set when shown.
 */
class TWTK_Admin_Questions {

	const SLUG = 'twtk-questions';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_twtk_save_question_set', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_twtk_delete_question_set', array( __CLASS__, 'handle_delete' ) );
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
	 * Preset inserter script on this screen only.
	 *
	 * @param string $hook Hook suffix.
	 * @return void
	 */
	public static function enqueue( $hook ) {
		if ( false === strpos( (string) $hook, self::SLUG ) ) {
			return;
		}
		wp_enqueue_script( 'twtk-admin', TWTK_PLUGIN_URL . 'assets/js/twtk-admin.js', array(), TWTK_VERSION, true );
		$presets = array();
		foreach ( TWTK_Questions::presets() as $key => $preset ) {
			$presets[ (string) $key ] = array(
				'label'     => (string) $preset['label'],
				'questions' => array_values( (array) $preset['questions'] ),
			);
		}
		wp_localize_script(
			'twtk-admin',
			'twtkAdmin',
			array(
				'presets'     => $presets,
				'invalidJson' => __( 'The JSON in the box is not valid yet. Fix it, then add the preset.', 'planit-event-tickets' ),
			)
		);
	}

	/**
	 * Draft transient key (keeps what the admin typed when validation fails).
	 *
	 * @param int $set_id Set ID.
	 * @return string
	 */
	private static function draft_key( $set_id ) {
		return 'twtk_qs_draft_' . get_current_user_id() . '_' . (int) $set_id;
	}

	/**
	 * Save a set.
	 *
	 * @return void
	 */
	public static function handle_save() {
		if ( ! isset( $_POST['twtk_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['twtk_nonce'] ) ), 'twtk_save_question_set' ) ) {
			TWTK_Admin::deny( __( 'Security check failed.', 'planit-event-tickets' ) );
		}
		TWTK_Admin::require_cap();

		$set_id = isset( $_POST['set_id'] ) ? absint( wp_unslash( $_POST['set_id'] ) ) : 0;
		$name   = isset( $_POST['set_name'] ) ? sanitize_text_field( wp_unslash( $_POST['set_name'] ) ) : '';
		// The definition is JSON text; it is decoded and every field is sanitised by normalize_definition().
		$json = isset( $_POST['set_json'] ) ? trim( wp_unslash( $_POST['set_json'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Parsed and rebuilt field by field in TWTK_Questions::normalize_definition().

		$def = TWTK_Questions::normalize_definition( $json );
		if ( empty( $def['errors'] ) ) {
			$saved = TWTK_Questions::save_set( $set_id, $name, $def['questions'] );
			if ( is_wp_error( $saved ) ) {
				$def['errors'][] = $saved->get_error_message();
			} else {
				delete_transient( self::draft_key( $set_id ) );
				TWTK_Admin::redirect( self::SLUG, 'qset_saved' );
			}
		}
		set_transient(
			self::draft_key( $set_id ),
			array(
				'name' => $name,
				'json' => $json,
			),
			15 * MINUTE_IN_SECONDS
		);
		TWTK_Admin::redirect(
			self::SLUG,
			'qset_error',
			array(
				'edit'        => $set_id,
				'twtk_detail' => implode( ' ', array_slice( $def['errors'], 0, 5 ) ),
			),
			'error'
		);
	}

	/**
	 * Delete a set that no ticket type uses.
	 *
	 * @return void
	 */
	public static function handle_delete() {
		$set_id = isset( $_GET['set_id'] ) ? absint( wp_unslash( $_GET['set_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Builds the nonce action only; verified on the next line.
		TWTK_Admin::authorize_get( '_wpnonce', 'twtk_delete_question_set_' . $set_id );
		$ok = TWTK_Questions::delete_set( $set_id );
		TWTK_Admin::redirect( self::SLUG, $ok ? 'qset_deleted' : 'qset_in_use', array(), $ok ? 'success' : 'error' );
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
		$sets  = TWTK_Questions::all_sets();
		$usage = TWTK_Questions::usage_counts();
		?>
		<h1 class="wp-heading-inline"><?php esc_html_e( 'Question sets', 'planit-event-tickets' ); ?></h1>
		<a href="<?php echo esc_url( self::url( array( 'edit' => 0 ) ) ); ?>" class="page-title-action"><?php esc_html_e( 'Add new', 'planit-event-tickets' ); ?></a>
		<hr class="wp-header-end">
		<p><?php esc_html_e( 'A question set is a list of questions a buyer answers at checkout. Attach one to a ticket type to ask it for every ticket of that type.', 'planit-event-tickets' ); ?></p>
		<table class="widefat striped">
			<thead><tr>
				<th><?php esc_html_e( 'Name', 'planit-event-tickets' ); ?></th>
				<th><?php esc_html_e( 'Questions', 'planit-event-tickets' ); ?></th>
				<th><?php esc_html_e( 'Version', 'planit-event-tickets' ); ?></th>
				<th><?php esc_html_e( 'Used by ticket types', 'planit-event-tickets' ); ?></th>
				<th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'planit-event-tickets' ); ?></span></th>
			</tr></thead>
			<tbody>
			<?php if ( empty( $sets ) ) : ?>
				<tr><td colspan="5"><?php esc_html_e( 'No question sets yet.', 'planit-event-tickets' ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( $sets as $set ) : ?>
				<?php $used = isset( $usage[ (int) $set['id'] ] ) ? $usage[ (int) $set['id'] ] : 0; ?>
				<tr>
					<td><a href="<?php echo esc_url( self::url( array( 'edit' => (int) $set['id'] ) ) ); ?>"><strong><?php echo esc_html( (string) $set['name'] ); ?></strong></a></td>
					<td><?php echo esc_html( (string) count( TWTK_Questions::answerable( $set['questions'] ) ) ); ?></td>
					<td><?php echo esc_html( (string) (int) $set['version'] ); ?></td>
					<td><?php echo esc_html( (string) $used ); ?></td>
					<td>
						<a href="<?php echo esc_url( self::url( array( 'edit' => (int) $set['id'] ) ) ); ?>"><?php esc_html_e( 'Edit', 'planit-event-tickets' ); ?></a>
						<?php if ( 0 === $used ) : ?>
							|
							<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=twtk_delete_question_set&set_id=' . (int) $set['id'] ), 'twtk_delete_question_set_' . (int) $set['id'] ) ); ?>" data-twtk-confirm="<?php esc_attr_e( 'Delete this question set?', 'planit-event-tickets' ); ?>"><?php esc_html_e( 'Delete', 'planit-event-tickets' ); ?></a>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Editor.
	 *
	 * @param int $set_id Set ID (0 = new).
	 * @return void
	 */
	private static function render_form( $set_id ) {
		$set   = $set_id > 0 ? TWTK_Questions::get_set( $set_id ) : null;
		$name  = $set ? (string) $set['name'] : '';
		$json  = $set ? (string) wp_json_encode( $set['questions'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) : "[\n]";
		$draft = get_transient( self::draft_key( $set_id ) );
		if ( is_array( $draft ) ) {
			$name = (string) $draft['name'];
			$json = (string) $draft['json'];
			delete_transient( self::draft_key( $set_id ) );
		}
		?>
		<h1><?php echo $set ? esc_html__( 'Edit question set', 'planit-event-tickets' ) : esc_html__( 'Add question set', 'planit-event-tickets' ); ?></h1>
		<p><a href="<?php echo esc_url( self::url() ); ?>">&larr; <?php esc_html_e( 'Back to question sets', 'planit-event-tickets' ); ?></a></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="twtk_save_question_set">
			<input type="hidden" name="twtk_nonce" value="<?php echo esc_attr( wp_create_nonce( 'twtk_save_question_set' ) ); ?>">
			<input type="hidden" name="set_id" value="<?php echo esc_attr( (string) $set_id ); ?>">
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="twtk-set-name"><?php esc_html_e( 'Name', 'planit-event-tickets' ); ?></label></th>
					<td><input type="text" id="twtk-set-name" name="set_name" value="<?php echo esc_attr( $name ); ?>" class="regular-text" required></td>
				</tr>
				<tr>
					<th scope="row"><label for="twtk-preset"><?php esc_html_e( 'Add a preset', 'planit-event-tickets' ); ?></label></th>
					<td>
						<select id="twtk-preset">
							<?php foreach ( TWTK_Questions::presets() as $key => $preset ) : ?>
								<option value="<?php echo esc_attr( (string) $key ); ?>"><?php echo esc_html( (string) $preset['label'] ); ?></option>
							<?php endforeach; ?>
						</select>
						<button type="button" class="button" id="twtk-preset-add"><?php esc_html_e( 'Add to the list below', 'planit-event-tickets' ); ?></button>
						<p class="description"><?php esc_html_e( 'Presets append ready-made questions. Questions with an id that is already in the list are skipped.', 'planit-event-tickets' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="twtk-set-json"><?php esc_html_e( 'Questions (JSON)', 'planit-event-tickets' ); ?></label></th>
					<td>
						<textarea id="twtk-set-json" name="set_json" rows="22" class="large-text code" spellcheck="false"><?php echo esc_textarea( $json ); ?></textarea>
						<details>
							<summary><?php esc_html_e( 'Format help', 'planit-event-tickets' ); ?></summary>
							<p><?php esc_html_e( 'A list of objects. Each has an "id" (lowercase letters, numbers, underscores), a "type" and a "label".', 'planit-event-tickets' ); ?></p>
							<p>
								<?php esc_html_e( 'Types:', 'planit-event-tickets' ); ?>
								<code><?php echo esc_html( implode( ', ', array_keys( TWTK_Questions::types() ) ) ); ?></code>
							</p>
							<p><?php esc_html_e( 'Optional keys: "required" (true/false), "help", "placeholder", "options" (list, for select, radio and checkbox_group), "min" / "max" (number), "maxlength", "pattern" (text), "scope" ("ticket" = asked per ticket, "order" = asked once per order), "door" (true = shown to staff at check-in), "show_if" ({"field": "earlier_id", "equals": "value"}).', 'planit-event-tickets' ); ?></p>
							<pre><?php echo esc_html( "[\n  { \"id\": \"shirt\", \"type\": \"select\", \"label\": \"Shirt size\", \"options\": [\"S\", \"M\", \"L\"], \"required\": true },\n  { \"id\": \"driver\", \"type\": \"checkbox\", \"label\": \"I am the driver\", \"door\": true }\n]" ); ?></pre>
						</details>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Save question set', 'planit-event-tickets' ) ); ?>
		</form>
		<?php
	}
}
