<?php
/**
 * UiChemy Multilingual: theme-builder templates and overlay objects' sections.
 *
 * A template (header, footer, 404, single...) is one post for every language.
 * While it renders on a secondary request, every Composer section passes its
 * parsed DOM through `uichemy/l10n/render_dom` with the template ID; outside a
 * template, a section in the content of an overlay object (a product
 * description) uses that object. Its texts `t:{hash}[~{ctx}][@{attr}]` are
 * written with the pipeline's own writer, Uich_L10n_Section_Units::apply(), on
 * the section's markup (the DOM serialised, then parsed back), so stored
 * values (bare inline tags, `<x/>` placeholders) are applied exactly as the
 * pipeline's writer applies them. Nothing else is rewritten. A section that
 * renders through Twig or dynamic tags gets every text written into its
 * authored markup before it renders (pre_render(): each text found by its own
 * words there, where Twig has not changed it yet); any other section has the
 * same words rendered, and gets them after (render_dom()). Nothing is added to
 * the markup to find a text.
 *
 * Elementor caches rendered elements (`_elementor_element_cache`), which would
 * freeze one language for all; the cache is bypassed for Composer widgets
 * inside a template on a secondary request.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Overlay_Templates' ) ) {

	/**
	 * Template overlay.
	 */
	class Uich_L10n_Overlay_Templates implements Uich_L10n_Overlay {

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
			add_action( 'uichemy/l10n/render_dom', array( $this, 'render_dom' ), 10, 3 );
			add_action( 'uichemy/l10n/render_dom', array( $this, 'unmark_dom' ), 99, 3 );
			add_filter( 'uich_dynamic_pre_render', array( $this, 'pre_render' ), 10, 2 );
			add_filter( 'elementor/element/is_dynamic_content', array( $this, 'bypass_cache' ), 20, 2 );
		}

		/**
		 * `uichemy/l10n/render_dom`: the section's units without Twig (those with
		 * Twig were written before Twig ran, pre_render()).
		 *
		 * @param DOMDocument $dom         Section DOM.
		 * @param string      $uid         Section uid.
		 * @param int         $template_id Template rendering now (0 outside one).
		 * @return void
		 */
		public function render_dom( $dom, $uid, $template_id = 0 ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || '' === (string) $uid || ! $dom instanceof DOMDocument ) {
				return;
			}
			list( $object, $units ) = self::section_units( (string) $uid, (int) $template_id, $lang );
			if ( ! $units ) {
				return;
			}
			$done = isset( self::$pre[ $object . ':' . $uid ] ) ? self::$pre[ $object . ':' . $uid ] : array();
			if ( $done ) {
				$units = array_diff_key( $units, $done ); // Written before Twig ran.
			}
			if ( $units ) {
				self::apply( $dom, $units, (string) $uid, self::has_twig( $units ) ? self::sources( $object, (string) $uid ) : array() );
			}
		}

		/**
		 * `uich_dynamic_pre_render`: a section's units whose source holds Twig are
		 * written into its authored HTML BEFORE Twig runs, exactly as the
		 * pipeline's writer writes them (Uich_L10n_Section_Units::apply(): Twig,
		 * shortcode and placeholder spans must come back unchanged, else the
		 * unit keeps its source text). The literal text around the Twig is
		 * translated, every expression stays as authored and is evaluated by
		 * Twig afterwards, once per loop item (`{% for %}` repeats the
		 * translated element).
		 *
		 * @param string $html      Authored HTML (raw_html).
		 * @param array  $overrides Render context overrides (`widget_id` = section uid).
		 * @return string
		 */
		public function pre_render( $html, $overrides = array() ) {
			$lang = Uich_L10n_Overlays::lang();
			$uid  = is_array( $overrides ) && isset( $overrides['widget_id'] ) && is_scalar( $overrides['widget_id'] ) ? (string) $overrides['widget_id'] : '';
			if ( '' === $lang || '' === $uid || ! is_string( $html ) || '' === trim( $html ) ) {
				return $html;
			}
			$template               = class_exists( 'UiChemy_I18n_Strings' ) ? UiChemy_I18n_Strings::current_template() : 0;
			list( $object, $units ) = self::section_units( $uid, (int) $template, $lang );
			if ( ! $units || ! self::writer() ) {
				return $html;
			}
			// Every text, before Twig and dynamic tags change what it reads (they would hide
			// its words from render_dom()); render_dom() then has nothing left to write.
			self::$pre[ $object . ':' . $uid ] = array_fill_keys( array_keys( $units ), true );
			$out                               = Uich_L10n_Section_Units::apply( $html, $units, $uid );
			return is_string( $out ) && '' !== $out ? $out : $html;
		}

		/**
		 * Section units written before Twig ran, this request: "object:uid" => { key => true }.
		 *
		 * @var array<string,array<string,bool>>
		 */
		private static $pre = array();

		/**
		 * The object a rendering section belongs to, and its units for the section.
		 *
		 * Inside a theme-builder template the section is the template's, unless the
		 * template holds no unit for it and the post shown has some: a Composer
		 * section in the content of a post or page that renders inside a template
		 * (`{{ post.content }}`, the single template) belongs to that post.
		 * Outside a template it is the current post's (an overlay object: a page,
		 * a post, a CPT entry, a product).
		 *
		 * @param string $uid         Section uid.
		 * @param int    $template_id Template rendering now (0 outside one).
		 * @param string $lang        Language code.
		 * @return array array( object ID, array( full unit key => value ) ).
		 */
		public static function section_units( $uid, $template_id, $lang ) {
			$prefix = 't:'; // Composer texts are the object's, whatever section shows them.
			$cb     = self::cb_object( (string) $uid, (int) $template_id );
			if ( null !== $cb ) {
				// Every Composer builder document renders as the same uid: the units are the
				// document's that is rendering now, never another one's.
				if ( $cb <= 0 ) {
					return array( (int) $template_id, array() );
				}
				if ( $cb === (int) $template_id ) {
					Uich_L10n_Units::prefetch_bundle( $lang );
					return array( $cb, self::prefixed( Uich_L10n_Units::values( 'post', $cb, $lang ), $prefix ) );
				}
				$values = Uich_L10n_Overlay_Posts::is_overlay( $cb ) ? Uich_L10n_Overlay_Posts::values( $cb, $lang ) : Uich_L10n_Units::values( 'post', $cb, $lang );
				return array( $cb, self::prefixed( $values, $prefix ) );
			}
			if ( $template_id > 0 ) {
				Uich_L10n_Units::prefetch_bundle( $lang ); // Every template's units in one query.
				$units = self::prefixed( Uich_L10n_Units::values( 'post', $template_id, $lang ), $prefix );
				if ( $units ) {
					return array( $template_id, $units );
				}
			}
			$object = self::owner_post( $template_id );
			if ( $object <= 0 ) {
				return array( $template_id, array() );
			}
			$values = Uich_L10n_Overlay_Posts::is_overlay( $object ) ? Uich_L10n_Overlay_Posts::values( $object, $lang ) : Uich_L10n_Units::values( 'post', $object, $lang );
			return array( $object, self::prefixed( $values, $prefix ) );
		}

		/**
		 * For the section of a UiChemy Composer builder document, the document
		 * rendering now. Every document renders as the same section uid, so the uid
		 * alone cannot tell a Theme Builder template from the Composer page whose
		 * content that template prints: inside a template it is the template,
		 * except within the post content the template outputs
		 * (UiChemy_Template_Render::current_rendering_template() is 0 there), where
		 * it is the shown post. Outside a template it is the shown post.
		 *
		 * @param string $uid         Section uid.
		 * @param int    $template_id Template rendering now (0 outside one).
		 * @return int|null Object ID (0 when none), null when the uid is not a builder document's.
		 */
		public static function cb_object( $uid, $template_id = 0 ) {
			if ( ! class_exists( 'Uich_L10n_Document' ) || Uich_L10n_Document::cb_uid() !== (string) $uid ) {
				return null;
			}
			$template_id = (int) $template_id;
			$in_content  = class_exists( 'UiChemy_Template_Render' ) && method_exists( 'UiChemy_Template_Render', 'current_rendering_template' )
				&& 0 === (int) UiChemy_Template_Render::current_rendering_template();
			if ( $template_id > 0 && ! $in_content ) {
				return $template_id;
			}
			return self::owner_post( $template_id );
		}

		/**
		 * The post whose content may hold a rendering section: the current post
		 * when it is translated in place (not a menu item, not the template).
		 *
		 * @param int $template_id Template rendering now.
		 * @return int 0 when none.
		 */
		public static function owner_post( $template_id = 0 ) {
			$object = (int) get_the_ID();
			if ( $object <= 0 || $object === (int) $template_id ) {
				return 0;
			}
			$type = (string) get_post_type( $object );
			if ( '' === $type || 'nav_menu_item' === $type ) {
				return 0;
			}
			return Uich_L10n_Overlay_Posts::is_overlay( $object ) || 'overlay' === Uich_L10n_Languages::mode_for_post_type( $type ) ? $object : 0;
		}

		/**
		 * The values whose key starts with a prefix.
		 *
		 * @param array  $values Key => value.
		 * @param string $prefix Prefix.
		 * @return array
		 */
		private static function prefixed( array $values, $prefix ) {
			$out = array();
			foreach ( $values as $key => $value ) {
				if ( 0 === strpos( (string) $key, $prefix ) ) {
					$out[ (string) $key ] = (string) $value;
				}
			}
			return $out;
		}

		/**
		 * Apply section units to a section DOM through the pipeline's writer.
		 *
		 * The DOM is the section AFTER Twig rendered it. A unit whose source holds
		 * Twig (`<span>Client</span> {{ post.meta('client') }}`) cannot be matched
		 * as stored: the element now reads `<span>Client</span> Northwind`. With
		 * the section's source units ($sources), such a value is resolved first
		 * (resolve()): each Twig span of the translation takes what that span
		 * rendered to on this element, so `[fr] <span>Client</span> {{ … }}`
		 * becomes `[fr] <span>Client</span> Northwind`, then it is written like any
		 * other value (source tags and attributes kept). A value that
		 * cannot be resolved without guessing is not applied.
		 *
		 * @param DOMDocument $dom     Section DOM (loaded with NOIMPLIED/NODEFDTD).
		 * @param array       $units   Full unit keys => values.
		 * @param string      $uid     Section uid.
		 * @param array       $sources Full unit keys => source values (pre-Twig), for units holding Twig.
		 * @return bool Whether the DOM changed.
		 */
		public static function apply( DOMDocument $dom, array $units, $uid, array $sources = array() ) {
			if ( ! self::writer() ) {
				return false;
			}
			$html = '';
			foreach ( $dom->childNodes as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
				if ( ! $child instanceof DOMProcessingInstruction ) {
					$html .= $dom->saveHTML( $child );
				}
			}
			$out = self::write_units( $html, $units, (string) $uid, $sources );
			if ( ! is_string( $out ) || $out === $html ) {
				return false;
			}
			$tmp      = new DOMDocument();
			$previous = libxml_use_internal_errors( true );
			$loaded   = $tmp->loadHTML( '<?xml encoding="utf-8" ?>' . $out, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
			if ( ! $loaded ) {
				return false;
			}
			foreach ( iterator_to_array( $dom->childNodes ) as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
				if ( ! $child instanceof DOMProcessingInstruction ) {
					$dom->removeChild( $child );
				}
			}
			foreach ( iterator_to_array( $tmp->childNodes ) as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
				if ( ! $child instanceof DOMProcessingInstruction ) {
					$dom->appendChild( $dom->importNode( $child, true ) );
				}
			}
			return true;
		}

		/**
		 * The plan of Uich_L10n_Section_Units::apply() on rendered markup, with
		 * Twig-bearing values resolved against the rendered element first.
		 *
		 * @param string $html    Rendered section markup.
		 * @param array  $units   Full unit keys => values.
		 * @param string $uid     Section uid.
		 * @param array  $sources Full unit keys => source values.
		 * @return string
		 */
		private static function write_units( $html, array $units, $uid, array $sources ) {
			$wanted = array();
			foreach ( $units as $key => $value ) {
				$parsed = Uich_L10n_Unit_Key::parse( (string) $key );
				if ( $parsed && 't' === $parsed['kind'] ) {
					$wanted[ $parsed['key'] . '~' . $parsed['ctx'] ][ $parsed['attr'] ] = array( (string) $key, (string) $value );
				}
			}
			if ( ! $wanted ) {
				return $html;
			}
			$parsed = Uich_L10n_Section_Units::read( $html );
			$plan   = array();
			foreach ( Uich_L10n_Section_Units::occurrences( $parsed ) as $o ) {
				$p    = Uich_L10n_Unit_Key::parse( $o['key'] );
				$hash = $p ? $p['key'] : '';
				$ctx  = $p && '' !== $p['ctx'] ? $p['ctx'] : $o['ctx'];
				$attr = $o['attr'];
				if ( '' !== $ctx && isset( $wanted[ $hash . '~' . $ctx ][ $attr ] ) ) {
					list( $full, $value ) = $wanted[ $hash . '~' . $ctx ][ $attr ];
				} elseif ( isset( $wanted[ $hash . '~' ][ $attr ] ) ) {
					list( $full, $value ) = $wanted[ $hash . '~' ][ $attr ];
				} else {
					continue;
				}
				if ( self::has_twig( array( $value ) ) ) {
					$source = isset( $sources[ $full ] ) ? $sources[ $full ] : ( isset( $sources[ Uich_L10n_Unit_Key::text_base( $full ) ] ) ? $sources[ Uich_L10n_Unit_Key::text_base( $full ) ] : null );
					$value  = null === $source ? null : self::resolve( (string) $source, $value, (string) $o['value'], '' !== $attr );
					if ( null === $value ) {
						continue; // Unresolvable: the element keeps what Twig rendered.
					}
				}
				$plan[ $o['ord'] ][ $attr ] = $value;
			}
			return $plan ? Uich_L10n_Section_Units::write( $html, $parsed, $plan ) : $html;
		}

		/**
		 * `uichemy/l10n/render_dom` (99, last): take the markers pre_render() added away,
		 * so no visitor gets them, and flag the section's top elements as translated by
		 * the pipeline (`data-uich-l10n`), which the safety net leaves alone (its texts
		 * are this section's units, never strings of their own).
		 *
		 * @param DOMDocument $dom         Section DOM.
		 * @param string      $uid         Section uid.
		 * @param int         $template_id Template rendering now.
		 * @return void
		 */
		public function unmark_dom( $dom, $uid = '', $template_id = 0 ) {
			if ( ! $dom instanceof DOMDocument || ! class_exists( 'Uich_L10n_Section_Units' ) ) {
				return;
			}
			$xpath = new DOMXPath( $dom );
			foreach ( iterator_to_array( $xpath->query( '//*[@' . Uich_L10n_Section_Units::MARK . ']' ) ) as $el ) {
				if ( $el instanceof DOMElement ) {
					$el->removeAttribute( Uich_L10n_Section_Units::MARK );
				}
			}
			foreach ( $dom->childNodes as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
				if ( $child instanceof DOMElement && 'style' !== strtolower( $child->tagName ) && 'script' !== strtolower( $child->tagName ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
					$child->setAttribute( 'data-uich-l10n', '' );
				}
			}
		}

		/**
		 * Resolve the Twig of a translated value against the rendered element.
		 *
		 * The source value is split into literal text and Twig spans; a block
		 * (`{% for %}…{% endfor %}`, `{% if %}…{% endif %}`) counts as one span with
		 * everything inside it. The rendered text must read as the source's
		 * literals with something in place of each span, in exactly one way (the
		 * shortest and the longest reading agree); each span of the translation,
		 * which carries the source's spans, then takes what its span rendered
		 * to. Pure function: no reads.
		 *
		 * @param string $source   Source value (with Twig).
		 * @param string $value    Translated value (same Twig spans).
		 * @param string $rendered The element's rendered value (canonical).
		 * @param bool   $attr     An attribute value (plain text).
		 * @return string|null Value without Twig, null when it cannot be resolved.
		 */
		public static function resolve( $source, $value, $rendered, $attr = false ) {
			$source = Uich_L10n_Section_Units::canonical( (string) $source, (bool) $attr );
			$value  = Uich_L10n_Section_Units::canonical( (string) $value, (bool) $attr );
			$s      = self::segments( $source );
			$v      = self::segments( $value );
			if ( null === $s || null === $v ) {
				return null;
			}
			$s_spans = array();
			$v_spans = array();
			foreach ( $s as $seg ) {
				if ( 't' === $seg[0] ) {
					$s_spans[] = self::span_id( $seg[1] );
				}
			}
			foreach ( $v as $seg ) {
				if ( 't' === $seg[0] ) {
					$v_spans[] = self::span_id( $seg[1] );
				}
			}
			$a = $s_spans;
			$b = $v_spans;
			sort( $a );
			sort( $b );
			if ( ! $s_spans || $a !== $b ) {
				return null;
			}
			$lazy   = '';
			$greedy = '';
			foreach ( $s as $seg ) {
				if ( 't' === $seg[0] ) {
					$lazy   .= '(.*?)';
					$greedy .= '(.*)';
				} else {
					$lit     = implode( '\s*', array_map( array( __CLASS__, 'quote' ), preg_split( '/\s+/u', $seg[1] ) ) );
					$lazy   .= $lit;
					$greedy .= $lit;
				}
			}
			$rendered = (string) $rendered;
			if ( 1 !== preg_match( '/^\s*' . $lazy . '\s*$/su', $rendered, $m1 ) || 1 !== preg_match( '/^\s*' . $greedy . '\s*$/su', $rendered, $m2 ) ) {
				return null;
			}
			// Spaces next to a span belong to the literal around it (canonical values collapse them).
			$m1 = array_map( 'trim', array_slice( $m1, 1 ) );
			$m2 = array_map( 'trim', array_slice( $m2, 1 ) );
			if ( $m1 !== $m2 ) {
				return null; // Two readings: a literal also occurs inside a rendered value.
			}
			$pool = array();
			foreach ( $s_spans as $i => $id ) {
				$pool[ $id ][] = isset( $m1[ $i ] ) ? $m1[ $i ] : '';
			}
			$out = '';
			foreach ( $v as $seg ) {
				$out .= 't' === $seg[0] ? (string) array_shift( $pool[ self::span_id( $seg[1] ) ] ) : $seg[1];
			}
			return trim( Uich_L10n_Text::replace( '/\s+/u', ' ', $out ) );
		}

		/**
		 * Split a value into literal text and Twig spans; a block tag and its end
		 * tag (with what lies between) are one span.
		 *
		 * @param string $value Canonical value.
		 * @return array[]|null list of array( 'l'|'t', text ), null when a block is not closed.
		 */
		private static function segments( $value ) {
			$parts = preg_split( '/(' . Uich_L10n_Section_Units::TWIG . ')/s', (string) $value, -1, PREG_SPLIT_DELIM_CAPTURE );
			$out   = array();
			$open  = null;
			$depth = 0;
			$buf   = '';
			foreach ( (array) $parts as $i => $part ) {
				$is_span = 1 === $i % 2;
				if ( null !== $open ) {
					$buf .= $part;
					if ( $is_span && preg_match( '/^\{%-?\s*(end)?([a-z_]+)/', $part, $m ) && $m[2] === $open ) {
						$depth += '' === $m[1] ? 1 : -1;
						if ( 0 === $depth ) {
							$out[] = array( 't', $buf );
							$open  = null;
							$buf   = '';
						}
					}
					continue;
				}
				if ( ! $is_span ) {
					if ( '' !== $part ) {
						$out[] = array( 'l', $part );
					}
					continue;
				}
				if ( preg_match( '/^\{%-?\s*([a-z_]+)/', $part, $m ) && in_array( $m[1], self::BLOCKS, true ) ) {
					$open  = $m[1];
					$depth = 1;
					$buf   = $part;
					continue;
				}
				$out[] = array( 't', $part );
			}
			return null === $open ? $out : null;
		}

		/**
		 * Twig tags that open a block closed by `end{name}`.
		 */
		const BLOCKS = array( 'for', 'if', 'with', 'block', 'macro', 'apply', 'autoescape', 'spaceless', 'filter', 'embed', 'verbatim', 'cache' );

		/**
		 * A span's identity: whitespace collapsed (a translation may re-space Twig).
		 *
		 * @param string $span Span text.
		 * @return string
		 */
		private static function span_id( $span ) {
			return Uich_L10n_Text::replace( '/\s+/u', ' ', trim( (string) $span ) );
		}

		/**
		 * Wrapper of `preg_quote()` for a literal piece.
		 *
		 * @param string $text Text.
		 * @return string
		 */
		private static function quote( $text ) {
			return preg_quote( (string) $text, '/' );
		}

		/**
		 * Whether any value holds Twig.
		 *
		 * @param array $values Values.
		 * @return bool
		 */
		private static function has_twig( array $values ) {
			foreach ( $values as $value ) {
				if ( false !== strpos( (string) $value, '{{' ) || false !== strpos( (string) $value, '{%' ) || false !== strpos( (string) $value, '{#' ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Source units (pre-Twig) of one section of an object, read from its builder
		 * storage once per request (the post and its meta are already in the
		 * cache: it is rendering).
		 *
		 * @param int    $object Template or overlay object ID.
		 * @param string $uid    Section uid.
		 * @return array<string,string> Full unit key => source value.
		 */
		private static function sources( $object, $uid ) {
			$object = (int) $object;
			if ( ! isset( self::$sources[ $object ] ) ) {
				self::$sources[ $object ] = array();
				if ( self::writer() && class_exists( 'Uich_L10n_Document' ) ) {
					self::$sources[ $object ] = Uich_L10n_Document::html_by_uid( $object ); // Builder drivers and Composer builder documents.
				}
			}
			$raw = isset( self::$sources[ $object ][ $uid ] ) ? self::$sources[ $object ][ $uid ] : '';
			return '' === $raw ? array() : Uich_L10n_Section_Units::units( $uid, $raw );
		}

		/**
		 * Section raw_html per object and uid, this request.
		 *
		 * @var array<int,array<string,string>>
		 */
		private static $sources = array();

		/**
		 * `elementor/element/is_dynamic_content`: no element cache for Composer
		 * widgets inside a template on a secondary request.
		 *
		 * @param bool  $dynamic  Verdict so far.
		 * @param array $raw_data Element data.
		 * @return bool
		 */
		public function bypass_cache( $dynamic, $raw_data = array() ) {
			if ( $dynamic || '' === Uich_L10n_Overlays::lang() || ! class_exists( 'UiChemy_I18n_Strings' ) || UiChemy_I18n_Strings::current_template() <= 0 ) {
				return $dynamic;
			}
			$type  = is_array( $raw_data ) && isset( $raw_data['widgetType'] ) ? (string) $raw_data['widgetType'] : '';
			$types = class_exists( 'UiChemy_I18n_Compat' ) ? UiChemy_I18n_Compat::widget_types() : array( 'uichemy-composer' );
			return in_array( $type, $types, true );
		}

		/**
		 * The pipeline's section writer, loaded on demand (L3 owns it).
		 *
		 * @return bool
		 */
		private static function writer() {
			if ( ! class_exists( 'Uich_L10n_Section_Units' ) ) {
				$file = dirname( __DIR__, 2 ) . '/pipeline/class-uich-l10n-section-units.php';
				if ( is_readable( $file ) ) {
					require_once $file;
				}
			}
			return class_exists( 'Uich_L10n_Section_Units' );
		}
	}
}
