<?php
/**
 * UiChemy Multilingual: list-table column and language filter.
 *
 * On edit.php for a translated post type (and Elementor templates, where only
 * global widgets are translated): a "Languages" column with one status dot
 * per secondary language and a link. One page for every language:
 * the status comes from the page's units and its live state in that language
 * (Uich_L10n_Overlay_Posts::live()); a published page links to the live
 * UiChemy editor on its address in that language (`/fr/…?uich_compose=1`), anything
 * else (drafts, products, templates, global widgets) to the dashboard
 * editor. "Translate into …" queues the page when nothing is translated yet.
 *
 * Data per page: one units query for every row (status).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Columns' ) ) {

	/**
	 * Column, filter and the "translate this" action. (No row actions: pages are translated and
	 * left out from Multilingual and the editors, not from the list's hover links.)
	 */
	class Uich_L10n_Columns {

		/**
		 * Column id.
		 */
		const COLUMN = 'uich_l10n';

		/**
		 * The admin-post action.
		 */
		const ACTION = 'uich_l10n_translate';

		/**
		 * Per-page data: source id => lang => state => n.
		 *
		 * @var array|null
		 */
		private static $coverage = null;

		/**
		 * The engine state for this page (lazy).
		 *
		 * @var array|null
		 */
		private static $engine = null;

		/**
		 * Hook in.
		 *
		 * @return void
		 */
		public static function init() {
			add_action( 'load-edit.php', array( __CLASS__, 'screen' ) );
			add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_translate' ) );
		}

		/**
		 * On a list screen of a translated type.
		 *
		 * @return void
		 */
		public static function screen() {
			$type = isset( $GLOBALS['typenow'] ) ? (string) $GLOBALS['typenow'] : '';
			$mode = '' === $type ? '' : Uich_L10n_Languages::mode_for_post_type( $type );
			if ( '' === $mode && ( 'elementor_library' === $type || in_array( $type, Uich_L10n_Languages::THEME_POST_TYPES, true ) ) ) {
				$mode = 'widgets'; // Elementor and theme-builder templates: only global widgets and theme templates are translated.
			}
			if ( '' === $mode || ! Uich_L10n_Languages::secondary() ) {
				return;
			}
			add_filter( 'manage_edit-' . $type . '_columns', array( __CLASS__, 'columns' ), 20 );
			add_action( 'manage_' . $type . '_posts_custom_column', array( __CLASS__, 'cell' ), 10, 2 );
			add_action( 'admin_head', array( __CLASS__, 'style' ) );
			add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		}

		/**
		 * Add the column after the title.
		 *
		 * @param array $columns Columns.
		 * @return array
		 */
		public static function columns( $columns ) {
			$out = array();
			foreach ( (array) $columns as $key => $label ) {
				$out[ $key ] = $label;
				if ( 'title' === $key || 'name' === $key ) {
					$out[ self::COLUMN ] = __( 'Languages', 'uichemy' );
				}
			}
			if ( ! isset( $out[ self::COLUMN ] ) ) {
				$out[ self::COLUMN ] = __( 'Languages', 'uichemy' );
			}
			return $out;
		}

		/**
		 * Render one cell.
		 *
		 * @param string $column  Column id.
		 * @param int    $post_id Post ID.
		 * @return void
		 */
		public static function cell( $column, $post_id ) {
			if ( self::COLUMN !== $column ) {
				return;
			}
			$post_id = (int) $post_id;
			self::prefetch();

			$mode = Uich_L10n_Languages::mode_for_post( $post_id );
			if ( '' === $mode ) {
				echo '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__( 'Not translated', 'uichemy' ) . '</span>';
				return;
			}
			if ( 'posts' === $mode && self::excluded( $post_id ) ) {
				echo '<span class="uich-l10n-badge uich-l10n-off"><span class="uich-l10n-dot is-none" aria-hidden="true"></span>' . esc_html__( 'Not translated', 'uichemy' ) . '</span>';
				return;
			}
			$page = 'posts' === $mode && ! Uich_L10n_Languages::is_global_widget( $post_id );
			$cov  = isset( self::$coverage[ $post_id ] ) ? self::$coverage[ $post_id ] : array();

			echo '<ul class="uich-l10n-langs">';
			foreach ( Uich_L10n_Languages::secondary() as $code => $lang ) {
				$state = Uich_L10n_Admin_Objects::summary( isset( $cov[ $code ] ) ? $cov[ $code ] : array() );
				if ( $page && 'none' !== $state && ! self::live( $post_id, $code ) ) {
					$state = 'off';
				}
				echo '<li>';
				if ( $page ) {
					self::page_link( $post_id, $code, $lang, $state );
				} else {
					self::overlay_link( $post_id, $code, $lang, $state );
				}
				echo '</li>';
			}
			echo '</ul>';
		}

		/**
		 * One language of a page: the UiChemy editor on its address in that language
		 * (published), else the dashboard editor; "Translate into …" when nothing
		 * is translated yet.
		 *
		 * @param int    $post_id Post ID.
		 * @param string $code    Language code.
		 * @param array  $lang    Language.
		 * @param string $state   Status word.
		 * @return void
		 */
		private static function page_link( $post_id, $code, array $lang, $state ) {
			$name = (string) $lang['name'];
			if ( ! current_user_can( 'edit_post', $post_id ) ) {
				self::badge( '', $code, $state, $name . ': ' . self::state_label( $state ) );
				return;
			}
			// AI translation is for Editors and up (Uich_L10n_Admin_Objects::can_ai()); an Author
			// gets the UiChemy editor link and translates by hand.
			if ( 'none' === $state && self::engine_ready() && Uich_L10n_Admin_Objects::can_ai( 'post', $post_id ) ) {
				$url = wp_nonce_url(
					add_query_arg(
						array(
							'action' => self::ACTION,
							'post'   => $post_id,
							'lang'   => $code,
						),
						admin_url( 'admin-post.php' )
					),
					self::ACTION . '_' . $post_id
				);
				/* translators: 1: language name, 2: status */
				self::badge( $url, $code, $state, sprintf( __( 'Translate into %1$s (%2$s)', 'uichemy' ), $name, self::state_label( $state ) ) );
				return;
			}
			/* translators: 1: language name, 2: status */
			self::badge( self::edit_url( $post_id, $code ), $code, $state, sprintf( __( 'Edit in %1$s (%2$s)', 'uichemy' ), $name, self::state_label( $state ) ) );
		}

		/**
		 * Where a person edits a page's text in a language: the UiChemy editor on
		 * its address there when it is published, else the dashboard editor.
		 *
		 * @param int    $post_id Post ID.
		 * @param string $code    Language code.
		 * @return string
		 */
		public static function edit_url( $post_id, $code ) {
			if ( 'publish' === get_post_status( (int) $post_id ) && class_exists( 'Uich_L10n_Links_Filter' ) ) {
				$url = (string) Uich_L10n_Links_Filter::permalink_in( (int) $post_id, (string) $code );
				if ( '' !== $url ) {
					return add_query_arg( class_exists( 'Uich_L10n_Live_Tools' ) ? Uich_L10n_Live_Tools::edit_arg() : 'uich_compose', '1', $url );
				}
			}
			return current_user_can( 'manage_options' ) ? Uich_L10n_Admin::editor_url( 'post', (int) $post_id, (string) $code ) : '';
		}

		/**
		 * Whether a page is live in a language (Uich_L10n_Overlay_Posts::live()).
		 *
		 * @param int    $post_id Post ID.
		 * @param string $code    Language code.
		 * @return bool
		 */
		private static function live( $post_id, $code ) {
			return ! class_exists( 'Uich_L10n_Overlay_Posts' ) || Uich_L10n_Overlay_Posts::live( (int) $post_id, (string) $code );
		}

		/**
		 * One language of an overlay object (product, template, global widget).
		 *
		 * @param int    $post_id Post ID.
		 * @param string $code    Language code.
		 * @param array  $lang    Language.
		 * @param string $state   Status word.
		 * @return void
		 */
		private static function overlay_link( $post_id, $code, array $lang, $state ) {
			$label = sprintf( /* translators: 1: language name, 2: status */ __( 'Edit the %1$s translation (%2$s)', 'uichemy' ), (string) $lang['name'], self::state_label( $state ) );
			$url   = current_user_can( 'manage_options' ) ? Uich_L10n_Admin::editor_url( 'post', $post_id, $code ) : '';
			self::badge( $url, $code, $state, '' === $url ? (string) $lang['name'] . ': ' . self::state_label( $state ) : $label );
		}

		/**
		 * A status dot with the language code, linked or not.
		 *
		 * @param string $url   Link ('' for none).
		 * @param string $code  Language code.
		 * @param string $state Status word.
		 * @param string $label Accessible label.
		 * @return void
		 */
		private static function badge( $url, $code, $state, $label ) {
			$inner = '<span class="uich-l10n-dot is-' . esc_attr( $state ) . '" aria-hidden="true"></span>' . esc_html( strtoupper( $code ) );
			if ( '' === $url ) {
				printf( '<span class="uich-l10n-badge" title="%1$s">%2$s<span class="screen-reader-text"> %1$s</span></span>', esc_attr( $label ), $inner ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
				return;
			}
			printf( '<a class="uich-l10n-badge" href="%1$s" title="%2$s" aria-label="%2$s">%3$s</a>', esc_url( $url ), esc_attr( $label ), $inner ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
		}

		/**
		 * A status word as people read it.
		 *
		 * @param string $state Status word.
		 * @return string
		 */
		public static function state_label( $state ) {
			$labels = array(
				'none'    => __( 'Not translated', 'uichemy' ),
				'pending' => __( 'Translating', 'uichemy' ),
				'stale'   => __( 'Out of date', 'uichemy' ),
				'held'    => __( 'Waiting for an Editor', 'uichemy' ),
				'review'  => __( 'Needs review', 'uichemy' ),
				'done'    => __( 'Translated', 'uichemy' ),
				'off'     => __( 'Not shown in this language', 'uichemy' ),
			);
			return isset( $labels[ $state ] ) ? $labels[ $state ] : $state;
		}

		/**
		 * Load the status of every row on the page, once.
		 *
		 * @return void
		 */
		private static function prefetch() {
			if ( null !== self::$coverage ) {
				return;
			}
			self::$coverage = array();
			global $wp_query;
			$ids = $wp_query instanceof WP_Query ? wp_list_pluck( (array) $wp_query->posts, 'ID' ) : array();
			if ( ! $ids ) {
				return;
			}
			self::$coverage = Uich_L10n_Admin_Objects::coverage_by_object( 'post', $ids );
		}

		/**
		 * Whether the engine can translate now (once per page).
		 *
		 * @return bool
		 */
		private static function engine_ready() {
			if ( null === self::$engine ) {
				self::$engine = Uich_L10n_Admin_Service::engine();
			}
			return ! empty( self::$engine['available'] );
		}

		/**
		 * The "Translate into …" link: queue it and come back.
		 *
		 * @return void
		 */
		public static function handle_translate() {
			$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked below.
			check_admin_referer( self::ACTION . '_' . $post_id );
			if ( ! current_user_can( 'edit_post', $post_id ) ) {
				wp_die( esc_html__( 'You cannot edit this content.', 'uichemy' ), 403 );
			}
			if ( ! Uich_L10n_Admin_Objects::can_ai( 'post', $post_id ) ) {
				wp_die( esc_html__( 'Only Editors and Administrators can translate with AI. Use the language link to translate the page by hand.', 'uichemy' ), 403 );
			}
			$lang   = isset( $_GET['lang'] ) ? sanitize_key( wp_unslash( $_GET['lang'] ) ) : '';
			$back   = wp_get_referer() ? wp_get_referer() : admin_url( 'edit.php?post_type=' . get_post_type( $post_id ) );
			$result = Uich_L10n_Admin_Objects::translate( 'post', $post_id, array( $lang ) );

			if ( is_wp_error( $result ) ) {
				wp_safe_redirect( add_query_arg( 'uich_l10n_notice', rawurlencode( $result->get_error_code() ), $back ) );
				exit;
			}
			wp_safe_redirect( add_query_arg( 'uich_l10n_notice', empty( $result['unprepared'] ) ? 'queued' : 'unprepared', remove_query_arg( array( 'uich_l10n_notice', 'uich_l10n_post', 'uich_l10n_to' ), $back ) ) );
			exit;
		}

		/**
		 * Whether a source is left out of translation (its flag or an address rule).
		 *
		 * @param int $post_id Source post ID.
		 * @return bool
		 */
		private static function excluded( $post_id ) {
			return class_exists( 'Uich_L10n_Exclusions' ) && Uich_L10n_Exclusions::post_excluded( (int) $post_id );
		}

		/**
		 * The notice after "Translate into …".
		 *
		 * @return void
		 */
		public static function notice() {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
			$code = isset( $_GET['uich_l10n_notice'] ) ? sanitize_key( wp_unslash( $_GET['uich_l10n_notice'] ) ) : '';
			if ( '' === $code ) {
				return;
			}
			$ok       = in_array( $code, array( 'queued', 'unprepared' ), true );
			$messages = array(
				'queued'            => __( 'Translation started. The language shows here as translated when it is ready.', 'uichemy' ),
				'uich_l10n_missing' => __( 'The translation tools are not ready on this site yet.', 'uichemy' ),
				'unprepared'        => __( 'Translation started, but part of this page could not be prepared, so that part stays in the original language. Open the page in its editor, save it once, then translate it again.', 'uichemy' ),
			);
			$msg      = isset( $messages[ $code ] ) ? $messages[ $code ] : __( 'The translation could not start. Try again, or check Multilingual in the UiChemy dashboard.', 'uichemy' );
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', 'queued' === $code ? 'success' : ( $ok ? 'warning' : 'error' ), esc_html( $msg ) );
		}

		/**
		 * Column styles (list screens of translated types only; under 1 KB).
		 *
		 * @return void
		 */
		public static function style() {
			echo '<style id="uich-l10n-col">'
				. '.column-uich_l10n{width:9em}'
				. '.uich-l10n-langs{margin:0;display:flex;flex-wrap:wrap;gap:4px 10px}'
				. '.uich-l10n-langs li{margin:0}'
				. '.uich-l10n-badge{display:inline-flex;align-items:center;gap:4px;font-size:12px;font-weight:600;text-decoration:none}'
				. '.uich-l10n-dot{inline-size:8px;block-size:8px;border-radius:50%;background:#c3c4c7;flex:none}'
				. '.uich-l10n-dot.is-none{background:transparent;box-shadow:inset 0 0 0 1.5px #8c8f94}'
				. '.uich-l10n-dot.is-done{background:#00a32a}'
				. '.uich-l10n-dot.is-pending{background:#72aee6}'
				. '.uich-l10n-dot.is-stale{background:#dba617}'
				. '.uich-l10n-dot.is-held{background:transparent;box-shadow:inset 0 0 0 2px #dba617}'
				. '.uich-l10n-dot.is-review{background:#d63638}'
				. '.uich-l10n-dot.is-off{background:transparent;box-shadow:inset 0 0 0 1.5px #00a32a}'
				. '.uich-l10n-off{font-weight:400;color:#646970}'
				. '</style>';
		}
	}
}
