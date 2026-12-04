<?php
/**
 * UiChemy Multilingual: custom field values of a post.
 *
 * A custom field that holds text (an ACF text field shown by a theme or by a
 * Pro dynamic tag) would show the source language on every language's page.
 * The text fields of a post are units, shown at read time
 * (Uich_L10n_Overlay_Posts, through translated()):
 *
 *     f:meta:{meta_key}       a text field (plain text, line breaks kept)
 *     f:meta:{meta_key}.{n}   unit n of a field that holds HTML (a WYSIWYG
 *                             field). The value keeps the form ACF stores:
 *                             paragraphs separated by blank lines (wpautop()
 *                             runs when it is shown), each read like block
 *                             HTML (tags bare, the source's attributes written
 *                             back, a line break as <br />); a paragraph that is
 *                             only a link (an embed) or a shortcode is not a
 *                             unit and stays on its own line, as it was
 *
 * Which fields: the ACF text, textarea and WYSIWYG fields saved on the post,
 * found the way get_field() finds them (the `_{name}` reference meta and
 * acf_get_field()), so groups, repeater rows, flexible content and clones are
 * covered and no location rule (current user, page ID...) decides; plus
 * whatever the filter `uichemy/l10n/post_meta_fields` adds (meta key =>
 * 'text' | 'html'; JetEngine or a theme's own fields). An ACF value written
 * without its reference (update_post_meta() by an import) is found only
 * through the filter. Values without a letter, links and e-mail addresses
 * are not read.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Meta_Fields' ) ) {

	/**
	 * Custom field units: read and apply.
	 */
	class Uich_L10n_Meta_Fields {

		/**
		 * ACF field types read, and how.
		 */
		const ACF_TYPES = array(
			'text'     => 'text',
			'textarea' => 'text',
			'wysiwyg'  => 'html',
		);

		/**
		 * Meta keys other units own (never read here, even from the filter).
		 */
		const NEVER = array( '_uichemy_seo', '_uichemy_seo_head', '_purchase_note', '_variation_description', '_product_attributes', '_elementor_data', '_elementor_page_settings' );

		/**
		 * Meta key prefixes other units own.
		 */
		const NEVER_PREFIX = array( '_bricks_', '_uich_l10n_', '_elementor_', '_uichemy_' );

		/**
		 * Longest value read (bytes).
		 */
		const MAX = 65536;

		/**
		 * Wrapper an HTML value is read in.
		 */
		const OPEN  = '<div>';
		const CLOSE = '</div>';

		/**
		 * Labels by meta key, of the fields found in this request (for label()).
		 *
		 * @var array<string,string>
		 */
		private static $labels = array();

		/**
		 * The filtered fields of each post for this request (meta writes ask for
		 * them again and again in one save).
		 *
		 * @var array<int,array<string,string>>
		 */
		private static $filtered = array();

		/**
		 * The text fields of a post: meta key => 'text' | 'html'.
		 *
		 * @param int $post_id Post ID.
		 * @return array<string,string>
		 */
		public static function fields( $post_id ) {
			$post = get_post( (int) $post_id );
			if ( ! $post instanceof WP_Post ) {
				return array();
			}
			$out = self::owned_by_fields( 'acf' ) ? array() : self::acf_fields( (int) $post->ID );
			foreach ( self::filtered( $post ) as $key => $kind ) {
				$out[ $key ] = $kind;
			}
			foreach ( array_keys( $out ) as $key ) {
				if ( self::owned_by_fields( '', (int) $post->ID, (string) $key ) ) {
					unset( $out[ $key ] );
				}
			}
			return $out;
		}

		/**
		 * Whether the custom-field resolver (Uich_L10n_Fields, fld: units) reads
		 * a provider's fields or a meta key: those are its units, never read here
		 * too (one value translated and billed twice, and written over a
		 * person's edit the resolver keeps).
		 *
		 * @param string $provider Provider slug ('' to test a meta key).
		 * @param int    $post_id  Post ID (meta key test).
		 * @param string $meta_key Meta key (meta key test).
		 * @return bool
		 */
		private static function owned_by_fields( $provider, $post_id = 0, $meta_key = '' ) {
			if ( ! class_exists( 'Uich_L10n_Fields' ) || ! Uich_L10n_Fields::available() ) {
				return false;
			}
			if ( '' !== $provider ) {
				return in_array( $provider, Uich_L10n_Fields::active_providers(), true );
			}
			return Uich_L10n_Fields::is_field_meta( (int) $post_id, (string) $meta_key );
		}

		/**
		 * Whether a meta key is a translated custom field of a post. Cheap: one
		 * reference lookup in the post's (cached) meta, no walk of its fields.
		 *
		 * @param int    $post_id  Post ID.
		 * @param string $meta_key Meta key.
		 * @return bool
		 */
		public static function is_field( $post_id, $meta_key ) {
			$post = get_post( (int) $post_id );
			if ( ! $post instanceof WP_Post || ! self::allowed( (string) $meta_key ) || 'posts' !== Uich_L10n_Languages::mode_for_post( $post ) ) {
				return false;
			}
			if ( self::owned_by_fields( '', (int) $post->ID, (string) $meta_key ) ) {
				return false;
			}
			return isset( self::filtered( $post )[ (string) $meta_key ] ) || ( ! self::owned_by_fields( 'acf' ) && '' !== self::acf_kind( (int) $post->ID, (string) $meta_key ) );
		}

		/**
		 * Units of a post's custom fields: key => canonical value.
		 *
		 * @param int $post_id Post ID.
		 * @return array<string,string>
		 */
		public static function units( $post_id ) {
			$out = array();
			foreach ( self::fields( $post_id ) as $meta_key => $kind ) {
				$value = get_post_meta( (int) $post_id, $meta_key, true );
				if ( ! self::is_text( $value, $kind ) ) {
					continue;
				}
				if ( 'text' === $kind ) {
					$key = Uich_L10n_Unit_Key::meta( $meta_key );
					if ( '' !== $key ) {
						$out[ $key ] = (string) $value;
					}
					continue;
				}
				$n = 0;
				foreach ( self::paragraphs( (string) $value ) as $part ) {
					if ( $part['sep'] ) {
						continue;
					}
					$parsed = Uich_L10n_Section_Units::read( self::OPEN . self::breaks( $part['text'] ) . self::CLOSE );
					foreach ( $parsed['units'] as $unit ) {
						$values = Uich_L10n_Section_Units::unit_values( $unit );
						$key    = Uich_L10n_Unit_Key::meta( $meta_key, (string) $n );
						if ( isset( $values[''] ) && '' !== $key && self::is_prose( $values[''] ) ) {
							$out[ $key ] = $values[''];
						}
						++$n;
					}
				}
			}
			return $out;
		}

		/**
		 * The translated values of a source's custom fields (no write): meta key
		 * => value, for the fields that have a translation, shown at read time
		 * (Uich_L10n_Overlay_Posts).
		 *
		 * @param int                  $source_id Source ID.
		 * @param array<string,string> $values    key => value (usable()).
		 * @return array<string,string>
		 */
		public static function translated( $source_id, array $values ) {
			$out = array();
			foreach ( self::fields( $source_id ) as $meta_key => $kind ) {
				$source = get_post_meta( (int) $source_id, $meta_key, true );
				if ( ! self::is_text( $source, $kind ) ) {
					continue;
				}
				if ( 'text' === $kind ) {
					$key  = 'f:meta:' . $meta_key;
					$next = isset( $values[ $key ] ) ? (string) $values[ $key ] : null;
				} else {
					$next = self::apply_html( (string) $source, $meta_key, $values );
				}
				if ( null !== $next ) {
					$out[ (string) $meta_key ] = $next;
				}
			}
			return $out;
		}

		/**
		 * An HTML field's value with its translations: each paragraph rewritten
		 * where it stands, separators and untouched paragraphs as they were.
		 *
		 * @param string               $source   Source value.
		 * @param string               $meta_key Meta key.
		 * @param array<string,string> $values   key => value.
		 * @return string|null Null when nothing was translated.
		 */
		private static function apply_html( $source, $meta_key, array $values ) {
			$out     = '';
			$n       = 0;
			$changed = false;
			foreach ( self::paragraphs( $source ) as $part ) {
				if ( $part['sep'] ) {
					$out .= $part['text'];
					continue;
				}
				$html   = self::OPEN . self::breaks( $part['text'] ) . self::CLOSE;
				$parsed = Uich_L10n_Section_Units::read( $html );
				$plan   = array();
				foreach ( $parsed['units'] as $unit ) {
					$key = 'f:meta:' . $meta_key . '.' . $n;
					if ( isset( $values[ $key ] ) ) {
						$plan[ $unit['ord'] ] = array( '' => (string) $values[ $key ] );
					}
					++$n;
				}
				$written = $plan ? Uich_L10n_Section_Units::write( $html, $parsed, $plan ) : '';
				$len     = strlen( $written ) - strlen( self::OPEN ) - strlen( self::CLOSE );
				if ( $plan && $len >= 0 && 0 === strpos( $written, self::OPEN ) && substr( $written, -strlen( self::CLOSE ) ) === self::CLOSE ) {
					$out    .= substr( $written, strlen( self::OPEN ), $len );
					$changed = true;
				} else {
					$out .= $part['text'];
				}
			}
			return $changed ? $out : null;
		}

		/**
		 * A value split as wpautop() splits it: paragraphs and the blank lines
		 * between them, in order.
		 *
		 * @param string $value Value.
		 * @return array[] { text, sep }
		 */
		private static function paragraphs( $value ) {
			$out = array();
			foreach ( (array) preg_split( '/(\R[ \t]*\R\s*)/', (string) $value, -1, PREG_SPLIT_DELIM_CAPTURE ) as $i => $piece ) {
				$out[] = array(
					'text' => (string) $piece,
					'sep'  => 1 === $i % 2 || '' === trim( (string) $piece ),
				);
			}
			return $out;
		}

		/**
		 * Block-level tags (wpautop()'s list): a line break next to one is not
		 * a <br />.
		 */
		const BLOCKS = 'table|thead|tfoot|caption|col|colgroup|tbody|tr|td|th|div|dl|dd|dt|ul|ol|li|pre|form|map|area|blockquote|address|style|p|h[1-6]|hr|fieldset|legend|section|article|aside|hgroup|header|footer|nav|figure|figcaption|details|menu|summary';

		/**
		 * A paragraph with its single line breaks as <br /> where wpautop()
		 * shows them as one (not next to a block tag: lists, headings and tables
		 * keep their plain line breaks), so reading it keeps them.
		 * Already-written ones stay.
		 *
		 * @param string $text Paragraph.
		 * @return string
		 */
		private static function breaks( $text ) {
			$lines = preg_split( '/\R/', (string) $text );
			if ( ! is_array( $lines ) || count( $lines ) < 2 ) {
				return (string) $text;
			}
			$ends   = '#</?(?:' . self::BLOCKS . ')\b[^>]*>\s*$#i';
			$starts = '#^\s*</?(?:' . self::BLOCKS . ')\b#i';
			$out    = '';
			foreach ( $lines as $i => $line ) {
				if ( 0 === $i ) {
					$out = $line;
					continue;
				}
				$prev = (string) preg_replace( '#<br\s*/?>\s*$#i', '', $out );
				if ( preg_match( $ends, $prev ) || preg_match( $starts, $line ) ) {
					$out .= "\n" . $line;
				} else {
					$out = $prev . "<br />\n" . $line;
				}
			}
			return $out;
		}

		/**
		 * A readable name for a custom field found in this request (its ACF
		 * label trail, else its key), '' for any other meta key.
		 *
		 * @param string $meta_key Meta key.
		 * @return string
		 */
		public static function label( $meta_key ) {
			return isset( self::$labels[ $meta_key ] ) ? self::$labels[ $meta_key ] : '';
		}

		/**
		 * The filter's fields of a post (once per post and request).
		 *
		 * @param WP_Post $post Post.
		 * @return array<string,string>
		 */
		private static function filtered( WP_Post $post ) {
			if ( isset( self::$filtered[ $post->ID ] ) ) {
				return self::$filtered[ $post->ID ];
			}
			/**
			 * Filters the custom fields of a post that are translated (on top of
			 * the ACF text fields found on it).
			 *
			 * @param array   $out  meta key => 'text' (plain text) | 'html' (rich text).
			 * @param WP_Post $post Post.
			 */
			$out   = (array) apply_filters( 'uichemy/l10n/post_meta_fields', array(), $post );
			$clean = array();
			foreach ( $out as $key => $kind ) {
				$key = (string) $key;
				if ( self::allowed( $key ) && in_array( $kind, array( 'text', 'html' ), true ) ) {
					$clean[ $key ] = (string) $kind;
					if ( ! isset( self::$labels[ $key ] ) ) {
						self::$labels[ $key ] = ucfirst( trim( str_replace( array( '_', '-' ), ' ', $key ) ) );
					}
				}
			}
			self::$filtered[ $post->ID ] = $clean;
			return $clean;
		}

		/**
		 * Whether a meta key may be a unit here at all.
		 *
		 * @param string $key Meta key.
		 * @return bool
		 */
		private static function allowed( $key ) {
			if ( ! preg_match( '/^[A-Za-z0-9_-]{1,100}$/', $key ) || in_array( $key, self::NEVER, true ) ) {
				return false;
			}
			foreach ( self::NEVER_PREFIX as $prefix ) {
				if ( 0 === strpos( $key, $prefix ) ) {
					return false;
				}
			}
			return true;
		}

		/**
		 * The ACF text fields saved on a post: every meta key with an ACF
		 * reference (`_{key}` = a field key) whose field is a text type.
		 *
		 * @param int $post_id Post ID.
		 * @return array<string,string>
		 */
		private static function acf_fields( $post_id ) {
			if ( ! function_exists( 'acf_get_field' ) ) {
				return array();
			}
			$out  = array();
			$meta = get_post_meta( (int) $post_id ); // One cached read.
			foreach ( array_keys( (array) $meta ) as $key ) {
				$key = (string) $key;
				if ( '' === $key || '_' === $key[0] || ! isset( $meta[ '_' . $key ][0] ) ) {
					continue;
				}
				$kind = self::acf_kind( (int) $post_id, $key, (string) $meta[ '_' . $key ][0] );
				if ( '' !== $kind ) {
					$out[ $key ] = $kind;
				}
			}
			ksort( $out );
			return $out;
		}

		/**
		 * The kind of an ACF field saved under a meta key ('' when it is not an
		 * ACF text field), and its label trail for label().
		 *
		 * @param int         $post_id   Post ID.
		 * @param string      $key       Meta key.
		 * @param string|null $reference Its `_{key}` reference, when read already.
		 * @return string
		 */
		private static function acf_kind( $post_id, $key, $reference = null ) {
			if ( ! function_exists( 'acf_get_field' ) || '' === $key || '_' === $key[0] || ! self::allowed( $key ) ) {
				return '';
			}
			$reference = null === $reference ? (string) get_post_meta( (int) $post_id, '_' . $key, true ) : (string) $reference;
			if ( 0 !== strpos( $reference, 'field_' ) ) {
				return '';
			}
			$field = acf_get_field( $reference );
			if ( ! is_array( $field ) || ! isset( $field['type'], self::ACF_TYPES[ $field['type'] ] ) ) {
				return '';
			}
			self::$labels[ $key ] = self::acf_label( $field, $key );
			return self::ACF_TYPES[ $field['type'] ];
		}

		/**
		 * "Team › 2 › Role": the labels of a field and of the fields it sits in,
		 * with the row numbers its meta key holds.
		 *
		 * @param array  $field ACF field.
		 * @param string $key   Meta key.
		 * @return string
		 */
		private static function acf_label( array $field, $key ) {
			$chain = array();
			$node  = $field;
			for ( $depth = 0; $depth < 8; $depth++ ) {
				if ( ! is_array( $node ) ) {
					break;
				}
				$chain[] = $node;
				$parent  = isset( $node['parent'] ) ? $node['parent'] : '';
				$node    = is_string( $parent ) && 0 === strpos( $parent, 'field_' ) ? acf_get_field( $parent ) : null;
			}
			preg_match_all( '/_(\d+)_/', '_' . $key . '_', $rows );
			$rows  = isset( $rows[1] ) ? $rows[1] : array();
			$parts = array();
			foreach ( array_reverse( $chain ) as $node ) {
				$parts[] = isset( $node['label'] ) && '' !== (string) $node['label'] ? (string) $node['label'] : (string) ( isset( $node['name'] ) ? $node['name'] : $key );
				if ( isset( $node['type'] ) && in_array( $node['type'], array( 'repeater', 'flexible_content' ), true ) && $rows ) {
					$parts[] = (string) ( (int) array_shift( $rows ) + 1 );
				}
			}
			return implode( ' › ', $parts );
		}

		/**
		 * Whether a stored value is text to translate.
		 *
		 * @param mixed  $value Value.
		 * @param string $kind  'text' | 'html'.
		 * @return bool
		 */
		private static function is_text( $value, $kind = 'text' ) {
			if ( ! is_string( $value ) || '' === trim( $value ) || strlen( $value ) > self::MAX ) {
				return false;
			}
			$plain = trim( html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( 1 !== preg_match( '/\p{L}/u', $plain ) ) {
				return false;
			}
			// An HTML field's paragraphs are judged one by one (is_prose()).
			return 'html' === $kind || ( ! preg_match( '#^(https?:|mailto:|tel:|//)#i', $plain ) && ! is_email( $plain ) );
		}

		/**
		 * Whether a paragraph of an HTML field is prose: not only a link (an
		 * oEmbed line), a shortcode, digits or an e-mail address.
		 *
		 * @param string $unit Unit value (bare tags).
		 * @return bool
		 */
		private static function is_prose( $unit ) {
			$plain = trim( html_entity_decode( wp_strip_all_tags( (string) $unit ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			$plain = trim( (string) preg_replace( '/\[[^\[\]]*\]/', '', $plain ) );
			return 1 === preg_match( '/\p{L}/u', $plain ) && ! preg_match( '#^(https?:|mailto:|tel:|//)\S*$#i', $plain ) && ! is_email( $plain );
		}
	}
}
