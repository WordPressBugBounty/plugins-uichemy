<?php
/**
 * UiChemy Multilingual: the pseudo engine for development and QA.
 *
 * Only when `UICHEMY_L10N_PSEUDO` is true. Deterministic and offline: puts
 * "[{code}] " before the first text run of every unit and keeps every tag, so a
 * page shows at a glance which text went through the pipeline. Slugs are kept
 * as they are (the page writer makes a language's slug from the translated
 * title). A unit with no text of its own (only
 * Twig output, tags and punctuation, e.g. a loop's `{{ p.title }}`) is kept as
 * it is: the value Twig prints is translated where it comes from, and a
 * marker there would show twice ("[fr] [fr] Title"). For the same reason
 * the marker goes before the first run of the unit's OWN text (a letter or a
 * digit outside Twig spans and tags), never before Twig output that opens the
 * unit: "{{ p.title }} Oak Bank" -> "{{ p.title }} [fr] Oak Bank".
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Engine_Pseudo' ) ) {

	/**
	 * Pseudo engine.
	 */
	class Uich_L10n_Engine_Pseudo implements Uich_L10n_Engine {

		/**
		 * {@inheritDoc}
		 */
		public function id() {
			return 'pseudo';
		}

		/**
		 * {@inheritDoc}
		 */
		public function available() {
			if ( defined( 'UICHEMY_L10N_PSEUDO' ) && true === UICHEMY_L10N_PSEUDO ) {
				return true;
			}
			return new WP_Error( 'uich_l10n_pseudo_off', __( 'The pseudo engine needs the UICHEMY_L10N_PSEUDO constant (development sites only).', 'uichemy' ) );
		}

		/**
		 * {@inheritDoc}
		 *
		 * @param array<string,string> $units   Key => source value.
		 * @param string               $from    Source locale (e.g. en_US).
		 * @param string               $to      Target locale (e.g. fr_FR).
		 * @param array                $context Glossary, brand and object context (see Uich_L10n_Engine::translate()).
		 */
		public function translate( array $units, $from, $to, array $context ) {
			$ready = $this->available();
			if ( is_wp_error( $ready ) ) {
				return $ready;
			}
			$code   = ! empty( $context['lang'] ) ? (string) $context['lang'] : strtolower( substr( (string) $to, 0, 2 ) );
			$prefix = '[' . $code . '] ';
			$out    = array();
			foreach ( $units as $key => $value ) {
				$out[ $key ] = 'f:slug' === $key ? (string) $value : self::mark( (string) $value, $prefix );
			}
			return $out;
		}

		/**
		 * Connection test (setup wizard): no provider is called; the model
		 * stays unnamed so a real model a check named before is kept.
		 *
		 * @param string $to   Target locale.
		 * @param string $name Target language name.
		 * @return array { ok, model, provider, ms, error, code }
		 */
		public function check( $to, $name = '' ) {
			$ready = $this->available();
			return array(
				'ok'       => true === $ready,
				'model'    => '',
				'provider' => 'pseudo',
				'ms'       => 0,
				'error'    => is_wp_error( $ready ) ? $ready->get_error_message() : '',
				'code'     => is_wp_error( $ready ) ? $ready->get_error_code() : '',
			);
		}

		/**
		 * Twig spans: output, statements, comments.
		 */
		const TWIG = '\{\{.*?\}\}|\{%.*?%\}|\{#.*?#\}';

		/**
		 * Insert the prefix before the first run of text of the unit's own: the
		 * first run between tags and Twig spans that holds a letter or a digit
		 * (Twig output is never marked here, its value is marked where it
		 * comes from).
		 *
		 * @param string $value  Value.
		 * @param string $prefix Prefix.
		 * @return string
		 */
		private static function mark( $value, $prefix ) {
			if ( ! self::has_text( $value ) ) {
				return $value;
			}
			$offset = 0;
			$skip   = '/' . self::TWIG . '|' . substr( Uich_L10n_Text::TAG, 1, -1 ) . '/s';
			if ( preg_match_all( $skip, $value, $matches, PREG_OFFSET_CAPTURE ) ) {
				foreach ( $matches[0] as $m ) {
					if ( self::is_text( substr( $value, $offset, $m[1] - $offset ) ) ) {
						break;
					}
					$offset = $m[1] + strlen( $m[0] );
				}
			}
			$lead = strlen( substr( $value, $offset ) ) - strlen( ltrim( substr( $value, $offset ) ) );
			return substr( $value, 0, $offset + $lead ) . $prefix . substr( $value, $offset + $lead );
		}

		/**
		 * Whether a run between tags and Twig spans holds a letter or a digit.
		 *
		 * @param string $run Run.
		 * @return bool
		 */
		private static function is_text( $run ) {
			return '' !== trim( $run ) && (bool) preg_match( '/[\p{L}\p{N}]/u', html_entity_decode( $run, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		}

		/**
		 * Whether a value has text of its own: a letter or digit outside Twig
		 * spans (`{{ }}`, `{% %}`, `{# #}`) and tags.
		 *
		 * @param string $value Value.
		 * @return bool
		 */
		private static function has_text( $value ) {
			$rest = preg_replace( '/' . self::TWIG . '/s', '', (string) $value );
			$rest = html_entity_decode( wp_strip_all_tags( (string) $rest ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			return (bool) preg_match( '/[\p{L}\p{N}]/u', $rest );
		}
	}
}
