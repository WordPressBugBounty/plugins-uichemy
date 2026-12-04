<?php
/**
 * UiChemy Multilingual: writer contract for pages.
 *
 * One page for every language: after a translation run the queue
 * hands a page's stored unit values to its writer, which writes nothing to
 * any post. Uich_L10n_Writer_Overlay keeps the language's slug unit and tells
 * page caches which addresses changed.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! interface_exists( 'Uich_L10n_Writer' ) ) {

	/**
	 * Runs after a page's units changed in a language.
	 */
	interface Uich_L10n_Writer {

		/**
		 * Whether this writer handles the post.
		 *
		 * @param int $source_id Post ID.
		 * @return bool
		 */
		public function supports( $source_id );

		/**
		 * Act on a page whose units changed in a language.
		 *
		 * @param int                  $source_id Post ID.
		 * @param string               $lang      Secondary language code.
		 * @param array<string,string> $values    key => sanitised value (Uich_L10n_Units::values()).
		 * @return int|WP_Error 0 on success.
		 */
		public function write( $source_id, $lang, array $values );
	}
}
