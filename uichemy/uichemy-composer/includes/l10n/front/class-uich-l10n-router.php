<?php
/**
 * UiChemy Multilingual: request language from the URL prefix.
 *
 * `/{slug}/…` selects an enabled secondary language, `/{slug}/wp-json/…`
 * included (REST and the WooCommerce Store API). The language is set
 * on Uich_L10n_Context while plugins load (plugins_loaded 1), before any text
 * domain or query.
 *
 * Stripping the prefix needs no rewrite of REQUEST_URI: WP::parse_request()
 * trims the path of home_url() from the request, and home_url() carries the
 * prefix on a secondary request (Uich_L10n_Links_Filter). REQUEST_URI stays as
 * the visitor sent it, so redirect_canonical() and pagination see the real URL.
 *
 * A 404 on the default language reads nothing more than core does: core's own guess
 * (redirect_guess_404_permalink()) finds the post, and while it builds that post's address
 * (`guessing`) the address of its version in the request language is given instead (a French
 * slug asked without prefix goes to the original). A secondary-language 404 also looks for an
 * exact slug in any language first (target_for_404()).
 *
 * One page for every language: a post's address in a language is
 * its `f:slug` unit, resolved by Uich_L10n_Overlay_Router before core's own
 * lookup; this class only sets the language, keeps excluded addresses as they
 * are, and moves a prefix of a language that is switched off.
 *
 * A prefix of a language that is switched off answers with one 302 to the
 * same path without it.
 *
 * Excluded addresses (`exclude.paths`): under a language prefix
 * the address serves the original in that language's chrome (`mode` original)
 * or a 404 (`mode` 404), with no redirect of any kind (no guess, no
 * canonical redirect to the unprefixed address).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Router' ) ) {

	/**
	 * Language routing.
	 */
	class Uich_L10n_Router {

		/**
		 * Memo: whether the request address matches an exclusion rule (null = not computed).
		 *
		 * @var bool|null
		 */
		private static $excluded = null;

		/**
		 * Memo: whether the queried page is excluded (null = not computed).
		 *
		 * @var bool|null
		 */
		private static $page_excluded = null;

		/**
		 * $_SERVER values index_request() replaced for WP::parse_request(), put
		 * back by index_restore(): key => value (null = was not set).
		 *
		 * @var array<string,string|null>
		 */
		private static $server_was = array();

		/**
		 * The request path under home with the source bases when the request asked for a base
		 * that is not its language's current one (base_request()), '' otherwise.
		 *
		 * @var string
		 */
		private static $base_moved = '';

		/**
		 * Hook in and set the request language. Front end and REST only.
		 *
		 * @return void
		 */
		public static function init() {
			// A language address changed (fr => fra): the old one is remembered for its 301 (every request type: settings are saved from admin, REST, MCP and WP-CLI).
			add_action( 'update_option_' . Uich_L10n_Core::OPTION, array( __CLASS__, 'remember_slugs' ), 10, 2 );
			if ( ! self::is_front() ) {
				return;
			}
			// A comment posted from a page in a language goes back to that page.
			add_filter( 'comment_post_redirect', array( __CLASS__, 'comment_redirect' ), 20, 2 );
			// admin-ajax from a page: that page's language (its address is the referer).
			$code = wp_doing_ajax() ? self::detect_from_path( self::ajax_referer() ) : self::detect_from_request();
			if ( '' !== $code ) {
				Uich_L10n_Context::set( $code );
			}
			add_filter( 'request', array( __CLASS__, 'request' ), 5 );
			add_filter( 'do_parse_request', array( __CLASS__, 'index_request' ), 1 );
			add_filter( 'do_parse_request', array( __CLASS__, 'base_request' ), 2 ); // Translated bases.
			add_action( 'template_redirect', array( __CLASS__, 'base_redirect' ), 9 );
			add_filter( 'request', array( __CLASS__, 'index_path' ), 1 );
			add_action( 'parse_request', array( __CLASS__, 'index_restore' ), -1000 );
			add_action( 'wp', array( __CLASS__, 'index_restore' ), -1000 );
			add_action( 'template_redirect', array( __CLASS__, 'redirect_disabled' ), -1 );
			add_action( 'template_redirect', array( __CLASS__, 'untranslated_redirect' ), 7 );
			add_action( 'template_redirect', array( __CLASS__, 'prefix_case' ), -2 );
			add_filter( 'redirect_canonical', array( __CLASS__, 'keep_excluded' ), 20, 1 );
			add_filter( 'do_redirect_guess_404_permalink', array( __CLASS__, 'guess_404' ), 20, 1 );
		}

		/**
		 * Whether the request address (prefix removed) matches an exclusion rule.
		 * Reads the autoloaded settings only; memoised.
		 *
		 * @return bool
		 */
		public static function excluded_request() {
			if ( null !== self::$excluded ) {
				return self::$excluded;
			}
			if ( ! class_exists( 'Uich_L10n_Exclusions' ) || ! Uich_L10n_Exclusions::paths() ) {
				return self::$excluded = false; // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments.Found
			}
			$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Matched against rules only.
			$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
			$home = rtrim( (string) wp_parse_url( Uich_L10n_Links_Filter::raw_home(), PHP_URL_PATH ), '/' );
			if ( '' !== $home && 0 === strncasecmp( $path, $home . '/', strlen( $home ) + 1 ) ) {
				$path = (string) substr( $path, strlen( $home ) );
			}
			self::$excluded = Uich_L10n_Exclusions::path_excluded( Uich_L10n_Links_Filter::strip_prefix( '' === $path ? '/' : $path ) );
			return self::$excluded;
		}

		/**
		 * Whether the page being shown is not translated: its address matches a rule, or the
		 * queried post is marked "Don't translate this page".
		 *
		 * @return bool
		 */
		public static function page_excluded() {
			if ( self::excluded_request() ) {
				return true;
			}
			if ( null !== self::$page_excluded ) {
				return self::$page_excluded;
			}
			$object = isset( $GLOBALS['wp_query'] ) && $GLOBALS['wp_query'] instanceof WP_Query ? $GLOBALS['wp_query']->get_queried_object() : null;
			if ( ! $object instanceof WP_Post || '' === Uich_L10n_Languages::mode_for_post_type( $object->post_type ) || ! class_exists( 'Uich_L10n_Exclusions' ) ) {
				if ( did_action( 'wp' ) ) {
					self::$page_excluded = false;
				}
				return false;
			}
			// The post's own test: the flag, or an address rule matched by its default-language
			// address. A post opened by its translated slug (/fr/a-propos/) does not match a rule
			// written for /about/ by the request path alone.
			$excluded = class_exists( 'Uich_L10n_Overlay_Posts' )
				? Uich_L10n_Overlay_Posts::excluded( (int) $object->ID )
				: '1' === (string) get_post_meta( (int) $object->ID, Uich_L10n_Exclusions::META, true );
			if ( did_action( 'wp' ) ) {
				self::$page_excluded = $excluded; // The main query is final.
			}
			return $excluded;
		}

		/**
		 * `redirect_canonical` (20): an excluded address under a prefix stays where it is.
		 *
		 * @param string|false $redirect Target.
		 * @return string|false
		 */
		public static function keep_excluded( $redirect ) {
			return $redirect && ! Uich_L10n_Context::is_default() && self::excluded_request() ? false : $redirect;
		}

		/**
		 * `do_redirect_guess_404_permalink`: no guess for an excluded address under a prefix, nor
		 * for a doubled language prefix ("/fr/fr/", "/ar/ar/x/"): a language code is never a
		 * slug, so that address is a 404, in every language alike (core guessed
		 * "/fr/fr-french-only-page/" for "/fr/fr/").
		 *
		 * @param bool $guess Guess.
		 * @return bool
		 */
		public static function guess_404( $guess ) {
			if ( ! $guess || Uich_L10n_Context::is_default() ) {
				return $guess;
			}
			if ( self::excluded_request() ) {
				return false;
			}
			$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared with language slugs only.
			$rest = trim( (string) Uich_L10n_Links_Filter::strip_prefix( (string) wp_parse_url( $uri, PHP_URL_PATH ) ), '/' );
			$home = trim( (string) wp_parse_url( Uich_L10n_Links_Filter::raw_home(), PHP_URL_PATH ), '/' );
			if ( '' !== $home && 0 === strpos( $rest, $home . '/' ) ) {
				$rest = (string) substr( $rest, strlen( $home ) + 1 );
			}
			$first = explode( '/', $rest, 2 );
			return '' !== $first[0] && Uich_L10n_Languages::by_slug( strtolower( rawurldecode( $first[0] ) ) ) ? false : $guess;
		}

		/**
		 * A front-end (or REST) request: not wp-admin, cron or WP-CLI. admin-ajax
		 * counts when a front-end page sent it (see front_ajax()).
		 *
		 * @return bool
		 */
		public static function is_front() {
			if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
				return false;
			}
			return ! is_admin() || self::front_ajax();
		}

		/**
		 * An admin-ajax request sent by a page of the site (load more, filters, cart
		 * fragments): its referer is on the site's host and outside wp-admin. It is
		 * answered in the language of that page.
		 *
		 * @return bool
		 */
		public static function front_ajax() {
			if ( ! wp_doing_ajax() ) {
				return false;
			}
			$referer = wp_parse_url( self::ajax_referer() );
			$home    = wp_parse_url( Uich_L10n_Links_Filter::raw_home() );
			if ( ! is_array( $referer ) || ! is_array( $home ) || empty( $referer['host'] ) || empty( $home['host'] ) || 0 !== strcasecmp( $referer['host'], $home['host'] ) ) {
				return false;
			}
			$path  = isset( $referer['path'] ) ? (string) $referer['path'] : '/';
			$admin = (string) wp_parse_url( admin_url(), PHP_URL_PATH );
			return '' === $admin || 0 !== stripos( $path, $admin );
		}

		/**
		 * The address of the page that sent an admin-ajax request: the browser's
		 * referer, else a form's `_wp_http_referer` (a path, as wp_nonce_field()
		 * writes it) on the site's own origin.
		 *
		 * @return string URL, '' when unknown.
		 */
		public static function ajax_referer() {
			$ref = isset( $_SERVER['HTTP_REFERER'] ) ? (string) wp_unslash( $_SERVER['HTTP_REFERER'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Parsed and compared only.
			if ( '' !== $ref ) {
				return $ref;
			}
			$ref   = (string) wp_get_raw_referer();
			$parts = wp_parse_url( Uich_L10n_Links_Filter::raw_home() );
			if ( '/' !== substr( $ref, 0, 1 ) || '/' === substr( $ref, 1, 1 ) || ! is_array( $parts ) || empty( $parts['host'] ) ) {
				return '';
			}
			return ( isset( $parts['scheme'] ) ? $parts['scheme'] : 'http' ) . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' ) . $ref;
		}

		/**
		 * `comment_post_redirect`: wp-comments-post.php has no language prefix,
		 * so core sends the visitor to the post's default-language address. When
		 * the comment form was on a secondary-language page (the referer), the
		 * same address in that language is used instead, with core's query
		 * (moderation hash) and comment anchor kept.
		 *
		 * @param string     $location Redirect URL.
		 * @param WP_Comment $comment  Comment.
		 * @return string
		 */
		public static function comment_redirect( $location, $comment = null ) {
			if ( ! $comment instanceof WP_Comment || ! empty( $_POST['redirect_to'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Core's own field; only its presence is read.
				return $location;
			}
			$lang = self::detect_from_path( (string) wp_get_raw_referer() );
			if ( '' === $lang || ! Uich_L10n_Languages::is_secondary( $lang ) ) {
				return $location;
			}
			$post_id = (int) $comment->comment_post_ID;
			$source  = (string) get_permalink( $post_id );
			if ( '' === $source || 0 !== strpos( (string) $location, $source ) ) {
				return $location;
			}
			$target = (string) Uich_L10n_Links_Filter::permalink_in( $post_id, $lang );
			return '' === $target ? $location : $target . (string) substr( (string) $location, strlen( $source ) );
		}

		/**
		 * `do_parse_request` (1): "/index.php/%postname%/" permalinks. A language
		 * address is "{home}/index.php/{slug}/…", while WP::parse_request()
		 * strips home_url()'s path ("{home}/{slug}") from the request. That only
		 * lines up when the server sets PATH_INFO for a single site at the root
		 * (Apache); nginx's `try_files … /index.php?$args` sets none, and a
		 * multisite sub-site has its own path before index.php, so every language
		 * address there answered 404. For this one parse the request is
		 * given as "{home}/{slug}/index.php/…" (no PATH_INFO), which core reads
		 * as "index.php/…" under the language's home on every server; the real
		 * values come back right after parsing (index_restore()).
		 *
		 * @param bool $parse Whether WordPress parses the request.
		 * @return bool Unchanged.
		 */
		public static function index_request( $parse ) {
			if ( ! $parse || Uich_L10n_Context::is_default() || ! isset( $_SERVER['REQUEST_URI'] ) ) {
				return $parse;
			}
			$lang = Uich_L10n_Languages::language( Uich_L10n_Context::current() );
			$uri  = self::index_request_uri( (string) wp_unslash( $_SERVER['REQUEST_URI'] ), $lang ? (string) $lang['slug'] : '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Rebuilt from parsed parts.
			if ( '' === $uri ) {
				return $parse;
			}
			foreach ( array( 'REQUEST_URI', 'PATH_INFO' ) as $key ) {
				self::$server_was[ $key ] = isset( $_SERVER[ $key ] ) ? (string) $_SERVER[ $key ] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Stored to be put back as it was.
			}
			$_SERVER['REQUEST_URI'] = $uri;
			unset( $_SERVER['PATH_INFO'] );
			return $parse;
		}

		/**
		 * The request URI as index_request() hands it to WP::parse_request(), ''
		 * when it needs no change.
		 *
		 * @param string $uri  Request URI.
		 * @param string $slug Language slug of the request.
		 * @return string
		 */
		public static function index_request_uri( $uri, $slug ) {
			if ( '' === (string) $slug || '' === Uich_L10n_Links_Filter::index_root( '/index.php' ) ) {
				return '';
			}
			$path  = (string) wp_parse_url( (string) $uri, PHP_URL_PATH );
			$query = (string) wp_parse_url( (string) $uri, PHP_URL_QUERY );
			$home  = rtrim( (string) wp_parse_url( Uich_L10n_Links_Filter::raw_home(), PHP_URL_PATH ), '/' );
			if ( '' !== $home && 0 !== strncasecmp( $path, $home . '/', strlen( $home ) + 1 ) ) {
				return '';
			}
			$rest = (string) substr( $path, strlen( $home ) );
			if ( ! preg_match( '#^/index\.php/' . preg_quote( (string) $slug, '#' ) . '(/.*)?$#i', $rest, $m ) ) {
				return '';
			}
			$tail = isset( $m[1] ) ? (string) $m[1] : '';
			return $home . '/' . $slug . '/index.php' . ( '/' === $tail ? '/' : $tail ) . ( '' !== $query ? '?' . $query : '' );
		}

		/**
		 * `do_parse_request` (2, after index_request()): a path with a translated address base
		 * (`/fr/projets/nom/`) is handed to WP::parse_request() with the source base
		 * (`/fr/project/nom/`), so core's rewrite rules, which never carry a language prefix or a
		 * translated base, match it: singles, archives, feeds, pages and terms. The real values come
		 * back right after parsing (index_restore()). A request that asked for the source base or a
		 * former translation is moved by base_redirect(). No query: the bases are autoloaded.
		 *
		 * @param bool $parse Whether WordPress parses the request.
		 * @return bool Unchanged.
		 */
		public static function base_request( $parse ) {
			self::$base_moved = '';
			if ( ! $parse || Uich_L10n_Context::is_default() || ! isset( $_SERVER['REQUEST_URI'] ) || ! class_exists( 'Uich_L10n_Bases' ) || ! Uich_L10n_Links_Filter::addresses() ) {
				return $parse;
			}
			$code = Uich_L10n_Context::current();
			$lang = Uich_L10n_Languages::language( $code );
			$uri  = (string) wp_unslash( $_SERVER['REQUEST_URI'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Rebuilt from parsed parts.
			$cut  = self::base_split( $uri, $lang ? (string) $lang['slug'] : '' );
			if ( null === $cut ) {
				return $parse;
			}
			list( $head, $rel, $query ) = $cut;
			list( $mapped, $moved )     = Uich_L10n_Bases::to_source( $rel, $code );
			if ( $moved ) {
				self::$base_moved = $mapped . ( '' !== $query ? '?' . $query : '' );
			}
			if ( $mapped === $rel ) {
				return $parse;
			}
			foreach ( array( 'REQUEST_URI', 'PATH_INFO' ) as $key ) {
				if ( ! array_key_exists( $key, self::$server_was ) ) {
					self::$server_was[ $key ] = isset( $_SERVER[ $key ] ) ? (string) $_SERVER[ $key ] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Stored to be put back as it was.
				}
			}
			$_SERVER['REQUEST_URI'] = $head . '/' . $mapped . ( '' !== $query ? '?' . $query : '' );
			if ( isset( $_SERVER['PATH_INFO'] ) && '' !== $rel ) {
				$info = (string) $_SERVER['PATH_INFO']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compared and rebuilt only.
				$at   = strripos( $info, '/' . $rel );
				if ( false !== $at ) {
					$_SERVER['PATH_INFO'] = substr( $info, 0, $at ) . '/' . $mapped . (string) substr( $info, $at + 1 + strlen( $rel ) );
				}
			}
			return $parse;
		}

		/**
		 * A request URI cut where the address under the language starts: [ the part before it
		 * (home path, language prefix, index.php), the path after it (no slashes around), the
		 * query ], or null when the path is not under the language's home.
		 *
		 * @param string $uri  Request URI.
		 * @param string $slug Language slug.
		 * @return array|null
		 */
		public static function base_split( $uri, $slug ) {
			$path  = (string) wp_parse_url( (string) $uri, PHP_URL_PATH );
			$query = (string) wp_parse_url( (string) $uri, PHP_URL_QUERY );
			$home  = rtrim( (string) wp_parse_url( Uich_L10n_Links_Filter::raw_home(), PHP_URL_PATH ), '/' );
			if ( '' === (string) $slug || ( '' !== $home && 0 !== strncasecmp( $path, $home . '/', strlen( $home ) + 1 ) ) ) {
				return null;
			}
			$segments = explode( '/', ltrim( (string) substr( $path, strlen( $home ) ), '/' ) );
			$at       = 0;
			$seen     = false;
			foreach ( array( 'lang', 'index', 'lang' ) as $want ) {
				if ( ! isset( $segments[ $at ] ) ) {
					break;
				}
				if ( 'lang' === $want && ! $seen && strtolower( rawurldecode( $segments[ $at ] ) ) === strtolower( (string) $slug ) ) {
					$seen = true;
					++$at;
				} elseif ( 'index' === $want && 'index.php' === strtolower( $segments[ $at ] ) ) {
					++$at;
				}
			}
			if ( ! $seen ) {
				return null;
			}
			$head = $home . '/' . implode( '/', array_slice( $segments, 0, $at ) );
			return array( $head, implode( '/', array_slice( $segments, $at ) ), $query );
		}

		/**
		 * `template_redirect` (9, after the overlay router's slug redirect at 8, which already
		 * names the current base): a source base or a former translation under the language
		 * prefix answers one 301 (no-store) to the address with the language's base, the rest of
		 * the path and the query kept.
		 *
		 * @return void
		 */
		public static function base_redirect() {
			if ( '' === self::$base_moved || is_404() || Uich_L10n_Context::is_default() || self::excluded_request() ) {
				return;
			}
			$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared only.
			if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
				return;
			}
			$index = '' !== Uich_L10n_Links_Filter::index_root( '/index.php' ) ? '/index.php' : '';
			self::go( Uich_L10n_Links_Filter::url_for( Uich_L10n_Links_Filter::raw_home() . $index . '/' . ltrim( self::$base_moved, '/' ), Uich_L10n_Context::current() ) );
		}

		/**
		 * `request` (1): after index_request(), WP::$request reads "index.php/…";
		 * with PATH_INFO (Apache at the root) it read "…". The routers that try the
		 * request path as a page path get the same "…" either way.
		 *
		 * @param array $vars Query vars (unchanged).
		 * @return array
		 */
		public static function index_path( $vars ) {
			if ( self::$server_was && isset( $GLOBALS['wp'] ) && $GLOBALS['wp'] instanceof WP && 0 === stripos( (string) $GLOBALS['wp']->request, 'index.php/' ) ) {
				$GLOBALS['wp']->request = (string) substr( (string) $GLOBALS['wp']->request, strlen( 'index.php/' ) );
			}
			return $vars;
		}

		/**
		 * `parse_request` / `wp` (-1000): put back the request values
		 * index_request() replaced.
		 *
		 * @return void
		 */
		public static function index_restore() {
			foreach ( self::$server_was as $key => $value ) {
				if ( null === $value ) {
					unset( $_SERVER[ $key ] );
				} else {
					$_SERVER[ $key ] = $value;
				}
			}
			self::$server_was = array();
		}

		/**
		 * The secondary language named by the request path.
		 *
		 * @return string Language code, '' for the default language.
		 */
		public static function detect_from_request() {
			$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared with language slugs only.
			return self::detect_from_path( $uri );
		}

		/**
		 * The secondary language named by a path ("/fr/…", "/sub/fr/…" under a sub-directory home).
		 *
		 * @param string $uri Request URI or path.
		 * @return string Language code or ''.
		 */
		public static function detect_from_path( $uri ) {
			$path = wp_parse_url( (string) $uri, PHP_URL_PATH );
			$rel  = ltrim( is_string( $path ) ? $path : '', '/' );
			$home = trim( (string) wp_parse_url( Uich_L10n_Links_Filter::raw_home(), PHP_URL_PATH ), '/' );
			if ( '' !== $home ) {
				if ( 0 !== strncasecmp( $rel, $home . '/', strlen( $home ) + 1 ) ) {
					return '';
				}
				$rel = (string) substr( $rel, strlen( $home ) + 1 );
			}
			$index = Uich_L10n_Links_Filter::index_root( '/' . $rel );
			if ( '' !== $index ) {
				$rel = ltrim( (string) substr( $rel, strlen( $index ) - 1 ), '/' ); // "/index.php/fr/…" permalinks.
			}
			$first = explode( '/', $rel, 2 );
			$lang  = '' === $first[0] ? null : Uich_L10n_Languages::by_slug( rawurldecode( $first[0] ) );
			return $lang ? (string) $lang['code'] : '';
		}

		/**
		 * A path or URL without its language prefix.
		 *
		 * @param string $path Path or URL.
		 * @return string
		 */
		public static function strip_prefix( $path ) {
			return Uich_L10n_Links_Filter::strip_prefix( $path );
		}

		/**
		 * `request`: an excluded address under a prefix (see excluded_vars()).
		 *
		 * @param array $vars Query vars.
		 * @return array
		 */
		public static function request( $vars ) {
			if ( ! is_array( $vars ) ) {
				return $vars;
			}
			if ( ! Uich_L10n_Context::is_default() && self::excluded_request() ) {
				return self::excluded_vars( $vars );
			}
			if ( ! Uich_L10n_Context::is_default() && self::rule_excluded_post() && '404' === Uich_L10n_Exclusions::mode() ) {
				return array( 'error' => '404' ); // The post's own address in the language (a slug it kept from before the rule): a 404 too.
			}
			return $vars;
		}

		/**
		 * Whether the post the overlay router found for this request has an address (in the
		 * default language) that matches a path rule.
		 *
		 * @return bool
		 */
		private static function rule_excluded_post() {
			if ( ! class_exists( 'Uich_L10n_Overlay_Router' ) || ! class_exists( 'Uich_L10n_Exclusions' ) || ! Uich_L10n_Exclusions::paths() ) {
				return false;
			}
			$id = Uich_L10n_Overlay_Router::found();
			return $id > 0 && Uich_L10n_Exclusions::url_excluded( Uich_L10n_Links_Filter::permalink_in( $id, Uich_L10n_Languages::default_code() ) );
		}

		/**
		 * A redirect target that keeps what the request asked for after the post
		 * path (a page number, `feed/`, `comment-page-N/`, `embed/`) and its query
		 * string.
		 *
		 * @param string $url  Target URL (the post's address).
		 * @param string $path The post path the request asked for.
		 * @return string
		 */
		public static function keep_request( $url, $path ) {
			$url = (string) $url;
			$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Rebuilt below from parsed parts.
			if ( '' === $url || '' === $uri ) {
				return $url;
			}
			$asked = '/' . trim( rawurldecode( (string) wp_parse_url( $uri, PHP_URL_PATH ) ), '/' ) . '/';
			$match = '/' . trim( rawurldecode( (string) $path ), '/' ) . '/';
			$at    = '//' === $match ? false : strripos( $asked, $match );
			$tail  = false === $at ? '' : trim( (string) substr( $asked, $at + strlen( $match ) ), '/' );
			if ( '' !== $tail && false === strpos( $url, '?' ) ) {
				$url = user_trailingslashit( trailingslashit( $url ) . implode( '/', array_map( 'rawurlencode', explode( '/', $tail ) ) ) );
			}
			$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
			if ( '' !== $query ) {
				$url .= ( false === strpos( $url, '?' ) ? '?' : '&' ) . $query;
			}
			return $url;
		}

		/**
		 * `template_redirect` (-1, before any redirect guess): a 404 under the prefix
		 * of a language that is switched off goes, in one 302, to the same path
		 * without it. So does a feed there that WordPress read as the feed of a page
		 * named like the prefix, which does not exist (`/ar/feed/` would answer an
		 * empty comments feed).
		 *
		 * @return void
		 */
		public static function redirect_disabled() {
			if ( is_404() || ( is_feed() && ! get_queried_object() ) ) {
				self::go( self::disabled_prefix_target(), 302 ); // The language may be switched on again.
				if ( is_404() ) {
					self::go( self::former_prefix_target(), 301 ); // A language address that was changed (fr => fra).
				}
			}
		}

		/**
		 * Option: former language addresses, slug => language code (not autoloaded: read on a 404 only).
		 */
		const FORMER_SLUGS = 'uich_l10n_former_slugs';

		/**
		 * `update_option_uich_l10n_settings`: a language whose address changed (fr => fra) keeps
		 * its former one, so old links answer one 301 to the new address (former_prefix_target()).
		 * A former address that a language uses again, or of a language that is gone, is forgotten.
		 *
		 * @param mixed $old   Settings before.
		 * @param mixed $value Settings after.
		 * @return void
		 */
		public static function remember_slugs( $old, $value ) {
			$before = is_array( $old ) && isset( $old['languages'] ) && is_array( $old['languages'] ) ? $old['languages'] : array();
			$after  = is_array( $value ) && isset( $value['languages'] ) && is_array( $value['languages'] ) ? $value['languages'] : array();
			$stored = get_option( self::FORMER_SLUGS, array() );
			$former = is_array( $stored ) ? $stored : array();
			foreach ( $before as $code => $lang ) {
				$was = is_array( $lang ) && isset( $lang['slug'] ) ? strtolower( (string) $lang['slug'] ) : '';
				$now = isset( $after[ $code ]['slug'] ) ? strtolower( (string) $after[ $code ]['slug'] ) : '';
				if ( '' !== $was && '' !== $now && $was !== $now ) {
					$former[ $was ] = (string) $code;
				}
			}
			$used = array();
			foreach ( $after as $lang ) {
				if ( is_array( $lang ) && isset( $lang['slug'] ) ) {
					$used[ strtolower( (string) $lang['slug'] ) ] = true;
				}
			}
			foreach ( $former as $slug => $code ) {
				if ( isset( $used[ $slug ] ) || ! isset( $after[ $code ] ) ) {
					unset( $former[ $slug ] );
				}
			}
			if ( $former !== $stored ) {
				if ( $former ) {
					update_option( self::FORMER_SLUGS, $former, true ); // Autoloaded: read on every 404 (former_prefix_target()).
				} else {
					delete_option( self::FORMER_SLUGS );
				}
			}
		}

		/**
		 * The same address under the language's current prefix when the request's first segment is
		 * a former address of an enabled language ('' otherwise). The rest of the path is kept as it
		 * is (the language's slugs did not change), and so is the query string.
		 *
		 * @return string
		 */
		public static function former_prefix_target() {
			// Autoloaded when it exists: a site that never retired a language address reads nothing.
			$loaded = wp_load_alloptions();
			if ( ! isset( $loaded[ self::FORMER_SLUGS ] ) ) {
				return '';
			}
			$former = get_option( self::FORMER_SLUGS, array() );
			if ( ! is_array( $former ) || ! $former ) {
				return '';
			}
			$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Rebuilt below from parsed parts.
			$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
			$home = '/' . trim( (string) wp_parse_url( Uich_L10n_Links_Filter::raw_home(), PHP_URL_PATH ), '/' );
			$home = '/' === $home ? '/' : $home . '/';
			if ( 0 !== strncasecmp( $path, $home, strlen( $home ) ) ) {
				return '';
			}
			$rest  = (string) substr( $path, strlen( $home ) );
			$index = Uich_L10n_Links_Filter::index_root( '/' . $rest );
			if ( '' !== $index ) {
				$rest = ltrim( (string) substr( $rest, strlen( $index ) - 1 ), '/' ); // "/index.php/fr/…" permalinks.
			}
			$parts = explode( '/', $rest, 2 );
			$slug  = strtolower( rawurldecode( $parts[0] ) );
			if ( '' === $slug || ! isset( $former[ $slug ] ) ) {
				return '';
			}
			$lang = Uich_L10n_Languages::language( (string) $former[ $slug ] );
			if ( ! $lang || ! empty( $lang['default'] ) || '' === (string) $lang['slug'] || Uich_L10n_Languages::by_slug( $slug ) ) {
				return '';
			}
			$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
			$tail  = isset( $parts[1] ) ? ltrim( $parts[1], '/' ) : '';
			return Uich_L10n_Links_Filter::raw_home() . $index . '/' . $lang['slug'] . '/' . $tail . ( '' !== $query ? '?' . $query : '' );
		}

		/**
		 * `template_redirect` (-2): a language prefix written in another case ("/FR/about/")
		 * answers one 301 to the same address with the prefix as configured ("/fr/about/"), query
		 * kept, so every page has one address. Only the prefix changes.
		 *
		 * @return void
		 */
		public static function prefix_case() {
			if ( Uich_L10n_Context::is_default() ) {
				return;
			}
			$lang = Uich_L10n_Languages::language( Uich_L10n_Context::current() );
			$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Rebuilt from parsed parts under home.
			$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
			$home = Uich_L10n_Links_Filter::raw_home();
			$base = '/' . trim( (string) wp_parse_url( $home, PHP_URL_PATH ), '/' );
			$base = '/' === $base ? '/' : $base . '/';
			if ( ! $lang || '' === $path || 0 !== strncasecmp( $path, $base, strlen( $base ) ) ) {
				return;
			}
			$rest  = (string) substr( $path, strlen( $base ) );
			$index = Uich_L10n_Links_Filter::index_root( '/' . $rest );
			$pre   = '';
			if ( '' !== $index ) {
				$pre  = ltrim( $index, '/' ) . '/';
				$rest = ltrim( (string) substr( $rest, strlen( $pre ) ), '/' );
			}
			$parts = explode( '/', $rest, 2 );
			$slug  = (string) $lang['slug'];
			if ( $parts[0] === $slug || strtolower( rawurldecode( $parts[0] ) ) !== strtolower( $slug ) ) {
				return;
			}
			if ( isset( $parts[1] ) && class_exists( 'Uich_L10n_Bases' ) ) {
				// The source or a former base too, in the same hop.
				$parts[1] = Uich_L10n_Bases::to_lang( Uich_L10n_Bases::to_source( $parts[1], (string) $lang['code'] )[0], (string) $lang['code'] );
			}
			$origin = (string) preg_replace( '#^(https?://[^/]+).*$#i', '$1', $home );
			$query  = (string) wp_parse_url( $uri, PHP_URL_QUERY );
			$to     = $origin . $base . $pre . $slug . ( isset( $parts[1] ) ? '/' . $parts[1] : '/' ) . ( '' !== $query ? '?' . $query : '' );
			self::no_store();
			if ( wp_safe_redirect( $to, 301, 'UiChemy' ) ) {
				exit;
			}
		}

		/**
		 * `template_redirect` (7): a language address of something the module does not translate
		 * answers one 301 (no-store, like every module 301) to the same address without
		 * the prefix, query string kept: a post or the archive of a public post type left out of
		 * Settings > post types, or a term of a taxonomy left out of `uichemy/l10n/taxonomies`.
		 * Those have no translated slugs, so the stripped address is theirs. Such pages print no
		 * hreflang in any language (Uich_L10n_Head::translated_object()) and have no language
		 * sitemap. Non-public types (templates at their preview address) are not moved.
		 *
		 * @return void
		 */
		public static function untranslated_redirect() {
			if ( Uich_L10n_Context::is_default() || is_404() || is_feed() || is_preview() || is_robots() || ! Uich_L10n_Links_Filter::addresses() ) {
				return;
			}
			$move = self::untranslated_object();
			/**
			 * Filters whether a secondary-language address of an untranslated object is moved to the
			 * default-language address.
			 *
			 * @param bool $move Whether to redirect.
			 */
			if ( ! apply_filters( 'uichemy/l10n/redirect_untranslated', $move ) ) {
				return;
			}
			$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Rebuilt by url_for() under home only.
			$home = Uich_L10n_Links_Filter::raw_home();
			$base = (string) preg_replace( '#^(https?://[^/]+).*$#i', '$1', $home );
			if ( '' === $uri || '' === $base ) {
				return;
			}
			$to = Uich_L10n_Links_Filter::url_for( set_url_scheme( $base . '/' . ltrim( $uri, '/' ) ), Uich_L10n_Languages::default_code() );
			self::go( $to, 301 );
		}

		/**
		 * Whether the queried object is one the module does not translate (untranslated_redirect()):
		 * a post of a public type left out of the settings, a term of an untranslated taxonomy, or
		 * the archive of untranslated post types.
		 *
		 * @return bool
		 */
		private static function untranslated_object() {
			$move = false;
			if ( is_singular() && ! is_front_page() ) {
				$object = get_queried_object();
				$type   = $object instanceof WP_Post ? get_post_type_object( $object->post_type ) : null;
				$move   = $type && ! empty( $type->public ) && '' === Uich_L10n_Languages::mode_for_post( $object );
			} elseif ( is_category() || is_tag() || is_tax() ) {
				$object = get_queried_object();
				$move   = $object instanceof WP_Term && class_exists( 'Uich_L10n_Head' ) && ! Uich_L10n_Head::translated_object( $object );
			} elseif ( is_post_type_archive() && ! is_home() ) {
				$types = array_filter( (array) get_query_var( 'post_type' ), 'is_string' );
				$move  = (bool) $types;
				foreach ( $types as $type ) {
					if ( '' !== Uich_L10n_Languages::mode_for_post_type( $type ) ) {
						$move = false;
					}
				}
			}
			return $move;
		}

		/**
		 * 301 to a URL, unless it is empty or the requested address itself (also
		 * used by the term overlay).
		 *
		 * @param string $url    URL.
		 * @param int    $status 301 for a move that stays, 302 for a state that can change.
		 * @return void
		 */
		public static function go( $url, $status = 301 ) {
			if ( '' === (string) $url ) {
				return;
			}
			$asked = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( (string) wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared only.
			if ( untrailingslashit( (string) wp_parse_url( $url, PHP_URL_PATH ) ) === untrailingslashit( $asked ) ) {
				return; // Never redirect a URL to itself.
			}
			self::no_store();
			if ( wp_safe_redirect( $url, (int) $status, 'UiChemy' ) ) {
				exit;
			}
		}

		/**
		 * Headers every 301 of the module sends: not stored by browsers or
		 * shared caches, so an address that moves back (a slug changed A to B to A)
		 * is asked again instead of looping on a remembered redirect.
		 *
		 * @return void
		 */
		public static function no_store() {
			if ( ! headers_sent() ) {
				nocache_headers();
			}
		}

		/**
		 * The same address without the prefix of a language that is switched off
		 * ('' when the request has no such prefix). The query string is kept. A
		 * translated slug (an `f:slug` unit) goes to its post's address instead,
		 * which the stripped path would not find.
		 *
		 * @return string
		 */
		public static function disabled_prefix_target() {
			$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Rebuilt below from parsed parts.
			$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
			$home = '/' . trim( (string) wp_parse_url( Uich_L10n_Links_Filter::raw_home(), PHP_URL_PATH ), '/' );
			$home = '/' === $home ? '/' : $home . '/';
			if ( 0 !== strncasecmp( $path, $home, strlen( $home ) ) ) {
				return '';
			}
			$rest  = (string) substr( $path, strlen( $home ) );
			$index = Uich_L10n_Links_Filter::index_root( '/' . $rest );
			if ( '' !== $index ) {
				$rest = ltrim( (string) substr( $rest, strlen( $index ) - 1 ), '/' ); // "/index.php/fr/…" permalinks.
			}
			$parts = explode( '/', $rest, 2 );
			$slug  = strtolower( rawurldecode( $parts[0] ) );
			if ( '' === $slug ) {
				return '';
			}
			foreach ( Uich_L10n_Languages::secondary( false ) as $lang ) {
				if ( empty( $lang['enabled'] ) && $lang['slug'] === $slug ) {
					$query  = (string) wp_parse_url( $uri, PHP_URL_QUERY );
					$tail   = isset( $parts[1] ) ? $parts[1] : '';
					$source = self::disabled_source( (string) $lang['code'], $tail );
					$url    = $source ? (string) get_permalink( $source ) : '';
					if ( '' === $url ) {
						$url = Uich_L10n_Links_Filter::raw_home() . $index . '/' . ltrim( $tail, '/' );
					}
					return $url . ( '' !== $query ? '?' . $query : '' );
				}
			}
			return '';
		}

		/**
		 * The published post whose translated slug (a visible `f:slug` unit in a
		 * language that is switched off) ends a path. 0 when none matches.
		 *
		 * @param string $lang Language code.
		 * @param string $path Path after the language prefix.
		 * @return int
		 */
		private static function disabled_source( $lang, $path ) {
			global $wpdb;
			$path     = trim( (string) $path, '/' );
			$segments = array_filter( explode( '/', $path ), 'strlen' );
			$slug     = $segments ? sanitize_title( rawurldecode( (string) end( $segments ) ) ) : '';
			$types    = Uich_L10n_Languages::post_types();
			if ( '' === $slug || ! $types ) {
				return 0;
			}
			$units   = Uich_L10n_Schema::units_table();
			$states  = implode( ',', array_fill( 0, count( Uich_L10n_Units::VISIBLE ), '%s' ) );
			$words   = array_filter( explode( '-', $slug ), 'strlen' ); // Stored slugs are sanitize_title()d (clean_value()), percent-encoded like $slug.
			$pattern = '%' . implode( '%', array_map( array( $wpdb, 'esc_like' ), $words ) ) . '%';
			$rows    = (array) $wpdb->get_results( $wpdb->prepare( "SELECT object_id, value FROM {$units} WHERE object_type = 'post' AND lang = %s AND ukey = 'f:slug' AND state IN ({$states}) AND value LIKE %s ORDER BY object_id LIMIT 50", array_merge( array( $lang ), Uich_L10n_Units::VISIBLE, array( $pattern ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( $rows as $row ) {
				if ( sanitize_title( (string) $row['value'] ) === $slug && 'publish' === get_post_status( (int) $row['object_id'] ) ) {
					return (int) $row['object_id'];
				}
			}
			return 0;
		}

		/**
		 * Test seam.
		 *
		 * @return void
		 */
		public static function reset() {
			self::$excluded      = null;
			self::$page_excluded = null;
			self::$base_moved    = '';
		}

		/**
		 * Query vars of an excluded address under a prefix: a 404 (`mode` 404), or the original
		 * post at that path (`mode` original).
		 *
		 * @param array $vars Query vars.
		 * @return array
		 */
		private static function excluded_vars( array $vars ) {
			if ( '404' === Uich_L10n_Exclusions::mode() ) {
				return array( 'error' => '404' );
			}
			$path = '';
			$type = '';
			$var  = '';
			if ( isset( $vars['pagename'] ) && '' !== (string) $vars['pagename'] ) {
				$path = (string) $vars['pagename'];
				$type = 'page';
				$var  = 'pagename';
			} elseif ( isset( $vars['name'] ) && '' !== (string) $vars['name'] ) {
				$path = (string) $vars['name'];
				$type = isset( $vars['post_type'] ) && is_string( $vars['post_type'] ) && '' !== $vars['post_type'] ? $vars['post_type'] : 'post';
				$var  = 'name';
			} else {
				foreach ( Uich_L10n_Languages::post_types() as $pt ) {
					$obj = get_post_type_object( $pt );
					if ( $obj && $obj->query_var && ! empty( $vars[ $obj->query_var ] ) && is_string( $vars[ $obj->query_var ] ) ) {
						$path = (string) $vars[ $obj->query_var ];
						$type = $pt;
						$var  = $obj->query_var;
						break;
					}
				}
			}
			if ( '' === $path || 'posts' !== Uich_L10n_Languages::mode_for_post_type( $type ) ) {
				return $vars; // Archives and untranslated types: shown as they are.
			}
			$found = get_page_by_path( $path, OBJECT, $type );
			if ( ! $found ) {
				return $vars;
			}
			return self::to_post( $vars, $var, $type, (int) $found->ID );
		}

		/**
		 * Query one post by ID instead of by path.
		 *
		 * @param array  $vars Query vars.
		 * @param string $var  The path var.
		 * @param string $type Post type.
		 * @param int    $id   Post ID.
		 * @return array
		 */
		private static function to_post( array $vars, $var, $type, $id ) {
			unset( $vars[ $var ] );
			if ( 'page' === $type ) {
				$vars['page_id'] = (int) $id;
			} else {
				$vars['p']         = (int) $id;
				$vars['post_type'] = $type;
			}
			return $vars;
		}
	}
}
