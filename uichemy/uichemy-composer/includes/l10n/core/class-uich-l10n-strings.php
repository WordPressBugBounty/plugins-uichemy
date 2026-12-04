<?php
/**
 * UiChemy Multilingual: safety-net strings repository.
 *
 * A "string" is visible text the safety net found on a secondary-language
 * page that no other part of the module translates (theme or plugin text,
 * block template parts, widgets). Each one is a unit row:
 *     object_type 'string', object_id 0, ukey "str:{hash of the source text}",
 *     `source` = the text (plain, whitespace collapsed), `context` = the first
 *     site path it was seen on (<= 191 characters, no query string).
 * A string is recorded for the language of the page it was seen on only:
 * text seen on /fr/ is queued for French, never for Arabic; each
 * language's row keeps a path of that language. The row is created `pending`;
 * the pipeline translates it in the background (never during the visitor's
 * request) and the safety net applies the visible value on later views.
 *
 * Limits: at most MAX_NEW new strings per request and MAX_TOTAL strings per
 * language; texts of MIN_LEN..MAX_LEN characters. A full list stops recording
 * (status says so) until a person deletes strings or raises nothing: the cap
 * is fixed, so a crawler cannot fill the table.
 *
 * Schema 2 only (needs `source` and `context`).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Strings' ) ) {

	/**
	 * Strings repository.
	 */
	class Uich_L10n_Strings {

		/**
		 * Object type of strings.
		 */
		const TYPE = 'string';

		/**
		 * New strings recorded per request, at most.
		 */
		const MAX_NEW = 50;

		/**
		 * Strings per language, at most.
		 */
		const MAX_TOTAL = 5000;

		/**
		 * Engine-column mark of a waiting string the engine refused: "refused:N",
		 * N tries so far (the column is free until a value is stored, which
		 * overwrites it). At REFUSED_MAX the string is no longer sent.
		 */
		const REFUSED     = 'refused:';
		const REFUSED_MAX = 3;

		/**
		 * Shortest and longest text recorded (characters).
		 */
		const MIN_LEN = 2;
		const MAX_LEN = 500;

		/**
		 * The canonical form of a text node: entities decoded, whitespace collapsed, trimmed.
		 *
		 * @param string $text Text as found in HTML.
		 * @return string
		 */
		public static function canonical( $text ) {
			$text = html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		}

		/**
		 * Whether a canonical text is worth translating: length in range, has a
		 * letter, is not only a number, a price, a date, a URL or an e-mail.
		 *
		 * @param string $text Canonical text.
		 * @return bool
		 */
		public static function translatable( $text ) {
			$len = function_exists( 'mb_strlen' ) ? mb_strlen( (string) $text, 'UTF-8' ) : strlen( (string) $text );
			if ( $len < self::MIN_LEN || $len > self::MAX_LEN ) {
				return false;
			}
			if ( ! preg_match( '/\p{L}/u', (string) $text ) ) {
				return false; // Numbers, prices, punctuation, symbols.
			}
			if ( preg_match( '#^(?:https?://|www\.)\S+$#i', (string) $text ) || is_email( (string) $text ) ) {
				return false;
			}
			if ( false !== strpos( (string) $text, '{{' ) || false !== strpos( (string) $text, '{%' ) ) {
				return false; // Twig that was not rendered: never a string.
			}
			return true;
		}

		/**
		 * Look up texts in one language (one query): what exists, and the
		 * visible translation when there is one.
		 *
		 * @param string   $lang  Language code.
		 * @param string[] $texts Canonical texts.
		 * @return array<string,array> text => { key, state, value: string|null }; texts without a row are absent.
		 */
		/**
		 * Rows the bundle read for bundle_keys(): lang => key => { key, state, value } or false (no row).
		 *
		 * @var array<string,array<string,array|false>>
		 */
		private static $known = array();

		/**
		 * Texts almost every secondary-language page looks up (the SEO module's breadcrumb "Home"):
		 * the request's first units read (Uich_L10n_Units::prefetch_bundle()) answers them, so
		 * lookup() costs no query of its own for them.
		 *
		 * @return string[] Unit keys.
		 */
		public static function bundle_keys() {
			$keys = array();
			foreach ( array_unique( array( 'Home', __( 'Home', 'uichemy' ) ) ) as $text ) {
				$key = Uich_L10n_Unit_Key::string_key( self::canonical( (string) $text ) );
				if ( '' !== $key ) {
					$keys[] = $key;
				}
			}
			return array_values( array_unique( $keys ) );
		}

		/**
		 * The bundle's answer for bundle_keys() in a language (every key, found or not).
		 *
		 * @param string  $lang Language code.
		 * @param array[] $rows Rows { ukey, state, value }.
		 * @param array   $keys The keys asked.
		 * @return void
		 */
		public static function remember( $lang, array $rows, array $keys ) {
			$lang = (string) $lang;
			foreach ( $keys as $key ) {
				self::$known[ $lang ][ (string) $key ] = false;
			}
			foreach ( $rows as $row ) {
				$visible = in_array( (string) $row['state'], Uich_L10n_Units::VISIBLE, true ) && '' !== (string) $row['value'];
				self::$known[ $lang ][ (string) $row['ukey'] ] = array(
					'key'   => (string) $row['ukey'],
					'state' => (string) $row['state'],
					'value' => $visible ? (string) $row['value'] : null,
				);
			}
		}

		/**
		 * Test seam: forget what the bundle answered.
		 *
		 * @return void
		 */
		public static function forget_known() {
			self::$known = array();
		}

		/**
		 * Stored rows of safety-net strings in a language, by their text (the bundle's answers
		 * first, then one query per 500 keys).
		 *
		 * @param string   $lang  Language code.
		 * @param string[] $texts Source texts.
		 * @return array<string,array> text => { key, state, value }.
		 */
		public static function lookup( $lang, array $texts ) {
			global $wpdb;
			$keys = array();
			foreach ( $texts as $text ) {
				$keys[ Uich_L10n_Unit_Key::string_key( (string) $text ) ] = (string) $text;
			}
			unset( $keys[''] );
			if ( ! $keys || ! Uich_L10n_Schema::current() ) {
				return array();
			}
			$out = array();
			// Keys the request's first units read already answered (bundle_keys()): no query for them.
			foreach ( $keys as $key => $text ) {
				if ( isset( self::$known[ (string) $lang ] ) && array_key_exists( $key, self::$known[ (string) $lang ] ) ) {
					if ( is_array( self::$known[ (string) $lang ][ $key ] ) ) {
						$out[ $text ] = self::$known[ (string) $lang ][ $key ];
					}
					unset( $keys[ $key ] );
				}
			}
			if ( ! $keys ) {
				return $out;
			}
			$table = Uich_L10n_Schema::units_table();
			foreach ( array_chunk( array_keys( $keys ), 500 ) as $chunk ) {
				$in   = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
				$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"SELECT ukey, state, value FROM {$table} WHERE object_type = %s AND object_id = 0 AND lang = %s AND ukey IN ({$in})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						array_merge( array( self::TYPE, (string) $lang ), $chunk )
					),
					ARRAY_A
				);
				foreach ( (array) $rows as $row ) {
					$text = $keys[ (string) $row['ukey'] ];
					// No render gate here: the safety net escapes these texts itself and turns tags that do not
					// match the source into plain text, so a "<" in a text is shown, never run.
					$visible      = in_array( $row['state'], Uich_L10n_Units::VISIBLE, true ) && '' !== (string) $row['value'];
					$out[ $text ] = array(
						'key'   => (string) $row['ukey'],
						'state' => (string) $row['state'],
						'value' => $visible ? (string) $row['value'] : null,
					);
				}
			}
			return $out;
		}

		/**
		 * Record texts no row exists for, in ONE language: the language of the
		 * page they were seen on. That is $lang when given, else the
		 * request's language (Uich_L10n_Context), else the language whose prefix
		 * starts $context. Nothing is recorded when none of them is an enabled
		 * secondary language. INSERT IGNORE; respects MAX_NEW and MAX_TOTAL.
		 * Fires `uichemy/l10n/strings_found` so the pipeline queues a job.
		 *
		 * @param string[] $texts   Canonical, translatable texts.
		 * @param string   $context Site path they were seen on.
		 * @param string   $lang    Language code ('' = see above).
		 * @return int Rows added.
		 */
		public static function record( array $texts, $context = '', $lang = '' ) {
			foreach ( $texts as $recorded ) {
				$rkey = Uich_L10n_Unit_Key::string_key( (string) $recorded );
				foreach ( array_keys( self::$known ) as $code ) {
					unset( self::$known[ $code ][ $rkey ] ); // Asked again after this, it is read from the table.
				}
			}
			global $wpdb;
			if ( ! Uich_L10n_Schema::current() ) {
				return 0;
			}
			$texts   = array_slice( array_values( array_unique( array_filter( array_map( 'strval', $texts ), array( __CLASS__, 'translatable' ) ) ) ), 0, self::MAX_NEW );
			$context = substr( (string) preg_replace( '/[?#].*$/', '', (string) $context ), 0, 191 );
			$lang    = self::lang_for( (string) $lang, $context );
			if ( ! $texts || '' === $lang ) {
				return 0;
			}
			$room = self::MAX_TOTAL - self::count( $lang );
			if ( $room <= 0 ) {
				return 0;
			}
			$table = Uich_L10n_Schema::units_table();
			// Text that is already a translation in this language (a label, a site string, a page's
			// own text the page printed from elsewhere) is not English waiting to be translated.
			$in    = implode( ',', array_fill( 0, count( $texts ), '%s' ) );
			$taken = (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT value FROM {$table} WHERE lang = %s AND state IN ('machine','reviewed','human','review') AND value IN ({$in})", array_merge( array( $lang ), $texts ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- One %s per text.
			$texts = array_values( array_diff( $texts, array_map( 'strval', $taken ) ) );
			if ( ! $texts ) {
				return 0;
			}
			$values = array();
			$args   = array();
			$now    = gmdate( 'Y-m-d H:i:s' ); // When it was recorded (audit --strings=unused).
			foreach ( array_slice( $texts, 0, $room ) as $text ) {
				$values[] = '(%s, 0, %s, %s, %s, %s, %s, %s, %s, %s)';
				array_push( $args, self::TYPE, $lang, Uich_L10n_Unit_Key::string_key( $text ), 'pending', Uich_L10n_Hash::of( $text ), '', $text, $context, $now );
			}
			$added = (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"INSERT IGNORE INTO {$table} (object_type, object_id, lang, ukey, state, source_hash, value, source, context, updated_at) VALUES " . implode( ', ', $values ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Table name from the schema; $values is a list of fixed placeholder tuples.
					$args
				)
			);
			if ( $added > 0 ) {
				/**
				 * Fires after the safety net recorded new strings (pending). The
				 * pipeline queues one job per language here.
				 *
				 * @param array<string,int> $found lang => rows added.
				 */
				do_action( 'uichemy/l10n/strings_found', array( $lang => $added ) );
			}
			return $added;
		}

		/**
		 * The language strings are recorded for: $lang, else the request's
		 * language, else the language of the path; '' when none is an enabled
		 * secondary language.
		 *
		 * @param string $lang    Language code or ''.
		 * @param string $context Path.
		 * @return string
		 */
		private static function lang_for( $lang, $context ) {
			if ( '' !== $lang ) {
				return Uich_L10n_Languages::is_secondary( $lang ) ? $lang : '';
			}
			$current = class_exists( 'Uich_L10n_Context' ) ? (string) Uich_L10n_Context::current() : '';
			if ( '' !== $current && Uich_L10n_Languages::is_secondary( $current ) ) {
				return $current;
			}
			return self::lang_of_path( $context );
		}

		/**
		 * The secondary language a site path belongs to, by its prefix (the
		 * home path of a site in a subdirectory removed first): '' for a
		 * default-language path or an unknown prefix.
		 *
		 * @param string $path Site path, e.g. /fr/shop/.
		 * @return string Language code or ''.
		 */
		public static function lang_of_path( $path ) {
			$path = '/' . ltrim( (string) preg_replace( '/[?#].*$/', '', (string) $path ), '/' );
			$home = wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH );
			$home = is_string( $home ) ? rtrim( $home, '/' ) : '';
			if ( '' !== $home && ( $path === $home || 0 === strpos( $path, $home . '/' ) ) ) {
				$path = '/' . ltrim( (string) substr( $path, strlen( $home ) ), '/' );
			}
			$first = strtok( ltrim( $path, '/' ), '/' );
			if ( false === $first || '' === $first ) {
				return '';
			}
			$lang = Uich_L10n_Languages::by_slug( (string) $first );
			return $lang ? (string) $lang['code'] : '';
		}

		/**
		 * Clear "where seen" paths that are not pages of the row's own language
		 * (rows older versions recorded for every language; paths of a deleted
		 * language). Used by `wp uichemy l10n audit --fix`.
		 *
		 * @return int Rows changed.
		 */
		public static function clean_contexts() {
			global $wpdb;
			if ( ! Uich_L10n_Schema::current() ) {
				return 0;
			}
			$table = Uich_L10n_Schema::units_table();
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, lang, context FROM {$table} WHERE object_type = %s AND object_id = 0 AND context <> ''", self::TYPE ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$clear = array();
			foreach ( (array) $rows as $row ) {
				if ( self::lang_of_path( (string) $row['context'] ) !== (string) $row['lang'] ) {
					$clear[] = (int) $row['id'];
				}
			}
			$changed = 0;
			foreach ( array_chunk( $clear, 200 ) as $chunk ) {
				$in       = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
				$changed += (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET context = '' WHERE id IN ({$in})", $chunk ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			return $changed;
		}

		/**
		 * The source text of a string key ('' languages: any row).
		 *
		 * @param string $key Unit key "str:…".
		 * @return string|null
		 */
		public static function source( $key ) {
			global $wpdb;
			if ( ! Uich_L10n_Schema::current() ) {
				return null;
			}
			$table  = Uich_L10n_Schema::units_table();
			$source = $wpdb->get_var( $wpdb->prepare( "SELECT source FROM {$table} WHERE object_type = %s AND object_id = 0 AND ukey = %s AND source IS NOT NULL LIMIT 1", self::TYPE, (string) $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return null === $source ? null : (string) $source;
		}

		/**
		 * Pending or stale strings of a language with their source: key => source,
		 * at most $limit (the pipeline's extractor for type 'string'). Strings the
		 * engine refused come after the others, and not at all once refused
		 * REFUSED_MAX times (they wait for a person, or Retry: clear_refused()).
		 *
		 * @param string $lang  Language code.
		 * @param int    $limit Rows (1..1000).
		 * @return array<string,string>
		 */
		public static function waiting( $lang, $limit = 400 ) {
			global $wpdb;
			if ( ! Uich_L10n_Schema::current() ) {
				return array();
			}
			$table = Uich_L10n_Schema::units_table();
			$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT ukey, source FROM {$table} WHERE object_type = %s AND object_id = 0 AND lang = %s AND state IN ('pending','stale') AND source IS NOT NULL AND engine <> %s ORDER BY LEFT(engine, 8) = %s, id LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					self::TYPE,
					(string) $lang,
					self::REFUSED . self::REFUSED_MAX,
					self::REFUSED,
					max( 1, min( 1000, (int) $limit ) )
				),
				ARRAY_A
			);
			$out   = array();
			foreach ( (array) $rows as $row ) {
				$out[ (string) $row['ukey'] ] = (string) $row['source'];
			}
			return $out;
		}

		/**
		 * Count one more refusal on waiting strings of a language (up to
		 * REFUSED_MAX). The updated_at of the row (its record time) is kept.
		 *
		 * @param string   $lang Language code.
		 * @param string[] $keys Unit keys "str:…".
		 * @return int Rows marked.
		 */
		public static function refused( $lang, array $keys ) {
			global $wpdb;
			$keys = array_values( array_unique( array_map( 'strval', $keys ) ) );
			if ( ! $keys || ! Uich_L10n_Schema::current() ) {
				return 0;
			}
			$table = Uich_L10n_Schema::units_table();
			$n     = 0;
			foreach ( array_chunk( $keys, 200 ) as $chunk ) {
				$in = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
				$n += (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"UPDATE {$table} SET engine = CONCAT(%s, IF(LEFT(engine, 8) = %s, LEAST(%d, CAST(SUBSTRING(engine, 9) AS UNSIGNED) + 1), 1)) WHERE object_type = %s AND object_id = 0 AND lang = %s AND state IN ('pending','stale') AND engine <> %s AND ukey IN ({$in})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						array_merge( array( self::REFUSED, self::REFUSED, self::REFUSED_MAX, self::TYPE, (string) $lang, self::REFUSED . self::REFUSED_MAX ), $chunk )
					)
				);
			}
			return $n;
		}

		/**
		 * Waiting strings of a language the engine refused REFUSED_MAX times.
		 *
		 * @param string $lang Language code.
		 * @return int
		 */
		public static function refused_count( $lang ) {
			global $wpdb;
			if ( ! Uich_L10n_Schema::current() ) {
				return 0;
			}
			$table = Uich_L10n_Schema::units_table();
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE object_type = %s AND object_id = 0 AND lang = %s AND state IN ('pending','stale') AND engine = %s", self::TYPE, (string) $lang, self::REFUSED . self::REFUSED_MAX ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		/**
		 * Forget the refusals of a language's waiting strings (Retry): they are
		 * sent again.
		 *
		 * @param string $lang Language code.
		 * @return int Rows cleared.
		 */
		public static function clear_refused( $lang ) {
			global $wpdb;
			if ( ! Uich_L10n_Schema::current() ) {
				return 0;
			}
			$table = Uich_L10n_Schema::units_table();
			return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET engine = '' WHERE object_type = %s AND object_id = 0 AND lang = %s AND state IN ('pending','stale') AND LEFT(engine, 8) = %s", self::TYPE, (string) $lang, self::REFUSED ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		/**
		 * Strings stored for a language.
		 *
		 * @param string $lang Language code.
		 * @return int
		 */
		public static function count( $lang ) {
			global $wpdb;
			$table = Uich_L10n_Schema::units_table();
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE object_type = %s AND object_id = 0 AND lang = %s", self::TYPE, (string) $lang ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		/**
		 * Strings never translated that were recorded more than $days days ago
		 * (`wp uichemy l10n audit --strings=unused`): state pending, no
		 * value. Rows recorded before the record time was stored (updated_at NULL)
		 * count as old. "Last seen" is not tracked (it would be a write on every
		 * page view); a string still on the site is recorded again on its next
		 * anonymous view, so removing one is safe. Per language.
		 *
		 * @param int  $days   Age in days (at least 1).
		 * @param bool $delete Remove them.
		 * @return array<string,int> lang => rows (removed when $delete).
		 */
		public static function unused( $days = 30, $delete = false ) {
			global $wpdb;
			if ( ! Uich_L10n_Schema::current() ) {
				return array();
			}
			$table  = Uich_L10n_Schema::units_table();
			$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 1, (int) $days ) * DAY_IN_SECONDS );
			$where  = "object_type = %s AND object_id = 0 AND state = 'pending' AND value = '' AND ( updated_at IS NULL OR updated_at < %s )";
			$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT lang, COUNT(*) AS n FROM {$table} WHERE {$where} GROUP BY lang", self::TYPE, $cutoff ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$out    = array();
			foreach ( (array) $rows as $row ) {
				$out[ (string) $row['lang'] ] = (int) $row['n'];
			}
			if ( $delete && $out ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE {$where}", self::TYPE, $cutoff ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				Uich_L10n_Units::flush( self::TYPE, 0 );
			}
			return $out;
		}

		/**
		 * Delete strings in every language (a person removed them from the list).
		 *
		 * @param string[] $keys Unit keys "str:…".
		 * @return int Rows removed.
		 */
		public static function delete( array $keys ) {
			global $wpdb;
			$keys = array_values( array_filter( array_map( 'strval', $keys ), array( 'Uich_L10n_Unit_Key', 'is_valid' ) ) );
			if ( ! $keys ) {
				return 0;
			}
			$table = Uich_L10n_Schema::units_table();
			$n     = 0;
			foreach ( array_chunk( $keys, 200 ) as $chunk ) {
				$in = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
				$n += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE object_type = %s AND object_id = 0 AND ukey IN ({$in})", array_merge( array( self::TYPE ), $chunk ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			Uich_L10n_Units::flush( self::TYPE, 0 );
			return $n;
		}
	}
}
