<?php
/**
 * UiChemy Multilingual: translate on first visit (setting `on_demand`, off by default).
 *
 * A visitor opens a page of a translated post type under a secondary language prefix and the
 * page has no translation in that language yet, or some of it waits (pending units; stale ones
 * only with "Translate automatically" on). The page is served exactly as today (the original
 * with the rules for a page not live in the language: noindex, canonical to the default language, out of hreflang; crawlers see
 * what visitors see), and the page asks for its translation from the browser
 * (the first-visit card): the view itself writes nothing and sends no cache headers, so a page cache
 * may keep it. A page that may still be translated on a visit (eligible, not held, not done; any
 * engine but Local CLI) gets `assets/l10n/on-demand.js` and its data (`#uich-l10n-pending`), the
 * same HTML for every visitor and crawler. The script, in a browser only, sends
 * `POST uichemy/v1/l10n/page-status` { id, lang, token } (visit()); that request checks the page's
 * token (token(): an HMAC of page, language and time step printed in the page data, valid 12 to
 * 24 hours by default, filter `uichemy/l10n/on_demand_token_life`; without it nothing is asked,
 * so a script must load each page before it can ask for it), the visitor and the limits, and
 * schedules one background event (`uich_l10n_on_demand`: the same work as "Translate" in the
 * Languages column, run as no user). When the translation lands the queue
 * fires `uichemy/l10n/strings_translated` and the page cache purge
 * (Uich_L10n_Compat_Cache::purge()) drops the cached untranslated copy. Limits, all filterable
 * through `uichemy/l10n/on_demand_limits` (limits()):
 *   - one request per page and language per 15 minutes;
 *   - per visitor: 5 pages an hour; for the whole site: 20 pages an hour. The site counter is
 *     the option `uich_l10n_od_h_{hour}` (atomic), the visitors' counts are one option per hour,
 *     `uich_l10n_od_i_{hour}`, a map of salted one-way address hashes to counts changed with a
 *     compare-and-swap, so visitors arriving at the same moment cannot pass either limit and no
 *     row is written per visitor; the previous hours' counters are cleared (by the next hour's
 *     first request, or by the one-off `uich_l10n_on_demand_sweep` event). The per-visitor
 *     limit counts REMOTE_ADDR: behind a CDN or a proxy every visitor shares one bucket unless
 *     the site names the header its proxy sets (filter `uichemy/l10n/on_demand_proxy_header`,
 *     client_ip()) or returns the address from `uichemy/l10n/on_demand_client_ip`. A header is
 *     never read without that opt-in (a visitor could write any address there). The
 *     site-wide hourly limit is the spend guard;
 *   - only for a browser: a user agent that starts with `Mozilla/` and matches no pattern of
 *     Uich_L10n_Soft_Switch::BOTS (crawlers, link previews, AI fetchers such as ChatGPT-User or
 *     Perplexity-User) or of the `uichemy/l10n/bot_pattern` filter; never for curl, Wget,
 *     python-requests, Go, Scrapy or no user agent: all recognised before anything is written
 *     or scheduled (the script also stays quiet for those user agents). Never for previews,
 *     live edit, excluded pages, or the Local CLI engine (it runs
 *     only while the Multilingual screen is open, so a visitor could not wait for it).
 * Never for a password-protected page, or a page whose Composer sections still need their text
 * keys (that first step writes to the original, so it is left to an editor's "Translate" or
 * save).
 *
 * A visitor's view writes nothing; with this setting on
 * the browser's ask writes only the `uich_l10n_od_*` options and transients and one scheduled
 * event, within the limits above.
 *
 * The script shows a small polite status message in the page's language once the ask answers
 * `waiting`, polls the public read-only route `GET uichemy/v1/l10n/page-status?id=&lang=`
 * (registered only with the setting on; `waiting` | `done` for a page and language with an open
 * request, `missing` for any other without reading its units), and when done the page refreshes
 * in place (soft switch) or reloads. An ask that answers `done` (a cached copy older than the
 * translation) refreshes once.
 *
 * With the setting off only the background handler is hooked, and it returns at once: an event
 * queued before the setting was switched off ends quietly.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_On_Demand' ) ) {

	/**
	 * Translate on first visit.
	 */
	class Uich_L10n_On_Demand {

		/**
		 * Background event: translate one page in one language.
		 */
		const HOOK = 'uich_l10n_on_demand';

		/**
		 * One-off event at the start of the next hour: clears the hourly counters (the visitors'
		 * address hashes too) even when no visitor asks again.
		 */
		const SWEEP = 'uich_l10n_on_demand_sweep';

		/**
		 * Public route: GET reads a page's state, POST asks for its translation (visit()).
		 */
		const ROUTE = '/l10n/page-status';

		/**
		 * Script handle.
		 */
		const HANDLE = 'uich-l10n-on-demand';

		/**
		 * Failures that end the job but not the page: an exclusion can be lifted, so a later
		 * visit may ask again.
		 */
		const PASSING_FAILURES = array( 'uich_l10n_excluded' );

		/**
		 * How long a failure that is not permanent (retries used up: a provider outage, a bad
		 * answer) keeps visits from asking again. A permanent one blocks until the page changes.
		 */
		const RETRY_AFTER = DAY_IN_SECONDS;

		/**
		 * How long the page's ask token holds by default (filter `uichemy/l10n/on_demand_token_life`).
		 * A page served from a cache older than this asks nothing until the cache is renewed.
		 */
		const TOKEN_LIFE = DAY_IN_SECONDS;

		/**
		 * "Translating this page…" in the page's language (English when unknown).
		 */
		const TEXT = array(
			'en' => 'Translating this page for you…',
			'ar' => 'جارٍ ترجمة هذه الصفحة لك…',
			'cs' => 'Tuto stránku pro vás překládáme…',
			'da' => 'Vi oversætter denne side for dig…',
			'de' => 'Diese Seite wird für Sie übersetzt…',
			'el' => 'Μεταφράζουμε αυτή τη σελίδα για εσάς…',
			'es' => 'Estamos traduciendo esta página para usted…',
			'fa' => 'در حال ترجمهٔ این صفحه برای شما…',
			'fi' => 'Käännämme tätä sivua sinulle…',
			'fr' => 'Traduction de cette page en cours…',
			'he' => 'מתרגמים עבורך את הדף הזה…',
			'hi' => 'यह पेज आपके लिए अनुवाद किया जा रहा है…',
			'hu' => 'Lefordítjuk Önnek ezt az oldalt…',
			'id' => 'Halaman ini sedang diterjemahkan untuk Anda…',
			'it' => 'Stiamo traducendo questa pagina per te…',
			'ja' => 'このページを翻訳しています…',
			'ko' => '이 페이지를 번역하는 중입니다…',
			'nb' => 'Vi oversetter denne siden for deg…',
			'nl' => 'Deze pagina wordt voor u vertaald…',
			'pl' => 'Tłumaczymy dla Ciebie tę stronę…',
			'pt' => 'Traduzindo esta página…',
			'ro' => 'Traducem această pagină pentru dvs.…',
			'ru' => 'Переводим эту страницу для вас…',
			'sv' => 'Vi översätter den här sidan åt dig…',
			'th' => 'กำลังแปลหน้านี้ให้คุณ…',
			'tr' => 'Bu sayfa sizin için çevriliyor…',
			'uk' => 'Перекладаємо цю сторінку для вас…',
			'vi' => 'Đang dịch trang này cho bạn…',
			'zh' => '正在为您翻译此页面…',
		);

		/**
		 * The page waiting for its translation in this request: { id, lang } (null: none).
		 *
		 * @var array|null
		 */
		private static $pending = null;

		/**
		 * Hook in.
		 *
		 * @return void
		 */
		public static function init() {
			add_action( self::HOOK, array( __CLASS__, 'handle' ), 10, 2 );
			add_action( self::SWEEP, array( __CLASS__, 'sweep' ) ); // Also when off: the last hour's counters still go.
			if ( ! self::on() ) {
				return; // Off: no route, no visitor path, no script. handle() ends queued events.
			}
			add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
			if ( is_admin() || wp_doing_ajax() || ! Uich_L10n_Router::is_front() ) {
				return;
			}
			add_action( 'template_redirect', array( __CLASS__, 'maybe_queue' ), 20 );
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 21 );
			add_action( 'wp_footer', array( __CLASS__, 'print_data' ), 5 );
		}

		/**
		 * Whether "Translate on first visit" is on.
		 *
		 * @return bool
		 */
		public static function on() {
			return (bool) Uich_L10n_Languages::get( 'on_demand' );
		}

		/**
		 * Limits: { page_minutes, per_ip_hour, site_hour }.
		 *
		 * @return array
		 */
		public static function limits() {
			/**
			 * Filters the translate-on-first-visit limits.
			 *
			 * @param array $limits { page_minutes: one request per page and language, per_ip_hour, site_hour }.
			 */
			$limits = (array) apply_filters(
				'uichemy/l10n/on_demand_limits',
				array(
					'page_minutes' => 15,
					'per_ip_hour'  => 5,
					'site_hour'    => 20,
					'site_day'     => 100,
					'page_units'   => 400,
				)
			);
			// Bounded, so every transient written from them expires: a page waits at
			// most a day; the hourly counters are capped at a million.
			$int = static function ( $value, $default, $min, $max ) {
				$value = is_numeric( $value ) ? (float) $value : (float) $default;
				return (int) max( $min, min( $max, $value ) );
			};
			return array(
				'page_minutes' => $int( $limits['page_minutes'] ?? 15, 15, 1, DAY_IN_SECONDS / MINUTE_IN_SECONDS ),
				'per_ip_hour'  => $int( $limits['per_ip_hour'] ?? 5, 5, 0, 1000000 ),
				'site_hour'    => $int( $limits['site_hour'] ?? 20, 20, 0, 1000000 ),
				// A day's total, so the hourly count cannot run all day long on the owner's AI account,
				// and the size of one page: a visit never starts a very large translation.
				'site_day'     => $int( $limits['site_day'] ?? 100, 100, 0, 1000000 ),
				'page_units'   => $int( $limits['page_units'] ?? 400, 400, 1, 1000000 ),
			);
		}

		/**
		 * Whether the engine translates in the background (not the Local CLI one, available).
		 *
		 * @return bool
		 */
		public static function engine_runs() {
			if ( ! class_exists( 'Uich_L10n_Pipeline' ) ) {
				return false;
			}
			$engine = Uich_L10n_Pipeline::engine();
			return 'cli' !== $engine->id() && true === $engine->available();
		}

		/**
		 * The translation state of a source post in a language: done | waiting | missing.
		 *
		 * @param int    $source Source post ID.
		 * @param string $lang   Language code.
		 * @return string
		 */
		public static function state( $source, $lang ) {
			if ( ! class_exists( 'Uich_L10n_Admin_Objects' ) ) {
				return 'missing';
			}
			$cov = Uich_L10n_Admin_Objects::coverage_by_object( 'post', array( (int) $source ) );
			return self::state_of( isset( $cov[ (int) $source ][ (string) $lang ] ) ? $cov[ (int) $source ][ (string) $lang ] : array() );
		}

		/**
		 * Whether a visit asks for a translation that is out of date (the original changed). Only
		 * with "Translate automatically" on: with it off, the site owner decides when translations
		 * are made again, and a visitor must not start one (a paid AI call).
		 *
		 * @return bool
		 */
		public static function refresh_stale() {
			/**
			 * Filters whether translate-on-first-visit also translates out-of-date pages again.
			 *
			 * @param bool $on Default: the "Translate automatically" setting.
			 */
			return (bool) apply_filters( 'uichemy/l10n/on_demand_stale', (bool) Uich_L10n_Languages::get( 'auto' ) );
		}

		/**
		 * One state word from state counts. Units held for an Editor (held_pending, held_stale:
		 * changed by someone who cannot translate with AI) are no work for a visit on a page
		 * translated already: it is served as translated. A page with no translation
		 * at all in the language still waits for its first visit.
		 *
		 * @param array $states state => n.
		 * @return string done | waiting | missing
		 */
		private static function state_of( array $states ) {
			if ( ! array_sum( $states ) ) {
				return 'missing';
			}
			$held_pending = isset( $states['held_pending'] ) ? (int) $states['held_pending'] : 0;
			$held_stale   = isset( $states['held_stale'] ) ? (int) $states['held_stale'] : 0;
			$pending      = ( isset( $states['pending'] ) ? (int) $states['pending'] : 0 ) - $held_pending;
			$stale        = ( isset( $states['stale'] ) ? (int) $states['stale'] : 0 ) - $held_stale;
			if ( $pending > 0 || ( $stale > 0 && self::refresh_stale() ) ) {
				return 'waiting';
			}
			if ( $held_pending + $held_stale > 0 && ! self::visible( $states ) ) {
				return 'waiting';
			}
			return 'done';
		}

		/**
		 * Whether state counts show any translated text (shown on the page).
		 *
		 * @param array $states state => n.
		 * @return bool
		 */
		private static function visible( array $states ) {
			foreach ( array( 'machine', 'reviewed', 'human', 'review', 'stale' ) as $visible ) {
				if ( ! empty( $states[ $visible ] ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Same as `state()` for a page view, from the units rows the page read to render (every state:
		 * Uich_L10n_Overlay_Posts::owned_rows()), so a view costs no extra query. Rows that came
		 * from a persistent object cache carry no states: then a translated page is remembered
		 * for five minutes there, and other pages read their state counts. Not used by the status
		 * route or the background event, which need the current state.
		 *
		 * @param int    $source Source post ID.
		 * @param string $lang   Language code.
		 * @return string
		 */
		private static function view_state( $source, $lang ) {
			if ( class_exists( 'Uich_L10n_Overlay_Posts' ) ) {
				Uich_L10n_Overlay_Posts::load( array( (int) $source ), (string) $lang ); // Read already for the page: no query.
				list( $rows, $missing ) = Uich_L10n_Overlay_Posts::owned_rows( array( (int) $source ), (string) $lang );
				if ( ! $missing ) {
					$states = array();
					foreach ( $rows as $row ) {
						$st            = (string) $row['state'];
						$states[ $st ] = ( $states[ $st ] ?? 0 ) + 1;
						if ( ! empty( $row['held'] ) && ( 'pending' === $st || 'stale' === $st ) ) {
							$states[ 'held_' . $st ] = ( $states[ 'held_' . $st ] ?? 0 ) + 1;
						}
					}
					return self::state_of( $states );
				}
			}
			$ext = wp_using_ext_object_cache();
			$key = (int) $source . '|' . $lang;
			if ( $ext && 'done' === wp_cache_get( $key, 'uich_l10n_od' ) ) {
				return 'done';
			}
			$state = self::state( $source, $lang );
			if ( $ext && 'done' === $state ) {
				wp_cache_set( $key, 'done', 'uich_l10n_od', 5 * MINUTE_IN_SECONDS );
			}
			return $state;
		}

		/**
		 * Whether a source post may be translated without a person: published, no password, not
		 * excluded, of a translated type.
		 *
		 * @param WP_Post|null $post Source post.
		 * @return bool
		 */
		private static function open_source( $post ) {
			return $post instanceof WP_Post && 'publish' === $post->post_status && '' === (string) $post->post_password
				&& '' !== Uich_L10n_Languages::mode_for_post( $post )
				&& ! ( class_exists( 'Uich_L10n_Pipeline' ) && Uich_L10n_Pipeline::excluded( $post->ID ) );
		}

		/**
		 * Whether an editor took the page off in a language (live override 0 in the Languages
		 * column): a translation would not show there, so a visit never asks for one.
		 *
		 * @param int    $id   Post ID.
		 * @param string $lang Language code.
		 * @return bool
		 */
		private static function held( $id, $lang ) {
			if ( ! class_exists( 'Uich_L10n_Overlay_Posts' ) ) {
				return false;
			}
			$own = Uich_L10n_Overlay_Posts::live_override( (int) $id ); // Autoloaded option: no query.
			return isset( $own[ (string) $lang ] ) && ! $own[ (string) $lang ];
		}

		/**
		 * The source post a request shows, when it is translated content ('' types are not).
		 *
		 * @return int Source post ID, 0 for none.
		 */
		private static function queried_source() {
			if ( ! is_singular() ) {
				return 0;
			}
			$post = get_queried_object();
			if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
				return 0;
			}
			// One page: the queried post is the source itself.
			return self::open_source( $post ) ? (int) $post->ID : 0;
		}

		/**
		 * Whether this request is a visitor page view that may ask for a translation.
		 *
		 * @return bool
		 */
		private static function eligible() {
			if ( ! self::on() || Uich_L10n_Context::is_default() ) {
				return false;
			}
			$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
			if ( 'GET' !== $method || is_preview() || is_customize_preview() || is_feed() || is_embed() || is_robots() ) {
				return false;
			}
			if ( class_exists( 'Uich_L10n_Live_Edit' ) && Uich_L10n_Live_Edit::active() ) {
				return false;
			}
			return ! Uich_L10n_Router::page_excluded();
		}

		/**
		 * Whether a translation can run now: the engine works in the background.
		 *
		 * @return bool
		 */
		private static function can_run() {
			return self::engine_runs();
		}

		/**
		 * Whether the request comes from anything but a browser: a crawler, a link preview, an AI
		 * fetcher or a tool (it never asks for a translation; what it is served does not change).
		 * A browser's user agent starts with `Mozilla/` and matches no pattern of
		 * Uich_L10n_Soft_Switch::BOTS (or of the `uichemy/l10n/bot_pattern` filter, which the
		 * browser language script uses too); curl, Wget, python-requests, Go, Scrapy and an empty
		 * user agent do not start with it.
		 *
		 * @return bool
		 */
		private static function is_bot() {
			$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only matched.
			if ( 0 !== strpos( $ua, 'Mozilla/' ) || preg_match( '#' . Uich_L10n_Soft_Switch::BOTS . '#i', $ua ) ) {
				return true;
			}
			/** This filter is documented in includes/l10n/front/class-uich-l10n-soft-switch.php */
			$pattern = (string) apply_filters( 'uichemy/l10n/bot_pattern', Uich_L10n_Soft_Switch::BOTS );
			return Uich_L10n_Soft_Switch::BOTS !== $pattern && '' !== $pattern && (bool) @preg_match( '#' . str_replace( '#', '\\#', $pattern ) . '#i', $ua ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A filtered JS pattern may not compile in PCRE: then it adds nothing.
		}

		/**
		 * `template_redirect` (20): a page that may still be translated on a visit gets the ask
		 * script and its data (enqueue(), print_data()). Reads only: nothing is written, no cache
		 * header is sent and the HTML is the same for every visitor and crawler, so a page cache
		 * may keep it (the first-visit card). The script asks (visit()); a cached
		 * copy keeps asking for later visitors until the translation lands and the page cache
		 * purge drops it.
		 *
		 * @return void
		 */
		public static function maybe_queue() {
			if ( ! self::eligible() ) {
				return;
			}
			$source = self::queried_source();
			$lang   = (string) Uich_L10n_Context::current();
			if ( ! $source || self::held( $source, $lang ) || 'done' === self::view_state( $source, $lang ) ) {
				return;
			}
			// Not with the Local CLI engine, which never translates on a visit (no query: the
			// engine object only).
			if ( ! class_exists( 'Uich_L10n_Pipeline' ) || 'cli' === Uich_L10n_Pipeline::engine()->id() ) {
				return;
			}
			if ( ! Uich_L10n_Core::visit_may_ask() ) {
				return; // A logged-in Author or Shop manager does not start AI translation; visitors and customers do.
			}
			self::$pending = array(
				'id'   => $source,
				'lang' => $lang,
			);
		}

		/**
		 * A browser's ask for a page's translation (`POST /l10n/page-status`, from on-demand.js):
		 * the visitor checks, the limits and the background event that used to run on the page
		 * view. The caller has checked that the page is open and the language secondary.
		 *
		 * @param int    $source Source post ID.
		 * @param string $lang   Language code.
		 * @return string waiting (asked for now or in the last minutes) | done (translated already) | missing (not asked for)
		 */
		public static function visit( $source, $lang ) {
			$source = (int) $source;
			$lang   = (string) $lang;
			if ( self::is_bot() ) {
				return 'missing'; // Crawlers, link previews, AI fetchers and tools: nothing written or scheduled.
			}
			if ( ! Uich_L10n_Core::visit_may_ask() ) {
				return 'missing';
			}
			if ( self::held( $source, $lang ) || ! self::can_run() ) {
				return 'missing';
			}
			if ( 'done' === self::state( $source, $lang ) ) {
				return 'done'; // A cached copy older than the translation: the script refreshes once.
			}
			$key = md5( $source . '|' . $lang );
			if ( function_exists( 'wp_prime_option_caches' ) && ! wp_using_ext_object_cache() ) {
				// The three request transients below (and their timeouts): one query, not three.
				$names = array();
				foreach ( array( 'odfail_', 'od_', 'odrun_' ) as $kind ) {
					$names[] = '_transient_uich_l10n_' . $kind . $key;
					$names[] = '_transient_timeout_uich_l10n_' . $kind . $key;
				}
				wp_prime_option_caches( $names );
			}
			// A request that could not be queued (see handle()) is not asked again for an hour,
			// unless the page was changed since (the transient holds the time it was set).
			$failed_at = (int) get_transient( 'uich_l10n_odfail_' . $key );
			if ( $failed_at && $failed_at >= self::modified_at( $source ) ) {
				return 'missing';
			}
			$waiting = (bool) get_transient( 'uich_l10n_od_' . $key );
			if ( ! $waiting && self::failed_for_good( $source, $lang ) ) {
				// Its last job failed for good: no slot and no event for a run that would fail the
				// same way (the background check in handle() sees it too late, after a slot is used).
				set_transient( 'uich_l10n_odfail_' . $key, time(), HOUR_IN_SECONDS );
				return 'missing';
			}
			// Sections without text keys are never translated on a visitor's behalf (see handle()):
			// skip them here, before a slot is counted and a wait is shown that never ends.
			if ( ! $waiting && class_exists( 'Uich_L10n_Pipeline' ) && Uich_L10n_Pipeline::unkeyed_sections( $source ) ) {
				return 'missing';
			}
			if ( $waiting && ! get_transient( 'uich_l10n_odrun_' . $key ) ) {
				// Asked for but not started: WP-Cron can lose an event when many requests write its
				// list at once. Schedule it again (no new slot: it was counted).
				self::schedule( array( $source, $lang ) );
			}
			return $waiting || self::ask( $source, $lang ) ? 'waiting' : 'missing';
		}

		/**
		 * Ask for a page's translation within the limits. True when it was asked for now or in
		 * the last minutes (the visitor may wait for it).
		 *
		 * @param int    $source Source post ID.
		 * @param string $lang   Language code.
		 * @return bool
		 */
		public static function ask( $source, $lang ) {
			$limits = self::limits();
			$page   = 'uich_l10n_od_' . md5( (int) $source . '|' . $lang );
			if ( get_transient( $page ) ) {
				return true; // Already asked for: waiting.
			}
			$ip_raw = self::client_ip();
			/**
			 * Filters the visitor address the per-visitor limit counts (behind a trusted proxy, its
			 * client header; REMOTE_ADDR by default, which cannot be forged).
			 *
			 * @param string $ip_raw Address.
			 */
			$ip_raw = (string) apply_filters( 'uichemy/l10n/on_demand_client_ip', $ip_raw );
			$ip_raw = self::ip_group( $ip_raw );
			$hour   = gmdate( 'YmdH' );
			$site   = 'uich_l10n_od_h_' . $hour;
			$ip     = 'uich_l10n_od_i_' . $hour; // One row for every visitor this hour (visitor_slot()).
			$who    = substr( md5( $ip_raw . wp_salt( 'nonce' ) ), 0, 16 );
			// Limits first: a visitor or site over its hourly count writes no claim row.
			// The counters are read from the table, as take_slot() counts them (no cached copy).
			if ( $limits['site_hour'] <= 0 || $limits['per_ip_hour'] <= 0 || $limits['site_day'] <= 0 ) {
				return false;
			}
			global $wpdb;
			$day   = get_option( self::DAY, array() );
			$today = gmdate( 'Ymd' );
			if ( is_array( $day ) && isset( $day['d'], $day['n'] ) && $today === (string) $day['d'] && (int) $day['n'] >= $limits['site_day'] ) {
				return false; // The day's total is reached: visits wait for tomorrow (or an editor translates).
			}
			if ( class_exists( 'Uich_L10n_Schema' ) ) {
				$table   = Uich_L10n_Schema::units_table();
				$waiting = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE object_type = 'post' AND object_id = %d AND lang = %s AND state IN ('pending','stale')", (int) $source, (string) $lang ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( $waiting > $limits['page_units'] ) {
					return false; // Too large to start from a visit: an editor translates it.
				}
			}
			$claim  = self::claim_name( (int) $source, (string) $lang );
			$counts = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN ( %s, %s, %s )", $site, $ip, $claim ), OBJECT_K ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( isset( $counts[ $claim ] ) && (int) $counts[ $claim ]->option_value > time() ) {
				return true; // Already being translated: the visitor waits, whatever their own count.
			}
			$mine   = isset( $counts[ $ip ] ) ? self::visitor_count( (string) $counts[ $ip ]->option_value, $who ) : 0;
			if ( $mine >= $limits['per_ip_hour'] || ( isset( $counts[ $site ] ) && (int) $counts[ $site ]->option_value >= $limits['site_hour'] ) ) {
				return false;
			}
			// One request per page and language, atomically: visitors arriving at the
			// same moment would all miss the transient above and each take slots and schedule.
			// The one that claims asks; the others wait for it.
			if ( ! self::claim( (int) $source, (string) $lang, $limits['page_minutes'] * MINUTE_IN_SECONDS ) ) {
				// Another request holds the claim (or holds it still after a cache lost the transient):
				// no second slot, no second event. The transient is not written here: the
				// claiming request may not have scheduled its event yet, and a transient now would let
				// the next view reschedule beside it.
				return true;
			}
			if ( ! self::take_slot( $site, $limits['site_hour'], true ) ) {
				self::unclaim( (int) $source, (string) $lang );
				return false;
			}
			if ( ! self::visitor_slot( $ip, $who, $limits['per_ip_hour'], 1 ) ) {
				self::release_slot( $site );
				self::unclaim( (int) $source, (string) $lang );
				return false;
			}
			// The visitors row of this hour goes at the start of the next one, asked again or not
			// (checked by time: an earlier sweep may still be pending).
			$sweep_at = ( (int) floor( time() / HOUR_IN_SECONDS ) + 1 ) * HOUR_IN_SECONDS + MINUTE_IN_SECONDS;
			if ( ! wp_get_scheduled_event( self::SWEEP, array(), $sweep_at ) ) {
				wp_schedule_single_event( $sweep_at, self::SWEEP );
			}
			if ( ! self::schedule( array( (int) $source, (string) $lang ) ) ) {
				self::release_slot( $site );
				self::visitor_slot( $ip, $who, $limits['per_ip_hour'], -1 );
				self::unclaim( (int) $source, (string) $lang );
				return false;
			}
			set_transient( $page, 1, $limits['page_minutes'] * MINUTE_IN_SECONDS );
			$n = is_array( $day ) && isset( $day['d'], $day['n'] ) && $today === (string) $day['d'] ? (int) $day['n'] : 0;
			update_option(
				self::DAY,
				array(
					'd' => $today,
					'n' => $n + 1,
				),
				false
			);
			return true;
		}

		/**
		 * Option counting today's visit-started translations: { d: Ymd (UTC), n: count }.
		 */
		const DAY = 'uich_l10n_od_day';

		/**
		 * One visitor's count in the hourly visitors row (a JSON map of address hash => count).
		 *
		 * @param string $raw The row's value.
		 * @param string $who Address hash.
		 * @return int
		 */
		private static function visitor_count( $raw, $who ) {
			$map = json_decode( (string) $raw, true );
			return is_array( $map ) && isset( $map[ $who ] ) ? (int) $map[ $who ] : 0;
		}

		/**
		 * Change one visitor's count in the hourly visitors row `uich_l10n_od_i_{hour}` by one
		 * (`$step` 1 takes a slot within `$cap`, -1 gives one back), atomically: the row is created
		 * with INSERT IGNORE, then changed with an UPDATE that matches the value it read
		 * (compare-and-swap), tried again when another request changed it meanwhile. One row for
		 * every visitor of the hour (no row per visitor); it holds at most as many
		 * entries as the site counter allows asks in the hour, and goes with the hourly sweep
		 * (take_slot()).
		 *
		 * @param string $name Option name.
		 * @param string $who  Address hash (salted, one-way).
		 * @param int    $cap  Slots per visitor and hour.
		 * @param int    $step 1 or -1.
		 * @return bool Whether the count changed.
		 */
		private static function visitor_slot( $name, $who, $cap, $step ) {
			global $wpdb;
			if ( $step > 0 && $cap <= 0 ) {
				return false;
			}
			for ( $try = 0; $try < 8; $try++ ) {
				$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				if ( null === $raw ) {
					if ( $step < 0 ) {
						return false;
					}
					$created = 1 === (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						$wpdb->prepare(
							"INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, %s )",
							$name,
							(string) wp_json_encode( array( $who => 1 ) ),
							function_exists( 'wp_determine_option_autoload_value' ) ? 'off' : 'no'
						)
					);
					if ( $created ) {
						$none = wp_cache_get( 'notoptions', 'options' );
						if ( is_array( $none ) && isset( $none[ $name ] ) ) {
							unset( $none[ $name ] );
							wp_cache_set( 'notoptions', $none, 'options' );
						}
						wp_cache_delete( $name, 'options' );
						return true;
					}
					continue; // Another request created it meanwhile: read it again.
				}
				$map = json_decode( (string) $raw, true );
				$map = is_array( $map ) ? $map : array();
				$n   = isset( $map[ $who ] ) ? (int) $map[ $who ] : 0;
				if ( ( $step > 0 && $n >= $cap ) || ( $step < 0 && $n <= 0 ) ) {
					return false;
				}
				$n += $step > 0 ? 1 : -1;
				if ( $n > 0 ) {
					$map[ $who ] = $n;
				} else {
					unset( $map[ $who ] );
				}
				$new = (string) wp_json_encode( (object) $map );
				if ( 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $new, $name, (string) $raw ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					wp_cache_delete( $name, 'options' );
					return true;
				}
			}
			return false; // Too busy: refused, as a full count would be.
		}

		/**
		 * Claim the request for a page and language for `$ttl` seconds, atomically: a row
		 * `uich_l10n_od_c_{md5}` whose value is its expiry time, created with INSERT IGNORE or
		 * taken over with one conditional UPDATE when expired. True for the one request that
		 * gets it. The row lives in the options table even with a persistent object cache, so a
		 * lost transient never costs a second slot. The background event releases it when it
		 * gives up (give_up()); expired rows go with the hourly sweep (take_slot()).
		 *
		 * @param int    $source Source post ID.
		 * @param string $lang   Language code.
		 * @param int    $ttl    Seconds.
		 * @return bool
		 */
		private static function claim( $source, $lang, $ttl ) {
			global $wpdb;
			$name  = self::claim_name( $source, $lang );
			$now   = time();
			$until = (string) ( $now + max( 1, (int) $ttl ) );
			$auto  = function_exists( 'wp_determine_option_autoload_value' ) ? 'off' : 'no';
			if ( 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, %s )", $name, $until, $auto ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				return true;
			}
			return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value + 0 <= %d", $until, $name, $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		/**
		 * Give a claim back (the request was refused or could not be scheduled).
		 *
		 * @param int    $source Source post ID.
		 * @param string $lang   Language code.
		 * @return void
		 */
		private static function unclaim( $source, $lang ) {
			global $wpdb;
			$wpdb->delete( $wpdb->options, array( 'option_name' => self::claim_name( $source, $lang ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		/**
		 * The claim row's name.
		 *
		 * @param int    $source Source post ID.
		 * @param string $lang   Language code.
		 * @return string
		 */
		private static function claim_name( $source, $lang ) {
			return 'uich_l10n_od_c_' . md5( (int) $source . '|' . $lang );
		}

		/**
		 * The visitor's address: REMOTE_ADDR, or, when the site names the header its trusted proxy
		 * or CDN sets (filter `uichemy/l10n/on_demand_proxy_header`, e.g. `CF-Connecting-IP` or
		 * `X-Forwarded-For`), the last valid address in that header (the one the proxy added; the
		 * ones before it are whatever the visitor sent). Without the filter no header is read: a
		 * visitor could write any address there.
		 *
		 * @return string
		 */
		public static function client_ip() {
			$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) wp_unslash( $_SERVER['REMOTE_ADDR'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Hashed only.
			/**
			 * Filters the request header that holds the visitor's address behind a trusted proxy
			 * or CDN ('' = none, REMOTE_ADDR is used).
			 *
			 * @param string $header Header name, e.g. 'CF-Connecting-IP' or 'X-Forwarded-For'.
			 */
			$header = (string) apply_filters( 'uichemy/l10n/on_demand_proxy_header', '' );
			if ( '' === $header ) {
				return $ip;
			}
			$key = 'HTTP_' . strtoupper( str_replace( '-', '_', preg_replace( '/^HTTP[_-]/i', '', trim( $header ) ) ) );
			if ( empty( $_SERVER[ $key ] ) ) {
				return $ip;
			}
			$list = array_reverse( array_map( 'trim', explode( ',', (string) wp_unslash( $_SERVER[ $key ] ) ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each part is validated as an address.
			foreach ( $list as $part ) {
				if ( false !== filter_var( $part, FILTER_VALIDATE_IP ) ) {
					return $part;
				}
			}
			return $ip;
		}

		/**
		 * The token a page prints for its ask (print_data()) and the ask route checks: an HMAC of
		 * the page, the language and a time step, so a script cannot ask for pages blind; it has
		 * to load each page first. It holds for half the token life to the whole of it.
		 *
		 * @param int    $source Source post ID.
		 * @param string $lang   Language code.
		 * @param int    $back   0 = the current time step, 1 = the one before.
		 * @return string
		 */
		public static function token( $source, $lang, $back = 0 ) {
			/**
			 * Filters how long a page's translate-on-first-visit token holds (seconds, 1 hour to
			 * 7 days). Raise it when a page cache keeps pages longer than a day.
			 *
			 * @param int $life Seconds.
			 */
			$life = (int) apply_filters( 'uichemy/l10n/on_demand_token_life', self::TOKEN_LIFE );
			$half = (int) ( max( HOUR_IN_SECONDS, min( WEEK_IN_SECONDS, $life ) ) / 2 );
			$step = (int) floor( time() / $half ) - (int) $back;
			return substr( hash_hmac( 'sha256', 'uich_l10n_od|' . (int) $source . '|' . $lang . '|' . $step, wp_salt( 'nonce' ) ), 0, 24 );
		}

		/**
		 * Whether a token from the ask is one this site printed for the page lately.
		 *
		 * @param int    $source Source post ID.
		 * @param string $lang   Language code.
		 * @param string $token  Token.
		 * @return bool
		 */
		public static function token_ok( $source, $lang, $token ) {
			$token = (string) $token;
			return '' !== $token && ( hash_equals( self::token( $source, $lang ), $token ) || hash_equals( self::token( $source, $lang, 1 ), $token ) );
		}

		/**
		 * The address the per-visitor limit counts: an IPv4 address as it is, an IPv6 one by its
		 * /64 network (one connection gets a whole /64, so its addresses are one visitor).
		 *
		 * @param string $ip Address.
		 * @return string
		 */
		public static function ip_group( $ip ) {
			if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) || ! function_exists( 'inet_pton' ) ) {
				return $ip;
			}
			$bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Validated above.
			if ( false === $bin || 16 !== strlen( $bin ) ) {
				return $ip;
			}
			if ( 0 === strpos( $bin, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
				return (string) inet_ntop( substr( $bin, 12 ) ); // IPv4-mapped (::ffff:1.2.3.4).
			}
			return inet_ntop( substr( $bin, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
		}

		/**
		 * Schedule the background event: Action Scheduler when the queue uses it (one row per
		 * action, safe when many visitors arrive at once), else WP-Cron.
		 *
		 * @param array $args { source ID, language code }.
		 * @return bool
		 */
		private static function schedule( array $args ) {
			if ( class_exists( 'Uich_L10n_Queue' ) && Uich_L10n_Queue::scheduler() && function_exists( 'as_has_scheduled_action' ) ) {
				return as_has_scheduled_action( self::HOOK, $args, 'uich-l10n' ) || (bool) as_enqueue_async_action( self::HOOK, $args, 'uich-l10n' );
			}
			return (bool) wp_next_scheduled( self::HOOK, $args ) || true === wp_schedule_single_event( time(), self::HOOK, $args, true );
		}

		/**
		 * Take one slot of an hourly counter, atomically: the counter row is created with INSERT
		 * IGNORE (never reset), then one conditional UPDATE, so visitors arriving at the same moment
		 * cannot pass the cap. The site counter of a new hour clears the counters of the hours before
		 * (the site and visitors rows, and the per-visitor rows of earlier versions).
		 *
		 * @param string $name  Option name (`uich_l10n_od_h_{YmdH}`: the site counter).
		 * @param int    $cap   Slots per hour.
		 * @param bool   $sweep Clear older hours' counters when this one is new.
		 * @return bool
		 */
		private static function take_slot( $name, $cap, $sweep ) {
			global $wpdb;
			if ( $cap <= 0 ) {
				return false;
			}
			// Create the counter only if no request did (INSERT IGNORE): add_option() would skip its
			// own existence check for a name another read put in `notoptions` and upsert '0' over a
			// count a concurrent request already made.
			$created = 1 === (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, '0', %s )",
					$name,
					function_exists( 'wp_determine_option_autoload_value' ) ? 'off' : 'no'
				)
			);
			$none    = wp_cache_get( 'notoptions', 'options' );
			if ( is_array( $none ) && isset( $none[ $name ] ) ) {
				unset( $none[ $name ] );
				wp_cache_set( 'notoptions', $none, 'options' );
			}
			if ( $created && $sweep ) {
				self::clear_before( substr( $name, strlen( 'uich_l10n_od_h_' ) ) );
			}
			$taken = (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_value = option_value + 1 WHERE option_name = %s AND option_value + 0 < %d",
					$name,
					(int) $cap
				)
			);
			wp_cache_delete( $name, 'options' );
			return 1 === $taken;
		}

		/**
		 * The hourly event (SWEEP): clear the counters of the hours before this one.
		 *
		 * @return void
		 */
		public static function sweep() {
			self::clear_before( gmdate( 'YmdH' ) );
		}

		/**
		 * Delete the site and visitors counters of every hour but $hour (the per-visitor rows of
		 * earlier versions too), and the expired claims.
		 *
		 * @param string $hour Hour to keep, `YmdH` (UTC).
		 * @return void
		 */
		private static function clear_before( $hour ) {
			global $wpdb;
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE ( option_name LIKE %s OR option_name LIKE %s ) AND option_name NOT LIKE %s AND option_name NOT LIKE %s",
					$wpdb->esc_like( 'uich_l10n_od_h_' ) . '%',
					$wpdb->esc_like( 'uich_l10n_od_i_' ) . '%',
					$wpdb->esc_like( 'uich_l10n_od_h_' . $hour ),
					$wpdb->esc_like( 'uich_l10n_od_i_' . $hour )
				)
			);
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value + 0 <= %d", $wpdb->esc_like( 'uich_l10n_od_c_' ) . '%', time() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Expired claims.
		}

		/**
		 * Give a slot back (the request was not scheduled after all).
		 *
		 * @param string $name Option name.
		 * @return void
		 */
		private static function release_slot( $name ) {
			global $wpdb;
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = option_value - 1 WHERE option_name = %s AND option_value + 0 > 0", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			wp_cache_delete( $name, 'options' );
		}

		/**
		 * The background event: translate one page in one language (as no user, like the queue).
		 *
		 * @param int    $source Source post ID.
		 * @param string $lang   Language code.
		 * @return void
		 */
		public static function handle( $source, $lang ) {
			// Background work, as no user, whoever's request Action Scheduler's async runner or
			// WP-Cron runs in: a job queued here never depends on that person.
			Uich_L10n_Core::background_begin();
			try {
				Uich_L10n_Pipeline::as_system(
					function () use ( $source, $lang ) {
						self::handle_now( $source, $lang );
					}
				);
			} finally {
				Uich_L10n_Core::background_end();
			}
		}

		/**
		 * Body of handle(), run as no user.
		 *
		 * @param int    $source Source post ID.
		 * @param string $lang   Language code.
		 * @return void
		 */
		private static function handle_now( $source, $lang ) {
			if ( ! self::on() ) {
				return; // Switched off after the event was queued: it ends here, nothing is translated.
			}
			$post = get_post( (int) $source );
			$lang = (string) $lang;
			if ( ! self::open_source( $post ) || ! class_exists( 'Uich_L10n_Admin_Objects' ) ) {
				self::give_up( (int) $source, $lang ); // Unpublished, excluded or locked meanwhile: nothing will arrive.
				return;
			}
			$mode = Uich_L10n_Languages::mode_for_post( $post );
			if ( ! Uich_L10n_Languages::language( $lang ) ) {
				self::give_up( (int) $post->ID, $lang ); // Nothing will arrive.
				return;
			}
			if ( self::held( (int) $post->ID, $lang ) ) {
				self::give_up( (int) $post->ID, $lang ); // Taken off in the language after the ask.
				return;
			}
			if ( 'done' === self::state( $post->ID, $lang ) ) {
				return; // Translated meanwhile: the open request answers `done` to the waiting page.
			}
			if ( self::failed_for_good( (int) $post->ID, $lang ) ) {
				// Its last job failed for good (no retry is coming): another visit would pay for the
				// same failure every few minutes. Not asked again for an hour; an Editor's retry from
				// the dashboard still runs it.
				self::give_up( (int) $post->ID, $lang );
				set_transient( 'uich_l10n_odfail_' . md5( (int) $post->ID . '|' . $lang ), time(), HOUR_IN_SECONDS );
				return;
			}
			// What an Author or Shop manager changed on a page
			// translated already waits for an Editor, also on a visit (the job skips held units). A
			// page with no translation at all in the language is translated on its first visit: its
			// held units in that language, and only there, are approved.
			if ( ! self::has_translation( (int) $post->ID, $lang ) ) {
				Uich_L10n_Units::set_held( 'post', (int) $post->ID, 0, array( $lang ) );
			}
			set_transient( 'uich_l10n_odrun_' . md5( (int) $post->ID . '|' . $lang ), 1, self::limits()['page_minutes'] * MINUTE_IN_SECONDS );
			// Sections without text keys would be keyed first, a write to the original: not on a
			// visitor's behalf.
			if ( class_exists( 'Uich_L10n_Pipeline' ) && Uich_L10n_Pipeline::unkeyed_sections( $post->ID ) ) {
				self::give_up( (int) $post->ID, $lang );
				return;
			}
			$queued = Uich_L10n_Admin_Objects::queue_object(
				array(
					'type' => 'post',
					'id'   => (int) $post->ID,
					'mode' => $mode,
				),
				array( $lang )
			);
			if ( is_wp_error( $queued ) ) {
				// Nothing will arrive: stop showing visitors a wait for it, and do not ask again (a
				// new slot each visit) for an hour.
				self::give_up( (int) $post->ID, $lang );
				set_transient( 'uich_l10n_odfail_' . md5( (int) $post->ID . '|' . $lang ), time(), HOUR_IN_SECONDS );
			}
		}

		/**
		 * Whether a page has any translated text in a language yet.
		 *
		 * @param int    $source Source post ID.
		 * @param string $lang   Language code.
		 * @return bool
		 */
		private static function has_translation( $source, $lang ) {
			if ( ! class_exists( 'Uich_L10n_Admin_Objects' ) ) {
				return false;
			}
			$cov = Uich_L10n_Admin_Objects::coverage_by_object( 'post', array( (int) $source ) );
			return self::visible( isset( $cov[ (int) $source ][ (string) $lang ] ) ? (array) $cov[ (int) $source ][ (string) $lang ] : array() );
		}

		/**
		 * The background event gives up on a page and language: the waiting state and the claim
		 * go, so page-status answers "missing" and the waiting page stops.
		 *
		 * @param int    $source Source post ID.
		 * @param string $lang   Language code.
		 * @return void
		 */
		private static function give_up( $source, $lang ) {
			delete_transient( 'uich_l10n_od_' . md5( (int) $source . '|' . $lang ) );
			self::unclaim( (int) $source, (string) $lang );
		}

		/**
		 * Whether a page's translation in a language failed for good (Uich_L10n_Queue::failed()).
		 *
		 * @param int    $source Source post ID.
		 * @param string $lang   Language code.
		 * @return bool
		 */
		private static function failed_for_good( $source, $lang ) {
			if ( ! class_exists( 'Uich_L10n_Queue' ) ) {
				return false;
			}
			// The raw list, not Uich_L10n_Queue::failed(): no post caches primed on a visit. The
			// callers have checked the page and the language already.
			$state = get_option( Uich_L10n_Queue::STATE, array() );
			$rows  = is_array( $state ) && ! empty( $state['failed'] ) && is_array( $state['failed'] ) ? $state['failed'] : array();
			foreach ( $rows as $row ) {
				$same = is_array( $row ) && 'post' === ( $row['type'] ?? '' )
					&& (int) ( $row['id'] ?? 0 ) === (int) $source && (string) ( $row['lang'] ?? '' ) === (string) $lang;
				if ( ! $same ) {
					continue;
				}
				$code = (string) ( $row['code'] ?? '' );
				if ( in_array( $code, Uich_L10n_Queue::NOT_FAILURES, true ) || in_array( $code, self::PASSING_FAILURES, true ) ) {
					return false;
				}
				$at = $row['at'] ?? 0;
				$at = is_numeric( $at ) ? (int) $at : (int) strtotime( (string) $at . ' UTC' );
				if ( $at <= 0 || self::modified_at( $source ) > $at ) {
					return false; // No readable time, or changed after the failure: the next run may go through.
				}
				// Retries used up on an error that is not permanent: blocked for a while, not for good.
				return in_array( $code, Uich_L10n_Queue::PERMANENT, true ) || time() - $at < self::RETRY_AFTER;
			}
			return false;
		}

		/**
		 * When a page was last changed (Unix time, 0 when unknown).
		 *
		 * @param int $source Source post ID.
		 * @return int
		 */
		private static function modified_at( $source ) {
			$post = get_post( (int) $source );
			if ( ! $post instanceof WP_Post || '' === (string) $post->post_modified_gmt || '0000-00-00 00:00:00' === $post->post_modified_gmt ) {
				return 0;
			}
			return (int) strtotime( $post->post_modified_gmt . ' UTC' );
		}

		/**
		 * `/l10n/page-status`: GET reads the translation state of a published page (read-only);
		 * POST is a browser's ask for it (ask_route()). Public, registered only with the setting on.
		 *
		 * @return void
		 */
		public static function register_route() {
			add_filter( 'rest_post_dispatch', array( __CLASS__, 'no_store' ), 10, 3 );
			$args = array(
				'id'   => array(
					'type'     => 'integer',
					'minimum'  => 1,
					'required' => true,
				),
				'lang' => array(
					'type'     => 'string',
					'pattern'  => '^[a-z]{2,3}(-[a-z0-9]+)*$',
					'required' => true,
				),
			);
			register_rest_route(
				'uichemy/v1',
				self::ROUTE,
				array(
					array(
						'methods'             => 'GET',
						'callback'            => array( __CLASS__, 'route' ),
						'permission_callback' => '__return_true',
						'args'                => $args,
					),
					array(
						'methods'             => 'POST',
						'callback'            => array( __CLASS__, 'ask_route' ),
						'permission_callback' => '__return_true', // Visitors ask; the page's token, the bot check and the hourly limits in visit() bound it.
						'args'                => $args + array(
							'token' => array(
								'type'      => 'string',
								'maxLength' => 64,
								'default'   => '',
							),
						),
					),
				)
			);
		}

		/**
		 * A published page and secondary language from a route request, or null.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_Post|null
		 */
		private static function route_post( WP_REST_Request $request ) {
			$post = get_post( (int) $request['id'] );
			// Pages a visitor can open only (not a synced pattern or another type without an address).
			if ( ! self::open_source( $post ) || ! is_post_type_viewable( $post->post_type ) || ! Uich_L10n_Languages::is_secondary( (string) $request['lang'] ) ) {
				return null;
			}
			return $post;
		}

		/**
		 * `POST /l10n/page-status` (on-demand.js): ask for the page's translation (visit()).
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function ask_route( WP_REST_Request $request ) {
			$post = self::route_post( $request );
			if ( ! $post ) {
				return new WP_Error( 'uich_l10n_not_found', __( 'Page not found.', 'uichemy' ), array( 'status' => 404 ) );
			}
			// Only with the token the page printed (print_data()): a script that never loaded the
			// page asks nothing (nothing written or scheduled, as for a crawler).
			$state    = self::token_ok( $post->ID, (string) $request['lang'], (string) $request['token'] ) ? self::visit( $post->ID, (string) $request['lang'] ) : 'missing';
			$response = rest_ensure_response( array( 'state' => $state ) );
			$response->header( 'Cache-Control', 'no-store, max-age=0' );
			return $response;
		}

		/**
		 * The route.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function route( WP_REST_Request $request ) {
			$post = get_post( (int) $request['id'] );
			$lang = (string) $request['lang'];
			// What the post row and the autoloaded settings tell first; the exclusion (post meta) is
			// read only for a page a visitor asked for: a page nobody asked for is `missing` either
			// way, so a poll costs the post and the transient, two queries.
			if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || '' !== (string) $post->post_password || '' === Uich_L10n_Languages::mode_for_post( $post ) || ! is_post_type_viewable( $post->post_type ) || ! Uich_L10n_Languages::is_secondary( $lang ) ) {
				return new WP_Error( 'uich_l10n_not_found', __( 'Page not found.', 'uichemy' ), array( 'status' => 404 ) );
			}
			// Only a page and language a visitor asked for in the last minutes reads its units;
			// any other answers `missing` without a units query. An open request whose event has
			// not queued the units yet is `waiting`.
			$open = (bool) get_transient( 'uich_l10n_od_' . md5( (int) $post->ID . '|' . $lang ) );
			if ( $open && class_exists( 'Uich_L10n_Pipeline' ) && Uich_L10n_Pipeline::excluded( $post->ID ) ) {
				return new WP_Error( 'uich_l10n_not_found', __( 'Page not found.', 'uichemy' ), array( 'status' => 404 ) );
			}
			$state = $open ? self::state( $post->ID, $lang ) : 'missing';
			if ( $open && 'missing' === $state ) {
				$state = 'waiting';
			}
			$response = rest_ensure_response( array( 'state' => $state ) );
			$response->header( 'Cache-Control', 'no-store, max-age=0' );
			return $response;
		}

		/**
		 * `rest_post_dispatch`: every answer of the status route, its 400 and 404 too, is
		 * `no-store`.
		 *
		 * @param WP_HTTP_Response $response Response.
		 * @param WP_REST_Server   $server   Server.
		 * @param WP_REST_Request  $request  Request.
		 * @return WP_HTTP_Response
		 */
		public static function no_store( $response, $server = null, $request = null ) {
			if ( $response instanceof WP_HTTP_Response && $request instanceof WP_REST_Request && '/uichemy/v1' . self::ROUTE === untrailingslashit( (string) $request->get_route() ) ) {
				$response->header( 'Cache-Control', 'no-store, max-age=0' );
			}
			return $response;
		}

		/**
		 * `wp_enqueue_scripts` (21).
		 *
		 * @return void
		 */
		public static function enqueue() {
			if ( ! self::$pending ) {
				return;
			}
			list( $url, $ver ) = Uich_L10n_Core::asset( 'on-demand.js' );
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
		}

		/**
		 * `wp_footer` (5): the waiting page's data.
		 *
		 * @return void
		 */
		public static function print_data() {
			if ( ! self::$pending ) {
				return;
			}
			$entry = Uich_L10n_Languages::language( self::$pending['lang'], false );
			$parts = explode( '_', $entry && ! empty( $entry['locale'] ) ? (string) $entry['locale'] : 'en' );
			$code  = strtolower( $parts[0] );
			$text  = isset( self::TEXT[ $code ] ) ? self::TEXT[ $code ] : self::TEXT['en'];
			/**
			 * Filters the "Translating this page…" message.
			 *
			 * @param string $text Message.
			 * @param string $lang Language code.
			 */
			$text = (string) apply_filters( 'uichemy/l10n/on_demand_text', $text, (string) self::$pending['lang'] );
			$data = array(
				'id'    => (int) self::$pending['id'],
				'lang'  => (string) self::$pending['lang'],
				'rest'  => esc_url_raw( rest_url( 'uichemy/v1' . self::ROUTE ) ),
				'token' => self::token( (int) self::$pending['id'], (string) self::$pending['lang'] ),
				'text'  => $text,
				'bots'  => Uich_L10n_Soft_Switch::BOTS,
			);
			$json = wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			if ( is_string( $json ) ) {
				echo '<script type="application/json" id="uich-l10n-pending">' . $json . '</script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON with <, >, & escaped.
			}
		}

		/**
		 * Test seam.
		 *
		 * @return void
		 */
		public static function reset() {
			self::$pending = null;
		}
	}
}
