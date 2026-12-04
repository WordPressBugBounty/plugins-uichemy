<?php
/**
 * UiChemy Multilingual: a Tag Processor that reports the byte span of the
 * current token (used by Uich_L10n_Section_Units).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Html_Cursor' ) ) {

	/**
	 * A Tag Processor that reports the byte span of the current token.
	 */
	class Uich_L10n_Html_Cursor extends WP_HTML_Tag_Processor {

		/**
		 * Start and length of the current token.
		 *
		 * @return array|null array( start, length ).
		 */
		public function span() {
			if ( ! $this->set_bookmark( 'uich_l10n' ) ) {
				return null;
			}
			$mark = $this->bookmarks['uich_l10n'];
			$this->release_bookmark( 'uich_l10n' );
			return array( (int) $mark->start, (int) $mark->length );
		}
	}
}
