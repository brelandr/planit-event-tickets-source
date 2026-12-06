<?php
/**
 * Plugin Name: PlanIt Event Tickets
 * Plugin URI: https://landtechwebdesigns.com
 * Description: Sell tickets for PlanIt events: ticket types, capacity holds, Stripe checkout, QR tickets and orders. Companion to PlanIt Event Manager.
 * Version: 0.8.0
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Requires Plugins: planit-event-manager
 * Author: Land Tech Web Designs, Corp
 * Author URI: https://landtechwebdesigns.com
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: planit-event-tickets
 * Domain Path: /languages
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TWTK_VERSION', '0.8.0' );
define( 'TWTK_DB_VERSION', '5' );
define( 'TWTK_PLUGIN_FILE', __FILE__ );
define( 'TWTK_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'TWTK_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'TWTK_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

require_once TWTK_PLUGIN_DIR . 'includes/twtk-functions.php';

register_activation_hook( __FILE__, 'twtk_activate' );
register_deactivation_hook( __FILE__, 'twtk_deactivate' );

/**
 * Activation: does nothing unless PlanIt Event Manager (free or premium) is present (R-001).
 *
 * @return void
 */
function twtk_activate() {
	if ( ! twtk_planit_is_active() ) {
		set_transient( 'twtk_missing_planit_notice', '1', 5 * MINUTE_IN_SECONDS );
		return;
	}
	// The autoloader is normally registered at boot, which has not run yet during activation.
	require_once TWTK_PLUGIN_DIR . 'includes/class-twtk-plugin.php';
	spl_autoload_register( array( 'TWTK_Plugin', 'autoload' ) );
	TWTK_Install::activate();
}

/**
 * Deactivation: stop scheduled work only. Data stays (tables drop in uninstall.php).
 *
 * @return void
 */
function twtk_deactivate() {
	wp_clear_scheduled_hook( 'twtk_sweep_holds' );
	wp_clear_scheduled_hook( 'twtk_hourly_maintenance' );
	wp_clear_scheduled_hook( 'twtk_daily_license_validation' );
}

add_action( 'plugins_loaded', 'twtk_bootstrap', 20 );

/**
 * Boot the plugin once PlanIt Event Manager is confirmed loaded.
 *
 * @return void
 */
function twtk_bootstrap() {
	if ( ! twtk_planit_is_active() ) {
		add_action( 'admin_notices', 'twtk_missing_planit_admin_notice' );
		return;
	}
	require_once TWTK_PLUGIN_DIR . 'includes/class-twtk-plugin.php';
	TWTK_Plugin::instance()->boot();
}
