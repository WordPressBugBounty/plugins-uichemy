<?php
/**
 * UiChemy Multilingual: per-language element overrides (one page for every language).
 *
 * A Composer image can show another image or be hidden in one language (named
 * by the library image it shows); a Composer element can link to another
 * address or be hidden (named by its text); a whole Composer section can be
 * hidden; the image of a Gutenberg `core/image` or `core/cover` block can be
 * replaced or hidden. Nothing is written into the markup to name an element:
 *
 *     ovr:img:{attachment}@src      every Composer image of the page showing {attachment}:
 *     ovr:img:{attachment}@hide     another library image (src rebuilt), or hidden
 *     ovr:img:{place}@src|hide      one place of it only, "{attachment}-{n}-{section}": the n-th time
 *                                   (0-based) that image shows in that section (image_places(); section =
 *                                   6 hex of its uid, section_place()); it wins over the line above there,
 *                                   and only in the page's own sections, never in a header or footer
 *     ovr:t:{text}@href             every Composer element whose text is {text} (the name of its
 *     ovr:t:{text}@hide             text unit, `t:{text}`): its link goes to another address on this
 *                                   site, or it is hidden
 *     ovr:{uid}:_section@hide       "1": the whole section (`_section` is reserved)
 *     ovr:wp-img:{attachment}@src     the image of every core/image and core/cover block of
 *     ovr:wp-img:{attachment}@hide    the page that shows attachment {attachment}
 *     ovr:wp-img:{attachment}-{n}@src  the image of one such block: the nth (from 0) block of
 *     ovr:wp-img:{attachment}-{n}@hide the page showing that image; it wins over the one above
 *
 * images() lists what a page shows that can be replaced, for the Translations editor
 * and the `multilingual` ability (translate { task: "image" }).
 *
 * Stored as units of the page (state `human`, engine `override`) in that
 * language only: never extracted, so never sent to an engine, never marked
 * stale and never pruned (Uich_L10n_Sync::prune() skips `ovr:`). Values are
 * validated here, at save, and checked again at render. Set through REST
 * (`POST uichemy/v1/l10n/override`, IDs only; the live editor uses it) or
 * WP-CLI (`wp uichemy l10n override`). Who may set one: a user who can edit
 * the page and its translations (Uich_L10n_Admin_Objects::can_edit()); an
 * image must be one the user can read. Pages (one post for every language)
 * and products (overlay objects) have overrides; a section inside a template
 * stores its overrides on the page it shows (Uich_L10n_Overlay_Templates::owner_post()).
 *
 * Image alt: a replaced image takes the new image's alt in that language (its
 * attachment's translated alt) unless a person wrote its alt in that language
 * (unit `t:{hash}@alt` in state human); a block image takes it
 * when the block showed its old image's own alt (or none).
 *
 * Live editor (edit mode only, never cached): hidden elements stay in the page
 * with `data-uich-hidden`, replaced images and links carry their source value in
 * `data-uich-src0` / `data-uich-srcset0` / `data-uich-href0` and the override in
 * `data-uich-ov-src` / `data-uich-ov-href`, block images carry `data-uich-o`
 * (their override handle). Visitors never get hidden markup.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Overrides' ) ) {

	/**
	 * Element overrides.
	 */
	class Uich_L10n_Overrides {

		/**
		 * Engine marker of an override unit.
		 */
		const ENGINE = 'override';

		/**
		 * Element key that names a whole section (hide only).
		 */
		const SECTION = '_section';

		/**
		 * Handle of Composer images; the key is the attachment ID the page shows.
		 */
		const SECTION_IMAGE = 'img';

		/**
		 * Handle of Composer elements named by their text; the key is self::handle() of it.
		 */
		const TEXT = 't';

		/**
		 * Section uid of block images (core/image, core/cover); the key is the source attachment ID.
		 */
		const BLOCK_IMAGE = 'wp-img';

		/**
		 * Blocks whose image can be replaced or hidden per language.
		 */
		const BLOCKS = array( 'core/image', 'core/cover' );

		/**
		 * Memo: "{post}:{lang}" => unit key => state (alt follow).
		 *
		 * @var array<string,array<string,string>>
		 */
		private static $states = array();

		/**
		 * Memo of text_map(): "{post}:{lang}" => plain-text name => text unit hash.
		 *
		 * @var array<string,array<string,string>>
		 */
		private static $text_maps = array();

		/**
		 * Memo: "{post}:{lang}" => normalized alt a person wrote => true.
		 *
		 * @var array<string,array<string,bool>>
		 */
		private static $human_alts = array();

		/**
		 * Memo of attachment_of(): "{src}|{class}" => attachment ID (0 when none).
		 *
		 * @var array<string,int>
		 */
		private static $attachments = array();

		/**
		 * Whether a section rendering now belongs to the post $post: always on a single
		 * post or page (its header and footer included) and in REST or AJAX renders; on
		 * an archive, search or home listing only inside the loop, where the current post is
		 * the item being shown (WordPress points the global post at the first item
		 * before the loop starts, so a header there would otherwise take its overrides).
		 *
		 * @param int $post Post ID.
		 * @return bool
		 */
		private static function shows_post( $post ) {
			if ( (int) $post <= 0 ) {
				return false;
			}
			if ( wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! did_action( 'wp' ) ) {
				return true;
			}
			return is_singular() || in_the_loop();
		}

		/**
		 * One place of a Composer image, named with its section: "{attachment}-{n}-{section}"
		 * (n from Uich_L10n_Section_Units::image_places(), counted in that section; section =
		 * 6 hex of its uid), so a choice made for one place never reaches the same image in
		 * another section.
		 *
		 * @param string $place "{attachment}-{n}".
		 * @param string $uid   Section uid.
		 * @return string
		 */
		public static function section_place( $place, $uid ) {
			return (string) $place . '-' . substr( md5( (string) $uid ), 0, 6 );
		}

		/**
		 * Whether a section rendering now is the post's own content: outside a template, or
		 * in the post content a template prints. A header or footer template (any template's
		 * own sections) is not: one-place choices of the page never reach it.
		 *
		 * @param int $template_id Template rendering (0 outside one).
		 * @return bool
		 */
		private static function own_section( $template_id ) {
			if ( (int) $template_id <= 0 ) {
				return true;
			}
			return class_exists( 'UiChemy_Template_Render' ) && method_exists( 'UiChemy_Template_Render', 'current_rendering_template' )
				&& 0 === (int) UiChemy_Template_Render::current_rendering_template();
		}

		/**
		 * Hook in.
		 *
		 * @return void
		 */
		public static function init() {
			add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
			add_action( 'uichemy/l10n/render_dom', array( __CLASS__, 'render_dom' ), 20, 3 );
			add_filter( 'render_block', array( __CLASS__, 'render_block' ), 20, 2 );
			add_filter( 'the_content', array( __CLASS__, 'restart_places' ), 0 ); // Each rendering of a post counts its image blocks from 0.
		}

		/**
		 * Image blocks rendered so far for each post, by attachment (render_block()).
		 *
		 * @var array<int,array<int,int>>
		 */
		private static $rendered = array();

		/**
		 * A post starts rendering: its image blocks are counted from the first again.
		 *
		 * @param string $content Content.
		 * @return string
		 */
		public static function restart_places( $content ) {
			$post = (int) get_the_ID();
			if ( $post > 0 ) {
				unset( self::$rendered[ $post ] );
			}
			return $content;
		}

		/**
		 * The place name of the nth (from 0) block showing an image: `{attachment}-{n}`.
		 *
		 * @param int $att Attachment ID.
		 * @param int $n   Which block of that image.
		 * @return string
		 */
		public static function block_place( $att, $n ) {
			return (int) $att . '-' . (int) $n;
		}

		/**
		 * The image blocks of block content as places, in document order: { att, place, block }.
		 *
		 * @param string $content Block content.
		 * @return array[]
		 */
		public static function block_places( $content ) {
			$out  = array();
			$seen = array();
			foreach ( self::image_blocks( (string) $content ) as $block ) {
				$att          = (int) $block['attrs']['id'];
				$n            = isset( $seen[ $att ] ) ? $seen[ $att ] : 0;
				$seen[ $att ] = $n + 1;
				$out[]        = array(
					'att'   => $att,
					'place' => self::block_place( $att, $n ),
					'block' => $block,
				);
			}
			return $out;
		}

		/**
		 * The override row base of one block image place: its own when it has one, else the
		 * one for every block of that image.
		 *
		 * @param array<string,string> $values A language's units.
		 * @param string               $place  `{attachment}-{n}`.
		 * @param int                  $att    Attachment ID.
		 * @return string `ovr:wp-img:…@`
		 */
		private static function block_base( array $values, $place, $att ) {
			$own = 'ovr:' . self::BLOCK_IMAGE . ':' . $place . '@';
			if ( isset( $values[ $own . 'src' ] ) || isset( $values[ $own . 'hide' ] ) ) {
				return $own;
			}
			return 'ovr:' . self::BLOCK_IMAGE . ':' . (int) $att . '@';
		}

		/**
		 * Whether a post can have overrides: a page type (one post for every
		 * language) or an overlay object with its own content (products).
		 *
		 * @param int|WP_Post $post Post.
		 * @return bool
		 */
		public static function supports( $post ) {
			$post = get_post( $post );
			if ( ! $post instanceof WP_Post ) {
				return false;
			}
			if ( Uich_L10n_Overlay_Posts::is_overlay( $post ) ) {
				return true;
			}
			$never = array( Uich_L10n_Languages::MEDIA_TYPE, 'uichemy_template', 'nav_menu_item', 'product_variation', 'elementor_library' );
			return ! in_array( $post->post_type, $never, true ) && 'overlay' === Uich_L10n_Languages::mode_for_post_type( $post->post_type );
		}

		/**
		 * A validated override value, or why it is refused.
		 *
		 * @param string $attr    src | href | hide.
		 * @param mixed  $raw     Value given.
		 * @param int    $user_id Acting user (0 = no read check: render, WP-CLI).
		 * @return string|WP_Error
		 */
		public static function validate( $attr, $raw, $user_id = 0 ) {
			if ( 'hide' === $attr ) {
				return '1';
			}
			if ( 'src' === $attr ) {
				$id = is_scalar( $raw ) && ctype_digit( (string) $raw ) ? (int) $raw : 0;
				if ( $id <= 0 || 'attachment' !== get_post_type( $id ) || ! wp_attachment_is_image( $id ) ) {
					return new WP_Error( 'uich_l10n_override_src', __( 'Choose an image from this site\'s media library.', 'uichemy' ) );
				}
				if ( (int) $user_id > 0 && ! user_can( (int) $user_id, 'read_post', $id ) ) {
					return new WP_Error( 'uich_l10n_override_src', __( 'You cannot use this image.', 'uichemy' ), array( 'status' => 403 ) );
				}
				return (string) $id;
			}
			if ( 'href' === $attr ) {
				// Normalised the way browsers read an address before it is checked:
				// control characters (tab, newline) dropped, backslashes are slashes.
				// "/\\evil.example" and "/<TAB>/evil.example" are "//evil.example".
				$url = is_string( $raw ) ? str_replace( '\\', '/', (string) preg_replace( '/[\x00-\x1F\x7F]+/', '', trim( $raw ) ) ) : '';
				if ( 0 === strpos( $url, '//' ) ) {
					// Protocol-relative: allowed for this site only, stored as its path.
					$parts = wp_parse_url( 'http:' . $url );
					if ( ! is_array( $parts ) || ! self::same_site( 'http:' . $url, true ) ) {
						return self::href_error();
					}
					$url = '/' . ltrim( isset( $parts['path'] ) ? (string) $parts['path'] : '', '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' ) . ( isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '' );
				}
				if ( '' === $url ) {
					return new WP_Error( 'uich_l10n_override_href', __( 'Enter an address.', 'uichemy' ) );
				}
				if ( '/' === $url[0] && ( ! isset( $url[1] ) || '/' !== $url[1] ) ) {
					$clean = esc_url_raw( $url, array( 'http', 'https' ) );
					return '' !== $clean && '/' === $clean[0] && ( ! isset( $clean[1] ) || '/' !== $clean[1] ) && false === strpos( $clean, '\\' ) ? $clean : self::href_error();
				}
				$clean = esc_url_raw( $url, array( 'http', 'https' ) );
				if ( '' === $clean || ! self::same_site( $clean ) ) {
					return self::href_error();
				}
				return $clean;
			}
			return new WP_Error( 'uich_l10n_override_attr', 'Override one of src, href, hide.' );
		}

		/**
		 * Whether an absolute address is on this site: same host and same port
		 * (another port is another application). A scheme's own port
		 * (80, 443) counts as none; a protocol-relative address takes the
		 * site's scheme.
		 *
		 * @param string $url      Absolute address.
		 * @param bool   $relative It was protocol-relative ("//host/…").
		 * @return bool
		 */
		private static function same_site( $url, $relative = false ) {
			$parts = wp_parse_url( (string) $url );
			$home  = wp_parse_url( Uich_L10n_Links_Filter::raw_home() );
			if ( ! is_array( $parts ) || ! is_array( $home ) || empty( $parts['host'] ) || empty( $home['host'] ) || 0 !== strcasecmp( (string) $parts['host'], (string) $home['host'] ) ) {
				return false;
			}
			$port        = static function ( array $p, $scheme ) {
				$own = 'https' === strtolower( (string) $scheme ) ? 443 : 80;
				return isset( $p['port'] ) && (int) $p['port'] !== $own ? (int) $p['port'] : 0; // 0: the scheme's own port (http and https of one site agree).
			};
			$home_scheme = isset( $home['scheme'] ) ? (string) $home['scheme'] : 'http';
			$scheme      = $relative || empty( $parts['scheme'] ) ? $home_scheme : (string) $parts['scheme'];
			return $port( $parts, $scheme ) === $port( $home, $home_scheme );
		}

		/**
		 * The refusal of an address.
		 *
		 * @return WP_Error
		 */
		private static function href_error() {
			return new WP_Error( 'uich_l10n_override_href', __( 'Use an address on this site (https://… or a path that starts with /).', 'uichemy' ) );
		}

		/**
		 * Store (or remove, with a null value) an override in one language.
		 *
		 * @param int    $post_id Page (or product) ID.
		 * @param string $lang    Secondary language.
		 * @param string $uid     Section uid, or `wp-img` for a block image.
		 * @param string $key     Attachment ID or `{attachment}-{n}` place (img, wp-img), text hash (t), or `_section`.
		 * @param string $attr    src | href | hide.
		 * @param mixed  $raw     Value (null removes it).
		 * @param int    $user_id Acting user (0 = WP-CLI without --user).
		 * @return true|WP_Error
		 */
		public static function set( $post_id, $lang, $uid, $key, $attr, $raw, $user_id ) {
			global $wpdb;
			$post_id = (int) $post_id;
			$post    = get_post( $post_id );
			$key     = strtolower( (string) $key );
			$ukey    = 'ovr:' . $uid . ':' . $key . '@' . $attr;
			if ( ! $post || ! self::supports( $post ) ) {
				return new WP_Error( 'uich_l10n_override_post', 'Not a translated page.' );
			}
			if ( ! Uich_L10n_Languages::is_secondary( (string) $lang ) ) {
				return new WP_Error( 'uich_l10n_lang', 'Unknown language.' );
			}
			if ( null === Uich_L10n_Unit_Key::parse( $ukey ) ) {
				return new WP_Error( 'uich_l10n_override_key', 'Invalid section uid or element key.' );
			}
			if ( ( self::SECTION_IMAGE === (string) $uid && ( ! preg_match( '/^\d+(?:-\d+-[0-9a-f]{6})?$/D', $key ) || 'href' === $attr ) )
				|| ( self::TEXT === (string) $uid && ( ! preg_match( '/^[0-9a-f]{12}$/D', $key ) || 'src' === $attr ) ) ) {
				return new WP_Error( 'uich_l10n_override_key', 'A Composer image can be replaced or hidden; a Composer element can be linked elsewhere or hidden.' );
			}
			if ( ( self::SECTION === $key && 'hide' !== $attr ) || ( self::BLOCK_IMAGE === (string) $uid && ( ! preg_match( '/^\d+(?:-\d+)?$/D', $key ) || 'href' === $attr ) )
 ) {
				return new WP_Error( 'uich_l10n_override_key', 'A section can only be hidden; a block image can be replaced or hidden.' );
			}
			if ( $user_id > 0 && ( ! user_can( (int) $user_id, 'edit_post', $post_id ) ) ) {
				return new WP_Error( 'uich_l10n_forbidden', 'You cannot edit this post.', array( 'status' => 403 ) );
			}
			if ( null === $raw ) {
				Uich_L10n_Units::delete_keys( 'post', $post_id, array( $ukey ), (string) $lang ); // This language only.
				Uich_L10n_Units::flush( 'post', $post_id, (string) $lang );
				self::purge( $post_id, (string) $lang );
				return true;
			}
			$value = self::validate( (string) $attr, $raw, (int) $user_id );
			if ( is_wp_error( $value ) ) {
				return $value;
			}
			if ( ! self::element_exists( $post_id, (string) $uid, $key ) ) {
				return new WP_Error( 'uich_l10n_override_element', 'No such image, element or section on the source page.' );
			}
			if ( ! Uich_L10n_Units::put_human( 'post', $post_id, (string) $lang, $ukey, $value, '', (int) $user_id ) ) {
				return new WP_Error( 'uich_l10n_override_store', 'Could not store the override.' );
			}
			$table = Uich_L10n_Schema::units_table();
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET engine = %s WHERE object_type = 'post' AND object_id = %d AND lang = %s AND ukey = %s", self::ENGINE, $post_id, (string) $lang, $ukey ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			Uich_L10n_Units::flush( 'post', $post_id, (string) $lang );
			self::purge( $post_id, (string) $lang );
			return true;
		}

		/**
		 * Tell page caches that the page changed in one language (a product's own address there too).
		 *
		 * @param int    $post_id Post ID.
		 * @param string $lang    Language code.
		 * @return void
		 */
		private static function purge( $post_id, $lang ) {
			$also = class_exists( 'Uich_L10n_Live_Tools' ) ? array( Uich_L10n_Live_Tools::address( (int) $post_id, (string) $lang ) ) : array();
			Uich_L10n_Overlay_Posts::purge( (int) $post_id, (string) $lang, $also );
		}

		/**
		 * Whether the source page has the element an override names: a Composer
		 * image showing attachment `$key` (uid `img`), a Composer element whose text
		 * is `$key` (uid `t`), the Composer section `$uid` (key `_section`), or a
		 * core/image or core/cover block of the page showing attachment `$key` (uid `wp-img`).
		 *
		 * @param int    $post_id Post ID.
		 * @param string $uid     Section uid.
		 * @param string $key     Element key.
		 * @return bool
		 */
		public static function element_exists( $post_id, $uid, $key ) {
			if ( '' === (string) $uid || '' === (string) $key ) {
				return false;
			}
			/**
			 * Short-circuits the source check of an override's element (null = check).
			 *
			 * @param bool|null $exists  Verdict.
			 * @param int       $post_id Post ID.
			 * @param string    $uid     Section uid.
			 * @param string    $key     Element key.
			 */
			$pre = apply_filters( 'uichemy/l10n/override_element_exists', null, (int) $post_id, (string) $uid, (string) $key );
			if ( null !== $pre ) {
				return (bool) $pre;
			}
			if ( self::BLOCK_IMAGE === (string) $uid ) {
				$content = (string) get_post_field( 'post_content', (int) $post_id, 'raw' );
				if ( ctype_digit( (string) $key ) ) {
					return in_array( (int) $key, self::block_images( $content ), true );
				}
				return in_array( (string) $key, wp_list_pluck( self::block_places( $content ), 'place' ), true );
			}
			if ( ! class_exists( 'Uich_L10n_Document' ) ) {
				return false;
			}
			// Builder drivers and Composer builder documents, one reader.
			$html = Uich_L10n_Document::html_by_uid( (int) $post_id );
			if ( self::SECTION_IMAGE === (string) $uid ) {
				foreach ( $html as $section => $one ) {
					if ( ctype_digit( (string) $key ) ? in_array( (int) $key, self::section_images( (string) $one ), true ) : in_array( (string) $key, self::places_of( (string) $one, (string) $section ), true ) ) {
						return true; // The image, or that place of it (`{attachment}-{n}-{section}`).
					}
				}
				return false;
			}
			if ( self::TEXT === (string) $uid ) {
				foreach ( $html as $one ) {
					if ( in_array( strtolower( (string) $key ), self::handles( (string) $one ), true ) ) {
						return true;
					}
				}
				return false;
			}
			return isset( $html[ (string) $uid ] ) && self::SECTION === strtolower( (string) $key );
		}

		/**
		 * The places of a section's library images, named with the section (self::section_place()).
		 *
		 * @param string $html Section markup.
		 * @param string $uid  Section uid.
		 * @return string[] In document order.
		 */
		public static function places_of( $html, $uid ) {
			$out = array();
			if ( class_exists( 'Uich_L10n_Section_Units' ) ) {
				foreach ( Uich_L10n_Section_Units::image_places( (string) $html ) as $one ) {
					if ( '' !== $one['place'] ) {
						$out[] = self::section_place( $one['place'], $uid );
					}
				}
			}
			return $out;
		}

		/**
		 * The name of an element's plain text, to find it in a rendered section
		 * (12 hex of its plain text; self::text_map() relates it to a text unit).
		 *
		 * @param string $text Text (tags stripped).
		 * @return string '' for no text.
		 */
		public static function handle( $text ) {
			$text = Uich_L10n_Hash::normalize( html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			return '' === $text ? '' : Uich_L10n_Unit_Key::text_hash( $text );
		}

		/**
		 * The names of a section's texts (the hash of each text unit, `t:{hash}`).
		 *
		 * @param string $html Section markup.
		 * @return string[]
		 */
		public static function handles( $html ) {
			$out = array();
			if ( ! class_exists( 'Uich_L10n_Section_Units' ) ) {
				return $out;
			}
			foreach ( Uich_L10n_Section_Units::occurrences( Uich_L10n_Section_Units::read( (string) $html ) ) as $o ) {
				$p = '' === $o['attr'] ? Uich_L10n_Unit_Key::parse( $o['key'] ) : null;
				if ( $p ) {
					$out[ $p['key'] ] = $p['key'];
				}
			}
			return array_values( $out );
		}

		/**
		 * Plain-text name (self::handle()) => text unit hash, for the texts of a page in a
		 * language: each text as the original reads and as the language reads, so an element
		 * is found in a rendered section whether its text is translated there or not.
		 *
		 * @param int    $post Post ID.
		 * @param string $lang Language code.
		 * @return array<string,string>
		 */
		private static function text_map( $post, $lang ) {
			$memo = (int) $post . ':' . $lang;
			if ( isset( self::$text_maps[ $memo ] ) ) {
				return self::$text_maps[ $memo ];
			}
			$out = array();
			foreach ( Uich_L10n_Units::rows( 'post', (int) $post, (string) $lang ) as $row ) {
				if ( ! preg_match( '/^t:([0-9a-f]{12})(?:~[0-9a-f]{8})?$/D', (string) $row['ukey'], $m ) ) {
					continue;
				}
				foreach ( array( isset( $row['source'] ) ? (string) $row['source'] : '', in_array( $row['state'], Uich_L10n_Units::VISIBLE, true ) ? (string) $row['value'] : '' ) as $text ) {
					$h = self::handle( $text );
					if ( '' !== $h && ! isset( $out[ $h ] ) ) {
						$out[ $h ] = $m[1];
					}
				}
			}
			self::$text_maps[ $memo ] = $out;
			return $out;
		}

		/**
		 * The library images a section's markup shows (attachment IDs, in order, once each).
		 *
		 * @param string $html Section markup.
		 * @return int[]
		 */
		public static function section_images( $html ) {
			$out  = array();
			$tags = new WP_HTML_Tag_Processor( (string) $html );
			while ( $tags->next_tag( 'img' ) ) {
				$att = self::attachment_of( (string) $tags->get_attribute( 'src' ), (string) $tags->get_attribute( 'class' ) );
				if ( $att > 0 ) {
					$out[ $att ] = $att;
				}
			}
			return array_values( $out );
		}

		/**
		 * The attachment IDs of the core/image and core/cover blocks in block content (nested too).
		 *
		 * @param string $content Block content.
		 * @return int[]
		 */
		public static function block_images( $content ) {
			$out = array();
			foreach ( self::image_blocks( $content ) as $block ) {
				$out[] = (int) $block['attrs']['id'];
			}
			return array_values( array_unique( $out ) );
		}

		/**
		 * The core/image and core/cover blocks of block content that show a library image
		 * (nested too), in document order.
		 *
		 * @param string $content Block content.
		 * @return array[] Parsed blocks.
		 */
		public static function image_blocks( $content ) {
			$out  = array();
			$walk = function ( array $blocks ) use ( &$walk, &$out ) {
				foreach ( $blocks as $block ) {
					if ( isset( $block['blockName'] ) && in_array( $block['blockName'], self::BLOCKS, true ) && ! empty( $block['attrs']['id'] ) ) {
						$out[] = $block;
					}
					if ( ! empty( $block['innerBlocks'] ) ) {
						$walk( $block['innerBlocks'] );
					}
				}
			};
			if ( false !== strpos( (string) $content, '<!-- wp:' ) ) {
				$walk( parse_blocks( (string) $content ) );
			}
			return $out;
		}

		/**
		 * The images a page shows that can be replaced or hidden in a language, in document
		 * order: Composer library images (one per image), and core/image and
		 * core/cover blocks (by block key when they have one, else by attachment). Each:
		 * { uid, key, where: section|block, attachment (0 when not from the library), src
		 * (a small preview), alt, overrides: { lang: { src?: id, hide?: true } } }.
		 *
		 * @param int      $post_id Post ID.
		 * @param string[] $langs   Languages whose overrides to read.
		 * @return array[]
		 */
		public static function images( $post_id, array $langs = array() ) {
			$post_id = (int) $post_id;
			$out     = array();
			if ( $post_id <= 0 || ! self::supports( $post_id ) ) {
				return $out;
			}
			$builder = class_exists( 'Uich_L10n_Document' ) ? Uich_L10n_Document::builder( $post_id ) : '';
			if ( class_exists( 'Uich_L10n_Document' ) && Uich_L10n_Document::readable( $builder ) ) {
				$seen   = array();
				$places = array(); // attachment => its places, each { key, section, alt }.
				foreach ( Uich_L10n_Document::html_by_uid( $post_id ) as $uid => $html ) {
					$tags = new WP_HTML_Tag_Processor( (string) $html );
					$n    = array();
					while ( $tags->next_tag( 'img' ) ) {
						$src = (string) $tags->get_attribute( 'src' );
						$att = self::attachment_of( $src, (string) $tags->get_attribute( 'class' ) );
						if ( $att <= 0 ) {
							continue; // Only library images can be replaced.
						}
						$i                = isset( $n[ $att ] ) ? $n[ $att ] : 0;
						$n[ $att ]        = $i + 1;
						$places[ $att ][] = array(
							'key'     => self::section_place( Uich_L10n_Section_Units::place_key( $att, $i ), (string) $uid ),
							'section' => (string) $uid,
							'alt'     => (string) $tags->get_attribute( 'alt' ),
						);
						if ( isset( $seen[ $att ] ) ) {
							continue; // One "every place" handle per image.
						}
						$seen[ $att ] = true;
						$url          = wp_get_attachment_image_url( $att, 'medium' );
						$out[]        = array(
							'uid'        => self::SECTION_IMAGE,
							'key'        => (string) $att,
							'where'      => 'section',
							'attachment' => $att,
							'src'        => $url ? (string) $url : $src,
							'alt'        => (string) $tags->get_attribute( 'alt' ),
						);
					}
				}
				// An image shown more than once: each place can be chosen on its own too.
				$with = array();
				foreach ( $out as $image ) {
					$with[] = $image;
					$att    = (int) $image['attachment'];
					if ( empty( $places[ $att ] ) || count( $places[ $att ] ) < 2 ) {
						continue;
					}
					foreach ( $places[ $att ] as $one ) {
						$with[] = array(
							'uid'        => self::SECTION_IMAGE,
							'key'        => $one['key'],
							'where'      => 'section-place',
							'section'    => $one['section'],
							'attachment' => $att,
							'src'        => $image['src'],
							'alt'        => $one['alt'],
						);
					}
				}
				$out = $with;
			}
			if ( 'elementor' !== $builder && 'bricks' !== $builder && ( ! class_exists( 'Uich_L10n_Document' ) || Uich_L10n_Document::CB !== $builder ) ) {
				foreach ( self::block_places( (string) get_post_field( 'post_content', $post_id, 'raw' ) ) as $one ) {
					$block = $one['block'];
					$att   = (int) $one['att'];
					$url   = wp_get_attachment_image_url( $att, 'medium' );
					$out[] = array(
						'uid'        => self::BLOCK_IMAGE,
						'key'        => (string) $one['place'], // Each block on its own: the nth block of this image.
						'where'      => 'block',
						'attachment' => $att,
						'src'        => $url ? (string) $url : ( isset( $block['attrs']['url'] ) ? (string) $block['attrs']['url'] : '' ),
						'alt'        => self::attachment_alt( $att, '' ),
					);
				}
			}
			$values = array();
			foreach ( $langs as $lang ) {
				foreach ( Uich_L10n_Units::rows( 'post', $post_id, (string) $lang ) as $row ) {
					if ( 0 === strpos( (string) $row['ukey'], 'ovr:' ) && in_array( $row['state'], Uich_L10n_Units::VISIBLE, true ) ) {
						$values[ (string) $lang ][ (string) $row['ukey'] ] = (string) $row['value'];
					}
				}
			}
			foreach ( $out as $i => $image ) {
				$over = array();
				foreach ( $langs as $lang ) {
					$base = 'ovr:' . $image['uid'] . ':' . $image['key'] . '@';
					if ( self::BLOCK_IMAGE === $image['uid'] && isset( $values[ $lang ] ) ) {
						$base = self::block_base( $values[ $lang ], (string) $image['key'], (int) $image['attachment'] ); // Its own, else every block's.
					}
					$one  = array();
					if ( isset( $values[ $lang ][ $base . 'src' ] ) && ctype_digit( $values[ $lang ][ $base . 'src' ] ) ) {
						$one['src'] = (int) $values[ $lang ][ $base . 'src' ];
						$url        = wp_get_attachment_image_url( $one['src'], 'medium' );
						$one['url'] = $url ? (string) $url : '';
					}
					if ( isset( $values[ $lang ][ $base . 'hide' ] ) ) {
						$one['hide'] = true;
					}
					if ( $one ) {
						$over[ (string) $lang ] = $one;
					}
				}
				$out[ $i ]['overrides'] = (object) $over;
			}
			return $out;
		}

		/**
		 * Block content as the block editor shows it in a language: each image block whose
		 * image is replaced there shows the replacement (its block key's override, else the
		 * one for every block of that image). Hidden images stay in the content: the editor
		 * would otherwise delete them from the page on the next save.
		 *
		 * @param string $content Block content (the page's, with its text in the language).
		 * @param int    $post_id Post ID.
		 * @param string $lang    Language code.
		 * @return string
		 */
		public static function images_in( $content, $post_id, $lang ) {
			if ( false === strpos( (string) $content, '<!-- wp:' ) || ! Uich_L10n_Languages::is_secondary( (string) $lang ) ) {
				return (string) $content;
			}
			$values = array();
			foreach ( Uich_L10n_Units::rows( 'post', (int) $post_id, (string) $lang ) as $row ) {
				if ( 0 === strpos( (string) $row['ukey'], 'ovr:' ) && in_array( $row['state'], Uich_L10n_Units::VISIBLE, true ) ) {
					$values[ (string) $row['ukey'] ] = (string) $row['value'];
				}
			}
			if ( ! $values ) {
				return (string) $content;
			}
			$changed = false;
			$seen    = array();
			$blocks  = self::map_images(
				parse_blocks( (string) $content ),
				function ( array $block ) use ( $values, &$changed, &$seen ) {
					$att          = (int) $block['attrs']['id'];
					$n            = isset( $seen[ $att ] ) ? $seen[ $att ] : 0;
					$seen[ $att ] = $n + 1;
					$base         = self::block_base( $values, self::block_place( $att, $n ), $att );
					$to           = isset( $values[ $base . 'src' ] ) ? $values[ $base . 'src' ] : '';
					$to           = '' !== $to ? self::validate( 'src', $to ) : '';
					if ( ! is_string( $to ) || '' === $to || (int) $to === $att ) {
						return $block;
					}
					$changed = true;
					return self::swap( $block, (int) $to );
				}
			);
			return $changed ? serialize_blocks( $blocks ) : (string) $content;
		}

		/**
		 * A save made in a language in the block editor: each image block is the page's, so
		 * an image block showing another image than the page's in its place gets the page's
		 * image back. Each image block is paired with its place on the page (in order when
		 * the editor kept every image block, else by the images shown). Returns the content
		 * with the page's images, and what the save changed by place (an attachment ID, or
		 * null when the page's own image was chosen again where the language shows another).
		 *
		 * @param string $edited  Block content the editor sent.
		 * @param string $source  The page's stored content.
		 * @param int    $post_id Post ID.
		 * @param string $lang    Language code.
		 * @return array{0:string,1:array<string,int|null>} Content, place => attachment ID or null.
		 */
		public static function take_images( $edited, $source, $post_id, $lang ) {
			$own = self::block_places( (string) $source );
			if ( ! $own || false === strpos( (string) $edited, '<!-- wp:' ) || ! self::supports( (int) $post_id ) ) {
				return array( (string) $edited, array() );
			}
			$values = array();
			foreach ( Uich_L10n_Units::rows( 'post', (int) $post_id, (string) $lang ) as $row ) {
				if ( 0 === strpos( (string) $row['ukey'], 'ovr:' . self::BLOCK_IMAGE . ':' ) && in_array( $row['state'], Uich_L10n_Units::VISIBLE, true ) ) {
					$values[ (string) $row['ukey'] ] = (string) $row['value'];
				}
			}
			$shown = array(); // What the editor showed in each place.
			foreach ( $own as $i => $one ) {
				$base        = self::block_base( $values, (string) $one['place'], (int) $one['att'] );
				$to          = isset( $values[ $base . 'src' ] ) ? self::validate( 'src', $values[ $base . 'src' ] ) : '';
				$shown[ $i ] = is_string( $to ) && '' !== $to ? (int) $to : (int) $one['att'];
			}
			$sent = array();
			foreach ( self::image_blocks( (string) $edited ) as $block ) {
				$sent[] = (int) $block['attrs']['id'];
			}
			// Edited block index => place index.
			$pairs = array();
			if ( count( $sent ) === count( $own ) ) {
				$pairs = array_keys( $sent );
			} else {
				$from = 0;
				foreach ( $sent as $e => $att ) {
					for ( $i = $from, $c = count( $own ); $i < $c; $i++ ) {
						if ( $att === $shown[ $i ] || $att === (int) $own[ $i ]['att'] ) {
							$pairs[ $e ] = $i;
							$from        = $i + 1;
							break;
						}
					}
				}
			}
			$changes = array();
			$changed = false;
			$e       = -1;
			$blocks  = self::map_images(
				parse_blocks( (string) $edited ),
				function ( array $block ) use ( $own, $shown, $pairs, &$e, &$changes, &$changed ) {
					++$e;
					if ( ! isset( $pairs[ $e ] ) ) {
						return $block; // A new image block: the page gets it, as any block added in a language.
					}
					$i     = $pairs[ $e ];
					$att   = (int) $block['attrs']['id'];
					$page  = (int) $own[ $i ]['att'];
					$place = (string) $own[ $i ]['place'];
					if ( $att === $page ) {
						if ( $shown[ $i ] !== $page ) {
							$changes[ $place ] = null; // The page's own image chosen again in this language.
						}
						return $block;
					}
					if ( $att !== $shown[ $i ] ) {
						$changes[ $place ] = $att;
					}
					$changed = true;
					return self::swap( $block, $page );
				}
			);
			return array( $changed ? serialize_blocks( $blocks ) : (string) $edited, $changes );
		}

		/**
		 * A Composer section's markup as an editor shows it in a language: each image
		 * replaced there (`ovr:img:{attachment}@src` in $values) shows the replacement.
		 *
		 * @param string $html   Section markup (its text already in the language).
		 * @param string $uid    Section uid (kept for callers).
		 * @param array  $values The language's units (they hold its overrides).
		 * @return string
		 */
		public static function section_images_in( $html, $uid, array $values ) {
			$prefix = 'ovr:' . self::SECTION_IMAGE . ':';
			$any    = false;
			foreach ( $values as $k => $v ) {
				if ( 0 === strpos( (string) $k, $prefix ) && '@src' === substr( (string) $k, -4 ) ) {
					$any = true;
					break;
				}
			}
			if ( ! $any || false === stripos( (string) $html, '<img' ) ) {
				return (string) $html;
			}
			$places = class_exists( 'Uich_L10n_Section_Units' ) ? Uich_L10n_Section_Units::image_places( (string) $html ) : array();
			$tags   = new WP_HTML_Tag_Processor( (string) $html );
			$x      = -1;
			while ( $tags->next_tag( 'img' ) ) {
				++$x;
				$att   = self::source_image( $tags );
				$place = isset( $places[ $x ] ) && '' !== $places[ $x ]['place'] ? self::section_place( $places[ $x ]['place'], (string) $uid ) : '';
				$key   = '' !== $place && isset( $values[ $prefix . $place . '@src' ] ) ? $prefix . $place . '@src' : $prefix . $att . '@src';
				if ( $att <= 0 || ! isset( $values[ $key ] ) ) {
					continue;
				}
				$to = self::validate( 'src', $values[ $key ] );
				if ( is_string( $to ) && '' !== $to ) {
					self::point_img( $tags, (int) $to );
				}
			}
			return $tags->get_updated_html();
		}

		/**
		 * The library image an <img> shows in the source: its editor marker when it has one
		 * (Uich_L10n_Section_Units::mark()), else its own address.
		 *
		 * @param WP_HTML_Tag_Processor $tags Processor at an <img>.
		 * @return int
		 */
		private static function source_image( WP_HTML_Tag_Processor $tags ) {
			$marked = class_exists( 'Uich_L10n_Section_Units' ) ? Uich_L10n_Section_Units::marked_image( $tags->get_attribute( Uich_L10n_Section_Units::MARK ) ) : 0;
			return $marked > 0 ? $marked : self::attachment_of( (string) $tags->get_attribute( 'src' ), (string) $tags->get_attribute( 'class' ) );
		}

		/**
		 * A Composer section saved in a language: an image (marked with the library image it
		 * showed in the source) that now shows another library image is that language's image.
		 * Returns the markup with the page's images back, and per source attachment ID the
		 * attachment ID to store (null: the page's own image was chosen again where the
		 * language had a replacement).
		 *
		 * @param string $edited Markup the editor saved.
		 * @param string $source The page's markup of that section.
		 * @param string $uid    Section uid (kept for callers).
		 * @param array  $values The language's units (its current overrides).
		 * @return array{0:string,1:array<string,int|null>}
		 */
		public static function take_section_images( $edited, $source, $uid, array $values ) {
			if ( false === stripos( (string) $edited, '<img' ) || false === stripos( (string) $source, '<img' ) ) {
				return array( (string) $edited, array() );
			}
			// Each place of the page's images => [ src, srcset, sizes, class ] there (each place
			// keeps its own markup: the same image can show at another size elsewhere).
			$own  = array();
			$seen = array();
			$tags = new WP_HTML_Tag_Processor( (string) $source );
			while ( $tags->next_tag( 'img' ) ) {
				$att = self::attachment_of( (string) $tags->get_attribute( 'src' ), (string) $tags->get_attribute( 'class' ) );
				if ( $att <= 0 ) {
					continue;
				}
				$n            = isset( $seen[ $att ] ) ? $seen[ $att ] : 0;
				$seen[ $att ] = $n + 1;
				$attrs        = array(
					'src'    => $tags->get_attribute( 'src' ),
					'srcset' => $tags->get_attribute( 'srcset' ),
					'sizes'  => $tags->get_attribute( 'sizes' ),
					'class'  => $tags->get_attribute( 'class' ),
				);
				$own[ Uich_L10n_Section_Units::place_key( $att, $n ) ] = $attrs;
				if ( ! isset( $own[ (string) $att ] ) ) {
					$own[ (string) $att ] = $attrs; // A place the marker does not name: the image's first.
				}
			}
			$changes = array();
			$changed = false;
			$tags    = new WP_HTML_Tag_Processor( (string) $edited );
			while ( $tags->next_tag( 'img' ) ) {
				$mark  = class_exists( 'Uich_L10n_Section_Units' ) ? $tags->get_attribute( Uich_L10n_Section_Units::MARK ) : null;
				$from  = class_exists( 'Uich_L10n_Section_Units' ) ? Uich_L10n_Section_Units::marked_image( $mark ) : 0;
				$place = class_exists( 'Uich_L10n_Section_Units' ) ? Uich_L10n_Section_Units::marked_place( $mark ) : '';
				if ( $from <= 0 || ! isset( $own[ (string) $from ] ) ) {
					continue; // An image added in the language: the page gets it, as any element added there.
				}
				$mine_attrs = '' !== $place && isset( $own[ $place ] ) ? $own[ $place ] : $own[ (string) $from ];
				$place      = '' !== $place ? self::section_place( $place, (string) $uid ) : (string) $from;
				$mine       = isset( $values[ 'ovr:' . self::SECTION_IMAGE . ':' . $place . '@src' ] ); // This place has its own image.
				$all   = isset( $values[ 'ovr:' . self::SECTION_IMAGE . ':' . $from . '@src' ] ); // Every place of the image has one.
				$src   = (string) $tags->get_attribute( 'src' );
				$now   = self::attachment_of( $src, (string) $tags->get_attribute( 'class' ) );
				if ( $src === (string) $mine_attrs['src'] || $now === $from ) {
					if ( $all ) {
						$changes[ $place ] = $from; // Here only, the page's own image (its other places keep theirs).
					} elseif ( $mine && $place !== (string) $from ) {
						$changes[ $place ] = null; // The page's own image chosen again here.
					}
					continue;
				}
				if ( $now <= 0 ) {
					continue; // Not a library image: it cannot be a language's image, so the page takes it.
				}
				if ( ! $mine && $all && $now === (int) $values[ 'ovr:' . self::SECTION_IMAGE . ':' . $from . '@src' ] ) {
					// Unchanged: still the image every place of it shows in this language.
				} else {
					$changes[ $place ] = $now; // This place only.
				}
				$changed                   = true;
				foreach ( array( 'src', 'srcset', 'sizes', 'class' ) as $attr ) { // The page keeps its own image.
					if ( null === $mine_attrs[ $attr ] ) {
						$tags->remove_attribute( $attr );
					} else {
						$tags->set_attribute( $attr, (string) $mine_attrs[ $attr ] );
					}
				}
			}
			return array( $changed ? $tags->get_updated_html() : (string) $edited, $changes );
		}

		/**
		 * Store what take_section_images() found for a page.
		 *
		 * @param int                     $post_id Post ID.
		 * @param string                  $lang    Language code.
		 * @param string                  $uid     Section uid (kept for callers).
		 * @param array<string,int|null>  $changes Source attachment ID => attachment ID, or null to remove.
		 * @param int                     $user_id The person.
		 * @return void
		 */
		public static function store_section_images( $post_id, $lang, $uid, array $changes, $user_id ) {
			foreach ( $changes as $from => $att ) {
				self::set( (int) $post_id, (string) $lang, self::SECTION_IMAGE, (string) $from, 'src', null === $att ? null : (int) $att, (int) $user_id );
			}
		}

		/**
		 * The library image an <img> shows, from its address (a resized copy's too). Its
		 * `wp-image-{id}` class counts only when it names the same file: the Composer image
		 * picker changes the address and leaves the old class, so the class alone would name
		 * the image that was there before. 0 when it is not a library image.
		 *
		 * @param string $src   Image address.
		 * @param string $class Its class attribute.
		 * @return int
		 */
		public static function attachment_of( $src, $class ) {
			$src  = (string) $src;
			$memo = $src . '|' . (string) $class;
			if ( isset( self::$attachments[ $memo ] ) ) {
				return self::$attachments[ $memo ];
			}
			if ( count( self::$attachments ) > 2000 ) {
				self::$attachments = array(); // A long run (an import, WP-CLI): keep it small.
			}
			self::$attachments[ $memo ] = self::find_attachment( $src, (string) $class );
			return self::$attachments[ $memo ];
		}

		/**
		 * attachment_of() without the memo.
		 *
		 * @param string $src   Image address.
		 * @param string $class Its class attribute.
		 * @return int
		 */
		private static function find_attachment( $src, $class ) {
			if ( '' !== $src ) {
				$id = (int) attachment_url_to_postid( $src );
				if ( ! $id ) {
					$id = (int) attachment_url_to_postid( (string) preg_replace( '/-\d+x\d+(?=\.[a-z0-9]+(?:\?.*)?$)/i', '', $src ) );
				}
				if ( $id && wp_attachment_is_image( $id ) ) {
					return $id;
				}
			}
			if ( preg_match( '/(?:^|\s)wp-image-(\d+)(?:\s|$)/', (string) $class, $m ) && wp_attachment_is_image( (int) $m[1] ) ) {
				// Only the class's own file (any size of it), or no address to read.
				$file = (string) get_post_meta( (int) $m[1], '_wp_attached_file', true );
				$name = (string) preg_replace( '/\.[a-z0-9]+$/i', '', basename( $file ) );
				$seen = (string) preg_replace( array( '/\?.*$/', '/-\d+x\d+(?=\.[a-z0-9]+$)/i', '/\.[a-z0-9]+$/i' ), '', basename( $src ) );
				if ( '' === $src || ( '' !== $name && $name === $seen ) ) {
					return (int) $m[1];
				}
			}
			return 0;
		}

		/**
		 * Point the current <img> of a tag processor at another library image (its address,
		 * no size set left from the old image, and the `wp-image-{id}` class).
		 *
		 * @param WP_HTML_Tag_Processor $tags Processor at an <img>.
		 * @param int                   $to   Attachment ID.
		 * @return void
		 */
		private static function point_img( WP_HTML_Tag_Processor $tags, $to ) {
			$url = wp_get_attachment_image_url( (int) $to, 'full' );
			if ( ! $url ) {
				return;
			}
			$tags->set_attribute( 'src', (string) $url );
			$tags->remove_attribute( 'srcset' );
			$tags->remove_attribute( 'sizes' );
			$class = (string) $tags->get_attribute( 'class' );
			$class = trim( (string) preg_replace( '/(^|\s)wp-image-\d+(?=\s|$)/', '', $class ) );
			$tags->set_attribute( 'class', trim( $class . ' wp-image-' . (int) $to ) );
		}

		/**
		 * Store the image replacements a save in a language made (take_images()).
		 *
		 * @param int                     $post_id Post ID.
		 * @param string                  $lang    Language code.
		 * @param array<string,int|null>  $changes Place (`{attachment}-{n}`) => attachment ID, or null to remove.
		 * @param int                     $user_id The person.
		 * @return void
		 */
		public static function store_images( $post_id, $lang, array $changes, $user_id ) {
			foreach ( $changes as $place => $att ) {
				self::set( (int) $post_id, (string) $lang, self::BLOCK_IMAGE, (string) $place, 'src', null === $att ? null : (int) $att, (int) $user_id );
			}
		}

		/**
		 * Apply $fn to every core/image and core/cover block that shows a library image
		 * (nested too); the others are kept as they are.
		 *
		 * @param array    $blocks Parsed blocks.
		 * @param callable $fn     function( array $block ): array.
		 * @return array
		 */
		private static function map_images( array $blocks, $fn ) {
			foreach ( $blocks as $i => $block ) {
				if ( isset( $block['blockName'] ) && in_array( $block['blockName'], self::BLOCKS, true ) && ! empty( $block['attrs']['id'] ) ) {
					$block = $fn( $block );
				}
				if ( ! empty( $block['innerBlocks'] ) ) {
					$block['innerBlocks'] = self::map_images( $block['innerBlocks'], $fn );
				}
				$blocks[ $i ] = $block;
			}
			return $blocks;
		}

		/**
		 * An image block showing another library image: its `id` (and a cover's `url`), and
		 * in its markup the image's address, size set and `wp-image-{id}` class.
		 *
		 * @param array $block Parsed core/image or core/cover block.
		 * @param int   $to    Attachment ID.
		 * @return array
		 */
		private static function swap( array $block, $to ) {
			$from = (int) $block['attrs']['id'];
			$size = isset( $block['attrs']['sizeSlug'] ) ? (string) $block['attrs']['sizeSlug'] : 'full';
			$url  = wp_get_attachment_image_url( (int) $to, $size );
			$url  = $url ? (string) $url : (string) wp_get_attachment_url( (int) $to );
			$old  = isset( $block['attrs']['url'] ) ? (string) $block['attrs']['url'] : '';
			$block['attrs']['id'] = (int) $to;
			if ( '' !== $old ) {
				$block['attrs']['url'] = (string) wp_get_attachment_url( (int) $to );
			}
			foreach ( (array) $block['innerContent'] as $c => $piece ) {
				if ( ! is_string( $piece ) || '' === $piece ) {
					continue;
				}
				$tags = new WP_HTML_Tag_Processor( $piece );
				while ( $tags->next_tag() ) {
					$class = (string) $tags->get_attribute( 'class' );
					if ( 'IMG' === $tags->get_tag() && preg_match( '/(?:^|\s)wp-image-' . $from . '(?:\s|$)/', $class ) ) {
						$tags->set_attribute( 'class', (string) preg_replace( '/(^|\s)wp-image-' . $from . '(?=\s|$)/', '${1}wp-image-' . (int) $to, $class ) );
						$tags->set_attribute( 'src', $url );
						$tags->remove_attribute( 'srcset' );
						$tags->remove_attribute( 'sizes' );
					} elseif ( '' !== $old && 'DIV' === $tags->get_tag() && false !== strpos( (string) $tags->get_attribute( 'style' ), $old ) ) {
						$tags->set_attribute( 'style', str_replace( $old, (string) $block['attrs']['url'], (string) $tags->get_attribute( 'style' ) ) );
					}
				}
				$block['innerContent'][ $c ] = $tags->get_updated_html();
			}
			$block['innerHTML'] = implode( '', array_filter( (array) $block['innerContent'], 'is_string' ) );
			return $block;
		}

		/**
		 * An image as the live editor shows it after a replacement: { id, src, srcset, alt }.
		 *
		 * @param int    $id   Attachment ID.
		 * @param string $lang Language code (its alt).
		 * @return array
		 */
		public static function image_data( $id, $lang ) {
			$src = wp_get_attachment_image_url( (int) $id, 'full' );
			$set = wp_get_attachment_image_srcset( (int) $id, 'full' );
			return array(
				'id'     => (int) $id,
				'src'    => $src ? (string) $src : '',
				'srcset' => $set ? (string) $set : '',
				'alt'    => self::attachment_alt( (int) $id, (string) $lang ),
			);
		}

		/**
		 * An image's alt in a language: its attachment's translated alt, else its own.
		 *
		 * @param int    $id   Attachment ID.
		 * @param string $lang Language code.
		 * @return string
		 */
		public static function attachment_alt( $id, $lang ) {
			if ( Uich_L10n_Languages::is_secondary( (string) $lang ) ) {
				$values = Uich_L10n_Units::values( 'post', (int) $id, (string) $lang );
				if ( isset( $values['f:meta:_wp_attachment_image_alt'] ) && '' !== trim( (string) $values['f:meta:_wp_attachment_image_alt'] ) ) {
					return wp_strip_all_tags( (string) $values['f:meta:_wp_attachment_image_alt'] );
				}
			}
			return wp_strip_all_tags( (string) get_post_meta( (int) $id, '_wp_attachment_image_alt', true ) );
		}

		/**
		 * `rest_api_init`: POST uichemy/v1/l10n/override (IDs and keys only).
		 *
		 * @return void
		 */
		public static function routes() {
			register_rest_route(
				'uichemy/v1',
				'/l10n/override',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'rest_set' ),
					'permission_callback' => array( __CLASS__, 'can_set' ),
					'args'                => array(
						'post'   => array(
							'type'     => 'integer',
							'required' => true,
						),
						'lang'   => array(
							'type'     => 'string',
							'required' => true,
						),
						'uid'    => array(
							'type'     => 'string',
							'required' => true,
							'pattern'  => '^[A-Za-z0-9_-]{1,64}$',
						),
						'key'    => array(
							'type'     => 'string',
							'required' => true,
							'pattern'  => '^[A-Za-z0-9_-]{1,32}$',
						),
						'attr'   => array(
							'type'     => 'string',
							'required' => true,
							'enum'     => array( 'src', 'href', 'hide' ),
						),
						'value'  => array( 'type' => array( 'string', 'integer', 'boolean' ) ),
						'remove' => array( 'type' => 'boolean' ),
					),
				)
			);
		}

		/**
		 * Permission: edit the source post and its translations.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return true|WP_Error
		 */
		public static function can_set( WP_REST_Request $request ) {
			$id = (int) $request['post'];
			if ( ! is_user_logged_in() || $id <= 0 || ! current_user_can( 'edit_post', $id ) ) {
				return new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'uichemy' ), array( 'status' => rest_authorization_required_code() ) );
			}
			return class_exists( 'Uich_L10n_Admin_Objects' ) ? Uich_L10n_Admin_Objects::can_edit( 'post', $id ) : true;
		}

		/**
		 * REST callback: { ok, attr, value, image? } (image: what the page shows now, for src).
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function rest_set( WP_REST_Request $request ) {
			$remove = ! empty( $request['remove'] );
			$raw    = $remove ? null : $request['value'];
			$lang   = (string) $request['lang'];
			$attr   = (string) $request['attr'];
			$ok     = self::set( (int) $request['post'], $lang, (string) $request['uid'], (string) $request['key'], $attr, $raw, get_current_user_id() );
			if ( is_wp_error( $ok ) ) {
				$data = $ok->get_error_data();
				$ok->add_data( array( 'status' => is_array( $data ) && ! empty( $data['status'] ) ? (int) $data['status'] : 400 ) );
				return $ok;
			}
			$out = array(
				'ok'    => true,
				'attr'  => $attr,
				'value' => $remove ? null : (string) self::validate( $attr, $raw ),
			);
			if ( 'src' === $attr && ! $remove ) {
				$out['image'] = self::image_data( (int) $raw, $lang );
			}
			$res = rest_ensure_response( $out );
			$res->header( 'Cache-Control', 'no-store' );
			return $res;
		}

		/**
		 * Whether this request is the live editor's (hidden elements stay, marked).
		 *
		 * @return bool
		 */
		private static function editing() {
			return class_exists( 'Uich_L10n_Live_Edit' ) && Uich_L10n_Live_Edit::active();
		}

		/**
		 * `uichemy/l10n/render_dom` (20, after the text units): apply the
		 * overrides of the section in the request language.
		 *
		 * @param DOMDocument $dom         Section DOM.
		 * @param string      $uid         Section uid.
		 * @param int         $template_id Template rendering (0 outside one).
		 * @return void
		 */
		public static function render_dom( $dom, $uid, $template_id = 0 ) {
			if ( ! $dom instanceof DOMDocument || '' === (string) $uid || ! class_exists( 'Uich_L10n_Overlays' ) || '' === Uich_L10n_Overlays::lang() ) {
				return;
			}
			// A section of the shown post, also when it renders inside a template (the single template).
			$post = class_exists( 'Uich_L10n_Overlay_Templates' ) ? Uich_L10n_Overlay_Templates::owner_post( (int) $template_id ) : 0;
			if ( $post > 0 && ! self::shows_post( $post ) ) {
				$post = 0; // An archive: its first post is not the page shown (a header, a listing).
			}
			if ( $post <= 0 || ! self::supports( $post ) ) {
				return;
			}
			$todo   = array(); // Section hide.
			$images = array(); // attachment => attr => value.
			$texts  = array(); // handle => attr => value.
			foreach ( Uich_L10n_Overlay_Posts::values( $post ) as $key => $value ) {
				if ( 0 !== strpos( (string) $key, 'ovr:' ) ) {
					continue;
				}
				$parsed = Uich_L10n_Unit_Key::parse( (string) $key );
				if ( ! $parsed || 'ovr' !== $parsed['kind'] ) {
					continue;
				}
				if ( self::SECTION_IMAGE === $parsed['uid'] ) {
					$images[ (string) $parsed['key'] ][ $parsed['attr'] ] = (string) $value; // "{attachment}" or one place "{attachment}-{n}".
				} elseif ( self::TEXT === $parsed['uid'] ) {
					$texts[ strtolower( $parsed['key'] ) ][ $parsed['attr'] ] = (string) $value;
				} elseif ( (string) $uid === $parsed['uid'] && self::SECTION === strtolower( $parsed['key'] ) ) {
					$todo[ self::SECTION ][ $parsed['attr'] ] = (string) $value;
				}
			}
			if ( ! $todo && ! $images && ! $texts ) {
				return;
			}
			$edit = self::editing();
			if ( isset( $todo[ self::SECTION ]['hide'] ) ) {
				foreach ( iterator_to_array( $dom->childNodes ) as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
					if ( $edit ) {
						if ( $child instanceof DOMElement ) {
							$child->setAttribute( 'data-uich-hidden', 'section' );
						}
					} elseif ( ! $child instanceof DOMProcessingInstruction ) {
						$dom->removeChild( $child ); // Visitors get nothing of the section.
					}
				}
				if ( ! $edit ) {
					return;
				}
			}
			$lang  = Uich_L10n_Overlays::lang();
			$xpath = new DOMXPath( $dom );
			if ( $images ) {
				$seen = array(); // Attachment => times shown so far in this section (its place).
				$own  = self::own_section( (int) $template_id ); // One-place choices: the page's own sections only.
				foreach ( iterator_to_array( $xpath->query( '//img' ) ) as $el ) {
					if ( ! $el instanceof DOMElement || ! $el->parentNode ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
						continue;
					}
					$att = self::attachment_of( $el->getAttribute( 'src' ), $el->getAttribute( 'class' ) );
					if ( $att <= 0 ) {
						continue;
					}
					$n            = isset( $seen[ $att ] ) ? $seen[ $att ] : 0;
					$seen[ $att ] = $n + 1;
					$place        = $own ? self::section_place( Uich_L10n_Section_Units::place_key( $att, $n ), (string) $uid ) : '';
					$todo_img     = isset( $images[ (string) $att ] ) ? $images[ (string) $att ] : array();
					if ( '' !== $place && isset( $images[ $place ] ) ) {
						if ( isset( $images[ $place ]['src'] ) ) {
							unset( $todo_img['hide'] ); // Its own image here wins over hiding every place.
						}
						$todo_img = $images[ $place ] + $todo_img;
					}
					if ( ! $todo_img ) {
						continue;
					}
					if ( isset( $todo_img['hide'] ) ) {
						if ( $edit ) {
							$el->setAttribute( 'data-uich-hidden', '1' );
						} else {
							self::remove_image( $el );
						}
						continue;
					}
					if ( isset( $todo_img['src'] ) ) {
						$value = self::validate( 'src', $todo_img['src'] ); // Checked again: a value stored by other means is never trusted.
						if ( is_string( $value ) && (int) $value !== $att ) {
							$alt_from = (int) $template_id > 0 ? (int) $template_id : $post;
							// The alt is already in the language here (text units run first): a person's
							// alt is known by its wording, not by the source's key.
							self::swap_image( $el, (int) $value, $lang, $edit, ! self::human_alt( $alt_from, $lang, $el->getAttribute( 'alt' ) ) );
						}
					}
				}
			}
			if ( $texts ) {
				// The innermost element whose text is the named text, as the original or the
				// language reads it (a wrapper with only that text is left).
				$map = self::text_map( (int) $post, $lang );
				foreach ( iterator_to_array( $xpath->query( '//*' ) ) as $el ) {
					if ( ! $el instanceof DOMElement || ! $el->parentNode ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
						continue;
					}
					$plain = self::handle( $el->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
					$h     = isset( $map[ $plain ] ) ? $map[ $plain ] : $plain; // A text with no tags or entities is its own name.
					if ( '' === $h || ! isset( $texts[ $h ] ) ) {
						continue;
					}
					foreach ( $el->childNodes as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
						if ( $child instanceof DOMElement && self::handle( $child->textContent ) === $plain ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
							continue 2; // A child holds the same text: that child is the element.
						}
					}
					$link = 'a' === strtolower( $el->tagName ) ? $el : null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
					for ( $up = $el->parentNode; ! $link && $up instanceof DOMElement; $up = $up->parentNode ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
						if ( 'a' === strtolower( $up->tagName ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
							$link = $up;
						}
					}
					foreach ( $texts[ $h ] as $attr => $value ) {
						$value = self::validate( $attr, $value );
						if ( is_wp_error( $value ) ) {
							continue;
						}
						if ( 'hide' === $attr ) {
							$target = $link ? $link : $el;
							if ( $edit ) {
								$target->setAttribute( 'data-uich-hidden', '1' );
							} elseif ( $target->parentNode ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
								$target->parentNode->removeChild( $target ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
							}
							continue 2;
						}
						if ( 'href' === $attr && $link ) {
							if ( $edit ) {
								$link->setAttribute( 'data-uich-href0', $link->getAttribute( 'href' ) );
								$link->setAttribute( 'data-uich-ov-href', $value );
							}
							$link->setAttribute( 'href', $value );
						}
					}
				}
			}
		}

		/**
		 * Remove a hidden image, and the <picture> and link around it when they hold nothing else.
		 *
		 * @param DOMElement $img Image element.
		 * @return void
		 */
		private static function remove_image( DOMElement $img ) {
			$node = $img;
			for ( $up = $img->parentNode; $up instanceof DOMElement && in_array( strtolower( $up->tagName ), array( 'source', 'picture', 'a' ), true ); $up = $up->parentNode ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
				$other = false;
				foreach ( $up->childNodes as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
					if ( $child->isSameNode( $node ) || ( $child instanceof DOMElement && 'source' === strtolower( $child->tagName ) ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
						continue;
					}
					if ( $child instanceof DOMElement || ( $child instanceof DOMText && '' !== trim( $child->data ) ) ) {
						$other = true;
						break;
					}
				}
				if ( $other ) {
					break;
				}
				$node = $up;
			}
			if ( $node->parentNode ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
				$node->parentNode->removeChild( $node ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
			}
		}

		/**
		 * Show another image in an `<img>`: src and srcset of the new image; alt follows it
		 * when $follow_alt. Edit mode keeps the source values in data-uich-*0.
		 *
		 * @param DOMElement $img        Image element.
		 * @param int        $id         Attachment ID.
		 * @param string     $lang       Language code.
		 * @param bool       $edit       Edit mode.
		 * @param bool       $follow_alt Whether alt becomes the new image's alt.
		 * @return void
		 */
		private static function swap_image( DOMElement $img, $id, $lang, $edit, $follow_alt ) {
			$data = self::image_data( (int) $id, $lang );
			if ( '' === $data['src'] ) {
				return;
			}
			if ( $edit ) {
				$img->setAttribute( 'data-uich-src0', $img->getAttribute( 'src' ) );
				$img->setAttribute( 'data-uich-srcset0', $img->getAttribute( 'srcset' ) );
				$img->setAttribute( 'data-uich-ov-src', (string) (int) $id );
			}
			$had_srcset = $img->hasAttribute( 'srcset' );
			$old_src    = (string) $img->getAttribute( 'src' );
			$old_att    = self::attachment_of( $old_src, (string) $img->getAttribute( 'class' ) );
			$img->setAttribute( 'src', $data['src'] );
			// Width and height: the new image's shape, at the width the element had.
			$full = wp_get_attachment_image_src( (int) $id, 'full' );
			if ( $full && (int) $full[1] > 0 && (int) $full[2] > 0 && $img->hasAttribute( 'width' ) && $img->hasAttribute( 'height' ) ) {
				$w = (int) $img->getAttribute( 'width' );
				if ( $w > 0 ) {
					$img->setAttribute( 'height', (string) (int) round( $w * (int) $full[2] / (int) $full[1] ) );
				} else {
					$img->setAttribute( 'width', (string) (int) $full[1] );
					$img->setAttribute( 'height', (string) (int) $full[2] );
				}
			}
			$parent = $img->parentNode; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
			// libxml's HTML parser does not know <source> is empty: the <img> after one ends up inside it.
			while ( $parent instanceof DOMElement && 'source' === strtolower( $parent->tagName ) && $parent->parentNode instanceof DOMElement ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
				$up = $parent->parentNode; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
				$up->appendChild( $img );
				$parent = $up;
			}
			// <picture>: its <source>s name the old image's files, and a browser shows them first.
			if ( $parent instanceof DOMElement && 'picture' === strtolower( $parent->tagName ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
				foreach ( iterator_to_array( $parent->childNodes ) as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
					if ( $child instanceof DOMElement && 'source' === strtolower( $child->tagName ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
						$parent->removeChild( $child );
					}
				}
				$parent = $parent->parentNode; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
			}
			// A link to the old image's file (a lightbox): the new image's file.
			if ( $parent instanceof DOMElement && 'a' === strtolower( $parent->tagName ) && $old_att > 0 // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
				&& self::attachment_of( (string) $parent->getAttribute( 'href' ), '' ) === $old_att ) {
				if ( $edit ) {
					$parent->setAttribute( 'data-uich-href0', $parent->getAttribute( 'href' ) );
				}
				$parent->setAttribute( 'href', $data['src'] );
			}
			// A size set only where the element had one. Composer images have none: one added
			// here would outrank the address an editor's image picker changes (it sets `src`
			// only), and the editor canvas would keep showing this image until a reload.
			if ( $had_srcset && '' !== $data['srcset'] ) {
				$img->setAttribute( 'srcset', $data['srcset'] );
			} else {
				$img->removeAttribute( 'srcset' );
				$img->removeAttribute( 'sizes' );
			}
			// Its class names the image it shows, as WordPress and the editors read it.
			$class = trim( (string) preg_replace( '/(^|\s)wp-image-\d+(?=\s|$)/', '', (string) $img->getAttribute( 'class' ) ) );
			if ( preg_match( '/(?:^|\s)wp-image-\d+(?:\s|$)/', (string) $img->getAttribute( 'class' ) ) ) {
				$img->setAttribute( 'class', trim( $class . ' wp-image-' . (int) $id ) );
			}
			if ( $follow_alt && '' !== $data['alt'] ) {
				$img->setAttribute( 'alt', $data['alt'] );
			}
		}

		/**
		 * One unit's state ('' when none), one query per page and language.
		 *
		 * @param int    $post Post ID.
		 * @param string $lang Language code.
		 * @param string $key  Unit key.
		 * @return string
		 */
		private static function state( $post, $lang, $key ) {
			self::load_states( $post, $lang );
			$memo = (int) $post . ':' . $lang;
			return isset( self::$states[ $memo ][ $key ] ) ? self::$states[ $memo ][ $key ] : '';
		}

		/**
		 * Whether an alt, as the page shows it in a language, is one a person wrote there
		 * (an `@alt` unit in state human with that wording).
		 *
		 * @param int    $post Post ID.
		 * @param string $lang Language code.
		 * @param string $alt  Alt as shown.
		 * @return bool
		 */
		private static function human_alt( $post, $lang, $alt ) {
			$alt = Uich_L10n_Hash::normalize( (string) $alt );
			if ( '' === $alt ) {
				return false;
			}
			self::load_states( $post, $lang );
			$memo = (int) $post . ':' . $lang;
			// Shown as a person wrote it, or still the source's (text units not run yet) with a person's wording.
			return isset( self::$human_alts[ $memo ][ $alt ] ) || 'human' === self::state( $post, $lang, Uich_L10n_Unit_Key::text( $alt, 'alt' ) );
		}

		/**
		 * Read a page's unit states and a person's alts in a language once.
		 *
		 * @param int    $post Post ID.
		 * @param string $lang Language code.
		 * @return void
		 */
		private static function load_states( $post, $lang ) {
			$memo = (int) $post . ':' . $lang;
			if ( isset( self::$states[ $memo ] ) ) {
				return;
			}
			self::$states[ $memo ]     = array();
			self::$human_alts[ $memo ] = array();
			foreach ( Uich_L10n_Units::rows( 'post', (int) $post, (string) $lang ) as $row ) {
				self::$states[ $memo ][ (string) $row['ukey'] ] = (string) $row['state'];
				if ( 'human' === (string) $row['state'] && '@alt' === substr( (string) $row['ukey'], -4 ) ) {
					$value = Uich_L10n_Hash::normalize( (string) $row['value'] );
					if ( '' !== $value ) {
						self::$human_alts[ $memo ][ $value ] = true;
					}
				}
			}
		}

		/**
		 * `render_block` (20): the image of a core/image or core/cover block in the
		 * request language (replaced or hidden), and its handle in edit mode.
		 *
		 * @param string $html  Block markup.
		 * @param array  $block Block.
		 * @return string
		 */
		public static function render_block( $html, $block ) {
			if ( ! isset( $block['blockName'] ) || ! in_array( $block['blockName'], self::BLOCKS, true ) || empty( $block['attrs']['id'] ) || '' === (string) $html ) {
				return $html;
			}
			if ( ! class_exists( 'Uich_L10n_Overlays' ) || '' === Uich_L10n_Overlays::lang() ) {
				return $html;
			}
			$post = (int) get_the_ID();
			if ( $post <= 0 || ! self::supports( $post ) ) {
				return $html;
			}
			$att                            = (int) $block['attrs']['id'];
			$n                              = isset( self::$rendered[ $post ][ $att ] ) ? self::$rendered[ $post ][ $att ] : 0;
			self::$rendered[ $post ][ $att ] = $n + 1; // The nth block of this image on the page.
			$lang                           = Uich_L10n_Overlays::lang();
			$values                         = Uich_L10n_Overlay_Posts::values( $post );
			$base                           = self::block_base( (array) $values, self::block_place( $att, $n ), $att ); // Its own, else every block's.
			$edit   = self::editing() && false !== Uich_L10n_Live_Edit::resolve( 'post', $post );
			$hide   = isset( $values[ $base . 'hide' ] );
			if ( $hide && ! $edit ) {
				return ''; // Visitors get nothing of the block.
			}
			$src = isset( $values[ $base . 'src' ] ) ? self::validate( 'src', $values[ $base . 'src' ] ) : '';
			if ( ! $edit && ( ! is_string( $src ) || '' === $src ) ) {
				return $html;
			}
			$tags = new WP_HTML_Tag_Processor( (string) $html );
			if ( ! $tags->next_tag() ) {
				return $html;
			}
			if ( $edit ) {
				$tags->set_attribute( 'data-uich-o', 'post:' . $post . '|' . self::BLOCK_IMAGE . '|' . self::block_place( $att, $n ) ); // This block's place.
				if ( $hide ) {
					$tags->set_attribute( 'data-uich-hidden', '1' );
				}
			}
			if ( is_string( $src ) && '' !== $src ) {
				$data    = self::image_data( (int) $src, $lang );
				$old_alt = self::attachment_alt( $att, $lang );
				$old_url = isset( $block['attrs']['url'] ) ? (string) $block['attrs']['url'] : '';
				do {
					$class = (string) $tags->get_attribute( 'class' );
					if ( 'IMG' === $tags->get_tag() && preg_match( '/(?:^|\s)wp-image-' . $att . '(?:\s|$)/', $class ) && '' !== $data['src'] ) {
						if ( $edit ) {
							$tags->set_attribute( 'data-uich-src0', (string) $tags->get_attribute( 'src' ) );
							$tags->set_attribute( 'data-uich-srcset0', (string) $tags->get_attribute( 'srcset' ) );
							$tags->set_attribute( 'data-uich-ov-src', (string) (int) $src );
						}
						$tags->set_attribute( 'src', $data['src'] );
						if ( '' !== $data['srcset'] ) {
							$tags->set_attribute( 'srcset', $data['srcset'] );
						} else {
							$tags->remove_attribute( 'srcset' );
						}
						// The block showed its old image's own alt (or none): it takes the new image's.
						$shown = (string) $tags->get_attribute( 'alt' );
						if ( '' !== $data['alt'] && ( '' === trim( $shown ) || $shown === $old_alt ) ) {
							$tags->set_attribute( 'alt', $data['alt'] );
						}
					} elseif ( 'DIV' === $tags->get_tag() && false !== strpos( $class, 'wp-block-cover__image-background' ) && '' !== $old_url && '' !== $data['src'] ) {
						$style = (string) $tags->get_attribute( 'style' );
						if ( false !== strpos( $style, $old_url ) ) {
							$tags->set_attribute( 'style', str_replace( $old_url, esc_url_raw( $data['src'] ), $style ) ); // Fixed or repeated cover background.
						}
					}
				} while ( $tags->next_tag() );
			}
			return $tags->get_updated_html();
		}

		/**
		 * A page's overrides in some languages, for readers of its translations
		 * (the Translations panel, the `get-units` ability): lang => { ukey => value }.
		 *
		 * @param int      $post_id Post ID.
		 * @param string[] $langs   Language codes.
		 * @return array<string,array<string,string>>
		 */
		public static function listing( $post_id, array $langs ) {
			$out = array();
			foreach ( $langs as $lang ) {
				foreach ( Uich_L10n_Units::rows( 'post', (int) $post_id, (string) $lang ) as $row ) {
					if ( 0 === strpos( (string) $row['ukey'], 'ovr:' ) && in_array( $row['state'], Uich_L10n_Units::VISIBLE, true ) ) {
						$out[ (string) $lang ][ (string) $row['ukey'] ] = (string) $row['value'];
					}
				}
			}
			return $out;
		}

		/**
		 * Override keys of a page whose element is gone from the source:
		 * the section no longer holds the element (or the section is gone), or
		 * no image block shows the attachment any more. Only what can be read
		 * now is judged: with the page's builder not loaded, nothing is an orphan.
		 *
		 * @param int $post_id Post ID.
		 * @return string[] Unit keys.
		 */
		public static function orphans( $post_id ) {
			$keys = Uich_L10n_Units::keys( 'post', (int) $post_id, 'ovr:' );
			if ( ! $keys ) {
				return array();
			}
			$readable = class_exists( 'Uich_L10n_Document' ) && Uich_L10n_Document::readable( Uich_L10n_Document::builder( (int) $post_id ) );
			$out      = array();
			$seen     = array();
			foreach ( $keys as $ukey ) {
				if ( ! preg_match( '/^ovr:([^:]+):([^@]+)@/', (string) $ukey, $m ) ) {
					continue;
				}
				if ( ! in_array( $m[1], array( self::BLOCK_IMAGE ), true ) && ! $readable ) {
					continue;
				}
				$memo = $m[1] . ':' . $m[2];
				if ( ! isset( $seen[ $memo ] ) ) {
					$seen[ $memo ] = self::element_exists( (int) $post_id, $m[1], $m[2] );
				}
				if ( ! $seen[ $memo ] ) {
					$out[] = (string) $ukey;
				}
			}
			return $out;
		}

		/**
		 * Test seam.
		 *
		 * @return void
		 */
		public static function reset() {
			self::$states      = array();
			self::$text_maps   = array();
			self::$rendered    = array();
			self::$human_alts  = array();
			self::$attachments = array();
		}
	}
}
