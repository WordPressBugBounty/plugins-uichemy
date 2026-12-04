<?php
/**
 * UiChemy Multilingual: what the module remembers about the AI connection
 * and the setup wizard.
 *
 * Option `uich_l10n_ai` (not autoloaded):
 *   { model, provider,                                  // last model and provider a connection check named
 *     check: { at, ok, model, provider, ms, error },    // last connection check (setup wizard)
 *     setup: int,                                       // time the setup wizard finished, 0 = never
 *     setup_started: int }                              // time it was first opened, 0 = never
 *
 * AI usage is not tracked: no token counts, prices, costs or monthly limit
 * are kept, and translation is never paused for spending. A site that kept
 * them before has them removed once (maybe_drop_usage()).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Usage' ) ) {

	/**
	 * AI connection and setup state.
	 */
	class Uich_L10n_Usage {

		/**
		 * AI configuration option.
		 */
		const CONFIG = 'uich_l10n_ai';

		/**
		 * The usage option older versions kept (removed by maybe_drop_usage()).
		 */
		const USAGE = 'uich_l10n_usage';

		/**
		 * Option: the old usage tracking and monthly limit were removed on this site.
		 */
		const USAGE_DROPPED = 'uich_l10n_usage_dropped';

		/**
		 * Engine-call batch sizes (Uich_L10n_Queue, Uich_L10n_Units::chars()).
		 */
		const BATCH_UNITS = 40;
		const BATCH_CHARS = 12000;

		/**
		 * The configuration.
		 *
		 * @return array { model, provider, check, setup, setup_started }
		 */
		public static function config() {
			$raw = get_option( self::CONFIG, array() );
			$raw = is_array( $raw ) ? $raw : array();
			return array(
				'model'         => isset( $raw['model'] ) ? (string) $raw['model'] : '',
				'provider'      => isset( $raw['provider'] ) ? (string) $raw['provider'] : '',
				'check'         => isset( $raw['check'] ) && is_array( $raw['check'] ) ? $raw['check'] : array(),
				'setup'         => isset( $raw['setup'] ) ? (int) $raw['setup'] : 0,
				// When the setup wizard was first opened (0: never; a site set up before it existed).
				'setup_started' => isset( $raw['setup_started'] ) ? (int) $raw['setup_started'] : 0,
			);
		}

		/**
		 * Mark the setup wizard: `setup` = true finished, `setup_started` = true opened.
		 *
		 * @param array $input { setup?: bool, setup_started?: bool }.
		 * @return array The configuration.
		 */
		public static function save_config( array $input ) {
			$config = self::config();
			if ( ! empty( $input['setup'] ) ) {
				$config['setup'] = time();
			}
			if ( ! empty( $input['setup_started'] ) ) {
				$config['setup_started'] = time();
			}
			self::write_option( self::CONFIG, $config );
			return self::config();
		}

		/**
		 * Remember the result of a connection check (setup wizard, status screen).
		 *
		 * @param array $check { ok: bool, model?, provider?, ms?, error? }.
		 * @return void
		 */
		public static function remember_check( array $check ) {
			$config          = self::config();
			$config['check'] = array(
				'at'       => time(),
				'ok'       => ! empty( $check['ok'] ),
				'model'    => isset( $check['model'] ) ? self::model_id( (string) $check['model'] ) : '',
				'provider' => isset( $check['provider'] ) ? sanitize_key( (string) $check['provider'] ) : '',
				'ms'       => isset( $check['ms'] ) ? (int) $check['ms'] : 0,
				'error'    => isset( $check['error'] ) ? sanitize_text_field( (string) $check['error'] ) : '',
			);
			if ( '' !== $config['check']['model'] ) {
				$config['model']    = $config['check']['model'];
				$config['provider'] = $config['check']['provider'];
			}
			self::write_option( self::CONFIG, $config );
		}

		/**
		 * The model a connection check named last ('' when none).
		 *
		 * @param string $model Model id (returned as is when given).
		 * @return string
		 */
		public static function current_model( $model = '' ) {
			$model = self::model_id( (string) $model );
			if ( '' !== $model ) {
				return $model;
			}
			$config = self::config();
			return $config['model'];
		}

		/**
		 * Once per site: remove what older versions kept about AI usage (token
		 * and cost history, prices, the monthly limit) and lift a translation
		 * pause the limit had set, so work waiting since then goes on.
		 *
		 * @return bool Whether anything was removed.
		 */
		public static function maybe_drop_usage() {
			if ( get_option( self::USAGE_DROPPED ) ) {
				return false;
			}
			update_option( self::USAGE_DROPPED, '1', true );
			$changed = delete_option( self::USAGE );

			$raw = get_option( self::CONFIG, null );
			if ( is_array( $raw ) && ( isset( $raw['cap'] ) || isset( $raw['prices'] ) ) ) {
				unset( $raw['cap'], $raw['prices'] );
				self::write_option( self::CONFIG, $raw );
				$changed = true;
			}

			// The queue's old "paused for the monthly limit" state and its resume job.
			$state = get_option( 'uich_l10n_queue', null );
			if ( is_array( $state ) && ( isset( $state['paused'] ) || ( isset( $state['error']['code'] ) && 'uich_l10n_budget' === $state['error']['code'] ) ) ) {
				$was = isset( $state['paused'] );
				unset( $state['paused'] );
				if ( isset( $state['error']['code'] ) && 'uich_l10n_budget' === $state['error']['code'] ) {
					unset( $state['error'] );
				}
				update_option( 'uich_l10n_queue', $state, false );
				$changed = true;
				if ( $was && class_exists( 'Uich_L10n_Queue' ) && is_callable( array( 'Uich_L10n_Queue', 'fan_out' ) ) ) {
					Uich_L10n_Queue::fan_out( array() );
				}
			}
			wp_clear_scheduled_hook( 'uich_l10n_resume' );
			if ( function_exists( 'as_unschedule_all_actions' ) && did_action( 'action_scheduler_init' ) ) {
				try {
					as_unschedule_all_actions( 'uich_l10n_resume' );
				} catch ( Throwable $e ) {
					unset( $e ); // The WP-Cron event above is gone already.
				}
			}
			return (bool) $changed;
		}

		/**
		 * A model id as stored: lowercase letters, digits, dot, dash, underscore, slash, colon; <= 100.
		 *
		 * @param string $model Model id.
		 * @return string
		 */
		public static function model_id( $model ) {
			return substr( (string) preg_replace( '#[^a-z0-9._:/-]#', '', strtolower( trim( (string) $model ) ) ), 0, 100 );
		}

		/**
		 * Test seam: forget the configuration.
		 *
		 * @return void
		 */
		public static function reset_for_tests() {
			delete_option( self::CONFIG );
		}

		/**
		 * Store a non-autoloaded option.
		 *
		 * @param string $name  Option.
		 * @param mixed  $value Value.
		 * @return void
		 */
		private static function write_option( $name, $value ) {
			if ( false === get_option( $name, false ) ) {
				add_option( $name, $value, '', false );
			} else {
				update_option( $name, $value, false );
			}
		}
	}
}
