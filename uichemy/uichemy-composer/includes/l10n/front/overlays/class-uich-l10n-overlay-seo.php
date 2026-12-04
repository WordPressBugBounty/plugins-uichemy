<?php
/**
 * UiChemy Multilingual: SEO fields of overlay objects.
 *
 * Per-language posts carry their own `_uichemy_seo`, baked by the writer.
 * Overlay post types (products, templates) are one post, so on a secondary
 * request their `_uichemy_seo` record is returned with the translated units
 * `f:meta:_uichemy_seo.{title|description|social_title|social_description}`
 * written into `derived.head`: the parsed page-head code the SEO module
 * derives (Uich_SEO_Record) and turns into its read-only `fields`
 * (Uich_SEO_Head::to_fields() in Uich_SEO_Record::normalize()), which the
 * resolver and emitter print. `fields` itself is never stored and never
 * patched. An unbuilt record starts from the live head (page_trusted()), as
 * Uich_SEO_Record::get() does. The stored meta is never changed.
 *
 * A language can also have its own sharing image (an image with words on it): an
 * attachment ID per language in `_uich_l10n_share_image` ({ lang: id }), set from
 * the SEO panel (POST /l10n/live/page, Uich_L10n_Live_Tools::set_image()). It replaces the resolved `share_image`
 * (`uichemy_seo_resolved`), so og:image and twitter:image show it.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Overlay_Seo' ) ) {

	/**
	 * SEO overlay.
	 */
	class Uich_L10n_Overlay_Seo implements Uich_L10n_Overlay {

		/**
		 * The SEO record meta key.
		 */
		const META = '_uichemy_seo';


		/**
		 * Re-entry guard while the stored record is read.
		 *
		 * @var bool
		 */
		private $reading = false;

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
			add_filter( 'get_post_metadata', array( $this, 'meta' ), 10, 4 );
			add_filter( 'uichemy_seo_resolved', array( $this, 'resolved' ), 32, 2 );
		}

		/**
		 * `uichemy_seo_resolved` (32): the language's own search and social texts (for a page
		 * whose original has none) and sharing image.
		 *
		 * @param array        $out  Resolved head values.
		 * @param WP_Post|null $post Post (singular objects).
		 * @return array
		 */
		public function resolved( $out, $post = null ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || ! is_array( $out ) || ! $post instanceof WP_Post || ! class_exists( 'Uich_L10n_Live_Tools' ) ) {
				return $out;
			}
			// A page whose original has no search title or description of its own can have them
			// in a language: they replace the automatic ones (and the social ones that follow them).
			$own = Uich_L10n_Live_Tools::own_seo( (int) $post->ID, $lang );
			foreach ( array( 'title', 'description' ) as $field ) {
				if ( empty( $own[ $field ] ) ) {
					continue;
				}
				$social = 'social_' . $field;
				if ( isset( $out[ $social ]['from'] ) && $field === $out[ $social ]['from'] ) {
					$out[ $social ]['value'] = $own[ $field ];
				}
				$out[ $field ] = array_merge(
					isset( $out[ $field ] ) && is_array( $out[ $field ] ) ? $out[ $field ] : array(),
					array(
						'value' => $own[ $field ],
						'from'  => 'language',
					)
				);
				if ( 'title' === $field ) {
					$out['title']['core'] = $own['title'];
				}
			}
			foreach ( array( 'social_title', 'social_description' ) as $field ) {
				if ( ! empty( $own[ $field ] ) ) {
					$out[ $field ] = array(
						'value' => $own[ $field ],
						'from'  => 'language',
					);
				}
			}
			$image = Uich_L10n_Live_Tools::image_value( Uich_L10n_Live_Tools::image( (int) $post->ID, $lang ) );
			if ( $image ) {
				$out['share_image'] = array(
					'value' => $image,
					'from'  => 'language',
				);
			}
			return $out;
		}

		/**
		 * `get_post_metadata`.
		 *
		 * @param mixed  $value   Short-circuit value.
		 * @param int    $post_id Post ID.
		 * @param string $key     Meta key.
		 * @param bool   $single  Single.
		 * @return mixed
		 */
		public function meta( $value, $post_id, $key = '', $single = false ) {
			if ( self::META !== $key || null !== $value || $this->reading ) {
				return $value;
			}
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang ) {
				return $value;
			}
			// A template the units bundle listed is an overlay object: no need to load it.
			$bundled = Uich_L10n_Units::in_bundle( (int) $post_id, $lang );
			$mode    = ! $bundled && Uich_L10n_Overlay_Posts::is_overlay( (int) $post_id ); // A page, post or CPT entry: gated values.
			if ( ! $mode && ! $bundled && ! in_array( get_post_type( (int) $post_id ), Uich_L10n_Languages::overlay_post_types(), true ) ) {
				return $value;
			}
			$units = $mode ? Uich_L10n_Overlay_Posts::values( (int) $post_id, $lang ) : Uich_L10n_Units::values( 'post', (int) $post_id, $lang );
			if ( ! array_filter( array_keys( $units ), array( __CLASS__, 'is_seo_key' ) ) ) {
				return $value;
			}
			$this->reading = true;
			try {
				$record = get_post_meta( (int) $post_id, self::META, true );
			} finally {
				$this->reading = false;
			}
			if ( ! is_array( $record ) ) {
				$record = array();
			}
			// Not derived yet: start from the live page head, as Uich_SEO_Record::get() would.
			if ( empty( $record['built_at'] ) && ! isset( $record['derived']['head'] ) && class_exists( 'Uich_SEO_Head' ) && method_exists( 'Uich_SEO_Head', 'page_trusted' ) ) {
				$record['derived']         = isset( $record['derived'] ) && is_array( $record['derived'] ) ? $record['derived'] : array();
				$record['derived']['head'] = (array) Uich_SEO_Head::page_trusted( (int) $post_id );
			}
			return array( self::apply( $record, $units ) );
		}

		/**
		 * Write translated SEO units into a record's head view.
		 *
		 * @param array $record Stored record.
		 * @param array $units  key => value.
		 * @return array
		 */
		public static function apply( array $record, array $units ) {
			$map  = array(
				'title'              => array( array( 'title' ) ),
				'description'        => array( array( 'description' ) ),
				'social_title'       => array( array( 'og', 'og:title' ), array( 'twitter', 'twitter:title' ) ),
				'social_description' => array( array( 'og', 'og:description' ), array( 'twitter', 'twitter:description' ) ),
			);
			$head = isset( $record['derived']['head'] ) && is_array( $record['derived']['head'] ) ? $record['derived']['head'] : array();
			foreach ( $map as $field => $targets ) {
				$key = 'f:meta:' . self::META . '.' . $field;
				if ( ! isset( $units[ $key ] ) || '' === $units[ $key ] ) {
					continue;
				}
				foreach ( $targets as $i => $path ) {
					if ( 1 === count( $path ) ) {
						$head[ $path[0] ] = $units[ $key ];
					} elseif ( 0 === $i || ! empty( $head[ $path[0] ][ $path[1] ] ) ) {
						// og:* always; twitter:* only where the page sets it.
						$head[ $path[0] ]             = isset( $head[ $path[0] ] ) && is_array( $head[ $path[0] ] ) ? $head[ $path[0] ] : array();
						$head[ $path[0] ][ $path[1] ] = $units[ $key ];
					}
				}
			}
			$record['derived']         = isset( $record['derived'] ) && is_array( $record['derived'] ) ? $record['derived'] : array();
			$record['derived']['head'] = $head;
			return $record;
		}

		/**
		 * Whether a unit key is one of the SEO fields.
		 *
		 * @param string $key Unit key.
		 * @return bool
		 */
		public static function is_seo_key( $key ) {
			// The derived description (`.auto_description`) is not a head field: Uich_L10n_Overlay_Raw::seo_resolved() reads it.
			return 0 === strpos( (string) $key, 'f:meta:' . self::META . '.' ) && 'f:meta:' . self::META . '.auto_description' !== (string) $key;
		}
	}
}
