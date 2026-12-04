<?php
/**
 * UiChemy Multilingual: custom fields and labels for the admin.
 *
 *   - catalog(): every custom field of each translated page type, grouped by
 *     post type, provider and field group, with how it is handled (translated,
 *     same in every language, the same related post) and the site owner's
 *     override;
 *   - save(): per-field overrides "translate" / "copy" (= same in every
 *     language) through Uich_L10n_Fields::save_overrides() (option
 *     `uich_l10n_fields`, not autoloaded); refuses unknown fields and a mode a
 *     field cannot take;
 *   - unit_label(): plain names for `fld:` and `lbl:` rows of the
 *     Translations list ("Steps › Row 2 › Step").
 *
 * Callers check permissions (REST, Abilities). Values are text: nothing here
 * accepts or returns code.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Admin_Fields' ) ) {

	/**
	 * Custom fields screens.
	 */
	class Uich_L10n_Admin_Fields {

		/**
		 * Default modes a site owner may turn to "copy" (same in every language).
		 */
		const COPYABLE = array( 'text', 'html', 'link', 'rows', 'group' );

		/**
		 * Memo: post ID => field path => definition.
		 *
		 * @var array
		 */
		private static $defs = array();

		/**
		 * Providers as people know them.
		 *
		 * @return array<string,string>
		 */
		public static function providers() {
			return array(
				'uichemy' => __( 'UiChemy Custom Fields', 'uichemy' ),
				'acf'     => 'ACF',
				'jet'     => 'JetEngine',
			);
		}

		/**
		 * Whether the field layer can be read.
		 *
		 * @return bool
		 */
		public static function available() {
			return class_exists( 'Uich_L10n_Fields' ) && Uich_L10n_Fields::available();
		}

		/*
		 * ------------------------------------------------------------------
		 * Catalog and overrides
		 * ------------------------------------------------------------------
		 */

		/**
		 * The field list of the translated page types, and of WooCommerce
		 * products.
		 *
		 * @param string $post_type One post type ('' = every translated one).
		 * @return array|WP_Error {
		 *     available: bool, providers: string[] (active), media: bool,
		 *     types: [ { name, label, sample, groups: [ { provider, provider_label, title, fields: [ row ] } ] } ],
		 *     overrides: { address: mode },
		 * }
		 */
		public static function catalog( $post_type = '' ) {
			$post_type = (string) $post_type;
			$types     = self::field_types();
			if ( '' !== $post_type ) {
				if ( ! in_array( $post_type, $types, true ) ) {
					return Uich_L10n_Admin_Objects::error( 'uich_l10n_post_type', __( 'This content type is not translated.', 'uichemy' ), 400 );
				}
				$types = array( $post_type );
			}
			$out = array(
				'available' => self::available(),
				'providers' => self::available() ? Uich_L10n_Fields::active_providers() : array(),
				'media'     => Uich_L10n_Languages::media(),
				'types'     => array(),
				'overrides' => self::available() ? (object) Uich_L10n_Fields::overrides() : new stdClass(),
			);
			if ( ! $out['available'] ) {
				return $out;
			}
			$per_language = Uich_L10n_Languages::post_types();
			foreach ( $types as $type ) {
				$pto    = get_post_type_object( $type );
				$sample = self::sample( $type );
				$groups = $sample ? self::groups( $type, $sample ) : array();
				if ( ! $groups && 'product_variation' === $type ) {
					continue; // Variations are listed only when field groups reach them.
				}
				$out['types'][] = array(
					'name'     => $type,
					'label'    => $pto ? (string) $pto->labels->name : $type,
					'sample'   => $sample,
					'in_place' => ! in_array( $type, $per_language, true ),
					'groups'   => $groups,
				);
			}
			return $out;
		}

		/**
		 * Post types whose custom fields are translated: page types, then
		 * WooCommerce products and variations (one item in every
		 * language, their field values shown translated, Uich_L10n_Woo_Fields).
		 *
		 * @return string[]
		 */
		private static function field_types() {
			$types = Uich_L10n_Languages::post_types();
			if ( class_exists( 'Uich_L10n_Woo_Fields' ) ) {
				foreach ( array_intersect( Uich_L10n_Woo_Fields::TYPES, Uich_L10n_Languages::overlay_post_types() ) as $type ) {
					if ( ! in_array( $type, $types, true ) && post_type_exists( $type ) ) {
						$types[] = $type;
					}
				}
			}
			return $types;
		}

		/**
		 * The newest post of a type (fields reach posts through location rules,
		 * so the list is read from one).
		 *
		 * @param string $type Post type.
		 * @return int 0 when the type has no post.
		 */
		private static function sample( $type ) {
			$ids = get_posts(
				array(
					'post_type'        => (string) $type,
					'post_status'      => array( 'publish', 'future', 'draft', 'pending', 'private' ),
					'numberposts'      => 1,
					'fields'           => 'ids',
					'orderby'          => 'ID',
					'order'            => 'DESC',
					'no_found_rows'    => true,
					'suppress_filters' => true,
				)
			);
			return $ids ? (int) $ids[0] : 0;
		}

		/**
		 * Field rows of one type, grouped by provider and field group.
		 *
		 * @param string $type   Post type.
		 * @param int    $sample A post of that type.
		 * @return array[]
		 */
		private static function groups( $type, $sample ) {
			$titles = array();
			foreach ( Uich_L10n_Fields::definitions( $sample ) as $provider => $defs ) {
				foreach ( $defs as $name => $def ) {
					$titles[ $provider . ':' . $name ] = is_array( $def ) && isset( $def['group'] ) ? (string) $def['group'] : '';
				}
			}
			$names  = self::providers();
			$groups = array();
			foreach ( Uich_L10n_Fields::catalog( $type, $sample ) as $row ) {
				$top   = strtok( (string) $row['field'], '.' );
				$title = isset( $titles[ $row['provider'] . ':' . $top ] ) ? $titles[ $row['provider'] . ':' . $top ] : '';
				$gkey  = $row['provider'] . '|' . $title;
				if ( ! isset( $groups[ $gkey ] ) ) {
					$groups[ $gkey ] = array(
						'provider'       => (string) $row['provider'],
						'provider_label' => isset( $names[ $row['provider'] ] ) ? $names[ $row['provider'] ] : (string) $row['provider'],
						'title'          => $title,
						'fields'         => array(),
					);
				}
				$groups[ $gkey ]['fields'][] = self::row( $row );
			}
			return array_values( $groups );
		}

		/**
		 * One field as the screen shows it.
		 *
		 * @param array $row Uich_L10n_Fields::catalog() row.
		 * @return array { address, field, label, type, depth, handling, default_handling, override, can_change }
		 */
		private static function row( array $row ) {
			$default = (string) $row['default'];
			return array(
				'address'          => (string) $row['address'],
				'field'            => (string) $row['field'],
				'label'            => (string) $row['label'],
				'type'             => (string) $row['type'],
				'depth'            => substr_count( (string) $row['field'], '.' ),
				'handling'         => self::handling( (string) $row['mode'] ),
				'default_handling' => self::handling( $default ),
				'override'         => Uich_L10n_Fields::override( (string) $row['provider'], (string) $row['field'] ),
				'can_change'       => in_array( $default, self::COPYABLE, true ) || ! empty( $row['can_translate'] ),
			);
		}

		/**
		 * A mode in the screen's words: translate | copy | relation.
		 *
		 * @param string $mode Uich_L10n_Fields mode.
		 * @return string
		 */
		private static function handling( $mode ) {
			if ( 'relation' === $mode ) {
				return 'relation';
			}
			return 'copy' === $mode ? 'copy' : 'translate';
		}

		/**
		 * Every field of the translated post types by address (validation).
		 *
		 * @return array<string,array> address => catalog row.
		 */
		private static function known() {
			$out = array();
			foreach ( self::field_types() as $type ) {
				$sample = self::sample( $type );
				if ( ! $sample ) {
					continue;
				}
				foreach ( Uich_L10n_Fields::catalog( $type, $sample ) as $row ) {
					$out[ (string) $row['address'] ] = $row;
				}
			}
			return $out;
		}

		/**
		 * Save per-field overrides. A choice equal to the field's default is
		 * stored as "no override". Fields that are not on this site, and a
		 * mode a field cannot take, are refused (400).
		 *
		 * @param mixed $input { address: 'translate' | 'copy' | null }.
		 * @return array|WP_Error The catalog.
		 */
		public static function save( $input ) {
			if ( ! self::available() ) {
				return Uich_L10n_Admin_Objects::missing( __( 'Custom fields cannot be read right now.', 'uichemy' ) );
			}
			if ( ! is_array( $input ) || ! $input ) {
				return Uich_L10n_Admin_Objects::error( 'uich_l10n_field_overrides', __( 'Say which fields to change.', 'uichemy' ), 400 );
			}
			if ( count( $input ) > Uich_L10n_Fields::MAX_OVERRIDES ) {
				return Uich_L10n_Admin_Objects::error( 'uich_l10n_field_limit', __( 'Too many field settings.', 'uichemy' ), 400 );
			}
			$known = self::known();
			$next  = array();
			foreach ( $input as $address => $mode ) {
				$address = (string) $address;
				if ( ! preg_match( '/^[a-z]{2,12}:[A-Za-z0-9_-]{1,64}(?:\.[A-Za-z0-9_-]{1,64}){0,4}$/D', $address ) ) {
					return Uich_L10n_Admin_Objects::error( 'uich_l10n_field_address', __( 'Unknown field.', 'uichemy' ), 400, array( 'address' => $address ) );
				}
				if ( null === $mode || '' === $mode ) {
					$next[ $address ] = null;
					continue;
				}
				if ( ! is_string( $mode ) || ! in_array( $mode, array( 'translate', 'copy' ), true ) ) {
					return Uich_L10n_Admin_Objects::error( 'uich_l10n_field_mode', __( 'A field is either translated or kept the same in every language.', 'uichemy' ), 400, array( 'address' => $address ) );
				}
				if ( ! isset( $known[ $address ] ) ) {
					return Uich_L10n_Admin_Objects::error( 'uich_l10n_field_address', __( 'Unknown field.', 'uichemy' ), 400, array( 'address' => $address ) );
				}
				$row      = $known[ $address ];
				$copyable = in_array( (string) $row['default'], self::COPYABLE, true );
				if ( 'translate' === $mode && ! $copyable && empty( $row['can_translate'] ) ) {
					return Uich_L10n_Admin_Objects::error( 'uich_l10n_field_mode', __( 'This field cannot be translated: numbers, links, images and choices stay the same in every language.', 'uichemy' ), 400, array( 'address' => $address ) );
				}
				if ( 'copy' === $mode && ! $copyable && 'copy' !== (string) $row['default'] ) {
					return Uich_L10n_Admin_Objects::error( 'uich_l10n_field_mode', __( 'Links to other pages always point to the page in the same language.', 'uichemy' ), 400, array( 'address' => $address ) );
				}
				// The default needs no override.
				$is_default       = ( 'copy' === $mode && 'copy' === (string) $row['default'] ) || ( 'translate' === $mode && $copyable );
				$next[ $address ] = $is_default ? null : $mode;
			}
			$saved = Uich_L10n_Fields::save_overrides( $next, true );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
			return self::catalog();
		}

		/*
		 * ------------------------------------------------------------------
		 * Translations list labels
		 * ------------------------------------------------------------------
		 */

		/**
		 * A plain name for a `fld:` or `lbl:` unit ('' for other keys).
		 *
		 * @param string $key     Unit key.
		 * @param int    $post_id Object ID (the source post for fld:).
		 * @return string
		 */
		public static function unit_label( $key, $post_id = 0 ) {
			$parsed = class_exists( 'Uich_L10n_Unit_Key' ) ? Uich_L10n_Unit_Key::parse( (string) $key ) : null;
			if ( ! $parsed || ! in_array( $parsed['kind'], array( 'fld', 'lbl' ), true ) ) {
				return '';
			}
			if ( 'lbl' === $parsed['kind'] ) {
				return self::label_label( $parsed );
			}
			$defs    = self::field_defs( (int) $post_id, (string) $parsed['provider'] );
			$parts   = array();
			$path    = (string) $parsed['name'];
			$def     = isset( $defs[ $path ] ) ? $defs[ $path ] : null;
			$parts[] = $def && ! empty( $def['label'] ) ? (string) $def['label'] : self::humanize( $path );
			$segs    = '' === (string) $parsed['path'] ? array() : explode( '.', (string) $parsed['path'] );
			foreach ( $segs as $i => $seg ) {
				$sub = $path . '.' . $seg;
				if ( isset( $defs[ $sub ] ) ) {
					$path    = $sub;
					$parts[] = ! empty( $defs[ $sub ]['label'] ) ? (string) $defs[ $sub ]['label'] : self::humanize( $seg );
				} elseif ( preg_match( '/^(?:item-)?([0-9]+)$/D', $seg, $m ) ) {
					/* translators: %d: row number in a repeater field. */
					$parts[] = sprintf( __( 'Row %d', 'uichemy' ), (int) $m[1] + 1 );
				} elseif ( 'title' === $seg && count( $segs ) - 1 === $i ) {
					$parts[] = __( 'Link text', 'uichemy' );
				} else {
					$parts[] = self::humanize( $seg );
				}
			}
			$label = implode( ' › ', $parts );
			if ( isset( $parsed['n'] ) && (int) $parsed['n'] > 0 ) {
				/* translators: 1: field name, 2: part number inside a rich text field. */
				$label = sprintf( __( '%1$s, part %2$d', 'uichemy' ), $label, (int) $parsed['n'] + 1 );
			}
			if ( ! empty( $parsed['attr'] ) && 'alt' === $parsed['attr'] ) {
				$label .= ' › ' . __( 'Image description', 'uichemy' );
			}
			return $label;
		}

		/**
		 * A label unit in plain words.
		 *
		 * @param array $parsed Parsed key.
		 * @return string
		 */
		private static function label_label( array $parsed ) {
			$what = self::humanize( (string) $parsed['path'] );
			if ( 'pt' === $parsed['scope'] ) {
				$pto = get_post_type_object( (string) $parsed['name'] );
				/* translators: 1: post type name, 2: which label (Name, Singular name...). */
				return sprintf( __( 'Content type "%1$s" › %2$s', 'uichemy' ), $pto ? $pto->labels->name : (string) $parsed['name'], $what );
			}
			if ( 'tax' === $parsed['scope'] ) {
				$tax = get_taxonomy( (string) $parsed['name'] );
				/* translators: 1: taxonomy name, 2: which label. */
				return sprintf( __( 'Taxonomy "%1$s" › %2$s', 'uichemy' ), $tax ? $tax->labels->name : (string) $parsed['name'], $what );
			}
			$field = (string) $parsed['name'];
			/* translators: %s: field name. */
			return sprintf( __( 'Choice in "%s"', 'uichemy' ), self::humanize( str_replace( '.', ' › ', $field ) ) );
		}

		/**
		 * Definitions of a post's fields of one provider by path (name, name.sub).
		 *
		 * @param int    $post_id  Post ID.
		 * @param string $provider Key slug.
		 * @return array<string,array>
		 */
		private static function field_defs( $post_id, $provider ) {
			if ( $post_id <= 0 || ! self::available() ) {
				return array();
			}
			if ( ! isset( self::$defs[ $post_id ] ) ) {
				$map  = array();
				$walk = function ( $prov, $def, $path, $depth ) use ( &$walk, &$map ) {
					$map[ $prov ][ $path ] = $def;
					if ( $depth < 3 && ! empty( $def['sub_fields'] ) && is_array( $def['sub_fields'] ) ) {
						foreach ( $def['sub_fields'] as $sub ) {
							if ( is_array( $sub ) && isset( $sub['name'] ) && '' !== (string) $sub['name'] ) {
								$walk( $prov, $sub, $path . '.' . $sub['name'], $depth + 1 );
							}
						}
					}
				};
				foreach ( Uich_L10n_Fields::definitions( $post_id ) as $prov => $defs ) {
					foreach ( $defs as $name => $def ) {
						if ( is_array( $def ) ) {
							$walk( $prov, $def, (string) $name, 0 );
						}
					}
				}
				if ( count( self::$defs ) > 200 ) {
					self::$defs = array();
				}
				self::$defs[ $post_id ] = $map;
			}
			return isset( self::$defs[ $post_id ][ $provider ] ) ? self::$defs[ $post_id ][ $provider ] : array();
		}

		/**
		 * "singular_name" => "Singular name".
		 *
		 * @param string $name Name.
		 * @return string
		 */
		private static function humanize( $name ) {
			return ucfirst( trim( str_replace( array( '_', '-' ), ' ', (string) $name ) ) );
		}

		/**
		 * Drop memos (tests).
		 *
		 * @return void
		 */
		public static function reset() {
			self::$defs = array();
		}
	}
}
