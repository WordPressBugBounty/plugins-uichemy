<?php
/**
 * UiChemy Multilingual: the tag processor the safety net scans pages with; it
 * tells where the current token sits in the input.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Safety_Scanner' ) && class_exists( 'WP_HTML_Tag_Processor' ) ) {

	/**
	 * Tag processor that tells where the current token sits in the input (its own bookmark).
	 */
	class Uich_L10n_Safety_Scanner extends WP_HTML_Tag_Processor {

		/**
		 * The current token's byte span.
		 *
		 * @return int[]|null { start, length }
		 */
		public function span() {
			static $read = null;
			if ( null === $read ) {
				// The processor's own position of the token (private there): read in its scope when it
				// has it, which costs less than a bookmark per token; a bookmark otherwise.
				$read = false;
				if ( property_exists( 'WP_HTML_Tag_Processor', 'token_starts_at' ) && property_exists( 'WP_HTML_Tag_Processor', 'token_length' ) ) {
					$read = Closure::bind(
						function ( $p ) {
							return null === $p->token_starts_at ? null : array( (int) $p->token_starts_at, (int) $p->token_length );
						},
						null,
						'WP_HTML_Tag_Processor'
					);
				}
			}
			if ( $read ) {
				return $read( $this );
			}
			if ( ! $this->set_bookmark( 'uich' ) || ! isset( $this->bookmarks['uich'] ) ) {
				return null;
			}
			return array( (int) $this->bookmarks['uich']->start, (int) $this->bookmarks['uich']->length );
		}
	}
}
