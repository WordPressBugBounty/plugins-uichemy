<?php
/**
 * UiChemy Multilingual, WooCommerce lane (L4): shop pages, product URLs, search.
 *
 * - WooCommerce pages (shop, cart, checkout, my account, terms) are one page
 *   for every language: `woocommerce_get_{page}_page_id` answers the page itself
 *   and primes every Woo page's post and meta in one query; their addresses carry
 *   the language's slugs (Uich_L10n_Overlay_Router); the product archive link is
 *   kept as core builds it.
 * - Product URLs use the translated slug (f:slug); `request` maps it back.
 * - Product searches also match the translated name, short description and
 *   description.
 *
 * Registered on the first secondary-language moment of a request.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Woo_Routing' ) ) {

	/**
	 * Routing for the Woo lane.
	 */
	final class Uich_L10n_Woo_Routing {

		/**
		 * WooCommerce page options (their units are read together).
		 */
		const PAGES = array( 'shop', 'cart', 'checkout', 'myaccount', 'terms' );

		/**
		 * Page options WooCommerce primes on every front-end request (the same
		 * list, so its own priming finds them cached).
		 */
		const PAGE_OPTIONS = array( 'cart', 'checkout', 'coming_soon', 'myaccount', 'shop', 'terms' );

		/**
		 * Filters added?
		 *
		 * @var bool
		 */
		private $registered = false;

		/**
		 * Product meta: translated slugs per language, current and earlier ones
		 * (`{code: {cur: slug, old: [slug, …]}}`), so an old URL redirects.
		 */
		const SLUGS_META = '_uich_l10n_slugs';

		/**
		 * Earlier slugs kept per language.
		 */
		const SLUGS_MAX = 10;

		/**
		 * Most unit rows source_slug() reads in its one query (every visible unit of
		 * each candidate and its variations); more falls back to the slugs alone.
		 */
		const SLUG_ROWS = 500;

		/**
		 * Product slug as requested (sanitised), before the source slug replaced it.
		 *
		 * @var string
		 */
		private $requested = '';

		/**
		 * Set while units_changed() writes a de-duplicated slug back (its own
		 * flush() fires units_changed again).
		 *
		 * @var bool
		 */
		private $deduping = false;

		/**
		 * Add the filters (once per request).
		 *
		 * @param string $lang Language of the request.
		 * @return void
		 */
		public function register( $lang ) {
			if ( $this->registered ) {
				return;
			}
			$this->registered = true;

			foreach ( self::PAGES as $page ) {
				add_filter( 'woocommerce_get_' . $page . '_page_id', array( $this, 'page_id_' . $page ), 20, 1 );
			}
			add_filter( 'post_type_archive_link', array( $this, 'archive_link' ), 20, 2 );
			add_filter( 'request', array( $this, 'request' ), 20, 1 );
			add_filter( 'posts_search', array( $this, 'search' ), 20, 2 );
			add_action( 'template_redirect', array( $this, 'redirect' ), -1 ); // Before the SEO module's redirects (0): one hop.
		}

		/**
		 * Shop page ID.
		 *
		 * @param int $id Page ID.
		 * @return int
		 */
		public function page_id_shop( $id ) {
			return doing_action( 'init' ) ? $id : $this->page_id( $id );
		}

		/**
		 * Cart page ID.
		 *
		 * @param int $id Page ID.
		 * @return int
		 */
		public function page_id_cart( $id ) {
			return $this->page_id( $id );
		}

		/**
		 * Checkout page ID.
		 *
		 * @param int $id Page ID.
		 * @return int
		 */
		public function page_id_checkout( $id ) {
			return $this->page_id( $id );
		}

		/**
		 * My account page ID.
		 *
		 * @param int $id Page ID.
		 * @return int
		 */
		public function page_id_myaccount( $id ) {
			return $this->page_id( $id );
		}

		/**
		 * Terms page ID.
		 *
		 * @param int $id Page ID.
		 * @return int
		 */
		public function page_id_terms( $id ) {
			return $this->page_id( $id );
		}

		/**
		 * A Woo page in the request language: the page itself (one page for every
		 * language). The first call primes every Woo page's post and meta in one
		 * query (WooCommerce and the theme read them next), and records -1 as no
		 * post (WooCommerce primes -1 for an unset page). Their units are read
		 * with the main query's (Uich_L10n_Overlay_Posts::prefetch_posts()).
		 *
		 * @param mixed $id Page ID from the option.
		 * @return mixed
		 */
		private function page_id( $id ) {
			if ( Uich_L10n_Context::is_default() || (int) $id <= 0 || $this->primed ) {
				return $id;
			}
			$this->primed = true;
			$this->prime_pages( (int) $id );
			return $id;
		}

		/**
		 * Whether page_id() primed the Woo pages.
		 *
		 * @var bool
		 */
		private $primed = false;

		/**
		 * Prime the Woo pages' posts and meta in one query (UNION ALL: a post row
		 * once, its meta rows with empty post columns), as update_post_cache() and
		 * update_meta_cache() would store them.
		 *
		 * @param int $id Page asked for.
		 * @return void
		 */
		private function prime_pages( $id ) {
			global $wpdb;
			$names = array();
			foreach ( self::PAGE_OPTIONS as $page ) {
				$names[] = 'woocommerce_' . $page . '_page_id';
			}
			if ( function_exists( 'wp_prime_option_caches' ) ) {
				wp_prime_option_caches( $names ); // WooCommerce primes them on every front-end request anyway.
			}
			$ids = array( (int) $id );
			foreach ( $names as $name ) {
				$ids[] = (int) get_option( $name );
			}
			$want = array();
			foreach ( array_unique( array_filter( $ids ) ) as $pid ) {
				if ( false === wp_cache_get( $pid, 'posts' ) || false === wp_cache_get( $pid, 'post_meta' ) ) {
					$want[] = (int) $pid;
				}
			}
			if ( false === wp_cache_get( -1, 'posts' ) ) {
				wp_cache_add( -1, 0, 'posts' ); // No post has an ID below 1: WooCommerce's prime of -1 reads nothing.
			}
			if ( ! $want ) {
				return;
			}
			$in   = implode( ',', array_fill( 0, count( $want ), '%d' ) );
			$none = "LEFT JOIN {$wpdb->posts} x ON ( x.ID = -1 )";
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tables from $wpdb; one %d per ID in $in.
					"SELECT p.*, p.ID AS uich_l10n_pid, NULL AS uich_l10n_mi, NULL AS uich_l10n_mk, NULL AS uich_l10n_mv FROM {$wpdb->posts} p WHERE p.ID IN ({$in})
					 UNION ALL SELECT x.*, pm.post_id, pm.meta_id, pm.meta_key, pm.meta_value FROM {$wpdb->postmeta} pm {$none} WHERE pm.post_id IN ({$in})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					array_merge( $want, $want )
				),
				ARRAY_A
			);
			$posts = array();
			$found = array();
			foreach ( (array) $rows as $row ) {
				$pid = (int) $row['uich_l10n_pid'];
				if ( null !== $row['uich_l10n_mi'] ) {
					$found[ $pid ][ (int) $row['uich_l10n_mi'] ] = array( (string) $row['uich_l10n_mk'], $row['uich_l10n_mv'] );
				} elseif ( ! isset( $posts[ $pid ] ) ) {
					unset( $row['uich_l10n_pid'], $row['uich_l10n_mi'], $row['uich_l10n_mk'], $row['uich_l10n_mv'] );
					$posts[ $pid ] = sanitize_post( (object) $row, 'raw' );
				}
			}
			foreach ( $posts as $pid => $post ) {
				if ( false === wp_cache_get( $pid, 'posts' ) ) {
					wp_cache_add( $pid, $post, 'posts' );
				}
				$meta = array();
				$list = isset( $found[ $pid ] ) ? $found[ $pid ] : array();
				ksort( $list ); // Each key's values in meta_id order, as update_meta_cache().
				foreach ( $list as $pair ) {
					$meta[ $pair[0] ][] = $pair[1];
				}
				if ( false === wp_cache_get( $pid, 'post_meta' ) ) {
					wp_cache_add( $pid, $meta, 'post_meta' );
				}
			}
		}


		/**
		 * Product permalink with the translated slug.
		 *
		 * @param string  $link      Permalink.
		 * @param WP_Post $post      Post.
		 * @param bool    $leavename Keep the %product% tag.
		 * @return string
		 */
		public function product_link( $link, $post, $leavename = false ) {
			// The language links are built for now: the request's, or another one's
			// (Uich_L10n_Links_Filter::permalink_in(), e.g. a page-cache purge from wp-admin).
			$lang = class_exists( 'Uich_L10n_Links_Filter' ) ? (string) Uich_L10n_Links_Filter::lang() : (string) Uich_L10n_Context::current();
			if ( $leavename || '' === $lang || Uich_L10n_Languages::is_default( $lang ) ) {
				return $link;
			}
			return self::product_link_in( $link, $post, $lang );
		}

		/**
		 * A product permalink with its slug in a given language (the original
		 * slug in the default language, or when it has no translation).
		 *
		 * @param string  $link Permalink with the original slug.
		 * @param WP_Post $post Product.
		 * @param string  $lang Language code.
		 * @return string
		 */
		public static function product_link_in( $link, $post, $lang ) {
			if ( ! $post instanceof WP_Post || 'product' !== $post->post_type || '' === $post->post_name ) {
				return $link;
			}
			$slug = Uich_L10n_Woo_Products::translated_slug_in( $post->ID, (string) $lang );
			if ( '' === $slug || $slug === $post->post_name ) {
				return $link;
			}
			$query = (string) wp_parse_url( $link, PHP_URL_QUERY );
			if ( '' !== $query && false !== strpos( $query, 'product=' ) ) {
				return add_query_arg( 'product', rawurlencode( $slug ), $link );
			}
			$needle = '/' . $post->post_name;
			$at     = strrpos( $link, $needle . '/' );
			if ( false === $at && substr( $link, -strlen( $needle ) ) === $needle ) {
				$at = strlen( $link ) - strlen( $needle );
			}
			if ( false === $at ) {
				return $link;
			}
			return substr( $link, 0, $at ) . '/' . $slug . substr( $link, $at + strlen( $needle ) );
		}

		/**
		 * The product archive link: the Shop page's address in the language when the
		 * archive lives at that page's path (WooCommerce's has_archive) and the page
		 * has a translated slug; otherwise the link core built (already in the
		 * language through the link filter).
		 *
		 * @param string $link      Link.
		 * @param string $post_type Post type.
		 * @return string
		 */
		public function archive_link( $link, $post_type ) {
			if ( 'product' !== $post_type ) {
				return $link;
			}
			$lang = (string) ( class_exists( 'Uich_L10n_Links_Filter' ) ? Uich_L10n_Links_Filter::lang() : Uich_L10n_Context::current() );
			if ( '' === $lang || Uich_L10n_Languages::is_default( $lang ) ) {
				return $link;
			}
			$key = $lang . '|' . $link;
			if ( ! isset( $this->archive_links[ $key ] ) ) {
				$shop                        = $this->shop_archive_page();
				$this->archive_links[ $key ] = $shop > 0 && '' !== Uich_L10n_Overlay_Router::slug_in( $shop, $lang )
					? (string) Uich_L10n_Overlay_Router::link( $link, $shop, $lang )
					: (string) $link;
			}
			return $this->archive_links[ $key ];
		}

		/**
		 * The `archive_link()` results this request: "lang|link" => link (menus and
		 * breadcrumbs ask for it many times).
		 *
		 * @var array<string,string>
		 */
		private $archive_links = array();

		/**
		 * The Shop page when the product archive lives at its path (not the front
		 * page: WooCommerce shows the archive there itself), 0 otherwise.
		 *
		 * @return int
		 */
		private function shop_archive_page() {
			$shop = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'shop' ) : 0;
			if ( $shop <= 0 || ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $shop ) ) {
				return 0;
			}
			$post = Uich_L10n_Overlay_Posts::known_post( $shop ); // The request's memo: a third party may empty the runtime cache.
			$type = get_post_type_object( 'product' );
			$uri  = $post instanceof WP_Post ? (string) get_page_uri( $post ) : '';
			if ( ! $type || '' === $uri || ! is_string( $type->has_archive ) || trim( urldecode( $type->has_archive ), '/' ) !== urldecode( $uri ) ) {
				return 0;
			}
			return $shop;
		}

		/**
		 * Resolve translated product slugs.
		 *
		 * @param array $vars Query vars.
		 * @return array
		 */
		public function request( $vars ) {
			if ( Uich_L10n_Context::is_default() || ! is_array( $vars ) ) {
				return $vars;
			}

			if ( isset( $vars['product'] ) && is_string( $vars['product'] ) && '' !== $vars['product'] ) {
				$this->requested = sanitize_title( rawurldecode( $vars['product'] ) );
				$source          = $this->source_slug( $vars['product'] );
				if ( '' !== $source ) {
					if ( isset( $vars['name'] ) && $vars['name'] === $vars['product'] ) {
						$vars['name'] = $source;
					}
					$vars['product'] = $source;
				}
				return $vars;
			}

			// The Shop page's translated path resolves (Uich_L10n_Overlay_Router) to the
			// page; core serves the product archive at the page's own path, so the
			// translated one shows the archive too.
			if ( isset( $vars['pagename'] ) && is_string( $vars['pagename'] ) && '' !== $vars['pagename'] ) {
				$shop = $this->shop_archive_page();
				if ( $shop > 0 && trim( urldecode( $vars['pagename'] ), '/' ) === urldecode( (string) get_page_uri( Uich_L10n_Overlay_Posts::known_post( $shop ) ) ) ) {
					unset( $vars['pagename'], $vars['page'] );
					$vars['post_type'] = 'product';
				}
			}

			return $vars;
		}

		/**
		 * Product searches also match translated text.
		 *
		 * @param string   $search Search SQL (" AND (...)").
		 * @param WP_Query $query  Query.
		 * @return string
		 */
		public function search( $search, $query ) {
			global $wpdb;
			if ( Uich_L10n_Context::is_default() || '' === trim( (string) $search ) || ! $query instanceof WP_Query || ! self::searches_products( $query ) ) {
				return $search;
			}
			$terms = array();
			foreach ( (array) $query->get( 'search_terms' ) as $term ) {
				$term = (string) $term;
				if ( '' !== $term && '-' !== $term[0] ) {
					$terms[] = $term;
				}
			}
			if ( ! $terms ) {
				return $search;
			}

			$pw = "{$wpdb->posts}.post_password = ''";
			if ( ! preg_match( '/^\s*AND\s+\((.*?)\)\s*(AND\s+\(' . preg_quote( $pw, '/' ) . '\)\s*)?$/s', (string) $search, $m ) ) {
				return $search;
			}

			$table  = Uich_L10n_Schema::units_table();
			$states = implode( ',', array_fill( 0, count( Uich_L10n_Units::VISIBLE ), '%s' ) );
			$lang   = Uich_L10n_Context::current();
			$parts  = array( "{$wpdb->posts}.post_type = 'product'" );
			foreach ( $terms as $term ) {
				$parts[] = $wpdb->prepare(
					"{$wpdb->posts}.ID IN (SELECT object_id FROM {$table} WHERE object_type = 'post' AND lang = %s AND ukey IN ('f:post_title','f:post_excerpt','f:post_content') AND state IN ({$states}) AND value LIKE %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					array_merge( array( $lang ), Uich_L10n_Units::VISIBLE, array( '%' . $wpdb->esc_like( $term ) . '%' ) )
				);
			}

			return ' AND ((' . $m[1] . ') OR (' . implode( ' AND ', $parts ) . ')) ' . ( empty( $m[2] ) ? '' : $m[2] );
		}

		/**
		 * The source slug of a translated product slug, '' when none matches.
		 * Candidates are narrowed in SQL by the slug map (Uich_L10n_Slug_Map;
		 * by the slug's words with a LIKE until its backfill is done), then compared
		 * exactly on sanitize_title() of the stored value. A trashed product
		 * never answers; when two live ones share the slug, a published one wins
		 * over a private one, then the oldest.
		 *
		 * @param string $slug Slug from the URL.
		 * @return string
		 */
		public function source_slug( $slug ) {
			global $wpdb;
			$slug  = sanitize_title( rawurldecode( (string) $slug ) );
			$words = array_filter( explode( '-', $slug ), 'strlen' ); // Stored slugs are sanitize_title()d (clean_value()), percent-encoded like $slug.
			if ( '' === $slug || ! $words ) {
				return '';
			}
			$table   = Uich_L10n_Schema::units_table();
			$states  = implode( ',', array_fill( 0, count( Uich_L10n_Units::VISIBLE ), '%s' ) );
			$pattern = '%' . implode( '%', array_map( array( $wpdb, 'esc_like' ), $words ) ) . '%';
			$lang    = Uich_L10n_Context::current();
			if ( Uich_L10n_Slug_Map::ready() ) {
				// A join on the map's (lang, slug) key, not IN ( subquery ): older MySQL / MariaDB ran that per row.
				$slugs  = Uich_L10n_Schema::slugs_table();
				$join   = " INNER JOIN {$slugs} m ON ( m.object_type = 'post' AND m.object_id = s.object_id AND m.lang = s.lang AND m.slug = %s )";
				$j_args = array( Uich_L10n_Slug_Map::key( $slug ) );
				$cand   = '';
				$c_args = array();
			} else {
				$join   = '';
				$j_args = array();
				$cand   = ' AND s.value LIKE %s';
				$c_args = array( $pattern );
			}
			$match  = "FROM {$table} s{$join} INNER JOIN {$wpdb->posts} p ON ( p.ID = s.object_id ) WHERE s.object_type = 'post' AND s.lang = %s AND s.ukey = 'f:slug' AND s.state IN ({$states}){$cand} AND p.post_type = 'product' AND p.post_status NOT IN ('trash','auto-draft','inherit')";
			$m_args = array_merge( array( $lang ), Uich_L10n_Units::VISIBLE, $c_args );
			$source = Uich_L10n_Schema::current() ? 'u.source' : 'NULL AS source';
			// One query: every visible unit of each candidate (its f:slug is in the
			// map, or matches the words) and of its variations, so the product found and its variations
			// go to Uich_L10n_Units::prime() and the page reads no units for them.
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tables from the schema / $wpdb; $join, $cand and $source are fixed fragments; one %s per state.
					"( SELECT s.object_id AS parent_id, u.object_id, u.ukey, u.value, {$source}, p.post_name, p.post_status FROM {$table} u INNER JOIN {$table} s ON ( s.object_type = u.object_type AND s.object_id = u.object_id AND s.lang = u.lang ){$join} INNER JOIN {$wpdb->posts} p ON ( p.ID = s.object_id ) WHERE u.object_type = 'post' AND u.state IN ({$states}) AND s.lang = %s AND s.ukey = 'f:slug' AND s.state IN ({$states}){$cand} AND p.post_type = 'product' AND p.post_status NOT IN ('trash','auto-draft','inherit') )
					UNION ALL ( SELECT s.object_id AS parent_id, c.ID AS object_id, u.ukey, u.value, {$source}, '' AS post_name, '' AS post_status FROM {$table} s{$join} INNER JOIN {$wpdb->posts} p ON ( p.ID = s.object_id ) INNER JOIN {$wpdb->posts} c ON ( c.post_parent = s.object_id AND c.post_type = 'product_variation' AND c.post_status IN ('publish','private') ) LEFT JOIN {$table} u ON ( u.object_type = 'post' AND u.object_id = c.ID AND u.lang = s.lang AND u.state IN ({$states}) ) WHERE s.object_type = 'post' AND s.lang = %s AND s.ukey = 'f:slug' AND s.state IN ({$states}){$cand} AND p.post_type = 'product' AND p.post_status NOT IN ('trash','auto-draft','inherit') )
					LIMIT %d",
					array_merge( $j_args, Uich_L10n_Units::VISIBLE, $m_args, $j_args, Uich_L10n_Units::VISIBLE, $m_args, array( self::SLUG_ROWS ) )
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = (array) $rows;
			if ( count( $rows ) >= self::SLUG_ROWS ) {
				// Too many candidates to read whole: match on the slugs alone, prime nothing.
				$rows  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare( "SELECT s.object_id AS parent_id, s.object_id, s.ukey, s.value, NULL AS source, p.post_name, p.post_status {$match} ORDER BY s.object_id LIMIT 50", array_merge( $j_args, $m_args ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					ARRAY_A
				);
				$prime = false;
			} else {
				$prime = true;
			}
			$family = array();
			$names  = array();
			$rank   = array();
			foreach ( $rows as $row ) {
				$parent = (int) $row['parent_id'];
				$oid    = (int) $row['object_id'];
				if ( ! isset( $family[ $parent ][ $oid ] ) ) {
					$family[ $parent ][ $oid ] = array();
				}
				if ( null !== $row['ukey'] && Uich_L10n_Pipeline::render_ok( (string) $row['value'], $row['source'], (string) $row['ukey'] ) ) { // The render gate.
					$family[ $parent ][ $oid ][ (string) $row['ukey'] ] = (string) $row['value'];
				}
				if ( $oid === $parent ) {
					$names[ $parent ] = (string) $row['post_name'];
					$rank[ $parent ]  = array_search( (string) $row['post_status'], array( 'publish', 'private' ), true );
					$rank[ $parent ]  = false === $rank[ $parent ] ? 2 : $rank[ $parent ];
				}
			}
			uksort(
				$family,
				function ( $a, $b ) use ( $rank ) {
					$ra = isset( $rank[ $a ] ) ? $rank[ $a ] : 3;
					$rb = isset( $rank[ $b ] ) ? $rank[ $b ] : 3;
					return $ra === $rb ? $a - $b : $ra - $rb;
				}
			);
			foreach ( $family as $parent => $objects ) {
				$own = isset( $objects[ $parent ] ) ? $objects[ $parent ] : array();
				if ( isset( $own['f:slug'], $names[ $parent ] ) && '' !== $names[ $parent ] && sanitize_title( $own['f:slug'] ) === $slug ) {
					if ( $prime ) {
						foreach ( $objects as $oid => $values ) {
							Uich_L10n_Units::prime( 'post', (int) $oid, $lang, $values );
						}
						Uich_L10n_Woo_Products::family_loaded( (int) $parent, $lang ); // The single product reads nothing more at `wp`.
					}
					return $names[ $parent ];
				}
			}
			return '';
		}

		/**
		 * Action `template_redirect`: a product requested by any slug other than its
		 * current translated one (the source slug, or a translated slug it had
		 * before) moves permanently to its URL in the request language.
		 *
		 * @return void
		 */
		public function redirect() {
			$url = $this->redirect_target();
			if ( '' === $url ) {
				return;
			}
			Uich_L10n_Router::no_store();
			if ( wp_safe_redirect( $url, 301, 'UiChemy' ) ) {
				exit;
			}
		}

		/**
		 * Where redirect() sends the request, '' to stay.
		 *
		 * @return string
		 */
		public function redirect_target() {
			if ( Uich_L10n_Context::is_default() || '' === (string) get_option( 'permalink_structure' ) ) {
				return '';
			}
			if ( '' === $this->requested ) {
				return is_post_type_archive( 'product' ) && ! is_search() ? $this->shop_redirect() : '';
			}
			$id = 0;
			if ( is_singular( 'product' ) ) {
				$id   = (int) get_queried_object_id();
				$slug = Uich_L10n_Woo_Products::translated_slug( $id );
				if ( '' === $slug || $slug === $this->requested ) {
					return '';
				}
			} elseif ( is_404() ) {
				$id = $this->old_slug_owner( $this->requested, Uich_L10n_Context::current() );
			}
			if ( $id <= 0 ) {
				return '';
			}
			$url = (string) get_permalink( $id );
			if ( '' === $url ) {
				return '';
			}
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Re-parsed, same host only (wp_safe_redirect).
			$query = isset( $_SERVER['QUERY_STRING'] ) ? (string) wp_unslash( $_SERVER['QUERY_STRING'] ) : '';
			if ( '' !== $query ) {
				wp_parse_str( $query, $args );
				unset( $args['product'], $args['post_type'], $args['name'] );
				if ( $args ) {
					$url = add_query_arg( array_map( 'rawurlencode_deep', $args ), $url );
				}
			}
			return $url;
		}

		/**
		 * The shop page's source path under the language prefix (/fr/shop/, its
		 * pages) goes to its translated path, as a page's does (Uich_L10n_Overlay_Router::redirect()).
		 * '' to stay.
		 *
		 * @return string
		 */
		private function shop_redirect() {
			$lang = Uich_L10n_Context::current();
			$shop = $this->shop_archive_page();
			if ( $shop <= 0 || '' === Uich_L10n_Overlay_Router::slug_in( $shop, $lang ) ) {
				return '';
			}
			$source = (string) wp_parse_url( Uich_L10n_Links_Filter::url_for( Uich_L10n_Links_Filter::raw_home() . '/' . get_page_uri( Uich_L10n_Overlay_Posts::known_post( $shop ) ) . '/', $lang ), PHP_URL_PATH );
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared only.
			$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( (string) wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ) : '';
			$path = trailingslashit( strtolower( rawurldecode( $path ) ) );
			if ( '' === $source || ( trailingslashit( strtolower( rawurldecode( $source ) ) ) !== $path && ! preg_match( '#^' . preg_quote( trailingslashit( strtolower( rawurldecode( $source ) ) ), '#' ) . 'page/\d+/$#', $path ) ) ) {
				return '';
			}
			$url   = (string) get_post_type_archive_link( 'product' );
			$paged = (int) get_query_var( 'paged' );
			// Never back to the address asked for (the archive link has the path decoded, the request encoded).
			$to = trailingslashit( strtolower( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) );
			if ( '' === $url || trailingslashit( strtolower( rawurldecode( $source ) ) ) === $to || 0 === strpos( $path, $to ) ) {
				return '';
			}
			if ( $paged > 1 ) {
				$url = trailingslashit( $url ) . 'page/' . $paged . '/';
			}
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Re-parsed, same host only (wp_safe_redirect).
			$query = isset( $_SERVER['QUERY_STRING'] ) ? (string) wp_unslash( $_SERVER['QUERY_STRING'] ) : '';
			if ( '' !== $query ) {
				wp_parse_str( $query, $args );
				unset( $args['post_type'], $args['paged'] );
				if ( $args ) {
					$url = add_query_arg( array_map( 'rawurlencode_deep', $args ), $url );
				}
			}
			return $url;
		}

		/**
		 * The published product that had a translated slug earlier, 0 when none.
		 *
		 * @param string $slug Slug (sanitised).
		 * @param string $lang Language code.
		 * @return int
		 */
		public function old_slug_owner( $slug, $lang ) {
			global $wpdb;
			if ( '' === (string) $slug ) {
				return 0;
			}
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON ( p.ID = pm.post_id ) WHERE pm.meta_key = %s AND pm.meta_value LIKE %s AND p.post_type = 'product' AND p.post_status = 'publish' ORDER BY pm.post_id LIMIT 20",
					self::SLUGS_META,
					'%' . $wpdb->esc_like( '"' . $slug . '"' ) . '%'
				),
				ARRAY_A
			);
			foreach ( (array) $rows as $row ) {
				$map = maybe_unserialize( $row['meta_value'] );
				if ( is_array( $map ) && isset( $map[ $lang ]['old'] ) && is_array( $map[ $lang ]['old'] ) && in_array( $slug, $map[ $lang ]['old'], true ) ) {
					return (int) $row['post_id'];
				}
			}
			return 0;
		}

		/**
		 * Action `uichemy/l10n/units_changed`: keep the translated slug history of a
		 * product (written where units are written: the pipeline, the editor,
		 * WP-CLI; never on a page view).
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code, '' for all.
		 * @return void
		 */
		public function units_changed( $type, $id = 0, $lang = '' ) {
			if ( $this->deduping || 'post' !== $type || (int) $id <= 0 || 'product' !== get_post_type( (int) $id ) ) {
				return;
			}
			$codes = '' === (string) $lang ? array_keys( Uich_L10n_Languages::secondary( false ) ) : array( (string) $lang );
			$map   = get_post_meta( (int) $id, self::SLUGS_META, true );
			$map   = is_array( $map ) ? $map : array();
			$dirty = false;
			$moved = array(); // lang => array( old slug, new slug ).
			foreach ( $codes as $code ) {
				if ( Uich_L10n_Languages::is_default( $code ) ) {
					continue;
				}
				$values = Uich_L10n_Units::values( 'post', (int) $id, $code );
				$now    = isset( $values['f:slug'] ) ? sanitize_title( (string) $values['f:slug'] ) : '';
				$cur    = isset( $map[ $code ]['cur'] ) ? (string) $map[ $code ]['cur'] : '';
				if ( '' === $now || $now === $cur ) {
					continue;
				}
				$now = $this->dedupe_slug( (int) $id, $code, $now );
				if ( $now === $cur ) {
					continue;
				}
				$old = isset( $map[ $code ]['old'] ) && is_array( $map[ $code ]['old'] ) ? $map[ $code ]['old'] : array();
				if ( '' !== $cur ) {
					array_unshift( $old, $cur );
				}
				$old = array_slice( array_values( array_diff( array_unique( array_map( 'strval', $old ) ), array( $now ) ) ), 0, self::SLUGS_MAX );
				if ( '' !== $cur ) {
					$moved[ $code ] = array( $cur, $now );
				}
				$map[ $code ] = array(
					'cur' => $now,
					'old' => $old,
				);
				$dirty        = true;
			}
			if ( $dirty ) {
				update_post_meta( (int) $id, self::SLUGS_META, $map );
			}
			foreach ( $moved as $code => $pair ) {
				// A product's address changed in a language, as for pages (Uich_L10n_Admin_Objects::set_units()):
				// listeners hear it, and page caches drop the old address (the new one is purged by the save).
				/** This action is documented in includes/l10n/admin/class-uich-l10n-admin-objects.php */
				do_action( 'uichemy/l10n/slug_changed', (int) $id, (string) $code, $pair[0], $pair[1] );
				$url = '';
				if ( class_exists( 'Uich_L10n_Links_Filter' ) ) {
					Uich_L10n_Context::push( (string) $code ); // A product's link reads its slug in the current language.
					try {
						$url = (string) Uich_L10n_Links_Filter::permalink_in( (int) $id, (string) $code );
					} finally {
						Uich_L10n_Context::pop();
					}
				}
				$at = '' === $url ? false : strrpos( $url, '/' . $pair[1] . '/' );
				if ( false !== $at ) {
					$was = substr_replace( $url, '/' . $pair[0] . '/', $at, strlen( '/' . $pair[1] . '/' ) );
					/** This action is documented in includes/l10n/pipeline/class-uich-l10n-queue.php */
					do_action( 'uichemy/l10n/strings_translated', (string) $code, array( (string) wp_parse_url( $was, PHP_URL_PATH ) ), array( $was ) );
				}
			}
		}

		/**
		 * A product's new translated slug, made unique in its language: one
		 * another live product already uses (its translated slug in that
		 * language, or its own slug) gets -2, -3… and the unit is written back
		 * with its state kept. The product that had the slug first keeps it.
		 *
		 * @param int    $id   Product ID.
		 * @param string $lang Language code.
		 * @param string $slug Slug (sanitised).
		 * @return string The slug to use.
		 */
		private function dedupe_slug( $id, $lang, $slug ) {
			global $wpdb;
			$try = $slug;
			for ( $n = 2; $n < 100 && $this->slug_held( $try, $id, $lang ); $n++ ) {
				$try = $slug . '-' . $n;
			}
			if ( $try === $slug || $this->slug_held( $try, $id, $lang ) ) {
				return $slug;
			}
			$table = Uich_L10n_Schema::units_table();
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "UPDATE {$table} SET value = %s WHERE object_type = 'post' AND object_id = %d AND lang = %s AND ukey = 'f:slug'", $try, $id, $lang ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
			$this->deduping = true;
			Uich_L10n_Units::flush( 'post', $id, $lang );
			$this->deduping = false;
			return $try;
		}

		/**
		 * Whether another live product holds a slug in a language: as its
		 * translated slug there, or as its own slug.
		 *
		 * @param string $slug Slug (sanitised).
		 * @param int    $id   Product that wants it.
		 * @param string $lang Language code.
		 * @return bool
		 */
		private function slug_held( $slug, $id, $lang ) {
			global $wpdb;
			$live = "p.post_type = 'product' AND p.post_status NOT IN ('trash','auto-draft','inherit')";
			if ( $wpdb->get_var( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_name = %s AND p.ID != %d AND {$live} LIMIT 1", $slug, $id ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				return true;
			}
			$words = array_filter( explode( '-', $slug ), 'strlen' );
			if ( ! $words ) {
				return false;
			}
			$table  = Uich_L10n_Schema::units_table();
			$states = implode( ',', array_fill( 0, count( Uich_L10n_Units::VISIBLE ), '%s' ) );
			if ( Uich_L10n_Slug_Map::ready() ) {
				// The slug map: the products holding it, checked on their slug unit.
				$slugs  = Uich_L10n_Schema::slugs_table();
				$values = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"SELECT s.value FROM {$slugs} m INNER JOIN {$table} s ON ( s.object_type = m.object_type AND s.object_id = m.object_id AND s.lang = m.lang AND s.ukey = 'f:slug' ) INNER JOIN {$wpdb->posts} p ON ( p.ID = s.object_id ) WHERE m.object_type = 'post' AND m.lang = %s AND m.slug = %s AND m.object_id != %d AND s.state IN ({$states}) AND {$live} LIMIT 50", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						array_merge( array( $lang, Uich_L10n_Slug_Map::key( $slug ), $id ), Uich_L10n_Units::VISIBLE )
					)
				);
				foreach ( (array) $values as $value ) {
					if ( sanitize_title( (string) $value ) === $slug ) {
						return true;
					}
				}
				return false;
			}
			// The slug as stored first: the pass below reads 50 look-alikes at most.
			if ( $wpdb->get_var( $wpdb->prepare( "SELECT s.object_id FROM {$table} s INNER JOIN {$wpdb->posts} p ON ( p.ID = s.object_id ) WHERE s.object_type = 'post' AND s.lang = %s AND s.ukey = 'f:slug' AND s.state IN ({$states}) AND s.value = %s AND s.object_id != %d AND {$live} LIMIT 1", array_merge( array( $lang ), Uich_L10n_Units::VISIBLE, array( $slug, $id ) ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				return true;
			}
			$values = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT s.value FROM {$table} s INNER JOIN {$wpdb->posts} p ON ( p.ID = s.object_id ) WHERE s.object_type = 'post' AND s.lang = %s AND s.ukey = 'f:slug' AND s.state IN ({$states}) AND s.value LIKE %s AND s.object_id != %d AND {$live} LIMIT 50", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					array_merge( array( $lang ), Uich_L10n_Units::VISIBLE, array( '%' . implode( '%', array_map( array( $wpdb, 'esc_like' ), $words ) ) . '%', $id ) )
				)
			);
			foreach ( (array) $values as $value ) {
				if ( sanitize_title( (string) $value ) === $slug ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Whether a query searches products.
		 *
		 * @param WP_Query $query Query.
		 * @return bool
		 */
		private static function searches_products( WP_Query $query ) {
			$types = $query->get( 'post_type' );
			if ( '' === $types || 'any' === $types || array() === $types ) {
				return true;
			}
			return in_array( 'product', (array) $types, true );
		}
	}
}
