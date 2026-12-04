<?php
/**
 * UiChemy Multilingual: the unit key grammar.
 *
 * Grammar:
 *     key     := field | text | block | element | battr | option | string   (<= 160 bytes)
 *     field   := "f:" name                                      post_title, post_excerpt, slug, name, description
 *     base    := "f:base:" ( "pt" | "archive" | "tax" ) ":" object   f:base:pt:project, f:base:tax:product_cat
 *                                                               (translated address base, object_type 'option', object_id 0)
 *              | "f:meta:" meta_key [ "." path ]                 f:meta:_uichemy_seo.title
 *     text    := "t:" th [ "~" ctx ] [ "@" attr ]               t:9f3a1c2b4d5e, t:9f3a1c2b4d5e@alt, t:5d2e91aa07c1~8a1f2c3d
 *                                                               (a Composer text, named by its own words: th is the
 *                                                               hash of its canonical source value, Uich_L10n_Section_Units;
 *                                                               ~ctx only for a translation that differs under one heading)
 *     block   := "blk:" [ "x" ] n [ "@" attr ]                  blk:3, blk:7@alt (places inside one read of block content:
 *     battr   := "ba:" bid ":" apath ":" n [ "@" attr ]          the block readers map `t:` rows to them; never stored)
 *     option  := "opt:" option_name [ "." path ]                opt:blogname, opt:woocommerce_bacs_settings.title
 *     string  := "str:" hash                                    str:0f3a… (safety-net string, object_type 'string')
 *     cfield  := "fld:" provider ":" name ( "." seg )* [ "#" n ] [ "@" attr ]
 *                                                               fld:uichemy:summary, fld:acf:team.0.role, fld:jet:faq.item-0.answer#1
 *                                                               (custom-field value of a post)
 *     override := "ovr:" uid ":" tkey "@" ( "src" | "href" | "hide" )   ovr:img:504@src, ovr:t:9f3a1c2b4d5e@hide
 *                                                               (per-language override of a Composer image (uid `img`, its
 *                                                               attachment ID), of a Composer element by its text (uid `t`,
 *                                                               the hash of its plain text), of a whole section (key
 *                                                               `_section`) or of a block image; never sent to an engine)
 *     label   := "lbl:" ( "pt" | "tax" ) ":" object "." label   lbl:pt:project.name, lbl:tax:skill.singular_name
 *              | "lbl:ch:" provider ":" name ( "." seg )* "." h  lbl:ch:uichemy:service.3f9a0c1b2d (choice label)
 *                                                               (labels live on object_type 'option', object_id 0)
 *
 *     uid   = [A-Za-z0-9_-]{1,64}       Composer section uid
 *     tkey  = [A-Za-z0-9_-]{1,32}       override handle, compared lowercased
 *     th    = [0-9a-f]{12}              first 12 hex of Uich_L10n_Hash::of() of the canonical source value
 *     ctx   = [0-9a-f]{8}               first 8 hex of Uich_L10n_Hash::of() of the heading the text is under
 *     attr  = alt | title | aria-label | placeholder | value
 *     n     = 0-based index of a translatable unit in non-Composer block content, document order
 *             (element: in one native Elementor widget setting); "x" counts the units of the blocks
 *             read since the merge branch (Custom HTML, captions…) apart, so older keys keep their n
 *     eid   = [A-Za-z0-9_-]{1,40}       Elementor element id
 *     setting = name | name "." item "." name   a widget setting, or a setting of one repeater item
 *             (name = [A-Za-z0-9_-]{1,64}, item = repeater item _id, [A-Za-z0-9_-]{1,40})
 *     bid   = block `block_id` [A-Za-z0-9_-]{1,40}
 *     apath = name | name "." item "." name | "html"   a block attribute, a field of a list item, or the block's own markup
 *             (name = [A-Za-z][A-Za-z0-9_-]{0,63}, item = the item's `_key` or its 0-based position, [A-Za-z0-9_-]{1,40})
 *     path  = segment ( "." segment )*, segment = [A-Za-z0-9_-]+
 *     hash  = [0-9a-f]{32}              Uich_L10n_Hash::of() of the string's source text
 *     provider = [a-z]{2,12}            field provider slug (uichemy | acf | jet)
 *     name  = [A-Za-z0-9_-]{1,64}       top-level field name
 *     seg   = [A-Za-z0-9_-]{1,64}       row key (0, 1, item-0) or sub-field name
 *     #n    = 0-based unit index inside an HTML field value (wysiwyg); absent for a plain value
 *     object = [a-z0-9_-]{1,32}         post type or taxonomy key; label = [a-z0-9_]{1,40}
 *     h     = [0-9a-f]{10}              first 10 hex of md5( choice value )
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Unit_Key' ) ) {

	/**
	 * Build, parse and validate unit keys.
	 */
	class Uich_L10n_Unit_Key {

		/**
		 * Longest key (fits the units table's unique index).
		 */
		const MAX = 160;

		/**
		 * Named fields.
		 */
		const FIELDS = array( 'post_title', 'post_excerpt', 'post_content', 'slug', 'name', 'description' );

		/**
		 * Attributes a section or block unit may address.
		 */
		const ATTRS = array( 'alt', 'title', 'aria-label', 'placeholder', 'value' );

		/**
		 * Label scopes: post type, taxonomy, choice of a field.
		 */
		const LABEL_SCOPES = array( 'pt', 'tax', 'ch' );

		/**
		 * A Composer text unit key: named by the text itself.
		 *
		 * @param string $value Canonical source value (Uich_L10n_Section_Units::canonical()).
		 * @param string $attr  Attribute, '' for the text.
		 * @param string $ctx   Heading context (self::context()), '' for every place of the text.
		 * @return string '' when invalid.
		 */
		public static function text( $value, $attr = '', $ctx = '' ) {
			return self::valid_or_empty( 't:' . self::text_hash( $value ) . ( '' === (string) $ctx ? '' : '~' . $ctx ) . ( '' === $attr ? '' : '@' . $attr ) );
		}

		/**
		 * The 12-hex name of a text (its canonical value).
		 *
		 * @param string $value Canonical value.
		 * @return string
		 */
		public static function text_hash( $value ) {
			return substr( Uich_L10n_Hash::of( (string) $value ), 0, 12 );
		}

		/**
		 * The 8-hex context of the heading a text is under ('' for none).
		 *
		 * @param string $heading Canonical text of that heading.
		 * @return string
		 */
		public static function context( $heading ) {
			return '' === (string) $heading ? '' : substr( Uich_L10n_Hash::of( (string) $heading ), 0, 8 );
		}

		/**
		 * The same text key for every place of the text (no heading context).
		 *
		 * @param string $key Text key.
		 * @return string
		 */
		public static function text_base( $key ) {
			return (string) preg_replace( '/~[0-9a-f]{8}(?=@|$)/', '', (string) $key );
		}

		/**
		 * The source text a key translates, from an extraction: a heading-specific text key
		 * (`t:{hash}~{ctx}`) translates the text of `t:{hash}`.
		 *
		 * @param array<string,string> $units Extraction: key => source text.
		 * @param string               $key   Unit key.
		 * @return string|null Null when the source has no such text.
		 */
		public static function source_in( array $units, $key ) {
			$key = (string) $key;
			if ( isset( $units[ $key ] ) ) {
				return (string) $units[ $key ];
			}
			if ( 0 === strpos( $key, 't:' ) && false !== strpos( $key, '~' ) ) {
				$base = self::text_base( $key );
				return isset( $units[ $base ] ) ? (string) $units[ $base ] : null;
			}
			return null;
		}

		/**
		 * Units named by place (a reader's own keys: `el:`, `blk:`, `ba:`) named by their words
		 * instead (`t:{hash}[@attr]`): what is stored. The first place of a text gives its value.
		 *
		 * @param array<string,string> $placed Place key => canonical value.
		 * @return array<string,string>
		 */
		public static function by_words( array $placed ) {
			$out = array();
			foreach ( $placed as $key => $value ) {
				$p  = self::parse( (string) $key );
				$hk = self::text( (string) $value, $p ? (string) $p['attr'] : '' );
				if ( '' !== $hk && ! isset( $out[ $hk ] ) ) {
					$out[ $hk ] = (string) $value;
				}
			}
			return $out;
		}

		/**
		 * The values a reader writes, by its own place keys: each place takes the value stored for
		 * its text (`t:{hash}`), and place keys given as they are (an editor putting the original
		 * back) are kept.
		 *
		 * @param array<string,string> $placed Place key => canonical source value (the reader's units now).
		 * @param array<string,string> $values Stored values (any keys).
		 * @param string[]             $kinds  Place key kinds kept as given ('el', 'blk', 'ba').
		 * @return array<string,string>
		 */
		public static function to_places( array $placed, array $values, array $kinds ) {
			$plan = array();
			$has  = false;
			foreach ( $values as $key => $value ) {
				$key = (string) $key;
				if ( 0 === strpos( $key, 't:' ) ) {
					$has = true;
					continue;
				}
				$p = self::parse( $key );
				if ( $p && in_array( $p['kind'], $kinds, true ) ) {
					$plan[ $key ] = (string) $value;
				}
			}
			if ( $has ) {
				foreach ( $placed as $key => $source ) {
					$p  = self::parse( (string) $key );
					$hk = self::text( (string) $source, $p ? (string) $p['attr'] : '' );
					if ( '' !== $hk && isset( $values[ $hk ] ) && ! isset( $plan[ $key ] ) ) {
						$plan[ $key ] = (string) $values[ $hk ];
					}
				}
			}
			return $plan;
		}

		/**
		 * A block unit key.
		 *
		 * @param int    $n    Unit index.
		 * @param string $attr Attribute, '' for the text.
		 * @param string $set  '' or 'x' (Uich_L10n_Block_Units::EXTRA, counted apart).
		 * @return string
		 */
		public static function block( $n, $attr = '', $set = '' ) {
			return self::valid_or_empty( 'blk:' . ( 'x' === $set ? 'x' : '' ) . (int) $n . ( '' === $attr ? '' : '@' . $attr ) );
		}

		/**
		 * A unit key of a block that carries a block key (Uich_L10n_Block_Keys).
		 *
		 * @param string $bkey Block key.
		 * @param int    $i    Unit index inside that block.
		 * @param string $attr Attribute, '' for the text.
		 * @return string
		 */
		public static function keyed_block( $bkey, $i, $attr = '' ) {
			return self::valid_or_empty( 'blk:' . strtolower( (string) $bkey ) . '.' . (int) $i . ( '' === $attr ? '' : '@' . $attr ) );
		}

		/**
		 * A native Elementor widget unit key.
		 *
		 * @param string $eid     Element id.
		 * @param string $setting Setting name, or "repeater.item_id.setting".
		 * @param int    $n       Unit index in the setting's value.
		 * @param string $attr    Attribute, '' for the text.
		 * @return string
		 */
		public static function element( $eid, $setting, $n, $attr = '' ) {
			return self::valid_or_empty( 'el:' . $eid . ':' . $setting . ':' . (int) $n . ( '' === $attr ? '' : '@' . $attr ) );
		}

		/**
		 * A block attribute unit key.
		 *
		 * @param string $bid  Block id (`block_id`).
		 * @param string $path Attribute, "list.index.field", or "html".
		 * @param int    $n    Unit index in the value.
		 * @param string $attr Attribute, '' for the text.
		 * @return string
		 */
		public static function block_attr( $bid, $path, $n, $attr = '' ) {
			return self::valid_or_empty( 'ba:' . $bid . ':' . $path . ':' . (int) $n . ( '' === $attr ? '' : '@' . $attr ) );
		}

		/**
		 * A field key.
		 *
		 * @param string $name Field name.
		 * @return string
		 */
		public static function field( $name ) {
			return self::valid_or_empty( 'f:' . $name );
		}

		/**
		 * A meta field key.
		 *
		 * @param string $meta_key Meta key.
		 * @param string $path     Dot path inside an array value, '' for a scalar.
		 * @return string
		 */
		public static function meta( $meta_key, $path = '' ) {
			return self::valid_or_empty( 'f:meta:' . $meta_key . ( '' === $path ? '' : '.' . $path ) );
		}

		/**
		 * An option key.
		 *
		 * @param string $name Option name.
		 * @param string $path Dot path, '' for a scalar.
		 * @return string
		 */
		public static function option( $name, $path = '' ) {
			return self::valid_or_empty( 'opt:' . $name . ( '' === $path ? '' : '.' . $path ) );
		}

		/**
		 * A safety-net string key: the hash of its source text.
		 *
		 * @param string $source Source text (any form: hashed as Uich_L10n_Hash::of()).
		 * @return string
		 */
		public static function string_key( $source ) {
			// Always valid (32 hex): no grammar check, which costs more than the hash (500 per page).
			return 'str:' . Uich_L10n_Hash::of( (string) $source );
		}

		/**
		 * A custom-field unit key.
		 *
		 * @param string       $provider Provider slug (uichemy, acf, jet).
		 * @param string       $name     Top-level field name.
		 * @param string|array $path     Row keys and sub-field names below it ('' or [] for a top-level value).
		 * @param int          $n        Unit index inside an HTML value, -1 for a plain value.
		 * @param string       $attr     Attribute of that unit, '' for its text.
		 * @return string '' when invalid (too long, bad characters).
		 */
		public static function custom_field( $provider, $name, $path = '', $n = -1, $attr = '' ) {
			$path = is_array( $path ) ? implode( '.', array_map( 'strval', $path ) ) : (string) $path;
			return self::valid_or_empty( 'fld:' . $provider . ':' . $name . ( '' === $path ? '' : '.' . $path ) . ( (int) $n >= 0 ? '#' . (int) $n : '' ) . ( '' === $attr ? '' : '@' . $attr ) );
		}

		/**
		 * A post type or taxonomy label key.
		 *
		 * @param string $scope  'pt' or 'tax'.
		 * @param string $object Post type or taxonomy key.
		 * @param string $label  Label name (name, singular_name, menu_name, archives, description, ...).
		 * @return string
		 */
		public static function label( $scope, $object, $label ) {
			return self::valid_or_empty( 'lbl:' . $scope . ':' . $object . '.' . $label );
		}

		/**
		 * A choice-label key: the label a select / radio / checkbox shows for one stored value.
		 *
		 * @param string $provider Provider slug.
		 * @param string $field    Field name, with sub-field names for a field inside a repeater (no row keys).
		 * @param string $value    The stored choice value.
		 * @return string
		 */
		public static function choice_label( $provider, $field, $value ) {
			return self::valid_or_empty( 'lbl:ch:' . $provider . ':' . $field . '.' . substr( md5( (string) $value ), 0, 10 ) );
		}

		/**
		 * Whether a key matches the grammar.
		 *
		 * @param string $key Key.
		 * @return bool
		 */
		public static function is_valid( $key ) {
			return null !== self::parse( $key );
		}

		/**
		 * Parse a key.
		 *
		 * @param string $key Key.
		 * @return array|null {
		 *     kind: 'field'|'meta'|'t'|'blk'|'el'|'ba'|'opt'|'str'|'fld'|'lbl'|'base',
		 *     name: string (field name, meta key, option name, an element's setting, or a string hash;
		 *           fld: top-level field name; lbl: post type / taxonomy key, or the field path of a choice label),
		 *     path: string (fld: row keys and sub-field names; lbl: label name, or the 10-hex choice hash),
		 *     uid: string, key: string (for blk: '' or 'x'), n: int, attr: string,
		 *     provider: string (fld, lbl:ch), scope: string (lbl: pt|tax|ch; base: pt|archive|tax),
		 * }
		 */
		public static function parse( $key ) {
			if ( ! is_string( $key ) || '' === $key || strlen( $key ) > self::MAX ) {
				return null;
			}
			$base  = array(
				'kind'     => '',
				'name'     => '',
				'path'     => '',
				'uid'      => '',
				'key'      => '',
				'n'        => -1,
				'attr'     => '',
				'provider' => '',
				'scope'    => '',
				'ctx'      => '',
			);
			$attrs = implode( '|', array_map( 'preg_quote', self::ATTRS ) );

			if ( preg_match( '/^t:([0-9a-f]{12})(?:~([0-9a-f]{8}))?(?:@(' . $attrs . '))?$/D', $key, $m ) ) {
				return array_merge(
					$base,
					array(
						'kind' => 't',
						'key'  => $m[1], // The text's hash.
						'ctx'  => isset( $m[2] ) ? $m[2] : '',
						'attr' => isset( $m[3] ) ? $m[3] : '',
					)
				);
			}
			if ( preg_match( '/^ovr:([A-Za-z0-9_-]{1,64}):([A-Za-z0-9_-]{1,32})@(src|href|hide)$/D', $key, $m ) ) {
				return array_merge(
					$base,
					array(
						'kind' => 'ovr',
						'uid'  => $m[1],
						'key'  => $m[2],
						'attr' => $m[3],
					)
				);
			}
			if ( preg_match( '/^blk:(x?)(0|[1-9][0-9]{0,5})(?:@(' . $attrs . '))?$/D', $key, $m ) ) {
				return array_merge(
					$base,
					array(
						'kind' => 'blk',
						'key'  => $m[1], // '' or 'x': which counter n belongs to.
						'n'    => (int) $m[2],
						'attr' => isset( $m[3] ) ? $m[3] : '',
					)
				);
			}
			if ( preg_match( '/^blk:([a-wyz][a-z0-9]{3,7})\.(0|[1-9][0-9]{0,4})(?:@(' . $attrs . '))?$/D', $key, $m ) ) {
				return array_merge(
					$base,
					array(
						'kind'  => 'blk',
						'block' => $m[1], // The block key (metadata.uichT); n counts the units of that block.
						'n'     => (int) $m[2],
						'attr'  => isset( $m[3] ) ? $m[3] : '',
					)
				);
			}
			if ( preg_match( '/^el:([A-Za-z0-9_-]{1,40}):([A-Za-z0-9_-]{1,64}(?:\.[A-Za-z0-9_-]{1,40}\.[A-Za-z0-9_-]{1,64})?):(0|[1-9][0-9]{0,4})(?:@(' . $attrs . '))?$/D', $key, $m ) ) {
				return array_merge(
					$base,
					array(
						'kind' => 'el',
						'uid'  => $m[1],
						'name' => $m[2],
						'n'    => (int) $m[3],
						'attr' => isset( $m[4] ) ? $m[4] : '',
					)
				);
			}
			if ( preg_match( '/^ba:([A-Za-z0-9_-]{1,40}):([A-Za-z][A-Za-z0-9_-]{0,63}(?:\.[A-Za-z0-9_-]{1,40}\.[A-Za-z][A-Za-z0-9_-]{0,63})?):(0|[1-9][0-9]{0,4})(?:@(' . $attrs . '))?$/D', $key, $m ) ) {
				return array_merge(
					$base,
					array(
						'kind' => 'ba',
						'uid'  => $m[1],
						'name' => $m[2],
						'n'    => (int) $m[3],
						'attr' => isset( $m[4] ) ? $m[4] : '',
					)
				);
			}
			if ( preg_match( '/^str:([0-9a-f]{32})$/D', $key, $m ) ) {
				return array_merge(
					$base,
					array(
						'kind' => 'str',
						'name' => $m[1],
					)
				);
			}
			if ( 0 === strpos( $key, 'fld:' ) && preg_match( '/^fld:([a-z]{2,12}):([A-Za-z0-9_-]{1,64})((?:\.[A-Za-z0-9_-]{1,64})*)(?:#(0|[1-9][0-9]{0,4}))?(?:@(' . $attrs . '))?$/D', $key, $m ) ) {
				return array_merge(
					$base,
					array(
						'kind'     => 'fld',
						'provider' => $m[1],
						'name'     => $m[2],
						'path'     => '' === $m[3] ? '' : substr( $m[3], 1 ),
						'n'        => isset( $m[4] ) && '' !== $m[4] ? (int) $m[4] : -1,
						'attr'     => isset( $m[5] ) ? $m[5] : '',
					)
				);
			}
			if ( 0 === strpos( $key, 'lbl:' ) ) {
				if ( preg_match( '/^lbl:(pt|tax):([a-z0-9_-]{1,32})\.([a-z0-9_]{1,40})$/D', $key, $m ) ) {
					return array_merge(
						$base,
						array(
							'kind'  => 'lbl',
							'scope' => $m[1],
							'name'  => $m[2],
							'path'  => $m[3],
						)
					);
				}
				if ( preg_match( '/^lbl:ch:([a-z]{2,12}):([A-Za-z0-9_-]{1,64}(?:\.[A-Za-z0-9_-]{1,64})*)\.([0-9a-f]{10})$/D', $key, $m ) ) {
					return array_merge(
						$base,
						array(
							'kind'     => 'lbl',
							'scope'    => 'ch',
							'provider' => $m[1],
							'name'     => $m[2],
							'path'     => $m[3],
						)
					);
				}
				return null;
			}
			if ( 0 === strpos( $key, 'f:base:' ) ) {
				// Translated address base: f:base:pt:{type}, f:base:archive:{type}, f:base:tax:{taxonomy}.
				return preg_match( '/^f:base:(pt|archive|tax):([a-z0-9_-]{1,32})$/D', $key, $m ) ? array_merge(
					$base,
					array(
						'kind'  => 'base',
						'scope' => $m[1],
						'name'  => $m[2],
					)
				) : null;
			}
			$path = '(?:\.([A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*))?';
			if ( preg_match( '/^f:meta:([A-Za-z0-9_-]{1,100})' . $path . '$/D', $key, $m ) ) {
				return array_merge(
					$base,
					array(
						'kind' => 'meta',
						'name' => $m[1],
						'path' => isset( $m[2] ) ? $m[2] : '',
					)
				);
			}
			if ( preg_match( '/^f:([a-z_]+)$/D', $key, $m ) && in_array( $m[1], self::FIELDS, true ) ) {
				return array_merge(
					$base,
					array(
						'kind' => 'field',
						'name' => $m[1],
					)
				);
			}
			if ( preg_match( '/^opt:([A-Za-z0-9_-]{1,100})' . $path . '$/D', $key, $m ) ) {
				return array_merge(
					$base,
					array(
						'kind' => 'opt',
						'name' => $m[1],
						'path' => isset( $m[2] ) ? $m[2] : '',
					)
				);
			}
			return null;
		}

		/**
		 * The key, or '' when it does not match the grammar.
		 *
		 * @param string $key Key.
		 * @return string
		 */
		private static function valid_or_empty( $key ) {
			return self::is_valid( $key ) ? $key : '';
		}
	}
}
