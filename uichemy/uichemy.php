<?php
/**
 * Plugin Name:       UiChemy - Convert Figma, Prompts and AI Builds to Elementor, Gutenberg and Bricks
 * Plugin URI:        https://uichemy.com
 * Description:       Convert Figma Design to 100% Editable WordPress websites in Elementor Website Builder and Gutenberg aka WordPress Block Editor.
 * Version:           5.10.1
 * Author:            POSIMYTH
 * Author URI:        https://posimyth.com
 * License:           GPLv3
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       uichemy
 * Domain Path:       /languages
 * Requires at least: 6.9
 * Tested up to:      7.2
 * Requires PHP:      7.4
 *
 * @link              https://posimyth.com
 * @package           Uichemy
 */

/** If this file is called directly, abort. */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'UICH_VERSION', '5.10.1' );
define( 'UICH_FILE', __FILE__ );
define( 'UICH_PATH', plugin_dir_path( __FILE__ ) );
define( 'UICH_URL', plugins_url( '/', __FILE__ ) );
define( 'UICH_BDNAME', basename( __DIR__ ) );
define( 'UICH_PBNAME', plugin_basename( __FILE__ ) );
define( 'UICH_USER_OPTION', 'uichemy_user' );
define( 'UICH_ADMIN_NOTICE_FALG', 1 );

/**
 * Brand helpers (name / logo / menu icon) — see includes/class-uich-brand.php.
 *
 * Required here, before anything else, because `admin_menu`, the editor enqueues
 * and the dashboard boot payload all brand themselves through these functions.
 */
require UICH_PATH . 'includes/class-uich-brand.php';

/**
 * One folder for everything UiChemy keeps on disk (wp-content/uichemy, uploads/uichemy), and the
 * one-time move of older sites' folders into it. Ahead of every feature that reads a folder.
 */
require UICH_PATH . 'includes/class-uich-storage.php';
Uich_Storage::init();

/**
 * "Why are you deactivating?" dialog on the Plugins screen (shared POSIMYTH SDK).
 */
require UICH_PATH . 'includes/class-uich-deactivation-survey.php';
require UICH_PATH . 'includes/class-uich-error-message.php';

require UICH_PATH . 'includes/class-uich-uichemy.php';

// Multilingual's hourly sweep, scheduled again on activation (deactivation removed it; QA 14ynqxzg1da).
register_activation_hook(
	__FILE__,
	static function ( $network_wide = false ) {
		require_once UICH_PATH . 'uichemy-composer/includes/l10n/core/uninstall-l10n.php';
		uich_l10n_activate_jobs( $network_wide );
	}
);

/**
 * Per-feature on/off switches (Settings > Features). Ahead of every module
 * loader below, because each one asks uich_feature_enabled() before booting.
 */
require UICH_PATH . 'includes/class-uich-features.php';

/**
 * The merged UiChemy builder runtime (uichemy-composer/).
 *
 * Required here, at plugin-file load time, rather than from
 * Uich_Uichemy::uich_load_dependencies() — that method already runs INSIDE
 * `plugins_loaded`, and the runtime registers its own `plugins_loaded` callback,
 * which is unreliable to add while that same hook is mid-flight.
 */
require UICH_PATH . 'includes/composer/class-uich-composer-loader.php';

/**
 * The Composer Builder (composer-builder/) — UiChemy's own page builder.
 *
 * Required here for the same reason as the line above: the loader registers
 * `init`, `admin_action_*` and `rest_api_init` callbacks, and adding those from
 * inside a `plugins_loaded` callback that is already running is unreliable.
 *
 * Self-contained — everything it owns (PHP, React source, assets) lives under
 * composer-builder/, and it touches no other subsystem.
 */
require UICH_PATH . 'composer-builder/includes/class-uich-cb-loader.php';

/**
 * The merged UiChemy Custom Fields runtime (includes/fields/).
 *
 * Required here for the same reason the composer loader is: the module registers
 * its own `plugins_loaded` callbacks, and adding those while that hook is already
 * mid-flight is unreliable.
 */
require UICH_PATH . 'includes/fields/class-uich-fields-loader.php';

/**
 * SMTP (Settings > SMTP). Its phpmailer_init hook reads the settings only when
 * mail is sent, and does nothing until SMTP is switched on.
 */
require UICH_PATH . 'includes/smtp/class-uich-smtp-secret.php';
require UICH_PATH . 'includes/smtp/class-uich-smtp.php';
Uich_SMTP::init();
