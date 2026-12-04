<?php
/**
 * UiChemy Multilingual: uninstall cleanup for one site.
 *
 * Required by uichemy-composer/uninstall.php, which runs WITHOUT the plugin
 * loaded and only when the site opted into "Delete all data on uninstall". So
 * nothing here may call a plugin class. Removes only what this module owns
 * (one page for every language): its units table (texts, slug
 * units, per-language overrides, safety-net strings, custom-field, media and
 * label units and their source texts), the old links table if one is left,
 * its `uich_l10n_*` options (settings, per-language live state
 * `uich_l10n_ovl_live`, glossary, style, AI configuration, old usage data, runs, queue
 * state, per-field overrides `uich_l10n_fields`) and transients, its
 * `_uich_l10n_*` post, term and order meta (exclusion flag, embedded-template
 * marker, former slugs, order language), the per-language agent-page cache
 * `_uichemy_seo_md_{lang}` and its queued jobs. Posts are not touched.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'uich_l10n_delete_actions' ) ) {
	/**
	 * Delete the module's Action Scheduler jobs of the given statuses, whatever their arguments and
	 * group, so they do not stay behind as "canceled" rows under Tools > Scheduled Actions.
	 *
	 * @param string[] $hooks    Hooks.
	 * @param string[] $statuses Action Scheduler statuses.
	 * @return bool False when Action Scheduler cannot delete here (the caller then cancels).
	 */
	function uich_l10n_delete_actions( array $hooks, array $statuses ) {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( 'ActionScheduler' ) || ! is_callable( array( 'ActionScheduler', 'store' ) ) ) {
			return false;
		}
		try {
			$store = ActionScheduler::store();
			foreach ( $hooks as $hook ) {
				foreach ( $statuses as $status ) {
					for ( $round = 0; $round < 50; $round++ ) {
						$ids = as_get_scheduled_actions(
							array(
								'hook'     => $hook,
								'status'   => $status,
								'per_page' => 200,
							),
							'ids'
						);
						if ( ! $ids ) {
							break;
						}
						foreach ( $ids as $action_id ) {
							$store->delete_action( (int) $action_id );
						}
					}
				}
			}
		} catch ( Throwable $e ) {
			return false;
		}
		return true;
	}
}

if ( ! function_exists( 'uich_l10n_jobs_hooks' ) ) {
	/**
	 * Every hook the module schedules. `uich_l10n_moved_build` was scheduled by the build before
	 * one page for every language.
	 *
	 * @return string[]
	 */
	function uich_l10n_jobs_hooks() {
		return array( 'uich_l10n_run', 'uich_l10n_run_batch', 'uich_l10n_sweep', 'uich_l10n_language_packs', 'uich_l10n_fanout', 'uich_l10n_resume', 'uich_l10n_discover', 'uich_l10n_moved_build', 'uich_l10n_on_demand', 'uich_l10n_on_demand_sweep', 'uich_l10n_wxr_restore', 'uich_l10n_live_retry', 'uich_l10n_excl_recheck', 'uich_l10n_sync_later', 'uich_l10n_read_site', 'uichemy/l10n/woo_prepare_fields' );
	}
}

if ( ! function_exists( 'uich_l10n_uninstall_jobs' ) ) {
	/**
	 * Unschedule every queued job of the module on the current site: queue jobs, the hourly
	 * sweep, language packs, fan-out of large runs, the old monthly-limit resume job,
	 * the safety net's discovery runs and the retired moved-addresses build, whatever their arguments.
	 *
	 * Action Scheduler: waiting jobs are deleted, not cancelled (no "canceled" rows left behind).
	 * Where the store cannot delete, a hook with a group and no arguments matches only jobs whose
	 * arguments are empty, so each hook is cancelled by hook alone, then the module's group as a whole.
	 *
	 * @return void
	 */
	function uich_l10n_uninstall_jobs() {
		$hooks   = uich_l10n_jobs_hooks();
		$deleted = uich_l10n_delete_actions( $hooks, array( 'pending' ) );
		foreach ( $hooks as $hook ) {
			wp_unschedule_hook( $hook );
			if ( ! $deleted && function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( $hook );
			}
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), 'uich-l10n' );
		}
		delete_option( 'uich_l10n_cron_batch' ); // The WP-Cron batch's jobs (its event is gone above); the sweep queues them again.
	}
}

if ( ! function_exists( 'uich_l10n_activate_jobs' ) ) {
	/**
	 * Plugin activation (registered in uichemy.php): schedule the hourly `uich_l10n_sweep` again
	 * on a site whose Multilingual tables exist. Deactivation unscheduled it
	 * (uich_l10n_uninstall_jobs()), and the module's own boot schedules it only on a wp-admin or
	 * cron request, which could be a long time away. The module's classes are
	 * not loaded during activation, so the stored settings are read directly. A network
	 * activation schedules it on every site of the network.
	 *
	 * @param bool $network_wide Whether the plugin is activated for the whole network.
	 * @return void
	 */
	function uich_l10n_activate_jobs( $network_wide = false ) {
		if ( $network_wide && is_multisite() ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $site_id ) {
				switch_to_blog( (int) $site_id );
				uich_l10n_schedule_sweep();
				restore_current_blog();
			}
			return;
		}
		uich_l10n_schedule_sweep();
	}
}

if ( ! function_exists( 'uich_l10n_schedule_sweep' ) ) {
	/**
	 * Schedule the hourly sweep on the current site when its Multilingual tables exist (the
	 * stored schema version, as Uich_L10n_Schema::ready()) and it is not scheduled. The first
	 * run comes in a minute, as Uich_L10n_Queue::init() does after a fresh start.
	 *
	 * @return bool Whether it is scheduled now.
	 */
	function uich_l10n_schedule_sweep() {
		if ( wp_next_scheduled( 'uich_l10n_sweep' ) ) {
			return true;
		}
		$settings = get_option( 'uich_l10n_settings' );
		if ( ! is_array( $settings ) || (int) ( isset( $settings['schema'] ) ? $settings['schema'] : 0 ) < 1 ) {
			return false;
		}
		return true === wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', 'uich_l10n_sweep', array(), true );
	}
}

if ( ! function_exists( 'uich_l10n_uninstall_site' ) ) {
	/**
	 * Remove the module's tables, options, meta and jobs on the current site.
	 *
	 * @return void
	 */
	function uich_l10n_uninstall_site() {
		global $wpdb;

		foreach ( array( 'uich_l10n_links', 'uich_l10n_units', 'uich_l10n_slugs' ) as $name ) {
			$table = $wpdb->prefix . $name;
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Name built from $wpdb->prefix.
		}

		$options = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'uich_l10n_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( (array) $options as $option ) {
			delete_option( $option );
		}
		// Step 0's switch (`uich_l10n_keys`) matches the prefix above as well.
		// Per-language block styles caches (Uich_L10n_Locale), stored as transients.
		foreach ( array( '_transient_uich_l10n_', '_transient_timeout_uich_l10n_' ) as $prefix ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		uich_l10n_uninstall_jobs();
		// And their history: finished, failed and cancelled rows of the module's jobs.
		uich_l10n_delete_actions( uich_l10n_jobs_hooks(), array( 'complete', 'failed', 'canceled' ) );

		// Every `_uich_l10n_*` meta key the module writes: the exclusion flag, the embedded-template
		// marker, former slugs per language (`_uich_l10n_old_slug`) and the order language (posts
		// table orders and HPOS orders).
		$like = $wpdb->esc_like( '_uich_l10n_' ) . '%';
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// The per-language agent-page cache (`_uichemy_seo_md_{lang}`, Uich_L10n_Overlay_Raw::md_key()); the
		// default language's `_uichemy_seo_md` belongs to the SEO module and stays.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_uichemy_seo_md_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// term snapshots of term field values, if any were written.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->termmeta} WHERE meta_key LIKE %s", $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$orders_meta = $wpdb->prefix . 'wc_orders_meta';
		if ( $orders_meta === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $orders_meta ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( "DELETE FROM `{$orders_meta}` WHERE meta_key LIKE %s", $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Name built from $wpdb->prefix.
		}

		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'uich_l10n' );
		}
	}
}
