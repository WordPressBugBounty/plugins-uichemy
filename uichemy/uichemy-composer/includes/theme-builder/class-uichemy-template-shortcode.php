<?php
/**
 * UiChemy_Template_Shortcode — render a Theme Builder template anywhere.
 *
 * `[uichemy_template id="123"]` drops a template into any post, widget or
 * builder that runs shortcodes. Theme Builder templates otherwise only appear
 * where their own location + display conditions put them; this is the escape
 * hatch for "I want this exact section here".
 *
 * @package UiChemy
 * @subpackage UiChemy/theme-builder
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'UiChemy_Template_Shortcode' ) ) {

	/**
	 * The `[uichemy_template]` shortcode.
	 */
	class UiChemy_Template_Shortcode {

		/**
		 * The shortcode tag.
		 *
		 * ONE-WAY DOOR. The moment a user pastes this into a post it becomes part
		 * of their content, so renaming it later leaves that content rendering the
		 * literal text instead of the template — the same trap the Elementor widget
		 * slug carries. It mirrors the CPT name (`uichemy_template`) deliberately,
		 * so there is one obvious spelling rather than a second vocabulary.
		 */
		const TAG = 'uichemy_template';

		/**
		 * Templates currently being rendered, by ID.
		 *
		 * A template that contains its own shortcode — or two that contain each
		 * other — would recurse until the request dies. Tracking the open renders
		 * turns that into a silently skipped embed.
		 *
		 * @var array<int,bool>
		 */
		private static $rendering = array();

		/**
		 * @return void
		 */
		public static function init() {
			add_shortcode( self::TAG, array( __CLASS__, 'render' ) );
		}

		/**
		 * The shortcode string for a template, so PHP stays the only place that
		 * knows how the tag is spelled (the dashboard copies this verbatim).
		 *
		 * @param int $id Template post ID.
		 * @return string
		 */
		public static function for_id( $id ) {
			return sprintf( '[%s id="%d"]', self::TAG, (int) $id );
		}

		/**
		 * Render the referenced template.
		 *
		 * @param array|string $atts Shortcode attributes.
		 * @return string Rendered HTML, or '' when there is nothing to show.
		 */
		public static function render( $atts ) {
			$atts = shortcode_atts( array( 'id' => 0 ), $atts, self::TAG );
			$id   = absint( $atts['id'] );

			if ( ! $id || ! class_exists( 'UiChemy_Template_Store' ) || ! UiChemy_Template_Store::is_template( $id ) ) {
				return '';
			}

			// A draft or private template is not public content: show it only to
			// someone who could open it in the editor anyway.
			if ( 'publish' !== get_post_status( $id ) && ! current_user_can( 'edit_post', $id ) ) {
				return '';
			}

			if ( ! self::embed_allowed( $id ) ) {
				return '';
			}

			if ( isset( self::$rendering[ $id ] ) ) {
				return '';
			}

			self::$rendering[ $id ] = true;
			try {
				// Elementor's own CSS is inlined by get_render_html_for(), but its
				// base frontend styles (and the block library, for a
				// Gutenberg-authored template) still have to be on the page.
				// The base styles of THIS template's builder - enqueue_elementor_styles()
				// reads the template the current request resolved, not the one embedded.
				UiChemy_Template_Render::enqueue_styles_for( array( $id ) );
				return UiChemy_Template_Render::get_render_html_for( $id );
			} finally {
				unset( self::$rendering[ $id ] );
			}
		}

		/**
		 * May this template be embedded here?
		 *
		 * An active template is already on the site, so any shortcode may show it.
		 * An inactive one is shown where someone who can build templates put it:
		 * in content whose author can edit the template or may publish unfiltered
		 * HTML, or in places outside post
		 * content (widgets, theme and builder areas). Inside the content of an
		 * author who cannot edit templates it shows only to people who can.
		 *
		 * @param int $id Template post ID.
		 * @return bool
		 */
		private static function embed_allowed( $id ) {
			if ( 'active' === get_post_meta( $id, UiChemy_Template_CPT::META_STATUS, true ) ) {
				return true;
			}
			if ( current_user_can( 'edit_post', $id ) ) {
				return true;
			}
			// Markup written by someone who may not publish code (an untrusted dynamic
			// template) cannot pull in an inactive template.
			if ( class_exists( 'Uich_Dynamic' ) && Uich_Dynamic::is_untrusted() ) {
				return false;
			}
			$host = doing_filter( 'the_content' ) ? get_post() : null;
			if ( ! $host instanceof WP_Post ) {
				// Outside post content counts as a site area only on a normal page view.
				// A REST or AJAX render carries markup sent by the caller, who already
				// failed the edit check above.
				return ! ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || wp_doing_ajax() );
			}
			$author = (int) $host->post_author;
			return $author > 0 && ( user_can( $author, 'edit_post', $id ) || user_can( $author, 'unfiltered_html' ) );
		}
	}
}
