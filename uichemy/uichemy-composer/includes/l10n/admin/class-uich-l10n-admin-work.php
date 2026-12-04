<?php
/**
 * UiChemy Multilingual: style, AI connection, cost, re-translate, runs and the
 * setup wizard.
 *
 * Thin operations over the core classes (Uich_L10n_Style, Uich_L10n_Usage,
 * Uich_L10n_Runs, Uich_L10n_Units) and the pipeline lane (check_ai(),
 * fan_out(), Queue::run()). Pipeline methods that arrive in this
 * round are called through is_callable() with a working fallback, so the
 * screens keep working while that lane lands. Shared by REST and Abilities;
 * callers check permissions first.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Admin_Work' ) ) {

	/**
	 * Site operations: style, estimates, re-translate, runs and the setup wizard.
	 */
	class Uich_L10n_Admin_Work {

		/**
		 * "Translate now": seconds of work per request.
		 */
		const STEP_SECONDS = 15;

		/**
		 * "Translate now": objects per request at most.
		 */
		const STEP_OBJECTS = 8;

		/**
		 * Re-translate without the pipeline's fan-out: objects enqueued inline at most.
		 */
		const INLINE_FANOUT = 2000;

		/*
		 * ------------------------------------------------------------------
		 * Translation style
		 * ------------------------------------------------------------------
		 */

		/**
		 * The style, with what the screen needs around it.
		 *
		 * @return array Uich_L10n_Style::get() + { machine: units translated by the AI }
		 */
		public static function style() {
			$style            = Uich_L10n_Style::get();
			// What "Re-translate with new style" would take (no trashed or switched-off content).
			$style['machine'] = Uich_L10n_Schema::ready() ? Uich_L10n_Units::count( array( 'live' => true ), array( 'machine' ) ) : 0;
			$style['limits']  = array(
				'description'  => Uich_L10n_Style::MAX_DESCRIPTION,
				'instructions' => Uich_L10n_Style::MAX_INSTRUCTIONS,
				'audience_text' => Uich_L10n_Style::MAX_AUDIENCE,
			);
			return $style;
		}

		/**
		 * Save the style.
		 *
		 * @param array $input { description?, instructions?, audience_text?, tone?, audience?, glossary?, learn? }.
		 * @return array|WP_Error style() + { changed: bool }
		 */
		public static function save_style( array $input ) {
			$input  = array_intersect_key( $input, array_flip( array( 'description', 'instructions', 'audience_text', 'tone', 'audience', 'glossary', 'learn' ) ) );
			$before = Uich_L10n_Style::version();
			if ( isset( $input['tone'] ) ) {
				if ( ! is_array( $input['tone'] ) ) {
					return Uich_L10n_Admin_Objects::error( 'uich_l10n_tone', __( 'Tone must be informal, neutral or formal.', 'uichemy' ), 400 );
				}
				foreach ( array_keys( $input['tone'] ) as $code ) {
					if ( null === Uich_L10n_Languages::language( (string) $code, false ) || Uich_L10n_Languages::is_default( (string) $code ) ) {
						return Uich_L10n_Admin_Objects::error( 'uich_l10n_tone', __( 'Unknown language in the tone list.', 'uichemy' ), 400, array( 'code' => (string) $code ) );
					}
				}
			}
			$saved = Uich_L10n_Style::save( $input );
			if ( is_wp_error( $saved ) ) {
				$saved->add_data( array_merge( (array) $saved->get_error_data(), array( 'status' => 400 ) ) );
				return $saved;
			}
			$out            = self::style();
			$out['changed'] = Uich_L10n_Style::version() !== $before;
			return $out;
		}

		/*
		 * ------------------------------------------------------------------
		 * AI engine check
		 * ------------------------------------------------------------------
		 */

		/**
		 * "Check connection" (setup wizard, item 5): one tiny prompt through the
		 * pipeline's check_ai(); without it, the engine's own availability.
		 *
		 * @return array { ok, model, provider, ms, error: {code,message}|null, reason, connectors_url }
		 */
		public static function ai_test() {
			$start  = microtime( true );
			$result = null;
			if ( ! Uich_L10n_Core::active() ) {
				$result = array(
					'ok'    => false,
					'error' => new WP_Error( 'uich_l10n_inactive', __( 'Turn on Multilingual to check the AI engine.', 'uichemy' ) ),
				);
			} elseif ( class_exists( 'Uich_L10n_Pipeline' ) && is_callable( array( 'Uich_L10n_Pipeline', 'check_ai' ) ) ) {
				$result = Uich_L10n_Pipeline::check_ai();
			} else {
				$engine = Uich_L10n_Admin_Service::engine();
				$result = array(
					'ok'    => ! empty( $engine['available'] ),
					'model' => ! empty( $engine['available'] ) && 'pseudo' === $engine['id'] ? 'pseudo' : '',
					'error' => empty( $engine['available'] ) && $engine['error'] ? new WP_Error( (string) $engine['error']['code'], (string) $engine['error']['message'] ) : null,
				);
			}
			$check = self::check_out( is_array( $result ) ? $result : array( 'ok' => false ) );
			if ( ! isset( $result['ms'] ) ) {
				$check['ms'] = (int) round( ( microtime( true ) - $start ) * 1000 );
			}
			Uich_L10n_Usage::remember_check(
				array(
					'ok'       => $check['ok'],
					'model'    => $check['model'],
					'provider' => $check['provider'],
					'ms'       => $check['ms'],
					'error'    => $check['error'] ? $check['error']['code'] : '',
				)
			);
			$check['connectors_url'] = admin_url( 'options-connectors.php' );
			return $check;
		}

		/**
		 * A connection check as the screen reads it.
		 *
		 * @param array $check { ok, model?, provider?, ms?, error?: WP_Error|string|array, at? }.
		 * @return array { ok, model, provider, ms, at, error: {code,message}|null, reason }
		 */
		private static function check_out( array $check ) {
			$error = isset( $check['error'] ) ? $check['error'] : null;
			$code  = '';
			$msg   = '';
			if ( is_wp_error( $error ) ) {
				$code = (string) $error->get_error_code();
				$msg  = (string) $error->get_error_message();
			} elseif ( is_array( $error ) ) {
				$code = isset( $error['code'] ) ? (string) $error['code'] : '';
				$msg  = isset( $error['message'] ) ? (string) $error['message'] : '';
			} elseif ( is_string( $error ) && '' !== $error ) {
				// A stored check keeps the code; a pipeline answer may give a code or a message.
				if ( preg_match( '/^[a-z0-9_]+$/', $error ) ) {
					$code = $error;
				} else {
					$msg = $error;
				}
			}
			if ( isset( $check['code'] ) && '' === $code ) {
				$code = (string) $check['code'];
			}
			$ok = ! empty( $check['ok'] );
			if ( ! $ok && '' === $code && '' === $msg ) {
				$code = 'uich_l10n_ai_no_provider';
			}
			return array(
				'ok'       => $ok,
				'model'    => isset( $check['model'] ) ? (string) $check['model'] : '',
				'provider' => isset( $check['provider'] ) ? (string) $check['provider'] : '',
				'ms'       => isset( $check['ms'] ) ? (int) $check['ms'] : 0,
				'at'       => ! empty( $check['at'] ) ? gmdate( 'c', (int) $check['at'] ) : gmdate( 'c' ),
				'error'    => $ok ? null : array(
					'code'    => $code,
					'message' => $msg,
				),
				'reason'   => $ok ? '' : Uich_L10n_Admin_Service::plain_reason( $code, $msg ),
			);
		}

		/*
		 * ------------------------------------------------------------------
		 * Estimate and scan
		 * ------------------------------------------------------------------
		 */

		/**
		 * The size of some work.
		 *
		 * @param string $kind  'site' (what waits: pending + stale) | 'retranslate' (AI translations).
		 * @param array  $scope { lang? } or { type, id, lang? } (a resolved object).
		 * @return array { kind, units, chars, unknown, words, languages }
		 */
		public static function estimate( $kind, array $scope ) {
			$states = 'retranslate' === $kind ? array( 'machine' ) : array( 'pending', 'stale' );
			$work   = Uich_L10n_Schema::ready() ? Uich_L10n_Units::chars( $scope, $states ) : array(
				'units'   => 0,
				'chars'   => 0,
				'unknown' => 0,
			);
			$langs  = ! empty( $scope['lang'] ) ? 1 : max( 1, count( Uich_L10n_Languages::secondary() ) );
			return array(
				'kind'      => 'retranslate' === $kind ? 'retranslate' : 'site',
				'units'     => (int) $work['units'],
				'chars'     => (int) $work['chars'],
				'unknown'   => (int) $work['unknown'],
				// Words of original text per language: about 6 characters a word.
				'words'     => (int) round( $work['chars'] / 6 / $langs ),
				'languages' => $langs,
			);
		}

		/**
		 * What is left to translate in some languages: texts not translated yet (or whose
		 * original changed) per language, and per kind of content (Pages, Doctors, Site text…),
		 * most first.
		 * Pages set to "Don't translate", trashed content and post types switched off are left
		 * out, as in the coverage.
		 *
		 * @param string[] $langs Language codes (checked).
		 * @param bool     $again "Translate again": count the AI's own translations instead (what
		 *                        Translate again would redo), not what waits.
		 * @return array { langs: { code: { units, words } }, kinds: [ { kind, label, objects, langs: { code: n }, total } ] }
		 */
		public static function left_to_translate( array $langs, $again = false ) {
			global $wpdb;
			$out = array(
				'langs' => array(),
				'kinds' => array(),
			);
			foreach ( $langs as $code ) {
				$out['langs'][ (string) $code ] = array(
					'units' => 0,
					'words' => 0,
				);
			}
			if ( ! $langs || ! Uich_L10n_Schema::ready() ) {
				return $out;
			}
			$units  = Uich_L10n_Schema::units_table();
			$where  = ( $again ? "u.state = 'machine'" : "u.state IN ('pending','stale')" ) . " AND u.lang IN (" . implode( ',', array_fill( 0, count( $langs ), '%s' ) ) . ')'
				. " AND ( u.object_type NOT IN ('post','term') OR ( p.ID IS NOT NULL AND p.post_status NOT IN ('trash','auto-draft') ) OR t.term_id IS NOT NULL )";
			$params = array_values( $langs );
			if ( is_callable( array( 'Uich_L10n_Units', 'included' ) ) ) {
				list( $where, $params ) = Uich_L10n_Units::included( array( $where, $params ), array(), 'u.' );
			}
			$off = Uich_L10n_Admin_Service::off_post_types();
			if ( $off ) {
				$where .= " AND NOT ( u.object_type = 'post' AND p.post_type IN (" . implode( ',', array_fill( 0, count( $off ), '%s' ) ) . ') )';
				$params = array_merge( $params, $off );
			}
			if ( ! Uich_L10n_Languages::site_text() ) {
				$where .= " AND u.object_type <> 'option'"; // Site text is switched off.
			}
			$sql  = "SELECT u.object_type, u.object_id, u.lang, COUNT(*) AS n, SUM(CHAR_LENGTH(u.source)) AS c FROM {$units} u
				LEFT JOIN {$wpdb->posts} p ON u.object_type = 'post' AND p.ID = u.object_id
				LEFT JOIN {$wpdb->terms} t ON u.object_type = 'term' AND t.term_id = u.object_id
				WHERE {$where}
				GROUP BY u.object_type, u.object_id, u.lang";
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Table names and placeholders only.
			$by   = array();
			foreach ( (array) $rows as $row ) {
				$lang = (string) $row['lang'];
				$n    = (int) $row['n'];
				$ref  = $row['object_type'] . ':' . (int) $row['object_id'];
				if ( isset( $out['langs'][ $lang ] ) ) {
					$out['langs'][ $lang ]['units'] += $n;
					$out['langs'][ $lang ]['words'] += (int) round( (int) $row['c'] / 6 );
				}
				if ( ! isset( $by[ $ref ] ) ) {
					$by[ $ref ] = array(
						'type'  => (string) $row['object_type'],
						'id'    => (int) $row['object_id'],
						'langs' => array(),
						'total' => 0,
					);
				}
				$by[ $ref ]['langs'][ $lang ] = $n;
				$by[ $ref ]['total']         += $n;
			}
			// One row per kind of content (Doctors, Pages, Site text…), its pages and items inside
			// (Translate site lists them on demand, to pick one by one).
			$kinds = array();
			foreach ( $by as $item ) {
				$kind = Uich_L10n_Admin_Service::kind_of( $item['type'], $item['id'] );
				$key  = $kind['kind'];
				if ( ! isset( $kinds[ $key ] ) ) {
					$kinds[ $key ] = array(
						'kind'    => $key,
						'label'   => $kind['label'],
						'objects' => 0,
						'langs'   => array(),
						'total'   => 0,
						'items'   => array(),
					);
				}
				++$kinds[ $key ]['objects'];
				$kinds[ $key ]['items'][] = array(
					'ref'   => $item['type'] . ':' . $item['id'],
					'title' => self::item_title( $item['type'], $item['id'] ),
					'langs' => $item['langs'],
					'total' => $item['total'],
				);
				foreach ( $item['langs'] as $lang => $n ) {
					$kinds[ $key ]['langs'][ $lang ] = ( $kinds[ $key ]['langs'][ $lang ] ?? 0 ) + $n;
				}
				$kinds[ $key ]['total'] += $item['total'];
			}
			uasort(
				$kinds,
				function ( $a, $b ) {
					return $b['total'] - $a['total'];
				}
			);
			foreach ( $kinds as $key => $kind ) {
				usort(
					$kinds[ $key ]['items'],
					function ( $a, $b ) {
						return $b['total'] - $a['total'];
					}
				);
				$kinds[ $key ]['items'] = array_slice( $kinds[ $key ]['items'], 0, self::ITEMS_MAX );
			}
			$out['kinds']    = array_values( $kinds );
			$out['progress'] = self::kind_progress( $langs );
			return $out;
		}

		/**
		 * Most pages or items listed per kind in left_to_translate().
		 */
		const ITEMS_MAX = 300;

		/**
		 * A page's or item's name for Translate site's list.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @return string
		 */
		private static function item_title( $type, $id ) {
			if ( 'post' === $type ) {
				$title = html_entity_decode( wp_strip_all_tags( get_the_title( (int) $id ) ), ENT_QUOTES, 'UTF-8' );
				return '' !== trim( $title ) ? $title : __( '(no title)', 'uichemy' );
			}
			if ( 'term' === $type ) {
				$term = get_term( (int) $id );
				return $term instanceof WP_Term ? html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) : '';
			}
			return 'option' === $type ? __( 'Site title and tagline', 'uichemy' ) : __( 'Theme and plugin text', 'uichemy' );
		}

		/**
		 * How far each kind of content is in each language: every text, and those translated
		 * (by the AI, approved, edited by a person, or waiting for review), as the coverage counts
		 * them. Kinds in the order of their size.
		 *
		 * @param string[] $langs Language codes (checked).
		 * @return array[] { kind, label, langs: { code: { all, done } }, all }
		 */
		public static function kind_progress( array $langs ) {
			global $wpdb;
			if ( ! $langs || ! Uich_L10n_Schema::ready() ) {
				return array();
			}
			$units  = Uich_L10n_Schema::units_table();
			$where  = 'u.lang IN (' . implode( ',', array_fill( 0, count( $langs ), '%s' ) ) . ')'
				. " AND ( u.object_type NOT IN ('post','term') OR ( p.ID IS NOT NULL AND p.post_status NOT IN ('trash','auto-draft') ) OR t.term_id IS NOT NULL )";
			$params = array_values( $langs );
			if ( is_callable( array( 'Uich_L10n_Units', 'included' ) ) ) {
				list( $where, $params ) = Uich_L10n_Units::included( array( $where, $params ), array(), 'u.' );
			}
			$off = Uich_L10n_Admin_Service::off_post_types();
			if ( $off ) {
				$where .= " AND NOT ( u.object_type = 'post' AND p.post_type IN (" . implode( ',', array_fill( 0, count( $off ), '%s' ) ) . ') )';
				$params = array_merge( $params, $off );
			}
			if ( ! Uich_L10n_Languages::site_text() ) {
				$where .= " AND u.object_type <> 'option'"; // Site text is switched off.
			}
			$sql  = "SELECT u.object_type, u.object_id, u.lang, SUM( u.state IN ('machine','reviewed','human','review') ) AS done, COUNT(*) AS n FROM {$units} u
				LEFT JOIN {$wpdb->posts} p ON u.object_type = 'post' AND p.ID = u.object_id
				LEFT JOIN {$wpdb->terms} t ON u.object_type = 'term' AND t.term_id = u.object_id
				WHERE {$where}
				GROUP BY u.object_type, u.object_id, u.lang";
			$rows  = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Table names and placeholders only.
			$kinds = array();
			$memo  = array();
			foreach ( (array) $rows as $row ) {
				$ref = $row['object_type'] . ':' . (int) $row['object_id'];
				if ( ! isset( $memo[ $ref ] ) ) {
					$memo[ $ref ] = Uich_L10n_Admin_Service::kind_of( (string) $row['object_type'], (int) $row['object_id'] );
				}
				$key  = $memo[ $ref ]['kind'];
				$lang = (string) $row['lang'];
				if ( ! isset( $kinds[ $key ] ) ) {
					$kinds[ $key ] = array(
						'kind'  => $key,
						'label' => $memo[ $ref ]['label'],
						'langs' => array(),
						'all'   => 0,
					);
				}
				if ( ! isset( $kinds[ $key ]['langs'][ $lang ] ) ) {
					$kinds[ $key ]['langs'][ $lang ] = array(
						'all'  => 0,
						'done' => 0,
					);
				}
				$kinds[ $key ]['langs'][ $lang ]['all']  += (int) $row['n'];
				$kinds[ $key ]['langs'][ $lang ]['done'] += (int) $row['done'];
				$kinds[ $key ]['all']                    += (int) $row['n'];
			}
			uasort(
				$kinds,
				function ( $a, $b ) {
					return $b['all'] - $a['all'];
				}
			);
			return array_values( $kinds );
		}

		/*
		 * ------------------------------------------------------------------
		 * Re-translate with new style, runs, "Translate now" (items 3, 5)
		 * ------------------------------------------------------------------
		 */

		/**
		 * A scope from request input, checked: site ({}), one language ({lang}),
		 * one object ({type, id, lang?}).
		 *
		 * @param mixed $scope Input.
		 * @return array|WP_Error
		 */
		public static function scope( $scope ) {
			$scope = is_array( $scope ) ? $scope : array();
			$out   = array();
			if ( ! empty( $scope['lang'] ) ) {
				$langs = Uich_L10n_Admin_Objects::langs( array( (string) $scope['lang'] ), false );
				if ( is_wp_error( $langs ) ) {
					return $langs;
				}
				$out['lang'] = $langs[0];
			}
			if ( ! empty( $scope['type'] ) ) {
				$obj = Uich_L10n_Admin_Objects::resolve( (string) $scope['type'], isset( $scope['id'] ) ? (int) $scope['id'] : 0 );
				if ( is_wp_error( $obj ) ) {
					return $obj;
				}
				$out['type'] = $obj['type'];
				$out['id']   = $obj['id'];
			}
			return $out;
		}

		/**
		 * Whether a scope names one object.
		 *
		 * @param mixed $scope Scope input.
		 * @return bool
		 */
		public static function is_object_scope( $scope ) {
			return is_array( $scope ) && ! empty( $scope['type'] );
		}

		/**
		 * "Re-translate with new style": AI translations in the scope are translated
		 * again; texts a person wrote, approved or must review are kept.
		 *
		 * @param array $scope   Checked scope (scope()).
		 * @param bool  $confirm false: only the estimate. true: mark, start the run, queue.
		 * @return array { marked, estimate, run|null, queued }
		 */
		public static function retranslate( array $scope, $confirm ) {
			$estimate = self::estimate( 'retranslate', $scope );
			if ( ! $confirm ) {
				return array(
					'marked'   => 0,
					'estimate' => $estimate,
					'run'      => null,
					'queued'   => 0,
				);
			}
			if ( Uich_L10n_Admin_Service::needs_pro() ) {
				return Uich_L10n_Admin_Service::pro_error(); // Without Pro nothing would translate them: the run would never end.
			}
			Uich_L10n_Units::release_scope( $scope ); // Re-translate by someone who may: what it covers is no longer held.
			$marks  = array();
			$marked = Uich_L10n_Units::mark_retranslate( $scope, $marks );
			$run    = null;
			$queued = 0;
			if ( $marked > 0 ) {
				Uich_L10n_Runs::start( 'retranslate', $scope, $marked, array(), $marks );
				$queued = self::fan_out( $scope, array( 'stale' ) );
				$run    = Uich_L10n_Runs::current();
			}
			return array(
				'marked'   => $marked,
				'estimate' => $estimate,
				'run'      => $run,
				'queued'   => $queued,
			);
		}

		/**
		 * Queue a job per object and language with work in a scope: the pipeline's
		 * fan_out() (background, in pages) when it exists, else inline.
		 *
		 * @param array    $scope  Scope.
		 * @param string[] $states States.
		 * @return int Jobs handed over (the fan-out counts as 1).
		 */
		public static function fan_out( array $scope, array $states ) {
			if ( class_exists( 'Uich_L10n_Queue' ) && is_callable( array( 'Uich_L10n_Queue', 'fan_out' ) ) ) {
				$r = Uich_L10n_Queue::fan_out( $scope, $states );
				if ( is_array( $r ) ) {
					return isset( $r['objects'] ) ? (int) $r['objects'] : ( isset( $r['queued'] ) ? (int) $r['queued'] : 0 );
				}
				return (int) $r;
			}
			$after = '';
			$n     = 0;
			do {
				$page = Uich_L10n_Units::objects( $scope, $states, $after, 200 );
				foreach ( $page['objects'] as $obj ) {
					if ( true === Uich_L10n_Admin_Objects::enqueue( $obj['type'], $obj['id'], $obj['lang'] ) ) {
						++$n;
					}
				}
				$after = $page['next'];
			} while ( '' !== $after && $n < self::INLINE_FANOUT );
			return $n;
		}

		/**
		 * A run older than this with nothing in the queue is "stuck" (seconds).
		 */
		const STUCK_AFTER = 120;

		/**
		 * The current and last run.
		 *
		 * `stuck`: a run is going and no job is waiting for it (nothing will move
		 * it forward); the screen offers "Stop this run".
		 *
		 * @return array { current, last, jobs, stuck, cli }
		 */
		public static function run() {
			$jobs = null;
			if ( class_exists( 'Uich_L10n_Queue' ) && is_callable( array( 'Uich_L10n_Queue', 'jobs_count' ) ) ) {
				$jobs = (int) Uich_L10n_Queue::jobs_count();
			}
			$current = Uich_L10n_Schema::current() ? Uich_L10n_Runs::current() : null;
			if ( is_array( $current ) && ! empty( $current['finished'] ) ) {
				$current = null; // Runs::current() moved it to `last` just now.
			}
			$cli   = class_exists( 'Uich_L10n_Pipeline' ) && is_callable( array( 'Uich_L10n_Pipeline', 'engine' ) ) && Uich_L10n_Pipeline::engine() instanceof Uich_L10n_Engine_Cli
				&& true === Uich_L10n_Pipeline::engine()->available(); // Without Pro there is no Start to point at.
			/** This filter is documented in includes/l10n/core/class-uich-l10n-runs.php */
			$stuck = is_array( $current ) && 0 === $jobs && ! self::fanout_waiting()
				&& (int) $current['remaining'] > 0 && time() - (int) ( isset( $current['moved'] ) ? $current['moved'] : $current['started'] ) >= self::STUCK_AFTER
				&& ! apply_filters( 'uichemy/l10n/run_busy', false, $current ); // A Local CLI relay at work.
			return array(
				'current'   => $current,
				'last'      => self::run_out( Uich_L10n_Runs::last() ),
				'jobs'      => $jobs,
				'stuck'     => $stuck,
				// Local CLI engine: texts wait for a relay (Start under Local CLI on Overview), not for jobs.
				'cli'       => $cli,
			);
		}

		/**
		 * A finished run with its note: '' | leftover | stalled | stopped, and the
		 * texts left (core fills both; older runs have neither).
		 *
		 * @param array|null $run Run.
		 * @return array|null
		 */
		private static function run_out( $run ) {
			if ( ! is_array( $run ) ) {
				return null;
			}
			$run['note']     = isset( $run['note'] ) ? (string) $run['note'] : '';
			$run['leftover'] = isset( $run['leftover'] ) ? (int) $run['leftover'] : 0;
			$run['removed']  = isset( $run['removed'] ) ? (int) $run['removed'] : 0;
			return $run;
		}

		/**
		 * Whether the pipeline's fan-out job is still queueing objects.
		 *
		 * @return bool
		 */
		private static function fanout_waiting() {
			$hook = class_exists( 'Uich_L10n_Queue' ) && defined( 'Uich_L10n_Queue::FANOUT_HOOK' ) ? Uich_L10n_Queue::FANOUT_HOOK : 'uich_l10n_fanout';
			if ( function_exists( 'as_has_scheduled_action' ) && did_action( 'action_scheduler_init' ) && as_has_scheduled_action( $hook ) ) {
				return true;
			}
			return false !== wp_next_scheduled( $hook ) || self::cron_has( $hook );
		}

		/**
		 * Whether WP-Cron holds an event of a hook with any arguments.
		 *
		 * @param string $hook Hook.
		 * @return bool
		 */
		private static function cron_has( $hook ) {
			foreach ( (array) _get_cron_array() as $hooks ) {
				if ( isset( $hooks[ $hook ] ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * "Stop this run": the run ends now (texts already translated stay; what
		 * was not translated keeps waiting and is listed as not translated).
		 *
		 * @return array run() + { stopped: run|null }
		 */
		public static function stop() {
			$stopped = null;
			if ( is_callable( array( 'Uich_L10n_Runs', 'stop' ) ) ) {
				$stopped = Uich_L10n_Runs::stop( 'stopped' );
			} else {
				$current = Uich_L10n_Runs::current();
				if ( is_array( $current ) && empty( $current['finished'] ) ) {
					$stopped = $current + array(
						'note'     => 'stopped',
						'leftover' => (int) $current['remaining'],
					);
				}
				Uich_L10n_Runs::clear();
			}
			$out            = self::run();
			$out['stopped'] = self::run_out( $stopped );
			return $out;
		}

		/**
		 * Texts still waiting in a scope.
		 *
		 * @param array $scope Scope.
		 * @return int
		 */
		private static function remaining( array $scope ) {
			return Uich_L10n_Schema::ready() ? Uich_L10n_Units::count( array_merge( $scope, array( 'unheld' => true ) ), array( 'pending', 'stale' ) ) : 0;
		}

		/**
		 * "Translate now": run a few waiting jobs in this request, for sites where
		 * WP-Cron rarely runs. Each job runs through the queue's own run() (as no
		 * user). Stops at the time limit or the first engine error.
		 *
		 * `stalled`: jobs ran but no text was translated and nothing less waits, so
		 * another step would do the same; the screen stops "Translate now".
		 * Texts held for an Editor are not work here: `held` counts them and
		 * `note` says so in plain words.
		 *
		 * @return array run() + { ran, translated, progress, stalled, held, note, error: {code, reason}|null }
		 */
		public static function step() {
			$out = array(
				'ran'        => 0,
				'translated' => 0,
				'progress'   => 0,
				'stalled'    => false,
				'error'      => null,
			);
			if ( ! class_exists( 'Uich_L10n_Queue' ) || ! is_callable( array( 'Uich_L10n_Queue', 'run' ) ) ) {
				$out['error'] = array(
					'code'   => 'uich_l10n_missing',
					'reason' => __( 'The translation queue is not loaded.', 'uichemy' ),
				);
				return array_merge( self::run(), $out );
			}
			$current = Uich_L10n_Runs::current();
			$scope   = $current && empty( $current['finished'] ) ? (array) $current['scope'] : array();
			$before  = self::remaining( $scope );
			$start   = microtime( true );
			$page    = Uich_L10n_Units::objects( $scope, array( 'pending', 'stale' ), '', self::STEP_OBJECTS );
			foreach ( $page['objects'] as $obj ) {
				if ( microtime( true ) - $start > self::STEP_SECONDS ) {
					break;
				}
				$result = Uich_L10n_Queue::run( $obj['type'], $obj['id'], $obj['lang'] );
				++$out['ran'];
				$error = is_wp_error( $result ) ? $result : null;
				if ( ! $error && is_array( $result ) && ! empty( $result['error'] ) ) {
					// The queue reports "code: message".
					$parts = explode( ': ', (string) $result['error'], 2 );
					$error = is_wp_error( $result['error'] ) ? $result['error'] : new WP_Error( $parts[0], isset( $parts[1] ) ? $parts[1] : '' );
				}
				if ( is_array( $result ) && isset( $result['translated'] ) ) {
					$out['translated'] += (int) $result['translated'];
				}
				if ( $error && 'uich_l10n_busy' === $error->get_error_code() ) {
					--$out['ran']; // A background job is translating it now (not a stall).
					continue;
				}
				if ( $error ) {
					$out['error'] = array(
						'code'   => (string) $error->get_error_code(),
						'reason' => Uich_L10n_Admin_Service::plain_reason( (string) $error->get_error_code(), (string) $error->get_error_message() ),
					);
					break;
				}
			}
			$after           = self::remaining( $scope );
			$out['progress'] = max( 0, $before - $after );
			$out['stalled']  = $out['ran'] > 0 && 0 === $out['translated'] && 0 === $out['progress'] && $after > 0;
			$out['held']     = Uich_L10n_Units::held_count( $scope );
			$out['note']     = self::held_note( $out['held'] );
			return array_merge( self::run(), $out );
		}

		/**
		 * "N texts wait for an Editor." ('' for none).
		 *
		 * @param int $held Held texts.
		 * @return string
		 */
		public static function held_note( $held ) {
			if ( $held <= 0 ) {
				return '';
			}
			/* translators: %d: number of texts. */
			return sprintf( _n( '%d text waits for an Editor: it was changed by someone who cannot translate with AI.', '%d texts wait for an Editor: they were changed by someone who cannot translate with AI.', (int) $held, 'uichemy' ), (int) $held );
		}

		/*
		 * ------------------------------------------------------------------
		 * Setup wizard
		 * ------------------------------------------------------------------
		 */

		/**
		 * Wizard state.
		 *
		 * @return array { languages, engine:{available,error,id}, check, connectors_url, estimate|null, done, cron }
		 */
		public static function setup() {
			$config = Uich_L10n_Usage::config();
			$langs  = array_values( Uich_L10n_Languages::secondary( false ) );
			$engine = Uich_L10n_Admin_Service::engine();
			$ready  = Uich_L10n_Core::active() && Uich_L10n_Schema::ready();
			return array(
				'active'         => Uich_L10n_Core::active(),
				'languages'      => $langs,
				'engine'         => array(
					'id'        => (string) $engine['id'],
					'available' => (bool) $engine['available'],
					'error'     => $engine['error'],
					'upgrade'   => isset( $engine['upgrade'] ) ? (string) $engine['upgrade'] : '',
					// The WordPress AI connector's models and the one picked (Connect AI step).
					'models'    => isset( $engine['models'] ) ? $engine['models'] : array(),
					'model'     => isset( $engine['model'] ) ? (string) $engine['model'] : '',
				),
				'check'          => $config['check'] ? self::check_out( $config['check'] ) : null,
				'connectors_url' => admin_url( 'options-connectors.php' ),
				'estimate'       => $ready && $langs ? self::estimate( 'site', array() ) : null,
				'done'           => ! empty( $config['setup'] ),
				// When this setup began (0: not yet). A browser tab that kept the step of an
				// earlier setup starts again on the intro when this changes.
				'started'        => (int) $config['setup_started'],
				'cron'           => array(
					'disabled'  => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
					'scheduler' => class_exists( 'Uich_L10n_Queue' ) && is_callable( array( 'Uich_L10n_Queue', 'scheduler' ) ) && Uich_L10n_Queue::scheduler(),
				),
			);
		}

		/**
		 * Mark the wizard finished (or skipped).
		 *
		 * @return array setup()
		 */
		public static function finish_setup() {
			Uich_L10n_Usage::save_config( array( 'setup' => true ) );
			return self::setup();
		}

		/**
		 * Mark the wizard opened (once; nothing when it was finished before): from now on
		 * the site counts as set up only when the wizard is finished or skipped, not as soon
		 * as its first step added a language.
		 *
		 * @return array setup()
		 */
		public static function start_setup() {
			$config = Uich_L10n_Usage::config();
			if ( empty( $config['setup'] ) && empty( $config['setup_started'] ) ) {
				Uich_L10n_Usage::save_config( array( 'setup_started' => true ) );
			}
			return self::setup();
		}
	}
}
