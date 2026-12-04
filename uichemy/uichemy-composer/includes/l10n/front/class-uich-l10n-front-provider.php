<?php
/**
 * UiChemy Multilingual: the language answers UiChemy_I18n reads.
 *
 * Registered with UiChemy_I18n::set_provider(), so theme-builder conditions,
 * Twig `languages()` / `current_language()` / `get_post()` and SEO all speak
 * this module's languages. Also computes, once per request, "this page in
 * every language" for the switcher and the hreflang links.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Front_Provider' ) ) {

	/**
	 * Provider.
	 */
	class Uich_L10n_Front_Provider implements Uich_L10n_I18n_Provider {

		/**
		 * Memo: language code => URL of this page ('' = no version).
		 *
		 * @var array<string,string>|null
		 */
		private static $alternates = null;

		/**
		 * Switcher URLs handed out in this request: URL key (Uich_L10n_Overlay_Links::url_key())
		 * => list of { code, name, locale } it was the address of. The content link
		 * overlay leaves these alone (they already point at a language).
		 *
		 * @var array<string,array[]>
		 */
		private static $issued = array();

		/** {@inheritDoc} */
		public function default_language() {
			return Uich_L10n_Languages::default_code();
		}

		/** {@inheritDoc} */
		public function current_language() {
			return Uich_L10n_Context::current();
		}

		/** {@inheritDoc} */
		public function languages() {
			return array_keys( Uich_L10n_Languages::all() );
		}

		/**
		 * {@inheritDoc}
		 *
		 * @param int    $post_id   Any version of the post.
		 * @param string $lang      Language code.
		 * @param string $post_type Post type (unused here, kept for the shared signature).
		 */
		public function post_id_in( $post_id, $lang, $post_type = '' ) {
			return (int) $post_id; // One post for every language.
		}

		/**
		 * A post's language-neutral identity, for comparisons with the queried
		 * object (theme-builder conditions through UiChemy_I18n::original_post_id()):
		 * the post itself, one post for every language.
		 *
		 * @param int $post_id Post ID.
		 * @return int
		 */
		public function identity( $post_id ) {
			return (int) $post_id;
		}

		/**
		 * {@inheritDoc}
		 *
		 * @param int    $term_id  Term ID.
		 * @param string $taxonomy Taxonomy.
		 * @param string $lang     Language code.
		 */
		public function term_id_in( $term_id, $taxonomy, $lang ) {
			return (int) $term_id;
		}

		/**
		 * {@inheritDoc}
		 *
		 * @param string $lang Language code.
		 */
		public function home_url( $lang ) {
			return Uich_L10n_Links_Filter::url_for( Uich_L10n_Links_Filter::raw_home() . '/', (string) $lang );
		}

		/** {@inheritDoc} */
		public function switcher_items() {
			$items = array();
			$alts  = self::alternates();
			$here  = Uich_L10n_Context::current();
			$same  = self::same_page();
			foreach ( Uich_L10n_Languages::all() as $code => $lang ) {
				$url = isset( $alts[ $code ] ) && '' !== $alts[ $code ] ? $alts[ $code ] : '';
				// A page not translated into this language yet: the switcher still opens this page
				// there (/fr/about/, the original text with the language's header and footer, not
				// indexed), not the language's home. hreflang (alternates()) keeps listing only the
				// translated languages.
				$untranslated = false;
				if ( '' === $url && $same ) {
					$url          = Uich_L10n_Overlay_Posts::link_in( $same, (string) $code );
					$untranslated = '' !== (string) $url; // Followed by no crawler: rel="nofollow" (Uich_L10n_Switcher::nofollow()).
				}
				$url     = '' !== (string) $url ? $url : $this->home_url( $code );
				$items[] = array(
					'code'    => (string) $code,
					'name'    => (string) $lang['name'],
					'english' => isset( $lang['english'] ) && '' !== (string) $lang['english'] ? (string) $lang['english'] : (string) $lang['name'],
					'url'     => (string) $url,
					'current' => $code === $here,
					'flag'    => '',
					'emoji'   => class_exists( 'Uich_L10n_Switcher' ) ? Uich_L10n_Switcher::flag( (string) $lang['locale'] ) : '',
					'locale'       => (string) $lang['locale'],
					'untranslated' => $untranslated,
				);
			}
			/**
			 * Filters the language switcher items (shortcode, block, menu item and Twig `languages()`).
			 * `flag` stays '' (WPML-style image URL, none here); `emoji` is the region's flag.
			 *
			 * @param array $items { code, name, english, url, current, flag, emoji, locale }[].
			 */
			$items = (array) apply_filters( 'uichemy/l10n/switcher_items', $items );
			foreach ( $items as $item ) {
				if ( is_array( $item ) && isset( $item['url'], $item['code'] ) && class_exists( 'Uich_L10n_Overlay_Links' ) ) {
					$key = Uich_L10n_Overlay_Links::url_key( (string) $item['url'] );
					if ( '' !== $key ) {
						self::$issued[ $key ][ (string) $item['code'] ] = array(
							'code'   => (string) $item['code'],
							'name'   => isset( $item['name'] ) ? (string) $item['name'] : '',
							'locale' => isset( $item['locale'] ) ? (string) $item['locale'] : '',
						);
					}
				}
			}
			return $items;
		}

		/**
		 * The languages a switcher of this request linked to with this URL.
		 *
		 * @param string $key URL key (Uich_L10n_Overlay_Links::url_key()).
		 * @return array[] { code, name, locale }[] (empty: not a switcher URL).
		 */
		public static function issued( $key ) {
			return isset( self::$issued[ (string) $key ] ) ? array_values( self::$issued[ (string) $key ] ) : array();
		}

		/**
		 * This page in every enabled language. '' where the page has no version
		 * in that language (a post not live there, a 404, an excluded page).
		 *
		 * @return array<string,string> code => URL.
		 */
		public static function alternates() {
			if ( null !== self::$alternates ) {
				return self::$alternates;
			}
			$out = self::compute();
			// A Composer loop's ?loop_page=N stays on in every language.
			if ( ! is_search() && class_exists( 'Uich_SEO_Resolver' ) && method_exists( 'Uich_SEO_Resolver', 'request_paginates' ) && Uich_SEO_Resolver::loop_page() > 1 && Uich_SEO_Resolver::request_paginates() ) {
				foreach ( $out as $code => $url ) {
					$out[ $code ] = '' === $url ? '' : add_query_arg( 'loop_page', Uich_SEO_Resolver::loop_page(), remove_query_arg( 'loop_page', $url ) );
				}
			}
			if ( Uich_L10n_Router::page_excluded() || self::untranslated_view() ) {
				// Not translated: no other language has this page.
				$default = Uich_L10n_Languages::default_code();
				foreach ( $out as $code => $url ) {
					if ( $code !== $default ) {
						$out[ $code ] = '';
					}
				}
			}
			if ( did_action( 'wp' ) ) {
				self::$alternates = $out; // The main query is final.
			}
			return $out;
		}

		/**
		 * The post whose own address the switcher opens in a language it is not translated into
		 * yet: a translated post type's single page that is not set to "Don't translate". 0 on
		 * every other view (archives, the home, search, 404), which keep the language's home.
		 *
		 * @return int Post ID, or 0.
		 */
		private static function same_page() {
			if ( ! is_singular() || is_front_page() || is_home() || ! class_exists( 'Uich_L10n_Overlay_Posts' ) || Uich_L10n_Router::page_excluded() || self::untranslated_view() ) {
				return 0;
			}
			$post = get_queried_object();
			if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || ! Uich_L10n_Overlay_Posts::is_type( $post->post_type ) || Uich_L10n_Overlay_Posts::excluded( (int) $post->ID ) ) {
				return 0;
			}
			return (int) $post->ID;
		}

		/**
		 * Whether the page shows something the module does not translate: a post or the
		 * archive of a post type left out of the settings, a non-public post (a template at its
		 * preview address), or a term of a taxonomy that is not translated. Other languages
		 * have no version of it; switchers link their homes.
		 *
		 * @return bool
		 */
		private static function untranslated_view() {
			if ( ! class_exists( 'Uich_L10n_Head' ) || is_front_page() || is_home() || is_404() || is_search() ) {
				return false;
			}
			if ( is_singular() || is_category() || is_tag() || is_tax() ) {
				return ! Uich_L10n_Head::translated_object( get_queried_object() );
			}
			return is_post_type_archive() && ! Uich_L10n_Head::translated_archive();
		}

		/**
		 * Test seam.
		 *
		 * @return void
		 */
		public static function reset() {
			self::$alternates = null;
			self::$issued     = array();
		}

		/**
		 * Build the alternates of the current main query.
		 *
		 * @return array<string,string>
		 */
		private static function compute() {
			$langs = array_keys( Uich_L10n_Languages::all() );
			$out   = array_fill_keys( $langs, '' );
			if ( ! isset( $GLOBALS['wp_query'] ) || ! $GLOBALS['wp_query'] instanceof WP_Query || is_404() ) {
				return $out;
			}
			$home  = Uich_L10n_Links_Filter::raw_home() . '/';
			// A later page of a listing: the same page in every language. A post has no /page/N/ (its
			// canonical is the post itself); its own pages are "/N/" (single_paged(), below).
			$paged = is_paged() && ! is_singular() ? (int) get_query_var( 'paged' ) : 0;

			if ( is_front_page() ) {
				foreach ( $langs as $code ) {
					$out[ $code ] = self::paged( Uich_L10n_Links_Filter::url_for( $home, $code ), $paged );
				}
				return $out;
			}

			// WooCommerce makes the shop page the queried object of every shop view; a
			// product search or a later page of the shop is not that page.
			$shop_view = function_exists( 'wc_get_page_id' ) && is_post_type_archive( 'product' ); // No query (is_shop() looks up the page).
			$object    = $shop_view && ( is_search() || is_paged() ) ? null : get_queried_object();
			if ( $object instanceof WP_Post ) {
				$out = $shop_view ? self::shop_alternates( $object, $out ) : self::post_alternates( $object, $out );
				// Page N of a post split with <!--nextpage--> names page N in each language, and a
				// Composer loop's ?loop_page=N stays on.
				$page = is_singular() && ! $shop_view ? (int) get_query_var( 'page' ) : 0;
				$page = $page > 1 && $page <= 1 + substr_count( (string) $object->post_content, '<!--nextpage-->' ) ? $page : 0;
				foreach ( $out as $code => $url ) {
					$url = self::paged( $url, $paged ); // The posts page.
					if ( $page && '' !== $url ) {
						$url = self::single_paged( $url, $page );
					}
					$out[ $code ] = $url;
				}
				return $out;
			}
			if ( $object instanceof WP_Term && Uich_L10n_Context::is_default() && Uich_L10n_Router::is_front() && '' !== self::requested_url() ) {
				// A term archive on the default language: the address asked, in every language, with
				// each language's translated slugs of the term and its ancestors (the overlay that
				// writes them into term links runs on a secondary request only).
				$asked = strtok( self::requested_url(), '?' ); // A visitor's query (tracking, filters) is not part of the archive's address.
				$slugs = self::term_slugs( $object, $langs );
				foreach ( $langs as $code ) {
					$url          = Uich_L10n_Links_Filter::url_for( $asked, $code );
					$out[ $code ] = empty( $slugs[ $code ] ) ? $url : self::swap_segments( $url, $slugs[ $code ] );
				}
				return $out;
			}
			if ( $object instanceof WP_Term ) {
				foreach ( $langs as $code ) {
					$link         = Uich_L10n_Links_Filter::in_lang(
						$code,
						function () use ( $object ) {
							return get_term_link( $object );
						}
					);
					$out[ $code ] = is_string( $link ) ? self::paged( $link, $paged ) : '';
				}
				return $out;
			}

			// The WooCommerce shop page has its own address in each language (its slug there);
			// a product search or a later page of it keeps the requested address below.
			if ( $shop_view && ! is_search() && ! is_paged() ) {
				$shop = get_post( (int) wc_get_page_id( 'shop' ) );
				if ( $shop instanceof WP_Post && 'page' === $shop->post_type ) {
					return self::shop_alternates( $shop, $out );
				}
			}

			// Other archives (search, date, author, post type) exist in every language.
			$asked = self::requested_url();
			foreach ( $langs as $code ) {
				$out[ $code ] = '' === $asked ? '' : Uich_L10n_Links_Filter::url_for( $asked, $code );
			}
			return $out;
		}

		/**
		 * Alternates of the WooCommerce shop page. A language where the page is
		 * not live still lists its products (translated by the overlay), at the
		 * default address with that language's prefix.
		 *
		 * @param WP_Post $shop Shop page.
		 * @param array   $out  code => ''.
		 * @return array
		 */
		private static function shop_alternates( WP_Post $shop, array $out ) {
			$out     = self::post_alternates( $shop, $out );
			$default = Uich_L10n_Languages::default_code();
			if ( empty( $out[ $default ] ) ) {
				return $out;
			}
			foreach ( $out as $code => $url ) {
				if ( '' === $url ) {
					$out[ $code ] = Uich_L10n_Links_Filter::url_for( $out[ $default ], $code );
				}
			}
			return $out;
		}

		/**
		 * Alternates of a singular page (or the posts page).
		 *
		 * @param WP_Post $post Queried post.
		 * @param array   $out  code => ''.
		 * @return array
		 */
		private static function post_alternates( WP_Post $post, array $out ) {
			if ( Uich_L10n_Overlay_Posts::is_overlay( $post ) ) {
				return Uich_L10n_Overlay_Router::alternates( $post, $out, is_home() ); // One post, live per language.
			}
			// One object for every language (products, untranslated types). A
			// product without its name in a language is not that language's page
			// (it is not indexed there either).
			// The original's address, then each language's (a product slug is per language).
			$named = null;
			if ( 'product' === $post->post_type ) {
				// Every language's units of the product in one query (names and slugs).
				$named = array();
				$langs = array_values( array_filter( array_map( 'strval', array_keys( $out ) ), array( 'Uich_L10n_Languages', 'is_secondary' ) ) );
				Uich_L10n_Units::prefetch_langs( 'post', (int) $post->ID, $langs );
				foreach ( $langs as $code ) {
					$values = Uich_L10n_Units::values( 'post', (int) $post->ID, $code );
					if ( isset( $values['f:post_title'] ) && '' !== $values['f:post_title'] ) {
						$named[ $code ] = true;
					}
				}
			}
			$base = Uich_L10n_Links_Filter::in_lang(
				Uich_L10n_Languages::default_code(),
				function () use ( $post ) {
					return get_permalink( $post );
				}
			);
			$woo  = 'product' === $post->post_type && class_exists( 'Uich_L10n_Woo_Routing' ) && is_string( $base );
			if ( $woo ) {
				// The request language's slug went into it: the original's goes back.
				$cur = Uich_L10n_Woo_Products::translated_slug_in( (int) $post->ID, Uich_L10n_Context::current() );
				if ( '' !== $cur && false !== strpos( (string) wp_parse_url( $base, PHP_URL_QUERY ), 'product=' ) ) {
					$base = add_query_arg( 'product', $post->post_name, $base ); // Plain permalinks.
				} elseif ( '' !== $cur ) {
					$base = (string) preg_replace( '#/' . preg_quote( $cur, '#' ) . '(/?)(\?|$)#', '/' . $post->post_name . '$1$2', $base );
				}
			}
			foreach ( array_keys( $out ) as $code ) {
				if ( null !== $named && ! Uich_L10n_Languages::is_default( $code ) && ! isset( $named[ $code ] ) ) {
					continue;
				}
				$link         = $woo ? Uich_L10n_Woo_Routing::product_link_in( $base, $post, $code ) : $base;
				$out[ $code ] = is_string( $link ) ? Uich_L10n_Links_Filter::url_for( $link, $code ) : '';
			}
			return $out;
		}

		/**
		 * Per secondary language: original slug => translated slug (`f:slug`) of
		 * a term and its ancestors. One query for the term (every language); its
		 * ancestors only when it has a parent.
		 *
		 * @param WP_Term  $term  Term.
		 * @param string[] $langs Language codes.
		 * @return array<string,array<string,string>>
		 */
		private static function term_slugs( WP_Term $term, array $langs ) {
			$langs = array_values( array_filter( array_map( 'strval', $langs ), array( 'Uich_L10n_Languages', 'is_secondary' ) ) );
			if ( ! $langs ) {
				return array();
			}
			$terms = array( $term );
			if ( $term->parent > 0 && is_taxonomy_hierarchical( $term->taxonomy ) ) {
				foreach ( get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' ) as $id ) {
					$t = get_term( (int) $id, $term->taxonomy );
					if ( $t instanceof WP_Term ) {
						$terms[] = $t;
					}
				}
			}
			$out = array();
			foreach ( $terms as $t ) {
				Uich_L10n_Units::prefetch_langs( 'term', (int) $t->term_id, $langs );
				foreach ( $langs as $code ) {
					$values = Uich_L10n_Units::values( 'term', (int) $t->term_id, $code );
					$slug   = isset( $values['f:slug'] ) ? sanitize_title( $values['f:slug'] ) : '';
					if ( '' !== $slug && $slug !== $t->slug ) {
						$out[ $code ][ $t->slug ] = $slug;
					}
				}
			}
			return $out;
		}

		/**
		 * A URL with path segments replaced (query and fragment kept).
		 *
		 * @param string $url URL.
		 * @param array  $map Segment => replacement.
		 * @return string
		 */
		private static function swap_segments( $url, array $map ) {
			$pos  = strcspn( $url, '?#' );
			$tail = (string) substr( $url, $pos );
			if ( ! preg_match( '#^(https?://[^/]+)(.*)$#i', (string) substr( $url, 0, $pos ), $m ) ) {
				return $url;
			}
			$segments = explode( '/', $m[2] );
			foreach ( $segments as $i => $segment ) {
				$key = strtolower( $segment ); // Encoded slugs are stored in lower case.
				if ( isset( $map[ $key ] ) ) {
					$segments[ $i ] = $map[ $key ];
				}
			}
			return $m[1] . implode( '/', $segments ) . $tail;
		}

		/**
		 * The address of page `$n` of a listing at `$url` (`$url` itself for page 1).
		 *
		 * @param string $url Listing URL.
		 * @param int    $n   Page number.
		 * @return string
		 */
		private static function paged( $url, $n ) {
			global $wp_rewrite;
			$url = (string) $url;
			if ( '' === $url || (int) $n < 2 ) {
				return $url;
			}
			if ( ! $wp_rewrite instanceof WP_Rewrite || ! $wp_rewrite->using_permalinks() || false !== strpos( $url, '?' ) ) {
				return add_query_arg( 'paged', (int) $n, $url );
			}
			return user_trailingslashit( trailingslashit( $url ) . $wp_rewrite->pagination_base . '/' . (int) $n, 'paged' );
		}

		/**
		 * Page N of a post split with <!--nextpage--> (core's form: "/slug/2/", or "&page=2").
		 *
		 * @param string $url Post URL.
		 * @param int    $n   Page.
		 * @return string
		 */
		private static function single_paged( $url, $n ) {
			global $wp_rewrite;
			if ( ! $wp_rewrite instanceof WP_Rewrite || ! $wp_rewrite->using_permalinks() || false !== strpos( (string) $url, '?' ) ) {
				return add_query_arg( 'page', (int) $n, (string) $url );
			}
			return user_trailingslashit( trailingslashit( (string) $url ) . (int) $n, 'single_paged' );
		}

		/**
		 * The URL the visitor asked for ('' outside a web request).
		 *
		 * @return string
		 */
		private static function requested_url() {
			if ( empty( $_SERVER['REQUEST_URI'] ) ) {
				return '';
			}
			// Scheme and host from the site's home URL, never from the Host header.
			$uri   = (string) wp_unslash( $_SERVER['REQUEST_URI'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only its path and query are kept, both re-encoded below.
			$path  = (string) wp_parse_url( $uri, PHP_URL_PATH );
			$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
			$home  = Uich_L10n_Links_Filter::raw_home();
			$parts = wp_parse_url( $home );
			if ( '' === $path || '/' !== $path[0] || ! is_array( $parts ) || empty( $parts['host'] ) ) {
				return '';
			}
			$origin = ( isset( $parts['scheme'] ) ? $parts['scheme'] : 'http' ) . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
			return esc_url_raw( $origin . $path . ( '' !== $query ? '?' . $query : '' ) );
		}
	}
}
