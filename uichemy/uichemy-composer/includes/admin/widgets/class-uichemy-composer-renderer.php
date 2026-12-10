<?php
/**
 * UiChemy Composer shared renderer.
 *
 * Builder-agnostic engine that turns a Composer settings map (raw_html / raw_css /
 * raw_js, slots, custom code, deps) into final HTML. Shared by the Elementor widget
 * (Uich_UiChemy_Composer_Widget) and the Gutenberg block (Uich_Gutenberg_Composer)
 * so both builders render identically.
 *
 * @package Uichemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'UiChemy_Composer_Renderer' ) ) {
	class UiChemy_Composer_Renderer {

		/*
		 * GSAP and three.js live HERE, not on the Elementor widget, because the
		 * widget extends \Elementor\Widget_Base and therefore cannot load at all
		 * on a Gutenberg-only site. The block render needs the same libraries, so
		 * a home on an always-loaded class is the only one that serves both.
		 */
		public static function enqueue_gsap_runtime() {
			if ( ! defined( 'UICHEMY_URL' ) ) {
				return;
			}
			// Versioned by the bundled GSAP release, not the plugin version: a GSAP
			// update ships inside a plugin update that may keep the same number, and
			// a browser or CDN still serving the old file mixes core and plugins.
			$ver = '3.15.0';
			wp_enqueue_script( 'uichemy-gsap-core', UICHEMY_URL . 'assets/js/vendor/gsap/gsap.min.js', array(), $ver, true );
			wp_enqueue_script( 'uichemy-gsap-scrolltrigger', UICHEMY_URL . 'assets/js/vendor/gsap/ScrollTrigger.min.js', array( 'uichemy-gsap-core' ), $ver, true );
			wp_enqueue_script( 'uichemy-gsap-motionpath', UICHEMY_URL . 'assets/js/vendor/gsap/MotionPathPlugin.min.js', array( 'uichemy-gsap-core' ), $ver, true );
			wp_enqueue_script( 'uichemy-gsap-drawsvg', UICHEMY_URL . 'assets/js/vendor/gsap/DrawSVGPlugin.min.js', array( 'uichemy-gsap-core' ), $ver, true );

			// For the editor only: keep a reference to this copy of GSAP, and to one the
			// page may have loaded before it. A design that pulls its own GSAP from a CDN
			// replaces window.gsap / window.ScrollTrigger, and the triggers made with the
			// other copy then vanished from the scroll timeline and from the clean-up
			// sweeps after an edit (src/uichemy-composer/composer-scroll-registry.js).
			static $refs_added = false;
			if ( ! $refs_added && is_user_logged_in() && current_user_can( 'edit_posts' ) ) {
				$refs_added = true;
				wp_add_inline_script( 'uichemy-gsap-core', 'window.uichemyPrevGsap=window.gsap||null;window.uichemyPrevScrollTrigger=window.ScrollTrigger||null;', 'before' );
				wp_add_inline_script( 'uichemy-gsap-core', 'window.uichemyGsap=window.gsap;', 'after' );
				wp_add_inline_script( 'uichemy-gsap-scrolltrigger', 'window.uichemyScrollTrigger=window.ScrollTrigger;', 'after' );
			}
		}

		/**
		 * Library URLs for previews outside the script queue (the Gutenberg block's srcdoc iframe).
		 *
		 * @return array{gsap:string[],three:string}
		 */
		public static function runtime_urls() {
			if ( ! defined( 'UICHEMY_URL' ) ) {
				return array( 'gsap' => array(), 'three' => '' );
			}
			$ver  = '3.15.0'; // Same GSAP release enqueue_gsap_runtime() pins.
			$base = UICHEMY_URL . 'assets/js/vendor/gsap/';
			$gsap = array();
			foreach ( array( 'gsap', 'ScrollTrigger', 'MotionPathPlugin', 'DrawSVGPlugin' ) as $file ) {
				$gsap[] = $base . $file . '.min.js?ver=' . $ver;
			}

			$three = '';
			if ( defined( 'UICHEMY_BUILD_URL' ) ) {
				$path  = defined( 'UICHEMY_BUILD_PATH' ) ? UICHEMY_BUILD_PATH . 'three.js' : '';
				$three = UICHEMY_BUILD_URL . 'three.js' . ( ( $path && file_exists( $path ) ) ? '?ver=' . filemtime( $path ) : '' );
			}

			return array( 'gsap' => $gsap, 'three' => $three );
		}

		/**
		 * Inline script stamping a live-page section's elements with layer paths; must match parseHtmlToLayers().
		 *
		 * @return string
		 */
		public static function layer_path_stamp_script() {
			return '<script>(function(s){try{var r=s&&s.parentNode;if(!r)return;'
				. 'var K={SCRIPT:1,STYLE:1,TEMPLATE:1,NOSCRIPT:1,META:1,LINK:1,HEAD:1};'
				. 'var w=function(n,b,k){var c=n.firstChild;for(;c;c=c.nextSibling){'
				. 'if(c.nodeType!==1||K[c.tagName])continue;'
				. 'if(c.hasAttribute("data-uich-link-wrap")){w(c,b,k);continue;}'
				. 'if((c.tagName==="INPUT"&&(c.name||"").indexOf("_uich_")===0)||(c.classList&&c.classList.contains("uich-hp")))continue;'
				. 'var p=b+"."+(k.i++);c.setAttribute("data-uich-path",p);'
				. 'var t=c.tagName.toUpperCase();if(t==="SVG"||(t==="IMG"&&c.getAttribute("data-as")==="svg")){'
				. 'var q=c.querySelectorAll("[data-uich-path]");for(var j=0;j<q.length;j++)q[j].removeAttribute("data-uich-path");continue;}w(c,p,{i:0});}};'
				. 'w(r,"0",{i:0});}catch(e){}})(document.currentScript);</script>';
		}

		public static function enqueue_three_runtime() {
			if ( ! defined( 'UICHEMY_BUILD_URL' ) ) {
				return;
			}
			$path = defined( 'UICHEMY_BUILD_PATH' ) ? UICHEMY_BUILD_PATH . 'three.js' : '';
			$ver  = ( $path && file_exists( $path ) )
				? filemtime( $path )
				: ( defined( 'UICHEMY_VERSION' ) ? UICHEMY_VERSION : false );

			wp_enqueue_script( 'uichemy-three', UICHEMY_BUILD_URL . 'three.js', array(), $ver, true );
		}

		/**
		 * The post whose form settings apply to forms rendered right now, when
		 * that is not the queried page - set by the Composer Builder while it
		 * renders a theme-builder template (Uich_CB_Render::render_section()).
		 *
		 * @var int
		 */
		public static $form_config_post = 0;

		/**
		 * Whether the icon-font guard has already been emitted on this request.
		 *
		 * @var bool
		 */
		private static $icon_font_guard_printed = false;

		/**
		 * Reset the per-request icon-font guard flag.
		 *
		 * Only needed by tests and by long-running processes that render several
		 * independent documents in one PHP request.
		 *
		 * @return void
		 */
		public static function reset_icon_font_guard() {
			self::$icon_font_guard_printed = false;
		}

		/**
		 * Vet a slot link URL before it is written into an href.
		 *
		 * Rejects any URL whose scheme is not in wp_allowed_protocols() (javascript:,
		 * vbscript:, data:, …) — the same allowlist esc_url() enforces. Allowed URLs
		 * are returned unchanged rather than via esc_url_raw(), which would prefix
		 * scheme-less relative links ("about-us") with http://. The value is still
		 * raw: DOMDocument escapes it on saveHTML(), so callers must not pre-escape.
		 *
		 * @param mixed $url Link URL from the slot setting.
		 * @return string The URL, or '' when its scheme is not allowed.
		 */
		public static function sanitize_slot_link_url( $url ) {
			$url = trim( (string) $url );
			if ( '' === $url ) {
				return '';
			}
			// wp_kses_bad_protocol() strips a disallowed scheme (also when obfuscated
			// with entities, case or embedded whitespace) and leaves allowed ones and
			// scheme-less URLs untouched — so any change means the URL was unsafe.
			return wp_kses_bad_protocol( $url, wp_allowed_protocols() ) === $url ? $url : '';
		}

		/**
		 * Whether a slot link custom attribute name may be written to the anchor.
		 *
		 * Blocks event handlers (on*) and the URL-bearing / identity attributes the
		 * link control already owns, so a custom attribute can never smuggle script
		 * or override the vetted href.
		 *
		 * @param string $name Attribute name.
		 * @return bool
		 */
		public static function is_safe_slot_link_attribute( $name ) {
			$name = strtolower( trim( (string) $name ) );
			if ( ! preg_match( '/^[a-z_:][a-z0-9_:.\-]*$/', $name ) || 0 === strpos( $name, 'on' ) ) {
				return false;
			}
			return ! in_array( $name, array( 'href', 'xlink:href', 'src', 'action', 'formaction', 'style' ), true );
		}

		/**
		 * Icon fonts render a glyph through `content:"\fXXX"` plus a `font-family`
		 * pointing at the icon font. Any rule that forces a different family onto
		 * the icon element wins that glyph away and the browser paints a blank
		 * tofu box instead — the icon looks deleted while the markup is intact.
		 *
		 * Two rules UiChemy itself emits do exactly that, and both carry
		 * `!important`, so nothing in the icon plugin's own stylesheet can win:
		 *
		 *   1. Converted section CSS starts with `*{font-family:... !important}`,
		 *      which this renderer scopes to `.elementor-element-<id> *`.
		 *   2. The generated design system adds
		 *      `[data-uichemy-root] :is([class*="uichemy-body-"], …) *
		 *       { font-family: var(--uc-body-family) !important; }`.
		 *
		 * This guard hands the family back to elements that carry an icon-font
		 * class. `html body` costs nothing visually and lifts specificity to
		 * (0,2,2), above both rules above, so the guard wins wherever it is
		 * printed. Font matching is per glyph, so listing several families is
		 * safe: the browser walks the list until one actually has the codepoint,
		 * and the icon plugin's own `font-weight` (900 for solid, 400 for regular
		 * and brands) still picks the right face within a family.
		 *
		 * Scoped to `[data-uichemy-root]` so nothing outside UiChemy content is
		 * touched.
		 *
		 * Public and static because there are two independent render paths: the
		 * Gutenberg block, Bricks element and section-ops all go through
		 * render() below, while the Elementor widget
		 * (Uich_UiChemy_Composer_Widget) has its own render() and its own CSS
		 * scoping. Both call this, and the shared flag keeps it to one copy per
		 * request no matter which path runs first.
		 *
		 * @return string A <style> tag, or '' if already emitted on this request.
		 */
		public static function icon_font_guard() {
			if ( self::$icon_font_guard_printed ) {
				return '';
			}
			self::$icon_font_guard_printed = true;

			$css = 'html body [data-uichemy-root] [class*="fa-"],'
				. 'html body [data-uichemy-root] [class*="fa-"]::before,'
				. 'html body [data-uichemy-root] [class*="fa-"]::after'
				. '{font-family:"Font Awesome 6 Free","Font Awesome 6 Brands","Font Awesome 6 Pro",'
				. '"Font Awesome 5 Free","Font Awesome 5 Brands","Font Awesome 5 Pro","FontAwesome" !important}'
				. 'html body [data-uichemy-root] [class*="eicon-"],'
				. 'html body [data-uichemy-root] [class*="eicon-"]::before'
				. '{font-family:"eicons" !important}'
				. 'html body [data-uichemy-root] [class*="dashicons"],'
				. 'html body [data-uichemy-root] [class*="dashicons"]::before'
				. '{font-family:"dashicons" !important}';

			return '<style id="uich-icon-font-guard">' . $css . '</style>';
		}

		/**
		 * Convenience static entry point.
		 *
		 * @param array  $settings       Composer settings map (same shape as the Elementor widget settings).
		 * @param string $scope_selector CSS scope selector unique to this instance (e.g. ".uichemy-composer-ab12cd3").
		 * @param string $uid            Stable instance id used for editor <head> style injection.
		 * @param bool   $is_editor      Whether we are rendering inside a builder editor.
		 * @return string
		 */
		public static function render_html( $settings, $scope_selector, $uid, $is_editor = false, $scope_css = true, $obfuscate_scripts = false ) {
			$renderer = new self();
			$html     = $renderer->render( $settings, $scope_selector, $uid, $is_editor, $scope_css, $obfuscate_scripts );

			// Every builder that goes through render_html() — the Gutenberg block
			// and the Bricks element — gets the loop runtime from here. It used to
			// be enqueued only by the Elementor widget, which has its own render
			// pipeline, so a paginated or filterable loop in Gutenberg or Bricks
			// shipped the controls and none of the script: the markup was there and
			// every click was a full page load.
			if ( ! $is_editor ) {
				self::maybe_enqueue_loop_runtime( $html );
			}

			/**
			 * Composer markup of a Gutenberg block or Bricks element, before it is printed.
			 * (UiChemy's storage turns addresses of moved folders into their new ones here.)
			 *
			 * @param string $html      Markup.
			 * @param bool   $is_editor Rendering inside a builder editor.
			 */
			return (string) apply_filters( 'uichemy/composer/html', $html, $is_editor );
		}

		/**
		 * Ship assets/js/uichemy-loop.js only when this markup actually needs it.
		 *
		 * Three triggers, matching what the runtime handles: either page control,
		 * or an author-declared filter control. Both page controls stop rendering
		 * once there is nothing left to load, so the last page of a loop costs
		 * nothing.
		 *
		 * @param string $html Rendered markup.
		 * @return void
		 */
		public static function maybe_enqueue_loop_runtime( $html ) {
			$html = (string) $html;
			if ( false === strpos( $html, 'uich-loop-more"' )
				&& false === strpos( $html, 'uich-loop-pagination"' )
				&& false === strpos( $html, 'data-uich-filter' ) ) {
				return;
			}
			self::enqueue_loop_runtime();
		}

		/**
		 * Register + enqueue the loop runtime.
		 *
		 * Versioned by the file's own mtime rather than UICHEMY_VERSION: it is a
		 * hand-maintained asset that changes independently of the plugin version,
		 * so a fix would otherwise sit behind a browser cache until the next bump.
		 *
		 * Idempotent — wp_enqueue_script de-dupes by handle, so several composer
		 * instances on one page enqueue it once.
		 *
		 * @return void
		 */
		public static function enqueue_loop_runtime() {
			if ( ! defined( 'UICHEMY_URL' ) || ! defined( 'UICHEMY_PATH' ) ) {
				return;
			}
			$path = UICHEMY_PATH . 'assets/js/uichemy-loop.js';
			$ver  = file_exists( $path ) ? filemtime( $path ) : ( defined( 'UICHEMY_VERSION' ) ? UICHEMY_VERSION : false );
			wp_enqueue_script( 'uichemy-loop', UICHEMY_URL . 'assets/js/uichemy-loop.js', array(), $ver, true );

			// The skeleton, pagination and load-more styling this runtime draws with.
			// It rides with the runtime rather than with the page, so a page without
			// a loop never pays for it.
			if ( class_exists( 'Uich_DD_Enqueue' ) ) {
				Uich_DD_Enqueue::enqueue_public();
			}
		}

		/**
		 * Decode HTML entities from a raw CSS/JS blob. WordPress's kses/save pipeline
		 * can normalize `&` → `&#038;`, `<` → `&lt;`, etc. inside stored code, which
		 * breaks JS operators (`&&`) and CSS combinators (`>`). Code fields never
		 * legitimately contain HTML entities, so decoding restores the source.
		 *
		 * @param string $code Raw code.
		 * @return string
		 */
		/**
		 * Compile a section's motion variables — the `uichemy_controller_bridge` declaration
		 * block becomes a values preamble and `{{m.name}}` tokens become value reads.
		 *
		 * Always run this AFTER decode_code_entities(): kses can rewrite `&` inside
		 * the declaration block as `&#038;`, which would leave its JSON unparseable.
		 *
		 * JS with no motion block is returned unchanged.
		 *
		 * @param string $code Author JavaScript, entities already decoded.
		 * @return string
		 */
		public static function compile_motion( $code ) {
			if ( ! class_exists( 'UiChemy_Motion' ) ) {
				return (string) $code;
			}
			$code = (string) $code;
			if ( false === strpos( $code, self::JS_SECTION_MARK ) ) {
				return UiChemy_Motion::compile( $code );
			}

			// A builder page joins its sections' JS as blocks, each declaring its
			// own `uichemy_controller_bridge`. UiChemy_Motion::compile() replaces
			// only the FIRST declaration, so every later section kept its
			// `{ value, label, … }` specs and read objects where it expected
			// values. Compiled one block at a time, each gets its own values.
			$parts = preg_split( '/(?=' . preg_quote( self::JS_SECTION_MARK, '/' ) . ')/', $code );
			$out   = '';
			foreach ( (array) $parts as $part ) {
				$compiled = UiChemy_Motion::compile( $part );
				// compile() binds the values with `var`, which a block does not
				// scope: every section would share the last section's values once
				// a callback reads them later. `let` keeps them in the block.
				if ( 0 === strpos( ltrim( $part ), self::JS_SECTION_MARK ) ) {
					$compiled = preg_replace( '/\bvar(\s+uichemy_controller_bridge\s*=)/', 'let$1', $compiled, 1 );
				}
				$out .= $compiled;
			}
			return $out;
		}

		/** What opens one section's block in a builder page's joined JS (Uich_CB_Content::JS_SCOPE_MARK). */
		const JS_SECTION_MARK = '/* uich-cb:section */';

		public static function decode_code_entities( $code ) {
			$code = (string) $code;
			if ( false === strpos( $code, '&' ) ) {
				return $code;
			}
			return html_entity_decode( $code, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}

		/**
		 * CSS made safe to print inside a <style> element.
		 *
		 * Code is entity-decoded just before it is printed (decode_code_entities()),
		 * so whatever was checked when it was saved, `&lt;/style&gt;` comes back
		 * here as a real `</style>`. That sequence is the only way out of a
		 * <style> element, so it is broken up last, on output: `<\/style` ends
		 * nothing. Every other `<` (media range queries, content strings) stays.
		 *
		 * @param string $css CSS, entities already decoded.
		 * @return string
		 */
		public static function style_safe( $css ) {
			return (string) preg_replace( '#</(style)#i', '<\/$1', (string) $css );
		}

		/**
		 * A section's code in the language the page is shown in (UiChemy Multilingual's
		 * `uichemy/l10n/section_js`: the words the code shows; nothing else changes).
		 *
		 * @param string $js        Code (entities decoded).
		 * @param string $uid       Section uid ('' when unknown).
		 * @param int    $object_id Document the section is stored in (page or template), when the
		 *                          code prints before the section renders (head placement); 0 = unknown.
		 * @return string
		 */
		public static function l10n_js( $js, $uid = '', $object_id = 0 ) {
			if ( '' === trim( (string) $js ) || ! has_filter( 'uichemy/l10n/section_js' ) ) {
				return (string) $js;
			}
			return (string) apply_filters( 'uichemy/l10n/section_js', (string) $js, (string) $uid, (int) $object_id );
		}

		/**
		 * Markup holding a section's inline scripts, their words in the page's language
		 * (`uichemy/l10n/section_script_html`).
		 *
		 * @param string $html Markup.
		 * @param string $uid  Section uid ('' when unknown).
		 * @return string
		 */
		public static function l10n_script_html( $html, $uid = '' ) {
			if ( false === stripos( (string) $html, '<script' ) || ! has_filter( 'uichemy/l10n/section_script_html' ) ) {
				return (string) $html;
			}
			return (string) apply_filters( 'uichemy/l10n/section_script_html', (string) $html, (string) $uid );
		}

		/**
		 * JavaScript made safe to print inside a <script> element: no `</script`
		 * can close it early (in JavaScript `<\/script` is the same string).
		 *
		 * @param string $js JavaScript, entities already decoded.
		 * @return string
		 */
		public static function script_safe( $js ) {
			return (string) preg_replace( '#</(script)#i', '<\/$1', (string) $js );
		}

		/**
		 * Keep square brackets written as entities (&#91; / &#93;) encoded through the
		 * DOMDocument round trip, which would turn them back into plain brackets.
		 * Dynamic values are printed with encoded brackets so the shortcode pass that
		 * runs over the page later shows them as text; brackets the author typed stay
		 * plain, so their own shortcodes keep working.
		 *
		 * Every way of writing a bracket as an entity is kept, not only &#91;: a value
		 * can arrive as &#091; (what esc_html() and wp_kses_post() turn &#91; into)
		 * or as &#x5b; (typed by a visitor into a search or a comment), and the DOM
		 * turned those into live brackets. All come back as &#x5B; / &#x5D;, the form a
		 * later shortcode pass cannot turn back into a bracket. They are held
		 * under their own placeholder (…y), which string translation reads as the plain
		 * bracket those texts always showed it (UiChemy_I18n_Strings::process()).
		 *
		 * @param string $html    HTML.
		 * @param bool   $restore False before parsing, true after serialising.
		 * @return string
		 */
		public static function keep_bracket_entities( $html, $restore = false ) {
			$map = array(
				'&#91;' => 'uichlbrk91x',
				'&#93;' => 'uichrbrk93x',
			);
			if ( $restore ) {
				return strtr(
					(string) $html,
					array(
						'uichlbrk91x' => '&#x5B;',
						'uichrbrk93x' => '&#x5D;',
						'uichlbrk91y' => '&#x5B;',
						'uichrbrk93y' => '&#x5D;',
					)
				);
			}
			$html = strtr( (string) $html, $map );
			if ( false === strpos( $html, '&' ) ) {
				return $html;
			}
			$kept = preg_replace(
				array( '/&(?:#0*91|#x0*5b|lsqb|lbrack);/i', '/&(?:#0*93|#x0*5d|rsqb|rbrack);/i' ),
				array( 'uichlbrk91y', 'uichrbrk93y' ),
				$html
			);
			return null === $kept ? $html : $kept;
		}

		/**
		 * Keep the author's straight quotes on the front end. Composer output is
		 * printed inside the post content, where wptexturize curls " and ' into
		 * smart quotes. Writing them as &#34; / &#39; in TEXT nodes renders the same
		 * characters but gives wptexturize nothing to match (it leaves numeric
		 * entities alone). Tags, attributes, comments, CDATA and the bodies of
		 * script / style / textarea / pre / code / noscript are left as they are.
		 *
		 * @param string $html Rendered Composer HTML.
		 * @return string
		 */
		public static function protect_text_quotes( $html ) {
			$html = (string) $html;
			if ( false === strpos( $html, '"' ) && false === strpos( $html, "'" ) ) {
				return $html;
			}
			$out = preg_replace_callback(
				'#<!--.*?-->|<!\[CDATA\[.*?\]\]>|<(script|style|textarea|pre|code|noscript)(?![\w-])(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>.*?</\1\s*>|<[a-zA-Z/!?](?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>|([^<]+)#is',
				static function ( $m ) {
					if ( isset( $m[2] ) && '' !== $m[2] ) {
						return strtr(
							$m[2],
							array(
								'"' => '&#34;',
								"'" => '&#39;',
							)
						);
					}
					return $m[0];
				},
				$html
			);
			// A regex failure (backtrack limit) must never blank the widget.
			return null === $out ? $html : $out;
		}

		/**
		 * Decode HTML entities inside the bodies of inline <script> / <style> tags
		 * (leaving the surrounding HTML text untouched, where entities are legit).
		 *
		 * @param string $html Serialized HTML.
		 * @return string
		 */
		public static function decode_inline_code_blocks( $html ) {
			$html = (string) $html;
			if ( false === strpos( $html, '&' ) && false === stripos( $html, 'ld+json' ) ) {
				return $html;
			}
			return (string) preg_replace_callback(
				'#(<(script|style)\b[^>]*>)(.*?)(</\2>)#is',
				function ( $m ) {
					if ( 'script' === strtolower( $m[2] ) ) {
						return self::safe_script_block( $m[1], $m[3], $m[4] );
					}
					return $m[1] . self::style_safe( self::decode_code_entities( $m[3] ) ) . $m[4];
				},
				$html
			);
		}

		/**
		 * One inline <script> with its body entity-decoded, made safe to print.
		 *
		 * Twig escapes dynamic values as HTML (`</script>` → `&lt;/script&gt;`), and
		 * decoding the body for the browser undid that: a post title or field holding
		 * `</script><script>…` closed the tag and ran as code. So after decoding no
		 * body may contain `</script`; JSON-LD is rebuilt as real JSON.
		 *
		 * @param string $open  Opening tag.
		 * @param string $body  Body as stored / rendered (entities not decoded).
		 * @param string $close Closing tag.
		 * @return string Block to print ('' or a comment when JSON-LD is invalid).
		 */
		public static function safe_script_block( $open, $body, $close ) {
			if ( preg_match( '#\btype\s*=\s*["\']?application/ld\+json#i', (string) $open ) ) {
				$json = self::ld_json_body( (string) $body );
				// Invalid JSON-LD is worse than none (the SEO head code drops it too).
				return null === $json ? '<!-- UiChemy: invalid JSON-LD removed -->' : $open . $json . $close;
			}
			$code = self::decode_code_entities( $body );
			$code = (string) preg_replace( '#</(script)#i', '<\/$1', $code );
			return $open . $code . $close;
		}

		/**
		 * A JSON-LD body after Twig: each string literal is decoded (entities from the
		 * HTML escaper, raw line breaks from a multi-line value) and re-encoded as JSON
		 * with `<` and `&` hex-escaped, so values read as text and cannot close the tag.
		 *
		 * @param string $body Rendered body.
		 * @return string|null JSON, or null when it is not valid JSON.
		 */
		public static function ld_json_body( $body ) {
			$out = preg_replace_callback(
				'/"(?:[^"\\\\]|\\\\.)*"/s',
				function ( $m ) {
					$inner = substr( $m[0], 1, -1 );
					$inner = (string) preg_replace( '/\\\\(?![\"\\\\\/bfnrtu])/', '\\\\\\\\', $inner );
					$inner = strtr( $inner, array( "\r\n" => '\\n', "\r" => '\\n', "\n" => '\\n', "\t" => '\\t' ) );
					$inner = (string) preg_replace_callback(
						'/[\x00-\x1F]/',
						function ( $c ) {
							return sprintf( '\\u%04x', ord( $c[0] ) );
						},
						$inner
					);
					$str = json_decode( '"' . $inner . '"' );
					if ( ! is_string( $str ) ) {
						return $m[0];
					}
					$str = html_entity_decode( $str, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
					return wp_json_encode( $str, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP );
				},
				trim( (string) $body )
			);
			if ( null === $out ) {
				return null;
			}
			$data = json_decode( $out, true );
			if ( ! is_array( $data ) ) {
				return null;
			}
			// Anything left outside the strings that could still end the tag.
			return str_replace( array( '<', '>' ), array( '<', '>' ), $out );
		}

		/**
		 * Replace inline <script>/<style> blocks in raw_html with HTML-comment
		 * placeholders (which DOMDocument preserves untouched). <style> bodies are
		 * entity-decoded + scoped now; <script> bodies are entity-decoded + kept
		 * verbatim. Restored after serialization via strtr().
		 *
		 * @param string $html      Raw HTML.
		 * @param bool   $scope_css Whether to scope style bodies.
		 * @param string $scope     Scope selector.
		 * @param array  $store      Placeholder → block map (by reference).
		 * @return string HTML with placeholders.
		 */
		private function protect_code_blocks( $html, $scope_css, $scope, &$store ) {
			$store = array();
			$i     = 0;
			$self  = $this;
			return (string) preg_replace_callback(
				'#<(script|style)\b[^>]*>.*?</\1>#is',
				function ( $m ) use ( &$store, &$i, $scope_css, $scope, $self ) {
					$tag   = strtolower( $m[1] );
					$block = $m[0];
					if ( 'style' === $tag ) {
						$block = preg_replace_callback(
							'#(<style\b[^>]*>)(.*?)(</style>)#is',
							function ( $s ) use ( $scope_css, $scope, $self ) {
								$css = UiChemy_Composer_Renderer::decode_code_entities( $s[2] );
								if ( $scope_css ) {
									$css = $self->scope_css_to_widget( $css, $scope );
								}
								return $s[1] . UiChemy_Composer_Renderer::style_safe( $css ) . $s[3];
							},
							$block
						);
					} else {
						$block = preg_replace_callback(
							'#(<script\b[^>]*>)(.*?)(</script>)#is',
							function ( $s ) {
								return UiChemy_Composer_Renderer::safe_script_block( $s[1], $s[2], $s[3] );
							},
							$block
						);
					}
					$token           = '<!--UICHPROT' . ( $i++ ) . '-->';
					$store[ $token ] = $block;
					return $token;
				},
				(string) $html
			);
		}

		/**
		 * Render the Composer HTML for a given settings map.
		 *
		 * @param array  $settings       Composer settings map.
		 * @param string $scope_selector CSS scope selector unique to this instance.
		 * @param string $uid            Stable instance id used for editor <head> style injection.
		 * @param bool   $is_editor      Whether we are rendering inside a builder editor.
		 * @param bool   $scope_css      When false, emit CSS as-authored (unscoped) — for
		 *                               full-page designs that style <body> or inject elements
		 *                               (e.g. confetti) onto <body> via JS.
		 * @return string
		 */
		public function render( $settings, $scope_selector, $uid, $is_editor = false, $scope_css = true, $obfuscate_scripts = false ) {
			if ( ! is_array( $settings ) ) {
				$settings = array();
			}

			if ( empty( $settings['raw_html'] ) ) {
				return '';
			}

			// Protect inline <script>/<style> bodies from DOMDocument, which
			// entity-encodes (`&&`→`&amp;&amp;`) and can split them on `<`. Styles
			// are scoped here (DOM won't see them); scripts are kept verbatim.
			$protected_code = array();
			$html_source    = $this->protect_code_blocks( (string) $settings['raw_html'], $scope_css, $scope_selector, $protected_code );

			// Extract <uichemy:*> dynamic tags before DOMDocument sees them so
			// libxml does not mangle the custom namespace-like tag names.
			[ $raw_html_for_dom, $dynamic_tag_map ] = $this->extract_dynamic_tags( $html_source );

			$raw_html_for_dom = self::keep_bracket_entities( $raw_html_for_dom );
			$dom                     = new \DOMDocument();
			$dom->preserveWhiteSpace = true;

			libxml_use_internal_errors( true );
			$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $raw_html_for_dom, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
			libxml_clear_errors();

			$text_nodes = $this->get_text_nodes( $dom );

			foreach ( $text_nodes as $i => $node ) {
				if ( $i >= 20 ) {
					break;
				}
				$this->apply_slot_settings_to_node( $node, $settings, $i );
			}

			// Translations: the widget's own `uich_i18n` map (a translated copy of a page) and,
			// inside a Theme Builder template, string translation. No-op on single-language
			// sites and for widgets that carry neither.
			if ( class_exists( 'UiChemy_I18n_Strings' ) ) {
				UiChemy_I18n_Strings::apply_translations( $dom, $settings, (string) $uid );
			}

			$widget_scope_selector = $scope_selector;
			$style_nodes           = $dom->getElementsByTagName( 'style' );
			if ( $style_nodes && $style_nodes->length > 0 ) {
				for ( $s = 0; $s < $style_nodes->length; $s++ ) {
					$style_node = $style_nodes->item( $s );
					if ( ! $style_node instanceof \DOMElement ) {
						continue;
					}
					$raw_style_css = '';
					foreach ( $style_node->childNodes as $style_child ) {
						$raw_style_css .= $style_child->nodeValue;
					}
					$style_node->nodeValue = $scope_css ? $this->scope_css_to_widget( $raw_style_css, $widget_scope_selector ) : $raw_style_css;
				}
			}

			// A pasted full page brings <title> / <meta charset> / <meta viewport> and
			// <html>/<head>/<body> wrappers that do not belong inside <body>. Front end
			// only: not in the Bricks builder ($obfuscate_scripts) nor the block
			// editor's server-side preview (a REST block-renderer request).
			if ( ! $is_editor && ! $obfuscate_scripts && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
				self::strip_document_tags( $dom );
			}

			$output = '';
			foreach ( $dom->childNodes as $child ) {
				$output .= $dom->saveHTML( $child );
			}
			$output = self::keep_bracket_entities( $output, true );

			// The encoding hint loadHTML() was given, gone again. Matched loosely: some
			// libxml versions print it without the space before its closing "?", and a later
			// HTML5 parse turns a leftover into a <!--?xml ... ?--> comment, which
			// then showed in the page source.
			$output = (string) preg_replace( '/<\?xml\s+encoding=["\']utf-8["\']\s*\?>|<!--\?xml\s+encoding=["\']utf-8["\']\s*\?-->/i', '', $output );

			// DOMDocument lowercases attribute names; put the SVG casing back.
			$output = self::restore_svg_attribute_case( $output );

			// Safety net for any <script>/<style> the DOM still emitted (not protected).
			$output = self::decode_inline_code_blocks( $output );

			// Restore dynamic tags with their rendered content.
			$output = $this->restore_dynamic_tags( $output, $dynamic_tag_map, $is_editor );

			// Restore the protected (verbatim / pre-scoped) <script>/<style> blocks.
			if ( ! empty( $protected_code ) ) {
				if ( ! $is_editor ) {
					foreach ( $protected_code as $token => $block ) {
						$protected_code[ $token ] = self::l10n_script_html( $block, (string) $uid );
					}
				}
				$output = strtr( $output, $protected_code );
			}

			// Keep straight quotes in text from being curled by wptexturize (front end only).
			if ( ! $is_editor ) {
				$output = self::protect_text_quotes( $output );
			}

			// Lazy-load images that carry no loading attribute (front end only).
			if ( ! $is_editor && class_exists( 'UiChemy_Fast_Load' ) ) {
				$output = UiChemy_Fast_Load::optimize_images( $output, $uid );
			}

			// Inject standard-scope 3rd-party assets. They print <script src> /
			// <link> tags, so outside the editor only for an author who may publish
			// code: the gate the Elementor widget applies (content_allows_raw_code()).
			// Block and Bricks settings only lose their TAGS to kses, so a URL list
			// from anyone else would otherwise load and run.
			$deps_allowed = $is_editor || ( class_exists( 'Uich_Dynamic' ) ? Uich_Dynamic::author_trusted() : current_user_can( 'unfiltered_html' ) );
			[ $deps_before, $deps_after ] = $deps_allowed
				? $this->build_standard_deps_output(
					! empty( $settings['raw_deps_standard'] ) ? $settings['raw_deps_standard'] : '',
					$is_editor
				)
				: array( '', '' );

			// Only where an icon font is used: 602 bytes of guard on every page
			// with none was waste (K-06).
			$out = preg_match( '/(?<![\w-])(?:fa[srlbdk]?|fa-[a-z0-9-]+|eicon-[a-z0-9-]+|dashicons(?:-[a-z0-9-]+)?)(?![\w])/', $output ) ? self::icon_font_guard() : '';

			if ( '' !== $deps_before ) {
				$out .= $deps_before;
			}

			$out .= $output;

			if ( ! empty( $settings['raw_css'] ) ) {
				$raw_css_src = self::decode_code_entities( (string) $settings['raw_css'] );
				$scoped_css  = self::style_safe( $scope_css ? $this->scope_css_to_widget( $raw_css_src, $widget_scope_selector ) : $raw_css_src );

				if ( $is_editor ) {
					// In the editor, inject CSS via JS into <head> so it is never inside
					// the widget's inner HTML. This means the CSS survives the editor's
					// re-render cycle without any flash or layout collapse.
					$widget_id = esc_js( $uid );
					$css_json  = wp_json_encode( $scoped_css );
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					$out      .= "<script>(function(){var id='uich-w-" . $widget_id . "';var old=document.getElementById(id);if(old)old.parentNode.removeChild(old);var s=document.createElement('style');s.id=id;s.textContent=" . $css_json . ";document.head.appendChild(s);})();</script>";
				} else {
					// On the frontend there are no re-renders — inline <style> is fine.
					// The Google Fonts it uses go first (UiChemy_Google_Fonts); the
					// editor's canvas loads them in JS (composer-font-autoload.js).
					if ( class_exists( 'UiChemy_Google_Fonts' ) ) {
						$out .= UiChemy_Google_Fonts::links_for_css( $raw_css_src . "\n" . (string) $settings['raw_html'] );
					}
					$out .= '<style>' . $scoped_css . '</style>';
				}
			}

			if ( ! empty( $settings['raw_js'] ) ) {
				if ( $obfuscate_scripts ) {
					// Bricks' own builder JS mounts an element's render() output via a
					// reactive HTML-injection step (confirmed live: every node it produces
					// carries a `brx-child-node` class) that strips out ANY <script> tag
					// with inline content entirely — confirmed empirically: a <script>
					// with a deliberately non-standard `type` attribute (tried first,
					// expecting it to be invisible to a type-based sniff in iframe.min.js)
					// was STILL completely absent from the mounted DOM, same as a plain
					// <script> tag, meaning whatever strips it matches on the tag itself,
					// not attributes. This is presumably a safety measure against injecting
					// arbitrary executable script into the reactive DOM, common to
					// frameworks rendering untrusted "raw HTML" — so no `<script>` tag of
					// any kind survives to be revived here.
					//
					// Workaround: don't emit a <script> tag at all in the builder — hide
					// the code as text inside a `data-*` attribute on a plain, inert
					// element (never stripped, since it's not a script). This attribute is
					// deliberately not a real class name / anything Bricks itself reads —
					// uichemy-composer-bricks-adapter.js's reviveCanvasScripts() finds it,
					// decodes it, and creates a genuine <script> element with that content
					// AFTER the surrounding raw_html markup has actually mounted, in the
					// same relative order 3rd-party "before" dependencies already use.
					$out .= '<div class="uichemy-deferred-js" style="display:none" data-uichemy-js="' . esc_attr( self::compile_motion( self::decode_code_entities( (string) $settings['raw_js'] ) ) ) . '"></div>';
				} else {
					$out .= '<script>' . self::script_safe( self::compile_motion( self::l10n_js( self::decode_code_entities( (string) $settings['raw_js'] ), (string) $uid ) ) ) . '</script>';
				}
			}

			if ( '' !== $deps_after ) {
				$out .= $deps_after;
			}

			// Adopt any <form data-atom-form="..."> in the output: inject the REST
			// endpoint, nonce, honeypot and per-form settings, and register the
			// front-end submit handler. Shared here (not per-builder) so a form
			// authored in either Elementor or Gutenberg actually submits somewhere —
			// previously this never ran anywhere, so forms rendered inert markup.
			if ( class_exists( 'Uich_Forms' ) ) {
				$out = Uich_Forms::process_output( $out, (string) $uid, (int) get_the_ID(), (int) self::$form_config_post );
			}

			return $out;
		}

		/**
		 * Drop document-level tags a pasted full HTML page brings along — <title>,
		 * <meta charset>, <meta name="viewport">, the doctype and the <html> /
		 * <head> / <body> wrappers (their children are kept). Printed inside the
		 * page's <body> they give the page a second <title> and stray head tags.
		 * Only the output changes; the stored raw_html is untouched. Front end only
		 * (shared by the Elementor widget and render()): in an editor, removing
		 * nodes would shift the element paths the canvas picker relies on. Tags inside
		 * <svg>, <math> or <template> are content, not document tags, and stay;
		 * <script> bodies are text to the parser, so nothing in them is touched.
		 *
		 * @param \DOMDocument $dom Parsed document.
		 * @return void
		 */
		public static function strip_document_tags( $dom ) {
			if ( $dom->doctype ) {
				$dom->removeChild( $dom->doctype );
			}
			$xpath   = new \DOMXPath( $dom );
			$outside = 'not(ancestor::svg) and not(ancestor::math) and not(ancestor::template)';
			$nodes   = $xpath->query( "//title[$outside] | //meta[$outside][@charset or translate(@name, 'VIEWPORT', 'viewport') = 'viewport']" );
			foreach ( $nodes ? iterator_to_array( $nodes ) : array() as $node ) {
				$node->parentNode->removeChild( $node );
			}
			// Innermost first, so <head> / <body> are unwrapped before <html>.
			$wrappers = $xpath->query( "//body[$outside] | //head[$outside] | //html[$outside]" );
			foreach ( $wrappers ? array_reverse( iterator_to_array( $wrappers ) ) : array() as $node ) {
				while ( $node->firstChild ) {
					$node->parentNode->insertBefore( $node->firstChild, $node );
				}
				$node->parentNode->removeChild( $node );
			}
		}

		/**
		 * Build an HTML asset tag (<link> or <script>) from a dep config array.
		 *
		 * @param array $dep Dep entry from raw_deps_* JSON.
		 * @return string HTML tag or empty string.
		 */
		public static function build_asset_tag_html( $dep ) {
			$url   = isset( $dep['url'] ) ? trim( (string) $dep['url'] ) : '';
			$ver   = isset( $dep['v'] ) ? trim( (string) $dep['v'] ) : '';
			$kind  = isset( $dep['kind'] ) ? (string) $dep['kind'] : 'script';
			$attrs = isset( $dep['attrs'] ) && is_array( $dep['attrs'] ) ? $dep['attrs'] : array();

			if ( '' === $url ) {
				return '';
			}

			// Replace {v} placeholder.
			if ( '' !== $ver && '—' !== $ver ) {
				$url = str_replace( '{v}', $ver, $url );
			} else {
				$url = str_replace( '{v}', '', $url );
			}

			$url = esc_url( $url );

			// Bound to an element ("Run with"): emit the inert carrier instead of a
			// real tag, so the browser does not fetch it until that element is near.
			$run_with = isset( $dep['runWith'] ) ? trim( (string) $dep['runWith'] ) : '';
			if ( '' !== $run_with && class_exists( 'UiChemy_RunWith' ) ) {
				return UiChemy_RunWith::carrier_tag( $run_with, $kind, $url, $attrs );
			}

			if ( 'style' === $kind ) {
				$media = '';
				if ( in_array( 'print', $attrs, true ) ) {
					$media = ' media="print"';
				} elseif ( in_array( 'all', $attrs, true ) ) {
					$media = ' media="all"';
				}
				return '<link rel="stylesheet" href="' . $url . '"' . $media . ' />';
			} else {
				$extra = '';
				if ( in_array( 'defer', $attrs, true ) ) {
					$extra .= ' defer';
				} elseif ( in_array( 'async', $attrs, true ) ) {
					$extra .= ' async';
				}
				if ( in_array( 'module', $attrs, true ) ) {
					$extra .= ' type="module"';
				}
				return '<script src="' . $url . '"' . $extra . '></script>';
			}
		}

		/**
		 * Build asset injection HTML (before-position or after-position) from a JSON deps string.
		 * Returns [ before_html, after_html ].
		 *
		 * @param string $raw_deps_json JSON string from widget setting.
		 * @param bool   $is_editor     Whether we are in the Elementor editor.
		 * @return array{ 0: string, 1: string }
		 */
		private function build_standard_deps_output( $raw_deps_json, $is_editor ) {
			static $injected_urls = array();

			$before = '';
			$after  = '';

			if ( empty( $raw_deps_json ) ) {
				return array( $before, $after );
			}

			$deps = json_decode( $raw_deps_json, true );
			if ( ! is_array( $deps ) ) {
				return array( $before, $after );
			}

			foreach ( $deps as $dep ) {
				if ( empty( $dep['enabled'] ) ) {
					continue;
				}

				$url_key = isset( $dep['url'] ) ? trim( (string) $dep['url'] ) : '';
				if ( '' === $url_key ) {
					continue;
				}

				// Deduplicate across multiple widgets on the same page.
				if ( isset( $injected_urls[ $url_key ] ) ) {
					continue;
				}
				$injected_urls[ $url_key ] = true;

				$tag = $this->build_asset_tag_html( $dep );
				if ( '' === $tag ) {
					continue;
				}

				$position = isset( $dep['position'] ) ? (string) $dep['position'] : 'before';

				// In editor, inject <link> tags via JS into <head> to avoid layout shifts.
				if ( $is_editor && isset( $dep['kind'] ) && 'style' === $dep['kind'] ) {
					$ver     = isset( $dep['v'] ) ? trim( (string) $dep['v'] ) : '';
					$url_raw = isset( $dep['url'] ) ? trim( (string) $dep['url'] ) : '';
					if ( '' !== $ver && '—' !== $ver ) {
						$url_raw = str_replace( '{v}', $ver, $url_raw );
					} else {
						$url_raw = str_replace( '{v}', '', $url_raw );
					}
					$url_raw  = esc_url( $url_raw );
					$url_js   = esc_js( $url_raw );
					$media_attr = '';
					$attrs    = isset( $dep['attrs'] ) && is_array( $dep['attrs'] ) ? $dep['attrs'] : array();
					if ( in_array( 'print', $attrs, true ) ) {
						$media_attr = 'print';
					} elseif ( in_array( 'all', $attrs, true ) ) {
						$media_attr = 'all';
					}
					$media_js = esc_js( $media_attr );
					$js_tag   = "<script>(function(){var u='" . $url_js . "';if(!document.querySelector('link[href=\"'+u+'\"]')){var l=document.createElement('link');l.rel='stylesheet';l.href=u;" . ( $media_attr ? "l.media='" . $media_js . "';" : '' ) . "document.head.appendChild(l);}})();</script>";
					if ( 'after' === $position ) {
						$after .= $js_tag . "\n";
					} else {
						$before .= $js_tag . "\n";
					}
					continue;
				}

				if ( 'after' === $position ) {
					$after .= $tag . "\n";
				} else {
					$before .= $tag . "\n";
				}
			}

			return array( $before, $after );
		}

		private function get_media_url_from_setting( $setting ) {
			if ( is_array( $setting ) ) {
				return trim( (string) ( $setting['url'] ?? '' ) );
			}
			return trim( (string) $setting );
		}

		private function is_svg_url_value( $value ) {
			$normalized = strtolower( trim( (string) $value ) );
			if ( '' === $normalized ) {
				return false;
			}
			if ( preg_match( '/^data:image\/svg\+xml(?:[;,]|$)/i', $normalized ) ) {
				return true;
			}
			return (bool) preg_match( '/\.svg(?:[?#]|$)/i', $normalized );
		}

		/**
		 * Slot texts of raw_html in render() order (null for image/svg), for builders with their own slot fields.
		 *
		 * @param string $raw_html Composer markup.
		 * @return array<int,string|null>
		 */
		public static function slot_texts( $raw_html ) {
			$raw_html = (string) $raw_html;
			if ( '' === trim( $raw_html ) ) {
				return array();
			}
			$renderer                = new self();
			$dom                     = new \DOMDocument();
			$dom->preserveWhiteSpace = true;
			libxml_use_internal_errors( true );
			$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $raw_html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
			libxml_clear_errors();

			$out = array();
			foreach ( $renderer->get_text_nodes( $dom ) as $i => $node ) {
				if ( $i >= 20 ) {
					break;
				}
				$kind      = $renderer->get_slot_kind( $node );
				$out[ $i ] = in_array( $kind, array( 'text', 'anchor' ), true ) ? trim( (string) $node->textContent ) : null;
			}
			return $out;
		}

		/**
		 * Image alt texts of raw_html by slot index (render() order), for builders with their own slot fields.
		 *
		 * @param string $raw_html Composer markup.
		 * @return array<int,string> Slot index => alt (images only).
		 */
		public static function slot_alts( $raw_html ) {
			$raw_html = (string) $raw_html;
			if ( '' === trim( $raw_html ) ) {
				return array();
			}
			$renderer                = new self();
			$dom                     = new \DOMDocument();
			$dom->preserveWhiteSpace = true;
			libxml_use_internal_errors( true );
			$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $raw_html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
			libxml_clear_errors();

			$out = array();
			foreach ( $renderer->get_text_nodes( $dom ) as $i => $node ) {
				if ( $i >= 20 ) {
					break;
				}
				if ( 'image' === $renderer->get_slot_kind( $node ) && $node instanceof \DOMElement ) {
					$out[ $i ] = (string) $node->getAttribute( 'alt' );
				}
			}
			return $out;
		}

		private function get_slot_kind( $node ) {
			if ( ! $node instanceof \DOMNode ) {
				return null;
			}
			if ( XML_TEXT_NODE === $node->nodeType ) {
				return 'text';
			}
			if ( XML_ELEMENT_NODE !== $node->nodeType ) {
				return null;
			}
			$tag_name = strtolower( $node->nodeName );
			if ( 'a' === $tag_name ) {
				return 'anchor';
			}
			if ( 'img' === $tag_name ) {
				return $this->is_svg_url_value( $node->getAttribute( 'src' ) ) ? 'svg' : 'image';
			}
			if ( 'svg' === $tag_name ) {
				return 'svg';
			}
			return 'text';
		}

		private function get_text_nodes( $node ) {
			$text_nodes  = array();
			$inline_tags = array( 'a', 'span', 'strong', 'em', 'b', 'i', 'u', 'label', 'button' );
			$ignore_tags = array( 'style', 'script', 'noscript', 'template' );

			foreach ( $node->childNodes as $child ) {
				if ( XML_TEXT_NODE === $child->nodeType ) {
					$val = trim( $child->nodeValue );
					if ( ! empty( $val ) ) {
						$text_nodes[] = $child;
					}
				} elseif ( XML_ELEMENT_NODE === $child->nodeType ) {
					$tag_name = strtolower( $child->nodeName );
					// Skip <uichemy-*> custom elements and their entire subtree.
					// Their inner template tokens (e.g. {nav_item}) are rendered
					// server-side by the PHP extraction layer and must never be
					// treated as editable text slots.
					if ( strncmp( $tag_name, 'uichemy-', 8 ) === 0 ) {
						continue;
					}
					if ( in_array( $tag_name, $ignore_tags, true ) ) {
						continue;
					}
					if ( in_array( $tag_name, array( 'img', 'svg' ), true ) ) {
						$text_nodes[] = $child;
					} elseif ( in_array( $tag_name, $inline_tags, true ) ) {
						$inline_text = trim( (string) $child->textContent );
						if ( '' !== $inline_text ) {
							$text_nodes[] = $child;
						}
					} else {
						$child_text_nodes = $this->get_text_nodes( $child );
						$text_nodes       = array_merge( $text_nodes, $child_text_nodes );
					}
				}
			}

			return $text_nodes;
		}

		private function apply_slot_settings_to_node( $node, $settings, $slot_index ) {
			if ( ! $node instanceof \DOMNode ) {
				return;
			}

			$kind = $this->get_slot_kind( $node );

			if ( 'image' === $kind && $node instanceof \DOMElement ) {
				$is_image = isset( $settings[ "slot_{$slot_index}_is_image" ] ) ? $settings[ "slot_{$slot_index}_is_image" ] : 'no';
				if ( 'yes' !== $is_image ) {
					return;
				}
				$image_setting = isset( $settings[ "slot_{$slot_index}_image" ] ) ? $settings[ "slot_{$slot_index}_image" ] : array();
				$url           = $this->get_media_url_from_setting( $image_setting );
				if ( '' !== $url ) {
					$node->setAttribute( 'src', htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' ) );
				} else {
					$node->removeAttribute( 'src' );
				}
				$alt = isset( $settings[ "slot_{$slot_index}_image_alt" ] ) ? trim( (string) $settings[ "slot_{$slot_index}_image_alt" ] ) : '';
				if ( '' !== $alt ) {
					$node->setAttribute( 'alt', htmlspecialchars( $alt, ENT_QUOTES, 'UTF-8' ) );
				} else {
					$node->removeAttribute( 'alt' );
				}
				return;
			}

			if ( 'svg' === $kind && $node instanceof \DOMElement ) {
				$is_svg = isset( $settings[ "slot_{$slot_index}_is_svg" ] ) ? $settings[ "slot_{$slot_index}_is_svg" ] : 'no';
				if ( 'yes' !== $is_svg ) {
					return;
				}
				$svg_mode = isset( $settings[ "slot_{$slot_index}_svg_mode" ] ) ? (string) $settings[ "slot_{$slot_index}_svg_mode" ] : 'code';
				if ( 'url' === $svg_mode ) {
					$url_setting = isset( $settings[ "slot_{$slot_index}_svg_url" ] ) ? $settings[ "slot_{$slot_index}_svg_url" ] : array();
					$url         = $this->get_media_url_from_setting( $url_setting );
					if ( '' === $url ) {
						$tag_name_check = strtolower( $node->nodeName );
						if ( 'svg' === $tag_name_check ) {
							$node->removeAttribute( 'data-uc-svg-source' );
							while ( $node->firstChild ) {
								$node->removeChild( $node->firstChild );
							}
						} elseif ( 'img' === $tag_name_check ) {
							$node->removeAttribute( 'src' );
						}
						return;
					}
					$tag_name = strtolower( $node->nodeName );
					if ( 'img' === $tag_name ) {
						$node->setAttribute( 'src', htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' ) );
						return;
					}
					if ( 'svg' !== $tag_name ) {
						return;
					}
					$node->setAttribute( 'data-uc-svg-source', htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' ) );
					while ( $node->firstChild ) {
						$node->removeChild( $node->firstChild );
					}
					$doc        = $node->ownerDocument;
					$image_node = $doc->createElementNS( 'http://www.w3.org/2000/svg', 'image' );
					$image_node->setAttribute( 'href', $url );
					$image_node->setAttributeNS( 'http://www.w3.org/1999/xlink', 'xlink:href', $url );
					$image_node->setAttribute( 'width', '100%' );
					$image_node->setAttribute( 'height', '100%' );
					$image_node->setAttribute( 'preserveAspectRatio', 'xMidYMid meet' );
					$node->appendChild( $image_node );
					return;
				}

				$svg_code = isset( $settings[ "slot_{$slot_index}_svg_code" ] ) ? trim( (string) $settings[ "slot_{$slot_index}_svg_code" ] ) : '';
				if ( '' === $svg_code || ! preg_match( '/^\s*<svg\b/i', $svg_code ) ) {
					$code_media_setting = isset( $settings[ "slot_{$slot_index}_svg_code_media" ] ) ? $settings[ "slot_{$slot_index}_svg_code_media" ] : array();
					$code_media_url     = $this->get_media_url_from_setting( $code_media_setting );
					if ( '' === $code_media_url ) {
						return;
					}
					$tag_name = strtolower( $node->nodeName );
					if ( 'img' === $tag_name ) {
						$node->setAttribute( 'src', htmlspecialchars( $code_media_url, ENT_QUOTES, 'UTF-8' ) );
						return;
					}
					if ( 'svg' !== $tag_name ) {
						return;
					}
					$node->setAttribute( 'data-uc-svg-source', htmlspecialchars( $code_media_url, ENT_QUOTES, 'UTF-8' ) );
					while ( $node->firstChild ) {
						$node->removeChild( $node->firstChild );
					}
					$doc        = $node->ownerDocument;
					$image_node = $doc->createElementNS( 'http://www.w3.org/2000/svg', 'image' );
					$image_node->setAttribute( 'href', $code_media_url );
					$image_node->setAttributeNS( 'http://www.w3.org/1999/xlink', 'xlink:href', $code_media_url );
					$image_node->setAttribute( 'width', '100%' );
					$image_node->setAttribute( 'height', '100%' );
					$image_node->setAttribute( 'preserveAspectRatio', 'xMidYMid meet' );
					$node->appendChild( $image_node );
					return;
				}
				$parsed_dom = new \DOMDocument();
				libxml_use_internal_errors( true );
				$parsed_dom->loadHTML( '<?xml encoding="utf-8" ?>' . $svg_code, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
				libxml_clear_errors();
				$parsed_svg = $parsed_dom->getElementsByTagName( 'svg' )->item( 0 );
				if ( ! $parsed_svg instanceof \DOMElement || ! $node->parentNode instanceof \DOMNode ) {
					return;
				}
				$imported = $node->ownerDocument->importNode( $parsed_svg, true );
				$node->parentNode->replaceChild( $imported, $node );
				return;
			}

			$slot_val = isset( $settings[ "slot_{$slot_index}" ] ) ? trim( $settings[ "slot_{$slot_index}" ] ) : '';
			if ( '' !== $slot_val ) {
				if ( XML_TEXT_NODE === $node->nodeType ) {
					// Text-node nodeValue is taken literally and escaped on
					// saveHTML(); pre-escaping here double-encoded ("&amp;amp;").
					$node->nodeValue = $slot_val;
				} elseif ( XML_ELEMENT_NODE === $node->nodeType ) {
					$node->nodeValue = htmlspecialchars( $slot_val, ENT_QUOTES, 'UTF-8' );
				}
			}

			if ( 'anchor' === $kind && $node instanceof \DOMElement ) {
				$link_setting = isset( $settings[ "slot_{$slot_index}_link" ] ) ? $settings[ "slot_{$slot_index}_link" ] : array();
				$url          = self::sanitize_slot_link_url( isset( $link_setting['url'] ) ? $link_setting['url'] : '' );
				if ( ! empty( $url ) ) {
					$node->setAttribute( 'href', htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' ) );
				}
				// The link control only owns target once the slot has been synced; every
				// control is returned with its default, so empty says nothing about
				// intent. Mirrors the Elementor widget renderer.
				$slot_is_link = isset( $settings[ "slot_{$slot_index}_is_link" ] ) && 'yes' === $settings[ "slot_{$slot_index}_is_link" ];
				if ( ! empty( $link_setting['is_external'] ) ) {
					$node->setAttribute( 'target', '_blank' );
				} elseif ( $slot_is_link ) {
					$node->removeAttribute( 'target' );
				}
				if ( ! empty( $link_setting['nofollow'] ) ) {
					$node->setAttribute( 'rel', 'nofollow' );
				}
				if ( ! empty( $link_setting['custom_attributes'] ) ) {
					$custom_attributes = preg_split( '/((\r?\n)|\|\||\|)/', $link_setting['custom_attributes'] );
					foreach ( $custom_attributes as $attr ) {
						$attr = explode( '|', trim( $attr ), 2 );
						if ( isset( $attr[0], $attr[1] ) && self::is_safe_slot_link_attribute( $attr[0] ) ) {
							$node->setAttribute( trim( $attr[0] ), trim( $attr[1] ) );
						}
					}
				}
			}
		}

		/**
		 * Restore camelCase SVG attribute names after DOMDocument serialization, which
		 * lowercases them. Only text inside an <svg> … </svg> region is rewritten, and
		 * names that are kebab-case in SVG and only camelCase in React (stop-color,
		 * clip-path) are deliberately absent from the map.
		 *
		 * Duplicated from UiChemy_Composer_Widget on purpose: this is the Gutenberg
		 * path and must not depend on the Elementor widget being loaded.
		 *
		 * @param string $html Serialized markup.
		 * @return string
		 */
		public static function restore_svg_attribute_case( $html ) {
			$text = (string) $html;
			if ( '' === $text || false === stripos( $text, '<svg' ) ) {
				return $text;
			}

			static $map = null;
			if ( null === $map ) {
				$names = array(
					'viewBox',
					'preserveAspectRatio',
					'patternUnits',
					'patternContentUnits',
					'patternTransform',
					'gradientUnits',
					'gradientTransform',
					'spreadMethod',
					'clipPathUnits',
					'maskUnits',
					'maskContentUnits',
					'markerWidth',
					'markerHeight',
					'markerUnits',
					'refX',
					'refY',
					'stdDeviation',
					'textLength',
					'lengthAdjust',
					'startOffset',
					'pathLength',
					'baseFrequency',
					'numOctaves',
					'filterUnits',
					'primitiveUnits',
					'kernelMatrix',
					'kernelUnitLength',
					'preserveAlpha',
					'edgeMode',
					'targetX',
					'targetY',
					'tableValues',
					'xChannelSelector',
					'yChannelSelector',
					'diffuseConstant',
					'specularConstant',
					'specularExponent',
					'surfaceScale',
					'limitingConeAngle',
					'pointsAtX',
					'pointsAtY',
					'pointsAtZ',
					'systemLanguage',
					'requiredExtensions',
					'requiredFeatures',
					'attributeName',
					'attributeType',
					'calcMode',
					'keyTimes',
					'keySplines',
					'keyPoints',
					'repeatCount',
					'repeatDur',
					'baseProfile',
					'zoomAndPan',
				);
				$map = array();
				foreach ( $names as $name ) {
					$map[ strtolower( $name ) ] = $name;
				}
			}

			$restored = preg_replace_callback(
				'#<svg\b[^>]*>.*?</svg\s*>#is',
				static function ( $region ) use ( $map ) {
					return preg_replace_callback(
						'/(\s)([A-Za-z][A-Za-z0-9_-]*)(\s*=)/',
						static function ( $attr ) use ( $map ) {
							$lower = strtolower( $attr[2] );
							return isset( $map[ $lower ] )
								? $attr[1] . $map[ $lower ] . $attr[3]
								: $attr[0];
						},
						$region[0]
					);
				},
				$text
			);

			// preg failure returns null; keep the original rather than emitting nothing.
			return ( null === $restored ) ? $text : $restored;
		}

		/**
		 * Public static entry point to scope a raw CSS block to a given selector.
		 *
		 * @param string $raw_css                Raw CSS source.
		 * @param string $widget_scope_selector CSS selector to scope to.
		 * @return string Scoped CSS.
		 */
		public static function scope_css_for_scope( $raw_css, $widget_scope_selector ) {
			$raw_css  = self::decode_code_entities( (string) $raw_css );
			$renderer = new self();
			return self::style_safe( $renderer->scope_css_to_widget( $raw_css, $widget_scope_selector ) );
		}

		/**
		 * Wrap an Elementor Composer widget's author JS so it runs scoped to that
		 * widget instance (shared by the widget's footer output and by the head
		 * placement in UiChemy_Fast_Load, which has no widget object).
		 *
		 * @param string $raw_js    Author JavaScript.
		 * @param string $widget_id Elementor element id.
		 * @return string JS ready to emit, or '' when there is none.
		 */
		public static function elementor_js_runtime( $raw_js, $widget_id ) {
			$raw_js = (string) $raw_js;
			if ( '' === trim( $raw_js ) ) {
				return '';
			}

			// Motion variables -> a values preamble plus plain property reads. A
			// section with no motion block comes back byte-identical.
			if ( class_exists( 'UiChemy_Motion' ) ) {
				$raw_js = UiChemy_Motion::compile( $raw_js );
			}

			$scope_json = wp_json_encode( '.elementor-element-' . $widget_id );
			$body_json  = wp_json_encode( $raw_js, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
			if ( false === $scope_json || false === $body_json ) {
				// Encoding failed — run the author JS unwrapped rather than dropping
				// it, so the section still works (just without instance scoping).
				return $raw_js;
			}

			// %1$s = scope selector, %2$s = JS body — both JSON-encoded safe literals.
			$template = <<<'JS'
(function(){
  var SCOPE=%1$s, BODY=%2$s;
  // Run a widget's script once per page. The same widget's code can reach the page twice (a page rendered a second time, head and footer
  // placement both active, cache/optimizer merges...); every click handler was then added twice, so an accordion opened and closed in
  // the same click (QA: FAQ built by chat does not open on the front end).
  var RAN=(window.__uichComposerJsRan=window.__uichComposerJsRan||{}), HASH=5381, hi;
  for(hi=0;hi<BODY.length;hi++){ HASH=((HASH<<5)+HASH+BODY.charCodeAt(hi))|0; }
  var KEY=SCOPE+'#'+HASH;
  if(RAN[KEY]){ return; }
  RAN[KEY]=1;
  var root=null; try{ root=document.querySelector(SCOPE); }catch(e){}
  var oQS=document.querySelector, oQSA=document.querySelectorAll,
      owA=window.addEventListener, odA=document.addEventListener;
  function fire(t,type,h){ try{ h.call(t,new Event(type)); }catch(e){ if(window.console&&window.console.error) window.console.error('[Composer JS]',e); } }
  if(root){
    document.querySelector=function(s){ var r=null; try{ r=root.querySelector(s); }catch(e){} return r||oQS.call(document,s); };
    document.querySelectorAll=function(s){ var r=null; try{ r=root.querySelectorAll(s); }catch(e){} return (r&&r.length)?r:oQSA.call(document,s); };
  }
  window.addEventListener=function(type,h,o){ if(type==='load'||type==='DOMContentLoaded'){ fire(window,type,h); return; } owA.call(window,type,h,o); };
  document.addEventListener=function(type,h,o){ if(type==='DOMContentLoaded'||type==='load'||type==='readystatechange'){ fire(document,type,h); return; } odA.call(document,type,h,o); };
  try{ (new Function(BODY))(); }
  catch(e){ if(window.console&&window.console.error) window.console.error('[Composer JS]',e); }
  finally{
    window.addEventListener=owA; document.addEventListener=odA;
    document.querySelector=oQS; document.querySelectorAll=oQSA;
  }
})();
JS;

			return sprintf( $template, $scope_json, $body_json );
		}

		private function scope_css_to_widget( $raw_css, $widget_scope_selector ) {
			$css   = trim( (string) $raw_css );
			$scope = trim( (string) $widget_scope_selector );
			if ( '' === $css || '' === $scope ) {
				return $css;
			}

			$scoped = $this->scope_css_block_to_widget( $css, $scope );
			$scoped = $this->reorder_responsive_media_queries_to_end( $scoped );

			// Entrance animations must not start at opacity 0, or Chrome records no LCP.
			return class_exists( 'UiChemy_Fast_Load' ) ? UiChemy_Fast_Load::lcp_safe_keyframes( $scoped ) : $scoped;
		}

		/**
		 * Sort top-level @media rules to the END of the scoped CSS so they take precedence over base
		 * rules at the same specificity. Without this, a desktop/base rule written after a @media rule
		 * in raw_css collapses to identical specificity once scoped and wins the cascade by source
		 * order — defeating the breakpoint override on small viewports.
		 */
		private function reorder_responsive_media_queries_to_end( $css ) {
			$text = (string) $css;
			if ( '' === trim( $text ) || false === strpos( $text, '@media' ) ) {
				return $text;
			}

			$blocks = array();
			$offset = 0;
			$len    = strlen( $text );

			while ( $offset < $len ) {
				$pre_start = $offset;
				while ( $offset < $len ) {
					$c = $text[ $offset ];
					if ( ctype_space( $c ) ) {
						$offset++;
						continue;
					}
					if ( '/' === $c && $offset + 1 < $len && '*' === $text[ $offset + 1 ] ) {
						$end = strpos( $text, '*/', $offset + 2 );
						if ( false === $end ) {
							$offset = $len;
							break;
						}
						$offset = $end + 2;
						continue;
					}
					break;
				}
				$prelude = substr( $text, $pre_start, $offset - $pre_start );
				if ( $offset >= $len ) {
					if ( '' !== $prelude ) {
						$blocks[] = array(
							'type' => 'rule',
							'text' => $prelude,
							'max'  => 0.0,
							'min'  => 0.0,
						);
					}
					break;
				}

				$header_start = $offset;
				$quote        = '';
				while ( $offset < $len ) {
					$c = $text[ $offset ];
					$n = $offset + 1 < $len ? $text[ $offset + 1 ] : '';
					if ( '' !== $quote ) {
						if ( '\\' === $c ) {
							$offset += 2;
							continue;
						}
						if ( $c === $quote ) {
							$quote = '';
						}
						$offset++;
						continue;
					}
					if ( '"' === $c || "'" === $c ) {
						$quote = $c;
						$offset++;
						continue;
					}
					if ( '/' === $c && '*' === $n ) {
						$end = strpos( $text, '*/', $offset + 2 );
						if ( false === $end ) {
							$offset = $len;
							break;
						}
						$offset = $end + 2;
						continue;
					}
					if ( '{' === $c || ';' === $c ) {
						break;
					}
					$offset++;
				}
				if ( $offset >= $len ) {
					$blocks[] = array(
						'type' => 'rule',
						'text' => $prelude . substr( $text, $header_start ),
						'max'  => 0.0,
						'min'  => 0.0,
					);
					break;
				}
				if ( ';' === $text[ $offset ] ) {
					$offset++;
					$blocks[] = array(
						'type' => 'rule',
						'text' => $prelude . substr( $text, $header_start, $offset - $header_start ),
						'max'  => 0.0,
						'min'  => 0.0,
					);
					continue;
				}

				$header     = trim( substr( $text, $header_start, $offset - $header_start ) );
				$depth      = 1;
				$body_quote = '';
				$offset++;
				while ( $offset < $len && $depth > 0 ) {
					$c = $text[ $offset ];
					$n = $offset + 1 < $len ? $text[ $offset + 1 ] : '';
					if ( '' !== $body_quote ) {
						if ( '\\' === $c ) {
							$offset += 2;
							continue;
						}
						if ( $c === $body_quote ) {
							$body_quote = '';
						}
						$offset++;
						continue;
					}
					if ( '"' === $c || "'" === $c ) {
						$body_quote = $c;
						$offset++;
						continue;
					}
					if ( '/' === $c && '*' === $n ) {
						$end = strpos( $text, '*/', $offset + 2 );
						if ( false === $end ) {
							$offset = $len;
							break;
						}
						$offset = $end + 2;
						continue;
					}
					if ( '{' === $c ) {
						$depth++;
					} elseif ( '}' === $c ) {
						$depth--;
					}
					$offset++;
				}
				$block_text = $prelude . substr( $text, $header_start, $offset - $header_start );

				if ( preg_match( '/^\s*@media\b/i', $header ) ) {
					$media_text = preg_replace( '/^\s*@media\s+/i', '', $header );
					$max_w      = PHP_INT_MAX;
					$min_w      = 0.0;
					if ( preg_match( '/max-width\s*:\s*([\d.]+)\s*px/i', $media_text, $m ) ) {
						$max_w = (float) $m[1];
					}
					if ( preg_match( '/min-width\s*:\s*([\d.]+)\s*px/i', $media_text, $m ) ) {
						$min_w = (float) $m[1];
					}
					$blocks[] = array(
						'type' => 'media',
						'text' => $block_text,
						'max'  => $max_w,
						'min'  => $min_w,
						'idx'  => count( $blocks ),
					);
				} else {
					$blocks[] = array(
						'type' => 'rule',
						'text' => $block_text,
						'max'  => 0.0,
						'min'  => 0.0,
					);
				}
			}

			$base_blocks  = array();
			$media_blocks = array();
			foreach ( $blocks as $b ) {
				if ( 'media' === $b['type'] ) {
					$media_blocks[] = $b;
				} else {
					$base_blocks[] = $b;
				}
			}
			/*
			 * Sort only runs of consecutive max-width-only queries (largest
			 * first) and runs of consecutive min-width-only queries (smallest
			 * first). A query is never moved past one of the other kind, so the
			 * authored order between them, which decides which rule wins where
			 * both match, is kept: sorting them all together put every
			 * min-width query first, so `@media (max-width:1024px)` then
			 * `@media (min-width:768px)` flipped and the tablet grid showed the
			 * 1024px rule instead of the canvas's 768px one.
			 */
			$by_width = function ( $a, $b ) {
				if ( $a['max'] !== $b['max'] ) {
					return ( $b['max'] - $a['max'] ) > 0 ? 1 : -1;
				}
				if ( $a['min'] !== $b['min'] ) {
					return ( $a['min'] - $b['min'] ) > 0 ? 1 : -1;
				}
				return ( isset( $a['idx'] ) ? $a['idx'] : 0 ) - ( isset( $b['idx'] ) ? $b['idx'] : 0 );
			};
			/*
			 * Queries with no width at all, such as (hover:hover), do not end a
			 * run and keep their place in it: only the width queries around
			 * them are sorted, so a hover block between the mobile and tablet
			 * blocks no longer leaves the tablet block after the mobile one.
			 */
			$sort_run      = function ( $run ) use ( $by_width ) {
				$slots = array();
				$items = array();
				foreach ( $run as $i => $b ) {
					if ( PHP_INT_MAX !== $b['max'] || 0.0 !== $b['min'] ) {
						$slots[] = $i;
						$items[] = $b;
					}
				}
				usort( $items, $by_width );
				foreach ( $slots as $n => $i ) {
					$run[ $i ] = $items[ $n ];
				}
				return $run;
			};
			$sorted_blocks = array();
			$run           = array();
			$run_kind      = '';
			foreach ( array_values( $media_blocks ) as $b ) {
				$kind = '';
				if ( PHP_INT_MAX !== $b['max'] && 0.0 === $b['min'] ) {
					$kind = 'max';
				} elseif ( PHP_INT_MAX === $b['max'] && 0.0 !== $b['min'] ) {
					$kind = 'min';
				} elseif ( PHP_INT_MAX === $b['max'] && 0.0 === $b['min'] && ( 'max' === $run_kind || 'min' === $run_kind ) ) {
					$run[] = $b;
					continue;
				}
				if ( $kind !== $run_kind || '' === $kind ) {
					$sorted_blocks = array_merge( $sorted_blocks, $sort_run( $run ) );
					$run           = array();
				}
				$run[]    = $b;
				$run_kind = $kind;
			}
			$media_blocks = array_merge( $sorted_blocks, $sort_run( $run ) );

			$out = '';
			foreach ( $base_blocks as $b ) {
				$out .= $b['text'];
			}
			foreach ( $media_blocks as $b ) {
				$out .= $b['text'];
			}
			return $out;
		}

		private function scope_css_block_to_widget( $css, $scope, $base_scope = null ) {
			$css    = (string) $css;
			$output = '';
			$offset = 0;
			$length = strlen( $css );
			$base   = null === $base_scope ? $scope : (string) $base_scope;

			while ( $offset < $length ) {
				$open = $this->find_next_css_open_brace( $css, $offset );
				if ( false === $open ) {
					$output .= substr( $css, $offset );
					break;
				}

				$close = $this->find_matching_css_brace( $css, $open );
				if ( false === $close ) {
					$output .= substr( $css, $offset );
					break;
				}

				$prelude = substr( $css, $offset, $open - $offset );
				$body    = substr( $css, $open + 1, $close - $open - 1 );

				$at_rule_prelude = $prelude;
				$is_at_rule      = (bool) preg_match( '/^\s*@([a-z-]+)/i', $prelude, $matches );
				if ( ! $is_at_rule && preg_match( '/@(media|supports|container|layer|scope|document)\b/i', $prelude, $embedded ) ) {
					// Strip leading garbage (e.g. stale `.elementor-element-x @media (...)` prefix).
					$at_pos          = strpos( $prelude, $embedded[0] );
					$at_rule_prelude = false === $at_pos ? $prelude : substr( $prelude, $at_pos );
					$is_at_rule      = (bool) preg_match( '/^\s*@([a-z-]+)/i', $at_rule_prelude, $matches );
				}
				if ( $is_at_rule ) {
					$at_rule = strtolower( $matches[1] );
					if ( in_array( $at_rule, array( 'media', 'supports', 'container', 'layer', 'scope', 'document' ), true ) ) {
						// Bump specificity inside @media by doubling the base scope. Keeps breakpoint
						// rules winning over higher-specificity base selectors that authored complex
						// chains like `.scope .a .b img { width: 100% }`.
						$inner_scope = 'media' === $at_rule ? $base . $base : $scope;
						$body        = $this->scope_css_block_to_widget( $body, $inner_scope, $base );
					}
					$output .= $at_rule_prelude . '{' . $body . '}';
				} else {
					$scoped_prelude = $this->prefix_css_selector_group( $prelude, $scope, $base );
					$output        .= ( '' === $scoped_prelude ? $prelude : $scoped_prelude ) . '{' . $body . '}';
				}

				$offset = $close + 1;
			}

			return $output;
		}

		private function prefix_css_selector_group( $selector_group, $scope, $base_scope = null ) {
			if ( preg_match( '/^\s*@/', (string) $selector_group ) ) {
				return '';
			}
			$base = null === $base_scope ? $scope : (string) $base_scope;

			$leading_group = '';
			if ( preg_match( '/^(\s*(?:\/\*.*?\*\/\s*)*)(.*)$/s', (string) $selector_group, $group_matches ) ) {
				$leading_group  = isset( $group_matches[1] ) ? $group_matches[1] : '';
				$selector_group = isset( $group_matches[2] ) ? $group_matches[2] : $selector_group;
			}

			$parts  = explode( ',', (string) $selector_group );
			$scoped = array();
			foreach ( $parts as $part ) {
				$selector_leading = '';
				$selector         = (string) $part;
				if ( preg_match( '/^(\s*(?:\/\*.*?\*\/\s*)*)(.*)$/s', $selector, $selector_matches ) ) {
					$selector_leading = isset( $selector_matches[1] ) ? $selector_matches[1] : '';
					$selector         = isset( $selector_matches[2] ) ? $selector_matches[2] : $selector;
				}
				$selector = trim( $selector );
				if ( '' === $selector ) {
					continue;
				}

				$selector = str_ireplace( '{{WRAPPER}}', $scope, $selector );
				$selector = preg_replace(
					'/(^|[\s>+~,(])selector(?=$|[\s>+~#.:,\[])/i',
					'$1' . $scope,
					$selector
				);
				$selector = trim( (string) $selector );
				if ( '' === $selector ) {
					continue;
				}

				$selector_lower = strtolower( $selector );
				if ( 'from' === $selector_lower || 'to' === $selector_lower || preg_match( '/^\d+%$/', $selector ) ) {
					$scoped[] = $selector_leading . $selector;
					continue;
				}
				if ( ':root' === $selector ) {
					$scoped[] = $selector_leading . $scope;
					continue;
				}
				if ( 0 === strpos( $selector, $base ) ) {
					// Already prefixed with the base scope — replace the base with the active (possibly
					// boosted) scope so @media bodies still pick up the doubled-scope specificity.
					$tail     = substr( $selector, strlen( $base ) );
					$scoped[] = $selector_leading . $scope . $tail;
					continue;
				}
				// A leading section wrapper (page-strength override) is the section itself: swap it for the scope.
				if ( preg_match( '/^(\.wp-block-uichemy-composer|\.uichemy-bricks-composer|\.elementor-widget-uichemy-composer)(?=$|[\s>+~:.#\[])/', $selector, $wrapper_match ) ) {
					$scoped[] = $selector_leading . $scope . substr( $selector, strlen( $wrapper_match[1] ) );
					continue;
				}
				$scoped[] = $selector_leading . $scope . ' ' . $selector;
			}

			return empty( $scoped ) ? '' : $leading_group . implode( ', ', $scoped );
		}

		private function find_next_css_open_brace( $css, $offset ) {
			$length = strlen( $css );
			$quote  = '';

			for ( $i = (int) $offset; $i < $length; $i++ ) {
				$char = $css[ $i ];
				$next = $i + 1 < $length ? $css[ $i + 1 ] : '';

				if ( '' !== $quote ) {
					if ( '\\' === $char ) {
						$i++;
						continue;
					}
					if ( $char === $quote ) {
						$quote = '';
					}
					continue;
				}

				if ( '"' === $char || "'" === $char ) {
					$quote = $char;
					continue;
				}

				if ( '/' === $char && '*' === $next ) {
					$end = strpos( $css, '*/', $i + 2 );
					if ( false === $end ) {
						return false;
					}
					$i = $end + 1;
					continue;
				}

				if ( '{' === $char ) {
					return $i;
				}
			}

			return false;
		}

		private function find_matching_css_brace( $css, $open_index ) {
			$length = strlen( $css );
			$depth  = 0;
			$quote  = '';

			for ( $i = (int) $open_index; $i < $length; $i++ ) {
				$char = $css[ $i ];
				$next = $i + 1 < $length ? $css[ $i + 1 ] : '';

				if ( '' !== $quote ) {
					if ( '\\' === $char ) {
						$i++;
						continue;
					}
					if ( $char === $quote ) {
						$quote = '';
					}
					continue;
				}

				if ( '"' === $char || "'" === $char ) {
					$quote = $char;
					continue;
				}

				if ( '/' === $char && '*' === $next ) {
					$end = strpos( $css, '*/', $i + 2 );
					if ( false === $end ) {
						return false;
					}
					$i = $end + 1;
					continue;
				}

				if ( '{' === $char ) {
					$depth++;
					continue;
				}

				if ( '}' === $char ) {
					$depth--;
					if ( 0 === $depth ) {
						return $i;
					}
				}
			}

			return false;
		}

		/**
		 * Extract <uichemy:*> dynamic tags from HTML before DOMDocument processing.
		 * Replaces each tag with an HTML comment placeholder and returns the
		 * modified HTML plus a map of placeholder index → tag info.
		 *
		 * @param string $html Raw HTML string.
		 * @return array{ 0: string, 1: array } [ modified_html, tag_map ]
		 */
		private function extract_dynamic_tags( $html ) {
			$tag_map  = array();
			$index    = 0;
			$last_pos = 0;

			// Captures: $m[1]=type, $m[2]=attrs, $m[3]=inner content (empty for self-closing tags).
			$html = preg_replace_callback(
				'/<uichemy-([a-z0-9_-]+)((?:\s[^>]*)?)\s*(?:\/>\s*|>([\s\S]*?)<\/uichemy-\1>)/is',
				function ( $m ) use ( &$tag_map, &$index, &$last_pos, $html ) {
					$type    = strtolower( $m[1] );
					$attrs   = trim( $m[2] );
					$content = isset( $m[3] ) ? $m[3] : '';

					// Dynamically find preceding HTML to check if we are wrapped inside an open <nav> tag.
					$pos = strpos( $html, $m[0], $last_pos );
					if ( false === $pos ) {
						$pos = $last_pos;
					}
					$preceding_html = substr( $html, 0, $pos );
					$last_pos       = $pos + strlen( $m[0] );

					$is_wrapped_in_nav    = false;
					$is_wrapped_in_anchor = false;
					if ( '' !== $preceding_html ) {
						$nav_open_count  = preg_match_all( '/<nav\b/i', $preceding_html );
						$nav_close_count = preg_match_all( '/<\/nav\b/i', $preceding_html );
						if ( $nav_open_count > $nav_close_count ) {
							$is_wrapped_in_nav = true;
						}
						// Same balance for <a>: a tag that renders its own anchor must not
						// emit one inside an existing link, because the parser hoists the
						// inner <a> out of the outer one.
						$a_open_count  = preg_match_all( '/<a\b/i', $preceding_html );
						$a_close_count = preg_match_all( '/<\/a\b/i', $preceding_html );
						if ( $a_open_count > $a_close_count ) {
							$is_wrapped_in_anchor = true;
						}
					}

					$tag_map[ $index ] = array(
						'type'                 => $type,
						'attrs'                => $attrs,
						'content'              => $content,
						'is_wrapped_in_nav'    => $is_wrapped_in_nav,
						'is_wrapped_in_anchor' => $is_wrapped_in_anchor,
					);
					$placeholder = "<!-- uich-dyn-{$index} -->";
					$index++;
					return $placeholder;
				},
				$html
			);
			return array( $html, $tag_map );
		}

		/**
		 * Replace comment placeholders produced by extract_dynamic_tags() with
		 * the actual rendered content for each dynamic tag type.
		 *
		 * @param string $output    HTML output string containing placeholders.
		 * @param array  $tag_map   Map of index → ['type', 'attrs'].
		 * @param bool   $is_editor Whether rendering inside the Elementor editor.
		 * @return string Final HTML with dynamic tags resolved.
		 */
		private function restore_dynamic_tags( $output, $tag_map, $is_editor ) {
			if ( empty( $tag_map ) ) {
				return $output;
			}
			return preg_replace_callback(
				'/<!-- uich-dyn-(\d+) -->/',
				function ( $m ) use ( $tag_map, $is_editor ) {
					$key = (int) $m[1];
					if ( ! isset( $tag_map[ $key ] ) ) {
						return '';
					}
					return $this->render_dynamic_tag_content(
						$tag_map[ $key ]['type'],
						$tag_map[ $key ]['attrs'],
						$is_editor,
						$tag_map[ $key ]['content'] ?? '',
						$tag_map[ $key ]['is_wrapped_in_nav'] ?? false,
						$tag_map[ $key ]['is_wrapped_in_anchor'] ?? false
					);
				},
				$output
			);
		}

		/**
		 * Resolve which post ID to pull content from.
		 * In the editor the global post is the template — walk up to the current
		 * Elementor document, or fall back to the latest published post.
		 *
		 * @param bool $is_editor
		 * @return int Post ID, or 0 if none found.
		 */
		private function resolve_preview_post_id( $is_editor ) {
			$post_id = get_the_ID();

			if ( ! $is_editor ) {
				return (int) $post_id;
			}

			$editor_post_id = 0;
			if ( class_exists( '\Elementor\Plugin' )
				&& isset( \Elementor\Plugin::$instance->documents )
			) {
				$current_doc = \Elementor\Plugin::$instance->documents->get_current();
				if ( $current_doc ) {
					$editor_post_id = $current_doc->get_main_id();
				}
			}

			if ( ! $editor_post_id ) {
				$editor_post_id = (int) $post_id;
			}

			$post_type       = $editor_post_id ? get_post_type( $editor_post_id ) : false;
			$is_real_content = $editor_post_id && $post_type && 'elementor_library' !== $post_type;

			if ( ! $is_real_content ) {
				$fallback = get_posts( array(
					'numberposts' => 1,
					'post_status' => 'publish',
					'post_type'   => 'post',
					'orderby'     => 'date',
					'order'       => 'DESC',
				) );
				$editor_post_id = ! empty( $fallback ) ? (int) $fallback[0]->ID : 0;
			}

			return $editor_post_id;
		}

		/**
		 * Walk the filtered post content and ensure every heading has an id=""
		 * attribute. Headings that already carry an id are left untouched.
		 * Duplicate slugs get a numeric suffix (-2, -3 …).
		 *
		 * @param string $content Filtered post content HTML.
		 * @return string Content with id attributes injected on headings.
		 */
		private function apply_heading_ids( $content ) {
			$id_count = array();
			return preg_replace_callback(
				'/<(h[1-6])([^>]*?)>(.*?)<\/h[1-6]>/is',
				function ( $m ) use ( &$id_count ) {
					$tag   = $m[1];
					$attrs = $m[2];
					$inner = $m[3];
					if ( preg_match( '/\bid\s*=/i', $attrs ) ) {
						return $m[0]; // already has id
					}
					$base = sanitize_title( wp_strip_all_tags( $inner ) );
					if ( ! $base ) {
						return $m[0];
					}
					$id = $base;
					if ( isset( $id_count[ $base ] ) ) {
						$id_count[ $base ]++;
						$id = $base . '-' . $id_count[ $base ];
					} else {
						$id_count[ $base ] = 0;
					}
					return "<{$tag}{$attrs} id=\"" . esc_attr( $id ) . "\">{$inner}</{$tag}>";
				},
				$content
			);
		}

		/**
		 * Extract an ordered list of headings from filtered content, resolving
		 * the same id="" values that apply_heading_ids() would produce.
		 *
		 * @param string $content Filtered post content HTML (already has heading ids, or not).
		 * @return array[] Each entry: [ 'level' => int, 'text' => string, 'id' => string ]
		 */
		private function extract_headings( $content ) {
			preg_match_all( '/<h([1-6])([^>]*?)>(.*?)<\/h[1-6]>/is', $content, $matches, PREG_SET_ORDER );
			$id_count = array();
			$headings = array();
			foreach ( $matches as $m ) {
				$level = (int) $m[1];
				$attrs = $m[2];
				$inner = $m[3];
				$text  = wp_strip_all_tags( $inner );
				if ( preg_match( '/\bid\s*=\s*["\']([^"\']*)["\']/', $attrs, $id_m ) ) {
					$id = trim( $id_m[1] );
				} else {
					$base = sanitize_title( $text );
					if ( ! $base ) {
						continue;
					}
					$id = $base;
					if ( isset( $id_count[ $base ] ) ) {
						$id_count[ $base ]++;
						$id = $base . '-' . $id_count[ $base ];
					} else {
						$id_count[ $base ] = 0;
					}
				}
				if ( $id ) {
					$headings[] = array(
						'level' => $level,
						'text'  => $text,
						'id'    => $id,
					);
				}
			}
			return $headings;
		}

		/**
		 * Parse the template content inside <uichemy-nav-menu> to extract class names
		 * and structural options for the rendered menu.
		 *
		 * Recognises:
		 *   <li for="nav_item in nav_menu" class="…">
		 *   <ul if="sub_items in nav_item" class="…">
		 *   <li for="sub_item in nav_item.sub_items" class="…">
		 *
		 * @param string $content Inner HTML of the <uichemy-nav-menu> tag.
		 * @return array{item_class:string, has_submenu:bool, submenu_attrs:string, sub_item_class:string}
		 */
		private function parse_nav_template( $content ) {
			$item_class     = '';
			$has_submenu    = false;
			$submenu_attrs  = '';
			$sub_item_class = '';

			// Top-level item: <li for="nav_item in nav_menu" …>
			if ( preg_match( '/<li\b([^>]*?)\bfor=["\']nav_item\s+in\s+nav_menu["\'][^>]*>/i', $content, $m ) ) {
				if ( preg_match( '/\bclass=["\']([^"\']*)["\']/', $m[0], $cm ) ) {
					$item_class = trim( $cm[1] );
				}
			}

			// Submenu container: <ul if="sub_items in nav_item" …>
			if ( preg_match( '/<ul\b([^>]*?)\bif=["\']sub_items\s+in\s+nav_item["\'][^>]*>/i', $content, $m ) ) {
				$has_submenu = true;
				// Collect attrs from the <ul> tag excluding the if="" directive.
				$ul_tag     = $m[0];
				$clean_tag  = preg_replace( '/\s*\bif=["\'][^"\']*["\']/', '', $ul_tag );
				$inner_attrs = preg_replace( '/^<ul\s*|\s*>$/', '', trim( $clean_tag ) );
				$submenu_attrs = trim( (string) $inner_attrs );
			}

			// Sub-item: <li for="sub_item in nav_item.sub_items" …>
			if ( preg_match( '/<li\b[^>]*\bfor=["\']sub_item\s+in\s+nav_item\.sub_items["\'][^>]*>/i', $content, $m ) ) {
				if ( preg_match( '/\bclass=["\']([^"\']*)["\']/', $m[0], $cm ) ) {
					$sub_item_class = trim( $cm[1] );
				}
			}

			return array(
				'item_class'    => $item_class,
				'has_submenu'   => $has_submenu,
				'submenu_attrs' => $submenu_attrs,
				'sub_item_class' => $sub_item_class,
			);
		}

		/**
		 * Fetch the active WordPress navigation menu items.
		 * Tries common theme location names in priority order, then falls back
		 * to the first registered location.
		 *
		 * @return array{ top: WP_Post[], by_parent: array<int, WP_Post[]> }|array Empty on failure.
		 */
		private function get_active_nav_menu_items( $menu = '', $location = '' ) {
			$locations = get_nav_menu_locations();
			$menu_id   = 0;

			// An explicit menu (id, slug or name) wins, then an explicit location.
			// An unknown one renders an empty nav rather than another menu: a
			// footer silently showing the header's links is the harder bug to see.
			if ( '' !== (string) $menu ) {
				$picked = wp_get_nav_menu_object( ctype_digit( (string) $menu ) ? (int) $menu : (string) $menu );
				if ( ! $picked ) {
					return array();
				}
				$menu_id = (int) $picked->term_id;
			} elseif ( '' !== (string) $location ) {
				$wanted = strtolower( (string) $location );
				foreach ( (array) $locations as $loc_slug => $loc_menu_id ) {
					if ( strtolower( (string) $loc_slug ) === $wanted ) {
						$menu_id = (int) $loc_menu_id;
						break;
					}
				}
				if ( ! $menu_id ) {
					return array();
				}
			}

			if ( ! $menu_id && ! empty( $locations ) && is_array( $locations ) ) {
				// Normalize keys to lowercase for a case-insensitive search
				$normalized_locations = array();
				foreach ( $locations as $k => $v ) {
					$normalized_locations[ strtolower( $k ) ] = (int) $v;
				}

				foreach ( array( 'primary', 'main', 'header', 'primary-menu', 'main-navigation', 'header-menu', 'menu-1' ) as $loc ) {
					if ( ! empty( $normalized_locations[ $loc ] ) ) {
						$menu_id = $normalized_locations[ $loc ];
						break;
					}
				}

				// If priority locations are not found/assigned, look for ANY active assigned location
				if ( ! $menu_id ) {
					foreach ( $locations as $loc_slug => $loc_menu_id ) {
						if ( ! empty( $loc_menu_id ) ) {
							$menu_id = (int) $loc_menu_id;
							break;
						}
					}
				}
			}

			// No location-assigned menu found — fall back to the first registered menu
			if ( ! $menu_id ) {
				$all_menus = wp_get_nav_menus();
				if ( ! empty( $all_menus ) && ! is_wp_error( $all_menus ) ) {
					$menu_id = (int) $all_menus[0]->term_id;
				}
			}

			if ( ! $menu_id ) {
				return array();
			}

			$items = wp_get_nav_menu_items( $menu_id );
			if ( ! $items || is_wp_error( $items ) ) {
				return array();
			}

			$top_level = array();
			$by_parent = array();
			foreach ( $items as $item ) {
				$pid = (int) $item->menu_item_parent;
				if ( 0 === $pid ) {
					$top_level[] = $item;
				} else {
					$by_parent[ $pid ][] = $item;
				}
			}

			return array( 'top' => $top_level, 'by_parent' => $by_parent );
		}

		/**
		 * `hreflang` and `lang` (and aria-current) of a language switcher item that UiChemy
		 * Multilingual expanded into the menu, as WordPress menus get them through
		 * `nav_menu_link_attributes`; '' for any other item.
		 *
		 * @param object $item Menu item.
		 * @return string Attributes with a leading space, escaped.
		 */
		private static function switcher_link_attrs( $item ) {
			if ( ! is_object( $item ) || empty( $item->uich_l10n_item ) || ! class_exists( 'Uich_L10n_Switcher' ) || ! method_exists( 'Uich_L10n_Switcher', 'menu_link_attributes' ) ) {
				return '';
			}
			$out = '';
			foreach ( (array) Uich_L10n_Switcher::menu_link_attributes( array(), $item ) as $name => $value ) {
				if ( in_array( $name, array( 'hreflang', 'lang', 'aria-current' ), true ) && is_scalar( $value ) && '' !== (string) $value ) {
					$out .= ' ' . $name . '="' . esc_attr( (string) $value ) . '"';
				}
			}
			return $out;
		}

		/**
		 * Build the final <nav> HTML for a nav-menu tag using parsed template config
		 * and fetched menu items.
		 *
		/**
		 * Build the final <nav> or <ul> HTML for a nav-menu tag using parsed template config
		 * and fetched menu items.
		 *
		 * @param array  $tpl        Output of parse_nav_template().
		 * @param array  $menu_data  Output of get_active_nav_menu_items().
		 * @param string $outer_attrs Attribute string for the outer <nav> (from the tag).
		 * @param bool   $is_wrapped_in_nav Whether the tag is already wrapped in a <nav> container.
		 * @return string
		 */
		private function render_nav_menu_html( $tpl, $menu_data, $outer_attrs, $is_wrapped_in_nav = false ) {
			$top       = $menu_data['top'];
			$by_parent = $menu_data['by_parent'];

			$item_class     = $tpl['item_class'];
			$sub_item_class = $tpl['sub_item_class'];
			$submenu_attrs  = $tpl['submenu_attrs'];

			$items_html = '';
			foreach ( $top as $item ) {
				$item_id      = (int) $item->ID;
				$sub_items    = isset( $by_parent[ $item_id ] ) ? $by_parent[ $item_id ] : array();
				$has_children = count( $sub_items ) > 0;

				// Use only user-defined classes — no auto-injected modifiers.
				$li_attr = $item_class ? ' class="' . esc_attr( $item_class ) . '"' : '';
				$link    = '<a href="' . esc_url( $item->url ) . '"' . self::switcher_link_attrs( $item ) . '>' . UiChemy_Inert_Shortcodes::text( esc_html( $item->title ) ) . '</a>';

				$submenu_html = '';
				if ( $has_children ) {
					$sub_html = '';
					foreach ( $sub_items as $sub ) {
						$sub_link  = '<a href="' . esc_url( $sub->url ) . '"' . self::switcher_link_attrs( $sub ) . '>' . UiChemy_Inert_Shortcodes::text( esc_html( $sub->title ) ) . '</a>';
						$sub_class = $sub_item_class ? ' class="' . esc_attr( $sub_item_class ) . '"' : '';
						$sub_html .= '<li' . $sub_class . '>' . $sub_link . '</li>';
					}
					// Wrap submenu with user-defined attrs (class, etc.) from <ul if="…">.
					$ul_open      = '<ul' . ( $submenu_attrs ? ' ' . $submenu_attrs : '' ) . '>';
					$submenu_html = $ul_open . $sub_html . '</ul>';
				}

				$items_html .= '<li' . $li_attr . '>' . $link . $submenu_html . '</li>';
			}

			$outer_attr = $outer_attrs ? ' ' . $outer_attrs : '';
			if ( $is_wrapped_in_nav ) {
				// Render direct <ul> so horizontal/vertical flex/grid layouts and BEM selector specificity are perfectly preserved
				return '<ul' . $outer_attr . '>' . $items_html . '</ul>';
			}

			// Outer tag becomes <nav> with a <ul> wrapper so <li> items are
			// valid HTML children and browsers / DOMDocument never auto-insert
			// an implicit <ul> that would shift CSS selector specificity.
			return '<nav' . $outer_attr . '><ul>' . $items_html . '</ul></nav>';
		}

		/**
		 * Parse the template content inside <uichemy-toc> to extract class names
		 * and structural options for the rendered TOC.
		 *
		 * Recognises:
		 *   <li for="heading in headings" class="…">
		 *   <ul if="sub_headings in heading" class="…">
		 *   <li for="sub_heading in heading.sub_headings" class="…">
		 *
		 * @param string $content Inner HTML of the <uichemy-toc> tag.
		 * @return array{item_class:string, has_submenu:bool, submenu_attrs:string, sub_item_class:string}
		 */
		private function parse_toc_template( $content ) {
			$item_class     = '';
			$has_submenu    = false;
			$submenu_attrs  = '';
			$sub_item_class = '';

			// Top-level item: <li for="heading in headings" …>
			if ( preg_match( '/<li\b[^>]*\bfor=["\']heading\s+in\s+headings["\'][^>]*>/i', $content, $m ) ) {
				if ( preg_match( '/\bclass=["\']([^"\']*)["\']/', $m[0], $cm ) ) {
					$item_class = trim( $cm[1] );
				}
			}

			// Submenu container: <ul if="sub_headings in heading" …>
			if ( preg_match( '/<ul\b[^>]*\bif=["\']sub_headings\s+in\s+heading["\'][^>]*>/i', $content, $m ) ) {
				$has_submenu = true;
				$ul_tag      = $m[0];
				$clean_tag   = preg_replace( '/\s*\bif=["\'][^"\']*["\']/', '', $ul_tag );
				$inner_attrs = preg_replace( '/^<ul\s*|\s*>$/', '', trim( $clean_tag ) );
				$submenu_attrs = trim( (string) $inner_attrs );
			}

			// Sub-item: <li for="sub_heading in heading.sub_headings" …>
			if ( preg_match( '/<li\b[^>]*\bfor=["\']sub_heading\s+in\s+heading\.sub_headings["\'][^>]*>/i', $content, $m ) ) {
				if ( preg_match( '/\bclass=["\']([^"\']*)["\']/', $m[0], $cm ) ) {
					$sub_item_class = trim( $cm[1] );
				}
			}

			return array(
				'item_class'     => $item_class,
				'has_submenu'    => $has_submenu,
				'submenu_attrs'  => $submenu_attrs,
				'sub_item_class' => $sub_item_class,
			);
		}

		/**
		 * Convert a flat ordered heading list into a two-level tree:
		 * top-level headings (those with no shallower ancestor in the list)
		 * and their direct/indirect children grouped by parent heading id.
		 *
		 * Uses a depth-stack so the parent of any heading is always the nearest
		 * preceding heading at a shallower level, regardless of how many levels
		 * are skipped.
		 *
		 * @param array[] $headings Output of extract_headings().
		 * @return array{ top: array[], by_parent: array<string, array[]> }
		 */
		private function build_heading_tree( $headings ) {
			$top       = array();
			$by_parent = array();
			$stack     = array(); // each entry is a heading array

			foreach ( $headings as $h ) {
				$level = (int) $h['level'];

				// Pop entries at the same or deeper level — they are closed.
				while ( ! empty( $stack ) && (int) end( $stack )['level'] >= $level ) {
					array_pop( $stack );
				}

				if ( empty( $stack ) ) {
					$top[] = $h;
				} else {
					$parent_id                 = end( $stack )['id'];
					$by_parent[ $parent_id ][] = $h;
				}

				$stack[] = $h;
			}

			return array( 'top' => $top, 'by_parent' => $by_parent );
		}

		/**
		 * Build the final TOC HTML using parsed template config and the heading tree.
		 * Rendering is fully recursive — h3 inside h2 inside h1 all work correctly,
		 * with the sub-item template (class + ul attrs) re-applied at every depth.
		 *
		 * @param array  $tpl          Output of parse_toc_template().
		 * @param array  $heading_data Output of build_heading_tree().
		 * @param string $outer_attrs  Attribute string for the outer <nav> (from the tag).
		 * @return string
		 */
		private function render_toc_html( $tpl, $heading_data, $outer_attrs ) {
			$by_parent      = $heading_data['by_parent'];
			$item_class     = $tpl['item_class'];
			$sub_item_class = $tpl['sub_item_class'];
			$submenu_attrs  = $tpl['submenu_attrs'];
			$has_sub_tpl    = $tpl['has_submenu'];

			/**
			 * Recursively render a list of headings.
			 * Top-level items use $item_class; every deeper level uses $sub_item_class.
			 * The same $submenu_attrs <ul> wrapper is applied at every nesting depth.
			 */
			$render_items = null;
			$render_items = function( $items, $is_top_level ) use (
				&$render_items, $by_parent,
				$item_class, $sub_item_class, $submenu_attrs, $has_sub_tpl
			) {
				$html = '';
				foreach ( $items as $h ) {
					$li_class = $is_top_level ? $item_class : $sub_item_class;
					$li_attr  = $li_class ? ' class="' . esc_attr( $li_class ) . '"' : '';
					$link     = '<a href="#' . UiChemy_Inert_Shortcodes::text( esc_attr( $h['id'] ) ) . '">' . UiChemy_Inert_Shortcodes::text( esc_html( $h['text'] ) ) . '</a>';

					$sub_items    = $has_sub_tpl && isset( $by_parent[ $h['id'] ] ) ? $by_parent[ $h['id'] ] : array();
					$submenu_html = '';
					if ( ! empty( $sub_items ) ) {
						$ul_open      = '<ul' . ( $submenu_attrs ? ' ' . $submenu_attrs : '' ) . '>';
						$submenu_html = $ul_open . $render_items( $sub_items, false ) . '</ul>';
					}

					$html .= '<li' . $li_attr . '>' . $link . $submenu_html . '</li>';
				}
				return $html;
			};

			$nav_attr = $outer_attrs ? ' ' . $outer_attrs : '';
			return '<nav' . $nav_attr . '>' . $render_items( $heading_data['top'], true ) . '</nav>';
		}

		/**
		 * Render the output for a single <uichemy-*> dynamic tag.
		 *
		 * @param string $type              Tag type slug (e.g. 'post-content', 'toc', 'nav-menu').
		 * @param string $attrs_str         Raw attribute string from the original tag.
		 * @param bool   $is_editor         Whether rendering inside the Elementor editor.
		 * @param string $content           Inner HTML content of the tag (for content-bearing tags).
		 * @param bool   $is_wrapped_in_nav Whether the tag is already wrapped in a <nav> container.
		 * @return string Rendered HTML.
		 */
		private function render_dynamic_tag_content( $type, $attrs_str, $is_editor, $content = '', $is_wrapped_in_nav = false, $is_wrapped_in_anchor = false ) {
			$attrs_str = trim( $attrs_str );
			$attr_open = $attrs_str ? ' ' . $attrs_str : '';
			$open_tag  = "<div{$attr_open}>";
			$close_tag = '</div>';

			$post_id = $this->resolve_preview_post_id( $is_editor );

			// A password-protected post keeps its body (and its headings) hidden until the
			// visitor enters the password, as the theme would. In the editor, someone who
			// can edit that post still sees it.
			$locked = $post_id && post_password_required( $post_id ) && ! ( $is_editor && current_user_can( 'edit_post', $post_id ) );

			// ── post-content ──────────────────────────────────────────────────────
			if ( 'post-content' === $type ) {
				$post_content = '';
				if ( $post_id && $locked ) {
					$post_content = get_the_password_form( $post_id );
				} elseif ( $post_id ) {
					$post_content = apply_filters( 'the_content', get_post_field( 'post_content', $post_id ) );
					// Ensure headings carry id="" so <uichemy-toc /> links resolve.
					$post_content = $this->apply_heading_ids( $post_content );
					// Its shortcodes already ran. The document is run through shortcodes
					// again, which must not run what that pass printed as text.
					$post_content = UiChemy_Inert_Shortcodes::apply( $post_content );
				}
				if ( $attrs_str ) {
					return $open_tag . $post_content . $close_tag;
				}
				return $post_content;
			}

			// ── toc ───────────────────────────────────────────────────────────────
			if ( 'toc' === $type ) {
				$heading_data = array( 'top' => array(), 'by_parent' => array() );
				if ( $post_id && ! $locked ) {
					$post_content = apply_filters( 'the_content', get_post_field( 'post_content', $post_id ) );
					$headings     = $this->extract_headings( $post_content );
					$heading_data = $this->build_heading_tree( $headings );
				}
				if ( empty( $heading_data['top'] ) ) {
					$nav_attr = $attrs_str ? ' ' . $attrs_str : '';
					return '<nav' . $nav_attr . '></nav>';
				}
				$tpl = $content
					? $this->parse_toc_template( $content )
					: array(
						'item_class'     => '',
						'has_submenu'    => true,
						'submenu_attrs'  => '',
						'sub_item_class' => '',
					);
				return $this->render_toc_html( $tpl, $heading_data, $attrs_str );
			}

			// ── site-logo ─────────────────────────────────────────────────────────
			// Renders the WordPress "Site Logo" (set via Appearance → Customize →
			// Site Identity → Logo). The default output is a clickable link to
			// the home URL wrapping an <img> with width/height/alt resolved from
			// the attachment. Any attrs on the tag are passed through to the
			// wrapping <a> element (e.g. `class="site-logo"` or `data-foo="bar"`).
			//
			//   Self-closing:   <uichemy-site-logo />
			//   With class:     <uichemy-site-logo class="header-logo" />
			//
			// If no custom logo is configured on the site, the site name is
			// rendered as a text fallback inside the same <a> wrapper so the
			// header doesn't collapse during preview.
			if ( 'site-logo' === $type ) {
				$logo_url    = '';
				$logo_width  = 0;
				$logo_height = 0;
				$logo_alt    = '';

				$logo_id = (int) get_theme_mod( 'custom_logo' );
				if ( $logo_id ) {
					$logo_src = wp_get_attachment_image_src( $logo_id, 'full' );
					if ( $logo_src ) {
						$logo_url    = (string) $logo_src[0];
						$logo_width  = (int) $logo_src[1];
						$logo_height = (int) $logo_src[2];
						$logo_alt    = (string) get_post_meta( $logo_id, '_wp_attachment_image_alt', true );
					}
				}
				if ( '' === $logo_alt ) {
					$logo_alt = (string) get_bloginfo( 'name' );
				}

				$home_url = esc_url( home_url( '/' ) );
				$a_attr   = $attrs_str ? ' ' . $attrs_str : '';

				// Already inside a link — emit the mark alone; the surrounding anchor
				// provides the link.
				if ( $is_wrapped_in_anchor ) {
					if ( '' === $logo_url ) {
						return '<span' . $a_attr . '>' . esc_html( get_bloginfo( 'name' ) ) . '</span>';
					}
					return sprintf(
						'<img%s src="%s" width="%d" height="%d" alt="%s" />',
						$a_attr,
						esc_url( $logo_url ),
						$logo_width,
						$logo_height,
						esc_attr( $logo_alt )
					);
				}

				if ( '' === $logo_url ) {
					// No custom logo set — render the site name as a text
					// fallback so the user can see/style something while
					// previewing in the editor.
					return '<a' . $a_attr . ' href="' . $home_url . '"><span>' . esc_html( get_bloginfo( 'name' ) ) . '</span></a>';
				}

				return sprintf(
					'<a%s href="%s"><img src="%s" width="%d" height="%d" alt="%s" /></a>',
					$a_attr,
					$home_url,
					esc_url( $logo_url ),
					$logo_width,
					$logo_height,
					esc_attr( $logo_alt )
				);
			}

			// ── site-icon ─────────────────────────────────────────────────────────
			// Renders the WordPress "Site Icon" — the favicon set via Appearance
			// → Customize → Site Identity → Site Icon. This is a DIFFERENT
			// setting from the Site Logo (favicons live in `option('site_icon')`,
			// not in the `custom_logo` theme mod). Useful when you want the
			// browser-tab icon inside your header (e.g. as a small avatar next
			// to the brand name, or as a mobile-only logo).
			//
			//   Self-closing:        <uichemy-site-icon />
			//   With class + size:   <uichemy-site-icon class="favicon" data-size="64" />
			//
			// Attrs are forwarded to the wrapping <a>. The optional `data-size`
			// attr picks which generated favicon size to load (WordPress emits
			// 32 / 192 / 270 / 512 by default — 192 is the safe default for a
			// crisp render at normal CSS sizes).
			if ( 'site-icon' === $type ) {
				$icon_size = 192;
				if ( $attrs_str && preg_match( '/\bdata-size\s*=\s*"(\d+)"/i', $attrs_str, $sm ) ) {
					$icon_size = max( 16, (int) $sm[1] );
				}

				$icon_url = function_exists( 'get_site_icon_url' ) ? (string) get_site_icon_url( $icon_size ) : '';
				$home_url = esc_url( home_url( '/' ) );
				$a_attr   = $attrs_str ? ' ' . $attrs_str : '';

				if ( '' === $icon_url ) {
					// No site icon configured — fall back to a clearly-empty
					// link so the user sees that the slot exists in the layout
					// but knows they still need to upload one in Customize.
					return '<a' . $a_attr . ' href="' . $home_url . '"></a>';
				}

				$icon_alt = (string) get_bloginfo( 'name' );

				return sprintf(
					'<a%s href="%s"><img src="%s" width="%d" height="%d" alt="%s" /></a>',
					$a_attr,
					$home_url,
					esc_url( $icon_url ),
					$icon_size,
					$icon_size,
					esc_attr( $icon_alt )
				);
			}

			// ── nav-menu ──────────────────────────────────────────────────────────
			if ( 'nav-menu' === $type ) {
				// menu="footer-menu" (slug, name or id) or location="footer" picks
				// one menu; without either it is the header's location menu, as
				// before. Both attributes are consumed here, not printed.
				$pick = array( 'menu' => '', 'location' => '' );
				if ( $attrs_str ) {
					foreach ( array_keys( $pick ) as $pick_key ) {
						if ( preg_match( '/(?:^|\s)' . $pick_key . '\s*=\s*(["\'])(.*?)\1/i', $attrs_str, $pm ) ) {
							$pick[ $pick_key ] = trim( $pm[2] );
							$attrs_str         = trim( str_replace( $pm[0], ' ', $attrs_str ) );
						}
					}
				}
				$menu_data = $this->get_active_nav_menu_items( $pick['menu'], $pick['location'] );
				if ( empty( $menu_data ) ) {
					$nav_attr = $attrs_str ? ' ' . $attrs_str : '';
					return $is_wrapped_in_nav ? '<ul' . $nav_attr . '></ul>' : '<nav' . $nav_attr . '></nav>';
				}
				$tpl = $content
					? $this->parse_nav_template( $content )
					: array(
						'item_class'     => '',
						'has_submenu'    => true,
						'submenu_attrs'  => '',
						'sub_item_class' => '',
					);
				return $this->render_nav_menu_html( $tpl, $menu_data, $attrs_str, $is_wrapped_in_nav );
			}

			// ── woo-* ─────────────────────────────────────────────────────────────
			// WooCommerce's cart, checkout, account and thank-you output, its
			// add-to-cart form, its reviews and its mini cart — all in
			// UiChemy_Woo_Tags, which the Elementor widget's own copy of this
			// pipeline delegates to as well. See that class for why the tags exist
			// and why none of them render live in a builder preview.
			if ( class_exists( 'UiChemy_Woo_Tags' ) && UiChemy_Woo_Tags::handles( $type ) ) {
				return UiChemy_Woo_Tags::render( $type, $attrs_str, $is_editor );
			}

			return '';
		}
	}
}
