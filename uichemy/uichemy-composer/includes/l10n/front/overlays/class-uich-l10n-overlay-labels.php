<?php
/**
 * UiChemy Multilingual: post type, taxonomy and choice labels.
 *
 * Label units are option units (object 0, keys `lbl:…`) read from the overlay
 * bundle, so a secondary request pays no extra query for them.
 *
 *   - Post types and taxonomies defined in UiChemy Custom Fields: the
 *     `uich/register_post_type_args` / `uich/register_taxonomy_args` filters
 *     (class-uich-fields-register.php) get the translated `labels` entries and
 *     `description`. Labels the definition does not translate itself but that
 *     the field layer builds from the name ("All %s", "%s Archives", the menu
 *     name) get the translated name and singular name in place of the source
 *     ones. This reaches the archive title (post_type_archive_title), the
 *     document <title>, the feed channel title and menu items of the archive.
 *   - Choice labels of UiChemy Custom Fields: `uich/format_value`
 *     (uich-fields-field-api.php) for select / radio / checkbox / button_group
 *     fields, when the value printed is a choice label or a { value, label } pair
 *     (UiChemy formats a choice as its stored value; a site filter that prints
 *     the label is translated here).
 *   - Choice labels of ACF fields: `acf/load_field` (verified 2026-10-25 in
 *     ACF 6.8.10, includes/acf-field-functions.php:70, applied in
 *     acf_get_field() before the per-request field store; the select field's
 *     format_value() reads `choices` for return_format label / array, and so
 *     does get_field_object()), choice labels replaced in the loaded field only.
 *
 * Stored definitions and admin screens never change (secondary requests only).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Overlay_Labels' ) ) {

	/**
	 * Labels overlay.
	 */
	class Uich_L10n_Overlay_Labels implements Uich_L10n_Overlay {

		/**
		 * Choice field types.
		 */
		const CHOICES = array( 'select', 'radio', 'checkbox', 'button_group' );

		/**
		 * Label units read per language: lang => key => value.
		 *
		 * @var array<string,array<string,string>>
		 */
		private $units = array();

		/** {@inheritDoc} */
		public function object_type() {
			return 'option';
		}

		/**
		 * {@inheritDoc}
		 *
		 * @param string $lang Language code of the request.
		 */
		public function register( $lang ) {
			add_filter( 'uich/register_post_type_args', array( $this, 'post_type_args' ), 20, 2 );
			add_filter( 'uich/register_taxonomy_args', array( $this, 'taxonomy_args' ), 20, 2 );
			add_filter( 'uich/format_value', array( $this, 'format_value' ), PHP_INT_MAX, 2 );
			add_filter( 'acf/load_field', array( $this, 'acf_field' ), PHP_INT_MAX, 1 );
		}

		/**
		 * `uich/register_post_type_args`.
		 *
		 * @param array  $args Arguments for register_post_type().
		 * @param string $key  Post type key.
		 * @return array
		 */
		public function post_type_args( $args, $key = '' ) {
			return is_array( $args ) ? $this->apply( $args, $this->labels( 'pt', (string) $key ) ) : $args;
		}

		/**
		 * `uich/register_taxonomy_args`.
		 *
		 * @param array  $args Arguments for register_taxonomy().
		 * @param string $key  Taxonomy key.
		 * @return array
		 */
		public function taxonomy_args( $args, $key = '' ) {
			return is_array( $args ) ? $this->apply( $args, $this->labels( 'tax', (string) $key ) ) : $args;
		}

		/**
		 * Write translated labels into registration arguments.
		 *
		 * @param array                $args Arguments.
		 * @param array<string,string> $map  Label name => translation.
		 * @return array
		 */
		public static function apply( array $args, array $map ) {
			if ( ! $map ) {
				return $args;
			}
			$labels = isset( $args['labels'] ) ? (array) $args['labels'] : array();
			// The source name and singular name inside labels the field layer derived from them.
			$swap = array();
			foreach ( array( 'name', 'singular_name' ) as $which ) {
				if ( isset( $map[ $which ], $labels[ $which ] ) && is_string( $labels[ $which ] ) && '' !== trim( $labels[ $which ] ) ) {
					$swap[ $labels[ $which ] ] = $map[ $which ];
				}
			}
			$source = $labels;
			foreach ( $labels as $name => $text ) {
				if ( isset( $map[ $name ] ) ) {
					$labels[ $name ] = $map[ $name ];
				} elseif ( $swap && is_string( $text ) && '' !== $text ) {
					$labels[ $name ] = self::swap( $text, $swap );
				}
			}
			// The archive label names the archive in menus ("Projects Archives"): when the field layer
			// derived it from the name, derive it again from the translated name, through the template
			// in this request's locale; without a translation of the template's own words, the
			// translated name alone (never "Réalisations Archives").
			if ( isset( $map['name'], $source['archives'], $source['name'] ) && ! isset( $map['archives'] ) && is_string( $source['archives'] ) && is_string( $source['name'] ) ) {
				/* translators: %s: the content type name */
				$template = __( '%s Archives', 'uichemy' );
				if ( in_array( $source['archives'], array( sprintf( '%s Archives', $source['name'] ), sprintf( $template, $source['name'] ) ), true ) ) {
					$labels['archives'] = '%s Archives' !== $template ? sprintf( $template, $map['name'] ) : $map['name'];
				}
			}
			foreach ( $map as $name => $text ) {
				if ( 'description' !== $name && ! array_key_exists( $name, $labels ) ) {
					$labels[ $name ] = $text;
				}
			}
			$args['labels'] = $labels;
			if ( isset( $map['name'] ) && isset( $args['label'] ) ) {
				$args['label'] = $map['name'];
			}
			if ( isset( $map['description'] ) ) {
				$args['description'] = $map['description'];
			}
			return $args;
		}

		/**
		 * Replace whole-word source names in a derived label (longest first).
		 *
		 * @param string               $text Label.
		 * @param array<string,string> $swap Source => translation.
		 * @return string
		 */
		private static function swap( $text, array $swap ) {
			$keys = array_keys( $swap );
			usort(
				$keys,
				function ( $a, $b ) {
					return strlen( (string) $b ) - strlen( (string) $a );
				}
			);
			$alts = array();
			foreach ( $keys as $k ) {
				$alts[] = preg_quote( (string) $k, '/' );
			}
			$out = preg_replace_callback(
				'/(?<![\p{L}\p{N}])(?:' . implode( '|', $alts ) . ')(?![\p{L}\p{N}])/u',
				function ( $m ) use ( $swap ) {
					return isset( $swap[ $m[0] ] ) ? $swap[ $m[0] ] : $m[0];
				},
				$text
			);
			return is_string( $out ) ? $out : $text;
		}

		/**
		 * `uich/format_value` (last): a choice label printed by the site's own formatting.
		 *
		 * @param mixed $value Formatted value.
		 * @param array $field Field config.
		 * @return mixed
		 */
		public function format_value( $value, $field = array() ) {
			if ( ! is_array( $field ) || empty( $field['name'] ) || ! isset( $field['type'] ) || ! in_array( (string) $field['type'], self::CHOICES, true ) || '' === Uich_L10n_Overlays::lang() ) {
				return $value;
			}
			$choices = isset( $field['choices'] ) ? $field['choices'] : array();
			if ( class_exists( 'Uich_Field_Provider_Uichemy' ) && is_callable( array( 'Uich_Field_Provider_Uichemy', 'choices' ) ) ) {
				$choices = Uich_Field_Provider_Uichemy::choices( $choices );
			}
			$by_label = array();
			foreach ( is_array( $choices ) ? $choices : array() as $stored => $label ) {
				$text = $this->choice( 'uichemy', (string) $field['name'], (string) $stored );
				if ( '' !== $text && is_scalar( $label ) ) {
					$by_label[ (string) $label ] = $text;
				}
			}
			return $by_label ? self::relabel( $value, $by_label ) : $value;
		}

		/**
		 * Translate labels inside a formatted choice value: a label string, a { value, label }
		 * pair, or a list of either. Stored values (keys) are left as they are.
		 *
		 * @param mixed                $value    Value.
		 * @param array<string,string> $by_label Source label => translation.
		 * @return mixed
		 */
		public static function relabel( $value, array $by_label ) {
			if ( is_string( $value ) ) {
				return isset( $by_label[ $value ] ) ? $by_label[ $value ] : $value;
			}
			if ( ! is_array( $value ) ) {
				return $value;
			}
			if ( isset( $value['label'] ) && is_scalar( $value['label'] ) && array_key_exists( 'value', $value ) ) {
				$value['label'] = isset( $by_label[ (string) $value['label'] ] ) ? $by_label[ (string) $value['label'] ] : $value['label'];
				return $value;
			}
			foreach ( $value as $k => $item ) {
				if ( is_string( $item ) || is_array( $item ) ) {
					$value[ $k ] = self::relabel( $item, $by_label );
				}
			}
			return $value;
		}

		/**
		 * `acf/load_field` (last): choice labels of select, radio, checkbox and button group fields.
		 *
		 * @param mixed $field Field.
		 * @return mixed
		 */
		public function acf_field( $field ) {
			if ( ! is_array( $field ) || empty( $field['name'] ) || ! isset( $field['type'], $field['choices'] ) || ! is_array( $field['choices'] ) || ! in_array( (string) $field['type'], self::CHOICES, true ) || '' === Uich_L10n_Overlays::lang() ) {
				return $field;
			}
			if ( ! $this->has( 'lbl:ch:acf:' ) ) {
				return $field;
			}
			$path = self::acf_path( $field );
			foreach ( $field['choices'] as $stored => $label ) {
				$text = $this->choice( 'acf', $path, (string) $stored );
				if ( '' !== $text && is_scalar( $label ) ) {
					$field['choices'][ $stored ] = $text;
				}
			}
			return $field;
		}

		/**
		 * An ACF field's address without row keys: its name, after its parent fields' names.
		 *
		 * @param array $field Field.
		 * @return string
		 */
		private static function acf_path( array $field ) {
			$names  = array( (string) $field['name'] );
			$parent = isset( $field['parent'] ) ? $field['parent'] : 0;
			for ( $depth = 0; $depth < 3 && $parent && function_exists( 'acf_get_field' ); $depth++ ) {
				// A field group (its key, or its post ID) ends the walk; a parent field is a field post or key.
				if ( is_numeric( $parent ) ? 'acf-field' !== get_post_type( (int) $parent ) : 0 !== strpos( (string) $parent, 'field_' ) ) {
					break;
				}
				$up = acf_get_field( $parent );
				if ( ! is_array( $up ) || empty( $up['name'] ) || ( isset( $up['type'] ) && 'acf-field-group' === $up['type'] ) ) {
					break;
				}
				array_unshift( $names, (string) $up['name'] );
				$parent = isset( $up['parent'] ) ? $up['parent'] : 0;
			}
			return implode( '.', $names );
		}

		/**
		 * Translated labels of one post type or taxonomy: label name => text.
		 *
		 * @param string $scope  'pt' or 'tax'.
		 * @param string $object Key.
		 * @return array<string,string>
		 */
		public function labels( $scope, $object ) {
			$prefix = 'lbl:' . $scope . ':' . $object . '.';
			$out    = array();
			foreach ( $this->units() as $key => $text ) {
				if ( 0 === strpos( (string) $key, $prefix ) && '' !== trim( (string) $text ) ) {
					$out[ substr( (string) $key, strlen( $prefix ) ) ] = (string) $text;
				}
			}
			return $out;
		}

		/**
		 * One choice label's translation ('' when none).
		 *
		 * @param string $provider Provider slug.
		 * @param string $field    Field address without row keys.
		 * @param string $stored   Stored choice value.
		 * @return string
		 */
		public function choice( $provider, $field, $stored ) {
			$key   = Uich_L10n_Unit_Key::choice_label( $provider, $field, $stored );
			$units = $this->units();
			return '' !== $key && isset( $units[ $key ] ) ? (string) $units[ $key ] : '';
		}

		/**
		 * Whether any label unit starts with a prefix.
		 *
		 * @param string $prefix Key prefix.
		 * @return bool
		 */
		private function has( $prefix ) {
			foreach ( array_keys( $this->units() ) as $key ) {
				if ( 0 === strpos( (string) $key, $prefix ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * The request language's label units (from the overlay bundle: no query of its own).
		 *
		 * @return array<string,string>
		 */
		private function units() {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang ) {
				return array();
			}
			if ( ! isset( $this->units[ $lang ] ) ) {
				Uich_L10n_Units::prefetch_bundle( $lang );
				$this->units[ $lang ] = array();
				foreach ( Uich_L10n_Units::values( 'option', 0, $lang ) as $key => $text ) {
					if ( 0 === strpos( (string) $key, 'lbl:' ) ) {
						$this->units[ $lang ][ (string) $key ] = (string) $text;
					}
				}
			}
			return $this->units[ $lang ];
		}

		/**
		 * Forget the units read (a later language switch, tests).
		 *
		 * @return void
		 */
		public function reset() {
			$this->units = array();
		}
	}
}
