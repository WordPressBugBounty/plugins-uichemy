<?php
/**
 * UiChemy Multilingual: the JavaScript UiChemy prints, in the request language.
 *
 * Uich_L10n_Js reads which strings of the code are texts; this class gives
 * each printed piece of code the translations of the object it belongs to:
 *   - a Composer section's own code (`raw_js`) and the scripts inside its
 *     markup: the section's object (the page, or the template it renders in),
 *     remembered when the section's markup renders (`uichemy/l10n/render_dom`),
 *     through the filters `uichemy/l10n/section_js` and
 *     `uichemy/l10n/section_script_html` every print path calls;
 *   - page and site code (`uichemy_custom_code_output`): its words, and the
 *     texts of the code's scripts; site code from the options object, page
 *     code from the page shown and the sections of this request.
 *
 * Visitors only, in a secondary language: an editor, a REST request or the
 * live editor always gets the code as it is stored.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Js_Front' ) ) {

	/**
	 * JavaScript in the request language.
	 */
	class Uich_L10n_Js_Front {

		/**
		 * Section uid => its object's `t:` translations, this request.
		 *
		 * @var array<string,array<string,string>>
		 */
		private static $by_uid = array();

		/**
		 * Every section translation met this request (`t:` key => value).
		 *
		 * @var array<string,string>
		 */
		private static $seen = array();

		/**
		 * Code was printed changed this request (the page is marked for the soft switch).
		 *
		 * @var bool
		 */
		private static $changed = false;

		/**
		 * Hook in.
		 *
		 * @return void
		 */
		public static function init() {
			add_action( 'uichemy/l10n/render_dom', array( __CLASS__, 'remember' ), 5, 3 );
			add_filter( 'uichemy/l10n/section_js', array( __CLASS__, 'section_js' ), 10, 3 );
			add_filter( 'uichemy/l10n/section_script_html', array( __CLASS__, 'section_script_html' ), 10, 2 );
			add_filter( 'uichemy_custom_code_output', array( __CLASS__, 'custom_code' ), 20, 3 );
			add_action( 'wp_footer', array( __CLASS__, 'mark' ), PHP_INT_MAX );
		}

		/**
		 * `wp_footer` (last): a page whose code was printed in its language says so, so the soft
		 * language switch (assets/l10n/switcher.js) loads the other language normally: code
		 * that already ran cannot run again in the new language.
		 *
		 * @return void
		 */
		public static function mark() {
			if ( self::$changed ) {
				echo '<template id="uich-l10n-code"></template>';
			}
		}

		/**
		 * Note when code came out changed.
		 *
		 * @param string $before Code in.
		 * @param string $after  Code out.
		 * @return string $after
		 */
		private static function note( $before, $after ) {
			if ( $after !== $before ) {
				self::$changed = true;
			}
			return $after;
		}

		/**
		 * The language code is printed in: '' for the default language or an editor.
		 *
		 * @return string
		 */
		private static function lang() {
			if ( ! class_exists( 'Uich_L10n_Overlays' ) || ! class_exists( 'Uich_L10n_Js' ) ) {
				return '';
			}
			$lang = (string) Uich_L10n_Overlays::lang();
			if ( '' === $lang || is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
				return '';
			}
			if ( class_exists( 'Uich_L10n_Live_Edit' ) && Uich_L10n_Live_Edit::active() ) {
				return ''; // The live editor edits the code as stored.
			}
			return $lang;
		}

		/**
		 * `uichemy/l10n/render_dom` (5): remember the translations of a section's object.
		 *
		 * @param mixed  $dom         Section DOM (unused).
		 * @param string $uid         Section uid.
		 * @param int    $template_id Template rendering now.
		 * @return void
		 */
		public static function remember( $dom, $uid, $template_id = 0 ) {
			$lang = self::lang();
			if ( '' === $lang || '' === (string) $uid || ! class_exists( 'Uich_L10n_Overlay_Templates' ) ) {
				return;
			}
			list( , $units ) = Uich_L10n_Overlay_Templates::section_units( (string) $uid, (int) $template_id, $lang );
			$units           = self::texts_only( (array) $units );
			self::$by_uid[ (string) $uid ] = $units;
			self::$seen                    = $units + self::$seen;
		}

		/**
		 * `uichemy/l10n/section_js`: a section's own code in the request language.
		 *
		 * @param string $js        Code.
		 * @param string $uid       Section uid.
		 * @param int    $object_id Document holding the section, for code printed before the section
		 *                          renders (head placement): its translations then, a header template's too.
		 * @return string
		 */
		public static function section_js( $js, $uid = '', $object_id = 0 ) {
			$lang = self::lang();
			if ( ! is_string( $js ) || '' === trim( $js ) || '' === $lang ) {
				return $js;
			}
			if ( (int) $object_id > 0 && '' !== (string) $uid && ! isset( self::$by_uid[ (string) $uid ] ) && class_exists( 'Uich_L10n_Overlay_Templates' ) ) {
				list( , $units )               = Uich_L10n_Overlay_Templates::section_units( (string) $uid, (int) $object_id, $lang );
				self::$by_uid[ (string) $uid ] = self::texts_only( (array) $units );
			}
			return self::note( $js, Uich_L10n_Js::apply( $js, self::values( (string) $uid ) ) );
		}

		/**
		 * `uichemy/l10n/section_script_html`: markup holding a section's inline scripts.
		 *
		 * @param string $html Markup (`<script>…</script>`).
		 * @param string $uid  Section uid.
		 * @return string
		 */
		public static function section_script_html( $html, $uid = '' ) {
			if ( ! is_string( $html ) || false === stripos( $html, '<script' ) || '' === self::lang() ) {
				return $html;
			}
			return self::note( $html, Uich_L10n_Js::apply_in_html( $html, self::values( (string) $uid ) ) );
		}

		/**
		 * `uichemy_custom_code_output`: site and page code in the request language (its words
		 * and the texts of its scripts).
		 *
		 * @param string $code     Code.
		 * @param string $scope    site | page.
		 * @param string $location head | body_end.
		 * @return string
		 */
		public static function custom_code( $code, $scope = 'page', $location = '' ) {
			$lang = self::lang();
			if ( ! is_string( $code ) || '' === trim( $code ) || '' === $lang ) {
				return $code;
			}
			$values = 'site' === $scope ? self::option_values( $lang ) : self::values( '' );
			if ( ! $values ) {
				return $code;
			}
			$out = $code;
			if ( 'body_end' === $location && class_exists( 'Uich_L10n_Section_Units' ) && preg_match( '/<(?!script|style|link|meta)[a-z]/i', $code ) ) {
				$done = Uich_L10n_Section_Units::apply( $out, $values );
				$out  = is_string( $done ) && '' !== $done ? $done : $out;
			}
			$done = Uich_L10n_Js::apply_in_html( $out, $values );
			if ( $done !== $out ) {
				self::$changed = true; // Only the scripts count: words of the markup a soft switch updates.
			}
			return $done;
		}

		/**
		 * The translations for a section's code: its object's; for code with no known
		 * section, every translation of this request (the page shown, the sections met).
		 *
		 * @param string $uid Section uid ('' when unknown).
		 * @return array<string,string>
		 */
		public static function values( $uid ) {
			if ( '' !== (string) $uid && isset( self::$by_uid[ (string) $uid ] ) ) {
				return self::$by_uid[ (string) $uid ] + self::page_values();
			}
			return self::$seen + self::page_values();
		}

		/**
		 * The page shown's `t:` translations, and the site's (options object).
		 *
		 * @return array<string,string>
		 */
		private static function page_values() {
			$lang = self::lang();
			if ( '' === $lang ) {
				return array();
			}
			$out = array();
			$id  = is_singular() ? (int) get_queried_object_id() : 0;
			if ( $id <= 0 && function_exists( 'is_shop' ) && is_shop() && function_exists( 'wc_get_page_id' ) ) {
				$id = (int) wc_get_page_id( 'shop' );
			}
			if ( $id > 0 && class_exists( 'Uich_L10n_Overlay_Posts' ) ) {
				$out = self::texts_only( Uich_L10n_Overlay_Posts::values( $id, $lang ) );
			}
			return $out + self::option_values( $lang );
		}

		/**
		 * The options object's `t:` translations (site code texts).
		 *
		 * @param string $lang Language code.
		 * @return array<string,string>
		 */
		private static function option_values( $lang ) {
			return class_exists( 'Uich_L10n_Units' ) ? self::texts_only( Uich_L10n_Units::values( 'option', 0, (string) $lang ) ) : array();
		}

		/**
		 * Only the text translations (`t:{hash}` and `t:{hash}~{ctx}`) of a set of values.
		 *
		 * @param array $values Key => value.
		 * @return array<string,string>
		 */
		private static function texts_only( array $values ) {
			$out = array();
			foreach ( $values as $key => $value ) {
				if ( 0 === strpos( (string) $key, 't:' ) && false === strpos( (string) $key, '@' ) && is_string( $value ) ) {
					$out[ (string) $key ] = $value;
				}
			}
			return $out;
		}

		/**
		 * Test seam.
		 *
		 * @return void
		 */
		public static function reset() {
			self::$by_uid = array();
			self::$seen   = array();
			self::$changed = false;
		}
	}
}
