<?php
/**
 * UiChemy Multilingual: translation engine contract.
 *
 * Two engines: `core` (WordPress AI client, wp_ai_client_prompt() with a JSON
 * schema; keys live in core Connectors, never here) and `pseudo` (deterministic,
 * offline, only when the UICHEMY_L10N_PSEUDO constant is true).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! interface_exists( 'Uich_L10n_Engine' ) ) {

	/**
	 * A translation engine.
	 */
	interface Uich_L10n_Engine {

		/**
		 * Stable id, stored with each unit: 'core' or 'pseudo' (<= 20 chars).
		 *
		 * @return string
		 */
		public function id();

		/**
		 * Whether the engine can run now (AI supported and a provider configured,
		 * or the pseudo constant set).
		 *
		 * @return true|WP_Error
		 */
		public function available();

		/**
		 * Translate a batch of units of one object into one language.
		 *
		 * Values are canonical source values (plain text, or inline HTML with bare
		 * tags). The engine must return every key it was given; a missing key is
		 * treated as failed and stays pending. The caller sanitises the output
		 * with Uich_L10n_Text::sanitize() before storing it.
		 *
		 * @param array<string,string> $units   key => source value.
		 * @param string               $from    Source locale (e.g. en_US).
		 * @param string               $to      Target locale (e.g. fr_FR).
		 * @param array                $context {
		 *     glossary: array<int,array{term:string,translation:string|null}>, null = do not translate,
		 *     brand:    string, brand-voice note,
		 *     object:   array{type:string,id:int,title:string},
		 * } Translation context.
		 * @return array<string,string>|WP_Error key => translated value.
		 */
		public function translate( array $units, $from, $to, array $context );
	}
}
