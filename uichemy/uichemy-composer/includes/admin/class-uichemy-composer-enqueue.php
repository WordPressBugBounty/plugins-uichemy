<?php
/**
 * Loads the Composer composer editor JavaScript and CSS in the Elementor editor.
 *
 * @link       https://posimyth.com/
 * @since      1.0.0
 *
 * @package    UiChemy
 */

/**
 * Exit if accessed directly.
 * */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'UiChemy_Composer_Enqueue' ) ) {

	/**
	 * Enqueues the Composer editor panel + React composer assets.
	 */
	class UiChemy_Composer_Enqueue {

		/**
		 * Whether the live-page (front-end) editor is loading on this request.
		 *
		 * @var bool
		 */
		public static $frontend_editor_active = false;

		/**
		 * Query argument that opens the live-page editor (`?uich_compose=1`). Without
		 * it an editor browsing the site gets the plain page, as a visitor does.
		 *
		 * @var string
		 */
		const COMPOSE_ARG = 'uich_compose';

		/**
		 * User meta: this user's choice for the live-page editor, '1' (open) or '0' (closed
		 * with "Exit UiChemy editor"). Without it the editor is open (compose_default())
		 * for a user who may use it. Saved only from a link that carries COMPOSE_NONCE.
		 *
		 * @var string
		 */
		const COMPOSE_META = 'uich_compose_on';

		/**
		 * Query argument with the nonce of the "Edit with / Exit" links (action COMPOSE_NONCE).
		 * ?uich_compose=0/1 without it still opens or closes the editor for that one page
		 * view, but never saves the choice (QA 14ynqxzfeq5: a GET without a nonce changed it).
		 *
		 * @var string
		 */
		const COMPOSE_NONCE = 'uich_compose_nonce';

		/**
		 * The one instance (created at the bottom of this file), so other hosts
		 * can read the panel config through panel_access_cfg().
		 *
		 * @var UiChemy_Composer_Enqueue|null
		 */
		public static $instance = null;

		/**
		 * The account / role / brand part of `uichComposerEditorCfg` — the keys
		 * every host has to send for the panel to gate features the same way.
		 *
		 * Shared with the Composer Builder (composer-builder/includes/
		 * class-uich-cb-enqueue.php), which mounts the same panel: without these
		 * the panel reads an absent config as "free plan, no restrictions", so a
		 * Pro user saw Pro controls locked and a content-only role kept the Code
		 * tab. Elementor, Gutenberg and Bricks still build their own arrays.
		 *
		 * @return array
		 */
		public static function panel_access_cfg() {
			$self   = self::$instance ? self::$instance : null;
			$access = $self ? $self->access_flags() : array( 'contentOnly' => false, 'features' => array() );
			return array(
				'brand'       => self::brand_cfg(),
				'isPro'       => function_exists( 'uichemy_is_pro' ) ? uichemy_is_pro() : false,
				'proUrl'      => function_exists( 'uichemy_upgrade_url' ) ? uichemy_upgrade_url( 'composer' ) : '',
				'proFeatures' => $self ? $self->pro_feature_flags() : array(),
				'contentOnly' => $access['contentOnly'],
				'features'    => $access['features'],
				'editorMode'  => $self ? $self->editor_mode() : 'both',
				'customFonts' => class_exists( 'UiChemy_Fonts' ) ? UiChemy_Fonts::custom_font_names() : array(),
				'wpAgent'     => $self ? $self->get_wp_agent_config() : array(),
			);
		}

		/**
		 * Initialize the class and set its properties.
		 *
		 * @since   1.0.0
		 */
		public function __construct() {
			add_action( 'elementor/editor/after_enqueue_scripts', array( $this, 'enqueue_composer_editor_script' ) );
			add_filter( 'elementor/document/config', array( $this, 'translation_id_document_config' ), 10, 2 );

			add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_gutenberg_composer_editor_script' ) );
			// Bricks' builder is a front-end template rather than a wp-admin screen,
			// so it has no editor-scripts action to hook directly — bricks_is_builder()
			// gates this on every front-end footer instead (verified pattern from a
			// real third-party Bricks addon). See includes/bricks/ for the rest of the
			// (unverified against real Bricks core) integration.
			add_action( 'get_footer', array( $this, 'enqueue_bricks_editor_script' ) );

			// Frontend editor (Phase F1): show the same composer panel on the
			// live page for logged-in editors/admins.
			//
			// Priority 100 so the composer's CSS is enqueued (and printed) AFTER the
			// active theme's stylesheets. On the front end the panel shares the
			// document with the theme, whose global reset (e.g. Hello Elementor
			// reset.css) styles attribute/bare selectors like `[type=button]` and
			// `input[type=text]` at specificity (0,1,0) — the same as the composer's
			// Tailwind utilities. When the theme loaded last it won those ties (pink
			// button borders, wrong padding, collapsed flex rows, etc.). Loading the
			// composer CSS last makes its own rules win, matching the Elementor editor.
			add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend_editor' ), 100 );
			add_action( 'wp_footer', array( $this, 'render_frontend_panel_root' ), 100 );
			// First thing in <head>, ahead of the page's own head code (priority 100),
			// so the page's scripts cannot take the editor's keys, wheel or clicks.
			add_action( 'wp_head', array( $this, 'print_editor_guard' ), -99999 );
			// Right after the page's head code (100), and before the footer scripts
			// (20): undo what it did to the built-in prototypes (see the guard).
			add_action( 'wp_head', array( $this, 'print_editor_depollute' ), 101 );
			add_action( 'wp_footer', array( $this, 'print_editor_depollute' ), 19 );
			add_filter( 'body_class', array( $this, 'frontend_body_class' ) );
			// The live-page editor is open for a user who may use it until "Exit UiChemy
			// editor" in the admin bar (?uich_compose=0 with a nonce) closes it for that
			// user; "Edit with UiChemy" opens it again (compose_requested()).
			add_action( 'admin_bar_menu', array( $this, 'frontend_editor_toolbar' ), 85 );
			// QA #21: the same entry on the Posts / Pages list rows.
			if ( is_admin() ) {
				add_filter( 'post_row_actions', array( $this, 'frontend_editor_row_action' ), 15, 2 );
				add_filter( 'page_row_actions', array( $this, 'frontend_editor_row_action' ), 15, 2 );
			}
			add_action( 'template_redirect', array( $this, 'frontend_editor_nocache' ), 0 );

			// GSAP: load the GSAP libraries inside the Elementor preview iframe so a
			// section whose own JS animates previews while editing. Front-end pages
			// load them on demand from the widget.
			add_action( 'elementor/preview/enqueue_scripts', array( $this, 'enqueue_preview_gsap' ) );
			add_action( 'elementor/preview/enqueue_scripts', array( $this, 'enqueue_preview_three' ) );
			// The design system for the on-canvas toolbar, which renders in THIS
			// document while the panel (and composer.css) lives in the editor window.
			add_action( 'elementor/preview/enqueue_scripts', array( $this, 'enqueue_preview_canvas_css' ) );
			// NOTE: the old "Pick UiChemy" admin-bar node was removed — picking is
			// now driven entirely by the floating radial action button (FAB) that the
			// React composer renders over the canvas, on both the editor and the
			// live front end.
		}

		/**
		 * Enqueue the Composer composer assets inside the Gutenberg block editor.
		 *
		 * Loads the same builder-agnostic panel scripts + React composer bundle that
		 * the Elementor editor uses, plus the dynamic-data (Twig) picker, the
		 * Gutenberg glue adapter, and the block's editor script.
		 *
		 * @return void
		 */
		public function enqueue_gutenberg_composer_editor_script() {
			if ( ! class_exists( 'UiChemy_Composer_Manager' ) ) {
				return;
			}

			$html_editor_settings = wp_enqueue_code_editor( array( 'type' => 'text/html' ) );
			$css_editor_settings  = wp_enqueue_code_editor( array( 'type' => 'text/css' ) );
			$js_editor_settings   = wp_enqueue_code_editor( array( 'type' => 'application/javascript' ) );

			wp_enqueue_style( 'wp-codemirror' );
			wp_enqueue_style( 'code-editor' );
			wp_enqueue_script( 'code-editor' );
			self::keep_underscore_reference();
			wp_enqueue_script( 'wp-theme-plugin-editor' );

			$panel_css = UICHEMY_PATH . 'assets/css/uichemy-composer-editor-panel.css';
			wp_enqueue_style(
				'uichemy-composer-editor-panel',
				UICHEMY_URL . 'assets/css/uichemy-composer-editor-panel.css',
				array(),
				file_exists( $panel_css ) ? filemtime( $panel_css ) : UICHEMY_VERSION
			);
			self::add_wl_icon_css( 'uichemy-composer-editor-panel' );

			$js_base = UICHEMY_PATH . 'assets/js/';
			wp_enqueue_script(
				'uichemy-composer-editor-registry',
				UICHEMY_URL . 'assets/js/uichemy-composer-editor-registry.js',
				array( 'jquery' ),
				filemtime( $js_base . 'uichemy-composer-editor-registry.js' ),
				true
			);

			$panel_html_path = UICHEMY_PATH . 'assets/html/uichemy-composer-editor-panel.html';
			$panel_html      = '';
			if ( is_readable( $panel_html_path ) ) {
				$panel_html = file_get_contents( $panel_html_path );
				if ( ! is_string( $panel_html ) ) {
					$panel_html = '';
				}
			}
			$panel_html = self::brand_panel_html( $panel_html );
			$panel_html = self::translate_panel_html( $panel_html );

			// Was three byte-identical copies of the same array. One builder now,
			// and it is empty unless a build supplies chat (see get_wp_agent_config).
			$wp_agent_config = $this->get_wp_agent_config();

			// Role Manager flags for the panel (contentOnly + per-feature toggles).
			$access = $this->access_flags();

			wp_localize_script(
				'uichemy-composer-editor-registry',
				'uichComposerEditorCfg',
				array(
					// White Label name + logo for the panel's brand mark. Without it
					// the panel has no branding data at all and paints UiChemy's mark
					// on every white-labelled site.
					'brand'          => self::brand_cfg(),
					'html'           => $html_editor_settings,
					'css'            => $css_editor_settings,
					'js'             => $js_editor_settings,
					'pageCode'       => $html_editor_settings,
					'siteCodeEditor' => $html_editor_settings,
					'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
					'ajaxNonce'      => wp_create_nonce( \UiChemy_Composer_Manager::EDITOR_AJAX_NONCE_ACTION ),
					'siteCode'       => \UiChemy_Composer_Manager::get_site_custom_code_option(),
					'canEditSiteCode' => \UiChemy_Composer_Manager::can_edit_site_code(),
					'wpAgent'        => $wp_agent_config,
					'panelHtml'      => $panel_html,
					'isPro'          => uichemy_is_pro(),
					'proUrl'         => uichemy_upgrade_url( 'composer' ),
					'proFeatures'    => $this->pro_feature_flags(),
					// Role Manager flags. Without these the panel treats an absent
					// config as "no restrictions", so a content-only role would keep
					// the Code tab in Gutenberg while losing it in Elementor.
					'contentOnly'    => $access['contentOnly'],
					'noAccess'       => $access['noAccess'],
					'features'       => $access['features'],
					'editorMode'     => $this->editor_mode(),
					// Settings › Fonts uploads, so the Font Family list offers them.
					'customFonts'    => class_exists( 'UiChemy_Fonts' ) ? UiChemy_Fonts::custom_font_names() : array(),
					'postId'         => $this->current_editor_post_id(),
					'builder'        => 'gutenberg',
				)
			);

			wp_enqueue_script(
				'uichemy-composer-editor-helpers',
				UICHEMY_URL . 'assets/js/uichemy-composer-editor-helpers.js',
				array( 'uichemy-composer-editor-registry', 'code-editor', 'wp-theme-plugin-editor', 'wp-i18n' ),
				filemtime( $js_base . 'uichemy-composer-editor-helpers.js' ),
				true
			);
			wp_set_script_translations( 'uichemy-composer-editor-helpers', 'uichemy' );
			wp_enqueue_script(
				'uichemy-composer-editor-panel',
				UICHEMY_URL . 'assets/js/uichemy-composer-editor-panel.js',
				array( 'uichemy-composer-editor-helpers', 'wp-i18n' ),
				filemtime( $js_base . 'uichemy-composer-editor-panel.js' ),
				true
			);
			wp_set_script_translations( 'uichemy-composer-editor-panel', 'uichemy' );
			wp_enqueue_script(
				'uichemy-composer-editor',
				UICHEMY_URL . 'assets/js/uichemy-composer-editor.js',
				array( 'jquery', 'uichemy-composer-editor-panel', 'wp-i18n' ),
				filemtime( $js_base . 'uichemy-composer-editor.js' ),
				true
			);
			wp_set_script_translations( 'uichemy-composer-editor', 'uichemy' );
			/**
			 * Let this build add its own editor scripts after the shared panel ones.
			 *
			 * Pro hooks this to enqueue the AI-chat runtime (uichemy-composer-wp-agent.js
			 * + uichemy-composer-chat.js), which Free does not ship at all. Fires in every
			 * builder context, so a listener may depend on 'uichemy-composer-editor'.
			 *
			 * @param string $js_base Absolute path to assets/js/ (for filemtime cache-busting).
			 */
			do_action( 'uichemy/composer/enqueue_editor_scripts', $js_base );

			// React composer bundle (defines window.UichComposerGutenberg).
			$this->enqueue_composer_react();

			// Dynamic-data (Twig) picker: schema + compile + picker + "+ Dynamic"
			// button injector + atom-preview endpoint. Reused verbatim from the
			// Elementor path so tokens/preview are byte-identical.
			if ( class_exists( 'Uich_DD_Enqueue' ) ) {
				\Uich_DD_Enqueue::editor_assets();
			}

			// Gutenberg glue: provides UichSHE.uichOpenComposerTab().
			wp_enqueue_script(
				'uichemy-composer-gutenberg-adapter',
				UICHEMY_URL . 'assets/js/uichemy-composer-gutenberg-adapter.js',
				array( 'uichemy-composer-editor', 'uichemy-composer-composer' ),
				filemtime( $js_base . 'uichemy-composer-gutenberg-adapter.js' ),
				true
			);

			// Shared slot parsing/writing (raw_html -> Text N / Image N fields),
			// used by both this Gutenberg block and the Bricks sidebar UI.
			$slots_js = UICHEMY_PATH . 'assets/js/uichemy-composer-slots.js';
			wp_enqueue_script(
				'uichemy-composer-slots',
				UICHEMY_URL . 'assets/js/uichemy-composer-slots.js',
				array(),
				file_exists( $slots_js ) ? filemtime( $slots_js ) : UICHEMY_VERSION,
				true
			);

			// The block's editor script. Depends on 'uich-dd-picker' because the sidebar's
			// per-slot "Insert dynamic value" button calls window.UichDD.ui.openValue()
			// directly — that must not rely on enqueue call order alone.
			$block_js = UICHEMY_PATH . 'assets/blocks/uichemy-composer/index.js';
			wp_enqueue_script(
				'uichemy-composer-block',
				UICHEMY_URL . 'assets/blocks/uichemy-composer/index.js',
				array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n', 'wp-data', 'uichemy-composer-composer', 'uichemy-composer-gutenberg-adapter', 'uich-dd-picker', 'uichemy-composer-slots' ),
				file_exists( $block_js ) ? filemtime( $block_js ) : UICHEMY_VERSION,
				true
			);

			// The block's index.js localizes its UI through wp.i18n.__( …, 'uichemy' )
			// (inserter title, "Edit Layers/Code/AI", slot labels, empty-state copy).
			// Without this those strings load untranslated no matter what a language
			// pack provides — WordPress only ships a script's JSON translations when
			// the handle is registered for them. Mirrors the dashboard + Nexter scripts.
			wp_set_script_translations( 'uichemy-composer-block', 'uichemy' );

			// White-label block icon + title — parity with the Elementor widget's
			// get_icon() / get_title(). The block's client registration (index.js)
			// reads these to set its inserter / list-view / "Edit …" header icon and
			// label dynamically instead of the hardcoded defaults. (The block
			// CATEGORY heading is white-labeled server-side in
			// UiChemy_Gutenberg_Composer::register_category().)
			$this->localize_block_cfg( 'uichemy-composer-block' );
		}

		/**
		 * Paint an uploaded White Label logo into the widget/element icon.
		 *
		 * Elementor and Bricks both take a CSS CLASS for the icon, never a URL, so
		 * a custom logo can only be delivered as CSS. `.uichemy-composer-icon` draws
		 * our own mark through a mask; the modifier below swaps that mask for the
		 * uploaded image and drops the `currentColor` fill so the artwork keeps its
		 * own colours.
		 *
		 * No-op unless white-labeling is on AND a logo was uploaded AND no dashicon
		 * was picked — in every other case the class is never emitted by get_icon().
		 *
		 * @param string $handle Stylesheet handle to attach the rule to.
		 * @return void
		 */
		private static function add_wl_icon_css( $handle ) {
			$logo = function_exists( 'uich_brand_logo_url' ) ? uich_brand_logo_url() : '';
			if ( '' === $logo ) {
				return;
			}

			wp_add_inline_style(
				$handle,
				'.uichemy-composer-icon--wl::before{'
					. 'background-color:transparent;'
					. '-webkit-mask:none;mask:none;'
					. 'background:url(' . esc_url( $logo ) . ') no-repeat center/contain;'
				. '}'
			);
		}

		/**
		 * Swap the brand mark baked into the panel skeleton for an uploaded logo.
		 *
		 * assets/html/uichemy-composer-editor-panel.html opens with a hardcoded
		 * UiChemy mark. That markup is injected straight into the editor
		 * (uichemy-composer-editor-panel.js sets it as innerHTML), so on a
		 * white-labelled site it painted our logo into the panel header — briefly
		 * even where the React panel later takes the node over.
		 *
		 * Matched on the header wrapper rather than the raw path data so a redesign
		 * of the mark cannot silently un-brand this: if the wrapper is missing the
		 * markup is returned untouched.
		 *
		 * @param string $html Panel markup.
		 * @return string
		 */
		private static function brand_panel_html( $html ) {
			$logo = function_exists( 'uich_brand_logo_url' ) ? uich_brand_logo_url() : '';
			if ( '' === $logo || '' === $html ) {
				return $html;
			}

			$open  = '<div class="uichemy-composer-panel-header-left">';
			$start = strpos( $html, $open );
			if ( false === $start ) {
				return $html;
			}

			$svg_start = strpos( $html, '<svg', $start );
			$svg_end   = strpos( $html, '</svg>', (int) $svg_start );
			if ( false === $svg_start || false === $svg_end ) {
				return $html;
			}

			$img = sprintf(
				'<img src="%1$s" alt="%2$s" width="24" height="24" style="border-radius:4px;display:block;object-fit:contain" />',
				esc_url( $logo ),
				esc_attr( function_exists( 'uich_brand_name' ) ? uich_brand_name() : '' )
			);

			return substr( $html, 0, $svg_start ) . $img . substr( $html, $svg_end + strlen( '</svg>' ) );
		}

		/**
		 * Translate the static panel template.
		 *
		 * The template is a plain HTML file, so its strings never reach the POT on their
		 * own. Every user-facing label is listed here as a literal __() call (which is what
		 * makes it extractable); the template's text nodes and title / placeholder /
		 * aria-label / alt attributes are then swapped for the translation. CSS keyword
		 * options (absolute, flex, ...) and example values are deliberately not listed.
		 *
		 * @param string $html Template markup.
		 * @return string
		 */
		private static function translate_panel_html( $html ) {
			if ( '' === $html ) {
				return $html;
			}

			$strings = array(
				'AI Data Sending' => __( 'AI Data Sending', 'uichemy' ),
				'Add class, then press Enter' => __( 'Add class, then press Enter', 'uichemy' ),
				'Align Items' => __( 'Align Items', 'uichemy' ),
				'Applied Classes' => __( 'Applied Classes', 'uichemy' ),
				'Attach image' => __( 'Attach image', 'uichemy' ),
				'Background' => __( 'Background', 'uichemy' ),
				'Background Color' => __( 'Background Color', 'uichemy' ),
				'Before </body> on the entire site' => __( 'Before </body> on the entire site', 'uichemy' ),
				'Before </body> on this page only' => __( 'Before </body> on this page only', 'uichemy' ),
				'Before </head> on the entire site' => __( 'Before </head> on the entire site', 'uichemy' ),
				'Before </head> on this page only' => __( 'Before </head> on this page only', 'uichemy' ),
				'Border' => __( 'Border', 'uichemy' ),
				'Border Color' => __( 'Border Color', 'uichemy' ),
				'Border Radius' => __( 'Border Radius', 'uichemy' ),
				'Border Type' => __( 'Border Type', 'uichemy' ),
				'Border Width' => __( 'Border Width', 'uichemy' ),
				'Bottom' => __( 'Bottom', 'uichemy' ),
				'Box Sizing' => __( 'Box Sizing', 'uichemy' ),
				'Change Image' => __( 'Change Image', 'uichemy' ),
				'Chat' => __( 'Chat', 'uichemy' ),
				'Choose global background color' => __( 'Choose global background color', 'uichemy' ),
				'Choose global color' => __( 'Choose global color', 'uichemy' ),
				'Choose global text color' => __( 'Choose global text color', 'uichemy' ),
				'Classes on this element' => __( 'Classes on this element', 'uichemy' ),
				'Clear element selection' => __( 'Clear element selection', 'uichemy' ),
				'Code' => __( 'Code', 'uichemy' ),
				'Code groups' => __( 'Code groups', 'uichemy' ),
				'Column Gap' => __( 'Column Gap', 'uichemy' ),
				'Copy' => __( 'Copy', 'uichemy' ),
				'Custom Attributes' => __( 'Custom Attributes', 'uichemy' ),
				'Dashed' => __( 'Dashed', 'uichemy' ),
				'Direct Editor' => __( 'Direct Editor', 'uichemy' ),
				'Display' => __( 'Display', 'uichemy' ),
				'Example: data-id|123 || aria-label|Read more' => __( 'Example: data-id|123 || aria-label|Read more', 'uichemy' ),
				'Dotted' => __( 'Dotted', 'uichemy' ),
				'Double' => __( 'Double', 'uichemy' ),
				'Elementor Globals Editor' => __( 'Elementor Globals Editor', 'uichemy' ),
				'Elementor globals snapshot' => __( 'Elementor globals snapshot', 'uichemy' ),
				'Entire Site' => __( 'Entire Site', 'uichemy' ),
				'Flex Direction' => __( 'Flex Direction', 'uichemy' ),
				'Flex Wrap' => __( 'Flex Wrap', 'uichemy' ),
				'Font Family' => __( 'Font Family', 'uichemy' ),
				'Font Size' => __( 'Font Size', 'uichemy' ),
				'Font Style' => __( 'Font Style', 'uichemy' ),
				'Font Weight' => __( 'Font Weight', 'uichemy' ),
				'Format' => __( 'Format', 'uichemy' ),
				'Gap' => __( 'Gap', 'uichemy' ),
				'Globals' => __( 'Globals', 'uichemy' ),
				'Grid Column' => __( 'Grid Column', 'uichemy' ),
				'Grid Row' => __( 'Grid Row', 'uichemy' ),
				'Grid Template Columns' => __( 'Grid Template Columns', 'uichemy' ),
				'Grid Template Rows' => __( 'Grid Template Rows', 'uichemy' ),
				'Groove' => __( 'Groove', 'uichemy' ),
				'Height' => __( 'Height', 'uichemy' ),
				'Hover Off' => __( 'Hover Off', 'uichemy' ),
				'Image' => __( 'Image', 'uichemy' ),
				'Image URL' => __( 'Image URL', 'uichemy' ),
				'Inspect Element' => __( 'Inspect Element', 'uichemy' ),
				'Justify Content' => __( 'Justify Content', 'uichemy' ),
				'Layers' => __( 'Layers', 'uichemy' ),
				'Layout' => __( 'Layout', 'uichemy' ),
				'Left' => __( 'Left', 'uichemy' ),
				'Letter Spacing' => __( 'Letter Spacing', 'uichemy' ),
				'Line Height' => __( 'Line Height', 'uichemy' ),
				'Link URL' => __( 'Link URL', 'uichemy' ),
				'Link values together' => __( 'Link values together', 'uichemy' ),
				'Margin' => __( 'Margin', 'uichemy' ),
				'Max Height' => __( 'Max Height', 'uichemy' ),
				'Max Width' => __( 'Max Width', 'uichemy' ),
				'Min Height' => __( 'Min Height', 'uichemy' ),
				'Min Width' => __( 'Min Width', 'uichemy' ),
				'No image selected' => __( 'No image selected', 'uichemy' ),
				'Opacity' => __( 'Opacity', 'uichemy' ),
				'Open in new tab' => __( 'Open in new tab', 'uichemy' ),
				'Overflow' => __( 'Overflow', 'uichemy' ),
				'Padding' => __( 'Padding', 'uichemy' ),
				'Page' => __( 'Page', 'uichemy' ),
				'Pick an element from the left list to edit its text and link settings.' => __( 'Pick an element from the left list to edit its text and link settings.', 'uichemy' ),
				'Pick element' => __( 'Pick element', 'uichemy' ),
				'Pick element for AI targeting' => __( 'Pick element for AI targeting', 'uichemy' ),
				'Position' => __( 'Position', 'uichemy' ),
				'Read-only · synced with Elementor Site Settings' => __( 'Read-only · synced with Elementor Site Settings', 'uichemy' ),
				'Remove global background color' => __( 'Remove global background color', 'uichemy' ),
				'Remove global text color' => __( 'Remove global text color', 'uichemy' ),
				'Remove inline background color' => __( 'Remove inline background color', 'uichemy' ),
				'Remove inline color' => __( 'Remove inline color', 'uichemy' ),
				'Remove inline text color' => __( 'Remove inline text color', 'uichemy' ),
				'Reset Style' => __( 'Reset Style', 'uichemy' ),
				'Right' => __( 'Right', 'uichemy' ),
				'Row Gap' => __( 'Row Gap', 'uichemy' ),
				'SVG Code' => __( 'SVG Code', 'uichemy' ),
				'UiChemy Composer tabs' => __( 'UiChemy Composer tabs', 'uichemy' ),
				'SVG URL' => __( 'SVG URL', 'uichemy' ),
				'SVG mode' => __( 'SVG mode', 'uichemy' ),
				'Select an element first' => __( 'Select an element first', 'uichemy' ),
				'Selected image preview' => __( 'Selected image preview', 'uichemy' ),
				'Send' => __( 'Send', 'uichemy' ),
				'Solid' => __( 'Solid', 'uichemy' ),
				'Spacing' => __( 'Spacing', 'uichemy' ),
				'Target' => __( 'Target', 'uichemy' ),
				'Text' => __( 'Text', 'uichemy' ),
				'Text Align' => __( 'Text Align', 'uichemy' ),
				'Text Color' => __( 'Text Color', 'uichemy' ),
				'Text Decoration' => __( 'Text Decoration', 'uichemy' ),
				'Text Transform' => __( 'Text Transform', 'uichemy' ),
				'Top' => __( 'Top', 'uichemy' ),
				'Type a prompt...' => __( 'Type a prompt...', 'uichemy' ),
				'Typography' => __( 'Typography', 'uichemy' ),
				'UiChemy Composer tabs' => __( 'Composer tabs', 'uichemy' ),
				'Unselect class' => __( 'Unselect class', 'uichemy' ),
				'Width' => __( 'Width', 'uichemy' ),
				'Z-Index' => __( 'Z-Index', 'uichemy' ),
			);

			$lookup = static function ( $raw ) use ( $strings ) {
				$key = trim( preg_replace( '/\s+/', ' ', html_entity_decode( $raw, ENT_QUOTES, 'UTF-8' ) ) );
				return isset( $strings[ $key ] ) ? $strings[ $key ] : null;
			};

			// Text nodes: >  Some   label  <
			$html = preg_replace_callback(
				'/>(\s*)([^<>]*[A-Za-z][^<>]*?)(\s*)</',
				static function ( $m ) use ( $lookup ) {
					$translated = $lookup( $m[2] );
					return null === $translated ? $m[0] : '>' . $m[1] . esc_html( $translated ) . $m[3] . '<';
				},
				$html
			);

			// Attributes.
			$html = preg_replace_callback(
				'/\b(title|placeholder|aria-label|alt|data-tooltip)="([^"]*)"/',
				static function ( $m ) use ( $lookup ) {
					$translated = $lookup( $m[2] );
					return null === $translated ? $m[0] : $m[1] . '="' . esc_attr( $translated ) . '"';
				},
				$html
			);

			return $html;
		}

		/**
		 * White Label branding for the composer panel.
		 *
		 * Routed through the free plugin's helper so the panel, the dashboard shell
		 * and the admin menu all resolve the brand from one place. Guarded because
		 * this runtime predates that helper and may be loaded without it.
		 *
		 * @return array
		 */
		private static function brand_cfg() {
			return function_exists( 'uich_brand_payload' )
				? uich_brand_payload()
				: array( 'enabled' => 0, 'name' => 'UiChemy', 'logo' => '' );
		}

		/**
		 * Localize the resolved white-label block icon + title onto a script handle
		 * as window.uichUiChemyBlockCfg. Both fall back to the block's own defaults
		 * when white-labeling is off / unset. Mirrors the Elementor widget's
		 * get_icon() and get_title() resolution order.
		 *
		 * @param string $handle Enqueued script handle to attach the data to.
		 * @return void
		 */
		private function localize_block_cfg( $handle ) {
			// Pro-gated read: get_option() would keep a downgraded site white-labelled
			// with no UI left to turn it off.
			$wl    = function_exists( 'uich_brand_wl' ) ? uich_brand_wl() : array();
			$icon  = ''; // empty → index.js draws the brand mark (bundled or custom).
			$title = ''; // empty → index.js keeps its default "Composer".
			$desc  = ''; // empty → index.js keeps its default empty-state description.

			if ( ! empty( $wl['enabled'] ) ) {
				if ( ! empty( $wl['widget_icon'] ) ) {
					$icon = preg_replace( '/^dashicons-/', '', sanitize_html_class( $wl['widget_icon'] ) );
				}
				// get_title() order: widget_name → plugin_name → default.
				if ( ! empty( $wl['widget_name'] ) ) {
					$title = sanitize_text_field( $wl['widget_name'] );
				} elseif ( ! empty( $wl['plugin_name'] ) ) {
					$title = sanitize_text_field( $wl['plugin_name'] );
				}
				// White-label description → the block's empty-state one-liner.
				if ( ! empty( $wl['description'] ) ) {
					$desc = sanitize_textarea_field( $wl['description'] );
				}
			}

			// The editor needs the renderer for runtime_urls() below.
			if ( ! class_exists( 'UiChemy_Composer_Renderer' ) && is_readable( UICHEMY_PATH . 'includes/admin/widgets/class-uichemy-composer-renderer.php' ) ) {
				require_once UICHEMY_PATH . 'includes/admin/widgets/class-uichemy-composer-renderer.php';
			}

			wp_localize_script(
				$handle,
				'uichUiChemyBlockCfg',
				array(
					'icon'        => $icon,
					'title'       => $title,
					'description' => $desc,
					// Used only when no dashicon was picked: a site that uploaded a
					// brand logo but never opened the icon picker would otherwise keep
					// UiChemy's mark in the inserter.
					'logo'        => function_exists( 'uich_brand_logo_url' ) ? uich_brand_logo_url() : '',
					// The block's preview iframe is where the on-canvas toolbar
					// renders, the Gutenberg counterpart of Elementor's preview
					// document (see enqueue_preview_canvas_css()), so it links the
					// same stylesheet. Empty when the build is missing.
					'canvasCss'   => $this->canvas_css_url(),
					// GSAP / three.js URLs for the block preview iframe.
					'runtime'     => ( class_exists( 'UiChemy_Composer_Renderer' ) && method_exists( 'UiChemy_Composer_Renderer', 'runtime_urls' ) )
						? UiChemy_Composer_Renderer::runtime_urls()
						: array( 'gsap' => array(), 'three' => '' ),
					// Whether the preview iframe may run the section's JS and
					// third-party assets. Same rule as the front end.
					'canRunCode'  => self::block_preview_can_run_code(),
				)
			);
		}

		/**
		 * May the block editor preview run section JS / 3rd-party assets?
		 *
		 * The front end prints a block's JS only when the post's author may publish
		 * code (Uich_Dynamic::author_trusted()). The preview follows the same rule,
		 * and additionally needs the person viewing it to hold `unfiltered_html`.
		 *
		 * @return bool
		 */
		private static function block_preview_can_run_code() {
			if ( ! current_user_can( 'unfiltered_html' ) ) {
				return false;
			}
			$post    = get_post();
			$post_id = $post instanceof \WP_Post ? (int) $post->ID : 0;
			if ( ! $post_id ) {
				return true;
			}
			if ( class_exists( 'Uich_Dynamic' ) && method_exists( 'Uich_Dynamic', 'author_trusted' ) ) {
				return Uich_Dynamic::author_trusted( $post_id );
			}
			$author = (int) $post->post_author;
			return $author > 0 && user_can( $author, 'unfiltered_html' );
		}

		/**
		 * Enqueue the Composer composer assets inside the Bricks builder.
		 *
		 * Verified live against a real Bricks 2.x install — see
		 * includes/bricks/class-uichemy-bricks-composer.php and
		 * assets/js/uichemy-composer-bricks-adapter.js for what was confirmed.
		 * The panel scripts themselves are the identical, already-proven handles
		 * the Elementor/Gutenberg paths use; only the Bricks-specific glue
		 * adapter at the end is unique to this builder.
		 *
		 * @return void
		 */
		public function enqueue_bricks_editor_script() {
			if ( ! function_exists( 'bricks_is_builder' ) || ! bricks_is_builder() ) {
				return;
			}
			if ( ! class_exists( 'UiChemy_Composer_Manager' ) ) {
				return;
			}

			$html_editor_settings = wp_enqueue_code_editor( array( 'type' => 'text/html' ) );
			$css_editor_settings  = wp_enqueue_code_editor( array( 'type' => 'text/css' ) );
			$js_editor_settings   = wp_enqueue_code_editor( array( 'type' => 'application/javascript' ) );

			wp_enqueue_style( 'wp-codemirror' );
			wp_enqueue_style( 'code-editor' );
			wp_enqueue_script( 'code-editor' );
			self::keep_underscore_reference();
			wp_enqueue_script( 'wp-theme-plugin-editor' );

			// Dashicons font in the Bricks builder — the Bricks element's icon is
			// white-labeled to a dashicons class (see UiChemy_Bricks_Composer's
			// constructor) when white-labeling is enabled, and Bricks runs on the
			// front end where dashicons isn't loaded by default, so the glyph would
			// otherwise render blank. Harmless when the default Themify icon is used.
			wp_enqueue_style( 'dashicons' );

			// Per-slot field styling (.uichemy-slot-row / -input-wrap / -field-input /
			// -dynamic-btn / -image-thumb). Originally Gutenberg-only (loaded via
			// block.json's editorStyle, which only fires in the block editor) — the
			// Bricks sidebar's slots UI reuses these exact class names, so it needs
			// this file enqueued explicitly here too.
			$slots_css = UICHEMY_PATH . 'assets/blocks/uichemy-composer/editor.css';
			wp_enqueue_style(
				'uichemy-composer-editor-style',
				UICHEMY_URL . 'assets/blocks/uichemy-composer/editor.css',
				array(),
				file_exists( $slots_css ) ? filemtime( $slots_css ) : UICHEMY_VERSION
			);

			$panel_css = UICHEMY_PATH . 'assets/css/uichemy-composer-editor-panel.css';
			wp_enqueue_style(
				'uichemy-composer-editor-panel',
				UICHEMY_URL . 'assets/css/uichemy-composer-editor-panel.css',
				array(),
				file_exists( $panel_css ) ? filemtime( $panel_css ) : UICHEMY_VERSION
			);
			self::add_wl_icon_css( 'uichemy-composer-editor-panel' );

			$js_base = UICHEMY_PATH . 'assets/js/';
			wp_enqueue_script(
				'uichemy-composer-editor-registry',
				UICHEMY_URL . 'assets/js/uichemy-composer-editor-registry.js',
				array( 'jquery' ),
				filemtime( $js_base . 'uichemy-composer-editor-registry.js' ),
				true
			);

			$panel_html_path = UICHEMY_PATH . 'assets/html/uichemy-composer-editor-panel.html';
			$panel_html      = '';
			if ( is_readable( $panel_html_path ) ) {
				$panel_html = file_get_contents( $panel_html_path );
				if ( ! is_string( $panel_html ) ) {
					$panel_html = '';
				}
			}
			$panel_html = self::brand_panel_html( $panel_html );
			$panel_html = self::translate_panel_html( $panel_html );

			// Was three byte-identical copies of the same array. One builder now,
			// and it is empty unless a build supplies chat (see get_wp_agent_config).
			$wp_agent_config = $this->get_wp_agent_config();

			// Role Manager flags for the panel (contentOnly + per-feature toggles).
			$access = $this->access_flags();

			wp_localize_script(
				'uichemy-composer-editor-registry',
				'uichComposerEditorCfg',
				array(
					// White Label name + logo for the panel's brand mark. Without it
					// the panel has no branding data at all and paints UiChemy's mark
					// on every white-labelled site.
					'brand'          => self::brand_cfg(),
					'html'           => $html_editor_settings,
					'css'            => $css_editor_settings,
					'js'             => $js_editor_settings,
					'pageCode'       => $html_editor_settings,
					'siteCodeEditor' => $html_editor_settings,
					'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
					'ajaxNonce'      => wp_create_nonce( \UiChemy_Composer_Manager::EDITOR_AJAX_NONCE_ACTION ),
					'siteCode'       => \UiChemy_Composer_Manager::get_site_custom_code_option(),
					'canEditSiteCode' => \UiChemy_Composer_Manager::can_edit_site_code(),
					'wpAgent'        => $wp_agent_config,
					'panelHtml'      => $panel_html,
					'isPro'          => uichemy_is_pro(),
					'proUrl'         => uichemy_upgrade_url( 'composer' ),
					'proFeatures'    => $this->pro_feature_flags(),
					// Role Manager flags — see the Gutenberg context above.
					'contentOnly'    => $access['contentOnly'],
					'noAccess'       => $access['noAccess'],
					'features'       => $access['features'],
					'editorMode'     => $this->editor_mode(),
					// Settings › Fonts uploads, so the Font Family list offers them.
					'customFonts'    => class_exists( 'UiChemy_Fonts' ) ? UiChemy_Fonts::custom_font_names() : array(),
					'postId'         => $this->current_editor_post_id(),
					'builder'        => 'bricks',
				)
			);

			wp_enqueue_script(
				'uichemy-composer-editor-helpers',
				UICHEMY_URL . 'assets/js/uichemy-composer-editor-helpers.js',
				array( 'uichemy-composer-editor-registry', 'code-editor', 'wp-theme-plugin-editor', 'wp-i18n' ),
				filemtime( $js_base . 'uichemy-composer-editor-helpers.js' ),
				true
			);
			wp_set_script_translations( 'uichemy-composer-editor-helpers', 'uichemy' );
			wp_enqueue_script(
				'uichemy-composer-editor-panel',
				UICHEMY_URL . 'assets/js/uichemy-composer-editor-panel.js',
				array( 'uichemy-composer-editor-helpers', 'wp-i18n' ),
				filemtime( $js_base . 'uichemy-composer-editor-panel.js' ),
				true
			);
			wp_set_script_translations( 'uichemy-composer-editor-panel', 'uichemy' );
			wp_enqueue_script(
				'uichemy-composer-editor',
				UICHEMY_URL . 'assets/js/uichemy-composer-editor.js',
				array( 'jquery', 'uichemy-composer-editor-panel', 'wp-i18n' ),
				filemtime( $js_base . 'uichemy-composer-editor.js' ),
				true
			);
			wp_set_script_translations( 'uichemy-composer-editor', 'uichemy' );
			/**
			 * Let this build add its own editor scripts after the shared panel ones.
			 *
			 * Pro hooks this to enqueue the AI-chat runtime (uichemy-composer-wp-agent.js
			 * + uichemy-composer-chat.js), which Free does not ship at all. Fires in every
			 * builder context, so a listener may depend on 'uichemy-composer-editor'.
			 *
			 * @param string $js_base Absolute path to assets/js/ (for filemtime cache-busting).
			 */
			do_action( 'uichemy/composer/enqueue_editor_scripts', $js_base );

			// React composer bundle (defines window.UichComposerGutenberg — the name
			// is legacy from the Gutenberg integration, but the bundle itself is
			// builder-agnostic; both adapters read the same global).
			$this->enqueue_composer_react();

			// Dynamic-data (Twig) picker: schema + compile + picker + "+ Dynamic"
			// button injector + atom-preview endpoint. Reused verbatim so
			// tokens/preview are byte-identical across all three builders.
			if ( class_exists( 'Uich_DD_Enqueue' ) ) {
				\Uich_DD_Enqueue::editor_assets();
			}

			// Shared slot parsing/writing (raw_html -> Text N / Image N fields),
			// used by both the Bricks sidebar UI and the Gutenberg block.
			$slots_js = UICHEMY_PATH . 'assets/js/uichemy-composer-slots.js';
			wp_enqueue_script(
				'uichemy-composer-slots',
				UICHEMY_URL . 'assets/js/uichemy-composer-slots.js',
				array(),
				file_exists( $slots_js ) ? filemtime( $slots_js ) : UICHEMY_VERSION,
				true
			);

			// Bricks glue: injects the launcher button + per-slot fields into the
			// element's info controls and syncs edits into the `uichemy_settings`
			// textarea control. Verified live against a real Bricks 2.x install.
			$bricks_adapter_js = UICHEMY_PATH . 'assets/js/uichemy-composer-bricks-adapter.js';
			wp_enqueue_script(
				'uichemy-composer-bricks-adapter',
				UICHEMY_URL . 'assets/js/uichemy-composer-bricks-adapter.js',
				array( 'uichemy-composer-editor', 'uichemy-composer-composer', 'uich-dd-picker', 'uichemy-composer-slots', 'wp-i18n' ),
				file_exists( $bricks_adapter_js ) ? filemtime( $bricks_adapter_js ) : UICHEMY_VERSION,
				true
			);
			wp_set_script_translations( 'uichemy-composer-bricks-adapter', 'uichemy' );

			// Tailwind preflight makes <img>/<svg> block; restore inline on Bricks' loading screen so its version badge sits beside the logo.
			wp_add_inline_style(
				'uichemy-composer-composer',
				'#bricks-preloader img,#bricks-preloader svg{display:inline;vertical-align:baseline;}'
			);

			// Theme Builder header/footer around Bricks' canvas; builder window only (the canvas is a builder request too).
			if ( function_exists( 'bricks_is_builder_main' ) && bricks_is_builder_main() && class_exists( 'UiChemy_Locations' ) ) {
				$locations = UiChemy_Locations::editor_locations( get_queried_object_id() );
				if ( ! empty( $locations ) ) {
					$locations_js = UICHEMY_PATH . 'assets/js/uichemy-composer-bricks-locations.js';
					wp_enqueue_script(
						'uichemy-composer-bricks-locations',
						UICHEMY_URL . 'assets/js/uichemy-composer-bricks-locations.js',
						array(),
						file_exists( $locations_js ) ? filemtime( $locations_js ) : UICHEMY_VERSION,
						true
					);
					wp_add_inline_script(
						'uichemy-composer-bricks-locations',
						'window.uichBricksLocations = ' . wp_json_encode( array( 'locations' => $locations ) ) . ';',
						'before'
					);
				}
			}
		}

		/**
		 * Whether the frontend UiChemy editor should load for the current request.
		 *
		 * Gated to logged-in users who can edit content, on singular front-end
		 * views only — never in wp-admin or the Elementor preview/editor.
		 *
		 * @return bool
		 */
		/**
		 * Save WordPress's underscore before page code can replace it.
		 *
		 * code-editor.js reads the global `_` when it lints (`_.isEqual`). On the live
		 * page the editor shares the window with section scripts, and a library built
		 * as ES module code but loaded as a classic script (a minified Lenis, for one)
		 * declares `function _` at the top level, which replaces underscore and crashes
		 * the Code tab and the media library. The reference lets `_` be repaired.
		 *
		 * @return void
		 */
		public static function keep_underscore_reference() {
			static $done = false;
			if ( $done ) {
				return;
			}
			$done = true;
			wp_add_inline_script( 'underscore', 'window.uichemyUnderscore = window._;', 'after' );
			// Repair on DOMContentLoaded, registered before jQuery so it runs ahead of
			// every ready handler (wp.media builds its views there and calls `_.isArray`).
			// The name is not simply taken back, so the page code that declared it keeps
			// working. A page `_` that is a function becomes a hybrid: called with nothing,
			// a plain object or an array (how WordPress wraps values: `_( options )`) it is
			// underscore; called with anything else (a selector string, a number, an element)
			// it is the page's own function. Either way it carries underscore's methods.
			wp_add_inline_script(
				'jquery-core',
				'window.uichemyRepairUnderscore=function(){var u=window.uichemyUnderscore,c=window._,k,h,ts=Object.prototype.toString;if(!u||c===u||(c&&c.__uichHybrid)){return;}if("function"===typeof c){h=function(a){var plain=arguments.length===0||a===undefined||Array.isArray(a)||"[object Object]"===ts.call(a);return plain?u.apply(this,arguments):c.apply(this,arguments);};for(k in u){if("function"===typeof u[k]){h[k]=u[k];}}for(k in c){if(Object.prototype.hasOwnProperty.call(c,k)&&!(k in h)){h[k]=c[k];}}h.prototype=u.prototype;h.__uichHybrid=1;window._=h;return;}if(c&&"object"===typeof c){for(k in u){if("function"===typeof u[k]&&"function"!==typeof c[k]){try{c[k]=u[k];}catch(e){}}}}if(!window._||"function"!==typeof window._.isArray){window._=u;}};document.addEventListener("DOMContentLoaded",function(){window.uichemyRepairUnderscore();});',
				'before'
			);
			// DOMContentLoaded is too late when underscore loads in <head>: a page's own
			// `var _ = …` (head code prints after the head scripts) has replaced it before
			// Backbone and the media models run in the footer, and wp.media never builds.
			// Repair right before each of them as well.
			foreach ( array( 'backbone', 'wp-util', 'wp-backbone', 'media-models' ) as $handle ) {
				wp_add_inline_script( $handle, 'window.uichemyRepairUnderscore&&window.uichemyRepairUnderscore();', 'before' );
			}
		}

		/**
		 * Print the editor guard (assets/js/uichemy-editor-guard.js) inline, as the
		 * first script in <head>, on a request where the live-page editor loads or
		 * where Elementor's preview hosts the on-canvas toolbar for an editor.
		 *
		 * The editor's UI shares the document with the page being edited. The guard
		 * keeps the page's own listeners (a carousel eating Space and the arrows, a
		 * full-page slider cancelling the wheel, a right-click blocker) away from
		 * events that start in the editor, and keeps a transform/filter on <body>
		 * from dragging the docked panel along with the page. Inline because it must
		 * run before any other script registers a listener. A visitor never gets it.
		 *
		 * @return void
		 */
		public function print_editor_guard() {
			if ( ! $this->frontend_editor_allowed() && ! $this->elementor_preview_for_editor() ) {
				return;
			}
			$file = UICHEMY_PATH . 'assets/js/uichemy-editor-guard.js';
			if ( ! is_readable( $file ) ) {
				return;
			}
			$js = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin file.
			if ( '' === $js ) {
				return;
			}
			// Where our own scripts load from, so the guard can tell its frames
			// from the page's on any install (a renamed plugin or content folder).
			$own = array();
			foreach ( array( defined( 'UICH_URL' ) ? UICH_URL : '', defined( 'UICH_PRO_URL' ) ? UICH_PRO_URL : '', includes_url( 'js/' ) ) as $url ) {
				$path = $url ? wp_parse_url( $url, PHP_URL_PATH ) : '';
				if ( $path ) {
					$own[] = $path;
				}
			}
			$js = 'var uichGuardOwnPaths=' . wp_json_encode( $own ) . ';' . $js;
			wp_print_inline_script_tag( $js, array( 'id' => 'uichemy-editor-guard' ) );
		}

		/**
		 * Re-run the guard's prototype clean-up (uichemyDepollute) at this point of
		 * the page. Same audience as the guard: editors only.
		 *
		 * @return void
		 */
		public function print_editor_depollute() {
			if ( ! $this->frontend_editor_allowed() && ! $this->elementor_preview_for_editor() ) {
				return;
			}
			wp_print_inline_script_tag( 'window.uichemyDepollute&&window.uichemyDepollute();' );
		}

		/**
		 * Elementor's preview iframe, opened by someone who can edit: the document
		 * the on-canvas toolbar and inline text editing draw into.
		 *
		 * @return bool
		 */
		protected function elementor_preview_for_editor() {
			if ( ! isset( $_GET['elementor-preview'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				return false;
			}
			return is_user_logged_in() && current_user_can( 'edit_posts' );
		}

		/**
		 * Keep WordPress's UMD libraries global when the page loads an AMD loader.
		 *
		 * React, ReactDOM, underscore, Backbone and moment are UMD builds: when they
		 * find `define.amd` (a page that loads require.js, or the Monaco editor's
		 * loader) they register as AMD modules and never set their window global, so
		 * the editor, which reads window.React, did not load at all. `define.amd` is
		 * hidden for the moment each of those scripts runs and put back right after,
		 * so the page's own AMD modules keep working.
		 *
		 * @return void
		 */
		public static function shield_umd_from_amd() {
			static $done = false;
			if ( $done ) {
				return;
			}
			$done = true;
			$hide = '(function(w){var d=w.define;if(typeof d==="function"&&d.amd){w.__uichAmd={define:d,amd:d.amd};try{delete d.amd;}catch(e){d.amd=undefined;}}}(window));';
			$show = '(function(w){var s=w.__uichAmd;if(s){if(w.define===s.define&&!s.define.amd){s.define.amd=s.amd;}w.__uichAmd=null;}}(window));';
			foreach ( array( 'react', 'react-dom', 'react-jsx-runtime', 'underscore', 'backbone', 'moment', 'lodash' ) as $handle ) {
				if ( wp_script_is( $handle, 'registered' ) ) {
					wp_add_inline_script( $handle, $hide, 'before' );
					wp_add_inline_script( $handle, $show, 'after' );
				}
			}
		}

		/**
		 * Whether the live-page editor loads on this request: offered here
		 * (frontend_editor_available()) and asked for (compose_requested()). Every
		 * part of the front-end editor (guard scripts, body class, panel assets,
		 * panel root, the widgets' layer stamps) goes through this one check.
		 *
		 * @return bool
		 */
		public function frontend_editor_allowed() {
			// Availability first: compose_requested() saves the user's choice, so only
			// a user who may use the editor gets the meta (not a Subscriber's ?uich_compose=1).
			return $this->frontend_editor_available() && self::compose_requested();
		}

		/**
		 * Whether the live-page editor was asked for: ?uich_compose=1 / 0 on this
		 * request, else this user's saved choice, else open (compose_default()), so
		 * plain links, bookmarks and old editor links open it for a user who may use
		 * it (QA 14ynqxzfeq5). Only called once frontend_editor_available() said yes
		 * (setting on, Role Manager, a single view).
		 *
		 * The choice is saved only from a link with a valid COMPOSE_NONCE (the admin
		 * bar entry and the Posts / Pages row action, compose_url()); without one the
		 * argument applies to this page view only.
		 *
		 * @return bool
		 */
		protected static function compose_requested() {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only shows or hides the editor on this view; saving is nonce-checked below.
			$arg    = isset( $_GET[ self::COMPOSE_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::COMPOSE_ARG ] ) ) : '';
			$user   = get_current_user_id();
			$stored = $user ? (string) get_user_meta( $user, self::COMPOSE_META, true ) : '';
			$kept   = '' === $stored ? self::compose_default() : '1' === $stored;
			if ( '1' === $arg || '0' === $arg ) {
				$on = '1' === $arg;
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked by wp_verify_nonce().
				$nonce = isset( $_GET[ self::COMPOSE_NONCE ] ) ? (string) wp_unslash( $_GET[ self::COMPOSE_NONCE ] ) : '';
				if ( $user && $on !== $kept && '' !== $nonce && wp_verify_nonce( $nonce, self::COMPOSE_NONCE ) ) {
					update_user_meta( $user, self::COMPOSE_META, $on ? '1' : '0' );
				}
				return $on;
			}
			return $kept;
		}

		/**
		 * Whether the live-page editor is open for a user who never chose (no saved
		 * COMPOSE_META): open, as before the editor needed ?uich_compose=1. Who may
		 * see it at all is decided by frontend_editor_available() first.
		 *
		 * @return bool
		 */
		protected static function compose_default() {
			/**
			 * Filters whether the live-page editor is open for a user who never opened or
			 * exited it.
			 *
			 * @param bool $open Default true.
			 */
			return (bool) apply_filters( 'uichemy_compose_default', true );
		}

		/**
		 * A link that opens (or, with $on false, closes) the live-page editor on $url and
		 * saves that choice for the current user: COMPOSE_ARG plus COMPOSE_NONCE.
		 *
		 * @param string $url Page address.
		 * @param bool   $on  Open (true) or close (false).
		 * @return string
		 */
		public static function compose_url( $url, $on = true ) {
			return add_query_arg(
				array(
					self::COMPOSE_ARG   => $on ? '1' : '0',
					self::COMPOSE_NONCE => wp_create_nonce( self::COMPOSE_NONCE ),
				),
				$url
			);
		}

		/**
		 * Whether the live-page editor may be offered on this page to this user
		 * (setting on, allowed role, a single view, not inside another editor).
		 *
		 * @return bool
		 */
		protected function frontend_editor_available() {
			if ( is_admin() || wp_doing_ajax() ) {
				return false;
			}
			// Dashboard toggle (Settings → "Show editor on the front end"). When off,
			// the live-page editor never loads. Defaults to on to preserve behaviour.
			$settings = wp_parse_args(
				(array) get_option( 'uichemy_settings', array() ),
				array( 'enable_frontend_editor' => 1 )
			);
			if ( empty( $settings['enable_frontend_editor'] ) ) {
				return false;
			}
			// Role Manager gate: an admin may restrict which roles can open the
			// composer at all. Falls back to the historical edit_posts check if the
			// resolver is somehow unavailable.
			$can_edit = class_exists( 'UiChemy_Roles' )
				? UiChemy_Roles::can_edit()
				: ( is_user_logged_in() && current_user_can( 'edit_posts' ) );
			if ( ! $can_edit ) {
				return false;
			}
			if ( ! is_singular() ) {
				return false;
			}
			// Skip only Elementor's own editor preview iframe (?elementor-preview=<id>).
			// A plain WordPress preview (?preview=true) is a real front-end view where
			// the editor SHOULD appear, so it is intentionally allowed.
			if ( isset( $_GET['elementor-preview'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				return false;
			}
			// The Composer Builder's canvas (?uipb_canvas=1) is the real front end
			// shown inside the builder, which already is the editor. A second
			// Composer loaded in there is an invisible panel whose pickers listen
			// to every canvas click.
			if ( class_exists( 'Uich_CB_Canvas' ) && Uich_CB_Canvas::is_canvas() ) {
				return false;
			}
			// A Theme Builder template's isolated preview (?uichemy_tb_preview=<id>,
			// UiChemy_Template_Render::maybe_preview) shows ONE template, not a
			// page: the query underneath is the home page, so an editor here would
			// edit that instead. It is also how the block editor draws the page's
			// header and footer, where the editor's top bar and its 46px offset
			// landed inside the drawn header.
			if ( isset( $_GET['uichemy_tb_preview'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				return false;
			}
			if ( class_exists( '\Elementor\Plugin' )
				&& isset( \Elementor\Plugin::$instance->preview )
				&& method_exists( \Elementor\Plugin::$instance->preview, 'is_preview_mode' )
				&& \Elementor\Plugin::$instance->preview->is_preview_mode() ) {
				return false;
			}
			// Bricks' own builder runs on the FRONT END (?bricks=run), not in
			// wp-admin, so it slips past the is_admin() check above entirely —
			// unlike Elementor/Gutenberg, which are always caught by it. Without
			// this, the live-page editor (uichemy-frontend-bridge.js + its own
			// floating panel/canvas toolbar) mounted a SECOND time inside the
			// actual Bricks builder session, alongside the builder's own
			// legitimate panel (uichemy-composer-bricks-adapter.js) — confirmed
			// live: two independent `#uichemy-composer-floating-panel` instances
			// plus a redundant `#uich-composer-canvas-toolbar` all present at
			// once, reported as a "double navigation" bug.
			if ( function_exists( 'bricks_is_builder' ) && bricks_is_builder() ) {
				return false;
			}
			return true;
		}

		/**
		 * `admin_bar_menu` (85): "Edit with UiChemy" opens the live-page editor on
		 * this page, "Exit UiChemy editor" closes it again.
		 *
		 * @param WP_Admin_Bar $bar Admin bar instance.
		 * @return void
		 */
		public function frontend_editor_toolbar( $bar ) {
			if ( ! $bar instanceof WP_Admin_Bar || ! $this->frontend_editor_available() ) {
				return;
			}
			$url = self::current_url();
			if ( '' === $url ) {
				return;
			}
			$brand = function_exists( 'uich_brand_name' ) ? uich_brand_name() : 'UiChemy';
			$on    = self::compose_requested();
			$bar->add_node(
				array(
					'id'    => 'uichemy-compose',
					'title' => $on
						/* translators: %s: product name, e.g. "UiChemy". */
						? esc_html( sprintf( __( 'Exit %s editor', 'uichemy' ), $brand ) )
						/* translators: %s: product name, e.g. "UiChemy". */
						: esc_html( sprintf( __( 'Edit with %s', 'uichemy' ), $brand ) ),
					'href'  => self::compose_url( $url, ! $on ),
				)
			);
		}

		/**
		 * `post_row_actions` / `page_row_actions` (QA #21): "Edit with UiChemy" on a
		 * published, viewable post opens its live page in the editor. Same gates as
		 * the admin bar entry: the front-end editor setting and the Role Manager.
		 *
		 * @param array   $actions Row actions.
		 * @param WP_Post $post    Post.
		 * @return array
		 */
		public function frontend_editor_row_action( $actions, $post ) {
			if ( ! is_array( $actions ) || ! $post instanceof WP_Post || 'publish' !== $post->post_status
				|| ! is_post_type_viewable( $post->post_type ) || ! current_user_can( 'edit_post', (int) $post->ID ) ) {
				return $actions;
			}
			// A white-labelled site shows no product link; a page built in the builder keeps its
			// own "Edit with" link (priority 10), so the row never shows two with one label.
			if ( isset( $actions['uich_cb_edit'] ) || ( function_exists( 'uich_brand_hidden_from_current_user' ) && uich_brand_hidden_from_current_user() ) ) {
				return $actions;
			}
			$settings = wp_parse_args( (array) get_option( 'uichemy_settings', array() ), array( 'enable_frontend_editor' => 1 ) );
			if ( empty( $settings['enable_frontend_editor'] ) ) {
				return $actions;
			}
			$can_edit = class_exists( 'UiChemy_Roles' ) ? UiChemy_Roles::can_edit() : current_user_can( 'edit_posts' );
			$link     = get_permalink( $post );
			if ( ! $can_edit || ! $link ) {
				return $actions;
			}
			$brand = function_exists( 'uich_brand_name' ) ? uich_brand_name() : 'UiChemy';
			$actions['uichemy-compose'] = sprintf(
				'<a href="%1$s" aria-label="%2$s">%3$s</a>',
				esc_url( self::compose_url( $link, true ) ),
				/* translators: 1: post title, 2: product name, e.g. "UiChemy". */
				esc_attr( sprintf( __( 'Edit “%1$s” with %2$s', 'uichemy' ), _draft_or_post_title( $post ), $brand ) ),
				/* translators: %s: product name, e.g. "UiChemy". */
				esc_html( sprintf( __( 'Edit with %s', 'uichemy' ), $brand ) )
			);
			return $actions;
		}

		/**
		 * `template_redirect` (0): a page opened in the live-page editor is never
		 * cached, so neither the editor nor its layer stamps reach a cached copy.
		 *
		 * @return void
		 */
		public function frontend_editor_nocache() {
			if ( $this->frontend_editor_allowed() && ! headers_sent() ) {
				nocache_headers();
			}
		}

		/**
		 * The address of the current front-end request, on the site's own origin.
		 *
		 * @return string Empty when it cannot be worked out.
		 */
		protected static function current_url() {
			if ( empty( $_SERVER['REQUEST_URI'] ) ) {
				return '';
			}
			$uri   = (string) wp_unslash( $_SERVER['REQUEST_URI'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Path and query re-encoded by esc_url_raw().
			$path  = (string) wp_parse_url( $uri, PHP_URL_PATH );
			$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
			$parts = wp_parse_url( home_url() );
			if ( '' === $path || '/' !== $path[0] || ! is_array( $parts ) || empty( $parts['host'] ) ) {
				return '';
			}
			$origin = ( isset( $parts['scheme'] ) ? $parts['scheme'] : 'http' ) . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
			return esc_url_raw( $origin . $path . ( '' !== $query ? '?' . $query : '' ) );
		}

		/**
		 * Whether the current singular page was built with a UiChemy widget.
		 *
		 * Scans the queried post's Elementor data for a `composer` widget so the
		 * front-end composer only loads on pages that actually contain one.
		 * Note: this checks the queried post's own content; a UiChemy widget that
		 * lives only in an Elementor header/footer/theme-builder template is not
		 * detected here.
		 *
		 * @return bool
		 */
		protected function page_has_composer_widget() {
			$post_id = get_queried_object_id();
			if ( ! $post_id ) {
				return false;
			}
			$data = get_post_meta( $post_id, '_elementor_data', true );
			if ( empty( $data ) || ! is_string( $data ) ) {
				return false;
			}

			// Every name the widget has had, not just the current one: this decides
			// whether the frontend runtime loads at all, so missing a not-yet-migrated
			// page would leave its widget rendered but inert — no picker, no slots.
			foreach ( uichemy_composer_widget_json_needles() as $needle ) {
				if ( false !== strpos( $data, $needle ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * The AI-chat runtime config handed to the composer as
		 * `window.uichComposerEditorCfg.wpAgent` (REST URLs, upload paths, nonce).
		 *
		 * AI Chat is a Pro feature and Free does not ship it, so the default here is
		 * EMPTY. Pro fills it from includes/chat/class-uichemy-chat-assets.php, which
		 * only its own plugin-modules.php loads. Free's composer never reads the value
		 * — its Chat tab is the upsell card. See docs/free-pro-split-plan.md.
		 *
		 * @return array
		 */
		public function get_wp_agent_config() {
			/**
			 * Filter the AI-chat runtime config exposed to the composer.
			 *
			 * @param array $config Empty in Free; populated by Pro's chat module.
			 */
			return (array) apply_filters( 'uichemy/composer/wp_agent_config', array() );
		}

		/**
		 * Role-based access flags shared with the React composer (both the
		 * Elementor-editor and front-end contexts). `contentOnly` restricts the
		 * UI to content editing; `noAccess` marks a user whose role is set to
		 * "No Access" in the Role Manager (can't open the editor — the panel
		 * shows a notice instead of its tabs; administrators are never affected,
		 * see UiChemy_Roles::access_for_user()); `features` gates optional
		 * surfaces (theme builder, design system, AI chat) per the Role Manager
		 * settings.
		 *
		 * When the resolver is unavailable the flags open everything, preserving
		 * the composer's historical behaviour.
		 *
		 * @return array
		 */
		public function access_flags() {
			if ( ! class_exists( 'UiChemy_Roles' ) ) {
				return array(
					'contentOnly' => false,
					'noAccess'    => false,
					'features'    => array(
						'theme_builder' => true,
						'design_system' => true,
						'ai_chat'       => true,
					),
				);
			}
			return array(
				'contentOnly' => UiChemy_Roles::is_content_only(),
				'noAccess'    => ! UiChemy_Roles::can_edit(),
				'features'    => array(
					'theme_builder' => UiChemy_Roles::can_use( 'theme_builder' ),
					'design_system' => UiChemy_Roles::can_use( 'design_system' ),
					'ai_chat'       => UiChemy_Roles::can_use( 'ai_chat' ),
				),
			);
		}

		/**
		 * Which editor mode the composer should expose: 'both' (show the
		 * Design/Developer switch), 'design' (lock to Design), or 'developer' (lock
		 * to Developer). Read into every uichComposerEditorCfg so composer-app.jsx
		 * can gate the switch + Code tab.
		 *
		 * The dashboard "Editor mode" setting is the site-wide default. A Custom
		 * role can narrow it per role via its Design / Developer toggles; every
		 * other user follows the site setting. Resolving here — the single place the
		 * mode is computed — means all call sites get the per-role value for free.
		 *
		 * @return string
		 */
		public function editor_mode() {
			$opts = get_option( 'uichemy_settings', array() );
			$mode = ( is_array( $opts ) && isset( $opts['editor_mode'] ) ) ? (string) $opts['editor_mode'] : 'both';
			$mode = in_array( $mode, array( 'both', 'design', 'developer' ), true ) ? $mode : 'both';

			if ( class_exists( 'UiChemy_Roles' ) ) {
				$mode = UiChemy_Roles::editor_mode_for_user( $mode );
			}
			return $mode;
		}

		/**
		 * The post id currently being edited. Elementor exposes it via
		 * window.elementor.config; Gutenberg/Bricks do NOT, so the chat's page-scope
		 * key ('page-{postId}') came out empty there and every page-scope send died
		 * silently. Localizing this into uichComposerEditorCfg gives the chat a postId
		 * in all builders.
		 *
		 * @return int
		 */
		public function current_editor_post_id() {
			$id = (int) get_the_ID();
			if ( ! $id && function_exists( 'get_queried_object_id' ) ) {
				$id = (int) get_queried_object_id();
			}
			// phpcs:disable WordPress.Security.NonceVerification.Recommended
			if ( ! $id && isset( $_GET['post'] ) ) {
				$id = absint( wp_unslash( $_GET['post'] ) );
			}
			if ( ! $id && isset( $_GET['post_id'] ) ) {
				$id = absint( wp_unslash( $_GET['post_id'] ) );
			}
			if ( ! $id && isset( $_GET['page_id'] ) ) {
				$id = absint( wp_unslash( $_GET['page_id'] ) );
			}
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
			return $id;
		}

		/**
		 * Which composer features this build locks behind Pro, keyed by feature
		 * slug (`true` = locked here, show the upsell instead of the feature).
		 *
		 * Mirrors uichemy_pro_feature_map() on the dashboard side: PHP stays the
		 * single source of truth so the React panel never hard-codes the list.
		 * Pro therefore always ships `false` for every slug.
		 *
		 * @return array<string,bool>
		 */
		public function pro_feature_flags() {
			$locked = array();

			foreach ( uichemy_editor_pro_features() as $feature ) {
				$locked[ $feature ] = ! uichemy_editor_feature_allowed( $feature );
			}

			return $locked;
		}

		/**
		 * Add a marker body class on the frontend when the editor is active so
		 * the floating-panel CSS can position itself.
		 *
		 * @param array $classes Existing body classes.
		 * @return array
		 */
		public function frontend_body_class( $classes ) {
			if ( $this->frontend_editor_allowed() ) {
				$classes[] = 'uichemy-composer-active';
				$classes[] = 'uichemy-frontend-editor';
			}
			return $classes;
		}

		/**
		 * Whether the live-page editor draws its UI in a shadow root (composer-shadow.js).
		 * Off when an older UiChemy Pro is active: its chat looks the panel up in the
		 * document and would lose it. Pro releases that know about the shadow root define
		 * UICH_PRO_SHADOW_AWARE. Sites can turn it off with the `uichemy_composer_shadow_ui`
		 * filter.
		 *
		 * @return bool
		 */
		public static function shadow_ui() {
			return (bool) apply_filters(
				'uichemy_composer_shadow_ui',
				! defined( 'UICH_PRO_VERSION' ) || defined( 'UICH_PRO_SHADOW_AWARE' )
			);
		}

		/**
		 * `print_styles_array` (the live-page editor with the shadow-root UI): the page's
		 * copy of composer.css (`uichemy-composer-composer-layer`, an @import into the
		 * `uich-composer` cascade layer) prints first, so that layer is declared before
		 * any of the theme's and is the page's lowest: every rule of the theme wins over
		 * preflight, also Bricks' own `@layer bricks`. The <link> of composer.css stays
		 * where it was: it never applies to the page (`media="not all"`), and the shadow
		 * root adopts the stylesheets in document order, where the panel's own rules
		 * rely on coming before it (same specificity, later wins).
		 *
		 * @param array $todo Style handles in print order.
		 * @return array
		 */
		public static function composer_css_first( $todo ) {
			$handle = 'uichemy-composer-composer-layer';
			if ( ! is_array( $todo ) || ! in_array( $handle, $todo, true ) ) {
				return $todo;
			}
			return array_merge( array( $handle ), array_values( array_diff( $todo, array( $handle ) ) ) );
		}

		/**
		 * Enqueue the composer panel assets on the live page for editors.
		 *
		 * Reuses the same React build as the Elementor editor. Editing wiring
		 * (frontend bridge) lands in a later phase — F1 renders the panel UI.
		 *
		 * @return void
		 */
		public function enqueue_frontend_editor() {
			if ( ! $this->frontend_editor_allowed() || ! class_exists( 'UiChemy_Composer_Manager' ) ) {
				return;
			}

			// Read by the Composer widget's render(): on a request where the
			// live-page editor loads, each section stamps its elements with their
			// layer paths so the picker can still identify them after the section's
			// own JS has rewritten the DOM. Set here because this is the one place
			// that has already decided the editor is loading for this request.
			self::$frontend_editor_active = true;

			// The media library (window.wp.media) is what every "Choose image /
			// video / poster / audio" button opens (openWpMediaLibrary in
			// composer-media-library.js). The Elementor / Gutenberg / Bricks editor
			// contexts already have it, but the live front end never enqueued it, so
			// on the front end the picker silently did nothing. frontend_editor_allowed()
			// has already gated this to users who may edit, so loading it here is safe.
			wp_enqueue_media();

			$panel_css = UICHEMY_PATH . 'assets/css/uichemy-composer-editor-panel.css';
			wp_enqueue_style(
				'uichemy-composer-editor-panel',
				UICHEMY_URL . 'assets/css/uichemy-composer-editor-panel.css',
				array(),
				file_exists( $panel_css ) ? filemtime( $panel_css ) : UICHEMY_VERSION
			);
			self::add_wl_icon_css( 'uichemy-composer-editor-panel' );

			// The Code tab's CodeMirrorEditor (composer-code-editor.jsx) only
			// initializes CodeMirror when window.wp.codeEditor is present — the
			// editor context gets this via enqueue_composer_editor_script(), but the
			// front end never did, so it silently fell back to a plain unhighlighted
			// textarea. Load the same CodeMirror assets here so the Code tab looks
			// identical on the live page.
			wp_enqueue_code_editor( array( 'type' => 'text/html' ) );
			wp_enqueue_code_editor( array( 'type' => 'text/css' ) );
			wp_enqueue_code_editor( array( 'type' => 'application/javascript' ) );
			wp_enqueue_style( 'wp-codemirror' );
			wp_enqueue_style( 'code-editor' );
			wp_enqueue_script( 'code-editor' );
			self::keep_underscore_reference();
			self::shield_umd_from_amd();
			wp_enqueue_script( 'wp-theme-plugin-editor' );

			// The panel uses position:absolute (correct inside Elementor's preview
			// iframe). On the live page it must be fixed to the viewport, not the
			// document, or it lands at the very bottom of the page and is unseen.
			//
			// Also: the React bundle's composer.css declares a global `body {
			// overflow:hidden; height:100% }` (meant for the editor's own iframe
			// document). On the front end that CSS loads in the MAIN document and
			// kills page scroll — restore it for the live page.
			wp_add_inline_style(
				'uichemy-composer-editor-panel',
				'body.uichemy-frontend-editor .uichemy-composer-floating-panel{position:fixed !important;}'
				. 'html:has(body.uichemy-frontend-editor),body.uichemy-frontend-editor{overflow:visible !important;height:auto !important;}'
			);

			// Pro's extension point — same action the three editor paths fire. The Pro
			// plugin hangs its own editor bundle (the real Chat/Draw tab) off this, and
			// the chat runs on the live front end too, so the seam must exist here as
			// well or Pro users get the upsell card on the front end only.
			do_action( 'uichemy/composer/enqueue_editor_scripts', UICHEMY_PATH . 'assets/js/' );

			// React composer build (registers/enqueues handle 'uichemy-composer-composer'
			// and localizes uichComposerCfg).
			$this->enqueue_composer_react();
			// The page's copy of it prints before the theme's (see composer_css_first()).
			add_filter( 'print_styles_array', array( __CLASS__, 'composer_css_first' ) );

			/*
			 * composer.css is built for documents the composer owns; here it lands in
			 * the VISITOR'S document, where its Tailwind preflight repaints the page
			 * being edited. Measured on a real import (2026-08-24): every Elementor
			 * container grew a 1.5px top+bottom border (preflight's
			 * `*{border-style:solid}` turns any invisible border-width visible) and
			 * html's font-family/line-height were overwritten. Measured again
			 * 2026-12-04 on a Bricks page: every heading the theme left at the
			 * browser's bold drew at 400, and the theme's own `h4{font-size}` and
			 * `img{vertical-align}` were gone: Bricks puts its rules in `@layer
			 * bricks`, and an unlayered rule (preflight) beats any layered one.
			 *
			 * With the editor UI in a shadow root (composer-shadow.js, the default)
			 * the page needs nothing of composer.css but its fonts and the few rules
			 * drawn on the canvas. So, in the page:
			 *   - the <link> WordPress prints is `media="not all"`: it never applies
			 *     to the page, and composer-shadow.js still reads its rules for the
			 *     shadow root (and turns it back on when the shadow UI is off in that
			 *     browser);
			 *   - composer-page.css, the page's share of composer.css (fonts,
			 *     keyframes, the editor's own `uich…` / `.uc-…` rules; no preflight,
			 *     none of the panel's `.panel` / `.btn` / `.field` rules), comes in
			 *     through `@import … layer(uich-composer)`, printed before any theme
			 *     stylesheet (composer_css_first()): the lowest layer of the page;
			 *   - on an older build without composer-page.css, the whole composer.css
			 *     comes in that way instead, and after its preflight `revert` gives
			 *     back the browser's default where the page had nothing else (a
			 *     heading's bold, a list's bullets), as the page shows outside edit
			 *     mode.
			 * The counters on the composer handle below are then for the shadow root
			 * only (it copies that inline style): `uich-html` / `uich-body` exist
			 * only there.
			 *
			 * Without the shadow UI (an older Pro, or the filter) the panel lives in
			 * the page and needs composer.css at full strength: the counters stay as
			 * they were, on the page.
			 */
			$shadow = self::shadow_ui();
			if ( $shadow ) {
				$css_styles = wp_styles();
				$css_obj    = isset( $css_styles->registered['uichemy-composer-composer'] ) ? $css_styles->registered['uichemy-composer-composer'] : null;
				if ( $css_obj && $css_obj->src ) {
					$css_src = (string) $css_obj->src;
					if ( 'rtl' === $css_styles->text_direction && isset( $css_obj->extra['rtl'] ) && 'replace' === $css_obj->extra['rtl'] ) {
						$css_src = (string) preg_replace( '/\.css$/', '-rtl.css', $css_src );
					}
					if ( $css_obj->ver ) {
						$css_src = add_query_arg( 'ver', $css_obj->ver, $css_src );
					}
					$css_obj->args = 'not all';
					wp_register_style( 'uichemy-composer-composer-layer', false, array(), UICHEMY_VERSION );
					wp_enqueue_style( 'uichemy-composer-composer-layer' );

					/*
					 * Even in the lowest layer, composer.css reaches every property the
					 * page leaves unset, and the panel's rules use class names sites use
					 * too (`.panel`, `.btn`, `.field`, `.section`, `.input`…): a site's
					 * `.panel` card took the panel's grid-area and height, in the
					 * logged-in view only. composer-page.css (built next to it by
					 * webpack/composer-page-css-plugin.js) is the page's share of it:
					 * fonts, keyframes and the editor's own `uich…` / `.uc-…` rules, with
					 * no preflight. Older builds without it fall back to the whole file
					 * plus the `revert` patch below.
					 */
					$rtl       = 'rtl' === $css_styles->text_direction && isset( $css_obj->extra['rtl'] ) && 'replace' === $css_obj->extra['rtl'];
					$page_name = $rtl ? 'composer-page-rtl.css' : 'composer-page.css';
					$page_file = UICHEMY_BUILD_PATH . $page_name;
					if ( file_exists( $page_file ) ) {
						wp_add_inline_style(
							'uichemy-composer-composer-layer',
							'@import url("' . esc_url_raw( add_query_arg( 'ver', filemtime( $page_file ), UICHEMY_BUILD_URL . $page_name ) ) . '") layer(uich-composer);'
						);
					} else {
						$p = ':where(:not(.uich-tw):not(.uich-tw *))';
						wp_add_inline_style(
							'uichemy-composer-composer-layer',
							'@import url("' . esc_url_raw( $css_src ) . '") layer(uich-composer);'
							. '@layer uich-composer{'
							// Same elements as preflight's rules (same specificity), after them.
							. $p . ':is(html){font-family:revert;line-height:revert;-webkit-text-size-adjust:revert;tab-size:revert;}'
							. $p . ':is(body){margin:revert;line-height:revert;}'
							. $p . ',' . $p . '::before,' . $p . '::after{border-style:revert;border-width:revert;border-color:revert;}'
							. $p . ':is(h1,h2,h3,h4,h5,h6){font-size:revert;font-weight:revert;}'
							. $p . ':is(blockquote,dl,dd,h1,h2,h3,h4,h5,h6,hr,figure,p,pre){margin:revert;}'
							. $p . ':is(ol,ul,menu){list-style:revert;margin:revert;padding:revert;}'
							. $p . ':is(a){color:revert;text-decoration:revert;}'
							. $p . ':is(img,svg,video,canvas,audio,iframe,embed,object){display:revert;vertical-align:revert;}'
							. $p . ':is(img,video){max-width:revert;height:revert;}'
							. $p . ':is(hr){height:revert;color:revert;border-top-width:revert;}'
							. $p . ':is(table){text-indent:revert;border-color:revert;border-collapse:revert;}'
							. $p . ':is(code,kbd,samp,pre){font-family:revert;font-size:revert;font-feature-settings:revert;font-variation-settings:revert;}'
							. $p . ':is(button,input,optgroup,select,textarea){font-family:revert;font-feature-settings:revert;font-variation-settings:revert;font-size:revert;font-weight:revert;line-height:revert;letter-spacing:revert;color:revert;margin:revert;padding:revert;}'
							. $p . ':is(button,[type=button],[type=reset],[type=submit]){-webkit-appearance:revert;appearance:revert;background-color:revert;background-image:revert;}'
							. $p . ':is(input,textarea)::placeholder{opacity:revert;color:revert;}'
							. $p . ':is(button,[role=button]){cursor:revert;}'
							. $p . ':is(b,strong){font-weight:revert;}'
							. $p . ':is(small){font-size:revert;}'
							. $p . ':is(sub,sup){font-size:revert;line-height:revert;position:revert;vertical-align:revert;}'
							. $p . ':is(fieldset){margin:revert;padding:revert;}'
							. $p . ':is(legend){padding:revert;}'
							. $p . ':is(textarea){resize:revert;}'
							. '}'
						);
					}
				} else {
					$shadow = false; // No stylesheet to import: keep the page as it was.
				}
			}
			// The counters as they were (see above): in the page without the shadow
			// UI; in the shadow root only with it (uich-html / uich-body).
			$doc_html = $shadow ? 'uich-html' : 'html';
			$scope    = $shadow ? ':where(uich-body) :where(:not(.uich-tw):not(.uich-tw *))' : ':where(:not(.uich-tw):not(.uich-tw *))';
			wp_add_inline_style(
				'uichemy-composer-composer',
				// Elements. Preflight's `*` is specificity 0; :where stays 0 and
				// prints later, so it wins that tie and loses to everything real.
				$scope . '{border-style:none;}'
				// Pseudo-elements. Preflight targets `::before, ::after` too, and a
				// :where() over elements never matches pseudos; a pseudo raises
				// specificity to 0-0-1 on BOTH sides, so later-wins still decides it.
				. $scope . '::before,'
				. $scope . '::after{border-style:none;}'
				// html: preflight overwrote font-family/line-height. revert = back to
				// the browser default the theme was designed against.
				. $doc_html . '{font-family:revert;line-height:revert;-webkit-text-size-adjust:revert;tab-size:revert;}'
			);

			// Visual dynamic-data picker (window.UichDD). The inspector's "Insert
			// dynamic value" connector and the Loop/Form/Condition builders call it;
			// without it those buttons silently no-op. Previously loaded only in the
			// Elementor editor, so it was missing on the front-end composer.
			if ( class_exists( 'Uich_DD_Enqueue' ) ) {
				Uich_DD_Enqueue::enqueue_picker();
			}

			// Elementor kit global colours + typography. In the Elementor editor the
			// composer reads these from the live editor APIs (window.elementor / $e),
			// but those don't exist on the front end, so the global colour/typography
			// options came up empty there. Localise the same kit tokens server-side so
			// the front-end composer has them (JS falls back to this when the editor
			// APIs are absent — see getKitGlobalsFromCfg in composer-elementor.jsx).
			$kit_globals = null;
			if ( class_exists( 'UiChemy_Elementor_Globals' ) && \UiChemy_Elementor_Globals::is_available() ) {
				$kit_globals = array(
					'colors'     => \UiChemy_Elementor_Globals::get_colors(),
					'typography' => \UiChemy_Elementor_Globals::get_typography(),
				);
			}

			// Chat tab reads window.uichComposerEditorCfg.wpAgent.
			// Globals Manager seeds from uichComposerEditorCfg.siteCode (the saved
			// #uichemy-globals block). Without it the frontend panel reads empty on
			// cold load and shows 0 variables, and a subsequent save would wipe the
			// real globals — so pass the same snapshot the Elementor editor uses.
			$access = $this->access_flags();

			wp_localize_script(
				'uichemy-composer-composer',
				'uichComposerEditorCfg',
				array(
					// White Label name + logo for the panel's brand mark. Without it
					// the panel has no branding data at all and paints UiChemy's mark
					// on every white-labelled site.
					'brand'          => self::brand_cfg(),
					'wpAgent'    => $this->get_wp_agent_config(),
					'frontend'   => true,
					'editorMode' => $this->editor_mode(),
					// Settings › Fonts uploads, so the Font Family list offers them.
					'customFonts' => class_exists( 'UiChemy_Fonts' ) ? UiChemy_Fonts::custom_font_names() : array(),
					'isPro'       => uichemy_is_pro(),
					'proUrl'      => uichemy_upgrade_url( 'composer' ),
					'proFeatures' => $this->pro_feature_flags(),
					'contentOnly' => $access['contentOnly'],
					'noAccess'    => $access['noAccess'],
					'features'    => $access['features'],
					'siteCode'   => \UiChemy_Composer_Manager::get_site_custom_code_option(),
					'canEditSiteCode' => \UiChemy_Composer_Manager::can_edit_site_code(),
					'kitGlobals' => $kit_globals,
					// SitePanes' saveSharedSiteCustomCodeDebounced() (composer-elementor.jsx)
					// posts here to persist Site Code edits. Without these the editor
					// context saves fine but the front end silently no-ops (cfg.ajaxUrl
					// missing) on every edit.
					'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
					'ajaxNonce'  => wp_create_nonce( \UiChemy_Composer_Manager::EDITOR_AJAX_NONCE_ACTION ),
				)
			);

			// Phase F2a — frontend widget picker/bridge (plain JS, no build step).
			$bridge_js = UICHEMY_PATH . 'assets/js/uichemy-frontend-bridge.js';
			if ( file_exists( $bridge_js ) ) {
				wp_enqueue_script(
					'uichemy-frontend-bridge',
					UICHEMY_URL . 'assets/js/uichemy-frontend-bridge.js',
					array(),
					filemtime( $bridge_js ),
					true
				);
				// Detect which builder rendered THIS page, so the front-end chat's
				// "create section" can target the right server inserter. Elementor
				// stamps _elementor_edit_mode; Bricks stores its flat content array;
				// otherwise assume the block editor.
				$fe_post_id = (int) get_queried_object_id();
				$fe_builder = 'gutenberg';
				if ( class_exists( '\Elementor\Plugin' ) && 'builder' === get_post_meta( $fe_post_id, '_elementor_edit_mode', true ) ) {
					$fe_builder = 'elementor';
				} elseif ( is_array( get_post_meta( $fe_post_id, '_bricks_page_content_2', true ) ) ) {
					$fe_builder = 'bricks';
				}

				// Front-end save mode: 'manual' (default) or 'autosave'. Read from the
				// composer settings so the dashboard toggle drives the live page.
				$uich_fe_settings = (array) get_option( 'uichemy_settings', array() );
				$fe_save_mode     = ( isset( $uich_fe_settings['frontend_save_mode'] ) && 'autosave' === $uich_fe_settings['frontend_save_mode'] )
					? 'autosave'
					: 'manual';

				// The scroll-timeline dock. Absent from the option (a site that has not
				// saved settings since this shipped) means ON, matching the default in
				// UiChemy_Admin_Menu::settings_defaults() — an unsaved option must not
				// read as "the user turned this off".
				$fe_gsap_timeline = ! isset( $uich_fe_settings['enable_gsap_timeline'] )
					|| ! empty( $uich_fe_settings['enable_gsap_timeline'] );
				// A UiChemy Builder page has the timeline in its own editor; its
				// front end stays the page a visitor sees.
				if ( class_exists( 'Uich_CB_Content' ) && Uich_CB_Content::is_enabled( $fe_post_id ) ) {
					$fe_gsap_timeline = false;
				}

				/**
				 * Filters the live-page editor's config (uichUiChemyFrontend). Multilingual adds
				 * `lang` and `langName` when the page is shown in a translation the user may edit.
				 *
				 * @param array $config  Config.
				 * @param int   $post_id Post the editor opened on.
				 */
				$fe_config = apply_filters(
					'uichemy/frontend_editor_config',
					array(
						'postId'       => $fe_post_id,
						'restUrl'      => rest_url( 'uichemy/v1/' ),
						'nonce'        => wp_create_nonce( 'wp_rest' ),
						'builder'      => $fe_builder,
						'saveMode'     => $fe_save_mode,
						'gsapTimeline' => $fe_gsap_timeline,
					),
					(int) $fe_post_id
				);
				wp_localize_script( 'uichemy-frontend-bridge', 'uichUiChemyFrontend', is_array( $fe_config ) ? $fe_config : array() );
			}
		}

		/**
		 * Output the empty floating-panel root the React app mounts into.
		 *
		 * @return void
		 */
		public function render_frontend_panel_root() {
			if ( ! $this->frontend_editor_allowed() ) {
				return;
			}
			echo '<div id="uichemy-composer-floating-panel" class="uichemy-composer-floating-panel uich-dock-right" data-uich-composer-theme="dark" data-uichemy-frontend="1" data-lenis-prevent data-lenis-prevent-wheel data-lenis-prevent-touch></div>';
		}

		/**
		 * Enqueue the Composer editor scripts/styles inside the Elementor editor.
		 *
		 * @return void
		 */
		/**
		 * Enqueue the GSAP libraries inside the Elementor preview iframe so a section
		 * whose own JS animates previews while editing.
		 *
		 * @return void
		 */
		public function enqueue_preview_gsap() {
			if ( class_exists( 'UiChemy_Composer_Widget' ) ) {
				\UiChemy_Composer_Widget::enqueue_gsap_runtime();
			}
		}

		/**
		 * Enqueue three.js inside the Elementor preview iframe so a section that
		 * renders WebGL shows it while editing.
		 *
		 * Loaded for the preview as a whole rather than per section: the preview
		 * re-renders one widget at a time over the existing document, so there is
		 * no single render pass that could decide, the way the front end does.
		 *
		 * @return void
		 */
		public function enqueue_preview_three() {
			if ( class_exists( 'UiChemy_Composer_Widget' ) ) {
				\UiChemy_Composer_Widget::enqueue_three_runtime();
			}
		}

		/**
		 * Design-system CSS for the on-canvas toolbar, in the PREVIEW document.
		 *
		 * The composer panel mounts in the editor window, so composer.css is
		 * enqueued there — but the toolbar renders over the page, inside this
		 * iframe, and its controls are real design-system components. Without
		 * their styles they arrive as unstyled blocks and the previewed page's own
		 * CSS paints them.
		 *
		 * This is canvas.css, NOT composer.css. The difference is Tailwind's
		 * preflight: composer.css carries a global reset (`border-width: 0` on
		 * every element, `margin: 0` on headings and paragraphs, `display: block`
		 * on images) which in this document would restyle the very page the user
		 * is editing. canvas.css omits it, and every rule it does carry is scoped
		 * inside the `.uich-tw` island.
		 */
		public function enqueue_preview_canvas_css() {
			$css_file = UICHEMY_BUILD_PATH . 'canvas.css';
			if ( ! file_exists( $css_file ) ) {
				return;
			}
			wp_enqueue_style(
				'uichemy-composer-canvas',
				UICHEMY_BUILD_URL . 'canvas.css',
				array(),
				filemtime( $css_file )
			);
		}

		/**
		 * Versioned URL of canvas.css, or '' when it has not been built.
		 *
		 * @return string
		 */
		private function canvas_css_url() {
			$css_file = UICHEMY_BUILD_PATH . 'canvas.css';
			if ( ! file_exists( $css_file ) ) {
				return '';
			}
			return add_query_arg( 'ver', filemtime( $css_file ), UICHEMY_BUILD_URL . 'canvas.css' );
		}

		public function enqueue_composer_editor_script() {
			if ( ! class_exists( '\Elementor\Plugin' ) || ! \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
				return;
			}

			if ( ! class_exists( 'UiChemy_Composer_Manager' ) ) {
				return;
			}

			$html_editor_settings = wp_enqueue_code_editor(
				array(
					'type' => 'text/html',
				)
			);
			$css_editor_settings  = wp_enqueue_code_editor(
				array(
					'type' => 'text/css',
				)
			);
			$js_editor_settings   = wp_enqueue_code_editor(
				array(
					'type' => 'application/javascript',
				)
			);

			wp_enqueue_style( 'wp-codemirror' );
			wp_enqueue_style( 'code-editor' );
			wp_enqueue_script( 'code-editor' );
			self::keep_underscore_reference();
			wp_enqueue_script( 'wp-theme-plugin-editor' );

			$panel_css = UICHEMY_PATH . 'assets/css/uichemy-composer-editor-panel.css';
			wp_enqueue_style(
				'uichemy-composer-editor-panel',
				UICHEMY_URL . 'assets/css/uichemy-composer-editor-panel.css',
				array(),
				file_exists( $panel_css ) ? filemtime( $panel_css ) : UICHEMY_VERSION
			);
			self::add_wl_icon_css( 'uichemy-composer-editor-panel' );

			$js_base = UICHEMY_PATH . 'assets/js/';
			wp_enqueue_script(
				'uichemy-composer-editor-registry',
				UICHEMY_URL . 'assets/js/uichemy-composer-editor-registry.js',
				array( 'jquery' ),
				filemtime( $js_base . 'uichemy-composer-editor-registry.js' ),
				true
			);

			$panel_html_path = UICHEMY_PATH . 'assets/html/uichemy-composer-editor-panel.html';
			$panel_html      = '';
			if ( is_readable( $panel_html_path ) ) {
				$panel_html = file_get_contents( $panel_html_path );
				if ( ! is_string( $panel_html ) ) {
					$panel_html = '';
				}
			}
			$panel_html = self::brand_panel_html( $panel_html );
			$panel_html = self::translate_panel_html( $panel_html );

			$wp_agent_config = $this->get_wp_agent_config();

			$access = $this->access_flags();

			wp_localize_script(
				'uichemy-composer-editor-registry',
				'uichComposerEditorCfg',
				array(
					// White Label name + logo for the panel's brand mark. Without it
					// the panel has no branding data at all and paints UiChemy's mark
					// on every white-labelled site.
					'brand'          => self::brand_cfg(),
					'html'           => $html_editor_settings,
					'css'            => $css_editor_settings,
					'js'             => $js_editor_settings,
					'pageCode'       => $html_editor_settings,
					'siteCodeEditor' => $html_editor_settings,
					'isPro'          => uichemy_is_pro(),
					'proUrl'         => uichemy_upgrade_url( 'composer' ),
					'proFeatures'    => $this->pro_feature_flags(),
					'contentOnly'    => $access['contentOnly'],
					'noAccess'       => $access['noAccess'],
					'features'       => $access['features'],
					'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
					'ajaxNonce'      => wp_create_nonce( \UiChemy_Composer_Manager::EDITOR_AJAX_NONCE_ACTION ),
					'siteCode'       => \UiChemy_Composer_Manager::get_site_custom_code_option(),
					'canEditSiteCode' => \UiChemy_Composer_Manager::can_edit_site_code(),
					'wpAgent'        => $wp_agent_config,
					'panelHtml'      => $panel_html,
					'editorMode'     => $this->editor_mode(),
					// Settings › Fonts uploads, so the Font Family list offers them.
					'customFonts'    => class_exists( 'UiChemy_Fonts' ) ? UiChemy_Fonts::custom_font_names() : array(),
				)
			);

			wp_enqueue_script(
				'uichemy-composer-editor-helpers',
				UICHEMY_URL . 'assets/js/uichemy-composer-editor-helpers.js',
				array(
					'uichemy-composer-editor-registry',
					'code-editor',
					'wp-theme-plugin-editor',
					'wp-i18n',
				),
				filemtime( $js_base . 'uichemy-composer-editor-helpers.js' ),
				true
			);
			wp_set_script_translations( 'uichemy-composer-editor-helpers', 'uichemy' );
			wp_enqueue_script(
				'uichemy-composer-editor-panel',
				UICHEMY_URL . 'assets/js/uichemy-composer-editor-panel.js',
				array( 'uichemy-composer-editor-helpers', 'wp-i18n' ),
				filemtime( $js_base . 'uichemy-composer-editor-panel.js' ),
				true
			);
			wp_set_script_translations( 'uichemy-composer-editor-panel', 'uichemy' );
			wp_enqueue_script(
				'uichemy-composer-editor',
				UICHEMY_URL . 'assets/js/uichemy-composer-editor.js',
				array( 'jquery', 'uichemy-composer-editor-panel', 'wp-i18n' ),
				filemtime( $js_base . 'uichemy-composer-editor.js' ),
				true
			);
			wp_set_script_translations( 'uichemy-composer-editor', 'uichemy' );

			/**
			 * Let this build add its own editor scripts after the shared panel ones.
			 *
			 * Pro hooks this to enqueue the AI-chat runtime (uichemy-composer-wp-agent.js
			 * + uichemy-composer-chat.js), which Free does not ship at all. Fires in every
			 * builder context, so a listener may depend on 'uichemy-composer-editor'.
			 *
			 * @param string $js_base Absolute path to assets/js/ (for filemtime cache-busting).
			 */
			do_action( 'uichemy/composer/enqueue_editor_scripts', $js_base );

			$this->enqueue_composer_react();
		}

		/**
		 * Enqueue the React composer build that mounts into the floating panel shell.
		 *
		 * @return void
		 */
		public function enqueue_composer_react() {
			/*
			 * Merged build: the composer panel is compiled by the dashboard's
			 * webpack config, so its output lives in new-dashboard/build/ (see
			 * UICHEMY_BUILD_PATH in Uich_Composer_Loader) — not under this folder.
			 *
			 * The entry is named `composer`, not `index`: the dashboard bundle
			 * already claims index.js / index.css in that same directory, and two
			 * entries cannot share one basename.
			 */
			$build_dir  = UICHEMY_BUILD_PATH;
			$build_url  = UICHEMY_BUILD_URL;
			$asset_file = $build_dir . 'composer.asset.php';
			$js_file    = $build_dir . 'composer.js';
			$css_file   = $build_dir . 'composer.css';

			if ( ! file_exists( $js_file ) || ! file_exists( $asset_file ) ) {
				return;
			}

			$asset   = include $asset_file;
			$deps    = isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array();
			$version = isset( $asset['version'] ) ? $asset['version'] : filemtime( $js_file );

			/*
			 * The bundle now reads `uichComposerEditorCfg.isPro` while its modules are
			 * still evaluating — plugin-registrations.js picks the real Chat tab or the
			 * upsell from it. In the Elementor / Gutenberg / Bricks paths that config is
			 * localized onto the REGISTRY handle, so the registry's inline data has to be
			 * printed first. Enqueue order alone made that true only incidentally;
			 * declaring the dependency makes WordPress guarantee it.
			 *
			 * Conditional because the frontend-editor path never enqueues the registry —
			 * it localizes the same object onto THIS handle instead (so the data is
			 * printed immediately before the script either way). Naming an unregistered
			 * dependency would make WordPress silently drop the composer entirely.
			 */
			if ( wp_script_is( 'uichemy-composer-editor-registry', 'enqueued' ) ) {
				$deps[] = 'uichemy-composer-editor-registry';
				$deps   = array_values( array_unique( $deps ) );
			}

			// vis.js (timeline library) is intentionally NOT enqueued for now — the
			// GSAP Timeline editor is temporarily disabled and will return later with
			// play controls. The vis assets remain under assets/*/vendor/vis/; to
			// re-enable, enqueue 'uichemy-vis' (js+css) and add it to $deps.
			$css_url = file_exists( $css_file ) ? $build_url . 'composer.css' : '';
			$css_ver = file_exists( $css_file ) ? filemtime( $css_file ) : UICHEMY_VERSION;

			if ( $css_url ) {
				wp_enqueue_style(
					'uichemy-composer-composer',
					$css_url,
					array(),
					$css_ver
				);
				// Load the RTL build (index-rtl.css) automatically on RTL locales.
				wp_style_add_data( 'uichemy-composer-composer', 'rtl', 'replace' );
			}

			wp_enqueue_script(
				'uichemy-composer-composer',
				$build_url . 'composer.js',
				$deps,
				$version,
				true
			);

			// Load JS translations for the composer bundle. wp-i18n is pulled in as a
			// dependency by the build's DependencyExtractionPlugin once any composer
			// module imports @wordpress/i18n, so the handle can carry translations.
			wp_set_script_translations( 'uichemy-composer-composer', 'uichemy' );
			if ( function_exists( 'uichemy_add_chunk_translations' ) ) {
				uichemy_add_chunk_translations( 'uichemy-composer-composer', 'uichemy' );
			}

			wp_localize_script(
				'uichemy-composer-composer',
				'uichComposerCfg',
				array(
					/*
					 * VERSIONED on purpose. index.jsx's ensureStylesheet() injects this
					 * URL as <link id="uich-composer-css"> into whichever document the
					 * panel mounts in — needed for Elementor's preview iframe, which the
					 * wp_enqueue_style above cannot reach. Handing it the bare URL meant
					 * that link was never cache-busted: browsers held an old index.css
					 * indefinitely, so a rebuild fixed nothing for anyone whose cache
					 * still had the previous copy while the enqueued (versioned) copy
					 * updated normally. That is a per-machine difference, which makes it
					 * look like a bug that reproduces on one computer and not another.
					 */
					'cssUrl'           => $css_url ? add_query_arg( 'ver', $css_ver, $css_url ) : '',
					// The plugin's base URL: the editor tells its own stylesheets
					// from the page's by it (composer-shadow.js), whatever the
					// plugin folder is called.
					'pluginUrl'        => defined( 'UICH_URL' ) ? UICH_URL : '',
					/*
					 * The live-page editor UI in a shadow root (composer-shadow.js), so
					 * a design's own CSS and JS cannot restyle or rewrite it. Off when
					 * an older UiChemy Pro is active: its chat looks the panel up in
					 * the document and would lose it. Pro releases that know about the
					 * shadow root define UICH_PRO_SHADOW_AWARE. Sites can turn it off
					 * with the `uichemy_composer_shadow_ui` filter.
					 */
					'shadowUi'         => self::shadow_ui(),
					'ajaxUrl'          => admin_url( 'admin-ajax.php' ),
					'ajaxNonce'        => class_exists( '\UiChemy_Composer_Manager' )
						? wp_create_nonce( \UiChemy_Composer_Manager::EDITOR_AJAX_NONCE_ACTION )
						: '',
					'settingsUrl'      => admin_url( 'admin.php?page=uichemy' ),
					'connectorsUrl'    => admin_url( 'options-connectors.php' ),
					'containerWidths'  => class_exists( 'UiChemy_Container_Width' )
						? \UiChemy_Container_Width::get()
						: null,
					'atomicEnabled'    => class_exists( '\Elementor\Plugin' )
						&& \Elementor\Plugin::$instance->experiments
						&& method_exists( \Elementor\Plugin::$instance->experiments, 'is_feature_active' )
						&& (bool) \Elementor\Plugin::$instance->experiments->is_feature_active( 'e_atomic_elements' ),
					'atomicWidthClass' => ( class_exists( 'UiChemy_Atomic_Globals' ) && class_exists( '\Elementor\Plugin' ) )
						? \UiChemy_Atomic_Globals::get_elementor_width_class()
						: null,
				) + $this->translation_id_config()
			);
		}

		/**
		 * Translation ID display in the Attributes panel: `l10n` in uichComposerCfg,
		 * only while the translation-key flag is on for the post being edited (so the
		 * page is byte-identical while it is off). Nested, because wp_localize_script
		 * turns top-level booleans into strings. `post` names the post the answer is
		 * for; the panel ignores it while editing any other post.
		 *
		 * @return array
		 */
		private function translation_id_config() {
			$post_id = $this->current_editor_post_id();
			if ( ! class_exists( 'Uich_L10n' ) || ! $post_id || ! Uich_L10n::enabled( $post_id ) ) {
				return array();
			}

			return array(
				'l10n' => array(
					'keys' => true,
					'post' => (int) $post_id,
				),
			);
		}

		/**
		 * `elementor/document/config`: the Translation ID display flag for each
		 * Elementor document, so it follows the editor when it switches documents
		 * (a page, then its header template). Added only while it is on.
		 *
		 * @param array $config  Additional document config.
		 * @param int   $post_id Document main post ID.
		 * @return array
		 */
		public function translation_id_document_config( $config, $post_id = 0 ) {
			if ( ! is_array( $config ) || ! class_exists( 'Uich_L10n' ) || ! Uich_L10n::enabled( (int) $post_id ) ) {
				return $config;
			}
			$config['uich_l10n_keys'] = true;

			return $config;
		}
	}

	UiChemy_Composer_Enqueue::$instance = new UiChemy_Composer_Enqueue();
}
