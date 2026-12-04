<?php
/**
 * UiChemy Multilingual, WooCommerce lane (L4): variation names and attributes.
 *
 * - Variation names: WooCommerce stores "Parent title - Value, Value"; the
 *   translated name is the parent's translated title plus each value's
 *   translation (pa_* terms: term units; custom values: the parent's
 *   `f:meta:_product_attributes.{attr}.v.{option}` units), same separator.
 * - Option names in dropdowns, the cart and the Store API, attribute labels,
 *   the "Additional information" table and order item meta (order received,
 *   My Account, emails).
 *
 * Registered with the product overlay (Uich_L10n_Woo::register()); every
 * callback re-checks Uich_L10n_Context.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Woo_Attributes' ) ) {

	/**
	 * Variation and attribute overlay.
	 */
	final class Uich_L10n_Woo_Attributes {

		/**
		 * Filters added?
		 *
		 * @var bool
		 */
		private $registered = false;

		/**
		 * Attribute labels looked up without a product: lang => key => value|''.
		 *
		 * @var array
		 */
		private $labels = array();

		/**
		 * Add the filters (once per request).
		 *
		 * @param string $lang Language of the request.
		 * @return void
		 */
		public function register( $lang ) {
			if ( $this->registered ) {
				return;
			}
			$this->registered = true;

			add_filter( 'woocommerce_product_variation_title', array( $this, 'stored_title' ), 0, 4 );
			add_filter( 'woocommerce_product_variation_get_name', array( $this, 'variation_name' ), 10, 2 );
			add_filter( 'woocommerce_variation_option_name', array( $this, 'option_name' ), 10, 4 );
			add_filter( 'woocommerce_attribute_label', array( $this, 'attribute_label' ), 10, 3 );
			add_filter( 'woocommerce_display_product_attributes', array( $this, 'display_attributes' ), 10, 2 );
			add_filter( 'woocommerce_order_item_get_formatted_meta_data', array( $this, 'order_item_meta' ), 10, 2 );
			add_filter( 'rest_request_after_callbacks', array( $this, 'store_api' ), 10, 3 );
		}

		/**
		 * The variation title WooCommerce generates and stores: always in the
		 * default language. The variation data store regenerates the title on
		 * every read and writes it to wp_posts when it differs from the stored
		 * one; on a secondary request the attribute values it reads are term
		 * names the term overlay translated, so it would write "[fr] Red" into
		 * the stored title on a page view. This rebuilds the suffix from the raw
		 * term names (the object cache, no filter), exactly as WooCommerce's flat
		 * formatter does; when the given suffix is not what that formatter gives
		 * with the translated names (another plugin changed it), the stored
		 * title is kept. A page view then never writes, and the stored title
		 * stays the source for get_name() (translated by variation_name()).
		 *
		 * @param string     $title   Generated title.
		 * @param WC_Product $product Variation.
		 * @param string     $base    Parent title (stored, untranslated).
		 * @param string     $suffix  Formatted attribute values.
		 * @return string
		 */
		public function stored_title( $title, $product = null, $base = '', $suffix = '' ) {
			if ( Uich_L10n_Context::is_default() || ! $product instanceof WC_Product || '' === (string) $suffix ) {
				return $title;
			}
			$sep = (string) apply_filters( 'woocommerce_product_variation_title_attributes_separator', ' - ', $product );
			if ( (string) $title === (string) $base . $sep . (string) $suffix ) {
				$raw = self::source_suffix( $product, (string) $suffix );
				if ( null !== $raw ) {
					return (string) $base . $sep . $raw;
				}
			}
			$id     = (int) $product->get_id();
			$stored = $id > 0 ? (string) get_post_field( 'post_title', $id, 'raw' ) : '';
			return '' !== $stored ? $stored : $title;
		}

		/**
		 * The flat attribute list of a variation with source term names, or null
		 * when the translated list does not match the given suffix.
		 *
		 * @param WC_Product $product Variation.
		 * @param string     $suffix  Suffix WooCommerce built (translated names).
		 * @return string|null
		 */
		private static function source_suffix( $product, $suffix ) {
			$translated = array();
			$raw        = array();
			foreach ( (array) $product->get_attributes() as $name => $value ) {
				$value = (string) $value;
				$shown = $value;
				if ( taxonomy_exists( $name ) ) {
					$term = get_term_by( 'slug', $value, $name );
					if ( ! is_wp_error( $term ) && $term && null !== $term->name && '' !== $term->name ) {
						$shown = (string) $term->name;
						$inst  = WP_Term::get_instance( $term->term_id, $name );
						$value = $inst instanceof WP_Term && '' !== (string) $inst->name ? (string) $inst->name : $shown;
					}
				}
				if ( '' === $shown ) {
					continue;
				}
				$translated[] = rawurldecode( $shown );
				$raw[]        = rawurldecode( $value );
			}
			return implode( ', ', $translated ) === $suffix ? implode( ', ', $raw ) : null;
		}

		/**
		 * Variation name: the parent's translated title plus the translated
		 * attribute values, in WooCommerce's stored format.
		 *
		 * @param string               $value     Stored name.
		 * @param WC_Product_Variation $variation Variation.
		 * @return string
		 */
		public function variation_name( $value, $variation ) {
			if ( Uich_L10n_Context::is_default() || ! $variation instanceof WC_Product ) {
				return $value;
			}
			$parent_id = (int) $variation->get_parent_id();
			$source    = (string) get_post_field( 'post_title', $parent_id, 'raw' );
			$title     = Uich_L10n_Woo_Products::unit( $parent_id, Uich_L10n_Unit_Key::field( 'post_title' ) );
			$value     = (string) $value;
			if ( '' === $source || 0 !== strpos( $value, $source ) ) {
				return $value;
			}
			$suffix = (string) substr( $value, strlen( $source ) );
			$sep    = (string) apply_filters( 'woocommerce_product_variation_title_attributes_separator', ' - ', $variation );
			if ( '' !== $suffix && '' !== $sep && 0 === strpos( $suffix, $sep ) ) {
				$map    = $this->value_map( $variation );
				$pieces = explode( ', ', (string) substr( $suffix, strlen( $sep ) ) );
				foreach ( $pieces as $i => $piece ) {
					if ( isset( $map[ $piece ] ) ) {
						$pieces[ $i ] = $map[ $piece ];
					}
				}
				$suffix = $sep . implode( ', ', $pieces );
			}
			return ( null === $title ? $source : $title ) . $suffix;
		}

		/**
		 * A variation option as shown in dropdowns, the cart and the Store API.
		 *
		 * @param string          $name      Option name.
		 * @param WP_Term|null    $term      Term for taxonomy attributes.
		 * @param string          $attribute Attribute name or taxonomy.
		 * @param WC_Product|null $product   Product or variation.
		 * @return string
		 */
		public function option_name( $name, $term = null, $attribute = '', $product = null ) {
			if ( Uich_L10n_Context::is_default() ) {
				return $name;
			}
			if ( $term instanceof WP_Term ) {
				$t = self::term_name( $term );
				return null === $t ? $name : $t;
			}
			$key = Uich_L10n_Woo_Extract::attribute_key( Uich_L10n_Woo_Extract::attribute_slug( $attribute ), 'v.' . sanitize_title( rawurldecode( (string) $name ) ) );
			$t   = Uich_L10n_Woo_Products::unit( Uich_L10n_Woo_Products::parent_id( $product ), $key );
			return null === $t ? $name : $t;
		}

		/**
		 * Attribute label.
		 *
		 * @param string          $label   Label.
		 * @param string          $name    Attribute name or taxonomy.
		 * @param WC_Product|null $product Product, when known.
		 * @return string
		 */
		public function attribute_label( $label, $name = '', $product = null ) {
			if ( Uich_L10n_Context::is_default() ) {
				return $label;
			}
			$key = Uich_L10n_Woo_Extract::attribute_key( Uich_L10n_Woo_Extract::attribute_slug( $name ), 'label' );
			if ( '' === $key ) {
				return $label;
			}
			$id = Uich_L10n_Woo_Products::parent_id( $product );
			if ( ! $id && isset( $GLOBALS['product'] ) && $GLOBALS['product'] instanceof WC_Product ) {
				// Templates call wc_attribute_label( $name ) without the product
				// (variation form): the product being shown owns the label.
				$id = Uich_L10n_Woo_Products::parent_id( $GLOBALS['product'] );
			}
			if ( $id ) {
				$t = Uich_L10n_Woo_Products::unit( $id, $key );
				if ( null !== $t ) {
					return $t;
				}
			}
			$t = $this->any_label( $key );
			return '' === $t ? $label : $t;
		}

		/**
		 * The "Additional information" table: custom attribute values. Taxonomy
		 * values are terms (term overlay); labels already went through
		 * wc_attribute_label().
		 *
		 * @param array      $rows    key => { label, value }.
		 * @param WC_Product $product Product.
		 * @return array
		 */
		public function display_attributes( $rows, $product = null ) {
			if ( Uich_L10n_Context::is_default() || ! is_array( $rows ) || ! $product instanceof WC_Product ) {
				return $rows;
			}
			$id = Uich_L10n_Woo_Products::parent_id( $product );
			foreach ( $product->get_attributes() as $attribute ) {
				if ( ! $attribute instanceof WC_Product_Attribute || $attribute->is_taxonomy() ) {
					continue;
				}
				$row = 'attribute_' . sanitize_title_with_dashes( $attribute->get_name() );
				if ( ! isset( $rows[ $row ] ) ) {
					continue;
				}
				$slug   = Uich_L10n_Woo_Extract::attribute_slug( $attribute->get_name() );
				$values = array();
				$found  = false;
				foreach ( $attribute->get_options() as $option ) {
					$t        = Uich_L10n_Woo_Products::unit( $id, Uich_L10n_Woo_Extract::attribute_key( $slug, 'v.' . sanitize_title( (string) $option ) ) );
					$found    = $found || null !== $t;
					$values[] = null === $t ? (string) $option : $t;
				}
				if ( $found ) {
					$values                = array_map(
						function ( $v ) {
							return make_clickable( esc_html( $v ) );
						},
						$values
					);
					$rows[ $row ]['value'] = apply_filters( 'woocommerce_attribute', wpautop( wptexturize( implode( ', ', $values ) ) ), $attribute, $values );
				}
			}
			return $rows;
		}

		/**
		 * `rest_request_after_callbacks`: the Store API (`/wc/store/…` products, block
		 * product grids) prints custom attribute values from
		 * WC_Product_Attribute::get_options(), which has no filter. Each value
		 * of a custom attribute in the response takes its translation (the
		 * product's `f:meta:_product_attributes.{attr}.v.{option}` unit); IDs and
		 * slugs stay the source's, so filters and add-to-cart still match.
		 *
		 * @param WP_REST_Response|mixed $result  Response.
		 * @param array|null             $handler Route handler.
		 * @param WP_REST_Request|null   $request Request.
		 * @return mixed
		 */
		public function store_api( $result, $handler = null, $request = null ) {
			if ( Uich_L10n_Context::is_default() || ! $result instanceof WP_REST_Response || ! $request instanceof WP_REST_Request || 0 !== strpos( (string) $request->get_route(), '/wc/store/' ) ) {
				return $result;
			}
			$data = $result->get_data();
			if ( ! is_array( $data ) ) {
				return $result;
			}
			$data    = json_decode( (string) wp_json_encode( $data ), true ); // Objects to arrays (the response is JSON either way).
			$single  = isset( $data['id'], $data['attributes'] );
			$items   = $single ? array( $data ) : $data;
			$changed = false;
			foreach ( $items as $i => $item ) {
				if ( ! is_array( $item ) || empty( $item['id'] ) || empty( $item['attributes'] ) || ! is_array( $item['attributes'] ) ) {
					continue;
				}
				$next = $this->store_attributes( (int) $item['id'], $item['attributes'] );
				if ( $next !== $item['attributes'] ) {
					$items[ $i ]['attributes'] = $next;
					$changed                   = true;
				}
			}
			if ( $changed ) {
				$result->set_data( $single ? $items[0] : $items );
			}
			return $result;
		}

		/**
		 * One product's Store API attributes with custom values translated.
		 *
		 * @param int   $id         Product ID.
		 * @param array $attributes Response attributes ({ name, taxonomy, terms[] }).
		 * @return array
		 */
		private function store_attributes( $id, array $attributes ) {
			$product = wc_get_product( $id );
			if ( ! $product instanceof WC_Product ) {
				return $attributes;
			}
			$parent = Uich_L10n_Woo_Products::parent_id( $product );
			$names  = array(); // Shown attribute name => source option => translation.
			foreach ( $product->get_attributes() as $attribute ) {
				if ( ! $attribute instanceof WC_Product_Attribute || $attribute->is_taxonomy() ) {
					continue;
				}
				$slug = Uich_L10n_Woo_Extract::attribute_slug( $attribute->get_name() );
				foreach ( $attribute->get_options() as $option ) {
					$t = Uich_L10n_Woo_Products::unit( $parent, Uich_L10n_Woo_Extract::attribute_key( $slug, 'v.' . sanitize_title( (string) $option ) ) );
					if ( null !== $t ) {
						$names[ (string) wc_attribute_label( $attribute->get_name(), $product ) ][ (string) $option ] = $t;
					}
				}
			}
			foreach ( $attributes as $a => $attribute ) {
				if ( ! is_array( $attribute ) || ! empty( $attribute['taxonomy'] ) || ! isset( $attribute['name'], $names[ (string) $attribute['name'] ] ) || empty( $attribute['terms'] ) || ! is_array( $attribute['terms'] ) ) {
					continue;
				}
				foreach ( $attribute['terms'] as $n => $term ) {
					if ( is_array( $term ) && isset( $term['name'] ) && isset( $names[ (string) $attribute['name'] ][ (string) $term['name'] ] ) ) {
						$attributes[ $a ]['terms'][ $n ]['name'] = $names[ (string) $attribute['name'] ][ (string) $term['name'] ];
					}
				}
			}
			return $attributes;
		}

		/**
		 * Order item meta (order received, My Account, emails): custom attribute
		 * values. WooCommerce hides a value already in the item name before any
		 * filter runs (both in the default language, as orders are stored); a
		 * translated value already in the stored name is hidden the same way.
		 *
		 * @param array         $formatted Meta id => object { key, value, display_key, display_value }.
		 * @param WC_Order_Item $item      Item.
		 * @return array
		 */
		public function order_item_meta( $formatted, $item = null ) {
			if ( Uich_L10n_Context::is_default() || ! is_array( $formatted ) || ! $item instanceof WC_Order_Item_Product ) {
				return $formatted;
			}
			$product_id = (int) $item->get_product_id();
			$shown      = Uich_L10n_Woo_Checkout::item_name( $item );
			$name       = wp_specialchars_decode( null === $shown ? (string) $item->get_name( 'edit' ) : $shown, ENT_QUOTES );
			$variation  = (int) $item->get_variation_id() > 0;
			foreach ( $formatted as $meta_id => $meta ) {
				if ( ! is_object( $meta ) || ! isset( $meta->key, $meta->value ) || ! is_scalar( $meta->value ) ) {
					continue;
				}
				if ( taxonomy_exists( (string) $meta->key ) ) {
					// Shown as the translated term name (term overlay); WooCommerce
					// compared it with the stored, default-language name.
					$value = wp_specialchars_decode( wp_strip_all_tags( (string) $meta->display_value ), ENT_QUOTES );
					if ( $variation && null !== $shown && function_exists( 'wc_is_attribute_in_product_name' ) && wc_is_attribute_in_product_name( trim( $value ), $name ) ) {
						unset( $formatted[ $meta_id ] );
					}
					continue;
				}
				$t = Uich_L10n_Woo_Products::unit( $product_id, Uich_L10n_Woo_Extract::attribute_key( Uich_L10n_Woo_Extract::attribute_slug( (string) $meta->key ), 'v.' . sanitize_title( (string) $meta->value ) ) );
				if ( null === $t ) {
					continue;
				}
				if ( $variation && function_exists( 'wc_is_attribute_in_product_name' ) && wc_is_attribute_in_product_name( $t, $name ) ) {
					unset( $formatted[ $meta_id ] );
					continue;
				}
				$meta->display_value = wpautop( make_clickable( esc_html( $t ) ) );
			}
			return $formatted;
		}

		/**
		 * Source and translated names of a variation's attribute values.
		 *
		 * @param WC_Product $variation Variation.
		 * @return array<string,string> source name => translated name.
		 */
		private function value_map( $variation ) {
			$map    = array();
			$parent = (int) $variation->get_parent_id();
			foreach ( (array) $variation->get_attributes( 'edit' ) as $attribute => $value ) {
				$value = rawurldecode( (string) $value );
				if ( '' === $value ) {
					continue;
				}
				if ( taxonomy_exists( $attribute ) ) {
					$term = get_term_by( 'slug', $value, $attribute );
					if ( ! $term instanceof WP_Term ) {
						continue;
					}
					// get_term_by() went through the term overlay: $term->name is the
					// translation; the cached raw term is the source name.
					$raw = WP_Term::get_instance( $term->term_id, $attribute );
					if ( $raw instanceof WP_Term ) {
						$map[ $raw->name ] = $term->name;
					}
					continue;
				}
				$t = Uich_L10n_Woo_Products::unit( $parent, Uich_L10n_Woo_Extract::attribute_key( Uich_L10n_Woo_Extract::attribute_slug( $attribute ), 'v.' . sanitize_title( $value ) ) );
				if ( null !== $t ) {
					$map[ $value ] = $t;
				}
			}
			return $map;
		}

		/**
		 * A term's translated name, from the term overlay (which loads every term
		 * unit of the language in one query per request): get_term() of a cached
		 * term costs no query. null when the name is not translated.
		 *
		 * @param WP_Term $term Term.
		 * @return string|null
		 */
		private static function term_name( $term ) {
			$shown = get_term( (int) $term->term_id, (string) $term->taxonomy );
			$raw   = WP_Term::get_instance( (int) $term->term_id, (string) $term->taxonomy );
			if ( ! $shown instanceof WP_Term || ! $raw instanceof WP_Term || '' === (string) $shown->name || $shown->name === $raw->name ) {
				return null;
			}
			return (string) $shown->name;
		}

		/**
		 * A label translated on any product (layered nav, widgets: no product).
		 * Every translated attribute label of the language is read in one query
		 * (one row per label: the product with the lowest ID wins) on the first
		 * lookup of the request.
		 *
		 * @param string $key Unit key.
		 * @return string
		 */
		private function any_label( $key ) {
			global $wpdb;
			$lang = Uich_L10n_Context::current();
			if ( ! isset( $this->labels[ $lang ] ) ) {
				$table                 = Uich_L10n_Schema::units_table();
				$states                = implode( ',', array_fill( 0, count( Uich_L10n_Units::VISIBLE ), '%s' ) );
				$like                  = $wpdb->esc_like( 'f:meta:' . Uich_L10n_Woo_Extract::ATTR_META . '.' ) . '%' . $wpdb->esc_like( '.label' );
				$source                = Uich_L10n_Schema::current() ? 'u.source' : 'NULL AS source';
				$rows                  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"SELECT u.ukey, u.value, {$source} FROM {$table} u INNER JOIN ( SELECT ukey, MIN(object_id) AS oid FROM {$table} WHERE object_type = 'post' AND lang = %s AND ukey LIKE %s AND state IN ({$states}) AND value <> '' GROUP BY ukey ) f ON ( f.ukey = u.ukey AND f.oid = u.object_id ) WHERE u.object_type = 'post' AND u.lang = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						array_merge( array( $lang, $like ), Uich_L10n_Units::VISIBLE, array( $lang ) )
					),
					ARRAY_A
				);
				$this->labels[ $lang ] = array();
				foreach ( (array) $rows as $row ) {
					if ( ! isset( $this->labels[ $lang ][ $row['ukey'] ] ) && '' !== (string) $row['value'] && Uich_L10n_Pipeline::render_ok( (string) $row['value'], $row['source'], (string) $row['ukey'] ) ) {
						$this->labels[ $lang ][ (string) $row['ukey'] ] = (string) $row['value'];
					}
				}
			}
			return isset( $this->labels[ $lang ][ $key ] ) ? $this->labels[ $lang ][ $key ] : '';
		}
	}
}
