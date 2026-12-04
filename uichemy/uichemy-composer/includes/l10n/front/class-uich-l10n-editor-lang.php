<?php
/**
 * UiChemy Multilingual: edit a page's translation inside Elementor, the block editor and Bricks.
 *
 * A language menu in each editor's top bar ("English", "Français", ...). Picking a secondary
 * language opens the same editor again with `?uich-lang={code}`:
 *   - the editor loads the page with that language's text written in (every text by its words,
 *     `t:{hash}`: Composer sections, the builder's own widgets and blocks, the title in the block
 *     editor); text with no translation yet shows the original. The builder's own widgets show their
 *     translation but are not edited here: on save their original text comes back (Elementor: every
 *     text control Elementor declares, Uich_L10n_Elementor_Data; Bricks and blocks likewise);
 *   - saving splits the change: every text the person changed is stored as that language's
 *     translation (Uich_L10n_Human::save(), state `human`), and everything else (styles, classes,
 *     attributes, layout, sections or widgets added or deleted) is saved to the page itself, so
 *     every language has it. The page keeps the original's text: the edited document gets the
 *     original text written back into every text it still has (source_*()); a text added in a
 *     language is the page's text from then on. The title, excerpt and address stay the
 *     original's (the title's change is its translation);
 *   - the editor's preview opens the page's address in that language.
 *
 * Which requests are "in a language" (never a guess from a stored state where it can be avoided):
 *   - Elementor: the editor page (`post.php?action=elementor&uich-lang=fr`), its preview frame
 *     (the preview address gets the argument, `elementor/document/urls/preview`) and its AJAX
 *     calls (the script adds `uich_lang` to every call, elementorCommon.ajax.addRequestConstant()).
 *   - Block editor: the editor page (the REST preload of the post) and every REST call for the
 *     post (an apiFetch middleware adds `uich_lang`).
 *   - Bricks: the builder window (`?bricks=run&uich-lang=fr`) and its canvas carry it in their
 *     address; its AJAX calls carry `uich_lang` (the menu's script adds it to every call the window
 *     makes for the page, '' for the original), so two builder windows on one page each save in
 *     their own language. The builder also remembers the language for the post and the user (user
 *     meta, 12 hours), only for a call that does not say (bricks_lang()).
 *
 * Route (uichemy/v1, cookie auth + X-WP-Nonce): GET /l10n/editor { id, lang } the menu's data
 * again after a save: languages with this page's counts, and what the last save stored.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Editor_Lang' ) ) {

	/**
	 * Language menu and translation editing in the page builders.
	 */
	class Uich_L10n_Editor_Lang {

		/**
		 * Query argument of an editor page.
		 */
		const ARG = 'uich-lang';

		/**
		 * Request parameter of the editors' own calls (AJAX, REST).
		 */
		const PARAM = 'uich_lang';

		/**
		 * User meta (Bricks): post ID => { lang, at }.
		 */
		const BRICKS_META = 'uich_l10n_bricks_lang';

		/**
		 * How long Bricks remembers the language (seconds).
		 */
		const BRICKS_TTL = 43200;

		/**
		 * Transient prefix: what the last save stored, per user and post.
		 */
		const NOTE = 'uich_l10n_ednote_';

		/**
		 * REST route (namespace uichemy/v1).
		 */
		const ROUTE = '/l10n/editor';

		/**
		 * Script handle.
		 */
		const HANDLE = 'uichemy-l10n-editor';

		/**
		 * Reading the stored value ourselves (no filter).
		 *
		 * @var bool
		 */
		private static $reading = false;

		/**
		 * The language of a Bricks builder render call (REST `bricks/v1/render_element`), or ''.
		 *
		 * @var string
		 */
		private static $bricks_rest_lang = '';

		/**
		 * Whether each open Bricks query loop switched the language (bricks_loop_start()).
		 *
		 * @var bool[]
		 */
		private static $bricks_loops = array();

		/**
		 * Posts already handled in this request: "id:lang" => true.
		 *
		 * @var array<string,bool>
		 */
		private static $done = array();

		/**
		 * Translated Elementor data read in this request: "id:lang" => JSON.
		 *
		 * @var array<string,string>
		 */
		private static $memo = array();

		/**
		 * Posts a block editor save in a language is updating: id => true.
		 *
		 * @var array<int,bool>
		 */
		private static $rest_saving = array();

		/**
		 * Writing the page ourselves (the design part of a save in a language): no filter.
		 *
		 * @var bool
		 */
		private static $writing = false;

		/**
		 * Posts whose page a save in a language changed (design, structure): id => true. They get
		 * a revision, like a save in the original.
		 *
		 * @var array<int,bool>
		 */
		private static $changed = array();

		/**
		 * Block editor saves that moved blocks: translations stored once the page is written,
		 * at the texts' new places. id => { lang, units: key => text }.
		 *
		 * @var array<int,array>
		 */
		private static $pending = array();

		/**
		 * Block editor saves in a language that changed an image: the language's image
		 * (Uich_L10n_Overrides::take_images()), stored once the page is written.
		 * id => { lang, changes: block key => attachment ID or null }.
		 *
		 * @var array<int,array>
		 */
		private static $pending_images = array();

		/**
		 * Composer section images changed in a language, waiting to be stored:
		 * post id => lang => uid => element key => attachment ID or null.
		 *
		 * @var array<int,array>
		 */
		private static $section_images = array();

		/**
		 * True while a save in a language writes the original's text back (source_*()):
		 * section_in() then takes the editor markers away instead of adding them.
		 *
		 * @var bool
		 */
		private static $restoring = false;

		/**
		 * True while the server reads what an editor showed (shown()): section_in() then
		 * marks each text with its source text, in memory only. An editor never gets a marker.
		 *
		 * @var bool
		 */
		private static $marking = false;

		/**
		 * The language's units of the save being merged (source_elementor(), source_blocks()):
		 * what the editor showed in the builder's own widgets.
		 *
		 * @var array<string,string>
		 */
		private static $native_values = array();

		/**
		 * The text keys the page has (any state): which native settings are page text (restored
		 * on a save in a language) and which are configuration (a form's e-mail fields: kept as edited).
		 *
		 * @var array<string,bool>|null
		 */
		private static $native_known = null;

		/**
		 * How many texts of the builder's own widgets the last merge put back to the page's
		 * (they are translated in the Multilingual screen, never in a builder opened in a language).
		 *
		 * @var int
		 */
		private static $native_kept = 0;

		/**
		 * Notes added during this request, by post ID (kept when the save writes its own note).
		 *
		 * @var array<int,array>
		 */
		private static $noted = array();

		/**
		 * What an editor showed, read with each Composer text named by its source text.
		 *
		 * @param callable $fn Reads the units of the page in the language.
		 * @return array
		 */
		private static function shown( $fn ) {
			$was            = self::$marking;
			self::$marking = true;
			try {
				return call_user_func( $fn );
			} finally {
				self::$marking = $was;
			}
		}

		/**
		 * Block editor saves in a language: their changed texts, stored once the post is written
		 * (rest_after_insert(), which a failed save never reaches). id => { lang, shown, edited }.
		 *
		 * @var array<int,array>
		 */
		private static $rest_harvest = array();

		/**
		 * Saves in a language through a REST route (UiChemy page builder, the editor on the site):
		 * their changed texts, stored only once the route has saved (after_save()). A save the route
		 * refuses (no or old save token, a section it cannot write…) stores nothing.
		 * spl_object_hash( request ) => { id, lang, shown, edited }.
		 *
		 * @var array<string,array>
		 */
		private static $deferred = array();

		/**
		 * Hook in.
		 *
		 * @return void
		 */
		public static function init() {
			add_filter( 'get_post_metadata', array( __CLASS__, 'read_meta' ), 4, 4 );
			add_filter( 'update_post_metadata', array( __CLASS__, 'write_meta' ), 4, 4 );
			add_filter( 'add_post_metadata', array( __CLASS__, 'write_meta' ), 4, 4 );
			add_filter( 'wp_insert_post_data', array( __CLASS__, 'keep_post' ), 99, 2 );
			add_filter( 'wp_save_post_revision_post_has_changed', array( __CLASS__, 'no_revision' ), 99, 3 );
			add_filter( 'wp_save_post_revision_check_for_changes', array( __CLASS__, 'check_revision' ), 99, 3 );
			add_action( 'rest_api_init', array( __CLASS__, 'rest_init' ) );

			add_filter( 'elementor/document/urls/preview', array( __CLASS__, 'elementor_preview_url' ), 20, 2 );
			add_filter( 'elementor/document/urls/wp_preview', array( __CLASS__, 'elementor_wp_preview_url' ), 20, 2 );
			add_action( 'elementor/editor/after_enqueue_scripts', array( __CLASS__, 'elementor_assets' ), 30 );
			add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'block_editor_assets' ), 30 );
			add_action( 'template_redirect', array( __CLASS__, 'bricks_state' ), 1 );

			// UiChemy's own page builder (composer-builder): its boot payload and its page routes.
			add_filter( 'uich_cb/boot_payload', array( __CLASS__, 'builder_boot' ), 20, 2 );
			add_filter( 'rest_dispatch_request', array( __CLASS__, 'builder_before' ), 20, 4 );
			add_filter( 'rest_dispatch_request', array( __CLASS__, 'builder_render_lang' ), 5, 4 );
			add_filter( 'uich_dynamic_render_lang', array( __CLASS__, 'dynamic_lang' ), 10, 2 );
			add_filter( 'rest_dispatch_request', array( __CLASS__, 'bricks_render_lang' ), 5, 4 );
			add_action( 'bricks/query/before_loop', array( __CLASS__, 'bricks_loop_start' ), 1, 0 );
			add_action( 'bricks/query/after_loop', array( __CLASS__, 'bricks_loop_end' ), 99, 0 );
			add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'after_save' ), 19, 3 );
			add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'builder_after' ), 20, 3 );
			// The UiChemy editor on the site ("Edit with UiChemy"), opened on a page in a language.
			add_filter( 'uichemy/frontend_editor_config', array( __CLASS__, 'front_config' ), 10, 2 );
			add_filter( 'rest_dispatch_request', array( __CLASS__, 'front_before' ), 20, 4 );
			add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'front_after' ), 20, 3 );
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'bricks_assets' ), 30 );
			add_filter( 'the_title', array( __CLASS__, 'elementor_preview_title' ), 20, 2 );
		}

		/*
		-------------------------------------------------------------------
		 * Who and what.
		 * -----------------------------------------------------------------
		 */

		/**
		 * Whether a post's translation can be edited in a page builder by the current user:
		 * a page, post or custom post type translated as one page for every language, not
		 * excluded from translation, that the user may translate.
		 *
		 * @param int  $post_id Post ID.
		 * @param bool $new     Accept a page not saved yet (the block editor's menu only).
		 * @return bool
		 */
		public static function editable( $post_id, $new = false ) {
			$post = get_post( (int) $post_id );
			// A page not saved yet (auto-draft) has no translation to edit: only the menu may
			// show on it ($new), and the menu saves it before it opens another language.
			if ( ! $post instanceof WP_Post || ( 'auto-draft' === $post->post_status && ! $new ) || ! Uich_L10n_Languages::secondary() ) {
				return false;
			}
			// A Theme Builder template (header, footer, archive…) is one template for every
			// language, its translations on it, like a page's.
			$template = ( class_exists( 'UiChemy_Template_CPT' ) && UiChemy_Template_CPT::POST_TYPE === $post->post_type )
				|| ( Uich_L10n_Languages::BRICKS_TEMPLATE === $post->post_type && in_array( $post->post_type, Uich_L10n_Languages::overlay_post_types(), true ) ); // A Bricks template too.
			if ( ! $template && ( ! Uich_L10n_Overlay_Posts::is_type( $post->post_type ) || Uich_L10n_Overlay_Posts::excluded( (int) $post->ID ) ) ) {
				return false;
			}
			return Uich_L10n_Human::user_can_translate_post( get_current_user_id(), (int) $post->ID );
		}

		/**
		 * A requested language when it is an enabled secondary language and the post's
		 * translation can be edited, else ''.
		 *
		 * @param int   $post_id Post ID.
		 * @param mixed $lang    Requested code.
		 * @return string
		 */
		public static function valid( $post_id, $lang ) {
			$lang = is_string( $lang ) ? strtolower( sanitize_key( $lang ) ) : '';
			if ( '' === $lang || null === Uich_L10n_Languages::language( $lang ) || Uich_L10n_Languages::is_default( $lang ) ) {
				return '';
			}
			return self::editable( (int) $post_id ) ? $lang : '';
		}

		/**
		 * Whether an editor's save names a language the page can no longer be edited in: the
		 * language was deleted or hidden, the page set to "Don't translate", or the person may
		 * no longer translate it, while the editor stayed open in it. Its text is that
		 * language's, so it must never be saved as the page's own: that would replace the
		 * original text in every language.
		 *
		 * @param int   $post_id Post ID.
		 * @param mixed $code    The language the save names.
		 * @return bool
		 */
		private static function lost_lang( $post_id, $code ) {
			$code = is_string( $code ) ? strtolower( sanitize_key( $code ) ) : '';
			return '' !== $code && ! Uich_L10n_Languages::is_default( $code ) && '' === self::valid( (int) $post_id, $code );
		}

		/**
		 * The answer to such a save (lost_lang()): nothing is saved.
		 *
		 * @return string
		 */
		private static function lost_message() {
			return __( 'Not saved: this page can no longer be edited in this language (the language was removed or hidden, the page is set to "Don\'t translate", or you may no longer translate it). Your changes would have replaced the original text. Reload the editor.', 'uichemy' );
		}

		/**
		 * A request value (GET, then POST).
		 *
		 * @param string $name Name.
		 * @return string
		 */
		private static function req( $name ) {
			// phpcs:disable WordPress.Security.NonceVerification -- Read-only routing; the editors' own nonces guard their writes.
			if ( isset( $_GET[ $name ] ) && is_scalar( $_GET[ $name ] ) ) {
				return sanitize_text_field( wp_unslash( (string) $_GET[ $name ] ) );
			}
			if ( isset( $_POST[ $name ] ) && is_scalar( $_POST[ $name ] ) ) {
				return sanitize_text_field( wp_unslash( (string) $_POST[ $name ] ) );
			}
			// phpcs:enable
			return '';
		}

		/**
		 * A request value (GET, then POST), or null when the request does not carry it at all
		 * (an empty value is sent: '').
		 *
		 * @param string $name Name.
		 * @return string|null
		 */
		private static function sent( $name ) {
			// phpcs:ignore WordPress.Security.NonceVerification -- Read-only routing; the editors' own nonces guard their writes.
			return ( isset( $_GET[ $name ] ) && is_scalar( $_GET[ $name ] ) ) || ( isset( $_POST[ $name ] ) && is_scalar( $_POST[ $name ] ) ) ? self::req( $name ) : null;
		}

		/**
		 * Elementor: the language of this request for a post, and whether it saves.
		 *
		 * @param int $post_id Post ID.
		 * @return array{0:string,1:bool} [ language code or '', saving ]
		 */
		private static function elementor_request( $post_id ) {
			global $pagenow;
			$post_id = (int) $post_id;
			if ( wp_doing_ajax() ) {
				if ( 'elementor_ajax' !== self::req( 'action' ) || (int) self::req( 'editor_post_id' ) !== $post_id ) {
					return array( '', false );
				}
				$lang = self::valid( $post_id, self::req( self::PARAM ) );
				// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Action names only; Elementor checks its nonce.
				$actions = isset( $_POST['actions'] ) && is_string( $_POST['actions'] ) ? json_decode( wp_unslash( $_POST['actions'] ), true ) : array();
				$saving  = false;
				foreach ( is_array( $actions ) ? $actions : array() as $item ) {
					if ( is_array( $item ) && isset( $item['action'] ) && 'save_builder' === $item['action'] ) {
						$saving = true;
					}
				}
				return array( $lang, $saving );
			}
			if ( is_admin() && 'post.php' === $pagenow && 'elementor' === self::req( 'action' ) && (int) self::req( 'post' ) === $post_id ) {
				return array( self::valid( $post_id, self::req( self::ARG ) ), false );
			}
			if ( ! is_admin() && (int) self::req( 'elementor-preview' ) === $post_id ) {
				return array( self::valid( $post_id, self::req( self::ARG ) ), false );
			}
			return array( '', false );
		}

		/**
		 * Bricks: the language remembered for a post (builder windows and saves only).
		 *
		 * @param int $post_id Post ID.
		 * @return string
		 */
		private static function bricks_lang( $post_id ) {
			$user = get_current_user_id();
			if ( $user <= 0 ) {
				return '';
			}
			$all = get_user_meta( $user, self::BRICKS_META, true );
			$row = is_array( $all ) && isset( $all[ (int) $post_id ] ) && is_array( $all[ (int) $post_id ] ) ? $all[ (int) $post_id ] : null;
			if ( ! $row || empty( $row['lang'] ) || ( (int) $row['at'] + self::BRICKS_TTL ) < time() ) {
				return '';
			}
			return self::valid( (int) $post_id, (string) $row['lang'] );
		}

		/**
		 * Bricks: the language of this request for a post, and whether it saves.
		 *
		 * @param int $post_id Post ID.
		 * @return array{0:string,1:bool}
		 */
		private static function bricks_request( $post_id ) {
			$post_id = (int) $post_id;
			if ( wp_doing_ajax() ) {
				$action = self::req( 'action' );
				if ( 0 !== strpos( $action, 'bricks_' ) || (int) self::req( 'postId' ) !== $post_id ) {
					return array( '', false );
				}
				// The builder window says which language it is open in: the menu's script adds
				// `uich_lang` to each of its calls ('' = the original). So a second builder window on
				// the same page (another language, or the original) never changes where this one
				// saves. Only a call without it falls back to the language last remembered.
				$sent = self::sent( self::PARAM );
				$lang = null === $sent ? self::bricks_lang( $post_id ) : self::valid( $post_id, $sent );
				return array( $lang, 'bricks_save_post' === $action );
			}
			$builder = function_exists( 'bricks_is_builder_main' ) && ( bricks_is_builder_main() || ( function_exists( 'bricks_is_builder_iframe' ) && bricks_is_builder_iframe() ) );
			if ( ! $builder || (int) get_queried_object_id() !== $post_id ) {
				return array( '', false );
			}
			// The builder window and its canvas carry the language in their address. Bricks reads
			// the page's elements at `wp`, before bricks_state() remembers the language (at
			// template_redirect): the remembered one was the previous visit's, so a builder opened
			// in a language showed the original's text.
			return array( self::valid( $post_id, self::req( self::ARG ) ), false );
		}

		/**
		 * Bricks' content meta keys of a page (content, and its own header and footer).
		 *
		 * @return string[]
		 */
		private static function bricks_keys() {
			$keys = array();
			foreach ( array( 'BRICKS_DB_PAGE_CONTENT', 'BRICKS_DB_PAGE_HEADER', 'BRICKS_DB_PAGE_FOOTER' ) as $name ) {
				if ( defined( $name ) ) {
					$keys[] = (string) constant( $name );
				}
			}
			return $keys ? $keys : array( '_bricks_page_content_2' );
		}

		/*
		-------------------------------------------------------------------
		 * Writing translations in, reading them out.
		 * -----------------------------------------------------------------
		 */

		/**
		 * A post's visible translations in a language, read fresh.
		 *
		 * @param int    $post_id Post ID.
		 * @param string $lang    Language code.
		 * @return array<string,string>
		 */
		private static function values( $post_id, $lang ) {
			Uich_L10n_Units::forget( 'post', array( (int) $post_id ), (string) $lang );
			return Uich_L10n_Units::values( 'post', (int) $post_id, (string) $lang );
		}

		/**
		 * Composer sections of an Elementor tree, in place: callback( &$settings, $uid ).
		 *
		 * @param array    $elements Elements.
		 * @param callable $cb       Callback.
		 * @return void
		 */
		private static function walk_elementor( array &$elements, $cb ) {
			foreach ( $elements as &$el ) {
				if ( ! is_array( $el ) ) {
					continue;
				}
				if ( function_exists( 'uichemy_is_composer_widget_node' ) && uichemy_is_composer_widget_node( $el ) && isset( $el['id'], $el['settings']['raw_html'] ) && is_string( $el['settings']['raw_html'] ) ) {
					$cb( $el['settings'], (string) $el['id'] );
				}
				if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
					self::walk_elementor( $el['elements'], $cb );
				}
			}
			unset( $el );
		}

		/**
		 * An Elementor tree with a language's text written in.
		 *
		 * @param array                $tree   Decoded `_elementor_data`.
		 * @param array<string,string> $values Translations.
		 * @return array
		 */
		public static function elementor_tree( array $tree, array $values ) {
			// Even with no translation yet, the sections are marked (section_in()).
			self::walk_elementor(
				$tree,
				function ( &$settings, $uid ) use ( $values ) {
					$settings['raw_html'] = self::section_in( (string) $settings['raw_html'], $values, $uid );
					// The widget's "Text N" fields (slot_N) are what it renders: they follow the
					// section's text, so a language's text never stays in them (and the page's comes
					// back with the page's markup on a save in a language).
					if ( class_exists( 'UiChemy_Composer_Renderer' ) && method_exists( 'UiChemy_Composer_Renderer', 'slot_texts' ) ) {
						$plain = Uich_L10n_Section_Units::unmark( (string) $settings['raw_html'] );
						foreach ( UiChemy_Composer_Renderer::slot_texts( $plain ) as $n => $text ) {
							if ( null === $text ) {
								continue;
							}
							// A text slot, and a link's own text field.
							foreach ( array( "slot_{$n}", "slot_{$n}_link_text" ) as $field ) {
								if ( array_key_exists( $field, $settings ) ) {
									$settings[ $field ] = $text;
								}
							}
						}
						if ( method_exists( 'UiChemy_Composer_Renderer', 'slot_alts' ) ) {
							foreach ( UiChemy_Composer_Renderer::slot_alts( $plain ) as $n => $alt ) {
								if ( array_key_exists( "slot_{$n}_image_alt", $settings ) ) {
									$settings[ "slot_{$n}_image_alt" ] = $alt; // An image's alt field.
								}
							}
						}
					}
				}
			);
			// The builder's own widgets: their text controls show the language's text.
			return class_exists( 'Uich_L10n_Elementor_Data' ) ? Uich_L10n_Elementor_Data::translate( $tree, $values ) : $tree;
		}

		/**
		 * The units of an Elementor tree (Composer sections and Elementor's own widgets).
		 *
		 * @param array $tree Decoded `_elementor_data`.
		 * @return array<string,string>
		 */
		public static function elementor_units( array $tree ) {
			$out = array();
			self::walk_elementor(
				$tree,
				function ( &$settings, $uid ) use ( &$out ) {
					$out += Uich_L10n_Section_Units::units( $uid, (string) $settings['raw_html'] );
				}
			);
			// Elementor's own widgets are translated in the Multilingual screen only: an editor
			// opened in a language shows their translations, never stores an edit of them.
			return $out;
		}

		/**
		 * Composer blocks of a parsed block list, in place: callback( &$settings, $uid ).
		 *
		 * @param array    $blocks Blocks.
		 * @param callable $cb     Callback.
		 * @return void
		 */
		private static function walk_blocks( array &$blocks, $cb ) {
			foreach ( $blocks as &$block ) {
				if ( ! is_array( $block ) ) {
					continue;
				}
				if ( isset( $block['blockName'] ) && 'uichemy/composer' === $block['blockName'] && isset( $block['attrs']['uid'], $block['attrs']['settings']['raw_html'] ) && is_string( $block['attrs']['settings']['raw_html'] ) ) {
					$cb( $block['attrs']['settings'], (string) $block['attrs']['uid'] );
				}
				if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
					self::walk_blocks( $block['innerBlocks'], $cb );
				}
			}
			unset( $block );
		}

		/**
		 * Block content with a language's text written in.
		 *
		 * @param string               $content post_content.
		 * @param array<string,string> $values  Translations.
		 * @return string
		 */
		public static function block_content( $content, array $values ) {
			$content = (string) $content;
			if ( '' === $content ) {
				return $content;
			}
			if ( false !== strpos( $content, 'wp:uichemy/composer' ) ) {
				$blocks  = parse_blocks( $content );
				$changed = false;
				self::walk_blocks(
					$blocks,
					function ( &$settings, $uid ) use ( $values, &$changed ) {
						$next = self::section_in( (string) $settings['raw_html'], $values, $uid );
						if ( $next !== $settings['raw_html'] ) {
							$settings['raw_html'] = $next;
							$changed              = true;
						}
					}
				);
				if ( $changed ) {
					$content = serialize_blocks( $blocks );
				}
			}
			if ( ! $values ) {
				return $content;
			}
			$content = Uich_L10n_Block_Units::apply( $content, $values );
			if ( class_exists( 'Uich_L10n_Block_Attr_Units' ) ) {
				$content = Uich_L10n_Block_Attr_Units::apply( $content, $values );
			}
			return $content;
		}

		/**
		 * The units of block content (Composer blocks, block text, text in block attributes).
		 *
		 * @param string $content post_content.
		 * @return array<string,string>
		 */
		public static function block_units( $content ) {
			$content = (string) $content;
			$out     = array();
			if ( false !== strpos( $content, 'wp:uichemy/composer' ) ) {
				$blocks = parse_blocks( $content );
				self::walk_blocks(
					$blocks,
					function ( &$settings, $uid ) use ( &$out ) {
						$out += Uich_L10n_Section_Units::units( $uid, (string) $settings['raw_html'] );
					}
				);
			}
			// Core and plugin blocks are translated in the Multilingual screen only (native_block_units()).
			return $out;
		}

		/**
		 * The texts of the blocks themselves (not Composer), by place: `blk:` and `ba:` keys.
		 *
		 * @param string $content Block content.
		 * @return array<string,string>
		 */
		private static function native_block_units( $content ) {
			$out = Uich_L10n_Block_Units::units_at( (string) $content );
			if ( class_exists( 'Uich_L10n_Block_Attr_Units' ) ) {
				$out += Uich_L10n_Block_Attr_Units::units_at( (string) $content );
			}
			return $out;
		}

		/**
		 * Block content saved in a language with the page's own text back in its blocks (not
		 * Composer): each text paired with the one the editor showed there (block_pairs()).
		 *
		 * @param string               $edited Content (Composer sections already merged).
		 * @param string               $source The page's content.
		 * @param array<string,string> $values The language's units.
		 * @return string
		 */
		private static function native_blocks_back( $edited, $source, array $values ) {
			$src = self::native_block_units( (string) $source );
			if ( ! $src ) {
				return (string) $edited;
			}
			$ed    = self::native_block_units( (string) $edited );
			$shown = self::native_block_units( self::block_content( (string) $source, $values ) );
			$pairs = array_keys( $ed ) === array_keys( $src ) ? array_combine( array_keys( $ed ), array_keys( $ed ) ) : self::block_pairs( $ed, $source, $values );
			$map   = array();
			$kept  = 0;
			foreach ( $pairs as $ek => $sk ) {
				if ( isset( $src[ $sk ] ) ) {
					$map[ $ek ] = $src[ $sk ];
					if ( isset( $shown[ $sk ] ) && ! self::same( $ed[ $ek ], $shown[ $sk ] ) ) {
						++$kept;
					}
				}
			}
			self::$native_kept = $kept;
			if ( ! $map ) {
				return (string) $edited;
			}
			$next = Uich_L10n_Block_Units::apply_at( (string) $edited, $map );
			return class_exists( 'Uich_L10n_Block_Attr_Units' ) ? Uich_L10n_Block_Attr_Units::apply_at( $next, $map ) : $next;
		}

		/**
		 * Bricks elements with a language's text written into their Composer sections.
		 *
		 * @param array                $elements Bricks elements.
		 * @param array<string,string> $values   Translations.
		 * @return array
		 */
		public static function bricks_elements( array $elements, array $values ) {
			// Even with no translation yet, the sections are marked (section_in()).
			foreach ( $elements as $i => $el ) {
				$settings = self::bricks_settings( $el );
				if ( null === $settings ) {
					continue;
				}
				$next = self::section_in( (string) $settings['raw_html'], $values, (string) $el['id'] );
				if ( $next === $settings['raw_html'] ) {
					continue;
				}
				// The element's own "Text N" fields show the slot texts: keep them in step.
				if ( class_exists( 'UiChemy_Composer_Renderer' ) && method_exists( 'UiChemy_Composer_Renderer', 'slot_texts' ) ) {
					$before = UiChemy_Composer_Renderer::slot_texts( (string) $settings['raw_html'] );
					foreach ( UiChemy_Composer_Renderer::slot_texts( $next ) as $n => $text ) {
						$field = "uichemy_slot_{$n}_text";
						if ( null !== $text && array_key_exists( $field, $el['settings'] ) && ( ! array_key_exists( $n, $before ) || $before[ $n ] !== $text ) ) {
							$elements[ $i ]['settings'][ $field ] = $text;
						}
					}
				}
				$settings['raw_html']                             = $next;
				$elements[ $i ]['settings']['uichemy_settings'] = wp_json_encode( $settings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			}
			return $elements;
		}

		/**
		 * The units of Bricks elements (their Composer sections).
		 *
		 * @param array $elements Bricks elements.
		 * @return array<string,string>
		 */
		public static function bricks_units( array $elements ) {
			$out = array();
			foreach ( $elements as $el ) {
				$settings = self::bricks_settings( $el );
				if ( null !== $settings ) {
					$out += Uich_L10n_Section_Units::units( (string) $el['id'], (string) $settings['raw_html'] );
				}
			}
			return $out;
		}

		/**
		 * A Bricks Composer element's settings, or null.
		 *
		 * @param mixed $el Element.
		 * @return array|null
		 */
		private static function bricks_settings( $el ) {
			if ( ! is_array( $el ) || ! isset( $el['id'], $el['name'], $el['settings']['uichemy_settings'] ) || 'uichemy-composer' !== $el['name'] ) {
				return null;
			}
			$settings = json_decode( (string) $el['settings']['uichemy_settings'], true );
			return is_array( $settings ) && isset( $settings['raw_html'] ) && is_string( $settings['raw_html'] ) ? $settings : null;
		}

		/**
		 * A stored meta value, unfiltered by this class.
		 *
		 * @param int    $post_id Post ID.
		 * @param string $key     Meta key.
		 * @return mixed
		 */
		private static function stored( $post_id, $key ) {
			self::$reading = true;
			try {
				return get_post_meta( (int) $post_id, (string) $key, true );
			} finally {
				self::$reading = false;
			}
		}

		/**
		 * Two texts read the same (spaces and entities aside).
		 *
		 * @param string $a Text.
		 * @param string $b Text.
		 * @return bool
		 */
		private static function same( $a, $b ) {
			$norm = function ( $s ) {
				$s = html_entity_decode( (string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				return trim( Uich_L10n_Text::replace( '/\s+/u', ' ', str_replace( "\xC2\xA0", ' ', $s ) ) );
			};
			return $norm( $a ) === $norm( $b );
		}

		/**
		 * Store what a person changed in a language, and remember the outcome for the menu.
		 *
		 * @param int                  $post_id Post ID.
		 * @param string               $lang    Language code.
		 * @param array<string,string> $shown   Units the editor opened with.
		 * @param array<string,string> $edited  Units it saved.
		 * @return array{saved:int,failed:int,structure:bool}
		 */
		public static function harvest( $post_id, $lang, array $shown, array $edited ) {
			$post_id                 = (int) $post_id;
			list( $shown, $edited ) = Uich_L10n_Section_Units::fold( $shown, $edited );
			$user    = get_current_user_id();
			$out     = array(
				'saved'     => 0,
				'failed'    => 0,
				'structure' => (bool) ( array_diff_key( $shown, $edited ) || array_diff_key( $edited, $shown ) ),
			);
			foreach ( $edited as $key => $value ) {
				if ( ! isset( $shown[ $key ] ) || self::same( $value, $shown[ $key ] ) ) {
					continue; // New in this language (not saved), or unchanged.
				}
				$res = Uich_L10n_Human::save( 'post', $post_id, (string) $lang, (string) $key, (string) $value, $user );
				if ( is_wp_error( $res ) ) {
					++$out['failed'];
				} else {
					++$out['saved'];
				}
			}
			if ( $user > 0 ) {
				set_transient(
					self::NOTE . $user . '_' . $post_id,
					array_merge(
						self::$noted[ (int) $post_id ] ?? array(), // Added earlier in this save (kept widget texts, images).
						$out,
						array(
							'lang' => (string) $lang,
							'at'   => time(),
						)
					),
					10 * MINUTE_IN_SECONDS
				);
			}
			unset( self::$noted[ (int) $post_id ] );
			Uich_L10n_Units::forget( 'post', array( $post_id ), (string) $lang );
			return $out;
		}

		/*
		-------------------------------------------------------------------
		 * Elementor and Bricks: reads and writes of the stored page.
		 * -----------------------------------------------------------------
		 */

		/**
		 * `get_post_metadata` (4): the editor reads the page in its language.
		 *
		 * @param mixed  $value   Short-circuit value.
		 * @param int    $post_id Post ID.
		 * @param string $key     Meta key.
		 * @param bool   $single  Single.
		 * @return mixed
		 */
		public static function read_meta( $value, $post_id, $key = '', $single = false ) {
			if ( null !== $value || self::$reading || '' === (string) $key || '_' !== $key[0] ) {
				return $value;
			}
			if ( '_elementor_data' === $key ) {
				list( $lang, $saving ) = self::elementor_request( (int) $post_id );
				if ( '' === $lang || $saving ) {
					return $value;
				}
				$ref = (int) $post_id . ':' . $lang;
				if ( isset( self::$memo[ $ref ] ) ) {
					return array( self::$memo[ $ref ] );
				}
				$raw  = self::stored( (int) $post_id, $key );
				$tree = is_array( $raw ) ? $raw : ( is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null );
				if ( ! is_array( $tree ) ) {
					return $value;
				}
				$next = self::elementor_tree( $tree, self::values( (int) $post_id, $lang ) );
				if ( $next === $tree ) {
					return $value;
				}
				$json = wp_json_encode( $next );
				if ( ! is_string( $json ) ) {
					return $value;
				}
				self::$memo[ $ref ] = $json;
				return array( $json );
			}
			if ( 0 === strpos( $key, '_bricks_page_' ) && in_array( $key, self::bricks_keys(), true ) ) {
				list( $lang, $saving ) = self::bricks_request( (int) $post_id );
				if ( '' === $lang || $saving ) {
					return $value;
				}
				$elements = self::stored( (int) $post_id, $key );
				if ( ! is_array( $elements ) || ! $elements ) {
					return $value;
				}
				$values = self::values( (int) $post_id, $lang );
				return array( self::bricks_native_in( self::bricks_elements( $elements, $values ), $values ) );
			}
			return $value;
		}

		/**
		 * Bricks elements as the builder shows them in a language: the builder's own elements
		 * show their texts' translations, read by their words, so the page looks as it does
		 * for a visitor there (their text is translated in the Multilingual screen; a save puts
		 * the page's own back, bricks_keep_native()).
		 *
		 * @param array                $elements Bricks elements.
		 * @param array<string,string> $values   The language's units.
		 * @return array
		 */
		private static function bricks_native_in( array $elements, array $values ) {
			if ( ! class_exists( 'Uich_L10n_Native_Html' ) ) {
				return $elements;
			}
			$texts = array();
			foreach ( $values as $key => $value ) {
				if ( 0 === strpos( (string) $key, 't:' ) && '' !== (string) $value ) {
					$texts[ (string) $key ] = (string) $value;
				}
			}
			if ( ! $texts ) {
				return $elements;
			}
			$walk = function ( $value ) use ( &$walk, $texts ) {
				if ( is_array( $value ) ) {
					foreach ( $value as $k => $v ) {
						$value[ $k ] = $walk( $v );
					}
					return $value;
				}
				if ( ! is_string( $value ) || '' === trim( $value ) || ! preg_match( '/[\p{L}\p{N}]/u', $value ) || preg_match( '#^(?:https?:|/|\#|mailto:|tel:)#i', $value ) ) {
					return $value;
				}
				return Uich_L10n_Native_Html::apply( $value, $texts );
			};
			foreach ( $elements as $i => $el ) {
				if ( ! is_array( $el ) || ! isset( $el['settings'] ) || ! is_array( $el['settings'] ) || 'uichemy-composer' === ( $el['name'] ?? '' ) ) {
					continue;
				}
				$elements[ $i ]['settings'] = $walk( $el['settings'] );
			}
			return $elements;
		}

		/**
		 * `update_post_metadata` / `add_post_metadata` (4): a save made in a language stores the
		 * changed text as translations and leaves the page as it is (reported as written).
		 *
		 * @param mixed  $check   Short-circuit value.
		 * @param int    $post_id Post ID.
		 * @param string $key     Meta key.
		 * @param mixed  $value   New value (unslashed).
		 * @return mixed
		 */
		public static function write_meta( $check, $post_id, $key = '', $value = null ) {
			if ( null !== $check || self::$writing || '' === (string) $key || '_' !== $key[0] ) {
				return $check;
			}
			$elementor = '_elementor_data' === $key;
			$bricks    = ! $elementor && 0 === strpos( $key, '_bricks_page_' ) && in_array( $key, self::bricks_keys(), true );
			if ( ! $elementor && ! $bricks ) {
				return $check;
			}
			$post_id  = (int) $post_id;
			if ( $bricks ) {
				$kept = self::bricks_revision( $post_id, $key, $value );
				if ( null !== $kept ) {
					return $kept;
				}
			}
			$autosave = wp_is_post_autosave( $post_id );
			$target   = $autosave ? (int) $autosave : $post_id;
			list( $lang, $saving ) = $elementor ? self::elementor_request( $target ) : self::bricks_request( $target );
			if ( '' === $lang && $saving && $autosave && self::lost_lang( $target, self::req( self::PARAM ) ) ) {
				return true; // An autosave in a language the page can no longer be edited in: dropped, as in any language.
			}
			if ( '' === $lang && $saving && ! $autosave && self::lost_lang( $target, self::req( self::PARAM ) ) ) {
				// The editor is still open in a language the page can no longer be edited in: its
				// text must not become the page's. Elementor answers the save with this message.
				if ( $elementor ) {
					throw new Exception( esc_html( self::lost_message() ), 409 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				}
				wp_send_json_error( array( 'message' => self::lost_message() ), 409 );
			}
			if ( '' === $lang || ! $saving ) {
				return $check;
			}
			if ( $autosave ) {
				return true; // An autosave in a language is never kept (it would read as the original).
			}
			$ref = $target . ':' . $lang . ':' . $key;
			if ( isset( self::$done[ $ref ] ) ) {
				return true;
			}
			self::$done[ $ref ] = true;
			$stored             = self::stored( $target, $key );
			$values             = self::values( $target, $lang );
			if ( $elementor ) {
				$source = is_array( $stored ) ? $stored : json_decode( (string) $stored, true );
				$edited = is_array( $value ) ? $value : json_decode( (string) $value, true );
				if ( is_array( $source ) && is_array( $edited ) ) {
					// The page's text keys as stored BEFORE this save writes anything (harvest() below
					// stores the sections' texts): on a page not read yet the list is empty, and every
					// text control of the builder's own widgets then gets its original back.
					self::$native_known = Uich_L10n_Elementor_Data::page_keys( (int) $target );
					$edited = self::remark_elementor( $edited, $source, $values );
					$shown = self::shown(
						function () use ( $source, $values ) {
							return self::elementor_units( self::elementor_tree( $source, $values ) );
						}
					);
					self::harvest( $target, $lang, $shown, self::elementor_units( $edited ) );
					// A section image changed in the language is the language's: the page keeps its own.
					$own = array();
					self::walk_elementor(
						$source,
						function ( &$settings, $uid ) use ( &$own ) {
							$own[ $uid ] = (string) $settings['raw_html'];
						}
					);
					self::walk_elementor(
						$edited,
						function ( &$settings, $uid ) use ( $own, $target, $lang ) {
							if ( isset( $own[ $uid ] ) ) {
								$settings['raw_html'] = self::take_section_images( $target, $lang, (string) $settings['raw_html'], $own[ $uid ], $uid );
							}
						}
					);
					self::$native_values = $values;
					self::$native_kept   = 0;
					$next                = self::source_elementor( $edited, $source );
					if ( self::$native_kept ) {
						self::note_add( $target, array( 'native' => self::$native_kept ) ); // Elementor's own widgets: translated in the Multilingual screen.
					}
					if ( wp_json_encode( $next ) !== wp_json_encode( $source ) ) {
						self::write_page( $target, $key, wp_slash( (string) wp_json_encode( $next ) ) );
					}
					self::store_section_images( $target );
				}
			} elseif ( is_array( $stored ) && is_array( $value ) ) {
				$value = self::remark_bricks( $value, $stored, $values );
				$shown = self::shown(
					function () use ( $stored, $values ) {
						return self::bricks_units( self::bricks_elements( $stored, $values ) );
					}
				);
				self::harvest( $target, $lang, $shown, self::bricks_units( $value ) );
				// A section image changed in the language is the language's: the page keeps its own.
				$own = array();
				foreach ( $stored as $el ) {
					$settings = self::bricks_settings( $el );
					if ( null !== $settings ) {
						$own[ (string) $el['id'] ] = (string) $settings['raw_html'];
					}
				}
				foreach ( $value as $i => $el ) {
					$settings = self::bricks_settings( $el );
					if ( null === $settings || ! isset( $own[ (string) $el['id'] ] ) ) {
						continue;
					}
					$html = self::take_section_images( $target, $lang, (string) $settings['raw_html'], $own[ (string) $el['id'] ], (string) $el['id'] );
					if ( $html !== $settings['raw_html'] ) {
						$settings['raw_html']                       = $html;
						$value[ $i ]['settings']['uichemy_settings'] = wp_json_encode( $settings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
					}
				}
				$next = self::source_bricks( $value, $stored );
				// Bricks' own elements have no translations: their text stays the original's, so a
				// language never rewrites the page every language shows. The person is told.
				list( $next, $kept ) = self::bricks_keep_native( $next, $stored, self::values( $target, $lang ) );
				if ( $kept ) {
					self::note_add( $target, array( 'native' => $kept ) );
				}
				if ( wp_json_encode( $next ) !== wp_json_encode( $stored ) ) {
					self::write_page( $target, $key, wp_slash( $next ) );
				}
				self::store_section_images( $target );
			}
			return true;
		}

		/**
		 * The Composer sections of an Elementor document saved in a language, each with the
		 * markers of the texts it showed (Uich_L10n_Section_Units::remark(): an editor that
		 * dropped them).
		 *
		 * @param array                $edited The document as the editor saved it.
		 * @param array                $source The page as stored.
		 * @param array<string,string> $values The language's units.
		 * @return array
		 */
		private static function remark_elementor( array $edited, array $source, array $values ) {
			$own = array();
			self::walk_elementor(
				$source,
				function ( &$settings, $uid ) use ( &$own ) {
					$own[ $uid ] = (string) $settings['raw_html'];
				}
			);
			self::walk_elementor(
				$edited,
				function ( &$settings, $uid ) use ( $own, $values ) {
					if ( isset( $own[ $uid ] ) ) {
						$settings['raw_html'] = Uich_L10n_Section_Units::remark( (string) $settings['raw_html'], $own[ $uid ], $values );
					}
				}
			);
			return $edited;
		}

		/**
		 * The same for the Composer blocks of block content.
		 *
		 * @param string               $edited Block content the editor sent.
		 * @param string               $source The page's stored content.
		 * @param array<string,string> $values The language's units.
		 * @return string
		 */
		private static function remark_blocks( $edited, $source, array $values ) {
			if ( false === strpos( (string) $edited, 'wp:uichemy/composer' ) ) {
				return (string) $edited;
			}
			$own    = array();
			$stored = parse_blocks( (string) $source );
			self::walk_blocks(
				$stored,
				function ( &$settings, $uid ) use ( &$own ) {
					$own[ $uid ] = (string) $settings['raw_html'];
				}
			);
			$blocks  = parse_blocks( (string) $edited );
			$changed = false;
			self::walk_blocks(
				$blocks,
				function ( &$settings, $uid ) use ( $own, $values, &$changed ) {
					if ( isset( $own[ $uid ] ) ) {
						$html = Uich_L10n_Section_Units::remark( (string) $settings['raw_html'], $own[ $uid ], $values );
						if ( $html !== $settings['raw_html'] ) {
							$settings['raw_html'] = $html;
							$changed              = true;
						}
					}
				}
			);
			return $changed ? serialize_blocks( $blocks ) : (string) $edited;
		}

		/**
		 * The same for Bricks elements.
		 *
		 * @param array                $edited Elements as the builder saved them.
		 * @param array                $stored Elements as stored.
		 * @param array<string,string> $values The language's units.
		 * @return array
		 */
		private static function remark_bricks( array $edited, array $stored, array $values ) {
			$own = array();
			foreach ( $stored as $el ) {
				$settings = self::bricks_settings( $el );
				if ( null !== $settings ) {
					$own[ (string) $el['id'] ] = (string) $settings['raw_html'];
				}
			}
			foreach ( $edited as $i => $el ) {
				$settings = self::bricks_settings( $el );
				if ( null === $settings || ! isset( $own[ (string) $el['id'] ] ) ) {
					continue;
				}
				$html = Uich_L10n_Section_Units::remark( (string) $settings['raw_html'], $own[ (string) $el['id'] ], $values );
				if ( $html !== $settings['raw_html'] ) {
					$settings['raw_html']                        = $html;
					$edited[ $i ]['settings']['uichemy_settings'] = wp_json_encode( $settings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
				}
			}
			return $edited;
		}

		/**
		 * An Elementor document edited in a language, with the original's text written back into
		 * every text it still has: its styles, classes, attributes and structure are the person's.
		 *
		 * @param array $edited The document as the editor saved it (the language's text).
		 * @param array $source The page as stored (the original's text).
		 * @return array
		 */
		public static function source_elementor( array $edited, array $source ) {
			$was             = self::$restoring;
			self::$restoring = true;
			try {
				$next = self::elementor_tree( $edited, self::elementor_units( $source ) );
				if ( class_exists( 'Uich_L10n_Elementor_Data' ) ) {
					// Elementor's own widgets: the page's text back in every text control Elementor
					// declares (any widget, repeater items, atomic text props); a text a person
					// typed here is counted and not kept. Every other setting stays as edited.
					$kept              = 0;
					$next              = Uich_L10n_Elementor_Data::restore( $next, $source, self::$native_values, $kept, self::$native_known );
					self::$native_kept = $kept;
				}
				return self::elementor_keep_slots( $next, $source );
			} finally {
				self::$restoring = $was;
			}
		}

		/**
		 * A UiChemy widget saved in a language keeps the page's own "Text N" fields (slot_N,
		 * its link text, image and alt…): the widget renders them over its markup, so a
		 * language's text or image left in them would show on the page in every language. The
		 * language's text was taken from the markup, its image is that language's override.
		 *
		 * @param array $edited Elementor tree as it will be stored.
		 * @param array $source The stored tree.
		 * @return array
		 */
		private static function elementor_keep_slots( array $edited, array $source ) {
			$was  = array();
			$find = function ( array $nodes ) use ( &$find, &$was ) {
				foreach ( $nodes as $node ) {
					if ( is_array( $node ) && isset( $node['id'], $node['widgetType'] ) && 'uichemy-composer' === $node['widgetType'] ) {
						$was[ (string) $node['id'] ] = isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : array();
					}
					if ( is_array( $node ) && ! empty( $node['elements'] ) && is_array( $node['elements'] ) ) {
						$find( $node['elements'] );
					}
				}
			};
			$find( $source );
			$put = function ( array $nodes ) use ( &$put, $was ) {
				foreach ( $nodes as $i => $node ) {
					if ( is_array( $node ) && isset( $node['id'], $node['widgetType'], $was[ (string) $node['id'] ] ) && 'uichemy-composer' === $node['widgetType'] && isset( $node['settings'] ) && is_array( $node['settings'] ) ) {
						$own = $was[ (string) $node['id'] ];
						foreach ( array_keys( $node['settings'] ) as $key ) {
							if ( preg_match( '/^slot_\d+(?:_|$)/', (string) $key ) && ! array_key_exists( $key, $own ) ) {
								unset( $nodes[ $i ]['settings'][ $key ] );
							}
						}
						foreach ( $own as $key => $value ) {
							if ( preg_match( '/^slot_\d+(?:_|$)/', (string) $key ) ) {
								$nodes[ $i ]['settings'][ $key ] = $value;
							}
						}
					}
					if ( is_array( $node ) && ! empty( $node['elements'] ) && is_array( $node['elements'] ) ) {
						$nodes[ $i ]['elements'] = $put( $node['elements'] );
					}
				}
				return $nodes;
			};
			return $put( $edited );
		}

		/**
		 * The same for Bricks elements.
		 *
		 * @param array $edited Elements as the builder saved them.
		 * @param array $source Elements as stored.
		 * @return array
		 */
		public static function source_bricks( array $edited, array $source ) {
			$was             = self::$restoring;
			self::$restoring = true;
			try {
				return self::bricks_elements( $edited, self::bricks_units( $source ) );
			} finally {
				self::$restoring = $was;
			}
		}

		/**
		 * The element being restored (bricks_keep_native()), and the language's text keys.
		 *
		 * @var string
		 */
		private static $bricks_name = '';

		/**
		 * Text keys the language shows (bricks_keep_native()).
		 *
		 * @var array<string,bool>
		 */
		private static $bricks_known = array();

		/**
		 * Text settings of Bricks' own elements (heading, text, button, list…): what a person reads.
		 */
		const BRICKS_TEXT_KEYS = array( 'text', 'content', 'title', 'subtitle', 'label', 'description', 'placeholder', 'caption', 'prefix', 'suffix', 'buttonText', 'submitButtonText', 'successMessage', 'tooltip' );

		/**
		 * Bricks elements saved in a language, with the text of Bricks' own elements (not UiChemy
		 * sections) put back to the page's: those elements have no translations yet, so the edit
		 * would otherwise become every language's text. An element added in the language keeps
		 * its text (it is new to the page); styles, classes and structure are the person's.
		 *
		 * @param array $edited Elements as the builder saved them.
		 * @param array $source Elements as stored.
		 * @return array{0:array,1:int} The elements, and how many texts were put back.
		 */
		public static function bricks_keep_native( array $edited, array $source, array $values = array() ) {
			$was = array();
			foreach ( $source as $el ) {
				if ( is_array( $el ) && isset( $el['id'] ) ) {
					$was[ (string) $el['id'] ] = $el;
				}
			}
			// What the builder showed: the page's elements with their texts' translations.
			$shown = array();
			foreach ( $values ? self::bricks_native_in( $source, $values ) : $source as $el ) {
				if ( is_array( $el ) && isset( $el['id'] ) ) {
					$shown[ (string) $el['id'] ] = $el;
				}
			}
			$kept = 0;
			// The texts this language shows (their keys): a setting Bricks declares as text (an
			// image's custom caption, a form label) is the page's text when its words are one of them.
			self::$bricks_known = array();
			foreach ( array_keys( $values ) as $vkey ) {
				if ( preg_match( '/^t:([0-9a-f]{12})/', (string) $vkey, $m ) ) {
					self::$bricks_known[ 't:' . $m[1] ] = true;
				}
			}
			foreach ( $edited as $i => $el ) {
				if ( ! is_array( $el ) || ! isset( $el['id'], $el['name'] ) || 'uichemy-composer' === $el['name'] || ! isset( $was[ (string) $el['id'] ] ) ) {
					continue;
				}
				self::$bricks_name = (string) $el['name'];
				$before = isset( $was[ (string) $el['id'] ]['settings'] ) && is_array( $was[ (string) $el['id'] ]['settings'] ) ? $was[ (string) $el['id'] ]['settings'] : array();
				$seen   = isset( $shown[ (string) $el['id'] ]['settings'] ) && is_array( $shown[ (string) $el['id'] ]['settings'] ) ? $shown[ (string) $el['id'] ]['settings'] : $before;
				$now    = isset( $el['settings'] ) && is_array( $el['settings'] ) ? $el['settings'] : array();
				$next   = $now;
				// Text settings are the page's: every text, and every list, accordion and tab item
				// with text, as the page has them. Design settings (tag, icon, link, styles) stay.
				foreach ( $now as $key => $value ) {
					if ( ! self::bricks_text_setting( $key, $value ) && ! ( array_key_exists( $key, $before ) && self::bricks_text_setting( $key, $before[ $key ] ) ) ) {
						continue;
					}
					if ( ! array_key_exists( $key, $before ) ) {
						if ( self::bricks_has_text( $value ) ) {
							unset( $next[ $key ] );
							++$kept;
						}
						continue;
					}
					if ( $value !== $before[ $key ] ) {
						$kept         += self::bricks_changed( $value, array_key_exists( $key, $seen ) ? $seen[ $key ] : $before[ $key ] );
						$next[ $key ] = $before[ $key ];
					}
				}
				foreach ( $before as $key => $value ) {
					if ( self::bricks_text_setting( $key, $value ) && ! array_key_exists( $key, $now ) ) {
						$next[ $key ] = $value; // Emptied in the language: the page keeps its own.
						$kept        += self::bricks_has_text( $value ) ? 1 : 0;
					}
				}
				$edited[ $i ]['settings'] = $next;
			}
			return array( $edited, $kept );
		}

		/**
		 * Whether a Bricks setting is text: a text key (self::BRICKS_TEXT_KEYS), or a list of
		 * items (accordion, tabs, list) whose items have one.
		 *
		 * @param string|int $key   Setting key.
		 * @param mixed      $value Setting value.
		 * @return bool
		 */
		private static function bricks_text_setting( $key, $value ) {
			if ( '_' === substr( (string) $key, 0, 1 ) ) {
				return false; // Bricks' style settings.
			}
			if ( in_array( (string) $key, self::BRICKS_TEXT_KEYS, true ) ) {
				return true;
			}
			// Any other control Bricks declares as text (text, textarea, editor) whose words the page
			// shows translated: `captionCustom`, a form's field label… (a form's e-mail address is not).
			if ( is_string( $value ) && '' !== self::$bricks_name && self::$bricks_known && class_exists( '\Bricks\Elements' ) && class_exists( 'Uich_L10n_Elementor_Data' ) ) {
				$controls = \Bricks\Elements::get_element( array( 'name' => self::$bricks_name ), 'controls' );
				$type     = is_array( $controls ) && isset( $controls[ $key ]['type'] ) ? (string) $controls[ $key ]['type'] : '';
				if ( in_array( $type, array( 'text', 'textarea', 'editor' ), true ) && Uich_L10n_Elementor_Data::is_page_text( $value, self::$bricks_known ) ) {
					return true;
				}
			}
			if ( ! is_array( $value ) ) {
				return false;
			}
			foreach ( $value as $item ) {
				if ( is_array( $item ) && array_intersect( array_keys( $item ), self::BRICKS_TEXT_KEYS ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Whether a Bricks setting value holds words (a letter or digit in some string of it).
		 *
		 * @param mixed $value Setting value.
		 * @return bool
		 */
		private static function bricks_has_text( $value ) {
			if ( is_array( $value ) ) {
				foreach ( $value as $v ) {
					if ( self::bricks_has_text( $v ) ) {
						return true;
					}
				}
				return false;
			}
			return is_string( $value ) && (bool) preg_match( '/[\p{L}\p{N}]/u', wp_strip_all_tags( $value ) );
		}

		/**
		 * How many texts of a Bricks setting a person changed from what the builder showed.
		 *
		 * @param mixed $now  Saved value.
		 * @param mixed $seen Shown value.
		 * @return int
		 */
		private static function bricks_changed( $now, $seen ) {
			if ( is_array( $now ) && is_array( $seen ) ) {
				$n = 0;
				foreach ( $now as $k => $v ) {
					$n += array_key_exists( $k, $seen ) ? self::bricks_changed( $v, $seen[ $k ] ) : ( self::bricks_has_text( $v ) ? 1 : 0 );
				}
				foreach ( $seen as $k => $v ) {
					$n += ! array_key_exists( $k, $now ) && self::bricks_has_text( $v ) ? 1 : 0;
				}
				return $n;
			}
			if ( is_array( $now ) || is_array( $seen ) ) {
				return 1;
			}
			return (string) $now !== (string) $seen && ( self::bricks_has_text( $now ) || self::bricks_has_text( $seen ) ) ? 1 : 0;
		}

		/**
		 * A Bricks revision or autosave written while the builder is in a language (Bricks copies
		 * the elements it saves into a revision, and autosaves them every minute). It gets the
		 * page's version, as the page itself does (the original's text, the person's design):
		 * otherwise the language's text sat in the revision, and restoring it from the
		 * Revisions panel, or from Bricks' "autosave" notice, put it on the page for every
		 * language. Translations are only taken from the save itself.
		 *
		 * @param int    $post_id Post ID being written (a revision or autosave, or not).
		 * @param string $key     Meta key.
		 * @param mixed  $value   Elements (unslashed).
		 * @return bool|null True when written here, null when this is not such a write.
		 */
		private static function bricks_revision( $post_id, $key, $value ) {
			$parent = (int) wp_is_post_revision( (int) $post_id );
			if ( $parent <= 0 ) {
				return null;
			}
			list( $lang ) = self::bricks_request( $parent );
			if ( '' === $lang || ! is_array( $value ) ) {
				return null;
			}
			$stored = self::stored( $parent, $key );
			if ( ! is_array( $stored ) ) {
				return null;
			}
			$value         = self::remark_bricks( $value, $stored, self::values( $parent, $lang ) ); // Which source text each text was.
			list( $next ) = self::bricks_keep_native( self::source_bricks( $value, $stored ), $stored, self::values( $parent, $lang ) );
			self::$writing = true;
			try {
				update_metadata( 'post', (int) $post_id, (string) $key, wp_slash( $next ) );
			} finally {
				self::$writing = false;
			}
			return true;
		}

		/**
		 * Add to the note the language menu shows after a save (see harvest()).
		 *
		 * @param int   $post_id Post ID.
		 * @param array $add     Fields to add.
		 * @return void
		 */
		private static function note_add( $post_id, array $add ) {
			$user = get_current_user_id();
			if ( $user <= 0 ) {
				return;
			}
			$key                           = self::NOTE . $user . '_' . (int) $post_id;
			$note                          = get_transient( $key );
			self::$noted[ (int) $post_id ] = array_merge( self::$noted[ (int) $post_id ] ?? array(), $add );
			set_transient( $key, array_merge( is_array( $note ) ? $note : array(), $add ), 10 * MINUTE_IN_SECONDS );
		}

		/**
		 * The same for block content (Composer blocks, block text, text in block attributes).
		 *
		 * @param string               $edited post_content as the editor saved it.
		 * @param string               $source post_content as stored.
		 * @param array<string,string> $values The language's translations (to match what the editor showed).
		 * @return string
		 */
		public static function source_blocks( $edited, $source, array $values = array() ) {
			$was             = self::$restoring;
			self::$restoring = true;
			try {
				return self::source_blocks_now( $edited, $source, $values );
			} finally {
				self::$restoring = $was;
			}
		}

		/**
		 * Body of source_blocks().
		 *
		 * @param string               $edited post_content as the editor saved it.
		 * @param string               $source post_content as stored.
		 * @param array<string,string> $values The language's translations.
		 * @return string
		 */
		private static function source_blocks_now( $edited, $source, array $values ) {
			$out = (string) $edited;
			// Composer sections: each text the server paired (remark_blocks()) gets the page's text.
			$src = self::block_units( (string) $source );
			if ( $src ) {
				$map = array();
				foreach ( self::block_units( $out ) as $key => $value ) {
					$base = Uich_L10n_Unit_Key::text_base( (string) $key );
					if ( isset( $src[ $key ] ) || isset( $src[ $base ] ) ) {
						$map[ $key ] = isset( $src[ $key ] ) ? $src[ $key ] : $src[ $base ];
					}
				}
				if ( $map ) {
					$composer = array();
					foreach ( $map as $key => $value ) {
						$composer[ $key ] = $value;
					}
					$blocks  = parse_blocks( $out );
					$changed = false;
					self::walk_blocks(
						$blocks,
						function ( &$settings, $uid ) use ( $composer, &$changed ) {
							$next = self::section_in( (string) $settings['raw_html'], $composer, $uid );
							if ( $next !== $settings['raw_html'] ) {
								$settings['raw_html'] = $next;
								$changed              = true;
							}
						}
					);
					$out = $changed ? serialize_blocks( $blocks ) : $out;
				}
			}
			// The blocks' own texts: the page's, in every place (they are not edited here).
			return self::native_blocks_back( $out, (string) $source, $values );
		}

		/**
		 * Whether a unit key names its block by the block's own key (`blk:{key}.{i}`).
		 *
		 * @param string $key Unit key.
		 * @return bool
		 */
		private static function keyed( $key ) {
			$parsed = Uich_L10n_Unit_Key::parse( (string) $key );
			return $parsed && 'blk' === $parsed['kind'] && ! empty( $parsed['block'] );
		}

		/**
		 * Which of the page's texts each text of an edited block content is, when blocks were
		 * added, deleted or moved (position keys are places: `blk:n`). A Composer section's
		 * key and a keyed block's key (`blk:{key}.{i}`) stay; the others are matched in order
		 * by what they read (the language's text or the original's), and a run of changed texts
		 * between two matches pairs up when both sides have as many. A text with no pair is new.
		 *
		 * @param array<string,string> $edited Units of the edited content.
		 * @param string               $source Stored content.
		 * @param array<string,string> $values The language's translations.
		 * @return array<string,string> Edited key => stored key.
		 */
		private static function block_pairs( array $edited, $source, array $values ) {
			$src   = self::native_block_units( (string) $source );
			$shown = self::native_block_units( self::block_content( (string) $source, $values ) );
			$pairs = array();
			$ek    = array();
			$sk    = array();
			foreach ( $edited as $key => $v ) {
				if ( 0 === strpos( (string) $key, 't:' ) ) {
					// A Composer text names its source text itself (editor marker); its heading aside.
					$base = Uich_L10n_Unit_Key::text_base( (string) $key );
					if ( isset( $src[ $key ] ) || isset( $src[ $base ] ) ) {
						$pairs[ $key ] = isset( $src[ $key ] ) ? $key : $base;
					}
				} elseif ( self::keyed( (string) $key ) ) {
					if ( isset( $src[ $key ] ) ) {
						$pairs[ $key ] = $key;
					}
				} else {
					$ek[] = (string) $key;
				}
			}
			$used = array_flip( $pairs );
			foreach ( $shown as $key => $v ) {
				// A keyed block the edited content does not name by its key (an editor that loaded
				// the page before it was keyed) is matched by what it reads, like a position.
				if ( 0 !== strpos( (string) $key, 't:' ) && ! isset( $used[ (string) $key ] ) ) {
					$sk[] = (string) $key;
				}
			}
			$n = count( $ek );
			$m = count( $sk );
			if ( ! $n || ! $m || $n * $m > 250000 ) {
				return $pairs;
			}
			$eq = function ( $i, $j ) use ( $ek, $sk, $edited, $shown, $src ) {
				return self::same( $edited[ $ek[ $i ] ], $shown[ $sk[ $j ] ] ) || ( isset( $src[ $sk[ $j ] ] ) && self::same( $edited[ $ek[ $i ] ], $src[ $sk[ $j ] ] ) );
			};
			// Longest common run of matching texts, then a walk along it.
			$lcs = array_fill( 0, $n + 1, array_fill( 0, $m + 1, 0 ) );
			for ( $i = $n - 1; $i >= 0; $i-- ) {
				for ( $j = $m - 1; $j >= 0; $j-- ) {
					$lcs[ $i ][ $j ] = $eq( $i, $j ) ? $lcs[ $i + 1 ][ $j + 1 ] + 1 : max( $lcs[ $i + 1 ][ $j ], $lcs[ $i ][ $j + 1 ] );
				}
			}
			$gap_e = array();
			$gap_s = array();
			$flush = function () use ( &$gap_e, &$gap_s, &$pairs, $edited, $shown, $src ) {
				if ( $gap_e && count( $gap_e ) === count( $gap_s ) ) {
					foreach ( $gap_e as $x => $key ) {
						$pairs[ $key ] = $gap_s[ $x ];
					}
				} elseif ( $gap_e && $gap_s ) {
					// Blocks removed or added around a changed text: each text goes with the
					// block whose words are closest (40% alike at least), in page order.
					$from = 0;
					foreach ( $gap_e as $key ) {
						$best = -1;
						$top  = 40.0;
						$said = wp_strip_all_tags( (string) $edited[ $key ] );
						for ( $y = $from, $c = count( $gap_s ); $y < $c; $y++ ) {
							foreach ( array( $shown[ $gap_s[ $y ] ] ?? '', $src[ $gap_s[ $y ] ] ?? '' ) as $was ) {
								similar_text( $said, wp_strip_all_tags( (string) $was ), $pct );
								if ( $pct >= $top ) {
									$top  = $pct;
									$best = $y;
								}
							}
						}
						if ( $best >= 0 ) {
							$pairs[ $key ] = $gap_s[ $best ];
							$from          = $best + 1;
						}
					}
				}
				$gap_e = array();
				$gap_s = array();
			};
			$i = 0;
			$j = 0;
			while ( $i < $n && $j < $m ) {
				if ( $eq( $i, $j ) ) {
					$flush();
					$pairs[ $ek[ $i ] ] = $sk[ $j ];
					++$i;
					++$j;
				} elseif ( $lcs[ $i + 1 ][ $j ] >= $lcs[ $i ][ $j + 1 ] ) {
					$gap_e[] = $ek[ $i++ ];
				} else {
					$gap_s[] = $sk[ $j++ ];
				}
			}
			while ( $i < $n ) {
				$gap_e[] = $ek[ $i++ ];
			}
			while ( $j < $m ) {
				$gap_s[] = $sk[ $j++ ];
			}
			$flush();
			return $pairs;
		}

		/**
		 * The same for one Composer section's raw_html.
		 *
		 * @param string $edited raw_html as the editor saved it.
		 * @param string $source raw_html as stored.
		 * @param string $uid    Section uid.
		 * @return string
		 */
		public static function source_section( $edited, $source, $uid ) {
			$units = Uich_L10n_Section_Units::units( (string) $uid, (string) $source );
			return Uich_L10n_Section_Units::unmark( $units ? Uich_L10n_Section_Units::apply( (string) $edited, $units, (string) $uid ) : (string) $edited );
		}

		/**
		 * A Composer section's markup in a language, as every editor shows it: its texts
		 * translated, and its images replaced there (Uich_L10n_Overrides::section_images_in()).
		 * With the page's own units as $values (a save merged back), only the texts change.
		 *
		 * @param string $html   Section markup.
		 * @param array  $values Units: key => value.
		 * @param string $uid    Section uid.
		 * @return string
		 */
		private static function section_in( $html, array $values, $uid ) {
			if ( self::$restoring ) {
				// A save merged back: the original's text, and no marker reaches the page.
				return Uich_L10n_Section_Units::unmark( Uich_L10n_Section_Units::apply( (string) $html, $values, (string) $uid ) );
			}
			// The editor gets the page's markup with the language's texts, nothing added. Only the
			// server's own reading of what it showed (shown()) names each text by its source.
			$html = Uich_L10n_Section_Units::apply( self::$marking ? Uich_L10n_Section_Units::mark( (string) $html ) : (string) $html, $values, (string) $uid );
			return class_exists( 'Uich_L10n_Overrides' ) ? Uich_L10n_Overrides::section_images_in( $html, (string) $uid, $values ) : $html;
		}

		/**
		 * The images a person changed in a language in Composer sections, keyed by section:
		 * the markup with the page's images back (Uich_L10n_Overrides::take_section_images()).
		 * The replacements wait in self::$section_images until store_section_images().
		 *
		 * @param int    $post_id Post ID.
		 * @param string $lang    Language code.
		 * @param string $edited  Markup the editor saved.
		 * @param string $source  The page's markup of that section.
		 * @param string $uid     Section uid.
		 * @return string
		 */
		private static function take_section_images( $post_id, $lang, $edited, $source, $uid ) {
			if ( ! class_exists( 'Uich_L10n_Overrides' ) ) {
				return (string) $edited;
			}
			list( $html, $changes ) = Uich_L10n_Overrides::take_section_images( (string) $edited, (string) $source, (string) $uid, self::values( (int) $post_id, (string) $lang ) );
			if ( $changes ) {
				self::$section_images[ (int) $post_id ][ (string) $lang ][ (string) $uid ] = $changes;
			}
			return $html;
		}

		/**
		 * take_section_images() for every Composer block of block content saved in a language.
		 *
		 * @param int    $post_id Post ID.
		 * @param string $lang    Language code.
		 * @param string $edited  Block content the editor sent.
		 * @param string $source  The page's stored content.
		 * @return string
		 */
		private static function take_block_section_images( $post_id, $lang, $edited, $source ) {
			// The section markup sits in the block's JSON (`<` written as <): only the block name is looked for.
			if ( false === strpos( (string) $edited, 'wp:uichemy/composer' ) ) {
				return (string) $edited;
			}
			$own    = array();
			$stored = parse_blocks( (string) $source );
			self::walk_blocks(
				$stored,
				function ( &$settings, $uid ) use ( &$own ) {
					$own[ $uid ] = (string) $settings['raw_html'];
				}
			);
			$blocks  = parse_blocks( (string) $edited );
			$changed = false;
			self::walk_blocks(
				$blocks,
				function ( &$settings, $uid ) use ( $own, $post_id, $lang, &$changed ) {
					if ( isset( $own[ $uid ] ) ) {
						$html = self::take_section_images( $post_id, $lang, (string) $settings['raw_html'], $own[ $uid ], $uid );
						if ( $html !== $settings['raw_html'] ) {
							$settings['raw_html'] = $html;
							$changed              = true;
						}
					}
				}
			);
			return $changed ? serialize_blocks( $blocks ) : (string) $edited;
		}

		/**
		 * Store the image replacements take_section_images() found for a post (once its save
		 * went through).
		 *
		 * @param int $post_id Post ID.
		 * @return void
		 */
		private static function store_section_images( $post_id ) {
			if ( empty( self::$section_images[ (int) $post_id ] ) || ! class_exists( 'Uich_L10n_Overrides' ) ) {
				return;
			}
			$all = self::$section_images[ (int) $post_id ];
			unset( self::$section_images[ (int) $post_id ] );
			foreach ( $all as $lang => $by_uid ) {
				foreach ( $by_uid as $uid => $changes ) {
					Uich_L10n_Overrides::store_section_images( (int) $post_id, (string) $lang, (string) $uid, $changes, get_current_user_id() );
				}
			}
		}

		/**
		 * Write the design part of a save in a language to the page (every language has it).
		 *
		 * @param int    $post_id Post ID.
		 * @param string $key     Meta key.
		 * @param mixed  $value   Value (slashed).
		 * @return void
		 */
		private static function write_page( $post_id, $key, $value ) {
			self::$writing = true;
			try {
				update_metadata( 'post', (int) $post_id, (string) $key, $value );
			} finally {
				self::$writing = false;
			}
			self::$changed[ (int) $post_id ] = true;
			self::$memo                      = array();
		}

		/**
		 * `wp_insert_post_data` (99): a save made in a language in Elementor or Bricks never
		 * changes the page's title, text, excerpt or address.
		 *
		 * @param array $data    Post data (slashed).
		 * @param array $postarr Input.
		 * @return array
		 */
		public static function keep_post( $data, $postarr ) {
			$id = isset( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;
			if ( $id <= 0 || ! wp_doing_ajax() ) {
				return $data;
			}
			list( $lang, $saving ) = self::elementor_request( $id );
			$any                   = $saving;
			if ( '' === $lang ) {
				list( $lang, $saving ) = self::bricks_request( $id );
				$any                   = $any || $saving;
			}
			if ( '' === $lang && $any && self::lost_lang( $id, self::req( self::PARAM ) ) ) {
				// A language it can no longer be saved in (write_meta() refuses the save): the page keeps its own too.
				$lang   = (string) self::req( self::PARAM );
				$saving = true;
			}
			if ( '' === $lang || ! $saving ) {
				return $data;
			}
			$post = get_post( $id );
			if ( $post instanceof WP_Post ) {
				foreach ( array( 'post_title', 'post_content', 'post_excerpt', 'post_name' ) as $field ) {
					$data[ $field ] = wp_slash( $post->$field );
				}
			}
			return $data;
		}

		/**
		 * `wp_save_post_revision_post_has_changed` (99): a save made in a language in Elementor
		 * or Bricks left the page as it was, so it makes no revision of it.
		 *
		 * @param bool    $changed  Whether the post changed.
		 * @param WP_Post $last     Last revision.
		 * @param WP_Post $post     Post.
		 * @return bool
		 */
		public static function no_revision( $changed, $last = null, $post = null ) {
			if ( ! $changed || ! $post instanceof WP_Post ) {
				return $changed;
			}
			if ( isset( self::$changed[ (int) $post->ID ] ) ) {
				return $changed; // The page itself changed (design, structure): keep a revision.
			}
			if ( isset( self::$rest_saving[ (int) $post->ID ] ) ) {
				return false;
			}
			if ( ! wp_doing_ajax() ) {
				return $changed;
			}
			list( $lang, $saving ) = self::elementor_request( (int) $post->ID );
			if ( '' === $lang ) {
				list( $lang, $saving ) = self::bricks_request( (int) $post->ID );
			}
			return ( '' !== $lang && $saving ) ? false : $changed;
		}

		/**
		 * `wp_save_post_revision_check_for_changes` (99): in a language, WordPress compares before
		 * making a revision (Elementor asks it not to), so no_revision() is asked.
		 *
		 * @param bool    $check Whether to compare.
		 * @param WP_Post $last  Last revision.
		 * @param WP_Post $post  Post.
		 * @return bool
		 */
		public static function check_revision( $check, $last = null, $post = null ) {
			return ( ! $check && $post instanceof WP_Post && ! self::no_revision( true, $last, $post ) ) ? true : $check;
		}

		/**
		 * `elementor/document/urls/preview`: the editor's preview frame reads the same language.
		 *
		 * @param string $url      Preview frame address.
		 * @param object $document Document.
		 * @return string
		 */
		public static function elementor_preview_url( $url, $document = null ) {
			$id = is_object( $document ) && method_exists( $document, 'get_main_id' ) ? (int) $document->get_main_id() : 0;
			if ( $id <= 0 ) {
				return $url;
			}
			list( $lang ) = self::elementor_request( $id );
			return '' === $lang ? $url : add_query_arg( self::ARG, $lang, $url );
		}

		/**
		 * `elementor/document/urls/wp_preview`: "Preview" opens the page in the language.
		 *
		 * @param string $url      Preview address.
		 * @param object $document Document.
		 * @return string
		 */
		public static function elementor_wp_preview_url( $url, $document = null ) {
			$id = is_object( $document ) && method_exists( $document, 'get_main_id' ) ? (int) $document->get_main_id() : 0;
			if ( $id <= 0 ) {
				return $url;
			}
			list( $lang ) = self::elementor_request( $id );
			$address      = '' === $lang ? '' : self::preview_url( $id, $lang );
			return '' === $address ? $url : $address;
		}

		/**
		 * The page in a language, as a preview address.
		 *
		 * @param int    $post_id Post ID.
		 * @param string $lang    Language code.
		 * @return string
		 */
		public static function preview_url( $post_id, $lang ) {
			$post = get_post( (int) $post_id );
			if ( ! $post instanceof WP_Post || ! Uich_L10n_Overlay_Posts::is_type( $post->post_type ) ) {
				return ''; // A template has no address of its own.
			}
			$url = 'publish' === $post->post_status ? (string) Uich_L10n_Live_Tools::address( (int) $post_id, (string) $lang ) : '';
			if ( '' === $url ) {
				$url = (string) Uich_L10n_Links_Filter::permalink_in( (int) $post_id, (string) $lang );
				$url = '' === $url ? '' : add_query_arg( 'preview', 'true', $url );
			}
			return $url;
		}

		/**
		 * `template_redirect` (1): the Bricks builder remembers (or forgets) the language it opened in.
		 *
		 * @return void
		 */
		public static function bricks_state() {
			if ( ! function_exists( 'bricks_is_builder_main' ) || ! bricks_is_builder_main() ) {
				return;
			}
			$user    = get_current_user_id();
			$post_id = (int) get_queried_object_id();
			if ( $user <= 0 || $post_id <= 0 ) {
				return;
			}
			$all = get_user_meta( $user, self::BRICKS_META, true );
			$all = is_array( $all ) ? $all : array();
			$was = $all;
			unset( $all[ $post_id ] );
			$lang = self::valid( $post_id, self::req( self::ARG ) );
			if ( '' !== $lang ) {
				$all[ $post_id ] = array(
					'lang' => $lang,
					'at'   => time(),
				);
			}
			foreach ( $all as $id => $row ) {
				if ( ! is_array( $row ) || ( (int) $row['at'] + self::BRICKS_TTL ) < time() ) {
					unset( $all[ $id ] );
				}
			}
			if ( $all !== $was ) {
				if ( $all ) {
					update_user_meta( $user, self::BRICKS_META, $all );
				} else {
					delete_user_meta( $user, self::BRICKS_META );
				}
			}
		}

		/*
		-------------------------------------------------------------------
		 * UiChemy page builder (composer-builder).
		 *
		 * The builder edits a page as ONE section (`uich-cb-page`, the units'
		 * `sec:uich-cb-page:{key}`) through its own routes. With `uich_lang`, its
		 * page GET answers with the language's text written in; its page save stores
		 * the changed text as translations and answers with that document again (the
		 * page and its revision number do not move); a title change is the title's
		 * translation. The editor page itself (`?uich-lang=`) boots with the same.
		 * -----------------------------------------------------------------
		 */

		/**
		 * A builder page route and its post ID: [ id, '' | 'title' ], or null.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return array|null
		 */
		private static function builder_route( $request ) {
			if ( ! $request instanceof WP_REST_Request || ! class_exists( 'Uich_CB_Content' ) ) {
				return null;
			}
			if ( ! preg_match( '#^/uichemy/v1/composer-builder/page/(\d+)(?:/(title))?$#', (string) $request->get_route(), $m ) ) {
				return null;
			}
			return array( (int) $m[1], isset( $m[2] ) ? (string) $m[2] : '' );
		}

		/**
		 * A builder document in a language: its sections' raw_html with the translations written in.
		 *
		 * @param int    $post_id Post ID.
		 * @param string $lang    Language code.
		 * @param array  $doc     The editor document (Uich_CB_Content::to_editor_cb_content()); read when empty.
		 * @return array
		 */
		public static function builder_document( $post_id, $lang, array $doc = array() ) {
			$doc    = $doc ? $doc : (array) Uich_CB_Content::to_editor_cb_content( (int) $post_id );
			$values = self::values( (int) $post_id, (string) $lang );
			$uid    = Uich_L10n_Document::cb_uid();
			if ( ! $values || empty( $doc['sections'] ) || ! is_array( $doc['sections'] ) ) {
				return $doc;
			}
			foreach ( $doc['sections'] as $i => $section ) {
				if ( is_array( $section ) && isset( $section['settings']['raw_html'] ) && is_string( $section['settings']['raw_html'] ) ) {
					$doc['sections'][ $i ]['settings']['raw_html'] = self::section_in( $section['settings']['raw_html'], $values, $uid );
				}
			}
			return $doc;
		}

		/**
		 * The page's raw_html in an editor document ('' when there is none).
		 *
		 * @param mixed $doc Document.
		 * @return string|null
		 */
		private static function builder_html( $doc ) {
			if ( ! is_array( $doc ) || empty( $doc['sections'] ) || ! is_array( $doc['sections'] ) ) {
				return null;
			}
			foreach ( $doc['sections'] as $section ) {
				if ( is_array( $section ) && isset( $section['settings']['raw_html'] ) && is_string( $section['settings']['raw_html'] ) ) {
					return $section['settings']['raw_html'];
				}
			}
			return null;
		}

		/**
		 * The builder canvas's address in every language: code => URL ('' = the original).
		 * Empty when the builder or the language addresses are not loaded.
		 *
		 * @param int $post_id Post ID.
		 * @return array<string,string>
		 */
		private static function builder_canvas_urls( $post_id ) {
			if ( ! class_exists( 'Uich_CB_Canvas' ) || ! class_exists( 'Uich_L10n_Live_Tools' ) ) {
				return array();
			}
			$out = array( '' => Uich_CB_Canvas::url( (int) $post_id ) );
			foreach ( Uich_L10n_Languages::secondary() as $code => $lang ) {
				$url = (string) Uich_L10n_Live_Tools::address( (int) $post_id, (string) $code );
				if ( '' !== $url ) {
					$out[ (string) $code ] = add_query_arg( Uich_CB_Canvas::QUERY_VAR, '1', $url );
				}
			}
			return $out;
		}

		/**
		 * `uich_cb/boot_payload` (20): the language menu's data, and in a language the
		 * document and title in it.
		 *
		 * @param array $payload Boot payload.
		 * @param int   $post_id Post ID.
		 * @return array
		 */
		public static function builder_boot( $payload, $post_id ) {
			$post_id = (int) $post_id;
			if ( ! is_array( $payload ) || $post_id <= 0 || ! self::editable( $post_id ) ) {
				return $payload;
			}
			$lang = self::valid( $post_id, self::req( self::ARG ) );
			if ( '' !== $lang ) {
				if ( isset( $payload['document'] ) && is_array( $payload['document'] ) ) {
					$payload['document'] = self::builder_document( $post_id, $lang, $payload['document'] );
				}
				$values = self::values( $post_id, $lang );
				if ( isset( $values['f:post_title'] ) && '' !== $values['f:post_title'] ) {
					$payload['title'] = (string) $values['f:post_title'];
				}
			}
			$menu             = self::menu( $post_id, 'builder', $lang );
			// The canvas is the page's own address, so it must be the language's address: the
			// original's showed the original text on the canvas while the editor held the
			// translation (a picked text showed it, then went back to the original on blur).
			$canvas = self::builder_canvas_urls( $post_id );
			if ( $canvas ) {
				$menu['canvas'] = $canvas;
				if ( '' !== $lang && ! empty( $canvas[ $lang ] ) ) {
					$payload['canvas'] = $canvas[ $lang ];
				}
			}
			$menu['root']     = esc_url_raw( rest_url() );
			$menu['nonce']    = wp_create_nonce( 'wp_rest' );
			$menu['param']    = self::PARAM;
			$payload['l10n']  = $menu;
			return $payload;
		}

		/**
		 * `rest_dispatch_request` (5): the builder's canvas render in a language. The canvas
		 * repaints a section through this route after an edit and when the language changes in
		 * place: its own text arrives already in the language, but what it pulls from other
		 * content (a products or categories loop, {{ post.title }}) is read here, so the request
		 * runs in the language the editor names (`uich_lang`), as the canvas page itself does.
		 * The block editor's section preview (`/uichemy/v1/atom-preview`) works the same way.
		 *
		 * @param mixed           $response Null, or another filter's answer.
		 * @param WP_REST_Request $request  Request.
		 * @param string          $route    Matched route.
		 * @param array           $handler  Route handler.
		 * @return mixed
		 */
		public static function builder_render_lang( $response, $request, $route = '', $handler = array() ) {
			if ( null !== $response || ! $request instanceof WP_REST_Request ) {
				return $response;
			}
			$route = (string) $request->get_route();
			if ( preg_match( '#^/uichemy/v1/composer-builder/page/(\d+)/render$#', $route, $m ) ) {
				$post_id = (int) $m[1];
			} elseif ( '/uichemy/v1/atom-preview' === $route ) {
				$post_id = (int) $request->get_param( 'post_id' ); // A block's loop preview in the block editor.
			} else {
				return $response;
			}
			$lang = $post_id > 0 ? self::valid( $post_id, (string) $request->get_param( self::PARAM ) ) : '';
			if ( '' !== $lang && class_exists( 'Uich_L10n_Context' ) ) {
				Uich_L10n_Context::set( $lang );
			}
			return $response;
		}

		/**
		 * `uich_dynamic_render_lang`: a UiChemy section rendered in an Elementor or Bricks
		 * canvas open in a language reads its loops (products, categories, {{ post.title }})
		 * in that language. The canvas address has no language prefix, so the request itself
		 * runs in the original; its own text already arrives translated (read_meta()). Never
		 * for a save, nor for the page's source render (Uich_L10n_Native_Html::render()).
		 *
		 * @param string $lang    Language code, or ''.
		 * @param int    $post_id Document id (unused: the canvas names its own post).
		 * @return string
		 */
		public static function dynamic_lang( $lang, $post_id = 0 ) {
			if ( '' !== (string) $lang || ! is_user_logged_in() ) {
				return (string) $lang;
			}
			if ( class_exists( 'Uich_L10n_Native_Html' ) && Uich_L10n_Native_Html::rendering() ) {
				return '';
			}
			if ( class_exists( 'Uich_L10n_Context' ) && ! Uich_L10n_Context::is_default() ) {
				return ''; // The request already runs in a language (a /fr/ page, a builder render route).
			}
			$ajax = wp_doing_ajax();
			// Elementor: its AJAX calls, the canvas, and the editor page (which renders the
			// widgets it hands the canvas).
			foreach ( $ajax ? array( 'editor_post_id' ) : array( 'elementor-preview', 'post' ) as $arg ) {
				$id = (int) self::req( $arg );
				if ( $id > 0 ) {
					list( $code, $saving ) = self::elementor_request( $id );
					if ( '' !== $code && ! $saving ) {
						return $code;
					}
				}
			}
			return self::bricks_canvas_lang();
		}

		/**
		 * Bricks: the language its builder shows a page in for this request ('' = the original,
		 * a save, or no builder request): the builder window, its canvas, its AJAX calls and its
		 * element renders (REST).
		 *
		 * @return string
		 */
		private static function bricks_canvas_lang() {
			if ( '' !== self::$bricks_rest_lang ) {
				return self::$bricks_rest_lang;
			}
			$id = wp_doing_ajax() ? (int) self::req( 'postId' ) : (int) get_queried_object_id();
			if ( $id <= 0 ) {
				return '';
			}
			list( $code, $saving ) = self::bricks_request( $id );
			return $saving ? '' : (string) $code;
		}

		/**
		 * `rest_dispatch_request` (5): Bricks renders an element again after an edit through its
		 * REST route. The menu's script adds `uich_lang` to that call; without it, the language
		 * last remembered for the page (bricks_lang()).
		 *
		 * @param mixed           $response Null, or another filter's answer.
		 * @param WP_REST_Request $request  Request.
		 * @param string          $route    Matched route.
		 * @param array           $handler  Route handler.
		 * @return mixed
		 */
		public static function bricks_render_lang( $response, $request, $route = '', $handler = array() ) {
			if ( null !== $response || ! $request instanceof WP_REST_Request || 0 !== strpos( (string) $request->get_route(), '/bricks/v1/' ) ) {
				return $response;
			}
			$post_id = (int) $request->get_param( 'postId' );
			if ( $post_id > 0 && is_user_logged_in() ) {
				$sent                   = $request->get_param( self::PARAM );
				self::$bricks_rest_lang = null === $sent ? self::bricks_lang( $post_id ) : self::valid( $post_id, (string) $sent );
			}
			return $response;
		}

		/**
		 * `bricks/query/before_loop`: a Bricks query loop in a builder open in a language lists
		 * its posts, products and terms in that language, as the page does there. Paired with
		 * bricks_loop_end(); never for visitors, a save or the page's source render.
		 *
		 * @return void
		 */
		public static function bricks_loop_start() {
			$lang = '';
			if ( is_user_logged_in() && class_exists( 'Uich_L10n_Context' ) && Uich_L10n_Context::is_default()
				&& ! ( class_exists( 'Uich_L10n_Native_Html' ) && Uich_L10n_Native_Html::rendering() ) ) {
				$lang = self::bricks_canvas_lang();
			}
			self::$bricks_loops[] = '' !== $lang;
			if ( '' !== $lang ) {
				Uich_L10n_Context::push( $lang );
			}
		}

		/**
		 * `bricks/query/after_loop`: undo bricks_loop_start().
		 *
		 * @return void
		 */
		public static function bricks_loop_end() {
			if ( array_pop( self::$bricks_loops ) && class_exists( 'Uich_L10n_Context' ) ) {
				Uich_L10n_Context::pop();
			}
		}

		/**
		 * `rest_dispatch_request` (20): a builder save in a language lets the route save the rest
		 * (the document with the original's text written back), and its changed text is stored as
		 * translations only once that save went through (after_save()): the route checks the save
		 * token and the document itself, after this. A rename stores the title's translation and
		 * answers here. Runs after the route's own permission check; an answer here is the
		 * response, and the route's own handler does not run (unlike
		 * rest_request_before_callbacks, where only an error stops it).
		 *
		 * @param mixed           $response Null, or another filter's answer.
		 * @param WP_REST_Request $request  Request.
		 * @param string          $route    Matched route.
		 * @param array           $handler  Route handler.
		 * @return mixed
		 */
		public static function builder_before( $response, $request, $route = '', $handler = array() ) {
			if ( null !== $response || ! $request instanceof WP_REST_Request || 'GET' === $request->get_method() ) {
				return $response;
			}
			$route = self::builder_route( $request );
			if ( ! $route ) {
				return $response;
			}
			list( $id, $sub ) = $route;
			$lang             = self::valid( $id, (string) $request->get_param( self::PARAM ) );
			if ( '' === $lang ) {
				if ( self::lost_lang( $id, $request->get_param( self::PARAM ) ) ) {
					return new WP_Error( 'uich_l10n_lang_gone', self::lost_message(), array( 'status' => 409 ) );
				}
				return $response;
			}
			$values = self::values( $id, $lang );
			if ( 'title' === $sub ) {
				$body  = $request->get_json_params();
				$title = is_array( $body ) && isset( $body['title'] ) ? sanitize_text_field( (string) $body['title'] ) : '';
				if ( '' === $title ) {
					return new WP_Error( 'uich_cb_empty_title', __( 'A page needs a name.', 'uichemy' ), array( 'status' => 400 ) );
				}
				$shown = array( 'f:post_title' => isset( $values['f:post_title'] ) && '' !== $values['f:post_title'] ? (string) $values['f:post_title'] : (string) get_post_field( 'post_title', $id, 'raw' ) );
				$done = self::harvest( $id, $lang, $shown, array( 'f:post_title' => $title ) );
				if ( $done['failed'] ) {
					// A Theme Builder template's name is not shown to visitors: it has no translation.
					return new WP_Error( 'uich_l10n_title', __( 'This name is the same in every language. Switch to the original language to rename it.', 'uichemy' ), array( 'status' => 400 ) );
				}
				$now = self::values( $id, $lang );
				return rest_ensure_response( array( 'title' => isset( $now['f:post_title'] ) && '' !== $now['f:post_title'] ? (string) $now['f:post_title'] : $title ) );
			}
			$doc    = $request->get_json_params();
			$edited = self::builder_html( $doc );
			if ( null === $edited ) {
				return $response; // Not a document: the route answers as it always does.
			}
			$uid    = Uich_L10n_Document::cb_uid();
			$fields = Uich_CB_Content::get_cb_content_fields( $id );
			$stored = isset( $fields['html'] ) ? (string) $fields['html'] : '';
			// The changed text is this language's translation, stored once the route has saved
			// (after_save()): a save it refuses (no or old save token) stores nothing.
			self::defer(
				$request,
				$id,
				$lang,
				Uich_L10n_Section_Units::units( $uid, Uich_L10n_Section_Units::apply( Uich_L10n_Section_Units::mark( $stored ), $values, $uid ) ), // As the editor showed it (marked).
				Uich_L10n_Section_Units::units( $uid, Uich_L10n_Section_Units::remark( $edited, $stored, $values ) )
			);
			// Everything else (styles, classes, code, elements added or deleted) is the page's: the
			// route saves the document with the original's text written back, and builder_after()
			// answers with it in the language, which the editor adopts.
			foreach ( $doc['sections'] as $i => $section ) {
				if ( is_array( $section ) && isset( $section['settings']['raw_html'] ) && is_string( $section['settings']['raw_html'] ) ) {
					$marked                                        = Uich_L10n_Section_Units::remark( $section['settings']['raw_html'], $stored, $values );
					$html                                          = self::take_section_images( $id, $lang, $marked, $stored, $uid ); // The language's images, stored in after_save().
					$doc['sections'][ $i ]['settings']['raw_html'] = self::source_section( $html, $stored, $uid );
				}
			}
			$request->set_body( (string) wp_json_encode( $doc ) );
			return $response;
		}

		/**
		 * Keep a REST save's changed texts until the route has saved (after_save()).
		 *
		 * @param WP_REST_Request      $request Request.
		 * @param int                  $post_id Post ID.
		 * @param string               $lang    Language code.
		 * @param array<string,string> $shown   Units the editor opened with.
		 * @param array<string,string> $edited  Units it saved.
		 * @return void
		 */
		private static function defer( $request, $post_id, $lang, array $shown, array $edited ) {
			self::$deferred[ spl_object_hash( $request ) ] = array(
				'id'     => (int) $post_id,
				'lang'   => (string) $lang,
				'shown'  => $shown,
				'edited' => $edited,
			);
		}

		/**
		 * `rest_request_after_callbacks` (19): a save in a language the route has made stores its
		 * changed texts now; one it refused (an error: no or old save token, a section it could
		 * not write, a page the person may not edit) stores nothing.
		 *
		 * @param mixed           $response Response, or an error.
		 * @param array           $handler  Route handler.
		 * @param WP_REST_Request $request  Request.
		 * @return mixed
		 */
		public static function after_save( $response, $handler, $request ) {
			if ( ! $request instanceof WP_REST_Request || ! self::$deferred ) {
				return $response;
			}
			$ref = spl_object_hash( $request );
			if ( ! isset( self::$deferred[ $ref ] ) ) {
				return $response;
			}
			$job = self::$deferred[ $ref ];
			unset( self::$deferred[ $ref ] );
			$ok = ! is_wp_error( $response ) && ! ( $response instanceof WP_REST_Response && $response->is_error() );
			if ( $ok ) {
				self::harvest( $job['id'], $job['lang'], $job['shown'], $job['edited'] );
				self::store_section_images( $job['id'] );
			} else {
				unset( self::$section_images[ (int) $job['id'] ] ); // A refused save stores no image either.
			}
			return $response;
		}

		/**
		 * `rest_request_after_callbacks` (20): the builder's page in a language: read, or just saved (the editor adopts it).
		 *
		 * @param mixed           $response Response.
		 * @param array           $handler  Route handler.
		 * @param WP_REST_Request $request  Request.
		 * @return mixed
		 */
		public static function builder_after( $response, $handler, $request ) {
			if ( ! $response instanceof WP_REST_Response || ! $request instanceof WP_REST_Request || $response->is_error() ) {
				return $response;
			}
			$route = self::builder_route( $request );
			if ( ! $route || '' !== $route[1] ) {
				return $response;
			}
			$lang = self::valid( $route[0], (string) $request->get_param( self::PARAM ) );
			if ( '' === $lang ) {
				return $response;
			}
			$data = $response->get_data();
			if ( is_array( $data ) && isset( $data['sections'] ) ) {
				$response->set_data( self::builder_document( $route[0], $lang, $data ) );
			}
			return $response;
		}

		/*
		-------------------------------------------------------------------
		 * The UiChemy editor on the site ("Edit with UiChemy", ?uich_compose=1).
		 *
		 * Opened on a page's address in a language (/fr/…), it edits that language: its
		 * calls carry the language (header X-UiChemy-Lang), each section's code comes back
		 * with that language's text, and a section saved there stores the changed text as
		 * the language's translation; its styles, classes, code and the elements added or
		 * deleted are the page's (every language has them). A section added there is the
		 * page's, as sent.
		 * -----------------------------------------------------------------
		 */

		/**
		 * Header the editor's calls carry the language in.
		 */
		const FRONT_HEADER = 'x_uichemy_lang';

		/**
		 * `uichemy/frontend_editor_config`: the language the page is shown in, when it is a
		 * translation this user may edit here.
		 *
		 * @param array $config  uichUiChemyFrontend.
		 * @param int   $post_id Post the editor opened on.
		 * @return array
		 */
		public static function front_config( $config, $post_id = 0 ) {
			if ( ! is_array( $config ) || ! class_exists( 'Uich_L10n_Context' ) ) {
				return $config;
			}
			$lang = self::valid( (int) $post_id, (string) Uich_L10n_Context::current() );
			if ( '' === $lang ) {
				return $config;
			}
			$info               = Uich_L10n_Languages::language( $lang, false );
			$config['lang']     = $lang;
			$config['langName'] = is_array( $info ) && ! empty( $info['name'] ) ? (string) $info['name'] : strtoupper( $lang );
			return $config;
		}

		/**
		 * The editor route of a request: section (one, GET or POST), sections (all), insert; '' else.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return string
		 */
		private static function front_route( $request ) {
			return preg_match( '#^/uichemy/v1/frontend/(section|sections|insert)$#', (string) $request->get_route(), $m ) ? $m[1] : '';
		}

		/**
		 * The language an editor request is made in, for a post ('' = the original).
		 *
		 * @param WP_REST_Request $request Request.
		 * @param int             $post_id Post ID.
		 * @return string
		 */
		private static function front_lang( $request, $post_id ) {
			$lang = (string) $request->get_header( self::FRONT_HEADER );
			if ( '' === $lang ) {
				$lang = (string) $request->get_param( self::PARAM );
			}
			return '' === $lang ? '' : self::valid( (int) $post_id, $lang );
		}

		/**
		 * One section's code with a language's text written in.
		 *
		 * @param array                $section A section answer (widget_id, html…).
		 * @param array<string,string> $values  Translations.
		 * @return array
		 */
		private static function front_section( array $section, array $values ) {
			if ( isset( $section['html'], $section['widget_id'] ) && is_string( $section['html'] ) && '' !== (string) $section['widget_id'] ) {
				$section['html'] = self::section_in( $section['html'], $values, (string) $section['widget_id'] );
			}
			return $section;
		}

		/**
		 * `rest_dispatch_request` (20): a section saved in a language: the rest (styles, classes,
		 * code, elements added or deleted) is saved to the page by the route, with the original's
		 * text written back, and its changed text is stored as the language's translation once
		 * the route has written it (after_save()).
		 *
		 * @param mixed           $response Null, or another filter's answer.
		 * @param WP_REST_Request $request  Request.
		 * @param string          $route    Matched route.
		 * @param array           $handler  Route handler.
		 * @return mixed
		 */
		public static function front_before( $response, $request, $route = '', $handler = array() ) {
			if ( null !== $response || ! $request instanceof WP_REST_Request || 'POST' !== $request->get_method() ) {
				return $response;
			}
			if ( 'section' !== self::front_route( $request ) ) {
				return $response; // A section added in a language is the page's, as sent.
			}
			$post_id = absint( $request->get_param( 'post_id' ) );
			$lang    = self::front_lang( $request, $post_id );
			if ( '' === $lang ) {
				$named = (string) $request->get_header( self::FRONT_HEADER );
				if ( self::lost_lang( $post_id, '' !== $named ? $named : $request->get_param( self::PARAM ) ) ) {
					return new WP_Error( 'uich_l10n_lang_gone', self::lost_message(), array( 'status' => 409 ) );
				}
			}
			if ( '' === $lang || ! current_user_can( 'edit_post', $post_id ) || ! class_exists( 'UiChemy_Composer_Manager' ) ) {
				return $response;
			}
			$element_id = sanitize_text_field( (string) $request->get_param( 'element_id' ) );
			if ( '' === $element_id ) {
				$element_id = sanitize_text_field( (string) $request->get_param( 'uid' ) );
			}
			$target = UiChemy_Composer_Manager::mcp_get_section_code( $post_id, (int) $request->get_param( 'widget_index' ), $element_id, false, sanitize_key( (string) $request->get_param( 'builder' ) ) );
			if ( is_wp_error( $target ) ) {
				return $target;
			}
			$uid    = isset( $target['widget_id'] ) ? (string) $target['widget_id'] : '';
			$source = isset( $target['html'] ) ? (string) $target['html'] : '';
			if ( '' === $uid ) {
				return new WP_Error( 'uich_l10n_front_section', __( 'This section could not be found. Reload the page and try again.', 'uichemy' ), array( 'status' => 404 ) );
			}
			$values = self::values( $post_id, $lang );
			$edited = Uich_L10n_Section_Units::remark( (string) $request->get_param( 'html' ), $source, $values ); // Markers back, should the editor have dropped them.
			// Stored once the route has written the section (after_save()), never before.
			self::defer(
				$request,
				$post_id,
				$lang,
				Uich_L10n_Section_Units::units( $uid, Uich_L10n_Section_Units::apply( Uich_L10n_Section_Units::mark( $source ), $values, $uid ) ), // As the editor showed it (marked).
				Uich_L10n_Section_Units::units( $uid, $edited )
			);
			$edited = self::take_section_images( $post_id, $lang, $edited, $source, $uid ); // The language's images, stored in after_save().
			$request->set_param( 'html', self::source_section( $edited, $source, $uid ) );
			return $response;
		}

		/**
		 * `rest_request_after_callbacks` (20): sections read in a language come with its text.
		 *
		 * @param mixed           $response Response.
		 * @param array           $handler  Route handler.
		 * @param WP_REST_Request $request  Request.
		 * @return mixed
		 */
		public static function front_after( $response, $handler, $request ) {
			if ( ! $response instanceof WP_REST_Response || ! $request instanceof WP_REST_Request || 'GET' !== $request->get_method() ) {
				return $response;
			}
			$kind = self::front_route( $request );
			if ( 'section' !== $kind && 'sections' !== $kind ) {
				return $response;
			}
			$post_id = absint( $request->get_param( 'post_id' ) );
			$lang    = self::front_lang( $request, $post_id );
			$data    = $response->get_data();
			if ( '' === $lang || ! is_array( $data ) ) {
				return $response;
			}
			$values = self::values( $post_id, $lang );
			if ( ! $values ) {
				return $response;
			}
			if ( 'section' === $kind ) {
				$data = self::front_section( $data, $values );
			} elseif ( isset( $data['widgets'] ) && is_array( $data['widgets'] ) ) {
				foreach ( $data['widgets'] as $i => $widget ) {
					if ( is_array( $widget ) ) {
						$data['widgets'][ $i ] = self::front_section( $widget, $values );
					}
				}
			}
			$response->set_data( $data );
			return $response;
		}

		/*
		-------------------------------------------------------------------
		 * Block editor: the post's REST record.
		 * -----------------------------------------------------------------
		 */

		/**
		 * `rest_api_init`: the route, and the record filters of every translated post type.
		 *
		 * @return void
		 */
		public static function rest_init() {
			register_rest_route(
				'uichemy/v1',
				self::ROUTE,
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'rest_menu' ),
					'permission_callback' => function ( $request ) {
						return self::editable( (int) $request['id'] ) ? true : new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'uichemy' ), array( 'status' => rest_authorization_required_code() ) );
					},
					'args'                => array(
						'id'   => array(
							'type'     => 'integer',
							'minimum'  => 1,
							'required' => true,
						),
						'lang' => array(
							'type'    => 'string',
							'default' => '',
						),
					),
				)
			);
			register_rest_route(
				'uichemy/v1',
				self::ROUTE . '/texts',
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'rest_texts' ),
					'permission_callback' => function ( $request ) {
						return self::editable( (int) $request['id'] ) ? true : new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'uichemy' ), array( 'status' => rest_authorization_required_code() ) );
					},
					'args'                => array(
						'id'   => array(
							'type'     => 'integer',
							'minimum'  => 1,
							'required' => true,
						),
						'lang' => array(
							'type'    => 'string',
							'default' => '',
						),
						'from' => array(
							'type'    => 'string',
							'default' => '',
						),
					),
				)
			);
			foreach ( Uich_L10n_Languages::post_types() as $type ) {
				add_filter( 'rest_prepare_' . $type, array( __CLASS__, 'rest_prepare' ), 20, 3 );
				add_filter( 'rest_pre_insert_' . $type, array( __CLASS__, 'rest_pre_insert' ), 20, 2 );
				add_action( 'rest_after_insert_' . $type, array( __CLASS__, 'rest_after_insert' ), 20, 3 );
			}
		}

		/**
		 * The language of a REST request for a post: its `uich_lang`, or the editor page's
		 * argument while that page preloads the post.
		 *
		 * @param WP_REST_Request $request Request.
		 * @param int             $post_id Post ID.
		 * @return string
		 */
		private static function rest_lang( $request, $post_id ) {
			$lang = $request instanceof WP_REST_Request ? (string) $request->get_param( self::PARAM ) : '';
			if ( '' === $lang ) {
				global $pagenow;
				if ( is_admin() && ! wp_doing_ajax() && in_array( $pagenow, array( 'post.php', 'post-new.php' ), true ) && (int) self::req( 'post' ) === (int) $post_id ) {
					$lang = self::req( self::ARG );
				}
			}
			return '' === $lang ? '' : self::valid( (int) $post_id, $lang );
		}

		/**
		 * `rest_prepare_{type}` (20): the block editor reads the post in its language.
		 *
		 * @param WP_REST_Response $response Response.
		 * @param WP_Post          $post     Post.
		 * @param WP_REST_Request  $request  Request.
		 * @return WP_REST_Response
		 */
		public static function rest_prepare( $response, $post, $request ) {
			if ( ! $response instanceof WP_REST_Response || ! $post instanceof WP_Post || 'edit' !== $request['context'] || false !== strpos( (string) $request->get_route(), '/autosaves' ) ) {
				return $response;
			}
			$lang = self::rest_lang( $request, (int) $post->ID );
			if ( '' === $lang ) {
				return $response;
			}
			$values = self::values( (int) $post->ID, $lang );
			$data   = $response->get_data();
			if ( isset( $data['content']['raw'] ) ) {
				$data['content']['raw'] = self::block_content( (string) $post->post_content, $values );
				if ( class_exists( 'Uich_L10n_Overrides' ) ) {
					// The images replaced in the language, as the page shows them there.
					$data['content']['raw'] = Uich_L10n_Overrides::images_in( $data['content']['raw'], (int) $post->ID, $lang );
				}
			}
			if ( isset( $data['title']['raw'] ) && isset( $values['f:post_title'] ) && '' !== $values['f:post_title'] ) {
				$data['title']['raw'] = (string) $values['f:post_title'];
			}
			$preview = self::preview_url( (int) $post->ID, $lang );
			if ( isset( $data['link'] ) && '' !== $preview ) {
				$data['link'] = $preview; // The editor's Preview and View open the page in the language.
			}
			// The address the sidebar shows (Slug, URL): the language's, as the page has it there.
			// Shown only: a save in a language never writes post_name (rest_pre_insert()).
			$slug = isset( $values['f:slug'] ) ? sanitize_title( (string) $values['f:slug'] ) : '';
			if ( '' !== $slug && isset( $data['slug'] ) ) {
				$data['slug'] = $slug;
				if ( isset( $data['generated_slug'] ) ) {
					$data['generated_slug'] = $slug;
				}
				// "https://site/fr/%pagename%/": the language's address with the slug as the placeholder.
				$tpl = isset( $data['permalink_template'] ) ? (string) $data['permalink_template'] : '';
				$ph  = false !== strpos( $tpl, '%pagename%' ) ? '%pagename%' : ( false !== strpos( $tpl, '%postname%' ) ? '%postname%' : '' );
				$at  = '' === $preview ? false : strrpos( $preview, '/' . $slug . '/' );
				if ( '' !== $ph && false !== $at ) {
					$data['permalink_template'] = substr_replace( $preview, '/' . $ph . '/', $at, strlen( $slug ) + 2 );
				}
			}
			$response->set_data( $data );
			return $response;
		}

		/**
		 * `rest_pre_insert_{type}` (20): a save made in a language stores the changed text as
		 * translations; the post keeps its title, text, excerpt and address.
		 *
		 * @param stdClass|WP_Error $prepared Prepared post.
		 * @param WP_REST_Request   $request  Request.
		 * @return stdClass|WP_Error
		 */
		public static function rest_pre_insert( $prepared, $request ) {
			if ( ! is_object( $prepared ) || is_wp_error( $prepared ) || empty( $prepared->ID ) ) {
				return $prepared;
			}
			$id = (int) $prepared->ID;
			// What an earlier save of this post kept for later is not this save's (that save
			// failed before the post was written, so rest_after_insert() never took it).
			unset( self::$rest_harvest[ $id ], self::$pending[ $id ], self::$pending_images[ $id ], self::$section_images[ $id ] );
			$lang = self::rest_lang( $request, $id );
			if ( '' === $lang && $request instanceof WP_REST_Request && self::lost_lang( $id, $request->get_param( self::PARAM ) ) ) {
				$post = get_post( $id );
				if ( false !== strpos( (string) $request->get_route(), '/autosaves' ) && $post instanceof WP_Post ) {
					foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $field ) {
						$prepared->$field = $post->$field; // Core ignores an error here: the original's text is kept.
					}
					return $prepared;
				}
				return new WP_Error( 'uich_l10n_lang_gone', self::lost_message(), array( 'status' => 409 ) );
			}
			if ( '' === $lang ) {
				return $prepared;
			}
			$post = get_post( $id );
			if ( false !== strpos( (string) $request->get_route(), '/autosaves' ) ) {
				// The editor keeps autosave off in a language. Should one still come, it carries the
				// original's text, never the translation (core ignores an error from this filter).
				if ( $post instanceof WP_Post ) {
					foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $field ) {
						$prepared->$field = $post->$field;
					}
				}
				return $prepared;
			}
			$next = null; // The page's new content, when the save changed more than text.
			if ( $post instanceof WP_Post ) {
				$values = self::values( $id, $lang );
				$shown  = self::shown(
					function () use ( $post, $values ) {
						return self::block_units( self::block_content( (string) $post->post_content, $values ) );
					}
				);
				$edited = $shown;
				if ( isset( $request['content'] ) ) {
					$content = is_array( $request['content'] ) ? ( isset( $request['content']['raw'] ) ? $request['content']['raw'] : '' ) : $request['content'];
					$content = self::remark_blocks( (string) $content, (string) $post->post_content, $values ); // Markers back, should the editor have dropped them.
					if ( class_exists( 'Uich_L10n_Overrides' ) ) {
						// An image changed in the language is that language's image, not the page's:
						// the page keeps its own, the replacement is stored once the post is written.
						// A core image block's image is the page's here (the blocks themselves are translated
						// in the Multilingual screen); a Composer section's image is the language's.
						list( $content, $images ) = Uich_L10n_Overrides::take_images( (string) $content, (string) $post->post_content, $id, $lang );
						$content                  = self::take_block_section_images( $id, $lang, (string) $content, (string) $post->post_content );
						if ( $images ) {
							self::note_add( $id, array( 'native' => count( array_filter( $images ) ) ) );
						}
					}
					$edited            = self::block_units( (string) $content ); // Composer texts (paired by remark_blocks()).
					self::$native_kept = 0;
					$merged            = self::source_blocks( (string) $content, (string) $post->post_content, $values );
					if ( self::$native_kept ) {
						self::note_add( $id, array( 'native' => self::$native_kept ) ); // The blocks' own texts: translated in the Multilingual screen.
					}
					if ( $merged !== (string) $post->post_content ) {
						$next = $merged;
					}
				}
				if ( isset( $request['title'] ) ) {
					$title                 = is_array( $request['title'] ) ? ( isset( $request['title']['raw'] ) ? $request['title']['raw'] : '' ) : $request['title'];
					$shown['f:post_title'] = isset( $values['f:post_title'] ) && '' !== $values['f:post_title'] ? (string) $values['f:post_title'] : (string) $post->post_title;
					if ( '' !== trim( (string) $title ) ) {
						$edited['f:post_title'] = (string) $title;
					}
				}
				// Stored once the post is written (rest_after_insert()): a save that fails after
				// this filter stores nothing.
				self::$rest_harvest[ $id ] = array(
					'lang'   => $lang,
					'shown'  => $shown,
					'edited' => $edited,
				);
			}
			foreach ( array( 'post_title', 'post_content', 'post_excerpt', 'post_name' ) as $field ) {
				unset( $prepared->$field );
			}
			if ( null !== $next ) {
				// Styles, classes, blocks added or deleted: the page has them, with the original's text.
				$prepared->post_content = $next;
				self::$changed[ $id ]   = true;
			} else {
				self::$rest_saving[ $id ] = true; // No revision: the post's text is not written (no_revision()).
			}
			return $prepared;
		}

		/**
		 * `rest_after_insert_{type}` (20): a block editor save in a language, written: its changed
		 * texts are stored now (and those of a save that moved blocks at their new places in the
		 * written page). WordPress only gets here once the save went through.
		 *
		 * @param WP_Post         $post     Post.
		 * @param WP_REST_Request $request  Request.
		 * @param bool            $creating Whether the post was created.
		 * @return void
		 */
		public static function rest_after_insert( $post, $request = null, $creating = false ) {
			if ( ! $post instanceof WP_Post ) {
				return;
			}
			self::store_section_images( (int) $post->ID ); // Images changed in Composer blocks in the language.
			if ( ! empty( self::$pending_images[ (int) $post->ID ] ) && class_exists( 'Uich_L10n_Overrides' ) ) {
				$img = self::$pending_images[ (int) $post->ID ];
				unset( self::$pending_images[ (int) $post->ID ] );
				Uich_L10n_Overrides::store_images( (int) $post->ID, (string) $img['lang'], $img['changes'], get_current_user_id() );
			}
			if ( ! empty( self::$rest_harvest[ (int) $post->ID ] ) ) {
				$main = self::$rest_harvest[ (int) $post->ID ];
				unset( self::$rest_harvest[ (int) $post->ID ] );
				self::harvest( (int) $post->ID, (string) $main['lang'], $main['shown'], $main['edited'] );
			}
			if ( empty( self::$pending[ (int) $post->ID ] ) ) {
				return;
			}
			$job = self::$pending[ (int) $post->ID ];
			unset( self::$pending[ (int) $post->ID ] );
			Uich_L10n_Units::forget( 'post', array( (int) $post->ID ), (string) $job['lang'] );
			$now = self::block_units( (string) get_post_field( 'post_content', (int) $post->ID, 'raw' ) );
			$was = array();
			foreach ( array_keys( $job['units'] ) as $key ) {
				$was[ $key ] = isset( $now[ $key ] ) ? (string) $now[ $key ] : '';
			}
			self::harvest( (int) $post->ID, (string) $job['lang'], $was, $job['units'] );
		}

		/*
		-------------------------------------------------------------------
		 * The language menu.
		 * -----------------------------------------------------------------
		 */

		/**
		 * The editor address of a post in a language.
		 *
		 * @param int    $post_id Post ID.
		 * @param string $context elementor | gutenberg | bricks.
		 * @param string $lang    Language code ('' = the original).
		 * @return string
		 */
		public static function editor_url( $post_id, $context, $lang ) {
			if ( 'elementor' === $context ) {
				$url = admin_url( 'post.php?post=' . (int) $post_id . '&action=elementor' );
			} elseif ( 'builder' === $context && class_exists( 'Uich_CB_Content' ) ) {
				$url = (string) Uich_CB_Content::edit_url( (int) $post_id );
			} elseif ( 'bricks' === $context ) {
				$url = add_query_arg( 'bricks', 'run', (string) get_permalink( (int) $post_id ) );
			} else {
				$url = (string) get_edit_post_link( (int) $post_id, 'raw' );
			}
			return '' === (string) $lang ? $url : add_query_arg( self::ARG, (string) $lang, $url );
		}

		/**
		 * Texts of the page and how many are translated, per language.
		 *
		 * @param int $post_id Post ID.
		 * @return array{total:int,done:array<string,int>}
		 */
		private static function counts( $post_id ) {
			$sources = Uich_L10n_Live_Edit::sources(
				array(
					'type' => 'post',
					'id'   => (int) $post_id,
				)
			);
			$keys    = array();
			foreach ( $sources as $key => $text ) {
				if ( 'f:slug' !== $key && '' !== trim( (string) $text ) && 0 !== strpos( (string) $key, 'f:meta:_uichemy_seo' ) ) {
					$keys[ $key ] = true;
				}
			}
			$done = array();
			foreach ( Uich_L10n_Languages::secondary() as $code => $lang ) {
				$n = 0;
				foreach ( Uich_L10n_Units::rows( 'post', (int) $post_id, (string) $code ) as $row ) {
					if ( isset( $keys[ (string) $row['ukey'] ] ) && in_array( (string) $row['state'], Uich_L10n_Units::VISIBLE, true ) ) {
						++$n;
					}
				}
				$done[ (string) $code ] = $n;
			}
			return array(
				'total' => count( $keys ),
				'done'  => $done,
			);
		}

		/**
		 * The menu's data.
		 *
		 * @param int    $post_id Post ID.
		 * @param string $context elementor | gutenberg | bricks.
		 * @param string $lang    The open language ('' = the original).
		 * @return array
		 */
		public static function menu( $post_id, $context, $lang ) {
			$post_id = (int) $post_id;
			$counts  = self::counts( $post_id );
			$langs   = array();
			foreach ( Uich_L10n_Languages::all() as $code => $row ) {
				$default = Uich_L10n_Languages::is_default( (string) $code );
				$langs[] = array(
					'code'    => (string) $code,
					'locale'  => isset( $row['locale'] ) ? (string) $row['locale'] : '',
					'name'    => (string) $row['name'],
					'default' => $default,
					'rtl'     => ! empty( $row['rtl'] ),
					'url'     => self::editor_url( $post_id, $context, $default ? '' : (string) $code ),
					'preview' => $default ? '' : self::preview_url( $post_id, (string) $code ),
					'done'    => $default ? $counts['total'] : ( isset( $counts['done'][ $code ] ) ? (int) $counts['done'][ $code ] : 0 ),
				);
			}
			$user = get_current_user_id();
			$note = $user > 0 ? get_transient( self::NOTE . $user . '_' . $post_id ) : false;
			if ( is_array( $note ) ) {
				delete_transient( self::NOTE . $user . '_' . $post_id );
			}
			return array(
				'postId'       => $post_id,
				'context'      => (string) $context,
				'lang'         => (string) $lang,
				'total'        => (int) $counts['total'],
				'languages'    => $langs,
				'note'         => is_array( $note ) ? $note : null,
				// Elementor: false while the page has no Elementor content saved (see texts()).
				'built'        => 'elementor' !== (string) $context || null !== self::elementor_stored_tree( $post_id ),
				'ai'           => self::ai( $post_id ),
				// The Translations list narrowed to this page (the builder's own widgets are translated there).
				'translations' => current_user_can( 'manage_options' ) && class_exists( 'Uich_L10n_Admin' ) ? Uich_L10n_Admin::list_url( $post_id, (string) $lang ) : '',
				// "Add language": the dashboard's Multilingual screen, its add-a-language setup open.
				'addLanguage'  => current_user_can( 'manage_options' ) && class_exists( 'Uich_L10n_Admin' ) ? admin_url( Uich_L10n_Admin::ROUTE . '?tab=settings&add=1' ) : '',
			);
		}

		/**
		 * The text of every element of an Elementor page in a language, by element ID, for the
		 * editor to switch language in place (no reload): Composer sections' raw_html, and the
		 * translated settings of Elementor's own widgets (repeater rows by their _id). A setting
		 * the other language (`$from`) has and this one leaves at its default comes as null.
		 *
		 * @param int    $post_id Post ID.
		 * @param string $lang    Language code ('' = the original).
		 * @param string $from    The language the editor shows now ('' = the original).
		 * `built` is false when the page has no Elementor content saved yet (its text is still the
		 * block or classic editor's, which Elementor only shows converted): nothing can be shown
		 * in another language until it is saved once in Elementor. `title` is the page's title in
		 * the language, for the canvas.
		 *
		 * @return array{widgets:array<string,string>,elements:array<string,array>,built:bool,title:string}
		 */
		public static function texts( $post_id, $lang, $from = '' ) {
			$out    = array(
				'widgets'  => array(),
				'elements' => array(),
				'built'    => false,
				'title'    => self::title_in( (int) $post_id, (string) $lang ),
			);
			$tree   = self::elementor_stored_tree( (int) $post_id );
			$out['built'] = null !== $tree;
			if ( ! $tree ) {
				return $out;
			}
			$in     = function ( $code ) use ( $tree, $post_id ) {
				return '' === (string) $code ? $tree : self::elementor_tree( $tree, self::values( (int) $post_id, (string) $code ) );
			};
			$target = self::element_texts( $in( $lang ) );
			$other  = (string) $from === (string) $lang ? $target : self::element_texts( $in( $from ) );
			$out['widgets'] = $target['widgets'];
			foreach ( $target['elements'] as $id => $entry ) {
				// Settings the other language set and this one leaves at the default: reset them.
				if ( isset( $other['elements'][ $id ]['fields'] ) ) {
					foreach ( $other['elements'][ $id ]['fields'] as $key => $value ) {
						if ( ! array_key_exists( $key, isset( $entry['fields'] ) ? $entry['fields'] : array() ) ) {
							$entry['fields'][ $key ] = null;
						}
					}
				}
				$out['elements'][ $id ] = $entry;
			}
			return $out;
		}

		/**
		 * A page's saved Elementor elements, or null when it has no Elementor content saved yet.
		 *
		 * @param int $post_id Post ID.
		 * @return array|null
		 */
		private static function elementor_stored_tree( $post_id ) {
			$stored = self::stored( (int) $post_id, '_elementor_data' );
			$tree   = is_array( $stored ) ? $stored : ( is_string( $stored ) && '' !== $stored ? json_decode( $stored, true ) : null );
			return is_array( $tree ) ? $tree : null;
		}

		/**
		 * A page's title in a language as plain text (its translation, else the original's).
		 *
		 * @param int    $post_id Post ID.
		 * @param string $lang    Language code ('' = the original).
		 * @return string
		 */
		private static function title_in( $post_id, $lang ) {
			$title = (string) get_post_field( 'post_title', (int) $post_id, 'raw' );
			if ( '' !== (string) $lang ) {
				$values = self::values( (int) $post_id, (string) $lang );
				if ( isset( $values['f:post_title'] ) && '' !== $values['f:post_title'] ) {
					$title = (string) $values['f:post_title'];
				}
			}
			return html_entity_decode( wp_strip_all_tags( $title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}

		/**
		 * `the_title` (20): in the Elementor editor's preview frame opened in a language, the page's
		 * title is the language's (the theme prints it outside Elementor's content).
		 *
		 * @param string $title   Title.
		 * @param int    $post_id Post ID.
		 * @return string
		 */
		public static function elementor_preview_title( $title, $post_id = 0 ) {
			$post_id = (int) $post_id;
			if ( $post_id <= 0 || is_admin() || (int) self::req( 'elementor-preview' ) !== $post_id || '' === self::req( self::ARG ) ) {
				return $title;
			}
			list( $lang ) = self::elementor_request( $post_id );
			if ( '' === $lang ) {
				return $title;
			}
			$values = Uich_L10n_Units::values( 'post', $post_id, $lang );
			if ( ! isset( $values['f:post_title'] ) || '' === (string) $values['f:post_title'] ) {
				return $title;
			}
			// As on the page in the language (Uich_L10n_Overlay_Posts::title_of()): the original's
			// title is replaced inside what the theme was given ("Private: …" keeps its prefix).
			$raw = (string) get_post_field( 'post_title', $post_id, 'raw' );
			if ( (string) $title === $raw ) {
				return (string) $values['f:post_title'];
			}
			$at = '' === $raw ? false : strpos( (string) $title, $raw );
			return false === $at ? $title : substr_replace( (string) $title, (string) $values['f:post_title'], $at, strlen( $raw ) );
		}

		/**
		 * Composer sections and translated widget settings of a tree, by element ID.
		 *
		 * @param array $tree Elementor tree.
		 * @return array{widgets:array<string,string>,elements:array<string,array>}
		 */
		private static function element_texts( array $tree ) {
			$out    = array(
				'widgets'  => array(),
				'elements' => array(),
			);
			$walk   = function ( array $elements ) use ( &$walk, &$out ) {
				foreach ( $elements as $el ) {
					if ( ! is_array( $el ) || ! isset( $el['id'] ) ) {
						continue;
					}
					$id       = (string) $el['id'];
					$settings = isset( $el['settings'] ) && is_array( $el['settings'] ) ? $el['settings'] : array();
					if ( function_exists( 'uichemy_is_composer_widget_node' ) && uichemy_is_composer_widget_node( $el ) ) {
						if ( isset( $settings['raw_html'] ) && is_string( $settings['raw_html'] ) ) {
							$out['widgets'][ $id ] = $settings['raw_html'];
						}
					} elseif ( isset( $el['widgetType'] ) && class_exists( 'Uich_L10n_Elementor_Data' ) && ( Uich_L10n_Elementor_Data::spec( (string) $el['widgetType'] )['fields'] || Uich_L10n_Elementor_Data::spec( (string) $el['widgetType'] )['repeaters'] ) ) {
						$spec  = Uich_L10n_Elementor_Data::spec( (string) $el['widgetType'] );
						$entry = array();
						foreach ( isset( $spec['fields'] ) ? (array) $spec['fields'] : array() as $key ) {
							if ( array_key_exists( $key, $settings ) ) {
								$entry['fields'][ $key ] = $settings[ $key ];
							}
						}
						foreach ( isset( $spec['repeaters'] ) ? (array) $spec['repeaters'] : array() as $rep => $keys ) {
							if ( empty( $settings[ $rep ] ) || ! is_array( $settings[ $rep ] ) ) {
								continue;
							}
							foreach ( $settings[ $rep ] as $item ) {
								if ( ! is_array( $item ) || empty( $item['_id'] ) ) {
									continue;
								}
								$row = array( '_id' => (string) $item['_id'] );
								foreach ( (array) $keys as $key ) {
									if ( array_key_exists( $key, $item ) ) {
										$row[ $key ] = $item[ $key ];
									}
								}
								$entry['repeaters'][ $rep ][] = $row;
							}
						}
						if ( $entry ) {
							$out['elements'][ $id ] = $entry;
						}
					}
					if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
						$walk( $el['elements'] );
					}
				}
			};
			$walk( $tree );
			return $out;
		}

		/**
		 * `GET /l10n/editor/texts`.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response
		 */
		public static function rest_texts( $request ) {
			$id   = (int) $request['id'];
			$lang = self::valid( $id, (string) $request['lang'] );
			$from = self::valid( $id, (string) $request['from'] );
			$out  = self::texts( $id, $lang, $from );
			$out['lang']    = $lang;
			$out['preview'] = '' === $lang ? '' : self::preview_url( $id, $lang );
			$res = rest_ensure_response( $out );
			$res->header( 'Cache-Control', 'no-store' );
			return $res;
		}

		/**
		 * What the menu offers for AI translation, or null when this person may not start it.
		 *
		 * @param int $post_id Post ID.
		 * @return array|null { engine, ready, relay, pro, message, setup, upgrade }
		 */
		private static function ai( $post_id ) {
			if ( ! class_exists( 'Uich_L10n_Admin_Objects' ) || ! class_exists( 'Uich_L10n_Admin_Service' ) || ! Uich_L10n_Core::may_start_ai() || ! Uich_L10n_Admin_Objects::can_ai( 'post', (int) $post_id ) ) {
				return null;
			}
			$engine = Uich_L10n_Admin_Service::engine();
			$code   = isset( $engine['error']['code'] ) ? (string) $engine['error']['code'] : '';
			$relay  = 'cli' === (string) $engine['id']; // Runs from the Multilingual screen (Uich_L10n_Relay).
			$screen = class_exists( 'Uich_L10n_Admin' ) ? admin_url( Uich_L10n_Admin::ROUTE ) : admin_url( 'admin.php?page=uichemy' );
			return array(
				'engine'  => (string) $engine['id'],
				'ready'   => ! empty( $engine['available'] ),
				'relay'   => $relay,
				'pro'     => 'uich_l10n_ai_pro' === $code,
				'message' => isset( $engine['error']['message'] ) ? (string) $engine['error']['message'] : '',
				'setup'   => 'core' === (string) $engine['id'] && isset( $engine['connectors'] ) ? (string) $engine['connectors'] : $screen,
				'screen'  => $screen,
				'upgrade' => isset( $engine['upgrade'] ) ? (string) $engine['upgrade'] : '',
			);
		}

		/**
		 * `GET /l10n/editor`.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response
		 */
		public static function rest_menu( $request ) {
			$id   = (int) $request['id'];
			$lang = self::valid( $id, (string) $request['lang'] );
			$res  = rest_ensure_response( self::menu( $id, '', $lang ) );
			$res->header( 'Cache-Control', 'no-store' );
			return $res;
		}

		/**
		 * Enqueue the menu.
		 *
		 * @param int    $post_id Post ID.
		 * @param string $context elementor | gutenberg | bricks.
		 * @param string $lang    The open language.
		 * @return void
		 */
		private static function enqueue( $post_id, $context, $lang ) {
			if ( ! defined( 'UICHEMY_BUILD_PATH' ) || ! defined( 'UICHEMY_BUILD_URL' ) ) {
				return;
			}
			$asset_file = UICHEMY_BUILD_PATH . 'l10n-editor.asset.php';
			$js_file    = UICHEMY_BUILD_PATH . 'l10n-editor.js';
			if ( ! file_exists( $asset_file ) || ! file_exists( $js_file ) ) {
				return;
			}
			$asset = include $asset_file;
			$deps  = isset( $asset['dependencies'] ) ? (array) $asset['dependencies'] : array();
			$ver   = isset( $asset['version'] ) ? $asset['version'] : filemtime( $js_file );
			if ( 'gutenberg' !== $context ) {
				$deps = array_values( array_diff( $deps, array( 'wp-edit-post', 'wp-editor', 'wp-plugins', 'wp-block-editor', 'wp-blocks', 'wp-data', 'wp-api-fetch' ) ) );
			} else {
				$deps = array_values( array_unique( array_merge( $deps, array( 'wp-data', 'wp-api-fetch' ) ) ) );
			}
			// In the block editor the script loads in the head: its request middleware must be in
			// place before the editor's first request for the post.
			wp_enqueue_script( self::HANDLE, UICHEMY_BUILD_URL . 'l10n-editor.js', $deps, $ver, 'gutenberg' !== $context );
			wp_set_script_translations( self::HANDLE, 'uichemy' );
			if ( file_exists( UICHEMY_BUILD_PATH . 'l10n-editor.css' ) ) {
				wp_enqueue_style( self::HANDLE, UICHEMY_BUILD_URL . 'l10n-editor.css', array(), $ver );
			}
			$data         = self::menu( (int) $post_id, $context, $lang );
			$data['root'] = esc_url_raw( rest_url() );
			$data['nonce'] = wp_create_nonce( 'wp_rest' );
			$data['param'] = self::PARAM;
			$data['hidden'] = self::hidden_images( (int) $post_id );
			wp_add_inline_script( self::HANDLE, 'window.uichemyL10nEditor = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES ) . ';', 'before' );
		}

		/**
		 * The library images hidden on the page in each language (Uich_L10n_Overrides: `@hide`
		 * on every place of an image, Composer or core/image), as file names: the editor's script
		 * dims them in its preview while the page is open in that language. Only the preview's
		 * look changes, never the markup the editor saves. One place of an image hidden alone
		 * is not listed (its file shows elsewhere on the page too).
		 *
		 * @param int $post_id Post ID.
		 * @return array<string,string[]> Language code => file names without extension or size.
		 */
		private static function hidden_images( $post_id ) {
			$out = array();
			if ( ! class_exists( 'Uich_L10n_Overrides' ) ) {
				return $out;
			}
			foreach ( array_keys( Uich_L10n_Languages::secondary() ) as $code ) {
				$files = array();
				foreach ( self::values( (int) $post_id, (string) $code ) as $key => $value ) {
					if ( '' === (string) $value || ! preg_match( '/^ovr:(?:' . preg_quote( Uich_L10n_Overrides::SECTION_IMAGE, '/' ) . '|' . preg_quote( Uich_L10n_Overrides::BLOCK_IMAGE, '/' ) . '):(\d+)@hide$/D', (string) $key, $m ) ) {
						continue;
					}
					$url = (string) wp_get_attachment_url( (int) $m[1] );
					if ( '' === $url ) {
						continue;
					}
					$name = (string) pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_FILENAME );
					$name = (string) preg_replace( '/-scaled$/', '', $name ); // Big images: the sizes keep the original's name.
					if ( '' !== $name ) {
						$files[ $name ] = true;
					}
				}
				if ( $files ) {
					$out[ (string) $code ] = array_keys( $files );
				}
			}
			return $out;
		}

		/**
		 * `elementor/editor/after_enqueue_scripts`.
		 *
		 * @return void
		 */
		public static function elementor_assets() {
			$post_id = (int) self::req( 'post' );
			if ( $post_id <= 0 || ! self::editable( $post_id ) ) {
				return;
			}
			list( $lang ) = self::elementor_request( $post_id );
			self::enqueue( $post_id, 'elementor', $lang );
		}

		/**
		 * `enqueue_block_editor_assets`.
		 *
		 * @return void
		 */
		public static function block_editor_assets() {
			global $pagenow;
			// post-new.php too: a page made with "Add New" gets the menu from the start.
			if ( 'post.php' !== $pagenow && 'post-new.php' !== $pagenow ) {
				return;
			}
			$post = get_post();
			if ( ! $post instanceof WP_Post || ! self::editable( (int) $post->ID, true ) ) {
				return;
			}
			if ( class_exists( 'Uich_L10n_Document' ) && in_array( Uich_L10n_Document::builder( (int) $post->ID ), array( 'elementor', 'bricks', Uich_L10n_Document::CB ), true ) ) {
				return; // Another builder owns the content: its post_content is only a mirror.
			}
			self::enqueue( (int) $post->ID, 'gutenberg', self::valid( (int) $post->ID, self::req( self::ARG ) ) );
		}

		/**
		 * `wp_enqueue_scripts` (30): the Bricks builder window.
		 *
		 * @return void
		 */
		public static function bricks_assets() {
			if ( ! function_exists( 'bricks_is_builder_main' ) || ! bricks_is_builder_main() ) {
				return;
			}
			$post_id = (int) get_queried_object_id();
			if ( $post_id <= 0 || ! self::editable( $post_id ) ) {
				return;
			}
			// This window's own language (its address), which its calls then carry.
			self::enqueue( $post_id, 'bricks', self::valid( $post_id, self::req( self::ARG ) ) );
		}
	}
}
