<?php
/**
 * UiChemy Multilingual, WooCommerce lane (L4): product overlay.
 *
 * Products and variations are one object for every language; their units
 * (Uich_L10n_Woo_Extract) are shown at read time through WooCommerce's own
 * getters, which every surface uses: classic templates, blocks, the Store API
 * (block cart and checkout, mini-cart), emails. Registered on the first
 * secondary-language moment of a request (Uich_L10n_Woo::register()); every
 * callback re-checks Uich_L10n_Context, so an email that pushes a language and
 * pops it again leaves the rest of the request untouched.
 *
 * Reads go through Uich_L10n_Units::values(); prefetch() loads the products of
 * a query or of the cart in one query (the_posts, cart session, related IDs,
 * and any batch of products whose meta WordPress loads together, e.g. block
 * product grids). A product and its variations are read in one query that
 * finds the variations itself (prefetch_family_of()): no WC_Product is built
 * for it, which costs WooCommerce's own reads (price transients, tax classes)
 * on pages whose template never builds one. A family the routing already read
 * with the product slug (Uich_L10n_Woo_Routing::source_slug()) reads nothing.
 * Variation names and attributes are in Uich_L10n_Woo_Attributes.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Woo_Products' ) ) {

	/**
	 * Product and variation overlay.
	 */
	final class Uich_L10n_Woo_Products implements Uich_L10n_Overlay {

		/**
		 * Filters added?
		 *
		 * @var bool
		 */
		private $registered = false;

		/**
		 * A single product shown by the main query, prefetched at `wp` with its
		 * variations (one query for the family).
		 *
		 * @var int
		 */
		private $singular = 0;

		/**
		 * Families (a product and its variations) whose units are loaded: "lang:product ID" => true.
		 *
		 * @var array<string,true>
		 */
		private static $families = array();

		/**
		 * Unit object type.
		 *
		 * @return string
		 */
		public function object_type() {
			return 'post';
		}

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

			add_filter( 'woocommerce_product_get_name', array( $this, 'name' ), 10, 2 );
			add_filter( 'woocommerce_product_get_description', array( $this, 'description' ), 10, 2 );
			add_filter( 'woocommerce_product_get_short_description', array( $this, 'short_description' ), 10, 2 );
			add_filter( 'woocommerce_product_get_slug', array( $this, 'slug' ), 10, 2 );
			add_filter( 'woocommerce_product_get_purchase_note', array( $this, 'purchase_note' ), 10, 2 );
			add_filter( 'woocommerce_product_variation_get_description', array( $this, 'variation_description' ), 10, 2 );
			add_filter( 'woocommerce_product_variation_get_purchase_note', array( $this, 'variation_purchase_note' ), 10, 2 );
			add_filter( 'woocommerce_product_title', array( $this, 'title' ), 10, 2 );
			add_filter( 'wp_robots', array( $this, 'robots' ), 20, 1 );
			// SEO plugins print their own robots tag instead of core's.
			add_filter( 'wpseo_robots', array( $this, 'robots_yoast' ), 20, 1 );
			add_filter( 'rank_math/frontend/robots', array( $this, 'robots_rank_math' ), 20, 1 );
			// The canonical and og:url of an untranslated product: its default-language address,
			// as for any page not live in the language. Yoast SEO and Rank
			// Math: Uich_L10n_Compat_Seo::not_live().
			add_filter( 'get_canonical_url', array( $this, 'canonical' ), 30, 2 );
			add_filter( 'uichemy_seo_resolved', array( $this, 'seo_canonical' ), 31, 2 );
			add_filter( 'woocommerce_structured_data_product', array( $this, 'structured_data' ), 20, 2 );
			add_filter( 'woocommerce_structured_data_breadcrumblist', array( $this, 'structured_data' ), 20, 1 );
			add_filter( 'woocommerce_product_get_button_text', array( $this, 'button_text' ), 10, 2 );
			add_filter( 'woocommerce_product_get_downloads', array( $this, 'downloads' ), 10, 2 );
			add_filter( 'woocommerce_product_variation_get_downloads', array( $this, 'downloads' ), 10, 2 );

			// Templates and blocks read the post, not the product object.
			add_filter( 'the_title', array( $this, 'the_title' ), 1, 2 );
			add_filter( 'single_post_title', array( $this, 'single_post_title' ), 1, 2 );
			add_filter( 'the_content', array( $this, 'the_content' ), 1 );
			add_filter( 'get_the_excerpt', array( $this, 'get_the_excerpt' ), 1, 2 );
			add_filter( 'woocommerce_short_description', array( $this, 'wc_short_description' ), 1 );

			// One query per batch of products.
			add_filter( 'the_posts', array( $this, 'prefetch_posts' ), 10, 2 );
			add_action( 'wp', array( $this, 'prefetch_singular' ), 1, 0 );
			add_filter( 'woocommerce_related_products', array( $this, 'prefetch_ids' ), 10, 1 );
			add_action( 'woocommerce_cart_loaded_from_session', array( $this, 'prefetch_cart' ), 10, 1 );
			add_filter( 'woocommerce_permission_list', array( $this, 'prefetch_permissions' ), 10, 1 );
			add_filter( 'update_post_metadata_cache', array( $this, 'prefetch_batch' ), 10, 2 );
		}

		/**
		 * Whether a product stays in the original ("Don't translate" or an address rule): its
		 * texts, slug and description are shown as they are in every language.
		 *
		 * @param int $id Product (or variation) ID.
		 * @return bool
		 */
		public static function kept_original( $id ) {
			if ( ! class_exists( 'Uich_L10n_Overlay_Posts' ) ) {
				return false;
			}
			$parent = (int) wp_get_post_parent_id( (int) $id );
			$check  = 'product_variation' === get_post_type( (int) $id ) && $parent > 0 ? $parent : (int) $id;
			return Uich_L10n_Overlay_Posts::excluded( $check );
		}

		/**
		 * The translation of one unit in the current language, null when none.
		 *
		 * @param int    $id  Product or variation ID.
		 * @param string $key Unit key.
		 * @return string|null
		 */
		public static function unit( $id, $key ) {
			if ( Uich_L10n_Context::is_default() || (int) $id <= 0 || '' === (string) $key || self::kept_original( (int) $id ) ) {
				return null;
			}
			$values = Uich_L10n_Units::values( 'post', (int) $id, Uich_L10n_Context::current() );
			return isset( $values[ $key ] ) && '' !== $values[ $key ] ? $values[ $key ] : null;
		}

		/**
		 * `wp_robots`: a product whose name has no translation in the request
		 * language is not indexed there (its page is the original's text under
		 * another address); links on it are still followed.
		 *
		 * @param array $robots Robots directives.
		 * @return array
		 */
		public function robots( $robots ) {
			if ( self::untranslated_product() ) {
				$robots['noindex'] = true;
				$robots['follow']  = true;
				unset( $robots['index'] );
			}
			return $robots;
		}

		/**
		 * `wpseo_robots` (Yoast SEO): the same rule as robots().
		 *
		 * @param string $robots Robots content, e.g. "index, follow".
		 * @return string
		 */
		public function robots_yoast( $robots ) {
			if ( ! self::untranslated_product() || ! is_string( $robots ) ) {
				return $robots;
			}
			// Keep Yoast's other directives (max-image-preview, …).
			$parts = array_diff( array_map( 'trim', explode( ',', $robots ) ), array( '', 'index', 'noindex', 'follow', 'nofollow' ) );
			return implode( ', ', array_merge( array( 'noindex', 'follow' ), $parts ) );
		}

		/**
		 * `rank_math/frontend/robots` (Rank Math): the same rule as robots().
		 *
		 * @param array $robots Robots directives.
		 * @return array
		 */
		public function robots_rank_math( $robots ) {
			if ( self::untranslated_product() ) {
				$robots           = is_array( $robots ) ? $robots : array();
				$robots['index']  = 'noindex';
				$robots['follow'] = 'follow';
			}
			return $robots;
		}

		/**
		 * `get_canonical_url` (30): an untranslated product's canonical is its
		 * default-language address.
		 *
		 * @param string       $url  Canonical URL.
		 * @param WP_Post|null $post Post.
		 * @return string
		 */
		public function canonical( $url, $post = null ) {
			if ( ! $url || ! $post instanceof WP_Post || (int) get_queried_object_id() !== (int) $post->ID || ! self::untranslated_product() ) {
				return $url;
			}
			return Uich_L10n_Links_Filter::permalink_in( (int) $post->ID, Uich_L10n_Languages::default_code() );
		}

		/**
		 * `uichemy_seo_resolved` (31): the same for UiChemy SEO's canonical (og:url follows it).
		 *
		 * @param array        $out  Resolved head values.
		 * @param WP_Post|null $post Post.
		 * @return array
		 */
		public function seo_canonical( $out, $post = null ) {
			if ( ! is_array( $out ) || ! $post instanceof WP_Post || (int) get_queried_object_id() !== (int) $post->ID || ! isset( $out['canonical']['value'] ) || '' === (string) $out['canonical']['value'] || ! self::untranslated_product() ) {
				return $out;
			}
			$out['canonical']['value'] = Uich_L10n_Links_Filter::permalink_in( (int) $post->ID, Uich_L10n_Languages::default_code() );
			return $out;
		}

		/**
		 * `woocommerce_structured_data_product`, `woocommerce_structured_data_breadcrumblist`: on an
		 * untranslated product's page its own address in the JSON-LD (`url`, `@id`, offer `url`, the
		 * breadcrumb's last item) is its default-language address, as its canonical.
		 *
		 * @param array $markup Markup.
		 * @return array
		 */
		public function structured_data( $markup ) {
			$id = (int) get_queried_object_id();
			if ( ! is_array( $markup ) || $id <= 0 || ! self::untranslated_product() ) {
				return $markup;
			}
			$here = (string) get_permalink( $id );
			$home = (string) Uich_L10n_Links_Filter::permalink_in( $id, Uich_L10n_Languages::default_code() );
			if ( '' === $here || '' === $home || $here === $home ) {
				return $markup;
			}
			$swap = static function ( $value ) use ( &$swap, $here, $home ) {
				if ( is_array( $value ) ) {
					return array_map( $swap, $value );
				}
				return is_string( $value ) && 0 === strpos( $value, $here ) ? $home . substr( $value, strlen( $here ) ) : $value;
			};
			return $swap( $markup );
		}

		/**
		 * Whether the request is a product page in a secondary language whose name
		 * has no translation there.
		 *
		 * @return bool
		 */
		public static function untranslated_product() {
			if ( Uich_L10n_Context::is_default() || ! is_singular( 'product' ) ) {
				return false;
			}
			$id = (int) get_queried_object_id();
			return $id > 0 && null === self::unit( $id, Uich_L10n_Unit_Key::field( 'post_title' ) );
		}

		/**
		 * Load the units of many products in the current language (one query).
		 *
		 * @param int[] $ids Product or variation IDs.
		 * @return void
		 */
		public static function prefetch( array $ids ) {
			$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
			if ( $ids && ! Uich_L10n_Context::is_default() ) {
				Uich_L10n_Units::prefetch( 'post', $ids, Uich_L10n_Context::current() );
			}
		}

		/*
		-------------------------------------------------------------------
		 * Product getters.
		 * -----------------------------------------------------------------
		 */

		/**
		 * Product name.
		 *
		 * @param string     $value   Name.
		 * @param WC_Product $product Product.
		 * @return string
		 */
		public function name( $value, $product ) {
			$t = self::unit( self::id( $product ), Uich_L10n_Unit_Key::field( 'post_title' ) );
			return null === $t ? $value : $t;
		}

		/**
		 * Product description.
		 *
		 * @param string     $value   Description.
		 * @param WC_Product $product Product.
		 * @return string
		 */
		public function description( $value, $product ) {
			return $this->content( $value, self::id( $product ), self::edit( $product, 'description', $value ) );
		}

		/**
		 * Product short description.
		 *
		 * @param string     $value   Short description.
		 * @param WC_Product $product Product.
		 * @return string
		 */
		public function short_description( $value, $product ) {
			return $this->html( $value, self::id( $product ), Uich_L10n_Unit_Key::field( 'post_excerpt' ), self::edit( $product, 'short_description', $value ) );
		}

		/**
		 * Product slug (as a URL slug).
		 *
		 * @param string     $value   Slug.
		 * @param WC_Product $product Product.
		 * @return string
		 */
		public function slug( $value, $product ) {
			$t = self::translated_slug( self::id( $product ) );
			return '' === $t ? $value : $t;
		}

		/**
		 * Purchase note.
		 *
		 * @param string     $value   Note.
		 * @param WC_Product $product Product.
		 * @return string
		 */
		public function purchase_note( $value, $product ) {
			return $this->html( $value, self::id( $product ), Uich_L10n_Unit_Key::meta( '_purchase_note' ), self::edit( $product, 'purchase_note', $value ) );
		}

		/**
		 * External product button text (single product, loops, blocks: every
		 * surface asks get_button_text()).
		 *
		 * @param string     $value   Button text.
		 * @param WC_Product $product Product.
		 * @return string
		 */
		public function button_text( $value, $product = null ) {
			if ( '' === (string) $value ) {
				return $value; // WooCommerce's own "Buy product" follows the locale.
			}
			$t = self::unit( self::id( $product ), Uich_L10n_Unit_Key::meta( '_button_text' ) );
			return null === $t ? $value : $t;
		}

		/**
		 * Downloadable files with their names translated (My Account >
		 * Downloads, order received, customer emails: all read the product's
		 * get_downloads() / get_file()). The objects are copies: the product's
		 * own data (saved from 'edit' values) never holds a translation; IDs and
		 * file URLs are unchanged.
		 *
		 * @param WC_Product_Download[] $downloads Downloads by download ID.
		 * @param WC_Product            $product   Product or variation.
		 * @return WC_Product_Download[]
		 */
		public function downloads( $downloads, $product = null ) {
			$id = self::id( $product );
			if ( ! is_array( $downloads ) || ! $downloads || $id <= 0 || Uich_L10n_Context::is_default() ) {
				return $downloads;
			}
			$out = array();
			foreach ( $downloads as $download_id => $download ) {
				$t = $download instanceof WC_Product_Download ? self::unit( $id, Uich_L10n_Woo_Extract::download_key( (string) $download_id ) ) : null;
				if ( null !== $t ) {
					$download = clone $download;
					$download->set_name( $t );
				}
				$out[ $download_id ] = $download;
			}
			return $out;
		}

		/**
		 * The translated slug of a product, '' when none.
		 *
		 * @param int $id Product ID.
		 * @return string
		 */
		public static function translated_slug( $id ) {
			$t = self::unit( $id, Uich_L10n_Unit_Key::field( 'slug' ) );
			return null === $t ? '' : sanitize_title( $t );
		}

		/**
		 * A product's translated slug in a given language ('' when none, or the
		 * default language).
		 *
		 * @param int    $id   Product ID.
		 * @param string $lang Language code.
		 * @return string
		 */
		public static function translated_slug_in( $id, $lang ) {
			if ( (int) $id <= 0 || '' === (string) $lang || Uich_L10n_Languages::is_default( $lang ) || self::kept_original( (int) $id ) ) {
				return '';
			}
			$values = Uich_L10n_Units::values( 'post', (int) $id, (string) $lang );
			$key    = Uich_L10n_Unit_Key::field( 'slug' );
			return isset( $values[ $key ] ) && '' !== $values[ $key ] ? sanitize_title( $values[ $key ] ) : '';
		}

		/*
		-------------------------------------------------------------------
		 * Variations.
		 * -----------------------------------------------------------------
		 */

		/**
		 * Variation description.
		 *
		 * @param string               $value     Description.
		 * @param WC_Product_Variation $variation Variation.
		 * @return string
		 */
		public function variation_description( $value, $variation ) {
			$id = self::id( $variation );
			if ( $id && ! Uich_L10n_Context::is_default() ) {
				$this->prefetch_family( $variation );
			}
			return $this->html( $value, $id, Uich_L10n_Unit_Key::meta( '_variation_description' ), self::edit( $variation, 'description', $value ) );
		}

		/**
		 * Variation purchase note: WooCommerce shows the parent's when the
		 * variation has none.
		 *
		 * @param string               $value     Note.
		 * @param WC_Product_Variation $variation Variation.
		 * @return string
		 */
		public function variation_purchase_note( $value, $variation ) {
			if ( ! $variation instanceof WC_Product || '' !== (string) $variation->get_purchase_note( 'edit' ) ) {
				return $value;
			}
			$parent_id = (int) $variation->get_parent_id();
			$source    = (string) get_post_meta( $parent_id, '_purchase_note', true );
			return $this->html( $value, $parent_id, Uich_L10n_Unit_Key::meta( '_purchase_note' ), $source );
		}

		/**
		 * Filter for `get_title()`: a variation's title is its parent's title.
		 *
		 * @param string     $title   Title.
		 * @param WC_Product $product Product.
		 * @return string
		 */
		public function title( $title, $product ) {
			if ( ! $product instanceof WC_Product || ! $product->is_type( 'variation' ) ) {
				return $title; // get_name() is already translated.
			}
			$t = self::unit( (int) $product->get_parent_id(), Uich_L10n_Unit_Key::field( 'post_title' ) );
			return null === $t ? $title : $t;
		}

		/*
		-------------------------------------------------------------------
		 * Post-level reads (templates, blocks).
		 * -----------------------------------------------------------------
		 */

		/**
		 * Filter `the_title` for products.
		 *
		 * @param string $title Title.
		 * @param int    $id    Post ID.
		 * @return string
		 */
		public function the_title( $title, $id = 0 ) {
			if ( Uich_L10n_Context::is_default() || ! $id ) {
				return $title;
			}
			return $this->product_title( $title, (int) $id, self::loaded_type( (int) $id ) );
		}

		/**
		 * The document title of a single product.
		 *
		 * @param string  $title Title.
		 * @param WP_Post $post  Post.
		 * @return string
		 */
		public function single_post_title( $title, $post = null ) {
			return $post instanceof WP_Post && ! Uich_L10n_Context::is_default() ? $this->product_title( $title, (int) $post->ID, (string) $post->post_type ) : $title;
		}

		/**
		 * A product's translated title, the title unchanged for any other type.
		 *
		 * @param string $title Title.
		 * @param int    $id    Post ID.
		 * @param string $type  Its post type.
		 * @return string
		 */
		private function product_title( $title, $id, $type ) {
			if ( 'product' !== $type ) {
				return $title;
			}
			$t = self::unit( $id, Uich_L10n_Unit_Key::field( 'post_title' ) );
			return null === $t ? $title : $t;
		}

		/**
		 * The type of a post already in the post cache (or held as the global or
		 * queried post), '' when it is not loaded.
		 * Callers of the_title() hold the post (get_the_title() loaded it); rows
		 * of a custom query (calendar, archives list) are posts, never products
		 * shown as such, so a post that is not loaded is not looked up (one
		 * query per title on a long list otherwise).
		 *
		 * @param int $id Post ID.
		 * @return string
		 */
		private static function loaded_type( $id ) {
			$post = wp_cache_get( (int) $id, 'posts' );
			if ( is_object( $post ) && isset( $post->post_type ) ) {
				return (string) $post->post_type;
			}
			// The post being shown, also when its cache entry was dropped meanwhile
			// (WooCommerce's breadcrumb reads the global post): no query.
			$held = isset( $GLOBALS['post'] ) ? $GLOBALS['post'] : null;
			if ( ! ( $held instanceof WP_Post && (int) $held->ID === (int) $id ) ) {
				$held = get_queried_object();
			}
			return $held instanceof WP_Post && (int) $held->ID === (int) $id ? (string) $held->post_type : '';
		}

		/**
		 * Filter `the_content` of the product being shown.
		 *
		 * @param string $content Content.
		 * @return string
		 */
		public function the_content( $content ) {
			$post = $this->current_product_post();
			if ( ! $post || ! self::same_text( $content, $post->post_content ) ) {
				return $content;
			}
			return $this->content( $content, $post->ID, $post->post_content );
		}

		/**
		 * Filter `get_the_excerpt` for products.
		 *
		 * @param string       $excerpt Excerpt.
		 * @param WP_Post|null $post    Post.
		 * @return string
		 */
		public function get_the_excerpt( $excerpt, $post = null ) {
			if ( Uich_L10n_Context::is_default() || ! $post instanceof WP_Post || 'product' !== $post->post_type || ! self::same_text( $excerpt, $post->post_excerpt ) ) {
				return $excerpt;
			}
			return $this->html( $excerpt, $post->ID, Uich_L10n_Unit_Key::field( 'post_excerpt' ), $post->post_excerpt );
		}

		/**
		 * The single-product short description template.
		 *
		 * @param string $excerpt Excerpt.
		 * @return string
		 */
		public function wc_short_description( $excerpt ) {
			$post = $this->current_product_post();
			if ( ! $post || ! self::same_text( $excerpt, $post->post_excerpt ) ) {
				return $excerpt;
			}
			return $this->html( $excerpt, $post->ID, Uich_L10n_Unit_Key::field( 'post_excerpt' ), $post->post_excerpt );
		}

		/*
		-------------------------------------------------------------------
		 * Prefetch.
		 * -----------------------------------------------------------------
		 */

		/**
		 * Prefetch the products a query returned.
		 *
		 * @param WP_Post[]     $posts Posts.
		 * @param WP_Query|null $query Query.
		 * @return WP_Post[]
		 */
		public function prefetch_posts( $posts, $query = null ) {
			if ( Uich_L10n_Context::is_default() || ! is_array( $posts ) ) {
				return $posts;
			}
			if ( $query instanceof WP_Query && $query->is_main_query() && $query->is_singular() && 1 === count( $posts ) && $posts[0] instanceof WP_Post && 'product' === $posts[0]->post_type && ! did_action( 'wp' ) ) {
				$this->singular = (int) $posts[0]->ID; // Prefetched at `wp`, with its variations.
				return $posts;
			}
			$ids = array();
			foreach ( $posts as $post ) {
				if ( $post instanceof WP_Post && in_array( $post->post_type, Uich_L10n_Woo_Extract::TYPES, true ) ) {
					$ids[] = $post->ID;
					if ( $post->post_parent ) {
						$ids[] = $post->post_parent;
					}
				}
			}
			self::prefetch( $ids );
			return $posts;
		}

		/**
		 * `wp`: the single product of the main query with its variations, in one
		 * query (prefetch_family_of()); nothing when the product slug lookup
		 * already read the family.
		 *
		 * @return void
		 */
		public function prefetch_singular() {
			$id             = $this->singular;
			$this->singular = 0;
			if ( $id <= 0 || Uich_L10n_Context::is_default() ) {
				return;
			}
			self::prefetch_family_of( $id, Uich_L10n_Context::current() );
		}

		/**
		 * The units of a product and of its variations in one query, without
		 * building the product (WooCommerce's read of a variable product primes
		 * its price transients and tax classes). Each object of the family is
		 * handed to the units memo (Uich_L10n_Units::prime()), an object without
		 * units too, so no later read queries it. Once per family and language.
		 *
		 * @param int    $id   Product ID (a variation's parent).
		 * @param string $lang Language code.
		 * @return void
		 */
		public static function prefetch_family_of( $id, $lang ) {
			global $wpdb;
			$id   = (int) $id;
			$lang = (string) $lang;
			if ( $id <= 0 || '' === $lang || Uich_L10n_Languages::is_default( $lang ) || isset( self::$families[ $lang . ':' . $id ] ) || ! Uich_L10n_Schema::ready() ) {
				return;
			}
			self::$families[ $lang . ':' . $id ] = true;
			$table                               = Uich_L10n_Schema::units_table();
			$states                              = implode( ',', array_fill( 0, count( Uich_L10n_Units::VISIBLE ), '%s' ) );
			$source                              = Uich_L10n_Schema::current() ? 'u.source' : 'NULL AS source';
			$rows                                = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT p.ID AS object_id, u.ukey, u.value, {$source} FROM {$wpdb->posts} p LEFT JOIN {$table} u ON ( u.object_type = 'post' AND u.object_id = p.ID AND u.lang = %s AND u.state IN ({$states}) ) WHERE p.ID = %d OR ( p.post_parent = %d AND p.post_type = 'product_variation' AND p.post_status IN ('publish','private') )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					array_merge( array( $lang ), Uich_L10n_Units::VISIBLE, array( $id, $id ) )
				),
				ARRAY_A
			);
			$family                              = array();
			foreach ( (array) $rows as $row ) {
				$oid = (int) $row['object_id'];
				if ( ! isset( $family[ $oid ] ) ) {
					$family[ $oid ] = array();
				}
				if ( null !== $row['ukey'] && Uich_L10n_Pipeline::render_ok( (string) $row['value'], $row['source'], (string) $row['ukey'] ) ) { // The render gate.
					$family[ $oid ][ (string) $row['ukey'] ] = (string) $row['value'];
				}
			}
			foreach ( $family as $oid => $values ) {
				Uich_L10n_Units::prime( 'post', (int) $oid, $lang, $values );
			}
		}

		/**
		 * A family whose every visible unit a caller already handed to the units
		 * memo (the product slug lookup reads the product and its variations).
		 *
		 * @param int    $id   Product ID.
		 * @param string $lang Language code.
		 * @return void
		 */
		public static function family_loaded( $id, $lang ) {
			if ( (int) $id > 0 && '' !== (string) $lang ) {
				self::$families[ (string) $lang . ':' . (int) $id ] = true;
			}
		}

		/**
		 * Test seam: forget which families are loaded (after Uich_L10n_Units::flush_all()).
		 *
		 * @return void
		 */
		public static function reset() {
			self::$families = array();
		}

		/**
		 * `update_post_metadata_cache` (meta.php, before the meta query): a batch
		 * of products whose meta WordPress loads together (block product grids,
		 * `_prime_post_caches()` of product IDs) gets its units in one query,
		 * before each product's text is read one by one. Products already loaded
		 * read nothing (Uich_L10n_Units::prefetch()). Batches of variations are
		 * left alone: WooCommerce loads them for stock and price checks, and a
		 * variation's text comes with its family (prefetch_family_of()).
		 *
		 * @param mixed $check      Short-circuit value (returned unchanged).
		 * @param int[] $object_ids Post IDs whose meta is about to be loaded.
		 * @return mixed
		 */
		public function prefetch_batch( $check, $object_ids = array() ) {
			if ( Uich_L10n_Context::is_default() || ! is_array( $object_ids ) || count( $object_ids ) < 2 ) {
				return $check;
			}
			$ids = array();
			foreach ( $object_ids as $id ) {
				$post = wp_cache_get( (int) $id, 'posts' );
				if ( is_object( $post ) && isset( $post->post_type ) && 'product' === $post->post_type ) {
					$ids[] = (int) $id;
				}
			}
			if ( count( $ids ) > 1 ) {
				self::prefetch( $ids );
			}
			return $check;
		}

		/**
		 * Prefetch related products.
		 *
		 * @param int[] $ids Product IDs.
		 * @return int[]
		 */
		public function prefetch_ids( $ids ) {
			if ( is_array( $ids ) ) {
				self::prefetch( $ids );
			}
			return $ids;
		}

		/**
		 * My Account > Downloads: the products of the customer's download
		 * permissions (wc_get_customer_download_permissions(), read before the
		 * file names are).
		 *
		 * @param object[] $permissions Permission rows.
		 * @return object[]
		 */
		public function prefetch_permissions( $permissions ) {
			if ( is_array( $permissions ) && ! Uich_L10n_Context::is_default() ) {
				$ids = array();
				foreach ( $permissions as $row ) {
					if ( is_object( $row ) && isset( $row->product_id ) ) {
						$ids[] = (int) $row->product_id;
					}
				}
				self::prefetch( $ids );
			}
			return $permissions;
		}

		/**
		 * Prefetch the cart's products and variations.
		 *
		 * @param WC_Cart $cart Cart.
		 * @return void
		 */
		public function prefetch_cart( $cart ) {
			if ( ! $cart instanceof WC_Cart || Uich_L10n_Context::is_default() ) {
				return;
			}
			$ids = array();
			foreach ( (array) $cart->cart_contents as $item ) {
				$ids[] = isset( $item['product_id'] ) ? (int) $item['product_id'] : 0;
				$ids[] = isset( $item['variation_id'] ) ? (int) $item['variation_id'] : 0;
			}
			self::prefetch( $ids );
		}

		/*
		-------------------------------------------------------------------
		 * Helpers.
		 * -----------------------------------------------------------------
		 */

		/**
		 * An HTML field: the translation rebuilt with the source's markup.
		 *
		 * @param string $value  Value as WooCommerce would show it.
		 * @param int    $id     Object ID.
		 * @param string $key    Unit key.
		 * @param string $source Source HTML.
		 * @return string
		 */
		private function html( $value, $id, $key, $source ) {
			$t = self::unit( $id, $key );
			if ( null === $t || '' === (string) $source ) {
				return $value;
			}
			return Uich_L10n_Woo_Html::restore( $t, (string) $source );
		}

		/**
		 * A description: one `f:post_content` unit, or, when Composer sections
		 * own it, block units (`blk:n`) for the text around the sections (the
		 * sections' own units are applied when they render, Uich_L10n_Overlay_Templates).
		 *
		 * @param string $value  Value as WooCommerce would show it.
		 * @param int    $id     Product ID.
		 * @param string $source Stored description.
		 * @return string
		 */
		private function content( $value, $id, $source ) {
			if ( null !== self::unit( $id, Uich_L10n_Unit_Key::field( 'post_content' ) ) ) {
				return $this->html( $value, $id, Uich_L10n_Unit_Key::field( 'post_content' ), $source );
			}
			if ( $id <= 0 || '' === (string) $source || Uich_L10n_Context::is_default() || ! class_exists( 'Uich_L10n_Block_Units' ) || self::kept_original( (int) $id ) ) {
				return $value;
			}
			$blocks   = array();
			$sections = array();
			foreach ( Uich_L10n_Units::values( 'post', (int) $id, Uich_L10n_Context::current() ) as $key => $text ) {
				if ( '' === (string) $text ) {
					continue;
				}
				// A text key names words wherever they are: in a block around the sections, or in a section.
				if ( 0 === strpos( (string) $key, 't:' ) ) {
					$blocks[ (string) $key ] = (string) $text;
				}
				if ( 0 === strpos( (string) $key, 't:' ) ) {
					$sections[ (string) $key ] = (string) $text;
				}
			}
			if ( ! $blocks && ! $sections ) {
				return $value;
			}
			$next = $blocks ? Uich_L10n_Block_Units::apply( (string) $source, $blocks ) : (string) $source;
			$next = $blocks && class_exists( 'Uich_L10n_Native_Html' ) ? Uich_L10n_Native_Html::apply( $next, $blocks ) : $next; // Texts by their words.
			$next = $sections ? self::sections_in( (string) $next, $sections ) : $next;
			return $next === (string) $source ? $value : $next;
		}

		/**
		 * The description's Composer sections with their units written into
		 * their stored markup, before Twig (as the pipeline's writer does). The
		 * product page renders sections through `uichemy/l10n/render_dom` with the
		 * product as the current post; readers without a current post (the Store
		 * API, structured data) get the description from get_description(), so
		 * the sections are translated here.
		 *
		 * @param string $content  Description (block markup).
		 * @param array  $sections `t:` unit key => value.
		 * @return string
		 */
		private static function sections_in( $content, array $sections ) {
			if ( false === strpos( (string) $content, '<!-- wp:uichemy/composer' ) || ! class_exists( 'Uich_L10n_Section_Units' ) || ! function_exists( 'parse_blocks' ) ) {
				return $content;
			}
			$changed = false;
			$walk    = function ( array $blocks ) use ( &$walk, $sections, &$changed ) {
				foreach ( $blocks as $i => $block ) {
					$uid = isset( $block['attrs']['uid'] ) ? (string) $block['attrs']['uid'] : '';
					$raw = isset( $block['attrs']['settings']['raw_html'] ) && is_string( $block['attrs']['settings']['raw_html'] ) ? $block['attrs']['settings']['raw_html'] : '';
					if ( 'uichemy/composer' === $block['blockName'] && '' !== $uid && '' !== $raw ) {
						$out = Uich_L10n_Section_Units::apply( $raw, $sections, $uid ); // The product's texts, whatever section shows them.
						if ( is_string( $out ) && '' !== $out && $out !== $raw ) {
							$blocks[ $i ]['attrs']['settings']['raw_html'] = $out;
							$changed                                       = true;
						}
					}
					if ( ! empty( $block['innerBlocks'] ) ) {
						$blocks[ $i ]['innerBlocks'] = $walk( $block['innerBlocks'] );
					}
				}
				return $blocks;
			};
			$blocks  = $walk( parse_blocks( (string) $content ) );
			return $changed ? serialize_blocks( $blocks ) : $content;
		}

		/**
		 * Prefetch a variation's parent and siblings (the variation form reads
		 * them one by one).
		 *
		 * @param WC_Product $variation Variation.
		 * @return void
		 */
		private function prefetch_family( $variation ) {
			$parent_id = (int) $variation->get_parent_id();
			if ( $parent_id > 0 ) {
				self::prefetch_family_of( $parent_id, Uich_L10n_Context::current() );
			}
		}

		/**
		 * The global post when it is a product and the request is secondary.
		 *
		 * @return WP_Post|null
		 */
		private function current_product_post() {
			if ( Uich_L10n_Context::is_default() ) {
				return null;
			}
			$post = get_post();
			return $post instanceof WP_Post && 'product' === $post->post_type ? $post : null;
		}

		/**
		 * Whether a filtered value still is the source (same text): a filter
		 * that receives some other content is left alone.
		 *
		 * @param string $value  Value.
		 * @param string $source Source.
		 * @return bool
		 */
		private static function same_text( $value, $source ) {
			return Uich_L10n_Hash::normalize( wp_strip_all_tags( (string) $value ) ) === Uich_L10n_Hash::normalize( wp_strip_all_tags( (string) $source ) );
		}

		/**
		 * The stored value of a prop (no filter).
		 *
		 * @param WC_Product $product Product.
		 * @param string     $prop    Prop.
		 * @param string     $value   Fallback.
		 * @return string
		 */
		private static function edit( $product, $prop, $value ) {
			$getter = 'get_' . $prop;
			return $product instanceof WC_Product && is_callable( array( $product, $getter ) ) ? (string) $product->$getter( 'edit' ) : (string) $value;
		}

		/**
		 * Product ID.
		 *
		 * @param mixed $product Product.
		 * @return int
		 */
		private static function id( $product ) {
			return $product instanceof WC_Product ? (int) $product->get_id() : 0;
		}

		/**
		 * The product that owns attribute units: the parent of a variation.
		 *
		 * @param mixed $product Product or variation.
		 * @return int
		 */
		public static function parent_id( $product ) {
			if ( ! $product instanceof WC_Product ) {
				return 0;
			}
			return $product->is_type( 'variation' ) ? (int) $product->get_parent_id() : (int) $product->get_id();
		}
	}
}
