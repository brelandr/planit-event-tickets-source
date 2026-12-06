<?php
/**
 * Test bootstrap: a tiny WordPress shim so the core classes run without a WordPress install.
 *
 * Database tests need a MySQL/MariaDB server. Set TWTK_TEST_DB_HOST, TWTK_TEST_DB_PORT, TWTK_TEST_DB_USER,
 * TWTK_TEST_DB_PASS and TWTK_TEST_DB_NAME (see tests/run-db-tests.sh). Without them, DB tests are skipped.
 *
 * @package PlanIt_Event_Tickets
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'TWTK_PLUGIN_DIR', dirname( __DIR__ ) . '/' );
define( 'TWTK_VERSION', 'test' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'OBJECT', 'OBJECT' );

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/stubs.php';
require_once __DIR__ . '/class-twtk-test-wpdb.php';

foreach ( glob( dirname( __DIR__ ) . '/includes/class-twtk-*.php' ) as $twtk_file ) {
	if ( false !== strpos( $twtk_file, 'class-twtk-plugin.php' ) ) {
		continue;
	}
	require_once $twtk_file;
}
require_once dirname( __DIR__ ) . '/includes/twtk-functions.php';

$GLOBALS['wpdb'] = TWTK_Test_Wpdb::connect_from_env();

require_once __DIR__ . '/class-twtk-db-test-case.php';
