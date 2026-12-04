<?php
/**
 * UiChemy Multilingual: shared helpers for editing a translation from the front end.
 *
 * The on-page translation editor (`?uich-edit=1`: toolbar menu, markers, popup, its script,
 * style and save route) was removed; translations are edited in the UiChemy front-end editor.
 * What remains is used by the page tools (Uich_L10n_Live_Tools), the editor language layer
 * (Uich_L10n_Editor_Lang), the overrides and the safety net:
 *
 *   - resolve() / resolve_error() / permission(): may the current user edit the translation of
 *     an object (post, term, site texts, strings), with the reason when not;
 *   - sources(): an object's current source units (the pipeline's extractor, default language);
 *   - with_uses() / uses(): how many other units translation memory changes with a save;
 *   - active(): always false (kept for callers that still ask whether the editor is on).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Live_Edit' ) ) {

	/**
	 * Front-end translation helpers: permissions, source units, translation-memory counts.
	 */
	class Uich_L10n_Live_Edit {

		/**
		 * Memo: "type:id" => resolved { type, id } or false (cannot edit).
		 *
		 * @var array<string,array|false>
		 */
		private static $can = array();

		/**
		 * Hook in. Nothing to hook since the on-page editor was removed; kept for the loader.
		 *
		 * @return void
		 */
		public static function init() {}

		/**
		 * Always false: the on-page translation editor was removed.
		 *
		 * @return bool
		 */
		public static function active() {
			return false;
		}

		/**
		 * The current source text of an object's units (the pipeline's extractor, run in the default
		 * language so overlays cannot answer translated text). [] when the extractor is missing.
		 *
		 * @param array $obj { type, id }.
		 * @return array<string,string>
		 */
		public static function sources( array $obj ) {
			if ( 'string' === $obj['type'] || ! is_callable( array( 'Uich_L10n_Pipeline', 'extract' ) ) ) {
				return array();
			}
			Uich_L10n_Context::push( Uich_L10n_Languages::default_code() );
			try {
				$units = Uich_L10n_Pipeline::extract( $obj['type'], (int) $obj['id'] );
			} finally {
				Uich_L10n_Context::pop(); // push() always stacks, so pop() always pairs.
			}
			return is_array( $units ) ? array_map( 'strval', $units ) : array();
		}

		/**
		 * Replace each unit's { h, a } by `n`: how many OTHER units of this language translation
		 * memory will change when this one is saved (0 when "Learn from my edits" is off). One query.
		 * `h` is the unit's source hash, `a` whether translation memory may change the unit itself.
		 *
		 * @param array  $objects "type:id" => { title, units }.
		 * @param string $lang    Language code.
		 * @return array
		 */
		public static function with_uses( array $objects, $lang ) {
			$learn  = ! class_exists( 'Uich_L10n_Style' ) || Uich_L10n_Style::learn();
			$hashes = array();
			if ( $learn ) {
				foreach ( $objects as $entry ) {
					foreach ( $entry['units'] as $unit ) {
						if ( isset( $unit['h'] ) && '' !== $unit['h'] ) {
							$hashes[ $unit['h'] ] = true;
						}
					}
				}
			}
			$counts = $hashes ? self::uses( $lang, array_keys( $hashes ) ) : array();
			foreach ( $objects as $ref => $entry ) {
				foreach ( $entry['units'] as $key => $unit ) {
					$n = isset( $unit['h'], $counts[ $unit['h'] ] ) ? (int) $counts[ $unit['h'] ] - ( empty( $unit['a'] ) ? 0 : 1 ) : 0;
					unset( $unit['h'], $unit['a'] );
					$unit['n']                                 = max( 0, $n );
					$objects[ $ref ]['units'][ (string) $key ] = $unit;
				}
			}
			return $objects;
		}

		/**
		 * Units of a language that translation memory may change, per source hash (capped like
		 * Uich_L10n_Units::adopt()). Uses `Uich_L10n_Units::uses()` when core has it.
		 *
		 * @param string   $lang   Language code.
		 * @param string[] $hashes Source hashes.
		 * @return array<string,int>
		 */
		public static function uses( $lang, array $hashes ) {
			if ( is_callable( array( 'Uich_L10n_Units', 'uses' ) ) ) {
				return (array) call_user_func( array( 'Uich_L10n_Units', 'uses' ), $lang, $hashes );
			}
			global $wpdb;
			$hashes = array_values( array_unique( array_filter( array_map( 'strval', $hashes ) ) ) );
			$out    = array();
			$table  = Uich_L10n_Schema::units_table();
			foreach ( array_chunk( $hashes, 500 ) as $chunk ) {
				$in   = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
				$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"SELECT source_hash, COUNT(*) AS n FROM {$table} WHERE lang = %s AND source_hash IN ({$in}) AND ( state IN ('pending','machine') OR ( state = 'reviewed' AND engine = %s ) ) GROUP BY source_hash", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						array_merge( array( (string) $lang ), $chunk, array( Uich_L10n_Units::ENGINE_MEMORY ) )
					),
					ARRAY_A
				);
				foreach ( (array) $rows as $row ) {
					$out[ (string) $row['source_hash'] ] = min( (int) $row['n'], Uich_L10n_Units::ADOPT_MAX );
				}
			}
			return $out;
		}

		/**
		 * REST permission callback (the page tools' routes): signed in (cookie + nonce), and allowed
		 * to edit the translation of the request's `type` / `id`.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return true|WP_Error
		 */
		public static function permission( $request ) {
			if ( ! is_user_logged_in() ) {
				return new WP_Error( 'rest_forbidden', __( 'Sign in to edit translations.', 'uichemy' ), array( 'status' => 401 ) );
			}
			$obj = self::resolve_error( (string) $request['type'], (int) $request['id'] );
			return is_wp_error( $obj ) ? $obj : true;
		}

		/**
		 * Resolve an object for the current user: { type, id }, or false.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @return array|false
		 */
		public static function resolve( $type, $id ) {
			$ref = $type . ':' . (int) $id;
			if ( ! array_key_exists( $ref, self::$can ) ) {
				$obj               = self::resolve_error( (string) $type, (int) $id );
				self::$can[ $ref ] = is_wp_error( $obj ) ? false : $obj;
			}
			return self::$can[ $ref ];
		}

		/**
		 * Resolve an object for the current user, with the reason when it cannot be edited.
		 *
		 * @param string $type Object type: post | term | option | string.
		 * @param int    $id   Object ID.
		 * @return array|WP_Error { type, id }
		 */
		public static function resolve_error( $type, $id ) {
			if ( 'string' === $type || 'option' === $type ) {
				if ( 0 !== (int) $id ) {
					return new WP_Error( 'uich_l10n_not_found', __( 'Site text uses ID 0.', 'uichemy' ), array( 'status' => 404 ) );
				}
				if ( ! current_user_can( 'manage_options' ) ) {
					return self::forbidden();
				}
				return array(
					'type' => $type,
					'id'   => 0,
				);
			}
			if ( class_exists( 'Uich_L10n_Admin_Objects' ) ) {
				$obj = Uich_L10n_Admin_Objects::resolve( $type, (int) $id );
				if ( is_wp_error( $obj ) ) {
					$data = $obj->get_error_data();
					if ( ! is_array( $data ) || empty( $data['status'] ) ) {
						$obj->add_data( array( 'status' => 403 ) );
					}
					return $obj;
				}
				return array(
					'type' => (string) $obj['type'],
					'id'   => (int) $obj['id'],
				);
			}
			// The admin lane is missing: the same rule, read here.
			if ( 'term' === $type ) {
				$term = get_term( (int) $id );
				if ( ! $term instanceof WP_Term ) {
					return new WP_Error( 'uich_l10n_not_found', __( 'Term not found.', 'uichemy' ), array( 'status' => 404 ) );
				}
				return current_user_can( 'edit_term', (int) $id ) ? array(
					'type' => 'term',
					'id'   => (int) $id,
				) : self::forbidden();
			}
			$source = (int) $id; // One post for every language.
			if ( ! get_post( $source ) ) {
				return new WP_Error( 'uich_l10n_not_found', __( 'Page not found.', 'uichemy' ), array( 'status' => 404 ) );
			}
			return Uich_L10n_Human::user_can_translate_post( get_current_user_id(), $source ) ? array( // A template: edit_others_posts.
				'type' => 'post',
				'id'   => (int) $source,
			) : self::forbidden();
		}

		/**
		 * Test seam: forget the per-request permission memo.
		 *
		 * @return void
		 */
		public static function reset() {
			self::$can = array();
		}

		/**
		 * A 403.
		 *
		 * @return WP_Error
		 */
		private static function forbidden() {
			return new WP_Error( 'rest_forbidden', __( 'You cannot edit the translation of this text.', 'uichemy' ), array( 'status' => 403 ) );
		}
	}
}
