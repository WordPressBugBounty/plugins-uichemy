<?php
/**
 * UiChemy Multilingual: units of a post.
 *
 * Unit keys:
 *     f:post_title, f:post_excerpt, f:slug (per-language types only)
 *     t:{hash}[~{ctx}][@attr]  every text the page shows, named by its words: Composer
 *                              sections (every builder and area, read through
 *                              Uich_L10n_Document) and the builders' own widgets and
 *                              blocks (read from what they render, Uich_L10n_Native_Html)
 *     f:meta:{key}[.{n}]       custom field text (ACF and the filter
 *                              uichemy/l10n/post_meta_fields; Uich_L10n_Meta_Fields)
 *     f:meta:_uichemy_seo.{title|description|social_title|social_description}
 *                              the SEO tags of the page head code
 *     fld:{provider}:{name}[.{row}.{sub}][#n][@attr]
 *                              custom-field text (UiChemy Custom Fields, ACF,
 *                              JetEngine), per-language types only
 *     menu items: f:post_title (label), f:post_excerpt (title attribute)
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Extract_Post' ) ) {

	/**
	 * Post extractor.
	 */
	class Uich_L10n_Extract_Post implements Uich_L10n_Extractor {

		/**
		 * SEO fields that are text.
		 */
		const SEO_FIELDS = array( 'title', 'description', 'social_title', 'social_description' );

		/**
		 * Overlay post types this extractor reads (other lanes register theirs).
		 */
		const OVERLAY_TYPES = array( 'uichemy_template', 'nav_menu_item', 'wp_block', 'wp_template_part', 'wp_navigation', 'bricks_template' );

		/**
		 * {@inheritDoc}
		 *
		 * @param string $type Object type: post | term | option.
		 * @param int    $id   Object ID (0 for options).
		 */
		public function supports( $type, $id ) {
			if ( 'post' !== $type ) {
				return false;
			}
			$post = get_post( (int) $id );
			if ( ! $post ) {
				return false;
			}
			return 'posts' === Uich_L10n_Languages::mode_for_post( $post ) || in_array( $post->post_type, self::OVERLAY_TYPES, true );
		}

		/**
		 * {@inheritDoc}
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 */
		public function extract( $type, $id ) {
			$post = get_post( (int) $id );
			if ( ! $post ) {
				return new WP_Error( 'uich_l10n_no_post', __( 'Post not found.', 'uichemy' ) );
			}
			$out = array();
			$add = function ( $key, $value ) use ( &$out ) {
				if ( '' !== $key && is_string( $value ) && '' !== trim( $value ) ) {
					$out[ $key ] = $value;
				}
			};

			if ( 'nav_menu_item' === $post->post_type ) {
				$add( 'f:post_title', $post->post_title );
				$add( 'f:post_excerpt', $post->post_excerpt );
				return $out;
			}

			// A global widget template is translated like a page but has no address or head.
			$per_language = 'posts' === Uich_L10n_Languages::mode_for_post( $post ) && ! Uich_L10n_Languages::is_global_widget( $post );
			if ( ! in_array( $post->post_type, array( 'uichemy_template', 'wp_block', 'wp_template_part', 'wp_navigation', 'bricks_template' ), true ) ) { // A pattern's, part's, menu's or template's name is never shown to visitors.
				$add( 'f:post_title', $post->post_title );
				$add( 'f:post_excerpt', $post->post_excerpt );
			}
			if ( $per_language ) {
				$add( 'f:slug', urldecode( $post->post_name ) );
			}

			$builder = self::builder( $post->ID );
			foreach ( self::sections( $post->ID, $builder ) as $section ) {
				foreach ( Uich_L10n_Section_Units::units( $section['uid'], $section['settings']['raw_html'] ) as $key => $value ) {
					$add( $key, $value );
				}
			}
			// The words the page's own JavaScript shows (Uich_L10n_Js), and the words of its page code.
			foreach ( self::code_units( $post->ID, $builder ) as $key => $value ) {
				if ( ! isset( $out[ $key ] ) ) {
					$add( $key, $value );
				}
			}
			// The builder's own widgets and blocks (any builder, any widget): read from what the
			// builder renders, UiChemy sections taken out (Uich_L10n_Native_Html). A UiChemy page
			// builder document is one section, read above.
			if ( Uich_L10n_Document::CB !== $builder && class_exists( 'Uich_L10n_Native_Html' ) ) {
				foreach ( Uich_L10n_Native_Html::units( $post, (string) $builder ) as $key => $value ) {
					$add( $key, $value );
				}
			}

			if ( $per_language && class_exists( 'Uich_L10n_Meta_Fields' ) ) {
				foreach ( Uich_L10n_Meta_Fields::units( $post->ID ) as $key => $value ) {
					$add( $key, $value );
				}
			}

			if ( $per_language ) {
				foreach ( self::seo_fields( $post->ID ) as $field => $value ) {
					$add( Uich_L10n_Unit_Key::meta( '_uichemy_seo', $field ), $value );
				}
				// The SEO module's automatic description, when it is text the page's own units do not
				// hold (the first item of a loop): translated like the rest, shown by
				// Uich_L10n_Overlay_Raw::seo_resolved() while it still reads the same.
				$auto = self::auto_description( $post->ID, $out );
				if ( '' !== $auto ) {
					$add( Uich_L10n_Unit_Key::meta( '_uichemy_seo', 'auto_description' ), $auto );
				}
				// Custom-field values: shown translated at read time (Uich_L10n_Overlay_Posts).
				if ( class_exists( 'Uich_L10n_Field_Units' ) ) {
					foreach ( Uich_L10n_Field_Units::units( $post->ID ) as $key => $value ) {
						$add( $key, $value );
					}
				}
			}
			return $out;
		}

		/**
		 * Which builder owns a post's content ('' for plain block / classic posts;
		 * Uich_L10n_Document::CB for a UiChemy Composer builder document).
		 *
		 * @param int $post_id Post ID.
		 * @return string
		 */
		public static function builder( $post_id ) {
			return Uich_L10n_Document::builder( (int) $post_id );
		}

		/**
		 * The areas a builder keeps.
		 *
		 * @param string $builder Builder slug.
		 * @return string[]
		 */
		public static function areas( $builder ) {
			return Uich_L10n_Document::areas( (string) $builder );
		}

		/**
		 * Every Composer section with HTML, in every area, as { uid, area, settings }.
		 *
		 * @param int    $post_id Post ID.
		 * @param string $builder Builder slug.
		 * @return array[]
		 */
		public static function sections( $post_id, $builder ) {
			return Uich_L10n_Document::sections( (int) $post_id, (string) $builder );
		}

		/**
		 * Whether an area that holds sections could not be read now, so sections()
		 * found none of its texts: the builder answered with an error, or a Bricks
		 * area holds data that is no longer an array (serialized data broken by a
		 * search-replace reads as a plain string, which the Bricks driver reads as
		 * "no sections"). Sync keeps the saved section translations then.
		 *
		 * @param int    $post_id Post ID.
		 * @param string $builder Builder slug.
		 * @return bool
		 */
		public static function sections_unread( $post_id, $builder ) {
			if ( 'elementor' === $builder ) {
				// `_elementor_data` that no longer decodes (a broken search-replace or migration)
				// reads as no widgets and no sections: keep every saved text then.
				$raw = get_post_meta( (int) $post_id, '_elementor_data', true );
				if ( is_array( $raw ) ) {
					return false;
				}
				$raw = trim( (string) $raw );
				return '' !== $raw && ! is_array( json_decode( $raw, true ) );
			}
			$driver = '' !== $builder && class_exists( 'UiChemy_Builder_Registry' ) ? UiChemy_Builder_Registry::get( $builder ) : null;
			if ( ! $driver ) {
				return false;
			}
			foreach ( self::areas( $builder ) as $area ) {
				if ( is_wp_error( $driver->load_sections( (int) $post_id, $area ) ) ) {
					return true;
				}
			}
			if ( 'bricks' !== $builder ) {
				return false;
			}
			$keys = array();
			foreach ( array( 'BRICKS_DB_PAGE_CONTENT', 'BRICKS_DB_PAGE_HEADER', 'BRICKS_DB_PAGE_FOOTER' ) as $constant ) {
				if ( defined( $constant ) ) {
					$keys[] = (string) constant( $constant );
				}
			}
			foreach ( (array) get_post_meta( (int) $post_id ) as $key => $values ) {
				// The keys Bricks names itself, when it does; else every schema's key (as the driver tries them).
				if ( $keys ? ! in_array( $key, $keys, true ) : ! preg_match( '/^_bricks_page_(?:content|header|footer)(?:_\d+)?$/', (string) $key ) ) {
					continue;
				}
				foreach ( (array) $values as $raw ) {
					// Raw stored text: broken serialized data unserializes to false, not to itself.
					if ( '' !== trim( (string) $raw ) && ! is_array( maybe_unserialize( $raw ) ) ) {
						return true;
					}
				}
			}
			return false;
		}

		/**
		 * The description the SEO module derived from the page's first paragraph
		 * ('' when there is none, or when one of the page's own units reads the
		 * same: that unit's translation is shown then).
		 *
		 * @param int                  $post_id Post ID.
		 * @param array<string,string> $units   The page's units so far.
		 * @return string
		 */
		public static function auto_description( $post_id, array $units ) {
			if ( ! class_exists( 'Uich_SEO_Record' ) ) {
				return '';
			}
			$record = get_post_meta( (int) $post_id, '_uichemy_seo', true );
			$desc   = is_array( $record ) && isset( $record['derived']['description'] ) && is_array( $record['derived']['description'] ) ? $record['derived']['description'] : array();
			$value  = isset( $desc['value'], $desc['from'] ) && 'first-paragraph' === $desc['from'] && is_string( $desc['value'] ) ? trim( $desc['value'] ) : '';
			if ( '' === $value || false !== strpos( $value, '{{' ) ) {
				return '';
			}
			$plain = function ( $text ) {
				return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
			};
			$want  = $plain( $value );
			$cut   = '…' === mb_substr( $want, -1 );
			$head  = $cut ? rtrim( mb_substr( $want, 0, -1 ) ) : $want;
			foreach ( $units as $key => $text ) {
				if ( 0 === strpos( (string) $key, 'f:slug' ) ) {
					continue;
				}
				$src = $plain( $text );
				if ( '' !== $src && ( $src === $want || ( $cut && '' !== $head && 0 === strpos( $src, $head ) ) ) ) {
					return ''; // The page's own text: its unit translates it.
				}
			}
			// Text the page marks "do not translate" (`translate="no"`, class `notranslate`) has no unit
			// either: it stays as written, in the description too.
			foreach ( self::kept_texts( (int) $post_id ) as $kept ) {
				$kept = $plain( $kept );
				if ( '' !== $kept && ( false !== strpos( $want, $kept ) || false !== strpos( $kept, $head ) ) ) {
					return '';
				}
			}
			return $value;
		}

		/**
		 * Texts of the elements a page marks "do not translate" (`translate="no"`, or the class
		 * `notranslate`) in its stored content and Composer sections, as the extractors skip them.
		 *
		 * @param int $post_id Post ID.
		 * @return string[]
		 */
		public static function kept_texts( $post_id ) {
			$post = get_post( (int) $post_id );
			if ( ! $post instanceof WP_Post || ! class_exists( 'DOMDocument' ) ) {
				return array();
			}
			$html = array( (string) $post->post_content );
			foreach ( self::sections( $post->ID, self::builder( $post->ID ) ) as $section ) {
				$html[] = (string) $section['settings']['raw_html'];
			}
			$out = array();
			foreach ( $html as $chunk ) {
				if ( false === stripos( $chunk, 'translate' ) ) {
					continue; // Neither marker: no parse.
				}
				$dom  = new DOMDocument();
				$prev = libxml_use_internal_errors( true );
				$dom->loadHTML( '<?xml encoding="utf-8"?><div>' . $chunk . '</div>', LIBXML_NONET );
				libxml_clear_errors();
				libxml_use_internal_errors( $prev );
				$xpath = new DOMXPath( $dom );
				$nodes = $xpath->query( '//*[translate(@translate, "NO", "no") = "no" or contains(concat(" ", normalize-space(@class), " "), " notranslate ")]' );
				foreach ( $nodes ? $nodes : array() as $node ) {
					$text = trim( (string) $node->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
					if ( '' !== $text ) {
						$out[] = $text;
					}
				}
			}
			return $out;
		}

		/**
		 * The text SEO fields the page head code sets (the source of truth the
		 * `_uichemy_seo` record is rebuilt from).
		 *
		 * @param int $post_id Post ID.
		 * @return array<string,string>
		 */
		public static function seo_fields( $post_id ) {
			if ( ! class_exists( 'Uich_SEO_Head' ) ) {
				return array();
			}
			$fields = Uich_SEO_Head::to_fields( Uich_SEO_Head::parse( Uich_SEO_Head::page_raw( (int) $post_id ) ) );
			$out    = array();
			foreach ( self::SEO_FIELDS as $field ) {
				if ( isset( $fields[ $field ]['value'] ) && is_string( $fields[ $field ]['value'] ) ) {
					$out[ $field ] = $fields[ $field ]['value'];
				}
			}
			return $out;
		}

		/**
		 * The texts of a post's code: each Composer section's own JavaScript and the scripts in
		 * its markup, and the page code (end of <head>, end of <body>: its words and its
		 * scripts' texts). A UiChemy page builder document keeps them in its content fields.
		 *
		 * @param int    $post_id Post ID.
		 * @param string $builder Builder slug.
		 * @return array<string,string>
		 */
		public static function code_units( $post_id, $builder ) {
			$out = array();
			if ( ! class_exists( 'Uich_L10n_Js' ) ) {
				return $out;
			}
			$js    = array();
			$pages = array();
			$html  = array();
			if ( Uich_L10n_Document::CB === $builder && class_exists( 'Uich_CB_Content' ) ) {
				$fields  = (array) Uich_CB_Content::get_cb_content_fields( (int) $post_id );
				$js[]    = isset( $fields['js'] ) ? (string) $fields['js'] : '';
				$html[]  = isset( $fields['html'] ) ? (string) $fields['html'] : '';
				$pages[] = isset( $fields['before_head_end_html'] ) ? (string) $fields['before_head_end_html'] : '';
				$pages[] = isset( $fields['before_body_end_html'] ) ? (string) $fields['before_body_end_html'] : '';
			} else {
				foreach ( self::sections( (int) $post_id, $builder ) as $section ) {
					$settings = (array) $section['settings'];
					$js[]     = isset( $settings['raw_js'] ) && is_string( $settings['raw_js'] ) ? $settings['raw_js'] : '';
					$html[]   = (string) $settings['raw_html'];
					foreach ( array( 'page_custom_code_head', 'page_custom_code_footer' ) as $field ) {
						$pages[] = isset( $settings[ $field ] ) && is_string( $settings[ $field ] ) ? $settings[ $field ] : '';
					}
				}
			}
			foreach ( $js as $code ) {
				$out += Uich_L10n_Js::units( self::decoded( $code ) );
			}
			foreach ( $html as $markup ) {
				$out += Uich_L10n_Js::units_in_html( self::decoded( $markup ) );
			}
			foreach ( $pages as $i => $code ) {
				if ( '' === trim( $code ) ) {
					continue;
				}
				$out += Uich_L10n_Js::units_in_html( $code );
				if ( 1 === $i % 2 && preg_match( '/<(?!script|style|link|meta)[a-z]/i', $code ) ) {
					$out += Uich_L10n_Section_Units::units( '', $code ); // Words of the end-of-page code (a banner).
				}
			}
			return $out;
		}

		/**
		 * Code as it is printed: entities in stored code decoded (UiChemy_Composer_Renderer).
		 *
		 * @param string $code Stored code.
		 * @return string
		 */
		private static function decoded( $code ) {
			return class_exists( 'UiChemy_Composer_Renderer' ) && method_exists( 'UiChemy_Composer_Renderer', 'decode_code_entities' ) ? (string) UiChemy_Composer_Renderer::decode_code_entities( (string) $code ) : (string) $code;
		}
	}
}
