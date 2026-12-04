<?php
/**
 * UiChemy Multilingual: units of a term (f:name, f:description, f:slug).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Extract_Term' ) ) {

	/**
	 * Term extractor.
	 */
	class Uich_L10n_Extract_Term implements Uich_L10n_Extractor {

		/**
		 * {@inheritDoc}
		 *
		 * @param string $type Object type: post | term | option.
		 * @param int    $id   Object ID (0 for options).
		 */
		public function supports( $type, $id ) {
			if ( 'term' !== $type ) {
				return false;
			}
			$term = get_term( (int) $id );
			return $term instanceof WP_Term && in_array( $term->taxonomy, Uich_L10n_Languages::taxonomies(), true );
		}

		/**
		 * {@inheritDoc}
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 */
		public function extract( $type, $id ) {
			$term = get_term( (int) $id );
			if ( ! $term instanceof WP_Term ) {
				return new WP_Error( 'uich_l10n_no_term', __( 'Term not found.', 'uichemy' ) );
			}
			$out = array();
			foreach ( array(
				'f:name'        => $term->name,
				'f:description' => $term->description,
				'f:slug'        => urldecode( $term->slug ),
			) as $key => $value ) {
				if ( '' !== trim( (string) $value ) ) {
					$out[ $key ] = (string) $value;
				}
			}
			return $out;
		}
	}
}
