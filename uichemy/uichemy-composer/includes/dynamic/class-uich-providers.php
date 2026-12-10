<?php
/**
 * Dynamic-data providers â€” typed, chainable objects exposed to templates.
 *
 * Each provider extends Uich_Provider and implements uich_get( $name, $args ) which is the
 * ONLY way the Twig sandbox reaches WordPress data. Missing fields return null (null-safe).
 * Sensitive fields are capability-gated. Relations return other providers so users can chain
 * (e.g. post.author.name, post.thumbnail.src('large')).
 *
 * @package Uichemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_Provider' ) ) {
	/**
	 * Base provider. Subclasses define a $map of field => callable|value, or override uich_get().
	 */
	abstract class Uich_Provider {

		/**
		 * Resolve a field. $args supports method-style calls e.g. post.date('F j, Y').
		 *
		 * @param string $name Field name.
		 * @param array  $args Optional call arguments.
		 * @return mixed scalar | array | Uich_Provider | null
		 */
		abstract public function uich_get( $name, $args = array() );

		/**
		 * The provider kind used for Free/Pro field tiering. Subclasses override.
		 *
		 * Uich_Product_Provider deliberately does NOT override it: a product reports
		 * `post`, so a product's title/content/image resolve in Free exactly like any
		 * other post while its commerce fields (price, sku, stock, â€¦) sit outside the
		 * free list and are refused.
		 *
		 * @return string post|term|image|user|site|request
		 */
		public function uich_kind() {
			return 'unknown';
		}

		/**
		 * Read a field through the Free/Pro gate. THE only entry point the template
		 * engine may use â€” uich_get() itself stays ungated so internal PHP callers
		 * (and Pro) keep direct access.
		 *
		 * In Free a field outside uichemy_dynamic_free_fields() returns null, which
		 * the engine renders as an empty string. This is deliberate and was chosen
		 * over "hide in the picker only": a Pro-only tag resolves to nothing in Free
		 * even in an imported template or on a site that downgraded from Pro.
		 *
		 * @param string $name Field name.
		 * @param array  $args Optional call arguments.
		 * @return mixed
		 */
		final public function uich_read( $name, $args = array() ) {
			if ( function_exists( 'uichemy_dynamic_field_allowed' )
				&& ! uichemy_dynamic_field_allowed( $this->uich_kind(), $name ) ) {
				return null;
			}

			// Request values (query, form post, referrer) differ between logged-out
			// visitors, so a page that reads them must not be saved by the page
			// cache. The URL is the cache key itself, so it is safe. cart / user /
			// order are empty for every anonymous visitor without a cart or login
			// cookie, and those visitors never get cached pages.
			if ( 'request' === $this->uich_kind() && in_array( $name, array( 'get', 'post', 'referrer' ), true ) ) {
				do_action( 'uichemy/cache/varies', 'request', $name, $args );
			}

			return $this->uich_get( $name, $args );
		}

		/**
		 * Stringify through the same gate the template engine uses.
		 *
		 * Declared because a provider reaching a PHP string or number cast
		 * WITHOUT it is a fatal Error (string) or a warning printed onto the live
		 * page (float) - which is exactly what a filter like `| format('%.2f')`
		 * does when it is handed a provider by mistake. An empty string is a
		 * blank on the page; an uncaught Error is a white screen.
		 *
		 * @return string
		 */
		public function __toString() {
			$value = $this->uich_read( '__toString', array() );

			if ( null === $value || is_array( $value ) || is_object( $value ) ) {
				return '';
			}

			return (string) $value;
		}

		/** Helper: format a date string. */
		protected function fmt_date( $value, $args ) {
			$format = ! empty( $args[0] ) ? (string) $args[0] : get_option( 'date_format' );
			$ts     = is_numeric( $value ) ? (int) $value : strtotime( (string) $value );
			if ( ! $ts ) {
				return '';
			}
			return wp_date( $format, $ts );
		}

		/**
		 * Whether a key is a UiChemy Custom Fields post or term value row.
		 *
		 * User and comment values stay protected: they hold per-person data the field never marked public.
		 *
		 * @param string $key Meta key.
		 * @return bool
		 */
		public static function is_native_field_key( $key ) {
			return 1 === preg_match( '/^_uichemy_gf_(?!user_|comment_)[a-z0-9]/', (string) $key );
		}

		/**
		 * The value of a UiChemy Custom Field by name, or null when the module does not own it.
		 *
		 * Native values sit under protected `_uichemy_gf_*` keys that meta_allowed() refuses to a
		 * visitor, so they are read through the module's own API instead. An untrusted template gets
		 * nothing, the same rule hidden meta follows.
		 *
		 * @param string     $key       Field name.
		 * @param int|string $object_id Post id, 'user_N' or 'term_N'.
		 * @return mixed|null
		 */
		protected function native_field_value( $key, $object_id ) {
			$key = (string) $key;
			if ( '' === $key || ! function_exists( 'uich_field_value' ) || ! function_exists( 'uich_maybe_get_field_info' ) ) {
				return null;
			}
			if ( class_exists( 'Uich_Dynamic' ) && Uich_Dynamic::is_untrusted() ) {
				return null;
			}
			if ( ! uich_maybe_get_field_info( $key, $object_id ) ) {
				return null;
			}
			return uich_field_value( $key, $object_id, true );
		}

		/**
		 * Core meta that no template reads, trusted or not, about anyone: login sessions
		 * (IP, browser, times), application passwords, roles and levels, admin screen
		 * settings and the dashboard's events location (V-41).
		 *
		 * @param string $key Meta key.
		 * @return bool
		 */
		public static function sensitive_meta( $key ) {
			return (bool) preg_match( '/^(session_tokens|_application_passwords|community-events-location|default_password_nag)$|capabilities$|user_level$|user-settings(-time)?$/i', (string) $key );
		}

		/**
		 * User meta an untrusted template may read about another user: the public profile.
		 *
		 * @return string[]
		 */
		public static function untrusted_user_meta() {
			/**
			 * Filter the user meta keys an untrusted template (one whose author lacks
			 * unfiltered_html) may read about users other than the viewer. Sensitive core
			 * keys (Uich_Provider::sensitive_meta()) stay closed whatever this returns.
			 *
			 * @param string[] $keys Meta keys. Default first_name, last_name, nickname, description.
			 */
			return (array) apply_filters( 'uich_dynamic_untrusted_user_meta', array( 'first_name', 'last_name', 'nickname', 'description' ) );
		}

		/**
		 * Decide whether a meta key may be read in a template. Protected/hidden meta
		 * (keys beginning with "_", e.g. _edit_lock, license keys, payment tokens) is
		 * blocked for users who cannot edit content, preventing private-data exposure
		 * via {{ post.meta('_secret') }} or the unknown-field meta fallback.
		 *
		 * @param string $key Meta key.
		 * @return bool
		 */
		protected function meta_allowed( $key ) {
			$key = (string) $key;
			if ( '' === $key || self::sensitive_meta( $key ) ) {
				return false;
			}
			// User meta in an untrusted template (an author's, or a preview by someone without
			// unfiltered_html): public profile fields only, about anyone but the viewer (V-41).
			if ( 'user' === $this->uich_kind() && class_exists( 'Uich_Dynamic' ) && Uich_Dynamic::is_untrusted()
				&& (int) $this->uich_get( 'id' ) !== get_current_user_id() && ! in_array( $key, self::untrusted_user_meta(), true ) ) {
				return false;
			}
			// Hidden meta is closed to an untrusted template whoever is viewing: when an admin
			// previews it, their access must not flow into markup its author controls.
			// UiChemy Custom Fields post/term values are public by design, so their own keys stay readable
			// to a visitor - but never to an untrusted template.
			if ( '_' === $key[0] && ( ( ! current_user_can( 'edit_posts' ) && ! self::is_native_field_key( $key ) ) || ( class_exists( 'Uich_Dynamic' ) && Uich_Dynamic::is_untrusted() ) ) ) {
				return false;
			}
			return ! (bool) apply_filters( 'uich_dynamic_block_meta', false, $key );
		}
	}
}

if ( ! class_exists( 'Uich_Post_Provider' ) ) {
	/**
	 * Wraps a WP_Post. Exposed as `post` and as loop items for post queries.
	 */
	class Uich_Post_Provider extends Uich_Provider {

		protected $post;

		public function __construct( $post ) {
			$this->post = get_post( $post );
		}

		public function uich_kind() {
			return 'post';
		}

		/**
		 * The FREE post fields: Post Title, Post Content, Post URL and Post Image
		 * (plus `id`, which is loop plumbing rather than a pickable tag).
		 *
		 * Everything else â€” excerpt, date, author, categories, tags, custom fields,
		 * status, type and the meta fallback â€” lives in Uich_Post_Provider_Pro, which
		 * extends this class and ships only in Pro. Free does not contain that code,
		 * so those fields cannot resolve here at all.
		 * See docs/free-pro-split-plan.md.
		 */
		public function uich_get( $name, $args = array() ) {
			if ( ! $this->post instanceof WP_Post ) {
				return null;
			}
			$p = $this->post;

			switch ( $name ) {
				case '__toString':
				case 'title':
					return get_the_title( $p );
				case 'id':
				case 'ID':
					return (int) $p->ID;
				case 'link':
				case 'url':
				case 'permalink':
					return get_permalink( $p );
				case 'content':
					// A password-protected post the viewer has not unlocked shows the password
					// form, exactly as the_content() does in a theme; its text never prints.
					if ( post_password_required( $p ) ) {
						return get_the_password_form( $p );
					}
					// Only a post this viewer may see, rendered with its own writer's trust
					// inside the current document (Uich_Dynamic::expand_post_content()).
					if ( class_exists( 'Uich_Dynamic' ) && method_exists( 'Uich_Dynamic', 'expand_post_content' ) ) {
						return Uich_Dynamic::expand_post_content( $p );
					}
					$html = apply_filters( 'the_content', $p->post_content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Intentional WordPress core integration hook (the_content) so post content renders identically to the theme.
					return class_exists( 'UiChemy_Inert_Shortcodes' ) ? UiChemy_Inert_Shortcodes::apply( (string) $html ) : $html;
				case 'thumbnail':
				case 'featured_image':
					$tid = get_post_thumbnail_id( $p );
					return $tid ? new Uich_Image_Provider( (int) $tid ) : null;
			}

			return null;
		}
	}
}

if ( ! class_exists( 'Uich_Image_Provider' ) ) {
	class Uich_Image_Provider extends Uich_Provider {
		protected $id;

		public function __construct( $id ) {
			$this->id = (int) $id;
		}

		public function uich_kind() {
			return 'image';
		}

		public function uich_get( $name, $args = array() ) {
			if ( ! $this->id ) {
				return null;
			}
			switch ( $name ) {
				case '__toString':
				case 'src':
				case 'url':
					$size = ! empty( $args[0] ) ? $args[0] : 'full';
					$src  = wp_get_attachment_image_src( $this->id, $size );
					return $src ? $src[0] : '';
				case 'srcset':
					$size = ! empty( $args[0] ) ? $args[0] : 'full';
					return (string) wp_get_attachment_image_srcset( $this->id, $size );
				case 'img_sizes':
				case 'sizes':
					$size = ! empty( $args[0] ) ? $args[0] : 'full';
					return (string) wp_get_attachment_image_sizes( $this->id, $size );
				case 'alt':
					return (string) get_post_meta( $this->id, '_wp_attachment_image_alt', true );
				case 'width':
					$m = wp_get_attachment_metadata( $this->id );
					return isset( $m['width'] ) ? (int) $m['width'] : 0;
				case 'height':
					$m = wp_get_attachment_metadata( $this->id );
					return isset( $m['height'] ) ? (int) $m['height'] : 0;
				case 'caption':
					return wp_get_attachment_caption( $this->id );
				case 'id':
				case 'ID':
					return $this->id;
			}
			return null;
		}
	}
}

if ( ! class_exists( 'Uich_Numeric_Image_Provider' ) ) {
	/**
	 * An UNMODELLED numeric meta value that happens to name an image attachment.
	 *
	 * It prints as the number it is and still answers the image chain. The plain
	 * Uich_Image_Provider used to be returned for this case, which meant any
	 * numeric meta colliding with an attachment ID - a price, a rating, a year, a
	 * floor area, a reading time - rendered as an unrelated photo URL, silently.
	 *
	 * A field whose type IS declared never reaches here: a declared media field
	 * gets the real image provider, and a declared number gets the raw number.
	 * This exists only for loose meta, where there is no declaration to consult
	 * and both readings are plausible.
	 */
	class Uich_Numeric_Image_Provider extends Uich_Image_Provider {

		/**
		 * The stored value, exactly as it was read.
		 *
		 * @var int|float|string
		 */
		protected $raw;

		/**
		 * @param int              $id  Attachment ID.
		 * @param int|float|string $raw The stored value to print.
		 */
		public function __construct( $id, $raw ) {
			parent::__construct( $id );
			$this->raw = $raw;
		}

		/**
		 * Printing yields the number; every image accessor still resolves.
		 *
		 * @param string $name Field name.
		 * @param array  $args Call arguments.
		 * @return mixed
		 */
		public function uich_get( $name, $args = array() ) {
			if ( '__toString' === $name ) {
				return $this->raw;
			}

			return parent::uich_get( $name, $args );
		}
	}
}
