<?php
/**
 * UiChemy Multilingual: table install and upgrade.
 *
 * One table (units), created with dbDelta() and versioned through `schema` in the
 * settings option (no second option read on a front-end request). Installed
 * from wp-admin, WP-CLI or cron when the flag is on; until then the module
 * stays inactive (Uich_L10n_Core::reason() = 'schema').
 *
 * Versions:
 *   1  links + units.
 *   2  units gain `source` (the source text the unit translates; strings,
 *      the Translations list, translation memory and estimates read it)
 *      and `context` (where a safety-net string was first seen), and the
 *      index `lang_hash (lang, source_hash)` (translation memory). The brand
 *      note moves into the translation style (Uich_L10n_Style::migrate()).
 *   3  the same as 2 on a site that came from the merge branch, whose 2 was
 *      the lang_hash index alone (`source` and `context` are added then).
 *   4  one page for every language: the links table of the old
 *      per-language posts is dropped.
 *   5  the translated slug map `slugs` (Uich_L10n_Slug_Map): an
 *      indexed copy of each post's shown `f:slug` unit per language, so a
 *      translated product URL is found without a LIKE over the units' values.
 *      Filled from the stored units by a batched backfill after the upgrade.
 *   6  the old links table kept, empty (reset_old_links()).
 *   7  units gain `held`: the ID of the person without AI permission whose change
 *      a unit now waits on (0 = not held). No machine translation path writes a
 *      held unit. Holds stored in the old option `uich_l10n_ai_held`
 *      move onto the units (migrate_option_holds()).
 *   A site that ran the unreleased follow-up build stores 5 with `held` and without
 *   the slug map table: the table is created and the map filled again on the way to 7.
 *
 * ready() means "the units table exists" (version 1 or later): a site that updated
 * the plugin keeps routing its languages on the front end before the upgrade
 * ran (it runs on the next wp-admin, REST, WP-CLI or cron request). Code that
 * reads or writes a version-2 column asks current() first.
 *
 * Concurrency: two requests that both find the version behind (an
 * admin page and a cron run, say) used to ALTER the table twice ("Duplicate
 * column", "Duplicate key name"). install() now takes a lock first (an option
 * added with add_option(), which only one request can create; a lock older
 * than LOCK_TTL seconds is taken over), and skips dbDelta() when the tables
 * already have every version-2 column and index (another request finished
 * the upgrade): it only records the version. A request that finds the lock
 * taken does nothing and answers false (the module keeps running on ready()).
 *
 * Index sizes: the unique key on units is 10 + 8 + 12 + 160 characters, 736
 * bytes in utf8mb4, under the 767-byte limit of older InnoDB row formats;
 * `lang_hash` is 12 + 32 characters.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Schema' ) ) {

	/**
	 * Tables.
	 */
	class Uich_L10n_Schema {

		/**
		 * Current table version (2: units index lang_hash, for the translation
		 * memory; 3: units columns `source` and `context`; 4: the old
		 * links table dropped; 5: the slug map table; 6: the old links table
		 * kept, empty, so a rollback to 5.5.0 or earlier still finds it; 7: units
		 * column `held`; 8: Composer texts named by their words, `t:{hash}`; 9: Elementor widget and block texts too). A site on the merge branch's 2 has the index but not
		 * the columns, hence 3.
		 */
		const VERSION = 9;

		/**
		 * First version with the slug map table (has_slugs()).
		 */
		const SLUGS = 5;

		/**
		 * First version whose units carry the AI hold (Uich_L10n_Units::holds()).
		 */
		const HELD = 7;

		/**
		 * Composer texts named by their words (`t:{hash}`).
		 */
		const TEXT_KEYS = 9;

		/**
		 * First version with the tables (ready()).
		 */
		const BASE = 1;

		/**
		 * Upgrade lock option (not autoloaded) and its lifetime in seconds.
		 */
		const LOCK     = 'uich_l10n_schema_lock';
		const LOCK_TTL = 300;

		/**
		 * Name of the old per-language posts' links table (version 1 to 3). Kept,
		 * empty, from version 6 (reset_old_links()); uninstall drops it.
		 *
		 * @return string
		 */
		public static function old_links_table() {
			global $wpdb;
			return $wpdb->prefix . 'uich_l10n_links';
		}

		/**
		 * Units table name.
		 *
		 * @return string
		 */
		public static function units_table() {
			global $wpdb;
			return $wpdb->prefix . 'uich_l10n_units';
		}

		/**
		 * Slug map table name (version 5).
		 *
		 * @return string
		 */
		public static function slugs_table() {
			global $wpdb;
			return $wpdb->prefix . 'uich_l10n_slugs';
		}

		/**
		 * Whether the slug map table exists (version 5 or later).
		 *
		 * @return bool
		 */
		public static function has_slugs() {
			$schema = (int) Uich_L10n_Languages::get( 'schema' );
			if ( $schema > self::SLUGS ) {
				return true; // 6 and later are only recorded once the table exists.
			}
			if ( $schema < self::SLUGS ) {
				return false;
			}
			// 5 has two shapes: this build's line (with the table) and the unreleased
			// follow-up build's (units `held`, no table). Ask the database, once
			// per request, until the upgrade records the current version.
			if ( null === self::$slugs_at_5 ) {
				self::$slugs_at_5 = self::table_exists( self::slugs_table() );
			}
			return self::$slugs_at_5;
		}

		/**
		 * The has_slugs() memo for a site stored at version 5 (null: not asked yet).
		 *
		 * @var bool|null
		 */
		private static $slugs_at_5 = null;

		/**
		 * Whether a table exists.
		 *
		 * @param string $table Table name.
		 * @return bool
		 */
		private static function table_exists( $table ) {
			global $wpdb;
			return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		/**
		 * Whether the units table exists (any version): the module can run.
		 *
		 * @return bool
		 */
		public static function ready() {
			return (int) Uich_L10n_Languages::get( 'schema' ) >= self::BASE;
		}

		/**
		 * Whether the table is at the current version (version-2 columns exist).
		 *
		 * @return bool
		 */
		public static function current() {
			return (int) Uich_L10n_Languages::get( 'schema' ) >= self::VERSION;
		}

		/**
		 * Install or upgrade when the stored version is behind.
		 *
		 * @return bool Whether the tables are current afterwards.
		 */
		public static function maybe_upgrade() {
			if ( self::current() ) {
				return true;
			}
			return self::install();
		}

		/**
		 * Options the front end reads on every page, created autoloaded and empty
		 * when missing (and switched to autoloaded when stored otherwise), so a
		 * page finds them in the autoloaded options (a missing option costs a
		 * query per page): the per-language live switches
		 * (Uich_L10n_Overlay_Posts::OPTION_LIVE) and the per-field settings
		 * (Uich_L10n_Fields::OPTION). Back end, cron and WP-CLI only.
		 *
		 * @return void
		 */
		public static function ensure_options() {
			$auto = wp_load_alloptions();
			foreach ( array( 'uich_l10n_ovl_live', 'uich_l10n_fields' ) as $name ) {
				if ( isset( $auto[ $name ] ) ) {
					continue;
				}
				if ( false === get_option( $name, false ) ) {
					add_option( $name, array(), '', true );
				} elseif ( function_exists( 'wp_set_option_autoload' ) ) {
					wp_set_option_autoload( $name, true );
				}
			}
			// Per-language block styles caches (Uich_L10n_Locale) stored before they had an expiry
			// were autoloaded on every request: no longer (the next write stores them with one).
			if ( function_exists( 'wp_set_options_autoload' ) ) {
				$sfb = array();
				foreach ( array_keys( $auto ) as $name ) {
					if ( 0 === strpos( (string) $name, '_transient_uich_l10n_sfb_' ) ) {
						$sfb[] = (string) $name;
					}
				}
				if ( $sfb ) {
					wp_set_options_autoload( $sfb, false );
				}
			}
		}

		/**
		 * The DDL, in dbDelta's format.
		 *
		 * @return string[]
		 */
		public static function ddl() {
			global $wpdb;
			$collate = $wpdb->get_charset_collate();
			$units   = self::units_table();
			$slugs   = self::slugs_table();

			return array(
				"CREATE TABLE {$units} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  object_type varchar(10) NOT NULL,
  object_id bigint(20) unsigned NOT NULL,
  lang varchar(12) NOT NULL,
  ukey varchar(160) NOT NULL,
  state varchar(8) NOT NULL DEFAULT 'pending',
  source_hash char(32) NOT NULL DEFAULT '',
  value longtext NOT NULL,
  engine varchar(20) NOT NULL DEFAULT '',
  updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
  updated_at datetime NULL DEFAULT NULL,
  source longtext NULL,
  context varchar(191) NOT NULL DEFAULT '',
  held bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY unit (object_type,object_id,lang,ukey),
  KEY lang_state (lang,state),
  KEY lang_hash (lang,source_hash)
) {$collate};",
				"CREATE TABLE {$slugs} (
  object_type varchar(10) NOT NULL,
  object_id bigint(20) unsigned NOT NULL,
  lang varchar(12) NOT NULL,
  slug varchar(200) NOT NULL DEFAULT '',
  PRIMARY KEY  (object_type,object_id,lang),
  KEY lang_slug (lang,slug(150))
) {$collate};",
			);
		}

		/**
		 * Create or upgrade the table, under the upgrade lock.
		 *
		 * @return bool Whether the table exists at the current version afterwards.
		 */
		public static function install() {
			if ( ! self::lock() ) {
				return false; // Another request is upgrading right now.
			}
			try {
				return self::install_locked();
			} finally {
				delete_option( self::LOCK );
			}
		}

		/**
		 * Body of `install()`.
		 *
		 * @return bool
		 */
		private static function install_locked() {
			global $wpdb;
			$from = (int) self::stored_version();
			// A table of the same name but another shape (an early prototype of this
			// module) would survive dbDelta, which cannot change its keys (and would
			// alter its columns): every write would then go wrong. Keep it under
			// another name, untouched, and create ours.
			$suffix = '_legacy_' . gmdate( 'YmdHis' );
			foreach ( self::foreign_tables() as $table ) {
				$wpdb->query( "RENAME TABLE `{$table}` TO `{$table}{$suffix}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Our own table names.
			}
			if ( $from >= self::VERSION && self::complete() ) {
				// Upgraded by another request since this one read the settings: read them again.
				wp_cache_delete( 'alloptions', 'options' );
				wp_cache_delete( Uich_L10n_Core::OPTION, 'options' );
				Uich_L10n_Languages::flush();
				return true;
			}
			$had_slugs = self::table_exists( self::slugs_table() );
			if ( ! self::complete() ) {
				if ( ! function_exists( 'dbDelta' ) ) {
					require_once ABSPATH . 'wp-admin/includes/upgrade.php';
				}
				dbDelta( self::ddl() );
			}

			$table = self::units_table();
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				return false;
			}
			if ( self::foreign_tables() ) {
				return false;
			}
			$slugs = self::slugs_table();
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $slugs ) ) ) !== $slugs ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				return false; // dbDelta could not create it: stay on the old version.
			}
			foreach ( array( 'source', 'context', 'held' ) as $column ) {
				if ( ! self::has_column( self::units_table(), $column ) ) {
					return false; // dbDelta could not add it: stay on the old version (ready(), not current()).
				}
			}

			if ( ! self::reset_old_links() ) {
				return false; // Could not create it: stay on the old version, so a later request tries again.
			}
			self::ensure_options();
			wp_unschedule_hook( 'uich_l10n_moved_build' ); // The build before one page for every language scheduled it.
			if ( class_exists( 'Uich_L10n_Slug_Map' ) && self::slug_map_needs_fill( $from, $had_slugs ) ) {
				// Fill the map from the stored units (Uich_L10n_Slug_Map::maybe_backfill()), before the
				// version that lets readers trust it is recorded.
				update_option( Uich_L10n_Slug_Map::DONE, '0', true );
				if ( defined( 'Uich_L10n_Slug_Map::DONE_TERMS' ) ) {
					update_option( Uich_L10n_Slug_Map::DONE_TERMS, '0', true ); // The term rows too: never "filled" over an empty table.
				}
			}
			if ( $from < self::HELD ) {
				self::migrate_option_holds();
			}
			Uich_L10n_Languages::set_schema( self::VERSION );
			self::$slugs_at_5 = null;
			if ( $from < 3 && class_exists( 'Uich_L10n_Style' ) ) {
				Uich_L10n_Style::migrate();
			}
			return true;
		}

		/**
		 * Whether the slug map must be filled (again) from the stored units: a site
		 * before the map, a table created by this upgrade (the follow-up build's 5
		 * had none), or an empty map marked filled while slug units exist (a
		 * fill that ran while the table was missing).
		 *
		 * @param int  $from      Version stored before the upgrade.
		 * @param bool $had_slugs Whether the table existed before dbDelta().
		 * @return bool
		 */
		private static function slug_map_needs_fill( $from, $had_slugs ) {
			global $wpdb;
			if ( $from < self::SLUGS || ! $had_slugs ) {
				return true;
			}
			if ( 'done' !== (string) get_option( Uich_L10n_Slug_Map::DONE, '' ) ) {
				return false; // A fill is under way already.
			}
			$slugs = self::slugs_table();
			$units = self::units_table();
			if ( $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', $slugs ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				return false;
			}
			return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE object_type = %s AND ukey = %s LIMIT 1', $units, 'post', 'f:slug' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		/**
		 * Holder written for a hold moved from the old option when the person is not
		 * known (site texts and terms): any non-zero `held` waits for an Editor.
		 */
		const HELD_UNKNOWN = 2147483647;

		/**
		 * Version 7: the holds the builds before it kept in the option
		 * `uich_l10n_ai_held` ({ "type:id": { lang: time } }, one hold per object)
		 * move onto that object's waiting units (pending or stale) in those
		 * languages, then the option goes. The person is the post's last editor
		 * when known.
		 *
		 * @return int Rows held.
		 */
		private static function migrate_option_holds() {
			global $wpdb;
			$all = get_option( 'uich_l10n_ai_held', array() );
			$n   = 0;
			if ( is_array( $all ) ) {
				$table = self::units_table();
				foreach ( $all as $object => $langs ) {
					if ( ! is_array( $langs ) || ! $langs || ! preg_match( '/^([a-z]{1,10}):(\d+)$/', (string) $object, $m ) ) {
						continue;
					}
					$holder = self::HELD_UNKNOWN;
					if ( 'post' === $m[1] ) {
						$by     = (int) get_post_meta( (int) $m[2], '_edit_last', true );
						$post   = $by > 0 ? null : get_post( (int) $m[2] );
						$by     = $by > 0 ? $by : ( $post ? (int) $post->post_author : 0 );
						$holder = $by > 0 ? $by : self::HELD_UNKNOWN;
					}
					$codes = array_values( array_map( 'strval', array_keys( $langs ) ) );
					$in    = implode( ',', array_fill( 0, count( $codes ), '%s' ) );
					$n    += (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						$wpdb->prepare(
							"UPDATE {$table} SET held = %d WHERE object_type = %s AND object_id = %d AND lang IN ({$in}) AND state IN ('pending','stale') AND held = 0", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from units_table(); $in is placeholders.
							array_merge( array( $holder, $m[1], (int) $m[2] ), $codes )
						)
					);
				}
			}
			delete_option( 'uich_l10n_ai_held' );
			return $n;
		}

		/**
		 * Version 6: keep the old links table, empty. A build of 5.5.0 or earlier
		 * reads it on every front-end query (the default language is "not in
		 * the links table") and does not create it again (the stored schema is
		 * past its own), so without it a rollback answers 404 everywhere. Empty,
		 * it lists no per-language post: every page is the original. Uninstall drops it (drop()).
		 *
		 * @return bool Whether the table exists afterwards (empty, or still
		 *              listing copies to convert).
		 */
		public static function reset_old_links() {
			global $wpdb;
			$old_table = self::old_links_table();
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $old_table ) ) ) !== $old_table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				// The shape of 5.5.0 and earlier, so that build reads and writes it as its own.
				// The table name goes in as an identifier (%i); the charset clause is WordPress's own.
				$collate = $wpdb->get_charset_collate();
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.SchemaChange -- Recreates the module's own legacy table.
				$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"CREATE TABLE IF NOT EXISTS %i (
  post_id bigint(20) unsigned NOT NULL,
  source_id bigint(20) unsigned NOT NULL,
  lang varchar(12) NOT NULL,
  synced_hash char(32) NOT NULL DEFAULT '',
  synced_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (post_id),
  UNIQUE KEY source_lang (source_id,lang),
  KEY lang (lang)
) {$collate}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $collate is $wpdb->get_charset_collate(), no input.
						$old_table
					)
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.SchemaChange
				return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $old_table ) ) ) === $old_table; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			if ( $wpdb->get_var( $wpdb->prepare( 'SELECT post_id FROM %i WHERE post_id <> source_id LIMIT 1', $old_table ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				return true; // Copies not converted yet: kept as it is.
			}
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $old_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return true;
		}

		/**
		 * Our table if it exists but its keys are not ours (same name, other
		 * shape): the units table must have the four-column unique key `unit`.
		 *
		 * @return string[] Table names.
		 */
		public static function foreign_tables() {
			global $wpdb;
			$want = array(
				self::units_table() => array( 'unit', array( 'object_type', 'object_id', 'lang', 'ukey' ) ),
			);
			$out  = array();
			foreach ( $want as $table => $spec ) {
				if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					continue;
				}
				$rows = $wpdb->get_results( $wpdb->prepare( "SHOW INDEX FROM `{$table}` WHERE Key_name = %s", $spec[0] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				usort(
					$rows,
					function ( $a, $b ) {
						return (int) $a['Seq_in_index'] - (int) $b['Seq_in_index'];
					}
				);
				if ( array_map( 'strtolower', wp_list_pluck( (array) $rows, 'Column_name' ) ) !== $spec[1] ) {
					$out[] = $table;
				}
			}
			return $out;
		}

		/**
		 * Take the upgrade lock: add_option() succeeds for one request only; a
		 * lock older than LOCK_TTL is taken over.
		 *
		 * @return bool
		 */
		private static function lock() {
			global $wpdb;
			if ( add_option( self::LOCK, time(), '', false ) ) {
				return true;
			}
			// Read past the options cache: the holder may have released it a moment ago.
			$since = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( null === $since ) {
				wp_cache_delete( self::LOCK, 'options' );
				wp_cache_delete( 'notoptions', 'options' );
				return add_option( self::LOCK, time(), '', false );
			}
			if ( time() - (int) $since < self::LOCK_TTL ) {
				return false;
			}
			// Stale: take it over only if nobody else did (compare-and-set on the old value).
			return (bool) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) time(), self::LOCK, (string) $since ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		/**
		 * The schema version stored right now (the settings row read past the
		 * request's settings memo and the options cache).
		 *
		 * @return int
		 */
		private static function stored_version() {
			global $wpdb;
			$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Uich_L10n_Core::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$raw = null === $raw ? array() : maybe_unserialize( $raw );
			return is_array( $raw ) && isset( $raw['schema'] ) ? (int) $raw['schema'] : 0;
		}

		/**
		 * Whether the units and slug map tables exist with every current column and index (no DDL needed).
		 *
		 * @return bool
		 */
		private static function complete() {
			global $wpdb;
			$units = self::units_table();
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $units ) ) ) !== $units ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				return false;
			}
			if ( ! self::has_column( $units, 'source' ) || ! self::has_column( $units, 'context' ) || ! self::has_column( $units, 'held' ) ) {
				return false;
			}
			if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW INDEX FROM `{$units}` WHERE Key_name = %s", 'lang_hash' ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Name built from $wpdb->prefix.
				return false;
			}
			$slugs = self::slugs_table();
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $slugs ) ) ) !== $slugs ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				return false;
			}
			return (bool) $wpdb->get_var( $wpdb->prepare( "SHOW INDEX FROM `{$slugs}` WHERE Key_name = %s", 'lang_slug' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Name built from $wpdb->prefix.
		}

		/**
		 * Whether a table has a column.
		 *
		 * @param string $table  Table.
		 * @param string $column Column.
		 * @return bool
		 */
		private static function has_column( $table, $column ) {
			global $wpdb;
			return (bool) $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $column ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Name built from $wpdb->prefix.
		}

		/**
		 * Drop the tables, and the old links table if one is left (uninstall and tests only).
		 *
		 * @return void
		 */
		public static function drop() {
			global $wpdb;
			foreach ( array( self::old_links_table(), self::units_table(), self::slugs_table() ) as $table ) {
				$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Name built from $wpdb->prefix.
			}
		}
	}
}
