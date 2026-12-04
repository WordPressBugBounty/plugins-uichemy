<?php
/**
 * UiChemy Multilingual: WordPress language packs for added languages.
 *
 * The module translates the site's own content. Words that come from
 * WordPress, WooCommerce, the theme and other plugins ("Add to cart", "Search
 * results for", "Page not found") are translated by their language packs from
 * WordPress.org. A language added here gets them installed in the background,
 * the same packs Settings > General and Dashboard > Updates would install.
 *
 * Installing packs writes files, so it needs WordPress's `install_languages`
 * capability (on multisite only a network admin has it). A person without it
 * still adds the language; its packs are not queued and the language's state
 * says so (`skipped`, error `capability`): a network admin installs them
 * (Network Admin > Updates, or adding the language again). Cron and WP-CLI
 * runs without a user are the site owner's and may queue.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Language_Packs' ) ) {

	/**
	 * Language pack installer.
	 */
	final class Uich_L10n_Language_Packs {

		/**
		 * Cron hook (arg: locale).
		 */
		const HOOK = 'uich_l10n_language_packs';

		/**
		 * State option (not autoloaded): locale => { state, at, packs, error }.
		 */
		const OPTION = 'uich_l10n_packs';

		/**
		 * Hooks.
		 *
		 * @return void
		 */
		public static function init() {
			add_action( self::HOOK, array( __CLASS__, 'install' ) );
		}

		/**
		 * Queue the packs of a locale (right away, in the background).
		 *
		 * @param string $locale WordPress locale.
		 * @return bool Whether something was queued.
		 */
		public static function queue( $locale ) {
			$locale = (string) $locale;
			if ( '' === $locale || 'en_US' === $locale || ! self::allowed() ) {
				return false;
			}
			if ( ! self::can_install() ) {
				if ( ! in_array( $locale, get_available_languages(), true ) ) {
					self::set(
						$locale,
						array(
							'state' => 'skipped',
							'error' => 'capability',
						)
					);
				}
				return false;
			}
			self::set( $locale, array( 'state' => 'pending' ) );
			if ( wp_next_scheduled( self::HOOK, array( $locale ) ) ) {
				return true;
			}
			return true === wp_schedule_single_event( time(), self::HOOK, array( $locale ), true );
		}

		/**
		 * Cancel a locale's waiting install (its language was deleted before the job ran). Packs
		 * already installed stay: WordPress and other plugins may use them.
		 *
		 * @param string $locale WordPress locale.
		 * @return void
		 */
		public static function unqueue( $locale ) {
			$locale = (string) $locale;
			if ( '' === $locale ) {
				return;
			}
			wp_clear_scheduled_hook( self::HOOK, array( $locale ) );
			$all = get_option( self::OPTION, array() );
			if ( is_array( $all ) && isset( $all[ $locale ]['state'] ) && 'installed' !== $all[ $locale ]['state'] ) {
				unset( $all[ $locale ] );
				update_option( self::OPTION, $all, false );
			}
		}

		/**
		 * Whether the person (or the process) asking may install language packs:
		 * `install_languages` (a network admin on multisite), or a cron / WP-CLI run
		 * without a user (the server's owner).
		 *
		 * @return bool
		 */
		public static function can_install() {
			if ( ! get_current_user_id() && ( ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() ) ) {
				return true;
			}
			return current_user_can( 'install_languages' );
		}

		/**
		 * Whether this site lets WordPress install language packs (file mods
		 * allowed, direct filesystem access).
		 *
		 * @return bool
		 */
		public static function allowed() {
			if ( ! function_exists( 'wp_is_file_mod_allowed' ) || ! wp_is_file_mod_allowed( 'can_install_language_pack' ) ) {
				return false;
			}
			/**
			 * Filters whether adding a language installs its WordPress language packs.
			 *
			 * @param bool $install Install them.
			 */
			return (bool) apply_filters( 'uichemy/l10n/install_language_packs', true );
		}

		/**
		 * The `states()` result, plus `missing` for each listed language's locale that WordPress has no
		 * pack for and nothing was tried yet (e.g. a language added before this feature, or
		 * on a site that did not allow installs then). The dashboard offers to install it.
		 *
		 * @return array
		 */
		public static function listed() {
			$all       = self::states();
			$installed = get_available_languages();
			foreach ( Uich_L10n_Languages::secondary( false ) as $lang ) {
				$locale = isset( $lang['locale'] ) ? (string) $lang['locale'] : '';
				if ( '' !== $locale && 'en_US' !== $locale && ! isset( $all[ $locale ] ) && ! in_array( $locale, $installed, true ) ) {
					$all[ $locale ] = array( 'state' => 'missing' );
				}
			}
			return $all;
		}

		/**
		 * Whether a locale belongs to a listed secondary language.
		 *
		 * @param string $locale WordPress locale.
		 * @return bool
		 */
		public static function is_listed( $locale ) {
			$locale = (string) $locale;
			return '' !== $locale && in_array( $locale, array_map( 'strval', array_column( Uich_L10n_Languages::secondary( false ), 'locale' ) ), true );
		}

		/**
		 * Install WordPress's own pack for a locale, then the translations of
		 * every installed plugin and theme in it.
		 *
		 * @param string $locale WordPress locale.
		 * @return array State.
		 */
		public static function install( $locale ) {
			$locale = (string) $locale;
			if ( '' === $locale || 'en_US' === $locale || ! self::allowed() ) {
				return array();
			}
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/translation-install.php';
			require_once ABSPATH . 'wp-admin/includes/update.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
			require_once ABSPATH . 'wp-admin/includes/class-language-pack-upgrader.php';
			require_once ABSPATH . 'wp-admin/includes/class-automatic-upgrader-skin.php';

			if ( ! WP_Filesystem() ) {
				return self::set(
					$locale,
					array(
						'state' => 'failed',
						'error' => 'filesystem',
					)
				);
			}

			$core = in_array( $locale, get_available_languages(), true ) ? $locale : wp_download_language_pack( $locale );
			if ( ! $core ) {
				// No WordPress pack for this locale (or WordPress.org unreachable).
				return self::set(
					$locale,
					array(
						'state' => 'failed',
						'error' => 'core',
					)
				);
			}

			// The update checks list translations for installed languages only, so
			// they run again now that this one is installed.
			wp_clean_update_cache();
			wp_update_plugins();
			wp_update_themes();
			$updates = array();
			foreach ( (array) wp_get_translation_updates() as $update ) {
				if ( isset( $update->language ) && $update->language === $locale ) {
					$updates[] = $update;
				}
			}
			$count = 0;
			if ( $updates ) {
				$upgrader = new Language_Pack_Upgrader( new Automatic_Upgrader_Skin() );
				$result   = $upgrader->bulk_upgrade( $updates, array( 'clear_update_cache' => false ) );
				foreach ( (array) $result as $one ) {
					if ( true === $one || ( is_array( $one ) && ! is_wp_error( $one ) ) ) {
						++$count;
					}
				}
			}
			return self::set(
				$locale,
				array(
					'state' => 'installed',
					'packs' => $count + 1,
				)
			);
		}

		/**
		 * The state of every locale: locale => { state, at, packs, error }.
		 *
		 * @return array
		 */
		public static function states() {
			$all = get_option( self::OPTION, array() );
			$all = is_array( $all ) ? $all : array();
			// A pack WordPress already has counts as installed.
			foreach ( get_available_languages() as $locale ) {
				// So does a pending one whose install job is gone (ran elsewhere or was lost).
				$stale = isset( $all[ $locale ]['state'] ) && 'pending' === $all[ $locale ]['state'] && ! wp_next_scheduled( self::HOOK, array( $locale ) );
				// And a skipped one a network admin installed since.
				$stale = $stale || ( isset( $all[ $locale ]['state'] ) && 'skipped' === $all[ $locale ]['state'] );
				if ( ! isset( $all[ $locale ] ) || $stale ) {
					$all[ $locale ] = array( 'state' => 'installed' );
				}
			}
			// A pending install whose job is gone and whose files never arrived (the
			// job stopped half way, or was lost) is not installing any more: it reads
			// as missing, so the screen stops saying "Installing" and offers it again.
			$have = get_available_languages();
			foreach ( $all as $locale => $state ) {
				if ( isset( $state['state'] ) && 'pending' === $state['state'] && ! in_array( (string) $locale, $have, true ) && ! wp_next_scheduled( self::HOOK, array( (string) $locale ) ) ) {
					$state['state']  = 'missing';
					$all[ $locale ] = $state;
				}
			}
			return $all;
		}

		/**
		 * Remember a locale's state.
		 *
		 * @param string $locale Locale.
		 * @param array  $state  State.
		 * @return array
		 */
		private static function set( $locale, array $state ) {
			$all            = get_option( self::OPTION, array() );
			$all            = is_array( $all ) ? $all : array();
			$state['at']    = gmdate( 'c' );
			$all[ $locale ] = $state;
			update_option( self::OPTION, $all, false );
			return $state;
		}
	}
}
