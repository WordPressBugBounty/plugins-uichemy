<?php
/**
 * UiChemy Multilingual: the Local CLI engine (Pro).
 *
 * Translates with an AI command-line tool (Claude Code, Codex, Gemini CLI,
 * OpenCode) on the site owner's computer, through the UiChemy Agent Bridge.
 * The site never calls that computer: the Multilingual screen relays
 * (Uich_L10n_Relay). A relay step runs the queue for one object; a batch with
 * no answer yet stops the run with Uich_L10n_Cli_Need, which carries the
 * prompt the browser hands the bridge. The next step brings the answer, and
 * the same run, done again, finds it here (each object's batches come out
 * the same way every time; the batches answered before are stored already).
 *
 * Outside a relay step (cron, saves) it answers `uich_l10n_cli_wait`: the
 * texts wait for the next Start, nothing fails and nothing is retried.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Engine_Cli' ) ) {

	/**
	 * Local CLI engine.
	 */
	class Uich_L10n_Engine_Cli implements Uich_L10n_Engine {

		/**
		 * Added to the prompt: a CLI has no structured-output switch.
		 */
		const ANSWER_RULE = "Answer with JSON only (no prose, no code fence) that matches this JSON Schema:\n";

		/**
		 * The relay step's answers while it runs the queue, else null:
		 * { answers: slot => { key => [ source md5, text ] }, skip: slot => { key => true }, limit: int }.
		 * A slot is "answers|type:id:lang" (or "retry|…" for the second try of
		 * texts that came back unchanged).
		 *
		 * @var array|null
		 */
		private static $session = null;

		/**
		 * {@inheritDoc}
		 */
		public function id() {
			return 'cli';
		}

		/**
		 * {@inheritDoc}
		 */
		public function available() {
			if ( ! Uich_L10n_Core::ai_pro() ) { // Pro's plugin active, not a bare constant.
				return new WP_Error( 'uich_l10n_ai_pro', __( 'AI translation is part of UiChemy Pro; without it, you translate texts by hand.', 'uichemy' ) );
			}
			return true;
		}

		/**
		 * Give the engine a relay step's answers (Uich_L10n_Relay).
		 *
		 * @param array $session { answers, skip, limit }.
		 * @return void
		 */
		public static function open( array $session ) {
			self::$session = array(
				'answers' => isset( $session['answers'] ) && is_array( $session['answers'] ) ? $session['answers'] : array(),
				'skip'    => isset( $session['skip'] ) && is_array( $session['skip'] ) ? $session['skip'] : array(),
				'limit'   => isset( $session['limit'] ) ? max( 0, (int) $session['limit'] ) : 0,
			);
		}

		/**
		 * The relay step is over.
		 *
		 * @return void
		 */
		public static function close() {
			self::$session = null;
		}

		/**
		 * The slot of an object and language in the answers.
		 *
		 * @param array $context Engine context (object, lang, retry_unchanged).
		 * @return string
		 */
		public static function slot( array $context ) {
			$object = isset( $context['object'] ) && is_array( $context['object'] ) ? $context['object'] : array();
			$type   = isset( $object['type'] ) ? (string) $object['type'] : '';
			$id     = isset( $object['id'] ) ? (int) $object['id'] : 0;
			$lang   = isset( $context['lang'] ) ? (string) $context['lang'] : '';
			return ( empty( $context['retry_unchanged'] ) ? 'answers' : 'retry' ) . '|' . $type . ':' . $id . ':' . $lang;
		}

		/**
		 * {@inheritDoc}
		 *
		 * @param array<string,string> $units   Key => source value.
		 * @param string               $from    Source locale (e.g. en_US).
		 * @param string               $to      Target locale (e.g. fr_FR).
		 * @param array                $context Glossary, brand and object context (see Uich_L10n_Engine::translate()).
		 * @throws Uich_L10n_Cli_Need When some of the batch has no answer yet (relay step only).
		 */
		public function translate( array $units, $from, $to, array $context ) {
			$ready = $this->available();
			if ( is_wp_error( $ready ) ) {
				return $ready;
			}
			if ( ! $units ) {
				return array();
			}
			if ( null === self::$session ) {
				return new WP_Error( 'uich_l10n_cli_wait', __( 'Waiting for the Local CLI: open UiChemy > Multilingual on the computer that runs the Agent Bridge and click Start.', 'uichemy' ) );
			}
			$slot    = self::slot( $context );
			$known   = isset( self::$session['answers'][ $slot ] ) ? (array) self::$session['answers'][ $slot ] : array();
			$skip    = isset( self::$session['skip'][ $slot ] ) ? (array) self::$session['skip'][ $slot ] : array();
			$out     = array();
			$missing = array();
			foreach ( $units as $key => $source ) {
				$key = (string) $key;
				if ( isset( $known[ $key ] ) && is_array( $known[ $key ] ) && md5( (string) $source ) === $known[ $key ][0] ) {
					$out[ $key ] = (string) $known[ $key ][1];
				} elseif ( ! isset( $skip[ $key ] ) ) {
					$missing[ $key ] = (string) $source; // A skipped text is left out: the queue counts it as refused.
				}
			}
			if ( ! $missing ) {
				return $out;
			}
			if ( self::$session['limit'] > 0 ) {
				$missing = array_slice( $missing, 0, self::$session['limit'], true ); // Smaller after an answer that was not JSON.
			}
			$core   = new Uich_L10n_Engine_Core();
			$ask    = $core->messages( $missing, $from, $to, $context );
			$object = isset( $context['object'] ) && is_array( $context['object'] ) ? $context['object'] : array();
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Data handed to the browser relay as JSON, never printed.
			throw new Uich_L10n_Cli_Need(
				array(
					'slot'    => $slot,
					'object'  => array(
						'type'  => isset( $object['type'] ) ? (string) $object['type'] : '',
						'id'    => isset( $object['id'] ) ? (int) $object['id'] : 0,
						'lang'  => isset( $context['lang'] ) ? (string) $context['lang'] : '',
						// Plain text for the progress line: term names keep their HTML entities.
						'title' => isset( $object['title'] ) ? html_entity_decode( (string) $object['title'], ENT_QUOTES, 'UTF-8' ) : '',
					),
					'units'   => $missing,
					'retry'   => ! empty( $context['retry_unchanged'] ),
					'system'  => $ask['system'],
					'prompt'  => $ask['prompt'] . "\n\n" . self::ANSWER_RULE . wp_json_encode( Uich_L10n_Engine_Core::schema() ),
					'from'    => (string) $from,
					'to'      => (string) $to,
					'context' => $context,
				)
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		/**
		 * One question for the first batches of several small objects in the
		 * same language (Uich_L10n_Relay packs them: one CLI call instead of
		 * one each). Each key gets "@" and the part's number at the end, so
		 * prefixes such as "f:slug" and "fld:" keep their meaning; the map
		 * gives each packed key back its slot and key.
		 *
		 * @param array[] $needs Uich_L10n_Cli_Need::$ask of each part, the first one leads (same language and target).
		 * @return array { units: packed key => source, map: packed key => [ slot, key ], system, prompt }.
		 */
		public static function pack( array $needs ) {
			$units      = array();
			$map        = array();
			$fields     = array();
			$roles      = array();
			$pages      = array();
			$unit_pages = array();
			$context    = isset( $needs[0]['context'] ) && is_array( $needs[0]['context'] ) ? $needs[0]['context'] : array();
			foreach ( array_values( $needs ) as $i => $need ) {
				// Each part's texts stay together, in their page order, under their own page.
				$pages[ $i + 1 ] = isset( $need['context']['page'] ) && is_array( $need['context']['page'] ) ? $need['context']['page'] : array();
				$own_roles       = isset( $need['context']['roles'] ) && is_array( $need['context']['roles'] ) ? $need['context']['roles'] : array();
				foreach ( (array) $need['units'] as $key => $source ) {
					$units[ $key . '@' . $i ]      = (string) $source;
					$map[ $key . '@' . $i ]        = array( (string) $need['slot'], (string) $key );
					$unit_pages[ $key . '@' . $i ] = $i + 1;
					if ( isset( $own_roles[ $key ] ) ) {
						$roles[ $key . '@' . $i ] = $own_roles[ $key ];
					}
				}
				$own = isset( $need['context']['fields'] ) && is_array( $need['context']['fields'] ) ? $need['context']['fields'] : array();
				foreach ( $own as $key => $field ) {
					$fields[ $key . '@' . $i ] = $field;
				}
			}
			unset( $context['examples'], $context['fields'], $context['roles'], $context['page'] ); // Examples are looked up again for all the texts.
			if ( $fields ) {
				$context['fields'] = $fields;
			}
			if ( $roles ) {
				$context['roles'] = $roles;
			}
			if ( count( $needs ) > 1 ) {
				$context['pages']      = $pages;
				$context['unit_pages'] = $unit_pages;
			} elseif ( $pages[1] ) {
				$context['page'] = $pages[1];
			}
			$core = new Uich_L10n_Engine_Core();
			$ask  = $core->messages( $units, (string) $needs[0]['from'], (string) $needs[0]['to'], $context );
			return array(
				'units'  => $units,
				'map'    => $map,
				'system' => $ask['system'],
				'prompt' => $ask['prompt'] . "\n\n" . self::ANSWER_RULE . wp_json_encode( Uich_L10n_Engine_Core::schema() ),
			);
		}

		/**
		 * The translations in a CLI answer. A CLI may wrap the JSON in a code
		 * fence or add a note after it: the first complete JSON object counts.
		 *
		 * @param string $text  Answer text.
		 * @param array  $units key => anything, the keys asked for.
		 * @return array|WP_Error key => text.
		 */
		public static function parse( $text, array $units ) {
			// The fence and note handling is shared with the AI engine (Uich_L10n_Engine_Core::extract_json()).
			return Uich_L10n_Engine_Core::parse_units( $text, $units );
		}
	}
}
