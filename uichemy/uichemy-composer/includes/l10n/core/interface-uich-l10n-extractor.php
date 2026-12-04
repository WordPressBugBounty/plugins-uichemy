<?php
/**
 * UiChemy Multilingual: extractor contract.
 *
 * An extractor reads the translatable units of one object as
 * key => canonical source value (SPEC.md "Unit key grammar", "Unit values").
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! interface_exists( 'Uich_L10n_Extractor' ) ) {

	/**
	 * Reads units from an object.
	 */
	interface Uich_L10n_Extractor {

		/**
		 * Whether this extractor handles the object.
		 *
		 * @param string $type Object type: post | term | option.
		 * @param int    $id   Object ID (0 for options).
		 * @return bool
		 */
		public function supports( $type, $id );

		/**
		 * The object's units. Code fields (raw_js, raw_css, script, style, event
		 * attributes) are never returned.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @return array<string,string>|WP_Error key => canonical source value.
		 */
		public function extract( $type, $id );
	}
}
