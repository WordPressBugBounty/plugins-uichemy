<?php
/**
 * Fast Load & Critical CSS optimizer for UiChemy pages.
 *
 * Speeds up front-end load times on pages developed through UiChemy / Composer:
 *   1. Dequeues jQuery Migrate (jquery-migrate.min.js) and jQuery UI Core (core.min.js)
 *      on the front end for regular visitors (kept active for admin and editor contexts).
 *   2. Extracts and inlines critical scoped CSS for the first header and hero sections
 *      directly inside <head> so above-the-fold content paints instantly without waiting
 *      for body or footer stylesheets.
 *
 * @package UiChemy
 * @subpackage UiChemy/perf
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'UiChemy_Fast_Load' ) ) {

	class UiChemy_Fast_Load {

		/**
		 * How many sections at the start of a document count as its starting sections.
		 * Keep in step with STARTING_SECTIONS in composer-code.jsx (the editor).
		 */
		const STARTING_SECTIONS = 3;

		/**
		 * Where a section's CSS or JS is printed when the author has not chosen.
		 *
		 * CSS and JS follow the same rule: the starting sections go before </head>,
		 * later sections before </body>. Head JS still waits for the DOM (see
		 * print_head_placed_code()).
		 *
		 * The editor shows this as the selected option until one is chosen, so the
		 * dropdown and the front end agree.
		 *
		 * @param string $kind          'css' or 'js'.
		 * @param int    $section_index 0-based position of the section in its document.
		 * @return string 'head' or 'body'
		 */
		public static function default_placement( $kind, $section_index ) {
			unset( $kind ); // Same rule for 'css' and 'js'.
			if ( (int) $section_index >= 0 && (int) $section_index < self::STARTING_SECTIONS ) {
				return 'head';
			}
			return 'body';
		}

		/**
		 * Settings that are Elementor's own options, by registry key. For these the
		 * Elementor option is the single source of truth: UiChemy reads it live and
		 * writes to it, so the two screens can never disagree.
		 *
		 * `on` / `off` are the option values when the UiChemy switch is on / off;
		 * `values` lists the allowed values of a choice. Kept as a constant (not in
		 * registry()) so reading a setting early in the request never needs translations.
		 */
		const SYNC = array(
			'perf_elementor_fonts'        => array(
				'option'  => 'elementor_google_font',
				'on'      => '0',
				'off'     => '1',
				'default' => '1',
			),
			'perf_font_awesome'           => array(
				'option'  => 'elementor_load_fa4_shim',
				'on'      => '',
				'off'     => 'yes',
				'default' => '',
			),
			'perf_elementor_font_display' => array(
				'option'  => 'elementor_font_display',
				'default' => 'swap',
				'values'  => array( 'auto', 'block', 'swap', 'fallback', 'optional' ),
			),
		);

		/**
		 * The one list of performance settings. Everything else reads it: the option
		 * defaults, the Dashboard > Performance screen, the MCP tools' setting names
		 * and the sanitizer. Add an entry here and it appears in all of them.
		 *
		 * Each entry is its own on/off switch in the `uichemy_settings` option and
		 * defaults to on. The master switch (`enable_fast_load`) is not in this list.
		 * `group` is where the dashboard shows it: 'optimizations' or 'elementor'
		 * (the Elementor Optimisations section).
		 *
		 * @return array<int,array{name:string,key:string,group:string,tag:string,label:string,desc:string}>
		 */
		public static function registry() {
			if ( null !== self::$registry_cache ) {
				return self::$registry_cache;
			}
			self::$registry_cache = array(
				array(
					'name'  => 'critical-css',
					'key'   => 'perf_critical_css',
					'group' => 'optimizations',
					'tag'   => __( 'Header / Footer', 'uichemy' ),
					'label' => __( 'Header & first sections critical CSS', 'uichemy' ),
					'desc'  => __( 'Puts the CSS of the header and first sections in <head>, so the top of the page shows at once.', 'uichemy' ),
				),
				array(
					'name'  => 'lazy-images',
					'key'   => 'perf_images',
					'group' => 'optimizations',
					'tag'   => __( 'Images', 'uichemy' ),
					'label' => __( 'Lazy-load images', 'uichemy' ),
					'desc'  => __( 'Loads images below the first sections only when they come into view.', 'uichemy' ),
				),
				array(
					'name'  => 'lcp-animations',
					'key'   => 'perf_lcp_keyframes',
					'group' => 'optimizations',
					'tag'   => __( 'Animation', 'uichemy' ),
					'label' => __( 'LCP-safe entrance animations', 'uichemy' ),
					'desc'  => __( 'Starts fade-in animations at 1% opacity, so PageSpeed can measure LCP.', 'uichemy' ),
				),
				array(
					'name'  => 'disable-emojis',
					'key'   => 'perf_disable_emojis',
					'group' => 'optimizations',
					'tag'   => __( 'Scripts', 'uichemy' ),
					'label' => __( 'Disable Emojis script', 'uichemy' ),
					'desc'  => __( 'Stops the WordPress emoji detection script and its styles. Emojis still show through the browser\'s own fonts.', 'uichemy' ),
				),
				array(
					'name'  => 'remove-js',
					'key'   => 'perf_remove_js',
					'group' => 'optimizations',
					'tag'   => __( 'JS', 'uichemy' ),
					'label' => __( 'Remove unused JavaScript', 'uichemy' ),
					'desc'  => __( 'Removes jQuery, and Elementor\'s scripts, from UiChemy pages that do not use them.', 'uichemy' ),
				),
				// ---- Elementor Optimisations: Elementor's own assets. They only apply to pages
				// built from Composer widgets alone; a page with any native Elementor widget
				// keeps all of them.
				array(
					'name'  => 'elementor-css',
					'key'   => 'perf_elementor_css',
					'group' => 'elementor',
					'tag'   => __( 'CSS', 'uichemy' ),
					'label' => __( 'Disable CSS', 'uichemy' ),
					'desc'  => __( 'Stops the CSS on pages that have no Elementor widgets.', 'uichemy' ),
				),
				array(
					'name'  => 'elementor-fonts',
					'key'   => 'perf_elementor_fonts',
					'group' => 'elementor',
					'tag'   => __( 'Fonts', 'uichemy' ),
					'label' => __( 'Disable Google Fonts', 'uichemy' ),
					'desc'  => __( 'Stops Google Fonts from loading.', 'uichemy' ),
					// This switch IS Elementor's setting (single source of truth): on = Disable.
					'sync'  => array_merge( self::SYNC['perf_elementor_fonts'], array( 'where' => __( 'Elementor > Settings > Advanced > Google Fonts', 'uichemy' ) ) ),
				),
				array(
					'name'      => 'elementor-font-display',
					// Only meaningful while Elementor loads Google Fonts: the dashboard hides
					// this row when "Disable Google Fonts" is on.
					'hide_when' => array( 'perf_elementor_fonts' => 1 ),
					'key'       => 'perf_elementor_font_display',
					'group'     => 'elementor',
					'tag'       => __( 'Fonts', 'uichemy' ),
					'type'      => 'select',
					'label'     => __( 'Google Fonts load', 'uichemy' ),
					'desc'      => __( 'How text shows while a font loads. Swap is recommended.', 'uichemy' ),
					'choices'   => array(
						array( 'value' => 'auto', 'label' => __( 'Default', 'uichemy' ) ),
						array( 'value' => 'block', 'label' => __( 'Blocking', 'uichemy' ) ),
						array( 'value' => 'swap', 'label' => __( 'Swap', 'uichemy' ) ),
						array( 'value' => 'fallback', 'label' => __( 'Fallback', 'uichemy' ) ),
						array( 'value' => 'optional', 'label' => __( 'Optional', 'uichemy' ) ),
					),
					'sync'      => array_merge( self::SYNC['perf_elementor_font_display'], array( 'where' => __( 'Elementor > Settings > Advanced > Google Fonts Load', 'uichemy' ) ) ),
				),
				array(
					'name'  => 'elementor-icons',
					'key'   => 'perf_elementor_icons',
					'group' => 'elementor',
					'tag'   => __( 'Icons', 'uichemy' ),
					'label' => __( 'Disable eicons', 'uichemy' ),
					'desc'  => __( 'Stops the eicons font, unless a section uses an eicon.', 'uichemy' ),
				),
				array(
					'name'  => 'font-awesome',
					'key'   => 'perf_font_awesome',
					'group' => 'elementor',
					'tag'   => __( 'Icons', 'uichemy' ),
					'label' => __( 'Disable Font Awesome 4 support', 'uichemy' ),
					'desc'  => __( 'Stops the Font Awesome files, unless a section uses them.', 'uichemy' ),
					// This switch IS Elementor's setting (single source of truth): on = No.
					'sync'  => array_merge( self::SYNC['perf_font_awesome'], array( 'where' => __( 'Elementor > Settings > Advanced > Load Font Awesome 4 Support', 'uichemy' ) ) ),
				),
				array(
					'name'  => 'elementor-assets',
					'key'   => 'perf_elementor_assets',
					'group' => 'elementor',
					'tag'   => __( 'Assets', 'uichemy' ),
					'label' => __( 'Disable other assets', 'uichemy' ),
					'desc'  => __( 'Stops the slider, animation, lightbox and gallery CSS.', 'uichemy' ),
				),
			);
			// ---- WooCommerce: its own assets, on pages that show nothing from it
			// (see woo_assets_unused()). Listed only while WooCommerce is active,
			// and off until the site owner turns them on.
			if ( class_exists( 'WooCommerce' ) ) {
				self::$registry_cache = array_merge(
					self::$registry_cache,
					array(
						array(
							'name'    => 'woo-css',
							'key'     => 'perf_woo_css',
							'group'   => 'woocommerce',
							'default' => 0,
							'tag'     => __( 'CSS', 'uichemy' ),
							'label'   => __( 'Disable CSS', 'uichemy' ),
							'desc'    => __( 'Stops WooCommerce\'s CSS on pages that show nothing from WooCommerce.', 'uichemy' ),
						),
						array(
							'name'    => 'woo-js',
							'key'     => 'perf_woo_js',
							'group'   => 'woocommerce',
							'default' => 0,
							'tag'     => __( 'JS', 'uichemy' ),
							'label'   => __( 'Remove unused JavaScript', 'uichemy' ),
							'desc'    => __( 'Removes WooCommerce\'s scripts on pages that show nothing from WooCommerce, and jQuery when nothing else needs it.', 'uichemy' ),
						),
						array(
							'name'    => 'woo-order-attribution',
							'key'     => 'perf_woo_order_attribution',
							'group'   => 'woocommerce',
							'tag'     => __( 'JS', 'uichemy' ),
							'label'   => __( 'Delay order attribution', 'uichemy' ),
							'desc'    => __( 'Loads WooCommerce\'s order attribution scripts on the visitor\'s first scroll, click or key press, on pages that show nothing from WooCommerce.', 'uichemy' ),
							'default' => 0,
						),
					)
				);
			}
			return self::$registry_cache;
		}

		/**
		 * @var array|null
		 */
		private static $registry_cache = null;

		/**
		 * UIDs of sections whose critical CSS was already printed in <head>.
		 *
		 * @var array<string,bool>
		 */
		private static $printed_uids = array();

		/**
		 * Cache of is_uichemy_page check per request.
		 *
		 * @var bool|null
		 */
		private static $is_uichemy_page_cache = null;

		/**
		 * Role of each critical section UID: 'header' | 'hero' | 'below'.
		 *
		 * @var array<string,string>
		 */
		private static $roles = array();

		/**
		 * Whether <head> output is currently being buffered.
		 *
		 * @var bool
		 */
		private static $buffering = false;

		/**
		 * Number of images already left eager in header/hero sections.
		 *
		 * @var int
		 */
		private static $eager_images = 0;

		/**
		 * Cached result of composer_only_page().
		 *
		 * @var bool|null
		 */
		private static $composer_only = null;

		/**
		 * Authored code of the page (widget data + site custom code), for asset checks.
		 *
		 * @var string
		 */
		private static $page_blob = '';

		/**
		 * Widget data only (no site-level code), for the Elementor-class guard.
		 *
		 * @var string
		 */
		private static $tree_blob = '';

		/**
		 * Whether the page's own code needs jQuery: it mentions jQuery, or it loads a
		 * script by URL that may need it. Only jQuery is kept in that case.
		 *
		 * @var bool
		 */
		private static $needs_jquery = false;

		/**
		 * Whether the page's own code needs Elementor's front-end scripts: it mentions
		 * elementorFrontend or a script that only Elementor provides. Those scripts need
		 * jQuery too, so this keeps both.
		 *
		 * @var bool
		 */
		private static $needs_elementor_js = false;

		/**
		 * Whether a rendered Composer section printed an eicon class.
		 *
		 * @var bool
		 */
		private static $eicons_used = false;

		/**
		 * Whether a rendered section printed a Font Awesome class, and the Font Awesome
		 * handles dropped before that was known (re-queued late when it turns out used).
		 *
		 * @var bool
		 */
		private static $fa_used = false;

		/**
		 * @var string[]
		 */
		private static $fa_dropped = array();

		/**
		 * Section UIDs whose raw CSS / JS was printed in <head> because the section's
		 * placement is 'Before </head>' (raw_css_placement / raw_js_placement = 'head').
		 * Placement values: '' (default), 'head' (Before </head>), 'body' (Before </body>).
		 *
		 * @var array<string,bool>
		 */
		private static $head_css_uids = array();
		private static $head_js_uids  = array();

		/**
		 * CSS / JS of sections placed 'Before </body>', printed just before </body>.
		 *
		 * @var array<int,array{kind:string,uid:string,code:string}>
		 */
		private static $body_queue = array();

		/**
		 * Whether the end-of-body printer already ran this request.
		 *
		 * @var bool
		 */
		private static $body_printed = false;

		/**
		 * Cached result of woo_assets_unused().
		 *
		 * @var bool|null
		 */
		private static $woo_unused = null;

		/**
		 * Whether the delayed-script loader was printed this request.
		 *
		 * @var bool
		 */
		private static $delay_loader_printed = false;

		/**
		 * WooCommerce's order attribution scripts, in load order.
		 */
		const WOO_ATTRIBUTION = array( 'sourcebuster-js', 'wc-order-attribution' );

		/**
		 * Code that shows something from WooCommerce: UiChemy's woo tags, its
		 * blocks, shortcodes, classic markup and Elementor's WooCommerce widgets.
		 */
		const WOO_MARKUP = '/uichemy-woo-|wp:woocommerce\/|wc-block-|\[(?:woocommerce_[a-z_]+|products?|product_page|product_category|product_categories|add_to_cart(?:_url)?|recent_products|featured_products|sale_products|best_selling_products|top_rated_products|related_products|shop_messages)\b|add_to_cart_button|widget_shopping_cart|woocommerce-mini-cart|"widgetType":"(?:woocommerce-|wc-)/i';

		/**
		 * Sections loaded per post this request.
		 *
		 * @var array<int,array|null>
		 */
		private static $sections_cache = array();

		/**
		 * Hook into WordPress lifecycle.
		 *
		 * @return void
		 */
		public static function init() {
			// Hook default scripts early to remove jquery-migrate from jquery's deps.
			add_action( 'wp_default_scripts', array( __CLASS__, 'on_default_scripts' ) );

			// Dequeue and deregister unused jQuery scripts on front end late in the enqueue pipeline.
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'on_enqueue_scripts' ), 999 );

			// Elementor runtime/CSS that a Composer-only page never uses. Runs again right
			// before footer scripts print, because Elementor enqueues some handles late.
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'drop_unused_assets' ), 1000 );
			add_action( 'wp_print_footer_scripts', array( __CLASS__, 'drop_unused_assets' ), 1 );
			// Elementor enqueues its frontend/post CSS in wp_head itself, just before
			// wp_print_styles (priority 8); catch it there.
			add_action( 'wp_head', array( __CLASS__, 'drop_unused_assets' ), 7 );
			// Elementor's Google-font <link>s are enqueued inside wp_print_styles itself.
			add_action( 'wp_print_styles', array( __CLASS__, 'drop_unused_assets' ), 999 );

			// Google Fonts load defaults to Swap. Elementor reads its own option with an 'auto'
			// fallback, so supply 'swap' there when the site never saved one. A saved value
			// (any choice, including Default) always wins, and nothing changes while the
			// master switch is off.
			add_filter( 'default_option_elementor_font_display', array( __CLASS__, 'default_font_display' ), 10, 1 );

			// Print critical header & hero CSS inside <head>.
			add_action( 'wp_head', array( __CLASS__, 'print_critical_header_hero_css' ), 5 );

			// Per-section CSS / JS placement. Independent of the Fast Load switch: it is
			// the author's explicit choice for that section.
			add_action( 'wp_head', array( __CLASS__, 'print_head_placed_code' ), 6 );
			add_action( 'wp_footer', array( __CLASS__, 'print_body_placed_code' ), 9999 );

			// Buffer everything printed in <head> so Google Fonts stylesheets can be made
			// non-blocking (see optimize_head_html()).
			add_action( 'wp_head', array( __CLASS__, 'start_head_buffer' ), 0 );
			add_action( 'wp_head', array( __CLASS__, 'end_head_buffer' ), 9999 );

			// WooCommerce's order attribution scripts, delayed until the visitor acts.
			add_filter( 'script_loader_tag', array( __CLASS__, 'delay_order_attribution' ), 10, 3 );

			// Remove WordPress's emoji detection script and styles. Runs on `init`
			// (before any wp_head output), so the actions are gone before they print.
			add_action( 'init', array( __CLASS__, 'maybe_disable_emojis' ), 5 );
		}

		/**
		 * Remove the WordPress emoji detection script, styles and resource hints when
		 * the "Disable Emojis script" optimization (and the master switch) are on.
		 *
		 * Emojis themselves keep rendering through the browser's own fonts; only the
		 * JavaScript polyfill WordPress loads for them is dropped.
		 *
		 * @return void
		 */
		public static function maybe_disable_emojis() {
			if ( ! self::is_enabled() || ! self::opt( 'perf_disable_emojis' ) ) {
				return;
			}

			// Detection script (front end, admin and embeds).
			remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
			remove_action( 'admin_print_scripts', 'print_emoji_detection_script' );
			remove_action( 'embed_head', 'print_emoji_detection_script' );

			// Emoji styles. WordPress 6.4+ enqueues them on wp_enqueue_scripts /
			// enqueue_embed_scripts; older versions printed them on *_print_styles.
			// Remove from every hook so this works across WordPress versions.
			remove_action( 'wp_enqueue_scripts', 'wp_enqueue_emoji_styles' );
			remove_action( 'admin_print_scripts', 'wp_enqueue_emoji_styles' );
			remove_action( 'enqueue_embed_scripts', 'wp_enqueue_emoji_styles' );
			remove_action( 'wp_print_styles', 'print_emoji_styles' );
			remove_action( 'admin_print_styles', 'print_emoji_styles' );

			remove_filter( 'the_content_feed', 'wp_staticize_emoji' );
			remove_filter( 'comment_text_rss', 'wp_staticize_emoji' );
			remove_filter( 'wp_mail', 'wp_staticize_emoji_for_email' );

			// Drop the emoji plugin from TinyMCE in the classic editor.
			add_filter(
				'tiny_mce_plugins',
				static function ( $plugins ) {
					return is_array( $plugins ) ? array_diff( $plugins, array( 'wpemoji' ) ) : array();
				}
			);

			// Remove the dns-prefetch resource hint for the emoji CDN.
			add_filter(
				'wp_resource_hints',
				static function ( $urls, $relation_type ) {
					if ( 'dns-prefetch' === $relation_type ) {
						$emoji_svg_url = apply_filters( 'emoji_svg_url', 'https://s.w.org/images/core/emoji/2/svg/' );
						$urls          = array_diff( $urls, array( $emoji_svg_url ) );
					}
					return $urls;
				},
				10,
				2
			);
		}

		/**
		 * Default for Elementor's "Google Fonts Load" (font-display) when the site never
		 * saved one: Swap, so text shows in the fallback font while a web font loads.
		 *
		 * @param mixed $default Elementor's own default ('auto').
		 * @return mixed
		 */
		public static function default_font_display( $default ) {
			return self::is_enabled() ? self::SYNC['perf_elementor_font_display']['default'] : $default;
		}

		/**
		 * Setting name (as used by the MCP tools) => option key.
		 *
		 * @return array<string,string> The master switch plus every registry entry.
		 */
		public static function setting_names() {
			$map = array( 'performance-optimization' => 'enable_fast_load' );
			foreach ( self::registry() as $row ) {
				if ( self::is_toggle( $row ) ) {
					$map[ $row['name'] ] = $row['key'];
				}
			}
			return $map;
		}

		/**
		 * Option keys of every on/off registry entry (not the master switch).
		 *
		 * @return string[]
		 */
		public static function option_keys() {
			$keys = array();
			foreach ( self::registry() as $row ) {
				if ( self::is_toggle( $row ) ) {
					$keys[] = $row['key'];
				}
			}
			return $keys;
		}

		/**
		 * Default value of every on/off registry entry, by option key. Most start on (1);
		 * an entry opts out with 'default' => 0.
		 *
		 * @return array<string,int>
		 */
		public static function option_defaults() {
			$defaults = array();
			foreach ( self::registry() as $row ) {
				if ( self::is_toggle( $row ) ) {
					$defaults[ $row['key'] ] = isset( $row['default'] ) ? (int) $row['default'] : 1;
				}
			}
			return $defaults;
		}

		/**
		 * Whether a registry entry is an on/off switch (the default) rather than a choice.
		 *
		 * @param array $row Registry entry.
		 * @return bool
		 */
		private static function is_toggle( $row ) {
			return empty( $row['type'] ) || 'toggle' === $row['type'];
		}

		/**
		 * Live value of every setting that is Elementor's own option, keyed by
		 * registry key: 1 / 0 for switches, the string for choices.
		 *
		 * @return array<string,int|string>
		 */
		public static function synced_values() {
			$out = array();
			foreach ( self::SYNC as $key => $sync ) {
				$value = (string) get_option( $sync['option'], $sync['default'] );
				$out[ $key ] = isset( $sync['on'] ) ? ( $value === (string) $sync['on'] ? 1 : 0 ) : $value;
			}
			return $out;
		}

		/**
		 * Overlay the live Elementor-backed values onto a settings array, so the
		 * dashboard always shows what Elementor actually has.
		 *
		 * @param array $opts Settings.
		 * @return array
		 */
		public static function with_synced( $opts ) {
			return array_merge( (array) $opts, self::synced_values() );
		}

		/**
		 * Write the Elementor-backed settings found in $input to Elementor's own
		 * options. Only keys that are present are touched, and an option is only
		 * written when its value actually changes.
		 *
		 * @param array $input Keys from the dashboard save or an MCP call (registry key => value).
		 * @return void
		 */
		public static function save_synced( $input ) {
			$input = (array) $input;
			foreach ( self::SYNC as $key => $sync ) {
				if ( ! array_key_exists( $key, $input ) ) {
					continue;
				}
				if ( isset( $sync['on'] ) ) {
					$new = ! empty( $input[ $key ] ) ? (string) $sync['on'] : (string) $sync['off'];
				} else {
					$new = sanitize_key( (string) $input[ $key ] );
					if ( ! in_array( $new, $sync['values'], true ) ) {
						continue;
					}
				}
				if ( (string) get_option( $sync['option'], $sync['default'] ) !== $new ) {
					update_option( $sync['option'], $new );
				}
			}
		}

		/**
		 * Whether one optimization's own switch is on. Missing means on. This does NOT
		 * look at the master switch (see is_enabled()).
		 *
		 * @param string $key An option key (see self::registry()).
		 * @return bool
		 */
		public static function opt( $key ) {
			// A switch that is Elementor's own setting reads Elementor's option.
			if ( isset( self::SYNC[ $key ]['on'] ) ) {
				return (string) get_option( self::SYNC[ $key ]['option'], self::SYNC[ $key ]['default'] ) === (string) self::SYNC[ $key ]['on'];
			}
			$opts = get_option( 'uichemy_settings', array() );
			if ( ! is_array( $opts ) || ! array_key_exists( $key, $opts ) ) {
				// Never saved: the registry default (on, unless the entry says otherwise).
				$defaults = self::option_defaults();
				return ! isset( $defaults[ $key ] ) || ! empty( $defaults[ $key ] );
			}
			return ! empty( $opts[ $key ] );
		}

		/**
		 * Check whether the fast load optimization switch is enabled in settings.
		 *
		 * @return bool
		 */
		public static function is_enabled() {
			$opts = get_option( 'uichemy_settings', array() );
			// On by default: only an explicit saved 0 turns it off.
			$on = ! is_array( $opts ) || ! array_key_exists( 'enable_fast_load', $opts ) || ! empty( $opts['enable_fast_load'] );

			/**
			 * Filter whether fast load optimization is enabled.
			 *
			 * @param bool $on
			 */
			return (bool) apply_filters( 'uichemy/perf/fast_load_enabled', $on );
		}

		/**
		 * MCP: every performance setting with its current state.
		 *
		 * Includes the master switch and each registry entry, with the label, group
		 * and description a client needs to explain it. On/off entries are
		 * `type: toggle` with "enabled"; choice entries are `type: choice` with
		 * "value" and "choices". Another build (UiChemy Pro: image optimisation and
		 * Google Fonts) appends its own rows through `uichemy_performance_settings`.
		 *
		 * @param string $context "list" for a real listing (rows may carry live
		 *                        extras such as library totals), "schema" when only
		 *                        the names and types are needed.
		 * @return array{active:bool,settings:array<int,array>}
		 */
		public static function mcp_list( $context = 'list' ) {
			$rows = array(
				array(
					'setting'     => 'performance-optimization',
					'label'       => __( 'Performance Optimization', 'uichemy' ),
					'group'       => 'master',
					'type'        => 'toggle',
					'enabled'     => self::opt( 'enable_fast_load' ),
					'description' => __( 'Master switch for every optimization in the "optimizations", "elementor" and "woocommerce" groups.', 'uichemy' ),
				),
			);
			foreach ( self::registry() as $row ) {
				$item = array(
					'setting' => $row['name'],
					'label'   => $row['label'],
					'group'   => $row['group'],
				);
				if ( self::is_toggle( $row ) ) {
					$item['type']    = 'toggle';
					$item['enabled'] = self::opt( $row['key'] );
				} elseif ( 'select' === $row['type'] && ! empty( $row['choices'] ) ) {
					$item['type']    = 'choice';
					$item['value']   = self::choice_value( $row['key'] );
					$item['choices'] = wp_list_pluck( $row['choices'], 'value' );
				} else {
					continue;
				}
				$item['description'] = $row['desc'];
				if ( ! empty( $row['sync'] ) ) {
					$item['synced_with'] = $row['sync']['where'];
				}
				$rows[] = $item;
			}

			/**
			 * Filters the rows of list-performance-settings. Each added row takes the
			 * same shape (setting, label, group, type, description, and "enabled" for
			 * a toggle or "value" for anything else); set-performance-setting hands
			 * the row's setting to `uichemy_performance_set_setting`.
			 *
			 * @param array<int,array> $rows    The rows so far.
			 * @param string           $context "list" or "schema".
			 */
			$extra = apply_filters( 'uichemy_performance_settings', array(), $context );
			foreach ( is_array( $extra ) ? $extra : array() as $row ) {
				if ( is_array( $row ) && ! empty( $row['setting'] ) ) {
					$rows[] = $row;
				}
			}

			return array(
				'active'   => self::is_enabled(),
				'settings' => $rows,
			);
		}

		/**
		 * Every setting name set-performance-setting accepts, ours and added.
		 *
		 * @return string[]
		 */
		public static function mcp_setting_names() {
			return wp_list_pluck( self::mcp_list( 'schema' )['settings'], 'setting' );
		}

		/**
		 * MCP: change one performance setting. A toggle takes "state" (enable /
		 * disable); any other type takes "value".
		 *
		 * @param array $params { setting, state?, value? }.
		 * @return array|WP_Error The setting's new state.
		 */
		public static function mcp_set( $params ) {
			$params  = is_array( $params ) ? $params : array();
			$setting = isset( $params['setting'] ) ? sanitize_key( str_replace( '_', '-', (string) $params['setting'] ) ) : '';
			$state   = isset( $params['state'] ) ? strtolower( trim( (string) $params['state'] ) ) : '';
			if ( '' !== $state && ! in_array( $state, array( 'enable', 'disable' ), true ) ) {
				return new WP_Error( 'uich_mcp_error', '"state" must be "enable" or "disable".' );
			}

			$names = self::setting_names();
			if ( isset( $names[ $setting ] ) ) {
				if ( '' === $state ) {
					return new WP_Error( 'uich_mcp_error', sprintf( '"%s" is a toggle: pass "state": "enable" or "disable".', $setting ) );
				}
				return self::mcp_toggle( $setting, 'enable' === $state );
			}

			foreach ( self::registry() as $row ) {
				if ( $row['name'] !== $setting || self::is_toggle( $row ) ) {
					continue;
				}
				$allowed = wp_list_pluck( $row['choices'], 'value' );
				$value   = isset( $params['value'] ) && is_scalar( $params['value'] ) ? sanitize_key( (string) $params['value'] ) : '';
				if ( ! in_array( $value, $allowed, true ) ) {
					return new WP_Error( 'uich_mcp_error', sprintf( '"%s" takes "value": one of %s.', $setting, implode( ', ', $allowed ) ) );
				}
				if ( isset( self::SYNC[ $row['key'] ] ) ) {
					self::save_synced( array( $row['key'] => $value ) );
				} else {
					$opts = get_option( 'uichemy_settings', array() );
					$opts = is_array( $opts ) ? $opts : array();

					$opts[ $row['key'] ] = $value;
					update_option( 'uichemy_settings', $opts );
				}
				$out = array(
					'setting' => $setting,
					'value'   => self::choice_value( $row['key'] ),
					'active'  => self::is_enabled(),
				);
				if ( ! self::is_enabled() ) {
					$out['note'] = 'Saved, but performance-optimization is off, so nothing runs until it is enabled.';
				}
				return $out;
			}

			/**
			 * Lets another build change a setting it added through
			 * `uichemy_performance_settings`. Return null for settings that are not yours.
			 *
			 * @param array|WP_Error|null $result  Null until a handler answers.
			 * @param string              $setting Setting name.
			 * @param array               $params  { setting, state?, value? }.
			 */
			$result = apply_filters( 'uichemy_performance_set_setting', null, $setting, $params );
			if ( null !== $result ) {
				return $result;
			}
			return new WP_Error( 'uich_unknown_setting', sprintf( 'Unknown performance setting "%s". Valid: %s.', $setting, implode( ', ', self::mcp_setting_names() ) ) );
		}

		/**
		 * Current value of a choice setting.
		 *
		 * @param string $key Option key.
		 * @return string
		 */
		private static function choice_value( $key ) {
			$synced = self::synced_values();
			if ( isset( $synced[ $key ] ) ) {
				return (string) $synced[ $key ];
			}
			$opts = get_option( 'uichemy_settings', array() );
			return is_array( $opts ) && isset( $opts[ $key ] ) ? (string) $opts[ $key ] : '';
		}

		/**
		 * MCP: turn one performance setting on or off.
		 *
		 * @param string $setting A key of self::setting_names().
		 * @param bool   $enabled New state.
		 * @return array|WP_Error The setting's new state.
		 */
		private static function mcp_toggle( $setting, $enabled ) {
			$key = self::setting_names()[ $setting ];
			if ( isset( self::SYNC[ $key ] ) ) {
				// This switch is an Elementor setting: change Elementor's option.
				self::save_synced( array( $key => $enabled ? 1 : 0 ) );
			} else {
				$opts = get_option( 'uichemy_settings', array() );
				$opts = is_array( $opts ) ? $opts : array();

				$opts[ $key ] = $enabled ? 1 : 0;
				update_option( 'uichemy_settings', $opts );
			}

			$out = array(
				'setting' => $setting,
				'enabled' => self::opt( $key ),
				'active'  => self::is_enabled(),
			);
			if ( 'enable_fast_load' !== $key && ! self::is_enabled() ) {
				$out['note'] = 'Saved, but performance-optimization is off, so nothing runs until it is enabled.';
			}
			return $out;
		}

		/**
		 * Check whether the current request is an admin or editor context.
		 *
		 * jQuery Migrate and jQuery UI must NEVER be disabled in admin or editor
		 * mode so builders (Elementor, Gutenberg, Bricks) and admin screens remain fully functional.
		 *
		 * @return bool
		 */
		public static function is_admin_or_editor() {
			// 1. WordPress admin area
			if ( is_admin() ) {
				return true;
			}

			// 2-4. Elementor editor/preview, Bricks builder, Customizer preview
			if ( self::in_builder_context() ) {
				return true;
			}

			// 5. User capabilities (Administrator or Editor user roles)
			if ( current_user_can( 'edit_posts' ) || current_user_can( 'manage_options' ) ) {
				return true;
			}

			return false;
		}

		/**
		 * Whether this request is a page-builder editor, preview or the Customizer.
		 * (Capability is not considered here: a logged-in admin viewing the live page
		 * is not in a builder context.)
		 *
		 * @return bool
		 */
		public static function in_builder_context() {
			// Elementor editor or preview iframe
			if ( class_exists( '\Elementor\Plugin' ) ) {
				if ( isset( \Elementor\Plugin::$instance->editor ) && \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
					return true;
				}
				if ( isset( \Elementor\Plugin::$instance->preview ) && \Elementor\Plugin::$instance->preview->is_preview_mode() ) {
					return true;
				}
			}
			// phpcs:disable WordPress.Security.NonceVerification.Recommended
			if ( isset( $_GET['elementor-preview'] ) || ( isset( $_GET['action'] ) && 'elementor' === $_GET['action'] ) ) {
				return true;
			}

			// Bricks builder
			if ( function_exists( 'bricks_is_builder' ) && bricks_is_builder() ) {
				return true;
			}
			if ( function_exists( 'bricks_is_builder_call' ) && bricks_is_builder_call() ) {
				return true;
			}
			if ( isset( $_GET['bricks'] ) && 'run' === $_GET['bricks'] ) {
				return true;
			}
			// phpcs:enable WordPress.Security.NonceVerification.Recommended

			// Customizer preview
			if ( function_exists( 'is_customize_preview' ) && is_customize_preview() ) {
				return true;
			}

			return false;
		}

		/**
		 * Check whether the queried post/page was developed through UiChemy / Composer.
		 *
		 * @param int $post_id Optional post ID.
		 * @return bool
		 */
		public static function is_uichemy_page( $post_id = 0 ) {
			if ( null !== self::$is_uichemy_page_cache && 0 === $post_id ) {
				return self::$is_uichemy_page_cache;
			}

			if ( ! $post_id ) {
				if ( is_singular() ) {
					$post_id = get_queried_object_id();
				} elseif ( is_front_page() || is_home() ) {
					$post_id = (int) get_option( 'page_on_front' );
					if ( ! $post_id ) {
						$post_id = get_queried_object_id();
					}
				}
			}

			if ( ! $post_id ) {
				return false;
			}

			$post_id = (int) $post_id;

			// 1. UiChemy template CPT (Theme Builder)
			if ( 'uichemy_template' === get_post_type( $post_id ) ) {
				if ( 0 === $post_id || get_queried_object_id() === $post_id ) {
					self::$is_uichemy_page_cache = true;
				}
				return true;
			}

			// 1b. A Composer Builder page (one document of html, css and js).
			if ( self::is_cb_document( $post_id ) ) {
				if ( 0 === $post_id || get_queried_object_id() === $post_id ) {
					self::$is_uichemy_page_cache = true;
				}
				return true;
			}

			// 2. Webpage import marker meta
			if ( '' !== (string) get_post_meta( $post_id, '_uich_webpage_source', true ) ) {
				if ( 0 === $post_id || get_queried_object_id() === $post_id ) {
					self::$is_uichemy_page_cache = true;
				}
				return true;
			}

			// 3. Page uses active UiChemy Theme Builder template (header, footer, or single)
			if ( class_exists( 'UiChemy_Template_Resolver' ) ) {
				if ( UiChemy_Template_Resolver::resolve( 'header' ) || UiChemy_Template_Resolver::resolve( 'footer' ) || UiChemy_Template_Resolver::resolve( 'single' ) ) {
					if ( 0 === $post_id || get_queried_object_id() === $post_id ) {
						self::$is_uichemy_page_cache = true;
					}
					return true;
				}
			}

			// 4. Elementor data contains UiChemy Composer widget types
			$elem_data = get_post_meta( $post_id, '_elementor_data', true );
			if ( is_string( $elem_data ) && '' !== $elem_data ) {
				$needles = function_exists( 'uichemy_composer_widget_json_needles' )
					? uichemy_composer_widget_json_needles()
					: array( '"widgetType":"uichemy-composer"', '"widgetType":"composer"', '"widgetType":"proton"', '"widgetType":"uichemy-builder"' );

				foreach ( $needles as $needle ) {
					if ( false !== strpos( $elem_data, $needle ) ) {
						if ( 0 === $post_id || get_queried_object_id() === $post_id ) {
							self::$is_uichemy_page_cache = true;
						}
						return true;
					}
				}
			}

			// 5. Gutenberg post content contains UiChemy Composer blocks
			$post = get_post( $post_id );
			if ( $post && ! empty( $post->post_content ) ) {
				if ( false !== strpos( $post->post_content, 'wp:uichemy' )
					|| ( function_exists( 'has_block' ) && ( has_block( 'uichemy/composer', $post ) || has_block( 'uichemy-composer', $post ) ) ) ) {
					if ( 0 === $post_id || get_queried_object_id() === $post_id ) {
						self::$is_uichemy_page_cache = true;
					}
					return true;
				}
			}

			// 6. Bricks content meta contains UiChemy Composer element
			$bricks_content = get_post_meta( $post_id, '_bricks_page_content_2', true );
			if ( is_array( $bricks_content ) ) {
				foreach ( $bricks_content as $el ) {
					if ( is_array( $el ) && isset( $el['name'] ) && ( 'uichemy-composer' === $el['name'] || 'uichemy_composer' === $el['name'] ) ) {
						if ( 0 === $post_id || get_queried_object_id() === $post_id ) {
							self::$is_uichemy_page_cache = true;
						}
						return true;
					}
				}
			}

			if ( 0 === $post_id || get_queried_object_id() === $post_id ) {
				self::$is_uichemy_page_cache = false;
			}

			return false;
		}

		/**
		 * Whether the current request qualifies for fast load optimization:
		 *   - Feature is enabled in settings
		 *   - Request is NOT from an admin or editor
		 *   - Page is developed with UiChemy / Composer
		 *
		 * @return bool
		 */
		public static function should_optimize() {
			if ( ! self::is_enabled() ) {
				return false;
			}
			if ( self::is_admin_or_editor() ) {
				return false;
			}
			if ( ! self::is_uichemy_page() ) {
				return false;
			}
			return true;
		}

		/**
		 * Remove jquery-migrate from the default jquery script dependencies.
		 *
		 * @param WP_Scripts $scripts
		 * @return void
		 */
		public static function on_default_scripts( $scripts ) {
			if ( ! self::should_optimize() || ! self::opt( 'perf_remove_js' ) ) {
				return;
			}

			if ( ! empty( $scripts->registered['jquery'] ) && ! empty( $scripts->registered['jquery']->deps ) ) {
				$scripts->registered['jquery']->deps = array_values(
					array_diff( $scripts->registered['jquery']->deps, array( 'jquery-migrate' ) )
				);
			}
		}

		/**
		 * Dequeue and deregister jquery-migrate.min.js on the front end, and core.min.js
		 * (jQuery UI core) when nothing on the page needs it.
		 *
		 * jQuery UI core stays whenever the page has any Elementor widget, or its code uses
		 * Elementor's front-end script: that script depends on it (through jquery-ui-position),
		 * and a script whose dependency is gone is not printed at all, so Elementor's widgets
		 * (sliders, tabs, counters...) would stop working on the published page.
		 *
		 * @return void
		 */
		public static function on_enqueue_scripts() {
			if ( ! self::should_optimize() || ! self::opt( 'perf_remove_js' ) ) {
				return;
			}

			$wp_scripts = wp_scripts();

			// Cut jquery -> jquery-migrate, then drop jquery-migrate unless another queued
			// script still depends on it (then the edge goes back and it stays).
			$jquery_deps = isset( $wp_scripts->registered['jquery'] ) ? (array) $wp_scripts->registered['jquery']->deps : null;
			if ( null !== $jquery_deps ) {
				$wp_scripts->registered['jquery']->deps = array_values( array_diff( $jquery_deps, array( 'jquery-migrate' ) ) );
			}
			if ( self::queued_script_needs( 'jquery-migrate', $wp_scripts ) ) {
				if ( null !== $jquery_deps ) {
					$wp_scripts->registered['jquery']->deps = $jquery_deps;
				}
			} else {
				wp_dequeue_script( 'jquery-migrate' );
				wp_deregister_script( 'jquery-migrate' );
			}

			// Dequeue and deregister jQuery UI Core (core.min.js), only on a page made of
			// Composer widgets alone whose code does not use Elementor's JS, and only when no
			// other script still queued depends on it.
			if ( self::composer_only_page() && ! self::$needs_elementor_js && ! self::queued_script_needs( 'jquery-ui-core', $wp_scripts ) ) {
				wp_dequeue_script( 'jquery-ui-core' );
				wp_deregister_script( 'jquery-ui-core' );
			}
		}

		/**
		 * Whether a script still queued (other than Elementor's own scripts, which are
		 * dropped with the rest of Elementor's runtime) depends on a handle, directly or
		 * through other scripts.
		 *
		 * @param string     $dep     Script handle that would be removed.
		 * @param WP_Scripts $scripts Scripts registry.
		 * @return bool
		 */
		private static function queued_script_needs( $dep, $scripts ) {
			foreach ( (array) $scripts->queue as $handle ) {
				if ( 0 === strpos( (string) $handle, 'elementor' ) || 'swiper' === $handle || 'share-link' === $handle ) {
					continue;
				}
				if ( self::script_depends_on( (string) $handle, $dep, $scripts, array() ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Whether a script depends on a handle, directly or through its own dependencies.
		 *
		 * @param string     $handle  Script handle to check.
		 * @param string     $dep     Handle looked for.
		 * @param WP_Scripts $scripts Scripts registry.
		 * @param array      $seen    Handles already visited.
		 * @return bool
		 */
		private static function script_depends_on( $handle, $dep, $scripts, array $seen ) {
			if ( isset( $seen[ $handle ] ) || empty( $scripts->registered[ $handle ] ) ) {
				return false;
			}
			$seen[ $handle ] = true;
			foreach ( (array) $scripts->registered[ $handle ]->deps as $parent ) {
				if ( $parent === $dep || self::script_depends_on( (string) $parent, $dep, $scripts, $seen ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * True when every widget on the page (and in its resolved header/footer/single
		 * templates) is a Composer widget whose code never touches jQuery or Elementor's
		 * front-end JS. Only then are Elementor's runtime and jQuery dropped.
		 *
		 * @return bool
		 */
		private static function composer_only_page() {
			if ( null !== self::$composer_only ) {
				return self::$composer_only;
			}
			self::$composer_only = false;

			// A Composer Builder page's content is its builder document
			// (_uichemy_content), which prints its own code (Uich_CB_Render): it
			// is read from there, never from the sections left in its Elementor
			// data, which are not on the page. Header / footer / single templates
			// are checked the same way below.
			$page_id = (int) get_queried_object_id();
			$ids     = array( $page_id );
			if ( class_exists( 'UiChemy_Template_Resolver' ) ) {
				foreach ( array( 'header', 'footer', 'single' ) as $loc ) {
					$tid = (int) UiChemy_Template_Resolver::resolve( $loc );
					if ( $tid ) {
						$ids[] = $tid;
					}
				}
			}
			$ids = array_filter( array_unique( $ids ) );
			if ( ! $ids || ! function_exists( 'uichemy_is_composer_widget_node' ) ) {
				return false;
			}

			$blob    = '';
			$widgets = 0;
			foreach ( $ids as $id ) {
				// A Composer Builder document is UiChemy code from end to end.
				if ( self::is_cb_document( $id ) ) {
					$blob .= self::cb_code( $id );
					$widgets++;
					continue;
				}
				$raw  = get_post_meta( $id, '_elementor_data', true );
				$tree = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null;
				if ( ! is_array( $tree ) ) {
					return false; // Not an Elementor tree (e.g. builder template): unknown, keep everything.
				}
				if ( ! self::tree_is_composer_only( $tree, $widgets ) ) {
					return false;
				}
				$blob .= $raw;
			}

			self::$tree_blob = $blob;
			if ( class_exists( 'UiChemy_Composer_Manager' ) && method_exists( 'UiChemy_Composer_Manager', 'get_site_custom_code_option' ) ) {
				$site  = UiChemy_Composer_Manager::get_site_custom_code_option();
				$blob .= ( $site['head'] ?? '' ) . ( $site['footer'] ?? '' );
			}

			if ( $widgets < 1 ) {
				return false;
			}

			self::$page_blob = $blob;

			// Composer code that uses jQuery must keep working, so jQuery stays. That covers
			// code that mentions it, and scripts loaded by URL, which are not read here and
			// may need jQuery themselves. Elementor's own scripts are a separate question:
			// they stay only when the code actually uses Elementor's front-end API.
			self::$needs_jquery        = self::code_needs_jquery( $blob ) || self::scripts_may_need_jquery( $blob );
			self::$needs_elementor_js = (bool) preg_match( '/elementorFrontend|elementor-frontend|elementorProFrontend|waypoint/i', $blob );

			self::$composer_only = (bool) apply_filters( 'uichemy/perf/drop_elementor_assets', true );
			return self::$composer_only;
		}

		/**
		 * The code a Composer Builder document prints: html (with any inline
		 * script), js, and its own head / body-end code.
		 *
		 * @param int $post_id Post ID.
		 * @return string
		 */
		private static function cb_code( $post_id ) {
			$doc  = Uich_CB_Content::get_cb_content( (int) $post_id );
			$code = isset( $doc['content'] ) && is_array( $doc['content'] ) ? $doc['content'] : array();
			$out  = '';
			foreach ( array( 'html', 'js', 'before_head_end_html', 'before_body_end_html' ) as $part ) {
				$out .= isset( $code[ $part ] ) ? "\n" . (string) $code[ $part ] : '';
			}
			return $out;
		}

		/**
		 * Does this code use jQuery?
		 *
		 * `jQuery` itself always counts. `$(` / `$.` count too, unless the code
		 * declares its own `$` (a querySelector helper is common in hand-written
		 * and generated code), in which case they are that helper.
		 *
		 * @param string $code JavaScript or markup with inline scripts.
		 * @return bool
		 */
		private static function code_needs_jquery( $code ) {
			$code = (string) $code;
			if ( preg_match( '/jQuery/i', $code ) ) {
				return true;
			}
			if ( preg_match( '/(?:\b(?:var|let|const)\s+\$\s*=|\bfunction\s+\$\s*\()/', $code ) ) {
				return false;
			}
			return (bool) preg_match( '/\$\(|\$\./', $code );
		}

		/**
		 * Read a script file served from this site, so its own code can be
		 * checked instead of assuming it needs jQuery.
		 *
		 * @param string $url Script URL (absolute, or root-relative).
		 * @return string|null File contents, or null when it is not a readable local .js file.
		 */
		private static function local_script_code( $url ) {
			$host = wp_parse_url( $url, PHP_URL_HOST );
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			if ( '' === $path || ( $host && wp_parse_url( home_url(), PHP_URL_HOST ) !== $host ) || ( ! $host && 0 !== strpos( $path, '/' ) ) ) {
				return null;
			}
			if ( '.js' !== strtolower( substr( $path, -3 ) ) ) {
				return null;
			}
			$home = untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
			if ( '' !== $home && 0 === strpos( $path, $home . '/' ) ) {
				$path = substr( $path, strlen( $home ) );
			}
			$root = realpath( ABSPATH );
			$file = realpath( ABSPATH . ltrim( rawurldecode( $path ), '/' ) );
			if ( ! $root || ! $file || 0 !== strpos( $file, $root ) || ! is_readable( $file ) || filesize( $file ) > 2 * MB_IN_BYTES ) {
				return null;
			}
			$code = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file, read-only.
			return false === $code ? null : $code;
		}

		/**
		 * Does the authored code load a script by URL that may need jQuery?
		 *
		 * Finds every script URL: `<script src>` tags in section HTML and custom code,
		 * and the URLs in a section's assets list. A script is assumed to need jQuery
		 * unless it is a known library that does not (GSAP, Lenis, Swiper, analytics and
		 * so on). The assumption costs a little (jQuery stays on a page that did not need
		 * it); the opposite mistake breaks the page.
		 *
		 * @param string $blob Section data and custom code.
		 * @return bool
		 */
		private static function scripts_may_need_jquery( $blob ) {
			// Section data is JSON inside JSON: undo the escaping so URLs read normally.
			$text = str_replace( '\\/', '/', stripslashes( stripslashes( (string) $blob ) ) );

			$urls = array();
			if ( preg_match_all( '#<script\b[^>]*?\bsrc\s*=\s*["\']?([^"\'\s>]+)#i', $text, $m ) ) {
				$urls = array_merge( $urls, $m[1] );
			}
			// `.js` must end the file name (not sit inside a host such as cdn.jsdelivr.net).
			if ( preg_match_all( '#https?://[^\s"\'<>\\)]+?\.js(?=$|[?\#\s"\'<>\\)])(?:\?[^\s"\'<>\\)]*)?#i', $text, $m ) ) {
				$urls = array_merge( $urls, $m[0] );
			}

			$free = '#(gsap|scrolltrigger|motionpath|drawsvg|splittext|lenis|split-?type|anime|three|lottie|swiper|alpine|aos|googletagmanager|google-analytics|gtag|fbevents|hotjar|clarity|iframe_api|vimeo|recaptcha|turnstile|stripe)#i';
			foreach ( array_unique( $urls ) as $url ) {
				$url = html_entity_decode( (string) $url );
				$ok  = (bool) preg_match( $free, wp_parse_url( $url, PHP_URL_HOST ) . ' ' . wp_parse_url( $url, PHP_URL_PATH ) );
				// A script served from this site is read, not guessed about.
				if ( ! $ok ) {
					$local = self::local_script_code( $url );
					$ok    = null !== $local && ! self::code_needs_jquery( $local );
				}

				/**
				 * Filter whether a script URL is known not to need jQuery.
				 *
				 * @param bool   $ok  True when the script is known not to need jQuery.
				 * @param string $url The script URL.
				 */
				if ( ! apply_filters( 'uichemy/perf/jquery_free_script', $ok, $url ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Whether an Elementor tree holds only Composer widgets.
		 *
		 * @param array $nodes   Tree.
		 * @param int   $widgets Running widget count (by reference).
		 * @return bool
		 */
		private static function tree_is_composer_only( array $nodes, &$widgets ) {
			foreach ( $nodes as $node ) {
				if ( ! is_array( $node ) ) {
					continue;
				}
				if ( isset( $node['elType'] ) && 'widget' === $node['elType'] ) {
					if ( ! uichemy_is_composer_widget_node( $node ) ) {
						return false;
					}
					$widgets++;
				}
				if ( ! empty( $node['elements'] ) && is_array( $node['elements'] ) && ! self::tree_is_composer_only( $node['elements'], $widgets ) ) {
					return false;
				}
			}
			return true;
		}

		/**
		 * Dequeue Elementor's front-end runtime, jQuery, eicons and core block CSS when
		 * the page provably does not use them (Elementor's runtime needs jQuery, so
		 * those two go together).
		 *
		 * @return void
		 */
		public static function drop_unused_assets() {
			if ( ! self::should_optimize() ) {
				return;
			}

			// WooCommerce first: once its scripts are gone, jQuery may be too.
			self::drop_woocommerce_assets();

			if ( ! self::composer_only_page() ) {
				return;
			}

			$drop_js  = self::opt( 'perf_remove_js' );
			$drop_css = self::opt( 'perf_elementor_css' );

			if ( $drop_js ) {
				self::drop_unused_scripts();
			}
			if ( $drop_css ) {
				self::drop_unused_styles();
			}
		}

		/**
		 * True when this page shows nothing from WooCommerce, so its assets can go:
		 * it is not a shop, product, cart, checkout or account page; its own code
		 * and its UiChemy header / footer / single templates hold no WooCommerce
		 * element, block, shortcode or widget; and the theme cannot be showing
		 * WooCommerce itself - UiChemy owns the header and footer, or a classic
		 * theme has no WooCommerce widget in a sidebar.
		 *
		 * @return bool
		 */
		private static function woo_assets_unused() {
			if ( null !== self::$woo_unused ) {
				return self::$woo_unused;
			}
			self::$woo_unused = false;

			if ( ! class_exists( 'WooCommerce' ) || ! self::should_optimize() ) {
				return false;
			}
			foreach ( array( 'is_woocommerce', 'is_cart', 'is_checkout', 'is_account_page' ) as $is ) {
				if ( function_exists( $is ) && $is() ) {
					return false;
				}
			}

			$ids = array( (int) get_queried_object_id() );
			$own = array();
			if ( class_exists( 'UiChemy_Template_Resolver' ) ) {
				foreach ( array( 'header', 'footer', 'single' ) as $loc ) {
					$tid = (int) UiChemy_Template_Resolver::resolve( $loc );
					if ( $tid ) {
						$ids[]       = $tid;
						$own[ $loc ] = true;
					}
				}
			}
			if ( empty( $own['header'] ) || empty( $own['footer'] ) ) {
				if ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) {
					return false;
				}
				if ( self::theme_shows_woo_widget() ) {
					return false;
				}
			}

			$code = '';
			foreach ( array_filter( array_unique( $ids ) ) as $id ) {
				$code .= self::is_cb_document( $id ) ? self::cb_code( $id ) : '';
				$code .= (string) get_post_field( 'post_content', $id );
				$code .= (string) get_post_meta( $id, '_elementor_data', true );
				$bricks = get_post_meta( $id, '_bricks_page_content_2', true );
				$code  .= is_array( $bricks ) ? (string) wp_json_encode( $bricks ) : '';
			}
			if ( preg_match( self::WOO_MARKUP, $code ) ) {
				return false;
			}

			/**
			 * Filter whether this page's WooCommerce assets may be removed.
			 *
			 * @param bool $unused True when the page shows nothing from WooCommerce.
			 */
			self::$woo_unused = (bool) apply_filters( 'uichemy/perf/drop_woocommerce_assets', true );
			return self::$woo_unused;
		}

		/**
		 * Does an active sidebar hold a WooCommerce widget (classic or block)?
		 *
		 * @return bool
		 */
		private static function theme_shows_woo_widget() {
			$blocks = get_option( 'widget_block', array() );
			foreach ( (array) wp_get_sidebars_widgets() as $sidebar => $widgets ) {
				if ( 'wp_inactive_widgets' === $sidebar || ! is_array( $widgets ) ) {
					continue;
				}
				foreach ( $widgets as $widget ) {
					$widget = (string) $widget;
					if ( 0 === strpos( $widget, 'woocommerce_' ) ) {
						return true;
					}
					if ( preg_match( '/^block-(\d+)$/', $widget, $m ) && isset( $blocks[ $m[1] ]['content'] )
						&& preg_match( self::WOO_MARKUP, (string) $blocks[ $m[1] ]['content'] ) ) {
						return true;
					}
				}
			}
			return false;
		}

		/**
		 * Dequeue WooCommerce's CSS and scripts on a page that shows nothing from
		 * it (each with its own switch). The order attribution scripts are left to
		 * their own switch (delay_order_attribution()).
		 *
		 * @return void
		 */
		private static function drop_woocommerce_assets() {
			$css = self::opt( 'perf_woo_css' );
			$js  = self::opt( 'perf_woo_js' );
			if ( ( ! $css && ! $js ) || ! self::woo_assets_unused() ) {
				return;
			}

			$base = function_exists( 'WC' ) ? (string) wp_parse_url( WC()->plugin_url(), PHP_URL_PATH ) : '/plugins/woocommerce';
			$base = trailingslashit( $base ) . 'assets/';

			if ( $css ) {
				$styles = wp_styles();
				foreach ( (array) $styles->queue as $handle ) {
					$src = isset( $styles->registered[ $handle ] ) ? (string) $styles->registered[ $handle ]->src : '';
					if ( false !== strpos( $src, $base . 'css/' ) || 'woocommerce-inline' === $handle ) {
						wp_dequeue_style( $handle );
					}
				}
			}

			if ( $js ) {
				$scripts = wp_scripts();
				foreach ( (array) $scripts->queue as $handle ) {
					if ( in_array( $handle, self::WOO_ATTRIBUTION, true ) ) {
						continue;
					}
					$src = isset( $scripts->registered[ $handle ] ) ? (string) $scripts->registered[ $handle ]->src : '';
					if ( false !== strpos( $src, $base . 'js/' ) ) {
						wp_dequeue_script( $handle );
					}
				}
			}
		}

		/**
		 * Delay WooCommerce's order attribution scripts until the visitor's first
		 * scroll, click, touch or key press, on a page that shows nothing from
		 * WooCommerce. Every <script> of the handle (its data and its file) waits
		 * as an inert tag; a small loader replays them in order.
		 *
		 * @param string $tag    Script markup.
		 * @param string $handle Script handle.
		 * @param string $src    Script URL.
		 * @return string
		 */
		public static function delay_order_attribution( $tag, $handle, $src ) {
			if ( ! in_array( $handle, self::WOO_ATTRIBUTION, true ) || is_admin() ) {
				return $tag;
			}
			if ( ! self::is_enabled() || ! self::opt( 'perf_woo_order_attribution' ) || ! self::woo_assets_unused() ) {
				return $tag;
			}

			$tag = preg_replace_callback(
				'#<script\b([^>]*)>#i',
				static function ( $m ) {
					$attrs = preg_replace( '#\stype\s*=\s*([\'"])[^\'"]*\1#i', '', $m[1] );
					$attrs = preg_replace( '#\ssrc\s*=#i', ' data-uich-src=', $attrs );
					return '<script type="text/uich-delay"' . $attrs . '>';
				},
				(string) $tag
			);

			if ( ! self::$delay_loader_printed ) {
				self::$delay_loader_printed = true;
				$tag .= '<script id="uich-delay-loader">(function(){var d=document,w=window,done=0,ev=["scroll","pointerdown","keydown","touchstart"];'
					. 'function go(){if(done)return;done=1;ev.forEach(function(e){w.removeEventListener(e,go,{passive:true});});'
					. 'var list=[].slice.call(d.querySelectorAll(\'script[type="text/uich-delay"]\'));'
					. '(function next(){var o=list.shift();if(!o)return;var s=d.createElement("script");'
					. 'for(var i=0;i<o.attributes.length;i++){var a=o.attributes[i];if(a.name!=="type"&&a.name!=="data-uich-src")s.setAttribute(a.name,a.value);}'
					. 'var src=o.getAttribute("data-uich-src");if(src){s.src=src;s.async=false;s.onload=s.onerror=next;o.parentNode.replaceChild(s,o);}'
					. 'else{s.text=o.text;o.parentNode.replaceChild(s,o);next();}})();}'
					. 'ev.forEach(function(e){w.addEventListener(e,go,{passive:true});});})();</script>';
			}

			return $tag;
		}

		/**
		 * Dequeue Elementor's front-end runtime and jQuery (they go together).
		 *
		 * @return void
		 */
		private static function drop_unused_scripts() {
			$scripts = wp_scripts();

			// Elementor's front-end scripts, unless the page's code uses Elementor's API.
			if ( ! self::$needs_elementor_js ) {
				foreach ( (array) $scripts->queue as $handle ) {
					if ( 0 === strpos( $handle, 'elementor' ) || 'swiper' === $handle || 'share-link' === $handle ) {
						wp_dequeue_script( $handle );
					}
				}
			}

			// jQuery goes only when the page's code does not need it (and Elementor's
			// scripts, which need it, are gone) and nothing still queued depends on it.
			$needed = self::$needs_jquery || self::$needs_elementor_js;
			if ( self::$needs_jquery ) {
				// jQuery is normally only on the page because Elementor's scripts depend on it.
				// With those gone, nothing would load it, so load it for the page's own code.
				wp_enqueue_script( 'jquery' );
			}
			if ( ! $needed ) {
				foreach ( (array) $scripts->queue as $handle ) {
					if ( self::script_needs_jquery( $handle, $scripts ) ) {
						$needed = true;
						break;
					}
				}
			}
			if ( ! $needed ) {
				foreach ( array( 'jquery', 'jquery-core', 'jquery-migrate' ) as $h ) {
					wp_dequeue_script( $h );
					wp_deregister_script( $h );
				}
			}
		}

		/**
		 * Dequeue Elementor's stylesheets, fonts, eicons and core block CSS.
		 *
		 * @return void
		 */
		private static function drop_unused_styles() {
			// Elementor's own stylesheets on every breakpoint. Composer sections carry
			// their own scoped CSS; measured on desktop and 375px mobile, removing these
			// changes no style inside the widgets and only drops Elementor's widget
			// spacing between sections, even when Elementor containers wrap the widgets.
			//
			// Each handle belongs to one group, and each group has its own switch (see
			// registry()): css, fonts, icons, font_awesome, assets.
			// Exceptions: the kit CSS stays when authored code reads Elementor's global
			// variables (--e-global-*); eicons and Font Awesome come back (late, in the
			// footer) when a rendered section actually prints one of their classes.
			$on = array(
				'css'          => self::opt( 'perf_elementor_css' ),
				'fonts'        => self::opt( 'perf_elementor_fonts' ),
				'icons'        => self::opt( 'perf_elementor_icons' ),
				'font_awesome' => self::opt( 'perf_font_awesome' ),
				'assets'       => self::opt( 'perf_elementor_assets' ),
			);

			$kit_handle = 'elementor-post-' . (int) get_option( 'elementor_active_kit' );
			$uses_kit   = (bool) preg_match( '/--e-global|var\(\s*--e-/', self::$page_blob );

			foreach ( (array) wp_styles()->queue as $handle ) {
				$group = self::style_group( $handle );
				if ( '' === $group || empty( $on[ $group ] ) ) {
					continue;
				}
				if ( ( 'icons' === $group && self::$eicons_used ) || ( 'font_awesome' === $group && self::$fa_used ) || ( $uses_kit && $kit_handle === $handle ) ) {
					continue;
				}
				if ( 'font_awesome' === $group ) {
					self::$fa_dropped[] = $handle;
					// The FA4 shim registers a script under the same handle.
					wp_dequeue_script( $handle );
				}
				wp_dequeue_style( $handle );
			}

			// Core block-editor CSS is dead weight on a page with no blocks. It is part of
			// the "Disable CSS" switch (it is what that setting has always removed).
			if ( $on['css'] && ! has_blocks() ) {
				wp_dequeue_style( 'wp-block-library' );
				wp_dequeue_style( 'wp-block-library-theme' );
				wp_dequeue_style( 'classic-theme-styles' );
			}
		}

		/**
		 * Which Elementor group a stylesheet handle belongs to.
		 *
		 * @param string $handle Style handle.
		 * @return string css | fonts | icons | font_awesome | assets, or '' when it is not an Elementor asset.
		 */
		private static function style_group( $handle ) {
			$handle = (string) $handle;
			if ( 0 === strpos( $handle, 'elementor-gf-' ) ) {
				return 'fonts';
			}
			if ( preg_match( '/^(font-awesome|fontawesome|elementor-icons-fa-|elementor-icons-shared-)/', $handle ) ) {
				return 'font_awesome';
			}
			if ( 'elementor-icons' === $handle ) {
				return 'icons';
			}
			if ( preg_match( '/^(swiper$|e-swiper|e-animation-|e-shapes$|e-lightbox$|e-apple-webkit$|elementor-gallery$)/', $handle ) ) {
				return 'assets';
			}
			if ( preg_match( '/^(elementor-|widget-|base-desktop$|base-mobile$)/', $handle ) ) {
				return 'css';
			}
			return '';
		}

		/**
		 * Does a script, or anything it depends on, need jQuery?
		 *
		 * @param string     $handle  Script handle.
		 * @param WP_Scripts $scripts Registry.
		 * @param array      $seen    Visited handles.
		 * @return bool
		 */
		private static function script_needs_jquery( $handle, $scripts, array &$seen = array() ) {
			if ( isset( $seen[ $handle ] ) || empty( $scripts->registered[ $handle ] ) ) {
				return false;
			}
			$seen[ $handle ] = true;
			foreach ( (array) $scripts->registered[ $handle ]->deps as $dep ) {
				if ( 'jquery' === $dep || 'jquery-core' === $dep || 'jquery-migrate' === $dep || self::script_needs_jquery( $dep, $scripts, $seen ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Start buffering <head> output.
		 *
		 * @return void
		 */
		public static function start_head_buffer() {
			if ( ! self::should_optimize() ) {
				return;
			}
			self::$buffering = true;
			ob_start();
		}

		/**
		 * Stop buffering <head> output and print it with the optimizations applied.
		 *
		 * @return void
		 */
		public static function end_head_buffer() {
			if ( ! self::$buffering ) {
				return;
			}
			self::$buffering = false;
			$html            = ob_get_clean();
			if ( false === $html ) {
				return;
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Re-printing markup already printed by wp_head callbacks, with only loading attributes added.
			echo self::optimize_head_html( $html );
		}

		/**
		 * Make Google Fonts stylesheets non-blocking (when the filter below allows it).
		 *
		 * @param string $html Markup printed by wp_head.
		 * @return string
		 */
		public static function optimize_head_html( $html ) {
			$html = (string) $html;

			// 1. Google Fonts: swap in once loaded instead of blocking first paint.
			//    Every font URL we touch already uses display=swap (or Elementor's own
			//    font-display), so text paints in the fallback font meanwhile.
			/**
			 * Filter whether Google Fonts stylesheets load without blocking render.
			 * Off by default: in testing the font swap moved the section below the hero
			 * (CLS 0.025 -> 0.155) and cost more than the blocking request saved.
			 *
			 * @param bool $async Default false.
			 */
			$async_fonts = (bool) apply_filters( 'uichemy/perf/async_google_fonts', false );
			$html        = ! $async_fonts ? $html : preg_replace_callback(
				'#<link\b[^>]*>#i',
				static function ( $m ) {
					$tag = $m[0];
					if ( ! preg_match( '#\brel=([\'"])stylesheet\1#i', $tag )
						|| ! preg_match( '#\bhref=([\'"])https?://fonts\.googleapis\.com/#i', $tag )
						|| false !== stripos( $tag, 'onload=' ) ) {
						return $tag;
					}
					$async = preg_replace( '#\brel=([\'"])stylesheet\1#i', 'rel="preload" as="style" onload="this.onload=null;this.rel=\'stylesheet\'"', $tag, 1 );
					return $async . '<noscript>' . $tag . '</noscript>';
				},
				$html
			);

			return $html;
		}

		/**
		 * Note what a rendered Composer section needs from Elementor. Currently: if it
		 * prints an eicon class, re-queue eicons (WordPress prints a style enqueued
		 * during the body in the footer) and stop drop_unused_assets() removing it.
		 *
		 * @param string $html Rendered section HTML.
		 * @return void
		 */
		public static function note_rendered_markup( $html ) {
			$html = (string) $html;
			if ( ! self::$eicons_used && false !== stripos( $html, 'eicon-' )
				&& preg_match( '#\sclass\s*=\s*([\'"])[^\'"]*\beicon-[a-z]#i', $html ) ) {
				self::$eicons_used = true;
				if ( self::should_optimize() && wp_style_is( 'elementor-icons', 'registered' ) ) {
					wp_enqueue_style( 'elementor-icons' );
				}
			}
			if ( ! self::$fa_used && false !== stripos( $html, 'fa' )
				&& preg_match( '#\sclass\s*=\s*([\'"])[^\'"]*(?:\bfa-[a-z0-9]|\bfa[srlbdt]?\b)#i', $html ) ) {
				self::$fa_used = true;
				foreach ( self::$fa_dropped as $handle ) {
					if ( wp_style_is( $handle, 'registered' ) ) {
						wp_enqueue_style( $handle );
					}
				}
			}
		}

		/**
		 * Number of Composer sections rendered so far on this request (front end).
		 *
		 * @var int
		 */
		private static $sections_seen = 0;

		/**
		 * Set loading="lazy" on Composer <img> tags that have no loading attribute.
		 *
		 * Runs on every front-end Composer render (not the editor), independent of the
		 * Fast Load toggle, because markup authored in the Composer HTML box rarely
		 * carries the attribute and WordPress's own lazy-loading pass does not reach
		 * it. Which images stay eager:
		 *   - Fast Load on: a budget of 4 across the header and hero sections.
		 *   - Fast Load off (or not an optimizable page): every image in the first two
		 *     Composer sections, which are normally the header and hero.
		 *   - A Composer Builder document (uid uich-cb-page - a page, header or footer
		 *     template): the first images in render order, sharing that budget of 4.
		 * An image that already has a loading or fetchpriority attribute is left alone,
		 * so authors can opt a hero image out with loading="eager".
		 *
		 * @param string $html Section HTML.
		 * @param string $uid  Section/widget id.
		 * @return string
		 */
		public static function optimize_images( $html, $uid ) {
			$html = (string) $html;
			self::note_rendered_markup( $html );
			if ( ! self::is_enabled() || ! self::opt( 'perf_images' ) ) {
				return $html;
			}

			$has_img = false !== stripos( $html, '<img' );
			if ( '' === $html || ( ! $has_img && false === stripos( $html, 'preload' ) ) ) {
				return $html;
			}

			$index = $has_img ? self::$sections_seen++ : self::$sections_seen;
			// A Composer Builder document (page, header or footer template) arrives
			// whole, under one shared uid. It has no section role, so it gets the
			// eager budget in document order instead: without this, a page whose
			// header set roles had EVERY image made lazy, its hero included.
			$cb_doc = 'uich-cb-page' === (string) $uid;
			// Roles exist only when the critical CSS pass ran; without it (switched off
			// or not an optimizable request) fall back to "first two sections stay eager".
			$fast  = ! $cb_doc && self::should_optimize() && ! empty( self::$roles );
			$role  = $fast ? ( self::$roles[ (string) $uid ] ?? '' ) : '';

			// Edited with WP_HTML_Tag_Processor, never by string replacement: a regex
			// sees "<img" written inside an attribute value as a tag, and the quotes it
			// adds there can end that value and turn the rest into live attributes.
			$lazy_srcs = array();
			if ( $has_img ) {
				$tags = new WP_HTML_Tag_Processor( $html );
				while ( $tags->next_tag( array( 'tag_name' => 'IMG' ) ) ) {
					$loading = $tags->get_attribute( 'loading' );
					if ( null !== $loading || null !== $tags->get_attribute( 'fetchpriority' ) ) {
						// Already lazy in the authored markup: its preload must still go.
						$src = $tags->get_attribute( 'src' );
						if ( is_string( $loading ) && 'lazy' === strtolower( trim( $loading ) ) && is_string( $src ) ) {
							$lazy_srcs[ $src ] = true;
						}
						continue;
					}
					if ( $fast && ( 'header' === $role || 'hero' === $role ) && self::$eager_images < 4 ) {
						self::$eager_images++;
						continue;
					}
					if ( $cb_doc ) {
						if ( self::$eager_images < 4 ) {
							self::$eager_images++;
							continue;
						}
					} elseif ( ! $fast && $index < 2 ) {
						continue;
					}
					$tags->set_attribute( 'loading', 'lazy' );
					if ( null === $tags->get_attribute( 'decoding' ) ) {
						$tags->set_attribute( 'decoding', 'async' );
					}
					$src = $tags->get_attribute( 'src' );
					if ( is_string( $src ) ) {
						$lazy_srcs[ $src ] = true;
					}
				}
				$html = $tags->get_updated_html();
			}

			// Markup exported from React SSR ships a <link rel="preload" as="image"> for
			// every <img>. A preload fetches immediately and defeats loading="lazy".
			//   - Always: drop the preload of an image that was just made lazy.
			//   - Fast Load on, section below the hero or further down: drop every image
			//     preload — nothing there is on screen at load.
			//   - Fast Load on, hero: keep the preloads of its eager images and mark them
			//     fetchpriority="high" so the likely LCP image is fetched first.
			if ( false !== stripos( $html, 'preload' ) ) {
				$drop_all = $fast && 'header' !== $role && 'hero' !== $role;
				$boost    = $fast && 'hero' === $role;
				// A dropped preload loses its rel: the tag stays but fetches nothing.
				$tags = new WP_HTML_Tag_Processor( $html );
				while ( $tags->next_tag( array( 'tag_name' => 'LINK' ) ) ) {
					$rel = strtolower( trim( (string) $tags->get_attribute( 'rel' ) ) );
					$as  = strtolower( trim( (string) $tags->get_attribute( 'as' ) ) );
					if ( 'preload' !== $rel || 'image' !== $as ) {
						continue;
					}
					$href = $tags->get_attribute( 'href' );
					if ( $drop_all || ( is_string( $href ) && isset( $lazy_srcs[ $href ] ) ) ) {
						$tags->remove_attribute( 'rel' );
						continue;
					}
					if ( $boost && null === $tags->get_attribute( 'fetchpriority' ) ) {
						$tags->set_attribute( 'fetchpriority', 'high' );
					}
				}
				$html = $tags->get_updated_html();
			}

			return $html;
		}

		/**
		 * Make entrance animations LCP-safe: in the first frame (from / 0%) of every
		 * @keyframes block, turn `opacity:0` into `opacity:.01`.
		 *
		 * Chrome never takes a paint at opacity 0 as a Largest Contentful Paint
		 * candidate. When every above-the-fold element (hero image wrapper, heading,
		 * text, buttons) fades up from 0, the page has no candidate at all and
		 * Lighthouse / PageSpeed report NO_LCP (and with it, no TBT). 1% opacity is
		 * invisible to the eye but counts as painted.
		 *
		 * Keyframe names are global, so this runs on every Composer section's CSS
		 * (head critical CSS and footer CSS alike) — otherwise a later, untouched
		 * definition of the same name would win.
		 *
		 * @param string $css Scoped CSS.
		 * @return string
		 */
		public static function lcp_safe_keyframes( $css ) {
			$css = (string) $css;
			if ( false === stripos( $css, 'keyframes' ) || ! self::is_enabled() || ! self::opt( 'perf_lcp_keyframes' ) ) {
				return $css;
			}
			$out = preg_replace_callback(
				'/(@(?:-webkit-)?keyframes\s+[^{\s]+\s*\{\s*(?:from|0%)\s*(?:,[^{]*)?\{)([^}]*)(\})/i',
				static function ( $m ) {
					return $m[1] . preg_replace( '/(\bopacity\s*:\s*)0(?![.\d])/i', '${1}.01', $m[2] ) . $m[3];
				},
				$css
			);
			return null === $out ? $css : $out;
		}

		/**
		 * Load a post's Composer sections through its builder driver (cached per request).
		 *
		 * @param int $post_id Post ID.
		 * @return array Sections, or an empty array.
		 */
		private static function load_sections_for( $post_id ) {
			$post_id = (int) $post_id;
			if ( array_key_exists( $post_id, self::$sections_cache ) ) {
				return (array) self::$sections_cache[ $post_id ];
			}
			self::$sections_cache[ $post_id ] = array();
			if ( ! class_exists( 'UiChemy_Builder_Registry' ) || ! $post_id ) {
				return array();
			}
			// A Composer Builder document has no sections and prints its own CSS
			// in <head> (Uich_CB_Render). A page converted from Elementor keeps its
			// old Elementor data, which must not be read back as live sections:
			// that printed deleted sections' CSS and lazy-loaded the hero.
			if ( self::is_cb_document( $post_id ) ) {
				return array();
			}
			$builder = UiChemy_Builder_Registry::detect_post_builder( $post_id );
			$driver  = UiChemy_Builder_Registry::get( $builder );
			if ( ! $driver ) {
				return array();
			}
			$sections = $driver->load_sections( $post_id );
			if ( is_wp_error( $sections ) || ! is_array( $sections ) ) {
				return array();
			}
			self::$sections_cache[ $post_id ] = $sections;
			return $sections;
		}

		/**
		 * Is this post a Composer Builder document (one html/css/js document)?
		 *
		 * @param int $post_id Post ID.
		 * @return bool
		 */
		private static function is_cb_document( $post_id ) {
			return class_exists( 'Uich_CB_Content' ) && Uich_CB_Content::is_enabled( (int) $post_id );
		}

		/**
		 * Was this section's own CSS already printed in <head> (critical CSS or
		 * a 'Before Head' placement)?
		 *
		 * @param string $uid Section / widget id.
		 * @return bool
		 */
		public static function is_css_in_head( $uid ) {
			$uid = (string) $uid;
			return isset( self::$printed_uids[ $uid ] ) || isset( self::$head_css_uids[ $uid ] );
		}

		/**
		 * Was this section's JS already printed in <head> ('Before Head' placement)?
		 *
		 * @param string $uid Section / widget id.
		 * @return bool
		 */
		public static function is_js_in_head( $uid ) {
			return isset( self::$head_js_uids[ (string) $uid ] );
		}

		/**
		 * Print the CSS / JS of every section whose placement is 'Before Head'.
		 *
		 * Widgets render inside the_content, after wp_head, so a widget cannot put
		 * anything in <head> itself. This reads the page's own sections (and the
		 * resolved header / footer / single templates) up front, the same way the
		 * critical CSS does, and prints the opted-in ones here. Each widget then skips
		 * its footer output for what was printed (is_css_in_head / is_js_in_head).
		 * CSS and JS have separate settings: raw_css_placement, raw_js_placement.
		 * An unset placement (CSS or JS) follows default_placement(): the starting
		 * sections print here, later ones keep the footer output.
		 *
		 * @return void
		 */
		public static function print_head_placed_code() {
			if ( is_admin() || self::in_builder_context() ) {
				return;
			}
			if ( ! function_exists( 'uichemy_custom_code_allowed' ) || ! uichemy_custom_code_allowed() ) {
				return;
			}

			// A Composer Builder page's content is its builder document
			// (_uichemy_content), which prints its own code (Uich_CB_Render). The
			// sections left in its Elementor data are not on the page, so their
			// code must not run either: an empty builder page still ran a removed
			// section's full-screen preloader over the canvas and the live page.
			// Header / footer / single templates are checked on their own below.
			$page_id = (int) get_queried_object_id();
			$ids     = ( $page_id && class_exists( 'Uich_CB_Content' ) && Uich_CB_Content::is_enabled( $page_id ) ) ? array() : array( $page_id );
			if ( class_exists( 'UiChemy_Template_Resolver' ) ) {
				foreach ( array( 'header', 'footer', 'single' ) as $loc ) {
					$ids[] = (int) UiChemy_Template_Resolver::resolve( $loc );
				}
			}

			$css_out = array();
			$js_out  = array();
			foreach ( array_unique( array_filter( $ids ) ) as $post_id ) {
				// Only the Elementor widget skips its own output for this; others would run their JS twice.
				if ( class_exists( 'UiChemy_Builder_Registry' ) && 'elementor' !== UiChemy_Builder_Registry::detect_post_builder( $post_id ) ) {
					continue;
				}
				$trusted = self::author_allows_raw_code( $post_id );
				foreach ( array_values( self::load_sections_for( $post_id ) ) as $position => $sec ) {
					$uid      = (string) ( $sec['uid'] ?? '' );
					$settings = isset( $sec['settings'] ) && is_array( $sec['settings'] ) ? $sec['settings'] : array();
					if ( '' === $uid ) {
						continue;
					}

					// What the author chose, else the default for this position (starting
					// sections: head). 'body' keeps the footer output.
					$css_placement = (string) ( $settings['raw_css_placement'] ?? '' );
					if ( 'head' !== $css_placement && 'body' !== $css_placement ) {
						$css_placement = self::default_placement( 'css', $position );
					}

					$css = (string) ( $settings['raw_css'] ?? '' );
					if ( 'head' === $css_placement && '' !== trim( $css ) && ! self::is_css_in_head( $uid ) ) {
						if ( ! $trusted && class_exists( 'UiChemy_Composer_Manager' ) ) {
							$css = UiChemy_Composer_Manager::sanitize_css_block( $css );
						}
						$scoped = class_exists( 'UiChemy_Composer_Renderer' )
							? UiChemy_Composer_Renderer::scope_css_for_scope( $css, '.elementor-element-' . $uid )
							: $css;
						if ( '' !== trim( $scoped ) ) {
							self::$head_css_uids[ $uid ] = true;
							$css_out[]                   = '<style id="uich-head-css-' . esc_attr( $uid ) . '">' . "\n" . $scoped . "\n</style>";
						}
					}

					$js_placement = (string) ( $settings['raw_js_placement'] ?? '' );
					if ( 'head' !== $js_placement && 'body' !== $js_placement ) {
						$js_placement = self::default_placement( 'js', $position );
					}

					$js = (string) ( $settings['raw_js'] ?? '' );
					if ( $trusted && 'head' === $js_placement && '' !== trim( $js ) && ! self::is_js_in_head( $uid ) && class_exists( 'UiChemy_Composer_Renderer' ) ) {
						$runtime = UiChemy_Composer_Renderer::elementor_js_runtime( UiChemy_Composer_Renderer::l10n_js( $js, (string) $uid, (int) $post_id ), $uid );
						if ( '' !== $runtime ) {
							self::$head_js_uids[ $uid ] = true;
							// The DOM does not exist yet in <head>: run once it does (this is
							// after the footer scripts, so bundled libraries are ready too).
							$js_out[] = '<script id="uich-head-js-' . esc_attr( $uid ) . '">(function(){function r(){' . "\n" . $runtime . "\n" . '}if(document.readyState===\'loading\'){document.addEventListener(\'DOMContentLoaded\',r);}else{r();}})();</script>';
						}
					}
				}
			}

			// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Author CSS/JS; emitted only under the same capability rules as the footer output (uichemy_custom_code_allowed + author unfiltered_html, CSS sanitized otherwise).
			if ( $css_out ) {
				echo "\n<!-- UiChemy: CSS placed before head -->\n" . implode( "\n", $css_out ) . "\n";
			}
			if ( $js_out ) {
				echo "\n<!-- UiChemy: JS placed before head -->\n" . implode( "\n", $js_out ) . "\n";
			}
			// phpcs:enable
		}

		/**
		 * Queue a section's CSS or JS for the end of the body ('Before Body').
		 *
		 * Called by the widget, which has already applied scoping, sanitizing and the
		 * author-trust rule. Printed by print_body_placed_code() at wp_footer 9999,
		 * after every other footer script, so bundled libraries are ready. If that
		 * printer already ran (a widget rendered very late), print straight away.
		 *
		 * @param string $kind 'css' or 'js'.
		 * @param string $uid  Widget id.
		 * @param string $code Ready-to-print CSS or JS.
		 * @return void
		 */
		public static function queue_body_code( $kind, $uid, $code ) {
			$code = (string) $code;
			if ( '' === trim( $code ) || ! in_array( $kind, array( 'css', 'js' ), true ) ) {
				return;
			}
			$item = array(
				'kind' => $kind,
				'uid'  => (string) $uid,
				'code' => $code,
			);
			if ( self::$body_printed ) {
				self::print_body_item( $item );
				return;
			}
			self::$body_queue[] = $item;
		}

		/**
		 * Print the queued 'Before Body' CSS and JS.
		 *
		 * @return void
		 */
		public static function print_body_placed_code() {
			foreach ( self::$body_queue as $item ) {
				self::print_body_item( $item );
			}
			self::$body_queue   = array();
			self::$body_printed = true;
		}

		/**
		 * Queued code as it may be printed: no `</style` / `</script` can close its
		 * element early, whichever path queued it.
		 *
		 * @param string $kind 'css' or 'js'.
		 * @param string $code Code.
		 * @return string
		 */
		private static function code_safe( $kind, $code ) {
			if ( ! class_exists( 'UiChemy_Composer_Renderer' ) ) {
				return (string) preg_replace( 'css' === $kind ? '#</(style)#i' : '#</(script)#i', '<\\/$1', (string) $code );
			}
			return 'css' === $kind ? UiChemy_Composer_Renderer::style_safe( $code ) : UiChemy_Composer_Renderer::script_safe( $code );
		}

		/**
		 * Echo one queued item.
		 *
		 * @param array $item { kind, uid, code }
		 * @return void
		 */
		private static function print_body_item( $item ) {
			$id = esc_attr( $item['uid'] );
			// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Author CSS/JS already passed the widget's scoping, sanitizing and unfiltered_html rules.
			if ( 'css' === $item['kind'] ) {
				echo "\n<style id=\"uich-body-css-" . $id . "\">\n" . self::code_safe( 'css', $item['code'] ) . "\n</style>\n";
			} else {
				echo "\n<script id=\"uich-body-js-" . $id . "\">\n" . self::code_safe( 'js', $item['code'] ) . "\n</script>\n";
			}
			// phpcs:enable
		}

		/**
		 * Whether a post's author may emit raw code (same rule as the widget).
		 *
		 * @param int $post_id Post ID.
		 * @return bool
		 */
		private static function author_allows_raw_code( $post_id ) {
			// Author and last editor (Uich_Dynamic::author_trusted()).
			if ( (int) $post_id && class_exists( 'Uich_Dynamic' ) ) {
				return Uich_Dynamic::author_trusted( (int) $post_id );
			}
			$author_id = (int) get_post_field( 'post_author', (int) $post_id );
			return $author_id > 0 && user_can( $author_id, 'unfiltered_html' );
		}

		/**
		 * Check whether a section UID had its critical CSS inlined in <head>.
		 *
		 * @param string $uid
		 * @return bool
		 */
		public static function is_critical_uid( $uid ) {
			return isset( self::$printed_uids[ (string) $uid ] );
		}

		/**
		 * Inlines the critical CSS for the first header and hero sections directly in <head>.
		 *
		 * @return void
		 */
		public static function print_critical_header_hero_css() {
			if ( ! self::should_optimize() || ! self::opt( 'perf_critical_css' ) ) {
				return;
			}

			$critical_css = self::get_header_hero_critical_css();
			if ( '' === trim( $critical_css ) ) {
				return;
			}

			// Icon font guard ensures Font Awesome, Dashicons, and eicons do not flash tofu boxes.
			$guard = '';
			if ( class_exists( 'UiChemy_Composer_Renderer' ) ) {
				$guard = UiChemy_Composer_Renderer::icon_font_guard();
			}

			echo "\n<!-- UiChemy Fast Load Critical CSS: First Header & Hero Section -->\n";
			if ( '' !== $guard ) {
				echo $guard . "\n";
			}
			echo "<style id=\"uich-critical-header-hero\">\n" . $critical_css . "\n</style>\n";
		}

		/**
		 * Build critical CSS for header and hero sections.
		 *
		 * @return string Scoped CSS block.
		 */
		public static function get_header_hero_critical_css() {
			$post_id = get_queried_object_id();
			if ( ! $post_id && ( is_front_page() || is_home() ) ) {
				$post_id = (int) get_option( 'page_on_front' );
			}

			$css_parts = array();

			// 1. Check if an active UiChemy Theme Builder header template exists
			$header_template_id = 0;
			if ( class_exists( 'UiChemy_Template_Resolver' ) ) {
				$header_template_id = (int) UiChemy_Template_Resolver::resolve( 'header' );
			}

			if ( $header_template_id ) {
				$header_css = self::extract_sections_css( $header_template_id, 'all' );
				if ( '' !== $header_css ) {
					$css_parts[] = "/* --- UiChemy Header Template (ID: {$header_template_id}) --- */\n" . $header_css;
				}
			}

			// 2. Extract sections from the current page
			if ( $post_id ) {
				$mode     = $header_template_id ? 'hero_only' : 'header_and_hero';
				$page_css = self::extract_sections_css( $post_id, $mode );
				if ( '' !== $page_css ) {
					$css_parts[] = "/* --- UiChemy Page Hero / Above-the-fold (Post: {$post_id}) --- */\n" . $page_css;
				}
			}

			return implode( "\n\n", $css_parts );
		}

		/**
		 * Extract and scope the CSS for designated sections of a post.
		 *
		 * @param int    $post_id Post ID.
		 * @param string $mode    'all' | 'hero_only' | 'header_and_hero'.
		 * @return string
		 */
		private static function extract_sections_css( $post_id, $mode ) {
			if ( ! class_exists( 'UiChemy_Builder_Registry' ) ) {
				return '';
			}

			$builder  = UiChemy_Builder_Registry::detect_post_builder( $post_id );
			$sections = self::load_sections_for( $post_id );
			if ( empty( $sections ) ) {
				return '';
			}

			// uid => role. 'below' is a starting section after the hero, which is
			// usually partly visible on first paint.
			$picked = array();

			if ( 'all' === $mode ) {
				// Header template: every section belongs to the header.
				foreach ( $sections as $sec ) {
					$picked[] = array( $sec, 'header' );
				}
			} else {
				// The starting sections are picked by position alone; section labels and
				// markup play no part, so a section named "hero" further down is never
				// treated as the top of the page.
				//   Header template: 0 = hero, 1-2 = below.
				//   No header template (page carries its own header): 0 = header,
				//   1 = hero, 2 = below.
				$hero_idx = 'hero_only' === $mode ? 0 : 1;
				foreach ( array_slice( array_values( $sections ), 0, self::STARTING_SECTIONS ) as $i => $sec ) {
					if ( $i < $hero_idx ) {
						$role = 'header';
					} elseif ( $i === $hero_idx ) {
						$role = 'hero';
					} else {
						$role = 'below';
					}
					$picked[] = array( $sec, $role );
				}
			}

			$css_out = array();

			foreach ( $picked as $pair ) {
				list( $sec, $role ) = $pair;
				$uid                = (string) ( $sec['uid'] ?? '' );
				if ( '' === $uid || isset( self::$printed_uids[ $uid ] ) ) {
					continue;
				}
				self::$roles[ $uid ] = $role;

				$settings = isset( $sec['settings'] ) && is_array( $sec['settings'] ) ? $sec['settings'] : array();
				// The author placed this section's CSS 'Before Body' on purpose: keep it
				// out of <head> (the widget prints it at the end of the body).
				if ( 'body' === ( $settings['raw_css_placement'] ?? '' ) ) {
					continue;
				}
				self::$printed_uids[ $uid ] = true;
				$raw_css                    = isset( $settings['raw_css'] ) ? (string) $settings['raw_css'] : '';
				if ( '' === trim( $raw_css ) ) {
					continue;
				}
				// The rule the widget and the head placement apply: an author who may
				// not publish code gets sanitized CSS (no @import, no script hooks).
				if ( ! self::author_allows_raw_code( $post_id ) && class_exists( 'UiChemy_Composer_Manager' ) ) {
					$raw_css = UiChemy_Composer_Manager::sanitize_css_block( $raw_css );
				}

				if ( 'elementor' === $builder ) {
					$scope_selector = '.elementor-element-' . $uid;
				} else {
					$scope_selector = '.uichemy-composer-' . $uid;
				}

				if ( class_exists( 'UiChemy_Composer_Renderer' ) ) {
					$scoped = UiChemy_Composer_Renderer::scope_css_for_scope( $raw_css, $scope_selector );
				} else {
					$scoped = $raw_css;
				}

				if ( '' !== trim( $scoped ) ) {
					$label     = ! empty( $sec['label'] ) ? ' [' . esc_html( $sec['label'] ) . ']' : '';
					$label    .= ' (' . $role . ')';
					$safe_uid  = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $uid );
					$css_out[] = "/* Section UID: {$safe_uid}{$label} */\n" . $scoped;
				}
			}

			return implode( "\n\n", $css_out );
		}
	}
}
