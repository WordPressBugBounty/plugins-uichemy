<?php
/**
 * Admin notice: roles that can upload SVG files in Bricks without the import capability.
 *
 * Older versions of the "Enable SVG uploads" switch for Bricks gave the
 * `bricks_upload_svg` capability to every role. Newer versions give it only to
 * roles that can import content, but a capability already given stays on the
 * role. SVG files can carry script, so an administrator sees which roles still
 * have it and can remove it in one click, or keep it and hide the notice.
 *
 * @link       https://posimyth.com/
 * @since      5.9.1
 *
 * @package    Uichemy
 * @subpackage Uichemy/includes/notices
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_Bricks_Svg_Notice' ) ) {

	/**
	 * Shows and handles the Bricks SVG upload notice.
	 */
	class Uich_Bricks_Svg_Notice {

		const CAP          = 'bricks_upload_svg';
		const DISMISS_META = 'uich_bricks_svg_notice_dismissed';
		const ACTION       = 'uich_bricks_svg_roles';

		/**
		 * Register the hooks.
		 *
		 * @return void
		 */
		public static function init() {
			add_action( 'admin_notices', array( __CLASS__, 'render' ) );
			add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		}

		/**
		 * Roles that can upload SVG in Bricks but cannot import content.
		 *
		 * @return array<string,string> Role key => translated role name.
		 */
		public static function affected_roles() {
			if ( ! function_exists( 'wp_roles' ) ) {
				return array();
			}
			$out = array();
			foreach ( wp_roles()->get_names() as $key => $name ) {
				$role = get_role( $key );
				if ( $role && $role->has_cap( self::CAP ) && ! $role->has_cap( 'import' ) ) {
					$out[ $key ] = translate_user_role( $name );
				}
			}
			return $out;
		}

		/**
		 * A short fingerprint of the current role list, so a dismissal only hides
		 * the notice until the list changes.
		 *
		 * @param array $roles Affected roles.
		 * @return string
		 */
		private static function fingerprint( array $roles ) {
			$keys = array_keys( $roles );
			sort( $keys );
			return md5( implode( ',', $keys ) );
		}

		/**
		 * Print the notice for administrators.
		 *
		 * @return void
		 */
		public static function render() {
			if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'promote_users' ) ) {
				return;
			}
			$roles = self::affected_roles();
			if ( empty( $roles ) ) {
				return;
			}
			if ( get_user_meta( get_current_user_id(), self::DISMISS_META, true ) === self::fingerprint( $roles ) ) {
				return;
			}

			$base   = admin_url( 'admin-post.php?action=' . self::ACTION );
			$remove = wp_nonce_url( add_query_arg( 'do', 'remove', $base ), self::ACTION );
			$keep   = wp_nonce_url( add_query_arg( 'do', 'keep', $base ), self::ACTION );
			?>
			<div class="notice notice-warning">
				<p>
					<strong><?php esc_html_e( 'UiChemy: some roles can upload SVG files in Bricks', 'uichemy' ); ?></strong><br />
					<?php
					printf(
						/* translators: %s: comma-separated list of role names. */
						esc_html__( 'These roles can upload SVG files in Bricks but cannot import content: %s. SVG files can contain code, so this is usually meant only for administrators. An older UiChemy setting may have given it to them.', 'uichemy' ),
						esc_html( implode( ', ', $roles ) )
					);
					?>
				</p>
				<p>
					<a class="button button-primary" href="<?php echo esc_url( $remove ); ?>"><?php esc_html_e( 'Remove SVG upload from these roles', 'uichemy' ); ?></a>
					<a class="button" href="<?php echo esc_url( $keep ); ?>"><?php esc_html_e( 'Keep it and hide this notice', 'uichemy' ); ?></a>
				</p>
			</div>
			<?php
		}

		/**
		 * Handle the notice buttons.
		 *
		 * @return void
		 */
		public static function handle() {
			if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'promote_users' ) ) {
				wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'uichemy' ), 403 );
			}
			check_admin_referer( self::ACTION );

			$roles = self::affected_roles();
			$do    = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';

			if ( 'remove' === $do ) {
				foreach ( array_keys( $roles ) as $key ) {
					$role = get_role( $key );
					if ( $role ) {
						$role->remove_cap( self::CAP );
					}
				}
				delete_user_meta( get_current_user_id(), self::DISMISS_META );
			} elseif ( 'keep' === $do && ! empty( $roles ) ) {
				update_user_meta( get_current_user_id(), self::DISMISS_META, self::fingerprint( $roles ) );
			}

			wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
			exit;
		}
	}

	Uich_Bricks_Svg_Notice::init();
}
