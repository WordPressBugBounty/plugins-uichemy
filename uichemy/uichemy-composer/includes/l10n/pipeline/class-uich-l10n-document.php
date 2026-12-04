<?php
/**
 * UiChemy Multilingual: where a post's Composer text lives.
 *
 * The one answer, for the whole module, to "which builder owns this post and
 * what are its Composer sections". Extraction, key minting, pruning, the
 * template overlay's Twig sources and the per-language overrides all read a
 * post's sections through here, so the side that writes units and the side
 * that renders them can never disagree about the key scheme again.
 *
 * Two kinds of owner:
 *   - a registered builder driver (the page builders' and the block editor's
 *     Composer element), read through its load_sections();
 *   - a UiChemy Composer builder document (`_uichemy_cb_enabled` = 1: Theme
 *     Builder templates made in the Composer editor, Composer builder pages).
 *     It has no driver. It renders as ONE section whose uid is the one
 *     Uich_CB_Content::to_editor_sections() gives (`uich-cb-page`); its texts
 *     are units `t:{hash}[@attr]` like every other Composer section's
 *     (Uich_L10n_Section_Units). Its post_content is only a rendered
 *     mirror (as for the page-builder drivers), never read for units.
 *
 * Read-only.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Document' ) ) {

	/**
	 * Section reader for every Composer owner of a post.
	 */
	class Uich_L10n_Document {

		/**
		 * Builder slug the module uses for a UiChemy Composer builder document.
		 * Never registered in UiChemy_Builder_Registry (the document has no driver).
		 */
		const CB = 'uich-cb';

		/**
		 * The section uid a builder document renders as (Uich_CB_Content::PAGE_SECTION_ID),
		 * when the builder is not loaded.
		 */
		const CB_UID = 'uich-cb-page';

		/**
		 * The meta key the builder document is stored in.
		 */
		const CB_META = '_uichemy_content';

		/**
		 * Whether a post is a UiChemy Composer builder document that renders: the
		 * builder owns it and its document has content (the front end then prints
		 * the document instead of post_content, Uich_CB_Render::maybe_render()).
		 *
		 * @param int $post_id Post ID.
		 * @return bool
		 */
		public static function is_cb( $post_id ) {
			$post_id = (int) $post_id;
			if ( $post_id <= 0 || ! class_exists( 'Uich_CB_Content' ) || ! Uich_CB_Content::is_enabled( $post_id ) ) {
				return false;
			}
			return '' !== implode( '', Uich_CB_Content::get_cb_content_fields( $post_id ) );
		}

		/**
		 * The uid of a builder document's one section, as the renderer names it.
		 *
		 * @return string
		 */
		public static function cb_uid() {
			return defined( 'Uich_CB_Content::PAGE_SECTION_ID' ) ? (string) Uich_CB_Content::PAGE_SECTION_ID : self::CB_UID;
		}

		/**
		 * Which builder owns a post's content: self::CB for a builder document, a
		 * registered driver's slug, or '' for plain block / classic posts.
		 *
		 * @param int $post_id Post ID.
		 * @return string
		 */
		public static function builder( $post_id ) {
			if ( self::is_cb( $post_id ) ) {
				return self::CB;
			}
			return class_exists( 'UiChemy_Builder_Registry' ) ? (string) UiChemy_Builder_Registry::detect_post_builder( (int) $post_id ) : '';
		}

		/**
		 * Whether the sections of this builder can be read now (its driver is
		 * registered, or the Composer builder is loaded). Units of a builder that
		 * cannot be read are never pruned.
		 *
		 * @param string $builder Builder slug.
		 * @return bool
		 */
		public static function readable( $builder ) {
			if ( self::CB === $builder ) {
				return class_exists( 'Uich_CB_Content' );
			}
			return '' !== (string) $builder && class_exists( 'UiChemy_Builder_Registry' ) && (bool) UiChemy_Builder_Registry::get( (string) $builder );
		}

		/**
		 * The areas a builder keeps.
		 *
		 * @param string $builder Builder slug.
		 * @return string[]
		 */
		public static function areas( $builder ) {
			return ( 'bricks' === $builder && class_exists( 'UiChemy_Section' ) ) ? UiChemy_Section::AREAS : array( 'content' );
		}

		/**
		 * Every Composer section with HTML, in every area, as { uid, area, settings }.
		 *
		 * @param int    $post_id Post ID.
		 * @param string $builder Builder slug (self::builder()).
		 * @return array[]
		 */
		public static function sections( $post_id, $builder ) {
			$post_id = (int) $post_id;
			if ( self::CB === $builder ) {
				// The shared reader of a document as its one section (the SEO module uses it too).
				$section = class_exists( 'Uich_CB_Content' ) ? Uich_CB_Content::page_section( $post_id ) : null;
				if ( ! $section || '' === trim( $section['settings']['raw_html'] ) ) {
					return array();
				}
				$section['area'] = 'content';
				return array( $section );
			}
			$out    = array();
			$driver = '' !== $builder && class_exists( 'UiChemy_Builder_Registry' ) ? UiChemy_Builder_Registry::get( $builder ) : null;
			if ( ! $driver ) {
				return $out;
			}
			foreach ( self::areas( $builder ) as $area ) {
				$sections = $driver->load_sections( $post_id, $area );
				if ( is_wp_error( $sections ) ) {
					continue;
				}
				foreach ( (array) $sections as $section ) {
					if ( ! empty( $section['uid'] ) && isset( $section['settings']['raw_html'] ) && is_string( $section['settings']['raw_html'] ) ) {
						$section['area'] = $area;
						$out[]           = $section;
					}
				}
			}
			return $out;
		}

		/**
		 * The raw_html of each section of a post, by uid (pre-Twig sources).
		 *
		 * @param int $post_id Post ID.
		 * @return array<string,string>
		 */
		public static function html_by_uid( $post_id ) {
			$out = array();
			foreach ( self::sections( (int) $post_id, self::builder( (int) $post_id ) ) as $section ) {
				$out[ (string) $section['uid'] ] = (string) $section['settings']['raw_html'];
			}
			return $out;
		}

	}
}
