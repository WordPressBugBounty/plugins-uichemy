<?php
/**
 * UiChemy Multilingual: translated options.
 *
 * The options of Uich_L10n_Languages::options() (`blogname`, `blogdescription`,
 * and what other lanes add, e.g. `woocommerce_bacs_settings.title`) read their
 * `opt:{name}[.{path}]` units through core's `option_{$name}` filter. A path
 * replaces one scalar inside an array option; a missing path is never created.
 * One Units::values('option', 0, $lang) read per language per request.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Overlay_Options' ) ) {

	/**
	 * Option overlay.
	 */
	class Uich_L10n_Overlay_Options implements Uich_L10n_Overlay {

		/**
		 * Translated option names => true.
		 *
		 * @var array<string,bool>
		 */
		private $names = array();

		/** {@inheritDoc} */
		public function object_type() {
			return 'option';
		}

		/**
		 * {@inheritDoc}
		 *
		 * @param string $lang Language code of the request.
		 */
		public function register( $lang ) {
			foreach ( Uich_L10n_Languages::options() as $spec ) {
				$name = explode( '.', (string) $spec, 2 )[0];
				if ( '' !== $name && ! isset( $this->names[ $name ] ) ) {
					$this->names[ $name ] = true;
					add_filter( 'option_' . $name, array( $this, 'option' ), 10, 2 );
				}
			}
		}

		/**
		 * `option_{$name}`.
		 *
		 * @param mixed  $value Value.
		 * @param string $name  Option name.
		 * @return mixed
		 */
		public function option( $value, $name = '' ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || ! isset( $this->names[ (string) $name ] ) ) {
				return $value;
			}
			if ( in_array( $name, array( 'blogname', 'blogdescription' ), true ) && did_action( 'wp' ) && ! is_404() && Uich_L10n_Router::page_excluded() ) {
				return $value; // A page shown in the original keeps the original site name and tagline: its title reads in one language.
			}
			Uich_L10n_Units::prefetch_bundle( $lang ); // Options and templates in one query.
			foreach ( Uich_L10n_Units::values( 'option', 0, $lang ) as $key => $text ) {
				$parsed = Uich_L10n_Unit_Key::parse( (string) $key );
				if ( ! $parsed || 'opt' !== $parsed['kind'] || $parsed['name'] !== $name ) {
					continue;
				}
				if ( '' === $parsed['path'] ) {
					if ( is_scalar( $value ) && '' !== (string) $text ) {
						$value = (string) $text;
					}
				} elseif ( is_array( $value ) ) {
					$value = self::set_path( $value, explode( '.', $parsed['path'] ), (string) $text );
				}
			}
			return $value;
		}

		/**
		 * Replace a scalar inside an array; paths that do not exist are ignored.
		 *
		 * @param array    $value Array.
		 * @param string[] $path  Keys.
		 * @param string   $text  New value.
		 * @return array
		 */
		private static function set_path( array $value, array $path, $text ) {
			$key = array_shift( $path );
			if ( ! array_key_exists( $key, $value ) ) {
				return $value;
			}
			if ( ! $path ) {
				if ( is_scalar( $value[ $key ] ) && '' !== $text ) {
					$value[ $key ] = $text;
				}
				return $value;
			}
			if ( is_array( $value[ $key ] ) ) {
				$value[ $key ] = self::set_path( $value[ $key ], $path, $text );
			}
			return $value;
		}
	}
}
