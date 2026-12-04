<?php
/**
 * UiChemy Multilingual: source hashing for staleness.
 *
 * A unit is stale when the hash of its current source value differs from the
 * `source_hash` stored with its translation. The hash covers the canonical
 * source value only (see SPEC.md "Unit values"), after whitespace is collapsed,
 * so re-indenting HTML or a design edit never makes a unit stale.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Hash' ) ) {

	/**
	 * Hashes.
	 */
	class Uich_L10n_Hash {

		/**
		 * Bumped when the hash input changes; a new version makes every unit stale.
		 */
		const VERSION = 1;

		/**
		 * Hash of one source value: 32 lowercase hex characters.
		 *
		 * @param string $value Canonical source value.
		 * @return string
		 */
		public static function of( $value ) {
			return substr( hash( 'sha256', self::VERSION . "\x1f" . self::fold( (string) $value ) ), 0, 32 );
		}

		/**
		 * The hash input: normalize(), with typography a page's language decides left out.
		 * WordPress's wptexturize() writes “fast” on an English page and « fast » (with narrow
		 * no-break spaces) on a French one, and builders run it on their own output, so quote
		 * marks and apostrophes of every style count as spacing, entities are decoded, and
		 * narrow and thin spaces are spaces: the same words have one name in every language's page.
		 * Only the hash reads this form; values keep their typography.
		 *
		 * @param string $value Canonical value.
		 * @return string
		 */
		public static function fold( $value ) {
			$text = (string) $value;
			if ( false !== strpos( $text, '&' ) ) {
				$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
			$out = preg_replace( '/[\x{0022}\x{0027}\x{0060}\x{00AB}\x{00BB}\x{2018}-\x{201F}\x{2032}\x{2033}\x{2039}\x{203A}\x{2007}\x{2009}\x{200A}\x{202F}\x{2060}\x{FEFF}]/u', ' ', $text );
			return self::normalize( null === $out ? $text : $out );
		}

		/**
		 * Hash of a whole object's source: key => hash, order-independent, so
		 * "did this object's source change" is one comparison.
		 *
		 * @param array<string,string> $hashes Unit key => Uich_L10n_Hash::of().
		 * @return string
		 */
		public static function of_set( array $hashes ) {
			ksort( $hashes, SORT_STRING );
			$lines = array();
			foreach ( $hashes as $key => $hash ) {
				$lines[] = $key . '=' . $hash;
			}
			return substr( hash( 'sha256', self::VERSION . "\x1f" . implode( "\n", $lines ) ), 0, 32 );
		}

		/**
		 * Collapse whitespace (including no-break and zero-width spaces) and trim,
		 * the same rule as the Step 0 key guard.
		 *
		 * @param string $text Text.
		 * @return string
		 */
		public static function normalize( $text ) {
			$out = preg_replace( '/[\s\x{00A0}\x{200B}]+/u', ' ', $text );
			if ( null === $out ) {
				$out = preg_replace( '/\s+/', ' ', $text );
			}
			return trim( (string) $out );
		}
	}
}
