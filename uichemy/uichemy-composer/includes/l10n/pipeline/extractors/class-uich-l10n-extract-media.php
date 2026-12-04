<?php
/**
 * UiChemy Multilingual: units of an attachment.
 *
 * Attachments are overlay objects (object type `post`, the attachment ID):
 * files and IDs stay shared, only their text is translated, and only while
 * the `media` setting is on (Uich_L10n_Languages::mode_for_post_type()).
 *
 *     f:meta:_wp_attachment_image_alt   alt text
 *     f:post_excerpt                    caption
 *     f:post_title                      title, only when a person gave one: a
 *                                       title WordPress derived from the file
 *                                       name at upload is not text to translate
 *
 * The description (post_content) is not translated. No writer: the front end
 * shows the units over the shared attachment.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Extract_Media' ) ) {

	/**
	 * Attachment extractor.
	 */
	class Uich_L10n_Extract_Media implements Uich_L10n_Extractor {

		/**
		 * Alt text meta key.
		 */
		const ALT = '_wp_attachment_image_alt';

		/**
		 * Put this extractor first (filter `uichemy/l10n/extractors`).
		 *
		 * @param array $list Extractors.
		 * @return array
		 */
		public static function prepend( $list ) {
			$list = (array) $list;
			foreach ( $list as $extractor ) {
				if ( $extractor instanceof self ) {
					return $list;
				}
			}
			array_unshift( $list, new self() );
			return $list;
		}

		/**
		 * {@inheritDoc}
		 *
		 * @param string $type Object type: post | term | option.
		 * @param int    $id   Object ID (0 for options).
		 */
		public function supports( $type, $id ) {
			return 'post' === $type
				&& Uich_L10n_Languages::MEDIA_TYPE === get_post_type( (int) $id )
				&& 'overlay' === Uich_L10n_Languages::mode_for_post_type( Uich_L10n_Languages::MEDIA_TYPE );
		}

		/**
		 * {@inheritDoc}
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 */
		public function extract( $type, $id ) {
			$post = get_post( (int) $id );
			if ( ! $post || Uich_L10n_Languages::MEDIA_TYPE !== $post->post_type ) {
				return new WP_Error( 'uich_l10n_no_post', __( 'Post not found.', 'uichemy' ) );
			}
			$out = array();
			$add = function ( $key, $value ) use ( &$out ) {
				if ( is_string( $value ) && '' !== trim( $value ) ) {
					$out[ $key ] = $value;
				}
			};
			$add( Uich_L10n_Unit_Key::meta( self::ALT ), get_post_meta( $post->ID, self::ALT, true ) );
			$add( 'f:post_excerpt', $post->post_excerpt );
			if ( ! self::derived_title( $post ) ) {
				$add( 'f:post_title', $post->post_title );
			}
			return $out;
		}

		/**
		 * Whether an attachment's title is the one WordPress gave it from the
		 * file name at upload (media_handle_upload(): the name without its
		 * extension; media_handle_sideload(): the stored file's base name), so
		 * it is not text a person wrote. The stored file may carry a `-scaled`
		 * or `-{n}` suffix the uploaded name did not have.
		 *
		 * @param WP_Post $post Attachment.
		 * @return bool
		 */
		public static function derived_title( $post ) {
			$title = trim( (string) $post->post_title );
			if ( '' === $title ) {
				return true;
			}
			$names = array();
			$files = array( (string) get_post_meta( $post->ID, '_wp_attached_file', true ) );
			$meta  = wp_get_attachment_metadata( $post->ID );
			if ( is_array( $meta ) && ! empty( $meta['original_image'] ) ) {
				$files[] = (string) $meta['original_image'];
			}
			if ( '' !== (string) $post->guid ) {
				$files[] = (string) wp_parse_url( (string) $post->guid, PHP_URL_PATH );
			}
			foreach ( $files as $file ) {
				if ( '' === $file ) {
					continue;
				}
				$base    = (string) preg_replace( '/\.[^.\/]+$/', '', wp_basename( $file ) );
				$names[] = $base;
				$base    = (string) preg_replace( '/-scaled$/', '', $base );
				$names[] = $base;
				$names[] = (string) preg_replace( '/-\d+$/', '', $base );
			}
			foreach ( array_unique( $names ) as $name ) {
				if ( '' !== $name && ( $title === $name || sanitize_text_field( $name ) === $title || sanitize_text_field( urldecode( $name ) ) === $title ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Attachments that have an alt text or a caption, by ID (scan, "Translate
		 * site", `wp uichemy l10n translate --all`): one page.
		 *
		 * @param int $after Last ID seen.
		 * @param int $limit Page size.
		 * @return int[]
		 */
		public static function ids( $after = 0, $limit = 200 ) {
			global $wpdb;
			if ( 'overlay' !== Uich_L10n_Languages::mode_for_post_type( Uich_L10n_Languages::MEDIA_TYPE ) ) {
				return array();
			}
			$sql = "SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = 'attachment' AND p.ID > %d AND ( p.post_excerpt <> '' OR EXISTS ( SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s AND m.meta_value <> '' ) ) ORDER BY p.ID LIMIT %d";
			return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, (int) $after, self::ALT, max( 1, (int) $limit ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
		}
	}
}
