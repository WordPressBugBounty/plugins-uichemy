<?php
/**
 * UiChemy Multilingual: the translation pipeline.
 *
 * Flow:
 *     source saved -> Sync (extract, hash, mark stale, queue rows, enqueue job)
 *     job          -> Queue::run (engine in batches, sanitise, put_machine)
 *                  -> Writer_Overlay for pages (slug unit, purge hooks)
 *
 * One page for every language: nothing is written to any post but
 * the source's own translation keys (prepare_keys()). Jobs and that write run
 * as no user (as_system, scoped).
 *
 * Booted by Uich_L10n_Core when the module runs (init()). The WP-CLI command
 * also loads with the module off (Uich_L10n_Cli::init_off()).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Pipeline' ) ) {

	/**
	 * Registry of extractors, writers and the engine.
	 */
	class Uich_L10n_Pipeline {

		/**
		 * Engine instance for this request.
		 *
		 * @var Uich_L10n_Engine|null
		 */
		private static $engine = null;

		/**
		 * Booted?
		 *
		 * @var bool
		 */
		private static $booted = false;

		/**
		 * Boot the lane (module running). Safe to call twice.
		 *
		 * @return void
		 */
		public static function init() {
			if ( self::$booted ) {
				return;
			}
			self::$booted = true;
			self::load();
			// Attachments: prepended like every lane's own extractor.
			add_filter( 'uichemy/l10n/extractors', array( 'Uich_L10n_Extract_Media', 'prepend' ), 5 );
			Uich_L10n_Sync::init();
			// Block keys (metadata.uichT) are no longer written: texts are named by their words.
			Uich_L10n_Queue::init();
			Uich_L10n_Cli::init();
			add_filter( 'uichemy/l10n/run_busy', array( 'Uich_L10n_Relay', 'run_busy' ), 10, 2 );
		}

		/**
		 * Require every pipeline class.
		 *
		 * @return void
		 */
		public static function load() {
			$dir = __DIR__ . '/';
			foreach ( array(
				'class-uich-l10n-section-units.php',
				'class-uich-l10n-js.php',
				'class-uich-l10n-native-html.php',
				'class-uich-l10n-block-units.php',
				'class-uich-l10n-elementor-data.php',
				'class-uich-l10n-block-attr-units.php',
				'class-uich-l10n-meta-fields.php',
				'class-uich-l10n-field-units.php',
				'class-uich-l10n-glossary.php',
				'class-uich-l10n-page-context.php',
				'class-uich-l10n-document.php',
				'extractors/class-uich-l10n-extract-post.php',
				'extractors/class-uich-l10n-extract-term.php',
				'extractors/class-uich-l10n-extract-option.php',
				'extractors/class-uich-l10n-extract-media.php',
				'writers/class-uich-l10n-writer-overlay.php',
				'engines/class-uich-l10n-engine-core.php',
				'engines/class-uich-l10n-engine-pseudo.php',
				'engines/class-uich-l10n-cli-need.php',
				'engines/class-uich-l10n-engine-cli.php',
				'class-uich-l10n-sync.php',
				'class-uich-l10n-queue.php',
				'class-uich-l10n-relay.php',
				'class-uich-l10n-cli.php',
			) as $file ) {
				require_once $dir . $file;
			}
		}

		/**
		 * The extractor that handles an object.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @return Uich_L10n_Extractor|null
		 */
		public static function extractor_for( $type, $id ) {
			$list = array( new Uich_L10n_Extract_Post(), new Uich_L10n_Extract_Term(), new Uich_L10n_Extract_Option() );
			/**
			 * Filters the extractors. Lanes add theirs (the Woo lane prepends its
			 * product extractor). The first one whose supports() is true wins.
			 *
			 * @param Uich_L10n_Extractor[] $list Extractors.
			 */
			$list = (array) apply_filters( 'uichemy/l10n/extractors', $list );
			foreach ( $list as $extractor ) {
				if ( $extractor instanceof Uich_L10n_Extractor && $extractor->supports( (string) $type, (int) $id ) ) {
					return $extractor;
				}
			}
			return null;
		}

		/**
		 * The writer for a source post.
		 *
		 * @param int $source_id Source post ID.
		 * @return Uich_L10n_Writer|null
		 */
		public static function writer_for( $source_id ) {
			$list = array( new Uich_L10n_Writer_Overlay() );
			/**
			 * Filters the page writers. The first one whose
			 * supports() is true wins.
			 *
			 * @param Uich_L10n_Writer[] $list Writers.
			 */
			$list = (array) apply_filters( 'uichemy/l10n/writers', $list );
			foreach ( $list as $writer ) {
				if ( $writer instanceof Uich_L10n_Writer && $writer->supports( (int) $source_id ) ) {
					return $writer;
				}
			}
			return null;
		}

		/**
		 * The engine picked in settings (`pseudo` needs UICHEMY_L10N_PSEUDO; `cli`
		 * answers only inside a relay step, Uich_L10n_Relay).
		 *
		 * @return Uich_L10n_Engine
		 */
		public static function engine() {
			if ( null === self::$engine ) {
				$picked = Uich_L10n_Languages::get( 'engine' );
				$engine = 'pseudo' === $picked ? new Uich_L10n_Engine_Pseudo() : ( 'cli' === $picked ? new Uich_L10n_Engine_Cli() : new Uich_L10n_Engine_Core() );
				/**
				 * Filters the translation engine.
				 *
				 * @param Uich_L10n_Engine $engine Engine.
				 */
				$filtered     = apply_filters( 'uichemy/l10n/engine', $engine );
				self::$engine = $filtered instanceof Uich_L10n_Engine ? $filtered : $engine;
			}
			return self::$engine;
		}

		/**
		 * Forget the engine (settings changed, tests).
		 *
		 * @return void
		 */
		public static function reset() {
			self::$engine = null;
		}

		/**
		 * The Composer text keys (`t:`) the last extract() read, in page order.
		 *
		 * @return string[]
		 */
		public static function text_order() {
			return self::$text_order;
		}

		/**
		 * The units of an object.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @return array<string,string>|WP_Error
		 */
		public static function extract( $type, $id ) {
			$extractor = self::extractor_for( $type, $id );
			if ( ! $extractor ) {
				return new WP_Error( 'uich_l10n_no_extractor', __( 'This object is not translated.', 'uichemy' ) );
			}
			if ( class_exists( 'Uich_L10n_Section_Units' ) ) {
				Uich_L10n_Section_Units::take_code_seen();
				Uich_L10n_Section_Units::take_order();
			}
			$units = $extractor->extract( (string) $type, (int) $id );
			$coded = class_exists( 'Uich_L10n_Section_Units' ) ? Uich_L10n_Section_Units::take_code_seen() : array();
			// The Composer texts in page order, for Uich_L10n_Units::carry_texts() (Uich_L10n_Sync::prune()).
			if ( class_exists( 'Uich_L10n_Section_Units' ) ) {
				Uich_L10n_Section_Units::take_order();
			}
			if ( ! is_array( $units ) ) {
				self::$code_only = array();
				return is_wp_error( $units ) ? $units : array();
			}
			// Code is never translated: a text that is only <code>, <kbd> or <samp>
			// (a command, a function name) is not a unit (every language shows the source's).
			// Nor is a text that is only markup shown as text, such as `&lt;div&gt;`.
			self::$code_only = $coded;
			// Every text named by its words (Composer, Elementor, blocks), in the order read: the
			// order Uich_L10n_Units::carry_texts() lines a changed page up with.
			self::$text_order = array_values(
				array_filter(
					array_map( 'strval', array_keys( $units ) ),
					function ( $k ) {
						return 0 === strpos( $k, 't:' );
					}
				)
			);
			foreach ( $units as $key => $value ) {
				if ( self::code_only( (string) $value ) || self::markup_only( (string) $value ) ) {
					self::$code_only[] = (string) $key;
					unset( $units[ $key ] );
				}
			}
			return $units;
		}

		/**
		 * Keys the last extract() left out because their text is only code or markup.
		 *
		 * @var string[]
		 */
		/**
		 * The Composer text keys of the last extract(), in page order.
		 *
		 * @var string[]
		 */
		private static $text_order = array();

		private static $code_only = array();

		/**
		 * The keys the last extract() left out because their text is only code or markup
		 * (the queue drops translations stored for them before this rule).
		 *
		 * @return string[]
		 */
		public static function code_only_keys() {
			return self::$code_only;
		}

		/**
		 * Inline elements whose text is code, kept byte for byte.
		 */
		const CODE_TAGS = 'code|kbd|samp';

		/**
		 * Whether a unit value is code only: it has a code element and, without
		 * the code elements, no letter is left.
		 *
		 * @param string $value Unit value.
		 * @return bool
		 */
		public static function code_only( $value ) {
			if ( ! preg_match( '#<(' . self::CODE_TAGS . ')\b#i', (string) $value ) ) {
				return false;
			}
			$rest = preg_replace( '#<(' . self::CODE_TAGS . ')\b[^>]*>.*?</\1\s*>#is', ' ', (string) $value );
			$rest = html_entity_decode( wp_strip_all_tags( (string) $rest ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			return ! preg_match( '/\p{L}/u', $rest );
		}

		/**
		 * HTML and SVG element names a shown tag must use, so `&lt;Your Name&gt;`
		 * or `&lt;Enter&gt;` stay text to translate.
		 */
		const HTML_TAGS = 'a|abbr|address|area|article|aside|audio|b|base|bdi|bdo|blockquote|body|br|button|canvas|caption|cite|code|col|colgroup|data|datalist|dd|del|details|dfn|dialog|div|dl|dt|em|embed|fieldset|figcaption|figure|footer|form|h1|h2|h3|h4|h5|h6|head|header|hgroup|hr|html|i|iframe|img|input|ins|kbd|label|legend|li|link|main|map|mark|menu|meta|meter|nav|noscript|object|ol|optgroup|option|output|p|param|picture|pre|progress|q|rp|rt|ruby|s|samp|script|search|section|select|slot|small|source|span|strong|style|sub|summary|sup|table|tbody|td|template|textarea|tfoot|th|thead|time|title|tr|track|u|ul|var|video|wbr|svg|g|path|circle|rect|line|polyline|polygon|ellipse|use|defs|symbol|math';

		/**
		 * Whether a unit value is only markup shown as text, such as
		 * `&lt;div&gt;` (an HTML sample): it shows an HTML tag and, without its
		 * tags, the tags and comments it shows and Twig, no letter or digit is
		 * left. The AI can only break such a text.
		 *
		 * @param string $value Unit value.
		 * @return bool
		 */
		public static function markup_only( $value ) {
			// Decoded twice, for a sample written as `&amp;lt;div&amp;gt;`.
			$text = html_entity_decode( html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			// Samples are short; a long text is left to the AI.
			if ( strlen( $text ) > 2000 || false === strpos( $text, '<' ) ) {
				return false;
			}
			$shown = 0;
			$rest  = preg_replace_callback(
				// A name alone or with an `=` attribute: `&lt;select an option&gt;` is text.
				'~<!--.*?-->|<!doctype\b[^<>]*>|</?([a-z][a-z0-9]*(?:-[a-z0-9]+)*)(?:\s*/?|\s[^<>]*=[^<>]*)>~is',
				static function ( $m ) use ( &$shown ) {
					if ( isset( $m[1] ) && '' !== $m[1] && ! self::html_tag( $m[1] ) ) {
						return $m[0];
					}
					++$shown;
					return ' ';
				},
				$text
			);
			if ( null === $rest || ! $shown ) {
				return false;
			}
			$rest = preg_replace( '~\{\{.*?\}\}|\{%.*?%\}|\{#.*?#\}~s', ' ', $rest );
			return null !== $rest && 0 === preg_match( '/[\p{L}\p{N}]/u', $rest );
		}

		/**
		 * Whether a name shown in angle brackets is an HTML element: one of
		 * HTML_TAGS in lower or upper case, or a lower-case custom element.
		 *
		 * @param string $name Tag name.
		 * @return bool
		 */
		private static function html_tag( $name ) {
			$lower = strtolower( $name );
			if ( false !== strpos( $name, '-' ) ) {
				return $lower === $name;
			}
			if ( $lower !== $name && strtoupper( $name ) !== $name ) {
				return false;
			}
			return in_array( $lower, explode( '|', self::HTML_TAGS ), true );
		}

		/**
		 * Put the source's code back: the contents of each <code>, <kbd> and
		 * <samp> element of the value become the source's, in order. When the
		 * value does not carry the same code elements the value is refused ('').
		 *
		 * @param string $value  Value.
		 * @param string $source Source value.
		 * @return string
		 */
		public static function restore_code( $value, $source ) {
			$pattern = '#<(' . self::CODE_TAGS . ')\b([^>]*)>(.*?)</\1\s*>#is';
			if ( ! preg_match_all( $pattern, (string) $source, $src, PREG_SET_ORDER ) ) {
				return (string) $value;
			}
			preg_match_all( $pattern, (string) $value, $got, PREG_SET_ORDER );
			if ( count( $got ) !== count( $src ) ) {
				return '';
			}
			foreach ( $src as $i => $m ) {
				if ( strtolower( $m[1] ) !== strtolower( $got[ $i ][1] ) ) {
					return '';
				}
			}
			$i = 0;
			return (string) preg_replace_callback(
				$pattern,
				function () use ( $src, &$i ) {
					$m = $src[ $i ];
					++$i;
					return $m[0];
				},
				(string) $value
			);
		}

		/**
		 * Map of key => hash of every unit.
		 *
		 * @param array<string,string> $units Units.
		 * @return array<string,string>
		 */
		public static function hashes( array $units ) {
			$out = array();
			foreach ( $units as $key => $value ) {
				$out[ $key ] = Uich_L10n_Hash::of( $value );
			}
			return $out;
		}

		/**
		 * The one way a proposed value (engine output, a person's edit) becomes storable: sanitised against its source, then
		 * brought to the canonical form the extractors produce.
		 *
		 * @param string $key    Unit key.
		 * @param string $value  Proposed value.
		 * @param string $source Canonical source value.
		 * @return string '' when nothing usable is left.
		 */
		public static function clean_value( $key, $value, $source ) {
			if ( ! self::sane_size( (string) $value, (string) $source ) ) {
				return ''; // Never a translation of this text (and every check below stays cheap).
			}
			$value = Uich_L10n_Text::sanitize( (string) $value, (string) $source );
			if ( '' === trim( html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) {
				return '';
			}
			// Twig and shortcode tags are code: every unit (sections, blocks,
			// fields, SEO, options) must carry exactly its source's, else it is
			// refused and the source text stays.
			if ( ! self::spans_match( $value, $source ) ) {
				return '';
			}
			// Code inside a text (<code>npm install</code>) stays the source's.
			$value = self::restore_code( $value, $source );
			if ( '' === $value ) {
				return '';
			}
			$parsed = Uich_L10n_Unit_Key::parse( (string) $key );
			if ( $parsed && in_array( $parsed['kind'], array( 'el', 'ba' ), true ) && ! self::same_separators( $value, $source ) ) {
				return ''; // Widget settings use "|" between list items (Nexter's feature lists).
			}
			// A custom field's HTML is read in units (f:meta:{key}.{n}), like block HTML.
			$html_meta = $parsed && 'meta' === $parsed['kind'] && '' !== $parsed['path'] && ctype_digit( (string) $parsed['path'] ) && '_uichemy_seo' !== $parsed['name'];
			if ( $parsed && ( $html_meta || in_array( $parsed['kind'], array( 't', 'blk', 'el', 'ba' ), true ) || ( 'fld' === $parsed['kind'] && ( $parsed['n'] >= 0 || '' !== $parsed['attr'] ) ) ) ) {
				// A unit inside rich text (Composer, blocks, a wysiwyg field value).
				$value = Uich_L10n_Section_Units::canonical( $value, '' !== $parsed['attr'] );
			} elseif ( $parsed && 'field' === $parsed['kind'] && 'slug' === $parsed['name'] ) {
				$value = sanitize_title( $value );
			} elseif ( $parsed && 'base' === $parsed['kind'] && class_exists( 'Uich_L10n_Bases' ) ) {
				$value = Uich_L10n_Bases::clean( $value ); // An address base: a slug per segment.
			}
			return '' === trim( $value ) ? '' : $value;
		}

		/**
		 * Whether a value has as many "|" list separators as its source
		 * (entities decoded: "&#124;" is a "|").
		 *
		 * @param string $value  Value.
		 * @param string $source Source value.
		 * @return bool
		 */
		public static function same_separators( $value, $source ) {
			$count = function ( $text ) {
				return substr_count( html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), '|' );
			};
			return $count( $value ) === $count( $source );
		}

		/**
		 * Whether a value keeps its source's Twig and shortcode spans, and its
		 * printf placeholders (`%d`, `%s`, `%1$s`: the same multiset; numbered
		 * ones may move). The safety net records counted strings as templates
		 * ("Showing all %d results") and fills them only when the translation
		 * carries the same placeholders.
		 *
		 * @param string $value  Value.
		 * @param string $source Source value.
		 * @return bool
		 */
		public static function spans_match( $value, $source ) {
			return Uich_L10n_Section_Units::same_protected_spans( (string) $value, (string) $source )
				&& self::placeholders( (string) $value ) === self::placeholders( (string) $source );
		}

		/**
		 * Most `{` a text (or its translation) may hold: Twig and shortcode spans are found with
		 * patterns whose time grows with the square of that count, so a text made of thousands of
		 * braces would make every translated page wait. No page's words hold that many.
		 */
		const MAX_BRACES = 500;

		/**
		 * Longest translation of a text: a few times its source, never more than 1 MB.
		 */
		const MAX_VALUE = 1048576;

		/**
		 * Whether a translation is a size a translation of this source can be: at most MAX_BRACES
		 * braces, at most MAX_VALUE bytes, and at most 8 times the source plus 2,000 bytes.
		 *
		 * @param string $value  Translation.
		 * @param string $source Source text ('' when unknown).
		 * @return bool
		 */
		public static function sane_size( $value, $source = '' ) {
			$len = strlen( (string) $value );
			if ( $len > self::MAX_VALUE || substr_count( (string) $value, '{' ) > self::MAX_BRACES ) {
				return false;
			}
			return '' === (string) $source || $len <= 8 * strlen( (string) $source ) + 2000;
		}

		/**
		 * The render gate (RULES "span gate on render"): whether a stored
		 * translation may be shown in place of its source. Every overlay reads
		 * through it (the Uich_L10n_Units memo, and the post, term, media and
		 * product batch reads). A value is shown when
		 *   - it keeps its source's Twig, shortcode and printf spans (spans_match());
		 *   - every tag it holds is a tag its source holds (when the source is
		 *     unknown, a row stored without it: no tag of Uich_L10n_Text::NEVER),
		 *     and it adds no event-handler attribute and no script URL the source
		 *     does not have.
		 * The save paths already clean values (clean_value()); this check holds
		 * for a value written any other way (database, import, a future path).
		 * Cost: a plain value whose source has no `{`, `[` or `%` returns at the
		 * first test (no regular expression). An address slug (`f:slug…`) is
		 * percent-encoded text, not prose: it only may not hold markup characters.
		 *
		 * @param string      $value  Stored translation.
		 * @param string|null $source Its source text (null or '' when unknown).
		 * @param string      $key    Unit key ('' when unknown).
		 * @return bool
		 */
		public static function render_ok( $value, $source = null, $key = '' ) {
			$value = (string) $value;
			if ( ! self::sane_size( $value, null === $source ? '' : (string) $source ) ) {
				return false; // Stored before the size check: the source text shows.
			}
			if ( 0 === strpos( (string) $key, 'f:slug' ) ) {
				return false === strpbrk( $value, '<>"\'`' ); // "%d1%81…" is a slug, not a printf placeholder (shown through sanitize_title()).
			}
			$known = null !== $source && '' !== (string) $source;
			$src   = $known ? (string) $source : '';
			// A quote followed by an attribute: text written into a setting that some widget prints
			// inside an attribute without escaping could open a new attribute there.
			// Any attribute-like run after a quote counts (`" tabindex=0 onfocus=`, `"/onmouseover=`).
			$breakout = '#(?:^|[^a-z0-9_-])(?:style|autofocus|formaction|action|href|src|srcdoc|tabindex|on[a-z]+)\s*=#i';
			if ( strpbrk( $value, '"\'`' ) && preg_match_all( $breakout, $value ) > ( $known ? preg_match_all( $breakout, $src ) : 0 ) ) {
				return false;
			}
			if ( false === strpbrk( $value, '<{[%' ) && ( ! $known || false === strpbrk( $src, '{[%' ) ) ) {
				return true;
			}
			if ( $known && ! self::spans_match( $value, $src ) ) {
				return false;
			}
			if ( false === strpos( $value, '<' ) ) {
				return true;
			}
			if ( ! preg_match_all( '#<\s*/?\s*([A-Za-z][A-Za-z0-9-]*)#', $value, $m ) ) {
				return true;
			}
			$allowed = array();
			if ( $known && preg_match_all( '#<\s*/?\s*([A-Za-z][A-Za-z0-9-]*)#', $src, $s ) ) {
				$allowed = array_fill_keys( array_map( 'strtolower', $s[1] ), true );
			}
			$never = array_fill_keys( Uich_L10n_Text::NEVER, true );
			foreach ( $m[1] as $name ) {
				$name = strtolower( $name );
				if ( $known ? ! isset( $allowed[ $name ] ) : isset( $never[ $name ] ) ) {
					return false;
				}
			}
			foreach ( array( '#[\s/"\']on[a-z]+\s*=#i', '#(?:java|vb)script\s*:|data\s*:\s*text/html#i' ) as $risky ) {
				if ( preg_match_all( $risky, $value ) > ( $known ? preg_match_all( $risky, $src ) : 0 ) ) {
					return false;
				}
			}
			return true;
		}

		/**
		 * The printf placeholders of a text, sorted (`%%` is not one; a `%`
		 * followed by a space, as in "50% off", is not one either, nor is a
		 * percent sign right after a number, as in "50%off" or "100%sure").
		 *
		 * @param string $text Text.
		 * @return string[]
		 */
		public static function placeholders( $text ) {
			$text = str_replace( '%%', '', (string) $text );
			if ( false === strpos( $text, '%' ) || ! preg_match_all( '/(?<![0-9])%(?:\d+\$)?[-+0#]?(?:\d+(?:\.\d+)?[bcdeEfFgGosuxX](?![A-Za-z\x80-\xff])|(?:\.\d+)?[bcdeEfFgGosuxX])/', $text, $m ) ) {
				return array();
			}
			$out = $m[0];
			sort( $out, SORT_STRING );
			return $out;
		}

		/**
		 * Run a callback as no user (user 0), then put the current user back.
		 *
		 * Background jobs and every inline write go through here, so nothing they
		 * trigger (save_post listeners, kses, capability checks) ever runs with
		 * the capabilities of whoever loaded the page that started them: Action
		 * Scheduler's async runner forwards the visitor's cookies, and the REST
		 * route, the admin-post action and WP-CLI run inside a user's request.
		 * The user put back is the one already authenticated for this request,
		 * never a stored or request-supplied one. kses is left as it was found.
		 *
		 * @param callable $fn Callback.
		 * @return mixed Its result.
		 */
		public static function as_system( $fn ) {
			$previous = get_current_user_id();
			$kses     = self::kses_on();
			if ( 0 !== $previous ) {
				wp_set_current_user( 0 );
			}
			try {
				return call_user_func( $fn );
			} finally {
				if ( 0 !== $previous ) {
					wp_set_current_user( $previous );
				}
				self::set_kses( $kses );
			}
		}

		/**
		 * Whether the kses content filters are hooked.
		 *
		 * @return bool
		 */
		public static function kses_on() {
			return false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		}

		/**
		 * Hook or unhook the kses content filters.
		 *
		 * @param bool $on On.
		 * @return void
		 */
		public static function set_kses( $on ) {
			if ( self::kses_on() === (bool) $on ) {
				return;
			}
			if ( $on ) {
				kses_init_filters();
			} else {
				kses_remove_filters();
			}
		}

		/**
		 * Whether a post author may store code (unfiltered_html), read before any
		 * lift is in place. Author 0 never is.
		 *
		 * @param int $author_id User ID.
		 * @return bool
		 */
		public static function author_trusted( $author_id ) {
			$author_id = (int) $author_id;
			return $author_id > 0 && user_can( $author_id, 'unfiltered_html' );
		}

		/**
		 * Whether a Composer section needs translation keys: never any more. Composer texts
		 * are named by their own words (`t:{hash}`, Uich_L10n_Section_Units); kept for callers.
		 *
		 * @param string $html raw_html.
		 * @return bool
		 */
		public static function needs_keys( $html ) {
			return false;
		}

		/**
		 * Sections of a source post that need translation keys: none any more (needs_keys()).
		 *
		 * @param int $post_id Source post ID.
		 * @return array[]
		 */
		public static function unkeyed_sections( $post_id ) {
			return array();
		}

		/**
		 * The values a page may show: a value whose Twig or shortcode spans
		 * differ from its source unit's, or whose source unit is gone, is
		 * dropped (that unit keeps the source text).
		 *
		 * @param array $values       key => value.
		 * @param array $source_units key => source value.
		 * @param array $dropped      Keys refused for their spans (by reference).
		 * @return array
		 */
		public static function usable( array $values, array $source_units, &$dropped = array() ) {
			$out     = array();
			$dropped = array();
			foreach ( $values as $key => $value ) {
				if ( ! isset( $source_units[ $key ] ) || ! is_string( $value ) ) {
					continue;
				}
				if ( self::spans_match( $value, $source_units[ $key ] ) ) {
					$out[ $key ] = $value;
				} else {
					$dropped[] = (string) $key;
				}
			}
			return $out;
		}

		/**
		 * Run a module save of a source (its translation keys): as no user,
		 * ignored by the sync hooks, without a revision. When the source's
		 * author already had `unfiltered_html`, user 0 gets it for this save
		 * only and kses is removed; otherwise kses runs and nothing is lifted.
		 * The lift answers for user 0 only, so a check against any real user
		 * (user_can() on someone else) is not affected. Current user and kses
		 * are put back afterwards.
		 *
		 * @param int      $author_id The source's author.
		 * @param callable $fn        The save.
		 * @return mixed Its result.
		 */
		public static function scoped( $author_id, $fn ) {
			return self::as_system(
				function () use ( $author_id, $fn ) {
					// Read before the lift exists (it only answers for user 0 anyway).
					$trusted = self::author_trusted( (int) $author_id );
					$lift    = static function ( $caps, $cap, $user_id = 0 ) {
						return 'unfiltered_html' === $cap && 0 === (int) $user_id ? array( 'exist' ) : $caps;
					};
					$kses    = self::kses_on();
					if ( $trusted ) {
						add_filter( 'map_meta_cap', $lift, PHP_INT_MAX, 3 );
					}
					self::set_kses( ! $trusted );
					Uich_L10n_Sync::begin_write();
					$revisions = remove_action( 'post_updated', 'wp_save_post_revision', 10 );
					try {
						return call_user_func( $fn );
					} finally {
						if ( $revisions ) {
							add_action( 'post_updated', 'wp_save_post_revision', 10, 1 );
						}
						Uich_L10n_Sync::end_write();
						if ( $trusted ) {
							remove_filter( 'map_meta_cap', $lift, PHP_INT_MAX );
						}
						self::set_kses( $kses );
					}
				}
			);
		}

		/**
		 * Translation keys of a source: nothing to do any more. Composer texts are named by
		 * their own words (`t:{hash}`) and no key is written into the markup. Kept for callers.
		 *
		 * @param int $post_id Source post ID.
		 * @return array { sections: 0, failed: 0, error: '' }
		 */
		public static function prepare_keys( $post_id ) {
			return array(
				'sections' => 0,
				'failed'   => 0,
				'error'    => '',
			);
		}

		/**
		 * How an object is translated: 'posts' (a page: pages, posts, CPTs,
		 * global widgets; an address per language), 'overlay' (products, media,
		 * terms, options) or '' (not translated). Both are one object for
		 * every language.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @return string
		 */
		public static function mode( $type, $id ) {
			if ( 'post' !== $type ) {
				return in_array( $type, array( 'term', 'option' ), true ) ? 'overlay' : '';
			}
			return Uich_L10n_Languages::mode_for_post( (int) $id );
		}

		/**
		 * Whether a post can be translated (a real post ID). One page for every
		 * language: every post is its own source.
		 *
		 * @param int $post_id Post ID.
		 * @return bool
		 */
		public static function is_source( $post_id ) {
			return (int) $post_id > 0;
		}

		/**
		 * Whether a source post is excluded from translation (its "Don't
		 * translate" flag or an address rule).
		 *
		 * @param int $post_id Source post ID.
		 * @return bool
		 */
		public static function excluded( $post_id ) {
			return class_exists( 'Uich_L10n_Exclusions' ) && Uich_L10n_Exclusions::post_excluded( (int) $post_id );
		}

		/**
		 * Test the AI connection with one tiny real prompt (setup wizard):
		 * translate "Hello" into the first secondary language, at most
		 * 20 tokens. The result is stored with Uich_L10n_Usage::remember_check()
		 * (AI usage is not recorded). Never throws; on failure `error`
		 * is a plain sentence and `code` the error code.
		 *
		 * @return array { ok: bool, model: string, provider: string, ms: int, error: string, code: string }
		 */
		public static function check_ai() {
			self::reset();
			$engine = self::engine();
			$langs  = Uich_L10n_Languages::secondary();
			$first  = $langs ? reset( $langs ) : null;
			$to     = $first && ! empty( $first['locale'] ) ? (string) $first['locale'] : 'fr_FR';
			$name   = $first && ! empty( $first['name'] ) ? (string) $first['name'] : '';
			if ( method_exists( $engine, 'check' ) ) {
				$out = $engine->check( $to, $name );
			} else {
				$started = microtime( true );
				$ready   = $engine->available();
				$out     = array(
					'ok'       => true === $ready,
					'model'    => $engine->id(),
					'provider' => $engine->id(),
					'ms'       => (int) round( 1000 * ( microtime( true ) - $started ) ),
					'error'    => is_wp_error( $ready ) ? $ready->get_error_message() : '',
					'code'     => is_wp_error( $ready ) ? $ready->get_error_code() : '',
				);
			}
			$out       = array_merge(
				array(
					'ok'       => false,
					'model'    => '',
					'provider' => '',
					'ms'       => 0,
					'error'    => '',
					'code'     => '',
				),
				is_array( $out ) ? $out : array()
			);
			$out['ok'] = (bool) $out['ok'];
			if ( ! $out['ok'] && '' === (string) $out['error'] ) {
				$out['error'] = __( 'The AI engine test failed.', 'uichemy' );
			}
			if ( class_exists( 'Uich_L10n_Usage' ) ) {
				Uich_L10n_Usage::remember_check( $out );
			}
			self::reset();
			return $out;
		}

		/**
		 * Engine context for an object in a language.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code.
		 * @return array
		 */
		public static function context( $type, $id, $lang ) {
			$title = '';
			if ( 'post' === $type ) {
				$title = (string) get_post_field( 'post_title', (int) $id, 'raw' );
			} elseif ( 'term' === $type ) {
				$term  = get_term( (int) $id );
				$title = $term && ! is_wp_error( $term ) ? (string) $term->name : '';
			}
			// The old one-line `brand` note is no longer passed: schema 2 moved it
			// into the style's instructions (Uich_L10n_Style).
			$out = array(
				'glossary' => Uich_L10n_Glossary::for_lang( $lang ),
				'object'   => array(
					'type'  => (string) $type,
					'id'    => (int) $id,
					'title' => $title,
				),
				'lang'     => (string) $lang,
			);
			// The page the texts come from (title, kind, address, a line about it): the engine
			// reads each text for what it means there. Roles are added per batch (Queue::batch_context()).
			if ( class_exists( 'Uich_L10n_Page_Context' ) ) {
				$page = Uich_L10n_Page_Context::page( (string) $type, (int) $id );
				if ( $page ) {
					$out['page'] = $page;
				}
			}
			// Custom-field label and type per leaf key: data
			// for the engine, narrowed to each batch's units by the queue.
			if ( 'post' === $type && 'posts' === self::mode( 'post', (int) $id ) && class_exists( 'Uich_L10n_Field_Units' ) ) {
				$fields = Uich_L10n_Field_Units::labels_for( (int) $id );
				if ( $fields ) {
					$out['fields'] = $fields;
				}
			}
			return $out;
		}
	}
}
