<?php
/**
 * UiChemy Multilingual: the entry points to a page's translations and the page tools.
 *
 * A translation is edited on the page itself with the UiChemy editor ("Edit with UiChemy",
 * `?uich_compose=1`) opened on the page's address in that language: what is changed there is
 * saved as that language's translation (Uich_L10n_Editor_Lang, front editor routes).
 *
 * Entry points ("Edit in French"), each opening a language's address of the page with `?uich_compose=1`
 * (the lists of pages and posts have none: their Languages column links each language):
 *   - the toolbar on the post edit screen (classic and block editor) and an "Edit in …" item per
 *     language in the block editor's Options menu (assets/l10n/live-entry.js, plain JS, no build).
 * On the site, the toolbar's language menu (front_menu()) shows the page in each language: the
 * original first, then every language by name. With the UiChemy editor open, it stays open there.
 *
 * Routes (namespace uichemy/v1, cookie auth + X-WP-Nonce, IDs and text only, responses `no-store`):
 *   POST /l10n/live/reset  { type, id, lang, key }  a person's text back to the original: the unit
 *        goes back to `pending` with no value (Uich_L10n_Units::release()), the page shows the source
 *        text, and the object is queued so translation memory or the engine translates it again.
 *        Permission: Uich_L10n_Live_Edit::permission() (the object's own edit capability).
 *   GET  /l10n/live/page   { id, lang }  the page panel: address (slug unit), SEO and social units,
 *        whether the page is shown in that language (and why), text counts by state, and the
 *        language's own sharing image.
 *   POST /l10n/live/page   { id, lang, live?: on|off|auto, share_image?: attachment ID (0 = the
 *        original's) }  "Show this page in {language}" (Uich_L10n_Overlay_Posts::set_live(), which
 *        tells page caches) and its sharing image (set_image(), printed by Uich_L10n_Overlay_Seo). Pages only.
 *   GET  /l10n/live/links  { lang, search }  up to 20 published pages of the site with their
 *        address and title in that language (link suggestions). Permission: edit_posts.
 * Address and SEO texts are saved through the Translations route (`POST /l10n/object/post/{id}`,
 * Uich_L10n_Admin_Objects::set_units()): a new address fires `uichemy/l10n/slug_changed`, so the
 * old address answers with a 301, and page caches are told about both addresses.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Live_Tools' ) ) {

	/**
	 * Entry points and page tools of the live editor.
	 */
	class Uich_L10n_Live_Tools {

		/**
		 * Routes (namespace uichemy/v1).
		 */
		const ROUTE_RESET = '/l10n/live/reset';
		const ROUTE_PAGE  = '/l10n/live/page';
		const ROUTE_LINKS = '/l10n/live/links';

		/**
		 * Link suggestions per answer.
		 */
		const LINKS_MAX = 20;

		/**
		 * SEO and social units a page panel offers (key suffix => label key).
		 */
		const SEO = array( 'title', 'description', 'social_title', 'social_description' );

		/**
		 * Opens the UiChemy editor on a page (UiChemy_Composer_Enqueue::COMPOSE_ARG).
		 */
		const EDIT_ARG = 'uich_compose';

		/**
		 * The toolbar's language menu (front end).
		 */
		const MENU_ID = 'uich-l10n-lang';

		/**
		 * Per-language sharing images of a post: { lang: attachment ID } (Uich_L10n_Overlay_Seo
		 * prints them; removed with the module's other `_uich_l10n_` meta on uninstall).
		 */
		const IMAGE_META = '_uich_l10n_share_image';

		/**
		 * A post's own search and social texts per language, for a page whose original has none of
		 * its own (search reads them from the page): { lang: { title?, description?, social_title?,
		 * social_description? } }.
		 * Printed by Uich_L10n_Overlay_Seo; removed with the module's other `_uich_l10n_` meta.
		 */
		const SEO_META = '_uich_l10n_seo';

		/**
		 * Longest own search title or description kept (characters).
		 */
		const SEO_MAX = 320;

		/**
		 * The search and social texts a language can have of its own (when the original has none).
		 */
		const OWN_FIELDS = array( 'title', 'description', 'social_title', 'social_description' );

		/**
		 * Hook in.
		 *
		 * @return void
		 */
		public static function init() {
			add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
			if ( is_admin() ) {
				add_action( 'admin_bar_menu', array( __CLASS__, 'admin_toolbar' ), 90 );
				add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'editor_script' ) );
			} else {
				add_action( 'admin_bar_menu', array( __CLASS__, 'front_menu' ), 90 );
				add_action( 'admin_bar_menu', array( __CLASS__, 'edit_links_lang' ), 9999 );
				add_filter( 'elementor/frontend/admin_bar/settings', array( __CLASS__, 'elementor_links_lang' ), 600 );
				add_action( 'wp_enqueue_scripts', array( __CLASS__, 'front_menu_style' ), 20 );
			}
		}

		/*
		-------------------------------------------------------------------
		 * Entry points.
		 * -----------------------------------------------------------------
		 */

		/**
		 * Whether a post opens in the live editor for the current user: published, viewable,
		 * translated (a page type or a product), and editable by them.
		 *
		 * @param WP_Post|int $post Post.
		 * @return bool
		 */
		public static function can_open( $post ) {
			$post = get_post( $post );
			return $post instanceof WP_Post && 'publish' === $post->post_status && is_post_type_viewable( $post->post_type )
				&& Uich_L10n_Overrides::supports( $post ) && current_user_can( 'edit_post', (int) $post->ID );
		}

		/**
		 * The UiChemy editor on a post's address in a language (`?uich_compose=1`): what is
		 * changed there is saved as that language's translation.
		 *
		 * @param int    $post_id Post ID.
		 * @param string $lang    Language code.
		 * @return string
		 */
		public static function edit_url( $post_id, $lang ) {
			$url = self::address( (int) $post_id, (string) $lang );
			return '' === $url ? '' : add_query_arg( self::edit_arg(), '1', $url );
		}

		/**
		 * The query argument that opens the UiChemy editor on a page.
		 *
		 * @return string
		 */
		public static function edit_arg() {
			return class_exists( 'UiChemy_Composer_Enqueue' ) && defined( 'UiChemy_Composer_Enqueue::COMPOSE_ARG' ) ? (string) UiChemy_Composer_Enqueue::COMPOSE_ARG : self::EDIT_ARG;
		}

		/**
		 * A post's address in a language (a product's own slug there too).
		 *
		 * @param int    $post_id Post ID.
		 * @param string $lang    Language code.
		 * @return string
		 */
		public static function address( $post_id, $lang ) {
			$url  = (string) Uich_L10n_Links_Filter::permalink_in( (int) $post_id, (string) $lang );
			$post = get_post( (int) $post_id );
			if ( '' !== $url && $post instanceof WP_Post && 'product' === $post->post_type && ! Uich_L10n_Languages::is_default( (string) $lang ) && is_callable( array( 'Uich_L10n_Woo_Routing', 'product_link_in' ) ) ) {
				$url = (string) Uich_L10n_Woo_Routing::product_link_in( $url, $post, (string) $lang ); // The product's own slug there.
			}
			return $url;
		}

		/**
		 * "Edit in {language}" for every enabled secondary language: { code, label, url }.
		 *
		 * @param callable $url_of Language code => address.
		 * @return array[]
		 */
		public static function items( $url_of ) {
			$out = array();
			foreach ( Uich_L10n_Languages::secondary() as $code => $lang ) {
				$url = (string) call_user_func( $url_of, (string) $code );
				if ( '' === $url ) {
					continue;
				}
				$out[] = array(
					'code'  => (string) $code,
					/* translators: %s: language name, e.g. French. */
					'label' => sprintf( _x( 'Edit in %s', 'language name', 'uichemy' ), (string) $lang['name'] ),
					'url'   => $url,
				);
			}
			return $out;
		}

		/**
		 * `admin_bar_menu` (90) on the site: the page's language, and the page in every other one.
		 * The original language comes first, then each language by its name; picking one opens
		 * this page there. The UiChemy editor, when open, stays open (its choice is kept per user),
		 * and edits made there are saved in the language shown.
		 *
		 * @param WP_Admin_Bar $bar Toolbar.
		 * @return void
		 */
		public static function front_menu( $bar ) {
			if ( ! $bar instanceof WP_Admin_Bar || ! is_user_logged_in() || is_admin() || ! Uich_L10n_Languages::secondary() ) {
				return;
			}
			if ( is_feed() || is_embed() || ! class_exists( 'Uich_L10n_Links_Filter' ) || ! class_exists( 'Uich_L10n_Context' ) ) {
				return;
			}
			$object = isset( $GLOBALS['wp_query'] ) && $GLOBALS['wp_query'] instanceof WP_Query ? $GLOBALS['wp_query']->get_queried_object() : null;
			if ( $object instanceof WP_Post && ( ! self::can_open( $object ) || '' === Uich_L10n_Languages::mode_for_post_type( $object->post_type ) ) ) {
				return; // Not a translated page, or not this user's to edit.
			}
			$here  = self::here();
			$items = array();
			$codes = array_merge( array( Uich_L10n_Languages::default_code() ), array_keys( Uich_L10n_Languages::secondary() ) );
			foreach ( $codes as $code ) {
				$code = (string) $code;
				$url  = $object instanceof WP_Post ? self::address( (int) $object->ID, $code ) : ( '' === $here ? '' : (string) Uich_L10n_Links_Filter::url_for( $here, $code ) );
				if ( '' === $url ) {
					continue;
				}
				$lang    = Uich_L10n_Languages::language( $code, false );
				$items[] = array(
					'code' => $code,
					'name' => is_array( $lang ) && ! empty( $lang['name'] ) ? (string) $lang['name'] : strtoupper( $code ),
					'flag' => is_array( $lang ) && ! empty( $lang['locale'] ) ? Uich_L10n_Languages::flag_url( (string) $lang['locale'] ) : '',
					'url'  => $url,
				);
			}
			if ( count( $items ) < 2 ) {
				return;
			}
			$current = (string) Uich_L10n_Context::current();
			$shown   = $items[0];
			foreach ( $items as $item ) {
				if ( $item['code'] === $current ) {
					$shown = $item;
				}
			}
			$bar->add_node(
				array(
					'id'    => self::MENU_ID,
					'title' => ( '' !== $shown['flag'] ? self::flag_img( $shown['flag'] ) : '<span class="ab-icon" aria-hidden="true"></span>' ) . '<span class="ab-label">' . esc_html( $shown['name'] ) . '</span>',
					'href'  => false,
					'meta'  => array(
						/* translators: %s: language name, e.g. Français. */
						'title' => esc_attr( sprintf( __( 'This page in %s. Pick another language to see it there.', 'uichemy' ), $shown['name'] ) ),
					),
				)
			);
			foreach ( $items as $item ) {
				$on = $item['code'] === $shown['code'];
				$bar->add_node(
					array(
						'parent' => self::MENU_ID,
						'id'     => self::MENU_ID . '-' . $item['code'],
						'title'  => ( '' !== $item['flag'] ? self::flag_img( $item['flag'] ) : '' ) . esc_html( $item['name'] ) . ( $on ? ' <span class="uich-l10n-lang-on" aria-hidden="true">&#10003;</span>' : '' ),
						'href'   => $item['url'],
						'meta'   => array(
							'lang' => $item['code'],
						) + ( $on ? array( 'class' => 'uich-l10n-lang-current' ) : array() ),
					)
				);
			}
		}

		/**
		 * `admin_bar_menu` (9999, after the page builders added theirs) on the site: on a page
		 * shown in a translated language, its edit links ("Edit Page", Elementor, UiChemy, Bricks)
		 * open the editor in that language, so the text seen is the text edited.
		 *
		 * @param WP_Admin_Bar $bar Toolbar.
		 * @return void
		 */
		public static function edit_links_lang( $bar ) {
			if ( ! $bar instanceof WP_Admin_Bar || is_admin() || ! is_user_logged_in() || ! class_exists( 'Uich_L10n_Context' ) || ! class_exists( 'Uich_L10n_Editor_Lang' ) ) {
				return;
			}
			$object = isset( $GLOBALS['wp_query'] ) && $GLOBALS['wp_query'] instanceof WP_Query ? $GLOBALS['wp_query']->get_queried_object() : null;
			if ( ! $object instanceof WP_Post ) {
				return;
			}
			$code = Uich_L10n_Editor_Lang::valid( (int) $object->ID, (string) Uich_L10n_Context::current() );
			if ( '' === $code ) {
				return; // The original language, or a page that cannot be edited in this one.
			}
			foreach ( array( 'edit', 'elementor_edit_page', 'uich-cb-edit', 'edit_with_bricks' ) as $id ) {
				$node = $bar->get_node( $id );
				if ( ! $node || empty( $node->href ) ) {
					continue;
				}
				// An existing node: only its address changes.
				$bar->add_node(
					array(
						'id'   => $id,
						'href' => add_query_arg( Uich_L10n_Editor_Lang::ARG, $code, $node->href ),
					)
				);
			}
		}

		/**
		 * `elementor/frontend/admin_bar/settings` (600): Elementor builds its "Edit with Elementor"
		 * menu in the browser from these settings; on a page shown in a translated language each
		 * of its edit links (the page, and its header or footer templates) opens in that language.
		 *
		 * @param mixed $settings Admin bar settings.
		 * @return mixed
		 */
		public static function elementor_links_lang( $settings ) {
			if ( ! is_array( $settings ) || empty( $settings['elementor_edit_page'] ) || ! is_array( $settings['elementor_edit_page'] ) || ! class_exists( 'Uich_L10n_Context' ) || ! class_exists( 'Uich_L10n_Editor_Lang' ) ) {
				return $settings;
			}
			$current = (string) Uich_L10n_Context::current();
			$with    = static function ( $href ) use ( $current ) {
				if ( ! is_string( $href ) || '' === $href ) {
					return $href;
				}
				$query = (string) wp_parse_url( $href, PHP_URL_QUERY );
				parse_str( $query, $args );
				$id   = isset( $args['post'] ) ? (int) $args['post'] : 0;
				$code = $id > 0 ? Uich_L10n_Editor_Lang::valid( $id, $current ) : '';
				return '' === $code ? $href : add_query_arg( Uich_L10n_Editor_Lang::ARG, $code, $href );
			};
			$menu = $settings['elementor_edit_page'];
			if ( isset( $menu['href'] ) ) {
				$menu['href'] = $with( $menu['href'] );
			}
			if ( ! empty( $menu['children'] ) && is_array( $menu['children'] ) ) {
				foreach ( $menu['children'] as $k => $child ) {
					if ( is_array( $child ) && isset( $child['href'] ) ) {
						$menu['children'][ $k ]['href'] = $with( $child['href'] );
					}
				}
			}
			$settings['elementor_edit_page'] = $menu;
			return $settings;
		}

		/**
		 * A flag image for the language menu (decorative: the name is beside it).
		 *
		 * @param string $url Flag image address.
		 * @return string
		 */
		private static function flag_img( $url ) {
			return '<img class="uich-l10n-flag" src="' . esc_url( $url ) . '" width="18" height="12" alt="" aria-hidden="true" />';
		}

		/**
		 * `wp_enqueue_scripts`: the language menu's icon (dashicons "translation") and tick.
		 *
		 * @return void
		 */
		public static function front_menu_style() {
			if ( is_user_logged_in() && is_admin_bar_showing() && Uich_L10n_Languages::secondary() ) {
				wp_add_inline_style( 'admin-bar', '#wpadminbar #wp-admin-bar-' . self::MENU_ID . ' > .ab-item .ab-icon:before{content:"\f326";top:2px}#wpadminbar .uich-l10n-lang-on{margin-inline-start:6px;opacity:.8}#wpadminbar .uich-l10n-flag{display:inline-block;width:18px;min-width:18px;max-width:none;height:12px;margin:0;margin-inline-end:8px;vertical-align:middle;border-radius:3px;box-shadow:0 0 0 1px rgba(255,255,255,.25);object-fit:cover;position:relative;top:-1px}' );
			}
		}

		/**
		 * This request's address on the site ('' when it cannot be told).
		 *
		 * @return string
		 */
		private static function here() {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Rebuilt with esc_url_raw.
			$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( (string) $_SERVER['REQUEST_URI'] ) : '';
			$host = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_HOST'] ) ) : '';
			if ( '' === $uri || '' === $host ) {
				return '';
			}
			return esc_url_raw( set_url_scheme( 'http://' . $host . $uri ) );
		}

		/**
		 * Add "Edit translations" with one item per language to a toolbar.
		 *
		 * @param WP_Admin_Bar $bar    Toolbar.
		 * @param array[]      $items  items().
		 * @param string       $title  Parent title.
		 * @param string       $href   Parent link ('' = the first language's).
		 * @return void
		 */
		public static function add_menu( $bar, array $items, $title, $href = '' ) {
			if ( ! $bar instanceof WP_Admin_Bar || ! $items ) {
				return;
			}
			$bar->add_node(
				array(
					'id'    => 'uich-l10n-live-edit',
					'title' => esc_html( $title ),
					'href'  => '' !== $href ? $href : $items[0]['url'],
					'meta'  => array( 'title' => esc_attr__( 'Edit this page\'s translations on the page itself', 'uichemy' ) ),
				)
			);
			foreach ( $items as $item ) {
				$bar->add_node(
					array(
						'parent' => 'uich-l10n-live-edit',
						'id'     => 'uich-l10n-live-edit-' . $item['code'],
						'title'  => esc_html( $item['label'] ),
						'href'   => $item['url'],
					)
				);
			}
		}

		/**
		 * The post being edited on post.php, or null.
		 *
		 * @return WP_Post|null
		 */
		private static function edited_post() {
			if ( ! function_exists( 'get_current_screen' ) ) {
				return null;
			}
			$screen = get_current_screen();
			if ( ! $screen || 'post' !== $screen->base ) {
				return null;
			}
			$post = get_post();
			return $post instanceof WP_Post ? $post : null;
		}

		/**
		 * `admin_bar_menu` (90) in wp-admin: "Edit translations" on the edit screen of a page.
		 *
		 * @param WP_Admin_Bar $bar Toolbar.
		 * @return void
		 */
		public static function admin_toolbar( $bar ) {
			$post = self::edited_post();
			if ( ! $post || ! self::can_open( $post ) ) {
				return;
			}
			self::add_menu(
				$bar,
				self::items(
					function ( $code ) use ( $post ) {
						return self::edit_url( (int) $post->ID, $code );
					}
				),
				__( 'Edit translations', 'uichemy' )
			);
		}

		/**
		 * `enqueue_block_editor_assets`: "Edit in {language}" in the block editor's Options menu.
		 *
		 * @return void
		 */
		public static function editor_script() {
			$post = self::edited_post();
			if ( ! $post || ! self::can_open( $post ) ) {
				return;
			}
			$items = self::items(
				function ( $code ) use ( $post ) {
					return self::edit_url( (int) $post->ID, $code );
				}
			);
			if ( ! $items ) {
				return;
			}
			list( $url, $ver ) = Uich_L10n_Core::asset( 'live-entry.js' );
			wp_enqueue_script( 'uich-l10n-live-entry', $url, array( 'wp-plugins', 'wp-element', 'wp-editor' ), $ver, true );
			wp_add_inline_script( 'uich-l10n-live-entry', 'window.uichL10nLiveEntry = ' . wp_json_encode( array( 'items' => $items ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES ) . ';', 'before' );
		}

		/*
		-------------------------------------------------------------------
		 * Routes.
		 * -----------------------------------------------------------------
		 */

		/**
		 * `rest_api_init`.
		 *
		 * @return void
		 */
		public static function routes() {
			$lang = array(
				'type'     => 'string',
				'pattern'  => '^[a-z]{2,3}(-[a-z0-9]{2,8})?$',
				'required' => true,
			);
			register_rest_route(
				'uichemy/v1',
				self::ROUTE_RESET,
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'reset_unit' ),
					'permission_callback' => array( 'Uich_L10n_Live_Edit', 'permission' ),
					'args'                => array(
						'type' => array(
							'type'     => 'string',
							'enum'     => array( 'post', 'term', 'option' ),
							'required' => true,
						),
						'id'   => array(
							'type'     => 'integer',
							'minimum'  => 0,
							'required' => true,
						),
						'lang' => $lang,
						'key'  => array(
							'type'      => 'string',
							'maxLength' => 160,
							'required'  => true,
						),
					),
				)
			);
			register_rest_route(
				'uichemy/v1',
				self::ROUTE_PAGE,
				array(
					array(
						'methods'             => 'GET',
						'callback'            => array( __CLASS__, 'get_page' ),
						'permission_callback' => array( __CLASS__, 'page_permission' ),
						'args'                => array(
							'id'   => array(
								'type'     => 'integer',
								'minimum'  => 1,
								'required' => true,
							),
							'lang' => $lang,
						),
					),
					array(
						'methods'             => 'POST',
						'callback'            => array( __CLASS__, 'set_page' ),
						'permission_callback' => array( __CLASS__, 'page_permission' ),
						'args'                => array(
							'id'   => array(
								'type'     => 'integer',
								'minimum'  => 1,
								'required' => true,
							),
							'lang'        => $lang,
							'live'        => array(
								'type' => 'string',
								'enum' => array( 'on', 'off', 'auto' ),
							),
							'share_image' => array(
								'type'    => 'integer',
								'minimum' => 0,
							),
							'title'              => array( 'type' => 'string' ),
							'description'        => array( 'type' => 'string' ),
							'social_title'       => array( 'type' => 'string' ),
							'social_description' => array( 'type' => 'string' ),
						),
					),
				)
			);
			register_rest_route(
				'uichemy/v1',
				self::ROUTE_LINKS,
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'links' ),
					'permission_callback' => array( __CLASS__, 'links_permission' ),
					'args'                => array(
						'lang'   => $lang,
						'search' => array(
							'type'      => 'string',
							'maxLength' => 100,
							'default'   => '',
						),
					),
				)
			);
		}

		/**
		 * A response that no cache keeps.
		 *
		 * @param mixed $data Data.
		 * @return WP_REST_Response
		 */
		private static function respond( $data ) {
			$res = rest_ensure_response( $data );
			$res->header( 'Cache-Control', 'no-store' );
			return $res;
		}

		/**
		 * A secondary language or an error.
		 *
		 * @param string $lang Code.
		 * @return true|WP_Error
		 */
		private static function check_lang( $lang ) {
			if ( null === Uich_L10n_Languages::language( (string) $lang, false ) || Uich_L10n_Languages::is_default( (string) $lang ) ) {
				return new WP_Error( 'uich_l10n_lang', __( 'Unknown language.', 'uichemy' ), array( 'status' => 400 ) );
			}
			return true;
		}

		/**
		 * `POST /l10n/live/reset`.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function reset_unit( $request ) {
			$obj = Uich_L10n_Live_Edit::resolve_error( (string) $request['type'], (int) $request['id'] );
			if ( is_wp_error( $obj ) ) {
				return $obj;
			}
			$lang = (string) $request['lang'];
			$ok   = self::check_lang( $lang );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
			$key = (string) $request['key'];
			if ( ! Uich_L10n_Unit_Key::is_valid( $key ) || 0 === strpos( $key, 'ovr:' ) || 0 === strpos( $key, 'str:' ) ) {
				return new WP_Error( 'uich_l10n_key', __( 'This text is no longer in the original. Reload and try again.', 'uichemy' ), array( 'status' => 400 ) );
			}
			$row = self::unit_row( $obj, $lang, $key );
			if ( ! $row || ! in_array( (string) $row['state'], array( 'human', 'review', 'reviewed' ), true ) ) {
				return new WP_Error( 'uich_l10n_transition', __( 'Only a translation a person wrote or approved can be reset.', 'uichemy' ), array( 'status' => 409 ) );
			}
			$sources = Uich_L10n_Live_Edit::sources( $obj );
			$source  = isset( $sources[ $key ] ) ? (string) $sources[ $key ] : ( isset( $row['source'] ) ? (string) $row['source'] : '' );
			$page    = 'post' === $obj['type'] && Uich_L10n_Overrides::supports( (int) $obj['id'] );
			$before  = $page ? self::address( (int) $obj['id'], $lang ) : '';
			if ( $page && class_exists( 'Uich_L10n_Compat_Cache' ) ) {
				Uich_L10n_Compat_Cache::watch_live( (int) $obj['id'], array( $lang ) );
			}
			Uich_L10n_Units::release( $obj['type'], (int) $obj['id'], $lang, $key );
			// An Author's Reset holds the text for an Editor; an Editor's frees what waited in this
			// language.
			$holder = Uich_L10n_Units::holder();
			if ( null !== $holder ) {
				Uich_L10n_Units::set_held( (string) $obj['type'], (int) $obj['id'], $holder, array( $lang ), $holder > 0 ? array( $key ) : null );
			}
			$queued = class_exists( 'Uich_L10n_Admin_Objects' ) ? Uich_L10n_Admin_Objects::enqueue( $obj['type'], (int) $obj['id'], $lang ) : false;
			if ( $page ) {
				Uich_L10n_Overlay_Posts::purge( (int) $obj['id'], $lang, array( $before ) ); // Page caches: this language only.
				if ( class_exists( 'Uich_L10n_Compat_Cache' ) ) {
					Uich_L10n_Compat_Cache::live_changed( (int) $obj['id'], array( $lang ) ); // And the others when it stopped being live.
				}
			}
			/**
			 * Fires after a person's translation went back to the original (live editor "Reset").
			 *
			 * @param string $type Object type.
			 * @param int    $id   Object ID.
			 * @param string $lang Language code.
			 * @param string $key  Unit key.
			 */
			do_action( 'uichemy/l10n/unit_reset', $obj['type'], (int) $obj['id'], $lang, $key );
			return self::respond(
				array(
					'value'  => $source,
					'state'  => 'pending',
					'queued' => true === $queued,
				)
			);
		}

		/**
		 * One stored unit of an object in a language, by key.
		 *
		 * @param array  $obj  Resolved object (type, id).
		 * @param string $lang Language code.
		 * @param string $key  Unit key.
		 * @return array|null The row, or null when there is none.
		 */
		private static function unit_row( array $obj, $lang, $key ) {
			foreach ( Uich_L10n_Units::rows( $obj['type'], (int) $obj['id'], $lang ) as $r ) {
				if ( (string) $r['ukey'] === $key ) {
					return $r;
				}
			}
			return null;
		}

		/**
		 * Permission of the page panel: signed in and allowed to edit the page.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return true|WP_Error
		 */
		public static function page_permission( $request ) {
			if ( ! is_user_logged_in() ) {
				return new WP_Error( 'rest_forbidden', __( 'Sign in to edit translations.', 'uichemy' ), array( 'status' => 401 ) );
			}
			$obj = Uich_L10n_Live_Edit::resolve_error( 'post', (int) $request['id'] );
			return is_wp_error( $obj ) ? $obj : true;
		}

		/**
		 * `GET /l10n/live/page`.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function get_page( $request ) {
			$ok = self::check_lang( (string) $request['lang'] );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
			return self::respond( self::page_data( (int) $request['id'], (string) $request['lang'] ) );
		}

		/**
		 * `POST /l10n/live/page`: show the page in the language, or not, or by the automatic rule;
		 * and its own sharing image there.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function set_page( $request ) {
			$id   = (int) $request['id'];
			$lang = (string) $request['lang'];
			$ok   = self::check_lang( $lang );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
			if ( ! Uich_L10n_Overlay_Posts::is_overlay( $id ) || ! Uich_L10n_Overlay_Posts::is_type( (string) get_post_type( $id ) ) ) {
				return new WP_Error( 'uich_l10n_not_page', __( 'Only pages, posts and custom post types can be switched on or off per language.', 'uichemy' ), array( 'status' => 400 ) );
			}
			if ( null === $request['live'] && null === $request['share_image'] && null === $request['title'] && null === $request['description'] && null === $request['social_title'] && null === $request['social_description'] ) {
				return new WP_Error( 'uich_l10n_nothing', __( 'Nothing to change.', 'uichemy' ), array( 'status' => 400 ) );
			}
			if ( null !== $request['share_image'] ) {
				$image = absint( $request['share_image'] );
				if ( $image && ! wp_attachment_is_image( $image ) ) {
					return new WP_Error( 'uich_l10n_image', __( 'Pick an image from the media library.', 'uichemy' ), array( 'status' => 400 ) );
				}
				if ( $image && ! current_user_can( 'read_post', $image ) ) {
					return new WP_Error( 'uich_l10n_forbidden', __( 'You cannot use this image.', 'uichemy' ), array( 'status' => 403 ) );
				}
				self::set_image( $id, $lang, $image );
				Uich_L10n_Overlay_Posts::purge( $id, $lang );
			}
			if ( null !== $request['title'] || null !== $request['description'] || null !== $request['social_title'] || null !== $request['social_description'] ) {
				$own = self::own_seo( $id, $lang );
				foreach ( self::OWN_FIELDS as $field ) {
					if ( null !== $request[ $field ] ) {
						$own[ $field ] = (string) $request[ $field ];
					}
				}
				self::set_own_seo( $id, $lang, $own );
				Uich_L10n_Overlay_Posts::purge( $id, $lang );
			}
			if ( null !== $request['live'] ) {
				$map = array(
					'on'   => 1,
					'off'  => 0,
					'auto' => null,
				);
				Uich_L10n_Overlay_Posts::set_live( $id, $lang, $map[ (string) $request['live'] ] );
			}
			return self::respond( self::page_data( $id, $lang ) );
		}

		/**
		 * The page panel's data for a post in a language.
		 *
		 * @param int    $id   Post ID (the user may edit it).
		 * @param string $lang Language code.
		 * @return array
		 */
		public static function page_data( $id, $lang ) {
			$id      = (int) $id;
			$post    = get_post( $id );
			$obj     = array(
				'type' => 'post',
				'id'   => $id,
			);
			$sources = Uich_L10n_Live_Edit::sources( $obj );
			$rows    = array();
			foreach ( Uich_L10n_Units::rows( 'post', $id, (string) $lang ) as $row ) {
				$rows[ (string) $row['ukey'] ] = $row;
			}
			$field  = function ( $key ) use ( $rows, $sources ) {
				$row = isset( $rows[ $key ] ) ? $rows[ $key ] : null;
				return array(
					'key' => $key,
					'v'   => $row && in_array( (string) $row['state'], Uich_L10n_Units::VISIBLE, true ) ? (string) $row['value'] : '',
					's'   => isset( $sources[ $key ] ) ? (string) $sources[ $key ] : '',
					'st'  => $row ? ( ! empty( $row['held'] ) && in_array( (string) $row['state'], array( 'pending', 'stale' ), true ) ? 'held' : (string) $row['state'] ) : 'pending',
				);
			};
			$fields = array();
			if ( isset( $sources['f:slug'] ) ) {
				$fields['slug'] = $field( 'f:slug' );
			}
			foreach ( self::SEO as $name ) {
				$key = 'f:meta:_uichemy_seo.' . $name;
				if ( isset( $sources[ $key ] ) ) {
					$fields[ $name ] = $field( $key );
				}
			}
			$counts   = self::state_counts( $sources, $rows );
			$page     = Uich_L10n_Overlay_Posts::is_overlay( $id ) && Uich_L10n_Overlay_Posts::is_type( (string) get_post_type( $id ) );
			$own      = $page ? Uich_L10n_Overlay_Posts::live_override( $id ) : array();
			$excluded = $page && Uich_L10n_Overlay_Posts::excluded( $id );
			return array(
				'id'       => $id,
				'lang'     => (string) $lang,
				'title'    => $post instanceof WP_Post ? (string) $post->post_title : '',
				'url'      => self::address( $id, (string) $lang ),
				'source'   => (string) Uich_L10n_Links_Filter::permalink_in( $id, Uich_L10n_Languages::default_code() ),
				'fields'   => $fields,
				'counts'   => $counts,
				'page'     => $page,
				'live'     => $page ? Uich_L10n_Overlay_Posts::live( $id, (string) $lang ) : true,
				'rule'     => isset( $own[ (string) $lang ] ) ? ( $own[ (string) $lang ] ? 'on' : 'off' ) : 'auto',
				'excluded' => $excluded,
				'image'    => self::image_data( $page ? self::image( $id, (string) $lang ) : 0 ),
				'own'      => (object) self::own_seo( $id, (string) $lang ),
				'object'   => 'uichemy/v1/l10n/object/post/' . $id,
				'admin'    => current_user_can( 'manage_options' ) && class_exists( 'Uich_L10n_Admin' ) ? Uich_L10n_Admin::editor_url( 'post', $id, (string) $lang ) : '',
			);
		}

		/**
		 * A post's own sharing image in a language: an image attachment ID, else 0.
		 *
		 * @param int    $post_id Post ID.
		 * @param string $lang    Language code.
		 * @return int
		 */
		public static function image( $post_id, $lang ) {
			$all = get_post_meta( (int) $post_id, self::IMAGE_META, true );
			$id  = is_array( $all ) && isset( $all[ (string) $lang ] ) ? absint( $all[ (string) $lang ] ) : 0;
			return $id && wp_attachment_is_image( $id ) ? $id : 0;
		}

		/**
		 * Set or clear (0) a post's own sharing image in a language.
		 *
		 * @param int    $post_id  Post ID.
		 * @param string $lang     Language code.
		 * @param int    $image_id Attachment ID, 0 = the original's image.
		 * @return void
		 */
		public static function set_image( $post_id, $lang, $image_id ) {
			$all = get_post_meta( (int) $post_id, self::IMAGE_META, true );
			$all = is_array( $all ) ? $all : array();
			if ( absint( $image_id ) ) {
				$all[ (string) $lang ] = absint( $image_id );
			} else {
				unset( $all[ (string) $lang ] );
			}
			if ( $all ) {
				update_post_meta( (int) $post_id, self::IMAGE_META, $all );
			} else {
				delete_post_meta( (int) $post_id, self::IMAGE_META );
			}
		}

		/**
		 * A sharing image as the SEO module resolves one: { id, url, w, h, alt }, or null.
		 *
		 * @param int $id Attachment ID.
		 * @return array|null
		 */
		public static function image_value( $id ) {
			$src = $id ? wp_get_attachment_image_src( (int) $id, 'full' ) : false;
			if ( ! $src ) {
				return null;
			}
			return array(
				'id'  => (int) $id,
				'url' => (string) $src[0],
				'w'   => $src[1] ? (int) $src[1] : null,
				'h'   => $src[2] ? (int) $src[2] : null,
				'alt' => (string) get_post_meta( (int) $id, '_wp_attachment_image_alt', true ),
			);
		}

		/**
		 * A post's own search and social texts in a language (OWN_FIELDS).
		 *
		 * @param int    $post_id Post ID.
		 * @param string $lang    Language code.
		 * @return array<string,string>
		 */
		public static function own_seo( $post_id, $lang ) {
			$all = get_post_meta( (int) $post_id, self::SEO_META, true );
			$own = is_array( $all ) && isset( $all[ (string) $lang ] ) && is_array( $all[ (string) $lang ] ) ? $all[ (string) $lang ] : array();
			$out = array();
			foreach ( self::OWN_FIELDS as $field ) {
				if ( isset( $own[ $field ] ) && '' !== trim( (string) $own[ $field ] ) ) {
					$out[ $field ] = (string) $own[ $field ];
				}
			}
			return $out;
		}

		/**
		 * Set a post's own search and social texts in a language ('' = automatic again).
		 *
		 * @param int    $post_id Post ID.
		 * @param string $lang    Language code.
		 * @param array  $own     OWN_FIELDS => text.
		 * @return void
		 */
		public static function set_own_seo( $post_id, $lang, array $own ) {
			$clean = array();
			foreach ( self::OWN_FIELDS as $field ) {
				$value = isset( $own[ $field ] ) ? trim( sanitize_text_field( (string) $own[ $field ] ) ) : '';
				if ( '' !== $value ) {
					$clean[ $field ] = function_exists( 'mb_substr' ) ? mb_substr( $value, 0, self::SEO_MAX ) : substr( $value, 0, self::SEO_MAX );
				}
			}
			$all = get_post_meta( (int) $post_id, self::SEO_META, true );
			$all = is_array( $all ) ? $all : array();
			if ( $clean ) {
				$all[ (string) $lang ] = $clean;
			} else {
				unset( $all[ (string) $lang ] );
			}
			if ( $all ) {
				update_post_meta( (int) $post_id, self::SEO_META, $all );
			} else {
				delete_post_meta( (int) $post_id, self::SEO_META );
			}
		}

		/**
		 * A sharing image for the panel: { id, url } (a preview size), or null.
		 *
		 * @param int $id Attachment ID.
		 * @return array|null
		 */
		private static function image_data( $id ) {
			$src = $id ? wp_get_attachment_image_src( (int) $id, 'medium' ) : false;
			return $src ? array(
				'id'  => (int) $id,
				'url' => (string) $src[0],
			) : null;
		}

		/**
		 * The page panel's counts: texts per state ('held' for one waiting for an Editor), the
		 * slug and empty texts left out.
		 *
		 * @param array<string,string> $sources Source texts by key.
		 * @param array<string,array>  $rows    Stored rows by key.
		 * @return array<string,int>
		 */
		private static function state_counts( array $sources, array $rows ) {
			$counts = array_fill_keys( array_merge( Uich_L10n_Units::STATES, array( 'held' ) ), 0 );
			foreach ( $sources as $key => $text ) {
				if ( 'f:slug' === $key || '' === trim( (string) $text ) ) {
					continue;
				}
				$state = isset( $rows[ $key ] ) ? (string) $rows[ $key ]['state'] : 'pending';
				if ( isset( $rows[ $key ] ) && ! empty( $rows[ $key ]['held'] ) && in_array( $state, array( 'pending', 'stale' ), true ) ) {
					$state = 'held'; // Waits for an Editor.
				}
				if ( isset( $counts[ $state ] ) ) {
					++$counts[ $state ];
				}
			}
			return $counts;
		}

		/**
		 * Permission of the link suggestions: signed in, can edit posts.
		 *
		 * @return true|WP_Error
		 */
		public static function links_permission() {
			if ( ! is_user_logged_in() || ! current_user_can( 'edit_posts' ) ) {
				return new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'uichemy' ), array( 'status' => rest_authorization_required_code() ) );
			}
			return true;
		}

		/**
		 * `GET /l10n/live/links`: published pages with their title and address in the language.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function links( $request ) {
			$lang = (string) $request['lang'];
			$ok   = self::check_lang( $lang );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
			$types = array_values( array_filter( Uich_L10n_Languages::post_types(), 'is_post_type_viewable' ) );
			if ( ! $types ) {
				return self::respond( array() );
			}
			$args   = array(
				'post_type'              => $types,
				'post_status'            => 'publish',
				'posts_per_page'         => self::LINKS_MAX,
				'no_found_rows'          => true,
				'ignore_sticky_posts'    => true,
				'update_post_term_cache' => false,
				'orderby'                => 'menu_order title',
				'order'                  => 'ASC',
				'suppress_filters'       => true,
			);
			$search = trim( (string) $request['search'] );
			if ( '' !== $search ) {
				$args['s'] = $search;
				// Core orders by relevance only on a search with a word to match: an exclusion-only
				// search ("-1") would build an empty ORDER BY and an SQL error.
				foreach ( preg_split( '/\s+/', $search ) as $word ) {
					if ( '' !== $word && '-' !== $word[0] ) {
						$args['orderby'] = 'relevance';
						break;
					}
				}
			}
			$out = array();
			foreach ( get_posts( $args ) as $post ) {
				$values = Uich_L10n_Units::values( 'post', (int) $post->ID, $lang );
				$title  = isset( $values['f:post_title'] ) && '' !== $values['f:post_title'] ? (string) $values['f:post_title'] : (string) $post->post_title;
				$out[]  = array(
					'id'    => (int) $post->ID,
					'title' => wp_strip_all_tags( $title ),
					'url'   => (string) Uich_L10n_Links_Filter::permalink_in( (int) $post->ID, $lang ),
					'live'  => Uich_L10n_Overlay_Posts::live( (int) $post->ID, $lang ),
				);
			}
			return self::respond( $out );
		}
	}
}
