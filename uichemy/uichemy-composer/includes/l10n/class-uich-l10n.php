<?php
/**
 * UiChemy Multilingual bootstrap.
 *
 * Composer texts are named by their own words (`t:{hash}`, Uich_L10n_Section_Units):
 * no translation key is written into a section's markup any more, so the save-time
 * key guard is gone. enabled() always answers false and the report helpers stay
 * for callers that still read them (they collect nothing).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n' ) ) {

	/**
	 * Flag and request-local report collector.
	 */
	class Uich_L10n {

		/**
		 * The option that turns the guard on: 'all' or an array of post IDs.
		 */
		const OPTION = 'uich_l10n_keys';

		/**
		 * At most this many items per report list per section; counts are always complete.
		 */
		const LIST_CAP = 50;

		/**
		 * At most this many section reports are kept per request (the oldest go
		 * first), so a long WP-CLI run does not grow without bound.
		 */
		const MAX_REPORTS = 500;

		/**
		 * The report lists a section can carry.
		 */
		const LISTS = array( 'minted', 'reattached', 'rekeyed', 'changed', 'respelled', 'lost', 'orphan_keys', 'unkeyed' );

		/**
		 * How bad a status is, for merging two reports of one section.
		 */
		const STATUS_RANK = array(
			'guarded' => 0,
			'skipped' => 1,
			'partial' => 2,
			'error'   => 3,
		);

		/**
		 * Booted?
		 *
		 * @var bool
		 */
		private static $booted = false;

		/**
		 * Reports of this request: "post|area|uid" => report.
		 *
		 * @var array[]
		 */
		private static $reports = array();

		/**
		 * Running number for sections without a uid (one row each).
		 *
		 * @var int
		 */
		private static $unnamed = 0;

		/**
		 * Load the guard and register the save-path hooks. Safe to call twice.
		 *
		 * @return void
		 */
		public static function init() {
			if ( self::$booted ) {
				return;
			}
			self::$booted = true;

			// The unit reader (Uich_L10n_Keys::analyze()): which element owns which text.
			require_once __DIR__ . '/class-uich-l10n-keys.php';

			// UiChemy Multilingual (off by default; see Uich_L10n_Core). With its flag
			// off, a front-end request loads nothing more than the lines above.
			require_once __DIR__ . '/core/class-uich-l10n-core.php';
			Uich_L10n_Core::boot();
		}

		/**
		 * The post a revision or autosave belongs to; any other ID unchanged.
		 *
		 * @param int $post_id Post ID.
		 * @return int
		 */
		public static function main_post_id( $post_id ) {
			$post_id = absint( $post_id );
			$parent  = $post_id ? wp_is_post_revision( $post_id ) : false;

			return $parent ? (int) $parent : $post_id;
		}

		/**
		 * Whether translation keys are written for a post: never (Composer texts are
		 * named by their own words). Kept for callers.
		 *
		 * @param int $post_id Post ID (a revision maps to its parent).
		 * @return bool
		 */
		public static function enabled( $post_id = 0 ) {
			return false; // No key is written into Composer markup any more.
		}


		/**
		 * Keep one section's guard report for this request. A second report of
		 * the same section (say the driver and then the editor hook) is merged:
		 * lists are joined without duplicates, the worse status wins.
		 *
		 * @param int    $post_id Main post ID.
		 * @param string $area    Content area.
		 * @param string $uid     Section uid.
		 * @param array  $report  Uich_L10n_Keys::guard() report, or an error report.
		 * @return void
		 */
		public static function record( $post_id, $area, $uid, array $report ) {
			$id = (int) $post_id . '|' . (string) $area . '|' . (string) $uid;
			if ( '' === (string) $uid ) {
				// Sections without a uid cannot be told apart: one row each.
				$id .= '#' . ( ++self::$unnamed );
			}

			$report['post_id'] = (int) $post_id;
			$report['area']    = (string) $area;
			$report['uid']     = (string) $uid;
			$report['status']  = isset( $report['status'] ) ? (string) $report['status'] : 'guarded';
			$report['reason']  = isset( $report['reason'] ) ? (string) $report['reason'] : '';

			if ( ! isset( self::$reports[ $id ] ) ) {
				self::$reports[ $id ] = $report;
				while ( count( self::$reports ) > self::MAX_REPORTS ) { // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- array_shift() shrinks it each pass.
					array_shift( self::$reports );
				}
				return;
			}

			$old = self::$reports[ $id ];
			foreach ( self::LISTS as $list ) {
				$rows = isset( $old[ $list ] ) ? $old[ $list ] : array();
				$seen = array();
				foreach ( $rows as $row ) {
					$seen[ wp_json_encode( $row ) ] = true;
				}
				foreach ( isset( $report[ $list ] ) ? $report[ $list ] : array() as $row ) {
					$hash = wp_json_encode( $row );
					if ( ! isset( $seen[ $hash ] ) ) {
						$rows[]        = $row;
						$seen[ $hash ] = true;
					}
				}
				$old[ $list ] = $rows;
			}
			// The latest guard run describes the section as it is now.
			if ( isset( $report['units'] ) ) {
				$old['units'] = (int) $report['units'];
			}
			if ( isset( $report['kept'] ) ) {
				$old['kept'] = (int) $report['kept'];
			}
			$old_rank = isset( self::STATUS_RANK[ $old['status'] ] ) ? self::STATUS_RANK[ $old['status'] ] : 0;
			$new_rank = isset( self::STATUS_RANK[ $report['status'] ] ) ? self::STATUS_RANK[ $report['status'] ] : 0;
			if ( $new_rank > $old_rank ) {
				$old['status'] = $report['status'];
				$old['reason'] = $report['reason'];
			}
			foreach ( isset( $report['warnings'] ) ? $report['warnings'] : array() as $code => $count ) {
				$old['warnings'][ $code ] = max( (int) $count, isset( $old['warnings'][ $code ] ) ? (int) $old['warnings'][ $code ] : 0 );
			}
			$old['html_changed'] = ! empty( $old['html_changed'] ) || ! empty( $report['html_changed'] );

			self::$reports[ $id ] = $old;
		}

		/**
		 * A report for a section the guard could not process. Its HTML is kept
		 * exactly as it was.
		 *
		 * @param string $uid    Section uid.
		 * @param string $reason Machine-readable reason.
		 * @return array
		 */
		public static function error_report( $uid, $reason ) {
			$report = array(
				'uid'          => (string) $uid,
				'status'       => 'error',
				'reason'       => (string) $reason,
				'units'        => 0,
				'kept'         => 0,
				'warnings'     => array(),
				'html_changed' => false,
			);
			foreach ( self::LISTS as $list ) {
				$report[ $list ] = array();
			}

			return $report;
		}

		/**
		 * Forget this request's reports (start of an MCP tool call).
		 *
		 * @return void
		 */
		public static function reset() {
			self::$reports = array();
		}

		/**
		 * The reports of this request, shaped for a caller: counts always, at
		 * most LIST_CAP items per list.
		 *
		 * @param int|null $post_id Only this main post, or every post when null.
		 * @return array|null Null when nothing was guarded.
		 */
		public static function summary( $post_id = null ) {
			$sections = array();
			foreach ( self::$reports as $report ) {
				if ( null !== $post_id && (int) $post_id !== $report['post_id'] ) {
					continue;
				}
				$row = array(
					'post_id'  => $report['post_id'],
					'area'     => $report['area'],
					'uid'      => $report['uid'],
					'status'   => isset( $report['status'] ) ? $report['status'] : 'guarded',
					'reason'   => isset( $report['reason'] ) ? $report['reason'] : '',
					'units'    => isset( $report['units'] ) ? (int) $report['units'] : 0,
					'kept'     => isset( $report['kept'] ) ? (int) $report['kept'] : 0,
					'counts'   => array(),
					'warnings' => isset( $report['warnings'] ) ? $report['warnings'] : array(),
				);

				$truncated = false;
				foreach ( self::LISTS as $list ) {
					$items                  = isset( $report[ $list ] ) ? $report[ $list ] : array();
					$row['counts'][ $list ] = count( $items );
					$row[ $list ]           = array_slice( $items, 0, self::LIST_CAP );
					$truncated              = $truncated || count( $items ) > self::LIST_CAP;
				}
				$row['truncated'] = $truncated;

				$sections[] = $row;
			}

			if ( ! $sections ) {
				return null;
			}

			return array(
				'fp_version' => class_exists( 'Uich_L10n_Keys' ) ? Uich_L10n_Keys::FP_VERSION : 0,
				'sections'   => $sections,
			);
		}
	}
}
