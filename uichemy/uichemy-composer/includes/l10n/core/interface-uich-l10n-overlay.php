<?php
/**
 * UiChemy Multilingual: overlay applier contract.
 *
 * An overlay shows stored units on ONE object at render time (terms, menu
 * items, options, theme-builder templates, SEO fields, Woo products). It is
 * registered only on a secondary-language request, so the default language
 * pays nothing. It prefetches with Uich_L10n_Units::prefetch() (one query per
 * object type per request) and reads with Uich_L10n_Units::values().
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! interface_exists( 'Uich_L10n_Overlay' ) ) {

	/**
	 * Applies translations at runtime.
	 */
	interface Uich_L10n_Overlay {

		/**
		 * The unit object type this overlay reads: post | term | option.
		 *
		 * @return string
		 */
		public function object_type();

		/**
		 * Add the filters for a secondary-language request.
		 *
		 * @param string $lang Language code of the request.
		 * @return void
		 */
		public function register( $lang );
	}
}
