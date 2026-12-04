<?php
/**
 * UiChemy Multilingual: units of non-Composer block content.
 *
 * `blk:n` / `blk:n@attr`: n is the 0-based index of a unit (as
 * Uich_L10n_Keys::analyze() finds units) across the text blocks of a post, in
 * document order. Composer blocks are skipped (their sections have `sec:` keys).
 * Classic content is one freeform block, read after wpautop() so its
 * paragraphs are units.
 *
 * The blocks read since the merge branch (EXTRA: Custom HTML, media and file
 * captions) count their units apart, as `blk:x{n}`, so the keys of content
 * translated before keep their positions.
 *
 * (Blocks once carried a block key, `metadata.uichT`; none is written any more.) A block that carries one names
 * its units by that key instead: `blk:{key}.{i}[@attr]`, i counting the units of
 * that block only. Adding, moving or deleting other blocks never changes them. The
 * position counters still count every unit, so the blocks without a key (classic
 * content, content saved before the keys) keep their `blk:n` numbers.
 *
 * Only the HTML of the listed core blocks changes, and only through
 * Uich_L10n_Section_Units, so block comments and attributes stay as they are.
 *
 * Exclusions: a block marked "do not translate" (class
 * `notranslate` in Advanced > Additional CSS class(es), or `translate="no"`
 * on its first tag) and every block inside it give no unit and are never
 * written; elements marked inside a block's HTML are handled by
 * Uich_L10n_Section_Units. Their units still count, so the numbers of the
 * other blocks never shift.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Block_Units' ) ) {

	/**
	 * Block units: read and apply.
	 */
	class Uich_L10n_Block_Units {

		/**
		 * Blocks whose HTML holds their text ('' = classic / freeform content).
		 */
		const BLOCKS = array(
			''               => true,
			'core/paragraph' => true,
			'core/heading'   => true,
			'core/list'      => true,
			'core/list-item' => true,
			'core/quote'     => true,
			'core/pullquote' => true,
			'core/button'    => true,
			'core/image'     => true,
			'core/table'     => true,
			'core/verse'     => true,
			'core/details'   => true,
		);

		/**
		 * Blocks read since the merge branch; their units are `blk:x{n}`.
		 * Scripts, styles and SVG in Custom HTML are never units (Section_Units),
		 * nor is a text that is only an address (an embed's URL) or has no letter
		 * (a counter, a price). Preformatted text is not read: `<pre>` is code to
		 * the key rules. Embeds saved before WordPress 5.6 are `core-embed/*`.
		 */
		const EXTRA = array(
			'core/html'    => true,
			'core/gallery' => true,
			'core/video'   => true,
			'core/audio'   => true,
			'core/embed'   => true,
			'core/file'    => true,
			// WordPress 6.9+ accordion: the question (the answer is the panel's own blocks).
			'core/accordion-heading' => true,
		);

		/**
		 * Keys the last apply() kept in the source's words (Custom HTML whose
		 * translation did not keep its inline tags).
		 *
		 * @var string[]
		 */
		private static $kept = array();

		/**
		 * Keys the last apply() kept in the source's words.
		 *
		 * @return string[]
		 */
		public static function kept() {
			return self::$kept;
		}

		/**
		 * Units of post content: key => canonical value.
		 *
		 * @param string $content    post_content.
		 * @param bool   $positional Name every unit by its position (`blk:n`), block keys aside:
		 *                           to pair two contents of the same structure, such as a page and
		 *                           an old per-language copy of it (their block keys differ).
		 * @return array<string,string>
		 */
		public static function units( $content, $positional = false ) {
			// Stored by their words; a caller pairing two contents of one structure wants places.
			return $positional ? self::units_at( $content, true ) : Uich_L10n_Unit_Key::by_words( self::units_at( $content ) );
		}

		/**
		 * Units of post content by place: `blk:{n}` / `blk:{key}.{i}` => canonical value.
		 *
		 * @param string $content    post_content.
		 * @param bool   $positional Every unit by its position (`blk:n`), block keys aside.
		 * @return array<string,string>
		 */
		public static function units_at( $content, $positional = false ) {
			$out = array();
			$n   = array(
				''  => 0,
				'x' => 0,
			);
			self::walk(
				parse_blocks( (string) $content ),
				$n,
				function ( $parsed, $first, $html, $set, $name, $local, $bkey ) use ( &$out, $positional ) {
					$bkey = $positional ? '' : $bkey;
					foreach ( $parsed['units'] as $i => $unit ) {
						foreach ( Uich_L10n_Section_Units::unit_values( $unit ) as $attr => $value ) {
							if ( ( 'x' === $set || 'a' === $set ) && ( self::is_address( (string) $value ) || ! self::has_letter( (string) $value ) ) ) {
								continue; // Its index stays taken, so the next units keep theirs.
							}
							if ( self::only_code( (string) $value ) || ! Uich_L10n_Section_Units::has_letter( (string) $value ) ) {
								continue; // Only a shortcode or Twig, or no letter (a price, a number): nothing to translate; its index stays taken.
							}
							$key = '' !== $bkey
								? Uich_L10n_Unit_Key::keyed_block( $bkey, $local + $i, (string) $attr )
								: Uich_L10n_Unit_Key::block( $first + $i, (string) $attr, $set );
							if ( '' !== $key ) {
								$out[ $key ] = $value;
							}
						}
					}
					return null;
				}
			);
			return $out;
		}

		/**
		 * Write block-unit translations into post content. Content without a
		 * change is returned byte for byte.
		 *
		 * @param string               $content post_content.
		 * @param array<string,string> $values  key => value (only blk:* keys are read).
		 * @return string
		 */
		public static function apply( $content, array $values ) {
			if ( ! $values ) {
				return (string) $content;
			}
			$plan = Uich_L10n_Unit_Key::to_places( self::units_at( (string) $content ), $values, array( 'blk' ) );
			return $plan ? self::apply_at( (string) $content, $plan ) : (string) $content;
		}

		/**
		 * Write block-unit translations given by place (`blk:` keys) into post content.
		 *
		 * @param string               $content post_content.
		 * @param array<string,string> $values  key => value (only blk:* keys are read).
		 * @return string
		 */
		public static function apply_at( $content, array $values ) {
			$content    = (string) $content;
			$wanted     = array();
			$keyed      = array();
			self::$kept = array();
			foreach ( $values as $key => $value ) {
				$parsed = Uich_L10n_Unit_Key::parse( (string) $key );
				if ( $parsed && 'blk' === $parsed['kind'] ) {
					if ( ! empty( $parsed['block'] ) ) {
						$keyed[ $parsed['block'] ][ $parsed['n'] ][ $parsed['attr'] ] = (string) $value;
					} else {
						$wanted[ $parsed['key'] ][ $parsed['n'] ][ $parsed['attr'] ] = (string) $value;
					}
				}
			}
			if ( ( ! $wanted && ! $keyed ) || ! function_exists( 'parse_blocks' ) ) {
				return $content;
			}
			$n       = array(
				''  => 0,
				'x' => 0,
			);
			$changed = false;
			$blocks  = self::walk(
				parse_blocks( $content ),
				$n,
				function ( $parsed, $first, $html, $set, $name, $local, $bkey ) use ( $wanted, $keyed, &$changed ) {
					$plan = array();
					foreach ( $parsed['units'] as $i => $unit ) {
						// A keyed block reads only its own keys: a position value never lands on it.
						$value = '' !== $bkey
							? ( isset( $keyed[ $bkey ][ $local + $i ] ) ? $keyed[ $bkey ][ $local + $i ] : null )
							: ( isset( $wanted[ $set ][ $first + $i ] ) ? $wanted[ $set ][ $first + $i ] : null );
						if ( null !== $value && ! self::unit_only_code( $unit ) ) {
							$plan[ $unit['ord'] ] = $value;
						}
					}
					$next = Uich_L10n_Section_Units::write( $html, $parsed, $plan, 'core/html' === $name );
					if ( 'core/html' === $name ) {
						foreach ( $parsed['units'] as $i => $unit ) {
							if ( in_array( (int) $unit['ord'], Uich_L10n_Section_Units::kept_ords(), true ) ) {
								self::$kept[] = '' !== $bkey
									? Uich_L10n_Unit_Key::keyed_block( $bkey, $local + $i, '' )
									: Uich_L10n_Unit_Key::block( $first + $i, '', $set );
							}
						}
					}
					if ( $next !== $html && 'core/file' === $name ) {
						$next = self::file_preview_label( $next );
					}
					if ( $next !== $html ) {
						$changed = true;
						return $next;
					}
					return null;
				}
			);
			return $changed ? self::serialize( $content, $blocks ) : $content;
		}

		/**
		 * A `serialize_blocks()` that keeps each block's comment delimiters as they
		 * were written: core re-encodes the attributes (`{}` becomes `[]`, `\u`
		 * escapes and number forms change), so blocks this write did not touch
		 * would change too. Falls back to serialize_blocks() when the delimiters
		 * cannot be matched to the parsed blocks.
		 *
		 * @param string $content Original post_content.
		 * @param array  $blocks  parse_blocks( $content ) after the walk.
		 * @return string
		 */
		private static function serialize( $content, array $blocks ) {
			$tokens = self::delimiters( $content );
			$names  = array();
			self::names( $blocks, $names );
			if ( null === $tokens || array_column( $tokens, 'name' ) !== $names ) {
				return serialize_blocks( $blocks );
			}
			$i   = 0;
			$out = '';
			foreach ( $blocks as $block ) {
				$out .= self::serialize_one( $block, $tokens, $i );
			}
			return $out;
		}

		/**
		 * One block, its delimiters taken from $tokens (in document order).
		 *
		 * @param array $block  Parsed block.
		 * @param array $tokens delimiters() result.
		 * @param int   $i      Next token (by reference).
		 * @return string
		 */
		private static function serialize_one( array $block, array $tokens, &$i ) {
			$name  = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
			$token = '' !== $name ? $tokens[ $i++ ] : null;
			$body  = '';
			$child = 0;
			foreach ( isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ? $block['innerContent'] : array() as $chunk ) {
				$body .= is_string( $chunk ) ? $chunk : self::serialize_one( $block['innerBlocks'][ $child++ ], $tokens, $i );
			}
			if ( ! $token ) {
				return $body; // Freeform HTML.
			}
			$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
			if ( ( is_array( $token['attrs'] ) ? $token['attrs'] : array() ) !== $attrs || ( $token['void'] && '' !== $body ) ) {
				return get_comment_delimited_block_content( $name, $attrs, $body );
			}
			return $token['void'] ? $token['open'] : $token['open'] . $body . $token['close'];
		}

		/**
		 * Named blocks in document order.
		 *
		 * @param array    $blocks Parsed blocks.
		 * @param string[] $out    Names (by reference).
		 * @return void
		 */
		private static function names( array $blocks, array &$out ) {
			foreach ( $blocks as $block ) {
				if ( ! empty( $block['blockName'] ) ) {
					$out[] = (string) $block['blockName'];
				}
				if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
					self::names( $block['innerBlocks'], $out );
				}
			}
		}

		/**
		 * The block delimiters of a document as WP_Block_Parser reads them (its
		 * pattern): openers and void blocks in order, each with its closer.
		 *
		 * @param string $content Document.
		 * @return array[]|null { name, open, close, void, attrs }[]; null on a PCRE error.
		 */
		private static function delimiters( $content ) {
			$out   = array();
			$stack = array();
			$at    = 0;
			while ( true ) {
				$found = preg_match( '/<!--\s+(?P<closer>\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)\s+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?}\s+)?(?P<void>\/)?-->/s', $content, $m, PREG_OFFSET_CAPTURE, $at );
				if ( false === $found ) {
					return null;
				}
				if ( 0 === $found ) {
					break;
				}
				$at     = $m[0][1] + strlen( $m[0][0] );
				$void   = isset( $m['void'] ) && -1 !== $m['void'][1];
				$closer = isset( $m['closer'] ) && -1 !== $m['closer'][1];
				if ( $closer && ! $void ) {
					if ( ! $stack ) {
						break; // The parser reads the rest as plain HTML.
					}
					$out[ array_pop( $stack ) ]['close'] = $m[0][0];
					continue;
				}
				$out[] = array(
					'name'  => ( isset( $m['namespace'] ) && -1 !== $m['namespace'][1] ? $m['namespace'][0] : 'core/' ) . $m['name'][0],
					'open'  => $m[0][0],
					'close' => '',
					'void'  => $void,
					'attrs' => isset( $m['attrs'] ) && -1 !== $m['attrs'][1] ? json_decode( $m['attrs'][0], true ) : array(),
				);
				if ( ! $void ) {
					$stack[] = count( $out ) - 1;
				}
			}
			return $out;
		}

		/**
		 * Whether a unit's text is only shortcodes or Twig: once they are
		 * taken out, no text is left (a `[gallery]` or `{{ name }}` paragraph).
		 *
		 * @param string $value Unit value.
		 * @return bool
		 */
		public static function only_code( $value ) {
			$value = (string) $value;
			if ( false === strpos( $value, '[' ) && false === strpos( $value, '{' ) ) {
				return false;
			}
			$rest = (string) preg_replace( '/\{\{.*?\}\}|\{%.*?%\}|\{#.*?#\}/s', '', $value );
			$rest = (string) preg_replace( '/\[\[?\/?[A-Za-z][A-Za-z0-9_-]*(?:\s[^\]]*)?\]\]?/', '', $rest );
			if ( $rest === $value ) {
				return false;
			}
			return '' === trim( html_entity_decode( wp_strip_all_tags( $rest ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), " \t\n\r\0\x0B\xC2\xA0" );
		}

		/**
		 * Whether every value of a read unit is only shortcodes or Twig.
		 *
		 * @param array $unit A unit of Uich_L10n_Section_Units::read().
		 * @return bool
		 */
		private static function unit_only_code( array $unit ) {
			$values = Uich_L10n_Section_Units::unit_values( $unit );
			foreach ( $values as $value ) {
				if ( ! self::only_code( (string) $value ) ) {
					return false;
				}
			}
			return (bool) $values;
		}

		/**
		 * Classic text written back in its own form. Units of classic
		 * content are read after wpautop(); when the stored text has no `<p>` or
		 * `<br>` of its own, every one in the written HTML came from wpautop() and
		 * is taken out again, so a page whose blocks stop core's wpautop() (classic
		 * text between blocks) shows the same markup in every language. A page that
		 * is only classic text still gets its paragraphs from the_content.
		 *
		 * @param string $html  Written HTML (after wpautop()).
		 * @param string $piece The stored classic text.
		 * @return string
		 */
		private static function unautop( $html, $piece ) {
			if ( preg_match( '#<(?:p|br)\b#i', $piece ) ) {
				return $html;
			}
			$lead = preg_match( '/^\s+/', $piece, $a ) ? $a[0] : '';
			$tail = preg_match( '/\s+$/', $piece, $z ) ? $z[0] : '';
			$text = str_replace( array( '<p>', "\r\n" ), array( '', "\n" ), (string) $html );
			$text = (string) preg_replace( '#</p>\s*#', "\n\n", $text );
			$text = (string) preg_replace( '#<br\s*/?>\s*#i', "\n", $text ); // wpautop() put it where a line ended.
			return $lead . trim( $text ) . $tail;
		}

		/**
		 * Whether a unit's text is only a web address (never translated).
		 *
		 * @param string $value Unit value.
		 * @return bool
		 */
		private static function is_address( $value ) {
			return 1 === preg_match( '#^(?:https?://|www\.)\S+$#i', trim( html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES, 'UTF-8' ) ) );
		}

		/**
		 * Whether a unit's text has a letter (a number or a price alone is kept).
		 *
		 * @param string $value Unit value.
		 * @return bool
		 */
		private static function has_letter( $value ) {
			return 1 === preg_match( '/\p{L}/u', html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		}

		/**
		 * The counter set of a block: 'x' for EXTRA blocks, '' for the others.
		 *
		 * @param string $name Block name.
		 * @return string
		 */
		private static function set_of( $name ) {
			return isset( self::EXTRA[ $name ] ) || 0 === strpos( $name, 'core-embed/' ) ? 'x' : '';
		}

		/**
		 * Blocks never read by their role: code, formulas, raw HTML and shortcodes are not words.
		 */
		const ROLE_SKIP = array( 'core/code', 'core/preformatted', 'core/math', 'core/shortcode', 'core/freeform', 'uichemy/composer' );

		/**
		 * Whether a block no list names keeps text to translate in its saved markup, by its own
		 * registered type: an attribute with `role: content` sourced from the markup (rich text,
		 * HTML, text, or an alt / title attribute). So a block WordPress or a plugin adds later
		 * is read with no code change. Filter: `uichemy/l10n/block_auto_html`.
		 *
		 * @param string $name Block name.
		 * @return bool
		 */
		public static function auto_html( $name ) {
			static $memo = array();
			if ( isset( $memo[ $name ] ) ) {
				return $memo[ $name ];
			}
			$yes    = false;
			$listed = class_exists( 'Uich_L10n_Block_Attr_Units' ) ? Uich_L10n_Block_Attr_Units::fields() : array();
			// A block the attribute list reads already (media-text's image alt…) is not read twice.
			if ( ! isset( $listed[ $name ] ) && ! in_array( $name, self::ROLE_SKIP, true ) && class_exists( 'WP_Block_Type_Registry' ) ) {
				$type = WP_Block_Type_Registry::get_instance()->get_registered( $name );
				foreach ( $type && is_array( $type->attributes ) ? $type->attributes : array() as $attr ) {
					$role   = isset( $attr['role'] ) ? $attr['role'] : ( isset( $attr['__experimentalRole'] ) ? $attr['__experimentalRole'] : '' );
					$source = isset( $attr['source'] ) ? (string) $attr['source'] : '';
					if ( 'content' === $role && ( in_array( $source, array( 'html', 'rich-text', 'text' ), true ) || ( 'attribute' === $source && isset( $attr['attribute'] ) && in_array( $attr['attribute'], array( 'alt', 'title' ), true ) ) ) ) {
						$yes = true;
						break;
					}
				}
			}
			/**
			 * Filters whether a block's markup is read for text by its role.
			 *
			 * @param bool   $yes  Read it.
			 * @param string $name Block name.
			 */
			$memo[ $name ] = (bool) apply_filters( 'uichemy/l10n/block_auto_html', $yes, $name );
			return $memo[ $name ];
		}

		/**
		 * A PDF preview names the file in its `aria-label` (core/file save()); it
		 * follows the translated file name so the block stays valid in the editor.
		 *
		 * @param string $html Translated block HTML.
		 * @return string
		 */
		private static function file_preview_label( $html ) {
			if ( false === stripos( $html, '<object' ) || ! class_exists( 'WP_HTML_Tag_Processor' ) || ! preg_match( '#<a\b(?![^>]*\sdownload\b)[^>]*>(.*?)</a>#is', $html, $m ) ) {
				return $html;
			}
			$tags  = new WP_HTML_Tag_Processor( $html );
			$found = $tags->next_tag(
				array(
					'tag_name'   => 'object',
					'class_name' => 'wp-block-file__embed',
				)
			);
			$label = $found ? $tags->get_attribute( 'aria-label' ) : null;
			if ( is_string( $label ) ) {
				$name = html_entity_decode( $m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				// Older saves wrapped it: "Embed of %s." (a deprecated form Gutenberg still accepts).
				$tags->set_attribute( 'aria-label', 1 === preg_match( '/^Embed of .*\.$/s', $label ) ? 'Embed of ' . $name . '.' : $name );
				return $tags->get_updated_html();
			}
			return $html;
		}

		/**
		 * Walk blocks in document order, calling $visit on every HTML fragment of
		 * a text block. A string returned by $visit replaces the fragment.
		 *
		 * @param array    $blocks Parsed blocks.
		 * @param int[]    $n      Unit counters, '' and 'x' (by reference).
		 * @param callable $visit  function( read() result, first unit index, html, counter, block name, first unit index in the block, block key or '' ): string|null.
		 * @param bool     $off    Inside a block marked "do not translate" (counted, not visited).
		 * @return array Blocks.
		 */
		private static function walk( array $blocks, &$n, $visit, $off = false ) {
			foreach ( $blocks as $b => $block ) {
				if ( ! is_array( $block ) ) {
					continue;
				}
				$name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
				if ( 'uichemy/composer' === $name ) {
					continue;
				}
				$set = self::set_of( $name );
				// Classic content is one block: its elements are judged one by one.
				$skip  = $off || ( '' !== $name && class_exists( 'Uich_L10n_Exclusions' ) && Uich_L10n_Exclusions::block_excluded( $block ) );
				$text  = isset( self::BLOCKS[ $name ] ) || 'x' === $set;
				$inner = isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ? $block['innerBlocks'] : array();
				$child = 0;
				$dirty = false;
				$bkey  = ''; // Blocks carry no key of ours: their texts are named by their words.
				if ( ! $text && '' !== $name && self::auto_html( $name ) ) {
					// A block no list names, whose own type says it keeps content in its markup:
					// read once it carries a block key (no position number: the others keep theirs).
					$text = '' !== $bkey;
					$set  = 'a';
				}
				$local = 0; // Units of this block so far (its keyed units count from 0).
				// innerContent interleaves HTML strings and inner blocks (null), in document order.
				foreach ( isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ? $block['innerContent'] : array() as $c => $piece ) {
					if ( null === $piece ) {
						if ( isset( $inner[ $child ] ) ) {
							$walked          = self::walk( array( $inner[ $child ] ), $n, $visit, $skip );
							$inner[ $child ] = $walked[0];
						}
						++$child;
						continue;
					}
					if ( ! $text || ! is_string( $piece ) || '' === trim( $piece ) ) {
						continue;
					}
					$html       = '' === $name ? wpautop( $piece ) : $piece;
					$html       = class_exists( 'Uich_L10n_Native_Html' ) ? Uich_L10n_Native_Html::narrow( $html ) : $html; // A text beside icons is its span, as in the rendered page.
					$parsed     = Uich_L10n_Section_Units::read( $html );
					$next = $skip ? null : $visit( $parsed, isset( $n[ $set ] ) ? $n[ $set ] : 0, $html, $set, $name, $local, $bkey );
					if ( isset( $n[ $set ] ) ) {
						$n[ $set ] += count( $parsed['units'] ); // Read-by-role blocks ('a') take no position number.
					}
					$local += count( $parsed['units'] );
					if ( is_string( $next ) && class_exists( 'Uich_L10n_Native_Html' ) ) {
						$next = Uich_L10n_Native_Html::wide( $next );
						$next = $next === $piece ? null : $next;
					}
					if ( is_string( $next ) && '' === $name && $html !== $piece ) {
						$next = self::unautop( $next, $piece ); // Classic text keeps its own form.
					}
					if ( is_string( $next ) ) {
						$block['innerContent'][ $c ] = $next;
						$dirty                       = true;
					}
				}
				if ( $dirty ) {
					$block['innerHTML'] = implode( '', array_filter( $block['innerContent'], 'is_string' ) );
				}
				$block['innerBlocks'] = $inner;
				$blocks[ $b ]         = $block;
			}
			return $blocks;
		}
	}
}
