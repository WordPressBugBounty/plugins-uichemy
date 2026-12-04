<?php
/**
 * UiChemy Multilingual: front-end lane entry.
 *
 * Booted by Uich_L10n_Core::start() (plugins_loaded 1) once the module runs.
 * Order matters: the locale listener is in place before the router sets the
 * request language.
 *
 * One page for every language: front-end queries are not changed;
 * overlays exist only on secondary-language requests, where the overlay
 * router resolves each language's addresses.
 * the switcher block and menu item, the live editor (edit
 * mode only: visitors get no script) and the opt-in safety net.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Front' ) ) {

	/**
	 * Lane entry.
	 */
	class Uich_L10n_Front {

		/**
		 * Booted?
		 *
		 * @var bool
		 */
		private static $done = false;

		/**
		 * Load and register the lane.
		 *
		 * @return void
		 */
		public static function init() {
			if ( self::$done ) {
				return;
			}
			self::$done = true;
			self::load();

			Uich_L10n_Locale::init();
			Uich_L10n_Links_Filter::init();
			Uich_L10n_Router::init();
			Uich_L10n_Head::init();
			Uich_L10n_Sitemaps::init();
			Uich_L10n_Overlays::init();
			Uich_L10n_Switcher::init();
			Uich_L10n_Soft_Switch::init();
			Uich_L10n_On_Demand::init();
			Uich_L10n_Live_Edit::init();
			Uich_L10n_Live_Tools::init();
			Uich_L10n_Editor_Lang::init(); // Edit a translation in Elementor, the block editor and Bricks.
			Uich_L10n_Bricks::init(); // Bricks templates: their Composer sections read the template's translations.
			Uich_L10n_Safety_Net::init();
			Uich_L10n_Overlay_Posts::init();
			Uich_L10n_Overrides::init();
			Uich_L10n_Js_Front::init(); // Texts of the JavaScript UiChemy prints.
			if ( Uich_L10n_Router::is_front() ) {
				Uich_L10n_Overlay_Router::init(); // Addresses in each language.
			}

			if ( class_exists( 'UiChemy_I18n' ) ) {
				UiChemy_I18n::set_provider( new Uich_L10n_Front_Provider() );
			}
		}

		/**
		 * Require the lane's classes (overlays load on demand).
		 *
		 * @return void
		 */
		public static function load() {
			$dir = __DIR__ . '/';
			require_once $dir . 'class-uich-l10n-links-filter.php';
			require_once $dir . 'class-uich-l10n-router.php';
			require_once $dir . 'class-uich-l10n-locale.php';
			require_once $dir . 'class-uich-l10n-front-provider.php';
			require_once $dir . 'class-uich-l10n-switcher.php';
			require_once $dir . 'class-uich-l10n-soft-switch.php';
			require_once $dir . 'class-uich-l10n-on-demand.php';
			require_once $dir . 'class-uich-l10n-head.php';
			require_once $dir . 'class-uich-l10n-sitemaps.php';
			require_once $dir . 'class-uich-l10n-overlays.php';
			require_once $dir . 'class-uich-l10n-live-edit.php';
			require_once $dir . 'class-uich-l10n-live-tools.php';
			require_once $dir . 'class-uich-l10n-editor-lang.php';
			require_once $dir . 'class-uich-l10n-bricks.php';
			require_once $dir . 'class-uich-l10n-safety-net.php';
			require_once $dir . 'class-uich-l10n-overlay-router.php';
			require_once $dir . 'overlays/class-uich-l10n-overlay-posts.php';
			require_once $dir . 'class-uich-l10n-overrides.php';
			require_once $dir . 'class-uich-l10n-js-front.php';
		}
	}
}
