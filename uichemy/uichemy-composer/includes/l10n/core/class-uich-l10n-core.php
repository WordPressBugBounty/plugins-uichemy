<?php
/**
 * UiChemy Multilingual: bootstrap, feature flag and coexistence check.
 *
 * Booted from Uich_L10n::init() (Step 0). The flag decides everything:
 *   1. the UICHEMY_L10N constant, when defined, decides on its own;
 *   2. otherwise `enabled` in the autoloaded `uich_l10n_settings` option;
 *   3. the `uichemy/l10n/enabled` filter has the last word.
 *
 * Flag off: on a front-end request nothing beyond Step 0 loads and no query
 * runs (the option is read from the already-loaded autoload cache, so a site
 * that never saved the option pays nothing). In wp-admin, on REST requests and
 * in WP-CLI only the admin lane's entry points load, so the module can be
 * switched on from its screen or the CLI.
 *
 * Flag on: the module refuses to start while another translation plugin is
 * active (WPML, Polylang, TranslatePress, Weglot, qTranslate-XT, Bogo, Falang,
 * Linguise, ConveyThis, MultilingualPress: conflict()), forces the Step 0 key guard on, makes
 * sure its tables exist, and loads the lanes.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Core' ) ) {

	/**
	 * Flag, coexistence and lane loader.
	 */
	class Uich_L10n_Core {

		/**
		 * The settings option (autoloaded; see Uich_L10n_Languages for its shape).
		 */
		const OPTION = 'uich_l10n_settings';

		/**
		 * Option (autoloaded, so reading it costs no query): where Yoast's stored rows stand.
		 * 'on' while the module runs; 'off' once the rows with a language address were removed
		 * after it stopped; missing on a site that never ran the cleanup (an upgrade). See seo_rows().
		 */
		const SEO_ROWS = 'uich_l10n_yoast_rows';

		/**
		 * Lane entry files (relative to includes/l10n/) and the class whose
		 * static init() boots the lane. A lane that has not landed yet is skipped.
		 */
		const LANES = array(
			'front/class-uich-l10n-front.php'       => 'Uich_L10n_Front',
			'pipeline/class-uich-l10n-pipeline.php' => 'Uich_L10n_Pipeline',
			'woo/class-uich-l10n-woo.php'           => 'Uich_L10n_Woo',
			'admin/class-uich-l10n-admin.php'       => 'Uich_L10n_Admin',
		);

		/**
		 * Entry points that load while the flag is off (admin, REST, CLI only).
		 * Each class has a static init_off().
		 */
		const OFF_LANES = array(
			'admin/class-uich-l10n-admin.php'  => 'Uich_L10n_Admin',
			'pipeline/class-uich-l10n-cli.php' => 'Uich_L10n_Cli',
		);

		/**
		 * Booted?
		 *
		 * @var bool
		 */
		private static $booted = false;

		/**
		 * Started (flag on, no conflict, tables ready)?
		 *
		 * @var bool
		 */
		private static $active = false;

		/**
		 * Why the module is not running: '', 'off', 'schema' or a conflict() value.
		 *
		 * @var string
		 */
		private static $reason = 'off';

		/**
		 * Called from Uich_L10n::init() while the plugin file loads. Safe to call twice.
		 *
		 * @return void
		 */
		public static function boot() {
			if ( self::$booted ) {
				return;
			}
			self::$booted = true;
			add_filter( 'user_has_cap', array( __CLASS__, 'grant_ai_cap' ), 10, 4 );
			// Whether the module runs or not (switching it on happens while it is off): content saved
			// before is read in the background (Uich_L10n_Sync::read_site()).
			add_action( 'update_option_' . self::OPTION, array( __CLASS__, 'read_when_changed' ), 30, 2 );
			if ( is_multisite() ) {
				// Whatever the flag says here: the site being deleted may have used the module.
				add_filter( 'wpmu_drop_tables', array( __CLASS__, 'drop_site_tables' ), 10, 2 );
			}

			if ( ! self::flag() ) {
				self::$reason = 'off';
				if ( self::is_backend_request() || wp_doing_cron() ) {
					self::load_core();
					self::add_cleanup_hooks();
					add_action( 'admin_init', array( __CLASS__, 'seo_rows' ), 20, 0 );
					if ( self::is_backend_request() ) {
						self::load_lanes( self::OFF_LANES, 'init_off' );
					}
				}
				return;
			}

			self::load_core();

			if ( did_action( 'plugins_loaded' ) ) {
				self::start();
			} else {
				// Priority 1: after every plugin file is loaded (WPML / Polylang detection),
				// before most plugins_loaded work, so the front lane can read the URL early.
				add_action( 'plugins_loaded', array( __CLASS__, 'start' ), 1 );
			}
		}

		/**
		 * `wpmu_drop_tables`: a network site that is deleted takes the module's tables with it
		 * (units, slug map, and the links table of older versions when one is left).
		 *
		 * @param string[] $tables  Tables WordPress will drop.
		 * @param int      $site_id Deleted site ID.
		 * @return string[]
		 */
		public static function drop_site_tables( $tables, $site_id = 0 ) {
			global $wpdb;
			$tables = (array) $tables;
			$prefix = $wpdb->get_blog_prefix( (int) $site_id );
			foreach ( array( 'uich_l10n_units', 'uich_l10n_slugs', 'uich_l10n_links' ) as $name ) {
				$tables[ $prefix . $name ] = $prefix . $name;
			}
			return $tables;
		}

		/**
		 * Capability to start AI translation (it spends the site's AI quota):
		 * Administrators and Editors only, not Authors, Contributors or WooCommerce's Shop
		 * manager. Granted at run time (grant_ai_cap(), `user_has_cap`): nothing stored, nothing
		 * to remove at uninstall.
		 */
		const AI_CAP = 'uichemy_l10n_ai_translate';

		/**
		 * The roles that may start AI translation. Filter `uichemy/l10n/ai_roles`.
		 *
		 * @return string[]
		 */
		public static function ai_roles() {
			/**
			 * Filters the roles that may start AI translation (capability `uichemy_l10n_ai_translate`).
			 *
			 * @param string[] $roles Role names (default administrator, editor).
			 */
			return array_values( array_filter( array_map( 'strval', (array) apply_filters( 'uichemy/l10n/ai_roles', array( 'administrator', 'editor' ) ) ), 'strlen' ) );
		}

		/**
		 * `user_has_cap`: AI_CAP for users with one of ai_roles() (super admins on multisite have
		 * every capability already).
		 *
		 * @param array   $allcaps The user's capabilities.
		 * @param array   $caps    Capabilities asked for.
		 * @param array   $args    Arguments.
		 * @param WP_User $user    User.
		 * @return array
		 */
		public static function grant_ai_cap( $allcaps, $caps = array(), $args = array(), $user = null ) {
			if ( ! in_array( self::AI_CAP, (array) $caps, true ) || ! $user instanceof WP_User ) {
				return $allcaps;
			}
			if ( array_intersect( (array) $user->roles, self::ai_roles() ) ) {
				$allcaps[ self::AI_CAP ] = true;
			}
			return $allcaps;
		}

		/**
		 * Background work running in this request (nesting depth): an Action Scheduler action
		 * (its async runner can run inside any visitor's request) or a module job.
		 *
		 * @var int
		 */
		private static $background = 0;

		/**
		 * Background work starts (Action Scheduler `action_scheduler_begin_execute`, module jobs).
		 *
		 * @return void
		 */
		public static function background_begin() {
			++self::$background;
		}

		/**
		 * Background work ends.
		 *
		 * @return void
		 */
		public static function background_end() {
			self::$background = max( 0, self::$background - 1 );
		}

		/**
		 * Whether the code running now acts for a person: a logged-in user, outside background
		 * work. A job run inside an Author's request is not the Author's action.
		 *
		 * @return bool
		 */
		public static function person() {
			return 0 === self::$background && get_current_user_id() > 0;
		}

		/**
		 * Whether a person's action may start AI translation: background work (no person) or a
		 * user with AI_CAP. Checked where a person starts work (a save with "Translate
		 * automatically", Translate, the routes, WP-CLI --user), never on whoever runs a job or
		 * on what a job queues. What a person without AI_CAP changed is held on its units
		 * (Uich_L10n_Units, column `held`), and no machine translation writes a held unit.
		 *
		 * @return bool
		 */
		public static function may_start_ai() {
			return ! self::person() || current_user_can( self::AI_CAP );
		}

		/**
		 * Whether AI translation is unlocked: UiChemy Pro is installed AND its plugin is
		 * active here. The `UICHEMY_PRO` constant alone, defined by any other
		 * code, is not Pro. The licence key is not checked: Pro works without one by
		 * product decision (updates and support only).
		 *
		 * @return bool
		 */
		public static function ai_pro() {
			if ( ! function_exists( 'uichemy_is_pro' ) || ! uichemy_is_pro() || ! defined( 'UICH_PRO_FILE' ) ) {
				return false;
			}
			$plugin = plugin_basename( (string) UICH_PRO_FILE );
			$active = (array) get_option( 'active_plugins', array() );
			if ( is_multisite() ) {
				$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
			}
			return in_array( $plugin, $active, true );
		}

		/**
		 * Whether a visit by the person logged in now may ask for translate on first visit.
		 * Visitors may: logged out, or a logged-in customer or subscriber. People who
		 * edit the site's content or shop without AI permission (Contributor, Author, Shop
		 * manager) never start AI translation by any path.
		 *
		 * @return bool
		 */
		public static function visit_may_ask() {
			if ( self::may_start_ai() ) {
				return true;
			}
			foreach ( array( 'edit_posts', 'edit_pages', 'edit_products', 'manage_woocommerce' ) as $cap ) {
				if ( current_user_can( $cap ) ) {
					return false;
				}
			}
			return true;
		}

		/**
		 * Second half of the boot, once every plugin is loaded.
		 *
		 * @return void
		 */
		public static function start() {
			if ( self::$active ) {
				return;
			}

			$conflict = self::conflict();
			if ( '' !== $conflict ) {
				self::$reason = $conflict;
				self::add_cleanup_hooks();
				add_action( 'admin_notices', array( __CLASS__, 'conflict_notice' ) );
				add_action( 'admin_init', array( __CLASS__, 'seo_rows' ), 20, 0 );
				if ( self::is_backend_request() ) {
					self::load_lanes( self::OFF_LANES, 'init_off' );
				}
				return;
			}

			if ( self::is_backend_request() || wp_doing_cron() ) {
				Uich_L10n_Schema::maybe_upgrade();
				Uich_L10n_Schema::ensure_options();
				// Stored slugs a later rule refuses, once per site, when the pipeline is loaded.
				add_action(
					'wp_loaded',
					function () {
						if ( class_exists( 'Uich_L10n_Writer_Overlay' ) ) {
							Uich_L10n_Writer_Overlay::maybe_repair_slugs();
						}
						// AI usage is no longer tracked: remove the old usage history, prices and monthly limit once.
						if ( class_exists( 'Uich_L10n_Usage' ) ) {
							Uich_L10n_Usage::maybe_drop_usage();
						}
						// The translated slug map (schema 5): filled from the stored units, batches per request.
						Uich_L10n_Slug_Map::maybe_backfill();
						// Rows without source text (older saves): filled a batch per request.
						if ( class_exists( 'Uich_L10n_Sync' ) ) {
							Uich_L10n_Sync::maybe_fill_sources();
						}
					}
				);
				if ( '' !== (string) Uich_L10n_Languages::get( 'brand' ) && Uich_L10n_Schema::current() ) {
					Uich_L10n_Style::migrate(); // A brand note saved after the upgrade (older admin screen).
				}
			}
			// Yoast's rows: cleaned once after an upgrade, and each time the module stops (seo_rows()).
			add_action( 'admin_init', array( __CLASS__, 'seo_rows' ), 20, 0 );
			if ( ! Uich_L10n_Schema::ready() ) {
				self::$reason = 'schema';
				if ( self::is_backend_request() ) {
					self::load_lanes( self::OFF_LANES, 'init_off' );
				}
				return;
			}

			self::$active = true;
			self::$reason = '';

			self::add_hooks();

			self::load_lanes( self::LANES, 'init' );

			/**
			 * Fires once the module is running (flag on, no conflict, tables ready),
			 * after every lane's init().
			 */
			do_action( 'uichemy/l10n/loaded' );
		}

		/**
		 * Whether the flag is on (before the coexistence check).
		 *
		 * @return bool
		 */
		public static function flag() {
			if ( defined( 'UICHEMY_L10N' ) ) {
				$on = (bool) UICHEMY_L10N;
			} else {
				$raw = self::raw_settings();
				$on  = is_array( $raw ) && ! empty( $raw['enabled'] );
			}

			/**
			 * Filters whether UiChemy Multilingual is switched on.
			 *
			 * @param bool $on Constant, else the stored switch.
			 */
			return (bool) apply_filters( 'uichemy/l10n/enabled', $on );
		}

		/**
		 * Whether the module is running.
		 *
		 * @return bool
		 */
		public static function active() {
			return self::$active;
		}

		/**
		 * Why the module is not running ('' when it is).
		 *
		 * @return string off | schema | a conflict() value | ''
		 */
		public static function reason() {
			return self::$reason;
		}

		/**
		 * Translation plugins that stop the module, by plugin folder: a site-wide switch or
		 * language URLs of their own, so two of them print two switchers and two sets of
		 * hreflang tags. Detected by folder (and main file below), never by their own
		 * classes or functions (SPEC §13.15). Folder => conflict() value.
		 */
		const CONFLICT_FOLDERS = array(
			'sitepress-multilingual-cms'  => 'wpml',
			'polylang'                    => 'polylang',
			'polylang-pro'                => 'polylang',
			'translatepress-multilingual' => 'translatepress',
			'weglot'                      => 'weglot',
			'qtranslate-xt'               => 'qtranslate-xt',
			'bogo'                        => 'bogo',
			'falang'                      => 'falang',
			'linguise'                    => 'linguise',
			'conveythis-translate'        => 'conveythis',
			'multilingualpress'           => 'multilingualpress', // MultilingualPress 3 and later (Syde).
			'multilingual-press'          => 'multilingualpress', // MultilingualPress 2 (WordPress.org).
		);

		/**
		 * Main plugin files of the same plugins, for a copy installed in another folder
		 * (a GitHub zip unpacks qTranslate-XT as `qtranslate-xt-3.15.2/qtranslate.php`).
		 * Only file names no other plugin is likely to use. File => conflict() value.
		 */
		const CONFLICT_FILES = array(
			'qtranslate.php'         => 'qtranslate-xt',
			'weglot.php'             => 'weglot',
			'bogo.php'               => 'bogo',
			'falang.php'             => 'falang',
			'linguise.php'           => 'linguise',
			'multilingualpress.php'  => 'multilingualpress',
			'multilingual-press.php' => 'multilingualpress',
		);

		/**
		 * Display names of the conflict() values.
		 */
		const CONFLICT_NAMES = array(
			'wpml'              => 'WPML',
			'polylang'          => 'Polylang',
			'translatepress'    => 'TranslatePress',
			'weglot'            => 'Weglot',
			'qtranslate-xt'     => 'qTranslate-XT',
			'bogo'              => 'Bogo',
			'falang'            => 'Falang',
			'linguise'          => 'Linguise',
			'conveythis'        => 'ConveyThis',
			'multilingualpress' => 'MultilingualPress',
		);

		/**
		 * Which other translation plugin is active, if any: the module stays off while one
		 * is. Read directly, never through UiChemy_I18n::engine(), which reports this module
		 * once it runs. Cheap enough for every request (start() runs it at `plugins_loaded`
		 * 1): the autoloaded `active_plugins` option (and the network's active plugins),
		 * no query.
		 *
		 * @return string '' or a key of CONFLICT_NAMES ('wpml', 'polylang', 'translatepress'…).
		 */
		public static function conflict() {
			if ( defined( 'POLYLANG_VERSION' ) || function_exists( 'pll_current_language' ) ) {
				return 'polylang';
			}
			// The filter too, as UiChemy_I18n::engine() reads it: a WPML add-on or bridge without the constant.
			if ( defined( 'ICL_SITEPRESS_VERSION' ) || has_filter( 'wpml_object_id' ) ) {
				return 'wpml';
			}
			$active = (array) get_option( 'active_plugins', array() );
			if ( is_multisite() ) {
				$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
			}
			foreach ( $active as $plugin ) {
				$plugin = strtolower( str_replace( '\\', '/', (string) $plugin ) );
				$slash  = strpos( $plugin, '/' );
				if ( false === $slash ) {
					continue; // A single-file plugin in wp-content/plugins.
				}
				$dir = substr( $plugin, 0, $slash );
				if ( isset( self::CONFLICT_FOLDERS[ $dir ] ) ) {
					return self::CONFLICT_FOLDERS[ $dir ];
				}
				$file = substr( $plugin, $slash + 1 );
				if ( isset( self::CONFLICT_FILES[ $file ] ) ) {
					return self::CONFLICT_FILES[ $file ];
				}
			}
			return '';
		}

		/**
		 * Display name of a conflicting plugin.
		 *
		 * @param string $slug A conflict() value.
		 * @return string
		 */
		public static function conflict_name( $slug ) {
			return isset( self::CONFLICT_NAMES[ $slug ] ) ? self::CONFLICT_NAMES[ $slug ] : (string) $slug;
		}

		/**
		 * The stored settings straight from the autoload cache: no query, even when
		 * the option does not exist. Null when it is not stored (or not autoloaded).
		 *
		 * @return array|null
		 */
		public static function raw_settings() {
			$all = wp_load_alloptions();
			if ( ! is_array( $all ) || ! isset( $all[ self::OPTION ] ) ) {
				return null;
			}
			$value = maybe_unserialize( $all[ self::OPTION ] );

			return is_array( $value ) ? $value : null;
		}

		/**
		 * The admin notice shown while another multilingual plugin keeps the module off.
		 *
		 * @return void
		 */
		public static function conflict_notice() {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}
			$name = self::conflict_name( self::$reason );
			printf(
				'<div class="notice notice-warning"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: name of the other multilingual plugin, e.g. WPML */
						__( 'UiChemy Multilingual is switched on but stays inactive while %1$s is active: visitors see the site language only, and the translations are kept. Deactivate %1$s to use UiChemy Multilingual.', 'uichemy' ),
						$name
					)
				)
			);
		}

		/**
		 * A deleted post takes its units with it (slug units and overrides included).
		 *
		 * Revisions, auto-drafts and other internal posts never get units
		 * (Uich_L10n_Sync::on_post), so they cost no query here.
		 *
		 * @param int          $post_id Post ID.
		 * @param WP_Post|null $post    Post being deleted.
		 * @return void
		 */
		public static function on_delete_post( $post_id, $post = null ) {
			if ( $post instanceof WP_Post
				&& ( 'auto-draft' === $post->post_status || in_array( $post->post_type, array( 'revision', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_global_styles' ), true ) ) ) {
				return;
			}
			Uich_L10n_Units::delete_object( 'post', (int) $post_id );
		}

		/**
		 * A deleted term takes its units with it.
		 *
		 * @param int $term_id Term ID.
		 * @return void
		 */
		public static function on_delete_term( $term_id ) {
			Uich_L10n_Units::delete_object( 'term', (int) $term_id );
		}

		/**
		 * Objects one sweep looks at per type (a window on the units table's
		 * `unit` index, so the scan is bounded however large the table is).
		 */
		const ORPHAN_BATCH = 500;

		/**
		 * Where the orphan sweep stopped (option, not autoloaded): { post: id, term: id }.
		 */
		const ORPHAN_AT = 'uich_l10n_orphan_at';

		/**
		 * Hourly sweep (`uich_l10n_sweep`): remove the rows of posts and terms that no
		 * longer exist (deleted while no delete hook ran), as `wp uichemy l10n audit --fix` does.
		 * Each run reads the next ORPHAN_BATCH object IDs of each type from where the
		 * last one stopped and checks only those, so it never scans the whole table.
		 *
		 * @return int Rows removed.
		 */
		public static function sweep_orphans() {
			global $wpdb;
			if ( ! class_exists( 'Uich_L10n_Schema' ) || ! Uich_L10n_Schema::ready() ) {
				return 0;
			}
			$units = Uich_L10n_Schema::units_table();
			$at    = get_option( self::ORPHAN_AT, array() );
			$at    = is_array( $at ) ? $at : array();
			$n     = 0;
			$types = array(
				'post' => array( $wpdb->posts, 'ID' ),
				'term' => array( $wpdb->terms, 'term_id' ),
			);
			foreach ( $types as $type => $owner ) {
				$from = isset( $at[ $type ] ) ? max( 0, (int) $at[ $type ] ) : 0;
				$ids  = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT object_id FROM {$units} WHERE object_type = %s AND object_id > %d ORDER BY object_id LIMIT %d", $type, $from, self::ORPHAN_BATCH ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				// Fewer than a full window: the end of the table, the next run starts over.
				$at[ $type ] = count( $ids ) < self::ORPHAN_BATCH ? 0 : (int) end( $ids );
				$ids         = array_values( array_filter( $ids ) ); // Site-wide rows (object_id 0) have no owner.
				if ( ! $ids ) {
					continue;
				}
				$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
				$found = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT {$owner[1]} FROM {$owner[0]} WHERE {$owner[1]} IN ({$in})", $ids ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				foreach ( array_diff( $ids, $found ) as $gone ) {
					$n += (int) Uich_L10n_Units::delete_object( $type, (int) $gone );
				}
			}
			if ( array_filter( $at ) ) {
				update_option( self::ORPHAN_AT, $at, false );
			} else {
				delete_option( self::ORPHAN_AT );
			}
			return $n;
		}

		/**
		 * `admin_init` (20): Yoast's index keeps the address a row was built with. While the
		 * module runs, Uich_L10n_Compat_Seo::canonical() maps a row stored with a language
		 * address (/fr/…) back on each view; once the module stops (switched off, or kept off
		 * by another translation plugin) nothing does, so those rows are removed once, and
		 * Yoast builds them again. Also once on a site that never ran it
		 * (an upgrade), whatever the module's state. Costs no query while nothing changed
		 * (SEO_ROWS is autoloaded).
		 *
		 * @return void
		 */
		public static function seo_rows() {
			$state = (string) get_option( self::SEO_ROWS, '' );
			if ( self::$active ) {
				if ( 'on' === $state ) {
					return;
				}
				if ( '' === $state ) {
					self::reset_seo_rows();
				}
				update_option( self::SEO_ROWS, 'on', true );
				return;
			}
			if ( 'off' === $state ) {
				return;
			}
			$removed = self::reset_seo_rows();
			if ( $removed < 0 ) {
				return; // Not loaded: the next request tries again.
			}
			if ( class_exists( 'Uich_L10n_Compat_Seo' ) && $removed >= Uich_L10n_Compat_Seo::YOAST_ROWS_MAX ) {
				return; // More rows left: the next admin request goes on.
			}
			update_option( self::SEO_ROWS, 'off', true );
		}

		/**
		 * Remove Yoast's rows stored with a language address (Uich_L10n_Compat_Seo::reset_yoast_rows()).
		 *
		 * @return int Rows removed, -1 when the cleanup could not load.
		 */
		public static function reset_seo_rows() {
			if ( ! class_exists( 'Uich_L10n_Compat_Seo' ) ) {
				$file = dirname( __DIR__ ) . '/compat/class-uich-l10n-compat-seo.php';
				if ( ! is_readable( $file ) ) {
					return -1;
				}
				require_once $file;
			}
			if ( ! class_exists( 'Uich_L10n_Languages' ) ) {
				return -1;
			}
			return Uich_L10n_Compat_Seo::reset_yoast_rows();
		}

		/**
		 * Delete cleanup, whenever the tables exist: also while the module is off or kept off by
		 * another plugin, so a deleted page leaves no rows. Adding twice is harmless.
		 * While off, a deleted post costs no query: the hourly sweep removes its rows instead.
		 *
		 * @return void
		 */
		private static function add_cleanup_hooks() {
			if ( class_exists( 'Uich_L10n_Wxr' ) ) {
				// An import while the module is off: the file's translations are kept as the
				// post's `_uich_l10n_import` payload (never as `_uich_l10n_export` meta)
				// and restored once the module runs.
				add_filter( 'wp_import_post_meta', array( 'Uich_L10n_Wxr', 'stash_while_off' ), 10, 3 );
			}
			if ( ! class_exists( 'Uich_L10n_Schema' ) || ! Uich_L10n_Schema::ready() ) {
				return;
			}
			add_action( 'delete_term', array( __CLASS__, 'on_delete_term' ), 10, 1 );
			add_action( 'uich_l10n_sweep', array( __CLASS__, 'sweep_orphans' ), 30, 0 );
			add_action( 'uich_l10n_sweep', array( 'Uich_L10n_Slug_Map', 'sweep' ), 31, 0 ); // Orphan slug map rows.
			add_action( 'uichemy/l10n/units_changed', array( 'Uich_L10n_Slug_Map', 'units_changed' ), 5, 3 );
			// The sweep must keep running while off (Uich_L10n_Queue schedules it only while on).
			if ( ( is_admin() || wp_doing_cron() ) && ! wp_next_scheduled( 'uich_l10n_sweep' ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'uich_l10n_sweep' );
			}
		}

		/**
		 * `update_option_{settings}`: switched on, a language added or the post types changed: the
		 * site's content is read again in the background (Uich_L10n_Sync::read_site(), hook
		 * `uich_l10n_read_site`), so nothing saved before waits unread. The pass is marked due at
		 * once, so the next status says it is reading.
		 *
		 * @param mixed $old Old settings.
		 * @param mixed $new New settings.
		 * @return void
		 */
		public static function read_when_changed( $old, $new ) {
			$old  = is_array( $old ) ? $old : array();
			$new  = is_array( $new ) ? $new : array();
			$pick = function ( $s ) {
				$codes = isset( $s['languages'] ) && is_array( $s['languages'] ) ? array_map( 'strval', array_keys( $s['languages'] ) ) : array();
				sort( $codes );
				$types = isset( $s['post_types'] ) && is_array( $s['post_types'] ) ? array_map( 'strval', $s['post_types'] ) : array();
				sort( $types );
				return wp_json_encode( array( ! empty( $s['enabled'] ), $codes, $types ) );
			};
			if ( empty( $new['enabled'] ) || $pick( $old ) === $pick( $new ) ) {
				return;
			}
			update_option(
				'uich_l10n_read_at',
				array(
					'at'   => 0,
					'done' => false,
				),
				false
			);
			if ( function_exists( 'as_enqueue_async_action' ) ) {
				as_enqueue_async_action( 'uich_l10n_read_site', array(), 'uich-l10n', false );
			} elseif ( ! wp_next_scheduled( 'uich_l10n_read_site' ) ) {
				wp_schedule_single_event( time() + 5, 'uich_l10n_read_site' );
			}
		}

		/**
		 * The L1 hooks of a running module.
		 *
		 * @return void
		 */
		private static function add_hooks() {
			add_action( 'before_delete_post', array( __CLASS__, 'on_delete_post' ), 10, 2 );
			add_action( 'delete_term', array( __CLASS__, 'on_delete_term' ), 10, 1 );
			add_action( 'uich_l10n_sweep', array( __CLASS__, 'sweep_orphans' ), 30, 0 );
			add_action( 'uich_l10n_sweep', array( 'Uich_L10n_Slug_Map', 'sweep' ), 31, 0 ); // Orphan slug map rows.
			// Translated slug map, before the Woo slug dedupe (priority 10) reads it.
			add_action( 'uichemy/l10n/units_changed', array( 'Uich_L10n_Slug_Map', 'units_changed' ), 5, 3 );
			add_action( 'uich_l10n_sweep', array( 'Uich_L10n_Units', 'recount_terms' ), 32, 0 ); // Term set size.
			Uich_L10n_Bases::init(); // Translated address bases.
			add_action( 'wp_loaded', array( 'Uich_L10n_Languages', 'add_new_post_types' ), 20, 0 ); // A post type registered later (ACF, JetEngine, a plugin) is translated too.
			Uich_L10n_Wxr::init(); // Translations in Tools > Export / Import.
			if ( class_exists( 'Uich_L10n_Exclusions' ) ) {
				// The stored list of posts an address rule excludes, kept current post by post.
				add_action( 'save_post', array( 'Uich_L10n_Exclusions', 'post_changed' ), 99, 1 );
				add_action( 'deleted_post', array( 'Uich_L10n_Exclusions', 'post_changed' ), 10, 1 );
				add_action( Uich_L10n_Exclusions::RECHECK_HOOK, array( 'Uich_L10n_Exclusions', 'post_changed' ), 10, 1 ); // A save that found the list locked.
			}
			// A new page or post never takes a language's address (/fr/).
			add_filter( 'wp_unique_post_slug_is_bad_hierarchical_slug', array( 'Uich_L10n_Languages', 'bad_post_slug' ), 10, 4 );
			add_filter( 'wp_unique_post_slug_is_bad_flat_slug', array( 'Uich_L10n_Languages', 'bad_post_slug' ), 10, 3 );
			if ( is_multisite() ) {
				add_filter( 'subdirectory_reserved_names', array( 'Uich_L10n_Languages', 'reserved_site_names' ) );
				// Every other way a site is created or moved (site-info.php, wp_insert_site()…).
				add_action( 'wp_validate_site_data', array( 'Uich_L10n_Languages', 'validate_site_path' ), 10, 3 );
			}
		}

		/**
		 * Require the L1 classes (repositories, registry, interfaces).
		 *
		 * @return void
		 */
		private static function load_core() {
			$dir = __DIR__ . '/';
			require_once $dir . 'class-uich-l10n-languages.php';
			require_once $dir . 'class-uich-l10n-context.php';
			require_once $dir . 'class-uich-l10n-hash.php';
			require_once $dir . 'class-uich-l10n-text.php';
			require_once $dir . 'class-uich-l10n-unit-key.php';
			require_once $dir . 'class-uich-l10n-schema.php';
			require_once $dir . 'class-uich-l10n-units.php';
			require_once $dir . 'class-uich-l10n-slug-map.php';
			require_once $dir . 'class-uich-l10n-bases.php';
			require_once $dir . 'class-uich-l10n-wxr.php';
			require_once $dir . 'class-uich-l10n-exclusions.php';
			require_once $dir . 'class-uich-l10n-style.php';
			require_once $dir . 'class-uich-l10n-usage.php';
			require_once $dir . 'class-uich-l10n-runs.php';
			require_once $dir . 'class-uich-l10n-strings.php';
			require_once $dir . 'class-uich-l10n-human.php';
			require_once $dir . 'class-uich-l10n-fields.php';
			require_once $dir . 'interface-uich-l10n-engine.php';
			require_once $dir . 'interface-uich-l10n-extractor.php';
			require_once $dir . 'interface-uich-l10n-writer.php';
			require_once $dir . 'interface-uich-l10n-overlay.php';
			require_once $dir . 'interface-uich-l10n-i18n-provider.php';
		}

		/**
		 * Require and boot lanes that have landed.
		 *
		 * @param array  $lanes  file => class.
		 * @param string $method Static boot method.
		 * @return void
		 */
		private static function load_lanes( array $lanes, $method ) {
			$base = dirname( __DIR__ ) . '/';
			foreach ( $lanes as $file => $class ) {
				if ( ! is_readable( $base . $file ) ) {
					continue;
				}
				require_once $base . $file;
				if ( class_exists( $class ) && is_callable( array( $class, $method ) ) ) {
					call_user_func( array( $class, $method ) );
				}
			}
		}

		/**
		 * Whether this is wp-admin, WP-CLI, or a REST request (read from the URL: REST_REQUEST is
		 * not defined yet while plugins load).
		 *
		 * @return bool
		 */
		public static function is_backend_request() {
			if ( is_admin() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
				return true;
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Routing check only.
			if ( isset( $_GET['rest_route'] ) ) {
				return true;
			}
			$uri    = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared, never output.
			$prefix = '/' . trim( (string) rest_get_url_prefix(), '/' ) . '/';

			return false !== strpos( $uri, $prefix );
		}

		/**
		 * Test seam: forget the boot state.
		 *
		 * @param bool $active Force the active state.
		 * @return void
		 */
		public static function reset_for_tests( $active = false ) {
			self::$booted = (bool) $active;
			self::$active = (bool) $active;
			self::$reason = $active ? '' : 'off';
			if ( $active ) {
				self::load_core();
				self::add_hooks();
			}
		}

		/**
		 * A front-end asset of the module (assets/l10n/<name>): its minified copy
		 * (<name>.min.js / .min.css, built by scripts/minify-l10n.cjs) unless
		 * SCRIPT_DEBUG is on or the copy is missing; the version is the plugin's
		 * plus the file's time, so a changed file is fetched again.
		 *
		 * @param string $name File name, e.g. "switcher.js".
		 * @return array{0:string,1:string} URL and version.
		 */
		public static function asset( $name ) {
			$base = dirname( __DIR__, 3 ) . '/assets/l10n/';
			$file = (string) $name;
			if ( ! ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) ) {
				$min = (string) preg_replace( '/\.(js|css)$/', '.min.$1', $file );
				if ( $min !== $file && is_readable( $base . $min ) ) {
					$file = $min;
				}
			}
			$ver = ( defined( 'UICH_VERSION' ) ? UICH_VERSION : '1' ) . ( is_readable( $base . $file ) ? '.' . filemtime( $base . $file ) : '' );
			return array( plugins_url( 'assets/l10n/' . $file, dirname( __DIR__, 3 ) . '/index.php' ), $ver );
		}
	}
}
