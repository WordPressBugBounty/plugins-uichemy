<?php
/**
 * UiChemy Multilingual: term names, descriptions and slugs.
 *
 * Terms are one object in every language. On a secondary request:
 *   - `get_term` overlays `name` and `description` (every path that builds a
 *     WP_Term goes through it: get_terms(), wp_get_object_terms(),
 *     get_the_terms(), the queried object), so single_term_title(), widgets
 *     and term lists read the translation. The object's `slug` is never
 *     changed: queries and core lookups keep using the original.
 *   - `term_link` writes the translated slug (`f:slug`) into the URL, and
 *     `request` maps a translated slug back to the original one.
 *
 * Reads: every visible term unit of every enabled secondary language in one
 * query (hreflang and the switcher need them all), on the first term the request touches (cached in the `uich_l10n` group until a term unit
 * changes); a term without units then costs nothing. The `request` mapping
 * reads the same set. Past ROWS_MAX rows (Uich_L10n_Units::terms_many())
 * no set is loaded: each term is read on its own by the units'
 * `unit` key (Uich_L10n_Units::values(), object-cached), and `request` finds a
 * translated slug through the slug map's index (Uich_L10n_Slug_Map::terms()).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Overlay_Terms' ) ) {

	/**
	 * Term overlay.
	 */
	class Uich_L10n_Overlay_Terms implements Uich_L10n_Overlay {

		/**
		 * At most this many unit rows are loaded at once per language.
		 */
		const ROWS_MAX = Uich_L10n_Units::BUNDLE_TERMS_MAX;

		/**
		 * Per language: term ID => { key => value }, translated slugs, and
		 * whether the set is complete.
		 *
		 * @var array<string,array{units:array,slugs:array,complete:bool}>
		 */
		private $loaded = array();

		/**
		 * Translated taxonomies (after init).
		 *
		 * @var array<string,bool>|null
		 */
		private $taxonomies = null;

		/**
		 * A term archive asked by its original slugs where the language has
		 * translated ones: the taxonomy and both values of its query var.
		 *
		 * @var array{tax:string,from:string,to:string}|null
		 */
		private $moved = null;

		/**
		 * The term archive slug a request asked for, for redirect_old_slug().
		 *
		 * @var array{tax:string,slug:string,lang:string}|null
		 */
		private $asked = null;

		/** {@inheritDoc} */
		public function object_type() {
			return 'term';
		}

		/**
		 * {@inheritDoc}
		 *
		 * @param string $lang Language code of the request.
		 */
		public function register( $lang ) {
			add_filter( 'get_term', array( $this, 'term' ), 10, 2 );
			add_filter( 'single_term_title', array( $this, 'single_term_title' ), 10, 1 );
			add_filter( 'term_link', array( $this, 'term_link' ), 10, 3 );
			add_filter( 'request', array( $this, 'request' ), 6 );
			// Per-term mode (terms_many()): the terms of a page are read together.
			add_filter( 'wp_get_object_terms_args', array( $this, 'cache_fill_start' ), 1000, 1 );
			add_filter( 'wp_get_object_terms', array( $this, 'cache_fill_end' ), 1000, 1 );
			add_action( 'metadata_lazyloader_queued_objects', array( $this, 'prefetch_terms' ), 10, 2 );
			add_filter( 'terms_pre_query', array( $this, 'note_query' ), 1000, 2 );
			if ( function_exists( '_wc_get_cached_product_terms' ) ) {
				// WooCommerce caches a product's terms as objects (and names) in the object
				// cache, shared by every language: what it caches stays in the default
				// language, the translation is applied to what it hands out.
				add_filter( 'wp_get_object_terms_args', array( $this, 'woo_raw_start' ), 999, 1 );
				add_filter( 'wp_get_object_terms', array( $this, 'woo_raw_end' ), 999, 1 );
				add_filter( 'woocommerce_get_product_terms', array( $this, 'woo_terms' ), 5, 4 );
			}
		}

		/**
		 * True while core fills its object term cache (update_object_term_cache()) in per-term
		 * mode: core keeps only the IDs of the terms it builds, so term() reads nothing for them.
		 *
		 * @var bool
		 */
		private $filling = false;

		/**
		 * `wp_get_object_terms_args` (1000): per-term mode, a read made by update_object_term_cache()
		 * (a loop priming its posts' terms) builds its terms without translating them; their units
		 * are read together when it ends (cache_fill_end()). Output is unchanged: core discards
		 * those objects, get_the_terms() builds them again from the cache.
		 *
		 * @param array $args Arguments.
		 * @return array
		 */
		public function cache_fill_start( $args ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || ! $this->per_term( $lang ) || empty( $args['fields'] ) || 'all_with_object_id' !== $args['fields'] ) {
				return $args;
			}
			foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 6 ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Call context, no output.
				if ( isset( $frame['function'] ) && ! isset( $frame['class'] ) && 'update_object_term_cache' === $frame['function'] ) {
					$this->filling = true;
					break;
				}
			}
			return $args;
		}

		/**
		 * `wp_get_object_terms` (1000): the cache fill is over; the units of every translated
		 * term it found are read in one query per chunk (Uich_L10n_Units::prefetch()).
		 *
		 * @param array $terms Terms.
		 * @return array
		 */
		public function cache_fill_end( $terms ) {
			if ( ! $this->filling ) {
				return $terms;
			}
			$this->filling = false;
			$this->prefetch_terms( (array) $terms, 'term' );
			return $terms;
		}

		/**
		 * `metadata_lazyloader_queued_objects`: core queues a list of terms for their meta before
		 * building them one by one (get_the_terms() from the object term cache, get_terms() from
		 * its query cache, a loop's terms in WP_Query): in per-term mode the units of those of a
		 * translated taxonomy are read together first. Also called with term objects by
		 * cache_fill_end().
		 *
		 * @param array  $ids  Term IDs (or terms).
		 * @param string $type Object type.
		 * @return void
		 */
		public function prefetch_terms( $ids, $type = '' ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( 'term' !== $type || '' === $lang || ! $ids || ! $this->per_term( $lang ) ) {
				return;
			}
			$want = array();
			foreach ( (array) $ids as $id ) {
				if ( $id instanceof WP_Term ) {
					if ( $this->translated( $id->taxonomy ) ) {
						$want[] = (int) $id->term_id;
					}
				} elseif ( is_numeric( $id ) ) {
					// Only terms core has in its cache already (primed just before), of a translated taxonomy.
					$raw = wp_cache_get( (int) $id, 'terms' );
					if ( is_object( $raw ) && isset( $raw->taxonomy ) && $this->translated( (string) $raw->taxonomy ) ) {
						$want[] = (int) $id;
					}
				}
			}
			if ( $want ) {
				$this->query = null; // Read here: core's cached term lists come through this action.
				Uich_L10n_Units::prefetch( 'term', $want, $lang );
			}
		}

		/**
		 * Whether this request reads the language's terms one by one (no set loaded).
		 *
		 * @param string $lang Language code.
		 * @return bool
		 */
		private function per_term( $lang ) {
			$all = $this->all( $lang );
			return ! $all['complete'];
		}

		/**
		 * While true, term() leaves terms alone (a WooCommerce cache is being filled).
		 *
		 * @var bool
		 */
		private $raw = false;

		/**
		 * `wp_get_object_terms_args` (999): a read made by WooCommerce to fill its
		 * product terms cache (_wc_get_cached_product_terms()) gets untranslated terms.
		 *
		 * @param array $args Arguments.
		 * @return array
		 */
		public function woo_raw_start( $args ) {
			if ( '' === Uich_L10n_Overlays::lang() ) {
				return $args;
			}
			foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 6 ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
				if ( isset( $frame['function'] ) && '_wc_get_cached_product_terms' === $frame['function'] ) {
					$this->raw = true;
					break;
				}
			}
			return $args;
		}

		/**
		 * `wp_get_object_terms` (999): the read is over.
		 *
		 * @param array $terms Terms.
		 * @return array
		 */
		public function woo_raw_end( $terms ) {
			$this->raw = false;
			return $terms;
		}

		/**
		 * `woocommerce_get_product_terms` (5): the cached (default-language) terms,
		 * translated for this request. Objects are copied (the cached ones stay as
		 * they are); a list of names is read again as objects, in the same order.
		 *
		 * @param array  $terms      Terms.
		 * @param int    $product_id Product ID.
		 * @param string $taxonomy   Taxonomy.
		 * @param array  $args       Arguments.
		 * @return array
		 */
		public function woo_terms( $terms, $product_id = 0, $taxonomy = '', $args = array() ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || ! is_array( $terms ) || ! $terms || ! $this->translated( (string) $taxonomy ) ) {
				return $terms;
			}
			$fields = is_array( $args ) && isset( $args['fields'] ) ? (string) $args['fields'] : 'all';
			if ( 'names' === $fields ) {
				$all = wp_get_post_terms( (int) $product_id, (string) $taxonomy, array_merge( (array) $args, array( 'fields' => 'all' ) ) );
				if ( ! is_array( $all ) || count( $all ) !== count( $terms ) ) {
					return $terms;
				}
				$out = array();
				foreach ( $all as $term ) {
					$out[] = $term instanceof WP_Term ? (string) $this->term( clone $term )->name : '';
				}
				return $out;
			}
			foreach ( $terms as $i => $term ) {
				if ( $term instanceof WP_Term ) {
					$terms[ $i ] = $this->term( clone $term );
				}
			}
			return $terms;
		}

		/**
		 * Object-cache key of a language's term units.
		 *
		 * @param string $lang Language code.
		 * @return string
		 */
		public static function cache_key( $lang ) {
			return 'tall:' . $lang;
		}

		/**
		 * `get_term`.
		 *
		 * @param WP_Term|mixed $term     Term.
		 * @param string        $taxonomy Taxonomy.
		 * @return WP_Term|mixed
		 */
		public function term( $term, $taxonomy = '' ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || $this->raw || $this->filling || ! $term instanceof WP_Term || ! $this->translated( $term->taxonomy ) ) {
				return $term;
			}
			$values = $this->values( (int) $term->term_id, $lang );
			if ( isset( $values['f:name'] ) && '' !== $values['f:name'] ) {
				$term->name = $values['f:name'];
			}
			if ( isset( $values['f:description'] ) ) {
				$term->description = $values['f:description'];
			}
			return $term;
		}

		/**
		 * `single_term_title`: the queried term's translated name.
		 *
		 * @param string $title Title.
		 * @return string
		 */
		public function single_term_title( $title ) {
			$lang = Uich_L10n_Overlays::lang();
			$term = get_queried_object();
			if ( '' === $lang || ! $term instanceof WP_Term || ! $this->translated( $term->taxonomy ) ) {
				return $title;
			}
			$values = $this->values( (int) $term->term_id, $lang );
			return isset( $values['f:name'] ) && '' !== $values['f:name'] ? $values['f:name'] : $title;
		}

		/**
		 * `term_link`: translated slugs of the term and its ancestors.
		 *
		 * @param string  $link     URL.
		 * @param WP_Term $term     Term.
		 * @param string  $taxonomy Taxonomy.
		 * @return string
		 */
		public function term_link( $link, $term, $taxonomy = '' ) {
			$lang = Uich_L10n_Links_Filter::lang();
			if ( Uich_L10n_Languages::is_default( $lang ) || ! $term instanceof WP_Term || ! $this->translated( $term->taxonomy ) ) {
				return $link;
			}
			$map = array();
			$ids = array_merge( array( (int) $term->term_id ), is_taxonomy_hierarchical( $term->taxonomy ) ? array_map( 'intval', get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' ) ) : array() );
			foreach ( $ids as $id ) {
				$values = $this->values( $id, $lang );
				$t      = $id === (int) $term->term_id ? $term : get_term( $id, $term->taxonomy );
				$slug   = isset( $values['f:slug'] ) ? sanitize_title( $values['f:slug'] ) : '';
				if ( $t instanceof WP_Term && '' !== $slug && $slug !== $t->slug ) {
					$map[ $t->slug ] = $slug;
				}
			}
			if ( ! $map ) {
				return $link;
			}
			$query = '';
			$pos   = strcspn( $link, '?#' );
			if ( $pos < strlen( $link ) ) {
				$query = substr( $link, $pos );
				$link  = substr( $link, 0, $pos );
			}
			if ( ! preg_match( '#^(https?://[^/]+)(.*)$#i', $link, $m ) ) {
				return $link . $query;
			}
			$segments = explode( '/', $m[2] );
			foreach ( $segments as $i => $segment ) {
				if ( isset( $map[ $segment ] ) ) {
					$segments[ $i ] = $map[ $segment ];
				}
			}
			return $m[1] . implode( '/', $segments ) . $query;
		}

		/**
		 * `request`: a translated term slug back to the original one, read from
		 * the language's term units (the set rendering uses anyway), only on term
		 * archive requests.
		 *
		 * @param array $vars Query vars.
		 * @return array
		 */
		public function request( $vars ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || ! is_array( $vars ) ) {
				return $vars;
			}
			$wanted = array();
			foreach ( $this->taxonomies() as $tax => $unused ) {
				$obj = get_taxonomy( $tax );
				if ( $obj && $obj->query_var && isset( $vars[ $obj->query_var ] ) && is_string( $vars[ $obj->query_var ] ) && '' !== $vars[ $obj->query_var ] ) {
					$wanted[ $obj->query_var ] = $tax;
				}
			}
			if ( ! $wanted ) {
				return $vars;
			}
			// A slug that turns out unknown (a 404) may be one the term had before.
			foreach ( $wanted as $var => $tax ) {
				if ( false === strpbrk( $vars[ $var ], ',+' ) ) {
					$parts       = array_filter( explode( '/', (string) $vars[ $var ] ), 'strlen' );
					$this->asked = array(
						'tax'  => $tax,
						'slug' => sanitize_title( (string) end( $parts ) ),
						'lang' => $lang,
					);
					if ( ! has_action( 'template_redirect', array( $this, 'redirect_old_slug' ) ) ) {
						add_action( 'template_redirect', array( $this, 'redirect_old_slug' ), 9 );
					}
					break;
				}
			}
			$all = $this->all( $lang );
			if ( ! empty( $all['many'] ) ) {
				// Too many term units to load: only the slugs this request names, by index.
				$tokens = array();
				foreach ( $wanted as $var => $tax ) {
					foreach ( (array) preg_split( '#[/,+]+#', (string) $vars[ $var ] ) as $part ) {
						$tokens[] = sanitize_title( (string) $part );
					}
				}
				$found = Uich_L10n_Slug_Map::terms( $lang, $tokens );
				$slugs = $found['slugs'];
				$named = $found['named'];
			} else {
				$slugs = $all['slugs'];
				$named = array(); // Taxonomy => original slug => translated slug.
				foreach ( $slugs as $translated => $taxes ) {
					foreach ( $taxes as $t => $original ) {
						$named[ $t ][ $original ] = (string) $translated;
					}
				}
			}
			foreach ( $wanted as $var => $tax ) {
				$moved = false;
				$to    = (string) preg_replace_callback(
					'#[^/,+]+#',
					function ( $m ) use ( $slugs, $named, $tax, &$moved ) {
						$slug = sanitize_title( $m[0] );
						if ( isset( $slugs[ $slug ][ $tax ] ) ) {
							return $m[0];
						}
						if ( isset( $named[ $tax ][ $slug ] ) && $named[ $tax ][ $slug ] !== $slug ) {
							$moved = true; // An original slug the language translates.
							return $named[ $tax ][ $slug ];
						}
						return $m[0];
					},
					$vars[ $var ]
				);
				if ( $moved && null === $this->moved && false === strpbrk( $vars[ $var ], ',+' ) ) {
					$this->moved = array(
						'tax'  => $tax,
						'from' => $vars[ $var ],
						'to'   => $to,
					);
					add_action( 'template_redirect', array( $this, 'redirect_moved' ), 9 );
				}
				$vars[ $var ] = (string) preg_replace_callback(
					'#[^/,+]+#',
					function ( $m ) use ( $slugs, $tax ) {
						$slug = sanitize_title( $m[0] );
						return isset( $slugs[ $slug ][ $tax ] ) ? $slugs[ $slug ][ $tax ] : $m[0];
					},
					$vars[ $var ]
				);
			}
			return $vars;
		}

		/**
		 * `template_redirect` (9): a term archive asked in a secondary language by
		 * its original slugs goes, in one 301, to the same address with the
		 * language's translated slugs (one address per page; page, feed and query
		 * string kept).
		 *
		 * @return void
		 */
		public function redirect_moved() {
			$moved       = $this->moved;
			$this->moved = null;
			$method      = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
			if ( null === $moved || is_404() || ! in_array( $method, array( 'GET', 'HEAD' ), true ) || empty( $_SERVER['REQUEST_URI'] ) ) {
				return;
			}
			$struct = $GLOBALS['wp_rewrite'] instanceof WP_Rewrite ? (string) $GLOBALS['wp_rewrite']->get_extra_permastruct( $moved['tax'] ) : '';
			$cut    = strpos( $struct, '%' );
			if ( false === $cut ) {
				return; // Plain or query-string archive: no slug in the path.
			}
			$base  = '/' . trim( substr( $struct, 0, $cut ), '/' ) . '/';
			$uri   = (string) wp_unslash( $_SERVER['REQUEST_URI'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only its path and query are kept, both re-encoded below.
			$path  = (string) wp_parse_url( $uri, PHP_URL_PATH );
			$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
			$from  = implode( '/', array_map( 'sanitize_title', explode( '/', $moved['from'] ) ) );
			$at    = stripos( $path, $base . $from );
			$lead  = $base;
			if ( false === $at ) {
				// The base itself is translated in this language (/fr/categorie-produit/…): the
				// slugs are the last segments of the path, after whatever base it has.
				$lead = '/';
				$at   = strripos( $path, '/' . $from );
			}
			$end = false === $at ? 0 : $at + strlen( $lead . $from );
			if ( false === $at || ( $end < strlen( $path ) && '/' !== $path[ $end ] ) ) {
				return;
			}
			$path = substr( $path, 0, $at ) . $lead . $moved['to'] . substr( $path, $end );
			$home = wp_parse_url( Uich_L10n_Links_Filter::raw_home() );
			if ( ! is_array( $home ) || empty( $home['host'] ) ) {
				return;
			}
			$origin = ( isset( $home['scheme'] ) ? $home['scheme'] : 'http' ) . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . (int) $home['port'] : '' );
			Uich_L10n_Router::go( esc_url_raw( $origin . $path . ( '' !== $query ? '?' . $query : '' ) ) );
		}

		/**
		 * `template_redirect` (9): a term archive that is a 404 under a slug the term had in this
		 * language before a person changed it goes, in one 301, to its address now (posts
		 * do the same, Uich_L10n_Overlay_Router).
		 *
		 * @return void
		 */
		public function redirect_old_slug() {
			$asked       = $this->asked;
			$this->asked = null;
			if ( null === $asked || ! is_404() || '' === $asked['slug'] ) {
				return;
			}
			$ids = get_terms(
				array(
					'taxonomy'   => $asked['tax'],
					'hide_empty' => false,
					'fields'     => 'ids',
					'number'     => 1,
					'meta_key'   => '_uich_l10n_old_slug', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- 404s only.
					'meta_value' => $asked['lang'] . ':' . $asked['slug'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- 404s only.
				)
			);
			if ( ! is_array( $ids ) || ! $ids ) {
				return;
			}
			$link = get_term_link( (int) $ids[0] );
			if ( is_string( $link ) && '' !== $link ) {
				Uich_L10n_Router::go( $link, 301 );
			}
		}

		/**
		 * Translated values of a term.
		 *
		 * @param int    $term_id Term ID.
		 * @param string $lang    Language code.
		 * @return array<string,string>
		 */
		private function values( $term_id, $lang ) {
			$all = $this->all( $lang );
			if ( isset( $all['units'][ (int) $term_id ] ) ) {
				return $all['units'][ (int) $term_id ];
			}
			if ( $all['complete'] ) {
				return array();
			}
			if ( null !== $this->query && ! Uich_L10n_Units::memoised( 'term', (int) $term_id, $lang ) ) {
				$query       = $this->query;
				$this->query = null;
				$this->batch_query( $query, $lang, (int) $term_id );
			}
			return Uich_L10n_Units::values( 'term', (int) $term_id, $lang );
		}

		/**
		 * The term query being built in per-term mode (note_query()), until its first term is read.
		 *
		 * @var WP_Term_Query|null
		 */
		private $query = null;

		/**
		 * `terms_pre_query` (1000): per-term mode, a term query of a translated taxonomy is noted;
		 * the first of its terms values() reads brings the units of all of them (batch_query()).
		 *
		 * @param array|null    $terms Terms (null: core runs its query).
		 * @param WP_Term_Query $query Query.
		 * @return array|null
		 */
		public function note_query( $terms, $query = null ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( null !== $terms || ! $query instanceof WP_Term_Query || '' === $lang || ( isset( $query->query_vars['fields'] ) && 'count' === $query->query_vars['fields'] ) || ! $this->per_term( $lang ) ) {
				return $terms;
			}
			foreach ( (array) ( isset( $query->query_vars['taxonomy'] ) ? $query->query_vars['taxonomy'] : array() ) as $taxonomy ) {
				if ( $this->translated( (string) $taxonomy ) ) {
					$this->query = $query;
					break;
				}
			}
			return $terms;
		}

		/**
		 * For values(): the units (one language) of every term a noted query returns, in one query:
		 * the query's own SQL (its FROM onwards: `FROM terms AS t …`) selecting the term IDs, joined to the units by the `unit` key. Terms
		 * without units are remembered as such.
		 *
		 * The term asked for is always part of the read, so a query whose terms are no longer
		 * the ones being built costs what the single read would have.
		 *
		 * @param WP_Term_Query $query   Query (its `request` is built).
		 * @param string        $lang    Language code.
		 * @param int           $term_id The term values() was asked for.
		 * @return void
		 */
		private function batch_query( $query, $lang, $term_id ) {
			global $wpdb;
			$request = (string) $query->request;
			$from    = strpos( $request, 'FROM ' . $wpdb->terms . ' AS t ' );
			if ( false === $from || 0 !== strpos( ltrim( $request ), 'SELECT ' ) || wp_using_ext_object_cache() ) {
				return;
			}
			$sub    = '( SELECT t.term_id ' . substr( $request, $from ) . ' ) UNION ( SELECT ' . (int) $term_id . ' )';
			$table  = Uich_L10n_Schema::units_table();
			$states = implode( ',', array_fill( 0, count( Uich_L10n_Units::VISIBLE ), '%s' ) );
			$src    = Uich_L10n_Schema::current() ? 'u.source' : 'NULL AS source';
			$on     = $wpdb->prepare( "u.object_type = 'term' AND u.object_id = x.term_id AND u.lang = %s AND u.state IN ({$states})", array_merge( array( (string) $lang ), Uich_L10n_Units::VISIBLE ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %s per state.
			// The query's SQL is core's, already prepared; it is not passed through prepare() again.
			$rows = $wpdb->get_results( "SELECT x.term_id AS object_id, u.ukey, u.value, {$src} FROM ( {$sub} ) x LEFT JOIN {$table} u ON ( {$on} )", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			if ( is_array( $rows ) && $rows ) {
				Uich_L10n_Units::remember_term_rows( (string) $lang, $rows );
			}
		}

		/**
		 * Every visible term unit of a language (one query, object-cached).
		 *
		 * @param string $lang Language code.
		 * @return array{units:array,slugs:array,complete:bool} slugs: translated slug => { taxonomy => original slug }.
		 */
		private function all( $lang ) {
			global $wpdb;
			if ( isset( $this->loaded[ $lang ] ) ) {
				return $this->loaded[ $lang ];
			}
			// Options, templates and every language's terms: one query, for the request language.
			$request_lang = Uich_L10n_Overlays::lang();
			Uich_L10n_Units::prefetch_bundle( '' !== $request_lang ? $request_lang : $lang );
			$bundled = Uich_L10n_Units::bundled_terms( $lang );
			if ( null !== $bundled ) {
				$this->loaded[ $lang ] = self::set_of( $bundled );
				return $this->loaded[ $lang ];
			}
			if ( Uich_L10n_Units::terms_many() ) {
				// No set: values() reads each term by the `unit` key, request() asks the slug map.
				$this->loaded[ $lang ] = array(
					'units'    => array(),
					'slugs'    => array(),
					'complete' => false,
					'many'     => true,
				);
				return $this->loaded[ $lang ];
			}
			$cached = wp_cache_get( self::cache_key( $lang ), Uich_L10n_Units::GROUP );
			if ( ( ! is_array( $cached ) || ! isset( $cached['units'] ) ) && $this->load_every_language( $lang ) ) {
				return $this->loaded[ $lang ];
			}
			if ( ! is_array( $cached ) || ! isset( $cached['units'], $cached['slugs'], $cached['complete'] ) ) {
				$table  = Uich_L10n_Schema::units_table();
				$states = implode( ',', array_fill( 0, count( Uich_L10n_Units::VISIBLE ), '%s' ) );
				// Slug rows also bring the term's own slug and taxonomy, so `request`
				// can map a translated slug without loading the term.
				$rows     = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						'SELECT u.object_id, u.ukey, u.value, ' . ( Uich_L10n_Schema::current() ? 'u.source' : 'NULL AS source' ) . ", t.slug AS term_slug, tt.taxonomy AS term_tax FROM {$table} u LEFT JOIN {$wpdb->terms} t ON ( u.ukey = 'f:slug' AND t.term_id = u.object_id ) LEFT JOIN {$wpdb->term_taxonomy} tt ON ( u.ukey = 'f:slug' AND tt.term_id = u.object_id ) WHERE u.object_type = 'term' AND u.lang = %s AND u.state IN ({$states}) ORDER BY u.object_id LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tables from the schema / $wpdb; fixed column literal; one %s per state.
						array_merge( array( $lang ), Uich_L10n_Units::VISIBLE, array( self::ROWS_MAX + 1 ) )
					),
					ARRAY_A
				);
				$rows     = (array) $rows;
				$complete = count( $rows ) <= self::ROWS_MAX;
				if ( ! $complete ) {
					Uich_L10n_Units::set_terms_many( true ); // The next requests read terms one by one.
					array_pop( $rows );
					$last = end( $rows );
					// The last term may be cut: leave it to the per-term path.
					$rows = array_filter(
						$rows,
						function ( $row ) use ( $last ) {
							return $row['object_id'] !== $last['object_id'];
						}
					);
				}
				$units = array();
				$slugs = array();
				foreach ( $rows as $row ) {
					if ( ! Uich_L10n_Units::shown( $row ) ) {
						continue; // The render gate: the source text stays.
					}
					$units[ (int) $row['object_id'] ][ (string) $row['ukey'] ] = (string) $row['value'];
					if ( 'f:slug' === $row['ukey'] && ! empty( $row['term_tax'] ) ) {
						$slugs[ sanitize_title( (string) $row['value'] ) ][ (string) $row['term_tax'] ] = (string) $row['term_slug'];
					}
				}
				$cached = array(
					'units'    => $units,
					'slugs'    => $slugs,
					'complete' => $complete,
				);
				wp_cache_set( self::cache_key( $lang ), $cached, Uich_L10n_Units::GROUP, HOUR_IN_SECONDS );
			}
			$this->loaded[ $lang ] = $cached;
			return $cached;
		}

		/**
		 * A language's term set from unit rows.
		 *
		 * @param array[] $rows { object_id, ukey, value, term_slug, term_tax }.
		 * @return array{units:array,slugs:array,complete:bool}
		 */
		private static function set_of( array $rows ) {
			$set = array(
				'units'    => array(),
				'slugs'    => array(),
				'complete' => true,
			);
			foreach ( $rows as $row ) {
				$set['units'][ (int) $row['object_id'] ][ (string) $row['ukey'] ] = (string) $row['value'];
				if ( 'f:slug' === $row['ukey'] && ! empty( $row['term_tax'] ) ) {
					$set['slugs'][ sanitize_title( (string) $row['value'] ) ][ (string) $row['term_tax'] ] = (string) $row['term_slug'];
				}
			}
			return $set;
		}

		/**
		 * Load the term units of every enabled secondary language in one query:
		 * term archives build hreflang and switcher links in each of them, so one
		 * read replaces one per language. Falls back to one language at a time when
		 * the set is larger than ROWS_MAX.
		 *
		 * @param string $lang The language asked for.
		 * @return bool Whether $lang is loaded now.
		 */
		private function load_every_language( $lang ) {
			global $wpdb;
			$langs = array_values( array_diff( array_keys( Uich_L10n_Languages::secondary() ), array_keys( $this->loaded ) ) );
			if ( count( $langs ) < 2 || ! in_array( $lang, $langs, true ) ) {
				return false;
			}
			$table  = Uich_L10n_Schema::units_table();
			$states = implode( ',', array_fill( 0, count( Uich_L10n_Units::VISIBLE ), '%s' ) );
			$in     = implode( ',', array_fill( 0, count( $langs ), '%s' ) );
			$rows   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					'SELECT u.lang, u.object_id, u.ukey, u.value, ' . ( Uich_L10n_Schema::current() ? 'u.source' : 'NULL AS source' ) . ", t.slug AS term_slug, tt.taxonomy AS term_tax FROM {$table} u LEFT JOIN {$wpdb->terms} t ON ( u.ukey = 'f:slug' AND t.term_id = u.object_id ) LEFT JOIN {$wpdb->term_taxonomy} tt ON ( u.ukey = 'f:slug' AND tt.term_id = u.object_id ) WHERE u.object_type = 'term' AND u.lang IN ({$in}) AND u.state IN ({$states}) LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tables from the schema / $wpdb; fixed column literal; one %s per language and state.
					array_merge( $langs, Uich_L10n_Units::VISIBLE, array( self::ROWS_MAX + 1 ) )
				),
				ARRAY_A
			);
			if ( count( (array) $rows ) > self::ROWS_MAX ) {
				Uich_L10n_Units::set_terms_many( true ); // The next requests read terms one by one.
				return false;
			}
			$sets = array();
			foreach ( $langs as $code ) {
				$sets[ $code ] = array(
					'units'    => array(),
					'slugs'    => array(),
					'complete' => true,
				);
			}
			foreach ( (array) $rows as $row ) {
				if ( ! Uich_L10n_Units::shown( $row ) ) {
					continue; // The render gate.
				}
				$code = (string) $row['lang'];
				$sets[ $code ]['units'][ (int) $row['object_id'] ][ (string) $row['ukey'] ] = (string) $row['value'];
				if ( 'f:slug' === $row['ukey'] && ! empty( $row['term_tax'] ) ) {
					$sets[ $code ]['slugs'][ sanitize_title( (string) $row['value'] ) ][ (string) $row['term_tax'] ] = (string) $row['term_slug'];
				}
			}
			foreach ( $sets as $code => $set ) {
				$this->loaded[ $code ] = $set;
				wp_cache_set( self::cache_key( $code ), $set, Uich_L10n_Units::GROUP, HOUR_IN_SECONDS );
			}
			return true;
		}

		/**
		 * Whether a taxonomy is translated.
		 *
		 * @param string $taxonomy Taxonomy.
		 * @return bool
		 */
		private function translated( $taxonomy ) {
			$all = $this->taxonomies();
			return isset( $all[ (string) $taxonomy ] );
		}

		/**
		 * Translated taxonomies, memoised once taxonomies are registered.
		 *
		 * @return array<string,bool>
		 */
		private function taxonomies() {
			if ( null !== $this->taxonomies ) {
				return $this->taxonomies;
			}
			$list = array_fill_keys( Uich_L10n_Languages::taxonomies(), true );
			if ( did_action( 'init' ) ) {
				$this->taxonomies = $list;
			}
			return $list;
		}

		/**
		 * Forget the prefetch state (tests, a units change in this request).
		 *
		 * @return void
		 */
		public function reset() {
			$this->loaded = array();
		}
	}
}
