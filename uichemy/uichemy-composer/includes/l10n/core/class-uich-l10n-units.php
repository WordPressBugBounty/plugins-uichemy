<?php
/**
 * UiChemy Multilingual: the units repository.
 *
 * Every translation is one row of `{prefix}uich_l10n_units`, addressed by
 * (object_type, object_id, lang, ukey). Per-language posts keep their units on
 * the SOURCE post; overlay objects (products, terms, menu items, templates,
 * options with object_id 0) keep them on the object itself.
 *
 * States: pending (queued, no value), machine, reviewed (a person approved the
 * machine value), human (a person wrote it: locked, never overwritten by an
 * engine), stale (source changed; re-translated automatically), review (a
 * human unit whose source changed: kept as is, flagged "needs review").
 *
 * The lock is enforced here, in SQL, not by callers: put_machine() can only
 * change rows that are pending, machine or stale.
 *
 * Runtime reads go through values()/prefetch(): one query for a batch, cached
 * in the persistent object-cache group `uich_l10n` under "u:{type}:{id}:{lang}".
 *
 * Schema 2 adds `source` (the CURRENT source text of the unit's
 * key, the same in every language; written by remember_sources() whenever an
 * extractor hands texts to queue(), mark_stale() or put_machine()) and
 * `context` (safety-net strings: the first path the string was seen on). A row
 * whose `source_hash` differs from Uich_L10n_Hash::of( source ) translates an
 * older source (stale or review). Methods that touch these columns do nothing
 * (or answer without them) until Uich_L10n_Schema::current().
 *
 * Translation memory lives in the same rows: a `human` (or
 * `review`) row is a person's translation of the text whose hash is its
 * `source_hash`; adopt() copies it to `pending`/`machine` rows of the same
 * language and hash as state `reviewed` with engine `tm`.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Units' ) ) {

	/**
	 * Units repository. Prepared SQL only.
	 */
	class Uich_L10n_Units {

		/**
		 * Persistent object-cache group.
		 */
		const GROUP = 'uich_l10n';

		/**
		 * Object types.
		 */
		const TYPES = array( 'post', 'term', 'option', 'string' );

		/**
		 * Every state.
		 */
		const STATES = array( 'pending', 'machine', 'reviewed', 'human', 'review', 'stale' );

		/**
		 * States whose value is shown on the front end.
		 */
		const VISIBLE = array( 'machine', 'reviewed', 'human', 'review', 'stale' );

		/**
		 * States an engine may overwrite.
		 */
		const MACHINE_WRITABLE = array( 'pending', 'machine', 'stale' );

		/**
		 * Rows per multi-row INSERT.
		 */
		const CHUNK = 200;

		/**
		 * States a person may set in bulk, and the states each may come from
		 * (same rules as the object editor).
		 */
		const TRANSITIONS = array(
			'reviewed' => array( 'machine' ),
			'human'    => array( 'machine', 'reviewed', 'stale', 'review' ),
			'stale'    => array( 'human', 'reviewed', 'review', 'machine' ),
		);

		/**
		 * Engine id of a value adopted from a person's edit (translation memory).
		 */
		const ENGINE_MEMORY = 'tm';

		/**
		 * Most rows adopt() changes per call (the rest adopt at their next translation).
		 */
		const ADOPT_MAX = 1000;

		/**
		 * Whether reads are logged (live editor: which objects a page used).
		 *
		 * @var bool
		 */
		private static $tracking = false;

		/**
		 * Objects whose values were read while tracking: "type:id:lang" => true.
		 *
		 * @var array<string,bool>
		 */
		private static $tracked = array();

		/**
		 * The last chars() result of this request.
		 *
		 * @var array|null
		 */
		private static $work = null;

		/**
		 * At most this many term unit rows ride in the bundle (all languages). Past
		 * it, terms_many() is set and every term is read on its own, by the `unit`
		 * key (20,001 rows were read on every fr/ar request, then thrown
		 * away, then read again another way).
		 */
		const BUNDLE_TERMS_MAX = 2000;

		/**
		 * Option (autoloaded, '1' / '0'): the visible term units of the secondary
		 * languages are more than BUNDLE_TERMS_MAX rows. Set by the request that
		 * finds out, re-counted (bounded) by the hourly sweep (recount_terms()).
		 */
		const TERMS_MANY = 'uich_l10n_terms_many';

		/**
		 * Whether a TERMS_MANY count waits for the end of this request (terms_changed()).
		 *
		 * @var bool
		 */
		private static $recount_queued = false;

		/**
		 * Request memo: cache key => values.
		 *
		 * @var array<string,array>
		 */
		private static $memo = array();

		/**
		 * Request memo of keys per object: "type:id" => key[].
		 *
		 * @var array<string,string[]>
		 */
		private static $keys = array();

		/**
		 * Languages whose overlay bundle was loaded => { template ID => true }.
		 *
		 * @var array<string,array<int,bool>>
		 */
		private static $bundled = array();

		/**
		 * Term unit rows per language loaded by prefetch_bundle().
		 *
		 * @var array<string,array[]>
		 */
		private static $terms = array();

		/**
		 * Visible translations of one object in one language.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID (0 for options).
		 * @param string $lang Language code.
		 * @return array<string,string> key => value.
		 */
		public static function values( $type, $id, $lang ) {
			$ck = self::cache_key( $type, $id, $lang );
			if ( self::$tracking ) {
				self::$tracked[ $type . ':' . (int) $id . ':' . $lang ] = true;
			}
			if ( ! isset( self::$memo[ $ck ] ) ) {
				self::prefetch( $type, array( (int) $id ), $lang );
			}
			return isset( self::$memo[ $ck ] ) ? self::$memo[ $ck ] : array();
		}

		/**
		 * Load the visible translations of many objects of one type: object cache
		 * first, then one query for the rest.
		 *
		 * @param string $type Object type.
		 * @param int[]  $ids  Object IDs.
		 * @param string $lang Language code.
		 * @return void
		 */
		public static function prefetch( $type, array $ids, $lang ) {
			global $wpdb;
			if ( ! in_array( $type, self::TYPES, true ) || '' === (string) $lang ) {
				return;
			}
			if ( 'post' === $type && class_exists( 'Uich_L10n_Overlay_Posts' ) && Uich_L10n_Overlay_Posts::has_pending( (string) $lang ) ) {
				// Posts a loop queued are read with these (one query; it primes this memo).
				Uich_L10n_Overlay_Posts::load_langs( $ids, array( (string) $lang ) );
			}
			$want = array();
			foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
				if ( $id >= 0 && ! isset( self::$memo[ self::cache_key( $type, $id, $lang ) ] ) ) {
					$want[ self::cache_key( $type, $id, $lang ) ] = $id;
				}
			}
			if ( ! $want ) {
				return;
			}

			$cached = wp_cache_get_multiple( array_keys( $want ), self::GROUP );
			foreach ( $cached as $ck => $value ) {
				if ( is_array( $value ) ) {
					self::$memo[ $ck ] = $value;
					unset( $want[ $ck ] );
				}
			}
			if ( ! $want ) {
				return;
			}

			$table  = Uich_L10n_Schema::units_table();
			$states = implode( ',', array_fill( 0, count( self::VISIBLE ), '%s' ) );
			$source = self::source_column();
			$rows   = array();
			foreach ( array_chunk( array_values( $want ), self::CHUNK ) as $chunk ) {
				// Bounded per chunk: a long list never builds one unbounded IN ().
				$ids_sql = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
				$part    = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"SELECT object_id, ukey, value, {$source}, source_hash FROM {$table} WHERE object_type = %s AND lang = %s AND object_id IN ({$ids_sql}) AND state IN ({$states})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						array_merge( array( $type, (string) $lang ), $chunk, self::VISIBLE )
					),
					ARRAY_A
				);
				$rows    = array_merge( $rows, (array) $part );
			}
			self::memo_rows( $type, $lang, array_keys( $want ), $rows );
		}

		/**
		 * Whether an object's values are in the request memo (values() reads nothing then).
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code.
		 * @return bool
		 */
		public static function memoised( $type, $id, $lang ) {
			return isset( self::$memo[ self::cache_key( (string) $type, (int) $id, (string) $lang ) ] );
		}

		/**
		 * Rows a caller read with its own query, for many terms at once ({ object_id, ukey,
		 * value, source }; ukey NULL for a term without units), into the request memo: terms
		 * already there are kept (Uich_L10n_Overlay_Terms in per-term mode).
		 *
		 * @param string  $lang Language code.
		 * @param array[] $rows Rows.
		 * @return void
		 */
		public static function remember_term_rows( $lang, array $rows ) {
			$new  = array();
			$keep = array();
			foreach ( $rows as $row ) {
				$ck = self::cache_key( 'term', (int) $row['object_id'], (string) $lang );
				if ( ! isset( self::$memo[ $ck ] ) ) {
					$new[ $ck ] = true;
					$keep[]     = $row;
				}
			}
			if ( $new ) {
				self::memo_rows( 'term', (string) $lang, array_keys( $new ), $keep );
			}
		}

		/**
		 * For prefetch(): every wanted object gets a memo entry (empty when it has no visible unit),
		 * filled with the rows that pass the render gate; the object cache too.
		 *
		 * @param string   $type Object type.
		 * @param string   $lang Language code.
		 * @param string[] $cks  Cache keys of the objects read.
		 * @param array[]  $rows { object_id, ukey, value, source } (ukey NULL: an object without units).
		 * @return void
		 */
		private static function memo_rows( $type, $lang, array $cks, array $rows ) {
			$found = array_fill_keys( $cks, array() );
			foreach ( $rows as $row ) {
				if ( null !== $row['ukey'] && self::shown( $row ) ) {
					$found[ self::cache_key( $type, (int) $row['object_id'], $lang ) ][ (string) $row['ukey'] ] = (string) $row['value'];
				}
			}
			foreach ( $found as $ck => $values ) {
				self::$memo[ $ck ] = $values;
			}
			wp_cache_set_multiple( $found, self::GROUP );
		}

		/**
		 * For mark_stale(): whether a row's source text was altered. Compares the stored source text
		 * with the new one when both are known, else whether the hash moved.
		 *
		 * @param array                $row     Unit row (source may be null).
		 * @param array<string,string> $sources key => current source text.
		 * @param string               $key     Unit key.
		 * @param bool                 $touched Whether the source hash moved.
		 * @return bool
		 */
		private static function source_altered( array $row, array $sources, $key, $touched ) {
			$known = isset( $sources[ $key ] ) && null !== $row['source'] && '' !== (string) $row['source'];
			return $known ? (string) $row['source'] !== (string) $sources[ $key ] : $touched;
		}

		/**
		 * For mark_stale(): a pending row whose source moved keeps its state and takes the new hash
		 * (and the holder, when its text was altered).
		 *
		 * @param string $table   Units table.
		 * @param array  $row     Unit row.
		 * @param string $hash    New source hash.
		 * @param bool   $changed Whether the text was altered by a holder's change.
		 * @param int    $hold    Holder ID (0 = none).
		 * @return int 1 when the row is now held for an Editor, else 0.
		 */
		private static function rehash_pending( $table, array $row, $hash, $changed, $hold ) {
			global $wpdb;
			$held = 0;
			$data = array( 'source_hash' => substr( $hash, 0, 32 ) );
			if ( $changed ) {
				$data['held'] = $hold;
				$held         = $hold > 0 ? 1 : 0;
			}
			$wpdb->update( $table, $data, array( 'id' => (int) $row['id'] ), $changed ? array( '%s', '%d' ) : array( '%s' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return $held;
		}

		/**
		 * For mark_stale(): the state a translated row takes when its source moved ('' = unchanged).
		 *
		 * @param string $state Current state.
		 * @return string
		 */
		private static function stale_state( $state ) {
			switch ( $state ) {
				case 'machine':
				case 'reviewed':
					return 'stale';
				case 'human':
					return 'review';
			}
			return '';
		}

		/**
		 * For mark_stale(): counts a row's change and returns its update bucket ("state|held").
		 *
		 * @param array  $counts  Counts, updated.
		 * @param string $state   New state ('' = unchanged).
		 * @param bool   $changed Whether the holder changes.
		 * @param int    $hold    Holder ID (0 = none).
		 * @return string
		 */
		private static function tally_stale( array &$counts, $state, $changed, $hold ) {
			if ( '' !== $state ) {
				++$counts[ $state ];
			}
			if ( $changed && $hold > 0 ) {
				++$counts['held'];
			}
			return $state . '|' . ( $changed ? (string) $hold : '' );
		}

		/**
		 * For mark_stale(): one UPDATE per bucket ("state|held") and chunk of row IDs.
		 *
		 * @param string              $table Units table.
		 * @param array<string,int[]> $to   Row IDs by bucket.
		 * @return void
		 */
		private static function apply_stale( $table, array $to ) {
			global $wpdb;
			foreach ( $to as $what => $row_ids ) {
				list( $state, $held ) = explode( '|', $what );
				$set  = array();
				$args = array();
				if ( '' !== $state ) {
					$set[]  = 'state = %s';
					$args[] = $state;
				}
				if ( '' !== $held ) {
					$set[]  = 'held = %d';
					$args[] = (int) $held;
				}
				foreach ( array_chunk( $row_ids, self::CHUNK ) as $chunk ) {
					$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
					$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET " . implode( ', ', $set ) . " WHERE id IN ({$in})", array_merge( $args, $chunk ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
				}
			}
		}

		/**
		 * Load, in one query, what every secondary-language page reads first: the
		 * option units (object 0) and the units of every post of one overlay type
		 * (theme-builder templates, including those that have none) in the request
		 * language, and the term units of every enabled secondary language (term
		 * overlay: names, and slugs for hreflang). Once per request; skipped with a
		 * persistent object cache, where each object is read from the cache.
		 *
		 * @param string $lang      Language code.
		 * @param string $post_type Overlay post type.
		 * @return void
		 */
		public static function prefetch_bundle( $lang, $post_type = 'uichemy_template' ) {
			global $wpdb;
			$lang = (string) $lang;
			if ( '' === $lang || isset( self::$bundled[ $lang ] ) ) {
				return;
			}
			self::$bundled[ $lang ] = array();
			if ( wp_using_ext_object_cache() || isset( self::$memo[ self::cache_key( 'option', 0, $lang ) ] ) ) {
				return;
			}
			$table  = Uich_L10n_Schema::units_table();
			$states = implode( ',', array_fill( 0, count( self::VISIBLE ), '%s' ) );
			$langs  = array_keys( Uich_L10n_Languages::secondary() );
			if ( ! in_array( $lang, $langs, true ) ) {
				$langs[] = $lang;
			}
			$in   = implode( ',', array_fill( 0, count( $langs ), '%s' ) );
			$src  = Uich_L10n_Schema::current() ? 'u.source' : 'NULL';
			$many = self::terms_many();
			$hold = Uich_L10n_Schema::current() ? "IF( u.held > 0, '+', '' )" : "''"; // '+' after the hash: held for an Editor.
			// The pages nearly every page reads (front page, posts page, shop…), every language hreflang
			// reads, with this query instead of their own. State and source hash ride in the
			// value column (CONCAT of the units table's own columns: no collation mix).
			$common = class_exists( 'Uich_L10n_Overlay_Posts' ) ? Uich_L10n_Overlay_Posts::bundle_ids() : array();
			$cin    = implode( ',', array_fill( 0, max( 1, count( $common ) ), '%d' ) );
			$excl   = class_exists( 'Uich_L10n_Exclusions' ) ? Uich_L10n_Exclusions::META : '_uich_l10n_exclude';
			$sql    = "SELECT 'post' AS object_type, p.ID AS object_id, %s AS lang, u.ukey, CONCAT( u.state, ':', u.source_hash, ':', u.value ) AS value, NULL AS term_slug, NULL AS term_tax, {$src} AS source FROM {$wpdb->posts} p LEFT JOIN {$table} u ON ( u.object_type = 'post' AND u.object_id = p.ID AND u.lang = %s ) WHERE p.post_type = %s
				UNION ALL
				SELECT 'option', 0, u.lang, u.ukey, u.value, NULL, NULL, {$src} FROM {$table} u WHERE u.object_type = 'option' AND u.object_id = 0 AND u.lang = %s AND u.state IN ({$states})";
			$args   = array_merge( array( $lang, $lang ), array( (string) $post_type, $lang ), self::VISIBLE );
			$skeys  = class_exists( 'Uich_L10n_Strings' ) && Uich_L10n_Schema::current() ? Uich_L10n_Strings::bundle_keys() : array();
			if ( $skeys ) {
				// Safety-net texts nearly every page looks up (the breadcrumb "Home"), every state.
				$sin  = implode( ',', array_fill( 0, count( $skeys ), '%s' ) );
				$sql .= "
				UNION ALL
				SELECT 'string', 0, u.lang, u.ukey, CONCAT( u.state, ':', u.value ), NULL, NULL, NULL FROM {$table} u WHERE u.object_type = 'string' AND u.object_id = 0 AND u.lang = %s AND u.ukey IN ({$sin})";
				$args = array_merge( $args, array( $lang ), $skeys );
			}
			if ( ! $many ) {
				// Every term unit of the secondary languages, at most BUNDLE_TERMS_MAX (+1 tells "more").
				$sql .= "
				UNION ALL
				(SELECT 'term', u.object_id, u.lang, u.ukey, u.value, t.slug, tt.taxonomy, {$src} FROM {$table} u LEFT JOIN {$wpdb->terms} t ON ( u.ukey = 'f:slug' AND t.term_id = u.object_id ) LEFT JOIN {$wpdb->term_taxonomy} tt ON ( u.ukey = 'f:slug' AND tt.term_id = u.object_id ) WHERE u.object_type = 'term' AND u.lang IN ({$in}) AND u.state IN ({$states}) LIMIT %d)";
				$args = array_merge( $args, $langs, self::VISIBLE, array( self::BUNDLE_TERMS_MAX + 1 ) );
			}
			if ( $common ) {
				$sql .= "
				UNION ALL
				SELECT 'cpost', u.object_id, u.lang, u.ukey, CONCAT( u.state, ':', u.source_hash, {$hold}, ':', u.value ), NULL, NULL, {$src} FROM {$table} u WHERE u.object_type = 'post' AND u.lang IN ({$in}) AND u.object_id IN ({$cin})
				UNION ALL
				SELECT 'cexcl', m.post_id, '', '#excluded', IF( m.meta_value = '1', '1', '0' ), NULL, NULL, NULL FROM {$wpdb->postmeta} m WHERE m.meta_key = %s AND m.post_id IN ({$cin})";
				$args = array_merge( $args, $langs, $common, array( $excl ), $common );
			}
			$rows  = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$found = array( self::cache_key( 'option', 0, $lang ) => array() );
			$terms = array();
			foreach ( $langs as $code ) {
				$terms[ $code ] = array();
			}
			$crows = array();
			$trows = array();
			$srows = array();
			foreach ( (array) $rows as $row ) {
				if ( 'string' === $row['object_type'] ) {
					$srows[] = self::bundle_string_row( $row );
					continue;
				}
				if ( 'cpost' === $row['object_type'] || 'cexcl' === $row['object_type'] ) {
					$crows[] = self::bundle_common_row( $row );
					continue;
				}
				if ( 'post' === $row['object_type'] ) {
					// A template: every state is read (the safety net's owned texts), the visible ones are shown.
					$id = (int) $row['object_id'];
					if ( ! isset( $trows[ $id ] ) ) {
						$trows[ $id ] = array();
					}
					if ( null !== $row['ukey'] ) {
						$parts          = explode( ':', (string) $row['value'], 3 );
						$row['value']       = isset( $parts[2] ) ? $parts[2] : '';
						$row['source_hash'] = isset( $parts[1] ) ? $parts[1] : ''; // For shown(): a positional unit must still match its source.
						$trows[ $id ][]     = array(
							'source_hash' => isset( $parts[1] ) ? $parts[1] : '',
							'state'       => $parts[0],
							'value'       => $row['value'],
							'source'      => $row['source'],
						);
						if ( ! in_array( $parts[0], self::VISIBLE, true ) ) {
							self::$bundled[ $lang ][ $id ] = true;
							$ck                            = self::cache_key( 'post', $id, $lang );
							if ( ! isset( $found[ $ck ] ) ) {
								$found[ $ck ] = array();
							}
							continue;
						}
					}
				}
				if ( null !== $row['ukey'] && ! self::shown( $row ) ) {
					if ( 'post' === $row['object_type'] ) {
						self::$bundled[ $lang ][ (int) $row['object_id'] ] = true;
						$ck = self::cache_key( 'post', (int) $row['object_id'], $lang );
						if ( ! isset( $found[ $ck ] ) ) {
							$found[ $ck ] = array();
						}
					}
					continue; // The render gate: the source text stays.
				}
				if ( 'term' === $row['object_type'] ) {
					unset( $row['source'] );
					$terms[ (string) $row['lang'] ][] = $row;
					continue;
				}
				$ck = self::cache_key( (string) $row['object_type'], (int) $row['object_id'], $lang );
				if ( ! isset( $found[ $ck ] ) ) {
					$found[ $ck ] = array();
				}
				if ( 'post' === $row['object_type'] ) {
					self::$bundled[ $lang ][ (int) $row['object_id'] ] = true;
				}
				if ( null !== $row['ukey'] ) {
					$found[ $ck ][ (string) $row['ukey'] ] = (string) $row['value'];
				}
			}
			foreach ( $found as $ck => $values ) {
				if ( ! isset( self::$memo[ $ck ] ) ) {
					self::$memo[ $ck ] = $values;
				}
			}
			if ( class_exists( 'Uich_L10n_Overlay_Posts' ) ) {
				foreach ( $trows as $id => $list ) {
					Uich_L10n_Overlay_Posts::note_rows( (int) $id, $lang, $list );
				}
			}
			if ( $common ) {
				Uich_L10n_Overlay_Posts::ingest( $crows, self::bundle_common_want( $langs, $common ), $common );
			}
			if ( $skeys ) {
				Uich_L10n_Strings::remember( $lang, $srows, $skeys );
			}
			if ( $many ) {
				self::$terms = array(); // Each term is read on its own (Uich_L10n_Overlay_Terms).
				return;
			}
			self::keep_terms( $terms );
		}

		/**
		 * For prefetch_bundle(): a safety-net string row ("state:value" in the value column).
		 *
		 * @param array $row Bundle row.
		 * @return array{ukey:string,state:string,value:string}
		 */
		private static function bundle_string_row( array $row ) {
			$parts = explode( ':', (string) $row['value'], 2 );
			return array(
				'ukey'  => (string) $row['ukey'],
				'state' => (string) $parts[0],
				'value' => isset( $parts[1] ) ? (string) $parts[1] : '',
			);
		}

		/**
		 * For prefetch_bundle(): a common page's unit row ("state:hash[+]:value", '+' = held) or its
		 * exclusion row, as Uich_L10n_Overlay_Posts::ingest() reads it.
		 *
		 * @param array $row Bundle row ('cpost' or 'cexcl').
		 * @return array
		 */
		private static function bundle_common_row( array $row ) {
			$parts = 'cpost' === $row['object_type'] ? explode( ':', (string) $row['value'], 3 ) : array( '', '', (string) $row['value'] );
			return array(
				'object_id'   => (int) $row['object_id'],
				'lang'        => (string) $row['lang'],
				'ukey'        => (string) $row['ukey'],
				'value'       => isset( $parts[2] ) ? $parts[2] : '',
				'source'      => $row['source'],
				'state'       => (string) $parts[0],
				'source_hash' => isset( $parts[1] ) ? rtrim( (string) $parts[1], '+' ) : '',
				'held'        => isset( $parts[1] ) && '+' === substr( (string) $parts[1], -1 ) ? 1 : 0,
			);
		}

		/**
		 * For prefetch_bundle(): the cache entries the common pages fill, every language.
		 *
		 * @param string[] $langs  Language codes.
		 * @param int[]    $common Post IDs.
		 * @return array<string,array{0:int,1:string}>
		 */
		private static function bundle_common_want( array $langs, array $common ) {
			$want = array();
			foreach ( $langs as $code ) {
				foreach ( $common as $id ) {
					$want[ Uich_L10n_Overlay_Posts::CACHE . $id . ':' . $code ] = array( (int) $id, (string) $code );
				}
			}
			return $want;
		}

		/**
		 * For prefetch_bundle(): keeps the bundled term units, unless they are more than
		 * BUNDLE_TERMS_MAX (then TERMS_MANY is set once and each term is read on its own).
		 *
		 * @param array<string,array> $terms Term rows by language.
		 * @return void
		 */
		private static function keep_terms( array $terms ) {
			$count = 0;
			foreach ( $terms as $rows_of_lang ) {
				$count += count( $rows_of_lang );
			}
			if ( $count > self::BUNDLE_TERMS_MAX ) {
				self::set_terms_many( true ); // Once: the next requests leave the terms out of the bundle.
				self::$terms = array();
				return;
			}
			self::$terms = $terms;
			if ( false === get_option( self::TERMS_MANY ) ) {
				self::set_terms_many( false ); // Stored, so a request never asks for a missing option.
			}
		}

		/**
		 * Whether the visible term units are too many to load at once (TERMS_MANY).
		 *
		 * @return bool
		 */
		public static function terms_many() {
			return '1' === (string) get_option( self::TERMS_MANY, '0' );
		}

		/**
		 * Store the TERMS_MANY verdict (autoloaded), only when it changes.
		 *
		 * @param bool $many Verdict.
		 * @return void
		 */
		public static function set_terms_many( $many ) {
			$value = $many ? '1' : '0';
			if ( get_option( self::TERMS_MANY ) !== $value ) {
				update_option( self::TERMS_MANY, $value, true );
			}
		}

		/**
		 * Term units were written or removed in this request: TERMS_MANY is counted again once,
		 * at the end of the request (one bounded count, recount_terms()), so the flag follows
		 * the rows without waiting for the hourly sweep. Many writes in one request
		 * (an import, a bulk action) still cost one count.
		 *
		 * @return void
		 */
		public static function terms_changed() {
			if ( self::$recount_queued ) {
				return;
			}
			self::$recount_queued = true;
			add_action( 'shutdown', array( __CLASS__, 'recount_queued' ), 5, 0 );
		}

		/**
		 * `shutdown` (5): the count terms_changed() queued.
		 *
		 * @return void
		 */
		public static function recount_queued() {
			if ( ! self::$recount_queued ) {
				return;
			}
			self::$recount_queued = false;
			remove_action( 'shutdown', array( __CLASS__, 'recount_queued' ), 5 );
			self::recount_terms();
		}

		/**
		 * Whether terms_changed() queued a count for the end of this request.
		 *
		 * @return bool
		 */
		public static function recount_pending() {
			return self::$recount_queued;
		}

		/**
		 * Hourly sweep: count the visible term units of the secondary languages again,
		 * reading at most BUNDLE_TERMS_MAX + 1 index entries, and store the verdict.
		 *
		 * @return bool The verdict.
		 */
		public static function recount_terms() {
			global $wpdb;
			if ( ! class_exists( 'Uich_L10n_Schema' ) || ! Uich_L10n_Schema::ready() ) {
				return false;
			}
			$langs = array_keys( Uich_L10n_Languages::secondary() );
			if ( ! $langs ) {
				self::set_terms_many( false );
				return false;
			}
			$table  = Uich_L10n_Schema::units_table();
			$states = implode( ',', array_fill( 0, count( self::VISIBLE ), '%s' ) );
			$in     = implode( ',', array_fill( 0, count( $langs ), '%s' ) );
			$n      = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM ( SELECT 1 FROM {$table} WHERE object_type = 'term' AND lang IN ({$in}) AND state IN ({$states}) LIMIT %d ) t", array_merge( $langs, self::VISIBLE, array( self::BUNDLE_TERMS_MAX + 1 ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table from the schema; one %s per value.
			$many   = $n > self::BUNDLE_TERMS_MAX;
			self::set_terms_many( $many );
			return $many;
		}

		/**
		 * The `source` column of a read, or NULL on a schema without it.
		 *
		 * @return string SQL select item.
		 */
		private static function source_column() {
			return Uich_L10n_Schema::current() ? 'source' : 'NULL AS source';
		}

		/**
		 * Unit keys that number texts inside one field: the field (and attribute) they share,
		 * and their number. A field's texts are numbered in order (`el:{id}:{setting}:{n}`,
		 * `ba:{id}:{attr}:{n}`, `fld:{…}#{n}`, `blk:{key}.{n}`, `blk:{n}`), so reordering the
		 * items of a list inside one rich-text field moves its texts to other numbers.
		 */
		const NUMBERED = '/^(el:.+:|ba:.+:|fld:.+#|blk:[a-wyz][a-z0-9]{3,7}\.|blk:x?)(\d+)(@[a-z-]+)?$/D';

		/**
		 * Post meta: the Composer text keys of a post in page order, as the last save read them.
		 */
		const TEXT_ORDER_META = '_uich_l10n_text_order';

		/**
		 * A Composer text changed in place keeps its translations: its rows go to the new
		 * text's key (`t:{hash}`), where mark_stale() then marks them stale (machine) or
		 * for review (a person's). The page's texts are lined up with how the last save read
		 * them (TEXT_ORDER_META); between two texts both saves have, the texts that are gone
		 * and the new ones pair up in order when there are as many of each, else by what
		 * they read (at least 40% alike). A text that is gone gives its rows away; one still
		 * on the page (changed in one place only) gives a copy. The new text must have no
		 * row yet. Heading-specific rows (`~ctx`) go with their text.
		 *
		 * @param string               $type  Object type ('post' only).
		 * @param int                  $id    Object ID.
		 * @param string[]             $order Text keys of the page in order (Uich_L10n_Pipeline::text_order()).
		 * @param array<string,string> $units The extraction: key => source text.
		 * @return int Texts given an earlier text's translations.
		 */
		public static function carry_texts( $type, $id, array $order, array $units ) {
			global $wpdb;
			if ( 'post' !== $type || (int) $id <= 0 ) {
				return 0;
			}
			$now = array();
			foreach ( $order as $key ) {
				if ( 0 === strpos( (string) $key, 't:' ) && isset( $units[ $key ] ) ) {
					$now[ (string) $key ] = true;
				}
			}
			$now    = array_keys( $now );
			$before = get_post_meta( (int) $id, self::TEXT_ORDER_META, true );
			update_post_meta( (int) $id, self::TEXT_ORDER_META, $now );
			$unordered = false;
			if ( ( ! is_array( $before ) || ! $before ) && $now ) {
				// No order saved yet (translated before a save recorded one, or upgraded): the texts the
				// page had are its rows, in no known order; they pair with new texts by their words only.
				$table     = Uich_L10n_Schema::units_table();
				$before    = (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT ukey FROM {$table} WHERE object_type = 'post' AND object_id = %d AND ukey LIKE %s", (int) $id, $wpdb->esc_like( 't:' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$before    = array_values( array_filter( $before, static function ( $key ) { return false === strpos( (string) $key, '~' ); } ) ); // Heading-specific rows follow their text.
				$unordered = true;
			}
			if ( ! is_array( $before ) || ! $before || ! $now ) {
				return 0;
			}
			$before = array_values( array_filter( array_map( 'strval', $before ) ) );
			$in_now = array_flip( $now );
			$in_was = array_flip( $before );
			if ( ! array_diff_key( $in_now, $in_was ) ) {
				return 0; // No new text: nothing to carry.
			}
			$n = count( $before );
			$m = count( $now );
			if ( $n * $m > 250000 ) {
				return 0;
			}
			$similar_budget = 20000000; // Characters² similar_text() may compare in this save.
			// Longest common run of texts both saves have, then the gaps between.
			$lcs = array_fill( 0, $n + 1, array_fill( 0, $m + 1, 0 ) );
			for ( $i = $n - 1; $i >= 0; $i-- ) {
				for ( $j = $m - 1; $j >= 0; $j-- ) {
					$lcs[ $i ][ $j ] = $before[ $i ] === $now[ $j ] ? $lcs[ $i + 1 ][ $j + 1 ] + 1 : max( $lcs[ $i + 1 ][ $j ], $lcs[ $i ][ $j + 1 ] );
				}
			}
			$table = Uich_L10n_Schema::units_table();
			$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT ukey, source FROM {$table} WHERE object_type = 'post' AND object_id = %d AND ukey LIKE %s", (int) $id, $wpdb->esc_like( 't:' ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$have  = array();
			$text  = array();
			foreach ( $rows as $row ) {
				$have[ (string) $row['ukey'] ] = true;
				if ( isset( $row['source'] ) && '' !== (string) $row['source'] ) {
					$text[ (string) $row['ukey'] ] = (string) $row['source'];
				}
			}
			$pairs = array();
			$gap_o = array();
			$gap_n = array();
			$flush = function () use ( &$gap_o, &$gap_n, &$pairs, &$similar_budget, $in_now, $have, $text, $units ) {
				$new = array_values(
					array_filter(
						$gap_n,
						function ( $k ) use ( $have ) {
							return ! isset( $have[ $k ] );
						}
					)
				);
				$old = array_values(
					array_filter(
						$gap_o,
						function ( $k ) use ( $have ) {
							return isset( $have[ $k ] );
						}
					)
				);
				if ( $new && $old ) {
					if ( count( $new ) === count( $gap_n ) && count( $old ) === count( $gap_o ) && count( $old ) === count( $new ) ) {
						foreach ( $new as $x => $k ) {
							$pairs[ $k ] = $old[ $x ];
						}
					} else {
						foreach ( $new as $k ) {
							$best  = '';
							$score = 40.0;
							$b     = wp_strip_all_tags( (string) $units[ $k ] );
							foreach ( $old as $o ) {
								if ( in_array( $o, $pairs, true ) || ! isset( $text[ $o ] ) ) {
									continue;
								}
								$a  = wp_strip_all_tags( $text[ $o ] );
								$la = strlen( $a );
								$lb = strlen( $b );
								// Two texts this far apart in length can never be 40% alike; and the whole
								// pass has a budget (similar_text() is quadratic in the lengths), so a big
								// page saved for the first time never stalls the save.
								if ( 0 === $la + $lb || 200 * min( $la, $lb ) / ( $la + $lb ) < $score || ( $similar_budget -= $la * $lb ) < 0 ) {
									continue;
								}
								similar_text( $a, $b, $pct );
								if ( $pct >= $score ) {
									$best  = $o;
									$score = $pct;
								}
							}
							if ( '' !== $best ) {
								$pairs[ $k ] = $best;
							}
						}
					}
				}
				$gap_o = array();
				$gap_n = array();
			};
			$i = 0;
			$j = 0;
			if ( $unordered ) {
				// One gap: every text gone from the page against every new one (paired by their words).
				$gap_o = array_values( array_diff( $before, $now ) );
				$gap_n = array_values( array_diff( $now, $before ) );
				if ( 1 === count( $gap_o ) && 1 === count( $gap_n ) ) {
					$gap_o[] = ''; // Never paired by count alone: their words decide.
				}
				$i = $n;
				$j = $m;
			}
			while ( $i < $n && $j < $m ) {
				if ( $before[ $i ] === $now[ $j ] ) {
					$flush();
					++$i;
					++$j;
				} elseif ( $lcs[ $i + 1 ][ $j ] >= $lcs[ $i ][ $j + 1 ] ) {
					$gap_o[] = $before[ $i++ ];
				} else {
					$gap_n[] = $now[ $j++ ];
				}
			}
			while ( $i < $n ) {
				$gap_o[] = $before[ $i++ ];
			}
			while ( $j < $m ) {
				$gap_n[] = $now[ $j++ ];
			}
			$flush();
			if ( ! $pairs ) {
				return 0;
			}
			foreach ( $pairs as $to => $from ) {
				$moves = array( $from => $to );
				foreach ( array_keys( $have ) as $key ) {
					// Its heading-specific rows go with it.
					if ( 0 === strpos( $key, $from . '~' ) ) {
						$moves[ $key ] = $to . substr( $key, strlen( $from ) );
					}
				}
				foreach ( $moves as $old_key => $new_key ) {
					if ( isset( $in_now[ $from ] ) ) {
						// Still on the page (changed in one place): the new text gets a copy.
						$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (object_type, object_id, lang, ukey, state, source_hash, value, engine, updated_by, updated_at, source, context, held) SELECT object_type, object_id, lang, %s, state, source_hash, value, engine, updated_by, updated_at, source, context, held FROM {$table} WHERE object_type = 'post' AND object_id = %d AND ukey = %s", $new_key, (int) $id, $old_key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					} else {
						$wpdb->query( $wpdb->prepare( "UPDATE IGNORE {$table} SET ukey = %s WHERE object_type = 'post' AND object_id = %d AND ukey = %s", $new_key, (int) $id, $old_key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					}
				}
			}
			self::flush( 'post', (int) $id );
			return count( $pairs );
		}

		/**
		 * After texts moved inside one field (a list's items reordered in a rich-text field),
		 * each translation follows its text: a row that translates another text than the one
		 * now at its number takes the translation of the row, in the same field, that
		 * translates this text (same source hash). Its state comes back from the move
		 * (`review` was a person's text: `human` again; `stale` an engine's: `machine`). A
		 * text with no match keeps its row (changed, not moved: stale or review as before).
		 * Runs from Uich_L10n_Sync::prune(), on the complete new extraction.
		 *
		 * @param string               $type  Object type.
		 * @param int                  $id    Object ID.
		 * @param array<string,string> $units Key => current source text.
		 * @return int Rows given another translation.
		 */
		public static function repair_moved( $type, $id, array $units ) {
			global $wpdb;
			$groups = array();
			foreach ( $units as $key => $source ) {
				if ( preg_match( self::NUMBERED, (string) $key, $m ) ) {
					$groups[ $m[1] . '|' . ( isset( $m[3] ) ? $m[3] : '' ) ][ (string) $key ] = Uich_L10n_Hash::of( (string) $source );
				}
			}
			$groups = array_filter(
				$groups,
				function ( $g ) {
					return count( $g ) > 1; // A single text cannot have moved inside its field.
				}
			);
			if ( ! $groups || ! Uich_L10n_Schema::ready() ) {
				return 0;
			}
			$keys  = array_merge( ...array_values( array_map( 'array_keys', $groups ) ) );
			$table = Uich_L10n_Schema::units_table();
			$rows  = array();
			foreach ( array_chunk( $keys, self::CHUNK ) as $chunk ) {
				$in   = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
				$part = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"SELECT lang, ukey, state, source_hash, value, engine, updated_by, updated_at FROM {$table} WHERE object_type = %s AND object_id = %d AND ukey IN ({$in})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						array_merge( array( (string) $type, (int) $id ), $chunk )
					),
					ARRAY_A
				);
				foreach ( (array) $part as $row ) {
					$rows[ $row['lang'] ][ $row['ukey'] ] = $row;
				}
			}
			$back    = array(
				'review' => 'human',
				'stale'  => 'machine',
			);
			$changed = 0;
			$langs   = array();
			foreach ( $rows as $lang => $by_key ) {
				foreach ( $groups as $group ) {
					// The translations that no longer sit on their own text, by the text they translate.
					$loose = array();
					foreach ( $group as $key => $hash ) {
						$row = isset( $by_key[ $key ] ) ? $by_key[ $key ] : null;
						if ( $row && '' !== (string) $row['value'] && in_array( $row['state'], self::VISIBLE, true ) && (string) $row['source_hash'] !== $hash ) {
							$loose[ (string) $row['source_hash'] ] = $row;
						}
					}
					if ( ! $loose ) {
						continue;
					}
					$plan = array();
					foreach ( $group as $key => $hash ) {
						$row = isset( $by_key[ $key ] ) ? $by_key[ $key ] : null;
						// A row already on its own text (any state) is never touched.
						if ( isset( $loose[ $hash ] ) && $loose[ $hash ]['ukey'] !== $key && ( ! $row || (string) $row['source_hash'] !== $hash ) ) {
							$plan[ $key ] = $loose[ $hash ];
						}
					}
					foreach ( $plan as $key => $from ) {
						$state = isset( $back[ $from['state'] ] ) ? $back[ $from['state'] ] : (string) $from['state'];
						$cols  = array( $state, $group[ $key ], (string) $from['value'], (string) $from['engine'], (int) $from['updated_by'], ! empty( $from['updated_at'] ) ? (string) $from['updated_at'] : current_time( 'mysql', true ) );
						if ( isset( $by_key[ $key ] ) ) {
							$n = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET state = %s, source_hash = %s, value = %s, engine = %s, updated_by = %d, updated_at = %s WHERE object_type = %s AND object_id = %d AND lang = %s AND ukey = %s", array_merge( $cols, array( (string) $type, (int) $id, (string) $lang, $key ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						} else {
							$n = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (object_type, object_id, lang, ukey, state, source_hash, value, engine, updated_by, updated_at, source) VALUES (%s, %d, %s, %s, %s, %s, %s, %s, %d, %s, %s)", array_merge( array( (string) $type, (int) $id, (string) $lang, $key ), $cols, array( (string) $units[ $key ] ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						}
						if ( $n ) {
							++$changed;
							$langs[ (string) $lang ] = true;
						}
					}
				}
			}
			foreach ( array_keys( $langs ) as $lang ) {
				self::flush( (string) $type, (int) $id, (string) $lang );
			}
			return $changed;
		}

		/**
		 * The render gate on one row { value, source } (Uich_L10n_Pipeline::render_ok()):
		 * every read that fills the memo goes through it, so no overlay shows a
		 * value that adds code to its source.
		 *
		 * A unit addressed by its position (positional()) is shown only while it
		 * translates the text now at that position: its `source_hash` must match
		 * the current `source`. A block added, moved or deleted above it moves
		 * other text into its place, and showing the old translation there would
		 * put one paragraph's translation on another (a heading's on a paragraph).
		 * The source text is shown instead until the unit is translated again.
		 *
		 * @param array $row Row with `value` and `source` (and `ukey`, `source_hash` when read).
		 * @return bool
		 */
		public static function shown( array $row ) {
			$key = isset( $row['ukey'] ) ? (string) $row['ukey'] : '';
			if ( self::moved( $key, $row ) ) {
				return false;
			}
			return ! class_exists( 'Uich_L10n_Pipeline' ) || Uich_L10n_Pipeline::render_ok( (string) $row['value'], isset( $row['source'] ) ? (string) $row['source'] : null, $key );
		}

		/**
		 * Whether a positional unit's translation is for other text than the text now at
		 * its position (its `source_hash` is not the hash of the current `source`). False
		 * when the row does not say (no source or hash read).
		 *
		 * @param string $key Unit key.
		 * @param array  $row Row with `source` and `source_hash`.
		 * @return bool
		 */
		public static function moved( $key, array $row ) {
			return self::positional( $key )
				&& isset( $row['source_hash'], $row['source'] ) && '' !== (string) $row['source'] && '' !== (string) $row['source_hash']
				&& Uich_L10n_Hash::of( (string) $row['source'] ) !== (string) $row['source_hash'];
		}

		/**
		 * Whether a unit key names its text by position in the content rather than by an
		 * ID the text carries: core block text (`blk:3`, `blk:x2`, `blk:3@alt`) and core
		 * blocks without a block ID (`ba:core-search-0:label:0`).
		 *
		 * @param string $key Unit key.
		 * @return bool
		 */
		public static function positional( $key ) {
			return 1 === preg_match( '/^(?:blk:x?\d|ba:core-)/', (string) $key );
		}

		/**
		 * Hand values a caller already read (visible states only, with its own
		 * query) to the request memo, so values() reads nothing for that object.
		 * Never written to the persistent cache: the caller's query may be partial.
		 *
		 * @param string               $type   Object type.
		 * @param int                  $id     Object ID.
		 * @param string               $lang   Language code.
		 * @param array<string,string> $values Every visible unit of the object: key => value.
		 * @return void
		 */
		public static function prime( $type, $id, $lang, array $values ) {
			if ( ! in_array( $type, self::TYPES, true ) || '' === (string) $lang ) {
				return;
			}
			$out = array();
			foreach ( $values as $key => $value ) {
				$out[ (string) $key ] = (string) $value;
			}
			self::$memo[ self::cache_key( $type, (int) $id, (string) $lang ) ] = $out;
		}

		/**
		 * Forget the request memo of some objects (no cache delete, no action): a
		 * caller that primed partial values drops them (sitemaps).
		 *
		 * @param string $type Object type.
		 * @param int[]  $ids  Object IDs.
		 * @param string $lang Language code.
		 * @return void
		 */
		public static function forget( $type, array $ids, $lang ) {
			foreach ( $ids as $id ) {
				unset( self::$memo[ self::cache_key( (string) $type, (int) $id, (string) $lang ) ] );
			}
		}

		/**
		 * Whether a post was listed by the bundle as a post of the overlay type
		 * (no need to load it to know its type).
		 *
		 * @param int    $id   Post ID.
		 * @param string $lang Language code.
		 * @return bool
		 */
		public static function in_bundle( $id, $lang ) {
			return isset( self::$bundled[ (string) $lang ][ (int) $id ] );
		}

		/**
		 * Term unit rows the bundle loaded for a language
		 * ({ object_id, ukey, value, term_slug, term_tax }), null when not loaded.
		 *
		 * @param string $lang Language code.
		 * @return array[]|null
		 */
		public static function bundled_terms( $lang ) {
			return isset( self::$terms[ (string) $lang ] ) ? self::$terms[ (string) $lang ] : null;
		}

		/**
		 * Every row of an object (all states), for the pipeline and the editor.
		 * Never cached.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code, '' for every language.
		 * @return array[] { ukey, lang, state, source_hash, value, engine, updated_by, updated_at, source, held (current schema) }
		 */
		public static function rows( $type, $id, $lang = '' ) {
			global $wpdb;
			$table = Uich_L10n_Schema::units_table();
			$sql   = 'SELECT ukey, lang, state, source_hash, value, engine, updated_by, updated_at' . ( Uich_L10n_Schema::current() ? ', source, held' : '' ) . " FROM {$table} WHERE object_type = %s AND object_id = %d";
			$args  = array( (string) $type, (int) $id );
			if ( '' !== (string) $lang ) {
				$sql   .= ' AND lang = %s';
				$args[] = (string) $lang;
			}
			$rows = $wpdb->get_results( $wpdb->prepare( $sql . ' ORDER BY lang, ukey', $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			return is_array( $rows ) ? $rows : array();
		}

		/**
		 * Queue units: a pending row for every key that has no row yet in a
		 * language. Existing rows are left alone (INSERT IGNORE on the unique key).
		 *
		 * @param string               $type    Object type.
		 * @param int                  $id      Object ID.
		 * @param string               $lang    Language code.
		 * @param array<string,string> $hashes  key => source hash.
		 * @param array<string,string> $sources key => source text (schema 2; every language's row gets it).
		 * @param int|null             $holder  holder() of the change that adds them: a user ID holds
		 *                                      the new rows for an Editor; 0 or null adds them free.
		 * @return int Rows added.
		 */
		public static function queue( $type, $id, $lang, array $hashes, array $sources = array(), $holder = null ) {
			global $wpdb;
			$table = Uich_L10n_Schema::units_table();
			$added = 0;
			$held  = self::holds() ? max( 0, (int) $holder ) : -1;
			$keys  = self::valid_keys( $hashes );
			ksort( $keys, SORT_STRING ); // One key order for every request: concurrent saves lock rows in the same order.
			foreach ( array_chunk( $keys, self::CHUNK, true ) as $chunk ) {
				$values = array();
				$args   = array();
				foreach ( $chunk as $key => $hash ) {
					$values[] = $held >= 0 ? '(%s, %d, %s, %s, %s, %s, %s, %d)' : '(%s, %d, %s, %s, %s, %s, %s)';
					array_push( $args, (string) $type, (int) $id, (string) $lang, $key, 'pending', substr( (string) $hash, 0, 32 ), '' );
					if ( $held >= 0 ) {
						$args[] = $held;
					}
				}
				$n      = self::query_retry(
					$wpdb->prepare(
						"INSERT IGNORE INTO {$table} (object_type, object_id, lang, ukey, state, source_hash, value" . ( $held >= 0 ? ', held' : '' ) . ') VALUES ' . implode( ', ', $values ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Table name from Uich_L10n_Schema::units_table(); $values is a list of fixed placeholder tuples.
						$args
					)
				);
				$added += (int) $n;
			}
			if ( $sources ) {
				self::remember_sources( $type, $id, $sources );
			}
			if ( $added && 'post' === $type && class_exists( 'Uich_L10n_Overlay_Posts' ) ) {
				Uich_L10n_Overlay_Posts::forget_rows( (int) $id, (string) $lang ); // New pending rows: the safety net reads them again.
			}
			return $added;
		}

		/**
		 * Run a prepared write, again (up to RETRIES times, after a short pause) when the
		 * database answers a deadlock or a lock wait timeout: two saves at the same moment
		 * on MySQL 8 could lose their INSERT IGNORE otherwise. Other errors are not
		 * retried.
		 *
		 * @param string $sql Prepared SQL.
		 * @return int|bool $wpdb->query()'s answer.
		 */
		public static function query_retry( $sql ) {
			global $wpdb;
			for ( $try = 0; ; $try++ ) {
				$n = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared by the caller.
				if ( false !== $n || $try >= self::RETRIES || ! preg_match( '/deadlock|lock wait timeout/i', (string) $wpdb->last_error ) ) {
					return $n;
				}
				usleep( 20000 * ( $try + 1 ) );
			}
		}

		/**
		 * Retries of a write that hit a deadlock (query_retry()).
		 */
		const RETRIES = 3;

		/**
		 * Load the visible translations of one object in many languages: object
		 * cache first, then one query for the rest (hreflang reads every language).
		 *
		 * @param string   $type  Object type.
		 * @param int      $id    Object ID.
		 * @param string[] $langs Language codes.
		 * @return void
		 */
		public static function prefetch_langs( $type, $id, array $langs ) {
			global $wpdb;
			if ( ! in_array( $type, self::TYPES, true ) ) {
				return;
			}
			$want = array();
			foreach ( array_unique( array_filter( array_map( 'strval', $langs ) ) ) as $lang ) {
				$ck = self::cache_key( $type, $id, $lang );
				if ( ! isset( self::$memo[ $ck ] ) ) {
					$want[ $ck ] = $lang;
				}
			}
			if ( ! $want ) {
				return;
			}
			foreach ( wp_cache_get_multiple( array_keys( $want ), self::GROUP ) as $ck => $value ) {
				if ( is_array( $value ) ) {
					self::$memo[ $ck ] = $value;
					unset( $want[ $ck ] );
				}
			}
			if ( ! $want ) {
				return;
			}

			$table    = Uich_L10n_Schema::units_table();
			$langs_in = implode( ',', array_fill( 0, count( $want ), '%s' ) );
			$states   = implode( ',', array_fill( 0, count( self::VISIBLE ), '%s' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Table name from $wpdb; one %s per language and state.
			$source = self::source_column();
			$rows   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT lang, ukey, value, {$source}, source_hash FROM {$table} WHERE object_type = %s AND object_id = %d AND lang IN ({$langs_in}) AND state IN ({$states})",
					array_merge( array( $type, (int) $id ), array_values( $want ), self::VISIBLE )
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

			$found = array_fill_keys( array_keys( $want ), array() );
			foreach ( (array) $rows as $row ) {
				$ck = self::cache_key( $type, $id, (string) $row['lang'] );
				if ( isset( $found[ $ck ] ) && self::shown( $row ) ) {
					$found[ $ck ][ (string) $row['ukey'] ] = (string) $row['value'];
				}
			}
			foreach ( $found as $ck => $values ) {
				self::$memo[ $ck ] = $values;
			}
			wp_cache_set_multiple( $found, self::GROUP );
		}

		/**
		 * Translation memory: for source hashes, an up-to-date translation in a
		 * language from any unit of the same kind of object (posts of the same
		 * post type, terms with terms, options with options: a menu label and a
		 * page text are not the same context) — a person's or an approved one
		 * first, then the
		 * newest; never the test engine's). Text and attribute units are kept
		 * apart (their values have different forms); slugs are never shared
		 * (addresses are unique). Index lang_hash.
		 *
		 * @param string   $lang   Language code.
		 * @param string[] $hashes Source hashes.
		 * @param string   $type      Object type.
		 * @param string   $post_type For posts: their post type ('' = any).
		 * @param bool     $people    Whether a person's or an approved translation is reused ("Learn from my edits").
		 * @return array<string,array<string,string>> hash => { 'text'|'attr' => value }.
		 */
		public static function memory( $lang, array $hashes, $type = 'post', $post_type = '', $people = true ) {
			global $wpdb;
			$hashes = array_values( array_unique( array_filter( array_map( 'strval', $hashes ), 'strlen' ) ) );
			$out    = array();
			if ( ! $hashes ) {
				return $out;
			}
			$table = Uich_L10n_Schema::units_table();
			foreach ( array_chunk( $hashes, self::CHUNK ) as $chunk ) {
				$in = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Table name from $wpdb->prefix; one %s per hash in $in; the state list is a fixed literal.
				$same = '' === (string) $post_type ? '' : $wpdb->prepare( " AND EXISTS ( SELECT 1 FROM {$wpdb->posts} p WHERE p.ID = u.object_id AND p.post_type = %s )", (string) $post_type );
				$same .= ' AND ' . self::trusted_sql( 'u.' ); // A person's text travels to other objects only from someone who may edit them.
				$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"SELECT u.ukey, u.source_hash, u.value FROM {$table} u WHERE u.lang = %s AND u.source_hash IN ({$in}) AND u.object_type = %s AND u.state IN (" . ( $people ? "'human','reviewed','machine'" : "'machine'" ) . ") AND u.engine <> 'pseudo' AND u.value <> '' AND u.ukey NOT LIKE %s AND u.ukey NOT LIKE %s{$same}
						 ORDER BY u.state = 'machine', u.updated_at DESC",
						array_merge( array( (string) $lang ), $chunk, array( (string) $type, $wpdb->esc_like( 'f:slug' ) . '%', $wpdb->esc_like( 'f:base:' ) . '%' ) ) // Address bases are slugs, not memory.
					),
					ARRAY_A
				);
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
				foreach ( (array) $rows as $row ) {
					$form = false === strpos( (string) $row['ukey'], '@' ) ? 'text' : 'attr';
					if ( ! isset( $out[ $row['source_hash'] ][ $form ] ) ) {
						$out[ $row['source_hash'] ][ $form ] = (string) $row['value'];
					}
				}
			}
			return $out;
		}

		/**
		 * Store engine output. Only rows that are pending, machine or stale (or
		 * missing) change; human, review and reviewed rows are kept, in SQL. A
		 * row whose stored source text is not the one translated (the source
		 * changed while the engine was busy) is kept too: it waits for the new
		 * text instead of taking the old text's translation.
		 *
		 * @param string $type   Object type.
		 * @param int    $id     Object ID.
		 * @param string $lang   Language code.
		 * @param array  $units  key => { value: string (already sanitised), source_hash: string, source?: string }.
		 * @param string $engine Engine id.
		 * @return int Rows inserted or changed (MySQL affected-rows count).
		 */
		public static function put_machine( $type, $id, $lang, array $units, $engine ) {
			$changed = self::put_locked( $type, $id, $lang, $units, 'machine', substr( (string) $engine, 0, 20 ), true );
			self::flush( $type, $id, $lang );
			return $changed;
		}

		/**
		 * The upsert behind put_machine() and put_memory(): only pending, machine
		 * and stale rows (or missing rows) change, and with schema 2 only while
		 * the row's source text is the one translated (or unknown). Text and its
		 * source are written together, so a refused row keeps both.
		 *
		 * @param string $type       Object type.
		 * @param int    $id         Object ID.
		 * @param string $lang       Language code.
		 * @param array  $units      key => { value, source_hash, source? }.
		 * @param string $state      State written: machine or reviewed.
		 * @param string $engine     Engine id.
		 * @param bool   $reset_user Whether updated_by goes back to 0.
		 * @return int Rows inserted or changed (MySQL affected-rows count).
		 */
		private static function put_locked( $type, $id, $lang, array $units, $state, $engine, $reset_user ) {
			global $wpdb;
			$table   = Uich_L10n_Schema::units_table();
			$now     = current_time( 'mysql', true );
			$changed = 0;
			$sourced = Uich_L10n_Schema::current();
			$cond    = "state IN ('pending','machine','stale')";
			if ( $sourced ) {
				$cond .= " AND (VALUES(source) IS NULL OR source IS NULL OR source = '' OR CAST(source AS BINARY) = CAST(VALUES(source) AS BINARY))";
				// A unit held for an Editor (changed by a person without AI permission) is never
				// written by the engine or memory, even when the job read it before the change.
				$cond .= ' AND held = 0';
			}

			foreach ( array_chunk( self::valid_keys( $units ), self::CHUNK, true ) as $chunk ) {
				$values = array();
				$args   = array();
				foreach ( $chunk as $key => $unit ) {
					$source   = $sourced && isset( $unit['source'] ) && is_string( $unit['source'] ) ? $unit['source'] : null;
					$values[] = '(%s, %d, %s, %s, %s, %s, %s, %s, %d, %s' . ( $sourced ? ( null === $source ? ', NULL)' : ', %s)' ) : ')' );
					array_push(
						$args,
						(string) $type,
						(int) $id,
						(string) $lang,
						$key,
						(string) $state,
						substr( isset( $unit['source_hash'] ) ? (string) $unit['source_hash'] : '', 0, 32 ),
						isset( $unit['value'] ) ? (string) $unit['value'] : '',
						(string) $engine,
						0,
						$now
					);
					if ( null !== $source ) {
						$args[] = $source; // Unknown source: NULL in the SQL (prepare() has no NULL).
					}
				}
				// `state` and then `source` are assigned last: every IF() before them still
				// sees the old row. `source` goes after `state` because MariaDB answers
				// VALUES(source) with the row's new value once `source` is assigned, which
				// made every later IF() true (a refused row flipped to machine). The
				// `source` IF() therefore sees the new state: it also accepts the state just
				// written (a refused row keeps its state, so its source test still fails).
				$cond_src = $sourced ? str_replace( "state IN ('pending','machine','stale')", "state IN ('pending','machine','stale',%s)", $cond ) : '';
				$sql      = "INSERT INTO {$table} (object_type, object_id, lang, ukey, state, source_hash, value, engine, updated_by, updated_at" . ( $sourced ? ', source' : '' ) . ') VALUES ' . implode( ', ', $values ) . "
					ON DUPLICATE KEY UPDATE
						value = IF({$cond}, VALUES(value), value),
						source_hash = IF({$cond}, VALUES(source_hash), source_hash),
						engine = IF({$cond}, VALUES(engine), engine),
						" . ( $reset_user ? "updated_by = IF({$cond}, 0, updated_by),
						" : '' ) . "updated_at = IF({$cond}, VALUES(updated_at), updated_at),
						state = IF({$cond}, %s, state)" . ( $sourced ? ",
						source = IF({$cond_src}, COALESCE(VALUES(source), source), source)" : '' );
				$args[]   = (string) $state;
				if ( $sourced ) {
					$args[] = (string) $state;
				}
				$changed += (int) $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			}
			return $changed;
		}

		/**
		 * Store a person's translation: state human, whatever it was.
		 *
		 * @param string $type        Object type.
		 * @param int    $id          Object ID.
		 * @param string $lang        Language code.
		 * @param string $key         Unit key.
		 * @param string $value       Sanitised value.
		 * @param string $source_hash Hash of the source the person translated.
		 * @param int    $user_id     Editing user.
		 * @param string $source      Source text (schema 2; null = leave the stored one).
		 * @return bool
		 */
		public static function put_human( $type, $id, $lang, $key, $value, $source_hash, $user_id, $source = null ) {
			global $wpdb;
			if ( ! Uich_L10n_Unit_Key::is_valid( $key ) ) {
				return false;
			}
			$table = Uich_L10n_Schema::units_table();
			$ok    = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Uich_L10n_Schema::units_table().
					"INSERT INTO {$table} (object_type, object_id, lang, ukey, state, source_hash, value, engine, updated_by, updated_at) VALUES (%s, %d, %s, %s, 'human', %s, %s, '', %d, %s)
					 ON DUPLICATE KEY UPDATE value = VALUES(value), source_hash = VALUES(source_hash), engine = '', updated_by = VALUES(updated_by), updated_at = VALUES(updated_at), state = 'human'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					(string) $type,
					(int) $id,
					(string) $lang,
					$key,
					substr( (string) $source_hash, 0, 32 ),
					(string) $value,
					(int) $user_id,
					current_time( 'mysql', true )
				)
			);
			if ( false !== $ok && is_string( $source ) ) {
				self::remember_sources( $type, $id, array( (string) $key => $source ) );
			}
			self::flush( $type, $id, $lang );
			return false !== $ok;
		}

		/**
		 * Change one unit's state: machine -> reviewed (approve), review -> human
		 * (a person confirmed the kept text), human/reviewed -> stale (unlock for
		 * re-translation). The value is not touched.
		 *
		 * @param string $type  Object type.
		 * @param int    $id    Object ID.
		 * @param string $lang  Language code.
		 * @param string $key   Unit key.
		 * @param string $state New state (not pending).
		 * @return bool Whether a row changed.
		 */
		public static function set_state( $type, $id, $lang, $key, $state ) {
			global $wpdb;
			if ( 'pending' === $state || ! in_array( $state, self::STATES, true ) ) {
				return false;
			}
			$table = Uich_L10n_Schema::units_table();
			$n     = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"UPDATE {$table} SET state = %s, updated_at = %s WHERE object_type = %s AND object_id = %d AND lang = %s AND ukey = %s AND state <> 'pending'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$state,
					current_time( 'mysql', true ),
					(string) $type,
					(int) $id,
					(string) $lang,
					(string) $key
				)
			);
			self::flush( $type, $id, $lang );
			return $n > 0;
		}

		/**
		 * Take a person's text back (live editor "Reset to the original"): a
		 * human, review or reviewed row goes back to `pending` with no value, so
		 * the page shows the source text until the next job translates it again
		 * (translation memory first, then the engine). Machine, stale and pending
		 * rows are left alone.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code.
		 * @param string $key  Unit key.
		 * @return bool Whether a row changed.
		 */
		public static function release( $type, $id, $lang, $key ) {
			global $wpdb;
			$table = Uich_L10n_Schema::units_table();
			$n     = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"UPDATE {$table} SET state = 'pending', value = '', engine = '', updated_by = 0, updated_at = %s WHERE object_type = %s AND object_id = %d AND lang = %s AND ukey = %s AND state IN ('human','review','reviewed')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					current_time( 'mysql', true ),
					(string) $type,
					(int) $id,
					(string) $lang,
					(string) $key
				)
			);
			self::flush( $type, $id, $lang );
			return $n > 0;
		}

		/**
		 * Compare stored units with the object's current source, in every language.
		 * A changed source makes machine/reviewed units stale and human units
		 * review; pending rows take the new hash. Keys missing from $hashes are
		 * left alone here; prune() removes them, and a person's rows keep
		 * their keys reserved.
		 *
		 * The AI hold is written in the same statements: with a
		 * $holder (holder()), every row whose source text this change altered gets
		 * `held` = that user ID (a person without AI permission; an already stale or
		 * pending row too) or 0 (a person with it). "Altered" compares the stored
		 * source text with the new one, so a row an Editor changed earlier is not
		 * held by an Author's save of another text. No holder (background work):
		 * `held` is left as it is.
		 *
		 * @param string               $type    Object type.
		 * @param int                  $id      Object ID.
		 * @param array<string,string> $hashes  key => current source hash.
		 * @param array<string,string> $sources key => current source text (schema 2).
		 * @param int|null             $holder  holder() of the change, null for background work.
		 * @return array{stale:int,review:int,pending:int,held:int}
		 */
		public static function mark_stale( $type, $id, array $hashes, array $sources = array(), $holder = null ) {
			global $wpdb;
			$counts = array(
				'stale'   => 0,
				'review'  => 0,
				'pending' => 0,
				'held'    => 0,
			);
			$table  = Uich_L10n_Schema::units_table();
			$holds  = self::holds() && null !== $holder;
			$hold   = $holds ? max( 0, (int) $holder ) : 0;
			$cols   = 'id, lang, ukey, state, source_hash' . ( self::holds() ? ', source' : ', NULL AS source' );
			$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT {$cols} FROM {$table} WHERE object_type = %s AND object_id = %d", (string) $type, (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			$to    = array(); // "state|held" => row IDs ('' state: only `held` changes).
			$langs = array();
			// A page's address in a language belongs to the slug writer (Uich_L10n_Writer_Overlay):
			// the source's own slug changing never makes it stale.
			$own_slug = 'post' === $type && class_exists( 'Uich_L10n_Overlay_Posts' ) && Uich_L10n_Overlay_Posts::is_overlay( (int) $id );
			foreach ( (array) $rows as $row ) {
				$key = (string) $row['ukey'];
				if ( ! isset( $hashes[ $key ] ) || ( $own_slug && 'f:slug' === $key ) ) {
					continue;
				}
				$touched = $hashes[ $key ] !== $row['source_hash'];
				$changed = $holds && self::source_altered( $row, $sources, $key, $touched );
				if ( ! $touched && ! $changed ) {
					continue;
				}
				$langs[ (string) $row['lang'] ] = true;
				if ( $touched && 'pending' === $row['state'] ) {
					$counts['held'] += self::rehash_pending( $table, $row, $hashes[ $key ], $changed, $hold );
					++$counts['pending'];
					continue;
				}
				$state = $touched ? self::stale_state( $row['state'] ) : '';
				if ( '' === $state && ! $changed ) {
					continue;
				}
				$to[ self::tally_stale( $counts, $state, $changed, $hold ) ][] = (int) $row['id'];
			}
			self::apply_stale( $table, $to );
			if ( $sources ) {
				self::remember_sources( $type, $id, $sources );
			}
			foreach ( array_keys( $langs ) as $lang ) {
				self::flush( $type, $id, $lang );
			}
			return $counts;
		}

		/**
		 * Whether units carry the AI hold (schema 5).
		 *
		 * @return bool
		 */
		public static function holds() {
			return Uich_L10n_Schema::current();
		}

		/**
		 * The hold a change by the code running now gives the units it alters: null for
		 * background work (no person; the hold is left as it is), 0 for a person who may
		 * start AI translation (Uich_L10n_Core::AI_CAP), else that person's user ID (the
		 * units wait for an Editor or Administrator).
		 *
		 * @return int|null
		 */
		public static function holder() {
			if ( ! Uich_L10n_Core::person() ) {
				return null;
			}
			return current_user_can( Uich_L10n_Core::AI_CAP ) ? 0 : (int) get_current_user_id();
		}

		/**
		 * Whether the code running now may release held units: a person with AI permission.
		 * Background work never releases; the site owner's WP-CLI commands release what they
		 * cover explicitly (release_scope( $scope, true ), set_held()).
		 *
		 * @return bool
		 */
		public static function releaser() {
			return Uich_L10n_Core::person() && current_user_can( Uich_L10n_Core::AI_CAP );
		}

		/**
		 * Hold or release units: `held` = $holder on the object's rows (some languages, some
		 * keys), one statement. Callers check who acts (holder(), releaser()).
		 *
		 * @param string        $type   Object type.
		 * @param int           $id     Object ID.
		 * @param int           $holder User ID to hold for, 0 to release.
		 * @param string[]|null $langs  Language codes (null: all).
		 * @param string[]|null $keys   Unit keys (null: all).
		 * @return int Rows changed.
		 */
		public static function set_held( $type, $id, $holder, $langs = null, $keys = null ) {
			global $wpdb;
			if ( ! self::holds() ) {
				return 0;
			}
			$table = Uich_L10n_Schema::units_table();
			$sql   = "UPDATE {$table} SET held = %d WHERE object_type = %s AND object_id = %d AND held <> %d";
			$args  = array( max( 0, (int) $holder ), (string) $type, (int) $id, max( 0, (int) $holder ) );
			if ( null !== $langs ) {
				$langs = array_values( array_map( 'strval', (array) $langs ) );
				if ( ! $langs ) {
					return 0;
				}
				$sql  .= ' AND lang IN (' . implode( ',', array_fill( 0, count( $langs ), '%s' ) ) . ')';
				$args  = array_merge( $args, $langs );
			}
			if ( null !== $keys ) {
				$keys = array_values( array_map( 'strval', (array) $keys ) );
				if ( ! $keys ) {
					return 0;
				}
				$sql  .= ' AND ukey IN (' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ')';
				$args  = array_merge( $args, $keys );
			}
			$n = (int) $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			if ( $n > 0 ) {
				foreach ( null === $langs ? array_keys( Uich_L10n_Languages::secondary( false ) ) : $langs as $lang ) {
					self::flush( $type, $id, (string) $lang );
				}
			}
			return $n;
		}

		/**
		 * Release the held units of a scope ({ lang?, type?, id? }; [] = the whole site) when
		 * the code running now may (releaser()): Re-translate.
		 *
		 * @param array $scope Scope.
		 * @param bool  $owner The site owner's WP-CLI command (no user): release.
		 * @return int Rows released.
		 */
		public static function release_scope( array $scope, $owner = false ) {
			global $wpdb;
			if ( ! self::holds() || ! ( $owner || self::releaser() ) ) {
				return 0;
			}
			$table                  = Uich_L10n_Schema::units_table();
			list( $where, $params ) = self::where( $scope );
			$n                      = (int) $wpdb->query( $params ? $wpdb->prepare( "UPDATE {$table} SET held = 0 WHERE held <> 0 AND {$where}", $params ) : "UPDATE {$table} SET held = 0 WHERE held <> 0 AND {$where}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			if ( $n > 0 ) {
				self::flush_all();
			}
			return $n;
		}

		/**
		 * Units that wait for an Editor in a scope (pending or stale, held).
		 *
		 * @param array $scope { lang?, type?, id? }.
		 * @return int
		 */
		public static function held_count( array $scope ) {
			global $wpdb;
			if ( ! self::holds() ) {
				return 0;
			}
			$table                  = Uich_L10n_Schema::units_table();
			list( $where, $params ) = self::included( self::where( $scope, array( 'pending', 'stale' ) ), $scope );
			return (int) $wpdb->get_var( $params ? $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE held <> 0 AND {$where}", $params ) : "SELECT COUNT(*) FROM {$table} WHERE held <> 0 AND {$where}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		}

		/**
		 * Units whose key is no longer in the object's source (a section or a
		 * text was removed after it was translated). No job can translate
		 * them, so they must never wait or count:
		 *   - pending, machine, stale and reviewed rows (engine or memory work,
		 *     reproducible) are deleted, in every language;
		 *   - review rows become human (a person's text with nothing left to
		 *     review against);
		 *   - human rows are kept: a person's work is never deleted automatically,
		 *     it still feeds translation memory, and it re-attaches when the key
		 *     comes back (an undo); human rows never wait or count as work.
		 * $keys must be the COMPLETE key set of the current source (the caller
		 * decides; Uich_L10n_Sync::prune() leaves out key families an extractor
		 * could not read). An empty set prunes nothing.
		 *
		 * @param string   $type Object type.
		 * @param int      $id   Object ID.
		 * @param string[] $keys Every key of the current source.
		 * @param string   $only Only keys starting with this prefix ('' = all).
		 * @param string[] $skip Key prefixes never pruned (families not read).
		 * @return array{deleted:int,to_human:int}
		 */
		public static function prune( $type, $id, array $keys, $only = '', array $skip = array() ) {
			global $wpdb;
			$out  = array(
				'deleted'  => 0,
				'to_human' => 0,
			);
			$keys = array_fill_keys( array_map( 'strval', $keys ), true );
			if ( ! $keys ) {
				return $out;
			}
			$table   = Uich_L10n_Schema::units_table();
			$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT id, lang, ukey, state FROM {$table} WHERE object_type = %s AND object_id = %d", (string) $type, (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$del     = array();
			$human   = array();
			$langs   = array();
			$waiting = array(); // lang => pending/stale rows removed (a run counted them as work).
			foreach ( (array) $rows as $row ) {
				$key = (string) $row['ukey'];
				if ( isset( $keys[ $key ] ) || ( '' !== $only && 0 !== strpos( $key, $only ) ) ) {
					continue;
				}
				if ( 0 === strpos( $key, 't:' ) && false !== strpos( $key, '~' ) && isset( $keys[ Uich_L10n_Unit_Key::text_base( $key ) ] ) ) {
					continue; // A heading-specific translation of a text the page still has.
				}
				foreach ( $skip as $prefix ) {
					if ( '' !== (string) $prefix && 0 === strpos( $key, (string) $prefix ) ) {
						continue 2;
					}
				}
				if ( 'human' === $row['state'] ) {
					continue;
				}
				$langs[ (string) $row['lang'] ] = true;
				if ( 'review' === $row['state'] ) {
					$human[] = (int) $row['id'];
				} else {
					$del[] = (int) $row['id'];
					if ( 'pending' === $row['state'] || 'stale' === $row['state'] ) {
						$waiting[ (string) $row['lang'] ] = ( isset( $waiting[ (string) $row['lang'] ] ) ? $waiting[ (string) $row['lang'] ] : 0 ) + 1;
					}
				}
			}
			foreach ( array_chunk( $del, self::CHUNK ) as $chunk ) {
				$in              = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
				$out['deleted'] += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$in})", $chunk ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			foreach ( array_chunk( $human, self::CHUNK ) as $chunk ) {
				$in               = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
				$out['to_human'] += (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET state = 'human' WHERE id IN ({$in})", $chunk ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			if ( $waiting && class_exists( 'Uich_L10n_Runs' ) ) {
				Uich_L10n_Runs::removed( (string) $type, (int) $id, $waiting );
			}
			if ( $del || $human ) {
				unset( self::$keys[ $type . ':' . (int) $id ] );
				foreach ( array_keys( $langs ) as $lang ) {
					self::flush( $type, $id, $lang );
				}
			}
			return $out;
		}

		/**
		 * Distinct unit keys of an object, all languages and states.
		 *
		 * @param string $type   Object type.
		 * @param int    $id     Object ID.
		 * @param string $prefix Only keys starting with this.
		 * @return string[]
		 */
		public static function keys( $type, $id, $prefix = '' ) {
			global $wpdb;
			$mk = $type . ':' . (int) $id;
			if ( ! isset( self::$keys[ $mk ] ) ) {
				$table             = Uich_L10n_Schema::units_table();
				$col               = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT ukey FROM {$table} WHERE object_type = %s AND object_id = %d", (string) $type, (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::$keys[ $mk ] = array_map( 'strval', (array) $col );
			}
			if ( '' === $prefix ) {
				return self::$keys[ $mk ];
			}
			$out = array();
			foreach ( self::$keys[ $mk ] as $key ) {
				if ( 0 === strpos( $key, $prefix ) ) {
					$out[] = $key;
				}
			}
			return $out;
		}

		/**
		 * Delete every unit of an object.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @return int Rows removed.
		 */
		public static function delete_object( $type, $id ) {
			global $wpdb;
			$table   = Uich_L10n_Schema::units_table();
			$langs   = $wpdb->get_results( $wpdb->prepare( "SELECT lang, SUM(state IN ('pending','stale')) AS w FROM {$table} WHERE object_type = %s AND object_id = %d GROUP BY lang", (string) $type, (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! $langs ) {
				return 0; // No rows: no DELETE and no flush (most deletes).
			}
			$n       = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE object_type = %s AND object_id = %d", (string) $type, (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$waiting = array();
			foreach ( (array) $langs as $row ) {
				self::flush( $type, $id, (string) $row['lang'] );
				if ( (int) $row['w'] > 0 ) {
					$waiting[ (string) $row['lang'] ] = (int) $row['w'];
				}
			}
			if ( $n > 0 && $waiting && class_exists( 'Uich_L10n_Runs' ) ) {
				Uich_L10n_Runs::removed( (string) $type, (int) $id, $waiting );
			}
			return $n;
		}

		/**
		 * Delete some keys of an object in every language (texts that are no
		 * longer translated, such as code), or in one language only (a
		 * per-language override taken back: Uich_L10n_Overrides).
		 *
		 * @param string   $type Object type.
		 * @param int      $id   Object ID.
		 * @param string[] $keys Unit keys.
		 * @param string   $lang One language code ('' = every language).
		 * @return int Rows removed.
		 */
		public static function delete_keys( $type, $id, array $keys, $lang = '' ) {
			global $wpdb;
			$keys = array_values( array_filter( array_map( 'strval', $keys ), 'strlen' ) );
			if ( ! $keys ) {
				return 0;
			}
			$table = Uich_L10n_Schema::units_table();
			$in    = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
			$args  = array_merge( array( (string) $type, (int) $id ), $keys );
			$one   = '';
			if ( '' !== (string) $lang ) {
				$one    = ' AND lang = %s';
				$args[] = (string) $lang;
			}
			$langs = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT lang FROM {$table} WHERE object_type = %s AND object_id = %d AND ukey IN ({$in}){$one}", $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			if ( ! $langs ) {
				return 0;
			}
			$n = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE object_type = %s AND object_id = %d AND ukey IN ({$in}){$one}", $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			foreach ( (array) $langs as $lang ) {
				self::flush( $type, $id, (string) $lang );
			}
			return $n;
		}

		/**
		 * Delete every unit in a language (the language was removed).
		 *
		 * @param string $lang Language code.
		 * @return int Rows removed.
		 */
		public static function delete_lang( $lang ) {
			global $wpdb;
			$table = Uich_L10n_Schema::units_table();
			$n     = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE lang = %s", (string) $lang ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( class_exists( 'Uich_L10n_Slug_Map' ) ) {
				Uich_L10n_Slug_Map::delete_lang( (string) $lang ); // No units_changed here.
			}
			// What else remembers pages per language: the "Show this page" switches (else the
			// language added again finds every page switched as before) and the former slugs
			// ("lang:slug", 301s from addresses of the deleted language).
			if ( is_callable( array( 'Uich_L10n_Overlay_Posts', 'forget_lang' ) ) ) {
				Uich_L10n_Overlay_Posts::forget_lang( (string) $lang );
			}
			$like = $wpdb->esc_like( (string) $lang . ':' ) . '%';
			foreach ( array( 'post' => $wpdb->postmeta, 'term' => $wpdb->termmeta ) as $meta_type => $meta_table ) {
				$values = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_value FROM {$meta_table} WHERE meta_key = '_uich_l10n_old_slug' AND meta_value LIKE %s", $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				foreach ( (array) $values as $value ) {
					delete_metadata( $meta_type, 0, '_uich_l10n_old_slug', (string) $value, true );
				}
			}
			self::flush_all();
			return $n;
		}

		/**
		 * Unit counts by language and state.
		 *
		 * @param string $type Object type, '' for all.
		 * @param int[]  $ids  Only these objects (requires $type).
		 * @return array<string,array<string,int>> lang => state => count.
		 */
		public static function coverage( $type = '', array $ids = array() ) {
			global $wpdb;
			$table = Uich_L10n_Schema::units_table();
			$sql   = "SELECT lang, state, COUNT(*) AS n FROM {$table} WHERE 1=1";
			$args  = array();
			if ( '' !== $type ) {
				$sql   .= ' AND object_type = %s';
				$args[] = (string) $type;
				$ids    = array_values( array_filter( array_map( 'intval', $ids ) ) );
				if ( $ids ) {
					$sql .= ' AND object_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
					$args = array_merge( $args, $ids );
				}
			}
			list( $sql, $args ) = self::included( array( $sql, $args ), '' !== $type ? array( 'type' => (string) $type ) : array() );
			$sql               .= ' GROUP BY lang, state';
			$rows               = $args ? $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ) : $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared

			$out = array();
			foreach ( (array) $rows as $row ) {
				$out[ (string) $row['lang'] ][ (string) $row['state'] ] = (int) $row['n'];
			}
			return $out;
		}

		/**
		 * Store the current source text of an object's keys, in every language's
		 * row (one statement per chunk). Rows that do not exist yet are not
		 * created. No-op before schema 2.
		 *
		 * @param string               $type    Object type.
		 * @param int                  $id      Object ID.
		 * @param array<string,string> $sources key => source text.
		 * @param bool                 $missing Only rows with no source text yet whose
		 *                                      source hash is this text's (the text the
		 *                                      translation was made from).
		 * @return int Rows changed.
		 */
		public static function remember_sources( $type, $id, array $sources, $missing = false ) {
			global $wpdb;
			if ( ! $sources || ! Uich_L10n_Schema::current() ) {
				return 0;
			}
			$table   = Uich_L10n_Schema::units_table();
			$changed = 0;
			foreach ( array_chunk( self::valid_keys( $sources ), self::CHUNK, true ) as $chunk ) {
				$case = '';
				$args = array();
				$only = '';
				$tail = array();
				foreach ( $chunk as $key => $text ) {
					$case .= ' WHEN %s THEN %s';
					array_push( $args, (string) $key, (string) $text );
					if ( $missing ) {
						$only .= ' WHEN %s THEN %s';
						array_push( $tail, (string) $key, Uich_L10n_Hash::of( (string) $text ) );
					}
				}
				$only     = $missing ? " AND source IS NULL AND source_hash = CASE ukey{$only} END" : '';
				$in       = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
				$args     = array_merge( $args, array( (string) $type, (int) $id ), array_map( 'strval', array_keys( $chunk ) ), $tail );
				$changed += (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"UPDATE {$table} SET source = CASE ukey{$case} ELSE source END WHERE object_type = %s AND object_id = %d AND ukey IN ({$in}){$only}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$args
					)
				);
			}
			return $changed;
		}

		/**
		 * The Translations list: rows filtered and paged.
		 *
		 * @param array $args {
		 *     lang?:     string language code ('' = every secondary language),
		 *     state?:    string a state, 'needs-review' (= review), 'untranslated' (= pending), 'person' (= reviewed + human), '' = all,
		 *     type?:     string object type (post|term|option|string),
		 *     id?:       int object ID (with type),
		 *     q?:        string search in source and translation (<= 200 chars),
		 *     engine?:   string engine id ('tm' = from translation memory),
		 *     family?:   'fields' (fld: keys) | 'labels' (lbl: keys) | 'media' (units of attachments) | 'site' (site text without lbl: keys),
		 *     orderby?:  'object' (default: by object, language, key) | 'updated' (newest first),
		 *     langs?:    string[] only these languages (when no lang),
		 *     live?:     bool only work that counts: no trashed, deleted or excluded content, no switched-off types or site text,
		 *     page?:     int 1-based,
		 *     per_page?: int 1..100 (default 50),
		 * } Filters and paging.
		 * @return array { rows: array[], total: int, page: int, per_page: int }
		 */
		public static function search( array $args ) {
			global $wpdb;
			$table                  = Uich_L10n_Schema::units_table();
			$per_page               = isset( $args['per_page'] ) ? max( 1, min( ! empty( $args['id'] ) ? 500 : 100, (int) $args['per_page'] ) ) : 50; // One object's texts: up to 500 at once.
			$page                   = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
			list( $where, $params ) = self::where( $args );
			if ( ! empty( $args['live'] ) ) {
				// Only work that counts (as the Multilingual screen): excluded pages are left out too.
				list( $where, $params ) = self::included( array( $where, $params ), $args );
			}
			$q                      = isset( $args['q'] ) ? trim( (string) $args['q'] ) : '';
			if ( '' !== $q ) {
				$like     = '%' . $wpdb->esc_like( function_exists( 'mb_substr' ) ? mb_substr( $q, 0, 200 ) : substr( $q, 0, 200 ) ) . '%';
				$where   .= Uich_L10n_Schema::current() ? ' AND ( value LIKE %s OR source LIKE %s )' : ' AND value LIKE %s';
				$params[] = $like;
				if ( Uich_L10n_Schema::current() ) {
					$params[] = $like;
				}
			}
			$cols  = 'id, object_type, object_id, lang, ukey, state, source_hash, value, engine, updated_by, updated_at' . ( Uich_L10n_Schema::current() ? ', source, context, held' : '' );
			// Content first (pages, posts, custom post types, menus), then categories and tags, then
			// site texts, then theme and plugin texts: what a person wrote leads the list.
			$order = isset( $args['orderby'] ) && 'updated' === $args['orderby'] ? 'updated_at DESC, id DESC' : "CASE object_type WHEN 'post' THEN 0 WHEN 'term' THEN 1 WHEN 'option' THEN 2 ELSE 3 END, object_id, lang, ukey";
			$total = (int) $wpdb->get_var( $params ? $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $params ) : "SELECT COUNT(*) FROM {$table} WHERE {$where}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT {$cols} FROM {$table} WHERE {$where} ORDER BY {$order} LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) )
				),
				ARRAY_A
			);
			return array(
				'rows'     => array_map( array( __CLASS__, 'row_out' ), (array) $rows ),
				'total'    => $total,
				'page'     => $page,
				'per_page' => $per_page,
			);
		}

		/**
		 * Rows by ID (bulk actions; at most 500).
		 *
		 * @param int[] $ids Unit row IDs.
		 * @return array[] Rows as search() returns them, keyed by ID.
		 */
		public static function by_ids( array $ids ) {
			global $wpdb;
			$ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) ), 0, 500 );
			if ( ! $ids ) {
				return array();
			}
			$table = Uich_L10n_Schema::units_table();
			$cols  = 'id, object_type, object_id, lang, ukey, state, source_hash, value, engine, updated_by, updated_at' . ( Uich_L10n_Schema::current() ? ', source, context, held' : '' );
			$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT {$cols} FROM {$table} WHERE id IN ({$in})", $ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$out   = array();
			foreach ( (array) $rows as $row ) {
				$out[ (int) $row['id'] ] = self::row_out( $row );
			}
			return $out;
		}

		/**
		 * Change the state of rows by ID, following TRANSITIONS; rows that cannot
		 * make the move are skipped. 'human' keeps the value and takes the current
		 * source as the one translated (source_hash = hash of `source` when known).
		 * 'reviewed' and 'human' store the acting user in `updated_by`.
		 * The caller checks each row's object capability first.
		 *
		 * @param int[]  $ids     Unit row IDs.
		 * @param string $state   reviewed | human | stale.
		 * @param int    $user_id Acting user.
		 * @return array { changed: int, skipped: int[], already: int, objects: array[] { type, id, lang } }
		 */
		public static function bulk_state( array $ids, $state, $user_id = 0 ) {
			global $wpdb;
			$out = array(
				'changed' => 0,
				'skipped' => array(),
				'already' => 0,
				'objects' => array(),
			);
			if ( ! isset( self::TRANSITIONS[ $state ] ) ) {
				return $out;
			}
			$table = Uich_L10n_Schema::units_table();
			$now   = current_time( 'mysql', true );
			foreach ( self::by_ids( $ids ) as $id => $row ) {
				// Already in that state (e.g. Lock on a text a person edited): nothing to change.
				if ( $state === $row['state'] && 'stale' !== $state ) {
					++$out['already'];
					continue;
				}
				if ( ! in_array( $row['state'], self::TRANSITIONS[ $state ], true ) ) {
					$out['skipped'][] = (int) $id;
					continue;
				}
				$data = array(
					'state'      => $state,
					'updated_at' => $now,
				);
				if ( 'reviewed' === $state ) {
					$data['updated_by'] = (int) $user_id; // Who approved it.
				}
				if ( 'human' === $state ) {
					$data['updated_by'] = (int) $user_id;
					$data['engine']     = '';
					if ( isset( $row['source'] ) && null !== $row['source'] ) {
						$data['source_hash'] = Uich_L10n_Hash::of( (string) $row['source'] );
					}
				}
				$n = $wpdb->update( $table, $data, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				if ( $n ) {
					++$out['changed'];
					$ok                    = $row['object_type'] . ':' . $row['object_id'] . ':' . $row['lang'];
					$out['objects'][ $ok ] = array(
						'type' => (string) $row['object_type'],
						'id'   => (int) $row['object_id'],
						'lang' => (string) $row['lang'],
					);
				}
			}
			foreach ( $out['objects'] as $obj ) {
				self::flush( $obj['type'], $obj['id'], $obj['lang'] );
			}
			$out['objects'] = array_values( $out['objects'] );
			return $out;
		}

		/**
		 * Units in a scope, by state.
		 *
		 * @param array    $scope  { lang?, type?, id? }.
		 * @param string[] $states States ([] = all).
		 * @return int
		 */
		public static function count( array $scope, array $states = array() ) {
			global $wpdb;
			$table                  = Uich_L10n_Schema::units_table();
			list( $where, $params ) = self::included( self::where( $scope, $states ), $scope );
			return (int) $wpdb->get_var( $params ? $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $params ) : "SELECT COUNT(*) FROM {$table} WHERE {$where}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		}

		/**
		 * Size of the work in a scope, for estimates: units, characters of
		 * their stored source text, units whose source is not stored yet
		 * (counted at the average size of the others, else 60 characters),
		 * objects (distinct object and language: one queue job each) and the
		 * engine calls the queue will make: per object and language at
		 * least one, else one per Uich_L10n_Usage::BATCH_UNITS units or
		 * BATCH_CHARS characters, whichever needs more.
		 *
		 * The result is remembered for the request (last_work()).
		 *
		 * @param array    $scope  { lang?, type?, id? }.
		 * @param string[] $states States, default pending + stale.
		 * @return array { units, chars, unknown, objects, calls }
		 */
		public static function chars( array $scope, array $states = array( 'pending', 'stale' ) ) {
			global $wpdb;
			$table = Uich_L10n_Schema::units_table();
			// The same units the status counts (Uich_L10n_Queue::coverage()): posts in the trash,
			// post types and site text switched off, and languages no longer set up never get a job.
			$scope['live'] = true;
			if ( empty( $scope['lang'] ) && ! isset( $scope['langs'] ) ) {
				$scope['langs'] = array_keys( Uich_L10n_Languages::secondary( false ) );
			}
			list( $where, $params ) = self::included( self::where( $scope, $states ), $scope, $table . '.' );
			// Only units of objects that still exist: rows left behind by deleted posts or terms
			// would otherwise inflate the estimate (they are removed by `audit --fix`).
			$where .= " AND ( {$table}.object_type IN ('option','string')"
				. " OR ( {$table}.object_type = 'post' AND EXISTS ( SELECT 1 FROM {$wpdb->posts} p WHERE p.ID = {$table}.object_id ) )"
				. " OR ( {$table}.object_type = 'term' AND EXISTS ( SELECT 1 FROM {$wpdb->terms} t WHERE t.term_id = {$table}.object_id ) ) )";
			$len    = Uich_L10n_Schema::current() ? 'CHAR_LENGTH(source)' : '0';
			$known  = Uich_L10n_Schema::current() ? 'SUM(source IS NOT NULL)' : '0';
			// One row per object and language, summed in the outer query (one statement).
			$inner      = "SELECT COUNT(*) AS n, COALESCE(SUM({$len}),0) AS c, {$known} AS k FROM {$table} WHERE {$where} GROUP BY object_type, object_id, lang";
			$sql        = 'SELECT COUNT(*) AS objects, COALESCE(SUM(n),0) AS units, COALESCE(SUM(c),0) AS chars, COALESCE(SUM(n - k),0) AS unknown,'
				. ' COALESCE(SUM(GREATEST(1, CEIL(n / %d), CEIL(c / %d))),0) AS calls FROM (' . $inner . ') w';
			$args       = array_merge( array( (int) Uich_L10n_Usage::BATCH_UNITS, (int) Uich_L10n_Usage::BATCH_CHARS ), $params );
			$row        = $wpdb->get_row( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$units      = $row ? (int) $row['units'] : 0;
			$chars      = $row ? (int) $row['chars'] : 0;
			$unknown    = $row ? (int) $row['unknown'] : 0;
			$known_n    = $units - $unknown;
			$avg        = $known_n > 0 ? $chars / $known_n : 60;
			$out        = array(
				'units'   => $units,
				'chars'   => (int) round( $chars + $unknown * $avg ),
				'unknown' => $unknown,
				'objects' => $row ? (int) $row['objects'] : 0,
				'calls'   => $row ? (int) $row['calls'] : 0,
			);
			self::$work = $out;
			return $out;
		}

		/**
		 * The last chars() result of this request (null: none).
		 *
		 * @return array|null
		 */
		public static function last_work() {
			return self::$work;
		}

		/**
		 * "Re-translate with new style": every `machine` unit in the
		 * scope becomes `stale` (its value stays visible until the engine answers).
		 * Never touches pending, reviewed, human, review or memory units.
		 * Idempotent; the caller enqueues the objects (objects()).
		 *
		 * $marks receives the rows marked, row ID => fingerprint of their source
		 * (mark_fingerprint()), so stopping the run can put back the ones no job
		 * re-translated yet (unmark_retranslate()).
		 *
		 * @param array $scope { lang?, type?, id? }.
		 * @param array $marks Out: row ID => fingerprint of the rows marked.
		 * @return int Units marked.
		 */
		public static function mark_retranslate( array $scope, &$marks = null ) {
			global $wpdb;
			$marks                  = array();
			$table                  = Uich_L10n_Schema::units_table();
			$source                 = Uich_L10n_Schema::current() ? 'source' : 'NULL AS source';
			// Only units a job will translate again, as the estimate counts them (chars()).
			list( $where, $params ) = self::included( self::where( $scope + array( 'live' => true ), array( 'machine' ) ), $scope );
			$sql                    = "SELECT id, source_hash, {$source} FROM {$table} WHERE {$where}";
			$rows                   = $wpdb->get_results( $params ? $wpdb->prepare( $sql, $params ) : $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$n                      = 0;
			foreach ( array_chunk( (array) $rows, self::CHUNK ) as $chunk ) {
				$ids = array();
				foreach ( $chunk as $row ) {
					$ids[]                     = (int) $row['id'];
					$marks[ (int) $row['id'] ] = self::mark_fingerprint( $row );
				}
				$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
				$n += (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET state = 'stale' WHERE state = 'machine' AND id IN ({$in})", $ids ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			if ( $n > 0 ) {
				self::flush_all();
			}
			return $n;
		}

		/**
		 * A stopped "Re-translate with new style" run: the rows it marked
		 * (mark_retranslate()) that are still `stale`, still have their value and
		 * whose source did not change since (same fingerprint) go back to
		 * `machine`, as they were. Rows a job already re-translated, and rows
		 * whose source changed meanwhile (really outdated), are left alone.
		 *
		 * @param array $marks Row ID => fingerprint, from mark_retranslate().
		 * @return int Rows put back.
		 */
		public static function unmark_retranslate( array $marks ) {
			global $wpdb;
			if ( ! $marks ) {
				return 0;
			}
			$table  = Uich_L10n_Schema::units_table();
			$source = Uich_L10n_Schema::current() ? 'source' : 'NULL AS source';
			$back   = array();
			foreach ( array_chunk( array_keys( $marks ), self::CHUNK ) as $chunk ) {
				$in   = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, source_hash, value, {$source} FROM {$table} WHERE state = 'stale' AND id IN ({$in})", $chunk ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				foreach ( (array) $rows as $row ) {
					if ( null !== $row['value'] && '' !== (string) $row['value'] && self::mark_fingerprint( $row ) === (int) $marks[ (int) $row['id'] ] ) {
						$back[] = (int) $row['id'];
					}
				}
			}
			$n = 0;
			foreach ( array_chunk( $back, self::CHUNK ) as $chunk ) {
				$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
				$n += (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET state = 'machine' WHERE state = 'stale' AND id IN ({$in})", $chunk ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			if ( $n > 0 ) {
				self::flush_all();
			}
			return $n;
		}

		/**
		 * Fingerprint of a row's source (stored hash + stored source text): a
		 * source change rewrites the stored text (remember_sources()), so the
		 * fingerprint tells a row only marked for re-translation from one that
		 * became outdated since.
		 *
		 * @param array $row { source_hash, source }.
		 * @return int
		 */
		private static function mark_fingerprint( array $row ) {
			return (int) crc32( (string) $row['source_hash'] . "\x1f" . ( null === $row['source'] ? "\x00" : (string) $row['source'] ) );
		}

		/**
		 * Units of excluded posts that would wait if they counted:
		 * pending (never translated) and stale rows, per object and language. With
		 * $fix, stale rows whose stored translation is for the CURRENT source (they
		 * were only marked by "Re-translate with new style") go back to `machine`:
		 * the value is kept and it is the translation of today's text. Stale rows of
		 * an older source and pending rows are kept as they are: they do not count
		 * while the page is excluded, and are translated when the exclusion goes.
		 *
		 * @param bool $fix Turn re-translate marks back.
		 * @return array[] { type, id, lang, pending, stale, unmarked }
		 */
		public static function excluded_work( $fix = false ) {
			global $wpdb;
			$ids = class_exists( 'Uich_L10n_Exclusions' ) ? Uich_L10n_Exclusions::excluded_ids() : array();
			if ( ! $ids ) {
				return array();
			}
			$table  = Uich_L10n_Schema::units_table();
			$source = Uich_L10n_Schema::current() ? 'source' : 'NULL AS source';
			$out    = array();
			$back   = array();
			foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
				$in   = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, object_id, lang, state, source_hash, value, {$source} FROM {$table} WHERE object_type = 'post' AND object_id IN ({$in}) AND state IN ('pending','stale') ORDER BY object_id, lang", $chunk ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				foreach ( (array) $rows as $row ) {
					$k = (int) $row['object_id'] . ':' . (string) $row['lang'];
					if ( ! isset( $out[ $k ] ) ) {
						$out[ $k ] = array(
							'type'     => 'post',
							'id'       => (int) $row['object_id'],
							'lang'     => (string) $row['lang'],
							'pending'  => 0,
							'stale'    => 0,
							'unmarked' => 0,
						);
					}
					++$out[ $k ][ 'pending' === $row['state'] ? 'pending' : 'stale' ];
					$current = null !== $row['source'] && Uich_L10n_Hash::of( (string) $row['source'] ) === (string) $row['source_hash'];
					if ( $fix && 'stale' === $row['state'] && null !== $row['value'] && '' !== (string) $row['value'] && $current ) {
						$back[] = (int) $row['id'];
						++$out[ $k ]['unmarked'];
					}
				}
			}
			foreach ( array_chunk( $back, self::CHUNK ) as $chunk ) {
				$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
				$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET state = 'machine' WHERE state = 'stale' AND id IN ({$in})", $chunk ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			if ( $back ) {
				self::flush_all();
			}
			return array_values( $out );
		}

		/**
		 * Objects with units in some states, paged by a cursor, for fanning out
		 * queue jobs (one job per object and language).
		 *
		 * @param array    $scope  { lang?, type?, id? }.
		 * @param string[] $states States, default pending + stale.
		 * @param string   $after  Cursor from the previous page ('' = start).
		 * @param int      $limit  1..500.
		 * @return array { objects: array[] { type, id, lang }, next: string ('' = done) }
		 */
		public static function objects( array $scope, array $states = array( 'pending', 'stale' ), $after = '', $limit = 200 ) {
			global $wpdb;
			$table = Uich_L10n_Schema::units_table();
			$limit = max( 1, min( 500, (int) $limit ) );
			// Objects for machine work only: units held for an Editor never make a job.
			list( $where, $params ) = self::included( self::where( array_merge( $scope, array( 'unheld' => true ) ), $states ), $scope );
			if ( preg_match( '/^([a-z]{1,10}):(\d+):([a-z0-9-]{1,12})$/', (string) $after, $m ) ) {
				$where   .= ' AND ( object_type, object_id, lang ) > ( %s, %d, %s )';
				$params[] = $m[1];
				$params[] = (int) $m[2];
				$params[] = $m[3];
			}
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT DISTINCT object_type, object_id, lang FROM {$table} WHERE {$where} ORDER BY object_type, object_id, lang LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					array_merge( $params, array( $limit ) )
				),
				ARRAY_A
			);
			$out  = array();
			foreach ( (array) $rows as $row ) {
				$out[] = array(
					'type' => (string) $row['object_type'],
					'id'   => (int) $row['object_id'],
					'lang' => (string) $row['lang'],
				);
			}
			$last = end( $out );
			return array(
				'objects' => $out,
				'next'    => count( $out ) === $limit && $last ? $last['type'] . ':' . $last['id'] . ':' . $last['lang'] : '',
			);
		}

		/**
		 * SQL condition: a row reused beyond its own object (translation memory, prompt examples)
		 * was written by the engine or the system (updated_by 0), or by a person who may edit
		 * other people's content (an Editor or Administrator). A Contributor's or Author's wording stays on their own post: it never
		 * becomes the translation of a page or site text they cannot edit, nor an AI example.
		 *
		 * @param string $alias Column prefix ('' or 'u.').
		 * @return string
		 */
		public static function trusted_sql( $alias = '' ) {
			$ids = self::trusted_authors();
			$col = preg_replace( '/[^a-z.]/', '', (string) $alias ) . 'updated_by';
			return $ids ? "( {$col} = 0 OR {$col} IN (" . implode( ',', array_map( 'intval', $ids ) ) . ') )' : "{$col} = 0";
		}

		/**
		 * Users whose translations may be reused on other objects (trusted_sql()).
		 *
		 * @return int[]
		 */
		public static function trusted_authors() {
			static $ids = null;
			if ( null === $ids ) {
				$caps = array( 'edit_others_posts', 'manage_options' );
				$ids = array_map(
					'intval',
					(array) get_users(
						array(
							'capability__in' => $caps,
							'fields'         => 'ID',
							'number'         => 500,
						)
					)
				);
			}
			return $ids;
		}

		/**
		 * Translation memory: a person's translation of each source hash in a
		 * language (human rows first, newest first; review rows also count, as
		 * the translation of the source they were written for). "Learn
		 * from my edits"; memory() is the merge branch's reuse of any up-to-date
		 * translation before the engine.
		 *
		 * @param string   $lang   Language code.
		 * @param string[] $hashes Source hashes.
		 * @return array<string,string> hash => value.
		 */
		public static function person_memory( $lang, array $hashes ) {
			global $wpdb;
			$hashes = array_values( array_unique( array_filter( array_map( 'strval', $hashes ) ) ) );
			if ( ! $hashes ) {
				return array();
			}
			$table = Uich_L10n_Schema::units_table();
			$out   = array();
			foreach ( array_chunk( $hashes, self::CHUNK ) as $chunk ) {
				$in   = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
				$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"SELECT source_hash, value FROM {$table} WHERE lang = %s AND source_hash IN ({$in}) AND state IN ('human','review') AND " . self::trusted_sql( '' ) . ' ORDER BY state = \'human\' DESC, updated_at DESC', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						array_merge( array( (string) $lang ), $chunk )
					),
					ARRAY_A
				);
				foreach ( (array) $rows as $row ) {
					if ( ! isset( $out[ $row['source_hash'] ] ) && '' !== (string) $row['value'] ) {
						$out[ (string) $row['source_hash'] ] = (string) $row['value'];
					}
				}
			}
			return $out;
		}

		/**
		 * Translation memory before the engine: store values a person
		 * already wrote for the same source as `reviewed`, engine `tm`. Like
		 * put_machine(), only pending, machine and stale rows (or missing rows)
		 * change; human, review and person-reviewed rows are kept, in SQL.
		 *
		 * @param string $type  Object type.
		 * @param int    $id    Object ID.
		 * @param string $lang  Language code.
		 * @param array  $units key => { value, source_hash, source? }.
		 * @return int Rows inserted or changed.
		 */
		public static function put_memory( $type, $id, $lang, array $units ) {
			$changed = self::put_locked( $type, $id, $lang, $units, 'reviewed', self::ENGINE_MEMORY, false );
			self::flush( $type, $id, $lang );
			return $changed;
		}

		/**
		 * Every visible value already loaded in this request for a language (the
		 * request memo): the safety net skips text that is already a translation.
		 * No query.
		 *
		 * @param string $lang Language code.
		 * @return array<string,bool> canonical value => true.
		 */
		public static function served( $lang ) {
			$out    = array();
			$suffix = ':' . (string) $lang;
			foreach ( self::$memo as $ck => $values ) {
				if ( substr( $ck, -strlen( $suffix ) ) !== $suffix ) {
					continue;
				}
				foreach ( $values as $value ) {
					$text = trim( Uich_L10n_Text::replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
					if ( '' !== $text ) {
						$out[ $text ] = true;
					}
				}
			}
			return $out;
		}

		/**
		 * Source hashes of every unit of some objects in one language, whatever
		 * the state (pending included): the safety net leaves those texts to the
		 * pipeline. One query; at most 500 objects.
		 *
		 * @param string $type Object type.
		 * @param int[]  $ids  Object IDs (sources).
		 * @param string $lang Language code.
		 * @return array<string,bool> source_hash => true.
		 */
		public static function source_hashes( $type, array $ids, $lang ) {
			global $wpdb;
			$ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) ), 0, 500 );
			if ( ! $ids || ! in_array( $type, self::TYPES, true ) || ! Uich_L10n_Schema::ready() ) {
				return array();
			}
			$table = Uich_L10n_Schema::units_table();
			$col   = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT DISTINCT source_hash FROM {$table} WHERE object_type = %s AND lang = %s AND object_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ") AND source_hash <> ''", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					array_merge( array( (string) $type, (string) $lang ), $ids )
				)
			);
			return array_fill_keys( array_map( 'strval', (array) $col ), true );
		}

		/**
		 * Translation memory: rows of a language whose source has this hash and
		 * that no person decided (pending, machine, or adopted before) take a
		 * person's translation: state `reviewed`, engine `tm`. The row the person
		 * edited is left out, and so is every object the person may not edit
		 * (their own text never reaches someone else's page). At most ADOPT_MAX
		 * rows per call. Address units (`f:slug`) never take part, either way: a
		 * page's slug unit is hashed from its source title, so a title edit would
		 * otherwise become the page's address and take it offline.
		 *
		 * @param string $lang    Language code.
		 * @param string $hash    Source hash.
		 * @param string $value   Sanitised value (valid for any source with this hash).
		 * @param int    $user_id The person.
		 * @param array  $except  { type, id, key } of the edited row.
		 * @return array { count: int, objects: array[] { type, id, lang } }
		 */
		public static function adopt( $lang, $hash, $value, $user_id, array $except = array() ) {
			global $wpdb;
			$out   = array(
				'count'   => 0,
				'objects' => array(),
			);
			if ( isset( $except['key'] ) && self::is_slug_key( (string) $except['key'] ) ) {
				return $out; // An address is not a translation to reuse.
			}
			$table = Uich_L10n_Schema::units_table();
			$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT id, object_type, object_id, ukey FROM {$table} WHERE lang = %s AND source_hash = %s AND ukey NOT LIKE %s AND ( state IN ('pending','machine') OR ( state = 'reviewed' AND engine = %s ) ) LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					(string) $lang,
					(string) $hash,
					$wpdb->esc_like( 'f:slug' ) . '%',
					self::ENGINE_MEMORY,
					self::ADOPT_MAX + 1
				),
				ARRAY_A
			);
			$ids   = array();
			$may   = array();
			foreach ( (array) $rows as $row ) {
				if ( isset( $except['type'], $except['id'], $except['key'] ) && (string) $row['object_type'] === (string) $except['type'] && (int) $row['object_id'] === (int) $except['id'] && (string) $row['ukey'] === (string) $except['key'] ) {
					continue;
				}
				if ( self::is_slug_key( (string) $row['ukey'] ) ) {
					continue; // Belt and braces for the SQL filter above.
				}
				$ok = $row['object_type'] . ':' . $row['object_id'];
				if ( ! isset( $may[ $ok ] ) ) {
					$may[ $ok ] = self::user_may_edit( (int) $user_id, (string) $row['object_type'], (int) $row['object_id'] );
				}
				if ( ! $may[ $ok ] ) {
					continue;
				}
				if ( count( $ids ) >= self::ADOPT_MAX ) {
					break;
				}
				$ids[]                 = (int) $row['id'];
				$out['objects'][ $ok ] = array(
					'type' => (string) $row['object_type'],
					'id'   => (int) $row['object_id'],
					'lang' => (string) $lang,
				);
			}
			if ( ! $ids ) {
				$out['objects'] = array();
				return $out;
			}
			$now = current_time( 'mysql', true );
			foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
				$in            = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
				$out['count'] += (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"UPDATE {$table} SET value = %s, state = 'reviewed', engine = %s, updated_by = %d, updated_at = %s WHERE id IN ({$in}) AND source_hash = %s AND ukey NOT LIKE %s AND ( state IN ('pending','machine') OR ( state = 'reviewed' AND engine = %s ) )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						array_merge( array( (string) $value, self::ENGINE_MEMORY, (int) $user_id, $now ), $chunk, array( (string) $hash, $wpdb->esc_like( 'f:slug' ) . '%', self::ENGINE_MEMORY ) )
					)
				);
			}
			foreach ( $out['objects'] as $obj ) {
				self::flush( $obj['type'], $obj['id'], $obj['lang'] );
			}
			$out['objects'] = array_values( $out['objects'] );
			return $out;
		}

		/**
		 * Whether a unit key is an address (slug) unit: `f:slug` and anything under it, and the
		 * translated address bases `f:base:`: never adopted into, or from, other texts.
		 *
		 * @param string $key Unit key.
		 * @return bool
		 */
		public static function is_slug_key( $key ) {
			return 0 === strpos( (string) $key, 'f:slug' ) || 0 === strpos( (string) $key, 'f:base:' );
		}

		/**
		 * Whether a user may change an object's translations: the object's own
		 * capability; site texts and theme/plugin texts need manage_options.
		 *
		 * @param int    $user_id User ID.
		 * @param string $type    Object type.
		 * @param int    $id      Object ID.
		 * @return bool
		 */
		private static function user_may_edit( $user_id, $type, $id ) {
			if ( $user_id <= 0 ) {
				return false;
			}
			if ( 'post' === $type ) {
				return Uich_L10n_Human::user_can_translate_post( $user_id, $id ); // A template: edit_others_posts.
			}
			if ( 'term' === $type ) {
				return $id > 0 && user_can( $user_id, 'edit_term', $id );
			}
			return user_can( $user_id, 'manage_options' );
		}

		/**
		 * Translation memory examples for a prompt: up to $limit pairs a person
		 * wrote in this language (current source only), the ones sharing the most
		 * words with $text first, then the newest. Reads the 200 newest human
		 * rows: one query, no index scan of the whole table.
		 *
		 * @param string $lang  Language code.
		 * @param string $text  The texts about to be translated, joined.
		 * @param int    $limit Pairs (1..30).
		 * @return array[] { source, value }
		 */
		public static function examples( $lang, $text, $limit = 12 ) {
			global $wpdb;
			if ( ! Uich_L10n_Schema::current() ) {
				return array();
			}
			$limit  = max( 1, min( 30, (int) $limit ) );
			$table  = Uich_L10n_Schema::units_table();
			$rows   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT source, source_hash, value FROM {$table} u WHERE lang = %s AND state = 'human' AND source IS NOT NULL AND CHAR_LENGTH(source) BETWEEN 2 AND 300 AND " . self::trusted_sql( 'u.' ) . " AND ( u.object_type <> 'post' OR EXISTS ( SELECT 1 FROM {$wpdb->posts} p WHERE p.ID = u.object_id AND p.post_status = 'publish' AND p.post_password = '' ) ) ORDER BY updated_at DESC LIMIT 200", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					(string) $lang
				),
				ARRAY_A
			);
			$want   = self::words( (string) $text );
			$scored = array();
			$seen   = array();
			foreach ( (array) $rows as $i => $row ) {
				if ( Uich_L10n_Hash::of( (string) $row['source'] ) !== (string) $row['source_hash'] || isset( $seen[ $row['source_hash'] ] ) ) {
					continue; // The value translates an older source, or a duplicate.
				}
				$seen[ $row['source_hash'] ] = true;
				$score                       = count( array_intersect_key( self::words( (string) $row['source'] ), $want ) );
				$scored[]                    = array( $score, -$i, (string) $row['source'], (string) $row['value'] );
			}
			rsort( $scored );
			$out = array();
			foreach ( array_slice( $scored, 0, $limit ) as $item ) {
				$out[] = array(
					'source' => $item[2],
					'value'  => $item[3],
				);
			}
			return $out;
		}

		/**
		 * Start or stop logging which objects' values are read (live editor).
		 *
		 * @param bool $on Track.
		 * @return void
		 */
		public static function track( $on ) {
			self::$tracking = (bool) $on;
		}

		/**
		 * Objects read while tracking.
		 *
		 * @return array[] { type, id, lang }
		 */
		public static function tracked() {
			$out = array();
			foreach ( array_keys( self::$tracked ) as $key ) {
				$parts = explode( ':', $key, 3 );
				if ( 3 === count( $parts ) ) {
					$out[] = array(
						'type' => $parts[0],
						'id'   => (int) $parts[1],
						'lang' => $parts[2],
					);
				}
			}
			return $out;
		}

		/**
		 * Leave out the units of excluded posts: a page set to
		 * "Don't translate" or matched by an address rule is never translated, so its
		 * units never wait, count, cost or get queued. Their rows (and values) are
		 * kept: when the exclusion goes they count again. A scope with
		 * `excluded` => true keeps them (audit).
		 *
		 * @param array  $clause { string $where, array $params } from where().
		 * @param array  $scope  { type?, excluded? }.
		 * @param string $col    Column prefix ("{table}.") for statements with joins.
		 * @return array { string $where, array $params }
		 */
		public static function included( array $clause, array $scope = array(), $col = '' ) {
			list( $where, $params ) = $clause;
			if ( ! empty( $scope['excluded'] ) || ( ! empty( $scope['type'] ) && 'post' !== $scope['type'] ) || ! class_exists( 'Uich_L10n_Exclusions' ) ) {
				return array( $where, $params );
			}
			$ids = Uich_L10n_Exclusions::excluded_ids();
			if ( ! $ids ) {
				return array( $where, $params );
			}
			$where .= " AND NOT ( {$col}object_type = 'post' AND {$col}object_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') )';
			return array( $where, array_merge( $params, $ids ) );
		}

		/**
		 * WHERE clause of a scope.
		 *
		 * @param array    $args   { lang?, langs?, state?, type?, id?, engine?, unheld?, family?, live? }.
		 * @param string[] $states States ([] = from $args['state'], or all).
		 * @return array { string $where, array $params }
		 */
		private static function where( array $args, array $states = array() ) {
			$where  = '1=1';
			$params = array();
			if ( ! empty( $args['lang'] ) ) {
				$where   .= ' AND lang = %s';
				$params[] = (string) $args['lang'];
			} elseif ( isset( $args['langs'] ) && is_array( $args['langs'] ) ) {
				// Only these languages (the Translations list: languages that are set up).
				$langs    = $args['langs'] ? array_values( array_map( 'strval', $args['langs'] ) ) : array( '' );
				$where   .= ' AND lang IN (' . implode( ',', array_fill( 0, count( $langs ), '%s' ) ) . ')';
				$params   = array_merge( $params, $langs );
			}
			if ( ! empty( $args['type'] ) && in_array( $args['type'], self::TYPES, true ) ) {
				$where   .= ' AND object_type = %s';
				$params[] = (string) $args['type'];
				if ( isset( $args['id'] ) && '' !== (string) $args['id'] && null !== $args['id'] ) {
					$where   .= ' AND object_id = %d';
					$params[] = (int) $args['id'];
				}
			}
			if ( ! empty( $args['engine'] ) ) {
				$where   .= ' AND engine = %s';
				$params[] = (string) $args['engine'];
			}
			// Work a machine can do now: units held for an Editor are left out.
			if ( ! empty( $args['unheld'] ) && self::holds() ) {
				$where .= ' AND held = 0';
			}
			// List families: custom fields, labels, media.
			if ( ! empty( $args['family'] ) ) {
				global $wpdb;
				if ( 'fields' === $args['family'] ) {
					$where .= " AND ukey LIKE 'fld:%'";
				} elseif ( 'labels' === $args['family'] ) {
					$where .= " AND ukey LIKE 'lbl:%'";
				} elseif ( 'site' === $args['family'] ) {
					$where .= " AND object_type = 'option' AND ukey NOT LIKE 'lbl:%'";
				} elseif ( 'media' === $args['family'] ) {
					$where .= " AND object_type = 'post' AND object_id IN (SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment')";
				} else {
					$where .= ' AND 1=0';
				}
			}
			if ( ! $states && ! empty( $args['state'] ) ) {
				$map    = array(
					'needs-review' => array( 'review' ),
					'untranslated' => array( 'pending' ),
					'person'       => array( 'reviewed', 'human' ),
				);
				$states = isset( $map[ $args['state'] ] ) ? $map[ $args['state'] ] : ( in_array( $args['state'], self::STATES, true ) ? array( (string) $args['state'] ) : array( '__none__' ) );
			}
			if ( $states ) {
				$where .= ' AND state IN (' . implode( ',', array_fill( 0, count( $states ), '%s' ) ) . ')';
				$params = array_merge( $params, array_map( 'strval', $states ) );
			}
			// Only work a job can still do (a run's progress): units of posts deleted or in the
			// trash, of terms deleted, of post types switched off and of site text switched off
			// are never translated, as the Multilingual screen counts them.
			if ( ! empty( $args['live'] ) ) {
				global $wpdb;
				// The switched-off post types are read on every request (a cron or CLI caller
				// does not load the admin lane), so every count leaves out the same units.
				if ( ! class_exists( 'Uich_L10n_Admin_Service' ) && is_readable( dirname( __DIR__ ) . '/admin/class-uich-l10n-admin-service.php' ) ) {
					require_once dirname( __DIR__ ) . '/admin/class-uich-l10n-admin-service.php';
				}
				$off   = is_callable( array( 'Uich_L10n_Admin_Service', 'off_post_types' ) ) ? Uich_L10n_Admin_Service::off_post_types() : array();
				$types = $off ? ' AND post_type NOT IN (' . implode( ',', array_fill( 0, count( $off ), '%s' ) ) . ')' : '';
				$where .= " AND ( object_type IN ('option','string')"
					. " OR ( object_type = 'post' AND object_id IN ( SELECT ID FROM {$wpdb->posts} WHERE post_status NOT IN ('trash','auto-draft'){$types} ) )"
					. " OR ( object_type = 'term' AND object_id IN ( SELECT term_id FROM {$wpdb->terms} ) ) )";
				$params = array_merge( $params, $off );
				if ( ! Uich_L10n_Languages::site_text() ) {
					$where .= " AND object_type <> 'option'";
				}
			}
			return array( $where, $params );
		}

		/**
		 * A row as the list returns it.
		 *
		 * @param array $row DB row.
		 * @return array
		 */
		private static function row_out( array $row ) {
			$source = array_key_exists( 'source', $row ) ? $row['source'] : null;
			return array(
				'id'          => (int) $row['id'],
				'object_type' => (string) $row['object_type'],
				'object_id'   => (int) $row['object_id'],
				'lang'        => (string) $row['lang'],
				'ukey'        => (string) $row['ukey'],
				'state'       => (string) $row['state'],
				'source_hash' => (string) $row['source_hash'],
				'value'       => (string) $row['value'],
				'engine'      => (string) $row['engine'],
				'updated_by'  => (int) $row['updated_by'],
				'updated_at'  => $row['updated_at'] ? (string) $row['updated_at'] : null,
				'source'      => null === $source ? null : (string) $source,
				'outdated'    => null !== $source && 'pending' !== $row['state'] && 'f:slug' !== (string) $row['ukey'] && Uich_L10n_Hash::of( (string) $source ) !== (string) $row['source_hash'], // Slug: hashed from the title.
				'context'     => isset( $row['context'] ) ? self::context_out( (string) $row['object_type'], (string) $row['lang'], (string) $row['context'] ) : '',
			);
		}

		/**
		 * "Where seen" of a row: a safety-net string's path is shown only when it
		 * is a page of the row's own language (rows recorded before the fix
		 * carry other languages' paths, e.g. /de/pricing/ of a deleted language).
		 *
		 * @param string $type    Object type.
		 * @param string $lang    Row language.
		 * @param string $context Stored path.
		 * @return string
		 */
		private static function context_out( $type, $lang, $context ) {
			if ( 'string' !== $type || '' === $context || ! class_exists( 'Uich_L10n_Strings' ) ) {
				return $context;
			}
			return Uich_L10n_Strings::lang_of_path( $context ) === $lang ? $context : '';
		}

		/**
		 * Lowercase words of 3+ letters, as a set.
		 *
		 * @param string $text Text.
		 * @return array<string,bool>
		 */
		private static function words( $text ) {
			$text = function_exists( 'mb_strtolower' ) ? mb_strtolower( wp_strip_all_tags( (string) $text ), 'UTF-8' ) : strtolower( wp_strip_all_tags( (string) $text ) );
			preg_match_all( '/[\p{L}\p{N}]{3,}/u', $text, $m );
			return array_fill_keys( $m[0], true );
		}

		/**
		 * Drop the cached values of one object (one language or all enabled ones).
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code, '' for every language.
		 * @return void
		 */
		public static function flush( $type, $id, $lang = '' ) {
			$langs = '' === (string) $lang ? array_keys( Uich_L10n_Languages::all( false ) ) : array( (string) $lang );
			foreach ( $langs as $code ) {
				$ck = self::cache_key( $type, $id, $code );
				unset( self::$memo[ $ck ] );
				wp_cache_delete( $ck, self::GROUP );
			}
			unset( self::$keys[ $type . ':' . (int) $id ] );
			if ( 'term' === $type ) {
				self::$terms = array(); // The bundle's term rows are stale now.
				self::terms_changed();
			}

			/**
			 * Fires when an object's translations changed (page caches can purge).
			 *
			 * @param string $type Object type.
			 * @param int    $id   Object ID.
			 * @param string $lang Language code, '' for all.
			 */
			do_action( 'uichemy/l10n/units_changed', (string) $type, (int) $id, (string) $lang );
		}

		/**
		 * Drop every cached value (language removed, tests).
		 *
		 * @return void
		 */
		public static function flush_all() {
			self::$memo    = array();
			self::$keys    = array();
			self::$bundled = array();
			self::$terms   = array();
			if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
				wp_cache_flush_group( self::GROUP );
			}
			self::terms_changed();
		}

		/**
		 * Keep only entries whose key matches the grammar.
		 *
		 * @param array $map key => anything.
		 * @return array
		 */
		private static function valid_keys( array $map ) {
			$out = array();
			foreach ( $map as $key => $value ) {
				if ( Uich_L10n_Unit_Key::is_valid( (string) $key ) ) {
					$out[ (string) $key ] = $value;
				}
			}
			return $out;
		}

		/**
		 * Cache key.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code.
		 * @return string
		 */
		private static function cache_key( $type, $id, $lang ) {
			return 'u:' . $type . ':' . (int) $id . ':' . $lang;
		}
	}
}
