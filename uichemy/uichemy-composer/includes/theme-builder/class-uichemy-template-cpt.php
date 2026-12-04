<?php
/**
 * UiChemy_Template_CPT — the native Theme Builder template post type.
 *
 * Registers the `uichemy_template` custom post type (edited with Elementor, so
 * a Composer widget can live inside it) plus the three meta keys that describe a
 * template: its location type, its display conditions, and its active status.
 *
 * This is the storage layer only. The display-conditions resolver and the
 * front-end location rendering live in sibling classes and are wired later.
 *
 * @package UiChemy
 * @subpackage UiChemy/theme-builder
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'UiChemy_Template_CPT' ) ) {

	/**
	 * Registers the uichemy_template post type and its meta.
	 */
	class UiChemy_Template_CPT {

		/**
		 * Post type slug.
		 */
		const POST_TYPE = 'uichemy_template';

		/**
		 * Meta key: template location type (one of self::TYPES).
		 */
		const META_TYPE = '_uichemy_tpl_type';

		/**
		 * Meta key: display-conditions rule set (array).
		 */
		const META_CONDITIONS = '_uichemy_tpl_conditions';

		/**
		 * Meta key: active|inactive.
		 */
		const META_STATUS = '_uichemy_tpl_status';

		/**
		 * Meta key: which editor authors + renders the template (elementor|gutenberg).
		 * A Composer Builder template stores 'gutenberg' here and is recognised
		 * by the builder's own flag instead — see editor_for().
		 */
		const META_EDITOR = '_uichemy_tpl_editor';

		/**
		 * Meta key: the context a single/archive/search template targets. Form:
		 *   'any'                    — any singular / archive / search (fallback)
		 *   'front'                  — the front page (single)
		 *   'blog' | 'author' | 'date' — special archives
		 *   'pt:{post_type}'         — a specific post type (single, search)
		 *   'tax:{taxonomy}'         — a specific taxonomy archive
		 * Absent meta means 'any' (back-compat: pre-targeting templates were global).
		 */
		const META_TARGET = '_uichemy_tpl_target';

		/**
		 * Supported template location types.
		 *
		 * Full-page types (single, archive, single_product, product_archive,
		 * order_received, search, error_404) swap the whole page via
		 * template_include; header / footer are injected at the theme's
		 * header/footer locations. The `*_product` / `product_*` /
		 * `order_received` types only render when WooCommerce is active.
		 *
		 * order_received is the thank-you view, and it is the one WooCommerce
		 * endpoint UiChemy will take over. Cart, checkout and my-account stay
		 * off-limits (see UiChemy_Template_Render::is_protected_singular()) because
		 * the purchase flow lives there; by the time the customer reaches
		 * order-received the order exists and the money is taken, so there is no
		 * flow left to break. What DOES still live there is the `woocommerce_thankyou`
		 * hook - bank-transfer instructions, conversion pixels, some gateways'
		 * finalisation - so a template for this type should include the
		 * <uichemy-woo-thankyou /> tag, which fires it.
		 */
		const TYPES = array( 'header', 'footer', 'single', 'archive', 'single_product', 'product_archive', 'order_received', 'search', 'error_404' );

		/**
		 * The subset of TYPES available in the Free build. The remaining five
		 * (archive, single_product, product_archive, order_received, search) are
		 * UiChemy Pro.
		 *
		 * Note this gates CREATION and LISTING only — a template already stored for
		 * a Pro type keeps its post and meta untouched when Pro goes away, it simply
		 * stops being offered and stops resolving. Nothing is ever deleted, so
		 * reactivating Pro brings every template straight back.
		 */
		const FREE_TYPES = array( 'header', 'footer', 'single', 'error_404' );

		/**
		 * Template types the current build may use — all of TYPES in Pro, only
		 * FREE_TYPES in Free. Every validation and listing path goes through here,
		 * so a crafted REST/ajax request cannot create a Pro type in the Free build.
		 *
		 * @return string[]
		 */
		public static function allowed_types() {
			return uichemy_is_pro() ? self::TYPES : self::FREE_TYPES;
		}

		/**
		 * Whether a type exists at all, regardless of build. Used where we must
		 * recognise a stored Pro-type template in Free (e.g. to leave it alone)
		 * rather than treat it as corrupt data.
		 *
		 * @param string $type Location type.
		 * @return bool
		 */
		public static function is_known_type( $type ) {
			return in_array( (string) $type, self::TYPES, true );
		}

		/**
		 * Register the post type and meta on `init`.
		 *
		 * @return void
		 */
		public static function register() {
			$labels = array(
				'name'          => _x( 'Templates', 'post type general name', 'uichemy' ),
				'singular_name' => _x( 'Template', 'post type singular name', 'uichemy' ),
				'menu_name'     => _x( 'Theme Builder', 'admin menu', 'uichemy' ),
				'add_new'       => __( 'Add New', 'uichemy' ),
				'add_new_item'  => __( 'Add New Template', 'uichemy' ),
				'edit_item'     => __( 'Edit Template', 'uichemy' ),
				'new_item'      => __( 'New Template', 'uichemy' ),
				'view_item'     => __( 'View Template', 'uichemy' ),
				'search_items'  => __( 'Search Templates', 'uichemy' ),
			);

			register_post_type(
				self::POST_TYPE,
				array(
					'labels'              => $labels,
					// Not a public content type: no front-end single URL of its
					// own, hidden from search and nav menus. `publicly_queryable`
					// stays true so Elementor's editor preview iframe (which loads
					// the post via a query arg) can resolve it.
					'public'              => false,
					'publicly_queryable'  => true,
					'exclude_from_search' => true,
					'show_in_nav_menus'   => false,
					'show_ui'             => true,
					'show_in_menu'        => false,
					'show_in_admin_bar'   => false,
					// REST support is required for the block (Gutenberg) editor to
					// load for this post type — Gutenberg-authored templates need it.
					'show_in_rest'        => true,
					'hierarchical'        => false,
					'rewrite'             => false,
					'query_var'           => false,
					'can_export'          => true,
					// Its own capabilities, all the template capability: a template
					// renders on every page it is assigned to, so core REST and the
					// block editor must not open it to anyone with edit_others_posts.
					'capability_type'     => array( 'uichemy_template', 'uichemy_templates' ),
					'capabilities'        => self::capabilities(),
					'map_meta_cap'        => true,
					// 'elementor' is the ONLY support Elementor checks to allow
					// editing a post type on its canvas (see Utils::is_post_type_support).
					'supports'            => array( 'title', 'editor', 'elementor', 'author', 'custom-fields', 'thumbnail' ),
				)
			);

			self::register_meta();
			add_filter( 'wp_robots', array( __CLASS__, 'robots' ) );
			add_filter( 'aioseo_sitemap_exclude_posts', array( __CLASS__, 'sitemap_exclude' ) );

			// Templates render only where their own location, status and conditions
			// put them. Their own URL, feed and core REST route are for the people
			// who build them (editor canvases, previews, the block editor).
			add_filter( 'posts_pre_query', array( __CLASS__, 'limit_direct_query' ), 10, 2 );
			add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'limit_rest_read' ), 10, 3 );
		}

		/**
		 * Whether the current user builds templates (the template capability).
		 *
		 * @param int $post_id Optional template ID, for the per-post check.
		 * @return bool
		 */
		public static function current_user_can_build( $post_id = 0 ) {
			if ( $post_id ) {
				return current_user_can( 'edit_post', (int) $post_id );
			}
			$object = get_post_type_object( self::POST_TYPE );
			return $object && current_user_can( $object->cap->edit_posts );
		}

		/**
		 * posts_pre_query: a front-end main query for templates - a template's own
		 * URL, a listing of the post type, or its feed - finds nothing for someone
		 * who cannot build templates, so it answers 404 like any missing post.
		 * Queries the site runs itself (resolving and rendering templates) are
		 * not main queries and are left alone.
		 *
		 * @param array|null $posts Posts, or null to run the query.
		 * @param WP_Query   $query Query.
		 * @return array|null
		 */
		public static function limit_direct_query( $posts, $query ) {
			if ( null !== $posts || is_admin() || ! $query instanceof WP_Query || ! $query->is_main_query() ) {
				return $posts;
			}
			if ( ! in_array( self::POST_TYPE, (array) $query->get( 'post_type' ), true ) ) {
				return $posts;
			}
			if ( self::current_user_can_build() ) {
				return $posts;
			}
			return array();
		}

		/**
		 * rest_request_before_callbacks: the core REST route of the template post
		 * type (wp/v2/<rest_base>, its items and sub-routes) is answered only for
		 * someone who can build templates.
		 *
		 * @param mixed           $response Response so far.
		 * @param array           $handler  Route handler.
		 * @param WP_REST_Request $request  Request.
		 * @return mixed
		 */
		public static function limit_rest_read( $response, $handler, $request ) {
			if ( is_wp_error( $response ) || ! $request instanceof WP_REST_Request ) {
				return $response;
			}
			$object = get_post_type_object( self::POST_TYPE );
			if ( ! $object ) {
				return $response;
			}
			$base      = ! empty( $object->rest_base ) && is_string( $object->rest_base ) ? $object->rest_base : self::POST_TYPE;
			$namespace = ! empty( $object->rest_namespace ) && is_string( $object->rest_namespace ) ? $object->rest_namespace : 'wp/v2';
			if ( ! preg_match( '#^/' . preg_quote( trim( $namespace, '/' ) . '/' . $base, '#' ) . '(?:/(\d+))?(?:/|$)#i', (string) $request->get_route(), $m ) ) {
				return $response;
			}
			$id = isset( $m[1] ) ? (int) $m[1] : 0;
			if ( self::current_user_can_build( $id ) ) {
				return $response;
			}
			return new WP_Error(
				'rest_forbidden',
				__( 'Sorry, you are not allowed to do that.', 'uichemy' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		/**
		 * `aioseo_sitemap_exclude_posts` (post IDs): templates are never in an SEO plugin's
		 * sitemap (QA TB-44; All in One SEO listed them as a sitemap of their own).
		 *
		 * @param mixed $ids Post IDs.
		 * @return mixed
		 */
		public static function sitemap_exclude( $ids ) {
			if ( ! is_array( $ids ) ) {
				return $ids;
			}
			$tpl = get_posts(
				array(
					'post_type'      => self::POST_TYPE,
					'post_status'    => 'any',
					'posts_per_page' => 1000,
					'fields'         => 'ids',
					'no_found_rows'  => true,
				)
			);
			return array_values( array_unique( array_merge( $ids, array_map( 'intval', $tpl ) ) ) );
		}

		/**
		 * `wp_robots`: a template opened at its query address (`?post_type=uichemy_template&p=ID`,
		 * kept queryable for the editor preview) is never indexed (QA TB-44).
		 *
		 * @param array $robots Directives.
		 * @return array
		 */
		public static function robots( $robots ) {
			if ( is_singular( self::POST_TYPE ) ) {
				$robots            = is_array( $robots ) ? $robots : array();
				$robots['noindex'] = true;
				$robots['follow']  = true;
				unset( $robots['index'] );
			}
			return $robots;
		}

		/**
		 * Primitive capabilities for the template post type.
		 *
		 * Every write maps to the capability the Theme Builder and the Composer
		 * Builder already ask for (Uich_CB_Policy::template_capability(), filter
		 * `uich_cb/template_capability`), so core REST, the block editor and
		 * Elementor agree with them about who may change a template.
		 *
		 * @return array
		 */
		private static function capabilities() {
			/** This filter is documented in composer-builder/includes/security/class-uich-cb-policy.php */
			$cap = (string) apply_filters( 'uich_cb/template_capability', 'manage_options' );

			return array(
				'read'                   => 'read',
				'create_posts'           => $cap,
				'edit_posts'             => $cap,
				'edit_others_posts'      => $cap,
				'edit_private_posts'     => $cap,
				'edit_published_posts'   => $cap,
				'publish_posts'          => $cap,
				'read_private_posts'     => $cap,
				'delete_posts'           => $cap,
				'delete_private_posts'   => $cap,
				'delete_published_posts' => $cap,
				'delete_others_posts'    => $cap,
			);
		}

		/**
		 * Register the template meta keys.
		 *
		 * All three are single values, editable only by users who can manage
		 * options, and kept out of REST (the Theme Builder UI reads/writes them
		 * through its own capability-checked endpoints, not the public meta API).
		 *
		 * @return void
		 */
		private static function register_meta() {
			$auth = static function () {
				return current_user_can( 'manage_options' );
			};

			register_post_meta(
				self::POST_TYPE,
				self::META_TYPE,
				array(
					'type'          => 'string',
					'single'        => true,
					'show_in_rest'  => false,
					'auth_callback' => $auth,
				)
			);

			register_post_meta(
				self::POST_TYPE,
				self::META_STATUS,
				array(
					'type'          => 'string',
					'single'        => true,
					'show_in_rest'  => false,
					'auth_callback' => $auth,
				)
			);

			register_post_meta(
				self::POST_TYPE,
				self::META_EDITOR,
				array(
					'type'          => 'string',
					'single'        => true,
					'show_in_rest'  => false,
					'auth_callback' => $auth,
				)
			);

			register_post_meta(
				self::POST_TYPE,
				self::META_TARGET,
				array(
					'type'          => 'string',
					'single'        => true,
					'show_in_rest'  => false,
					'auth_callback' => $auth,
				)
			);

			// Conditions are an array; register without a scalar type so WP does
			// not coerce them, and keep them out of REST.
			register_post_meta(
				self::POST_TYPE,
				self::META_CONDITIONS,
				array(
					'single'        => true,
					'show_in_rest'  => false,
					'auth_callback' => $auth,
				)
			);
		}

		/**
		 * Whether the given string is a template type this build may use. Free
		 * rejects the four Pro-only types here, which is what stops a crafted
		 * request from creating one (the locked UI cards are cosmetic).
		 *
		 * @param string $type Candidate type.
		 * @return bool
		 */
		public static function is_valid_type( $type ) {
			return in_array( (string) $type, self::allowed_types(), true );
		}

		/**
		 * The editor a template uses. Absent meta means it predates the editor
		 * flag and was authored in Elementor, so that is the back-compat default.
		 *
		 * @param int $post_id Template post ID.
		 * @return string 'gutenberg' | 'elementor' | 'bricks' | 'composer'
		 */
		public static function editor_for( $post_id ) {
			// Elementor builder data is authoritative when present. A template
			// built or rebuilt in Elementor carries _elementor_edit_mode='builder'
			// and a non-empty _elementor_data; it must render through Elementor
			// even if a stale META_EDITOR still reads 'gutenberg' — e.g. a template
			// first created as Gutenberg (seeding post_content), then rebuilt in
			// Elementor. Elementor's own save does not touch UiChemy's META_EDITOR,
			// so without this the render would route to the stale, class-stripped
			// post_content and drop the widget's classes + CSS (unstyled output).
			if ( 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true ) ) {
				$data = get_post_meta( $post_id, '_elementor_data', true );
				if ( ! empty( $data ) && '[]' !== trim( (string) $data ) ) {
					return 'elementor';
				}
			}

			// Same reasoning as the Elementor branch above, for Bricks: real
			// stored content beats a stale META_EDITOR, because a rebuild in
			// another builder never updates UiChemy's own meta.
			if ( class_exists( 'UiChemy_Builder_Registry' ) ) {
				$detected = UiChemy_Builder_Registry::detect_post_builder( $post_id );
				if ( 'bricks' === $detected ) {
					return 'bricks';
				}
			}

			// The Composer Builder. It keeps its templates in this CPT but does
			// not own META_EDITOR — its own flag (set when a template is created
			// for it, opened in it or saved from it) says whose template it is.
			// Below the Elementor and Bricks checks for the same reason those
			// beat META_EDITOR: real builder data wins. Only when the builder is
			// loaded; without it the template falls back to its stored editor
			// ('gutenberg'), whose post_content is the builder's rendered mirror.
			if ( class_exists( 'Uich_CB_Content' ) && Uich_CB_Content::is_enabled( $post_id ) ) {
				return 'composer';
			}

			$stored = (string) get_post_meta( $post_id, self::META_EDITOR, true );

			return in_array( $stored, array( 'gutenberg', 'bricks' ), true ) ? $stored : 'elementor';
		}

		/**
		 * The URL that opens a template in the editor it was actually built in.
		 *
		 * The one answer to "where does Edit go" for the admin bar, the dashboard
		 * grid and the REST payload, which each used to spell it themselves.
		 *
		 * Follows editor_for(), so a Composer Builder template opens in the
		 * builder rather than in Elementor (its back-compat default, which is
		 * where every Edit link sent one before the builder was recognised).
		 *
		 * @param int $post_id Template post ID.
		 * @return string
		 */
		public static function edit_url_for( $post_id ) {
			$post_id = (int) $post_id;
			$editor  = self::editor_for( $post_id );

			// editor_for() only answers 'composer' while the builder is loaded.
			if ( 'composer' === $editor ) {
				// Builder turned off in Settings: no Edit link (the template still renders).
				if ( function_exists( 'uich_cb_builder_enabled' ) && ! uich_cb_builder_enabled() ) {
					return '';
				}
				return Uich_CB_Content::edit_url( $post_id );
			}

			// A Bricks template opens in the Bricks builder on its own URL.
			if ( 'bricks' === $editor ) {
				$permalink = get_permalink( $post_id );
				return $permalink ? add_query_arg( 'bricks', 'run', $permalink ) : '';
			}

			return add_query_arg(
				array(
					'post'   => $post_id,
					'action' => 'gutenberg' === $editor ? 'edit' : 'elementor',
				),
				admin_url( 'post.php' )
			);
		}

		/**
		 * The context a template targets. Absent meta = 'any' (back-compat).
		 *
		 * @param int $post_id Template post ID.
		 * @return string One of the META_TARGET forms.
		 */
		public static function target_for( $post_id ) {
			$target = get_post_meta( $post_id, self::META_TARGET, true );
			return ( is_string( $target ) && '' !== $target ) ? $target : 'any';
		}

		/**
		 * Map a template type to the semantic HTML tag its outer container uses.
		 *
		 * @param string $type Template type.
		 * @return string header|footer|div
		 */
		public static function container_tag_for_type( $type ) {
			if ( 'header' === $type ) {
				return 'header';
			}
			if ( 'footer' === $type ) {
				return 'footer';
			}
			return 'div';
		}
	}
}
