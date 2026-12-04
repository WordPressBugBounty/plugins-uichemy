<?php
/**
 * UiChemy Multilingual: page caches learn which language addresses changed
 * (one page for every language).
 *
 * A translation save changes a page in one language without any core post
 * hook firing (the post itself is not saved), so a page cache keeps serving
 * the old French page. Every place that changes what a language shows fires
 * `uichemy/l10n/strings_translated` ( $lang, $paths, $urls ); this class
 * listens to it and asks the page-cache plugins that are present to drop
 * exactly those addresses, in that language only:
 *   - the addresses the hook lists (the page, and its address before a slug edit);
 *   - for every post whose units changed in that language during this request
 *     (`uichemy/l10n/units_changed`), the pages that show its title there: the
 *     language's home, the posts page (posts), the post's term archives and its
 *     post type's archive.
 *
 * Only addresses of that language are purged (an unprefixed address, e.g. a
 * page an exclusion rule keeps untranslated, belongs to the default language).
 *
 * Every object type: pages announce their own addresses (page
 * writer, live editor, Translations route, trash). This class announces the
 * others when a person saves or resets one of their texts
 * (`uichemy/l10n/human_saved`, `uichemy/l10n/unit_reset`), when translation
 * memory gives that text to other objects (`uichemy/l10n/memory_adopted`), or
 * a product is trashed or restored:
 *   - a product (any public post type translated as one object): its address,
 *     the language's home, its post type's archive (the shop) and its term
 *     archives (categories, tags, attribute archives); a variation: its product;
 *   - any translated post (pages and posts too) going to the trash, becoming
 *     published (restored from the trash, draft or scheduled -> publish, a new
 *     post) or leaving `publish` (to draft, pending, private or future): in every
 *     secondary language, its address, the language's home, the posts page, its
 *     post type's archive and its term archives, the same set a save purges.
 *     One `transition_post_status` handler for both directions; the trash
 *     keeps its own hooks (transition() leaves it to them);
 *   - a post that becomes live, or stops being live, in a language (its first
 *     translation, a live switch, an exclusion): its address in every other
 *     language too, the default one included, as their hreflang links and
 *     switchers list it (watch_live() / live_changed());
 *   - a term: its archive, the language's home and the pages of the posts that
 *     use it (up to TERM_POSTS; more: the whole language, below);
 *   - site texts (options, labels, menus, safety-net strings), templates,
 *     global widgets, media and any object without an address of its own: the
 *     whole language, with each page cache's widest purge that keeps to one
 *     language, else its purge-all (purge_language()).
 *
 * Purge calls (each only when the plugin is loaded):
 *   - WP Super Cache: wpsc_delete_url_cache() per address (verified on 3.1.5);
 *     a whole language: prune_super_cache() on the language's folder only;
 *   - W3 Total Cache: w3tc_flush_url(); a whole language: w3tc_flush_all(),
 *     its widest API flush (every language: it has no purge by address prefix);
 *   - LiteSpeed Cache: the `litespeed_purge_url` action; a whole language: the
 *     `litespeed_purge_all` action (every language);
 *   - WP Rocket: rocket_clean_files(); a whole language: rocket_clean_domain()
 *     (every language);
 *   - WP Fastest Cache: a whole language only, the `wpfc_clear_all_cache`
 *     action (every language). It purges single pages by post ID (the
 *     default-language address), so an address is not purged there.
 * The Cloudflare plugin has no URL purge function: not called (documented
 * limit). UiChemy's own page cache listens to the hooks below
 * (Uich_L10n_Compat_Page_Cache); anything else can listen to `uichemy/l10n/purge_url` ( $url,
 * $lang ), fired once per address, and `uichemy/l10n/purge_language` ( $lang ),
 * fired when the whole language changed.
 *
 * Yoast SEO and Rank Math keep a cached sitemap index, which lists the
 * language sitemaps with their lastmod (Uich_L10n_Sitemaps): it is
 * invalidated on the same hook and when the module's settings change.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Compat_Cache' ) ) {

	/**
	 * Page-cache bridge.
	 */
	final class Uich_L10n_Compat_Cache {

		/**
		 * Posts whose units changed during this request: lang => { id => true }.
		 *
		 * @var array<string,array<int,bool>>
		 */
		private static $changed = array();

		/**
		 * Addresses already purged during this request: "lang url" => true.
		 *
		 * @var array<string,bool>
		 */
		private static $done = array();

		/**
		 * Addresses purged during this request, in order (tests, diagnostics).
		 *
		 * @var string[]
		 */
		public static $purged = array();

		/**
		 * Languages purged as a whole during this request (tests, diagnostics): lang => true.
		 *
		 * @var array<string,bool>
		 */
		public static $languages = array();

		/**
		 * A term used by more posts than this purges its whole language instead of each page.
		 */
		const TERM_POSTS = 50;

		/**
		 * Addresses of posts about to go to the trash: post ID => lang => URL[].
		 *
		 * @var array<int,array<string,string[]>>
		 */
		private static $trashing = array();

		/**
		 * A post's state in a language before a change: post ID => lang => array( live, address ).
		 *
		 * @var array<int,array<string,array>>
		 */
		private static $live_was = array();

		/**
		 * Addresses of published posts about to leave `publish` (not for the trash):
		 * post ID => lang => URL[] (pre_post_update(), announced by transition()).
		 *
		 * @var array<int,array<string,string[]>>
		 */
		private static $leaving = array();

		/**
		 * Posts that became published in this request, announced once their terms
		 * are saved (wp_after_insert_post, or shutdown): post ID => true.
		 *
		 * @var array<int,bool>
		 */
		private static $publishing = array();

		/**
		 * Whether the whole site was purged in this request.
		 *
		 * @var bool
		 */
		private static $all_done = false;

		/**
		 * Addresses to purge with the next announcement of their language (the
		 * address a post had before a change moved it): lang => URL[].
		 *
		 * @var array<string,string[]>
		 */
		private static $pending = array();

		/**
		 * Pages that run a post loop (memo for this request), null until read.
		 *
		 * @var int[]|null
		 */
		private static $loop_pages = null;

		/**
		 * More loop pages than this purge the whole language instead.
		 */
		const LOOP_PAGES = 30;

		/**
		 * Hook in (every request: the live editor saves over REST, the pipeline runs from cron and CLI).
		 *
		 * @return void
		 */
		public static function init() {
			add_action( 'uichemy/l10n/units_changed', array( __CLASS__, 'remember' ), 10, 3 );
			add_action( 'uichemy/l10n/strings_translated', array( __CLASS__, 'purge' ), 20, 3 );
			add_action( 'uichemy/l10n/human_saved', array( __CLASS__, 'object_changed' ), 30, 3 );
			add_action( 'uichemy/l10n/unit_reset', array( __CLASS__, 'object_changed' ), 30, 3 );
			add_action( 'uichemy/l10n/memory_adopted', array( __CLASS__, 'memory_adopted' ), 30, 2 );
			add_action( 'wp_trash_post', array( __CLASS__, 'before_trash' ), 10, 1 );
			add_action( 'trashed_post', array( __CLASS__, 'trashed' ), 20, 1 );
			add_action( 'untrashed_post', array( __CLASS__, 'untrashed' ), 20, 1 );
			add_action( 'pre_post_update', array( __CLASS__, 'pre_post_update' ), 10, 2 );
			add_action( 'transition_post_status', array( __CLASS__, 'transition' ), 20, 3 );
			add_action( 'wp_after_insert_post', array( __CLASS__, 'after_insert' ), 20, 1 );
			add_action( 'shutdown', array( __CLASS__, 'flush_publishing' ), 5 );
			if ( class_exists( 'Uich_L10n_Core' ) ) {
				add_action( 'update_option_' . Uich_L10n_Core::OPTION, array( __CLASS__, 'settings_changed' ), 10, 2 );
			}
			// A template's source text or design changed: every page in every language may show it.
			add_action( 'wp_after_insert_post', array( __CLASS__, 'template_saved' ), 21, 1 );
			add_action( 'trashed_post', array( __CLASS__, 'template_saved' ), 21, 1 );
			add_action( 'untrashed_post', array( __CLASS__, 'template_saved' ), 21, 1 );
			// WooCommerce price and stock changes: no text changes, so nothing else announces them.
			add_action( 'woocommerce_update_product', array( __CLASS__, 'product_changed' ), 20, 1 );
			add_action( 'woocommerce_update_product_variation', array( __CLASS__, 'product_changed' ), 20, 1 );
			add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'product_changed' ), 20, 1 );
			add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'product_changed' ), 20, 1 );
			add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'product_changed' ), 20, 1 );
			add_action( 'woocommerce_variation_set_stock_status', array( __CLASS__, 'product_changed' ), 20, 1 );
			// A translated address changed: the other languages list it in hreflang and switchers.
			add_action( 'uichemy/l10n/slug_changed', array( __CLASS__, 'slug_changed' ), 20, 2 );
		}

		/**
		 * `uichemy/l10n/units_changed`: remember the post.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code ('' = every language).
		 * @return void
		 */
		public static function remember( $type, $id = 0, $lang = '' ) {
			if ( 'post' !== $type || (int) $id <= 0 ) {
				return;
			}
			$langs = '' === (string) $lang ? array_keys( Uich_L10n_Languages::secondary() ) : array( (string) $lang );
			foreach ( $langs as $code ) {
				self::$changed[ $code ][ (int) $id ] = true;
			}
		}

		/**
		 * `uichemy/l10n/strings_translated`: purge the language's addresses.
		 *
		 * @param string   $lang  Language code.
		 * @param string[] $paths Paths (unused: the URLs carry them).
		 * @param string[] $urls  Absolute URLs.
		 * @return string[] The addresses purged now.
		 */
		public static function purge( $lang, $paths = array(), $urls = array() ) {
			$lang = (string) $lang;
			if ( ! Uich_L10n_Languages::is_secondary( $lang ) ) {
				return array();
			}
			$all   = array_values( array_filter( array_map( 'strval', (array) $urls ), 'strlen' ) );
			$whole = false;
			if ( ! empty( self::$pending[ $lang ] ) ) {
				$all = array_merge( $all, self::$pending[ $lang ] );
				unset( self::$pending[ $lang ] );
			}
			if ( ! empty( self::$changed[ $lang ] ) ) {
				foreach ( array_keys( self::$changed[ $lang ] ) as $id ) {
					$whole = $whole || self::shown_elsewhere( (int) $id );
					$all   = array_merge( $all, self::related( $id, $lang ) );
				}
				unset( self::$changed[ $lang ] );
			}
			if ( $whole ) {
				// A template or global widget changed in this language: every page of it may show it.
				self::purge_language( $lang );
			}
			$host = wp_parse_url( home_url(), PHP_URL_HOST );
			$out  = array();
			foreach ( array_unique( $all ) as $url ) {
				if ( wp_parse_url( $url, PHP_URL_HOST ) === $host && ! isset( self::$done[ $lang . ' ' . $url ] ) && Uich_L10n_Links_Filter::lang_of_url( $url ) === $lang ) {
					$out[] = $url;
				}
			}
			/**
			 * Filters the addresses of one language purged from page caches.
			 *
			 * @param string[] $out  Absolute URLs.
			 * @param string   $lang Language code.
			 */
			$out = array_values( array_unique( (array) apply_filters( 'uichemy/l10n/purge_urls', $out, $lang ) ) );
			foreach ( $out as $url ) {
				self::$done[ $lang . ' ' . $url ] = true;
				self::$purged[]                   = $url;
				self::purge_url( (string) $url, $lang );
			}
			self::sitemap_index_changed();
			return $out;
		}

		/**
		 * The pages that show a post's title in a language besides its own page:
		 * the language's home, the posts page (posts), its term archives and its
		 * post type's archive.
		 *
		 * @param int    $id   Post ID.
		 * @param string $lang Language code.
		 * @return string[]
		 */
		public static function related( $id, $lang ) {
			$post = get_post( (int) $id );
			if ( $post instanceof WP_Post && 'product_variation' === $post->post_type && $post->post_parent ) {
				$post = get_post( (int) $post->post_parent ); // A variation shows on its product's page.
			}
			if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || ! is_post_type_viewable( $post->post_type ) ) {
				return array();
			}
			$out = array();
			Uich_L10n_Context::push( $lang );
			try {
				$out[] = home_url( '/' );
				if ( 'post' === $post->post_type ) {
					$blog = (int) get_option( 'page_for_posts' );
					if ( $blog > 0 && 'page' === get_option( 'show_on_front' ) ) {
						$out[] = (string) get_permalink( $blog );
					}
				}
				$archive = get_post_type_archive_link( $post->post_type );
				if ( is_string( $archive ) && '' !== $archive ) {
					$out[] = $archive;
				}
				$out = array_merge( $out, self::term_links( $post ) );
			} finally {
				Uich_L10n_Context::pop();
			}
			// Ordinary pages that run a post loop list it too.
			$loops = self::loop_pages();
			if ( null === $loops ) {
				self::purge_language( $lang );
			} else {
				foreach ( $loops as $page_id ) {
					if ( (int) $page_id !== (int) $post->ID ) {
						$out[] = (string) Uich_L10n_Links_Filter::permalink_in( (int) $page_id, $lang );
					}
				}
			}
			return array_values( array_unique( array_filter( $out, 'strlen' ) ) );
		}

		/**
		 * The archive addresses of a post's terms in its public, viewable taxonomies, in the
		 * current language context (related()).
		 *
		 * @param WP_Post $post Post.
		 * @return string[]
		 */
		private static function term_links( WP_Post $post ) {
			$out = array();
			foreach ( get_object_taxonomies( $post->post_type, 'objects' ) as $tax ) {
				if ( empty( $tax->public ) || ! is_taxonomy_viewable( $tax ) ) {
					continue;
				}
				$terms = get_the_terms( $post, $tax->name );
				foreach ( is_array( $terms ) ? $terms : array() as $term ) {
					$link = get_term_link( $term );
					if ( is_string( $link ) ) {
						$out[] = $link;
					}
				}
			}
			return $out;
		}

		/**
		 * Remember addresses to purge with the next announcement of a language
		 * (one purge per language, the addresses of before and after a change
		 * together). flush_pending() announces what no announcement took.
		 *
		 * @param string   $lang Language code.
		 * @param string[] $urls Absolute URLs.
		 * @return void
		 */
		public static function add_pending( $lang, array $urls ) {
			$urls = array_values( array_filter( array_map( 'strval', $urls ), 'strlen' ) );
			if ( $urls ) {
				self::$pending[ (string) $lang ] = array_merge( isset( self::$pending[ (string) $lang ] ) ? self::$pending[ (string) $lang ] : array(), $urls );
			}
		}

		/**
		 * Announce the pending addresses no announcement took.
		 *
		 * @return void
		 */
		public static function flush_pending() {
			$pending       = self::$pending;
			self::$pending = array();
			foreach ( $pending as $lang => $urls ) {
				self::announce( (string) $lang, $urls );
			}
		}

		/**
		 * Published pages that run a post loop: a Composer page or widget with a
		 * Twig `for` loop, or a core Query Loop block. Null when there are more than
		 * LOOP_PAGES (the caller purges the whole language). Read once per request,
		 * only on a change, never on a page view.
		 *
		 * @return int[]|null
		 */
		public static function loop_pages() {
			global $wpdb;
			if ( null !== self::$loop_pages ) {
				return -1 === self::$loop_pages ? null : self::$loop_pages;
			}
			$like_twig  = '%' . $wpdb->esc_like( '{% for ' ) . '%';
			$like_query = '%' . $wpdb->esc_like( '<!-- wp:query ' ) . '%';
			$limit      = self::LOOP_PAGES + 1;
			$ids        = array_map(
				'intval',
				array_merge(
					(array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						$wpdb->prepare(
							"SELECT DISTINCT m.post_id FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key IN ('_uichemy_content', '_elementor_data') AND m.meta_value LIKE %s AND p.post_status = 'publish' AND p.post_type NOT IN ('revision', 'uichemy_template') LIMIT %d",
							$like_twig,
							$limit
						)
					),
					(array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						$wpdb->prepare(
							"SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('page', 'post') AND post_content LIKE %s LIMIT %d",
							$like_query,
							$limit
						)
					)
				)
			);
			$ids = array_values( array_unique( $ids ) );
			/**
			 * Filters the pages purged with a post's archives because they run a loop.
			 *
			 * @param int[] $ids Post IDs.
			 */
			$ids = array_values( array_unique( array_map( 'intval', (array) apply_filters( 'uichemy/l10n/loop_pages', $ids ) ) ) );
			if ( count( $ids ) > self::LOOP_PAGES ) {
				self::$loop_pages = -1;
				return null;
			}
			self::$loop_pages = $ids;
			return $ids;
		}

		/**
		 * Whether a post is shown inside other pages rather than at an address of
		 * its own: a Theme Builder template, a global widget, a pattern, a menu item
		 * (any type that is not viewable), media excepted.
		 *
		 * @param int $id Post ID.
		 * @return bool
		 */
		private static function shown_elsewhere( $id ) {
			$post = get_post( (int) $id );
			if ( ! $post instanceof WP_Post || Uich_L10n_Languages::MEDIA_TYPE === $post->post_type || 'product_variation' === $post->post_type ) {
				return false;
			}
			return Uich_L10n_Languages::is_global_widget( $post ) || self::is_template( $post ) || ! is_post_type_viewable( $post->post_type );
		}

		/**
		 * `uichemy/l10n/human_saved` / `uichemy/l10n/unit_reset`: a person changed
		 * (or reset) one text of an object in a language. Pages announce
		 * themselves (Uich_L10n_Overlay_Posts::purge(), the page writer); every
		 * other object is announced here.
		 *
		 * @param string $type Object type: post | term | option | string.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code.
		 * @return void
		 */
		public static function object_changed( $type, $id = 0, $lang = '' ) {
			$lang = (string) $lang;
			if ( ! Uich_L10n_Languages::is_secondary( $lang ) ) {
				return;
			}
			$target = self::targets( (string) $type, (int) $id, $lang );
			if ( $target['all'] ) {
				self::purge_language( $lang );
				return;
			}
			self::announce( $lang, $target['urls'] );
		}

		/**
		 * `uichemy/l10n/memory_adopted`: a person's text was given to other objects
		 * (pages among them are announced by the pipeline, Uich_L10n_Sync::on_memory_adopted()).
		 *
		 * @param array[] $objects { type, id, lang }.
		 * @param string  $lang    Language code.
		 * @return void
		 */
		public static function memory_adopted( $objects, $lang = '' ) {
			foreach ( (array) $objects as $obj ) {
				if ( is_array( $obj ) && isset( $obj['type'], $obj['id'] ) ) {
					self::object_changed( (string) $obj['type'], (int) $obj['id'], isset( $obj['lang'] ) ? (string) $obj['lang'] : (string) $lang );
				}
			}
		}

		/**
		 * What an object's change in a language touches: its addresses there, or
		 * the whole language.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code.
		 * @return array { urls: string[], all: bool }
		 */
		public static function targets( $type, $id, $lang ) {
			$none = array(
				'urls' => array(),
				'all'  => false,
			);
			$all  = array(
				'urls' => array(),
				'all'  => true,
			);
			if ( 'post' === $type ) {
				$post = get_post( (int) $id );
				if ( ! $post instanceof WP_Post ) {
					return $none;
				}
				if ( Uich_L10n_Languages::is_global_widget( $post ) || self::shown_elsewhere( (int) $post->ID ) ) {
					return $all; // Shown inside other pages (templates, global widgets), which are not listed anywhere.
				}
				if ( class_exists( 'Uich_L10n_Overlay_Posts' ) && Uich_L10n_Overlay_Posts::is_overlay( $post ) ) {
					return $none; // A page announces itself.
				}
				$shown = 'product_variation' === $post->post_type && $post->post_parent ? get_post( (int) $post->post_parent ) : $post;
				if ( ! $shown instanceof WP_Post || Uich_L10n_Languages::MEDIA_TYPE === $shown->post_type || ! is_post_type_viewable( $shown->post_type ) ) {
					return $all; // Templates, menu items, patterns, media: shown on pages nobody listed.
				}
				if ( 'publish' !== $shown->post_status ) {
					return $none; // Not on any page yet.
				}
				return array(
					'urls' => array_merge( array( Uich_L10n_Links_Filter::permalink_in( (int) $shown->ID, $lang ) ), self::related( (int) $shown->ID, $lang ) ),
					'all'  => false,
				);
			}
			if ( 'term' === $type ) {
				$term = get_term( (int) $id );
				if ( ! $term instanceof WP_Term ) {
					return $none;
				}
				$posts = self::term_posts( $term );
				if ( null === $posts || 'nav_menu' === $term->taxonomy ) {
					return $all;
				}
				$urls = array();
				Uich_L10n_Context::push( $lang );
				try {
					$urls[] = home_url( '/' );
					if ( is_taxonomy_viewable( $term->taxonomy ) ) {
						$link = get_term_link( $term );
						if ( is_string( $link ) ) {
							$urls[] = $link;
						}
					}
				} finally {
					Uich_L10n_Context::pop();
				}
				foreach ( $posts as $post_id ) {
					$urls[] = Uich_L10n_Links_Filter::permalink_in( (int) $post_id, $lang );
				}
				return array(
					'urls' => $urls,
					'all'  => false,
				);
			}
			return $all; // Options, labels, menus, safety-net strings: site-wide texts.
		}

		/**
		 * Published posts of public types that use a term (they print its name),
		 * null when more than TERM_POSTS do. One query.
		 *
		 * @param WP_Term $term Term.
		 * @return int[]|null
		 */
		private static function term_posts( WP_Term $term ) {
			global $wpdb;
			$types = array_values( get_post_types( array( 'public' => true ) ) );
			if ( ! $types ) {
				return array();
			}
			$in  = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id WHERE tr.term_taxonomy_id = %d AND p.post_status = 'publish' AND p.post_type IN ({$in}) LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One %s per post type.
					array_merge( array( (int) $term->term_taxonomy_id ), $types, array( self::TERM_POSTS + 1 ) )
				)
			);
			$ids = array_map( 'intval', (array) $ids );
			return count( $ids ) > self::TERM_POSTS ? null : $ids;
		}

		/**
		 * Fire `uichemy/l10n/strings_translated` for some addresses of a language
		 * (the listeners, this class's purge() included, drop them).
		 *
		 * @param string   $lang Language code.
		 * @param string[] $urls Absolute URLs.
		 * @return string[] The addresses announced.
		 */
		public static function announce( $lang, array $urls ) {
			$urls = array_values( array_unique( array_filter( array_map( 'strval', $urls ), 'strlen' ) ) );
			if ( ! $urls ) {
				return array();
			}
			$paths = array();
			foreach ( $urls as $url ) {
				$paths[] = (string) wp_parse_url( $url, PHP_URL_PATH );
			}
			/** This action is documented in includes/l10n/pipeline/class-uich-l10n-queue.php */
			do_action( 'uichemy/l10n/strings_translated', (string) $lang, $paths, $urls );
			return $urls;
		}

		/**
		 * A text every page of a language may show changed: drop that whole
		 * language from the page caches (once per request). Plugins that can
		 * purge one language's folder do (WP Super Cache); the others purge
		 * their whole page cache, every language (see the class comment).
		 *
		 * @param string $lang Language code.
		 * @return bool Whether it ran now.
		 */
		public static function purge_language( $lang ) {
			$lang = (string) $lang;
			if ( ! Uich_L10n_Languages::is_secondary( $lang ) || isset( self::$languages[ $lang ] ) ) {
				return false;
			}
			self::$languages[ $lang ] = true;
			Uich_L10n_Context::push( $lang );
			try {
				$home = home_url( '/' );
			} finally {
				Uich_L10n_Context::pop();
			}
			self::announce( $lang, array( $home ) ); // Listeners of the page hook drop the language's home at least.
			if ( function_exists( 'prune_super_cache' ) && function_exists( 'get_supercache_dir' ) ) {
				$folder = trim( (string) str_replace( (string) get_option( 'home' ), '', $home ), '/' );
				if ( '' !== $folder && Uich_L10n_Links_Filter::lang_of_url( $home ) === $lang ) {
					prune_super_cache( untrailingslashit( get_supercache_dir() ) . '/' . $folder, true );
				}
			}
			self::w3tc_flush_page_cache();
			if ( has_action( 'litespeed_purge_all' ) ) {
				do_action( 'litespeed_purge_all' );
			}
			if ( function_exists( 'rocket_clean_domain' ) ) {
				rocket_clean_domain();
			}
			if ( has_action( 'wpfc_clear_all_cache' ) ) {
				do_action( 'wpfc_clear_all_cache' );
			}
			/**
			 * Fires when every page of a language may have changed (a site text, a
			 * menu, a template): a page cache drops that language's pages.
			 *
			 * @param string $lang Language code.
			 */
			do_action( 'uichemy/l10n/purge_language', $lang );
			self::sitemap_index_changed();
			return true;
		}

		/**
		 * `wp_trash_post` (before the status changes): a post's addresses in each
		 * language and the pages that list it, announced by trashed() (its address
		 * is `?p=ID` once trashed).
		 *
		 * @param int $post_id Post ID.
		 * @return void
		 */
		public static function before_trash( $post_id ) {
			$post_id = (int) $post_id;
			if ( ! self::trash_watched( $post_id ) ) {
				return;
			}
			self::$trashing[ $post_id ] = array();
			foreach ( array_keys( Uich_L10n_Languages::secondary() ) as $lang ) {
				self::$trashing[ $post_id ][ (string) $lang ] = self::post_urls( $post_id, (string) $lang );
			}
		}

		/**
		 * A published post's address in a language and the pages that list it there
		 * (related()); a variation: its product's. [] for a post not published.
		 *
		 * @param int    $post_id Post ID.
		 * @param string $lang    Language code.
		 * @return string[]
		 */
		public static function post_urls( $post_id, $lang ) {
			$post  = get_post( (int) $post_id );
			$shown = $post instanceof WP_Post && 'product_variation' === $post->post_type && $post->post_parent ? get_post( (int) $post->post_parent ) : $post;
			if ( ! $shown instanceof WP_Post || 'publish' !== $shown->post_status ) {
				return array();
			}
			return array_values( array_unique( array_filter( array_merge( array( (string) Uich_L10n_Links_Filter::permalink_in( (int) $shown->ID, (string) $lang ) ), self::related( (int) $shown->ID, (string) $lang ) ), 'strlen' ) ) );
		}

		/**
		 * `pre_post_update`: a published post is about to leave `publish` (draft,
		 * pending, private, future): its addresses while still published, for
		 * transition() (afterwards its address is `?p=ID` and it is on no list). The
		 * trash has its own hooks (before_trash()); a post that stays published reads
		 * nothing here.
		 *
		 * @param int   $post_id Post ID.
		 * @param array $data    Post data about to be written.
		 * @return void
		 */
		public static function pre_post_update( $post_id, $data ) {
			$post_id = (int) $post_id;
			$next    = is_array( $data ) && isset( $data['post_status'] ) ? (string) $data['post_status'] : '';
			if ( '' === $next || 'publish' === $next || 'trash' === $next || 'publish' !== get_post_status( $post_id ) || ! self::trash_watched( $post_id ) ) {
				return;
			}
			self::$leaving[ $post_id ] = array();
			foreach ( array_keys( Uich_L10n_Languages::secondary() ) as $lang ) {
				self::$leaving[ $post_id ][ (string) $lang ] = self::post_urls( $post_id, (string) $lang );
			}
		}

		/**
		 * `transition_post_status` (20), both directions:
		 *   - a post became published (out of the trash or a draft, a scheduled one, a
		 *     new one): every secondary language's pages that list it now;
		 *   - a published post left `publish` for anything but the trash: the pages that
		 *     listed it (noted by pre_post_update()).
		 * The trash is left to before_trash() / trashed(); each address is purged once
		 * per request.
		 *
		 * @param string  $new  New status.
		 * @param string  $old  Old status.
		 * @param WP_Post $post Post.
		 * @return void
		 */
		public static function transition( $new, $old, $post ) {
			if ( ! $post instanceof WP_Post || $new === $old || 'trash' === $new ) {
				return;
			}
			$id = (int) $post->ID;
			if ( 'publish' === $old ) {
				if ( isset( self::$leaving[ $id ] ) ) {
					foreach ( self::$leaving[ $id ] as $lang => $urls ) {
						self::announce( (string) $lang, $urls );
					}
					unset( self::$leaving[ $id ] );
				}
				return;
			}
			if ( 'publish' !== $new || ! self::trash_watched( $id ) ) {
				return;
			}
			// Its terms are not saved yet when the block editor publishes over REST
			// (the controller writes them after wp_insert_post()): read them once
			// they are, in after_insert() (or at shutdown).
			self::$publishing[ $id ] = true;
		}

		/**
		 * `wp_after_insert_post`: a post that became published in this request,
		 * now with its terms and meta saved: the pages that list it.
		 *
		 * @param int $post_id Post ID.
		 * @return void
		 */
		public static function after_insert( $post_id ) {
			$post_id = (int) $post_id;
			if ( ! isset( self::$publishing[ $post_id ] ) ) {
				return;
			}
			unset( self::$publishing[ $post_id ] );
			foreach ( array_keys( Uich_L10n_Languages::secondary() ) as $lang ) {
				self::announce( (string) $lang, self::post_urls( $post_id, (string) $lang ) );
			}
		}

		/**
		 * `shutdown`: posts published without wp_after_insert_post (a caller that
		 * skips the after hooks) are announced before the request ends.
		 *
		 * @return void
		 */
		public static function flush_publishing() {
			foreach ( array_keys( self::$publishing ) as $post_id ) {
				self::after_insert( (int) $post_id );
			}
		}

		/**
		 * A Theme Builder template saved, trashed or restored (its source): every
		 * page of every language may show it, so the whole site is purged.
		 * A translation edit purges its language (purge(),
		 * targets()).
		 *
		 * @param int $post_id Post ID.
		 * @return void
		 */
		public static function template_saved( $post_id ) {
			$post = get_post( (int) $post_id );
			if ( ! $post instanceof WP_Post || ! self::is_template( $post ) || 'auto-draft' === $post->post_status ) {
				return;
			}
			if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
				return;
			}
			self::purge_all();
		}

		/**
		 * Whether a post is a Theme Builder template.
		 *
		 * @param WP_Post $post Post.
		 * @return bool
		 */
		private static function is_template( WP_Post $post ) {
			$type = class_exists( 'UiChemy_Template_CPT' ) ? UiChemy_Template_CPT::POST_TYPE : 'uichemy_template';
			return $type === $post->post_type;
		}

		/**
		 * WooCommerce: a product's price, stock or stock status changed (or it was
		 * saved). Its pages in every secondary language: its address, the shop, its
		 * category archives and the home. The default language's address is
		 * purged by the page cache plugins themselves on the product save.
		 *
		 * @param int|WC_Product $product Product ID or object.
		 * @return void
		 */
		public static function product_changed( $product ) {
			$id = is_object( $product ) && is_callable( array( $product, 'get_id' ) ) ? (int) $product->get_id() : (int) $product;
			if ( $id <= 0 ) {
				return;
			}
			$post = get_post( $id );
			if ( $post instanceof WP_Post && 'product_variation' === $post->post_type && $post->post_parent ) {
				$id = (int) $post->post_parent;
			}
			if ( ! self::trash_watched( $id ) ) {
				return;
			}
			foreach ( array_keys( Uich_L10n_Languages::secondary() ) as $lang ) {
				self::announce( (string) $lang, self::post_urls( $id, (string) $lang ) );
			}
		}

		/**
		 * `uichemy/l10n/slug_changed`: a post's address changed in one language;
		 * its pages in every other language (the default included) list that
		 * address in hreflang and the switcher, so they are purged.
		 *
		 * @param int    $post_id Post ID.
		 * @param string $lang    Language code.
		 * @return void
		 */
		public static function slug_changed( $post_id, $lang = '' ) {
			if ( (int) $post_id > 0 && '' !== (string) $lang ) {
				self::others( (int) $post_id, (string) $lang );
			}
		}

		/**
		 * The module's settings changed (`update_option_uich_l10n_settings`). When
		 * the module is switched, or a language is shown, hidden, added or removed,
		 * every page of every language changes (hreflang, switchers, a hidden
		 * language's addresses), so the whole site is purged. Always: the
		 * cached sitemap index.
		 *
		 * @param mixed $old Old value.
		 * @param mixed $new New value.
		 * @return void
		 */
		public static function settings_changed( $old = null, $new = null ) {
			$was = self::shown_languages( $old );
			$now = self::shown_languages( $new );
			if ( $was !== $now ) {
				self::purge_all( array_values( array_unique( array_merge( $was, $now ) ) ) );
			}
			self::sitemap_index_changed();
		}

		/**
		 * The languages a settings value shows: '' when the module is off, else the
		 * enabled secondary codes, sorted.
		 *
		 * @param mixed $value Settings value.
		 * @return string[]
		 */
		private static function shown_languages( $value ) {
			if ( ! is_array( $value ) || empty( $value['enabled'] ) ) {
				return array();
			}
			$out = array();
			foreach ( isset( $value['languages'] ) && is_array( $value['languages'] ) ? $value['languages'] : array() as $code => $lang ) {
				if ( ! is_array( $lang ) || ! isset( $lang['enabled'] ) || ! empty( $lang['enabled'] ) ) {
					$out[] = (string) $code;
				}
			}
			sort( $out );
			return $out;
		}

		/**
		 * Drop every page of every language from the page caches (once per
		 * request): the widest purge of each page cache present, then
		 * `uichemy/l10n/purge_language` for each language (the default one and
		 * any just hidden included) and `uichemy/l10n/purge_all`.
		 *
		 * @param string[] $codes Secondary languages to announce besides the enabled ones.
		 * @return bool Whether it ran now.
		 */
		public static function purge_all( array $codes = array() ) {
			if ( self::$all_done ) {
				return false;
			}
			self::$all_done = true;
			if ( function_exists( 'wp_cache_clear_cache' ) ) {
				wp_cache_clear_cache();
			}
			self::w3tc_flush_page_cache();
			if ( has_action( 'litespeed_purge_all' ) ) {
				do_action( 'litespeed_purge_all' );
			}
			if ( function_exists( 'rocket_clean_domain' ) ) {
				rocket_clean_domain();
			}
			if ( has_action( 'wpfc_clear_all_cache' ) ) {
				do_action( 'wpfc_clear_all_cache' );
			}
			$codes = array_values( array_unique( array_merge( array( Uich_L10n_Languages::default_code() ), array_keys( Uich_L10n_Languages::secondary() ), array_map( 'strval', $codes ) ) ) );
			foreach ( $codes as $code ) {
				self::$languages[ $code ] = true;
				/** This action is documented in includes/l10n/compat/class-uich-l10n-compat-cache.php */
				do_action( 'uichemy/l10n/purge_language', $code );
			}
			/**
			 * Fires when every page of every language may have changed (the module or
			 * a language switched, a template's source saved).
			 *
			 * @param string[] $codes Language codes.
			 */
			do_action( 'uichemy/l10n/purge_all', $codes );
			self::sitemap_index_changed();
			return true;
		}

		/**
		 * `trashed_post`: announce the addresses the post had.
		 *
		 * @param int $post_id Post ID.
		 * @return void
		 */
		public static function trashed( $post_id ) {
			$post_id = (int) $post_id;
			if ( ! isset( self::$trashing[ $post_id ] ) ) {
				return;
			}
			foreach ( self::$trashing[ $post_id ] as $lang => $urls ) {
				self::announce( (string) $lang, $urls );
			}
			unset( self::$trashing[ $post_id ] );
		}

		/**
		 * `untrashed_post`: a post restored as published shows again on the pages
		 * that list it (a cached "not found" page at its address goes too). Restored
		 * as a draft (core's default) it is on no page: its later publish purges
		 * (transition()).
		 *
		 * @param int $post_id Post ID.
		 * @return void
		 */
		public static function untrashed( $post_id ) {
			$post_id = (int) $post_id;
			if ( ! self::trash_watched( $post_id ) ) {
				return;
			}
			foreach ( array_keys( Uich_L10n_Languages::secondary() ) as $lang ) {
				self::announce( (string) $lang, self::post_urls( $post_id, (string) $lang ) );
			}
		}

		/**
		 * Whether trash, untrash and publish of a post are announced here: a post
		 * of a public type the module translates (pages and posts, one page for
		 * every language, and objects translated as one, such as products), not
		 * media or a global widget. Pages also announce their own address
		 * (Uich_L10n_Sync::on_trashed()); an address is purged once per request.
		 *
		 * @param int $post_id Post ID.
		 * @return bool
		 */
		private static function trash_watched( $post_id ) {
			$post = get_post( (int) $post_id );
			return $post instanceof WP_Post && class_exists( 'Uich_L10n_Core' ) && Uich_L10n_Core::active()
				&& '' !== Uich_L10n_Languages::mode_for_post( $post ) && Uich_L10n_Languages::MEDIA_TYPE !== $post->post_type
				&& ! Uich_L10n_Languages::is_global_widget( $post ) && is_post_type_viewable( $post->post_type );
		}

		/**
		 * Remember whether a post is live in some languages before a change that may
		 * switch it (a translation job, a person's save, a live switch, an exclusion).
		 * live_changed() after the change compares. The first call per post and
		 * language in a request counts.
		 *
		 * @param int           $post_id Post ID.
		 * @param string[]|null $langs   Language codes (null: every secondary language).
		 * @return void
		 */
		public static function watch_live( $post_id, $langs = null ) {
			$post_id = (int) $post_id;
			if ( $post_id <= 0 || ! class_exists( 'Uich_L10n_Overlay_Posts' ) || '' === Uich_L10n_Languages::mode_for_post( $post_id ) ) {
				return; // Translated posts only (pages and objects translated as one, such as products).
			}
			foreach ( null === $langs ? array_keys( Uich_L10n_Languages::secondary() ) : (array) $langs as $lang ) {
				$lang = (string) $lang;
				if ( Uich_L10n_Languages::is_secondary( $lang ) && ! isset( self::$live_was[ $post_id ][ $lang ] ) ) {
					self::$live_was[ $post_id ][ $lang ] = array( self::live_now( $post_id, $lang ), (string) Uich_L10n_Links_Filter::permalink_in( $post_id, $lang ) );
				}
			}
		}

		/**
		 * After a change: in each watched language where the post became live or
		 * stopped being live, purge its address in every other language (their
		 * hreflang links and switchers list the languages it is live in); where its
		 * address there changed (a first translation gives it its own slug), purge the
		 * address it had too.
		 *
		 * @param int           $post_id Post ID.
		 * @param string[]|null $langs   Language codes (null: every watched one).
		 * @return string[] The languages whose live state changed.
		 */
		public static function live_changed( $post_id, $langs = null ) {
			$post_id = (int) $post_id;
			if ( empty( self::$live_was[ $post_id ] ) ) {
				return array();
			}
			$flipped = array();
			foreach ( null === $langs ? array_keys( self::$live_was[ $post_id ] ) : (array) $langs as $lang ) {
				$lang = (string) $lang;
				if ( ! isset( self::$live_was[ $post_id ][ $lang ] ) ) {
					continue;
				}
				list( $was, $old_url ) = self::$live_was[ $post_id ][ $lang ];
				unset( self::$live_was[ $post_id ][ $lang ] );
				if ( '' !== $old_url && (string) Uich_L10n_Links_Filter::permalink_in( $post_id, $lang ) !== $old_url ) {
					self::announce( $lang, array( $old_url ) );
				}
				if ( self::live_now( $post_id, $lang ) !== $was ) {
					$flipped[] = $lang;
					self::others( $post_id, $lang );
				}
			}
			if ( empty( self::$live_was[ $post_id ] ) ) {
				unset( self::$live_was[ $post_id ] );
			}
			return $flipped;
		}

		/**
		 * Whether a post is live in a language now, read from the database (the
		 * request's memos may hold the state before the change).
		 *
		 * @param int    $post_id Post ID.
		 * @param string $lang    Language code.
		 * @return bool
		 */
		private static function live_now( $post_id, $lang ) {
			global $wpdb;
			$post = get_post( (int) $post_id );
			if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
				return false;
			}
			if ( Uich_L10n_Overlay_Posts::is_overlay( $post ) ) {
				if ( Uich_L10n_Overlay_Posts::excluded( (int) $post_id ) ) {
					return false;
				}
				$own = Uich_L10n_Overlay_Posts::live_override( (int) $post_id );
				if ( isset( $own[ $lang ] ) ) {
					return (bool) $own[ $lang ];
				}
			}
			// A page, or an object translated as one (a product: "untranslated" until its name is).
			$table   = Uich_L10n_Schema::units_table();
			$visible = implode( "','", array_map( 'esc_sql', Uich_L10n_Units::VISIBLE ) );
			return (bool) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT 1 FROM {$table} WHERE object_type = 'post' AND object_id = %d AND lang = %s AND ukey = 'f:post_title' AND state IN ('{$visible}') AND value <> '' LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and the module's state constants.
					(int) $post_id,
					(string) $lang
				)
			);
		}

		/**
		 * Purge a post's address in every language but one (the default language
		 * included).
		 *
		 * @param int    $post_id Post ID.
		 * @param string $except  Language code left out.
		 * @return string[] The addresses purged now.
		 */
		public static function others( $post_id, $except ) {
			$host = wp_parse_url( home_url(), PHP_URL_HOST );
			$out  = array();
			foreach ( array_keys( Uich_L10n_Languages::all() ) as $code ) {
				$code = (string) $code;
				if ( $code === (string) $except ) {
					continue;
				}
				$url = (string) Uich_L10n_Links_Filter::permalink_in( (int) $post_id, $code );
				if ( '' === $url || wp_parse_url( $url, PHP_URL_HOST ) !== $host || isset( self::$done[ $code . ' ' . $url ] ) ) {
					continue;
				}
				self::$done[ $code . ' ' . $url ] = true;
				self::$purged[]                   = $url;
				$out[]                            = $url;
				self::purge_url( $url, $code );
			}
			return $out;
		}

		/**
		 * W3 Total Cache: whole-language and whole-site events (a template edited
		 * in any language, a language shown or hidden) use its documented
		 * full-site flush, w3tc_flush_all(): rare admin events, and W3TC has no
		 * purge by address prefix. Ordinary edits keep w3tc_flush_url(). On
		 * 2.11.0 (disk: enhanced) a copy cached less than about a minute before
		 * the flush is still served for that minute (W3TC's own behaviour,
		 * fix/FE/ev/w3tc-grace.txt).
		 *
		 * @return void
		 */
		private static function w3tc_flush_page_cache() {
			if ( function_exists( 'w3tc_flush_all' ) ) {
				w3tc_flush_all();
			} elseif ( function_exists( 'w3tc_flush_posts' ) ) {
				w3tc_flush_posts();
			}
		}

		/**
		 * Ask every page cache present to drop one address.
		 *
		 * @param string $url  Absolute URL.
		 * @param string $lang Language code.
		 * @return void
		 */
		public static function purge_url( $url, $lang ) {
			// WP Super Cache maps the URL to its folder by removing the stored home address.
			Uich_L10n_Context::push( Uich_L10n_Languages::default_code() );
			try {
				if ( function_exists( 'wpsc_delete_url_cache' ) ) {
					wpsc_delete_url_cache( $url );
				}
				if ( function_exists( 'w3tc_flush_url' ) ) {
					w3tc_flush_url( $url );
				}
				if ( has_action( 'litespeed_purge_url' ) ) {
					do_action( 'litespeed_purge_url', $url );
				}
				if ( function_exists( 'rocket_clean_files' ) ) {
					rocket_clean_files( array( $url ) );
				}
			} finally {
				Uich_L10n_Context::pop();
			}
			/**
			 * Fires once per address of a language that changed (a page cache drops it).
			 *
			 * @param string $url  Absolute URL.
			 * @param string $lang Language code.
			 */
			do_action( 'uichemy/l10n/purge_url', $url, $lang );
		}

		/**
		 * Yoast SEO / Rank Math: their cached sitemap index lists the language
		 * sitemaps with a lastmod; drop it now.
		 *
		 * @return void
		 */
		public static function sitemap_index_changed() {
			foreach ( array( 'WPSEO_Sitemaps_Cache', 'RankMath\Sitemap\Cache_Watcher' ) as $class ) {
				if ( class_exists( $class ) && is_callable( array( $class, 'invalidate' ) ) && is_callable( array( $class, 'clear_queued' ) ) ) {
					call_user_func( array( $class, 'invalidate' ), '1' );
					call_user_func( array( $class, 'clear_queued' ) );
				}
			}
		}

		/**
		 * Test seam.
		 *
		 * @return void
		 */
		public static function reset() {
			self::$changed   = array();
			self::$done      = array();
			self::$purged    = array();
			self::$languages = array();
			self::$trashing  = array();
			self::$live_was  = array();
			self::$leaving   = array();
			self::$publishing = array();
			self::$all_done   = false;
			self::$loop_pages = null;
			self::$pending    = array();
		}
	}
}
