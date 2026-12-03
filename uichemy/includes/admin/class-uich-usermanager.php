<?php
/**
 * This file specifically check which user role
 *
 * @link       https://posimyth.com/
 * @since      1.0.0
 *
 * @package    Uichemy
 */

namespace Uich\User;

/** If this file is called directly, abort. */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_UserManager' ) ) {

	/**
	 * Main classs call for Userrole
	 *
	 * @link       https://posimyth.com/
	 * @since      1.0.0
	 */
	class Uich_UserManager {

		/**
		 * Define the core functionality of the plugin.
		 *
		 * @since 1.0.0
		 */
		public function __construct() {
			add_filter( 'uich_manage_usermanager', array( $this, 'uich_usermanage' ), 10, 2 );
		}

		/**
		 * Handle the user manager filter.
		 *
		 * Imports always run as the authenticated caller, so there is no
		 * stored import user to read or set any more. Only clean-up of the
		 * option left by older versions remains.
		 *
		 * @since 1.0.0
		 *
		 * @param string $type use for check page type.
		 * @param string $data unused.
		 */
		public function uich_usermanage( $type, $data = '' ) {
			if ( 'delete_user' === $type ) {
				return self::delete_user_option();
			}

			return false;
		}

		/**
		 * Delete_user_option
		 *
		 * @since 1.0.0
		 */
		public static function delete_user_option() {
			return delete_option( UICH_USER_OPTION );
		}
	}

	new Uich_UserManager();

}
