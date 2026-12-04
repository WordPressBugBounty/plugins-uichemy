<?php
/**
 * UiChemy Multilingual: pages, posts and CPTs as overlays.
 *
 * One post shows every language: its units (stored on the post) are applied at render through the
 * pipeline's appliers, never written anywhere:
 *   - title: `the_title`, `single_post_title` (document title, feeds, REST);
 *   - content: every text by its words (`t:`). Stored block and classic content on
 *     `the_content` (priority 1, so excerpts, feeds and paged posts read it too); what
 *     blocks render on `the_content` (9, after do_blocks()); Elementor inside its own
 *     render (`elementor/frontend/the_content`); Bricks on `bricks/frontend/render_data`;
 *     Composer sections through `uichemy/l10n/render_dom` (Uich_L10n_Overlay_Templates).
 *     The read on save (Uich_L10n_Native_Html::render()) sees the same HTML. Elementor's
 *     element cache is bypassed on secondary requests;
 *   - excerpt: `get_the_excerpt`;
 *   - custom fields: UiChemy Fields / ACF / JetEngine (`fld:`, through
 *     Uich_L10n_Field_Units::build()) and filtered meta (`f:meta:`, through
 *     Uich_L10n_Meta_Fields::translated()) on `get_post_metadata`;
 *   - SEO (Uich_L10n_Overlay_Seo) and media (Uich_L10n_Overlay_Media) as for
 *     products and templates.
 *
 * Reads: load() reads the units of a batch of posts in ONE query (a loop, a
 * menu, a meta batch: `the_posts`, `update_post_metadata_cache`) with their
 * source text, and every value goes through the span gate
 * (Uich_L10n_Pipeline::spans_match()) against the current source text, as the
 * pipeline's Uich_L10n_Pipeline::usable() does: a value whose Twig,
 * shortcode or placeholder spans differ is not shown (the source text stays).
 * Gated values go to the units memo (Uich_L10n_Units::prime()) and to the
 * persistent object cache under `ovl:{id}:{lang}` in the `uich_l10n` group,
 * dropped whenever the object's units change. Nothing is written to the
 * `posts` or `post_meta` cache groups: WP_Post objects are never changed,
 * meta filters short-circuit before the meta cache is read, and Elementor's
 * element cache is neither read nor written on a secondary request.
 *
 * What still reads the source language (by design, measured in the overlay
 * test suite): `$post->post_title`, `get_post_field( …, 'raw' )`, direct SQL,
 * and any code that reads `post_content` without `the_content`.
 *
 * Per-language live state: a post is live in a language when it is live
 * in the default language and its title has a translation there, unless the
 * autoloaded option `uich_l10n_ovl_live` says otherwise (post ID => lang => 0|1;
 * an option, not post meta, so lists read nothing per post). A post that
 * is not live is served with the source text, `noindex`, and is left out of
 * hreflang, the switcher's alternates and the sitemaps.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Overlay_Posts' ) ) {

	/**
	 * Post overlay (overlay mode).
	 */
	class Uich_L10n_Overlay_Posts implements Uich_L10n_Overlay {

		/**
		 * Object-cache key prefix (group Uich_L10n_Units::GROUP).
		 */
		const CACHE = 'ovl:';

		/**
		 * Autoloaded option: per-language live override, post ID => lang => 0|1.
		 */
		const OPTION_LIVE = 'uich_l10n_ovl_live';

		/**
		 * Posts loaded by load(): "lang" => { id => true }.
		 *
		 * @var array<string,array<int,bool>>
		 */
		private static $loaded = array();

		/**
		 * Source text of the units load() read from the table: lang => id => key => source.
		 *
		 * @var array<string,array<int,array<string,string>>>
		 */
		private static $sources = array();

		/**
		 * Keys refused by the span gate: "id:lang" => key[] (diagnostics, tests).
		 *
		 * @var array<string,string[]>
		 */
		private static $refused = array();

		/**
		 * Translated field meta: "id:lang" => { meta key => value }.
		 *
		 * @var array<string,array>
		 */
		private static $fields = array();

		/**
		 * Number of units queries load() ran (tests, measurements).
		 *
		 * @var int
		 */
		public static $queries = 0;

		/**
		 * Re-entry guard while stored meta is read.
		 *
		 * @var bool
		 */
		private static $reading = false;

		/**
		 * Filters added?
		 *
		 * @var bool
		 */
		private $registered = false;

		/**
		 * Every request (cron and CLI write units too): drop cached values when units change.
		 *
		 * @return void
		 */
		public static function init() {
			add_action( 'uichemy/l10n/units_changed', array( __CLASS__, 'units_changed' ), 10, 3 );
			add_action( 'uichemy/l10n/human_saved', array( __CLASS__, 'human_saved' ), 20, 3 );
			add_action( 'before_delete_post', array( __CLASS__, 'forget_live' ), 10, 1 );
			// A live change that could not take the lock in time, done again a little later.
			add_action( self::LIVE_RETRY_HOOK, array( __CLASS__, 'retry_live' ), 10, 3 );
			add_action( 'uichemy/l10n/slug_changed', array( __CLASS__, 'slug_changed' ), 10, 4 );
		}

		/**
		 * Post meta that remembers a post's former slugs per language, "lang:slug"
		 * (one row each), so the old address answers with a 301 (Uich_L10n_Overlay_Router::old_slug()).
		 */
		const META_OLD_SLUG = '_uich_l10n_old_slug';

		/**
		 * `uichemy/l10n/slug_changed`: a person changed a post's slug in a language.
		 *
		 * @param int    $id   Post ID.
		 * @param string $lang Language code.
		 * @param string $old  Former slug ('' = it had the source's slug).
		 * @param string $new  New slug.
		 * @return void
		 */
		public static function slug_changed( $id, $lang = '', $old = '', $new = '' ) {
			$id   = (int) $id;
			$lang = sanitize_key( (string) $lang );
			$old  = sanitize_title( (string) $old );
			$new  = sanitize_title( (string) $new );
			if ( $id <= 0 || '' === $lang || ! Uich_L10n_Languages::is_secondary( $lang ) ) {
				return;
			}
			$post = get_post( $id );
			if ( '' === $old && $post instanceof WP_Post ) {
				$old = (string) $post->post_name;
			}
			if ( '' === $new && $post instanceof WP_Post ) {
				$new = sanitize_title( (string) $post->post_name ); // Back to the source's slug.
			}
			if ( '' !== $new ) {
				// The address in use is never a former one: an A to B to A history does not loop.
				delete_post_meta( $id, self::META_OLD_SLUG, $lang . ':' . $new );
			}
			if ( '' !== $old && $old !== $new && ! in_array( $lang . ':' . $old, (array) get_post_meta( $id, self::META_OLD_SLUG ), true ) ) {
				add_post_meta( $id, self::META_OLD_SLUG, $lang . ':' . $old );
			}
		}

		/**
		 * `before_delete_post`: a deleted post leaves the live option.
		 *
		 * @param int $id Post ID.
		 * @return void
		 */
		public static function forget_live( $id ) {
			$all = get_option( self::OPTION_LIVE, array() );
			if ( is_array( $all ) && isset( $all[ (int) $id ] ) ) {
				$done = self::change_live(
					static function ( array $all ) use ( $id ) {
						unset( $all[ (int) $id ] );
						return $all;
					}
				);
				if ( ! $done ) {
					self::schedule_live_retry( (int) $id, '', 'forget' );
				}
			}
		}

		/**
		 * A language was deleted: its "Show this page" switches go with it, so the
		 * language added again later starts from the default rule, not from old switches.
		 *
		 * @param string $lang Language code.
		 * @return void
		 */
		public static function forget_lang( $lang ) {
			$lang = (string) $lang;
			$all  = get_option( self::OPTION_LIVE, array() );
			if ( '' === $lang || ! is_array( $all ) ) {
				return;
			}
			$has = false;
			foreach ( $all as $flags ) {
				if ( is_array( $flags ) && isset( $flags[ $lang ] ) ) {
					$has = true;
					break;
				}
			}
			if ( ! $has ) {
				return;
			}
			$done = self::change_live(
				static function ( array $all ) use ( $lang ) {
					foreach ( $all as $id => $flags ) {
						if ( is_array( $flags ) && isset( $flags[ $lang ] ) ) {
							unset( $all[ $id ][ $lang ] );
							if ( empty( $all[ $id ] ) ) {
								unset( $all[ $id ] );
							}
						}
					}
					return $all;
				}
			);
			if ( ! $done ) {
				self::schedule_live_retry( 0, $lang, 'forget_lang' );
			}
		}

		/**
		 * WP-Cron hook of a live change that could not take the lock in time.
		 */
		const LIVE_RETRY_HOOK = 'uich_l10n_live_retry';

		/**
		 * Do a live change again a little later (its lock was busy): nothing is written unlocked.
		 *
		 * @param int    $id   Post ID.
		 * @param string $lang Language code ('' with forget).
		 * @param mixed  $on   1, 0, null (set_live()), 'forget' (forget_live()) or 'forget_lang' (forget_lang()).
		 * @return void
		 */
		private static function schedule_live_retry( $id, $lang, $on ) {
			if ( ! is_string( $on ) ) {
				self::clear_live_retries( (int) $id, (string) $lang ); // Only the latest wanted value waits.
			}
			$args = array( (int) $id, (string) $lang, $on );
			if ( ! wp_next_scheduled( self::LIVE_RETRY_HOOK, $args ) ) {
				wp_schedule_single_event( time() + 30, self::LIVE_RETRY_HOOK, $args );
			}
		}

		/**
		 * Drop the waiting retries of a post's live value in a language (1, 0 or the default): a
		 * newer change was made, so an older wanted value must not come back 30 seconds later.
		 *
		 * @param int    $id   Post ID.
		 * @param string $lang Language code.
		 * @return void
		 */
		private static function clear_live_retries( $id, $lang ) {
			foreach ( array( 1, 0, null ) as $value ) {
				wp_clear_scheduled_hook( self::LIVE_RETRY_HOOK, array( (int) $id, (string) $lang, $value ) );
			}
		}

		/**
		 * `uich_l10n_live_retry`: the live change schedule_live_retry() kept.
		 *
		 * @param int    $id   Post ID.
		 * @param string $lang Language code.
		 * @param mixed  $on   1, 0, null, 'forget' or 'forget_lang'.
		 * @return void
		 */
		public static function retry_live( $id, $lang = '', $on = null ) {
			if ( 'forget_lang' === $on ) {
				if ( ! Uich_L10n_Languages::is_secondary( (string) $lang ) ) {
					self::forget_lang( (string) $lang ); // Unless it was added again meanwhile.
				}
				return;
			}
			if ( 'forget' === $on ) {
				if ( ! get_post( (int) $id ) ) {
					self::forget_live( (int) $id );
				}
				return;
			}
			if ( get_post( (int) $id ) && Uich_L10n_Languages::is_secondary( (string) $lang ) ) {
				self::set_live( (int) $id, (string) $lang, null === $on ? null : (int) $on );
			}
		}

		/**
		 * Read-modify-write the live option under a lock (two changes at once
		 * would otherwise drop one): read fresh from the database, changed, stored.
		 * Where the database has no named locks a lock row is used
		 * (Uich_L10n_Queue::acquire()); when the lock is not had in time nothing is written.
		 *
		 * @param callable $change Gets the stored map, returns the new one.
		 * @return bool Whether the change was made (false: the lock was busy, retry later).
		 */
		private static function change_live( callable $change ) {
			global $wpdb;
			$name   = 'uich_l10n_ovl_live_' . md5( $wpdb->prefix ); // Under MySQL's 64 characters.
			if ( ! class_exists( 'Uich_L10n_Queue' ) && is_readable( dirname( __DIR__, 2 ) . '/pipeline/class-uich-l10n-queue.php' ) ) {
				require_once dirname( __DIR__, 2 ) . '/pipeline/class-uich-l10n-queue.php';
			}
			$locked = class_exists( 'Uich_L10n_Queue' ) ? Uich_L10n_Queue::acquire( $name, 3 ) : 'none';
			if ( false === $locked ) {
				return false;
			}
			try {
				// Another process may have written it: drop the cached copy (autoloaded: kept in alloptions).
				wp_cache_delete( 'alloptions', 'options' );
				wp_cache_delete( self::OPTION_LIVE, 'options' );
				$all  = get_option( self::OPTION_LIVE, array() );
				$next = call_user_func( $change, is_array( $all ) ? $all : array() );
				if ( is_array( $next ) ) {
					update_option( self::OPTION_LIVE, $next, true );
				}
			} finally {
				if ( class_exists( 'Uich_L10n_Queue' ) ) {
					Uich_L10n_Queue::release( $name, $locked );
				}
			}
			self::$live_all = null;
			return true;
		}

		/**
		 * `uichemy/l10n/human_saved`: a person changed a post's text in a language
		 * (live editor, Translations list): page caches purge its address there.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code.
		 * @return void
		 */
		public static function human_saved( $type, $id = 0, $lang = '' ) {
			if ( ! self::$hold && 'post' === $type && (int) $id > 0 && Uich_L10n_Languages::is_secondary( (string) $lang ) && self::is_overlay( (int) $id ) ) {
				self::purge( (int) $id, (string) $lang );
			}
		}

		/**
		 * Tell page caches that a post's page changed in one language:
		 * `uichemy/l10n/strings_translated` ( $lang, $paths, $urls ) with its address
		 * in that language now, plus the addresses it had before the change ($also:
		 * a slug edit, a live switch), each once.
		 *
		 * @param int      $id   Post ID.
		 * @param string   $lang Language code.
		 * @param string[] $also Other addresses of the post in that language.
		 * @return string[] The addresses announced now.
		 */
		public static function purge( $id, $lang, array $also = array() ) {
			$lang = (string) $lang;
			if ( (int) $id <= 0 || ! Uich_L10n_Languages::is_secondary( $lang ) ) {
				return array();
			}
			self::units_changed( 'post', (int) $id, $lang ); // The address below reads the units as they are now.
			$urls = array_merge( array( Uich_L10n_Links_Filter::permalink_in( (int) $id, $lang ) ), $also );
			$new  = array_values( array_unique( array_filter( array_map( 'strval', $urls ), 'strlen' ) ) );
			if ( $new ) {
				$paths = array();
				foreach ( $new as $url ) {
					$paths[] = (string) wp_parse_url( $url, PHP_URL_PATH );
				}
				/** This action is documented in includes/l10n/pipeline/class-uich-l10n-queue.php */
				do_action( 'uichemy/l10n/strings_translated', $lang, $paths, $new );
			}
			return $new;
		}

		/**
		 * While true, human_saved() announces nothing (the caller purges itself,
		 * with the address before the change too: the live editor).
		 *
		 * @var bool
		 */
		public static $hold = false;

		/** {@inheritDoc} */
		public function object_type() {
			return 'post';
		}

		/**
		 * {@inheritDoc}
		 *
		 * @param string $lang Language code of the request.
		 */
		public function register( $lang ) {
			if ( $this->registered ) {
				return;
			}
			$this->registered = true;
			add_filter( 'the_title', array( $this, 'the_title' ), 1, 2 );
			add_filter( 'single_post_title', array( $this, 'single_post_title' ), 1, 2 );
			add_filter( 'the_content', array( $this, 'the_content' ), 1 );
			// The builders' own widgets and blocks, in what they render (Uich_L10n_Native_Html).
			// Priority 9, after do_blocks() (core, 9, added first): what the read on save sees
			// (Uich_L10n_Native_Html::render()), before wptexturize, wpautop, shortcodes and other
			// plugins' filters change the words or wrap them in links.
			add_filter( 'the_content', array( $this, 'native_content' ), 9 );
			// Elementor: inside its own render, before `the_content` filters run on it (the same
			// HTML the read on save gets from get_builder_content()). Templates it renders (a
			// theme-builder header, a template widget) get their own texts.
			add_filter( 'elementor/frontend/the_content', array( $this, 'native_elementor' ), 99 );
			add_filter( 'bricks/frontend/render_data', array( $this, 'native_bricks' ), 99, 3 );
			add_filter( 'content_pagination', array( $this, 'content_pages' ), 1, 2 );
			add_filter( 'get_the_excerpt', array( $this, 'get_the_excerpt' ), 1, 2 );
			add_filter( 'get_the_excerpt', array( $this, 'auto_excerpt' ), 9, 2 ); // Before core's wp_trim_excerpt() (10).
			add_filter( 'get_post_metadata', array( $this, 'meta' ), 5, 4 );
			add_filter( 'the_posts', array( $this, 'prefetch_posts' ), 20, 2 );
			add_filter( 'update_post_metadata_cache', array( $this, 'prefetch_batch' ), 10, 2 );
			add_filter( 'elementor/element/is_dynamic_content', array( $this, 'no_element_cache' ), 30, 1 );
			add_filter( 'wp_robots', array( $this, 'robots' ), 30, 1 );
			add_filter( 'get_canonical_url', array( $this, 'canonical' ), 30, 2 );
			add_filter( 'get_pages', array( $this, 'pages' ), 10, 1 );
			add_filter( 'update_post_metadata', array( $this, 'no_cache_write' ), 5, 3 );
			add_filter( 'add_post_metadata', array( $this, 'no_cache_write' ), 5, 3 );
			Uich_L10n_Overlay_Raw::register();
			if ( did_action( 'wp' ) ) {
				self::preload();
			} else {
				add_action( 'wp', array( __CLASS__, 'preload' ), 1 );
			}
		}

		/**
		 * `the_content` (99, after blocks and the page builders rendered it): the texts of the
		 * builder's own widgets and blocks in the request language, by their words.
		 *
		 * @param string $html Rendered content.
		 * @return string
		 */
		public function native_content( $html ) {
			if ( ! is_string( $html ) || '' === $html || ! class_exists( 'Uich_L10n_Native_Html' ) || Uich_L10n_Native_Html::rendering() ) {
				return $html;
			}
			$id = (int) get_the_ID();
			if ( $id <= 0 ) {
				return $html;
			}
			$builder = class_exists( 'Uich_L10n_Extract_Post' ) ? Uich_L10n_Extract_Post::builder( $id ) : '';
			if ( 'elementor' === $builder || 'bricks' === $builder ) {
				return $html; // Translated inside the builder's own render (native_elementor(), native_bricks()).
			}
			return self::native_memo( $id, $html );
		}

		/**
		 * `elementor/frontend/the_content` (99): what Elementor rendered for a document (a page,
		 * a template it shows inside one) with its texts in the request language.
		 *
		 * @param string $html Rendered document.
		 * @return string
		 */
		public function native_elementor( $html ) {
			if ( ! is_string( $html ) || '' === $html || ! class_exists( 'Uich_L10n_Native_Html' ) || Uich_L10n_Native_Html::rendering() || ! class_exists( '\Elementor\Plugin' ) || ! isset( \Elementor\Plugin::$instance->documents ) ) {
				return $html;
			}
			$doc = \Elementor\Plugin::$instance->documents->get_current();
			$id  = $doc && method_exists( $doc, 'get_main_id' ) ? (int) $doc->get_main_id() : 0;
			if ( $id <= 0 ) {
				return $html;
			}
			if ( Uich_L10n_Overlay_Posts::is_overlay( $id ) ) {
				return self::native_memo( $id, $html );
			}
			// A template or global widget: its own texts (one template for every language).
			$lang = Uich_L10n_Context::current();
			return '' === (string) $lang ? $html : Uich_L10n_Native_Html::apply( $html, Uich_L10n_Units::values( 'post', $id, $lang ) );
		}

		/**
		 * Native_Html::apply() for one post's render, once per request for the same HTML (SEO
		 * plugins and excerpts run `the_content` again).
		 *
		 * @param int    $id   Post ID.
		 * @param string $html Rendered HTML.
		 * @return string
		 */
		private static function native_memo( $id, $html ) {
			$memo = (int) $id . ':' . Uich_L10n_Context::current() . ':' . md5( $html );
			if ( ! isset( self::$native_memo[ $memo ] ) ) {
				if ( count( self::$native_memo ) > 50 ) {
					self::$native_memo = array();
				}
				self::$native_memo[ $memo ] = Uich_L10n_Native_Html::apply( $html, self::values( $id ) );
			}
			return self::$native_memo[ $memo ];
		}

		/**
		 * native_memo() results: "id:lang:md5(html)" => translated HTML.
		 *
		 * @var array<string,string>
		 */
		private static $native_memo = array();

		/**
		 * `bricks/frontend/render_data` (99): the same for what Bricks renders, an area's own
		 * template (header, footer) when one renders it.
		 *
		 * @param string       $html Rendered elements.
		 * @param WP_Post|null $post The page.
		 * @param string       $area content | header | footer.
		 * @return string
		 */
		public function native_bricks( $html, $post = null, $area = '' ) {
			if ( ! is_string( $html ) || '' === $html || ! class_exists( 'Uich_L10n_Native_Html' ) || Uich_L10n_Native_Html::rendering() ) {
				return $html;
			}
			$id = $post instanceof WP_Post ? (int) $post->ID : (int) get_the_ID();
			if ( in_array( (string) $area, array( 'header', 'footer' ), true ) && class_exists( '\Bricks\Database' ) && ! empty( \Bricks\Database::$active_templates[ $area ] ) ) {
				$id = (int) \Bricks\Database::$active_templates[ $area ]; // The template's own texts.
			}
			if ( $id <= 0 ) {
				return $html;
			}
			$values = Uich_L10n_Overlay_Posts::is_overlay( $id ) ? self::values( $id ) : Uich_L10n_Units::values( 'post', $id, Uich_L10n_Context::current() );
			return Uich_L10n_Native_Html::apply( $html, $values );
		}

		/**
		 * `wp` (1, the main query is done): the posts nearly every page of the
		 * request language reads (the queried post, the front page and the posts
		 * page, the WooCommerce pages), in the request language and every other
		 * one hreflang reads, in one units query.
		 *
		 * @return void
		 */
		public static function preload() {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang ) {
				return;
			}
			$queried = get_queried_object();
			$ids     = array_merge( array( $queried instanceof WP_Post ? (int) $queried->ID : 0 ), self::common_ids() ); // A term archive's ID is a term's.
			$ids     = array_values( array_filter( array_unique( $ids ) ) );
			if ( $ids ) {
				self::queue( $ids, array_merge( array( $lang ), array_keys( Uich_L10n_Languages::secondary() ) ) ); // Read with the next units read.
			}
		}

		/**
		 * The common pages (common_ids()) not read yet in every secondary language,
		 * for the request's first units read (Uich_L10n_Units::prefetch_bundle()).
		 *
		 * @return int[]
		 */
		public static function bundle_ids() {
			$out = array();
			foreach ( array_values( array_unique( array_filter( array_map( 'intval', self::common_ids() ) ) ) ) as $id ) {
				foreach ( array_keys( Uich_L10n_Languages::secondary() ) as $code ) {
					if ( ! isset( self::$loaded[ (string) $code ][ $id ] ) ) {
						$out[] = $id;
						break;
					}
				}
			}
			return $out;
		}

		/**
		 * Posts nearly every page reads: the front page, the posts page, the
		 * WooCommerce pages.
		 *
		 * @return int[]
		 */
		private static function common_ids() {
			$ids     = array( (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ) );
			$options = array();
			if ( function_exists( 'WC' ) ) {
				foreach ( array( 'cart', 'checkout', 'coming_soon', 'myaccount', 'shop', 'terms' ) as $page ) {
					$options[] = 'woocommerce_' . $page . '_page_id';
				}
				if ( function_exists( 'wp_prime_option_caches' ) ) {
					wp_prime_option_caches( $options ); // One query; the unset ones (coming soon, terms) would cost one each.
				}
				foreach ( $options as $name ) {
					$ids[] = (int) get_option( $name );
				}
			}
			return $ids;
		}

		/*
		-------------------------------------------------------------------
		 * Units.
		 * -----------------------------------------------------------------
		 */

		/**
		 * Load the gated units of many posts in one language: object cache first,
		 * then one query for the rest (value and source text together).
		 *
		 * @param int[]  $ids  Post IDs.
		 * @param string $lang Language code.
		 * @return void
		 */
		public static function load( array $ids, $lang ) {
			self::load_langs( $ids, array( (string) $lang ) );
		}

		/**
		 * Load the gated units of many posts in several languages with one query
		 * (a singular page: the request language and the others its hreflang
		 * reads). The same query reads the posts' exclusion meta (excluded()).
		 *
		 * @param int[]    $ids   Post IDs.
		 * @param string[] $langs Language codes.
		 * @return void
		 */
		public static function load_langs( array $ids, array $langs ) {
			global $wpdb;
			$want = array();
			foreach ( array_unique( array_map( 'strval', $langs ) ) as $lang ) {
				if ( '' === $lang || Uich_L10n_Languages::is_default( $lang ) ) {
					continue;
				}
				foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
					if ( $id > 0 && ! isset( self::$loaded[ $lang ][ $id ] ) ) {
						$want[ self::CACHE . $id . ':' . $lang ] = array( $id, $lang );
					}
				}
			}
			if ( ! $want ) {
				return;
			}
			// What earlier batches queued (queue()) rides on this read: one query, not one per batch.
			foreach ( self::$pending as $lang => $by_id ) {
				foreach ( array_keys( $by_id ) as $id ) {
					if ( ! isset( self::$loaded[ $lang ][ $id ] ) ) {
						$want[ self::CACHE . $id . ':' . $lang ] = array( (int) $id, (string) $lang );
					}
				}
			}
			self::$pending = array();
			foreach ( wp_cache_get_multiple( array_keys( $want ), Uich_L10n_Units::GROUP ) as $ck => $hit ) {
				if ( is_array( $hit ) && isset( $want[ $ck ] ) ) {
					list( $id, $lang ) = $want[ $ck ];
					Uich_L10n_Units::prime( 'post', $id, $lang, $hit );
					self::$loaded[ $lang ][ $id ] = true;
					unset( $want[ $ck ] );
				}
			}
			if ( ! $want ) {
				return;
			}
			$todo  = array();
			$codes = array();
			foreach ( $want as $pair ) {
				$todo[ $pair[0] ]  = true;
				$codes[ $pair[1] ] = true;
			}
			$todo   = array_keys( $todo );
			$codes  = array_keys( $codes );
			$table  = Uich_L10n_Schema::units_table();
			$in     = implode( ',', array_fill( 0, count( $todo ), '%d' ) );
			$lin    = implode( ',', array_fill( 0, count( $codes ), '%s' ) );
			$source = Uich_L10n_Schema::current() ? 'source, held' : 'NULL AS source, 0 AS held';
			$excl   = class_exists( 'Uich_L10n_Exclusions' ) ? Uich_L10n_Exclusions::META : '';
			++self::$queries;
			// Every state: the visible ones are shown, and the rest (pending) tell the safety net
			// which texts belong to these posts (owned_rows()), so it reads them again for none.
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tables from $wpdb / the schema; one placeholder per value.
			$sql = "SELECT object_id, lang, ukey, value, {$source}, state, source_hash FROM {$table} WHERE object_type = 'post' AND lang IN ({$lin}) AND object_id IN ({$in})";
			$arg = array_merge( $codes, $todo );
			if ( '' !== $excl ) {
				// The meta value is reduced to a literal ('1' / '0'), so the UNION never compares the units
				// table's collation with the core table's (they differ on older or migrated sites).
				$sql .= " UNION ALL SELECT post_id, '', '#excluded', IF( meta_value = '1', '1', '0' ), NULL, 0, '', '' FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id IN ({$in})";
				$arg  = array_merge( $arg, array( $excl ), $todo );
			}
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $arg ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- $sql built above from table names and placeholder lists only.
			// phpcs:enable
			self::ingest( (array) $rows, $want, $todo );
		}

		/**
		 * Posts load_slugs() primed with their slug alone: lang => { id => true }.
		 *
		 * @var array<string,array<int,bool>>
		 */
		private static $slim = array();

		/**
		 * Sitemaps: the slug unit alone of many posts in one
		 * language, and their exclusion meta, in one query, so get_permalink() in
		 * that language reads nothing more. load() would read every unit's value
		 * and source (the body text of 2,000 posts per sitemap page: 48 MB on 5k
		 * posts) to print an address. Posts already loaded keep their values.
		 * Never written to the object cache (partial); forget_slugs() drops what
		 * this primed once the addresses are built.
		 *
		 * @param int[]  $ids  Post IDs.
		 * @param string $lang Language code.
		 * @return void
		 */
		public static function load_slugs( array $ids, $lang ) {
			global $wpdb;
			$lang = (string) $lang;
			if ( '' === $lang || Uich_L10n_Languages::is_default( $lang ) ) {
				return;
			}
			$todo = array();
			foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
				if ( $id > 0 && ! isset( self::$loaded[ $lang ][ $id ] ) ) {
					$todo[] = $id;
				}
			}
			if ( ! $todo ) {
				return;
			}
			$table  = Uich_L10n_Schema::units_table();
			$in     = implode( ',', array_fill( 0, count( $todo ), '%d' ) );
			$source = Uich_L10n_Schema::current() ? 'source' : 'NULL AS source';
			$excl   = class_exists( 'Uich_L10n_Exclusions' ) ? Uich_L10n_Exclusions::META : '';
			++self::$queries;
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tables from $wpdb / the schema; one placeholder per value.
			$sql = "SELECT object_id, ukey, value, {$source}, state FROM {$table} WHERE object_type = 'post' AND lang = %s AND ukey = 'f:slug' AND object_id IN ({$in})";
			$arg = array_merge( array( $lang ), $todo );
			if ( '' !== $excl ) {
				$sql .= " UNION ALL SELECT post_id, '#excluded', IF( meta_value = '1', '1', '0' ), NULL, '' FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id IN ({$in})";
				$arg  = array_merge( $arg, array( $excl ), $todo );
			}
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $arg ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- $sql built above from table names and placeholder lists only.
			// phpcs:enable
			$found = array_fill_keys( $todo, array() );
			foreach ( (array) $rows as $row ) {
				$id = (int) $row['object_id'];
				if ( '#excluded' === $row['ukey'] ) {
					self::$excluded_meta_of[ $id ] = '1' === (string) $row['value'];
					continue;
				}
				if ( isset( $found[ $id ] ) && '' !== (string) $row['value'] && in_array( (string) $row['state'], Uich_L10n_Units::VISIBLE, true ) && Uich_L10n_Pipeline::render_ok( (string) $row['value'], $row['source'], 'f:slug' ) ) {
					$found[ $id ]['f:slug'] = (string) $row['value'];
				}
			}
			foreach ( $found as $id => $values ) {
				if ( ! isset( self::$excluded_meta_of[ $id ] ) ) {
					self::$excluded_meta_of[ $id ] = false;
				}
				Uich_L10n_Units::prime( 'post', (int) $id, $lang, $values );
				self::$loaded[ $lang ][ (int) $id ] = true;
				self::$slim[ $lang ][ (int) $id ]   = true;
			}
		}

		/**
		 * Drop what load_slugs() primed: a later read of those posts loads every unit.
		 *
		 * @param string $lang Language code.
		 * @return void
		 */
		public static function forget_slugs( $lang ) {
			$lang = (string) $lang;
			if ( empty( self::$slim[ $lang ] ) ) {
				return;
			}
			$ids = array_keys( self::$slim[ $lang ] );
			foreach ( $ids as $id ) {
				unset( self::$loaded[ $lang ][ $id ] );
			}
			Uich_L10n_Units::forget( 'post', $ids, $lang );
			unset( self::$slim[ $lang ] );
		}

		/**
		 * Hand rows of the units table (object_id, lang, ukey, value, source, state,
		 * source_hash; `#excluded` rows carry the exclusion meta) to the request memo,
		 * the units memo and the object cache, for the ( post, language ) pairs
		 * asked. Used by load_langs() and by the request's first units read
		 * (Uich_L10n_Units::prefetch_bundle(), common pages).
		 *
		 * @param array[] $rows Rows.
		 * @param array   $want cache key => array( post ID, language ).
		 * @param int[]   $todo Post IDs whose exclusion meta the rows carry.
		 * @return void
		 */
		public static function ingest( array $rows, array $want, array $todo ) {
			$found = array();
			foreach ( $want as $pair ) {
				$found[ $pair[1] ][ $pair[0] ]          = array();
				self::$all_rows[ $pair[1] ][ $pair[0] ] = array();
			}
			foreach ( $rows as $row ) {
				$id   = (int) $row['object_id'];
				$key  = (string) $row['ukey'];
				$val  = (string) $row['value'];
				$lang = (string) $row['lang'];
				if ( '#excluded' === $key ) {
					self::$excluded_meta_of[ $id ] = '1' === $val;
					continue;
				}
				if ( ! isset( $found[ $lang ][ $id ] ) ) {
					continue;
				}
				$state = isset( $row['state'] ) ? (string) $row['state'] : 'machine';
				if ( isset( $row['state'] ) ) {
					self::$all_rows[ $lang ][ $id ][] = array(
						'source_hash' => isset( $row['source_hash'] ) ? (string) $row['source_hash'] : '',
						'state'       => $state,
						'value'       => $val,
						'source'      => $row['source'],
						'held'        => isset( $row['held'] ) ? (int) $row['held'] : 0,
					);
				}
				if ( '' === $val || ! in_array( $state, Uich_L10n_Units::VISIBLE, true ) ) {
					continue;
				}
				if ( ! Uich_L10n_Pipeline::render_ok( $val, $row['source'], $key ) ) {
					self::$refused[ $id . ':' . $lang ][] = $key; // The render gate (spans, tags, handlers): the source text stays.
					continue;
				}
				if ( Uich_L10n_Units::moved( $key, $row ) ) {
					continue; // Other text moved into this position: the source text stays until it is translated (Uich_L10n_Units::shown()).
				}
				$found[ $lang ][ $id ][ $key ] = $val;
				if ( null !== $row['source'] ) {
					self::$sources[ $lang ][ $id ][ $key ] = (string) $row['source'];
				}
			}
			foreach ( $todo as $id ) {
				if ( ! isset( self::$excluded_meta_of[ $id ] ) ) {
					self::$excluded_meta_of[ $id ] = false; // Read: no exclusion meta.
				}
			}
			$cache = array();
			foreach ( $found as $lang => $by_id ) {
				foreach ( $by_id as $id => $values ) {
					Uich_L10n_Units::prime( 'post', (int) $id, $lang, $values );
					self::$loaded[ $lang ][ (int) $id ] = true;
					unset( self::$pending[ $lang ][ (int) $id ] );
					$cache[ self::CACHE . $id . ':' . $lang ] = $values;
				}
			}
			wp_cache_set_multiple( $cache, Uich_L10n_Units::GROUP );
		}

		/**
		 * Queue posts whose units the page will read soon (a loop's or a meta
		 * batch's posts): nothing is read now; the next units read of the request
		 * (load_langs()) takes them in the same query (one read where
		 * each batch used to cost one).
		 *
		 * @param int[]    $ids   Post IDs.
		 * @param string[] $langs Language codes.
		 * @return void
		 */
		public static function queue( array $ids, array $langs ) {
			foreach ( array_unique( array_map( 'strval', $langs ) ) as $lang ) {
				if ( '' === $lang || Uich_L10n_Languages::is_default( $lang ) ) {
					continue;
				}
				foreach ( $ids as $id ) {
					$id = (int) $id;
					if ( $id > 0 && ! isset( self::$loaded[ $lang ][ $id ] ) ) {
						self::$pending[ $lang ][ $id ] = true;
					}
				}
			}
		}

		/**
		 * Whether posts are queued for a language (Uich_L10n_Units::prefetch() reads them with its own).
		 *
		 * @param string $lang Language code.
		 * @return bool
		 */
		public static function has_pending( $lang ) {
			return ! empty( self::$pending[ (string) $lang ] );
		}

		/**
		 * Posts whose units this request loaded in a language (whole, not load_slugs()).
		 *
		 * @param string $lang Language code.
		 * @return int[]
		 */
		public static function loaded_ids( $lang ) {
			$lang = (string) $lang;
			if ( empty( self::$loaded[ $lang ] ) ) {
				return array();
			}
			return array_map( 'intval', array_keys( array_diff_key( self::$loaded[ $lang ], isset( self::$slim[ $lang ] ) ? self::$slim[ $lang ] : array() ) ) );
		}

		/**
		 * Whether a post's units are loaded or queued in a language.
		 *
		 * @param int    $id   Post ID.
		 * @param string $lang Language code.
		 * @return bool
		 */
		public static function is_known( $id, $lang ) {
			return isset( self::$loaded[ (string) $lang ][ (int) $id ] ) || isset( self::$pending[ (string) $lang ][ (int) $id ] );
		}

		/**
		 * Every row (all states) load_langs() read for posts in a language, for the
		 * safety net (Uich_L10n_Safety_Net::owned()): rows by post, and the posts
		 * this request has no rows for (their values came from the object cache,
		 * or they were never read).
		 *
		 * @param int[]  $ids  Post IDs.
		 * @param string $lang Language code.
		 * @return array{0: array[], 1: int[]} Rows { source_hash, state, value, source }, missing IDs.
		 */
		public static function owned_rows( array $ids, $lang ) {
			$rows    = array();
			$missing = array();
			foreach ( $ids as $id ) {
				$id = (int) $id;
				if ( isset( self::$all_rows[ (string) $lang ][ $id ] ) ) {
					$rows = array_merge( $rows, self::$all_rows[ (string) $lang ][ $id ] );
				} else {
					$missing[] = $id;
				}
			}
			return array( $rows, $missing );
		}

		/**
		 * Record every units row (all states) of one object in a language, read by
		 * another overlay's query (templates in the bundle, media), for owned_rows().
		 *
		 * @param int     $id   Object ID.
		 * @param string  $lang Language code.
		 * @param array[] $rows Rows { source_hash, state, value, source }.
		 * @return void
		 */
		public static function note_rows( $id, $lang, array $rows ) {
			self::$all_rows[ (string) $lang ][ (int) $id ] = $rows;
		}

		/**
		 * Forget the rows read for an object in a language (units were added without a value change).
		 *
		 * @param int    $id   Object ID.
		 * @param string $lang Language code.
		 * @return void
		 */
		public static function forget_rows( $id, $lang ) {
			unset( self::$all_rows[ (string) $lang ][ (int) $id ] );
		}

		/**
		 * Posts queued by queue(): lang => { id => true }.
		 *
		 * @var array<string,array<int,bool>>
		 */
		private static $pending = array();

		/**
		 * Every units row load_langs() read: lang => id => rows (owned_rows()).
		 *
		 * @var array<string,array<int,array[]>>
		 */
		private static $all_rows = array();

		/**
		 * Exclusion meta read with the units (load_langs()): post ID => excluded.
		 *
		 * @var array<int,bool>
		 */
		private static $excluded_meta_of = array();

		/**
		 * The gated units of one post in a language.
		 *
		 * @param int    $id   Post ID.
		 * @param string $lang Language code ('' = request language).
		 * @return array<string,string>
		 */
		public static function values( $id, $lang = '' ) {
			$lang = '' === (string) $lang ? Uich_L10n_Context::current() : (string) $lang;
			if ( (int) $id <= 0 || Uich_L10n_Languages::is_default( $lang ) ) {
				return array();
			}
			$own = self::live_override( (int) $id );
			if ( isset( $own[ $lang ] ) && ! $own[ $lang ] ) {
				return array(); // Switched off in this language: the source text, at the source's slug.
			}
			self::load( array( (int) $id ), $lang ); // Reads the exclusion meta too.
			if ( self::excluded( (int) $id ) ) {
				return array(); // Not translated: the source text, at the source's slug.
			}
			return Uich_L10n_Units::values( 'post', (int) $id, $lang );
		}

		/**
		 * One unit's value, null when none.
		 *
		 * @param int    $id   Post ID.
		 * @param string $key  Unit key.
		 * @param string $lang Language code ('' = request language).
		 * @return string|null
		 */
		public static function unit( $id, $key, $lang = '' ) {
			$values = self::values( (int) $id, $lang );
			return isset( $values[ $key ] ) && '' !== $values[ $key ] ? (string) $values[ $key ] : null;
		}

		/**
		 * The source text of a post's shown units in a language (what each value
		 * translates): from load(), or one query when the values came from the
		 * object cache.
		 *
		 * @param int    $id   Post ID.
		 * @param string $lang Language code.
		 * @return array<string,string> key => source text.
		 */
		public static function sources( $id, $lang ) {
			global $wpdb;
			$id     = (int) $id;
			$lang   = (string) $lang;
			$values = self::values( $id, $lang );
			if ( ! $values ) {
				return array();
			}
			if ( ! isset( self::$sources[ $lang ][ $id ] ) && Uich_L10n_Schema::current() ) {
				self::$sources[ $lang ][ $id ] = array();
				$table                         = Uich_L10n_Schema::units_table();
				$rows                          = $wpdb->get_results( $wpdb->prepare( "SELECT ukey, source FROM {$table} WHERE object_type = 'post' AND object_id = %d AND lang = %s", $id, $lang ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				foreach ( (array) $rows as $row ) {
					if ( null !== $row['source'] ) {
						self::$sources[ $lang ][ $id ][ (string) $row['ukey'] ] = (string) $row['source'];
					}
				}
			}
			return isset( self::$sources[ $lang ][ $id ] ) ? array_intersect_key( self::$sources[ $lang ][ $id ], $values ) : array();
		}

		/**
		 * Keys the span gate refused for a post (this request).
		 *
		 * @param int    $id   Post ID.
		 * @param string $lang Language code.
		 * @return string[]
		 */
		public static function refused( $id, $lang ) {
			return isset( self::$refused[ (int) $id . ':' . $lang ] ) ? self::$refused[ (int) $id . ':' . $lang ] : array();
		}

		/**
		 * `uichemy/l10n/units_changed`: drop the cached values of the object.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code, '' for all.
		 * @return void
		 */
		public static function units_changed( $type, $id = 0, $lang = '' ) {
			if ( 'post' !== $type || (int) $id <= 0 ) {
				return;
			}
			$langs = '' === (string) $lang ? array_keys( Uich_L10n_Languages::secondary( false ) ) : array( (string) $lang );
			foreach ( $langs as $code ) {
				if ( class_exists( 'Uich_SEO_AI' ) ) {
					// The language's cached agent page (Uich_L10n_Overlay_Raw::md_key()), only when it exists.
					$md = get_post_meta( (int) $id, Uich_SEO_AI::MD_META . '_' . sanitize_key( $code ), true );
					if ( '' !== $md ) {
						delete_post_meta( (int) $id, Uich_SEO_AI::MD_META . '_' . sanitize_key( $code ) );
					}
				}
				wp_cache_delete( self::CACHE . (int) $id . ':' . $code, Uich_L10n_Units::GROUP );
				unset( self::$loaded[ $code ][ (int) $id ], self::$fields[ (int) $id . ':' . $code ], self::$sources[ $code ][ (int) $id ], self::$all_rows[ $code ][ (int) $id ] );
				self::$content_memo = array();
			}
		}

		/**
		 * Test seam: forget the request memo.
		 *
		 * @return void
		 */
		public static function reset() {
			self::$loaded           = array();
			self::$refused          = array();
			self::$fields           = array();
			self::$queries          = 0;
			self::$excluded         = array();
			self::$excluded_meta    = null;
			self::$sources          = array();
			self::$posts            = array();
			self::$live_all         = null;
			self::$excluded_meta_of = array();
			self::$pending          = array();
			self::$all_rows         = array();
			self::$content_memo     = array();
			self::$slim             = array();
		}

		/**
		 * Whether a post is live in a language (see the class comment).
		 *
		 * @param int    $id   Source post ID.
		 * @param string $lang Language code.
		 * @return bool
		 */
		public static function live( $id, $lang ) {
			$post = self::post( (int) $id );
			if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
				return false;
			}
			if ( Uich_L10n_Languages::is_default( $lang ) ) {
				return true;
			}
			if ( self::excluded( (int) $id ) ) {
				return false;
			}
			$own = self::live_override( (int) $id );
			if ( isset( $own[ $lang ] ) ) {
				return (bool) $own[ $lang ];
			}
			self::load( array( (int) $id ), (string) $lang ); // With what is queued: one query.
			$values = Uich_L10n_Units::values( 'post', (int) $id, (string) $lang );
			return isset( $values['f:post_title'] ) && '' !== $values['f:post_title'];
		}

		/**
		 * Whether a post is excluded from translation: meta
		 * `_uich_l10n_exclude` = '1', or its address in the default language
		 * matches an address rule. One page for every language: an excluded
		 * post shows its source text in every language, is `noindex` there, its
		 * canonical is the default language's address, and it is left out of
		 * hreflang and the language's sitemap.
		 *
		 * @param int $id Post ID.
		 * @return bool
		 */
		public static function excluded( $id ) {
			$id = (int) $id;
			if ( $id <= 0 || ! class_exists( 'Uich_L10n_Exclusions' ) ) {
				return false;
			}
			if ( isset( self::$excluded[ $id ] ) ) {
				return self::$excluded[ $id ];
			}
			$meta = wp_cache_get( $id, 'post_meta' );
			if ( isset( self::$excluded_meta_of[ $id ] ) ) {
				$hit = self::$excluded_meta_of[ $id ];
			} elseif ( is_array( $meta ) ) {
				$hit = isset( $meta[ Uich_L10n_Exclusions::META ][0] ) && '1' === (string) $meta[ Uich_L10n_Exclusions::META ][0];
			} else {
				$hit = in_array( $id, self::excluded_meta_ids(), true ); // One query per request, not one per post.
			}
			if ( ! $hit && Uich_L10n_Exclusions::paths() ) {
				$url = self::link_in( $id, Uich_L10n_Languages::default_code() );
				$hit = '' !== $url && Uich_L10n_Exclusions::url_excluded( $url );
			}
			self::$excluded[ $id ] = $hit;
			return $hit;
		}

		/**
		 * A post's address in a language, built from the request's memo of the
		 * post: get_permalink( ID ) reads the post again when a third party
		 * emptied the runtime cache mid-page (Elementor does while it builds CSS:
		 * one query per post of an archive).
		 *
		 * @param int    $id   Post ID.
		 * @param string $lang Language code.
		 * @return string
		 */
		public static function link_in( $id, $lang ) {
			$post = self::post( (int) $id );
			if ( ! $post instanceof WP_Post ) {
				return '';
			}
			return (string) Uich_L10n_Links_Filter::in_lang(
				(string) $lang,
				function () use ( $post ) {
					return get_permalink( $post );
				}
			);
		}

		/**
		 * Posts excluded by their meta (one query, kept for the request).
		 *
		 * @return int[]
		 */
		private static function excluded_meta_ids() {
			global $wpdb;
			if ( null === self::$excluded_meta ) {
				self::$excluded_meta = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = '1'", Uich_L10n_Exclusions::META ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			return self::$excluded_meta;
		}

		/**
		 * Exclusion verdicts of this request: post ID => bool.
		 *
		 * @var array<int,bool>
		 */
		private static $excluded = array();

		/**
		 * Posts excluded by meta, null until read.
		 *
		 * @var int[]|null
		 */
		private static $excluded_meta = null;

		/**
		 * Posts switched off (0) or on (1) in a language by hand.
		 *
		 * @param string $lang Language code.
		 * @param int    $on   1 for the posts switched on, 0 for those switched off.
		 * @return int[]
		 */
		public static function live_ids( $lang, $on = 0 ) {
			$all = self::live_all();
			$out = array();
			foreach ( is_array( $all ) ? $all : array() as $id => $langs ) {
				if ( is_array( $langs ) && isset( $langs[ (string) $lang ] ) && (int) (bool) $langs[ (string) $lang ] === (int) $on ) {
					$out[] = (int) $id;
				}
			}
			return $out;
		}

		/**
		 * SQL condition: the post in column $col is live in a language (see live()):
		 * switched on by hand, or titled there and not switched off, and never
		 * excluded. Prepared; for posts of the translated types only.
		 *
		 * @param string $lang  Language code.
		 * @param string $col   Column holding the post ID.
		 * @param bool   $rules Also leave out posts excluded by an address rule (sitemaps and search:
		 *                      it reads every translated post's address once per change of posts or rules).
		 * @return string
		 */
		public static function live_sql( $lang, $col, $rules = false ) {
			global $wpdb;
			$table = Uich_L10n_Schema::units_table();
			$in    = implode( ',', array_fill( 0, count( Uich_L10n_Units::VISIBLE ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Table and column are ours; one %s per state.
			$sql = $wpdb->prepare( "{$col} IN ( SELECT object_id FROM {$table} WHERE object_type = 'post' AND lang = %s AND ukey = 'f:post_title' AND value <> '' AND state IN ({$in}) )", array_merge( array( (string) $lang ), Uich_L10n_Units::VISIBLE ) );
			$on  = self::live_ids( $lang, 1 );
			$off = self::live_ids( $lang, 0 );
			$sql = $on ? '( ' . $sql . " OR {$col} IN (" . implode( ',', array_map( 'intval', $on ) ) . ') )' : $sql;
			// Exclusion wins over a post switched on by hand, as in live().
			if ( $rules && class_exists( 'Uich_L10n_Exclusions' ) && Uich_L10n_Exclusions::paths() ) {
				$off = array_merge( $off, Uich_L10n_Exclusions::excluded_ids() );
			} elseif ( class_exists( 'Uich_L10n_Exclusions' ) ) {
				$sql = '( ' . $sql . $wpdb->prepare( " AND {$col} NOT IN ( SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = '1' ) )", Uich_L10n_Exclusions::META ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			return $off ? '( ' . $sql . " AND {$col} NOT IN (" . implode( ',', array_map( 'intval', array_unique( $off ) ) ) . ') )' : $sql;
		}

		/**
		 * The live option, read once per request from the autoloaded options (a
		 * third party may empty the runtime cache mid-page; it is not read again then).
		 *
		 * @return array
		 */
		private static function live_all() {
			if ( null === self::$live_all ) {
				// Written autoloaded (set_live(), forget_live(), the schema install): read from the
				// autoloaded options, so a normal site asks nothing.
				$auto = wp_load_alloptions();
				if ( isset( $auto[ self::OPTION_LIVE ] ) ) {
					$all = maybe_unserialize( $auto[ self::OPTION_LIVE ] );
				} else {
					// Not autoloaded (an autoload optimiser, an import): read it anyway, or every page
					// switched off would be live again. The schema install creates it
					// autoloaded, so a site pays this query only when something changed that.
					$missing = wp_cache_get( 'notoptions', 'options' );
					$all     = is_array( $missing ) && isset( $missing[ self::OPTION_LIVE ] ) ? array() : get_option( self::OPTION_LIVE, array() );
				}
				self::$live_all = is_array( $all ) ? $all : array();
			}
			return self::$live_all;
		}

		/**
		 * The live option this request (null until read).
		 *
		 * @var array|null
		 */
		private static $live_all = null;

		/**
		 * Posts this request handled: ID => WP_Post (kept when a third party
		 * empties the runtime cache mid-page).
		 *
		 * @var array<int,WP_Post>
		 */
		private static $posts = array();

		/**
		 * A post, from this request's memo first (posts the request's queries
		 * returned stay known when a third party empties the runtime cache).
		 *
		 * @param int $id Post ID.
		 * @return WP_Post|null
		 */
		public static function known_post( $id ) {
			return self::post( (int) $id );
		}

		/**
		 * A post, from this request's memo first.
		 *
		 * @param int $id Post ID.
		 * @return WP_Post|null
		 */
		private static function post( $id ) {
			$id = (int) $id;
			if ( ! array_key_exists( $id, self::$posts ) ) {
				$post               = get_post( $id );
				self::$posts[ $id ] = $post instanceof WP_Post ? $post : null; // A missing post is asked once (core does not cache a miss).
			}
			return self::$posts[ $id ];
		}

		/**
		 * A post's live overrides: lang => 0|1 (autoloaded option, no query).
		 *
		 * @param int $id Post ID.
		 * @return array<string,int>
		 */
		public static function live_override( $id ) {
			$all = self::live_all();
			return is_array( $all ) && isset( $all[ (int) $id ] ) && is_array( $all[ (int) $id ] ) ? $all[ (int) $id ] : array();
		}

		/**
		 * Set (1 / 0) or clear (null) a post's live override in a language.
		 *
		 * @param int      $id   Post ID.
		 * @param string   $lang Language code.
		 * @param int|null $on   1, 0, or null for the default rule.
		 * @return void
		 */
		public static function set_live( $id, $lang, $on ) {
			if ( class_exists( 'Uich_L10n_Compat_Cache' ) ) {
				Uich_L10n_Compat_Cache::watch_live( (int) $id, array( (string) $lang ) );
			}
			$before = Uich_L10n_Links_Filter::permalink_in( (int) $id, (string) $lang );
			$done   = self::change_live(
				static function ( array $all ) use ( $id, $lang, $on ) {
					if ( null === $on ) {
						unset( $all[ (int) $id ][ (string) $lang ] );
						if ( empty( $all[ (int) $id ] ) ) {
							unset( $all[ (int) $id ] );
						}
					} else {
						$all[ (int) $id ][ (string) $lang ] = $on ? 1 : 0;
					}
					return $all;
				}
			);
			if ( ! $done ) {
				self::schedule_live_retry( (int) $id, (string) $lang, $on ); // Busy: done again in 30 seconds.
				return;
			}
			self::clear_live_retries( (int) $id, (string) $lang ); // This value is the latest: an older waiting one is dropped.
			Uich_L10n_Units::flush( 'post', (int) $id, (string) $lang );
			self::purge( (int) $id, (string) $lang, array( $before ) ); // The address may change (its slug there).
			if ( class_exists( 'Uich_L10n_Compat_Cache' ) ) {
				Uich_L10n_Compat_Cache::live_changed( (int) $id, array( (string) $lang ) ); // Other languages' hreflang.
			}
		}

		/*
		-------------------------------------------------------------------
		 * Render filters.
		 * -----------------------------------------------------------------
		 */

		/**
		 * `the_title`.
		 *
		 * @param string $title Title.
		 * @param int    $id    Post ID.
		 * @return string
		 */
		public function the_title( $title, $id = 0 ) {
			$post = self::shown( (int) $id );
			return $post ? self::title_of( $title, $post ) : $title;
		}

		/**
		 * `single_post_title` (the document title of a single post).
		 *
		 * @param string       $title Title.
		 * @param WP_Post|null $post  Post.
		 * @return string
		 */
		public function single_post_title( $title, $post = null ) {
			return $post instanceof WP_Post && self::is_overlay( $post ) && '' !== Uich_L10n_Overlays::lang() ? self::title_of( $title, $post ) : $title;
		}

		/**
		 * `the_content` (priority 1, before do_blocks()): block and classic units.
		 *
		 * @param string $content Content.
		 * @return string
		 */
		public function the_content( $content ) {
			$post = '' === Uich_L10n_Overlays::lang() ? null : get_post();
			if ( ! $post instanceof WP_Post || ! self::is_overlay( $post ) || ( (string) $content !== $post->post_content && ! self::same_text( $content, $post->post_content ) ) ) {
				return $content;
			}
			return self::content_in( $post, (string) $content );
		}

		/**
		 * `content_pagination` (1): the pages core splits a post into (setup_postdata()),
		 * cut from its content in the request language. A post with a more or
		 * nextpage tag reaches `the_content` as one page of its content, which
		 * the_content() above cannot match to its units (positional); feeds print
		 * that page (`content:encoded`). Posts without either tag are
		 * left to the_content().
		 *
		 * @param string[] $pages Pages of the stored content.
		 * @param WP_Post  $post  Post.
		 * @return string[]
		 */
		public function content_pages( $pages, $post = null ) {
			if ( '' === Uich_L10n_Overlays::lang() || ! is_array( $pages ) || ! $post instanceof WP_Post || ! self::is_overlay( $post ) ) {
				return $pages;
			}
			// Every post, not only paged ones: get_the_content() reads these pages without
			// `the_content` (a builder's or theme's excerpt, an SEO plugin's description, a
			// "read more" teaser), so the language's text has to be in them already.
			$stored  = (string) $post->post_content;
			$content = self::content_in( $post, $stored );
			if ( $content === $stored ) {
				return $pages;
			}
			// The same split as WP_Query::generate_postdata().
			if ( false !== strpos( $content, '<!--nextpage-->' ) ) {
				$content = str_replace( array( "\n<!--nextpage-->\n", "\n<!--nextpage-->", "<!--nextpage-->\n" ), '<!--nextpage-->', $content );
				$content = str_replace( array( '<!-- wp:nextpage -->', '<!-- /wp:nextpage -->' ), '', $content );
				if ( 0 === strpos( $content, '<!--nextpage-->' ) ) {
					$content = substr( $content, 15 );
				}
				$next = explode( '<!--nextpage-->', $content );
			} else {
				$next = array( $content );
			}
			return count( $next ) === count( $pages ) ? $next : $pages;
		}

		/**
		 * A post's stored content with its block and classic units written in
		 * (the request language). Builders that keep their content elsewhere
		 * (Elementor, Bricks) are left alone.
		 *
		 * @param WP_Post $post    Post.
		 * @param string  $content Its stored content (or a page of it).
		 * @return string
		 */
		public static function content_in( WP_Post $post, $content ) {
			$values = self::values( $post->ID );
			$texts  = false;
			foreach ( array_keys( $values ) as $key ) {
				if ( 0 === strpos( (string) $key, 't:' ) ) {
					$texts = true;
					break;
				}
			}
			if ( ! $texts ) {
				return $content; // Nothing to write in: no builder lookup (it reads the post again when a third party emptied the runtime cache).
			}
			$memo = (int) $post->ID . ':' . Uich_L10n_Context::current() . ':' . md5( (string) $content );
			if ( isset( self::$content_memo[ $memo ] ) ) {
				return self::$content_memo[ $memo ];
			}
			$builder = class_exists( 'Uich_L10n_Extract_Post' ) ? Uich_L10n_Extract_Post::builder( $post->ID ) : '';
			if ( class_exists( 'Uich_L10n_Document' ) && Uich_L10n_Document::CB === $builder ) {
				return $content; // A Composer builder document: its sections.
			}
			$next = (string) $content;
			if ( 'elementor' === $builder || 'bricks' === $builder ) {
				// The builder renders the page from its own data; the stored content is its plain
				// copy (excerpts, search results, feeds and SEO descriptions are made from it):
				// its texts by their words.
				$out = class_exists( 'Uich_L10n_Native_Html' ) ? Uich_L10n_Native_Html::apply( $next, $values ) : $next;
				self::$content_memo[ $memo ] = $out;
				return $out;
			}
			// Stored content: first every text by its words as it shows (a heading's own context
			// is still the original's here, so a text kept apart under one heading, `~ctx`, finds
			// its row); then what the block readers find in markup and attributes the rendered
			// page would not show the same way (classic paragraphs, block attributes).
			if ( $texts && class_exists( 'Uich_L10n_Native_Html' ) ) {
				$next = Uich_L10n_Native_Html::apply( $next, $values );
			}
			$next = Uich_L10n_Block_Units::apply( $next, $values );
			if ( class_exists( 'Uich_L10n_Block_Attr_Units' ) ) {
				$next = Uich_L10n_Block_Attr_Units::apply( $next, $values );
			}
			self::$content_memo[ $memo ] = $next; // The pages, the excerpt and the_content of one post write it once.
			return $next;
		}


		/**
		 * The `content_in()` results of this request: "id:lang:md5(content)" => content.
		 *
		 * @var array<string,string>
		 */
		private static $content_memo = array();

		/**
		 * `get_the_excerpt`: a hand-written excerpt.
		 *
		 * @param string       $excerpt Excerpt.
		 * @param WP_Post|null $post    Post.
		 * @return string
		 */
		public function get_the_excerpt( $excerpt, $post = null ) {
			if ( '' === Uich_L10n_Overlays::lang() || ! $post instanceof WP_Post || '' === (string) $post->post_excerpt || ! self::is_overlay( $post ) || ! self::same_text( $excerpt, $post->post_excerpt ) ) {
				return $excerpt;
			}
			$t = self::unit( $post->ID, 'f:post_excerpt' );
			return null === $t ? $excerpt : $t;
		}

		/**
		 * `get_the_excerpt` (9, before core's wp_trim_excerpt() at 10): a post
		 * without a hand-written excerpt gets the automatic one built from its
		 * content in the request language. Core's own trimming runs on
		 * a copy of the post whose content has the translations written in
		 * (content_in()); the stored post and the post cache are not touched.
		 *
		 * @param string       $excerpt Excerpt so far.
		 * @param WP_Post|null $post    Post.
		 * @return string
		 */
		public function auto_excerpt( $excerpt, $post = null ) {
			if ( '' === Uich_L10n_Overlays::lang() || ! $post instanceof WP_Post || '' !== trim( (string) $excerpt ) || '' !== (string) $post->post_excerpt || post_password_required( $post ) || ! self::is_overlay( $post ) ) {
				return $excerpt;
			}
			$content = self::content_in( $post, (string) $post->post_content );
			if ( $content === (string) $post->post_content ) {
				return $excerpt; // Nothing translated in its content: core builds it.
			}
			$copy               = clone $post;
			$copy->post_content = $content;
			return wp_trim_excerpt( '', $copy );
		}

		/**
		 * `get_post_metadata` (priority 5): Elementor data, Elementor's element
		 * cache, custom fields.
		 *
		 * @param mixed  $value   Short-circuit value.
		 * @param int    $post_id Post ID.
		 * @param string $key     Meta key.
		 * @param bool   $single  Single.
		 * @return mixed
		 */
		public function meta( $value, $post_id, $key = '', $single = false ) {
			if ( null !== $value || self::$reading || '' === (string) $key ) {
				return $value;
			}
			if ( '_' === $key[0] && '_elementor_data' !== $key && '_elementor_element_cache' !== $key && 0 !== strpos( $key, '_uichemy_' ) ) {
				return $value; // Plugins' private keys are never translated (below): no work for the hundreds of them a page reads.
			}
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang ) {
				return $value;
			}
			$type = self::known_type( (int) $post_id, $lang );
			if ( '' === $type && '_' !== $key[0] ) {
				// A post this request has not loaded (get_field() of another post, a widget reading a
				// page's field): its type costs one query, once. Without a persistent
				// object cache the post cache is empty here; with one, it was filled by earlier visits.
				$post = self::post( (int) $post_id );
				$type = $post instanceof WP_Post ? (string) $post->post_type : '';
			}
			if ( ( 'elementor_library' === $type || in_array( $type, Uich_L10n_Languages::THEME_POST_TYPES, true ) ) && ( '_elementor_data' === $key || '_elementor_element_cache' === $key ) ) {
				// An Elementor global widget or theme-builder template: one template for every language, its units on it.
				self::$reading = true;
				try {
					$widget = Uich_L10n_Languages::is_global_widget( (int) $post_id );
				} finally {
					self::$reading = false;
				}
				if ( ! $widget ) {
					return $value;
				}
			} elseif ( ! self::is_type( $type ) ) {
				return $value;
			}
			if ( '_elementor_element_cache' === $key ) {
				return array( '' ); // Never one language's cached markup for another.
			}
			if ( '_elementor_data' === $key ) {
				return $value; // Elementor's widgets are translated in what they render (native_elementor()).
			}
			if ( '_' === $key[0] && 0 !== strpos( $key, '_uichemy_' ) ) {
				return $value; // Field values are stored under their names (plugins' private keys aside).
			}
			$fields = self::fields( (int) $post_id, $lang );
			return array_key_exists( $key, $fields ) ? array( $fields[ $key ] ) : $value;
		}

		/**
		 * `update_post_metadata` / `add_post_metadata` (5): Elementor's document
		 * element cache is never written on a secondary request. Elementor keeps
		 * the data of dynamic elements in it (`[elementor-element data=…]`, base64
		 * of the element settings), so a French render would store French settings
		 * that every language reads next (found in this spike: the English page
		 * showed "[fr]" text). The write is skipped (reported as done).
		 *
		 * @param mixed  $check   Short-circuit value.
		 * @param int    $post_id Post ID.
		 * @param string $key     Meta key.
		 * @return mixed
		 */
		public function no_cache_write( $check, $post_id, $key = '' ) {
			if ( null !== $check || '_elementor_element_cache' !== $key || '' === Uich_L10n_Overlays::lang() ) {
				return $check;
			}
			$post = wp_cache_get( (int) $post_id, 'posts' );
			$type = is_object( $post ) && isset( $post->post_type ) ? (string) $post->post_type : (string) get_post_type( (int) $post_id );
			return self::is_type( $type ) ? true : $check;
		}

		/**
		 * `elementor/element/is_dynamic_content` (late): no element cache on a
		 * secondary request in overlay mode (the cache is per post, not per language).
		 *
		 * @param bool $dynamic Verdict so far.
		 * @return bool
		 */
		public function no_element_cache( $dynamic ) {
			return $dynamic || '' !== Uich_L10n_Overlays::lang();
		}

		/**
		 * `wp_robots`: a post not live in the request language is not indexed there.
		 *
		 * @param array $robots Directives.
		 * @return array
		 */
		public function robots( $robots ) {
			$lang = Uich_L10n_Overlays::lang();
			$id   = is_singular() ? (int) get_queried_object_id() : 0;
			if ( '' !== $lang && $id > 0 && ( self::is_overlay( $id ) || self::excluded_product( $id ) ) && ! self::live( $id, $lang ) ) {
				$robots['noindex'] = true;
				$robots['follow']  = true;
				unset( $robots['index'] );
			}
			return $robots;
		}

		/**
		 * `get_canonical_url`: a post that is not live in the request language
		 * (switched off, excluded, or without a translated title) points to its
		 * address in the default language.
		 *
		 * @param string  $url  Canonical URL.
		 * @param WP_Post $post Post.
		 * @return string
		 */
		public function canonical( $url, $post = null ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || ! $url || ! $post instanceof WP_Post || ! ( self::is_overlay( $post ) || self::excluded_product( (int) $post->ID ) ) || self::live( $post->ID, $lang ) ) {
				return $url;
			}
			return self::link_in( (int) $post->ID, Uich_L10n_Languages::default_code() );
		}

		/**
		 * A WooCommerce product kept in the original ("Don't translate" or an address rule): like an
		 * excluded page, `noindex` in the other languages with its original address as canonical.
		 *
		 * @param int $id Post ID.
		 * @return bool
		 */
		private static function excluded_product( $id ) {
			return 'product' === get_post_type( (int) $id ) && self::excluded( (int) $id );
		}

		/**
		 * `get_pages`: the page list block (core/page-list) prints
		 * `$page->post_title` without the_title. The list gets copies of the
		 * page objects with the translated title (one units query for the list);
		 * the objects in the post cache are never touched (get_post() hands out
		 * new objects, and these clones are not cached).
		 *
		 * @param WP_Post[] $pages Pages.
		 * @return WP_Post[]
		 */
		public function pages( $pages ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || ! is_array( $pages ) || ! $pages ) {
				return $pages;
			}
			$ids = array();
			foreach ( $pages as $page ) {
				if ( $page instanceof WP_Post && self::is_type( $page->post_type ) ) {
					$ids[] = (int) $page->ID;
				}
			}
			if ( ! $ids ) {
				return $pages;
			}
			self::load( $ids, $lang );
			foreach ( $pages as $i => $page ) {
				$t = $page instanceof WP_Post && in_array( (int) $page->ID, $ids, true ) ? self::unit( $page->ID, 'f:post_title', $lang ) : null;
				if ( null !== $t ) {
					$copy             = clone $page;
					$copy->post_title = $t;
					$pages[ $i ]      = $copy;
				}
			}
			return $pages;
		}

		/*
		-------------------------------------------------------------------
		 * Prefetch: one query per batch.
		 * -----------------------------------------------------------------
		 */

		/**
		 * `the_posts`: the overlay posts of a query, and their parents (links).
		 *
		 * @param WP_Post[]     $posts Posts.
		 * @param WP_Query|null $query Query.
		 * @return WP_Post[]
		 */
		public function prefetch_posts( $posts, $query = null ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || ! is_array( $posts ) || ! $posts ) {
				return $posts;
			}
			$ids     = array();
			$main    = $query instanceof WP_Query && $query->is_main_query();
			$parents = array();
			foreach ( $posts as $post ) {
				if ( $main && $post instanceof WP_Post && ! self::is_type( $post->post_type ) ) {
					$ids[] = (int) $post->ID; // A product, a template: their units come with the same query.
					continue;
				}
				if ( $post instanceof WP_Post && self::is_type( $post->post_type ) ) {
					$ids[]                          = (int) $post->ID;
					self::$posts[ (int) $post->ID ] = $post;
					if ( $post->post_parent ) {
						$parents[] = $post;
					}
				}
			}
			if ( $parents ) {
				$ids = array_merge( $ids, self::ancestors( $parents ) );
			}
			// The main query: with it, in one query, the pages nearly every page reads, in every
			// language hreflang reads (the queried post and the posts page's alternates), and the
			// posts a singular post's fields point at (relation targets: their addresses).
			$langs = array();
			if ( $main ) {
				$langs = array_keys( Uich_L10n_Languages::secondary() );
				$ids   = array_merge( $ids, self::common_ids() );
				if ( 1 === count( $posts ) && $posts[0] instanceof WP_Post && self::is_type( $posts[0]->post_type ) ) {
					$ids = array_merge( $ids, self::related_ids( (int) $posts[0]->ID ) );
				}
			}
			// Queued: read with the next units read of the request, with the other batches.
			self::queue( array_values( array_filter( array_unique( $ids ) ) ), array_merge( array( $lang ), $langs ) );
			return $posts;
		}

		/**
		 * The ancestors of several posts, their rows read level by level (one
		 * query per level for the parents not in the post cache, instead of one
		 * per parent).
		 *
		 * @param WP_Post[] $posts Posts with a parent.
		 * @return int[] Ancestor IDs.
		 */
		private static function ancestors( array $posts ) {
			$level = array();
			foreach ( $posts as $post ) {
				$level[] = (int) $post->post_parent;
			}
			for ( $depth = 0; $level && $depth < 10; $depth++ ) {
				$level = array_values( array_unique( array_filter( $level ) ) );
				if ( function_exists( '_prime_post_caches' ) ) {
					_prime_post_caches( $level, false, false );
				}
				$next = array();
				foreach ( $level as $id ) {
					$row = wp_cache_get( $id, 'posts' );
					if ( is_object( $row ) && ! empty( $row->post_parent ) ) {
						$next[] = (int) $row->post_parent;
					}
				}
				$level = $next;
			}
			$out = array();
			foreach ( $posts as $post ) {
				$out = array_merge( $out, array_map( 'intval', get_post_ancestors( $post ) ) );
			}
			return $out;
		}

		/**
		 * Post IDs a post's custom fields hold (a relation, a page link): every
		 * meta value that is a positive integer, or a list of them (at most
		 * RELATED_MAX). Read from the meta cache core fills for the main query;
		 * IDs of other objects cost nothing (the units query finds no row).
		 *
		 * @param int $id Post ID.
		 * @return int[]
		 */
		private static function related_ids( $id ) {
			$out  = array();
			$meta = get_post_meta( (int) $id ); // Every key: the meta filter leaves an empty key alone.
			foreach ( is_array( $meta ) ? $meta : array() as $key => $values ) {
				if ( 0 === strpos( (string) $key, '_edit_' ) || '_thumbnail_id' === $key ) {
					continue; // Lock / last editor (users), the image (the media overlay reads it).
				}
				foreach ( (array) $values as $raw ) {
					$value = maybe_unserialize( $raw );
					foreach ( is_array( $value ) ? $value : array( $value ) as $item ) {
						if ( ( is_int( $item ) || ( is_string( $item ) && ctype_digit( $item ) && strlen( $item ) < 19 ) ) && (int) $item > 0 && (int) $item !== (int) $id ) {
							$out[ (int) $item ] = true;
						}
					}
				}
				if ( count( $out ) >= self::RELATED_MAX ) {
					break;
				}
			}
			return array_slice( array_keys( $out ), 0, self::RELATED_MAX );
		}

		/**
		 * Most relation targets related_ids() hands the main query's units read.
		 */
		const RELATED_MAX = 50;

		/**
		 * `update_post_metadata_cache`: a batch of posts whose meta loads together
		 * (menus, block loops, _prime_post_caches()) gets its units in one query.
		 *
		 * @param mixed $check      Short-circuit value (unchanged).
		 * @param int[] $object_ids Post IDs.
		 * @return mixed
		 */
		public function prefetch_batch( $check, $object_ids = array() ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || ! is_array( $object_ids ) || ! $object_ids ) {
				return $check;
			}
			$ids = array();
			foreach ( $object_ids as $id ) {
				$post = wp_cache_get( (int) $id, 'posts' );
				if ( is_object( $post ) && isset( $post->post_type ) && self::is_type( (string) $post->post_type ) ) {
					$ids[] = (int) $id;
				}
			}
			if ( $ids ) {
				self::queue( $ids, array( $lang ) ); // Read with the next units read (one query for every batch before it).
			}
			return $check;
		}

		/*
		-------------------------------------------------------------------
		 * Helpers.
		 * -----------------------------------------------------------------
		 */

		/**
		 * Whether a post is an overlay object of the mode.
		 *
		 * @param WP_Post|int $post Post.
		 * @return bool
		 */
		public static function is_overlay( $post ) {
			$post = is_numeric( $post ) ? self::post( (int) $post ) : get_post( $post );
			if ( ! $post instanceof WP_Post ) {
				return false;
			}
			return self::is_type( $post->post_type ) || ( ( 'elementor_library' === $post->post_type || in_array( $post->post_type, Uich_L10n_Languages::THEME_POST_TYPES, true ) ) && Uich_L10n_Languages::is_global_widget( $post ) );
		}

		/**
		 * Whether posts of a type are translated (one post for every language).
		 *
		 * @param string $type Post type.
		 * @return bool
		 */
		public static function is_type( $type ) {
			return '' !== (string) $type && in_array( (string) $type, Uich_L10n_Languages::post_types(), true );
		}

		/**
		 * A post's type without a query when the request already knows the post:
		 * the post cache, or the units this request loaded for it. Third-party
		 * code may empty the runtime cache mid-page (wp_cache_flush_runtime(),
		 * e.g. Elementor's global classes repository while CSS is built); a post
		 * whose units are loaded is then read again (one query), never dropped.
		 *
		 * @param int    $id   Post ID.
		 * @param string $lang Language code.
		 * @return string '' when unknown.
		 */
		private static function known_type( $id, $lang ) {
			$row = wp_cache_get( (int) $id, 'posts' );
			if ( is_object( $row ) && isset( $row->post_type ) ) {
				return (string) $row->post_type;
			}
			if ( isset( self::$posts[ (int) $id ] ) ) {
				return (string) self::$posts[ (int) $id ]->post_type;
			}
			if ( ! self::is_known( (int) $id, (string) $lang ) && self::queried_id() !== (int) $id ) {
				return '';
			}
			$post = self::post( (int) $id );
			return $post instanceof WP_Post ? (string) $post->post_type : '';
		}

		/**
		 * The main query's queried post ID (0 when none or not yet known).
		 *
		 * @return int
		 */
		private static function queried_id() {
			global $wp_query;
			return $wp_query instanceof WP_Query && $wp_query->queried_object instanceof WP_Post ? (int) $wp_query->queried_object->ID : 0; // Not a term archive's term ID.
		}

		/**
		 * The overlay post a title filter is about, when it is loaded (the
		 * callers of the_title() hold the post; a row of a custom list that is
		 * not loaded is left alone: no query per title).
		 *
		 * @param int $id Post ID.
		 * @return WP_Post|null
		 */
		private static function shown( $id ) {
			if ( $id <= 0 || '' === Uich_L10n_Overlays::lang() ) {
				return null;
			}
			if ( ! self::is_type( self::known_type( $id, Uich_L10n_Overlays::lang() ) ) ) {
				return null;
			}
			$post = self::post( $id );
			return $post instanceof WP_Post && self::is_overlay( $post ) ? $post : null;
		}

		/**
		 * A title with the translation in place of the stored title (core's
		 * "Private: %s" / "Protected: %s" wrappers kept).
		 *
		 * @param string  $title Title as filtered so far.
		 * @param WP_Post $post  Post.
		 * @return string
		 */
		private static function title_of( $title, WP_Post $post ) {
			$t = self::unit( $post->ID, 'f:post_title' );
			if ( null === $t ) {
				return $title;
			}
			$raw = (string) $post->post_title;
			if ( (string) $title === $raw ) {
				return $t;
			}
			$at = '' === $raw ? false : strpos( (string) $title, $raw );
			return false === $at ? $title : substr_replace( (string) $title, $t, $at, strlen( $raw ) );
		}

		/**
		 * The translated field meta of a post in a language (built once per request).
		 *
		 * @param int    $id   Post ID.
		 * @param string $lang Language code.
		 * @return array<string,mixed> meta key => value
		 */
		private static function fields( $id, $lang ) {
			$memo = $id . ':' . $lang;
			if ( isset( self::$fields[ $memo ] ) ) {
				return self::$fields[ $memo ];
			}
			self::$fields[ $memo ] = array();
			$values                = self::values( $id, $lang );
			$has                   = array(
				'fld'  => false,
				'meta' => false,
			);
			foreach ( array_keys( $values ) as $key ) {
				if ( 0 === strpos( (string) $key, 'fld:' ) ) {
					$has['fld'] = true;
				} elseif ( 0 === strpos( (string) $key, 'f:meta:' ) && 0 !== strpos( (string) $key, 'f:meta:_uichemy_seo.' ) ) {
					$has['meta'] = true;
				}
			}
			if ( ! $has['fld'] && ! $has['meta'] ) {
				return array(); // Nothing translated: no field walk on this post.
			}
			self::$reading = true;
			try {
				$out = array();
				if ( $has['fld'] && class_exists( 'Uich_L10n_Field_Units' ) ) {
					$out = Uich_L10n_Field_Units::build( $id, $lang, $values );
				}
				if ( $has['meta'] && class_exists( 'Uich_L10n_Meta_Fields' ) ) {
					$out = array_merge( $out, Uich_L10n_Meta_Fields::translated( $id, $values ) );
				}
			} finally {
				self::$reading = false;
			}
			self::$fields[ $memo ] = $out;
			return $out;
		}

		/**
		 * Whether a filtered value still is the source (same text).
		 *
		 * @param string $value  Value.
		 * @param string $source Source.
		 * @return bool
		 */
		private static function same_text( $value, $source ) {
			return Uich_L10n_Hash::normalize( wp_strip_all_tags( (string) $value ) ) === Uich_L10n_Hash::normalize( wp_strip_all_tags( (string) $source ) );
		}
	}
}

require_once __DIR__ . '/class-uich-l10n-overlay-raw.php';
