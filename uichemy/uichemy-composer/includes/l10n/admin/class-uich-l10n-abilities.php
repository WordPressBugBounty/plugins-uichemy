<?php
/**
 * UiChemy Multilingual: the work behind the `uichemy-composer/multilingual` ability.
 *
 * Multilingual is one ability with actions, like the other UiChemy features
 * (Uich_L10n_MCP: get-settings, set-settings, get-status, get-translations,
 * translate). That ability is the only one registered, with UiChemy's permission
 * check (manage_options and the dashboard's MCP switch). The functions here are its
 * helpers: no `uichemy-l10n/*` abilities of their own are registered.
 *
 *   status, estimate, list_units, get_units           read
 *   translate, set_units, retranslate, set_style      write (set_units: a person's translation)
 *   list_fields, set_field_override                   custom fields and how each is handled
 *   get_glossary, next_batch, submit_batch            the Local CLI engine (an AI agent translates, Uich_L10n_Relay)
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Abilities' ) ) {

	/**
	 * Helpers of the Multilingual ability (Uich_L10n_MCP).
	 */
	class Uich_L10n_Abilities {

		/**
		 * Glossary.
		 *
		 * @param array $input Input.
		 * @return array|WP_Error
		 */
		public static function get_glossary( $input = null ) {
			$input    = is_array( $input ) ? $input : array();
			$inactive = Uich_L10n_Rest::inactive();
			if ( $inactive ) {
				return $inactive;
			}
			$code = isset( $input['lang'] ) ? sanitize_key( (string) $input['lang'] ) : '';
			if ( '' !== $code && ! Uich_L10n_Languages::is_secondary( $code ) ) {
				return Uich_L10n_Admin_Objects::error( 'uich_l10n_lang', __( 'Unknown language.', 'uichemy' ), 400, array( 'lang' => $code ) );
			}
			return array(
				'use'  => Uich_L10n_Style::use_glossary(),
				'lang' => $code,
				'rows' => '' === $code ? Uich_L10n_Glossary::get() : Uich_L10n_Glossary::for_lang( $code ),
			);
		}

		/**
		 * Next batch: a relay step without an answer.
		 *
		 * @param array $input Input.
		 * @return array|WP_Error
		 */
		public static function next_batch( $input = null ) {
			$input = is_array( $input ) ? $input : array();
			return Uich_L10n_Relay::step(
				array(
					'run'   => isset( $input['run'] ) ? (string) $input['run'] : '',
					'lang'  => isset( $input['lang'] ) ? sanitize_key( (string) $input['lang'] ) : '',
					'force' => ! empty( $input['force'] ),
					'stop'  => ! empty( $input['stop'] ),
				)
			);
		}

		/**
		 * Submit a batch: a relay step with the answer.
		 *
		 * @param array $input Input.
		 * @return array|WP_Error
		 */
		public static function submit_batch( $input = null ) {
			$input = is_array( $input ) ? $input : array();
			$run   = isset( $input['run'] ) ? (string) $input['run'] : '';
			$ask   = isset( $input['ask'] ) ? (string) $input['ask'] : '';
			// strict: the relay would otherwise start a new run (all languages) or ask again,
			// and drop the answer without a word; an agent should know it was not used.
			return Uich_L10n_Relay::step(
				array(
					'run'    => $run,
					'answer' => array(
						'ask'  => $ask,
						'text' => isset( $input['text'] ) ? (string) $input['text'] : '',
					),
					'strict' => true,
				)
			);
		}


		/**
		 * List fields.
		 *
		 * @param array $input Input.
		 * @return array|WP_Error
		 */
		public static function list_fields( $input = null ) {
			$input = is_array( $input ) ? $input : array();
			return Uich_L10n_Admin_Fields::catalog( isset( $input['post_type'] ) ? (string) $input['post_type'] : '' );
		}

		/**
		 * Set field overrides.
		 *
		 * @param array $input Input.
		 * @return array|WP_Error
		 */
		public static function set_field_override( $input = null ) {
			$input = is_array( $input ) ? $input : array();
			return Uich_L10n_Admin_Fields::save( isset( $input['overrides'] ) ? $input['overrides'] : null );
		}



		/**
		 * List units.
		 *
		 * @param array $input Input.
		 * @return array|WP_Error
		 */
		public static function list_units( $input = null ) {
			$inactive = Uich_L10n_Rest::inactive();
			if ( $inactive ) {
				return $inactive;
			}
			return Uich_L10n_Admin_List::query( is_array( $input ) ? $input : array() );
		}

		/**
		 * Estimate.
		 *
		 * @param array $input Input.
		 * @return array|WP_Error
		 */
		public static function estimate( $input = null ) {
			$input    = is_array( $input ) ? $input : array();
			$inactive = Uich_L10n_Rest::inactive();
			if ( $inactive ) {
				return $inactive;
			}
			$scope = Uich_L10n_Admin_Work::scope( isset( $input['scope'] ) ? $input['scope'] : array() );
			if ( is_wp_error( $scope ) ) {
				return $scope;
			}
			return Uich_L10n_Admin_Work::estimate( isset( $input['kind'] ) ? (string) $input['kind'] : 'site', $scope );
		}

		/**
		 * Re-translate.
		 *
		 * @param array $input Input.
		 * @return array|WP_Error
		 */
		public static function retranslate( $input = null ) {
			$input    = is_array( $input ) ? $input : array();
			$inactive = Uich_L10n_Rest::inactive();
			if ( $inactive ) {
				return $inactive;
			}
			$scope = Uich_L10n_Admin_Work::scope( isset( $input['scope'] ) ? $input['scope'] : array() );
			if ( is_wp_error( $scope ) ) {
				return $scope;
			}
			return Uich_L10n_Admin_Work::retranslate( $scope, ! empty( $input['confirm'] ) );
		}

		/**
		 * Set style.
		 *
		 * @param array $input Input.
		 * @return array|WP_Error
		 */
		public static function set_style( $input = null ) {
			return Uich_L10n_Admin_Work::save_style( is_array( $input ) ? $input : array() );
		}





		/**
		 * Status.
		 *
		 * @return array
		 */
		public static function status() {
			return Uich_L10n_Admin_Service::status();
		}

		/**
		 * Translate.
		 *
		 * @param array $input Input.
		 * @return array|WP_Error
		 */
		public static function translate( $input = null ) {
			$input    = (array) $input;
			$inactive = Uich_L10n_Rest::inactive();
			if ( $inactive ) {
				return $inactive;
			}
			$result = Uich_L10n_Admin_Objects::translate( (string) $input['type'], (int) $input['id'], isset( $input['langs'] ) ? (array) $input['langs'] : array() );
			if ( ! is_wp_error( $result ) ) {
				$result['engine'] = Uich_L10n_Admin_Service::engine();
			}
			return $result;
		}

		/**
		 * Get units.
		 *
		 * @param array $input Input.
		 * @return array|WP_Error
		 */
		public static function get_units( $input = null ) {
			$input    = (array) $input;
			$inactive = Uich_L10n_Rest::inactive();
			if ( $inactive ) {
				return $inactive;
			}
			return Uich_L10n_Admin_Objects::get( (string) $input['type'], (int) $input['id'], isset( $input['lang'] ) ? (string) $input['lang'] : '' );
		}

		/**
		 * Set units.
		 *
		 * @param array $input Input.
		 * @return array|WP_Error
		 */
		public static function set_units( $input = null ) {
			$input    = (array) $input;
			$inactive = Uich_L10n_Rest::inactive();
			if ( $inactive ) {
				return $inactive;
			}
			$refused = self::set_units_refusal( $input );
			if ( is_wp_error( $refused ) ) {
				return $refused;
			}
			return Uich_L10n_Admin_Objects::set_units( (string) $input['type'], (int) $input['id'], (string) $input['lang'], (array) $input['units'] );
		}

		/**
		 * At most this many bytes in one translation an agent stores (the stored value would be
		 * cut there anyway: Uich_L10n_Text::MAX_BYTES).
		 */
		const UNIT_MAX_BYTES = 262144;

		/**
		 * At most this many bytes in all the translations of one call.
		 */
		const UNITS_MAX_BYTES = 2097152;

		/**
		 * Why an agent may not store these translations: a language that is switched off (no
		 * visitor sees it), content in the trash, or text over the size limits. Null when fine.
		 *
		 * @param array $input { type, id, lang, units }.
		 * @return WP_Error|null
		 */
		private static function set_units_refusal( array $input ) {
			$lang = isset( $input['lang'] ) ? (string) $input['lang'] : '';
			if ( isset( Uich_L10n_Languages::secondary( false )[ $lang ] ) && ! Uich_L10n_Languages::is_secondary( $lang ) ) {
				return Uich_L10n_Admin_Objects::error( 'uich_l10n_lang_off', __( 'This language is switched off. Switch it on before adding translations.', 'uichemy' ), 400, array( 'lang' => $lang ) );
			}
			if ( isset( $input['type'], $input['id'] ) && 'post' === (string) $input['type'] && 'trash' === get_post_status( (int) $input['id'] ) ) {
				return Uich_L10n_Admin_Objects::error( 'uich_l10n_trashed', __( 'This content is in the trash. Restore it before adding translations.', 'uichemy' ), 400, array( 'id' => (int) $input['id'] ) );
			}
			$total = 0;
			foreach ( isset( $input['units'] ) ? (array) $input['units'] : array() as $key => $text ) {
				$bytes  = is_string( $text ) || is_numeric( $text ) ? strlen( (string) $text ) : 0;
				$total += $bytes;
				if ( $bytes > self::UNIT_MAX_BYTES ) {
					return Uich_L10n_Admin_Objects::error( 'uich_l10n_too_long', __( 'This translation is too long (256 KB at most).', 'uichemy' ), 400, array( 'key' => (string) $key ) );
				}
			}
			if ( $total > self::UNITS_MAX_BYTES ) {
				return Uich_L10n_Admin_Objects::error( 'uich_l10n_too_long', __( 'Too much text in one call (2 MB at most). Send the translations in smaller groups.', 'uichemy' ), 400 );
			}
			return null;
		}
	}
}
