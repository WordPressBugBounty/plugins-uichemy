<?php
/**
 * UiChemy Multilingual, WooCommerce lane (L4): checkout strings and order language.
 *
 * Always on (module running, WooCommerce active):
 *   - the order language: order meta `_uich_l10n_lang` (a language code), saved
 *     at classic checkout (`woocommerce_checkout_create_order`, saved by the
 *     checkout right after) and block checkout
 *     (`woocommerce_store_api_checkout_update_order_from_request`, saved by the
 *     Store API). CRUD only, so it is the same with HPOS on or off.
 *   - order data is stored in the default language, whatever the checkout
 *     language: line item names, shipping line titles and the payment method
 *     title are rebuilt with the default language active (both checkouts add
 *     items through WC_Checkout, whose per-item actions run before the order is
 *     saved). wp-admin, store-owner emails and reports read them as they are.
 *
 * Registered on the first secondary-language moment of a request (customer
 * output in that language: order received, My Account, customer emails, which
 * push the order language):
 *   - stored names shown translated: `woocommerce_order_item_name` (templates
 *     and blocks), `woocommerce_order_shipping_method` (order totals) and
 *     `woocommerce_order_get_payment_method_title` (orders are saved from
 *     `edit` values, so the getter filter never reaches the database; order
 *     items are saved from `view` values, so they are only translated in
 *     output filters).
 *
 * Registered on the first secondary-language moment of a request:
 *   - block cart and checkout (also the mini-cart): WooCommerce's payment
 *     integrations read their gateway settings once, at `init` (e.g.
 *     BankTransfer::initialize(), src/Blocks/Payments/Integrations/BankTransfer.php:39-40,
 *     registry initialised by Payments\Api::init() on `init` 5), and the page
 *     receives `paymentMethodData` through `woocommerce_blocks_{checkout|cart}_enqueue_data`
 *     (Api::add_payment_method_script_data(), which adds each key only when it
 *     is not registered yet). block_payment_data() runs first (priority 5) and
 *     registers the same data with the title and description translated, so
 *     no gateway filter or option overlay is needed in time;
 *   - gateway title / description (`woocommerce_gateway_title`, `…_description`),
 *     shipping rate labels (`woocommerce_shipping_rate_label`), and gateway
 *     instructions on the thank-you page and in customer emails (a property
 *     the gateway reads in its constructor, with no filter: set for the time of
 *     the output, then put back).
 *
 * Strings are option units (`opt:woocommerce_{id}_settings.{field}`, object 0),
 * written by the pipeline from the options Uich_L10n_Woo::options() lists.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Woo_Checkout' ) ) {

	/**
	 * Checkout strings and order language.
	 */
	final class Uich_L10n_Woo_Checkout {

		/**
		 * Order meta holding the language code.
		 */
		const META = '_uich_l10n_lang';

		/**
		 * Filters added?
		 *
		 * @var bool
		 */
		private $registered = false;

		/**
		 * Gateway instructions replaced for the current output: id => original.
		 *
		 * @var array<string,string>
		 */
		private $swapped = array();

		/**
		 * Always-on hooks.
		 *
		 * @return void
		 */
		public function init() {
			add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'save_language' ), 10, 1 );
			add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'store_api_order' ), 10, 1 );
			add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'default_item_name' ), 0, 4 );
			add_action( 'woocommerce_checkout_create_order_shipping_item', array( __CLASS__, 'default_shipping_title' ), 0, 4 );
		}

		/**
		 * Add the string filters (once per request).
		 *
		 * @param string $lang Language of the request.
		 * @return void
		 */
		public function register( $lang ) {
			if ( $this->registered ) {
				return;
			}
			$this->registered = true;

			add_action( 'woocommerce_blocks_checkout_enqueue_data', array( $this, 'block_payment_data' ), 5, 0 );
			add_action( 'woocommerce_blocks_cart_enqueue_data', array( $this, 'block_payment_data' ), 5, 0 );
			add_filter( 'woocommerce_gateway_title', array( $this, 'gateway_title' ), 10, 2 );
			add_filter( 'woocommerce_gateway_description', array( $this, 'gateway_description' ), 10, 2 );
			add_filter( 'woocommerce_shipping_rate_label', array( $this, 'shipping_label' ), 10, 2 );
			add_action( 'woocommerce_before_thankyou', array( $this, 'thankyou_start' ), 0, 1 );
			add_action( 'woocommerce_thankyou', array( $this, 'restore_instructions' ), PHP_INT_MAX, 0 );
			add_action( 'woocommerce_email_before_order_table', array( $this, 'email_start' ), 0, 3 );
			add_action( 'woocommerce_email_after_order_table', array( $this, 'restore_instructions' ), PHP_INT_MAX, 0 );
			add_filter( 'woocommerce_order_item_name', array( $this, 'order_item_name' ), 10, 3 );
			add_filter( 'woocommerce_order_shipping_method', array( $this, 'order_shipping_method' ), 10, 2 );
			add_filter( 'woocommerce_order_get_payment_method_title', array( $this, 'order_payment_title' ), 10, 2 );
		}

		/**
		 * Record the request language on a new order, and store the payment
		 * method title in the default language (classic checkout set it from the
		 * gateway's translated get_title()).
		 *
		 * @param WC_Order $order Order.
		 * @return void
		 */
		public static function save_language( $order ) {
			if ( ! $order instanceof WC_Order ) {
				return;
			}
			$order->update_meta_data( self::META, Uich_L10n_Context::current() );
			self::default_payment_title( $order );
		}

		/**
		 * Block checkout: the language and the payment title (the Store API sets
		 * the gateway's `title` property just before this action; it is put in
		 * the default language the same way).
		 *
		 * @param WC_Order $order Order.
		 * @return void
		 */
		public static function store_api_order( $order ) {
			self::save_language( $order );
		}

		/**
		 * Run a callback with the default language active (overlays, locale).
		 *
		 * @param callable $fn Callback.
		 * @return mixed What the callback returned.
		 */
		public static function in_default( $fn ) {
			if ( Uich_L10n_Context::is_default() ) {
				return call_user_func( $fn );
			}
			Uich_L10n_Context::push( Uich_L10n_Languages::default_code() );
			try {
				return call_user_func( $fn );
			} finally {
				Uich_L10n_Context::pop();
			}
		}

		/**
		 * The payment method title in the default language, when the order holds
		 * the gateway's title in the request language.
		 *
		 * @param WC_Order $order Order.
		 * @return void
		 */
		private static function default_payment_title( $order ) {
			if ( Uich_L10n_Context::is_default() || ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
				return;
			}
			$gateways = WC()->payment_gateways()->payment_gateways();
			$id       = (string) $order->get_payment_method( 'edit' );
			if ( '' === $id || ! isset( $gateways[ $id ] ) || ! $gateways[ $id ] instanceof WC_Payment_Gateway ) {
				return;
			}
			$gateway = $gateways[ $id ];
			$stored  = (string) $order->get_payment_method_title( 'edit' );
			$shown   = (string) $gateway->get_title();
			$default = self::source_text( 'woocommerce_' . $id . '_settings', 'title', (string) self::in_default( array( $gateway, 'get_title' ) ) );
			if ( $default !== $stored && ( $stored === $shown || $stored === (string) $gateway->title ) ) {
				$order->set_payment_method_title( $default );
			}
		}

		/**
		 * The source text of an option field when a value is its translation in
		 * the current language. Gateways and shipping methods read their
		 * settings once, when they are built: built in a secondary language
		 * where the option overlay runs (wp-admin, WP-CLI), they hold the
		 * translation even with the default language active.
		 *
		 * @param string $option Option name.
		 * @param string $field  Field.
		 * @param string $value  Value.
		 * @return string
		 */
		private static function source_text( $option, $field, $value ) {
			$t = self::option_unit( $option, $field );
			if ( null === $t || $t !== $value ) {
				return $value;
			}
			$raw = self::raw_option( $option );
			return is_array( $raw ) && isset( $raw[ $field ] ) && '' !== (string) $raw[ $field ] ? (string) $raw[ $field ] : $value;
		}

		/**
		 * A new order line item: its name in the default language (WooCommerce
		 * set it from the product's name in the request language).
		 *
		 * @param WC_Order_Item_Product $item   Item.
		 * @param string                $key    Cart item key.
		 * @param array                 $values Cart item.
		 * @param WC_Order              $order  Order.
		 * @return void
		 */
		public static function default_item_name( $item, $key = '', $values = array(), $order = null ) {
			if ( Uich_L10n_Context::is_default() || ! $item instanceof WC_Order_Item_Product || ! is_array( $values ) || ! isset( $values['data'] ) || ! $values['data'] instanceof WC_Product ) {
				return;
			}
			$product   = $values['data'];
			$variation = isset( $values['variation'] ) && is_array( $values['variation'] ) ? $values['variation'] : array();
			$name      = self::in_default(
				function () use ( $product, $variation ) {
					$class = 'Automattic\WooCommerce\Internal\ProductVariations\SelectedVariationName';
					if ( class_exists( $class ) && function_exists( 'wc_get_container' ) ) {
						return (string) wc_get_container()->get( $class )->get_product_name( $product, $variation );
					}
					return (string) $product->get_name();
				}
			);
			if ( '' !== $name ) {
				$item->set_name( $name );
			}
		}

		/**
		 * A new shipping line: its title in the default language.
		 *
		 * @param WC_Order_Item_Shipping $item        Item.
		 * @param int|string             $package_key Package key.
		 * @param array                  $package     Package.
		 * @param WC_Order               $order       Order.
		 * @return void
		 */
		public static function default_shipping_title( $item, $package_key = 0, $package = array(), $order = null ) {
			if ( Uich_L10n_Context::is_default() || ! $item instanceof WC_Order_Item_Shipping || ! is_array( $package ) || empty( $package['rates'] ) ) {
				return;
			}
			$rate = null;
			foreach ( (array) $package['rates'] as $candidate ) {
				if ( $candidate instanceof WC_Shipping_Rate && $candidate->get_method_id() === $item->get_method_id( 'edit' ) && (int) $candidate->get_instance_id() === (int) $item->get_instance_id( 'edit' ) ) {
					$rate = $candidate;
					break;
				}
			}
			if ( $rate && (string) $rate->get_label() === (string) $item->get_method_title( 'edit' ) ) {
				$option = 'woocommerce_' . $rate->get_method_id() . '_' . $rate->get_instance_id() . '_settings';
				$item->set_method_title( self::source_text( $option, 'title', (string) self::in_default( array( $rate, 'get_label' ) ) ) );
			}

			// The "Items" meta WooCommerce copies from the rate: a translated key
			// and the product names in the request language.
			$key = __( 'Items', 'woocommerce' ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- WooCommerce's own string, matched as it wrote it.
			if ( empty( $package['contents'] ) || (string) $item->get_meta( $key, true, 'edit' ) !== self::package_items( $package ) ) {
				return;
			}
			$default = self::in_default(
				function () use ( $package ) {
					return array( __( 'Items', 'woocommerce' ), self::package_items( $package ) ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch
				}
			);
			$item->delete_meta_data( $key );
			$item->add_meta_data( $default[0], $default[1], true );
		}

		/**
		 * A package's contents as WooCommerce lists them in a shipping rate.
		 *
		 * @param array $package Package.
		 * @return string
		 */
		private static function package_items( $package ) {
			$names = array();
			foreach ( (array) $package['contents'] as $values ) {
				if ( isset( $values['data'] ) && $values['data'] instanceof WC_Product ) {
					$names[] = $values['data']->get_name() . ' &times; ' . ( isset( $values['quantity'] ) ? $values['quantity'] : 1 );
				}
			}
			return implode( ', ', $names );
		}

		/*
		-------------------------------------------------------------------
		 * Output in the request language (stored names are default-language).
		 * -----------------------------------------------------------------
		 */

		/**
		 * An order line item name as shown (link or plain text).
		 *
		 * @param string        $html       Name, maybe linked.
		 * @param WC_Order_Item $item       Item.
		 * @param bool          $is_visible Product visible.
		 * @return string
		 */
		public function order_item_name( $html, $item = null, $is_visible = true ) {
			if ( Uich_L10n_Context::is_default() || ! $item instanceof WC_Order_Item_Product ) {
				return $html;
			}
			$stored = (string) $item->get_name( 'edit' );
			$t      = self::item_name( $item );
			if ( null === $t || '' === $stored || $t === $stored ) {
				return $html;
			}
			$at = strrpos( (string) $html, $stored );
			if ( false === $at ) {
				return $html;
			}
			return substr_replace( (string) $html, $t, $at, strlen( $stored ) );
		}

		/**
		 * The translated name of an order line item, null when it cannot be
		 * matched to the product (renamed since the order, product deleted).
		 *
		 * @param WC_Order_Item_Product $item Item.
		 * @return string|null
		 */
		public static function item_name( $item ) {
			static $memo = array();
			$lang        = Uich_L10n_Context::current();
			$mk          = $lang . ':' . $item->get_id() . ':' . md5( (string) $item->get_name( 'edit' ) );
			if ( array_key_exists( $mk, $memo ) ) {
				return $memo[ $mk ];
			}
			$memo[ $mk ] = null;
			$product     = $item->get_product();
			if ( ! $product instanceof WC_Product ) {
				return null;
			}
			$stored = (string) $item->get_name( 'edit' );
			$source = (string) $product->get_name( 'edit' );
			if ( '' === $source ) {
				return null;
			}
			if ( $stored === $source ) {
				$memo[ $mk ] = (string) $product->get_name();
			} elseif ( 0 === strpos( $stored, $source ) ) {
				// "Any" attributes: the stored name adds the chosen values.
				$memo[ $mk ] = (string) $product->get_name() . self::translate_values( substr( $stored, strlen( $source ) ), $item );
			}
			return $memo[ $mk ];
		}

		/**
		 * Translate the attribute values listed after a name (" - Red, Large").
		 *
		 * @param string                $suffix Suffix.
		 * @param WC_Order_Item_Product $item   Item.
		 * @return string
		 */
		private static function translate_values( $suffix, $item ) {
			$map = array();
			foreach ( $item->get_meta_data() as $meta ) {
				$data = $meta->get_data();
				$key  = (string) $data['key'];
				$val  = is_scalar( $data['value'] ) ? (string) $data['value'] : '';
				if ( '' === $val || '_' === substr( $key, 0, 1 ) ) {
					continue;
				}
				if ( taxonomy_exists( $key ) ) {
					$term = get_term_by( 'slug', $val, $key );
					$raw  = $term instanceof WP_Term ? WP_Term::get_instance( $term->term_id, $key ) : null;
					if ( $raw instanceof WP_Term && $term->name !== $raw->name ) {
						$map[ $raw->name ] = $term->name;
					}
					continue;
				}
				$t = Uich_L10n_Woo_Products::unit( (int) $item->get_product_id(), Uich_L10n_Woo_Extract::attribute_key( Uich_L10n_Woo_Extract::attribute_slug( $key ), 'v.' . sanitize_title( $val ) ) );
				if ( null !== $t ) {
					$map[ $val ] = $t;
				}
			}
			if ( ! $map ) {
				return $suffix;
			}
			return (string) preg_replace_callback(
				'/( - |, |^)([^,]+?)(?=, |$)/u',
				function ( $m ) use ( $map ) {
					return $m[1] . ( isset( $map[ $m[2] ] ) ? $map[ $m[2] ] : $m[2] );
				},
				$suffix
			);
		}

		/**
		 * Shipping method names in order totals.
		 *
		 * @param string   $names Names, comma separated.
		 * @param WC_Order $order Order.
		 * @return string
		 */
		public function order_shipping_method( $names, $order = null ) {
			if ( Uich_L10n_Context::is_default() || ! $order instanceof WC_Abstract_Order ) {
				return $names;
			}
			$out     = array();
			$changed = false;
			foreach ( $order->get_shipping_methods() as $item ) {
				$name = (string) $item->get_name();
				$t    = self::shipping_title( $item );
				if ( null !== $t ) {
					$name    = $t;
					$changed = true;
				}
				$out[] = $name;
			}
			return $changed ? implode( ', ', $out ) : $names;
		}

		/**
		 * The translated title of a shipping line, null when none (or when the
		 * stored title is not the method's current source title).
		 *
		 * @param WC_Order_Item_Shipping $item Item.
		 * @return string|null
		 */
		public static function shipping_title( $item ) {
			if ( ! $item instanceof WC_Order_Item_Shipping || ! $item->get_instance_id() ) {
				return null;
			}
			$option   = 'woocommerce_' . $item->get_method_id() . '_' . $item->get_instance_id() . '_settings';
			$settings = self::raw_option( $option );
			if ( ! is_array( $settings ) || ! isset( $settings['title'] ) || (string) $settings['title'] !== (string) $item->get_method_title( 'edit' ) ) {
				return null;
			}
			return self::option_unit( $option, 'title' );
		}

		/**
		 * The payment method title as shown.
		 *
		 * @param string   $title Stored title.
		 * @param WC_Order $order Order.
		 * @return string
		 */
		public function order_payment_title( $title, $order = null ) {
			if ( Uich_L10n_Context::is_default() || '' === (string) $title || ! $order instanceof WC_Abstract_Order ) {
				return $title;
			}
			$id = (string) $order->get_payment_method( 'edit' );
			if ( '' === $id ) {
				return $title;
			}
			$option   = 'woocommerce_' . $id . '_settings';
			$settings = self::raw_option( $option );
			if ( ! is_array( $settings ) || ! isset( $settings['title'] ) || (string) $settings['title'] !== (string) $title ) {
				return $title;
			}
			$t = self::option_unit( $option, 'title' );
			return null === $t ? $title : $t;
		}

		/**
		 * An option as stored, from the autoloaded options (the option overlay
		 * may translate get_option() in a secondary language, and the comparison
		 * needs the source).
		 *
		 * @param string $name Option name.
		 * @return mixed
		 */
		private static function raw_option( $name ) {
			$all = wp_load_alloptions();
			if ( isset( $all[ $name ] ) ) {
				return maybe_unserialize( $all[ $name ] );
			}
			return get_option( $name ); // Not autoloaded: at worst translated, then no match.
		}

		/**
		 * An order's language code: '' when unknown or no longer enabled.
		 *
		 * @param WC_Order $order Order.
		 * @return string
		 */
		public static function order_language( $order ) {
			if ( ! $order instanceof WC_Order ) {
				return '';
			}
			$code = (string) $order->get_meta( self::META, true );
			return null !== Uich_L10n_Languages::language( $code ) ? $code : '';
		}

		/**
		 * A translated option field in the current language, null when none.
		 *
		 * @param string $option Option name.
		 * @param string $field  Field in the option array.
		 * @return string|null
		 */
		public static function option_unit( $option, $field ) {
			if ( Uich_L10n_Context::is_default() ) {
				return null;
			}
			$key    = Uich_L10n_Unit_Key::option( (string) $option, (string) $field );
			$values = '' === $key ? array() : Uich_L10n_Units::values( 'option', 0, Uich_L10n_Context::current() );
			return isset( $values[ $key ] ) && '' !== $values[ $key ] ? $values[ $key ] : null;
		}

		/**
		 * Block cart / checkout: register `paymentMethodData` with the gateway
		 * titles and descriptions in the request language, before WooCommerce
		 * registers it from the settings its integrations read at `init`.
		 *
		 * @return void
		 */
		public function block_payment_data() {
			if ( Uich_L10n_Context::is_default() ) {
				return;
			}
			$assets   = self::block_service( 'Automattic\WooCommerce\Blocks\Assets\AssetDataRegistry' );
			$registry = self::block_service( 'Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry' );
			if ( ! $assets || ! $registry || ! is_callable( array( $registry, 'get_all_registered_script_data' ) ) || $assets->exists( 'paymentMethodData' ) ) {
				return;
			}
			$data = $registry->get_all_registered_script_data();
			if ( ! is_array( $data ) || ! isset( $data['paymentMethodData'] ) || ! is_array( $data['paymentMethodData'] ) ) {
				return;
			}
			$assets->add( 'paymentMethodData', self::translate_payment_data( $data['paymentMethodData'] ) );
		}

		/**
		 * Gateway titles and descriptions of block payment method data in the
		 * current language. A value is replaced only while it still is the
		 * gateway setting's source text (an integration that builds its own
		 * title is left alone).
		 *
		 * @param array $data Payment method name => data.
		 * @return array
		 */
		public static function translate_payment_data( array $data ) {
			foreach ( $data as $name => $row ) {
				if ( ! is_array( $row ) || ! is_string( $name ) || '' === $name ) {
					continue;
				}
				$option   = 'woocommerce_' . $name . '_settings';
				$settings = self::raw_option( $option );
				if ( ! is_array( $settings ) ) {
					continue;
				}
				foreach ( array( 'title', 'description' ) as $field ) {
					if ( ! isset( $row[ $field ], $settings[ $field ] ) || ! is_string( $row[ $field ] ) || (string) $settings[ $field ] !== $row[ $field ] ) {
						continue;
					}
					$t = self::option_unit( $option, $field );
					if ( null !== $t ) {
						$data[ $name ][ $field ] = 'description' === $field ? wp_kses_post( $t ) : $t;
					}
				}
			}
			return $data;
		}

		/**
		 * A service of WooCommerce's blocks container, null when unavailable.
		 *
		 * @param string $id Class name.
		 * @return object|null
		 */
		private static function block_service( $id ) {
			$package = 'Automattic\WooCommerce\Blocks\Package';
			if ( ! class_exists( $package ) || ! class_exists( $id ) || ! is_callable( array( $package, 'container' ) ) ) {
				return null;
			}
			try {
				$service = call_user_func( array( $package, 'container' ) )->get( $id );
			} catch ( Throwable $e ) {
				return null;
			}
			return is_object( $service ) ? $service : null;
		}

		/**
		 * Gateway title.
		 *
		 * @param string $title Title.
		 * @param string $id    Gateway ID.
		 * @return string
		 */
		public function gateway_title( $title, $id = '' ) {
			$t = self::option_unit( 'woocommerce_' . $id . '_settings', 'title' );
			return null === $t ? $title : $t;
		}

		/**
		 * Gateway description (already passed through wp_kses_post()).
		 *
		 * @param string $description Description.
		 * @param string $id          Gateway ID.
		 * @return string
		 */
		public function gateway_description( $description, $id = '' ) {
			$t = self::option_unit( 'woocommerce_' . $id . '_settings', 'description' );
			return null === $t ? $description : wp_kses_post( $t );
		}

		/**
		 * Shipping rate label (instance title of zone methods).
		 *
		 * @param string           $label Label.
		 * @param WC_Shipping_Rate $rate  Rate.
		 * @return string
		 */
		public function shipping_label( $label, $rate = null ) {
			if ( ! $rate instanceof WC_Shipping_Rate || ! $rate->get_instance_id() ) {
				return $label;
			}
			$t = self::option_unit( 'woocommerce_' . $rate->get_method_id() . '_' . $rate->get_instance_id() . '_settings', 'title' );
			return null === $t ? $label : $t;
		}

		/**
		 * Thank-you page: translated instructions for the order's gateway.
		 *
		 * @param int $order_id Order ID.
		 * @return void
		 */
		public function thankyou_start( $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order ) {
				$this->swap_instructions( (string) $order->get_payment_method() );
			}
		}

		/**
		 * Customer email: translated instructions for the order's gateway.
		 *
		 * @param WC_Order $order         Order.
		 * @param bool     $sent_to_admin Admin email.
		 * @param bool     $plain_text    Plain text.
		 * @return void
		 */
		public function email_start( $order, $sent_to_admin = false, $plain_text = false ) {
			if ( ! $sent_to_admin && $order instanceof WC_Order ) {
				$this->swap_instructions( (string) $order->get_payment_method() );
			}
		}

		/**
		 * Put the instructions back.
		 *
		 * @return void
		 */
		public function restore_instructions() {
			if ( ! $this->swapped || ! function_exists( 'WC' ) ) {
				return;
			}
			$gateways = WC()->payment_gateways()->payment_gateways();
			foreach ( $this->swapped as $id => $original ) {
				if ( isset( $gateways[ $id ] ) ) {
					$gateways[ $id ]->instructions = $original;
				}
			}
			$this->swapped = array();
		}

		/**
		 * Replace a gateway's instructions with the translation.
		 *
		 * @param string $id Gateway ID.
		 * @return void
		 */
		private function swap_instructions( $id ) {
			if ( '' === $id || Uich_L10n_Context::is_default() || ! function_exists( 'WC' ) ) {
				return;
			}
			$t = self::option_unit( 'woocommerce_' . $id . '_settings', 'instructions' );
			if ( null === $t ) {
				return;
			}
			$gateways = WC()->payment_gateways()->payment_gateways();
			if ( ! isset( $gateways[ $id ] ) || ! property_exists( $gateways[ $id ], 'instructions' ) ) {
				return;
			}
			if ( ! isset( $this->swapped[ $id ] ) ) {
				$this->swapped[ $id ] = (string) $gateways[ $id ]->instructions;
			}
			$gateways[ $id ]->instructions = $t;
		}
	}
}
