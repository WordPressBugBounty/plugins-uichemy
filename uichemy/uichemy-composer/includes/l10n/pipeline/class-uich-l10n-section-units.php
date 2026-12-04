<?php
/**
 * UiChemy Multilingual: read and replace the translatable units of one
 * Composer section's raw_html.
 *
 * Uich_L10n_Keys::analyze() decides which element owns which text. Each unit
 * is named by its own words: `t:{hash}` (Uich_L10n_Unit_Key::text()), so a
 * text moved, copied or repeated keeps its translation and no key is ever
 * written into the markup. A translation that must differ for one place of a
 * text is stored with the heading the text is under: `t:{hash}~{ctx}` wins
 * over `t:{hash}` there.
 *
 * Editors: an editor opened in a language gets each text element marked with
 * the text it shows in the source (mark(), `data-uich-s`), so what a person
 * types there is stored for the right source text; the markers never reach
 * the stored markup (unmark()). This class re-walks the same token stream
 * with byte offsets, rebuilds each unit's pieces, and only trusts a unit when
 * its own reading matches analyze() exactly and its pieces tile the element's
 * content with no gap. Anything else is left untouched.
 *
 * Canonical values:
 *   - text: escaped text plus bare tags. Inline elements are `<a>`, `</a>`;
 *     line breaks and images are `<br/>`, `<img/>`; every other element inside
 *     the unit (svg, nested blocks, `<uichemy:*>` dynamic tags, comments,
 *     inputs, scripts) is the placeholder `<x/>`. Leading/trailing placeholders
 *     (except dynamic tags) and inline tags that wrap the whole unit are left
 *     out of the value and stay where they are.
 *   - attributes (alt, title, aria-label, placeholder, button value): plain,
 *     decoded text.
 *
 * Writing a value back:
 *   - bare tags are mapped to the source tags of the same name, in order (so
 *     a translation may reorder differently named tags), and get their source
 *     bytes, attributes included; placeholders get their element back byte for
 *     byte;
 *   - a value whose tags do not match the source (missing, extra, badly
 *     nested) is written as plain text for that unit only, the unit's
 *     placeholders kept;
 *   - Twig (`{{ }}`, `{% %}`, `{# #}`) and registered shortcode tags inside the
 *     text must come back unchanged, else the unit keeps its source text; their
 *     source bytes are restored exactly;
 *   - a value equal to the source value changes nothing (byte-identical).
 *
 * Code is never a unit: script/style bodies, event and href/src attributes,
 * raw_css and raw_js are outside every replaced range.
 *
 * Exclusions: an element with `translate="no"` or the class
 * `notranslate` is not translated, nor is anything inside it. Its units (and
 * those of its descendants) have no value. Inside a unit's text such an element
 * is a placeholder (`<x/>`) whose source bytes are written back exactly, so the
 * rest of the text is still translated. Units
 * keep their place in the list (`excluded`), so block numbering never shifts
 * when an element is excluded; a value stored before is not applied any more.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The byte-span Tag Processor this class walks sections with (its own file).
require_once __DIR__ . '/class-uich-l10n-html-cursor.php';

if ( ! class_exists( 'Uich_L10n_Section_Units' ) ) {

	/**
	 * Section units: read and apply.
	 */
	class Uich_L10n_Section_Units {

		/**
		 * Atom names kept in values; any other element is the placeholder.
		 */
		const ATOMS = array(
			'BR'  => 'br',
			'IMG' => 'img',
		);

		/**
		 * The placeholder tag name.
		 */
		const HOLE = 'x';

		/**
		 * Editor marker: the source text(s) an element shows, "h12[~c8]" for its text and
		 * "attr=h12[~c8]" per attribute, space separated; "img=ID" on an image.
		 */
		const MARK = 'data-uich-s';

		/**
		 * Heading tags: a text's context is the last heading before it.
		 */
		const HEADINGS = array(
			'H1' => true,
			'H2' => true,
			'H3' => true,
			'H4' => true,
			'H5' => true,
			'H6' => true,
		);

		/**
		 * Keys units() read since the last take_order(), in document order.
		 *
		 * @var string[]
		 */
		private static $order = array();

		/**
		 * Twig spans.
		 */
		const TWIG = '\{\{.*?\}\}|\{%.*?%\}|\{#.*?#\}';

		/**
		 * During a strict write(): a translation whose tags do not line up with
		 * the source's keeps the source unit instead of becoming plain text.
		 *
		 * @var bool
		 */
		private static $strict = false;

		/**
		 * Flow starts of the units a strict write kept as they were.
		 *
		 * @var int[]
		 */
		private static $kept = array();

		/**
		 * The units (their `ord`) the last strict write() kept in the source's
		 * words because their tags did not line up.
		 *
		 * @var int[]
		 */
		private static $kept_ords = array();

		/**
		 * The units (`ord`) the last strict write() kept in the source's words.
		 *
		 * @return int[]
		 */
		public static function kept_ords() {
			return self::$kept_ords;
		}

		/**
		 * The units of one section: key => canonical value. A key is the text's own
		 * name (`t:{hash}`); in markup an editor marked (mark()) it is the source
		 * text's name, with its heading context.
		 *
		 * @param string $uid      Section uid (kept for callers; keys do not use it).
		 * @param string $raw_html Section raw_html.
		 * @return array<string,string>
		 */
		public static function units( $uid, $raw_html ) {
			$out = array();
			foreach ( self::occurrences( self::read( (string) $raw_html ) ) as $o ) {
				if ( ! isset( $out[ $o['key'] ] ) ) {
					$out[ $o['key'] ] = $o['value'];
				}
				if ( '' === $o['marked'] ) {
					self::$order[] = $o['key'];
				}
			}
			return $out;
		}

		/**
		 * Every text of a read() result in document order:
		 * { ord, attr, value, key, ctx, marked } — key is `t:{hash}[@attr]` of the value,
		 * or of the source text an editor marker names (then with its context, and
		 * `marked` holds the marker token).
		 *
		 * @param array $parsed read() result.
		 * @return array[]
		 */
		public static function occurrences( array $parsed ) {
			$out     = array();
			$heading = '';
			foreach ( empty( $parsed['ok'] ) ? array() : $parsed['units'] as $unit ) {
				if ( $unit['excluded'] || $unit['idx'] < 0 ) {
					continue;
				}
				$values = self::unit_values( $unit );
				$ctx    = Uich_L10n_Unit_Key::context( $heading );
				foreach ( $values as $attr => $value ) {
					if ( ! self::has_letter( (string) $value ) ) {
						continue; // A number, a price, a date in figures: the same in every language.
					}
					if ( strlen( (string) $value ) > 20000 || substr_count( (string) $value, '{' ) > Uich_L10n_Pipeline::MAX_BRACES ) {
						continue; // Not page text (a data dump, a wall of braces): never a text to translate.
					}
					$mark = isset( $unit['mark'][ $attr ] ) ? $unit['mark'][ $attr ] : '';
					if ( '' !== $mark ) {
						$key = 't:' . $mark . ( '' === $attr ? '' : '@' . $attr );
						$key = Uich_L10n_Unit_Key::is_valid( $key ) ? $key : Uich_L10n_Unit_Key::text( $value, (string) $attr );
					} else {
						$key = Uich_L10n_Unit_Key::text( $value, (string) $attr );
					}
					if ( '' === $key ) {
						continue;
					}
					$out[] = array(
						'ord'    => (int) $unit['ord'],
						'attr'   => (string) $attr,
						'value'  => $value,
						'key'    => $key,
						'ctx'    => $ctx,
						'marked' => $mark,
					);
				}
				if ( isset( self::HEADINGS[ strtoupper( (string) $unit['tag'] ) ] ) && isset( $values[''] ) ) {
					$heading = $values[''];
				}
			}
			return $out;
		}

		/**
		 * The keys units() read since the last call (unmarked markup only), in
		 * document order, and forget them: the page's text order, for
		 * Uich_L10n_Units::carry_texts().
		 *
		 * @return string[]
		 */
		public static function take_order() {
			$out         = self::$order;
			self::$order = array();
			return $out;
		}

		/**
		 * Write translations into a section's raw_html. Each text takes the value
		 * stored under its heading (`t:{hash}~{ctx}`), else its own (`t:{hash}`).
		 *
		 * @param string               $raw_html Section raw_html.
		 * @param array<string,string> $values   Unit key => value (other kinds are ignored).
		 * @param string               $uid      Kept for callers; keys do not use it.
		 * @return string
		 */
		public static function apply( $raw_html, array $values, $uid = '' ) {
			$raw_html = (string) $raw_html;
			$wanted   = array();
			foreach ( $values as $key => $value ) {
				if ( 0 !== strpos( (string) $key, 't:' ) ) {
					continue;
				}
				$parsed = Uich_L10n_Unit_Key::parse( (string) $key );
				if ( $parsed && 't' === $parsed['kind'] ) {
					$wanted[ $parsed['key'] . '~' . $parsed['ctx'] ][ $parsed['attr'] ] = (string) $value;
				}
			}
			if ( ! $wanted ) {
				return $raw_html;
			}
			$parsed = self::read( $raw_html );
			$plan   = array();
			foreach ( self::occurrences( $parsed ) as $o ) {
				$p    = Uich_L10n_Unit_Key::parse( $o['key'] );
				$hash = $p ? $p['key'] : '';
				$ctx  = $p && '' !== $p['ctx'] ? $p['ctx'] : $o['ctx'];
				$attr = $o['attr'];
				if ( '' !== $ctx && isset( $wanted[ $hash . '~' . $ctx ][ $attr ] ) ) {
					$plan[ $o['ord'] ][ $attr ] = $wanted[ $hash . '~' . $ctx ][ $attr ];
				} elseif ( isset( $wanted[ $hash . '~' ][ $attr ] ) ) {
					$plan[ $o['ord'] ][ $attr ] = $wanted[ $hash . '~' ][ $attr ];
				}
			}
			return self::write( $raw_html, $parsed, $plan );
		}

		/**
		 * Mark each text element (and image) of a section with the source text it
		 * shows (self::MARK), for an editor opened in a language. Each text token
		 * carries its heading context when it has one.
		 *
		 * @param string $html Section markup, as stored (the source).
		 * @return string
		 */
		public static function mark( $html ) {
			$html   = self::unmark( (string) $html );
			$parsed = self::read( $html );
			if ( empty( $parsed['ok'] ) ) {
				return $html;
			}
			$tokens = array();
			foreach ( self::occurrences( $parsed ) as $o ) {
				$p = Uich_L10n_Unit_Key::parse( $o['key'] );
				if ( ! $p ) {
					continue;
				}
				$tokens[ $o['ord'] ][] = ( '' === $o['attr'] ? '' : $o['attr'] . '=' ) . $p['key'] . ( '' === $o['ctx'] ? '' : '~' . $o['ctx'] );
			}
			$inserts = array();
			foreach ( $parsed['p']['elems'] as $el ) {
				$list = isset( $tokens[ $el['ord'] ] ) ? $tokens[ $el['ord'] ] : array();
				if ( 'IMG' === $el['tag'] ) {
					$att = class_exists( 'Uich_L10n_Overrides' ) ? Uich_L10n_Overrides::attachment_of( (string) self::raw_attr( $html, $el, 'src' ), (string) self::raw_attr( $html, $el, 'class' ) ) : 0;
					if ( $att > 0 ) {
						$list[] = 'img=' . $att;
					}
				}
				if ( $list ) {
					$inserts[ $el['start'] + 1 + strlen( $el['tag'] ) ] = ' ' . self::MARK . '="' . esc_attr( implode( ' ', $list ) ) . '"';
				}
			}
			krsort( $inserts );
			foreach ( $inserts as $at => $text ) {
				$html = substr( $html, 0, $at ) . $text . substr( $html, $at );
			}
			return $html;
		}

		/**
		 * Which source text each text of markup saved in a language is: the server pairs the
		 * saved elements with the ones the editor showed (the page's markup with the language's
		 * texts), the way block texts are paired (Uich_L10n_Editor_Lang::block_pairs()): in
		 * order, by what they read (the language's text the editor showed, or the source's);
		 * a run of changed elements between two matches pairs up one by one when both sides
		 * have as many, else element by element of the same tag, in order. Images pair in
		 * order when both sides have as many, else by the library image they show (the page's
		 * or the language's replacement). Nothing the editor sent is trusted: any marker in
		 * it is dropped first. The result carries the markers (self::MARK) for this request's
		 * own reading only; they never leave the server (unmark()). An element with no pair
		 * stays unmarked: new in the language.
		 *
		 * @param string               $edited Markup as the editor saved it.
		 * @param string               $source The page's markup of that section.
		 * @param array<string,string> $values The language's units (what the editor showed).
		 * @return string
		 */
		public static function remark( $edited, $source, array $values ) {
			$edited = self::unmark( (string) $edited ); // Never trusted: the server pairs.
			if ( '' === trim( (string) $source ) ) {
				return $edited;
			}
			$marked = self::mark( (string) $source );
			$shown  = self::read( self::apply( $marked, $values ) );
			$now    = self::read( $edited );
			if ( empty( $shown['ok'] ) || empty( $now['ok'] ) ) {
				return $edited;
			}
			$src = array(); // mark token string => source values.
			foreach ( self::read( $marked )['units'] as $unit ) {
				if ( $unit['idx'] >= 0 && $unit['mark'] ) {
					$src[ self::token_string( $unit['mark'] ) ] = self::unit_values( $unit );
				}
			}
			$a = array(); // Shown elements: { values, mark, tag }.
			foreach ( $shown['units'] as $unit ) {
				if ( $unit['idx'] >= 0 && ! $unit['excluded'] && $unit['mark'] ) {
					$a[] = array(
						'values' => self::unit_values( $unit ),
						'mark'   => self::token_string( $unit['mark'] ),
						'tag'    => (string) $unit['tag'],
					);
				}
			}
			$b = array(); // Saved elements: { values, el, tag }.
			foreach ( $now['units'] as $unit ) {
				if ( $unit['idx'] >= 0 && ! $unit['excluded'] ) {
					$values_now = self::unit_values( $unit );
					if ( $values_now ) {
						$b[] = array(
							'values' => $values_now,
							'el'     => $now['p']['elems'][ $unit['idx'] ],
							'tag'    => (string) $unit['tag'],
						);
					}
				}
			}
			$tokens = array(); // Saved element start => tokens.
			foreach ( self::pair( $a, $b, $src ) as $i => $j ) {
				$tokens[ $b[ $i ]['el']['start'] . ':' . $b[ $i ]['el']['tag'] ][] = $a[ $j ]['mark'];
			}
			// Images: the place of the page's image each saved <img> is (self::image_places()).
			$own   = self::image_places( (string) $source );
			$saved = array();
			foreach ( $now['p']['elems'] as $el ) {
				if ( 'IMG' === $el['tag'] ) {
					$saved[] = $el;
				}
			}
			$back = array(); // The language's replacement => the page's image.
			foreach ( $values as $key => $value ) {
				if ( preg_match( '/^ovr:img:(\d+)(?:-\d+-[0-9a-f]{6})?@src$/D', (string) $key, $m ) && ctype_digit( (string) $value ) ) {
					$back[ (int) $value ] = (int) $m[1];
				}
			}
			$left = $own; // Places not paired yet.
			$take = function ( $att ) use ( &$left ) {
				foreach ( $left as $x => $place ) {
					if ( (int) $place['att'] === (int) $att ) {
						unset( $left[ $x ] );
						return $place['place'];
					}
				}
				return '';
			};
			foreach ( $saved as $x => $el ) {
				$att   = class_exists( 'Uich_L10n_Overrides' ) ? Uich_L10n_Overrides::attachment_of( (string) self::raw_attr( $edited, $el, 'src' ), (string) self::raw_attr( $edited, $el, 'class' ) ) : 0;
				$place = '';
				if ( count( $saved ) === count( $own ) ) {
					$place = (string) $own[ $x ]['place']; // As many images as the page: in order.
					unset( $left[ $x ] );
				} elseif ( $att > 0 ) {
					$place = $take( $att ); // The page's own image there.
					if ( '' === $place && isset( $back[ $att ] ) ) {
						$place = $take( $back[ $att ] ); // The language's replacement of a page image.
					}
				}
				if ( '' !== $place ) {
					$tokens[ $el['start'] . ':' . $el['tag'] ][] = 'img=' . $place;
				}
			}
			$inserts = array();
			foreach ( $tokens as $where => $list ) {
				list( $start, $tag )                    = explode( ':', $where, 2 );
				$inserts[ (int) $start + 1 + strlen( $tag ) ] = ' ' . self::MARK . '="' . esc_attr( implode( ' ', $list ) ) . '"';
			}
			krsort( $inserts );
			foreach ( $inserts as $at => $text ) {
				$edited = substr( $edited, 0, $at ) . $text . substr( $edited, $at );
			}
			return $edited;
		}

		/**
		 * Pair saved elements with shown ones (remark()): saved index => shown index.
		 *
		 * @param array[]                             $a   Shown: { values, mark, tag }.
		 * @param array[]                             $b   Saved: { values, tag }.
		 * @param array<string,array<string,string>> $src Mark token string => source values.
		 * @return array<int,int>
		 */
		private static function pair( array $a, array $b, array $src ) {
			$n = count( $b );
			$m = count( $a );
			if ( ! $n || ! $m || $n * $m > 250000 ) {
				return array();
			}
			$eq  = function ( $i, $j ) use ( $a, $b, $src ) {
				$mine = $b[ $i ]['values'];
				return $mine === $a[ $j ]['values'] || ( isset( $src[ $a[ $j ]['mark'] ] ) && $mine === $src[ $a[ $j ]['mark'] ] );
			};
			$lcs = array_fill( 0, $n + 1, array_fill( 0, $m + 1, 0 ) );
			for ( $i = $n - 1; $i >= 0; $i-- ) {
				for ( $j = $m - 1; $j >= 0; $j-- ) {
					$lcs[ $i ][ $j ] = $eq( $i, $j ) ? $lcs[ $i + 1 ][ $j + 1 ] + 1 : max( $lcs[ $i + 1 ][ $j ], $lcs[ $i ][ $j + 1 ] );
				}
			}
			$pairs = array();
			$gap_b = array();
			$gap_a = array();
			$flush = function () use ( &$gap_b, &$gap_a, &$pairs, $a, $b ) {
				if ( $gap_b && $gap_a ) {
					if ( count( $gap_b ) === count( $gap_a ) ) {
						foreach ( $gap_b as $x => $i ) {
							$pairs[ $i ] = $gap_a[ $x ];
						}
					} else {
						// As many of each tag on both sides: those pair in order (a heading with a heading).
						$by_tag_a = array();
						$by_tag_b = array();
						foreach ( $gap_a as $j ) {
							$by_tag_a[ $a[ $j ]['tag'] ][] = $j;
						}
						foreach ( $gap_b as $i ) {
							$by_tag_b[ $b[ $i ]['tag'] ][] = $i;
						}
						foreach ( $by_tag_b as $tag => $list ) {
							if ( isset( $by_tag_a[ $tag ] ) && count( $by_tag_a[ $tag ] ) === count( $list ) ) {
								foreach ( $list as $x => $i ) {
									$pairs[ $i ] = $by_tag_a[ $tag ][ $x ];
								}
							}
						}
					}
				}
				$gap_b = array();
				$gap_a = array();
			};
			$i = 0;
			$j = 0;
			while ( $i < $n && $j < $m ) {
				if ( $eq( $i, $j ) ) {
					$flush();
					$pairs[ $i++ ] = $j++;
				} elseif ( $lcs[ $i + 1 ][ $j ] >= $lcs[ $i ][ $j + 1 ] ) {
					$gap_b[] = $i++;
				} else {
					$gap_a[] = $j++;
				}
			}
			while ( $i < $n ) {
				$gap_b[] = $i++;
			}
			while ( $j < $m ) {
				$gap_a[] = $j++;
			}
			$flush();
			return $pairs;
		}

		/**
		 * Marker tokens back to the attribute's value.
		 *
		 * @param array<string,string> $tokens attr => "h12[~c8]".
		 * @return string
		 */
		private static function token_string( array $tokens ) {
			$out = array();
			foreach ( $tokens as $attr => $token ) {
				$out[] = ( '' === (string) $attr ? '' : $attr . '=' ) . $token;
			}
			return implode( ' ', $out );
		}

		/**
		 * An attribute of one parsed element, read from its opening tag.
		 *
		 * @param string $html Markup.
		 * @param array  $el   Element of the parse.
		 * @param string $name Attribute name.
		 * @return string|null
		 */
		private static function raw_attr( $html, array $el, $name ) {
			$tags = new WP_HTML_Tag_Processor( substr( (string) $html, $el['start'], $el['oend'] - $el['start'] ) );
			if ( ! $tags->next_tag() ) {
				return null;
			}
			$value = $tags->get_attribute( $name );
			return is_string( $value ) ? $value : null;
		}

		/**
		 * The markup without editor markers.
		 *
		 * @param string $html Markup.
		 * @return string
		 */
		public static function unmark( $html ) {
			$html = (string) $html;
			if ( false === strpos( $html, self::MARK ) ) {
				return $html;
			}
			// The attribute with its leading space, inside tags only, so the markup is byte for
			// byte what it was before mark() (the Tag Processor would leave the space).
			$out = preg_replace_callback(
				'/<[A-Za-z][^<>]*\s' . preg_quote( self::MARK, '/' ) . '\s*=[^<>]*>/',
				function ( $m ) {
					return (string) preg_replace( '/\s+' . preg_quote( self::MARK, '/' ) . '\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/', '', $m[0] );
				},
				$html
			);
			return is_string( $out ) ? $out : $html;
		}

		/**
		 * The image an editor marker says an element showed in the source (0: none).
		 *
		 * @param string|null $mark Marker value.
		 * @return int
		 */
		public static function marked_image( $mark ) {
			return is_string( $mark ) && preg_match( '/(?:^|\s)img=(\d+)(?:-\d+)?(?:\s|$)/', $mark, $m ) ? (int) $m[1] : 0;
		}

		/**
		 * The place (self::image_places()) an editor marker gives an image ('' when none).
		 *
		 * @param string|null $mark Marker value.
		 * @return string
		 */
		public static function marked_place( $mark ) {
			return is_string( $mark ) && preg_match( '/(?:^|\s)img=(\d+(?:-\d+)?)(?:\s|$)/', $mark, $m ) ? $m[1] : '';
		}

		/**
		 * Where each <img> of a section is, so one place of an image can show another image in
		 * a language while its other places keep theirs: "{attachment}-{n}", n counting that
		 * same image in the section (0 the first time it shows, 1 the second…). Nothing around
		 * the image (headings, texts) is part of it, so editing them never loses the place. In
		 * document order; an image that is not a library image has attachment 0 and no place.
		 *
		 * @param string $html Section markup (the page's).
		 * @return array<int,array{att:int,place:string}>
		 */
		public static function image_places( $html ) {
			$out  = array();
			$seen = array();
			$tags = new WP_HTML_Tag_Processor( (string) $html );
			while ( $tags->next_tag( 'img' ) ) {
				$att = class_exists( 'Uich_L10n_Overrides' ) ? Uich_L10n_Overrides::attachment_of( (string) $tags->get_attribute( 'src' ), (string) $tags->get_attribute( 'class' ) ) : 0;
				if ( $att <= 0 ) {
					$out[] = array(
						'att'   => 0,
						'place' => '',
					);
					continue;
				}
				$n            = isset( $seen[ $att ] ) ? $seen[ $att ] : 0;
				$seen[ $att ] = $n + 1;
				$out[]        = array(
					'att'   => $att,
					'place' => self::place_key( $att, $n ),
				);
			}
			return $out;
		}

		/**
		 * The name of one place of an image (image_places()).
		 *
		 * @param int $att Attachment ID.
		 * @param int $n   Which time that image shows in the section, 0-based.
		 * @return string
		 */
		public static function place_key( $att, $n = 0 ) {
			return (int) $att . '-' . (int) $n;
		}


		/**
		 * What a person changed in a language, folded: a text edited in only some of
		 * its places keeps a value per heading (`t:{hash}~{ctx}`); a text edited the
		 * same way everywhere (or shown once) is stored once (`t:{hash}`).
		 *
		 * @param array<string,string> $shown  Units the editor opened with.
		 * @param array<string,string> $edited Units it saved.
		 * @return array{0:array<string,string>,1:array<string,string>} Shown and edited, folded.
		 */
		public static function fold( array $shown, array $edited ) {
			$groups = array();
			foreach ( $shown as $key => $value ) {
				if ( 0 === strpos( (string) $key, 't:' ) && false !== strpos( (string) $key, '~' ) ) {
					$groups[ Uich_L10n_Unit_Key::text_base( (string) $key ) ][] = (string) $key;
				}
			}
			foreach ( $groups as $base => $keys ) {
				$changed = array();
				foreach ( $keys as $key ) {
					if ( isset( $edited[ $key ] ) && $edited[ $key ] !== $shown[ $key ] ) {
						$changed[ $key ] = $edited[ $key ];
					}
				}
				$same = count( array_unique( $changed ) ) <= 1;
				if ( ! $changed || ( $same && count( $changed ) === count( $keys ) ) || 1 === count( $keys ) ) {
					// Shown once, edited nowhere, or edited alike in every place: the text's own value.
					$shown[ $base ] = $shown[ $keys[0] ];
					if ( $changed ) {
						$edited[ $base ] = (string) reset( $changed );
					} elseif ( isset( $edited[ $keys[0] ] ) ) {
						$edited[ $base ] = $edited[ $keys[0] ];
					}
					foreach ( $keys as $key ) {
						unset( $shown[ $key ], $edited[ $key ] );
					}
				}
			}
			// A heading-less text (no context) already carries its own key.
			return array( $shown, $edited );
		}

		/**
		 * Section keys of code elements met by units() since the last take_code_seen().
		 *
		 * @var string[]
		 */
		private static $code_seen = array();

		/**
		 * The code element keys units() met since the last call, and forget them.
		 *
		 * @return string[]
		 */
		public static function take_code_seen() {
			$out             = array_values( array_unique( array_filter( self::$code_seen, 'strlen' ) ) );
			self::$code_seen = array();
			return $out;
		}

		/**
		 * Whether a unit is a code element.
		 *
		 * @param array $unit A unit from read().
		 * @return bool
		 */
		private static function is_code( array $unit ) {
			return in_array( strtoupper( (string) $unit['tag'] ), array( 'CODE', 'KBD', 'SAMP' ), true );
		}

		/**
		 * A unit's values: '' => text, attr => value.
		 *
		 * @param array $unit A unit from read().
		 * @return array<string,string>
		 */
		public static function unit_values( array $unit ) {
			$out = array();
			// The text of a <code>, <kbd> or <samp> element is code: never a unit
			// (its title or aria-label still is).
			if ( $unit['text_ok'] && '' !== $unit['text'] && ! self::is_code( $unit ) ) {
				$out[''] = $unit['text'];
			}
			if ( $unit['attrs_ok'] ) {
				foreach ( $unit['attrs'] as $name => $value ) {
					$out[ $name ] = $value;
				}
			}
			return $out;
		}

		/**
		 * Canonical form of a stored value, so a value read back from written
		 * markup is byte-equal to the value that was written: text values have
		 * their text re-escaped and their tags bare; attribute values are
		 * decoded plain text.
		 *
		 * @param string $value Sanitised value.
		 * @param bool   $attr  An attribute value.
		 * @return string
		 */
		public static function canonical( $value, $attr = false ) {
			$value = (string) $value;
			if ( $attr ) {
				return Uich_L10n_Hash::normalize( html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			}
			$out = '';
			foreach ( self::tokens( $value ) as $tok ) {
				if ( 't' === $tok[0] ) {
					$out .= self::esc( html_entity_decode( $tok[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				} else {
					$out .= self::bare( $tok[0], $tok[1] );
				}
			}
			return trim( (string) preg_replace( '/[ \t\n\r\f]+/', ' ', $out ) );
		}

		/**
		 * Parse HTML into units.
		 *
		 * @param string $html HTML.
		 * @return array { ok: bool, units: array[], p: array (internal, for write()) }
		 */
		public static function read( $html ) {
			$none = array(
				'ok'    => false,
				'units' => array(),
				'p'     => null,
			);
			if ( '' === trim( (string) $html ) || ! class_exists( 'Uich_L10n_Keys' ) ) {
				return $none;
			}
			$analysis = Uich_L10n_Keys::analyze( $html );
			if ( empty( $analysis['complete'] ) ) {
				return $none;
			}
			$p = self::parse( $html );
			if ( null === $p ) {
				return $none;
			}

			$by_ord = array();
			foreach ( $p['elems'] as $idx => $el ) {
				$by_ord[ $el['ord'] ] = $idx;
			}
			list( $excluded, $holds ) = self::exclusions( $p );
			$p['excluded']            = $excluded;
			$units                    = array();
			foreach ( $analysis['units'] as $a ) {
				$idx  = isset( $by_ord[ $a['ord'] ] ) ? $by_ord[ $a['ord'] ] : -1;
				$unit = array(
					'ord'      => (int) $a['ord'],
					'tag'      => (string) $a['tag'],
					'key'      => ( $a['valid'] && is_string( $a['key'] ) ) ? strtolower( $a['key'] ) : '',
					'text'     => '',
					'text_ok'  => false,
					'attrs'    => array(),
					'attrs_ok' => false,
					'idx'      => $idx,
					'excluded' => $idx >= 0 && isset( $excluded[ $idx ] ),
					'mark'     => $idx >= 0 && isset( $p['elems'][ $idx ]['mark'] ) ? $p['elems'][ $idx ]['mark'] : array(),
				);
				if ( $unit['excluded'] ) {
					$units[] = $unit;
					continue;
				}
				if ( $idx >= 0 ) {
					$attrs = $p['elems'][ $idx ]['attrs'];
					if ( $attrs === $a['attrs'] ) {
						$unit['attrs']    = $attrs;
						$unit['attrs_ok'] = true;
					}
					if ( '' !== $a['text'] ) {
						// A marked element inside the text becomes a placeholder whose source
						// bytes are written back as they are; the rest is translated.
						$flow = self::flow( $p, $idx );
						if ( null !== $flow && $flow['marked'] === $a['text'] ) {
							$unit['text']       = $flow['value'];
							$unit['text_ok']    = '' !== $flow['value'];
							$p['flows'][ $idx ] = $flow;
						}
					}
				}
				$units[] = $unit;
			}

			return array(
				'ok'    => true,
				'units' => $units,
				'p'     => $p,
			);
		}

		/**
		 * Which elements are excluded from translation (marked themselves or
		 * inside a marked element), and which units' text holds a marked
		 * element (the element's opening tag belongs to that unit's flow).
		 * Parents always come before their children in the list.
		 *
		 * @param array $p Parse.
		 * @return array array( excluded: idx => true, holds: idx => true )
		 */
		private static function exclusions( array $p ) {
			$excluded = array();
			$holds    = array();
			foreach ( $p['elems'] as $idx => $el ) {
				$parent = (int) $el['parent'];
				if ( ! empty( $el['no'] ) || ( $parent >= 0 && isset( $excluded[ $parent ] ) ) ) {
					$excluded[ $idx ] = true;
				}
			}
			if ( $excluded ) {
				foreach ( $p['events'] as $i => $ev ) {
					if ( 'o' === $ev[0] && ! empty( $p['elems'][ $ev[4] ]['no'] ) && isset( $p['owners'][ $i ] ) && $p['owners'][ $i ] >= 0 ) {
						$holds[ $p['owners'][ $i ] ] = true;
					}
				}
			}
			return array( $excluded, $holds );
		}

		/**
		 * Whether the current opener is marked "do not translate".
		 *
		 * @param WP_HTML_Tag_Processor $cur Cursor on an opener.
		 * @return bool
		 */
		private static function marked_no( $cur ) {
			$translate = $cur->get_attribute( 'translate' );
			$class     = $cur->get_attribute( 'class' );
			if ( null === $translate && ( ! is_string( $class ) || false === stripos( $class, 'notranslate' ) ) ) {
				return false;
			}
			if ( ! class_exists( 'Uich_L10n_Exclusions' ) ) {
				return is_string( $translate ) && 'no' === strtolower( trim( $translate ) );
			}
			return Uich_L10n_Exclusions::element_excluded(
				array(
					'translate' => is_string( $translate ) ? $translate : '',
					'class'     => is_string( $class ) ? $class : '',
				)
			);
		}

		/**
		 * Apply a plan to HTML parsed by read().
		 *
		 * @param string $html   The HTML given to read().
		 * @param array  $parsed read() result.
		 * @param array  $plan   ord => array( '' => text value, attr => value ).
		 * @param bool   $strict Keep a unit whose tags do not line up (Custom HTML: its
		 *                       inline tags may carry behaviour) instead of writing it as plain text.
		 * @return string
		 */
		public static function write( $html, array $parsed, array $plan, $strict = false ) {
			if ( empty( $parsed['ok'] ) || ! $plan ) {
				return $html;
			}
			if ( $strict ) {
				self::$strict    = true;
				self::$kept      = array();
				self::$kept_ords = array();
				try {
					return self::write( $html, $parsed, $plan );
				} finally {
					self::$strict = false;
				}
			}
			$ords  = array();
			$p     = $parsed['p'];
			$edits = array();
			foreach ( $parsed['units'] as $unit ) {
				if ( ! isset( $plan[ $unit['ord'] ] ) || $unit['idx'] < 0 ) {
					continue;
				}
				$want = $plan[ $unit['ord'] ];
				$el   = $p['elems'][ $unit['idx'] ];

				$attrs = array();
				foreach ( $unit['attrs_ok'] ? $unit['attrs'] : array() as $name => $source ) {
					if ( isset( $want[ $name ] ) ) {
						$value = self::canonical( $want[ $name ], true );
						if ( '' !== $value && $value !== $source ) {
							$attrs[ $name ] = $value;
						}
					}
				}
				if ( $attrs ) {
					$token = substr( $html, $el['start'], $el['oend'] - $el['start'] );
					$next  = self::set_attributes( $token, $attrs, $unit['attrs'] );
					if ( $next !== $token ) {
						$edits[] = array( $el['start'], $el['oend'], 'raw', $next );
					}
				}

				if ( $unit['text_ok'] && isset( $want[''] ) && isset( $p['flows'][ $unit['idx'] ] ) ) {
					$value = self::canonical( $want[''] );
					if ( '' !== $value && $value !== $unit['text'] ) {
						$flow                  = $p['flows'][ $unit['idx'] ];
						$edits[]               = array( $flow['from'], $flow['to'], 'unit', $flow, $value );
						$ords[ $flow['from'] ] = (int) $unit['ord'];
					}
				}
			}
			if ( ! $edits ) {
				return $html;
			}
			usort(
				$edits,
				function ( $a, $b ) {
					return $a[0] === $b[0] ? $b[1] <=> $a[1] : $a[0] <=> $b[0];
				}
			);
			$out = self::emit( $html, 0, strlen( $html ), $edits );
			if ( self::$strict ) {
				foreach ( self::$kept as $from ) {
					if ( isset( $ords[ $from ] ) ) {
						self::$kept_ords[] = $ords[ $from ];
					}
				}
			}
			return $out;
		}

		/*
		 * ------------------------------------------------------------------
		 * Parse.
		 * ------------------------------------------------------------------
		 */

		/**
		 * Walk the token stream the way Uich_L10n_Keys::analyze() does, keeping
		 * byte offsets.
		 *
		 * @param string $html HTML.
		 * @return array|null { elems, events, owners, flows }
		 */
		private static function parse( $html ) {
			$k      = 'Uich_L10n_Keys';
			$cur    = new Uich_L10n_Html_Cursor( $html );
			$st     = array(
				'elems'  => array(),
				'events' => array(),
				'stack'  => array(),
				'open'   => array(),
			);
			$direct = array();
			$ord    = -1;
			$skip   = null;

			while ( $cur->next_token() ) {
				$span = $cur->span();
				if ( null === $span ) {
					return null;
				}
				$s    = $span[0];
				$e    = $span[0] + $span[1];
				$type = $cur->get_token_type();
				$top  = $st['stack'] ? $st['stack'][ count( $st['stack'] ) - 1 ] : -1;

				if ( null !== $skip ) {
					if ( '#tag' === $type ) {
						$tag = $cur->get_tag();
						if ( $cur->is_tag_closer() ) {
							if ( $tag === $skip['tag'] && 0 === --$skip['depth'] ) {
								$st['events'][] = array( $skip['kind'], $skip['parent'], $skip['start'], $e, $skip['name'] );
								$skip           = null;
							}
						} else {
							++$ord;
							$closes = $cur->has_self_closing_flag() && ( $skip['foreign'] || self::honours( $tag ) );
							if ( $tag === $skip['tag'] && ! $closes ) {
								++$skip['depth'];
							}
						}
					}
					continue;
				}

				if ( '#text' === $type ) {
					$text           = $cur->get_modifiable_text();
					$st['events'][] = array( 'x', $top, $s, $e, $text );
					if ( $top >= 0 && self::translatable( $text ) ) {
						$direct[ $top ] = true;
					}
					continue;
				}
				if ( '#tag' !== $type ) {
					$st['events'][] = array( 'f', $top, $s, $e, self::HOLE );
					continue;
				}

				$tag = $cur->get_tag();
				if ( $cur->is_tag_closer() ) {
					if ( ! self::close( $st, $tag, $s, $e ) ) {
						$st['events'][] = array( 'f', $top, $s, $e, self::HOLE );
					}
					continue;
				}

				++$ord;
				$self_closing = $cur->has_self_closing_flag() && self::honours( $tag );

				if ( isset( $k::NON_CONTENT[ $tag ] ) ) {
					$st['events'][] = array( 'f', $top, $s, $e, self::HOLE );
					continue;
				}

				self::imply_end( $st, $tag, $s );
				$parent = $st['stack'] ? $st['stack'][ count( $st['stack'] ) - 1 ] : -1;

				$skipped = isset( $k::SKIP_SUBTREE[ $tag ] ) || 0 === strpos( $tag, 'UICHEMY-' );
				$dynamic = 0 === strpos( $tag, 'UICHEMY:' );
				if ( $skipped || $dynamic ) {
					$kind = $dynamic ? 'd' : 'f';
					$name = $dynamic ? strtolower( $tag ) : self::HOLE;
					if ( $self_closing ) {
						$st['events'][] = array( $kind, $parent, $s, $e, $name );
					} else {
						$skip = array(
							'tag'     => $tag,
							'depth'   => 1,
							'start'   => $s,
							'parent'  => $parent,
							'kind'    => $kind,
							'name'    => $name,
							'foreign' => ( 'SVG' === $tag || 'MATH' === $tag ),
						);
					}
					continue;
				}

				if ( isset( $k::TEXT_BLOCKS[ $tag ] ) ) {
					$kind = $k::KIND_TEXT_BLOCK;
				} elseif ( isset( $k::INLINE[ $tag ] ) ) {
					$kind = $k::KIND_INLINE;
				} elseif ( isset( $k::STRUCTURE[ $tag ] ) ) {
					$kind = $k::KIND_STRUCTURE;
				} else {
					$kind = $k::KIND_GENERIC;
				}

				$idx                 = count( $st['elems'] );
				$st['elems'][ $idx ] = array(
					'tag'    => $tag,
					'parent' => $parent,
					'kind'   => $kind,
					'ord'    => $ord,
					'start'  => $s,
					'oend'   => $e,
					'cstart' => $e,
					'end'    => $e,
					'attrs'  => self::attributes( $cur, $tag ),
					'no'     => self::marked_no( $cur ),
					'mark'   => self::mark_tokens( $cur->get_attribute( self::MARK ) ),
				);
				$st['events'][]      = array( 'o', $parent, $s, $e, $idx );

				if ( isset( $k::VOID[ $tag ] ) || isset( $k::ATOMIC[ $tag ] ) || $self_closing ) {
					$st['events'][] = array( 'c', $parent, $e, $e, $idx );
					continue;
				}
				$st['stack'][]      = $idx;
				$st['open'][ $tag ] = isset( $st['open'][ $tag ] ) ? $st['open'][ $tag ] + 1 : 1;
			}

			if ( $cur->paused_at_incomplete_token() ) {
				return null;
			}
			$len = strlen( $html );
			while ( $st['stack'] ) {
				self::pop( $st, $len, $len );
			}

			// Owner of every event, as analyze() resolves it.
			$cache  = array();
			$owners = array();
			foreach ( $st['events'] as $i => $ev ) {
				$parent       = ( 'o' === $ev[0] || 'c' === $ev[0] ) ? $st['elems'][ $ev[4] ]['parent'] : $ev[1];
				$owners[ $i ] = self::resolve( $st['elems'], $direct, $cache, $parent );
			}

			return array(
				'elems'  => $st['elems'],
				'events' => $st['events'],
				'owners' => $owners,
				'flows'  => array(),
			);
		}

		/**
		 * The pieces of one text-owning element, its marked text (as analyze()
		 * builds it) and its canonical value.
		 *
		 * @param array $p   Parse.
		 * @param int   $idx Element index.
		 * @return array|null Null when the pieces do not tile the element.
		 */
		private static function flow( array $p, $idx ) {
			$k      = 'Uich_L10n_Keys';
			$el     = $p['elems'][ $idx ];
			$pieces = array();
			foreach ( $p['events'] as $i => $ev ) {
				if ( $p['owners'][ $i ] !== $idx ) {
					continue;
				}
				switch ( $ev[0] ) {
					case 'x':
						$pieces[] = array( 't', $ev[2], $ev[3], $ev[4] );
						break;
					case 'f':
						$pieces[] = array( 'a', $ev[2], $ev[3], self::HOLE, '' );
						break;
					case 'd':
						$pieces[] = array( 'a', $ev[2], $ev[3], self::HOLE, '<' . $ev[4] . '/>' );
						break;
					case 'o':
					case 'c':
						$child = $p['elems'][ $ev[4] ];
						if ( $k::KIND_INLINE === $child['kind'] ) {
							$pieces[] = array( $ev[0], $ev[2], $ev[3], strtolower( $child['tag'] ), $ev[4] );
						} elseif ( 'o' === $ev[0] ) {
							$name     = isset( self::ATOMS[ $child['tag'] ] ) ? self::ATOMS[ $child['tag'] ] : self::HOLE;
							$pieces[] = array( 'a', $child['start'], $child['end'], $name, '' );
						}
						break;
				}
			}

			// The pieces must cover the element's content exactly.
			$pos = $el['oend'];
			foreach ( $pieces as $piece ) {
				if ( $piece[1] !== $pos ) {
					return null;
				}
				$pos = $piece[2];
			}
			if ( $pos !== $el['cstart'] ) {
				return null;
			}

			$marked = '';
			foreach ( $pieces as $piece ) {
				if ( 't' === $piece[0] ) {
					$marked .= $piece[3];
				} elseif ( 'o' === $piece[0] ) {
					$marked .= '<' . $piece[3] . '>';
				} elseif ( 'c' === $piece[0] ) {
					$marked .= '</' . $piece[3] . '>';
				} else {
					$marked .= $piece[4];
				}
			}

			// A marked ("do not translate") inline element and everything in it is one
			// placeholder: its source bytes come back exactly, the rest of the text is
			// the unit. An element that does not close inside the unit keeps
			// the whole unit in the source's words, as before.
			if ( ! empty( $p['excluded'] ) ) {
				$collapsed = array();
				$open      = -1;
				$atom      = null;
				foreach ( $pieces as $piece ) {
					if ( $open >= 0 ) {
						if ( 'c' === $piece[0] && $piece[4] === $open ) {
							$atom[2]     = $piece[2];
							$collapsed[] = $atom;
							$open        = -1;
						}
						continue;
					}
					if ( 'o' === $piece[0] && isset( $p['excluded'][ $piece[4] ] ) ) {
						$open = (int) $piece[4];
						$atom = array( 'a', $piece[1], $piece[2], self::HOLE, '' );
						continue;
					}
					$collapsed[] = $piece;
				}
				if ( $open >= 0 ) {
					return null;
				}
				$pieces = $collapsed;
			}

			// Edge pieces stay where they are: whitespace, placeholders (not dynamic
			// tags, which are words), and inline tags wrapping the whole unit.
			$i = 0;
			$j = count( $pieces ) - 1;
			while ( true ) {
				while ( $i <= $j && self::is_edge( $pieces[ $i ] ) ) {
					++$i;
				}
				while ( $j >= $i && self::is_edge( $pieces[ $j ] ) ) {
					--$j;
				}
				if ( $i < $j && 'o' === $pieces[ $i ][0] && 'c' === $pieces[ $j ][0] && $pieces[ $i ][4] === $pieces[ $j ][4] ) {
					++$i;
					--$j;
					continue;
				}
				break;
			}
			if ( $i > $j ) {
				return array(
					'marked' => Uich_L10n_Hash::normalize( $marked ),
					'value'  => '',
				);
			}
			$core  = array_slice( $pieces, $i, $j - $i + 1 );
			$value = '';
			foreach ( $core as $piece ) {
				$value .= 't' === $piece[0] ? self::esc( $piece[3] ) : self::bare( $piece[0], $piece[3] );
			}

			return array(
				'marked' => Uich_L10n_Hash::normalize( $marked ),
				'value'  => trim( (string) preg_replace( '/[ \t\n\r\f]+/', ' ', $value ) ),
				'from'   => $core[0][1],
				'to'     => $core[ count( $core ) - 1 ][2],
				'pieces' => $core,
			);
		}

		/**
		 * Whether a piece sits outside the value when it is at an edge.
		 *
		 * @param array $piece Piece.
		 * @return bool
		 */
		private static function is_edge( array $piece ) {
			if ( 'a' === $piece[0] ) {
				return '' === $piece[4];
			}
			return 't' === $piece[0] && '' === trim( $piece[3], " \t\n\r\f" );
		}

		/**
		 * Implied end tags before an opener (Uich_L10n_Keys::imply_end()).
		 *
		 * @param array  $st  Parse state (by reference).
		 * @param string $tag Upper-case tag.
		 * @param int    $at  Byte offset of the opener.
		 * @return void
		 */
		private static function imply_end( array &$st, $tag, $at ) {
			$k = 'Uich_L10n_Keys';
			if ( isset( $k::HEADINGS[ $tag ] ) && $st['stack'] && isset( $k::HEADINGS[ $st['elems'][ $st['stack'][ count( $st['stack'] ) - 1 ] ]['tag'] ] ) ) {
				self::pop( $st, $at, $at );
			}
			if ( ! empty( $st['open']['P'] ) && isset( $k::CLOSES_P[ $tag ] ) ) {
				self::close_in_scope( $st, array( 'P' => true ), $k::BUTTON_SCOPE, $at );
			}
			if ( isset( $k::IMPLIED_END[ $tag ] ) ) {
				foreach ( $k::IMPLIED_END[ $tag ][0] as $target => $unused ) {
					if ( ! empty( $st['open'][ $target ] ) ) {
						self::close_in_scope( $st, $k::IMPLIED_END[ $tag ][0], $k::IMPLIED_END[ $tag ][1], $at );
						break;
					}
				}
			}
		}

		/**
		 * Pop through the nearest open target unless a boundary comes first.
		 *
		 * @param array $st         Parse state (by reference).
		 * @param array $targets    Tags to close.
		 * @param array $boundaries Tags that stop the search.
		 * @param int   $at         Byte offset.
		 * @return void
		 */
		private static function close_in_scope( array &$st, array $targets, array $boundaries, $at ) {
			for ( $i = count( $st['stack'] ) - 1; $i >= 0; $i-- ) {
				$tag = $st['elems'][ $st['stack'][ $i ] ]['tag'];
				if ( isset( $targets[ $tag ] ) ) {
					while ( count( $st['stack'] ) > $i ) { // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- pop() shrinks the stack each pass.
						self::pop( $st, $at, $at );
					}
					return;
				}
				if ( isset( $boundaries[ $tag ] ) ) {
					return;
				}
			}
		}

		/**
		 * A closing tag: pop through its open element.
		 *
		 * @param array  $st  Parse state (by reference).
		 * @param string $tag Upper-case tag.
		 * @param int    $s   Closer start.
		 * @param int    $e   Closer end.
		 * @return bool Whether an open element matched.
		 */
		private static function close( array &$st, $tag, $s, $e ) {
			for ( $i = count( $st['stack'] ) - 1; $i >= 0; $i-- ) {
				if ( $st['elems'][ $st['stack'][ $i ] ]['tag'] === $tag ) {
					while ( count( $st['stack'] ) > $i + 1 ) { // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- pop() shrinks the stack each pass.
						self::pop( $st, $s, $s );
					}
					self::pop( $st, $s, $e );
					return true;
				}
			}
			return false;
		}

		/**
		 * Pop one element.
		 *
		 * @param array $st     Parse state (by reference).
		 * @param int   $cstart Where its content ends.
		 * @param int   $end    Where the element ends.
		 * @return void
		 */
		private static function pop( array &$st, $cstart, $end ) {
			$idx = array_pop( $st['stack'] );
			--$st['open'][ $st['elems'][ $idx ]['tag'] ];
			$st['elems'][ $idx ]['cstart'] = $cstart;
			$st['elems'][ $idx ]['end']    = $end;
			$st['events'][]                = array( 'c', $st['elems'][ $idx ]['parent'], $cstart, $end, $idx );
		}

		/**
		 * Which element owns content under $parent (Uich_L10n_Keys::resolve()).
		 *
		 * @param array $elems  Elements.
		 * @param array $direct Elements with translatable text of their own.
		 * @param array $cache  Memo (by reference).
		 * @param int   $parent Parent index or -1.
		 * @return int
		 */
		private static function resolve( array $elems, array $direct, array &$cache, $parent ) {
			if ( isset( $cache[ $parent ] ) ) {
				return $cache[ $parent ];
			}
			$k     = 'Uich_L10n_Keys';
			$owner = -1;
			$top   = -1;
			for ( $x = $parent; $x >= 0; $x = $elems[ $x ]['parent'] ) {
				$kind = $elems[ $x ]['kind'];
				if ( $k::KIND_TEXT_BLOCK === $kind ) {
					$owner = $x;
					break;
				}
				if ( $k::KIND_INLINE === $kind ) {
					$top = $x;
					continue;
				}
				$owner = ( $k::KIND_GENERIC === $kind && isset( $direct[ $x ] ) ) ? $x : $top;
				break;
			}
			if ( $x < 0 ) {
				$owner = $top;
			}
			$cache[ $parent ] = $owner;
			return $owner;
		}

		/**
		 * Translatable attribute values of the current opener, as analyze() reads them.
		 *
		 * @param WP_HTML_Tag_Processor $cur Cursor on an opener.
		 * @param string                $tag Upper-case tag.
		 * @return array<string,string>
		 */
		private static function attributes( $cur, $tag ) {
			$k     = 'Uich_L10n_Keys';
			$names = $cur->get_attribute_names_with_prefix( '' );
			$out   = array();
			if ( ! $names ) {
				return $out;
			}
			$names = array_flip( $names );
			$want  = $k::ATTRIBUTES;
			if ( 'INPUT' === $tag && isset( $names['value'] ) ) {
				$type = $cur->get_attribute( 'type' );
				if ( is_string( $type ) && isset( $k::INPUT_VALUE_TYPES[ strtolower( trim( $type ) ) ] ) ) {
					$want[] = 'value';
				}
			}
			foreach ( $want as $name ) {
				if ( ! isset( $names[ $name ] ) ) {
					continue;
				}
				$value = $cur->get_attribute( $name );
				if ( is_string( $value ) && self::translatable( $value ) ) {
					$out[ $name ] = Uich_L10n_Hash::normalize( $value );
				}
			}
			return $out;
		}

		/**
		 * An editor marker's tokens: attr ('' for the text) => "h12[~c8]".
		 *
		 * @param mixed $value Marker attribute value.
		 * @return array<string,string>
		 */
		private static function mark_tokens( $value ) {
			$out = array();
			if ( ! is_string( $value ) || '' === $value ) {
				return $out;
			}
			foreach ( preg_split( '/\s+/', trim( $value ) ) as $token ) {
				if ( preg_match( '/^(?:([a-z-]+)=)?([0-9a-f]{12}(?:~[0-9a-f]{8})?)$/D', $token, $m ) ) {
					$out[ (string) $m[1] ] = $m[2];
				}
			}
			return $out;
		}

		/**
		 * Whether text holds a letter or digit outside Twig (analyze() rule).
		 *
		 * @param string $text Decoded text.
		 * @return bool
		 */
		/**
		 * Whether a unit value holds a letter in any script once its tags, Twig and entities are
		 * left out ("$12.99", "2024", "<span>$</span>60.00" do not).
		 *
		 * @param string $value Unit value.
		 * @return bool
		 */
		public static function has_letter( $value ) {
			$text = (string) $value;
			if ( false !== strpos( $text, '{' ) ) {
				$text = Uich_L10n_Text::replace( '/' . self::TWIG . '/s', ' ', $text );
			}
			$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$hit  = preg_match( '/\p{L}/u', $text );
			return 1 === ( false === $hit ? preg_match( '/[A-Za-z]/', $text ) : $hit );
		}

		private static function translatable( $text ) {
			if ( false !== strpos( $text, '{' ) ) {
				$text = Uich_L10n_Text::replace( '/' . self::TWIG . '/s', '', $text );
			}
			// A letter, in any script: a number alone, a price ("$60.00"), a counter ("1,200+") or a
			// date in figures is the same in every language and is never a text to translate.
			if ( false !== strpbrk( $text, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ' ) ) {
				return true;
			}
			if ( ! preg_match( '/[\x80-\xFF]/', $text ) ) {
				return false;
			}
			$match = preg_match( '/\p{L}/u', $text );
			return 1 === ( false === $match ? preg_match( '/[A-Za-z]/', $text ) : $match );
		}

		/**
		 * Whether "<x />" closes this element (analyze() rule).
		 *
		 * @param string $tag Upper-case tag.
		 * @return bool
		 */
		private static function honours( $tag ) {
			return 'SVG' === $tag || 'MATH' === $tag || 0 === strpos( $tag, 'UICHEMY-' ) || false !== strpos( $tag, ':' );
		}

		/*
		 * ------------------------------------------------------------------
		 * Write.
		 * ------------------------------------------------------------------
		 */

		/**
		 * Emit $html[from, to) with the edits inside it applied.
		 *
		 * @param string $html  HTML.
		 * @param int    $from  Start.
		 * @param int    $to    End.
		 * @param array  $edits Sorted edits.
		 * @return string
		 */
		private static function emit( $html, $from, $to, array $edits ) {
			$out = '';
			$pos = $from;
			foreach ( $edits as $edit ) {
				if ( $edit[0] < $pos || $edit[1] > $to ) {
					continue;
				}
				$out .= substr( $html, $pos, $edit[0] - $pos );
				$out .= 'raw' === $edit[2] ? $edit[3] : self::rebuild( $html, $edit[3], $edit[4], $edits );
				$pos  = $edit[1];
			}
			return $out . substr( $html, $pos, $to - $pos );
		}

		/**
		 * The new bytes of one unit's core range.
		 *
		 * @param string $html  HTML.
		 * @param array  $flow  The unit's flow (from flow()).
		 * @param string $value Canonical translated value.
		 * @param array  $edits Every edit (nested ones apply inside source pieces).
		 * @return string
		 */
		private static function rebuild( $html, array $flow, $value, array $edits ) {
			$pieces = $flow['pieces'];
			// Edits strictly inside this unit (never this unit's own edit).
			$edits = array_values(
				array_filter(
					$edits,
					function ( $edit ) use ( $flow ) {
						return ! ( 'unit' === $edit[2] && $edit[0] === $flow['from'] && $edit[1] === $flow['to'] );
					}
				)
			);
			$piece = function ( $p ) use ( $html, $edits ) {
				return self::emit( $html, $p[1], $p[2], $edits );
			};
			$keep  = self::emit( $html, $flow['from'], $flow['to'], $edits );

			$lead = '';
			$tail = '';
			if ( 't' === $pieces[0][0] ) {
				$raw  = substr( $html, $pieces[0][1], $pieces[0][2] - $pieces[0][1] );
				$lead = substr( $raw, 0, strlen( $raw ) - strlen( ltrim( $raw, " \t\n\r\f" ) ) );
			}
			$last = $pieces[ count( $pieces ) - 1 ];
			if ( 't' === $last[0] ) {
				$raw  = substr( $html, $last[1], $last[2] - $last[1] );
				$tail = substr( $raw, strlen( rtrim( $raw, " \t\n\r\f" ) ) );
			}

			// Protected spans of the source, with their exact bytes.
			$source = '';
			foreach ( $pieces as $p ) {
				if ( 't' === $p[0] ) {
					$source .= substr( $html, $p[1], $p[2] - $p[1] ) . "\x1e";
				}
			}
			$spans = self::spans( $source, true );

			$tokens = self::tokens( $value );
			$queues = array();
			foreach ( $pieces as $p ) {
				if ( 't' !== $p[0] ) {
					$queues[ $p[0] . ':' . $p[3] ][] = $p;
				}
			}
			$need = array();
			foreach ( $tokens as $tok ) {
				if ( 't' !== $tok[0] ) {
					$need[ $tok[0] . ':' . $tok[1] ] = isset( $need[ $tok[0] . ':' . $tok[1] ] ) ? $need[ $tok[0] . ':' . $tok[1] ] + 1 : 1;
				}
			}
			$have = array_map( 'count', $queues );
			ksort( $need );
			ksort( $have );

			$text = '';
			foreach ( $tokens as $tok ) {
				$text .= 't' === $tok[0] ? $tok[1] . "\x1e" : '';
			}
			if ( ! self::same_spans( $spans, self::spans( $text, false ) ) ) {
				return $keep;
			}

			if ( ( $need !== $have || ! self::nested( $tokens ) ) && self::$strict ) {
				self::$kept[] = (int) $flow['from'];
				return $keep;
			}
			if ( $need !== $have || ! self::nested( $tokens ) ) {
				// Plain text for this unit: placeholders kept, inline tags dropped.
				$plain = self::canonical( Uich_L10n_Text::plain( $value ) );
				$out   = '';
				$after = '';
				$seen  = false;
				foreach ( $pieces as $p ) {
					if ( 't' === $p[0] ) {
						$seen = true;
					} elseif ( 'a' === $p[0] ) {
						if ( $seen ) {
							$after .= $piece( $p );
						} else {
							$out .= $piece( $p );
						}
					}
				}
				return $out . $lead . self::restore( $plain, $spans ) . $tail . $after;
			}

			$out = $lead;
			foreach ( $tokens as $tok ) {
				if ( 't' === $tok[0] ) {
					$out .= self::restore( $tok[1], $spans );
					continue;
				}
				$p    = array_shift( $queues[ $tok[0] . ':' . $tok[1] ] );
				$out .= ( 'c' === $tok[0] && $p[1] === $p[2] ) ? '</' . $tok[1] . '>' : $piece( $p );
			}
			return $out . $tail;
		}

		/**
		 * Tokens of a value: array( 't', text ) | array( 'o'|'c'|'a', name ).
		 *
		 * @param string $value Value.
		 * @return array[]
		 */
		private static function tokens( $value ) {
			$out    = array();
			$offset = 0;
			if ( preg_match_all( Uich_L10n_Text::TAG, $value, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
				foreach ( $matches as $m ) {
					if ( $m[0][1] > $offset ) {
						$out[] = array( 't', substr( $value, $offset, $m[0][1] - $offset ) );
					}
					$offset = $m[0][1] + strlen( $m[0][0] );
					$name   = strtolower( $m[2][0] );
					$atom   = in_array( $name, array( 'br', 'img', self::HOLE ), true );
					if ( '/' === $m[1][0] ) {
						if ( ! $atom ) {
							$out[] = array( 'c', $name );
						}
					} else {
						$out[] = array( ( $atom || '/' === $m[3][0] ) ? 'a' : 'o', $name );
					}
				}
			}
			if ( $offset < strlen( $value ) ) {
				$out[] = array( 't', substr( $value, $offset ) );
			}
			return $out;
		}

		/**
		 * Whether open/close tokens nest.
		 *
		 * @param array $tokens Tokens.
		 * @return bool
		 */
		private static function nested( array $tokens ) {
			$stack = array();
			foreach ( $tokens as $tok ) {
				if ( 'o' === $tok[0] ) {
					$stack[] = $tok[1];
				} elseif ( 'c' === $tok[0] && ( ! $stack || array_pop( $stack ) !== $tok[1] ) ) {
					return false;
				}
			}
			return ! $stack;
		}

		/**
		 * A bare tag.
		 *
		 * @param string $type o | c | a.
		 * @param string $name Name.
		 * @return string
		 */
		private static function bare( $type, $name ) {
			if ( 'c' === $type ) {
				return '</' . $name . '>';
			}
			return 'a' === $type ? '<' . $name . '/>' : '<' . $name . '>';
		}

		/**
		 * Escape decoded text for a value.
		 *
		 * @param string $text Decoded text.
		 * @return string
		 */
		private static function esc( $text ) {
			return htmlspecialchars( $text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8', true );
		}

		/**
		 * Whether a value carries exactly the protected spans of its source:
		 * Twig (`{{ }}`, `{% %}`, `{# #}`) and registered shortcode tags, the
		 * same multiset with Twig blocks in the same order. Works on plain text
		 * (fields, attributes, options) and on escaped inline values alike, and
		 * never reads the current user.
		 *
		 * @param string $value  Proposed value.
		 * @param string $source Source value.
		 * @return bool
		 */
		public static function same_protected_spans( $value, $source ) {
			return self::same_spans( self::spans( (string) $source, false ), self::spans( (string) $value, false ) );
		}

		/**
		 * The design of a section: everything in it except the text a
		 * translation changes. raw_html is reduced to its tags (names, every
		 * attribute but the translatable ones and `data-uich-t`, sorted),
		 * comments, script/style bodies and the Twig spans of its text; raw_css
		 * and raw_js are taken whole. Page-level code (`page_custom_code_*`,
		 * which carries the SEO tags per language) and editor-only settings are
		 * not part of it. Two sections with the same shape differ in unit text
		 * only.
		 *
		 * @param array $settings Section settings.
		 * @return string md5.
		 */
		public static function shape( array $settings ) {
			$html  = isset( $settings['raw_html'] ) && is_string( $settings['raw_html'] ) ? $settings['raw_html'] : '';
			$parts = array(
				self::markup_shape( $html ),
				isset( $settings['raw_css'] ) && is_scalar( $settings['raw_css'] ) ? (string) $settings['raw_css'] : '',
				isset( $settings['raw_js'] ) && is_scalar( $settings['raw_js'] ) ? (string) $settings['raw_js'] : '',
			);
			return md5( implode( "\x1f", $parts ) );
		}

		/**
		 * The `raw_html` without its translatable text (see shape()).
		 *
		 * @param string $html HTML.
		 * @return string
		 */
		private static function markup_shape( $html ) {
			if ( '' === $html ) {
				return '';
			}
			$skip_attr                         = array_fill_keys( Uich_L10n_Keys::ATTRIBUTES, true );
			$skip_attr[ Uich_L10n_Keys::ATTR ] = true;
			$out                               = '';
			$p                                 = new WP_HTML_Tag_Processor( $html );
			while ( $p->next_token() ) {
				$type = $p->get_token_type();
				if ( '#tag' === $type ) {
					$tag = (string) $p->get_tag();
					if ( $p->is_tag_closer() ) {
						$out .= '</' . $tag . '>';
						continue;
					}
					$names = (array) $p->get_attribute_names_with_prefix( '' );
					sort( $names );
					$button = 'INPUT' === $tag && isset( Uich_L10n_Keys::INPUT_VALUE_TYPES[ strtolower( (string) $p->get_attribute( 'type' ) ) ] );
					$out   .= '<' . $tag;
					foreach ( $names as $name ) {
						if ( isset( $skip_attr[ $name ] ) || ( $button && 'value' === $name ) ) {
							continue;
						}
						$value = $p->get_attribute( $name );
						$out  .= ' ' . $name . ( true === $value ? '' : '="' . (string) $value . '"' );
					}
					$out .= '>';
					if ( in_array( $tag, array( 'SCRIPT', 'STYLE' ), true ) ) {
						$out .= (string) $p->get_modifiable_text();
					}
				} elseif ( '#text' === $type ) {
					if ( preg_match_all( '/' . self::TWIG . '/s', (string) $p->get_modifiable_text(), $m ) ) {
						$out .= implode( '', $m[0] );
					}
				} elseif ( '#comment' === $type || '#funky-comment' === $type ) {
					$out .= '<!--' . (string) $p->get_modifiable_text() . '-->';
				}
			}
			if ( $p->paused_at_incomplete_token() ) {
				// Unreadable tail: any change to it counts as a change of design.
				$out .= "\x00" . md5( $html );
			}
			return $out;
		}

		/**
		 * The protected-span pattern: Twig, plus registered shortcode tags.
		 *
		 * @return string
		 */
		private static function span_pattern() {
			global $shortcode_tags;
			$pattern = self::TWIG;
			if ( ! empty( $shortcode_tags ) && is_array( $shortcode_tags ) ) {
				$pattern .= '|\[\/?(?:' . implode( '|', array_map( 'preg_quote', array_keys( $shortcode_tags ) ) ) . ')(?=[\s\]\/])[^\]]*\]';
			}
			return '/' . $pattern . '/s';
		}

		/**
		 * Protected spans in escaped text: list of array( key, bytes ).
		 *
		 * @param string $text Escaped text (runs joined by \x1e).
		 * @param bool   $raw  Keep the bytes (source side).
		 * @return array[]
		 */
		private static function spans( $text, $raw ) {
			$out = array();
			if ( false === strpos( $text, '{' ) && false === strpos( $text, '[' ) ) {
				return $out;
			}
			if ( preg_match_all( self::span_pattern(), $text, $matches ) ) {
				foreach ( $matches[0] as $bytes ) {
					$out[] = array( Uich_L10n_Hash::normalize( html_entity_decode( $bytes, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ), $raw ? $bytes : '' );
				}
			}
			return $out;
		}

		/**
		 * Same spans: equal as a multiset, and Twig blocks ({% %}) in the same order.
		 *
		 * @param array $a Source spans.
		 * @param array $b Value spans.
		 * @return bool
		 */
		private static function same_spans( array $a, array $b ) {
			$ka     = array_column( $a, 0 );
			$kb     = array_column( $b, 0 );
			$blocks = function ( $keys ) {
				return array_values(
					array_filter(
						$keys,
						function ( $k ) {
							return 0 === strpos( $k, '{%' );
						}
					)
				);
			};
			if ( $blocks( $ka ) !== $blocks( $kb ) ) {
				return false;
			}
			sort( $ka );
			sort( $kb );
			return $ka === $kb;
		}

		/**
		 * Put the source bytes of every protected span back into escaped text.
		 *
		 * @param string $text  Escaped text.
		 * @param array  $spans Source spans.
		 * @return string
		 */
		private static function restore( $text, array $spans ) {
			if ( ! $spans ) {
				return $text;
			}
			$pool = array();
			foreach ( $spans as $span ) {
				$pool[ $span[0] ][] = $span[1];
			}
			return Uich_L10n_Text::replace_callback(
				self::span_pattern(),
				function ( $m ) use ( &$pool ) {
					$key = Uich_L10n_Hash::normalize( html_entity_decode( $m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
					return empty( $pool[ $key ] ) ? $m[0] : array_shift( $pool[ $key ] );
				},
				$text
			);
		}

		/**
		 * Replace attribute values inside one opening tag, every other byte kept.
		 * An attribute whose stored value cannot be found exactly is left alone.
		 *
		 * @param string $token  Opening tag bytes.
		 * @param array  $values name => plain value.
		 * @param array  $source name => normalised source value.
		 * @return string
		 */
		private static function set_attributes( $token, array $values, array $source ) {
			if ( ! preg_match( '/^<[^\s\/>]+/', $token, $m ) ) {
				return $token;
			}
			$found = array();
			$pos   = strlen( $m[0] );
			$len   = strlen( $token );
			while ( $pos < $len && preg_match( '/\G[\s\/]*([^\s\/>=][^\s\/>=]*)(?:\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+))?/', $token, $a, PREG_OFFSET_CAPTURE, $pos ) && '' !== $a[0][0] ) {
				$name = strtolower( $a[1][0] );
				if ( ! isset( $found[ $name ] ) && isset( $a[2] ) && $a[2][1] >= 0 ) {
					$found[ $name ] = array( $a[2][1], strlen( $a[2][0] ), $a[2][0] );
				}
				$pos = $a[0][1] + strlen( $a[0][0] );
			}

			$edits = array();
			foreach ( $values as $name => $value ) {
				if ( ! isset( $found[ $name ], $source[ $name ] ) ) {
					continue;
				}
				list( $at, $length, $quoted ) = $found[ $name ];
				$quote                        = ( '"' === $quoted[0] || "'" === $quoted[0] ) ? $quoted[0] : '"';
				$inner                        = $quote === $quoted[0] ? substr( $quoted, 1, -1 ) : $quoted;
				if ( Uich_L10n_Hash::normalize( html_entity_decode( $inner, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) !== $source[ $name ] ) {
					continue;
				}
				$spans = self::spans( $inner . "\x1e", true );
				if ( ! self::same_spans( $spans, self::spans( $value, false ) ) ) {
					continue;
				}
				$escaped = str_replace( array( '&', '<', '>', $quote ), array( '&amp;', '&lt;', '&gt;', '"' === $quote ? '&quot;' : '&#039;' ), $value );
				if ( $spans ) {
					// Put the source bytes of each span back (they were escaped above).
					$pool = array();
					foreach ( $spans as $span ) {
						$pool[ $span[0] ][] = $span[1];
					}
					$escaped = Uich_L10n_Text::replace_callback(
						self::span_pattern(),
						function ( $mm ) use ( &$pool ) {
							$key = Uich_L10n_Hash::normalize( html_entity_decode( $mm[0], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
							return empty( $pool[ $key ] ) ? $mm[0] : array_shift( $pool[ $key ] );
						},
						$escaped
					);
				}
				$edits[ $at ] = array( $length, $quote . $escaped . $quote );
			}
			krsort( $edits );
			foreach ( $edits as $at => $edit ) {
				$token = substr_replace( $token, $edit[1], $at, $edit[0] );
			}
			return $token;
		}
	}
}
