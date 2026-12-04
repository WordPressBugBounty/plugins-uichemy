<?php
/**
 * UiChemy Multilingual: one translatable object as the admin sees it.
 *
 * Shared by REST and Abilities: who may touch an object, its units side by
 * side (source re-extracted, translation from the units table), a person's
 * edits, state changes, and queueing it for translation.
 *
 * The pipeline (extractors, writers, engine, queue) is in pipeline/. Every
 * call to it is guarded: when a piece is missing the caller gets a WP_Error
 * with code `uich_l10n_missing` and status 503, never a fatal.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Admin_Objects' ) ) {

	/**
	 * Object-level operations.
	 */
	class Uich_L10n_Admin_Objects {

		/**
		 * Units per edit request.
		 */
		const MAX_EDIT = 500;

		/**
		 * States a person may set, and the states each one may come from.
		 */
		const TRANSITIONS = array(
			'reviewed' => array( 'machine' ),
			'human'    => array( 'machine', 'reviewed', 'stale', 'review' ),
			'stale'    => array( 'human', 'reviewed', 'review' ),
		);

		/**
		 * Resolve and check an object: exists, is translated, and the current
		 * user may edit it.
		 *
		 * @param string $type Object type: post | term | option.
		 * @param int    $id   Object ID (0 for options).
		 * @return array|WP_Error { type, id, mode: posts|overlay|option|term }
		 */
		public static function resolve( $type, $id ) {
			$type = (string) $type;
			$id   = (int) $id;

			if ( 'option' === $type ) {
				if ( 0 !== $id ) {
					return self::error( 'uich_l10n_not_found', __( 'Site text uses ID 0.', 'uichemy' ), 404 );
				}
				if ( ! current_user_can( 'manage_options' ) ) {
					return self::forbidden();
				}
				return array(
					'type' => 'option',
					'id'   => 0,
					'mode' => 'option',
				);
			}

			if ( 'term' === $type ) {
				$term = $id > 0 ? get_term( $id ) : null;
				if ( ! $term || is_wp_error( $term ) ) {
					return self::error( 'uich_l10n_not_found', __( 'Term not found.', 'uichemy' ), 404 );
				}
				if ( ! current_user_can( 'edit_term', $id ) ) {
					return self::forbidden();
				}
				if ( ! in_array( $term->taxonomy, Uich_L10n_Languages::taxonomies(), true ) ) {
					return self::error( 'uich_l10n_not_translated', __( 'Terms of this kind are not translated.', 'uichemy' ), 400 );
				}
				return array(
					'type' => 'term',
					'id'   => $id,
					'mode' => 'term',
				);
			}

			if ( 'post' !== $type ) {
				return self::error( 'uich_l10n_type', __( 'Unknown object type.', 'uichemy' ), 400 );
			}

			$post = $id > 0 ? get_post( $id ) : null;
			if ( ! $post ) {
				return self::error( 'uich_l10n_not_found', __( 'Page not found.', 'uichemy' ), 404 );
			}
			if ( ! Uich_L10n_Human::user_can_translate_post( get_current_user_id(), $id ) ) { // A template: edit_others_posts.
				return self::forbidden();
			}
			$mode = Uich_L10n_Languages::mode_for_post( $post );
			if ( '' === $mode ) {
				return self::error( 'uich_l10n_not_translated', __( 'This content type is not translated. Turn it on under Multilingual > Settings.', 'uichemy' ), 400 );
			}
			return array(
				'type' => 'post',
				'id'   => $id,
				'mode' => $mode,
			);
		}

		/**
		 * Whether the current user may start AI translation of one object (it spends the site's
		 * AI quota): capability `uichemy_l10n_ai_translate` (Administrators and Editors, filter
		 * `uichemy/l10n/ai_roles`; not Authors, Contributors or Shop managers)
		 * and the post type's `edit_others_posts` (other object types: `edit_others_posts`).
		 * Authors and Contributors translate their pages by hand in the UiChemy editor on the page. Every entry
		 * point uses it: the translate route and ability, the Languages column, a one-object
		 * re-translate and the bulk re-translate of rows; a save or Translate by a user
		 * without the capability starts no job (Uich_L10n_Core::may_start_ai()), and what they change is held.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @return bool
		 */
		public static function can_ai( $type, $id ) {
			if ( ! current_user_can( Uich_L10n_Core::AI_CAP ) ) {
				return false;
			}
			$tpl = 'post' === $type ? Uich_L10n_Human::template_cap( (int) $id ) : '';
			if ( '' !== $tpl ) {
				return current_user_can( $tpl ); // Templates: their translation capability.
			}
			$pto = 'post' === $type ? get_post_type_object( (string) get_post_type( (int) $id ) ) : null;
			return current_user_can( $pto ? $pto->cap->edit_others_posts : 'edit_others_posts' );
		}

		/**
		 * Term meta that remembers a term's former slugs per language, "lang:slug".
		 */
		const TERM_OLD_SLUG = '_uich_l10n_old_slug';

		/**
		 * A term's archive address in a language ('' when it has none).
		 *
		 * @param int    $term_id Term ID.
		 * @param string $lang    Language code.
		 * @return string
		 */
		private static function term_url_in( $term_id, $lang ) {
			Uich_L10n_Context::push( (string) $lang );
			try {
				$link = get_term_link( (int) $term_id );
			} finally {
				Uich_L10n_Context::pop();
			}
			return is_string( $link ) ? $link : '';
		}

		/**
		 * A permission answer for routes and abilities: true or WP_Error.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @return true|WP_Error
		 */
		public static function can_edit( $type, $id ) {
			$obj = self::resolve( $type, $id );
			if ( ! is_wp_error( $obj ) ) {
				return true;
			}
			// A "not translated" or "bad type" object is the caller's input, not a
			// permission problem: let the callback answer it with the right status.
			return in_array( $obj->get_error_code(), array( 'uich_l10n_not_translated', 'uich_l10n_type' ), true ) ? true : $obj;
		}

		/**
		 * One unit of get(): source, translation, state ('none' when there is no row), whether the
		 * translation is outdated or held for an Editor, and when it changed.
		 *
		 * @param string     $key       Unit key.
		 * @param string     $text      Source text.
		 * @param string     $code      Language code.
		 * @param array|null $row       Stored row, null when there is none.
		 * @param array|null $title_row The title's stored row in that language (an address made
		 *                              from it is shown as written by the title's engine).
		 * @return array
		 */
		private static function unit_entry( $key, $text, $code, $row, $title_row = null ) {
			$state = $row ? (string) $row['state'] : '';
			$entry = array(
				'key'        => $key,
				'label'      => self::label( $key ),
				'lang'       => $code,
				'source'     => $text,
				'value'      => $row && 'pending' !== $state ? ( 'f:slug' === $key ? self::readable_slug( (string) $row['value'] ) : (string) $row['value'] ) : '',
				'state'      => '' === $state ? 'none' : $state,
				'outdated'   => $row && 'pending' !== $state && 'f:slug' !== $key && Uich_L10n_Hash::of( $text ) !== (string) $row['source_hash'], // The slug writer owns the address.
				'held'       => $row && ! empty( $row['held'] ) && in_array( $state, array( 'pending', 'stale' ), true ), // Waits for an Editor.
				'engine'     => $row && isset( $row['engine'] ) ? (string) $row['engine'] : '', // Who wrote it: 'pseudo' is the test engine, not the AI.
				'updated_at' => $row && $row['updated_at'] ? mysql_to_rfc3339( (string) $row['updated_at'] ) : null,
			);
			if ( 'f:slug' === $key && self::SLUG_ENGINE === $entry['engine'] ) {
				$entry['origin'] = 'title';
				$entry['engine'] = self::slug_engine( is_array( $title_row ) && isset( $title_row['engine'] ) ? (string) $title_row['engine'] : '' );
			}
			return $entry;
		}

		/**
		 * Engine id the page writer stores on an address made from the translated title
		 * (Uich_L10n_Writer_Overlay::ENGINE_SLUG).
		 */
		const SLUG_ENGINE = 'slug';

		/**
		 * Who an address made from the translated title is shown as written by: the title's
		 * engine ('pseudo' for the test engine, so it reads "Test translation" like the title,
		 * not "Translated by AI"); 'slug' when the title has none (a person wrote it, or it is
		 * gone). The row also carries `origin: 'title'`.
		 *
		 * @param string $title_engine Engine of the title in that language.
		 * @return string
		 */
		public static function slug_engine( $title_engine ) {
			$title_engine = (string) $title_engine;
			return '' === $title_engine || self::SLUG_ENGINE === $title_engine ? self::SLUG_ENGINE : $title_engine;
		}

		/**
		 * The title's engine for each post and language: "id:lang" => engine (one query).
		 *
		 * @param array $pairs "id:lang" => true.
		 * @return array<string,string>
		 */
		public static function title_engines( array $pairs ) {
			global $wpdb;
			$ids = array();
			foreach ( array_keys( $pairs ) as $pair ) {
				$ids[] = (int) strtok( (string) $pair, ':' );
			}
			$ids = array_values( array_unique( array_filter( $ids ) ) );
			if ( ! $ids || ! Uich_L10n_Schema::ready() ) {
				return array();
			}
			$table = Uich_L10n_Schema::units_table();
			$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT object_id, lang, engine FROM {$table} WHERE object_type = %s AND ukey = %s AND object_id IN ({$in})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from units_table(); $in is placeholders.
					array_merge( array( 'post', 'f:post_title' ), $ids )
				),
				ARRAY_A
			);
			$out   = array();
			foreach ( (array) $rows as $row ) {
				$out[ (int) $row['object_id'] . ':' . (string) $row['lang'] ] = (string) $row['engine'];
			}
			return $out;
		}

		/**
		 * The object's units side by side.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang One language code, '' for every secondary language.
		 * @return array|WP_Error
		 */
		public static function get( $type, $id, $lang = '' ) {
			$obj = self::resolve( $type, $id );
			if ( is_wp_error( $obj ) ) {
				return $obj;
			}
			$langs = self::langs( '' === $lang ? array() : array( $lang ), false );
			if ( is_wp_error( $langs ) ) {
				return $langs;
			}
			$source = self::extract( $obj['type'], $obj['id'] );
			if ( is_wp_error( $source ) ) {
				return $source;
			}

			$units = array();
			foreach ( $langs as $code ) {
				$rows = array();
				foreach ( Uich_L10n_Units::rows( $obj['type'], $obj['id'], $code ) as $row ) {
					$rows[ (string) $row['ukey'] ] = $row;
				}
				foreach ( $source as $key => $text ) {
					$units[] = self::unit_entry( (string) $key, (string) $text, $code, isset( $rows[ $key ] ) ? $rows[ $key ] : null, isset( $rows['f:post_title'] ) ? $rows['f:post_title'] : null );
				}
			}

			return array(
				'type'      => $obj['type'],
				'id'        => $obj['id'],
				'mode'      => $obj['mode'],
				'title'     => self::title( $obj['type'], $obj['id'] ),
				'langs'     => $langs,
				'units'     => $units,
				'failed'    => (object) self::failed( $obj['type'], $obj['id'], $langs ),
				'live'      => (object) ( 'posts' === $obj['mode'] ? self::live_links( (int) $obj['id'], $langs ) : array() ),
				// A page's image, link and hide overrides per language, read-only here.
				'overrides' => (object) ( 'post' === $obj['type'] && class_exists( 'Uich_L10n_Overrides' ) ? Uich_L10n_Overrides::listing( (int) $obj['id'], $langs ) : array() ),
				// The images a page shows that can be replaced or hidden per language (the editor's Images list).
				'images'    => 'post' === $obj['type'] && class_exists( 'Uich_L10n_Overrides' ) ? Uich_L10n_Overrides::images( (int) $obj['id'], $langs ) : array(),
			);
		}

		/**
		 * A page in each language: whether it is shown there (its live state)
		 * and where a person edits it on the page itself (the UiChemy editor on
		 * its address in that language; '' when it is not published or the
		 * person may not edit it): code => { live, edit }.
		 *
		 * @param int      $id    Post ID.
		 * @param string[] $langs Language codes.
		 * @return array
		 */
		private static function live_links( $id, array $langs ) {
			$out    = array();
			$widget = Uich_L10n_Languages::is_global_widget( $id );
			foreach ( $langs as $code ) {
				$edit = '';
				if ( ! $widget && 'publish' === get_post_status( $id ) && current_user_can( 'edit_post', $id ) && class_exists( 'Uich_L10n_Links_Filter' ) ) {
					$url  = (string) Uich_L10n_Links_Filter::permalink_in( $id, (string) $code );
					$edit = '' === $url ? '' : add_query_arg( class_exists( 'Uich_L10n_Live_Tools' ) ? Uich_L10n_Live_Tools::edit_arg() : 'uich_compose', '1', $url );
				}
				$out[ (string) $code ] = array(
					'live' => $widget || ! class_exists( 'Uich_L10n_Overlay_Posts' ) || Uich_L10n_Overlay_Posts::live( $id, (string) $code ),
					'edit' => $edit,
				);
			}
			return $out;
		}

		/**
		 * Why the translation of this object failed for good, per language:
		 * code => { reason in plain words, retry: whether trying again can help }.
		 * Languages without a failure are left out.
		 *
		 * @param string   $type  Object type.
		 * @param int      $id    Object ID.
		 * @param string[] $langs Language codes.
		 * @return array
		 */
		private static function failed( $type, $id, array $langs ) {
			$out = array();
			if ( ! class_exists( 'Uich_L10n_Queue' ) || ! method_exists( 'Uich_L10n_Queue', 'failed' ) ) {
				return $out;
			}
			foreach ( Uich_L10n_Queue::failed() as $row ) {
				if ( (string) $row['type'] === (string) $type && (int) $row['id'] === (int) $id && in_array( (string) $row['lang'], $langs, true ) ) {
					$out[ (string) $row['lang'] ] = array(
						'reason' => Uich_L10n_Admin_Service::failed_reason( (string) $row['code'], (string) $row['message'] ),
						// Trying again cannot help a text that is too long for one answer.
						'retry'  => 'uich_l10n_unit_too_long' !== (string) $row['code'],
					);
				}
			}
			return $out;
		}

		/**
		 * Store a person's translations (state human).
		 *
		 * @param string $type   Object type.
		 * @param int    $id     Object ID.
		 * @param string $lang   Language code.
		 * @param array  $values key => value.
		 * @return array|WP_Error The object in that language.
		 */
		public static function set_units( $type, $id, $lang, array $values ) {
			$obj = self::resolve( $type, $id );
			if ( is_wp_error( $obj ) ) {
				return $obj;
			}
			$langs = self::langs( array( $lang ), false );
			if ( is_wp_error( $langs ) ) {
				return $langs;
			}
			if ( ! $values || count( $values ) > self::MAX_EDIT ) {
				return self::error( 'uich_l10n_units', __( 'Send between 1 and 500 translations at a time.', 'uichemy' ), 400 );
			}
			$source = self::extract( $obj['type'], $obj['id'] );
			if ( is_wp_error( $source ) ) {
				return $source;
			}

			$clean = array();
			foreach ( $values as $key => $value ) {
				$key = (string) $key;
				if ( null === Uich_L10n_Unit_Key::source_in( $source, $key ) ) {
					return self::error( 'uich_l10n_key', __( 'This text is no longer in the original. Reload and try again.', 'uichemy' ), 400, array( 'key' => $key ) );
				}
				$source[ $key ] = Uich_L10n_Unit_Key::source_in( $source, $key ); // A heading-specific text translates its text.
				if ( ! is_string( $value ) && ! is_numeric( $value ) ) {
					return self::error( 'uich_l10n_value', __( 'A translation must be text.', 'uichemy' ), 400, array( 'key' => $key ) );
				}
				$text = self::clean( $key, (string) $value, (string) $source[ $key ] );
				if ( is_wp_error( $text ) ) {
					return $text;
				}
				if ( '' === trim( wp_strip_all_tags( $text ) ) && '' !== trim( wp_strip_all_tags( (string) $source[ $key ] ) ) ) {
					// Empty input, or a value the cleaner refused (for example a
					// changed {{ … }} or [shortcode]): say which, in plain words.
					$typed = '' !== trim( html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
					$kind  = Uich_L10n_Unit_Key::parse( (string) $key );
					if ( $typed && $kind && in_array( $kind['kind'], array( 'el', 'ba' ), true ) && class_exists( 'Uich_L10n_Pipeline' ) && ! Uich_L10n_Pipeline::same_separators( (string) $value, (string) $source[ $key ] ) ) {
						return self::error( 'uich_l10n_separators', __( 'This translation could not be saved. The original separates its list items with "|": keep the same number of "|", then try again.', 'uichemy' ), 400, array( 'key' => $key ) );
					}
					return $typed
						? self::error( 'uich_l10n_refused', __( 'This translation could not be saved. Keep every {{ … }} and [shortcode] part of the original exactly as it is, then try again.', 'uichemy' ), 400, array( 'key' => $key ) )
						: self::error( 'uich_l10n_empty', __( 'A translation cannot be empty.', 'uichemy' ), 400, array( 'key' => $key ) );
				}
				$clean[ $key ] = $text;
			}

			if ( isset( $clean['f:slug'] ) && 'posts' === $obj['mode'] && class_exists( 'Uich_L10n_Writer_Overlay' ) && get_post( $obj['id'] ) ) {
				$refused = Uich_L10n_Writer_Overlay::slug_refusal( get_post( $obj['id'] ), $langs[0], $clean['f:slug'] ); // Reserved or taken.
				if ( is_wp_error( $refused ) ) {
					return $refused;
				}
			}
			if ( 'option' === $obj['type'] && class_exists( 'Uich_L10n_Bases' ) ) {
				foreach ( $clean as $key => $text ) {
					// An address base: never a language code, a WordPress word, another base or a page's address.
					$refused = Uich_L10n_Bases::is_key( (string) $key ) ? Uich_L10n_Bases::refusal( (string) $key, $langs[0], $text ) : null;
					if ( is_wp_error( $refused ) ) {
						return $refused;
					}
				}
			}
			$user     = get_current_user_id();
			$old_slug = '';
			// A term's address in the language before a slug edit (answered with a 301 and purged).
			$term_was = array();
			if ( 'term' === $obj['type'] && isset( $clean['f:slug'] ) ) {
				$tv       = Uich_L10n_Units::values( 'term', (int) $obj['id'], $langs[0] );
				$term_was = array(
					'slug' => isset( $tv['f:slug'] ) ? sanitize_title( (string) $tv['f:slug'] ) : '',
					'url'  => self::term_url_in( (int) $obj['id'], $langs[0] ),
				);
			}
			$page    = 'posts' === $obj['mode'] && class_exists( 'Uich_L10n_Overlay_Posts' ) && Uich_L10n_Overlay_Posts::is_overlay( (int) $obj['id'] );
			$old_url = $page ? (string) Uich_L10n_Links_Filter::permalink_in( (int) $obj['id'], $langs[0] ) : ''; // A slug edit moves the page.
			if ( isset( $clean['f:slug'] ) && 'posts' === $obj['mode'] ) {
				$before   = Uich_L10n_Units::values( $obj['type'], $obj['id'], $langs[0] );
				$old_slug = isset( $before['f:slug'] ) ? (string) $before['f:slug'] : '';
			}
			// Same announcement as the editors (Uich_L10n_Human::save()): `human_saved` per unit; the
			// page's purge listener waits ($hold) and the page is purged once below (old address too).
			$hold = class_exists( 'Uich_L10n_Overlay_Posts' ) ? Uich_L10n_Overlay_Posts::$hold : false;
			if ( $page ) {
				Uich_L10n_Overlay_Posts::$hold = true;
				if ( class_exists( 'Uich_L10n_Compat_Cache' ) ) {
					Uich_L10n_Compat_Cache::watch_live( (int) $obj['id'], array( $langs[0] ) );
				}
			}
			try {
				foreach ( $clean as $key => $text ) {
					if ( Uich_L10n_Units::put_human( $obj['type'], $obj['id'], $langs[0], $key, $text, Uich_L10n_Hash::of( (string) $source[ $key ] ), $user, (string) $source[ $key ] ) ) {
						/** This action is documented in includes/l10n/core/class-uich-l10n-human.php */
						do_action( 'uichemy/l10n/human_saved', $obj['type'], (int) $obj['id'], $langs[0], $key, $text, (int) $user );
					}
				}
			} finally {
				if ( $page ) {
					Uich_L10n_Overlay_Posts::$hold = $hold;
				}
			}
			if ( 'posts' === $obj['mode'] && class_exists( 'Uich_L10n_Writer_Overlay' ) ) {
				// A page: a slug a person set stays unique in its language; caches are told.
				$post = get_post( $obj['id'] );
				if ( isset( $clean['f:slug'] ) && $post ) {
					$new_slug = Uich_L10n_Writer_Overlay::ensure_slug( $post, $langs[0] );
					if ( '' !== $new_slug && $old_slug !== $new_slug ) { // '' before: the page had the source's slug there.
						/**
						 * Fires after a person changed a page's address slug in a language
						 * (the old address should answer with a 301 to the new one).
						 *
						 * @param int    $post_id  Post ID.
						 * @param string $lang     Language code.
						 * @param string $old_slug Slug before.
						 * @param string $new_slug Slug now.
						 */
						do_action( 'uichemy/l10n/slug_changed', (int) $obj['id'], $langs[0], $old_slug, $new_slug );
					}
				}
				Uich_L10n_Writer_Overlay::purge( $obj['id'], array( $langs[0] ) ); // Its address now.
				if ( '' !== $old_url && (string) Uich_L10n_Links_Filter::permalink_in( (int) $obj['id'], $langs[0] ) !== $old_url ) {
					/** This action is documented in includes/l10n/pipeline/class-uich-l10n-queue.php */
					do_action( 'uichemy/l10n/strings_translated', $langs[0], array( (string) wp_parse_url( $old_url, PHP_URL_PATH ) ), array( $old_url ) ); // And before a slug edit.
				}
				if ( $page && class_exists( 'Uich_L10n_Compat_Cache' ) ) {
					Uich_L10n_Compat_Cache::live_changed( (int) $obj['id'], array( $langs[0] ) ); // The other languages' hreflang.
				}
			}
			if ( $term_was ) {
				Uich_L10n_Units::flush( 'term', (int) $obj['id'], $langs[0] );
				$term_now = self::term_url_in( (int) $obj['id'], $langs[0] );
				if ( '' !== $term_was['url'] && $term_now !== $term_was['url'] ) {
					// The old slug answers with a 301 (Uich_L10n_Overlay_Terms::redirect_old_slug()).
					$old = '' !== $term_was['slug'] ? $term_was['slug'] : (string) get_term_field( 'slug', (int) $obj['id'] );
					if ( '' !== $old && ! in_array( $langs[0] . ':' . $old, (array) get_term_meta( (int) $obj['id'], self::TERM_OLD_SLUG ), true ) ) {
						add_term_meta( (int) $obj['id'], self::TERM_OLD_SLUG, $langs[0] . ':' . $old );
					}
					/** This action is documented in includes/l10n/pipeline/class-uich-l10n-queue.php */
					do_action( 'uichemy/l10n/strings_translated', $langs[0], array( (string) wp_parse_url( $term_was['url'], PHP_URL_PATH ) ), array( $term_was['url'] ) );
				}
			}

			return self::get( $obj['type'], $obj['id'], $langs[0] );
		}

		/**
		 * Change one unit's state: approve (reviewed), lock or confirm (human),
		 * unlock (stale, re-translated).
		 *
		 * @param string $type  Object type.
		 * @param int    $id    Object ID.
		 * @param string $lang  Language code.
		 * @param string $key   Unit key.
		 * @param string $state reviewed | human | stale.
		 * @return array|WP_Error The object in that language.
		 */
		public static function set_state( $type, $id, $lang, $key, $state ) {
			$obj = self::resolve( $type, $id );
			if ( is_wp_error( $obj ) ) {
				return $obj;
			}
			if ( ! isset( self::TRANSITIONS[ $state ] ) ) {
				return self::error( 'uich_l10n_state', __( 'Unknown state.', 'uichemy' ), 400 );
			}
			if ( 'stale' === $state && class_exists( 'Uich_L10n_Admin_Service' ) && Uich_L10n_Admin_Service::needs_pro() ) {
				return Uich_L10n_Admin_Service::pro_error(); // "Translate again" / "Unlock" hand the text to the AI.
			}
			$langs = self::langs( array( $lang ), false );
			if ( is_wp_error( $langs ) ) {
				return $langs;
			}
			$row = null;
			foreach ( Uich_L10n_Units::rows( $obj['type'], $obj['id'], $langs[0] ) as $r ) {
				if ( (string) $r['ukey'] === (string) $key ) {
					$row = $r;
					break;
				}
			}
			if ( ! $row || ! in_array( $row['state'], self::TRANSITIONS[ $state ], true ) ) {
				return self::error( 'uich_l10n_transition', __( 'This translation cannot change to that state now. Reload and try again.', 'uichemy' ), 409, array( 'from' => $row ? $row['state'] : 'none' ) );
			}

			if ( 'human' === $state ) {
				// Lock and confirm take the current source as the one translated, so the
				// next source check does not flag the unit again.
				$source = self::extract( $obj['type'], $obj['id'] );
				if ( is_wp_error( $source ) ) {
					return $source;
				}
				$text = Uich_L10n_Unit_Key::source_in( $source, (string) $key );
				if ( null === $text ) {
					return self::error( 'uich_l10n_key', __( 'This text is no longer in the original. Reload and try again.', 'uichemy' ), 400 );
				}
				if ( Uich_L10n_Units::put_human( $obj['type'], $obj['id'], $langs[0], (string) $key, (string) $row['value'], Uich_L10n_Hash::of( $text ), get_current_user_id(), $text ) ) {
					/** This action is documented in includes/l10n/core/class-uich-l10n-human.php */
					do_action( 'uichemy/l10n/human_saved', $obj['type'], (int) $obj['id'], $langs[0], (string) $key, (string) $row['value'], (int) get_current_user_id() );
				}
			} else {
				Uich_L10n_Units::set_state( $obj['type'], $obj['id'], $langs[0], (string) $key, $state );
				if ( 'stale' === $state ) {
					// Unlocked for re-translation by a person without AI permission: it waits for an Editor.
					$holder = Uich_L10n_Units::holder();
					if ( null !== $holder ) {
						Uich_L10n_Units::set_held( $obj['type'], $obj['id'], $holder, array( $langs[0] ), array( (string) $key ) );
					}
					self::enqueue( $obj['type'], $obj['id'], $langs[0] );
				}
			}

			return self::get( $obj['type'], $obj['id'], $langs[0] );
		}

		/**
		 * Queue one object for translation in some languages.
		 *
		 * @param string $type   Object type.
		 * @param int    $id     Object ID.
		 * @param array  $langs  Language codes, [] for every enabled secondary language.
		 * @return array|WP_Error { queued, prepared, unprepared }
		 */
		public static function translate( $type, $id, array $langs = array() ) {
			$obj = self::resolve( $type, $id );
			if ( is_wp_error( $obj ) ) {
				return $obj;
			}
			// Content in the trash is never translated (Translate site leaves it out; the
			// MCP `set` task refuses it the same way).
			if ( 'post' === $obj['type'] && 'trash' === get_post_status( (int) $obj['id'] ) ) {
				return self::error( 'uich_l10n_trashed', __( 'This content is in the trash. Restore it before translating it.', 'uichemy' ), 400, array( 'id' => (int) $obj['id'] ) );
			}
			$codes = self::langs( $langs, true );
			if ( is_wp_error( $codes ) ) {
				return $codes;
			}
			return self::queue_object( $obj, $codes );
		}

		/**
		 * Queue a resolved object (permission already checked).
		 *
		 * @param array $obj     { type, id, mode }.
		 * @param array $codes   Language codes.
		 * @param bool  $enqueue Hand jobs to the background queue (false: only
		 *                       read the content and store what waits).
		 * @return array|WP_Error
		 */
		public static function queue_object( array $obj, array $codes, $enqueue = true ) {
			// A page set to "Don't translate" never waits: no units, no jobs (status() does not count them).
			if ( 'post' === $obj['type'] && class_exists( 'Uich_L10n_Exclusions' ) && Uich_L10n_Exclusions::post_excluded( (int) $obj['id'] ) ) {
				return array(
					'queued'     => 0,
					'prepared'   => 0,
					'unprepared' => null,
					'jobs'       => 0,
					'texts'      => 0,
					'excluded'   => true,
				);
			}
			// Translate (the routes, the column, Translate site) by someone who may: what waited for
			// an Editor in these languages is approved. Background callers release nothing.
			if ( $enqueue && Uich_L10n_Units::releaser() ) {
				Uich_L10n_Units::set_held( (string) $obj['type'], (int) $obj['id'], 0, $codes );
			}
			if ( $enqueue && class_exists( 'Uich_L10n_Relay' ) && method_exists( 'Uich_L10n_Relay', 'add_to_scope' ) ) {
				Uich_L10n_Relay::add_to_scope( (string) $obj['type'], (int) $obj['id'] ); // A Local CLI run (or an agent) translates it too.
			}
			// Sections saved before Multilingual was on have no text keys: the
			// pipeline adds them to the original first, else only the title
			// and slug would be translated. What could not be keyed is reported;
			// the rest of the page is still translated.
			$prep   = 'post' === $obj['type'] ? self::prepare( $obj['id'] ) : array(
				'prepared' => 0,
				'reason'   => '',
			);
			$source = self::extract( $obj['type'], $obj['id'] );
			if ( is_wp_error( $source ) ) {
				return $source;
			}
			$hashes = array();
			foreach ( $source as $key => $text ) {
				$hashes[ (string) $key ] = Uich_L10n_Hash::of( (string) $text );
			}
			// Source texts go with the hashes (schema 2): search, estimates and
			// translation memory read them.
			$marked = Uich_L10n_Units::mark_stale( $obj['type'], $obj['id'], $hashes, $source );
			$queued = 0;
			$jobs   = array();
			foreach ( $codes as $code ) {
				$added   = Uich_L10n_Units::queue( $obj['type'], $obj['id'], $code, $hashes, $source );
				$queued += $added;
				if ( $enqueue && ( $added > 0 || $marked['stale'] > 0 || self::has_work( $obj['type'], $obj['id'], $code ) ) ) {
					$ok = self::enqueue( $obj['type'], $obj['id'], $code );
					if ( is_wp_error( $ok ) ) {
						return $ok;
					}
					if ( true === $ok ) {
						$jobs[] = (string) $code;
					}
				}
			}

			return array(
				// Texts seen for the first time (new rows): the dashboard's count.
				'queued'     => $queued,
				'prepared'   => (int) $prep['prepared'],
				'unprepared' => '' === $prep['reason'] ? null : $prep['reason'],
				// Object-language jobs handed to the queue now, and the texts they will translate
				// (pending or out of date, not held for an Editor), read back from the units table.
				'jobs'       => count( $jobs ),
				'texts'      => self::waiting_texts( (string) $obj['type'], (int) $obj['id'], $jobs ),
				'excluded'   => false,
			);
		}

		/**
		 * Texts of one object a job will translate in these languages: pending or out of date,
		 * not held for an Editor (one query).
		 *
		 * @param string   $type  Object type.
		 * @param int      $id    Object ID.
		 * @param string[] $langs Language codes.
		 * @return int
		 */
		public static function waiting_texts( $type, $id, array $langs ) {
			global $wpdb;
			$langs = array_values( array_unique( array_filter( array_map( 'strval', $langs ) ) ) );
			if ( ! $langs || ! Uich_L10n_Schema::ready() ) {
				return 0;
			}
			$table = Uich_L10n_Schema::units_table();
			$in    = implode( ',', array_fill( 0, count( $langs ), '%s' ) );
			$held  = Uich_L10n_Units::holds() ? ' AND held = 0' : '';
			return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$table} WHERE object_type = %s AND object_id = %d AND lang IN ({$in}) AND state IN ('pending','stale'){$held}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from units_table(); $in is placeholders; $held is a fixed clause.
					array_merge( array( (string) $type, (int) $id ), $langs )
				)
			);
		}

		/**
		 * Let the pipeline add missing text keys to a source's sections
		 * (`Uich_L10n_Pipeline::prepare_keys()`). The pipeline saves them through
		 * the builder's own save path; nothing else in the content changes.
		 *
		 * @param int $post_id Source post ID.
		 * @return array { prepared: 1 when sections got keys now, else 0;
		 *                 reason: why some sections could not get keys, '' when none failed }
		 */
		public static function prepare( $post_id ) {
			$out = array(
				'prepared' => 0,
				'reason'   => '',
			);
			if ( ! class_exists( 'Uich_L10n_Pipeline' ) || ! method_exists( 'Uich_L10n_Pipeline', 'prepare_keys' ) ) {
				return $out;
			}
			$result = Uich_L10n_Pipeline::prepare_keys( (int) $post_id );
			if ( is_wp_error( $result ) ) {
				$out['reason'] = '' !== $result->get_error_message() ? $result->get_error_message() : __( 'The page could not be saved.', 'uichemy' );
				return $out;
			}
			if ( ! is_array( $result ) ) {
				$out['prepared'] = ( true === $result || ( is_numeric( $result ) && (int) $result > 0 ) ) ? 1 : 0;
				return $out;
			}
			$out['prepared'] = ! empty( $result['sections'] ) ? 1 : 0;
			$failed          = isset( $result['failed'] ) ? (int) $result['failed'] : 0;
			if ( $failed > 0 ) {
				$out['reason'] = ! empty( $result['error'] )
					? (string) $result['error']
					/* translators: %d: number of sections. */
					: sprintf( _n( '%d section could not get translation keys, so its text stays in the original language.', '%d sections could not get translation keys, so their text stays in the original language.', $failed, 'uichemy' ), $failed );
			}
			return $out;
		}

		/**
		 * Visible translation counts per object, language and state, in one query.
		 *
		 * @param string $type Object type.
		 * @param int[]  $ids  Object IDs.
		 * @return array<int,array<string,array<string,int>>> id => lang => state => n.
		 */
		public static function coverage_by_object( $type, array $ids ) {
			global $wpdb;
			$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), 'is_int' ) ) );
			if ( ! $ids || ! Uich_L10n_Schema::ready() ) {
				return array();
			}
			$table = Uich_L10n_Schema::units_table();
			$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$held  = Uich_L10n_Units::holds() ? 'held > 0' : '0';
			$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT object_id, lang, state, {$held} AS h, COUNT(*) AS n FROM {$table} WHERE object_type = %s AND object_id IN ({$in}) GROUP BY object_id, lang, state, h", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					array_merge( array( (string) $type ), $ids )
				),
				ARRAY_A
			);
			$out   = array();
			foreach ( (array) $rows as $row ) {
				$st = (string) $row['state'];
				$c  =& $out[ (int) $row['object_id'] ][ (string) $row['lang'] ];
				$c[ $st ] = ( isset( $c[ $st ] ) ? $c[ $st ] : 0 ) + (int) $row['n'];
				// Pending and stale units held for an Editor are also counted apart.
				if ( ! empty( $row['h'] ) && in_array( $st, array( 'pending', 'stale' ), true ) ) {
					$c[ 'held_' . $st ] = ( isset( $c[ 'held_' . $st ] ) ? $c[ 'held_' . $st ] : 0 ) + (int) $row['n'];
				}
				unset( $c );
			}
			return $out;
		}

		/**
		 * One status word from a language's state counts.
		 *
		 * @param array $states state => n (coverage_by_object(): held_pending, held_stale apart too).
		 * @return string none | pending | review | stale | held | done
		 */
		public static function summary( array $states ) {
			if ( ! array_sum( $states ) ) {
				return 'none';
			}
			if ( ! empty( $states['review'] ) ) {
				return 'review';
			}
			$held_pending = isset( $states['held_pending'] ) ? (int) $states['held_pending'] : 0;
			$held_stale   = isset( $states['held_stale'] ) ? (int) $states['held_stale'] : 0;
			if ( ( isset( $states['pending'] ) ? (int) $states['pending'] : 0 ) > $held_pending ) {
				return 'pending';
			}
			if ( ( isset( $states['stale'] ) ? (int) $states['stale'] : 0 ) > $held_stale ) {
				return 'stale';
			}
			if ( $held_pending + $held_stale > 0 ) {
				return 'held'; // Changed by someone who cannot translate with AI: waits for an Editor.
			}
			return 'done';
		}

		/**
		 * Valid language codes: secondary, configured.
		 *
		 * @param array $langs        Codes, [] = every one.
		 * @param bool  $enabled_only Only enabled languages.
		 * @return string[]|WP_Error
		 */
		public static function langs( array $langs, $enabled_only ) {
			$all = Uich_L10n_Languages::secondary( $enabled_only );
			if ( ! $langs ) {
				if ( ! $all ) {
					return self::error( 'uich_l10n_no_languages', __( 'Add a language first.', 'uichemy' ), 400 );
				}
				return array_keys( $all );
			}
			$out = array();
			foreach ( $langs as $code ) {
				$code = (string) $code;
				if ( ! isset( $all[ $code ] ) ) {
					return self::error( 'uich_l10n_lang', __( 'Unknown language.', 'uichemy' ), 400, array( 'lang' => $code ) );
				}
				$out[] = $code;
			}
			return array_values( array_unique( $out ) );
		}

		/**
		 * The object's current source units, through L3's extractors.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @return array<string,string>|WP_Error
		 */
		public static function extract( $type, $id ) {
			$extractor = null;
			if ( class_exists( 'Uich_L10n_Pipeline' ) && is_callable( array( 'Uich_L10n_Pipeline', 'extractor_for' ) ) ) {
				$extractor = Uich_L10n_Pipeline::extractor_for( $type, $id );
			} else {
				// Same filter and order as the pipeline (the first that supports the
				// object wins), so a registered extractor still answers while the
				// pipeline is not loaded.
				/** This filter is documented in includes/l10n/pipeline/class-uich-l10n-pipeline.php */
				foreach ( (array) apply_filters( 'uichemy/l10n/extractors', array() ) as $candidate ) {
					if ( $candidate instanceof Uich_L10n_Extractor && $candidate->supports( $type, $id ) ) {
						$extractor = $candidate;
						break;
					}
				}
			}
			if ( ! $extractor instanceof Uich_L10n_Extractor ) {
				return self::missing( __( 'The translation tools cannot read this content yet.', 'uichemy' ) );
			}
			$units = $extractor->extract( $type, $id );
			if ( is_wp_error( $units ) ) {
				return $units;
			}
			$out = array();
			foreach ( (array) $units as $key => $value ) {
				if ( Uich_L10n_Unit_Key::is_valid( (string) $key ) && is_scalar( $value ) ) {
					$out[ (string) $key ] = (string) $value;
				}
			}
			return $out;
		}

		/**
		 * A person's value made storable. There is one cleaner for every value
		 * that reaches the units table: the pipeline's
		 * `clean_value()` (sanitise against the source, keep its Twig and
		 * shortcode spans, canonical form, slugs). Without it nothing is stored.
		 *
		 * @param string $key    Unit key.
		 * @param string $value  Proposed value.
		 * @param string $source Canonical source value.
		 * @return string|WP_Error '' when the cleaner refused the value.
		 */
		private static function clean( $key, $value, $source ) {
			if ( ! class_exists( 'Uich_L10n_Pipeline' ) || ! method_exists( 'Uich_L10n_Pipeline', 'clean_value' ) ) {
				return self::missing( __( 'The translation tools are not loaded, so translations cannot be saved right now.', 'uichemy' ) );
			}
			return (string) Uich_L10n_Pipeline::clean_value( $key, $value, $source );
		}

		/**
		 * The writer for a source post.
		 *
		 * @param int $source_id Source post ID.
		 * @return Uich_L10n_Writer|WP_Error
		 */
		public static function writer( $source_id ) {
			$writer = null;
			if ( class_exists( 'Uich_L10n_Pipeline' ) && is_callable( array( 'Uich_L10n_Pipeline', 'writer_for' ) ) ) {
				$writer = Uich_L10n_Pipeline::writer_for( $source_id );
			} else {
				/** This filter is documented in includes/l10n/pipeline/class-uich-l10n-pipeline.php */
				foreach ( (array) apply_filters( 'uichemy/l10n/writers', array() ) as $candidate ) {
					if ( $candidate instanceof Uich_L10n_Writer && $candidate->supports( $source_id ) ) {
						$writer = $candidate;
						break;
					}
				}
			}
			return $writer instanceof Uich_L10n_Writer ? $writer : self::missing( __( 'The translation tools cannot handle this page yet.', 'uichemy' ) );
		}

		/**
		 * Hand an object to the background queue.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code.
		 * @return true|WP_Error
		 */
		public static function enqueue( $type, $id, $lang ) {
			if ( ! class_exists( 'Uich_L10n_Queue' ) ) {
				return self::missing( __( 'The translation queue is not loaded.', 'uichemy' ) );
			}
			if ( ! Uich_L10n_Core::may_start_ai() ) {
				return false; // A person who may not start AI translation: nothing queued, the caller says so.
			}
			if ( is_callable( array( 'Uich_L10n_Queue', 'enqueue' ) ) ) {
				$result = Uich_L10n_Queue::enqueue( $type, (int) $id, $lang );
				if ( false === $result ) {
					return false;
				}
				return is_wp_error( $result ) ? $result : true;
			}
			// hook `uich_l10n_run`, args type, id, lang, group `uich-l10n`, unique.
			$args = array( (string) $type, (int) $id, (string) $lang );
			if ( function_exists( 'as_enqueue_async_action' ) ) {
				as_enqueue_async_action( 'uich_l10n_run', $args, 'uich-l10n', true );
			} elseif ( ! wp_next_scheduled( 'uich_l10n_run', $args ) ) {
				wp_schedule_single_event( time(), 'uich_l10n_run', $args );
			}
			return true;
		}

		/**
		 * Whether a language still has units waiting for the engine.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code.
		 * @return bool
		 */
		private static function has_work( $type, $id, $lang ) {
			foreach ( Uich_L10n_Units::rows( $type, $id, $lang ) as $row ) {
				if ( in_array( $row['state'], array( 'pending', 'stale' ), true ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * A title for an object.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @return string
		 */
		public static function title( $type, $id ) {
			if ( 'option' === $type ) {
				return __( 'Site text', 'uichemy' );
			}
			if ( 'term' === $type ) {
				$term = get_term( (int) $id );
				return $term && ! is_wp_error( $term ) ? $term->name : '';
			}
			$post = get_post( (int) $id );
			if ( ! $post ) {
				return '';
			}
			if ( 'nav_menu_item' === $post->post_type ) {
				$item = wp_setup_nav_menu_item( $post );
				return isset( $item->title ) ? (string) $item->title : '';
			}
			$title = get_the_title( $post );
			return '' === $title ? __( '(no title)', 'uichemy' ) : html_entity_decode( $title, ENT_QUOTES, 'UTF-8' );
		}

		/**
		 * A slug as people read it: a percent-encoded one (e.g. Arabic) decoded. The site
		 * reads slugs through sanitize_title(), which encodes them again.
		 *
		 * @param string $slug Stored slug.
		 * @return string
		 */
		public static function readable_slug( $slug ) {
			$slug = (string) $slug;
			if ( false === strpos( $slug, '%' ) ) {
				return $slug;
			}
			$plain = rawurldecode( $slug );
			return wp_check_invalid_utf8( $plain ) === $plain ? $plain : $slug;
		}

		/**
		 * A readable name for a unit key.
		 *
		 * @param string $key Unit key.
		 * @return string
		 */
		public static function label( $key ) {
			// A per-language change of the page (Uich_L10n_Overrides): what it changes.
			if ( preg_match( '/^ovr:([^:]+):[^@]+@(src|hide|href)$/', (string) $key, $m ) ) {
				if ( 'hide' === $m[2] ) {
					return in_array( $m[1], array( 'img', 'wp-img' ), true ) ? __( 'Image hidden', 'uichemy' ) : __( 'Hidden', 'uichemy' );
				}
				return 'src' === $m[2] ? __( 'Image', 'uichemy' ) : __( 'Link', 'uichemy' );
			}
			$parsed = Uich_L10n_Unit_Key::parse( $key );
			if ( ! $parsed ) {
				return $key;
			}
			$attrs = array(
				'alt'         => __( 'Image description', 'uichemy' ),
				'title'       => __( 'Tooltip', 'uichemy' ),
				'aria-label'  => __( 'Screen reader label', 'uichemy' ),
				'placeholder' => __( 'Placeholder', 'uichemy' ),
				'value'       => __( 'Button text', 'uichemy' ),
			);
			if ( ! empty( $parsed['attr'] ) && isset( $attrs[ $parsed['attr'] ] ) ) {
				return $attrs[ $parsed['attr'] ];
			}
			switch ( $parsed['kind'] ) {
				case 't':
				case 'blk':
				case 'el':
				case 'ba':
					return __( 'Text', 'uichemy' );
				case 'fld':
				case 'lbl':
					if ( class_exists( 'Uich_L10n_Admin_Fields' ) ) {
						$label = Uich_L10n_Admin_Fields::unit_label( $key );
						if ( '' !== $label ) {
							return $label;
						}
					}
					return $key;
				case 'base':
					return class_exists( 'Uich_L10n_Bases' ) ? Uich_L10n_Bases::label( $key ) : $key;
				case 'opt':
					$options = array(
						'blogname'        => __( 'Site title', 'uichemy' ),
						'blogdescription' => __( 'Tagline', 'uichemy' ),
					);
					$name    = isset( $parsed['name'] ) ? (string) $parsed['name'] : '';
					if ( isset( $options[ $name ] ) && empty( $parsed['path'] ) ) {
						return $options[ $name ];
					}
					return trim( ucfirst( str_replace( array( '_', '-' ), ' ', $name ) ) . ( empty( $parsed['path'] ) ? '' : ' › ' . str_replace( '_', ' ', (string) $parsed['path'] ) ) );
			}
			$fields = array(
				'post_title'                           => __( 'Title', 'uichemy' ),
				'post_excerpt'                         => __( 'Short description', 'uichemy' ),
				'post_content'                         => __( 'Content', 'uichemy' ),
				'slug'                                 => __( 'Address (slug)', 'uichemy' ),
				'name'                                 => __( 'Name', 'uichemy' ),
				'description'                          => __( 'Description', 'uichemy' ),
				'meta:_uichemy_seo.title'              => __( 'SEO title', 'uichemy' ),
				'meta:_uichemy_seo.description'        => __( 'SEO description', 'uichemy' ),
				'meta:_uichemy_seo.auto_description'   => __( 'Automatic SEO description', 'uichemy' ),
				'meta:_uichemy_seo.social_title'       => __( 'Sharing title', 'uichemy' ),
				'meta:_uichemy_seo.social_description' => __( 'Sharing description', 'uichemy' ),
				'meta:_purchase_note'                  => __( 'Purchase note', 'uichemy' ),
				'meta:_variation_description'          => __( 'Variation description', 'uichemy' ),
				'meta:_wp_attachment_image_alt'        => __( 'Alt text', 'uichemy' ),
			);
			$name   = substr( $key, 2 );
			// Product attributes: f:meta:_product_attributes.{attr}.label | .v.{option}.
			if ( 'meta' === $parsed['kind'] && '_product_attributes' === (string) $parsed['name'] ) {
				return preg_match( '/\.label$/', (string) $parsed['path'] ) ? __( 'Attribute name', 'uichemy' ) : __( 'Attribute value', 'uichemy' );
			}
			$custom = ! isset( $fields[ $name ] ) && 'meta' === $parsed['kind'] && class_exists( 'Uich_L10n_Meta_Fields' ) ? Uich_L10n_Meta_Fields::label( (string) $parsed['name'] ) : '';
			if ( '' !== $custom ) {
				return $custom; // A custom field: its label.
			}
			return isset( $fields[ $name ] ) ? $fields[ $name ] : $name;
		}

		/**
		 * A WP_Error with a REST status.
		 *
		 * @param string $code    Code.
		 * @param string $message Message.
		 * @param int    $status  HTTP status.
		 * @param array  $data    Extra data.
		 * @return WP_Error
		 */
		public static function error( $code, $message, $status, array $data = array() ) {
			return new WP_Error( $code, $message, array_merge( $data, array( 'status' => (int) $status ) ) );
		}

		/**
		 * A missing pipeline piece.
		 *
		 * @param string $message Message.
		 * @return WP_Error
		 */
		public static function missing( $message ) {
			return self::error( 'uich_l10n_missing', $message, 503 );
		}

		/**
		 * The permission error.
		 *
		 * @return WP_Error
		 */
		private static function forbidden() {
			return self::error( 'rest_forbidden', __( 'You cannot edit this content.', 'uichemy' ), rest_authorization_required_code() );
		}
	}
}
