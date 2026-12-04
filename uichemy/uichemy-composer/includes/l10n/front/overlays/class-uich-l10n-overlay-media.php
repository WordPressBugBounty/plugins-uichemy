<?php
/**
 * UiChemy Multilingual: attachment text.
 *
 * Attachments are one post in every language (files and IDs are shared). On a
 * secondary-language request their text is read from units of the attachment:
 *   - `f:meta:_wp_attachment_image_alt` through `get_post_metadata` (every alt
 *     WordPress or Composer reads: wp_get_attachment_image(), featured images,
 *     the gallery shortcode, Composer's image data `image.alt`);
 *   - `f:post_excerpt` (caption) through `wp_get_attachment_caption`
 *     (post.php: Composer's `image.caption`, image helpers), and in the
 *     [gallery] shortcode's output (`do_shortcode_tag`: core prints the raw
 *     excerpt there);
 *   - `f:post_title` through `wp_get_attachment_image_attributes` (a `title`
 *     attribute equal to the attachment title) and `the_title` of attachments.
 * Image alts written inside Composer sections (`sec:…@alt`) and core blocks
 * (`blk:…@alt`) are units of the page that holds them, not of the attachment.
 *
 * Cost (≤ 2 queries per request for media): the attachments whose meta
 * WordPress loads (`update_post_metadata_cache`, meta.php) are noted, and
 * their units are read when a text of one of them is first asked for, for
 * every attachment noted so far in one query restricted to attachments (an
 * image whose meta is read only for its file or size, like WooCommerce's
 * placeholder in the block data, costs nothing). That query also
 * takes the image IDs the page's posts already point at (featured image,
 * WooCommerce product gallery, UiChemy Custom Fields values, numeric field
 * values) and the images other lanes name for every page (also(): the
 * WooCommerce placeholder), so the images a page prints one by one cost
 * nothing more. The overlay is registered only on secondary requests while
 * the `media` setting is on.
 *
 * SEO: the share image's alt (og:image:alt, twitter:image:alt) comes from the
 * SEO module's resolved head (`uichemy_seo_resolved`); for a media item it is
 * the alt stored when the page was analysed, so it is replaced with the
 * attachment's alt in the request language.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Overlay_Media' ) ) {

	/**
	 * Media overlay.
	 */
	class Uich_L10n_Overlay_Media implements Uich_L10n_Overlay {

		/**
		 * The alt meta key.
		 */
		const ALT = '_wp_attachment_image_alt';

		/**
		 * Unit keys of an attachment.
		 */
		const KEY_ALT     = 'f:meta:_wp_attachment_image_alt';
		const KEY_CAPTION = 'f:post_excerpt';
		const KEY_TITLE   = 'f:post_title';

		/**
		 * IDs one query reads, at most.
		 */
		const MAX_IDS = 300;

		/**
		 * Units read so far: attachment (or candidate) ID => key => value.
		 *
		 * @var array<int,array<string,string>>
		 */
		private $memo = array();

		/**
		 * IDs known to be attachments.
		 *
		 * @var array<int,bool>
		 */
		private $media = array();

		/**
		 * Attachments whose meta loaded, units not read yet: read with the next query.
		 *
		 * @var array<int,bool>
		 */
		private $pending = array();

		/**
		 * IDs whose meta loaded before their post (type unknown): read with the next query.
		 *
		 * @var array<int,bool>
		 */
		private $maybe = array();

		/**
		 * Other posts whose meta WordPress loaded (their image references are harvested once).
		 *
		 * @var array<int,bool>
		 */
		private $seen = array();

		/**
		 * Image IDs other lanes name for every page (read with the first query).
		 *
		 * @var array<int,true>
		 */
		private static $also = array();

		/**
		 * Re-entry guard while a stored value is read.
		 *
		 * @var bool
		 */
		private $reading = false;

		/**
		 * Queries this overlay made (tests, budget notes).
		 *
		 * @var int
		 */
		public $queries = 0;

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
			if ( '' === Uich_L10n_Languages::mode_for_post_type( Uich_L10n_Languages::MEDIA_TYPE ) ) {
				return; // Setting `media` off.
			}
			add_filter( 'update_post_metadata_cache', array( $this, 'prefetch' ), 10, 2 );
			add_filter( 'get_post_metadata', array( $this, 'meta' ), 10, 4 );
			add_filter( 'wp_get_attachment_caption', array( $this, 'caption' ), 10, 2 );
			add_filter( 'wp_get_attachment_image_attributes', array( $this, 'attributes' ), 10, 2 );
			add_filter( 'the_title', array( $this, 'title' ), 10, 2 );
			add_filter( 'do_shortcode_tag', array( $this, 'gallery' ), 10, 2 );
			add_filter( 'uichemy_seo_resolved', array( $this, 'seo' ), 10, 1 );
			add_action( 'uichemy/l10n/units_changed', array( $this, 'forget' ), 10, 2 );
		}

		/**
		 * Images a lane shows on any page (e.g. WooCommerce's placeholder): read
		 * with the next query of this overlay.
		 *
		 * @param int[] $ids Attachment IDs.
		 * @return void
		 */
		public static function also( array $ids ) {
			foreach ( $ids as $id ) {
				if ( (int) $id > 0 ) {
					self::$also[ (int) $id ] = true;
				}
			}
		}

		/**
		 * `uichemy_seo_resolved` (Uich_SEO_Resolver): the share image's alt in the
		 * request language. A media item's alt in the resolved head was stored when
		 * the page was analysed (first content image, Uich_SEO_Record), so the
		 * attachment's alt unit replaces it; an image that is not a media item is
		 * left as it is.
		 *
		 * @param array $out Resolved head.
		 * @return array
		 */
		public function seo( $out ) {
			if ( ! is_array( $out ) || empty( $out['share_image']['value'] ) || ! is_array( $out['share_image']['value'] ) || '' === Uich_L10n_Overlays::lang() ) {
				return $out;
			}
			$id = isset( $out['share_image']['value']['id'] ) ? (int) $out['share_image']['value']['id'] : 0;
			if ( $id <= 0 ) {
				return $out;
			}
			$text = $this->value( $id, self::KEY_ALT );
			if ( '' !== $text ) {
				$out['share_image']['value']['alt'] = $text;
			}
			return $out;
		}

		/**
		 * `uichemy/l10n/units_changed`: an attachment's units changed during this request.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @return void
		 */
		public function forget( $type, $id = 0 ) {
			if ( 'post' === $type ) {
				unset( $this->memo[ (int) $id ] );
			}
		}

		/**
		 * `do_shortcode_tag` for [gallery]: core prints each caption from the attachment's raw
		 * excerpt (media.php gallery_shortcode(), not wp_get_attachment_caption()), inside a
		 * caption element whose id ends with the attachment ID; that caption text is replaced.
		 *
		 * @param string $output Shortcode output.
		 * @param string $tag    Shortcode name.
		 * @return string
		 */
		public function gallery( $output, $tag = '' ) {
			if ( 'gallery' !== $tag || ! is_string( $output ) || false === strpos( $output, 'gallery-caption' ) || '' === Uich_L10n_Overlays::lang() ) {
				return $output;
			}
			$out = preg_replace_callback(
				"#(<[a-z][a-z0-9]*\\b[^>]*\\bclass='[^']*\\bgallery-caption\\b[^']*'[^>]*\\bid='[^']*-(\\d+)'[^>]*>\\s*)(.*?)(\\s*</[a-z][a-z0-9]*>)#s",
				function ( $m ) {
					$id   = (int) $m[2];
					$text = $this->value( $id, self::KEY_CAPTION );
					$post = '' !== $text ? get_post( $id ) : null;
					if ( ! $post instanceof WP_Post || trim( $m[3] ) !== trim( wptexturize( $post->post_excerpt ) ) ) {
						return $m[0]; // Not the caption core printed from this attachment.
					}
					return $m[1] . wptexturize( $text ) . $m[4];
				},
				$output
			);
			return is_string( $out ) ? $out : $output;
		}

		/**
		 * `update_post_metadata_cache` (meta.php, before the meta query): note the attachments
		 * of this batch (their units are read with the first text asked for, value()), and the
		 * other posts, whose image references are harvested then.
		 *
		 * @param mixed $check      Short-circuit value (returned unchanged).
		 * @param int[] $object_ids Post IDs whose meta is about to be loaded.
		 * @return mixed
		 */
		public function prefetch( $check, $object_ids = array() ) {
			if ( '' === Uich_L10n_Overlays::lang() || ! is_array( $object_ids ) ) {
				return $check;
			}
			foreach ( $object_ids as $id ) {
				$id = (int) $id;
				if ( $id <= 0 || isset( $this->memo[ $id ] ) ) {
					continue;
				}
				$post = wp_cache_get( $id, 'posts' );
				if ( ! is_object( $post ) || ! isset( $post->post_type ) ) {
					// Type not known without a query: read with the next batch, or when its text is asked.
					if ( count( $this->maybe ) < self::MAX_IDS ) {
						$this->maybe[ $id ] = true;
					}
				} elseif ( Uich_L10n_Languages::MEDIA_TYPE === $post->post_type ) {
					$this->media[ $id ]   = true;
					$this->pending[ $id ] = true;
				} else {
					$this->seen[ $id ] = true; // Its meta arrives now: harvested at the next media batch.
				}
			}
			return $check;
		}

		/**
		 * `get_post_metadata`: the translated alt.
		 *
		 * @param mixed  $value   Short-circuit value.
		 * @param int    $post_id Post ID.
		 * @param string $key     Meta key.
		 * @param bool   $single  Single.
		 * @return mixed
		 */
		public function meta( $value, $post_id, $key = '', $single = false ) {
			if ( self::ALT !== $key || null !== $value || $this->reading ) {
				return $value;
			}
			$text = $this->value( (int) $post_id, self::KEY_ALT );
			return '' === $text ? $value : array( $text );
		}

		/**
		 * `wp_get_attachment_caption`.
		 *
		 * @param string $caption Caption.
		 * @param int    $post_id Attachment ID.
		 * @return string
		 */
		public function caption( $caption, $post_id = 0 ) {
			$text = $this->value( (int) $post_id, self::KEY_CAPTION );
			return '' === $text ? $caption : $text;
		}

		/**
		 * `wp_get_attachment_image_attributes` (media.php): an alt or title attribute still equal
		 * to the source text (a theme that built it from the raw post) takes the translation.
		 *
		 * @param array   $attr       Attributes.
		 * @param WP_Post $attachment Attachment.
		 * @return array
		 */
		public function attributes( $attr, $attachment = null ) {
			if ( ! is_array( $attr ) || ! $attachment instanceof WP_Post ) {
				return $attr;
			}
			$id = (int) $attachment->ID;
			if ( isset( $attr['title'] ) && is_string( $attr['title'] ) && $attr['title'] === $attachment->post_title ) {
				$text = $this->value( $id, self::KEY_TITLE );
				if ( '' !== $text ) {
					$attr['title'] = $text;
				}
			}
			if ( isset( $attr['alt'] ) && is_string( $attr['alt'] ) && '' !== $attr['alt'] ) {
				$text = $this->value( $id, self::KEY_ALT );
				if ( '' !== $text && $attr['alt'] !== $text && trim( wp_strip_all_tags( $this->raw_alt( $id ) ) ) === $attr['alt'] ) {
					$attr['alt'] = $text;
				}
			}
			return $attr;
		}

		/**
		 * `the_title` of an attachment this request already knows (no lookup for other posts).
		 *
		 * @param string $title Title.
		 * @param int    $id    Post ID.
		 * @return string
		 */
		public function title( $title, $id = 0 ) {
			$id = (int) $id;
			if ( $id <= 0 || ! isset( $this->media[ $id ] ) ) {
				return $title;
			}
			$text = $this->value( $id, self::KEY_TITLE );
			return '' === $text ? $title : $text; // Plain text (stored through Uich_L10n_Text), like a stored title.
		}

		/**
		 * One unit of an attachment ('' when none); reads the attachment's units when needed.
		 *
		 * @param int    $id  Attachment ID.
		 * @param string $key Unit key.
		 * @return string
		 */
		public function value( $id, $key ) {
			$id = (int) $id;
			if ( $id <= 0 || '' === Uich_L10n_Overlays::lang() ) {
				return '';
			}
			if ( ! isset( $this->memo[ $id ] ) ) {
				$this->load( array( $id ) );
			}
			return isset( $this->memo[ $id ][ $key ] ) ? (string) $this->memo[ $id ][ $key ] : '';
		}

		/**
		 * Read the units of attachments in one query (plus the image IDs harvested from posts
		 * loaded before). Values are handed to the units memo for attachments, so the live editor
		 * and the safety net see them as served.
		 *
		 * @param int[] $ids IDs (attachments, or IDs whose type is not known yet).
		 * @return void
		 */
		private function load( array $ids ) {
			global $wpdb;
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang ) {
				return;
			}
			$ids           = array_merge( $ids, array_keys( $this->pending ), array_keys( $this->maybe ), array_keys( self::$also ), $this->harvest() );
			$this->pending = array();
			$this->maybe   = array();
			self::$also    = array();
			$ids           = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) ), 0, self::MAX_IDS );
			$new           = array();
			foreach ( $ids as $id ) {
				if ( ! isset( $this->memo[ $id ] ) ) {
					$this->memo[ $id ] = array();
					$new[]             = $id;
				}
			}
			if ( ! $new || ! Uich_L10n_Schema::ready() ) {
				return;
			}
			if ( wp_using_ext_object_cache() ) {
				// Each object is one cache read there: only what is known to be an attachment.
				foreach ( $new as $id ) {
					$post = get_post( $id );
					if ( $post instanceof WP_Post && Uich_L10n_Languages::MEDIA_TYPE === $post->post_type ) {
						$this->media[ $id ] = true;
						$this->memo[ $id ]  = Uich_L10n_Units::values( 'post', $id, $lang );
					}
				}
				return;
			}
			$table = Uich_L10n_Schema::units_table();
			$in    = implode( ',', array_fill( 0, count( $new ), '%d' ) );
			++$this->queries;
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					'SELECT u.object_id, u.ukey, u.value, ' . ( Uich_L10n_Schema::current() ? 'u.source' : 'NULL AS source' ) . ", u.state, u.source_hash FROM {$table} u INNER JOIN {$wpdb->posts} p ON ( p.ID = u.object_id AND p.post_type = %s ) WHERE u.object_type = 'post' AND u.lang = %s AND u.object_id IN ({$in})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tables from the schema / $wpdb; fixed column literal; one %d per ID.
					array_merge( array( Uich_L10n_Languages::MEDIA_TYPE, $lang ), $new )
				),
				ARRAY_A
			);
			$all  = array(); // Every state, for the safety net's owned texts (Uich_L10n_Overlay_Posts::owned_rows()).
			foreach ( (array) $rows as $row ) {
				$id                 = (int) $row['object_id'];
				$this->media[ $id ] = true;
				$all[ $id ][]       = array(
					'source_hash' => (string) $row['source_hash'],
					'state'       => (string) $row['state'],
					'value'       => (string) $row['value'],
					'source'      => $row['source'],
				);
				if ( ! in_array( (string) $row['state'], Uich_L10n_Units::VISIBLE, true ) ) {
					if ( ! isset( $this->memo[ $id ] ) ) {
						$this->memo[ $id ] = array();
					}
					continue;
				}
				if ( Uich_L10n_Units::shown( $row ) ) { // The render gate.
					$this->memo[ $id ][ (string) $row['ukey'] ] = (string) $row['value'];
				} elseif ( ! isset( $this->memo[ $id ] ) ) {
					$this->memo[ $id ] = array();
				}
			}
			foreach ( $new as $id ) {
				if ( isset( $this->media[ $id ] ) ) {
					// Every visible unit of an attachment (the join keeps other posts out).
					Uich_L10n_Units::prime( 'post', $id, $lang, $this->memo[ $id ] );
					if ( class_exists( 'Uich_L10n_Overlay_Posts' ) ) {
						Uich_L10n_Overlay_Posts::note_rows( $id, $lang, isset( $all[ $id ] ) ? $all[ $id ] : array() );
					}
				}
			}
		}

		/**
		 * Image IDs the posts loaded so far point at: featured image, UiChemy Custom Fields values
		 * and plain numeric field values (ACF, JetEngine). Unknown IDs cost nothing: the query
		 * only returns attachments. Each post is read once, from the meta cache (no query).
		 *
		 * @return int[]
		 */
		private function harvest() {
			$out = array();
			foreach ( array_keys( $this->seen ) as $post_id ) {
				$meta = wp_cache_get( $post_id, 'post_meta' );
				if ( ! is_array( $meta ) ) {
					continue; // Not loaded yet: kept for the next batch.
				}
				unset( $this->seen[ $post_id ] );
				foreach ( $meta as $key => $rows ) {
					$key = (string) $key;
					if ( '_product_image_gallery' === $key ) {
						// WooCommerce product gallery: comma-separated attachment IDs.
						foreach ( (array) $rows as $raw ) {
							foreach ( explode( ',', (string) $raw ) as $part ) {
								if ( '' !== $part && strlen( $part ) <= 19 && ctype_digit( $part ) ) {
									$out[] = (int) $part;
								}
							}
						}
						continue;
					}
					if ( '' === $key || ( '_' === $key[0] && '_thumbnail_id' !== $key && 0 !== strpos( $key, '_uichemy_gf_' ) ) ) {
						continue;
					}
					foreach ( (array) $rows as $raw ) {
						if ( is_string( $raw ) && '' !== $raw && strlen( $raw ) <= 19 && ctype_digit( $raw ) ) {
							$out[] = (int) $raw;
						}
					}
				}
				if ( count( $out ) >= self::MAX_IDS ) {
					break;
				}
			}
			return $out;
		}

		/**
		 * The stored alt (source text), bypassing this overlay.
		 *
		 * @param int $id Attachment ID.
		 * @return string
		 */
		private function raw_alt( $id ) {
			$this->reading = true;
			try {
				return (string) get_post_meta( (int) $id, self::ALT, true );
			} finally {
				$this->reading = false;
			}
		}
	}
}
