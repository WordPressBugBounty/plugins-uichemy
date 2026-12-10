<?php
/**
 * Settings + option getters for the new dashboard.
 *
 * Centralises every option key used by the new dashboard so feature code
 * never reads/writes options directly. Add a getter here when you add a
 * new piece of dashboard state.
 *
 * Option keys (all prefixed `uich_nd_`):
 *   uich_nd_builder       — selected page builder slug.
 *   uich_nd_mode          — 'figma' | 'compose'.
 *   uich_nd_onboarded     — '1' once wizard finishes.
 *
 * @package Uichemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_ND_Settings' ) ) {

	final class Uich_ND_Settings {

		const OPT_BUILDER   = 'uich_nd_builder';
		const OPT_MODE      = 'uich_nd_mode';
		const OPT_ONBOARDED = 'uich_nd_onboarded';

		// "composer" is UiChemy's own Composer Builder (composer-builder/). Picking
		// it switches the MCP surface to one-document pages: see
		// UiChemy_Builder_Context::is_composer_mode().
		const BUILDERS = array( 'elementor', 'bricks', 'gutenberg', 'composer' );

		/**
		 * Import modes, matching `MODES` in new-dashboard/src/dashboard/modes.js.
		 *
		 * 'scratch' is the AI Website Creator. It was listed on the React side
		 * before its screen existed, but never here — so while it was a
		 * coming-soon card that mismatch was invisible, and the moment the flow
		 * went live picking it would have failed validation on write and been
		 * read back as ''. Both lists have to carry every selectable mode.
		 */
		const MODES = array( 'figma', 'compose', 'scratch' );

		/** WP-Cron hook that refreshes the versions cache in the background. */
		const VERSIONS_REFRESH_HOOK = 'uich_nd_refresh_versions';

		public static function boot() {
			// REST routes for read/write live in Uich_ND_Api.
			add_action( self::VERSIONS_REFRESH_HOOK, array( __CLASS__, 'refresh_managed_versions' ) );
		}

		public static function get_builder() {
			$v = (string) get_option( self::OPT_BUILDER, '' );
			return in_array( $v, self::BUILDERS, true ) ? $v : '';
		}

		public static function set_builder( $v ) {
			$v = sanitize_key( (string) $v );
			if ( ! in_array( $v, self::BUILDERS, true ) ) {
				return false;
			}
			return update_option( self::OPT_BUILDER, $v );
		}

		/**
		 * The builder a picker starts on when none is saved - the PHP twin of
		 * defaultBuilder() in new-dashboard/src/dashboard/default-builder.js:
		 * the bundled Composer Builder first, else Elementor or Bricks when the
		 * site runs one, else the block editor. A mode the Composer Builder cannot
		 * serve (Figma Plugin, AI Website Creator) skips it, as modes.js does.
		 *
		 * @param string $mode Mode slug, or '' for "any".
		 * @return string
		 */
		public static function default_builder( $mode = '' ) {
			$limits = array(
				'figma'   => array( 'elementor', 'bricks', 'gutenberg' ),
				'scratch' => array( 'composer', 'elementor', 'gutenberg' ),
			);
			$fits   = static function ( $id ) use ( $mode, $limits ) {
				return '' === $mode || ! isset( $limits[ $mode ] ) || in_array( $id, $limits[ $mode ], true );
			};
			$found  = self::detect_builders();
			foreach ( array( 'composer', 'elementor', 'bricks', 'gutenberg' ) as $id ) {
				if ( ! empty( $found[ $id ]['active'] ) && $fits( $id ) ) {
					return $id;
				}
			}
			return 'elementor';
		}

		/**
		 * Store the default builder when onboarding ends without one.
		 *
		 * The wizard persists a builder only from its builder step, so leaving
		 * from the Welcome screen (or any path that skips that step) finished
		 * onboarding with nothing stored - and the MCP server, which reads this
		 * option, then had nothing but a guess to build with.
		 *
		 * @return string The builder now stored ('' when one already was).
		 */
		public static function ensure_builder() {
			if ( '' !== self::get_builder() ) {
				return '';
			}
			$builder = self::default_builder( self::get_mode() );
			self::set_builder( $builder );
			return $builder;
		}

		public static function get_mode() {
			$v = (string) get_option( self::OPT_MODE, '' );
			return in_array( $v, self::MODES, true ) ? $v : '';
		}

		public static function set_mode( $v ) {
			$v = sanitize_key( (string) $v );
			if ( ! in_array( $v, self::MODES, true ) ) {
				return false;
			}
			return update_option( self::OPT_MODE, $v );
		}

		public static function is_onboarded() {
			// Dev toggle in class-uich-nd-loader.php:
			// UICH_ND_ONBOARDING_PERSIST = false → har refresh pe wizard.
			if ( defined( 'UICH_ND_ONBOARDING_PERSIST' ) && false === UICH_ND_ONBOARDING_PERSIST ) {
				return false;
			}
			return '1' === (string) get_option( self::OPT_ONBOARDED, '0' );
		}

		public static function set_onboarded( $done = true ) {
			return update_option( self::OPT_ONBOARDED, $done ? '1' : '0' );
		}

		/**
		 * Detect which page builders are installed / active on this site.
		 *
		 * @return array { elementor:{installed,active}, bricks:..., gutenberg:..., composer:... }
		 */
		public static function detect_builders() {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$plugins = get_plugins();

			$elementor_file = 'elementor/elementor.php';
			$bricks_theme   = wp_get_theme( 'bricks' );

			return array(
				'elementor' => array(
					'installed' => isset( $plugins[ $elementor_file ] ),
					'active'    => is_plugin_active( $elementor_file ),
				),
				'bricks'    => array(
					'installed' => $bricks_theme->exists(),
					'active'    => 'bricks' === get_stylesheet(),
				),
				'gutenberg' => array(
					// Core block editor always present on supported WP.
					'installed' => true,
					'active'    => true,
				),
				'composer'  => array(
					// Bundled in this plugin, so present whenever it is loaded.
					'installed' => class_exists( 'Uich_CB_Content' ),
					'active'    => class_exists( 'Uich_CB_Content' ) && ( ! function_exists( 'uich_cb_builder_enabled' ) || uich_cb_builder_enabled() ),
				),
			);
		}

		/**
		 * Locate the installed UiChemy plugin file (folder/main.php).
		 *
		 * Matched by TextDomain / Name rather than a fixed folder path, so it
		 * works regardless of the folder name the install zip unpacks to.
		 *
		 * @return string Plugin file relative to wp-content/plugins, or '' if absent.
		 */
		public static function find_uichemy_file() {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			foreach ( get_plugins() as $file => $data ) {
				$text_domain = isset( $data['TextDomain'] ) ? strtolower( (string) $data['TextDomain'] ) : '';
				$name        = isset( $data['Name'] ) ? strtolower( (string) $data['Name'] ) : '';
				if ( 'uichemy' === $text_domain || 'uichemy' === $name ) {
					return (string) $file;
				}
			}
			return '';
		}

		/**
		 * Raw fetch of the full /api/plugins/versions payload from the UiChemy app
		 * (UICH_WEBPAGE_APP_URL). Memoized within the request and cached in a
		 * transient: a successful payload for 30 minutes, a failure marker for
		 * 5 minutes so an unreachable app isn't re-hit (4s timeout) on every
		 * admin request.
		 *
		 * Older builds call the UiChemy API's /plugins/versions instead, which is
		 * left unchanged (its own hardcoded Pro release) for sites not yet updated.
		 *
		 * @param bool $force Skip the cache and fetch again (the background refresh).
		 * @return array  slug => array (e.g. [ 'latest_version' => '1.2.3' ]).
		 */
		private static function fetch_managed_versions_raw( $force = false ) {
			static $memo = null;
			if ( is_array( $memo ) && ! $force ) {
				return $memo;
			}
			if ( $force ) {
				delete_transient( 'uich_nd_managed_versions' );
			}

			$cache_key = 'uich_nd_managed_versions';
			$cached    = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				$memo = isset( $cached['data'] ) && is_array( $cached['data'] ) ? $cached['data'] : array();
				return $memo;
			}

			$result = array();
			$ok     = false;

			$base = defined( 'UICH_WEBPAGE_APP_URL' ) ? UICH_WEBPAGE_APP_URL : 'https://app.uichemy.com';
			$url  = rtrim( $base, '/' ) . '/api/plugins/versions';

			$response = wp_remote_get(
				$url,
				array(
					'timeout' => 4,
					'headers' => array( 'Accept' => 'application/json' ),
				)
			);

			if ( ! is_wp_error( $response ) ) {
				$code = (int) wp_remote_retrieve_response_code( $response );
				if ( $code >= 200 && $code < 300 ) {
					$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
					if ( isset( $decoded['data'] ) && is_array( $decoded['data'] ) ) {
						$result = $decoded['data'];
						$ok     = true;
					}
				}
			}

			// Failure marker: empty data, short TTL.
			set_transient(
				$cache_key,
				array(
					'ok'   => $ok,
					'data' => $result,
				),
				$ok ? 30 * MINUTE_IN_SECONDS : 5 * MINUTE_IN_SECONDS
			);

			$memo = $result;
			return $result;
		}

		/**
		 * Latest versions of every managed plugin (uichemy + the wp.org-hosted
		 * elementor / uichemy / nexter / wp), read from the UiChemy app.
		 * Cached via fetch_managed_versions_raw() (30-min transient, 5 min on
		 * failure; memoized per request).
		 *
		 * @return array  slug => array (e.g. [ 'latest_version' => '1.2.3' ]).
		 */
		public static function get_managed_versions() {
			return self::fetch_managed_versions_raw();
		}

		/**
		 * The cached versions payload, WITHOUT a remote call. For page loads (the dashboard boot data,
		 * its /state route, the Pro update check): QA saw the first dashboard load wait ~15 s on a slow
		 * app because the uncached fetch ran inline. When nothing is cached yet this returns an empty
		 * array and queues refresh_managed_versions() on WP-Cron, which runs in a separate background
		 * request; the next load reads the result from the transient.
		 *
		 * @return array slug => array.
		 */
		public static function cached_managed_versions() {
			$cached = get_transient( 'uich_nd_managed_versions' );
			if ( is_array( $cached ) ) {
				return isset( $cached['data'] ) && is_array( $cached['data'] ) ? $cached['data'] : array();
			}
			self::schedule_versions_refresh();
			// No WP-Cron (DISABLE_WP_CRON) or a blocked loopback leaves the event unrun, so the cache never
			// filled (QA). Then refresh at the end of this request, after the response is sent.
			$next = wp_next_scheduled( self::VERSIONS_REFRESH_HOOK );
			if ( ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) || ( $next && $next < time() - MINUTE_IN_SECONDS ) ) {
				self::refresh_after_response();
			}
			return array();
		}

		/** Run one refresh on shutdown, after the response has been flushed to the browser where the server allows it. */
		private static function refresh_after_response() {
			static $queued = false;
			if ( $queued || get_transient( 'uich_nd_versions_lock' ) ) {
				return;
			}
			$queued = true;
			set_transient( 'uich_nd_versions_lock', 1, MINUTE_IN_SECONDS );
			add_action(
				'shutdown',
				function () {
					if ( function_exists( 'fastcgi_finish_request' ) ) {
						fastcgi_finish_request();
					} elseif ( function_exists( 'litespeed_finish_request' ) ) {
						litespeed_finish_request();
					}
					wp_clear_scheduled_hook( self::VERSIONS_REFRESH_HOOK );
					self::refresh_managed_versions();
					delete_transient( 'uich_nd_versions_lock' );
				},
				PHP_INT_MAX
			);
		}

		/** Queue one background refresh (deduplicated) and nudge WP-Cron without waiting for it. */
		public static function schedule_versions_refresh() {
			if ( ! wp_next_scheduled( self::VERSIONS_REFRESH_HOOK ) ) {
				wp_schedule_single_event( time(), self::VERSIONS_REFRESH_HOOK );
			}
			// WordPress spawns cron once per request at wp_loaded, before this event existed;
			// spawn_cron() is a non-blocking loopback (0.01 s timeout) and has its own lock.
			if ( function_exists( 'spawn_cron' ) && ! wp_doing_cron() && ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ) {
				spawn_cron();
			}
		}

		/**
		 * WP-Cron callback: fetch the payload from the app (the one remote call), cache it, and let
		 * listeners react (UiChemy Pro re-applies its update notice with the fresh data).
		 */
		public static function refresh_managed_versions() {
			self::fetch_managed_versions_raw( true );
			do_action( 'uich_nd_versions_refreshed' );
		}

		/**
		 * API-reported latest version for a single wp.org-hosted managed plugin
		 * slug (elementor / uichemy / nexter / wp), or '' if the API has no value.
		 *
		 * @param string $slug
		 * @return string
		 */
		public static function get_managed_latest( $slug ) {
			// Cached only (status routes call this on every load); callers fall back to wp.org data when empty.
			$all = self::cached_managed_versions();
			if ( isset( $all[ $slug ]['latest_version'] ) && '' !== (string) $all[ $slug ]['latest_version'] ) {
				return (string) $all[ $slug ]['latest_version'];
			}
			return '';
		}

		/**
		 * Latest published UiChemy release (version + zip URL). Read FRESH from the
		 * API on every request (no persistent cache) — UiChemy's version is set
		 * manually on the API, so a change must reflect immediately rather than
		 * waiting up to an hour like the wp.org plugins.
		 *
		 * @return array { version:string, zip_url:string }  Empty strings on failure.
		 */
		public static function get_uichemy_latest() {
			$all = self::fetch_managed_versions_raw();
			$p   = isset( $all['uichemy'] ) && is_array( $all['uichemy'] ) ? $all['uichemy'] : array();
			return array(
				'version' => isset( $p['latest_version'] ) ? (string) $p['latest_version'] : '',
				'zip_url' => isset( $p['zip_url'] ) ? (string) $p['zip_url'] : '',
			);
		}

		/**
		 * Latest published UiChemy Pro release (version + zip URL), from the app's
		 * `uichemy_pro` entry. Pro is not on wordpress.org, so that entry is the only
		 * place its version and package live: it is the newest release uploaded in
		 * the app's admin Downloads page, read via the cached versions payload (a
		 * new release shows up within 30 minutes).
		 *
		 * The version is reported through detect_uichemy_pro() for display; the
		 * package itself is fetched through the app's /api/plugins/uichemy-pro/download
		 * redirect (Uich_ND_Installer::uichemy_pro_zip_url) rather than this zip_url,
		 * so the installer never hardcodes a host.
		 *
		 * `package` carries the signed package fields (package_sha256,
		 * package_signature, package_key_id, package_size) that
		 * Uich_ND_Package_Verifier checks before installing; null when the release
		 * is unsigned.
		 *
		 * @param bool $remote False: cached value only, never a remote call (page loads).
		 * @return array { version:string, zip_url:string, package:array|null }  Empty strings on failure.
		 */
		public static function get_uichemy_pro_latest( $remote = true ) {
			$all = $remote ? self::fetch_managed_versions_raw() : self::cached_managed_versions();
			$p   = isset( $all['uichemy_pro'] ) && is_array( $all['uichemy_pro'] ) ? $all['uichemy_pro'] : array();
			return array(
				'version' => isset( $p['latest_version'] ) ? (string) $p['latest_version'] : '',
				'zip_url' => isset( $p['zip_url'] ) ? (string) $p['zip_url'] : '',
				'package' => class_exists( 'Uich_ND_Package_Verifier' ) ? Uich_ND_Package_Verifier::meta_from_api( $p ) : null,
			);
		}


		/**
		 * Report the UiChemy (Composer widget + MCP) runtime state to the dashboard.
		 *
		 * UiChemy is BUNDLED — its runtime ships inside this plugin under
		 * uichemy-composer/ (see Uich_Composer_Loader). There is no separate plugin
		 * to find, install, activate or update, so this always reports
		 * installed + active + bundled, which retires every dependent surface at
		 * once with no JS changes:
		 *   • App.jsx's `error:uichemy` full-page gate never triggers
		 *     (it keys off `uichemy.active === false`)
		 *   • the builder step's Continue stops running the install path
		 *     (builderContinueIntent resolves to 'continue')
		 *   • UiChemyUpdateNotice returns null (`update_available` false)
		 *   • BuilderScreen's "Required · UiChemy" card hides itself (`bundled`)
		 *
		 * This used to be conditional on UICH_COMPOSER_MERGED, which was wrong:
		 * that constant is only defined when the merged runtime actually boots,
		 * and Uich_Composer_Loader deliberately stands down (without defining it)
		 * whenever a standalone UiChemy / UiChemy Pro plugin is active. On such a
		 * site detection fell through to hunting for a standalone plugin, matched
		 * the FIRST one whose text domain is `uichemy` — the inactive free copy,
		 * even when Pro was the active one — and reported active:false, which
		 * blocked the entire dashboard behind an "Activate UiChemy" screen for a
		 * plugin that is bundled and cannot be activated separately.
		 *
		 * Shipping the runtime is what makes it installed, so this no longer
		 * depends on load-order or on what else happens to be active.
		 *
		 * @return array { installed:bool, active:bool, bundled:bool, file:string,
		 *                 version:string, latest_version:?string, update_available:bool }
		 */
		public static function detect_uichemy() {
			return array(
				'installed'        => true,
				'active'           => true,
				'bundled'          => true,
				'file'             => '',
				'version'          => defined( 'UICHEMY_VERSION' ) ? (string) UICHEMY_VERSION : UICH_VERSION,
				'latest_version'   => null,
				'update_available' => false,
			);
		}

		/* ---------- UiChemy Pro (separate premium plugin) ---------- */

		/**
		 * Plugin FILE names a UiChemy Pro build ships as.
		 *
		 * Matched on the file's basename rather than a `folder/file.php` slug,
		 * because the folder the zip unpacks to is not guaranteed (it can carry a
		 * version suffix, or be renamed by whoever repackaged it) — the same
		 * reasoning Uich_Composer_Takeover::standalone_plugins() uses.
		 *
		 * Free UiChemy shares the `uichemy` text domain with Pro, so matching on
		 * text domain alone cannot tell them apart; that is exactly the bug called
		 * out in detect_uichemy()'s docblock, where detection picked the inactive
		 * FREE copy while Pro was the active one. Filenames can.
		 *
		 * Extend via the `uich_uichemy_pro_files` filter if a build ever ships
		 * under a different name.
		 *
		 * @return string[]
		 */
		public static function uichemy_pro_files() {
			$files = array( 'uichemy-pro.php' );

			/**
			 * Filter the plugin filenames recognised as UiChemy Pro.
			 *
			 * @param string[] $files Basenames, e.g. 'uichemy-pro.php'.
			 */
			$files = (array) apply_filters( 'uich_uichemy_pro_files', $files );

			return array_values( array_filter( array_map( 'strval', $files ) ) );
		}

		/**
		 * Locate an installed UiChemy Pro plugin.
		 *
		 * Two passes, cheapest first: the filename match above, then a header
		 * fallback for a build whose file was renamed but whose `Name` still says
		 * so. The fallback skips the bundled free plugin (uichemy.php) outright and
		 * matches "pro" only as a WHOLE WORD — a substring test wrongly flagged the
		 * free copy once its marketing name gained "Prompts" ("...Convert Figma,
		 * Prompts and AI Builds..."), which made every Pro-install path report the
		 * free plugin as an already-active Pro and silently do nothing.
		 *
		 * @return string Plugin file relative to wp-content/plugins, or '' if absent.
		 */
		public static function find_uichemy_pro_file() {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			$plugins   = get_plugins();
			$pro_files = self::uichemy_pro_files();

			foreach ( $plugins as $file => $data ) {
				if ( in_array( basename( (string) $file ), $pro_files, true ) ) {
					return (string) $file;
				}
			}

			foreach ( $plugins as $file => $data ) {
				// The bundled free plugin shares the `uichemy` text domain, so it can
				// never stand in for Pro no matter what its display name contains.
				if ( 'uichemy.php' === basename( (string) $file ) ) {
					continue;
				}

				$domain = isset( $data['TextDomain'] ) ? strtolower( (string) $data['TextDomain'] ) : '';
				$name   = isset( $data['Name'] ) ? strtolower( (string) $data['Name'] ) : '';
				if ( 'uichemy' === $domain && preg_match( '/\bpro\b/', $name ) ) {
					return (string) $file;
				}
			}

			return '';
		}

		/**
		 * Report the UiChemy Pro state to the dashboard.
		 *
		 * Unlike detect_uichemy(), this is a REAL detection: the free runtime is
		 * bundled inside this plugin, but Pro is a separate premium plugin that
		 * has to be downloaded, installed and activated (see
		 * Uich_ND_Installer::install_uichemy_pro).
		 *
		 * `is_pro` is the answer the UI should actually gate on — it is the same
		 * `uichemy_is_pro()` every Pro feature reads, so it stays true for a site
		 * that unlocks Pro some other way (the UICHEMY_PRO constant, or the
		 * `uich_composer_is_pro` filter) and would otherwise be nagged to install a
		 * plugin it does not need. `installed` / `active` describe the plugin
		 * itself, which is what the install button needs to pick its next step.
		 *
		 * @param bool $remote False: cached latest version only, never a remote call (page loads).
		 * @return array { installed:bool, active:bool, is_pro:bool, file:string,
		 *                 version:string, latest_version:string, update_available:bool,
		 *                 zip_configured:bool }
		 */
		public static function detect_uichemy_pro( $remote = true ) {
			if ( ! function_exists( 'is_plugin_active' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			$file    = self::find_uichemy_pro_file();
			$active  = '' !== $file && is_plugin_active( $file );
			$version = '';

			// The installed version comes from WordPress' own plugin data (the `Version:`
			// header), NOT from a constant the Pro plugin defines. Same as every other
			// managed plugin here, and it works for an inactive copy too — a constant only
			// exists once that plugin has actually loaded.
			if ( '' !== $file ) {
				$all     = function_exists( 'get_plugins' ) ? get_plugins() : array();
				$version = isset( $all[ $file ]['Version'] ) ? (string) $all[ $file ]['Version'] : '';
			}

			// Latest published Pro version, from the app's `uichemy_pro` entry. Only
			// looked up for a site that HAS Pro installed — an absent plugin has
			// nothing to compare against, and the call is a remote request.
			//
			// `update_available` is actionable: Uich_ND_Installer::install_uichemy_pro()
			// routes to its update branch when this is true, so the WP dashboard's Pro
			// card and the Figma Site Check both get a button that can actually clear
			// the state.
			$latest = '';
			if ( '' !== $file ) {
				// Page loads pass $remote = false: cached value only, refreshed in the background.
				$pro_latest = self::get_uichemy_pro_latest( $remote );
				$latest     = (string) $pro_latest['version'];
			}
			$update_available = ( '' !== $latest && '' !== $version )
				? version_compare( $version, $latest, '<' )
				: false;

			return array(
				'installed'        => '' !== $file,
				'active'           => $active,
				'is_pro'           => function_exists( 'uichemy_is_pro' ) ? (bool) uichemy_is_pro() : false,
				'file'             => $file,
				'version'          => $version,
				'latest_version'   => $latest,
				'update_available' => $update_available,
				// Lets the UI say "ask your administrator to configure the download"
				// instead of firing a request that can only fail.
				'zip_configured'   => class_exists( 'Uich_ND_Installer' )
					? Uich_ND_Installer::has_uichemy_pro_zip()
					: false,
			);
		}

		/**
		 * Snapshot of the environment for the wizard's Step 0.
		 *
		 * Each field is mirrored by an *_ok boolean so the React side
		 * routes to the right calm-error card without re-running checks.
		 */
		public static function env_check() {
			global $wp_version;

			$required_ext = array( 'json', 'mbstring' );
			$missing_ext  = array_values(
				array_filter(
					$required_ext,
					static function ( $ext ) {
						return ! extension_loaded( $ext ); }
				)
			);

			$memory_raw   = (string) ini_get( 'memory_limit' );
			$memory_bytes = wp_convert_hr_to_bytes( $memory_raw );
			$memory_ok    = $memory_bytes >= ( 128 * 1024 * 1024 );

			return array(
				'wp_version'   => $wp_version,
				// Minimum is 6.9.0, but compare against '6.9': WP reports majors
				// without a patch part, so '6.9.0' would reject 6.9 itself.
				'wp_ok'        => version_compare( $wp_version, '6.9', '>=' ),
				'php_version'  => PHP_VERSION,
				'php_ok'       => version_compare( PHP_VERSION, '7.4', '>=' ),
				'is_admin'     => current_user_can( 'manage_options' ),
				'memory'       => $memory_raw,
				'memory_bytes' => (int) $memory_bytes,
				'memory_ok'    => $memory_ok,
				'missing_ext'  => $missing_ext,
				'ext_ok'       => empty( $missing_ext ),
			);
		}

		/**
		 * Snapshot of connection-time checks (permalinks, REST, site
		 * reachability, app-passwords availability).
		 *
		 * Run at boot so the wizard surfaces the right calm-error card
		 * before the user wastes time clicking through.
		 */
		public static function connection_check() {
			$permalinks_pretty = '' !== get_option( 'permalink_structure' );

			// REST API "disabled" detection — the two common patterns.
			$rest_disabled_plugin = false;
			if ( function_exists( 'is_plugin_active' ) ) {
				$rest_disabled_plugin = is_plugin_active( 'disable-json-api/disable-json-api.php' )
					|| is_plugin_active( 'disable-wp-rest-api/disable-wp-rest-api.php' );
			}
			$rest_filter_blocking = false;
			if ( has_filter( 'rest_authentication_errors' ) ) {
				$saved_user_id = get_current_user_id();
				$probe         = apply_filters( 'rest_authentication_errors', null );
				if ( is_wp_error( $probe ) ) {
					// WordPress core itself hooks this filter (rest_cookie_check_errors).
					// This check runs on a normal admin page load — NOT inside a REST
					// request — so core returns an expected cookie/nonce/not-logged-in
					// error. That does NOT mean REST is blocked, so ignore those codes;
					// only a different error (a plugin hard-disabling REST) counts.
					$expected_codes       = array( 'rest_cookie_invalid_nonce', 'rest_not_logged_in', 'rest_cookie_invalid_token' );
					$rest_filter_blocking = ! in_array( $probe->get_error_code(), $expected_codes, true );
				}
				if ( get_current_user_id() !== $saved_user_id ) {
					wp_set_current_user( $saved_user_id );
				}
			}
			$rest_ok = ! ( $rest_disabled_plugin || $rest_filter_blocking );

			// Reachable: localhost / private IPs / .local TLDs fail
			// reachability from public Figma plugin / MCP servers.
			$host       = (string) wp_parse_url( get_option( 'siteurl' ), PHP_URL_HOST );
			$private_re = '/(^localhost$)|(^127\.)|(^10\.)|(^192\.168\.)|(^172\.(1[6-9]|2[0-9]|3[01])\.)|(\.(test|local|localhost)$)/i';
			$reachable  = ! preg_match( $private_re, (string) $host );

			// Honor the actual filtered availability — including our own
			// `wp_is_application_passwords_available` force-override.
			// Using `is_native_site_available()` here temporarily strips
			// the force filter, which made the error screen re-appear
			// even after the user clicked "Enable for my account".
			$app_passwords_ok = function_exists( 'wp_is_application_passwords_available' )
				? (bool) wp_is_application_passwords_available()
				: false;

			// Attribution, only when there is a real block to attribute.
			$blocker = ( ! $app_passwords_ok && class_exists( 'Uich_ND_App_Password' ) )
				? Uich_ND_App_Password::detect_blocker()
				: null;

			return array(
				'permalinks_pretty' => $permalinks_pretty,
				'permalinks_ok'     => $permalinks_pretty,
				'rest_ok'           => $rest_ok,
				'security_blocking' => $blocker,
				'reachable'         => $reachable,
				'reachable_ok'      => $reachable,
				'host'              => $host,
				'app_passwords_ok'  => $app_passwords_ok,
			);
		}

		/**
		 * True when the current request is served from a local host
		 * (localhost / 127.0.0.1 / ::1 / *.local / *.test / *.localhost).
		 */
		public static function is_localhost() {
			// Derive the host from the site's OWN configured URL, not the request
			// Host header ($_SERVER['HTTP_HOST']), which a client can spoof (e.g.
			// `Host: localhost`) to force a localhost verdict. home_url() is
			// admin-set and stable per site.
			$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			if ( '' === $host ) {
				return false;
			}
			return 0 === strpos( $host, 'localhost' )
				|| 0 === strpos( $host, '127.0.0.1' )
				|| 0 === strpos( $host, '[::1]' )
				|| (bool) preg_match( '/\.(local|test|localhost)(:\d+)?$/', $host );
		}

		/**
		 * Read-only snapshot for the dashboard's local-env error card.
		 * No setter — the user edits wp-config.php themselves.
		 *
		 *   available — render the card at all? True for a hostname-detected
		 *               localhost OR any non-SSL (HTTP) site. WordPress blocks
		 *               Application Passwords over HTTP unless the environment
		 *               is 'local'/'development', so the wp-config snippet is
		 *               the fix on every HTTP host — not just *.local / 127.0.0.1
		 *               (covers QA running on a LAN IP or a custom HTTP domain).
		 *   current   — current value of WP_ENVIRONMENT_TYPE
		 *   snippet   — exact line to paste into wp-config.php
		 */
		public static function get_local_env_state() {
			$current = function_exists( 'wp_get_environment_type' )
				? wp_get_environment_type()
				: ( defined( 'WP_ENVIRONMENT_TYPE' ) ? WP_ENVIRONMENT_TYPE : 'production' );
			return array(
				'available' => self::is_localhost() || ! is_ssl(),
				'current'   => (string) $current,
				'snippet'   => "define( 'WP_ENVIRONMENT_TYPE', 'local' );",
			);
		}
	}
}
