<?php
/**
 * UiChemy Multilingual: what is never translated.
 *
 * Three ways to keep something in the original language:
 *   1. An element: HTML's own `translate="no"` attribute, or the class
 *      `notranslate`, on any element of a Composer section, a core block or
 *      classic content. The extractors skip the element and everything inside
 *      it (no unit), so the writer leaves the source text there; the safety net
 *      and the live editor skip it too. (A core block gets the class from
 *      Advanced > Additional CSS class(es).)
 *   2. A page or post: post meta `_uich_l10n_exclude` = '1' on the post.
 *   3. Addresses: `exclude.paths` in the settings, site paths relative to home
 *      ("/legal/", "/docs/*"); `*` matches any run of characters, a rule
 *      without `*` matches that path exactly (trailing slash ignored). The
 *      prefixed address (/fr/legal/) shows the original (`mode` = original) or
 *      answers 404 (`mode` = 404).
 *
 * An excluded post is not translated (no units are queued; its stored units
 * are kept and count again once the exclusion goes). Its language addresses
 * show the original (front end).
 *
 * Matching reads the autoloaded settings only: no query. excluded_ids() (the
 * excluded posts, for counting, queueing, sitemaps and searches) costs one
 * meta query plus one option read: the posts whose address matches a rule are
 * stored (RULE_IDS), kept current post by post on save and delete, and rebuilt
 * once when the rules, the permalink structure, home or the front page change
 * (a fr search with one rule used to match every post's address on
 * each request, 5,361 queries and 1.6-1.9 s on 5k posts).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Exclusions' ) ) {

	/**
	 * Exclusion rules.
	 */
	class Uich_L10n_Exclusions {

		/**
		 * Post meta on a source: '1' = never translate this post.
		 */
		const META = '_uich_l10n_exclude';

		/**
		 * Class that marks an element as not translated.
		 */
		const CLASS_NAME = 'notranslate';

		/**
		 * Option (not autoloaded): the posts whose default-language address matches
		 * a path rule, { sig, ids }; sig = signature() of what the addresses depend on.
		 */
		const RULE_IDS = 'uich_l10n_excl_rule_ids';

		/**
		 * WP-Cron hook (arg: post ID): check a post against the rules again when its save
		 * could not take the rule list lock in time.
		 */
		const RECHECK_HOOK = 'uich_l10n_excl_recheck';

		/**
		 * Most descendants a post change re-checks; more, and the list is rebuilt
		 * on its next read instead.
		 */
		const RECHECK_MAX = 500;

		/**
		 * Memo: compiled regexes of the path rules (null = not built).
		 *
		 * @var string[]|null
		 */
		private static $regex = null;

		/**
		 * Memo of the rules the regexes were built from.
		 *
		 * @var string[]
		 */
		private static $built_from = array();

		/**
		 * Memo of rule_ids(): { sig, ids } (null = not built).
		 *
		 * @var array|null
		 */
		private static $by_rule = null;

		/**
		 * The path rules.
		 *
		 * @return string[]
		 */
		public static function paths() {
			$exclude = Uich_L10n_Languages::get( 'exclude' );
			return is_array( $exclude ) && isset( $exclude['paths'] ) ? array_values( (array) $exclude['paths'] ) : array();
		}

		/**
		 * What an excluded address shows under a language prefix.
		 *
		 * @return string 'original' | '404'
		 */
		public static function mode() {
			$exclude = Uich_L10n_Languages::get( 'exclude' );
			return is_array( $exclude ) && isset( $exclude['mode'] ) && '404' === $exclude['mode'] ? '404' : 'original';
		}

		/**
		 * A rule as stored: a path starting with "/", no scheme, host, query or
		 * fragment, no spaces, "*" kept, trailing slash dropped (except "/").
		 * '' when nothing usable is left.
		 *
		 * @param string $rule Rule as typed ("legal", "/legal/", "https://site/legal/*").
		 * @return string
		 */
		public static function normalize_rule( $rule ) {
			$rule = trim( wp_strip_all_tags( (string) $rule ) );
			if ( '' === $rule ) {
				return '';
			}
			if ( preg_match( '#^[a-z][a-z0-9+.-]*://#i', $rule ) ) {
				$path = wp_parse_url( $rule, PHP_URL_PATH );
				$rule = is_string( $path ) ? $path : '/';
			}
			$rule = preg_replace( '/[?#].*$/', '', $rule );
			$rule = preg_replace( '#\s+#', '', (string) $rule );
			$rule = preg_replace( '#[^A-Za-z0-9/*._~%\-]#', '', (string) $rule );
			$rule = '/' . ltrim( (string) $rule, '/' );
			$rule = preg_replace( '#/{2,}#', '/', $rule );
			$rule = preg_replace( '#\*{2,}#', '*', (string) $rule );
			if ( '/' !== $rule ) {
				$rule = rtrim( (string) $rule, '/' );
			}
			return '' === $rule || '/*' === $rule ? '' : strtolower( (string) $rule ); // "/*" would exclude the whole site.
		}

		/**
		 * Whether a site path (relative to home, without language prefix) is excluded.
		 *
		 * @param string $path Path, e.g. "/legal/terms/".
		 * @return bool
		 */
		public static function path_excluded( $path ) {
			$rules = self::regexes();
			if ( ! $rules ) {
				return false;
			}
			$path = strtolower( '/' . ltrim( (string) $path, '/' ) );
			$path = preg_replace( '/[?#].*$/', '', $path );
			if ( preg_match( '#^/index\.php(?=/|$)#', (string) $path ) && preg_match( '#^/*index\.php#', (string) get_option( 'permalink_structure' ) ) ) {
				$path = '/' . ltrim( (string) substr( (string) $path, 10 ), '/' ); // "/index.php/shop/" permalinks: rules name "/shop/".
			}
			if ( '/' !== $path ) {
				$path = rtrim( (string) $path, '/' );
			}
			foreach ( $rules as $regex ) {
				if ( preg_match( $regex, (string) $path ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Whether a URL on this site is excluded. Other hosts: false. The URL may
		 * carry a language prefix; it is removed first when the front lane is loaded.
		 *
		 * @param string $url URL or root-relative path.
		 * @return bool
		 */
		public static function url_excluded( $url ) {
			if ( ! self::paths() ) {
				return false;
			}
			$url = (string) $url;
			if ( class_exists( 'Uich_L10n_Links_Filter' ) ) {
				$url = Uich_L10n_Links_Filter::strip_prefix( $url );
			}
			$parts = wp_parse_url( $url );
			if ( ! is_array( $parts ) ) {
				return false;
			}
			$home      = wp_parse_url( (string) get_option( 'home' ) );
			$home_host = is_array( $home ) && isset( $home['host'] ) ? strtolower( (string) $home['host'] ) : '';
			if ( isset( $parts['host'] ) && strtolower( (string) $parts['host'] ) !== $home_host ) {
				return false;
			}
			$path      = isset( $parts['path'] ) ? (string) $parts['path'] : '/';
			$home_path = is_array( $home ) && isset( $home['path'] ) ? rtrim( (string) $home['path'], '/' ) : '';
			if ( '' !== $home_path && 0 === stripos( $path, $home_path . '/' ) ) {
				$path = (string) substr( $path, strlen( $home_path ) );
			} elseif ( '' !== $home_path && 0 === strcasecmp( $path, $home_path ) ) {
				$path = '/';
			}
			return self::path_excluded( $path );
		}

		/**
		 * Whether a post is excluded: it carries the meta, or its address matches
		 * a path rule.
		 *
		 * @param int $post_id Post ID.
		 * @return bool
		 */
		public static function post_excluded( $post_id ) {
			$post_id = (int) $post_id;
			if ( $post_id <= 0 ) {
				return false;
			}
			if ( '1' === (string) get_post_meta( $post_id, self::META, true ) ) {
				return true;
			}
			return self::rule_matches( $post_id );
		}

		/**
		 * Whether a source's address (in the default language) matches a path rule.
		 *
		 * @param int $source Source post ID.
		 * @return bool
		 */
		private static function rule_matches( $source ) {
			if ( ! self::paths() ) {
				return false;
			}
			// The default-language address only: get_permalink() in the request's language first read
			// the post's units there, one query per post (5,155 on a 5k-post fr search).
			$url = class_exists( 'Uich_L10n_Links_Filter' ) ? Uich_L10n_Links_Filter::permalink_in( (int) $source, Uich_L10n_Languages::default_code() ) : get_permalink( (int) $source );
			if ( ! is_string( $url ) || '' === $url ) {
				return false;
			}
			return self::url_excluded( (string) $url );
		}

		/**
		 * Posts with units that are excluded now (the "Don't translate" flag, or an
		 * address rule), for leaving their units out of the work the module counts,
		 * marks, estimates and queues: an excluded page is never translated,
		 * so its units must never wait. Their values are kept; when the exclusion
		 * goes they count again.
		 *
		 * One meta query per call; with address rules, the posts that have units are
		 * matched once per request (and per change of posts, rules or permalinks; kept
		 * in the object cache, so a persistent cache keeps it across requests).
		 *
		 * @return int[] Post IDs, sorted.
		 */
		public static function excluded_ids() {
			global $wpdb;
			if ( ! class_exists( 'Uich_L10n_Schema' ) || ! Uich_L10n_Schema::ready() ) {
				return array();
			}
			$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = '1'", self::META ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( self::paths() ) {
				$ids = array_merge( $ids, self::rule_ids() );
			}
			$ids = array_values( array_unique( array_filter( $ids ) ) );
			sort( $ids );
			return $ids;
		}

		/**
		 * Posts whose address matches a path rule: this request's memo, else the
		 * stored list, else (rules, permalinks, home or front page changed since it
		 * was stored) rebuilt once and stored.
		 *
		 * @return int[]
		 */
		private static function rule_ids() {
			$sig = self::signature();
			if ( null !== self::$by_rule && $sig === self::$by_rule['sig'] ) {
				return self::$by_rule['ids'];
			}
			$stored = get_option( self::RULE_IDS );
			if ( is_array( $stored ) && isset( $stored['sig'], $stored['ids'] ) && $sig === $stored['sig'] && is_array( $stored['ids'] ) ) {
				$ids = array_map( 'intval', $stored['ids'] );
			} else {
				$last = is_array( $stored ) && isset( $stored['ids'] ) && is_array( $stored['ids'] );
				// One rebuild at a time: with a last list, another request rebuilding is not waited for.
				$lock = self::rule_lock( $last ? 0 : 10 );
				if ( false === $lock && $last ) {
					$ids = array_map( 'intval', $stored['ids'] ); // Rebuilt elsewhere right now: the last stored list meanwhile.
				} elseif ( false === $lock ) {
					// No list yet and the wait timed out: matched for this request only, never stored
					// unlocked (the request holding the lock stores it).
					$ids = self::rebuild_rule_ids( $sig, false );
				} else {
					try {
						wp_cache_delete( self::RULE_IDS, 'options' ); // The other request may have stored it while this one waited.
						$stored = get_option( self::RULE_IDS );
						if ( is_array( $stored ) && isset( $stored['sig'], $stored['ids'] ) && $sig === $stored['sig'] && is_array( $stored['ids'] ) ) {
							$ids = array_map( 'intval', $stored['ids'] );
						} else {
							$ids = self::rebuild_rule_ids( $sig );
						}
					} finally {
						self::rule_unlock( $lock );
					}
				}
			}
			self::$by_rule = array(
				'sig' => $sig,
				'ids' => $ids,
			);
			return $ids;
		}

		/**
		 * Take the lock of the stored rule list (Uich_L10n_Queue::acquire(): MySQL
		 * GET_LOCK, else a lock row where the database has no named locks).
		 *
		 * @param int $wait Seconds to wait.
		 * @return string|false Handle, or false when another process held it all the wait.
		 */
		private static function rule_lock( $wait ) {
			if ( ! class_exists( 'Uich_L10n_Queue' ) && is_readable( dirname( __DIR__ ) . '/pipeline/class-uich-l10n-queue.php' ) ) {
				require_once dirname( __DIR__ ) . '/pipeline/class-uich-l10n-queue.php';
			}
			return Uich_L10n_Queue::acquire( self::rule_lock_name(), (int) $wait );
		}

		/**
		 * Release the lock taken by rule_lock().
		 *
		 * @param string|false $lock What rule_lock() returned.
		 * @return void
		 */
		private static function rule_unlock( $lock ) {
			if ( false !== $lock ) {
				Uich_L10n_Queue::release( self::rule_lock_name(), $lock );
			}
		}

		/**
		 * Rule list lock name (per site, under MySQL's 64 characters).
		 *
		 * @return string
		 */
		private static function rule_lock_name() {
			global $wpdb;
			return 'uich_l10n_excl_' . md5( $wpdb->prefix );
		}

		/**
		 * What every stored verdict depends on besides the post itself.
		 *
		 * @return string
		 */
		private static function signature() {
			return md5(
				(string) wp_json_encode(
					array(
						self::paths(),
						(string) get_option( 'home' ),
						(string) get_option( 'permalink_structure' ),
						(string) get_option( 'category_base' ),
						(string) get_option( 'tag_base' ),
						(int) get_option( 'page_on_front' ),
						class_exists( 'Uich_L10n_Languages' ) ? Uich_L10n_Languages::post_types() : array(),
					)
				)
			);
		}

		/**
		 * Match every post of the translated types (any status but trash and
		 * auto-draft) against the rules, and store the list. Runs once per change
		 * of signature(), not per request.
		 *
		 * @param string $sig   signature().
		 * @param bool   $store Store the list (only under the rule list lock).
		 * @return int[]
		 */
		private static function rebuild_rule_ids( $sig, $store = true ) {
			global $wpdb;
			$types = class_exists( 'Uich_L10n_Languages' ) ? Uich_L10n_Languages::post_types() : array();
			$table = Uich_L10n_Schema::units_table();
			$in    = $types ? implode( ',', array_fill( 0, count( $types ), '%s' ) ) : "''";
			// The translated types, and any other post with units (products, templates).
			$sql   = "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ({$in}) AND post_status NOT IN ('trash','auto-draft','inherit') UNION SELECT DISTINCT object_id FROM {$table} WHERE object_type = 'post'";
			$cands = array_map( 'intval', (array) $wpdb->get_col( $types ? $wpdb->prepare( $sql, $types ) : $sql ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tables from $wpdb / the schema; one %s per type.
			$out   = array();
			foreach ( array_chunk( array_values( array_filter( $cands ) ), 500 ) as $chunk ) {
				_prime_post_caches( $chunk, false, false );
				foreach ( $chunk as $id ) {
					if ( get_post( $id ) && self::rule_matches( $id ) ) {
						$out[] = $id;
					}
				}
			}
			sort( $out );
			if ( ! $store ) {
				return $out;
			}
			update_option(
				self::RULE_IDS,
				array(
					'sig' => $sig,
					'ids' => $out,
				),
				false
			);
			return $out;
		}

		/**
		 * `save_post` / `deleted_post`: re-check the post (and the pages under it,
		 * whose addresses carry its slug) against the rules and update the stored
		 * list. A stored list for another signature is left for its next read.
		 *
		 * @param int $post_id Post ID.
		 * @return void
		 */
		public static function post_changed( $post_id ) {
			$post_id = (int) $post_id;
			if ( $post_id <= 0 || ! self::paths() || wp_is_post_revision( $post_id ) ) {
				return;
			}
			// Read-modify-write of the stored list under its lock (a rebuild or another save at once would drop this change).
			$lock = self::rule_lock( 5 );
			if ( false === $lock ) {
				// A long rebuild runs elsewhere (it may have read this post before the change): the list
				// is not written unlocked. The post is checked again in a minute, under the lock.
				if ( ! wp_next_scheduled( self::RECHECK_HOOK, array( $post_id ) ) ) {
					wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::RECHECK_HOOK, array( $post_id ) );
				}
				self::$by_rule = null;
				return;
			}
			try {
				self::recheck_post( $post_id, false );
			} finally {
				self::rule_unlock( $lock );
			}
			self::$by_rule = null;
		}

		/**
		 * Body of post_changed(), under the rule list lock.
		 *
		 * @param int  $post_id Post ID.
		 * @param bool $busy    Mark the list out of date instead of checking it now.
		 * @return void
		 */
		private static function recheck_post( $post_id, $busy ) {
			global $wpdb;
			wp_cache_delete( self::RULE_IDS, 'options' ); // Another process may have written it.
			$stored = get_option( self::RULE_IDS );
			$sig    = self::signature();
			if ( ! is_array( $stored ) || ! isset( $stored['sig'], $stored['ids'] ) || $sig !== $stored['sig'] ) {
				return;
			}
			$check = array( $post_id );
			$level = array( $post_id );
			$count = 1;
			while ( $level && $count <= self::RECHECK_MAX ) {
				$in    = implode( ',', array_map( 'intval', $level ) );
				$level = array_map( 'intval', (array) $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_parent IN ({$in}) AND post_type <> 'revision' AND post_status NOT IN ('trash','auto-draft','inherit')" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integers.
				$check = array_merge( $check, $level );
				$count = count( $check );
			}
			if ( $busy || $count > self::RECHECK_MAX ) {
				// Too many to re-check now, or a rebuild runs elsewhere (it may have read this post before the change):
				// marked out of date, rebuilt on its next read, the list served meanwhile.
				update_option(
					self::RULE_IDS,
					array(
						'sig' => '',
						'ids' => array_map( 'intval', (array) $stored['ids'] ),
					),
					false
				);
				return;
			}
			$ids = array_fill_keys( array_map( 'intval', (array) $stored['ids'] ), true );
			foreach ( array_unique( $check ) as $id ) {
				$post = get_post( $id );
				if ( $post instanceof WP_Post && 'trash' !== $post->post_status && self::rule_matches( $id ) ) {
					$ids[ $id ] = true;
				} else {
					unset( $ids[ $id ] );
				}
			}
			$ids = array_keys( $ids );
			sort( $ids );
			if ( array_map( 'intval', (array) $stored['ids'] ) !== $ids ) {
				update_option(
					self::RULE_IDS,
					array(
						'sig' => $sig,
						'ids' => $ids,
					),
					false
				);
			}
		}

		/**
		 * Mark or unmark a post as never translated. Page caches are told its
		 * language addresses changed; once it is translated again, what waits
		 * is queued.
		 *
		 * @param int  $source_id Post ID.
		 * @param bool $excluded  Excluded.
		 * @return bool Whether the flag changed.
		 */
		public static function set_post( $source_id, $excluded ) {
			$source_id = (int) $source_id;
			if ( $source_id <= 0 || ! get_post( $source_id ) ) {
				return false;
			}
			$was = '1' === (string) get_post_meta( $source_id, self::META, true );
			if ( (bool) $excluded === $was ) {
				return false;
			}
			// The addresses visitors use now (its translated slugs, and the pages that
			// list it), before the change moves them: purged with the new ones.
			$cache = is_callable( array( 'Uich_L10n_Compat_Cache', 'add_pending' ) );
			if ( $cache ) {
				foreach ( array_keys( Uich_L10n_Languages::secondary() ) as $lang ) {
					Uich_L10n_Compat_Cache::add_pending( (string) $lang, Uich_L10n_Compat_Cache::post_urls( $source_id, (string) $lang ) );
				}
			}
			if ( $excluded ) {
				update_post_meta( $source_id, self::META, '1' );
			} else {
				delete_post_meta( $source_id, self::META );
				if ( ! self::post_excluded( $source_id ) ) {
					// Its kept units count again; the pipeline queues what waits.
					if ( is_callable( array( 'Uich_L10n_Sync', 'requeue_included' ) ) ) {
						Uich_L10n_Sync::requeue_included( $source_id );
					}
				}
			}
			/** This action is documented in includes/l10n/core/class-uich-l10n-units.php */
			do_action( 'uichemy/l10n/units_changed', 'post', $source_id, '' ); // It shows its original in every language now (or no longer).
			if ( is_callable( array( 'Uich_L10n_Writer_Overlay', 'purge' ) ) ) {
				Uich_L10n_Writer_Overlay::purge( $source_id );
			}
			if ( is_callable( array( 'Uich_L10n_Compat_Cache', 'others' ) ) ) {
				// Its live languages changed: every language's address lists them in hreflang.
				Uich_L10n_Compat_Cache::others( $source_id, '' );
			}
			if ( $cache ) {
				Uich_L10n_Compat_Cache::flush_pending();
			}
			return true;
		}

		/**
		 * Whether an element is marked "do not translate".
		 *
		 * @param array<string,mixed> $attrs Attributes (name => value; true for a bare attribute).
		 * @return bool
		 */
		public static function element_excluded( array $attrs ) {
			$attrs = array_change_key_case( $attrs, CASE_LOWER );
			if ( isset( $attrs['translate'] ) && is_string( $attrs['translate'] ) && 'no' === strtolower( trim( $attrs['translate'] ) ) ) {
				return true;
			}
			if ( isset( $attrs['class'] ) && is_string( $attrs['class'] ) ) {
				return in_array( self::CLASS_NAME, preg_split( '/\s+/', strtolower( $attrs['class'] ) ), true );
			}
			return false;
		}

		/**
		 * Whether a parsed block is marked "do not translate" (its className, or a
		 * `translate="no"` in its own markup's first tag).
		 *
		 * @param array $block Parsed block.
		 * @return bool
		 */
		public static function block_excluded( array $block ) {
			$class = isset( $block['attrs']['className'] ) ? (string) $block['attrs']['className'] : '';
			if ( '' !== $class && self::element_excluded( array( 'class' => $class ) ) ) {
				return true;
			}
			$html = isset( $block['innerHTML'] ) ? (string) $block['innerHTML'] : '';
			if ( '' === $html || false === stripos( $html, 'translate' ) ) {
				return false;
			}
			$tags = new WP_HTML_Tag_Processor( $html );
			if ( ! $tags->next_tag() ) {
				return false;
			}
			$attr = $tags->get_attribute( 'translate' );
			return is_string( $attr ) && 'no' === strtolower( trim( $attr ) );
		}

		/**
		 * Test seam: forget the compiled rules.
		 *
		 * @return void
		 */
		public static function reset() {
			self::$regex      = null;
			self::$built_from = array();
			self::$by_rule    = null;
		}

		/**
		 * Compiled path rules, rebuilt when the settings changed.
		 *
		 * @return string[]
		 */
		private static function regexes() {
			$paths = self::paths();
			if ( null !== self::$regex && $paths === self::$built_from ) {
				return self::$regex;
			}
			$out = array();
			foreach ( $paths as $rule ) {
				$rule = (string) $rule;
				if ( '' === $rule ) {
					continue;
				}
				$rule = strtolower( $rule );
				// "/docs/*" also covers "/docs" itself.
				$tail = '';
				if ( '/*' === substr( $rule, -2 ) ) {
					$rule = substr( $rule, 0, -2 );
					$tail = '(?:/.*)?';
				}
				$parts = array_map(
					static function ( $part ) {
						return preg_quote( $part, '#' );
					},
					explode( '*', $rule )
				);
				$out[] = '#^' . implode( '.*', $parts ) . $tail . '$#';
			}
			self::$regex      = $out;
			self::$built_from = $paths;
			return $out;
		}
	}
}
