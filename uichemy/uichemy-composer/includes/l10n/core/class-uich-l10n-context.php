<?php
/**
 * UiChemy Multilingual: the language of the current request.
 *
 * One source of truth for "which language are we in". The front lane sets it
 * from the URL; the Woo lane pushes an order's language around an email; the
 * pipeline pushes a target language while it writes. Everything else reads it.
 *
 * Holds state only: it does not switch the WordPress locale. The front lane
 * listens to `uichemy/l10n/language_changed` and switches the locale.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Context' ) ) {

	/**
	 * Request language state with a push/pop stack.
	 */
	class Uich_L10n_Context {

		/**
		 * Current language code, null = default language.
		 *
		 * @var string|null
		 */
		private static $current = null;

		/**
		 * Earlier values for pop().
		 *
		 * @var array
		 */
		private static $stack = array();

		/**
		 * The current language code (the default code when unset).
		 *
		 * @return string
		 */
		public static function current() {
			return null === self::$current ? Uich_L10n_Languages::default_code() : self::$current;
		}

		/**
		 * Whether the current language is the default one.
		 *
		 * @return bool
		 */
		public static function is_default() {
			return null === self::$current;
		}

		/**
		 * Set the request language. Unknown or disabled codes are refused.
		 *
		 * @param string $code Language code ('' or the default code = default).
		 * @return bool Whether it was accepted.
		 */
		public static function set( $code ) {
			$next = self::resolve( $code );
			if ( false === $next ) {
				return false;
			}
			self::change( $next );
			return true;
		}

		/**
		 * Switch temporarily; undo with pop(). An invalid code still pushes (the
		 * current language), so push/pop always pair.
		 *
		 * @param string $code Language code.
		 * @return bool Whether the code was accepted.
		 */
		public static function push( $code ) {
			self::$stack[] = self::$current;
			$next          = self::resolve( $code );
			if ( false === $next ) {
				return false;
			}
			self::change( $next );
			return true;
		}

		/**
		 * Undo the last push().
		 *
		 * @return void
		 */
		public static function pop() {
			if ( ! self::$stack ) {
				return;
			}
			self::change( array_pop( self::$stack ) );
		}

		/**
		 * Test seam.
		 *
		 * @return void
		 */
		public static function reset() {
			self::$current = null;
			self::$stack   = array();
		}

		/**
		 * Validate a code.
		 *
		 * @param string $code Code.
		 * @return string|null|false Null for default, false for invalid.
		 */
		private static function resolve( $code ) {
			$code = (string) $code;
			if ( '' === $code || Uich_L10n_Languages::is_default( $code ) ) {
				return null;
			}
			return Uich_L10n_Languages::is_secondary( $code ) ? $code : false;
		}

		/**
		 * Apply a change and announce it.
		 *
		 * @param string|null $next New value.
		 * @return void
		 */
		private static function change( $next ) {
			if ( $next === self::$current ) {
				return;
			}
			$previous      = self::current();
			self::$current = $next;

			/**
			 * Fires when the request language changes.
			 *
			 * @param string $code     New language code.
			 * @param string $previous Previous language code.
			 */
			do_action( 'uichemy/l10n/language_changed', self::current(), $previous );
		}
	}
}
