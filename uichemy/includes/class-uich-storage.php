<?php
/**
 * UiChemy storage: one folder for everything UiChemy keeps on disk.
 *
 *   wp-content/uichemy/
 *     cache/        page cache (Performance > Cache)
 *     composer/     code files (Composer's Code tab, AI agents)      was wp-content/uichemy-composer
 *     fields/       Custom Fields model files                         was wp-content/uichemy-fields
 *     modules-*     Module Studio code (Pro, random name)             was wp-content/uichemy-modules-*
 *     optimizer/    optimised images and backups (Pro)                was wp-content/uichemy-optimizer
 *   wp-content/uploads/uichemy/
 *     chat/         AI chat attachments (Pro)
 *     composer/     code files when wp-content is not writable        was uploads/uichemy-composer
 *     forms/        files visitors attach to forms                    was uploads/uichemy-forms
 *     module-assets public files of modules (Pro)                     was uploads/uichemy-module-assets
 *
 * Sites made before this layout still have the old folders. They are moved once, without
 * stopping the site:
 *
 *   1. Until a folder is moved, every feature keeps using the old one (pick(): the new folder
 *      when it exists, else the old one, else the new one).
 *   2. A move copies the old folder into a temporary folder (<new>.moving) a slice at a time
 *      (about 20 seconds per run, so a big folder never hits a time limit; the next run goes on
 *      where the last one stopped), after checking the disk has room. Every file must arrive with
 *      the same size. Addresses of the old folder inside the copied code files (.css .js .json
 *      .html .twig .php) are rewritten, then the temporary folder takes the new name in one step.
 *      Big folders of media (optimizer, form files) are renamed directly when the old and new
 *      folders are on the same disk; else copied the same way.
 *   3. Stored addresses are rewritten (options, post content and meta, term meta and the tables
 *      a move names), through serialized and JSON values without breaking them, and the item's
 *      own follow-up runs (Module Studio compiles its list again).
 *   4. The old folder is kept for 7 days as <old>.old (Undo puts everything back), and a link
 *      from the old name to the new folder is left where the server allows links, so an old
 *      address, or an older UiChemy after a downgrade, still finds the files. Old addresses that
 *      still reach WordPress are sent to the new place (301), and page caches are cleared.
 *   Any step that fails leaves the site on the old folder; the move is tried again later.
 *
 * The move is silent: there is no screen or notice for it. It runs in the background from WP-Cron
 * (never inside a page anyone is waiting for), one run at a time (a lock), and per site on a
 * multisite (folders are shared, stored addresses are per site). Support can see and run it with
 * `wp uichemy storage status|move|undo|cleanup`. Where WP-Cron never runs, nothing moves and the
 * old folders simply keep working. UiChemy Pro adds its folders through `uichemy/storage/moves`.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_Storage' ) ) {

	/**
	 * Folders and the one-time move into wp-content/uichemy.
	 */
	final class Uich_Storage {

		/**
		 * The folder name under wp-content and under uploads.
		 */
		const DIR = 'uichemy';

		/**
		 * The free plugin's moves. UiChemy Pro adds its own through `uichemy/storage/keys`, so a
		 * site that updates Pro later (or turns it on later) still moves Pro's folders then.
		 */
		const KEYS = array( 'composer', 'fields', 'composer-uploads', 'forms' );

		/**
		 * Keys of the moves this site finished (its stored addresses are on the new layout).
		 */
		const DONE_OPTION = 'uichemy_storage_done';

		/**
		 * What each move did: key => { state, from, to, time, did, error, old, old_until, link, total, copied }.
		 */
		const LOG_OPTION = 'uichemy_storage_moves';

		/**
		 * One run at a time (holds the start time).
		 */
		const LOCK_OPTION = 'uichemy_storage_lock';

		/**
		 * Set by Undo: nothing moves on its own until "Move again".
		 */
		const PAUSE_OPTION = 'uichemy_storage_paused';

		/**
		 * Old address path => { to: new address path, dir: new folder } for moved folders that pages
		 * load from (redirects and the output safety net). Loaded on every request, so kept small.
		 */
		const URLS_OPTION = 'uichemy_storage_urls';

		/**
		 * WP-Cron hook that runs the move on sites no administrator opens.
		 */
		const CRON_HOOK = 'uichemy_storage_move';

		/**
		 * WP-Cron hook that deletes the kept old folders after OLD_DAYS.
		 */
		const CLEANUP_HOOK = 'uichemy_storage_cleanup';

		/**
		 * Days an old folder is kept (as <old>.old) after a move.
		 */
		const OLD_DAYS = 7;

		/**
		 * Seconds of copying per run (WP-Cron and WP-CLI slices).
		 */
		const SLICE = 20;

		/**
		 * Rows changed per query when stored addresses are rewritten.
		 */
		const BATCH = 200;

		/**
		 * Copied files whose old addresses are rewritten (other files are copied byte for byte).
		 */
		const TEXT_EXT = array( 'css', 'js', 'mjs', 'json', 'html', 'htm', 'twig', 'php' );

		/**
		 * Bigger text files are left as they are (bytes).
		 */
		const TEXT_MAX = 5242880;

		/**
		 * Files counted by the copy that is running (progress).
		 *
		 * @var int
		 */
		private static $counted = 0;

		/**
		 * Files copied in this run: a run always copies at least one before it stops for time.
		 *
		 * @var int
		 */
		private static $copied_now = 0;

		/**
		 * Hook in.
		 *
		 * @return void
		 */
		public static function init() {
			add_action( self::CRON_HOOK, array( __CLASS__, 'cron_move' ) );
			add_action( self::CLEANUP_HOOK, array( __CLASS__, 'cleanup' ) );
			add_action( 'init', array( __CLASS__, 'schedule' ), 20 );
			add_action( 'init', array( __CLASS__, 'redirect_old' ), 1 );
			// Pro's code-files layer picks its folder from these candidates: point it at the new one.
			add_filter( 'uichemy_code_files_dir_candidates', array( __CLASS__, 'code_files_candidates' ), 5 );

			// Safety net for old addresses still in content no rewrite reached (a cached copy, a
			// value written by another plugin): only once something moved.
			if ( self::url_map() ) {
				add_filter( 'the_content', array( __CLASS__, 'fix_output' ), 999 );
				add_filter( 'uichemy/composer/html', array( __CLASS__, 'fix_output' ), 999 );
				add_filter( 'uichemy_custom_code_output', array( __CLASS__, 'fix_output' ), 999 );
				add_filter( 'elementor/widget/render_content', array( __CLASS__, 'fix_output' ), 999 );
			}

			if ( defined( 'WP_CLI' ) && WP_CLI ) {
				require_once __DIR__ . '/class-uich-storage-cli.php';
				Uich_Storage_CLI::register();
			}
		}

		// ------------------------------------------------------------------
		// Folders.
		// ------------------------------------------------------------------

		/**
		 * wp-content/uichemy[/sub], no trailing slash.
		 *
		 * @param string $sub Sub-folder.
		 * @return string
		 */
		public static function content_dir( $sub = '' ) {
			return untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ) . '/' . self::DIR . ( '' !== $sub ? '/' . trim( $sub, '/' ) : '' );
		}

		/**
		 * Public URL of wp-content/uichemy[/sub], no trailing slash.
		 *
		 * @param string $sub Sub-folder.
		 * @return string
		 */
		public static function content_url( $sub = '' ) {
			return untrailingslashit( content_url() ) . '/' . self::DIR . ( '' !== $sub ? '/' . trim( $sub, '/' ) : '' );
		}

		/**
		 * uploads/uichemy[/sub], no trailing slash ('' when uploads is not available).
		 *
		 * @param string $sub Sub-folder.
		 * @return string
		 */
		public static function uploads_dir( $sub = '' ) {
			$up = wp_upload_dir( null, false );
			if ( ! empty( $up['error'] ) || empty( $up['basedir'] ) ) {
				return '';
			}
			return untrailingslashit( wp_normalize_path( $up['basedir'] ) ) . '/' . self::DIR . ( '' !== $sub ? '/' . trim( $sub, '/' ) : '' );
		}

		/**
		 * Public URL of uploads/uichemy[/sub], no trailing slash ('' without uploads).
		 *
		 * @param string $sub Sub-folder.
		 * @return string
		 */
		public static function uploads_url( $sub = '' ) {
			$up = wp_upload_dir( null, false );
			if ( ! empty( $up['error'] ) || empty( $up['baseurl'] ) ) {
				return '';
			}
			return untrailingslashit( $up['baseurl'] ) . '/' . self::DIR . ( '' !== $sub ? '/' . trim( $sub, '/' ) : '' );
		}

		/**
		 * The folder to use: the new one when it exists, else the old one while it is still there
		 * (not moved yet), else the new one (a new site).
		 *
		 * @param string $new New folder.
		 * @param string $old Old folder.
		 * @return string
		 */
		public static function pick( $new, $old ) {
			if ( is_dir( $new ) ) {
				return $new;
			}
			return is_dir( $old ) ? $old : $new;
		}

		/**
		 * Make wp-content/uichemy (or uploads/uichemy) with its index.php.
		 *
		 * @param string $dir Folder.
		 * @return bool
		 */
		public static function ensure( $dir ) {
			if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
				return false;
			}
			$index = trailingslashit( $dir ) . 'index.php';
			if ( ! file_exists( $index ) ) {
				@file_put_contents( $index, "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Plugin-owned folder stub.
			}
			return true;
		}

		/**
		 * `uichemy_code_files_dir_candidates` (UiChemy Pro's code-files layer): the old
		 * wp-content/uichemy-composer (and uploads/uichemy-composer) become the new folders once
		 * they exist, or on a new site.
		 *
		 * @param array $candidates Absolute paths, trailing slash.
		 * @return array
		 */
		public static function code_files_candidates( $candidates ) {
			$out = array();
			foreach ( (array) $candidates as $candidate ) {
				$out[] = self::code_files_dir_for( (string) $candidate );
			}
			return $out;
		}

		/**
		 * One code-files candidate in the new layout (same sub-folder, e.g. sites/2/).
		 *
		 * @param string $candidate Absolute path, trailing slash.
		 * @return string
		 */
		public static function code_files_dir_for( $candidate ) {
			$norm  = trailingslashit( wp_normalize_path( $candidate ) );
			$pairs = array(
				trailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ) . 'uichemy-composer/' => self::content_dir( 'composer' ) . '/',
			);
			$up = self::uploads_dir();
			if ( '' !== $up ) {
				$pairs[ trailingslashit( dirname( $up ) ) . 'uichemy-composer/' ] = self::uploads_dir( 'composer' ) . '/';
			}
			foreach ( $pairs as $old => $new ) {
				if ( 0 === strpos( $norm, $old ) ) {
					$rest = (string) substr( $norm, strlen( $old ) );
					return trailingslashit( self::pick( untrailingslashit( $new . $rest ), untrailingslashit( $old . $rest ) ) );
				}
			}
			return $candidate;
		}

		// ------------------------------------------------------------------
		// The moves.
		// ------------------------------------------------------------------

		/**
		 * The folders to move: { key, label, from, to, mode, replace, tables, after, undo, ignore,
		 * rewrite_files, redirect }.
		 *   from / to      absolute folders;
		 *   mode           'copy' (a copy is checked before the switch: folders a page loads from)
		 *                  or 'rename' (big media folders: one step, copy when it cannot);
		 *   replace        stored text to rewrite in this site's data: old => new;
		 *   tables         more tables to rewrite: table (no prefix) => { id, cols[] };
		 *   after          callable( from, to ) run once the files and addresses are in place;
		 *   undo           callable( from, to ) run when Undo put the folder back;
		 *   ignore         file names (top level) that differ after `after` on purpose (a list it rebuilt);
		 *   rewrite_files  rewrite old addresses inside copied code files (never set for files
		 *                  visitors uploaded);
		 *   redirect       old addresses of files in it are sent to the new place (web-served folders only).
		 *
		 * @return array[]
		 */
		public static function moves() {
			$content      = untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
			$content_path = untrailingslashit( (string) wp_parse_url( content_url(), PHP_URL_PATH ) );
			$moves        = array(
				array(
					'key'           => 'composer',
					'label'         => __( 'Composer code files', 'uichemy' ),
					'from'          => $content . '/uichemy-composer',
					'to'            => self::content_dir( 'composer' ),
					'mode'          => 'copy',
					// Pages and site code reference these files by address (/wp-content/uichemy-composer/x.js).
					'replace'       => array( $content_path . '/uichemy-composer/' => $content_path . '/' . self::DIR . '/composer/' ),
					'tables'        => array(
						'uichemy_cb_version_items' => array(
							'id'   => 'id',
							'cols' => array( 'value', 'base_value' ),
						),
					),
					'rewrite_files' => true,
					'redirect'      => true,
				),
				array(
					'key'           => 'fields',
					'label'         => __( 'Custom Fields models', 'uichemy' ),
					'from'          => $content . '/uichemy-fields',
					'to'            => self::content_dir( 'fields' ),
					'mode'          => 'copy',
					'rewrite_files' => true,
				),
			);
			$up = self::uploads_dir();
			if ( '' !== $up ) {
				$up_base = dirname( $up );
				$up_path = untrailingslashit( (string) wp_parse_url( dirname( self::uploads_url() ), PHP_URL_PATH ) );
				$moves[] = array(
					'key'           => 'composer-uploads',
					'label'         => __( 'Composer code files (uploads)', 'uichemy' ),
					'from'          => $up_base . '/uichemy-composer',
					'to'            => self::uploads_dir( 'composer' ),
					'mode'          => 'copy',
					'replace'       => array( $up_path . '/uichemy-composer/' => $up_path . '/' . self::DIR . '/composer/' ),
					'tables'        => array(
						'uichemy_cb_version_items' => array(
							'id'   => 'id',
							'cols' => array( 'value', 'base_value' ),
						),
					),
					'rewrite_files' => true,
					'redirect'      => true,
				);
				$moves[] = array(
					'key'      => 'forms',
					'label'    => __( 'Form attachments', 'uichemy' ),
					'from'     => $up_base . '/uichemy-forms',
					'to'       => self::uploads_dir( 'forms' ),
					'mode'     => 'rename',
					// Submissions keep the address of each attached file.
					'replace'  => array( $up_path . '/uichemy-forms/' => $up_path . '/' . self::DIR . '/forms/' ),
					'tables'   => array(
						'uich_submission_values' => array(
							'id'   => 'id',
							'cols' => array( 'value' ),
						),
						'uich_submissions'       => array(
							'id'   => 'id',
							'cols' => array( 'fields_snapshot', 'actions_log', 'meta' ),
						),
					),
					// Emailed links to an attachment keep working.
					'redirect' => true,
				);
			}
			/**
			 * More folders to move into wp-content/uichemy (UiChemy Pro: Module Studio, module
			 * assets, the image optimizer). Same shape as above.
			 *
			 * @param array[] $moves Moves.
			 */
			$moves = (array) apply_filters( 'uichemy/storage/moves', $moves );
			$out   = array();
			foreach ( $moves as $m ) {
				if ( is_array( $m ) && ! empty( $m['key'] ) && ! empty( $m['from'] ) && ! empty( $m['to'] ) ) {
					$m['from'] = untrailingslashit( wp_normalize_path( (string) $m['from'] ) );
					$m['to']   = untrailingslashit( wp_normalize_path( (string) $m['to'] ) );
					$out[]     = $m;
				}
			}
			return $out;
		}

		/**
		 * Whether this site still has something to move (and was not paused by Undo).
		 *
		 * @return bool
		 */
		public static function pending() {
			return self::unfinished() && ! get_option( self::PAUSE_OPTION );
		}

		/**
		 * Whether a known move (free or Pro) has not finished on this site, paused or not.
		 *
		 * @return bool
		 */
		public static function unfinished() {
			return (bool) array_diff( self::keys(), self::done_keys() );
		}

		/**
		 * Keys of every move this version knows (cheap: no folder is looked at).
		 *
		 * @return string[]
		 */
		public static function keys() {
			/**
			 * Keys of the moves UiChemy Pro (or another add-on) registers through `uichemy/storage/moves`.
			 *
			 * @param string[] $keys Keys.
			 */
			return array_values( array_unique( array_map( 'strval', (array) apply_filters( 'uichemy/storage/keys', self::KEYS ) ) ) );
		}

		/**
		 * @return string[]
		 */
		private static function done_keys() {
			$done = get_option( self::DONE_OPTION, array() );
			return is_array( $done ) ? array_map( 'strval', $done ) : array();
		}

		/**
		 * Whether Undo paused the move.
		 *
		 * @return bool
		 */
		public static function paused() {
			return (bool) get_option( self::PAUSE_OPTION );
		}

		/**
		 * `init`: queue the move in the background (WP-Cron starts it on its own request, so no
		 * page waits for it). Once done this reads one autoloaded option. (Deleting the kept old
		 * folders is scheduled when a move ends.)
		 *
		 * @return void
		 */
		public static function schedule() {
			if ( self::pending() && ! wp_next_scheduled( self::CRON_HOOK ) ) {
				wp_schedule_single_event( time(), self::CRON_HOOK );
			}
		}

		/**
		 * WP-Cron: one slice.
		 *
		 * @return void
		 */
		public static function cron_move() {
			if ( ! self::pending() ) {
				return;
			}
			// Room for the address rewrite after a 20-second copy slice; a run cut short anyway
			// leaves the site on whichever folder is complete and goes on next time.
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Hosts may forbid it.
			}
			ignore_user_abort( true );
			self::move( self::SLICE );
		}

		/**
		 * Start again after Undo (`wp uichemy storage move`): the next move runs.
		 *
		 * @return void
		 */
		public static function resume() {
			delete_option( self::PAUSE_OPTION );
		}

		/**
		 * Move every folder that is still in its old place, rewrite this site's stored addresses,
		 * then mark the site done. Safe to run again: a finished part is skipped, a copy that ran
		 * out of time goes on where it stopped.
		 *
		 * @param int $budget Seconds of copying in this run (0: no limit).
		 * @return array key => 'moved' | 'nothing' | 'done' | 'partial' | 'busy' | 'error: …'
		 */
		public static function move( $budget = self::SLICE ) {
			$out = array();
			if ( self::paused() ) {
				return array( '_' => 'paused' );
			}
			if ( ! self::lock() ) {
				return array( '_' => 'busy' );
			}
			$deadline         = $budget > 0 ? microtime( true ) + (float) apply_filters( 'uichemy/storage/slice', (float) $budget ) : 0;
			self::$copied_now = 0;
			try {
				wp_cache_delete( self::LOG_OPTION, 'options' ); // Another run may have just written it.
				$log     = self::log();
				$ok      = true;
				$partial = false;
				$did     = false;
				foreach ( self::moves() as $m ) {
					$key = (string) $m['key'];
					if ( $partial ) {
						break; // Out of time: the next run goes on.
					}
					if ( isset( $log[ $key ]['state'] ) && 'done' === $log[ $key ]['state'] && ! self::is_real_dir( $m['from'] ) ) {
						$out[ $key ] = 'done';
						self::remember_urls( $m );
						continue;
					}
					$entry = isset( $log[ $key ] ) && is_array( $log[ $key ] ) ? $log[ $key ] : array();
					$res   = self::move_one( $m, $deadline, $entry );
					$entry = array_merge(
						$entry,
						array(
							'from' => $m['from'],
							'to'   => $m['to'],
							'mode' => isset( $m['mode'] ) && 'rename' === $m['mode'] ? 'rename' : 'copy',
							'time' => time(),
						)
					);
					if ( is_wp_error( $res ) ) {
						$ok             = false;
						$out[ $key ]    = 'error: ' . $res->get_error_message();
						$entry['state'] = 'error';
						$entry['error'] = $res->get_error_message();
					} elseif ( 'partial' === $res ) {
						$ok             = false;
						$partial        = true;
						$out[ $key ]    = 'partial';
						$entry['state'] = 'copying';
						$entry['error'] = '';
					} else {
						$did            = $did || 'moved' === $res;
						$out[ $key ]    = $res;
						$entry['state'] = 'done';
						$entry['did']   = 'moved' === $res ? 'moved' : ( isset( $entry['did'] ) ? $entry['did'] : $res );
						$entry['error'] = '';
						self::remember_urls( $m );
					}
					$log[ $key ] = $entry;
					update_option( self::LOG_OPTION, $log, false ); // After each folder: a stopped run keeps what it did.
				}
				wp_clear_scheduled_hook( self::CRON_HOOK );
				if ( $ok ) {
					// Every move known now is finished (one that does not apply here, too).
					// Autoloaded: pending() reads it on every request.
					update_option( self::DONE_OPTION, array_values( array_unique( array_merge( self::done_keys(), self::keys(), array_keys( $out ) ) ) ), true );
					if ( false === get_option( self::URLS_OPTION ) ) {
						add_option( self::URLS_OPTION, array(), '', 'yes' ); // Read on every request too: never a missing option.
					}
				} elseif ( $partial ) {
					wp_schedule_single_event( time() + 30, self::CRON_HOOK ); // Go on soon.
				} else {
					wp_schedule_single_event( time() + HOUR_IN_SECONDS, self::CRON_HOOK ); // Try again later; the old folders keep working.
				}
				if ( $did ) {
					self::clear_caches();
				}
				self::schedule_cleanup();
			} finally {
				self::unlock();
			}
			return $out;
		}

		/**
		 * One folder: put the files in the new place (if still in the old one), rewrite the
		 * addresses, run its follow-up, keep the old folder as <old>.old and link the old name.
		 *
		 * @param array $m        Move.
		 * @param float $deadline microtime() to stop copying at (0: none).
		 * @param array $entry    Its log entry (updated).
		 * @return string|WP_Error 'moved' | 'nothing' | 'partial'
		 */
		private static function move_one( array $m, $deadline, array &$entry ) {
			$from = $m['from'];
			$to   = $m['to'];
			$had  = self::is_real_dir( $from );
			$mode = isset( $m['mode'] ) && 'rename' === $m['mode'] ? 'rename' : 'copy';
			if ( $had ) {
				if ( ! self::ensure( dirname( $to ) ) ) {
					return new WP_Error( 'uich_storage_parent', 'The folder ' . dirname( $to ) . ' cannot be created.' );
				}
				$placed = self::place( $m, $mode, $deadline, $entry );
				if ( true !== $placed ) {
					return $placed; // 'partial' or an error.
				}
			}
			// Stored addresses: also when a run stopped after the files moved (this site, once).
			if ( ! empty( $m['replace'] ) && is_array( $m['replace'] ) ) {
				self::replace_in_db( $m['replace'], isset( $m['tables'] ) && is_array( $m['tables'] ) ? $m['tables'] : array() );
			}
			if ( ! empty( $m['after'] ) && is_callable( $m['after'] ) ) {
				$after = call_user_func( $m['after'], $from, $to );
				if ( is_wp_error( $after ) ) {
					return $after;
				}
			}
			// The old folder goes last: until here every page could still load from it.
			if ( self::is_real_dir( $from ) ) {
				if ( ! self::same_files( $from, $to, isset( $m['ignore'] ) ? (array) $m['ignore'] : array(), false ) ) {
					return new WP_Error( 'uich_storage_check', 'Some files of ' . $from . ' are missing in ' . $to . ': the old folder is kept.' );
				}
				self::retire( $from, $to, $entry );
			} elseif ( $had ) {
				$entry['old'] = ''; // Renamed: nothing is left in the old place.
			}
			if ( $had ) {
				$entry['link'] = self::link( $from, $to );
			}
			return $had ? 'moved' : 'nothing';
		}

		/**
		 * Put the old folder's files in the new place.
		 *
		 * @param array  $m        Move.
		 * @param string $mode     copy | rename.
		 * @param float  $deadline microtime() to stop copying at (0: none).
		 * @param array  $entry    Log entry (progress).
		 * @return true|string|WP_Error true, or 'partial' when the time ran out.
		 */
		private static function place( array $m, $mode, $deadline, array &$entry ) {
			$from  = $m['from'];
			$to    = $m['to'];
			$pairs = self::file_pairs( $m );
			if ( is_dir( $to ) ) {
				// A run stopped after the switch, or the new folder was made meanwhile: add what is missing.
				if ( empty( $entry['total'] ) ) {
					$stats = self::dir_stats( $from );
					$room  = self::has_room( dirname( $to ), $stats['bytes'] );
					if ( is_wp_error( $room ) ) {
						return $room;
					}
					$entry['total'] = $stats['files'];
				}
				self::$counted   = 0;
				$copied          = self::copy_tree( $from, $to, false, $deadline );
				$entry['copied'] = self::$counted;
				if ( true !== $copied ) {
					return $copied;
				}
				self::rewrite_files( $to, $pairs );
				return self::same_files( $from, $to, array(), false ) ? true : new WP_Error( 'uich_storage_check', 'Some files could not be copied to ' . $to . '.' );
			}
			if ( 'rename' === $mode && apply_filters( 'uichemy/storage/can_rename', true, $m ) && @rename( $from, $to ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- One step on the same disk.
				self::rewrite_files( $to, $pairs );
				return true;
			}
			$tmp = $to . '.moving';
			// Temporary folders of an older build (random names) are never resumed.
			foreach ( (array) glob( $to . '.moving-*', GLOB_ONLYDIR ) as $stale ) {
				self::delete_tree( $stale );
			}
			if ( ! is_dir( $tmp ) || empty( $entry['total'] ) ) {
				$stats = self::dir_stats( $from );
				$room  = self::has_room( dirname( $to ), $stats['bytes'] );
				if ( is_wp_error( $room ) ) {
					return $room;
				}
				$entry['total'] = $stats['files'];
				$entry['bytes'] = $stats['bytes'];
			}
			self::$counted   = 0;
			$copied          = self::copy_tree( $from, $tmp, 'resume', $deadline );
			$entry['copied'] = self::$counted;
			if ( 'partial' === $copied ) {
				return 'partial'; // <new>.moving stays; the next run skips what is already there.
			}
			if ( is_wp_error( $copied ) || ! self::same_files( $from, $tmp ) ) {
				self::delete_tree( $tmp );
				return is_wp_error( $copied ) ? $copied : new WP_Error( 'uich_storage_check', 'The copy of ' . $from . ' did not match: nothing was moved.' );
			}
			// Old addresses inside the copied code files, before anything loads them from here.
			self::rewrite_files( $tmp, $pairs );
			if ( ! @rename( $tmp, $to ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- The checked copy takes the new name in one step.
				return new WP_Error( 'uich_storage_rename', 'The checked copy could not be renamed to ' . $to . '.' );
			}
			return true;
		}

		/**
		 * The moved folder is in place: keep the old one as <old>.old for OLD_DAYS (Undo), else
		 * delete it.
		 *
		 * @param string $from  Old folder.
		 * @param string $to    New folder.
		 * @param array  $entry Log entry.
		 * @return void
		 */
		private static function retire( $from, $to, array &$entry ) {
			$old = $from . '.old';
			if ( file_exists( $old ) || is_link( $old ) ) {
				self::delete_tree( $old ); // A copy from an earlier move.
			}
			$keep = (bool) apply_filters( 'uichemy/storage/keep_old', true, $from, $to );
			if ( $keep && @rename( $from, $old ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- Same folder, one step.
				$entry['old']       = $old;
				$entry['old_until'] = time() + self::OLD_DAYS * DAY_IN_SECONDS;
				return;
			}
			self::delete_tree( $from );
			$entry['old'] = '';
		}

		/**
		 * Leave a link at the old name to the new folder (relative, so it survives a move of the
		 * site), where the server allows links. An old address or an older UiChemy still finds the
		 * files through it.
		 *
		 * @param string $from Old folder (must be free).
		 * @param string $to   New folder.
		 * @return bool
		 */
		private static function link( $from, $to ) {
			if ( file_exists( $from ) || is_link( $from ) || ! is_dir( $to ) || ! function_exists( 'symlink' ) ) {
				return false;
			}
			if ( ! apply_filters( 'uichemy/storage/symlinks', true, $from, $to ) ) {
				return false;
			}
			$parent = dirname( $from ) . '/';
			$target = 0 === strpos( $to, $parent ) ? substr( $to, strlen( $parent ) ) : $to;
			if ( ! @symlink( $target, $from ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Hosts may forbid links; then redirects cover old addresses.
				return false;
			}
			if ( ! is_dir( $from ) ) {
				@unlink( $from ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- A link that does not resolve.
				return false;
			}
			return true;
		}

		/**
		 * A real folder, not a link (a link at an old name means it was moved).
		 *
		 * @param string $dir Folder.
		 * @return bool
		 */
		public static function is_real_dir( $dir ) {
			return is_dir( $dir ) && ! is_link( $dir );
		}

		// ------------------------------------------------------------------
		// Undo.
		// ------------------------------------------------------------------

		/**
		 * Put every moved folder back in its old place: the kept <old>.old copy (or the new folder
		 * itself) goes back, files made since the move come along, stored addresses and the
		 * addresses inside code files are turned back, then nothing moves again until "Move again".
		 *
		 * @return array key => 'undone' | 'nothing' | 'error: …'
		 */
		public static function undo() {
			$out = array();
			if ( ! self::lock() ) {
				return array( '_' => 'busy' );
			}
			try {
				update_option( self::PAUSE_OPTION, time(), false );
				wp_cache_delete( self::LOG_OPTION, 'options' );
				$log = self::log();
				foreach ( array_reverse( self::moves() ) as $m ) {
					$key   = (string) $m['key'];
					$entry = isset( $log[ $key ] ) && is_array( $log[ $key ] ) ? $log[ $key ] : array();
					$state = isset( $entry['state'] ) ? $entry['state'] : '';
					if ( 'copying' === $state && is_dir( $m['to'] . '.moving' ) ) {
						self::delete_tree( $m['to'] . '.moving' ); // A copy that never switched.
					}
					if ( self::undoable( $m, $entry ) ) {
						$res = self::undo_one( $m, $entry );
					} elseif ( 'done' === $state && ! is_dir( $m['to'] ) && self::is_real_dir( $m['from'] ) ) {
						// Another site of the network already put the shared folder back: this
						// site's stored addresses and follow-up only.
						$res = self::undo_data( $m );
					} else {
						if ( 'copying' === $state || 'error' === $state ) {
							$entry['state'] = 'undone';
							$log[ $key ]    = $entry;
						}
						$out[ $key ] = 'nothing';
						continue;
					}
					if ( is_wp_error( $res ) ) {
						$out[ $key ]    = 'error: ' . $res->get_error_message();
						$entry['state'] = 'error';
						$entry['error'] = $res->get_error_message();
					} else {
						$out[ $key ]    = 'undone';
						$entry['state'] = 'undone';
						$entry['error'] = '';
						$entry['old']   = '';
						$entry['link']  = false;
					}
					$entry['time'] = time();
					$log[ $key ]   = $entry;
					update_option( self::LOG_OPTION, $log, false );
				}
				update_option( self::LOG_OPTION, $log, false );
				delete_option( self::DONE_OPTION );
				update_option( self::URLS_OPTION, array(), true );
				wp_clear_scheduled_hook( self::CRON_HOOK );
				wp_clear_scheduled_hook( self::CLEANUP_HOOK );
				self::clear_caches();
			} finally {
				self::unlock();
			}
			return $out;
		}

		/**
		 * One folder back to its old place.
		 *
		 * @param array $m     Move.
		 * @param array $entry Log entry.
		 * @return true|WP_Error
		 */
		private static function undo_one( array $m, array $entry ) {
			$from  = $m['from'];
			$to    = $m['to'];
			$back  = array_flip( self::file_pairs( $m ) );
			$since = isset( $entry['time'] ) ? (int) $entry['time'] : 0;
			if ( is_link( $from ) ) {
				@unlink( $from ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Our link to the new folder.
			}
			if ( ! self::is_real_dir( $from ) && self::is_real_dir( $from . '.old' ) ) {
				if ( ! @rename( $from . '.old', $from ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
					return new WP_Error( 'uich_storage_undo', 'The kept copy ' . $from . '.old could not be put back.' );
				}
				// Files saved since the move (a new form file, an edited module) come along.
				$copied = self::copy_newer( $to, $from, $since, isset( $m['ignore'] ) ? (array) $m['ignore'] : array() );
				if ( is_wp_error( $copied ) ) {
					return $copied;
				}
			} elseif ( ! file_exists( $from ) && 'rename' === ( isset( $m['mode'] ) ? $m['mode'] : '' ) && @rename( $to, $from ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
				$to = ''; // Nothing is left in the new place.
			} else {
				$copied = self::copy_tree( $to, $from, true );
				if ( true !== $copied ) {
					return is_wp_error( $copied ) ? $copied : new WP_Error( 'uich_storage_undo', 'The copy back did not finish.' );
				}
			}
			self::rewrite_files( $from, $back );
			if ( '' !== $to && is_dir( $to ) ) {
				if ( ! self::same_files( $to, $from, isset( $m['ignore'] ) ? (array) $m['ignore'] : array(), false ) ) {
					return new WP_Error( 'uich_storage_undo', 'Some files of ' . $to . ' are missing in ' . $from . ': the new folder is kept.' );
				}
				self::delete_tree( $to );
			}
			return self::undo_data( $m );
		}

		/**
		 * Whether this site has a moved folder to put back: the new folder is there and the old
		 * name is our link, the kept copy, or this site's own move.
		 *
		 * @param array $m     Move.
		 * @param array $entry Log entry.
		 * @return bool
		 */
		private static function undoable( array $m, array $entry ) {
			if ( ! is_dir( $m['to'] ) ) {
				return false;
			}
			$state = isset( $entry['state'] ) ? $entry['state'] : '';
			if ( in_array( $state, array( 'copying', 'error' ), true ) ) {
				return true;
			}
			if ( 'done' !== $state ) {
				return false;
			}
			return is_link( $m['from'] ) || self::is_real_dir( $m['from'] . '.old' ) || ( isset( $entry['did'] ) && 'moved' === $entry['did'] );
		}

		/**
		 * Turn this site's stored addresses back and run the move's undo follow-up.
		 *
		 * @param array $m Move.
		 * @return true|WP_Error
		 */
		private static function undo_data( array $m ) {
			if ( ! empty( $m['replace'] ) && is_array( $m['replace'] ) ) {
				self::replace_in_db( array_flip( $m['replace'] ), isset( $m['tables'] ) && is_array( $m['tables'] ) ? $m['tables'] : array() );
			}
			if ( ! empty( $m['undo'] ) && is_callable( $m['undo'] ) ) {
				$after = call_user_func( $m['undo'], $m['from'], $m['to'] );
				if ( is_wp_error( $after ) ) {
					return $after;
				}
			}
			return true;
		}

		/**
		 * Copy files of $from changed after $since (or missing in $to) into $to.
		 *
		 * @param string   $from   Folder.
		 * @param string   $to     Folder.
		 * @param int      $since  Unix time.
		 * @param string[] $ignore Top-level names left out.
		 * @return true|WP_Error
		 */
		private static function copy_newer( $from, $to, $since, array $ignore = array() ) {
			$items = @scandir( $from ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $items ) {
				return true;
			}
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item || in_array( $item, $ignore, true ) ) {
					continue;
				}
				$src = $from . '/' . $item;
				$dst = $to . '/' . $item;
				if ( is_link( $src ) ) {
					continue;
				}
				if ( is_dir( $src ) ) {
					if ( ! is_dir( $dst ) && ! wp_mkdir_p( $dst ) ) {
						return new WP_Error( 'uich_storage_undo', 'The folder ' . $dst . ' cannot be created.' );
					}
					$sub = self::copy_newer( $src, $dst, $since );
					if ( is_wp_error( $sub ) ) {
						return $sub;
					}
					continue;
				}
				if ( ( ! file_exists( $dst ) || filemtime( $src ) > $since ) && ! @copy( $src, $dst ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					return new WP_Error( 'uich_storage_undo', 'The file ' . $src . ' could not be copied back.' );
				}
			}
			return true;
		}

		// ------------------------------------------------------------------
		// Kept old folders.
		// ------------------------------------------------------------------

		/**
		 * Delete kept old folders whose OLD_DAYS are over, and temporary copies nothing resumes.
		 *
		 * @param bool $all Delete every kept folder now.
		 * @return int Folders deleted.
		 */
		public static function cleanup( $all = false ) {
			$log  = self::log();
			$gone = 0;
			foreach ( $log as $key => $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}
				if ( ! empty( $entry['old'] ) && ( $all || ( isset( $entry['old_until'] ) && (int) $entry['old_until'] <= time() ) ) ) {
					if ( '.old' === substr( (string) $entry['old'], -4 ) ) {
						self::delete_tree( (string) $entry['old'] );
						++$gone;
					}
					$log[ $key ]['old'] = '';
				}
				if ( ! empty( $entry['to'] ) && ( ! isset( $entry['state'] ) || 'copying' !== $entry['state'] ) && is_dir( $entry['to'] . '.moving' ) ) {
					self::delete_tree( $entry['to'] . '.moving' );
				}
			}
			update_option( self::LOG_OPTION, $log, false );
			self::schedule_cleanup();
			return $gone;
		}

		/**
		 * When the next kept folder is due (0: none).
		 *
		 * @return int
		 */
		private static function next_cleanup() {
			$due = 0;
			foreach ( self::log() as $entry ) {
				if ( is_array( $entry ) && ! empty( $entry['old'] ) && ! empty( $entry['old_until'] ) ) {
					$due = $due ? min( $due, (int) $entry['old_until'] ) : (int) $entry['old_until'];
				}
			}
			return $due;
		}

		/**
		 * @return void
		 */
		private static function schedule_cleanup() {
			wp_clear_scheduled_hook( self::CLEANUP_HOOK );
			$due = self::next_cleanup();
			if ( $due ) {
				wp_schedule_single_event( max( time() + 60, $due ), self::CLEANUP_HOOK );
			}
		}

		// ------------------------------------------------------------------
		// Files.
		// ------------------------------------------------------------------

		/**
		 * Copy a folder (files and sub-folders, hidden files such as .htaccess and web.config too).
		 * Each copied file is checked for its size.
		 *
		 * @param string      $from      Folder.
		 * @param string      $to        Folder (made when missing).
		 * @param bool|string $overwrite true: replace files in $to; false: keep them; 'resume': replace
		 *                               only those of another size (a copy that stopped half way).
		 * @param float       $deadline  microtime() to stop at (0: none).
		 * @return true|string|WP_Error true, or 'partial' when the time ran out.
		 */
		public static function copy_tree( $from, $to, $overwrite = true, $deadline = 0 ) {
			if ( ! is_dir( $to ) && ! wp_mkdir_p( $to ) ) {
				return new WP_Error( 'uich_storage_copy', 'The folder ' . $to . ' cannot be created.' );
			}
			$items = @scandir( $from ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $items ) {
				return new WP_Error( 'uich_storage_copy', 'The folder ' . $from . ' cannot be read.' );
			}
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				$src = $from . '/' . $item;
				$dst = $to . '/' . $item;
				if ( is_link( $src ) ) {
					continue; // Never follow a link out of the folder.
				}
				if ( is_dir( $src ) ) {
					$sub = self::copy_tree( $src, $dst, $overwrite, $deadline );
					if ( true !== $sub ) {
						return $sub;
					}
					continue;
				}
				if ( file_exists( $dst ) && ( false === $overwrite || ( 'resume' === $overwrite && filesize( $src ) === filesize( $dst ) ) ) ) {
					++self::$counted;
					continue;
				}
				if ( $deadline && self::$copied_now && microtime( true ) > $deadline ) {
					return 'partial';
				}
				if ( ! @copy( $src, $dst ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					return new WP_Error( 'uich_storage_copy', 'The file ' . $src . ' could not be copied.' );
				}
				clearstatcache( true, $dst );
				if ( filesize( $src ) !== filesize( $dst ) ) {
					@unlink( $dst ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- A broken copy.
					return new WP_Error( 'uich_storage_copy', 'The copy of ' . $src . ' is incomplete (is the disk full?).' );
				}
				++self::$counted;
				++self::$copied_now;
			}
			return true;
		}

		/**
		 * Every file of $from is in $to (with the same size when $sizes; links skipped).
		 *
		 * @param string   $from   Folder.
		 * @param string   $to     Folder.
		 * @param string[] $ignore Top-level file names not compared.
		 * @param bool     $sizes  Compare sizes too (a fresh copy); false only checks every file is
		 *                         there (code files were rewritten, or a newer file was saved since).
		 * @return bool
		 */
		public static function same_files( $from, $to, array $ignore = array(), $sizes = true ) {
			if ( ! is_dir( $from ) ) {
				return true;
			}
			if ( ! is_dir( $to ) ) {
				return false;
			}
			$items = @scandir( $from ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $items ) {
				return false;
			}
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item || in_array( $item, $ignore, true ) ) {
					continue;
				}
				$src = $from . '/' . $item;
				$dst = $to . '/' . $item;
				if ( is_link( $src ) ) {
					continue;
				}
				if ( is_dir( $src ) ) {
					if ( ! self::same_files( $src, $dst, array(), $sizes ) ) {
						return false;
					}
				} elseif ( ! is_file( $dst ) || ( $sizes && filesize( $src ) !== filesize( $dst ) ) ) {
					return false;
				}
			}
			return true;
		}

		/**
		 * Files and bytes in a folder (links skipped).
		 *
		 * @param string $dir Folder.
		 * @return array{files:int,bytes:int}
		 */
		public static function dir_stats( $dir ) {
			$out   = array(
				'files' => 0,
				'bytes' => 0,
			);
			$items = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			foreach ( false === $items ? array() : $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				$path = $dir . '/' . $item;
				if ( is_link( $path ) ) {
					continue;
				}
				if ( is_dir( $path ) ) {
					$sub           = self::dir_stats( $path );
					$out['files'] += $sub['files'];
					$out['bytes'] += $sub['bytes'];
				} else {
					++$out['files'];
					$out['bytes'] += (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				}
			}
			return $out;
		}

		/**
		 * Enough free disk space for a copy of $bytes (a tenth more and 20 MB to spare). Hosts that
		 * do not tell are trusted; the copy still checks every file.
		 *
		 * @param string $dir   Where the copy goes.
		 * @param int    $bytes Size of the copy.
		 * @return true|WP_Error
		 */
		public static function has_room( $dir, $bytes ) {
			$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $dir ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$free = apply_filters( 'uichemy/storage/free_space', $free, $dir );
			if ( false === $free || null === $free ) {
				return true;
			}
			$need = (int) ceil( $bytes * 1.1 ) + 20 * MB_IN_BYTES;
			if ( (float) $free < $need ) {
				return new WP_Error( 'uich_storage_space', sprintf( 'Not enough free disk space to copy the folder: %1$s needed, %2$s free.', size_format( $need ), size_format( (float) $free ) ) );
			}
			return true;
		}

		/**
		 * Rewrite old addresses inside the code files of a folder (.css .js .json .html .twig .php,
		 * up to TEXT_MAX). Only the given pairs (this folder's own old prefixes) are matched; other
		 * files are never opened. Running it twice changes nothing more.
		 *
		 * @param string $dir   Folder.
		 * @param array  $pairs old => new (from file_pairs()).
		 * @return int Files changed.
		 */
		public static function rewrite_files( $dir, array $pairs ) {
			if ( ! $pairs || ! is_dir( $dir ) ) {
				return 0;
			}
			$changed = 0;
			$items   = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			foreach ( false === $items ? array() : $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				$path = $dir . '/' . $item;
				if ( is_link( $path ) ) {
					continue;
				}
				if ( is_dir( $path ) ) {
					$changed += self::rewrite_files( $path, $pairs );
					continue;
				}
				$ext = strtolower( pathinfo( $item, PATHINFO_EXTENSION ) );
				if ( ! in_array( $ext, self::TEXT_EXT, true ) || (int) @filesize( $path ) > self::TEXT_MAX ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					continue;
				}
				$text = @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
				if ( ! is_string( $text ) ) {
					continue;
				}
				$found = false;
				foreach ( array_keys( $pairs ) as $old ) {
					if ( false !== strpos( $text, (string) $old ) ) {
						$found = true;
						break;
					}
				}
				if ( ! $found ) {
					continue;
				}
				$new = strtr( $text, $pairs );
				if ( $new !== $text && false !== @file_put_contents( $path, $new ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Our own copied file.
					++$changed;
				}
			}
			return $changed;
		}

		/**
		 * What rewrite_files() replaces for a move: its stored-address pairs and its own absolute
		 * folder, plain and JSON-escaped. Empty unless the move asks for it.
		 *
		 * @param array $m Move.
		 * @return array old => new
		 */
		public static function file_pairs( array $m ) {
			if ( empty( $m['rewrite_files'] ) ) {
				return array();
			}
			$pairs = isset( $m['replace'] ) && is_array( $m['replace'] ) ? $m['replace'] : array();
			$pairs[ $m['from'] . '/' ] = $m['to'] . '/';
			return self::with_escaped( $pairs );
		}

		/**
		 * Delete a folder and everything in it. A link is removed itself, never followed.
		 *
		 * @param string $dir Folder.
		 * @return void
		 */
		public static function delete_tree( $dir ) {
			if ( is_link( $dir ) ) {
				@unlink( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
				return;
			}
			if ( ! is_dir( $dir ) ) {
				return;
			}
			$items = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			foreach ( false === $items ? array() : $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				$path = $dir . '/' . $item;
				if ( is_dir( $path ) && ! is_link( $path ) ) {
					self::delete_tree( $path );
				} else {
					@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
				}
			}
			@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}

		// ------------------------------------------------------------------
		// Old addresses: redirects and the output safety net.
		// ------------------------------------------------------------------

		/**
		 * Remember a moved web-served folder's old and new address paths.
		 *
		 * @param array $m Move.
		 * @return void
		 */
		private static function remember_urls( array $m ) {
			if ( empty( $m['redirect'] ) || ! is_dir( $m['to'] ) ) {
				return;
			}
			$old = self::url_path( $m['from'] );
			$new = self::url_path( $m['to'] );
			if ( '' === $old || '' === $new ) {
				return;
			}
			$map         = self::url_map();
			$map[ $old ] = array(
				'to'  => $new,
				'dir' => $m['to'],
			);
			update_option( self::URLS_OPTION, $map, true );
		}

		/**
		 * Old address path => { to, dir } of moved folders.
		 *
		 * @return array
		 */
		public static function url_map() {
			$map = get_option( self::URLS_OPTION, array() );
			return is_array( $map ) ? $map : array();
		}

		/**
		 * The address path (with trailing slash) a folder under wp-content or uploads is served at.
		 *
		 * @param string $dir Folder.
		 * @return string '' when it is not under either.
		 */
		private static function url_path( $dir ) {
			$dir  = trailingslashit( wp_normalize_path( $dir ) );
			$up   = wp_upload_dir( null, false );
			$base = array();
			if ( empty( $up['error'] ) && ! empty( $up['basedir'] ) ) {
				$base[ trailingslashit( wp_normalize_path( $up['basedir'] ) ) ] = $up['baseurl'];
			}
			$base[ trailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ) ] = content_url();
			foreach ( $base as $path => $url ) {
				if ( 0 === strpos( $dir, $path ) ) {
					return trailingslashit( (string) wp_parse_url( $url, PHP_URL_PATH ) ) . substr( $dir, strlen( $path ) );
				}
			}
			return '';
		}

		/**
		 * `init`: a request for a file at its old address (a link in an email, a CDN, a bookmark)
		 * that reached WordPress is sent to the new address, when the file is there (301).
		 *
		 * @return void
		 */
		public static function redirect_old() {
			if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || empty( $_SERVER['REQUEST_URI'] ) || ! self::url_map() ) {
				return;
			}
			$to = self::redirect_target( (string) wp_unslash( $_SERVER['REQUEST_URI'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared, then only used to build our own address.
			if ( '' !== $to ) {
				wp_safe_redirect( $to, 301, 'UiChemy' );
				exit;
			}
		}

		/**
		 * The new address for a request to an old one, when the file is in the moved folder.
		 *
		 * @param string $uri Request path with its query.
		 * @return string '' when it is not an old address of a moved file.
		 */
		public static function redirect_target( $uri ) {
			$parts = explode( '?', $uri, 2 );
			$path  = $parts[0];
			$query = isset( $parts[1] ) ? '?' . $parts[1] : '';
			foreach ( self::url_map() as $old => $spec ) {
				if ( ! is_array( $spec ) || empty( $spec['to'] ) || empty( $spec['dir'] ) || 0 !== strpos( $path, (string) $old ) ) {
					continue;
				}
				$rest = (string) substr( $path, strlen( (string) $old ) );
				$file = rawurldecode( $rest );
				if ( '' === $file || false !== strpos( $file, '..' ) || false !== strpos( $file, "\0" ) || preg_match( '/\.(php\d?|phtml|phar)$/i', $file ) ) {
					return '';
				}
				return is_file( $spec['dir'] . '/' . $file ) ? self::origin() . $spec['to'] . $rest . $query : '';
			}
			return '';
		}

		/**
		 * This site's scheme and host (no path), for a redirect to an address path.
		 *
		 * @return string
		 */
		private static function origin() {
			$home = wp_parse_url( home_url() );
			$out  = ( isset( $home['scheme'] ) ? $home['scheme'] : 'https' ) . '://' . ( isset( $home['host'] ) ? $home['host'] : '' );
			return $out . ( ! empty( $home['port'] ) ? ':' . (int) $home['port'] : '' );
		}

		/**
		 * Output safety net: old addresses of moved folders in page or Composer output become the
		 * new ones (plain and JSON-escaped). Cheap when the markup names no UiChemy folder.
		 *
		 * @param mixed $html Markup.
		 * @return mixed
		 */
		public static function fix_output( $html ) {
			if ( ! is_string( $html ) || '' === $html ) {
				return $html;
			}
			$plain = array();
			foreach ( self::url_map() as $old => $spec ) {
				if ( is_array( $spec ) && ! empty( $spec['to'] ) ) {
					$plain[ (string) $old ] = (string) $spec['to'];
				}
			}
			$pairs = self::with_escaped( $plain );
			foreach ( array_keys( $pairs ) as $old ) {
				if ( false !== strpos( $html, (string) $old ) ) {
					return strtr( $html, $pairs );
				}
			}
			return $html;
		}

		// ------------------------------------------------------------------
		// Stored addresses.
		// ------------------------------------------------------------------

		/**
		 * Replace old addresses in this site's data: options, post content, excerpts and meta,
		 * term meta and the given tables. Serialized values are opened and written back whole
		 * (lengths stay right); JSON values are matched with escaped slashes too.
		 *
		 * @param array $pairs  old => new.
		 * @param array $tables table (no prefix) => { id, cols[] }.
		 * @return int Rows changed.
		 */
		public static function replace_in_db( array $pairs, array $tables = array() ) {
			global $wpdb;
			$pairs = self::with_escaped( $pairs );
			if ( ! $pairs ) {
				return 0;
			}
			$changed = 0;
			$targets = array(
				array( $wpdb->options, 'option_id', 'option_value', 'option' ),
				array( $wpdb->postmeta, 'meta_id', 'meta_value', 'postmeta' ),
				array( $wpdb->posts, 'ID', 'post_content', 'post' ),
				array( $wpdb->posts, 'ID', 'post_excerpt', 'post' ),
				array( $wpdb->termmeta, 'meta_id', 'meta_value', 'termmeta' ),
			);
			foreach ( $tables as $table => $spec ) {
				$name = $wpdb->prefix . preg_replace( '/[^a-z0-9_]/i', '', (string) $table );
				if ( $name !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ) ) {
					continue;
				}
				foreach ( isset( $spec['cols'] ) ? (array) $spec['cols'] : array() as $col ) {
					$targets[] = array( $name, isset( $spec['id'] ) ? (string) $spec['id'] : 'id', (string) $col, '' );
				}
			}
			foreach ( $targets as $t ) {
				$changed += self::replace_column( $t[0], $t[1], $t[2], $t[3], $pairs );
			}
			return $changed;
		}

		/**
		 * The pairs, plus their JSON form with escaped slashes ("\/wp-content\/…").
		 *
		 * @param array $pairs old => new.
		 * @return array
		 */
		private static function with_escaped( array $pairs ) {
			$out = array();
			foreach ( $pairs as $old => $new ) {
				$old = (string) $old;
				$new = (string) $new;
				if ( '' === $old || $old === $new ) {
					continue;
				}
				$out[ $old ]                            = $new;
				$out[ str_replace( '/', '\\/', $old ) ] = str_replace( '/', '\\/', $new );
			}
			return $out;
		}

		/**
		 * Rewrite one column of one table, in batches, rows that contain an old address.
		 *
		 * @param string $table Table.
		 * @param string $id    Primary key column.
		 * @param string $col   Column.
		 * @param string $cache Object cache group to clear ('option', 'postmeta', 'post', 'termmeta' or '').
		 * @param array  $pairs old => new.
		 * @return int Rows changed.
		 */
		private static function replace_column( $table, $id, $col, $cache, array $pairs ) {
			global $wpdb;
			$likes = array();
			$args  = array();
			foreach ( array_keys( $pairs ) as $old ) {
				$likes[] = "`{$col}` LIKE %s";
				$args[]  = '%' . $wpdb->esc_like( $old ) . '%';
			}
			$where   = '(' . implode( ' OR ', $likes ) . ')';
			$owner   = 'postmeta' === $cache ? ', post_id AS owner' : ( 'termmeta' === $cache ? ', term_id AS owner' : ( 'option' === $cache ? ', option_name AS owner' : '' ) );
			$changed = 0;
			$last    = 0;
			for ( $round = 0; $round < 10000; $round++ ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table and column names are ours; values are prepared.
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT `{$id}` AS id, `{$col}` AS v{$owner} FROM `{$table}` WHERE `{$id}` > %d AND {$where} ORDER BY `{$id}` ASC LIMIT %d", array_merge( array( $last ), $args, array( self::BATCH ) ) ), ARRAY_A );
				if ( ! $rows ) {
					break;
				}
				foreach ( $rows as $row ) {
					$last = (int) $row['id'];
					if ( 'option' === $cache && in_array( $row['owner'], array( self::LOG_OPTION, self::URLS_OPTION ), true ) ) {
						continue; // Our own record of the move names both places on purpose.
					}
					$value = self::replace_value( (string) $row['v'], $pairs );
					if ( null === $value || $value === $row['v'] ) {
						continue;
					}
					$wpdb->update( $table, array( $col => $value ), array( $id => $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					++$changed;
					if ( 'option' === $cache ) {
						wp_cache_delete( (string) $row['owner'], 'options' );
						wp_cache_delete( 'alloptions', 'options' );
						wp_cache_delete( 'notoptions', 'options' );
					} elseif ( 'postmeta' === $cache ) {
						wp_cache_delete( (int) $row['owner'], 'post_meta' );
					} elseif ( 'termmeta' === $cache ) {
						wp_cache_delete( (int) $row['owner'], 'term_meta' );
					} elseif ( 'post' === $cache ) {
						clean_post_cache( (int) $row['id'] );
					}
				}
				if ( count( $rows ) < self::BATCH ) {
					break;
				}
			}
			return $changed;
		}

		/**
		 * One stored value with the addresses replaced, or null when it must be left alone (a
		 * serialized value that does not open cleanly).
		 *
		 * @param string $raw   Stored value.
		 * @param array  $pairs old => new.
		 * @return string|null
		 */
		public static function replace_value( $raw, array $pairs ) {
			if ( is_serialized( $raw ) ) {
				$data = @unserialize( $raw, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- No objects are made; written back with serialize().
				if ( false === $data && 'b:0;' !== $raw ) {
					return null;
				}
				if ( self::has_object( $data ) ) {
					return null; // An object would come back as __PHP_Incomplete_Class: leave the value alone.
				}
				return serialize( self::replace_deep( $data, $pairs ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Same storage format as the value read.
			}
			return str_replace( array_keys( $pairs ), array_values( $pairs ), $raw );
		}

		/**
		 * Whether a value holds an object anywhere.
		 *
		 * @param mixed $data Value.
		 * @return bool
		 */
		private static function has_object( $data ) {
			if ( is_object( $data ) ) {
				return true;
			}
			if ( is_array( $data ) ) {
				foreach ( $data as $v ) {
					if ( self::has_object( $v ) ) {
						return true;
					}
				}
			}
			return false;
		}

		/**
		 * Replace in every string of a value (arrays walked).
		 *
		 * @param mixed $data  Value.
		 * @param array $pairs old => new.
		 * @return mixed
		 */
		private static function replace_deep( $data, array $pairs ) {
			if ( is_string( $data ) ) {
				if ( is_serialized( $data ) ) {
					$inner = self::replace_value( $data, $pairs );
					return null === $inner ? $data : $inner;
				}
				return str_replace( array_keys( $pairs ), array_values( $pairs ), $data );
			}
			if ( is_array( $data ) ) {
				foreach ( $data as $k => $v ) {
					$data[ $k ] = self::replace_deep( $v, $pairs );
				}
			}
			return $data;
		}

		// ------------------------------------------------------------------
		// Status.
		// ------------------------------------------------------------------

		/**
		 * Where every folder stands, for `wp uichemy storage status`.
		 *
		 * @return array{items:array[],pending:bool,paused:bool,busy:bool,can_undo:bool}
		 */
		public static function status() {
			$log      = self::log();
			$items    = array();
			$can_undo = false;
			foreach ( self::moves() as $m ) {
				$key   = (string) $m['key'];
				$entry = isset( $log[ $key ] ) && is_array( $log[ $key ] ) ? $log[ $key ] : array();
				$state = isset( $entry['state'] ) ? (string) $entry['state'] : '';
				$real  = self::is_real_dir( $m['from'] );
				if ( '' === $state || ( 'done' === $state && $real ) ) {
					$state = $real ? 'waiting' : ( is_dir( $m['to'] ) ? 'in_place' : 'none' );
				}
				if ( 'done' === $state && ( ! isset( $entry['did'] ) || 'moved' !== $entry['did'] ) ) {
					$state = is_dir( $m['to'] ) ? 'in_place' : 'none';
				}
				if ( 'none' === $state ) {
					continue; // Nothing of it on this site.
				}
				$can_undo = $can_undo || self::undoable( $m, $entry );
				$items[]  = array(
					'key'       => $key,
					'label'     => isset( $m['label'] ) ? (string) $m['label'] : $key,
					'from'      => self::short_path( $m['from'] ),
					'to'        => self::short_path( $m['to'] ),
					'state'     => $state,
					'error'     => isset( $entry['error'] ) ? (string) $entry['error'] : '',
					'time'      => isset( $entry['time'] ) ? (int) $entry['time'] : 0,
					'old'       => ! empty( $entry['old'] ) && is_dir( (string) $entry['old'] ),
					'old_until' => ! empty( $entry['old'] ) && isset( $entry['old_until'] ) ? (int) $entry['old_until'] : 0,
					'link'      => is_link( $m['from'] ),
					'total'     => isset( $entry['total'] ) ? (int) $entry['total'] : 0,
					'copied'    => isset( $entry['copied'] ) ? (int) $entry['copied'] : 0,
				);
			}
			return array(
				'items'    => $items,
				'pending'  => self::unfinished(),
				'paused'   => self::paused(),
				'busy'     => (bool) get_option( self::LOCK_OPTION ),
				'can_undo' => $can_undo,
			);
		}

		/**
		 * A path below the WordPress folder, for people.
		 *
		 * @param string $path Absolute path.
		 * @return string
		 */
		private static function short_path( $path ) {
			$root = trailingslashit( wp_normalize_path( ABSPATH ) );
			$path = wp_normalize_path( $path );
			return 0 === strpos( $path, $root ) ? '/' . substr( $path, strlen( $root ) ) : $path;
		}

		// ------------------------------------------------------------------
		// Helpers.
		// ------------------------------------------------------------------

		/**
		 * @return array
		 */
		private static function log() {
			$log = get_option( self::LOG_OPTION, array() );
			return is_array( $log ) ? $log : array();
		}

		/**
		 * Pages that showed the old addresses: drop them from page caches (UiChemy's own, the
		 * host's and Cloudflare's through `uichemy/cache/cleared`, and common cache plugins).
		 *
		 * @return void
		 */
		private static function clear_caches() {
			if ( class_exists( 'UiChemy_Cache_Clear' ) ) {
				UiChemy_Cache_Clear::queue_all( 'storage moved' );
			}
			if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) ) {
				\Elementor\Plugin::$instance->files_manager->clear_cache();
			}
			if ( function_exists( 'wp_cache_clear_cache' ) ) {
				wp_cache_clear_cache();
			}
			if ( function_exists( 'rocket_clean_domain' ) ) {
				rocket_clean_domain();
			}
			if ( function_exists( 'w3tc_flush_all' ) ) {
				w3tc_flush_all();
			}
			if ( function_exists( 'sg_cachepress_purge_everything' ) ) {
				sg_cachepress_purge_everything();
			}
			if ( has_action( 'litespeed_purge_all' ) ) {
				do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed's own hook.
			}
			if ( has_action( 'wpfc_clear_all_cache' ) ) {
				do_action( 'wpfc_clear_all_cache' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WP Fastest Cache's own hook.
			}
			if ( has_action( 'cloudflare_purge_everything' ) ) {
				do_action( 'cloudflare_purge_everything' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The Cloudflare plugin's own hook.
			}
			/**
			 * Fires after UiChemy's folders moved into wp-content/uichemy (or back, after Undo).
			 */
			do_action( 'uichemy/storage/moved' );
		}

		/**
		 * Take the lock (a stale one, older than 15 minutes, is taken over).
		 *
		 * @return bool
		 */
		private static function lock() {
			if ( add_option( self::LOCK_OPTION, time(), '', 'no' ) ) {
				return true;
			}
			$at = (int) get_option( self::LOCK_OPTION, 0 );
			if ( $at && time() - $at > 15 * MINUTE_IN_SECONDS ) {
				update_option( self::LOCK_OPTION, time(), false );
				return true;
			}
			return false;
		}

		/**
		 * @return void
		 */
		private static function unlock() {
			delete_option( self::LOCK_OPTION );
		}
	}
}
