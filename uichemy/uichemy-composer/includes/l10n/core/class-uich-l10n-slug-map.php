<?php
/**
 * UiChemy Multilingual: translated slug map.
 *
 * The translated slug of a post is a unit (`f:slug`) whose value is a longtext
 * column with no index, so finding the post that holds a slug in a language
 * meant a LIKE over every slug unit. This keeps an indexed copy: one row per
 * post and language in `{prefix}uich_l10n_slugs` (schema 5) holding
 * sanitize_title() of the slug unit while it is shown (Uich_L10n_Units::VISIBLE).
 *
 * - Kept in sync by `uichemy/l10n/units_changed`, which Uich_L10n_Units::flush()
 *   fires after every write of a post's units (the pipeline, the editor, WP-CLI,
 *   the direct slug UPDATEs, which flush right after).
 * - Filled once per site from the stored units by a batched pass on back-end and
 *   cron requests (maybe_backfill()); until it is done, ready() is false and the
 *   readers keep their old LIKE lookup.
 * - A candidate index only: readers still join the slug unit and compare its
 *   sanitize_title() exactly, so a stale row can never route to the wrong post.
 *
 * Posts, and terms: a term archive asked by its translated slug on
 * a site with more term units than the overlay loads at once
 * (Uich_L10n_Units::terms_many()) is found by the map's index (terms()), not
 * by reading every term unit. Terms have their own backfill flag (DONE_TERMS).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Slug_Map' ) ) {

	/**
	 * Translated slug map.
	 */
	final class Uich_L10n_Slug_Map {

		/**
		 * Option (autoloaded): 'done' once the map was filled from the stored
		 * units, else the last units.id the backfill has read.
		 */
		const DONE = 'uich_l10n_slug_map';

		/**
		 * Option (autoloaded): as DONE, for the term rows (added after the post rows
		 * shipped, so a site whose posts are done still fills its terms once).
		 */
		const DONE_TERMS = 'uich_l10n_slug_map_terms';

		/**
		 * Unit rows the backfill reads per batch, and batches per request.
		 */
		const BATCH   = 1000;
		const BATCHES = 20;

		/**
		 * Length of the slug column (post_name's).
		 */
		const MAX = 200;

		/**
		 * Whether readers may use the map (table there, backfill done). Reads
		 * the autoloaded settings and option only: no query on a page view.
		 *
		 * @return bool
		 */
		public static function ready() {
			return Uich_L10n_Schema::has_slugs() && 'done' === (string) get_option( self::DONE, '' );
		}

		/**
		 * Whether term readers may use the map.
		 *
		 * @return bool
		 */
		public static function ready_terms() {
			return Uich_L10n_Schema::has_slugs() && 'done' === (string) get_option( self::DONE_TERMS, '' );
		}

		/**
		 * Translated term slugs of a language among some slugs, found by the map's
		 * index and checked on each term's slug unit; and, for slugs that are a
		 * term's own, its translated slug. One query; bounded by the slugs asked.
		 * Before the term backfill is done, the units are matched on their value.
		 *
		 * @param string   $lang   Language code.
		 * @param string[] $tokens Slugs from a request (sanitize_title()d).
		 * @return array{slugs:array,named:array} slugs: translated => { taxonomy => original };
		 *                                         named: taxonomy => { original => translated }.
		 */
		public static function terms( $lang, array $tokens ) {
			global $wpdb;
			$out    = array(
				'slugs' => array(),
				'named' => array(),
			);
			$tokens = array_values( array_unique( array_filter( array_map( 'strval', $tokens ), 'strlen' ) ) );
			if ( ! $tokens || '' === (string) $lang ) {
				return $out;
			}
			$units  = Uich_L10n_Schema::units_table();
			$states = implode( ',', array_fill( 0, count( Uich_L10n_Units::VISIBLE ), '%s' ) );
			$keys   = array_values( array_unique( array_map( array( __CLASS__, 'key' ), $tokens ) ) );
			$in_k   = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
			$in_t   = implode( ',', array_fill( 0, count( $tokens ), '%s' ) );
			if ( self::ready_terms() ) {
				$map   = Uich_L10n_Schema::slugs_table();
				$first = "SELECT u.value, t.slug AS term_slug, tt.taxonomy FROM {$map} m INNER JOIN {$units} u ON ( u.object_type = 'term' AND u.object_id = m.object_id AND u.lang = m.lang AND u.ukey = 'f:slug' AND u.state IN ({$states}) ) INNER JOIN {$wpdb->terms} t ON ( t.term_id = m.object_id ) INNER JOIN {$wpdb->term_taxonomy} tt ON ( tt.term_id = m.object_id ) WHERE m.lang = %s AND m.slug IN ({$in_k}) AND m.object_type = 'term'";
			} else {
				$first = "SELECT u.value, t.slug AS term_slug, tt.taxonomy FROM {$units} u INNER JOIN {$wpdb->terms} t ON ( t.term_id = u.object_id ) INNER JOIN {$wpdb->term_taxonomy} tt ON ( tt.term_id = u.object_id ) WHERE u.object_type = 'term' AND u.ukey = 'f:slug' AND u.state IN ({$states}) AND u.lang = %s AND u.value IN ({$in_k})";
			}
			// The terms whose own slug is asked, with their slug unit in the language (t.slug is indexed).
			$second = "SELECT u.value, t.slug AS term_slug, tt.taxonomy FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON ( tt.term_id = t.term_id ) INNER JOIN {$units} u ON ( u.object_type = 'term' AND u.object_id = t.term_id AND u.lang = %s AND u.ukey = 'f:slug' AND u.state IN ({$states}) ) WHERE t.slug IN ({$in_t})";
			$rows   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"( {$first} ) UNION ( {$second} ) LIMIT 200", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tables from $wpdb / the schema; one placeholder per value.
					array_merge( Uich_L10n_Units::VISIBLE, array( (string) $lang ), $keys, array( (string) $lang ), Uich_L10n_Units::VISIBLE, $tokens )
				),
				ARRAY_A
			);
			foreach ( (array) $rows as $row ) {
				$unit = array(
					'value' => (string) $row['value'],
					'ukey'  => 'f:slug',
				);
				if ( ! Uich_L10n_Units::shown( $unit ) ) {
					continue;
				}
				$translated = sanitize_title( (string) $row['value'] );
				if ( '' === $translated ) {
					continue;
				}
				if ( in_array( $translated, $tokens, true ) ) {
					$out['slugs'][ $translated ][ (string) $row['taxonomy'] ] = (string) $row['term_slug'];
				}
				$out['named'][ (string) $row['taxonomy'] ][ (string) $row['term_slug'] ] = $translated;
			}
			return $out;
		}

		/**
		 * The map's form of a slug: sanitize_title(), cut to the column.
		 *
		 * @param string $slug Slug or slug unit value.
		 * @return string
		 */
		public static function key( $slug ) {
			return substr( sanitize_title( (string) $slug ), 0, self::MAX );
		}

		/**
		 * `uichemy/l10n/units_changed`: store a post's shown slug per language,
		 * or drop the row when it has none. One read (units and map together);
		 * a write only when something differs.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code, '' for all.
		 * @return void
		 */
		public static function units_changed( $type, $id = 0, $lang = '' ) {
			global $wpdb;
			if ( ! in_array( $type, array( 'post', 'term' ), true ) || (int) $id <= 0 || ! Uich_L10n_Schema::has_slugs() ) {
				return;
			}
			$units = Uich_L10n_Schema::units_table();
			$map   = Uich_L10n_Schema::slugs_table();
			$one   = '' === (string) $lang ? '' : ' AND lang = %s';
			$args  = array( (string) $type, (int) $id );
			if ( '' !== $one ) {
				$args[] = (string) $lang;
			}
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"( SELECT 'u' AS src, lang, value, state FROM {$units} WHERE object_type = %s AND object_id = %d AND ukey = 'f:slug'{$one} ) UNION ALL ( SELECT 'm' AS src, lang, slug AS value, '' AS state FROM {$map} WHERE object_type = %s AND object_id = %d{$one} )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					array_merge( $args, $args )
				),
				ARRAY_A
			);
			$want = array();
			$have = array();
			foreach ( (array) $rows as $row ) {
				if ( 'm' === $row['src'] ) {
					$have[ (string) $row['lang'] ] = (string) $row['value'];
				} elseif ( in_array( (string) $row['state'], Uich_L10n_Units::VISIBLE, true ) ) {
					$slug = self::key( (string) $row['value'] );
					if ( '' !== $slug ) {
						$want[ (string) $row['lang'] ] = $slug;
					}
				}
			}
			$gone = array_keys( array_diff_key( $have, $want ) );
			if ( $gone ) {
				$in = implode( ',', array_fill( 0, count( $gone ), '%s' ) );
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$map} WHERE object_type = %s AND object_id = %d AND lang IN ({$in})", array_merge( array( (string) $type, (int) $id ), $gone ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			$put = array();
			foreach ( $want as $code => $slug ) {
				if ( ! isset( $have[ $code ] ) || $have[ $code ] !== $slug ) {
					$put[] = array( (int) $id, (string) $code, $slug );
				}
			}
			self::put( $put, (string) $type );
		}

		/**
		 * Upsert map rows.
		 *
		 * @param array[] $rows array( object_id, lang, slug ) each.
		 * @param string  $type Object type ('post' or 'term').
		 * @return bool Whether the rows were written (false on a database error).
		 */
		private static function put( array $rows, $type = 'post' ) {
			global $wpdb;
			if ( ! $rows ) {
				return true;
			}
			$map    = Uich_L10n_Schema::slugs_table();
			$values = array();
			$args   = array();
			foreach ( $rows as $row ) {
				$values[] = '(%s, %d, %s, %s)';
				array_push( $args, 'term' === $type ? 'term' : 'post', (int) $row[0], (string) $row[1], (string) $row[2] );
			}
			return false !== $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"INSERT INTO {$map} (object_type, object_id, lang, slug) VALUES " . implode( ', ', $values ) . ' ON DUPLICATE KEY UPDATE slug = VALUES(slug)', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Table name from the schema; $values is a list of fixed placeholder tuples.
					$args
				)
			);
		}

		/**
		 * Once per site, on a back-end or cron request: fill the map from the
		 * stored slug units, BATCHES batches per request, resumed at the next
		 * request until every row was read.
		 *
		 * @return bool Whether the map is complete afterwards.
		 */
		public static function maybe_backfill() {
			if ( ! Uich_L10n_Schema::has_slugs() ) {
				return false;
			}
			$at = (string) get_option( self::DONE, '0' );
			if ( 'done' !== $at ) {
				return self::backfill( (int) $at, self::BATCHES );
			}
			$at = (string) get_option( self::DONE_TERMS, '0' );
			return 'done' === $at ? true : self::backfill( (int) $at, self::BATCHES, 'term' );
		}

		/**
		 * Body of `maybe_backfill()` (tests call it directly).
		 *
		 * @param int    $after   Last units.id already read.
		 * @param int    $batches Most batches to read now.
		 * @param string $type    Object type: 'post' (option DONE) or 'term' (DONE_TERMS).
		 * @return bool Whether the map is complete afterwards.
		 */
		public static function backfill( $after = 0, $batches = self::BATCHES, $type = 'post' ) {
			global $wpdb;
			$units  = Uich_L10n_Schema::units_table();
			$states = implode( ',', array_fill( 0, count( Uich_L10n_Units::VISIBLE ), '%s' ) );
			$after  = max( 0, (int) $after );
			$type   = 'term' === $type ? 'term' : 'post';
			$flag   = 'term' === $type ? self::DONE_TERMS : self::DONE;
			for ( $i = 0; $i < (int) $batches; $i++ ) {
				$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"SELECT id, object_id, lang, value FROM {$units} WHERE id > %d AND object_type = %s AND ukey = 'f:slug' AND state IN ({$states}) ORDER BY id LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						array_merge( array( $after, $type ), Uich_L10n_Units::VISIBLE, array( self::BATCH ) )
					),
					ARRAY_A
				);
				$put  = array();
				foreach ( $rows as $row ) {
					$after = (int) $row['id'];
					$slug  = self::key( (string) $row['value'] );
					if ( '' !== $slug && (int) $row['object_id'] > 0 ) {
						$put[] = array( (int) $row['object_id'], (string) $row['lang'], $slug );
					}
				}
				foreach ( array_chunk( $put, 200 ) as $chunk ) {
					if ( ! self::put( $chunk, $type ) ) {
						return false; // Table missing or a write failed: never recorded as filled; the next request resumes here.
					}
				}
				if ( count( $rows ) < self::BATCH ) {
					update_option( $flag, 'done', true );
					return true;
				}
				update_option( $flag, (string) $after, true );
			}
			return false;
		}

		/**
		 * Uich_L10n_Units::delete_lang(): a removed language's rows go.
		 *
		 * @param string $lang Language code.
		 * @return int Rows deleted.
		 */
		public static function delete_lang( $lang ) {
			global $wpdb;
			if ( ! Uich_L10n_Schema::has_slugs() ) {
				return 0;
			}
			$map = Uich_L10n_Schema::slugs_table();
			return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$map} WHERE lang = %s", (string) $lang ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		/**
		 * Map rows one sweep looks at (a window on the primary key).
		 */
		const SWEEP = 2000;

		/**
		 * Where the sweep stopped (option, not autoloaded): the last post ID looked at.
		 */
		const SWEEP_AT = 'uich_l10n_slug_sweep_at';

		/**
		 * Hourly sweep (`uich_l10n_sweep`): drop map rows whose slug unit is gone or
		 * no longer shown (a write that skipped units_changed). Readers check the unit
		 * anyway; this only keeps the table small. Each run takes the next SWEEP rows
		 * from where the last one stopped and deletes every orphan among them, so the
		 * scan is bounded and nothing caps what one window removes.
		 *
		 * @return int Rows deleted.
		 */
		public static function sweep() {
			global $wpdb;
			if ( ! Uich_L10n_Schema::has_slugs() ) {
				return 0;
			}
			$map    = Uich_L10n_Schema::slugs_table();
			$units  = Uich_L10n_Schema::units_table();
			$from   = max( 0, (int) get_option( self::SWEEP_AT, 0 ) );
			$window = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, MAX(object_id) AS hi FROM ( SELECT object_id FROM {$map} WHERE object_type = 'post' AND object_id > %d ORDER BY object_id LIMIT %d ) w", $from, self::SWEEP ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$count  = is_array( $window ) ? (int) $window['n'] : 0;
			if ( ! $count ) {
				delete_option( self::SWEEP_AT );
				return 0;
			}
			$hi = (int) $window['hi'];
			$n  = (int) $wpdb->query( $wpdb->prepare( "DELETE m FROM {$map} m LEFT JOIN {$units} u ON ( u.object_type = m.object_type AND u.object_id = m.object_id AND u.lang = m.lang AND u.ukey = 'f:slug' ) WHERE m.object_type = 'post' AND m.object_id > %d AND m.object_id <= %d AND ( u.id IS NULL OR u.state = %s )", $from, $hi, 'pending' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $count < self::SWEEP ) {
				delete_option( self::SWEEP_AT ); // The end of the table: the next run starts over.
			} else {
				update_option( self::SWEEP_AT, $hi, false );
			}
			return $n;
		}
	}
}
