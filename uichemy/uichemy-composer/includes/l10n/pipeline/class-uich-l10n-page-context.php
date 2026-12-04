<?php
/**
 * UiChemy Multilingual: what the AI is told about the texts it translates.
 *
 * A text alone is easy to get wrong: "Book" is a verb on a button and a noun in a heading,
 * a page title is not a slug, an SEO title has a length. So every engine batch carries:
 *   - page(): the object the texts come from: its title, its kind (Page, Doctor, Bricks
 *     template…), its address and a line about it (its excerpt or description);
 *   - roles(): what each text is on that page: a heading (and its level), a button, a link,
 *     a list item, an image description, the page title, the URL slug, the SEO title (at
 *     most 60 characters)… read from the key and, for a Composer section, from the element
 *     that carries the text in the section's markup.
 * Uich_L10n_Engine_Core writes both into the prompt as data (never instructions).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Page_Context' ) ) {

	/**
	 * Page and text context for the translation engines.
	 */
	class Uich_L10n_Page_Context {

		/**
		 * Characters a title or the line about a page keeps.
		 */
		const TITLE_CHARS = 120;
		const ABOUT_CHARS = 240;

		/**
		 * The page a batch's texts come from: { title, kind, url, about } (empty values left out).
		 *
		 * @param string $type Object type: post | term | option | string.
		 * @param int    $id   Object ID.
		 * @return array<string,string>
		 */
		public static function page( $type, $id ) {
			$out = array();
			if ( 'post' === $type ) {
				$post = get_post( (int) $id );
				if ( ! $post instanceof WP_Post ) {
					return array();
				}
				$out['title'] = (string) $post->post_title;
				$out['kind']  = self::post_kind( $post );
				if ( 'publish' === $post->post_status && is_post_type_viewable( $post->post_type ) && 'nav_menu_item' !== $post->post_type ) {
					$out['url'] = (string) wp_make_link_relative( (string) get_permalink( $post ) );
				}
				$out['about'] = wp_strip_all_tags( (string) $post->post_excerpt );
			} elseif ( 'term' === $type ) {
				$term = get_term( (int) $id );
				if ( ! $term instanceof WP_Term ) {
					return array();
				}
				$tax          = get_taxonomy( $term->taxonomy );
				$out['title'] = (string) $term->name;
				$out['kind']  = $tax ? (string) $tax->labels->singular_name : (string) $term->taxonomy;
				$link         = get_term_link( $term );
				$out['url']   = is_wp_error( $link ) ? '' : (string) wp_make_link_relative( (string) $link );
				$out['about'] = wp_strip_all_tags( (string) $term->description );
			} elseif ( 'option' === $type ) {
				$out['kind'] = 'Site texts (site title, tagline, labels shared by every page)';
			} elseif ( 'string' === $type ) {
				$out['kind'] = 'Theme and plugin texts (short interface labels)';
			}
			$out['title'] = isset( $out['title'] ) ? self::short( $out['title'], self::TITLE_CHARS ) : '';
			$out['about'] = isset( $out['about'] ) ? self::short( $out['about'], self::ABOUT_CHARS ) : '';
			return array_filter( $out, 'strlen' );
		}

		/**
		 * What each text is on its page: key => { r: role, max?: characters }.
		 *
		 * @param string   $type Object type.
		 * @param int      $id   Object ID.
		 * @param string[] $keys Unit keys.
		 * @return array<string,array>
		 */
		public static function roles( $type, $id, array $keys ) {
			$out      = array();
			$sections = null; // uid => DOMXPath, read once when a section text is met.
			$post     = 'post' === $type ? get_post( (int) $id ) : null;
			foreach ( $keys as $key ) {
				$key    = (string) $key;
				$parsed = class_exists( 'Uich_L10n_Unit_Key' ) ? Uich_L10n_Unit_Key::parse( $key ) : null;
				if ( ! $parsed ) {
					continue;
				}
				$role = null;
				if ( '' !== (string) $parsed['attr'] ) {
					$role = self::attr_role( (string) $parsed['attr'] );
				} elseif ( 't' === $parsed['kind'] ) {
					if ( null === $sections ) {
						$sections = self::sections( $type, (int) $id );
					}
					$role = self::section_role( $sections, (string) $parsed['key'] );
				} else {
					$role = self::key_role( $key, $parsed, $post, $type );
				}
				if ( $role ) {
					$out[ $key ] = $role;
				}
			}
			return $out;
		}

		/**
		 * A post's kind in words.
		 *
		 * @param WP_Post $post Post.
		 * @return string
		 */
		private static function post_kind( WP_Post $post ) {
			switch ( $post->post_type ) {
				case 'nav_menu_item':
					return 'Menu item';
				case 'attachment':
					return 'Image or media file';
				case 'uichemy_template':
					return 'Site template (header, footer or part shown on many pages)';
				case 'bricks_template':
					return 'Bricks template (header, footer or section shown on many pages)';
				case 'elementor_library':
					return 'Elementor template (shown on many pages)';
			}
			$obj = get_post_type_object( $post->post_type );
			return $obj ? (string) $obj->labels->singular_name : (string) $post->post_type;
		}

		/**
		 * Role of a text that is an attribute of an element.
		 *
		 * @param string $attr Attribute.
		 * @return array|null
		 */
		private static function attr_role( $attr ) {
			$roles = array(
				'alt'         => 'Image description (alt text)',
				'title'       => 'Tooltip',
				'aria-label'  => 'Screen reader label',
				'placeholder' => 'Form field placeholder',
				'value'       => 'Button',
			);
			return isset( $roles[ $attr ] ) ? array( 'r' => $roles[ $attr ] ) : null;
		}

		/**
		 * Role of a non-section text from its key.
		 *
		 * @param string       $key    Key.
		 * @param array        $parsed Uich_L10n_Unit_Key::parse().
		 * @param WP_Post|null $post   The post, when the object is one.
		 * @param string       $type   Object type.
		 * @return array|null
		 */
		private static function key_role( $key, array $parsed, $post, $type ) {
			$seo = array(
				'f:meta:_uichemy_seo.title'              => array(
					'r'   => 'SEO title (search result)',
					'max' => 60,
				),
				'f:meta:_uichemy_seo.description'        => array(
					'r'   => 'SEO description (search result)',
					'max' => 160,
				),
				'f:meta:_uichemy_seo.social_title'       => array(
					'r'   => 'Social share title',
					'max' => 70,
				),
				'f:meta:_uichemy_seo.social_description' => array(
					'r'   => 'Social share description',
					'max' => 200,
				),
				'f:meta:_wp_attachment_image_alt'        => array( 'r' => 'Image description (alt text)' ),
			);
			if ( isset( $seo[ $key ] ) ) {
				return $seo[ $key ];
			}
			$media = $post instanceof WP_Post && 'attachment' === $post->post_type;
			$menu  = $post instanceof WP_Post && 'nav_menu_item' === $post->post_type;
			switch ( $key ) {
				case 'f:post_title':
					return array( 'r' => $menu ? 'Menu label (short)' : ( $media ? 'Media title' : 'Page title' ) );
				case 'f:post_excerpt':
					return array( 'r' => $menu ? 'Menu link tooltip' : ( $media ? 'Image caption' : 'Excerpt (short summary)' ) );
				case 'f:slug':
					return array( 'r' => 'URL slug' );
				case 'f:name':
					return array( 'r' => 'term' === $type ? 'Category or tag name' : 'Name' );
				case 'f:description':
					return array( 'r' => 'term' === $type ? 'Category or tag description' : 'Description' );
				case 'opt:blogname':
					return array( 'r' => 'Site title' );
				case 'opt:blogdescription':
					return array( 'r' => 'Site tagline' );
			}
			switch ( $parsed['kind'] ) {
				case 'el':
					return array( 'r' => self::setting_role( (string) $parsed['name'] ) );
				case 'fld':
					return array( 'r' => 'Custom field' );
				case 'lbl':
				case 'base':
					return array( 'r' => 'Interface label (short)' );
				case 'blk':
				case 'ba':
					return array( 'r' => 'Text' );
			}
			return null;
		}

		/**
		 * Role of a native Elementor widget's text from its setting name.
		 *
		 * @param string $setting Setting (or repeater path).
		 * @return string
		 */
		private static function setting_role( $setting ) {
			$leaf = strtolower( (string) substr( strrchr( '.' . $setting, '.' ), 1 ) );
			if ( preg_match( '/(^|_)(title|heading|headline)(_|$)/', $leaf ) ) {
				return 'Heading';
			}
			if ( preg_match( '/(^|_)(button|btn|link)(_|$)|^text$/', $leaf ) ) {
				return 'Button or link';
			}
			if ( preg_match( '/(^|_)(label|tab|tag)(_|$)/', $leaf ) ) {
				return 'Label (short)';
			}
			return 'Text';
		}

		/**
		 * The Composer sections of an object: uid => DOMXPath of its markup.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @return array<string,DOMXPath>
		 */
		private static function sections( $type, $id ) {
			if ( 'post' !== $type || ! class_exists( 'Uich_L10n_Document' ) || ! class_exists( 'DOMDocument' ) ) {
				return array();
			}
			$out = array();
			foreach ( Uich_L10n_Document::sections( (int) $id, Uich_L10n_Document::builder( (int) $id ) ) as $section ) {
				$html = (string) $section['settings']['raw_html'];
				if ( '' === trim( $html ) ) {
					continue;
				}
				// Each text element marked with the name of its text (Uich_L10n_Section_Units::mark()).
				$html = class_exists( 'Uich_L10n_Section_Units' ) ? Uich_L10n_Section_Units::mark( $html ) : $html;
				$dom  = new DOMDocument();
				$prev = libxml_use_internal_errors( true );
				$dom->loadHTML( '<?xml encoding="utf-8"?><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
				libxml_clear_errors();
				libxml_use_internal_errors( $prev );
				$out[ (string) $section['uid'] ] = new DOMXPath( $dom );
			}
			return $out;
		}

		/**
		 * Role of a Composer text from the first element that shows it.
		 *
		 * @param array<string,DOMXPath> $sections Sections (marked).
		 * @param string                 $hash     The text's name (`t:{hash}`).
		 * @return array
		 */
		private static function section_role( array $sections, $hash ) {
			if ( ! preg_match( '/^[0-9a-f]{12}$/D', (string) $hash ) ) {
				return array( 'r' => 'Text' );
			}
			$attr = Uich_L10n_Section_Units::MARK;
			foreach ( $sections as $xpath ) {
				$found = $xpath->query( '//*[contains(concat(" ", @' . $attr . ', " "), " ' . $hash . ' ") or contains(concat(" ", @' . $attr . ', " "), " ' . $hash . '~")]' );
				$el    = $found && $found->length ? $found->item( 0 ) : null;
				if ( $el instanceof DOMElement ) {
					return array( 'r' => self::element_role( $el ) );
				}
			}
			return array( 'r' => 'Text' );
		}

		/**
		 * What an element is on the page.
		 *
		 * @param DOMElement $el Element.
		 * @return string
		 */
		private static function element_role( DOMElement $el ) {
			$tag   = strtolower( $el->tagName ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement property.
			$class = strtolower( ' ' . $el->getAttribute( 'class' ) . ' ' . $el->getAttribute( 'role' ) . ' ' );
			if ( preg_match( '/^h([1-6])$/', $tag, $m ) ) {
				return 'Heading (h' . $m[1] . ')';
			}
			if ( 'button' === $tag || ( 'a' === $tag && preg_match( '/[\s_-](btn|button|cta)[\s_-]/', $class ) ) ) {
				return 'Button';
			}
			$roles = array(
				'a'          => 'Link',
				'li'         => 'List item',
				'label'      => 'Form label',
				'option'     => 'Choice in a list',
				'th'         => 'Table heading',
				'td'         => 'Table cell',
				'blockquote' => 'Quote',
				'q'          => 'Quote',
				'figcaption' => 'Caption',
				'dt'         => 'Term',
				'summary'    => 'Expandable title',
				'small'      => 'Small print',
			);
			return isset( $roles[ $tag ] ) ? $roles[ $tag ] : 'Text';
		}

		/**
		 * A text cut to a length (an ellipsis marks the cut), spaces folded.
		 *
		 * @param string $text Text.
		 * @param int    $max  Characters.
		 * @return string
		 */
		private static function short( $text, $max ) {
			$text = trim( (string) preg_replace( '/\s+/u', ' ', (string) $text ) );
			return mb_strlen( $text ) > $max ? rtrim( mb_substr( $text, 0, $max ) ) . '…' : $text;
		}
	}
}
