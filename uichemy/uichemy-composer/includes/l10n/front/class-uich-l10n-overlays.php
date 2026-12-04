<?php
/**
 * UiChemy Multilingual: registers the overlays.
 *
 * An overlay shows stored units on one object at render time (terms, menu
 * items, options, theme-builder templates, SEO fields, attachment text, post
 * type / taxonomy / choice labels; the Woo lane adds
 * products through `uichemy/l10n/overlays`). Overlays are registered only once
 * the request is in a secondary language, so the default language pays
 * nothing: after every lane's init() (`uichemy/l10n/loaded`, so lanes' option
 * and post type filters are in place), or later when a push() switches the
 * language (an email sent from wp-admin). Each overlay reads the language at
 * call time and does nothing while it is the default one.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Overlays' ) ) {

	/**
	 * Overlay registry.
	 */
	class Uich_L10n_Overlays {

		/**
		 * Registered overlays (empty until registration).
		 *
		 * @var Uich_L10n_Overlay[]
		 */
		private static $overlays = array();

		/**
		 * Whether registration ran.
		 *
		 * @var bool
		 */
		private static $done = false;

		/**
		 * Hook in.
		 *
		 * @return void
		 */
		public static function init() {
			add_action( 'uichemy/l10n/loaded', array( __CLASS__, 'maybe_register' ), 5, 0 );
			add_action( 'uichemy/l10n/language_changed', array( __CLASS__, 'maybe_register' ), 20, 0 );
			add_action( 'uichemy/l10n/units_changed', array( __CLASS__, 'units_changed' ), 10, 3 );
		}

		/**
		 * A term unit changed (any request: admin, cron, CLI): forget the cached
		 * term units of that language, or of every language.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code, '' for all.
		 * @return void
		 */
		public static function units_changed( $type, $id = 0, $lang = '' ) {
			if ( 'term' !== $type ) {
				return;
			}
			$langs = '' === (string) $lang ? array_keys( Uich_L10n_Languages::secondary( false ) ) : array( (string) $lang );
			foreach ( $langs as $code ) {
				wp_cache_delete( 'tall:' . $code, Uich_L10n_Units::GROUP );
			}
			foreach ( self::$overlays as $overlay ) {
				if ( $overlay instanceof Uich_L10n_Overlay_Terms ) {
					$overlay->reset();
				}
			}
		}

		/**
		 * Register the overlays the first time the request is in a secondary language.
		 *
		 * @return bool Whether they are registered.
		 */
		public static function maybe_register() {
			if ( self::$done ) {
				return true;
			}
			if ( Uich_L10n_Context::is_default() || ! did_action( 'uichemy/l10n/loaded' ) ) {
				return false;
			}
			self::$done = true;
			$dir        = __DIR__ . '/overlays/';
			require_once $dir . 'class-uich-l10n-overlay-terms.php';
			require_once $dir . 'class-uich-l10n-overlay-menus.php';
			require_once $dir . 'class-uich-l10n-overlay-options.php';
			require_once $dir . 'class-uich-l10n-overlay-templates.php';
			require_once $dir . 'class-uich-l10n-overlay-seo.php';
			require_once $dir . 'class-uich-l10n-overlay-links.php';
			require_once $dir . 'class-uich-l10n-overlay-labels.php';
			require_once $dir . 'class-uich-l10n-overlay-patterns.php';

			$list = array(
				new Uich_L10n_Overlay_Terms(),
				new Uich_L10n_Overlay_Menus(),
				new Uich_L10n_Overlay_Options(),
				new Uich_L10n_Overlay_Templates(),
				new Uich_L10n_Overlay_Seo(),
				new Uich_L10n_Overlay_Links(),
				new Uich_L10n_Overlay_Labels(), // post type, taxonomy and choice labels.
				new Uich_L10n_Overlay_Posts(), // Pages, posts, CPTs and global widgets.
				new Uich_L10n_Overlay_Patterns(), // Synced patterns, where a page embeds them.
			);
			if ( Uich_L10n_Languages::media() ) {
				require_once $dir . 'class-uich-l10n-overlay-media.php';
				$list[] = new Uich_L10n_Overlay_Media(); // attachment alt, caption, title.
			}
			/**
			 * Filters the overlays registered on a secondary-language request.
			 * The Woo lane adds its product overlay here.
			 *
			 * @param Uich_L10n_Overlay[] $list Overlays.
			 */
			$list = (array) apply_filters( 'uichemy/l10n/overlays', $list );
			$lang = Uich_L10n_Context::current();
			foreach ( $list as $overlay ) {
				if ( $overlay instanceof Uich_L10n_Overlay ) {
					$overlay->register( $lang );
					self::$overlays[] = $overlay;
				}
			}
			return true;
		}

		/**
		 * Registered overlays.
		 *
		 * @return Uich_L10n_Overlay[]
		 */
		public static function registered() {
			return self::$overlays;
		}

		/**
		 * The current language when it is a secondary one, '' otherwise (what
		 * every overlay callback checks first).
		 *
		 * @return string
		 */
		public static function lang() {
			return Uich_L10n_Context::is_default() ? '' : Uich_L10n_Context::current();
		}
	}
}
