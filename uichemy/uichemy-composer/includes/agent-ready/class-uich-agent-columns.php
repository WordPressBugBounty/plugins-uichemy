<?php
/**
 * "Markdown page" column on the WordPress Pages, Posts and custom post type lists.
 *
 * One cell per row shows whether AI agents get a Markdown copy of that post,
 * and why not when they don't, using the same checks as the Markdown page
 * itself. A shared post links to its .md file (View) and to the dashboard's
 * page editor (Edit), so an owner can check and fix a copy from the list.
 *
 * Shown only while Agent Ready and its Markdown pages are on, and only for the
 * post types that have Markdown pages.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_Agent_Columns' ) ) {

	/**
	 * Admin list column.
	 */
	class Uich_Agent_Columns {

		/**
		 * Column ID.
		 */
		const COLUMN = 'uich_agent_md';

		/**
		 * Hook in (admin only).
		 *
		 * @return void
		 */
		public static function init() {
			if ( is_admin() ) {
				add_action( 'load-edit.php', array( __CLASS__, 'screen' ) );
			}
		}

		/**
		 * On a post list screen: add the column when this type has Markdown pages.
		 *
		 * @return void
		 */
		public static function screen() {
			$type = isset( $GLOBALS['typenow'] ) && '' !== $GLOBALS['typenow'] ? (string) $GLOBALS['typenow'] : 'post';
			if ( ! self::type_on( $type ) || ! current_user_can( 'edit_posts' ) ) {
				return;
			}
			add_filter( 'manage_edit-' . $type . '_columns', array( __CLASS__, 'columns' ), 30 );
			add_action( 'manage_' . $type . '_posts_custom_column', array( __CLASS__, 'cell' ), 10, 2 );
			add_action( 'admin_head', array( __CLASS__, 'style' ) );
		}

		/**
		 * Whether posts of this type get Markdown pages.
		 *
		 * @param string $type Post type.
		 * @return bool
		 */
		private static function type_on( $type ) {
			if ( ! Uich_Agent_Settings::value( 'agent_pages.enabled', true ) || ! Uich_Agent_Settings::value( 'agent_pages.md_urls', true ) ) {
				return false;
			}
			if ( ! in_array( $type, Uich_Agent_Tools::candidate_types(), true ) ) {
				return false;
			}
			$only = (array) Uich_Agent_Settings::value( 'agent_pages.post_types', array() );
			return ! $only || in_array( $type, $only, true );
		}

		/**
		 * Add the column before the author / date columns.
		 *
		 * @param array $columns Columns.
		 * @return array
		 */
		public static function columns( $columns ) {
			$label = __( 'Markdown page', 'uichemy' );
			$out   = array();
			foreach ( (array) $columns as $key => $name ) {
				if ( in_array( $key, array( 'author', 'comments', 'date' ), true ) && ! isset( $out[ self::COLUMN ] ) ) {
					$out[ self::COLUMN ] = $label;
				}
				$out[ $key ] = $name;
			}
			if ( ! isset( $out[ self::COLUMN ] ) ) {
				$out[ self::COLUMN ] = $label;
			}
			return $out;
		}

		/**
		 * Why AI gets no copy of a post, or '' when it gets one. Mirrors the
		 * checks the Markdown page applies to a single post.
		 *
		 * @param WP_Post $post Post.
		 * @return string
		 */
		private static function reason( WP_Post $post ) {
			if ( 'publish' !== $post->post_status || '' !== (string) $post->post_password ) {
				return __( 'Not public', 'uichemy' );
			}
			if ( get_post_meta( $post->ID, Uich_Agent_Pages::META_HIDE, true ) || Uich_Agent_Access::seo_excluded( $post ) ) {
				return __( 'Hidden from AI', 'uichemy' );
			}
			if ( Uich_Agent_Access::restricted( $post ) ) {
				return __( 'Members only', 'uichemy' );
			}
			if ( Uich_Agent_Access::excluded_path( (string) wp_parse_url( (string) get_permalink( $post ), PHP_URL_PATH ) ) ) {
				return __( 'Left out', 'uichemy' );
			}
			if ( ! Uich_Agent_Settings::value( 'agent_pages.include_noindex', false ) && Uich_Agent_Access::noindex( $post ) ) {
				return __( 'Noindex', 'uichemy' );
			}
			return '';
		}

		/**
		 * Render one cell.
		 *
		 * @param string $column  Column ID.
		 * @param int    $post_id Post ID.
		 * @return void
		 */
		public static function cell( $column, $post_id ) {
			if ( self::COLUMN !== $column ) {
				return;
			}
			$post = get_post( $post_id );
			if ( ! $post instanceof WP_Post ) {
				return;
			}
			$reason = self::reason( $post );
			if ( '' !== $reason ) {
				printf( '<span class="uich-ai-page is-off"><span class="uich-ai-dot" aria-hidden="true"></span>%s</span>', esc_html( $reason ) );
				return;
			}
			$edited = '' !== (string) get_post_meta( $post->ID, Uich_Agent_Pages::META_MD, true );
			$md     = Uich_Agent_Urls::md_url( (string) get_permalink( $post ) );
			$title  = '' !== get_the_title( $post ) ? get_the_title( $post ) : __( '(no title)', 'uichemy' );

			// The state is always shown; View and Edit are WordPress row actions, which
			// appear when the row is hovered or focused, like the title column's links.
			printf(
				'<span class="uich-ai-page %1$s" title="%2$s"><span class="uich-ai-dot" aria-hidden="true"></span>%3$s</span>',
				$edited ? 'is-edited' : 'is-auto',
				esc_attr( $edited ? __( 'AI reads your edited copy of this page.', 'uichemy' ) : __( 'AI reads a copy made from the page automatically.', 'uichemy' ) ),
				esc_html( $edited ? __( 'Edited', 'uichemy' ) : __( 'Automatic', 'uichemy' ) )
			);
			echo '<div class="row-actions">';
			printf(
				'<span class="view"><a href="%1$s" target="_blank" rel="noopener">%2$s<span class="screen-reader-text"> %3$s</span></a></span>',
				esc_url( $md ),
				esc_html__( 'View', 'uichemy' ),
				/* translators: %s: post title */
				esc_html( sprintf( __( 'the Markdown page of %s (opens in a new tab)', 'uichemy' ), $title ) )
			);
			if ( current_user_can( 'manage_options' ) ) {
				printf(
					' | <span class="edit"><a href="%1$s">%2$s<span class="screen-reader-text"> %3$s</span></a></span>',
					esc_url( admin_url( 'admin.php?page=uichemy#/agent-ready?md=' . (int) $post->ID ) ),
					esc_html__( 'Edit', 'uichemy' ),
					/* translators: %s: post title */
					esc_html( sprintf( __( 'the Markdown page of %s', 'uichemy' ), $title ) )
				);
			}
			echo '</div>';
		}

		/**
		 * Column styles.
		 *
		 * @return void
		 */
		public static function style() {
			echo '<style>
.column-' . esc_attr( self::COLUMN ) . '{width:9.5em}
/* WordPress shows row actions on hover; also on keyboard focus anywhere in the row. */
#the-list tr:focus-within .column-' . esc_attr( self::COLUMN ) . ' .row-actions{position:static}
.uich-ai-page{display:flex;align-items:center;gap:6px}
.uich-ai-page.is-off{color:#646970}
.uich-ai-dot{width:7px;height:7px;border-radius:50%;flex:none;background:#00a32a}
.uich-ai-page.is-edited .uich-ai-dot{background:#2271b1}
.uich-ai-page.is-off .uich-ai-dot{background:transparent;border:1.5px solid #a7aaad;width:6px;height:6px}
</style>';
		}
	}
}
