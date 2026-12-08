<?php
/**
 * Finished output placed inside a UiChemy document, with shortcodes made inert.
 *
 * A UiChemy document is run through do_shortcode() after it renders, for the
 * shortcodes the author wrote. Some of what fills it is finished output that
 * can carry text other people wrote: review and comment text, an address typed
 * at checkout, post content that already had its own shortcode pass. A
 * shortcode in that text must show as text and never run.
 *
 * @package UiChemy
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'UiChemy_Inert_Shortcodes' ) ) {

	/**
	 * Makes registered shortcodes in finished output show as text.
	 */
	class UiChemy_Inert_Shortcodes {

		/**
		 * Every `[` that opens or closes a registered shortcode, printed as `&#91;`.
		 *
		 * It reads the same on the page. WordPress keeps the entity through any
		 * number of later shortcode passes (it only stores it as `&#091;`). Nothing
		 * else in the markup changes, so inline scripts and attribute values stay
		 * as they were printed.
		 *
		 * @param string $html Finished output.
		 * @return string
		 */
		public static function apply( $html ) {
			global $shortcode_tags;

			$html = (string) $html;
			if ( false === strpos( $html, '[' ) || empty( $shortcode_tags ) || ! is_array( $shortcode_tags ) ) {
				return $html;
			}

			$names = implode(
				'|',
				array_map(
					static function ( $tag ) {
						return preg_quote( (string) $tag, '/' );
					},
					array_keys( $shortcode_tags )
				)
			);

			// Every `[` before a tag name, so `[[gallery]]` and `[/gallery]` are covered too.
			$out = preg_replace( '/\[(?=\[*\/?(?:' . $names . ')(?![\w-]))/', '&#91;', $html );

			// If the pattern fails (backtrack limit on a huge page), every bracket is encoded:
			// text that might run a shortcode is worse than a changed bracket in a script.
			return null === $out ? str_replace( '[', '&#91;', $html ) : $out;
		}

		/**
		 * Plain text for HTML, with both square brackets as entities.
		 *
		 * For text already escaped for HTML (a label, a line of a breadcrumb),
		 * where no bracket can be markup.
		 *
		 * @param string $text Escaped text.
		 * @return string
		 */
		public static function text( $text ) {
			return str_replace( array( '[', ']' ), array( '&#91;', '&#93;' ), (string) $text );
		}
	}
}
