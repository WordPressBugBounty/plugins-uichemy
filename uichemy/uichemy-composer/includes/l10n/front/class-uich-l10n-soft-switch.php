<?php
/**
 * UiChemy Multilingual: language switch without a page reload (soft navigation).
 *
 * Server side this adds two things to every front-end page while a secondary language exists
 * (a 404, a search or an archive too: a click on a language there is recorded):
 * `assets/l10n/switcher.js` (footer, deferred) and one
 * `<script type="application/json" id="uich-l10n-soft">` { lang, langs: {BCP 47 tag: code},
 * alts: {code: URL}, hard, root, flip }. The scripts read the page's versions from `alts`
 * (Uich_L10n_Head::alternates_list(): the list hreflang prints, also on a noindex page; empty on a
 * page without versions, where every click is a normal page load), never from the hreflang links. Nothing else in the HTML changes: every /xx/ address answers exactly as before,
 * the header the script sends (X-Uich-L10n-Swap) changes nothing here (so page caches keep one
 * copy per address), and crawlers, which do not click, never run a switch.
 *
 * In the browser, a click on a link to one of the page's hreflang alternates (any switcher: the
 * shortcode, the block, the menu item, Twig `languages()`, a link in the content) fetches that
 * address, merges its text and attributes into the live page, replaces the head's SEO tags
 * (title, canonical, hreflang, description, Open Graph, JSON-LD), sets `lang`/`dir` and pushes
 * the real address. On any doubt (fetch error, non-HTML, a script the page does not have, a
 * structural change around scripts or widgets, the opt-outs below) the browser follows the link.
 * A switch between a left-to-right and a right-to-left language happens in place as well, except
 * on pages where scripts placed things for the old direction (sliders, carousels, script-laid
 * grids) or that end up wider than the window: those load normally. Filter
 * `uichemy/l10n/soft_switch_flip_direction` (true) false: every such switch loads normally.
 *
 * The visitor's choice: with the soft switch or browser language on, every page in two or more
 * languages (every language, not only the default one) loads switcher.js, which records a click on
 * a language link of any switcher (shortcode, block, menu item, Twig link) in the
 * cookie `uich_l10n_lang` and this tab's sessionStorage, with or without the soft switch.
 *
 * Browser language (`settings.switcher.detect` off | banner | auto, default off; filter
 * `uichemy/l10n/detect_mode`), on the default language's pages only, decided in the visitor's
 * browser by `assets/l10n/detect.js` (the server's HTML never depends on the visitor, so page
 * caches need no Vary and crawlers get the same page): the visitor's last choice (cookie
 * `uich_l10n_lang`), else the browser's languages (exact tag, then primary subtag), picks a
 * language with a version of this page. `banner`: a dismissible suggestion in that language
 * (dismiss = the cookie gets the page's language); `auto`: switch to it (soft switch, replacing
 * the history entry; when neither cookies nor sessionStorage work, only on arrival from another
 * site or no page, so a visitor who picked a language on this site is never sent back). Crawlers
 * and previews (user agent pattern, filter `uichemy/l10n/bot_pattern`) are never touched. No
 * server redirect, x-default unchanged.
 *
 * Off: setting `switcher.soft` (off by default, opt-in) and filter `uichemy/l10n/soft_switch_enabled`;
 * live edit mode, previews, the Customizer, feeds and embeds never get it. Pages switched with
 * a normal navigation (into and out of): WooCommerce cart, checkout and account pages (also
 * recognised in the browser by WooCommerce's body classes), addresses matching a pattern of
 * `uichemy/l10n/soft_switch_hard_paths` (`*` = any characters), and a
 * `<body data-uich-l10n-hard-switch>`. `hard` is worked out only with the soft switch on, and
 * the account page check never reads an option the page has not read already.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Soft_Switch' ) ) {

	/**
	 * Soft language switch: enqueue and page data.
	 */
	class Uich_L10n_Soft_Switch {

		/**
		 * Script handle.
		 */
		const HANDLE = 'uich-l10n-switcher';

		/**
		 * Id of the page data element.
		 */
		const DATA_ID = 'uich-l10n-soft';

		/**
		 * Handle of the browser language script.
		 */
		const DETECT_HANDLE = 'uich-l10n-detect';

		/**
		 * The suggestion banner's words, in the suggested language: text before the language's
		 * name, and the close button's label. Filter `uichemy/l10n/detect_banner_words`.
		 */
		const BANNER = array(
			'en' => array( 'This page in your language:', 'Close' ),
			'ar' => array( 'هذه الصفحة بلغتك:', 'إغلاق' ),
			'cs' => array( 'Tato stránka ve vašem jazyce:', 'Zavřít' ),
			'da' => array( 'Denne side på dit sprog:', 'Luk' ),
			'de' => array( 'Diese Seite in Ihrer Sprache:', 'Schließen' ),
			'el' => array( 'Αυτή η σελίδα στη γλώσσα σας:', 'Κλείσιμο' ),
			'es' => array( 'Esta página en su idioma:', 'Cerrar' ),
			'fa' => array( 'این صفحه به زبان شما:', 'بستن' ),
			'fi' => array( 'Tämä sivu omalla kielelläsi:', 'Sulje' ),
			'fr' => array( 'Cette page dans votre langue :', 'Fermer' ),
			'he' => array( 'הדף הזה בשפה שלך:', 'סגירה' ),
			'hi' => array( 'यह पेज आपकी भाषा में:', 'बंद करें' ),
			'hu' => array( 'Ez az oldal az Ön nyelvén:', 'Bezárás' ),
			'id' => array( 'Halaman ini dalam bahasa Anda:', 'Tutup' ),
			'it' => array( 'Questa pagina nella tua lingua:', 'Chiudi' ),
			'ja' => array( 'このページをあなたの言語で:', '閉じる' ),
			'ko' => array( '이 페이지를 내 언어로:', '닫기' ),
			'nb' => array( 'Denne siden på ditt språk:', 'Lukk' ),
			'nl' => array( 'Deze pagina in uw taal:', 'Sluiten' ),
			'pl' => array( 'Ta strona w Twoim języku:', 'Zamknij' ),
			'pt' => array( 'Esta página no seu idioma:', 'Fechar' ),
			'ro' => array( 'Această pagină în limba dvs.:', 'Închide' ),
			'ru' => array( 'Эта страница на вашем языке:', 'Закрыть' ),
			'sv' => array( 'Den här sidan på ditt språk:', 'Stäng' ),
			'th' => array( 'หน้านี้ในภาษาของคุณ:', 'ปิด' ),
			'tr' => array( 'Bu sayfa sizin dilinizde:', 'Kapat' ),
			'uk' => array( 'Ця сторінка вашою мовою:', 'Закрити' ),
			'vi' => array( 'Trang này bằng ngôn ngữ của bạn:', 'Đóng' ),
			'zh' => array( '用您的语言查看此页面：', '关闭' ),
		);

		/**
		 * Crawlers, previews, AI fetchers and tools that a browser language rule must never touch
		 * and that never start a translation on first visit (with Uich_L10n_On_Demand, which also
		 * requires a browser-like `Mozilla/` user agent). Google's crawlers and fetchers as its
		 * documentation lists them (common, special-case and user-triggered; read 2026-11-15):
		 * GoogleOther (-Image, -Video), Google-CloudVertexBot, Storebot-Google, APIs-Google,
		 * Google-Safety, the fetchers (Google-CWS, FeedFetcher-Google, Google-GeminiNotebook,
		 * Google-NotebookLM, Google-Agent, GoogleMessages, Google-Pinpoint, GoogleProducer,
		 * Google-Read-Aloud, google-speakr, Google-Site-Verification) and retired agents still
		 * seen in logs. Matched case-insensitively.
		 */
		const BOTS = 'bot/|bot;|bot\\)|bot-|[^a-z]bot\\b|slackbot|crawl|spider|slurp|mediapartners|adsbot|lighthouse|pagespeed|headlesschrome|facebookexternalhit|embedly|preview|whatsapp|telegram|discord|skype|validator|chatgpt-user|perplexity|meta-external|claude-user|google-inspectiontool|google-extended|googleother|google-cloudvertexbot|storebot-google|apis-google|google-safety|duplexweb-google|google favicon|googleweblight|google-cws|feedfetcher-google|google-gemininotebook|google-notebooklm|google-agent|googlemessages|google-pinpoint|googleproducer|google-read-aloud|google-speakr|google-site-verification|bytespider|curl/|wget/|python-|python/|go-http-client|scrapy|httpclient|okhttp|axios/|node-fetch|undici|java/|libwww|guzzle|postman';

		/**
		 * Memo: whether this page gets the script (null = not decided).
		 *
		 * @var bool|null
		 */
		private static $on = null;

		/**
		 * Hook in (front-end page views only).
		 *
		 * @return void
		 */
		public static function init() {
			if ( is_admin() || wp_doing_ajax() || ! Uich_L10n_Router::is_front() ) {
				return;
			}
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 20 );
			add_action( 'wp_footer', array( __CLASS__, 'print_data' ), 5 );
		}

		/**
		 * Whether this page gets the soft switch.
		 *
		 * @return bool
		 */
		public static function enabled() {
			if ( null !== self::$on ) {
				return self::$on;
			}
			$on = ! is_feed() && ! is_embed() && ! is_preview() && ! is_customize_preview() && ! is_robots();
			$on = $on && ! ( class_exists( 'Uich_L10n_Live_Edit' ) && Uich_L10n_Live_Edit::active() );
			// The settings first: the hreflang tags are only built when a feature is on.
			// On every language's pages (not only the default one's) when browser language is on:
			// switcher.js records the visitor's choice, which the default language's pages read.
			$on = $on && ( self::soft() || 'off' !== self::detect_setting() );
			// Every page of the site, not only one with versions in other languages: a 404, a
			// search or an author archive has a switcher too, and a click there must record the
			// visitor's choice. The page's versions (`alts`, possibly none) say where
			// a switch can happen in place.
			$on = $on && (bool) Uich_L10n_Languages::secondary();
			// Plain permalinks: no language addresses, nothing to switch to.
			$on = $on && Uich_L10n_Links_Filter::addresses();
			if ( did_action( 'wp' ) ) {
				self::$on = $on;
			}
			return $on;
		}

		/**
		 * Whether clicks on a language switch without a reload (setting and filter).
		 *
		 * @return bool
		 */
		public static function soft() {
			$stored = Uich_L10n_Languages::get( 'switcher' );
			$on     = is_array( $stored ) && ! empty( $stored['soft'] );
			/**
			 * Filters whether the page switches language without a reload.
			 *
			 * @param bool $on Setting `switcher.soft`.
			 */
			return (bool) apply_filters( 'uichemy/l10n/soft_switch_enabled', $on );
		}

		/**
		 * Browser language mode for this page: 'off' anywhere but the default language's pages.
		 *
		 * @return string off|banner|auto
		 */
		public static function detect_mode() {
			return Uich_L10n_Context::is_default() ? self::detect_setting() : 'off';
		}

		/**
		 * Browser language setting, on any page (switcher.js records choices everywhere it is on).
		 *
		 * @return string off|banner|auto
		 */
		public static function detect_setting() {
			$stored = Uich_L10n_Languages::get( 'switcher' );
			$mode   = is_array( $stored ) && isset( $stored['detect'] ) ? (string) $stored['detect'] : 'off';
			/**
			 * Filters the browser language mode: off, banner or auto. It acts on the default
			 * language's pages; on the other languages' pages anything but off only loads the
			 * script that records the visitor's choice.
			 *
			 * @param string $mode Setting `switcher.detect`.
			 */
			$mode = (string) apply_filters( 'uichemy/l10n/detect_mode', $mode );
			return in_array( $mode, Uich_L10n_Languages::DETECT, true ) ? $mode : 'off';
		}

		/**
		 * The suggestion banner's words in a language: { text, close } (English when unknown).
		 *
		 * @param string $locale WordPress locale.
		 * @return array
		 */
		public static function banner_words( $locale ) {
			$parts = explode( '_', (string) $locale );
			$code  = strtolower( $parts[0] );
			$words = isset( self::BANNER[ $code ] ) ? self::BANNER[ $code ] : self::BANNER['en'];
			/**
			 * Filters the suggestion banner's words for a language.
			 *
			 * @param array  $words  { 0: text before the language name, 1: label of the close button }.
			 * @param string $locale WordPress locale.
			 */
			$words = (array) apply_filters( 'uichemy/l10n/detect_banner_words', $words, (string) $locale );
			return array(
				'text'  => isset( $words[0] ) ? (string) $words[0] : self::BANNER['en'][0],
				'close' => isset( $words[1] ) ? (string) $words[1] : self::BANNER['en'][1],
			);
		}

		/**
		 * Whether this page is switched with a normal navigation (WooCommerce cart, checkout and
		 * account pages; addresses of `uichemy/l10n/soft_switch_hard_paths`).
		 *
		 * @return bool
		 */
		public static function hard() {
			// WooCommerce's cart and checkout tests read their page-ID options, which are not
			// autoloaded: asked only when the page read them already or is a page at all (a 404,
			// an archive or a post is neither). Their filters still apply.
			foreach ( array(
				'is_cart'     => 'woocommerce_cart_page_id',
				'is_checkout' => 'woocommerce_checkout_page_id',
			) as $fn => $option ) {
				if ( ! function_exists( $fn ) ) {
					continue;
				}
				if ( self::option_loaded( $option ) || is_page() ) {
					if ( call_user_func( $fn ) ) {
						return true;
					}
				} elseif ( apply_filters( 'is_cart' === $fn ? 'woocommerce_is_cart' : 'woocommerce_is_checkout', false ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filters, read only.
					return true;
				}
			}
			if ( self::account_page() ) {
				return true;
			}
			/**
			 * Filters the addresses switched with a normal navigation. Site paths (`/shop/basket/`),
			 * `*` matches any run of characters (`/members/*`). The language prefix is part of the path.
			 *
			 * @param string[] $patterns Patterns (none by default; WooCommerce pages are always hard).
			 */
			$patterns = (array) apply_filters( 'uichemy/l10n/soft_switch_hard_paths', array() );
			if ( ! $patterns ) {
				return false;
			}
			$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only matched against patterns.
			$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
			foreach ( $patterns as $pattern ) {
				if ( ! is_string( $pattern ) || '' === trim( $pattern ) ) {
					continue;
				}
				$re = '#^' . str_replace( '\*', '.*', preg_quote( trim( $pattern ), '#' ) ) . '$#i';
				if ( preg_match( $re, $path ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Whether this is WooCommerce's account page, without a query of its own:
		 * `is_account_page()` reads `woocommerce_myaccount_page_id`, which is not autoloaded. Only
		 * when the page already read it (WooCommerce's body classes do on every page that is not a
		 * shop, cart or checkout page) is it asked; else the page's own content and WooCommerce's
		 * filter decide. switcher.js also treats a `woocommerce-account` body class as hard.
		 *
		 * @return bool
		 */
		private static function account_page() {
			if ( ! function_exists( 'is_account_page' ) ) {
				return false;
			}
			if ( self::option_loaded( 'woocommerce_myaccount_page_id' ) ) {
				return (bool) is_account_page();
			}
			if ( function_exists( 'wc_post_content_has_shortcode' ) && wc_post_content_has_shortcode( 'woocommerce_my_account' ) ) {
				return true;
			}
			return (bool) apply_filters( 'woocommerce_is_account_page', false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, read only.
		}

		/**
		 * Whether get_option() would answer an option from memory (no query).
		 *
		 * @param string $name Option name.
		 * @return bool
		 */
		private static function option_loaded( $name ) {
			if ( false !== wp_cache_get( $name, 'options' ) ) {
				return true;
			}
			$none = wp_cache_get( 'notoptions', 'options' );
			if ( is_array( $none ) && isset( $none[ $name ] ) ) {
				return true;
			}
			$all = wp_load_alloptions();
			return isset( $all[ $name ] );
		}

		/**
		 * `wp_enqueue_scripts`.
		 *
		 * @return void
		 */
		public static function enqueue() {
			if ( ! self::enabled() ) {
				return;
			}
			list( $url, $ver ) = Uich_L10n_Core::asset( 'switcher.js' );
			wp_enqueue_script(
				self::HANDLE,
				$url,
				array(),
				$ver,
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
			if ( 'off' !== self::detect_mode() ) {
				list( $durl, $dver ) = Uich_L10n_Core::asset( 'detect.js' );
				wp_enqueue_script(
					self::DETECT_HANDLE,
					$durl,
					array( self::HANDLE ),
					$dver,
					array(
						'in_footer' => true,
						'strategy'  => 'defer',
					)
				);
			}
		}

		/**
		 * The page data: { lang, langs: {tag: code}, alts: {code: URL}, hard, root, flip, soft,
		 * detect[, bots, info] }. `hard` is only worked out with the soft switch on (it means
		 * nothing without it).
		 *
		 * @return array
		 */
		public static function data() {
			$langs = array();
			foreach ( Uich_L10n_Languages::all() as $code => $lang ) {
				$tag           = isset( $lang['locale'] ) && '' !== (string) $lang['locale'] ? Uich_L10n_Locale::bcp47( (string) $lang['locale'] ) : (string) $code;
				$langs[ $tag ] = (string) $code;
			}
			/**
			 * Filters the element whose content a soft switch merges (a CSS selector; default `body`).
			 *
			 * @param string $root Selector.
			 */
			$root           = (string) apply_filters( 'uichemy/l10n/soft_switch_root', 'body' );
			$soft           = self::soft();
			$data           = array(
				'lang'  => (string) Uich_L10n_Context::current(),
				'langs' => (object) $langs,
				'alts'  => (object) Uich_L10n_Head::alternates_list(),
				'hard'  => $soft && self::hard(),
				'root'  => '' !== trim( $root ) ? $root : 'body',
				/**
				 * Filters whether a switch between a left-to-right and a right-to-left language may
				 * happen in place (pages with sliders or script-laid grids still load normally).
				 *
				 * @param bool $flip Allow (default true).
				 */
				'flip'  => (bool) apply_filters( 'uichemy/l10n/soft_switch_flip_direction', true ),
			);
			$data['soft']   = $soft;
			$data['detect'] = self::detect_mode();
			if ( 'off' !== $data['detect'] ) {
				/**
				 * Filters the user agents the browser language rule never touches (a JS regular
				 * expression, case-insensitive): crawlers, link previews, audit tools.
				 *
				 * @param string $pattern Pattern.
				 */
				$data['bots'] = (string) apply_filters( 'uichemy/l10n/bot_pattern', self::BOTS );
				$info         = array();
				foreach ( Uich_L10n_Languages::all() as $code => $lang ) {
					$locale        = isset( $lang['locale'] ) ? (string) $lang['locale'] : '';
					$info[ $code ] = array_merge(
						array(
							'name' => isset( $lang['name'] ) ? (string) $lang['name'] : (string) $code,
							'tag'  => '' !== $locale ? Uich_L10n_Locale::bcp47( $locale ) : (string) $code,
							'rtl'  => '' !== $locale && Uich_L10n_Languages::is_rtl_locale( $locale ),
						),
						self::banner_words( $locale )
					);
				}
				$data['info'] = (object) $info;
			}
			return $data;
		}

		/**
		 * `wp_footer` (5): the page data for the script (a fetched page carries its own).
		 *
		 * @return void
		 */
		public static function print_data() {
			if ( ! self::enabled() ) {
				return;
			}
			$json = wp_json_encode( self::data(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			if ( ! is_string( $json ) ) {
				return;
			}
			echo '<script type="application/json" id="' . esc_attr( self::DATA_ID ) . '">' . $json . '</script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON with <, >, & escaped.
		}

		/**
		 * Test seam.
		 *
		 * @return void
		 */
		public static function reset() {
			self::$on = null;
		}
	}
}
