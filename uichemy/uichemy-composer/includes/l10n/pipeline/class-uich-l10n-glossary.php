<?php
/**
 * UiChemy Multilingual: glossary and do-not-translate list.
 *
 * Option `uich_l10n_glossary` (not autoloaded):
 *     array( array( 'term' => 'UiChemy', 'lang' => '*', 'translation' => null ), ... )
 * `lang` is '*' (every language) or a language code; `translation` null means
 * "do not translate this term". At most 500 rows.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Glossary' ) ) {

	/**
	 * Glossary storage.
	 */
	class Uich_L10n_Glossary {

		/**
		 * Option name.
		 */
		const OPTION = 'uich_l10n_glossary';

		/**
		 * Most rows kept.
		 */
		const MAX = 500;

		/**
		 * Every row.
		 *
		 * @return array[]
		 */
		public static function get() {
			$rows = get_option( self::OPTION, array() );
			// Rows of a language deleted since are left out: the next save drops them.
			return array_values( array_filter( self::clean( is_array( $rows ) ? $rows : array() ), array( __CLASS__, 'known' ) ) );
		}

		/**
		 * Replace the glossary.
		 *
		 * @param array $rows Rows.
		 * @return array[]|WP_Error The stored rows; an error naming the first row of a
		 *                          language the site does not have (nothing is saved).
		 */
		public static function save( array $rows ) {
			$rows = self::clean( $rows );
			foreach ( $rows as $i => $row ) {
				if ( ! self::known( $row ) ) {
					return new WP_Error(
						'uich_l10n_glossary',
						/* translators: %s: language code. */
						sprintf( __( 'Unknown language in the glossary: %s.', 'uichemy' ), $row['lang'] ),
						array(
							'status' => 400,
							'row'    => $i,
						)
					);
				}
			}
			if ( false === get_option( self::OPTION, false ) ) {
				add_option( self::OPTION, $rows, '', false );
			} else {
				update_option( self::OPTION, $rows, false );
			}
			return $rows;
		}

		/**
		 * Remove a deleted language's rows.
		 *
		 * @param string $code Language code.
		 * @return void
		 */
		public static function delete_lang( $code ) {
			$rows = get_option( self::OPTION, array() );
			if ( ! is_array( $rows ) || ! $rows ) {
				return;
			}
			$keep = array_values(
				array_filter(
					$rows,
					function ( $row ) use ( $code ) {
						return ! is_array( $row ) || ! isset( $row['lang'] ) || (string) $code !== (string) $row['lang'];
					}
				)
			);
			if ( count( $keep ) !== count( $rows ) ) {
				update_option( self::OPTION, $keep, false );
			}
		}

		/**
		 * Whether a row is for "*" or a secondary language the site has (enabled or hidden).
		 *
		 * @param array $row Clean row.
		 * @return bool
		 */
		public static function known( $row ) {
			return '*' === $row['lang'] || isset( Uich_L10n_Languages::secondary( false )[ $row['lang'] ] );
		}

		/**
		 * The rows for one language: its own rows win over '*' rows for the same term.
		 *
		 * @param string $code Language code.
		 * @return array[] { term, translation: string|null }
		 */
		public static function for_lang( $code ) {
			$out = array();
			foreach ( self::get() as $row ) {
				if ( '*' !== $row['lang'] && $row['lang'] !== (string) $code ) {
					continue;
				}
				$key = function_exists( 'mb_strtolower' ) ? mb_strtolower( $row['term'] ) : strtolower( $row['term'] );
				if ( isset( $out[ $key ] ) && '*' === $row['lang'] ) {
					continue;
				}
				$out[ $key ] = array(
					'term'        => $row['term'],
					'translation' => $row['translation'],
				);
			}
			return array_values( $out );
		}

		/**
		 * Validate rows.
		 *
		 * @param array $rows Raw rows.
		 * @return array[]
		 */
		private static function clean( array $rows ) {
			$out  = array();
			$seen = array();
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) || ! isset( $row['term'] ) ) {
					continue;
				}
				$term = self::cut( sanitize_text_field( (string) $row['term'] ), 100 );
				$lang = isset( $row['lang'] ) ? (string) $row['lang'] : '*';
				if ( '' === $term || ( '*' !== $lang && ! preg_match( Uich_L10n_Languages::CODE_PATTERN, $lang ) ) ) {
					continue;
				}
				$translation = isset( $row['translation'] ) && null !== $row['translation'] ? self::cut( sanitize_text_field( (string) $row['translation'] ), 200 ) : null;
				$id          = strtolower( $term ) . "\x1f" . $lang;
				if ( isset( $seen[ $id ] ) ) {
					continue;
				}
				$seen[ $id ] = true;
				$out[]       = array(
					'term'        => $term,
					'lang'        => $lang,
					'translation' => '' === $translation ? null : $translation,
				);
				if ( count( $out ) >= self::MAX ) {
					break;
				}
			}
			return $out;
		}

		/**
		 * Cut to a length.
		 *
		 * @param string $text Text.
		 * @param int    $max  Characters.
		 * @return string
		 */
		private static function cut( $text, $max ) {
			return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
		}
	}
}
