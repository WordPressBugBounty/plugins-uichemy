<?php
/**
 * UiChemy Multilingual: one core sitemap provider per secondary language.
 *
 * Each provider lists, for its language, one sub-sitemap per:
 *   - translated public post type (pages, posts, CPTs, WooCommerce products):
 *     every published post live in the language, at its address there
 *     (translated slug) (/wp-sitemap-uichemyfr-page-1.xml);
 *   - translated public taxonomy: every non-empty term at its address in the
 *     language (/wp-sitemap-uichemyfr-tax-category-1.xml).
 * Addresses are built with the request language switched to the provider's
 * (Uich_L10n_Context::push()), so every lane's link filters apply. The default
 * sitemaps keep the default-language addresses. Core routes provider names matching [a-z]+ only, so the name
 * is "uichemy" plus the language code with "-" spelled "x" and digits as
 * letters (pt-br => uichemyptxbr). Core's renderer has no hreflang.
 *
 * `lastmod` of a URL is the later of the post's modified date and the last
 * change of its units in the language (a translation edit changes the page).
 * One page of a sub-sitemap reads its posts, their terms, meta and units in a
 * fixed number of queries, whatever the number of URLs.
 *
 * A language sitemap lists only post types and taxonomies the default sitemap
 * lists (core's posts and taxonomies providers: public, viewable, after
 * `wp_sitemaps_post_types` / `wp_sitemaps_taxonomies`), so a type a plugin
 * keeps out there (Elementor's templates) is not listed in a language either.
 *
 * A post type or taxonomy the SEO plugin (Yoast SEO, Rank Math) keeps out of
 * its sitemaps or marks noindex has no language sitemap, and a post it marks
 * noindex is not listed (Uich_L10n_Compat_Seo::sitemap_allows(),
 * ::sitemap_post_sql()). A term's lastmod is the later of its newest
 * published post and the last change of its units in the language.
 *
 * With an SEO plugin that owns the sitemap (Yoast SEO, Rank Math, or anything
 * that switches core's sitemaps off through `wp_sitemaps_enabled`), one
 * design: the language sitemaps stay these, at the same
 * addresses, served by this class (core's server answers 404 while its
 * sitemaps are off), and are listed in the plugin's sitemap index
 * (`wpseo_sitemap_index`, `rank_math/sitemap/index`) with their lastmod. The
 * plugin's own sitemaps keep the default language. Sitemaps have one address
 * only: a sitemap path under a language prefix (/fr/sitemap_index.xml,
 * /fr/page-sitemap.xml, /fr/wp-sitemap.xml) answers 301 to the same path
 * without it.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Sitemaps' ) ) {

	/**
	 * Registers the providers.
	 */
	class Uich_L10n_Sitemaps {

		/**
		 * Hook in.
		 *
		 * @return void
		 */
		public static function init() {
			if ( Uich_L10n_Router::is_front() ) {
				add_action( 'init', array( __CLASS__, 'register' ), 20 );
				add_action( 'parse_request', array( __CLASS__, 'parse_request' ), 1 );
				add_filter( 'wpseo_sitemap_index', array( __CLASS__, 'index_entries' ), 20 );
				add_filter( 'rank_math/sitemap/index', array( __CLASS__, 'index_entries' ), 20 );
				add_filter( 'aioseo_sitemap_indexes', array( __CLASS__, 'aioseo_indexes' ), 20 );
				add_filter( 'seopress_sitemaps_xml_index', array( __CLASS__, 'seopress_index' ), 20 );
			}
		}

		/**
		 * Whether language addresses exist (not with plain permalinks).
		 *
		 * @return bool
		 */
		public static function addresses() {
			return Uich_L10n_Links_Filter::addresses();
		}

		/**
		 * Whether core serves sitemaps (no SEO plugin switched them off).
		 *
		 * @return bool
		 */
		public static function core_on() {
			return function_exists( 'wp_sitemaps_get_server' ) && wp_sitemaps_get_server()->sitemaps_enabled();
		}

		/**
		 * The secondary language whose provider has this name ('' = none).
		 *
		 * @param string $name Provider name.
		 * @return string
		 */
		public static function lang_for( $name ) {
			foreach ( array_keys( Uich_L10n_Languages::secondary() ) as $code ) {
				if ( self::name_for( $code ) === (string) $name ) {
					return (string) $code;
				}
			}
			return '';
		}

		/**
		 * Whether a request path (relative to home) is a sitemap or its stylesheet.
		 *
		 * @param string $path Path.
		 * @return bool
		 */
		public static function is_sitemap_path( $path ) {
			return (bool) preg_match( '#^(?:sitemap(?:_index)?\.xml|[a-z0-9_-]+-sitemap[0-9]*\.xml|wp-sitemap[a-z0-9_-]*\.(?:xml|xsl)|[a-z0-9_-]*sitemap\.xsl)$#', ltrim( (string) $path, '/' ) );
		}

		/**
		 * `parse_request` (1): a sitemap path under a language prefix moves to the
		 * same path without it; with core's sitemaps off, a language sitemap is
		 * served here (before an SEO plugin's router reads the `sitemap` var).
		 *
		 * @param WP $wp Request.
		 * @return void
		 */
		public static function parse_request( $wp ) {
			$path = isset( $wp->request ) ? (string) $wp->request : '';
			if ( ! Uich_L10n_Context::is_default() && self::is_sitemap_path( $path ) ) {
				Uich_L10n_Context::push( Uich_L10n_Languages::default_code() );
				try {
					$to = home_url( '/' . ltrim( $path, '/' ) );
				} finally {
					Uich_L10n_Context::pop();
				}
				Uich_L10n_Router::no_store(); // Like every module 301.
				wp_safe_redirect( $to, 301 );
				exit;
			}
			$vars = isset( $wp->query_vars ) && is_array( $wp->query_vars ) ? $wp->query_vars : array();
			// An SEO plugin that drops core's sitemap rewrite rules (All in One SEO) leaves the
			// language sitemap addresses unmatched: read them from the path.
			if ( empty( $vars['sitemap'] ) && preg_match( '#^wp-sitemap-(uichemy[a-z]+)-([a-z0-9_-]+)-([0-9]+)\.xml$#', ltrim( $path, '/' ), $m ) ) {
				$vars['sitemap']         = $m[1];
				$vars['sitemap-subtype'] = $m[2];
				$vars['paged']           = (int) $m[3];
			}
			// "Discourage search engines" on: no language sitemap is served, like core's.
			if ( empty( $vars['sitemap'] ) || ! is_string( $vars['sitemap'] ) || ! Uich_L10n_Context::is_default() || self::core_on() || ! self::addresses() || ! get_option( 'blog_public' ) ) {
				return;
			}
			$xml = self::render( (string) $vars['sitemap'], isset( $vars['sitemap-subtype'] ) ? (string) $vars['sitemap-subtype'] : '', isset( $vars['paged'] ) ? (int) $vars['paged'] : 1 );
			if ( null === $xml ) {
				return;
			}
			if ( ! headers_sent() ) {
				status_header( 200 );
				header( 'Content-Type: application/xml; charset=UTF-8' );
				header( 'X-Robots-Tag: noindex, follow', true );
			}
			echo $xml; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built by WP_Sitemaps_Renderer (escaped there).
			exit;
		}

		/**
		 * One language sitemap page as XML, null when it is not one of ours or is empty.
		 *
		 * @param string $name    Provider name.
		 * @param string $subtype Sub-sitemap.
		 * @param int    $page    Page.
		 * @return string|null
		 */
		public static function render( $name, $subtype, $page ) {
			$lang = self::lang_for( $name );
			if ( '' === $lang || ! class_exists( 'Uich_L10n_Sitemap_Provider' ) || ! class_exists( 'WP_Sitemaps_Renderer' ) ) {
				return null;
			}
			$provider = new Uich_L10n_Sitemap_Provider( $lang );
			$urls     = $provider->get_url_list( max( 1, (int) $page ), sanitize_text_field( $subtype ) );
			if ( ! $urls ) {
				return null;
			}
			// Core's stylesheet address answers 404 while its sitemaps are off: print none.
			add_filter( 'wp_sitemaps_stylesheet_url', '__return_empty_string', 99 );
			try {
				$renderer = new WP_Sitemaps_Renderer();
				$xml      = $renderer->get_sitemap_xml( $urls );
			} finally {
				remove_filter( 'wp_sitemaps_stylesheet_url', '__return_empty_string', 99 );
			}
			return is_string( $xml ) && '' !== $xml ? $xml : null;
		}

		/**
		 * `wpseo_sitemap_index` / `rank_math/sitemap/index`: the language sitemaps
		 * as extra entries of the SEO plugin's index (with core's sitemaps on,
		 * core's index lists them and nothing is added).
		 *
		 * @param mixed         $xml     Entries so far.
		 * @param string[]|null $allowed Types the plugin's own index lists (null: every type).
		 * @return mixed
		 */
		public static function index_entries( $xml, $allowed = null ) {
			if ( ! is_string( $xml ) ) {
				return $xml;
			}
			$out = '';
			foreach ( self::entries( $allowed ) as $entry ) {
				$out .= "\t<sitemap>\n\t\t<loc>" . esc_url( $entry['loc'] ) . "</loc>\n"
					. ( '' !== $entry['lastmod'] ? "\t\t<lastmod>" . esc_html( $entry['lastmod'] ) . "</lastmod>\n" : '' )
					. "\t</sitemap>\n";
			}
			return $xml . $out;
		}

		/**
		 * `seopress_sitemaps_xml_index` (SEOPress; the whole index XML): the language sitemaps
		 * before its closing tag.
		 *
		 * @param mixed $xml Index XML.
		 * @return mixed
		 */
		public static function seopress_index( $xml ) {
			if ( ! is_string( $xml ) || false === strpos( $xml, '</sitemapindex>' ) ) {
				return $xml;
			}
			$add = self::index_entries( '', self::listed_types( $xml ) );
			return '' === $add ? $xml : str_replace( '</sitemapindex>', $add . '</sitemapindex>', $xml );
		}

		/**
		 * `aioseo_sitemap_indexes` (All in One SEO; entries { loc, lastmod, count }): the language
		 * sitemaps in its index. Its own sitemaps keep the default language.
		 *
		 * @param mixed $indexes Entries so far.
		 * @return mixed
		 */
		public static function aioseo_indexes( $indexes ) {
			if ( ! is_array( $indexes ) ) {
				return $indexes;
			}
			$locs = '';
			foreach ( $indexes as $index ) {
				$locs .= is_array( $index ) && isset( $index['loc'] ) ? ' ' . (string) $index['loc'] : '';
			}
			foreach ( self::entries( self::listed_types( $locs ) ) as $entry ) {
				$indexes[] = $entry;
			}
			return $indexes;
		}

		/**
		 * The post types and taxonomies an SEO plugin's own index lists ("page-sitemap1.xml",
		 * "post_tag-sitemap.xml"): a type it leaves out (SEOPress: tags noindex and out of its
		 * sitemaps) gets no language sitemap in its index either. Null when nothing is found.
		 *
		 * @param string $text Index XML or its addresses.
		 * @return string[]|null
		 */
		private static function listed_types( $text ) {
			if ( ! preg_match_all( '#/([a-z0-9_-]+?)-sitemap[0-9]*\.xml#i', (string) $text, $m ) ) {
				return null;
			}
			return array_values( array_unique( $m[1] ) );
		}

		/**
		 * The language sitemaps for an SEO plugin's index ({ loc, lastmod, count }[]), none while
		 * core serves its own index (it lists them), with plain permalinks or "Discourage search
		 * engines" on. Two to three queries per sub-sitemap.
		 *
		 * @param string[]|null $allowed Post types and taxonomies to list (null: every one).
		 * @return array[]
		 */
		public static function entries( $allowed = null ) {
			if ( self::core_on() || ! self::addresses() || ! get_option( 'blog_public' ) || ! class_exists( 'Uich_L10n_Sitemap_Provider' ) ) {
				return array();
			}
			$out = array();
			Uich_L10n_Context::push( Uich_L10n_Languages::default_code() );
			try {
				foreach ( array_keys( Uich_L10n_Languages::secondary() ) as $code ) {
					$provider = new Uich_L10n_Sitemap_Provider( $code );
					foreach ( array_keys( $provider->get_object_subtypes() ) as $subtype ) {
						if ( is_array( $allowed ) && ! in_array( 0 === strpos( $subtype, 'tax-' ) ? substr( $subtype, 4 ) : $subtype, $allowed, true ) ) {
							continue;
						}
						$sum   = $provider->summary( $subtype );
						$pages = (int) $sum[0];
						$count = isset( $sum[2] ) ? (int) $sum[2] : 0;
						$max   = wp_sitemaps_get_max_urls( 'post' );
						for ( $i = 1; $i <= $pages; $i++ ) {
							$out[] = array(
								'loc'     => home_url( '/wp-sitemap-' . self::name_for( $code ) . '-' . $subtype . '-' . $i . '.xml' ),
								'lastmod' => (string) $sum[1],
								'count'   => $i < $pages ? $max : max( 0, $count - ( $pages - 1 ) * $max ),
							);
						}
					}
				}
			} finally {
				Uich_L10n_Context::pop();
			}
			return $out;
		}

		/**
		 * The provider name of a language.
		 *
		 * @param string $code Language code.
		 * @return string
		 */
		public static function name_for( $code ) {
			return 'uichemy' . strtr( strtolower( (string) $code ), '-0123456789', 'xabcdefghij' );
		}

		/**
		 * `init` 20: register a provider per enabled secondary language.
		 *
		 * @return void
		 */
		public static function register() {
			if ( ! class_exists( 'Uich_L10n_Sitemap_Provider' ) || ! self::core_on() || ! self::addresses() ) {
				return;
			}
			foreach ( array_keys( Uich_L10n_Languages::secondary() ) as $code ) {
				wp_register_sitemap_provider( self::name_for( $code ), new Uich_L10n_Sitemap_Provider( $code ) );
			}
		}
	}
}

// The provider of one language, in its own file (one class per file).
require_once __DIR__ . '/class-uich-l10n-sitemap-provider.php';
