<?php
/**
 * UiChemy Multilingual: menu labels and links.
 *
 * Menu items are overlay objects: one item for every language, units on the
 * item ID (`f:post_title` = label, `f:post_excerpt` = title attribute). On a
 * secondary request, in `wp_get_nav_menu_items`:
 *   - label: the item's unit, else the linked post's title in this language
 *     (term items already read the term overlay);
 *   - page/post items link to the post's address in this language; term and archive items carry the prefix through
 *     home_url(); custom links on this site get the prefix unless they name a
 *     language already; external and "#" links are left alone.
 *
 * Reads per menu: one Units::prefetch() for its items and one query for the
 * units of the posts it links to (collected while core sets the items up,
 * instead of one get_post() per item).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Overlay_Menus' ) ) {

	/**
	 * Menu overlay.
	 */
	class Uich_L10n_Overlay_Menus implements Uich_L10n_Overlay {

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
			add_filter( 'wp_get_nav_menu_items', array( $this, 'items' ), 1, 3 );
		}

		/**
		 * `wp_get_nav_menu_items`.
		 *
		 * @param array        $items Menu items.
		 * @param WP_Term|null $menu  Menu.
		 * @param array        $args  Args.
		 * @return array
		 */
		public function items( $items, $menu = null, $args = array() ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || ! is_array( $items ) || ! $items ) {
				return $items;
			}
			$ids = array();
			foreach ( $items as $item ) {
				if ( is_object( $item ) && isset( $item->ID ) ) {
					$ids[] = (int) $item->ID;
				}
			}
			// The items' own units and their target posts' units in one query.
			foreach ( $items as $item ) {
				if ( is_object( $item ) && isset( $item->type, $item->object, $item->object_id ) && 'post_type' === $item->type && Uich_L10n_Overlay_Posts::is_type( (string) $item->object ) ) {
					$ids[] = (int) $item->object_id;
				}
			}
			Uich_L10n_Overlay_Posts::load( $ids, $lang );
			if ( class_exists( 'Uich_L10n_Overlay_Links' ) ) {
				$urls = array();
				foreach ( $items as $item ) {
					if ( is_object( $item ) && isset( $item->type, $item->url ) && 'custom' === $item->type ) {
						$urls[] = (string) $item->url;
					}
				}
				Uich_L10n_Overlay_Links::prime( $urls, $lang ); // Custom links to a post's address: one query.
			}

			foreach ( $items as $item ) {
				if ( ! is_object( $item ) || ! isset( $item->ID ) ) {
					continue;
				}
				$this->item( $item, $lang );
			}
			return $items;
		}

		/**
		 * Translate one item in place.
		 *
		 * @param object $item Item (WP_Post decorated by wp_setup_nav_menu_item()).
		 * @param string $lang Language code.
		 * @return void
		 */
		private function item( $item, $lang ) {
			$values = Uich_L10n_Units::values( 'post', (int) $item->ID, $lang );
			$label  = '';
			$type   = isset( $item->type ) ? (string) $item->type : '';

			if ( 'post_type' === $type && ! empty( $item->object_id ) ) {
				$object = (int) $item->object_id;
				if ( Uich_L10n_Overlay_Posts::is_type( (string) $item->object ) ) {
					// The item's own label is the object's title through the_title (wp_setup_nav_menu_item()).
					$link = get_permalink( $object );
					if ( is_string( $link ) && '' !== $link ) {
						$item->url = $link;
					}
				}
			} elseif ( 'custom' === $type && isset( $item->url ) ) {
				$item->url = self::custom_url( (string) $item->url, $lang );
			}

			if ( isset( $values['f:post_title'] ) && '' !== $values['f:post_title'] ) {
				$item->title = $values['f:post_title'];
			} elseif ( '' !== $label ) {
				$item->title = $label;
			}
			if ( isset( $values['f:post_excerpt'] ) ) {
				$item->attr_title = $values['f:post_excerpt'];
			}
		}

		/**
		 * A custom link in a language: a post's default-language address becomes
		 * its address in the language (translated slug); other same-site URLs
		 * without a language get the prefix; "#", external and already-prefixed
		 * URLs stay as they are.
		 *
		 * @param string $url  URL.
		 * @param string $lang Language code.
		 * @return string
		 */
		public static function custom_url( $url, $lang ) {
			if ( '' === $url || '#' === $url[0] ) {
				return $url;
			}
			if ( ! Uich_L10n_Languages::is_default( Uich_L10n_Links_Filter::lang_of_url( $url ) ) ) {
				return $url;
			}
			$found = class_exists( 'Uich_L10n_Overlay_Links' ) ? Uich_L10n_Overlay_Links::translated( $url, $lang ) : '';
			return '' !== $found ? $found : Uich_L10n_Links_Filter::link_for( $url, $lang );
		}
	}
}
