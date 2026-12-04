<?php
/**
 * UiChemy Composer Gutenberg block.
 *
 * Server-rendered (dynamic) block that mirrors the Elementor Composer/Composer
 * widget. It stores the Composer settings map (raw_html / raw_css / raw_js,
 * slots, custom code, deps) in a single `settings` object attribute and renders
 * through the shared UiChemy_Composer_Renderer so both builders produce
 * identical output. Dynamic data resolves through uichemy's Twig engine
 * (Uich_Dynamic), exactly as the Elementor widget does.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'UiChemy_Gutenberg_Composer' ) ) {
	class UiChemy_Gutenberg_Composer {

		/**
		 * Block name (namespace/name).
		 */
		const BLOCK_NAME = 'uichemy/composer';

		/**
		 * Hook registration.
		 */
		public function __construct() {
			// One switch per builder (Settings). Skipping the registration is what
			// actually keeps the block out of the inserter — hiding it in the UI
			// alone would still load its editor assets.
			if ( uichemy_composer_enabled( 'gutenberg' ) ) {
				add_action( 'init', array( $this, 'register_block' ) );
			}
			add_filter( 'block_categories_all', array( $this, 'register_category' ), 10, 1 );
			// wpautop/wptexturize mis-parse inline <script>/<style> containing `<`
			// and re-encode `&`→`&#038;` inside them. Re-decode afterward. Classic
			// themes route through the_content; FSE's core/post-content block runs
			// those filters directly and bypasses the_content, so we also hook
			// render_block (which wraps the post-content output).
			add_filter( 'the_content', array( __CLASS__, 'fix_inline_code_entities' ), 100 );
			add_filter( 'render_block', array( __CLASS__, 'fix_rendered_inline_code' ), 100, 2 );
			// Section JS is code: a user without unfiltered_html cannot store it (V-22).
			add_filter( 'wp_insert_post_data', array( __CLASS__, 'strip_untrusted_code' ), 10, 1 );
		}

		/**
		 * Block settings that run as code in the visitor's browser.
		 */
		const CODE_SETTINGS = array( 'raw_js' );

		/**
		 * `wp_insert_post_data`: a save by a user without `unfiltered_html` loses the
		 * executable settings (CODE_SETTINGS) of every Composer block in the content,
		 * nested ones included. Kses only takes TAGS out of block attributes, so plain
		 * JavaScript would otherwise be stored and, wherever a trusted document shows
		 * the post, printed. A save with no user (WP-CLI, cron) is left as it is.
		 *
		 * @param array $data Slashed post data.
		 * @return array
		 */
		public static function strip_untrusted_code( $data ) {
			if ( ! is_array( $data ) || empty( $data['post_content'] ) || ! get_current_user_id() || current_user_can( 'unfiltered_html' ) ) {
				return $data;
			}
			$raw = wp_unslash( (string) $data['post_content'] );
			if ( false === strpos( $raw, 'wp:' . self::BLOCK_NAME ) || ! function_exists( 'parse_blocks' ) ) {
				return $data;
			}
			$changed = false;
			$blocks  = self::strip_code_in( parse_blocks( $raw ), $changed );
			if ( $changed ) {
				$data['post_content'] = wp_slash( serialize_blocks( $blocks ) );
			}
			return $data;
		}

		/**
		 * strip_untrusted_code() over a list of parsed blocks.
		 *
		 * @param array $blocks  Parsed blocks.
		 * @param bool  $changed Set to true when something was removed.
		 * @return array
		 */
		private static function strip_code_in( array $blocks, &$changed ) {
			foreach ( $blocks as $i => $block ) {
				if ( self::BLOCK_NAME === ( isset( $block['blockName'] ) ? $block['blockName'] : '' ) && isset( $block['attrs']['settings'] ) && is_array( $block['attrs']['settings'] ) ) {
					foreach ( self::CODE_SETTINGS as $key ) {
						if ( array_key_exists( $key, $block['attrs']['settings'] ) ) {
							unset( $blocks[ $i ]['attrs']['settings'][ $key ] );
							$changed = true;
						}
					}
				}
				if ( ! empty( $block['innerBlocks'] ) ) {
					$blocks[ $i ]['innerBlocks'] = self::strip_code_in( $block['innerBlocks'], $changed );
				}
			}
			return $blocks;
		}

		/**
		 * Repair inline code bodies in a rendered block's output (FSE path).
		 *
		 * @param string $block_content Rendered block HTML.
		 * @param array  $block         Block data.
		 * @return string
		 */
		public static function fix_rendered_inline_code( $block_content, $block = array() ) {
			if ( false === strpos( (string) $block_content, 'uichemy-composer-' ) || ! class_exists( 'UiChemy_Composer_Renderer' ) ) {
				return $block_content;
			}
			return UiChemy_Composer_Renderer::decode_inline_code_blocks( $block_content );
		}

		/**
		 * Repair inline <script>/<style> bodies of our block that content filters
		 * (wptexturize/wpautop) may have entity-encoded.
		 *
		 * @param string $content Post content.
		 * @return string
		 */
		public static function fix_inline_code_entities( $content ) {
			if ( false === strpos( (string) $content, 'uichemy-composer-' ) || ! class_exists( 'UiChemy_Composer_Renderer' ) ) {
				return $content;
			}
			return UiChemy_Composer_Renderer::decode_inline_code_blocks( $content );
		}

		/**
		 * Register the "UiChemy" block category (shared slug with the Elementor side).
		 *
		 * @param array $categories Existing block categories.
		 * @return array
		 */
		public function register_category( $categories ) {
			if ( ! is_array( $categories ) ) {
				return $categories;
			}

			foreach ( $categories as $category ) {
				if ( isset( $category['slug'] ) && 'uichemy' === $category['slug'] ) {
					return $categories;
				}
			}

			// White-label the category heading — parity with the Elementor widget's
			// register_widget_category(): use the configured widget_category when
			// white-labeling is on, else the default "UiChemy".
			// Pro-gated read — see uichemy_white_label_settings(). Reading the raw
			// option here left a downgraded site with its custom category heading.
			$wl    = function_exists( 'uich_brand_wl' ) ? uich_brand_wl() : array();
			$title = ( ! empty( $wl['widget_category'] ) )
				? sanitize_text_field( $wl['widget_category'] )
				: ( function_exists( 'uich_brand_name' ) ? uich_brand_name() : __( 'UiChemy', 'uichemy' ) );

			array_unshift(
				$categories,
				array(
					'slug'  => 'uichemy',
					// Plain text: the block editor prints it as a React text node, so
					// esc_html() here showed "Acme &amp; Co" in the inserter.
					'title' => wp_strip_all_tags( $title ),
					'icon'  => null,
				)
			);

			return $categories;
		}

		/**
		 * Register the dynamic block from its block.json metadata.
		 */
		public function register_block() {
			if ( ! function_exists( 'register_block_type' ) ) {
				return;
			}

			// Avoid double registration (e.g. if init fires twice in some setups).
			if ( class_exists( '\WP_Block_Type_Registry' ) && \WP_Block_Type_Registry::get_instance()->is_registered( self::BLOCK_NAME ) ) {
				return;
			}

			register_block_type(
				UICHEMY_PATH . 'assets/blocks/uichemy-composer',
				array(
					'render_callback' => array( $this, 'render' ),
				)
			);
		}

		/**
		 * Server render callback. Delegates to the shared renderer.
		 *
		 * @param array  $attributes Block attributes (expects `settings` map + `uid`).
		 * @param string $content    Inner content (unused — dynamic block).
		 * @param mixed  $block      Block instance.
		 * @return string
		 */
		public function render( $attributes, $content = '', $block = null ) {
			$attributes = is_array( $attributes ) ? $attributes : array();

			$settings = ( isset( $attributes['settings'] ) && is_array( $attributes['settings'] ) ) ? $attributes['settings'] : array();

			if ( empty( $settings['raw_html'] ) ) {
				// Nothing authored yet — render nothing on the front end.
				return '';
			}

			$uid = ( isset( $attributes['uid'] ) && '' !== (string) $attributes['uid'] )
				? sanitize_html_class( (string) $attributes['uid'] )
				: substr( md5( (string) wp_json_encode( $settings ) ), 0, 7 );

			if ( ! class_exists( 'UiChemy_Composer_Renderer' ) ) {
				require_once UICHEMY_PATH . 'includes/admin/widgets/class-uichemy-composer-renderer.php';
			}

			$scope_class = 'uichemy-composer-' . $uid;
			$scope       = '.' . $scope_class;

			// Render HTML + CSS inline, but DEFER the JS to wp_footer. An inline
			// <script> inside the_content is fragile on the front end: wpautop can
			// mangle multi-line JS, and JS optimizers frequently delay or skip
			// in-content inline scripts. Printing it in the footer runs it once,
			// after the full DOM, outside the_content's filters.
			$raw_js          = isset( $settings['raw_js'] ) ? (string) $settings['raw_js'] : '';
			$render_settings = $settings;
			unset( $render_settings['raw_js'] );

			// Dynamic data: run the Twig engine over the authored HTML so {{ values }},
			// {% for loops %} and {% if conditions %} resolve before slots / CSS
			// scoping run on the result — mirroring the Elementor widget exactly.
			$raw_html    = (string) $render_settings['raw_html'];
			$had_dynamic = class_exists( 'Uich_Dynamic' ) && Uich_Dynamic::has_dynamic( $raw_html );
			if ( $had_dynamic ) {
				// Same trust rule as the Elementor widget (Uich_Dynamic::render_authored()).
				$raw_html                    = Uich_Dynamic::render_authored( $raw_html, array( 'widget_id' => $uid ) );
				$render_settings['raw_html'] = $raw_html;

				// Position-indexed slots (slot_0…slot_19) only line up with static
				// HTML. When Twig ran, loops/conditions change the node count, so
				// slots would clobber the rendered output — drop them entirely.
				foreach ( array_keys( $render_settings ) as $k ) {
					if ( 0 === strpos( $k, 'slot_' ) ) {
						unset( $render_settings[ $k ] );
					}
				}
			}

			// Move inline <script> tags out of the in-content HTML to the footer.
			// Content filters (wptexturize/wpautop) mis-parse inline scripts that
			// contain `<` (JS comparisons, template strings) and corrupt them
			// (`&&` → `&#038;&#038;`). The footer is outside all content filters.
			if ( ! empty( $render_settings['raw_html'] ) ) {
				$render_settings['raw_html'] = self::extract_inline_scripts_to_footer( (string) $render_settings['raw_html'] );
			}

			// Opt-in: full-page designs that style <body> or inject elements onto
			// <body> via JS (e.g. confetti) need the CSS emitted as-authored.
			$scope_css = empty( $settings['css_unscoped'] );

			$html = UiChemy_Composer_Renderer::render_html( $render_settings, $scope, $uid, false, $scope_css );

			// Section JS prints as a <script>, so only for an author who may publish code - the
			// gate the Elementor widget applies (content_allows_raw_code()). Block attributes
			// only lose their TAGS to kses, so plain JS from anyone else would otherwise run.
			$js_will_print = ( '' !== trim( $raw_js ) && class_exists( 'Uich_Dynamic' ) && Uich_Dynamic::author_trusted() );
			if ( $js_will_print ) {
				self::queue_footer_js( $uid, $raw_js );
			}

			/*
			 * Load the libraries the section's own JS reaches for. The Elementor
			 * widget has done this since GSAP shipped (see its render(), the
			 * enqueue_*_runtime calls); this block printed the JS and nothing
			 * else, so an animated or 3D section built in Gutenberg failed on the
			 * front end with "gsap is not defined" / "THREE is not defined" while
			 * the identical section worked on an Elementor page.
			 *
			 * Same on-demand rule as the widget: a page only pays for the library
			 * it actually animates with. GSAP enqueues into the footer (priority
			 * 20) and this block prints its JS at priority 99, so the library is
			 * always defined by the time the section's code runs.
			 */
			if ( $js_will_print && class_exists( 'UiChemy_Composer_Renderer' ) ) {
				if ( preg_match( '/\bgsap\b|\bScrollTrigger\b/', $raw_js ) ) {
					\UiChemy_Composer_Renderer::enqueue_gsap_runtime();
				}
				if ( preg_match( '/\bTHREE\b/', $raw_js ) ) {
					\UiChemy_Composer_Renderer::enqueue_three_runtime();
				}
			}

			// Run-with runtime, keyed off the RENDERED markup rather than the JS —
			// the widget applies the same check to its own output.
			if ( class_exists( 'UiChemy_RunWith' ) && UiChemy_RunWith::output_needs_runtime( $html ) ) {
				UiChemy_RunWith::enqueue_runtime();
			}

			// `wp-block-uichemy-composer` is the marker the front-end picker looks for
			// (uichemy-frontend-bridge.js WIDGET_SELECTOR). For a DYNAMIC block
			// get_block_wrapper_attributes() does NOT add the auto `wp-block-<name>`
			// class the way a static save-side useBlockProps would, so emit it here or
			// the whole-page picker never sees Gutenberg composer instances.
			$marker_class = 'wp-block-uichemy-composer ' . $scope_class;
			$wrapper_args = array( 'class' => $marker_class );

			// Inside a theme-builder template: stamp the template id so the live-page editor loads it from there.
			$owner_id = ( class_exists( 'UiChemy_Template_Render' ) && method_exists( 'UiChemy_Template_Render', 'current_rendering_template' ) )
				? UiChemy_Template_Render::current_rendering_template()
				: 0;
			if ( $owner_id && current_user_can( 'edit_post', $owner_id ) ) {
				$wrapper_args['data-uichemy-owner'] = (string) $owner_id;
			}

			$wrapper_attributes = function_exists( 'get_block_wrapper_attributes' )
				? get_block_wrapper_attributes( $wrapper_args )
				: 'class="' . esc_attr( $marker_class ) . '"';

			// Live-page editor only: stamp layer paths before the section's JS changes the DOM.
			$stamp = ( class_exists( 'UiChemy_Composer_Enqueue' ) && UiChemy_Composer_Enqueue::$frontend_editor_active
				&& method_exists( 'UiChemy_Composer_Renderer', 'layer_path_stamp_script' ) )
				? UiChemy_Composer_Renderer::layer_path_stamp_script()
				: '';

			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			return '<div ' . $wrapper_attributes . '>' . $html . $stamp . '</div>';
		}

		/**
		 * Queued per-block JS to print in the footer. Keyed by uid to dedupe when a
		 * block is rendered more than once in a request.
		 *
		 * @var array<string,string>
		 */
		private static $footer_js = array();

		/**
		 * Inline <script> tags lifted verbatim out of raw_html, printed in the footer.
		 *
		 * @var array<int,string>
		 */
		private static $footer_html = array();

		/** Whether the wp_footer printer has been registered. */
		private static $footer_hooked = false;

		/** Register the footer printer once. */
		private static function ensure_footer_hook() {
			if ( ! self::$footer_hooked ) {
				self::$footer_hooked = true;
				add_action( 'wp_footer', array( __CLASS__, 'print_footer_js' ), 99 );
			}
		}

		/**
		 * Strip inline <script> tags from raw_html and queue them (verbatim) for the
		 * footer. Returns the HTML without those scripts.
		 *
		 * @param string $html Raw HTML.
		 * @return string
		 */
		private static function extract_inline_scripts_to_footer( $html ) {
			return (string) preg_replace_callback(
				'#<script\b[^>]*>.*?</script>#is',
				function ( $m ) {
					self::$footer_html[] = $m[0];
					self::ensure_footer_hook();
					return '';
				},
				(string) $html
			);
		}

		/**
		 * Queue a block's JS for footer output (and register the printer once).
		 *
		 * @param string $uid    Block instance id.
		 * @param string $raw_js The JavaScript to run.
		 */
		private static function queue_footer_js( $uid, $raw_js ) {
			self::$footer_js[ $uid ] = $raw_js;
			self::ensure_footer_hook();
		}

		/**
		 * The footer scripts queued so far, as HTML, and clear the queue.
		 *
		 * For rendering blocks outside a page view (importing a block page into the
		 * builder), where wp_footer never runs for them.
		 *
		 * @return string
		 */
		public static function take_footer_output() {
			ob_start();
			self::print_footer_js();
			return (string) ob_get_clean();
		}

		/**
		 * Print queued inline scripts + block JS in the footer (outside content filters).
		 */
		public static function print_footer_js() {
			// The design's own inline scripts (libraries, importmaps, module code),
			// lifted verbatim from raw_html so content filters never touched them.
			foreach ( self::$footer_html as $tag ) {
				if ( class_exists( 'UiChemy_Composer_Renderer' ) ) {
					$tag = UiChemy_Composer_Renderer::l10n_script_html( UiChemy_Composer_Renderer::decode_inline_code_blocks( $tag ) );
				}
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo "\n" . $tag . "\n";
			}
			self::$footer_html = array();

			foreach ( self::$footer_js as $uid => $raw_js ) {
				// Decode any HTML entities kses may have injected into the code
				// (e.g. `&&` → `&#038;&#038;`), then prevent a literal "</script>"
				// inside the JS from closing the tag early.
				if ( class_exists( 'UiChemy_Composer_Renderer' ) ) {
					$raw_js = UiChemy_Composer_Renderer::l10n_js( UiChemy_Composer_Renderer::decode_code_entities( $raw_js ), (string) $uid );
					// Motion variables -> values preamble + property reads. Runs after
					// the decode above so the declaration block's JSON is intact.
					$raw_js = UiChemy_Composer_Renderer::compile_motion( $raw_js );
				}
				$safe_js = preg_replace( '#</(script)#i', '<\\\\/$1', $raw_js );
				// data-cfasync="false" => skip Cloudflare Rocket Loader.
				// data-no-optimize / data-no-defer => skip common WP JS optimizers.
				echo "\n<script id=\"uichemy-composer-js-" . esc_attr( $uid ) . '" data-cfasync="false" data-no-optimize="1" data-no-defer="1" data-no-minify="1">';
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo $safe_js;
				echo "</script>\n";
			}
			self::$footer_js = array();
		}
	}

	new UiChemy_Gutenberg_Composer();
}
