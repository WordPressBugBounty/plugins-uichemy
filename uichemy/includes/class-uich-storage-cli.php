<?php
/**
 * `wp uichemy storage`: see and run the move of UiChemy's folders into wp-content/uichemy.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_Storage_CLI' ) ) {

	/**
	 * See and run the move of UiChemy's folders into wp-content/uichemy.
	 */
	final class Uich_Storage_CLI {

		/**
		 * Register the command.
		 *
		 * @return void
		 */
		public static function register() {
			if ( class_exists( 'WP_CLI' ) ) {
				WP_CLI::add_command( 'uichemy storage', __CLASS__ );
			}
		}

		/**
		 * Where every UiChemy folder stands.
		 *
		 * ## OPTIONS
		 *
		 * [--format=<format>]
		 * : table, json or yaml.
		 * ---
		 * default: table
		 * ---
		 *
		 * ## EXAMPLES
		 *
		 *     wp uichemy storage status
		 *
		 * @param array $args  Positional.
		 * @param array $assoc Named.
		 * @return void
		 */
		public function status( $args, $assoc ) {
			$status = Uich_Storage::status();
			$format = isset( $assoc['format'] ) ? (string) $assoc['format'] : 'table';
			if ( 'table' !== $format ) {
				WP_CLI::print_value( $status, array( 'format' => $format ) );
				return;
			}
			$rows = array();
			foreach ( $status['items'] as $item ) {
				$note = $item['error'];
				if ( 'copying' === $item['state'] && $item['total'] ) {
					$note = sprintf( '%d of %d files copied', $item['copied'], $item['total'] );
				} elseif ( $item['old'] ) {
					$note = 'old copy kept until ' . wp_date( 'Y-m-d H:i', $item['old_until'] );
				}
				$rows[] = array(
					'folder' => $item['label'],
					'state'  => $item['state'],
					'from'   => $item['from'],
					'to'     => $item['to'],
					'link'   => $item['link'] ? 'yes' : 'no',
					'note'   => $note,
				);
			}
			if ( $rows ) {
				WP_CLI\Utils\format_items( 'table', $rows, array( 'folder', 'state', 'from', 'to', 'link', 'note' ) );
			} else {
				WP_CLI::log( 'Nothing to move: UiChemy keeps its files in wp-content/uichemy.' );
			}
			if ( $status['paused'] ) {
				WP_CLI::log( 'Paused after Undo: run `wp uichemy storage move` to move again.' );
			} elseif ( $status['pending'] ) {
				WP_CLI::log( 'Not finished yet: it goes on by itself, or run `wp uichemy storage move`.' );
			}
		}

		/**
		 * Move the folders now (big folders are copied a slice at a time until done). Starts again
		 * after Undo.
		 *
		 * ## EXAMPLES
		 *
		 *     wp uichemy storage move
		 *
		 * @param array $args  Positional.
		 * @param array $assoc Named.
		 * @return void
		 */
		public function move( $args, $assoc ) {
			Uich_Storage::resume();
			$errors = array();
			for ( $i = 0; $i < 10000; $i++ ) {
				$ran = Uich_Storage::move( Uich_Storage::SLICE );
				if ( isset( $ran['_'] ) && 'busy' === $ran['_'] ) {
					WP_CLI::error( 'Another move is running. Try again in a minute.' );
				}
				if ( ! in_array( 'partial', $ran, true ) ) {
					foreach ( $ran as $key => $res ) {
						WP_CLI::log( $key . ': ' . $res );
						if ( 0 === strpos( (string) $res, 'error' ) ) {
							$errors[] = $key;
						}
					}
					break;
				}
				WP_CLI::log( 'Copying… (' . implode( ', ', array_keys( $ran, 'partial', true ) ) . ')' );
			}
			if ( class_exists( 'UiChemy_Cache_Clear' ) ) {
				UiChemy_Cache_Clear::flush();
			}
			if ( $errors ) {
				WP_CLI::error( 'Not moved: ' . implode( ', ', $errors ) . '. The old folders keep working.' );
			}
			WP_CLI::success( 'UiChemy folders are in wp-content/uichemy.' );
		}

		/**
		 * Put every moved folder back in its old place and stop moving until `move` runs again.
		 *
		 * ## OPTIONS
		 *
		 * [--yes]
		 * : Do not ask.
		 *
		 * ## EXAMPLES
		 *
		 *     wp uichemy storage undo --yes
		 *
		 * @param array $args  Positional.
		 * @param array $assoc Named.
		 * @return void
		 */
		public function undo( $args, $assoc ) {
			WP_CLI::confirm( 'Put UiChemy folders back in their old places?', $assoc );
			$ran    = Uich_Storage::undo();
			$errors = array();
			foreach ( $ran as $key => $res ) {
				WP_CLI::log( $key . ': ' . $res );
				if ( 0 === strpos( (string) $res, 'error' ) || 'busy' === $res ) {
					$errors[] = $key;
				}
			}
			if ( class_exists( 'UiChemy_Cache_Clear' ) ) {
				UiChemy_Cache_Clear::flush();
			}
			if ( $errors ) {
				WP_CLI::error( 'Not put back: ' . implode( ', ', $errors ) . '.' );
			}
			WP_CLI::success( 'Done. Nothing moves again until you run `wp uichemy storage move`.' );
		}

		/**
		 * Delete the old copies kept after a move now (normally deleted after 7 days). Undo still
		 * works afterwards, from the new folders.
		 *
		 * ## EXAMPLES
		 *
		 *     wp uichemy storage cleanup
		 *
		 * @param array $args  Positional.
		 * @param array $assoc Named.
		 * @return void
		 */
		public function cleanup( $args, $assoc ) {
			$gone = Uich_Storage::cleanup( true );
			WP_CLI::success( sprintf( '%d old folder(s) deleted.', $gone ) );
		}
	}
}
