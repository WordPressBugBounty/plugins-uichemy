<?php
/**
 * UiChemy Multilingual: translated address bases.
 *
 * The rewrite slug of a translated post type (`project`, WooCommerce's `product`), the
 * archive slug a post type names apart from it (`has_archive` as a string) and the rewrite
 * slug of a translated taxonomy (`category`, `product-category`, `project_type`) are site
 * texts: one unit per base per language on the option object (`option`, 0):
 *
 *     f:base:pt:{post type}      the post type's base:        /fr/projets/nom-traduit/, /fr/projets/
 *     f:base:archive:{post type} its archive, when it differs: /fr/realisations/
 *     f:base:tax:{taxonomy}      the taxonomy's base:          /fr/categorie/actualites/
 *
 * The unit's source text is the literal part of the base (before any `%tag%`, so
 * `shop/%product_cat%` reads "shop"), words apart ("product category"); a translation is
 * stored as typed or as the engine wrote it, and used as sanitize_title() of each segment.
 * A translation is used only while it is a translation of the current base (its source
 * hash), visible, and passes refusal(): never a language code, a WordPress word or base,
 * another base in that language, or the address of an existing page.
 *
 * Rewrite rules are never touched (rules never contain a language prefix): the
 * router hands WordPress the request path with the source base (map_request()), and every
 * address the module builds goes through Uich_L10n_Links_Filter::url_for(), which writes the
 * base of the target language (to_lang()). The default language keeps the original bases.
 *
 * The used translations of every language live in one autoloaded option (OPTION), rebuilt
 * when an option unit changes (`uichemy/l10n/units_changed`), so a page reads no query for
 * them. A changed translation keeps the previous one as a former base: under the language
 * prefix the source base and a former base answer one 301 to the current address
 * (Uich_L10n_Router::base_redirect()), and every language's page caches are purged.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Bases' ) ) {

	/**
	 * Translated rewrite and archive bases.
	 */
	class Uich_L10n_Bases {

		/**
		 * Key prefix of a base unit.
		 */
		const PREFIX = 'f:base:';

		/**
		 * Autoloaded option: { map: { lang: { key: slug } }, former: { lang: { key: slug[] } } }.
		 */
		const OPTION = 'uich_l10n_bases';

		/**
		 * Former translations kept per base and language.
		 */
		const FORMER_MAX = 10;

		/**
		 * The translatable bases of this request (null until built).
		 *
		 * @var array<string,array>|null
		 */
		private static $objects = null;

		/**
		 * Post type and taxonomy counts and permalink structure objects() was built with.
		 *
		 * @var string
		 */
		private static $stamp = '';

		/**
		 * Request memo of the path maps: lang => { to_source: [], to_lang: [] }.
		 *
		 * @var array<string,array>
		 */
		private static $maps = array();

		/**
		 * Hooks (every request: the option object can change anywhere).
		 *
		 * @return void
		 */
		public static function init() {
			add_action( 'uichemy/l10n/units_changed', array( __CLASS__, 'units_changed' ), 6, 3 );
			add_action( 'uichemy/l10n/base_changed', array( __CLASS__, 'purge' ), 10, 4 );
			// The bases themselves changed (Settings > Permalinks, WooCommerce's product base):
			// the option object is extracted again, and the used translations checked again.
			foreach ( array( 'category_base', 'tag_base', 'permalink_structure', 'woocommerce_permalinks' ) as $name ) {
				add_action( 'update_option_' . $name, array( __CLASS__, 'bases_moved' ), 20, 0 );
			}
			// The translated post types or taxonomies changed: other bases count.
			add_action( 'update_option_' . Uich_L10n_Core::OPTION, array( __CLASS__, 'bases_moved' ), 30, 0 );
		}

		/**
		 * Whether a unit key is a base key.
		 *
		 * @param string $key Unit key.
		 * @return bool
		 */
		public static function is_key( $key ) {
			return 0 === strpos( (string) $key, self::PREFIX );
		}

		/**
		 * A base unit key.
		 *
		 * @param string $scope pt | archive | tax.
		 * @param string $name  Post type or taxonomy.
		 * @return string '' when invalid.
		 */
		public static function key( $scope, $name ) {
			$key = self::PREFIX . $scope . ':' . $name;
			return Uich_L10n_Unit_Key::is_valid( $key ) ? $key : '';
		}

		/**
		 * The literal part of a rewrite slug: the segments before the first `%tag%`, no slashes
		 * around ("shop/%product_cat%" => "shop").
		 *
		 * @param string $slug Rewrite slug.
		 * @return string
		 */
		public static function literal( $slug ) {
			$slug = (string) $slug;
			$at   = strpos( $slug, '%' );
			if ( false !== $at ) {
				$slug = substr( $slug, 0, $at );
			}
			return trim( (string) preg_replace( '#/+#', '/', $slug ), '/' );
		}

		/**
		 * The translatable bases of the site: key => { scope, name, literal, front }.
		 * `front` is what comes before the base in an address under home (the permalink
		 * structure's front for `with_front` bases, without "index.php/"), so the base's path
		 * is front . literal. Post types and taxonomies not translated have none.
		 *
		 * @return array<string,array>
		 */
		public static function objects() {
			global $wp_rewrite;
			// Built again when a type registers later or permalinks change (cheap: url_for() asks on every link).
			$stamp = did_action( 'registered_post_type' ) . ':' . did_action( 'registered_taxonomy' ) . ':' . did_action( 'unregistered_post_type' ) . ':' . (string) get_option( 'permalink_structure' );
			if ( null !== self::$objects && self::$stamp === $stamp ) {
				return self::$objects;
			}
			self::$stamp   = $stamp;
			self::$objects = array();
			self::$maps    = array();
			$front         = $wp_rewrite instanceof WP_Rewrite ? ltrim( (string) $wp_rewrite->front, '/' ) : '';
			$front         = (string) preg_replace( '#^index\.php(/|$)#', '', $front );
			foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
				if ( self::type_translated( $type ) ) {
					self::add_type_objects( $type, $front );
				}
			}
			foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $tax ) {
				if ( is_array( $tax->rewrite ) && self::taxonomy_translated( (string) $tax->name ) ) {
					self::add_object( 'tax', (string) $tax->name, isset( $tax->rewrite['slug'] ) ? (string) $tax->rewrite['slug'] : '', ! empty( $tax->rewrite['with_front'] ) ? $front : '' );
				}
			}
			return self::$objects;
		}

		/**
		 * For objects(): a translated post type's single base and, when it differs and is not the
		 * WooCommerce shop page, its archive base.
		 *
		 * @param WP_Post_Type $type  Post type.
		 * @param string       $front Permalink front (without "index.php/").
		 * @return void
		 */
		private static function add_type_objects( $type, $front ) {
			$lead    = ! empty( $type->rewrite['with_front'] ) ? $front : '';
			$literal = self::add_object( 'pt', (string) $type->name, isset( $type->rewrite['slug'] ) ? (string) $type->rewrite['slug'] : '', $lead );
			$archive = is_string( $type->has_archive ) ? self::literal( $type->has_archive ) : '';
			if ( '' !== $archive && $archive !== $literal && ! self::shop_archive( $type->name ) ) {
				self::add_object( 'archive', (string) $type->name, $archive, $lead );
			}
		}

		/**
		 * For objects(): one base, when its literal and key are usable.
		 *
		 * @param string $scope 'pt', 'archive' or 'tax'.
		 * @param string $name  Post type or taxonomy.
		 * @param string $slug  Rewrite slug (made literal() here).
		 * @param string $front What comes before the base.
		 * @return string The literal ('' when unusable).
		 */
		private static function add_object( $scope, $name, $slug, $front ) {
			$literal = self::literal( $slug );
			$key     = self::key( $scope, $name );
			if ( '' !== $literal && '' !== $key ) {
				self::$objects[ $key ] = array(
					'scope'   => $scope,
					'name'    => $name,
					'literal' => $literal,
					'front'   => $front,
				);
			}
			return $literal;
		}

		/**
		 * Whether a post type has translated addresses: public, with a rewrite slug, and
		 * translated by the module (Settings > post types, or an overlay type with addresses,
		 * WooCommerce's products). Templates and other non-public types have none.
		 *
		 * @param WP_Post_Type $type Post type.
		 * @return bool
		 */
		private static function type_translated( $type ) {
			if ( ! $type instanceof WP_Post_Type || empty( $type->public ) || ! is_array( $type->rewrite ) || ! is_post_type_viewable( $type ) ) {
				return false;
			}
			if ( in_array( $type->name, Uich_L10n_Languages::post_types(), true ) ) {
				return true;
			}
			return in_array( $type->name, Uich_L10n_Languages::overlay_post_types(), true ) && '' !== Uich_L10n_Languages::mode_for_post_type( $type->name );
		}

		/**
		 * Whether a taxonomy's archives exist in other languages (the rule of
		 * Uich_L10n_Head::translated_taxonomy()): translated, and used by a translated type.
		 *
		 * @param string $taxonomy Taxonomy.
		 * @return bool
		 */
		private static function taxonomy_translated( $taxonomy ) {
			if ( ! in_array( (string) $taxonomy, Uich_L10n_Languages::taxonomies(), true ) ) {
				return false;
			}
			$tax = get_taxonomy( (string) $taxonomy );
			if ( ! $tax || empty( $tax->object_type ) ) {
				return true;
			}
			foreach ( (array) $tax->object_type as $type ) {
				if ( '' !== Uich_L10n_Languages::mode_for_post_type( (string) $type ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Whether a post type's archive is the WooCommerce shop page (its address is that
		 * page's translated slug, not a base).
		 *
		 * @param string $type Post type.
		 * @return bool
		 */
		private static function shop_archive( $type ) {
			return 'product' === $type && function_exists( 'wc_get_page_id' ) && wc_get_page_id( 'shop' ) > 0;
		}

		/**
		 * The units of the option object (Uich_L10n_Extract_Option): key => source text, the
		 * base's words ("product-category" => "product category").
		 *
		 * @return array<string,string>
		 */
		public static function units() {
			$out = array();
			foreach ( self::objects() as $key => $obj ) {
				$out[ $key ] = self::source_text( $obj['literal'] );
			}
			return $out;
		}

		/**
		 * The source text of a base: its words, segments kept apart by "/".
		 *
		 * @param string $literal Base ("product-category", "work/projects").
		 * @return string
		 */
		public static function source_text( $literal ) {
			return trim( str_replace( array( '-', '_' ), ' ', rawurldecode( (string) $literal ) ) );
		}

		/**
		 * A translation as an address part: sanitize_title() of each segment ("Catégorie de
		 * produit" => "categorie-de-produit"; "Travaux / Projets" => "travaux/projets").
		 *
		 * Percent-encoding is decoded first (every layer), so "wp%2dadmin" is checked as
		 * "wp-admin"; sanitize_title() encodes non-Latin letters again, so a stored
		 * value cleans to itself.
		 *
		 * @param string $value Translation.
		 * @return string '' when nothing usable is left.
		 */
		public static function clean( $value ) {
			$value = (string) $value;
			for ( $i = 0; $i < 10 && false !== strpos( $value, '%' ); $i++ ) {
				$decoded = rawurldecode( $value );
				if ( $decoded === $value ) {
					break;
				}
				$value = $decoded;
			}
			$out = array();
			foreach ( explode( '/', wp_strip_all_tags( html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) as $segment ) {
				$segment = sanitize_title( $segment );
				if ( '' !== $segment ) {
					$out[] = $segment;
				}
			}
			return implode( '/', $out );
		}

		/**
		 * Why a base may not take this translation in a language (null when it may): a
		 * language code, a WordPress word or base (Uich_L10n_Writer_Overlay::core_words()), a
		 * word no address segment may be (feeds, `page`, paging), another base of the site or
		 * its translation in that language, or the address of an existing page.
		 *
		 * @param string $key  Base key.
		 * @param string $lang Language code.
		 * @param string $slug Translation (clean()).
		 * @param array  $map  Translations of the language to compare with (key => slug); null = the stored ones.
		 * @return WP_Error|null
		 */
		public static function refusal( $key, $lang, $slug, $map = null ) {
			$objects = self::objects();
			$slug    = self::clean( $slug );
			if ( ! isset( $objects[ $key ] ) || '' === $slug ) {
				return null;
			}
			$reserved = new WP_Error( 'uich_l10n_base_reserved', __( 'This address is reserved by WordPress or by another part of the site. Choose another one.', 'uichemy' ), array( 'status' => 400 ) );
			if ( $slug === $objects[ $key ]['literal'] ) {
				return null; // The original base: nothing changes.
			}
			$path = $objects[ $key ]['front'] . $slug;
			$top  = (string) strtok( $path, '/' );
			if ( self::reserved_word( $slug, $top ) ) {
				return $reserved;
			}
			if ( self::taken( $key, $path, is_array( $map ) ? $map : self::stored( $lang ) ) ) {
				return new WP_Error( 'uich_l10n_base_taken', __( 'Another address base already uses this address. Choose another one.', 'uichemy' ), array( 'status' => 400 ) );
			}
			$holder = self::page_holds( $top, $lang );
			if ( $holder > 0 && (string) get_post_field( 'post_name', $holder ) !== (string) strtok( $objects[ $key ]['front'] . $objects[ $key ]['literal'], '/' ) ) {
				// A page may share it only when the base is that page's own path (WooCommerce's
				// `shop/%product_cat%` under the shop page): both then move together.
				return new WP_Error( 'uich_l10n_base_page', __( 'A page already uses this address. Choose another one.', 'uichemy' ), array( 'status' => 400 ) );
			}
			return null;
		}

		/**
		 * For refusal(): whether a segment of the translation is a language code or slug, or a word
		 * no address segment may be, or its first path segment is a WordPress word or base.
		 *
		 * @param string $slug Translation (clean()).
		 * @param string $top  First segment of the base's path (front . slug).
		 * @return bool
		 */
		private static function reserved_word( $slug, $top ) {
			$codes = array();
			foreach ( Uich_L10n_Languages::all( false ) as $code => $language ) {
				$codes[] = strtolower( (string) $code );
				$codes[] = isset( $language['slug'] ) ? strtolower( (string) $language['slug'] ) : '';
			}
			$words = class_exists( 'Uich_L10n_Writer_Overlay' );
			foreach ( explode( '/', $slug ) as $segment ) {
				if ( in_array( $segment, $codes, true ) || ( $words && Uich_L10n_Writer_Overlay::anywhere_word( $segment ) ) ) {
					return true;
				}
			}
			return $words && Uich_L10n_Writer_Overlay::core_word( $top );
		}

		/**
		 * For refusal(): whether another base of the site, original or translated in the language,
		 * would answer the same addresses as this path.
		 *
		 * @param string $key  Base key.
		 * @param string $path The base's path in the language (front . slug).
		 * @param array  $map  Translations of the language (key => slug).
		 * @return bool
		 */
		private static function taken( $key, $path, array $map ) {
			foreach ( self::objects() as $other => $obj ) {
				if ( $other === $key ) {
					continue;
				}
				$theirs = array( $obj['front'] . $obj['literal'] );
				if ( isset( $map[ $other ] ) && '' !== $map[ $other ] ) {
					$theirs[] = $obj['front'] . $map[ $other ];
				}
				foreach ( $theirs as $prefix ) {
					if ( self::overlaps( $path, $prefix ) ) {
						return true;
					}
				}
			}
			return false;
		}

		/**
		 * Whether two address prefixes would answer the same request (one is the other, or
		 * starts with it followed by "/").
		 *
		 * @param string $a Path prefix.
		 * @param string $b Path prefix.
		 * @return bool
		 */
		private static function overlaps( $a, $b ) {
			$a = trim( (string) $a, '/' );
			$b = trim( (string) $b, '/' );
			return '' !== $a && '' !== $b && ( $a === $b || 0 === strpos( $a, $b . '/' ) || 0 === strpos( $b, $a . '/' ) );
		}

		/**
		 * The top-level page that has this segment as its address, its own slug or its slug in
		 * the language (indexed lookups: core's `post_name` key, the slug map's `lang_slug`), 0
		 * for none. Write time only, never on a page view.
		 *
		 * @param string $segment Path segment.
		 * @param string $lang    Language code.
		 * @return int Page ID.
		 */
		private static function page_holds( $segment, $lang ) {
			global $wpdb;
			$segment = (string) $segment;
			if ( '' === $segment ) {
				return 0;
			}
			$own = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type = 'page' AND post_parent = 0 AND post_status NOT IN ('trash','auto-draft','inherit') LIMIT 1", $segment ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $own > 0 ) {
				return $own;
			}
			if ( '' === (string) $lang || Uich_L10n_Languages::is_default( $lang ) || ! class_exists( 'Uich_L10n_Slug_Map' ) || ! Uich_L10n_Slug_Map::ready() ) {
				return 0;
			}
			$map = Uich_L10n_Schema::slugs_table();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tables from $wpdb / the schema.
			$hit = (int) $wpdb->get_var( $wpdb->prepare( "SELECT p.ID FROM {$map} m INNER JOIN {$wpdb->posts} p ON ( p.ID = m.object_id ) WHERE m.lang = %s AND m.slug = %s AND m.object_type = 'post' AND p.post_type = 'page' AND p.post_parent = 0 AND p.post_status NOT IN ('trash','auto-draft','inherit') LIMIT 1", (string) $lang, Uich_L10n_Slug_Map::key( $segment ) ) );
			return $hit;
		}

		/**
		 * The used translations of one language: key => slug (from OPTION; no query).
		 *
		 * @param string $lang Language code.
		 * @return array<string,string>
		 */
		public static function stored( $lang ) {
			$data = self::data();
			return isset( $data['map'][ (string) $lang ] ) && is_array( $data['map'][ (string) $lang ] ) ? $data['map'][ (string) $lang ] : array();
		}

		/**
		 * Former translations of one language: key => slug[].
		 *
		 * @param string $lang Language code.
		 * @return array<string,string[]>
		 */
		public static function former( $lang ) {
			$data = self::data();
			return isset( $data['former'][ (string) $lang ] ) && is_array( $data['former'][ (string) $lang ] ) ? $data['former'][ (string) $lang ] : array();
		}

		/**
		 * The stored option, normalised.
		 *
		 * @return array{map:array,former:array}
		 */
		private static function data() {
			// Read from the autoloaded options only: a site that never stored a base has no row,
			// and get_option() would then ask the database on every page.
			$all  = wp_load_alloptions();
			$data = isset( $all[ self::OPTION ] ) ? maybe_unserialize( $all[ self::OPTION ] ) : null;
			if ( ! is_array( $data ) ) {
				$data = array(
					'map'    => array(),
					'former' => array(),
				);
			}
			$data['map']    = isset( $data['map'] ) && is_array( $data['map'] ) ? $data['map'] : array();
			$data['former'] = isset( $data['former'] ) && is_array( $data['former'] ) ? $data['former'] : array();
			return $data;
		}

		/**
		 * A short signature of the stored bases (memo keys of other classes), no query.
		 *
		 * @return string
		 */
		public static function signature() {
			$all = wp_load_alloptions();
			return isset( $all[ self::OPTION ] ) ? md5( (string) $all[ self::OPTION ] ) : '';
		}

		/**
		 * `uichemy/l10n/units_changed` (6): an option unit changed, so the used translations
		 * are read again (one query, write time only).
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code, '' for all.
		 * @return void
		 */
		public static function units_changed( $type, $id = 0, $lang = '' ) {
			if ( 'option' === (string) $type && 0 === (int) $id ) {
				self::rebuild();
			}
		}

		/**
		 * A permalink setting changed: the option object is extracted again (its base units),
		 * and the used translations are checked against the new bases.
		 *
		 * @return void
		 */
		public static function bases_moved() {
			self::$objects = null;
			if ( class_exists( 'Uich_L10n_Sync' ) ) {
				Uich_L10n_Sync::on_option();
			}
			self::rebuild();
		}

		/**
		 * Read every base unit, keep the usable translations of each language in OPTION,
		 * remember the ones that changed as former bases and announce each change
		 * (`uichemy/l10n/base_changed`).
		 *
		 * @return array<string,array<string,string>> lang => key => slug.
		 */
		public static function rebuild() {
			if ( ! class_exists( 'Uich_L10n_Schema' ) ) {
				return array();
			}
			$map                      = self::accepted( self::wanted() );
			$data                     = self::data();
			list( $former, $changes ) = self::changes( $data, $map );
			$next                     = array(
				'map'    => $map,
				'former' => array_filter( $former ),
			);
			if ( $next !== $data ) {
				update_option( self::OPTION, $next, true );
			}
			self::$maps = array();
			foreach ( $changes as $change ) {
				/**
				 * Fires when the address base used in a language changed (a translation stored,
				 * edited, refused or gone). The previous base answers with a 301 from then on.
				 *
				 * @param string $lang Language code.
				 * @param string $key  Base key (`f:base:pt:{type}`, `f:base:archive:{type}`, `f:base:tax:{taxonomy}`).
				 * @param string $old  Base before ('' = the original base).
				 * @param string $new  Base now ('' = the original base).
				 */
				do_action( 'uichemy/l10n/base_changed', $change[0], $change[1], $change[2], $change[3] );
			}
			return $map;
		}

		/**
		 * For rebuild(): the visible base units whose source is the base as it is now, cleaned and
		 * different from the original: lang => key => slug.
		 *
		 * @return array<string,array<string,string>>
		 */
		private static function wanted() {
			global $wpdb;
			$table   = Uich_L10n_Schema::units_table();
			$states  = implode( ',', array_fill( 0, count( Uich_L10n_Units::VISIBLE ), '%s' ) );
			$rows    = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT lang, ukey, value, source_hash FROM {$table} WHERE object_type = 'option' AND object_id = 0 AND ukey LIKE %s AND state IN ({$states}) ORDER BY lang, ukey", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					array_merge( array( $wpdb->esc_like( self::PREFIX ) . '%' ), Uich_L10n_Units::VISIBLE )
				),
				ARRAY_A
			);
			$objects = self::objects();
			$langs   = Uich_L10n_Languages::secondary( false );
			$wanted  = array();
			foreach ( (array) $rows as $row ) {
				$key  = (string) $row['ukey'];
				$lang = (string) $row['lang'];
				if ( ! isset( $objects[ $key ], $langs[ $lang ] ) || Uich_L10n_Hash::of( self::source_text( $objects[ $key ]['literal'] ) ) !== (string) $row['source_hash'] ) {
					continue; // A base no longer translated, or a translation of a base it had before.
				}
				$slug = self::clean( (string) $row['value'] );
				if ( '' !== $slug && $slug !== $objects[ $key ]['literal'] ) {
					$wanted[ $lang ][ $key ] = $slug;
				}
			}
			return $wanted;
		}

		/**
		 * For rebuild(): the wanted translations refusal() lets through, in key order: of two equal
		 * translations, the first key wins.
		 *
		 * @param array<string,array<string,string>> $wanted lang => key => slug.
		 * @return array<string,array<string,string>>
		 */
		private static function accepted( array $wanted ) {
			$map = array();
			foreach ( $wanted as $lang => $slugs ) {
				ksort( $slugs );
				foreach ( $slugs as $key => $slug ) {
					// Checked against the bases already kept.
					if ( null === self::refusal( $key, $lang, $slug, isset( $map[ $lang ] ) ? $map[ $lang ] : array() ) ) {
						$map[ $lang ][ $key ] = $slug;
					}
				}
			}
			return $map;
		}

		/**
		 * For rebuild(): the bases that moved between the stored map and the new one, and the
		 * former bases list with each moved base's previous value added (at most FORMER_MAX).
		 *
		 * @param array $data Stored { map, former }.
		 * @param array $map  New map: lang => key => slug.
		 * @return array{0:array,1:array} { former, changes: list of { lang, key, old, new } }.
		 */
		private static function changes( array $data, array $map ) {
			$before  = $data['map'];
			$former  = $data['former'];
			$changes = array();
			foreach ( array_unique( array_merge( array_keys( $before ), array_keys( $map ) ) ) as $lang ) {
				$was = isset( $before[ $lang ] ) && is_array( $before[ $lang ] ) ? $before[ $lang ] : array();
				$now = isset( $map[ $lang ] ) ? $map[ $lang ] : array();
				foreach ( array_unique( array_merge( array_keys( $was ), array_keys( $now ) ) ) as $key ) {
					$old = isset( $was[ $key ] ) ? (string) $was[ $key ] : '';
					$new = isset( $now[ $key ] ) ? (string) $now[ $key ] : '';
					if ( $old !== $new ) {
						$former    = self::remember_former( $former, $lang, $key, $old, $new );
						$changes[] = array( $lang, $key, $old, $new );
					}
				}
			}
			return array( $former, $changes );
		}

		/**
		 * For changes(): one moved base's former list: the old base added, the new one removed.
		 *
		 * @param array  $former lang => key => former slugs.
		 * @param string $lang   Language code.
		 * @param string $key    Base key.
		 * @param string $old    Base before ('' = original).
		 * @param string $new    Base now ('' = original).
		 * @return array
		 */
		private static function remember_former( array $former, $lang, $key, $old, $new ) {
			$list = isset( $former[ $lang ][ $key ] ) ? (array) $former[ $lang ][ $key ] : array();
			if ( '' !== $old ) {
				$list[] = $old;
			}
			$list = array_values( array_diff( array_unique( $list ), array( $new ) ) );
			if ( $list ) {
				$former[ $lang ][ $key ] = array_slice( $list, -self::FORMER_MAX );
			} else {
				unset( $former[ $lang ][ $key ] );
			}
			return $former;
		}

		/**
		 * `uichemy/l10n/base_changed`: every address of that language changed, and every
		 * other language's hreflang and switcher links to it: the whole language and the
		 * others (lane FE's whole-language purge, Uich_L10n_Compat_Cache::purge_language()).
		 *
		 * @param string $lang Language code.
		 * @return void
		 */
		public static function purge( $lang ) {
			if ( class_exists( 'Uich_L10n_Compat_Cache' ) ) {
				Uich_L10n_Compat_Cache::purge_language( (string) $lang );
				foreach ( array_keys( Uich_L10n_Languages::all() ) as $code ) {
					if ( (string) $code !== (string) $lang ) {
						Uich_L10n_Compat_Cache::purge_language( (string) $code );
					}
				}
			}
		}

		/**
		 * The path maps of a language: `to_source` (translated and former bases => the
		 * source base, with whether the request is moved) and `to_lang` (source base =>
		 * translated base), longest first.
		 *
		 * @param string $lang Language code.
		 * @return array{to_source:array,to_lang:array,back:array}
		 */
		private static function maps( $lang ) {
			$lang = (string) $lang;
			self::objects(); // Resets the memo when the bases moved.
			if ( isset( self::$maps[ $lang ] ) ) {
				return self::$maps[ $lang ];
			}
			$out = array(
				'to_source' => array(),
				'to_lang'   => array(),
				'back'      => array(),
			);
			if ( '' !== $lang && ! Uich_L10n_Languages::is_default( $lang ) ) {
				$objects = self::objects();
				$stored  = self::stored( $lang );
				foreach ( self::former( $lang ) as $key => $slugs ) {
					if ( isset( $objects[ $key ] ) ) {
						$source = $objects[ $key ]['front'] . $objects[ $key ]['literal'];
						foreach ( (array) $slugs as $slug ) {
							$out['to_source'][ $objects[ $key ]['front'] . $slug ] = array( $source, true );
						}
					}
				}
				foreach ( $stored as $key => $slug ) {
					if ( ! isset( $objects[ $key ] ) ) {
						continue;
					}
					$source                          = $objects[ $key ]['front'] . $objects[ $key ]['literal'];
					$translated                      = $objects[ $key ]['front'] . $slug;
					$out['to_lang'][ $source ]       = $translated;
					$out['to_source'][ $source ]     = array( $source, true ); // The source base under the prefix: moved.
					$out['to_source'][ $translated ] = array( $source, false );
				}
				$out['back'] = array_flip( $out['to_lang'] );
				uksort( $out['to_source'], array( __CLASS__, 'longest_first' ) );
				uksort( $out['to_lang'], array( __CLASS__, 'longest_first' ) );
				uksort( $out['back'], array( __CLASS__, 'longest_first' ) );
			}
			self::$maps[ $lang ] = $out;
			return $out;
		}

		/**
		 * Sort callback: longer prefixes first.
		 *
		 * @param string $a Prefix.
		 * @param string $b Prefix.
		 * @return int
		 */
		public static function longest_first( $a, $b ) {
			return strlen( (string) $b ) - strlen( (string) $a );
		}

		/**
		 * The prefix of $map that starts $rel at a segment boundary, or null.
		 *
		 * @param string $rel Path under home without slashes around ("projets/nom/feed").
		 * @param array  $map prefix => anything.
		 * @return string|null
		 */
		private static function match( $rel, array $map ) {
			$rel = (string) $rel;
			foreach ( $map as $prefix => $unused ) {
				$prefix = (string) $prefix;
				$len    = strlen( $prefix );
				if ( '' !== $prefix && 0 === strncasecmp( $rel, $prefix, $len ) && ( strlen( $rel ) === $len || '/' === $rel[ $len ] ) ) {
					return $prefix;
				}
			}
			return null;
		}

		/**
		 * A path under home in $lang's addresses, with the source bases: what WordPress
		 * matches its rewrite rules against.
		 *
		 * @param string $rel  Path under home after the language prefix (and index.php), no leading slash.
		 * @param string $lang Language code.
		 * @return array{0:string,1:bool} The path, and whether the request asked for a base that is
		 *                                not the language's current one (the source base or a former one).
		 */
		public static function to_source( $rel, $lang ) {
			$maps = self::maps( $lang );
			if ( ! $maps['to_source'] ) {
				return array( (string) $rel, false );
			}
			$rel = (string) $rel;
			$hit = self::match( $rel, $maps['to_source'] );
			if ( null === $hit ) {
				// Stored bases are sanitize_title()d: non-Latin scripts percent-encoded in lowercase.
				$rel = self::encoded( $rel );
				$hit = self::match( $rel, $maps['to_source'] );
			}
			if ( null === $hit ) {
				return array( (string) $rel, false );
			}
			list( $source, $moved ) = $maps['to_source'][ $hit ];
			return array( $source . (string) substr( $rel, strlen( $hit ) ), (bool) $moved );
		}

		/**
		 * A request path in the form stored bases have: each segment percent-encoded in
		 * lowercase as sanitize_title() writes it (a browser sends "%D9%85" or raw UTF-8).
		 *
		 * @param string $rel Path.
		 * @return string
		 */
		private static function encoded( $rel ) {
			$out = array();
			foreach ( explode( '/', (string) $rel ) as $segment ) {
				$plain = rawurldecode( $segment );
				$out[] = preg_match( '/[^\x00-\x7f]/', $plain ) ? strtolower( utf8_uri_encode( $plain ) ) : $segment;
			}
			return implode( '/', $out );
		}

		/**
		 * A path under home with the source bases, in $lang's bases (the default language
		 * keeps the source ones).
		 *
		 * @param string $rel  Path under home, no leading slash (may carry "?query" / "#hash").
		 * @param string $lang Language code.
		 * @return string
		 */
		public static function to_lang( $rel, $lang ) {
			$maps = self::maps( $lang );
			if ( ! $maps['to_lang'] ) {
				return (string) $rel;
			}
			$hit = self::match( (string) $rel, $maps['to_lang'] );
			return null === $hit ? (string) $rel : $maps['to_lang'][ $hit ] . (string) substr( (string) $rel, strlen( $hit ) );
		}

		/**
		 * A path under home written in $from's bases, back to the source bases (url_for()
		 * of a French URL for another language).
		 *
		 * @param string $rel  Path under home, no leading slash.
		 * @param string $from Language code of the path.
		 * @return string
		 */
		public static function from_lang( $rel, $from ) {
			$maps = self::maps( $from );
			if ( ! $maps['back'] ) {
				return (string) $rel;
			}
			$hit = self::match( (string) $rel, $maps['back'] );
			return null === $hit ? (string) $rel : $maps['back'][ $hit ] . (string) substr( (string) $rel, strlen( $hit ) );
		}

		/**
		 * Translated bases of every language (Uich_L10n_Writer_Overlay::reserved_top(): a
		 * page's slug may not take one): first segments.
		 *
		 * @return string[]
		 */
		public static function reserved_words() {
			$out = array();
			foreach ( self::data()['map'] as $slugs ) {
				foreach ( (array) $slugs as $slug ) {
					$out[] = (string) strtok( (string) $slug, '/' );
				}
			}
			foreach ( self::data()['former'] as $keys ) {
				foreach ( (array) $keys as $slugs ) {
					foreach ( (array) $slugs as $slug ) {
						$out[] = (string) strtok( (string) $slug, '/' );
					}
				}
			}
			return array_values( array_unique( array_filter( $out, 'strlen' ) ) );
		}

		/**
		 * A readable name for a base unit (Translations list).
		 *
		 * @param string $key Base key.
		 * @return string
		 */
		public static function label( $key ) {
			$parsed = Uich_L10n_Unit_Key::parse( (string) $key );
			if ( ! $parsed || 'base' !== $parsed['kind'] ) {
				return (string) $key;
			}
			$obj  = 'tax' === $parsed['scope'] ? get_taxonomy( $parsed['name'] ) : get_post_type_object( $parsed['name'] );
			$name = $obj && isset( $obj->labels->name ) ? (string) $obj->labels->name : (string) $parsed['name'];
			/* translators: %s: post type or taxonomy name, e.g. "Projects". */
			return 'archive' === $parsed['scope'] ? sprintf( __( 'Address of the %s archive', 'uichemy' ), $name ) : sprintf( __( 'Address base: %s', 'uichemy' ), $name );
		}

		/**
		 * Test seam: forget the request memo.
		 *
		 * @return void
		 */
		public static function reset() {
			self::$objects = null;
			self::$stamp   = '';
			self::$maps    = array();
		}
	}
}
