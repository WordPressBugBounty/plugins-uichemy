<?php
/**
 * UiChemy Multilingual: the one sanitiser for stored translation values.
 *
 * Every value is sanitised against its source before it is stored, whoever
 * wrote it (engine, translator, REST, CLI). Two forms (SPEC.md "Unit values"):
 *
 *   - plain: the source holds no tag. Tags are stripped; the value is text.
 *   - inline: the source is inline HTML (escaped text plus bare tags such as
 *     `<strong>`, `</strong>`, `<br/>`). The value may hold only tags whose name
 *     appears in the source, always bare (no attribute survives). Any other tag
 *     is dropped, the contents of script/style-like elements are dropped, and a
 *     stray `<` or `>` is escaped. Writers re-apply the source's attributes to
 *     the tags by occurrence order.
 *
 * Translations are text: nothing here ever lets an attribute, an event handler
 * or a code element through.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Text' ) ) {

	/**
	 * Value sanitiser.
	 */
	class Uich_L10n_Text {

		/**
		 * A tag token.
		 */
		const TAG = '/<(\/?)([A-Za-z][A-Za-z0-9-]*)\b[^<>]*?(\/?)>/';

		/**
		 * Elements whose contents are never text.
		 */
		const DROP = 'script|style|textarea|iframe|object|embed|template|noscript|svg|math|title|xmp|noembed|noframes';

		/**
		 * Tag names that may never appear, even when the source has them.
		 */
		const NEVER = array( 'script', 'style', 'iframe', 'object', 'embed', 'template', 'noscript', 'svg', 'math', 'link', 'meta', 'base', 'form', 'input', 'textarea', 'select', 'button', 'frame', 'frameset' );

		/**
		 * At most this many bytes per stored value.
		 */
		const MAX_BYTES = 262144;

		/**
		 * Sanitise a value against its source.
		 *
		 * @param string $value  Proposed translation.
		 * @param string $source Canonical source value of the same unit.
		 * @return string
		 */
		public static function sanitize( $value, $source ) {
			$value = self::clean( (string) $value );
			$tags  = self::tag_names( (string) $source );

			if ( ! $tags ) {
				return self::plain( $value );
			}

			$value = self::replace( '#<(' . self::DROP . ')\b[^>]*>.*?</\1\s*>#is', '', $value );
			$value = self::replace( '#<!--.*?-->#s', '', $value );

			$out    = '';
			$offset = 0;
			if ( preg_match_all( self::TAG, $value, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
				foreach ( $matches as $m ) {
					$out   .= self::escape_text( substr( $value, $offset, $m[0][1] - $offset ) );
					$offset = $m[0][1] + strlen( $m[0][0] );
					$name   = strtolower( $m[2][0] );
					if ( isset( $tags[ $name ] ) ) {
						$out .= '<' . $m[1][0] . $name . ( '/' === $m[3][0] && '' === $m[1][0] ? '/' : '' ) . '>';
					}
				}
			}
			$out .= self::escape_text( substr( $value, $offset ) );

			return $out;
		}

		/**
		 * Plain text: tags stripped, whitespace kept.
		 *
		 * @param string $value Value.
		 * @return string
		 */
		public static function plain( $value ) {
			$value = self::replace( '#<(' . self::DROP . ')\b[^>]*>.*?</\1\s*>#is', '', self::clean( (string) $value ) );
			return trim( wp_strip_all_tags( $value, false ) );
		}

		/**
		 * The tag names in a source value, lowercased (NEVER names excluded).
		 *
		 * @param string $source Source value.
		 * @return array<string,true>
		 */
		public static function tag_names( $source ) {
			$names = array();
			if ( false === strpos( $source, '<' ) ) {
				return $names;
			}
			if ( preg_match_all( self::TAG, $source, $matches ) ) {
				foreach ( $matches[2] as $name ) {
					$name = strtolower( $name );
					if ( ! in_array( $name, self::NEVER, true ) ) {
						$names[ $name ] = true;
					}
				}
			}
			return $names;
		}

		/**
		 * Whether a value has the same tags, in the same order, as its source:
		 * the condition for a writer to re-apply the source attributes. A value
		 * that fails is still storable; the writer then falls back to plain text.
		 *
		 * @param string $value  Sanitised value.
		 * @param string $source Source value.
		 * @return bool
		 */
		public static function same_tags( $value, $source ) {
			return self::tag_sequence( (string) $value ) === self::tag_sequence( (string) $source );
		}

		/**
		 * The sequence of tag tokens ("strong", "/strong", "br/").
		 *
		 * @param string $html Inline HTML.
		 * @return string[]
		 */
		public static function tag_sequence( $html ) {
			$out = array();
			if ( preg_match_all( self::TAG, $html, $matches, PREG_SET_ORDER ) ) {
				foreach ( $matches as $m ) {
					$out[] = $m[1] . strtolower( $m[2] ) . ( '/' === $m[3] && '' === $m[1] ? '/' : '' );
				}
			}
			return $out;
		}

		/**
		 * Valid UTF-8, no control characters but tab and newline, capped.
		 *
		 * @param string $value Value.
		 * @return string
		 */
		private static function clean( $value ) {
			$value = wp_check_invalid_utf8( $value, true );
			$value = self::replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value );
			if ( strlen( $value ) > self::MAX_BYTES ) {
				$value = function_exists( 'mb_strcut' ) ? mb_strcut( $value, 0, self::MAX_BYTES, 'UTF-8' ) : substr( $value, 0, self::MAX_BYTES );
			}
			return $value;
		}

		/**
		 * Like preg_replace(), but keeps the text when the regex fails (null: backtrack
		 * or recursion limit, invalid UTF-8 under /u) instead of emptying it.
		 *
		 * @param string          $pattern     Pattern.
		 * @param string|string[] $replacement Replacement.
		 * @param string          $subject     Text.
		 * @return string
		 */
		public static function replace( $pattern, $replacement, $subject ) {
			$out = preg_replace( $pattern, $replacement, (string) $subject );
			return null === $out ? (string) $subject : $out;
		}

		/**
		 * Like preg_replace_callback(), but keeps the text when the regex fails (see replace()).
		 *
		 * @param string   $pattern  Pattern.
		 * @param callable $callback Callback.
		 * @param string   $subject  Text.
		 * @return string
		 */
		public static function replace_callback( $pattern, callable $callback, $subject ) {
			$out = preg_replace_callback( $pattern, $callback, (string) $subject );
			return null === $out ? (string) $subject : $out;
		}

		/**
		 * Escape stray angle brackets in a text run; entities stay as written.
		 *
		 * @param string $text Text between tags.
		 * @return string
		 */
		private static function escape_text( $text ) {
			return str_replace( array( '<', '>' ), array( '&lt;', '&gt;' ), $text );
		}
	}
}
