<?php
/**
 * UiChemy Multilingual: same-site links inside content stay in the request language.
 *
 * Stored content keeps the source's links byte for byte (`/pricing/`,
 * `http://site/contact/`): pages and templates are one post for every
 * language. On a secondary request, at render
 * time only, a same-site link gets the language prefix:
 *   - Composer sections (`uichemy/l10n/render_dom`, every section: pages,
 *     templates, products) after the template overlay wrote the text;
 *   - core blocks (`render_block`) with the HTML Tag Processor;
 *   - classic content (`the_content`, posts without blocks);
 *   - everything Elementor builds (`elementor/frontend/the_content`): page
 *     bodies and the header, footer and other templates printed outside them;
 *   - the navigation block (block themes' `wp_navigation`): items linking a
 *     post show its title and address in the language, term items the
 *     translated term name, custom items the prefixed URL.
 *
 * Rewritten: `a`/`area` `href` and `form` `action` that are root-relative or
 * absolute on the site's own host and path. Left alone: other hosts, `#…`,
 * `?…`, path-relative URLs (they resolve under the prefixed page anyway),
 * `mailto:`, `tel:`, `javascript:` and other schemes, files (wp-content,
 * wp-includes, wp-admin, `*.php`, `*.xml`, uploads, anything with a file
 * extension), wp-json, and URLs that already name a language.
 *
 * Language-switching links keep their address: a switcher's link to the
 * default language is unprefixed on purpose. A link is one when it carries
 * `hreflang` (the shortcode switcher, most Twig switchers), or when its URL is
 * one the provider handed to a switcher in this request for another language
 * (Uich_L10n_Front_Provider::issued()) and the link names that language (its
 * text, `lang`, or an image's alt/title/aria-label says "English", "EN",
 * "en-US"). Switcher markup is written by people, so the class is never the
 * test; the name is required so that a logo or menu link to the same address
 * (home on the front page, the page itself) is still rewritten.
 *
 * A link whose path is a published post's address in the default language
 * gets that post's address in the language (its translated slug):
 * the links of one fragment are resolved together, with one query for the
 * posts whose slug is the path's last segment (a match counts only when the
 * post's default-language permalink has the same path) and one for their
 * units, remembered for the request. Any other same-site link gets the
 * prefix only; the router answers a prefixed source path whose slug differs
 * in the language with one 301 to its address there (Uich_L10n_Overlay_Router).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Overlay_Links' ) ) {

	/**
	 * Content link overlay.
	 */
	class Uich_L10n_Overlay_Links implements Uich_L10n_Overlay {

		/**
		 * File extensions that are never pages.
		 */
		const FILES = '#\.(?:jpe?g|png|gif|webp|avif|svg|ico|bmp|tiff?|pdf|zip|gz|rar|7z|mp[34]|m4a|wav|ogg|webm|mov|avi|docx?|xlsx?|pptx?|csv|txt|xml|json|css|js|map|woff2?|ttf|otf|eot)$#i';

		/**
		 * Blocks whose own markup can carry links although they contain inner blocks.
		 */
		const CONTAINERS = array( 'core/navigation-submenu', 'core/media-text', 'core/cover', 'core/details' );

		/**
		 * Blocks whose links WordPress builds itself (get_permalink(), get_term_link(), pagination,
		 * archive links): the link filters already put them in the right language. Never rewritten.
		 */
		const GENERATED = array(
			'core/post-title',
			'core/read-more',
			'core/post-featured-image',
			'core/post-date',
			'core/post-excerpt',
			'core/post-terms',
			'core/post-author-name',
			'core/post-comments-link',
			'core/post-navigation-link',
			'core/latest-posts',
			'core/page-list',
			'core/categories',
			'core/tag-cloud',
			'core/archives',
			'core/query-pagination-next',
			'core/query-pagination-previous',
			'core/query-pagination-numbers',
			'core/comments-pagination-next',
			'core/comments-pagination-previous',
			'core/comments-pagination-numbers',
		);

		/**
		 * Blocks that print other blocks' finished output (patterns, template parts, synced
		 * patterns, post content): their parsed form has no inner blocks, but every block inside
		 * already went through render_block. Rewriting again would undo GENERATED.
		 */
		const WRAPPERS = array( 'core/pattern', 'core/template-part', 'core/block', 'core/post-content' );

		/**
		 * Paths resolved in this request: lang => normalised path => the post's
		 * address in the language (no query), or false (not a post's address).
		 *
		 * @var array<string,array<string,string|false>>
		 */
		private static $resolved = array();

		/** {@inheritDoc} */
		public function object_type() {
			return 'post';
		}

		/**
		 * {@inheritDoc}
		 *
		 * @param string $lang Language code of the request.
		 */
		public function register( $lang ) {
			add_action( 'uichemy/l10n/render_dom', array( $this, 'render_dom' ), 20, 3 );
			add_filter( 'render_block', array( $this, 'render_block' ), 20, 2 );
			add_filter( 'the_content', array( $this, 'prescan' ), 8, 1 ); // Before do_blocks (9).
			add_filter( 'the_content', array( $this, 'the_content' ), 20, 1 );
			add_filter( 'elementor/frontend/the_content', array( $this, 'elementor' ), 20, 1 );
			// Bricks renders content, header and footer outside `the_content`: their links too.
			add_filter( 'bricks/frontend/render_data', array( $this, 'elementor' ), 100, 1 );
			add_filter( 'block_core_navigation_render_inner_blocks', array( $this, 'navigation' ), 10, 1 );
		}

		/**
		 * A link in the request language ('' language = unchanged).
		 *
		 * @param string $url  URL as written.
		 * @param string $lang Language code.
		 * @return string
		 */
		public static function rewrite( $url, $lang ) {
			$url = (string) $url;
			$raw = trim( $url );
			if ( '' === $raw || '' === (string) $lang || Uich_L10n_Languages::is_default( $lang ) ) {
				return $url;
			}
			$first = $raw[0];
			if ( '#' === $first || '?' === $first ) {
				return $url;
			}
			if ( '/' !== $first ) {
				// Absolute http(s) only; any other scheme, or a path-relative URL, stays.
				if ( ! preg_match( '#^https?://#i', $raw ) ) {
					return $url;
				}
			}
			$path = (string) wp_parse_url( $raw, PHP_URL_PATH );
			$home = (string) wp_parse_url( Uich_L10n_Links_Filter::raw_home(), PHP_URL_PATH );
			$rel  = '' !== $home && 0 === strncasecmp( $path, rtrim( $home, '/' ) . '/', strlen( rtrim( $home, '/' ) ) + 1 ) ? (string) substr( $path, strlen( rtrim( $home, '/' ) ) ) : $path;
			if ( preg_match( '#^/(?:wp-json|wp-content|wp-includes|wp-admin)(?:/|$)#i', $rel ) || preg_match( self::FILES, $rel ) ) {
				return $url;
			}
			if ( ! Uich_L10n_Languages::is_default( Uich_L10n_Links_Filter::lang_of_url( $raw ) ) ) {
				return $url; // Already names a language.
			}
			$found = self::translated( $raw, $lang );
			if ( '' !== $found ) {
				return $found; // A post's address: its slug in the language, no redirect.
			}
			$out = Uich_L10n_Links_Filter::link_for( $raw, $lang );
			return $out === $raw ? $url : $out;
		}

		/**
		 * A same-site link to a published post's default-language address, in a
		 * language: the post's permalink there (translated slug and parents),
		 * with the link's query and fragment, root-relative when the link was.
		 * '' when the link is not such an address (the caller adds the prefix).
		 *
		 * @param string $url  URL as written.
		 * @param string $lang Language code.
		 * @return string
		 */
		public static function translated( $url, $lang ) {
			$raw  = trim( (string) $url );
			$path = self::candidate( $raw );
			if ( '' === $path || '' === (string) $lang || Uich_L10n_Languages::is_default( $lang ) ) {
				return '';
			}
			if ( ! isset( self::$resolved[ $lang ][ $path ] ) ) {
				self::prime( array( $raw ), $lang );
			}
			$base = isset( self::$resolved[ $lang ][ $path ] ) ? self::$resolved[ $lang ][ $path ] : false;
			if ( ! is_string( $base ) || '' === $base ) {
				return '';
			}
			if ( '/' === $raw[0] ) {
				$base = (string) wp_parse_url( $base, PHP_URL_PATH ); // Root-relative stays root-relative.
				$base = '' === $base ? '/' : $base;
			}
			return $base . (string) substr( $raw, strcspn( $raw, '?#' ) );
		}

		/**
		 * Resolve many links at once (one query for the posts with a slug in the
		 * language, one for their units): what translated() then reads from the
		 * request memo. A post whose own and parent slugs are untranslated keeps
		 * the prefix-only link (same address).
		 *
		 * @param string[] $urls URLs as written.
		 * @param string   $lang Language code.
		 * @return void
		 */
		public static function prime( array $urls, $lang ) {
			global $wpdb;
			$lang = (string) $lang;
			if ( '' === $lang || Uich_L10n_Languages::is_default( $lang ) ) {
				return;
			}
			$want = array(); // Normalised path => post_name it may be.
			foreach ( $urls as $url ) {
				$path = self::candidate( trim( (string) $url ) );
				if ( '' === $path || isset( self::$resolved[ $lang ][ $path ] ) ) {
					continue;
				}
				self::$resolved[ $lang ][ $path ] = false;
				$slug                             = (string) substr( $path, (int) strrpos( $path, '/' ) + 1 );
				if ( '' !== $slug ) {
					$want[ $path ] = strtolower( rawurlencode( $slug ) );
				}
			}
			$types = self::addressed_types();
			if ( ! $want || ! $types ) {
				return;
			}
			// Posts this request already knows (the page itself, its menus' pages: units loaded, post in
			// the cache) are resolved without the query (breadcrumbs, a template's link
			// to the post, content links to pages the menu listed).
			$known = Uich_L10n_Overlay_Posts::loaded_ids( $lang );
			$self  = get_queried_object();
			if ( $self instanceof WP_Post ) {
				$known[] = (int) $self->ID;
			}
			$default = Uich_L10n_Languages::default_code();
			$hits    = array(); // Path => post ID.
			foreach ( array_unique( $known ) as $id ) {
				$post = wp_cache_get( (int) $id, 'posts' );
				if ( ! is_object( $post ) || 'publish' !== $post->post_status || ! in_array( $post->post_type, $types, true ) || ! in_array( strtolower( rawurlencode( (string) $post->post_name ) ), $want, true ) ) {
					continue;
				}
				$source = self::norm_path( (string) wp_parse_url( Uich_L10n_Links_Filter::permalink_in( (int) $id, $default ), PHP_URL_PATH ) );
				if ( isset( $want[ $source ] ) ) {
					$hits[ $source ] = (int) $id;
				}
			}
			if ( $hits ) {
				Uich_L10n_Units::prefetch( 'post', array_values( $hits ), $lang ); // No query when the memo has them.
				foreach ( $hits as $source => $id ) {
					$target = Uich_L10n_Links_Filter::permalink_in( $id, $lang, true );
					$target = (string) substr( $target, 0, strcspn( $target, '?#' ) );
					if ( '' !== $target ) {
						self::$resolved[ $lang ][ $source ] = $target;
					}
					unset( $want[ $source ] );
				}
			}
			if ( ! $want ) {
				return;
			}
			$names  = array_values( array_unique( $want ) );
			$in_n   = implode( ',', array_fill( 0, count( $names ), '%s' ) );
			$in_t   = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			$in_s   = implode( ',', array_fill( 0, count( Uich_L10n_Units::VISIBLE ), '%s' ) );
			$table  = Uich_L10n_Schema::units_table();
			$params = array_merge( $names, $types, array( $lang ), Uich_L10n_Units::VISIBLE, array( $lang ), Uich_L10n_Units::VISIBLE );
			// Only posts whose address changes in the language (a slug of its own or of its parent there);
			// the others keep the prefix-only link, so a menu of untranslated pages costs one query.
			// Two equality probes on the units' `unit` key (object_type, object_id, lang, ukey), one row
			// each: `object_id IN ( p.ID, p.post_parent )` could not use that key and read the language's
			// units by `lang_state` instead, about 46k rows per link on 5k posts.
			$own = "SELECT 1 FROM {$table} u WHERE u.object_type = 'post' AND u.object_id = p.ID AND u.lang = %s AND u.ukey = 'f:slug' AND u.state IN ({$in_s}) AND u.value <> ''";
			$up  = "SELECT 1 FROM {$table} a WHERE a.object_type = 'post' AND a.object_id = p.post_parent AND a.lang = %s AND a.ukey = 'f:slug' AND a.state IN ({$in_s}) AND a.value <> ''";
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Tables from $wpdb / the schema; one placeholder per value.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT p.* FROM {$wpdb->posts} p WHERE p.post_name IN ({$in_n}) AND p.post_type IN ({$in_t}) AND p.post_status = 'publish' AND ( EXISTS ( {$own} ) OR ( p.post_parent > 0 AND EXISTS ( {$up} ) ) ) ORDER BY p.ID", $params ) );
			if ( ! is_array( $rows ) || ! $rows ) {
				return;
			}
			update_post_cache( $rows );
			$ids = array_map( 'intval', wp_list_pluck( $rows, 'ID' ) );
			Uich_L10n_Overlay_Posts::load( $ids, $lang ); // The slug units get_permalink() reads.
			Uich_L10n_Units::prefetch( 'post', $ids, $lang ); // Read by the slug filter; no query once load() primed it.
			$default = Uich_L10n_Languages::default_code();
			foreach ( $ids as $id ) {
				$source = self::norm_path( (string) wp_parse_url( Uich_L10n_Links_Filter::permalink_in( $id, $default ), PHP_URL_PATH ) );
				// Only the post whose default address is the link's path (parent pages, date or category bases).
				if ( ! isset( $want[ $source ] ) || false !== self::$resolved[ $lang ][ $source ] ) {
					continue;
				}
				$target = Uich_L10n_Links_Filter::permalink_in( $id, $lang, true );
				$target = (string) substr( $target, 0, strcspn( $target, '?#' ) );
				if ( '' !== $target ) {
					self::$resolved[ $lang ][ $source ] = $target;
				}
			}
		}

		/**
		 * The normalised path of a same-site link that may be a post's address
		 * (pretty permalinks, not a file, not wp-*, no language prefix), or ''.
		 *
		 * @param string $raw URL.
		 * @return string
		 */
		private static function candidate( $raw ) {
			if ( '' === $raw || ( '/' !== $raw[0] && ! preg_match( '#^https?://#i', $raw ) ) || '' === self::url_key( $raw ) || ! Uich_L10n_Links_Filter::addresses() ) {
				return '';
			}
			$path = self::norm_path( (string) wp_parse_url( $raw, PHP_URL_PATH ) );
			$home = self::norm_path( (string) wp_parse_url( Uich_L10n_Links_Filter::raw_home(), PHP_URL_PATH ) );
			$rel  = '' !== $home && 0 === strpos( $path . '/', $home . '/' ) ? (string) substr( $path, strlen( $home ) ) : $path;
			if ( '' === $rel || preg_match( '#^/(?:wp-json|wp-content|wp-includes|wp-admin|index\.php)(?:/|$)#', $rel ) || preg_match( self::FILES, $rel ) || preg_match( '#\.php$#', $rel ) ) {
				return '';
			}
			if ( Uich_L10n_Links_Filter::excluded( $rel ) ) {
				return ''; // An excluded address keeps its link as written.
			}
			if ( ! Uich_L10n_Languages::is_default( Uich_L10n_Links_Filter::lang_of_url( $raw ) ) ) {
				return '';
			}
			return $path;
		}

		/**
		 * A path for comparison: decoded, lower case, no trailing slash.
		 *
		 * @param string $path Path.
		 * @return string
		 */
		private static function norm_path( $path ) {
			return untrailingslashit( self::lower( rawurldecode( (string) $path ) ) );
		}

		/**
		 * Post types with an address of their own in a language (pages, posts,
		 * CPTs; WooCommerce products).
		 *
		 * @return string[]
		 */
		private static function addressed_types() {
			$types = Uich_L10n_Languages::post_types();
			if ( in_array( 'product', Uich_L10n_Languages::overlay_post_types(), true ) ) {
				$types[] = 'product';
			}
			return array_values( array_unique( $types ) );
		}

		/**
		 * Test seam: forget the request memo.
		 *
		 * @return void
		 */
		public static function reset() {
			self::$resolved = array();
		}

		/**
		 * A URL reduced for comparison: path (no trailing slash) and query of a
		 * root-relative URL or of an absolute one on the site's host; '' for
		 * anything else.
		 *
		 * @param string $url URL.
		 * @return string
		 */
		public static function url_key( $url ) {
			$raw = trim( html_entity_decode( (string) $url, ENT_QUOTES, 'UTF-8' ) );
			if ( '' === $raw || ( '/' !== $raw[0] && ! preg_match( '#^https?://#i', $raw ) ) || 0 === strpos( $raw, '//' ) ) {
				return '';
			}
			$parts = wp_parse_url( $raw );
			if ( ! is_array( $parts ) ) {
				return '';
			}
			if ( isset( $parts['host'] ) ) {
				$home = wp_parse_url( Uich_L10n_Links_Filter::raw_home() );
				$host = is_array( $home ) && isset( $home['host'] ) ? strtolower( (string) $home['host'] ) . ( isset( $home['port'] ) ? ':' . (int) $home['port'] : '' ) : '';
				if ( strtolower( (string) $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' ) !== $host ) {
					return '';
				}
			}
			$path = isset( $parts['path'] ) ? untrailingslashit( (string) $parts['path'] ) : '';
			return ( '' === $path ? '/' : $path ) . ( isset( $parts['query'] ) && '' !== $parts['query'] ? '?' . $parts['query'] : '' );
		}

		/**
		 * Whether a link switches language (its address must stay as it is).
		 *
		 * @param string          $url      The link's URL.
		 * @param bool            $hreflang The link carries `hreflang`.
		 * @param string|string[] $label    What the link says: text, `lang`, image alt/title/aria-label (one string per source).
		 * @param string          $lang     Request language.
		 * @return bool
		 */
		public static function switches_language( $url, $hreflang, $label, $lang ) {
			return $hreflang || null !== self::switcher_item( $url, $label, $lang );
		}

		/**
		 * The language a switcher link without `hreflang` goes to: its URL is one
		 * a switcher was given in this request for another language, and one of
		 * its labels is nothing but that language's name, code or locale (or a few
		 * of those: "English EN"). A label that only contains one among other
		 * words ("Retour en haut", "Acme English School") does not count.
		 *
		 * @param string          $url   The link's URL.
		 * @param string|string[] $label Labels.
		 * @param string          $lang  Request language.
		 * @return array|null { code, name, locale }
		 */
		public static function switcher_item( $url, $label, $lang ) {
			if ( ! class_exists( 'Uich_L10n_Front_Provider' ) ) {
				return null;
			}
			$key = self::url_key( $url );
			if ( '' === $key ) {
				return null;
			}
			$items = Uich_L10n_Front_Provider::issued( $key );
			if ( ! $items ) {
				return null;
			}
			$labels = array();
			foreach ( (array) $label as $one ) {
				$one = self::words( (string) $one );
				if ( '' !== $one ) {
					$labels[] = $one;
				}
			}
			if ( ! $labels ) {
				return null;
			}
			foreach ( $items as $item ) {
				if ( (string) $item['code'] === (string) $lang ) {
					continue;
				}
				$names = array( $item['code'], $item['locale'], Uich_L10n_Locale::bcp47( (string) $item['locale'] ) );
				$name  = trim( (string) $item['name'] );
				if ( '' !== $name ) {
					$names[] = $name;
					$first   = preg_split( '/[\s(]+/u', $name );
					$names[] = is_array( $first ) && isset( $first[0] ) ? $first[0] : '';
				}
				$names = array_values( array_unique( array_filter( array_map( array( __CLASS__, 'words' ), $names ), 'strlen' ) ) );
				foreach ( $labels as $one ) {
					if ( in_array( $one, $names, true ) ) {
						return $item;
					}
					$tokens = preg_split( '/\s+/u', $one );
					if ( is_array( $tokens ) && count( $tokens ) > 1 && ! array_diff( $tokens, $names ) ) {
						return $item;
					}
				}
			}
			return null;
		}

		/**
		 * A label reduced for comparison: lower case, letters, digits, `-` and
		 * `_` kept, anything else (flags, punctuation) a space, spaces collapsed.
		 *
		 * @param string $text Text.
		 * @return string
		 */
		private static function words( $text ) {
			$text = (string) preg_replace( '/[^\p{L}\p{N}_\-]+/u', ' ', self::lower( (string) $text ) );
			return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		}

		/**
		 * Lower case, multibyte when available.
		 *
		 * @param string $text Text.
		 * @return string
		 */
		private static function lower( $text ) {
			return function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $text, 'UTF-8' ) : strtolower( (string) $text );
		}

		/**
		 * What a DOM link says about itself (text, `lang`, images' alt/title/aria-label).
		 *
		 * @param DOMElement $el Link.
		 * @return string[]
		 */
		private static function dom_label( DOMElement $el ) {
			$text = $el->textContent; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property.
			$out  = array( $text, $el->getAttribute( 'lang' ), $el->getAttribute( 'title' ), $el->getAttribute( 'aria-label' ) );
			foreach ( $el->getElementsByTagName( 'img' ) as $img ) {
				if ( $img instanceof DOMElement ) {
					$out[] = $img->getAttribute( 'alt' );
					$out[] = $img->getAttribute( 'title' );
				}
			}
			return array_values( array_filter( array_map( 'trim', $out ), 'strlen' ) );
		}

		/**
		 * `uichemy/l10n/render_dom` (20, after the template overlay).
		 *
		 * @param DOMDocument $dom         Section DOM.
		 * @param string      $uid         Section uid.
		 * @param int         $template_id Template rendering now.
		 * @return void
		 */
		public function render_dom( $dom, $uid = '', $template_id = 0 ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || ! $dom instanceof DOMDocument ) {
				return;
			}
			$links = array(
				'a'    => 'href',
				'area' => 'href',
				'form' => 'action',
			);
			$urls  = array();
			foreach ( $links as $tag => $attr ) {
				foreach ( $dom->getElementsByTagName( $tag ) as $el ) {
					if ( $el instanceof DOMElement && $el->hasAttribute( $attr ) ) {
						$urls[] = $el->getAttribute( $attr );
					}
				}
			}
			self::prime( $urls, $lang ); // Every link of the section resolved at once.
			foreach ( $links as $tag => $attr ) {
				foreach ( $dom->getElementsByTagName( $tag ) as $el ) {
					if ( ! $el instanceof DOMElement || ! $el->hasAttribute( $attr ) ) {
						continue;
					}
					$old = $el->getAttribute( $attr );
					if ( 'form' !== $tag ) {
						if ( $el->hasAttribute( 'hreflang' ) ) {
							continue;
						}
						$item = self::switcher_item( $old, self::dom_label( $el ), $lang );
						if ( null !== $item ) {
							// Marked, so later passes over the same HTML (the_content, containers) keep it too.
							$el->setAttribute( 'hreflang', '' !== (string) $item['locale'] ? Uich_L10n_Locale::bcp47( (string) $item['locale'] ) : (string) $item['code'] );
							continue;
						}
					}
					$new = self::rewrite( $old, $lang );
					if ( $new !== $old ) {
						$el->setAttribute( $attr, $new );
					}
				}
			}
		}

		/**
		 * `render_block`: core blocks without inner blocks (and a few containers).
		 *
		 * @param string $content Block HTML.
		 * @param array  $block   Parsed block.
		 * @return string
		 */
		public function render_block( $content, $block = array() ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || ! is_string( $content ) || '' === $content || ! is_array( $block ) ) {
				return $content;
			}
			$name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
			// Composer blocks went through render_dom; containers' children were rewritten already.
			if ( '' === $name || 0 === strpos( $name, 'uichemy/' ) || in_array( $name, self::GENERATED, true ) || in_array( $name, self::WRAPPERS, true ) || ( ! empty( $block['innerBlocks'] ) && ! in_array( $name, self::CONTAINERS, true ) ) ) {
				return $content;
			}
			return self::html( $content, $lang );
		}

		/**
		 * `the_content` (20): classic content (no blocks).
		 *
		 * @param string $content Content.
		 * @return string
		 */
		public function the_content( $content ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || ! is_string( $content ) || '' === $content ) {
				return $content;
			}
			$post = get_post();
			if ( ! $post || has_blocks( $post->post_content ) ) {
				return $content;
			}
			return self::html( $content, $lang );
		}

		/**
		 * `the_content` (8, before blocks render): resolve every link of the content
		 * and of the synced patterns it embeds in one query, so the blocks' own
		 * passes (render_block, one per block) find them in the request memo
		 * (a post with links in four blocks cost four queries).
		 *
		 * @param string $content Raw content.
		 * @return string Unchanged.
		 */
		public function prescan( $content ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || ! is_string( $content ) || ( false === stripos( $content, 'href' ) && false === strpos( $content, '"ref":' ) ) ) {
				return $content;
			}
			$html = $content;
			if ( preg_match_all( '/<!--\s+wp:block\s+\{[^}]*"ref":(\d+)/', $content, $m ) ) {
				$refs = array_slice( array_values( array_unique( array_map( 'intval', $m[1] ) ) ), 0, 20 );
				_prime_post_caches( $refs, false, false ); // The pattern blocks read them next anyway.
				Uich_L10n_Overlay_Posts::queue( $refs, array( $lang ) ); // Their units ride on the next units read.
				foreach ( $refs as $ref ) {
					$block = get_post( $ref );
					if ( $block instanceof WP_Post && 'wp_block' === $block->post_type ) {
						$html .= $block->post_content;
					}
				}
			}
			if ( preg_match_all( '/\b(?:href|action)\s*=\s*(["\'])(.*?)\1/i', $html, $m ) ) {
				self::prime( array_slice( array_values( array_unique( $m[2] ) ), 0, 500 ), $lang );
			}
			return $content;
		}

		/**
		 * `elementor/frontend/the_content` (20) and `bricks/frontend/render_data` (100): everything
		 * Elementor or Bricks builds, headers, footers
		 * and other templates printed outside the_content included (theme builder locations,
		 * header builders of add-ons, `[elementor-template]`), so their menu and button links
		 * get the language's address too. A page body is passed again by
		 * the_content(); a link already in the language is left as it is.
		 *
		 * @param string $content Built HTML.
		 * @return string
		 */
		public function elementor( $content ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || ! is_string( $content ) || '' === $content ) {
				return $content;
			}
			return self::html( $content, $lang );
		}

		/**
		 * Rewrite the links of an HTML fragment.
		 *
		 * @param string $html HTML.
		 * @param string $lang Language code.
		 * @return string
		 */
		public static function html( $html, $lang ) {
			if ( false === stripos( $html, 'href' ) && false === stripos( $html, 'action' ) ) {
				return $html;
			}
			$urls = array();
			$scan = new WP_HTML_Tag_Processor( $html );
			while ( $scan->next_tag() ) {
				$tag   = $scan->get_tag();
				$value = 'FORM' === $tag ? $scan->get_attribute( 'action' ) : ( 'A' === $tag || 'AREA' === $tag ? $scan->get_attribute( 'href' ) : null );
				if ( is_string( $value ) ) {
					$urls[] = $value;
				}
			}
			self::prime( $urls, $lang ); // Every link of the fragment resolved at once.
			$tags    = new WP_HTML_Tag_Processor( $html );
			$changed = false;
			while ( $tags->next_tag() ) {
				$tag  = $tags->get_tag();
				$attr = 'FORM' === $tag ? 'action' : ( 'A' === $tag || 'AREA' === $tag ? 'href' : '' );
				if ( '' === $attr ) {
					continue;
				}
				$old = $tags->get_attribute( $attr );
				if ( ! is_string( $old ) ) {
					continue;
				}
				if ( 'FORM' !== $tag ) {
					// No text here (a tag scanner): `hreflang`, or a switcher URL whose link names its language in attributes.
					$label = array( (string) $tags->get_attribute( 'lang' ), (string) $tags->get_attribute( 'title' ), (string) $tags->get_attribute( 'aria-label' ) );
					if ( self::switches_language( $old, null !== $tags->get_attribute( 'hreflang' ), $label, $lang ) ) {
						continue;
					}
				}
				$new = self::rewrite( $old, $lang );
				if ( $new !== $old ) {
					$tags->set_attribute( $attr, $new );
					$changed = true;
				}
			}
			return $changed ? $tags->get_updated_html() : $html;
		}

		/**
		 * `block_core_navigation_render_inner_blocks`: navigation items in the
		 * request language. Loads the units of the linked posts in one query.
		 *
		 * @param WP_Block_List|array $blocks Inner blocks.
		 * @return WP_Block_List|array
		 */
		public function navigation( $blocks ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || ( ! $blocks instanceof WP_Block_List && ! is_array( $blocks ) ) ) {
				return $blocks;
			}
			$items = array();
			self::collect( $blocks, $items );
			if ( ! $items ) {
				return $blocks;
			}
			$ids  = array();
			$urls = array();
			foreach ( $items as $block ) {
				$kind = isset( $block->attributes['kind'] ) ? (string) $block->attributes['kind'] : '';
				if ( 'post-type' === $kind && ! empty( $block->attributes['id'] ) ) {
					$ids[] = (int) $block->attributes['id'];
				} elseif ( 'taxonomy' !== $kind && isset( $block->attributes['url'] ) && is_string( $block->attributes['url'] ) ) {
					$urls[] = $block->attributes['url'];
				}
			}
			Uich_L10n_Overlay_Posts::load( $ids, $lang ); // Labels and links read the units: one query.
			self::prime( $urls, $lang ); // Custom links to a post's address.
			foreach ( $items as $block ) {
				self::item( $block, $lang );
			}
			return $blocks;
		}

		/**
		 * Navigation link and submenu blocks, depth first.
		 *
		 * @param iterable $blocks Blocks.
		 * @param array    $out    Collected blocks.
		 * @return void
		 */
		private static function collect( $blocks, array &$out ) {
			foreach ( $blocks as $block ) {
				if ( ! $block instanceof WP_Block ) {
					continue;
				}
				if ( in_array( $block->name, array( 'core/navigation-link', 'core/navigation-submenu' ), true ) ) {
					$out[] = $block;
				}
				if ( $block->inner_blocks ) {
					self::collect( $block->inner_blocks, $out );
				}
			}
		}

		/**
		 * One navigation item in a language.
		 *
		 * @param WP_Block $block Navigation link or submenu.
		 * @param string   $lang  Language code.
		 * @return void
		 */
		private static function item( WP_Block $block, $lang ) {
			$attrs = $block->attributes;
			$kind  = isset( $attrs['kind'] ) ? (string) $attrs['kind'] : '';
			$id    = isset( $attrs['id'] ) ? (int) $attrs['id'] : 0;
			if ( 'post-type' === $kind && $id > 0 && Uich_L10n_Overlay_Posts::is_overlay( $id ) ) {
				$title = Uich_L10n_Overlay_Posts::unit( $id, 'f:post_title', $lang );
				if ( null !== $title ) {
					$source = get_post( $id );
					// A label the author typed differently from the title stays as typed.
					if ( $source && isset( $attrs['label'] ) && wp_strip_all_tags( (string) $attrs['label'] ) === $source->post_title ) {
						$attrs['label'] = $title;
					}
				}
				$link = get_permalink( $id ); // Its address in the request language.
				if ( is_string( $link ) && '' !== $link ) {
					$attrs['url'] = $link;
				}
			} elseif ( 'taxonomy' === $kind && $id > 0 ) {
				$raw  = WP_Term::get_instance( $id ); // Without the term overlay: the stored name.
				$term = get_term( $id );
				if ( $term instanceof WP_Term && $raw instanceof WP_Term && isset( $attrs['label'] ) && wp_strip_all_tags( (string) $attrs['label'] ) === $raw->name ) {
					$attrs['label'] = $term->name;
				}
				if ( $term instanceof WP_Term ) {
					$link = get_term_link( $term );
					if ( is_string( $link ) ) {
						$attrs['url'] = $link;
					}
				}
			} elseif ( isset( $attrs['url'] ) && is_string( $attrs['url'] ) ) {
				$attrs['url'] = self::rewrite( $attrs['url'], $lang );
			}
			if ( $attrs !== $block->attributes ) {
				$block->attributes            = $attrs;
				$block->parsed_block['attrs'] = array_merge( isset( $block->parsed_block['attrs'] ) ? (array) $block->parsed_block['attrs'] : array(), array_intersect_key( $attrs, array_flip( array( 'label', 'url' ) ) ) );
			}
		}
	}
}
