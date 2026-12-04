<?php
/**
 * UiChemy Multilingual: synced patterns (`wp_block`) shown translated where a
 * page embeds them.
 *
 * A synced pattern is one post with its own units (blk:, ba:), extracted and
 * queued like any overlay type (Uich_L10n_Languages::OVERLAY_TYPES); it has no
 * address, so no slug unit, no hreflang and no sitemap entry. Core renders a
 * `core/block` from the pattern's stored post_content (wp-includes/blocks/
 * block.php: run_shortcode(), autoembed(), block hooks, parse_blocks(), then
 * the inner blocks are rendered one by one). Every inner block passes through
 * `render_block_data` with the `core/block` instance as its parent
 * (WP_Block::render()), so the pattern's content is translated once per
 * request and language (the same steps core runs, on the translated text) and
 * each inner block is handed its translated twin, matched by position. The
 * pattern post and the post cache are never changed.
 *
 * A block theme's edited template parts (`wp_template_part`) and navigation
 * menus (`wp_navigation`) are overlays the same way:
 *   - a template part stored in the database: core fires
 *     `render_block_core_template_part_post` with the part's content, then
 *     renders its top-level blocks with no parent (do_blocks(), after its
 *     shortcodes ran). Each one is matched by position (same block names and
 *     attributes) and handed its twin from the translated content. Parts only in the theme's files have no
 *     units and stay as they are;
 *   - a navigation block: its items (`block_core_navigation_render_inner_blocks`)
 *     get the label and title of their twin in the translated menu, matched by
 *     position and block name. A block with no `ref` and no inner blocks shows
 *     the most recently published menu (core's fallback; read, never created).
 *     Uich_L10n_Overlay_Links then translates the links and a label that is a
 *     linked post's title.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Overlay_Patterns' ) ) {

	/**
	 * Synced pattern, template part and navigation menu overlay.
	 */
	class Uich_L10n_Overlay_Patterns implements Uich_L10n_Overlay {

		/**
		 * Translated blocks: "ref:lang" (patterns), "part:ID:lang" and
		 * "nav:ID:lang" => parsed blocks, null when none.
		 *
		 * @var array<string,array|null>
		 */
		private static $memo = array();

		/**
		 * Template parts being rendered, innermost last: null (a part not read
		 * from the database, or nothing translated) or { source, twin, at, open }
		 * (its parsed content, the translated twin, the position of its next
		 * top-level block, the top-level block being rendered or null).
		 *
		 * @var array<int,array|null>
		 */
		private static $parts = array();

		/**
		 * Index in $parts of the part whose top-level block just started
		 * (opened() records the block as rendered), -1 when none.
		 *
		 * @var int
		 */
		private static $opening = -1;

		/**
		 * Navigation blocks being rendered, innermost last: the `wp_navigation`
		 * post ID, -1 (core's fallback menu) or 0 (items of its own).
		 *
		 * @var int[]
		 */
		private static $navs = array();

		/**
		 * Filters added?
		 *
		 * @var bool
		 */
		private $registered = false;

		/** {@inheritDoc} */
		public function object_type() {
			return 'post';
		}

		/**
		 * {@inheritDoc}
		 *
		 * @param string $lang Language code of the request.
		 */
		public function register( $lang ) {
			if ( $this->registered ) {
				return;
			}
			$this->registered = true;
			add_filter( 'render_block_data', array( $this, 'inner' ), 1, 3 );
			add_filter( 'render_block_data', array( $this, 'part_block' ), 2, 3 );
			add_filter( 'render_block_data', array( $this, 'opened' ), PHP_INT_MAX, 1 );
			add_action( 'render_block_core_template_part_post', array( $this, 'part_post' ), 10, 4 );
			add_filter( 'render_block', array( $this, 'leave' ), 1, 2 );
			add_filter( 'block_core_navigation_render_inner_blocks', array( $this, 'navigation' ), 5, 1 );
			add_action( 'uichemy/l10n/units_changed', array( __CLASS__, 'units_changed' ), 10, 3 );
		}

		/**
		 * `render_block_data` (1): an inner block of a synced pattern gets its
		 * translated twin in the request language.
		 *
		 * @param array         $parsed Parsed block.
		 * @param array         $source Parsed block before the filters.
		 * @param WP_Block|null $parent Parent block instance.
		 * @return array
		 */
		public function inner( $parsed, $source = array(), $parent = null ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || ! is_array( $parsed ) || ! $parent instanceof WP_Block || 'core/block' !== $parent->name || empty( $parent->parsed_block['attrs']['ref'] ) ) {
				return $parsed;
			}
			$list  = self::translated( (int) $parent->parsed_block['attrs']['ref'], $lang );
			$inner = isset( $parent->parsed_block['innerBlocks'] ) && is_array( $parent->parsed_block['innerBlocks'] ) ? $parent->parsed_block['innerBlocks'] : array();
			if ( ! $list || count( $list ) !== count( $inner ) ) {
				return $parsed;
			}
			foreach ( $inner as $i => $block ) {
				if ( $block === $parsed ) {
					$name = isset( $parsed['blockName'] ) ? $parsed['blockName'] : null;
					return isset( $list[ $i ] ) && is_array( $list[ $i ] ) && ( isset( $list[ $i ]['blockName'] ) ? $list[ $i ]['blockName'] : null ) === $name ? $list[ $i ] : $parsed;
				}
			}
			return $parsed;
		}

		/**
		 * `render_block_data` (2): a top-level block of a template part read
		 * from the database gets its translated twin; a template part or a
		 * navigation block starting to render is remembered (leave() forgets it).
		 *
		 * Core `do_blocks()` renders a part's top-level blocks in order, each with no
		 * parent, after core ran the part's shortcodes, so a block is matched by
		 * position (blocks rendered with no parent while a top-level block is
		 * open, e.g. by a post content block, are not the part's), and swapped
		 * only when the stored block, the rendered one and the twin have the same
		 * block names (the stored and the rendered one the same attributes too).
		 *
		 * @param array         $parsed Parsed block.
		 * @param array         $source Parsed block before the filters.
		 * @param WP_Block|null $parent Parent block instance.
		 * @return array
		 */
		public function part_block( $parsed, $source = array(), $parent = null ) {
			if ( ! is_array( $parsed ) || '' === Uich_L10n_Overlays::lang() ) {
				return $parsed;
			}
			$name = isset( $parsed['blockName'] ) ? $parsed['blockName'] : null;
			$last = count( self::$parts ) - 1;
			if ( null === $parent && $last >= 0 && is_array( self::$parts[ $last ] ) && null === self::$parts[ $last ]['open'] && is_array( $source ) ) {
				$frame                        = self::$parts[ $last ];
				$i                            = (int) $frame['at'];
				self::$parts[ $last ]['at']   = $i + 1;
				self::$parts[ $last ]['open'] = true; // opened() stores the block as rendered.
				self::$opening                = $last;
				$stored                       = isset( $frame['source'][ $i ] ) && is_array( $frame['source'][ $i ] ) ? $frame['source'][ $i ] : null;
				$twin                         = isset( $frame['twin'][ $i ] ) && is_array( $frame['twin'][ $i ] ) ? $frame['twin'][ $i ] : null;
				if ( $stored && $twin && self::same_block( $stored, $source, true ) && self::same_block( $twin, $source, false ) ) {
					$parsed = $twin;
				}
			}
			if ( 'core/template-part' === $name ) {
				self::$parts[] = null; // part_post() fills it when the part is read from the database.
			} elseif ( 'core/navigation' === $name ) {
				$attrs = isset( $parsed['attrs'] ) && is_array( $parsed['attrs'] ) ? $parsed['attrs'] : array();
				$ref   = isset( $attrs['ref'] ) ? $attrs['ref'] : ( isset( $attrs['navigationMenuId'] ) ? $attrs['navigationMenuId'] : null );
				if ( is_numeric( $ref ) && (int) $ref > 0 ) {
					self::$navs[] = (int) $ref;
				} elseif ( empty( $parsed['innerBlocks'] ) && ! isset( $attrs['__unstableLocation'] ) ) {
					self::$navs[] = -1;
				} else {
					self::$navs[] = 0;
				}
			}
			return $parsed;
		}

		/**
		 * `render_block_data` (last): the top-level block of a template part that
		 * just started, as it is rendered (leave() closes it with that block).
		 *
		 * @param array $parsed Parsed block.
		 * @return array
		 */
		public function opened( $parsed ) {
			if ( self::$opening >= 0 && isset( self::$parts[ self::$opening ] ) && is_array( self::$parts[ self::$opening ] ) ) {
				self::$parts[ self::$opening ]['open'] = $parsed;
			}
			self::$opening = -1;
			return $parsed;
		}

		/**
		 * Same block name and inner block names, and the same attributes when
		 * asked (text may differ: translated, or shortcodes run).
		 *
		 * @param array $a     Parsed block.
		 * @param array $b     Parsed block.
		 * @param bool  $attrs Compare attributes too (never with a twin: they may be translated).
		 * @return bool
		 */
		private static function same_block( array $a, array $b, $attrs = true ) {
			$shape = static function ( array $block ) use ( &$shape ) {
				$inner = array();
				foreach ( isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ? $block['innerBlocks'] : array() as $child ) {
					$inner[] = is_array( $child ) ? $shape( $child ) : null;
				}
				return array( isset( $block['blockName'] ) ? $block['blockName'] : null, $inner );
			};
			if ( $shape( $a ) !== $shape( $b ) ) {
				return false;
			}
			$a_attrs = isset( $a['attrs'] ) && is_array( $a['attrs'] ) ? $a['attrs'] : array();
			$b_attrs = isset( $b['attrs'] ) && is_array( $b['attrs'] ) ? $b['attrs'] : array();
			return ! $attrs || $a_attrs == $b_attrs; // phpcs:ignore Universal.Operators.StrictComparisons -- Key order may differ.
		}

		/**
		 * `render_block_core_template_part_post`: the part about to render is
		 * this post; remember its content and translated twin.
		 *
		 * @param string  $id         Template part ID (theme//slug).
		 * @param array   $attributes Block attributes.
		 * @param WP_Post $post       Template part post.
		 * @param string  $content    Content core renders (block hooks applied).
		 * @return void
		 */
		public function part_post( $id, $attributes = array(), $post = null, $content = '' ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || ! self::$parts || ! $post instanceof WP_Post || 'wp_template_part' !== $post->post_type ) {
				return;
			}
			$source = parse_blocks( (string) $content );
			$twin   = self::part_twin( $post, $lang );
			if ( ! $twin || count( $twin ) !== count( $source ) ) {
				return; // Nothing translated, or not the same blocks: rendered as stored.
			}
			self::$parts[ count( self::$parts ) - 1 ] = array(
				'source' => $source,
				'twin'   => $twin,
				'at'     => 0,
				'open'   => null,
			);
		}

		/**
		 * `render_block` (1): a template part, a part's top-level block or a
		 * navigation block is done.
		 *
		 * @param string $content Block HTML.
		 * @param array  $block   Parsed block.
		 * @return string
		 */
		public function leave( $content, $block = array() ) {
			$name = is_array( $block ) && isset( $block['blockName'] ) ? $block['blockName'] : null;
			if ( 'core/template-part' === $name && self::$parts ) {
				array_pop( self::$parts );
			} elseif ( 'core/navigation' === $name && self::$navs ) {
				array_pop( self::$navs );
			}
			$last = count( self::$parts ) - 1;
			if ( $last >= 0 && is_array( self::$parts[ $last ] ) && is_array( self::$parts[ $last ]['open'] ) && self::$parts[ $last ]['open'] === $block ) {
				self::$parts[ $last ]['open'] = null;
			}
			return $content;
		}

		/**
		 * A template part's top-level blocks in a language, built as core builds
		 * them from its content (null: nothing translated).
		 *
		 * @param WP_Post $post Template part post.
		 * @param string  $lang Language code.
		 * @return array|null
		 */
		private static function part_twin( WP_Post $post, $lang ) {
			$ck = 'part:' . (int) $post->ID . ':' . $lang;
			if ( array_key_exists( $ck, self::$memo ) ) {
				return self::$memo[ $ck ];
			}
			self::$memo[ $ck ] = null;
			$content           = self::apply_units( (int) $post->ID, (string) $post->post_content, $lang );
			if ( null === $content ) {
				return null;
			}
			// The steps render_block_core_template_part() runs (block hooks), on a copy.
			if ( function_exists( '_build_block_template_result_from_post' ) ) {
				$copy               = clone $post;
				$copy->post_content = $content;
				$template           = _build_block_template_result_from_post( $copy );
				if ( is_wp_error( $template ) || ! isset( $template->content ) ) {
					return null;
				}
				$content = (string) $template->content;
			}
			// Then _wp_apply_block_content_filters() runs the shortcodes before do_blocks().
			self::$memo[ $ck ] = parse_blocks( do_shortcode( shortcode_unautop( $content ) ) );
			return self::$memo[ $ck ];
		}

		/**
		 * `block_core_navigation_render_inner_blocks` (5): navigation items get
		 * the label and title of their twin in the translated menu (same
		 * position, same block name). Runs before Uich_L10n_Overlay_Links, which
		 * translates the links and a label that is a linked post's title.
		 *
		 * @param WP_Block_List|array $blocks Inner blocks.
		 * @return WP_Block_List|array
		 */
		public function navigation( $blocks ) {
			$lang = Uich_L10n_Overlays::lang();
			$ref  = self::$navs ? (int) self::$navs[ count( self::$navs ) - 1 ] : 0;
			if ( '' === $lang || 0 === $ref || ( ! $blocks instanceof WP_Block_List && ! is_array( $blocks ) ) ) {
				return $blocks;
			}
			if ( -1 === $ref ) {
				$ref = self::fallback_menu();
			}
			$twin = $ref > 0 ? self::nav_twin( $ref, $lang ) : null;
			if ( $twin ) {
				self::labels( $blocks, $twin );
			}
			return $blocks;
		}

		/**
		 * The menu core shows in a navigation block with neither `ref` nor inner
		 * blocks: the most recently published one. Read only (core's
		 * WP_Navigation_Fallback::get_fallback() may create a menu, and
		 * block_core_navigation_get_most_recently_published_navigation() is
		 * deprecated); the same query.
		 *
		 * @return int Post ID, 0 when none.
		 */
		private static function fallback_menu() {
			$ck = 'nav-fallback';
			if ( ! array_key_exists( $ck, self::$memo ) ) {
				$query             = new WP_Query(
					array(
						'post_type'              => 'wp_navigation',
						'post_status'            => 'publish',
						'posts_per_page'         => 1,
						'order'                  => 'DESC',
						'orderby'                => 'date',
						'no_found_rows'          => true,
						'update_post_meta_cache' => false,
						'update_post_term_cache' => false,
						'fields'                 => 'ids',
					)
				);
				self::$memo[ $ck ] = $query->posts ? array( (int) $query->posts[0] ) : array( 0 );
			}
			return (int) self::$memo[ $ck ][0];
		}

		/**
		 * A navigation menu's items in a language, built as core builds them from
		 * its content (null: nothing translated, or not a published menu).
		 *
		 * @param int    $ref  `wp_navigation` post ID.
		 * @param string $lang Language code.
		 * @return array|null
		 */
		private static function nav_twin( $ref, $lang ) {
			$ck = 'nav:' . (int) $ref . ':' . $lang;
			if ( array_key_exists( $ck, self::$memo ) ) {
				return self::$memo[ $ck ];
			}
			self::$memo[ $ck ] = null;
			$post              = get_post( (int) $ref );
			if ( ! $post instanceof WP_Post || 'wp_navigation' !== $post->post_type || 'publish' !== $post->post_status ) {
				return null;
			}
			$content = self::apply_units( (int) $post->ID, (string) $post->post_content, $lang );
			if ( null === $content ) {
				return null;
			}
			// The steps core runs on the menu's content (get_inner_blocks_from_navigation_post()).
			$blocks = parse_blocks( $content );
			if ( function_exists( 'block_core_navigation_filter_out_empty_blocks' ) ) {
				$blocks = block_core_navigation_filter_out_empty_blocks( $blocks );
			}
			if ( function_exists( 'apply_block_hooks_to_content_from_post_object' ) ) {
				$blocks = parse_blocks( apply_block_hooks_to_content_from_post_object( serialize_blocks( $blocks ), $post ) );
			}
			self::$memo[ $ck ] = array_values( $blocks );
			return self::$memo[ $ck ];
		}

		/**
		 * Copy the label and title of each twin onto the navigation item at the
		 * same position, when both are the same block; then their inner items.
		 *
		 * @param WP_Block_List|array $blocks Inner blocks (WP_Block instances).
		 * @param array               $twin   Translated parsed blocks.
		 * @return void
		 */
		private static function labels( $blocks, array $twin ) {
			if ( count( $blocks ) !== count( $twin ) ) {
				return; // Not the same items (a filter changed them): titles only (Uich_L10n_Overlay_Links).
			}
			$i = 0;
			foreach ( $blocks as $block ) {
				$pair = isset( $twin[ $i ] ) && is_array( $twin[ $i ] ) ? $twin[ $i ] : array();
				++$i;
				if ( ! $block instanceof WP_Block || ( isset( $pair['blockName'] ) ? $pair['blockName'] : null ) !== $block->name ) {
					continue;
				}
				if ( in_array( $block->name, array( 'core/navigation-link', 'core/navigation-submenu' ), true ) ) {
					foreach ( array( 'label', 'title' ) as $attr ) {
						if ( isset( $pair['attrs'][ $attr ], $block->attributes[ $attr ] ) && is_string( $pair['attrs'][ $attr ] ) ) {
							$block->attributes[ $attr ]            = $pair['attrs'][ $attr ];
							$block->parsed_block['attrs'][ $attr ] = $pair['attrs'][ $attr ];
						}
					}
				}
				if ( count( $block->inner_blocks ) && ! empty( $pair['innerBlocks'] ) ) {
					self::labels( $block->inner_blocks, array_values( $pair['innerBlocks'] ) );
				}
			}
		}

		/**
		 * A pattern's inner blocks in a language, built as core builds them from
		 * its content (null: nothing translated, or not a pattern).
		 *
		 * @param int    $ref  Pattern post ID.
		 * @param string $lang Language code.
		 * @return array|null
		 */
		public static function translated( $ref, $lang ) {
			$ck = (int) $ref . ':' . $lang;
			if ( array_key_exists( $ck, self::$memo ) ) {
				return self::$memo[ $ck ];
			}
			self::$memo[ $ck ] = null;
			$post              = get_post( (int) $ref );
			if ( ! $post instanceof WP_Post || 'wp_block' !== $post->post_type ) {
				return null;
			}
			$content = self::apply_units( (int) $post->ID, (string) $post->post_content, (string) $lang );
			if ( null === $content ) {
				return null;
			}
			// The steps render_block_core_block() runs before parsing.
			global $wp_embed;
			if ( $wp_embed instanceof WP_Embed ) {
				$content = $wp_embed->run_shortcode( $content );
				$content = $wp_embed->autoembed( $content );
			}
			if ( function_exists( 'apply_block_hooks_to_content_from_post_object' ) ) {
				$content = apply_block_hooks_to_content_from_post_object( $content, $post );
			}
			self::$memo[ $ck ] = parse_blocks( $content );
			return self::$memo[ $ck ];
		}

		/**
		 * Stored block content with a post's block units (blk:, ba:) in a
		 * language applied (null: none, or nothing changed).
		 *
		 * @param int    $id      Post ID.
		 * @param string $content Stored block content.
		 * @param string $lang    Language code.
		 * @return string|null
		 */
		private static function apply_units( $id, $content, $lang ) {
			if ( '' === $content || ! class_exists( 'Uich_L10n_Block_Units' ) ) {
				return null;
			}
			$units = array();
			foreach ( Uich_L10n_Units::values( 'post', (int) $id, (string) $lang ) as $key => $value ) {
				if ( 0 === strpos( (string) $key, 't:' ) ) {
					$units[ (string) $key ] = (string) $value;
				}
			}
			if ( ! $units ) {
				return null;
			}
			// Texts by their words: in the stored blocks, then in what they render.
			$out = Uich_L10n_Block_Units::apply( $content, $units );
			if ( class_exists( 'Uich_L10n_Block_Attr_Units' ) ) {
				$out = Uich_L10n_Block_Attr_Units::apply( $out, $units );
			}
			if ( class_exists( 'Uich_L10n_Native_Html' ) ) {
				$out = Uich_L10n_Native_Html::apply( $out, $units );
			}
			return $out === $content ? null : $out;
		}

		/**
		 * `uichemy/l10n/units_changed`: forget a pattern's, part's or menu's
		 * translated blocks.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @param string $lang Language code, '' for all.
		 * @return void
		 */
		public static function units_changed( $type, $id = 0, $lang = '' ) {
			if ( 'post' !== $type ) {
				return;
			}
			foreach ( array_keys( self::$memo ) as $ck ) {
				$bare = preg_replace( '/^(?:part|nav):/', '', $ck ); // "ID:lang".
				if ( 0 === strpos( $bare, (int) $id . ':' ) && ( '' === (string) $lang || $bare === (int) $id . ':' . $lang ) ) {
					unset( self::$memo[ $ck ] );
				}
			}
			unset( self::$memo['nav-fallback'] );
		}

		/**
		 * Test seam: forget the request memo and the render stacks.
		 *
		 * @return void
		 */
		public static function reset() {
			self::$memo    = array();
			self::$parts   = array();
			self::$navs    = array();
			self::$opening = -1;
		}
	}
}
