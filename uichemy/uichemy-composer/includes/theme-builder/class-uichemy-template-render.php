<?php
/**
 * UiChemy_Template_Render — render native templates into front-end locations.
 *
 * Milestone 2 scope: the 404 location. When WordPress serves a 404 and an
 * active UiChemy `error_404` template exists, we swap the theme's template for
 * a thin view that wraps the template's Elementor content in the theme's
 * header/footer. Header/footer location rendering is added in a later milestone.
 *
 * @package UiChemy
 * @subpackage UiChemy/theme-builder
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'UiChemy_Template_Render' ) ) {

	/**
	 * Front-end template rendering for theme-builder locations.
	 */
	class UiChemy_Template_Render {

		/**
		 * The template post ID selected for the current render (read by the view).
		 *
		 * @var int
		 */
		private static $render_id = 0;

		/**
		 * Template IDs being rendered right now, innermost last.
		 *
		 * @var int[]
		 */
		private static $rendering = array();

		/**
		 * Page documents pushed by enter_post_content() (0 = nothing pushed), innermost last.
		 *
		 * @var int[]
		 */
		private static $content_docs = array();

		/**
		 * Block editor templates whose blocks are rendering right now, innermost last.
		 *
		 * @var int[]
		 */
		private static $block_templates = array();

		/**
		 * Shortcode blocks (md5 of their text) whose shortcode runs after the
		 * block renders, see template_markup_shortcodes().
		 *
		 * @var array<string,bool>
		 */
		private static $deferred_shortcode_blocks = array();

		/**
		 * The template being rendered right now, or 0 outside one.
		 *
		 * @return int
		 */
		public static function current_rendering_template() {
			return self::$rendering ? (int) end( self::$rendering ) : 0;
		}

		/**
		 * `the_content` start inside a template: the page's own blocks have no template owner.
		 *
		 * @param string $content Content.
		 * @return string
		 */
		public static function enter_post_content( $content ) {
			self::$rendering[] = 0;
			// The shown post's content printed by a template (`{{ post.content }}` on a
			// single view) is that post's content as a theme prints it in the loop. The
			// template renders outside the loop, so a filter that answers only in the
			// loop (the Composer builder's document, Uich_CB_Render::maybe_render())
			// printed the post_content mirror instead: a Composer page inside a page
			// template showed empty loops and untranslated text (NEW-Q1-2 made such a
			// template apply). The loop flag is put back in leave_post_content().
			global $wp_query;
			$lift = $wp_query instanceof WP_Query && ! $wp_query->in_the_loop && is_singular()
				&& (int) get_the_ID() > 0 && (int) get_the_ID() === (int) get_queried_object_id();
			if ( $lift ) {
				$wp_query->in_the_loop = true;
			}
			self::$loop_lifts[] = $lift;
			// The page's own blocks are judged by the page's author, not the template's
			// (Uich_Dynamic::author_trusted()).
			$doc = class_exists( 'Uich_Dynamic' ) && method_exists( 'Uich_Dynamic', 'push_document' ) ? (int) get_the_ID() : 0;
			// Another post's content expanded by a template keeps that post as the owner.
			if ( $doc && method_exists( 'Uich_Dynamic', 'expanding_post_content' ) && Uich_Dynamic::expanding_post_content() ) {
				$doc = 0;
			}
			if ( $doc ) {
				Uich_Dynamic::push_document( $doc );
			}
			self::$content_docs[] = $doc;
			return $content;
		}

		/**
		 * `the_content` end inside a template: restore the template owner.
		 *
		 * @param string $content Content.
		 * @return string
		 */
		public static function leave_post_content( $content ) {
			if ( self::$rendering && 0 === end( self::$rendering ) ) {
				array_pop( self::$rendering );
				self::pop_content_doc();
			}
			if ( self::$loop_lifts && array_pop( self::$loop_lifts ) ) {
				global $wp_query;
				if ( $wp_query instanceof WP_Query ) {
					$wp_query->in_the_loop = false;
				}
			}
			return $content;
		}

		/**
		 * One entry per `the_content` call open inside a template: whether it set the loop flag.
		 *
		 * @var bool[]
		 */
		private static $loop_lifts = array();

		/**
		 * Undo the document enter_post_content() pushed, if any.
		 *
		 * @return void
		 */
		private static function pop_content_doc() {
			if ( self::$content_docs && array_pop( self::$content_docs ) ) {
				Uich_Dynamic::pop_document();
			}
		}

		/**
		 * Register front-end hooks. No-op in the admin.
		 *
		 * @return void
		 */
		public static function init() {
			// Which post a Composer Builder single template previews against in
			// its editor. Before the admin bail: the editor's live render is a
			// REST request, and the canvas a front-end one — both need it.
			add_filter( 'uich_cb/preview_post_id', array( __CLASS__, 'composer_preview_post' ), 10, 2 );

			if ( is_admin() ) {
				return;
			}
			// Late priority so we win over the theme and most other plugins that
			// also filter template_include.
			add_filter( 'template_include', array( __CLASS__, 'maybe_render_template' ), 99 );

			// Isolated canvas preview of a single template (admin "Preview" button).
			add_action( 'template_redirect', array( __CLASS__, 'maybe_preview' ), 0 );

			// A Composer Builder template carries its own head / body-end code;
			// tell the builder which of them render on this request so that
			// code prints wherever the template does.
			add_filter( 'uich_cb/page_code_sources', array( __CLASS__, 'composer_code_sources' ) );

			// A header / footer template opened on its own (the canvas) gets the
			// code and CSS of a page it is shown on, so it is styled as it is
			// on the site.
			add_filter( 'uich_cb/context_sources', array( __CLASS__, 'composer_context_sources' ), 10, 2 );
		}

		/**
		 * On a header or footer template's own URL, the page it previews on.
		 *
		 * A header or footer never renders alone on the site: it sits on a
		 * page, and its styles often come from that page's head code (a
		 * stylesheet or font linked there) or CSS. Opened alone in the
		 * Composer Builder it had none of that, so the editor showed the
		 * header unstyled while every page showed it styled.
		 *
		 * @param int[] $sources     Post IDs so far.
		 * @param int   $document_id The builder document being viewed.
		 * @return int[]
		 */
		public static function composer_context_sources( $sources, $document_id ) {
			$document_id = (int) $document_id;

			if ( ! $document_id
				|| ! class_exists( 'UiChemy_Template_CPT' )
				|| ! is_singular( UiChemy_Template_CPT::POST_TYPE )
				|| (int) get_queried_object_id() !== $document_id
			) {
				return $sources;
			}

			$type = (string) get_post_meta( $document_id, UiChemy_Template_CPT::META_TYPE, true );

			if ( ! in_array( $type, array( 'header', 'footer' ), true ) ) {
				return $sources;
			}

			$page = self::context_page_for( $document_id );

			/**
			 * Filter the page a header / footer template previews on in the
			 * Composer Builder: its head / body-end code and CSS load with the
			 * template. 0 for none.
			 *
			 * @since 5.5.3
			 *
			 * @param int $page_id     Page ID, or 0.
			 * @param int $template_id Template post ID.
			 */
			$page = (int) apply_filters( 'uichemy/theme_builder/context_page', $page, $document_id );

			if ( $page ) {
				$sources[] = $page;
			}

			return $sources;
		}

		/**
		 * The page a header / footer template is shown on, for its preview.
		 *
		 * Its display conditions decide: a page it names first, then the front
		 * page, then the newest page of a post type it is shown on — always a
		 * published Composer Builder page it is not excluded from, since only
		 * those have code to bring. 0 when there is none.
		 *
		 * @param int $template_id Template post ID.
		 * @return int
		 */
		private static function context_page_for( $template_id ) {
			if ( ! class_exists( 'Uich_CB_Content' ) || ! class_exists( 'UiChemy_Template_Store' ) ) {
				return 0;
			}

			$conditions = UiChemy_Template_Store::sanitize_conditions( get_post_meta( $template_id, UiChemy_Template_CPT::META_CONDITIONS, true ) );
			$named      = array();
			$excluded   = array();
			$types      = array();

			if ( ! empty( $conditions['rules'] ) && is_array( $conditions['rules'] ) ) {
				foreach ( $conditions['rules'] as $rule ) {
					$rule_type = isset( $rule['type'] ) ? (string) $rule['type'] : '';
					$exclude   = isset( $rule['match'] ) && 'exclude' === $rule['match'];
					$value     = isset( $rule['value'] ) ? $rule['value'] : '';

					if ( 'singular' === $rule_type ) {
						$ids = array_map( 'absint', (array) $value );
						if ( $exclude ) {
							$excluded = array_merge( $excluded, $ids );
						} else {
							$named = array_merge( $named, $ids );
						}
					} elseif ( 'post_type' === $rule_type && ! $exclude && is_string( $value ) && post_type_exists( $value ) ) {
						$types[] = $value;
					}
				}
			} else {
				$excluded = array_map( 'absint', (array) $conditions['exclude'] );
				if ( 'specific' === $conditions['scope'] ) {
					$named = array_map( 'absint', (array) $conditions['include'] );
				}
			}

			$usable = static function ( $id ) use ( $excluded ) {
				return $id
					&& ! in_array( $id, $excluded, true )
					&& 'publish' === get_post_status( $id )
					&& ! post_password_required( $id )
					&& Uich_CB_Content::is_enabled( $id );
			};

			foreach ( $named as $id ) {
				if ( $usable( $id ) ) {
					return $id;
				}
			}

			// Named pages only, and none usable: a page it is not shown on
			// would be the wrong context.
			if ( ! empty( $named ) && empty( $types ) ) {
				return 0;
			}

			if ( empty( $types ) ) {
				$front = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
				if ( $usable( $front ) ) {
					return $front;
				}
			}

			$ids = get_posts(
				array(
					'post_type'      => empty( $types ) ? 'page' : array_values( array_unique( $types ) ),
					'post_status'    => 'publish',
					'posts_per_page' => 5,
					'orderby'        => 'date',
					'order'          => 'DESC',
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'has_password'   => false,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One small, editor-only lookup.
					'meta_query'     => array(
						array(
							'key'   => Uich_CB_Content::META_ENABLED,
							'value' => '1',
						),
					),
				)
			);

			foreach ( $ids as $id ) {
				if ( $usable( (int) $id ) ) {
					return (int) $id;
				}
			}

			return 0;
		}

		/**
		 * The Composer Builder templates rendering on this request.
		 *
		 * Asked while wp_head / wp_footer run, so template_include has already
		 * chosen any full-page template (self::$render_id), and the header and
		 * footer resolve exactly as the location handlers resolve them. Only
		 * templates built in the Composer Builder are added — the builder
		 * prints nothing for any other kind.
		 *
		 * Print order is page order: header, the full-page template, footer.
		 *
		 * @param int[] $sources Post IDs so far.
		 * @return int[]
		 */
		public static function composer_code_sources( $sources ) {
			if ( ! class_exists( 'UiChemy_Template_Resolver' ) || ! class_exists( 'UiChemy_Template_CPT' ) ) {
				return $sources;
			}

			$ids = array(
				UiChemy_Template_Resolver::resolve( 'header' ),
				self::get_current_render_id(),
				UiChemy_Template_Resolver::resolve( 'footer' ),
			);

			foreach ( $ids as $id ) {
				if ( $id && 'composer' === UiChemy_Template_CPT::editor_for( (int) $id ) ) {
					$sources[] = (int) $id;
				}
			}

			return $sources;
		}

		/**
		 * The post a single template's `{{ post.* }}` tokens preview against in
		 * the Composer Builder: the newest published post of the type it is for.
		 *
		 * On its own canvas a template is the post in scope, so `post` was the
		 * template — `{{ post.content }}` empty, `{{ post.title }}` the
		 * template's name — and there was nothing real to design against.
		 *
		 *  - single, target pt:{type} → that post type (an "Attorney Profile"
		 *    previews the newest attorney)
		 *  - single, target front     → the front page, else the newest page
		 *  - single, target any       → the newest post
		 *  - single_product           → the newest product
		 *
		 * A template limited to specific posts previews the first of those that
		 * is published. Every other type (header, footer, archive, 404, …) has
		 * no one post it is about, so it keeps the template.
		 *
		 * @param int $post_id     Post to preview against so far.
		 * @param int $document_id Builder document ID.
		 * @return int
		 */
		public static function composer_preview_post( $post_id, $document_id ) {
			static $cache = array();

			$document_id = (int) $document_id;

			// Someone earlier on the filter already chose; or not a template.
			if ( (int) $post_id !== $document_id
				|| ! class_exists( 'UiChemy_Template_CPT' )
				|| UiChemy_Template_CPT::POST_TYPE !== get_post_type( $document_id )
			) {
				return $post_id;
			}

			if ( isset( $cache[ $document_id ] ) ) {
				return $cache[ $document_id ] ? $cache[ $document_id ] : $post_id;
			}

			$cache[ $document_id ] = self::find_preview_post( $document_id );

			return $cache[ $document_id ] ? $cache[ $document_id ] : $post_id;
		}

		/**
		 * The preview post for a template, or 0 when it has none.
		 *
		 * @param int $template_id Template post ID.
		 * @return int
		 */
		private static function find_preview_post( $template_id ) {
			$type = (string) get_post_meta( $template_id, UiChemy_Template_CPT::META_TYPE, true );

			if ( 'single_product' === $type ) {
				$post_type = 'product';
			} elseif ( 'single' === $type ) {
				$target = UiChemy_Template_CPT::target_for( $template_id );

				if ( 'front' === $target ) {
					$front = (int) get_option( 'page_on_front' );
					if ( $front && 'publish' === get_post_status( $front ) ) {
						return $front;
					}
					$post_type = 'page';
				} else {
					$post_type = 0 === strpos( $target, 'pt:' ) ? substr( $target, 3 ) : 'post';
					// What its display conditions show it on wins over the target:
					// "All of a post type › Doctor" previews a doctor, "Particular
					// Post / Page" that very post. A template made from "Single
					// (Post / Page)" keeps the target `pt:post` after its rule is
					// set to Doctor, and previewed against Posts — none here — so
					// the canvas fell back to the template itself.
					$conditions = get_post_meta( $template_id, UiChemy_Template_CPT::META_CONDITIONS, true );
					$rules      = ( is_array( $conditions ) && isset( $conditions['rules'] ) && is_array( $conditions['rules'] ) ) ? $conditions['rules'] : array();
					foreach ( $rules as $rule ) {
						if ( ! is_array( $rule ) || ( isset( $rule['match'] ) && 'exclude' === $rule['match'] ) || empty( $rule['value'] ) ) {
							continue;
						}
						$rule_type = isset( $rule['type'] ) ? (string) $rule['type'] : '';
						if ( 'singular' === $rule_type ) {
							$id = absint( $rule['value'] );
							if ( $id && 'publish' === get_post_status( $id ) ) {
								return $id;
							}
						} elseif ( 'post_type' === $rule_type && post_type_exists( (string) $rule['value'] ) ) {
							$post_type = (string) $rule['value'];
							break;
						}
					}
				}
			} else {
				return 0;
			}

			if ( ! post_type_exists( $post_type ) ) {
				return 0;
			}

			// Limited to specific posts: preview one the template will really be
			// shown on.
			$conditions = get_post_meta( $template_id, UiChemy_Template_CPT::META_CONDITIONS, true );
			if ( is_array( $conditions ) && isset( $conditions['scope'] ) && 'specific' === $conditions['scope'] && ! empty( $conditions['include'] ) ) {
				foreach ( (array) $conditions['include'] as $id ) {
					$id = absint( $id );
					if ( $id && 'publish' === get_post_status( $id ) && $post_type === get_post_type( $id ) ) {
						return $id;
					}
				}
			}

			$ids = get_posts(
				array(
					'post_type'      => $post_type,
					'post_status'    => 'publish',
					'posts_per_page' => 1,
					'orderby'        => 'date',
					'order'          => 'DESC',
					'fields'         => 'ids',
					'no_found_rows'  => true,
				)
			);

			return empty( $ids ) ? 0 : (int) $ids[0];
		}

		/**
		 * Render an isolated, full-page canvas preview of one template when the
		 * request carries a valid `uichemy_tb_preview` id + nonce and the user may
		 * edit it. Bypasses active status / display conditions so drafts can be
		 * previewed, and renders WITHOUT the theme header/footer so the template is
		 * seen on its own. Ends the request.
		 *
		 * @return void
		 */
		public static function maybe_preview() {
			if ( is_admin() ) {
				return;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce is verified explicitly below.
			$id = isset( $_GET['uichemy_tb_preview'] ) ? absint( $_GET['uichemy_tb_preview'] ) : 0;
			if ( ! $id ) {
				return;
			}

			$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
			if ( ! wp_verify_nonce( $nonce, 'uichemy_tb_preview_' . $id ) ) {
				return;
			}

			if ( ! current_user_can( 'edit_post', $id )
				|| ! class_exists( 'UiChemy_Template_Store' )
				|| ! UiChemy_Template_Store::is_template( $id )
			) {
				return;
			}

			self::$render_id = $id;
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_elementor_styles' ), 5 );
			// Before the footer prints its scripts: see enqueue_elementor_preview_scripts().
			add_action( 'wp_footer', array( __CLASS__, 'enqueue_elementor_preview_scripts' ), 5 );
			// Keep the preview canvas clean — no admin bar chrome over the template.
			add_filter( 'show_admin_bar', '__return_false' );
			// ...nor the room WordPress makes for it. The bump styles
			// (`html { margin-top: 32px }`, 46px on narrow screens) are queued on
			// the admin bar's earlier answer, so they still printed with no bar to
			// make room for, and every template sat on an empty strip — in the
			// block editor that strip was drawn above the page's header.
			remove_action( 'wp_enqueue_scripts', 'wp_enqueue_admin_bar_bump_styles' );
			remove_action( 'wp_head', '_admin_bar_bump_cb' );

			include UICHEMY_PATH . 'includes/theme-builder/views/preview.php';
			exit;
		}

		/**
		 * Swap the theme template for our full-page view when a UiChemy template
		 * applies to this request. Handles every full-page location:
		 *  - error_404: any not-found request.
		 *  - single_product: a single WooCommerce product (Woo active).
		 *  - single: a single post/page matching its display conditions.
		 *  - order_received: the WooCommerce thank-you endpoint (Woo active).
		 *  - search: the search-results request.
		 *  - product_archive: the WooCommerce shop / product taxonomy (Woo active).
		 *  - archive: any post/term archive or the blog posts index.
		 * All wrap the template's content in the theme header/footer (which, on a
		 * supported theme, are themselves UiChemy header/footer templates).
		 *
		 * @param string $template The template path WordPress resolved.
		 * @return string
		 */
		public static function maybe_render_template( $template ) {
			if ( is_admin() || self::is_elementor_preview() ) {
				return $template;
			}

			// An earlier filter already printed the whole page and returned ''
			// so nothing else renders — WooCommerce's coming-soon screen on a
			// block theme does this. A template here would print under it (J2-01).
			if ( '' === $template ) {
				return $template;
			}

			// A template's own URL is where the Composer Builder's canvas loads
			// it. It is a single view, so without this an active "single"
			// template matching everything would replace the template being
			// edited with a different one.
			if ( class_exists( 'UiChemy_Template_CPT' ) && is_singular( UiChemy_Template_CPT::POST_TYPE ) ) {
				return $template;
			}

			// Elementor is NOT required to swap a full page. A uichemy_template is
			// rendered by UiChemy's own engine, and Composer sections come from
			// whichever builder authored them — so gating the whole injector on
			// \Elementor\Plugin meant that on Bricks and block-editor sites a
			// single / 404 / archive template was created, stored and rendered
			// correctly and then never reached a visitor.
			if ( ! class_exists( 'UiChemy_Template_Resolver' ) ) {
				return $template;
			}

			// Resolve the most specific applicable full-page location. Order
			// matters: WooCommerce product/shop checks run before the generic
			// singular/archive checks (a product page is also is_singular(); the
			// shop is also is_archive()), so the Woo-specific template wins.
			$id = 0;
			if ( is_404() ) {
				$id = UiChemy_Template_Resolver::resolve( 'error_404' );
			} elseif ( function_exists( 'is_product' ) && is_product() ) {
				$id = UiChemy_Template_Resolver::resolve( 'single_product' );
			} elseif ( self::is_order_received() ) {
				// Checked BEFORE the singular branch, and deliberately not by
				// relaxing is_protected_singular(): order-received is also
				// is_checkout(), so leaving that guard alone keeps a generic
				// "single" template out of the thank-you page while still allowing
				// a template built for it. Only the order_received type resolves
				// here — nothing else can claim the endpoint. A visitor Woo would
				// not show the order to keeps Woo's page (login / verify email).
				if ( class_exists( 'UiChemy_Woo_Tags' ) && UiChemy_Woo_Tags::viewable_received_order() ) {
					$id = UiChemy_Template_Resolver::resolve( 'order_received' );
				}
			} elseif ( is_singular() && ! self::is_protected_singular() ) {
				// A single template applies to single post/page views whose
				// display conditions match (entire = all singular views), EXCEPT
				// the functional WooCommerce pages guarded by is_protected_singular()
				// — a generic single template must never silently replace them.
				$id = UiChemy_Template_Resolver::resolve( 'single' );
			} elseif ( is_search() ) {
				$id = UiChemy_Template_Resolver::resolve( 'search' );
			} elseif ( self::is_woo_product_archive() ) {
				$id = UiChemy_Template_Resolver::resolve( 'product_archive' );
				if ( ! $id ) {
					// No Product Archive template: the Shop page's own UiChemy design, when
					// it has one. See designed_shop_page().
					$id = self::designed_shop_page();
				}
			} elseif ( is_archive() || is_home() ) {
				// Any post/term archive: category, tag, taxonomy, author, date,
				// post-type archive, and the blog posts index.
				$id = UiChemy_Template_Resolver::resolve( 'archive' );
			}

			if ( ! $id ) {
				return $template;
			}

			self::$render_id = $id;

			// Guarantee Elementor's base frontend stylesheet is present. This is
			// static-guarded inside Elementor, so it is a safe no-op if Elementor
			// already enqueued it for this request. Registered here (before the
			// view calls get_header() → wp_head) so it prints in <head>.
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_elementor_styles' ), 5 );

			return UICHEMY_PATH . 'includes/theme-builder/views/fullpage.php';
		}

		/**
		 * Enqueue Elementor's base frontend styles (container/flex utilities etc.).
		 *
		 * @return void
		 */
		public static function enqueue_elementor_styles() {
			self::enqueue_styles_for( array( self::$render_id ) );
		}

		/**
		 * The isolated preview of a template made in the page-builder plugin's
		 * editor: that plugin's front-end scripts with their settings. The preview
		 * page itself is not one of its pages, so the template's widgets queued its
		 * front-end script while they rendered, without the settings the script
		 * reads first, and the Theme Builder screen logged a "config is not
		 * defined" error from that frame (OM-05). The plugin's own public
		 * enqueue_scripts() queues both.
		 *
		 * @return void
		 */
		public static function enqueue_elementor_preview_scripts() {
			$id = (int) self::$render_id;
			if ( ! $id || ! class_exists( 'UiChemy_Template_CPT' ) || 'elementor' !== UiChemy_Template_CPT::editor_for( $id ) ) {
				return;
			}
			if ( ! class_exists( '\Elementor\Plugin' ) || ! isset( \Elementor\Plugin::$instance->frontend ) || ! is_callable( array( \Elementor\Plugin::$instance->frontend, 'enqueue_scripts' ) ) ) {
				return;
			}
			\Elementor\Plugin::$instance->frontend->enqueue_scripts();
		}

		/**
		 * The base stylesheets the given templates' builders need, and only those.
		 *
		 * Elementor's frontend styles (its kit, Font Awesome, eicons and the
		 * kit's Google fonts) for an Elementor template, the block library for a
		 * Gutenberg one. A Composer Builder template needs neither — its renderer
		 * prints its own code — yet both used to load on every page that had a
		 * header, footer or full-page template: six render-blocking stylesheets
		 * and two font families the page never used.
		 *
		 * @param int[] $ids Template post IDs (0 / empty ones are skipped).
		 * @return void
		 */
		public static function enqueue_styles_for( array $ids ) {
			$need_elementor = false;
			$need_blocks    = false;
			foreach ( $ids as $id ) {
				$id = (int) $id;
				if ( ! $id ) {
					continue;
				}
				$editor = class_exists( 'UiChemy_Template_CPT' ) ? UiChemy_Template_CPT::editor_for( $id ) : 'elementor';
				// A Composer template the renderer cannot draw falls back to its
				// post_content mirror, which is block markup (render_template_html).
				if ( 'composer' === $editor && ! ( class_exists( 'Uich_CB_Render' ) && Uich_CB_Render::renderer_available() ) ) {
					$editor = 'gutenberg';
				}
				if ( 'elementor' === $editor ) {
					$need_elementor = true;
				} elseif ( 'gutenberg' === $editor ) {
					$need_blocks = true;
				}
			}
			if ( $need_elementor && class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->frontend ) ) {
				\Elementor\Plugin::$instance->frontend->enqueue_styles();
			}
			if ( $need_blocks ) {
				self::enqueue_block_styles();
			}
		}

		/**
		 * Ensure the core block-library styles are present (for Gutenberg-authored
		 * templates). Per-block "supports" styles are printed inline by WordPress.
		 *
		 * @return void
		 */
		public static function enqueue_block_styles() {
			foreach ( array( 'wp-block-library', 'wp-block-library-theme', 'global-styles' ) as $handle ) {
				if ( wp_style_is( $handle, 'registered' ) && ! wp_style_is( $handle, 'enqueued' ) ) {
					wp_enqueue_style( $handle );
				}
			}
			self::enqueue_block_addon_css( self::$render_id );
		}

		/**
		 * Per-template CSS from the block addons a Gutenberg template was built with.
		 *
		 * Nexter Blocks / The Plus Addons keep every block's styling in ONE file per
		 * post (plus-css-<post id>.css) and enqueue it for the post the main query
		 * resolved. A header or footer template is never that post — it is a
		 * uichemy_template rendered beside the page — so nothing asked for its
		 * stylesheet and the template came out as unstyled raw markup. Asking for it
		 * explicitly is what the block addon's own theme-builder integration does.
		 *
		 * @param int $id Template post ID.
		 * @return void
		 */
		public static function enqueue_block_addon_css( $id ) {
			$id = (int) $id;
			if ( ! $id || ! class_exists( 'UiChemy_Template_CPT' ) ) {
				return;
			}
			if ( 'gutenberg' !== UiChemy_Template_CPT::editor_for( $id ) ) {
				return;
			}
			if ( ! class_exists( 'Tpgb_Core_Init_Blocks' ) ) {
				return;
			}
			$tpgb = Tpgb_Core_Init_Blocks::get_instance();
			if ( $tpgb && is_callable( array( $tpgb, 'enqueue_post_css' ) ) ) {
				// Generates the file on the first request when it is missing.
				$tpgb->enqueue_post_css( $id );
			}
		}

		/**
		 * The Elementor content for the current render target, with its CSS
		 * inlined ($with_css = true) so styling survives even though the enqueue
		 * happens after wp_head on this path.
		 *
		 * @return string Rendered HTML ('' when nothing to render).
		 */
		public static function get_render_html() {
			return self::get_render_html_for( self::$render_id );
		}

		/**
		 * The Elementor content for a specific template ID, CSS inlined.
		 *
		 * Shared by every location handler (404 view, header/footer shim, block
		 * template-part interception). $with_css = true so the template's own CSS
		 * travels inline — essential on paths where the enqueue would land after
		 * wp_head (e.g. a header rendered inside the theme's header.php).
		 *
		 * @param int $id Template post ID.
		 * @return string Rendered HTML ('' when nothing to render).
		 */
		public static function get_render_html_for( $id ) {
			$id = (int) $id;
			if ( ! $id ) {
				return '';
			}

			// A template is language-neutral, so its text is translated while it renders
			// (UiChemy_I18n_Strings). The scope is what keeps ordinary pages out of that path.
			$scoped = class_exists( 'UiChemy_I18n_Strings' );
			if ( $scoped ) {
				UiChemy_I18n_Strings::enter( $id );
			}
			// Dynamic data in the template is judged by the TEMPLATE's author, not by the
			// author of the page it is shown on (Uich_Dynamic::author_trusted()).
			$doc = class_exists( 'Uich_Dynamic' ) && method_exists( 'Uich_Dynamic', 'push_document' );
			if ( $doc ) {
				Uich_Dynamic::push_document( $id );
			}
			self::$rendering[] = $id;
			// Post content a template outputs belongs to the page, not the template.
			if ( 1 === count( self::$rendering ) ) {
				add_filter( 'the_content', array( __CLASS__, 'enter_post_content' ), -PHP_INT_MAX );
				add_filter( 'the_content', array( __CLASS__, 'leave_post_content' ), PHP_INT_MAX );
			}
			try {
				return self::render_template_html( $id );
			} finally {
				// Drop any post-content marker left open, then this template.
				while ( self::$rendering && 0 === end( self::$rendering ) ) {
					array_pop( self::$rendering );
					self::pop_content_doc();
				}
				array_pop( self::$rendering );
				if ( ! self::$rendering ) {
					remove_filter( 'the_content', array( __CLASS__, 'enter_post_content' ), -PHP_INT_MAX );
					remove_filter( 'the_content', array( __CLASS__, 'leave_post_content' ), PHP_INT_MAX );
				}
				if ( $doc ) {
					Uich_Dynamic::pop_document();
				}
				if ( $scoped ) {
					UiChemy_I18n_Strings::leave();
				}
			}
		}

		/**
		 * Render a template's markup with the editor that authored it.
		 *
		 * @param int $id Template post ID.
		 * @return string
		 */
		private static function render_template_html( $id ) {
			$editor = class_exists( 'UiChemy_Template_CPT' ) ? UiChemy_Template_CPT::editor_for( $id ) : 'elementor';

			// The Composer Builder renders from its stored document through the
			// same renderer the builder's canvas uses, so a header looks the same
			// on the site as it did in the editor. Without the canvas markers
			// (false): this is a template embedded in some other page, and on
			// that page's canvas the bridge must not mistake it for the page.
			// The post_content mirror is the fallback, for a document the
			// renderer returns nothing for.
			if ( 'composer' === $editor ) {
				$html = class_exists( 'Uich_CB_Render' ) && Uich_CB_Render::renderer_available()
					? Uich_CB_Render::render_page( $id, false )
					: '';
				if ( '' !== $html ) {
					return $html;
				}
				$editor = 'gutenberg';
			}

			if ( 'gutenberg' === $editor ) {
				$post = get_post( $id );
				if ( ! $post ) {
					return '';
				}
				// Render the block content. Block "supports" inline styles print
				// alongside the markup; base block-library CSS is enqueued via
				// enqueue_block_styles(). Shortcodes run on what the author wrote
				// (template_markup_shortcodes()), never over the finished page, so
				// text a block prints (a comment author's name, a post title) is
				// never read as a shortcode.
				self::$block_templates[] = (int) $id;
				if ( 1 === count( self::$block_templates ) ) {
					add_filter( 'render_block_data', array( __CLASS__, 'block_markup_shortcodes' ), 10, 3 );
					add_filter( 'render_block', array( __CLASS__, 'rendered_block_shortcodes' ), 10, 2 );
				}
				try {
					return do_blocks( self::template_markup_shortcodes( (string) $post->post_content ) );
				} finally {
					array_pop( self::$block_templates );
					if ( ! self::$block_templates ) {
						remove_filter( 'render_block_data', array( __CLASS__, 'block_markup_shortcodes' ), 10 );
						remove_filter( 'render_block', array( __CLASS__, 'rendered_block_shortcodes' ), 10 );
						self::$deferred_shortcode_blocks = array();
					}
				}
			}

			// Bricks renders its elements only inside its own page render, which a
			// uichemy_template never goes through. The Composer element's own
			// render is just the shared renderer, so call that directly and get
			// identical markup without booting Bricks' frontend.
			if ( 'bricks' === $editor ) {
				if ( ! class_exists( 'UiChemy_Builder_Registry' ) || ! class_exists( 'UiChemy_Section_Ops' ) ) {
					return '';
				}
				$driver = UiChemy_Builder_Registry::get( 'bricks' );

				// Section JS goes to the footer, after GSAP, as on a Bricks page.
				return $driver ? UiChemy_Section_Ops::render_html_for( $driver, $id, 'content', array( 'UiChemy_Bricks_Driver', 'queue_footer_js' ) ) : '';
			}

			if ( ! class_exists( '\Elementor\Plugin' ) ) {
				return '';
			}
			return \Elementor\Plugin::$instance->frontend->get_builder_content_for_display( $id, true );
		}

		/**
		 * Whether a block rendering now belongs to a block editor template
		 * (not to the page content a Post Content block prints inside it).
		 *
		 * @return bool
		 */
		private static function in_block_template() {
			return self::$block_templates && self::current_rendering_template() === (int) end( self::$block_templates );
		}

		/**
		 * Run shortcodes on a block editor template's own markup, before its
		 * blocks render, so a shortcode can wrap whole blocks ([x] … blocks …
		 * [/x]) as it did up to 5.9.1, while text the blocks print later never
		 * runs as a shortcode.
		 *
		 * Kept out of this pass, and put back as written:
		 * - block delimiters (`<!-- wp:… {attributes} -->`), so a shortcode is
		 *   never run inside a block's JSON attributes;
		 * - a Shortcode block whose shortcodes start and end inside it. It runs
		 *   after the block's own wpautop (rendered_block_shortcodes()), so the
		 *   shortcode's HTML is not given p and br tags. One that opens or closes
		 *   a wrapper across other blocks stays in this pass.
		 *
		 * @param string $markup Template post_content.
		 * @return string
		 */
		private static function template_markup_shortcodes( $markup ) {
			if ( false === strpos( $markup, '[' ) ) {
				return $markup;
			}
			$kept  = array();
			$token = static function ( $text ) use ( &$kept ) {
				$key          = '<!--uich-tpl-keep-' . count( $kept ) . '-->';
				$kept[ $key ] = $text;
				return $key;
			};

			if ( preg_match_all( '#<!--\s+wp:(?:core/)?shortcode(?:\s+\{.*?\})?\s+-->(.*?)<!--\s+/wp:(?:core/)?shortcode\s+-->#s', $markup, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
				$out  = '';
				$last = 0;
				foreach ( $m as $match ) {
					list( $whole, $at ) = $match[0];
					$inner               = $match[1][0];
					$out                .= substr( $markup, $last, $at - $last );
					$last                = $at + strlen( $whole );
					if ( self::shortcode_block_self_contained( $inner, substr( $markup, $last ) ) ) {
						self::$deferred_shortcode_blocks[ md5( $inner ) ] = true;
						$out .= $token( $whole );
					} else {
						$out .= $whole;
					}
				}
				$markup = $out . substr( $markup, $last );
			}

			$markup = preg_replace_callback(
				'#<!--\s+/?wp:.*?-->#s',
				static function ( $m ) use ( $token ) {
					return $token( $m[0] );
				},
				$markup
			);

			return strtr( do_shortcode( $markup ), $kept );
		}

		/**
		 * Whether a Shortcode block's shortcodes all start and end inside it: no
		 * closing tag of its own, and no tag it opens is closed further on.
		 *
		 * @param string $inner Shortcode block text.
		 * @param string $after Template markup after the block.
		 * @return bool
		 */
		private static function shortcode_block_self_contained( $inner, $after ) {
			if ( false !== strpos( $inner, '[/' ) ) {
				return false;
			}
			if ( preg_match_all( '/(?<!\[)\[([a-zA-Z0-9_-]+)(?=[\s\]\/])/', $inner, $tags ) ) {
				foreach ( array_unique( $tags[1] ) as $tag ) {
					if ( false !== stripos( $after, '[/' . $tag . ']' ) ) {
						return false;
					}
				}
			}
			return true;
		}

		/**
		 * Whether a parsed block renders inside a synced pattern (its markup is
		 * the pattern's, which template_markup_shortcodes() never saw).
		 *
		 * @param mixed $parent Parent WP_Block, or null at the top level.
		 * @return bool
		 */
		private static function inside_pattern( $parent ) {
			if ( ! $parent instanceof WP_Block ) {
				return false;
			}
			$pb = $parent->parsed_block;
			return ( isset( $pb['blockName'] ) && 'core/block' === $pb['blockName'] ) || ! empty( $pb['uichInPattern'] );
		}

		/**
		 * `render_block_data` while a block editor template renders: inside a
		 * synced pattern, shortcodes in each block's own markup (what the author
		 * wrote, never what a dynamic block prints) run before the block renders.
		 * The template's own blocks had theirs run by template_markup_shortcodes().
		 *
		 * @param array $parsed Parsed block.
		 * @param array $source Parsed block before other filters.
		 * @param mixed $parent Parent WP_Block, or null.
		 * @return array
		 */
		public static function block_markup_shortcodes( $parsed, $source = null, $parent = null ) {
			if ( ! is_array( $parsed ) || ! self::in_block_template() || ! self::inside_pattern( $parent ) ) {
				return $parsed;
			}
			$parsed['uichInPattern'] = true;
			$name                    = isset( $parsed['blockName'] ) ? $parsed['blockName'] : null;
			if ( 'core/shortcode' === $name || 'uichemy/composer' === $name || empty( $parsed['innerContent'] ) || ! is_array( $parsed['innerContent'] ) ) {
				return $parsed;
			}
			$changed = false;
			foreach ( $parsed['innerContent'] as $i => $chunk ) {
				if ( is_string( $chunk ) && false !== strpos( $chunk, '[' ) ) {
					$parsed['innerContent'][ $i ] = do_shortcode( $chunk );
					$changed                      = true;
				}
			}
			if ( $changed && empty( $parsed['innerBlocks'] ) ) {
				$parsed['innerHTML'] = implode( '', array_filter( $parsed['innerContent'], 'is_string' ) );
			}
			return $parsed;
		}

		/**
		 * `render_block` while a block editor template renders: shortcodes run on
		 * the output of the UiChemy Composer block (author HTML; its dynamic
		 * values are made inert) and of a Shortcode block that was kept for after
		 * its wpautop (template_markup_shortcodes()) or sits in a synced pattern.
		 *
		 * @param string $html  Rendered block.
		 * @param array  $block Parsed block.
		 * @return string
		 */
		public static function rendered_block_shortcodes( $html, $block ) {
			$name = is_array( $block ) && isset( $block['blockName'] ) ? $block['blockName'] : null;
			if ( ( 'core/shortcode' !== $name && 'uichemy/composer' !== $name ) || ! is_string( $html ) || false === strpos( $html, '[' ) || ! self::in_block_template() ) {
				return $html;
			}
			if ( 'core/shortcode' === $name && empty( $block['uichInPattern'] ) ) {
				$inner = isset( $block['innerHTML'] ) ? (string) $block['innerHTML'] : '';
				if ( empty( self::$deferred_shortcode_blocks[ md5( $inner ) ] ) ) {
					return $html;
				}
			}
			return do_shortcode( $html );
		}

		/**
		 * The template post ID selected for the current render.
		 *
		 * @return int
		 */
		public static function get_current_render_id() {
			return (int) self::$render_id;
		}

		/**
		 * Whether the current singular request is a functional page a generic
		 * "single" template must never take over: the WooCommerce cart, checkout
		 * or my-account page. These carry core store flows (add-to-cart, payment,
		 * order history) that a theme-builder template would silently replace,
		 * breaking purchasing. Single *products* are intentionally NOT protected —
		 * they are designed via the single_product location, checked earlier.
		 *
		 * The order-received endpoint is also is_checkout(), so it is protected
		 * here too, and that is on purpose: it keeps a generic "single" template
		 * off the thank-you page. A template written FOR it still applies, because
		 * is_order_received() is checked before this guard is consulted.
		 *
		 * Always false when WooCommerce is inactive (the conditionals are absent),
		 * so non-Woo sites are unaffected.
		 *
		 * @return bool
		 */
		private static function is_protected_singular() {
			if ( function_exists( 'is_cart' ) && is_cart() ) {
				return true;
			}
			if ( function_exists( 'is_checkout' ) && is_checkout() ) {
				return true;
			}
			if ( function_exists( 'is_account_page' ) && is_account_page() ) {
				return true;
			}
			return false;
		}

		/**
		 * Whether this request is the WooCommerce order-received (thank-you)
		 * endpoint.
		 *
		 * This is the one point in the purchase flow UiChemy will take over: the
		 * order already exists and payment has been handled, so replacing the view
		 * cannot lose a sale. It can still lose the `woocommerce_thankyou` output —
		 * bank-transfer instructions, conversion tracking, a gateway's own
		 * confirmation — which is why a template for this type should carry
		 * <uichemy-woo-thankyou />.
		 *
		 * Always false when WooCommerce is inactive.
		 *
		 * @return bool
		 */
		private static function is_order_received() {
			if ( ! function_exists( 'is_order_received_page' ) ) {
				return false;
			}
			return (bool) is_order_received_page();
		}

		/**
		 * The WooCommerce Shop page, when it carries a UiChemy design to show at the
		 * shop's address.
		 *
		 * WooCommerce never shows its Shop page's own content: at that address it
		 * renders the products archive. An imported store whose shop design is a page
		 * ("Shop Page", built with UiChemy and set as the Shop page) showed WooCommerce's
		 * default product grid instead of the design (measured on two stores, on
		 * WordPress and on the headless frontend alike). The design runs its own
		 * product queries, so it is shown as is on the shop's first page; a Product
		 * Archive template, when there is one, still wins, and later pages, product
		 * categories and tags keep the archive.
		 *
		 * @return int Shop page ID, or 0.
		 */
		private static function designed_shop_page() {
			if ( ! function_exists( 'is_shop' ) || ! function_exists( 'wc_get_page_id' ) || ! is_shop() || is_paged() ) {
				return 0;
			}
			$shop = (int) wc_get_page_id( 'shop' );
			if ( $shop <= 0 || 'page' !== get_post_type( $shop ) || 'publish' !== get_post_status( $shop ) || post_password_required( $shop ) ) {
				return 0;
			}
			if ( 'builder' !== get_post_meta( $shop, '_elementor_edit_mode', true ) ) {
				return 0;
			}
			$data = (string) get_post_meta( $shop, '_elementor_data', true );
			if ( false === strpos( $data, '"widgetType":"uichemy-builder"' ) ) {
				return 0;
			}
			// Only a design that lists the products itself replaces the archive. A UiChemy
			// section used as a banner above WooCommerce's own grid keeps that grid.
			return self::design_lists_products( $data ) ? $shop : 0;
		}

		/**
		 * Whether a design runs its own product query (a get_products() loop, or a
		 * query on the product post type).
		 *
		 * @param string $data Elementor data JSON.
		 * @return bool
		 */
		private static function design_lists_products( $data ) {
			$data = stripslashes( (string) $data );
			return false !== strpos( $data, 'get_products' )
				|| 1 === preg_match( '/post_type\W{0,8}product\b/', $data );
		}

		/**
		 * Whether this request is a WooCommerce product archive — the shop page,
		 * a product post-type archive, or a product taxonomy (category/tag/attr).
		 * Always false when WooCommerce is inactive.
		 *
		 * @return bool
		 */
		private static function is_woo_product_archive() {
			if ( ! function_exists( 'is_shop' ) ) {
				return false;
			}
			return is_shop() || is_product_taxonomy() || is_post_type_archive( 'product' );
		}

		/**
		 * Whether we are inside the Elementor editor or its preview iframe.
		 *
		 * @return bool
		 */
		private static function is_elementor_preview() {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only context check, no state change.
			if ( isset( $_GET['elementor-preview'] ) ) {
				return true;
			}
			if ( class_exists( '\Elementor\Plugin' )
				&& isset( \Elementor\Plugin::$instance->preview )
				&& \Elementor\Plugin::$instance->preview->is_preview_mode()
			) {
				return true;
			}
			return false;
		}
	}
}
