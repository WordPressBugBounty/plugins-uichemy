<?php
/**
 * UiChemy Multilingual: admin entry point.
 *
 * Loaded by Uich_L10n_Core in two ways:
 *   - init_off(): the flag is off, or WPML/Polylang keep the module off, or the
 *     tables are not ready. Only what is needed to see why and to switch the
 *     module on: REST routes, Abilities, and the dashboard screen config.
 *   - init(): the module runs. Everything above, plus the post list column and
 *     the language filter on list tables.
 *
 * Nothing here runs on a front-end page view.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Admin' ) ) {

	/**
	 * Admin lane bootstrap and dashboard config.
	 */
	class Uich_L10n_Admin {

		/**
		 * The dashboard's script handle (registered by the UiChemy admin menu).
		 */
		const DASH_HANDLE = 'uich-nd-script';

		/**
		 * The dashboard route of this screen.
		 */
		const ROUTE = 'admin.php?page=uichemy#/multilingual';

		/**
		 * Hooks added?
		 *
		 * @var bool
		 */
		private static $hooked = false;

		/**
		 * Columns added?
		 *
		 * @var bool
		 */
		private static $columns = false;

		/**
		 * Module off (or blocked): settings, status and the switch only.
		 *
		 * @return void
		 */
		public static function init_off() {
			self::load();
			self::hooks();
		}

		/**
		 * Module running.
		 *
		 * @return void
		 */
		public static function init() {
			self::load();
			self::hooks();
			add_action( 'admin_notices', array( __CLASS__, 'plain_permalinks_notice' ) );
			add_action( 'admin_notices', array( __CLASS__, 'setup_notices' ) );
			add_action( 'admin_init', array( __CLASS__, 'repair_rewrite_base' ) );
			if ( ! self::$columns ) {
				self::$columns = true;
				Uich_L10n_Columns::init();
			}
		}

		/**
		 * `admin_notices`: with plain permalinks there are no language addresses:
		 * say so to people who can change the permalink structure.
		 *
		 * @return void
		 */
		public static function plain_permalinks_notice() {
			if ( '' !== (string) get_option( 'permalink_structure' ) || ! current_user_can( 'manage_options' ) ) {
				return;
			}
			printf(
				'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
				esc_html__( 'UiChemy Multilingual needs a permalink structure: with plain permalinks your languages have no addresses (such as /fr/), so visitors see only the site language.', 'uichemy' ),
				esc_url( admin_url( 'options-permalink.php' ) ),
				esc_html__( 'Choose a permalink structure', 'uichemy' )
			);
		}

		/**
		 * `admin_notices`: settings that keep a language from working, said to people who can fix them.
		 *   - The WordPress site language (Settings > General) is also one of the added languages:
		 *     the site's own pages and that language's pages are then in the same language.
		 *   - Multisite by folders: a site of the network lives at a language's address (/de/), so
		 *     that address opens the other site, not this site's pages in the language.
		 *
		 * @return void
		 */
		public static function setup_notices() {
			if ( ! current_user_can( 'manage_options' ) || ! class_exists( 'Uich_L10n_Languages' ) ) {
				return;
			}
			// The same list status, settings and audit report (REST, MCP, WP-CLI).
			$shown = array();
			foreach ( Uich_L10n_Languages::setup_warnings() as $warning ) {
				// One site language notice; a switched-off language at another site's address shows no page.
				if ( ( 'site_language' === $warning['code'] && isset( $shown['site_language'] ) ) || ( 'site_path' === $warning['code'] && empty( $warning['enabled'] ) ) ) {
					continue;
				}
				$shown[ $warning['code'] ] = true;
				if ( 'site_language' === $warning['code'] ) {
					printf(
						'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
						esc_html( (string) $warning['message'] ),
						esc_url( admin_url( 'options-general.php' ) ),
						esc_html__( 'General settings', 'uichemy' )
					);
					continue;
				}
				printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html( (string) $warning['message'] ) );
			}
		}

		/**
		 * `admin_init`: repair an .htaccess whose WordPress block has a language
		 * prefix as its `RewriteBase` (`RewriteBase /fr/`, written by a rewrite flush
		 * during a language request before 5.5.4; every page then answers 500 while
		 * wp-admin still opens). The repair is core's own hard flush, the same write
		 * as saving Settings > Permalinks: it replaces only the WordPress block, and
		 * runs only when that block shows this exact fault. When the file is not
		 * writable, the notice gives the lines to put back. Never on the front end;
		 * single site only (core writes no .htaccess on multisite).
		 *
		 * @return void
		 */
		public static function repair_rewrite_base() {
			if ( is_multisite() || wp_doing_ajax() || ! current_user_can( 'manage_options' ) || ! class_exists( 'Uich_L10n_Links_Filter' ) ) {
				return;
			}
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/misc.php';
			$file = get_home_path() . '.htaccess';
			if ( ! is_readable( $file ) ) {
				return;
			}
			$bad = Uich_L10n_Links_Filter::prefixed_rewrite_base( implode( "\n", extract_from_markers( $file, 'WordPress' ) ) );
			if ( '' === $bad ) {
				return;
			}
			if ( wp_is_writable( $file ) ) {
				flush_rewrite_rules( true );
				$bad = Uich_L10n_Links_Filter::prefixed_rewrite_base( implode( "\n", extract_from_markers( $file, 'WordPress' ) ) );
			}
			$fixed = '' === $bad;
			add_action(
				'admin_notices',
				static function () use ( $fixed ) {
					if ( $fixed ) {
						printf(
							'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
							esc_html__( 'UiChemy Multilingual repaired your .htaccess file: its rewrite base pointed at a language address, which made pages fail to load.', 'uichemy' )
						);
						return;
					}
					$root = (string) wp_parse_url( Uich_L10n_Links_Filter::raw_home(), PHP_URL_PATH );
					$root = '' === trim( $root, '/' ) ? '/' : '/' . trim( $root, '/' ) . '/';
					printf(
						'<div class="notice notice-error"><p>%s</p><p><code>RewriteBase %s</code><br><code>RewriteRule . %sindex.php [L]</code></p><p><a href="%s">%s</a></p></div>',
						esc_html__( 'Your .htaccess file has a language address as its rewrite base, so pages fail to load, and UiChemy Multilingual cannot write to it. Make the file writable and open this screen again, or change these two lines in its WordPress block to:', 'uichemy' ),
						esc_html( $root ),
						esc_html( $root ),
						esc_url( admin_url( 'options-permalink.php' ) ),
						esc_html__( 'Permalink settings', 'uichemy' )
					);
				}
			);
		}

		/**
		 * `admin_init`: suggested text for Settings > Privacy (what Multilingual stores and sends).
		 *
		 * @return void
		 */
		public static function privacy_policy() {
			if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
				return;
			}
			$parts = array(
				__( 'This site uses UiChemy Multilingual to show its pages in more than one language.', 'uichemy' ),
				__( 'Language choice: when you pick a language, a cookie named uich_l10n_lang keeps your choice for one year. It holds only the language code.', 'uichemy' ),
				__( 'Translation on first visit (only when the site turns it on): to limit how many pages one visitor can ask to translate, the site keeps a count per visitor for the current hour. It stores a salted one-way hash of your IP address, never the address itself, in one record for that hour, which is deleted after the hour ends. The hash is not linked to any account or email address, so it cannot be exported or erased on request; it goes away on its own within an hour.', 'uichemy' ),
				__( 'AI translation: the text of the site\'s pages, menus and other content, and the site\'s glossary and style notes, are sent to the AI engine the site owner chose, to be translated. Visitor data is not sent.', 'uichemy' ),
				__( 'Editors: a user who writes, reviews or approves a translation by hand, or starts a site translation, is recorded by their user ID. Tools > Export Personal Data lists these records, and Tools > Erase Personal Data removes the user ID from them (the translations stay on the site).', 'uichemy' ),
			);
			wp_add_privacy_policy_content(
				__( 'UiChemy Multilingual', 'uichemy' ),
				wp_kses_post( '<p>' . implode( '</p><p>', array_map( 'esc_html', $parts ) ) . '</p>' )
			);
		}

		/**
		 * Require this lane's classes.
		 *
		 * @return void
		 */
		private static function load() {
			$dir = __DIR__ . '/';
			require_once $dir . 'class-uich-l10n-admin-objects.php';
			require_once $dir . 'class-uich-l10n-admin-service.php';
			require_once $dir . 'class-uich-l10n-admin-work.php';
			require_once $dir . 'class-uich-l10n-admin-list.php';
			require_once $dir . 'class-uich-l10n-admin-fields.php';
			require_once $dir . 'class-uich-l10n-rest.php';
			require_once $dir . 'class-uich-l10n-rest-work.php';
			require_once $dir . 'class-uich-l10n-rest-fields.php';
			require_once $dir . 'class-uich-l10n-rest-cli.php';
			require_once $dir . 'class-uich-l10n-abilities.php';
			require_once $dir . 'class-uich-l10n-mcp.php';
			require_once $dir . 'class-uich-l10n-columns.php';
			require_once $dir . 'class-uich-l10n-language-packs.php';
			require_once $dir . 'class-uich-l10n-privacy.php';
		}

		/**
		 * Hooks shared by both modes.
		 *
		 * @return void
		 */
		private static function hooks() {
			if ( self::$hooked ) {
				return;
			}
			self::$hooked = true;

			Uich_L10n_Rest::init();
			Uich_L10n_MCP::init(); // Multilingual's one ability, uichemy-composer/multilingual (helpers: Uich_L10n_Abilities).
			Uich_L10n_Language_Packs::init();
			Uich_L10n_Privacy::init();
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'dashboard_config' ), 20 );
			add_action( 'admin_init', array( __CLASS__, 'privacy_policy' ) );

			// Settings > Features (dashboard boot data, admin-ajax save) reads the
			// switch from `uich_l10n_settings.enabled`. A site that never saved the
			// option must read "off" there, not the Features default ("absent means
			// on"). wp-admin only: elsewhere get_option() keeps answering false.
			if ( is_admin() ) {
				add_filter( 'default_option_' . Uich_L10n_Core::OPTION, array( __CLASS__, 'default_settings' ), 10, 1 );
			}
		}

		/**
		 * The value of the settings option before it is first saved.
		 *
		 * @return array
		 */
		public static function default_settings() {
			return array( 'enabled' => false );
		}

		/**
		 * Screen config on the UiChemy dashboard.
		 *
		 * @param string $hook Admin page hook suffix.
		 * @return void
		 */
		public static function dashboard_config( $hook ) {
			if ( 'toplevel_page_uichemy' !== $hook || ! wp_script_is( self::DASH_HANDLE, 'registered' ) ) {
				return;
			}
			if ( is_callable( array( 'Uich_ND_Enqueue', 'localize_json' ) ) ) {
				Uich_ND_Enqueue::localize_json( self::DASH_HANDLE, 'uichemyL10n', self::config() ); // No inline script (strict CSP).
			} else {
				wp_localize_script( self::DASH_HANDLE, 'uichemyL10n', self::config() );
			}
		}

		/**
		 * The config object (`window.uichemyL10n`).
		 *
		 * @return array
		 */
		public static function config() {
			return array(
				'root'          => esc_url_raw( rest_url( Uich_L10n_Rest::NS . '/' ) ),
				'nonce'         => wp_create_nonce( 'wp_rest' ),
				'canSettings'   => current_user_can( 'manage_options' ),
				'active'        => Uich_L10n_Core::active(),
				'reason'        => Uich_L10n_Core::reason(),
				'flag'          => Uich_L10n_Core::flag(),
				'connectorsUrl' => admin_url( 'options-connectors.php' ),
				'generalUrl'    => admin_url( 'options-general.php' ),
				'featuresUrl'   => admin_url( 'admin.php?page=uichemy#/settings' ),
			);
		}

		/**
		 * The Translations list narrowed to one page's texts (where the page builders' editors
		 * send a person to translate their own widgets).
		 *
		 * @param int    $post_id Post ID.
		 * @param string $lang    Language code.
		 * @return string
		 */
		public static function list_url( $post_id, $lang = '' ) {
			$args = 'tab=translations&only=post:' . (int) $post_id;
			if ( '' !== (string) $lang ) {
				$args .= '&lang=' . rawurlencode( (string) $lang );
			}
			return admin_url( self::ROUTE . '?' . $args );
		}

		/**
		 * One object's translations: the Translations list narrowed to that page, product or
		 * category (its texts beside the original, editable in place), or to the site texts.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code.
		 * @return string
		 */
		public static function editor_url( $type, $id, $lang = '' ) {
			$type = (string) $type;
			if ( ( 'post' === $type || 'term' === $type ) && (int) $id > 0 ) {
				$args = 'tab=translations&only=' . $type . ':' . (int) $id;
			} else {
				$args = 'tab=translations&kind=' . ( 'option' === $type ? 'options' : 'all' );
			}
			if ( '' !== (string) $lang ) {
				$args .= '&lang=' . rawurlencode( (string) $lang );
			}
			return admin_url( self::ROUTE . '?' . $args );
		}
	}
}
