<?php
/**
 * UiChemy Multilingual: units of the translated options.
 *
 * All options are one object ('option', 0); each entry of
 * Uich_L10n_Languages::options() (`name` or `name.path.to.key`) whose value is
 * non-empty text is one unit `opt:name[.path]`.
 *
 * the same object carries the labels of UiChemy Custom
 * Fields post types and taxonomies (`lbl:pt:…`, `lbl:tax:…`) and the choice
 * labels of ACF fields (`lbl:ch:acf:…`), read through
 * Uich_L10n_Fields::labels(); the front end shows them from the option bundle.
 *
 * UiChemy Custom Fields choice labels (`lbl:ch:uichemy:…`) are NOT extracted:
 * UiChemy's Twig prints the stored choice key in
 * every language, so such a unit would be billed, listed and editable but
 * never shown. They come back once the fields layer can print a choice's
 * label (remove UICHEMY_CHOICES from skipped()); `wp uichemy l10n audit
 * --fix` removes the ones stored before (a person's text is kept).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Extract_Option' ) ) {

	/**
	 * Option extractor.
	 */
	class Uich_L10n_Extract_Option implements Uich_L10n_Extractor {

		/**
		 * Label keys never extracted: UiChemy choice labels (never displayed).
		 */
		const UICHEMY_CHOICES = 'lbl:ch:uichemy:';

		/**
		 * {@inheritDoc}
		 *
		 * @param string $type Object type: post | term | option.
		 * @param int    $id   Object ID (0 for options).
		 */
		public function supports( $type, $id ) {
			return 'option' === $type && 0 === (int) $id;
		}

		/**
		 * {@inheritDoc}
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 */
		public function extract( $type, $id ) {
			$out = array();
			foreach ( Uich_L10n_Languages::options() as $entry ) {
				$path  = explode( '.', (string) $entry );
				$name  = array_shift( $path );
				$value = get_option( $name, null );
				foreach ( $path as $segment ) {
					$value = is_array( $value ) && isset( $value[ $segment ] ) ? $value[ $segment ] : null;
				}
				$key = Uich_L10n_Unit_Key::option( $name, implode( '.', $path ) );
				if ( '' !== $key && is_string( $value ) && '' !== trim( $value ) ) {
					$out[ $key ] = $value;
				}
			}
			if ( class_exists( 'Uich_L10n_Bases' ) ) {
				// Address bases of the translated post types and taxonomies.
				$out = array_merge( $out, Uich_L10n_Bases::units() );
			}
			// Site code (UiChemy > site head and end-of-page code): the words its scripts show and the
			// words of the end-of-page markup (Uich_L10n_Js_Front prints them in the language).
			if ( class_exists( 'Uich_L10n_Js' ) && class_exists( 'UiChemy_Composer_Manager' ) && method_exists( 'UiChemy_Composer_Manager', 'get_site_custom_code_option' ) ) {
				$site = (array) UiChemy_Composer_Manager::get_site_custom_code_option();
				foreach ( array( 'head', 'footer' ) as $where ) {
					$code = isset( $site[ $where ] ) ? (string) $site[ $where ] : '';
					if ( '' === trim( $code ) ) {
						continue;
					}
					$out += Uich_L10n_Js::units_in_html( $code );
					if ( 'footer' === $where && class_exists( 'Uich_L10n_Section_Units' ) && preg_match( '/<(?!script|style|link|meta)[a-z]/i', $code ) ) {
						$out += Uich_L10n_Section_Units::units( '', $code );
					}
				}
			}
			if ( class_exists( 'Uich_L10n_Fields' ) ) {
				foreach ( Uich_L10n_Fields::labels() as $key => $text ) {
					if ( is_string( $text ) && '' !== trim( $text ) && 0 === strpos( (string) $key, 'lbl:' ) && ! self::skipped( (string) $key ) && Uich_L10n_Unit_Key::is_valid( (string) $key ) ) {
						$out[ (string) $key ] = $text;
					}
				}
			}
			return $out;
		}

		/**
		 * Whether a label key is left out of the option object (its text is
		 * never displayed, so translating it would only cost).
		 *
		 * @param string $key Unit key.
		 * @return bool
		 */
		public static function skipped( $key ) {
			return 0 === strpos( (string) $key, self::UICHEMY_CHOICES );
		}
	}
}
