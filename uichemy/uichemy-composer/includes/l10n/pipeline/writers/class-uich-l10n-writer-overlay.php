<?php
/**
 * UiChemy Multilingual: what runs after a page's units changed.
 *
 * One page for every language: a page, post, CPT or Elementor global widget
 * is one post; the queue calls this writer once units are stored, and it
 * writes nothing to any post. It only
 *   1. keeps the language's `f:slug` unit (pages, posts, CPTs; a global
 *      widget has no address): made from the translated title
 *      (sanitize_title()), unique in that language among live posts of the
 *      same type (and parent, for hierarchical types), never a reserved word
 *      (reserved(): feeds, paging, `wp-admin`, `wp-json`, language codes,
 *      archive and rewrite bases), never sent to the engine (Uich_L10n_Queue
 *      skips it). A machine slug stays while the source title it was made
 *      from stays (its source_hash is that title's hash; the source's own
 *      slug changing never moves it) and is made again when that title
 *      changed. A slug a person set (state human) is kept as it is unless
 *      another post or a reserved word holds it, in which case it gets -2,
 *      -3… with its state kept. Every change of a stored slug fires
 *      `uichemy/l10n/slug_changed`, so the old address answers with a 301;
 *   2. tells page caches which addresses changed (purge()):
 *      `uichemy/l10n/strings_translated` (the purge hook: language, paths,
 *      URLs) and `uichemy/l10n/overlay_written` (post, language, URL).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Writer_Overlay' ) ) {

	/**
	 * Page writer: slug unit and purge hooks.
	 */
	class Uich_L10n_Writer_Overlay implements Uich_L10n_Writer {

		/**
		 * Engine id of a slug made from the translated title.
		 */
		const ENGINE_SLUG = 'slug';

		/**
		 * {@inheritDoc}
		 *
		 * @param int $source_id Post ID.
		 */
		public function supports( $source_id ) {
			return Uich_L10n_Pipeline::is_source( (int) $source_id ) && 'posts' === Uich_L10n_Languages::mode_for_post( (int) $source_id );
		}

		/**
		 * {@inheritDoc}
		 *
		 * @param int                  $source_id Post ID.
		 * @param string               $lang      Secondary language code.
		 * @param array<string,string> $values    Key => sanitised value (Uich_L10n_Units::values()).
		 * @return int|WP_Error 0.
		 */
		public function write( $source_id, $lang, array $values ) {
			$source = get_post( (int) $source_id );
			$lang   = (string) $lang;
			if ( ! $source || ! $this->supports( $source->ID ) ) {
				return new WP_Error( 'uich_l10n_writer_source', __( 'This post is not translated as a page.', 'uichemy' ) );
			}
			if ( ! Uich_L10n_Languages::is_secondary( $lang ) ) {
				return new WP_Error( 'uich_l10n_lang', __( 'Unknown language.', 'uichemy' ) );
			}
			if ( ! Uich_L10n_Languages::is_global_widget( $source ) ) {
				self::ensure_slug( $source, $lang );
			}
			self::purge( (int) $source->ID, array( $lang ) );
			return 0;
		}

		/**
		 * Tell page caches that a page changed in some languages: for each one,
		 * `uichemy/l10n/strings_translated` with the page's address there (none
		 * for a global widget, which has no address), then
		 * `uichemy/l10n/overlay_written`.
		 *
		 * @param int           $source_id Post ID.
		 * @param string[]|null $langs     Language codes (null: every enabled secondary language).
		 * @return int Languages told.
		 */
		public static function purge( $source_id, $langs = null ) {
			$source_id = (int) $source_id;
			if ( $source_id <= 0 || ! class_exists( 'Uich_L10n_Links_Filter' ) ) {
				return 0;
			}
			$langs   = null === $langs ? array_keys( Uich_L10n_Languages::secondary() ) : (array) $langs;
			$address = ! Uich_L10n_Languages::is_global_widget( $source_id );
			$n       = 0;
			foreach ( $langs as $lang ) {
				$lang = (string) $lang;
				if ( ! Uich_L10n_Languages::is_secondary( $lang ) ) {
					continue;
				}
				$url = $address ? (string) Uich_L10n_Links_Filter::permalink_in( $source_id, $lang ) : '';
				if ( '' !== $url ) {
					$path = (string) wp_parse_url( $url, PHP_URL_PATH );
					/** This action is documented in includes/l10n/pipeline/class-uich-l10n-queue.php */
					do_action( 'uichemy/l10n/strings_translated', $lang, array( $path ), array( $url ) );
				}
				/**
				 * Fires after a page's units changed in a language.
				 *
				 * @param int    $source_id Post ID.
				 * @param string $lang      Language code.
				 * @param string $url       Its address in that language ('' for a global widget).
				 */
				do_action( 'uichemy/l10n/overlay_written', $source_id, $lang, $url );
				++$n;
			}
			return $n;
		}

		/**
		 * Keep the `f:slug` unit of a source in a language (see the class comment).
		 *
		 * @param WP_Post $source Source post.
		 * @param string  $lang   Language code.
		 * @return string The slug in use ('' when none yet).
		 */
		public static function ensure_slug( WP_Post $source, $lang ) {
			global $wpdb;
			$rows    = array_column( Uich_L10n_Units::rows( 'post', (int) $source->ID, (string) $lang ), null, 'ukey' );
			$row     = isset( $rows['f:slug'] ) ? $rows['f:slug'] : null;
			$t_row   = isset( $rows['f:post_title'] ) ? $rows['f:post_title'] : null;
			$title   = $t_row && in_array( $t_row['state'], Uich_L10n_Units::VISIBLE, true ) ? (string) $t_row['value'] : '';
			$settled = $t_row && in_array( $t_row['state'], array( 'machine', 'reviewed', 'human' ), true ); // Not waiting for a new translation.
			$made_of = Uich_L10n_Hash::of( (string) $source->post_title ); // The source title a machine slug is made from.
			$old     = $row ? (string) $row['value'] : '';
			$fixed   = $row && '' !== $old && ( 'human' === $row['state'] || ( 'review' === $row['state'] && self::ENGINE_SLUG !== (string) $row['engine'] ) );
			$machine = $row && '' !== $old && ! $fixed && in_array( $row['state'], Uich_L10n_Units::VISIBLE, true ) && self::ENGINE_SLUG === (string) $row['engine'];
			if ( $fixed ) {
				$want = self::slugify( $old, (string) $lang );
			} elseif ( $machine && ( (string) $row['source_hash'] === $made_of || ! $settled || '' === $title ) ) {
				$want = self::slugify( $old, (string) $lang ); // Made from this source title (or its new translation is not there yet): the address stays.
			} else {
				$want = '' === $title ? '' : self::slugify( wp_strip_all_tags( $title ), (string) $lang );
			}
			if ( '' === $want ) {
				return '';
			}
			$slug = self::unique( $want, $source, (string) $lang );
			// A slug made earlier and still current stays; one marked stale (re-translate with new
			// style) is stored again as it is, so it never waits for an engine that never gets it.
			if ( $row && $old === $slug && ( $fixed || ( $machine && 'machine' === $row['state'] && (string) $row['source_hash'] === $made_of ) ) ) {
				return $slug;
			}
			if ( $fixed || ( $row && ! in_array( $row['state'], Uich_L10n_Units::MACHINE_WRITABLE, true ) ) ) {
				// A person's (or a reviewed) slug another post or a reserved word holds: de-duplicated, state kept.
				$table = Uich_L10n_Schema::units_table();
				$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET value = %s WHERE object_type = 'post' AND object_id = %d AND lang = %s AND ukey = 'f:slug'", $slug, (int) $source->ID, (string) $lang ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				Uich_L10n_Units::flush( 'post', (int) $source->ID, (string) $lang );
				self::changed( (int) $source->ID, (string) $lang, $old, $slug );
				return $slug;
			}
			Uich_L10n_Units::put_machine(
				'post',
				(int) $source->ID,
				(string) $lang,
				array(
					'f:slug' => array(
						'value'       => $slug,
						'source_hash' => $made_of,
						'source'      => urldecode( (string) $source->post_name ),
					),
				),
				self::ENGINE_SLUG
			);
			self::changed( (int) $source->ID, (string) $lang, $old, $slug );
			return $slug;
		}

		/**
		 * A slug for a language: accents spelled the way that language writes them without accents
		 * (German "über" is "ueber", Danish "ø" is "oe": remove_accents() with the language's
		 * locale), then sanitize_title(). A slug in a script of its own (Devanagari, Cyrillic) keeps it.
		 *
		 * @param string $text Text or slug.
		 * @param string $lang Language code.
		 * @return string
		 */
		public static function slugify( $text, $lang ) {
			$text   = (string) $text;
			$lang   = Uich_L10n_Languages::language( (string) $lang, false );
			$locale = is_array( $lang ) && isset( $lang['locale'] ) ? (string) $lang['locale'] : '';
			if ( '' !== $locale && preg_match( '/[^\x00-\x7F]/', $text ) ) {
				$text = remove_accents( rawurldecode( $text ), $locale );
			}
			return sanitize_title( $text );
		}

		/**
		 * A stored slug changed (made again, or de-duplicated): the old address
		 * answers with a 301 (`uichemy/l10n/slug_changed`, Uich_L10n_Overlay_Posts::slug_changed()).
		 *
		 * @param int    $id   Post ID.
		 * @param string $lang Language code.
		 * @param string $old  Slug before ('' = none: nothing moves).
		 * @param string $new  Slug now.
		 * @return void
		 */
		private static function changed( $id, $lang, $old, $new ) {
			if ( '' !== (string) $old && (string) $old !== (string) $new ) {
				/** This action is documented in includes/l10n/admin/class-uich-l10n-admin-objects.php */
				do_action( 'uichemy/l10n/slug_changed', (int) $id, (string) $lang, (string) $old, (string) $new );
			}
		}

		/**
		 * Why a person may not give a post this slug in a language (null when
		 * they may): a reserved word (reserved()), or the slug of another post
		 * of the same type and parent, its own or in that language.
		 * The machine path suffixes instead (unique()).
		 *
		 * @param WP_Post $source Post.
		 * @param string  $lang   Language code.
		 * @param string  $slug   Wanted slug.
		 * @return WP_Error|null
		 */
		public static function slug_refusal( WP_Post $source, $lang, $slug ) {
			$slug = sanitize_title( (string) $slug );
			if ( '' === $slug ) {
				return null;
			}
			if ( self::reserved( $slug, $source ) ) {
				return new WP_Error( 'uich_l10n_slug_reserved', __( 'This address is reserved by WordPress or by another part of the site. Choose another one.', 'uichemy' ), array( 'status' => 400 ) );
			}
			if ( self::held( $slug, $source, (string) $lang ) ) {
				return new WP_Error( 'uich_l10n_slug_taken', __( 'Another page already uses this address. Choose another one.', 'uichemy' ), array( 'status' => 400 ) );
			}
			return null;
		}

		/**
		 * Words a slug may never be at any level of a path: feeds, `embed`,
		 * `trackback`, `page`, `comments`, and paging (`2`, `page2`, `comment-page-2`).
		 *
		 * @return string[]
		 */
		private static function reserved_anywhere() {
			global $wp_rewrite;
			$feeds = $wp_rewrite instanceof WP_Rewrite && is_array( $wp_rewrite->feeds ) ? $wp_rewrite->feeds : array( 'feed', 'rdf', 'rss', 'rss2', 'atom' );
			$base  = $wp_rewrite instanceof WP_Rewrite ? array( $wp_rewrite->pagination_base, $wp_rewrite->comments_base ) : array( 'page', 'comments' );
			return array_values( array_unique( array_merge( $feeds, $base, array( 'feed', 'embed', 'trackback', 'page', 'comments' ) ) ) );
		}

		/**
		 * Words a top-level slug may not be (the first path segment after the
		 * language prefix): WordPress paths and bases, the REST prefix, every
		 * language code, and the rewrite and archive slugs of public post types
		 * and taxonomies. Built once per request.
		 *
		 * @return array<string,true>
		 */
		private static function reserved_top() {
			// Built again when a type registers later, or a base translation changes.
			$stamp = count( get_post_types() ) . ':' . count( get_taxonomies() ) . ':' . ( class_exists( 'Uich_L10n_Bases' ) ? Uich_L10n_Bases::signature() : '' );
			if ( null !== self::$top && self::$top_stamp === $stamp ) {
				return self::$top;
			}
			self::$top_stamp = $stamp;
			$words           = self::core_words();
			$words[]         = (string) get_option( 'category_base' );
			$words[]         = (string) get_option( 'tag_base' );
			$words           = array_merge( $words, array( Uich_L10n_Languages::default_code() ), array_keys( Uich_L10n_Languages::secondary( false ) ) );
			if ( class_exists( 'Uich_L10n_Bases' ) ) {
				$words = array_merge( $words, Uich_L10n_Bases::reserved_words() ); // Translated bases of every language.
			}
			foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $obj ) {
				if ( is_array( $obj->rewrite ) && ! empty( $obj->rewrite['slug'] ) ) {
					$words[] = (string) strtok( trim( (string) $obj->rewrite['slug'], '/' ), '/' );
				}
				if ( is_string( $obj->has_archive ) && '' !== $obj->has_archive ) {
					$words[] = (string) strtok( trim( $obj->has_archive, '/' ), '/' );
				}
			}
			foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $tax ) {
				if ( is_array( $tax->rewrite ) && ! empty( $tax->rewrite['slug'] ) ) {
					$words[] = (string) strtok( trim( (string) $tax->rewrite['slug'], '/' ), '/' );
				}
			}
			self::$top = array();
			foreach ( $words as $word ) {
				$word = sanitize_title( (string) $word );
				if ( '' !== $word ) {
					self::$top[ $word ] = true;
				}
			}
			return self::$top;
		}

		/**
		 * WordPress paths and words a first address segment may never be, without the
		 * rewrite bases of post types and taxonomies: the admin, content and REST paths, the
		 * sitemap, robots and favicon files, the search, author, attachment and date words.
		 *
		 * @return string[]
		 */
		public static function core_words() {
			global $wp_rewrite;
			$words   = array( 'wp-admin', 'wp-content', 'wp-includes', 'wp-json', 'wp-login', 'wp-login-php', 'wp-signup-php', 'wp-cron-php', 'xmlrpc-php', 'wp-sitemap', 'wp-sitemap-xml', 'sitemap', 'robots-txt', 'favicon-ico', 'search', 'author', 'attachment', 'type', 'date', 'category', 'tag' );
			$words[] = rest_get_url_prefix();
			if ( $wp_rewrite instanceof WP_Rewrite ) {
				$words = array_merge( $words, array( $wp_rewrite->author_base, $wp_rewrite->search_base ) );
			}
			return $words;
		}

		/**
		 * Whether a segment is one of core_words() (a translated base may not be one, FG).
		 *
		 * @param string $segment Path segment.
		 * @return bool
		 */
		public static function core_word( $segment ) {
			$segment = strtolower( (string) $segment );
			foreach ( self::core_words() as $word ) {
				if ( '' !== (string) $word && sanitize_title( (string) $word ) === $segment ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Whether a segment is a word no address segment may be at any level: a feed, `embed`,
		 * `trackback`, `page`, `comments`, or paging (`2`, `page2`, `comment-page-2`).
		 *
		 * @param string $segment Path segment.
		 * @return bool
		 */
		public static function anywhere_word( $segment ) {
			$segment = strtolower( (string) $segment );
			return in_array( $segment, self::reserved_anywhere(), true ) || (bool) preg_match( '/^(?:page)?\d+$|^comment-page-\d+$/', $segment );
		}

		/**
		 * Whether a path segment is a top-level reserved word (a rewrite or
		 * archive base, a WordPress path, a language code): reserved_top().
		 *
		 * @param string $segment Path segment (sanitised).
		 * @return bool
		 */
		public static function is_base( $segment ) {
			return isset( self::reserved_top()[ strtolower( (string) $segment ) ] );
		}

		/**
		 * The `reserved_top()` result of this request (null until built).
		 *
		 * @var array<string,true>|null
		 */
		private static $top = null;

		/**
		 * Post type and taxonomy counts reserved_top() was built with.
		 *
		 * @var string
		 */
		private static $top_stamp = '';

		/**
		 * Whether a slug is a reserved word for this post: one of
		 * reserved_anywhere(), or, when the post's address is one segment (a
		 * top-level page, a post under /%postname%/), one of reserved_top(). A
		 * word the post already holds as its own slug is its own (the shop page
		 * named "shop").
		 *
		 * @param string  $slug   Slug (sanitised).
		 * @param WP_Post $source Post.
		 * @return bool
		 */
		public static function reserved( $slug, WP_Post $source ) {
			$slug = strtolower( (string) $slug );
			if ( '' === $slug || urldecode( (string) $source->post_name ) === urldecode( $slug ) ) {
				return false;
			}
			if ( in_array( $slug, self::reserved_anywhere(), true ) || preg_match( '/^(?:page)?\d+$|^comment-page-\d+$/', $slug ) ) {
				return true;
			}
			return self::top_level( $source ) && isset( self::reserved_top()[ $slug ] );
		}

		/**
		 * Whether a post's address is a single path segment (its own slug right
		 * after the home URL, in the default language).
		 *
		 * @param WP_Post $source Post.
		 * @return bool
		 */
		private static function top_level( WP_Post $source ) {
			if ( is_post_type_hierarchical( $source->post_type ) && (int) $source->post_parent > 0 ) {
				return false;
			}
			$memo = (int) $source->ID . ':' . $source->post_type . ':' . (int) $source->post_parent;
			if ( ! isset( self::$tops[ $memo ] ) ) {
				self::$tops[ $memo ] = self::one_segment( $source );
			}
			return self::$tops[ $memo ];
		}

		/**
		 * The `top_level()` verdicts of this request: "id:type:parent" => bool.
		 *
		 * @var array<string,bool>
		 */
		private static $tops = array();

		/**
		 * Whether a post's default-language address is one path segment.
		 *
		 * @param WP_Post $source Post.
		 * @return bool
		 */
		private static function one_segment( WP_Post $source ) {
			$url  = class_exists( 'Uich_L10n_Links_Filter' ) ? (string) Uich_L10n_Links_Filter::permalink_in( (int) $source->ID, Uich_L10n_Languages::default_code() ) : (string) get_permalink( $source );
			$path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
			$home = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
			if ( '' !== $home && 0 === strpos( $path, $home ) ) {
				$path = trim( (string) substr( $path, strlen( $home ) ), '/' );
			}
			return '' === $path || false === strpos( $path, '/' ) || (string) wp_parse_url( $url, PHP_URL_QUERY ) !== '';
		}

		/**
		 * A slug made unique in a language: another live post of the same type
		 * (same parent for hierarchical types) holding it as its own slug or as
		 * its slug unit in that language gets it first, and a reserved word is
		 * never taken (reserved()); -2, -3… otherwise.
		 *
		 * @param string  $slug   Wanted slug (sanitised).
		 * @param WP_Post $source Post that wants it.
		 * @param string  $lang   Language code.
		 * @return string
		 */
		public static function unique( $slug, WP_Post $source, $lang ) {
			$try = $slug;
			for ( $n = 2; $n < 100 && ( self::reserved( $try, $source ) || self::held( $try, $source, $lang ) ); $n++ ) {
				$try = $slug . '-' . $n;
			}
			return $try;
		}

		/**
		 * Option set once the stored slugs were checked for clashes.
		 */
		const REPAIRED = 'uich_l10n_slugs_repaired';

		/**
		 * Once per site, on a back-end request: stored slugs that a later rule
		 * refuses (a post holding a top-level page's slug in a language, a reserved
		 * word, a sibling's slug) are made unique as the pipeline would (ensure_slug():
		 * state kept, `-2`…, the old address 301s). Two queries find them; only the
		 * clashing rows cost more.
		 *
		 * @return int Slugs changed.
		 */
		public static function maybe_repair_slugs() {
			if ( get_option( self::REPAIRED ) || ! Uich_L10n_Schema::current() ) {
				return 0;
			}
			update_option( self::REPAIRED, '1', true );
			return self::repair_slugs();
		}

		/**
		 * Body of `repair_slugs()` (tests call it directly).
		 *
		 * @return int Slugs changed.
		 */
		public static function repair_slugs() {
			global $wpdb;
			$table  = Uich_L10n_Schema::units_table();
			$states = implode( ',', array_fill( 0, count( Uich_L10n_Units::VISIBLE ), '%s' ) );
			$rows   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT u.object_id, u.lang, u.value, p.post_type, p.post_parent, p.post_name FROM {$table} u INNER JOIN {$wpdb->posts} p ON ( p.ID = u.object_id ) WHERE u.object_type = 'post' AND u.ukey = 'f:slug' AND u.state IN ({$states}) AND p.post_status NOT IN ('trash','auto-draft','inherit')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					Uich_L10n_Units::VISIBLE
				),
				ARRAY_A
			);
			if ( ! $rows ) {
				return 0;
			}
			$values = array();
			foreach ( $rows as $row ) {
				$values[ sanitize_title_for_query( (string) $row['value'] ) ] = true;
			}
			$in    = implode( ',', array_fill( 0, count( $values ), '%s' ) );
			$names = array(); // Posts whose own slug is one of the stored slugs: "type|parent|name" => IDs.
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type, post_parent, post_name FROM {$wpdb->posts} WHERE post_name IN ({$in}) AND post_status NOT IN ('trash','auto-draft','inherit')", array_keys( $values ) ), ARRAY_A ) as $p ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$names[ self::slot( (string) $p['post_type'], (int) $p['post_parent'], (string) $p['post_name'] ) ][] = (int) $p['ID'];
			}
			$held = array(); // "lang|slot" => IDs holding it as their slug unit.
			foreach ( $rows as $row ) {
				$held[ $row['lang'] . '|' . self::slot( (string) $row['post_type'], (int) $row['post_parent'], sanitize_title_for_query( (string) $row['value'] ) ) ][] = (int) $row['object_id'];
			}
			// Posts before pages (a page keeps a top-level address the router gives it first), newest first.
			usort(
				$rows,
				function ( $a, $b ) {
					$pa = 'page' === $a['post_type'] ? 1 : 0;
					$pb = 'page' === $b['post_type'] ? 1 : 0;
					return $pa === $pb ? (int) $b['object_id'] - (int) $a['object_id'] : $pa - $pb;
				}
			);
			$changed = 0;
			foreach ( $rows as $row ) {
				$post = get_post( (int) $row['object_id'] );
				if ( ! $post instanceof WP_Post ) {
					continue;
				}
				$slug  = sanitize_title_for_query( (string) $row['value'] );
				$clash = self::reserved( sanitize_title( (string) $row['value'] ), $post );
				$slots = array( self::slot( $post->post_type, (int) $post->post_parent, $slug ) );
				foreach ( self::top_peers( $post ) as $type ) {
					$slots[] = self::slot( $type, 0, $slug );
				}
				foreach ( $slots as $slot ) {
					$others = array_diff( array_merge( isset( $names[ $slot ] ) ? $names[ $slot ] : array(), isset( $held[ $row['lang'] . '|' . $slot ] ) ? $held[ $row['lang'] . '|' . $slot ] : array() ), array( (int) $post->ID ) );
					$clash  = $clash || (bool) $others;
				}
				if ( ! $clash ) {
					continue;
				}
				$now = self::ensure_slug( $post, (string) $row['lang'] );
				if ( '' !== $now && $now !== $slug ) {
					++$changed;
					foreach ( $held as $k => $ids ) {
						$held[ $k ] = array_values( array_diff( $ids, array( (int) $post->ID ) ) ); // It holds its new slug now.
					}
				}
			}
			return $changed;
		}

		/**
		 * A slug's place: type, parent (hierarchical types) and slug.
		 *
		 * @param string $type   Post type.
		 * @param int    $parent Parent ID.
		 * @param string $slug   Slug.
		 * @return string
		 */
		private static function slot( $type, $parent, $slug ) {
			return $type . '|' . ( is_post_type_hierarchical( $type ) ? (int) $parent : 0 ) . '|' . $slug;
		}

		/**
		 * The other translated post types whose addresses share a top-level
		 * post's single path segment: pages at the top, and posts when the
		 * permalink structure is `/%postname%/` (none when $source is not top-level).
		 *
		 * @param WP_Post $source Post.
		 * @return string[]
		 */
		public static function top_peers( WP_Post $source ) {
			if ( ! self::top_level( $source ) ) {
				return array();
			}
			$out = array();
			foreach ( Uich_L10n_Languages::post_types() as $type ) {
				if ( $type === $source->post_type ) {
					continue;
				}
				if ( 'page' === $type || ( 'post' === $type && '%postname%' === trim( (string) get_option( 'permalink_structure' ), '/' ) ) ) {
					$out[] = $type;
				}
			}
			return $out;
		}

		/**
		 * Whether another live post of the same type (and parent) holds a slug in a language.
		 *
		 * @param string  $slug   Slug.
		 * @param WP_Post $source Post that wants it.
		 * @param string  $lang   Language code.
		 * @return bool
		 */
		private static function held( $slug, WP_Post $source, $lang ) {
			global $wpdb;
			$parent = is_post_type_hierarchical( $source->post_type ) ? $wpdb->prepare( ' AND p.post_parent = %d', (int) $source->post_parent ) : '';
			$live   = $wpdb->prepare( "( p.post_type = %s{$parent}", $source->post_type ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			// An address of one segment shares the language's top level with the other types
			// there (top-level pages; posts under /%postname%/): the router resolves a page
			// first, so a post holding a page's slug would be unreachable.
			foreach ( self::top_peers( $source ) as $type ) {
				$live .= $wpdb->prepare( ' OR ( p.post_type = %s', $type ) . ( is_post_type_hierarchical( $type ) ? ' AND p.post_parent = 0 )' : ' )' );
			}
			$live   .= $wpdb->prepare( " ) AND p.ID <> %d AND p.post_status NOT IN ('trash','auto-draft','inherit')", (int) $source->ID ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$encoded = sanitize_title_for_query( $slug );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $live is prepared.
			if ( $wpdb->get_var( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_name = %s AND {$live} LIMIT 1", $encoded ) ) ) {
				return true;
			}
			$table  = Uich_L10n_Schema::units_table();
			$states = implode( ',', array_fill( 0, count( Uich_L10n_Units::VISIBLE ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $live is prepared.
			return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT s.object_id FROM {$table} s INNER JOIN {$wpdb->posts} p ON ( p.ID = s.object_id ) WHERE s.object_type = 'post' AND s.lang = %s AND s.ukey = 'f:slug' AND s.state IN ({$states}) AND s.value IN (%s, %s) AND {$live} LIMIT 1", array_merge( array( (string) $lang ), Uich_L10n_Units::VISIBLE, array( $slug, $encoded ) ) ) );
		}
	}
}
