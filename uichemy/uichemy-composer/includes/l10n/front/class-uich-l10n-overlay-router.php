<?php
/**
 * UiChemy Multilingual: addresses of overlay posts.
 *
 * A page, post or CPT has one post and a
 * slug per language (`f:slug`, Uich_L10n_Writer_Overlay):
 *   - link(): its address in a language: the language prefix, and each path
 *     segment that belongs to the post or one of its ancestors in that
 *     language's slug (the post's own when it has none). Called by
 *     Uich_L10n_Links_Filter::post_link() for `post_link`, `page_link` and
 *     `post_type_link`, so get_permalink(), menus, loops, hreflang, the
 *     switcher, sitemaps and canonical URLs all agree;
 *   - request(): `/fr/<fr-path>/` resolves to the source post in French
 *     (hierarchical pages segment by segment; `name` and CPT query vars by
 *     slug). A slug in the request language wins over a post's own slug;
 *   - redirect(): `/fr/<en-slug>/` of a post that has a French slug answers
 *     one 301 to its French address;
 *   - search(): `?s=` on a secondary request also matches the units of that
 *     language (title, excerpt, text units), one sub-select;
 *   - alternates(): hreflang / switcher addresses, only in the languages where
 *     the post is live (Uich_L10n_Overlay_Posts::live()).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Overlay_Router' ) ) {

	/**
	 * Overlay-mode routing.
	 */
	class Uich_L10n_Overlay_Router {

		/**
		 * Post to move the visitor to (asked by another slug than its own in the language).
		 *
		 * @var int
		 */
		private static $redirect = 0;

		/**
		 * The path that asked for it.
		 *
		 * @var string
		 */
		private static $asked = '';

		/**
		 * Number of slug lookups request() ran (tests).
		 *
		 * @var int
		 */
		public static $lookups = 0;

		/**
		 * Hook in (front-end requests in overlay mode).
		 *
		 * @return void
		 */
		public static function init() {
			add_filter( 'request', array( __CLASS__, 'request' ), 4 );
			add_action( 'template_redirect', array( __CLASS__, 'redirect' ), 8 );
			// Before other redirects of the default-language address (the SEO module's at 0, core's old
			// slugs at 10): a former slug in the language goes to the post in one hop.
			add_action( 'template_redirect', array( __CLASS__, 'old_slug' ), -1 );
			add_filter( 'posts_search', array( __CLASS__, 'search' ), 20, 2 );
			add_filter( 'posts_search', array( __CLASS__, 'search_live' ), 21, 2 );
			add_filter( 'posts_where', array( __CLASS__, 'feed_live' ), 21, 2 );
		}

		/**
		 * A post's slug in a language, '' when it has none (or it is its own).
		 *
		 * @param int    $id   Post ID.
		 * @param string $lang Language code.
		 * @return string
		 */
		public static function slug_in( $id, $lang ) {
			if ( (int) $id <= 0 || '' === (string) $lang || Uich_L10n_Languages::is_default( $lang ) ) {
				return '';
			}
			$values = Uich_L10n_Overlay_Posts::values( (int) $id, (string) $lang );
			return isset( $values['f:slug'] ) && '' !== $values['f:slug'] ? sanitize_title( $values['f:slug'] ) : '';
		}

		/**
		 * A post's address in a language (see the class comment).
		 *
		 * @param string      $url  Permalink core built (any language prefix).
		 * @param WP_Post|int $post Post.
		 * @param string      $lang Language code.
		 * @return string
		 */
		public static function link( $url, $post, $lang ) {
			$url = (string) $url;
			if ( '' !== $url && Uich_L10n_Languages::is_default( $lang ) ) {
				return Uich_L10n_Links_Filter::url_for( $url, $lang ); // No post read: the default address is core's.
			}
			$post = $post instanceof WP_Post ? $post : Uich_L10n_Overlay_Posts::known_post( (int) $post ); // The request's memo: a third party may empty the runtime cache (8992 archive: one query per link).
			if ( ! $post instanceof WP_Post || '' === $url ) {
				return $url;
			}
			if ( Uich_L10n_Links_Filter::is_front_source( $post->ID ) ) {
				return Uich_L10n_Links_Filter::url_for( Uich_L10n_Links_Filter::raw_home() . '/', $lang );
			}
			$chain = array( $post );
			if ( $post->post_parent && is_post_type_hierarchical( $post->post_type ) ) {
				$ancestors = array_map( 'intval', get_post_ancestors( $post ) );
				Uich_L10n_Overlay_Posts::load( array_merge( array( (int) $post->ID ), $ancestors ), $lang );
				foreach ( $ancestors as $ancestor ) {
					$a = get_post( $ancestor );
					if ( $a instanceof WP_Post ) {
						$chain[] = $a;
					}
				}
			}
			$parts = wp_parse_url( $url );
			$path  = isset( $parts['path'] ) ? (string) $parts['path'] : '';
			$query = isset( $parts['query'] ) ? (string) $parts['query'] : '';
			if ( '' === $path || preg_match( '/(^|&)(p|page_id|preview_id)=/', $query ) ) {
				return Uich_L10n_Links_Filter::url_for( $url, $lang ); // Plain permalinks or a preview: no slug in the address.
			}
			$segments = explode( '/', $path );
			// Replace from the end: the post's own slug last, its ancestors before it.
			$at = count( $segments ) - 1;
			foreach ( $chain as $item ) {
				$own  = (string) $item->post_name;
				$slug = self::slug_in( (int) $item->ID, $lang );
				for ( ; $at >= 0; $at-- ) {
					// Decoded: WooCommerce's archive link has the shop page's path decoded (has_archive), post_name is encoded.
					if ( '' !== $segments[ $at ] && strtolower( rawurldecode( $segments[ $at ] ) ) === strtolower( rawurldecode( $own ) ) ) {
						if ( '' !== $slug ) {
							$segments[ $at ] = $slug;
						}
						--$at;
						break;
					}
				}
			}
			$rebuilt = (string) substr( $url, 0, strpos( $url, $path ) ) . implode( '/', $segments ) . (string) substr( $url, strpos( $url, $path ) + strlen( $path ) );
			return Uich_L10n_Links_Filter::url_for( $rebuilt, $lang );
		}

		/**
		 * `request` (priority 4, before Uich_L10n_Router::request()): a path in the
		 * request language resolves to its post.
		 *
		 * @param array $vars Query vars.
		 * @return array
		 */
		public static function request( $vars ) {
			if ( ! is_array( $vars ) || Uich_L10n_Context::is_default() ) {
				return $vars;
			}
			$lang        = Uich_L10n_Context::current();
			self::$found = 0;
			$out         = self::request_vars( $vars, $lang );
			if ( self::$found > 0 || self::$redirect > 0 ) {
				return $out;
			}
			// Verbose page rules (/%postname%/): core matches a page rule only when the
			// page exists under that path, so a translated path arrives as another var
			// (name, attachment), or, three levels deep and more, matches no rule at all
			// (error=404). The request path is tried as a page path then.
			$path = isset( $GLOBALS['wp'] ) && $GLOBALS['wp'] instanceof WP ? trim( (string) $GLOBALS['wp']->request, '/' ) : '';
			if ( '' === $path || ! array_intersect_key( $vars, array_flip( array( 'pagename', 'name', 'attachment', 'error' ) ) ) ) {
				return $out;
			}
			if ( isset( $vars['post_type'] ) && is_string( $vars['post_type'] ) && '' !== $vars['post_type'] && ! Uich_L10n_Overlay_Posts::is_type( $vars['post_type'] ) ) {
				return $out; // A post of another type (a product: its own router): not a page path.
			}
			// A page number or comment page after the path (/page/2/, /comment-page-2/): kept as query vars,
			// the path before it is the page (under /%postname%/ core reads "<slug>/page/2" as a post name).
			// So is the embed endpoint (/embed/): core reads "<slug>/embed" as a post's embed.
			$extra = array();
			global $wp_rewrite;
			$pager = $wp_rewrite instanceof WP_Rewrite ? preg_quote( (string) $wp_rewrite->pagination_base, '#' ) : 'page';
			if ( preg_match( '#^(.+)/' . $pager . '/(\d+)$#', $path, $m ) ) {
				$path  = $m[1];
				$extra = array( 'paged' => (int) $m[2] );
			} elseif ( preg_match( '#^(.+)/comment-page-(\d+)$#', $path, $m ) ) {
				$path  = $m[1];
				$extra = array( 'cpage' => (int) $m[2] );
			} elseif ( preg_match( '#^(.+)/embed$#', $path, $m ) ) {
				$path  = $m[1];
				$extra = array( 'embed' => 'true' );
			}
			foreach ( Uich_L10n_Languages::post_types() as $type ) {
				if ( ! is_post_type_hierarchical( $type ) ) {
					continue;
				}
				$obj = get_post_type_object( $type );
				$var = 'page' === $type ? 'pagename' : ( $obj && $obj->query_var ? (string) $obj->query_var : '' );
				if ( '' === $var ) {
					continue;
				}
				$try = self::resolve_path( array( $var => $path ), $var, $type, $lang );
				if ( self::$found > 0 ) {
					if ( 'page' !== $type && isset( $try[ $var ] ) ) {
						$try['post_type'] = $type;
						$try['name']      = $try[ $var ];
					}
					return array_merge( $try, $extra );
				}
			}
			// A page endpoint after the path (WooCommerce's /order-received/123/, /lost-password/):
			// core matches its rule only when the page exists under that path, so a page's
			// translated path arrives without it. Tried after the whole path, as core does.
			$endpoint = $extra ? null : self::page_endpoint( $path );
			if ( $endpoint && Uich_L10n_Overlay_Posts::is_type( 'page' ) ) {
				$try = self::resolve_path( array( 'pagename' => $endpoint[0] ), 'pagename', 'page', $lang );
				if ( self::$found > 0 ) {
					return array_merge( $try, $endpoint[1] );
				}
			}
			return $out;
		}

		/**
		 * A page endpoint (registered with EP_PAGES, e.g. WooCommerce's account and
		 * checkout endpoints) at the end of a request path: [ the page path, [ query var => value ] ],
		 * as core's page endpoint rule reads it, or null.
		 *
		 * @param string $path Request path (no slashes around it).
		 * @return array|null
		 */
		private static function page_endpoint( $path ) {
			global $wp_rewrite;
			if ( ! $wp_rewrite instanceof WP_Rewrite || empty( $wp_rewrite->endpoints ) ) {
				return null;
			}
			foreach ( (array) $wp_rewrite->endpoints as $endpoint ) {
				if ( ! is_array( $endpoint ) || ! isset( $endpoint[0], $endpoint[1] ) || ! ( (int) $endpoint[0] & EP_PAGES ) || '' === (string) $endpoint[1] ) {
					continue;
				}
				$var = isset( $endpoint[2] ) && is_string( $endpoint[2] ) && '' !== $endpoint[2] ? $endpoint[2] : (string) $endpoint[1];
				if ( preg_match( '#^(.+?)/' . preg_quote( (string) $endpoint[1], '#' ) . '(?:/(.*))?$#', $path, $m ) ) {
					return array( $m[1], array( $var => isset( $m[2] ) ? (string) $m[2] : '' ) );
				}
			}
			return null;
		}

		/**
		 * Post that request_vars() / resolve_path() found (0 = none).
		 *
		 * @var int
		 */
		private static $found = 0;

		/**
		 * The query vars that name a post, resolved in the request language.
		 *
		 * @param array  $vars Query vars.
		 * @param string $lang Language code.
		 * @return array
		 */
		private static function request_vars( array $vars, $lang ) {
			if ( isset( $vars['pagename'] ) && is_string( $vars['pagename'] ) && '' !== $vars['pagename'] ) {
				return self::resolve_path( $vars, 'pagename', 'page', $lang );
			}
			foreach ( Uich_L10n_Languages::post_types() as $type ) {
				$obj = get_post_type_object( $type );
				if ( ! $obj || ! $obj->query_var || 'page' === $type || empty( $vars[ $obj->query_var ] ) || ! is_string( $vars[ $obj->query_var ] ) ) {
					continue;
				}
				return $obj->hierarchical ? self::resolve_path( $vars, $obj->query_var, $type, $lang ) : self::resolve_name( $vars, $obj->query_var, array( $type ), $lang );
			}
			if ( isset( $vars['name'] ) && is_string( $vars['name'] ) && '' !== $vars['name'] ) {
				$types = isset( $vars['post_type'] ) && is_string( $vars['post_type'] ) && '' !== $vars['post_type'] ? array( $vars['post_type'] ) : array( 'post' );
				$types = array_values( array_filter( $types, array( 'Uich_L10n_Overlay_Posts', 'is_type' ) ) );
				return $types ? self::resolve_name( $vars, 'name', $types, $lang ) : $vars;
			}
			return $vars;
		}

		/**
		 * Resolve a hierarchical path ("parent/child"), segment by segment from
		 * the root: at each level a child whose slug in the language is the
		 * segment wins, else a child whose own slug is (then, when that child
		 * has a slug in the language, the visitor is moved there).
		 *
		 * @param array  $vars Query vars.
		 * @param string $var  Var holding the path.
		 * @param string $type Post type.
		 * @param string $lang Language code.
		 * @return array
		 */
		private static function resolve_path( array $vars, $var, $type, $lang ) {
			global $wpdb;
			$path     = trim( rawurldecode( (string) $vars[ $var ] ), '/' );
			$segments = array_values( array_filter( array_map( 'sanitize_title_for_query', explode( '/', $path ) ), 'strlen' ) );
			if ( ! $segments || ! Uich_L10n_Overlay_Posts::is_type( $type ) ) {
				return $vars;
			}
			$parent = 0;
			$moved  = false;
			$id     = 0;
			foreach ( $segments as $segment ) {
				if ( 0 === $parent && isset( self::$known[ $type . '|0|' . $segment ] ) ) {
					$rows = self::$known[ $type . '|0|' . $segment ]; // Read with resolve_name()'s query.
				} else {
					++self::$lookups;
					// One query per level: children of $parent holding the segment as their own
					// slug or as their slug in the language (every post column: the post cache is primed).
					// Stored slugs are sanitize_title()d: percent-encoded like $segment.
					$rows = self::prime_rows( self::slug_rows( $lang, $segment, $wpdb->prepare( "p.post_type = %s AND p.post_parent = %d AND p.post_status NOT IN ('trash','auto-draft','inherit')", $type, $parent ), 0 ) );
				}
				$hit = null;
				foreach ( (array) $rows as $row ) {
					if ( null !== $row['slug'] && sanitize_title( (string) $row['slug'] ) === sanitize_title( rawurldecode( $segment ) ) ) {
						$hit = $row; // Its slug in the request language.
						break;
					}
				}
				if ( null === $hit ) {
					foreach ( (array) $rows as $row ) {
						if ( (string) $row['post_name'] === $segment ) {
							$hit   = $row;
							$moved = $moved || ( null !== $row['slug'] && '' !== (string) $row['slug'] && sanitize_title( (string) $row['slug'] ) !== $segment );
							break;
						}
					}
				}
				if ( null === $hit && end( $segments ) !== $segment && ! Uich_L10n_Writer_Overlay::is_base( $segment ) ) {
					// A parent's slug it had in the language. Not for the last segment (old_slug()
					// answers that on the 404) nor a rewrite base ("product", "category"): no query there.
					$hit   = self::former( $segment, $type, $parent, $lang );
					$moved = $moved || null !== $hit;
				}
				if ( null === $hit ) {
					return $vars; // Not a path of this type in any language: core decides (404).
				}
				$id     = (int) $hit['ID'];
				$parent = $id;
			}
			if ( $id <= 0 ) {
				return $vars;
			}
			self::$found = $id;
			self::$asked = (string) $vars[ $var ];
			if ( $moved ) {
				self::$redirect = $id;
			}
			if ( '' === (string) get_post_field( 'post_name', $id ) ) {
				return self::by_id( $vars, $var, $type, $id );
			}
			$vars[ $var ] = get_page_uri( $id ); // The stored path: core and the router find the post by it.
			if ( 'page' === $type && function_exists( 'wp_cache_set_salted' ) ) {
				// WP_Query looks that path up again (get_page_by_path(), cached under this key in core):
				// the answer is known, so the page costs no second lookup. A different key in a
				// later core is only a cache miss.
				wp_cache_set_salted( 'get_page_by_path:' . md5( $vars[ $var ] . serialize( 'page' ) ), $id, 'post-queries', wp_cache_get_last_changed( 'posts' ) );
			}
			return $vars;
		}

		/**
		 * A child of $parent whose slug in the language was $segment before a
		 * person changed it (`uichemy/l10n/slug_changed`, META_OLD_SLUG), so a path
		 * under a parent's former slug still finds its pages (one query, on a
		 * segment no page holds).
		 *
		 * @param string $segment Path segment (sanitised).
		 * @param string $type    Post type.
		 * @param int    $parent  Parent post ID.
		 * @param string $lang    Language code.
		 * @return array|null Row { ID, post_name, slug } or null.
		 */
		private static function former( $segment, $type, $parent, $lang ) {
			global $wpdb;
			$id = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON ( m.post_id = p.ID ) WHERE m.meta_key = %s AND m.meta_value IN (%s, %s) AND p.post_type = %s AND p.post_parent = %d AND p.post_status = 'publish' ORDER BY p.ID ASC LIMIT 1",
					Uich_L10n_Overlay_Posts::META_OLD_SLUG,
					$lang . ':' . $segment,
					$lang . ':' . rawurldecode( $segment ),
					$type,
					(int) $parent
				)
			);
			return $id > 0 ? array(
				'ID'        => $id,
				'post_name' => (string) get_post_field( 'post_name', $id ),
				'slug'      => null,
			) : null;
		}

		/**
		 * The routing query for one slug: posts matching $where whose own slug is
		 * $slug, or whose slug in the language is $slug, each with its slug unit in
		 * the language (`uich_l10n_slug`), published first, then oldest.
		 *
		 * Two indexed branches: core's `post_name` key for the own
		 * slug, and the slug map's `lang_slug` key for the translated one (its
		 * unit is then read by the `unit` key and compared exactly). The former
		 * single query joined both with an OR, which no index serves: it read
		 * every post of the type (4,746 rows plus a filesort on 5k posts) on each
		 * fr/ar address. Until the map is filled (Uich_L10n_Slug_Map::ready()),
		 * that query is kept.
		 *
		 * @param string $lang  Language code.
		 * @param string $slug  Slug as asked (sanitize_title_for_query()).
		 * @param string $where Prepared SQL condition on `p` (type, parent, status).
		 * @param int    $limit Most rows (0 = no limit).
		 * @return array[] Rows: every post column plus `uich_l10n_slug`.
		 */
		private static function slug_rows( $lang, $slug, $where, $limit ) {
			global $wpdb;
			$table  = Uich_L10n_Schema::units_table();
			$states = implode( ',', array_fill( 0, count( Uich_L10n_Units::VISIBLE ), '%s' ) );
			$join   = $wpdb->prepare( "LEFT JOIN {$table} s ON ( s.object_type = 'post' AND s.object_id = p.ID AND s.lang = %s AND s.ukey = 'f:slug' AND s.state IN ({$states}) )", array_merge( array( (string) $lang ), Uich_L10n_Units::VISIBLE ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table from the schema; one %s per state.
			$limit  = (int) $limit > 0 ? ' LIMIT ' . (int) $limit : '';
			if ( ! Uich_L10n_Slug_Map::ready() ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $join and $where are prepared.
				return (array) $wpdb->get_results( $wpdb->prepare( "SELECT p.*, s.value AS uich_l10n_slug FROM {$wpdb->posts} p {$join} WHERE {$where} AND ( p.post_name = %s OR s.value = %s ) ORDER BY p.post_status = 'publish' DESC, p.ID ASC{$limit}", $slug, $slug ), ARRAY_A );
			}
			$map  = Uich_L10n_Schema::slugs_table();
			$keys = array_values( array_unique( array( Uich_L10n_Slug_Map::key( $slug ), substr( (string) $slug, 0, Uich_L10n_Slug_Map::MAX ) ) ) );
			$kin  = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tables from $wpdb / the schema; $join and $where are prepared; one %s per key.
			$sql = $wpdb->prepare(
				"( SELECT p.*, s.value AS uich_l10n_slug FROM {$wpdb->posts} p {$join} WHERE p.post_name = %s AND {$where} )
				UNION
				( SELECT p.*, s.value AS uich_l10n_slug FROM {$map} m INNER JOIN {$wpdb->posts} p ON ( p.ID = m.object_id ) {$join} WHERE m.lang = %s AND m.slug IN ({$kin}) AND m.object_type = 'post' AND s.value = %s AND {$where} )
				ORDER BY post_status = 'publish' DESC, ID ASC{$limit}",
				array_merge( array( $slug, (string) $lang ), $keys, array( $slug ) )
			);
			// phpcs:enable
			return (array) $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		}

		/**
		 * Routing rows (every post column plus `uich_l10n_slug`) as { ID, post_name,
		 * post_status, post_type, slug }; each post goes to the post cache when it
		 * is not there, so get_page_uri() and the main query's later reads find it.
		 *
		 * @param array[] $rows Rows.
		 * @return array[]
		 */
		private static function prime_rows( array $rows ) {
			$out = array();
			foreach ( $rows as $row ) {
				$slug = isset( $row['uich_l10n_slug'] ) ? $row['uich_l10n_slug'] : null;
				unset( $row['uich_l10n_slug'] );
				$id = (int) $row['ID'];
				if ( $id > 0 && false === wp_cache_get( $id, 'posts' ) ) {
					wp_cache_add( $id, sanitize_post( (object) $row, 'raw' ), 'posts' );
				}
				$out[] = array(
					'ID'          => $id,
					'post_name'   => (string) $row['post_name'],
					'post_status' => (string) $row['post_status'],
					'post_type'   => (string) $row['post_type'],
					'slug'        => $slug,
				);
			}
			return $out;
		}

		/**
		 * Rows a lookup already read for a later one: "type|parent|segment" => rows.
		 *
		 * @var array<string,array[]>
		 */
		private static $known = array();

		/**
		 * The post request() will move the visitor to (0 = none; tests).
		 *
		 * @return int
		 */
		public static function pending() {
			return (int) self::$redirect;
		}

		/**
		 * The post request() resolved from a path in the request language (0 = none).
		 *
		 * @return int
		 */
		public static function found() {
			return (int) self::$found;
		}

		/**
		 * Resolve a non-hierarchical slug (`name`, a CPT query var).
		 *
		 * @param array    $vars  Query vars.
		 * @param string   $var   Var holding the slug.
		 * @param string[] $types Post types.
		 * @param string   $lang  Language code.
		 * @return array
		 */
		private static function resolve_name( array $vars, $var, array $types, $lang ) {
			global $wpdb;
			$slug = sanitize_title_for_query( rawurldecode( (string) $vars[ $var ] ) );
			if ( '' === $slug || ! $types ) {
				return $vars;
			}
			++self::$lookups;
			$in = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			// A bare `name` (/%postname%/) may be a top-level page in the language too: request() tries the
			// path as a page next, so those rows come with this query (one routing query, not two).
			$pages = 'name' === $var && ! isset( $vars['post_type'] ) && false === strpos( $slug, '/' ) && ! in_array( 'page', $types, true ) && Uich_L10n_Overlay_Posts::is_type( 'page' );
			$also  = $pages ? " OR ( p.post_type = 'page' AND p.post_parent = 0 )" : '';
			// Stored slugs are percent-encoded like $slug.
			$all  = self::slug_rows( $lang, $slug, $wpdb->prepare( "( p.post_type IN ({$in}){$also} ) AND p.post_status NOT IN ('trash','auto-draft','inherit')", $types ), 20 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One %s per type; $also is a fixed fragment.
			$rows = array();
			foreach ( self::prime_rows( (array) $all ) as $row ) {
				if ( $pages && 'page' === $row['post_type'] ) {
					self::$known[ 'page|0|' . $slug ][] = $row; // For resolve_path(): no second query.
					continue;
				}
				$rows[] = $row;
			}
			if ( $pages && ! isset( self::$known[ 'page|0|' . $slug ] ) ) {
				self::$known[ 'page|0|' . $slug ] = array();
			}
			foreach ( (array) $rows as $row ) {
				if ( null !== $row['slug'] && sanitize_title( (string) $row['slug'] ) === sanitize_title( rawurldecode( $slug ) ) ) {
					self::$found = (int) $row['ID'];
					self::$asked = (string) $vars[ $var ];
					if ( '' === (string) $row['post_name'] ) {
						return self::by_id( $vars, $var, (string) $row['post_type'], (int) $row['ID'] );
					}
					$vars[ $var ] = (string) $row['post_name'];
					if ( 'name' === $var && isset( $vars['post_type'] ) && is_string( $vars['post_type'] ) ) {
						$obj = get_post_type_object( $vars['post_type'] );
						if ( $obj && $obj->query_var && isset( $vars[ $obj->query_var ] ) ) {
							$vars[ $obj->query_var ] = (string) $row['post_name'];
						}
					} elseif ( 'name' !== $var && isset( $vars['name'] ) ) {
						$vars['name'] = (string) $row['post_name'];
					}
					return $vars;
				}
			}
			foreach ( (array) $rows as $row ) {
				if ( (string) $row['post_name'] === $slug ) {
					self::$found = (int) $row['ID'];
				}
				if ( (string) $row['post_name'] === $slug && null !== $row['slug'] && '' !== (string) $row['slug'] && sanitize_title( (string) $row['slug'] ) !== $slug ) {
					self::$redirect = (int) $row['ID'];
					self::$asked    = (string) $vars[ $var ];
					break;
				}
			}
			return $vars;
		}

		/**
		 * Query vars that ask for one post by ID instead of by its path. A post never
		 * published (a draft) can have no slug of its own yet: its empty path would ask
		 * for the front page.
		 * By ID, the main query's status check applies: a visitor gets a 404, an editor
		 * sees the draft.
		 *
		 * @param array  $vars Query vars.
		 * @param string $var  Var holding the path or slug.
		 * @param string $type Post type.
		 * @param int    $id   Post ID.
		 * @return array
		 */
		private static function by_id( array $vars, $var, $type, $id ) {
			unset( $vars[ $var ], $vars['name'], $vars['pagename'] );
			if ( 'page' === $type ) {
				$vars['page_id'] = (int) $id;
			} else {
				$vars['p']         = (int) $id;
				$vars['post_type'] = (string) $type;
			}
			return $vars;
		}

		/**
		 * `template_redirect` (8): one 301 to the post's address in the language.
		 *
		 * @return void
		 */
		public static function redirect() {
			$id = (int) self::$redirect;
			if ( $id <= 0 && self::$found > 0 && '' !== self::$asked && Uich_L10n_Overlay_Posts::excluded( self::$found ) ) {
				$id = (int) self::$found; // A page that is not translated has one address per language, with its own slug: a slug it was given in the language goes there.
			}
			if ( $id <= 0 || is_404() || Uich_L10n_Context::is_default() ) {
				return;
			}
			if ( Uich_L10n_Router::excluded_request() ) {
				return; // An excluded address under a prefix stays where it is and shows the original (as keep_excluded()).
			}
			if ( in_array( get_post_status( $id ), array( 'draft', 'pending', 'auto-draft', 'future' ), true ) ) {
				return; // A post not yet published has no pretty address (get_permalink() gives ?page_id=); show it where it was asked, as in the default language.
			}
			$url = (string) get_permalink( $id );
			if ( '' !== $url ) {
				Uich_L10n_Router::go( Uich_L10n_Router::keep_request( $url, self::$asked ) );
			}
		}

		/**
		 * `posts_search`: a search on a secondary request also matches the
		 * visible text units of that language (one sub-select per term).
		 *
		 * @param string   $search Search SQL (" AND (...)").
		 * @param WP_Query $query  Query.
		 * @return string
		 */
		public static function search( $search, $query ) {
			global $wpdb;
			if ( Uich_L10n_Context::is_default() || '' === trim( (string) $search ) || ! $query instanceof WP_Query ) {
				return $search;
			}
			$pw = "{$wpdb->posts}.post_password = ''";
			if ( ! preg_match( '/^\s*AND\s+\((.*?)\)\s*(AND\s+\(' . preg_quote( $pw, '/' ) . '\)\s*)?$/s', (string) $search, $m ) ) {
				return $search;
			}
			$terms = array();
			foreach ( (array) $query->get( 'search_terms' ) as $term ) {
				$term = (string) $term;
				if ( '' !== $term && '-' !== $term[0] ) {
					$terms[] = $term;
				}
			}
			$types = Uich_L10n_Languages::post_types();
			if ( ! $terms || ! $types ) {
				return $search;
			}
			$table  = Uich_L10n_Schema::units_table();
			$states = implode( ',', array_fill( 0, count( Uich_L10n_Units::VISIBLE ), '%s' ) );
			$in     = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			$lang   = Uich_L10n_Context::current();
			$parts  = array( $wpdb->prepare( "{$wpdb->posts}.post_type IN ({$in})", $types ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( $terms as $term ) {
				// Language, then text, first: the sub-select scans the table, and a row that fails
				// these two is rejected before the state and key tests (about 5 ms less per
				// term on 92k units). Same rows match as before.
				$parts[] = $wpdb->prepare(
					"{$wpdb->posts}.ID IN (SELECT object_id FROM {$table} WHERE lang = %s AND value LIKE %s AND object_type = 'post' AND state IN ({$states}) AND ukey NOT LIKE %s AND ukey NOT LIKE %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					array_merge( array( $lang, '%' . $wpdb->esc_like( $term ) . '%' ), Uich_L10n_Units::VISIBLE, array( 'f:slug%', '%@%' ) )
				);
			}
			return ' AND ((' . $m[1] . ') OR (' . implode( ' AND ', $parts ) . ')) ' . ( empty( $m[2] ) ? '' : $m[2] );
		}

		/**
		 * `posts_search` (21): a post that is not live in the request language
		 * (untranslated, switched off, excluded) is not found by a search there.
		 *
		 * @param string   $search Search SQL.
		 * @param WP_Query $query  Query.
		 * @return string
		 */
		public static function search_live( $search, $query ) {
			$searching = '' !== trim( (string) $search );
			return self::live_only( $search, $query, $searching );
		}

		/**
		 * `posts_where` (21): a feed in a secondary language lists only posts live there,
		 * as sitemaps, hreflang and search do: an untranslated post's
		 * address in the language is noindex, so the feed does not announce it. Comment feeds are
		 * left alone.
		 *
		 * @param string   $where WHERE SQL.
		 * @param WP_Query $query Query.
		 * @return string
		 */
		public static function feed_live( $where, $query ) {
			$feed = $query instanceof WP_Query && $query->is_main_query() && $query->is_feed() && ! $query->is_comment_feed();
			return self::live_only( $where, $query, $feed );
		}

		/**
		 * An SQL condition appended to a query: posts of translated types only when live in the
		 * request language.
		 *
		 * @param string   $sql   SQL so far.
		 * @param WP_Query $query Query.
		 * @param bool     $apply Whether this query is one to limit.
		 * @return string
		 */
		private static function live_only( $sql, $query, $apply ) {
			global $wpdb;
			if ( ! $apply || Uich_L10n_Context::is_default() || ! $query instanceof WP_Query ) {
				return $sql;
			}
			$types = Uich_L10n_Languages::post_types();
			if ( ! $types ) {
				return $sql;
			}
			$in = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table from $wpdb; one %s per type; live_sql() is prepared.
			return $sql . $wpdb->prepare( " AND ( {$wpdb->posts}.post_type NOT IN ({$in}) OR ", $types ) . Uich_L10n_Overlay_Posts::live_sql( Uich_L10n_Context::current(), "{$wpdb->posts}.ID", true ) . ' ) ';
		}

		/**
		 * `template_redirect` (9): a 404 in a secondary language whose last path
		 * segment is a former slug of a post in that language (a person changed
		 * it: `uichemy/l10n/slug_changed`) moves permanently to the post's address
		 * now. One query, on 404s only.
		 *
		 * @return void
		 */
		public static function old_slug() {
			global $wpdb;
			if ( ! is_404() || Uich_L10n_Context::is_default() ) {
				return;
			}
			$path = trim( (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '', PHP_URL_PATH ), '/' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only its last segment is used, sanitized.
			$last = sanitize_title( rawurldecode( (string) substr( $path, (int) strrpos( '/' . $path, '/' ) ) ) );
			if ( '' === $last ) {
				return;
			}
			$lang = Uich_L10n_Context::current();
			$ids  = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", Uich_L10n_Overlay_Posts::META_OLD_SLUG, $lang . ':' . $last ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			foreach ( (array) $ids as $id ) {
				if ( 'publish' === get_post_status( (int) $id ) && Uich_L10n_Overlay_Posts::is_overlay( (int) $id ) ) {
					$url = (string) get_permalink( (int) $id );
					if ( '' !== $url ) {
						$query = (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '', PHP_URL_QUERY ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Passed through add_query_arg's parser.
						Uich_L10n_Router::no_store();
						wp_safe_redirect( '' === $query ? $url : $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . $query, 301, 'UiChemy' );
						exit;
					}
				}
			}
		}

		/**
		 * The hreflang / switcher addresses of an overlay post: its address in every
		 * language where it is live ('' elsewhere). The posts page is listed in
		 * every language.
		 *
		 * @param WP_Post $post       Queried post.
		 * @param array   $out        code => ''.
		 * @param bool    $posts_page Whether it is the posts page.
		 * @return array
		 */
		public static function alternates( WP_Post $post, array $out, $posts_page = false ) {
			$langs = array_values( array_filter( array_map( 'strval', array_keys( $out ) ), array( 'Uich_L10n_Languages', 'is_secondary' ) ) );
			// One units query for every language, the post and its ancestors (their slugs are in its
			// address), instead of one per language.
			$ids = array( (int) $post->ID );
			if ( $post->post_parent && is_post_type_hierarchical( $post->post_type ) ) {
				$ids = array_merge( $ids, array_map( 'intval', get_post_ancestors( $post ) ) );
			}
			Uich_L10n_Overlay_Posts::load_langs( $ids, $langs );
			foreach ( array_keys( $out ) as $code ) {
				if ( $posts_page || Uich_L10n_Overlay_Posts::live( (int) $post->ID, (string) $code ) ) {
					$out[ $code ] = Uich_L10n_Overlay_Posts::link_in( (int) $post->ID, (string) $code ); // The memo's post: no read per language.
				}
			}
			return $out;
		}

		/**
		 * Test seam.
		 *
		 * @return void
		 */
		public static function reset() {
			self::$redirect = 0;
			self::$asked    = '';
			self::$lookups  = 0;
			self::$found    = 0;
			self::$known    = array();
		}
	}
}
