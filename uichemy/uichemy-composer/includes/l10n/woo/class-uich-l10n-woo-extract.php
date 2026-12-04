<?php
/**
 * UiChemy Multilingual, WooCommerce lane (L4): product and variation units.
 *
 * Registered first in `uichemy/l10n/extractors`, so the pipeline (L3) uses it
 * for products and variations instead of its generic post extractor.
 *
 * Product (any type but variation):
 *     f:post_title                                       name (plain)
 *     f:post_excerpt                                     short description (inline HTML, Uich_L10n_Woo_Html)
 *     f:post_content                                     description, when no Composer section owns the content
 *     sec:{uid}:{key}[@attr]                             Composer sections of the description (L3 Section_Units)
 *     blk:{n}[@attr]                                     the description's text outside its Composer
 *                                                        sections (other blocks, classic text; L3
 *                                                        Block_Units), not for Elementor / Bricks
 *     f:slug                                             URL slug (plain; shown through sanitize_title())
 *     f:meta:_purchase_note                              purchase note (inline HTML)
 *     f:meta:_product_attributes.{attr}.label            attribute label as the shop shows it
 *     f:meta:_product_attributes.{attr}.v.{option}       a custom (non-taxonomy) attribute value
 *     f:meta:_button_text                                external product button text (plain)
 *     f:meta:_downloadable_files.{download_id}.name      downloadable file name (plain; URL never a unit)
 *     fld:{provider}:{name}[.{row}.{sub}][#n][@attr]     custom fields (UiChemy Custom Fields, ACF,
 *                                                        JetEngine) through the pipeline's
 *                                                        Uich_L10n_Field_Units
 * Variation:
 *     f:meta:_variation_description                      variation description (inline HTML)
 *     f:meta:_downloadable_files.{download_id}.name      downloadable file name
 *     fld:…                                              custom fields attached to variations
 *
 * A variation's name is not a unit: WooCommerce stores it as "parent title -
 * values", and the overlay rebuilds it from the parent's translated title and
 * the translated attribute values, so it never drifts from them.
 *
 * Taxonomy attribute values (pa_* terms) are terms: the term extractor handles
 * them (Uich_L10n_Woo adds the pa_* taxonomies to `uichemy/l10n/taxonomies`).
 *
 * Values are read in 'edit' context, so no overlay ever leaks into a source.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Woo_Extract' ) ) {

	/**
	 * Product extractor.
	 */
	final class Uich_L10n_Woo_Extract implements Uich_L10n_Extractor {

		/**
		 * Post types this extractor reads.
		 */
		const TYPES = array( 'product', 'product_variation' );

		/**
		 * Meta key under which attribute units are addressed.
		 */
		const ATTR_META = '_product_attributes';

		/**
		 * Whether the object is a product or a variation.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @return bool
		 */
		public function supports( $type, $id ) {
			return 'post' === $type && (int) $id > 0 && in_array( get_post_type( (int) $id ), self::TYPES, true );
		}

		/**
		 * The units of a product or variation.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @return array<string,string>|WP_Error
		 */
		public function extract( $type, $id ) {
			if ( ! $this->supports( $type, $id ) ) {
				return new WP_Error( 'uich_l10n_woo_type', 'Not a product.' );
			}
			$product = wc_get_product( (int) $id );
			if ( ! $product ) {
				return new WP_Error( 'uich_l10n_woo_product', 'Product not found.' );
			}

			$units = array();
			if ( $product->is_type( 'variation' ) ) {
				self::add( $units, Uich_L10n_Unit_Key::meta( '_variation_description' ), Uich_L10n_Woo_Html::bare( (string) $product->get_description( 'edit' ) ) );
				self::downloads( $units, $product );
				self::fields( $units, $product->get_id() );
				return $units;
			}

			self::add( $units, Uich_L10n_Unit_Key::field( 'post_title' ), (string) $product->get_name( 'edit' ) );
			self::add( $units, Uich_L10n_Unit_Key::field( 'post_excerpt' ), Uich_L10n_Woo_Html::bare( (string) $product->get_short_description( 'edit' ) ) );
			self::add( $units, Uich_L10n_Unit_Key::field( 'slug' ), rawurldecode( (string) $product->get_slug( 'edit' ) ) );
			self::add( $units, Uich_L10n_Unit_Key::meta( '_purchase_note' ), Uich_L10n_Woo_Html::bare( (string) $product->get_purchase_note( 'edit' ) ) );
			if ( $product instanceof WC_Product_External ) {
				self::add( $units, Uich_L10n_Unit_Key::meta( '_button_text' ), (string) $product->get_button_text( 'edit' ) );
			}
			self::downloads( $units, $product );

			$description = (string) $product->get_description( 'edit' );
			$builder     = '';
			$sections    = self::section_units( $product->get_id(), $builder );
			if ( null === $sections ) {
				self::add( $units, Uich_L10n_Unit_Key::field( 'post_content' ), Uich_L10n_Woo_Html::bare( $description ) );
			} else {
				$units += $sections;
				// Text around the Composer sections (other blocks, classic text):
				// block units, as the post extractor reads a block post. Elementor
				// and Bricks keep post_content only as a fallback.
				if ( ! in_array( $builder, array( 'elementor', 'bricks' ), true ) ) {
					foreach ( self::block_units( $description ) as $key => $value ) {
						if ( ! isset( $units[ $key ] ) ) {
							self::add( $units, (string) $key, (string) $value );
						}
					}
				}
			}

			foreach ( $product->get_attributes( 'edit' ) as $attribute ) {
				if ( ! $attribute instanceof WC_Product_Attribute ) {
					continue;
				}
				$name  = (string) $attribute->get_name();
				$slug  = self::attribute_slug( $name );
				$label = $attribute->is_taxonomy() ? self::global_label( $name ) : $name;
				self::add( $units, self::attribute_key( $slug, 'label' ), $label );
				if ( $attribute->is_taxonomy() ) {
					continue;
				}
				foreach ( (array) $attribute->get_options() as $option ) {
					self::add( $units, self::attribute_key( $slug, 'v.' . sanitize_title( (string) $option ) ), (string) $option );
				}
			}

			self::fields( $units, $product->get_id() );
			return $units;
		}

		/**
		 * The unit key of a downloadable file's name.
		 *
		 * @param string $download_id Download ID (a UUID, or an md5 for files added before WooCommerce 3.0).
		 * @return string '' when the ID does not fit the grammar.
		 */
		public static function download_key( $download_id ) {
			return '' === (string) $download_id ? '' : Uich_L10n_Unit_Key::meta( '_downloadable_files', $download_id . '.name' );
		}

		/**
		 * Names of the downloadable files (stored values; the file URL is never a unit).
		 *
		 * @param array      $units   Units (by reference).
		 * @param WC_Product $product Product or variation.
		 * @return void
		 */
		private static function downloads( array &$units, $product ) {
			foreach ( (array) $product->get_downloads( 'edit' ) as $download_id => $download ) {
				if ( $download instanceof WC_Product_Download ) {
					self::add( $units, self::download_key( (string) $download_id ), (string) $download->get_name() );
				}
			}
		}

		/**
		 * Custom-field units, read from the stored values: the
		 * field overlay (Uich_L10n_Woo_Fields) is off while they are read, so a
		 * translation never comes back as a source.
		 *
		 * @param array $units Units (by reference).
		 * @param int   $id    Product or variation ID.
		 * @return void
		 */
		private static function fields( array &$units, $id ) {
			if ( ! class_exists( 'Uich_L10n_Field_Units' ) || ! is_callable( array( 'Uich_L10n_Field_Units', 'units' ) ) ) {
				return;
			}
			$read  = function () use ( $id ) {
				return Uich_L10n_Field_Units::units( (int) $id );
			};
			$found = class_exists( 'Uich_L10n_Woo_Fields' ) ? Uich_L10n_Woo_Fields::raw( $read ) : $read();
			foreach ( (array) $found as $key => $value ) {
				if ( ! isset( $units[ $key ] ) ) {
					self::add( $units, (string) $key, (string) $value );
				}
			}
		}

		/**
		 * The unit key of an attribute part.
		 *
		 * @param string $slug Attribute slug (sanitize_title of its name).
		 * @param string $part 'label' or 'v.{option slug}'.
		 * @return string '' when the key does not fit the grammar (non-Latin slugs).
		 */
		public static function attribute_key( $slug, $part ) {
			if ( '' === (string) $slug ) {
				return '';
			}
			return Uich_L10n_Unit_Key::meta( self::ATTR_META, $slug . '.' . $part );
		}

		/**
		 * The slug WooCommerce keys a product attribute by, from any of the
		 * forms its hooks pass: "Size", "size", "attribute_size", "pa_color",
		 * "attribute_pa_color" and, for custom attributes in the cart and the
		 * Store API, "pa_attribute_size".
		 *
		 * @param string $name Attribute name as a hook passed it.
		 * @return string
		 */
		public static function attribute_slug( $name ) {
			$name = rawurldecode( (string) $name );
			foreach ( array( 'pa_attribute_', 'attribute_' ) as $prefix ) {
				if ( 0 === strpos( $name, $prefix ) ) {
					$name = substr( $name, strlen( $prefix ) );
					break;
				}
			}
			return sanitize_title( $name );
		}

		/**
		 * Block units (`blk:n`) of a description that holds Composer sections:
		 * the text outside the sections (Composer blocks are skipped).
		 *
		 * @param string $content Stored description.
		 * @return array<string,string>
		 */
		public static function block_units( $content ) {
			if ( '' === trim( (string) $content ) || ! class_exists( 'Uich_L10n_Block_Units' ) || ! function_exists( 'parse_blocks' ) ) {
				return array();
			}
			return (array) Uich_L10n_Block_Units::units( (string) $content );
		}

		/**
		 * Units of the Composer sections that own the description, or null when
		 * no Composer section does (then the description is one f:post_content unit).
		 *
		 * @param int    $product_id Product ID.
		 * @param string $slug       Builder that owns the description (set by reference, '' when none).
		 * @return array<string,string>|null
		 */
		private static function section_units( $product_id, &$slug = '' ) {
			$slug = '';
			if ( ! class_exists( 'UiChemy_Builder_Registry' ) || ! class_exists( 'Uich_L10n_Section_Units' ) ) {
				return null;
			}
			$slug   = (string) UiChemy_Builder_Registry::detect_post_builder( $product_id );
			$driver = '' === $slug ? null : UiChemy_Builder_Registry::get( $slug );
			if ( ! $driver ) {
				return null;
			}
			$sections = $driver->load_sections( $product_id, 'content' );
			if ( is_wp_error( $sections ) || ! $sections ) {
				return null;
			}
			$units = array();
			foreach ( $sections as $section ) {
				$uid  = isset( $section['uid'] ) ? (string) $section['uid'] : '';
				$html = isset( $section['settings']['raw_html'] ) ? (string) $section['settings']['raw_html'] : '';
				if ( '' === $uid || '' === $html ) {
					continue;
				}
				foreach ( (array) Uich_L10n_Section_Units::units( $uid, $html ) as $key => $value ) {
					self::add( $units, (string) $key, (string) $value );
				}
			}
			return $units;
		}

		/**
		 * A taxonomy attribute's label as stored (no overlay).
		 *
		 * @param string $taxonomy pa_* taxonomy.
		 * @return string
		 */
		private static function global_label( $taxonomy ) {
			$slug = wc_attribute_taxonomy_slug( $taxonomy );
			foreach ( wc_get_attribute_taxonomies() as $row ) {
				if ( isset( $row->attribute_name ) && $row->attribute_name === $slug ) {
					return (string) $row->attribute_label;
				}
			}
			return $taxonomy;
		}

		/**
		 * Add a unit when its key is valid and its value has text.
		 *
		 * @param array  $units Units (by reference).
		 * @param string $key   Unit key ('' = invalid).
		 * @param string $value Canonical source value.
		 * @return void
		 */
		private static function add( array &$units, $key, $value ) {
			if ( '' !== $key && '' !== trim( wp_strip_all_tags( html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' ) ) ) ) {
				$units[ $key ] = (string) $value;
			}
		}
	}
}
