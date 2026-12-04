<?php
/**
 * UiChemy Multilingual: the language switcher, one renderer for every place.
 *
 * Uich_L10n_Switcher::render() builds the markup used by:
 *   - the shortcode `[uichemy_language_switcher flags="1" names="english" layout="dropdown" hide_current="1" class=""]`;
 *   - the dynamic block `uichemy/language-switcher` (assets/l10n/blocks/language-switcher, server-rendered);
 *   - nothing else needs it: Twig `languages()` reads the same items through UiChemy_I18n::switcher_items().
 * The classic-menu item ("Language switcher" box on Appearance > Menus: a custom link to `#uich-l10n-switcher`)
 * is expanded at `wp_nav_menu_objects` into the current language (parent) and the other languages (children).
 *
 * Options (defaults from `settings.switcher`): `flags` (emoji flag from the locale's region: fr_FR => FR; a locale
 * without a region takes the country in Uich_L10n_Languages::REGIONS (ar => SA, ja => JP), or none), `names`
 * native|english|code, `layout` inline|dropdown (a `<details>` element: no script, so Escape does not close it;
 * a click outside or on the summary does), `hide_current`, `class`.
 *
 * The switcher's own words ("Language" as the list's label and the dropdown's hidden prefix) are in the page's
 * language: this plugin's translation, else WordPress's own ("Language", wp-login.php), else WORDS.
 *
 * Every link carries `hreflang` and `lang`, so the content link overlay never re-prefixes it.
 * The only bytes added to a page: one `<style id="uich-l10n-switcher">` (< 1 KB), printed once, only where a
 * switcher renders. A dropdown also loads `assets/l10n/switcher-ui.js` (footer): Escape closes it and gives
 * focus back to its summary, Arrow keys move through the languages, a click outside or on a language closes it;
 * without the script the `<details>` works as before.
 *
 * Placement (`settings.switcher.placement`, set through the settings route; none on the dashboard), a switcher nobody has to add:
 *   - `floating`: a dropdown fixed in the bottom corner at the end of the line (right on left-to-right pages, left on
 *     right-to-left ones), printed at `wp_footer`; filter `uichemy/l10n/floating_switcher`;
 *   - `menu`: the classic menu item at the end of the main menu location (menu_location()), or the switcher at the end
 *     of the first Navigation block in a block theme; where neither prints (a page builder's own header, a theme
 *     without menus) the floating switcher shows instead, so visitors always have one;
 *   - `manual`: only where a block, shortcode or menu item is added.
 * Never in wp-admin, feeds, embeds, the Customizer, a builder's canvas, or on an address that stays in the site
 * language (Settings > Don't translate). None stored reads as `manual`: no switcher shows until one is placed.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Switcher' ) ) {

	/**
	 * Switcher renderer, block and menu item.
	 */
	class Uich_L10n_Switcher {

		/**
		 * Block name.
		 */
		const BLOCK = 'uichemy/language-switcher';

		/**
		 * URL of the classic-menu placeholder item.
		 */
		const MENU_URL = '#uich-l10n-switcher';

		/**
		 * The inline style (inline list, dropdown, flag, hidden label). Logical properties: RTL-safe.
		 * The open list lines up with its trigger's start edge and its text starts there too (a
		 * header or column set to text-align:center no longer centres the languages). The `<details>`
		 * fills its line (a block theme's content column gives it the column's width and margins), while
		 * the trigger keeps its own width, so trigger and list both start where the content starts.
		 * When the list would run off the screen, switcher-ui.js moves it back inside.
		 */
		const STYLE = '.uich-lang-switcher ul{list-style:none;margin:0;padding:0;display:flex;flex-wrap:wrap;gap:.25em 1em}.uich-lang-switcher a{text-decoration:none}.uich-lang-switcher a[aria-current]{font-weight:700;text-decoration:underline}details.uich-lang-switcher{position:relative}.uich-lang-switcher summary{width:fit-content;cursor:pointer;padding:.3em .7em;border:1px solid #8886;border-radius:6px}details.uich-lang-switcher ul{position:absolute;z-index:99;top:calc(100% + 4px);display:block;text-align:start;padding:.3em 0;background:Canvas;color:CanvasText;border:1px solid #8886;border-radius:6px;box-shadow:0 8px 24px #0002}details.uich-lang-switcher a{display:block;padding:.3em .9em;white-space:nowrap}details.uich-lang-switcher a:hover{background:#8882}[class*=uich-lang-switcher] .uich-flag{margin-inline-end:.3em}.uich-lang-switcher .uich-sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap}';

		/**
		 * "Language" in the page's language when neither this plugin nor WordPress has a translation.
		 */
		const WORDS = array(
			'ar' => 'اللغة',
			'cs' => 'Jazyk',
			'da' => 'Sprog',
			'de' => 'Sprache',
			'el' => 'Γλώσσα',
			'es' => 'Idioma',
			'fa' => 'زبان',
			'fi' => 'Kieli',
			'fr' => 'Langue',
			'he' => 'שפה',
			'hi' => 'भाषा',
			'hu' => 'Nyelv',
			'id' => 'Bahasa',
			'it' => 'Lingua',
			'ja' => '言語',
			'ko' => '언어',
			'nb' => 'Språk',
			'nl' => 'Taal',
			'pl' => 'Język',
			'pt' => 'Idioma',
			'ro' => 'Limbă',
			'ru' => 'Язык',
			'sv' => 'Språk',
			'th' => 'ภาษา',
			'tr' => 'Dil',
			'uk' => 'Мова',
			'vi' => 'Ngôn ngữ',
			'zh' => '语言',
		);

		/**
		 * Synthetic menu item IDs start here (never a real post ID on a sane site).
		 */
		const MENU_ID_BASE = 1900000000;

		/**
		 * The floating switcher's style (printed with it only). Logical properties: RTL-safe.
		 */
		const FLOAT_STYLE = '.uich-lang-float{position:fixed;bottom:calc(16px + env(safe-area-inset-bottom,0px));z-index:99990;font:14px/1.4 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:#1f2937}.uich-lang-float.is-bottom-end{inset-inline-end:16px}.uich-lang-float.is-bottom-start{inset-inline-start:16px}.uich-lang-float .uich-lang-switcher summary{display:flex;align-items:center;gap:.35em;list-style:none;padding:.5em .95em;background:#fff;color:#1f2937;border:1px solid #d1d5db;border-radius:999px;box-shadow:0 4px 14px rgba(0,0,0,.16)}.uich-lang-float summary::-webkit-details-marker{display:none}.uich-lang-float summary::after{content:"";width:.38em;height:.38em;margin-inline-start:.25em;border:solid currentColor;border-width:0 1.5px 1.5px 0;transform:translateY(-20%) rotate(45deg)}.uich-lang-float [open] summary::after{transform:translateY(20%) rotate(-135deg)}.uich-lang-float .uich-lang-switcher ul{top:auto;bottom:calc(100% + 8px);max-height:min(60vh,420px);overflow:auto;background:#fff;color:#1f2937;border-color:#d1d5db;border-radius:10px}.uich-lang-float.is-bottom-end .uich-lang-switcher ul{inset-inline:auto 0}.uich-lang-float .uich-lang-switcher a{color:#1f2937}.uich-lang-float .uich-lang-switcher a:hover{background:#f3f4f6}.uich-lang-float a:focus-visible,.uich-lang-float summary:focus-visible{outline:2px solid #2563eb;outline-offset:2px}@media print{.uich-lang-float{display:none}}';

		/**
		 * The floating switcher's corners.
		 */
		const FLOAT_POSITIONS = array( 'bottom-end', 'bottom-start' );

		/**
		 * Locations tried first for the `menu` placement, in this order; else the theme's first location with a menu.
		 */
		const MAIN_LOCATIONS = array( 'primary', 'main', 'main-menu', 'primary-menu', 'menu-1', 'header', 'header-menu', 'top' );

		/**
		 * Handle of the dropdown's keyboard script.
		 */
		const UI_HANDLE = 'uich-l10n-switcher-ui';

		/**
		 * Whether the style was printed in this request.
		 *
		 * @var bool
		 */
		private static $styled = false;

		/**
		 * Whether a menu printed a switcher in this request (the `menu` placement then needs no floating one).
		 *
		 * @var bool
		 */
		private static $in_menu = false;

		/**
		 * Whether the first Navigation block of the request was seen (block themes, `menu` placement).
		 *
		 * @var bool
		 */
		private static $nav_seen = false;

		/**
		 * Hook in (every request: the block and the menu box live in wp-admin, the markup on the front end).
		 *
		 * @return void
		 */
		public static function init() {
			add_action( 'init', array( __CLASS__, 'register_block' ) );
			add_filter( 'wp_nav_menu_objects', array( __CLASS__, 'menu_objects' ), 20, 2 );
			add_filter( 'wp_get_nav_menu_items', array( __CLASS__, 'menu_items' ), 20, 3 );
			add_filter( 'nav_menu_link_attributes', array( __CLASS__, 'menu_link_attributes' ), 20, 2 );
			add_filter( 'render_block_core/navigation-link', array( __CLASS__, 'navigation_link' ), 20, 2 );
			add_filter( 'block_core_navigation_listable_blocks', array( __CLASS__, 'navigation_listable' ) );
			add_filter( 'block_type_metadata', array( __CLASS__, 'navigation_allowed' ) );
			add_action( 'admin_head-nav-menus.php', array( __CLASS__, 'menu_box' ) );
			add_filter( 'uichemy/l10n/switcher_items', array( __CLASS__, 'keep_query' ), 97 );
			add_filter( 'uichemy/l10n/switcher_items', array( __CLASS__, 'scheme' ), 98 );
			add_filter( 'uichemy/l10n/switcher_items', array( __CLASS__, 'no_addresses' ), 99 );
			if ( ! is_admin() ) {
				add_filter( 'wp_nav_menu_objects', array( __CLASS__, 'menu_append' ), 19, 2 );
				add_filter( 'render_block_core/navigation', array( __CLASS__, 'navigation_append' ), 20, 2 );
				add_action( 'wp_footer', array( __CLASS__, 'floating' ), 5 );
			}
		}

		/**
		 * Where the switcher shows without being added by hand (setting `switcher.placement`).
		 *
		 * @return string floating|menu|manual
		 */
		public static function placement() {
			$stored = Uich_L10n_Languages::get( 'switcher' );
			$place  = is_array( $stored ) && isset( $stored['placement'] ) ? (string) $stored['placement'] : 'manual';
			return in_array( $place, Uich_L10n_Languages::PLACEMENTS, true ) ? $place : 'manual';
		}

		/**
		 * Whether this request is a front-end page view that may get a switcher nobody added:
		 * not wp-admin, REST, AJAX, a feed, an embed, the Customizer, the live editor or a page
		 * builder's canvas, and not an address that stays in the site language.
		 *
		 * @return bool
		 */
		public static function auto_page() {
			if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || is_feed() || is_embed() || is_robots() || is_customize_preview() ) {
				return false;
			}
			if ( class_exists( 'Uich_L10n_Live_Edit' ) && Uich_L10n_Live_Edit::active() ) {
				return false;
			}
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only checks of the request.
			if ( isset( $_GET['elementor-preview'] ) || isset( $_GET['uichemy_tb_preview'] ) || isset( $_GET['uichemy_tb_embed'] ) ) {
				return false;
			}
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
			if ( function_exists( 'bricks_is_builder' ) && bricks_is_builder() ) {
				return false;
			}
			$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only matched against the exclusion rules.
			return ! ( class_exists( 'Uich_L10n_Exclusions' ) && Uich_L10n_Exclusions::url_excluded( $uri ) );
		}

		/**
		 * The classic menu location the `menu` placement adds the switcher to: the first of
		 * MAIN_LOCATIONS with a menu, else the theme's first location with one ('' = none).
		 *
		 * @return string
		 */
		public static function menu_location() {
			$assigned = array_filter( (array) get_nav_menu_locations() );
			$pick     = '';
			foreach ( self::MAIN_LOCATIONS as $name ) {
				if ( isset( $assigned[ $name ] ) ) {
					$pick = $name;
					break;
				}
			}
			if ( '' === $pick ) {
				foreach ( array_keys( (array) get_registered_nav_menus() ) as $name ) {
					if ( isset( $assigned[ $name ] ) ) {
						$pick = (string) $name;
						break;
					}
				}
			}
			/**
			 * Filters the menu location the language switcher is added to when its placement is "menu"
			 * ('' = none: the floating switcher shows instead).
			 *
			 * @param string $location Location name.
			 * @param array  $assigned Locations with a menu { location => menu ID }.
			 */
			return (string) apply_filters( 'uichemy/l10n/switcher_menu_location', $pick, $assigned );
		}

		/**
		 * `wp_nav_menu_objects` (19, before menu_objects() expands it): the `menu` placement adds the
		 * switcher item at the end of the main menu location, unless the menu has one already or shows
		 * one level only (the other languages would be hidden).
		 *
		 * @param array    $items Sorted menu items.
		 * @param stdClass $args  wp_nav_menu() args.
		 * @return array
		 */
		public static function menu_append( $items, $args = null ) {
			if ( ! is_array( $items ) || ! $items || ! is_object( $args ) || empty( $args->theme_location ) || 'menu' !== self::placement() ) {
				return $items;
			}
			if ( isset( $args->depth ) && 1 === (int) $args->depth ) {
				return $items;
			}
			if ( self::menu_location() !== (string) $args->theme_location || ! self::auto_page() ) {
				return $items;
			}
			foreach ( $items as $item ) {
				if ( self::is_placeholder( $item ) ) {
					return $items;
				}
			}
			$items[] = new WP_Post(
				(object) array(
					'ID'                    => self::MENU_ID_BASE + 999999,
					'db_id'                 => self::MENU_ID_BASE + 999999,
					'post_type'             => 'nav_menu_item',
					'post_status'           => 'publish',
					'post_parent'           => 0,
					'menu_order'            => count( $items ) + 1,
					'menu_item_parent'      => '0',
					'object_id'             => '0',
					'object'                => 'custom',
					'type'                  => 'custom',
					'type_label'            => __( 'Custom Link', 'uichemy' ),
					'title'                 => __( 'Language switcher', 'uichemy' ),
					'url'                   => self::MENU_URL,
					'target'                => '',
					'attr_title'            => '',
					'description'           => '',
					'classes'               => array( 'menu-item', 'menu-item-type-custom', 'menu-item-object-custom' ),
					'xfn'                   => '',
					'current'               => false,
					'current_item_ancestor' => false,
					'current_item_parent'   => false,
				)
			);
			return $items;
		}

		/**
		 * `render_block_core/navigation`: the `menu` placement in a block theme (no classic menu
		 * location) adds the switcher at the end of the first Navigation block, the header's.
		 *
		 * @param string $block_content Rendered Navigation block.
		 * @param array  $block         Parsed block.
		 * @return string
		 */
		public static function navigation_append( $block_content, $block = array() ) {
			if ( self::$nav_seen || ! is_string( $block_content ) || '' === $block_content || 'menu' !== self::placement() || ! self::auto_page() ) {
				return $block_content;
			}
			self::$nav_seen = true;
			if ( '' !== self::menu_location() ) {
				return $block_content; // A classic location gets it (menu_append()).
			}
			if ( false !== strpos( $block_content, 'uich-lang-switcher' ) ) {
				self::$in_menu = true; // The menu has a switcher already.
				return $block_content;
			}
			$end = strrpos( $block_content, '</ul>' );
			if ( false === $end ) {
				return $block_content;
			}
			$html = self::render( array( 'layout' => 'dropdown' ) );
			if ( '' === $html ) {
				return $block_content;
			}
			self::$in_menu = true;
			return substr_replace( $block_content, '<li class="wp-block-navigation-item uich-lang-switcher-item">' . $html . '</li>', $end, 0 );
		}

		/**
		 * The floating switcher's corner on this page ('' = none): `floating`, or `menu` when no menu
		 * printed a switcher.
		 *
		 * @return string bottom-end|bottom-start|''
		 */
		public static function floating_position() {
			$place = self::placement();
			$pos   = 'floating' === $place || ( 'menu' === $place && ! self::$in_menu ) ? 'bottom-end' : 'off';
			/**
			 * Filters the floating switcher's position on this page: 'off', 'bottom-end' or 'bottom-start'.
			 * End is the right on left-to-right pages and the left on right-to-left ones.
			 *
			 * @param string $pos From the switcher's placement setting.
			 */
			$pos = (string) apply_filters( 'uichemy/l10n/floating_switcher', $pos );
			if ( ! in_array( $pos, self::FLOAT_POSITIONS, true ) || ! self::auto_page() ) {
				return '';
			}
			return $pos;
		}

		/**
		 * `wp_footer` (5): the floating switcher. Fixed in a corner, so the page never moves.
		 *
		 * @return void
		 */
		public static function floating() {
			$pos = self::floating_position();
			if ( '' === $pos ) {
				return;
			}
			$html = self::render(
				array(
					'layout' => 'dropdown',
					'class'  => 'uich-lang-float__menu',
				)
			);
			if ( '' === $html ) {
				return;
			}
			echo '<div class="uich-lang-float is-' . esc_attr( $pos ) . '">' . $html . '</div><style id="uich-l10n-float">' . self::FLOAT_STYLE . '</style>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() escapes; a constant style.
		}

		/**
		 * `uichemy/l10n/switcher_items`: a visitor's sort and filter choice on a
		 * listing (WooCommerce's `orderby`, `order`, price, rating and layered-nav
		 * filters) stays when they switch language. Only the switcher's
		 * links carry it; hreflang and canonical addresses stay clean.
		 *
		 * @param array $items Items.
		 * @return array
		 */
		public static function keep_query( $items ) {
			if ( ! is_array( $items ) || empty( $_GET ) || is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: copied into links.
				return $items;
			}
			/**
			 * Filters the query keys the language switcher keeps (exact names; a
			 * trailing `*` matches a prefix).
			 *
			 * @param string[] $keys Keys.
			 */
			$keys = (array) apply_filters( 'uichemy/l10n/switcher_query_keys', array( 'orderby', 'order', 'min_price', 'max_price', 'rating_filter', 'filter_*', 'query_type_*' ) );
			$keep = array();
			foreach ( wp_unslash( $_GET ) as $name => $value ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised below, read-only.
				if ( ! is_string( $name ) || ! is_scalar( $value ) ) {
					continue;
				}
				foreach ( $keys as $key ) {
					$key = (string) $key;
					$hit = '*' === substr( $key, -1 ) ? 0 === strpos( $name, substr( $key, 0, -1 ) ) : $name === $key;
					if ( $hit && preg_match( '/^[a-z0-9_-]+$/i', $name ) ) {
						$keep[ $name ] = rawurlencode( sanitize_text_field( (string) $value ) );
						break;
					}
				}
			}
			if ( ! $keep ) {
				return $items;
			}
			foreach ( $items as $i => $item ) {
				if ( is_array( $item ) && ! empty( $item['url'] ) ) {
					$items[ $i ]['url'] = add_query_arg( $keep, (string) $item['url'] );
				}
			}
			return $items;
		}

		/**
		 * `uichemy/l10n/switcher_items`: every link uses home_url()'s scheme, as hreflang
		 * and the canonical do. Language homes are built from the stored
		 * home address, which keeps its own scheme behind an https proxy.
		 *
		 * @param array $items Items.
		 * @return array
		 */
		public static function scheme( $items ) {
			$scheme = (string) wp_parse_url( home_url( '/' ), PHP_URL_SCHEME );
			if ( '' === $scheme || ! is_array( $items ) ) {
				return $items;
			}
			foreach ( $items as $i => $item ) {
				if ( is_array( $item ) && isset( $item['url'] ) && is_string( $item['url'] ) && '' !== $item['url'] ) {
					$items[ $i ]['url'] = set_url_scheme( $item['url'], $scheme );
				}
			}
			return $items;
		}

		/**
		 * The switcher's options: the stored defaults, overridden by the caller's.
		 *
		 * @param array $args { flags, names, layout, hide_current, class } (strings or booleans; '' = default).
		 * @return array { flags: bool, names: string, layout: string, hide_current: bool, class: string }
		 */
		public static function args( array $args ) {
			$stored = Uich_L10n_Languages::get( 'switcher' );
			$stored = is_array( $stored ) ? $stored : array();
			$out    = array(
				'flags'        => ! empty( $stored['flags'] ),
				'names'        => isset( $stored['names'] ) && in_array( $stored['names'], Uich_L10n_Languages::NAME_STYLES, true ) ? (string) $stored['names'] : 'native',
				'layout'       => isset( $stored['layout'] ) && 'dropdown' === $stored['layout'] ? 'dropdown' : 'inline',
				'hide_current' => ! empty( $stored['hide_current'] ),
				'class'        => '',
			);
			foreach ( array( 'flags', 'hide_current' ) as $flag ) {
				if ( isset( $args[ $flag ] ) && '' !== $args[ $flag ] && null !== $args[ $flag ] ) {
					$out[ $flag ] = self::truthy( $args[ $flag ] );
				}
			}
			if ( isset( $args['names'] ) && in_array( $args['names'], Uich_L10n_Languages::NAME_STYLES, true ) ) {
				$out['names'] = (string) $args['names'];
			}
			if ( isset( $args['layout'] ) && in_array( $args['layout'], array( 'inline', 'dropdown' ), true ) ) {
				$out['layout'] = (string) $args['layout'];
			}
			if ( isset( $args['class'] ) && is_string( $args['class'] ) ) {
				$out['class'] = trim( implode( ' ', array_filter( array_map( 'sanitize_html_class', preg_split( '/\s+/', $args['class'] ) ) ) ) );
			}
			return $out;
		}

		/**
		 * `uichemy/l10n/switcher_items` (Twig `languages()`, the block, the menu item):
		 * none with plain permalinks, which have no language addresses.
		 *
		 * @param array $items Items.
		 * @return array
		 */
		public static function no_addresses( $items ) {
			return Uich_L10n_Links_Filter::addresses() ? $items : array();
		}

		/**
		 * The switcher items for this request (provider's, with English names and flags).
		 * Outside a page view (the block editor's preview through REST) every language links to its home.
		 *
		 * @return array[] { code, name, english, url, current, flag, emoji, locale }
		 */
		public static function items() {
			if ( ! Uich_L10n_Links_Filter::addresses() ) {
				return array(); // Plain permalinks: no language addresses to link to.
			}
			$items = class_exists( 'UiChemy_I18n' ) ? (array) UiChemy_I18n::switcher_items() : array();
			$rest  = ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || is_admin();
			$out   = array();
			foreach ( $items as $item ) {
				if ( ! is_array( $item ) || ! isset( $item['code'], $item['url'] ) ) {
					continue;
				}
				if ( $rest ) {
					$item['url'] = Uich_L10n_Links_Filter::url_for( Uich_L10n_Links_Filter::raw_home() . '/', (string) $item['code'] );
					unset( $item['untranslated'] ); // A language home: translated.
				}
				$out[] = $item;
			}
			return $out;
		}

		/**
		 * The switcher markup ('' when fewer than two languages). The style comes first, once per request.
		 *
		 * @param array $args See args().
		 * @return string
		 */
		public static function render( array $args = array() ) {
			$args  = self::args( $args );
			$items = self::items();
			if ( count( $items ) < 2 ) {
				return '';
			}
			$current = null;
			$list    = array();
			foreach ( $items as $item ) {
				if ( ! empty( $item['current'] ) ) {
					$current = $item;
					if ( $args['hide_current'] ) {
						continue;
					}
				}
				$list[] = $item;
			}
			$word  = self::word();
			$label = esc_attr( $word );
			$lis   = '';
			foreach ( $list as $item ) {
				$lis .= '<li>' . self::link( $item, $args ) . '</li>';
			}
			if ( 'dropdown' === $args['layout'] ) {
				self::enqueue_ui();
				$class   = trim( 'uich-lang-switcher is-dropdown ' . $args['class'] );
				$summary = $current ? self::label( $current, $args, true ) : esc_html( $word );
				$html    = '<details class="' . esc_attr( $class ) . '"><summary><span class="uich-sr">' . esc_html( $word ) . ': </span>' . $summary . '</summary><ul aria-label="' . $label . '">' . $lis . '</ul></details>';
			} else {
				$class = trim( 'uich-lang-switcher ' . $args['class'] );
				$html  = '<nav class="' . esc_attr( $class ) . '" aria-label="' . $label . '"><ul>' . $lis . '</ul></nav>';
			}
			/**
			 * Filters the language switcher markup (shortcode, block).
			 *
			 * @param string $html  Markup (without the style).
			 * @param array  $items Items { code, name, english, url, current, flag, emoji, locale }.
			 * @param array  $args  Options { flags, names, layout, hide_current, class }.
			 */
			$html = (string) apply_filters( 'uichemy/l10n/switcher_html', $html, $items, $args );
			return '' === $html ? '' : self::style() . $html;
		}

		/**
		 * One language link. `hreflang` and `lang` on every link (they keep it out of the link overlay).
		 * A link to this page in a language it is not translated into yet (`untranslated`: the
		 * original text at /fr/about/, not indexed) gets rel="nofollow"; translated pages and
		 * language homes stay followed.
		 *
		 * @param array $item Item.
		 * @param array $args Options.
		 * @return string
		 */
		public static function link( array $item, array $args ) {
			$tag = self::tag( $item );
			$out = '<a href="' . esc_url( (string) $item['url'] ) . '" hreflang="' . esc_attr( $tag ) . '" lang="' . esc_attr( $tag ) . '"' . ( ! empty( $item['current'] ) ? ' aria-current="page"' : '' ) . ( self::nofollow( $item ) ? ' rel="nofollow"' : '' );
			if ( 'code' === $args['names'] ) {
				$out .= ' aria-label="' . esc_attr( (string) $item['name'] . ' (' . strtoupper( (string) $item['code'] ) . ')' ) . '"';
			}
			return $out . '>' . self::label( $item, $args, false ) . '</a>';
		}

		/**
		 * What a link says: optional flag, then the name in the chosen style (escaped HTML).
		 *
		 * @param array $item    Item.
		 * @param array $args    Options.
		 * @param bool  $own_lang Mark the name with its own `lang` (summary of the dropdown).
		 * @return string
		 */
		public static function label( array $item, array $args, $own_lang = false ) {
			$flag = $args['flags'] ? self::flag( isset( $item['locale'] ) ? (string) $item['locale'] : '' ) : '';
			$name = self::name( $item, $args['names'] );
			$text = esc_html( $name );
			if ( $own_lang && 'english' !== $args['names'] ) {
				$text = '<span lang="' . esc_attr( self::tag( $item ) ) . '">' . $text . '</span>';
			}
			return ( '' !== $flag ? '<span class="uich-flag" aria-hidden="true">' . $flag . '</span>' : '' ) . $text;
		}

		/**
		 * A language's name in a style: native (its own name), english (falls back to native), code (upper case).
		 *
		 * @param array  $item  Item { code, name, english? }.
		 * @param string $style native|english|code.
		 * @return string
		 */
		public static function name( array $item, $style ) {
			if ( 'code' === $style ) {
				return strtoupper( (string) $item['code'] );
			}
			if ( 'english' === $style && ! empty( $item['english'] ) ) {
				return (string) $item['english'];
			}
			return (string) $item['name'];
		}

		/**
		 * The BCP 47 tag of an item.
		 *
		 * @param array $item Item.
		 * @return string
		 */
		public static function tag( array $item ) {
			return isset( $item['locale'] ) && '' !== (string) $item['locale'] ? Uich_L10n_Locale::bcp47( (string) $item['locale'] ) : (string) $item['code'];
		}

		/**
		 * "Language" in the language of the page being rendered: this plugin's translation,
		 * else WordPress's own (wp-login.php's language switcher), else WORDS, else English. The
		 * loaded translations are used only when they are in the page's language.
		 *
		 * @return string
		 */
		public static function word() {
			$entry = Uich_L10n_Languages::language( Uich_L10n_Context::current(), false );
			$parts = explode( '_', $entry && ! empty( $entry['locale'] ) ? (string) $entry['locale'] : (string) Uich_L10n_Languages::site_locale() );
			$page  = strtolower( $parts[0] );
			$here  = explode( '_', (string) determine_locale() );
			if ( strtolower( $here[0] ) === $page ) {
				$own = __( 'Language', 'uichemy' );
				if ( 'Language' !== $own ) {
					return $own;
				}
				$core = translate( 'Language' ); // phpcs:ignore WordPress.WP.I18n -- WordPress's own string (default text domain).
				if ( 'Language' !== $core ) {
					return $core;
				}
			}
			return isset( self::WORDS[ $page ] ) ? self::WORDS[ $page ] : 'Language';
		}

		/**
		 * The emoji flag of a locale's region: fr_FR => 🇫🇷, pt_BR => 🇧🇷; a locale without a region
		 * takes REGIONS (ar => 🇸🇦), else ''. Numeric regions (es_419) and variants (de_DE_formal
		 * keeps DE) are handled. Filter `uichemy/l10n/switcher_region` changes the country.
		 *
		 * @param string $locale WordPress locale.
		 * @return string
		 */
		public static function flag( $locale ) {
			$region = Uich_L10n_Languages::region( $locale );
			if ( '' === $region ) {
				return '';
			}
			return html_entity_decode( '&#' . ( 127397 + ord( $region[0] ) ) . ';&#' . ( 127397 + ord( $region[1] ) ) . ';', ENT_QUOTES, 'UTF-8' );
		}

		/**
		 * The inline style tag, the first time in a request only.
		 *
		 * @return string
		 */
		public static function style() {
			if ( self::$styled ) {
				return '';
			}
			self::$styled = true;
			// Inside a Theme Builder template (a switcher in the page content a template
			// prints) the markup becomes part of a Composer section, whose renderer scopes
			// every <style> in it to that section: the one style tag then missed every
			// other switcher on the page. It prints once in the footer instead.
			if ( class_exists( 'UiChemy_I18n_Strings' ) && UiChemy_I18n_Strings::current_template() > 0 && ! did_action( 'wp_footer' ) ) {
				add_action( 'wp_footer', array( __CLASS__, 'print_style' ), 1 );
				return '';
			}
			return self::style_tag();
		}

		/**
		 * `wp_footer`: the style tag a switcher inside a template deferred (style()).
		 *
		 * @return void
		 */
		public static function print_style() {
			echo self::style_tag(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A constant stylesheet.
		}

		/**
		 * The whole style tag (its size is the budget: ≤ 1 KB).
		 *
		 * @return string
		 */
		public static function style_tag() {
			return '<style id="uich-l10n-switcher">' . self::STYLE . '</style>';
		}

		/**
		 * The dropdown's keyboard script (footer, deferred), on front-end page views only.
		 *
		 * @return void
		 */
		public static function enqueue_ui() {
			if ( is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || did_action( 'wp_print_footer_scripts' ) ) {
				return;
			}
			list( $url, $ver ) = Uich_L10n_Core::asset( 'switcher-ui.js' );
			wp_enqueue_script(
				self::UI_HANDLE,
				$url,
				array(),
				$ver,
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
		}

		/**
		 * `[uichemy_language_switcher]`.
		 *
		 * @param array|string $atts Attributes.
		 * @return string
		 */
		public static function shortcode( $atts = array() ) {
			$atts = shortcode_atts(
				array(
					'flags'        => '',
					'names'        => '',
					'layout'       => '',
					'hide_current' => '',
					'class'        => '',
				),
				is_array( $atts ) ? $atts : array(),
				Uich_L10n_Head::SHORTCODE
			);
			return self::render( $atts );
		}

		/**
		 * `init`: the dynamic block (server-rendered; its editor script uses WordPress globals, no build).
		 *
		 * @return void
		 */
		public static function register_block() {
			if ( ! function_exists( 'register_block_type' ) || WP_Block_Type_Registry::get_instance()->is_registered( self::BLOCK ) ) {
				return;
			}
			$dir = dirname( __DIR__, 3 ) . '/assets/l10n/blocks/language-switcher';
			if ( ! is_readable( $dir . '/block.json' ) ) {
				return;
			}
			register_block_type(
				$dir,
				array(
					'render_callback' => array( __CLASS__, 'render_block' ),
				)
			);
		}

		/**
		 * The block's render callback.
		 *
		 * @param array $attributes Block attributes { flags, names, layout, hideCurrent, className }.
		 * @return string
		 */
		public static function render_block( $attributes = array() ) {
			$attributes = is_array( $attributes ) ? $attributes : array();
			$bool       = function ( $key ) use ( $attributes ) {
				if ( ! isset( $attributes[ $key ] ) || '' === $attributes[ $key ] ) {
					return '';
				}
				return 'yes' === $attributes[ $key ] || true === $attributes[ $key ];
			};
			return self::render(
				array(
					'flags'        => $bool( 'flags' ),
					'names'        => isset( $attributes['names'] ) ? (string) $attributes['names'] : '',
					'layout'       => isset( $attributes['layout'] ) ? (string) $attributes['layout'] : '',
					'hide_current' => $bool( 'hideCurrent' ),
					'class'        => isset( $attributes['className'] ) ? (string) $attributes['className'] : '',
				)
			);
		}

		/**
		 * `wp_nav_menu_objects`: the placeholder item becomes the current language (parent) with the
		 * other languages as its children. Fewer than two languages: the placeholder is dropped.
		 *
		 * @param array    $items Sorted menu items.
		 * @param stdClass $args  wp_nav_menu() args.
		 * @return array
		 */
		public static function menu_objects( $items, $args = null ) {
			if ( ! is_array( $items ) || ! $items || is_admin() ) {
				return $items;
			}
			$found = false;
			foreach ( $items as $item ) {
				if ( self::is_placeholder( $item ) ) {
					$found = true;
					break;
				}
			}
			if ( ! $found ) {
				return $items;
			}
			$langs = self::items();
			$opts  = self::args( array() );
			$out   = array();
			$n     = 0;
			foreach ( $items as $key => $item ) {
				if ( ! self::is_placeholder( $item ) ) {
					$out[] = $item;
					continue;
				}
				if ( count( $langs ) < 2 ) {
					continue;
				}
				self::$in_menu = true;

				$current = $langs[0];
				foreach ( $langs as $lang ) {
					if ( ! empty( $lang['current'] ) ) {
						$current = $lang;
						break;
					}
				}
				$parent                 = clone $item;
				$parent->title          = self::label( $current, $opts, false );
				$parent->url            = (string) $current['url'];
				$parent->classes        = array_merge( array_filter( (array) $item->classes ), array( 'uich-lang-switcher-item', 'menu-item-has-children' ) );
				$parent->uich_l10n_item = $current;
				$out[]                  = $parent;
				foreach ( $langs as $lang ) {
					if ( (string) $lang['code'] === (string) $current['code'] ) {
						continue;
					}
					++$n;
					$child                   = clone $item;
					$child->ID               = self::MENU_ID_BASE + ( (int) $item->ID % 1000000 ) * 100 + $n;
					$child->db_id            = $child->ID;
					$child->menu_item_parent = (string) $item->db_id;
					$child->post_parent      = 0;
					$child->title            = self::label( $lang, $opts, false );
					$child->url              = (string) $lang['url'];
					$child->attr_title       = '';
					$child->current          = false;
					$child->classes          = array( 'menu-item', 'menu-item-type-custom', 'uich-lang-switcher-item' );
					$child->uich_l10n_item   = $lang;
					$out[]                   = $child;
				}
			}
			// Keep core's 1-based keys (Walker_Nav_Menu does not need them, other filters may).
			$keyed = array();
			$i     = 1;
			foreach ( $out as $item ) {
				$keyed[ $i++ ] = $item;
			}
			return $keyed;
		}

		/**
		 * `wp_get_nav_menu_items` on the front end, for menus printed without
		 * wp_nav_menu() (a Composer `<uichemy-nav-menu>`, a Theme Builder
		 * header): the placeholder is expanded there as menu_objects() does, or
		 * dropped when there is nothing to switch to (plain permalinks, one
		 * language), so no dead `#uich-l10n-switcher` link is printed.
		 * wp_nav_menu() asks with `update_post_term_cache` false and keys its
		 * items by menu order, so it is left to menu_objects().
		 *
		 * @param array  $items Menu items.
		 * @param object $menu  Menu term.
		 * @param array  $args  Query args.
		 * @return array
		 */
		public static function menu_items( $items, $menu = null, $args = array() ) {
			if ( ! is_array( $items ) || ! $items || is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || wp_doing_ajax() ) {
				return $items;
			}
			if ( is_array( $args ) && array_key_exists( 'update_post_term_cache', $args ) && false === $args['update_post_term_cache'] ) {
				return $items; // wp_nav_menu(): menu_objects() expands it.
			}
			$expanded = self::menu_objects( $items );
			return is_array( $expanded ) ? array_values( $expanded ) : $items;
		}

		/**
		 * `nav_menu_link_attributes`: hreflang, lang and aria-current on the expanded switcher links.
		 *
		 * @param array  $atts Link attributes.
		 * @param object $item Menu item.
		 * @return array
		 */
		public static function menu_link_attributes( $atts, $item = null ) {
			if ( ! is_array( $atts ) || ! is_object( $item ) || empty( $item->uich_l10n_item ) || ! is_array( $item->uich_l10n_item ) ) {
				return $atts;
			}
			$lang             = $item->uich_l10n_item;
			$tag              = self::tag( $lang );
			$atts['hreflang'] = $tag;
			$atts['lang']     = $tag;
			if ( ! empty( $lang['current'] ) ) {
				$atts['aria-current'] = 'page';
			} else {
				unset( $atts['aria-current'] );
			}
			if ( self::nofollow( $lang ) ) {
				$rel         = isset( $atts['rel'] ) ? preg_split( '/\s+/', trim( (string) $atts['rel'] ) ) : array();
				$rel[]       = 'nofollow';
				$atts['rel'] = implode( ' ', array_unique( array_filter( $rel ) ) );
			}
			return $atts;
		}

		/**
		 * Whether a switcher link gets rel="nofollow": it opens this page in a language it is
		 * not translated into yet (item `untranslated`, Uich_L10n_Front_Provider::switcher_items()).
		 *
		 * @param array $item Item.
		 * @return bool
		 */
		public static function nofollow( array $item ) {
			return ! empty( $item['untranslated'] );
		}

		/**
		 * `render_block_core/navigation-link`: a Navigation block link to `#uich-l10n-switcher` (block
		 * themes) becomes the switcher as a dropdown, as the classic-menu item does.
		 *
		 * @param string $block_content Rendered link.
		 * @param array  $block         Parsed block.
		 * @return string
		 */
		public static function navigation_link( $block_content, $block ) {
			$url = isset( $block['attrs']['url'] ) ? trim( (string) $block['attrs']['url'] ) : '';
			if ( self::MENU_URL !== $url ) {
				return $block_content;
			}
			$html = self::render(
				array(
					'layout' => 'dropdown',
					'class'  => isset( $block['attrs']['className'] ) ? (string) $block['attrs']['className'] : '',
				)
			);
			if ( '' === $html ) {
				return '';
			}
			self::$in_menu = true;
			return '<li class="wp-block-navigation-item uich-lang-switcher-item">' . $html . '</li>';
		}

		/**
		 * `block_core_navigation_listable_blocks`: the switcher block inside a Navigation block gets its `<li>`.
		 *
		 * @param array $blocks Block names.
		 * @return array
		 */
		public static function navigation_listable( $blocks ) {
			$blocks   = (array) $blocks;
			$blocks[] = self::BLOCK;
			return $blocks;
		}

		/**
		 * `block_type_metadata`: the Navigation block accepts the switcher block (the editor gets the
		 * same rule from the block's script).
		 *
		 * @param array $metadata Block metadata.
		 * @return array
		 */
		public static function navigation_allowed( $metadata ) {
			if ( is_array( $metadata ) && isset( $metadata['name'], $metadata['allowedBlocks'] ) && 'core/navigation' === $metadata['name'] && is_array( $metadata['allowedBlocks'] ) && ! in_array( self::BLOCK, $metadata['allowedBlocks'], true ) ) {
				$metadata['allowedBlocks'][] = self::BLOCK;
			}
			return $metadata;
		}

		/**
		 * Whether a menu item is the switcher placeholder (a custom link to `#uich-l10n-switcher`).
		 *
		 * @param mixed $item Menu item.
		 * @return bool
		 */
		public static function is_placeholder( $item ) {
			return is_object( $item ) && isset( $item->url ) && self::MENU_URL === trim( (string) $item->url ) && empty( $item->uich_l10n_item );
		}

		/**
		 * `admin_head-nav-menus.php`: the "Language switcher" box on Appearance > Menus.
		 *
		 * @return void
		 */
		public static function menu_box() {
			if ( ! current_user_can( 'edit_theme_options' ) ) {
				return;
			}
			add_meta_box( 'uich-l10n-switcher-box', __( 'Language switcher', 'uichemy' ), array( __CLASS__, 'menu_box_html' ), 'nav-menus', 'side', 'low' );
		}

		/**
		 * The box: one checkable custom link, added with core's own "Add to Menu" (nav-menu.js).
		 *
		 * @return void
		 */
		public static function menu_box_html() {
			$title = __( 'Language switcher', 'uichemy' );
			?>
			<div id="uich-l10n-switcher-menu" class="posttypediv">
				<p><?php esc_html_e( 'Adds a language switcher to the menu: the current language, with the other languages below it to pick from.', 'uichemy' ); ?></p>
				<div class="tabs-panel tabs-panel-active">
					<ul class="categorychecklist form-no-clear">
						<li>
							<label class="menu-item-title">
								<input type="checkbox" class="menu-item-checkbox" name="menu-item[-1][menu-item-object-id]" value="-1" /> <?php echo esc_html( $title ); ?>
							</label>
							<input type="hidden" class="menu-item-type" name="menu-item[-1][menu-item-type]" value="custom" />
							<input type="hidden" class="menu-item-title" name="menu-item[-1][menu-item-title]" value="<?php echo esc_attr( $title ); ?>" />
							<input type="hidden" class="menu-item-url" name="menu-item[-1][menu-item-url]" value="<?php echo esc_attr( self::MENU_URL ); ?>" />
							<input type="hidden" class="menu-item-classes" name="menu-item[-1][menu-item-classes]" value="uich-lang-switcher-item" />
						</li>
					</ul>
				</div>
				<p class="button-controls wp-clearfix">
					<span class="add-to-menu">
						<input type="submit" class="button submit-add-to-menu right" value="<?php esc_attr_e( 'Add to Menu', 'uichemy' ); ?>" name="add-uich-l10n-switcher-menu-item" id="submit-uich-l10n-switcher-menu" />
						<span class="spinner"></span>
					</span>
				</p>
			</div>
			<?php
		}

		/**
		 * Test seam.
		 *
		 * @return void
		 */
		public static function reset() {
			self::$styled   = false;
			self::$in_menu  = false;
			self::$nav_seen = false;
		}

		/**
		 * A shortcode/block flag value as a boolean.
		 *
		 * @param mixed $value Value.
		 * @return bool
		 */
		private static function truthy( $value ) {
			if ( is_bool( $value ) ) {
				return $value;
			}
			return in_array( strtolower( trim( (string) $value ) ), array( '1', 'yes', 'true', 'on' ), true );
		}
	}
}
