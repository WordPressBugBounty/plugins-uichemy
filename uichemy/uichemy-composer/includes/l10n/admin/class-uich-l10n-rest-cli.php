<?php
/**
 * UiChemy Multilingual: the Local CLI relay route (Pro).
 *
 * Namespace uichemy/v1, cookie auth with the `wp_rest` nonce (X-WP-Nonce).
 *   POST /l10n/cli/step { run, force?, stop?, lang?, lane?, lanes?, answer?: { ask, text } }
 *        manage_options: one relay step (Uich_L10n_Relay::step) of one lane
 *        (lane 0 begins the run with `lanes` lanes). 400 when the engine is
 *        not "Local CLI", 403 without Pro, 409 while another run holds the
 *        relay (send force to take over), 422 after too many answers that
 *        were not JSON. The Server-Timing header says how long the site
 *        worked on the step.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Rest_Cli' ) ) {

	/**
	 * Local CLI relay route.
	 */
	class Uich_L10n_Rest_Cli {

		/**
		 * Hook in.
		 *
		 * @return void
		 */
		public static function init() {
			add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		}

		/**
		 * Register the route.
		 *
		 * @return void
		 */
		public static function routes() {
			if ( ! class_exists( 'Uich_L10n_Relay' ) ) {
				return; // The pipeline is not loaded (Multilingual is off).
			}
			register_rest_route(
				Uich_L10n_Rest::NS,
				'/l10n/cli/step',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'step' ),
					'permission_callback' => array( 'Uich_L10n_Rest_Work', 'can_manage' ),
					'args'                => array(
						'run'    => array(
							'type'     => 'string',
							'required' => true,
							'pattern'  => '^[A-Za-z0-9_-]{8,64}$',
						),
						'force'  => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'stop'   => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'lang'   => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_key',
						),
						'lane'   => array(
							'type'    => 'integer',
							'default' => 0,
							'minimum' => 0,
							'maximum' => Uich_L10n_Relay::MAX_LANES - 1,
						),
						'lanes'  => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
							'maximum' => Uich_L10n_Relay::MAX_LANES,
						),
						'answer' => array(
							'type'       => 'object',
							'properties' => array(
								'ask'  => array(
									'type'      => 'string',
									'maxLength' => 64,
								),
								'text' => array(
									'type'      => 'string',
									'maxLength' => Uich_L10n_Relay::ANSWER_MAX,
								),
							),
						),
					),
				)
			);
		}

		/**
		 * One relay step.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function step( WP_REST_Request $request ) {
			$began  = microtime( true );
			$args   = array(
				'run'   => (string) $request->get_param( 'run' ),
				'force' => (bool) $request->get_param( 'force' ),
				'stop'  => (bool) $request->get_param( 'stop' ),
				'lang'  => (string) $request->get_param( 'lang' ),
				'lane'  => (int) $request->get_param( 'lane' ),
				'lanes' => (int) $request->get_param( 'lanes' ),
			);
			$answer = $request->get_param( 'answer' );
			if ( is_array( $answer ) && isset( $answer['ask'], $answer['text'] ) ) {
				$args['answer'] = array(
					'ask'  => (string) $answer['ask'],
					'text' => (string) $answer['text'],
				);
			}
			$out = Uich_L10n_Relay::step( $args );
			if ( is_wp_error( $out ) ) {
				return $out;
			}
			$response = rest_ensure_response( $out );
			$response->header( 'Server-Timing', sprintf( 'step;dur=%.0f', ( microtime( true ) - $began ) * 1000 ) );
			return $response;
		}
	}
}
