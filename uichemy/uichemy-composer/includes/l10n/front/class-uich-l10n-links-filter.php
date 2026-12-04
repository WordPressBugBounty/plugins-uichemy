<?php
/**
 * UiChemy Multilingual: language prefixes in every front-end URL.
 *
 * One rule set, applied through core's link filters:
 *   - home_url(): on a secondary-language request every URL under home gets
 *     `/{slug}` after the home path, except files (wp-admin, wp-content,
 *     wp-includes, *.php, *.xml, *.txt, *.ico). That one filter also makes
 *     rest_url language-prefixed and lets WP::parse_request strip
 *     the prefix by itself (it trims home_url()'s path from the request).
 *   - post_link / page_link / post_type_link, for post types translated as
 *     pages (one post for every language): the post's address in the request
 *     language, with its translated slugs (Uich_L10n_Overlay_Router::link()).
 *   - term_link, search_link, get_pagenum_link, paginate_links,
 *   - redirect_canonical: never strips the prefix the visitor asked for.
 *   - addresses matching an exclusion rule (`exclude.paths`) are
 *     never prefixed, whatever builds them (url_for()).
 *
 * Zero queries on a default-language page view.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Links_Filter' ) ) {

	/**
	 * URL filters.
	 */
	class Uich_L10n_Links_Filter {

		/**
		 * Paths under home that are files, never pages: no language prefix.
		 */
		const EXCLUDED = '#^/(?:wp-(?:admin|content|includes)(?:[/?\#]|$)|[^/?\#]*\.(?:php|xml|xsl|txt|ico)(?:[?\#]|$))#i';

		/**
		 * Language forced by a caller (hreflang, switcher, sitemaps), null = Context.
		 *
		 * @var string|null
		 */
		private static $force = null;

		/**
		 * Hook in (every request: links are right in wp-admin too).
		 *
		 * @return void
		 */
		public static function init() {
			add_filter( 'home_url', array( __CLASS__, 'home_url' ), 10, 4 );
			add_filter( 'post_link', array( __CLASS__, 'post_link' ), 10, 2 );
			add_filter( 'page_link', array( __CLASS__, 'post_link' ), 10, 2 );
			add_filter( 'post_type_link', array( __CLASS__, 'post_link' ), 10, 2 );
			add_filter( 'search_link', array( __CLASS__, 'current' ), 10, 1 );
			add_filter( 'get_pagenum_link', array( __CLASS__, 'current' ), 10, 1 );
			add_filter( 'paginate_links', array( __CLASS__, 'current' ), 10, 1 );
			add_filter( 'term_link', array( __CLASS__, 'current' ), 5, 1 );
			add_filter( 'redirect_canonical', array( __CLASS__, 'redirect_canonical' ), 10, 2 );
			add_filter( 'mod_rewrite_rules', array( __CLASS__, 'fix_rewrite_base' ), 99 );
			add_filter( 'url_to_postid', array( __CLASS__, 'url_to_postid' ), 9 ); // Before the slug overlay (10).
		}

		/**
		 * `url_to_postid` (9): a language URL with a translated or former address base
		 * (§13.19) gets the source base back, so core matches its rewrite rules (the `.md`
		 * pages of the SEO module, oEmbed, anything resolving a language URL). The language
		 * prefix stays: core strips the prefixed home_url().
		 *
		 * @param string $url URL.
		 * @return string
		 */
		public static function url_to_postid( $url ) {
			$code = self::lang_of_url( (string) $url );
			if ( Uich_L10n_Languages::is_default( $code ) || ! class_exists( 'Uich_L10n_Bases' ) || ! class_exists( 'Uich_L10n_Router' ) ) {
				return $url;
			}
			$lang  = Uich_L10n_Languages::language( $code );
			$path  = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
			$query = (string) wp_parse_url( (string) $url, PHP_URL_QUERY );
			$cut   = Uich_L10n_Router::base_split( $path . ( '' !== $query ? '?' . $query : '' ), $lang ? (string) $lang['slug'] : '' );
			if ( null === $cut ) {
				return $url;
			}
			$mapped = Uich_L10n_Bases::to_source( $cut[1], $code )[0];
			if ( $mapped === $cut[1] ) {
				return $url;
			}
			$at = strpos( (string) $url, $path );
			return (string) substr( (string) $url, 0, (int) $at ) . $cut[0] . '/' . $mapped . ( '' !== $cut[2] ? '?' . $cut[2] : '' );
		}

		/**
		 * Whether the site has language addresses at all: they need a
		 * permalink structure. With plain permalinks (`?p=1`) no language address
		 * is built or advertised (url_for() leaves URLs unprefixed; no hreflang,
		 * switcher links or language sitemaps), and the admin says why.
		 *
		 * @return bool
		 */
		public static function addresses() {
			return '' !== (string) get_option( 'permalink_structure' );
		}

		/**
		 * While permalink_in( …, true ) runs: readable base => stored base, else false.
		 *
		 * @var array<string,string>|false
		 */
		private static $raw_bases = false;

		/**
		 * The language URLs are built for now.
		 *
		 * @return string
		 */
		public static function lang() {
			return null !== self::$force ? self::$force : Uich_L10n_Context::current();
		}

		/**
		 * Run a callback with URLs built for another language (no locale switch).
		 *
		 * @param string   $lang Language code.
		 * @param callable $fn   Callback.
		 * @return mixed The callback's result.
		 */
		public static function in_lang( $lang, $fn ) {
			$previous    = self::$force;
			self::$force = (string) $lang;
			try {
				return $fn();
			} finally {
				self::$force = $previous;
			}
		}

		/**
		 * A post's permalink in a language.
		 *
		 * With $raw_bases, a translated address base is readable (decoded) while the permalink
		 * filters run, then encoded again: a `post_type_link` filter that looks for an unfilled
		 * `%tag%` by the "%" in the URL (a shop's brand base) then skips its term lookup, as it
		 * does for the source base, instead of one term query per link of a page in a language
		 * with a non-Latin base. The URL returned is the same.
		 *
		 * @param int    $post_id   Post ID (the version that belongs to $lang).
		 * @param string $lang      Language code.
		 * @param bool   $raw_bases Readable bases while the filters run (link prescan).
		 * @return string
		 */
		public static function permalink_in( $post_id, $lang, $raw_bases = false ) {
			if ( ! $raw_bases || ! class_exists( 'Uich_L10n_Bases' ) || Uich_L10n_Languages::is_default( (string) $lang ) ) {
				return (string) self::in_lang(
					$lang,
					function () use ( $post_id ) {
						return get_permalink( $post_id );
					}
				);
			}
			$was             = self::$raw_bases;
			self::$raw_bases = array();
			try {
				$url = (string) self::in_lang(
					$lang,
					function () use ( $post_id ) {
						return get_permalink( $post_id );
					}
				);
				return self::encode_bases( $url, self::$raw_bases );
			} finally {
				self::$raw_bases = $was;
			}
		}

		/**
		 * For permalink_in( …, true ): the translated bases written while the filters ran, put back
		 * in their stored (percent-encoded) form, so the URL is byte for byte the usual one.
		 *
		 * @param string               $url  Permalink built with readable bases.
		 * @param array<string,string> $seen Readable base => stored base.
		 * @return string
		 */
		private static function encode_bases( $url, array $seen ) {
			foreach ( $seen as $readable => $stored ) {
				$at = strpos( $url, '/' . $readable );
				if ( false !== $at ) {
					$url = substr_replace( $url, '/' . $stored, $at, strlen( $readable ) + 1 );
				}
			}
			return $url;
		}

		/**
		 * A URL in a language: the language prefix of $lang replaces any prefix it
		 * had. URLs outside home, and file paths, come back unchanged.
		 *
		 * @param string $url  Absolute URL, or a root-relative path under home.
		 * @param string $lang Language code.
		 * @return string
		 */
		public static function url_for( $url, $lang ) {
			$url   = (string) $url;
			$parts = self::split( $url );
			if ( null === $parts ) {
				return $url;
			}
			list( $base, $rest ) = $parts;
			$stripped            = self::strip( $rest );
			// "/index.php/slug/" permalinks: the prefix goes after index.php (PATH_INFO).
			$index    = self::index_root( $stripped );
			$prefixed = $stripped !== $rest;
			$rest     = $stripped;
			$tail     = (string) substr( $rest, strlen( $index ) );
			if ( self::file_path( $rest, $index, $tail, $prefixed ) ) {
				return $base . $rest;
			}
			if ( $prefixed && class_exists( 'Uich_L10n_Bases' ) ) {
				$tail = self::bases( $tail, self::lang_of_url( $url ), false ); // A language's translated bases back to the source ones.
				$rest = $index . $tail;
			}
			$language = Uich_L10n_Languages::language( (string) $lang );
			if ( ! $language || ! empty( $language['default'] ) || ! self::addresses() ) {
				return $base . $rest;
			}
			if ( class_exists( 'Uich_L10n_Bases' ) ) {
				$tail = self::bases( $tail, (string) $lang, true ); // The language's translated bases.
			}
			if ( self::excluded( $tail ) ) {
				return $base . $rest; // An address that is never translated keeps no prefix.
			}
			if ( '' !== $tail && '/' !== $tail[0] ) {
				$tail = '/' . $tail; // "?s=x" or "#top" => "/?s=x".
			}
			if ( '' === $index && '' !== $rest && self::index_permalinks() ) {
				$index = '/index.php'; // "/fr/" has no rewrite rule to reach it; bare home_url() stays "/fr" for WP::parse_request().
			}
			return $base . $index . '/' . $language['slug'] . $tail;
		}

		/**
		 * A written link (content, menus) in a language: url_for(), except that a link to the bare
		 * home ("http://site") gets the language home with its trailing slash when permalinks end
		 * with one, so a click does not go through a redirect. home_url() keeps "/fr" (code appends
		 * paths to it).
		 *
		 * @param string $url  Absolute URL, or a root-relative path under home.
		 * @param string $lang Language code.
		 * @return string
		 */
		public static function link_for( $url, $lang ) {
			$out   = self::url_for( $url, $lang );
			$parts = self::split( (string) $url );
			if ( $out === (string) $url || null === $parts || '' !== $parts[1] || '/' === substr( $out, -1 ) || self::index_permalinks() ) {
				return $out;
			}
			return '/' === substr( (string) self::raw_option( 'permalink_structure' ), -1 ) ? $out . '/' : $out;
		}

		/**
		 * For url_for(): whether the unprefixed path is a file or other excluded address, which keeps
		 * its URL as written. "/index.php/fr" is the language home, not the file; an unprefixed
		 * "/index.php?p=1" stays a file.
		 *
		 * @param string $rest     Path after home, language prefix removed.
		 * @param string $index    "/index.php" root of PATH_INFO permalinks, or ''.
		 * @param string $tail     $rest after $index.
		 * @param bool   $prefixed Whether the URL had a language prefix.
		 * @return bool
		 */
		private static function file_path( $rest, $index, $tail, $prefixed ) {
			if ( '' !== $rest && ! ( $prefixed && '' !== $index ) && preg_match( self::EXCLUDED, $rest ) ) {
				return true;
			}
			return '' !== $index && '' !== $tail && (bool) preg_match( self::EXCLUDED, $tail );
		}

		/**
		 * The path part of a tail under home in another language's address bases
		 * (Uich_L10n_Bases): source => $lang's ($forward), or $lang's => source.
		 *
		 * @param string $tail    Tail after home (and index.php): "/project/x/?a=1", "?s=x" or ''.
		 * @param string $lang    Language code.
		 * @param bool   $forward To the language's bases (true) or back to the source ones.
		 * @return string
		 */
		private static function bases( $tail, $lang, $forward ) {
			$tail = (string) $tail;
			if ( '' === $tail || '/' !== $tail[0] || Uich_L10n_Languages::is_default( $lang ) ) {
				return $tail;
			}
			$cut  = strcspn( $tail, '?#' );
			$rel  = (string) substr( $tail, 1, $cut - 1 );
			$more = (string) substr( $tail, $cut );
			if ( '' === $rel ) {
				return $tail;
			}
			$mapped = $forward ? Uich_L10n_Bases::to_lang( $rel, $lang ) : Uich_L10n_Bases::from_lang( $rel, $lang );
			if ( $mapped === $rel ) {
				return $tail;
			}
			if ( $forward && is_array( self::$raw_bases ) ) {
				$mapped = self::readable_base( $rel, $mapped );
			}
			return '/' . $mapped . $more;
		}

		/**
		 * For bases(), in permalink_in( …, true ): the translated base part of a mapped path decoded,
		 * noted for encode_bases(). The rest of the path (the post's own slug) is left as it is.
		 *
		 * @param string $rel    Source path.
		 * @param string $mapped Path with the language's base.
		 * @return string
		 */
		private static function readable_base( $rel, $mapped ) {
			$common = 0;
			$max    = min( strlen( $rel ), strlen( $mapped ) );
			while ( $common < $max && substr( $rel, -1 - $common, 1 ) === substr( $mapped, -1 - $common, 1 ) ) {
				++$common;
			}
			$rest     = (string) substr( $rel, strlen( $rel ) - $common );
			$cut      = strpos( $rest, '/' );
			$rest     = false === $cut ? '' : (string) substr( $rest, $cut ); // Whole segments only.
			$stored   = (string) substr( $mapped, 0, strlen( $mapped ) - strlen( $rest ) );
			$readable = rawurldecode( $stored );
			if ( $readable === $stored || '' === $stored ) {
				return $mapped;
			}
			self::$raw_bases[ $readable ] = $stored;
			return $readable . $rest;
		}

		/**
		 * The language of a URL under home, from its prefix.
		 *
		 * @param string $url URL.
		 * @return string Language code; the default code when unprefixed or outside home.
		 */
		public static function lang_of_url( $url ) {
			$parts = self::split( (string) $url );
			if ( null !== $parts && preg_match( '#^/([^/?\#]+)#', (string) substr( $parts[1], strlen( self::index_root( $parts[1] ) ) ), $m ) ) {
				$lang = Uich_L10n_Languages::by_slug( $m[1] );
				if ( $lang ) {
					return $lang['code'];
				}
			}
			return Uich_L10n_Languages::default_code();
		}

		/**
		 * `home_url`.
		 *
		 * @param string   $url     URL.
		 * @param string   $path    Path.
		 * @param string   $scheme  Scheme.
		 * @param int|null $blog_id Site ID.
		 * @return string
		 */
		public static function home_url( $url, $path = '', $scheme = null, $blog_id = null ) {
			if ( null === self::$force && Uich_L10n_Context::is_default() ) {
				return $url;
			}
			if ( $blog_id && is_multisite() && get_current_blog_id() !== (int) $blog_id ) {
				return $url;
			}
			$lang = self::lang();
			if ( Uich_L10n_Languages::is_default( $lang ) ) {
				return $url;
			}
			if ( '' === (string) $path && self::building_rules() ) {
				return $url; // Rewrite rules and .htaccess are built from the site root, never "/fr/".
			}
			return self::url_for( $url, $lang );
		}

		/**
		 * Whether core is building rewrite rules right now.
		 *
		 * WP_Rewrite::rewrite_rules() (the `rewrite_rules` option), mod_rewrite_rules()
		 * (.htaccess `RewriteBase` and fallback rule) and iis7_url_rewrite_rules()
		 * (web.config) all read a bare home_url(). A flush during a language request
		 * (any plugin's flush_rewrite_rules(), `wp rewrite flush --url=…/fr/`) would
		 * otherwise write `RewriteBase /fr/`, and every page then answers 500.
		 * Core fires no hook before those reads, so the call context decides:
		 * any WP_Rewrite method on the stack. Only bare home_url() calls on a
		 * secondary-language request get here, so default-language pages pay nothing.
		 *
		 * @return bool
		 */
		private static function building_rules() {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Call context, no output.
			foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 24 ) as $frame ) {
				if ( isset( $frame['class'] ) && ( 'WP_Rewrite' === $frame['class'] || is_subclass_of( $frame['class'], 'WP_Rewrite' ) ) ) {
					return true;
				}
				if ( isset( $frame['function'] ) && ! isset( $frame['class'] ) && in_array( $frame['function'], array( 'save_mod_rewrite_rules', 'iis7_save_url_rewrite_rules' ), true ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * The language-prefixed `RewriteBase` in a set of .htaccess rules, if any
		 * (written by a flush during a language request before 5.5.4).
		 *
		 * @param string $rules mod_rewrite rules (the WordPress block).
		 * @return string The wrong base, such as "/fr/"; '' when the rules are right.
		 */
		public static function prefixed_rewrite_base( $rules ) {
			$root = self::rules_root();
			foreach ( Uich_L10n_Languages::secondary( false ) as $language ) {
				$slug = isset( $language['slug'] ) ? (string) $language['slug'] : '';
				if ( '' !== $slug && preg_match( '#^\s*RewriteBase\s+' . preg_quote( $root . $slug . '/', '#' ) . '\s*$#mi', (string) $rules ) ) {
					return $root . $slug . '/';
				}
			}
			return '';
		}

		/**
		 * `mod_rewrite_rules` (last): if the rules still name a language prefix as
		 * their base, put back the site root (`RewriteBase` and the index.php rule).
		 * Also used by the wp-admin repair.
		 *
		 * @param string $rules mod_rewrite rules.
		 * @return string
		 */
		public static function fix_rewrite_base( $rules ) {
			$bad = self::prefixed_rewrite_base( $rules );
			if ( '' === $bad ) {
				return $rules;
			}
			$root = self::rules_root();
			$q    = preg_quote( $bad, '#' );
			return (string) preg_replace(
				array( '#^(\s*RewriteBase\s+)' . $q . '(\s*)$#mi', '#^(\s*RewriteRule\s+\.\s+)' . $q . '(\S*index\.php)#mi' ),
				array( '${1}' . $root . '${2}', '${1}' . $root . '${2}' ),
				(string) $rules
			);
		}

		/**
		 * The home path rules are built for: "/" or "/sub/", from the unprefixed home.
		 *
		 * @return string
		 */
		private static function rules_root() {
			$path = (string) wp_parse_url( self::raw_home(), PHP_URL_PATH );
			return '' === trim( $path, '/' ) ? '/' : '/' . trim( $path, '/' ) . '/';
		}

		/**
		 * `post_link`, `page_link`, `post_type_link`.
		 *
		 * @param string      $url  Permalink.
		 * @param WP_Post|int $post Post or ID.
		 * @return string
		 */
		public static function post_link( $url, $post ) {
			if ( is_numeric( $post ) && 'page_link' === current_filter() ) {
				// `page_link` passes the ID of a page core already loaded: no need to load it again
				// (search results and widgets listed pages whose object was not cached).
				$type = 'page';
				$id   = (int) $post;
			} else {
				$post = get_post( $post );
				if ( ! $post ) {
					return $url;
				}
				$type = (string) $post->post_type;
				$id   = (int) $post->ID;
			}
			if ( $id <= 0 || ! Uich_L10n_Overlay_Posts::is_type( $type ) ) {
				return $url;
			}
			// One post for every language: its address in the language, with its slugs there.
			return Uich_L10n_Overlay_Router::link( $url, $id, self::lang() );
		}

		/**
		 * One language prefix, the current one (search, pagination, term links).
		 *
		 * @param string $url URL.
		 * @return string
		 */
		public static function current( $url ) {
			if ( null === self::$force && Uich_L10n_Context::is_default() ) {
				return $url;
			}
			return self::url_for( $url, self::lang() );
		}

		/**
		 * `redirect_canonical`: core builds its target with the language of the
		 * moment, which is the requested one; never let a redirect drop the
		 * prefix the visitor asked for, and never redirect a URL to itself.
		 *
		 * @param string|false $redirect  Target.
		 * @param string       $requested Requested URL.
		 * @return string|false
		 */
		public static function redirect_canonical( $redirect, $requested ) {
			if ( ! $redirect ) {
				return $redirect;
			}
			$asked = self::lang_of_url( (string) $requested );
			if ( Uich_L10n_Languages::is_default( $asked ) || ! Uich_L10n_Languages::is_default( self::lang_of_url( (string) $redirect ) ) ) {
				return $redirect;
			}
			$fixed = self::url_for( (string) $redirect, $asked );
			return strtolower( $fixed ) === strtolower( (string) $requested ) ? false : $fixed;
		}

		/**
		 * A post's language: one post for every language, so always the default one.
		 *
		 * @param int $id Post ID.
		 * @return string
		 */
		public static function lang_of_post( $id ) {
			return Uich_L10n_Languages::default_code();
		}

		/**
		 * Whether a source post is the static front page (stored value, never
		 * the per-language one).
		 *
		 * @param int $source_id Source post ID.
		 * @return bool
		 */
		public static function is_front_source( $source_id ) {
			return 'page' === self::raw_option( 'show_on_front' ) && (int) self::raw_option( 'page_on_front' ) === (int) $source_id && (int) $source_id > 0;
		}

		/**
		 * An option as stored (autoload cache), before this module's filters.
		 *
		 * @param string $name Option.
		 * @return string
		 */
		public static function raw_option( $name ) {
			$all = wp_load_alloptions();
			return isset( $all[ $name ] ) ? (string) $all[ $name ] : '';
		}

		/**
		 * The site's home URL as home_url() builds it, without the language
		 * prefix, no trailing slash: the `home` option with its `option_home`
		 * filters, so a WP_HOME constant (core's _config_wp_home()) wins over the
		 * stored value. This module never filters `option_home`.
		 *
		 * @return string
		 */
		public static function raw_home() {
			return untrailingslashit( (string) get_option( 'home' ) );
		}

		/**
		 * Remove a leading language prefix from a path (or a URL under home).
		 *
		 * @param string $path Path such as "/fr/contact/", or an absolute URL.
		 * @return string
		 */
		public static function strip_prefix( $path ) {
			$parts = self::split( (string) $path );
			return null === $parts ? self::strip( (string) $path ) : $parts[0] . self::strip( $parts[1] );
		}

		/**
		 * Whether a path under home (no prefix) matches an exclusion rule. No rule: no work.
		 *
		 * @param string $rest Path part ('' = home), may carry a query or fragment.
		 * @return bool
		 */
		public static function excluded( $rest ) {
			if ( ! class_exists( 'Uich_L10n_Exclusions' ) || ! Uich_L10n_Exclusions::paths() ) {
				return false;
			}
			return Uich_L10n_Exclusions::path_excluded( '' === (string) $rest ? '/' : (string) $rest );
		}

		/**
		 * Test seam: forget request state.
		 *
		 * @return void
		 */
		public static function reset() {
			self::$force = null;
		}

		/**
		 * Split a URL into home base and the rest. Scheme and host case are
		 * ignored; root-relative paths count when they start with the home path.
		 *
		 * @param string $url URL.
		 * @return array|null { base, rest } with rest '' or starting with / ? #.
		 */
		private static function split( $url ) {
			$home = self::raw_home();
			if ( '' === $home ) {
				return null;
			}
			$home_ns = preg_replace( '#^https?:#i', '', $home );
			if ( '' !== $url && '/' === $url[0] && ( strlen( $url ) < 2 || '/' !== $url[1] ) ) {
				// Root-relative: compare with the home path.
				$home_ns = (string) wp_parse_url( $home, PHP_URL_PATH );
				$base    = '';
				$rel     = $url;
			} else {
				$scheme = '';
				if ( preg_match( '#^(https?:)//#i', $url, $m ) ) {
					$scheme = $m[1];
				} elseif ( 0 !== strpos( $url, '//' ) ) {
					return null;
				}
				$base = $scheme;
				$rel  = substr( $url, strlen( $scheme ) );
			}
			$len = strlen( $home_ns );
			if ( 0 !== strncasecmp( $rel, $home_ns, $len ) ) {
				return null;
			}
			$rest = (string) substr( $rel, $len );
			if ( '' !== $rest && ! in_array( $rest[0], array( '/', '?', '#' ), true ) ) {
				return null; // "http://site.com2/..." is not under "http://site.com".
			}
			return array( $base . substr( $rel, 0, $len ), $rest );
		}

		/**
		 * Drop a leading "/{slug}" of an enabled language.
		 *
		 * @param string $rest Path part.
		 * @return string
		 */
		private static function strip( $rest ) {
			if ( preg_match( '#^/([^/?\#]+)(?=[/?\#]|$)#', $rest, $m ) && Uich_L10n_Languages::by_slug( $m[1] ) ) {
				$rest = (string) substr( $rest, strlen( $m[0] ) );
			}
			$index = self::index_root( $rest );
			if ( '' !== $index ) {
				// "/index.php/fr/slug/" (and the old "/fr/index.php/fr/…"): the prefix after index.php.
				$tail = (string) substr( $rest, strlen( $index ) );
				if ( preg_match( '#^/([^/?\#]+)(?=[/?\#]|$)#', $tail, $m ) && Uich_L10n_Languages::by_slug( $m[1] ) ) {
					return $index . (string) substr( $tail, strlen( $m[0] ) );
				}
			}
			return $rest;
		}

		/**
		 * The leading "/index.php" of a path when permalinks use PATH_INFO
		 * ("/index.php/%postname%/"); '' otherwise.
		 *
		 * @param string $rest Path part under home.
		 * @return string
		 */
		public static function index_root( $rest ) {
			if ( preg_match( '#^/index\.php(?=[/?\#]|$)#i', (string) $rest, $m ) && self::index_permalinks() ) {
				return $m[0];
			}
			return '';
		}

		/**
		 * Whether permalinks run through PATH_INFO ("/index.php/%postname%/").
		 * $wp_rewrite does not exist yet when the router reads the request.
		 *
		 * @return bool
		 */
		private static function index_permalinks() {
			if ( isset( $GLOBALS['wp_rewrite'] ) && $GLOBALS['wp_rewrite'] instanceof WP_Rewrite ) {
				return $GLOBALS['wp_rewrite']->using_index_permalinks();
			}
			return (bool) preg_match( '#^/*index\.php#', (string) self::raw_option( 'permalink_structure' ) );
		}
	}
}
