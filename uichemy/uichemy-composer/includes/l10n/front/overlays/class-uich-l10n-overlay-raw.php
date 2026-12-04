<?php
/**
 * UiChemy Multilingual: values third-party code reads raw from a post, shown
 * in the request language (one page for every language).
 *
 * Pages, posts and CPT entries are one post for every language, so code that
 * reads `$post->post_title` / `post_excerpt` / `post_content` instead of the
 * filtered functions sees the default language. Most readers go through a
 * filter (the_title, get_the_excerpt, the_content, get_post_metadata, get_pages:
 * Uich_L10n_Overlay_Posts). This class covers the raw readers that have a
 * place to hook and a visible effect on a page:
 *   - UiChemy SEO (`uichemy_seo_resolved`): a title taken from the page's H1,
 *     a description taken from its first paragraph or its excerpt (the SEO
 *     record derives them from the stored, default-language content) are
 *     mapped to the units that translate that text; sharing values that
 *     follow them follow. A post not live in the language keeps its source
 *     text and points its canonical to the default-language address.
 *   - Automatic excerpts: Uich_L10n_Overlay_Posts::auto_excerpt() (core's
 *     trimming on a copy of the post with the translated content, so a
 *     `<!--more-->` or `<!--nextpage-->` split works too).
 *   - Hello Elementor's `<meta name="description">` (raw `post_excerpt` of the
 *     queried post): printed with the excerpt in the request language.
 *   - WooCommerce `wcSettings.storePages` titles (raw `post_title`): rewritten
 *     in the inline settings before scripts print.
 * `$post->post_title` read directly, `get_post_field( …, 'raw' )` and direct SQL
 * stay in the default language (the accepted limit, OS/build-g/raw-read-paths.md).
 * Nothing here writes to the database or to a cache.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Overlay_Raw' ) ) {

	/**
	 * Raw read paths, in the request language.
	 */
	class Uich_L10n_Overlay_Raw {

		/**
		 * Hooks added?
		 *
		 * @var bool
		 */
		private static $done = false;


		/**
		 * Add the hooks (secondary-language requests only: called by the post overlay's register()).
		 *
		 * @return void
		 */
		public static function register() {
			if ( self::$done ) {
				return;
			}
			self::$done = true;
			add_filter( 'uichemy_seo_resolved', array( __CLASS__, 'seo_resolved' ), 30, 2 );
			if ( did_action( 'wp' ) ) {
				self::themes();
			} else {
				add_action( 'wp', array( __CLASS__, 'themes' ), 20 );
			}
			add_action( 'wp_print_footer_scripts', array( __CLASS__, 'woo_store_pages' ), 2 );
			add_filter( 'uichemy_seo_markdown_cache_key', array( __CLASS__, 'md_key' ), 10, 2 );
			add_filter( 'uichemy_seo_markdown_html', array( __CLASS__, 'md_html' ), 10, 2 );
			add_filter( 'url_to_postid', array( __CLASS__, 'url_to_postid' ), 10, 1 );
			add_filter( 'post_title', array( __CLASS__, 'display_field' ), 10, 3 );
			add_filter( 'post_excerpt', array( __CLASS__, 'display_field' ), 10, 3 );
			add_filter( 'list_pages', array( __CLASS__, 'list_pages' ), 10, 2 );
		}

		/**
		 * `post_title` / `post_excerpt` (sanitize_post_field() in the display
		 * contexts: get_post_field( 'post_title', $id ), get_post( $id, OBJECT,
		 * 'display' )): the value in the request language when it still is the
		 * stored one. The 'raw' context (and $post->post_title) is untouched.
		 *
		 * @param mixed  $value   Value.
		 * @param int    $post_id Post ID.
		 * @param string $context Context.
		 * @return mixed
		 */
		public static function display_field( $value, $post_id = 0, $context = 'display' ) {
			if ( ! is_string( $value ) || '' === $value || 'raw' === $context || (int) $post_id <= 0 || '' === Uich_L10n_Overlays::lang() || ! Uich_L10n_Overlay_Posts::is_overlay( (int) $post_id ) ) {
				return $value;
			}
			$key  = 'post_title' === current_filter() ? 'f:post_title' : 'f:post_excerpt';
			$post = get_post( (int) $post_id );
			$raw  = $post instanceof WP_Post ? (string) ( 'f:post_title' === $key ? $post->post_title : $post->post_excerpt ) : '';
			if ( $value !== $raw ) {
				return $value;
			}
			$t = Uich_L10n_Overlay_Posts::unit( (int) $post_id, $key );
			return null === $t ? $value : $t;
		}

		/**
		 * `list_pages` (Walker_PageDropdown, wp_dropdown_pages()): the page title
		 * in the request language.
		 *
		 * @param string       $title Title.
		 * @param WP_Post|null $page  Page.
		 * @return string
		 */
		public static function list_pages( $title, $page = null ) {
			if ( ! $page instanceof WP_Post || '' === Uich_L10n_Overlays::lang() || (string) $title !== (string) $page->post_title || ! Uich_L10n_Overlay_Posts::is_overlay( $page ) ) {
				return $title;
			}
			$t = Uich_L10n_Overlay_Posts::unit( (int) $page->ID, 'f:post_title' );
			return null === $t ? $title : $t;
		}

		/**
		 * `url_to_postid`: an address with a post's slugs in the request language
		 * (the agent page `/fr/<slug>.md` is looked up this way) is read with the
		 * stored slugs, which core's rewrite rules know. One query.
		 *
		 * @param string $url URL.
		 * @return string
		 */
		public static function url_to_postid( $url ) {
			global $wpdb;
			$lang = Uich_L10n_Overlays::lang();
			$path = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
			if ( '' === $lang || '' === trim( $path, '/' ) ) {
				return $url;
			}
			$segments = array_values( array_filter( explode( '/', $path ), 'strlen' ) );
			$want     = array();
			foreach ( $segments as $segment ) {
				$want[] = sanitize_title( rawurldecode( $segment ) );
			}
			$types = self::addressed_types();
			if ( ! $want || ! $types ) {
				return $url;
			}
			$table  = Uich_L10n_Schema::units_table();
			$in     = implode( ',', array_fill( 0, count( $want ), '%s' ) );
			$tin    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			$states = implode( ',', array_fill( 0, count( Uich_L10n_Units::VISIBLE ), '%s' ) );
			$rows   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT u.value, p.post_name, p.post_type FROM {$table} u INNER JOIN {$wpdb->posts} p ON p.ID = u.object_id WHERE u.object_type = 'post' AND u.lang = %s AND u.ukey = 'f:slug' AND u.state IN ({$states}) AND u.value IN ({$in}) AND p.post_type IN ({$tin}) AND p.post_status = 'publish'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					array_merge( array( $lang ), Uich_L10n_Units::VISIBLE, $want, $types )
				),
				ARRAY_A
			);
			// The last segment is a post's own slug (any type). A segment before it can
			// only be an ancestor's slug: a post of the same hierarchical type, never a
			// rewrite base (`projects`, `product`) that some post took as its slug.
			$last = array(); // slug => array( post_name, post_type ).
			$up   = array(); // post type => slug => post_name.
			foreach ( (array) $rows as $row ) {
				if ( (string) $row['value'] !== (string) $row['post_name'] ) {
					$last[ (string) $row['value'] ] = array( (string) $row['post_name'], (string) $row['post_type'] );
					if ( is_post_type_hierarchical( (string) $row['post_type'] ) ) {
						$up[ (string) $row['post_type'] ][ (string) $row['value'] ] = (string) $row['post_name'];
					}
				}
			}
			if ( ! $last ) {
				return $url;
			}
			$parts = explode( '/', $path );
			$end   = count( $parts ) - 1;
			while ( $end > 0 && '' === $parts[ $end ] ) {
				--$end;
			}
			$own   = sanitize_title( rawurldecode( $parts[ $end ] ) );
			$type  = isset( $last[ $own ] ) ? $last[ $own ][1] : '';
			$above = array();
			if ( '' !== $type ) {
				$above = isset( $up[ $type ] ) ? $up[ $type ] : array(); // Ancestors share the post's type.
			} elseif ( count( $up ) ) {
				$above = call_user_func_array( 'array_merge', array_values( $up ) ); // The post kept its own slug: any page type.
			}
			$next = array();
			foreach ( $parts as $i => $segment ) {
				$key = sanitize_title( rawurldecode( $segment ) );
				if ( '' !== $segment && $i === $end && isset( $last[ $key ] ) ) {
					$next[] = $last[ $key ][0];
				} elseif ( '' !== $segment && $i < $end && isset( $above[ $key ] ) ) {
					$next[] = $above[ $key ];
				} else {
					$next[] = $segment;
				}
			}
			return str_replace( $path, implode( '/', $next ), (string) $url );
		}

		/**
		 * Post types whose posts have an address per language (`f:slug`): the
		 * page types, and WooCommerce products when they are translated.
		 *
		 * @return string[]
		 */
		private static function addressed_types() {
			$types = Uich_L10n_Languages::post_types();
			if ( in_array( 'product', Uich_L10n_Languages::overlay_post_types(), true ) ) {
				$types[] = 'product';
			}
			return array_values( array_unique( $types ) );
		}

		/**
		 * Whether a post is shown with its units in place on its own address:
		 * a page, post or CPT entry, or a WooCommerce product.
		 *
		 * @param WP_Post|int $post Post.
		 * @return bool
		 */
		private static function own_page( $post ) {
			$post = get_post( $post );
			if ( ! $post instanceof WP_Post ) {
				return false;
			}
			return Uich_L10n_Overlay_Posts::is_overlay( $post ) || ( 'product' === $post->post_type && in_array( 'product', self::addressed_types(), true ) );
		}

		/*
		-------------------------------------------------------------------
		 * UiChemy SEO agent pages (`/fr/<page>.md`).
		 * -----------------------------------------------------------------
		 */

		/**
		 * The meta key of a post's cached Markdown in a language: the SEO module's
		 * key + `_{lang}` (the default language keeps the module's own key).
		 * Uich_L10n_Overlay_Posts::units_changed() drops it when the units change.
		 *
		 * @param string $key Meta key.
		 * @param int    $id  Post ID.
		 * @return string
		 */
		public static function md_key( $key, $id = 0 ) {
			$lang = Uich_L10n_Overlays::lang();
			return '' !== $lang && '' !== (string) $key && self::own_page( (int) $id ) ? $key . '_' . sanitize_key( $lang ) : $key;
		}

		/**
		 * The HTML the Markdown body is made from, in the request language. The
		 * SEO module reads the stored sections (Composer raw_html through Twig
		 * only, or the stored post content through do_blocks()): here each
		 * section gets its units before Twig (as the pipeline writer writes
		 * them), and post content gets its block / classic units. Elementor
		 * pages are already translated (their data is read through the meta
		 * filter); a Composer Builder document is left as the module built it.
		 *
		 * @param string $html HTML.
		 * @param int    $id   Post ID.
		 * @return string
		 */
		public static function md_html( $html, $id = 0 ) {
			$lang = Uich_L10n_Overlays::lang();
			$post = get_post( (int) $id );
			if ( '' === $lang || ! $post instanceof WP_Post || ! self::own_page( $post ) || ! Uich_L10n_Overlay_Posts::values( $post->ID, $lang ) ) {
				return $html;
			}
			if ( class_exists( 'Uich_CB_Content' ) && Uich_CB_Content::is_enabled( $post->ID ) ) {
				return $html;
			}
			$builder = class_exists( 'UiChemy_Builder_Registry' ) ? (string) UiChemy_Builder_Registry::detect_post_builder( $post->ID ) : '';
			if ( 'elementor' === $builder ) {
				return $html;
			}
			$driver = '' !== $builder && class_exists( 'UiChemy_Builder_Registry' ) ? UiChemy_Builder_Registry::get( $builder ) : null;
			if ( $driver && $driver->is_available() ) {
				$sections = $driver->load_sections( $post->ID, 'content' );
				if ( is_array( $sections ) && $sections ) {
					return self::md_sections( $post, $sections, $lang );
				}
			}
			$raw = Uich_L10n_Overlay_Posts::content_in( $post, (string) $post->post_content );
			if ( '' === trim( $raw ) ) {
				return $html;
			}
			$out = has_blocks( $raw ) ? do_blocks( $raw ) : wpautop( $raw );
			return do_shortcode( shortcode_unautop( $out ) ) . "\n";
		}

		/**
		 * Composer sections for the Markdown body, translated, as the SEO module lists them.
		 *
		 * @param WP_Post $post     Post.
		 * @param array[] $sections Sections ({ uid, label, settings }).
		 * @param string  $lang     Language code.
		 * @return string
		 */
		private static function md_sections( WP_Post $post, array $sections, $lang ) {
			$values = Uich_L10n_Overlay_Posts::values( $post->ID, $lang );
			$out    = '';
			foreach ( $sections as $section ) {
				$label = isset( $section['label'] ) ? strtolower( trim( (string) $section['label'] ) ) : '';
				$raw   = isset( $section['settings']['raw_html'] ) ? (string) $section['settings']['raw_html'] : '';
				$uid   = isset( $section['uid'] ) ? (string) $section['uid'] : '';
				if ( '' === trim( $raw ) || '' === $uid || in_array( $label, array( 'header', 'footer', 'site header', 'site footer' ), true ) ) {
					continue;
				}
				$units = array();
				foreach ( $values as $key => $value ) {
					if ( 0 === strpos( (string) $key, 't:' ) ) {
						$units[ (string) $key ] = (string) $value;
					}
				}
				if ( $units && class_exists( 'Uich_L10n_Section_Units' ) ) {
					$raw = (string) Uich_L10n_Section_Units::apply( $raw, $units, $uid ); // Spans checked by the writer.
				}
				if ( class_exists( 'Uich_Dynamic' ) && Uich_Dynamic::has_dynamic( $raw ) ) {
					Uich_Dynamic::boot();
					$raw = (string) Uich_Dynamic::render_authored(
						$raw,
						array(
							'post'      => Uich_Dynamic::post_provider( $post ),
							'site'      => class_exists( 'Uich_SEO_Settings' ) && method_exists( 'Uich_SEO_Settings', 'twig_site' ) ? Uich_SEO_Settings::twig_site() : null,
							'widget_id' => $uid,
						),
						(int) $post->ID
					);
				}
				$out .= $raw . "\n";
			}
			return $out;
		}

		/*
		-------------------------------------------------------------------
		 * UiChemy SEO.
		 * -----------------------------------------------------------------
		 */

		/**
		 * `uichemy_seo_resolved` (30).
		 *
		 * @param array        $out  Resolved head values.
		 * @param WP_Post|null $post Post (singular objects).
		 * @return array
		 */
		public static function seo_resolved( $out, $post = null ) {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || ! is_array( $out ) || ! $post instanceof WP_Post || ! self::own_page( $post ) ) {
				return $out;
			}
			if ( Uich_L10n_Overlay_Posts::is_overlay( $post ) && ! Uich_L10n_Overlay_Posts::live( $post->ID, $lang ) ) {
				// Not live here (switched off, excluded, untranslated): the source text, the
				// default-language address as canonical (wp_robots adds noindex).
				if ( isset( $out['canonical']['value'] ) && '' !== (string) $out['canonical']['value'] ) {
					$out['canonical']['value'] = Uich_L10n_Links_Filter::permalink_in( (int) $post->ID, Uich_L10n_Languages::default_code() );
				}
				$out['exclude_ai'] = true; // Not in this language's llms.txt, no .md page or link there.
				return $out;
			}
			// Title taken from the page's H1 (the SEO record's derived head).
			if ( isset( $out['title']['from'], $out['title']['value'] ) && 'h1' === $out['title']['from'] ) {
				$core = isset( $out['title']['core'] ) ? (string) $out['title']['core'] : '';
				$t    = '' === $core ? null : self::translate_text( (int) $post->ID, $lang, $core, false );
				if ( null !== $t ) {
					$value                 = (string) $out['title']['value'];
					$at                    = strpos( $value, $core );
					$out['title']['value'] = false === $at ? $value : substr_replace( $value, $t, $at, strlen( $core ) );
					$out['title']['core']  = $t;
					if ( isset( $out['social_title']['from'], $out['social_title']['value'] ) && 'title' === $out['social_title']['from'] && $core === (string) $out['social_title']['value'] ) {
						$out['social_title']['value'] = $t;
					}
				}
			}
			// Description taken from the first paragraph, the content or the excerpt.
			if ( isset( $out['description']['from'], $out['description']['value'] ) && '' !== (string) $out['description']['value'] ) {
				$from = (string) $out['description']['from'];
				$old  = (string) $out['description']['value'];
				$t    = null;
				if ( 'excerpt' === $from ) {
					$ex = Uich_L10n_Overlay_Posts::unit( (int) $post->ID, 'f:post_excerpt', $lang );
					$t  = null === $ex ? null : self::clip( self::plain( $ex ) );
				} elseif ( in_array( $from, array( 'first-paragraph', 'content' ), true ) ) {
					$t = self::translate_text( (int) $post->ID, $lang, $old, true );
				}
				if ( null !== $t && '' !== $t ) {
					$out['description']['value'] = $t;
					if ( isset( $out['social_description']['from'], $out['social_description']['value'] ) && 'description' === $out['social_description']['from'] && $old === (string) $out['social_description']['value'] ) {
						$out['social_description']['value'] = $t;
					}
				}
			}
			return $out;
		}

		/**
		 * The translation of a text taken from a post's stored content: the unit
		 * whose source reads the same (or starts with it, for a text cut with "…").
		 *
		 * @param int    $id   Post ID.
		 * @param string $lang Language code.
		 * @param string $text Text (plain).
		 * @param bool   $clip Cut the result like the SEO module cuts a description.
		 * @return string|null
		 */
		public static function translate_text( $id, $lang, $text, $clip ) {
			$want = self::plain( $text );
			if ( '' === $want ) {
				return null;
			}
			$cut    = '…' === ( function_exists( 'mb_substr' ) ? mb_substr( $want, -1 ) : substr( $want, -3 ) );
			$prefix = $cut ? rtrim( function_exists( 'mb_substr' ) ? mb_substr( $want, 0, -1 ) : substr( $want, 0, -3 ) ) : $want;
			$values = Uich_L10n_Overlay_Posts::values( (int) $id, $lang );
			foreach ( Uich_L10n_Overlay_Posts::sources( (int) $id, $lang ) as $key => $source ) {
				if ( 0 === strpos( (string) $key, 'f:slug' ) || 0 === strpos( (string) $key, 'ovr:' ) || false !== strpos( (string) $source, '{{' ) || ! isset( $values[ $key ] ) ) {
					continue;
				}
				$src = self::plain( $source );
				if ( '' === $src || ( $src !== $want && ! ( $cut && '' !== $prefix && 0 === strpos( $src, $prefix ) ) ) ) {
					continue;
				}
				$value = self::plain( $values[ $key ] );
				if ( '' === $value ) {
					continue;
				}
				return ( $clip || $cut ) ? self::clip( $value ) : $value;
			}
			return null;
		}

		/**
		 * Plain text: tags (and bare unit tags, placeholders) out, entities decoded, spaces collapsed.
		 *
		 * @param string $text Text.
		 * @return string
		 */
		private static function plain( $text ) {
			$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		}

		/**
		 * Cut a description like the SEO module does.
		 *
		 * @param string $text Text.
		 * @return string
		 */
		private static function clip( $text ) {
			return class_exists( 'Uich_SEO_Deriver' ) && method_exists( 'Uich_SEO_Deriver', 'clip' ) ? (string) Uich_SEO_Deriver::clip( $text, Uich_SEO_Deriver::DESC_MAX ) : (string) $text;
		}

		/*
		-------------------------------------------------------------------
		 * Themes.
		 * -----------------------------------------------------------------
		 */

		/**
		 * `wp` (20): theme raw reads with a known hook.
		 *
		 * @return void
		 */
		public static function themes() {
			if ( '' === Uich_L10n_Overlays::lang() ) {
				return;
			}
			// Hello Elementor prints get_queried_object()->post_excerpt as the description.
			if ( function_exists( 'hello_elementor_add_description_meta_tag' ) && false !== has_action( 'wp_head', 'hello_elementor_add_description_meta_tag' ) ) {
				$at = has_action( 'wp_head', 'hello_elementor_add_description_meta_tag' );
				remove_action( 'wp_head', 'hello_elementor_add_description_meta_tag', $at );
				add_action( 'wp_head', array( __CLASS__, 'hello_description' ), $at );
			}
		}

		/**
		 * Hello Elementor's description tag, with the excerpt in the request language.
		 *
		 * @return void
		 */
		public static function hello_description() {
			$post = get_queried_object();
			if ( ! apply_filters( 'hello_elementor_description_meta_tag', true ) || ! is_singular() || ! $post instanceof WP_Post || empty( $post->post_excerpt ) ) {
				return;
			}
			$text = (string) $post->post_excerpt;
			if ( Uich_L10n_Overlay_Posts::is_overlay( $post ) ) {
				$t    = Uich_L10n_Overlay_Posts::unit( (int) $post->ID, 'f:post_excerpt' );
				$text = null === $t ? $text : $t;
			} else {
				$text = (string) apply_filters( 'get_the_excerpt', $text, $post ); // Products and other one-object types.
			}
			echo '<meta name="description" content="' . esc_attr( wp_strip_all_tags( $text ) ) . '">' . "\n";
		}

		/*
		-------------------------------------------------------------------
		 * WooCommerce.
		 * -----------------------------------------------------------------
		 */

		/**
		 * `wp_print_footer_scripts` (2, after WooCommerce added `wcSettings` at 1):
		 * the store pages' titles in the request language.
		 *
		 * @return void
		 */
		public static function woo_store_pages() {
			$lang = Uich_L10n_Overlays::lang();
			if ( '' === $lang || ! function_exists( 'wp_scripts' ) || ! wp_script_is( 'wc-settings', 'enqueued' ) ) {
				return;
			}
			$scripts = wp_scripts();
			$before  = $scripts->get_data( 'wc-settings', 'before' );
			if ( ! is_array( $before ) ) {
				return;
			}
			$changed = false;
			foreach ( $before as $i => $code ) {
				if ( ! is_string( $code ) || ! preg_match( "/var wcSettings = JSON\\.parse\\( decodeURIComponent\\( '([^']*)' \\) \\);/", $code, $m ) ) {
					continue;
				}
				$data = json_decode( rawurldecode( $m[1] ), true );
				if ( ! is_array( $data ) || empty( $data['storePages'] ) || ! is_array( $data['storePages'] ) ) {
					continue;
				}
				$ids = array();
				foreach ( $data['storePages'] as $page ) {
					if ( is_array( $page ) && ! empty( $page['id'] ) ) {
						$ids[] = (int) $page['id'];
					}
				}
				Uich_L10n_Overlay_Posts::load( $ids, $lang ); // One units query for all of them.
				$touched = false;
				foreach ( $data['storePages'] as $k => $page ) {
					if ( ! is_array( $page ) || empty( $page['id'] ) || ! Uich_L10n_Overlay_Posts::is_overlay( (int) $page['id'] ) ) {
						continue;
					}
					$t = Uich_L10n_Overlay_Posts::unit( (int) $page['id'], 'f:post_title', $lang );
					if ( null !== $t && $t !== $page['title'] ) {
						$data['storePages'][ $k ]['title'] = $t;
						$touched                           = true;
					}
				}
				if ( $touched ) {
					$next         = "var wcSettings = JSON.parse( decodeURIComponent( '" . esc_js( rawurlencode( (string) wp_json_encode( $data ) ) ) . "' ) );";
					$before[ $i ] = str_replace( $m[0], $next, $code );
					$changed      = true;
				}
			}
			if ( $changed ) {
				$scripts->add_data( 'wc-settings', 'before', $before );
			}
		}
	}
}
