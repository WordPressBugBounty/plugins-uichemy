<?php
/**
 * UiChemy Multilingual: custom fields, media and labels as units.
 *
 * One resolver over the field layer (Uich_Field_Registry: UiChemy Custom
 * Fields, ACF, JetEngine), so the pipeline, the front end and the admin read
 * the same answer to "which parts of this post's custom fields are text":
 *
 *   - definitions( $post_id ): the field definitions that reach a post, per
 *     provider (normalised by the field layer, see Uich_Field_Provider);
 *   - mode( $def, $field ): text | html | link | rows | group | relation | copy,
 *     the provider's type decided by the site owner's override first;
 *   - leaves( $post_id ): every translatable value (text, html) and every
 *     post reference (relation) stored on the post, with the meta key and the
 *     path inside that meta value it lives at, and its unit key
 *     ( fld:{provider}:{name}[.{row}.{sub}...] );
 *   - meta_keys( $post_id ): the meta keys that hold field values;
 *   - overrides: "translate" / "copy" per field, option `uich_l10n_fields`;
 *   - labels(): post type and taxonomy labels of UiChemy Custom Fields
 *     definitions and choice labels (UiChemy Custom Fields, ACF), as
 *     `lbl:` unit sources (object type option, ID 0).
 *
 * Storage, verified in the field layer on 2026-10-25:
 *   - uichemy: one meta row per field, key uich_build_meta_key( 'post', group_key, name )
 *     (`_uichemy_gf_{group}__{name}`); a repeater is one row holding a list of
 *     rows (sub-field name => value); link = { url, title, target };
 *     relationship = int[]; post_object = int or int[] (multiple); page_link = URL(s).
 *   - acf: meta row `name` (+ reference row `_name`); group sub-field `name_sub`;
 *     repeater (Pro) `name` = row count, rows `name_{i}_{sub}`; link = array
 *     { title, url, target }; relationship / post_object / page_link = post ID(s).
 *   - jet: meta row `name`; repeater = array `item-N` => { sub => value };
 *     `posts` = post ID(s).
 * Plain registered meta (provider `meta`) is never translated (internal keys).
 *
 * Read only, no capability check (callers check the object's own capability);
 * works as user 0 (background jobs). Every value read is data.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Fields' ) ) {

	/**
	 * Custom-field resolver.
	 */
	class Uich_L10n_Fields {

		/**
		 * Option holding the per-field overrides (autoloaded: small, read on every translated page).
		 */
		const OPTION = 'uich_l10n_fields';

		/**
		 * Providers whose values are translated, in field-layer order.
		 */
		const PROVIDERS = array( 'uichemy', 'acf', 'jet' );

		/**
		 * Field-layer slug => key slug (the key grammar allows [a-z]{2,12}).
		 */
		const SLUGS = array(
			'uichemy'   => 'uichemy',
			'acf'       => 'acf',
			'jetengine' => 'jet',
		);

		/**
		 * At most this many overrides.
		 */
		const MAX_OVERRIDES = 500;

		/**
		 * At most this many leaves per post (text and relations together).
		 */
		const MAX_LEAVES = 500;

		/**
		 * At most this many rows read per repeater.
		 */
		const MAX_ROWS = 200;

		/**
		 * Nesting depth (repeater in a repeater in a group).
		 */
		const MAX_DEPTH = 3;

		/**
		 * Types whose value is text (translated).
		 */
		const TEXT_TYPES = array( 'text', 'textarea' );

		/**
		 * Types whose value is rich text (translated, one unit per element).
		 */
		const HTML_TYPES = array( 'wysiwyg', 'wysiwyg_editor' );

		/**
		 * Types that hold post IDs (kept as stored: one page for every language).
		 */
		const RELATION_TYPES = array( 'post_object', 'relationship', 'page_link', 'posts' );

		/**
		 * Types never translated, whatever an override says (values that are
		 * keys, numbers, addresses, dates, media, booleans or secrets).
		 */
		const NEVER_TYPES = array( 'number', 'range', 'email', 'url', 'oembed', 'true_false', 'switcher', 'checkbox', 'select', 'radio', 'button_group', 'image', 'media', 'gallery', 'file', 'date', 'date_picker', 'datetime', 'date_time_picker', 'datetime-local', 'time', 'time_picker', 'color', 'colorpicker', 'color_picker', 'colour_picker', 'iconpicker', 'password', 'user', 'taxonomy', 'google_map', 'flexible_content', 'clone', 'message', 'tab', 'accordion', 'html', 'heading' );

		/**
		 * Types whose choices have labels (choice-label units).
		 */
		const CHOICE_TYPES = array( 'select', 'radio', 'checkbox', 'button_group' );

		/**
		 * Post type / taxonomy labels read from a definition: definition key => label name.
		 */
		const LABEL_FIELDS = array(
			'label'          => 'name',
			'singular_label' => 'singular_name',
			'description'    => 'description',
		);

		/**
		 * Per-request memo of the overrides.
		 *
		 * @var array|null
		 */
		private static $overrides = null;

		/**
		 * Whether the field layer is loaded.
		 *
		 * @return bool
		 */
		public static function available() {
			return class_exists( 'Uich_Field_Registry' ) && class_exists( 'Uich_Field_Guard' );
		}

		/**
		 * Key slugs of the providers whose plugin is active.
		 *
		 * @return string[]
		 */
		public static function active_providers() {
			$out = array();
			if ( ! self::available() ) {
				return $out;
			}
			foreach ( Uich_Field_Registry::active() as $slug => $provider ) {
				if ( isset( self::SLUGS[ $slug ] ) ) {
					$out[] = self::SLUGS[ $slug ];
				}
			}
			return $out;
		}

		/**
		 * Key slugs of translated providers that are NOT active now. Units of
		 * these providers must not be pruned (their plugin may come back).
		 *
		 * @return string[]
		 */
		public static function inactive_providers() {
			return array_values( array_diff( self::PROVIDERS, self::active_providers() ) );
		}

		/**
		 * Field definitions that reach one post, per key slug.
		 *
		 * @param int $post_id Post ID.
		 * @return array<string,array<string,array>> slug => field name => normalised definition.
		 */
		public static function definitions( $post_id ) {
			$out = array();
			if ( ! self::available() ) {
				return $out;
			}
			$target = Uich_Field_Guard::resolve_target(
				array(
					'object_type' => 'post',
					'object_id'   => (int) $post_id,
				)
			);
			if ( is_wp_error( $target ) ) {
				return $out;
			}
			$key   = ( isset( $target['object_type'] ) ? (string) $target['object_type'] : '' ) . '|' . ( isset( $target['object_subtype'] ) ? (string) $target['object_subtype'] : '' ) . '|' . ( isset( $target['object_id'] ) ? (int) $target['object_id'] : 0 );
			$write = self::may_write();
			$front = ! $write && self::front_view();
			if ( $front ) {
				$hit = self::cached( $key );
				if ( null !== $hit ) {
					return $hit; // No field-layer read (3-5 queries) on a translated page.
				}
			}
			foreach ( Uich_Field_Registry::definitions( $target ) as $slug => $defs ) {
				if ( isset( self::SLUGS[ $slug ] ) && is_array( $defs ) ) {
					$out[ self::SLUGS[ $slug ] ] = $defs;
				}
			}
			if ( $write ) {
				self::remember( $key, $out );
			}
			return $out;
		}

		/**
		 * Option caching the field definitions that reach each post:
		 * { sig, map: target key => hash, defs: hash => definitions }. Written by
		 * back-end requests (the pipeline reads a post's fields on every sync),
		 * read once by a translated page, never written by a page view. Dropped
		 * when field groups, plugins or the theme change.
		 */
		const DEFS_OPTION = 'uich_l10n_field_defs';

		/**
		 * Most posts the definitions cache holds.
		 */
		const DEFS_MAX = 5000;

		/**
		 * The cache option as read this request (null: not read yet).
		 *
		 * @var array|null
		 */
		private static $defs_cache = null;

		/**
		 * Entries computed this request, written once at shutdown: key => definitions.
		 *
		 * @var array<string,array>
		 */
		private static $defs_new = array();

		/**
		 * Hook in (every request: back-end changes drop the cache).
		 *
		 * @return void
		 */
		public static function hooks() {
			foreach ( array( 'uich/definition_saved', 'uich/definition_deleted', 'uich/definition_changed', 'acf/update_field_group', 'acf/trash_field_group', 'acf/untrash_field_group', 'acf/delete_field_group', 'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete', 'switch_theme', 'uichemy/l10n/fields_changed' ) as $hook ) {
				add_action( $hook, array( __CLASS__, 'forget_definitions' ), 10, 0 );
			}
			add_action( 'save_post', array( __CLASS__, 'on_save_post' ), 10, 2 );
			add_action( 'shutdown', array( __CLASS__, 'write_definitions' ), 20, 0 );
		}

		/**
		 * `save_post`: an ACF field group or field changed.
		 *
		 * @param int     $post_id Post ID.
		 * @param WP_Post $post    Post.
		 * @return void
		 */
		public static function on_save_post( $post_id, $post = null ) {
			if ( $post instanceof WP_Post && in_array( $post->post_type, array( 'acf-field-group', 'acf-field' ), true ) ) {
				self::forget_definitions();
			}
		}

		/**
		 * Drop the definitions cache.
		 *
		 * @return void
		 */
		public static function forget_definitions() {
			self::$defs_cache = null;
			self::$defs_new   = array();
			delete_option( self::DEFS_OPTION );
		}

		/**
		 * Whether this request reads the cache: one in a secondary language that may not
		 * write it (a page view, an anonymous REST, Store API or wc-ajax request).
		 *
		 * @return bool
		 */
		private static function front_view() {
			return class_exists( 'Uich_L10n_Overlays' ) && '' !== Uich_L10n_Overlays::lang();
		}

		/**
		 * Whether this request may write the cache: WP-CLI, WP-Cron, the module's signed
		 * discovery loopback, or a user who can edit posts. Never a visitor's request, REST
		 * included (an anonymous /fr/wp-json/ collection wrote it).
		 *
		 * @return bool
		 */
		private static function may_write() {
			if ( ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() ) {
				return true;
			}
			if ( class_exists( 'Uich_L10n_Safety_Net' ) && Uich_L10n_Safety_Net::is_discovery() ) {
				return true;
			}
			return function_exists( 'is_user_logged_in' ) && is_user_logged_in() && current_user_can( 'edit_posts' );
		}

		/**
		 * The signature the cache was built under: the active field providers.
		 *
		 * @return string
		 */
		private static function defs_sig() {
			return implode( ',', self::active_providers() ) . '|1';
		}

		/**
		 * Cached definitions of a target, null when not cached.
		 *
		 * @param string $key Target key.
		 * @return array|null
		 */
		private static function cached( $key ) {
			if ( null === self::$defs_cache ) {
				$raw              = get_option( self::DEFS_OPTION, array() );
				self::$defs_cache = is_array( $raw ) && isset( $raw['sig'], $raw['map'], $raw['defs'] ) && self::defs_sig() === $raw['sig'] ? $raw : array();
			}
			if ( ! isset( self::$defs_cache['map'][ $key ] ) ) {
				return null;
			}
			$hash = (string) self::$defs_cache['map'][ $key ];
			return isset( self::$defs_cache['defs'][ $hash ] ) && is_array( self::$defs_cache['defs'][ $hash ] ) ? self::$defs_cache['defs'][ $hash ] : null;
		}

		/**
		 * Note definitions computed by a back-end request (written at shutdown).
		 *
		 * @param string $key  Target key.
		 * @param array  $defs Definitions.
		 * @return void
		 */
		private static function remember( $key, array $defs ) {
			self::$defs_new[ $key ] = $defs;
		}

		/**
		 * `shutdown`: store what this request computed (one option write).
		 *
		 * @return void
		 */
		public static function write_definitions() {
			if ( ! self::$defs_new ) {
				return;
			}
			$raw     = get_option( self::DEFS_OPTION, array() );
			$raw     = is_array( $raw ) && isset( $raw['sig'], $raw['map'], $raw['defs'] ) && self::defs_sig() === $raw['sig'] ? $raw : array(
				'sig'  => self::defs_sig(),
				'map'  => array(),
				'defs' => array(),
			);
			$changed = false;
			foreach ( self::$defs_new as $key => $defs ) {
				$hash = md5( (string) wp_json_encode( $defs ) );
				if ( isset( $raw['map'][ $key ] ) && $raw['map'][ $key ] === $hash ) {
					continue;
				}
				if ( ! isset( $raw['map'][ $key ] ) && count( $raw['map'] ) >= self::DEFS_MAX ) {
					continue;
				}
				$raw['map'][ $key ]   = $hash;
				$raw['defs'][ $hash ] = $defs;
				$changed              = true;
			}
			self::$defs_new = array();
			if ( $changed ) {
				$used        = array_flip( array_values( $raw['map'] ) );
				$raw['defs'] = array_intersect_key( $raw['defs'], $used );
				update_option( self::DEFS_OPTION, $raw, false );
				self::$defs_cache = null;
			}
		}

		/**
		 * How a field is handled, before any override.
		 *
		 * @param array  $def      Normalised definition.
		 * @param string $provider Key slug.
		 * @return string text | html | link | rows | group | relation | copy
		 */
		public static function default_mode( array $def, $provider = '' ) {
			$type = isset( $def['type'] ) ? (string) $def['type'] : '';
			if ( isset( $def['writable'] ) && false === $def['writable'] && 'password' !== $type ) {
				// A type the provider cannot write (ACF Pro type on ACF free, flexible content).
				return 'copy';
			}
			if ( in_array( $type, self::TEXT_TYPES, true ) ) {
				return 'text';
			}
			if ( in_array( $type, self::HTML_TYPES, true ) ) {
				return 'html';
			}
			if ( 'link' === $type ) {
				return 'link';
			}
			if ( 'repeater' === $type ) {
				return ! empty( $def['sub_fields'] ) ? 'rows' : 'copy';
			}
			if ( 'group' === $type ) {
				return ! empty( $def['sub_fields'] ) ? 'group' : 'copy';
			}
			if ( in_array( $type, self::RELATION_TYPES, true ) ) {
				// UiChemy's page_link stores addresses, not IDs: links in content are
				// given the language prefix at render instead.
				return 'uichemy' === $provider && 'page_link' === $type ? 'copy' : 'relation';
			}
			return 'copy';
		}

		/**
		 * Whether a site owner may turn translation ON for a field: a text-like
		 * type, or a type the field layer does not know (a third-party field
		 * type that stores text). Containers and relations are not overridable
		 * to "translate" (they are walked, not translated).
		 *
		 * @param array  $def      Normalised definition.
		 * @param string $provider Key slug.
		 * @return bool
		 */
		public static function can_translate( array $def, $provider = '' ) {
			$type = isset( $def['type'] ) ? (string) $def['type'] : '';
			$mode = self::default_mode( $def, $provider );
			if ( in_array( $mode, array( 'text', 'html', 'link' ), true ) ) {
				return true;
			}
			if ( 'copy' !== $mode || in_array( $type, self::NEVER_TYPES, true ) || ( isset( $def['writable'] ) && false === $def['writable'] ) ) {
				return false;
			}
			return 'unknown' === ( isset( $def['value_shape'] ) ? (string) $def['value_shape'] : 'unknown' );
		}

		/**
		 * How a field is handled, overrides applied.
		 *
		 * @param array  $def      Normalised definition.
		 * @param string $provider Key slug.
		 * @param string $field    Field path without row keys (name, or name.sub).
		 * @return string text | html | link | rows | group | relation | copy
		 */
		public static function mode( array $def, $provider, $field ) {
			$mode     = self::default_mode( $def, $provider );
			$override = self::override( $provider, $field );
			if ( 'copy' === $override && in_array( $mode, array( 'text', 'html', 'link', 'rows', 'group' ), true ) ) {
				return 'copy';
			}
			if ( 'translate' === $override && 'copy' === $mode && self::can_translate( $def, $provider ) ) {
				return 'text';
			}
			return $mode;
		}

		/**
		 * Every translatable value and every post reference stored on a post.
		 *
		 * @param int $post_id Post ID.
		 * @return array[] Leaves in definition order: {
		 *     key:      string unit key (fld:…, without #n),
		 *     provider: string key slug,
		 *     field:    string field path without row keys (override address),
		 *     label:    string field label (prompt context, admin),
		 *     type:     string provider type,
		 *     meta_key: string meta row holding the value,
		 *     at:       string[] path inside that row's (unserialised) value, [] for the whole value,
		 *     kind:     'text' | 'html' | 'relation',
		 *     value:    string (text, html) | int[] (relation),
		 *     multiple: bool (relation: the stored value is a list),
		 *     raw:      mixed (relation: the stored value as read, item types kept),
		 * }
		 */
		public static function leaves( $post_id ) {
			$post_id = (int) $post_id;
			$out     = array();
			foreach ( self::definitions( $post_id ) as $provider => $defs ) {
				foreach ( $defs as $name => $def ) {
					if ( ! is_array( $def ) || ! self::segment_ok( (string) $name ) ) {
						continue;
					}
					$meta_key = self::meta_key( $provider, $def );
					if ( '' === $meta_key ) {
						continue;
					}
					self::walk( $post_id, $provider, $def, (string) $name, array( (string) $name ), $meta_key, array(), self::read( $post_id, $meta_key ), 0, $out );
					if ( count( $out ) >= self::MAX_LEAVES ) {
						break 2;
					}
				}
			}
			return $out;
		}

		/**
		 * The meta keys of a post that hold values of known field definitions
		 * (translated or not): top-level rows plus, for ACF, the row-prefixed
		 * keys of groups and repeaters (`name_` prefix) and reference rows.
		 *
		 * @param int $post_id Post ID.
		 * @return array{keys: array<string,true>, prefixes: string[]}
		 */
		public static function meta_keys( $post_id ) {
			$keys     = array();
			$prefixes = array();
			foreach ( self::definitions( (int) $post_id ) as $provider => $defs ) {
				foreach ( $defs as $def ) {
					if ( ! is_array( $def ) ) {
						continue;
					}
					$key = self::meta_key( $provider, $def );
					if ( '' === $key ) {
						continue;
					}
					$keys[ $key ] = true;
					if ( 'acf' === $provider ) {
						$keys[ '_' . $key ] = true;
						if ( ! empty( $def['sub_fields'] ) ) {
							$prefixes[] = $key . '_';
							$prefixes[] = '_' . $key . '_';
						}
					}
				}
			}
			return array(
				'keys'     => $keys,
				'prefixes' => array_values( array_unique( $prefixes ) ),
			);
		}

		/**
		 * Whether a meta key of a post holds a field value.
		 *
		 * @param int    $post_id  Post ID.
		 * @param string $meta_key Meta key.
		 * @return bool
		 */
		public static function is_field_meta( $post_id, $meta_key ) {
			$meta_key = (string) $meta_key;
			$map      = self::meta_keys( (int) $post_id );
			if ( isset( $map['keys'][ $meta_key ] ) ) {
				return true;
			}
			foreach ( $map['prefixes'] as $prefix ) {
				if ( 0 === strpos( $meta_key, $prefix ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Get a value at a path inside an unserialised meta value.
		 *
		 * @param mixed    $value Value.
		 * @param string[] $at    Path.
		 * @return mixed|null Null when the path does not exist.
		 */
		public static function get_at( $value, array $at ) {
			foreach ( $at as $segment ) {
				if ( is_array( $value ) && array_key_exists( $segment, $value ) ) {
					$value = $value[ $segment ];
				} elseif ( is_array( $value ) && is_numeric( $segment ) && array_key_exists( (int) $segment, $value ) ) {
					$value = $value[ (int) $segment ];
				} else {
					return null;
				}
			}
			return $value;
		}

		/**
		 * Set a value at a path inside an unserialised meta value (only an
		 * existing path: the structure is never extended).
		 *
		 * @param mixed    $value Value.
		 * @param string[] $at    Path ([] replaces the whole value).
		 * @param mixed    $new   New leaf value.
		 * @return mixed The value with that leaf replaced (unchanged when the path is missing).
		 */
		public static function set_at( $value, array $at, $new ) {
			if ( ! $at ) {
				return $new;
			}
			$segment = array_shift( $at );
			if ( ! is_array( $value ) ) {
				return $value;
			}
			$index = array_key_exists( $segment, $value ) ? $segment : ( is_numeric( $segment ) && array_key_exists( (int) $segment, $value ) ? (int) $segment : null );
			if ( null === $index ) {
				return $value;
			}
			$value[ $index ] = self::set_at( $value[ $index ], $at, $new );
			return $value;
		}

		// ------------------------------------------------------------------
		// Overrides (site owner: "translate" / "copy" per field).
		// ------------------------------------------------------------------

		/**
		 * Every override: "{provider}:{field}" => 'translate' | 'copy'.
		 *
		 * @return array<string,string>
		 */
		public static function overrides() {
			if ( null !== self::$overrides ) {
				return self::$overrides;
			}
			$raw = get_option( self::OPTION, array() );
			$out = array();
			if ( is_array( $raw ) && isset( $raw['overrides'] ) && is_array( $raw['overrides'] ) ) {
				foreach ( $raw['overrides'] as $address => $mode ) {
					if ( self::address_ok( (string) $address ) && in_array( $mode, array( 'translate', 'copy' ), true ) ) {
						$out[ (string) $address ] = (string) $mode;
					}
				}
			}
			self::$overrides = $out;
			return $out;
		}

		/**
		 * One field's override.
		 *
		 * @param string $provider Key slug.
		 * @param string $field    Field path without row keys.
		 * @return string 'translate' | 'copy' | ''
		 */
		public static function override( $provider, $field ) {
			$all = self::overrides();
			$key = $provider . ':' . $field;
			return isset( $all[ $key ] ) ? $all[ $key ] : '';
		}

		/**
		 * Replace the overrides. Unknown addresses are kept (a field of a plugin
		 * switched off keeps its choice); bad ones are refused.
		 *
		 * @param array<string,string|null> $input "{provider}:{field}" => 'translate' | 'copy' | null (remove).
		 * @param bool                      $merge Merge into the stored list (true) or replace it.
		 * @return array|WP_Error The stored overrides.
		 */
		public static function save_overrides( array $input, $merge = true ) {
			$next = $merge ? self::overrides() : array();
			foreach ( $input as $address => $mode ) {
				$address = (string) $address;
				if ( ! self::address_ok( $address ) ) {
					return new WP_Error( 'uich_l10n_field_address', __( 'Unknown field.', 'uichemy' ), array( 'status' => 400 ) );
				}
				if ( null === $mode || '' === $mode ) {
					unset( $next[ $address ] );
					continue;
				}
				if ( ! in_array( $mode, array( 'translate', 'copy' ), true ) ) {
					return new WP_Error( 'uich_l10n_field_mode', __( 'A field is either translated or copied.', 'uichemy' ), array( 'status' => 400 ) );
				}
				$next[ $address ] = (string) $mode;
			}
			if ( count( $next ) > self::MAX_OVERRIDES ) {
				return new WP_Error( 'uich_l10n_field_limit', __( 'Too many field settings.', 'uichemy' ), array( 'status' => 400 ) );
			}
			ksort( $next );
			update_option(
				self::OPTION,
				array(
					'v'         => 1,
					'overrides' => $next,
				),
				true // Autoloaded: every translated page reads it (no query per page).
			);
			self::reset();
			/**
			 * Fires after the per-field translate / copy settings changed.
			 * The pipeline re-reads the affected sources.
			 *
			 * @param array<string,string> $next The stored overrides.
			 */
			do_action( 'uichemy/l10n/fields_changed', $next );
			return $next;
		}

		/**
		 * Every field a post type's posts can have, for the admin's field list:
		 * one row per field and sub-field, with its default and current mode.
		 * Read from one post of that type (fields reach posts through location
		 * rules); a type without posts reports what its type-level groups give.
		 *
		 * @param string $post_type Post type.
		 * @param int    $post_id   A post of that type (0: the newest one).
		 * @return array[] { address, provider, field, label, type, default, mode, can_translate }
		 */
		public static function catalog( $post_type, $post_id = 0 ) {
			$post_id = (int) $post_id;
			if ( $post_id <= 0 ) {
				$ids     = get_posts(
					array(
						'post_type'        => (string) $post_type,
						'post_status'      => 'any',
						'numberposts'      => 1,
						'fields'           => 'ids',
						'orderby'          => 'ID',
						'order'            => 'DESC',
						'no_found_rows'    => true,
						'suppress_filters' => true,
					)
				);
				$post_id = $ids ? (int) $ids[0] : 0;
			}
			$out = array();
			if ( $post_id <= 0 ) {
				return $out;
			}
			$add = function ( $provider, array $def, $field, $depth ) use ( &$add, &$out ) {
				$out[] = array(
					'address'       => $provider . ':' . $field,
					'provider'      => $provider,
					'field'         => $field,
					'label'         => isset( $def['label'] ) ? (string) $def['label'] : $field,
					'type'          => isset( $def['type'] ) ? (string) $def['type'] : '',
					'default'       => self::default_mode( $def, $provider ),
					'mode'          => self::mode( $def, $provider, $field ),
					'can_translate' => self::can_translate( $def, $provider ),
				);
				if ( $depth < self::MAX_DEPTH && ! empty( $def['sub_fields'] ) && is_array( $def['sub_fields'] ) ) {
					foreach ( $def['sub_fields'] as $sub ) {
						if ( is_array( $sub ) && isset( $sub['name'] ) && self::segment_ok( (string) $sub['name'] ) ) {
							$add( $provider, $sub, $field . '.' . $sub['name'], $depth + 1 );
						}
					}
				}
			};
			foreach ( self::definitions( $post_id ) as $provider => $defs ) {
				foreach ( $defs as $name => $def ) {
					if ( is_array( $def ) && self::segment_ok( (string) $name ) ) {
						$add( $provider, $def, (string) $name, 0 );
					}
				}
			}
			return $out;
		}

		// ------------------------------------------------------------------
		// Labels: object type option, ID 0, keys lbl:*.
		// ------------------------------------------------------------------

		/**
		 * Label sources: post type and taxonomy labels of UiChemy Custom Fields
		 * definitions, and choice labels of UiChemy Custom Fields and ACF fields
		 * (labels that differ from their value only: a choice shown as its
		 * own value has nothing to translate).
		 *
		 * @return array<string,string> key => source text.
		 */
		public static function labels() {
			$out = array();
			if ( class_exists( 'Uich_Fields_Definitions_Repository' ) ) {
				$rows = Uich_Fields_Definitions_Repository::get_instance()->by_kind();
				foreach ( array(
					'cpt' => array( 'pt', 'post_type_key' ),
					'tax' => array( 'tax', 'taxonomy_key' ),
				) as $kind => $spec ) {
					foreach ( isset( $rows[ $kind ] ) ? (array) $rows[ $kind ] : array() as $row ) {
						$meta = isset( $row['meta'] ) && is_array( $row['meta'] ) ? $row['meta'] : array();
						if ( ( isset( $row['status'] ) && 'publish' !== $row['status'] ) || ( isset( $meta['active'] ) && ! $meta['active'] ) ) {
							continue;
						}
						$object = isset( $meta[ $spec[1] ] ) ? sanitize_key( (string) $meta[ $spec[1] ] ) : '';
						if ( '' === $object ) {
							continue;
						}
						foreach ( self::LABEL_FIELDS as $from => $label ) {
							self::add_label( $out, Uich_L10n_Unit_Key::label( $spec[0], $object, $label ), isset( $meta[ $from ] ) ? $meta[ $from ] : null );
						}
						foreach ( isset( $meta['labels'] ) && is_array( $meta['labels'] ) ? $meta['labels'] : array() as $label => $text ) {
							self::add_label( $out, Uich_L10n_Unit_Key::label( $spec[0], $object, sanitize_key( (string) $label ) ), $text );
						}
					}
				}
				foreach ( isset( $rows['group_fields'] ) ? (array) $rows['group_fields'] : array() as $row ) {
					$meta = isset( $row['meta'] ) && is_array( $row['meta'] ) ? $row['meta'] : array();
					if ( ( isset( $row['status'] ) && 'publish' !== $row['status'] ) || ( isset( $meta['active'] ) && ! $meta['active'] ) ) {
						continue;
					}
					self::choice_labels( $out, 'uichemy', isset( $meta['fields'] ) ? (array) $meta['fields'] : array(), '', 0, 'fields' );
				}
			}
			if ( function_exists( 'acf_get_field_groups' ) && function_exists( 'acf_get_fields' ) ) {
				foreach ( (array) acf_get_field_groups() as $group ) {
					if ( is_array( $group ) && ! empty( $group['key'] ) ) {
						self::choice_labels( $out, 'acf', (array) acf_get_fields( $group['key'] ), '', 0, 'sub_fields' );
					}
				}
			}
			return $out;
		}

		/**
		 * Drop the per-request memos (after a field or override change; tests).
		 *
		 * @return void
		 */
		public static function reset() {
			self::$overrides  = null;
			self::$defs_cache = null;
			if ( class_exists( 'Uich_Field_Registry' ) ) {
				Uich_Field_Registry::flush();
			}
		}

		// ------------------------------------------------------------------
		// Internals.
		// ------------------------------------------------------------------

		/**
		 * Walk one field's stored value into leaves.
		 *
		 * @param int      $post_id  Post ID.
		 * @param string   $provider Key slug.
		 * @param array    $def      Definition.
		 * @param string   $field    Field path without row keys.
		 * @param string[] $path     Key path (name, row keys, sub-field names).
		 * @param string   $meta_key Meta row.
		 * @param string[] $at       Path inside the meta row's value.
		 * @param mixed    $value    Stored value at that place.
		 * @param int      $depth    Depth.
		 * @param array    $out      Leaves (by reference).
		 * @return void
		 */
		private static function walk( $post_id, $provider, array $def, $field, array $path, $meta_key, array $at, $value, $depth, array &$out ) {
			if ( count( $out ) >= self::MAX_LEAVES || $depth > self::MAX_DEPTH ) {
				return;
			}
			$mode = self::mode( $def, $provider, $field );
			$base = array(
				'provider' => $provider,
				'field'    => $field,
				'label'    => isset( $def['label'] ) ? (string) $def['label'] : $field,
				'type'     => isset( $def['type'] ) ? (string) $def['type'] : '',
				'meta_key' => $meta_key,
			);
			switch ( $mode ) {
				case 'text':
				case 'html':
					if ( is_string( $value ) && '' !== trim( $value ) ) {
						self::leaf( $out, $base, $path, $at, self::has_tags( $value ) ? 'html' : 'text', $value );
					}
					return;
				case 'link':
					$title = is_array( $value ) && isset( $value['title'] ) ? $value['title'] : null;
					if ( is_string( $title ) && '' !== trim( $title ) ) {
						self::leaf( $out, $base, array_merge( $path, array( 'title' ) ), array_merge( $at, array( 'title' ) ), 'text', $title );
					}
					return;
				case 'relation':
					$ids = self::ids( $value );
					if ( $ids ) {
						$leaf             = $base;
						$leaf['multiple'] = is_array( $value );
						$leaf['raw']      = $value;
						self::leaf( $out, $leaf, $path, $at, 'relation', $ids );
					}
					return;
				case 'rows':
					$subs = self::subs( $def );
					if ( 'acf' === $provider ) {
						$count = is_numeric( $value ) ? min( (int) $value, self::MAX_ROWS ) : 0;
						for ( $i = 0; $i < $count; $i++ ) {
							foreach ( $subs as $sub_name => $sub ) {
								$key = $meta_key . '_' . $i . '_' . $sub_name;
								self::walk( $post_id, $provider, $sub, $field . '.' . $sub_name, array_merge( $path, array( (string) $i, $sub_name ) ), $key, array(), self::read( $post_id, $key ), $depth + 1, $out );
							}
						}
						return;
					}
					if ( ! is_array( $value ) ) {
						return;
					}
					$n = 0;
					foreach ( $value as $row_key => $row ) {
						if ( ++$n > self::MAX_ROWS ) {
							break;
						}
						if ( ! is_array( $row ) || ! self::segment_ok( (string) $row_key ) ) {
							continue;
						}
						foreach ( $subs as $sub_name => $sub ) {
							self::walk( $post_id, $provider, $sub, $field . '.' . $sub_name, array_merge( $path, array( (string) $row_key, $sub_name ) ), $meta_key, array_merge( $at, array( (string) $row_key, $sub_name ) ), isset( $row[ $sub_name ] ) ? $row[ $sub_name ] : null, $depth + 1, $out );
						}
					}
					return;
				case 'group':
					foreach ( self::subs( $def ) as $sub_name => $sub ) {
						if ( 'acf' === $provider ) {
							$key = $meta_key . '_' . $sub_name;
							self::walk( $post_id, $provider, $sub, $field . '.' . $sub_name, array_merge( $path, array( $sub_name ) ), $key, array(), self::read( $post_id, $key ), $depth + 1, $out );
						} elseif ( is_array( $value ) ) {
							self::walk( $post_id, $provider, $sub, $field . '.' . $sub_name, array_merge( $path, array( $sub_name ) ), $meta_key, array_merge( $at, array( $sub_name ) ), isset( $value[ $sub_name ] ) ? $value[ $sub_name ] : null, $depth + 1, $out );
						}
					}
					return;
			}
		}

		/**
		 * Add a leaf when its key is valid.
		 *
		 * @param array    $out   Leaves (by reference).
		 * @param array    $base  Common fields.
		 * @param string[] $path  Key path.
		 * @param string[] $at    Path inside the meta value.
		 * @param string   $kind  text | html | relation.
		 * @param mixed    $value Value.
		 * @return void
		 */
		private static function leaf( array &$out, array $base, array $path, array $at, $kind, $value ) {
			$name = array_shift( $path );
			$key  = Uich_L10n_Unit_Key::custom_field( $base['provider'], (string) $name, $path );
			if ( '' === $key ) {
				return;
			}
			$out[] = array_merge(
				array( 'multiple' => false ),
				$base,
				array(
					'key'   => $key,
					'at'    => array_values( array_map( 'strval', $at ) ),
					'kind'  => $kind,
					'value' => $value,
				)
			);
		}

		/**
		 * The meta row of a top-level field.
		 *
		 * @param string $provider Key slug.
		 * @param array  $def      Definition.
		 * @return string '' when unknown.
		 */
		private static function meta_key( $provider, array $def ) {
			$name = isset( $def['name'] ) ? (string) $def['name'] : '';
			if ( '' === $name ) {
				return '';
			}
			if ( 'uichemy' === $provider ) {
				$group = isset( $def['group_key'] ) ? (string) $def['group_key'] : '';
				return '' !== $group && function_exists( 'uich_build_meta_key' ) ? (string) uich_build_meta_key( 'post', $group, $name ) : '';
			}
			return $name;
		}

		/**
		 * One stored meta value (unserialised; '' when missing).
		 *
		 * @param int    $post_id  Post ID.
		 * @param string $meta_key Meta key.
		 * @return mixed
		 */
		private static function read( $post_id, $meta_key ) {
			return get_post_meta( (int) $post_id, (string) $meta_key, true );
		}

		/**
		 * Sub-field definitions by name.
		 *
		 * @param array $def Definition.
		 * @return array<string,array>
		 */
		private static function subs( array $def ) {
			$out = array();
			foreach ( isset( $def['sub_fields'] ) && is_array( $def['sub_fields'] ) ? $def['sub_fields'] : array() as $sub ) {
				if ( is_array( $sub ) && isset( $sub['name'] ) && self::segment_ok( (string) $sub['name'] ) ) {
					$out[ (string) $sub['name'] ] = $sub;
				}
			}
			return $out;
		}

		/**
		 * Positive post IDs in a stored relation value (int, numeric string, list).
		 *
		 * @param mixed $value Value.
		 * @return int[]
		 */
		private static function ids( $value ) {
			$out = array();
			foreach ( is_array( $value ) ? $value : array( $value ) as $item ) {
				if ( is_int( $item ) || ( is_string( $item ) && ctype_digit( $item ) ) ) {
					if ( (int) $item > 0 ) {
						$out[] = (int) $item;
					}
				}
			}
			return $out;
		}

		/**
		 * Whether a value holds an HTML tag.
		 *
		 * @param string $value Value.
		 * @return bool
		 */
		private static function has_tags( $value ) {
			return false !== strpos( $value, '<' ) && (bool) preg_match( '/<\/?[A-Za-z][A-Za-z0-9-]*\b[^<>]*>/', $value );
		}

		/**
		 * A key segment ([A-Za-z0-9_-]{1,64}).
		 *
		 * @param string $segment Segment.
		 * @return bool
		 */
		private static function segment_ok( $segment ) {
			return (bool) preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $segment );
		}

		/**
		 * An override address: "{provider}:{name}[.{sub}...]".
		 *
		 * @param string $address Address.
		 * @return bool
		 */
		private static function address_ok( $address ) {
			return strlen( $address ) <= 160 && (bool) preg_match( '/^[a-z]{2,12}:[A-Za-z0-9_-]{1,64}(?:\.[A-Za-z0-9_-]{1,64}){0,4}$/D', $address );
		}

		/**
		 * Add one label source.
		 *
		 * @param array  $out  Labels (by reference).
		 * @param string $key  Unit key ('' = invalid).
		 * @param mixed  $text Source text.
		 * @return void
		 */
		private static function add_label( array &$out, $key, $text ) {
			if ( '' !== $key && is_string( $text ) && '' !== trim( $text ) ) {
				$out[ $key ] = $text;
			}
		}

		/**
		 * Choice labels of a field list (recursing into sub-fields).
		 *
		 * @param array  $out      Labels (by reference).
		 * @param string $provider Key slug.
		 * @param array  $fields   Raw field configs.
		 * @param string $prefix   Field path prefix.
		 * @param int    $depth    Depth.
		 * @param string $children Key of the sub-field list ('fields' for UiChemy, 'sub_fields' for ACF).
		 * @return void
		 */
		private static function choice_labels( array &$out, $provider, array $fields, $prefix, $depth, $children ) {
			foreach ( $fields as $field ) {
				if ( ! is_array( $field ) || empty( $field['name'] ) || ! self::segment_ok( (string) $field['name'] ) ) {
					continue;
				}
				$path = ( '' === $prefix ? '' : $prefix . '.' ) . $field['name'];
				$type = isset( $field['type'] ) ? (string) $field['type'] : '';
				if ( in_array( $type, self::CHOICE_TYPES, true ) && isset( $field['choices'] ) ) {
					$choices = 'uichemy' === $provider && class_exists( 'Uich_Field_Provider_Uichemy' ) ? Uich_Field_Provider_Uichemy::choices( $field['choices'] ) : $field['choices'];
					foreach ( is_array( $choices ) ? $choices : array() as $value => $label ) {
						if ( is_scalar( $label ) && (string) $label !== (string) $value ) {
							self::add_label( $out, Uich_L10n_Unit_Key::choice_label( $provider, $path, (string) $value ), (string) $label );
						}
					}
				}
				if ( $depth < self::MAX_DEPTH && ! empty( $field[ $children ] ) && is_array( $field[ $children ] ) ) {
					self::choice_labels( $out, $provider, $field[ $children ], $path, $depth + 1, $children );
				}
			}
		}
	}
}

if ( class_exists( 'Uich_L10n_Fields' ) && function_exists( 'add_action' ) && ! did_action( 'uichemy/l10n/fields_hooked' ) ) {
	Uich_L10n_Fields::hooks();
	/**
	 * Fires once the custom-field layer's hooks are attached (guards a second load of this file).
	 *
	 * @since 5.5.4
	 */
	do_action( 'uichemy/l10n/fields_hooked' );
}
