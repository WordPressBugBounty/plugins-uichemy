<?php
/**
 * UiChemy Multilingual: REST routes.
 *
 * Namespace uichemy/v1. Cookie auth with the `wp_rest` nonce (X-WP-Nonce):
 * without it core treats the request as logged out, and every route below
 * then answers 401. Each route has a real permission_callback:
 *   - settings, status, glossary, objects list, translate site: manage_options;
 *   - one object (read, edit, state, translate): that object's own edit
 *     capability (edit_post on the source, edit_term; site texts manage_options).
 *
 * Values are text. No route accepts or returns code fields.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Rest' ) ) {

	/**
	 * Route registration and thin handlers over the service classes.
	 */
	class Uich_L10n_Rest {

		/**
		 * Namespace.
		 */
		const NS = 'uichemy/v1';

		/**
		 * Object route pattern.
		 */
		const OBJECT = '/l10n/object/(?P<type>post|term|option)/(?P<id>\d+)';

		/**
		 * Hook in.
		 *
		 * @return void
		 */
		public static function init() {
			add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
			Uich_L10n_Rest_Work::init();
			Uich_L10n_Rest_Fields::init();
			Uich_L10n_Rest_Cli::init();
		}

		/**
		 * Register the routes.
		 *
		 * @return void
		 */
		public static function routes() {
			$admin  = array( __CLASS__, 'can_manage' );
			$object = array( __CLASS__, 'can_edit_object' );
			$codes  = array(
				'type'  => 'array',
				'items' => array(
					'type'    => 'string',
					'pattern' => '^[a-z]{2,3}(-[a-z0-9]{2,8})?$',
				),
			);

			register_rest_route(
				self::NS,
				'/l10n/settings',
				array(
					array(
						'methods'             => WP_REST_Server::READABLE,
						'callback'            => array( __CLASS__, 'get_settings' ),
						'permission_callback' => $admin,
					),
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( __CLASS__, 'save_settings' ),
						'permission_callback' => $admin,
						'args'                => array(
							'enabled'    => array( 'type' => 'boolean' ),
							'auto'       => array( 'type' => 'boolean' ),
							'engine'     => array(
								'type' => 'string',
								'enum' => array( 'core', 'cli', 'pseudo' ),
							),
							'ai_model'   => array(
								'type'      => 'string',
								'maxLength' => 200,
							),
							'brand'      => array(
								'type'      => 'string',
								'maxLength' => 2000,
							),
							'post_types' => array(
								'type'              => 'array',
								'items'             => array( 'type' => 'string' ),
								'validate_callback' => array( __CLASS__, 'validate_post_types' ),
							),
							'taxonomies_off' => array(
								'type'     => 'array',
								'maxItems' => 200,
								'items'    => array( 'type' => 'string' ),
							),
							'languages'  => array(
								'type'     => 'array',
								'maxItems' => Uich_L10n_Languages::MAX_LANGUAGES,
								'items'    => array( 'type' => 'object' ),
							),
							'default'    => array( 'type' => 'object' ),
							'delete'     => $codes,
							'switcher'   => array(
								'type'                 => 'object',
								'properties'           => array(
									'flags'        => array( 'type' => 'boolean' ),
									'names'        => array(
										'type' => 'string',
										'enum' => Uich_L10n_Languages::NAME_STYLES,
									),
									'layout'       => array(
										'type' => 'string',
										'enum' => Uich_L10n_Languages::LAYOUTS,
									),
									'hide_current' => array( 'type' => 'boolean' ),
									'soft'         => array( 'type' => 'boolean' ),
									'detect'       => array(
										'type' => 'string',
										'enum' => Uich_L10n_Languages::DETECT,
									),
									'placement'    => array(
										'type' => 'string',
										'enum' => Uich_L10n_Languages::PLACEMENTS,
									),
								),
								'additionalProperties' => false,
							),
							'exclude'    => array(
								'type'                 => 'object',
								'properties'           => array(
									'paths' => array(
										'type'     => 'array',
										'maxItems' => 200,
										'items'    => array(
											'type'      => 'string',
											'maxLength' => 2000,
										),
									),
									'mode'  => array(
										'type' => 'string',
										'enum' => array( 'original', '404' ),
									),
								),
								'additionalProperties' => false,
							),
							'safety'     => array( 'type' => 'boolean' ),
							'on_demand'  => array( 'type' => 'boolean' ),
							'media'      => array( 'type' => 'boolean' ),
							'site_text'  => array( 'type' => 'boolean' ),
						),
					),
				)
			);

			register_rest_route(
				self::NS,
				'/l10n/status',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'status' ),
					'permission_callback' => $admin,
				)
			);

			register_rest_route(
				self::NS,
				'/l10n/language-packs',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'install_packs' ),
					'permission_callback' => $admin,
					'args'                => array(
						'locale' => array(
							'type'     => 'string',
							'required' => true,
							'pattern'  => '^[A-Za-z]{2,3}(_[A-Za-z0-9]{2,8}){0,2}$',
						),
					),
				)
			);

			register_rest_route(
				self::NS,
				'/l10n/retry-failed',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'retry_failed' ),
					'permission_callback' => $admin,
				)
			);

			register_rest_route(
				self::NS,
				'/l10n/translate',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'translate' ),
					'permission_callback' => array( __CLASS__, 'can_translate' ),
					'args'                => array(
						'scope'  => array(
							'type'     => 'string',
							'enum'     => array( 'site', 'object' ),
							'required' => true,
						),
						'type'   => array(
							'type' => 'string',
							'enum' => array( 'post', 'term', 'option' ),
						),
						'id'     => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						'langs'  => $codes,
						'offset' => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
						// Scope site: only these kinds of content (Uich_L10n_Admin_Service::kind_of()); [] = all.
						'kinds'  => array(
							'type'    => 'array',
							'items'   => array( 'type' => 'string' ),
							'default' => array(),
						),
						// Scope site: also these single pages or items ("post:12", "term:5").
						'objects' => array(
							'type'    => 'array',
							'items'   => array( 'type' => 'string' ),
							'default' => array(),
						),
						'again'   => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				)
			);

			register_rest_route(
				self::NS,
				'/l10n/objects',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'objects' ),
					'permission_callback' => $admin,
					'args'                => array(
						'kind'   => array(
							'type'    => 'string',
							'pattern' => '^[a-z0-9_-]{1,40}$',
						),
						'search' => array(
							'type'      => 'string',
							'maxLength' => 100,
							'default'   => '',
						),
						'page'   => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
						'lang'   => array(
							'type'    => 'string',
							'pattern' => '^([a-z]{2,3}(-[a-z0-9]{2,8})?)?$',
							'default' => '',
						),
					),
				)
			);

			register_rest_route(
				self::NS,
				self::OBJECT,
				array(
					array(
						'methods'             => WP_REST_Server::READABLE,
						'callback'            => array( __CLASS__, 'get_object' ),
						'permission_callback' => $object,
						'args'                => array(
							'lang' => array(
								'type'    => 'string',
								'pattern' => '^([a-z]{2,3}(-[a-z0-9]{2,8})?)?$',
								'default' => '',
							),
						),
					),
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( __CLASS__, 'save_object' ),
						'permission_callback' => $object,
						'args'                => array(
							'lang'  => array(
								'type'     => 'string',
								'required' => true,
							),
							'units' => array(
								'type'     => 'object',
								'required' => true,
							),
						),
					),
				)
			);

			register_rest_route(
				self::NS,
				self::OBJECT . '/state',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'set_state' ),
					'permission_callback' => $object,
					'args'                => array(
						'lang'  => array(
							'type'     => 'string',
							'required' => true,
						),
						'key'   => array(
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 160,
						),
						'state' => array(
							'type'     => 'string',
							'enum'     => array( 'reviewed', 'human', 'stale' ),
							'required' => true,
						),
					),
				)
			);

			register_rest_route(
				self::NS,
				'/l10n/glossary',
				array(
					array(
						'methods'             => WP_REST_Server::READABLE,
						'callback'            => array( __CLASS__, 'get_glossary' ),
						'permission_callback' => $admin,
					),
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( __CLASS__, 'save_glossary' ),
						'permission_callback' => $admin,
						'args'                => array(
							'rows' => array(
								'type'     => 'array',
								'required' => true,
								'items'    => array( 'type' => 'object' ),
							),
						),
					),
				)
			);
		}

		/**
		 * Site settings permission.
		 *
		 * @return bool
		 */
		public static function can_manage() {
			return current_user_can( 'manage_options' );
		}

		/**
		 * One object's permission: its own edit capability.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return true|WP_Error
		 */
		public static function can_edit_object( WP_REST_Request $request ) {
			if ( ! is_user_logged_in() ) {
				return self::denied();
			}
			return Uich_L10n_Admin_Objects::can_edit( (string) $request['type'], (int) $request['id'] );
		}

		/**
		 * Translate permission: the site needs manage_options, an object its own edit right and the type's edit_others_posts (AI spends the site's quota).
		 *
		 * @param WP_REST_Request $request Request.
		 * @return true|WP_Error
		 */
		public static function can_translate( WP_REST_Request $request ) {
			if ( ! is_user_logged_in() ) {
				return self::denied();
			}
			if ( 'site' === $request['scope'] ) {
				return current_user_can( 'manage_options' ) ? true : self::denied();
			}
			if ( null === $request['type'] || null === $request['id'] ) {
				return Uich_L10n_Admin_Objects::error( 'uich_l10n_object', __( 'Say which content to translate (type and id).', 'uichemy' ), 400 );
			}
			// AI translation spends the site's quota: Editors and up, not Authors or Contributors.
			// (One page: this route only queues the engine; a person edits texts through set-units).
			if ( ! Uich_L10n_Admin_Objects::can_ai( (string) $request['type'], (int) $request['id'] ) ) {
				return self::denied();
			}
			return Uich_L10n_Admin_Objects::can_edit( (string) $request['type'], (int) $request['id'] );
		}

		/**
		 * GET /l10n/settings.
		 *
		 * @return WP_REST_Response
		 */
		public static function get_settings() {
			return rest_ensure_response( Uich_L10n_Admin_Service::settings() );
		}

		/**
		 * POST /l10n/settings `post_types`: the schema check, then every name must be a post type
		 * of this site (or one already saved): a made-up name switched translation off silently.
		 *
		 * @param mixed           $value   Value sent.
		 * @param WP_REST_Request $request Request.
		 * @param string          $param   Parameter name.
		 * @return true|WP_Error
		 */
		public static function validate_post_types( $value, $request, $param ) {
			$valid = rest_validate_request_arg( $value, $request, $param );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
			$unknown = Uich_L10n_Languages::unknown_post_types( (array) $value );
			if ( $unknown ) {
				return new WP_Error(
					'uich_l10n_post_types',
					/* translators: %s: post type names, comma separated. */
					sprintf( __( 'Unknown post type: %s.', 'uichemy' ), implode( ', ', $unknown ) ),
					array(
						'status' => 400,
						'param'  => $param,
					)
				);
			}
			return true;
		}

		/**
		 * POST /l10n/settings.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function save_settings( WP_REST_Request $request ) {
			$body = $request->get_json_params();
			if ( ! is_array( $body ) ) {
				$body = $request->get_body_params();
			}
			$input = array();
			foreach ( array( 'enabled', 'auto', 'engine', 'ai_model', 'brand', 'post_types', 'taxonomies_off', 'languages', 'default', 'delete', 'switcher', 'exclude', 'safety', 'on_demand', 'media', 'site_text' ) as $key ) {
				if ( null !== $request[ $key ] && ( is_array( $body ) && array_key_exists( $key, $body ) ) ) {
					$input[ $key ] = $request[ $key ];
				}
			}
			return rest_ensure_response( Uich_L10n_Admin_Service::save_settings( $input ) );
		}

		/**
		 * GET /l10n/status.
		 *
		 * @return WP_REST_Response
		 */
		public static function status() {
			return rest_ensure_response( Uich_L10n_Admin_Service::status() );
		}

		/**
		 * POST /l10n/language-packs: install WordPress's language files for a listed language.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function install_packs( WP_REST_Request $request ) {
			$locale = (string) $request['locale'];
			if ( ! Uich_L10n_Language_Packs::is_listed( $locale ) ) {
				return new WP_Error( 'uich_l10n_locale', __( 'That language is not on your list.', 'uichemy' ), array( 'status' => 400 ) );
			}
			if ( ! Uich_L10n_Language_Packs::allowed() ) {
				return new WP_Error( 'uich_l10n_packs_off', __( 'This site does not let WordPress install language files (file changes are turned off).', 'uichemy' ), array( 'status' => 409 ) );
			}
			Uich_L10n_Language_Packs::queue( $locale );
			return rest_ensure_response( Uich_L10n_Admin_Service::settings() );
		}

		/**
		 * POST /l10n/retry-failed: queue every failed translation again.
		 *
		 * @return WP_REST_Response|WP_Error
		 */
		public static function retry_failed() {
			$inactive = self::inactive();
			if ( $inactive ) {
				return $inactive;
			}
			$queued = class_exists( 'Uich_L10n_Queue' ) ? Uich_L10n_Queue::retry_failed() : 0;
			return rest_ensure_response(
				array(
					'queued' => (int) $queued,
					'status' => Uich_L10n_Admin_Service::status(),
				)
			);
		}

		/**
		 * POST /l10n/translate.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function translate( WP_REST_Request $request ) {
			$inactive = self::inactive();
			if ( $inactive ) {
				return $inactive;
			}
			$langs = (array) $request['langs'];
			// Without Pro no engine can run the jobs: queueing them would leave them pending for good.
			$engine = Uich_L10n_Admin_Service::engine();
			if ( isset( $engine['error']['code'] ) && 'uich_l10n_ai_pro' === $engine['error']['code'] ) {
				return new WP_Error( 'uich_l10n_ai_pro', $engine['error']['message'], array( 'status' => 403 ) );
			}
			if ( 'site' === $request['scope'] ) {
				$result = Uich_L10n_Admin_Service::translate_site( (int) $request['offset'], $langs, array_map( 'strval', (array) $request['kinds'] ), array_map( 'strval', (array) $request['objects'] ), (bool) $request['again'] );
			} else {
				$result = Uich_L10n_Admin_Objects::translate( (string) $request['type'], (int) $request['id'], $langs );
			}
			if ( ! is_wp_error( $result ) ) {
				$result['engine'] = Uich_L10n_Admin_Service::engine();
			}
			return rest_ensure_response( $result );
		}

		/**
		 * GET /l10n/objects.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function objects( WP_REST_Request $request ) {
			$inactive = self::inactive();
			if ( $inactive ) {
				return $inactive;
			}
			if ( null === $request['kind'] || '' === $request['kind'] ) {
				return rest_ensure_response( array( 'kinds' => Uich_L10n_Admin_Service::kinds() ) );
			}
			return rest_ensure_response( Uich_L10n_Admin_Service::objects( (string) $request['kind'], (string) $request['search'], (int) $request['page'], (string) $request['lang'] ) );
		}

		/**
		 * GET /l10n/object/{type}/{id}.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function get_object( WP_REST_Request $request ) {
			$inactive = self::inactive();
			if ( $inactive ) {
				return $inactive;
			}
			return rest_ensure_response( Uich_L10n_Admin_Objects::get( (string) $request['type'], (int) $request['id'], (string) $request['lang'] ) );
		}

		/**
		 * POST /l10n/object/{type}/{id}.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function save_object( WP_REST_Request $request ) {
			$inactive = self::inactive();
			if ( $inactive ) {
				return $inactive;
			}
			return rest_ensure_response( Uich_L10n_Admin_Objects::set_units( (string) $request['type'], (int) $request['id'], (string) $request['lang'], (array) $request['units'] ) );
		}

		/**
		 * POST /l10n/object/{type}/{id}/state.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function set_state( WP_REST_Request $request ) {
			$inactive = self::inactive();
			if ( $inactive ) {
				return $inactive;
			}
			return rest_ensure_response( Uich_L10n_Admin_Objects::set_state( (string) $request['type'], (int) $request['id'], (string) $request['lang'], (string) $request['key'], (string) $request['state'] ) );
		}

		/**
		 * GET /l10n/glossary.
		 *
		 * @return WP_REST_Response
		 */
		public static function get_glossary() {
			return rest_ensure_response( array( 'rows' => Uich_L10n_Admin_Service::glossary() ) );
		}

		/**
		 * POST /l10n/glossary.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function save_glossary( WP_REST_Request $request ) {
			$rows = Uich_L10n_Admin_Service::save_glossary( $request['rows'] );
			return is_wp_error( $rows ) ? $rows : rest_ensure_response( array( 'rows' => $rows ) );
		}

		/**
		 * The "module not running" answer, or null when it runs.
		 *
		 * @return WP_Error|null
		 */
		public static function inactive() {
			if ( Uich_L10n_Core::active() ) {
				return null;
			}
			$messages = array(
				'wpml'     => __( 'Multilingual is not available while WPML is active.', 'uichemy' ),
				'polylang' => __( 'Multilingual is not available while Polylang is active.', 'uichemy' ),
				'schema'   => __( 'Multilingual could not create its database tables.', 'uichemy' ),
			);
			$reason   = Uich_L10n_Core::reason();
			if ( ! isset( $messages[ $reason ] ) && 'off' !== $reason && '' !== Uich_L10n_Core::conflict() ) {
				$messages[ $reason ] = sprintf(
					/* translators: %s: name of the other multilingual plugin */
					__( 'Multilingual is not available while %s is active.', 'uichemy' ),
					Uich_L10n_Core::conflict_name( $reason )
				);
			}
			return Uich_L10n_Admin_Objects::error(
				'uich_l10n_inactive',
				isset( $messages[ $reason ] ) ? $messages[ $reason ] : __( 'Multilingual is switched off.', 'uichemy' ),
				409,
				array( 'reason' => $reason )
			);
		}

		/**
		 * The "not allowed" answer.
		 *
		 * @return WP_Error
		 */
		private static function denied() {
			return new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'uichemy' ), array( 'status' => rest_authorization_required_code() ) );
		}
	}
}
