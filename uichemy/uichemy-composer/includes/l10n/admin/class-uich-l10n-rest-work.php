<?php
/**
 * UiChemy Multilingual: REST routes for the style, estimates, runs and the setup wizard.
 *
 * Namespace uichemy/v1, cookie auth with the `wp_rest` nonce (X-WP-Nonce);
 * without it core treats the request as logged out and every route answers 401.
 * Permission callbacks:
 *   manage_options: /l10n/style, /l10n/ai/test,
 *     /l10n/estimate, /l10n/scan, /l10n/remaining, /l10n/run, /l10n/setup, /l10n/units (GET),
 *     /l10n/exclude (GET);
 *   /l10n/retranslate: site or language scope manage_options, one object that
 *     object's own edit capability and the type's edit_others_posts (AI);
 *   /l10n/units/{id}: the row's object capability (theme and plugin texts,
 *     site texts: manage_options);
 *   /l10n/units/bulk: logged in with edit_posts; then each row's object capability;
 *   /l10n/exclude/post/{id}: edit_post on the source.
 * Values are text: no route accepts or returns code.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Rest_Work' ) ) {

	/**
	 * Routes for the style, estimates, runs and the setup wizard.
	 */
	class Uich_L10n_Rest_Work {

		/**
		 * Language code pattern for route args.
		 */
		const CODE = '^[a-z]{2,3}(-[a-z0-9]{2,8})?$';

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
			$ns     = Uich_L10n_Rest::NS;
			$admin  = array( __CLASS__, 'can_manage' );
			$scope  = array(
				'type'                 => 'object',
				'default'              => array(),
				'properties'           => array(
					'lang' => array(
						'type'    => 'string',
						'pattern' => '^([a-z]{2,3}(-[a-z0-9]{2,8})?)?$',
					),
					'type' => array(
						'type' => 'string',
						'enum' => array( 'post', 'term', 'option' ),
					),
					'id'   => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
				),
				'additionalProperties' => false,
			);
			$langs  = array(
				'type'    => 'array',
				'items'   => array(
					'type'    => 'string',
					'pattern' => self::CODE,
				),
				'default' => array(),
			);
			$offset = array(
				'type'    => 'integer',
				'minimum' => 0,
				'default' => 0,
			);

			register_rest_route(
				$ns,
				'/l10n/style',
				array(
					array(
						'methods'             => WP_REST_Server::READABLE,
						'callback'            => array( __CLASS__, 'get_style' ),
						'permission_callback' => $admin,
					),
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( __CLASS__, 'save_style' ),
						'permission_callback' => $admin,
						'args'                => array(
							'description'  => array(
								'type'      => 'string',
								'maxLength' => Uich_L10n_Style::MAX_DESCRIPTION,
							),
							'instructions' => array(
								'type'      => 'string',
								'maxLength' => Uich_L10n_Style::MAX_INSTRUCTIONS,
							),
							'audience_text' => array(
								'type'      => 'string',
								'maxLength' => Uich_L10n_Style::MAX_AUDIENCE,
							),
							'tone'         => array(
								'type'                 => 'object',
								'additionalProperties' => array(
									'type' => 'string',
									'enum' => Uich_L10n_Languages::TONES,
								),
							),
							'audience'     => array(
								'type' => 'string',
								'enum' => Uich_L10n_Languages::AUDIENCES,
							),
							'glossary'     => array( 'type' => 'boolean' ),
							'learn'        => array( 'type' => 'boolean' ),
						),
					),
				)
			);

			register_rest_route(
				$ns,
				'/l10n/ai/test',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'ai_test' ),
					'permission_callback' => $admin,
				)
			);

			register_rest_route(
				$ns,
				'/l10n/estimate',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'estimate' ),
					'permission_callback' => $admin,
					'args'                => array(
						'kind'  => array(
							'type'    => 'string',
							'enum'    => array( 'site', 'retranslate' ),
							'default' => 'site',
						),
						'scope' => $scope,
					),
				)
			);

			// What is left to translate, per language and per page or item ("Translate site").
			register_rest_route(
				$ns,
				'/l10n/remaining',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'remaining' ),
					'permission_callback' => $admin,
					'args'                => array(
						'langs' => $langs,
						'again' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				)
			);

			register_rest_route(
				$ns,
				'/l10n/scan',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'scan' ),
					'permission_callback' => $admin,
					'args'                => array(
						'offset' => $offset,
						'langs'  => $langs,
					),
				)
			);

			register_rest_route(
				$ns,
				'/l10n/retranslate',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'retranslate' ),
					'permission_callback' => array( __CLASS__, 'can_retranslate' ),
					'args'                => array(
						'scope'   => $scope,
						'confirm' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				)
			);

			register_rest_route(
				$ns,
				'/l10n/run',
				array(
					array(
						'methods'             => WP_REST_Server::READABLE,
						'callback'            => array( __CLASS__, 'get_run' ),
						'permission_callback' => $admin,
					),
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( __CLASS__, 'post_run' ),
						'permission_callback' => $admin,
						'args'                => array(
							'action' => array(
								'type'     => 'string',
								'enum'     => array( 'step', 'stop', 'clear' ),
								'required' => true,
							),
						),
					),
				)
			);

			register_rest_route(
				$ns,
				'/l10n/setup',
				array(
					array(
						'methods'             => WP_REST_Server::READABLE,
						'callback'            => array( __CLASS__, 'get_setup' ),
						'permission_callback' => $admin,
					),
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( __CLASS__, 'post_setup' ),
						'permission_callback' => $admin,
						'args'                => array(
							'done'    => array(
								'type' => 'boolean',
								'enum' => array( true ),
							),
							'started' => array(
								'type' => 'boolean',
								'enum' => array( true ),
							),
						),
					),
				)
			);

			register_rest_route(
				$ns,
				'/l10n/pages',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'pages' ),
					'permission_callback' => $admin,
				)
			);
			register_rest_route(
				$ns,
				'/l10n/units',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'units' ),
					'permission_callback' => $admin,
					'args'                => array(
						'lang'     => array(
							'type'    => 'string',
							'pattern' => '^([a-z]{2,3}(-[a-z0-9]{2,8})?)?$',
							'default' => '',
						),
						'state'    => array(
							'type'    => 'string',
							'enum'    => array_merge( array( '', 'all' ), Uich_L10n_Admin_List::STATES ),
							'default' => '',
						),
						'kind'     => array(
							'type'    => 'string',
							'enum'    => array_merge( array( '', 'all' ), array_keys( Uich_L10n_Admin_List::KINDS ) ),
							'default' => '',
						),
						'builder'  => array(
							'type'    => 'string',
							'pattern' => '^[a-z0-9_-]{0,40}$',
							'default' => '',
						),
						'type'     => array(
							'type' => 'string',
							'enum' => Uich_L10n_Units::TYPES,
						),
						'id'       => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						'q'        => array(
							'type'      => 'string',
							'maxLength' => 200,
							'default'   => '',
						),
						'orderby'  => array(
							'type'    => 'string',
							'enum'    => array( 'object', 'updated' ),
							'default' => 'object',
						),
						'page'     => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum'           => 500,
							'default'           => Uich_L10n_Admin_List::PER_PAGE,
							// One page's texts (id) come at once, up to 500; other lists stop at MAX_PAGE.
							'validate_callback' => static function ( $value, $request, $param ) {
								if ( (int) $value > Uich_L10n_Admin_List::MAX_PAGE && empty( $request['id'] ) ) {
									/* translators: %d: largest page size. */
									return new WP_Error( 'rest_invalid_param', sprintf( __( 'per_page must be %d or less.', 'uichemy' ), Uich_L10n_Admin_List::MAX_PAGE ), array( 'status' => 400 ) );
								}
								return rest_validate_request_arg( $value, $request, $param );
							},
						),
					),
				)
			);

			register_rest_route(
				$ns,
				'/l10n/units/bulk',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'bulk' ),
					'permission_callback' => array( __CLASS__, 'can_bulk' ),
					'args'                => array(
						'ids'    => array(
							'type'     => 'array',
							'items'    => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'minItems' => 1,
							'maxItems' => Uich_L10n_Admin_List::MAX_BULK,
							'required' => true,
						),
						'action' => array(
							'type'     => 'string',
							'enum'     => array( 'approve', 'lock', 'retranslate', 'delete' ),
							'required' => true,
						),
					),
				)
			);

			register_rest_route(
				$ns,
				'/l10n/units/(?P<id>\d+)',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'save_unit' ),
					'permission_callback' => array( __CLASS__, 'can_edit_unit' ),
					'args'                => array(
						'value' => array(
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 100000,
						),
					),
				)
			);

			register_rest_route(
				$ns,
				'/l10n/exclude',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'excluded' ),
					'permission_callback' => $admin,
				)
			);

			register_rest_route(
				$ns,
				'/l10n/setup/pages',
				array(
					array(
						'methods'             => WP_REST_Server::READABLE,
						'callback'            => array( __CLASS__, 'setup_pages' ),
						'permission_callback' => $admin,
					),
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( __CLASS__, 'save_setup_pages' ),
						'permission_callback' => $admin,
						'args'                => array(
							'exclude' => array(
								'type'    => 'array',
								'items'   => array( 'type' => 'integer' ),
								'default' => array(),
							),
							'include' => array(
								'type'    => 'array',
								'items'   => array( 'type' => 'integer' ),
								'default' => array(),
							),
							'types'   => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
							'extra'   => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
						),
					),
				)
			);

			register_rest_route(
				$ns,
				'/l10n/exclude/post/(?P<id>\d+)',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'exclude_post' ),
					'permission_callback' => array( __CLASS__, 'can_exclude' ),
					'args'                => array(
						'excluded' => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				)
			);
		}

		/*
		 * ------------------------------------------------------------------
		 * Permissions
		 * ------------------------------------------------------------------
		 */

		/**
		 * Permission check: manage_options (401 logged out, 403 otherwise).
		 *
		 * @return true|WP_Error
		 */
		public static function can_manage() {
			return current_user_can( 'manage_options' ) ? true : self::denied();
		}

		/**
		 * Re-translate: the site or a language needs manage_options; one object its own capability
		 * and the AI permission (Uich_L10n_Admin_Objects::can_ai(): Editors and Administrators, capability uichemy_l10n_ai_translate).
		 *
		 * @param WP_REST_Request $request Request.
		 * @return true|WP_Error
		 */
		public static function can_retranslate( WP_REST_Request $request ) {
			if ( ! is_user_logged_in() ) {
				return self::denied();
			}
			$scope = (array) $request['scope'];
			if ( ! Uich_L10n_Admin_Work::is_object_scope( $scope ) ) {
				return current_user_can( 'manage_options' ) ? true : self::denied();
			}
			$id = isset( $scope['id'] ) ? (int) $scope['id'] : 0;
			if ( ! Uich_L10n_Admin_Objects::can_ai( (string) $scope['type'], $id ) ) {
				return self::denied();
			}
			return Uich_L10n_Admin_Objects::can_edit( (string) $scope['type'], $id );
		}

		/**
		 * One row: its object's capability.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return true|WP_Error
		 */
		public static function can_edit_unit( WP_REST_Request $request ) {
			if ( ! is_user_logged_in() ) {
				return self::denied();
			}
			if ( ! Uich_L10n_Schema::ready() ) {
				return current_user_can( 'manage_options' ) ? true : self::denied();
			}
			$row = Uich_L10n_Admin_List::row( (int) $request['id'] );
			if ( is_wp_error( $row ) ) {
				// Say "not found" only to people who could edit some content.
				return current_user_can( 'edit_posts' ) ? $row : self::denied();
			}
			return Uich_L10n_Admin_List::object_cap( $row['object_type'], (int) $row['object_id'] );
		}

		/**
		 * Bulk: people who can edit content; each row is checked in the callback.
		 *
		 * @return true|WP_Error
		 */
		public static function can_bulk() {
			return current_user_can( 'edit_posts' ) ? true : self::denied();
		}

		/**
		 * "Don't translate this page": edit_post on the source.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return true|WP_Error
		 */
		public static function can_exclude( WP_REST_Request $request ) {
			if ( ! is_user_logged_in() ) {
				return self::denied();
			}
			$id     = (int) $request['id'];
			$source = $id;
			if ( ! get_post( $source ) ) {
				return current_user_can( 'edit_posts' ) ? Uich_L10n_Admin_Objects::error( 'uich_l10n_not_found', __( 'Page not found.', 'uichemy' ), 404 ) : self::denied();
			}
			return current_user_can( 'edit_post', $source ) ? true : self::denied();
		}

		/*
		 * ------------------------------------------------------------------
		 * Handlers
		 * ------------------------------------------------------------------
		 */

		/**
		 * GET /l10n/style.
		 *
		 * @return WP_REST_Response
		 */
		public static function get_style() {
			return rest_ensure_response( Uich_L10n_Admin_Work::style() );
		}

		/**
		 * POST /l10n/style.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function save_style( WP_REST_Request $request ) {
			return rest_ensure_response( Uich_L10n_Admin_Work::save_style( self::sent( $request, array( 'description', 'instructions', 'audience_text', 'tone', 'audience', 'glossary', 'learn' ) ) ) );
		}

		/**
		 * POST /l10n/ai/test.
		 *
		 * @return WP_REST_Response
		 */
		public static function ai_test() {
			return rest_ensure_response( Uich_L10n_Admin_Work::ai_test() );
		}

		/**
		 * POST /l10n/estimate.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function estimate( WP_REST_Request $request ) {
			$inactive = Uich_L10n_Rest::inactive();
			if ( $inactive ) {
				return $inactive;
			}
			$scope = Uich_L10n_Admin_Work::scope( $request['scope'] );
			if ( is_wp_error( $scope ) ) {
				return $scope;
			}
			return rest_ensure_response( Uich_L10n_Admin_Work::estimate( (string) $request['kind'], $scope ) );
		}

		/**
		 * GET /l10n/remaining.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function remaining( WP_REST_Request $request ) {
			$inactive = Uich_L10n_Rest::inactive();
			if ( $inactive ) {
				return $inactive;
			}
			$langs = Uich_L10n_Admin_Objects::langs( array_map( 'strval', (array) $request['langs'] ), false );
			if ( is_wp_error( $langs ) ) {
				return $langs;
			}
			return rest_ensure_response( Uich_L10n_Admin_Work::left_to_translate( $langs, (bool) $request['again'] ) );
		}

		/**
		 * POST /l10n/scan.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function scan( WP_REST_Request $request ) {
			$inactive = Uich_L10n_Rest::inactive();
			if ( $inactive ) {
				return $inactive;
			}
			return rest_ensure_response( Uich_L10n_Admin_Service::scan( (int) $request['offset'], (array) $request['langs'] ) );
		}

		/**
		 * POST /l10n/retranslate.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function retranslate( WP_REST_Request $request ) {
			$inactive = Uich_L10n_Rest::inactive();
			if ( $inactive ) {
				return $inactive;
			}
			$scope = Uich_L10n_Admin_Work::scope( $request['scope'] );
			if ( is_wp_error( $scope ) ) {
				return $scope;
			}
			return rest_ensure_response( Uich_L10n_Admin_Work::retranslate( $scope, (bool) $request['confirm'] ) );
		}

		/**
		 * GET /l10n/run.
		 *
		 * @return WP_REST_Response
		 */
		public static function get_run() {
			return rest_ensure_response( Uich_L10n_Admin_Work::run() );
		}

		/**
		 * POST /l10n/run { action: step | stop | clear }. "stop" ends the run now
		 * ("Stop this run"); "clear" forgets it without a note.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function post_run( WP_REST_Request $request ) {
			$inactive = Uich_L10n_Rest::inactive();
			if ( $inactive ) {
				return $inactive;
			}
			if ( 'stop' === $request['action'] ) {
				return rest_ensure_response( Uich_L10n_Admin_Work::stop() );
			}
			if ( 'clear' === $request['action'] ) {
				Uich_L10n_Runs::clear();
				return rest_ensure_response( Uich_L10n_Admin_Work::run() );
			}
			return rest_ensure_response( Uich_L10n_Admin_Work::step() );
		}

		/**
		 * GET /l10n/setup.
		 *
		 * @return WP_REST_Response
		 */
		public static function get_setup() {
			return rest_ensure_response( Uich_L10n_Admin_Work::setup() );
		}

		/**
		 * POST /l10n/setup { done: true } (finished or skipped) or { started: true } (the
		 * wizard opened: the site is not set up before its last step).
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function post_setup( WP_REST_Request $request ) {
			if ( true === $request->get_param( 'done' ) ) {
				return rest_ensure_response( Uich_L10n_Admin_Work::finish_setup() );
			}
			if ( true === $request->get_param( 'started' ) ) {
				return rest_ensure_response( Uich_L10n_Admin_Work::start_setup() );
			}
			return new WP_Error( 'rest_missing_callback_param', __( 'Send done or started.', 'uichemy' ), array( 'status' => 400 ) );
		}

		/**
		 * GET /l10n/units.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function units( WP_REST_Request $request ) {
			$inactive = Uich_L10n_Rest::inactive();
			if ( $inactive ) {
				return $inactive;
			}
			$args = array();
			foreach ( array( 'lang', 'state', 'kind', 'builder', 'type', 'id', 'q', 'orderby', 'page', 'per_page' ) as $key ) {
				if ( null !== $request[ $key ] ) {
					$args[ $key ] = $request[ $key ];
				}
			}
			$out = Uich_L10n_Admin_List::query( $args );
			if ( ! is_wp_error( $out ) && 'post' === $request['type'] && (int) $request['id'] > 0 ) {
				$out['object'] = Uich_L10n_Admin_List::page_info( (int) $request['id'], (string) $request['lang'] ); // The page the list is narrowed to.
				if ( in_array( (string) get_post_type( (int) $request['id'] ), array( 'product', 'attachment', 'nav_menu_item' ), true ) ) {
					$out['shown'] = 0; // A product or another item: its own texts only.
				} else {
					$out = Uich_L10n_Admin_List::with_shown_items( $out, $args ); // And what the page's loops show.
				}
			} elseif ( ! is_wp_error( $out ) && 'term' === $request['type'] && (int) $request['id'] > 0 ) {
				// A category or tag the list is narrowed to (from a builder's loop): its name and kind.
				$term = get_term( (int) $request['id'] );
				if ( $term instanceof WP_Term ) {
					$tax           = get_taxonomy( $term->taxonomy );
					$out['object'] = array(
						'type'          => 'term',
						'id'            => (int) $term->term_id,
						'title'         => (string) $term->name,
						'kind'          => $tax ? (string) $tax->labels->singular_name : (string) $term->taxonomy,
						'builder'       => '',
						'builder_label' => '',
						'edit_in'       => current_user_can( 'edit_term', (int) $term->term_id ) ? (string) get_edit_term_link( (int) $term->term_id, $term->taxonomy ) : '',
					);
				}
			}
			if ( ! is_wp_error( $out ) && 1 === (int) $request['page'] ) {
				$out['kinds']    = Uich_L10n_Admin_List::kinds_in_use();
				$out['builders'] = Uich_L10n_Admin_List::builders();
			}
			return rest_ensure_response( $out );
		}

		/**
		 * GET /l10n/pages: the pages with translations, for the list's page picker.
		 *
		 * @return WP_REST_Response|WP_Error
		 */
		public static function pages() {
			$inactive = Uich_L10n_Rest::inactive();
			if ( $inactive ) {
				return $inactive;
			}
			return rest_ensure_response( array( 'pages' => Uich_L10n_Admin_List::pages() ) );
		}

		/**
		 * POST /l10n/units/{id}.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function save_unit( WP_REST_Request $request ) {
			$inactive = Uich_L10n_Rest::inactive();
			if ( $inactive ) {
				return $inactive;
			}
			return rest_ensure_response( Uich_L10n_Admin_List::save( (int) $request['id'], (string) $request['value'] ) );
		}

		/**
		 * POST /l10n/units/bulk.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function bulk( WP_REST_Request $request ) {
			$inactive = Uich_L10n_Rest::inactive();
			if ( $inactive ) {
				return $inactive;
			}
			return rest_ensure_response( Uich_L10n_Admin_List::bulk( (array) $request['ids'], (string) $request['action'] ) );
		}

		/**
		 * GET /l10n/exclude.
		 *
		 * @return WP_REST_Response
		 */
		public static function excluded() {
			return rest_ensure_response(
				array(
					'posts' => Uich_L10n_Admin_List::excluded_posts(),
					'paths' => Uich_L10n_Exclusions::paths(),
					'mode'  => Uich_L10n_Exclusions::mode(),
				)
			);
		}

		/**
		 * GET /l10n/setup/pages: the setup wizard's "Which pages to translate".
		 *
		 * @return WP_REST_Response|WP_Error
		 */
		public static function setup_pages() {
			$inactive = Uich_L10n_Rest::inactive();
			if ( $inactive ) {
				return $inactive;
			}
			return rest_ensure_response( Uich_L10n_Admin_List::setup_pages() );
		}

		/**
		 * POST /l10n/setup/pages { exclude: ids, include: ids, types?: post types to translate }.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function save_setup_pages( WP_REST_Request $request ) {
			$inactive = Uich_L10n_Rest::inactive();
			if ( $inactive ) {
				return $inactive;
			}
			return rest_ensure_response( Uich_L10n_Admin_List::save_setup_pages( (array) $request['exclude'], (array) $request['include'], null === $request['types'] ? null : (array) $request['types'], null === $request['extra'] ? null : (array) $request['extra'] ) );
		}

		/**
		 * POST /l10n/exclude/post/{id}.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function exclude_post( WP_REST_Request $request ) {
			$inactive = Uich_L10n_Rest::inactive();
			if ( $inactive ) {
				return $inactive;
			}
			return rest_ensure_response( Uich_L10n_Admin_List::exclude_post( (int) $request['id'], (bool) $request['excluded'] ) );
		}

		/*
		 * ------------------------------------------------------------------
		 * Helpers
		 * ------------------------------------------------------------------
		 */

		/**
		 * The keys the client actually sent (validated by the route schema).
		 *
		 * @param WP_REST_Request $request Request.
		 * @param string[]        $keys    Keys.
		 * @return array
		 */
		private static function sent( WP_REST_Request $request, array $keys ) {
			$body = $request->get_json_params();
			if ( ! is_array( $body ) ) {
				$body = $request->get_body_params();
			}
			$out = array();
			foreach ( $keys as $key ) {
				if ( is_array( $body ) && array_key_exists( $key, $body ) ) {
					$out[ $key ] = $request[ $key ];
				}
			}
			return $out;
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
