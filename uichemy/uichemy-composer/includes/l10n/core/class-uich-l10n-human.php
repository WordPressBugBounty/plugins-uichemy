<?php
/**
 * UiChemy Multilingual: one entry point for "a person wrote this translation".
 *
 * Used by the live editor (front lane), the Translations list (admin lane),
 * and anything else that stores a person's text for one unit. It:
 *   1. finds the unit's current source text (the object's extractor; for a
 *      safety-net string, its stored source);
 *   2. passes the input through Uich_L10n_Pipeline::clean_value() (the same
 *      gate as engine output: sanitised, Twig and shortcode spans equal to the
 *      source's, slugs as slugs) and refuses an empty result;
 *   3. stores it as `human` with the source's hash and text;
 *   4. when "Learn from my edits" is on, gives the same text to every unit of
 *      that language with the same source that no person decided
 *      (Uich_L10n_Units::adopt(): `reviewed`, engine `tm`);
 *   5. fires `uichemy/l10n/human_saved` (page caches) and
 *      `uichemy/l10n/memory_adopted` (the pipeline tells page caches which
 *      pages show the adopted text).
 *
 * It never checks capabilities: the caller (REST route, ability) checks the
 * object's own edit capability first. It never runs code from the input.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Human' ) ) {

	/**
	 * A person's translation of one unit.
	 */
	class Uich_L10n_Human {

		/**
		 * Whether a user may change a post's translations. A post's own
		 * `edit_post`; a Theme Builder template's text is site-wide, so its
		 * translations follow the site's editorial role, `edit_others_posts`
		 * (Editors and Administrators; filter `uichemy/l10n/template_translate_cap`)
		 * rather than the template capability that guards its markup and code
		 * (`manage_options`). A translation never carries code: every value passes
		 * Uich_L10n_Pipeline::clean_value() against its source.
		 *
		 * @param int $user_id User ID.
		 * @param int $post_id Post ID.
		 * @return bool
		 */
		public static function user_can_translate_post( $user_id, $post_id ) {
			$user_id = (int) $user_id;
			$post_id = (int) $post_id;
			if ( $user_id <= 0 || $post_id <= 0 ) {
				return false;
			}
			$cap = self::template_cap( $post_id );
			return '' !== $cap ? user_can( $user_id, $cap ) : user_can( $user_id, 'edit_post', $post_id );
		}

		/**
		 * The capability that lets a user change a template's translations ('' when the
		 * post is not a template).
		 *
		 * @param int $post_id Post ID.
		 * @return string
		 */
		public static function template_cap( $post_id ) {
			if ( 'uichemy_template' !== get_post_type( (int) $post_id ) ) {
				return '';
			}
			/**
			 * Filters the capability that lets a user translate Theme Builder templates
			 * (their text in the live editor and the Translations list, and starting AI
			 * translation of them with `uichemy_l10n_ai_translate`). Their markup and code
			 * stay behind the template capability (`uich_cb/template_capability`).
			 *
			 * @since 5.5.4
			 *
			 * @param string $cap     Default `edit_others_posts`.
			 * @param int    $post_id Template ID.
			 */
			$cap = (string) apply_filters( 'uichemy/l10n/template_translate_cap', 'edit_others_posts', (int) $post_id );
			return '' !== $cap ? $cap : 'edit_others_posts';
		}

		/**
		 * Store a person's translation of one unit.
		 *
		 * @param string $type    Object type: post (the SOURCE post) | term | option | string.
		 * @param int    $id      Object ID (0 for options and strings).
		 * @param string $lang    Secondary language code (a hidden language is allowed).
		 * @param string $key     Unit key.
		 * @param string $value   What the person typed (text or inline HTML).
		 * @param int    $user_id The person (get_current_user_id() of the caller).
		 * @return array|WP_Error { type, id, lang, key, value, state, adopted, objects }
		 */
		public static function save( $type, $id, $lang, $key, $value, $user_id ) {
			$type = (string) $type;
			$id   = (int) $id;
			$lang = (string) $lang;
			$key  = (string) $key;
			if ( ! in_array( $type, Uich_L10n_Units::TYPES, true ) ) {
				return self::error( 'uich_l10n_type', __( 'Unknown object type.', 'uichemy' ), 400 );
			}
			if ( null === Uich_L10n_Languages::language( $lang, false ) || Uich_L10n_Languages::is_default( $lang ) ) {
				return self::error( 'uich_l10n_lang', __( 'Unknown language.', 'uichemy' ), 400 );
			}
			if ( ! Uich_L10n_Unit_Key::is_valid( $key ) ) {
				return self::error( 'uich_l10n_key', __( 'This text is no longer in the original. Reload and try again.', 'uichemy' ), 400 );
			}
			if ( ! is_string( $value ) && ! is_numeric( $value ) ) {
				return self::error( 'uich_l10n_value', __( 'A translation must be text.', 'uichemy' ), 400 );
			}

			$source = self::source( $type, $id, $key );
			if ( is_wp_error( $source ) ) {
				return $source;
			}
			if ( ! class_exists( 'Uich_L10n_Pipeline' ) ) {
				return self::error( 'uich_l10n_inactive', __( 'UiChemy Multilingual is not running.', 'uichemy' ), 503 );
			}
			$clean = Uich_L10n_Pipeline::clean_value( $key, (string) $value, $source );
			if ( '' === trim( wp_strip_all_tags( $clean ) ) && '' !== trim( wp_strip_all_tags( $source ) ) ) {
				$typed = '' !== trim( html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				return $typed
					? self::error( 'uich_l10n_refused', __( 'This translation could not be saved. Keep every {{ … }} and [shortcode] part of the original exactly as it is, then try again.', 'uichemy' ), 400 )
					: self::error( 'uich_l10n_empty', __( 'A translation cannot be empty.', 'uichemy' ), 400 );
			}

			if ( 'option' === $type && class_exists( 'Uich_L10n_Bases' ) && Uich_L10n_Bases::is_key( $key ) ) {
				// An address base: the same rules as the object route.
				$refused = Uich_L10n_Bases::refusal( $key, $lang, $clean );
				if ( is_wp_error( $refused ) ) {
					return $refused;
				}
			}

			$hash = Uich_L10n_Hash::of( $source );
			if ( ! Uich_L10n_Units::put_human( $type, $id, $lang, $key, $clean, $hash, (int) $user_id, $source ) ) {
				return self::error( 'uich_l10n_store', __( 'The translation could not be stored.', 'uichemy' ), 500 );
			}

			$adopted = array(
				'count'   => 0,
				'objects' => array(),
			);
			// A text's value for one heading only (`t:{hash}~{ctx}`) is that place's: it never
			// becomes the text's value elsewhere.
			$one_place = 0 === strpos( $key, 't:' ) && false !== strpos( $key, '~' );
			if ( ! $one_place && Uich_L10n_Style::learn() ) {
				$adopted = Uich_L10n_Units::adopt(
					$lang,
					$hash,
					$clean,
					(int) $user_id,
					array(
						'type' => $type,
						'id'   => $id,
						'key'  => $key,
					)
				);
			}

			/**
			 * Fires after a person's translation of one unit was stored (state human).
			 *
			 * @param string $type    Object type.
			 * @param int    $id      Object ID.
			 * @param string $lang    Language code.
			 * @param string $key     Unit key.
			 * @param string $value   Stored value.
			 * @param int    $user_id The person.
			 */
			do_action( 'uichemy/l10n/human_saved', $type, $id, $lang, $key, $clean, (int) $user_id );

			if ( $adopted['objects'] ) {
				/**
				 * Fires after translation memory gave a person's text to other units.
				 * The pipeline fires the purge hook for the pages among them.
				 *
				 * @param array[] $objects { type, id, lang }.
				 * @param string  $lang    Language code.
				 */
				do_action( 'uichemy/l10n/memory_adopted', $adopted['objects'], $lang );
			}

			return array(
				'type'    => $type,
				'id'      => $id,
				'lang'    => $lang,
				'key'     => $key,
				'value'   => $clean,
				'state'   => 'human',
				'adopted' => (int) $adopted['count'],
				'objects' => $adopted['objects'],
			);
		}

		/**
		 * The current source text of a unit.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $key  Unit key.
		 * @return string|WP_Error
		 */
		public static function source( $type, $id, $key ) {
			if ( 'string' === $type ) {
				$source = Uich_L10n_Strings::source( $key );
				return null === $source ? self::error( 'uich_l10n_key', __( 'This text is no longer in the list. Reload and try again.', 'uichemy' ), 404 ) : $source;
			}
			if ( ! class_exists( 'Uich_L10n_Pipeline' ) ) {
				return self::error( 'uich_l10n_inactive', __( 'UiChemy Multilingual is not running.', 'uichemy' ), 503 );
			}
			$units = Uich_L10n_Pipeline::extract( $type, (int) $id );
			if ( is_wp_error( $units ) ) {
				return $units;
			}
			$source = is_array( $units ) ? Uich_L10n_Unit_Key::source_in( $units, $key ) : null;
			if ( null === $source ) {
				return self::error( 'uich_l10n_key', __( 'This text is no longer in the original. Reload and try again.', 'uichemy' ), 400, array( 'key' => $key ) );
			}
			return $source;
		}

		/**
		 * A REST-friendly error.
		 *
		 * @param string $code    Code.
		 * @param string $message Message.
		 * @param int    $status  HTTP status.
		 * @param array  $data    More data.
		 * @return WP_Error
		 */
		private static function error( $code, $message, $status, array $data = array() ) {
			return new WP_Error( $code, $message, array_merge( $data, array( 'status' => (int) $status ) ) );
		}
	}
}
