<?php
/**
 * UiChemy Multilingual: the translation queue.
 *
 * One job per (object, language): hook `uich_l10n_run`, args
 * array( type, id, lang, attempt ). Action Scheduler (group `uich-l10n`,
 * unique) when it is loaded, else a single WP-Cron event.
 *
 * run(): pending and stale units of the object go to the engine in batches
 * (at most 40 units or 12 000 characters), each answer is sanitised against
 * its source and stored with put_machine() (which never touches human, review
 * or reviewed units). A page's writer then keeps its slug unit and fires the
 * purge hooks (Uich_L10n_Writer_Overlay). An engine that is
 * unavailable (no AI client, wp_supports_ai() false, no provider, prompt
 * prevented) leaves the units pending and records why; other errors are
 * retried three times with a growing delay.
 *
 * Jobs run as no user: run() sets the current user to 0 and puts it back
 * afterwards, whoever's request runs it (Action Scheduler's async runner
 * forwards the cookies of whoever loaded wp-admin; WP-CLI may pass --user).
 * The capability was checked when the work was asked for (the save, the REST
 * route, the CLI).
 *
 * Retries are scheduled only by the job hook. An inline run (WP-CLI --sync,
 * a direct call) reports its error and, when it succeeds, removes the jobs
 * still waiting for the same object and language, which it made redundant.
 * A waiting retry never stops a new save from enqueueing a job now: the new
 * job replaces it.
 *
 * Also:
 *   - translation memory first: a unit whose source a person already
 *     translated in that language takes that text (`reviewed`, engine `tm`)
 *     and never reaches the engine ("Learn from my edits" on);
 *   - fan_out(): one job per object and language for every object with units
 *     in some states (re-translate), 200 objects per `uich_l10n_fanout`
 *     run; also the park/restore pass after the address rules changed;
 *   - safety-net strings: type `string` (object 0) jobs translate what
 *     Uich_L10n_Strings::waiting() lists, re-queue while more wait, and fire
 *     `uichemy/l10n/strings_translated` with the pages the strings were seen on.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Queue' ) ) {

	/**
	 * Queue and runner.
	 */
	class Uich_L10n_Queue {

		/**
		 * Job hook.
		 */
		const HOOK = 'uich_l10n_run';

		/**
		 * Action Scheduler group.
		 */
		const GROUP = 'uich-l10n';

		/**
		 * Most units per engine call.
		 */
		const BATCH_UNITS = 40;

		/**
		 * Most characters per engine call.
		 */
		const BATCH_CHARS = 12000;

		/**
		 * Retries after the first attempt.
		 */
		const RETRIES = 3;

		/**
		 * Most failed objects remembered.
		 */
		const FAILED_MAX = 500;

		/**
		 * Most splits of one batch (an answer cut off at the output limit, or not
		 * JSON, is retried as two halves), and most broken answers a run takes
		 * before any batch came back (the engine is broken, not one text).
		 */
		const SPLITS = 8;

		/**
		 * Status option (not autoloaded): last error, last run.
		 */
		const STATE = 'uich_l10n_queue';

		/**
		 * Engine errors that no retry can fix.
		 */
		/**
		 * Whether run() was called by the job hook (retries allowed).
		 *
		 * @var bool
		 */
		private static $in_job = false;

		/**
		 * Pages and templates whose global widget / embedded templates are being
		 * translated now: id => true (a template inside a template is reached
		 * too, a loop is not followed).
		 *
		 * @var array<int,bool>
		 */
		private static $in_globals = array();

		/**
		 * Templates already tried in the current page job: id => true (a template
		 * two others embed is tried once).
		 *
		 * @var array<int,bool>
		 */
		private static $globals_seen = array();

		/**
		 * Run locks this process holds: lock name => { depth, handle } (handle: what
		 * acquire() returned, a MySQL lock or a lock row).
		 *
		 * @var array<string,array>
		 */
		private static $locks = array();

		/**
		 * Errors of the whole site (no AI connection, Free, test engine off, the AI
		 * service over its quota or rejecting the key): the status screen says so
		 * once; they are not failures of single objects. A quota or a provider with
		 * no model right now is retried (not PERMANENT).
		 */
		const NOT_FAILURES = array( 'uich_l10n_ai_pro', 'uich_l10n_ai_missing', 'uich_l10n_ai_unsupported', 'uich_l10n_ai_no_provider', 'uich_l10n_ai_no_model', 'uich_l10n_ai_quota', 'uich_l10n_ai_auth', 'uich_l10n_ai_not_approved', 'uich_l10n_pseudo_off', 'uich_l10n_busy', 'uich_l10n_cli_wait' );

		const PERMANENT = array( 'prompt_prevented', 'uich_l10n_ai_missing', 'uich_l10n_ai_unsupported', 'uich_l10n_ai_no_provider', 'uich_l10n_ai_auth', 'uich_l10n_ai_pro', 'uich_l10n_unit_too_long', 'uich_l10n_pseudo_off', 'prompt_client_error', 'prompt_invalid_argument', 'uich_l10n_excluded', 'uich_l10n_strings_refused', 'uich_l10n_cli_wait' );
		/**
		 * Fan-out hook: args array( { job: 'enqueue'|'exclusions'|'fields'|'media', scope, states, after } ).
		 */
		const FANOUT_HOOK = 'uich_l10n_fanout';

		/**
		 * Objects per fan-out run.
		 */
		const FANOUT_PAGE = 200;

		/**
		 * Safety-net strings per string job.
		 */
		const STRINGS_PER_JOB = 400;

		/**
		 * Hooks.
		 *
		 * @return void
		 */
		public static function init() {
			add_action( self::HOOK, array( __CLASS__, 'handle' ), 10, 4 );
			add_action( self::SWEEP, array( __CLASS__, 'sweep' ) );
			add_action( self::BATCH_HOOK, array( __CLASS__, 'handle_batch' ), 10, 0 );
			add_action( self::FANOUT_HOOK, array( __CLASS__, 'handle_fanout' ), 10, 1 );
			add_action( 'uichemy/l10n/strings_found', array( __CLASS__, 'on_strings_found' ), 10, 1 );
			add_action( self::DISCOVER_HOOK, array( __CLASS__, 'discover' ), 10, 0 );
			add_action( self::SWEEP, array( __CLASS__, 'schedule_discovery' ), 20, 0 );
			// An Action Scheduler action is background work, whoever's request its runner is in
			// (Uich_L10n_Core::person()): it never holds, releases or is gated as a person.
			add_action( 'action_scheduler_begin_execute', array( 'Uich_L10n_Core', 'background_begin' ), 0, 0 );
			add_action( 'action_scheduler_after_execute', array( 'Uich_L10n_Core', 'background_end' ), PHP_INT_MAX, 0 );
			add_action( 'action_scheduler_failed_execute', array( 'Uich_L10n_Core', 'background_end' ), PHP_INT_MAX, 0 );
			// A post or term deleted for good takes its waiting jobs with it (before its units go, priority 10).
			add_action( 'before_delete_post', array( __CLASS__, 'on_delete_post' ), 5, 1 );
			add_action( 'delete_attachment', array( __CLASS__, 'on_delete_post' ), 5, 1 );
			add_action( 'pre_delete_term', array( __CLASS__, 'on_delete_term' ), 5, 1 );
			// Scheduled from wp-admin and cron runs only (no option write on a page view). No sweep
			// scheduled means a fresh start (first run, or the plugin activated again after deactivation
			// removed every job): the first sweep runs in a minute, so waiting texts get their jobs back
			// without waiting an hour; then hourly.
			if ( ( is_admin() || wp_doing_cron() ) && ! wp_next_scheduled( self::SWEEP ) ) {
				wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', self::SWEEP );
			}
		}

		/**
		 * `before_delete_post` / `delete_attachment` (5): remove the waiting jobs of a post
		 * deleted for good, in each language that still had work for it (read before
		 * Uich_L10n_Core removes its units).
		 *
		 * @param int $post_id Post ID.
		 * @return void
		 */
		public static function on_delete_post( $post_id ) {
			self::drop_jobs_of( 'post', (int) $post_id );
		}

		/**
		 * `pre_delete_term` (5): remove the waiting jobs of a term being deleted.
		 *
		 * @param int $term_id Term ID.
		 * @return void
		 */
		public static function on_delete_term( $term_id ) {
			self::drop_jobs_of( 'term', (int) $term_id );
		}

		/**
		 * Remove the waiting jobs of an object, in each language with pending or stale units.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @return void
		 */
		private static function drop_jobs_of( $type, $id ) {
			global $wpdb;
			if ( $id <= 0 || ! Uich_L10n_Schema::ready() ) {
				return;
			}
			$table = Uich_L10n_Schema::units_table();
			$langs = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT lang FROM {$table} WHERE object_type = %s AND object_id = %d AND state IN ('pending','stale')", (string) $type, (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
			foreach ( (array) $langs as $lang ) {
				self::unschedule( (string) $type, (int) $id, (string) $lang );
			}
		}

		/**
		 * Discovery hook (safety net): request published pages in each secondary
		 * language as a signed anonymous visitor (Uich_L10n_Safety_Net::discover()),
		 * so text no object owns (theme, plugins) is recorded. A visitor's view never
		 * records (one page model): this job is the only way new strings are found.
		 */
		const DISCOVER_HOOK = 'uich_l10n_discover';

		/**
		 * Pages one discovery run requests (each in every secondary language where it is live).
		 */
		const DISCOVER_PAGES = 20;

		/**
		 * Discovery cursor (option, not autoloaded): { id: last post ID done, due: Unix time
		 * of the next pass }. A pass runs a batch per hourly sweep until every page was
		 * requested, then waits a day.
		 */
		const DISCOVER_AT = 'uich_l10n_discover_at';

		/**
		 * The hourly sweep (cron only, priority 20): queue one discovery run when the
		 * safety net is on, a pass is due and none is waiting.
		 *
		 * @return bool Whether a run was queued.
		 */
		public static function schedule_discovery() {
			if ( ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
				return false;
			}
			if ( ! Uich_L10n_Core::active() || ! Uich_L10n_Languages::get( 'safety' ) || ! Uich_L10n_Languages::secondary() ) {
				return false;
			}
			if ( ! function_exists( 'as_enqueue_async_action' ) || ! function_exists( 'as_has_scheduled_action' ) ) {
				return false;
			}
			$at = get_option( self::DISCOVER_AT, array() );
			if ( is_array( $at ) && isset( $at['due'] ) && time() < (int) $at['due'] ) {
				return false;
			}
			if ( as_has_scheduled_action( self::DISCOVER_HOOK, null, self::GROUP ) ) {
				return false;
			}
			return (bool) as_enqueue_async_action( self::DISCOVER_HOOK, array(), self::GROUP, true );
		}

		/**
		 * One discovery run: the next DISCOVER_PAGES published pages (translated post
		 * types, by ID), each requested in every secondary language where it is live.
		 * Runs from Action Scheduler (or WP-CLI), never from a page view.
		 *
		 * @return int Requests made.
		 */
		public static function discover() {
			global $wpdb;
			if ( ! wp_doing_cron() && ! is_admin() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) { // Action Scheduler (cron, its admin-ajax runner) or WP-CLI only.
				return 0;
			}
			if ( ! Uich_L10n_Core::active() || ! Uich_L10n_Languages::get( 'safety' ) || ! class_exists( 'Uich_L10n_Safety_Net' ) || ! class_exists( 'Uich_L10n_Overlay_Posts' ) ) {
				return 0;
			}
			$codes = array_map( 'strval', array_keys( Uich_L10n_Languages::secondary() ) );
			$types = Uich_L10n_Languages::post_types();
			if ( ! $codes || ! $types ) {
				return 0;
			}
			$at    = get_option( self::DISCOVER_AT, array() );
			$after = is_array( $at ) && isset( $at['id'] ) ? (int) $at['id'] : 0;
			$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			$ids   = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$in}) AND ID > %d ORDER BY ID LIMIT %d", array_merge( $types, array( $after, self::DISCOVER_PAGES ) ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %s per type.
			$n     = 0;
			foreach ( $ids as $id ) {
				foreach ( $codes as $code ) {
					if ( ! Uich_L10n_Overlay_Posts::live( $id, $code ) ) {
						continue;
					}
					$url = (string) Uich_L10n_Links_Filter::permalink_in( $id, $code );
					if ( '' !== $url ) {
						Uich_L10n_Safety_Net::discover( $url );
						++$n;
					}
				}
				// The cursor moves after every page: a run cut short (max_execution_time, a slow
				// page) goes on from there next time instead of asking the same pages again.
				update_option(
					self::DISCOVER_AT,
					array(
						'id'  => (int) $id,
						'due' => 0,
					),
					false
				);
			}
			$done = count( $ids ) < self::DISCOVER_PAGES;
			if ( $done ) {
				// The end of a pass: each language's search results and not-found pages, whose texts no post shows.
				foreach ( $codes as $code ) {
					foreach ( Uich_L10n_Safety_Net::view_urls( $code ) as $url ) {
						Uich_L10n_Safety_Net::discover( $url );
						++$n;
					}
				}
			}
			update_option(
				self::DISCOVER_AT,
				array(
					'id'  => $done ? 0 : (int) end( $ids ),
					'due' => $done ? time() + DAY_IN_SECONDS : 0,
				),
				false
			);
			return $n;
		}

		/**
		 * Hourly safety net: WP-Cron keeps every event in one option, so two
		 * processes writing it at once can lose a job, and a site-wide pause
		 * (quota, no connection) ends with texts still waiting. Objects with
		 * waiting texts and no job get one again; objects whose last run failed
		 * for good are left to "Retry failed".
		 */
		const SWEEP = 'uich_l10n_sweep';

		/**
		 * Most objects one sweep queues.
		 */
		const SWEEP_MAX = 50;

		/**
		 * Where the last sweep stopped (option, not autoloaded): { type, id, lang }.
		 * The next one goes on from there, so objects later in the table are
		 * reached even when the first ones keep failing or have a job.
		 */
		const SWEEP_AT = 'uich_l10n_sweep_at';

		/**
		 * WP-Cron only (no Action Scheduler): one event runs the jobs a sweep found,
		 * listed in the option CRON_BATCH (not autoloaded) as [ type, id, lang ] each,
		 * instead of one event per object and language: each event was a rewrite of
		 * the autoloaded `cron` option (314 events after one sweep pass).
		 */
		const BATCH_HOOK = 'uich_l10n_run_batch';
		const CRON_BATCH = 'uich_l10n_cron_batch';

		/**
		 * Seconds one batch event spends on jobs before it hands the rest to the next one.
		 */
		const BATCH_SECONDS = 20;

		/**
		 * Most jobs the WP-Cron batch option holds (a sweep finds the rest later).
		 */
		const BATCH_MAX = 2000;

		/**
		 * Seconds a batch read-modify-write waits for the batch lock.
		 */
		const BATCH_LOCK_WAIT = 3;

		/**
		 * Jobs this sweep adds to the batch: "type:id:lang" => [ type, id, lang ].
		 *
		 * @var array<string,array>
		 */
		private static $batch = array();

		/**
		 * The stored batch's keys this request (null until read).
		 *
		 * @var array<string,bool>|null
		 */
		private static $batched = null;

		/**
		 * Whether this request's end-of-request batch flush has run: a job queued after it
		 * (shutdown work of later plugins, a late sync) is stored at once instead.
		 *
		 * @var bool
		 */
		private static $flushed_late = false;

		/**
		 * Most images one page job checks for alt text.
		 *
		 * @var int
		 */
		const MEDIA_CAP = 100;

		/**
		 * Queue every object (and language) that has waiting texts but no job.
		 *
		 * @return int Jobs queued.
		 */
		public static function sweep() {
			if ( ! Uich_L10n_Core::active() || ! Uich_L10n_Schema::ready() || ! Uich_L10n_Languages::get( 'auto' ) ) {
				return 0;
			}
			if ( 'cli' === Uich_L10n_Pipeline::engine()->id() ) {
				return 0; // The Local CLI translates only while the Multilingual screen relays (Uich_L10n_Relay).
			}
			global $wpdb;
			$codes = array_map( 'strval', array_keys( Uich_L10n_Languages::secondary() ) );
			if ( ! $codes ) {
				return 0;
			}
			$table  = Uich_L10n_Schema::units_table();
			$in     = implode( ',', array_fill( 0, count( $codes ), '%s' ) );
			$failed = array();
			foreach ( self::failed() as $row ) {
				$failed[ $row['type'] . ':' . (int) $row['id'] . ':' . $row['lang'] ] = true;
			}
			$at    = get_option( self::SWEEP_AT, array() );
			$at    = is_array( $at ) && isset( $at['type'], $at['id'], $at['lang'] ) ? $at : null;
			$after = 'object_type > %s OR ( object_type = %s AND ( object_id > %d OR ( object_id = %d AND lang > %s ) ) )';
			$n     = 0;
			$cron  = ! self::scheduler(); // WP-Cron: one batch event for the whole sweep (batch_flush()).
			try {
				// From where the last sweep stopped to the end, then (once) from the start up to there.
				foreach ( $at ? array( 'after', 'before' ) : array( 'all' ) as $part ) {
					$args = $codes;
					$more = '';
					if ( 'all' !== $part ) {
						$more = 'after' === $part ? " AND ( {$after} )" : " AND NOT ( {$after} )";
						$args = array_merge( $args, array( (string) $at['type'], (string) $at['type'], (int) $at['id'], (int) $at['id'], (string) $at['lang'] ) );
					}
					// Units held for an Editor are no work for the sweep.
					$free = Uich_L10n_Units::holds() ? ' AND held = 0' : '';
					$rows = $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT object_type, object_id, lang FROM {$table} WHERE state IN ('pending','stale'){$free} AND lang IN ({$in}){$more} ORDER BY object_type, object_id, lang LIMIT 500", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Table name and placeholders only.
					foreach ( (array) $rows as $row ) {
						$type = (string) $row['object_type'];
						$id   = (int) $row['object_id'];
						$lang = (string) $row['lang'];
						if ( $n >= self::SWEEP_MAX ) {
							// Full: the next sweep starts at this object.
							self::sweep_at( $type, $id, $lang, true );
							return $n;
						}
						if ( isset( $failed[ "{$type}:{$id}:{$lang}" ] ) ) {
							continue;
						}
						if ( 'post' === $type && ( ! get_post( $id ) || 'trash' === get_post_status( $id ) || ! Uich_L10n_Pipeline::is_source( $id ) ) ) {
							continue;
						}
						if ( self::has_job( $type, $id, $lang ) ) {
							continue;
						}
						if ( $cron ? self::batch_add( $type, $id, $lang ) : self::enqueue( $type, $id, $lang, 0, $n * 5 ) ) {
							++$n;
						}
					}
					if ( 500 === count( (array) $rows ) ) {
						// More rows than one read: the next sweep goes on after the last one.
						$last = end( $rows );
						self::sweep_at( (string) $last['object_type'], (int) $last['object_id'], (string) $last['lang'], false );
						return $n;
					}
				}
				delete_option( self::SWEEP_AT ); // Every object was looked at.
				return $n;
			} finally {
				self::batch_flush();
			}
		}

		/**
		 * Add a job to this sweep's WP-Cron batch.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code.
		 * @return bool Whether it is in the batch.
		 */
		private static function batch_add( $type, $id, $lang ) {
			// As enqueue(): no user check; held units are left out by the sweep's query and run().
			self::$batch[ $type . ':' . (int) $id . ':' . $lang ] = array( (string) $type, (int) $id, (string) $lang );
			return true;
		}

		/**
		 * Store this request's batch (one option write) and schedule its event once.
		 * When the batch lock is not had in time, the option is not written unlocked:
		 * each job gets its own WP-Cron event instead (as before the batch), so none is lost.
		 *
		 * @return void
		 */
		public static function batch_flush() {
			if ( ! self::$batch ) {
				// Nothing new: still make sure a stored list has its event (one lost to a race on the
				// `cron` option, or removed on deactivation), else its jobs would wait forever while
				// has_job() keeps the sweep from queueing them again.
				if ( ! self::scheduler() && ! wp_next_scheduled( self::BATCH_HOOK ) ) {
					wp_cache_delete( self::CRON_BATCH, 'options' );
					$stored = get_option( self::CRON_BATCH, array() );
					if ( is_array( $stored ) && $stored ) {
						wp_schedule_single_event( time(), self::BATCH_HOOK );
					}
				}
				return;
			}
			if ( doing_action( 'shutdown' ) || did_action( 'shutdown' ) ) {
				self::$flushed_late = true; // Jobs added after this point are stored at once (enqueue()).
			}
			$jobs        = self::$batch;
			self::$batch = array();
			$locked      = self::batch_lock();
			$extra       = array(); // Jobs that get their own event.
			if ( false === $locked ) {
				$extra = $jobs;
			} else {
				try {
					wp_cache_delete( self::CRON_BATCH, 'options' ); // Another process may have written it.
					$list = get_option( self::CRON_BATCH, array() );
					$list = is_array( $list ) ? $list : array();
					foreach ( $jobs as $key => $job ) {
						if ( count( $list ) >= self::BATCH_MAX && ! isset( $list[ $key ] ) ) {
							$extra[ $key ] = $job; // Full.
							continue;
						}
						$list[ $key ] = $job;
					}
					update_option( self::CRON_BATCH, $list, false );
				} finally {
					self::batch_unlock( $locked );
				}
			}
			self::$batched = null;
			foreach ( $extra as $job ) {
				$args = array( (string) $job[0], (int) $job[1], (string) $job[2], 0 );
				if ( ! wp_next_scheduled( self::HOOK, $args ) ) {
					wp_schedule_single_event( time(), self::HOOK, $args );
				}
			}
			if ( count( $extra ) < count( $jobs ) && ! wp_next_scheduled( self::BATCH_HOOK ) ) {
				wp_schedule_single_event( time(), self::BATCH_HOOK );
			}
		}

		/**
		 * Name of the WP-Cron batch option's lock (per site, under MySQL's 64 characters).
		 *
		 * @return string
		 */
		private static function batch_lock_name() {
			global $wpdb;
			return 'uich_l10n_batch_' . md5( $wpdb->prefix );
		}

		/**
		 * Take the lock of the WP-Cron batch option, waiting up to BATCH_LOCK_WAIT
		 * seconds (acquire(): MySQL GET_LOCK, else a lock row).
		 *
		 * @return string|false Handle, or false when it was not had in time (then the option is not written).
		 */
		private static function batch_lock() {
			return self::acquire( self::batch_lock_name(), self::BATCH_LOCK_WAIT );
		}

		/**
		 * Release the lock taken by batch_lock().
		 *
		 * @param string|false $locked What batch_lock() returned.
		 * @return void
		 */
		private static function batch_unlock( $locked ) {
			self::release( self::batch_lock_name(), $locked );
		}

		/**
		 * The WP-Cron batch event: run the listed jobs, oldest first, for at most
		 * BATCH_SECONDS; what is left waits for the next event (scheduled once).
		 *
		 * @return int Jobs run.
		 */
		public static function handle_batch() {
			$start = microtime( true );
			$done  = 0;
			do {
				$job    = null;
				$locked = self::batch_lock();
				if ( false === $locked ) {
					break; // Another process writes the list right now: the next event goes on (scheduled below).
				}
				try {
					wp_cache_delete( self::CRON_BATCH, 'options' ); // Another process may have written it.
					$list = get_option( self::CRON_BATCH, array() );
					$list = is_array( $list ) ? $list : array();
					if ( $list ) {
						$job = array_shift( $list );
						update_option( self::CRON_BATCH, $list, false ); // Taken before it runs: a fatal job is not run again and again.
					}
				} finally {
					self::batch_unlock( $locked );
				}
				if ( null === $job ) {
					break;
				}
				self::$batched = null;
				if ( is_array( $job ) && 3 === count( $job ) ) {
					self::handle( (string) $job[0], (int) $job[1], (string) $job[2], 0 );
					++$done;
				}
			} while ( microtime( true ) - $start < self::BATCH_SECONDS );
			$locked = self::batch_lock();
			try {
				wp_cache_delete( self::CRON_BATCH, 'options' );
				$left = get_option( self::CRON_BATCH, array() );
				if ( false !== $locked && ( ! is_array( $left ) || ! $left ) ) {
					delete_option( self::CRON_BATCH ); // Under the lock only: a batch_flush() at this moment is not lost.
				}
			} finally {
				self::batch_unlock( $locked );
			}
			if ( is_array( $left ) && $left && ! wp_next_scheduled( self::BATCH_HOOK ) ) {
				wp_schedule_single_event( time() + 5, self::BATCH_HOOK );
			}
			return $done;
		}

		/**
		 * Store where the next sweep starts.
		 *
		 * @param string $type      Object type.
		 * @param int    $id        Object ID.
		 * @param string $lang      Language code.
		 * @param bool   $inclusive Start at this object (else after it).
		 * @return void
		 */
		private static function sweep_at( $type, $id, $lang, $inclusive ) {
			if ( $inclusive ) {
				$lang = ''; // Every language of this object sorts after ''.
			}
			update_option(
				self::SWEEP_AT,
				array(
					'type' => (string) $type,
					'id'   => (int) $id,
					'lang' => (string) $lang,
				),
				false
			);
		}

		/**
		 * Schedule a job (once per object and language).
		 *
		 * @param string $type    Object type.
		 * @param int    $id      Object ID.
		 * @param string $lang    Language code.
		 * @param int    $attempt Attempt number.
		 * @param int    $delay   Seconds from now.
		 * @return bool Whether a job is scheduled.
		 */
		public static function enqueue( $type, $id, $lang, $attempt = 0, $delay = 0 ) {
			// No user check here: retries, the strings chain and fan-outs queued by a job
			// must not depend on whose request the job runs in. Where a person starts work, the
			// caller checks Uich_L10n_Core::may_start_ai(); what such a person changed is held on
			// its units, and run() never translates a held unit.
			$args = array( (string) $type, (int) $id, (string) $lang, (int) $attempt );
			if ( self::scheduler() ) {
				// Skip only when the same job is still waiting; a running one may
				// have read the object before this change. (Action Scheduler's own
				// `unique` flag is per hook and group, not per args, so it is not used).
				if ( self::waiting( $args ) ) {
					return true;
				}
				if ( 0 === (int) $attempt ) {
					// A fresh job does what a delayed retry would have done.
					self::unschedule( $type, $id, $lang, 1 );
				}
				$job = $delay > 0
					? as_schedule_single_action( time() + (int) $delay, self::HOOK, $args, self::GROUP )
					: as_enqueue_async_action( self::HOOK, $args, self::GROUP );
				return (bool) $job;
			}
			if ( wp_next_scheduled( self::HOOK, $args ) ) {
				return true;
			}
			if ( 0 === (int) $attempt ) {
				self::unschedule( $type, $id, $lang, 1 );
			}
			if ( 0 === (int) $attempt && (int) $delay <= 0 ) {
				// A fresh job joins the WP-Cron batch (one event for all of them, stored once at the
				// end of the request) instead of an event per object and language: a save queues one
				// per language, and every event rewrites the autoloaded `cron` option.
				self::batch_add( $type, $id, $lang );
				if ( self::$flushed_late ) {
					self::batch_flush(); // The end-of-request flush has run already: store it now, or it is lost.
				} elseif ( ! has_action( 'shutdown', array( __CLASS__, 'batch_flush' ) ) ) {
					add_action( 'shutdown', array( __CLASS__, 'batch_flush' ), 1000, 0 ); // After other shutdown work that queues jobs.
				}
				return true;
			}
			return true === wp_schedule_single_event( time() + (int) $delay, self::HOOK, $args, true );
		}

		/**
		 * Whether the same job is pending in Action Scheduler (not running).
		 *
		 * @param array $args Job args.
		 * @return bool
		 */
		private static function waiting( array $args ) {
			return (bool) as_get_scheduled_actions(
				array(
					'hook'     => self::HOOK,
					'args'     => $args,
					'group'    => self::GROUP,
					'status'   => 'pending',
					'per_page' => 1,
				),
				'ids'
			);
		}

		/**
		 * Whether any attempt for one object and language is still waiting.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code.
		 * @return bool
		 */
		private static function has_job( $type, $id, $lang ) {
			if ( null === self::$batched ) {
				$list          = get_option( self::CRON_BATCH, array() );
				self::$batched = is_array( $list ) ? array_fill_keys( array_keys( $list ), true ) : array();
			}
			if ( isset( self::$batched[ $type . ':' . (int) $id . ':' . $lang ] ) || isset( self::$batch[ $type . ':' . (int) $id . ':' . $lang ] ) ) {
				return true; // Waits in the WP-Cron batch (stored, or stored at the end of this request).
			}
			for ( $attempt = 0; $attempt <= self::RETRIES; $attempt++ ) {
				$args = array( (string) $type, (int) $id, (string) $lang, $attempt );
				if ( self::scheduler() ? self::waiting( $args ) : wp_next_scheduled( self::HOOK, $args ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Remove the jobs waiting for one object and language, from an attempt on.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code.
		 * @param int    $from First attempt number to remove.
		 * @return void
		 */
		public static function unschedule( $type, $id, $lang, $from = 0 ) {
			if ( 0 === (int) $from ) {
				unset( self::$batch[ $type . ':' . (int) $id . ':' . $lang ] ); // Not stored yet: dropped here.
			}
			for ( $attempt = (int) $from; $attempt <= self::RETRIES; $attempt++ ) {
				$args = array( (string) $type, (int) $id, (string) $lang, $attempt );
				if ( self::scheduler() && function_exists( 'as_unschedule_all_actions' ) ) {
					if ( self::waiting( $args ) ) {
						self::drop_actions( self::HOOK, $args );
					}
				} else {
					wp_clear_scheduled_hook( self::HOOK, $args );
				}
			}
		}

		/**
		 * Delete the waiting Action Scheduler jobs of a hook and exact arguments in the module's
		 * group. Cancelling would leave them as "canceled" rows under Tools > Scheduled Actions,
		 * one per job a run made redundant; when the store cannot delete,
		 * they are cancelled as before.
		 *
		 * @param string $hook Hook.
		 * @param array  $args Exact job arguments.
		 * @return void
		 */
		public static function drop_actions( $hook, array $args ) {
			$query = array(
				'hook'     => (string) $hook,
				'args'     => $args,
				'group'    => self::GROUP,
				'status'   => 'pending',
				'per_page' => 100,
			);
			$done  = false;
			if ( function_exists( 'as_get_scheduled_actions' ) && class_exists( 'ActionScheduler' ) && is_callable( array( 'ActionScheduler', 'store' ) ) ) {
				try {
					$store = ActionScheduler::store();
					for ( $round = 0; $round < 20; $round++ ) {
						$ids = as_get_scheduled_actions( $query, 'ids' );
						if ( ! $ids ) {
							$done = true;
							break;
						}
						foreach ( $ids as $action_id ) {
							$store->delete_action( (int) $action_id );
						}
					}
				} catch ( Throwable $e ) {
					$done = false;
				}
			}
			if ( ! $done && function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( $hook, $args, self::GROUP );
			}
		}

		/**
		 * Whether Action Scheduler can take jobs now.
		 *
		 * @return bool
		 */
		public static function scheduler() {
			$ready = function_exists( 'as_enqueue_async_action' ) && function_exists( 'as_get_scheduled_actions' )
				&& class_exists( 'ActionScheduler' ) && method_exists( 'ActionScheduler', 'is_initialized' ) && ActionScheduler::is_initialized();
			if ( ! $ready ) {
				return false;
			}
			/**
			 * Filters whether jobs go to Action Scheduler (else WP-Cron).
			 *
			 * Default: yes, unless the AI plugin's Connector Approvals are on. Those
			 * name the caller of an AI request after the outermost plugin on the call
			 * stack; inside Action Scheduler that is the plugin shipping it (often
			 * WooCommerce), which is not approved, so every background translation
			 * would be blocked. In a WP-Cron run the outermost plugin is UiChemy.
			 *
			 * @param bool $use Use Action Scheduler.
			 */
			return (bool) apply_filters( 'uichemy/l10n/use_action_scheduler', ! self::approvals_enforced() );
		}

		/**
		 * Whether the AI plugin's Connector Approvals check every AI request.
		 *
		 * @return bool
		 */
		public static function approvals_enforced() {
			return (bool) get_option( 'wpai_feature_connector-approval_enabled' ) && class_exists( '\WordPress\AI\Connector_Approval\Http_Guard' );
		}

		/**
		 * Job callback.
		 *
		 * @param string $type    Object type.
		 * @param int    $id      Object ID.
		 * @param string $lang    Language code.
		 * @param int    $attempt Attempt number.
		 * @return void
		 */
		public static function handle( $type, $id = 0, $lang = '', $attempt = 0 ) {
			$was          = self::$in_job;
			self::$in_job = true;
			Uich_L10n_Core::background_begin();
			try {
				self::run( (string) $type, (int) $id, (string) $lang, (int) $attempt );
			} finally {
				Uich_L10n_Core::background_end();
				self::$in_job = $was;
			}
		}

		/**
		 * Translate what is pending for one object in one language, then run
		 * its page writer (pages: slug unit, purge hooks).
		 *
		 * @param string $type    Object type.
		 * @param int    $id      Object ID.
		 * @param string $lang    Language code.
		 * @param int    $attempt Attempt number (retries schedule attempt + 1).
		 * @return array|WP_Error { translated, pending, error, prepared, memory }
		 */
		public static function run( $type, $id, $lang, $attempt = 0 ) {
			if ( ! Uich_L10n_Core::active() ) {
				return new WP_Error( 'uich_l10n_inactive', __( 'UiChemy Multilingual is not running.', 'uichemy' ) );
			}
			if ( ! Uich_L10n_Languages::is_secondary( $lang ) ) {
				return new WP_Error( 'uich_l10n_lang', __( 'Unknown language.', 'uichemy' ) );
			}
			// Who runs the job does not matter (an Action Scheduler runner can run in any
			// visitor's request). Units held for an Editor are skipped in translate(), read at run time.
			// The source was trashed or deleted after the job was queued: nothing to
			// translate, and not a failure (no error card, no retry). Restoring and
			// saving it queues it again.
			if ( 'post' === $type && ( ! get_post( (int) $id ) || in_array( get_post_status( (int) $id ), array( 'trash', 'auto-draft' ), true ) ) ) {
				return new WP_Error( 'uich_l10n_source_gone', __( 'The source is in the trash or deleted.', 'uichemy' ) );
			}
			if ( 'post' === $type && Uich_L10n_Pipeline::excluded( (int) $id ) ) {
				return new WP_Error( 'uich_l10n_excluded', __( 'This page is set to "Don\'t translate".', 'uichemy' ) );
			}
			// One run per object and language at a time: two would pay the engine
			// twice. A job that finds it busy runs
			// again in a minute (the other run may have read the object before the
			// change that queued this one).
			if ( ! self::lock( $type, $id, $lang ) ) {
				if ( self::$in_job ) {
					self::enqueue( $type, $id, $lang, $attempt, 60 );
				}
				return new WP_Error( 'uich_l10n_busy', __( 'This item is being translated by another process right now. Try again in a minute.', 'uichemy' ) );
			}
			$inline = ! self::$in_job;
			return Uich_L10n_Pipeline::as_system(
				function () use ( $type, $id, $lang, $attempt, $inline ) {
					Uich_L10n_Context::push( '' );
					// A page's first translation makes it live in the language: its other
					// languages' cached pages list it in hreflang and the switcher.
					if ( 'post' === $type && class_exists( 'Uich_L10n_Compat_Cache' ) ) {
						Uich_L10n_Compat_Cache::watch_live( (int) $id, array( (string) $lang ) );
					}
					try {
						$result = self::translate( $type, $id, $lang, $attempt );
					} finally {
						Uich_L10n_Context::pop();
						self::unlock( $type, $id, $lang );
					}
					if ( 'post' === $type && class_exists( 'Uich_L10n_Compat_Cache' ) ) {
						Uich_L10n_Compat_Cache::live_changed( (int) $id, array( (string) $lang ) );
					}
					// Pages announce their addresses from their writer; a product or a term translated
					// by a job is announced here (its address, the language's home, its archives).
					if ( in_array( $type, array( 'post', 'term' ), true ) && is_array( $result ) && ! empty( $result['translated'] ) && class_exists( 'Uich_L10n_Compat_Cache' )
						&& ! ( 'post' === $type && class_exists( 'Uich_L10n_Overlay_Posts' ) && Uich_L10n_Overlay_Posts::is_overlay( (int) $id ) ) ) {
						Uich_L10n_Compat_Cache::object_changed( (string) $type, (int) $id, (string) $lang );
					}
					if ( $inline && is_array( $result ) && '' === $result['error'] ) {
						self::unschedule( $type, $id, $lang, 0 );
					}
					return $result;
				}
			);
		}

		/**
		 * Take the run lock of one object and language without waiting (MySQL GET_LOCK,
		 * released by the server if the process dies; else a lock row). Reentrant.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code.
		 * @return bool False when another process holds it.
		 */
		private static function lock( $type, $id, $lang ) {
			$name = self::lock_name( $type, $id, $lang );
			if ( isset( self::$locks[ $name ] ) ) {
				++self::$locks[ $name ]['depth'];
				return true;
			}
			// Without named locks a lock row (acquire()), kept at most as long as a job may run.
			$got = self::acquire( $name, 0, self::RUN_LOCK_TTL );
			if ( false === $got ) {
				return false;
			}
			self::$locks[ $name ] = array(
				'depth'  => 1,
				'handle' => $got,
			);
			return true;
		}

		/**
		 * Release a run lock taken by lock().
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code.
		 * @return void
		 */
		private static function unlock( $type, $id, $lang ) {
			$name = self::lock_name( $type, $id, $lang );
			if ( ! isset( self::$locks[ $name ] ) || --self::$locks[ $name ]['depth'] > 0 ) {
				return;
			}
			self::release( $name, self::$locks[ $name ]['handle'] );
			unset( self::$locks[ $name ] );
		}

		/**
		 * Run lock name (per site, under MySQL's 64 characters).
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code.
		 * @return string
		 */
		private static function lock_name( $type, $id, $lang ) {
			global $wpdb;
			return 'uich_l10n_run_' . md5( $wpdb->prefix . '|' . (string) $type . ':' . (int) $id . ':' . (string) $lang );
		}

		/**
		 * Whether this database keeps several named locks per connection: MySQL
		 * before 5.7 releases the one held when another is taken (a template or
		 * the status lock would drop the run lock), so runs go unlocked there.
		 *
		 * @return bool
		 */
		public static function named_locks() {
			global $wpdb;
			static $on = null;
			if ( null === $on ) {
				$info = method_exists( $wpdb, 'db_server_info' ) ? (string) $wpdb->db_server_info() : '';
				$on   = false !== stripos( $info, 'mariadb' ) || version_compare( (string) $wpdb->db_version(), '5.7', '>=' );
			}
			return $on;
		}

		/**
		 * Seconds a lock row (where the database has no named locks) is kept when the
		 * process that took it dies without releasing it.
		 */
		const ROW_LOCK_TTL = 60;

		/**
		 * Seconds the run lock row of one object and language lives (a job that dies leaves it).
		 */
		const RUN_LOCK_TTL = 900;

		/**
		 * Lock rows this process holds: option name => { depth, token }.
		 *
		 * @var array<string,array>
		 */
		private static $row_locks = array();

		/**
		 * Take a named lock for a short read-modify-write, waiting up to $wait seconds:
		 * MySQL GET_LOCK where the database keeps several named locks, else a row in the
		 * options table (INSERT IGNORE takes it at once or not at all) that another
		 * process may clear once it is older than ROW_LOCK_TTL.
		 *
		 * @param string $name Lock name (under MySQL's 64 characters).
		 * @param int    $wait Seconds to wait.
		 * @param int    $ttl  Seconds a lock row lives (0: ROW_LOCK_TTL).
		 * @return string|false Handle for release(), false when it was not had in time.
		 */
		public static function acquire( $name, $wait, $ttl = 0 ) {
			global $wpdb;
			if ( self::named_locks() ) {
				$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, (int) $wait ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				if ( null !== $got ) {
					return '1' === (string) $got ? 'db' : false;
				}
				// A lock error: the row lock below.
			}
			$key = 'uich_l10n_lock_' . md5( (string) $name );
			if ( isset( self::$row_locks[ $key ] ) ) {
				++self::$row_locks[ $key ]['depth']; // Held by this process already.
				return 'row';
			}
			$until = microtime( true ) + max( 0, (int) $wait );
			for ( ;; ) {
				$token = ( time() + ( $ttl > 0 ? (int) $ttl : self::ROW_LOCK_TTL ) ) . ':' . uniqid( '', true );
				$added = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $key, $token ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				if ( 1 === (int) $added ) {
					self::$row_locks[ $key ] = array(
						'depth' => 1,
						'token' => $token,
					);
					return 'row';
				}
				$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				if ( null !== $held && (int) $held < time() ) {
					// Left by a process that died: remove that row only, then try again.
					$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $key, $held ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					continue;
				}
				if ( null === $held && false === $added ) {
					return false; // The options table could not be written.
				}
				if ( microtime( true ) >= $until ) {
					return false;
				}
				usleep( 100000 );
			}
		}

		/**
		 * Release a lock taken by acquire().
		 *
		 * @param string       $name   Lock name.
		 * @param string|false $handle What acquire() returned.
		 * @return void
		 */
		public static function release( $name, $handle ) {
			global $wpdb;
			if ( 'db' === $handle ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				return;
			}
			$key = 'uich_l10n_lock_' . md5( (string) $name );
			if ( 'row' !== $handle || ! isset( self::$row_locks[ $key ] ) || --self::$row_locks[ $key ]['depth'] > 0 ) {
				return;
			}
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $key, self::$row_locks[ $key ]['token'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			unset( self::$row_locks[ $key ] );
		}

		/**
		 * Read-modify-write the status option under a lock (jobs running at once
		 * would otherwise drop each other's failed-list rows).
		 *
		 * @param callable $change Gets the stored state, returns the new one (null: no change).
		 * @return void
		 */
		private static function change_state( callable $change ) {
			global $wpdb;
			$name   = 'uich_l10n_queue_' . md5( $wpdb->prefix ); // Under MySQL's 64 characters.
			$locked = self::named_locks() && '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 3)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			try {
				wp_cache_delete( self::STATE, 'options' ); // Another process may have written it.
				$state = get_option( self::STATE, array() );
				$next  = call_user_func( $change, is_array( $state ) ? $state : array() );
				if ( is_array( $next ) ) {
					self::write_state( $next );
				}
			} finally {
				if ( $locked ) {
					$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				}
			}
		}

		/**
		 * Body of `run()`, in the default language context.
		 *
		 * @param string $type    Object type.
		 * @param int    $id      Object ID.
		 * @param string $lang    Language code.
		 * @param int    $attempt Attempt number.
		 * @return array|WP_Error
		 */
		private static function translate( $type, $id, $lang, $attempt ) {
			if ( 'string' === $type ) {
				return self::translate_strings( $lang, $attempt );
			}
			$prepared = 'post' === $type ? Uich_L10n_Pipeline::prepare_keys( (int) $id ) : array( 'sections' => 0 );
			$units    = Uich_L10n_Pipeline::extract( $type, $id );
			if ( is_wp_error( $units ) ) {
				return $units;
			}
			// Texts that are only code are not translated: drop what was stored for them.
			if ( is_callable( array( 'Uich_L10n_Pipeline', 'code_only_keys' ) ) && Uich_L10n_Pipeline::code_only_keys() ) {
				Uich_L10n_Units::delete_keys( $type, (int) $id, Uich_L10n_Pipeline::code_only_keys() );
			}
			$hashes = Uich_L10n_Pipeline::hashes( $units );
			// Keys the source lost since its last sync can never be translated.
			Uich_L10n_Sync::prune( $type, $id, $units );
			// Schema 2: every language's row of these keys carries the source text.
			Uich_L10n_Units::queue( $type, $id, $lang, $hashes, $units );

			$todo = array();
			$held = 0;
			foreach ( Uich_L10n_Units::rows( $type, $id, $lang ) as $row ) {
				if ( in_array( $row['state'], array( 'pending', 'stale' ), true ) && isset( $units[ $row['ukey'] ] ) ) {
					if ( ! empty( $row['held'] ) ) {
						++$held; // Changed by a person without AI permission: waits for an Editor.
						continue;
					}
					$todo[ $row['ukey'] ] = $units[ $row['ukey'] ];
				}
			}
			// In the order the page was read (the engine is told the texts come in page order).
			$todo = array_replace( array_intersect_key( $units, $todo ), $todo );
			$page = 'post' === $type && 'posts' === Uich_L10n_Pipeline::mode( $type, $id );
			if ( $page && isset( $todo['f:slug'] ) ) {
				unset( $todo['f:slug'] ); // The writer makes the slug from the translated title.
			}

			$result = array(
				'translated' => 0,
				'pending'    => count( $todo ),
				'error'      => '',
				'prepared'   => (int) $prepared['sections'],
				'memory'     => 0,
				'held'       => $held,
			);
			$stored = array();
			$error  = self::translate_todo( $type, $id, $lang, $todo, $hashes, $result, $stored );

			if ( $page ) {
				$failed = self::translate_globals( (int) $id, (string) $lang, (int) $attempt );
				// The page job carries it: recorded, retried, and the template is tried again with it.
				$error = $error ? $error : $failed;
				self::translate_media( (int) $id, (string) $lang );
				$writer = Uich_L10n_Pipeline::writer_for( $id );
				if ( $writer ) {
					$done = $writer->write( $id, $lang, Uich_L10n_Units::values( 'post', $id, $lang ) );
					if ( is_wp_error( $done ) ) {
						$error = $error ? $error : $done;
					}
				}
			}

			return self::finish( $error, $result, $type, $id, $lang, $attempt );
		}

		/**
		 * Translate a todo list (key => source): translation memory first, then
		 * the engine in batches.
		 *
		 * @param string $type   Object type.
		 * @param int    $id     Object ID.
		 * @param string $lang   Language code.
		 * @param array  $todo   key => source text.
		 * @param array  $hashes key => source hash.
		 * @param array  $result Run result (by reference): translated, pending, memory.
		 * @param array  $stored Keys stored (by reference).
		 * @return WP_Error|null
		 */
		private static function translate_todo( $type, $id, $lang, array $todo, array $hashes, array &$result, array &$stored ) {
			if ( ! $todo ) {
				return null;
			}
			$todo = self::from_person_memory( $type, $id, $lang, $todo, $hashes, $result, $stored );
			// Up-to-date translations of the same text elsewhere (machine or person).
			$reused = $todo ? self::from_memory( $todo, $hashes, $lang, $type, (int) $id ) : array();
			if ( $reused ) {
				foreach ( $reused as $key => $row ) {
					$reused[ $key ]['source'] = (string) $todo[ $key ];
				}
				Uich_L10n_Units::put_machine( $type, $id, $lang, $reused, 'memory' );
				$todo                  = array_diff_key( $todo, $reused );
				$result['translated'] += count( $reused );
				$result['pending']    -= count( $reused );
				$stored                = array_merge( $stored, array_keys( $reused ) );
			}
			if ( ! $todo ) {
				return null;
			}
			$engine = Uich_L10n_Pipeline::engine();
			$ready  = $engine->available();
			if ( is_wp_error( $ready ) ) {
				// Free: no AI translation, nothing failed (units wait for a person).
				return 'uich_l10n_ai_pro' === $ready->get_error_code() ? null : $ready;
			}
			$from     = Uich_L10n_Languages::default_language();
			$to       = Uich_L10n_Languages::language( $lang );
			$context  = Uich_L10n_Pipeline::context( $type, $id, $lang );
			$batches  = self::batches( $todo );
			$roots    = array_keys( $batches ); // Each batch's first batch (its split budget).
			$left     = array_fill_keys( $roots, self::SPLITS );
			$broken   = 0;
			$answered = false;
			$too_long = null;
			$again    = array();
			$why      = array(); // Why texts are asked again: 'unchanged', 'slug'.
			$second   = null;
			$refused  = array();
			$failure  = null;
			while ( $batches || ( $again && null === $second ) ) {
				if ( ! $batches ) {
					// One explicit second try for sentences the engine sent back untranslated
					// (whatever comes back then is kept: a name may really stay as it is) or
					// as a URL slug (refused if it comes back as one again).
					$second  = true;
					$context = array_merge(
						$context,
						array(
							'retry_unchanged' => true, // The second try (the Local CLI asks it in its own slot).
							'retry_why'       => array_keys( $why ),
						)
					);
					$batches = array_values( self::batches( $again ) );
					$roots   = array();
					foreach ( $batches as $i => $unused ) {
						$roots[]              = 'again' . $i;
						$left[ 'again' . $i ] = self::SPLITS;
					}
					$again = array();
				}
				$batch = array_shift( $batches );
				$root  = array_shift( $roots );
				$out = $engine->translate( $batch, $from['locale'], $to['locale'], self::batch_context( $context, $batch ) );
				if ( is_wp_error( $out ) ) {
					$cut = in_array( $out->get_error_code(), array( 'uich_l10n_bad_response', 'prompt_token_limit_reached' ), true );
					// Nothing came back right yet after this many: the engine is broken, not one text.
					if ( ! $cut || ( ! $answered && ++$broken > self::SPLITS ) ) {
						return $out;
					}
					if ( count( $batch ) > 1 && $left[ $root ] > 0 ) {
						--$left[ $root ];
						$half = (int) ceil( count( $batch ) / 2 );
						array_unshift( $batches, array_slice( $batch, 0, $half, true ), array_slice( $batch, $half, null, true ) );
						array_unshift( $roots, $root, $root );
						continue;
					}
					if ( 'prompt_token_limit_reached' === $out->get_error_code() && 1 === count( $batch ) ) {
						// One unit longer than any answer can be: it waits for a person, the others go on.
						$too_long                          = new WP_Error( 'uich_l10n_unit_too_long', __( 'One text is too long to translate in one answer.', 'uichemy' ), array( 'key' => (string) key( $batch ) ) );
						$refused[ (string) key( $batch ) ] = true;
						continue;
					}
					if ( 1 === count( $batch ) || $answered ) {
						// One text (or a batch out of splits) the engine cannot answer
						// for while others came back: it waits as refused, the rest go on.
						$failure = $out;
						foreach ( array_keys( $batch ) as $key ) {
							$refused[ (string) $key ] = true;
						}
						continue;
					}
					return $out;
				}
				$answered = true;
				$store = array();
				foreach ( $batch as $key => $source ) {
					// A sentence sent back unchanged gets one more, explicit try below.
					if ( null === $second && isset( $out[ $key ] ) && is_string( $out[ $key ] ) && self::came_back_unchanged( (string) $key, (string) $source, $out[ $key ], (string) $from['locale'], (string) $to['locale'] ) ) {
						$again[ $key ]    = $source;
						$why['unchanged'] = true;
						continue;
					}
					// A title or sentence sent back as a URL slug ("comment-ecrire-un-titre"):
					// asked once more, then refused (it would show as the page's title).
					if ( isset( $out[ $key ] ) && is_string( $out[ $key ] ) && self::came_back_as_slug( (string) $key, (string) $source, $out[ $key ] ) ) {
						if ( null === $second ) {
							$again[ $key ] = $source;
							$why['slug']   = true;
						} else {
							$refused[ (string) $key ] = true;
						}
						continue;
					}
					if ( isset( $out[ $key ] ) && is_string( $out[ $key ] ) ) {
						$value = Uich_L10n_Pipeline::clean_value( $key, $out[ $key ], $source );
						if ( '' !== $value && class_exists( 'Uich_L10n_Bases' ) && Uich_L10n_Bases::is_key( (string) $key ) && null !== Uich_L10n_Bases::refusal( (string) $key, (string) $lang, $value ) ) {
							$value = ''; // A base translation that is reserved or taken: refused, the original base stays.
						}
						if ( '' !== $value ) {
							$store[ $key ] = array(
								'value'       => $value,
								'source_hash' => $hashes[ $key ],
								'source'      => (string) $source,
							);
							continue;
						}
					}
					// Missing, or refused by clean_value() (broken markup, lost placeholders).
					$refused[ (string) $key ] = true;
				}
				if ( isset( $store['f:slug'] ) ) {
					$store['f:slug']['value'] = self::slug_in_script( $type, $id, $lang, $store );
				}
				if ( $store ) {
					Uich_L10n_Units::put_machine( $type, $id, $lang, $store, $engine->id() );
					$result['translated'] += count( $store );
					$result['pending']    -= count( $store );
					$stored                = array_merge( $stored, array_keys( $store ) );
					/**
					 * Fires after a batch of units was translated and stored.
					 *
					 * @param string $type  Object type.
					 * @param int    $id    Object ID.
					 * @param string $lang  Language code.
					 * @param int    $count Units stored.
					 */
					do_action( 'uichemy/l10n/translated', $type, $id, $lang, count( $store ) );
				}
			}
			if ( $failure && ! $answered && ! $too_long ) {
				// Not one answer came back (an outage, a model answering in prose): the
				// engine's error, not refused texts (that would count tries against them).
				return $failure;
			}
			if ( $too_long ) {
				// Reported once the rest is done; 'keys' lists every text left unusable.
				$too_long->add_data( array_merge( (array) $too_long->get_error_data(), array( 'keys' => array_keys( $refused ) ) ) );
				return $too_long;
			}
			if ( $refused ) {
				// Without an error these units stay pending and every sweep sends them
				// again. As a failure they are retried a few times, then wait in the
				// failed list (Retry) instead of costing a call on every sweep.
				return new WP_Error(
					'uich_l10n_refused',
					sprintf(
						/* translators: %d: number of texts. */
						_n( '%d text came back from the AI unusable; it waits for a retry or a person.', '%d texts came back from the AI unusable; they wait for a retry or a person.', count( $refused ), 'uichemy' ),
						count( $refused )
					),
					array( 'keys' => array_keys( $refused ) )
				);
			}
			return null;
		}

		/**
		 * The engine context of one batch: the custom-field labels
		 * of the `fld:` units in it only, by unit key.
		 *
		 * @param array $context Object context (Uich_L10n_Pipeline::context()).
		 * @param array $batch   key => source text.
		 * @return array
		 */
		public static function batch_context( array $context, array $batch ) {
			// What each text of the batch is on its page (heading, button, page title, SEO title…).
			if ( class_exists( 'Uich_L10n_Page_Context' ) && isset( $context['object']['type'], $context['object']['id'] ) ) {
				$roles = Uich_L10n_Page_Context::roles( (string) $context['object']['type'], (int) $context['object']['id'], array_keys( $batch ) );
				if ( $roles ) {
					$context['roles'] = $roles;
				}
			}
			$all = isset( $context['fields'] ) && is_array( $context['fields'] ) ? $context['fields'] : array();
			unset( $context['fields'] );
			if ( ! $all || ! class_exists( 'Uich_L10n_Field_Units' ) ) {
				return $context;
			}
			$fields = array();
			foreach ( array_keys( $batch ) as $key ) {
				$leaf = 0 === strpos( (string) $key, 'fld:' ) ? Uich_L10n_Field_Units::leaf_key( (string) $key ) : '';
				if ( '' !== $leaf && isset( $all[ $leaf ] ) ) {
					$fields[ (string) $key ] = $all[ $leaf ];
				}
			}
			if ( $fields ) {
				$context['fields'] = $fields;
			}
			return $context;
		}

		/**
		 * Translation memory before the engine: units whose source a
		 * person already translated in this language take that text as
		 * `reviewed`, engine `tm` (no engine call, no cost). Off when "Learn
		 * from my edits" is off. A remembered text is checked against this
		 * unit's own source (clean_value()) like any other value.
		 *
		 * @param string $type   Object type.
		 * @param int    $id     Object ID.
		 * @param string $lang   Language code.
		 * @param array  $todo   key => source text.
		 * @param array  $hashes key => source hash.
		 * @param array  $result Run result (by reference).
		 * @param array  $stored Keys stored (by reference).
		 * @return array The todo list without the units memory answered.
		 */
		private static function from_person_memory( $type, $id, $lang, array $todo, array $hashes, array &$result, array &$stored ) {
			if ( ! class_exists( 'Uich_L10n_Style' ) || ! Uich_L10n_Style::learn() ) {
				return $todo;
			}
			$want = array();
			foreach ( array_keys( $todo ) as $key ) {
				$want[] = $hashes[ $key ];
			}
			$memory = Uich_L10n_Units::person_memory( $lang, $want );
			if ( ! $memory ) {
				return $todo;
			}
			$store = array();
			foreach ( $todo as $key => $source ) {
				$hash = $hashes[ $key ];
				if ( ! isset( $memory[ $hash ] ) ) {
					continue;
				}
				$value = Uich_L10n_Pipeline::clean_value( $key, $memory[ $hash ], $source );
				if ( '' === $value ) {
					continue;
				}
				$store[ $key ] = array(
					'value'       => $value,
					'source_hash' => $hash,
					'source'      => (string) $source,
				);
			}
			if ( ! $store ) {
				return $todo;
			}
			Uich_L10n_Units::put_memory( $type, $id, $lang, $store );
			$result['memory']     += count( $store );
			$result['translated'] += count( $store );
			$result['pending']    -= count( $store );
			$stored                = array_merge( $stored, array_keys( $store ) );
			return array_diff_key( $todo, $store );
		}

		/**
		 * Record how the run ended and schedule a retry when one can help.
		 *
		 * @param WP_Error|null $error   Error.
		 * @param array         $result  Run result.
		 * @param string        $type    Object type.
		 * @param int           $id      Object ID.
		 * @param string        $lang    Language code.
		 * @param int           $attempt Attempt number.
		 * @return array
		 */
		private static function finish( $error, array $result, $type, $id, $lang, $attempt ) {
			if ( $error ) {
				$result['error'] = $error->get_error_code() . ': ' . $error->get_error_message();
				// A failure is final once no retry will come (permanent, or the last attempt
				// or an inline run with no other job waiting; a running job is not pending);
				// a template inside a page job is retried, and reported, with the page.
				$is_final = ! self::$in_globals && ( in_array( $error->get_error_code(), self::PERMANENT, true ) || ( ( ! self::$in_job || $attempt >= self::RETRIES ) && ! self::has_job( $type, $id, $lang ) ) );
				self::record( $error, $type, $id, $lang, $is_final );
				// A template translated inside a page job is retried with that page job, not on its own too.
				if ( self::$in_job && ! self::$in_globals && ! in_array( $error->get_error_code(), self::PERMANENT, true ) && $attempt < self::RETRIES ) {
					self::enqueue( $type, $id, $lang, $attempt + 1, 60 * (int) pow( 4, $attempt ) );
				}
			} else {
				self::record( null, $type, $id, $lang );
			}
			return $result;
		}

		/**
		 * Whether the engine sent a real sentence back untranslated: same text as
		 * the source, at least three ordinary words, a different target language, and
		 * not a slug. Names and short labels ("OK", "Email") are left alone: the site
		 * title (usually a brand), acronyms ("QA") and words with a capital inside
		 * ("UiChemy", "iPhone") are not ordinary words, so "UiChemy ML QA" is kept as
		 * the engine sent it (asking again made the engine write it out in another script).
		 *
		 * @param string $key    Unit key.
		 * @param string $source Source value.
		 * @param string $value  Engine value.
		 * @param string $from   Source locale.
		 * @param string $to     Target locale.
		 * @return bool
		 */
		public static function came_back_unchanged( $key, $source, $value, $from, $to ) {
			if ( 0 === strpos( $key, 'f:slug' ) || 0 === strpos( $key, 'f:base:' ) || 'opt:blogname' === (string) $key || strtolower( substr( $from, 0, 2 ) ) === strtolower( substr( $to, 0, 2 ) ) ) {
				return false;
			}
			$norm  = function ( $text ) {
				return trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
			};
			$plain = $norm( $source );
			if ( $plain !== $norm( $value ) ) {
				return false;
			}
			// Placeholders ({site_title}, %s) are copied by rule: they are not words to translate.
			preg_match_all( '/\p{L}{2,}/u', (string) preg_replace( '/\{[A-Za-z0-9_.:-]+\}|%(?:\d+\$)?[sdf]/', ' ', $plain ), $words );
			$ordinary = 0;
			foreach ( $words[0] as $word ) {
				// Not an acronym and no capital after the first letter (UiChemy, iPhone). Scripts with no
				// capital letters (Arabic, Hindi, Chinese…) count as ordinary words.
				if ( preg_match( '/^.\p{L}*\p{Lu}/u', $word ) ) {
					continue;
				}
				++$ordinary;
			}
			return $ordinary >= 3;
		}

		/**
		 * Whether the engine sent a text of three or more words back as a URL
		 * slug: no spaces, words joined by hyphens, where the source has words
		 * between spaces and is not itself hyphenated. Slug keys are slugs.
		 * Slugs are lowercase, so a compound with capitals ("Schritt-für-Schritt-Anleitung")
		 * is kept. Three words in a row count when the source had capitals the
		 * answer lost. A source language written without spaces is never checked.
		 *
		 * @param string $key    Unit key.
		 * @param string $source Source value.
		 * @param string $value  Engine value.
		 * @return bool
		 */
		public static function came_back_as_slug( $key, $source, $value ) {
			if ( 0 === strpos( $key, 'f:slug' ) || 0 === strpos( $key, 'f:base:' ) ) {
				return false;
			}
			$norm   = function ( $text ) {
				return trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
			};
			$plain  = $norm( $source );
			$answer = $norm( $value );
			if ( substr_count( $plain, ' ' ) < 2 || substr_count( $plain, '-' ) >= 2 || false !== strpos( $answer, ' ' ) || preg_match( '/\p{Lu}/u', $answer ) ) {
				return false;
			}
			// Three joins or more: short phrases like "face-à-face" are real words.
			$joins = preg_match_all( '/(?<=\p{L})-(?=\p{L})/u', $answer );
			if ( $joins >= 3 ) {
				return true;
			}
			// Two joins ("horaires-boulangerie-matin" for "Morning Bakery Hours"):
			// a slug when nothing but words and hyphens is left and the source's
			// capitals are gone. A lowercase source ("face to face") keeps "face-à-face".
			return 2 === $joins && 1 === preg_match( '/\p{Lu}/u', $plain ) && 1 === preg_match( '/^[\p{L}\p{N}]+(?:-[\p{L}\p{N}]+)+$/u', $answer );
		}

		/**
		 * The Elementor global widget templates a page uses: their own units in
		 * the language are translated with the page (a template saved before
		 * the module ran has had no job of its own). A template embedded in
		 * such a template is translated the same way (each one once: a loop is
		 * not followed).
		 *
		 * @param int    $id      Page (source) ID.
		 * @param string $lang    Language code.
		 * @param int    $attempt Attempt number.
		 * @return WP_Error|null The first template that failed, with its own error code.
		 */
		private static function translate_globals( $id, $lang, $attempt ) {
			if ( isset( self::$in_globals[ $id ] ) || ! class_exists( 'Uich_L10n_Elementor_Data' ) || 'elementor' !== Uich_L10n_Extract_Post::builder( $id ) ) {
				return null;
			}
			$tree = Uich_L10n_Elementor_Data::tree( $id );
			if ( ! is_array( $tree ) ) {
				return null;
			}
			if ( ! self::$in_globals ) {
				self::$globals_seen = array( $id => true ); // A page job starts.
			}
			$failed                  = null;
			self::$in_globals[ $id ] = true;
			try {
				foreach ( Uich_L10n_Elementor_Data::globals( $tree ) as $template ) {
					Uich_L10n_Languages::mark_embedded( $template ); // A saved template a widget embeds is translated like a global widget.
					if ( isset( self::$globals_seen[ $template ] ) || ! Uich_L10n_Languages::is_global_widget( $template ) ) {
						continue; // Tried in this job already (or being translated: a loop).
					}
					self::$globals_seen[ $template ] = true;
					// The checks run() makes before a job: a template that is trashed or deleted, or set to
					// "Don't translate", is left as it is (no AI call, no error). Units held for an Editor
					// are skipped by translate() itself.
					if ( ! get_post( (int) $template ) || in_array( get_post_status( (int) $template ), array( 'trash', 'auto-draft' ), true )
						|| Uich_L10n_Pipeline::excluded( (int) $template ) ) {
						continue;
					}
					if ( ! self::lock( 'post', $template, $lang ) ) {
						// Another process is translating it; the page job is retried after it.
						$failed = $failed ? $failed : new WP_Error( 'uich_l10n_busy', __( 'A global widget used on this page is being translated by another process right now.', 'uichemy' ), array( 'template' => (int) $template ) );
						continue;
					}
					try {
						$done = self::translate( 'post', $template, $lang, $attempt );
					} finally {
						self::unlock( 'post', $template, $lang );
					}
					$why = is_wp_error( $done ) ? $done->get_error_code() . ': ' . $done->get_error_message() : ( is_array( $done ) ? (string) $done['error'] : '' );
					if ( '' !== $why && ! $failed ) {
						list( $code, $message ) = array_pad( explode( ': ', $why, 2 ), 2, '' );
						/* translators: 1: template title, 2: reason */
						$failed = new WP_Error( $code, sprintf( __( 'The global widget "%1$s" used on this page was not translated: %2$s', 'uichemy' ), get_the_title( $template ), $message ), array( 'template' => (int) $template ) );
					}
				}
			} finally {
				unset( self::$in_globals[ $id ] );
			}
			return $failed;
		}

		/**
		 * The images a page shows get their own job in the language: an
		 * Elementor image reads its alt text from the attachment when it renders,
		 * so the attachment needs units of its own. Read: the page's featured
		 * image and, on an Elementor page, every setting holding an attachment
		 * ({ id, url }: image, image box, gallery items, carousel slides), not
		 * backgrounds (no alt text). Each one is re-read (Uich_L10n_Sync::sync_source())
		 * and gets a job when it has text waiting in the language; nothing is
		 * translated in this job. Nothing while media translation is off.
		 *
		 * @param int    $id   Page (source) ID.
		 * @param string $lang Language code.
		 * @return int[] Attachment IDs queued.
		 */
		public static function translate_media( $id, $lang ) {
			if ( ! class_exists( 'Uich_L10n_Extract_Media' ) || 'overlay' !== Uich_L10n_Languages::mode_for_post_type( Uich_L10n_Languages::MEDIA_TYPE ) ) {
				return array();
			}
			$ids   = array();
			$thumb = (int) get_post_thumbnail_id( (int) $id );
			if ( $thumb > 0 ) {
				$ids[ $thumb ] = true;
			}
			if ( class_exists( 'Uich_L10n_Elementor_Data' ) && 'elementor' === Uich_L10n_Extract_Post::builder( $id ) ) {
				$tree = Uich_L10n_Elementor_Data::tree( $id );
				if ( is_array( $tree ) ) {
					self::media_ids( $tree, $ids );
				}
			}
			// A page with many images (or one job per language in the same run)
			// re-read every attachment each time. Capped, posts loaded in one query,
			// each attachment re-read once per request, and one COUNT per attachment.
			static $synced = array();
			global $wpdb;
			$ids = array_slice( array_keys( $ids ), 0, self::MEDIA_CAP );
			if ( ! $ids ) {
				return array();
			}
			_prime_post_caches( $ids, false, true );
			$extractor = new Uich_L10n_Extract_Media();
			$table     = Uich_L10n_Schema::units_table();
			$queued    = array();
			foreach ( $ids as $att ) {
				if ( ! $extractor->supports( 'post', $att ) || ! wp_attachment_is_image( $att ) ) {
					continue;
				}
				if ( ! isset( $synced[ $att ] ) ) {
					$result         = Uich_L10n_Sync::sync_source( 'post', $att, false );
					$synced[ $att ] = ! is_wp_error( $result ) && empty( $result['excluded'] );
				}
				if ( ! $synced[ $att ] ) {
					continue;
				}
				$waiting = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE object_type = 'post' AND object_id = %d AND lang = %s AND state IN ( 'pending', 'stale' )", $att, (string) $lang ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( $waiting > 0 && self::enqueue( 'post', $att, $lang ) ) {
					$queued[] = $att;
				}
			}
			return $queued;
		}

		/**
		 * Attachment IDs in Elementor settings: arrays with a numeric `id` and a
		 * `url`. Settings whose name has "background" are skipped.
		 *
		 * @param array $node Tree or part of it.
		 * @param array $ids  Attachment ID => true (by reference).
		 * @return void
		 */
		private static function media_ids( array $node, array &$ids ) {
			if ( isset( $node['id'], $node['url'] ) && is_numeric( $node['id'] ) && (int) $node['id'] > 0 && is_string( $node['url'] ) ) {
				$ids[ (int) $node['id'] ] = true;
			}
			foreach ( $node as $key => $value ) {
				if ( is_array( $value ) && ( ! is_string( $key ) || false === stripos( $key, 'background' ) ) ) {
					self::media_ids( $value, $ids );
				}
			}
		}

		/**
		 * Translation memory (filter `uichemy/l10n/translation_memory`): units
		 * whose exact source text already has an up-to-date translation in this
		 * language elsewhere get it, without an engine call (on Free too, so a
		 * person's translation of a repeated text is used everywhere).
		 *
		 * @param array<string,string> $todo   key => source.
		 * @param array<string,string> $hashes key => source hash.
		 * @param string               $lang   Language code.
		 * @param string               $type   Object type (memory stays within it).
		 * @param int                  $id     Object ID (posts: memory stays within its post type).
		 * @return array key => { value, source_hash } (put_machine() rows).
		 */
		private static function from_memory( array $todo, array $hashes, $lang, $type = 'post', $id = 0 ) {
			/**
			 * Whether translations of identical text are reused.
			 *
			 * @param bool   $on   Default true.
			 * @param string $lang Language code.
			 */
			if ( ! $todo || ! apply_filters( 'uichemy/l10n/translation_memory', true, (string) $lang ) ) {
				return array();
			}
			$wanted = array();
			foreach ( array_keys( $todo ) as $key ) {
				if ( isset( $hashes[ $key ] ) && 0 !== strpos( (string) $key, 'f:slug' ) ) {
					$wanted[ $key ] = $hashes[ $key ];
				}
			}
			$memory = Uich_L10n_Units::memory( (string) $lang, array_values( $wanted ), (string) $type, 'post' === $type ? (string) get_post_type( (int) $id ) : '', ! class_exists( 'Uich_L10n_Style' ) || Uich_L10n_Style::learn() );
			$out    = array();
			foreach ( $wanted as $key => $hash ) {
				$form = false === strpos( (string) $key, '@' ) ? 'text' : 'attr';
				if ( ! isset( $memory[ $hash ][ $form ] ) ) {
					continue;
				}
				$value = Uich_L10n_Pipeline::clean_value( $key, $memory[ $hash ][ $form ], $todo[ $key ] );
				if ( '' !== $value ) {
					$out[ $key ] = array(
						'value'       => $value,
						'source_hash' => $hash,
					);
				}
			}
			return $out;
		}

		/**
		 * The slug to store for an overlay post (a product…) whose slug the engine translated.
		 * A language written in another script (Gujarati, Hindi, Arabic…) whose translated title
		 * is in that script but whose slug came back in Latin letters (the source words, or a
		 * transliteration) gets its slug made from the translated title, as pages do
		 * (Uich_L10n_Writer_Overlay::ensure_slug()). Otherwise the engine's slug stays.
		 *
		 * @param string $type  Object type.
		 * @param int    $id    Object ID.
		 * @param string $lang  Language code.
		 * @param array  $store Rows about to be stored (key => { value, … }).
		 * @return string Slug.
		 */
		private static function slug_in_script( $type, $id, $lang, array $store ) {
			$slug = (string) $store['f:slug']['value'];
			if ( preg_match( '/[^\x00-\x7F]/', rawurldecode( $slug ) ) ) {
				return $slug; // Already in the language's own letters.
			}
			$title = isset( $store['f:post_title'] ) ? (string) $store['f:post_title']['value'] : '';
			if ( '' === $title ) {
				foreach ( Uich_L10n_Units::rows( (string) $type, (int) $id, (string) $lang ) as $row ) {
					if ( 'f:post_title' === $row['ukey'] && in_array( $row['state'], Uich_L10n_Units::VISIBLE, true ) ) {
						$title = (string) $row['value'];
					}
				}
			}
			$title = trim( wp_strip_all_tags( $title ) );
			// Only a title with letters outside the Latin script: a Latin-script language keeps the engine's slug.
			if ( '' === $title || ! preg_match( '/\p{L}/u', (string) preg_replace( '/[\p{Latin}]/u', '', $title ) ) ) {
				return $slug;
			}
			$made = sanitize_title( $title );
			return '' === $made ? $slug : $made;
		}

		/**
		 * A string job: the safety net's waiting strings of one
		 * language (memory first, then the engine), at most STRINGS_PER_JOB per
		 * run. While more wait, the job queues itself again. Fires
		 * `uichemy/l10n/strings_translated` with the pages they were seen on.
		 *
		 * @param string $lang    Language code.
		 * @param int    $attempt Attempt number.
		 * @return array
		 */
		private static function translate_strings( $lang, $attempt ) {
			$todo   = Uich_L10n_Strings::waiting( $lang, self::STRINGS_PER_JOB );
			$result = array(
				'translated' => 0,
				'pending'    => count( $todo ),
				'error'      => '',
				'prepared'   => 0,
				'memory'     => 0,
			);
			$hashes = array();
			foreach ( $todo as $key => $source ) {
				$hashes[ $key ] = Uich_L10n_Hash::of( $source );
			}
			$stored = array();
			$error  = self::translate_todo( 'string', 0, $lang, $todo, $hashes, $result, $stored );
			$code   = is_wp_error( $error ) ? $error->get_error_code() : '';
			if ( in_array( $code, array( 'uich_l10n_refused', 'uich_l10n_unit_too_long' ), true ) ) {
				// Refusals are counted on the strings: they go after new strings, and after
				// Uich_L10n_Strings::REFUSED_MAX tries wait for a person (or Retry) instead
				// of being sent with every job while new strings wait behind them.
				$data = $error->get_error_data();
				Uich_L10n_Strings::refused( $lang, is_array( $data ) && isset( $data['keys'] ) ? (array) $data['keys'] : array() );
			}
			// One job holds every waiting string of the language: while others still get
			// translated it goes on; refused strings fail it only once nothing else moves.
			if ( in_array( $code, array( 'uich_l10n_refused', 'uich_l10n_unit_too_long' ), true ) && $stored ) {
				$error = null;
				$code  = '';
			}
			if ( ! $error ) {
				$stuck = Uich_L10n_Strings::refused_count( $lang );
				if ( $stuck ) {
					$error = new WP_Error(
						'uich_l10n_strings_refused',
						sprintf(
							/* translators: %d: number of texts. */
							_n( '%d text came back from the AI unusable several times; translate it by hand, or click Retry.', '%d texts came back from the AI unusable several times; translate them by hand, or click Retry.', $stuck, 'uichemy' ),
							$stuck
						)
					);
					$code = 'uich_l10n_strings_refused';
				}
			}
			if ( $stored ) {
				$paths = self::string_paths( $lang, $stored );
				/**
				 * Fires after safety-net strings of a language were translated.
				 * Pages that showed them in the original language may be served
				 * from a page cache until it is purged: a page-cache module purges
				 * these addresses here. The module itself never calls a cache.
				 *
				 * @param string   $lang  Language code.
				 * @param string[] $paths Site paths the strings were seen on, as recorded (no query string).
				 * @param string[] $urls  The same pages as absolute URLs on this site's home origin.
				 */
				do_action( 'uichemy/l10n/strings_translated', $lang, $paths, self::urls( $paths ) );
			}
			if ( in_array( $code, array( '', 'uich_l10n_strings_refused' ), true ) && self::$in_job && $stored && Uich_L10n_Strings::waiting( $lang, 1 ) ) {
				self::enqueue( 'string', 0, $lang );
			}
			return self::finish( $error, $result, 'string', 0, $lang, $attempt );
		}

		/**
		 * Distinct pages (context) of some strings of a language.
		 *
		 * @param string   $lang Language code.
		 * @param string[] $keys Unit keys "str:…".
		 * @return string[]
		 */
		public static function string_paths( $lang, array $keys ) {
			global $wpdb;
			if ( ! $keys || ! Uich_L10n_Schema::current() ) {
				return array();
			}
			$table = Uich_L10n_Schema::units_table();
			$out   = array();
			foreach ( array_chunk( array_values( array_unique( array_map( 'strval', $keys ) ) ), 200 ) as $chunk ) {
				$in  = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
				$col = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"SELECT DISTINCT context FROM {$table} WHERE object_type = 'string' AND object_id = 0 AND lang = %s AND context <> '' AND ukey IN ({$in})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						array_merge( array( (string) $lang ), $chunk )
					)
				);
				foreach ( (array) $col as $path ) {
					// Only pages of this language (rows older versions recorded may carry another's).
					if ( Uich_L10n_Strings::lang_of_path( (string) $path ) === (string) $lang ) {
						$out[ (string) $path ] = true;
					}
				}
			}
			$out = array_keys( $out );
			sort( $out );
			return $out;
		}

		/**
		 * Site paths as absolute URLs on the home origin. A path that already
		 * starts with the home path (a site in a subdirectory) is kept; any
		 * other root-relative path is put under it. Other values are skipped.
		 *
		 * @param string[] $paths Paths.
		 * @return string[]
		 */
		public static function urls( array $paths ) {
			$home = wp_parse_url( (string) get_option( 'home' ) );
			if ( ! is_array( $home ) || empty( $home['host'] ) ) {
				return array();
			}
			$origin    = ( isset( $home['scheme'] ) ? $home['scheme'] : 'http' ) . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . (int) $home['port'] : '' );
			$home_path = isset( $home['path'] ) ? rtrim( (string) $home['path'], '/' ) : '';
			$out       = array();
			foreach ( $paths as $path ) {
				$path = (string) $path;
				if ( '' === $path || '/' !== $path[0] || 0 === strpos( $path, '//' ) ) {
					continue;
				}
				if ( '' !== $home_path && $path !== $home_path && 0 !== strpos( $path, $home_path . '/' ) ) {
					$path = $home_path . $path;
				}
				$out[] = $origin . $path;
			}
			return array_values( array_unique( $out ) );
		}

		/**
		 * The safety net recorded new strings: one string job per language.
		 * Only schedules: nothing is translated in the visitor's request.
		 *
		 * @param array $found lang => rows added.
		 * @return void
		 */
		public static function on_strings_found( $found ) {
			foreach ( array_keys( (array) $found ) as $lang ) {
				if ( Uich_L10n_Languages::is_secondary( (string) $lang ) ) {
					self::enqueue( 'string', 0, (string) $lang );
				}
			}
		}

		/*
		 * ------------------------------------------------------------------
		 * Fan-out.
		 * ------------------------------------------------------------------
		 */

		/**
		 * Queue a job for every object (and language) with units in some states.
		 * A scope of at most FANOUT_PAGE objects is queued now; a larger one is
		 * handed to the `uich_l10n_fanout` job, which queues FANOUT_PAGE objects
		 * per run and reschedules itself with the cursor. Jobs dedupe as usual,
		 * so a second call queues nothing new.
		 *
		 * @param array    $scope  { lang?, type?, id? } ([] = the whole site).
		 * @param string[] $states Unit states (default pending + stale).
		 * @return array { queued: int, objects: int, deferred: bool }
		 */
		public static function fan_out( array $scope, array $states = array( 'pending', 'stale' ) ) {
			$scope  = self::scope( $scope );
			$states = array_values( array_intersect( $states, Uich_L10n_Units::STATES ) );
			$states = $states ? $states : array( 'pending', 'stale' );
			$page   = Uich_L10n_Units::objects( $scope, $states, '', self::FANOUT_PAGE );
			if ( '' !== $page['next'] ) {
				self::schedule_fanout(
					array(
						'job'    => 'enqueue',
						'scope'  => $scope,
						'states' => $states,
						'after'  => '',
					)
				);
				return array(
					'queued'   => 0,
					'objects'  => count( $page['objects'] ),
					'deferred' => true,
				);
			}
			return array(
				'queued'   => self::enqueue_objects( $page['objects'] ),
				'objects'  => count( $page['objects'] ),
				'deferred' => false,
			);
		}

		/**
		 * Fan-out job.
		 *
		 * @param array $payload { job, scope, states, after }.
		 * @return array { queued, next }
		 */
		public static function handle_fanout( $payload = array() ) {
			$payload = is_array( $payload ) ? $payload : array();
			$job     = isset( $payload['job'] ) ? (string) $payload['job'] : 'enqueue';
			$after   = isset( $payload['after'] ) ? (string) $payload['after'] : '';
			if ( ! Uich_L10n_Core::active() ) {
				return array(
					'queued' => 0,
					'next'   => '',
				);
			}
			if ( 'fields' === $job ) {
				$done = self::fields_page( (int) $after );
				if ( $done['next'] > 0 ) {
					self::schedule_fanout(
						array(
							'job'    => 'fields',
							'scope'  => array(),
							'states' => array(),
							'after'  => (string) $done['next'],
						)
					);
				}
				return array(
					'queued' => $done['queued'],
					'next'   => $done['next'] > 0 ? (string) $done['next'] : '',
				);
			}
			if ( 'media' === $job ) {
				$done = self::media_page( (int) $after );
				if ( $done['next'] > 0 ) {
					self::schedule_fanout(
						array(
							'job'    => 'media',
							'scope'  => array(),
							'states' => array(),
							'after'  => (string) $done['next'],
						)
					);
				}
				return array(
					'queued' => $done['queued'],
					'next'   => $done['next'] > 0 ? (string) $done['next'] : '',
				);
			}
			if ( 'exclusions' === $job ) {
				$done = self::exclusions_page( (int) $after );
				if ( $done['next'] > 0 ) {
					self::schedule_fanout(
						array(
							'job'    => 'exclusions',
							'scope'  => array(),
							'states' => array(),
							'after'  => (string) $done['next'],
						)
					);
				}
				return array(
					'queued' => $done['changed'],
					'next'   => $done['next'] > 0 ? (string) $done['next'] : '',
				);
			}
			$scope  = self::scope( isset( $payload['scope'] ) ? (array) $payload['scope'] : array() );
			$states = isset( $payload['states'] ) ? array_values( array_intersect( (array) $payload['states'], Uich_L10n_Units::STATES ) ) : array();
			$states = $states ? $states : array( 'pending', 'stale' );
			$page   = Uich_L10n_Units::objects( $scope, $states, $after, self::FANOUT_PAGE );
			$queued = self::enqueue_objects( $page['objects'] );
			if ( '' !== $page['next'] ) {
				self::schedule_fanout(
					array(
						'job'    => 'enqueue',
						'scope'  => $scope,
						'states' => $states,
						'after'  => $page['next'],
					)
				);
			}
			return array(
				'queued' => $queued,
				'next'   => $page['next'],
			);
		}

		/**
		 * The address rules changed: one page of sources of page types
		 * (Uich_L10n_Sync::apply_exclusion(): caches told, what waits queued
		 * for the ones no rule excludes any more).
		 *
		 * @param int $after Last source ID done.
		 * @return array { changed: int (jobs queued), next: int (0 = done) }
		 */
		public static function exclusions_page( $after = 0 ) {
			global $wpdb;
			$types = Uich_L10n_Languages::post_types();
			if ( ! $types ) {
				return array(
					'changed' => 0,
					'next'    => 0,
				);
			}
			$in_t    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			$ids     = array_map(
				'intval',
				(array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_type IN ({$in_t}) AND post_status IN ('publish','future','draft','pending','private') ORDER BY ID LIMIT %d", array_merge( array( (int) $after ), $types, array( self::FANOUT_PAGE ) ) ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
			$changed = 0;
			foreach ( $ids as $source_id ) {
				$changed += Uich_L10n_Sync::apply_exclusion( $source_id );
			}
			return array(
				'changed' => $changed,
				'next'    => count( $ids ) === self::FANOUT_PAGE ? (int) end( $ids ) : 0,
			);
		}

		/**
		 * Media translation was switched back on: re-read one page of
		 * attachments, those with an alt text or a caption and those that
		 * already have units (text removed while media was off). Changed text
		 * goes stale (machine) or to review (a person's), new text is queued;
		 * with automatic translation on each changed attachment gets a job per
		 * language (Uich_L10n_Sync::sync_source()). Nothing while media is off.
		 *
		 * @param int $after Last attachment ID done.
		 * @return array { changed: int, queued: int, next: int (0 = done) }
		 */
		public static function media_page( $after = 0 ) {
			global $wpdb;
			$out = array(
				'changed' => 0,
				'queued'  => 0,
				'next'    => 0,
			);
			if ( 'overlay' !== Uich_L10n_Languages::mode_for_post_type( Uich_L10n_Languages::MEDIA_TYPE ) ) {
				return $out;
			}
			$units = Uich_L10n_Schema::units_table();
			$ids   = array_map(
				'intval',
				(array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = 'attachment' AND p.ID > %d AND ( p.post_excerpt <> '' OR EXISTS ( SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s AND m.meta_value <> '' ) OR EXISTS ( SELECT 1 FROM {$units} u WHERE u.object_type = 'post' AND u.object_id = p.ID ) ) ORDER BY p.ID LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						(int) $after,
						Uich_L10n_Sync::ALT_META,
						self::FANOUT_PAGE
					)
				)
			);
			$auto  = (bool) Uich_L10n_Languages::get( 'auto' );
			foreach ( $ids as $id ) {
				$synced = Uich_L10n_Sync::sync_source( 'post', $id, false );
				if ( is_wp_error( $synced ) || ! empty( $synced['excluded'] ) || ( (int) $synced['stale'] + (int) $synced['review'] + (int) $synced['queued'] + ( isset( $synced['pruned'] ) ? (int) $synced['pruned'] : 0 ) ) <= 0 ) {
					continue;
				}
				++$out['changed'];
				if ( ! $auto ) {
					continue;
				}
				foreach ( $synced['langs'] as $lang ) {
					if ( self::enqueue( 'post', $id, (string) $lang ) ) {
						++$out['queued'];
					}
				}
			}
			$out['next'] = count( $ids ) === self::FANOUT_PAGE ? (int) end( $ids ) : 0;
			return $out;
		}

		/**
		 * The per-field settings changed: re-read one page of
		 * sources of page types. A source whose units changed (a field switched
		 * to "same in every language" lost its units, or one switched to
		 * "translate" has new ones) gets a job per language when automatic
		 * translation is on. A person's text is never removed.
		 *
		 * @param int $after Last source ID done.
		 * @return array { changed: int (sources whose units changed), queued: int, next: int (0 = done) }
		 */
		public static function fields_page( $after = 0 ) {
			global $wpdb;
			$out = array(
				'changed' => 0,
				'queued'  => 0,
				'next'    => 0,
			);
			// Pages and objects translated as one (products): a field set to "same in every
			// language" loses its units on both.
			$types = array_values( array_unique( array_merge( Uich_L10n_Languages::post_types(), Uich_L10n_Languages::overlay_post_types() ) ) );
			if ( ! $types ) {
				return $out;
			}
			$in_t = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			$ids  = array_map(
				'intval',
				(array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_type IN ({$in_t}) AND post_status IN ('publish','future','draft','pending','private') ORDER BY ID LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						array_merge( array( (int) $after ), $types, array( self::FANOUT_PAGE ) )
					)
				)
			);
			$auto = (bool) Uich_L10n_Languages::get( 'auto' );
			foreach ( $ids as $source_id ) {
				if ( ! Uich_L10n_Pipeline::is_source( $source_id ) ) {
					continue;
				}
				$synced = Uich_L10n_Sync::sync_source( 'post', $source_id, false );
				if ( is_wp_error( $synced ) || ! empty( $synced['excluded'] ) || ( (int) $synced['pruned'] <= 0 && (int) $synced['queued'] <= 0 ) ) {
					continue;
				}
				++$out['changed'];
				if ( ! $auto ) {
					continue;
				}
				foreach ( $synced['langs'] as $lang ) {
					if ( self::enqueue( 'post', $source_id, (string) $lang ) ) {
						++$out['queued'];
					}
				}
			}
			$out['next'] = count( $ids ) === self::FANOUT_PAGE ? (int) end( $ids ) : 0;
			return $out;
		}

		/**
		 * Queue jobs for objects { type, id, lang }; languages that are not an
		 * enabled secondary language are skipped.
		 *
		 * @param array[] $objects Objects.
		 * @return int Jobs scheduled (or already waiting).
		 */
		private static function enqueue_objects( array $objects ) {
			$n = 0;
			foreach ( $objects as $obj ) {
				if ( ! Uich_L10n_Languages::is_secondary( (string) $obj['lang'] ) ) {
					continue;
				}
				if ( self::enqueue( (string) $obj['type'], (int) $obj['id'], (string) $obj['lang'] ) ) {
					++$n;
				}
			}
			return $n;
		}

		/**
		 * Schedule one fan-out run now (once per payload).
		 *
		 * @param array $payload Payload.
		 * @return bool
		 */
		public static function schedule_fanout( array $payload ) {
			$args = array( $payload );
			if ( self::scheduler() ) {
				$waiting = as_get_scheduled_actions(
					array(
						'hook'     => self::FANOUT_HOOK,
						'args'     => $args,
						'group'    => self::GROUP,
						'status'   => 'pending',
						'per_page' => 1,
					),
					'ids'
				);
				return $waiting ? true : (bool) as_enqueue_async_action( self::FANOUT_HOOK, $args, self::GROUP );
			}
			if ( wp_next_scheduled( self::FANOUT_HOOK, $args ) ) {
				return true;
			}
			return true === wp_schedule_single_event( time(), self::FANOUT_HOOK, $args, true );
		}

		/**
		 * A scope as the units repository reads it: { lang?, type?, id? }.
		 *
		 * @param array $scope Scope.
		 * @return array
		 */
		public static function scope( array $scope ) {
			$out = array();
			if ( ! empty( $scope['lang'] ) && preg_match( Uich_L10n_Languages::CODE_PATTERN, (string) $scope['lang'] ) ) {
				$out['lang'] = (string) $scope['lang'];
			}
			if ( ! empty( $scope['type'] ) && in_array( $scope['type'], Uich_L10n_Units::TYPES, true ) ) {
				$out['type'] = (string) $scope['type'];
				if ( isset( $scope['id'] ) && '' !== (string) $scope['id'] ) {
					$out['id'] = (int) $scope['id'];
				}
			}
			return $out;
		}

		/**
		 * "Re-translate with new style": estimate, then (when
		 * confirmed) turn the scope's `machine` units stale, start a run and
		 * fan out the jobs. Human, review, reviewed (person or memory) and
		 * pending units are never touched. The caller checks capabilities.
		 *
		 * @param array $scope   { lang?, type?, id? }.
		 * @param bool  $confirm Do it (false: estimate only).
		 * @return array { marked, estimate, run, fanout }
		 */
		public static function retranslate( array $scope, $confirm = true ) {
			$scope    = self::scope( $scope );
			$size     = Uich_L10n_Units::chars( $scope, array( 'machine' ) );
			$estimate = array(
				'units' => (int) $size['units'],
				'chars' => (int) $size['chars'],
				'calls' => isset( $size['calls'] ) ? (int) $size['calls'] : 0,
			);
			$out      = array(
				'marked'   => 0,
				'estimate' => $estimate,
				'run'      => null,
				'fanout'   => null,
			);
			if ( ! $confirm ) {
				return $out;
			}
			// Re-translate by someone who may (or the site owner's WP-CLI): what it covers is no longer held.
			Uich_L10n_Units::release_scope( $scope );
			$marks         = array();
			$out['marked'] = Uich_L10n_Units::mark_retranslate( $scope, $marks );
			if ( $out['marked'] > 0 ) {
				$out['run'] = Uich_L10n_Runs::start( 'retranslate', $scope, $out['marked'], $estimate, $marks );
			}
			$out['fanout'] = self::fan_out( $scope, array( 'stale' ) );
			return $out;
		}

		/**
		 * Split units into engine batches.
		 *
		 * @param array<string,string> $units key => source.
		 * @return array[]
		 */
		public static function batches( array $units ) {
			$out   = array();
			$batch = array();
			$chars = 0;
			foreach ( $units as $key => $value ) {
				$len = strlen( (string) $value );
				if ( $batch && ( count( $batch ) >= self::BATCH_UNITS || $chars + $len > self::BATCH_CHARS ) ) {
					$out[] = $batch;
					$batch = array();
					$chars = 0;
				}
				$batch[ $key ] = $value;
				$chars        += $len;
			}
			if ( $batch ) {
				$out[] = $batch;
			}
			return $out;
		}

		/**
		 * Units waiting for a translation (pending or stale), all languages.
		 * Units of objects that no longer exist are not waiting for anything
		 * and are not counted (`wp uichemy l10n audit --fix` removes them), nor
		 * are rows of a language that is no longer set up (as on the Multilingual screen).
		 *
		 * @return int
		 */
		public static function pending_count() {
			$count = 0;
			$langs = Uich_L10n_Languages::secondary( false );
			foreach ( self::coverage() as $lang => $states ) {
				if ( ! isset( $langs[ $lang ] ) ) {
					continue;
				}
				$count += ( isset( $states['pending'] ) ? $states['pending'] : 0 ) + ( isset( $states['stale'] ) ? $states['stale'] : 0 );
			}
			return $count;
		}

		/**
		 * Units per language and state, objects that no longer exist and excluded
		 * pages left out, safety-net strings included: { lang: { state: count } }.
		 *
		 * @return array
		 */
		public static function coverage() {
			global $wpdb;
			$units = Uich_L10n_Schema::units_table();
			// The same units the Multilingual screen counts: posts in the trash, post types
			// switched off and site text switched off are never translated, so not counted.
			$where = "( u.object_type IN ('option','string')"
				. " OR ( u.object_type = 'post' AND EXISTS ( SELECT 1 FROM {$wpdb->posts} p WHERE p.ID = u.object_id AND p.post_status NOT IN ('trash','auto-draft') ) )"
				. " OR ( u.object_type = 'term' AND EXISTS ( SELECT 1 FROM {$wpdb->terms} t WHERE t.term_id = u.object_id ) ) )";
			// Excluded pages ("Don't translate", address rules) are never translated: not counted.
			list( $where, $params ) = is_callable( array( 'Uich_L10n_Units', 'included' ) ) ? Uich_L10n_Units::included( array( $where, array() ), array(), 'u.' ) : array( $where, array() );
			// Post types switched off: the same list on every request (a cron or front-end caller
			// does not load the admin lane), so every output counts the same units.
			if ( ! class_exists( 'Uich_L10n_Admin_Service' ) && is_readable( dirname( __DIR__ ) . '/admin/class-uich-l10n-admin-service.php' ) ) {
				require_once dirname( __DIR__ ) . '/admin/class-uich-l10n-admin-service.php';
			}
			$off = is_callable( array( 'Uich_L10n_Admin_Service', 'off_post_types' ) ) ? Uich_L10n_Admin_Service::off_post_types() : array();
			if ( $off ) {
				$where .= " AND NOT ( u.object_type = 'post' AND EXISTS ( SELECT 1 FROM {$wpdb->posts} o WHERE o.ID = u.object_id AND o.post_type IN (" . implode( ',', array_fill( 0, count( $off ), '%s' ) ) . ') ) )';
				$params = array_merge( $params, $off );
			}
			if ( ! Uich_L10n_Languages::site_text() ) {
				$where .= " AND u.object_type <> 'option'";
			}
			$sql  = "SELECT u.lang, u.state, COUNT(*) AS n FROM {$units} u WHERE {$where} GROUP BY u.lang, u.state";
			$rows = $wpdb->get_results( $params ? $wpdb->prepare( $sql, $params ) : $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$out  = array();
			foreach ( (array) $rows as $row ) {
				$out[ $row['lang'] ][ $row['state'] ] = (int) $row['n'];
			}
			return $out;
		}

		/**
		 * Texts left out of the counts because their page is excluded ("Don't translate" or
		 * an address rule): pending and stale units per language, and how many pages hold
		 * them, so a status can say why it shows fewer texts than the table holds.
		 * Trashed posts and languages no longer set up are left out, as in coverage().
		 *
		 * @return array { lang: { units, pages } }
		 */
		public static function excluded_waiting() {
			global $wpdb;
			$ids   = class_exists( 'Uich_L10n_Exclusions' ) ? array_map( 'intval', Uich_L10n_Exclusions::excluded_ids() ) : array();
			$langs = array_keys( Uich_L10n_Languages::secondary( false ) );
			$out   = array();
			if ( ! $ids || ! $langs ) {
				return $out;
			}
			$units = Uich_L10n_Schema::units_table();
			$sql   = "SELECT u.lang, COUNT(*) AS n, COUNT(DISTINCT u.object_id) AS pages FROM {$units} u"
				. " INNER JOIN {$wpdb->posts} p ON p.ID = u.object_id AND p.post_status NOT IN ('trash','auto-draft')"
				. " WHERE u.object_type = 'post' AND u.state IN ('pending','stale')"
				. ' AND u.lang IN (' . implode( ',', array_fill( 0, count( $langs ), '%s' ) ) . ')'
				. ' AND u.object_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')'
				. ' GROUP BY u.lang';
			$off   = is_callable( array( 'Uich_L10n_Admin_Service', 'off_post_types' ) ) ? Uich_L10n_Admin_Service::off_post_types() : array();
			if ( $off ) {
				// Post types switched off are not counted for that reason, not for the exclusion.
				$sql = str_replace( ' WHERE ', ' AND p.post_type NOT IN (' . implode( ',', array_fill( 0, count( $off ), '%s' ) ) . ') WHERE ', $sql );
			}
			$rows  = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $off, $langs, $ids ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			foreach ( (array) $rows as $row ) {
				$out[ (string) $row['lang'] ] = array(
					'units' => (int) $row['n'],
					'pages' => (int) $row['pages'],
				);
			}
			return $out;
		}

		/**
		 * Objects with stored units that no longer exist: list of { type, id, units }.
		 *
		 * @return array[]
		 */
		public static function orphans() {
			global $wpdb;
			$units = Uich_L10n_Schema::units_table();
			$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				"SELECT u.object_type AS type, u.object_id AS id, COUNT(*) AS units FROM {$units} u WHERE" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				. " ( u.object_type = 'post' AND NOT EXISTS ( SELECT 1 FROM {$wpdb->posts} p WHERE p.ID = u.object_id ) )"
				. " OR ( u.object_type = 'term' AND NOT EXISTS ( SELECT 1 FROM {$wpdb->terms} t WHERE t.term_id = u.object_id ) )"
				. ' GROUP BY u.object_type, u.object_id ORDER BY u.object_type, u.object_id',
				ARRAY_A
			);
			$out   = array();
			foreach ( (array) $rows as $row ) {
				$out[] = array(
					'type'  => (string) $row['type'],
					'id'    => (int) $row['id'],
					'units' => (int) $row['units'],
				);
			}
			return $out;
		}

		/**
		 * Jobs waiting to run: every pending action of the group (WooCommerce field jobs too).
		 *
		 * @return int
		 */
		public static function jobs_count() {
			if ( self::scheduler() && function_exists( 'as_get_scheduled_actions' ) ) {
				return count(
					as_get_scheduled_actions(
						array(
							'group'    => self::GROUP,
							'status'   => 'pending',
							'per_page' => 1000,
						),
						'ids'
					)
				);
			}
			$count = 0;
			foreach ( (array) _get_cron_array() as $hooks ) {
				$count += isset( $hooks[ self::HOOK ] ) ? count( $hooks[ self::HOOK ] ) : 0;
			}
			return $count + self::batch_size();
		}

		/**
		 * Jobs waiting in the WP-Cron batch: stored, and added by this request.
		 *
		 * @return int
		 */
		private static function batch_size() {
			$list = get_option( self::CRON_BATCH, array() );
			$list = is_array( $list ) ? $list : array();
			return count( $list + self::$batch );
		}

		/**
		 * Whether translation work is waiting or running: a job or a fan-out
		 * pending or in progress in Action Scheduler, or a WP-Cron event of
		 * either hook (Uich_L10n_Runs ends a run with leftovers only when not).
		 *
		 * @return bool
		 */
		public static function busy() {
			if ( self::scheduler() && function_exists( 'as_get_scheduled_actions' ) ) {
				foreach ( array( self::HOOK, self::FANOUT_HOOK ) as $hook ) {
					foreach ( array( 'pending', 'in-progress' ) as $status ) {
						$ids = as_get_scheduled_actions(
							array(
								'hook'     => $hook,
								'group'    => self::GROUP,
								'status'   => $status,
								'per_page' => 1,
							),
							'ids'
						);
						if ( $ids ) {
							return true;
						}
					}
				}
				return false;
			}
			foreach ( (array) _get_cron_array() as $hooks ) {
				if ( isset( $hooks[ self::HOOK ] ) || isset( $hooks[ self::FANOUT_HOOK ] ) || isset( $hooks[ self::BATCH_HOOK ] ) ) {
					return true;
				}
			}
			return self::batch_size() > 0;
		}

		/**
		 * The last engine error, if the last run failed: { code, message, type, id, lang, at }.
		 *
		 * @return array|null
		 */
		public static function last_error() {
			$state = get_option( self::STATE, array() );
			if ( ! is_array( $state ) || empty( $state['error'] ) || ! is_array( $state['error'] ) ) {
				return null;
			}
			$error = $state['error'];
			// An error about a page that has since been trashed or deleted is no longer news.
			if ( 'post' === ( $error['type'] ?? '' ) && ! empty( $error['id'] )
				&& ( ! get_post( (int) $error['id'] ) || 'trash' === get_post_status( (int) $error['id'] ) ) ) {
				return null;
			}
			return $error;
		}

		/**
		 * Objects whose translation failed for good (no retry is coming), newest
		 * last: { code, message, type, id, lang, at }[]. An object leaves the
		 * list when it is translated without an error.
		 *
		 * @return array[]
		 */
		public static function failed() {
			$state = get_option( self::STATE, array() );
			$rows  = is_array( $state ) && ! empty( $state['failed'] ) && is_array( $state['failed'] ) ? $state['failed'] : array();
			$posts = array();
			$terms = array();
			foreach ( $rows as $row ) {
				if ( 'post' === ( $row['type'] ?? '' ) ) {
					$posts[] = (int) $row['id'];
				} elseif ( 'term' === ( $row['type'] ?? '' ) ) {
					$terms[] = (int) $row['id'];
				}
			}
			if ( $posts ) {
				_prime_post_caches( array_unique( $posts ), false, false ); // One query.
			}
			if ( $terms ) {
				_prime_term_caches( array_unique( $terms ), false );
			}
			$out = array();
			foreach ( $rows as $row ) {
				// A deleted or trashed object, a deleted language, or a site-wide error
				// recorded before it was one, leaves the list.
				$type = (string) ( $row['type'] ?? '' );
				$id   = (int) ( $row['id'] ?? 0 );
				if ( ! Uich_L10n_Languages::is_secondary( (string) ( $row['lang'] ?? '' ) )
					|| in_array( (string) ( $row['code'] ?? '' ), self::NOT_FAILURES, true )
					|| ( 'post' === $type && ( ! get_post( $id ) || 'trash' === get_post_status( $id ) ) )
					|| ( 'term' === $type && ! get_term( $id ) instanceof WP_Term ) ) {
					continue;
				}
				$out[] = $row;
			}
			return $out;
		}

		/**
		 * Queue every failed translation again (a first attempt) and empty the list.
		 *
		 * @return int Jobs queued.
		 */
		public static function retry_failed() {
			$n     = 0;
			$state = get_option( self::STATE, array() );
			$read  = is_array( $state ) && ! empty( $state['failed'] ) && is_array( $state['failed'] ) ? array_keys( $state['failed'] ) : array();
			foreach ( self::failed() as $row ) {
				if ( 'string' === (string) $row['type'] && class_exists( 'Uich_L10n_Strings' ) ) {
					Uich_L10n_Strings::clear_refused( (string) $row['lang'] ); // Retry sends refused strings again.
				}
				self::enqueue( (string) $row['type'], (int) $row['id'], (string) $row['lang'], 0, 0 );
				++$n;
			}
			// Only the rows read here leave the list (queued, or of a deleted object
			// or language); a failure recorded meanwhile stays.
			if ( $read ) {
				self::change_state(
					function ( array $state ) use ( $read ) {
						if ( empty( $state['failed'] ) || ! is_array( $state['failed'] ) ) {
							return null;
						}
						$state['failed'] = array_diff_key( $state['failed'], array_flip( $read ) );
						if ( ! $state['failed'] ) {
							unset( $state['failed'] );
						}
						return $state;
					}
				);
			}
			return $n;
		}

		/**
		 * Forget failures: a failure belongs to the run or the engine that made it. A new run of the
		 * Local CLI relay (a Start) gives what failed before another try, and a new engine starts with
		 * no failures of the old one (a model that no longer exists, a bad key), instead of keeping
		 * those objects out of every later run until someone clicks Retry. Nothing is queued here
		 * (unlike retry_failed()): the run, or the next save, does the work.
		 *
		 * @param string     $lang      Only this language ('' = every language).
		 * @param array|null $scope     Only these objects (`type:id` refs; 'option:0' covers strings); null = all.
		 * @param bool       $and_error Also forget the last error shown in the dashboard.
		 * @return int Failures forgotten.
		 */
		public static function forget_failed( $lang = '', $scope = null, $and_error = false ) {
			wp_cache_delete( self::STATE, 'options' );
			$state = get_option( self::STATE, array() );
			$state = is_array( $state ) ? $state : array();
			$drop  = array();
			foreach ( ( ! empty( $state['failed'] ) && is_array( $state['failed'] ) ) ? $state['failed'] : array() as $ref => $row ) {
				if ( '' !== (string) $lang && (string) ( $row['lang'] ?? '' ) !== (string) $lang ) {
					continue;
				}
				if ( is_array( $scope ) ) {
					$type = (string) ( $row['type'] ?? '' );
					$in   = in_array( $type . ':' . (int) ( $row['id'] ?? 0 ), $scope, true ) || ( 'string' === $type && in_array( 'option:0', $scope, true ) );
					if ( ! $in ) {
						continue;
					}
				}
				$drop[] = $ref;
			}
			if ( ! $drop && ! ( $and_error && ! empty( $state['error'] ) ) ) {
				return 0;
			}
			self::change_state(
				function ( array $state ) use ( $drop, $and_error ) {
					$next = $state;
					if ( ! empty( $next['failed'] ) && is_array( $next['failed'] ) ) {
						$next['failed'] = array_diff_key( $next['failed'], array_flip( $drop ) );
						if ( ! $next['failed'] ) {
							unset( $next['failed'] );
						}
					}
					if ( $and_error ) {
						unset( $next['error'] );
					}
					return $next === $state ? null : $next;
				}
			);
			return count( $drop );
		}

		/**
		 * Remember how the last run ended, and which objects failed for good.
		 *
		 * @param WP_Error|null $error    Error, or null for success.
		 * @param string        $type     Object type.
		 * @param int           $id       Object ID.
		 * @param string        $lang     Language code.
		 * @param bool          $is_final No retry will come for this error.
		 * @return void
		 */
		private static function record( $error, $type, $id, $lang, $is_final = true ) {
			$ref    = (string) $type . ':' . (int) $id . ':' . (string) $lang;
			$at     = gmdate( 'Y-m-d H:i:s' );
			$change = function ( array $state ) use ( $error, $type, $id, $lang, $is_final, $ref, $at ) {
				$next = $state;
				if ( $error ) {
					$next['error'] = array(
						'code'    => $error->get_error_code(),
						'message' => $error->get_error_message(),
						'type'    => (string) $type,
						'id'      => (int) $id,
						'lang'    => (string) $lang,
						'at'      => $at,
					);
					// Free, or no AI connection: waiting texts are not failures of the object.
					if ( $is_final && ! in_array( $error->get_error_code(), self::NOT_FAILURES, true ) ) {
						$failed = isset( $next['failed'] ) && is_array( $next['failed'] ) ? $next['failed'] : array();
						unset( $failed[ $ref ] );
						$failed[ $ref ] = array_merge( $next['error'], array( 'message' => wp_html_excerpt( $next['error']['message'], 300, '…' ) ) );
						$next['failed'] = array_slice( $failed, -self::FAILED_MAX, null, true );
					}
				} else {
					if ( ! empty( $state['error'] ) ) {
						unset( $next['error'] );
					}
					if ( isset( $next['failed'][ $ref ] ) ) {
						unset( $next['failed'][ $ref ] );
					}
				}
				return $next === $state ? null : $next;
			};
			wp_cache_delete( self::STATE, 'options' ); // A long-running worker may hold an old value.
			$state = get_option( self::STATE, array() );
			if ( null === $change( is_array( $state ) ? $state : array() ) ) {
				return; // Nothing to change (no lock, no write).
			}
			self::change_state( $change );
		}

		/**
		 * Store the status option (never autoloaded).
		 *
		 * @param array $state State.
		 * @return void
		 */
		private static function write_state( array $state ) {
			if ( false === get_option( self::STATE, false ) ) {
				add_option( self::STATE, $state, '', false );
			} else {
				update_option( self::STATE, $state, false );
			}
		}
	}
}
