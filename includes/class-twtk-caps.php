<?php
/**
 * Capabilities.
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `manage_planit_tickets` for administrators; filterable mapping for other roles (R-085).
 */
class TWTK_Caps {

	const MANAGE = 'manage_planit_tickets';

	/**
	 * Hook the capability fallback.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'user_has_cap', array( __CLASS__, 'filter_user_has_cap' ), 10, 4 );
	}

	/**
	 * Add the capability to administrators (activation).
	 *
	 * @return void
	 */
	public static function grant_default_caps() {
		$role = get_role( 'administrator' );
		if ( $role ) {
			$role->add_cap( self::MANAGE );
		}
	}

	/**
	 * Grant manage_planit_tickets to anyone holding the mapped core capability.
	 *
	 * Administrators who activated before the role was updated, and multisite super admins,
	 * still work. Other roles can be mapped with the `twtk_manage_capability_fallbacks` filter,
	 * e.g. to `edit_others_posts` for editors.
	 *
	 * @param bool[]   $allcaps All capabilities of the user.
	 * @param string[] $caps    Required primitive caps.
	 * @param array    $args    Arguments (cap name first).
	 * @param WP_User  $user    User object.
	 * @return bool[]
	 */
	public static function filter_user_has_cap( $allcaps, $caps, $args, $user ) {
		unset( $args, $user );
		if ( ! in_array( self::MANAGE, (array) $caps, true ) || ! empty( $allcaps[ self::MANAGE ] ) ) {
			return $allcaps;
		}
		/**
		 * Core capabilities that also grant ticket management.
		 *
		 * @param string[] $fallbacks Capability names.
		 */
		$fallbacks = (array) apply_filters( 'twtk_manage_capability_fallbacks', array( 'manage_options' ) );
		foreach ( $fallbacks as $cap ) {
			if ( ! empty( $allcaps[ $cap ] ) ) {
				$allcaps[ self::MANAGE ] = true;
				break;
			}
		}
		return $allcaps;
	}

	/**
	 * Convenience check.
	 *
	 * @return bool
	 */
	public static function can_manage() {
		return current_user_can( self::MANAGE );
	}
}
