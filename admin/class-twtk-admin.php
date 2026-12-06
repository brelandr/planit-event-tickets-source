<?php
/**
 * Admin wiring: menus, notices, event metabox, shared helpers.
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Screens live under the Events menu (edit.php?post_type=twec_event).
 */
class TWTK_Admin {

	const PARENT_SLUG = 'edit.php?post_type=twec_event';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menus' ) );
		add_action( 'admin_notices', array( 'TWTK_License', 'admin_notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'flash_notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'planit_missing_notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'capacity_notice' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'register_metabox' ) );
		add_action( 'save_post_twec_event', array( __CLASS__, 'save_metabox' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'option_page_capability_twtk_settings_group', array( __CLASS__, 'settings_capability' ) );
		add_filter( 'plugin_action_links_' . TWTK_PLUGIN_BASENAME, array( __CLASS__, 'action_links' ) );

		TWTK_Admin_Orders::init();
		TWTK_Admin_Types::init();
		TWTK_Admin_Settings::init();
		TWTK_Admin_Checkin::init();
		TWTK_Admin_Attendees::init();
		TWTK_Admin_Questions::init();
		TWTK_Admin_Waivers::init();
		TWTK_Admin_Refunds::init();
		TWTK_Admin_Reports::init();
		TWTK_Admin_Recipes::init();
		TWTK_Admin_Promos::init();
		TWTK_Admin_Applications::init();
	}

	/**
	 * Capability for saving our settings group through options.php.
	 *
	 * @return string
	 */
	public static function settings_capability() {
		return TWTK_Caps::MANAGE;
	}

	/**
	 * Settings link on the plugins screen.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		array_unshift(
			$links,
			'<a href="' . esc_url( admin_url( self::PARENT_SLUG . '&page=twtk-settings' ) ) . '">' . esc_html__( 'Settings', 'planit-event-tickets' ) . '</a>'
		);
		return $links;
	}

	/**
	 * Submenus under Events.
	 *
	 * @return void
	 */
	public static function register_menus() {
		add_submenu_page(
			self::PARENT_SLUG,
			__( 'Ticket Orders', 'planit-event-tickets' ),
			__( 'Ticket Orders', 'planit-event-tickets' ),
			TWTK_Caps::MANAGE,
			'twtk-orders',
			array( 'TWTK_Admin_Orders', 'render' )
		);
		add_submenu_page(
			self::PARENT_SLUG,
			__( 'Ticket Types', 'planit-event-tickets' ),
			__( 'Ticket Types', 'planit-event-tickets' ),
			TWTK_Caps::MANAGE,
			'twtk-types',
			array( 'TWTK_Admin_Types', 'render' )
		);
		$pending_apps = TWTK_Applications::pending_count();
		add_submenu_page(
			self::PARENT_SLUG,
			__( 'Ticket Applications', 'planit-event-tickets' ),
			$pending_apps > 0
				? sprintf(
					/* translators: %s: number of applications waiting */
					__( 'Applications %s', 'planit-event-tickets' ),
					'<span class="awaiting-mod">' . (int) $pending_apps . '</span>'
				)
				: __( 'Applications', 'planit-event-tickets' ),
			TWTK_Caps::MANAGE,
			TWTK_Admin_Applications::SLUG,
			array( 'TWTK_Admin_Applications', 'render' )
		);
		add_submenu_page(
			self::PARENT_SLUG,
			__( 'Promo Codes', 'planit-event-tickets' ),
			__( 'Promo Codes', 'planit-event-tickets' ),
			TWTK_Caps::MANAGE,
			TWTK_Admin_Promos::SLUG,
			array( 'TWTK_Admin_Promos', 'render' )
		);
		add_submenu_page(
			self::PARENT_SLUG,
			__( 'Attendees', 'planit-event-tickets' ),
			__( 'Attendees', 'planit-event-tickets' ),
			TWTK_Caps::MANAGE,
			TWTK_Admin_Attendees::SLUG,
			array( 'TWTK_Admin_Attendees', 'render' )
		);
		add_submenu_page(
			self::PARENT_SLUG,
			__( 'Ticket Reports', 'planit-event-tickets' ),
			__( 'Ticket Reports', 'planit-event-tickets' ),
			TWTK_Caps::MANAGE,
			TWTK_Admin_Reports::SLUG,
			array( 'TWTK_Admin_Reports', 'render' )
		);
		add_submenu_page(
			self::PARENT_SLUG,
			__( 'Question Sets', 'planit-event-tickets' ),
			__( 'Question Sets', 'planit-event-tickets' ),
			TWTK_Caps::MANAGE,
			TWTK_Admin_Questions::SLUG,
			array( 'TWTK_Admin_Questions', 'render' )
		);
		add_submenu_page(
			self::PARENT_SLUG,
			__( 'Waivers', 'planit-event-tickets' ),
			__( 'Waivers', 'planit-event-tickets' ),
			TWTK_Caps::MANAGE,
			TWTK_Admin_Waivers::SLUG,
			array( 'TWTK_Admin_Waivers', 'render' )
		);
		add_submenu_page(
			self::PARENT_SLUG,
			__( 'Ticket Check-in', 'planit-event-tickets' ),
			__( 'Ticket Check-in', 'planit-event-tickets' ),
			TWTK_Admin_Checkin::menu_capability(),
			TWTK_Admin_Checkin::SLUG,
			array( 'TWTK_Admin_Checkin', 'render' )
		);
		add_submenu_page(
			self::PARENT_SLUG,
			__( 'Event Templates', 'planit-event-tickets' ),
			__( 'Event Templates', 'planit-event-tickets' ),
			TWTK_Caps::MANAGE,
			TWTK_Admin_Recipes::SLUG,
			array( 'TWTK_Admin_Recipes', 'render' )
		);
		add_submenu_page(
			self::PARENT_SLUG,
			__( 'Ticket Settings', 'planit-event-tickets' ),
			__( 'Ticket Settings', 'planit-event-tickets' ),
			TWTK_Caps::MANAGE,
			'twtk-settings',
			array( 'TWTK_Admin_Settings', 'render' )
		);
	}

	/**
	 * Is this one of our screens?
	 *
	 * @param string $hook Admin hook suffix.
	 * @return bool
	 */
	public static function is_our_screen( $hook ) {
		return false !== strpos( (string) $hook, 'twtk-' );
	}

	/**
	 * Admin CSS only on our screens.
	 *
	 * @param string $hook Hook suffix.
	 * @return void
	 */
	public static function enqueue( $hook ) {
		if ( ! self::is_our_screen( $hook ) ) {
			return;
		}
		wp_enqueue_style( 'twtk-admin', TWTK_PLUGIN_URL . 'assets/css/twtk-admin.css', array(), TWTK_VERSION );
	}

	/**
	 * Redirect back to one of our screens with a flash message code.
	 *
	 * @param string              $page    Page slug.
	 * @param string              $code    Message code.
	 * @param array<string,mixed> $args    Extra query args.
	 * @param string              $type    success|error.
	 * @return void
	 */
	public static function redirect( $page, $code, array $args = array(), $type = 'success' ) {
		$args = array_merge(
			array(
				'post_type'   => 'twec_event',
				'page'        => $page,
				'twtk_notice' => $code,
				'twtk_type'   => 'error' === $type ? 'error' : 'success',
			),
			$args
		);
		wp_safe_redirect( add_query_arg( $args, admin_url( 'edit.php' ) ) );
		exit;
	}

	/**
	 * Messages by code.
	 *
	 * @return array<string,string>
	 */
	private static function messages() {
		return array(
			'type_saved'     => __( 'Ticket type saved.', 'planit-event-tickets' ),
			'type_deleted'   => __( 'Ticket type deleted.', 'planit-event-tickets' ),
			'type_archived'  => __( 'This ticket type has orders, so it was archived instead of deleted.', 'planit-event-tickets' ),
			'type_error'     => __( 'The ticket type could not be saved. Please check the fields below.', 'planit-event-tickets' ),
			'floor'          => __( 'Capacity cannot be lower than the tickets already sold or on hold. Other changes were saved.', 'planit-event-tickets' ),
			'unlicensed'     => __( 'New ticket types need an active licence.', 'planit-event-tickets' ),
			'resent'         => __( 'Tickets email resent.', 'planit-event-tickets' ),
			'resend_failed'  => __( 'The email could not be sent. See the order timeline.', 'planit-event-tickets' ),
			'note_added'     => __( 'Note added.', 'planit-event-tickets' ),
			'hold_released'  => __( 'The hold was released.', 'planit-event-tickets' ),
			'hold_kept'      => __( 'The hold could not be released yet (payment may be completing). Check again shortly.', 'planit-event-tickets' ),
			'bulk_done'      => __( 'Bulk action finished.', 'planit-event-tickets' ),
			'license_ok'     => __( 'Licence updated.', 'planit-event-tickets' ),
			'license_failed' => __( 'The licence action failed.', 'planit-event-tickets' ),
			'qset_saved'     => __( 'Question set saved.', 'planit-event-tickets' ),
			'qset_deleted'   => __( 'Question set deleted.', 'planit-event-tickets' ),
			'qset_in_use'    => __( 'That question set is used by a ticket type, so it was not deleted.', 'planit-event-tickets' ),
			'qset_error'     => __( 'The question set was not saved:', 'planit-event-tickets' ),
			'waiver_saved'   => __( 'Waiver saved.', 'planit-event-tickets' ),
			'waiver_error'   => __( 'The waiver was not saved:', 'planit-event-tickets' ),
			'checkin_done'   => __( 'Check-in:', 'planit-event-tickets' ),
			'event_waiver'   => __( 'Event waiver saved.', 'planit-event-tickets' ),
			'refunded'       => __( 'Refund sent.', 'planit-event-tickets' ),
			'refund_failed'  => __( 'The refund was not made:', 'planit-event-tickets' ),
			'refund_mapped'  => __( 'Refund assigned.', 'planit-event-tickets' ),
			'voided'         => __( 'Done.', 'planit-event-tickets' ),
			'recipe_applied' => __( 'The draft event was created with its tickets. Check the details, then publish when you are ready.', 'planit-event-tickets' ),
			'duplicated'     => __( 'The draft copy was created with its tickets. Check the dates, then publish when you are ready.', 'planit-event-tickets' ),
			'recipe_failed'  => __( 'The event was not created:', 'planit-event-tickets' ),
			'promo_saved'    => __( 'Promo code saved.', 'planit-event-tickets' ),
			'promo_deleted'  => __( 'Promo code deleted.', 'planit-event-tickets' ),
			'promo_error'    => __( 'The promo code was not saved:', 'planit-event-tickets' ),
			'app_approved'   => __( 'Application approved. The spaces are held and the applicant was emailed a payment link.', 'planit-event-tickets' ),
			'app_declined'   => __( 'Application declined.', 'planit-event-tickets' ),
			'app_error'      => __( 'The application was not changed:', 'planit-event-tickets' ),
		);
	}

	/**
	 * Show the flash message set by redirect().
	 *
	 * @return void
	 */
	public static function flash_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only message code, mapped to fixed text.
		if ( ! isset( $_GET['twtk_notice'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only.
		$code     = sanitize_key( wp_unslash( $_GET['twtk_notice'] ) );
		$messages = self::messages();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only.
		$type = isset( $_GET['twtk_type'] ) && 'error' === sanitize_key( wp_unslash( $_GET['twtk_type'] ) ) ? 'error' : 'success';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only free text from our own redirect().
		$detail = isset( $_GET['twtk_detail'] ) ? sanitize_text_field( wp_unslash( $_GET['twtk_detail'] ) ) : '';
		if ( ! isset( $messages[ $code ] ) && '' === $detail ) {
			return;
		}
		$text = isset( $messages[ $code ] ) ? $messages[ $code ] : $detail;
		if ( isset( $messages[ $code ] ) && '' !== $detail ) {
			$text .= ' ' . $detail;
		}
		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Dismissible-by-fixing notice when PlanIt Event Manager is not active.
	 *
	 * @return void
	 */
	public static function planit_missing_notice() {
		if ( twtk_planit_is_active() || ! TWTK_Caps::can_manage() ) {
			return;
		}
		twtk_missing_planit_admin_notice();
	}

	/**
	 * Metabox on the event editor.
	 *
	 * @return void
	 */
	public static function register_metabox() {
		add_meta_box(
			'twtk-event-tickets',
			__( 'Tickets', 'planit-event-tickets' ),
			array( __CLASS__, 'render_metabox' ),
			'twec_event',
			'side',
			'default'
		);
	}

	/**
	 * Metabox body.
	 *
	 * @param WP_Post $post Event.
	 * @return void
	 */
	public static function render_metabox( $post ) {
		if ( ! TWTK_Caps::can_manage() ) {
			echo '<p>' . esc_html__( 'You do not have access to ticket settings.', 'planit-event-tickets' ) . '</p>';
			return;
		}
		$types = TWTK_Ticket_Types::get_for_event( (int) $post->ID, array( 'active', 'hidden' ) );
		$sold  = 0;
		foreach ( $types as $type ) {
			$sold += (int) $type['sold'];
		}
		echo '<p>';
		echo esc_html(
			sprintf(
				/* translators: 1: number of ticket types, 2: tickets sold */
				_n( '%1$d ticket type, %2$d sold.', '%1$d ticket types, %2$d sold.', count( $types ), 'planit-event-tickets' ),
				count( $types ),
				$sold
			)
		);
		echo '</p>';
		echo '<p><a class="button" href="' . esc_url(
			add_query_arg(
				array(
					'post_type' => 'twec_event',
					'page'      => 'twtk-types',
					'event'     => (int) $post->ID,
				),
				admin_url( 'edit.php' )
			)
		) . '">' . esc_html__( 'Manage tickets', 'planit-event-tickets' ) . '</a> ';
		echo '<a class="button" href="' . esc_url(
			add_query_arg(
				array(
					'post_type' => 'twec_event',
					'page'      => 'twtk-orders',
					'event'     => (int) $post->ID,
				),
				admin_url( 'edit.php' )
			)
		) . '">' . esc_html__( 'View orders', 'planit-event-tickets' ) . '</a></p>';

		$limit = TWTK_Capacity::event_limit( (int) $post->ID );
		echo '<p><label for="twtk-event-capacity"><strong>' . esc_html__( 'Overall ticket limit', 'planit-event-tickets' ) . '</strong></label><br>';
		echo '<input type="number" min="0" step="1" id="twtk-event-capacity" name="twtk_event_capacity" value="' . esc_attr( (string) ( $limit ? $limit['capacity'] : 0 ) ) . '" class="small-text"> ';
		echo esc_html__( '0 = no overall limit', 'planit-event-tickets' ) . '</p>';
		echo '<p class="description">';
		if ( $limit ) {
			echo esc_html(
				sprintf(
					/* translators: 1: seats held or sold, 2: seats left */
					__( '%1$d tickets sold or on hold, %2$d left. ', 'planit-event-tickets' ),
					$limit['held'],
					$limit['remaining']
				)
			);
		}
		echo esc_html__( 'Caps all ticket types together (add-ons are not counted). Each type can still have its own limit. It cannot go below what is already sold or on hold.', 'planit-event-tickets' ) . '</p>';

		$default = (int) get_post_meta( (int) $post->ID, TWTK_Waivers::EVENT_META, true );
		wp_nonce_field( 'twtk_save_event_waiver', 'twtk_event_waiver_nonce' );
		echo '<p><label for="twtk-event-waiver"><strong>' . esc_html__( 'Default waiver', 'planit-event-tickets' ) . '</strong></label><br>';
		echo '<select id="twtk-event-waiver" name="twtk_event_waiver" class="widefat"><option value="0">' . esc_html__( 'None', 'planit-event-tickets' ) . '</option>';
		foreach ( TWTK_Waivers::all_current() as $waiver ) {
			echo '<option value="' . esc_attr( (string) (int) $waiver['id'] ) . '"' . selected( $default, (int) $waiver['id'], false ) . '>' . esc_html( (string) $waiver['title'] ) . '</option>';
		}
		echo '</select></p>';
		echo '<p class="description">' . esc_html__( 'Asked of every buyer for this event unless the ticket type has its own waiver.', 'planit-event-tickets' ) . '</p>';

		$policy = (string) get_post_meta( (int) $post->ID, TWTK_Refunds::EVENT_POLICY_META, true );
		echo '<p><label for="twtk-event-policy"><strong>' . esc_html__( 'Refund policy', 'planit-event-tickets' ) . '</strong></label><br>';
		echo '<textarea id="twtk-event-policy" name="twtk_event_policy" rows="3" class="widefat">' . esc_textarea( $policy ) . '</textarea></p>';
		echo '<p class="description">' . esc_html__( 'Shown at checkout and in the tickets email. Leave empty to use the one in Settings.', 'planit-event-tickets' ) . '</p>';

		$skip = 'yes' === get_post_meta( (int) $post->ID, TWTK_Reminders::SKIP_META, true );
		echo '<p><label><input type="checkbox" name="twtk_event_skip_reminders" value="yes"' . checked( $skip, true, false ) . '> ' . esc_html__( 'Do not send reminder emails for this event', 'planit-event-tickets' ) . '</label></p>';
	}

	/**
	 * Save the event default waiver from the metabox.
	 *
	 * @param int $post_id Event ID.
	 * @return void
	 */
	public static function save_metabox( $post_id ) {
		if ( ! isset( $_POST['twtk_event_waiver_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['twtk_event_waiver_nonce'] ) ), 'twtk_save_event_waiver' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! TWTK_Caps::can_manage() || ! current_user_can( 'edit_post', (int) $post_id ) ) {
			return;
		}
		if ( isset( $_POST['twtk_event_capacity'] ) ) {
			$event_cap = absint( wp_unslash( $_POST['twtk_event_capacity'] ) );
			if ( ! TWTK_Capacity::set_event_capacity( (int) $post_id, $event_cap ) ) {
				set_transient( 'twtk_capnotice_' . get_current_user_id(), (string) TWTK_Capacity::event_counted( (int) $post_id ), 60 );
			}
		}
		$waiver_id = isset( $_POST['twtk_event_waiver'] ) ? absint( wp_unslash( $_POST['twtk_event_waiver'] ) ) : 0;
		if ( $waiver_id > 0 && ! TWTK_Waivers::get( $waiver_id ) ) {
			$waiver_id = 0;
		}
		if ( $waiver_id > 0 ) {
			update_post_meta( (int) $post_id, TWTK_Waivers::EVENT_META, $waiver_id );
		} else {
			delete_post_meta( (int) $post_id, TWTK_Waivers::EVENT_META );
		}

		$policy = isset( $_POST['twtk_event_policy'] ) ? sanitize_textarea_field( wp_unslash( $_POST['twtk_event_policy'] ) ) : '';
		if ( '' !== trim( $policy ) ) {
			update_post_meta( (int) $post_id, TWTK_Refunds::EVENT_POLICY_META, $policy );
		} else {
			delete_post_meta( (int) $post_id, TWTK_Refunds::EVENT_POLICY_META );
		}
		if ( isset( $_POST['twtk_event_skip_reminders'] ) && 'yes' === sanitize_key( wp_unslash( $_POST['twtk_event_skip_reminders'] ) ) ) {
			update_post_meta( (int) $post_id, TWTK_Reminders::SKIP_META, 'yes' );
		} else {
			delete_post_meta( (int) $post_id, TWTK_Reminders::SKIP_META );
		}
	}

	/**
	 * One-time notice when an overall ticket limit was refused because it was below what is sold or on hold.
	 *
	 * @return void
	 */
	public static function capacity_notice() {
		$key   = 'twtk_capnotice_' . get_current_user_id();
		$count = get_transient( $key );
		if ( false === $count ) {
			return;
		}
		delete_transient( $key );
		echo '<div class="notice notice-warning is-dismissible"><p>';
		echo esc_html(
			sprintf(
				/* translators: %d: tickets already sold or on hold */
				__( 'The overall ticket limit was not changed: %d tickets are already sold or on hold, and the limit cannot be lower than that.', 'planit-event-tickets' ),
				(int) $count
			)
		);
		echo '</p></div>';
	}

	/**
	 * Verify a GET nonce (row links, list-table bulk actions) and the capability. Nonce first.
	 *
	 * @param string $field  Query arg holding the nonce.
	 * @param string $action Nonce action.
	 * @return void
	 */
	public static function authorize_get( $field, $action ) {
		$nonce = isset( $_GET[ $field ] ) ? sanitize_text_field( wp_unslash( $_GET[ $field ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This is the nonce check.
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, $action ) ) {
			self::deny( __( 'Security check failed.', 'planit-event-tickets' ) );
		}
		self::require_cap();
	}

	/**
	 * Stop unless the user can manage tickets. Call after the nonce check.
	 *
	 * @return void
	 */
	public static function require_cap() {
		if ( ! TWTK_Caps::can_manage() ) {
			self::deny( __( 'You are not allowed to do that.', 'planit-event-tickets' ) );
		}
	}

	/**
	 * Die with a 403.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	public static function deny( $message ) {
		wp_die( esc_html( $message ), '', array( 'response' => 403 ) );
	}
}
