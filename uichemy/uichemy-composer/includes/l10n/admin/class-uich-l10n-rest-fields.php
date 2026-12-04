<?php
/**
 * UiChemy Multilingual: REST routes for custom fields, labels and media.
 *
 * Namespace uichemy/v1, cookie auth with the `wp_rest` nonce (X-WP-Nonce);
 * without it core treats the request as logged out and every route answers 401.
 *   GET  /l10n/fields?post_type=        manage_options: the custom-field list per post type
 *   POST /l10n/fields { overrides }     manage_options: "translate" / "copy" (same in every language) per field (400 on a bad field or mode)
 * Values are text: no route accepts or returns code.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Rest_Fields' ) ) {

	/**
	 * Routes for custom fields, labels and media.
	 */
	class Uich_L10n_Rest_Fields {

		/**
		 * Hook in.
		 *
		 * @return void
		 */
		public static function init() {
			add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		}

		/**
		 * Register the routes.
		 *
		 * @return void
		 */
		public static function routes() {
			$ns    = Uich_L10n_Rest::NS;
			$admin = array( 'Uich_L10n_Rest_Work', 'can_manage' );

			register_rest_route(
				$ns,
				'/l10n/fields',
				array(
					array(
						'methods'             => WP_REST_Server::READABLE,
						'callback'            => array( __CLASS__, 'get_fields' ),
						'permission_callback' => $admin,
						'args'                => array(
							'post_type' => array(
								'type'    => 'string',
								'pattern' => '^[a-z0-9_-]{0,20}$',
								'default' => '',
							),
						),
					),
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( __CLASS__, 'save_fields' ),
						'permission_callback' => $admin,
						'args'                => array(
							'overrides' => array(
								'type'                 => 'object',
								'required'             => true,
								'minProperties'        => 1,
								'maxProperties'        => 500,
								'additionalProperties' => array(
									'type' => array( 'string', 'null' ),
									'enum' => array( 'translate', 'copy', '', null ),
								),
							),
						),
					),
				)
			);
		}

		/**
		 * GET /l10n/fields.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function get_fields( WP_REST_Request $request ) {
			return rest_ensure_response( Uich_L10n_Admin_Fields::catalog( (string) $request['post_type'] ) );
		}

		/**
		 * POST /l10n/fields.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function save_fields( WP_REST_Request $request ) {
			return rest_ensure_response( Uich_L10n_Admin_Fields::save( $request['overrides'] ) );
		}

		/**
		 * The "not allowed" answer (401 logged out, 403 logged in).
		 *
		 * @return WP_Error
		 */
		private static function denied() {
			return new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'uichemy' ), array( 'status' => rest_authorization_required_code() ) );
		}
	}
}
