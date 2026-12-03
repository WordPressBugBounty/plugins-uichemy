<?php
/**
 * Builder installer / activator for the new dashboard.
 *
 * Drives the wizard's "Install <builder>" affordance:
 *
 *   elementor → install from wordpress.org if missing, then activate.
 *   bricks    → activate the theme if already installed (it's premium,
 *               so we can't pull it from WP repo); otherwise return a
 *               `redirect` action pointing at bricksbuilder.io so the
 *               React side can open the buy page in a new tab.
 *   gutenberg → always present; nothing to do.
 *
 * @package Uichemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_ND_Installer' ) ) {

	final class Uich_ND_Installer {

		const ELEMENTOR_FILE      = 'elementor/elementor.php';
		const ELEMENTOR_WPORG_URL = 'https://wordpress.org/plugins/elementor/';
		const BRICKS_BUY_URL      = 'https://bricksbuilder.io/';

		public static function boot() {
			// Self-heal on every admin request: a site provisioned by seeding
			// `active_plugins` directly (e.g. via REST) never runs Elementor's
			// `register_activation_hook`, so `elementor_active_kit` is never
			// set and Elementor's editor shows its "no default kit" dialog.
			// That dialog's own "Recreate Kit" button just opens Elementor's
			// Tools page in a new tab and doesn't reload the original editor,
			// so proactively repairing the option here is what actually fixes it.
			add_action( 'admin_init', array( __CLASS__, 'ensure_elementor_kit' ) );

			// On-demand class — REST handler in Uich_ND_Api calls install_or_activate.
		}

		/**
		 * @param string $builder One of 'elementor' | 'bricks' | 'gutenberg'.
		 * @return array|WP_Error  { ok, action, builder, message, redirect?, detected }
		 */
		public static function install_or_activate( $builder ) {
			$builder = sanitize_key( $builder );

			switch ( $builder ) {
				case 'elementor':
					return self::handle_elementor();

				case 'bricks':
					return self::handle_bricks();

				case 'gutenberg':
					return array(
						'ok'       => true,
						'action'   => 'noop',
						'builder'  => 'gutenberg',
						'message'  => __( 'Gutenberg is built into WordPress.', 'uichemy' ),
						'detected' => Uich_ND_Settings::detect_builders(),
					);

				default:
					return new WP_Error( 'invalid_builder', __( 'Unknown builder.', 'uichemy' ), array( 'status' => 400 ) );
			}
		}

		/* ---------- Elementor ---------- */

		private static function handle_elementor() {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			$plugins = get_plugins();
			$file    = self::ELEMENTOR_FILE;

			if ( ! isset( $plugins[ $file ] ) ) {
				// Not installed → send the user to the wordpress.org page
				// so they install it from the trusted source themselves.
				return array(
					'ok'       => true,
					'action'   => 'redirect',
					'builder'  => 'elementor',
					'message'  => __( 'Install Elementor from WordPress.org, then come back.', 'uichemy' ),
					'redirect' => self::ELEMENTOR_WPORG_URL,
					'detected' => Uich_ND_Settings::detect_builders(),
				);
			}

			if ( is_plugin_active( $file ) ) {
				self::ensure_elementor_kit();
				return self::success( 'elementor', 'already_active', __( 'Elementor is already active.', 'uichemy' ) );
			}

			$result = self::activate_or_link( $file, 'elementor', __( 'Elementor activated.', 'uichemy' ) );

			if ( is_plugin_active( $file ) ) {
				self::ensure_elementor_kit();
			}

			return $result;
		}

		public static function ensure_elementor_kit() {
			if ( ! defined( 'ELEMENTOR_VERSION' ) ) {
				return;
			}

			$active_id = get_option( 'elementor_active_kit' );
			if ( $active_id && 'elementor_library' === get_post_type( $active_id ) && 'trash' !== get_post_status( $active_id ) ) {
				return; // Already have a valid kit.
			}

			// NOTE: Elementor's static `Manager::create_default_kit()` is NOT safe
			// to call here — it early-returns whenever `elementor_active_kit` is
			// already set at all, even to a broken/trashed/deleted post id, so it
			// can't repair the exact situation we're in. Use the kits_manager
			// instance's `create_default()`, which unconditionally creates a kit,
			// and set the option ourselves.
			if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->kits_manager ) ) {
				$kits_manager = \Elementor\Plugin::$instance->kits_manager;
				$new_id       = 0;

				if ( method_exists( $kits_manager, 'create_default' ) ) {
					$new_id = (int) $kits_manager->create_default();
				} elseif ( method_exists( $kits_manager, 'create_default_kit' ) ) {
					$new_id = (int) $kits_manager->create_default_kit();
				}

				if ( $new_id > 0 ) {
					update_option( 'elementor_active_kit', $new_id );
					return;
				}
			}

			// Fallback mirroring Manager::create_default_kit(), in case Elementor's
			// classes aren't autoloadable yet in this request.
			$id = wp_insert_post(
				array(
					'post_title'  => __( 'Default Kit', 'uichemy' ),
					'post_type'   => 'elementor_library',
					'post_status' => 'publish',
					'meta_input'  => array(
						'_elementor_edit_mode'     => 'builder',
						'_elementor_template_type' => 'kit',
					),
				)
			);

			if ( $id && ! is_wp_error( $id ) ) {
				update_option( 'elementor_active_kit', $id );
			}
		}

		/**
		 * Try silent activation in-process. If the plugin's bootstrap
		 * throws (e.g. Elementor 4.1.x cloud-library uncaught 403), or
		 * activation otherwise fails, hand the user a one-click WP
		 * activation URL — `plugins.php` sandboxes the plugin include
		 * and surfaces errors gracefully, where our REST request just
		 * returns a "critical error" 500.
		 *
		 * @return array Response payload (ok+action) — never a WP_Error,
		 *               because the activate_url fallback always works.
		 */
		private static function activate_or_link( $file, $builder, $success_message ) {
			$threw = null;
			try {
				$result = activate_plugin( $file, '', false, true );
				if ( is_wp_error( $result ) ) {
					$threw = $result->get_error_message();
				}
			} catch ( \Throwable $e ) {
				$threw = $e->getMessage();
			}

			// Belt-and-braces — re-check the live state. activate_plugin
			// can persist into active_plugins even when its sandbox
			// include throws; conversely a successful return on a stale
			// cache can lie.
			$is_active = function_exists( 'is_plugin_active' ) ? is_plugin_active( $file ) : false;
			if ( $is_active && ! $threw ) {
				return self::success( $builder, 'activated', $success_message );
			}

			return array(
				'ok'           => true,
				'action'       => 'activate_url',
				'builder'      => $builder,
				'message'      => $threw
					? __( 'Activation needs to finish in WP-Admin.', 'uichemy' )
					: __( 'Click to activate in WP-Admin.', 'uichemy' ),
				'activate_url' => self::activation_url( $file ),
				'detected'     => Uich_ND_Settings::detect_builders(),
			);
		}

		/**
		 * Standard WP activation URL with nonce. plugins.php's activate
		 * action sandboxes the include — if the plugin's bootstrap
		 * throws, WP surfaces the error instead of 500'ing the response.
		 * Tagged with `from=uichemy` so the post-activate hook (in
		 * class-uich-nd-menu.php) can bounce the user back here.
		 */
		private static function activation_url( $plugin_file ) {
			return wp_nonce_url(
				self_admin_url( 'plugins.php?action=activate&from=uichemy&plugin=' . urlencode( $plugin_file ) ),
				'activate-plugin_' . $plugin_file
			);
		}

		/* ---------- Bricks ---------- */

		private static function handle_bricks() {
			$theme = wp_get_theme( 'bricks' );

			// Premium theme — can't pull from a public repo. If absent
			// we point the user at the buy page; if present, just switch.
			if ( ! $theme->exists() ) {
				return array(
					'ok'       => true,
					'action'   => 'redirect',
					'builder'  => 'bricks',
					'message'  => __( 'Bricks is a premium theme. Install it from bricksbuilder.io, then come back.', 'uichemy' ),
					'redirect' => self::BRICKS_BUY_URL,
					'detected' => Uich_ND_Settings::detect_builders(),
				);
			}

			if ( 'bricks' === get_stylesheet() ) {
				return self::success( 'bricks', 'already_active', __( 'Bricks theme is already active.', 'uichemy' ) );
			}

			// Switching the site theme is its own capability. Without it the step is
			// skipped with a notice instead of failing the rest of the flow.
			if ( ! current_user_can( 'switch_themes' ) ) {
				return array(
					'ok'       => true,
					'action'   => 'skipped',
					'builder'  => 'bricks',
					'message'  => __( 'Bricks is installed, but your account cannot switch themes. Ask an administrator to activate it.', 'uichemy' ),
					'detected' => Uich_ND_Settings::detect_builders(),
				);
			}

			switch_theme( 'bricks' );

			return self::success( 'bricks', 'activated', __( 'Bricks theme activated.', 'uichemy' ) );
		}

		/* ---------- UiChemy (Composer widget + MCP) ---------- */

		/**
		 * One-click activate for UiChemy (the Composer widget + MCP).
		 *
		 * UiChemy is bundled inside this plugin, so it is always installed and
		 * never has a separate update (detect_uichemy() reports bundled). The REST
		 * route stays for the dashboard and the Figma Site Check, which still call
		 * it: it answers already_active, or activates the located file.
		 *
		 * @return array|WP_Error
		 */
		public static function install_uichemy() {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			$file = Uich_ND_Settings::find_uichemy_file();
			if ( ! $file ) {
				return new WP_Error(
					'uichemy_missing',
					__( 'The plugin could not be located. Activate it from the Plugins screen.', 'uichemy' ),
					array( 'status' => 500 )
				);
			}

			if ( is_plugin_active( $file ) ) {
				return self::uichemy_payload( 'already_active', __( 'The plugin is already active.', 'uichemy' ) );
			}
			return self::activate_uichemy_file( $file );
		}

		/**
		 * Activate the UiChemy plugin file in-process; fall back to a sandboxed
		 * WP-Admin activation URL if its bootstrap throws (so we never 500).
		 *
		 * @param string $file            Plugin file relative to the plugins dir.
		 * @param string $success_action  Payload action on success (activated | updated).
		 * @param string $success_message Payload message on success; defaults to install copy.
		 * @return array
		 */
		private static function activate_uichemy_file( $file, $success_action = 'activated', $success_message = null ) {
			if ( null === $success_message ) {
				$success_message = __( 'Plugin installed and activated.', 'uichemy' );
			}
			$threw = null;
			try {
				$result = activate_plugin( $file, '', false, true );
				if ( is_wp_error( $result ) ) {
					$threw = $result->get_error_message();
				}
			} catch ( \Throwable $e ) {
				$threw = $e->getMessage();
			}

			$is_active = function_exists( 'is_plugin_active' ) ? is_plugin_active( $file ) : false;
			if ( $is_active && ! $threw ) {
				return self::uichemy_payload( $success_action, $success_message );
			}

			return array(
				'ok'           => true,
				'action'       => 'activate_url',
				'plugin'       => 'uichemy',
				'message'      => $threw
					? __( 'Plugin installed. Finish activation in WP-Admin.', 'uichemy' )
					: __( 'Plugin installed. Click to activate in WP-Admin.', 'uichemy' ),
				'activate_url' => self::activation_url( $file ),
				'uichemy'      => Uich_ND_Settings::detect_uichemy(),
			);
		}

		/* ---------- UiChemy Pro (premium plugin, installed from a zip) ---------- */

		/**
		 * UiChemy Pro install package — resolved from the UiChemy app instead of a
		 * hardcoded URL.
		 *
		 * `{UICH_WEBPAGE_APP_URL}/api/plugins/uichemy-pro/download` 302-redirects to
		 * the newest release uploaded in the app's admin Downloads page;
		 * download_signed_pro() follows it and checks the release signature.
		 * The version behind that redirect is the `uichemy_pro` entry of
		 * `/api/plugins/versions` — so a new Pro release never needs a plugin update.
		 * (Older builds use the UiChemy API's /plugins/uichemy-pro/download, which
		 * is left unchanged for sites not yet updated.)
		 *
		 * The filter is the only override, and it exists for the case the endpoint
		 * can't cover: a URL that has to be built at runtime (a per-site token, a
		 * staging mirror). Returning '' from it keeps the whole Pro flow visible but
		 * inert — the onboarding step and the rail card then say the download isn't
		 * configured rather than firing a request that can only fail
		 * (detect_uichemy_pro() ships `zip_configured` for exactly that).
		 *
		 * @return string Empty string when the filter clears it.
		 */
		private static function uichemy_pro_zip_url() {
			$url = self::app_base_url() . '/api/plugins/uichemy-pro/download';

			/**
			 * Filter the UiChemy Pro download URL.
			 *
			 * The result must still point at an official package origin (see
			 * is_official_package_url()); anything else is refused at install time.
			 *
			 * @param string $url The app download endpoint, or '' to disable the flow.
			 */
			return trim( (string) apply_filters( 'uich_uichemy_pro_zip_url', $url ) );
		}

		/**
		 * Origins a UiChemy Pro package may be downloaded from.
		 *
		 * The official app host over HTTPS, plus the app origin configured in
		 * wp-config.php through UICH_WEBPAGE_APP_URL (a local or staging app used
		 * during development), exactly as configured.
		 *
		 * @return array[] List of { scheme, host, port } origins.
		 */
		private static function official_package_origins() {
			$origins = array(
				array(
					'scheme' => 'https',
					'host'   => 'app.uichemy.com',
					'port'   => 443,
				),
			);

			if ( defined( 'UICH_WEBPAGE_APP_URL' ) ) {
				$origin = self::url_origin( (string) UICH_WEBPAGE_APP_URL );
				if ( $origin ) {
					$origins[] = $origin;
				}
			}

			return $origins;
		}

		/**
		 * Scheme, host and port of a URL, or null when it is not an absolute http(s) URL.
		 *
		 * @param string $url URL.
		 * @return array|null
		 */
		private static function url_origin( $url ) {
			$parts = wp_parse_url( trim( (string) $url ) );
			if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
				return null;
			}
			$scheme = strtolower( (string) $parts['scheme'] );
			if ( 'https' !== $scheme && 'http' !== $scheme ) {
				return null;
			}
			if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
				return null;
			}
			return array(
				'scheme' => $scheme,
				'host'   => strtolower( (string) $parts['host'] ),
				'port'   => isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 ),
			);
		}

		/**
		 * Whether a package URL points at an official UiChemy origin.
		 *
		 * @param string $url Package URL.
		 * @return bool
		 */
		public static function is_official_package_url( $url ) {
			$origin = self::url_origin( $url );
			if ( ! $origin ) {
				return false;
			}
			foreach ( self::official_package_origins() as $allowed ) {
				if ( $allowed === $origin ) {
					return true;
				}
			}
			return false;
		}

		/** UiChemy app base URL (UICH_WEBPAGE_APP_URL overrides production). */
		private static function app_base_url() {
			return rtrim( defined( 'UICH_WEBPAGE_APP_URL' ) ? (string) UICH_WEBPAGE_APP_URL : 'https://app.uichemy.com', '/' );
		}

		/**
		 * Download the latest UiChemy Pro package, and return it only when it is
		 * the signed release.
		 *
		 * The URL must first be an official UiChemy origin (is_official_package_url(),
		 * checked before any request). The app's /api/plugins/versions publishes an
		 * Ed25519 signature over `uichemy-pro|<version>|<sha256>`, made with a
		 * release key the app never holds. Uich_ND_Package_Verifier checks it
		 * against the public keys built into this plugin, then downloads the
		 * version-pinned package (at most two redirects, every hop https and an
		 * allowed host) and compares size and SHA-256. An unsigned, wrongly signed
		 * or altered package never reaches the upgrader.
		 *
		 * @param string $zip_url uichemy_pro_zip_url().
		 * @return string|WP_Error Temp file path (deleted by install_plugin_from_zip).
		 */
		private static function download_signed_pro( $zip_url ) {
			// Plugin code is installed only from an official UiChemy origin.
			if ( ! self::is_official_package_url( $zip_url ) ) {
				return new WP_Error(
					'uichemy_untrusted_package',
					__( 'The UiChemy Pro download link does not point to an official UiChemy address, so it was not installed. Remove any custom download link and try again.', 'uichemy' ),
					array( 'status' => 400 )
				);
			}

			$latest = Uich_ND_Settings::get_uichemy_pro_latest();
			$meta   = isset( $latest['package'] ) && is_array( $latest['package'] ) ? $latest['package'] : null;
			$url    = $meta ? add_query_arg( 'version', rawurlencode( $meta['version'] ), $zip_url ) : $zip_url;

			$package = Uich_ND_Package_Verifier::download( $url, $meta, self::app_base_url() );
			if ( is_wp_error( $package ) ) {
				$package->add_data( array( 'status' => 502 ) );
			}
			return $package;
		}

		/**
		 * Is a Pro package URL configured at all?
		 *
		 * Read by Uich_ND_Settings::detect_uichemy_pro() so the UI can offer the
		 * step honestly — describing what Pro unlocks and saying the download
		 * isn't set up yet — instead of showing a button that always errors.
		 *
		 * @return bool
		 */
		public static function has_uichemy_pro_zip() {
			return '' !== self::uichemy_pro_zip_url();
		}

		/**
		 * One-click install + activate for UiChemy Pro.
		 *
		 * Mirrors install_uichemy() (the path built for the old standalone free
		 * plugin), because the user-visible contract is the same three cases:
		 *
		 *   already active     → already_active (noop)
		 *   installed/inactive → activate in-process, WP-Admin fallback on throw
		 *   not installed      → download the zip, install, then activate
		 *
		 * A fourth case sits in front of those: when the installed version is behind
		 * the API's published one, this routes to update_uichemy_pro() instead. Same
		 * shape as install_uichemy() — ONE endpoint behind every surface, so the WP
		 * dashboard's Pro card and the Figma Site Check's "Update" button both post
		 * here and the server decides what the site actually needs.
		 *
		 * @return array|WP_Error
		 */
		public static function install_uichemy_pro() {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			$file = Uich_ND_Settings::find_uichemy_pro_file();

			// Writing plugin files and activating plugins are their own permissions,
			// whoever calls this. Core already refuses install and update when file
			// changes are switched off or on a multisite sub-site.
			$denied = new WP_Error(
				'uichemy_pro_forbidden',
				__( 'You do not have permission to install or activate plugins on this site.', 'uichemy' ),
				array( 'status' => 403 )
			);

			// Already installed → update it if it's behind, else activate it (or report
			// that it already is).
			if ( $file ) {
				$detect = Uich_ND_Settings::detect_uichemy_pro();
				if ( ! empty( $detect['update_available'] ) ) {
					if ( ! current_user_can( 'update_plugins' ) || ! current_user_can( 'activate_plugins' ) ) {
						return $denied;
					}
					return self::update_uichemy_pro( $file );
				}

				if ( is_plugin_active( $file ) ) {
					return self::uichemy_pro_payload( 'already_active', __( 'UiChemy Pro is already active.', 'uichemy' ) );
				}
				if ( ! current_user_can( 'activate_plugins' ) ) {
					return $denied;
				}
				return self::activate_uichemy_pro_file( $file, 'activated', __( 'UiChemy Pro activated.', 'uichemy' ) );
			}

			if ( ! current_user_can( 'install_plugins' ) || ! current_user_can( 'activate_plugins' ) ) {
				return $denied;
			}

			// Not installed → fetch the package and install it.
			$zip_url = self::uichemy_pro_zip_url();
			if ( '' === $zip_url ) {
				return new WP_Error(
					'uichemy_pro_no_zip',
					__( 'The UiChemy Pro download link has not been set up yet. Add it in the plugin settings, then try again.', 'uichemy' ),
					array( 'status' => 501 )
				);
			}

			$installed = self::install_plugin_from_zip( self::download_signed_pro( $zip_url ) );
			if ( is_wp_error( $installed ) ) {
				return $installed;
			}

			// Re-locate it: the folder name comes from whatever the zip unpacked to.
			$file = Uich_ND_Settings::find_uichemy_pro_file();
			if ( ! $file ) {
				return new WP_Error(
					'uichemy_pro_post_install_missing',
					__( 'UiChemy Pro was installed but could not be found. Activate it from the Plugins screen.', 'uichemy' ),
					array( 'status' => 500 )
				);
			}

			return self::activate_uichemy_pro_file( $file, 'installed', __( 'UiChemy Pro installed and activated.', 'uichemy' ) );
		}

		/**
		 * Update an already-installed UiChemy Pro to the latest published package.
		 *
		 * OVERWRITE-installs, and never deletes first. `delete_plugins()`
		 * runs each plugin's uninstall routine (uninstall.php / the uninstall hook)
		 * before removing its folder, which on a premium plugin can drop the licence
		 * key and any Pro settings stored in its own options. `overwrite_package`
		 * replaces the files in place, so nothing in the database is touched and the
		 * site stays licensed across the update.
		 *
		 * The plugin also stays ACTIVE throughout: WordPress keeps the entry in
		 * `active_plugins` because the folder path doesn't change, so there is no
		 * deactivate/reactivate cycle to lose state in. The Pro package is expected
		 * to keep its folder name (`uichemy-pro/`) between releases for that reason;
		 * a renamed folder would install alongside the old copy instead of replacing
		 * it, which the post-update re-location below reports rather than hides.
		 *
		 * @param string $file Currently-installed UiChemy Pro plugin file.
		 * @return array|WP_Error
		 */
		private static function update_uichemy_pro( $file ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/plugin.php';

			$zip_url = self::uichemy_pro_zip_url();
			if ( '' === $zip_url ) {
				return new WP_Error(
					'uichemy_pro_no_zip',
					__( 'The UiChemy Pro download link has not been set up yet. Add it in the plugin settings, then try again.', 'uichemy' ),
					array( 'status' => 501 )
				);
			}

			$was_active = is_plugin_active( $file );

			$installed = self::install_plugin_from_zip( self::download_signed_pro( $zip_url ), array( 'overwrite_package' => true ) );
			if ( is_wp_error( $installed ) ) {
				return $installed;
			}

			// Re-locate: an overwrite keeps the folder, but a package that renamed it
			// would land elsewhere and we'd rather say so than report a phantom update.
			$file = Uich_ND_Settings::find_uichemy_pro_file();
			if ( ! $file ) {
				return new WP_Error(
					'uichemy_pro_post_update_missing',
					__( 'UiChemy Pro was updated but could not be found. Activate it from the Plugins screen.', 'uichemy' ),
					array( 'status' => 500 )
				);
			}

			// Overwriting the files of an ACTIVE plugin leaves it active, so there is
			// normally nothing to switch back on. Only a copy that was inactive before
			// (or one whose folder moved) needs the activation path.
			if ( $was_active && ! is_plugin_active( $file ) ) {
				return self::activate_uichemy_pro_file( $file, 'updated', __( 'UiChemy Pro updated to the latest version.', 'uichemy' ) );
			}

			return self::uichemy_pro_payload( 'updated', __( 'UiChemy Pro updated to the latest version.', 'uichemy' ) );
		}

		/**
		 * Activate a located Pro plugin file in-process, falling back to a
		 * sandboxed WP-Admin activation URL if its bootstrap throws — same
		 * belt-and-braces as activate_uichemy_file(), and for the same reason: a
		 * plugin that fatals inside our REST request returns an opaque 500, while
		 * plugins.php sandboxes the include and reports the real error.
		 *
		 * @param string $file            Plugin file relative to the plugins dir.
		 * @param string $success_action  Payload action on success.
		 * @param string $success_message Payload message on success.
		 * @return array
		 */
		private static function activate_uichemy_pro_file( $file, $success_action, $success_message ) {
			$threw = null;
			try {
				$result = activate_plugin( $file, '', false, true );
				if ( is_wp_error( $result ) ) {
					$threw = $result->get_error_message();
				}
			} catch ( \Throwable $e ) {
				$threw = $e->getMessage();
			}

			$is_active = function_exists( 'is_plugin_active' ) ? is_plugin_active( $file ) : false;
			if ( $is_active && ! $threw ) {
				return self::uichemy_pro_payload( $success_action, $success_message );
			}

			return array(
				'ok'           => true,
				'action'       => 'activate_url',
				'plugin'       => 'uichemy-pro',
				'message'      => $threw
					? __( 'UiChemy Pro is installed. Finish activating it in WP-Admin.', 'uichemy' )
					: __( 'UiChemy Pro is installed. Click to activate it in WP-Admin.', 'uichemy' ),
				'activate_url' => self::activation_url( $file ),
				'uichemyPro'   => Uich_ND_Settings::detect_uichemy_pro( false ), // cached only.
			);
		}

		/**
		 * Success payload. Carries fresh detection so the caller can flip its UI
		 * without a reload.
		 *
		 * NOTE on `is_pro`: the freshly activated plugin defines UICHEMY_PRO on
		 * ITS next request, not this one — our process already ran past the point
		 * where that constant is read. So `uichemy_is_pro()` can still answer
		 * false here even on a completely successful activation. The React side
		 * treats `active` as the source of truth for "done" and only reads
		 * `is_pro` from a fresh boot payload; see use-pro-setup.js.
		 *
		 * @param string $action  activated | installed | updated | already_active.
		 * @param string $message Human-readable result.
		 * @return array
		 */
		private static function uichemy_pro_payload( $action, $message ) {
			return array(
				'ok'         => true,
				'action'     => $action,
				'plugin'     => 'uichemy-pro',
				'message'    => $message,
				'uichemyPro' => Uich_ND_Settings::detect_uichemy_pro( false ), // cached only.
			);
		}

		/**
		 * Install a downloaded, already verified plugin package using WordPress'
		 * own upgrader, with a silent (non-interactive) skin. Deletes the package.
		 *
		 * @param string|WP_Error $package Local zip from download_signed_pro(), or
		 *                                 its error, which is returned as is.
		 * @param array           $args    Extra Plugin_Upgrader::install() args. Pass
		 *                                 `overwrite_package => true` to replace an existing
		 *                                 copy in place instead of failing on "already installed".
		 * @return true|WP_Error
		 */
		private static function install_plugin_from_zip( $package, $args = array() ) {
			if ( is_wp_error( $package ) ) {
				return $package;
			}

			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/misc.php';
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

			if ( ! class_exists( 'Plugin_Upgrader' ) || ! class_exists( 'Automatic_Upgrader_Skin' ) ) {
				wp_delete_file( $package );
				return new WP_Error( 'uichemy_upgrader_missing', __( 'WordPress plugin installer is unavailable.', 'uichemy' ), array( 'status' => 500 ) );
			}

			$skin     = new Automatic_Upgrader_Skin();
			$upgrader = new Plugin_Upgrader( $skin );
			$result   = $upgrader->install( $package, $args );

			if ( file_exists( $package ) ) {
				wp_delete_file( $package );
			}

			if ( is_wp_error( $result ) ) {
				return self::clarify_install_error( $result );
			}
			if ( is_wp_error( $skin->result ) ) {
				return self::clarify_install_error( $skin->result );
			}
			if ( true !== $result ) {
				$messages = method_exists( $skin, 'get_upgrade_messages' ) ? $skin->get_upgrade_messages() : array();
				$detail   = is_array( $messages ) ? trim( implode( ' ', $messages ) ) : '';
				return new WP_Error(
					'uichemy_install_failed',
					trim( __( 'Plugin installation failed.', 'uichemy' ) . ' ' . $detail ),
					array( 'status' => 500 )
				);
			}

			return true;
		}

		/**
		 * Turn WordPress core's terse upgrader errors into an actionable message.
		 *
		 * On a WP/PHP version mismatch, core returns the generic message "The
		 * package could not be installed." and stashes the useful detail (e.g.
		 * "Your WordPress version is 6.9.5, however the uploaded plugin requires
		 * 7.0.") in the error data, which the dashboard never surfaces. Promote
		 * that detail into the message so the user knows what to do.
		 *
		 * @param WP_Error $error Error returned by Plugin_Upgrader / its skin.
		 * @return WP_Error Same error, with a clearer message where possible.
		 */
		private static function clarify_install_error( $error ) {
			if ( ! is_wp_error( $error ) ) {
				return $error;
			}

			$compat_codes = array(
				'incompatible_wp_required_version',
				'incompatible_php_required_version',
				'incompatible_wp_php_required_version',
			);

			$code   = $error->get_error_code();
			$detail = $error->get_error_data();

			if ( in_array( $code, $compat_codes, true ) && is_string( $detail ) && '' !== trim( $detail ) ) {
				return new WP_Error( $code, trim( $detail ), array( 'status' => 400 ) );
			}

			return $error;
		}



		/**
		 * Standard UiChemy success payload with a fresh detection snapshot.
		 *
		 * @param string $action  already_active | activated.
		 * @param string $message Human-readable status.
		 * @return array
		 */
		private static function uichemy_payload( $action, $message ) {
			return array(
				'ok'      => true,
				'action'  => $action,
				'plugin'  => 'uichemy',
				'message' => $message,
				'uichemy' => Uich_ND_Settings::detect_uichemy(),
			);
		}

		/* ---------- helpers ---------- */

		private static function success( $builder, $action, $message ) {
			return array(
				'ok'       => true,
				'action'   => $action,
				'builder'  => $builder,
				'message'  => $message,
				'detected' => Uich_ND_Settings::detect_builders(),
			);
		}
	}
}
