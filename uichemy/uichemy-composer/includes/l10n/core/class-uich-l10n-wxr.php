<?php
/**
 * UiChemy Multilingual: translations in a WordPress export file.
 *
 * Translations live in `{prefix}uich_l10n_units`, which Tools → Export does not
 * read, so an export and import lost them. This carries them as post meta:
 *
 * - Export (`export_wp`): a temporary `_uich_l10n_export` meta row per post that
 *   has shown units, written straight to the table (no add_post_meta(): no
 *   hooks, no cache) in queries of about 1 MB (one row at a time when one
 *   fails, e.g. over max_allowed_packet). Each value starts with this
 *   request's token ("{time}.{random}"): at shutdown only this request's rows
 *   are deleted (a parallel export keeps its own), and the next export also
 *   deletes rows older than an hour (a request that died). The exporter reads
 *   post meta with its own query, so the rows go into the file. Value (JSON):
 *   `{ t, v: 1, hash_version, units: [ { lang, ukey, state, value,
 *   source_hash, engine, updated_by, context, held? } ], live: { lang: 0|1 } }`.
 *   `held: 1` marks a text that waits for an Editor: held units go in the
 *   file (pending ones too, with no value) and come back held, so no machine
 *   translation on the target site writes what the person without AI permission
 *   changed.
 * - Import (WordPress Importer): `wp_import_post_meta` takes the key out of the
 *   new post's meta and keeps the payload as `_uich_l10n_import` meta of the
 *   NEW post ID (not in memory: a long import keeps nothing per post, and a
 *   request that dies leaves the payloads for the cron). `import_end` restores
 *   them for about RESTORE_TIME seconds, then hands the rest to the
 *   `uich_l10n_wxr_restore` cron, which goes on in batches until none is left.
 *   Each post: only languages configured here, keys that parse, known states,
 *   keys the post's current source still has, values through
 *   Uich_L10n_Pipeline::clean_value() (the translation sanitizer), state
 *   `stale` when the source changed on the way (kses, URL remapping: its hash
 *   differs), and only where the row is missing, pending or machine (a
 *   human or reviewed text here is never overwritten). Then the post's units
 *   are flushed and its live switches restored. No engine is called and no
 *   credit is used.
 *
 * WP-CLI `wp export` fires no `export_wp`: the rows are written on its first
 * `the_content_export` (export_cli()). Tools → Export says what the file
 * carries (export_note()).
 *
 * Site texts (object 0: title, tagline, labels) and category/tag translations have no post of their
 * own: they travel in the payload of the file's first post (`site` => units, `terms` => [ { taxonomy,
 * slug, units } ]) and are restored with it, a term found again by its taxonomy and slug.
 *
 * Out of scope: theme and plugin strings (the safety net finds them again); other exporters;
 * importers other than the WordPress Importer (no `wp_import_post_meta`).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Wxr' ) ) {

	/**
	 * WXR export and import of post translations.
	 */
	final class Uich_L10n_Wxr {

		/**
		 * Temporary post meta key carrying a post's translations in the file.
		 */
		const META = '_uich_l10n_export';

		/**
		 * Payload format version.
		 */
		const V = 1;

		/**
		 * Posts read per export query, and rows per restore query.
		 */
		const POSTS = 200;
		const ROWS  = 100;

		/**
		 * Bytes of payload per INSERT (well under the usual max_allowed_packet).
		 */
		const BYTES = 1048576;

		/**
		 * Age after which a leftover export row (of a request that died) goes.
		 */
		const STALE = HOUR_IN_SECONDS;

		/**
		 * Post meta key holding an imported payload until it is restored.
		 */
		const IMPORT = '_uich_l10n_import';

		/**
		 * Post meta key holding the importing user's ID beside the payload: the
		 * cron restores as user 0, so it keeps who imported.
		 */
		const IMPORT_BY = '_uich_l10n_import_by';

		/**
		 * Cron hook restoring the payloads `import_end` left.
		 */
		const CRON = 'uich_l10n_wxr_restore';

		/**
		 * Option set when an import stashed payloads while the module was off.
		 */
		const WAITING = 'uich_l10n_wxr_waiting';

		/**
		 * Seconds of restoring per request, and posts per cron read.
		 */
		const RESTORE_TIME  = 10;
		const RESTORE_BATCH = 200;

		/**
		 * This request's export token ("{time}.{random}"), '' before an export.
		 *
		 * @var string
		 */
		private static $token = '';

		/**
		 * Posts of the current import with a payload (new post ID => true).
		 *
		 * @var array<int,bool>
		 */
		private static $stash = array();

		/**
		 * Whether the shutdown cleanup is registered.
		 *
		 * @var bool
		 */
		private static $cleanup = false;

		/**
		 * Hooks (module running).
		 *
		 * @return void
		 */
		public static function init() {
			add_action( 'export_wp', array( __CLASS__, 'export' ), 5, 1 );
			if ( defined( 'WP_CLI' ) && WP_CLI ) {
				// `wp export` builds its own file without `export_wp`: write the rows before its first post.
				add_filter( 'the_content_export', array( __CLASS__, 'export_cli' ), 1, 1 );
			}
			add_action( 'export_filters', array( __CLASS__, 'export_note' ) );
			add_filter( 'wp_import_post_meta', array( __CLASS__, 'stash' ), 10, 3 );
			add_action( 'import_end', array( __CLASS__, 'restore' ), 10, 0 );
			add_action( self::CRON, array( __CLASS__, 'restore_left' ), 10, 0 );
			// Payloads stashed by an import while the module was off: restored now that it runs.
			$all = wp_load_alloptions(); // Stored autoloaded when set: no query when it is not.
			if ( ! empty( $all[ self::WAITING ] ) ) {
				delete_option( self::WAITING );
				if ( ! wp_next_scheduled( self::CRON ) ) {
					wp_schedule_single_event( time(), self::CRON );
				}
			}
		}

		/**
		 * `wp_import_post_meta` while the module is off: keep the file's
		 * translations as the new post's payload (stash()) and remember to
		 * restore them when the module next runs. Before, the payload was
		 * dropped and the translations lost for good.
		 *
		 * @param array $postmeta Meta entries ( key, value ).
		 * @param int   $post_id  New post ID.
		 * @param array $post     Imported post data.
		 * @return array
		 */
		public static function stash_while_off( $postmeta, $post_id = 0, $post = array() ) {
			$count = count( self::$stash );
			$out   = self::stash( $postmeta, $post_id, $post );
			if ( count( self::$stash ) > $count ) {
				update_option( self::WAITING, 1, true );
			}
			return $out;
		}

		/**
		 * `import_post_meta_key` while the module is off: the importer
		 * does not store the export key as ordinary post meta.
		 *
		 * @param string|false $key Meta key.
		 * @return string|false
		 */
		public static function drop_key( $key ) {
			return self::META === $key ? false : $key;
		}

		/**
		 * `export_wp`: write the temporary meta rows.
		 *
		 * @param array $args Export arguments (`content`: 'all' or a post type).
		 * @return int Posts written.
		 */
		public static function export( $args = array() ) {
			global $wpdb;
			self::cleanup();
			self::cleanup_stale();
			if ( ! Uich_L10n_Schema::ready() ) {
				return 0;
			}
			self::$token = time() . '.' . wp_generate_password( 12, false );
			if ( ! self::$cleanup ) {
				self::$cleanup = true;
				add_action( 'shutdown', array( __CLASS__, 'cleanup' ), 0, 0 );
			}
			$units  = Uich_L10n_Schema::units_table();
			$filter = self::filter( is_array( $args ) ? $args : array() );
			$holds  = Uich_L10n_Units::holds();
			$shown  = $holds ? '( u.state <> %s OR u.held <> 0 )' : 'u.state <> %s'; // Held pending units travel too.
			$ids    = array_map(
				'intval',
				(array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"SELECT DISTINCT u.object_id FROM {$units} u INNER JOIN {$wpdb->posts} p ON p.ID = u.object_id{$filter['join']} WHERE u.object_type = %s AND u.object_id > %d AND {$shown} AND {$filter['where']} ORDER BY u.object_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $filter is prepared in filter(); $shown is fixed SQL.
						'post',
						0,
						'pending'
					)
				)
			);
			$live    = get_option( self::live_option(), array() );
			$live    = is_array( $live ) ? $live : array();
			$written = 0;
			// Site texts and category/tag translations have no post of their own: they travel in the
			// payload of one post of the file (the first one), and come back on import with it.
			$extra   = self::site_and_terms( $shown, $holds );
			$carrier = 0;
			if ( $extra ) {
				$carrier = $ids ? (int) $ids[0] : (int) $wpdb->get_var( "SELECT p.ID FROM {$wpdb->posts} p{$filter['join']} WHERE {$filter['where']} ORDER BY p.ID LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $filter is prepared in filter().
				if ( $carrier > 0 && ! $ids ) {
					$ids = array( $carrier ); // No post has translations: the carrier's payload holds only these.
				}
			}
			foreach ( array_chunk( $ids, self::POSTS ) as $chunk ) {
				$in   = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
				$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						'SELECT object_id, lang, ukey, state, value, source_hash, engine, updated_by, context' . ( $holds ? ', held' : ', 0 AS held' ) . " FROM {$units} u WHERE object_type = %s AND object_id IN ({$in}) AND {$shown} ORDER BY object_id, lang, ukey", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
						array_merge( array( 'post' ), $chunk, array( 'pending' ) )
					),
					ARRAY_A
				);
				$by   = array();
				foreach ( $rows as $row ) {
					$unit = array(
						'lang'        => (string) $row['lang'],
						'ukey'        => (string) $row['ukey'],
						'state'       => (string) $row['state'],
						'value'       => 'pending' === (string) $row['state'] ? '' : (string) $row['value'],
						'source_hash' => (string) $row['source_hash'],
						'engine'      => (string) $row['engine'],
						'updated_by'  => (int) $row['updated_by'],
						'context'     => (string) $row['context'],
					);
					if ( ! empty( $row['held'] ) ) {
						$unit['held'] = 1;
					}
					$by[ (int) $row['object_id'] ][] = $unit;
				}
				if ( $carrier > 0 && in_array( $carrier, $chunk, true ) && ! isset( $by[ $carrier ] ) ) {
					$by = array( $carrier => array() ) + $by;
				}
				$batch = array();
				$bytes = 0;
				foreach ( $by as $id => $list ) {
					$payload = array(
						't'            => self::$token, // First: cleanup() finds this request's rows by it.
						'v'            => self::V,
						'hash_version' => Uich_L10n_Hash::VERSION,
						'units'        => $list,
						'live'         => isset( $live[ $id ] ) && is_array( $live[ $id ] ) ? (object) array_map( 'intval', $live[ $id ] ) : new stdClass(),
					);
					if ( (int) $id === $carrier ) {
						$payload += $extra; // `site` and `terms`.
					}
					$json = wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
					if ( ! is_string( $json ) ) {
						continue;
					}
					if ( $batch && $bytes + strlen( $json ) > self::BYTES ) {
						$written += self::insert( $batch );
						$batch    = array();
						$bytes    = 0;
					}
					$batch[ (int) $id ] = $json;
					$bytes             += strlen( $json );
				}
				$written += self::insert( $batch );
			}
			return $written;
		}

		/**
		 * The site texts (object 0: site title, tagline, labels) and the category/tag translations,
		 * for the carrier post's payload: `site` => units, `terms` => [ { taxonomy, slug, units } ].
		 * A term is found again on import by its taxonomy and slug (its ID changes).
		 *
		 * @param string $shown SQL condition on `u` for the units that travel.
		 * @param bool   $holds Whether the units table has the `held` column.
		 * @return array Empty when there is nothing.
		 */
		private static function site_and_terms( $shown, $holds ) {
			global $wpdb;
			$units = Uich_L10n_Schema::units_table();
			$rows  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					'SELECT object_type, object_id, lang, ukey, state, value, source_hash, engine, updated_by, context' . ( $holds ? ', held' : ', 0 AS held' ) . " FROM {$units} u WHERE ( ( u.object_type = %s AND u.object_id = 0 ) OR ( u.object_type = %s AND u.object_id > 0 ) ) AND {$shown} ORDER BY object_type, object_id, lang, ukey", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and fixed SQL only.
					'option',
					'term',
					'pending'
				),
				ARRAY_A
			);
			$site  = array();
			$terms = array();
			foreach ( $rows as $row ) {
				$unit = array(
					'lang'        => (string) $row['lang'],
					'ukey'        => (string) $row['ukey'],
					'state'       => (string) $row['state'],
					'value'       => 'pending' === (string) $row['state'] ? '' : (string) $row['value'],
					'source_hash' => (string) $row['source_hash'],
					'engine'      => (string) $row['engine'],
					'updated_by'  => (int) $row['updated_by'],
					'context'     => (string) $row['context'],
				);
				if ( ! empty( $row['held'] ) ) {
					$unit['held'] = 1;
				}
				if ( 'option' === $row['object_type'] ) {
					$site[] = $unit;
					continue;
				}
				$id = (int) $row['object_id'];
				if ( ! isset( $terms[ $id ] ) ) {
					$term = get_term( $id );
					if ( ! $term instanceof WP_Term ) {
						$terms[ $id ] = false;
						continue;
					}
					$terms[ $id ] = array(
						'taxonomy' => (string) $term->taxonomy,
						'slug'     => (string) $term->slug,
						'units'    => array(),
					);
				}
				if ( $terms[ $id ] ) {
					$terms[ $id ]['units'][] = $unit;
				}
			}
			$out   = array();
			$terms = array_values( array_filter( $terms ) );
			if ( $site ) {
				$out['site'] = $site;
			}
			if ( $terms ) {
				$out['terms'] = $terms;
			}
			return $out;
		}

		/**
		 * `the_content_export` under WP-CLI: `wp export` fires no `export_wp`, but runs this filter
		 * for each post before it reads the post's meta. The first call writes the rows for every
		 * exportable post (rows of posts left out of the file go at shutdown with the others).
		 *
		 * @param string $content Post content.
		 * @return string Unchanged.
		 */
		public static function export_cli( $content ) {
			if ( '' === self::$token && ! did_action( 'export_wp' ) ) {
				self::export( array( 'content' => 'all' ) );
			}
			return $content;
		}

		/**
		 * `export_filters` (Tools → Export): what the file carries of the translations.
		 *
		 * @return void
		 */
		public static function export_note() {
			echo '<p class="description">' . esc_html__( 'UiChemy Multilingual: the translations of posts, pages, menus, templates, categories, tags and site texts (title, tagline, labels) are included in the file and come back when it is imported with the WordPress Importer. Theme and plugin strings are not included; they are picked up again on the new site.', 'uichemy' ) . '</p>';
		}

		/**
		 * The posts the export file holds, as export_wp() picks them:
		 * the post type (or every exportable one), the status, the category,
		 * the author and the dates. Prepared SQL on the posts alias `p`.
		 *
		 * @param array $args Export arguments.
		 * @return array{join:string,where:string}
		 */
		private static function filter( array $args ) {
			global $wpdb;
			$content = isset( $args['content'] ) ? (string) $args['content'] : 'all';
			if ( 'all' !== $content && post_type_exists( $content ) ) {
				$type    = get_post_type_object( $content );
				$content = $type && ! $type->can_export ? 'post' : $content;
				$where   = $wpdb->prepare( 'p.post_type = %s', $content );
			} else {
				$types = array_values( get_post_types( array( 'can_export' => true ) ) );
				$where = $types ? $wpdb->prepare( 'p.post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')', $types ) : '1 = 0'; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %s per type.
			}
			if ( ! empty( $args['status'] ) && in_array( $content, array( 'post', 'page' ), true ) ) {
				$where .= $wpdb->prepare( ' AND p.post_status = %s', (string) $args['status'] );
			} else {
				$where .= " AND p.post_status <> 'auto-draft'";
			}
			$join = '';
			if ( ! empty( $args['category'] ) && 'post' === $content ) {
				$term = term_exists( $args['category'], 'category' );
				if ( is_array( $term ) && ! empty( $term['term_taxonomy_id'] ) ) {
					$join   = " INNER JOIN {$wpdb->term_relationships} tr ON ( p.ID = tr.object_id )";
					$where .= $wpdb->prepare( ' AND tr.term_taxonomy_id = %d', (int) $term['term_taxonomy_id'] );
				}
			}
			if ( in_array( $content, array( 'post', 'page', 'attachment' ), true ) ) {
				if ( ! empty( $args['author'] ) ) {
					$where .= $wpdb->prepare( ' AND p.post_author = %d', (int) $args['author'] );
				}
				if ( ! empty( $args['start_date'] ) ) {
					$where .= $wpdb->prepare( ' AND p.post_date >= %s', gmdate( 'Y-m-d', strtotime( (string) $args['start_date'] ) ) );
				}
				if ( ! empty( $args['end_date'] ) ) {
					$where .= $wpdb->prepare( ' AND p.post_date < %s', gmdate( 'Y-m-d', strtotime( '+1 month', strtotime( (string) $args['end_date'] ) ) ) );
				}
			}
			return array(
				'join'  => $join,
				'where' => $where,
			);
		}

		/**
		 * Insert export rows in one query; one by one when it fails (a packet
		 * over max_allowed_packet), so one large post does not lose the others.
		 *
		 * @param array<int,string> $batch Post ID => JSON.
		 * @return int Rows inserted.
		 */
		private static function insert( array $batch ) {
			global $wpdb;
			if ( ! $batch ) {
				return 0;
			}
			$values = array();
			$params = array();
			foreach ( $batch as $id => $json ) {
				$values[] = '(%d, %s, %s)';
				array_push( $params, (int) $id, self::META, $json );
			}
			$sql = 'INSERT INTO ' . $wpdb->postmeta . ' (post_id, meta_key, meta_value) VALUES ';
			if ( count( $batch ) > 1 ) {
				$done = $wpdb->query( $wpdb->prepare( $sql . implode( ', ', $values ), $params ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				if ( false !== $done ) {
					return (int) $done;
				}
			}
			$n = 0;
			foreach ( $batch as $id => $json ) {
				$n += (int) $wpdb->query( $wpdb->prepare( $sql . '(%d, %s, %s)', (int) $id, self::META, $json ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			}
			return $n;
		}

		/**
		 * Delete this request's export rows (shutdown; the next export of this request).
		 *
		 * @return int Rows deleted.
		 */
		public static function cleanup() {
			global $wpdb;
			if ( '' === self::$token ) {
				return 0;
			}
			return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s", self::META, $wpdb->esc_like( '{"t":"' . self::$token . '"' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		/**
		 * Delete export rows left by a request that died: older than STALE by
		 * their token's time, or without a token.
		 *
		 * @return int Rows deleted.
		 */
		public static function cleanup_stale() {
			global $wpdb;
			// '{"t":"' is 6 characters: the token's time starts at the 7th.
			return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s AND ( meta_value NOT LIKE %s OR CAST( SUBSTRING( meta_value, 7, 10 ) AS UNSIGNED ) < %d )", self::META, $wpdb->esc_like( '{"t":"' ) . '%', time() - self::STALE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		/**
		 * `wp_import_post_meta`: take the payload out of a new post's meta.
		 *
		 * @param array $postmeta Meta entries ( key, value ).
		 * @param int   $post_id  New post ID.
		 * @param array $post     Imported post data.
		 * @return array
		 */
		public static function stash( $postmeta, $post_id = 0, $post = array() ) {
			unset( $post );
			if ( ! is_array( $postmeta ) ) {
				return $postmeta;
			}
			foreach ( $postmeta as $i => $meta ) {
				if ( is_array( $meta ) && isset( $meta['key'] ) && self::META === $meta['key'] ) {
					if ( (int) $post_id > 0 && isset( $meta['value'] ) && is_string( $meta['value'] ) ) {
						update_post_meta( (int) $post_id, self::IMPORT, wp_slash( $meta['value'] ) );
						if ( get_current_user_id() > 0 ) {
							update_post_meta( (int) $post_id, self::IMPORT_BY, get_current_user_id() );
						}
						self::$stash[ (int) $post_id ] = true;
						if ( ! wp_next_scheduled( self::CRON ) ) {
							// A request that dies before import_end: the cron restores later.
							wp_schedule_single_event( time() + 10 * MINUTE_IN_SECONDS, self::CRON );
						}
					}
					unset( $postmeta[ $i ] );
				}
			}
			return array_values( $postmeta );
		}

		/**
		 * `import_end`: restore this import's payloads for about RESTORE_TIME
		 * seconds; the cron takes the rest.
		 *
		 * @return int Units written.
		 */
		public static function restore() {
			$ids         = array_keys( self::$stash );
			self::$stash = array();
			if ( ! $ids ) {
				return 0;
			}
			return self::restore_ids( $ids );
		}

		/**
		 * Cron: restore payloads left by an import (any import, any request).
		 *
		 * @return int Units written.
		 */
		public static function restore_left() {
			global $wpdb;
			if ( ! Uich_L10n_Schema::ready() || ! class_exists( 'Uich_L10n_Pipeline' ) ) {
				return 0; // Nothing restores now (restore_ids() would return 0): no new event either.
			}
			$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY post_id LIMIT %d", self::IMPORT, self::RESTORE_BATCH ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( ! $ids ) {
				return 0;
			}
			$written = self::restore_ids( $ids );
			if ( ! wp_next_scheduled( self::CRON ) && $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT 1", self::IMPORT ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				wp_schedule_single_event( time(), self::CRON );
			}
			return $written;
		}

		/**
		 * Restore the payloads of these posts until RESTORE_TIME runs out; the
		 * cron is scheduled for those left.
		 *
		 * @param int[] $ids New post IDs.
		 * @return int Units written.
		 */
		private static function restore_ids( array $ids ) {
			if ( ! Uich_L10n_Schema::ready() || ! class_exists( 'Uich_L10n_Pipeline' ) ) {
				return 0; // Payloads stay; the cron restores them when the module runs.
			}
			$langs   = array_map( 'strval', array_keys( Uich_L10n_Languages::secondary( false ) ) );
			$start   = microtime( true );
			$written = 0;
			$live    = array();
			foreach ( $ids as $id ) {
				$id = (int) $id;
				if ( microtime( true ) - $start > self::RESTORE_TIME ) {
					if ( ! wp_next_scheduled( self::CRON ) ) {
						wp_schedule_single_event( time(), self::CRON );
					}
					break;
				}
				$raw = get_post_meta( $id, self::IMPORT, true );
				$by  = (int) get_post_meta( $id, self::IMPORT_BY, true );
				delete_post_meta( $id, self::IMPORT );
				delete_post_meta( $id, self::IMPORT_BY );
				$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
				if ( ! is_array( $data ) || self::V !== (int) ( $data['v'] ?? 0 ) || ! get_post( $id ) ) {
					continue;
				}
				if ( Uich_L10n_Hash::VERSION === (int) ( $data['hash_version'] ?? 0 ) && isset( $data['units'] ) && is_array( $data['units'] ) ) {
					$written += self::restore_post( $id, $data['units'], $langs, $by );
				}
				if ( Uich_L10n_Hash::VERSION === (int) ( $data['hash_version'] ?? 0 ) ) {
					if ( isset( $data['site'] ) && is_array( $data['site'] ) ) {
						$written += self::restore_object( 'option', 0, $data['site'], $langs, $by );
					}
					foreach ( isset( $data['terms'] ) && is_array( $data['terms'] ) ? $data['terms'] : array() as $t ) {
						if ( ! is_array( $t ) || empty( $t['taxonomy'] ) || empty( $t['slug'] ) || ! isset( $t['units'] ) || ! is_array( $t['units'] ) ) {
							continue;
						}
						// The importer kept the term's slug (or merged it into one with that slug here).
						$term = get_term_by( 'slug', (string) $t['slug'], (string) $t['taxonomy'] );
						if ( $term instanceof WP_Term ) {
							$written += self::restore_object( 'term', (int) $term->term_id, $t['units'], $langs, $by );
						}
					}
				}
				if ( isset( $data['live'] ) && is_array( $data['live'] ) ) {
					foreach ( $data['live'] as $code => $on ) {
						if ( in_array( (string) $code, $langs, true ) && is_numeric( $on ) ) {
							$live[ $id ][ (string) $code ] = (int) $on ? 1 : 0;
						}
					}
				}
			}
			if ( $live ) {
				$all = get_option( self::live_option(), array() );
				$all = is_array( $all ) ? $all : array();
				foreach ( $live as $id => $codes ) {
					$all[ $id ] = array_merge( isset( $all[ $id ] ) && is_array( $all[ $id ] ) ? $all[ $id ] : array(), $codes );
				}
				update_option( self::live_option(), $all, true );
				if ( class_exists( 'Uich_L10n_Overlay_Posts' ) ) {
					Uich_L10n_Overlay_Posts::reset(); // Its memo of the option.
				}
				foreach ( array_keys( $live ) as $id ) {
					Uich_L10n_Units::flush( 'post', (int) $id );
				}
			}
			return $written;
		}

		/**
		 * Restore one post's units.
		 *
		 * @param int      $id    New post ID.
		 * @param array    $units Payload units.
		 * @param string[] $langs Languages configured here.
		 * @param int      $by    User who imported (0: unknown).
		 * @return int Rows inserted or changed.
		 */
		private static function restore_post( $id, array $units, array $langs, $by = 0 ) {
			return self::restore_object( 'post', $id, $units, $langs, $by );
		}

		/**
		 * Restore one object's units: a post, a term, or the site texts (`option`, ID 0).
		 *
		 * @param string   $type  Object type.
		 * @param int      $id    Object ID here.
		 * @param array    $units Payload units.
		 * @param string[] $langs Languages configured here.
		 * @param int      $by    User who imported (0: unknown).
		 * @return int Rows inserted or changed.
		 */
		private static function restore_object( $type, $id, array $units, array $langs, $by = 0 ) {
			global $wpdb;
			$type    = (string) $type;
			$id      = (int) $id;
			$table   = Uich_L10n_Schema::units_table();
			$sources = Uich_L10n_Pipeline::extract( $type, $id );
			$sources = is_array( $sources ) ? $sources : array();
			$have    = array();
			$rows    = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT lang, ukey, state FROM {$table} WHERE object_type = %s AND object_id = %d", $type, $id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				ARRAY_A
			);
			foreach ( $rows as $row ) {
				$have[ $row['lang'] . "\n" . $row['ukey'] ] = (string) $row['state'];
			}
			$user  = $by > 0 ? (int) $by : get_current_user_id();
			$now   = current_time( 'mysql', true );
			$put   = array();
			$holds = Uich_L10n_Units::holds();
			foreach ( $units as $unit ) {
				if ( ! is_array( $unit ) ) {
					continue;
				}
				$lang  = isset( $unit['lang'] ) ? (string) $unit['lang'] : '';
				$key   = isset( $unit['ukey'] ) ? (string) $unit['ukey'] : '';
				$state = isset( $unit['state'] ) ? (string) $unit['state'] : '';
				$held  = $holds && ! empty( $unit['held'] ) && in_array( $state, array( 'pending', 'stale' ), true );
				$at    = $lang . "\n" . $key;
				if ( ! in_array( $lang, $langs, true ) || null === Uich_L10n_Unit_Key::parse( $key )
					|| ( 'pending' === $state && ! $held ) || ! in_array( $state, Uich_L10n_Units::STATES, true )
					|| ( isset( $have[ $at ] ) && ! in_array( $have[ $at ], array( 'pending', 'machine' ), true ) )
					|| isset( $put[ $at ] ) ) {
					continue;
				}
				if ( ! isset( $sources[ $key ] ) ) {
					continue; // Not in this post's source (any more): nothing to translate.
				}
				$source = (string) $sources[ $key ];
				$value  = 'pending' === $state ? '' : Uich_L10n_Pipeline::clean_value( $key, isset( $unit['value'] ) && is_scalar( $unit['value'] ) ? (string) $unit['value'] : '', $source );
				if ( '' === $value && 'pending' !== $state ) {
					continue;
				}
				if ( 'post' === $type && 'f:slug' === $key && class_exists( 'Uich_L10n_Writer_Overlay' ) && null !== Uich_L10n_Writer_Overlay::slug_refusal( get_post( $id ), $lang, $value ) ) {
					// Taken by another post in that language, or reserved: the same rule as a
					// person's save. Not restored; the post gets its own slug from its title.
					continue;
				}
				$hash = substr( preg_replace( '/[^a-f0-9]/', '', strtolower( isset( $unit['source_hash'] ) && is_scalar( $unit['source_hash'] ) ? (string) $unit['source_hash'] : '' ) ), 0, 32 );
				// A slug's hash is of the title it was made from, not of the post_name
				// extracted here, so it never matches: a slug stays as it was.
				$same = 0 === strpos( $key, 'f:slug' ) || ( '' !== $hash && Uich_L10n_Hash::of( $source ) === $hash );
				// The import changed the source (kses, remapped URLs): the text is for another source.
				$state      = $same || 'pending' === $state ? $state : 'stale';
				$put[ $at ] = array(
					'held'   => $held ? Uich_L10n_Schema::HELD_UNKNOWN : 0, // The person is not known here: any holder waits for an Editor.
					'lang'   => $lang,
					'ukey'   => $key,
					'state'  => $state,
					'hash'   => $hash,
					'value'  => $value,
					'engine' => substr( sanitize_key( isset( $unit['engine'] ) && is_scalar( $unit['engine'] ) ? (string) $unit['engine'] : '' ), 0, 20 ),
					'by'     => ! empty( $unit['updated_by'] ) ? $user : 0,
					'ctx'    => substr( sanitize_text_field( isset( $unit['context'] ) && is_scalar( $unit['context'] ) ? (string) $unit['context'] : '' ), 0, 191 ),
					// The source text only when it is the one translated.
					'source' => $same ? $source : null,
				);
			}
			if ( ! $put ) {
				return 0;
			}
			$changed = self::write_rows( $id, $put, $holds, $now, $type );
			Uich_L10n_Units::flush( $type, $id );
			return $changed;
		}

		/**
		 * Writes of restore_post(): the rows in chunks of ROWS, each one only over a row that is
		 * missing, pending or machine-translated (`held` only ever rises).
		 *
		 * @param int    $id    Post ID.
		 * @param array  $put   Rows to write (lang, ukey, state, hash, value, engine, by, ctx, source, held).
		 * @param bool   $holds Whether the units table has the `held` column.
		 * @param string $now  GMT datetime.
		 * @param string $type Object type.
		 * @return int Rows inserted or changed.
		 */
		private static function write_rows( $id, array $put, $holds, $now, $type = 'post' ) {
			global $wpdb;
			$table   = Uich_L10n_Schema::units_table();
			$sourced = Uich_L10n_Schema::current();
			$cond    = "state IN ('pending','machine')";
			$changed = 0;
			foreach ( array_chunk( array_values( $put ), self::ROWS ) as $chunk ) {
				$values = array();
				$args   = array();
				foreach ( $chunk as $row ) {
					$src      = $sourced && null !== $row['source'];
					$values[] = '(%s, %d, %s, %s, %s, %s, %s, %s, %d, %s, %s' . ( $sourced ? ( $src ? ', %s' : ', NULL' ) . ( $holds ? ', %d)' : ')' ) : ')' );
					array_push( $args, (string) $type, $id, $row['lang'], $row['ukey'], $row['state'], $row['hash'], $row['value'], $row['engine'], (int) $row['by'], $now, $row['ctx'] );
					if ( $src ) {
						$args[] = $row['source'];
					}
					if ( $sourced && $holds ) {
						$args[] = (int) $row['held'];
					}
				}
				// `state` is assigned last so every IF() before it sees the row's old state.
				$sql      = "INSERT INTO {$table} (object_type, object_id, lang, ukey, state, source_hash, value, engine, updated_by, updated_at, context" . ( $sourced ? ', source' . ( $holds ? ', held' : '' ) : '' ) . ') VALUES ' . implode( ', ', $values ) . "
					ON DUPLICATE KEY UPDATE
						value = IF({$cond}, VALUES(value), value),
						source_hash = IF({$cond}, VALUES(source_hash), source_hash),
						engine = IF({$cond}, VALUES(engine), engine),
						updated_by = IF({$cond}, VALUES(updated_by), updated_by),
						updated_at = IF({$cond}, VALUES(updated_at), updated_at),
						context = IF({$cond}, VALUES(context), context)," . ( $sourced ? "
						source = IF({$cond}, VALUES(source), source)," . ( $holds ? "
						held = IF({$cond}, GREATEST(held, VALUES(held)), held)," : '' ) : '' ) . "
						state = IF({$cond}, VALUES(state), state)";
				$changed += (int) $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			}
			return $changed;
		}

		/**
		 * The live switches option (Uich_L10n_Overlay_Posts::OPTION_LIVE).
		 *
		 * @return string
		 */
		private static function live_option() {
			return class_exists( 'Uich_L10n_Overlay_Posts' ) ? Uich_L10n_Overlay_Posts::OPTION_LIVE : 'uich_l10n_ovl_live';
		}

		/**
		 * Test seam: payloads waiting for `import_end`.
		 *
		 * @return int[] New post IDs.
		 */
		public static function stashed() {
			return array_keys( self::$stash );
		}
	}
}
