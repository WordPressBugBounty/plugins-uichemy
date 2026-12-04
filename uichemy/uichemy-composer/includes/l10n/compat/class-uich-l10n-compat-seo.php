<?php
/**
 * UiChemy Multilingual: Yoast SEO and Rank Math on secondary-language pages
 * (one page for every language).
 *
 * Both plugins build the page title from the post's stored title (their own
 * index, not `the_title`), so on /fr/ the document title, og:title,
 * twitter:title and the schema `name` / `headline` kept the source title. On
 * a secondary-language request this class swaps the queried object's source
 * title for its title in that language (whatever the overlay of the object
 * shows: `get_the_title()`, which already went through the span gate) in
 * those strings, through each plugin's public filters:
 *   - Yoast SEO: `wpseo_title`, `wpseo_opengraph_title`, `wpseo_twitter_title`,
 *     `wpseo_schema_graph`, `wpseo_canonical`, `wpseo_opengraph_url`;
 *   - Rank Math: `rank_math/frontend/title`,
 *     `rank_math/opengraph/facebook/og_title`,
 *     `rank_math/opengraph/twitter/twitter_title`, `rank_math/json_ld`,
 *     `rank_math/frontend/robots`.
 * Only the source title is replaced: a title a person wrote in the plugin
 * (its own SEO title field) is printed as written.
 *
 * Descriptions: a description the plugin derived from the post (its excerpt,
 * or the start of its text when there is none) is replaced with the same
 * text in the request language (`get_the_excerpt()`, or the content with its
 * units written in), cut to the same length. When the plugin took a later part of the text (Rank
 * Math: the first paragraph of a page that starts with a heading), the same
 * paragraphs of the translated text are used. A page whose text
 * comes from a page builder (Elementor; Composer sections inside it) keeps
 * only the builder's plain copy in its content: there, each of the page's
 * texts is replaced in that copy by the translation the page shows (its gated
 * units), so the plugin's derived text maps the same way. A description a person wrote
 * in the plugin does not match and stays (Yoast: `wpseo_metadesc`,
 * `wpseo_opengraph_desc`, `wpseo_twitter_description`; Rank Math:
 * `rank_math/frontend/description`, `…/facebook/og_description`,
 * `…/twitter/twitter_description`; schema `description`).
 *
 * Robots: a page that is not live in the request language
 * (excluded, switched off, or without a translated title) is `noindex,
 * follow` there. Core's `wp_robots` carries that (Uich_L10n_Overlay_Posts::robots()),
 * and Yoast follows it (its canonical stays the default language's address).
 * Rank Math prints its own robots, so the same rule is applied to it; Rank
 * Math then prints no canonical on that page (its own rule for noindex
 * pages): with Rank Math, the default-language canonical is not printed (documented limit).
 * Yoast's robots string is left alone: changing it makes Yoast
 * drop the canonical as well. og:url on such a page is the default-language
 * address, as the canonical (`wpseo_opengraph_url`, `rank_math/opengraph/url`).
 *
 * Sitemaps: the language sitemaps (Uich_L10n_Sitemap_Provider) leave
 * out the post types and taxonomies the plugin keeps out of its sitemaps or
 * marks noindex (sitemap_allows()) and the posts it marks noindex
 * (sitemap_post_sql()).
 *
 * Yoast's index: Yoast stores a post's address in its own table the first
 * time it builds the page's data. Built on a secondary-language request, that address was the
 * language's, and the default-language page then printed it as its canonical (/sample-page/
 * pointing to /fr/fr-sample-page/). Yoast does not store what it builds on a secondary-language
 * request (`wpseo_should_save_indexable`), and on a default-language request a canonical, og:url
 * or sitemap address in another language (a row stored before this fix) is mapped back to the
 * default language's address. Nothing else runs on default-language requests, so the source
 * pages are unchanged.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Compat_Seo' ) ) {

	/**
	 * SEO plugin bridge.
	 */
	final class Uich_L10n_Compat_Seo {

		/**
		 * The queried object's titles on this request: array( source, translated ),
		 * false when there is nothing to swap, null before the first look.
		 *
		 * @var array|false|null
		 */
		private static $pair = null;

		/**
		 * The queried object's descriptions: array( source text, translated text ),
		 * false when there is nothing to swap, null before the first look.
		 *
		 * @var array|false|null
		 */
		private static $desc = null;

		/**
		 * Whether an SEO plugin's own robots output for this page said noindex (Rank Math, AIOSEO
		 * and SEOPress print their own and may drop core's `wp_robots`).
		 *
		 * @var bool
		 */
		private static $plugin_noindex = false;

		/**
		 * Hook in (front-end requests only).
		 *
		 * @return void
		 */
		public static function init() {
			// Saves in wp-admin drop the cached llms.txt of every language.
			add_filter( 'uichemy_seo_llms_cache_keys', array( __CLASS__, 'llms_keys' ) );
			// The SEO module's own labels are recorded at setup, never on a visitor's view.
			add_action( 'wp_loaded', array( __CLASS__, 'seed_labels' ), 20, 0 );
			if ( ! Uich_L10n_Router::is_front() ) {
				return;
			}
			foreach ( array( 'wpseo_title', 'wpseo_opengraph_title', 'wpseo_twitter_title', 'rank_math/frontend/title', 'rank_math/opengraph/facebook/og_title', 'rank_math/opengraph/twitter/twitter_title' ) as $hook ) {
				add_filter( $hook, array( __CLASS__, 'title' ), 99 );
			}
			foreach ( array( 'wpseo_metadesc', 'wpseo_opengraph_desc', 'wpseo_twitter_description', 'rank_math/frontend/description', 'rank_math/opengraph/facebook/og_description', 'rank_math/opengraph/twitter/twitter_description' ) as $hook ) {
				add_filter( $hook, array( __CLASS__, 'description' ), 99 );
			}
			add_filter( 'wpseo_schema_graph', array( __CLASS__, 'schema' ), 99 );
			add_filter( 'wpseo_schema_graph', array( __CLASS__, 'schema_urls' ), 100 );
			add_filter( 'rank_math/json_ld', array( __CLASS__, 'schema' ), 99 );
			add_filter( 'rank_math/frontend/robots', array( __CLASS__, 'robots_rank_math' ), 99 );
			// Seen last: what each plugin prints as robots (hreflang is not printed on a noindex page).
			add_filter( 'rank_math/frontend/robots', array( __CLASS__, 'note_robots' ), PHP_INT_MAX );
			add_filter( 'aioseo_robots_meta', array( __CLASS__, 'note_robots' ), PHP_INT_MAX );
			add_filter( 'seopress_titles_robots', array( __CLASS__, 'note_robots' ), PHP_INT_MAX );
			add_filter( 'wpseo_robots', array( __CLASS__, 'note_robots' ), PHP_INT_MAX );
			// Breadcrumbs the plugins print: "Home" and the shop crumb in the language.
			add_filter( 'wpseo_breadcrumb_links', array( __CLASS__, 'crumbs' ), 99 );
			add_filter( 'aioseo_breadcrumbs_trail', array( __CLASS__, 'crumbs' ), 99 );
			add_filter( 'wpseo_canonical', array( __CLASS__, 'canonical' ), 99 );
			add_filter( 'wpseo_opengraph_url', array( __CLASS__, 'canonical' ), 99 );
			add_filter( 'rank_math/frontend/canonical', array( __CLASS__, 'canonical' ), 99 );
			add_filter( 'rank_math/opengraph/url', array( __CLASS__, 'canonical' ), 99 );
			add_filter( 'wpseo_should_save_indexable', array( __CLASS__, 'save_indexable' ), 99 );
			add_filter( 'wpseo_og_locale', array( __CLASS__, 'og_locale' ), 99 );
			add_filter( 'rank_math/opengraph/facebook/og_locale', array( __CLASS__, 'og_locale' ), 99 );
			add_filter( 'wpseo_xml_sitemap_post_url', array( __CLASS__, 'sitemap_url' ), 99, 2 );
			// All in One SEO: public filters only.
			add_filter( 'aioseo_title', array( __CLASS__, 'title' ), 99 );
			add_filter( 'aioseo_description', array( __CLASS__, 'description' ), 99 );
			add_filter( 'aioseo_facebook_tags', array( __CLASS__, 'social_tags' ), 99 );
			add_filter( 'aioseo_twitter_tags', array( __CLASS__, 'social_tags' ), 99 );
			add_filter( 'aioseo_robots_meta', array( __CLASS__, 'robots_aioseo' ), 99 );
			add_filter( 'aioseo_canonical_url', array( __CLASS__, 'canonical' ), 99 );
			add_filter( 'aioseo_schema_output', array( __CLASS__, 'schema' ), 99 );
			// SEOPress: its filters carry the finished tag (HTML).
			add_filter( 'seopress_titles_title', array( __CLASS__, 'title' ), 99 );
			add_filter( 'seopress_titles_desc', array( __CLASS__, 'description_html' ), 99 );
			add_filter( 'seopress_titles_robots', array( __CLASS__, 'robots_tag' ), 99 );
			add_filter( 'seopress_titles_canonical', array( __CLASS__, 'canonical_tag' ), 99 );
			add_filter( 'seopress_social_og_url', array( __CLASS__, 'canonical_tag' ), 99 );
			add_filter( 'seopress_social_og_title', array( __CLASS__, 'title_tag' ), 99 );
			add_filter( 'seopress_social_twitter_card_title', array( __CLASS__, 'title_tag' ), 99 );
			add_filter( 'seopress_social_og_desc', array( __CLASS__, 'description_tag' ), 99 );
			add_filter( 'seopress_social_twitter_card_desc', array( __CLASS__, 'description_tag' ), 99 );
			add_action( 'wp_head', array( __CLASS__, 'one_robots_tag' ), 0 );
			// The UiChemy SEO module's schema.
			add_filter( 'uichemy_seo_entity_home', array( __CLASS__, 'entity_home' ) );
			add_filter( 'uichemy_seo_ui_text', array( __CLASS__, 'ui_label' ) );
			add_filter( 'uichemy_seo_post_content', array( __CLASS__, 'seo_content' ), 10, 2 );
			add_filter( 'uichemy_seo_llms_cache_key', array( __CLASS__, 'llms_key' ) );
			add_filter( 'uichemy_seo_llms_txt', array( __CLASS__, 'llms_languages' ), 20 );
		}

		/**
		 * `uichemy_seo_post_content`: before a post's SEO record is built (its job waits for
		 * WP-Cron), the SEO module derives a description from the content; on a secondary-language
		 * request that is the content in the language: the post's units written in, or
		 * for a page-builder page (whose content is the builder's plain copy) each of its texts
		 * replaced by the translation the page shows.
		 *
		 * @param mixed $content Content.
		 * @param mixed $post    Post.
		 * @return mixed
		 */
		public static function seo_content( $content, $post = null ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || ! is_string( $content ) || '' === $content || ! $post instanceof WP_Post || ! class_exists( 'Uich_L10n_Overlay_Posts' ) || ! Uich_L10n_Overlay_Posts::is_overlay( $post ) || ! Uich_L10n_Overlay_Posts::live( (int) $post->ID, $lang ) ) {
				return $content;
			}
			// Plain text: the SEO module renders blocks of the content it gets (excerpt_remove_blocks()),
			// and a block rendered again on this request would take the page's own block output.
			$html = (string) Uich_L10n_Overlay_Posts::content_in( $post, $content );
			if ( self::plain( $html ) !== self::plain( $content ) ) {
				return self::plain( $html );
			}
			$map = self::phrases( (int) $post->ID, $lang );
			return $map ? self::rephrase( self::plain( $content ), $map ) : $content;
		}

		/**
		 * `uichemy_seo_llms_cache_key`: one cached llms.txt per language: /fr/llms.txt
		 * lists the pages live in French at their French addresses.
		 *
		 * @param mixed $key Transient name.
		 * @return mixed
		 */
		public static function llms_key( $key ) {
			$lang = Uich_L10n_Overlays::lang();
			return '' !== $lang && is_string( $key ) && '' !== $key ? $key . '_' . sanitize_key( $lang ) : $key;
		}

		/**
		 * `uichemy_seo_llms_cache_keys`: every language's cached llms.txt is dropped together
		 * (hooked on every request, the drop runs from back-end saves).
		 *
		 * @param mixed $keys Transient names.
		 * @return array
		 */
		public static function llms_keys( $keys ) {
			$keys = is_array( $keys ) ? $keys : array();
			$base = class_exists( 'Uich_SEO_AI' ) ? Uich_SEO_AI::LLMS_CACHE : 'uichemy_seo_llms_txt';
			foreach ( array_keys( Uich_L10n_Languages::secondary( false ) ) as $code ) {
				$keys[] = $base . '_' . sanitize_key( (string) $code );
			}
			return $keys;
		}

		/**
		 * `uichemy_seo_llms_txt`: each language's llms.txt ends with the other languages'
		 * llms.txt addresses, so an AI reader finds every language from any of them.
		 *
		 * @param mixed $text llms.txt.
		 * @return mixed
		 */
		public static function llms_languages( $text ) {
			if ( ! is_string( $text ) || ! Uich_L10n_Links_Filter::addresses() ) {
				return $text;
			}
			$here  = Uich_L10n_Context::current();
			$items = '';
			foreach ( Uich_L10n_Languages::all() as $code => $lang ) {
				if ( (string) $code === $here ) {
					continue;
				}
				$url    = trailingslashit( Uich_L10n_Links_Filter::url_for( Uich_L10n_Links_Filter::raw_home() . '/', (string) $code ) ) . 'llms.txt'; // url_for() keeps file names unprefixed.
				$items .= '- [' . str_replace( array( '[', ']' ), array( '\\[', '\\]' ), (string) $lang['name'] ) . '](' . esc_url_raw( $url ) . '): ' . Uich_L10n_Locale::bcp47( (string) $lang['locale'] ) . "\n";
			}
			return '' === $items ? $text : rtrim( $text ) . "\n\n## Other languages\n\n" . $items;
		}

		/**
		 * `uichemy_seo_entity_home`: the site's Organization and WebSite are one entity in every
		 * language, so their `@id` is built on the default language's home ("/#organization" on
		 * /fr/ too). Their `url` and `inLanguage` stay the page's.
		 *
		 * @param mixed $home Home URL.
		 * @return mixed
		 */
		public static function entity_home( $home ) {
			if ( '' === Uich_L10n_Overlays::lang() ) {
				return $home;
			}
			$url = (string) Uich_L10n_Links_Filter::in_lang(
				Uich_L10n_Languages::default_code(),
				function () {
					return home_url( '/' );
				}
			);
			return '' !== $url ? $url : $home;
		}

		/**
		 * `uichemy_seo_ui_text`: a text the SEO module writes itself ("Home", an archive's name or
		 * description, e.g. WooCommerce's product archive description) in the
		 * request language, translated as a site string (Uich_L10n_Strings: one row per language,
		 * listed and editable with the other strings; .mo files are not needed). A label with no
		 * row yet is recorded and translated in the background, like the safety net's strings; it
		 * shows the source until then.
		 *
		 * @param mixed $label Label.
		 * @return mixed
		 */
		public static function ui_label( $label ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || ! is_string( $label ) || ! class_exists( 'Uich_L10n_Strings' ) ) {
				return $label;
			}
			$text = Uich_L10n_Strings::canonical( $label );
			if ( ! Uich_L10n_Strings::translatable( $text ) ) {
				return $label;
			}
			// Already in the page's language (WordPress translated it for this locale, e.g.
			// WooCommerce's shop description): never recorded as a source text.
			if ( class_exists( 'Uich_L10n_Safety_Net' ) && method_exists( 'Uich_L10n_Safety_Net', 'said_here' ) && Uich_L10n_Safety_Net::said_here( $label ) ) {
				return $label;
			}
			$hit = Uich_L10n_Strings::lookup( $lang, array( $text ) );
			if ( isset( $hit[ $text ]['value'] ) && '' !== (string) $hit[ $text ]['value'] ) {
				return wp_strip_all_tags( (string) $hit[ $text ]['value'] );
			}
			if ( ! isset( $hit[ $text ] ) && self::may_record() ) {
				$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Stored as a path (context) only; record() cuts it.
				Uich_L10n_Strings::record( array( $text ), (string) wp_parse_url( $uri, PHP_URL_PATH ), $lang );
			}
			return $label;
		}

		/**
		 * Whether this request may record a new string ("a visitor's view writes
		 * nothing"): the module's signed discovery loopback, WP-Cron, WP-CLI or an admin request;
		 * never a visitor's page view. The labels the SEO module writes are recorded at setup
		 * instead (seed_labels()).
		 *
		 * @return bool
		 */
		private static function may_record() {
			if ( ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() || is_admin() ) {
				return true;
			}
			return class_exists( 'Uich_L10n_Safety_Net' ) && method_exists( 'Uich_L10n_Safety_Net', 'is_discovery' ) && Uich_L10n_Safety_Net::is_discovery();
		}

		/**
		 * Option: what seed_labels() last recorded (hash of the labels and languages).
		 */
		const SEEDED = 'uich_l10n_seo_labels_seeded';

		/**
		 * The texts the UiChemy SEO module writes itself on a page (uichemy_seo_ui_text): the
		 * breadcrumb "Home", and the name and description of each translated post type's archive
		 * (WooCommerce's shop description when the shop page has none of its own).
		 *
		 * @return string[] Canonical, translatable texts.
		 */
		public static function seo_labels() {
			$texts = array( __( 'Home', 'uichemy' ) );
			foreach ( Uich_L10n_Languages::post_types() as $type ) {
				$obj = get_post_type_object( (string) $type );
				if ( $obj && ! empty( $obj->has_archive ) ) {
					$texts[] = (string) $obj->labels->name;
					$texts[] = (string) $obj->description;
				}
			}
			if ( function_exists( 'wc_get_page_id' ) && post_type_exists( 'product' ) ) {
				$obj     = get_post_type_object( 'product' );
				$texts[] = (string) $obj->labels->name;
				$texts[] = (string) $obj->description;
			}
			$crumbs = self::crumb_texts();
			$texts  = array_merge( $texts, $crumbs['prefix'], $crumbs['whole'] );
			$out = array();
			foreach ( $texts as $text ) {
				$text = Uich_L10n_Strings::canonical( wp_strip_all_tags( $text ) );
				if ( '' !== $text && Uich_L10n_Strings::translatable( $text ) ) {
					$out[] = $text;
				}
			}
			return array_values( array_unique( $out ) );
		}

		/**
		 * Record the SEO module's own labels for every secondary language at setup, so the
		 * first view of a page already has them in its language once the strings job ran: on an
		 * admin, WP-Cron or WP-CLI request after the languages change (a hash of labels and
		 * languages), never on a visitor's view. Recording queues the strings job
		 * (`uichemy/l10n/strings_found`); a strings job runs with "Translate automatically" off,
		 * like the safety net's.
		 *
		 * @param bool $force Record even when the hash is unchanged.
		 * @return int Rows added.
		 */
		public static function seed_labels( $force = false ) {
			if ( ! class_exists( 'Uich_L10n_Strings' ) || ! Uich_L10n_Core::active() || ! Uich_L10n_Schema::current() ) {
				return 0;
			}
			if ( ! $force && ! ( ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() || is_admin() ) ) {
				return 0;
			}
			$codes = array_map( 'strval', array_keys( Uich_L10n_Languages::secondary( false ) ) );
			$texts = self::seo_labels();
			$hash  = md5( wp_json_encode( array( $codes, $texts ) ) );
			if ( ! $force && get_option( self::SEEDED ) === $hash ) {
				return 0;
			}
			$added = 0;
			foreach ( $codes as $code ) {
				$path   = (string) wp_parse_url( Uich_L10n_Links_Filter::url_for( Uich_L10n_Links_Filter::raw_home() . '/', $code ), PHP_URL_PATH );
				$added += Uich_L10n_Strings::record( $texts, '' !== $path ? $path : '/', $code );
			}
			update_option( self::SEEDED, $hash, false );
			return $added;
		}

		/**
		 * `wpseo_should_save_indexable`: what Yoast builds on a secondary-language request holds
		 * that language's addresses, so it is not stored; Yoast builds the
		 * row again on the next default-language request or save.
		 *
		 * @param mixed $save Whether Yoast saves the indexable.
		 * @return mixed
		 */
		public static function save_indexable( $save ) {
			return '' === Uich_L10n_Overlays::lang() ? $save : false;
		}

		/**
		 * `wpseo_og_locale`, `rank_math/opengraph/facebook/og_locale`: og:locale of a
		 * secondary-language page is that language's (Yoast answered en_US for a locale
		 * without a region, such as af or gu). The default language keeps the plugin's own.
		 *
		 * @param mixed $locale Open Graph locale.
		 * @return mixed
		 */
		public static function og_locale( $locale ) {
			$lang = Uich_L10n_Overlays::lang();
			$info = '' === $lang ? null : Uich_L10n_Languages::language( $lang );
			$og   = $info && ! empty( $info['locale'] ) ? Uich_L10n_Head::og_locale( (string) $info['locale'] ) : '';
			return '' !== $og ? $og : $locale;
		}

		/**
		 * Most Yoast rows one cleanup removes (a later request goes on).
		 */
		const YOAST_ROWS_MAX = 5000;

		/**
		 * Remove the rows of Yoast's index (`{prefix}yoast_indexable`) whose stored address is
		 * in a secondary language (`{home}/{code}/…`), so Yoast builds them again from the
		 * default-language page. While the module runs, canonical() maps such a row back on
		 * each view; once it is off (switched off, or kept off by another translation plugin)
		 * nothing does, and the English page printed a /fr/ canonical.
		 * Rows are deleted, not edited: a row built on a language request also holds that
		 * language's breadcrumb title. Yoast rebuilds a missing row on the next view or save of
		 * its page. Their hierarchy rows go with them (Yoast rebuilds those as well).
		 * Nothing happens when Yoast's table does not exist. Run by Uich_L10n_Core::seo_rows()
		 * (once after an upgrade, and once each time the module stops) and by
		 * Uich_L10n_Admin_Service::save_settings() when the switch is turned off.
		 *
		 * @param string[] $codes Language address prefixes; default: every stored secondary
		 *                        language's code and slug.
		 * @param string   $table Yoast's table (tests); default `{prefix}yoast_indexable`. Its
		 *                        hierarchy table is the same name plus `_hierarchy`.
		 * @return int Rows removed.
		 */
		public static function reset_yoast_rows( array $codes = array(), $table = '' ) {
			global $wpdb;
			$table = '' === (string) $table ? $wpdb->prefix . 'yoast_indexable' : (string) $table;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
				return 0;
			}
			if ( ! $codes && class_exists( 'Uich_L10n_Languages' ) ) {
				foreach ( Uich_L10n_Languages::secondary( false ) as $code => $lang ) {
					$codes[] = (string) $code;
					if ( ! empty( $lang['slug'] ) ) {
						$codes[] = (string) $lang['slug'];
					}
				}
			}
			$codes = array_unique( array_filter( array_map( 'sanitize_title', $codes ) ) );
			if ( ! $codes ) {
				return 0;
			}
			// The stored home address, in both schemes (a row stored before a move to https).
			$home  = untrailingslashit( (string) get_option( 'home' ) );
			$homes = array_unique( array( $home, set_url_scheme( $home, 'http' ), set_url_scheme( $home, 'https' ) ) );
			$likes = array();
			$args  = array();
			foreach ( $homes as $base ) {
				foreach ( $codes as $code ) {
					$likes[] = 'permalink LIKE %s';
					$args[]  = $wpdb->esc_like( $base . '/' . $code . '/' ) . '%';
				}
			}
			$where = implode( ' OR ', $likes );
			$args[] = self::YOAST_ROWS_MAX;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $where holds only placeholders.
			$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE {$where} LIMIT %d", $args ) ) );
			if ( ! $ids ) {
				return 0;
			}
			$removed = 0;
			$hier    = $table . '_hierarchy';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$has_hier = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $hier ) ) ) === $hier;
			foreach ( array_chunk( $ids, 500 ) as $chunk ) {
				$in = implode( ',', $chunk );
				$removed += (int) $wpdb->query( "DELETE FROM `{$table}` WHERE id IN ($in)" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( $has_hier ) {
					$wpdb->query( "DELETE FROM `{$hier}` WHERE indexable_id IN ($in) OR ancestor_id IN ($in)" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				}
			}
			return $removed;
		}

		/**
		 * The plugin is deactivated: Yoast's rows with a language address are removed, as when
		 * Multilingual is switched off, because nothing maps them back to the default language
		 * once UiChemy stops. The languages are read from the stored settings (the module may
		 * not run on this site). Nothing happens when the rows were already removed after the
		 * module stopped. Run from the plugin's deactivation hook, once per site.
		 *
		 * @param string $table Yoast's table (tests); default `{prefix}yoast_indexable`.
		 * @return int Rows removed.
		 */
		public static function plugin_deactivated( $table = '' ) {
			$state    = 'uich_l10n_yoast_rows'; // Uich_L10n_Core::SEO_ROWS.
			$settings = get_option( 'uich_l10n_settings' );
			if ( 'off' === get_option( $state, '' ) || ! is_array( $settings ) || empty( $settings['languages'] ) || ! is_array( $settings['languages'] ) ) {
				return 0;
			}
			$codes = array();
			foreach ( $settings['languages'] as $code => $lang ) {
				$codes[] = (string) $code;
				if ( is_array( $lang ) && ! empty( $lang['slug'] ) ) {
					$codes[] = (string) $lang['slug'];
				}
			}
			$removed = 0;
			for ( $i = 0; $i < 20; $i++ ) {
				$n        = self::reset_yoast_rows( $codes, $table );
				$removed += $n;
				if ( $n < self::YOAST_ROWS_MAX ) {
					update_option( $state, 'off', true ); // Activated again, the module marks them 'on' without a second cleanup.
					break;
				}
			}
			return $removed;
		}

		/**
		 * `wpseo_xml_sitemap_post_url`: Yoast's sitemaps list the default language; an address
		 * stored in another language (a row built on a secondary-language request before
		 * save_indexable()) is listed with its default-language address.
		 *
		 * @param mixed $url  Address.
		 * @param mixed $post Post.
		 * @return mixed
		 */
		public static function sitemap_url( $url, $post = null ) {
			if ( ! is_string( $url ) || '' === $url || '' !== Uich_L10n_Overlays::lang() || ! $post instanceof WP_Post ) {
				return $url;
			}
			return self::in_default( $url, (int) $post->ID );
		}

		/**
		 * On a default-language request: an address of the post in a secondary language (Yoast's
		 * stored row) mapped back to its default-language address; any other address as it is.
		 *
		 * @param string $url Address.
		 * @param int    $id  Post ID, 0 when the address is not a post's.
		 * @return string
		 */
		private static function in_default( $url, $id ) {
			$default = Uich_L10n_Languages::default_code();
			if ( Uich_L10n_Links_Filter::lang_of_url( $url ) === $default ) {
				return $url;
			}
			if ( $id > 0 ) {
				foreach ( array_keys( Uich_L10n_Languages::secondary( false ) ) as $code ) {
					$shown = Uich_L10n_Links_Filter::permalink_in( $id, $code );
					if ( '' !== $shown && 0 === strpos( $url, $shown ) ) {
						return Uich_L10n_Links_Filter::permalink_in( $id, $default ) . (string) substr( $url, strlen( $shown ) );
					}
				}
			}
			return Uich_L10n_Links_Filter::url_for( $url, $default );
		}

		/**
		 * Whether the active SEO plugin keeps a post type or taxonomy in its sitemaps
		 * and indexed: Yoast SEO's per-type noindex settings and sitemap
		 * filters, Rank Math's per-type sitemap and robots settings.
		 *
		 * @param string $kind 'post' (post type) or 'tax' (taxonomy).
		 * @param string $name Post type or taxonomy name.
		 * @return bool
		 */
		public static function sitemap_allows( $kind, $name ) {
			$name = (string) $name;
			if ( 'tax' === $kind ) {
				if ( class_exists( 'WPSEO_Options' ) ) {
					// Yoast's own taxonomy sitemap rule and filter.
					if ( true === WPSEO_Options::get( 'noindex-tax-' . $name ) || apply_filters( 'wpseo_sitemap_exclude_taxonomy', false, $name ) ) {
						return false;
					}
				}
				if ( is_callable( array( '\\RankMath\\Helper', 'is_taxonomy_indexable' ) ) && ! \RankMath\Helper::is_taxonomy_indexable( $name ) ) {
					return false;
				}
				return true;
			}
			if ( is_callable( array( 'WPSEO_Post_Type', 'is_post_type_indexable' ) ) && ! WPSEO_Post_Type::is_post_type_indexable( $name ) ) {
				return false;
			}
			if ( class_exists( 'WPSEO_Options' ) && apply_filters( 'wpseo_sitemap_exclude_post_type', false, $name ) ) {
				return false;
			}
			if ( is_callable( array( '\\RankMath\\Helper', 'is_post_type_indexable' ) ) && ! \RankMath\Helper::is_post_type_indexable( $name ) ) {
				return false;
			}
			return true;
		}

		/**
		 * An SQL condition leaving out posts the active SEO plugin marks noindex
		 * (Yoast: `_yoast_wpseo_meta-robots-noindex` = 1; Rank Math: `rank_math_robots`
		 * holds noindex), on a posts column. No placeholders ('' without either plugin).
		 *
		 * @param string $column Column holding the post ID (a fixed name, never input).
		 * @return string
		 */
		public static function sitemap_post_sql( $column ) {
			global $wpdb;
			$column = (string) preg_replace( '/[^A-Za-z0-9_.]/', '', (string) $column );
			$keys   = array();
			if ( class_exists( 'WPSEO_Options' ) ) {
				$keys[] = "( meta_key = '_yoast_wpseo_meta-robots-noindex' AND meta_value = '1' )";
			}
			if ( class_exists( '\\RankMath\\Helper' ) ) {
				$keys[] = "( meta_key = 'rank_math_robots' AND LOCATE( 'noindex', meta_value ) > 0 )";
			}
			if ( ! $keys || '' === $column ) {
				return '';
			}
			return " AND {$column} NOT IN ( SELECT post_id FROM {$wpdb->postmeta} WHERE " . implode( ' OR ', $keys ) . ' )';
		}

		/**
		 * A title string with the source title swapped for the translated one.
		 *
		 * @param mixed $text Title.
		 * @return mixed
		 */
		public static function title( $text ) {
			$pair = self::pair();
			if ( ! $pair || ! is_string( $text ) || '' === $text ) {
				return $text;
			}
			return self::swap( $text, $pair[0], $pair[1] );
		}

		/**
		 * Replace a source string, leaving places that already show the
		 * translation alone (a translation may contain the source: "[ar] Features").
		 *
		 * @param string $text   Text.
		 * @param string $source Source.
		 * @param string $shown  Translation.
		 * @return string
		 */
		private static function swap( $text, $source, $shown ) {
			if ( false === strpos( $text, $source ) ) {
				return $text;
			}
			if ( false === strpos( $shown, $source ) ) {
				return str_replace( $source, $shown, $text );
			}
			$mark = "\x00uich\x00";
			return str_replace( $mark, $shown, str_replace( $source, $shown, str_replace( $shown, $mark, $text ) ) );
		}

		/**
		 * A description the plugin derived from the post, in the request language.
		 *
		 * @param mixed $text Description.
		 * @return mixed
		 */
		public static function description( $text ) {
			$out = self::describe( $text );
			return is_string( $out ) && '' !== $out && self::still_source( $out ) ? '' : $out;
		}

		/**
		 * Whether a description is still the page's source text after description(): All
		 * in One SEO and SEOPress derive one from a page builder's plain copy, which also holds the
		 * loop items it rendered (other posts' titles and excerpts) and joins texts without a space.
		 * Text that cannot be put in the language is not printed on a page live there, as without
		 * an SEO plugin (no description rather than one in the default language). A description a
		 * person wrote is not part of the content and is kept.
		 *
		 * @param string $text Description.
		 * @return bool
		 */
		private static function still_source( $text ) {
			$pair = self::desc_pair();
			if ( ! $pair || self::not_live() ) {
				return false;
			}
			$squash = static function ( $t ) {
				return strtolower( (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', (string) $t ) );
			};
			$stem = $squash( preg_replace( '/(\.\.\.|\x{2026}|\[\x{2026}\]|\[&hellip;\])$/u', '', self::plain( $text ) ) );
			if ( strlen( $stem ) < 20 ) {
				return false;
			}
			return false !== strpos( $squash( $pair[0] ), $stem );
		}

		/**
		 * Filters description() before the still-source check.
		 *
		 * @param mixed $text Description.
		 * @return mixed
		 */
		private static function describe( $text ) {
			$pair = self::desc_pair();
			if ( ! $pair || ! is_string( $text ) || '' === trim( $text ) ) {
				return $text;
			}
			list( $source, $shown ) = $pair;
			$have                   = self::plain( $text );
			if ( $have === $source ) {
				return $shown;
			}
			// A cut version of the source ("Welcome to WordPress. This is…").
			$stem = rtrim( (string) preg_replace( '/(\.\.\.|\x{2026}|\[\x{2026}\]|\[&hellip;\])$/u', '', $have ) );
			if ( '' === $stem ) {
				return $text;
			}
			if ( 0 !== strpos( $source, $stem ) ) {
				// A later part of the text: the plugin skipped a heading. Use the
				// same paragraphs of the translation.
				$part = self::part( $have, $stem, isset( $pair[2] ) ? $pair[2] : array(), isset( $pair[3] ) ? $pair[3] : array() );
				if ( null === $part ) {
					return self::by_phrases( $text, $have );
				}
				list( $source, $shown ) = $part;
				if ( $have === $source ) {
					return $shown;
				}
			}
			$len = function_exists( 'mb_strlen' ) ? mb_strlen( $have ) : strlen( $have );
			if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $shown ) : strlen( $shown ) ) <= $len ) {
				return $shown;
			}
			$cut   = function_exists( 'mb_substr' ) ? mb_substr( $shown, 0, $len ) : substr( $shown, 0, $len );
			$space = function_exists( 'mb_strrpos' ) ? mb_strrpos( $cut, ' ' ) : strrpos( $cut, ' ' );
			if ( false !== $space && $space > $len / 2 ) {
				$cut = function_exists( 'mb_substr' ) ? mb_substr( $cut, 0, $space ) : substr( $cut, 0, $space );
			}
			return rtrim( $cut, " \t\n\r\0\x0B,.;:" ) . "\u{2026}";
		}

		/**
		 * A derived description that is neither the start nor whole paragraphs of the text (All in
		 * One SEO leaves image captions out, then cuts): each of the page's texts in it is
		 * replaced by its translation, and a text cut at the end by the same share of its
		 * translation. A description that holds none of the page's texts (written by a person)
		 * comes back unchanged.
		 *
		 * @param string $text Description as the plugin sent it.
		 * @param string $have The same, plain.
		 * @return string
		 */
		private static function by_phrases( $text, $have ) {
			$post = get_queried_object();
			if ( ! $post instanceof WP_Post ) {
				return $text;
			}
			$map = self::phrases( (int) $post->ID, Uich_L10n_Overlays::lang() );
			if ( ! $map ) {
				return $text;
			}
			$out = self::rephrase( $have, $map, true );
			// The last text, cut by the plugin: the longest source text the tail starts.
			$best = '';
			foreach ( $map as $src => $dst ) {
				$src = (string) $src;
				for ( $len = min( strlen( $src ) - 1, strlen( $out ) ); $len >= 12; $len-- ) {
					$tail = substr( $out, -$len );
					if ( 0 === strpos( $src, $tail ) && ( strlen( $out ) === $len || ' ' === $out[ strlen( $out ) - $len - 1 ] ) ) {
						if ( $len > strlen( $best ) ) {
							$best = $tail;
							$cut  = array( $src, (string) $dst );
						}
						break;
					}
				}
			}
			if ( '' !== $best && isset( $cut ) ) {
				$share = strlen( $best ) / max( 1, strlen( $cut[0] ) );
				$take  = (int) round( ( function_exists( 'mb_strlen' ) ? mb_strlen( $cut[1] ) : strlen( $cut[1] ) ) * $share );
				$piece = function_exists( 'mb_substr' ) ? mb_substr( $cut[1], 0, $take ) : substr( $cut[1], 0, $take );
				$space = strrpos( $piece, ' ' );
				$piece = false !== $space && $space > 0 ? substr( $piece, 0, $space ) : $piece;
				$out   = rtrim( substr( $out, 0, -strlen( $best ) ) . $piece, " \t\n\r\0\x0B,.;:" ) . "\u{2026}";
			}
			return $out === $have ? $text : $out;
		}

		/**
		 * The paragraphs a derived description starts at: array( source text from
		 * there, translated text from there ), null when it starts at none.
		 *
		 * @param string   $have The plugin's description (plain).
		 * @param string   $stem The same without a trailing ellipsis.
		 * @param string[] $from Source paragraphs.
		 * @param string[] $to   Translated paragraphs (same count).
		 * @return array|null
		 */
		private static function part( $have, $stem, array $from, array $to ) {
			$n = count( $from );
			if ( $n < 2 || count( $to ) !== $n ) {
				return null;
			}
			for ( $i = 1; $i < $n; $i++ ) {
				for ( $j = $i; $j < $n; $j++ ) {
					$src = implode( ' ', array_slice( $from, $i, $j - $i + 1 ) );
					if ( $src === $have ) {
						return array( $src, implode( ' ', array_slice( $to, $i, $j - $i + 1 ) ) ); // Whole paragraphs.
					}
					if ( strlen( $src ) >= strlen( $stem ) ) {
						break;
					}
				}
				$rest = implode( ' ', array_slice( $from, $i ) );
				if ( 0 === strpos( $rest, $stem ) ) {
					return array( $rest, implode( ' ', array_slice( $to, $i ) ) );
				}
			}
			return null;
		}

		/**
		 * The page's texts and what it shows for them in a language: plain source
		 * text => plain translation (gated units only; texts of 4+ characters with a
		 * letter), longest first. One query (the rows' source texts).
		 *
		 * @param int    $post_id Post ID.
		 * @param string $lang    Language code.
		 * @return array<string,string>
		 */
		private static function phrases( $post_id, $lang ) {
			$shown = Uich_L10n_Units::values( 'post', (int) $post_id, (string) $lang ); // Gated.
			if ( ! $shown ) {
				return array();
			}
			$map = array();
			foreach ( Uich_L10n_Units::rows( 'post', (int) $post_id, (string) $lang ) as $row ) {
				$key = (string) $row['ukey'];
				if ( ! isset( $shown[ $key ], $row['source'] ) || 0 === strpos( $key, 'f:slug' ) || 0 === strpos( $key, 'ovr:' ) ) {
					continue;
				}
				$src = self::plain( $row['source'] );
				$dst = self::plain( $shown[ $key ] );
				$len = function_exists( 'mb_strlen' ) ? mb_strlen( $src ) : strlen( $src );
				if ( '' === $dst || $src === $dst || $len < 4 || ! preg_match( '/\p{L}/u', $src ) ) {
					continue;
				}
				$map[ $src ] = $dst;
			}
			uksort(
				$map,
				function ( $a, $b ) {
					return strlen( $b ) - strlen( $a );
				}
			);
			return $map;
		}

		/**
		 * Plain text with each of the page's texts replaced by its translation
		 * (whole words only; a translation is never replaced again).
		 *
		 * @param string               $text  Plain text.
		 * @param array<string,string> $map   Source => translation, longest first.
		 * @param bool                 $loose Long texts match without a word edge too.
		 * @return string
		 */
		private static function rephrase( $text, array $map, $loose = false ) {
			$marks = array();
			// A text already shown in the language (a translation may contain its source:
			// "[fr] Shop") is kept as it is, never translated twice.
			$shown = array_values( $map );
			usort(
				$shown,
				function ( $a, $b ) {
					return strlen( (string) $b ) - strlen( (string) $a );
				}
			);
			foreach ( $shown as $dst ) {
				if ( '' !== (string) $dst && false !== strpos( (string) $text, (string) $dst ) ) {
					$mark           = "\x00" . count( $marks ) . "\x00";
					$marks[ $mark ] = (string) $dst;
					$text           = str_replace( (string) $dst, $mark, (string) $text );
				}
			}
			foreach ( $map as $src => $dst ) {
				// Loose: a text of 20+ characters also matches against a neighbour without a space
				// between them (a builder's plain copy: "Heading for the pageThis text").
				$edge = $loose && strlen( (string) $src ) >= 20 ? '' : '(?<![\p{L}\p{N}])';
				$tail = $loose && strlen( (string) $src ) >= 20 ? '' : '(?![\p{L}\p{N}])';
				$text = (string) preg_replace_callback(
					'/' . $edge . preg_quote( (string) $src, '/' ) . $tail . '/u',
					function () use ( &$marks, $dst ) {
						$mark           = "\x00" . count( $marks ) . "\x00";
						$marks[ $mark ] = $dst;
						return $mark;
					},
					(string) $text
				);
			}
			return $marks ? strtr( $text, $marks ) : $text;
		}

		/**
		 * Text paragraphs of some HTML (block ends and line breaks split them), plain.
		 *
		 * @param mixed $html HTML.
		 * @return string[]
		 */
		private static function paragraphs( $html ) {
			$html = (string) preg_replace( '#</(?:p|h[1-6]|li|dt|dd|blockquote|figcaption|pre|td|th|div|section|header|footer|article|figure|ul|ol|table|tr)\s*>|<br\s*/?>#i', "\$0\n\n", strip_shortcodes( (string) $html ) );
			$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$out  = array();
			foreach ( (array) preg_split( '/\n\s*\n/u', $text ) as $part ) {
				$part = trim( (string) preg_replace( '/\s+/u', ' ', (string) $part ) );
				if ( '' !== $part ) {
					$out[] = $part;
				}
			}
			return $out;
		}

		/**
		 * The schema graph: `name` and `headline` values that hold the source title.
		 *
		 * @param mixed $data Graph (Yoast: list of pieces; Rank Math: keyed entities).
		 * @return mixed
		 */
		public static function schema( $data ) {
			if ( ! is_array( $data ) || '' === Uich_L10n_Overlays::lang() ) {
				return $data;
			}
			$data = self::entities( $data, 0 );
			if ( ! self::pair() ) {
				return $data;
			}
			return self::walk( $data, 0 );
		}

		/**
		 * `wpseo_schema_graph` (100, after schema()): Yoast builds its graph's addresses from the
		 * default-language address it stores (its canonical filter is applied to the printed tag
		 * only), so on /fr/ the WebPage, its ReadAction, the breadcrumb's Home and the WebSite
		 * pointed at the default-language pages. The page's own addresses (`url`, `@id`, a
		 * ReadAction `target`) move to its address in the request language and the bare home
		 * (and its search template) to the language home, as Rank Math's graph has them. Site
		 * entity `@id`s stay on the default home (entity_id()). A page that is not live in the
		 * language, or excluded, keeps its default-language addresses (its canonical is there).
		 *
		 * @param mixed $data Yoast graph.
		 * @return mixed
		 */
		public static function schema_urls( $data ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( ! is_array( $data ) || '' === $lang ) {
				return $data;
			}
			$home = Uich_L10n_Links_Filter::raw_home() . '/';
			$map  = array(
				'home' => array( $home, Uich_L10n_Links_Filter::url_for( $home, $lang ) ),
				'page' => null,
			);
			$id   = (int) get_queried_object_id();
			if ( is_singular() && $id > 0 ) {
				if ( ! self::not_live() && ! Uich_L10n_Router::page_excluded() ) {
					$map['page'] = array( Uich_L10n_Links_Filter::permalink_in( $id, Uich_L10n_Languages::default_code() ), Uich_L10n_Links_Filter::permalink_in( $id, $lang ) );
				}
			} elseif ( is_front_page() ) {
				$map['page'] = $map['home'];
			}
			return self::graph_urls( $data, $map, 0, false );
		}

		/**
		 * Runs schema_urls() at any depth (bounded).
		 *
		 * @param array $data  Node.
		 * @param array $map   { home: [ source, target ], page: [ source, target ]|null }.
		 * @param int   $depth Depth.
		 * @param bool  $list  A list of addresses (a ReadAction `target`).
		 * @return array
		 */
		private static function graph_urls( array $data, array $map, $depth, $list ) {
			if ( $depth > 8 ) {
				return $data;
			}
			foreach ( $data as $key => $value ) {
				if ( is_array( $value ) ) {
					$data[ $key ] = self::graph_urls( $value, $map, $depth + 1, 'target' === $key );
				} elseif ( is_string( $value ) && ( ( $list && is_int( $key ) ) || in_array( $key, array( 'url', 'item', 'target', 'urlTemplate', '@id' ), true ) ) ) {
					$data[ $key ] = self::graph_url( $value, $map, '@id' === $key );
				}
			}
			return $data;
		}

		/**
		 * One graph address in the request language (see schema_urls()).
		 *
		 * @param string $url   Address.
		 * @param array  $map   See graph_urls().
		 * @param bool   $is_id An `@id`.
		 * @return string
		 */
		private static function graph_url( $url, array $map, $is_id ) {
			if ( Uich_L10n_Links_Filter::lang_of_url( $url ) !== Uich_L10n_Languages::default_code() ) {
				return $url; // Already in a language.
			}
			$page = $map['page'];
			if ( $page && '' !== $page[0] && '' !== $page[1] && 0 === strpos( $url, $page[0] ) ) {
				$rest = (string) substr( $url, strlen( $page[0] ) );
				if ( '' === $rest || '#' === $rest[0] || '?' === $rest[0] ) {
					if ( $is_id && preg_match( '~^#(organization|website|logo|person|/schema/(logo|person|organization|image)/)~i', $rest ) ) {
						return $url; // A site entity: one in every language.
					}
					return $page[1] . $rest;
				}
			}
			if ( $is_id ) {
				return $url;
			}
			list( $home, $target ) = $map['home'];
			if ( untrailingslashit( $url ) === untrailingslashit( $home ) ) {
				return $target;
			}
			if ( 0 === strpos( $url, $home . '?' ) ) {
				return $target . (string) substr( $url, strlen( $home ) ); // The search template.
			}
			return $url;
		}

		/**
		 * The site's entities and breadcrumbs in a plugin's graph: an `@id` on the
		 * language home ("/fr/#website", "/fr/#organization", "/fr/#/schema/logo/…") names the
		 * same entity as on the default home, as the UiChemy SEO module's own graph does
		 * (entity_home()); a BreadcrumbList item's name ("Home", the shop) is the label in the
		 * request language (crumb_text(): plain text, JSON-encoded on output). Their `url` values stay the page's.
		 *
		 * @param array $data  Node.
		 * @param int   $depth Depth.
		 * @return array
		 */
		private static function entities( array $data, $depth ) {
			if ( $depth > 8 ) {
				return $data;
			}
			if ( isset( $data['@type'], $data['itemListElement'] ) && 'BreadcrumbList' === $data['@type'] && is_array( $data['itemListElement'] ) ) {
				foreach ( $data['itemListElement'] as $i => $item ) {
					if ( ! is_array( $item ) ) {
						continue;
					}
					$url = self::crumb_item_url( $item );
					if ( isset( $item['name'] ) && is_string( $item['name'] ) ) {
						$item['name'] = self::crumb_text( $item['name'], $url );
					}
					if ( isset( $item['item']['name'] ) && is_string( $item['item']['name'] ) ) {
						$item['item']['name'] = self::crumb_text( $item['item']['name'], $url );
					}
					$data['itemListElement'][ $i ] = $item;
				}
			}
			foreach ( $data as $key => $value ) {
				if ( is_array( $value ) ) {
					$data[ $key ] = self::entities( $value, $depth + 1 );
				} elseif ( '@id' === $key && is_string( $value ) ) {
					$data[ $key ] = self::entity_id( $value );
				}
			}
			return $data;
		}

		/**
		 * A BreadcrumbList item's address: `item` as a string, else its `@id`, else its `url`.
		 *
		 * @param array $item ListItem.
		 * @return string '' when it has none.
		 */
		private static function crumb_item_url( array $item ) {
			if ( isset( $item['item'] ) && is_string( $item['item'] ) ) {
				return $item['item'];
			} elseif ( isset( $item['item']['@id'] ) && is_string( $item['item']['@id'] ) ) {
				return $item['item']['@id'];
			} elseif ( isset( $item['item']['url'] ) && is_string( $item['item']['url'] ) ) {
				return $item['item']['url'];
			}
			return '';
		}

		/**
		 * A site-entity `@id` built on the language home, rebuilt on the default home (one entity in
		 * every language); any other `@id` (the page's WebPage, its breadcrumb) as it is.
		 *
		 * @param string $id `@id`.
		 * @return string
		 */
		public static function entity_id( $id ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || false === strpos( $id, '#' ) ) {
				return $id;
			}
			$here = untrailingslashit( Uich_L10n_Links_Filter::url_for( Uich_L10n_Links_Filter::raw_home() . '/', $lang ) );
			foreach ( array( $here . '/#', $here . '#' ) as $start ) {
				if ( 0 === strpos( $id, $start ) ) {
					$frag = (string) substr( $id, strlen( $start ) - 1 );
					if ( preg_match( '~^#(organization|website|logo|person|/schema/(logo|person|organization|image)/)~i', $frag ) ) {
						return untrailingslashit( (string) self::entity_home( $here . '/' ) ) . '/' . $frag;
					}
				}
			}
			return $id;
		}

		/**
		 * `wpseo_breadcrumb_links`, `aioseo_breadcrumbs_trail`: the trail the plugin prints, each
		 * crumb's label through crumb_label() (its address as the plugin built it).
		 *
		 * @param mixed $crumbs Crumbs (list of arrays with a label and an address).
		 * @return mixed
		 */
		public static function crumbs( $crumbs ) {
			if ( ! is_array( $crumbs ) || '' === Uich_L10n_Overlays::lang() ) {
				return $crumbs;
			}
			foreach ( $crumbs as $i => $crumb ) {
				if ( ! is_array( $crumb ) ) {
					continue;
				}
				$url = '';
				foreach ( array( 'url', 'link' ) as $k ) {
					if ( isset( $crumb[ $k ] ) && is_string( $crumb[ $k ] ) ) {
						$url = $crumb[ $k ];
						break;
					}
				}
				foreach ( array( 'text', 'label', 'name', 'title' ) as $k ) {
					if ( isset( $crumb[ $k ] ) && is_string( $crumb[ $k ] ) && '' !== $crumb[ $k ] ) {
						$crumb[ $k ] = self::crumb_label( $crumb[ $k ], $url );
					}
				}
				$crumbs[ $i ] = $crumb;
			}
			return $crumbs;
		}

		/**
		 * A breadcrumb label for the HTML trail an SEO plugin prints as given: a label this
		 * module changes is HTML-escaped, so text the plugin had escaped (a visitor's search terms)
		 * is never handed back as markup. A label it leaves alone comes back as the plugin wrote it.
		 * esc_html() keeps existing entities, so "Tom &amp; Jerry" is not escaped twice.
		 *
		 * @param string $label Label (HTML, as the plugin built it).
		 * @param string $url   The crumb's address ('' when unknown).
		 * @return string
		 */
		public static function crumb_label( $label, $url ) {
			$text = self::crumb_text( $label, $url );
			return $text === $label ? $label : esc_html( $text );
		}

		/**
		 * A breadcrumb label in the request language, as plain text: the home crumb ("Home", or
		 * the front page's title) and the shop crumb (the shop page's title, or the products
		 * archive name). Any other crumb is the plugin's (titles are translated where the plugin
		 * reads them), returned unchanged. Plain text goes only where it is encoded again (the
		 * JSON-LD graph); the HTML trail goes through crumb_label().
		 *
		 * @param string $label Label.
		 * @param string $url   The crumb's address ('' when unknown).
		 * @return string $label unchanged, or the new label as plain text.
		 */
		private static function crumb_text( $label, $url ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || '' === trim( $label ) ) {
				return $label;
			}
			$plain = trim( html_entity_decode( wp_strip_all_tags( $label ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			$home  = untrailingslashit( Uich_L10n_Links_Filter::raw_home() );
			$path  = untrailingslashit( (string) preg_replace( '/[?#].*$/', '', (string) $url ) );
			$ids   = array();
			if ( '' !== $path ) {
				foreach ( array( $home, untrailingslashit( Uich_L10n_Links_Filter::url_for( $home . '/', $lang ) ) ) as $h ) {
					if ( $path === $h ) {
						$ids['home'] = true;
					}
				}
			}
			$front = (int) get_option( 'page_on_front' );
			if ( isset( $ids['home'] ) ) {
				if ( $front > 0 && self::shown_title( $front, '' ) === $plain ) {
					return $label; // Already in the language (a trail the plugin passes on to its schema).
				}
				if ( $front > 0 && trim( (string) get_post_field( 'post_title', $front, 'raw' ) ) === $plain ) {
					return self::shown_title( $front, $label );
				}
				return self::ui_label( $label );
			}
			$shop = self::shop_crumb( $label, $plain, $path, $lang );
			if ( null !== $shop ) {
				return $shop;
			}
			// A crumb text set in the plugin ("Archives for {author}", "You searched for {terms}",
			// the 404 crumb): its fixed part as a site string, the rest as the plugin wrote it.
			$texts = self::crumb_texts();
			foreach ( $texts['whole'] as $whole ) {
				if ( $plain === $whole ) {
					return self::ui_label( $label );
				}
			}
			foreach ( $texts['prefix'] as $prefix ) {
				if ( 0 === strpos( $plain, $prefix . ' ' ) ) {
					$shown = self::ui_label( $prefix );
					return $shown === $prefix ? $label : $shown . (string) substr( $plain, strlen( $prefix ) );
				}
			}
			return $label;
		}

		/**
		 * The crumb_text() for the shop crumb: the shop page's title, or the products archive name,
		 * in the request language.
		 *
		 * @param string $label Label.
		 * @param string $plain The label as plain text.
		 * @param string $path  The crumb's address without query and trailing slash ('' when unknown).
		 * @param string $lang  Request language.
		 * @return string|null The label to show, null when the crumb is not the shop's.
		 */
		private static function shop_crumb( $label, $plain, $path, $lang ) {
			$shop = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'shop' ) : 0;
			if ( $shop <= 0 ) {
				return null;
			}
			$at_shop = '' !== $path && in_array( $path, array( untrailingslashit( Uich_L10n_Links_Filter::permalink_in( $shop, $lang ) ), untrailingslashit( Uich_L10n_Links_Filter::permalink_in( $shop, Uich_L10n_Languages::default_code() ) ) ), true );
			$obj     = get_post_type_object( 'product' );
			$names   = array( trim( (string) get_post_field( 'post_title', $shop, 'raw' ) ) );
			if ( $obj ) {
				$names[] = (string) $obj->labels->name;
			}
			if ( self::shown_title( $shop, '' ) === $plain ) {
				return $label;
			}
			if ( $at_shop || ( '' === $path && in_array( $plain, $names, true ) ) ) {
				return $plain === $names[0] || $at_shop ? self::shown_title( $shop, $label ) : self::ui_label( $label );
			}
			return null;
		}

		/**
		 * Breadcrumb texts an SEO plugin lets the site owner set (Yoast SEO's settings, read through
		 * its public `WPSEO_Options::get()`): array( 'prefix' => texts followed by a name, 'whole' =>
		 * whole crumb texts ). Filter `uichemy/l10n/crumb_texts` adds others.
		 *
		 * @return array{prefix:string[],whole:string[]}
		 */
		public static function crumb_texts() {
			$out = array(
				'prefix' => array(),
				'whole'  => array(),
			);
			if ( class_exists( 'WPSEO_Options' ) && is_callable( array( 'WPSEO_Options', 'get' ) ) ) {
				foreach ( array( 'breadcrumbs-archiveprefix', 'breadcrumbs-searchprefix' ) as $key ) {
					$out['prefix'][] = (string) WPSEO_Options::get( $key );
				}
				$out['whole'][] = (string) WPSEO_Options::get( 'breadcrumbs-404crumb' );
				$out['whole'][] = (string) WPSEO_Options::get( 'breadcrumbs-home' );
			}
			/**
			 * Filters the breadcrumb texts Multilingual translates as site strings in an SEO
			 * plugin's trail and schema.
			 *
			 * @since 5.5.4
			 * @param array{prefix:string[],whole:string[]} $out Texts followed by a name, and whole crumb texts.
			 */
			$out = apply_filters( 'uichemy/l10n/crumb_texts', $out );
			foreach ( array( 'prefix', 'whole' ) as $k ) {
				$out[ $k ] = isset( $out[ $k ] ) && is_array( $out[ $k ] ) ? array_values( array_filter( array_map( 'trim', array_map( 'strval', $out[ $k ] ) ), 'strlen' ) ) : array();
			}
			return $out;
		}

		/**
		 * A post's title as this request shows it (translated by the overlay), or $fallback.
		 *
		 * @param int    $id       Post ID.
		 * @param string $fallback Label.
		 * @return string
		 */
		private static function shown_title( $id, $fallback ) {
			$title = trim( html_entity_decode( wp_strip_all_tags( (string) get_the_title( $id ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			return '' !== $title ? $title : $fallback;
		}

		/**
		 * Swap in `name` / `headline` strings at any depth (bounded).
		 *
		 * @param array $data  Node.
		 * @param int   $depth Depth.
		 * @return array
		 */
		private static function walk( array $data, $depth ) {
			if ( $depth > 8 ) {
				return $data;
			}
			foreach ( $data as $key => $value ) {
				if ( is_array( $value ) ) {
					$data[ $key ] = self::walk( $value, $depth + 1 );
				} elseif ( is_string( $value ) && ( 'name' === $key || 'headline' === $key ) ) {
					$data[ $key ] = self::title( $value );
				} elseif ( is_string( $value ) && 'description' === $key ) {
					$data[ $key ] = self::description( $value );
				}
			}
			return $data;
		}

		/**
		 * `wpseo_canonical`, `wpseo_opengraph_url`, `rank_math/frontend/canonical`,
		 * `rank_math/opengraph/url`: a page that is not live in the request language
		 * points to its address in the default language, as core's
		 * canonical does. A live page points to its own address in the request
		 * language: the plugins store the default-language address. On a
		 * default-language request an address in another language is mapped back.
		 *
		 * @param mixed $url Canonical URL.
		 * @return mixed
		 */
		public static function canonical( $url ) {
			if ( ! is_string( $url ) || '' === $url ) {
				return $url;
			}
			$id = (int) get_queried_object_id();
			if ( self::not_live() ) {
				return Uich_L10n_Links_Filter::permalink_in( $id, Uich_L10n_Languages::default_code() );
			}
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang ) {
				// A row Yoast stored in another language.
				$term = get_queried_object();
				if ( $term instanceof WP_Term && Uich_L10n_Links_Filter::lang_of_url( $url ) !== Uich_L10n_Languages::default_code() ) {
					$link = get_term_link( $term );
					return is_string( $link ) ? $link : $url;
				}
				return self::with_loop_page( self::in_default( $url, is_singular() ? $id : 0 ) );
			}
			if ( Uich_L10n_Router::page_excluded() ) {
				return $url;
			}
			$url = self::with_loop_page( $url );
			if ( $id > 0 && is_singular() ) {
				// Already the translated address: the plugins build the static front
				// page's URL from home_url(), which this module already prefixed; the default
				// language's front page address ("/") is a prefix of every address, so swapping
				// again printed "/fr/fr/". og:url and schema get the filtered canonical again.
				$own = Uich_L10n_Links_Filter::permalink_in( $id, $lang );
				if ( '' !== $own && 0 === strpos( $url, $own ) ) {
					return $url;
				}
				// Swap the default-language permalink for the translated one (keeps a "/2/" page part).
				$source = Uich_L10n_Links_Filter::permalink_in( $id, Uich_L10n_Languages::default_code() );
				if ( '' !== $source && 0 === strpos( $url, $source ) ) {
					return Uich_L10n_Links_Filter::permalink_in( $id, $lang ) . (string) substr( $url, strlen( $source ) );
				}
			}
			return Uich_L10n_Links_Filter::url_for( $url, $lang );
		}

		/**
		 * `aioseo_facebook_tags`, `aioseo_twitter_tags` (and SEOPress's tag arrays): property =>
		 * value. Titles and descriptions as in title() / description(); og:url as canonical().
		 *
		 * @param mixed $tags Tags.
		 * @return mixed
		 */
		public static function social_tags( $tags ) {
			if ( ! is_array( $tags ) ) {
				return $tags;
			}
			foreach ( $tags as $key => $value ) {
				if ( ! is_string( $value ) || '' === $value ) {
					continue;
				}
				if ( in_array( $key, array( 'og:title', 'twitter:title' ), true ) ) {
					$tags[ $key ] = self::title( $value );
				} elseif ( in_array( $key, array( 'og:description', 'twitter:description' ), true ) ) {
					$tags[ $key ] = self::description( $value );
				} elseif ( 'og:url' === $key ) {
					$tags[ $key ] = self::canonical( $value );
				}
			}
			return $tags;
		}

		/**
		 * SEOPress `seopress_titles_desc`: an HTML-escaped description; as description(), escaped
		 * again for the attribute it is printed in.
		 *
		 * @param mixed $text Description (HTML).
		 * @return mixed
		 */
		public static function description_html( $text ) {
			if ( ! is_string( $text ) || '' === trim( $text ) ) {
				return $text;
			}
			$plain = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$out   = self::description( $plain );
			return $out === $plain ? $text : esc_attr( (string) $out );
		}

		/**
		 * A finished tag's attribute value (`href` or `content`) run through a callback; the tag
		 * comes back as it was when the value does not change.
		 *
		 * @param mixed    $tag  Tag HTML.
		 * @param string   $attr Attribute.
		 * @param callable $fn   Plain value => plain value.
		 * @return mixed
		 */
		private static function in_tag( $tag, $attr, $fn ) {
			if ( ! is_string( $tag ) || ! preg_match( '/\s' . $attr . '=(["\'])(.*?)\1/s', $tag, $m, PREG_OFFSET_CAPTURE ) ) {
				return $tag;
			}
			$raw   = $m[2][0];
			$value = html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$new   = call_user_func( $fn, $value );
			if ( ! is_string( $new ) || $new === $value ) {
				return $tag;
			}
			$esc = 'href' === $attr ? esc_url( $new ) : esc_attr( $new );
			return substr_replace( $tag, $esc, $m[2][1], strlen( $raw ) );
		}

		/**
		 * SEOPress `seopress_titles_canonical`, `seopress_social_og_url`: the tag's address as
		 * canonical() decides (a page not live in the language points to the default one).
		 *
		 * @param mixed $tag Tag.
		 * @return mixed
		 */
		public static function canonical_tag( $tag ) {
			return self::in_tag( self::in_tag( $tag, 'href', array( __CLASS__, 'canonical' ) ), 'content', array( __CLASS__, 'canonical' ) );
		}

		/**
		 * SEOPress og:title / twitter:title tags.
		 *
		 * @param mixed $tag Tag.
		 * @return mixed
		 */
		public static function title_tag( $tag ) {
			return self::in_tag( $tag, 'content', array( __CLASS__, 'title' ) );
		}

		/**
		 * SEOPress og:description / twitter:description tags.
		 *
		 * @param mixed $tag Tag.
		 * @return mixed
		 */
		public static function description_tag( $tag ) {
			return self::in_tag( $tag, 'content', array( __CLASS__, 'description' ) );
		}

		/**
		 * `wp_head` (0): with SEOPress printing its own robots tag, core's tag is not printed as well
		 * on a page not live in the language (two robots tags; SEOPress's says noindex too,
		 * robots_tag()).
		 *
		 * @return void
		 */
		public static function one_robots_tag() {
			if ( defined( 'SEOPRESS_VERSION' ) && self::not_live() ) {
				remove_action( 'wp_head', 'wp_robots', 1 );
			}
		}

		/**
		 * SEOPress `seopress_titles_robots` (the robots tag): a page not live in the request
		 * language is `noindex, follow`, the other directives (max-*) kept.
		 *
		 * @param mixed $tag Tag.
		 * @return mixed
		 */
		public static function robots_tag( $tag ) {
			if ( ! is_string( $tag ) || ! self::not_live() ) {
				return $tag;
			}
			return self::in_tag(
				$tag,
				'content',
				function ( $value ) {
					$keep = array();
					foreach ( array_map( 'trim', explode( ',', (string) $value ) ) as $d ) {
						if ( '' !== $d && ! in_array( strtolower( $d ), array( 'index', 'noindex', 'follow', 'nofollow' ), true ) ) {
							$keep[] = $d;
						}
					}
					return implode( ', ', array_merge( array( 'noindex', 'follow' ), $keep ) );
				}
			);
		}

		/**
		 * `aioseo_robots_meta` (directive => value, '' = off): a page not live in the request
		 * language is `noindex`, as core's robots say without the plugin.
		 *
		 * @param mixed $robots Directives.
		 * @return mixed
		 */
		public static function robots_aioseo( $robots ) {
			if ( ! is_array( $robots ) || ! self::not_live() ) {
				return $robots;
			}
			$robots['noindex']  = 'noindex';
			$robots['nofollow'] = '';
			return $robots;
		}

		/**
		 * Note an SEO plugin's final robots value (array of directives or the tag HTML).
		 *
		 * @param mixed $robots Robots.
		 * @return mixed
		 */
		public static function note_robots( $robots ) {
			$text = is_array( $robots ) ? implode( ' ', array_map( 'strval', array_filter( $robots, 'is_scalar' ) ) ) : ( is_string( $robots ) ? $robots : '' );
			if ( preg_match( '/(^|[^a-z])noindex([^a-z]|$)/i', $text ) ) {
				self::$plugin_noindex = true;
			}
			return $robots;
		}

		/**
		 * Whether the active SEO plugin printed `noindex` for this page (its head runs before
		 * hreflang, wp_head priority 2).
		 *
		 * @return bool
		 */
		public static function plugin_noindex() {
			return self::$plugin_noindex;
		}

		/**
		 * A canonical of a Composer loop's page N (?loop_page=N) keeps the parameter, as the UiChemy
		 * SEO module's does: the plugins print the page's clean address.
		 *
		 * @param string $url Canonical.
		 * @return string
		 */
		private static function with_loop_page( $url ) {
			if ( ! class_exists( 'Uich_SEO_Resolver' ) || ! method_exists( 'Uich_SEO_Resolver', 'request_paginates' ) || false !== strpos( (string) $url, 'loop_page=' ) ) {
				return $url;
			}
			$n = Uich_SEO_Resolver::loop_page();
			return $n > 1 && Uich_SEO_Resolver::request_paginates() ? add_query_arg( 'loop_page', $n, $url ) : $url;
		}

		/**
		 * `rank_math/frontend/robots` (array, e.g. index => 'index').
		 *
		 * @param mixed $robots Directives.
		 * @return mixed
		 */
		public static function robots_rank_math( $robots ) {
			if ( ! self::not_live() ) {
				return $robots;
			}
			$robots           = is_array( $robots ) ? $robots : array();
			$robots['index']  = 'noindex';
			$robots['follow'] = 'follow';
			return $robots;
		}

		/**
		 * Whether the request is a page, post or CPT entry in a secondary language
		 * that is not live there (served with the source text).
		 *
		 * @return bool
		 */
		public static function not_live() {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || ! is_singular() || ! class_exists( 'Uich_L10n_Overlay_Posts' ) ) {
				return false;
			}
			$id = (int) get_queried_object_id();
			if ( $id > 0 && class_exists( 'Uich_L10n_Woo_Products' ) && is_singular( 'product' ) ) {
				return Uich_L10n_Woo_Products::untranslated_product(); // A product: its name has no translation.
			}
			return $id > 0 && Uich_L10n_Overlay_Posts::is_overlay( $id ) && ! Uich_L10n_Overlay_Posts::live( $id, $lang );
		}

		/**
		 * The queried object's source title and its title in the request language.
		 *
		 * @return array|false array( source, translated ) or false.
		 */
		private static function pair() {
			if ( null !== self::$pair ) {
				return self::$pair;
			}
			if ( '' === Uich_L10n_Overlays::lang() || ! did_action( 'wp' ) ) {
				return false; // Default language, or the main query is not done yet (look again later).
			}
			self::$pair = false;
			$post       = get_queried_object();
			if ( ! $post instanceof WP_Post ) {
				return false;
			}
			$source = (string) $post->post_title;
			if ( '' === trim( $source ) ) {
				return false;
			}
			$shown = trim( html_entity_decode( (string) get_the_title( $post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			$same  = trim( html_entity_decode( wptexturize( $source ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( '' === $shown || $shown === $source || $shown === $same ) {
				return false;
			}
			self::$pair = array( $source, $shown );
			return self::$pair;
		}

		/**
		 * The queried post's source description text and the same text in the
		 * request language: its excerpt, else its content (plain text).
		 *
		 * @return array|false array( source, translated, source paragraphs, translated paragraphs ) or false.
		 */
		private static function desc_pair() {
			if ( null !== self::$desc ) {
				return self::$desc;
			}
			if ( '' === Uich_L10n_Overlays::lang() || ! did_action( 'wp' ) ) {
				return false;
			}
			self::$desc = false;
			$post       = get_queried_object();
			if ( ! $post instanceof WP_Post ) {
				return false;
			}
			$from = array();
			$to   = array();
			if ( '' !== trim( (string) $post->post_excerpt ) ) {
				$source = self::plain( $post->post_excerpt );
				$shown  = self::plain( get_the_excerpt( $post ) );
			} elseif ( class_exists( 'Uich_L10n_Overlay_Posts' ) && Uich_L10n_Overlay_Posts::is_overlay( $post ) ) {
				$html   = Uich_L10n_Overlay_Posts::content_in( $post, (string) $post->post_content );
				$source = self::plain( $post->post_content );
				$shown  = self::plain( $html );
				$from   = self::paragraphs( $post->post_content );
				$to     = self::paragraphs( $html );
				if ( $source === $shown ) {
					// A builder page: its content is the builder's plain copy, not blocks.
					$map = self::phrases( (int) $post->ID, Uich_L10n_Overlays::lang() );
					if ( $map ) {
						$shown = self::rephrase( $source, $map );
						$to    = array();
						foreach ( $from as $part ) {
							$to[] = self::rephrase( $part, $map );
						}
					}
				}
			} else {
				return false;
			}
			if ( '' === $source || '' === $shown || $source === $shown ) {
				return false;
			}
			self::$desc = array( $source, $shown, $from, $to );
			return self::$desc;
		}

		/**
		 * Plain text: no tags, shortcodes or block comments, entities decoded, one space
		 * (also where one block ends and the next starts without a space between, as in
		 * a page builder's plain copy: "team</h2><p>Founded" is "team Founded").
		 *
		 * @param mixed $html Text.
		 * @return string
		 */
		private static function plain( $html ) {
			$html = (string) preg_replace( '#</(?:p|h[1-6]|li|dt|dd|blockquote|figcaption|pre|td|th|div|section|header|footer|article|figure|ul|ol|table|tr)\s*>|<br\s*/?>#i', '$0 ', strip_shortcodes( (string) $html ) );
			$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		}

		/**
		 * Test seam.
		 *
		 * @return void
		 */
		public static function reset() {
			self::$pair           = null;
			self::$desc           = null;
			self::$plugin_noindex = false;
		}
	}
}
