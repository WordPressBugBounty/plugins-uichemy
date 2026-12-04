<?php
/**
 * UiChemy Multilingual: progress of a long translation run.
 *
 * "Translate site" and "Re-translate with new style" queue many jobs; the
 * screen shows how far they are. One run at a time, in the NON-autoloaded
 * option `uich_l10n_runs` = { current: run|null, last: run|null }, where
 *     run = { id, kind: 'site'|'retranslate', scope: { lang?, type?, id? },
 *             units, started, user, style_v, estimate }
 * Progress is read from the units table: units of the scope still pending or
 * stale. A run whose remaining count reaches 0 moves to `last` on read.
 *
 * A run always ends. Units no job can produce (an engine that keeps
 * leaving a text out, a value the safety checks refuse every time) would
 * otherwise hold it at "315 of 320" for ever, so a run also ends, on read:
 *   - note 'leftover': no translation job is waiting or running (filter
 *     `uichemy/l10n/run_busy`) and the remaining count has not dropped for
 *     IDLE_STOP seconds;
 *   - note 'stalled' (safety stop): the remaining count has not dropped for
 *     STALL_STOP seconds, jobs or not (a site whose scheduled tasks never run);
 *   - note 'stopped': a person stopped it (stop()). A stopped 'retranslate'
 *     run puts the texts it marked and no job re-translated yet back to
 *     `machine` (option `uich_l10n_run_marks`, Uich_L10n_Units::unmark_retranslate()),
 *     so stopping does not leave every machine translation outdated.
 * An ended run carries `ended`, `note` ('' when everything was translated)
 * and `leftover` (units still waiting when it ended). Jobs already queued
 * still run; the units stay in the Translations list.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Runs' ) ) {

	/**
	 * Runs.
	 */
	class Uich_L10n_Runs {

		/**
		 * Option.
		 */
		const OPTION = 'uich_l10n_runs';

		/**
		 * Option (never autoloaded): the rows a 'retranslate' run marked
		 * { run: run id, data: packed row ID => fingerprint pairs }.
		 */
		const MARKS = 'uich_l10n_run_marks';

		/**
		 * Kinds.
		 */
		const KINDS = array( 'site', 'retranslate' );

		/**
		 * Seconds without progress, and with no job waiting or running, after
		 * which a run ends with its leftovers.
		 */
		const IDLE_STOP = 300;

		/**
		 * Seconds without progress after which a run ends whatever the queue
		 * says (safety stop).
		 */
		const STALL_STOP = 21600;

		/**
		 * Record a new run (replaces the current one).
		 *
		 * @param string $kind     site | retranslate.
		 * @param array  $scope    { lang?, type?, id? }.
		 * @param int    $units    Units the run will translate.
		 * @param array  $estimate The work's size { units, chars } (or []).
		 * @param array  $marks    'retranslate': row ID => fingerprint of the rows
		 *                         marked (Uich_L10n_Units::mark_retranslate()).
		 * @return array The run.
		 */
		public static function start( $kind, array $scope, $units, array $estimate = array(), array $marks = array() ) {
			$state = self::raw();
			$run   = array(
				'id'       => substr( md5( uniqid( '', true ) ), 0, 12 ),
				'kind'     => in_array( $kind, self::KINDS, true ) ? $kind : 'site',
				'scope'    => self::scope( $scope ),
				'units'    => max( 0, (int) $units ),
				'started'  => time(),
				'user'     => get_current_user_id(),
				'style_v'  => class_exists( 'Uich_L10n_Style' ) ? Uich_L10n_Style::version() : 0,
				'estimate' => $estimate,
			);
			if ( ! empty( $state['current'] ) ) {
				$state['last'] = $state['current'];
			}
			$state['current'] = $run;
			self::write( $state );
			self::forget_marks();
			if ( 'retranslate' === $run['kind'] && $marks ) {
				self::keep_marks( $run['id'], $marks );
			}
			return $run;
		}

		/**
		 * The current run with its progress, null when none. A run that is done
		 * (or can make no more progress, see the file comment) is ended here and
		 * returned once more with `finished` true.
		 *
		 * @return array|null run + { remaining, done, percent, removed (texts removed, not translated), finished: bool, note, leftover }
		 */
		public static function current() {
			$state = self::raw();
			if ( empty( $state['current'] ) || ! is_array( $state['current'] ) ) {
				return null;
			}
			$run       = $state['current'];
			$now       = time();
			$remaining = self::remaining( $run );
			$best      = isset( $run['best'] ) ? (int) $run['best'] : (int) $run['units'];
			$moved     = isset( $run['moved'] ) ? (int) $run['moved'] : (int) $run['started'];
			if ( $remaining < $best ) {
				// Progress: remember when, so the stops count from the last step forward.
				$run['best']      = $remaining;
				$run['moved']     = $now;
				$moved            = $now;
				$state['current'] = $run;
				self::write( $state );
			}
			$run['remaining'] = $remaining;
			$run['done']      = max( 0, (int) $run['units'] - $remaining );
			$run['percent']   = (int) $run['units'] > 0 ? min( 100, (int) floor( 100 * $run['done'] / (int) $run['units'] ) ) : 100;
			$run['removed']   = min( (int) $run['done'], isset( $run['removed'] ) ? (int) $run['removed'] : 0 );
			$run['note']      = '';
			$run['leftover']  = 0;
			$note             = null;
			if ( 0 === $remaining ) {
				$note = '';
			} elseif ( $now - $moved >= self::STALL_STOP ) {
				$note = 'stalled';
			} elseif ( $now - $moved >= self::IDLE_STOP && ! self::busy( $run ) ) {
				$note = 'leftover';
			}
			$run['finished'] = null !== $note;
			if ( null !== $note ) {
				return self::end( $run, $note );
			}
			return $run;
		}

		/**
		 * End the current run now (a person stopped it). Jobs already queued
		 * still run.
		 *
		 * @param string $note Why: 'stopped' (default), 'leftover' or 'stalled'.
		 * @return array|null The ended run (as last() returns it), null when none was running.
		 */
		public static function stop( $note = 'stopped' ) {
			$state = self::raw();
			if ( empty( $state['current'] ) || ! is_array( $state['current'] ) ) {
				return null;
			}
			$run      = $state['current'];
			$restored = 0;
			if ( isset( $run['kind'] ) && 'retranslate' === $run['kind'] && is_callable( array( 'Uich_L10n_Units', 'unmark_retranslate' ) ) ) {
				// Texts it marked that no job re-translated yet keep their translation, as before the run.
				$restored = Uich_L10n_Units::unmark_retranslate( self::marks( (string) $run['id'] ) );
			}
			if ( $restored > 0 ) {
				$run['units']    = max( 0, (int) $run['units'] - $restored );
				$run['restored'] = $restored;
			}
			$remaining        = self::remaining( $run );
			$run['remaining'] = $remaining;
			$run['done']      = max( 0, (int) $run['units'] - $remaining );
			$run['percent']   = (int) $run['units'] > 0 ? min( 100, (int) floor( 100 * $run['done'] / (int) $run['units'] ) ) : 100;
			$run['removed']   = min( (int) $run['done'], isset( $run['removed'] ) ? (int) $run['removed'] : 0 );
			$run['finished']  = true;
			if ( 0 === $remaining && 0 === $restored ) {
				return self::end( $run, '' ); // Nothing was left: the run is done, not stopped.
			}
			return self::end( $run, in_array( $note, array( 'stopped', 'leftover', 'stalled' ), true ) ? $note : 'stopped' );
		}

		/**
		 * Texts of a run still waiting that a job can translate: units held for an
		 * Editor, and units of posts deleted or in the trash, of post types or site
		 * text switched off, are left out (no job ever takes them, so counting them
		 * held the run at "54 of 60" after everything was translated).
		 *
		 * @param array $run The run.
		 * @return int
		 */
		private static function remaining( array $run ) {
			return Uich_L10n_Units::count(
				array_merge(
					(array) $run['scope'],
					array(
						'unheld' => true,
						'live'   => true,
					)
				),
				array( 'pending', 'stale' )
			);
		}

		/**
		 * Move a run to `last`.
		 *
		 * @param array  $run  Run with its progress.
		 * @param string $note '' | leftover | stalled | stopped.
		 * @return array
		 */
		private static function end( array $run, $note ) {
			$run['ended']     = time();
			$run['note']      = (string) $note;
			$run['leftover']  = '' === $note ? 0 : (int) $run['remaining'];
			$state            = self::raw();
			$state['last']    = $run;
			$state['current'] = null;
			self::write( $state );
			self::forget_marks();
			return $run;
		}

		/**
		 * Whether translation jobs are waiting or running (the pipeline's queue
		 * when it is loaded; else false).
		 *
		 * @param array $run The run.
		 * @return bool
		 */
		private static function busy( array $run ) {
			$busy = class_exists( 'Uich_L10n_Queue' ) && is_callable( array( 'Uich_L10n_Queue', 'busy' ) ) && Uich_L10n_Queue::busy();
			/**
			 * Filters whether translation work is still waiting or running for a run
			 * that made no progress lately (false lets the run end with its leftovers).
			 *
			 * @param bool  $busy Jobs waiting or running.
			 * @param array $run  The run.
			 */
			return (bool) apply_filters( 'uichemy/l10n/run_busy', $busy, $run );
		}

		/**
		 * Texts the current run counted as work that were removed instead of
		 * translated (their text left the source, or the object was
		 * deleted): kept as `removed`, so the end says what happened
		 * ("Done. 6 leftover texts were cleaned up", not "6 texts translated").
		 * Only rows inside the run's scope count. No write when no run is going.
		 *
		 * @param string            $type    Object type.
		 * @param int               $id      Object ID.
		 * @param array<string,int> $by_lang lang => pending/stale rows removed.
		 * @return void
		 */
		public static function removed( $type, $id, array $by_lang ) {
			$state = self::raw();
			if ( empty( $state['current'] ) || ! is_array( $state['current'] ) ) {
				return;
			}
			$run   = $state['current'];
			$scope = isset( $run['scope'] ) ? (array) $run['scope'] : array();
			if ( ! empty( $scope['type'] ) && (string) $scope['type'] !== (string) $type ) {
				return;
			}
			if ( isset( $scope['id'] ) && (int) $scope['id'] !== (int) $id ) {
				return;
			}
			$n = 0;
			foreach ( $by_lang as $lang => $count ) {
				if ( empty( $scope['lang'] ) || (string) $scope['lang'] === (string) $lang ) {
					$n += max( 0, (int) $count );
				}
			}
			if ( $n <= 0 ) {
				return;
			}
			$run['removed']   = ( isset( $run['removed'] ) ? (int) $run['removed'] : 0 ) + $n;
			$state['current'] = $run;
			self::write( $state );
		}

		/**
		 * The last finished (or replaced) run, null when none.
		 *
		 * @return array|null
		 */
		public static function last() {
			$state = self::raw();
			return ! empty( $state['last'] ) && is_array( $state['last'] ) ? $state['last'] : null;
		}

		/**
		 * Forget the current run (a person cancelled; jobs already queued still run).
		 *
		 * @return void
		 */
		public static function clear() {
			$state            = self::raw();
			$state['current'] = null;
			self::write( $state );
			self::forget_marks();
		}

		/**
		 * Keep the rows a 'retranslate' run marked (packed: 8 bytes a row).
		 *
		 * @param string         $run_id Run ID.
		 * @param array<int,int> $marks  Row ID => fingerprint.
		 * @return void
		 */
		private static function keep_marks( $run_id, array $marks ) {
			$bin = '';
			foreach ( $marks as $id => $print ) {
				$bin .= pack( 'NN', (int) $id, (int) $print );
			}
			$zip = function_exists( 'gzdeflate' ) && function_exists( 'gzinflate' );
			add_option(
				self::MARKS,
				array(
					'run'  => (string) $run_id,
					'zip'  => $zip,
					'data' => base64_encode( $zip ? gzdeflate( $bin ) : $bin ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary row list kept in an option.
				),
				'',
				false
			);
		}

		/**
		 * The rows a 'retranslate' run marked (row ID => fingerprint), [] when
		 * none are kept for that run.
		 *
		 * @param string $run_id Run ID.
		 * @return array<int,int>
		 */
		private static function marks( $run_id ) {
			$raw = get_option( self::MARKS, array() );
			if ( ! is_array( $raw ) || ! isset( $raw['run'], $raw['data'] ) || (string) $raw['run'] !== (string) $run_id ) {
				return array();
			}
			$bin = base64_decode( (string) $raw['data'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- See keep_marks().
			if ( false !== $bin && ! empty( $raw['zip'] ) ) {
				$bin = function_exists( 'gzinflate' ) ? gzinflate( $bin ) : false;
			}
			if ( ! is_string( $bin ) || '' === $bin || 0 !== strlen( $bin ) % 8 ) {
				return array();
			}
			$out = array();
			$all = array_values( unpack( 'N*', $bin ) );
			for ( $i = 0, $n = count( $all ); $i + 1 < $n; $i += 2 ) {
				$out[ (int) $all[ $i ] ] = (int) $all[ $i + 1 ];
			}
			return $out;
		}

		/**
		 * Drop the kept marks.
		 *
		 * @return void
		 */
		private static function forget_marks() {
			if ( false !== get_option( self::MARKS, false ) ) {
				delete_option( self::MARKS );
			}
		}

		/**
		 * A scope as stored.
		 *
		 * @param array $scope { lang?, type?, id? }.
		 * @return array
		 */
		private static function scope( array $scope ) {
			$out = array();
			if ( ! empty( $scope['lang'] ) && preg_match( Uich_L10n_Languages::CODE_PATTERN, (string) $scope['lang'] ) ) {
				$out['lang'] = (string) $scope['lang'];
			}
			if ( ! empty( $scope['type'] ) && in_array( $scope['type'], Uich_L10n_Units::TYPES, true ) ) {
				$out['type'] = (string) $scope['type'];
				if ( isset( $scope['id'] ) ) {
					$out['id'] = (int) $scope['id'];
				}
			}
			return $out;
		}

		/**
		 * Stored state.
		 *
		 * @return array
		 */
		private static function raw() {
			$raw = get_option( self::OPTION, array() );
			return is_array( $raw ) ? $raw + array(
				'current' => null,
				'last'    => null,
			) : array(
				'current' => null,
				'last'    => null,
			);
		}

		/**
		 * Store (never autoloaded).
		 *
		 * @param array $state State.
		 * @return void
		 */
		private static function write( array $state ) {
			if ( false === get_option( self::OPTION, false ) ) {
				add_option( self::OPTION, $state, '', false );
			} else {
				update_option( self::OPTION, $state, false );
			}
		}
	}
}
