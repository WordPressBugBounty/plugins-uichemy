<?php
/**
 * UiChemy Multilingual and UiChemy's own page cache (Performance > Cache).
 *
 * Each language has its own addresses (/fr/…), so the page cache already stores one copy per
 * language. What it cannot know by itself is when a language's copy goes stale, because a
 * translation changes a page without any post being saved. This class connects the two:
 *
 *   - `uichemy/l10n/purge_url` ( $url, $lang ): one address of a language changed (a
 *     translation saved, a page published or trashed): clear it.
 *   - `uichemy/l10n/purge_language` ( $lang ) and `uichemy/l10n/purge_all`: every page of a
 *     language may have changed (a menu, a site text, a template, a language shown or hidden).
 *     The cache keys pages by a hash of their address, so it cannot clear one language's folder:
 *     it clears everything (a new generation: instant, files go later).
 *   - `uichemy/cache/related_urls`: a post saved in the site language changes its page in every
 *     language (they share the design), so the same pages are cleared in each language too:
 *     the post, home, posts page, archives and terms, with the language's translated addresses.
 *   - Multilingual's settings saved (languages, their addresses, what is translated, the
 *     switcher, addresses left out): pages in every language may differ, so everything is cleared.
 *
 * The language cookie `uich_l10n_lang` is read only by Multilingual's scripts in the browser, so
 * the cache treats it as harmless (advanced-cache.php ANONYMOUS_COOKIES).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Compat_Page_Cache' ) ) {

	/**
	 * Bridge between Multilingual and UiChemy's page cache.
	 */
	final class Uich_L10n_Compat_Page_Cache {

		/**
		 * Set while related_urls() is running for the languages: its own filter call must not add them again.
		 *
		 * @var bool
		 */
		private static $adding = false;

		/**
		 * Hook in. The page cache classes are asked for when a hook fires (load order does not matter).
		 *
		 * @return void
		 */
		public static function init() {
			add_action( 'uichemy/l10n/purge_url', array( __CLASS__, 'purge_url' ), 10, 2 );
			add_action( 'uichemy/l10n/purge_language', array( __CLASS__, 'purge_language' ), 10, 1 );
			add_action( 'uichemy/l10n/purge_all', array( __CLASS__, 'purge_all' ), 10, 0 );
			add_filter( 'uichemy/cache/related_urls', array( __CLASS__, 'related_urls' ), 10, 2 );
			if ( class_exists( 'Uich_L10n_Core' ) ) {
				add_action( 'update_option_' . Uich_L10n_Core::OPTION, array( __CLASS__, 'settings_saved' ), 20, 2 );
			}
		}

		/**
		 * Whether UiChemy's page cache is loaded (its clear API).
		 *
		 * @return bool
		 */
		private static function cache() {
			return class_exists( 'UiChemy_Cache_Clear' );
		}

		/**
		 * `uichemy/l10n/purge_url`: clear one address.
		 *
		 * @param string $url  Absolute URL.
		 * @param string $lang Language code.
		 * @return void
		 */
		public static function purge_url( $url, $lang = '' ) {
			if ( self::cache() && is_string( $url ) && '' !== $url ) {
				UiChemy_Cache_Clear::queue_urls( array( $url ) );
			}
		}

		/**
		 * `uichemy/l10n/purge_language`: every page of a language may have changed.
		 *
		 * @param string $lang Language code.
		 * @return void
		 */
		public static function purge_language( $lang = '' ) {
			if ( self::cache() ) {
				UiChemy_Cache_Clear::queue_all( 'multilingual:' . sanitize_key( (string) $lang ) );
			}
		}

		/**
		 * `uichemy/l10n/purge_all`: every page of every language may have changed.
		 *
		 * @return void
		 */
		public static function purge_all() {
			if ( self::cache() ) {
				UiChemy_Cache_Clear::queue_all( 'multilingual' );
			}
		}

		/**
		 * `update_option_uich_l10n_settings`: languages, their addresses, what is translated or
		 * the switcher changed, so pages in every language may differ.
		 *
		 * @param mixed $old Old value.
		 * @param mixed $new New value.
		 * @return void
		 */
		public static function settings_saved( $old = null, $new = null ) {
			if ( self::cache() && $old !== $new ) {
				UiChemy_Cache_Clear::queue_all( 'multilingual:settings' );
			}
		}

		/**
		 * `uichemy/cache/related_urls`: the pages a post change clears, in each language as well.
		 *
		 * @param string[] $urls Absolute URLs (site language).
		 * @param WP_Post  $post The post.
		 * @return string[]
		 */
		public static function related_urls( $urls, $post ) {
			$urls = is_array( $urls ) ? $urls : array();
			if ( self::$adding || ! $post instanceof WP_Post || ! self::cache() || ! class_exists( 'Uich_L10n_Links_Filter' ) || ! class_exists( 'Uich_L10n_Languages' ) ) {
				return $urls;
			}
			if ( ! class_exists( 'Uich_L10n_Core' ) || ! Uich_L10n_Core::active() ) {
				return $urls;
			}
			$codes = array_keys( (array) Uich_L10n_Languages::secondary( false ) ); // Hidden languages too: their copies may still be stored.
			if ( ! $codes ) {
				return $urls;
			}
			self::$adding = true;
			try {
				foreach ( $codes as $code ) {
					$more = Uich_L10n_Links_Filter::in_lang(
						(string) $code,
						function () use ( $post ) {
							return UiChemy_Cache_Clear::related_urls( $post );
						}
					);
					foreach ( is_array( $more ) ? $more : array() as $u ) {
						$urls[] = $u;
					}
				}
			} finally {
				self::$adding = false;
			}
			return array_values( array_unique( $urls ) );
		}
	}
}
