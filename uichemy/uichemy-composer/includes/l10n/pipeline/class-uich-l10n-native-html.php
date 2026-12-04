<?php
/**
 * UiChemy Multilingual: the builders' own widgets and blocks, read from what they render.
 *
 * Elementor widgets (any version, atomic too), Bricks elements and blocks are never
 * read from their data: no widget, setting or block is named anywhere. A post's
 * content is rendered the way its builder renders it for a visitor, the UiChemy
 * sections are taken out (they are read from their own markup), and every text the
 * rest shows (text, and alt, title, aria-label, placeholder, button values) is a unit
 * named by its words, `t:{hash}` (Uich_L10n_Section_Units, the same reader and the
 * same names as UiChemy sections). On a page in another language, the HTML the
 * builder renders gets each text's translation written in by its words (apply()).
 *
 * What a widget shows from elsewhere (a list of the latest posts, products, a menu)
 * is read too: it is what the page shows.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Native_Html' ) ) {

	/**
	 * Native content read and translated from its rendered HTML.
	 */
	class Uich_L10n_Native_Html {

		/**
		 * Wrappers of UiChemy sections in rendered builder HTML (read apart).
		 */
		const COMPOSER_CLASSES = array( 'elementor-widget-uichemy-composer', 'wp-block-uichemy-composer', 'brxe-uichemy-composer' );

		/**
		 * Other wrappers left out of the page's texts: language switchers (every language's own name)
		 * and what visitors wrote (comments, reviews): never sent to the AI as the page's words.
		 */
		const SKIP_CLASSES = array( 'uich-lang-switcher', 'wp-block-uichemy-language-switcher', 'wp-block-latest-comments', 'wp-block-comments', 'comment-list', 'commentlist', 'comment-content', 'woocommerce-Reviews' );

		/**
		 * Blocks left out of a post's own texts: UiChemy sections (read apart), and blocks
		 * showing another object that is translated as itself (a synced pattern, a template
		 * part, a navigation menu).
		 */
		const SKIP_BLOCKS = array( 'uichemy/composer', 'core/block', 'core/template-part', 'core/navigation' );

		/**
		 * Root-level text runs may hold these tags (classic text between blocks).
		 */
		const INLINE = array( 'a', 'abbr', 'b', 'bdi', 'bdo', 'br', 'cite', 'code', 'data', 'del', 'dfn', 'em', 'i', 'img', 'ins', 'kbd', 'mark', 'q', 's', 'samp', 'small', 'span', 'strong', 'sub', 'sup', 'time', 'u', 'var', 'wbr' );

		/**
		 * Tags with no end tag.
		 */
		const VOID = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr' );

		/**
		 * Splits HTML into raw elements (script, style, textarea, template), comments, tags and
		 * text. A tag's quoted attribute values may hold `>` (Alpine `x-show="n > 0"`, JSON in a
		 * data attribute), so a tag is read up to the `>` outside quotes.
		 */
		const TOKENS = '/(<(?:script|style|textarea|template)\b.*?<\/(?:script|style|textarea|template)\s*>|<!--.*?-->|<[a-zA-Z\/!?](?:[^>"\']|"[^"]*"|\'[^\']*\')*>)/is';

		/**
		 * How the last read of each post went (render()): post ID => `ok` (read), `failed` (the
		 * builder threw while rendering) or `empty` (the post has builder content but rendered
		 * nothing). Only an `ok` read may drop the rows of texts it no longer finds
		 * (Uich_L10n_Sync::prune()).
		 *
		 * @var array<int,string>
		 */
		private static $status = array();

		/**
		 * How the last read of a post went: `ok`, `failed`, `empty`, or '' (not read in this request).
		 *
		 * @param int $post_id Post ID.
		 * @return string
		 */
		public static function status( $post_id ) {
			return isset( self::$status[ (int) $post_id ] ) ? self::$status[ (int) $post_id ] : '';
		}

		/**
		 * True while a post renders to be read (render()): the language layers stay out.
		 *
		 * @var bool
		 */
		private static $rendering = false;

		/**
		 * Whether a post is being rendered to be read now.
		 *
		 * @return bool
		 */
		public static function rendering() {
			return self::$rendering;
		}

		/**
		 * The texts a post's builder content shows (UiChemy sections aside), named by their words.
		 *
		 * @param WP_Post $post    Post.
		 * @param string  $builder Its builder (Uich_L10n_Document::builder()).
		 * @return array<string,string> `t:{hash}[@attr]` => canonical value.
		 */
		public static function units( WP_Post $post, $builder ) {
			$html = self::render( $post, (string) $builder );
			if ( '' === trim( $html ) ) {
				return array();
			}
			$read = self::readable( $html );
			if ( null === $read ) {
				self::$status[ (int) $post->ID ] = 'failed';
				return array();
			}
			$out = Uich_L10n_Section_Units::units( '', $read );
			foreach ( $out as $key => $value ) {
				if ( Uich_L10n_Block_Units::only_code( (string) $value ) ) {
					unset( $out[ $key ] ); // Only a shortcode or Twig: nothing to translate.
				}
			}
			return $out;
		}

		/**
		 * Rendered HTML made readable by the section reader, the same way when it is read and
		 * when it is translated: a verse (`<pre class="wp-block-verse">`, a poem, not code) is
		 * read as text, and classic text sitting between blocks (no element around it) is
		 * read paragraph by paragraph. self::plain() takes it back.
		 *
		 * @param string $html Rendered HTML.
		 * @return string
		 */
		private static function readable( $html ) {
			$read = preg_replace( '/<pre(\s[^>]*\bclass="[^"]*\bwp-block-verse\b[^"]*"[^>]*)>(.*?)<\/pre>/is', '<div data-uich-pre="1"$1>$2</div>', (string) $html );
			return null === $read ? null : self::narrow( self::wrap_bare( $read ) ); // null: a regex failed.
		}

		/**
		 * HTML where a text sits in one `<span>` beside icons (an accordion title and its "+",
		 * a list item's icon and its text, a button's label and its arrow): that span is read as
		 * the text, so the icons stay outside it and the translation goes inside the span.
		 * The span is read as a `<label data-uich-span="1">` (a text block of the reader);
		 * self::wide() gives it back. The same for the block editor (Uich_L10n_Block_Units).
		 *
		 * @param string $html HTML.
		 * @return string
		 */
		public static function narrow( $html ) {
			$html = (string) $html;
			if ( false === stripos( $html, '<span' ) ) {
				return $html;
			}
			$parts = preg_split( self::TOKENS, $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
			if ( ! is_array( $parts ) ) {
				return $html;
			}
			$els   = array(); // id => { tag, open (part index), close, kids[], own (letters of its own), any (letters inside) }.
			$stack = array();
			$root  = array(
				'kids' => array(),
				'own'  => false,
			);
			$letters = static function ( $text ) {
				return (bool) preg_match( '/[\p{L}\p{N}]/u', html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			};
			foreach ( $parts as $i => $part ) {
				$top = $stack ? $stack[ count( $stack ) - 1 ] : -1;
				if ( '<' !== $part[0] || 0 === strpos( $part, '<!' ) ) {
					if ( '<' !== $part[0] && $letters( $part ) ) {
						for ( $x = count( $stack ) - 1; $x >= 0; $x-- ) {
							$els[ $stack[ $x ] ]['any'] = true;
						}
						if ( $top >= 0 ) {
							$els[ $top ]['own'] = true;
						} else {
							$root['own'] = true;
						}
					}
					continue;
				}
				if ( ! preg_match( '/^<(\/?)([a-zA-Z][a-zA-Z0-9-]*)/', $part, $t ) ) {
					continue;
				}
				$tag = strtolower( $t[2] );
				if ( '/' === $t[1] ) {
					for ( $x = count( $stack ) - 1; $x >= 0; $x-- ) {
						if ( $els[ $stack[ $x ] ]['tag'] === $tag ) {
							$els[ $stack[ $x ] ]['close'] = $i;
							$stack                         = array_slice( $stack, 0, $x );
							break;
						}
					}
					continue;
				}
				$id         = count( $els );
				$els[ $id ] = array(
					'tag'   => $tag,
					'open'  => $i,
					'close' => -1,
					'kids'  => array(),
					'own'   => false,
					'any'   => false,
				);
				if ( $top >= 0 ) {
					$els[ $top ]['kids'][] = $id;
				} else {
					$root['kids'][] = $id;
				}
				$raw = in_array( $tag, array( 'script', 'style', 'textarea', 'template' ), true );
				if ( ! $raw && ! in_array( $tag, self::VOID, true ) && '/>' !== substr( $part, -2 ) ) {
					$stack[] = $id;
				}
			}
			$hit = false;
			foreach ( $els as $el ) {
				if ( $el['own'] || count( $el['kids'] ) < 2 ) {
					continue; // Words of its own, or nothing beside the one child.
				}
				$with = array();
				foreach ( $el['kids'] as $kid ) {
					if ( $els[ $kid ]['any'] ) {
						$with[] = $kid;
					}
				}
				if ( 1 !== count( $with ) ) {
					continue;
				}
				$span = $els[ $with[0] ];
				if ( 'span' !== $span['tag'] || $span['close'] < 0 ) {
					continue;
				}
				$parts[ $span['open'] ]  = (string) preg_replace( '/^<span\b/i', '<label data-uich-span="1"', $parts[ $span['open'] ] );
				$parts[ $span['close'] ] = '</label>';
				$hit                     = true;
			}
			return $hit ? implode( '', $parts ) : $html;
		}

		/**
		 * HTML read with self::narrow() as it was.
		 *
		 * @param string $html HTML.
		 * @return string
		 */
		public static function wide( $html ) {
			$html = (string) $html;
			if ( false === strpos( $html, 'data-uich-span="1"' ) ) {
				return $html;
			}
			$parts = preg_split( '/(<\/?label\b[^>]*>)/i', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
			if ( ! is_array( $parts ) ) {
				return $html;
			}
			$stack = array();
			foreach ( (array) $parts as $i => $part ) {
				if ( preg_match( '/^<label\b/i', $part ) ) {
					$ours    = false !== strpos( $part, 'data-uich-span="1"' );
					$stack[] = $ours;
					if ( $ours ) {
						$parts[ $i ] = (string) preg_replace( '/^<label data-uich-span="1"/i', '<span', $part );
					}
				} elseif ( preg_match( '/^<\/label/i', $part ) && $stack ) {
					if ( array_pop( $stack ) ) {
						$parts[ $i ] = '</span>';
					}
				}
			}
			return implode( '', (array) $parts );
		}

		/**
		 * HTML read with self::readable() as it was rendered.
		 *
		 * @param string $html HTML.
		 * @return string
		 */
		private static function plain( $html ) {
			$out = preg_replace( '/<p data-uich-bare="1">(.*?)<\/p>/s', '$1', (string) $html );
			$out = null === $out ? null : preg_replace( '/<div data-uich-pre="1"(\s[^>]*)?>(.*?)<\/div>/is', '<pre$1>$2</pre>', $out );
			return null === $out ? null : self::wide( $out ); // null: a regex failed (backtrack or JIT limit on a long page).
		}

		/**
		 * Root-level text (and the inline tags in it) wrapped in `<p data-uich-bare="1">`, one per
		 * paragraph (a blank line ends one), so each is a text of its own.
		 *
		 * @param string $html HTML.
		 * @return string
		 */
		private static function wrap_bare( $html ) {
			$parts = preg_split( self::TOKENS, (string) $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
			if ( ! is_array( $parts ) ) {
				return (string) $html;
			}
			$out   = '';
			$run   = '';
			$depth = 0; // Inside an element that is not part of a run.
			$keep  = 0; // Inside an inline element of a run.
			$flush = function () use ( &$out, &$run ) {
				if ( '' !== $run && preg_match( '/[\p{L}\p{N}]/u', wp_strip_all_tags( $run ) ) && preg_match( '/^(\s*)(.*?)(\s*)$/s', $run, $m ) ) {
					// A single line break inside a classic paragraph is a `<br />` (what wpautop()
					// prints): part of the text, so its translation keeps the break.
					$body = preg_replace( '/(?<=[^>\s])[ \t]*\n[ \t]*(?=[^<\s])/', "<br />\n", $m[2] );
					$out .= $m[1] . '<p data-uich-bare="1">' . ( null === $body ? $m[2] : $body ) . '</p>' . $m[3];
				} else {
					$out .= $run;
				}
				$run = '';
			};
			foreach ( $parts as $part ) {
				$tag = '';
				$end = false;
				$opens = false; // A tag that has content and an end tag.
				if ( '<' === $part[0] && preg_match( '/^<(\/?)([a-zA-Z][a-zA-Z0-9-]*)/', $part, $t ) ) {
					$tag   = strtolower( $t[2] );
					$end   = '/' === $t[1];
					$raw   = in_array( $tag, array( 'script', 'style', 'textarea', 'template' ), true ) && ! $end; // Taken whole.
					$opens = ! $raw && ! $end && ! in_array( $tag, self::VOID, true ) && '/>' !== substr( $part, -2 );
				}
				if ( $depth > 0 ) {
					$out .= $part;
					$depth += $opens ? 1 : ( $end ? -1 : 0 );
					continue;
				}
				if ( $keep > 0 ) {
					$run  .= $part;
					$keep += $opens ? 1 : ( $end ? -1 : 0 );
					continue;
				}
				if ( '' === $tag && '<' !== $part[0] ) { // Root-level text: a blank line ends a paragraph.
					$pieces = preg_split( '/(\n\s*\n)/', $part, -1, PREG_SPLIT_DELIM_CAPTURE );
					foreach ( (array) $pieces as $i => $piece ) {
						if ( 1 === $i % 2 ) {
							$flush();
							$out .= $piece;
						} else {
							$run .= $piece;
						}
					}
					continue;
				}
				if ( '' !== $tag && ! $end && in_array( $tag, self::INLINE, true ) ) {
					$run .= $part;
					$keep = $opens ? 1 : 0;
					continue;
				}
				$flush();
				$out  .= $part;
				$depth = $opens ? 1 : 0;
			}
			$flush();
			return $out;
		}

		/**
		 * A post's content as its builder renders it, without UiChemy sections, in the
		 * site's language.
		 *
		 * @param WP_Post $post    Post.
		 * @param string  $builder Builder.
		 * @return string
		 */
		public static function render( WP_Post $post, $builder ) {
			if ( self::$rendering ) {
				return '';
			}
			self::$rendering = true;
			self::$status[ (int) $post->ID ] = 'ok';
			$keep_post       = isset( $GLOBALS['post'] ) ? $GLOBALS['post'] : null;
			$keep_lang       = class_exists( 'Uich_L10n_Context' ) ? Uich_L10n_Context::current() : '';
			if ( class_exists( 'Uich_L10n_Context' ) && class_exists( 'Uich_L10n_Languages' ) ) {
				Uich_L10n_Context::set( Uich_L10n_Languages::default_code() ); // The source, never a translation.
			}
			// Read as a visitor sees the page: no logged-in user (a greeting, an editor-only widget,
			// a builder's edit mode, a membership block), in the site's language (not the saving
			// person's profile language, which would read gettext defaults in another language).
			$keep_user = get_current_user_id();
			if ( $keep_user ) {
				wp_set_current_user( 0 );
			}
			$switched = function_exists( 'switch_to_locale' ) && function_exists( 'determine_locale' ) && determine_locale() !== get_locale() && switch_to_locale( get_locale() );
			$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			setup_postdata( $post );
			$level = ob_get_level();
			ob_start();
			try {
				if ( 'elementor' === $builder ) {
					$html = self::render_elementor( (int) $post->ID );
				} elseif ( 'bricks' === $builder ) {
					$html = self::render_bricks( $post );
				} elseif ( class_exists( 'Uich_L10n_Document' ) && Uich_L10n_Document::CB === $builder ) {
					$html = ''; // A UiChemy page builder document is one UiChemy section.
				} else {
					$html = self::render_blocks( (string) $post->post_content );
				}
			} catch ( Throwable $e ) {
				$html                            = '';
				self::$status[ (int) $post->ID ] = 'failed';
			} finally {
				// Anything a widget echoed outside its markup, and any buffer it left open: back to
				// the level the request had, so nothing leaks into the save's AJAX or REST answer.
				while ( ob_get_level() > $level ) {
					ob_end_clean();
				}
				wp_reset_postdata();
				$GLOBALS['post'] = $keep_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
				if ( $switched ) {
					restore_previous_locale();
				}
				if ( $keep_user ) {
					wp_set_current_user( $keep_user );
				}
				if ( class_exists( 'Uich_L10n_Context' ) && '' !== (string) $keep_lang ) {
					Uich_L10n_Context::set( $keep_lang );
				}
				self::$rendering = false;
			}
			if ( 'ok' === self::$status[ (int) $post->ID ] && '' === trim( wp_strip_all_tags( (string) $html ) ) && self::has_source( $post, (string) $builder ) ) {
				self::$status[ (int) $post->ID ] = 'empty'; // Builder content, yet nothing rendered: read again later, drop nothing.
			}
			return self::without_composer( (string) $html );
		}

		/**
		 * Whether a post holds builder content (non-UiChemy) that should render something.
		 *
		 * @param WP_Post $post    Post.
		 * @param string  $builder Builder.
		 * @return bool
		 */
		private static function has_source( WP_Post $post, $builder ) {
			if ( 'elementor' === $builder ) {
				$raw = (string) get_post_meta( (int) $post->ID, '_elementor_data', true );
				return '' !== $raw && '[]' !== $raw && preg_match( '/"widgetType"\s*:\s*"(?!uichemy-composer")/', $raw );
			}
			if ( 'bricks' === $builder ) {
				$raw = get_post_meta( (int) $post->ID, defined( 'BRICKS_DB_PAGE_CONTENT' ) ? BRICKS_DB_PAGE_CONTENT : '_bricks_page_content_2', true );
				if ( ! is_array( $raw ) ) {
					return false;
				}
				foreach ( $raw as $el ) {
					if ( is_array( $el ) && isset( $el['name'] ) && 'uichemy-composer' !== $el['name'] && ! in_array( $el['name'], array( 'section', 'container', 'block', 'div' ), true ) ) {
						return true;
					}
				}
				return false;
			}
			$text = preg_replace( '/<!--\s*wp:uichemy\/composer\b.*?(?:\/-->|<!--\s*\/wp:uichemy\/composer\s*-->)/s', '', (string) $post->post_content );
			return '' !== trim( wp_strip_all_tags( (string) $text ) );
		}

		/**
		 * Block content rendered, without UiChemy blocks.
		 *
		 * @param string $content post_content.
		 * @return string
		 */
		private static function render_blocks( $content ) {
			if ( '' === trim( $content ) ) {
				return '';
			}
			if ( function_exists( 'parse_blocks' ) && false !== strpos( $content, '<!-- wp:' ) ) {
				$keep    = array();
				$walk    = function ( array $blocks ) use ( &$walk ) {
					$out = array();
					foreach ( $blocks as $block ) {
						if ( isset( $block['blockName'] ) && in_array( $block['blockName'], self::SKIP_BLOCKS, true ) ) {
							continue; // Read apart (UiChemy), or translated as its own object.
						}
						if ( ! empty( $block['innerBlocks'] ) ) {
							// innerContent holds one null per inner block, in order: a block left out
							// takes its null with it, or render_block() reads past the list.
							$kept    = array();
							$content = array();
							$n       = 0;
							foreach ( (array) $block['innerContent'] as $piece ) {
								if ( null !== $piece ) {
									$content[] = $piece;
									continue;
								}
								$inner = isset( $block['innerBlocks'][ $n ] ) ? $block['innerBlocks'][ $n ] : null;
								++$n;
								if ( null === $inner || ( isset( $inner['blockName'] ) && in_array( $inner['blockName'], self::SKIP_BLOCKS, true ) ) ) {
									continue;
								}
								$kept[]    = $inner;
								$content[] = null;
							}
							$block['innerBlocks']  = $walk( $kept );
							$block['innerContent'] = $content;
						}
						$out[] = $block;
					}
					return $out;
				};
				$keep    = $walk( parse_blocks( $content ) );
				$content = serialize_blocks( $keep );
				$html    = do_blocks( $content );
			} else {
				// Classic text as `the_content` holds it when the page is translated (priority 9,
				// before wpautop): paragraphs are split on blank lines by self::wrap_bare().
				$html = $content;
			}
			// Shortcodes stay as written: a text holding one is the same in the stored content
			// (excerpts, feeds, template parts translate that) and in the page.
			return $html;
		}

		/**
		 * An Elementor post's content as Elementor renders it (every widget, any version).
		 *
		 * @param int $post_id Post ID.
		 * @return string
		 */
		private static function render_elementor( $post_id ) {
			if ( ! class_exists( '\Elementor\Plugin' ) || ! isset( \Elementor\Plugin::$instance->frontend ) ) {
				return '';
			}
			// Elementor reads global colours and fonts through its own REST call; with no REST
			// server yet, it builds one holding only its routes (and drops `rest_api_init`), and
			// every later REST call in this request finds no route. The site's own server first.
			if ( function_exists( 'rest_get_server' ) && did_action( 'init' ) && empty( $GLOBALS['wp_rest_server'] ) ) {
				rest_get_server();
			}
			// The page as saved now: Elementor's document and element caches may hold an older one.
			if ( isset( \Elementor\Plugin::$instance->documents ) ) {
				\Elementor\Plugin::$instance->documents->get( (int) $post_id, false );
			}
			// Elementor's page cache (`_elementor_element_cache`) is neither read nor written here.
			$no_cache = static function () {
				return 'disable';
			};
			add_filter( 'pre_option_elementor_element_cache_ttl', $no_cache, 999 );
			add_filter( 'elementor/element/is_dynamic_content', '__return_true', 999 );
			try {
				if ( self::missing_widgets( (int) $post_id ) ) {
					self::$status[ (int) $post_id ] = 'partial'; // A widget whose plugin is off renders nothing: its texts are not gone.
				}
				return (string) \Elementor\Plugin::$instance->frontend->get_builder_content( (int) $post_id, false );
			} finally {
				remove_filter( 'elementor/element/is_dynamic_content', '__return_true', 999 );
				remove_filter( 'pre_option_elementor_element_cache_ttl', $no_cache, 999 );
			}
		}

		/**
		 * Whether an Elementor page uses a widget type Elementor does not know now (its plugin is off).
		 *
		 * @param int $post_id Post ID.
		 * @return bool
		 */
		private static function missing_widgets( $post_id ) {
			if ( ! isset( \Elementor\Plugin::$instance->widgets_manager ) ) {
				return false;
			}
			$raw = (string) get_post_meta( (int) $post_id, '_elementor_data', true );
			if ( ! preg_match_all( '/"widgetType"\s*:\s*"([^"]+)"/', $raw, $m ) ) {
				return false;
			}
			foreach ( array_unique( $m[1] ) as $type ) {
				$widget = \Elementor\Plugin::$instance->widgets_manager->get_widget_types( (string) $type );
				// Unknown, or a stand-in: with Elementor Pro off, Elementor registers a promotion
				// widget under each Pro widget's name ("Upgrade to Pro" box), which renders none of
				// the widget's own text.
				if ( ! $widget || false !== stripos( get_class( $widget ), 'Promotion' ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * A Bricks post's areas as Bricks renders them, without UiChemy elements.
		 *
		 * @param WP_Post $post Post.
		 * @return string
		 */
		private static function render_bricks( WP_Post $post ) {
			if ( ! class_exists( '\Bricks\Frontend' ) || ! method_exists( '\Bricks\Frontend', 'render_data' ) ) {
				return '';
			}
			$out = '';
			$map = array(
				'content' => defined( 'BRICKS_DB_PAGE_CONTENT' ) ? BRICKS_DB_PAGE_CONTENT : '_bricks_page_content_2',
				'header'  => defined( 'BRICKS_DB_PAGE_HEADER' ) ? BRICKS_DB_PAGE_HEADER : '_bricks_page_header_2',
				'footer'  => defined( 'BRICKS_DB_PAGE_FOOTER' ) ? BRICKS_DB_PAGE_FOOTER : '_bricks_page_footer_2',
			);
			$keep = class_exists( '\Bricks\Database' ) && isset( \Bricks\Database::$page_data ) && is_array( \Bricks\Database::$page_data ) ? \Bricks\Database::$page_data : null;
			if ( null !== $keep ) {
				\Bricks\Database::$page_data['preview_or_post_id'] = (int) $post->ID; // Its own dynamic data.
			}
			try {
				foreach ( $map as $area => $meta ) {
					$elements = get_post_meta( (int) $post->ID, $meta, true );
					if ( ! is_array( $elements ) || ! $elements ) {
						continue;
					}
					if ( class_exists( '\Bricks\Elements' ) && isset( \Bricks\Elements::$elements ) && is_array( \Bricks\Elements::$elements ) ) {
						foreach ( $elements as $el ) {
							if ( is_array( $el ) && isset( $el['name'] ) && ! isset( \Bricks\Elements::$elements[ $el['name'] ] ) ) {
								self::$status[ (int) $post->ID ] = 'partial'; // An element whose plugin is off.
								break;
							}
						}
					}
					$out .= (string) \Bricks\Frontend::render_data( self::bricks_without_composer( $elements ), $area );
				}
			} finally {
				if ( null !== $keep ) {
					\Bricks\Database::$page_data = $keep;
				}
			}
			return $out;
		}

		/**
		 * Bricks elements without UiChemy elements (and what they hold).
		 *
		 * @param array $elements Flat Bricks element list.
		 * @return array
		 */
		private static function bricks_without_composer( array $elements ) {
			$drop = array();
			foreach ( $elements as $el ) {
				if ( is_array( $el ) && isset( $el['name'], $el['id'] ) && 'uichemy-composer' === $el['name'] ) {
					$drop[ (string) $el['id'] ] = true;
				}
			}
			if ( ! $drop ) {
				return $elements;
			}
			$out = array();
			foreach ( $elements as $el ) {
				if ( ! is_array( $el ) || isset( $drop[ (string) ( $el['id'] ?? '' ) ] ) || isset( $drop[ (string) ( $el['parent'] ?? '' ) ] ) ) {
					continue;
				}
				if ( isset( $el['children'] ) && is_array( $el['children'] ) ) {
					$el['children'] = array_values(
						array_filter(
							$el['children'],
							function ( $c ) use ( $drop ) {
								return ! isset( $drop[ (string) $c ] );
							}
						)
					);
				}
				$out[] = $el;
			}
			return $out;
		}

		/**
		 * Rendered HTML without the UiChemy sections in it (their wrappers and all they hold).
		 *
		 * @param string $html HTML.
		 * @return string
		 */
		public static function without_composer( $html ) {
			$html = (string) $html;
			$hit  = false;
			foreach ( array_merge( self::COMPOSER_CLASSES, self::SKIP_CLASSES ) as $class ) {
				if ( false !== strpos( $html, $class ) ) {
					$hit = true;
					break;
				}
			}
			if ( ! $hit || ! class_exists( 'DOMDocument' ) ) {
				return $html;
			}
			$dom  = new DOMDocument();
			$prev = libxml_use_internal_errors( true );
			$dom->loadHTML( '<?xml encoding="utf-8"?><div id="uich-native-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
			libxml_clear_errors();
			libxml_use_internal_errors( $prev );
			$xpath = new DOMXPath( $dom );
			foreach ( array_merge( self::COMPOSER_CLASSES, self::SKIP_CLASSES ) as $class ) {
				foreach ( iterator_to_array( $xpath->query( '//*[contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")]' ) ) as $el ) {
					if ( $el->parentNode ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
						$el->parentNode->removeChild( $el ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
					}
				}
			}
			$root = $dom->getElementById( 'uich-native-root' );
			if ( ! $root ) {
				return $html;
			}
			$out = '';
			foreach ( $root->childNodes as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
				$out .= $dom->saveHTML( $child );
			}
			return $out;
		}

		/**
		 * Rendered builder HTML with each text's translation written in by its words
		 * (`t:` values; UiChemy sections are already in the language and stay as they are).
		 *
		 * @param string               $html   Rendered HTML.
		 * @param array<string,string> $values The object's values in the language.
		 * @return string
		 */
		public static function apply( $html, array $values ) {
			$texts = array();
			foreach ( $values as $key => $value ) {
				if ( 0 === strpos( (string) $key, 't:' ) && '' !== (string) $value ) {
					$texts[ (string) $key ] = (string) $value;
				}
			}
			if ( ! $texts || '' === trim( (string) $html ) ) {
				return (string) $html;
			}
			$read = self::readable( (string) $html );
			if ( null === $read ) {
				return (string) $html; // A regex failed: the page as rendered, never a blank one.
			}
			$out = Uich_L10n_Section_Units::apply( $read, $texts );
			if ( ! is_string( $out ) || '' === $out || $out === $read ) {
				return (string) $html;
			}
			$plain = self::plain( $out );
			return is_string( $plain ) && '' !== $plain ? $plain : (string) $html;
		}
	}
}
