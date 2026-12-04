<?php
/**
 * UiChemy Multilingual: Bricks templates on the site.
 *
 * A Bricks template (header, footer, section, single…) is one post for every language
 * (an overlay type, Uich_L10n_Languages::overlay_post_types()): the text of its UiChemy
 * Composer sections is translated on the template itself. Bricks' own elements are not
 * translated.
 *
 * Where a page shows a template, its Composer sections must read the template's units, not
 * the page's. A Composer section learns which template is rendering from
 * UiChemy_I18n_Strings::current_template() (the `uichemy/l10n/render_dom` action passes it
 * on, Uich_L10n_Overlay_Templates::section_units()). This class tells it, around Bricks'
 * own renders:
 *   - a template a page embeds (the Template element, the [bricks_template] shortcode):
 *     `pre_do_shortcode_tag` names it, the render that follows takes it;
 *   - the header, the footer and a content template that applies to the page:
 *     `bricks/frontend/before_render_data` with the area's active template.
 * Every render this class entered is left at `bricks/frontend/after_render_data`.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Bricks' ) ) {

	/**
	 * Which Bricks template is rendering, for the Composer sections in it.
	 */
	class Uich_L10n_Bricks {

		/**
		 * The template the next Bricks render belongs to (a [bricks_template] shortcode).
		 *
		 * @var int
		 */
		private static $next = 0;

		/**
		 * One entry per Bricks render: whether it entered a template.
		 *
		 * @var bool[]
		 */
		private static $stack = array();

		/**
		 * Hook in. Bricks is a theme, loaded after plugins: whether it runs is asked in the
		 * callbacks (its hooks never fire without it; the shortcode check is one comparison).
		 *
		 * @return void
		 */
		public static function init() {
			add_filter( 'pre_do_shortcode_tag', array( __CLASS__, 'shortcode' ), 10, 3 );
			add_action( 'bricks/frontend/before_render_data', array( __CLASS__, 'before' ), 10, 2 );
			add_action( 'bricks/frontend/after_render_data', array( __CLASS__, 'after' ), 10, 2 );
		}

		/**
		 * `pre_do_shortcode_tag`: a [bricks_template id=…] about to render (left untouched).
		 *
		 * @param mixed  $out  Short-circuit value.
		 * @param string $tag  Shortcode.
		 * @param mixed  $attr Attributes.
		 * @return mixed
		 */
		public static function shortcode( $out, $tag, $attr = array() ) {
			if ( 'bricks_template' === $tag && is_array( $attr ) && ! empty( $attr['id'] ) ) {
				self::$next = self::template( (int) $attr['id'] );
			}
			return $out;
		}

		/**
		 * `bricks/frontend/before_render_data`: a Bricks render starts.
		 *
		 * @param array  $elements Elements.
		 * @param string $area     header | content | footer.
		 * @return void
		 */
		public static function before( $elements = array(), $area = 'content' ) {
			if ( ! class_exists( 'UiChemy_I18n_Strings' ) ) {
				self::$stack[] = false;
				return;
			}
			$id         = self::$next ? self::$next : self::active( (string) $area );
			self::$next = 0;
			if ( $id > 0 ) {
				UiChemy_I18n_Strings::enter( $id );
			}
			self::$stack[] = $id > 0;
		}

		/**
		 * `bricks/frontend/after_render_data`: the render ends.
		 *
		 * @return void
		 */
		public static function after() {
			if ( array_pop( self::$stack ) ) {
				UiChemy_I18n_Strings::leave();
			}
		}

		/**
		 * The Bricks template active in an area (header, footer, or a content template that
		 * applies to this page), or 0: a page's own Bricks content is the page's, not a template.
		 *
		 * @param string $area Area.
		 * @return int
		 */
		private static function active( $area ) {
			if ( ! class_exists( '\Bricks\Database' ) || ! isset( \Bricks\Database::$active_templates ) || ! is_array( \Bricks\Database::$active_templates ) ) {
				return 0;
			}
			$id = isset( \Bricks\Database::$active_templates[ $area ] ) ? (int) \Bricks\Database::$active_templates[ $area ] : 0;
			return self::template( $id );
		}

		/**
		 * The ID when it is a Bricks template translated here, else 0.
		 *
		 * @param int $id Post ID.
		 * @return int
		 */
		private static function template( $id ) {
			$id = (int) $id;
			if ( $id <= 0 || Uich_L10n_Languages::BRICKS_TEMPLATE !== get_post_type( $id ) ) {
				return 0;
			}
			return in_array( Uich_L10n_Languages::BRICKS_TEMPLATE, Uich_L10n_Languages::overlay_post_types(), true ) ? $id : 0;
		}

		/**
		 * Test seam: forget the render state.
		 *
		 * @return void
		 */
		public static function reset() {
			self::$next  = 0;
			self::$stack = array();
		}
	}
}
