<?php
/**
 * Module loader.
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin bootstrap: autoloader and module wiring.
 */
class TWTK_Plugin {

	/**
	 * Singleton.
	 *
	 * @var TWTK_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Whether boot() already ran.
	 *
	 * @var bool
	 */
	private $booted = false;

	/**
	 * Get the instance.
	 *
	 * @return TWTK_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Autoload TWTK_* classes from includes/, admin/ and public/.
	 *
	 * @param string $class_name Class name.
	 * @return void
	 */
	public static function autoload( $class_name ) {
		if ( 0 !== strpos( $class_name, 'TWTK_' ) ) {
			return;
		}
		$file = 'class-' . strtolower( str_replace( '_', '-', $class_name ) ) . '.php';
		foreach ( array( 'includes', 'admin', 'public' ) as $dir ) {
			$path = TWTK_PLUGIN_DIR . $dir . '/' . $file;
			if ( is_readable( $path ) ) {
				require_once $path;
				return;
			}
		}
	}

	/**
	 * Wire every module.
	 *
	 * @return void
	 */
	public function boot() {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		spl_autoload_register( array( __CLASS__, 'autoload' ) );

		$vendor = TWTK_PLUGIN_DIR . 'vendor/autoload.php';
		if ( is_readable( $vendor ) ) {
			require_once $vendor;
		}

		TWTK_Install::init();
		TWTK_Caps::init();
		TWTK_Settings::init();
		TWTK_License::init();
		TWTK_Cron::init();
		TWTK_Gateway_Stripe::init();
		TWTK_Gateway_PayPal::init();
		TWTK_Gateway_Square::init();
		TWTK_Rest::init();
		TWTK_Rest_Checkin::init();
		TWTK_Public::init();
		TWTK_Blocks::init();
		TWTK_Email::init();
		TWTK_Privacy::init();
		TWTK_Scan_Bridge::init();
		TWTK_Promo::init();
		TWTK_Applications::init();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			TWTK_CLI::register();
		}

		if ( is_admin() ) {
			TWTK_Admin::init();
		}

		/**
		 * Fires after PlanIt Event Tickets has loaded all modules.
		 */
		do_action( 'twtk_loaded' );
	}
}
