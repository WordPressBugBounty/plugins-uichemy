<?php
/**
 * UiChemy Multilingual: the Local CLI relay (Pro).
 *
 * The Multilingual screen translates with the AI command-line tool on the
 * site owner's computer: it asks the site for the next batch (a step), hands
 * the prompt to the UiChemy Agent Bridge on 127.0.0.1, and brings the answer
 * back with the next step. The site never connects to that computer.
 *
 * A step runs the queue inline for one object and language at a time, in
 * the order of the units table, with the Local CLI engine holding the
 * answers given so far (Uich_L10n_Engine_Cli). A batch without an answer
 * stops the run (Uich_L10n_Cli_Need) and the step returns it as a question;
 * a run that ends is reported and the next object follows, until the step's
 * time is up. One browser tab relays at a time (a lease); a step that brings
 * no answer for 15 minutes lets another one take over.
 *
 * Small objects share a question: the first batches of the next objects in
 * the lane join it up to one batch's size (one CLI call instead of one per
 * object), and those objects run next (jobs); the filter
 * `uichemy/l10n/cli_pack` (false) asks for one object at a time. A run has 1 to MAX_LANES lanes
 * that the browser steps at the same time, each with its own objects (object
 * ID modulo lanes) and its own step lock. Lane 0 begins the run and holds the
 * lease; the last lane to finish frees the relay.
 *
 * State of lane 0 (option `uich_l10n_cli_run`, not autoloaded), and of lane k
 * (option `uich_l10n_cli_run_k`): { run, user, at, lang, lane, lanes (lane 0),
 * cursor: { type, id, lang } | null, job: { type, id, lang } | null, jobs,
 * ask: { id, slot, units: key => source md5, map?: key => [ slot, key ] } |
 * null, answers, skip, limit, tries, bad, solo (objects of a bad packed
 * question still to ask alone), done?, later: objects that were busy, run
 * again from `at` on }.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Relay' ) ) {

	/**
	 * Local CLI relay.
	 */
	class Uich_L10n_Relay {

		/**
		 * Relay state option.
		 */
		const STATE = 'uich_l10n_cli_run';

		/**
		 * Picked objects of the next run (Translate site).
		 */
		const SCOPE = 'uich_l10n_cli_scope';

		/**
		 * Seconds a run keeps the relay without a step.
		 */
		const LEASE = 900;

		/**
		 * Seconds of queue runs per step (the answer of a question ends a step too).
		 */
		const STEP_SECONDS = 20;

		/**
		 * Most queue runs per step.
		 */
		const STEP_RUNS = 25;

		/**
		 * Answers in a row that were not the expected JSON before the run stops.
		 */
		const BAD_MAX = 8;

		/**
		 * Times a text is asked for and left out of a usable answer before it
		 * waits as refused.
		 */
		const TRIES_MAX = 3;

		/**
		 * Characters of one answer at most.
		 */
		const ANSWER_MAX = 2097152;

		/**
		 * Lanes of one run at most.
		 */
		const MAX_LANES = 4;

		/**
		 * Objects looked at, at most, to fill one question.
		 */
		const PACK_PEEK = 12;

		/**
		 * Times an object another process is translating (a global template another
		 * lane runs, say) is tried again, a step apart, before it waits for the next run.
		 */
		const BUSY_MAX = 3;

		/**
		 * Seconds between those tries.
		 */
		const BUSY_WAIT = 5;

		/**
		 * The failed list, read once per step.
		 *
		 * @var array|null
		 */
		private static $failed = null;

		/**
		 * One relay step.
		 *
		 * @param array $args { run: string, force?: bool, stop?: bool, lang?: string, answer?: { ask: string, text: string }, strict?: bool, lane?: int, lanes?: int }.
		 *                    strict: an answer that is not for the batch waiting in this run is an error, not ignored.
		 *                    lanes: how many lanes the run has (lane 0 sets it when the run begins); lane: this one.
		 * @return array|WP_Error { state: ask|continue|done|stopped, ask?, finished, left }.
		 */
		public static function step( array $args ) {
			$engine = Uich_L10n_Pipeline::engine();
			if ( ! $engine instanceof Uich_L10n_Engine_Cli ) {
				return new WP_Error( 'uich_l10n_cli_off', __( 'Choose "Local CLI" as the translation engine first.', 'uichemy' ), array( 'status' => 400 ) );
			}
			$ready = $engine->available();
			if ( is_wp_error( $ready ) ) {
				$ready->add_data( array( 'status' => 403 ) );
				return $ready;
			}
			if ( ! Uich_L10n_Core::active() || ! Uich_L10n_Schema::ready() ) {
				return new WP_Error( 'uich_l10n_inactive', __( 'UiChemy Multilingual is not running.', 'uichemy' ), array( 'status' => 400 ) );
			}
			$run = isset( $args['run'] ) ? (string) $args['run'] : '';
			if ( ! preg_match( '/^[A-Za-z0-9_-]{8,64}$/', $run ) ) {
				return new WP_Error( 'uich_l10n_cli_run', __( 'Invalid run.', 'uichemy' ), array( 'status' => 400 ) );
			}
			$lang = isset( $args['lang'] ) ? (string) $args['lang'] : '';
			if ( '' !== $lang && ! Uich_L10n_Languages::is_secondary( $lang ) ) {
				return new WP_Error( 'uich_l10n_cli_lang', __( 'This language is not one of the site\'s translation languages.', 'uichemy' ), array( 'status' => 400 ) );
			}
			$lane  = isset( $args['lane'] ) ? (int) $args['lane'] : 0;
			$lanes = isset( $args['lanes'] ) ? (int) $args['lanes'] : 1;
			if ( $lanes < 1 || $lanes > self::MAX_LANES || $lane < 0 || $lane >= $lanes ) {
				return new WP_Error( 'uich_l10n_cli_lane', __( 'Invalid lane.', 'uichemy' ), array( 'status' => 400 ) );
			}

			self::$failed = null; // Read again in each step.
			global $wpdb;
			$name = self::lock_name( empty( $args['stop'] ) ? $lane : 0 ); // A stop waits for lane 0's step: it writes the run.
			$wait = empty( $args['stop'] ) ? 0 : self::STEP_SECONDS + 5;
			// Only where MySQL holds several named locks at once (the queue takes its own inside).
			$got = Uich_L10n_Queue::named_locks() ? $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, $wait ) ) : null; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( null !== $got && '1' !== (string) $got ) {
				return new WP_Error( 'uich_l10n_cli_busy', __( 'Another Local CLI step is running right now.', 'uichemy' ), array( 'status' => 409 ) );
			}
			try {
				$main = self::current();
				if ( ! empty( $args['stop'] ) ) {
					if ( $main && $main['run'] === $run ) {
						self::clear();
					}
					return array(
						'state'    => 'stopped',
						'finished' => array(),
						'left'     => self::left( $main && $main['run'] === $run ? (string) $main['lang'] : '', $main && $main['run'] === $run && isset( $main['scope'] ) ? $main['scope'] : null ),
					);
				}
				if ( $lane > 0 ) {
					// Lane 0 begins the run; the other lanes follow it while it holds the relay.
					if ( ! $main ) {
						return array(
							'state'    => 'stopped',
							'finished' => array(),
							'left'     => self::left( $lang ),
						);
					}
					if ( $main['run'] !== $run ) {
						return self::busy( $main );
					}
					if ( $lane >= self::lanes( $main ) ) {
						return new WP_Error( 'uich_l10n_cli_lane', __( 'Invalid lane.', 'uichemy' ), array( 'status' => 400 ) );
					}
					$state = self::lane_state( $lane );
					if ( ! $state || $state['run'] !== $run ) {
						$state = self::fresh( $run, (string) $main['lang'], $lane );
					}
					$state['lang']  = (string) $main['lang'];
					$state['lanes'] = self::lanes( $main );
					$state['scope'] = isset( $main['scope'] ) ? $main['scope'] : null;
					if ( self::stale( $state, $run, $args ) ) {
						return new WP_Error( 'uich_l10n_cli_stale', __( 'This answer is not for the batch waiting in this run. Ask for the next batch (send lang again if the run has ended).', 'uichemy' ), array( 'status' => 409 ) );
					}
				} else {
					$state = $main;
					if ( self::stale( $state, $run, $args ) ) {
						return new WP_Error( 'uich_l10n_cli_stale', __( 'This answer is not for the batch waiting in this run. Ask for the next batch (send lang again if the run has ended).', 'uichemy' ), array( 'status' => 409 ) );
					}
					if ( $state && $state['run'] !== $run && time() - self::latest_at( $state ) < self::LEASE && empty( $args['force'] ) ) {
						return self::busy( $main );
					}
					if ( ! $state || $state['run'] !== $run ) {
						self::clear(); // The other lanes of an older run too.
						$state          = self::fresh( $run, $lang, 0 );
						$state['lanes'] = $lanes;
						$state['scope'] = self::take_scope();
						// A new run is a Start: what failed before (an earlier run, another engine) gets another
						// try. It was kept out of every run until someone clicked Retry, and the run ended
						// "done" with no text asked for. What fails during this run still waits: each object is
						// visited once per run.
						Uich_L10n_Queue::forget_failed( $lang, $state['scope'] );
						self::$failed = null;
					} elseif ( $lanes > self::lanes( $state ) && 0 === $lanes % self::lanes( $state ) ) {
						// A resumed run where the bridge now runs more at once: the new lanes follow
						// (each from the start of its own objects). Only a multiple: then every
						// object an old lane's cursor passed stays with that lane. Never fewer: the
						// cursors are past objects the dropped lanes would leave behind.
						$state['lanes'] = $lanes;
					}
				}
				$state['at']   = time();
				$state['user'] = get_current_user_id();
				if ( isset( $args['answer'] ) && is_array( $args['answer'] ) ) {
					$stop = self::take_answer( $state, $args['answer'] );
					if ( is_wp_error( $stop ) ) {
						self::clear(); // The run is over: the next Start (any tab) begins again.
						return $stop;
					}
					self::save( $state ); // Kept even if the queue run below does not finish.
				}
				$out          = self::advance( $state );
				$out['lanes'] = self::lanes( 0 === $lane ? $state : $main );
				return $out;
			} finally {
				if ( '1' === (string) $got ) {
					$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				}
			}
		}

		/**
		 * The relay state (lane 0's, which holds the run), or null when no run holds it.
		 *
		 * @return array|null
		 */
		public static function current() {
			wp_cache_delete( self::STATE, 'options' );
			$state = get_option( self::STATE, null );
			return is_array( $state ) && isset( $state['run'] ) ? $state : null;
		}

		/**
		 * Filter `uichemy/l10n/run_busy`: with the Local CLI engine, background
		 * jobs leave their texts waiting (uich_l10n_cli_wait), so the queue looks
		 * empty while a relay translates. A "Translate site" run stays open while
		 * a relay holds its lease (a step of any lane within LEASE seconds); a big
		 * page can take longer than the run's idle stop before its texts count
		 * as done.
		 *
		 * A relay on another language than the run's does not count.
		 *
		 * @param bool  $busy Jobs waiting or running.
		 * @param array $run  The site run.
		 * @return bool
		 */
		public static function run_busy( $busy, $run = array() ) {
			if ( $busy || ! Uich_L10n_Pipeline::engine() instanceof Uich_L10n_Engine_Cli ) {
				return (bool) $busy;
			}
			$state = self::current();
			if ( ! $state || time() - self::latest_at( $state ) >= self::LEASE ) {
				return false;
			}
			$want = isset( $run['scope']['lang'] ) ? (string) $run['scope']['lang'] : '';
			$has  = isset( $state['lang'] ) ? (string) $state['lang'] : '';
			return '' === $want || '' === $has || $want === $has;
		}

		/**
		 * The step lock of a lane (lane 0 keeps the name it always had).
		 *
		 * @param int $lane Lane.
		 * @return string
		 */
		private static function lock_name( $lane ) {
			global $wpdb;
			return 'uich_l10n_cli_' . md5( $wpdb->prefix ) . ( $lane ? '_' . (int) $lane : '' ); // Under MySQL's 64 characters.
		}

		/**
		 * How many lanes a run has.
		 *
		 * @param array|null $state Lane 0's state.
		 * @return int
		 */
		private static function lanes( $state ) {
			return isset( $state['lanes'] ) ? max( 1, min( self::MAX_LANES, (int) $state['lanes'] ) ) : 1;
		}

		/**
		 * The state of lane 1 or more (its own option), or null.
		 *
		 * @param int $lane Lane.
		 * @return array|null
		 */
		private static function lane_state( $lane ) {
			wp_cache_delete( self::STATE . '_' . (int) $lane, 'options' );
			$state = get_option( self::STATE . '_' . (int) $lane, null );
			return is_array( $state ) && isset( $state['run'] ) ? $state : null;
		}

		/**
		 * Another run holds the relay. `mine`: the same person started it (in another tab or
		 * browser, often one that was closed), so the browser may take over by itself when none
		 * of its tabs works on a run.
		 *
		 * @param array $main Lane 0's state of the run that holds the relay.
		 * @return WP_Error
		 */
		private static function busy( array $main ) {
			$user = isset( $main['user'] ) ? (int) $main['user'] : 0;
			$mine = $user > 0 && get_current_user_id() === $user;
			$who  = $user > 0 && ! $mine ? get_userdata( $user ) : null;
			$text = $who
				/* translators: %s: a person's display name. */
				? sprintf( __( '%s is translating with the AI on their computer right now. Wait for it to finish, or take over.', 'uichemy' ), $who->display_name )
				: __( 'The AI on this computer is translating in another tab or browser. Wait for it to finish, or take over here.', 'uichemy' );
			return new WP_Error(
				'uich_l10n_cli_busy',
				$text,
				array(
					'status' => 409,
					'mine'   => $mine,
				)
			);
		}

		/**
		 * The last step of any lane of the run.
		 *
		 * @param array $main Lane 0's state.
		 * @return int
		 */
		private static function latest_at( array $main ) {
			$at = (int) $main['at'];
			for ( $k = 1; $k < self::lanes( $main ); $k++ ) {
				$one = self::lane_state( $k );
				if ( $one && $one['run'] === $main['run'] ) {
					$at = max( $at, (int) $one['at'] );
				}
			}
			return $at;
		}

		/**
		 * Free the relay: every lane's state.
		 *
		 * @return void
		 */
		private static function clear() {
			delete_option( self::STATE );
			for ( $k = 1; $k < self::MAX_LANES; $k++ ) {
				delete_option( self::STATE . '_' . $k );
			}
		}

		/**
		 * Strict mode: the answer is not for the batch waiting in this run.
		 *
		 * @param array|null $state Lane state.
		 * @param string     $run   Run ID.
		 * @param array      $args  Step arguments.
		 * @return bool
		 */
		private static function stale( $state, $run, array $args ) {
			if ( empty( $args['strict'] ) || ! isset( $args['answer']['ask'] ) ) {
				return false;
			}
			$asked = $state && $state['run'] === $run && isset( $state['ask']['id'] ) ? (string) $state['ask']['id'] : '';
			return '' === $asked || ! hash_equals( $asked, (string) $args['answer']['ask'] );
		}

		/**
		 * A new run's state (of one lane).
		 *
		 * @param string $run  Run ID (the browser's).
		 * @param string $lang Only this language ('' = all).
		 * @param int    $lane Lane.
		 * @return array
		 */
		private static function fresh( $run, $lang, $lane ) {
			return self::forget(
				array(
					'run'    => (string) $run,
					'user'   => 0,
					'at'     => time(),
					'lang'   => (string) $lang,
					'lane'   => (int) $lane,
					'cursor' => null,
					'job'    => null,
					'jobs'   => array(),
					'later'  => array(),
				)
			);
		}

		/**
		 * Drop the answers of the objects that ran (each run keeps only its own).
		 *
		 * @param array $state Relay state.
		 * @return array
		 */
		private static function forget( array $state ) {
			$state['ask']     = null;
			$state['answers'] = array();
			$state['skip']    = array();
			$state['limit']   = 0;
			$state['tries']   = array();
			$state['bad']     = 0;
			$state['solo']    = 0;
			return $state;
		}

		/**
		 * Drop the answers of one object that ran. While objects of the same
		 * question wait their turn (jobs), their answers stay.
		 *
		 * @param array $state Relay state.
		 * @param array $job   { type, id, lang }.
		 * @return array
		 */
		private static function forget_job( array $state, array $job ) {
			if ( empty( $state['jobs'] ) ) {
				return self::forget( $state );
			}
			$state          = self::drop_slots( $state, $job );
			$state['solo']  = max( 0, (int) $state['solo'] - 1 );
			$state['ask']   = null;
			$state['limit'] = 0;
			$state['bad']   = 0;
			return $state;
		}

		/**
		 * Drop the answers, refusals and tries of one object.
		 *
		 * @param array $state Relay state.
		 * @param array $job   { type, id, lang }.
		 * @return array
		 */
		private static function drop_slots( array $state, array $job ) {
			foreach ( array( false, true ) as $retry ) {
				$slot = Uich_L10n_Engine_Cli::slot(
					array(
						'object'          => array(
							'type' => (string) $job['type'],
							'id'   => (int) $job['id'],
						),
						'lang'            => (string) $job['lang'],
						'retry_unchanged' => $retry,
					)
				);
				unset( $state['answers'][ $slot ], $state['skip'][ $slot ], $state['tries'][ $slot ] );
			}
			return $state;
		}

		/**
		 * Store a lane's state (lane 0 in the relay option, others in their own).
		 *
		 * @param array $state Relay state.
		 * @return void
		 */
		private static function save( array $state ) {
			$lane = isset( $state['lane'] ) ? (int) $state['lane'] : 0;
			if ( $lane ) {
				$main = self::current();
				if ( ! $main || $main['run'] !== $state['run'] ) {
					return; // The run ended (Stop, another run) while this lane's step ran: nothing to keep.
				}
			}
			update_option( $lane ? self::STATE . '_' . $lane : self::STATE, $state, false );
		}

		/**
		 * Keep the answer to the open question (by reference). An answer to an
		 * older question is ignored: the question comes again. A question that
		 * packed several objects (map) hands each one its answers.
		 *
		 * @param array $state  Relay state.
		 * @param array $answer { ask, text }.
		 * @return WP_Error|null An error that stops the run.
		 */
		private static function take_answer( array &$state, array $answer ) {
			$ask = isset( $state['ask'] ) && is_array( $state['ask'] ) ? $state['ask'] : null;
			if ( ! $ask || ! isset( $answer['ask'] ) || ! hash_equals( (string) $ask['id'], (string) $answer['ask'] ) ) {
				return null;
			}
			$state['ask'] = null;
			$units        = (array) $ask['units'];
			$map          = isset( $ask['map'] ) && is_array( $ask['map'] ) ? $ask['map'] : array();
			foreach ( $units as $key => $unused ) {
				if ( ! isset( $map[ $key ] ) ) {
					$map[ $key ] = array( (string) $ask['slot'], (string) $key );
				}
			}
			$text = isset( $answer['text'] ) ? (string) $answer['text'] : '';
			$got  = mb_strlen( $text, 'UTF-8' ) > self::ANSWER_MAX ? new WP_Error( 'uich_l10n_bad_response', '' ) : Uich_L10n_Engine_Cli::parse( $text, $units );
			// `{"units":[]}` is the expected JSON with every text left out: those texts are asked
			// again and skipped after a few tries (below), not counted as a broken answer.
			if ( is_wp_error( $got ) ) {
				// Not the expected JSON: a packed question is asked again one object at a
				// time, a batch in smaller parts; one text alone that breaks it waits as refused.
				++$state['bad'];
				if ( ! empty( $ask['map'] ) ) {
					$state['solo'] = count( array_unique( array_column( $ask['map'], 0 ) ) ); // Its objects, one question each.
				} elseif ( count( $units ) > 1 ) {
					$state['limit'] = (int) ceil( count( $units ) / 2 );
				} else {
					list( $slot, $key )             = $map[ (string) key( $units ) ];
					$state['skip'][ $slot ][ $key ] = true;
				}
				if ( $state['bad'] >= self::BAD_MAX ) {
					$state = self::forget( $state );
					return new WP_Error( 'uich_l10n_cli_bad', __( 'The Local CLI answered several times without the expected JSON. Check the model, then click Start again.', 'uichemy' ), array( 'status' => 422 ) );
				}
				return null;
			}
			$state['bad']   = 0;
			$state['limit'] = 0;
			foreach ( $got as $key => $value ) {
				list( $slot, $own )                = $map[ (string) $key ];
				$state['answers'][ $slot ][ $own ] = array( (string) $units[ $key ], (string) $value );
			}
			// Texts the answer left out are asked again; after a few tries they wait as refused.
			foreach ( array_diff_key( $units, $got ) as $key => $unused ) {
				list( $slot, $own )              = $map[ (string) $key ];
				$tries                           = isset( $state['tries'][ $slot ][ $own ] ) ? (int) $state['tries'][ $slot ][ $own ] + 1 : 1;
				$state['tries'][ $slot ][ $own ] = $tries;
				if ( $tries >= self::TRIES_MAX ) {
					$state['skip'][ $slot ][ $own ] = true;
				}
			}
			return null;
		}

		/**
		 * Run the queue until a question, the end of the step's time, or nothing left.
		 *
		 * @param array $state Relay state.
		 * @return array
		 */
		private static function advance( array $state ) {
			$until    = microtime( true ) + self::STEP_SECONDS;
			$finished = array();
			$runs     = 0;
			if ( ! isset( $state['jobs'] ) || ! is_array( $state['jobs'] ) ) {
				$state['jobs'] = array(); // A run that began before packing.
			}
			while ( true ) {
				if ( ! $state['job'] ) {
					$state['job'] = self::next( $state );
					if ( ! $state['job'] && ! empty( $state['later'] ) ) {
						// Only objects another process holds are left: the browser steps again once
						// the first may be free.
						self::save( $state );
						$later_at = array_column( $state['later'], 'at' );
						return array(
							'state'    => 'continue',
							'finished' => $finished,
							'left'     => self::left( $state['lang'], isset( $state['scope'] ) ? $state['scope'] : null ),
							'wait'     => max( 1, min( $later_at ? $later_at : array( 0 ) ) - time() ),
						);
					}
					if ( ! $state['job'] ) {
						return self::done( $state, $finished );
					}
					if ( ! empty( $state['done'] ) && ! self::undone( $state ) ) {
						return array(
							'state'    => 'stopped',
							'finished' => $finished,
							'left'     => self::left( $state['lang'], isset( $state['scope'] ) ? $state['scope'] : null ),
						);
					}
				}
				if ( $runs >= self::STEP_RUNS || microtime( true ) > $until ) {
					self::save( $state );
					return array(
						'state'    => 'continue',
						'finished' => $finished,
						'left'     => self::left( $state['lang'], isset( $state['scope'] ) ? $state['scope'] : null ),
					);
				}
				++$runs;
				$job = $state['job'];
				$got = self::run_job( $state, $job );
				if ( isset( $got['need'] ) ) {
					$parts = array( $got['need'] );
					/**
					 * Filters whether the Local CLI relay packs the next jobs' units into
					 * the same engine request as a small one (fewer CLI round trips).
					 *
					 * @since 5.5.4
					 *
					 * @param bool $pack Default true.
					 */
					if ( empty( $state['solo'] ) && 0 === (int) $state['limit'] && empty( $job['again'] ) && 'string' !== $job['type'] && empty( $got['need']['retry'] ) && count( (array) $got['need']['units'] ) < Uich_L10n_Queue::BATCH_UNITS && apply_filters( 'uichemy/l10n/cli_pack', true ) ) {
						$parts = self::pack( $state, $parts, $finished, $until );
					}
					return self::ask( $state, $parts, $finished );
				}
				$result = $got['result'];
				$busy   = isset( $job['busy'] ) ? (int) $job['busy'] : 0;
				if ( is_wp_error( $result ) && 'uich_l10n_busy' === $result->get_error_code() && $busy < self::BUSY_MAX ) {
					$state['later'][] = array(
						'type' => (string) $job['type'],
						'id'   => (int) $job['id'],
						'lang' => (string) $job['lang'],
						'busy' => $busy + 1,
						'at'   => time() + self::BUSY_WAIT,
					);
					$state            = self::forget_job( $state, $job );
					$state['job']     = null;
					continue;
				}
				$done       = self::finished( $job, $result );
				$finished[] = $done;
				$state      = self::forget_job( $state, $job );
				// One string run holds at most Uich_L10n_Queue::STRINGS_PER_JOB: the next one follows.
				$more         = 'string' === $job['type'] && $done['translated'] > 0 && '' === $done['error'] && Uich_L10n_Strings::waiting( $job['lang'], 1 );
				$state['job'] = $more ? array_merge( $job, array( 'waiting' => self::waiting( $job ) ) ) : null;
			}
		}

		/**
		 * The next object to run: one of the question that ran last (jobs),
		 * else the next one in this lane, else one that was busy before.
		 *
		 * @param array $state Relay state (by reference).
		 * @return array|null { type, id, lang, waiting, again? }
		 */
		private static function next( array &$state ) {
			if ( $state['jobs'] ) {
				return array_shift( $state['jobs'] );
			}
			$job = self::next_job( $state );
			foreach ( $job || empty( $state['later'] ) ? array() : $state['later'] as $i => $one ) {
				if ( ! isset( $one['at'] ) || (int) $one['at'] <= time() ) {
					// Busy before (another process translated it): once more.
					$job = $one;
					array_splice( $state['later'], $i, 1 );
					$job['again'] = true;
					break;
				}
			}
			if ( $job ) {
				$job['waiting'] = self::waiting( $job );
			}
			return $job;
		}

		/**
		 * Run the queue for one object with the answers so far.
		 *
		 * @param array $state Relay state.
		 * @param array $job   { type, id, lang }.
		 * @return array { need: Uich_L10n_Cli_Need::$ask } or { result }.
		 */
		private static function run_job( array $state, array $job ) {
			Uich_L10n_Engine_Cli::open( $state );
			try {
				return array( 'result' => Uich_L10n_Queue::run( $job['type'], $job['id'], $job['lang'] ) );
			} catch ( Uich_L10n_Cli_Need $need ) {
				return array( 'need' => $need->ask );
			} finally {
				Uich_L10n_Engine_Cli::close();
			}
		}

		/**
		 * Add the batches of the next small objects in this lane to a question,
		 * up to one batch's size (Uich_L10n_Queue::BATCH_UNITS and BATCH_CHARS):
		 * one CLI call instead of one each. The objects of the last question
		 * (jobs) come first, so a question that was not answered in full is
		 * asked again together. The objects asked for run next (jobs); one that
		 * does not fit runs after them, alone. Objects of another language (or
		 * strings) are passed over and run after those, in their order.
		 *
		 * @param array $state    Relay state (by reference).
		 * @param array $parts    The question so far (Uich_L10n_Cli_Need::$ask).
		 * @param array $finished Objects that finished in this step (by reference).
		 * @param float $until    End of the step's time.
		 * @return array The parts of the question.
		 */
		private static function pack( array &$state, array $parts, array &$finished, $until ) {
			$lang          = (string) $parts[0]['object']['lang'];
			$count         = count( (array) $parts[0]['units'] );
			$chars         = self::chars( $parts[0]['units'] );
			$queue         = $state['jobs'];
			$state['jobs'] = array();
			$aside         = array(); // Objects of another language (all languages run in object order): after these.
			for ( $i = 0; $i < self::PACK_PEEK && count( $aside ) < self::PACK_PEEK * 2 && microtime( true ) < $until; ) { // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- $aside grows inside the loop.
				$job = $queue ? array_shift( $queue ) : self::next_job( $state );
				if ( ! $job ) {
					break;
				}
				if ( ! isset( $job['waiting'] ) ) {
					$job['waiting'] = self::waiting( $job );
				}
				if ( 'string' === $job['type'] || $job['lang'] !== $lang ) {
					$aside[] = $job;
					continue;
				}
				++$i;
				$got = self::run_job( $state, $job );
				if ( isset( $got['need'] ) ) {
					$need            = $got['need'];
					$state['jobs'][] = $job;
					if ( ! empty( $need['retry'] ) || $count + count( (array) $need['units'] ) > Uich_L10n_Queue::BATCH_UNITS || $chars + self::chars( $need['units'] ) > Uich_L10n_Queue::BATCH_CHARS ) {
						break;
					}
					$parts[] = $need;
					$count  += count( (array) $need['units'] );
					$chars  += self::chars( $need['units'] );
					continue;
				}
				$state = self::drop_slots( $state, $job ); // It ran: its answers are not needed again.
				if ( is_wp_error( $got['result'] ) && 'uich_l10n_busy' === $got['result']->get_error_code() ) {
					$state['later'][] = array(
						'type' => (string) $job['type'],
						'id'   => (int) $job['id'],
						'lang' => (string) $job['lang'],
						'busy' => 1,
						'at'   => time() + self::BUSY_WAIT,
					);
					continue;
				}
				$finished[] = self::finished( $job, $got['result'] ); // Nothing (more) to ask.
			}
			$state['jobs'] = array_merge( $state['jobs'], $aside, $queue );
			return $parts;
		}

		/**
		 * Characters of a batch's texts.
		 *
		 * @param array $units key => source.
		 * @return int
		 */
		private static function chars( $units ) {
			$n = 0;
			foreach ( (array) $units as $source ) {
				$n += strlen( (string) $source );
			}
			return $n;
		}

		/**
		 * Store the question and answer the step with it.
		 *
		 * @param array $state    Relay state.
		 * @param array $parts    Uich_L10n_Cli_Need::$ask of each object asked for.
		 * @param array $finished Objects that finished in this step.
		 * @return array
		 */
		private static function ask( array $state, array $parts, array $finished ) {
			$first        = $parts[0];
			$ask          = count( $parts ) > 1 ? Uich_L10n_Engine_Cli::pack( $parts ) : $first;
			$units        = (array) $ask['units'];
			$state['ask'] = array(
				'id'    => wp_generate_password( 20, false, false ),
				'slot'  => (string) $first['slot'],
				'units' => array_map( 'md5', $units ),
			);
			if ( isset( $ask['map'] ) ) {
				$state['ask']['map'] = $ask['map'];
			}
			self::save( $state );
			$object = $first['object'];
			if ( count( $parts ) > 1 ) {
				$object['more'] = count( $parts ) - 1; // Objects asked for with the first one.
			}
			return array(
				'state'    => 'ask',
				'ask'      => array(
					'id'     => $state['ask']['id'],
					'system' => (string) $ask['system'],
					'prompt' => (string) $ask['prompt'],
					'units'  => count( $units ),
					'retry'  => ! empty( $first['retry'] ),
					'object' => $object,
					'parts'  => wp_list_pluck( $parts, 'object' ), // Every object in the question.
				),
				'finished' => $finished,
				'left'     => self::left( $state['lang'], isset( $state['scope'] ) ? $state['scope'] : null ),
			);
		}

		/**
		 * An object that ran, for the progress list.
		 *
		 * @param array $job    { type, id, lang, waiting }.
		 * @param mixed $result Uich_L10n_Queue::run().
		 * @return array
		 */
		private static function finished( array $job, $result ) {
			$error = is_wp_error( $result ) ? $result->get_error_code() . ': ' . $result->get_error_message() : ( is_array( $result ) && isset( $result['error'] ) ? (string) $result['error'] : '' );
			// The object ran once per answered batch; the last run counts only its own texts.
			$translated = max( is_array( $result ) && isset( $result['translated'] ) ? (int) $result['translated'] : 0, (int) $job['waiting'] - self::waiting( $job ) );
			return array(
				'type'       => (string) $job['type'],
				'id'         => (int) $job['id'],
				'lang'       => (string) $job['lang'],
				'title'      => self::title( $job['type'], $job['id'] ),
				'translated' => $translated,
				'error'      => $error,
				'url'        => '' === $error ? self::result_url( (string) $job['type'], (int) $job['id'], (string) $job['lang'] ) : '',
			);
		}

		/**
		 * Where to see a finished object: the published page in that language,
		 * else its translations in the dashboard editor.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code.
		 * @return string
		 */
		private static function result_url( $type, $id, $lang ) {
			// One page: the post's own address in the language, once it is live there.
			if ( 'post' === $type && 'publish' === get_post_status( $id ) && is_post_type_viewable( (string) get_post_type( $id ) )
				&& class_exists( 'Uich_L10n_Links_Filter' ) && class_exists( 'Uich_L10n_Overlay_Posts' ) && Uich_L10n_Overlay_Posts::live( $id, $lang ) ) {
				return Uich_L10n_Links_Filter::permalink_in( $id, $lang );
			}
			if ( 'string' === $type || ! class_exists( 'Uich_L10n_Admin' ) ) {
				return '';
			}
			return Uich_L10n_Admin::editor_url( 'option' === $type ? 'option' : $type, 'option' === $type ? 0 : $id, $lang );
		}

		/**
		 * A lane has nothing left. The last lane of the run to finish frees
		 * the relay; until then a finished lane stays, marked done.
		 *
		 * @param array $state    Relay state.
		 * @param array $finished Objects that finished in this step.
		 * @return array
		 */
		private static function done( array $state, array $finished ) {
			// Pages that were never read (saved before Multilingual was on, or before this language
			// or post type was added) are read now, a batch per step: their texts join this run,
			// so a run never ends while part of the site was not looked at.
			if ( class_exists( 'Uich_L10n_Sync' ) && Uich_L10n_Sync::reading() ) {
				Uich_L10n_Sync::read_site( 10 );
				return array(
					'state'    => 'continue',
					'wait'     => 0,
					'finished' => $finished,
					'reading'  => true,
				);
			}
			$out  = array(
				'state'    => 'done',
				'finished' => $finished,
				'left'     => self::left( $state['lang'], isset( $state['scope'] ) ? $state['scope'] : null ),
			);
			$lane = isset( $state['lane'] ) ? (int) $state['lane'] : 0;
			if ( 0 === $lane && 1 === self::lanes( $state ) ) {
				delete_option( self::STATE ); // Done: the relay is free.
				return $out;
			}
			global $wpdb;
			$name = 'uich_l10n_cli_' . md5( $wpdb->prefix ) . '_end';
			$got  = Uich_L10n_Queue::named_locks() ? $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) ) : null; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			try {
				$state['job']  = null;
				$state['done'] = true;
				self::save( $state );
				$main = self::current();
				$all  = $main && $main['run'] === $state['run'];
				for ( $k = 0; $all && $k < self::lanes( $main ); $k++ ) {
					$one = 0 === $k ? $main : self::lane_state( $k );
					$all = $one && $one['run'] === $state['run'] && ! empty( $one['done'] );
				}
				if ( $all ) {
					self::clear();
				}
			} finally {
				if ( '1' === (string) $got ) {
					$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				}
			}
			return $out;
		}

		/**
		 * A lane that had finished has work again (a resumed run): drops its done
		 * mark under the lock done() takes, so the last lane to finish does not
		 * free the relay while it runs.
		 *
		 * @param array $state Relay state (by reference).
		 * @return bool False when the run already ended.
		 */
		private static function undone( array &$state ) {
			global $wpdb;
			$name = 'uich_l10n_cli_' . md5( $wpdb->prefix ) . '_end';
			$got  = Uich_L10n_Queue::named_locks() ? $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) ) : null; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			try {
				$main = self::current();
				if ( ! $main || $main['run'] !== $state['run'] ) {
					return false;
				}
				unset( $state['done'] );
				self::save( $state );
				return true;
			} finally {
				if ( '1' === (string) $got ) {
					$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				}
			}
		}

		/**
		 * The next object and language with waiting texts after the cursor (the
		 * order of the units table; each one once per run), in this lane (object
		 * ID modulo lanes). Moves the cursor.
		 *
		 * @param array $state Relay state (by reference).
		 * @return array|null { type, id, lang }
		 */
		private static function next_job( array &$state ) {
			global $wpdb;
			$codes = '' !== $state['lang'] ? array( $state['lang'] ) : array_map( 'strval', array_keys( Uich_L10n_Languages::secondary() ) );
			if ( ! $codes ) {
				return null;
			}
			if ( null === self::$failed ) {
				self::$failed = array();
				foreach ( Uich_L10n_Queue::failed() as $row ) {
					self::$failed[ $row['type'] . ':' . (int) $row['id'] . ':' . $row['lang'] ] = true;
				}
			}
			$failed = self::$failed;
			$table  = Uich_L10n_Schema::units_table();
			$in     = implode( ',', array_fill( 0, count( $codes ), '%s' ) );
			while ( true ) {
				$args  = $codes;
				$after = '';
				if ( is_array( $state['cursor'] ) ) {
					$at    = $state['cursor'];
					$after = ' AND ( object_type > %s OR ( object_type = %s AND ( object_id > %d OR ( object_id = %d AND lang > %s ) ) ) )';
					$args  = array_merge( $args, array( (string) $at['type'], (string) $at['type'], (int) $at['id'], (int) $at['id'], (string) $at['lang'] ) );
				}
				$lanes = self::lanes( $state );
				if ( $lanes > 1 ) {
					$after .= ' AND MOD( object_id, %d ) = %d';
					$args   = array_merge( $args, array( $lanes, isset( $state['lane'] ) ? (int) $state['lane'] : 0 ) );
				}
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT object_type, object_id, lang FROM {$table} WHERE state IN ('pending','stale')" . ( Uich_L10n_Units::holds() ? ' AND held = 0' : '' ) . " AND lang IN ({$in}){$after} ORDER BY object_type, object_id, lang LIMIT 100", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- Table name and placeholders only.
				if ( ! $rows ) {
					return null;
				}
				foreach ( $rows as $row ) {
					$job             = array(
						'type' => (string) $row['object_type'],
						'id'   => (int) $row['object_id'],
						'lang' => (string) $row['lang'],
					);
					$state['cursor'] = $job;
					if ( isset( $failed[ $job['type'] . ':' . $job['id'] . ':' . $job['lang'] ] ) ) {
						continue; // Waits for Retry.
					}
					if ( ! self::in_scope( $state, $job['type'], $job['id'] ) ) {
						continue; // Not picked in Translate site.
					}
					if ( 'post' === $job['type'] && ( ! get_post( $job['id'] ) || in_array( get_post_status( $job['id'] ), array( 'trash', 'auto-draft' ), true ) || Uich_L10n_Pipeline::excluded( $job['id'] ) ) ) {
						continue;
					}
					return $job;
				}
			}
		}

		/**
		 * Texts of one object and language still waiting (pending or stale).
		 *
		 * @param array $job { type, id, lang }.
		 * @return int
		 */
		private static function waiting( array $job ) {
			global $wpdb;
			$table = Uich_L10n_Schema::units_table();
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE object_type = %s AND object_id = %d AND lang = %s AND state IN ('pending','stale')" . ( Uich_L10n_Units::holds() ? ' AND held = 0' : '' ), (string) $job['type'], (int) $job['id'], (string) $job['lang'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Table name only.
		}

		/**
		 * Texts still waiting (pending or stale) in the run's languages, of the
		 * objects the relay can translate. Left out, as next_job() leaves them
		 * out: excluded posts, posts deleted, in the trash or auto-drafts;
		 * also the rows of deleted terms
		 * (removed by `audit --fix`). Media (status inherit) count. Objects that
		 * failed count: they wait for Retry. Rows left out stay, and count
		 * again when the object comes back.
		 *
		 * @param string     $lang  Only this language ('' = every secondary one).
		 * @param array|null $scope Only these objects (`type:id` refs, set_scope()); null = all.
		 * @return int
		 */
		private static function left( $lang, $scope = null ) {
			global $wpdb;
			$codes = '' !== $lang ? array( (string) $lang ) : array_map( 'strval', array_keys( Uich_L10n_Languages::secondary() ) );
			if ( ! $codes ) {
				return 0;
			}
			$table = Uich_L10n_Schema::units_table();
			$in    = implode( ',', array_fill( 0, count( $codes ), '%s' ) );
			list( $where, $params ) = Uich_L10n_Units::included( array( "{$table}.state IN ('pending','stale')" . ( Uich_L10n_Units::holds() ? " AND {$table}.held = 0" : '' ) . " AND {$table}.lang IN ({$in})", $codes ), array(), $table . '.' );
			$where .= " AND ( {$table}.object_type IN ('option','string')"
				. " OR ( {$table}.object_type = 'post'"
				. " AND EXISTS ( SELECT 1 FROM {$wpdb->posts} p WHERE p.ID = {$table}.object_id AND p.post_status NOT IN ('trash','auto-draft') )"
				. ' )'
				. " OR ( {$table}.object_type = 'term' AND EXISTS ( SELECT 1 FROM {$wpdb->terms} t WHERE t.term_id = {$table}.object_id ) ) )";
			if ( is_array( $scope ) ) {
				if ( ! $scope ) {
					return 0;
				}
				$where .= " AND ( CONCAT( {$table}.object_type, ':', {$table}.object_id ) IN (" . implode( ',', array_fill( 0, count( $scope ), '%s' ) ) . ')'
					. ( in_array( 'option:0', $scope, true ) ? " OR {$table}.object_type = 'string'" : '' ) . ' )';
				$params = array_merge( $params, array_values( $scope ) );
			}
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $params ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Table names and placeholders only.
		}

		/**
		 * Translate site picked only some kinds or pages: the next relay run
		 * translates only those (`type:id` refs; null = everything waiting).
		 *
		 * @param array|null $refs Picked objects.
		 */
		public static function set_scope( $refs ) {
			if ( null === $refs ) {
				delete_option( self::SCOPE );
				return;
			}
			update_option( self::SCOPE, array_values( array_unique( array_map( 'strval', $refs ) ) ), false );
		}

		/**
		 * An object queued on its own (Translate on a page, the column, MCP queue) joins the
		 * picks of the last Translate site, when there are picks: else a Local CLI run (or an
		 * agent's next) would leave it waiting and say there is nothing left.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @return void
		 */
		public static function add_to_scope( $type, $id ) {
			$scope = self::take_scope();
			$ref   = (string) $type . ':' . (int) $id;
			if ( is_array( $scope ) && ! in_array( $ref, $scope, true ) ) {
				$scope[] = $ref;
				update_option( self::SCOPE, $scope, false );
			}
		}

		/**
		 * The picks for a new run. They stay until the next Translate site: each
		 * language runs on its own, and Continue translating goes on with them.
		 *
		 * @return array|null
		 */
		private static function take_scope() {
			wp_cache_delete( self::SCOPE, 'options' );
			$scope = get_option( self::SCOPE, null );
			return is_array( $scope ) ? $scope : null;
		}

		/**
		 * Whether a run translates this object (theme and plugin text follows the site text).
		 *
		 * @param array  $state Relay state.
		 * @param string $type  Object type.
		 * @param int    $id    Object ID.
		 * @return bool
		 */
		private static function in_scope( array $state, $type, $id ) {
			if ( ! isset( $state['scope'] ) || ! is_array( $state['scope'] ) ) {
				return true;
			}
			if ( 'string' === $type ) {
				return in_array( 'option:0', $state['scope'], true );
			}
			return in_array( $type . ':' . (int) $id, $state['scope'], true );
		}

		/**
		 * An object's title for the progress list, as plain text: WordPress
		 * stores term names (and some post titles) with HTML entities, and the
		 * dashboard escapes the text itself.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @return string
		 */
		private static function title( $type, $id ) {
			$title = '';
			if ( 'post' === $type ) {
				$title = (string) get_post_field( 'post_title', (int) $id, 'raw' );
			} elseif ( 'term' === $type ) {
				$term  = get_term( (int) $id );
				$title = $term && ! is_wp_error( $term ) ? (string) $term->name : '';
			}
			return html_entity_decode( $title, ENT_QUOTES, 'UTF-8' );
		}
	}
}
