<?php
/**
 * UiChemy Multilingual: hreflang links and the language switcher.
 *
 * Hreflang: one `<link rel="alternate">` per language that has a version of
 * the page (singular pages, the home page and term archives), plus
 * `x-default` = the default language. Printed only when at least two
 * languages have a version. Singular pages read their versions from the links
 * mirror (0 queries) and load the other versions' posts in one query.
 *
 * Excluded pages list no alternates (Uich_L10n_Front_Provider::alternates).
 *
 * Switcher: `[uichemy_language_switcher]` renders through Uich_L10n_Switcher
 * (shared with the block and the menu item), and Twig `languages()` through
 * UiChemy_I18n::switcher_items(). The only asset of the module is the inline
 * style (< 1 KB), printed once, only on a page that renders a switcher.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Head' ) ) {

	/**
	 * Head links and switcher markup.
	 */
	class Uich_L10n_Head {

		/**
		 * Shortcode tag.
		 */
		const SHORTCODE = 'uichemy_language_switcher';

		/**
		 * The switcher's inline style (Uich_L10n_Switcher owns it).
		 */
		const STYLE = Uich_L10n_Switcher::STYLE;

		/**
		 * Hook in.
		 *
		 * @return void
		 */
		public static function init() {
			// Third-party bridges: SEO plugins and page caches.
			require_once dirname( __DIR__ ) . '/compat/class-uich-l10n-compat-seo.php';
			require_once dirname( __DIR__ ) . '/compat/class-uich-l10n-compat-cache.php';
			require_once dirname( __DIR__ ) . '/compat/class-uich-l10n-compat-page-cache.php';
			Uich_L10n_Compat_Seo::init();
			Uich_L10n_Compat_Cache::init();
			Uich_L10n_Compat_Page_Cache::init(); // UiChemy's own page cache (Performance > Cache).
			add_shortcode( self::SHORTCODE, array( 'Uich_L10n_Switcher', 'shortcode' ) );
			if ( Uich_L10n_Router::is_front() ) {
				add_action( 'wp_head', array( __CLASS__, 'hreflang' ), 2 );
				add_action( 'send_headers', array( __CLASS__, 'content_language' ) );
				add_filter( 'uichemy_seo_og_locale_alternates', array( __CLASS__, 'og_alternates' ) );
				add_action( 'wp_head', array( __CLASS__, 'og_alternates_head' ), 99 );
				// REST API discovery at its one address: /fr/wp-json/ answers
				// (the Store API and oEmbed run in the language) but pages do not advertise it.
				// Default-language pages keep core's own callbacks in their places (the
				// head stays byte-identical to the module being off).
				if ( ! Uich_L10n_Context::is_default() && false !== has_action( 'wp_head', 'rest_output_link_wp_head' ) ) {
					remove_action( 'wp_head', 'rest_output_link_wp_head', 10 );
					add_action( 'wp_head', array( __CLASS__, 'rest_link_head' ), 10 );
				}
				if ( ! Uich_L10n_Context::is_default() && false !== has_action( 'template_redirect', 'rest_output_link_header' ) ) {
					remove_action( 'template_redirect', 'rest_output_link_header', 11 );
					add_action( 'template_redirect', array( __CLASS__, 'rest_link_header' ), 11 );
				}
			}
		}

		/**
		 * `send_headers`: `Content-Language` names the language of the page (AEO/GEO: a signal
		 * for engines and AI fetchers that do not read hreflang), every language, front-end
		 * page views only (REST answers before this action). The full tag ("fr-FR").
		 *
		 * @return void
		 */
		public static function content_language() {
			if ( headers_sent() || is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
				return;
			}
			$lang = Uich_L10n_Languages::language( Uich_L10n_Context::current() );
			if ( $lang && ! empty( $lang['locale'] ) ) {
				header( 'Content-Language: ' . Uich_L10n_Locale::bcp47( (string) $lang['locale'] ) );
			}
		}

		/**
		 * The Open Graph form of a WordPress locale (language_TERRITORY: af => af_ZA, gu => gu_IN),
		 * as the UiChemy SEO module prints it. Its resolver is loaded when the SEO module is off
		 * (Yoast or Rank Math print Open Graph then); '' when it cannot be.
		 *
		 * @param string $locale WordPress locale.
		 * @return string
		 */
		public static function og_locale( $locale ) {
			if ( ! class_exists( 'Uich_SEO_Resolver' ) ) {
				$file = dirname( __DIR__, 2 ) . '/seo/class-uich-seo-resolver.php';
				if ( ! is_readable( $file ) ) {
					return '';
				}
				require_once $file;
			}
			return method_exists( 'Uich_SEO_Resolver', 'og_locale' ) ? (string) Uich_SEO_Resolver::og_locale( (string) $locale ) : '';
		}

		/**
		 * The Open Graph locales of the page's other versions (`og:locale:alternate`): the
		 * languages hreflang would list, except the page's own.
		 *
		 * @return string[]
		 */
		public static function og_locales() {
			$out  = array();
			$here = Uich_L10n_Context::current();
			foreach ( array_keys( self::alternates_list() ) as $code ) {
				$lang = Uich_L10n_Languages::language( (string) $code );
				if ( $lang && (string) $code !== $here ) {
					$out[] = self::og_locale( (string) $lang['locale'] );
				}
			}
			return array_values( array_unique( array_filter( $out, 'strlen' ) ) );
		}

		/**
		 * `uichemy_seo_og_locale_alternates`: the UiChemy SEO module prints them after og:locale.
		 *
		 * @param mixed $alts Locales so far.
		 * @return array
		 */
		public static function og_alternates( $alts ) {
			return array_merge( is_array( $alts ) ? $alts : array(), self::og_locales() );
		}

		/**
		 * `wp_head` (99): with Yoast SEO or Rank Math printing Open Graph instead of the UiChemy
		 * SEO module (which already asked og_alternates()), the alternates are printed here.
		 *
		 * @return void
		 */
		public static function og_alternates_head() {
			if ( ( function_exists( 'did_filter' ) && did_filter( 'uichemy_seo_og_locale_alternates' ) ) || ! ( defined( 'WPSEO_VERSION' ) || class_exists( '\\RankMath\\Helper' ) || defined( 'AIOSEO_VERSION' ) || defined( 'SEOPRESS_VERSION' ) ) ) {
				return;
			}
			foreach ( self::og_locales() as $locale ) {
				echo '<meta property="og:locale:alternate" content="' . esc_attr( $locale ) . '" />' . "\n";
			}
		}

		/**
		 * `wp_head`: core's REST API discovery links, built in the default language.
		 *
		 * @return void
		 */
		public static function rest_link_head() {
			self::in_default( 'rest_output_link_wp_head' );
		}

		/**
		 * `template_redirect`: core's REST API `Link` headers, built in the default language.
		 *
		 * @return void
		 */
		public static function rest_link_header() {
			self::in_default( 'rest_output_link_header' );
		}

		/**
		 * Run a core output function with the default language's addresses.
		 *
		 * @param callable $fn Function.
		 * @return void
		 */
		private static function in_default( $fn ) {
			if ( ! function_exists( $fn ) ) {
				return;
			}
			if ( Uich_L10n_Context::is_default() ) {
				call_user_func( $fn );
				return;
			}
			// The links only (home_url / rest_url in the default language): pushing the request
			// context switched the locale there and back, twice per page (2.4 ms on a fr page).
			Uich_L10n_Links_Filter::in_lang(
				Uich_L10n_Languages::default_code(),
				static function () use ( $fn ) {
					call_user_func( $fn );
				}
			);
		}

		/**
		 * The hreflang link tags for the current page ('' when fewer than two
		 * languages have a version).
		 *
		 * @return string
		 */
		public static function hreflang_tags() {
			if ( ! self::listable() ) {
				return '';
			}
			// A page that asks not to be indexed has no alternates to announce. With "Discourage
			// search engines" on (blog_public 0) every page is noindex, so none prints hreflang;
			// the switchers, the soft switch and browser language do not depend on it (they read
			// alternates_list()). Checked first: a noindex page builds no alternates for it.
			$robots = function_exists( 'wp_robots' ) ? (array) apply_filters( 'wp_robots', array() ) : array();
			if ( ! empty( $robots['noindex'] ) || ( class_exists( 'Uich_L10n_Compat_Seo' ) && Uich_L10n_Compat_Seo::plugin_noindex() ) || self::header_noindex() ) {
				return ''; // Core's robots, an SEO plugin's own (Rank Math, AIOSEO, SEOPress print theirs first), or an X-Robots-Tag header.
			}
			$alts = self::alternates_list();
			if ( ! $alts ) {
				return '';
			}
			$out = '';
			foreach ( $alts as $code => $url ) {
				$tag = Uich_L10n_Locale::hreflang( (string) $code );
				if ( '' !== $tag ) {
					$out .= '<link rel="alternate" hreflang="' . esc_attr( $tag ) . '" href="' . esc_url( $url ) . '" />' . "\n";
				}
			}
			$default = Uich_L10n_Languages::default_code();
			if ( isset( $alts[ $default ] ) ) {
				$out .= '<link rel="alternate" hreflang="x-default" href="' . esc_url( $alts[ $default ] ) . '" />' . "\n";
			}
			return $out;
		}

		/**
		 * Whether a `noindex` X-Robots-Tag header is queued for this response (WooCommerce sends one on
		 * its account endpoints such as lost-password; with SEOPress its robots tag says index while
		 * the header says noindex). A noindex page has no alternates to announce.
		 *
		 * @return bool
		 */
		public static function header_noindex() {
			$lines = function_exists( 'headers_list' ) ? (array) headers_list() : array();
			/**
			 * Filters the response headers read for a noindex X-Robots-Tag (test seam; CLI has none).
			 *
			 * @param string[] $lines Header lines ("Name: value").
			 */
			$lines = (array) apply_filters( 'uichemy/l10n/response_headers', $lines );
			foreach ( $lines as $line ) {
				if ( is_string( $line ) && preg_match( '/^x-robots-tag\s*:(.*)$/i', $line, $m ) && preg_match( '/(^|[^a-z])(noindex|none)([^a-z]|$)/i', $m[1] ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * The page's versions, language code => URL (home_url()'s scheme), when at least two
		 * languages have one; [] otherwise (plain permalinks, a page type without alternates).
		 * What hreflang prints on an indexable page, and what the switch scripts read on any page.
		 *
		 * @return array<string,string>
		 */
		public static function alternates_list() {
			if ( ! self::listable() ) {
				return array();
			}
			$alts = array_filter( Uich_L10n_Front_Provider::alternates(), 'strlen' );
			if ( count( $alts ) < 2 ) {
				return array();
			}
			// One scheme on every page: home_url()'s, as the canonical link's. Some
			// alternates are built from the stored home address (language homes), others
			// from permalinks, which follow is_ssl().
			$scheme = (string) wp_parse_url( home_url( '/' ), PHP_URL_SCHEME );
			foreach ( $alts as $code => $url ) {
				$alts[ $code ] = '' !== $scheme ? set_url_scheme( (string) $url, $scheme ) : (string) $url;
			}
			return $alts;
		}

		/**
		 * Whether the page is of a kind that has versions in other languages (and the site has
		 * language addresses).
		 *
		 * @return bool
		 */
		private static function listable() {
			if ( ! Uich_L10n_Links_Filter::addresses() ) {
				return false; // Plain permalinks: no language addresses.
			}
			if ( is_front_page() || is_home() ) {
				return true;
			}
			if ( is_singular() ) {
				return self::translated_object( get_queried_object() );
			}
			if ( is_category() || is_tag() || is_tax() ) {
				return self::translated_object( get_queried_object() );
			}
			if ( is_author() || is_date() ) {
				return self::translated_listing(); // Hreflang whenever indexable; noindex is checked by the caller.
			}
			return self::translated_archive();
		}

		/**
		 * Whether a post or term has versions in other languages: a post of a public type
		 * translated by the module (Settings > post types, or an overlay type such as products),
		 * or a term of a translated taxonomy. A post type left out of the settings, or one that
		 * is not public (templates opened at their preview address), has none: no
		 * hreflang, no language sitemap, and its language address goes to the default one
		 * (Uich_L10n_Router::untranslated_redirect()).
		 *
		 * @param mixed $object Queried object.
		 * @return bool
		 */
		public static function translated_object( $object ) {
			if ( $object instanceof WP_Post ) {
				$type = get_post_type_object( $object->post_type );
				return $type && ! empty( $type->public ) && '' !== Uich_L10n_Languages::mode_for_post( $object );
			}
			if ( $object instanceof WP_Term ) {
				return self::translated_taxonomy( $object->taxonomy );
			}
			return false;
		}

		/**
		 * Whether a taxonomy's archives exist in other languages: it is translated
		 * (`uichemy/l10n/taxonomies`) and at least one post type it belongs to is translated. A
		 * taxonomy only used by an untranslated post type (`project_type` of `project`)
		 * lists English posts only, so it has no language archives either.
		 *
		 * @param string $taxonomy Taxonomy.
		 * @return bool
		 */
		public static function translated_taxonomy( $taxonomy ) {
			if ( ! in_array( (string) $taxonomy, Uich_L10n_Languages::taxonomies(), true ) ) {
				return false;
			}
			$tax = get_taxonomy( (string) $taxonomy );
			if ( ! $tax || empty( $tax->object_type ) ) {
				return true;
			}
			foreach ( (array) $tax->object_type as $type ) {
				if ( '' !== Uich_L10n_Languages::mode_for_post_type( (string) $type ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Whether an author or date archive exists in other languages: it lists
		 * posts, so it does when posts are translated. Whether it is indexable (UiChemy SEO's
		 * `noindex_author` / `noindex_date`, an SEO plugin's robots, "Discourage search engines")
		 * is decided by the robots checks in hreflang_tags(), under any plugin or setting.
		 *
		 * @return bool
		 */
		public static function translated_listing() {
			return '' !== Uich_L10n_Languages::mode_for_post_type( 'post' );
		}

		/**
		 * Whether the page is the archive of a translated post type (pages, or one object with an
		 * overlay: the Woo shop), which exists in every language.
		 *
		 * @return bool
		 */
		public static function translated_archive() {
			if ( ! is_post_type_archive() ) {
				return false;
			}
			foreach ( (array) get_query_var( 'post_type' ) as $type ) {
				if ( is_string( $type ) && '' !== $type && '' !== Uich_L10n_Languages::mode_for_post_type( $type ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * `wp_head`.
		 *
		 * @return void
		 */
		public static function hreflang() {
			echo self::hreflang_tags(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in hreflang_tags().
		}

		/**
		 * `[uichemy_language_switcher]` (kept for callers of this method).
		 *
		 * @param array|string $atts Attributes (flags, names, layout, hide_current, class).
		 * @return string
		 */
		public static function shortcode( $atts = array() ) {
			return Uich_L10n_Switcher::shortcode( $atts );
		}

		/**
		 * The inline style, the first time only.
		 *
		 * @return string
		 */
		public static function style() {
			return Uich_L10n_Switcher::style();
		}

		/**
		 * Test seam.
		 *
		 * @return void
		 */
		public static function reset() {
			Uich_L10n_Switcher::reset();
		}
	}
}
