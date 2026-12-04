<?php
/**
 * UiChemy Multilingual, WooCommerce lane (L4): HTML fields as one unit.
 *
 * Product descriptions, short descriptions, purchase notes and variation
 * descriptions are HTML written in the classic editor. Each is one unit whose
 * canonical "inline" value is the source with every tag made bare
 * and every opaque part removed:
 *
 *     <!-- wp:paragraph --><p class="lead">Soft <a href="/x">cotton</a></p><!-- /wp:paragraph -->
 *     => <p>Soft <a>cotton</a></p>
 *
 * Opaque parts are comments (block delimiters) and code elements (script,
 * style, svg, ...). They are never sent to an engine and come back from the
 * source byte for byte. restore() re-applies the source tags, attributes
 * included, to a translation by order; when the translation's tags differ from
 * the source's, the translation is shown as plain text (never source markup
 * around foreign tags).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Woo_Html' ) ) {

	/**
	 * Canonical value and markup restore for HTML fields.
	 */
	final class Uich_L10n_Woo_Html {

		/**
		 * Opaque parts: comments and code elements with their contents.
		 */
		const OPAQUE = '#<!--.*?-->|<(script|style|textarea|iframe|object|embed|template|noscript|svg|math|xmp|noembed|noframes)\b[^>]*>.*?</\1\s*>#is';

		/**
		 * The canonical value of an HTML field: bare tags, escaped text, no
		 * opaque part. '' for an empty field.
		 *
		 * @param string $html Source HTML.
		 * @return string
		 */
		public static function bare( $html ) {
			$tokens = self::tokens( (string) $html );
			$out    = '';
			foreach ( $tokens as $token ) {
				if ( 'text' === $token[0] ) {
					$out .= esc_html( $token[1] );
				} elseif ( 'tag' === $token[0] ) {
					$out .= $token[2];
				}
			}
			return trim( $out );
		}

		/**
		 * Rebuild a translation with the source's markup.
		 *
		 * @param string $value  Stored translation (sanitised against bare( $source )).
		 * @param string $source Source HTML.
		 * @return string HTML.
		 */
		public static function restore( $value, $source ) {
			$value  = (string) $value;
			$tokens = self::tokens( (string) $source );
			$tags   = array();
			$opaque = array();
			foreach ( $tokens as $token ) {
				if ( 'tag' === $token[0] ) {
					$tags[] = $token[1];
				} elseif ( 'opaque' === $token[0] ) {
					// Re-inserted before the tag that followed it in the source.
					$opaque[ count( $tags ) ][] = $token[1];
				}
			}

			if ( ! Uich_L10n_Text::same_tags( $value, self::bare( $source ) ) ) {
				return esc_html( Uich_L10n_Text::plain( $value ) );
			}

			$out    = '';
			$offset = 0;
			$index  = 0;
			if ( preg_match_all( Uich_L10n_Text::TAG, $value, $matches, PREG_OFFSET_CAPTURE ) ) {
				foreach ( $matches[0] as $match ) {
					$out   .= substr( $value, $offset, $match[1] - $offset );
					$out   .= isset( $opaque[ $index ] ) ? implode( '', $opaque[ $index ] ) : '';
					$out   .= isset( $tags[ $index ] ) ? $tags[ $index ] : '';
					$offset = $match[1] + strlen( $match[0] );
					++$index;
				}
			}
			$out .= substr( $value, $offset );
			$out .= isset( $opaque[ $index ] ) ? implode( '', $opaque[ $index ] ) : '';

			return $out;
		}

		/**
		 * Split HTML into text, tag and opaque tokens.
		 *
		 * @param string $html HTML.
		 * @return array[] array( 'text', $text ) | array( 'tag', $raw, $bare ) | array( 'opaque', $raw ).
		 */
		private static function tokens( $html ) {
			$out = array();
			if ( '' === $html ) {
				return $out;
			}
			$parts = preg_split( self::OPAQUE, $html, -1, PREG_SPLIT_OFFSET_CAPTURE );
			preg_match_all( self::OPAQUE, $html, $opaque, PREG_OFFSET_CAPTURE );
			foreach ( (array) $parts as $i => $part ) {
				self::tag_tokens( $part[0], $out );
				if ( isset( $opaque[0][ $i ] ) ) {
					$out[] = array( 'opaque', $opaque[0][ $i ][0] );
				}
			}
			return $out;
		}

		/**
		 * Append the text and tag tokens of a fragment without opaque parts.
		 *
		 * @param string $html Fragment.
		 * @param array  $out  Tokens (by reference).
		 * @return void
		 */
		private static function tag_tokens( $html, array &$out ) {
			$offset = 0;
			if ( preg_match_all( Uich_L10n_Text::TAG, $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
				foreach ( $matches as $m ) {
					if ( $m[0][1] > $offset ) {
						$out[] = array( 'text', substr( $html, $offset, $m[0][1] - $offset ) );
					}
					$name   = strtolower( $m[2][0] );
					$self   = '/' === $m[3][0] && '' === $m[1][0];
					$out[]  = array( 'tag', $m[0][0], '<' . $m[1][0] . $name . ( $self ? '/' : '' ) . '>' );
					$offset = $m[0][1] + strlen( $m[0][0] );
				}
			}
			if ( $offset < strlen( $html ) ) {
				$out[] = array( 'text', substr( $html, $offset ) );
			}
		}
	}
}
