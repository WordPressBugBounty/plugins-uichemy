<?php
/**
 * UiChemy Multilingual: text kept in block attributes.
 *
 * Blocks that render from their attributes (Nexter Blocks, `tpgb/*`) keep
 * little or no text in their markup, so Uich_L10n_Block_Units never sees it.
 * Only an allow-list of attributes is read (FIELDS, filter
 * `uichemy/l10n/block_attr_fields`: the same blocks keep fonts, icons, links
 * and colours in attributes too), and only in blocks with a `block_id` used
 * once in the post:
 *
 *     ba:{block_id}:{attribute}:{n}[@attr]           an attribute
 *     ba:{block_id}:{list}.{item}.{field}:{n}[@attr]  a field of a list item ({item}: its `_key`, else its position)
 *     ba:{block_id}:html:{n}[@attr]                   text only in the block's own saved markup
 *
 * Each value is read like block HTML (Uich_L10n_Section_Units, n = the unit's
 * index in it, tags bare). Some of these blocks print their saved markup, so
 * a markup unit holding the same text as an attribute unit gets that
 * attribute's translation and no unit of its own; text found only in the
 * markup (an attribute sourced from it, or left at its default) has `html`
 * units; markup text without a letter (a price, a number) is never a unit. Markup unit indexes count every unit of the block's own markup, so
 * they do not move when an attribute changes.
 *
 * Core blocks that keep text in attributes or in markup no other reader sees
 * (CORE: the search block's label, placeholder and button, the post excerpt's
 * "more" text, verse text, the media-and-text image alt, navigation item
 * labels and titles)
 * have no `block_id`: each is named `core-{name}-{n}`, n counting the blocks of
 * that name in document order (`ba:core-search-0:label:0`). A verse is read as
 * a `<div>` (its `<pre>` is code to the key rules) and written back as `<pre>`.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Block_Attr_Units' ) ) {

	/**
	 * Block attribute units: read and apply.
	 */
	class Uich_L10n_Block_Attr_Units {

		/**
		 * Text attributes of Nexter Blocks (free and Pro): block name => paths;
		 * `list.*.field` is a field of every item of a list.
		 */
		const FIELDS = array(
			'tpgb/tp-heading-title'           => array( 'Title', 'subTitle', 'extraTitle' ),
			'tpgb/tp-heading'                 => array( 'title', 'exTitle' ),
			'tpgb/tp-infobox'                 => array( 'Title', 'Description', 'btnText', 'pinText', 'iboxcarousel.*.Title', 'iboxcarousel.*.Description', 'iboxcarousel.*.btnText', 'iboxcarousel.*.pinText' ),
			'tpgb/tp-pro-paragraph'           => array( 'title', 'content' ),
			'tpgb/tp-button'                  => array( 'btnText', 'hoverText', 'ariaLabel' ),
			'tpgb/tp-pricing-list'            => array( 'title', 'description' ),
			'tpgb/tp-number-counter'          => array( 'title' ),
			'tpgb/tp-stylist-list'            => array( 'readMoreText', 'readLessText', 'listsRepeater.*.description', 'listsRepeater.*.tooltipText' ),
			'tpgb/tp-flipbox'                 => array( 'title', 'description', 'btnText', 'flipcarousel.*.title', 'flipcarousel.*.description', 'flipcarousel.*.btnText' ),
			'tpgb/tp-accordion'               => array( 'accordianList.*.title', 'accordianList.*.desc' ),
			'tpgb/tp-accordion-inner'         => array( 'title' ),
			'tpgb/tp-tab-item'                => array( 'tabinTitle' ),
			'tpgb/tp-tabs-tours'              => array( 'tablistRepeater.*.tabTitle', 'tablistRepeater.*.tabDescription' ),
			'tpgb/tp-testimonials'            => array( 'redmorTxt', 'redlesTxt', 'ItemRepeater.*.testiTitle', 'ItemRepeater.*.designation', 'ItemRepeater.*.content', 'ItemRepeater.*.authorTitle' ),
			'tpgb/tp-messagebox'              => array( 'Title', 'descText' ),
			'tpgb/tp-blockquote'              => array( 'content', 'authorName' ),
			'tpgb/tp-pricing-table'           => array( 'title', 'subTitle', 'preText', 'postText', 'prevPreText', 'prevPostText', 'wyContent', 'ctaText', 'readMoreText', 'readLessText', 'stylishList.*.listDesc', 'stylishList.*.tooltipText' ),
			'tpgb/tp-progress-bar'            => array( 'Title', 'subTitle' ),
			'tpgb/tp-countdown'               => array( 'expiryMsg', 'daysText', 'hoursText', 'minutesText', 'secondsText' ),
			'tpgb/tp-team-listing'            => array( 'TeamMemberR.*.TDesig' ),
			'tpgb/tp-switcher'                => array( 'title1', 'title2', 'desc1', 'desc2' ),
			'tpgb/tp-interactive-circle-info' => array( 'intCircle.*.iconTitle', 'intCircle.*.conTitle', 'intCircle.*.conDesc', 'intCircle.*.btnText' ),
			'tpgb/tp-progress-tracker'        => array( 'pinPointRep.*.Title' ),
			'tpgb/tp-post-listing'            => array( 'loadbtnText' ),
			'tpgb/tp-adv-typo'                => array( 'typoText', 'textListing.*.lText' ),
			'tpgb/tp-animated-service-boxes'  => array( 'serviceBox.*.title', 'serviceBox.*.subTitle', 'serviceBox.*.description', 'serviceBox.*.contentList', 'serviceBox.*.btnText' ),
			'tpgb/tp-process-steps'           => array( 'processSteps.*.title', 'processSteps.*.desc' ),
			'tpgb/tp-timeline'                => array( 'RContent.*.RcTitle', 'RContent.*.Rdes' ),
			'tpgb/tp-heading-animation'       => array( 'animText.*.singleText' ),
			'tpgb/tp-media-listing'           => array( 'ImgRepeater.*.Rtitle', 'ImgRepeater.*.RCaption' ),
			'tpgb/tp-mobile-menu'             => array( 'tglText', 'menu1Item.*.textVal', 'menu2Item.*.textVal' ),
			'tpgb/tp-scroll-navigation'       => array( 'menuList.*.navTxt' ),
			'tpgb/tp-preloader'               => array( 'preLoader.*.textCntnt' ),
			'tpgb/tp-hotspot'                 => array( 'pinlistRepeater.*.pinText', 'pinlistRepeater.*.tooltipText', 'pinlistRepeater.*.ariaLabel' ),
			'tpgb/tp-cta-banner'              => array( 'Title', 'subTitle', 'desc' ),
			'tpgb/tp-advanced-buttons'        => array( 'btnText', 'extraText', 'ariaLabel' ),
			'tpgb/tp-expand'                  => array( 'title', 'expandText', 'collapseText', 'extraButtonText', 'ariaLabel' ),
			'tpgb/tp-breadcrumbs'             => array( 'homeTitle' ),
			'tpgb/tp-coupon-code'             => array( 'copyBtnText', 'afterCopyText', 'visitBtnText', 'linkMaskText', 'popupTitle', 'popupDesc', 'backTitle', 'backDesc' ),
			'tpgb/tp-timeline-inner'          => array( 'RTitle', 'RcTitle', 'description', 'RBtnText' ),
			'tpgb/tp-data-table'              => array( 'SearchLabel' ),
			'tpgb/tp-button-core'             => array( 'btxt', 'exbtxt' ),
			'tpgb/tp-image'                   => array( 'ctmCap' ),
		);

		/**
		 * Core blocks read by position (no `block_id`): block name => attribute
		 * paths. Defaults that are not stored in the block comment are WordPress's
		 * own strings, translated by the language pack.
		 */
		const CORE = array(
			'core/search'                    => array( 'label', 'placeholder', 'buttonText' ),
			'core/post-excerpt'              => array( 'moreText' ),
			'core/read-more'                 => array( 'content' ),
			'core/query-pagination-next'     => array( 'label' ),
			'core/query-pagination-previous' => array( 'label' ),
			'core/post-navigation-link'      => array( 'label' ),
			'core/navigation-link'           => array( 'label', 'title' ),
			'core/navigation-submenu'        => array( 'label', 'title' ),
			'core/verse'                     => array(),
			'core/media-text'                => array(),
		);

		/**
		 * Core blocks whose own markup is read (text or image alt no other reader sees).
		 */
		const CORE_MARKUP = array(
			'core/verse'      => true,
			'core/media-text' => true,
		);

		/**
		 * Prefix of the name of a core block read by position.
		 */
		const CORE_ID = 'core-';

		/**
		 * Block id.
		 */
		const ID = '/^[A-Za-z0-9_-]{1,40}$/';

		/**
		 * Path of the units of a block's own saved markup.
		 */
		const MARKUP = 'html';

		/**
		 * Longest attribute value read (bytes).
		 */
		const MAX = 20000;

		/**
		 * Wrapper an attribute value is read in (a bare text value has no element).
		 */
		const OPEN  = '<div>';
		const CLOSE = '</div>';

		/**
		 * The allow-list, after the filter.
		 *
		 * @return array block name => paths
		 */
		/**
		 * Attribute names that are not words even with `role: content`: addresses, ids,
		 * link targets, types, dates, icons and formulas (camelCase names too: linkTarget).
		 */
		const ROLE_SKIP_ATTR = '/(url|href|id|ids|link|rel|target|src|anchor|class|classname|slug|key|type|mime|ref|datetime|date|icon|latex|level|ordered)$/i';

		/**
		 * Text a block no list names keeps in its attributes (stored in its comment, not its
		 * markup), by its own registered type: string or rich-text attributes with
		 * `role: content` and no source. The block is named by its block key
		 * (Uich_L10n_Block_Keys), so it needs no `block_id`. Filter:
		 * `uichemy/l10n/block_auto_attrs`.
		 *
		 * @param string $name Block name.
		 * @return string[] Attribute names.
		 */
		public static function auto_paths( $name ) {
			static $memo = array();
			if ( isset( $memo[ $name ] ) ) {
				return $memo[ $name ];
			}
			$out    = array();
			$listed = self::fields();
			if ( '' !== (string) $name && ! isset( $listed[ $name ] ) && ! in_array( $name, Uich_L10n_Block_Units::ROLE_SKIP, true ) && class_exists( 'WP_Block_Type_Registry' ) ) {
				$type = WP_Block_Type_Registry::get_instance()->get_registered( $name );
				foreach ( $type && is_array( $type->attributes ) ? $type->attributes : array() as $attr_name => $attr ) {
					$role = isset( $attr['role'] ) ? $attr['role'] : ( isset( $attr['__experimentalRole'] ) ? $attr['__experimentalRole'] : '' );
					if ( 'content' !== $role || ! empty( $attr['source'] ) || ! isset( $attr['type'] ) || ! in_array( $attr['type'], array( 'string', 'rich-text' ), true ) ) {
						continue;
					}
					if ( is_string( $attr_name ) && preg_match( '/^[A-Za-z][A-Za-z0-9_-]{0,63}$/', $attr_name ) && ! preg_match( self::ROLE_SKIP_ATTR, $attr_name ) ) {
						$out[] = $attr_name;
					}
				}
			}
			/**
			 * Filters the attributes of a block read for text by their role.
			 *
			 * @param string[] $out  Attribute names.
			 * @param string   $name Block name.
			 */
			$out           = apply_filters( 'uichemy/l10n/block_auto_attrs', $out, (string) $name );
			$memo[ $name ] = is_array( $out ) ? array_values( array_filter( $out, 'is_string' ) ) : array();
			return $memo[ $name ];
		}

		/**
		 * The attribute paths read for a block: its list entry, else its role (auto_paths()).
		 *
		 * @param string $name   Block name.
		 * @param array  $fields fields().
		 * @return string[]
		 */
		private static function paths_of( $name, array $fields ) {
			return isset( $fields[ $name ] ) ? (array) $fields[ $name ] : self::auto_paths( $name );
		}

		public static function fields() {
			/**
			 * Block attributes that hold text to translate: block name => list of
			 * attribute paths (`list.*.field` for list items). The block needs a
			 * `block_id` attribute used once in the post.
			 *
			 * @param array $fields Fields.
			 */
			$fields = apply_filters( 'uichemy/l10n/block_attr_fields', self::FIELDS );
			return array_merge( self::CORE, is_array( $fields ) ? $fields : self::FIELDS );
		}

		/**
		 * Units of post content: key => canonical value.
		 *
		 * @param string $content post_content.
		 * @return array<string,string>
		 */
		public static function units( $content ) {
			return Uich_L10n_Unit_Key::by_words( self::units_at( $content ) ); // Stored by their words.
		}

		/**
		 * Units by place: `ba:{block}:{path}:{n}` => canonical value.
		 *
		 * @param string $content post_content.
		 * @return array<string,string>
		 */
		public static function units_at( $content ) {
			$out    = array();
			$fields = self::fields();
			if ( ! self::applies( (string) $content, $fields ) ) {
				return $out;
			}
			$blocks = parse_blocks( (string) $content );
			$ids    = array();
			self::count_ids( $blocks, $fields, $ids );
			self::walk(
				$blocks,
				$fields,
				$ids,
				function ( array $block, $id, array $paths ) use ( &$out ) {
					$in_attrs = array();
					$name     = (string) $block['blockName'];
					foreach ( self::attr_values( $block['attrs'], $paths ) as $path => $found ) {
						$parsed = Uich_L10n_Section_Units::read( self::OPEN . $found['value'] . self::CLOSE );
						foreach ( $parsed['units'] as $i => $unit ) {
							foreach ( Uich_L10n_Section_Units::unit_values( $unit ) as $attr => $text ) {
								$key = Uich_L10n_Unit_Key::block_attr( $id, $path, $i, (string) $attr );
								if ( '' !== $key ) {
									$out[ $key ]                         = $text;
									$in_attrs[ (string) $attr ][ $text ] = true;
								}
							}
						}
					}
					$i = 0;
					foreach ( self::markup( $block ) as $piece ) {
						$parsed = Uich_L10n_Section_Units::read( self::readable( $piece, $name ) );
						foreach ( $parsed['units'] as $unit ) {
							foreach ( Uich_L10n_Section_Units::unit_values( $unit ) as $attr => $text ) {
								if ( isset( $in_attrs[ (string) $attr ][ $text ] ) || ! self::has_letter( $text ) ) {
									continue; // The same text as an attribute (it gets that translation), or a price or number.
								}
								$key = Uich_L10n_Unit_Key::block_attr( $id, self::MARKUP, $i, (string) $attr );
								if ( '' !== $key ) {
									$out[ $key ] = $text;
								}
							}
							++$i;
						}
					}
					return null;
				}
			);
			return $out;
		}

		/**
		 * Write translations into post content: the attributes of each block
		 * (its delimiter comment) and its own saved markup. Only those bytes
		 * change: the comment's JSON is decoded with its objects kept (`{}`
		 * stays `{}`) and re-encoded as the block editor encodes it, and each
		 * markup piece is replaced where it stands. Every other block, and the
		 * content around them, stays byte for byte.
		 *
		 * @param string               $content post_content.
		 * @param array<string,string> $values  key => value (only ba:* keys are read).
		 * @return string
		 */
		public static function apply( $content, array $values ) {
			if ( ! $values ) {
				return (string) $content;
			}
			$plan = Uich_L10n_Unit_Key::to_places( self::units_at( (string) $content ), $values, array( 'ba' ) );
			return $plan ? self::apply_at( (string) $content, $plan ) : (string) $content;
		}

		/**
		 * Write translations given by place (`ba:` keys) into post content.
		 *
		 * @param string               $content post_content.
		 * @param array<string,string> $values  key => value (only ba:* keys are read).
		 * @return string
		 */
		public static function apply_at( $content, array $values ) {
			$content = (string) $content;
			$wanted  = array();
			foreach ( $values as $key => $value ) {
				$parsed = Uich_L10n_Unit_Key::parse( (string) $key );
				if ( $parsed && 'ba' === $parsed['kind'] ) {
					$wanted[ $parsed['uid'] ][ $parsed['name'] ][ $parsed['n'] ][ $parsed['attr'] ] = (string) $value;
				}
			}
			$fields = self::fields();
			if ( ! $wanted || ! function_exists( 'parse_blocks' ) || ! function_exists( 'serialize_block_attributes' ) || ! self::applies( $content, $fields ) ) {
				return $content;
			}
			$blocks = parse_blocks( $content );
			$ids    = array();
			$edits  = array();
			self::count_ids( $blocks, $fields, $ids );
			self::walk(
				$blocks,
				$fields,
				$ids,
				function ( array $block, $id, array $paths ) use ( $wanted, &$edits ) {
					if ( ! isset( $wanted[ $id ] ) ) {
						return null;
					}
					$mine = $wanted[ $id ];
					$same = array(); // attr => source text => translation, for the markup.
					$edit = array(
						'name'   => (string) $block['blockName'],
						'set'    => array(),
						'pieces' => array(),
					);
					foreach ( self::attr_values( $block['attrs'], $paths ) as $path => $found ) {
						if ( ! isset( $mine[ $path ] ) ) {
							continue;
						}
						$html   = self::OPEN . $found['value'] . self::CLOSE;
						$parsed = Uich_L10n_Section_Units::read( $html );
						$plan   = array();
						foreach ( $parsed['units'] as $i => $unit ) {
							if ( ! isset( $mine[ $path ][ $i ] ) ) {
								continue;
							}
							$plan[ $unit['ord'] ] = $mine[ $path ][ $i ];
							foreach ( Uich_L10n_Section_Units::unit_values( $unit ) as $attr => $text ) {
								if ( isset( $mine[ $path ][ $i ][ $attr ] ) ) {
									$same[ (string) $attr ][ $text ] = $mine[ $path ][ $i ][ $attr ];
								}
							}
						}
						$next = self::unwrap( Uich_L10n_Section_Units::write( $html, $parsed, $plan ) );
						$next = null === $next ? null : Uich_L10n_Elementor_Data::like_source( $next, $found['value'] );
						if ( null !== $next && $next !== $found['value'] ) {
							$edit['set'][] = array( $found['parts'], $next );
						}
					}
					$i = 0;
					foreach ( self::markup( $block ) as $piece ) {
						$html   = self::readable( $piece, (string) $block['blockName'] );
						$parsed = Uich_L10n_Section_Units::read( $html );
						$plan   = array();
						foreach ( $parsed['units'] as $unit ) {
							$set = array();
							foreach ( Uich_L10n_Section_Units::unit_values( $unit ) as $attr => $text ) {
								if ( isset( $mine[ self::MARKUP ][ $i ][ $attr ] ) && self::has_letter( $text ) ) {
									$set[ $attr ] = $mine[ self::MARKUP ][ $i ][ $attr ];
								} elseif ( isset( $same[ (string) $attr ][ $text ] ) ) {
									$set[ $attr ] = $same[ (string) $attr ][ $text ];
								}
							}
							if ( $set ) {
								$plan[ $unit['ord'] ] = $set;
							}
							++$i;
						}
						$next             = $plan ? self::restore( Uich_L10n_Section_Units::write( $html, $parsed, $plan ), $piece, $html ) : $piece;
						$edit['pieces'][] = array( $piece, $next );
					}
					if ( $edit['set'] || array_filter(
						$edit['pieces'],
						function ( $pair ) {
							return $pair[0] !== $pair[1];
						}
					) ) {
						$edits[ $id ] = $edit;
					}
					return null;
				}
			);
			foreach ( $edits as $id => $edit ) {
				$content = self::splice( $content, (string) $id, $edit );
			}
			return $content;
		}

		/**
		 * Write one block's changes into content: its comment's attributes, then
		 * its markup pieces, in order, after the comment. A block that cannot be
		 * found again is left as it is.
		 *
		 * @param string $content Content.
		 * @param string $id      Block id.
		 * @param array  $edit    { name, set: [ [ parts, value ] ], pieces: [ [ old, new ] ] }.
		 * @return string
		 */
		private static function splice( $content, $id, array $edit ) {
			$name = 0 === strpos( $edit['name'], 'core/' ) ? substr( $edit['name'], 5 ) : $edit['name'];
			$core = self::core_position( $id, $edit['name'] );
			// The editor escapes "--", "<" and ">" in the JSON, so "-->" ends the comment. A core
			// block read by position may have no attributes at all.
			$pattern = null === $core ? '#<!--\s+wp:' . preg_quote( $name, '#' ) . '\s+(\{.*?\})\s+(/)?-->#s' : '#<!--\s+wp:' . preg_quote( $name, '#' ) . '(?:\s+(\{.*?\}))?\s+(/)?-->#s';
			if ( ! preg_match_all( $pattern, $content, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
				return $content;
			}
			foreach ( $all as $nth => $m ) {
				if ( null !== $core ) {
					if ( $nth !== $core ) {
						continue;
					}
					$attrs = isset( $m[1] ) && -1 !== $m[1][1] ? json_decode( $m[1][0] ) : null;
					if ( $edit['set'] && ! is_object( $attrs ) ) {
						return $content;
					}
				} else {
					$attrs = json_decode( $m[1][0] );
					$own   = is_object( $attrs ) && isset( $attrs->block_id ) && $id === $attrs->block_id;
					if ( ! $own ) {
						continue;
					}
				}
				// Markup first: it comes after the comment, so the comment's offset still holds.
				$cursor = $m[0][1] + strlen( $m[0][0] );
				$body   = $content;
				foreach ( $edit['pieces'] as $pair ) {
					$at = strpos( $body, $pair[0], $cursor );
					if ( false === $at ) {
						return $content; // Not where the parser saw it: change nothing.
					}
					$body   = substr_replace( $body, $pair[1], $at, strlen( $pair[0] ) );
					$cursor = $at + strlen( $pair[1] );
				}
				if ( $edit['set'] ) {
					foreach ( $edit['set'] as $set ) {
						self::set_in( $attrs, $set[0], $set[1] );
					}
					$json = serialize_block_attributes( $attrs );
					$body = substr_replace( $body, $json, $m[1][1], strlen( $m[1][0] ) );
				}
				return $body;
			}
			return $content;
		}

		/**
		 * Set a string in decoded attributes (objects and lists) at a path of
		 * keys and list indexes; only an existing string is replaced.
		 *
		 * @param mixed  $node  Attributes (by reference).
		 * @param array  $parts Path.
		 * @param string $value Value.
		 * @return bool
		 */
		private static function set_in( &$node, array $parts, $value ) {
			$part = array_shift( $parts );
			if ( is_object( $node ) && is_string( $part ) && property_exists( $node, $part ) ) {
				if ( ! $parts ) {
					if ( ! is_string( $node->$part ) ) {
						return false;
					}
					$node->$part = (string) $value;
					return true;
				}
				return self::set_in( $node->$part, $parts, $value );
			}
			if ( is_array( $node ) && is_int( $part ) && array_key_exists( $part, $node ) && $parts ) {
				return self::set_in( $node[ $part ], $parts, $value );
			}
			return false;
		}

		/**
		 * Whether content may hold a listed block (cheap).
		 *
		 * @param string $content Content.
		 * @param array  $fields  fields().
		 * @return bool
		 */
		private static function applies( $content, array $fields ) {
			if ( false === strpos( $content, '<!-- wp:' ) ) {
				return false;
			}
			foreach ( array_keys( $fields ) as $name ) {
				if ( false !== strpos( $content, '<!-- wp:' . ( 0 === strpos( (string) $name, 'core/' ) ? substr( (string) $name, 5 ) : (string) $name ) . ' ' ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Count the block ids of listed blocks.
		 *
		 * @param array $blocks Parsed blocks.
		 * @param array $fields fields().
		 * @param array $ids    id => count (by reference).
		 * @param array $seq    Core blocks seen so far: name => count (by reference).
		 * @return void
		 */
		private static function count_ids( array $blocks, array $fields, array &$ids, &$seq = null ) {
			if ( null === $seq ) {
				$seq = array();
			}
			foreach ( $blocks as $block ) {
				if ( ! is_array( $block ) ) {
					continue;
				}
				$id = self::id_of( $block, $fields, $seq );
				if ( '' !== $id ) {
					$ids[ $id ] = isset( $ids[ $id ] ) ? $ids[ $id ] + 1 : 1;
				}
				if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
					self::count_ids( $block['innerBlocks'], $fields, $ids, $seq );
				}
			}
		}

		/**
		 * A listed block's id, '' when it is not listed or has no valid id.
		 *
		 * @param array $block  Parsed block.
		 * @param array $fields fields().
		 * @param array $seq    Core blocks seen so far: name => count (by reference).
		 * @return string
		 */
		private static function id_of( array $block, array $fields, array &$seq ) {
			$name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
			if ( '' !== $name && isset( self::CORE[ $name ], $fields[ $name ] ) ) {
				$n            = isset( $seq[ $name ] ) ? $seq[ $name ] : 0;
				$seq[ $name ] = $n + 1;
				return self::CORE_ID . substr( $name, 5 ) . '-' . $n;
			}
			if ( '' === $name || ! isset( $fields[ $name ] ) || ! isset( $block['attrs']['block_id'] ) || ! is_string( $block['attrs']['block_id'] ) ) {
				return '';
			}
			return preg_match( self::ID, $block['attrs']['block_id'] ) ? $block['attrs']['block_id'] : '';
		}

		/**
		 * Walk blocks in document order, calling $visit on every listed block
		 * whose id is used once. An array returned by $visit replaces the block.
		 *
		 * @param array    $blocks Parsed blocks.
		 * @param array    $fields fields().
		 * @param array    $ids    id => count.
		 * @param callable $visit  function( block, id, paths ): array|null.
		 * @param array    $seq    Core blocks seen so far: name => count (by reference).
		 * @return array Blocks.
		 */
		private static function walk( array $blocks, array $fields, array $ids, $visit, &$seq = null ) {
			if ( null === $seq ) {
				$seq = array();
			}
			foreach ( $blocks as $b => $block ) {
				if ( ! is_array( $block ) ) {
					continue;
				}
				$id = self::id_of( $block, $fields, $seq );
				if ( '' !== $id && 1 === $ids[ $id ] ) {
					$next = $visit( $block, $id, self::paths_of( (string) $block['blockName'], $fields ) );
					if ( is_array( $next ) ) {
						$block        = $next;
						$blocks[ $b ] = $next;
					}
				}
				if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
					$inner = self::walk( $block['innerBlocks'], $fields, $ids, $visit, $seq );
					if ( $inner !== $block['innerBlocks'] ) {
						$blocks[ $b ]['innerBlocks'] = $inner;
					}
				}
			}
			return $blocks;
		}

		/**
		 * Text values at the allow-listed paths: path => { value, parts }. A
		 * list item is named by its `_key` when the list's keys are unique and
		 * hold a letter (stable when items move), else by its position.
		 *
		 * @param array    $attrs Block attributes.
		 * @param string[] $paths Paths (`list.*.field`).
		 * @return array<string,array>
		 */
		private static function attr_values( array $attrs, array $paths ) {
			$out = array();
			foreach ( $paths as $path ) {
				$parts = explode( '.', (string) $path );
				if ( 3 === count( $parts ) && '*' === $parts[1] ) {
					if ( ! isset( $attrs[ $parts[0] ] ) || ! is_array( $attrs[ $parts[0] ] ) ) {
						continue;
					}
					$list = $attrs[ $parts[0] ];
					$keys = array();
					foreach ( $list as $item ) {
						$keys[] = is_array( $item ) && isset( $item['_key'] ) && is_string( $item['_key'] ) && preg_match( self::ID, $item['_key'] ) && preg_match( '/[A-Za-z]/', $item['_key'] ) ? $item['_key'] : '';
					}
					$by_key = ! in_array( '', $keys, true ) && count( array_unique( $keys ) ) === count( $keys );
					$n      = 0;
					foreach ( $list as $index => $item ) {
						$name = $by_key ? $keys[ $n ] : (string) $index;
						++$n;
						if ( is_int( $index ) && is_array( $item ) && isset( $item[ $parts[2] ] ) && self::is_text( $item[ $parts[2] ] ) ) {
							$out[ $parts[0] . '.' . $name . '.' . $parts[2] ] = array(
								'value' => $item[ $parts[2] ],
								'parts' => array( $parts[0], $index, $parts[2] ),
							);
						}
					}
				} elseif ( 1 === count( $parts ) && isset( $attrs[ $parts[0] ] ) && self::is_text( $attrs[ $parts[0] ] ) ) {
					$out[ $parts[0] ] = array(
						'value' => $attrs[ $parts[0] ],
						'parts' => array( $parts[0] ),
					);
				}
			}
			return $out;
		}

		/**
		 * Whether a unit value holds a letter (a price or a number does not).
		 *
		 * @param string $text Unit value.
		 * @return bool
		 */
		private static function has_letter( $text ) {
			return 1 === preg_match( '/\p{L}/u', html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		}

		/**
		 * Whether an attribute value is text to translate (letters; not a link).
		 *
		 * @param mixed $value Value.
		 * @return bool
		 */
		private static function is_text( $value ) {
			if ( ! is_string( $value ) || strlen( $value ) > self::MAX ) {
				return false;
			}
			$plain = trim( html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			return 1 === preg_match( '/\p{L}/u', $plain ) && ! preg_match( '#^(https?:|mailto:|tel:|//)#i', $plain );
		}

		/**
		 * The HTML pieces of a block's own saved markup (not its inner blocks').
		 *
		 * @param array $block Parsed block.
		 * @return string[]
		 */
		private static function markup( array $block ) {
			$out  = array();
			$name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
			if ( isset( self::CORE[ $name ] ) && ! isset( self::CORE_MARKUP[ $name ] ) ) {
				return $out; // Its markup is read by Uich_L10n_Block_Units, or it has none.
			}
			if ( '' !== $name && ! isset( self::fields()[ $name ] ) ) {
				return $out; // A block read by its role: Uich_L10n_Block_Units reads its markup.
			}
			foreach ( isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ? $block['innerContent'] : array() as $piece ) {
				if ( is_string( $piece ) && '' !== trim( $piece ) ) {
					$out[] = $piece;
				}
			}
			return $out;
		}

		/**
		 * The position of a core block read by position (its n), null for a block_id.
		 *
		 * @param string $id   Block name in the key.
		 * @param string $name Block name.
		 * @return int|null
		 */
		private static function core_position( $id, $name ) {
			$prefix = self::CORE_ID . ( 0 === strpos( (string) $name, 'core/' ) ? substr( (string) $name, 5 ) : (string) $name ) . '-';
			if ( ! isset( self::CORE[ (string) $name ] ) || 0 !== strpos( (string) $id, $prefix ) || ! ctype_digit( substr( (string) $id, strlen( $prefix ) ) ) ) {
				return null;
			}
			return (int) substr( (string) $id, strlen( $prefix ) );
		}

		/**
		 * A markup piece as the unit reader reads it: a verse's `<pre>` as a `<div>`.
		 *
		 * @param string $piece Markup piece.
		 * @param string $name  Block name.
		 * @return string
		 */
		private static function readable( $piece, $name ) {
			if ( 'core/verse' !== $name || ! preg_match( '#^\s*<pre\b#i', $piece ) || ! preg_match( '#</pre>\s*$#i', $piece ) ) {
				return $piece;
			}
			return (string) preg_replace( array( '#^(\s*)<pre\b#i', '#</pre>(\s*)$#i' ), array( '$1<div', '</div>$1' ), $piece );
		}

		/**
		 * A written piece back in its own form (readable() undone).
		 *
		 * @param string $html  Written HTML (readable form).
		 * @param string $piece The source piece.
		 * @param string $read  The readable form of the source piece.
		 * @return string
		 */
		private static function restore( $html, $piece, $read ) {
			if ( $read === $piece ) {
				return $html;
			}
			return (string) preg_replace( array( '#^(\s*)<div\b#i', '#</div>(\s*)$#i' ), array( '$1<pre', '</pre>$1' ), $html );
		}

		/**
		 * The value inside the wrapper, null when write() did not keep it.
		 *
		 * @param string $html Wrapped HTML.
		 * @return string|null
		 */
		private static function unwrap( $html ) {
			$len = strlen( $html ) - strlen( self::OPEN ) - strlen( self::CLOSE );
			if ( $len < 0 || 0 !== strpos( $html, self::OPEN ) || substr( $html, -strlen( self::CLOSE ) ) !== self::CLOSE ) {
				return null;
			}
			return substr( $html, strlen( self::OPEN ), $len );
		}
	}
}
