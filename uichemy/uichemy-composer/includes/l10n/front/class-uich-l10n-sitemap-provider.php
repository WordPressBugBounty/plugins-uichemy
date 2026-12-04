<?php
/**
 * UiChemy Multilingual: the sitemap provider of one language (published posts at
 * their addresses there). Loaded by class-uich-l10n-sitemaps.php.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Sitemap_Provider' ) && class_exists( 'WP_Sitemaps_Provider' ) ) {

	/**
	 * Published posts of one language, at their addresses there.
	 */
	class Uich_L10n_Sitemap_Provider extends WP_Sitemaps_Provider {

		/**
		 * Language code.
		 *
		 * @var string
		 */
		private $lang;

		/**
		 * Constructor.
		 *
		 * @param string $lang Language code.
		 */
		public function __construct( $lang ) {
			$this->lang        = (string) $lang;
			$this->name        = Uich_L10n_Sitemaps::name_for( $lang );
			$this->object_type = $this->name;
		}

		/**
		 * Sub-sitemaps: translated post types, public overlay post types and
		 * translated taxonomies (prefixed "tax-").
		 *
		 * @return array<string,object>
		 */
		public function get_object_subtypes() {
			$out  = array();
			$seo  = class_exists( 'Uich_L10n_Compat_Seo' );
			$core = array(
				'post' => self::core_listed( 'post' ),
				'tax'  => self::core_listed( 'tax' ),
			);
			$keep = function ( $kind, $name ) use ( $seo, $core ) {
				if ( ! isset( $core[ $kind ][ $name ] ) ) {
					return false; // Not in the default sitemap: not in a language one either.
				}
				return ! $seo || Uich_L10n_Compat_Seo::sitemap_allows( $kind, $name );
			};
			foreach ( Uich_L10n_Languages::post_types() as $type ) {
				$obj = get_post_type_object( $type );
				if ( $obj && $keep( 'post', $type ) ) {
					$out[ $type ] = $obj;
				}
			}
			foreach ( Uich_L10n_Languages::overlay_post_types() as $type ) {
				$obj = get_post_type_object( $type );
				if ( $obj && ! empty( $obj->public ) && is_post_type_viewable( $obj ) && ! isset( $out[ $type ] ) && $keep( 'post', $type ) ) {
					$out[ $type ] = $obj;
				}
			}
			foreach ( Uich_L10n_Languages::taxonomies() as $tax ) {
				$obj = get_taxonomy( $tax );
				if ( class_exists( 'Uich_L10n_Head' ) && ! Uich_L10n_Head::translated_taxonomy( $tax ) ) {
					continue; // Only on untranslated post types.
				}
				if ( $obj && is_taxonomy_viewable( $obj ) && $keep( 'tax', $tax ) ) {
					$out[ 'tax-' . $tax ] = $obj;
				}
			}
			return $out;
		}

		/**
		 * Post types ('post') or taxonomies ('tax') the default sitemap lists, as a set: core's
		 * own provider's sub-sitemaps when core's sitemaps are on (none when a plugin removed
		 * that provider), else core's rules (public, viewable, its filters).
		 *
		 * @param string $kind post | tax.
		 * @return array<string,bool>
		 */
		private static function core_listed( $kind ) {
			$names = null;
			if ( function_exists( 'wp_sitemaps_get_server' ) ) {
				$server = wp_sitemaps_get_server();
				if ( $server->sitemaps_enabled() && isset( $server->registry ) && is_object( $server->registry ) ) {
					$provider = $server->registry->get_provider( 'post' === $kind ? 'posts' : 'taxonomies' );
					$names    = $provider ? array_keys( (array) $provider->get_object_subtypes() ) : array();
				}
			}
			if ( null === $names ) {
				if ( 'post' === $kind ) {
					$types = get_post_types( array( 'public' => true ), 'objects' );
					unset( $types['attachment'] );
					/** This filter is documented in wp-includes/sitemaps/providers/class-wp-sitemaps-posts.php */
					$names = array_keys( (array) apply_filters( 'wp_sitemaps_post_types', array_filter( $types, 'is_post_type_viewable' ) ) );
				} else {
					/** This filter is documented in wp-includes/sitemaps/providers/class-wp-sitemaps-taxonomies.php */
					$names = array_keys( (array) apply_filters( 'wp_sitemaps_taxonomies', array_filter( get_taxonomies( array( 'public' => true ), 'objects' ), 'is_taxonomy_viewable' ) ) );
				}
			}
			return array_fill_keys( array_map( 'strval', $names ), true );
		}

		/**
		 * One page of URLs.
		 *
		 * @param int    $page_num       Page.
		 * @param string $object_subtype Sub-sitemap.
		 * @return array[]
		 */
		public function get_url_list( $page_num, $object_subtype = '' ) {
			$types = $this->get_object_subtypes();
			if ( ! isset( $types[ $object_subtype ] ) ) {
				return array();
			}
			$per    = wp_sitemaps_get_max_urls( 'post' );
			$offset = max( 0, ( (int) $page_num - 1 ) * $per );
			if ( 0 === strpos( $object_subtype, 'tax-' ) ) {
				return $this->term_urls( substr( $object_subtype, 4 ), $per, $offset );
			}
			$ids  = $this->overlay_ids( $object_subtype, $per, $offset );
			$home = $this->home_entry( $page_num, $object_subtype );
			if ( ! $ids ) {
				return $home;
			}
			// One query each for the posts and their terms (permalinks may name a category), and one
			// for their slug units in the language (get_permalink() would otherwise read them
			// post by post). Only the slug: an address needs nothing else, and every unit's text of
			// 2,000 posts cost 48 MB on 5k posts. Meta is not primed, as core's sitemap.
			_prime_post_caches( $ids, true, false );
			Uich_L10n_Overlay_Posts::load_slugs( $ids, $this->lang );
			$units   = $this->units_modified( $ids );
			$entries = array();
			Uich_L10n_Context::push( $this->lang );
			try {
				foreach ( $ids as $id ) {
					$post = get_post( $id );
					if ( ! $post ) {
						continue;
					}
					$when      = isset( $units[ $id ] ) && $units[ $id ] > $post->post_modified_gmt ? $units[ $id ] : $post->post_modified_gmt;
					$entries[] = array(
						array(
							'loc'     => (string) get_permalink( $post ),
							'lastmod' => wp_date( DATE_W3C, strtotime( $when . ' UTC' ) ),
						),
						$post,
					);
				}
				Uich_L10n_Overlay_Posts::forget_slugs( $this->lang ); // A filter below that reads a post's text loads it whole.
				$out = $home;
				foreach ( $entries as $pair ) {
					/** This filter is documented in wp-includes/sitemaps/providers/class-wp-sitemaps-posts.php */
					$out[] = apply_filters( 'wp_sitemaps_posts_entry', $pair[0], $pair[1], $object_subtype );
				}
			} finally {
				Uich_L10n_Overlay_Posts::forget_slugs( $this->lang );
				Uich_L10n_Context::pop();
			}
			return $out;
		}

		/**
		 * The language home as the first URL of the first page sitemap when the home shows the
		 * latest posts, as core's default page sitemap lists "/" (a static front page is a page,
		 * listed with the others).
		 *
		 * @param int    $page_num       Page.
		 * @param string $object_subtype Sub-sitemap.
		 * @return array[] Zero or one entry.
		 */
		private function home_entry( $page_num, $object_subtype ) {
			if ( 'page' !== $object_subtype || 1 !== (int) $page_num || 'posts' !== get_option( 'show_on_front' ) ) {
				return array();
			}
			Uich_L10n_Context::push( $this->lang );
			try {
				$entry = array( 'loc' => home_url( '/' ) );
				$when  = get_lastpostmodified( 'gmt' );
				if ( $when ) {
					$entry['lastmod'] = wp_date( DATE_W3C, strtotime( $when . ' UTC' ) );
				}
				/** This filter is documented in wp-includes/sitemaps/providers/class-wp-sitemaps-posts.php */
				$entry = apply_filters( 'wp_sitemaps_posts_show_on_front_entry', $entry );
			} finally {
				Uich_L10n_Context::pop();
			}
			return is_array( $entry ) && ! empty( $entry['loc'] ) ? array( $entry ) : array();
		}

		/**
		 * The last change of each post's units in the language (GMT), one query.
		 *
		 * @param int[] $ids Post IDs.
		 * @return array<int,string> ID => 'Y-m-d H:i:s'.
		 */
		private function units_modified( array $ids ) {
			global $wpdb;
			if ( ! $ids ) {
				return array();
			}
			$table = Uich_L10n_Schema::units_table();
			$in    = implode( ',', array_map( 'intval', $ids ) );
			$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT object_id, MAX(updated_at) AS at FROM {$table} WHERE object_type = 'post' AND lang = %s AND object_id IN ({$in}) AND updated_at IS NOT NULL GROUP BY object_id", $this->lang ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table from $wpdb, IDs are integers.
				ARRAY_A
			);
			$out   = array();
			foreach ( (array) $rows as $row ) {
				$out[ (int) $row['object_id'] ] = (string) $row['at'];
			}
			return $out;
		}

		/**
		 * Pages of a sub-sitemap and the lastmod of its newest URL (W3C), for an
		 * SEO plugin's index: two queries for a post type, three for a taxonomy.
		 *
		 * @param string $object_subtype Sub-sitemap.
		 * @return array array( pages, lastmod ).
		 */
		public function summary( $object_subtype ) {
			global $wpdb;
			$types = $this->get_object_subtypes();
			if ( ! isset( $types[ $object_subtype ] ) ) {
				return array( 0, '' );
			}
			if ( 0 === strpos( $object_subtype, 'tax-' ) ) {
				$terms = (int) wp_count_terms(
					array(
						'taxonomy'   => substr( $object_subtype, 4 ),
						'hide_empty' => true,
					)
				);
				return array( (int) ceil( $terms / wp_sitemaps_get_max_urls( 'post' ) ), $this->taxonomy_lastmod( substr( $object_subtype, 4 ) ), $terms );
			}
			$where = $wpdb->prepare( "post_type = %s AND post_status = 'publish' AND post_password = ''", $object_subtype ) . $this->named( $object_subtype ) . $this->noindex() . $this->left_out();
			$row   = $wpdb->get_row( "SELECT COUNT(*) AS n, MAX(post_modified_gmt) AS at FROM {$wpdb->posts} WHERE {$where}", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Prepared above.
			$count = $row ? (int) $row['n'] : 0;
			if ( ! $count ) {
				return array( 0, '' );
			}
			$table = Uich_L10n_Schema::units_table();
			$lang  = $wpdb->prepare( 'lang = %s', $this->lang );
			$units = (string) $wpdb->get_var( "SELECT MAX(updated_at) FROM {$table} WHERE object_type = 'post' AND {$lang} AND object_id IN ( SELECT ID FROM {$wpdb->posts} WHERE {$where} )" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Each part prepared above.

			$at = $units > (string) $row['at'] ? $units : (string) $row['at'];
			return array( (int) ceil( $count / wp_sitemaps_get_max_urls( 'post' ) ), '' !== $at ? wp_date( DATE_W3C, strtotime( $at . ' UTC' ) ) : '', $count );
		}

		/**
		 * Pages of a sub-sitemap.
		 *
		 * @param string $object_subtype Sub-sitemap.
		 * @return int
		 */
		public function get_max_num_pages( $object_subtype = '' ) {
			global $wpdb;
			$types = $this->get_object_subtypes();
			if ( ! isset( $types[ $object_subtype ] ) ) {
				return 0;
			}
			if ( 0 === strpos( $object_subtype, 'tax-' ) ) {
				$count = (int) wp_count_terms(
					array(
						'taxonomy'   => substr( $object_subtype, 4 ),
						'hide_empty' => true,
					)
				);
			} else {
				$count = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' AND post_password = ''" . $this->named( $object_subtype ) . $this->noindex() . $this->left_out(), $object_subtype ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- named() is prepared, noindex() constant.
				);
			}
			return (int) ceil( $count / wp_sitemaps_get_max_urls( 'post' ) );
		}

		/**
		 * For products: only those whose name has a translation in this
		 * language (the others are not indexed there). A prepared SQL condition.
		 *
		 * @param string $type Post type.
		 * @return string
		 */
		private function named( $type ) {
			global $wpdb;
			$posts = Uich_L10n_Overlay_Posts::is_type( $type );
			if ( 'product' !== $type && ! $posts ) {
				return '';
			}
			$table = Uich_L10n_Schema::units_table();
			$in    = implode( ',', array_fill( 0, count( Uich_L10n_Units::VISIBLE ), '%s' ) );
			if ( ! $posts ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Table name from $wpdb; one %s per state.
				$sql = $wpdb->prepare( " AND ID IN ( SELECT object_id FROM {$table} WHERE object_type = 'post' AND lang = %s AND ukey = 'f:post_title' AND value <> '' AND state IN ({$in}) )", array_merge( array( $this->lang ), Uich_L10n_Units::VISIBLE ) );
				// Products kept in the original are not in the language's sitemap.
				$off = class_exists( 'Uich_L10n_Exclusions' ) ? array_filter( array_map( 'intval', Uich_L10n_Exclusions::excluded_ids() ) ) : array();
				return $off ? $sql . ' AND ID NOT IN (' . implode( ',', $off ) . ')' : $sql;
			}
			// Live in the language only (Uich_L10n_Overlay_Posts::live()).
			return ' AND ' . Uich_L10n_Overlay_Posts::live_sql( $this->lang, 'ID', true );
		}

		/**
		 * Posts the SEO plugin marks noindex left out: an SQL condition
		 * on `ID` without placeholders ('' without an SEO plugin).
		 *
		 * @return string
		 */
		private function noindex() {
			return class_exists( 'Uich_L10n_Compat_Seo' ) ? Uich_L10n_Compat_Seo::sitemap_post_sql( 'ID' ) : '';
		}

		/**
		 * Posts that are never indexed and so never listed: WooCommerce's cart,
		 * checkout and account pages (WooCommerce marks them noindex), plus anything added through
		 * `uichemy/l10n/sitemap_exclude_ids`. An SQL condition on `ID` ('' when there is none).
		 *
		 * @return string
		 */
		private function left_out() {
			$ids = array();
			if ( function_exists( 'wc_get_page_id' ) ) {
				foreach ( array( 'cart', 'checkout', 'myaccount' ) as $page ) {
					$ids[] = (int) wc_get_page_id( $page );
				}
			}
			/**
			 * Filters the post IDs left out of every language sitemap.
			 *
			 * @param int[]  $ids  Post IDs.
			 * @param string $lang Language code.
			 */
			$ids = array_filter( array_map( 'intval', (array) apply_filters( 'uichemy/l10n/sitemap_exclude_ids', $ids, $this->lang ) ) );
			return $ids ? ' AND ID NOT IN (' . implode( ',', array_unique( $ids ) ) . ')' : '';
		}

		/**
		 * The newest change among a taxonomy's terms in the language (W3C, '' when none):
		 * their newest published post or the last change of their units. Two queries.
		 *
		 * @param string $taxonomy Taxonomy.
		 * @return string
		 */
		private function taxonomy_lastmod( $taxonomy ) {
			global $wpdb;
			$table = Uich_L10n_Schema::units_table();
			$posts = (string) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT MAX(p.post_modified_gmt) FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id WHERE tt.taxonomy = %s AND p.post_status = 'publish'", (string) $taxonomy )
			);
			$units = (string) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT MAX(u.updated_at) FROM {$table} u INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = u.object_id WHERE u.object_type = 'term' AND u.lang = %s AND tt.taxonomy = %s", $this->lang, (string) $taxonomy ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb.
			);
			$at    = $units > $posts ? $units : $posts;
			return '' !== $at && '0000-00-00 00:00:00' !== $at ? wp_date( DATE_W3C, strtotime( $at . ' UTC' ) ) : '';
		}

		/**
		 * Published posts of an overlay type, oldest first.
		 *
		 * @param string $type   Post type.
		 * @param int    $limit  Rows.
		 * @param int    $offset Offset.
		 * @return int[]
		 */
		private function overlay_ids( $type, $limit, $offset ) {
			global $wpdb;
			$col = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' AND post_password = ''" . $this->named( $type ) . $this->noindex() . $this->left_out() . ' ORDER BY ID ASC LIMIT %d OFFSET %d', $type, (int) $limit, (int) $offset ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- named() is prepared, noindex() constant.
			);
			return array_map( 'intval', (array) $col );
		}

		/**
		 * Non-empty terms of a taxonomy at their addresses in the language.
		 *
		 * @param string $taxonomy Taxonomy.
		 * @param int    $limit    Rows.
		 * @param int    $offset   Offset.
		 * @return array[]
		 */
		private function term_urls( $taxonomy, $limit, $offset ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => true,
					'orderby'    => 'term_id',
					'number'     => (int) $limit,
					'offset'     => (int) $offset,
				)
			);
			if ( ! is_array( $terms ) || ! $terms ) {
				return array();
			}
			$when = $this->terms_modified( $terms );
			$out  = array();
			Uich_L10n_Context::push( $this->lang );
			try {
				foreach ( $terms as $term ) {
					$link = get_term_link( $term );
					if ( is_string( $link ) ) {
						$entry = array( 'loc' => $link );
						if ( isset( $when[ (int) $term->term_id ] ) ) {
							$entry['lastmod'] = wp_date( DATE_W3C, strtotime( $when[ (int) $term->term_id ] . ' UTC' ) );
						}
						/** This filter is documented in wp-includes/sitemaps/providers/class-wp-sitemaps-taxonomies.php */
						$out[] = apply_filters( 'wp_sitemaps_taxonomies_entry', $entry, $term->term_id, $taxonomy, $term );
					}
				}
			} finally {
				Uich_L10n_Context::pop();
			}
			return $out;
		}

		/**
		 * The last change of each term in the language (GMT): its newest published
		 * post, or the last change of its units when later. Two queries.
		 *
		 * @param WP_Term[] $terms Terms.
		 * @return array<int,string> term ID => 'Y-m-d H:i:s'.
		 */
		private function terms_modified( array $terms ) {
			global $wpdb;
			$by_tt = array();
			foreach ( $terms as $term ) {
				$by_tt[ (int) $term->term_taxonomy_id ] = (int) $term->term_id;
			}
			if ( ! $by_tt ) {
				return array();
			}
			$out  = array();
			$tts  = implode( ',', array_map( 'intval', array_keys( $by_tt ) ) );
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				"SELECT tr.term_taxonomy_id AS tt, MAX(p.post_modified_gmt) AS at FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id WHERE tr.term_taxonomy_id IN ({$tts}) AND p.post_status = 'publish' GROUP BY tr.term_taxonomy_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integers.
				ARRAY_A
			);
			foreach ( (array) $rows as $row ) {
				if ( isset( $by_tt[ (int) $row['tt'] ] ) && '' !== (string) $row['at'] ) {
					$out[ $by_tt[ (int) $row['tt'] ] ] = (string) $row['at'];
				}
			}
			$table = Uich_L10n_Schema::units_table();
			$ids   = implode( ',', array_map( 'intval', array_values( $by_tt ) ) );
			$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT object_id, MAX(updated_at) AS at FROM {$table} WHERE object_type = 'term' AND lang = %s AND object_id IN ({$ids}) AND updated_at IS NOT NULL GROUP BY object_id", $this->lang ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table from $wpdb, IDs are integers.
				ARRAY_A
			);
			foreach ( (array) $rows as $row ) {
				$id = (int) $row['object_id'];
				if ( ! isset( $out[ $id ] ) || (string) $row['at'] > $out[ $id ] ) {
					$out[ $id ] = (string) $row['at'];
				}
			}
			return $out;
		}
	}
}
