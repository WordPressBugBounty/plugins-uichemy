<?php
/**
 * UiChemy Multilingual: safety net, the output pass for leftover text.
 *
 * Opt-in (`settings.safety`, off by default). When off nothing below runs: no buffer, no filter,
 * the page is byte-identical. When on, on a secondary-language front-end HTML page view (GET or
 * HEAD; not REST, AJAX, feeds, robots, sitemaps, embeds, previews, trackbacks; not an excluded
 * address or page; not the live editor) the response is buffered from `template_redirect` (999)
 * and passed once through WP_HTML_Tag_Processor:
 *
 *   - skipped subtrees: script, style, noscript, template, textarea, title, code, pre, svg, math,
 *     iframe, `translate="no"`, `.notranslate`, Composer sections (`data-uich-l10n`, older `data-uich-t`), the
 *     toolbar (#wpadminbar), visitors' own text (comments, reviews, forums: filters
 *     `uichemy/l10n/safety_skip_ids`, `uichemy/l10n/safety_skip_classes`), and anything between
 *     <!--uich-l10n:skip--> markers (removed);
 *   - skipped texts: any candidate whose hash is a source hash of a unit, in the
 *     page's language and in any state (pending included), of the queried post or of a translated
 *     post the page printed (the_content, the_excerpt, every query's results: Composer loops):
 *     those texts belong to the pipeline. One query (Uich_L10n_Units::source_hashes()). A
 *     post's content is not skipped as a whole: loops inside it print other posts;
 *   - rich text: an element holding only text and inline elements is ONE candidate,
 *     its escaped text with bare tags ("The old site of <b>Northwind</b>"); a translation gets the
 *     source tags' attributes back by name and order, or is written as plain text;
 *   - also skipped (text already in some language other than the source): language
 *     switchers (`.uich-lang-switcher`, `.uich-lang-switcher-item`), any element carrying
 *     `hreflang`, a link to an address a switcher of this request linked to (Twig `languages()`
 *     in custom markup), or `lang` naming another language than the page's;
 *   - candidates: text nodes and `title`, `alt`, `placeholder`, `aria-label` attributes whose
 *     canonical text Uich_L10n_Strings::translatable() accepts and that are not already a
 *     translation of this request (Uich_L10n_Units::served()) nor a post title, menu label or
 *     term name the page printed (those are objects the pipeline translates), nor text that
 *     WordPress translated for this locale during the request (gettext, gettext_with_context,
 *     ngettext, ngettext_with_context: every output with a translation in the loaded files is
 *     collected while the net is on, including `%s` patterns and the pieces between tags),
 *     nor text without a letter of the source language's script (Arabic on a Latin site);
 *   - one Uich_L10n_Strings::lookup() query; visible translations replace the text (surrounding
 *     whitespace kept), spliced by byte offset in one go;
 *   - texts with no row are recorded (Uich_L10n_Strings::record(): ≤ 50 per request, ≤ 5,000 per
 *     language) on a discovery request only: an anonymous request the module makes itself
 *     (discover(): loopback GET with a signed, short-lived `X-Uich-L10n-Discover` header) on a
 *     page that may be cached. A visitor's view never writes to the database (one page model,
 *     2026-11-03); personal pages (logged-in users, `no-store`/`private` responses) never feed
 *     the list. Search results and 404s are recorded only from the discovery pass's own
 *     addresses (view_urls()). The AI is never called here: the pipeline translates recorded
 *     strings in the background.
 *
 * Any error inside the pass returns the page unchanged (markers removed).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The tag processor the pass scans pages with (its own file).
require_once __DIR__ . '/class-uich-l10n-safety-scanner.php';

if ( ! class_exists( 'Uich_L10n_Safety_Net' ) ) {

	/**
	 * Safety net.
	 */
	class Uich_L10n_Safety_Net {

		/**
		 * Content markers (removed by the pass).
		 */
		const OPEN  = '<!--uich-l10n:skip-->';
		const CLOSE = '<!--/uich-l10n:skip-->';

		/**
		 * Distinct candidate texts per page, at most (one lookup query holds 500).
		 */
		const MAX_TEXTS = 500;

		/**
		 * Elements whose whole subtree is skipped (tracked by depth). Atomic elements of the tag
		 * processor (SCRIPT, STYLE, TEXTAREA, TITLE, IFRAME, NOEMBED, NOFRAMES, XMP) never yield text.
		 */
		const SKIP_TAGS = array(
			'NOSCRIPT' => true,
			'TEMPLATE' => true,
			'CODE'     => true,
			'PRE'      => true,
			'SVG'      => true,
			'MATH'     => true,
		);

		/**
		 * Void elements: an attribute that excludes one has no subtree to skip.
		 */
		const VOID = array(
			'AREA'   => true,
			'BASE'   => true,
			'BR'     => true,
			'COL'    => true,
			'EMBED'  => true,
			'HR'     => true,
			'IMG'    => true,
			'INPUT'  => true,
			'LINK'   => true,
			'META'   => true,
			'SOURCE' => true,
			'TRACK'  => true,
			'WBR'    => true,
			'PARAM'  => true,
		);

		/**
		 * Translatable attributes.
		 */
		const ATTRS = array( 'title', 'alt', 'placeholder', 'aria-label' );

		/**
		 * Inline elements: an element holding only text and these is one candidate.
		 */
		const INLINE = array(
			'A'      => true,
			'ABBR'   => true,
			'B'      => true,
			'BR'     => true,
			'CITE'   => true,
			'EM'     => true,
			'I'      => true,
			'MARK'   => true,
			'Q'      => true,
			'S'      => true,
			'SMALL'  => true,
			'SPAN'   => true,
			'STRONG' => true,
			'SUB'    => true,
			'SUP'    => true,
			'TIME'   => true,
			'U'      => true,
		);

		/**
		 * Elements the tag processor returns as one token (content and closer included).
		 */
		const ATOMIC = array(
			'SCRIPT'   => true,
			'STYLE'    => true,
			'TEXTAREA' => true,
			'TITLE'    => true,
			'IFRAME'   => true,
			'NOEMBED'  => true,
			'NOFRAMES' => true,
			'XMP'      => true,
		);

		/**
		 * Posts whose units are read for owned texts, at most.
		 */
		const MAX_POSTS = 500;

		/**
		 * Translated posts the page printed (the_content, the_excerpt, query results): ID => true.
		 *
		 * @var array<int,bool>
		 */
		private static $posts = array();

		/**
		 * Source hashes of those posts' units in the page's language (this pass).
		 *
		 * @var array<string,bool>
		 */
		private static $owned = array();

		/**
		 * Source texts of those posts' units (rows that store their source): text => true.
		 *
		 * @var array<string,bool>
		 */
		private static $owned_text = array();

		/**
		 * Posts whose meta the page loaded: ID => true (type checked later).
		 *
		 * @var array<int,bool>
		 */
		private static $loaded = array();

		/**
		 * Whether the buffer is open in this request.
		 *
		 * @var bool
		 */
		private static $running = false;

		/**
		 * Whether this request may record new strings.
		 *
		 * @var bool
		 */
		private static $record = false;

		/**
		 * Live editor: collect the strings applied, record nothing.
		 *
		 * @var bool
		 */
		private static $collect = false;

		/**
		 * Texts already handled by the module on this page (canonical => true).
		 *
		 * @var array<string,bool>
		 */
		private static $known = array();

		/**
		 * Names of objects the page printed (post titles, term names, menu labels): canonical => true.
		 * A text that holds one is a filled-in template ("Add to cart: “Tasse du studio”") and is
		 * never recorded.
		 *
		 * @var array<string,bool>
		 */
		private static $names = array();

		/**
		 * Shortest object name looked for inside a text (characters).
		 */
		const NAME_MIN = 5;

		/**
		 * Gettext output translated for this request's locale: raw translation => true.
		 *
		 * @var array<string,bool>
		 */
		private static $said = array();

		/**
		 * Gettext output equal to its original (the translation may still exist, e.g. "Total"):
		 * "context\4domain\4text" => { text, context, domain }; checked for the page's candidates only.
		 *
		 * @var array<string,array>
		 */
		private static $same = array();

		/**
		 * Whether the gettext collectors are hooked.
		 *
		 * @var bool
		 */
		private static $listening = false;

		/**
		 * Gettext outputs collected per request, at most (memory bound).
		 */
		const MAX_SAID = 20000;

		/**
		 * Scripts of languages not written in Latin letters (language subtag => Unicode script
		 * names, comma-separated). Any other source language is taken as Latin-script.
		 */
		const SCRIPTS = array(
			'ar'  => 'Arabic',
			'ary' => 'Arabic',
			'arz' => 'Arabic',
			'azb' => 'Arabic',
			'ckb' => 'Arabic',
			'fa'  => 'Arabic',
			'ps'  => 'Arabic',
			'sd'  => 'Arabic',
			'ug'  => 'Arabic',
			'ur'  => 'Arabic',
			'he'  => 'Hebrew',
			'yi'  => 'Hebrew',
			'ru'  => 'Cyrillic',
			'uk'  => 'Cyrillic',
			'bg'  => 'Cyrillic',
			'bel' => 'Cyrillic',
			'be'  => 'Cyrillic',
			'mk'  => 'Cyrillic',
			'sr'  => 'Cyrillic',
			'kk'  => 'Cyrillic',
			'ky'  => 'Cyrillic',
			'mn'  => 'Cyrillic',
			'tt'  => 'Cyrillic',
			'tg'  => 'Cyrillic',
			'ba'  => 'Cyrillic',
			'sah' => 'Cyrillic',
			'el'  => 'Greek',
			'zh'  => 'Han',
			'ja'  => 'Han,Hiragana,Katakana',
			'ko'  => 'Hangul',
			'th'  => 'Thai',
			'lo'  => 'Lao',
			'km'  => 'Khmer',
			'my'  => 'Myanmar',
			'hi'  => 'Devanagari',
			'mr'  => 'Devanagari',
			'ne'  => 'Devanagari',
			'bn'  => 'Bengali',
			'as'  => 'Bengali',
			'pa'  => 'Gurmukhi',
			'gu'  => 'Gujarati',
			'or'  => 'Oriya',
			'ta'  => 'Tamil',
			'te'  => 'Telugu',
			'kn'  => 'Kannada',
			'ml'  => 'Malayalam',
			'si'  => 'Sinhala',
			'ka'  => 'Georgian',
			'hy'  => 'Armenian',
			'am'  => 'Ethiopic',
			'ti'  => 'Ethiopic',
			'bo'  => 'Tibetan',
			'dzo' => 'Tibetan',
			'dv'  => 'Thaana',
		);

		/**
		 * This pass: the page's primary language subtag ('fr') and the source script pattern.
		 *
		 * @var string
		 */
		private static $page_lang = '';

		/**
		 * Pattern a source-language text must match (one letter of its script).
		 *
		 * @var string
		 */
		private static $script = '';

		/**
		 * Partial output kept until the final chunk.
		 *
		 * @var string
		 */
		private static $held = '';

		/**
		 * Numbers of the last pass: { ms, texts, applied, recorded, queries }.
		 *
		 * @var array
		 */
		public static $last = array();

		/**
		 * Hook in (front end only).
		 *
		 * @return void
		 */
		public static function init() {
			if ( ! Uich_L10n_Router::is_front() ) {
				return;
			}
			add_action( 'template_redirect', array( __CLASS__, 'start' ), 999 );
			// Text WordPress translates for this locale is in the page's language already: collect it
			// from the start of the request (labels are often translated long before they print).
			if ( Uich_L10n_Languages::get( 'safety' ) && ! Uich_L10n_Context::is_default() && ! wp_doing_ajax() && ! wp_doing_cron() ) {
				self::listen( true );
			}
		}

		/**
		 * Hook or unhook the gettext collectors.
		 *
		 * @param bool $on On.
		 * @return void
		 */
		public static function listen( $on ) {
			if ( (bool) $on === self::$listening ) {
				return;
			}
			self::$listening = (bool) $on;
			$fn              = $on ? 'add_filter' : 'remove_filter';
			$fn( 'gettext', array( __CLASS__, 'saw_gettext' ), PHP_INT_MAX, 3 );
			$fn( 'gettext_with_context', array( __CLASS__, 'saw_gettext_context' ), PHP_INT_MAX, 4 );
			$fn( 'ngettext', array( __CLASS__, 'saw_ngettext' ), PHP_INT_MAX, 5 );
			$fn( 'ngettext_with_context', array( __CLASS__, 'saw_ngettext_context' ), PHP_INT_MAX, 6 );
		}

		/**
		 * `gettext` (PHP_INT_MAX): remember the output (unchanged).
		 *
		 * @param string $translation Translation.
		 * @param string $text        Original.
		 * @param string $domain      Text domain.
		 * @return string
		 */
		public static function saw_gettext( $translation, $text = '', $domain = 'default' ) {
			self::said( $translation, $text, '', $domain );
			return $translation;
		}

		/**
		 * `gettext_with_context` (PHP_INT_MAX).
		 *
		 * @param string $translation Translation.
		 * @param string $text        Original.
		 * @param string $context     Context.
		 * @param string $domain      Text domain.
		 * @return string
		 */
		public static function saw_gettext_context( $translation, $text = '', $context = '', $domain = 'default' ) {
			self::said( $translation, $text, $context, $domain );
			return $translation;
		}

		/**
		 * `ngettext` (PHP_INT_MAX).
		 *
		 * @param string $translation Translation.
		 * @param string $single      Singular original.
		 * @param string $plural      Plural original.
		 * @param int    $number      Number.
		 * @param string $domain      Text domain.
		 * @return string
		 */
		public static function saw_ngettext( $translation, $single = '', $plural = '', $number = 1, $domain = 'default' ) {
			self::said( $translation, $translation === $plural ? $plural : $single, '', $domain );
			return $translation;
		}

		/**
		 * `ngettext_with_context` (PHP_INT_MAX).
		 *
		 * @param string $translation Translation.
		 * @param string $single      Singular original.
		 * @param string $plural      Plural original.
		 * @param int    $number      Number.
		 * @param string $context     Context.
		 * @param string $domain      Text domain.
		 * @return string
		 */
		public static function saw_ngettext_context( $translation, $single = '', $plural = '', $number = 1, $context = '', $domain = 'default' ) {
			self::said( $translation, $translation === $plural ? $plural : $single, $context, $domain );
			return $translation;
		}

		/**
		 * Remember one gettext output: a different translation at once; an output equal to its
		 * original only as a candidate (whether a translation exists is asked for page texts only).
		 *
		 * @param mixed $translation Translation.
		 * @param mixed $text        Original.
		 * @param mixed $context     Context.
		 * @param mixed $domain      Text domain.
		 * @return void
		 */
		private static function said( $translation, $text, $context, $domain ) {
			if ( ! is_string( $translation ) || '' === $translation || isset( self::$said[ $translation ] ) || count( self::$said ) + count( self::$same ) >= self::MAX_SAID ) {
				return;
			}
			if ( $translation !== $text ) {
				self::$said[ $translation ] = true;
				return;
			}
			$domain = is_string( $domain ) && '' !== $domain ? $domain : 'default';
			$ctx    = is_string( $context ) ? $context : '';
			$k      = $ctx . "\4" . $domain . "\4" . $translation;
			if ( ! isset( self::$same[ $k ] ) ) {
				self::$same[ $k ] = array( $translation, $ctx, $domain );
			}
		}

		/**
		 * Whether the net may run on this request (setting, language, request kind).
		 *
		 * @return bool
		 */
		public static function eligible() {
			if ( ! Uich_L10n_Languages::get( 'safety' ) || Uich_L10n_Context::is_default() || ! Uich_L10n_Schema::current() ) {
				return false;
			}
			$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared only.
			if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
				return false;
			}
			if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() ) ) {
				return false;
			}
			if ( is_feed() || is_robots() || is_embed() || is_preview() || is_trackback() || ( function_exists( 'is_favicon' ) && is_favicon() ) || '' !== (string) get_query_var( 'sitemap' ) ) {
				return false;
			}
			return ! Uich_L10n_Router::page_excluded();
		}

		/**
		 * `template_redirect` (999): open the buffer.
		 *
		 * @return void
		 */
		public static function start() {
			if ( self::$running ) {
				return;
			}
			if ( ! self::eligible() ) {
				self::listen( false );
				return;
			}
			$editing = class_exists( 'Uich_L10n_Live_Edit' ) && Uich_L10n_Live_Edit::active();
			if ( $editing && ! current_user_can( 'manage_options' ) ) {
				self::listen( false );
				return; // Strings belong to the site's settings; others edit the page's objects only.
			}
			self::listen( true );
			self::$running = true;
			self::$collect = $editing;
			// Recorded from the module's own signed loopback only (a visitor's view never writes), and
			// not from an address with query arguments other than the loopback's own marker. Its
			// search results and not-found pages count too (view_urls()): their texts show nowhere else.
			self::$record     = ! $editing && ! is_user_logged_in() && self::discovery_request() && ! array_diff( array_keys( $_GET ), array( 'uich_l10n_discover' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only the argument names are read.
			self::$known      = array();
			self::$names      = array();
			self::$posts      = array();
			self::$owned      = array();
			self::$loaded     = array();
			self::$held       = '';
			self::$owned_text = array();
			foreach ( array( 'the_content', 'the_excerpt', 'woocommerce_short_description' ) as $hook ) {
				add_filter( $hook, array( __CLASS__, 'wrap' ), PHP_INT_MAX );
			}
			add_filter( 'the_posts', array( __CLASS__, 'saw_posts' ), PHP_INT_MAX );
			// Posts loaded with filters suppressed (get_posts(), relationship fields) still load their meta.
			add_filter( 'update_post_metadata_cache', array( __CLASS__, 'saw_meta' ), PHP_INT_MAX, 2 );
			add_filter( 'the_title', array( __CLASS__, 'saw_title' ), PHP_INT_MAX, 2 );
			// An author's name is a person's name, never a string ("root" on every post).
			add_filter( 'the_author', array( __CLASS__, 'saw_name' ), PHP_INT_MAX );
			add_filter( 'get_the_author_display_name', array( __CLASS__, 'saw_name' ), PHP_INT_MAX );
			add_filter( 'wp_get_nav_menu_items', array( __CLASS__, 'saw_menu' ), PHP_INT_MAX );
			// Attachment text (alt, title, caption) is media, never a string: the media switch decides.
			add_filter( 'wp_get_attachment_image_attributes', array( __CLASS__, 'saw_image' ), PHP_INT_MAX, 2 );
			add_filter( 'wp_get_attachment_caption', array( __CLASS__, 'saw_caption' ), PHP_INT_MAX );
			foreach ( array( 'get_term', 'get_terms', 'wp_get_object_terms', 'get_the_terms' ) as $hook ) {
				add_filter( $hook, array( __CLASS__, 'saw_terms' ), PHP_INT_MAX );
			}
			ob_start( array( __CLASS__, 'callback' ) );
		}

		/**
		 * Remember the translated post whose content or excerpt prints (its units'
		 * texts belong to the pipeline). The content itself is no longer skipped as a whole:
		 * a Composer loop inside it prints other posts' fields. Unchanged output.
		 *
		 * @param string $content Rendered content.
		 * @return string
		 */
		public static function wrap( $content ) {
			if ( ! is_string( $content ) || '' === trim( $content ) ) {
				return $content;
			}
			// The loop's own post object: get_post_type( $id ) would read the post again when another
			// plugin dropped the post cache after the main query primed it (one query per post).
			$post = get_post();
			if ( $post instanceof WP_Post && $post->ID > 0 && '' !== Uich_L10n_Languages::mode_for_post_type( (string) $post->post_type ) ) {
				self::see( (int) $post->ID );
			}
			return $content;
		}

		/**
		 * `the_posts` (last, while the net runs): remember the translated posts every query of the
		 * page returned (the main query, Composer loops, widgets).
		 *
		 * @param mixed $posts Posts.
		 * @return mixed Unchanged.
		 */
		public static function saw_posts( $posts ) {
			foreach ( is_array( $posts ) ? $posts : array() as $post ) {
				if ( $post instanceof WP_Post && '' !== Uich_L10n_Languages::mode_for_post_type( (string) $post->post_type ) ) {
					self::see( (int) $post->ID );
				}
			}
			return $posts;
		}

		/**
		 * `update_post_metadata_cache` (while the net runs): posts whose meta the page loads, kept
		 * by ID; their type is checked from the post cache when the pass runs (no query).
		 *
		 * @param mixed $check Short-circuit value (returned unchanged).
		 * @param int[] $ids   Post IDs.
		 * @return mixed
		 */
		public static function saw_meta( $check, $ids = array() ) {
			foreach ( is_array( $ids ) ? $ids : array() as $id ) {
				if ( count( self::$loaded ) >= self::MAX_POSTS * 4 ) {
					break;
				}
				self::$loaded[ (int) $id ] = true;
			}
			return $check;
		}

		/**
		 * Remember one post.
		 *
		 * @param int $id Post ID.
		 * @return void
		 */
		private static function see( $id ) {
			if ( $id > 0 && ( isset( self::$posts[ $id ] ) || count( self::$posts ) < self::MAX_POSTS ) ) {
				self::$posts[ $id ] = true;
			}
		}

		/**
		 * Remember a printed post title (an object of its own, never a string).
		 *
		 * @param string $title Title.
		 * @param int    $id    Post ID.
		 * @return string Unchanged.
		 */
		public static function saw_title( $title, $id = 0 ) {
			self::know( $title, true );
			return $title;
		}

		/**
		 * `the_author`, `get_the_author_display_name` (last): remember a printed person's name.
		 *
		 * @param mixed $name Name.
		 * @return mixed Unchanged.
		 */
		public static function saw_name( $name ) {
			self::know( is_string( $name ) ? $name : '', true );
			return $name;
		}

		/**
		 * `wp_get_attachment_image_attributes` (last): an image's alt and title are the attachment's
		 * text (media), never strings: translated by the media overlay when media is on, left as they
		 * are when it is off. Unchanged output.
		 *
		 * @param mixed $attr       Attributes.
		 * @param mixed $attachment Attachment post.
		 * @return mixed
		 */
		public static function saw_image( $attr, $attachment = null ) {
			if ( is_array( $attr ) ) {
				self::know( isset( $attr['alt'] ) ? (string) $attr['alt'] : '' );
				self::know( isset( $attr['title'] ) ? (string) $attr['title'] : '' );
			}
			return $attr;
		}

		/**
		 * `wp_get_attachment_caption` (last): a caption is the attachment's text.
		 *
		 * @param mixed $caption Caption.
		 * @return mixed Unchanged.
		 */
		public static function saw_caption( $caption ) {
			self::know( is_string( $caption ) ? $caption : '' );
			return $caption;
		}

		/**
		 * The text of every attachment whose meta the page loaded (alt, title, caption), from the
		 * caches only (no query): media, not strings, whether the media switch is on (the media
		 * pipeline owns it, pending or not) or off (it stays as it is in every language).
		 *
		 * @return void
		 */
		private static function attachment_text() {
			foreach ( array_keys( self::$loaded ) as $id ) {
				$post = wp_cache_get( (int) $id, 'posts' );
				if ( ! is_object( $post ) || ! isset( $post->post_type ) || 'attachment' !== $post->post_type ) {
					continue;
				}
				self::know( isset( $post->post_title ) ? (string) $post->post_title : '' );
				self::know( isset( $post->post_excerpt ) ? (string) $post->post_excerpt : '' );
				$meta = wp_cache_get( (int) $id, 'post_meta' );
				if ( is_array( $meta ) && isset( $meta['_wp_attachment_image_alt'][0] ) ) {
					self::know( (string) $meta['_wp_attachment_image_alt'][0] );
				}
			}
		}

		/**
		 * Remember menu labels and title attributes.
		 *
		 * @param array $items Menu items.
		 * @return array Unchanged.
		 */
		public static function saw_menu( $items ) {
			foreach ( (array) $items as $item ) {
				if ( is_object( $item ) ) {
					self::know( isset( $item->title ) ? $item->title : '', true );
					self::know( isset( $item->attr_title ) ? $item->attr_title : '' );
				}
			}
			return $items;
		}

		/**
		 * Remember term names and descriptions of translated taxonomies.
		 *
		 * @param mixed $value Term or terms.
		 * @return mixed Unchanged.
		 */
		public static function saw_terms( $value ) {
			foreach ( is_array( $value ) ? $value : array( $value ) as $term ) {
				if ( $term instanceof WP_Term ) {
					self::know( $term->name, true );
					self::know( $term->description );
				}
			}
			return $value;
		}

		/**
		 * The output buffer callback.
		 *
		 * @param string $buffer Output.
		 * @param int    $phase  PHP_OUTPUT_HANDLER_* flags.
		 * @return string
		 */
		public static function callback( $buffer, $phase = PHP_OUTPUT_HANDLER_FINAL ) {
			$buffer = (string) $buffer;
			if ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) {
				self::$held = '';
				return '';
			}
			if ( ! ( $phase & PHP_OUTPUT_HANDLER_FINAL ) ) {
				self::$held .= $buffer; // A flush in the middle: the pass needs the whole page.
				return '';
			}
			$html       = self::$held . $buffer;
			self::$held = '';
			try {
				if ( ! self::is_html() ) {
					return self::unmark( $html );
				}
				return self::process( $html, Uich_L10n_Context::current() );
			} catch ( Throwable $e ) {
				return self::unmark( $html );
			}
		}

		/**
		 * The pass on a whole page.
		 *
		 * @param string $html Page HTML.
		 * @param string $lang Language code.
		 * @return string
		 */
		public static function process( $html, $lang ) {
			global $wpdb;
			$t0 = microtime( true );
			$c0 = self::cpu();
			$q0 = (int) $wpdb->num_queries;

			// Translations the module served on this page (units applied at render) are not strings,
			// nor is what WordPress translated for this locale.
			self::$known += Uich_L10n_Units::served( $lang );
			self::prepare( $lang );
			// Texts of the page's posts and of the posts its loops printed belong to the pipeline,
			// pending ones included: one query.
			$qb               = (int) $wpdb->num_queries;
			self::$owned_text = array();
			self::$owned      = self::owned( $lang );
			$qb               = (int) $wpdb->num_queries - $qb;
			self::attachment_text();
			$patterns = self::gettext_known();
			$found    = self::scan( $html );
			$found    = self::drop_translated( $found, $patterns );
			$texts    = array_keys( $found['texts'] );
			// Texts that differ only by their numbers ("Showing all 4 results") are one string: the
			// gettext template they were printed from, looked up in the same query.
			$numbered = self::numbered( $texts );
			$ask      = $texts;
			foreach ( $numbered as $info ) {
				$ask[] = $info[0];
			}
			// Texts filled from a text template ("Add to cart: “%s”"): looked up as the template.
			$worded = array();
			$filled = self::text_templates();
			if ( $filled ) {
				foreach ( $texts as $text ) {
					if ( isset( $numbered[ $text ] ) ) {
						continue;
					}
					foreach ( $filled as $regex => $template ) {
						if ( preg_match( $regex, (string) $text, $m ) ) {
							$worded[ $text ] = array( $template, $m[1] );
							$ask[]           = $template;
							break;
						}
					}
				}
			}
			$ask = array_values( array_unique( $ask ) );
			if ( count( $ask ) > self::MAX_TEXTS ) {
				$ask      = $texts; // One lookup query holds MAX_TEXTS: the page's own texts first.
				$numbered = array();
				$worded   = array();
			}
			$rows = $ask ? Uich_L10n_Strings::lookup( $lang, $ask ) : array();
			foreach ( $numbered as $text => $info ) {
				if ( ! isset( $rows[ $text ] ) && isset( $rows[ $info[0] ] ) ) {
					$row           = $rows[ $info[0] ];
					$row['value']  = null === $row['value'] ? null : self::fill( (string) $row['value'], $info[0], $info[1] );
					$rows[ $text ] = $row; // Known (the template is recorded); shown filled in when translated.
				}
			}
			foreach ( $worded as $text => $info ) {
				if ( ! isset( $rows[ $text ] ) && isset( $rows[ $info[0] ] ) ) {
					$row           = $rows[ $info[0] ];
					$row['value']  = null === $row['value'] ? null : self::fill( (string) $row['value'], $info[0], array( $info[1] ) );
					$rows[ $text ] = $row;
				}
			}

			// Attribute edits per tag (several attributes of one tag merged), then text and rich edits.
			$tags    = array();
			$applied = array();
			foreach ( $found['spots'] as $spot ) {
				if ( 'attr' !== $spot['kind'] || ! isset( $rows[ $spot['text'] ] ) || null === $rows[ $spot['text'] ]['value'] ) {
					continue;
				}
				$start = $spot['start'];
				$tag   = new WP_HTML_Tag_Processor( isset( $tags[ $start ] ) ? $tags[ $start ][1] : substr( $html, $start, $spot['length'] ) );
				if ( $tag->next_tag() && $tag->set_attribute( $spot['attr'], (string) $rows[ $spot['text'] ]['value'] ) ) {
					$tags[ $start ] = array( $spot['length'], $tag->get_updated_html() );
				}
				$applied[ $rows[ $spot['text'] ]['key'] ] = array( $spot['text'], $rows[ $spot['text'] ] );
			}
			$edits = array();
			$cover = array(); // Ranges replaced as a whole (rich text): attribute edits inside are part of them.
			foreach ( $found['spots'] as $spot ) {
				$text = $spot['text'];
				if ( 'attr' === $spot['kind'] || ! isset( $rows[ $text ] ) || null === $rows[ $text ]['value'] ) {
					continue;
				}
				$value = (string) $rows[ $text ]['value'];
				$raw   = substr( $html, $spot['start'], $spot['length'] );
				$lead  = preg_match( '/^\s+/', $raw, $m ) ? $m[0] : '';
				$trail = preg_match( '/\s+$/', $raw, $m ) ? $m[0] : '';
				if ( 'rich' === $spot['kind'] ) {
					$edits[] = array( $spot['start'], $spot['length'], $lead . self::rebuild( trim( $raw ), $spot['start'] + strlen( $lead ), $value, $tags ) . $trail );
					$cover[] = array( $spot['start'], $spot['start'] + $spot['length'] );
				} else {
					$edits[] = array( $spot['start'], $spot['length'], $lead . htmlspecialchars( $value, ENT_NOQUOTES, 'UTF-8' ) . $trail );
				}
				$applied[ $rows[ $text ]['key'] ] = array( $text, $rows[ $text ] );
			}
			foreach ( $tags as $start => $tag ) {
				foreach ( $cover as $range ) {
					if ( $start >= $range[0] && $start < $range[1] ) {
						continue 2;
					}
				}
				$edits[] = array( $start, $tag[0], $tag[1] );
			}
			$out = self::splice( $html, $edits );

			$recorded = 0;
			if ( self::$record && ( is_404() || ! self::personal() ) ) { // WordPress sends no-cache headers with every 404.
				$new = array();
				foreach ( $texts as $text ) {
					if ( ! isset( $rows[ $text ] ) ) {
						$new[] = isset( $numbered[ $text ] ) ? $numbered[ $text ][0] : $text;
					}
				}
				$new = array_values( array_unique( $new ) );
				if ( $new ) {
					// The page's own language only (the third argument is ignored by an older core).
					$new      = self::unfilled( $new, Uich_L10n_Strings::MAX_NEW );
					$recorded = $new ? Uich_L10n_Strings::record( $new, self::path(), $lang ) : 0;
				}
			}
			if ( self::$collect && $applied ) {
				$out = self::edit_data( $out, $applied );
			}
			self::$last = array(
				'ms'       => round( ( microtime( true ) - $t0 ) * 1000, 3 ),
				'cpu_ms'   => $c0 < 0 ? -1 : round( ( self::cpu() - $c0 ) * 1000, 3 ), // The work, whatever the host's load.
				'texts'    => count( $texts ),
				'applied'  => count( $edits ),
				'recorded' => (int) $recorded,
				'owned'    => count( self::$owned ) + count( self::$owned_text ),
				'owned_q'  => $qb,
				'queries'  => (int) $wpdb->num_queries - $q0,
			);
			return self::unmark( $out );
		}

		/**
		 * CPU time of this process so far (user + system), in seconds; -1 when unknown.
		 *
		 * @return float
		 */
		private static function cpu() {
			$u = function_exists( 'getrusage' ) ? getrusage() : array();
			return isset( $u['ru_utime.tv_sec'] ) ? $u['ru_utime.tv_sec'] + $u['ru_utime.tv_usec'] / 1e6 + $u['ru_stime.tv_sec'] + $u['ru_stime.tv_usec'] / 1e6 : -1.0;
		}

		/**
		 * Source hashes of every unit of the page's posts in a language: the queried
		 * object and the posts the page printed (the_content, the_excerpt, loops' queries), each as
		 * its source. The same query reads the visible values: a page prints its translated
		 * field values (applied from these units), which are text in the page's language, never
		 * leftovers; they join the known texts. One query; none when the
		 * page printed no translated post.
		 *
		 * @param string $lang Language code.
		 * @return array<string,bool> source_hash => true.
		 */
		public static function owned( $lang ) {
			global $wpdb;
			$ids    = self::$posts;
			$object = isset( $GLOBALS['wp_query'] ) && $GLOBALS['wp_query'] instanceof WP_Query ? $GLOBALS['wp_query']->get_queried_object() : null;
			if ( $object instanceof WP_Post && '' !== Uich_L10n_Languages::mode_for_post_type( (string) $object->post_type ) ) {
				$ids = array( (int) $object->ID => true ) + $ids;
			}
			foreach ( array_keys( self::$loaded ) as $id ) {
				$post = isset( $ids[ $id ] ) ? null : wp_cache_get( $id, 'posts' );
				// Type from the post cache, meta from the meta cache: never a query here.
				if ( is_object( $post ) && isset( $post->post_type ) && '' !== Uich_L10n_Languages::mode_for_post_type( (string) $post->post_type ) && false !== wp_cache_get( $id, 'post_meta' ) ) {
					$ids[ $id ] = true;
				}
			}
			$queried = $object instanceof WP_Post ? (int) $object->ID : 0;
			$sources = array();
			foreach ( array_keys( $ids ) as $id ) {
				if ( (int) $id !== $queried && false === wp_cache_get( (int) $id, 'post_meta' ) ) {
					continue; // A query that skipped meta (get_pages(), `update_post_meta_cache` off): no lookup.
				}
				$sources[ (int) $id ] = true;
				if ( count( $sources ) >= self::MAX_POSTS ) {
					break;
				}
			}
			if ( ! $sources || ! Uich_L10n_Schema::ready() ) {
				return array();
			}
			$ids  = array_keys( $sources );
			$rows = array();
			if ( class_exists( 'Uich_L10n_Overlay_Posts' ) ) {
				// The rows the page's own units read already holds (every state): no second read.
				list( $rows, $ids ) = Uich_L10n_Overlay_Posts::owned_rows( $ids, (string) $lang );
			}
			if ( $ids ) {
				$table = Uich_L10n_Schema::units_table();
				$more  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						'SELECT source_hash, state, value' . ( Uich_L10n_Schema::current() ? ', source' : '' ) . " FROM {$table} WHERE object_type = 'post' AND lang = %s AND object_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Table name from the schema; fixed column literal; one %d per ID.
						array_merge( array( (string) $lang ), $ids )
					),
					ARRAY_A
				);
				$rows  = array_merge( $rows, (array) $more );
			}
			$out = array();
			foreach ( (array) $rows as $row ) {
				$source = isset( $row['source'] ) ? (string) $row['source'] : '';
				if ( '' !== trim( $source ) ) {
					// The source text itself (schema 2): compared as text, no hash per candidate.
					self::$owned_text[ Uich_L10n_Hash::normalize( $source ) ] = true;
					if ( false !== strpos( $source, '<' ) || false !== strpos( $source, '&' ) ) {
						self::$owned_text[ Uich_L10n_Strings::canonical( wp_strip_all_tags( $source ) ) ] = true;
					}
				} elseif ( '' !== (string) $row['source_hash'] ) {
					$out[ (string) $row['source_hash'] ] = true;
				}
				if ( '' !== (string) $row['value'] && in_array( (string) $row['state'], Uich_L10n_Units::VISIBLE, true ) ) {
					self::know( (string) $row['value'] );
					if ( false !== strpos( (string) $row['value'], '<' ) ) {
						self::$known[ trim( (string) preg_replace( '/[ \t\n\r\f]+/', ' ', (string) $row['value'] ) ) ] = true; // As a rich candidate reads.
					}
				}
			}
			return $out;
		}

		/**
		 * One walk: candidate texts and where they are, in page order.
		 *
		 * An element whose content is only text and inline elements (INLINE) is one candidate
		 * (kind `rich`): its escaped text with bare tags, the form of a pipeline unit,
		 * so "The old site of <b>Northwind</b>" is one string. An inline element wrapping the
		 * whole content is not part of the value. When a piece of it is text the page already
		 * owns (a served translation, an object's name, a pipeline unit, WordPress's own words),
		 * its pieces are candidates one by one instead (a loop row of fields joined by spans).
		 *
		 * @param string $html Page HTML.
		 * @return array { texts: text => true, spots: { kind: text|attr|rich, start, length, text, attr? }[] }
		 */
		public static function scan( $html ) {
			$texts  = array();
			$spots  = array();
			$p      = new Uich_L10n_Safety_Scanner( $html );
			$skip   = 0;   // Depth inside a skipped element.
			$name   = '';  // Its tag name.
			$mark   = 0;   // Depth inside content markers.
			$known  = self::$known;
			$owned  = self::$owned;
			$otext  = self::$owned_text;
			$script = self::$script;
			$loose  = null; // Known texts by their words only (built on first need).

			// 'ok' (a candidate), 'skip' (text something else owns or another language), 'no' (not text).
			$memo  = array();
			$check = function ( $text, $plain = null ) use ( $known, $owned, $otext, $script, &$loose, &$memo ) {
				$plain = null === $plain ? $text : $plain;
				$mk    = $text . "\0" . $plain;
				if ( isset( $memo[ $mk ] ) ) {
					return $memo[ $mk ];
				}
				if ( '' === $plain || isset( $known[ $text ] ) || isset( $known[ $plain ] ) ) {
					return $memo[ $mk ] = 'skip'; // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments
				}
				if ( ! Uich_L10n_Strings::translatable( $text ) ) {
					return $memo[ $mk ] = 'no'; // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments
				}
				if ( '' !== $script && ! preg_match( $script, $plain ) ) {
					return $memo[ $mk ] = 'skip'; // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments -- No letter of the source script.
				}
				// Without leading or trailing punctuation: a field value inside "(…)" or after "— ".
				$forms = array( $plain => true );
				if ( $text !== $plain ) {
					$forms[ $text ] = true;
				}
				$edge = (bool) preg_match( '/^[\p{P}\p{S}\s]|[\p{P}\p{S}\s]$/u', $plain );
				if ( $edge ) {
					foreach ( array( '/^[\p{P}\p{S}\s]+/u', '/[\p{P}\p{S}\s]+$/u', '/^[\p{P}\p{S}\s]+|[\p{P}\p{S}\s]+$/u' ) as $re ) {
						$core = preg_replace( $re, '', $plain );
						if ( is_string( $core ) && '' !== $core && $core !== $plain ) {
							if ( isset( $known[ $core ] ) ) {
								return $memo[ $mk ] = 'skip'; // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments
							}
							$forms[ $core ] = true;
						}
					}
				}
				if ( $owned || $otext ) {
					if ( false !== strpbrk( $plain, '&<>' ) ) {
						$forms[ htmlspecialchars( $plain, ENT_NOQUOTES, 'UTF-8' ) ] = true;
					}
					foreach ( array_keys( $forms ) as $form ) {
						if ( isset( $otext[ $form ] ) ) {
							return $memo[ $mk ] = 'skip'; // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments -- A pipeline unit's source text.
						}
					}
				}
				if ( $owned ) {
					foreach ( array_keys( $forms ) as $form ) {
						if ( isset( $owned[ Uich_L10n_Hash::of( (string) $form ) ] ) ) {
							return $memo[ $mk ] = 'skip'; // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments -- A pipeline unit of a post on this page (pending included).
						}
					}
				}
				if ( $edge || preg_match( '/[^\p{L}\p{N}\s]/u', $plain ) ) {
					// A known text with separators around it ("/ Boutique" in a breadcrumb): the same words.
					if ( null === $loose ) {
						$loose = array();
						foreach ( $known as $k => $unused ) {
							$w = self::words( (string) $k );
							if ( '' !== $w ) {
								$loose[ $w ] = true;
							}
						}
					}
					$w = self::words( $plain );
					if ( '' !== $w && isset( $loose[ $w ] ) ) {
						return $memo[ $mk ] = 'skip'; // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments
					}
				}
				if ( self::date_like( $plain ) ) {
					return $memo[ $mk ] = 'skip'; // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments -- A date WordPress wrote in the page's language.
				}
				return $memo[ $mk ] = 'ok'; // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments
			};
			$push  = function ( $text, $kind, $start, $length, $attr = '' ) use ( &$texts, &$spots ) {
				if ( ! isset( $texts[ $text ] ) && count( $texts ) >= self::MAX_TEXTS ) {
					return;
				}
				$texts[ $text ] = true;
				$spot           = array(
					'kind'   => $kind,
					'start'  => $start,
					'length' => $length,
					'text'   => $text,
				);
				if ( '' !== $attr ) {
					$spot['attr'] = $attr;
				}
				$spots[] = $spot;
			};
			$piece = function ( array $item ) use ( $check, $push ) {
				$text = Uich_L10n_Strings::canonical( $item[3] );
				if ( 'ok' === $check( $text ) ) {
					$push( $text, 'text', $item[1], $item[2] );
				}
			};
			// Pieces of a frame's subtree (text items).
			$pieces         = function ( $f ) use ( &$pieces ) {
				$out = array();
				foreach ( $f->items as $item ) {
					if ( 't' === $item[0] ) {
						$out[] = $item;
					} elseif ( 'f' === $item[0] ) {
						$out = array_merge( $out, $pieces( $item[1] ) );
					}
				}
				return $out;
			};
			$flatten        = null;
			$emit           = function ( $f ) use ( &$flatten, $pieces, $check, $push, $html ) {
				// An inline element around everything stays out of the value (as in pipeline units).
				while ( 1 === count( $f->items ) && 'f' === $f->items[0][0] ) { // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- $f changes each pass.
					$f = $f->items[0][1];
				}
				if ( 0 === $f->kids || $f->out < $f->in ) {
					$flatten( $f ); // No inline element inside: its texts one by one (the common case).
					return;
				}
				$list = $pieces( $f );
				if ( ! $list ) {
					$flatten( $f );
					return;
				}
				$raw     = substr( $html, $f->in, $f->out - $f->in );
				$value   = self::inline_value( $raw );
				$plain   = Uich_L10n_Strings::canonical( wp_strip_all_tags( str_replace( array( '<br/>', '<br>' ), ' ', $value ) ) );
				$verdict = $check( $value, $plain );
				if ( 'skip' === $verdict ) {
					return; // Owned as a whole (a translated value, a pipeline unit): nothing in it is a string.
				}
				foreach ( $list as $item ) {
					if ( 'skip' === $check( Uich_L10n_Strings::canonical( $item[3] ) ) ) {
						$flatten( $f ); // Part of it is owned elsewhere: the rest one by one.
						return;
					}
				}
				if ( 'ok' === $verdict ) {
					$push( $value, 'rich', $f->in, $f->out - $f->in );
				} else {
					$flatten( $f );
				}
			};
			$flatten        = function ( $f ) use ( &$emit, $piece ) {
				foreach ( $f->items as $item ) {
					if ( 't' === $item[0] ) {
						$piece( $item );
					} elseif ( 'f' === $item[0] ) {
						$emit( $item[1] );
					}
				}
			};
			$close          = function ( $f, $parent ) use ( $emit, $flatten ) {
				if ( $f->pure && $f->inline ) {
					$parent->items[] = array( 'f', $f );
					++$parent->kids;
					return;
				}
				if ( $f->pure ) {
					$emit( $f );
					return;
				}
				$flatten( $f );
				if ( $f->inline ) {
					$parent->pure = false;
				}
			};
			$frame          = function ( $tag, $in, $inline ) {
				$f         = new stdClass();
				$f->tag    = $tag;
				$f->in     = $in;
				$f->out    = -1;
				$f->pure   = $in >= 0;
				$f->inline = $inline;
				$f->items  = array();
				$f->kids   = 0;
				return $f;
			};
			$stack          = array( $frame( '', 0, false ) );
			$stack[0]->pure = false;

			while ( $p->next_token() ) {
				$type = $p->get_token_type();
				$top  = $stack[ count( $stack ) - 1 ];
				if ( '#text' === $type ) {
					if ( $skip ) {
						continue;
					}
					// The raw bytes: canonical() decodes entities itself, so the processor's own
					// decoding (the costliest step per text) is skipped.
					$span = $p->span();
					if ( ! $span ) {
						$top->pure = false;
						continue;
					}
					$raw = substr( $html, $span[0], $span[1] );
					if ( '' === trim( $raw ) ) {
						continue;
					}
					if ( $mark ) {
						$top->pure = false;
						continue;
					}
					$top->items[] = array( 't', $span[0], $span[1], $raw );
					continue;
				}
				if ( '#comment' === $type ) {
					$comment = $p->get_modifiable_text();
					if ( 'uich-l10n:skip' === $comment ) {
						++$mark;
					} elseif ( '/uich-l10n:skip' === $comment && $mark > 0 ) {
						--$mark;
					}
					if ( ! $skip ) {
						$top->pure = false;
					}
					continue;
				}
				if ( '#tag' !== $type ) {
					if ( ! $skip ) {
						$top->pure = false;
					}
					continue;
				}
				$tag = $p->get_tag();
				if ( $skip ) {
					if ( $tag === $name && ! $p->has_self_closing_flag() ) {
						$skip += $p->is_tag_closer() ? -1 : 1;
					}
					continue;
				}
				if ( $p->is_tag_closer() ) {
					for ( $i = count( $stack ) - 1; $i >= 1 && $stack[ $i ]->tag !== $tag; $i-- ) {
						continue;
					}
					if ( $i < 1 ) {
						continue; // A closer without its opener.
					}
					while ( count( $stack ) - 1 > $i ) { // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- array_pop() shrinks the stack each pass.
						$open       = array_pop( $stack );
						$open->pure = false; // Closed implicitly.
						$close( $open, $stack[ count( $stack ) - 1 ] );
					}
					$f    = array_pop( $stack );
					$span = $p->span();
					if ( $span ) {
						$f->out = $span[0];
					} else {
						$f->pure = false;
					}
					$close( $f, $stack[ count( $stack ) - 1 ] );
					continue;
				}
				$names = $p->get_attribute_names_with_prefix( '' );
				$void  = isset( self::VOID[ $tag ] ) || $p->has_self_closing_flag();
				if ( isset( self::SKIP_TAGS[ $tag ] ) || ( $names && self::excluded_tag( $p, $names ) ) ) {
					if ( ! $void ) {
						$skip = 1;
						$name = $tag;
					}
					$top->pure = false;
					continue;
				}
				if ( ! $mark && $names && 'LINK' !== $tag && 'META' !== $tag ) { // <link title="RSD">, <meta>: never shown.
					foreach ( self::ATTRS as $attr ) {
						if ( ! in_array( $attr, $names, true ) ) {
							continue;
						}
						$value = $p->get_attribute( $attr );
						if ( is_string( $value ) && '' !== trim( $value ) ) {
							$span = $p->span();
							$text = Uich_L10n_Strings::canonical( $value );
							if ( $span && 'ok' === $check( $text ) ) {
								$push( $text, 'attr', $span[0], $span[1], $attr );
							}
						}
					}
				}
				if ( isset( self::ATOMIC[ $tag ] ) ) {
					$top->pure = false; // Its content and closer are part of this one token.
					continue;
				}
				if ( $void ) {
					if ( 'BR' === $tag ) {
						$top->items[] = array( 'b' );
						++$top->kids;
					} else {
						$top->pure = false;
					}
					continue;
				}
				$inline = isset( self::INLINE[ $tag ] );
				if ( ! $inline ) {
					$top->pure = false;
				}
				$span    = $p->span();
				$stack[] = $frame( $tag, $span ? $span[0] + $span[1] : -1, $inline );
			}
			while ( count( $stack ) > 1 ) { // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- array_pop() shrinks the stack each pass.
				$open       = array_pop( $stack );
				$open->pure = false;
				$close( $open, $stack[ count( $stack ) - 1 ] );
			}
			$flatten( $stack[0] );

			// Page order (a deferred text comes after the attributes of later tags otherwise).
			usort(
				$spots,
				function ( $a, $b ) {
					return $a['start'] - $b['start'];
				}
			);
			$ordered = array();
			foreach ( $spots as $spot ) {
				$ordered[ $spot['text'] ] = true;
			}
			return array(
				'texts' => $ordered,
				'spots' => $spots,
			);
		}

		/**
		 * The value of an element holding only text and inline elements: text decoded and
		 * re-escaped, bare tags (`<strong>`, `</strong>`, `<br/>`), whitespace collapsed; the form
		 * the pipeline stores for inline units (Uich_L10n_Section_Units::canonical()).
		 *
		 * @param string $inner Inner HTML.
		 * @return string
		 */
		public static function inline_value( $inner ) {
			if ( class_exists( 'Uich_L10n_Section_Units' ) ) {
				return Uich_L10n_Section_Units::canonical( (string) $inner );
			}
			$out    = '';
			$offset = 0;
			$inner  = (string) $inner;
			if ( preg_match_all( Uich_L10n_Text::TAG, $inner, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
				foreach ( $m as $tag ) {
					$out   .= htmlspecialchars( html_entity_decode( substr( $inner, $offset, $tag[0][1] - $offset ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );
					$offset = $tag[0][1] + strlen( $tag[0][0] );
					$lower  = strtolower( $tag[2][0] );
					$out   .= 'br' === $lower ? '<br/>' : ( '/' === $tag[1][0] ? '</' . $lower . '>' : '<' . $lower . '>' );
				}
			}
			$out .= htmlspecialchars( html_entity_decode( substr( $inner, $offset ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );
			return trim( (string) preg_replace( '/[ \t\n\r\f]+/', ' ', $out ) );
		}

		/**
		 * The HTML of a translated rich value in its element: bare tags get the source tags'
		 * bytes (attributes included, translated attributes applied) by name, in order; a value
		 * whose tags do not match the source (another count per name, badly nested, a tag the
		 * source does not have) is written as plain text.
		 *
		 * @param string $inner Source inner HTML (trimmed).
		 * @param int    $at    Its byte offset in the page.
		 * @param string $value Stored value (escaped text, bare tags).
		 * @param array  $tags  Translated attribute edits: tag offset => { length, html }.
		 * @return string
		 */
		public static function rebuild( $inner, $at, $value, array $tags = array() ) {
			$source = array();
			if ( preg_match_all( Uich_L10n_Text::TAG, (string) $inner, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
				foreach ( $m as $tag ) {
					if ( '/' === $tag[1][0] ) {
						continue;
					}
					$lower              = strtolower( $tag[2][0] );
					$abs                = (int) $at + (int) $tag[0][1];
					$source[ $lower ][] = isset( $tags[ $abs ] ) ? $tags[ $abs ][1] : $tag[0][0];
				}
			}
			$parts = preg_split( '/(<\/?[a-z][a-z0-9-]*\/?>)/i', (string) $value, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
			$parts = is_array( $parts ) ? $parts : array( (string) $value );
			$count = array();
			$stack = array();
			$ok    = true;
			foreach ( $parts as $part ) {
				if ( ! preg_match( '/^<(\/?)([a-z][a-z0-9-]*)(\/?)>$/i', $part, $t ) ) {
					continue;
				}
				$lower = strtolower( $t[2] );
				if ( ! isset( self::INLINE[ strtoupper( $lower ) ] ) ) {
					$ok = false;
					break;
				}
				if ( 'br' === $lower ) {
					$count['br'] = isset( $count['br'] ) ? $count['br'] + 1 : 1;
				} elseif ( '/' === $t[1] ) {
					if ( array_pop( $stack ) !== $lower ) {
						$ok = false;
						break;
					}
				} else {
					$stack[]         = $lower;
					$count[ $lower ] = isset( $count[ $lower ] ) ? $count[ $lower ] + 1 : 1;
				}
			}
			if ( $ok && ! $stack ) {
				foreach ( $source as $lower => $list ) {
					if ( ( isset( $count[ $lower ] ) ? $count[ $lower ] : 0 ) !== count( $list ) ) {
						$ok = false;
						break;
					}
				}
				$ok = $ok && count( $count ) === count( array_intersect_key( $count, $source ) );
			} else {
				$ok = false;
			}
			$out = '';
			foreach ( $parts as $part ) {
				if ( preg_match( '/^<(\/?)([a-z][a-z0-9-]*)(\/?)>$/i', $part, $t ) ) {
					if ( ! $ok ) {
						$out .= 'br' === strtolower( $t[2] ) ? ' ' : '';
						continue;
					}
					$lower = strtolower( $t[2] );
					$out  .= '/' === $t[1] && 'br' !== $lower ? '</' . $lower . '>' : (string) array_shift( $source[ $lower ] );
					continue;
				}
				$out .= str_replace( array( '<', '>' ), array( '&lt;', '&gt;' ), $part );
			}
			return $ok ? $out : trim( (string) preg_replace( '/\s+/', ' ', $out ) );
		}

		/**
		 * Set the pass up for a language: the page's language subtag and the source script.
		 *
		 * @param string $lang Language code.
		 * @return void
		 */
		public static function prepare( $lang ) {
			$entry           = Uich_L10n_Languages::language( (string) $lang, false );
			self::$page_lang = self::primary( $entry && ! empty( $entry['locale'] ) ? (string) $entry['locale'] : (string) $lang );
			$default         = Uich_L10n_Languages::default_language();
			$source          = self::primary( isset( $default['locale'] ) ? (string) $default['locale'] : 'en' );
			$name            = isset( self::SCRIPTS[ $source ] ) ? self::SCRIPTS[ $source ] : 'Latin';
			/**
			 * Filters the Unicode script(s) of the source language for the safety net's script check
			 * (PCRE `\p{…}` names such as Latin, Arabic, Cyrillic, comma-separated; '' turns the check off).
			 *
			 * @param string $name   Script name.
			 * @param string $source Source language subtag.
			 */
			$name  = (string) apply_filters( 'uichemy/l10n/safety_source_script', $name, $source );
			$class = '';
			foreach ( array_filter( array_map( 'trim', explode( ',', $name ) ) ) as $one ) {
				$class .= preg_match( '/^[A-Za-z_]+$/', $one ) ? '\p{' . $one . '}' : '';
			}
			self::$script = '' === $class ? '' : '/[' . $class . ']/u';
			if ( '' !== self::$script && false === @preg_match( self::$script, '' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- A filtered name may be invalid: then no check.
				self::$script = '';
			}
		}

		/**
		 * A text's words only (letters and digits, single spaces): "/ [fr] Boutique" => "fr Boutique".
		 * '' when fewer than three letters remain.
		 *
		 * @param string $text Canonical text.
		 * @return string
		 */
		private static function words( $text ) {
			$w = trim( Uich_L10n_Text::replace( '/[^\p{L}\p{N}]+/u', ' ', (string) $text ) );
			return preg_match_all( '/\p{L}/u', $w ) >= 3 ? $w : '';
		}

		/**
		 * Month, weekday and am/pm names of this request's locale (lower case => true).
		 *
		 * @var array<string,bool>|null
		 */
		private static $date_names = null;

		/**
		 * Whether a text is a date or time WordPress printed in the page's language
		 * ("diciembre 2, 2026", "2 de diciembre de 2026", "mardi 3 décembre"): a number, a month,
		 * weekday or am/pm name of the locale, and no other word longer than three letters. It
		 * changes with every post, so it is never a string.
		 *
		 * @param string $text Canonical text.
		 * @return bool
		 */
		private static function date_like( $text ) {
			if ( ! preg_match( '/\d/', (string) $text ) || ! preg_match_all( '/\p{L}+/u', (string) $text, $m ) ) {
				return false;
			}
			if ( null === self::$date_names ) {
				global $wp_locale;
				self::$date_names = array();
				if ( is_object( $wp_locale ) ) {
					foreach ( array( 'month', 'month_genitive', 'month_abbrev', 'weekday', 'weekday_abbrev', 'meridiem' ) as $list ) {
						foreach ( isset( $wp_locale->$list ) ? (array) $wp_locale->$list : array() as $name ) {
							if ( preg_match_all( '/\p{L}+/u', (string) $name, $parts ) ) {
								foreach ( $parts[0] as $part ) {
									self::$date_names[ function_exists( 'mb_strtolower' ) ? mb_strtolower( $part, 'UTF-8' ) : strtolower( $part ) ] = true;
								}
							}
						}
					}
				}
			}
			$named = false;
			foreach ( $m[0] as $word ) {
				if ( isset( self::$date_names[ function_exists( 'mb_strtolower' ) ? mb_strtolower( $word, 'UTF-8' ) : strtolower( $word ) ] ) ) {
					$named = true;
				} elseif ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $word, 'UTF-8' ) : strlen( $word ) ) > 3 ) {
					return false;
				}
			}
			return $named;
		}

		/**
		 * The primary language subtag of a BCP 47 tag or WordPress locale, lower case: fr-FR => fr.
		 *
		 * @param string $tag Tag or locale.
		 * @return string
		 */
		public static function primary( $tag ) {
			$parts = preg_split( '/[-_]/', strtolower( trim( (string) $tag ) ) );
			return is_array( $parts ) && isset( $parts[0] ) ? (string) $parts[0] : '';
		}

		/**
		 * Add the gettext outputs of this request to the known texts: plain ones and the pieces
		 * between tags; outputs with placeholders (`%s`, `%1$d`) become patterns.
		 *
		 * @return string[] Patterns (one regex per chunk of templates).
		 */
		public static function gettext_known() {
			$templates = array();
			foreach ( self::$said as $raw => $unused ) {
				$raw = (string) $raw;
				foreach ( false === strpos( $raw, '<' ) ? array( $raw ) : preg_split( '/<[^>]*>/', $raw ) as $piece ) {
					if ( false !== strpos( $piece, '%' ) && preg_match( '/%(?:\d+\$)?[-+ 0#\']*\d*(?:\.\d+)?[bcdeEfFgGosuxX]/', $piece ) ) {
						$templates[ $piece ] = true;
						// The words around a placeholder often print on their own ("Prochain %s" with
						// the %s in a <span>): each part of three letters or more is known too.
						foreach ( (array) preg_split( '/%(?:\d+\$)?[-+ 0#\']*\d*(?:\.\d+)?[bcdeEfFgGosuxX]/', $piece ) as $part ) {
							$part = Uich_L10n_Strings::canonical( (string) $part );
							if ( '' !== $part && preg_match_all( '/\p{L}/u', $part ) >= 3 ) {
								self::$known[ $part ] = true;
							}
						}
						continue;
					}
					// canonical() only when it could change the text (entities, runs of whitespace).
					$text = false === strpbrk( $piece, "&\t\n\r" ) && false === strpos( $piece, '  ' ) ? trim( $piece ) : Uich_L10n_Strings::canonical( $piece );
					if ( '' !== $text ) {
						self::$known[ $text ] = true;
					}
				}
			}
			$alts = array();
			foreach ( array_keys( $templates ) as $template ) {
				$alt = self::template_regex( (string) $template );
				if ( '' !== $alt ) {
					$alts[] = $alt;
				}
			}
			$out = array();
			foreach ( array_chunk( $alts, 100 ) as $chunk ) {
				$out[] = '/^(?:' . implode( '|', $chunk ) . ')$/u';
			}
			return $out;
		}

		/**
		 * A translation with placeholders as a regex alternative ('' when it has fewer than three
		 * letters of its own: "%s" alone would match anything).
		 *
		 * @param string $template Translation, e.g. "Affichage des %d résultats".
		 * @return string
		 */
		private static function template_regex( $template ) {
			$text  = Uich_L10n_Strings::canonical( $template );
			$parts = preg_split( '/%(?:\d+\$)?[-+ 0#\']*\d*(?:\.\d+)?[bcdeEfFgGosuxX]/', str_replace( '%%', "\1", $text ) );
			if ( ! is_array( $parts ) || count( $parts ) < 2 ) {
				return '';
			}
			$letters = preg_match_all( '/\p{L}/u', implode( '', $parts ) );
			if ( $letters < 3 ) {
				return '';
			}
			$quoted = array();
			foreach ( $parts as $part ) {
				$quoted[] = str_replace( "\1", '%', preg_quote( $part, '/' ) );
			}
			return implode( '.+?', $quoted );
		}

		/**
		 * Printf placeholder (`%d`, `%1$s`, `%.2f`).
		 */
		const PLACEHOLDER = '%(?:\\d+\\$)?[-+ 0#\']*\\d*(?:\\.\\d+)?[bcdeEfFgGosuxX]';

		/**
		 * A number as pages print it (digits, with group and decimal separators inside).
		 */
		const NUMBER = '\\d(?:[\\d.,\\x{00A0}\\x{202F}]*\\d)?';

		/**
		 * Page texts printed from a gettext template with placeholders that kept its original
		 * wording (no translation in the loaded files), where every placeholder holds a number:
		 * text => array( template (canonical), values in placeholder order ). Only plain text.
		 *
		 * @param string[] $texts Candidate texts.
		 * @return array<string,array>
		 */
		public static function numbered( array $texts ) {
			// Both sides reduced to one shape, every number and placeholder as "\1": one hash lookup per
			// text. A template's own numbers ("Top 10 %s") are slots that must read the same.
			$number    = '/' . self::NUMBER . '/u';
			$templates = array();
			foreach ( self::$same as $entry ) {
				$raw = (string) $entry[0];
				if ( false === strpos( $raw, '%' ) || false !== strpos( $raw, '<' ) || ! preg_match( '/' . self::PLACEHOLDER . '/', $raw ) ) {
					continue;
				}
				$template = Uich_L10n_Strings::canonical( $raw );
				$pieces   = preg_split( '/(' . self::PLACEHOLDER . ')/', str_replace( '%%', "\2", $template ), -1, PREG_SPLIT_DELIM_CAPTURE );
				$shape    = '';
				$slots    = array();
				foreach ( (array) $pieces as $i => $piece ) {
					if ( 1 === $i % 2 ) {
						$shape  .= "\1";
						$slots[] = null; // A placeholder: the page's value.
						continue;
					}
					foreach ( (array) preg_split( '/(' . self::NUMBER . ')/u', str_replace( "\2", '%', (string) $piece ), -1, PREG_SPLIT_DELIM_CAPTURE ) as $j => $bit ) {
						if ( 1 === $j % 2 ) {
							$shape  .= "\1";
							$slots[] = (string) $bit; // The template's own number.
						} else {
							$shape .= (string) $bit;
						}
					}
				}
				if ( preg_match_all( '/\p{L}/u', $shape ) >= 3 ) {
					$templates[ $shape ] = array( $template, $slots );
				}
			}
			$out = array();
			if ( ! $templates ) {
				return $out;
			}
			foreach ( $texts as $text ) {
				$text = (string) $text;
				if ( false !== strpos( $text, '<' ) || ! preg_match_all( $number, $text, $m ) ) {
					continue;
				}
				$shape = preg_replace( $number, "\1", $text );
				if ( ! is_string( $shape ) || ! isset( $templates[ $shape ] ) ) {
					continue;
				}
				list( $template, $slots ) = $templates[ $shape ];
				$values                   = array();
				foreach ( $slots as $k => $own ) {
					if ( null === $own ) {
						$values[] = $m[0][ $k ];
					} elseif ( $own !== $m[0][ $k ] ) {
						continue 2;
					}
				}
				if ( $values ) {
					$out[ $text ] = array( $template, $values );
				}
			}
			return $out;
		}

		/**
		 * A translated template filled with the numbers the page printed, or null when its
		 * placeholders are not the template's (a translation that lost or added one).
		 *
		 * @param string   $value    Translated template.
		 * @param string   $template Source template.
		 * @param string[] $values   Values in the source placeholders' order.
		 * @return string|null
		 */
		public static function fill( $value, $template, array $values ) {
			$specs = function ( $text ) {
				preg_match_all( '/' . self::PLACEHOLDER . '/', str_replace( '%%', '', (string) $text ), $m );
				return $m[0];
			};
			$want  = $specs( $template );
			$have  = $specs( $value );
			$a     = $want;
			$b     = $have;
			sort( $a );
			sort( $b );
			if ( count( $want ) !== count( $values ) || $a !== $b ) {
				return null;
			}
			$next = 0;
			$out  = preg_replace_callback(
				'/%%|' . self::PLACEHOLDER . '/',
				function ( $m ) use ( $values, &$next ) {
					if ( '%%' === $m[0] ) {
						return '%';
					}
					$at = preg_match( '/^%(\d+)\$/', $m[0], $pos ) ? (int) $pos[1] - 1 : $next++;
					return isset( $values[ $at ] ) ? (string) $values[ $at ] : $m[0];
				},
				$value
			);
			return is_string( $out ) ? $out : null;
		}

		/**
		 * Remove from a scan the texts WordPress produced for this locale: outputs matching a
		 * placeholder template, and outputs equal to their original that do have a translation
		 * in the loaded files ("Total" in French).
		 *
		 * @param array    $found    scan() result.
		 * @param string[] $patterns Template patterns.
		 * @return array
		 */
		private static function drop_translated( array $found, array $patterns ) {
			if ( ! $found['texts'] ) {
				return $found;
			}
			$drop = array();
			if ( $patterns ) {
				foreach ( array_keys( $found['texts'] ) as $text ) {
					foreach ( $patterns as $pattern ) {
						if ( preg_match( $pattern, (string) $text ) ) {
							$drop[ $text ] = true;
							break;
						}
					}
				}
			}
			if ( self::$same && class_exists( 'WP_Translation_Controller' ) ) {
				$controller = WP_Translation_Controller::get_instance();
				$locale     = determine_locale();
				foreach ( self::$same as $entry ) {
					list( $raw, $ctx, $domain ) = $entry;
					$text                       = Uich_L10n_Strings::canonical( wp_strip_all_tags( (string) $raw ) );
					if ( '' === $text || ! isset( $found['texts'][ $text ] ) || isset( $drop[ $text ] ) ) {
						continue;
					}
					if ( false !== $controller->translate( (string) $raw, (string) $ctx, (string) $domain, $locale ) ) {
						$drop[ $text ] = true; // Translated as itself: already in the page's language.
					}
				}
			}
			if ( ! $drop ) {
				return $found;
			}
			$found['texts'] = array_diff_key( $found['texts'], $drop );
			$spots          = array();
			foreach ( $found['spots'] as $spot ) {
				if ( ! isset( $drop[ $spot['text'] ] ) ) {
					$spots[] = $spot;
				}
			}
			$found['spots'] = $spots;
			return $found;
		}

		/**
		 * Remove the content markers.
		 *
		 * @param string $html HTML.
		 * @return string
		 */
		public static function unmark( $html ) {
			return false === strpos( (string) $html, 'uich-l10n:skip' ) ? (string) $html : str_replace( array( self::OPEN, self::CLOSE ), '', (string) $html );
		}

		/**
		 * Whether the net runs in this request (test seam and live editor).
		 *
		 * @return bool
		 */
		public static function running() {
			return self::$running;
		}

		/**
		 * Test seam: forget the request.
		 *
		 * @param array $opts { record?, collect?, known?, names? (object names printed), listen? (gettext collectors on), posts? (IDs printed) }.
		 * @return void
		 */
		public static function reset( array $opts = array() ) {
			self::$running    = false;
			self::$record     = ! empty( $opts['record'] );
			self::$collect    = ! empty( $opts['collect'] );
			self::$known      = array();
			self::$names      = array();
			self::$posts      = array();
			self::$owned      = array();
			self::$owned_text = array();
			self::$loaded     = array();
			foreach ( isset( $opts['posts'] ) ? (array) $opts['posts'] : array() as $id ) {
				self::see( (int) $id );
			}
			self::$said      = array();
			self::$same      = array();
			self::$page_lang = '';
			self::$script    = '';
			self::listen( ! empty( $opts['listen'] ) );
			foreach ( isset( $opts['known'] ) ? (array) $opts['known'] : array() as $text ) {
				self::know( $text );
			}
			foreach ( isset( $opts['names'] ) ? (array) $opts['names'] : array() as $text ) {
				self::know( $text, true );
			}
			self::$held = '';
			self::$last = array();
		}

		/**
		 * Remember a text the page shows that is not a string.
		 *
		 * @param mixed $text Text (may hold tags or entities).
		 * @param bool  $name An object's name (title, term, menu label): see unfilled().
		 * @return void
		 */
		private static function know( $text, $name = false ) {
			if ( ! is_string( $text ) || '' === $text ) {
				return;
			}
			$plain = Uich_L10n_Strings::canonical( wp_strip_all_tags( $text ) );
			if ( '' !== $plain ) {
				self::$known[ $plain ] = true;
				if ( $name ) {
					self::$names[ $plain ] = true;
				}
			}
		}

		/**
		 * Texts to record, without the filled-in templates: a text that holds the name of an
		 * object the page printed ("Add to cart: “Tasse du studio”", "Price of Studio mug") changes with
		 * every product and every rename, so recording it would add one string per object and per
		 * title change. The object's name is translated by the pipeline; the template around it is
		 * WordPress's or a plugin's. Names shorter than NAME_MIN characters or with fewer than three
		 * letters are not looked for (a menu label "Shop" must not hide "Shop by category"), and the
		 * name must stand as whole words.
		 *
		 * @param string[] $texts Texts without a row, in page order.
		 * @param int      $max   Keep at most this many.
		 * @return string[]
		 */
		public static function unfilled( array $texts, $max ) {
			$needles = array();
			foreach ( array_keys( self::$names ) as $name ) {
				$name = (string) $name;
				if ( mb_strlen( $name, 'UTF-8' ) >= self::NAME_MIN && preg_match_all( '/\p{L}/u', $name ) >= 3 ) {
					$needles[] = $name;
				}
			}
			// Filled-in gettext templates whose value is text ("Add to cart: “%s”"): the
			// template is recorded once instead of the text per product.
			$filled = self::text_templates();
			$out    = array();
			foreach ( $texts as $text ) {
				if ( count( $out ) >= $max ) {
					break;
				}
				$text = (string) $text;
				foreach ( $filled as $regex => $template ) {
					if ( preg_match( $regex, $text ) ) {
						$out[ $template ] = $template; // Keyed: one per template toward $max.
						continue 2;
					}
				}
				foreach ( $needles as $needle ) {
					if ( strlen( $needle ) < strlen( $text ) && false !== strpos( $text, $needle ) && preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $needle, '/' ) . '(?![\p{L}\p{N}])/u', $text ) ) {
						continue 2;
					}
				}
				$out[ $text ] = $text;
			}
			return array_values( $out );
		}

		/**
		 * Untranslated gettext templates this page printed with one text placeholder (`%s`) and
		 * no markup: anchored regex => template (canonical). Templates with fewer than five
		 * letters of their own are left out (they would match too much).
		 *
		 * @return array<string,string>
		 */
		private static function text_templates() {
			$out = array();
			foreach ( self::$same as $entry ) {
				$raw = (string) $entry[0];
				if ( false === strpos( $raw, '%' ) || false !== strpos( $raw, '<' ) ) {
					continue;
				}
				$template = Uich_L10n_Strings::canonical( $raw );
				$pieces   = preg_split( '/(' . self::PLACEHOLDER . ')/', str_replace( '%%', "\2", $template ), -1, PREG_SPLIT_DELIM_CAPTURE );
				if ( 3 !== count( (array) $pieces ) || ! preg_match( '/^%(?:1\$)?s$/', (string) $pieces[1] ) ) {
					continue;
				}
				$fixed = str_replace( "\2", '%', $pieces[0] . $pieces[2] );
				if ( preg_match_all( '/\p{L}/u', $fixed ) < 5 ) {
					continue;
				}
				$regex         = '/^' . preg_quote( str_replace( "\2", '%', (string) $pieces[0] ), '/' ) . '(.+)' . preg_quote( str_replace( "\2", '%', (string) $pieces[2] ), '/' ) . '$/us';
				$out[ $regex ] = $template;
			}
			return $out;
		}

		/**
		 * Whether an element's attributes keep its subtree out of the pass.
		 *
		 * @param Uich_L10n_Safety_Scanner $p     Processor on the tag.
		 * @param string[]                 $names Its attribute names (lower case).
		 * @return bool
		 */
		private static function excluded_tag( $p, array $names ) {
			if ( in_array( 'data-uich-l10n', $names, true ) || in_array( 'data-uich-t', $names, true ) ) {
				return true; // A Composer section the pipeline translates (data-uich-t: markup keyed before texts were named by their words).
			}
			if ( in_array( 'translate', $names, true ) ) {
				$value = $p->get_attribute( 'translate' );
				if ( is_string( $value ) && 'no' === strtolower( trim( $value ) ) ) {
					return true;
				}
			}
			if ( in_array( 'class', $names, true ) ) {
				$class = $p->get_attribute( 'class' );
				if ( is_string( $class ) && false !== stripos( $class, 'notranslate' ) && $p->has_class( 'notranslate' ) ) {
					return true;
				}
				// Language switchers (block, shortcode, menu item): names in their own languages.
				if ( is_string( $class ) && false !== stripos( $class, 'uich-lang-switcher' ) && ( $p->has_class( 'uich-lang-switcher' ) || $p->has_class( 'uich-lang-switcher-item' ) ) ) {
					return true;
				}
			}
			if ( in_array( 'hreflang', $names, true ) ) {
				return true; // A link to a page in another language, labelled in that language.
			}
			// A link a switcher of this request printed in its own markup (Twig `languages()`): same.
			if ( in_array( 'href', $names, true ) && 'A' === $p->get_tag() && class_exists( 'Uich_L10n_Overlay_Links' ) && class_exists( 'Uich_L10n_Front_Provider' ) ) {
				$href = $p->get_attribute( 'href' );
				if ( is_string( $href ) && array() !== Uich_L10n_Front_Provider::issued( Uich_L10n_Overlay_Links::url_key( $href ) ) ) {
					return true;
				}
			}
			if ( in_array( 'lang', $names, true ) && '' !== self::$page_lang ) {
				$tag = $p->get_attribute( 'lang' );
				if ( is_string( $tag ) && '' !== trim( $tag ) && self::primary( $tag ) !== self::$page_lang ) {
					return true; // Marked as another language.
				}
			}
			if ( in_array( 'id', $names, true ) ) {
				$id = $p->get_attribute( 'id' );
				if ( is_string( $id ) && in_array( strtolower( $id ), self::skip_ids(), true ) ) {
					return true; // The toolbar, and what visitors wrote (comments, reviews).
				}
			}
			if ( in_array( 'class', $names, true ) ) {
				$class = $p->get_attribute( 'class' );
				if ( is_string( $class ) ) {
					foreach ( self::skip_classes() as $skip ) {
						if ( false !== stripos( $class, $skip ) && $p->has_class( $skip ) ) {
							return true;
						}
					}
				}
			}
			return false;
		}

		/**
		 * Element IDs whose subtree the pass leaves alone: the toolbar, and visitors' own text
		 * (comments, reviews): it is recorded nowhere and never sent to the AI.
		 *
		 * @return string[]
		 */
		private static function skip_ids() {
			static $ids = null;
			if ( null === $ids ) {
				/**
				 * Filters the element IDs the safety net never reads (lower case).
				 *
				 * @param string[] $ids IDs.
				 */
				$ids = array_map( 'strtolower', (array) apply_filters( 'uichemy/l10n/safety_skip_ids', array( 'wpadminbar', 'comments', 'respond', 'reviews', 'bbpress-forums', 'buddypress' ) ) );
			}
			return $ids;
		}

		/**
		 * Classes whose subtree the pass leaves alone: visitors' own text.
		 *
		 * @return string[]
		 */
		private static function skip_classes() {
			static $classes = null;
			if ( null === $classes ) {
				/**
				 * Filters the classes whose elements the safety net never reads.
				 *
				 * @param string[] $classes Classes.
				 */
				$classes = array_values( array_filter( array_map( 'strval', (array) apply_filters( 'uichemy/l10n/safety_skip_classes', array( 'comment-list', 'commentlist', 'comment-content', 'comment-body', 'wp-block-comments', 'woocommerce-Reviews', 'bbp-reply-content', 'bbp-topic-content', 'activity-content' ) ) ) ) );
			}
			return $classes;
		}

		/**
		 * Apply byte-range replacements (sorted, non-overlapping; attribute edits on the same tag merged).
		 *
		 * @param string  $html  Input.
		 * @param array[] $edits { start, length, replacement, attr? }.
		 * @return string
		 */
		private static function splice( $html, array $edits ) {
			if ( ! $edits ) {
				return $html;
			}
			usort(
				$edits,
				function ( $a, $b ) {
					return $a[0] - $b[0];
				}
			);
			$out = '';
			$pos = 0;
			$n   = count( $edits );
			for ( $i = 0; $i < $n; $i++ ) {
				list( $start, $length, $replacement ) = $edits[ $i ];
				// Several attributes of one tag: apply them to that tag together.
				while ( isset( $edits[ $i + 1 ] ) && $edits[ $i + 1 ][0] === $start && isset( $edits[ $i + 1 ][3] ) ) {
					++$i;
					$tag = new WP_HTML_Tag_Processor( $replacement );
					if ( $tag->next_tag() ) {
						$next = new WP_HTML_Tag_Processor( $edits[ $i ][2] );
						if ( $next->next_tag() ) {
							$tag->set_attribute( $edits[ $i ][3], (string) $next->get_attribute( $edits[ $i ][3] ) );
						}
						$replacement = $tag->get_updated_html();
					}
				}
				if ( $start < $pos ) {
					continue; // Overlap: never happens with one walk; be safe.
				}
				$out .= substr( $html, $pos, $start - $pos ) . $replacement;
				$pos  = $start + $length;
			}
			return $out . substr( $html, $pos );
		}

		/**
		 * Live editor: the strings applied on this page, as an extra object for the script.
		 *
		 * @param string $html    Page.
		 * @param array  $applied key => { text, row }.
		 * @return string
		 */
		private static function edit_data( $html, array $applied ) {
			$units = array();
			foreach ( $applied as $key => $pair ) {
				list( $text, $row )     = $pair;
				$units[ (string) $key ] = array(
					'v'  => (string) $row['value'],
					's'  => (string) $text,
					'st' => (string) $row['state'],
					'c'  => false === strpos( (string) $row['value'], '<' ) ? Uich_L10n_Strings::canonical( (string) $row['value'] ) : Uich_L10n_Strings::canonical( wp_strip_all_tags( str_replace( '<br/>', ' ', (string) $row['value'] ) ) ),
					'l'  => __( 'Theme or plugin text', 'uichemy' ),
					'h'  => Uich_L10n_Hash::of( (string) $text ),
					'a'  => in_array( (string) $row['state'], array( 'pending', 'machine' ), true ),
				);
			}
			$objects = array(
				'string:0' => array(
					'title' => __( 'Theme and plugin text', 'uichemy' ),
					'units' => $units,
				),
			);
			if ( class_exists( 'Uich_L10n_Live_Edit' ) ) {
				$objects = Uich_L10n_Live_Edit::with_uses( $objects, Uich_L10n_Context::current() );
			}
			$json = wp_json_encode(
				$objects,
				JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
			);
			if ( ! is_string( $json ) ) {
				return $html;
			}
			$script = '<script type="application/json" id="uich-l10n-edit-strings">' . $json . '</script>';
			$at     = strripos( $html, '</body>' );
			return false === $at ? $html . $script : substr( $html, 0, $at ) . $script . substr( $html, $at );
		}

		/**
		 * Whether the response is HTML (its Content-Type header, text/html when none was sent).
		 *
		 * @return bool
		 */
		private static function is_html() {
			$code = http_response_code();
			if ( is_int( $code ) && $code >= 300 && $code < 400 ) {
				return false;
			}
			foreach ( headers_list() as $header ) {
				if ( 0 === stripos( $header, 'content-type:' ) ) {
					return false !== stripos( $header, 'text/html' );
				}
			}
			return true;
		}

		/**
		 * Search term of the discovered search results page (no post holds it: the page shows
		 * the theme's "nothing found" texts, search form included).
		 */
		const DISCOVER_SEARCH = 'uichemy-l10n-discover';

		/**
		 * Addresses in a language that no post has, whose texts a discovery pass also records:
		 * the search results page and a not-found page (theme and plugin texts shown only
		 * there, such as the search button, its placeholder and the 404 message). Pretty
		 * permalinks only: a plain search address carries a query argument, never recorded.
		 *
		 * @param string $lang Language code.
		 * @return string[]
		 */
		public static function view_urls( $lang ) {
			global $wp_rewrite;
			if ( ! $wp_rewrite instanceof WP_Rewrite || ! $wp_rewrite->using_permalinks() || Uich_L10n_Languages::is_default( (string) $lang ) ) {
				return array();
			}
			$home   = Uich_L10n_Links_Filter::raw_home() . '/';
			$search = $home . user_trailingslashit( $wp_rewrite->search_base . '/' . self::DISCOVER_SEARCH );
			return array(
				Uich_L10n_Links_Filter::url_for( $search, (string) $lang ),
				Uich_L10n_Links_Filter::url_for( $home . user_trailingslashit( self::DISCOVER_SEARCH . '-404' ), (string) $lang ),
			);
		}

		/**
		 * Header of a discovery request (see discover()).
		 */
		const DISCOVER_HEADER = 'X-Uich-L10n-Discover';

		/**
		 * The signature of a discovery request for a path at a time.
		 *
		 * @param string $path Site path (no query).
		 * @param int    $time Unix time.
		 * @return string
		 */
		public static function discovery_token( $path, $time ) {
			return hash_hmac( 'sha256', (int) $time . '|' . (string) $path, wp_salt( 'nonce' ) );
		}

		/**
		 * Whether this request is the module's own signed discovery loopback (public view of discovery_request()).
		 *
		 * @return bool
		 */
		public static function is_discovery() {
			return self::discovery_request();
		}

		/**
		 * Whether WordPress translated this text for the request's locale (a gettext output that
		 * differs from its original, seen while the collectors listen): it is in the page's
		 * language already, e.g. WooCommerce's shop description on /es/. Only while the net is on.
		 *
		 * @param mixed $text Text as printed.
		 * @return bool
		 */
		public static function said_here( $text ) {
			return is_string( $text ) && '' !== $text && isset( self::$said[ $text ] );
		}

		/**
		 * Whether this request is a discovery request: the header carries
		 * "time:signature" for this path, signed less than 5 minutes ago.
		 *
		 * @return bool
		 */
		private static function discovery_request() {
			$raw = isset( $_SERVER['HTTP_X_UICH_L10N_DISCOVER'] ) ? (string) wp_unslash( $_SERVER['HTTP_X_UICH_L10N_DISCOVER'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared with hash_equals() only.
			if ( ! preg_match( '/^(\d{9,11}):([0-9a-f]{64})$/', $raw, $m ) || abs( time() - (int) $m[1] ) > 300 ) {
				return false;
			}
			$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared with hash_equals() only.
			return hash_equals( self::discovery_token( self::signed_path( wp_parse_url( $uri, PHP_URL_PATH ) ), (int) $m[1] ), $m[2] );
		}

		/**
		 * The path a discovery signature covers: the address path decoded, not sanitized, so two
		 * pages never share one signature (sanitize_text_field() drops every %XX: all Arabic slugs
		 * of a language would be one path). Sender and receiver decode alike, whether the
		 * address carries the characters or their %XX form.
		 *
		 * @param mixed $path Path from wp_parse_url().
		 * @return string
		 */
		private static function signed_path( $path ) {
			return substr( rawurldecode( is_string( $path ) && '' !== $path ? $path : '/' ), 0, 2048 );
		}

		/**
		 * Discover the untranslated strings of one page: request it as an anonymous
		 * visitor with a signed discovery header, so the safety net records what it
		 * finds (from a queue job, WP-CLI or an admin action, never a visitor's view).
		 *
		 * @param string $url Page address (this site, any language).
		 * @return int HTTP status, 0 on failure.
		 */
		public static function discover( $url ) {
			$path = self::signed_path( wp_parse_url( (string) $url, PHP_URL_PATH ) );
			$time = time();
			// A query argument of its own, so a full-page cache (advanced-cache.php, a CDN) never answers
			// in PHP's place; the signature covers the path only, routing ignores the argument.
			$res = wp_safe_remote_get(
				add_query_arg( 'uich_l10n_discover', (string) $time, (string) $url ),
				array(
					'timeout'     => 30,
					'redirection' => 0,
					'headers'     => array( self::DISCOVER_HEADER => $time . ':' . self::discovery_token( $path, $time ) ),
				)
			);
			return is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		}

		/**
		 * Whether the response asks not to be cached (a personal page: record nothing).
		 *
		 * @return bool
		 */
		private static function personal() {
			if ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) {
				return true;
			}
			foreach ( headers_list() as $header ) {
				if ( 0 === stripos( $header, 'cache-control:' ) && preg_match( '/no-store|private|no-cache/i', $header ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * The site path of this request (no query), for the strings' context.
		 *
		 * @return string
		 */
		private static function path() {
			$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Stored as a path, cut to 191 characters by the repository.
			$path = wp_parse_url( $uri, PHP_URL_PATH );
			return sanitize_text_field( is_string( $path ) ? $path : '/' );
		}
	}
}
