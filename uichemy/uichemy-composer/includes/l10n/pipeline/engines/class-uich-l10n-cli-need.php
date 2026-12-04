<?php
/**
 * UiChemy Multilingual: a batch waits for the Local CLI (Uich_L10n_Engine_Cli).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Cli_Need' ) ) {

	/**
	 * A batch waits for an answer from the local CLI.
	 */
	class Uich_L10n_Cli_Need extends Exception {

		/**
		 * The question: { slot, object: { type, id, lang, title }, units: key => source, retry, system,
		 * prompt, from, to, context } (from, to and context let the relay pack several).
		 *
		 * @var array
		 */
		public $ask;

		/**
		 * Constructor.
		 *
		 * @param array $ask The question.
		 */
		public function __construct( array $ask ) {
			parent::__construct( 'A batch waits for the local CLI.' );
			$this->ask = $ask;
		}
	}
}
