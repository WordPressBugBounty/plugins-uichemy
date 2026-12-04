<?php
/**
 * UiChemy Multilingual: languages and settings registry.
 *
 * One autoloaded option, `uich_l10n_settings`:
 *
 *     array(
 *         'enabled'    => bool,            // the stored switch (UICHEMY_L10N wins)
 *         'schema'     => int,             // table version, written by Uich_L10n_Schema only
 *         'default'    => array( 'code' => 'en', 'name' => 'English' ),
 *         'languages'  => array(           // secondary languages, keyed by code
 *             'fr' => array( 'locale' => 'fr_FR', 'slug' => 'fr', 'name' => 'Français', 'rtl' => false, 'enabled' => true ),
 *         ),
 *         'post_types' => array( 'page', 'post' ),   // translated as pages (one page for every language)
 *         'taxonomies_off' => array(),     // public taxonomies NOT translated (default: none; Custom Fields' switch and Settings)
 *         'auto'       => true,            // translate in the background on save
 *         'engine'     => 'cli',           // 'cli' (Local CLI through the browser, Pro; default) | 'core' (WordPress AI client) | 'pseudo' (needs UICHEMY_L10N_PSEUDO)
 *         'brand'      => '',              // legacy brand-voice note; moved into the style's instructions by schema 2 (Uich_L10n_Style::migrate())
 *         'style'      => array(           // translation style, short part (long texts: option uich_l10n_style, Uich_L10n_Style)
 *             'tone' => array( 'fr' => 'formal' ), 'audience' => 'general', 'glossary' => true, 'learn' => true, 'v' => 0,
 *         ),
 *         'switcher'   => array( 'flags' => false, 'names' => 'native', 'layout' => 'inline', 'hide_current' => false, 'soft' => false, 'detect' => 'off', 'placement' => 'manual' ), // soft: switch without a reload, opt-in (Uich_L10n_Soft_Switch); detect: off|banner|auto (browser language); placement: floating|menu|manual, stored only when set through the settings route; none stored reads as 'manual' (Uich_L10n_Switcher::placement())
 *         'exclude'    => array( 'paths' => array( '/legal/*' ), 'mode' => 'original' ),   // Uich_L10n_Exclusions
 *         'safety'     => false,           // safety net (output pass on secondary pages), opt-in
 *         'on_demand'  => false,           // translate on first visit (Uich_L10n_On_Demand), opt-in: the one visitor write
 *         'media'      => true,            // attachment alt / caption / title as overlay units
 *         'site_text'  => true,            // site title, tagline and other site options (Overlay_Options)
 *     )
 *
 * A secondary language entry also carries `english` (its English name, for the
 * switcher's "English names" option). Languages added by older versions have none
 * stored: it is filled on read from the locale (english_name(), a built-in
 * list); '' only for a locale the list does not know.
 *
 * Long or rarely read data lives in non-autoloaded options:
 * `uich_l10n_style`, `uich_l10n_ai`, `uich_l10n_runs`.
 *
 * The default language is the site locale (the WPLANG option, never get_locale(),
 * which the front lane filters). Its code is fixed the first time settings are
 * saved, so changing the site locale later never orphans stored units.
 *
 * A language `code` is the immutable id stored in the tables; `slug` is the URL
 * prefix and may change.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Languages' ) ) {

	/**
	 * Settings registry.
	 */
	class Uich_L10n_Languages {

		/**
		 * A language code: "fr", "pt-br", "zh-hant".
		 */
		const CODE_PATTERN = '/^[a-z]{2,3}(?:-[a-z0-9]{2,8})?$/D';

		/**
		 * A URL slug.
		 */
		const SLUG_PATTERN = '/^[a-z0-9][a-z0-9-]{0,11}$/D';

		/**
		 * A WordPress locale: "fr_FR", "de_DE_formal", "ja".
		 */
		const LOCALE_PATTERN = '/^[a-z]{2,3}(?:_[A-Za-z0-9]{2,8}){0,2}$/D';

		/**
		 * Slugs a language may not take (they are WordPress paths: the feeds WordPress answers at
		 * the site root, and the /login/, /admin/ and /dashboard/ shortcuts it redirects).
		 * A slug of digits only is refused too (sanitize_languages()): /2024/ is a date archive.
		 */
		const RESERVED_SLUGS = array( 'wp', 'wp-admin', 'wp-content', 'wp-includes', 'wp-json', 'feed', 'rss', 'rss2', 'atom', 'rdf', 'page', 'comments', 'search', 'author', 'embed', 'trackback', 'attachment', 'login', 'admin', 'dashboard' );

		/**
		 * Languages written right to left, by the language part of the locale, when
		 * no language pack is installed to say so (is_rtl_locale() reads the pack
		 * first). Derived from GlotPress's locale definitions (locales/locales.php,
		 * `text_direction = 'rtl'`, the data translate.wordpress.org runs on; read
		 * 2026-10-17): the WordPress locales ar, arq, ary, azb, bcc, bgn, ckb, dv,
		 * fa_IR/fa_AF, haz, he_IL, nqo, ps, skr, snd, ug_CN, ur, plus yi. Not listed:
		 * GlotPress's `ha` is Hausa in Arabic script but Hausa is mostly written in
		 * Latin script and has no WordPress locale; `ks` (Devanagari) and Kurmanji
		 * (`kmr`, code `ku`) are left to right.
		 */
		const RTL = array( 'ar', 'arq', 'ary', 'azb', 'bcc', 'bgn', 'ckb', 'dv', 'fa', 'haz', 'he', 'nqo', 'ps', 'skr', 'snd', 'ug', 'ur', 'yi' );

		/**
		 * Memo: locale => whether its language pack says rtl (null = no pack).
		 *
		 * @var array<string,bool|null>
		 */
		private static $pack_rtl = array();

		/**
		 * At most this many secondary languages.
		 */
		const MAX_LANGUAGES = 50;

		/**
		 * Post types that are always overlays, never per-language posts. A synced
		 * pattern (`wp_block`) is one post with its own units, shown translated
		 * wherever a page embeds it (Uich_L10n_Overlay_Patterns); it has no address.
		 * So are a block theme's edited template parts (`wp_template_part`) and
		 * navigation menus (`wp_navigation`): not public, no address, no
		 * sitemap or hreflang entry.
		 */
		const OVERLAY_TYPES = array( 'uichemy_template', 'nav_menu_item', 'wp_block', 'wp_template_part', 'wp_navigation' );

		/**
		 * Post types that are never translated.
		 */
		const NEVER = array( 'attachment', 'revision', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_template', 'wp_global_styles', 'wp_font_family', 'wp_font_face' );

		/**
		 * Normalised settings for this request.
		 *
		 * @var array|null
		 */
		private static $settings = null;

		/**
		 * The site locale for this request (memo: get_option( 'WPLANG' ) is not
		 * autoloaded and a missing option is read again whenever another plugin
		 * resets the options cache).
		 *
		 * @var string|null
		 */
		private static $site_locale = null;

		/**
		 * The default language for this request (memo).
		 *
		 * @var array|null
		 */
		private static $default = null;

		/**
		 * Defaults.
		 *
		 * @return array
		 */
		public static function defaults() {
			return array(
				'enabled'    => false,
				'schema'     => 0,
				'default'    => array(),
				'languages'  => array(),
				'post_types' => array( 'page', 'post' ),
				'taxonomies_off' => array(),
				'auto'       => true,
				'engine'     => 'cli',
				'ai_model'   => '', // WordPress AI connector model, "provider::model"; '' = WordPress picks.
				'brand'      => '',
				'style'      => array(
					'tone'     => array(),
					'audience' => 'general',
					'glossary' => true,
					'learn'    => true,
					'v'        => 0,
				),
				'switcher'   => array(
					'flags'        => false,
					'names'        => 'native',
					'layout'       => 'inline',
					'hide_current' => false,
					'soft'         => false,
					'detect'       => 'off',
				),
				'exclude'    => array(
					'paths' => array(),
					'mode'  => 'original',
				),
				'safety'     => false,
				'on_demand'  => false,
				'media'      => true,
				'site_text'  => true,
			);
		}

		/**
		 * Tones a language can be translated in.
		 */
		const TONES = array( 'informal', 'neutral', 'formal' );

		/**
		 * Audiences.
		 */
		const AUDIENCES = array( 'general', 'technical', 'non-technical', 'custom' );

		/**
		 * Switcher name styles: the language's own name, its English name, its code.
		 */
		const NAME_STYLES = array( 'native', 'english', 'code' );

		/**
		 * Switcher layouts: links in a row, or a dropdown (a <details> element, no script).
		 */
		const LAYOUTS = array( 'inline', 'dropdown' );

		/**
		 * Browser language on the default language's pages: nothing, a suggestion banner, or a
		 * switch in the visitor's browser (never a server redirect).
		 */
		const DETECT = array( 'off', 'banner', 'auto' );

		/**
		 * Where the switcher shows without being added by hand: a floating button in a
		 * bottom corner, the end of the main menu, or only where a block or shortcode is.
		 */
		const PLACEMENTS = array( 'floating', 'menu', 'manual' );

		/**
		 * At most this many excluded paths (autoloaded: kept small).
		 */
		const MAX_EXCLUDE = 30;

		/**
		 * At most this many characters per excluded path.
		 */
		const MAX_EXCLUDE_LEN = 120;

		/**
		 * Normalised settings.
		 *
		 * @return array
		 */
		public static function settings() {
			if ( null === self::$settings ) {
				$raw            = get_option( Uich_L10n_Core::OPTION, array() );
				self::$settings = self::normalize( is_array( $raw ) ? $raw : array() );
			}
			return self::$settings;
		}

		/**
		 * One setting.
		 *
		 * @param string $key Setting key.
		 * @return mixed
		 */
		/**
		 * A WordPress AI connector model id ("provider::model"), or '' when it is not one.
		 *
		 * @param string $id Raw id.
		 * @return string
		 */
		public static function model_id( $id ) {
			$id = substr( trim( $id ), 0, 200 );
			return preg_match( '/^[A-Za-z0-9_.\-]+::[A-Za-z0-9_.:\/@\-]+$/', $id ) ? $id : '';
		}

		/**
		 * One setting.
		 *
		 * @param string $key Setting name.
		 * @return mixed
		 */
		public static function get( $key ) {
			$settings = self::settings();
			return isset( $settings[ $key ] ) ? $settings[ $key ] : null;
		}

		/**
		 * Forget the request cache (after a write, or in tests).
		 *
		 * @return void
		 */
		public static function flush() {
			self::$settings    = null;
			self::$site_locale = null;
			self::$default     = null;
		}

		/**
		 * The site locale: the WPLANG option, 'en_US' when empty.
		 *
		 * @return string
		 */
		public static function site_locale() {
			if ( null === self::$site_locale ) {
				$locale = (string) get_option( 'WPLANG', '' );
				if ( defined( 'WPLANG' ) && '' === $locale ) {
					$locale = (string) WPLANG;
				}
				self::$site_locale = '' === $locale ? 'en_US' : $locale;
			}
			return self::$site_locale;
		}

		/**
		 * A language's name in that language, for a language saved without one
		 * ("English", "Français"): intl when it knows the name, else a short
		 * list of common languages, else the locale.
		 *
		 * @param string $locale WordPress locale.
		 * @return string
		 */
		public static function native_name( $locale ) {
			$locale = (string) $locale;
			$lang   = strtolower( (string) preg_replace( '/[_-].*$/', '', $locale ) );
			$known  = array(
				'en' => 'English',
				'fr' => 'Français',
				'de' => 'Deutsch',
				'es' => 'Español',
				'it' => 'Italiano',
				'pt' => 'Português',
				'nl' => 'Nederlands',
				'ar' => 'العربية',
				'hi' => 'हिन्दी',
				'gu' => 'ગુજરાતી',
				'ja' => '日本語',
				'zh' => '中文',
				'ru' => 'Русский',
				'tr' => 'Türkçe',
				'pl' => 'Polski',
			);
			if ( class_exists( 'Locale' ) ) {
				$name = (string) Locale::getDisplayLanguage( $locale, $locale );
				// Without the language's own data, intl answers in English ("French"): the list knows better.
				if ( '' !== $name && $name !== $lang && ( ! isset( $known[ $lang ] ) || 'en' === $lang ) ) {
					return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( mb_substr( $name, 0, 1, 'UTF-8' ), 'UTF-8' ) . mb_substr( $name, 1, null, 'UTF-8' ) : ucfirst( $name );
				}
			}
			return isset( $known[ $lang ] ) ? $known[ $lang ] : $locale;
		}

		/**
		 * Country of a WordPress locale that names none, for its flag. Languages spoken in many
		 * countries without one obvious flag (ca, eu, gl, eo, cy, gd, bo, ug) have none. The
		 * dashboard and editors read the same map (new-dashboard/src/l10n/flag.jsx).
		 */
		const REGIONS = array(
			'af'  => 'ZA',
			'am'  => 'ET',
			'ar'  => 'SA',
			'arg' => 'ES',
			'ary' => 'MA',
			'as'  => 'IN',
			'az'  => 'AZ',
			'azb' => 'IR',
			'bcc' => 'PK',
			'bel' => 'BY',
			'ceb' => 'PH',
			'ckb' => 'IQ',
			'dsb' => 'DE',
			'dzo' => 'BT',
			'el'  => 'GR',
			'et'  => 'EE',
			'fi'  => 'FI',
			'fo'  => 'FO',
			'fur' => 'IT',
			'fy'  => 'NL',
			'gu'  => 'IN',
			'haz' => 'AF',
			'hr'  => 'HR',
			'hsb' => 'DE',
			'hy'  => 'AM',
			'ja'  => 'JP',
			'kab' => 'DZ',
			'kir' => 'KG',
			'kk'  => 'KZ',
			'km'  => 'KH',
			'kmr' => 'TR',
			'kn'  => 'IN',
			'lo'  => 'LA',
			'lv'  => 'LV',
			'mn'  => 'MN',
			'mr'  => 'IN',
			'oci' => 'FR',
			'pcm' => 'NG',
			'ps'  => 'AF',
			'rhg' => 'MM',
			'sah' => 'RU',
			'skr' => 'PK',
			'snd' => 'PK',
			'sq'  => 'AL',
			'sw'  => 'KE',
			'szl' => 'PL',
			'tah' => 'PF',
			'te'  => 'IN',
			'th'  => 'TH',
			'tl'  => 'PH',
			'tt'  => 'RU',
			'uk'  => 'UA',
			'ur'  => 'PK',
			'vi'  => 'VN',
			'yor' => 'NG',
		);

		/**
		 * The country whose flag a locale shows: its region (fr_FR => FR, pt_BR => BR; variants
		 * such as de_DE_formal keep DE, numeric regions such as es_419 have none), else REGIONS
		 * for a locale without one (ar => SA), else ''. Filter `uichemy/l10n/switcher_region`.
		 *
		 * @param string $locale WordPress locale.
		 * @return string Two uppercase letters, or ''.
		 */
		public static function region( $locale ) {
			$parts  = explode( '_', (string) $locale );
			$lang   = strtolower( (string) array_shift( $parts ) );
			$region = '';
			foreach ( $parts as $part ) {
				if ( preg_match( '/^[A-Z]{2}$/', $part ) ) {
					$region = $part;
					break;
				}
			}
			if ( '' === $region && ! $parts && isset( self::REGIONS[ $lang ] ) ) {
				$region = self::REGIONS[ $lang ];
			}
			/**
			 * Filters the country whose flag a language shows ('' = no flag).
			 *
			 * @param string $region Two-letter country code or ''.
			 * @param string $locale WordPress locale.
			 */
			$region = strtoupper( (string) apply_filters( 'uichemy/l10n/switcher_region', $region, (string) $locale ) );
			return preg_match( '/^[A-Z]{2}$/', $region ) ? $region : '';
		}

		/**
		 * The address of a locale's flag image (assets/l10n/flags/{country}.svg), or '' when it
		 * has no country or no image.
		 *
		 * @param string $locale WordPress locale.
		 * @return string
		 */
		public static function flag_url( $locale ) {
			$cc = strtolower( self::region( $locale ) );
			if ( '' === $cc || ! is_file( dirname( __DIR__, 3 ) . '/assets/l10n/flags/' . $cc . '.svg' ) ) {
				return '';
			}
			return plugins_url( 'assets/l10n/flags/' . $cc . '.svg', dirname( __DIR__, 3 ) . '/index.php' );
		}

		/**
		 * The default language.
		 *
		 * @return array { code, locale, slug: '', name, rtl, enabled: true, default: true }
		 */
		public static function default_language() {
			if ( null !== self::$default ) {
				return self::$default;
			}
			$settings = self::settings();
			$locale   = self::site_locale();
			$code     = isset( $settings['default']['code'] ) ? $settings['default']['code'] : self::code_from_locale( $locale );
			$name     = isset( $settings['default']['name'] ) && '' !== $settings['default']['name'] ? $settings['default']['name'] : self::native_name( $locale );

			self::$default = array(
				'code'    => $code,
				'locale'  => $locale,
				'slug'    => '',
				'name'    => $name,
				'rtl'     => self::is_rtl_locale( $locale ),
				'enabled' => true,
				'default' => true,
			);
			return self::$default;
		}

		/**
		 * The default language code.
		 *
		 * @return string
		 */
		public static function default_code() {
			$lang = self::default_language();
			return $lang['code'];
		}

		/**
		 * Every language, default first, keyed by code.
		 *
		 * @param bool $enabled_only Drop disabled secondary languages.
		 * @return array<string,array>
		 */
		public static function all( $enabled_only = true ) {
			$default = self::default_language();
			$out     = array( $default['code'] => $default );
			foreach ( self::secondary( $enabled_only ) as $code => $lang ) {
				$out[ $code ] = $lang;
			}
			return $out;
		}

		/**
		 * Secondary languages, keyed by code.
		 *
		 * @param bool $enabled_only Drop disabled ones.
		 * @return array<string,array>
		 */
		public static function secondary( $enabled_only = true ) {
			$out = array();
			foreach ( self::settings()['languages'] as $code => $lang ) {
				if ( $enabled_only && empty( $lang['enabled'] ) ) {
					continue;
				}
				$lang['code']    = $code;
				$lang['default'] = false;
				$out[ $code ]    = $lang;
			}
			return $out;
		}

		/**
		 * One language by code (default included).
		 *
		 * @param string $code         Language code.
		 * @param bool   $enabled_only Only an enabled language.
		 * @return array|null
		 */
		public static function language( $code, $enabled_only = true ) {
			$all = self::all( $enabled_only );
			return isset( $all[ $code ] ) ? $all[ $code ] : null;
		}

		/**
		 * An enabled secondary language by URL slug.
		 *
		 * @param string $slug Slug.
		 * @return array|null
		 */
		public static function by_slug( $slug ) {
			$slug = strtolower( (string) $slug );
			foreach ( self::secondary() as $lang ) {
				if ( $lang['slug'] === $slug ) {
					return $lang;
				}
			}
			return null;
		}

		/**
		 * Whether a code is the default language.
		 *
		 * @param string $code Language code.
		 * @return bool
		 */
		public static function is_default( $code ) {
			return self::default_code() === (string) $code;
		}

		/**
		 * Whether a code is an enabled secondary language.
		 *
		 * @param string $code Language code.
		 * @return bool
		 */
		public static function is_secondary( $code ) {
			$secondary = self::secondary();
			return isset( $secondary[ (string) $code ] );
		}

		/**
		 * Post types translated as pages (registered and public): one post shows
		 * every language, with an address per language (`f:slug` units). Call
		 * after `init`.
		 *
		 * @return string[]
		 */
		public static function post_types() {
			$out = array();
			foreach ( self::settings()['post_types'] as $type ) {
				if ( post_type_exists( $type ) && is_post_type_viewable( $type ) && ! in_array( $type, self::overlay_post_types(), true ) ) {
					$out[] = $type;
				}
			}
			/**
			 * Filters the post types translated as pages.
			 *
			 * @param string[] $out Post types.
			 */
			return array_values( array_unique( (array) apply_filters( 'uichemy/l10n/post_types', $out ) ) );
		}

		/**
		 * Option: the public post types Multilingual has seen (add_new_post_types()).
		 */
		const SEEN_TYPES = 'uich_l10n_seen_post_types';

		/**
		 * `wp_loaded` (admin, cron, REST and CLI requests only): a public post type that appeared
		 * since the last look (a custom post type made with ACF, JetEngine, UiChemy Custom Fields or
		 * a plugin) joins the translated post types once. One the owner took off the list is never
		 * added again; nothing is written on a visitor's page view.
		 *
		 * @return string[] Post types added.
		 */
		public static function add_new_post_types() {
			if ( ! ( is_admin() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) ) {
				return array();
			}
			$now = array();
			foreach ( get_post_types( array( 'public' => true ), 'names' ) as $type ) {
				$type = (string) $type;
				// Builders' libraries and templates (an Elementor kit, Bricks templates, theme-builder
				// parts) are not pages a visitor reads: their texts are translated where they show.
				$library = in_array( $type, array( 'elementor_library', 'e-floating-buttons', 'bricks_template', 'nxt_builder', 'elementor-hf', 'ct_template', 'oxy_user_library', 'fl-builder-template', 'et_pb_layout', 'brizy_template', 'jet-theme-core', 'jet-engine', 'jet-smart-filters' ), true )
					|| preg_match( '/(?:template|library|layout|builder)/', $type );
				if ( ! $library && is_post_type_viewable( $type ) && ! in_array( $type, self::NEVER, true ) && ! in_array( $type, self::OVERLAY_TYPES, true ) ) {
					$now[] = $type;
				}
			}
			$seen = get_option( self::SEEN_TYPES, null );
			$seen = is_array( $seen ) ? array_map( 'strval', $seen ) : null;
			$new  = null === $seen ? $now : array_values( array_diff( $now, $seen ) );
			if ( ! $new ) {
				return array();
			}
			update_option( self::SEEN_TYPES, array_values( array_unique( array_merge( (array) $seen, $now ) ) ), false );
			$have = (array) self::settings()['post_types'];
			$add  = array_values( array_diff( $new, $have ) );
			if ( null === $seen ) {
				// The first look: the post types already on the site join, except products (their own lane).
				$add = array_values( array_diff( $add, self::overlay_post_types() ) );
			}
			if ( ! $add ) {
				return array();
			}
			$saved = self::save( array( 'post_types' => array_values( array_unique( array_merge( $have, $add ) ) ) ) );
			return is_wp_error( $saved ) ? array() : $add;
		}

		/**
		 * The names in a post_types list a caller sent (dashboard, MCP) that are neither a
		 * registered post type nor already in the saved list, so a made-up name is refused
		 * instead of silently switching translation off. Saved names stay accepted (a post type
		 * whose plugin is off for a while keeps its place).
		 *
		 * @param array $types Post type names.
		 * @return string[]
		 */
		public static function unknown_post_types( array $types ) {
			$stored  = (array) self::settings()['post_types'];
			$unknown = array();
			foreach ( $types as $type ) {
				if ( ! is_string( $type ) ) {
					continue; // save() refuses it with its own message.
				}
				$type = sanitize_key( $type );
				if ( '' !== $type && ! post_type_exists( $type ) && ! in_array( $type, $stored, true ) ) {
					$unknown[] = $type;
				}
			}
			return array_values( array_unique( $unknown ) );
		}

		/**
		 * Post types translated as overlays (one object, translated fields).
		 * The Woo lane adds product and product_variation through the filter.
		 *
		 * @return string[]
		 */
		public static function overlay_post_types() {
			$types = self::OVERLAY_TYPES;
			if ( post_type_exists( self::BRICKS_TEMPLATE ) ) {
				// Bricks templates (header, footer, section…): one template for every language, the
				// text of its UiChemy Composer sections translated on it and shown where it renders.
				$types[] = self::BRICKS_TEMPLATE;
			}
			/**
			 * Filters the post types translated as overlays.
			 *
			 * @param string[] $types Post types.
			 */
			return array_values( array_unique( (array) apply_filters( 'uichemy/l10n/overlay_post_types', $types ) ) );
		}

		/**
		 * Bricks' template post type (translated as an overlay while Bricks is active).
		 */
		const BRICKS_TEMPLATE = 'bricks_template';

		/**
		 * Post type of media: translated as an overlay when media
		 * is on, but never listed by overlay_post_types() (sitemaps, archives,
		 * list columns and "Translate site" walk that list) and never selectable
		 * as a per-language type (it stays in NEVER).
		 */
		const MEDIA_TYPE = 'attachment';

		/**
		 * Whether attachment text (alt, caption, title) is translated.
		 *
		 * @return bool
		 */
		public static function media() {
			$settings = self::settings();
			return ! isset( $settings['media'] ) || ! empty( $settings['media'] );
		}

		/**
		 * Whether the site's own text (site title, tagline) is translated.
		 *
		 * @return bool
		 */
		public static function site_text() {
			$settings = self::settings();
			return ! isset( $settings['site_text'] ) || ! empty( $settings['site_text'] );
		}

		/**
		 * How a post type is translated.
		 *
		 * @param string $type Post type.
		 * @return string 'posts', 'overlay' or '' (not translated). Attachments:
		 *                'overlay' while media() is on.
		 */
		public static function mode_for_post_type( $type ) {
			$type = (string) $type;
			if ( self::MEDIA_TYPE === $type ) {
				return self::media() ? 'overlay' : '';
			}
			if ( in_array( $type, self::overlay_post_types(), true ) ) {
				return 'overlay';
			}
			return in_array( $type, self::post_types(), true ) ? 'posts' : '';
		}

		/**
		 * How a post is translated: its post type's mode, except Elementor Pro
		 * global widgets (library templates of type `widget`), saved templates
		 * a widget embeds (EMBEDDED) and theme-builder templates (THEME_TYPES,
		 * THEME_POST_TYPES: header, footer, single, archive...), which are
		 * translated like pages (units on the template, applied where a page
		 * shows it) although the library is not translated; other saved page
		 * or section templates stay shared.
		 *
		 * @param WP_Post|int $post Post.
		 * @return string 'posts', 'overlay' or ''.
		 */
		public static function mode_for_post( $post ) {
			$post = get_post( $post );
			if ( ! $post instanceof WP_Post ) {
				return '';
			}
			return self::is_global_widget( $post ) ? 'posts' : self::mode_for_post_type( $post->post_type );
		}

		/**
		 * Global widget templates (and templates a widget embeds) in a status that is translated.
		 *
		 * @param string[] $statuses Post statuses.
		 * @return int[]
		 */
		public static function global_widget_sources( array $statuses = array( 'publish', 'future', 'draft', 'pending', 'private' ) ) {
			global $wpdb;
			$builders = array_values( array_filter( self::THEME_POST_TYPES, 'post_type_exists' ) );
			/**
			 * Filters whether global widget templates are translated (is_global_widget() asks it
			 * for one template; here, with no template, for the whole list).
			 *
			 * @param bool         $on   Default true.
			 * @param WP_Post|null $post Template; null when the whole list is read.
			 */
			if ( ( ! post_type_exists( 'elementor_library' ) && ! $builders ) || ! $statuses || ! apply_filters( 'uichemy/l10n/global_widgets', true, null ) ) {
				return array();
			}
			$in     = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
			$types  = array_merge( array( 'widget' ), self::THEME_TYPES );
			$in_tpl = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			// Theme-builder posts (Nexter) are templates only when Elementor builds them; '' never matches a post type.
			$in_bld = implode( ',', array_fill( 0, max( 1, count( $builders ) ), '%s' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Table names from $wpdb; one %s per status, template type and builder post type; self::EMBEDDED is a class constant.
			$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = '_elementor_template_type'
					 AND ( t.meta_value IN ({$in_tpl}) OR p.ID IN ( SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '" . self::EMBEDDED . "' ) )
					 WHERE p.post_type = 'elementor_library' AND p.post_status IN ({$in})
					 UNION
					 SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_elementor_edit_mode' AND m.meta_value = 'builder'
					 WHERE p.post_type IN ({$in_bld}) AND p.post_status IN ({$in})
					 ORDER BY ID",
					array_merge( $types, $statuses, $builders ? $builders : array( '' ), $statuses )
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			return array_values( array_filter( array_map( 'intval', (array) $ids ), array( __CLASS__, 'is_global_widget' ) ) );
		}

		/**
		 * Marks a saved template (container, section, page) a widget embeds
		 * by a template setting (The Plus switcher, tabs): from then on it is
		 * translated like a global widget.
		 */
		const EMBEDDED = '_uich_l10n_embedded';

		/**
		 * Saved template types a widget can embed.
		 */
		const EMBEDDABLE = array( 'container', 'section', 'page' );

		/**
		 * Elementor Pro theme-builder template types: a header, footer,
		 * single, archive or popup is shown on every page that matches its
		 * conditions, so its text is translated like a global widget's.
		 */
		const THEME_TYPES = array( 'header', 'footer', 'single', 'single-post', 'single-page', 'archive', 'search-results', 'error-404', 'popup', 'loop-item', 'product', 'product-archive' );

		/**
		 * Theme-builder post types whose Elementor-built templates are translated
		 * the same way: Nexter Builder headers, footers and sections.
		 */
		const THEME_POST_TYPES = array( 'nxt_builder' );

		/**
		 * Mark a saved template a page embeds (see EMBEDDED).
		 *
		 * @param int $template_id Template ID.
		 * @return void
		 */
		public static function mark_embedded( $template_id ) {
			$template_id = (int) $template_id;
			if ( 'elementor_library' === get_post_type( $template_id ) && in_array( get_post_meta( $template_id, '_elementor_template_type', true ), self::EMBEDDABLE, true )
				&& ! get_post_meta( $template_id, self::EMBEDDED, true ) ) {
				update_post_meta( $template_id, self::EMBEDDED, 1 );
			}
		}

		/**
		 * Whether a post is an Elementor Pro global widget template, a saved
		 * template a widget embeds (EMBEDDED, on it or on its source), or a
		 * theme-builder template (THEME_TYPES, or an Elementor-built post of
		 * THEME_POST_TYPES): one post for every language, no address.
		 *
		 * @param WP_Post|int $post Post.
		 * @return bool
		 */
		public static function is_global_widget( $post ) {
			$post = get_post( $post );
			if ( ! $post instanceof WP_Post ) {
				return false;
			}
			if ( in_array( $post->post_type, self::THEME_POST_TYPES, true ) ) {
				if ( 'builder' !== get_post_meta( $post->ID, '_elementor_edit_mode', true ) ) {
					return false;
				}
			} elseif ( 'elementor_library' !== $post->post_type ) {
				return false;
			} else {
				$type = get_post_meta( $post->ID, '_elementor_template_type', true );
				if ( 'widget' !== $type && ! in_array( $type, self::THEME_TYPES, true ) && ! ( in_array( $type, self::EMBEDDABLE, true ) && get_post_meta( $post->ID, self::EMBEDDED, true ) ) ) {
					return false;
				}
			}
			/**
			 * Whether Elementor global widgets are translated.
			 *
			 * @param bool    $on   Default true.
			 * @param WP_Post $post Template.
			 */
			return (bool) apply_filters( 'uichemy/l10n/global_widgets', true, $post );
		}

		/**
		 * Taxonomies whose terms are translated (overlay): every public taxonomy
		 * except nav_menu, post_format and those switched off (`taxonomies_off`).
		 *
		 * @return string[]
		 */
		public static function taxonomies() {
			$out = array();
			$off = (array) self::settings()['taxonomies_off'];
			foreach ( get_taxonomies( array( 'public' => true ), 'names' ) as $tax ) {
				if ( ! in_array( $tax, array( 'nav_menu', 'post_format' ), true ) && ! in_array( $tax, $off, true ) ) {
					$out[] = $tax;
				}
			}
			/**
			 * Filters the taxonomies whose terms are translated.
			 *
			 * @param string[] $out Taxonomies.
			 */
			return array_values( (array) apply_filters( 'uichemy/l10n/taxonomies', $out ) );
		}

		/**
		 * Options translated as overlays, as `name` or `name.path.to.key`.
		 *
		 * @return string[]
		 */
		public static function options() {
			/**
			 * Filters the translated options. The Woo lane adds its own.
			 *
			 * @param string[] $options Option names, `name` or `name.sub.key`.
			 */
			// The site's own text can be switched off (Settings, the setup wizard); lanes still add theirs.
			$base = self::site_text() ? array( 'blogname', 'blogdescription' ) : array();
			return array_values( array_unique( (array) apply_filters( 'uichemy/l10n/options', $base ) ) );
		}

		/**
		 * Save settings from a caller (admin REST, CLI). Unknown keys are dropped;
		 * `schema` is never taken from input. Language codes already stored stay.
		 *
		 * @param array $input Partial settings.
		 * @return array|WP_Error The saved, normalised settings.
		 */
		public static function save( array $input ) {
			$current = self::settings();
			$next    = $current;

			if ( array_key_exists( 'enabled', $input ) ) {
				$next['enabled'] = (bool) $input['enabled'];
			}
			if ( array_key_exists( 'auto', $input ) ) {
				$next['auto'] = (bool) $input['auto'];
			}
			if ( isset( $input['engine'] ) ) {
				if ( ! in_array( $input['engine'], array( 'core', 'cli', 'pseudo' ), true ) ) {
					return new WP_Error( 'uich_l10n_engine', __( 'Unknown translation engine.', 'uichemy' ) );
				}
				$next['engine'] = $input['engine'];
			}
			if ( isset( $input['ai_model'] ) && is_scalar( $input['ai_model'] ) ) {
				$next['ai_model'] = self::model_id( (string) $input['ai_model'] );
			}
			if ( isset( $input['brand'] ) ) {
				$next['brand'] = self::cut( sanitize_textarea_field( (string) $input['brand'] ), 500 );
			}
			if ( isset( $input['style'] ) ) {
				$style = self::sanitize_style( (array) $input['style'], $next['style'] );
				if ( is_wp_error( $style ) ) {
					return $style;
				}
				$next['style'] = $style;
			}
			if ( isset( $input['switcher'] ) ) {
				$switcher = self::sanitize_switcher( (array) $input['switcher'], $next['switcher'] );
				if ( is_wp_error( $switcher ) ) {
					return $switcher;
				}
				$next['switcher'] = $switcher;
			}
			if ( isset( $input['exclude'] ) ) {
				$exclude = self::sanitize_exclude( (array) $input['exclude'], $next['exclude'] );
				if ( is_wp_error( $exclude ) ) {
					return $exclude;
				}
				$next['exclude'] = $exclude;
			}
			if ( array_key_exists( 'safety', $input ) ) {
				$next['safety'] = (bool) $input['safety'];
			}
			if ( array_key_exists( 'on_demand', $input ) ) {
				// Kept as sent, also with an engine other than the WordPress AI engine
				// (it then does nothing): settings_notices() says so to the caller.
				$next['on_demand'] = (bool) $input['on_demand'];
			}
			if ( array_key_exists( 'media', $input ) ) {
				$next['media'] = (bool) $input['media'];
			}
			if ( array_key_exists( 'site_text', $input ) ) {
				$next['site_text'] = (bool) $input['site_text'];
			}
			if ( isset( $input['post_types'] ) ) {
				// A list of post type names: anything else ({ "a": 1 }, numbers) once saved ["1"] and
				// switched translation off for every page without a word.
				if ( ! is_array( $input['post_types'] ) || ( $input['post_types'] && ! wp_is_numeric_array( $input['post_types'] ) ) ) {
					return new WP_Error( 'uich_l10n_post_types', __( 'post_types must be a list of post type names, e.g. ["page", "post"].', 'uichemy' ) );
				}
				foreach ( $input['post_types'] as $type ) {
					if ( ! is_string( $type ) ) {
						return new WP_Error( 'uich_l10n_post_types', __( 'post_types must be a list of post type names, e.g. ["page", "post"].', 'uichemy' ) );
					}
				}
				$types = array();
				foreach ( $input['post_types'] as $type ) {
					$type = sanitize_key( (string) $type );
					if ( '' !== $type && ! in_array( $type, self::NEVER, true ) && ! in_array( $type, self::OVERLAY_TYPES, true ) ) {
						$types[] = $type;
					}
				}
				$next['post_types'] = array_values( array_unique( $types ) );
			}
			if ( isset( $input['taxonomies_off'] ) ) {
				$off = array();
				foreach ( (array) $input['taxonomies_off'] as $tax ) {
					$tax = sanitize_key( (string) $tax );
					if ( '' !== $tax && ! in_array( $tax, array( 'nav_menu', 'post_format' ), true ) ) {
						$off[] = $tax;
					}
				}
				$next['taxonomies_off'] = array_slice( array_values( array_unique( $off ) ), 0, 200 );
			}

			// The default language code is fixed on the first save.
			if ( empty( $next['default']['code'] ) ) {
				$next['default']['code'] = self::code_from_locale( self::site_locale() );
			}
			if ( isset( $input['default']['name'] ) ) {
				$next['default']['name'] = self::cut( sanitize_text_field( (string) $input['default']['name'] ), 60 );
			}

			if ( isset( $input['languages'] ) ) {
				$langs = self::sanitize_languages( (array) $input['languages'], $next['default']['code'] );
				if ( is_wp_error( $langs ) ) {
					return $langs;
				}
				$next['languages'] = $langs;
			}

			// Internal state is never taken from input.
			$next['schema'] = $current['schema'];
			if ( $next['style'] !== $current['style'] ) {
				$next['style']['v'] = (int) $current['style']['v'] + 1; // The style changed: translations made before are "older style".
			} else {
				$next['style']['v'] = (int) $current['style']['v'];
			}

			$saved = self::write( $next );

			// A new engine (or model) starts clean: what the old one failed on (a model that no longer
			// exists, a bad key) must not keep those pages out of the runs of the new one.
			if ( ! is_wp_error( $saved ) && class_exists( 'Uich_L10n_Queue' ) && is_callable( array( 'Uich_L10n_Queue', 'forget_failed' ) )
				&& ( ( $current['engine'] ?? '' ) !== ( $next['engine'] ?? '' ) || ( $current['ai_model'] ?? '' ) !== ( $next['ai_model'] ?? '' ) ) ) {
				Uich_L10n_Queue::forget_failed( '', null, true );
			}

			// WP-CLI (wp eval, scripts): a setting saved that does nothing is said out loud.
			if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) && ( array_key_exists( 'on_demand', $input ) || isset( $input['engine'] ) ) ) {
				foreach ( self::settings_notices( $saved ) as $notice ) {
					WP_CLI::warning( $notice['message'] );
				}
			}

			return $saved;
		}

		/**
		 * Saved settings that do nothing as they are, for the callers that save
		 * them (REST, MCP, WP-CLI). The value is kept; the caller tells the person.
		 *   - `on_demand_engine`: "Translate on first visit" is on, but the engine
		 *     is not the WordPress AI engine (`core`), the only one it runs on.
		 *
		 * @param array|null $settings Settings (default: the stored ones).
		 * @return array[] { code, message }
		 */
		public static function settings_notices( $settings = null ) {
			$s      = is_array( $settings ) ? $settings : self::settings();
			$engine = isset( $s['engine'] ) ? (string) $s['engine'] : 'core';
			$out    = array();
			if ( ! empty( $s['on_demand'] ) && 'core' !== $engine ) {
				$out[] = array(
					'code'    => 'on_demand_engine',
					'engine'  => $engine,
					'message' => __( 'Translate on first visit is on, but it works with the WordPress AI engine only: with the engine chosen now, pages are not translated when a visitor opens them. Choose the WordPress AI engine, or switch Translate on first visit off.', 'uichemy' ),
				);
			}
			return $out;
		}

		/**
		 * Validate the short part of the translation style.
		 *
		 * @param array $input   { tone?: {code: tone}, audience?, glossary?, learn? }.
		 * @param array $current Stored style.
		 * @return array|WP_Error
		 */
		public static function sanitize_style( array $input, array $current ) {
			$out = $current;
			if ( isset( $input['tone'] ) ) {
				$tone = array();
				foreach ( (array) $input['tone'] as $code => $value ) {
					$code = strtolower( (string) $code );
					if ( ! preg_match( self::CODE_PATTERN, $code ) ) {
						return new WP_Error( 'uich_l10n_tone', __( 'Invalid language in the tone list.', 'uichemy' ), array( 'code' => $code ) );
					}
					if ( ! in_array( $value, self::TONES, true ) ) {
						return new WP_Error( 'uich_l10n_tone', __( 'Tone must be informal, neutral or formal.', 'uichemy' ), array( 'code' => $code ) );
					}
					if ( 'neutral' !== $value ) {
						$tone[ $code ] = $value; // Neutral is the default: not stored.
					}
				}
				ksort( $tone );
				$out['tone'] = $tone;
			}
			if ( isset( $input['audience'] ) ) {
				if ( ! in_array( $input['audience'], self::AUDIENCES, true ) ) {
					return new WP_Error( 'uich_l10n_audience', __( 'Audience must be general, technical, non-technical or custom.', 'uichemy' ) );
				}
				$out['audience'] = $input['audience'];
			}
			foreach ( array( 'glossary', 'learn' ) as $flag ) {
				if ( array_key_exists( $flag, $input ) ) {
					$out[ $flag ] = (bool) $input[ $flag ];
				}
			}
			return $out;
		}

		/**
		 * Validate the switcher defaults.
		 *
		 * @param array $input   { flags?, names?, layout?, hide_current?, soft?, detect?, placement? }.
		 * @param array $current Stored switcher defaults.
		 * @return array|WP_Error
		 */
		public static function sanitize_switcher( array $input, array $current ) {
			$out = $current;
			if ( isset( $input['names'] ) ) {
				if ( ! in_array( $input['names'], self::NAME_STYLES, true ) ) {
					return new WP_Error( 'uich_l10n_switcher', __( 'Names must be native, english or code.', 'uichemy' ) );
				}
				$out['names'] = $input['names'];
			}
			if ( isset( $input['layout'] ) ) {
				if ( ! in_array( $input['layout'], self::LAYOUTS, true ) ) {
					return new WP_Error( 'uich_l10n_switcher', __( 'Layout must be inline or dropdown.', 'uichemy' ) );
				}
				$out['layout'] = $input['layout'];
			}
			if ( isset( $input['detect'] ) ) {
				if ( ! in_array( $input['detect'], self::DETECT, true ) ) {
					return new WP_Error( 'uich_l10n_switcher', __( 'Browser language is off, banner or auto.', 'uichemy' ) );
				}
				$out['detect'] = $input['detect'];
			}
			if ( isset( $input['placement'] ) ) {
				if ( ! in_array( $input['placement'], self::PLACEMENTS, true ) ) {
					return new WP_Error( 'uich_l10n_switcher', __( 'Placement must be floating, menu or manual.', 'uichemy' ) );
				}
				$out['placement'] = $input['placement'];
			}
			foreach ( array( 'flags', 'hide_current', 'soft' ) as $flag ) {
				if ( array_key_exists( $flag, $input ) ) {
					$out[ $flag ] = (bool) $input[ $flag ];
				}
			}
			return $out;
		}

		/**
		 * Validate URL exclusions: site paths, `*` matches any run of characters.
		 *
		 * @param array $input   { paths?: string[], mode?: 'original'|'404' }.
		 * @param array $current Stored exclusions.
		 * @return array|WP_Error
		 */
		public static function sanitize_exclude( array $input, array $current ) {
			$out = $current;
			if ( isset( $input['mode'] ) ) {
				if ( ! in_array( $input['mode'], array( 'original', '404' ), true ) ) {
					return new WP_Error( 'uich_l10n_exclude', __( 'Excluded addresses show the original or a "not found" page.', 'uichemy' ) );
				}
				$out['mode'] = $input['mode'];
			}
			if ( isset( $input['paths'] ) ) {
				$paths = array();
				foreach ( (array) $input['paths'] as $path ) {
					$path = Uich_L10n_Exclusions::normalize_rule( (string) $path );
					if ( '' === $path ) {
						continue;
					}
					if ( strlen( $path ) > self::MAX_EXCLUDE_LEN ) {
						return new WP_Error( 'uich_l10n_exclude', __( 'An excluded address is too long.', 'uichemy' ), array( 'path' => $path ) );
					}
					$paths[ $path ] = true;
				}
				if ( count( $paths ) > self::MAX_EXCLUDE ) {
					return new WP_Error( 'uich_l10n_exclude', __( 'Too many excluded addresses (30 at most).', 'uichemy' ) );
				}
				$out['paths'] = array_keys( $paths );
			}
			return $out;
		}

		/**
		 * Write internal state (Uich_L10n_Style only): `brand` (cleared once
		 * moved into the style), `style_v`.
		 *
		 * @param array $state { brand?: string, style_v?: int }.
		 * @return void
		 */
		public static function set_internal( array $state ) {
			$next = self::settings();
			if ( array_key_exists( 'brand', $state ) ) {
				$next['brand'] = (string) $state['brand']; // Uich_L10n_Style::migrate() only.
			}
			if ( array_key_exists( 'style_v', $state ) ) {
				$next['style']['v'] = (int) $state['style_v']; // Uich_L10n_Style::save() only (a long text changed).
			}
			self::write( $next );
		}

		/**
		 * Write the schema version (Uich_L10n_Schema only).
		 *
		 * @param int $version Version.
		 * @return void
		 */
		public static function set_schema( $version ) {
			$next           = self::settings();
			$next['schema'] = (int) $version;
			self::write( $next );
		}

		/**
		 * Multisite by folders: whether a site of this network lives at this site's path plus the slug.
		 *
		 * @param string $slug URL slug.
		 * @return bool
		 */
		public static function site_path_taken( $slug ) {
			return self::site_at_path( $slug ) > 0;
		}

		/**
		 * Multisite by folders: the ID of the site of this network that lives at this site's path
		 * plus the slug (0 when none, or not a multisite by folders).
		 *
		 * @param string $slug URL slug.
		 * @return int
		 */
		public static function site_at_path( $slug ) {
			if ( ! is_multisite() || is_subdomain_install() || '' === (string) $slug ) {
				return 0;
			}
			$site = get_site();
			if ( ! $site ) {
				return 0;
			}
			$ids = get_sites(
				array(
					'domain'     => $site->domain,
					'path'       => trailingslashit( $site->path ) . $slug . '/',
					'network_id' => get_current_network_id(),
					'number'     => 1,
					'fields'     => 'ids',
				)
			);
			return $ids ? (int) $ids[0] : 0;
		}

		/**
		 * Settings that keep a language from working, for status, settings and audit outputs
		 * (REST, MCP, WP-CLI) and the admin notices:
		 *   - `site_language`: the WordPress site language (WPLANG) is also an added language, so
		 *     the site's own pages and that language's pages are in the same language;
		 *   - `site_path`: multisite by folders, another site of the network lives at a language's
		 *     address (/de/), so visitors reach that site instead of this site's pages.
		 *
		 * @return array[] { code, lang, locale?, slug?, site_id?, enabled, message }
		 */
		public static function setup_warnings() {
			$out  = array();
			$site = self::site_locale();
			foreach ( self::secondary( false ) as $code => $lang ) {
				if ( isset( $lang['locale'] ) && (string) $lang['locale'] === $site ) {
					$out[] = array(
						'code'    => 'site_language',
						'lang'    => (string) $code,
						'locale'  => $site,
						'enabled' => ! empty( $lang['enabled'] ),
						'message' => sprintf(
							/* translators: 1: language name, 2: WordPress locale such as fr_FR */
							__( 'Your WordPress site language is %1$s (%2$s), which is also added as a language in UiChemy Multilingual. Your main pages and the %1$s pages are now in the same language. Set the site language back to your main language (Settings > General), or remove %1$s from Multilingual.', 'uichemy' ),
							(string) $lang['name'],
							$site
						),
					);
				}
			}
			if ( is_multisite() && ! is_subdomain_install() ) {
				foreach ( self::secondary( false ) as $code => $lang ) {
					$slug    = isset( $lang['slug'] ) ? (string) $lang['slug'] : '';
					$site_id = self::site_at_path( $slug );
					if ( $site_id > 0 ) {
						$out[] = array(
							'code'    => 'site_path',
							'lang'    => (string) $code,
							'slug'    => $slug,
							'site_id' => $site_id,
							'enabled' => ! empty( $lang['enabled'] ),
							'message' => sprintf(
								/* translators: 1: language name, 2: language address such as de */
								__( 'Another site of this network lives at /%2$s/, the address of %1$s in UiChemy Multilingual, so visitors reach that site instead of your %1$s pages. Change the address of %1$s under Multilingual > Languages, or move the other site.', 'uichemy' ),
								(string) $lang['name'],
								$slug
							),
						);
					}
				}
			}
			return $out;
		}

		/**
		 * `wp_validate_site_data` (multisite by folders): a site may not be created at, or moved
		 * to, the address of one of the main site's languages (/de/), whatever creates it
		 * (Network Admin, WP-CLI, wp_insert_site() or wp_update_site() from code). An existing
		 * site that already lives there can still be edited otherwise.
		 *
		 * @param WP_Error     $errors   Errors so far.
		 * @param array        $data     Site data ( domain, path, network_id… ).
		 * @param WP_Site|null $old_site The site before an update, null on insert.
		 * @return void
		 */
		public static function validate_site_path( $errors, $data, $old_site = null ) {
			if ( ! is_wp_error( $errors ) || ! is_array( $data ) || ! is_multisite() || is_subdomain_install() || empty( $data['domain'] ) || empty( $data['path'] ) ) {
				return;
			}
			$network = isset( $data['network_id'] ) ? (int) $data['network_id'] : get_current_network_id();
			$main_id = (int) get_main_site_id( $network );
			$main    = $main_id ? get_site( $main_id ) : null;
			$old_id  = $old_site instanceof WP_Site ? (int) $old_site->blog_id : 0;
			if ( ! $main || $old_id === (int) $main->blog_id ) {
				return;
			}
			if ( strtolower( (string) $data['domain'] ) !== strtolower( (string) $main->domain ) ) {
				return;
			}
			if ( $old_site instanceof WP_Site && $old_site->path === $data['path'] && $old_site->domain === $data['domain'] ) {
				return; // Not moved: an edit of another field.
			}
			$raw = get_blog_option( $main_id, Uich_L10n_Core::OPTION, array() );
			if ( ! is_array( $raw ) || empty( $raw['enabled'] ) || empty( $raw['languages'] ) || ! is_array( $raw['languages'] ) ) {
				return;
			}
			$base = trailingslashit( (string) $main->path );
			foreach ( $raw['languages'] as $lang ) {
				$slug = is_array( $lang ) && isset( $lang['slug'] ) ? strtolower( (string) $lang['slug'] ) : '';
				if ( '' !== $slug && strtolower( (string) $data['path'] ) === $base . $slug . '/' ) {
					$errors->add(
						'uich_l10n_site_path',
						sprintf(
							/* translators: %s: URL slug of a language, e.g. "de". */
							__( 'The address /%s/ is used by a language of the main site (UiChemy Multilingual). Choose another site address, or change that language\'s address first.', 'uichemy' ),
							$slug
						)
					);
					return;
				}
			}
		}

		/**
		 * Whether a URL slug is already an address of this site: a top-level page (any status a
		 * visitor or editor may reach, drafts included), a post when posts live at /%postname%/,
		 * or the first part of a public post type's or taxonomy's address (shop, product,
		 * category…). Write time only.
		 *
		 * @param string $slug URL slug.
		 * @return bool
		 */
		public static function slug_in_use( $slug ) {
			global $wpdb;
			$slug = (string) $slug;
			if ( '' === $slug ) {
				return false;
			}
			$types = array( 'page' );
			if ( 0 === strpos( (string) get_option( 'permalink_structure' ), '/%postname%' ) ) {
				$types[] = 'post';
			}
			$in = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %s per post type.
			$page = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_parent = 0 AND post_type IN ({$in}) AND post_status NOT IN ('trash','auto-draft','inherit') LIMIT 1", array_merge( array( $slug ), $types ) ) );
			if ( $page > 0 ) {
				return true;
			}
			$bases = array();
			foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
				if ( is_array( $type->rewrite ) && ! empty( $type->rewrite['slug'] ) ) {
					$bases[] = (string) $type->rewrite['slug'];
				}
				if ( is_string( $type->has_archive ) && '' !== $type->has_archive ) {
					$bases[] = $type->has_archive;
				}
			}
			foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $tax ) {
				if ( is_array( $tax->rewrite ) && ! empty( $tax->rewrite['slug'] ) ) {
					$bases[] = (string) $tax->rewrite['slug'];
				}
			}
			foreach ( $bases as $base ) {
				if ( strtolower( (string) strtok( trim( $base, '/' ), '/' ) ) === $slug ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * `subdirectory_reserved_names`: a new site may not take the main site's language slugs.
		 *
		 * @param string[] $names Reserved names.
		 * @return string[]
		 */
		public static function reserved_site_names( $names ) {
			if ( ! is_main_site() ) {
				return $names;
			}
			$names = (array) $names;
			foreach ( self::secondary( false ) as $lang ) {
				if ( ! empty( $lang['slug'] ) ) {
					$names[] = (string) $lang['slug'];
				}
			}
			return array_values( array_unique( $names ) );
		}

		/**
		 * `wp_unique_post_slug_is_bad_hierarchical_slug` and `wp_unique_post_slug_is_bad_flat_slug`:
		 * a top-level page (or a post when posts live at /%postname%/) may not take a language's
		 * URL slug, as the language would answer at its address. WordPress then adds "-2".
		 *
		 * @param bool   $bad       Whether the slug is refused.
		 * @param string $slug      Slug.
		 * @param string $post_type Post type.
		 * @param int    $parent    Parent ID (pages).
		 * @return bool
		 */
		public static function bad_post_slug( $bad, $slug, $post_type = '', $parent = 0 ) {
			if ( $bad || (int) $parent > 0 ) {
				return $bad;
			}
			if ( 'wp_unique_post_slug_is_bad_flat_slug' === current_filter() && ( 'post' !== $post_type || 0 !== strpos( (string) get_option( 'permalink_structure' ), '/%postname%' ) ) ) {
				return $bad;
			}
			if ( 'wp_unique_post_slug_is_bad_hierarchical_slug' === current_filter() && 'page' !== $post_type ) {
				return $bad;
			}
			$slug = strtolower( (string) $slug );
			foreach ( self::secondary( false ) as $lang ) {
				if ( isset( $lang['slug'] ) && strtolower( (string) $lang['slug'] ) === $slug ) {
					return true;
				}
			}
			return $bad;
		}

		/**
		 * Validate a list of secondary languages.
		 *
		 * @param array  $input        code|index => { code?, locale, slug?, name?, rtl?, enabled? }.
		 * @param string $default_code Default language code.
		 * @return array|WP_Error code => language.
		 */
		public static function sanitize_languages( array $input, $default_code ) {
			$out    = array();
			$slugs  = array();
			$auto   = array();
			$taken  = array( $default_code => true );
			$stored = self::settings()['languages'];

			if ( count( $input ) > self::MAX_LANGUAGES ) {
				return new WP_Error( 'uich_l10n_too_many', __( 'Too many languages.', 'uichemy' ) );
			}

			foreach ( $input as $index => $lang ) {
				if ( ! is_array( $lang ) ) {
					return new WP_Error( 'uich_l10n_language', __( 'Invalid language.', 'uichemy' ) );
				}
				$locale = isset( $lang['locale'] ) ? (string) $lang['locale'] : '';
				if ( ! preg_match( self::LOCALE_PATTERN, $locale ) ) {
					return new WP_Error( 'uich_l10n_locale', __( 'Invalid locale.', 'uichemy' ), array( 'locale' => $locale ) );
				}
				$code = isset( $lang['code'] ) ? strtolower( (string) $lang['code'] ) : ( is_string( $index ) ? strtolower( $index ) : '' );
				// The site language may not be added again. A language stored before the WordPress
				// site language was changed to it stays savable (setup_warnings() reports the
				// clash): refusing it made every Languages save fail until it was removed.
				if ( self::site_locale() === $locale && ! ( '' !== $code && isset( $stored[ $code ] ) && $stored[ $code ]['locale'] === $locale ) ) {
					return new WP_Error( 'uich_l10n_default_locale', __( 'The site language is already the default language.', 'uichemy' ) );
				}

				if ( '' === $code ) {
					$code = self::code_from_locale( $locale, array_keys( $taken ) );
				}
				if ( ! preg_match( self::CODE_PATTERN, $code ) || isset( $taken[ $code ] ) ) {
					return new WP_Error( 'uich_l10n_code', __( 'Invalid or duplicate language code.', 'uichemy' ), array( 'code' => $code ) );
				}
				// A stored code keeps its locale: units in that language were written for it.
				if ( isset( $stored[ $code ] ) && $stored[ $code ]['locale'] !== $locale ) {
					return new WP_Error( 'uich_l10n_code_locale', __( 'A language code cannot change its locale; add a new language instead.', 'uichemy' ), array( 'code' => $code ) );
				}

				$slug = isset( $lang['slug'] ) && '' !== trim( (string) $lang['slug'] ) ? strtolower( trim( (string) $lang['slug'] ) ) : $code;
				if ( ! preg_match( self::SLUG_PATTERN, $slug ) ) {
					return new WP_Error( 'uich_l10n_slug', __( 'The URL slug may use a-z, 0-9 and dashes, up to 12 characters, for example "fr".', 'uichemy' ), array( 'slug' => $slug ) );
				}
				$new_slug = ! isset( $stored[ $code ]['slug'] ) || $stored[ $code ]['slug'] !== $slug;
				// Checked when the slug is new: a language saved before a word was reserved stays savable.
				if ( $new_slug && ( in_array( $slug, self::RESERVED_SLUGS, true ) || ctype_digit( $slug ) ) ) {
					return new WP_Error(
						'uich_l10n_slug',
						/* translators: %s: URL slug of a language, e.g. "feed". */
						sprintf( __( 'The URL slug "%s" is an address WordPress uses. Choose another one.', 'uichemy' ), $slug ),
						array( 'slug' => $slug )
					);
				}
				if ( isset( $slugs[ $slug ] ) ) {
					return new WP_Error(
						'uich_l10n_slug',
						/* translators: %s: URL slug of a language, e.g. "fr". */
						sprintf( __( 'The URL slug "%s" is already used by another language.', 'uichemy' ), $slug ),
						array( 'slug' => $slug )
					);
				}
				// A new slug may not be the folder of another site of the network.
				if ( ( ! isset( $stored[ $code ]['slug'] ) || $stored[ $code ]['slug'] !== $slug ) && self::site_path_taken( $slug ) ) {
					return new WP_Error(
						'uich_l10n_slug_site',
						/* translators: %s: URL slug of a language, e.g. "de". */
						sprintf( __( 'The URL slug "%s" is already used by a site of this network.', 'uichemy' ), $slug ),
						array( 'slug' => $slug )
					);
				}
				// A new slug may not be the address of a page or of a post type or taxonomy: the
				// language would take over /shop/ and the real page would move.
				if ( ( ! isset( $stored[ $code ]['slug'] ) || $stored[ $code ]['slug'] !== $slug ) && self::slug_in_use( $slug ) ) {
					return new WP_Error(
						'uich_l10n_slug_used',
						/* translators: %s: URL slug of a language, e.g. "shop". */
						sprintf( __( 'The URL slug "%s" is already the address of a page or another part of this site. Choose another one.', 'uichemy' ), $slug ),
						array( 'slug' => $slug )
					);
				}

				$name    = isset( $lang['name'] ) ? self::cut( sanitize_text_field( (string) $lang['name'] ), 60 ) : '';
				$english = isset( $lang['english'] ) ? self::cut( sanitize_text_field( (string) $lang['english'] ), 60 ) : ( isset( $stored[ $code ]['english'] ) ? $stored[ $code ]['english'] : '' );

				$out[ $code ] = array(
					'locale'  => $locale,
					'slug'    => $slug,
					'name'    => '' === $name ? self::native_name( $locale ) : $name,
					'english' => '' === $english ? self::english_name( $locale ) : $english,
					'rtl'     => isset( $lang['rtl'] ) ? (bool) $lang['rtl'] : self::is_rtl_locale( $locale ),
					'enabled' => isset( $lang['enabled'] ) ? (bool) $lang['enabled'] : true,
				);
				if ( '' === $name ) {
					$auto[ $code ] = true;
				}
				$taken[ $code ] = true;
				$slugs[ $slug ] = true;
			}

			// One language per locale: adding fr_FR again made a second French ("fr-fr"). Only a
			// new language is refused, so a site that already has such a pair can still save.
			foreach ( $out as $code => $lang ) {
				if ( isset( $stored[ $code ] ) ) {
					continue;
				}
				foreach ( $out as $other => $twin ) {
					if ( $other !== $code && $twin['locale'] === $lang['locale'] ) {
						return new WP_Error(
							'uich_l10n_locale_taken',
							/* translators: 1: WordPress locale, e.g. "fr_FR"; 2: language code, e.g. "fr". */
							sprintf( __( 'The language %1$s is already added (code %2$s).', 'uichemy' ), $lang['locale'], $other ),
							array(
								'locale' => $lang['locale'],
								'code'   => $other,
							)
						);
					}
				}
			}

			// Two variants of one language named alike ("Português" twice): the region tells them apart.
			$names = array( strtolower( (string) self::default_language()['name'] ) => 1 );
			foreach ( $out as $lang ) {
				$key           = strtolower( (string) $lang['name'] );
				$names[ $key ] = isset( $names[ $key ] ) ? $names[ $key ] + 1 : 1;
			}
			foreach ( array_keys( $auto ) as $code ) {
				$parts = explode( '_', (string) $out[ $code ]['locale'] );
				if ( $names[ strtolower( (string) $out[ $code ]['name'] ) ] > 1 && isset( $parts[1] ) && '' !== $parts[1] ) {
					$out[ $code ]['name'] .= ' (' . strtoupper( $parts[1] ) . ')';
				}
			}

			return $out;
		}

		/**
		 * English names by locale, then by language part. Built in so a
		 * page view never needs the translation API (wp_get_available_translations()
		 * calls WordPress.org); the admin's locale picker stores the API's name
		 * when it has one.
		 */
		const ENGLISH_NAMES = array(
			'pt_BR' => 'Portuguese (Brazil)',
			'pt_PT' => 'Portuguese (Portugal)',
			'zh_CN' => 'Chinese (China)',
			'zh_TW' => 'Chinese (Taiwan)',
			'zh_HK' => 'Chinese (Hong Kong)',
			'en_GB' => 'English (UK)',
			'en_US' => 'English (United States)',
			'en_AU' => 'English (Australia)',
			'en_CA' => 'English (Canada)',
			'es_MX' => 'Spanish (Mexico)',
			'es_AR' => 'Spanish (Argentina)',
			'fr_CA' => 'French (Canada)',
			'fr_BE' => 'French (Belgium)',
			'de_CH' => 'German (Switzerland)',
			'de_AT' => 'German (Austria)',
			'nl_BE' => 'Dutch (Belgium)',
			'af'    => 'Afrikaans',
			'am'    => 'Amharic',
			'ar'    => 'Arabic',
			'az'    => 'Azerbaijani',
			'be'    => 'Belarusian',
			'bg'    => 'Bulgarian',
			'bn'    => 'Bengali',
			'bs'    => 'Bosnian',
			'ca'    => 'Catalan',
			'cs'    => 'Czech',
			'cy'    => 'Welsh',
			'da'    => 'Danish',
			'de'    => 'German',
			'el'    => 'Greek',
			'en'    => 'English',
			'eo'    => 'Esperanto',
			'es'    => 'Spanish',
			'et'    => 'Estonian',
			'eu'    => 'Basque',
			'fa'    => 'Persian',
			'fi'    => 'Finnish',
			'fr'    => 'French',
			'ga'    => 'Irish',
			'gl'    => 'Galician',
			'gu'    => 'Gujarati',
			'he'    => 'Hebrew',
			'hi'    => 'Hindi',
			'hr'    => 'Croatian',
			'hu'    => 'Hungarian',
			'hy'    => 'Armenian',
			'id'    => 'Indonesian',
			'is'    => 'Icelandic',
			'it'    => 'Italian',
			'ja'    => 'Japanese',
			'ka'    => 'Georgian',
			'kk'    => 'Kazakh',
			'km'    => 'Khmer',
			'kn'    => 'Kannada',
			'ko'    => 'Korean',
			'lo'    => 'Lao',
			'lt'    => 'Lithuanian',
			'lv'    => 'Latvian',
			'mk'    => 'Macedonian',
			'ml'    => 'Malayalam',
			'mn'    => 'Mongolian',
			'mr'    => 'Marathi',
			'ms'    => 'Malay',
			'my'    => 'Myanmar (Burmese)',
			'nb'    => 'Norwegian (Bokmål)',
			'ne'    => 'Nepali',
			'nl'    => 'Dutch',
			'nn'    => 'Norwegian (Nynorsk)',
			'pa'    => 'Punjabi',
			'pl'    => 'Polish',
			'ps'    => 'Pashto',
			'pt'    => 'Portuguese',
			'ro'    => 'Romanian',
			'ru'    => 'Russian',
			'si'    => 'Sinhala',
			'sk'    => 'Slovak',
			'sl'    => 'Slovenian',
			'sq'    => 'Albanian',
			'sr'    => 'Serbian',
			'sv'    => 'Swedish',
			'sw'    => 'Swahili',
			'ta'    => 'Tamil',
			'te'    => 'Telugu',
			'th'    => 'Thai',
			'tl'    => 'Tagalog',
			'tr'    => 'Turkish',
			'uk'    => 'Ukrainian',
			'ur'    => 'Urdu',
			'uz'    => 'Uzbek',
			'vi'    => 'Vietnamese',
			'zh'    => 'Chinese',
		);

		/**
		 * The English name of a locale: the full locale first (pt_BR), then its
		 * language part (fr_FR -> French); '' when unknown.
		 *
		 * @param string $locale Locale.
		 * @return string
		 */
		public static function english_name( $locale ) {
			$locale = (string) $locale;
			if ( isset( self::ENGLISH_NAMES[ $locale ] ) ) {
				return self::ENGLISH_NAMES[ $locale ];
			}
			$part = strtolower( (string) strtok( $locale, '_-' ) );
			return isset( self::ENGLISH_NAMES[ $part ] ) ? self::ENGLISH_NAMES[ $part ] : '';
		}

		/**
		 * A language code for a locale: the language part ("fr_FR" => "fr"), or
		 * language-region ("pt_BR" => "pt-br") when the short one is taken.
		 *
		 * @param string   $locale Locale.
		 * @param string[] $taken  Codes in use.
		 * @return string
		 */
		public static function code_from_locale( $locale, array $taken = array() ) {
			$parts = explode( '_', strtolower( (string) $locale ) );
			$base  = preg_replace( '/[^a-z]/', '', $parts[0] );
			$base  = '' === $base ? 'xx' : substr( $base, 0, 3 );
			if ( ! in_array( $base, $taken, true ) ) {
				return $base;
			}
			$region = isset( $parts[1] ) ? substr( preg_replace( '/[^a-z0-9]/', '', $parts[1] ), 0, 8 ) : '';
			$code   = '' !== $region ? $base . '-' . $region : $base;
			$n      = 2;
			while ( in_array( $code, $taken, true ) && $n < 100 ) {
				$code = $base . '-' . $n;
				++$n;
			}
			return $code;
		}

		/**
		 * Whether a locale is written right to left.
		 *
		 * @param string $locale Locale.
		 * @return bool
		 */
		public static function is_rtl_locale( $locale ) {
			$locale = (string) $locale;
			$pack   = self::pack_direction( $locale );
			if ( null !== $pack ) {
				return $pack;
			}
			$parts = explode( '_', strtolower( $locale ) );
			return in_array( $parts[0], self::RTL, true );
		}

		/**
		 * What the installed core language pack says about a locale's direction:
		 * the translation of 'ltr' in context 'text direction', the string core's
		 * WP_Locale reads for is_rtl().
		 *
		 * @param string $locale Locale.
		 * @return bool|null True for rtl, false for ltr, null when no pack is installed.
		 */
		public static function pack_direction( $locale ) {
			$locale = (string) $locale;
			if ( array_key_exists( $locale, self::$pack_rtl ) ) {
				return self::$pack_rtl[ $locale ];
			}
			self::$pack_rtl[ $locale ] = null;
			if ( ! preg_match( self::LOCALE_PATTERN, $locale ) || ! defined( 'WP_LANG_DIR' ) || ! class_exists( 'WP_Translation_File' ) ) {
				return null;
			}
			foreach ( array( '.l10n.php', '.mo' ) as $ext ) {
				$file = WP_LANG_DIR . '/' . $locale . $ext;
				if ( ! is_readable( $file ) ) {
					continue;
				}
				$source = WP_Translation_File::create( $file );
				if ( ! $source ) {
					continue;
				}
				$dir = $source->translate( "text direction\4ltr" );
				if ( is_string( $dir ) && in_array( $dir, array( 'rtl', 'ltr' ), true ) ) {
					self::$pack_rtl[ $locale ] = 'rtl' === $dir;
					break;
				}
			}
			return self::$pack_rtl[ $locale ];
		}

		/**
		 * Normalise a stored settings array.
		 *
		 * @param array $raw Stored value.
		 * @return array
		 */
		private static function normalize( array $raw ) {
			$out = self::defaults();
			foreach ( array( 'enabled', 'auto' ) as $key ) {
				if ( isset( $raw[ $key ] ) ) {
					$out[ $key ] = (bool) $raw[ $key ];
				}
			}
			$out['schema'] = isset( $raw['schema'] ) ? (int) $raw['schema'] : 0;
			if ( isset( $raw['engine'] ) && in_array( $raw['engine'], array( 'core', 'cli', 'pseudo' ), true ) ) {
				$out['engine'] = $raw['engine'];
			}
			if ( isset( $raw['ai_model'] ) && is_string( $raw['ai_model'] ) ) {
				$out['ai_model'] = self::model_id( $raw['ai_model'] );
			}
			if ( isset( $raw['brand'] ) && is_string( $raw['brand'] ) ) {
				$out['brand'] = $raw['brand'];
			}
			if ( isset( $raw['post_types'] ) && is_array( $raw['post_types'] ) ) {
				$out['post_types'] = array_values( array_filter( array_map( 'strval', $raw['post_types'] ) ) );
			}
			if ( isset( $raw['taxonomies_off'] ) && is_array( $raw['taxonomies_off'] ) ) {
				$out['taxonomies_off'] = array_values( array_filter( array_map( 'strval', $raw['taxonomies_off'] ) ) );
			}
			if ( isset( $raw['default'] ) && is_array( $raw['default'] ) ) {
				if ( isset( $raw['default']['code'] ) && preg_match( self::CODE_PATTERN, (string) $raw['default']['code'] ) ) {
					$out['default']['code'] = (string) $raw['default']['code'];
				}
				if ( isset( $raw['default']['name'] ) && is_string( $raw['default']['name'] ) ) {
					$out['default']['name'] = $raw['default']['name'];
				}
			}
			if ( isset( $raw['languages'] ) && is_array( $raw['languages'] ) ) {
				foreach ( $raw['languages'] as $code => $lang ) {
					if ( ! is_string( $code ) || ! preg_match( self::CODE_PATTERN, $code ) || ! is_array( $lang ) || empty( $lang['locale'] ) || empty( $lang['slug'] ) ) {
						continue;
					}
					$out['languages'][ $code ] = array(
						'locale'  => (string) $lang['locale'],
						'slug'    => (string) $lang['slug'],
						'name'    => isset( $lang['name'] ) ? (string) $lang['name'] : (string) $lang['locale'],
						'english' => isset( $lang['english'] ) && is_string( $lang['english'] ) && '' !== $lang['english'] ? $lang['english'] : self::english_name( (string) $lang['locale'] ),
						'rtl'     => ! empty( $lang['rtl'] ),
						'enabled' => ! isset( $lang['enabled'] ) || ! empty( $lang['enabled'] ),
					);
				}
			}
			if ( isset( $raw['style'] ) && is_array( $raw['style'] ) ) {
				$style = $raw['style'];
				if ( isset( $style['tone'] ) && is_array( $style['tone'] ) ) {
					foreach ( $style['tone'] as $code => $tone ) {
						// Only a language the site still has: a deleted one's tone made every Style save fail.
						if ( is_string( $code ) && isset( $out['languages'][ $code ] ) && in_array( $tone, self::TONES, true ) ) {
							$out['style']['tone'][ $code ] = $tone;
						}
					}
				}
				if ( isset( $style['audience'] ) && in_array( $style['audience'], self::AUDIENCES, true ) ) {
					$out['style']['audience'] = $style['audience'];
				}
				foreach ( array( 'glossary', 'learn' ) as $flag ) {
					if ( isset( $style[ $flag ] ) ) {
						$out['style'][ $flag ] = (bool) $style[ $flag ];
					}
				}
				$out['style']['v'] = isset( $style['v'] ) ? (int) $style['v'] : 0;
			}
			if ( isset( $raw['switcher'] ) && is_array( $raw['switcher'] ) ) {
				$sw = $raw['switcher'];
				if ( isset( $sw['names'] ) && in_array( $sw['names'], self::NAME_STYLES, true ) ) {
					$out['switcher']['names'] = $sw['names'];
				}
				if ( isset( $sw['layout'] ) && in_array( $sw['layout'], self::LAYOUTS, true ) ) {
					$out['switcher']['layout'] = $sw['layout'];
				}
				if ( isset( $sw['detect'] ) && in_array( $sw['detect'], self::DETECT, true ) ) {
					$out['switcher']['detect'] = $sw['detect'];
				}
				if ( isset( $sw['placement'] ) && in_array( $sw['placement'], self::PLACEMENTS, true ) ) {
					$out['switcher']['placement'] = $sw['placement'];
				}
				foreach ( array( 'flags', 'hide_current', 'soft' ) as $flag ) {
					if ( isset( $sw[ $flag ] ) ) {
						$out['switcher'][ $flag ] = (bool) $sw[ $flag ];
					}
				}
			}
			if ( isset( $raw['exclude'] ) && is_array( $raw['exclude'] ) ) {
				if ( isset( $raw['exclude']['mode'] ) && in_array( $raw['exclude']['mode'], array( 'original', '404' ), true ) ) {
					$out['exclude']['mode'] = $raw['exclude']['mode'];
				}
				if ( isset( $raw['exclude']['paths'] ) && is_array( $raw['exclude']['paths'] ) ) {
					$out['exclude']['paths'] = array_values( array_filter( array_map( 'strval', $raw['exclude']['paths'] ), 'strlen' ) );
				}
			}
			$out['safety']    = ! empty( $raw['safety'] );
			$out['on_demand'] = ! empty( $raw['on_demand'] );
			// Absent (settings saved by older versions) = on.
			$out['media'] = ! array_key_exists( 'media', $raw ) || ! empty( $raw['media'] );
			// Absent = on.
			$out['site_text'] = ! array_key_exists( 'site_text', $raw ) || ! empty( $raw['site_text'] );
			return $out;
		}

		/**
		 * Store settings (always autoloaded: Uich_L10n_Core reads the flag from the
		 * autoload cache).
		 *
		 * @param array $next Normalised settings.
		 * @return array
		 */
		private static function write( array $next ) {
			update_option( Uich_L10n_Core::OPTION, $next, true );
			self::flush();
			$saved = self::settings();

			/**
			 * Fires after the module settings are saved.
			 *
			 * @param array $saved Normalised settings.
			 */
			do_action( 'uichemy/l10n/settings_saved', $saved );

			return $saved;
		}

		/**
		 * Cut a string to a length in characters.
		 *
		 * @param string $text Text.
		 * @param int    $max  Characters.
		 * @return string
		 */
		private static function cut( $text, $max ) {
			return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
		}
	}
}
