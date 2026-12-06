<?php
/**
 * Script dependencies for editor.js (the format the WordPress build tools generate).
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'dependencies' => array( 'wp-blocks', 'wp-element', 'wp-i18n', 'wp-block-editor', 'wp-components', 'wp-data' ),
	'version'      => defined( 'TWTK_VERSION' ) ? TWTK_VERSION : '1',
);
