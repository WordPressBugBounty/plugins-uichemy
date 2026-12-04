<?php
/**
 * UiChemy Multilingual, WooCommerce lane (L4): custom fields on products.
 *
 * Products and variations are one post for every language, so their
 * custom-field values (UiChemy Custom Fields, ACF, JetEngine) are shown
 * translated at read time.
 *
 *   - Units: the product extractor (Uich_L10n_Woo_Extract) adds the post's
 *     `fld:` units from Uich_L10n_Field_Units::units(), read with this overlay
 *     off (raw()), so a translation never comes back as a source. A person's
 *     text arrives as a `human` unit (Translations list, live editor) and is
 *     read like any other unit.
 *   - Translated values are prepared where things change, never on a page
 *     view: resolving field definitions (field groups, ACF's field posts, the
 *     per-field settings in `uich_l10n_fields`) costs queries. When a
 *     product's units or field values change (extraction, a translation, a
 *     person's edit, a field write), this class computes, with the field
 *     layer and Uich_L10n_Field_Units::build(), the value each field meta key
 *     takes in each language, and keeps it on the product in the meta row
 *     `_uich_l10n_fvals` (written only here; `_uich_l10n_*`, removed by
 *     uninstall, like `_uich_l10n_slugs`):
 *
 *         { v: 1,
 *           src: { meta_key: md5 of the stored row the values were computed from },
 *           l:   { lang: { meta_key: translated value } } }
 *
 *     It is computed at the end of the request that changed something
 *     (shutdown), or at once when that same request reads the product.
 *   - Overlay (registered on the first secondary-language moment of a
 *     request): `get_post_metadata` answers, for a product or variation, the
 *     field meta keys whose value changes in the request language, from that
 *     row (in the post meta cache WooCommerce primed: no query). A value is
 *     used only while the stored row still has the fingerprint it was
 *     computed from, so a value written behind WordPress's back shows as
 *     stored, never as an old translation. Post references (relation fields)
 *     are never changed: one page for every language, so a reference is the
 *     same post in every language. Every other meta key, and every other post,
 *     is untouched.
 *   - Per-field settings or field definitions changed (`uichemy/l10n/fields_changed`,
 *     UiChemy Custom Fields `uich/definition_*` for field groups, ACF
 *     field-group saves): every prepared row is dropped (products show stored
 *     values, never a translation of a field the site owner set to "same in
 *     every language") and the products with field units are prepared again
 *     (at the end of that request when they are few, else in background
 *     jobs). `wp uichemy l10n product-fields` prepares them all at once.
 *   - Sync: a field value, or a WooCommerce text meta (purchase note, external
 *     button text, downloadable files, attributes, variation description),
 *     written on a product outside a post save (CRUD `save()`, REST API, CSV
 *     import, field API, MCP) marks the product for extraction
 *     (Uich_L10n_Sync::on_post(), pipeline lane).
 *   - Field-layer caches: UiChemy Custom Fields and ACF cache values per
 *     request by object ID; a product is one object in every language, so
 *     those caches are dropped when the request language changes (a French
 *     email sent after an English read of the same product).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Woo_Fields' ) ) {

	/**
	 * Custom fields of products and variations.
	 */
	final class Uich_L10n_Woo_Fields {

		/**
		 * Post types whose field values are read through this overlay.
		 */
		const TYPES = array( 'product', 'product_variation' );

		/**
		 * Meta keys WooCommerce reads for every product that are never field values.
		 */
		const SKIP = array(
			'total_sales' => true,
		);

		/**
		 * Prefix of UiChemy Custom Fields value rows (uich_build_meta_key()).
		 */
		const UICHEMY_PREFIX = '_uichemy_gf_';

		/**
		 * Product meta row holding the prepared values.
		 */
		const META = '_uich_l10n_fvals';

		/**
		 * WooCommerce meta holding unit sources (Uich_L10n_Woo_Extract): a write
		 * outside a post save (CRUD, REST, import) re-reads the product.
		 */
		const SOURCE_META = array(
			'_purchase_note'         => true,
			'_button_text'           => true,
			'_downloadable_files'    => true,
			'_product_attributes'    => true,
			'_variation_description' => true,
		);

		/**
		 * Background job preparing products after a settings change.
		 */
		const JOB = 'uichemy/l10n/woo_prepare_fields';

		/**
		 * Products prepared in the request that changed the settings; more go to jobs.
		 */
		const INLINE = 50;

		/**
		 * Products per background job.
		 */
		const JOB_SIZE = 50;

		/**
		 * Raw reads in progress (overlay off).
		 *
		 * @var int
		 */
		private static $raw = 0;

		/**
		 * Filters added?
		 *
		 * @var bool
		 */
		private $registered = false;

		/**
		 * Changed field values of this request: lang => post ID => meta key => value.
		 *
		 * @var array<string,array<int,array<string,mixed>>>
		 */
		private static $plans = array();

		/**
		 * Products whose prepared values must be computed again: ID => true.
		 *
		 * @var array<int,true>
		 */
		private static $dirty = array();

		/**
		 * Always-on hooks (module running, WooCommerce active).
		 *
		 * @return void
		 */
		public function init() {
			add_action( 'added_post_meta', array( __CLASS__, 'on_meta' ), 20, 3 );
			add_action( 'updated_post_meta', array( __CLASS__, 'on_meta' ), 20, 3 );
			add_action( 'deleted_post_meta', array( __CLASS__, 'on_meta' ), 20, 3 );
			add_action( 'uichemy/l10n/units_changed', array( __CLASS__, 'units_changed' ), 10, 3 );
			add_action( 'uichemy/l10n/language_changed', array( __CLASS__, 'language_changed' ), 5, 0 );
			add_action( 'uichemy/l10n/fields_changed', array( __CLASS__, 'invalidate' ), 10, 0 );
			foreach ( array( 'uich/definition_saved', 'uich/definition_deleted', 'uich/definition_changed', 'uich/definition_restored', 'uich/definition_deleted_permanently' ) as $hook ) {
				add_action( $hook, array( __CLASS__, 'definition_changed' ), 20, 2 );
			}
			foreach ( array( 'acf/update_field_group', 'acf/delete_field_group', 'acf/trash_field_group', 'acf/untrash_field_group' ) as $hook ) {
				add_action( $hook, array( __CLASS__, 'invalidate' ), 20, 0 );
			}
			add_action( 'shutdown', array( __CLASS__, 'settle' ), 20, 0 );
			add_action( self::JOB, array( __CLASS__, 'run_job' ), 10, 1 );
			if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
				WP_CLI::add_command( 'uichemy l10n product-fields', array( __CLASS__, 'cli' ) );
			}
		}

		/**
		 * Prepare the translated custom-field values of every product that has
		 * field units (products translated before this version, or after a
		 * restore).
		 *
		 * ## EXAMPLES
		 *
		 *     wp uichemy l10n product-fields
		 *
		 * @return void
		 */
		public static function cli() {
			$ids = self::field_products();
			foreach ( $ids as $id ) {
				self::touch( $id );
			}
			self::settle();
			WP_CLI::success( sprintf( '%d product(s) prepared.', count( $ids ) ) );
		}

		/**
		 * Add the overlay (once per request).
		 *
		 * @param string $lang Language of the request.
		 * @return void
		 */
		public function register( $lang ) {
			if ( $this->registered ) {
				return;
			}
			$this->registered = true;
			add_filter( 'get_post_metadata', array( $this, 'meta' ), 10, 4 );
		}

		/**
		 * Run a callback with the overlay off (stored values).
		 *
		 * @param callable $fn Callback.
		 * @return mixed What the callback returned.
		 */
		public static function raw( $fn ) {
			++self::$raw;
			try {
				return call_user_func( $fn );
			} finally {
				--self::$raw;
			}
		}

		/**
		 * `get_post_metadata`: a product's field value in the request language.
		 *
		 * @param mixed  $value     Null, or what an earlier filter returned.
		 * @param int    $object_id Post ID.
		 * @param string $meta_key  Meta key ('' = every key).
		 * @param bool   $single    One value.
		 * @return mixed
		 */
		public function meta( $value, $object_id, $meta_key = '', $single = false ) {
			if ( null !== $value || self::$raw > 0 || ! is_string( $meta_key ) || isset( self::SKIP[ $meta_key ] ) ) {
				return $value;
			}
			if ( '' !== $meta_key && '_' === $meta_key[0] && 0 !== strpos( $meta_key, self::UICHEMY_PREFIX ) ) {
				return $value; // WooCommerce and WordPress internals, ACF reference rows.
			}
			if ( Uich_L10n_Context::is_default() ) {
				return $value;
			}
			$id = (int) $object_id;
			if ( $id <= 0 || ! in_array( self::loaded_type( $id ), self::TYPES, true ) ) {
				return $value;
			}
			$plan = self::plan( $id, Uich_L10n_Context::current() );
			if ( ! $plan ) {
				return $value;
			}
			if ( '' === $meta_key ) {
				// Every key (raw rows, as the meta cache holds them).
				$all = self::raw(
					function () use ( $id ) {
						return get_post_meta( $id );
					}
				);
				if ( ! is_array( $all ) ) {
					return $value;
				}
				foreach ( $plan as $key => $next ) {
					if ( isset( $all[ $key ] ) ) {
						$all[ $key ] = array( maybe_serialize( $next ) );
					}
				}
				return $all;
			}
			return array_key_exists( $meta_key, $plan ) ? array( $plan[ $meta_key ] ) : $value;
		}

		/**
		 * The field values of a product that change in a language: meta key =>
		 * value (single-row meta keys only). Read from the prepared row; no
		 * field definition is resolved here.
		 *
		 * @param int    $id   Product or variation ID.
		 * @param string $lang Language code.
		 * @return array<string,mixed>
		 */
		public static function plan( $id, $lang ) {
			$id   = (int) $id;
			$lang = (string) $lang;
			if ( isset( self::$dirty[ $id ] ) ) {
				self::settle_one( $id ); // This request changed it: prepare it now.
			}
			if ( isset( self::$plans[ $lang ][ $id ] ) ) {
				return self::$plans[ $lang ][ $id ];
			}
			self::$plans[ $lang ][ $id ] = self::raw(
				function () use ( $id, $lang ) {
					return self::read_plan( $id, $lang );
				}
			);
			return self::$plans[ $lang ][ $id ];
		}

		/**
		 * Build a plan from the prepared row (call with the overlay off).
		 *
		 * @param int    $id   Product or variation ID.
		 * @param string $lang Language code.
		 * @return array<string,mixed>
		 */
		private static function read_plan( $id, $lang ) {
			$data = get_post_meta( $id, self::META, true );
			if ( ! is_array( $data ) || ! isset( $data['src'] ) || ! is_array( $data['src'] ) ) {
				return array();
			}
			$texts = isset( $data['l'][ $lang ] ) && is_array( $data['l'][ $lang ] ) ? $data['l'][ $lang ] : array();
			if ( ! $texts ) {
				return array();
			}
			$out  = array();
			$rows = array();
			foreach ( array_keys( $texts ) as $meta_key ) {
				$meta_key = (string) $meta_key;
				$stored   = get_post_meta( $id, $meta_key, false );
				if ( ! is_array( $stored ) || 1 !== count( $stored ) ) {
					continue;
				}
				$rows[ $meta_key ] = $stored[0];
				$current           = isset( $data['src'][ $meta_key ] ) && self::fingerprint( $stored[0] ) === $data['src'][ $meta_key ];
				// A row changed since it was prepared shows as stored.
				$out[ $meta_key ] = $current ? $texts[ $meta_key ] : $stored[0];
			}
			foreach ( $out as $meta_key => $next ) {
				if ( $next === $rows[ $meta_key ] ) {
					unset( $out[ $meta_key ] );
				}
			}
			return $out;
		}

		/**
		 * Compute what a product's field meta keys hold in every secondary
		 * language (field layer resolved here, overlay off).
		 *
		 * @param int $id Product or variation ID.
		 * @return array|null The prepared row, null when no field value of the product changes with the language.
		 */
		public static function compute( $id ) {
			$id = (int) $id;
			if ( ! class_exists( 'Uich_L10n_Fields' ) || ! class_exists( 'Uich_L10n_Field_Units' ) || ! Uich_L10n_Fields::available() ) {
				return null;
			}
			return self::raw(
				function () use ( $id ) {
					$leaves = Uich_L10n_Fields::leaves( $id );
					if ( ! $leaves ) {
						return null;
					}
					$rows = array();
					$src  = array();
					foreach ( $leaves as $leaf ) {
						$meta_key = (string) $leaf['meta_key'];
						if ( ! array_key_exists( $meta_key, $rows ) ) {
							$stored            = get_post_meta( $id, $meta_key, false );
							$rows[ $meta_key ] = is_array( $stored ) && 1 === count( $stored ) ? array( $stored[0] ) : null;
							if ( null !== $rows[ $meta_key ] ) {
								$src[ $meta_key ] = self::fingerprint( $stored[0] );
							}
						}
					}
					$texts   = array();
					$sources = Uich_L10n_Field_Units::units( $id );
					if ( $sources ) {
						foreach ( array_keys( Uich_L10n_Languages::secondary() ) as $lang ) {
							$values = array();
							foreach ( Uich_L10n_Units::values( 'post', $id, (string) $lang ) as $key => $text ) {
								if ( 0 === strpos( (string) $key, 'fld:' ) && is_string( $text ) && '' !== $text ) {
									$values[ (string) $key ] = $text;
								}
							}
							$values = self::usable( $values, $sources );
							if ( ! $values ) {
								continue;
							}
							// Language '': references stay as stored (one page for every language).
							foreach ( Uich_L10n_Field_Units::build( $id, '', $values ) as $meta_key => $next ) {
								if ( isset( $rows[ $meta_key ] ) && $rows[ $meta_key ][0] !== $next ) {
									$texts[ (string) $lang ][ (string) $meta_key ] = $next;
								}
							}
						}
					}
					if ( ! $texts ) {
						return null;
					}
					$keep = array();
					foreach ( $texts as $values ) {
						$keep = array_merge( $keep, array_keys( $values ) );
					}
					return array(
						'v'   => 1,
						'src' => array_intersect_key( $src, array_flip( $keep ) ),
						'l'   => $texts,
					);
				}
			);
		}

		/**
		 * Unit values whose code spans (Twig, shortcodes) still match the
		 * source's (a stale value written for an older source is skipped).
		 *
		 * @param array<string,string> $values  Unit values.
		 * @param array<string,string> $sources Source units.
		 * @return array<string,string>
		 */
		private static function usable( array $values, array $sources ) {
			$out = array();
			foreach ( $values as $key => $value ) {
				if ( ! isset( $sources[ $key ] ) ) {
					continue;
				}
				if ( is_callable( array( 'Uich_L10n_Pipeline', 'spans_match' ) ) && ! Uich_L10n_Pipeline::spans_match( $value, $sources[ $key ] ) ) {
					continue;
				}
				$out[ $key ] = $value;
			}
			return $out;
		}

		/**
		 * Mark a product for preparing again (end of request, or its next read).
		 *
		 * @param int $id Product or variation ID.
		 * @return void
		 */
		public static function touch( $id ) {
			$id = (int) $id;
			if ( $id > 0 ) {
				self::$dirty[ $id ] = true;
				self::forget( $id );
			}
		}

		/**
		 * Prepare every marked product (shutdown, after the pipeline's own
		 * shutdown sync; tests).
		 *
		 * @return void
		 */
		public static function settle() {
			foreach ( array_keys( self::$dirty ) as $id ) {
				self::settle_one( (int) $id );
			}
		}

		/**
		 * Prepare one product and store the row when it changed.
		 *
		 * @param int $id Product or variation ID.
		 * @return void
		 */
		private static function settle_one( $id ) {
			unset( self::$dirty[ $id ] );
			self::forget( $id );
			if ( ! class_exists( 'Uich_L10n_Core' ) || ! Uich_L10n_Core::active() ) {
				return;
			}
			$post = get_post( $id );
			if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, self::TYPES, true ) ) {
				return; // Deleted (or rolled back) since it was marked.
			}
			$next = self::compute( $id );
			$now  = self::raw(
				function () use ( $id ) {
					return get_post_meta( $id, self::META, true );
				}
			);
			if ( null === $next ) {
				if ( '' !== $now ) {
					delete_post_meta( $id, self::META );
				}
			} elseif ( $now !== $next ) {
				update_post_meta( $id, self::META, $next );
			}
			self::forget( $id );
		}

		/**
		 * The fingerprint of a stored meta row.
		 *
		 * @param mixed $row Unserialised row.
		 * @return string
		 */
		private static function fingerprint( $row ) {
			return md5( (string) maybe_serialize( $row ) );
		}

		/**
		 * A meta write on a product or variation:
		 *   - a WooCommerce text meta (CRUD save, REST, import): extract the
		 *     product again (post saves are the pipeline's sync's own);
		 *   - a field value: extract it again and prepare its translated values.
		 * Also forgets this request's computed values for that product.
		 *
		 * @param int|int[] $meta_id   Meta ID(s).
		 * @param int       $object_id Post ID.
		 * @param string    $meta_key  Meta key.
		 * @return void
		 */
		public static function on_meta( $meta_id, $object_id, $meta_key ) {
			$meta_key  = (string) $meta_key;
			$object_id = (int) $object_id;
			if ( '' === $meta_key || isset( self::SKIP[ $meta_key ] ) ) {
				return;
			}
			$woo = isset( self::SOURCE_META[ $meta_key ] );
			if ( ! $woo && '_' === $meta_key[0] && 0 !== strpos( $meta_key, self::UICHEMY_PREFIX ) ) {
				return;
			}
			if ( $object_id <= 0 || ! in_array( (string) get_post_type( $object_id ), self::TYPES, true ) ) {
				return;
			}
			self::forget( $object_id );
			if ( is_callable( array( 'Uich_L10n_Sync', 'writing' ) ) && Uich_L10n_Sync::writing() ) {
				return;
			}
			if ( $woo ) {
				if ( is_callable( array( 'Uich_L10n_Sync', 'on_post' ) ) ) {
					Uich_L10n_Sync::on_post( $object_id );
				}
				return;
			}
			if ( class_exists( 'Uich_L10n_Fields' ) && Uich_L10n_Fields::is_field_meta( $object_id, $meta_key ) ) {
				self::touch( $object_id );
				if ( is_callable( array( 'Uich_L10n_Sync', 'on_post' ) ) ) {
					Uich_L10n_Sync::on_post( $object_id );
				}
			}
		}

		/**
		 * Units of an object changed: prepare its values again.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language ('' = every language).
		 * @return void
		 */
		public static function units_changed( $type, $id = 0, $lang = '' ) {
			if ( 'post' === $type && (int) $id > 0 && in_array( (string) get_post_type( (int) $id ), self::TYPES, true ) ) {
				self::touch( (int) $id );
			}
		}

		/**
		 * A UiChemy Custom Fields definition changed: field groups (not post
		 * types or taxonomies) decide which product values are fields.
		 *
		 * @param int    $post_id Definition ID.
		 * @param string $kind    Definition kind ('' = unknown).
		 * @return void
		 */
		public static function definition_changed( $post_id = 0, $kind = '' ) {
			if ( '' === (string) $kind || 'group_fields' === (string) $kind ) {
				self::invalidate();
			}
		}

		/**
		 * Field settings or definitions changed: drop every prepared row (the
		 * products show stored values meanwhile) and prepare those products,
		 * and every product with field units, again with the new settings: at
		 * the end of this request for a few, in background jobs for more.
		 *
		 * @return int Products to prepare.
		 */
		public static function invalidate() {
			self::$plans = array();
			$ids         = self::field_products();
			delete_post_meta_by_key( self::META );
			self::schedule( $ids );
			return count( $ids );
		}

		/**
		 * Products and variations that have field units or a prepared row.
		 *
		 * @return int[]
		 */
		public static function field_products() {
			global $wpdb;
			if ( ! class_exists( 'Uich_L10n_Schema' ) || ! Uich_L10n_Schema::ready() ) {
				return array();
			}
			$units = Uich_L10n_Schema::units_table();
			$ids   = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT DISTINCT u.object_id FROM {$units} u INNER JOIN {$wpdb->posts} p ON ( p.ID = u.object_id AND p.post_type IN ('product','product_variation') ) WHERE u.object_type = 'post' AND u.ukey LIKE %s UNION SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					'fld:%',
					self::META
				)
			);
			return array_values( array_unique( array_map( 'intval', (array) $ids ) ) );
		}

		/**
		 * Prepare products again: at the end of this request when they are
		 * few, else in Action Scheduler jobs of JOB_SIZE products.
		 *
		 * @param int[] $ids Product or variation IDs.
		 * @return void
		 */
		public static function schedule( array $ids ) {
			$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
			if ( count( $ids ) > self::INLINE && function_exists( 'as_enqueue_async_action' ) ) {
				foreach ( array_chunk( $ids, self::JOB_SIZE ) as $chunk ) {
					// The same chunk is not queued twice. Checked by its args here, not with
					// the `unique` flag: Action Scheduler before 4.0 ignores args there, so every
					// chunk after the first would be refused.
					if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::JOB, array( $chunk ), 'uich-l10n' ) ) {
						continue;
					}
					as_enqueue_async_action( self::JOB, array( $chunk ), 'uich-l10n' );
				}
				return;
			}
			foreach ( $ids as $id ) {
				self::$dirty[ $id ] = true;
			}
		}

		/**
		 * Background job: prepare some products.
		 *
		 * @param int[] $ids Product or variation IDs.
		 * @return void
		 */
		public static function run_job( $ids = array() ) {
			foreach ( (array) $ids as $id ) {
				self::touch( (int) $id );
			}
			self::settle();
		}

		/**
		 * The request language changed: field-layer value caches are keyed by
		 * object ID, and a product is one object in every language.
		 *
		 * @return void
		 */
		public static function language_changed() {
			if ( function_exists( 'uich_flush_request_cache' ) ) {
				uich_flush_request_cache();
			}
			if ( function_exists( 'acf_get_store' ) ) {
				$store = acf_get_store( 'values' );
				if ( $store && is_callable( array( $store, 'reset' ) ) ) {
					$store->reset();
				}
			}
		}

		/**
		 * Forget the computed values of a product (every language), or of every
		 * product (0).
		 *
		 * @param int $id Post ID, 0 = all.
		 * @return void
		 */
		public static function forget( $id = 0 ) {
			if ( 0 === (int) $id ) {
				self::$plans = array();
				return;
			}
			foreach ( array_keys( self::$plans ) as $lang ) {
				unset( self::$plans[ $lang ][ (int) $id ] );
			}
		}

		/**
		 * Test seam: forget everything, marks included.
		 *
		 * @return void
		 */
		public static function reset() {
			self::$plans = array();
			self::$dirty = array();
		}

		/**
		 * The type of a post already in the post cache, '' when not loaded (a
		 * product whose fields are shown has been loaded; a meta read on a post
		 * that is not loaded is never a product being shown).
		 *
		 * @param int $id Post ID.
		 * @return string
		 */
		private static function loaded_type( $id ) {
			$post = wp_cache_get( (int) $id, 'posts' );
			return is_object( $post ) && isset( $post->post_type ) ? (string) $post->post_type : '';
		}
	}
}
