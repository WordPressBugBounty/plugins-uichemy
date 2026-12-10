<?php
/**
 * Fired when the plugin is uninstalled.
 *
 * UiChemy preserves all user data by default. Only when the site has enabled
 * "Delete all data on uninstall" (Settings screen → stored in
 * `uichemy_settings['delete_on_uninstall']`) does this file remove the data
 * UiChemy owns: its custom tables, options, transients, SEO data and chat
 * upload directory. On multisite the check + cleanup run per-site, so each site keeps
 * or removes its own data according to its own setting.
 *
 * Intentionally NOT removed: page content and theme-builder templates the user
 * created (Elementor post data / `uichemy_template` posts) — that is the user's
 * work, not plugin housekeeping.
 *
 * @link    https://posimyth.com
 * @package UiChemy
 */

// If uninstall not called from WordPress, then exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! function_exists( 'uichemy_uninstall_cleanup_site' ) ) {
	/**
	 * Remove every UiChemy-owned datum for the CURRENT site, gated by that
	 * site's opt-in setting.
	 *
	 * @return void
	 */
	function uichemy_uninstall_cleanup_site() {
		global $wpdb;

		$settings = get_option( 'uichemy_settings', array() );
		if ( ! is_array( $settings ) || empty( $settings['delete_on_uninstall'] ) ) {
			return; // Default: keep all data.
		}

		// 1. Custom tables (chat + forms, including the legacy chat-settings table).
		$tables = array(
			$wpdb->prefix . 'uichemy_chat_conversations',
			$wpdb->prefix . 'uichemy_chat_messages',
			$wpdb->prefix . 'uichemy_chat_settings',
			$wpdb->prefix . 'uich_submissions',
			$wpdb->prefix . 'uich_submission_values',
		);
		foreach ( $tables as $table ) {
			// Table identifiers cannot be bound via prepare(); each is built from
			// the trusted $wpdb->prefix, not user input.
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name built from trusted $wpdb->prefix; identifiers cannot be bound via prepare().
		}

		// 2. Options this plugin owns. Everything this plugin writes uses the
		// unambiguous `uichemy_` prefix (settings, white-label, role-manager,
		// globals, chat, composer_*, the v2→v3 migration flag, …), so delete those
		// by prefix rather than a hand-list that drifts out of date. The two
		// legacy-prefixed options the current code still writes are removed
		// explicitly (with the dashboard's one-time legacy-login cleanup flag).
		$like         = $wpdb->esc_like( 'uichemy_' ) . '%';
		$uichemy_opts = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like )
		);
		foreach ( (array) $uichemy_opts as $option ) {
			delete_option( $option );
		}
		// The web importer's record of whether this site imported before its posts were marked.
		foreach ( array( 'uich_forms_db_version', 'uich_atomic_global_width_class_id', 'uich_nd_sso_cleanup_done', 'uich_webpage_legacy_import_site' ) as $option ) {
			delete_option( $option );
		}
		// The web importer and the Figma importer keep their sign-in, stored project
		// files, import meta, globals and job lists under their own prefixes (both
		// ship only in this plugin), as options and as transients.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE 'uich\_webpage\_%'
			 OR option_name LIKE 'uich\_figma\_import\_%'
			 OR option_name LIKE '\_transient\_uich\_webpage\_%'
			 OR option_name LIKE '\_transient\_timeout\_uich\_webpage\_%'
			 OR option_name LIKE '\_transient\_uich\_figma\_import\_%'
			 OR option_name LIKE '\_transient\_timeout\_uich\_figma\_import\_%'"
		);
		// SMTP's cached Gmail access token (encrypted) is a transient, not a `uichemy_` option.
		delete_transient( 'uichemy_smtp_gmail_access' );
		// Each admin's own MCP context (Settings > MCP) lives on their user.
		delete_metadata( 'user', 0, 'uichemy_mcp_user_context', '', true );
		// Intentionally NOT removed: pre-rename legacy options (uich_chat_*,
		// uich_elementor_custom_css, other uich_nd_*). The current codebase does not
		// create them, so they can't be safely attributed to this plugin vs. a
		// sibling — deleting them could destroy another plugin's data.

		// 3. Transients UiChemy sets (upload slots, dynamic-data API cache, and the
		// Pro chat's site brief + photo-search cache). They live as option rows;
		// remove both the value and timeout rows.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_uich\_upl\_%'
			 OR option_name LIKE '\_transient\_timeout\_uich\_upl\_%'
			 OR option_name LIKE '\_transient\_uich\_api\_%'
			 OR option_name LIKE '\_transient\_timeout\_uich\_api\_%'
			 OR option_name LIKE '\_transient\_uichemy\_selected\_el\_%'
			 OR option_name LIKE '\_transient\_timeout\_uichemy\_selected\_el\_%'
			 OR option_name LIKE '\_transient\_uich\_photo\_q\_%'
			 OR option_name LIKE '\_transient\_timeout\_uich\_photo\_q\_%'
			 OR option_name IN ( '_transient_uichemy_chat_site_brief', '_transient_timeout_uichemy_chat_site_brief' )"
		);
		// The onboarding redirect flag set on activation (QA #44).
		delete_transient( 'uich_do_activation_redirect' );

		// 4. SEO module: its tables, per-page SEO data, schema templates and queued
		// rebuilds. Its `uichemy_seo_*` options already went with step 2.
		$wpdb->query( "DROP TABLE IF EXISTS `{$wpdb->prefix}uichemy_redirects`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name built from trusted $wpdb->prefix.
		$wpdb->query( "DROP TABLE IF EXISTS `{$wpdb->prefix}uichemy_404s`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name built from trusted $wpdb->prefix.
		$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ('_uichemy_seo','_uichemy_seo_md','_uichemy_seo_head','_uich_schema_type','_uich_schema_conditions')" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_type = 'uichemy_seo_schema'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_uich\_seo\_%'
			 OR option_name LIKE '\_transient\_timeout\_uich\_seo\_%'"
		);
		wp_unschedule_hook( 'uich_seo_rebuild' );

		// 4b. Multilingual: its tables, `uich_l10n_*` options and link meta. Language
		// copies are the user's posts and stay.
		require_once __DIR__ . '/includes/l10n/core/uninstall-l10n.php';
		uich_l10n_uninstall_site();

		// Per-page chat memory the Pro chat keeps beside each post.
		delete_post_meta_by_key( '_uichemy_chat_memory' );

		// The web importer's marks on the posts and products it created or took over.
		delete_post_meta_by_key( '_uich_webpage_imported' );
		delete_post_meta_by_key( '_uich_webpage_import_key' );

		// 5. Chat upload directory (uploads/uichemy/chat), then the parent if empty.
		$uploads = wp_upload_dir();
		if ( empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			global $wp_filesystem;
			if ( WP_Filesystem() && $wp_filesystem ) {
				$chat_dir = trailingslashit( $uploads['basedir'] ) . 'uichemy/chat';
				if ( $wp_filesystem->is_dir( $chat_dir ) ) {
					$wp_filesystem->delete( $chat_dir, true );
				}
				$parent = trailingslashit( $uploads['basedir'] ) . 'uichemy';
				if ( $wp_filesystem->is_dir( $parent ) ) {
					$kids = $wp_filesystem->dirlist( $parent );
					if ( empty( $kids ) ) {
						$wp_filesystem->delete( $parent, false );
					}
				}
			}
		}
	}
}

if ( is_multisite() ) {
	$uichemy_site_ids = get_sites( array( 'fields' => 'ids', 'number' => 0 ) );
	foreach ( $uichemy_site_ids as $uichemy_site_id ) {
		switch_to_blog( (int) $uichemy_site_id );
		uichemy_uninstall_cleanup_site();
		restore_current_blog();
	}
} else {
	uichemy_uninstall_cleanup_site();
}
