<?php
/**
 * UiChemy Multilingual: site-level admin operations.
 *
 * Settings (with the language list, its locale choices, disable and delete),
 * status (engine, coverage, queue, pages shown per language), the glossary, "Translate site" in
 * batches, and the object lists the dashboard editor picks from. Shared by
 * REST and Abilities; every caller has already checked manage_options.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Admin_Service' ) ) {

	/**
	 * Site-level operations.
	 */
	class Uich_L10n_Admin_Service {

		/**
		 * The glossary option (not autoloaded).
		 */
		const GLOSSARY = 'uich_l10n_glossary';

		/**
		 * At most this many glossary rows.
		 */
		const GLOSSARY_MAX = 500;

		/**
		 * Objects per "Translate site" request.
		 */
		const BATCH = 20;

		/**
		 * Objects per list page.
		 */
		const PAGE = 50;

		/**
		 * The last "Translate site" run (not autoloaded): when, how many pages
		 * were prepared, which could not be.
		 */
		const LAST_RUN = 'uich_l10n_last_site_run';

		/**
		 * At most this many unprepared pages are remembered for the screen.
		 */
		const UNPREPARED_MAX = 50;

		/**
		 * Languages written right to left that WordPress.org lists but the
		 * locale table may not name yet (Moroccan Arabic, South Azerbaijani,
		 * Hazaragi, Saraiki).
		 */
		const RTL_EXTRA = array( 'ary', 'azb', 'haz', 'skr' );

		/**
		 * Settings and the choices the screen needs.
		 *
		 * @param bool $remote Ask WordPress.org for its language list when no copy is cached.
		 * @return array
		 */
		public static function settings( $remote = true ) {
			$settings  = Uich_L10n_Languages::settings();
			$site_name = '';
			unset( $settings['schema'] );
			$settings['languages'] = array_values( Uich_L10n_Languages::secondary( false ) );

			return array(
				'settings'         => $settings,
				'default'          => Uich_L10n_Languages::default_language(),
				'flag'             => Uich_L10n_Core::flag(),
				'active'           => Uich_L10n_Core::active(),
				'reason'           => Uich_L10n_Core::reason(),
				// Another translation plugin (WPML, Polylang, TranslatePress, Weglot…) keeps the
				// module off: Uich_L10n_Core::conflict(). The screen names it (conflict_name).
				'conflict'         => Uich_L10n_Core::conflict(),
				'conflict_name'    => Uich_L10n_Core::conflict_name( Uich_L10n_Core::conflict() ),
				// Settings that keep a language from working (site language added again, a network
				// site at a language's address): Uich_L10n_Languages::setup_warnings().
				'warnings'         => Uich_L10n_Languages::setup_warnings(),
				'locked'           => defined( 'UICHEMY_L10N' ),
				'pseudo'           => defined( 'UICHEMY_L10N_PSEUDO' ) && true === UICHEMY_L10N_PSEUDO,
				'locales'          => self::locales( $site_name, $remote ),
				'site_name'        => $site_name,
				'post_types'       => self::post_type_choices(),
				'taxonomies'       => self::taxonomy_choices(),
				'rtl'              => self::rtl_languages(),
				'packs'            => class_exists( 'Uich_L10n_Language_Packs' ) ? (object) Uich_L10n_Language_Packs::listed() : (object) array(),
				'packs_can'        => class_exists( 'Uich_L10n_Language_Packs' ) && Uich_L10n_Language_Packs::allowed() && Uich_L10n_Language_Packs::can_install(),
				'setup_done'       => self::setup_done(),
				'on_demand_limits' => self::on_demand_limits(),
				// AI translation (and translating again) needs UiChemy Pro; translating by hand does not.
				'ai_pro'           => ! self::needs_pro(),
				// Whether UiChemy Pro is on, whatever engine is chosen: the test engine runs without
				// Pro, but the AI engines it can be switched to still need it (their "Pro" marks).
				'pro'              => Uich_L10n_Core::ai_pro(),
				'upgrade'          => function_exists( 'uichemy_upgrade_url' ) ? (string) uichemy_upgrade_url( 'multilingual' ) : '',
			);
		}

		/**
		 * Whether AI translation is locked behind UiChemy Pro here: the engine refuses with
		 * uich_l10n_ai_pro (the test engine and a site with Pro are not).
		 *
		 * @return bool
		 */
		public static function needs_pro() {
			$engine = self::engine();
			return isset( $engine['error']['code'] ) && 'uich_l10n_ai_pro' === $engine['error']['code'];
		}

		/**
		 * The refusal for "translate again" without Pro: nothing would ever translate the texts,
		 * so the run would wait for good.
		 *
		 * @return WP_Error
		 */
		public static function pro_error() {
			return new WP_Error( 'uich_l10n_ai_pro', __( 'AI translation is part of UiChemy Pro; without it, you translate texts by hand.', 'uichemy' ), array( 'status' => 403 ) );
		}

		/**
		 * Language codes written right to left (the part of a locale before "_").
		 *
		 * @return string[]
		 */
		public static function rtl_languages() {
			return array_values( array_unique( array_merge( Uich_L10n_Languages::RTL, self::RTL_EXTRA ) ) );
		}

		/**
		 * Whether a locale is written right to left.
		 *
		 * @param string $locale WordPress locale.
		 * @return bool
		 */
		public static function is_rtl( $locale ) {
			$parts = explode( '_', strtolower( (string) $locale ) );
			return in_array( $parts[0], self::rtl_languages(), true );
		}

		/**
		 * Transient set when WordPress.org's language list could not be read: no
		 * new attempt for an hour (core caches only a successful answer).
		 */
		const TRANSLATIONS_FAILED = 'uich_l10n_translations_failed';

		/**
		 * WordPress.org's language list: core's cached copy, else one request
		 * (only when $remote), at most once an hour while it fails (offline,
		 * every settings read used to call translations_api() and log a warning).
		 *
		 * @param bool $remote Ask WordPress.org when nothing is cached.
		 * @return array
		 */
		public static function available_translations( $remote = true ) {
			$list = get_site_transient( 'available_translations' );
			if ( is_array( $list ) && $list ) {
				return $list;
			}
			if ( ! $remote || get_transient( self::TRANSLATIONS_FAILED ) ) {
				return array();
			}
			if ( ! function_exists( 'wp_get_available_translations' ) ) {
				require_once ABSPATH . 'wp-admin/includes/translation-install.php';
			}
			$list = function_exists( 'wp_get_available_translations' ) ? wp_get_available_translations() : array();
			if ( ! is_array( $list ) || ! $list ) {
				set_transient( self::TRANSLATIONS_FAILED, 1, HOUR_IN_SECONDS );
				return array();
			}
			return $list;
		}

		/**
		 * The limits "Translate on first visit" applies (filterable), for its help text. The
		 * class is the front lane's; it is loaded here when the module does not run (no hooks).
		 *
		 * @return array { page_minutes, per_ip_hour, site_hour }
		 */
		private static function on_demand_limits() {
			if ( ! class_exists( 'Uich_L10n_On_Demand' ) ) {
				require_once dirname( __DIR__ ) . '/front/class-uich-l10n-on-demand.php';
			}
			return Uich_L10n_On_Demand::limits();
		}

		/**
		 * Save settings. A stored language missing from `languages` must be named in
		 * `delete`: removing one deletes its translations (slug units and overrides
		 * included), so it never happens by omission.
		 *
		 * Adding a language translates nothing by itself: the
		 * language is live at once with the original text, and its pages are
		 * translated when someone runs "Translate site" (or saves a page with
		 * automatic translation on), so adding one never spends engine credit
		 * unasked. The payload says so in `added` (codes) for the screen. The
		 * save never asks WordPress.org for its language list (cached copy only).
		 *
		 * @param array $input Partial settings, plus `delete` (codes).
		 * @return array|WP_Error The settings payload, plus `reload` when the switch flipped.
		 */
		public static function save_settings( array $input ) {
			$before = Uich_L10n_Core::flag();
			$was    = Uich_L10n_Languages::secondary( false );
			$stored = array_keys( $was );
			$delete = isset( $input['delete'] ) ? array_values( array_unique( array_map( 'strval', (array) $input['delete'] ) ) ) : array();

			$allowed = array( 'enabled', 'languages', 'post_types', 'taxonomies_off', 'auto', 'engine', 'ai_model', 'brand', 'default', 'switcher', 'exclude', 'safety', 'on_demand', 'media', 'site_text' );
			$next    = array_intersect_key( $input, array_flip( $allowed ) );
			if ( isset( $next['default'] ) ) {
				$next['default'] = is_array( $next['default'] ) && isset( $next['default']['name'] ) ? array( 'name' => (string) $next['default']['name'] ) : array();
			}
			if ( isset( $next['engine'] ) && 'pseudo' === $next['engine'] && ! ( defined( 'UICHEMY_L10N_PSEUDO' ) && true === UICHEMY_L10N_PSEUDO ) ) {
				return Uich_L10n_Admin_Objects::error( 'uich_l10n_engine', __( 'The test engine is only for development sites.', 'uichemy' ), 400 );
			}

			if ( isset( $next['languages'] ) ) {
				if ( ! is_array( $next['languages'] ) ) {
					return Uich_L10n_Admin_Objects::error( 'uich_l10n_language', __( 'Invalid language.', 'uichemy' ), 400 );
				}
				$sent = array();
				foreach ( $next['languages'] as $lang ) {
					if ( is_array( $lang ) && ! empty( $lang['code'] ) ) {
						$sent[] = strtolower( (string) $lang['code'] );
					}
				}
				if ( array_intersect( $sent, $delete ) ) {
					return Uich_L10n_Admin_Objects::error( 'uich_l10n_delete', __( 'A language cannot be kept and deleted at once.', 'uichemy' ), 400 );
				}
				$missing = array_diff( $stored, $sent, $delete );
				if ( $missing ) {
					return Uich_L10n_Admin_Objects::error( 'uich_l10n_language_missing', __( 'A language is missing from the list. To remove it, delete it.', 'uichemy' ), 400, array( 'codes' => array_values( $missing ) ) );
				}
				$next['languages'] = array_values( $next['languages'] );
			} elseif ( $delete ) {
				$keep = array();
				foreach ( Uich_L10n_Languages::secondary( false ) as $code => $lang ) {
					if ( ! in_array( $code, $delete, true ) ) {
						$keep[] = $lang;
					}
				}
				$next['languages'] = $keep;
			}

			if ( defined( 'UICHEMY_L10N' ) ) {
				unset( $next['enabled'] );
			}
			// The default language's name for visitors (switcher): the site
			// language's own name, set once, unless the caller names it.
			$stored_default = Uich_L10n_Languages::get( 'default' );
			if ( empty( $next['default']['name'] ) && empty( $stored_default['name'] ) ) {
				$next['default'] = array( 'name' => self::site_language_name() );
			}

			$saved = Uich_L10n_Languages::save( $next );
			if ( is_wp_error( $saved ) ) {
				$saved->add_data( array_merge( (array) $saved->get_error_data(), array( 'status' => 400 ) ) );
				return $saved;
			}

			// A language added now gets WordPress's own words too (its language packs).
			if ( class_exists( 'Uich_L10n_Language_Packs' ) ) {
				$now = Uich_L10n_Languages::secondary( false );
				foreach ( $now as $code => $lang ) {
					if ( ! in_array( $code, $stored, true ) && ! empty( $lang['locale'] ) ) {
						Uich_L10n_Language_Packs::queue( (string) $lang['locale'] );
					}
				}
				// A language deleted (or given another locale) before its packs were installed: its
				// waiting install is cancelled, unless a language still listed uses that locale.
				$kept = array_filter( array_map( 'strval', array_column( $now, 'locale' ) ) );
				foreach ( $was as $lang ) {
					$old = isset( $lang['locale'] ) ? (string) $lang['locale'] : '';
					if ( '' !== $old && ! in_array( $old, $kept, true ) ) {
						Uich_L10n_Language_Packs::unqueue( $old );
					}
				}
			}

			$removed = array_values( array_intersect( $stored, $delete ) );
			if ( $removed && Uich_L10n_Schema::ready() ) {
				foreach ( $removed as $code ) {
					Uich_L10n_Units::delete_lang( $code );
				}
			}
			if ( $removed && class_exists( 'Uich_L10n_Glossary' ) ) {
				foreach ( $removed as $code ) {
					Uich_L10n_Glossary::delete_lang( $code ); // Its words go with it.
				}
			}

			// Enabling installs the tables now, so the next request starts the module.
			if ( Uich_L10n_Core::flag() && '' === Uich_L10n_Core::conflict() ) {
				Uich_L10n_Schema::maybe_upgrade();
			}
			// Switched off now: Yoast's rows stored with a language address go at once;
			// the next admin request finishes a large index (Uich_L10n_Core::seo_rows()).
			if ( $before && ! Uich_L10n_Core::flag() ) {
				$removed = Uich_L10n_Core::reset_seo_rows();
				if ( $removed >= 0 && ( ! class_exists( 'Uich_L10n_Compat_Seo' ) || $removed < Uich_L10n_Compat_Seo::YOAST_ROWS_MAX ) ) {
					update_option( Uich_L10n_Core::SEO_ROWS, 'off', true );
				} else {
					update_option( Uich_L10n_Core::SEO_ROWS, 'on', true ); // seo_rows() goes on.
				}
			}

			$out            = self::settings( false );
			$out['added']   = array_values( array_diff( array_keys( Uich_L10n_Languages::secondary( false ) ), $stored ) );
			$out['reload']  = Uich_L10n_Core::flag() !== $before;
			$out['removed'] = $removed;
			return $out;
		}

		/**
		 * Module status.
		 *
		 * Counts leave out units of content that no longer exists (they are not
		 * "waiting"; `wp uichemy l10n audit --fix` removes them).
		 *
		 * @return array
		 */
		public static function status() {
			$ready    = Uich_L10n_Schema::ready();
			$coverage = $ready ? self::live_coverage() : array();
			$shown    = $ready ? self::pages_shown() : array();
			$langs    = array();
			$progress = array();
			$waiting  = 0;

			foreach ( Uich_L10n_Languages::all( false ) as $code => $lang ) {
				$langs[] = $lang;
				if ( ! empty( $lang['default'] ) ) {
					continue;
				}
				$states            = isset( $coverage[ $code ] ) ? $coverage[ $code ] : array();
				$total             = array_sum( $states );
				$pending           = ( isset( $states['pending'] ) ? $states['pending'] : 0 ) + ( isset( $states['stale'] ) ? $states['stale'] : 0 );
				$waiting          += $pending;
				$progress[ $code ] = array(
					'total'   => $total,
					'done'    => $total - $pending,
					'pending' => $pending,
					'review'  => isset( $states['review'] ) ? $states['review'] : 0,
					'pages'   => isset( $shown[ $code ] ) ? $shown[ $code ] : 0,
				);
			}

			$jobs = null;
			$last = null;
			if ( $ready && class_exists( 'Uich_L10n_Queue' ) ) {
				$jobs = method_exists( 'Uich_L10n_Queue', 'jobs_count' ) ? (int) Uich_L10n_Queue::jobs_count() : null;
				$err  = method_exists( 'Uich_L10n_Queue', 'last_error' ) ? Uich_L10n_Queue::last_error() : null;
				$last = is_array( $err ) ? self::describe_error( $err ) : null;
			}

			return array(
				'active'     => Uich_L10n_Core::active(),
				'reason'     => Uich_L10n_Core::reason(),
				'flag'       => Uich_L10n_Core::flag(),
				'engine'     => self::engine(),
				'languages'  => $langs,
				'coverage'   => (object) $coverage,
				'progress'   => (object) $progress,
				'queue'      => $waiting,
				'jobs'       => $jobs,
				'last_error' => $last,
				'paused'     => self::paused( $last ),
				'failed'     => self::failed_view(),
				'waiting'    => $waiting,
				'pages'      => (object) $shown,
				// Texts of excluded pages, left out of every count above: { lang: { units, pages } }.
				'excluded'   => (object) ( $ready && is_callable( array( 'Uich_L10n_Queue', 'excluded_waiting' ) ) ? Uich_L10n_Queue::excluded_waiting() : array() ),
				'last_run'   => self::last_run(),
				'warnings'   => Uich_L10n_Languages::setup_warnings(),
			);
		}

		/**
		 * The AI connection errors that stop every translation, not one object.
		 */
		const PAUSING = array( 'uich_l10n_ai_not_approved', 'uich_l10n_ai_quota', 'uich_l10n_ai_auth', 'uich_l10n_ai_no_model', 'uich_l10n_ai_no_provider', 'prompt_client_error', 'prompt_invalid_argument', 'prompt_prevented' );

		/**
		 * When the last run failed because of the AI connection (quota, rejected
		 * key, no model), translating is paused for the whole site: the status
		 * screen must not say "ready". Cleared by the next run without an error.
		 *
		 * @param array|null $last describe_error() of the last error.
		 * @return array|null { code, reason, detail, at }
		 */
		public static function paused( $last ) {
			if ( ! is_array( $last ) || ! in_array( (string) $last['code'], self::PAUSING, true ) ) {
				return null;
			}
			$detail = '';
			if ( 'uich_l10n_ai_not_approved' === (string) $last['code'] ) {
				$detail = (string) $last['message'];
			} elseif ( class_exists( 'Uich_L10n_Engine_Core' ) && ! in_array( (string) $last['code'], array( 'uich_l10n_ai_quota', 'uich_l10n_ai_auth', 'uich_l10n_ai_no_model' ), true ) ) {
				$detail = Uich_L10n_Engine_Core::provider_words( (string) $last['message'] );
			} elseif ( in_array( (string) $last['code'], array( 'uich_l10n_ai_quota', 'uich_l10n_ai_auth' ), true ) ) {
				$parts  = explode( ': ', (string) $last['message'], 2 );
				$detail = isset( $parts[1] ) ? $parts[1] : '';
			}
			return array(
				'code'    => (string) $last['code'],
				'reason'  => (string) $last['reason'],
				'detail'  => $detail,
				'at'      => $last['at'],
				'approve' => 'uich_l10n_ai_not_approved' === (string) $last['code'] ? admin_url( 'tools.php?page=ai-connector-approval' ) : '',
			);
		}

		/**
		 * Published pages shown in each language (live: their title is
		 * translated there, unless a person set the language on or off for the
		 * page, Uich_L10n_Overlay_Posts::live()): code => n. One query, plus
		 * the autoloaded live option.
		 *
		 * @return array<string,int>
		 */
		private static function pages_shown() {
			global $wpdb;
			$types = Uich_L10n_Languages::post_types();
			$codes = array_keys( Uich_L10n_Languages::secondary( false ) );
			if ( ! $types || ! $codes ) {
				return array();
			}
			$units = Uich_L10n_Schema::units_table();
			$in_t  = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			$in_s  = implode( ',', array_fill( 0, count( Uich_L10n_Units::VISIBLE ), '%s' ) );
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT u.object_id, u.lang FROM {$units} u INNER JOIN {$wpdb->posts} p ON p.ID = u.object_id WHERE u.object_type = 'post' AND u.ukey = 'f:post_title' AND u.value <> '' AND u.state IN ({$in_s}) AND p.post_status = 'publish' AND p.post_type IN ({$in_t})", array_merge( Uich_L10n_Units::VISIBLE, $types ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$on    = array();
			foreach ( (array) $rows as $row ) {
				$on[ (string) $row['lang'] ][ (int) $row['object_id'] ] = true;
			}
			$option = class_exists( 'Uich_L10n_Overlay_Posts' ) ? get_option( Uich_L10n_Overlay_Posts::OPTION_LIVE, array() ) : array();
			foreach ( is_array( $option ) ? $option : array() as $id => $langs ) {
				foreach ( is_array( $langs ) ? $langs : array() as $code => $live ) {
					if ( ! $live ) {
						unset( $on[ (string) $code ][ (int) $id ] );
					} elseif ( 'publish' === get_post_status( (int) $id ) && in_array( get_post_type( (int) $id ), $types, true ) ) {
						$on[ (string) $code ][ (int) $id ] = true;
					}
				}
			}
			$out = array();
			foreach ( $codes as $code ) {
				$out[ $code ] = isset( $on[ $code ] ) ? count( $on[ $code ] ) : 0;
			}
			return $out;
		}

		/**
		 * Unit counts per language and state, for objects that still exist
		 * (posts and terms that were deleted, and posts in the trash, are left
		 * out: they are never translated, so they are not "waiting"; restoring a
		 * post from the trash counts it again; pages that are not translated are
		 * left out too; site texts always count).
		 *
		 * @return array<string,array<string,int>>
		 */
		private static function live_coverage() {
			global $wpdb;
			// One count for every output: the dashboard, MCP get-status and `wp uichemy l10n status`
			// all read Uich_L10n_Queue::coverage() (trashed, deleted and excluded content left out).
			if ( class_exists( 'Uich_L10n_Queue' ) && is_callable( array( 'Uich_L10n_Queue', 'coverage' ) ) ) {
				return Uich_L10n_Queue::coverage();
			}
			$units = Uich_L10n_Schema::units_table();
			$where = "( u.object_type NOT IN ('post','term') OR ( p.ID IS NOT NULL AND p.post_status NOT IN ('trash','auto-draft') ) OR t.term_id IS NOT NULL )";
			// Pages set to "Don't translate" (flag or address rule) never wait and are not counted.
			list( $where, $params ) = is_callable( array( 'Uich_L10n_Units', 'included' ) ) ? Uich_L10n_Units::included( array( $where, array() ), array(), 'u.' ) : array( $where, array() );
			// Post types switched off under Settings are not translated, so their texts do not wait.
			$off = self::off_post_types();
			if ( $off ) {
				$where .= " AND NOT ( u.object_type = 'post' AND p.post_type IN (" . implode( ',', array_fill( 0, count( $off ), '%s' ) ) . ') )';
				$params = array_merge( $params, $off );
			}
			if ( ! Uich_L10n_Languages::site_text() ) {
				$where .= " AND u.object_type <> 'option'"; // Site text is switched off.
			}
			$sql  = "SELECT u.lang, u.state, COUNT(*) AS n FROM {$units} u
				LEFT JOIN {$wpdb->posts} p ON u.object_type = 'post' AND p.ID = u.object_id
				LEFT JOIN {$wpdb->terms} t ON u.object_type = 'term' AND t.term_id = u.object_id
				WHERE {$where}
				GROUP BY u.lang, u.state";
			$rows = $wpdb->get_results( $params ? $wpdb->prepare( $sql, $params ) : $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Table names and placeholders only.
			$out  = array();
			foreach ( (array) $rows as $row ) {
				$out[ (string) $row['lang'] ][ (string) $row['state'] ] = (int) $row['n'];
			}
			return $out;
		}

		/**
		 * The queue's last error, with a reason in plain words and what it was
		 * working on.
		 *
		 * @param array $err { code, message, type, id, lang, at }.
		 * @return array { code, message, reason, title, language, at }
		 */
		public static function describe_error( array $err ) {
			$code    = isset( $err['code'] ) ? (string) $err['code'] : '';
			$message = isset( $err['message'] ) ? (string) $err['message'] : '';
			$title   = '';
			if ( ! empty( $err['type'] ) && isset( $err['id'] ) ) {
				$title = Uich_L10n_Admin_Objects::title( (string) $err['type'], (int) $err['id'] );
			}
			$lang = ! empty( $err['lang'] ) ? Uich_L10n_Languages::language( (string) $err['lang'], false ) : null;
			// The queue stores the time in UTC ("Y-m-d H:i:s").
			$time = ! empty( $err['at'] ) ? strtotime( (string) $err['at'] . ' UTC' ) : false;
			$at   = $time ? gmdate( 'c', $time ) : null;
			return array(
				'code'     => $code,
				'message'  => $message,
				'reason'   => self::plain_reason( $code, $message ),
				'title'    => (string) $title,
				'language' => is_array( $lang ) && isset( $lang['name'] ) ? (string) $lang['name'] : '',
				'at'       => $at,
			);
		}

		/**
		 * The objects whose translation failed for good: { count, items } (the
		 * newest 20, each as describe_error() plus type, id and lang).
		 *
		 * @return array
		 */
		public static function failed_view() {
			$rows  = class_exists( 'Uich_L10n_Queue' ) && method_exists( 'Uich_L10n_Queue', 'failed' ) ? Uich_L10n_Queue::failed() : array();
			$items = array();
			foreach ( array_slice( array_reverse( $rows ), 0, 20 ) as $row ) {
				$items[] = array_merge(
					self::describe_error( $row ),
					array(
						'reason' => self::failed_reason( (string) $row['code'], (string) $row['message'] ),
						'type'   => (string) $row['type'],
						'id'     => (int) $row['id'],
						'lang'   => (string) $row['lang'],
					)
				);
			}
			return array(
				'count' => count( $rows ),
				'items' => $items,
			);
		}

		/**
		 * Why a translation failed for good, in plain words, without naming a
		 * button (each screen offers its own). Errors that are normally retried
		 * say that the retries ran out.
		 *
		 * @param string $code    Error code.
		 * @param string $message The error's own message.
		 * @return string
		 */
		public static function failed_reason( $code, $message = '' ) {
			$map = array(
				'prompt_network_error'       => __( 'The AI engine could not be reached, also not after a few tries.', 'uichemy' ),
				'uich_l10n_bad_response'     => __( 'The AI engine sent back answers UiChemy could not read, also after a few tries.', 'uichemy' ),
				'prompt_token_limit_reached' => __( 'The AI engine stopped before the end of a long answer, also in smaller parts.', 'uichemy' ),
				'prompt_prevented'           => __( 'Another plugin or a site setting blocked the request to the AI engine. Check which plugin limits AI features.', 'uichemy' ),
				'prompt_client_error'        => __( 'The AI engine refused the request. Check the WordPress AI engine under Settings > Connectors first.', 'uichemy' ),
				'prompt_invalid_argument'    => __( 'The AI engine refused the request. Check the WordPress AI engine under Settings > Connectors first.', 'uichemy' ),
			);
			if ( isset( $map[ $code ] ) ) {
				return self::with_provider_words( $code, $map[ $code ], $message );
			}
			return self::plain_reason( $code, $message );
		}

		/**
		 * A refusal reason followed by what the provider itself said, so the
		 * person can tell a used-up quota from a wrong key.
		 *
		 * @param string $code    Error code.
		 * @param string $reason  Plain reason.
		 * @param string $message The error's own message.
		 * @return string
		 */
		private static function with_provider_words( $code, $reason, $message ) {
			if ( '' === trim( (string) $message ) || ! in_array( $code, array( 'prompt_client_error', 'prompt_invalid_argument' ), true ) || ! class_exists( 'Uich_L10n_Engine_Core' ) ) {
				return $reason;
			}
			/* translators: 1: plain reason, 2: the provider's own words */
			return sprintf( __( '%1$s The provider said: %2$s', 'uichemy' ), $reason, Uich_L10n_Engine_Core::provider_words( $message ) );
		}

		/**
		 * What an engine or queue error means for the person, in their words.
		 *
		 * @param string $code    Error code.
		 * @param string $message The error's own message (used when the code is unknown).
		 * @return string
		 */
		public static function plain_reason( $code, $message = '' ) {
			$no_ai = __( 'Nothing can be translated until an AI engine is connected under Settings > Connectors.', 'uichemy' );
			$map   = array(
				'uich_l10n_ai_missing'       => __( 'This WordPress version cannot connect to an AI engine. Update WordPress, or translate by hand.', 'uichemy' ),
				'uich_l10n_ai_unsupported'   => __( 'AI features are turned off on this site, so nothing can be translated. Ask your host or developer to allow them, or translate by hand.', 'uichemy' ),
				'uich_l10n_ai_no_provider'   => $no_ai,
				'uich_l10n_ai_no_model'      => __( 'Your AI engine is set up, but it offered no model that can translate right now. It may be over its quota, its key may have been rejected, or the service may be down. UiChemy tries again in a few minutes; check your account with the AI provider if it keeps happening.', 'uichemy' ),
				'uich_l10n_ai_quota'         => __( 'Your AI engine has used up its quota or rate limit, so translating is paused. It goes on by itself when the limit resets (UiChemy tries again in a few minutes); to go on now, raise the limit with the provider or connect another one under Settings > Connectors, then click Translate site.', 'uichemy' ),
				'uich_l10n_ai_auth'          => __( 'Your AI engine rejected its key, so nothing can be translated. Check or replace the key under Settings > Connectors, then click Translate site.', 'uichemy' ),
				'uich_l10n_ai_not_approved'  => __( 'The AI plugin\'s Connector Approvals blocked the background translation. Approve the plugin named below for your AI engine under Tools > Connector Approvals (or turn that check off), then click Translate site.', 'uichemy' ),
				'prompt_prevented'           => __( 'Another plugin or a site setting blocked the request to the AI engine. Check which plugin limits AI features, then click Translate site again.', 'uichemy' ),
				'prompt_network_error'       => __( 'The AI engine could not be reached. UiChemy tries again in a few minutes.', 'uichemy' ),
				'prompt_client_error'        => __( 'The AI engine refused the request. Check the WordPress AI engine under Settings > Connectors.', 'uichemy' ),
				'prompt_invalid_argument'    => __( 'The AI engine refused the request. Check the WordPress AI engine under Settings > Connectors.', 'uichemy' ),
				'uich_l10n_bad_response'     => __( 'The AI engine sent back an answer UiChemy could not read. UiChemy tries again in a few minutes.', 'uichemy' ),
				'uich_l10n_ai_pro'           => __( 'AI translation is part of UiChemy Pro; without it, you translate texts by hand.', 'uichemy' ),
				'prompt_token_limit_reached' => __( 'The AI engine stopped before the end of a long answer. UiChemy tries again in smaller parts in a few minutes.', 'uichemy' ),
				'uich_l10n_unit_too_long'    => __( 'One text is too long for the AI engine to translate in one answer. Translate it by hand, or split it into shorter texts.', 'uichemy' ),
				'uich_l10n_pseudo_off'       => __( 'The test engine is chosen but is only for development sites. Choose the WordPress AI engine under Multilingual > Settings.', 'uichemy' ),
				'uich_l10n_inactive'         => __( 'Multilingual was switched off while translations were waiting.', 'uichemy' ),
				'uich_l10n_lang'             => __( 'A language was deleted while its translations were waiting.', 'uichemy' ),
				'uich_l10n_no_extractor'     => __( 'This content is no longer set to be translated.', 'uichemy' ),
			);
			if ( isset( $map[ $code ] ) ) {
				return self::with_provider_words( $code, $map[ $code ], $message );
			}
			return '' !== $message ? $message : __( 'Translating stopped with an error. Click Translate site to try again.', 'uichemy' );
		}

		/**
		 * Whether the setup wizard is not needed: it was finished or skipped, or
		 * the site has a language besides its own and the wizard was never opened
		 * (a site set up before the wizard existed gets the Overview, with "Set up
		 * again"). A wizard in progress is not done, even after its first step added
		 * languages.
		 *
		 * @return bool
		 */
		public static function setup_done() {
			if ( ! class_exists( 'Uich_L10n_Usage' ) ) {
				return true;
			}
			$config = Uich_L10n_Usage::config();
			return ! empty( $config['setup'] ) || ( empty( $config['setup_started'] ) && (bool) Uich_L10n_Languages::secondary( false ) );
		}

		/**
		 * The last "Translate site" run, as remembered.
		 *
		 * @return array|null { at, prepared, unprepared: [{id,title,edit,reason}], running }
		 */
		public static function last_run() {
			$run = get_option( self::LAST_RUN, null );
			if ( ! is_array( $run ) ) {
				return null;
			}
			return array(
				'at'         => isset( $run['at'] ) ? (string) $run['at'] : null,
				'prepared'   => isset( $run['prepared'] ) ? (int) $run['prepared'] : 0,
				'unprepared' => isset( $run['unprepared'] ) ? array_values( (array) $run['unprepared'] ) : array(),
				'running'    => ! empty( $run['running'] ),
			);
		}

		/**
		 * Remember one batch of a "Translate site" run. The first batch (offset
		 * 0) starts a new run.
		 *
		 * @param int   $offset Batch offset.
		 * @param array $batch  translate_site() result.
		 * @return void
		 */
		private static function remember_run( $offset, array $batch ) {
			$run = 0 === (int) $offset ? array() : get_option( self::LAST_RUN, array() );
			$run = is_array( $run ) ? $run : array();
			$run = array(
				'at'         => gmdate( 'c' ),
				'prepared'   => ( isset( $run['prepared'] ) ? (int) $run['prepared'] : 0 ) + (int) $batch['prepared'],
				'unprepared' => array_slice( array_merge( isset( $run['unprepared'] ) ? (array) $run['unprepared'] : array(), $batch['unprepared'] ), 0, self::UNPREPARED_MAX ),
				'running'    => null !== $batch['next'],
			);
			if ( false === get_option( self::LAST_RUN, false ) ) {
				add_option( self::LAST_RUN, $run, '', false );
			} else {
				update_option( self::LAST_RUN, $run, false );
			}
		}

		/**
		 * The engine's state, with the link people need when it cannot run.
		 *
		 * @return array { id, available, error: {code,message}|null, connectors }
		 */
		public static function engine() {
			$out = array(
				'id'         => (string) Uich_L10n_Languages::get( 'engine' ),
				'available'  => false,
				'error'      => null,
				'connectors' => admin_url( 'options-connectors.php' ),
			);
			if ( ! Uich_L10n_Core::active() ) {
				$out['error'] = array(
					'code'    => 'uich_l10n_inactive',
					'message' => __( 'Turn on Multilingual to check the translation engine.', 'uichemy' ),
				);
				return $out;
			}
			if ( ! class_exists( 'Uich_L10n_Pipeline' ) || ! is_callable( array( 'Uich_L10n_Pipeline', 'engine' ) ) ) {
				$out['error'] = array(
					'code'    => 'uich_l10n_missing',
					'message' => __( 'The translation engine is not loaded.', 'uichemy' ),
				);
				return $out;
			}
			$engine = Uich_L10n_Pipeline::engine();
			if ( ! $engine instanceof Uich_L10n_Engine ) {
				$out['error'] = array(
					'code'    => 'uich_l10n_missing',
					'message' => __( 'The translation engine is not loaded.', 'uichemy' ),
				);
				return $out;
			}
			$out['id'] = (string) $engine->id();
			$ok        = $engine->available();
			if ( 'core' === $out['id'] ) {
				// The WordPress AI connector's models, for the model choice of Connect AI.
				$out['model']  = (string) Uich_L10n_Languages::get( 'ai_model' );
				$out['models'] = true === $ok && is_callable( array( 'Uich_L10n_Engine_Core', 'models' ) ) ? Uich_L10n_Engine_Core::models() : array();
			}
			if ( true === $ok ) {
				$out['available'] = true;
				return $out;
			}
			$code         = is_wp_error( $ok ) ? $ok->get_error_code() : 'uich_l10n_unavailable';
			$out['error'] = array(
				'code'    => $code,
				'message' => self::plain_reason( $code, is_wp_error( $ok ) ? $ok->get_error_message() : __( 'No AI engine is set up. Add one under Settings > Connectors, or translate by hand.', 'uichemy' ) ),
			);
			if ( 'uich_l10n_ai_pro' === $code && function_exists( 'uichemy_upgrade_url' ) ) {
				$out['upgrade'] = uichemy_upgrade_url( 'multilingual' );
			}
			return $out;
		}

		/**
		 * "Translate site": queue every translatable object, one batch per call.
		 *
		 * @param int   $offset  Position in the object list.
		 * @param array $langs   Language codes, [] for every enabled one.
		 * @param array $kinds   Only these kinds (Translate site picks), [] for every kind.
		 * @param array $objects Only these objects ("post:12", "term:5"), [] for all.
		 * @param bool  $again   "Translate again": the AI's own translations of what is queued are
		 *                       translated again (current style); text a person wrote or approved stays.
		 * @return array|WP_Error { queued, done, total, next|null, skipped, prepared, unprepared, jobs, texts, excluded }
		 */
		public static function translate_site( $offset, array $langs = array(), array $kinds = array(), array $objects = array(), $again = false ) {
			$codes = Uich_L10n_Admin_Objects::langs( $langs, true );
			if ( is_wp_error( $codes ) ) {
				return $codes;
			}
			if ( $again && self::needs_pro() ) {
				return self::pro_error(); // Without Pro nothing would translate them again.
			}
			if ( ! class_exists( 'Uich_L10n_Queue' ) ) {
				return Uich_L10n_Admin_Objects::missing( __( 'The translation queue is not loaded.', 'uichemy' ) );
			}
			$all = self::site_objects();
			if ( $kinds || $objects ) {
				// Only what was picked in Translate site: whole kinds (Doctors, Pages…) and single
				// pages or items ("post:12", "term:5").
				$all = array_values(
					array_filter(
						$all,
						function ( $obj ) use ( $kinds, $objects ) {
							if ( in_array( $obj['type'] . ':' . (int) $obj['id'], $objects, true ) ) {
								return true;
							}
							$kind = self::kind_of( $obj['type'], (int) $obj['id'] )['kind'];
							// Theme and plugin text is queued with the site text.
							return in_array( $kind, $kinds, true ) || ( 'option' === $kind && in_array( 'string', $kinds, true ) );
						}
					)
				);
			}
			$total      = count( $all );
			$offset     = max( 0, (int) $offset );
			if ( 0 === $offset && class_exists( 'Uich_L10n_Relay' ) ) {
				// The Local CLI relay translates only what was picked (all waiting texts when nothing was).
				Uich_L10n_Relay::set_scope(
					$kinds || $objects ? array_map(
						function ( $obj ) {
							return $obj['type'] . ':' . (int) $obj['id'];
						},
						$all
					) : null
				);
			}
			$queued     = 0;
			$skipped    = 0;
			$prepared   = 0;
			$unprepared = array();
			$jobs       = 0;
			$texts      = 0;
			$excluded   = 0;
			foreach ( array_slice( $all, $offset, self::BATCH ) as $obj ) {
				if ( $again ) {
					// Its AI translations wait again (as "Re-translate with new style" marks them).
					foreach ( $codes as $code ) {
						$one = array(
							'lang' => (string) $code,
							'type' => (string) $obj['type'],
							'id'   => (int) $obj['id'],
						);
						Uich_L10n_Units::release_scope( $one );
						Uich_L10n_Units::mark_retranslate( $one );
					}
				}
				$result = Uich_L10n_Admin_Objects::queue_object( $obj, $codes );
				if ( is_wp_error( $result ) ) {
					++$skipped;
					continue;
				}
				$queued   += (int) $result['queued'];
				$prepared += isset( $result['prepared'] ) ? (int) $result['prepared'] : 0;
				$jobs     += isset( $result['jobs'] ) ? (int) $result['jobs'] : 0;
				$texts    += isset( $result['texts'] ) ? (int) $result['texts'] : 0;
				$excluded += ! empty( $result['excluded'] ) ? 1 : 0;
				if ( ! empty( $result['unprepared'] ) ) {
					$unprepared[] = self::unprepared_item( $obj['id'], (string) $result['unprepared'] );
				}
			}
			$done = min( $total, $offset + self::BATCH );
			$out  = array(
				'queued'     => $queued,
				'done'       => $done,
				'total'      => $total,
				'next'       => $done < $total ? $done : null,
				'skipped'    => $skipped,
				'prepared'   => $prepared,
				'unprepared' => $unprepared,
				// What this batch really handed to the queue (MCP reports these).
				'jobs'       => $jobs,
				'texts'      => $texts,
				'excluded'   => $excluded,
			);
			self::remember_run( $offset, $out );
			// A run follows the whole site's waiting texts: picked kinds are followed by Translate site itself.
			if ( ! $kinds && ! $objects && null === $out['next'] && Uich_L10n_Schema::current() && class_exists( 'Uich_L10n_Runs' ) ) {
				// The whole site is queued: follow it as a run (GET /l10n/run).
				$scope = 1 === count( $codes ) && count( Uich_L10n_Languages::secondary() ) > 1 ? array( 'lang' => $codes[0] ) : array();
				$work  = Uich_L10n_Units::chars( $scope );
				if ( $work['units'] > 0 ) {
					Uich_L10n_Runs::start( 'site', $scope, $work['units'] );
				}
			}
			return $out;
		}

		/**
		 * "Scan": read every translatable object and store what waits
		 * (units with their source text), one batch per call, without handing
		 * anything to the background queue. The estimate is made from the result.
		 *
		 * @param int   $offset Position in the object list.
		 * @param array $langs  Language codes, [] for every enabled one.
		 * @return array|WP_Error { done, next|null, total, queued, skipped }
		 */
		public static function scan( $offset, array $langs = array() ) {
			$codes = Uich_L10n_Admin_Objects::langs( $langs, true );
			if ( is_wp_error( $codes ) ) {
				return $codes;
			}
			$all     = self::site_objects();
			$total   = count( $all );
			$offset  = max( 0, (int) $offset );
			$queued  = 0;
			$skipped = 0;
			foreach ( array_slice( $all, $offset, self::BATCH ) as $obj ) {
				if ( 'post' === $obj['type'] && class_exists( 'Uich_L10n_Exclusions' ) && Uich_L10n_Exclusions::post_excluded( $obj['id'] ) ) {
					++$skipped;
					continue;
				}
				$result = Uich_L10n_Admin_Objects::queue_object( $obj, $codes, false );
				if ( is_wp_error( $result ) ) {
					++$skipped;
					continue;
				}
				$queued += (int) $result['queued'];
			}
			$done = min( $total, $offset + self::BATCH );
			return array(
				'done'    => $done,
				'next'    => $done < $total ? $done : null,
				'total'   => $total,
				'queued'  => $queued,
				'skipped' => $skipped,
			);
		}

		/**
		 * A page that could not be fully prepared, as the screen lists it.
		 *
		 * @param int    $id     Post ID.
		 * @param string $reason Why.
		 * @return array { id, title, edit, reason }
		 */
		private static function unprepared_item( $id, $reason ) {
			return array(
				'id'     => (int) $id,
				'title'  => Uich_L10n_Admin_Objects::title( 'post', (int) $id ),
				'edit'   => (string) get_edit_post_link( (int) $id, 'raw' ),
				'reason' => (string) $reason,
			);
		}

		/**
		 * Every translatable source object, in a stable order: posts (per-language
		 * types, then overlay types) by ID, images with an alt text or a caption
		 * by ID, terms by ID, then site texts.
		 *
		 * @return array[] { type, id, mode }
		 */
		public static function source_objects() {
			return self::site_objects(); // The read pass, Uich_L10n_Sync::read_site().
		}

		/**
		 * Every translatable source object (see objects()).
		 *
		 * @return array[] { type, id, mode }
		 */
		private static function site_objects() {
			global $wpdb;
			$out   = array();
			$modes = array();
			foreach ( Uich_L10n_Languages::post_types() as $type ) {
				$modes[ $type ] = 'posts';
			}
			foreach ( Uich_L10n_Languages::overlay_post_types() as $type ) {
				$modes[ $type ] = 'overlay';
			}
			if ( $modes ) {
				$types = array_keys( $modes );
				$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
				$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						// Published, scheduled and private content: a draft is translated when it is saved
						// (with automatic translation on) or published, not by a whole-site run.
						"SELECT ID, post_type FROM {$wpdb->posts} WHERE post_type IN ({$in}) AND post_status IN ('publish','future','private') ORDER BY ID", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$types
					),
					ARRAY_A
				);
				foreach ( (array) $rows as $row ) {
					$out[] = array(
						'type' => 'post',
						'id'   => (int) $row['ID'],
						'mode' => $modes[ $row['post_type'] ],
					);
				}
			}
			foreach ( Uich_L10n_Languages::global_widget_sources() as $template ) {
				$out[] = array(
					'type' => 'post',
					'id'   => $template,
					'mode' => 'posts',
				);
			}
			// Image texts: attachments with an alt text or a caption,
			// when media translation is on (the pipeline's extractor lists them).
			if ( class_exists( 'Uich_L10n_Extract_Media' ) && is_callable( array( 'Uich_L10n_Extract_Media', 'ids' ) ) ) {
				$after = 0;
				for ( $page = 0; $page < 100; $page++ ) {
					$ids = Uich_L10n_Extract_Media::ids( $after, 500 );
					foreach ( $ids as $id ) {
						$out[] = array(
							'type' => 'post',
							'id'   => (int) $id,
							'mode' => 'overlay',
						);
					}
					if ( count( $ids ) < 500 ) {
						break;
					}
					$after = (int) end( $ids );
				}
			}
			$taxes = Uich_L10n_Languages::taxonomies();
			if ( $taxes ) {
				$terms = get_terms(
					array(
						'taxonomy'   => $taxes,
						'hide_empty' => false,
						'fields'     => 'ids',
						'orderby'    => 'term_id',
					)
				);
				foreach ( is_array( $terms ) ? $terms : array() as $term_id ) {
					$out[] = array(
						'type' => 'term',
						'id'   => (int) $term_id,
						'mode' => 'term',
					);
				}
			}
			if ( Uich_L10n_Languages::site_text() ) {
				$out[] = array(
					'type' => 'option',
					'id'   => 0,
					'mode' => 'option',
				);
			}
			return $out;
		}

		/**
		 * The kind of content an object is, for Translate site: `post_type:{type}` (Pages,
		 * Doctors, Templates, menu items…), `tax:{taxonomy}`, `option` (site text) or `string`
		 * (theme and plugin text), with its plural label.
		 *
		 * @param string $type Object type (post, term, option, string).
		 * @param int    $id   Object ID.
		 * @return array { kind, label }
		 */
		public static function kind_of( $type, $id ) {
			if ( 'post' === $type ) {
				$pt  = (string) get_post_type( (int) $id );
				$obj = '' !== $pt ? get_post_type_object( $pt ) : null;
				if ( 'attachment' === $pt ) {
					return array(
						'kind'  => 'post_type:attachment',
						'label' => __( 'Image texts', 'uichemy' ),
					);
				}
				if ( 'nav_menu_item' === $pt ) {
					return array(
						'kind'  => 'post_type:nav_menu_item',
						'label' => __( 'Menus', 'uichemy' ),
					);
				}
				return array(
					'kind'  => 'post_type:' . $pt,
					'label' => Uich_L10n_Languages::BRICKS_TEMPLATE === $pt ? self::bricks_label() : ( $obj ? (string) $obj->labels->name : $pt ),
				);
			}
			if ( 'term' === $type ) {
				$term = get_term( (int) $id );
				$tax  = $term instanceof WP_Term ? get_taxonomy( $term->taxonomy ) : null;
				return array(
					'kind'  => 'tax:' . ( $term instanceof WP_Term ? $term->taxonomy : '' ),
					'label' => $tax ? (string) $tax->labels->name : __( 'Categories', 'uichemy' ),
				);
			}
			return 'option' === $type
				? array(
					'kind'  => 'option',
					'label' => __( 'Site text', 'uichemy' ),
				)
				: array(
					'kind'  => 'string',
					'label' => __( 'Theme and plugin text', 'uichemy' ),
				);
		}

		/**
		 * Bricks' templates by name ("Templates" alone reads as UiChemy's Theme Builder templates).
		 *
		 * @param bool $one One template (singular).
		 * @return string
		 */
		public static function bricks_label( $one = false ) {
			return $one ? __( 'Bricks template', 'uichemy' ) : __( 'Bricks templates', 'uichemy' );
		}

		/**
		 * The kinds of objects the dashboard editor lists.
		 *
		 * @return array[] { kind, label }
		 */
		public static function kinds() {
			$out = array();
			// Pages, posts and other page types (one page for every language).
			foreach ( Uich_L10n_Languages::post_types() as $type ) {
				$obj = get_post_type_object( $type );
				if ( ! $obj || in_array( $type, Uich_L10n_Languages::overlay_post_types(), true ) ) {
					continue;
				}
				$out[] = array(
					'kind'  => $type,
					'label' => (string) $obj->labels->name,
				);
			}
			foreach ( Uich_L10n_Languages::overlay_post_types() as $type ) {
				$obj = get_post_type_object( $type );
				if ( ! $obj ) {
					continue;
				}
				$out[] = array(
					'kind'  => $type,
					'label' => 'nav_menu_item' === $type ? __( 'Menus', 'uichemy' ) : ( 'uichemy_template' === $type ? __( 'Templates', 'uichemy' ) : ( Uich_L10n_Languages::BRICKS_TEMPLATE === $type ? self::bricks_label() : (string) $obj->labels->name ) ),
				);
			}
			if ( Uich_L10n_Languages::taxonomies() ) {
				$out[] = array(
					'kind'  => 'term',
					'label' => __( 'Categories and tags', 'uichemy' ),
				);
			}
			$out[] = array(
				'kind'  => 'option',
				'label' => __( 'Site text', 'uichemy' ),
			);
			$out[] = array(
				'kind'  => 'review',
				'label' => __( 'Needs review', 'uichemy' ),
			);
			return $out;
		}

		/**
		 * One page of objects of a kind, with per-language status.
		 *
		 * @param string $kind   Translated post type, 'term', 'option' or 'review'.
		 * @param string $search Search text.
		 * @param int    $page   1-based page.
		 * @param string $lang   Language of the 'review' list (default: the first one).
		 * @return array|WP_Error { items: [{type,id,title,group,status:{code:word}}], total, page }
		 */
		public static function objects( $kind, $search = '', $page = 1, $lang = '' ) {
			$page  = max( 1, (int) $page );
			$items = array();
			$total = 0;

			if ( 'review' === $kind ) {
				list( $items, $total ) = self::review_objects( (string) $search, $page, (string) $lang );
			} elseif ( 'option' === $kind ) {
				$items[] = array(
					'type'  => 'option',
					'id'    => 0,
					'title' => __( 'Site text', 'uichemy' ),
					'group' => '',
				);
				$total   = 1;
			} elseif ( 'term' === $kind ) {
				$args  = array(
					'taxonomy'   => Uich_L10n_Languages::taxonomies(),
					'hide_empty' => false,
					'search'     => (string) $search,
				);
				$total = (int) wp_count_terms( $args );
				$terms = get_terms(
					array_merge(
						$args,
						array(
							'number'  => self::PAGE,
							'offset'  => ( $page - 1 ) * self::PAGE,
							'orderby' => 'name',
						)
					)
				);
				foreach ( is_array( $terms ) ? $terms : array() as $term ) {
					$tax     = get_taxonomy( $term->taxonomy );
					$items[] = array(
						'type'  => 'term',
						'id'    => (int) $term->term_id,
						'title' => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
						'group' => $tax ? (string) $tax->labels->singular_name : $term->taxonomy,
					);
				}
			} elseif ( 'nav_menu_item' === $kind ) {
				foreach ( wp_get_nav_menus() as $menu ) {
					foreach ( (array) wp_get_nav_menu_items( $menu->term_id ) as $item ) {
						if ( '' !== $search && false === stripos( (string) $item->title, (string) $search ) ) {
							continue;
						}
						$items[] = array(
							'type'  => 'post',
							'id'    => (int) $item->ID,
							'title' => (string) $item->title,
							'group' => (string) $menu->name,
						);
					}
				}
				$total = count( $items );
				$items = array_slice( $items, ( $page - 1 ) * self::PAGE, self::PAGE );
			} elseif ( in_array( $kind, Uich_L10n_Languages::overlay_post_types(), true ) || in_array( $kind, Uich_L10n_Languages::post_types(), true ) ) {
				$query = new WP_Query(
					array(
						'post_type'           => $kind,
						'post_status'         => array( 'publish', 'future', 'draft', 'pending', 'private' ),
						's'                   => (string) $search,
						'posts_per_page'      => self::PAGE,
						'paged'               => $page,
						'orderby'             => 'title',
						'order'               => 'ASC',
						'no_found_rows'       => false,
						'ignore_sticky_posts' => true,
					)
				);
				$total = (int) $query->found_posts;
				foreach ( $query->posts as $post ) {
					$items[] = array(
						'type'  => 'post',
						'id'    => (int) $post->ID,
						'title' => Uich_L10n_Admin_Objects::title( 'post', $post->ID ),
						'group' => self::post_group( $post ),
					);
				}
			} else {
				return Uich_L10n_Admin_Objects::error( 'uich_l10n_kind', __( 'Unknown kind of content.', 'uichemy' ), 400 );
			}

			// Keep only what this person may edit, then one status query per page.
			$items = array_values(
				array_filter(
					$items,
					function ( $item ) {
						if ( 'post' === $item['type'] ) {
							return Uich_L10n_Human::user_can_translate_post( get_current_user_id(), (int) $item['id'] ); // A template: edit_others_posts.
						}
						return 'option' === $item['type'] ? current_user_can( 'manage_options' ) : current_user_can( 'edit_term', $item['id'] );
					}
				)
			);
			// The review list mixes types: one coverage query per type.
			$cov = array();
			foreach ( array_unique( wp_list_pluck( $items, 'type' ) ) as $type ) {
				$ids          = wp_list_pluck( wp_list_filter( $items, array( 'type' => $type ) ), 'id' );
				$cov[ $type ] = Uich_L10n_Admin_Objects::coverage_by_object( $type, array_values( $ids ) );
			}
			$codes = array_keys( Uich_L10n_Languages::secondary() );
			foreach ( $items as &$item ) {
				$item['status'] = array();
				foreach ( $codes as $code ) {
					$item['status'][ $code ] = Uich_L10n_Admin_Objects::summary( isset( $cov[ $item['type'] ][ $item['id'] ][ $code ] ) ? $cov[ $item['type'] ][ $item['id'] ][ $code ] : array() );
				}
				$item['status'] = (object) $item['status'];
			}
			unset( $item );

			return array(
				'items' => $items,
				'total' => $total,
				'page'  => $page,
				'pages' => max( 1, (int) ceil( $total / self::PAGE ) ),
			);
		}

		/**
		 * What tells same-named posts apart in a list: the parent product of a
		 * variation; the kind and status of a template (several "Footer"s); a
		 * status that is not published; always the ID when nothing else does.
		 *
		 * @param WP_Post $post Post.
		 * @return string
		 */
		private static function post_group( $post ) {
			$bits = array();
			if ( 'product_variation' === $post->post_type && $post->post_parent ) {
				$bits[] = html_entity_decode( (string) get_the_title( $post->post_parent ), ENT_QUOTES, 'UTF-8' );
			}
			if ( 'uichemy_template' === $post->post_type && class_exists( 'UiChemy_Template_CPT' ) ) {
				$tpl = (string) get_post_meta( $post->ID, UiChemy_Template_CPT::META_TYPE, true );
				if ( '' !== $tpl ) {
					$bits[] = ucwords( str_replace( array( '-', '_' ), ' ', $tpl ) );
				}
			}
			if ( 'publish' !== $post->post_status ) {
				$status = get_post_status_object( $post->post_status );
				$bits[] = $status ? (string) $status->label : (string) $post->post_status;
			}
			/* translators: %d: post ID */
			$bits[] = sprintf( __( 'ID %d', 'uichemy' ), (int) $post->ID );
			return implode( ' · ', $bits );
		}

		/**
		 * Objects with a text that changed in the original after a person
		 * translated it ("needs review"), in one language, any type.
		 *
		 * @param string $search Search text (titles).
		 * @param int    $page   1-based page.
		 * @param string $lang   Language code (default: the first secondary language).
		 * @return array [ items, total ]
		 */
		private static function review_objects( $search, $page, $lang ) {
			global $wpdb;
			if ( ! Uich_L10n_Languages::is_secondary( $lang ) ) {
				$codes = array_keys( Uich_L10n_Languages::secondary() );
				$lang  = $codes ? (string) $codes[0] : '';
			}
			if ( '' === $lang ) {
				return array( array(), 0 );
			}
			$units = Uich_L10n_Schema::units_table();
			$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT object_type, object_id FROM {$units} WHERE lang = %s AND state = 'review' GROUP BY object_type, object_id ORDER BY object_type, object_id LIMIT 2000", $lang ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
				ARRAY_A
			);
			$items = array();
			foreach ( (array) $rows as $row ) {
				$type = (string) $row['object_type'];
				$id   = (int) $row['object_id'];
				if ( 'option' === $type ) {
					$item = array(
						'type'  => 'option',
						'id'    => 0,
						'title' => __( 'Site text', 'uichemy' ),
						'group' => '',
					);
				} elseif ( 'term' === $type ) {
					$term = get_term( $id );
					if ( ! $term instanceof WP_Term ) {
						continue;
					}
					$tax  = get_taxonomy( $term->taxonomy );
					$item = array(
						'type'  => 'term',
						'id'    => $id,
						'title' => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
						'group' => $tax ? (string) $tax->labels->singular_name : $term->taxonomy,
					);
				} else {
					$post = get_post( $id );
					if ( ! $post || 'trash' === $post->post_status ) {
						continue;
					}
					$pto  = get_post_type_object( $post->post_type );
					$item = array(
						'type'  => 'post',
						'id'    => $id,
						'title' => Uich_L10n_Admin_Objects::title( 'post', $id ),
						'group' => ( $pto ? $pto->labels->singular_name . ' · ' : '' ) . self::post_group( $post ),
					);
				}
				if ( '' !== $search && false === stripos( (string) $item['title'], $search ) ) {
					continue;
				}
				$items[] = $item;
			}
			$total = count( $items );
			return array( array_slice( $items, ( $page - 1 ) * self::PAGE, self::PAGE ), $total );
		}

		/**
		 * The glossary.
		 *
		 * @return array[] { term, lang, translation|null }
		 */
		public static function glossary() {
			if ( class_exists( 'Uich_L10n_Glossary' ) && is_callable( array( 'Uich_L10n_Glossary', 'get' ) ) ) {
				return array_values( (array) Uich_L10n_Glossary::get() );
			}
			$rows = get_option( self::GLOSSARY, array() );
			return is_array( $rows ) ? array_values( $rows ) : array();
		}

		/**
		 * Replace the glossary.
		 *
		 * @param mixed $rows Rows.
		 * @return array[]|WP_Error The saved rows.
		 */
		public static function save_glossary( $rows ) {
			if ( ! is_array( $rows ) ) {
				return Uich_L10n_Admin_Objects::error( 'uich_l10n_glossary', __( 'The glossary must be a list.', 'uichemy' ), 400 );
			}
			if ( count( $rows ) > self::GLOSSARY_MAX ) {
				return Uich_L10n_Admin_Objects::error( 'uich_l10n_glossary', __( 'A glossary holds at most 500 words.', 'uichemy' ), 400 );
			}
			$codes = array_keys( Uich_L10n_Languages::secondary( false ) );
			$clean = array();
			$seen  = array();
			foreach ( array_values( $rows ) as $i => $row ) {
				if ( ! is_array( $row ) ) {
					return Uich_L10n_Admin_Objects::error( 'uich_l10n_glossary', __( 'Each glossary entry needs a word.', 'uichemy' ), 400, array( 'row' => $i ) );
				}
				$term = self::cut( sanitize_text_field( isset( $row['term'] ) ? (string) $row['term'] : '' ), 100 );
				$lang = isset( $row['lang'] ) ? strtolower( (string) $row['lang'] ) : '*';
				if ( '' === $term ) {
					return Uich_L10n_Admin_Objects::error( 'uich_l10n_glossary', __( 'Each glossary entry needs a word.', 'uichemy' ), 400, array( 'row' => $i ) );
				}
				if ( '*' !== $lang && ! in_array( $lang, $codes, true ) ) {
					return Uich_L10n_Admin_Objects::error( 'uich_l10n_glossary', __( 'Unknown language in the glossary.', 'uichemy' ), 400, array( 'row' => $i ) );
				}
				$id = strtolower( $term ) . "\x1f" . $lang;
				if ( isset( $seen[ $id ] ) ) {
					return Uich_L10n_Admin_Objects::error( 'uich_l10n_glossary', __( 'This word is in the glossary twice for the same language.', 'uichemy' ), 400, array( 'row' => $i ) );
				}
				$seen[ $id ] = true;
				$translation = array_key_exists( 'translation', $row ) && null !== $row['translation'] ? self::cut( sanitize_text_field( (string) $row['translation'] ), 200 ) : null;
				$clean[]     = array(
					'term'        => $term,
					'lang'        => $lang,
					'translation' => '' === $translation ? null : $translation,
				);
			}
			if ( class_exists( 'Uich_L10n_Glossary' ) && is_callable( array( 'Uich_L10n_Glossary', 'save' ) ) ) {
				$saved = Uich_L10n_Glossary::save( $clean );
				if ( is_wp_error( $saved ) ) {
					return $saved;
				}
				return self::glossary();
			}
			update_option( self::GLOSSARY, $clean, false );
			return $clean;
		}

		/**
		 * Locale choices: WordPress.org's list (cached by core), else the
		 * installed languages. The site language is left out.
		 *
		 * @param string $site_name Set to the site language's English name.
		 * @param bool   $remote    Ask WordPress.org when nothing is cached.
		 * @return array[] { locale, name, native, rtl }
		 */
		private static function locales( &$site_name = '', $remote = true ) {
			$site = Uich_L10n_Languages::site_locale();
			$out  = array();
			$list = self::available_translations( $remote );
			foreach ( (array) $list as $locale => $t ) {
				$out[ $locale ] = array(
					'locale' => (string) $locale,
					'name'   => isset( $t['english_name'] ) ? (string) $t['english_name'] : (string) $locale,
					'native' => isset( $t['native_name'] ) ? (string) $t['native_name'] : (string) $locale,
				);
			}
			foreach ( array_merge( array( 'en_US' ), get_available_languages() ) as $locale ) {
				if ( ! isset( $out[ $locale ] ) ) {
					$out[ $locale ] = array(
						'locale' => (string) $locale,
						'name'   => 'en_US' === $locale ? 'English (United States)' : (string) $locale,
						'native' => 'en_US' === $locale ? 'English (United States)' : (string) $locale,
					);
				}
			}
			$site_name = isset( $out[ $site ] ) ? $out[ $site ]['name'] : $site;
			unset( $out[ $site ] );
			foreach ( $out as $locale => &$row ) {
				$row['rtl'] = self::is_rtl( $locale );
			}
			unset( $row );
			uasort(
				$out,
				function ( $a, $b ) {
					return strcasecmp( $a['name'], $b['name'] );
				}
			);
			return array_values( $out );
		}

		/**
		 * The site language's own name ("Deutsch", "English (United States)").
		 *
		 * @return string
		 */
		private static function site_language_name() {
			$site = Uich_L10n_Languages::site_locale();
			if ( 'en_US' === $site ) {
				return 'English (United States)';
			}
			$list = self::available_translations();
			return isset( $list[ $site ]['native_name'] ) ? (string) $list[ $site ]['native_name'] : $site;
		}

		/**
		 * Post types offered under Settings that are switched off (not translated).
		 *
		 * @return string[]
		 */
		public static function off_post_types() {
			$on  = Uich_L10n_Languages::post_types();
			$off = array();
			foreach ( self::post_type_choices() as $type ) {
				if ( ! in_array( $type['name'], $on, true ) ) {
					$off[] = $type['name'];
				}
			}
			return $off;
		}

		/**
		 * Post types a person can choose to translate as pages.
		 *
		 * @return array[] { name, label, on }
		 */
		public static function post_type_choices() {
			$chosen = (array) Uich_L10n_Languages::get( 'post_types' );
			// Products are always translated in place, even before the
			// WooCommerce lane has loaded and added them to the overlay list.
			// Elementor's Floating Elements (floating buttons) are not offered in Settings.
			$skip = array_merge( Uich_L10n_Languages::NEVER, Uich_L10n_Languages::overlay_post_types(), array( 'product', 'product_variation', 'e-floating-buttons' ) );
			$out  = array();
			foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
				if ( in_array( $type->name, $skip, true ) || ! is_post_type_viewable( $type ) ) {
					continue;
				}
				$out[] = array(
					'name'  => $type->name,
					'label' => (string) $type->labels->name,
					'on'    => in_array( $type->name, $chosen, true ),
				);
			}
			return $out;
		}

		/**
		 * Public taxonomies a person can switch off (not translated); every one is on by default.
		 *
		 * @return array[] { name, label, on }
		 */
		private static function taxonomy_choices() {
			$off = (array) Uich_L10n_Languages::get( 'taxonomies_off' );
			$out = array();
			foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $tax ) {
				if ( in_array( $tax->name, array( 'nav_menu', 'post_format' ), true ) ) {
					continue;
				}
				$out[] = array(
					'name'  => $tax->name,
					'label' => (string) $tax->labels->name,
					'on'    => ! in_array( $tax->name, $off, true ),
				);
			}
			return $out;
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
