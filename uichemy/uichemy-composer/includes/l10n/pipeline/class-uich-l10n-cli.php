<?php
/**
 * UiChemy Multilingual: `wp uichemy l10n`.
 *
 * Commands:
 *     wp uichemy l10n status [--format=<table|json>]
 *     wp uichemy l10n translate [--post=<id>] [--type=<post|term|option>] [--lang=<code>] [--all] [--sync]
 *     wp uichemy l10n sync
 *     wp uichemy l10n audit [--format=<table|json>] [--fix] [--strings=unused] [--days=<n>]
 *     wp uichemy l10n retranslate [--lang=<code>] [--post=<id>|--type=<t> --id=<id>] [--yes] [--sync]
 *     wp uichemy l10n estimate [--lang=<code>] [--retranslate] [--scan] [--format=<table|json>]
 *     wp uichemy l10n strings [--lang=<code>] [--translate] [--format=<table|json>]
 *     wp uichemy l10n live <post> <lang> [--on|--off|--auto]
 *     wp uichemy l10n override <post> <lang> <uid:key> [--src=<id>|--href=<url>|--hide] [--remove]
 *
 * Registered with the module off too (init_off), so `status` can report why
 * it is off; the other commands need the module running.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Cli' ) ) {

	/**
	 * Manage UiChemy Multilingual translations.
	 */
	class Uich_L10n_Cli {

		/**
		 * Registered?
		 *
		 * @var bool
		 */
		private static $registered = false;

		/**
		 * Statuses of posts that are translated.
		 */
		const STATUSES = array( 'publish', 'future', 'draft', 'pending', 'private' );

		/**
		 * Register while the module is off.
		 *
		 * @return void
		 */
		public static function init_off() {
			self::init();
		}

		/**
		 * Register the command.
		 *
		 * @return void
		 */
		public static function init() {
			if ( self::$registered || ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( 'WP_CLI' ) ) {
				return;
			}
			self::$registered = true;
			WP_CLI::add_command( 'uichemy l10n', __CLASS__ );
		}

		/**
		 * Show the module state: flag, languages, engine, coverage and queue.
		 * Installs the tables when the module is switched on and they are missing.
		 *
		 * ## OPTIONS
		 *
		 * [--format=<format>]
		 * : table or json.
		 * ---
		 * default: table
		 * options:
		 *   - table
		 *   - json
		 * ---
		 *
		 * @param array $args  Positional.
		 * @param array $assoc Options.
		 * @return void
		 */
		public function status( $args, $assoc ) {
			$installed = false;
			if ( Uich_L10n_Core::flag() && ! Uich_L10n_Schema::ready() ) {
				$installed = Uich_L10n_Schema::install();
			}
			$ready  = Uich_L10n_Schema::ready();
			$status = array(
				'flag'      => Uich_L10n_Core::flag(),
				'active'    => Uich_L10n_Core::active(),
				'reason'    => Uich_L10n_Core::reason(),
				'schema'    => (int) Uich_L10n_Languages::get( 'schema' ),
				'tables'    => $ready,
				'installed' => (bool) $installed,
				'default'   => Uich_L10n_Languages::default_language(),
				'languages' => Uich_L10n_Languages::secondary( false ),
				'engine'    => null,
				'coverage'  => array(),
				'queue'     => null,
				// A setting that keeps a language from working (site language, a subsite at its address).
				'warnings'  => Uich_L10n_Languages::setup_warnings(),
			);
			if ( $ready ) {
				self::load();
				$engine             = Uich_L10n_Pipeline::engine();
				$available          = $engine->available();
				$status['engine']   = array(
					'id'        => $engine->id(),
					'available' => true === $available,
					'error'     => is_wp_error( $available ) ? $available->get_error_message() : '',
				);
				$status['coverage'] = Uich_L10n_Queue::coverage();
				$status['queue']    = array(
					'pending_units' => Uich_L10n_Queue::pending_count(),
					'jobs'          => Uich_L10n_Queue::jobs_count(),
					'runner'        => Uich_L10n_Queue::scheduler() ? 'action-scheduler' : 'wp-cron',
					'last_error'    => Uich_L10n_Queue::last_error(),
					'orphan_units'  => array_sum( array_column( Uich_L10n_Queue::orphans(), 'units' ) ),
					// Texts of excluded pages ("Don't translate", address rules): not counted above.
					'excluded'      => Uich_L10n_Queue::excluded_waiting(),
				);
			}
			if ( 'json' === ( isset( $assoc['format'] ) ? $assoc['format'] : 'table' ) ) {
				WP_CLI::line( (string) wp_json_encode( $status, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
				return;
			}
			$yes = function ( $b ) {
				return $b ? 'yes' : 'no';
			};
			WP_CLI::line( sprintf( 'Flag: %s   Running: %s%s', $yes( $status['flag'] ), $yes( $status['active'] ), '' !== $status['reason'] ? ' (' . $status['reason'] . ')' : '' ) );
			WP_CLI::line( sprintf( 'Tables: %s (schema %d)%s', $yes( $ready ), $status['schema'], $installed ? ', installed now' : '' ) );
			WP_CLI::line( sprintf( 'Default language: %s (%s)', $status['default']['code'], $status['default']['locale'] ) );
			foreach ( $status['warnings'] as $warning ) {
				WP_CLI::warning( $warning['message'] );
			}
			if ( $status['engine'] ) {
				WP_CLI::line( sprintf( 'Engine: %s, %s%s', $status['engine']['id'], $status['engine']['available'] ? 'available' : 'unavailable', '' !== $status['engine']['error'] ? ': ' . $status['engine']['error'] : '' ) );
				WP_CLI::line( sprintf( 'Queue: %d units waiting, %d jobs (%s)', $status['queue']['pending_units'], $status['queue']['jobs'], $status['queue']['runner'] ) );
				if ( $status['queue']['last_error'] ) {
					WP_CLI::line( sprintf( 'Last error: %s (%s %d, %s, %s UTC)', $status['queue']['last_error']['message'], $status['queue']['last_error']['type'], $status['queue']['last_error']['id'], $status['queue']['last_error']['lang'], $status['queue']['last_error']['at'] ) );
				}
				if ( $status['queue']['excluded'] ) {
					$parts = array();
					foreach ( $status['queue']['excluded'] as $code => $ex ) {
						$parts[] = sprintf( '%s %d text(s) on %d page(s)', $code, $ex['units'], $ex['pages'] );
					}
					WP_CLI::line( sprintf( 'Not counted (pages set to "Don\'t translate" or matched by an address rule): %s.', implode( ', ', $parts ) ) );
				}
				if ( $status['queue']['orphan_units'] ) {
					WP_CLI::line( sprintf( 'Orphan units (objects that no longer exist, not waiting): %d. Remove them with `wp uichemy l10n audit --fix`.', $status['queue']['orphan_units'] ) );
				}
			}
			$rows = array();
			foreach ( $status['languages'] as $code => $lang ) {
				$cov    = isset( $status['coverage'][ $code ] ) ? $status['coverage'][ $code ] : array();
				$rows[] = array(
					'code'     => $code,
					'locale'   => $lang['locale'],
					'slug'     => $lang['slug'],
					'enabled'  => $yes( ! empty( $lang['enabled'] ) ),
					'pending'  => isset( $cov['pending'] ) ? $cov['pending'] : 0,
					'machine'  => isset( $cov['machine'] ) ? $cov['machine'] : 0,
					'reviewed' => isset( $cov['reviewed'] ) ? $cov['reviewed'] : 0,
					'human'    => isset( $cov['human'] ) ? $cov['human'] : 0,
					'stale'    => isset( $cov['stale'] ) ? $cov['stale'] : 0,
					'review'   => isset( $cov['review'] ) ? $cov['review'] : 0,
					'excluded' => isset( $status['queue']['excluded'][ $code ] ) ? $status['queue']['excluded'][ $code ]['units'] : 0,
				);
			}
			if ( $rows ) {
				WP_CLI\Utils\format_items( 'table', $rows, array_keys( $rows[0] ) );
			} else {
				WP_CLI::line( 'No secondary language yet.' );
			}
		}

		/**
		 * Queue translations, or run them now with --sync.
		 *
		 * ## OPTIONS
		 *
		 * [--post=<id>]
		 * : One post.
		 *
		 * [--type=<type>]
		 * : post, term or option (with --all; with --post only `post`). Checked always. Default: every type.
		 *
		 * [--lang=<code>]
		 * : One language. Default: every enabled secondary language.
		 *
		 * [--all]
		 * : Every source of the type(s).
		 *
		 * [--sync]
		 * : Translate now instead of queueing jobs.
		 *
		 * @param array $args  Positional.
		 * @param array $assoc Options.
		 * @return void
		 */
		public function translate( $args, $assoc ) {
			self::require_active();
			self::require_ai();
			$langs = self::langs( $assoc );
			self::type_arg( $assoc );
			if ( isset( $assoc['post'] ) ) {
				$post_id = self::post_arg( $assoc['post'] );
				// A post in the trash is never translated (its jobs would only be dropped): say so.
				if ( in_array( get_post_status( $post_id ), array( 'trash', 'auto-draft' ), true ) ) {
					WP_CLI::error( sprintf( 'Post %d is in the trash (or an unsaved draft), so it is not translated. Restore it first.', $post_id ) );
				}
				$targets = array( array( 'post', $post_id ) );
			} elseif ( ! empty( $assoc['all'] ) ) {
				$targets = self::sources( isset( $assoc['type'] ) ? (string) $assoc['type'] : '' );
			} else {
				WP_CLI::error( 'Give --post=<id> or --all.' );
				return;
			}
			$sync  = ! empty( $assoc['sync'] );
			$rows  = array();
			// The site owner's (or an Editor's --user) Translate: what it covers is no longer held.
			foreach ( $targets as $target ) {
				Uich_L10n_Units::set_held( (string) $target[0], (int) $target[1], 0, $langs );
			}
			$keyed   = array(
				'sources'  => 0,
				'sections' => 0,
				'failed'   => array(),
			);
			$skip    = ! $sync && ! isset( $assoc['post'] ); // --all queues only where texts wait.
			$queued  = 0;
			$skipped = 0;
			$out_ids = $skip && class_exists( 'Uich_L10n_Exclusions' ) ? array_fill_keys( Uich_L10n_Exclusions::excluded_ids(), true ) : array();
			foreach ( $targets as $target ) {
				list( $type, $id ) = $target;
				$synced            = Uich_L10n_Sync::sync_source( $type, $id, false );
				if ( is_wp_error( $synced ) ) {
					$rows[] = self::row( $type, $id, '', 0, 0, $synced->get_error_message() );
					continue;
				}
				if ( $synced['prepared'] ) {
					++$keyed['sources'];
					$keyed['sections'] += $synced['prepared'];
				}
				if ( $synced['unprepared'] ) {
					$keyed['failed'][] = $type . ' ' . $id;
				}
				$waits = $skip ? ( 'post' === $type && isset( $out_ids[ (int) $id ] ) ? array() : self::waiting( $type, $id ) ) : array();
				foreach ( $langs as $lang ) {
					if ( $skip && empty( $waits[ $lang ] ) ) {
						++$skipped; // No pending or stale text (that is not held) in this language: no job.
						continue;
					}
					if ( $sync ) {
						$run    = Uich_L10n_Queue::run( $type, $id, $lang );
						$rows[] = is_wp_error( $run )
							? self::row( $type, $id, $lang, 0, 0, $run->get_error_message() )
							: self::row( $type, $id, $lang, $run['translated'], $run['pending'], $run['error'] );
					} else {
						Uich_L10n_Queue::enqueue( $type, $id, $lang );
						++$queued;
						$rows[] = self::row( $type, $id, $lang, 0, $skip ? $waits[ $lang ] : $synced['units'], 'queued' );
					}
				}
			}
			if ( $rows ) {
				WP_CLI\Utils\format_items( 'table', $rows, array_keys( $rows[0] ) );
			}
			$errors = count(
				array_filter(
					array_column( $rows, 'note' ),
					function ( $n ) {
						return '' !== $n && 'queued' !== $n;
					}
				)
			);
			self::report_keys( $keyed );
			if ( $skip ) {
				WP_CLI::line( sprintf( 'Queued %d job(s); skipped %d object/language pair(s) with nothing waiting.', $queued, $skipped ) );
			}
			WP_CLI::success( sprintf( '%d object(s), %d language(s)%s.', count( $targets ), count( $langs ), $errors ? ", {$errors} with a note" : '' ) );
		}

		/**
		 * Texts of one object waiting for the AI, per language: pending or stale,
		 * and not held for an Editor (what the sweep would queue).
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @return array<string,int> lang => units.
		 */
		private static function waiting( $type, $id ) {
			global $wpdb;
			$table = Uich_L10n_Schema::units_table();
			$free  = Uich_L10n_Units::holds() ? ' AND held = 0' : '';
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT lang, COUNT(*) AS n FROM {$table} WHERE object_type = %s AND object_id = %d AND state IN ('pending','stale'){$free} GROUP BY lang", (string) $type, (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
			$out   = array();
			foreach ( (array) $rows as $row ) {
				$out[ (string) $row['lang'] ] = (int) $row['n'];
			}
			return $out;
		}

		/**
		 * Say how many sources got translation keys before they were read.
		 *
		 * @param array $keyed { sources, sections, failed[] }.
		 * @return void
		 */
		private static function report_keys( array $keyed ) {
			WP_CLI::line( sprintf( 'Prepared translation keys: %d source(s), %d section(s).', $keyed['sources'], $keyed['sections'] ) );
			if ( $keyed['failed'] ) {
				WP_CLI::warning( sprintf( 'Could not key every section of: %s. See `wp uichemy l10n audit`.', implode( ', ', $keyed['failed'] ) ) );
			}
		}

		/**
		 * Re-hash every source, mark changed units stale and queue jobs.
		 *
		 * @param array $args  Positional.
		 * @param array $assoc Options.
		 * @return void
		 */
		public function sync( $args, $assoc ) {
			self::require_active();
			$totals = array(
				'objects' => 0,
				'stale'   => 0,
				'review'  => 0,
				'queued'  => 0,
			);
			$keyed  = array(
				'sources'  => 0,
				'sections' => 0,
				'failed'   => array(),
			);
			foreach ( self::sources( '' ) as $target ) {
				$synced = Uich_L10n_Sync::sync_source( $target[0], $target[1], true );
				if ( is_wp_error( $synced ) ) {
					continue;
				}
				if ( $synced['prepared'] ) {
					++$keyed['sources'];
					$keyed['sections'] += $synced['prepared'];
				}
				if ( $synced['unprepared'] ) {
					$keyed['failed'][] = $target[0] . ' ' . $target[1];
				}
				++$totals['objects'];
				$totals['stale']  += $synced['stale'];
				$totals['review'] += $synced['review'];
				$totals['queued'] += $synced['queued'];
			}
			self::report_keys( $keyed );
			WP_CLI::success( sprintf( '%d objects: %d units now stale, %d need review, %d new units queued.', $totals['objects'], $totals['stale'], $totals['review'], $totals['queued'] ) );
		}

		/**
		 * Find problems: invalid keys, stored units whose key is no longer in
		 * the source, units of objects that no longer exist, Composer sections
		 * without translation keys (--fix never deletes posts).
		 *
		 * ## OPTIONS
		 *
		 * [--format=<format>]
		 * : table or json.
		 * ---
		 * default: table
		 * options:
		 *   - table
		 *   - json
		 * ---
		 *
		 * [--fix]
		 * : Remove the units of objects that no longer exist, units whose key
		 * is no longer in their source (a person's text is kept), string
		 * "where seen" paths of another language, re-translate marks
		 * on pages that are not translated (their values are kept), and UiChemy
		 * choice-label units, which are never shown (a person's text is kept),
		 * and safety-net strings whose text is an image's alt text, caption or
		 * title, recorded by older versions (`strings_attachment_text`; a person's text
		 * is kept).
		 *
		 * [--strings=<which>]
		 * : Also check safety-net strings. `unused`: strings never translated
		 * that were recorded more than --days days ago (--fix removes them; a
		 * string still on the site is recorded again on its next view).
		 * ---
		 * options:
		 *   - unused
		 * ---
		 *
		 * [--days=<n>]
		 * : Age for --strings=unused.
		 * ---
		 * default: 30
		 * ---
		 *
		 * @param array $args  Positional.
		 * @param array $assoc Options.
		 * @return void
		 */
		public function audit( $args, $assoc ) {
			global $wpdb;
			$days = isset( $assoc['days'] ) ? (string) $assoc['days'] : '30';
			if ( ! ctype_digit( $days ) || (int) $days < 1 ) {
				WP_CLI::error( '--days takes a whole number of days, 1 or more.' );
			}
			$assoc['days'] = (int) $days;
			self::require_active();
			$rows  = array();
			$add   = function ( $check, $type, $id, $lang, $detail ) use ( &$rows ) {
				$rows[] = array(
					'check'  => $check,
					'type'   => $type,
					'id'     => (int) $id,
					'lang'   => $lang,
					'detail' => $detail,
				);
			};
			$units = Uich_L10n_Schema::units_table();

			// A setting that keeps a language from working: the site language is one of the added languages, or a subsite sits at a language's address.
			foreach ( Uich_L10n_Languages::setup_warnings() as $warning ) {
				$add( $warning['code'], 'site', 0, $warning['lang'], $warning['message'] );
			}

			$fix   = ! empty( $assoc['fix'] );
			$gone  = array();
			$fixed = 0;
			foreach ( Uich_L10n_Queue::orphans() as $orphan ) {
				$gone[ $orphan['type'] . ':' . $orphan['id'] ] = true;
				if ( $fix ) {
					Uich_L10n_Units::delete_object( $orphan['type'], $orphan['id'] );
					$fixed += $orphan['units'];
				}
				$add( 'orphan_units', $orphan['type'], $orphan['id'], '', sprintf( '%d unit(s) of a %s that no longer exists%s', $orphan['units'], $orphan['type'], $fix ? ' (removed)' : ' (--fix removes them)' ) );
			}

			$objects = array();
			foreach ( (array) $wpdb->get_results( "SELECT DISTINCT object_type, object_id, ukey FROM {$units}", ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( isset( $gone[ $row['object_type'] . ':' . $row['object_id'] ] ) ) {
					continue;
				}
				if ( ! Uich_L10n_Unit_Key::is_valid( (string) $row['ukey'] ) ) {
					$add( 'invalid_key', $row['object_type'], $row['object_id'], '', (string) $row['ukey'] );
					continue;
				}
				$objects[ $row['object_type'] . ':' . $row['object_id'] ][] = (string) $row['ukey'];
			}
			$pruned = 0;
			foreach ( $objects as $ref => $keys ) {
				list( $type, $id ) = explode( ':', $ref );
				if ( 'string' === $type ) {
					continue; // Safety-net strings have no source object.
				}
				$current = Uich_L10n_Pipeline::extract( $type, (int) $id );
				if ( is_wp_error( $current ) ) {
					$add( 'untranslated_units', $type, $id, '', $current->get_error_message() . ' (the object exists; its units are kept)' );
					continue;
				}
				if ( 'option' === $type ) {
					// UiChemy choice labels have their own check below.
					$keys = array_values(
						array_filter(
							$keys,
							function ( $key ) {
								return ! Uich_L10n_Extract_Option::skipped( $key );
							}
						)
					);
				}
				$gone = array_values( array_diff( $keys, array_keys( $current ) ) );
				if ( $gone ) {
					$done = $fix ? Uich_L10n_Sync::prune( $type, (int) $id, $current ) : null;
					if ( $done ) {
						$pruned += $done['deleted'];
					}
					$add(
						'units_without_source',
						$type,
						$id,
						'',
						count( $gone ) . ' key(s), e.g. ' . $gone[0] . ( $done
							? sprintf( ' (%d unit(s) removed, %d kept as a person\'s text)', $done['deleted'], $done['to_human'] )
							: ' (never translated again; --fix removes them, a person\'s text is kept)' )
					);
				}
			}
			$contexts = $fix ? Uich_L10n_Strings::clean_contexts() : 0;

			// UiChemy choice labels: never displayed (UiChemy's Twig prints the
			// stored key), so no longer extracted; --fix removes the stored ones. A
			// person's text is kept (it is shown again once labels can be printed).
			$choices = self::hidden_choice_labels( $fix );
			if ( $choices['rows'] ) {
				$add(
					'choice_labels_hidden',
					'option',
					0,
					'',
					sprintf(
						'%d UiChemy choice label unit(s) (lbl:ch:uichemy:*): never shown, UiChemy prints the stored choice%s',
						$choices['rows'],
						$fix ? sprintf( ' (%d removed, %d kept as a person\'s text)', $choices['deleted'], $choices['rows'] - $choices['deleted'] ) : ' (--fix removes them; a person\'s text is kept)'
					)
				);
			}

			// Safety-net strings recorded from an image's alt text, caption or title by older versions:
			// attachment text is media, the safety net never applies them now. --fix removes
			// them; a person's text is kept.
			$media_strings = self::attachment_strings( $fix );
			foreach ( $media_strings as $lang => $counts ) {
				$add(
					'strings_attachment_text',
					'string',
					0,
					$lang,
					sprintf(
						'%d safety-net string(s) whose text is an image\'s alt text, caption or title (translated with the media, never shown as strings)%s',
						$counts['rows'],
						$fix ? sprintf( ' (%d removed, %d kept as a person\'s text)', $counts['deleted'], $counts['rows'] - $counts['deleted'] ) : ' (--fix removes them; a person\'s text is kept)'
					)
				);
			}

			$unused = array();
			if ( isset( $assoc['strings'] ) && 'unused' === $assoc['strings'] ) {
				$days   = (int) $assoc['days'];
				$unused = Uich_L10n_Strings::unused( $days, $fix );
				foreach ( $unused as $lang => $n ) {
					$add( 'unused_strings', 'string', 0, $lang, sprintf( '%d string(s) never translated, recorded more than %d day(s) ago%s', $n, $days, $fix ? ' (removed)' : ' (--fix removes them)' ) );
				}
			}

			// Pages set to "Don't translate" (flag or address rule): their units never wait or count;
			// --fix turns re-translate marks back to the current translation.
			$unmarked = 0;
			foreach ( Uich_L10n_Units::excluded_work( $fix ) as $work ) {
				$unmarked += $work['unmarked'];
				$add(
					'excluded_units',
					$work['type'],
					$work['id'],
					$work['lang'],
					sprintf( '%d waiting, %d marked for re-translation on a page that is not translated; not counted%s', $work['pending'], $work['stale'], $fix ? sprintf( ' (%d set back to their current translation)', $work['unmarked'] ) : ' (--fix sets re-translate marks back; values are kept)' )
				);
			}

			foreach ( self::sources( 'post' ) as $target ) {
				if ( Uich_L10n_Languages::MEDIA_TYPE === get_post_type( $target[1] ) ) {
					continue; // Attachments have no sections.
				}
				$unkeyed = Uich_L10n_Pipeline::unkeyed_sections( $target[1] );
				if ( $unkeyed ) {
					$add( 'unkeyed_sections', 'post', $target[1], '', sprintf( '%d section(s) without translation keys, e.g. %s (translate/sync adds them)', count( $unkeyed ), $unkeyed[0]['uid'] ) );
				}
			}

			if ( 'json' === ( isset( $assoc['format'] ) ? $assoc['format'] : 'table' ) ) {
				WP_CLI::line( (string) wp_json_encode( $rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
				return;
			}
			if ( $rows ) {
				WP_CLI\Utils\format_items( 'table', $rows, array( 'check', 'type', 'id', 'lang', 'detail' ) );
			}
			if ( $fix ) {
				WP_CLI::line( sprintf( 'Removed %d orphan unit(s).', $fixed ) );
				WP_CLI::line( sprintf( 'Removed %d unit(s) whose text is no longer in its source.', $pruned ) );
				WP_CLI::line( sprintf( 'Removed %d UiChemy choice label unit(s).', $choices['deleted'] ) );
				WP_CLI::line( sprintf( 'Cleared %d string "where seen" path(s) of another language.', $contexts ) );
				WP_CLI::line( sprintf( 'Set %d re-translate mark(s) on excluded pages back to their current translation.', $unmarked ) );
				WP_CLI::line( sprintf( 'Removed %d safety-net string(s) of image text.', array_sum( wp_list_pluck( $media_strings, 'deleted' ) ) ) );
				if ( isset( $assoc['strings'] ) ) {
					WP_CLI::line( sprintf( 'Removed %d unused string(s).', array_sum( $unused ) ) );
				}
			}
			WP_CLI::success( sprintf( '%d finding(s).', count( $rows ) ) );
		}

		/**
		 * Re-translate machine translations with the current style.
		 * Texts a person wrote or approved (human, review, reviewed, memory) and
		 * texts never translated are kept. Shows the estimate and asks first.
		 *
		 * ## OPTIONS
		 *
		 * [--lang=<code>]
		 * : One language. Default: every language.
		 *
		 * [--post=<id>]
		 * : One post.
		 *
		 * [--type=<type>]
		 * : post, term, option or string (with --id for one object).
		 *
		 * [--id=<id>]
		 * : Object ID (with --type).
		 *
		 * [--yes]
		 * : Do not ask.
		 *
		 * [--sync]
		 * : Translate now instead of queueing jobs.
		 *
		 * @param array $args  Positional.
		 * @param array $assoc Options.
		 * @return void
		 */
		public function retranslate( $args, $assoc ) {
			self::require_active();
			self::require_ai();
			$scope = self::scope_from( $assoc );
			$plan  = Uich_L10n_Queue::retranslate( $scope, false );
			self::print_estimate( $plan['estimate'], 'Machine translations to translate again' );
			if ( 0 === (int) $plan['estimate']['units'] ) {
				WP_CLI::success( 'Nothing to re-translate.' );
				return;
			}
			WP_CLI::confirm( 'Re-translate them? Texts you or your team edited are kept.', $assoc );
			Uich_L10n_Units::release_scope( Uich_L10n_Queue::scope( $scope ), true ); // The owner's Re-translate: no longer held.
			if ( empty( $assoc['sync'] ) ) {
				$done = Uich_L10n_Queue::retranslate( $scope, true );
				WP_CLI::success( sprintf( '%d text(s) marked; %s.', $done['marked'], $done['fanout']['deferred'] ? 'jobs are being queued in the background' : $done['fanout']['queued'] . ' job(s) queued' ) );
				return;
			}
			$marks  = array();
			$marked = Uich_L10n_Units::mark_retranslate( Uich_L10n_Queue::scope( $scope ), $marks );
			if ( $marked > 0 ) {
				Uich_L10n_Runs::start( 'retranslate', Uich_L10n_Queue::scope( $scope ), $marked, $plan['estimate'], $marks );
			}
			$rows  = array();
			$after = '';
			do {
				$page = Uich_L10n_Units::objects( Uich_L10n_Queue::scope( $scope ), array( 'stale' ), $after, Uich_L10n_Queue::FANOUT_PAGE );
				foreach ( $page['objects'] as $obj ) {
					if ( ! Uich_L10n_Languages::is_secondary( $obj['lang'] ) ) {
						continue;
					}
					$run    = Uich_L10n_Queue::run( $obj['type'], $obj['id'], $obj['lang'] );
					$rows[] = is_wp_error( $run )
						? self::row( $obj['type'], $obj['id'], $obj['lang'], 0, 0, $run->get_error_message() )
						: self::row( $obj['type'], $obj['id'], $obj['lang'], $run['translated'], $run['pending'], $run['error'] );
				}
				$after = $page['next'];
			} while ( '' !== $after );
			if ( $rows ) {
				WP_CLI\Utils\format_items( 'table', $rows, array_keys( $rows[0] ) );
			}
			WP_CLI::success( sprintf( '%d text(s) marked, %d object(s) translated again.', $marked, count( $rows ) ) );
		}

		/**
		 * Count what is waiting for a translation: texts, characters, words and
		 * the AI calls it takes.
		 *
		 * ## OPTIONS
		 *
		 * [--lang=<code>]
		 * : One language.
		 *
		 * [--retranslate]
		 * : Estimate re-translating machine translations instead.
		 *
		 * [--scan]
		 * : First read every source (keys, sources, units queued; no job), so a
		 * site never translated is counted.
		 *
		 * [--format=<format>]
		 * : table or json.
		 * ---
		 * default: table
		 * options:
		 *   - table
		 *   - json
		 * ---
		 *
		 * @param array $args  Positional.
		 * @param array $assoc Options.
		 * @return void
		 */
		public function estimate( $args, $assoc ) {
			self::require_active();
			$scanned = 0;
			if ( ! empty( $assoc['scan'] ) ) {
				foreach ( self::sources( '' ) as $target ) {
					$synced = Uich_L10n_Sync::sync_source( $target[0], $target[1], false );
					if ( ! is_wp_error( $synced ) ) {
						++$scanned;
					}
				}
			}
			$scope = array();
			if ( isset( $assoc['lang'] ) ) {
				$scope['lang'] = self::langs( $assoc )[0];
			}
			$states   = ! empty( $assoc['retranslate'] ) ? array( 'machine' ) : array( 'pending', 'stale' );
			$size     = Uich_L10n_Units::chars( $scope, $states );
			$estimate = array(
				'units'   => (int) $size['units'],
				'chars'   => (int) $size['chars'],
				'calls'   => isset( $size['calls'] ) ? (int) $size['calls'] : 0,
				'unknown' => (int) $size['unknown'],
			);
			if ( 'json' === ( isset( $assoc['format'] ) ? $assoc['format'] : 'table' ) ) {
				WP_CLI::line( (string) wp_json_encode( $estimate + array( 'scanned' => $scanned ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
				return;
			}
			if ( $scanned ) {
				WP_CLI::line( sprintf( 'Scanned %d source(s).', $scanned ) );
			}
			self::print_estimate( $estimate, ! empty( $assoc['retranslate'] ) ? 'Machine translations to translate again' : 'Texts waiting for a translation' );
		}

		/**
		 * Safety-net strings per language; --translate runs their
		 * jobs now instead of waiting for the queue.
		 *
		 * ## OPTIONS
		 *
		 * [--lang=<code>]
		 * : One language.
		 *
		 * [--translate]
		 * : Translate the waiting strings now.
		 *
		 * [--format=<format>]
		 * : table or json.
		 * ---
		 * default: table
		 * options:
		 *   - table
		 *   - json
		 * ---
		 *
		 * @param array $args  Positional.
		 * @param array $assoc Options.
		 * @return void
		 */
		public function strings( $args, $assoc ) {
			self::require_active();
			$langs = self::langs( $assoc );
			$done  = array();
			if ( ! empty( $assoc['translate'] ) ) {
				self::require_ai();
				foreach ( $langs as $lang ) {
					$done[ $lang ] = 0;
					$stuck         = '';
					for ( $i = 0; $i < 50 && Uich_L10n_Strings::waiting( $lang, 1 ); $i++ ) {
						$run = Uich_L10n_Queue::run( 'string', 0, $lang );
						// Strings refused several times wait for a person; the others go on.
						$stuck = ! is_wp_error( $run ) && 0 === strpos( (string) $run['error'], 'uich_l10n_strings_refused' ) ? $run['error'] : '';
						if ( is_wp_error( $run ) || ( '' !== $run['error'] && '' === $stuck ) || 0 === (int) $run['translated'] ) {
							if ( ! is_wp_error( $run ) && '' !== $run['error'] ) {
								WP_CLI::warning( $lang . ': ' . $run['error'] );
							} elseif ( is_wp_error( $run ) ) {
								WP_CLI::warning( $lang . ': ' . $run->get_error_message() );
							}
							$stuck = '';
							break;
						}
						$done[ $lang ] += (int) $run['translated'];
					}
					if ( '' !== $stuck ) {
						WP_CLI::warning( $lang . ': ' . $stuck );
					}
				}
			}
			$rows = array();
			foreach ( $langs as $lang ) {
				$states = Uich_L10n_Units::count(
					array(
						'type' => 'string',
						'lang' => $lang,
					)
				);
				$rows[] = array(
					'lang'       => $lang,
					'strings'    => $states,
					'waiting'    => Uich_L10n_Units::count(
						array(
							'type' => 'string',
							'lang' => $lang,
						),
						array( 'pending', 'stale' )
					),
					'translated' => Uich_L10n_Units::count(
						array(
							'type' => 'string',
							'lang' => $lang,
						),
						Uich_L10n_Units::VISIBLE
					),
					'now'        => isset( $done[ $lang ] ) ? $done[ $lang ] : 0,
				);
			}
			if ( 'json' === ( isset( $assoc['format'] ) ? $assoc['format'] : 'table' ) ) {
				WP_CLI::line( (string) wp_json_encode( $rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
				return;
			}
			WP_CLI\Utils\format_items( 'table', $rows, array( 'lang', 'strings', 'waiting', 'translated', 'now' ) );
		}

		/**
		 * The scope of --lang, --post, --type/--id.
		 *
		 * @param array $assoc Options.
		 * @return array { lang?, type?, id? }
		 */
		private static function scope_from( array $assoc ) {
			$scope = array();
			if ( isset( $assoc['lang'] ) ) {
				if ( null === Uich_L10n_Languages::language( (string) $assoc['lang'], false ) || Uich_L10n_Languages::is_default( (string) $assoc['lang'] ) ) {
					WP_CLI::error( 'Unknown language: ' . $assoc['lang'] );
				}
				$scope['lang'] = (string) $assoc['lang'];
			}
			self::type_arg( $assoc );
			if ( isset( $assoc['post'] ) ) {
				$scope['type'] = 'post';
				$scope['id']   = self::post_arg( $assoc['post'] );
			} elseif ( isset( $assoc['type'] ) ) {
				$scope['type'] = (string) $assoc['type'];
				if ( isset( $assoc['id'] ) ) {
					$scope['id'] = (int) $assoc['id'];
				}
			}
			return $scope;
		}

		/**
		 * Print an estimate.
		 *
		 * @param array  $estimate { units, chars, calls? }.
		 * @param string $what     What is counted.
		 * @return void
		 */
		private static function print_estimate( array $estimate, $what ) {
			WP_CLI::line( sprintf( '%s: %d (%d characters, about %d words), %d AI call(s).', $what, (int) $estimate['units'], (int) $estimate['chars'], (int) round( (int) $estimate['chars'] / 6 ), isset( $estimate['calls'] ) ? (int) $estimate['calls'] : 0 ) );
		}

		/**
		 * The stored UiChemy choice-label units and, with $fix, their
		 * removal: pending, machine, stale and reviewed rows are deleted, review
		 * rows become a person's text, human rows are kept
		 * (Uich_L10n_Units::prune()).
		 *
		 * @param bool $fix Remove them.
		 * @return array{rows:int,deleted:int}
		 */
		public static function hidden_choice_labels( $fix = false ) {
			global $wpdb;
			$table = Uich_L10n_Schema::units_table();
			$rows  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE object_type = 'option' AND object_id = 0 AND ukey LIKE %s", $wpdb->esc_like( Uich_L10n_Extract_Option::UICHEMY_CHOICES ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$out   = array(
				'rows'    => $rows,
				'deleted' => 0,
			);
			if ( $fix && $rows ) {
				// 'lbl:' is never a key: the list "every current key" holds none of them.
				$done           = Uich_L10n_Units::prune( 'option', 0, array( 'lbl:' ), Uich_L10n_Extract_Option::UICHEMY_CHOICES );
				$out['deleted'] = (int) $done['deleted'];
			}
			return $out;
		}

		/**
		 * Stop unless the module runs.
		 *
		 * @return void
		 */
		private static function require_active() {
			if ( ! Uich_L10n_Core::active() ) {
				WP_CLI::error( sprintf( 'UiChemy Multilingual is not running (%s). See `wp uichemy l10n status`.', Uich_L10n_Core::reason() ) );
			}
			self::load();
		}

		/**
		 * Stop when the command runs as a user who may not start AI translation (`--user` of an
		 * Author or a Shop manager; without --user WP-CLI runs as the site owner, no user).
		 *
		 * @return void
		 */
		private static function require_ai() {
			if ( ! Uich_L10n_Core::may_start_ai() ) {
				WP_CLI::error( 'Only Editors and Administrators can translate with AI (capability uichemy_l10n_ai_translate).' );
			}
		}

		/**
		 * Load the pipeline classes (the module may be off, so nothing loaded them).
		 *
		 * @return void
		 */
		private static function load() {
			require_once __DIR__ . '/class-uich-l10n-pipeline.php';
			Uich_L10n_Pipeline::load();
		}

		/**
		 * Languages to work on.
		 *
		 * @param array $assoc Options.
		 * @return string[]
		 */
		private static function langs( array $assoc ) {
			if ( isset( $assoc['lang'] ) ) {
				if ( ! Uich_L10n_Languages::is_secondary( (string) $assoc['lang'] ) ) {
					WP_CLI::error( 'Unknown or disabled language: ' . $assoc['lang'] );
				}
				return array( (string) $assoc['lang'] );
			}
			$langs = array_keys( Uich_L10n_Languages::secondary() );
			if ( ! $langs ) {
				WP_CLI::error( 'No enabled secondary language.' );
			}
			return $langs;
		}

		/**
		 * Check --type whenever it is given: one of the unit types, and `post` alone
		 * with --post. Else the command stops.
		 *
		 * @param array $assoc Options.
		 * @return void
		 */
		private static function type_arg( array $assoc ) {
			if ( ! isset( $assoc['type'] ) ) {
				return;
			}
			$type = (string) $assoc['type'];
			if ( ! in_array( $type, Uich_L10n_Units::TYPES, true ) ) {
				WP_CLI::error( 'Unknown type: ' . $type . ' (post, term, option or string).' );
			}
			if ( isset( $assoc['post'] ) && 'post' !== $type ) {
				WP_CLI::error( '--post takes a post: leave out --type or give --type=post.' );
			}
		}

		/**
		 * A --post value: the ID of a post that exists, else the command stops.
		 *
		 * @param mixed $value Value.
		 * @return int
		 */
		private static function post_arg( $value ) {
			$id = ctype_digit( (string) $value ) ? (int) $value : 0;
			if ( $id <= 0 || ! get_post( $id ) ) {
				WP_CLI::error( 'No post with ID ' . $value . '.' );
			}
			return $id;
		}

		/**
		 * Every translated source: array( type, id ).
		 *
		 * @param string $only post | term | option | '' for all.
		 * @return array[]
		 */
		private static function sources( $only ) {
			global $wpdb;
			$out = array();
			if ( '' === $only || 'post' === $only ) {
				$types = array_values( array_unique( array_merge( Uich_L10n_Languages::post_types(), Uich_L10n_Languages::overlay_post_types() ) ) );
				if ( $types ) {
					$in_t = implode( ',', array_fill( 0, count( $types ), '%s' ) );
					$in_s = implode( ',', array_fill( 0, count( self::STATUSES ), '%s' ) );
					$ids  = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ({$in_t}) AND post_status IN ({$in_s}) ORDER BY ID", array_merge( $types, self::STATUSES ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					foreach ( (array) $ids as $id ) {
						$out[] = array( 'post', (int) $id );
					}
				}
				foreach ( Uich_L10n_Languages::global_widget_sources( self::STATUSES ) as $id ) {
					$out[] = array( 'post', (int) $id );
				}
				// Attachments with an alt text or a caption, while media is translated.
				if ( class_exists( 'Uich_L10n_Extract_Media' ) ) {
					$after = 0;
					do {
						$page = Uich_L10n_Extract_Media::ids( $after, 500 );
						foreach ( $page as $id ) {
							$out[] = array( 'post', (int) $id );
						}
						$after = $page ? (int) end( $page ) : 0;
					} while ( count( $page ) === 500 ); // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- $page is re-read each pass.
				}
			}
			if ( '' === $only || 'term' === $only ) {
				$taxonomies = Uich_L10n_Languages::taxonomies();
				$terms      = $taxonomies ? get_terms(
					array(
						'taxonomy'   => $taxonomies,
						'hide_empty' => false,
						'fields'     => 'ids',
					)
				) : array();
				foreach ( is_array( $terms ) ? $terms : array() as $id ) {
					$out[] = array( 'term', (int) $id );
				}
			}
			if ( '' === $only || 'option' === $only ) {
				$out[] = array( 'option', 0 );
			}
			return $out;
		}

		/**
		 * Safety-net strings whose text is the alt text, caption or title of an
		 * attachment, recorded by older versions; now the safety net treats
		 * attachment text as media and never applies a string to it, whether
		 * media translation is on or off. Matched the way the safety net knows
		 * the text (tags stripped, canonical form; the texturized form too, as a
		 * title prints). Strings are read once (at most MAX_TOTAL per language),
		 * attachments in pages of 1000.
		 *
		 * @param bool $delete Remove the rows a person did not write (pending, machine, stale).
		 * @return array<string,array{rows:int,deleted:int}> lang => counts.
		 */
		public static function attachment_strings( $delete = false ) {
			global $wpdb;
			if ( ! Uich_L10n_Schema::current() ) {
				return array();
			}
			$table   = Uich_L10n_Schema::units_table();
			$strings = array_flip( (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT ukey FROM {$table} WHERE object_type = %s AND object_id = 0", Uich_L10n_Strings::TYPE ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! $strings ) {
				return array();
			}
			$found = array();
			$after = 0;
			do {
				$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"SELECT p.ID, p.post_title, p.post_excerpt, m.meta_value AS alt FROM {$wpdb->posts} p
						 LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
						 WHERE p.post_type = 'attachment' AND p.ID > %d ORDER BY p.ID LIMIT 1000",
						'_wp_attachment_image_alt',
						$after
					),
					ARRAY_A
				);
				foreach ( $rows as $row ) {
					$after = max( $after, (int) $row['ID'] );
					foreach ( array( $row['post_title'], $row['post_excerpt'], $row['alt'] ) as $text ) {
						if ( ! is_string( $text ) || '' === trim( $text ) ) {
							continue;
						}
						foreach ( array( $text, wptexturize( $text ) ) as $form ) {
							$key = Uich_L10n_Unit_Key::string_key( Uich_L10n_Strings::canonical( wp_strip_all_tags( $form ) ) );
							if ( '' !== $key && isset( $strings[ $key ] ) ) {
								$found[ $key ] = true;
							}
						}
					}
				}
			} while ( count( $rows ) === 1000 ); // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- $rows is re-read each pass.
			if ( ! $found ) {
				return array();
			}
			$out  = array();
			$keys = array_keys( $found );
			foreach ( array_chunk( $keys, 200 ) as $chunk ) {
				$in   = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
				$args = array_merge( array( Uich_L10n_Strings::TYPE ), $chunk );
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT lang, state FROM {$table} WHERE object_type = %s AND object_id = 0 AND ukey IN ({$in})", $args ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$lang = (string) $row['lang'];
					if ( ! isset( $out[ $lang ] ) ) {
						$out[ $lang ] = array(
							'rows'    => 0,
							'deleted' => 0,
						);
					}
					++$out[ $lang ]['rows'];
					if ( $delete && in_array( (string) $row['state'], Uich_L10n_Units::MACHINE_WRITABLE, true ) ) {
						++$out[ $lang ]['deleted'];
					}
				}
				if ( $delete ) {
					$states = Uich_L10n_Units::MACHINE_WRITABLE;
					$in_s   = implode( ',', array_fill( 0, count( $states ), '%s' ) );
					$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE object_type = %s AND object_id = 0 AND ukey IN ({$in}) AND state IN ({$in_s})", array_merge( $args, $states ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				}
			}
			if ( $delete ) {
				Uich_L10n_Units::flush( Uich_L10n_Strings::TYPE, 0 );
			}
			ksort( $out );
			return $out;
		}

		/**
		 * Set or remove a per-language override of a keyed Composer element:
		 * another image, another link, or hidden.
		 *
		 * ## OPTIONS
		 *
		 * <post>
		 * : Source post ID.
		 *
		 * <lang>
		 * : Secondary language code.
		 *
		 * <key>
		 * : "img:{attachment ID}" (a Composer image), "t:{text hash}" (a Composer element, by its text),
		 * "{section uid}:_section" (a whole section), "wp-img:{attachment ID}" (every block of an image) or "wp-img:{attachment ID}-{n}" (its nth block).
		 *
		 * [--src=<attachment_id>]
		 * : Image attachment ID.
		 *
		 * [--href=<url>]
		 * : http(s) address on this site, or a path.
		 *
		 * [--hide]
		 * : Hide the element in that language.
		 *
		 * [--remove]
		 * : Remove the override(s) named by --src/--href/--hide (any value).
		 *
		 * @param array $args  Positional.
		 * @param array $assoc Options.
		 * @return void
		 */
		public function override( $args, $assoc ) {
			self::require_active();
			list( $post, $lang, $key ) = array_pad( $args, 3, '' );
			$parts                     = explode( ':', (string) $key, 2 );
			if ( 2 !== count( $parts ) ) {
				WP_CLI::error( 'Give the key as "{section uid}:{element key}".' );
				return;
			}
			$done = 0;
			foreach ( array( 'src', 'href', 'hide' ) as $attr ) {
				if ( ! isset( $assoc[ $attr ] ) ) {
					continue;
				}
				$raw = ! empty( $assoc['remove'] ) ? null : ( 'hide' === $attr ? '1' : $assoc[ $attr ] );
				if ( null !== $raw && 'hide' !== $attr ) {
					// The page shows another image only on an <img>, another link only on an <a>.
					$tag  = self::element_tag( (int) $post, $parts[0], $parts[1] );
					$want = 'src' === $attr ? 'img' : 'a';
					if ( '' !== $tag && $want !== $tag ) {
						WP_CLI::error( sprintf( 'This element is a <%s>: --%s works on an <%s> element only.', $tag, $attr, $want ) );
						return;
					}
					$clean = 'href' === $attr ? Uich_L10n_Overrides::validate( 'href', $raw ) : '';
					if ( is_string( $clean ) && '' !== $clean && ! self::href_exists( $clean ) ) {
						WP_CLI::error( 'No page on this site at ' . $clean . '. Give the address of a page that exists.' );
						return;
					}
				}
				$ok  = Uich_L10n_Overrides::set( (int) $post, (string) $lang, $parts[0], $parts[1], $attr, $raw, get_current_user_id() );
				if ( is_wp_error( $ok ) ) {
					WP_CLI::error( $ok->get_error_message() );
					return;
				}
				++$done;
			}
			$done ? WP_CLI::success( sprintf( '%d override(s) %s.', $done, empty( $assoc['remove'] ) ? 'stored' : 'removed' ) ) : WP_CLI::error( 'Give --src, --href or --hide.' );
		}

		/**
		 * Per-language live state of a page. By default a page is live in a
		 * language when it is published and its
		 * title is translated there; --on / --off decide instead, --auto goes back
		 * to the default. A post that is not live is served with the source text,
		 * noindex, and left out of hreflang and the sitemaps.
		 *
		 * ## OPTIONS
		 *
		 * <post>
		 * : Source post ID.
		 *
		 * <lang>
		 * : Secondary language code.
		 *
		 * [--on]
		 * : Live.
		 *
		 * [--off]
		 * : Not live.
		 *
		 * [--auto]
		 * : The default rule.
		 *
		 * @param array $args  Positional.
		 * @param array $assoc Options.
		 * @return void
		 */
		public function live( $args, $assoc ) {
			self::require_active();
			list( $post, $lang ) = array_pad( $args, 2, '' );
			$post                = (int) $post;
			if ( 'posts' !== Uich_L10n_Languages::mode_for_post( $post ) || ! Uich_L10n_Languages::is_secondary( (string) $lang ) ) {
				WP_CLI::error( 'Give a translated page, post or CPT and a secondary language.' );
				return;
			}
			if ( get_current_user_id() && ! current_user_can( 'edit_post', $post ) ) {
				WP_CLI::error( 'This user cannot edit the post.' );
				return;
			}
			if ( count( array_filter( array( ! empty( $assoc['on'] ), ! empty( $assoc['off'] ), ! empty( $assoc['auto'] ) ) ) ) > 1 ) {
				WP_CLI::error( 'Give only one of --on, --off or --auto.' );
				return;
			}
			if ( ! empty( $assoc['auto'] ) ) {
				Uich_L10n_Overlay_Posts::set_live( $post, (string) $lang, null );
			} elseif ( ! empty( $assoc['on'] ) || ! empty( $assoc['off'] ) ) {
				Uich_L10n_Overlay_Posts::set_live( $post, (string) $lang, empty( $assoc['off'] ) ? 1 : 0 );
			}
			$live = Uich_L10n_Overlay_Posts::live( $post, (string) $lang );
			if ( ! $live && ! empty( $assoc['on'] ) ) {
				// Saved, but a page that is not published (or set to "Don't translate") is never live.
				$why = 'publish' !== get_post_status( $post ) ? 'it is not published. It goes live there once it is published' : 'it is set to "Don\'t translate"';
				WP_CLI::warning( sprintf( 'Post %d is set to live in %s, but %s.', $post, $lang, $why ) );
				return;
			}
			WP_CLI::success( sprintf( 'Post %d in %s: %s.', $post, $lang, $live ? 'live' : 'not live' ) );
		}

		/**
		 * The tag of a keyed element on the source page ('img', 'a', …), '' when
		 * it cannot be told (a block image, a section, or no markup to read).
		 *
		 * @param int    $post_id Post ID.
		 * @param string $uid     Section uid.
		 * @param string $key     Element key.
		 * @return string
		 */
		private static function element_tag( $post_id, $uid, $key ) {
			// A Composer image (`img`) only takes --src or --hide, a text (`t`) only --href or
			// --hide (Uich_L10n_Overrides::set() refuses the rest): no tag to read.
			return '';
		}


		/**
		 * Whether a checked link override (a path or an address on this site)
		 * leads to something: the home page or a language's home, a post or page
		 * (in any language), a post type archive or a term archive.
		 *
		 * @param string $href Address from Uich_L10n_Overrides::validate().
		 * @return bool
		 */
		private static function href_exists( $href ) {
			$home = wp_parse_url( home_url( '/' ) );
			if ( ! is_array( $home ) || empty( $home['host'] ) ) {
				return true; // Nothing to compare with.
			}
			$origin = ( isset( $home['scheme'] ) ? $home['scheme'] : 'http' ) . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
			$url    = '/' === substr( (string) $href, 0, 1 ) ? $origin . $href : (string) $href;
			$norm   = function ( $address ) {
				return '/' . trim( (string) wp_parse_url( (string) $address, PHP_URL_PATH ), '/' );
			};
			$path   = $norm( $url );
			$base   = rtrim( $norm( home_url( '/' ) ), '/' );
			$code   = '';
			foreach ( Uich_L10n_Languages::secondary( false ) as $lang_code => $lang ) {
				$prefix = $base . '/' . trim( (string) $lang['slug'], '/' );
				if ( $path === $prefix ) {
					return true; // The language's home.
				}
				if ( 0 === strpos( $path . '/', $prefix . '/' ) ) {
					$code = (string) $lang_code;
				}
			}
			if ( '/' . ltrim( $base, '/' ) === $path ) {
				return true; // The home page.
			}
			// Addresses of a language are read in that language (its prefix, its translated slugs).
			if ( '' !== $code ) {
				Uich_L10n_Context::push( $code );
			}
			$found = url_to_postid( $url ) > 0;
			foreach ( $found ? array() : get_post_types( array( 'public' => true ) ) as $type ) {
				$archive = get_post_type_archive_link( $type );
				if ( $archive && $norm( $archive ) === $path ) {
					$found = true;
					break;
				}
			}
			$slug = basename( $path );
			// A term's translated slug in that language: its original slug per taxonomy.
			$map = '' !== $code && '' !== $slug && ! $found && class_exists( 'Uich_L10n_Slug_Map' ) ? Uich_L10n_Slug_Map::terms( $code, array( $slug ) ) : array();
			foreach ( $found || '' === $slug ? array() : get_taxonomies( array( 'public' => true ) ) as $taxonomy ) {
				$own  = isset( $map['slugs'][ $slug ][ $taxonomy ] ) ? (string) $map['slugs'][ $slug ][ $taxonomy ] : $slug;
				$term = get_term_by( 'slug', $own, $taxonomy );
				$link = $term ? get_term_link( $term ) : '';
				if ( is_string( $link ) && '' !== $link && $norm( $link ) === $path ) {
					$found = true;
					break;
				}
			}
			if ( '' !== $code ) {
				Uich_L10n_Context::pop();
			}
			return $found;
		}

		/**
		 * One result row.
		 *
		 * @param string $type       Object type.
		 * @param int    $id         Object ID.
		 * @param string $lang       Language.
		 * @param int    $translated Units translated.
		 * @param int    $pending    Units still pending.
		 * @param string $note       Error or note.
		 * @return array
		 */
		private static function row( $type, $id, $lang, $translated, $pending, $note ) {
			return array(
				'type'       => $type,
				'id'         => (int) $id,
				'lang'       => $lang,
				'translated' => (int) $translated,
				'pending'    => (int) $pending,
				'note'       => (string) $note,
			);
		}
	}
}
