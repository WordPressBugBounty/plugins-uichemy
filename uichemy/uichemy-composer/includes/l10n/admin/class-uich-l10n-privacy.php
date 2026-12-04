<?php
/**
 * UiChemy Multilingual: personal data export and erase (Tools > Export / Erase Personal Data).
 *
 * What Multilingual keeps about a person with an account:
 * - `uich_l10n_units.updated_by`: the user who wrote, reviewed or approved a translation by hand
 *   (the editors, translation editor, overrides, bulk approve);
 * - `uich_l10n_runs` (current and last "Translate site" run): the user who started it;
 * - `uich_l10n_cli_run` and its lanes (Local CLI relay, kept while a run is open): the user of
 *   the last step.
 * The exporter lists them; the eraser sets the user ID to 0 there (the translations stay: they
 * are site content, now with no author).
 *
 * Visitors: translate-on-first-visit keeps a per-visitor count for the current hour as a salted
 * one-way hash of the IP address (one option row per hour, deleted at the start of the next
 * hour). It is linked to no account or email address, so no request can find it; the
 * exporter and eraser say so.
 *
 * @package UiChemy
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'Uich_L10n_Privacy' ) ) {

	/**
	 * Personal data exporter and eraser.
	 */
	class Uich_L10n_Privacy {

		/**
		 * Exporter / eraser key.
		 */
		const KEY = 'uichemy-l10n';

		/**
		 * Rows per page.
		 */
		const PAGE = 200;

		/**
		 * Hooks.
		 *
		 * @return void
		 */
		public static function init() {
			add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'exporters' ) );
			add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'erasers' ) );
		}

		/**
		 * `wp_privacy_personal_data_exporters`.
		 *
		 * @param array $exporters Exporters.
		 * @return array
		 */
		public static function exporters( $exporters ) {
			$exporters              = (array) $exporters;
			$exporters[ self::KEY ] = array(
				'exporter_friendly_name' => __( 'UiChemy Multilingual', 'uichemy' ),
				'callback'               => array( __CLASS__, 'export' ),
			);
			return $exporters;
		}

		/**
		 * `wp_privacy_personal_data_erasers`.
		 *
		 * @param array $erasers Erasers.
		 * @return array
		 */
		public static function erasers( $erasers ) {
			$erasers              = (array) $erasers;
			$erasers[ self::KEY ] = array(
				'eraser_friendly_name' => __( 'UiChemy Multilingual', 'uichemy' ),
				'callback'             => array( __CLASS__, 'erase' ),
			);
			return $erasers;
		}

		/**
		 * The user an email address belongs to.
		 *
		 * @param string $email Email address.
		 * @return int User ID, 0 for none.
		 */
		private static function user_of( $email ) {
			$user = get_user_by( 'email', (string) $email );
			return $user ? (int) $user->ID : 0;
		}

		/**
		 * Whether the units table is there.
		 *
		 * @return bool
		 */
		private static function has_units() {
			return class_exists( 'Uich_L10n_Schema' ) && Uich_L10n_Schema::ready();
		}

		/**
		 * Exporter callback.
		 *
		 * @param string $email Email address.
		 * @param int    $page  Page, from 1.
		 * @return array { data: array[], done: bool }
		 */
		public static function export( $email, $page = 1 ) {
			global $wpdb;
			$user = self::user_of( $email );
			$page = max( 1, (int) $page );
			$data = array();
			if ( ! $user ) {
				return array(
					'data' => $data,
					'done' => true,
				);
			}
			$rows = array();
			if ( self::has_units() ) {
				$table = Uich_L10n_Schema::units_table();
				$rows  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"SELECT id, object_type, object_id, lang, ukey, state, value, updated_at FROM {$table} WHERE updated_by = %d ORDER BY id LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$user,
						self::PAGE,
						( $page - 1 ) * self::PAGE
					),
					ARRAY_A
				);
			}
			foreach ( $rows as $row ) {
				$data[] = array(
					'group_id'          => self::KEY . '-translations',
					'group_label'       => __( 'Translations written or approved', 'uichemy' ),
					'group_description' => __( 'Translations you wrote, reviewed or approved in UiChemy Multilingual.', 'uichemy' ),
					'item_id'           => self::KEY . '-unit-' . (int) $row['id'],
					'data'              => array(
						array(
							'name'  => __( 'Content', 'uichemy' ),
							'value' => $row['object_type'] . ' #' . (int) $row['object_id'],
						),
						array(
							'name'  => __( 'Language', 'uichemy' ),
							'value' => (string) $row['lang'],
						),
						array(
							'name'  => __( 'Text', 'uichemy' ),
							'value' => (string) $row['ukey'],
						),
						array(
							'name'  => __( 'State', 'uichemy' ),
							'value' => (string) $row['state'],
						),
						array(
							'name'  => __( 'Translation', 'uichemy' ),
							'value' => (string) $row['value'],
						),
						array(
							'name'  => __( 'Updated', 'uichemy' ),
							'value' => (string) $row['updated_at'],
						),
					),
				);
			}
			$done = count( $rows ) < self::PAGE;
			if ( $done ) {
				$data = array_merge( $data, self::export_runs( $user ) );
			}
			return array(
				'data' => $data,
				'done' => $done,
			);
		}

		/**
		 * Export items for the "Translate site" runs and the relay a user started.
		 *
		 * @param int $user User ID.
		 * @return array[]
		 */
		private static function export_runs( $user ) {
			$out  = array();
			$runs = get_option( 'uich_l10n_runs', array() );
			foreach ( array( 'current', 'last' ) as $which ) {
				$run = is_array( $runs ) && isset( $runs[ $which ] ) && is_array( $runs[ $which ] ) ? $runs[ $which ] : null;
				if ( ! $run || (int) ( $run['user'] ?? 0 ) !== $user ) {
					continue;
				}
				$out[] = array(
					'group_id'    => self::KEY . '-runs',
					'group_label' => __( 'Translation runs started', 'uichemy' ),
					'item_id'     => self::KEY . '-run-' . $which,
					'data'        => array(
						array(
							'name'  => __( 'Run', 'uichemy' ),
							'value' => (string) ( $run['kind'] ?? '' ),
						),
						array(
							'name'  => __( 'Started', 'uichemy' ),
							'value' => ! empty( $run['started'] ) ? gmdate( 'Y-m-d H:i:s', (int) $run['started'] ) : '',
						),
					),
				);
			}
			foreach ( self::relay_names() as $name ) {
				$state = get_option( $name, null );
				if ( is_array( $state ) && (int) ( $state['user'] ?? 0 ) === $user ) {
					$out[] = array(
						'group_id'    => self::KEY . '-runs',
						'group_label' => __( 'Translation runs started', 'uichemy' ),
						'item_id'     => self::KEY . '-' . $name,
						'data'        => array(
							array(
								'name'  => __( 'Run', 'uichemy' ),
								'value' => __( 'Local CLI translation step', 'uichemy' ),
							),
							array(
								'name'  => __( 'Last step', 'uichemy' ),
								'value' => ! empty( $state['at'] ) ? gmdate( 'Y-m-d H:i:s', (int) $state['at'] ) : '',
							),
						),
					);
				}
			}
			return $out;
		}

		/**
		 * The relay state options (lane 0 and the other lanes).
		 *
		 * @return string[]
		 */
		private static function relay_names() {
			$base  = class_exists( 'Uich_L10n_Relay' ) ? Uich_L10n_Relay::STATE : 'uich_l10n_cli_run';
			$lanes = class_exists( 'Uich_L10n_Relay' ) ? (int) Uich_L10n_Relay::MAX_LANES : 4;
			$names = array( $base );
			for ( $i = 1; $i < $lanes; $i++ ) {
				$names[] = $base . '_' . $i;
			}
			return $names;
		}

		/**
		 * Eraser callback: the user ID goes to 0 (the translations stay, with no author).
		 *
		 * @param string $email Email address.
		 * @param int    $page  Page, from 1.
		 * @return array { items_removed: bool, items_retained: bool, messages: string[], done: bool }
		 */
		public static function erase( $email, $page = 1 ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress passes it; each call takes the rows still matching.
			global $wpdb;
			$user     = self::user_of( $email );
			$removed  = false;
			$retained = false;
			$messages = array();
			$done     = true;
			if ( $user ) {
				if ( self::has_units() ) {
					$table = Uich_L10n_Schema::units_table();
					// Each page takes the next rows: the ones done no longer match.
					$n = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						$wpdb->prepare(
							"UPDATE {$table} SET updated_by = 0 WHERE updated_by = %d LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
							$user,
							self::PAGE
						)
					);
					if ( false === $n ) {
						// Database error: say so and stop (asking again would fail the same way).
						$n          = 0;
						$retained   = true;
						$messages[] = __( 'UiChemy Multilingual: the translations written by this user could not be updated (database error). Try again later.', 'uichemy' );
					}
					$n       = (int) $n;
					$removed = $n > 0;
					$done    = $n < self::PAGE;
					if ( $n && class_exists( 'Uich_L10n_Units' ) ) {
						Uich_L10n_Units::flush_all();
					}
				}
				if ( $done ) {
					$removed = self::erase_runs( $user ) || $removed;
				}
			}
			if ( $done && ! $retained ) {
				$messages[] = __( 'UiChemy Multilingual: translations written by this user stay on the site with no author. Visitor counts for translate-on-first-visit are not linked to any account and are deleted within an hour.', 'uichemy' );
			}
			return array(
				'items_removed'  => $removed,
				'items_retained' => $retained,
				'messages'       => $messages,
				'done'           => $done,
			);
		}

		/**
		 * The user ID goes to 0 in the runs and the relay state.
		 *
		 * @param int $user User ID.
		 * @return bool Whether anything changed.
		 */
		private static function erase_runs( $user ) {
			$changed = false;
			wp_cache_delete( 'uich_l10n_runs', 'options' ); // Not autoloaded: read the stored row, not this request's copy.
			$runs = get_option( 'uich_l10n_runs', array() );
			if ( is_array( $runs ) ) {
				$own = false;
				foreach ( array( 'current', 'last' ) as $which ) {
					if ( isset( $runs[ $which ]['user'] ) && is_array( $runs[ $which ] ) && (int) $runs[ $which ]['user'] === $user ) {
						$runs[ $which ]['user'] = 0;
						$own                    = true;
					}
				}
				if ( $own ) {
					update_option( 'uich_l10n_runs', $runs, false );
					$changed = true;
				}
			}
			foreach ( self::relay_names() as $name ) {
				wp_cache_delete( $name, 'options' );
				$state = get_option( $name, null );
				if ( is_array( $state ) && (int) ( $state['user'] ?? 0 ) === $user ) {
					$state['user'] = 0;
					update_option( $name, $state, false );
					$changed = true;
				}
			}
			return $changed;
		}
	}
}
