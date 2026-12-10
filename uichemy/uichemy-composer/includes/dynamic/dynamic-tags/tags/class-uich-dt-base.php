<?php
/**
 * Atom Dynamic Tags — abstract bases + shared context trait.
 *
 * Loaded lazily from Uich_Dynamic_Tags::register() (the
 * `elementor/dynamic_tags/register` hook), so the Elementor parent classes are
 * guaranteed to exist before these definitions run.
 *
 * @link    https://posimyth.com/
 * @since   5.1.0
 *
 * @package Uichemy
 */

use Elementor\Core\DynamicTags\Tag;
use Elementor\Core\DynamicTags\Data_Tag;
use Elementor\Modules\DynamicTags\Module as Tags_Module;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Shared resolution helpers for every Atom dynamic tag.
 *
 * Resolution mirrors the Twig provider layer (Uich_Dynamic) so the visual
 * picker and typed expressions return the same value for the same field.
 *
 * @since 5.1.0
 */
if ( ! trait_exists( 'Uich_DT_Context' ) ) {

	trait Uich_DT_Context {

		/**
		 * Current post ID in the active query context.
		 *
		 * @since 5.1.0
		 * @return int
		 */
		protected function uich_post_id() {
			$id = get_the_ID();
			return $id ? (int) $id : 0;
		}

		/**
		 * Resolve the "current user" — the queried user on an author archive,
		 * otherwise the author of the current post.
		 *
		 * @since 5.1.0
		 * @return WP_User|null
		 */
		protected function uich_user() {
			$obj = get_queried_object();
			if ( $obj instanceof WP_User ) {
				return $obj;
			}

			$post_id = $this->uich_post_id();
			if ( $post_id ) {
				$author_id = (int) get_post_field( 'post_author', $post_id );
				if ( $author_id ) {
					$user = get_user_by( 'id', $author_id );
					return $user ? $user : null;
				}
			}

			return null;
		}

		/**
		 * Resolve the queried term on a taxonomy/category/tag archive.
		 *
		 * @since 5.1.0
		 * @return WP_Term|null
		 */
		protected function uich_term() {
			$obj = get_queried_object();
			return ( $obj instanceof WP_Term ) ? $obj : null;
		}

		/**
		 * Whether a meta key may be read in the current view.
		 *
		 * ONE policy for the visual tags and the Twig provider (mirrors
		 * Uich_Provider::meta_allowed()): an empty key is refused; a protected
		 * `_`-prefixed key is refused unless the current viewer can `edit_posts`,
		 * so internal meta — auth tokens, licence keys, password-reset flags —
		 * never renders to the public, unauthenticated frontend; and the
		 * `uich_dynamic_block_meta` filter can block any further key.
		 *
		 * Every arbitrary-key meta tag (Post/User/Term Custom Field, JetEngine)
		 * MUST route its get_post_meta()/get_user_meta()/get_term_meta() read
		 * through this gate — the picker only shows safe keys, but the stored key
		 * setting is attacker-influenceable and renders on the front end.
		 *
		 * @since 5.1.0
		 * @param string $key Meta key.
		 * @return bool
		 */
		protected function uich_meta_allowed( $key ) {
			$key = (string) $key;
			if ( '' === $key || ( class_exists( 'Uich_Provider' ) && Uich_Provider::sensitive_meta( $key ) ) ) {
				return false; // Sessions, application passwords, roles: never (V-41).
			}
			// UiChemy Custom Fields post/term values are public by design; user/comment rows stay protected (same rule as Uich_Provider::is_native_field_key()).
			if ( '_' === $key[0] && ! current_user_can( 'edit_posts' ) && ! preg_match( '/^_uichemy_gf_(?!user_|comment_)[a-z0-9]/', $key ) ) {
				return false;
			}
			return ! (bool) apply_filters( 'uich_dynamic_block_meta', false, $key );
		}

		/**
		 * Whether the person who wrote a value from this source may run shortcodes
		 * with it: a field on a post, its author; on the post author or the queried
		 * user, that user; on a term, its editors.
		 *
		 * @since 5.10.2
		 * @param string $source post | author | term.
		 * @return bool
		 */
		protected function uich_source_trusted( $source ) {
			if ( 'author' === $source ) {
				$user = $this->uich_user();
				return $user instanceof WP_User && user_can( $user, 'unfiltered_html' );
			}
			if ( 'term' === $source ) {
				// Term fields are written on the term edit screen (edit_terms).
				return true;
			}
			$post_id = $this->uich_post_id();
			if ( ! $post_id ) {
				return false;
			}
			if ( class_exists( 'Uich_Dynamic' ) && method_exists( 'Uich_Dynamic', 'author_trusted' ) ) {
				return (bool) Uich_Dynamic::author_trusted( $post_id );
			}
			return user_can( (int) get_post_field( 'post_author', $post_id ), 'unfiltered_html' );
		}
	}
}

/**
 * Base for TEXT-category tags. Concrete classes implement get_value().
 *
 * @since 5.1.0
 */
if ( ! class_exists( 'Uich_DT_Text_Base' ) ) {

	abstract class Uich_DT_Text_Base extends Tag {

		use Uich_DT_Context;

		public function get_categories(): array {
			return array( Tags_Module::TEXT_CATEGORY );
		}

		public function is_settings_required() {
			return false;
		}

		/**
		 * Echo the resolved value (escaped for content).
		 *
		 * @since 5.1.0
		 * @return void
		 */
		public function render(): void {
			$value = wp_kses_post( (string) $this->get_value() );
			// The page this prints into is run through shortcodes. A value is text,
			// unless the tag says its writer may run shortcodes with it.
			if ( ! $this->uich_allows_shortcodes() && class_exists( 'UiChemy_Inert_Shortcodes' ) ) {
				$value = UiChemy_Inert_Shortcodes::apply( $value );
			}
			echo $value; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Filtered with wp_kses_post() above.
		}

		/**
		 * Whether a shortcode in this tag's value may run. Off: a title, a name, an
		 * excerpt is text. A tag reading a field a trusted writer can fill turns it on.
		 *
		 * @since 5.10.2
		 * @return bool
		 */
		protected function uich_allows_shortcodes() {
			return false;
		}

		/**
		 * @since 5.1.0
		 * @param array $options Optional rendering options.
		 * @return string
		 */
		abstract public function get_value( array $options = array() );
	}
}

/**
 * Base for URL-category tags (link controls). Returns a plain URL string.
 *
 * @since 5.1.0
 */
if ( ! class_exists( 'Uich_DT_Url_Base' ) ) {

	abstract class Uich_DT_Url_Base extends Data_Tag {

		use Uich_DT_Context;

		public function get_categories(): array {
			return array( Tags_Module::URL_CATEGORY );
		}

		/**
		 * The URL with its square brackets percent-encoded: the same address to a
		 * browser, and nothing a later shortcode pass can read as a tag (esc_url()
		 * keeps brackets, and shortcodes run inside attribute values too).
		 *
		 * @since 5.10.2
		 * @param array $options Options.
		 * @return mixed
		 */
		public function get_content( array $options = array() ) {
			$url = parent::get_content( $options );
			return is_string( $url ) ? str_replace( array( '[', ']' ), array( '%5B', '%5D' ), $url ) : $url;
		}

		public function is_settings_required() {
			return false;
		}
	}
}

/**
 * Base for IMAGE-category tags (media controls). get_value() must return
 * array( 'id' => int, 'url' => string ) as Elementor expects for media.
 *
 * @since 5.1.0
 */
if ( ! class_exists( 'Uich_DT_Image_Base' ) ) {

	abstract class Uich_DT_Image_Base extends Data_Tag {

		use Uich_DT_Context;

		public function get_categories(): array {
			return array( Tags_Module::IMAGE_CATEGORY );
		}

		public function is_settings_required() {
			return false;
		}

		/**
		 * Build the Elementor media array from an attachment ID.
		 *
		 * @since 5.1.0
		 * @param int $attachment_id Attachment ID (0 = none).
		 * @return array
		 */
		protected function uich_image_value( $attachment_id ) {
			$attachment_id = (int) $attachment_id;
			$url           = $attachment_id ? wp_get_attachment_image_url( $attachment_id, 'full' ) : '';

			return array(
				'id'  => $attachment_id,
				'url' => $url ? $url : '',
			);
		}
	}
}
