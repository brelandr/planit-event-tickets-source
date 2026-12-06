<?php
/**
 * Small global helpers (loaded before the plugin boots).
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether PlanIt Event Manager (free, or premium which carries the same post type) is loaded.
 *
 * @return bool
 */
function twtk_planit_is_active() {
	return defined( 'PLANIT_EVENT_MANAGER_VERSION' ) || defined( 'TWEC_PLUGIN_DIR' ) || class_exists( 'TWEC', false );
}

/**
 * Admin notice shown when PlanIt Event Manager is missing.
 *
 * @return void
 */
function twtk_missing_planit_admin_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	echo '<div class="notice notice-error"><p>';
	echo esc_html__( 'PlanIt Event Tickets needs PlanIt Event Manager to be installed and active. Ticketing is disabled until then.', 'planit-event-tickets' );
	echo '</p></div>';
}
