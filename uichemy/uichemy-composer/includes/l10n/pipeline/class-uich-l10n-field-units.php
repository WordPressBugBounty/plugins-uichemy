<?php
/**
 * UiChemy Multilingual: custom-field units of a post, read and written.
 *
 * Built on Uich_L10n_Fields::leaves() (core): every text value of a custom
 * field (UiChemy Custom Fields, ACF, JetEngine; inside repeaters and groups
 * too) is a unit `fld:{provider}:{name}[.{row}.{sub}]`; a rich-text value
 * (wysiwyg, or any text value holding tags) gives one unit per element, the
 * way Composer sections and classic content do: `…#{n}` for the text of the
 * n-th unit and `…#{n}@{attr}` for its attributes (Uich_L10n_Section_Units,
 * so links keep their href and attributes come from the source).
 *
 * build() gives the meta values a page shows in a language (read at render,
 * Uich_L10n_Overlay_Posts; nothing is written): the source's stored value with
 * each translated leaf put in its place (structure, numbers, URLs, keys,
 * relations and unknown values kept as they are: one page for every language,
 * so a related post is the same post in every language).
 *
 * WYSIWYG values are read the way they are shown:
 * through wpautop(), which the field plugins run at render (UiChemy
 * `uich/the_content`, ACF `acf_the_content`), so a value saved without
 * paragraph tags (TinyMCE's removep) gives the same units.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Field_Units' ) ) {

	/**
	 * Custom-field units.
	 */
	class Uich_L10n_Field_Units {

		/**
		 * Wrapper that makes text outside any element of a rich value a unit.
		 */
		const WRAP_OPEN  = '<div>';
		const WRAP_CLOSE = '</div>';

		/**
		 * Units of a post's custom fields: key => canonical value.
		 *
		 * @param int $post_id Post ID.
		 * @return array<string,string>
		 */
		public static function units( $post_id ) {
			$out = array();
			if ( ! class_exists( 'Uich_L10n_Fields' ) ) {
				return $out;
			}
			foreach ( Uich_L10n_Fields::leaves( (int) $post_id ) as $leaf ) {
				if ( 'text' === $leaf['kind'] ) {
					$out[ $leaf['key'] ] = (string) $leaf['value'];
				} elseif ( 'html' === $leaf['kind'] ) {
					foreach ( self::html_units( $leaf['key'], self::rich( $leaf ) ) as $key => $value ) {
						$out[ $key ] = $value;
					}
				}
			}
			return $out;
		}

		/**
		 * The field meta a page shows in a language: the source's values with
		 * the translated leaves applied.
		 *
		 * @param int                  $source_id Source post ID.
		 * @param string               $lang      Language code.
		 * @param array<string,string> $values    Usable unit values (Uich_L10n_Pipeline::usable()).
		 * @param array|null           $targets   Filled with the post IDs the source's relation fields
		 *                                        reference: ID => true (by reference).
		 * @return array<string,mixed> meta key => value (single-row meta keys only).
		 */
		public static function build( $source_id, $lang, array $values, &$targets = null ) {
			$out     = array();
			$targets = array();
			if ( ! class_exists( 'Uich_L10n_Fields' ) ) {
				return $out;
			}
			foreach ( Uich_L10n_Fields::leaves( (int) $source_id ) as $leaf ) {
				if ( 'relation' === $leaf['kind'] ) {
					foreach ( (array) $leaf['value'] as $target ) {
						$targets[ (int) $target ] = true;
					}
				}
				$meta_key = (string) $leaf['meta_key'];
				if ( ! array_key_exists( $meta_key, $out ) ) {
					$rows = get_post_meta( (int) $source_id, $meta_key, false );
					if ( 1 !== count( $rows ) ) {
						continue; // Multi-row meta is copied row by row, never rebuilt.
					}
					$out[ $meta_key ] = $rows[0];
				}
				$next = self::leaf_value( $leaf, $values, (string) $lang );
				if ( null !== $next ) {
					$out[ $meta_key ] = Uich_L10n_Fields::set_at( $out[ $meta_key ], $leaf['at'], $next );
				}
			}
			return $out;
		}

		/**
		 * Field label and type of every text leaf of a post, by leaf key (no
		 * `#n` / `@attr`): what the engine is told about a `fld:` unit.
		 * Labels are the site owner's data, sent as data.
		 *
		 * @param int $post_id Source post ID.
		 * @return array<string,array{label:string,type:string}>
		 */
		public static function labels_for( $post_id ) {
			$out = array();
			if ( ! class_exists( 'Uich_L10n_Fields' ) ) {
				return $out;
			}
			foreach ( Uich_L10n_Fields::leaves( (int) $post_id ) as $leaf ) {
				if ( 'relation' === $leaf['kind'] ) {
					continue;
				}
				$out[ (string) $leaf['key'] ] = array(
					'label' => wp_strip_all_tags( (string) $leaf['label'] ),
					'type'  => (string) $leaf['type'],
				);
			}
			return $out;
		}

		/**
		 * The leaf key of a `fld:` unit key (without `#n` and `@attr`).
		 *
		 * @param string $key Unit key.
		 * @return string '' when the key is not a custom-field key.
		 */
		public static function leaf_key( $key ) {
			$parsed = Uich_L10n_Unit_Key::parse( (string) $key );
			if ( ! $parsed || 'fld' !== $parsed['kind'] ) {
				return '';
			}
			return Uich_L10n_Unit_Key::custom_field( $parsed['provider'], $parsed['name'], $parsed['path'] );
		}

		/**
		 * The units of one rich-text value.
		 *
		 * @param string $base  Leaf key (no #n).
		 * @param string $value Stored HTML.
		 * @return array<string,string>
		 */
		public static function html_units( $base, $value ) {
			$out    = array();
			$parsed = Uich_L10n_Unit_Key::parse( (string) $base );
			if ( ! $parsed || 'fld' !== $parsed['kind'] ) {
				return $out;
			}
			$read = Uich_L10n_Section_Units::read( self::WRAP_OPEN . $value . self::WRAP_CLOSE );
			foreach ( $read['units'] as $i => $unit ) {
				foreach ( Uich_L10n_Section_Units::unit_values( $unit ) as $attr => $text ) {
					$key = Uich_L10n_Unit_Key::custom_field( $parsed['provider'], $parsed['name'], $parsed['path'], (int) $i, (string) $attr );
					if ( '' !== $key ) {
						$out[ $key ] = $text;
					}
				}
			}
			return $out;
		}

		/**
		 * A leaf's value in the language, or null to keep the stored one.
		 *
		 * @param array  $leaf   Leaf (Uich_L10n_Fields::leaves()).
		 * @param array  $values Unit values.
		 * @param string $lang   Language code (unused: kept for callers).
		 * @return mixed|null
		 */
		private static function leaf_value( array $leaf, array $values, $lang ) {
			$key = (string) $leaf['key'];
			if ( 'text' === $leaf['kind'] ) {
				return isset( $values[ $key ] ) && is_string( $values[ $key ] ) && '' !== trim( $values[ $key ] ) ? $values[ $key ] : null;
			}
			if ( 'html' === $leaf['kind'] ) {
				return self::apply_html( $key, self::writable( $leaf ), $values );
			}
			return null;
		}

		/**
		 * Apply the units of one rich-text value.
		 *
		 * @param string $base   Leaf key.
		 * @param string $html   Stored HTML.
		 * @param array  $values Unit values.
		 * @return string|null Null when nothing applies.
		 */
		private static function apply_html( $base, $html, array $values ) {
			$parsed = Uich_L10n_Unit_Key::parse( $base );
			if ( ! $parsed ) {
				return null;
			}
			$wrapped = self::WRAP_OPEN . $html . self::WRAP_CLOSE;
			$read    = Uich_L10n_Section_Units::read( $wrapped );
			$plan    = array();
			foreach ( $read['units'] as $i => $unit ) {
				foreach ( array_keys( Uich_L10n_Section_Units::unit_values( $unit ) ) as $attr ) {
					$key = Uich_L10n_Unit_Key::custom_field( $parsed['provider'], $parsed['name'], $parsed['path'], (int) $i, (string) $attr );
					if ( '' !== $key && isset( $values[ $key ] ) && is_string( $values[ $key ] ) ) {
						$plan[ $unit['ord'] ][ (string) $attr ] = $values[ $key ];
					}
				}
			}
			if ( ! $plan ) {
				return null;
			}
			$next = Uich_L10n_Section_Units::write( $wrapped, $read, $plan );
			$open = strlen( self::WRAP_OPEN );
			$shut = strlen( self::WRAP_CLOSE );
			if ( strlen( $next ) < $open + $shut || self::WRAP_OPEN !== substr( $next, 0, $open ) || self::WRAP_CLOSE !== substr( $next, -$shut ) ) {
				return null; // The wrapper must come back untouched; else keep the source.
			}
			return substr( $next, $open, -$shut );
		}

		/**
		 * The HTML of a rich-text leaf as it is read and written: a WYSIWYG
		 * value through wpautop() (what its field plugin prints), any other
		 * text value holding tags as stored (wpautop would add tags a textarea
		 * never shows).
		 *
		 * @param array $leaf Leaf (Uich_L10n_Fields::leaves()).
		 * @return string
		 */
		public static function rich( array $leaf ) {
			$value = is_string( $leaf['value'] ) ? $leaf['value'] : '';
			return self::is_wysiwyg( $leaf ) ? self::autop( $value ) : $value;
		}

		/**
		 * The HTML a rich-text leaf's units are written into: the stored value
		 * when reading it through wpautop() gives the same units and markup
		 * (the page then keeps the source's own formatting byte for byte),
		 * else the wpautop() form (a value saved by the classic editor, whose
		 * paragraphs only exist once formatted).
		 *
		 * @param array $leaf Leaf.
		 * @return string
		 */
		private static function writable( array $leaf ) {
			$raw  = is_string( $leaf['value'] ) ? $leaf['value'] : '';
			$read = self::rich( $leaf );
			if ( $read === $raw ) {
				return $raw;
			}
			$key  = (string) $leaf['key'];
			$same = self::html_units( $key, $raw ) === self::html_units( $key, $read )
				&& Uich_L10n_Section_Units::shape( array( 'raw_html' => self::WRAP_OPEN . $raw . self::WRAP_CLOSE ) ) === Uich_L10n_Section_Units::shape( array( 'raw_html' => self::WRAP_OPEN . $read . self::WRAP_CLOSE ) );
			return $same ? $raw : $read;
		}

		/**
		 * Whether a leaf is a WYSIWYG field (provider type).
		 *
		 * @param array $leaf Leaf.
		 * @return bool
		 */
		private static function is_wysiwyg( array $leaf ) {
			return isset( $leaf['type'] ) && in_array( (string) $leaf['type'], Uich_L10n_Fields::HTML_TYPES, true );
		}

		/**
		 * The `wpautop()` of a WYSIWYG value (blank values unchanged).
		 *
		 * @param string $html Stored HTML.
		 * @return string
		 */
		private static function autop( $html ) {
			return '' === trim( (string) $html ) || ! function_exists( 'wpautop' ) ? (string) $html : wpautop( (string) $html );
		}
	}
}
