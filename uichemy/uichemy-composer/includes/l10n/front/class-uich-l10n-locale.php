<?php
/**
 * UiChemy Multilingual: the WordPress locale follows the request language.
 *
 * Filtered `get_locale()` answers the locale of Uich_L10n_Context's language. The router
 * sets the language while plugins load, before the default text domain and
 * WP_Locale exist, so that filter alone makes the whole request
 * (translations, is_rtl(), get_bloginfo('language')) use it. The
 * language's own `rtl` flag wins over the language pack, so an RTL language
 * without an installed pack still gets dir="rtl".
 *
 * Later changes (Uich_L10n_Context::push()/pop(), e.g. the Woo lane around a
 * customer email) go through switch_to_locale()/restore_previous_locale(),
 * which reloads translations. wp-admin is never switched by the router; only
 * an explicit push changes the locale there.
 *
 * The toolbar of a logged-in user on a secondary-language page stays in that
 * user's own admin language (their profile locale, else the site locale): the
 * locale is switched around the toolbar only.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Locale' ) ) {

	/**
	 * Locale and <html> attributes.
	 */
	class Uich_L10n_Locale {

		/**
		 * While switch_to_locale() runs: the locale before the change, so core
		 * sees a difference and reloads translations. Null otherwise.
		 *
		 * @var string|null
		 */
		private static $hold = null;

		/**
		 * Switches made for push(): each entry is the code that pop() returns to,
		 * whether switch_to_locale() switched (to restore it), and for a locale
		 * without a pack, that locale and the one core is switched to instead
		 * (en_US, or an earlier switch's when even that failed); with no switch,
		 * the text direction to put back.
		 *
		 * @var array[]
		 */
		private static $switches = array();

		/**
		 * While the toolbar renders in the user's locale.
		 *
		 * @var bool
		 */
		private static $bar = false;

		/**
		 * Hook in.
		 *
		 * @return void
		 */
		public static function init() {
			add_filter( 'locale', array( __CLASS__, 'locale' ), 1 );
			add_filter( 'locale', array( __CLASS__, 'unswitched' ), 11 );
			add_filter( 'determine_locale', array( __CLASS__, 'unswitched' ), 11 );
			add_action( 'uichemy/l10n/language_changed', array( __CLASS__, 'language_changed' ), 10, 2 );
			add_action( 'after_setup_theme', array( __CLASS__, 'apply_direction' ), 0 );
			add_action( 'change_locale', array( __CLASS__, 'apply_direction' ), 0 );
			add_filter( 'language_attributes', array( __CLASS__, 'language_attributes' ), 20, 2 );
			add_action( 'admin_bar_menu', array( __CLASS__, 'toolbar_start' ), -10000, 0 );
			add_action( 'wp_after_admin_bar_render', array( __CLASS__, 'toolbar_end' ), 10000, 0 );
			add_filter( 'pre_transient_wp_styles_for_blocks', array( __CLASS__, 'block_styles_read' ), 10, 1 );
			add_filter( 'pre_set_transient_wp_styles_for_blocks', array( __CLASS__, 'block_styles_write' ), 10, 1 );
		}

		/**
		 * The per-language transient that holds core's block styles cache.
		 *
		 * @return string '' on the default language or with a persistent object cache.
		 */
		private static function block_styles_key() {
			if ( Uich_L10n_Context::is_default() || wp_using_ext_object_cache() ) {
				return '';
			}
			return 'uich_l10n_sfb_' . Uich_L10n_Context::current();
		}

		/**
		 * `pre_transient_wp_styles_for_blocks`: core keys its block styles cache
		 * (wp_add_global_styles_for_blocks()) with a hash of theme.json data, whose
		 * strings are translated, but stores it under one name. Each secondary
		 * language reads its own cache entry, so pages in different languages never
		 * rewrite the shared one on every view.
		 *
		 * @param mixed $pre Short-circuit value.
		 * @return mixed
		 */
		public static function block_styles_read( $pre ) {
			$key = self::block_styles_key();
			if ( '' === $key || false !== $pre ) {
				return $pre;
			}
			$value = get_transient( $key );
			return is_array( $value ) ? $value : array(
				'hash'   => '',
				'blocks' => array(),
			);
		}

		/**
		 * `pre_set_transient_wp_styles_for_blocks`: store a secondary language's
		 * block styles in its own transient and leave the shared one as it is
		 * (update_option() writes nothing for an unchanged value).
		 *
		 * @param mixed $value Value core wants to store.
		 * @return mixed
		 */
		public static function block_styles_write( $value ) {
			$key = self::block_styles_key();
			if ( '' === $key ) {
				return $value;
			}
			set_transient( $key, $value, WEEK_IN_SECONDS ); // With an expiry: not autoloaded (12 KB per language on every request otherwise).
			$shared = get_option( '_transient_wp_styles_for_blocks' );
			return false !== $shared ? $shared : $value;
		}

		/**
		 * `admin_bar_menu` (first): the front-end toolbar in the user's admin language.
		 *
		 * @return void
		 */
		public static function toolbar_start() {
			if ( self::$bar || is_admin() || Uich_L10n_Context::is_default() || ! is_user_logged_in() ) {
				return;
			}
			$user   = wp_get_current_user();
			$target = '' !== (string) $user->locale ? (string) $user->locale : Uich_L10n_Languages::site_locale();
			if ( get_locale() === $target ) {
				return;
			}
			self::$bar = true;
			if ( ! switch_to_locale( $target ) ) {
				self::$bar = false;
			}
		}

		/**
		 * `wp_after_admin_bar_render` (last): back to the page language.
		 *
		 * @return void
		 */
		public static function toolbar_end() {
			if ( ! self::$bar ) {
				return;
			}
			self::$bar = false;
			restore_previous_locale();
		}

		/**
		 * The locale of a language code.
		 *
		 * @param string $code Language code.
		 * @return string '' when unknown.
		 */
		public static function locale_of( $code ) {
			$lang = Uich_L10n_Languages::language( (string) $code );
			return $lang ? (string) $lang['locale'] : '';
		}

		/**
		 * `locale`.
		 *
		 * @param string $locale Locale.
		 * @return string
		 */
		public static function locale( $locale ) {
			if ( null !== self::$hold ) {
				return self::$hold;
			}
			if ( Uich_L10n_Context::is_default() ) {
				return $locale;
			}
			$own = self::locale_of( Uich_L10n_Context::current() );
			return '' !== $own ? $own : $locale;
		}

		/**
		 * `locale`, `determine_locale` (11, after core's switcher): a language
		 * whose switch did not happen (no pack) while an earlier switch is still
		 * on answers its own locale, not the one core is still switched to.
		 *
		 * @param string $locale Locale.
		 * @return string
		 */
		public static function unswitched( $locale ) {
			if ( null !== self::$hold || self::$bar || empty( self::$switches ) ) {
				return $locale;
			}
			$top = self::$switches[ count( self::$switches ) - 1 ];
			if ( '' === $top['locale'] || false === $top['kept'] ) {
				return $locale;
			}
			// Someone switched since (a user-locale email, say): theirs wins.
			$switcher = isset( $GLOBALS['wp_locale_switcher'] ) && $GLOBALS['wp_locale_switcher'] instanceof WP_Locale_Switcher ? $GLOBALS['wp_locale_switcher'] : null;
			return $switcher && $switcher->get_switched_locale() === $top['kept'] ? $top['locale'] : $locale;
		}

		/**
		 * React to a language change after WP_Locale exists: switch the locale so
		 * translations reload (and switch back on pop()). Before that, the
		 * `locale` filter alone is enough. A language whose pack is not installed
		 * cannot be switched to: core switches to en_US instead (so no other
		 * language's strings stay loaded and `change_locale` sets the direction),
		 * and get_locale() still answers the language's locale.
		 *
		 * @param string $code     New code.
		 * @param string $previous Previous code.
		 * @return void
		 */
		public static function language_changed( $code, $previous ) {
			$switcher = isset( $GLOBALS['wp_locale_switcher'] ) && $GLOBALS['wp_locale_switcher'] instanceof WP_Locale_Switcher;
			if ( ! $switcher || ! did_action( 'setup_theme' ) ) {
				return;
			}
			// Back to a language an earlier switch started from: undo down to it.
			for ( $i = count( self::$switches ) - 1; $i >= 0; $i-- ) {
				if ( self::$switches[ $i ]['back'] === (string) $code ) {
					while ( count( self::$switches ) > $i ) { // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- array_pop() shrinks it each pass.
						$undo = array_pop( self::$switches );
						if ( $undo['switched'] ) {
							restore_previous_locale();
						} elseif ( '' !== $undo['dir'] && isset( $GLOBALS['wp_locale'] ) && $GLOBALS['wp_locale'] instanceof WP_Locale ) {
							$GLOBALS['wp_locale']->text_direction = $undo['dir']; // Set by hand, undone by hand.
						}
					}
					return;
				}
			}
			$target     = Uich_L10n_Languages::is_default( $code ) ? Uich_L10n_Languages::site_locale() : self::locale_of( $code );
			$before     = Uich_L10n_Languages::is_default( $previous ) ? Uich_L10n_Languages::site_locale() : self::locale_of( $previous );
			self::$hold = '' !== $before ? $before : null;
			$locale     = '';
			try {
				$switched = '' !== $target && switch_to_locale( $target );
				if ( ! $switched && '' !== $target && 'en_US' !== $target && ! in_array( $target, get_available_languages(), true ) ) {
					$locale   = $target;
					$switched = switch_to_locale( 'en_US' );
				}
			} finally {
				self::$hold = null;
			}
			$dir = '';
			if ( ! $switched && isset( $GLOBALS['wp_locale'] ) && $GLOBALS['wp_locale'] instanceof WP_Locale ) {
				$dir = (string) $GLOBALS['wp_locale']->text_direction;
				self::apply_direction(); // No change_locale fired: set the direction here.
			}
			self::$switches[] = array(
				'back'     => (string) $previous,
				'switched' => $switched,
				'locale'   => $locale,
				'kept'     => '' === $locale ? false : $GLOBALS['wp_locale_switcher']->get_switched_locale(),
				'dir'      => $dir,
			);
		}

		/**
		 * Force the text direction of the current language (its `rtl` flag) on
		 * WP_Locale, whatever the language pack says.
		 *
		 * @return void
		 */
		public static function apply_direction() {
			if ( self::$bar || Uich_L10n_Context::is_default() || ! isset( $GLOBALS['wp_locale'] ) || ! $GLOBALS['wp_locale'] instanceof WP_Locale ) {
				return;
			}
			$lang = Uich_L10n_Languages::language( Uich_L10n_Context::current() );
			if ( $lang ) {
				$GLOBALS['wp_locale']->text_direction = ! empty( $lang['rtl'] ) ? 'rtl' : 'ltr';
			}
		}

		/**
		 * `language_attributes`: lang and dir of the request language.
		 *
		 * @param string $output  Attributes.
		 * @param string $doctype html or xhtml.
		 * @return string
		 */
		public static function language_attributes( $output, $doctype = 'html' ) {
			if ( Uich_L10n_Context::is_default() ) {
				return $output;
			}
			$lang = Uich_L10n_Languages::language( Uich_L10n_Context::current() );
			if ( ! $lang ) {
				return $output;
			}
			$tag   = self::bcp47( (string) $lang['locale'] );
			$attrs = array();
			if ( ! empty( $lang['rtl'] ) ) {
				$attrs[] = 'dir="rtl"';
			}
			$attrs[] = ( 'xhtml' === $doctype ? 'xml:lang="' . esc_attr( $tag ) . '" ' : '' ) . 'lang="' . esc_attr( $tag ) . '"';
			$rest    = trim( (string) preg_replace( '/\s*\b(?:dir|lang|xml:lang)="[^"]*"/', '', (string) $output ) );
			return trim( implode( ' ', $attrs ) . ( '' !== $rest ? ' ' . $rest : '' ) );
		}

		/**
		 * A language tag from a WordPress locale: "fr_FR" => "fr-FR",
		 * "de_DE_formal" => "de-DE", "ar" => "ar".
		 *
		 * @param string $locale Locale.
		 * @return string
		 */
		public static function bcp47( $locale ) {
			$parts = explode( '_', (string) $locale );
			return isset( $parts[1] ) ? $parts[0] . '-' . $parts[1] : $parts[0];
		}

		/**
		 * The hreflang code of an enabled language. Default: its region-qualified tag from
		 * the locale (bcp47(): "fr-FR", "en-US", "ar"), unchanged from before. Returning true from
		 * `uichemy/l10n/hreflang_language_only` prints the language alone ("fr", "en"), which
		 * Google reads as the page for every speaker of that language whatever their region;
		 * a language whose base another enabled language shares (en-US and en-GB) keeps its
		 * region, so two languages never print one code. `uichemy/l10n/hreflang_code` has the
		 * last word for one language. Used by the `<link rel="alternate" hreflang>` tags only:
		 * `lang` attributes and Content-Language keep the full tag.
		 *
		 * @param string $code Language code.
		 * @return string '' when the language is unknown.
		 */
		public static function hreflang( $code ) {
			$lang = Uich_L10n_Languages::language( (string) $code );
			if ( ! $lang ) {
				return '';
			}
			$locale = (string) $lang['locale'];
			$tag    = self::bcp47( $locale );
			/**
			 * Filters whether hreflang codes name the language only ("fr") instead of language and
			 * region ("fr-FR"). Default false.
			 *
			 * @param bool   $only   Language only.
			 * @param string $code   Language code.
			 * @param string $locale WordPress locale.
			 */
			if ( apply_filters( 'uichemy/l10n/hreflang_language_only', false, (string) $code, $locale ) ) {
				$base   = strtolower( strtok( $tag, '-' ) );
				$shared = false;
				foreach ( Uich_L10n_Languages::all() as $other => $row ) {
					if ( (string) $other !== (string) $code && strtolower( strtok( self::bcp47( (string) $row['locale'] ), '-' ) ) === $base ) {
						$shared = true;
					}
				}
				if ( ! $shared ) {
					$tag = $base;
				}
			}
			/**
			 * Filters the hreflang code of one language.
			 *
			 * @param string $tag    Code ("fr-FR", or "fr" with language-only codes).
			 * @param string $code   Language code.
			 * @param string $locale WordPress locale.
			 */
			$tag = (string) apply_filters( 'uichemy/l10n/hreflang_code', $tag, (string) $code, $locale );
			return '' !== $tag ? $tag : self::bcp47( $locale );
		}

		/**
		 * Test seam.
		 *
		 * @return void
		 */
		public static function reset() {
			self::$hold     = null;
			self::$switches = array();
			self::$bar      = false;
		}
	}
}
