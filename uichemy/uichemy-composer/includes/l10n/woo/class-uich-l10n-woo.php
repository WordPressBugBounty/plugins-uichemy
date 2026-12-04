<?php
/**
 * UiChemy Multilingual, WooCommerce lane (L4): entry point.
 *
 * Booted by Uich_L10n_Core::start() (plugins_loaded, priority 1) when the
 * module runs. Does nothing unless WooCommerce is active.
 *
 * Always on (cheap: filters on lists and hooks that wait for an event):
 *   - products and variations are overlay post types (one object, translated
 *     fields), never per-language posts;
 *   - Woo options join the translated options; pa_* attribute taxonomies join
 *     the translated taxonomies (their terms are variation values);
 *   - the product extractor is offered to the pipeline first;
 *   - HPOS compatibility is declared;
 *   - order language at checkout (Uich_L10n_Woo_Checkout), customer emails in
 *     the order language (Uich_L10n_Woo_Emails);
 *   - a custom-field value written on a product outside a post save marks the
 *     product for extraction (Uich_L10n_Woo_Fields).
 *
 * On the first secondary-language moment of a request (the front lane sets the
 * language from the URL, or an email pushes an order's language) the product
 * overlay, routing and checkout strings register. A default-language request
 * never registers them and pays nothing. The same moment adds the custom-field
 * overlay of products (Uich_L10n_Woo_Fields).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Woo' ) ) {

	/**
	 * WooCommerce lane bootstrap.
	 */
	final class Uich_L10n_Woo {

		/**
		 * Options translated whole (`name`) on every request.
		 */
		const OPTIONS = array( 'woocommerce_demo_store_notice', 'woocommerce_email_footer_text' );

		/**
		 * Gateway settings fields that are shown to customers.
		 */
		const GATEWAY_FIELDS = array( 'title', 'description', 'instructions' );

		/**
		 * Customer email settings fields a store owner can customise.
		 */
		const EMAIL_FIELDS = array( 'subject', 'heading', 'additional_content', 'subject_full', 'subject_partial', 'heading_full', 'heading_partial' );

		/**
		 * Overlays registered?
		 *
		 * @var bool
		 */
		private static $registered = false;

		/**
		 * Lane objects.
		 *
		 * @var array{products:Uich_L10n_Woo_Products,attributes:Uich_L10n_Woo_Attributes,routing:Uich_L10n_Woo_Routing,checkout:Uich_L10n_Woo_Checkout,emails:Uich_L10n_Woo_Emails,fields:Uich_L10n_Woo_Fields}|null
		 */
		private static $parts = null;

		/**
		 * Boot the lane.
		 *
		 * @return void
		 */
		public static function init() {
			if ( ! class_exists( 'WooCommerce' ) || null !== self::$parts ) {
				return;
			}
			$dir = __DIR__ . '/';
			require_once $dir . 'class-uich-l10n-woo-html.php';
			require_once $dir . 'class-uich-l10n-woo-extract.php';
			require_once $dir . 'class-uich-l10n-woo-products.php';
			require_once $dir . 'class-uich-l10n-woo-attributes.php';
			require_once $dir . 'class-uich-l10n-woo-routing.php';
			require_once $dir . 'class-uich-l10n-woo-checkout.php';
			require_once $dir . 'class-uich-l10n-woo-emails.php';
			require_once $dir . 'class-uich-l10n-woo-fields.php';

			self::$parts = array(
				'products'   => new Uich_L10n_Woo_Products(),
				'attributes' => new Uich_L10n_Woo_Attributes(),
				'routing'    => new Uich_L10n_Woo_Routing(),
				'checkout'   => new Uich_L10n_Woo_Checkout(),
				'emails'     => new Uich_L10n_Woo_Emails(),
				'fields'     => new Uich_L10n_Woo_Fields(),
			);

			add_filter( 'uichemy/l10n/overlay_post_types', array( __CLASS__, 'overlay_post_types' ) );
			add_filter( 'uichemy/l10n/options', array( __CLASS__, 'options' ) );
			// A gateway, shipping-method or email settings option created or saved
			// outside the settings screen (wc/v3 REST, wc-admin): the same option sync
			// as an admin save, also when the option did not exist yet.
			add_action( 'added_option', array( __CLASS__, 'settings_saved' ), 20, 1 );
			add_action( 'updated_option', array( __CLASS__, 'settings_saved' ), 20, 1 );
			add_filter( 'uichemy/l10n/taxonomies', array( __CLASS__, 'taxonomies' ) );
			add_filter( 'uichemy/l10n/extractors', array( __CLASS__, 'extractors' ) );
			add_action( 'before_woocommerce_init', array( __CLASS__, 'declare_compatibility' ) );
			add_action( 'uichemy/l10n/language_changed', array( __CLASS__, 'language_changed' ), 1, 1 );
			add_action( 'uichemy/l10n/units_changed', array( self::$parts['routing'], 'units_changed' ), 10, 3 );
			// Every request: a product's address in another language (purges, hreflang, switchers)
			// carries its translated slug also before a secondary language is in play.
			add_filter( 'post_type_link', array( self::$parts['routing'], 'product_link' ), 20, 3 );

			self::$parts['checkout']->init();
			self::$parts['emails']->init();
			self::$parts['fields']->init();

			if ( ! Uich_L10n_Context::is_default() ) {
				self::register( Uich_L10n_Context::current() );
			}
		}

		/**
		 * Register the overlays once a secondary language is in play.
		 *
		 * @param string $code New language code.
		 * @return void
		 */
		public static function language_changed( $code ) {
			if ( ! Uich_L10n_Languages::is_default( (string) $code ) ) {
				self::register( (string) $code );
			}
		}

		/**
		 * Register the overlays (once per request).
		 *
		 * @param string $lang Language code.
		 * @return void
		 */
		public static function register( $lang ) {
			if ( self::$registered || null === self::$parts ) {
				return;
			}
			self::$registered = true;
			self::$parts['products']->register( $lang );
			self::$parts['attributes']->register( $lang );
			self::$parts['routing']->register( $lang );
			self::$parts['checkout']->register( $lang );
			self::$parts['fields']->register( $lang );
			// The mini-cart fragments are cached in sessionStorage under these keys: one set per language.
			add_filter( 'woocommerce_cart_hash_key', array( __CLASS__, 'storage_key' ), 20, 1 );
			add_filter( 'woocommerce_cart_fragment_name', array( __CLASS__, 'storage_key' ), 20, 1 );
			if ( did_action( 'wp' ) ) {
				self::media_ids();
			} else {
				add_action( 'wp', array( __CLASS__, 'media_ids' ), 0, 0 );
			}
		}

		/**
		 * `woocommerce_cart_hash_key`, `woocommerce_cart_fragment_name`: the
		 * browser-storage keys of the cart fragments, with a secondary language's
		 * code, so a language switch in the same tab never shows the mini-cart
		 * stored in another language. The default language keeps WooCommerce's keys.
		 *
		 * @param string $key Storage key.
		 * @return string
		 */
		public static function storage_key( $key ) {
			$lang = Uich_L10n_Context::current();
			return Uich_L10n_Languages::is_default( $lang ) ? (string) $key : $key . '_' . $lang;
		}

		/**
		 * WooCommerce's placeholder image (products without an image) is read with
		 * the page's first media query instead of on its own (autoloaded options
		 * only: no query). At `wp`: the front lane's overlays are loaded by then.
		 *
		 * @return void
		 */
		public static function media_ids() {
			$all = wp_load_alloptions();
			if ( class_exists( 'Uich_L10n_Overlay_Media' ) && isset( $all['woocommerce_placeholder_image'] ) && ctype_digit( (string) $all['woocommerce_placeholder_image'] ) ) {
				Uich_L10n_Overlay_Media::also( array( (int) $all['woocommerce_placeholder_image'] ) );
			}
		}

		/**
		 * Products and variations are overlays.
		 *
		 * @param string[] $types Overlay post types.
		 * @return string[]
		 */
		public static function overlay_post_types( $types ) {
			$types   = (array) $types;
			$types[] = 'product';
			$types[] = 'product_variation';
			return $types;
		}

		/**
		 * Woo options: store notice and email footer always; gateway, shipping
		 * method and customised customer email fields where the pipeline, the
		 * admin and WP-CLI run (listing them needs the gateways and zones, which
		 * a page view must not load; their front-end strings have their own
		 * filters in Uich_L10n_Woo_Checkout and Uich_L10n_Woo_Emails).
		 *
		 * @param string[] $options Options.
		 * @return string[]
		 */
		public static function options( $options ) {
			$options = array_merge( (array) $options, self::OPTIONS );
			if ( ! self::is_backend() ) {
				return $options;
			}
			return array_merge( $options, self::gateway_options(), self::shipping_options(), self::email_options() );
		}

		/**
		 * The pa_* attribute taxonomies are translated (their terms are variation values).
		 *
		 * @param string[] $taxonomies Taxonomies.
		 * @return string[]
		 */
		public static function taxonomies( $taxonomies ) {
			$taxonomies = (array) $taxonomies;
			if ( function_exists( 'wc_get_attribute_taxonomy_names' ) ) {
				foreach ( wc_get_attribute_taxonomy_names() as $taxonomy ) {
					if ( ! in_array( $taxonomy, $taxonomies, true ) ) {
						$taxonomies[] = $taxonomy;
					}
				}
			}
			return $taxonomies;
		}

		/**
		 * Offer the product extractor first.
		 *
		 * @param Uich_L10n_Extractor[] $extractors Extractors.
		 * @return Uich_L10n_Extractor[]
		 */
		public static function extractors( $extractors ) {
			$extractors = (array) $extractors;
			array_unshift( $extractors, new Uich_L10n_Woo_Extract() );
			return $extractors;
		}

		/**
		 * Declare HPOS compatibility (order meta goes through CRUD only).
		 *
		 * Costs no query of its own: WooCommerce builds its feature list (which
		 * reads the `wc_installing` transient) on every request anyway
		 * (ProductCacheController on `init`); the declaration only gets there
		 * first.
		 *
		 * @return void
		 */
		public static function declare_compatibility() {
			if ( defined( 'UICH_FILE' ) && class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', UICH_FILE, true );
			}
		}

		/**
		 * `added_option` / `updated_option`: a WooCommerce `woocommerce_{id}_settings`
		 * option (payment gateway, shipping method instance, email) changed where
		 * the pipeline runs (admin, wc/v3 REST, WP-CLI, cron). Sync::watch_options()
		 * hooks only the options listed at wp_loaded, so an option created by this
		 * request (a gateway enabled and titled over REST) was never read.
		 * The option sync re-reads the whole list at shutdown.
		 *
		 * @param string $name Option name.
		 * @return void
		 */
		public static function settings_saved( $name ) {
			if ( ! is_string( $name ) || 0 !== strpos( $name, 'woocommerce_' ) || ! preg_match( '/^woocommerce_[a-z0-9_-]+_settings$/', $name ) ) {
				return;
			}
			if ( ! self::is_backend() || ! class_exists( 'Uich_L10n_Sync' ) ) {
				return;
			}
			Uich_L10n_Sync::on_option();
		}

		/**
		 * Gateway settings fields of enabled gateways (`woocommerce_gateway_order`
		 * lists every gateway; settings options are autoloaded).
		 *
		 * @return string[]
		 */
		private static function gateway_options() {
			$out   = array();
			$order = get_option( 'woocommerce_gateway_order', array() );
			$ids   = is_array( $order ) ? array_keys( $order ) : array();
			if ( function_exists( 'WC' ) && WC()->payment_gateways() ) {
				$ids = array_merge( $ids, array_keys( WC()->payment_gateways()->payment_gateways() ) );
			}
			foreach ( array_unique( array_map( 'strval', $ids ) ) as $id ) {
				$settings = get_option( 'woocommerce_' . $id . '_settings', array() );
				if ( ! is_array( $settings ) || ! isset( $settings['enabled'] ) || 'yes' !== $settings['enabled'] ) {
					continue;
				}
				foreach ( self::GATEWAY_FIELDS as $field ) {
					if ( isset( $settings[ $field ] ) && '' !== trim( (string) $settings[ $field ] ) ) {
						$out[] = 'woocommerce_' . $id . '_settings.' . $field;
					}
				}
			}
			return $out;
		}

		/**
		 * Titles of shipping method instances in every zone.
		 *
		 * @return string[]
		 */
		private static function shipping_options() {
			if ( ! class_exists( 'WC_Shipping_Zones' ) ) {
				return array();
			}
			$out   = array();
			$zones = WC_Shipping_Zones::get_zones();
			$zones = array_merge( array( array( 'zone_id' => 0 ) ), $zones );
			foreach ( $zones as $zone ) {
				$zone = WC_Shipping_Zones::get_zone( (int) $zone['zone_id'] );
				if ( ! $zone ) {
					continue;
				}
				foreach ( $zone->get_shipping_methods( true ) as $method ) {
					if ( $method instanceof WC_Shipping_Method && '' !== trim( (string) $method->get_instance_option( 'title' ) ) ) {
						$out[] = $method->get_instance_option_key() . '.title';
					}
				}
			}
			return $out;
		}

		/**
		 * Customised fields of customer emails.
		 *
		 * @return string[]
		 */
		private static function email_options() {
			if ( ! function_exists( 'WC' ) ) {
				return array();
			}
			$out = array();
			foreach ( WC()->mailer()->get_emails() as $email ) {
				if ( ! $email instanceof WC_Email || ! $email->is_customer_email() ) {
					continue;
				}
				$settings = get_option( 'woocommerce_' . $email->id . '_settings', array() );
				foreach ( self::EMAIL_FIELDS as $field ) {
					if ( is_array( $settings ) && isset( $settings[ $field ] ) && '' !== trim( (string) $settings[ $field ] ) ) {
						$out[] = 'woocommerce_' . $email->id . '_settings.' . $field;
					}
				}
			}
			return $out;
		}

		/**
		 * Where the full option list is needed: wp-admin, cron, Action Scheduler,
		 * WP-CLI and the module's REST routes, once WooCommerce has initialised.
		 *
		 * @return bool
		 */
		private static function is_backend() {
			if ( ! did_action( 'woocommerce_init' ) ) {
				return false; // Gateways, zones and emails cannot load yet.
			}
			if ( is_admin() || ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() || did_action( 'action_scheduler_before_execute' ) ) {
				return true;
			}
			// The module's own REST routes (editor, translate); never the Store API.
			// Routing check only: the value is compared, never stored or output.
			$route = isset( $_GET['rest_route'] ) ? (string) wp_unslash( $_GET['rest_route'] ) : ( isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			return false !== strpos( $route, '/uichemy/v1/l10n' ) || self::admin_route( $route );
		}

		/**
		 * WooCommerce's admin REST API (wc/v1…v3, wc-admin): payment gateway and shipping
		 * settings changed there must mark their texts stale. Never the Store API.
		 *
		 * @param string $route Route or request URI.
		 * @return bool
		 */
		private static function admin_route( $route ) {
			return (bool) preg_match( '#/wc/v[0-9]+/|/wc-admin/#', (string) $route );
		}

		/**
		 * Test seam: a lane part.
		 *
		 * @param string $name products | attributes | routing | checkout | emails | fields.
		 * @return object|null
		 */
		public static function part( $name ) {
			return isset( self::$parts[ $name ] ) ? self::$parts[ $name ] : null;
		}
	}
}
