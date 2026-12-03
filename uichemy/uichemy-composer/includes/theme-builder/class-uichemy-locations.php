<?php
/**
 * UiChemy_Locations — inject native header/footer templates into theme locations.
 *
 * Three handlers, chosen by environment:
 *
 *  A. Block themes (FSE): filter `render_block` and replace the output of a
 *     `core/template-part` block in the header/footer area with the active
 *     UiChemy template.
 *
 *  B. Classic Elementor-location-aware themes (Hello & similar): those themes
 *     call `elementor_theme_do_location('header'|'footer')` and render their own
 *     part only when it returns false. On free Elementor that function does not
 *     exist, so we define a minimal shim (only when Elementor Pro has not already
 *     defined it — preserving coexistence).
 *
 *  C. Classic themes that fire their OWN header/footer actions with a default
 *     callback attached (e.g. Nexter: `nexter_header` -> nexter_header_template).
 *     We take that exact action + priority, remove the theme's callback and render
 *     the active UiChemy template. If our render is empty the theme's original
 *     callback is called instead, so a location is never left blank.
 *
 * @package UiChemy
 * @subpackage UiChemy/theme-builder
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'UiChemy_Locations' ) ) {

	/**
	 * Header/footer location rendering for classic + block themes.
	 */
	class UiChemy_Locations {

		/**
		 * Theme callbacks removed by Handler C, keyed by location type. Used as the
		 * fallback so a location is never left empty when our render is empty.
		 *
		 * @var array<string, callable|string>
		 */
		private static $replaced_defaults = array();

		/**
		 * Register hooks. No-op in the admin.
		 *
		 * @return void
		 */
		public static function init() {
			if ( is_admin() ) {
				return;
			}

			// Environment detection needs the theme fully set up, so defer to
			// after_setup_theme (fires after plugins_loaded, before templates).
			add_action( 'after_setup_theme', array( __CLASS__, 'register_handlers' ), 20 );

			// Ensure Elementor's base frontend CSS is present whenever a
			// header/footer will render (static-guarded inside Elementor).
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'maybe_enqueue_styles' ), 5 );

			// Front-end admin-bar shortcuts to edit whichever UiChemy templates
			// render on the current page.
			add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar_links' ), 100 );

			// Keep a post-type-scoped search actually scoped. Priority 99 so this
			// runs after other plugins' pre_get_posts: WooCommerce, SEO and
			// filter plugins all widen or rewrite the main search query, and a
			// "Product Search" template that renders a list with blog posts in it
			// is the exact complaint this targets.
			add_action( 'pre_get_posts', array( __CLASS__, 'scope_search_to_post_type' ), 99 );
		}

		/**
		 * Hold a post-type-scoped search to that post type.
		 *
		 * Only acts when the request already names ONE post type (so a bare
		 * `/?s=term` stays a site-wide search and keeps reaching the `any`
		 * fallback template) and a matching `pt:{type}` search template exists.
		 * Without that second check this would silently change search behaviour
		 * on sites that never built a per-type search template at all.
		 *
		 * @param WP_Query $query Query being prepared.
		 * @return void
		 */
		public static function scope_search_to_post_type( $query ) {
			if ( ! $query instanceof WP_Query || ! $query->is_main_query() || ! $query->is_search() ) {
				return;
			}
			if ( ! class_exists( 'UiChemy_Template_Resolver' ) || ! class_exists( 'UiChemy_Template_Store' ) ) {
				return;
			}

			$post_type = UiChemy_Template_Resolver::searched_post_type( $query );
			if ( '' === $post_type ) {
				return;
			}

			$has_template = false;
			foreach ( UiChemy_Template_Store::get_active( 'search' ) as $id ) {
				if ( UiChemy_Template_CPT::target_for( (int) $id ) === 'pt:' . $post_type ) {
					$has_template = true;
					break;
				}
			}
			if ( ! $has_template ) {
				return;
			}

			/**
			 * Filter the post type a scoped search is held to, or return '' to
			 * leave the query untouched.
			 *
			 * @param string   $post_type Post type the search is scoped to.
			 * @param WP_Query $query     The main search query.
			 */
			$post_type = (string) apply_filters( 'uichemy/theme_builder/search_post_type', $post_type, $query );
			if ( '' === $post_type ) {
				return;
			}

			$query->set( 'post_type', $post_type );
		}

		/**
		 * Add "Edit … (UiChemy)" admin-bar links for the templates rendering on
		 * the current front-end request.
		 *
		 * @param WP_Admin_Bar $bar Admin bar instance.
		 * @return void
		 */
		public static function admin_bar_links( $bar ) {
			if ( is_admin() || ! is_admin_bar_showing() ) {
				return;
			}
			// Same reasoning as the template_include gate: these links point at
			// UiChemy's own templates, which exist on every builder.
			if ( ! class_exists( 'UiChemy_Template_Resolver' ) ) {
				return;
			}

			// One resolved brand name for every label below — white-labelled when the
			// site configured it, "UiChemy" otherwise.
			$brand = function_exists( 'uich_brand_name' ) ? uich_brand_name() : __( 'UiChemy', 'uichemy' );

			$candidates = array(
				'header' => sprintf( /* translators: %s: plugin name. */ __( 'Edit Header (%s)', 'uichemy' ), $brand ),
				'footer' => sprintf( /* translators: %s: plugin name. */ __( 'Edit Footer (%s)', 'uichemy' ), $brand ),
			);

			$nodes = array();
			foreach ( $candidates as $type => $label ) {
				$id = UiChemy_Template_Resolver::resolve( $type );
				if ( $id && current_user_can( 'edit_post', $id ) ) {
					$nodes[ $type ] = array(
						'label' => $label,
						'id'    => $id,
					);
				}
			}

			// The full-page template this request actually rendered with, whatever
			// its type. Only `single` and `error_404` were looked up here, so a
			// product, shop, archive, search or order-received page showed just
			// the header and footer — the template drawing the page itself had no
			// link. The admin bar prints after template_include, so the render id
			// is known by now.
			$page_id = class_exists( 'UiChemy_Template_Render' ) ? UiChemy_Template_Render::get_current_render_id() : 0;
			if ( $page_id && current_user_can( 'edit_post', $page_id ) ) {
				$type = (string) get_post_meta( $page_id, UiChemy_Template_CPT::META_TYPE, true );
				$nodes[ 'page-' . ( '' !== $type ? $type : 'template' ) ] = array(
					'label' => sprintf( /* translators: 1: template kind, e.g. "Product", 2: plugin name. */ __( 'Edit %1$s Template (%2$s)', 'uichemy' ), self::template_kind_label( $type ), $brand ),
					'id'    => $page_id,
				);
			}

			if ( empty( $nodes ) ) {
				return;
			}

			$bar->add_node(
				array(
					'id'    => 'uichemy-theme-builder',
					// White-labelled: this node sits in the front-end admin bar, the
					// most visible place our name appeared on a rebranded site.
					/* translators: %s: plugin name (white-labelled when configured). */
					'title' => sprintf( __( '%s Templates', 'uichemy' ), $brand ),
				)
			);

			foreach ( $nodes as $type => $node ) {
				$bar->add_node(
					array(
						'parent' => 'uichemy-theme-builder',
						'id'     => 'uichemy-tb-' . $type,
						'title'  => $node['label'],
						'href'   => UiChemy_Template_CPT::edit_url_for( $node['id'] ),
					)
				);
			}
		}

		/**
		 * The name of a full-page template type, as the admin bar shows it.
		 *
		 * @param string $type Template type (UiChemy_Template_CPT::TYPES).
		 * @return string
		 */
		private static function template_kind_label( $type ) {
			switch ( $type ) {
				case 'single':
					return __( 'Single', 'uichemy' );
				case 'archive':
					return __( 'Archive', 'uichemy' );
				case 'single_product':
					return __( 'Product', 'uichemy' );
				case 'product_archive':
					return __( 'Shop', 'uichemy' );
				case 'order_received':
					return __( 'Order Received', 'uichemy' );
				case 'search':
					return __( 'Search Results', 'uichemy' );
				case 'error_404':
					return __( '404', 'uichemy' );
				default:
					return __( 'Page', 'uichemy' );
			}
		}

		/**
		 * Describe the current theme environment for the admin UI: which handler
		 * applies, whether header/footer rendering is supported, and whether
		 * another theme-builder system is active (coexistence warning).
		 *
		 * Safe to call in the admin (theme is set up by then).
		 *
		 * @return array{type:string,headerFooterSupported:bool,conflicts:string[],woocommerce:bool}
		 */
		public static function environment() {
			if ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) {
				$type      = 'block';
				$supported = true;
			} elseif ( self::is_nexter_theme() ) {
				// Nexter theme: header/footer render through the nexter_header /
				// nexter_footer actions (not the Elementor Locations API); our
				// Nexter handler drives them.
				$type      = 'nexter';
				$supported = true;
			} elseif ( self::theme_uses_elementor_locations() ) {
				// Themes (e.g. Hello Elementor) that gate header/footer on the
				// Elementor Theme Locations API — our shim drives them.
				$type      = 'elementor';
				$supported = true;
			} elseif ( self::has_theme_action_slots() ) {
				// Handler C — theme fires its own header/footer actions (e.g. Nexter)
				// and we take that slot.
				$type      = 'theme-actions';
				$supported = true;
			} else {
				// Generic classic theme with no recognised header/footer hook: those
				// two locations are best-effort only.
				$type      = 'generic';
				$supported = false;
			}

			$conflicts = array();
			if ( class_exists( '\ElementorPro\Plugin' ) || defined( 'ELEMENTOR_PRO_VERSION' ) ) {
				$conflicts[] = 'elementor_pro';
			}
			if ( post_type_exists( 'nxt_builder' ) ) {
				$conflicts[] = 'nexter';
			}

			return array(
				'type'                  => $type,
				'headerFooterSupported' => $supported,
				'conflicts'             => $conflicts,
				'woocommerce'           => class_exists( 'WooCommerce' ),
			);
		}

		/**
		 * Can a header/footer template ACTUALLY render on this site, and if not, why.
		 *
		 * This exists because "active" used to mean "a flag was written". Two of
		 * three independent verification builds shipped with no header and no
		 * footer while `create` returned active:true, `architecture` returned
		 * filled:true and `list` still said active days later. Nothing in any
		 * response contradicted a site that had neither.
		 *
		 * There are exactly two ways that happens, and both are reported here:
		 *
		 *  1. THE THEME HAS NO SLOT. environment() falls through to `generic`
		 *     for a classic theme that neither supports Elementor locations nor
		 *     fires header/footer actions of its own. Nothing is hooked, so
		 *     nothing renders - and the template is still created and flagged.
		 *
		 *  2. ANOTHER BUILDER OWNS THE SLOT. The resolver defers to an active
		 *     Elementor Pro or Nexter template for the same location, which is
		 *     the right call - two headers is worse than one - but it was
		 *     completely silent.
		 *
		 * @param string $type 'header' or 'footer'.
		 * @return array
		 */
		public static function injection_report( $type = 'header' ) {
			$type        = in_array( (string) $type, array( 'header', 'footer' ), true ) ? (string) $type : 'header';
			$environment = self::environment();

			$out = array(
				'theme'          => get_template(),
				'theme_type'     => $environment['type'],
				'block_theme'    => function_exists( 'wp_is_block_theme' ) ? (bool) wp_is_block_theme() : false,
				'supported'      => (bool) $environment['headerFooterSupported'],
				'will_render'    => (bool) $environment['headerFooterSupported'],
				'handler'        => '',
				'blocked_by'     => '',
				'reason'         => '',
				'what_to_do'     => '',
			);

			$handlers = array(
				'block'         => 'A - the core/template-part block for this area is replaced with the UiChemy template.',
				'elementor'     => 'B - the theme calls elementor_theme_do_location(), which UiChemy answers.',
				'nexter'        => 'C - UiChemy takes the theme\'s own header/footer action slot.',
				'theme-actions' => 'C - UiChemy takes the theme\'s own header/footer action slot.',
				'generic'       => '',
			);

			$out['handler'] = isset( $handlers[ $environment['type'] ] ) ? $handlers[ $environment['type'] ] : '';

			if ( ! $out['supported'] ) {
				$out['will_render'] = false;
				$out['blocked_by']  = 'theme';
				$out['reason']      = sprintf(
					'The active theme ("%s") is a classic theme that neither supports Elementor theme locations nor fires header/footer actions of its own, so there is NO SLOT to inject into. A template can be created and flagged active here and it will never appear on any page.',
					get_template()
				);
				$out['what_to_do'] = 'Build the header and footer as ordinary page sections instead (first and last section of each page), or switch to a theme that supports Elementor locations - Hello Elementor - or a block theme.';

				return $out;
			}

			// Handler B renders through elementor_theme_do_location(), and UiChemy
			// only owns that function when nothing else has declared it. Elementor
			// Pro declares the real one, and Pro's implementation serves Pro's own
			// documents and knows nothing about a uichemy_template - so on a
			// locations-API theme WITH Pro installed, a UiChemy header is created,
			// flagged active, and never called. This is reported, not worked
			// around: the alternative is monkey-patching another plugin's render
			// pipeline.
			// Elementor Pro owning elementor_theme_do_location() is the one case
			// UiChemy genuinely cannot win from here: the function is another
			// plugin's, it serves only Pro's own documents, and taking it would
			// mean monkey-patching Pro's render pipeline. Still reported honestly
			// rather than silently producing nothing.
			if ( 'elementor' === $environment['type'] && ! self::owns_do_location() ) {
				$out['will_render'] = false;
				$out['blocked_by']  = 'elementor_pro_owns_location_api';
				$out['reason']      = 'This theme renders its header and footer through elementor_theme_do_location(), and Elementor Pro owns that function on this site. Pro\'s implementation only serves Pro\'s own theme-builder templates, so a UiChemy template in this slot is never asked for - it is created, flagged active, and silently skipped.';
				$out['what_to_do']  = sprintf( 'Build the %s with Elementor Pro\'s own theme builder (uichemy-composer/template action="create"), which does render here - or build it as ordinary page sections. Deactivating Elementor Pro would also hand the slot back to UiChemy, but do not do that on the user\'s behalf.', $type );

				return $out;
			}

			// A competing system holding this slot is no longer a blocker: UiChemy
			// takes it and displaces the incumbent. Reported so the caller can tell
			// the user what was replaced, but will_render stays TRUE.
			if ( class_exists( 'UiChemy_Template_Resolver' )
				&& method_exists( 'UiChemy_Template_Resolver', 'competing_system_owns' )
				&& UiChemy_Template_Resolver::competing_system_owns( $type )
			) {
				$out['replaces'] = sprintf(
					'Another theme-builder system also has an active %1$s template. UiChemy takes the slot and that %1$s will stop appearing while this one is active.',
					$type
				);
			}

			$out['reason'] = sprintf( 'The theme exposes a %s slot and no other builder is claiming it.', $type );

			return $out;
		}

		/**
		 * Whether the elementor_theme_do_location() a theme will call is OURS.
		 *
		 * Answered by reflection rather than by a flag, because the shim is
		 * declared conditionally at `init` 99 and whoever got there first wins.
		 *
		 * @return bool
		 */
		private static function owns_do_location() {
			if ( ! function_exists( 'elementor_theme_do_location' ) ) {
				// Nothing has declared it yet. Our shim is scheduled for init 99
				// and will take it unless Elementor Pro is here to do so first.
				return ! ( class_exists( '\ElementorPro\Plugin' ) || defined( 'ELEMENTOR_PRO_VERSION' ) );
			}

			$file = self::callback_file( 'elementor_theme_do_location' );

			return '' !== $file && false !== strpos( $file, 'class-uichemy-locations.php' );
		}

		/**
		 * Render one template to markup and report whether it produced anything.
		 *
		 * The cheap half of "verify it renders": it exercises the real renderer
		 * rather than echoing back the HTML that was submitted, so an empty
		 * template, a broken widget or a disabled builder shows up here instead
		 * of on the user's home page.
		 *
		 * It does NOT prove the markup reaches a visitor - that depends on the
		 * theme slot, which injection_report() answers - and the two are reported
		 * together for exactly that reason.
		 *
		 * @param int $template_id Template post ID.
		 * @return array
		 */
		public static function render_probe( $template_id ) {
			$template_id = (int) $template_id;

			if ( ! $template_id || ! class_exists( 'UiChemy_Template_Render' ) ) {
				return array(
					'rendered'  => false,
					'bytes'     => 0,
					'reason'    => 'The UiChemy template renderer is not available on this request.',
				);
			}

			$html = (string) UiChemy_Template_Render::get_render_html_for( $template_id );
			$out  = array(
				'rendered' => '' !== trim( $html ),
				'bytes'    => strlen( $html ),
			);

			if ( ! $out['rendered'] ) {
				$out['reason'] = 'The template renders to an EMPTY string. Whatever the theme does with the slot, nothing would appear. Check that the template actually contains a section with markup.';
			}

			return $out;
		}

		/**
		 * Pick and register the right handler for the active theme.
		 *
		 * @return void
		 */
		public static function register_handlers() {
			if ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) {
				// Handler A — block theme.
				add_filter( 'render_block', array( __CLASS__, 'filter_template_part_block' ), 10, 2 );
				return;
			}

			// Handler B — classic Elementor-location-aware theme (Hello & similar).
			// The shim is deferred to a late `init`; see maybe_define_do_location().
			self::schedule_do_location_shim();

			// Handler C — themes that fire their own header/footer actions. Deferred
			// to `wp` because resolving a template evaluates display conditions,
			// which need the main query; `wp` still runs before template loading, so
			// the swap lands before the theme outputs its header.
			add_action( 'wp', array( __CLASS__, 'register_theme_action_handlers' ), 5 );
		}

		/**
		 * Whether the active theme is Nexter (or a Nexter child theme). Used only to
		 * label the environment report — the actual header/footer takeover always
		 * goes through the generic Handler C map below, which already includes
		 * Nexter's hooks by default. get_template() returns the parent slug
		 * ('nexter') for child themes too; the function check is a belt-and-braces
		 * fallback.
		 *
		 * @return bool
		 */
		private static function is_nexter_theme() {
			return 'nexter' === get_template() || function_exists( 'nexter_header_template' );
		}

		/**
		 * Whether THE ACTIVE THEME gates its header/footer on Elementor's Theme
		 * Locations API.
		 *
		 * This used to accept `has_action( 'elementor/theme/register_locations' )`
		 * as proof, and that was the single largest cause of a header being
		 * reported active and never appearing: ELEMENTOR PRO REGISTERS THAT HOOK
		 * ITSELF. So the test was true on every site with Pro installed,
		 * whatever the theme - a plain classic theme that calls neither
		 * elementor_theme_do_location() nor any hook of its own was classified
		 * `elementor`, marked supported, and no handler was ever reached. Two of
		 * three verification builds shipped with no header and no footer this
		 * way, while three separate calls asserted the opposite.
		 *
		 * A theme declares this properly with add_theme_support(). The action is
		 * only accepted as evidence when one of ITS callbacks is a function or
		 * class defined inside the active theme.
		 *
		 * @return bool
		 */
		private static function theme_uses_elementor_locations() {
			if ( current_theme_supports( 'elementor-header-footer' ) ) {
				return true;
			}

			global $wp_filter;

			if ( ! isset( $wp_filter['elementor/theme/register_locations'] ) ) {
				return false;
			}

			$theme_dirs = array_unique( array( get_template_directory(), get_stylesheet_directory() ) );

			foreach ( $wp_filter['elementor/theme/register_locations'] as $callbacks ) {
				foreach ( (array) $callbacks as $callback ) {
					$file = self::callback_file( isset( $callback['function'] ) ? $callback['function'] : null );

					if ( '' === $file ) {
						continue;
					}

					foreach ( $theme_dirs as $dir ) {
						if ( $dir && 0 === strpos( $file, $dir ) ) {
							return true;
						}
					}
				}
			}

			return false;
		}

		/**
		 * The file a hook callback was declared in, or '' when it cannot be told.
		 *
		 * @param mixed $callback Any callable form WordPress stores.
		 * @return string
		 */
		private static function callback_file( $callback ) {
			try {
				if ( is_string( $callback ) && function_exists( $callback ) ) {
					$ref = new ReflectionFunction( $callback );
				} elseif ( $callback instanceof Closure ) {
					$ref = new ReflectionFunction( $callback );
				} elseif ( is_array( $callback ) && isset( $callback[0] ) ) {
					$ref = new ReflectionClass( is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0] );
				} else {
					return '';
				}

				$file = $ref->getFileName();

				return is_string( $file ) ? $file : '';
			} catch ( \Throwable $e ) {
				return '';
			}
		}

		/**
		 * Whether the active theme fires a header/footer action Handler C can take.
		 *
		 * @return bool
		 */
		private static function has_theme_action_slots() {
			foreach ( self::theme_header_footer_actions() as $slots ) {
				foreach ( (array) $slots as $slot ) {
					if ( ! empty( $slot['action'] ) && has_action( $slot['action'] ) ) {
						return true;
					}
				}
			}
			return false;
		}

		/**
		 * Theme header/footer action slots for Handler C, keyed by location type.
		 *
		 * Each slot names the action the theme fires and the default callback it
		 * attaches, so we can take that exact slot (same action, same priority).
		 * Filterable so a theme or site can register its own hooks.
		 *
		 * @return array<string, array<int, array{action:string,default_callback:string}>>
		 */
		public static function theme_header_footer_actions() {
			$map = array(
				'header' => array(
					// Nexter theme.
					array(
						'action'           => 'nexter_header',
						'default_callback' => 'nexter_header_template',
					),
					// Bricks theme. header.php fires `render_header`, and Bricks
					// attaches an INSTANCE method to it, so there is no callable
					// string to remove — the slot is taken by class instead. When
					// both Bricks and UiChemy have a header, UiChemy wins.
					array(
						'action'         => 'render_header',
						'default_class'  => '\\Bricks\\Frontend',
						'default_method' => 'render_header',
					),
					// Astra, GeneratePress and Kadence each fire an action that
					// only prints the site header. Their callbacks differ by
					// version (Astra's header builder is a class, its legacy
					// header a function), so the whole action is taken (J1-01).
					array(
						'action'   => 'astra_header',
						'take_all' => true,
					),
					array(
						'action'   => 'generate_header',
						'take_all' => true,
					),
					array(
						'action'   => 'kadence_header',
						'take_all' => true,
					),
				),
				'footer' => array(
					// Bricks theme — see the header slot above.
					array(
						'action'         => 'render_footer',
						'default_class'  => '\\Bricks\\Frontend',
						'default_method' => 'render_footer',
					),
					array(
						'action'           => 'nexter_footer',
						'default_callback' => 'nexter_footer_template',
					),
					// See the header slots above. GeneratePress prints its footer
					// widgets and its site info as two callbacks; both go.
					array(
						'action'   => 'astra_footer',
						'take_all' => true,
					),
					array(
						'action'   => 'generate_footer',
						'take_all' => true,
					),
					array(
						'action'   => 'kadence_footer',
						'take_all' => true,
					),
				),
			);

			/**
			 * Filter the theme action slots UiChemy takes over for header/footer.
			 *
			 * @param array $map Slots keyed by 'header'/'footer'.
			 */
			$map = apply_filters( 'uichemy/theme_builder/header_footer_actions', $map );

			return is_array( $map ) ? $map : array();
		}

		/**
		 * Handler C — swap the theme's own header/footer callback for ours, but only
		 * for locations where an active UiChemy template actually resolves.
		 *
		 * @return void
		 */
		public static function register_theme_action_handlers() {
			if ( is_admin() || ! class_exists( 'UiChemy_Template_Resolver' ) || ! class_exists( 'UiChemy_Template_Render' ) ) {
				return;
			}

			foreach ( self::theme_header_footer_actions() as $type => $slots ) {
				if ( ! in_array( $type, array( 'header', 'footer' ), true ) || ! is_array( $slots ) ) {
					continue;
				}

				// No active template for this location -> leave the theme alone.
				if ( ! UiChemy_Template_Resolver::resolve( $type ) ) {
					continue;
				}

				foreach ( $slots as $slot ) {
					$action = isset( $slot['action'] ) ? (string) $slot['action'] : '';
					if ( '' === $action || ! has_action( $action ) ) {
						continue;
					}

					$priority = 10;
					$default  = isset( $slot['default_callback'] ) ? $slot['default_callback'] : '';
					if ( $default ) {
						$found = has_action( $action, $default );
						if ( false !== $found ) {
							$priority = (int) $found;
							remove_action( $action, $default, $priority );
							self::$replaced_defaults[ $type ] = $default;
						}
					}

					// An action that only prints the theme's header or footer:
					// every callback on it is the theme's, so all of them go —
					// taken when it fires, so a theme that hooks it late is
					// still replaced.
					if ( ! empty( $slot['take_all'] ) ) {
						add_action(
							$action,
							static function () use ( $action, $type ) {
								$taken = self::detach_all_callbacks( $action );
								if ( $taken ) {
									self::$replaced_defaults[ $type ] = $taken['callback'];
								}
								'header' === $type ? self::render_header_location() : self::render_footer_location();
							},
							PHP_INT_MIN
						);
						continue;
					}

					// A theme that hooks an instance method (Bricks) exposes no
					// callable string to remove, so the slot is taken by class.
					if ( ! empty( $slot['default_class'] ) ) {
						$taken = self::detach_class_callbacks(
							$action,
							(string) $slot['default_class'],
							isset( $slot['default_method'] ) ? (string) $slot['default_method'] : ''
						);
						if ( $taken ) {
							$priority                         = (int) $taken['priority'];
							self::$replaced_defaults[ $type ] = $taken['callback'];
						}
					}

					add_action(
						$action,
						'header' === $type
							? array( __CLASS__, 'render_header_location' )
							: array( __CLASS__, 'render_footer_location' ),
						$priority
					);
				}
			}
		}

		/**
		 * Remove every callback on an action, and hand back the first one (by
		 * priority) so it can still be used as a fallback.
		 *
		 * @param string $action Hook name.
		 * @return array{priority:int,callback:callable}|null The displaced callback.
		 */
		private static function detach_all_callbacks( $action ) {
			global $wp_filter;

			if ( empty( $wp_filter[ $action ] ) || ! isset( $wp_filter[ $action ]->callbacks ) ) {
				return null;
			}

			$displaced = null;
			$callbacks = $wp_filter[ $action ]->callbacks;
			ksort( $callbacks );
			foreach ( $callbacks as $priority => $list ) {
				foreach ( $list as $cb ) {
					// PHP_INT_MIN is UiChemy's own taker (register_theme_action_handlers()).
					if ( null === $displaced && PHP_INT_MIN !== (int) $priority ) {
						$displaced = array(
							'priority' => (int) $priority,
							'callback' => $cb['function'],
						);
					}
					remove_action( $action, $cb['function'], $priority );
				}
			}

			return $displaced;
		}

		/**
		 * Remove every callback on an action that belongs to a given class, and
		 * hand back the one we displaced so it can still be used as a fallback.
		 *
		 * WordPress can only remove a callback you can name, and an instance
		 * method is only nameable if you hold the same object. Bricks keeps its
		 * \Bricks\Frontend instance private, so the registry is walked instead
		 * and matched on the object's class — which is also more robust than
		 * holding a reference, since it keeps working if Bricks re-instantiates.
		 *
		 * @param string $action Hook name.
		 * @param string $class  Fully-qualified class whose callbacks to remove.
		 * @param string $method Optional method name to narrow the match.
		 * @return array{priority:int,callback:callable}|null The displaced callback.
		 */
		private static function detach_class_callbacks( $action, $class, $method = '' ) {
			global $wp_filter;

			if ( empty( $wp_filter[ $action ] ) || ! isset( $wp_filter[ $action ]->callbacks ) ) {
				return null;
			}

			$class    = ltrim( (string) $class, '\\' );
			$displaced = null;

			foreach ( $wp_filter[ $action ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $cb ) {
					$fn = isset( $cb['function'] ) ? $cb['function'] : null;
					if ( ! is_array( $fn ) || ! isset( $fn[0], $fn[1] ) || ! is_object( $fn[0] ) ) {
						continue;
					}
					if ( ltrim( get_class( $fn[0] ), '\\' ) !== $class ) {
						continue;
					}
					if ( '' !== $method && $fn[1] !== $method ) {
						continue;
					}

					remove_action( $action, $fn, $priority );
					// Keep the FIRST one displaced: that is the theme's own output,
					// and the one render_theme_action_location() falls back to when
					// UiChemy turns out to have nothing to render.
					if ( null === $displaced ) {
						$displaced = array(
							'priority' => (int) $priority,
							'callback' => $fn,
						);
					}
				}
			}

			return $displaced;
		}

		/**
		 * Handler C header callback.
		 *
		 * @return void
		 */
		public static function render_header_location() {
			self::render_theme_action_location( 'header' );
		}

		/**
		 * Handler C footer callback.
		 *
		 * @return void
		 */
		public static function render_footer_location() {
			self::render_theme_action_location( 'footer' );
		}

		/**
		 * Output the active UiChemy template for a theme-action location, falling
		 * back to the theme's own callback when we have nothing to show — a location
		 * must never end up empty just because we claimed it.
		 *
		 * @param string $type 'header' or 'footer'.
		 * @return void
		 */
		private static function render_theme_action_location( $type ) {
			static $done = array();
			if ( isset( $done[ $type ] ) ) {
				return;
			}
			$done[ $type ] = true;

			$id   = UiChemy_Template_Resolver::resolve( $type );
			$html = $id ? UiChemy_Template_Render::get_render_html_for( $id ) : '';

			if ( '' !== $html ) {
				echo self::mark_for_builder_canvas( $html, $type, $id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Trusted Elementor/UiChemy builder output.
				return;
			}

			if ( ! empty( self::$replaced_defaults[ $type ] ) && is_callable( self::$replaced_defaults[ $type ] ) ) {
				call_user_func( self::$replaced_defaults[ $type ] );
			}
		}

		/**
		 * Replace a block theme's header/footer template-part output with the
		 * active UiChemy template.
		 *
		 * @param string $html  Rendered block HTML.
		 * @param array  $block Parsed block.
		 * @return string
		 */
		public static function filter_template_part_block( $html, $block ) {
			if ( empty( $block['blockName'] ) || 'core/template-part' !== $block['blockName'] ) {
				return $html;
			}

			$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
			$area  = isset( $attrs['area'] ) ? (string) $attrs['area'] : '';
			$slug  = isset( $attrs['slug'] ) ? (string) $attrs['slug'] : '';

			$type = '';
			if ( 'header' === $area || 'header' === $slug ) {
				$type = 'header';
			} elseif ( 'footer' === $area || 'footer' === $slug ) {
				$type = 'footer';
			}

			if ( '' === $type || ! class_exists( 'UiChemy_Template_Resolver' ) ) {
				return $html;
			}

			$id = UiChemy_Template_Resolver::resolve( $type );
			if ( ! $id ) {
				return $html;
			}

			$rendered = UiChemy_Template_Render::get_render_html_for( $id );
			return ( '' !== $rendered ) ? self::mark_for_builder_canvas( $rendered, $type, $id ) : $html;
		}

		/**
		 * Render (echo) the active UiChemy template for an Elementor theme
		 * location, matching the `elementor_theme_do_location()` contract:
		 * returns true when we output a template (theme skips its own), false
		 * otherwise (theme renders normally).
		 *
		 * @param string $location Elementor location slug (header|footer|single|...).
		 * @return bool
		 */
		public static function do_location( $location ) {
			$map = array(
				'header' => 'header',
				'footer' => 'footer',
			);

			if ( ! isset( $map[ $location ] ) || ! class_exists( 'UiChemy_Template_Resolver' ) ) {
				return false;
			}

			$id = UiChemy_Template_Resolver::resolve( $map[ $location ] );
			if ( ! $id ) {
				return false;
			}

			// Trusted Elementor builder output (CSS inlined). Echoed as-is like
			// Elementor's own location renderer.
			echo self::mark_for_builder_canvas( UiChemy_Template_Render::get_render_html_for( $id ), $map[ $location ], $id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			return true;
		}

		/**
		 * Print the site's header or footer on a page that has no theme around it
		 * (the UiChemy Canvas page template), and report whether anything printed.
		 *
		 * A UiChemy template for the location comes first. When there is none and
		 * Elementor Pro owns `elementor_theme_do_location()`, Pro's own Theme
		 * Builder header / footer is printed instead, the same one the theme would
		 * show on any other page. Without that fallback a Canvas page dropped an
		 * Elementor Pro header set for the entire site while UiChemy was active,
		 * and it came back the moment UiChemy was deactivated.
		 *
		 * @param string $location 'header' or 'footer'.
		 * @return bool
		 */
		public static function do_site_location( $location ) {
			if ( self::do_location( $location ) ) {
				return true;
			}
			if ( ! in_array( $location, array( 'header', 'footer' ), true ) ) {
				return false;
			}
			if ( function_exists( 'elementor_theme_do_location' ) && ! self::owns_do_location() ) {
				return (bool) elementor_theme_do_location( $location );
			}
			return false;
		}

		/**
		 * On the Composer Builder's canvas, tag a header / footer so the canvas
		 * can offer "Edit Header" / "Edit Footer" on hover.
		 *
		 * The page being built cannot edit its header — the header is its own
		 * template, and the canvas deliberately leaves it unpickable — but it is
		 * right there on screen, so the way to it should be too. This wraps the
		 * template in a marker carrying what the canvas needs: which location it
		 * is and the URL that opens it in the editor it was built in
		 * (UiChemy_Template_CPT::edit_url_for — the admin bar's answer, so the
		 * two can never send you to different editors).
		 *
		 * Only on the canvas and only for someone who may edit the template;
		 * everywhere else the markup is returned untouched. `display: contents`
		 * so the wrapper makes no box of its own: a sticky header stays sticky
		 * to the page, not to a div wrapped round it.
		 *
		 * @param string $html Rendered template markup.
		 * @param string $type 'header' or 'footer'.
		 * @param int    $id   Template post ID.
		 * @return string
		 */
		private static function mark_for_builder_canvas( $html, $type, $id ) {
			$id = (int) $id;
			if ( '' === (string) $html || ! $id || ! in_array( $type, array( 'header', 'footer' ), true ) ) {
				return $html;
			}
			if ( ! class_exists( 'Uich_CB_Canvas' ) || ! Uich_CB_Canvas::is_canvas() || ! current_user_can( 'edit_post', $id ) ) {
				return $html;
			}

			$label = 'header' === $type ? __( 'Edit Header', 'uichemy' ) : __( 'Edit Footer', 'uichemy' );

			return '<div class="uipb-location" style="display:contents"'
				. ' data-uipb-location="' . esc_attr( $type ) . '"'
				. ' data-uipb-template="' . esc_attr( (string) $id ) . '"'
				. ' data-uipb-edit="' . esc_url( UiChemy_Template_CPT::edit_url_for( $id ) ) . '"'
				// Name and editor for the builder's top-bar template switcher,
				// which lists the header / footer this page actually rendered.
				. ' data-uipb-title="' . esc_attr( get_the_title( $id ) ) . '"'
				. ' data-uipb-editor="' . esc_attr( UiChemy_Template_CPT::editor_for( $id ) ) . '"'
				. ' data-uipb-label="' . esc_attr( $label ) . '"'
				// Proves to the canvas script that the server printed this marker.
				. ' data-uipb-token="' . esc_attr( Uich_CB_Canvas::marker_token() ) . '">'
				. $html
				. '</div>';
		}

		/**
		 * The header and footer a post will be shown with, for the block editor.
		 *
		 * The Composer Builder's canvas is the page itself, so its header and
		 * footer simply render (and mark_for_builder_canvas() tags them). The
		 * block editor only draws the post's content, so it is told what the
		 * page will have around it and draws it in context — the same templates,
		 * the same "Edit Header" / "Edit Footer" way into them.
		 *
		 * Display conditions read the MAIN query (is_singular(), the queried
		 * object…), which in wp-admin is the edit screen, not the post. So the
		 * query is pointed at the post just for the resolve — parsed, never run —
		 * and put back, with the resolver's memo flushed on both sides so neither
		 * answer leaks into the other. A header or footer template's own edit
		 * screen gets nothing back, as on its own URL (the resolver's rule).
		 *
		 * Only templates the current user may edit: drawing one goes through the
		 * signed preview, which refuses anyone else.
		 *
		 * @param int $post_id Post being edited.
		 * @return array<int,array<string,mixed>> One entry per location, header first.
		 */
		public static function editor_locations( $post_id ) {
			$post = get_post( (int) $post_id );
			if ( ! $post instanceof WP_Post
				|| ! class_exists( 'UiChemy_Template_Resolver' )
				|| ! class_exists( 'UiChemy_Template_CPT' )
				|| ! class_exists( 'UiChemy_Template_Store' ) ) {
				return array();
			}

			global $wp_query, $wp_the_query;
			$saved_query     = $wp_query;
			$saved_the_query = $wp_the_query;

			// page_id, not p: only that makes WP_Query treat it as a page, which
			// is what is_page() / is_front_page() conditions ask about.
			$args = 'page' === $post->post_type
				? array( 'page_id' => $post->ID )
				: array(
					'p'         => $post->ID,
					'post_type' => $post->post_type,
				);
			$query = new WP_Query();
			$query->parse_query( $args );
			// Parsed, never run, so the post is put on it by hand: a page's
			// queried object comes from page_id, but any other type's comes from
			// the fetched post, and conditions naming a specific post read it.
			$query->post              = $post;
			$query->posts             = array( $post );
			$query->post_count        = 1;
			$query->found_posts       = 1;
			$query->queried_object    = $post;
			$query->queried_object_id = (int) $post->ID;
			$wp_query     = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored below.
			$wp_the_query = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored below.
			UiChemy_Template_Resolver::flush_cache();

			$out = array();
			try {
				foreach ( array( 'header', 'footer' ) as $type ) {
					$id = (int) UiChemy_Template_Resolver::resolve( $type );
					if ( ! $id || ! current_user_can( 'edit_post', $id ) ) {
						continue;
					}
					$out[] = array(
						'type'       => $type,
						'id'         => $id,
						'title'      => get_the_title( $id ),
						'editor'     => UiChemy_Template_CPT::editor_for( $id ),
						'editUrl'    => UiChemy_Template_CPT::edit_url_for( $id ),
						// The same signed, isolated view the dashboard's Preview uses
						// (UiChemy_Template_Render::maybe_preview): the template on its
						// own, with its styles, and no theme header or footer. The
						// embed flag makes it report its height (views/preview.php).
						'previewUrl' => add_query_arg(
							array(
								'uichemy_tb_preview' => $id,
								'_wpnonce'           => wp_create_nonce( 'uichemy_tb_preview_' . $id ),
								'uichemy_tb_embed'   => '1',
							),
							home_url( '/' )
						),
						'label'      => 'header' === $type ? __( 'Edit Header', 'uichemy' ) : __( 'Edit Footer', 'uichemy' ),
					);
				}
			} finally {
				$wp_query     = $saved_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				$wp_the_query = $saved_the_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				UiChemy_Template_Resolver::flush_cache();
			}

			return $out;
		}

		/**
		 * Enqueue Elementor base frontend styles when a header/footer applies.
		 *
		 * @return void
		 */
		public static function maybe_enqueue_styles() {
			if ( is_admin() || ! class_exists( 'UiChemy_Template_Resolver' ) ) {
				return;
			}
			if ( UiChemy_Template_Resolver::has_active( 'header' ) || UiChemy_Template_Resolver::has_active( 'footer' ) ) {
				// The base styles of the builder each one was made in — Elementor's
				// for an Elementor header, the block library for a Gutenberg one,
				// nothing for a Composer Builder one (see enqueue_styles_for) —
				// plus the per-template stylesheet a block addon generates (keyed
				// to the template's own post id, not the query's).
				if ( class_exists( 'UiChemy_Template_Render' ) ) {
					UiChemy_Template_Render::enqueue_styles_for( array(
						UiChemy_Template_Resolver::resolve( 'header' ),
						UiChemy_Template_Resolver::resolve( 'footer' ),
					) );
					foreach ( array( 'header', 'footer' ) as $location ) {
						UiChemy_Template_Render::enqueue_block_addon_css(
							UiChemy_Template_Resolver::resolve( $location )
						);
					}
				}
			}
		}

		/**
		 * Defer the shim decision until every plugin has had its chance to declare
		 * `elementor_theme_do_location()` itself.
		 *
		 * This cannot be decided from `after_setup_theme`, where register_handlers()
		 * runs. Elementor Pro declares the real function from
		 * `modules/theme-builder/api.php`, required by Theme_Builder_Module's
		 * constructor — which runs on `elementor/init`, inside WordPress `init`, and
		 * therefore LATER than `after_setup_theme`. Checking function_exists() there
		 * always sees "not declared yet", so we would declare the shim first and
		 * Pro's own declaration — a plain top-level `function` with no guard of its
		 * own — would then fatal with "Cannot redeclare".
		 *
		 * Waiting for late `init` inverts that: by then Pro has declared it, our
		 * guard sees it and stands down, and Pro wins as intended. When Pro is not
		 * active (or its theme-builder module never loads) nothing has declared it
		 * and we do, still comfortably before any theme's header.php can call it.
		 *
		 * @return void
		 */
		private static function schedule_do_location_shim() {
			// register_handlers() normally runs on after_setup_theme, so init is
			// still ahead of us. Should this ever be reached after init has already
			// fired, add_action() would never run — decide immediately instead.
			if ( did_action( 'init' ) ) {
				self::maybe_define_do_location();
				return;
			}

			add_action( 'init', array( __CLASS__, 'maybe_define_do_location' ), 99 );
		}

		/**
		 * Declare the shim unless something else already provides the function.
		 *
		 * @return void
		 */
		public static function maybe_define_do_location() {
			if ( function_exists( 'elementor_theme_do_location' ) ) {
				return;
			}

			self::define_do_location_shim();
		}

		/**
		 * Define the minimal `elementor_theme_do_location()` shim.
		 *
		 * Kept in its own method with a guard so it is declared exactly once.
		 *
		 * @return void
		 */
		private static function define_do_location_shim() {
			if ( function_exists( 'elementor_theme_do_location' ) ) {
				return;
			}

			/**
			 * Compatibility shim for themes (e.g. Hello Elementor) that gate their
			 * header/footer on Elementor's Theme Locations API. Present only when
			 * Elementor Pro has not defined the real one.
			 *
			 * @param string $location Location slug.
			 * @return bool True if a UiChemy template was output for the location.
			 */
			function elementor_theme_do_location( $location ) {
				return UiChemy_Locations::do_location( $location );
			}
		}
	}
}
