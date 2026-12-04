<?php
/**
 * Custom Fields: the "Translate this type" switch (fix lane FH, release 5.5.4).
 *
 * When UiChemy Multilingual is active, creating or editing a public post type or taxonomy in Custom
 * Fields can add it to (or remove it from) the module's translated types: Settings > post types
 * (`post_types`) and, for taxonomies, the stored exclusions (`taxonomies_off`). The change goes through
 * the module's own settings save (Uich_L10n_Admin_Service::save_settings()), so every rule that save
 * applies runs as it would from Multilingual > Settings. Removing a type never deletes its translations.
 *
 * Only people who may change Multilingual settings (Uich_L10n_Rest::can_manage()) see or use it.
 *
 * @package Uichemy
 * @since   5.5.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_Fields_L10n_Switch' ) ) {

	/**
	 * Bridge between Custom Fields definitions and the Multilingual settings.
	 */
	class Uich_Fields_L10n_Switch {

		/**
		 * Whether UiChemy Multilingual is loaded and running.
		 *
		 * @return bool
		 */
		public static function active() {
			return class_exists( 'Uich_L10n_Core' ) && class_exists( 'Uich_L10n_Languages' ) && class_exists( 'Uich_L10n_Admin_Service' ) && Uich_L10n_Core::active();
		}

		/**
		 * Whether the current user may change the Multilingual settings.
		 *
		 * @return bool
		 */
		public static function can_manage() {
			if ( class_exists( 'Uich_L10n_Rest' ) && method_exists( 'Uich_L10n_Rest', 'can_manage' ) ) {
				return (bool) Uich_L10n_Rest::can_manage();
			}
			return current_user_can( 'manage_options' );
		}

		/**
		 * Whether the switch is offered to the current user.
		 *
		 * @return bool
		 */
		public static function available() {
			return self::active() && self::can_manage();
		}

		/**
		 * The definition key for a kind.
		 *
		 * @param string $kind 'cpt' or 'taxonomy'.
		 * @param array  $meta Definition meta.
		 * @return string
		 */
		public static function key_of( $kind, array $meta ) {
			$field = 'taxonomy' === $kind ? 'taxonomy_key' : 'post_type_key';
			return isset( $meta[ $field ] ) ? sanitize_key( (string) $meta[ $field ] ) : '';
		}

		/**
		 * Whether a definition is public and viewable, the only kind the switch applies to. A post type
		 * needs Public on and, with its own settings applied, Publicly queryable on; a taxonomy needs
		 * Public on (Uich_L10n_Languages::taxonomies() reads public taxonomies).
		 *
		 * @param string $kind 'cpt' or 'taxonomy'.
		 * @param array  $meta Definition meta.
		 * @return bool
		 */
		public static function viewable( $kind, array $meta ) {
			if ( isset( $meta['public'] ) && ! rest_sanitize_boolean( $meta['public'] ) ) {
				return false;
			}
			$advanced = ! isset( $meta['advanced_settings_enabled'] ) || false !== rest_sanitize_boolean( $meta['advanced_settings_enabled'] );
			if ( 'cpt' === $kind && $advanced && isset( $meta['publicly_queryable'] ) && ! rest_sanitize_boolean( $meta['publicly_queryable'] ) ) {
				return false;
			}
			return true;
		}

		/**
		 * Whether a type is translated according to the stored Multilingual settings.
		 *
		 * @param string $kind 'cpt' or 'taxonomy'.
		 * @param string $key  Post type or taxonomy key.
		 * @return bool
		 */
		public static function state( $kind, $key ) {
			if ( ! class_exists( 'Uich_L10n_Languages' ) || '' === (string) $key ) {
				return false;
			}
			if ( 'taxonomy' === $kind ) {
				return ! in_array( (string) $key, (array) Uich_L10n_Languages::get( 'taxonomies_off' ), true );
			}
			return in_array( (string) $key, (array) Uich_L10n_Languages::get( 'post_types' ), true );
		}

		/**
		 * The switch's state for a stored definition, for the dashboard: null when it is not offered.
		 *
		 * @param string $kind 'cpt' or 'taxonomy'.
		 * @param array  $meta Definition meta.
		 * @return bool|null
		 */
		public static function row_state( $kind, array $meta ) {
			if ( ! in_array( $kind, array( 'cpt', 'taxonomy' ), true ) || ! self::available() ) {
				return null;
			}
			return self::state( $kind, self::key_of( $kind, $meta ) );
		}

		/**
		 * Add a type to or remove it from the translated types, through the module's settings save.
		 * A renamed key replaces the old one.
		 *
		 * @param string $kind    'cpt' or 'taxonomy'.
		 * @param string $key     Post type or taxonomy key.
		 * @param bool   $on      Translate it.
		 * @param string $old_key The key before a rename ('' when unchanged).
		 * @return true|WP_Error
		 */
		public static function apply( $kind, $key, $on, $old_key = '' ) {
			$key     = sanitize_key( (string) $key );
			$old_key = sanitize_key( (string) $old_key );
			if ( '' === $key || ! self::active() ) {
				return true;
			}
			$setting = 'taxonomy' === $kind ? 'taxonomies_off' : 'post_types';
			$list    = array_values( array_map( 'strval', (array) Uich_L10n_Languages::get( $setting ) ) );
			$next    = $list;
			if ( '' !== $old_key && $old_key !== $key ) {
				$next = array_values( array_diff( $next, array( $old_key ) ) );
			}
			$listed = 'taxonomy' === $kind ? ! $on : (bool) $on;
			$next   = array_values( array_diff( $next, array( $key ) ) );
			if ( $listed ) {
				$next[] = $key;
			}
			if ( $next === $list ) {
				return true;
			}
			$saved = Uich_L10n_Admin_Service::save_settings( array( $setting => $next ) );
			return is_wp_error( $saved ) ? $saved : true;
		}

		/**
		 * The REST argument both save routes take.
		 *
		 * @return array
		 */
		public static function rest_arg() {
			return array(
				'description' => __( 'Translate this type with UiChemy Multilingual (public types only; needs the right to change Multilingual settings). Omitted: unchanged, and on for a new public type.', 'uichemy' ),
				'type'        => 'boolean',
			);
		}

		/**
		 * Refuse the flag from someone who may not change Multilingual settings.
		 *
		 * @param mixed $flag The request's `translate` value (null when absent).
		 * @return true|WP_Error
		 */
		public static function guard( $flag ) {
			if ( null === $flag || ! self::active() || self::can_manage() ) {
				return true;
			}
			return new WP_Error(
				'uich_ct_translate_forbidden',
				__( 'You cannot change which types UiChemy Multilingual translates.', 'uichemy' ),
				array( 'status' => 403 )
			);
		}

		/**
		 * After a definition save: apply the flag (or the default for a new public type).
		 *
		 * @param string     $kind     'cpt' or 'taxonomy'.
		 * @param int        $id       Saved definition id.
		 * @param array|null $old_meta Stored meta before the save (null on create).
		 * @param mixed      $flag     The request's `translate` value (null when absent).
		 * @return bool|null|WP_Error The type's state afterwards, null when the switch does not apply.
		 */
		public static function after_save( $kind, $id, $old_meta, $flag ) {
			if ( ! self::available() || ! class_exists( 'Uich_Fields_Model_Writer' ) ) {
				return null;
			}
			$meta = Uich_Fields_Model_Writer::definition( (int) $id );
			if ( ! is_array( $meta ) ) {
				return null;
			}
			$key     = self::key_of( $kind, $meta );
			$old_key = is_array( $old_meta ) ? self::key_of( $kind, $old_meta ) : '';
			if ( '' === $key || ! self::viewable( $kind, $meta ) ) {
				return null;
			}
			if ( null === $flag ) {
				if ( is_array( $old_meta ) ) {
					// An edit without the flag changes nothing, except that a renamed key keeps its state.
					if ( '' === $old_key || $old_key === $key ) {
						return self::state( $kind, $key );
					}
					$flag = self::state( $kind, $old_key );
				} else {
					/**
					 * Filters whether a new public post type or taxonomy created in Custom Fields is
					 * translated when the request does not say (the dashboard always says).
					 *
					 * @since 5.5.4
					 *
					 * @param bool   $on   Default true.
					 * @param string $kind 'cpt' or 'taxonomy'.
					 * @param string $key  Post type or taxonomy key.
					 */
					$flag = (bool) apply_filters( 'uichemy/l10n/new_type_translated', true, $kind, $key );
				}
			}
			$done = self::apply( $kind, $key, rest_sanitize_boolean( $flag ), $old_key );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
			return self::state( $kind, $key );
		}

		/**
		 * What the Custom Fields dashboard needs to show the switch.
		 *
		 * @return array{available: bool}
		 */
		public static function config() {
			return array( 'available' => self::available() );
		}
	}
}
