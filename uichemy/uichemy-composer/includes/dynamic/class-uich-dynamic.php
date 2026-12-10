<?php
/**
 * Uich_Dynamic — facade for the dynamic-data engine.
 *
 * Loads the engine + providers + filters + functions, builds the auto-detected context
 * (post/site/user/request, product on Woo singles, loop item where relevant), and renders a
 * template string. The Composer/Atom widget calls Uich_Dynamic::render_html() inside render().
 *
 * Swap-out point: to move to Symfony Twig later, replace the body of render() with a Twig
 * Environment call using the same $context — nothing else in the plugin changes.
 *
 * @package Uichemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_Dynamic' ) ) {
	class Uich_Dynamic {

		/**
		 * Post meta set when the post was last saved by a user without
		 * `unfiltered_html` (see record_editor_trust()).
		 */
		const UNTRUSTED_EDIT_META = '_uich_untrusted_edit';

		private static $loaded = false;

		/**
		 * Depth of untrusted renders in progress (see untrusted()).
		 *
		 * @var int
		 */
		private static $untrusted = 0;

		/**
		 * Documents whose templates are being rendered, innermost last (see push_document()).
		 *
		 * @var int[]
		 */
		private static $documents = array();

		/**
		 * Posts whose content `the_content` is filtering right now, innermost last
		 * (the global post when the filter started; see enter_content()).
		 *
		 * @var int[]
		 */
		private static $content_owners = array();

		/**
		 * Parallel to $documents: whether each entry is NESTED content (a synced pattern,
		 * another post's content) that adds its own restrictions to the document around it
		 * instead of replacing it.
		 *
		 * @var bool[]
		 */
		private static $nested = array();

		/**
		 * Posts whose content expand_post_content() is rendering, innermost last.
		 *
		 * @var int[]
		 */
		private static $expanding = array();

		/**
		 * Trust state of posts about to be updated (see note_post_update()).
		 *
		 * @var array<int,array>
		 */
		private static $pending_updates = array();

		/**
		 * Is the template being rendered from an UNTRUSTED author?
		 *
		 * WordPress lets only users with `unfiltered_html` publish code; everyone else's
		 * content is filtered and may only show what they themselves may read. Template text
		 * is code, so a template from an author without `unfiltered_html` runs in this mode:
		 * functions see published, public content only, viewer-gated fields stay closed
		 * whoever is viewing, and the output is filtered like the author's own HTML.
		 *
		 * @return bool
		 */
		public static function is_untrusted() {
			return self::$untrusted > 0;
		}

		/**
		 * Run a callback as an untrusted render.
		 *
		 * @param callable $fn Callback.
		 * @return mixed
		 */
		public static function untrusted( callable $fn ) {
			++self::$untrusted;
			try {
				return $fn();
			} finally {
				--self::$untrusted;
			}
		}

		/**
		 * Declare the document (template or post) whose content is about to render, so trust
		 * is judged by ITS author (a Theme Builder header renders on every page, but belongs
		 * to the template, not to the page it appears on). Pair with pop_document().
		 *
		 * A NESTED document (a synced pattern or another post's content shown inside this
		 * one) is judged by its own writer AND by the document it is shown in: it keeps its
		 * own restrictions inside a trusted page, and gains nothing from it.
		 *
		 * @param int  $id     Post id.
		 * @param bool $nested Content nested in the current document.
		 * @return void
		 */
		public static function push_document( $id, $nested = false ) {
			self::$documents[] = (int) $id;
			self::$nested[]    = (bool) $nested;
		}

		/** Undo push_document(). */
		public static function pop_document() {
			array_pop( self::$documents );
			array_pop( self::$nested );
		}

		/**
		 * Pushes for the_content runs, so each leave pops only what its enter pushed.
		 *
		 * @var bool[]
		 */
		private static $content_pushes = array();

		/**
		 * the_content (first): the current post's writer joins the trust chain.
		 *
		 * @param string $content Content.
		 * @return string
		 */
		public static function enter_the_content( $content ) {
			$id     = (int) get_the_ID();
			$pushed = $id > 0;
			if ( $pushed ) {
				self::push_document( $id, true );
			}
			self::$content_pushes[] = $pushed;
			return $content;
		}

		/**
		 * the_content (last): undo enter_the_content().
		 *
		 * @param string $content Content.
		 * @return string
		 */
		public static function leave_the_content( $content ) {
			if ( array_pop( self::$content_pushes ) ) {
				self::pop_document();
			}
			return $content;
		}

		/**
		 * The page-level document when nothing has been pushed: Elementor's current
		 * document, else the current post.
		 *
		 * @return int
		 */
		private static function host_document_id() {
			if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->documents ) ) {
				$doc = \Elementor\Plugin::$instance->documents->get_current();
				if ( $doc && method_exists( $doc, 'get_main_id' ) ) {
					$id = (int) $doc->get_main_id();
					if ( $id ) {
						return $id;
					}
				}
			}
			return (int) get_the_ID();
		}

		/**
		 * Every document whose writer decides the current render: the innermost
		 * document, plus each document it is nested in up to the first one that is
		 * not nested (or the page itself).
		 *
		 * @return int[]
		 */
		private static function trust_chain() {
			$chain = array();
			for ( $i = count( self::$documents ) - 1; $i >= 0; $i-- ) {
				$chain[] = (int) self::$documents[ $i ];
				if ( empty( self::$nested[ $i ] ) ) {
					return array_values( array_unique( $chain ) );
				}
			}
			$chain[] = self::host_document_id();
			return array_values( array_unique( $chain ) );
		}

		/**
		 * Synced pattern (core/block) starts rendering: its blocks belong to the
		 * pattern's writer, inside the page that shows it.
		 *
		 * @param array $parsed_block Block being rendered.
		 * @return array
		 */
		public static function enter_synced_pattern( $parsed_block ) {
			$ref = self::synced_pattern_ref( $parsed_block );
			if ( $ref ) {
				self::push_document( $ref, true );
			}
			return $parsed_block;
		}

		/**
		 * Synced pattern finished rendering: undo enter_synced_pattern().
		 *
		 * @param string $content      Rendered block.
		 * @param array  $parsed_block Block.
		 * @return string
		 */
		public static function leave_synced_pattern( $content, $parsed_block ) {
			$ref = self::synced_pattern_ref( $parsed_block );
			if ( $ref && self::$documents && (int) end( self::$documents ) === $ref && end( self::$nested ) ) {
				self::pop_document();
			}
			return $content;
		}

		/**
		 * The pattern post a core/block block shows, or 0.
		 *
		 * @param mixed $parsed_block Block.
		 * @return int
		 */
		private static function synced_pattern_ref( $parsed_block ) {
			if ( ! is_array( $parsed_block ) || ! isset( $parsed_block['blockName'] ) || 'core/block' !== $parsed_block['blockName'] ) {
				return 0;
			}
			return isset( $parsed_block['attrs']['ref'] ) ? absint( $parsed_block['attrs']['ref'] ) : 0;
		}

		/**
		 * Render another post's content (a loop item, a selected post) inside the current
		 * document. The viewer must be allowed to see that post, and its blocks are judged
		 * by its own writer as well as by the document around it.
		 *
		 * @param WP_Post|int $post Post.
		 * @return string
		 */
		public static function expand_post_content( $post ) {
			$post = get_post( $post );
			if ( ! $post instanceof WP_Post || ! self::can_expand_post( $post ) ) {
				return '';
			}
			// The page's own content is judged by the page alone, as when the theme prints it.
			self::push_document( $post->ID, (int) $post->ID !== (int) get_the_ID() );
			self::$expanding[] = (int) $post->ID;
			try {
				// Its shortcodes already ran; the document's own shortcode pass must not run
				// what that pass printed as text.
				$html = apply_filters( 'the_content', $post->post_content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Intentional WordPress core integration hook (the_content) so post content renders identically to the theme.
				return class_exists( 'UiChemy_Inert_Shortcodes' ) ? UiChemy_Inert_Shortcodes::apply( $html ) : $html;
			} finally {
				array_pop( self::$expanding );
				self::pop_document();
			}
		}

		/**
		 * Is the_content running for a post expand_post_content() pushed (rather than for
		 * the page)? Lets a Theme Builder template leave that post as the owner.
		 *
		 * @return bool
		 */
		public static function expanding_post_content() {
			return self::$expanding && self::$documents
				&& (int) end( self::$documents ) === (int) end( self::$expanding );
		}

		/**
		 * May this post's content be expanded for the current viewer? The page being
		 * shown always; otherwise a post the template may list (Uich_Functions::post_visible())
		 * that is either published or readable by the viewer.
		 *
		 * @param WP_Post $post Post.
		 * @return bool
		 */
		public static function can_expand_post( WP_Post $post ) {
			if ( (int) $post->ID === (int) get_the_ID() ) {
				return true;
			}
			if ( class_exists( 'Uich_Functions' ) && method_exists( 'Uich_Functions', 'post_visible' ) && ! Uich_Functions::post_visible( $post ) ) {
				return false;
			}
			$status = get_post_status_object( (string) get_post_status( $post ) );
			if ( $status && ! empty( $status->public ) ) {
				return true;
			}
			return current_user_can( 'read_post', $post->ID );
		}

		/**
		 * The post whose content is rendering: a pushed document, else Elementor's current
		 * document, else the current post.
		 *
		 * @return int
		 */
		public static function current_document_id() {
			if ( self::$documents ) {
				return (int) end( self::$documents );
			}
			return self::host_document_id();
		}

		/**
		 * May this document's templates use the full engine? Its author holds
		 * `unfiltered_html`, and so did whoever saved it last: an editor without it
		 * can change an admin's post (core REST, the block editor), and that text
		 * must not run with the admin's trust. With no document at all, the current
		 * user decides.
		 *
		 * Without an id, the current document decides, and nested content (a synced
		 * pattern, another post's content) is trusted only when it AND every document
		 * it is shown in are (trust_chain()).
		 *
		 * @param int $post_id Post id (0 = current document).
		 * @return bool
		 */
		public static function author_trusted( $post_id = 0 ) {
			if ( $post_id ) {
				return self::document_trusted( (int) $post_id );
			}
			$chain = self::trust_chain();
			foreach ( $chain as $id ) {
				if ( ! self::document_trusted( $id ) ) {
					return false;
				}
			}
			if ( self::$content_owners ) {
				// Post content shown inside another document (a theme-builder template
				// wrapping the post, V-22): the post's own text runs with ITS author's
				// trust, never the template's. Both must hold it.
				$owner = (int) end( self::$content_owners );
				if ( $owner > 0 && ! in_array( $owner, $chain, true ) && ! self::document_trusted( $owner ) ) {
					return false;
				}
			}
			return true;
		}

		/**
		 * author_trusted() for one document.
		 *
		 * @param int $post_id Post id (0 = no document: the current user decides).
		 * @return bool
		 */
		private static function document_trusted( $post_id ) {
			$post_id = (int) $post_id;
			if ( ! $post_id ) {
				$trusted = current_user_can( 'unfiltered_html' );
			} else {
				$trusted = self::post_trusted( $post_id );
			}
			/**
			 * Filter whether a document's templates run with the full engine.
			 *
			 * @param bool $trusted Author holds unfiltered_html.
			 * @param int  $post_id Document id (0 when there is none).
			 */
			return (bool) apply_filters( 'uich_dynamic_author_trusted', $trusted, $post_id );
		}

		/**
		 * Render author-written HTML with the trust its author has earned: the full engine
		 * for a trusted author, otherwise an untrusted render (published content only,
		 * viewer-gated fields closed, raw output filtered with wp_kses_post() - so Twig can
		 * never print markup the author could not have saved). The template's own static
		 * markup is not re-filtered: it went through kses when it was saved.
		 *
		 * @param string $html      Template.
		 * @param array  $overrides Extra context.
		 * @param int    $post_id   Document id (0 = current document).
		 * @return string
		 */
		public static function render_authored( $html, array $overrides = array(), $post_id = 0 ) {
			if ( ! self::has_dynamic( $html ) ) {
				return $html;
			}
			/**
			 * Filter the language a section's dynamic content is read in ('' = the request's own).
			 * A builder canvas open in a language renders its loops (products, categories,
			 * {{ post.title }}) in that language, though its address has no language prefix.
			 *
			 * @param string $lang    Language code, or ''.
			 * @param int    $post_id Document id (0 = current document).
			 */
			$lang   = (string) apply_filters( 'uich_dynamic_render_lang', '', (int) $post_id );
			$pushed = '' !== $lang && class_exists( 'Uich_L10n_Context' );
			if ( $pushed ) {
				Uich_L10n_Context::push( $lang ); // Always paired with pop(), even for a refused code.
			}
			try {
				if ( self::author_trusted( $post_id ) && self::caller_may_use_trust() ) {
					return self::render_html( $html, $overrides );
				}
				return self::render_untrusted_html( $html, $overrides );
			} finally {
				if ( $pushed ) {
					Uich_L10n_Context::pop();
				}
			}
		}

		/**
		 * A REST or AJAX render (a block, widget or element preview) can carry markup
		 * the signed-in caller sent, not what the author saved. There the caller's own
		 * right to author code also bounds the trust. Signed-out requests cannot send
		 * markup to these renders, and normal page views are judged by the author alone.
		 *
		 * @return bool
		 */
		private static function caller_may_use_trust() {
			$api = ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || wp_doing_ajax();
			if ( ! $api || ! is_user_logged_in() ) {
				return true;
			}
			return current_user_can( 'unfiltered_html' );
		}

		/**
		 * An untrusted render, filtered like the author's own HTML afterwards.
		 *
		 * The template's markup went through kses when it was saved, but the values
		 * Twig fills in did not: `{% set u = "javascript:…" %}<a href="{{ u }}">`
		 * passes the save check (it only sees `{{ u }}`) and printed a script URL.
		 * Filtering the rendered HTML gives those values the same rules.
		 *
		 * @param string $html      Template.
		 * @param array  $overrides Extra context.
		 * @return string
		 */
		public static function render_untrusted_html( $html, array $overrides = array() ) {
			return wp_kses_post(
				(string) self::untrusted(
					function () use ( $html, $overrides ) {
						return self::render_html( $html, $overrides );
					}
				)
			);
		}

		/**
		 * A post's author and its last editor hold `unfiltered_html`.
		 *
		 * @param int $post_id Post id.
		 * @return bool
		 */
		private static function post_trusted( $post_id ) {
			$author = (int) get_post_field( 'post_author', (int) $post_id );
			return $author > 0 && user_can( $author, 'unfiltered_html' )
				&& ! get_post_meta( (int) $post_id, self::UNTRUSTED_EDIT_META, true );
		}

		/**
		 * `the_content` starts (first callback): remember whose content it is.
		 *
		 * @param string $content Content.
		 * @return string
		 */
		public static function enter_content( $content ) {
			if ( self::$next_owner ) {
				$owner = self::$next_owner;
			} elseif ( self::expanding_post_content() ) {
				$owner = (int) end( self::$expanding );
			} else {
				$owner = (int) get_the_ID();
			}
			self::$content_owners[] = $owner;
			self::$next_owner       = 0;
			return $content;
		}

		/**
		 * Owner of the next `the_content` run (content_of()), 0 = the global post.
		 *
		 * @var int
		 */
		private static $next_owner = 0;

		/**
		 * Filter another post's content through `the_content` as that post's (a dynamic
		 * field or tag printing post X inside page Y): its blocks are judged by X's author.
		 *
		 * @param int    $post_id Post whose content it is.
		 * @param string $content Its content.
		 * @return string
		 */
		public static function content_of( $post_id, $content ) {
			$was              = self::$next_owner;
			self::$next_owner = (int) $post_id;
			try {
				// Its shortcodes already ran; the document's own shortcode pass must not run
				// what that pass printed as text.
				$html = (string) apply_filters( 'the_content', $content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, so post content renders as the theme renders it.
				return class_exists( 'UiChemy_Inert_Shortcodes' ) ? UiChemy_Inert_Shortcodes::apply( $html ) : $html;
			} finally {
				self::$next_owner = $was;
			}
		}

		/**
		 * `the_content` ends (last callback).
		 *
		 * @param string $content Content.
		 * @return string
		 */
		public static function leave_content( $content ) {
			array_pop( self::$content_owners );
			return $content;
		}

		/** Register the editor-preview + field-introspection REST routes. */
		public static function init() {
			add_filter( 'the_content', array( __CLASS__, 'enter_content' ), -PHP_INT_MAX );
			add_filter( 'the_content', array( __CLASS__, 'leave_content' ), PHP_INT_MAX );
			add_action( 'post_updated', array( __CLASS__, 'note_post_update' ), 10, 3 );
			add_action( 'wp_insert_post', array( __CLASS__, 'record_editor_trust' ), 10, 3 );
			add_action( 'uich_cb/cb_content_saved', array( __CLASS__, 'record_content_trust' ) );
			// Section writes through a builder driver (Bricks, Elementor, Gutenberg) too.
			add_action( 'uichemy/builder/after_write', array( __CLASS__, 'record_content_trust' ) );
			// A post's content shown inside another document (a builder template, a
			// page that embeds it) is judged by its own writer as well as the host's.
			add_filter( 'the_content', array( __CLASS__, 'enter_the_content' ), 0 );
			add_filter( 'the_content', array( __CLASS__, 'leave_the_content' ), PHP_INT_MAX );
			// Content of a removed account keeps that account's restrictions under its new author.
			add_action( 'delete_user', array( __CLASS__, 'keep_trust_on_reassign' ), 10, 2 );
			add_action( 'remove_user_from_blog', array( __CLASS__, 'keep_trust_on_blog_reassign' ), 10, 3 );
			// Synced patterns are judged by their own writer inside the page (push_document()).
			add_filter( 'render_block_data', array( __CLASS__, 'enter_synced_pattern' ), 10, 1 );
			add_filter( 'render_block', array( __CLASS__, 'leave_synced_pattern' ), 10, 2 );
			add_action( 'rest_api_init', array( __CLASS__, 'register_preview_route' ) );
			add_action( 'rest_api_init', array( __CLASS__, 'register_fields_route' ) );
			add_action( 'rest_api_init', array( __CLASS__, 'register_entities_route' ) );
		}

		/**
		 * Remember a post's author, status and content just before an update, so
		 * record_editor_trust() can tell a publish or an author change from an edit.
		 *
		 * @param int     $post_id     Post id.
		 * @param WP_Post $post_after  Post after the update.
		 * @param WP_Post $post_before Post before the update.
		 * @return void
		 */
		public static function note_post_update( $post_id, $post_after, $post_before ) {
			if ( ! $post_after instanceof WP_Post || ! $post_before instanceof WP_Post ) {
				return;
			}
			self::$pending_updates[ (int) $post_id ] = array(
				'author_changed'  => (int) $post_before->post_author !== (int) $post_after->post_author,
				'old_author'      => (int) $post_before->post_author,
				'status_changed'  => $post_before->post_status !== $post_after->post_status,
				'content_changed' => $post_before->post_content !== $post_after->post_content,
			);
		}

		/**
		 * Remember whether the user saving a post holds `unfiltered_html`, for
		 * author_trusted(). A save with no user (cron, WP-CLI without --user)
		 * leaves the mark as it was; a save by a user without it sets the mark.
		 *
		 * A trusted user's save clears it only when it changes the content. Any
		 * other save (publishing, a new author, a Quick Edit of the title or slug, a
		 * meta-box save) does not review the content, so the content keeps the
		 * restrictions of whoever wrote it. Moving a post away
		 * from an author without `unfiltered_html` marks it for the same reason.
		 *
		 * @param int          $post_id Post id.
		 * @param WP_Post|null $post    Post (unused).
		 * @param bool         $update  Whether this was an update of an existing post.
		 * @return void
		 */
		public static function record_editor_trust( $post_id, $post = null, $update = false ) {
			unset( $post );
			$post_id = (int) $post_id;
			$change  = isset( self::$pending_updates[ $post_id ] ) ? self::$pending_updates[ $post_id ] : null;
			unset( self::$pending_updates[ $post_id ] );
			if ( ! $post_id || ! get_current_user_id() || wp_is_post_revision( $post_id ) ) {
				return;
			}
			if ( ! current_user_can( 'unfiltered_html' ) ) {
				update_post_meta( $post_id, self::UNTRUSTED_EDIT_META, 1 );
				return;
			}
			// An update that never passed through wp_update_post() (wp_publish_post())
			// changes only the status.
			if ( $update && null === $change ) {
				return;
			}
			// Only a save that changes the content itself is a review of it. Publishing,
			// changing the author, a Quick Edit of the title or slug, or a meta-box save
			// leaves the content as whoever wrote it, so the mark stays.
			if ( $change && ! $change['content_changed'] ) {
				if ( $change['author_changed'] && $change['old_author'] > 0 && ! user_can( $change['old_author'], 'unfiltered_html' ) ) {
					update_post_meta( $post_id, self::UNTRUSTED_EDIT_META, 1 );
				}
				return;
			}
			delete_post_meta( $post_id, self::UNTRUSTED_EDIT_META );
		}

		/**
		 * A builder save of the document itself: the saving user's trust decides.
		 *
		 * @param int $post_id Post id.
		 * @return void
		 */
		public static function record_content_trust( $post_id ) {
			$post_id = (int) $post_id;
			if ( ! $post_id || ! get_current_user_id() || wp_is_post_revision( $post_id ) ) {
				return;
			}
			if ( current_user_can( 'unfiltered_html' ) ) {
				delete_post_meta( $post_id, self::UNTRUSTED_EDIT_META );
			} else {
				update_post_meta( $post_id, self::UNTRUSTED_EDIT_META, 1 );
			}
		}

		/**
		 * A user without `unfiltered_html` is deleted and their posts go to someone
		 * else: mark those posts, so they keep the restrictions they were written under.
		 *
		 * @param int      $user_id  User being deleted.
		 * @param int|null $reassign User receiving their posts.
		 * @return void
		 */
		public static function keep_trust_on_reassign( $user_id, $reassign = null ) {
			$user_id = (int) $user_id;
			if ( ! $user_id || ! $reassign || user_can( $user_id, 'unfiltered_html' ) ) {
				return;
			}
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off lookup on user deletion, mirroring core's own reassignment query.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_author = %d AND post_type <> 'revision'", $user_id ) );
			foreach ( (array) $ids as $id ) {
				update_post_meta( (int) $id, self::UNTRUSTED_EDIT_META, 1 );
			}
		}

		/**
		 * keep_trust_on_reassign() for a user removed from one site of a network.
		 *
		 * @param int $user_id  User being removed.
		 * @param int $blog_id  Site.
		 * @param int $reassign User receiving their posts.
		 * @return void
		 */
		public static function keep_trust_on_blog_reassign( $user_id, $blog_id, $reassign = 0 ) {
			if ( ! $reassign ) {
				return;
			}
			$switch = is_multisite() && (int) $blog_id && (int) $blog_id !== get_current_blog_id();
			if ( $switch ) {
				switch_to_blog( (int) $blog_id );
			}
			try {
				self::keep_trust_on_reassign( $user_id, $reassign );
			} finally {
				if ( $switch ) {
					restore_current_blog();
				}
			}
		}

		/**
		 * Who may use the dynamic-data editor routes: users who can edit posts and whose
		 * role is not set to "No Access" in the Role Manager.
		 */
		public static function can_use_routes() {
			if ( ! current_user_can( 'edit_posts' ) ) {
				return false;
			}
			return ! class_exists( 'UiChemy_Roles' ) || UiChemy_Roles::can_edit();
		}

		public static function register_preview_route() {
			register_rest_route(
				'uichemy/v1',
				'/atom-preview',
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'render_preview' ),
					'permission_callback' => array( __CLASS__, 'can_use_routes' ),
				)
			);
		}

		public static function register_fields_route() {
			register_rest_route(
				'uichemy/v1',
				'/atom-fields',
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_fields' ),
					'permission_callback' => array( __CLASS__, 'can_use_routes' ),
				)
			);
		}

		public static function register_entities_route() {
			register_rest_route(
				'uichemy/v1',
				'/atom-entities',
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_entities' ),
					'permission_callback' => array( __CLASS__, 'can_use_routes' ),
				)
			);
		}

		/**
		 * Search real posts or terms for the Loop tab's visual pickers (Only-these-IDs / Exclude /
		 * Category). Returns [{ id, label, slug }]. `include` (CSV of ids/slugs) resolves already-
		 * selected values to labels so chips survive a reload. Read-only, capped, public types only.
		 */
		public static function get_entities( $request ) {
			return new WP_REST_Response(
				self::entities(
					array(
						'kind'      => (string) $request->get_param( 'kind' ),
						'search'    => (string) $request->get_param( 'search' ),
						'include'   => (string) $request->get_param( 'include' ),
						'taxonomy'  => (string) $request->get_param( 'taxonomy' ),
						'post_type' => (string) $request->get_param( 'post_type' ),
						'limit'     => (int) $request->get_param( 'limit' ),
					)
				),
				200
			);
		}

		/**
		 * Resolve concrete records to real ids — the engine behind both the picker REST route and
		 * describe_site( action="entities" ). Params: kind (posts|terms|users), search, include
		 * (CSV of ids/slugs), taxonomy, post_type (one or a CSV), limit.
		 *
		 * @param array $params Lookup parameters.
		 * @return array<int,array{id:int,label:string,slug:string}>
		 */
		public static function entities( array $params = array() ) {
			$raw_kind = isset( $params['kind'] ) ? (string) $params['kind'] : '';
			$kind     = in_array( $raw_kind, array( 'terms', 'users' ), true ) ? $raw_kind : 'posts';
			$search   = sanitize_text_field( isset( $params['search'] ) ? (string) $params['search'] : '' );
			$include  = array_filter( array_map( 'trim', explode( ',', isset( $params['include'] ) ? (string) $params['include'] : '' ) ) );
			$limit    = isset( $params['limit'] ) ? (int) $params['limit'] : 0;
			$out      = array();

			if ( 'users' === $kind ) {
				// The same line core's wp/v2/users draws: without list_users, only
				// people with published posts, and never a search by email.
				$list_users = current_user_can( 'list_users' );
				$args       = array(
					'number'  => $limit > 0 ? $limit : 30,
					'orderby' => 'display_name',
					'order'   => 'ASC',
				);
				if ( $search ) {
					$args['search']         = '*' . $search . '*';
					$args['search_columns'] = $list_users
						? array( 'display_name', 'user_login', 'user_nicename', 'user_email' )
						: array( 'display_name', 'user_nicename' );
				}
				if ( $include ) {
					// Ids, or slugs (user_nicename) resolved to ids. Nothing that matches
					// means nothing comes back, never every user.
					$ids   = array_map( 'intval', array_filter( $include, 'is_numeric' ) );
					$slugs = array_values( array_diff( $include, array_filter( $include, 'is_numeric' ) ) );
					if ( $slugs ) {
						$ids = array_merge(
							$ids,
							array_map(
								'intval',
								get_users(
									array(
										'nicename__in' => array_map( 'sanitize_title', $slugs ),
										'fields'       => 'ID',
									)
								)
							)
						);
					}
					$args = array(
						'include' => $ids ? $ids : array( 0 ),
						'number'  => 0,
					);
				}
				if ( ! $list_users ) {
					$args['has_published_posts'] = true;
				}
				foreach ( get_users( $args ) as $u ) {
					$out[] = array(
						'id'    => (int) $u->ID,
						'label' => $u->display_name ? $u->display_name : $u->user_login,
						'slug'  => $u->user_nicename,
					);
				}
				return $out;
			}

			if ( 'terms' === $kind ) {
				$taxonomy = sanitize_key( isset( $params['taxonomy'] ) ? (string) $params['taxonomy'] : '' );
				if ( ! $taxonomy || ! taxonomy_exists( $taxonomy ) ) {
					$taxonomy = 'category';
				}
				$args = array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'number'     => $limit > 0 ? $limit : 50,
				);
				if ( $search ) {
					$args['search'] = $search;
				}
				if ( $include ) {
					// Resolve selected values (slugs or ids) regardless of search.
					$args  = array(
						'taxonomy'   => $taxonomy,
						'hide_empty' => false,
						'number'     => 0,
					);
					$ids   = array_filter( $include, 'is_numeric' );
					$slugs = array_values( array_diff( $include, $ids ) );
					if ( $ids ) {
						$args['include'] = array_map( 'intval', $ids );
					}
					if ( $slugs ) {
						$args['slug'] = $slugs;
					}
				}
				$terms = get_terms( $args );
				if ( ! is_wp_error( $terms ) ) {
					foreach ( $terms as $t ) {
						$out[] = array(
							'id'    => (int) $t->term_id,
							'label' => $t->name,
							'slug'  => $t->slug,
						);
					}
				}
			} else {
				// One type, or several comma separated (a loop over more than one).
				$post_type = array_values(
					array_filter(
						array_map( 'sanitize_key', explode( ',', isset( $params['post_type'] ) ? (string) $params['post_type'] : '' ) ),
						'post_type_exists'
					)
				);
				if ( ! $post_type ) {
					$post_type = array( 'post' );
				}
				$args = array(
					'post_type'        => $post_type,
					'post_status'      => array( 'publish', 'private', 'draft', 'pending' ),
					'posts_per_page'   => $limit > 0 ? $limit : 30,
					'orderby'          => 'date',
					'order'            => 'DESC',
					'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- Intentional; VIP-only advisory, acceptable for this query.
				);
				if ( $search ) {
					$args['s'] = $search;
				}
				if ( $include ) {
					// Ids, or slugs (post_name) resolved to ids. Nothing that matches means
					// nothing comes back: an empty post__in would return every post.
					$ids   = array_map( 'intval', array_filter( $include, 'is_numeric' ) );
					$slugs = array_values( array_diff( $include, array_filter( $include, 'is_numeric' ) ) );
					if ( $slugs ) {
						$ids = array_merge(
							$ids,
							array_map(
								'intval',
								get_posts(
									array(
										'post_type'        => $post_type,
										'post_name__in'    => array_map( 'sanitize_title', $slugs ),
										'post_status'      => array( 'publish', 'private', 'draft', 'pending' ),
										'fields'           => 'ids',
										'posts_per_page'   => count( $slugs ),
										'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- Same query as above.
									)
								)
							)
						);
					}
					$args['post__in']       = $ids ? $ids : array( 0 );
					$args['posts_per_page'] = max( 1, count( $args['post__in'] ) );
					$args['orderby']        = 'post__in';
					unset( $args['s'] );
				}
				$q = new WP_Query( $args );
				foreach ( $q->posts as $p ) {
					// Unpublished titles only to someone who may read that post (an
					// author their own drafts, an editor everyone's), and nothing
					// Visibility hides from this user.
					$public = 'publish' === $p->post_status && is_post_type_viewable( $p->post_type );
					if ( ! $public && ! current_user_can( 'read_post', $p->ID ) ) {
						continue;
					}
					if ( class_exists( 'Uich_CB_Visibility' ) && Uich_CB_Visibility::is_hidden( $p->ID ) ) {
						continue;
					}
					$out[] = array(
						'id'    => (int) $p->ID,
						'label' => $p->post_title ? $p->post_title : '#' . $p->ID,
						'slug'  => $p->post_name,
					);
				}
				wp_reset_postdata();
			}

			return $out;
		}

		/**
		 * Introspect the site's real custom fields (UiChemy Custom Fields / ACF / JetEngine / registered meta)
		 * per provider, plus the list of public post types - so the visual picker can
		 * list actual field names instead of making the user type meta('key'). Each
		 * field carries a `metaKey` the picker compiles to post.meta('key').
		 */
		public static function get_fields() {
			return new WP_REST_Response( self::fields_map(), 200 );
		}

		/**
		 * The field map itself — shared by the picker REST route and describe_site().
		 *
		 * Buckets are PROVIDER KINDS, not object types: they name the Twig provider a
		 * field is reachable through, which is what the picker and a model both need.
		 * `options` is one of them and is NOT `post`: an options-page field belongs to
		 * no post, so filing it under `post` advertises a token that can never resolve
		 * - and bind-field then confirms it, which is worse than not listing it.
		 *
		 * Sourced from includes/fields/ rather than reading ACF directly, so the
		 * picker, describe-site and uichemy-composer/custom-fields all report the same
		 * types, choices, sub-fields and return formats. They used to drift: the
		 * picker's own map typed link, taxonomy, post_object, google_map and
		 * flexible_content all as "text", and dropped every sub-field, so a model
		 * could build a repeater loop and had no way to learn its body's field names.
		 *
		 * @return array{post:array,product:array,user:array,term:array,options:array,postTypes:array}
		 */
		public static function fields_map() {
			$out = array(
				'post'      => array(),
				'product'   => array(),
				'user'      => array(),
				'term'      => array(),
				'options'   => array(),
				'postTypes' => array(),
			);

			// Public post types → for the loop "Post type" select.
			foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $pt ) {
				$out['postTypes'][] = array(
					'value' => $pt->name,
					'label' => $pt->labels->singular_name,
				);
			}

			// Custom fields (UiChemy Custom Fields / ACF / JetEngine / registered meta) are a Pro tag: Free
			// resolves nothing but the five free fields, so listing them in the picker
			// would only offer bindings that render empty. Post types stay — the Loop
			// tab's "Post type" select is a Free feature and holds no field data.
			//
			// Returns the ARRAY. It used to return a WP_REST_Response here, which
			// get_fields() then wrapped a second time and describe_site() handed to a
			// model where it expected { post: [], product: [] } - invisible on Pro,
			// broken on every Free install.
			if ( ! uichemy_is_pro() ) {
				return $out;
			}

			$out = self::merge_provider_fields( $out );

			/** Let extensions add provider fields (Meta Box, Pods, custom). */
			return apply_filters( 'uich_dynamic_introspected_fields', $out );
		}

		/**
		 * Fold every active field provider's definitions into the picker buckets.
		 *
		 * @param array $out The map being built.
		 * @return array
		 */
		private static function merge_provider_fields( $out ) {
			if ( ! class_exists( 'Uich_Field_Registry' ) ) {
				return $out;
			}

			foreach ( self::introspection_targets() as $row ) {
				$bucket = $row['bucket'];
				$target = $row['target'];

				foreach ( Uich_Field_Registry::flat_definitions( $target ) as $def ) {
					$entry = self::picker_entry( $def );

					// A field on `product` is also on `post` as far as the Twig
					// engine is concerned (Uich_Product_Provider extends the post
					// provider), but the picker wants it under Products.
					$in = $bucket;

					if ( 'post' === $bucket && ! empty( $def['object_subtypes'] ) && in_array( 'product', (array) $def['object_subtypes'], true ) ) {
						$in = 'product';
					}

					if ( ! isset( $out[ $in ] ) ) {
						$out[ $in ] = array();
					}

					// First provider wins on a name collision, and the collision is
					// reported rather than hidden - with ACF and JetEngine both
					// defining a name, whichever the template reads through decides
					// the value, and that is worth knowing before binding it.
					//
					// The same NAME on two different post types is not a collision:
					// the token is identical and each type resolves its own field.
					// Dropping the second entry hid it from every template of that
					// type, so widen the first entry's postTypes instead.
					foreach ( $out[ $in ] as $i => $existing ) {
						if ( $existing['key'] !== $entry['key'] ) {
							continue;
						}

						$had = isset( $existing['postTypes'] ) ? (array) $existing['postTypes'] : array();
						$new = isset( $entry['postTypes'] ) ? (array) $entry['postTypes'] : array();

						// Either one unscoped means it already reaches every type.
						if ( $had && $new ) {
							$out[ $in ][ $i ]['postTypes'] = array_values( array_unique( array_merge( $had, $new ) ) );
						} elseif ( ! $new ) {
							unset( $out[ $in ][ $i ]['postTypes'] );
						}

						continue 2;
					}

					$out[ $in ][] = $entry;
				}
			}

			return $out;
		}

		/**
		 * The object types the picker introspects, keyed by the bucket they land in.
		 *
		 * Every registered post type is walked rather than only `post`, because a
		 * single flat unbounded bucket offers a `jet_case` field as a candidate on a
		 * `movie` template, where it can never resolve.
		 *
		 * @return array<int,array{bucket:string,target:array}>
		 */
		private static function introspection_targets() {
			$targets = array();

			foreach ( get_post_types( array(), 'names' ) as $post_type ) {
				$targets[] = array(
					'bucket' => 'post',
					'target' => array(
						'object_type'    => 'post',
						'object_subtype' => $post_type,
						'object_id'      => 0,
						'acf_id'         => '',
						'label'          => 'post / ' . $post_type,
					),
				);
			}

			foreach ( get_taxonomies( array(), 'names' ) as $taxonomy ) {
				$targets[] = array(
					'bucket' => 'term',
					'target' => array(
						'object_type'    => 'term',
						'object_subtype' => $taxonomy,
						'object_id'      => 0,
						'acf_id'         => '',
						'label'          => 'term / ' . $taxonomy,
					),
				);
			}

			$targets[] = array(
				'bucket' => 'user',
				'target' => array(
					'object_type'    => 'user',
					'object_subtype' => 'user',
					'object_id'      => 0,
					'acf_id'         => '',
					'label'          => 'user',
				),
			);

			$targets[] = array(
				'bucket' => 'options',
				'target' => array(
					'object_type'    => 'options',
					'object_subtype' => 'option',
					'object_id'      => 0,
					'acf_id'         => 'option',
					'label'          => 'site options',
				),
			);

			return $targets;
		}

		/**
		 * One normalised field definition as the picker's entry shape.
		 *
		 * The first four keys are the contract the picker JS reads (uich-dd-schema.js
		 * => extend()). Everything after them is additive: a model reading
		 * describe-site gets the type detail it needs, and the JS ignores keys it does
		 * not know.
		 *
		 * @param array $def Normalised definition from includes/fields/.
		 * @return array
		 */
		private static function picker_entry( $def ) {
			$entry = array(
				'key'      => 'meta_' . $def['name'],
				'label'    => '' !== (string) $def['label'] ? $def['label'] : $def['name'],
				'type'     => self::picker_type( $def ),
				'metaKey'  => $def['name'],
				'group'    => (string) $def['group'],
				'provider' => $def['provider'],
			);

			// The owning plugin's own type name, alongside our normalised shape.
			// A model that knows a field is an ACF `link` can print
			// {{ post.meta('cta').url }}; one told only "text" prints the whole
			// object and gets nothing.
			$entry['fieldType'] = $def['type'];

			if ( ! empty( $def['shape'] ) ) {
				$entry['shape'] = $def['shape'];
			}

			// Carried because it is NOT cosmetic. Verified:
			// {{ post.meta('hero').src('large') }} resolves for an Image ID and an
			// Image Array field and renders EMPTY for Image URL - while
			// describe-site's own binding hint recommends exactly that token.
			if ( null !== $def['return_format'] && '' !== (string) $def['return_format'] ) {
				$entry['returnFormat'] = $def['return_format'];
			}

			if ( ! empty( $def['required'] ) ) {
				$entry['required'] = true;
			}

			if ( ! empty( $def['choices'] ) ) {
				$entry['choices'] = $def['choices'];
			}

			if ( ! empty( $def['object_subtypes'] ) ) {
				$entry['postTypes'] = array_values( (array) $def['object_subtypes'] );
			}

			// acf_get_fields() and JetEngine's field store both return the top
			// level only. Without the sub-fields a model can build the repeater
			// loop and cannot write its body - it has no way to learn the names.
			if ( ! empty( $def['sub_fields'] ) ) {
				$entry['subFields'] = array();

				foreach ( (array) $def['sub_fields'] as $sub ) {
					$entry['subFields'][] = array(
						'metaKey'   => $sub['name'],
						'label'     => $sub['label'],
						'type'      => self::picker_type( $sub ),
						'fieldType' => $sub['type'],
					);
				}

				$entry['loopExample'] = sprintf(
					"{%% for row in post.meta('%s') %%}{{ row.%s }}{%% endfor %%}",
					$def['name'],
					isset( $entry['subFields'][0]['metaKey'] ) ? $entry['subFields'][0]['metaKey'] : 'field'
				);
			}

			// Flexible content: each layout has its own body, so the layout names
			// are the only way to know what a row can be.
			if ( ! empty( $def['layouts'] ) ) {
				$entry['layouts'] = array();

				foreach ( (array) $def['layouts'] as $layout ) {
					$entry['layouts'][] = array(
						'name'      => $layout['name'],
						'label'     => $layout['label'],
						'subFields' => wp_list_pluck( (array) $layout['sub_fields'], 'name' ),
					);
				}
			}

			if ( empty( $def['writable'] ) && '' !== (string) $def['reason'] ) {
				$entry['writable'] = false;
				$entry['reason']   = $def['reason'];
			}

			return $entry;
		}

		/**
		 * The picker's coarse value-type for a normalised definition.
		 *
		 * The picker only branches on a handful of these (it needs to know whether
		 * to offer a size selector for an image and a loop for an array), so the
		 * shape vocabulary is collapsed rather than passed through - the precise
		 * type travels as `fieldType`.
		 *
		 * @param array $def Normalised definition.
		 * @return string
		 */
		private static function picker_type( $def ) {
			$shape = isset( $def['value_shape'] ) ? $def['value_shape'] : 'string';

			$map = array(
				'string'   => 'text',
				'email'    => 'text',
				'choice'   => 'text',
				'html'     => 'html',
				'number'   => 'number',
				'bool'     => 'bool',
				'date'     => 'date',
				'datetime' => 'date',
				'time'     => 'text',
				'url'      => 'url',
				'image'    => 'image',
				'file'     => 'url',
				'array'    => 'array',
				'choices'  => 'array',
				'relation' => 'array',
				'rows'     => 'array',
				'object'   => 'object',
				'unknown'  => 'text',
			);

			return isset( $map[ $shape ] ) ? $map[ $shape ] : 'text';
		}

		// ============================================================
		// SITE INTROSPECTION (uichemy-composer/describe-site)
		// ============================================================

		/**
		 * Describe this site's CONTENT MODEL so an AI binds real data instead of guessing names.
		 *
		 * The picker already introspects fields and resolves entities for a human choosing from a
		 * dropdown; this is the same knowledge served to a model that has no dropdown. It is the
		 * mandatory first call before any dynamic loop, field binding, or template condition —
		 * every metaKey, taxonomy slug and id in the response is one that actually exists.
		 *
		 * action="schema" (default) returns the whole model in one payload: build readiness
		 * (`platform` — what check-config used to answer on its own), public post types,
		 * taxonomies, the custom-field map (every field provider), nav menus + locations, and WooCommerce.
		 * action="entities" resolves concrete records (kind=posts|terms|users) to real ids.
		 *
		 * Read-only, no side effects.
		 *
		 * @param array $args Ability input.
		 * @return array
		 */
		public static function describe_site( $args = array() ) {
			$args   = is_array( $args ) ? $args : array();
			$action = isset( $args['action'] ) ? sanitize_key( (string) $args['action'] ) : 'schema';

			if ( 'entities' === $action ) {
				$kind = isset( $args['kind'] ) ? (string) $args['kind'] : 'posts';

				// The picker falls back to "post" / "category"; an AI asking for a type that
				// does not exist must hear so, or it uses ids of the wrong type.
				$types = array_filter( array_map( 'trim', explode( ',', isset( $args['post_type'] ) ? (string) $args['post_type'] : '' ) ) );
				$bad   = array_values( array_diff( $types, array_filter( $types, 'post_type_exists' ) ) );
				if ( 'posts' === $kind && $bad ) {
					return new WP_Error( 'uich_unknown_post_type', sprintf( 'There is no post type "%s". The post types are: %s.', implode( '", "', $bad ), implode( ', ', get_post_types( array( 'public' => true ) ) ) ) );
				}
				$taxonomy = isset( $args['taxonomy'] ) ? trim( (string) $args['taxonomy'] ) : '';
				if ( 'terms' === $kind && '' !== $taxonomy && ! taxonomy_exists( $taxonomy ) ) {
					return new WP_Error( 'uich_unknown_taxonomy', sprintf( 'There is no taxonomy "%s". The taxonomies are: %s.', $taxonomy, implode( ', ', get_taxonomies( array( 'public' => true ) ) ) ) );
				}

				return array(
					'action'   => 'entities',
					'kind'     => in_array( $kind, array( 'terms', 'users' ), true ) ? $kind : 'posts',
					'entities' => self::entities( $args ),
				);
			}

			return self::describe_schema();
		}

		/**
		 * Every dynamic token this build can resolve, for an agent that would
		 * otherwise guess field names.
		 *
		 * describe_site() reports CUSTOM fields (every field provider) — the ones
		 * that differ per site. This reports the BUILT-IN ones, which don't: the
		 * accessors on each provider. Both matter, and a binding written from a
		 * guessed accessor renders empty rather than erroring, so there is nothing
		 * in the output to tell the author it was wrong.
		 *
		 * The catalog itself is generated from the picker schema, so the tokens
		 * offered to a human and the tokens offered to an agent are one list.
		 *
		 * @param array $args { provider?: string }
		 * @return array
		 */
		public static function list_fields( $args = array() ) {
			$args = is_array( $args ) ? $args : array();
			$only = isset( $args['provider'] ) ? sanitize_key( (string) $args['provider'] ) : '';

			if ( ! class_exists( 'Uich_DD_Catalog' ) ) {
				return array(
					'providers' => array(),
					'message'   => 'The token catalog is unavailable in this build.',
				);
			}

			$catalog = Uich_DD_Catalog::providers();
			$keys    = ( '' !== $only && isset( $catalog[ $only ] ) ) ? array( $only ) : array_keys( $catalog );

			$out = array();
			foreach ( $keys as $key ) {
				$entry = array(
					'label'  => $catalog[ $key ]['label'],
					'tokens' => Uich_DD_Catalog::tokens( $key ),
				);
				if ( ! empty( $catalog[ $key ]['extends'] ) ) {
					$entry['extends'] = $catalog[ $key ]['extends'];
				}
				$out[ $key ] = $entry;
			}

			$woo = class_exists( 'WooCommerce' );

			return array(
				'providers'     => $out,
				// Site-specific fields, so the agent doesn't have to make a second
				// call to describe-site just to learn a meta key.
				'custom_fields' => self::fields_map(),
				'notes'         => array(
					'usage'    => 'Print a token as-is. A field with an argument takes it in quotes, e.g. {{ post.meta(\'price\') }}.',
					'chaining' => 'A token whose "chains_to" is set returns another provider {{ post.author.name }}, {{ post.thumbnail.src(\'large\') }}.',
					'arrays'   => 'A type of "array" is what a {% for %} loop repeats over {% for c in product.categories %}{{ c.name }}{% endfor %}.',
					'custom'   => 'Anything under custom_fields is meta: reach it with meta(), never as a bare accessor.',
					'product'  => $woo
						? 'WooCommerce is active, so the "product" provider resolves on a product.'
						: 'WooCommerce is NOT active the "product" provider resolves to nothing on this site.',
					'cart'     => $woo
						? 'The "cart" provider resolves on EVERY page, not just the cart page, so a header badge or a mini-cart panel can be built in a header template. Where there is no customer session (the editor, REST, cron) it reports an empty cart rather than failing, so cart.count prints 0 and cart.is_empty is true. It is read-only: use cart_item.remove_url or an add-to-cart URL to change the cart, and the woo-add-to-cart tag for a product form.'
						: 'WooCommerce is NOT active the "cart" provider is absent on this site.',
				),
			);
		}

		/**
		 * The Composer Builder (composer-builder/), as a model needs to know it
		 * when it is the selected builder: what it can edit, and whether js will
		 * be stored. Null in every other mode, where it is not offered.
		 *
		 * @return array|null
		 */
		private static function describe_composer_builder() {
			if ( ! class_exists( 'Uich_CB_Content' ) || ! class_exists( 'UiChemy_Builder_Context' ) || ! UiChemy_Builder_Context::is_composer_mode() ) {
				return null;
			}

			$policy = class_exists( 'Uich_CB_Code_Policy' );

			return array(
				'available'    => true,
				'build_with'   => 'uichemy-composer/page and uichemy-composer/post: create, get-code, set-code, patch-code',
				'post_types'   => Uich_CB_Content::supported_post_types(),
				'can_store_js' => $policy && Uich_CB_Code_Policy::can_author_code() && Uich_CB_Code_Policy::custom_code_allowed(),
				'raw_html'     => $policy && Uich_CB_Code_Policy::can_author_code(),
				'note'         => 'One document per page - html, css, js, head_code, body_end_code - holding the whole page. When can_store_js is false, js is dropped on save; when raw_html is false, html is filtered.',
			);
		}

		/**
		 * The whole content model in one payload. See describe_site().
		 *
		 * @return array
		 */
		private static function describe_schema() {
			$fields = self::fields_map();

			$composer = self::describe_composer_builder();

			$schema = array(
				'action'          => 'schema',
				'site'            => array(
					'name'        => get_bloginfo( 'name' ),
					'url'         => home_url( '/' ),
					'description' => get_bloginfo( 'description' ),
					'language'    => get_bloginfo( 'language' ),
				),
				'platform'        => self::describe_platform(),
				'post_types'      => self::describe_post_types(),
				'taxonomies'      => self::describe_taxonomies(),
				'fields'          => $fields,
				// Which field-modelling plugins are here, and their edition. Without
				// this an empty `fields` map is indistinguishable from "this site has
				// no field plugin", and a model reads the first as the second and
				// hardcodes the page.
				'field_providers' => class_exists( 'Uich_Field_Registry' ) ? Uich_Field_Registry::status() : array(),
				'meta_keys'       => self::describe_registered_meta(),
				'menus'           => self::describe_menus(),
				'woocommerce'     => self::describe_woocommerce(),
				'binding_hints'   => array(
					'build'    => 'platform.builder names the page builder every write lands in (elementor | bricks | gutenberg | composer - composer keeps each whole page in one document). STOP if platform.ready is false and say what platform.builders gives as the reason. platform.header_footer_system and checks.elementor_active describe ELEMENTOR only - never gate a build on them.',
					'field'    => "{{ post.meta('metaKey') }} use the metaKey from fields.post / fields.product / fields.user / fields.term / fields.options, never a guessed name. An unknown name renders EMPTY rather than failing, so a guess yields a page that looks built and is blank.",
					'tokens'   => 'For the BUILT-IN accessors (post.title, product.price, product.sale_percentage, …) call uichemy-composer/dynamic (action="list-fields"). This payload only carries the custom fields.',
					'image'    => "{{ post.meta('metaKey').src('large') }} for an image field - but ONLY when the field stores an attachment ID or array. Check the entry's returnFormat: on an ACF image field set to \"Image URL\" this token renders EMPTY, because there is no id to derive a size from.",
					'repeater' => 'A repeater entry carries subFields and a ready loopExample. Its body binds row.<subFieldName>, not post.meta().',
					'options'  => 'fields.options are site-wide values on an ACF or JetEngine options page (UiChemy Custom Fields has none). They belong to no post, so a post.meta() token can never reach them.',
					'loop'     => 'Build listings with uichemy-composer/dynamic (action="create-loop") using a post type from post_types[].name.',
					'taxonomy' => 'Filter by taxonomies[].name and a real term resolve terms with action="entities", kind="terms".',
					'model'    => 'To CREATE a post type, taxonomy or field, call uichemy-composer/cpt. To read or write field VALUES, call uichemy-composer/custom-fields.',
				),
			);

			// Composer Builder mode only: one document per page, so a model has
			// to know that before it plans any section.
			if ( null !== $composer ) {
				$schema['composer_builder']          = $composer;
				$schema['binding_hints']['composer'] = 'platform.builder is "composer": every page is ONE document (html, css, js, head_code, body_end_code) holding the whole page. Build with uichemy-composer/page / post - create with the whole code, then get-code before every patch-code / set-code. Bind dynamic tokens inside html as usual.';
			}

			return $schema;
		}

		/**
		 * Build readiness — what the retired check-config ability used to report on its own:
		 * Elementor / Elementor Pro / Nexter detection, the active kit, header_footer_system,
		 * atomic globals mode, the active header/footer templates, and branding.
		 *
		 * Sourced from the Composer server's own handler rather than re-derived here, so the v1
		 * `check_config` tool and this block can never drift apart.
		 *
		 * @return array
		 */
		private static function describe_platform() {
			if ( ! class_exists( 'UiChemy_Composer_MCP_Server' )
				|| ! method_exists( 'UiChemy_Composer_MCP_Server', 'execute_check_config' ) ) {
				return array( 'available' => false );
			}

			$config = UiChemy_Composer_MCP_Server::execute_check_config();

			// nav_menus is dropped: the `menus` block below carries the same menus with
			// their ids, item counts and theme locations, so keeping both would ship two
			// answers to one question.
			unset( $config['nav_menus'], $config['message'] );

			return $config;
		}

		/** Public post types with their supports, taxonomies and published counts. */
		private static function describe_post_types() {
			$out = array();

			foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $pt ) {
				if ( 'attachment' === $pt->name ) {
					continue;
				}

				$counts = wp_count_posts( $pt->name );

				$out[] = array(
					'name'         => $pt->name,
					'label'        => $pt->labels->name,
					'singular'     => $pt->labels->singular_name,
					'hierarchical' => (bool) $pt->hierarchical,
					'has_archive'  => (bool) $pt->has_archive,
					'rest_base'    => $pt->rest_base ? $pt->rest_base : $pt->name,
					'supports'     => array_keys( get_all_post_type_supports( $pt->name ) ),
					'taxonomies'   => array_values( get_object_taxonomies( $pt->name ) ),
					'published'    => isset( $counts->publish ) ? (int) $counts->publish : 0,
				);
			}

			return $out;
		}

		/** Public taxonomies, which post types they apply to, and how many terms exist. */
		private static function describe_taxonomies() {
			$out = array();

			foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $tax ) {
				$count = wp_count_terms(
					array(
						'taxonomy'   => $tax->name,
						'hide_empty' => false,
					)
				);

				$out[] = array(
					'name'         => $tax->name,
					'label'        => $tax->labels->name,
					'hierarchical' => (bool) $tax->hierarchical,
					'post_types'   => array_values( (array) $tax->object_type ),
					'terms'        => is_wp_error( $count ) ? 0 : (int) $count,
				);
			}

			return $out;
		}

		/**
		 * Meta keys registered through register_meta() / register_post_meta(), per object type.
		 * These are bindable with meta('key') exactly like ACF fields, but never show up in the
		 * ACF field map, so a model that only read `fields` would miss them.
		 */
		private static function describe_registered_meta() {
			$out = array();

			foreach ( array( 'post', 'term', 'user' ) as $object_type ) {
				$subtypes = array( '' );

				if ( 'post' === $object_type ) {
					$subtypes = array_keys( get_post_types( array( 'public' => true ), 'names' ) );
				}

				foreach ( $subtypes as $subtype ) {
					$registered = get_registered_meta_keys( $object_type, $subtype );

					foreach ( $registered as $key => $config ) {
						// Protected keys are not addressable through meta('key').
						if ( is_protected_meta( $key, $object_type ) ) {
							continue;
						}

						$out[] = array(
							'object_type' => $object_type,
							'subtype'     => $subtype,
							'metaKey'     => $key,
							'type'        => isset( $config['type'] ) ? (string) $config['type'] : 'string',
							'single'      => ! empty( $config['single'] ),
						);
					}
				}
			}

			return $out;
		}

		/** Nav menus, their item counts, and which theme locations they are assigned to. */
		private static function describe_menus() {
			$assigned = get_nav_menu_locations();
			$menus    = array();

			foreach ( wp_get_nav_menus() as $menu ) {
				$menus[] = array(
					'id'        => (int) $menu->term_id,
					'name'      => $menu->name,
					'slug'      => $menu->slug,
					'items'     => (int) $menu->count,
					'locations' => array_values( array_keys( $assigned, (int) $menu->term_id, true ) ),
				);
			}

			$locations = array();
			foreach ( get_registered_nav_menus() as $slug => $label ) {
				$locations[] = array(
					'slug'     => $slug,
					'label'    => $label,
					'menu_id'  => isset( $assigned[ $slug ] ) ? (int) $assigned[ $slug ] : 0,
					'assigned' => ! empty( $assigned[ $slug ] ),
				);
			}

			return array(
				'menus'     => $menus,
				'locations' => $locations,
			);
		}

		/** WooCommerce presence and the bits a product loop needs. */
		private static function describe_woocommerce() {
			if ( ! class_exists( 'WooCommerce' ) ) {
				return array( 'active' => false );
			}

			$counts = wp_count_posts( 'product' );

			return array(
				'active'       => true,
				'products'     => isset( $counts->publish ) ? (int) $counts->publish : 0,
				'taxonomies'   => array_values( get_object_taxonomies( 'product' ) ),
				'currency'     => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
				'shop_page_id' => function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'shop' ) : 0,
			);
		}

		/**
		 * Render a raw_html template with the engine for the EDITOR canvas preview, so loops,
		 * values and conditions show real data instead of raw {% %} / {{ }} text. Uses the
		 * edited post as `post` when it's a post; otherwise falls back to the latest published
		 * post so {{ post.* }} bindings demo with real content.
		 */
		public static function render_preview( $request ) {
			$html    = (string) $request->get_param( 'html' );
			$post_id = (int) $request->get_param( 'post_id' );

			// Accept any public post type the editor picks (post/page/product/CPT) that the
			// requesting user is actually allowed to edit; fall back to the latest published
			// post when nothing valid/authorized was chosen. The route's permission_callback
			// only checks the generic 'edit_posts' capability, so without this per-post check
			// any post-editing user could pass an arbitrary post_id (someone else's private or
			// draft post) and read its content back through the preview response.
			$preview_post = $post_id ? get_post( $post_id ) : null;
			if ( $preview_post ) {
				$pt_object = get_post_type_object( $preview_post->post_type );
				$allowed   = ! empty( $pt_object ) && ! empty( $pt_object->public )
					&& current_user_can( 'edit_post', $preview_post->ID );
				if ( ! $allowed ) {
					$preview_post = null;
				}
			}
			if ( ! $preview_post ) {
				$latest = get_posts(
					array(
						'numberposts' => 1,
						'post_status' => 'publish',
					)
				);
				if ( ! empty( $latest ) ) {
					$preview_post = $latest[0];
				}
			}

			$overrides = array();
			if ( $preview_post instanceof WP_Post ) {
				self::boot();
				// Same factory the render context uses, so the preview gets whatever
				// provider this build ships (Pro upgrades it to the Pro/Product one).
				// `author` is a Pro provider and is added by Pro's context filter.
				$overrides['post'] = self::post_provider( $preview_post );
			}

			// The template comes from the request (the document open in the editor). It gets the
			// full engine only when the requester may publish code AND the edited document's
			// author may: an admin previewing a Contributor's section must not run it trusted.
			$trusted = current_user_can( 'unfiltered_html' ) && ( ! $post_id || self::author_trusted( $post_id ) );
			if ( $trusted ) {
				$out = self::render_html( $html, $overrides );
			} else {
				$out = self::render_untrusted_html( $html, $overrides );
			}
			return new WP_REST_Response( array( 'html' => $out ), 200 );
		}

		/** Require engine files once. */
		public static function boot() {
			if ( self::$loaded ) {
				return;
			}
			$dir = UICHEMY_PATH . 'includes/dynamic/';
			require_once $dir . 'class-uich-twig.php';
			require_once $dir . 'class-uich-providers.php';
			require_once $dir . 'class-uich-filters.php';
			require_once $dir . 'class-uich-functions.php';
			self::$loaded = true;
		}

		/**
		 * Does this string contain any dynamic syntax worth processing?
		 *
		 * Percent-encoded delimiters count: a token that ended up inside a URL
		 * attribute can reach storage encoded (see restore_encoded_tokens()), and
		 * such a template still needs rendering even though it has no literal `{{`.
		 */
		public static function has_dynamic( $html ) {
			if ( ! is_string( $html ) ) {
				return false;
			}
			if ( false !== strpos( $html, '{{' ) || false !== strpos( $html, '{%' ) ) {
				return true;
			}
			return false !== stripos( $html, '%7b%7b' ) || false !== stripos( $html, '%7b%25' );
		}

		/**
		 * Put back Twig that the editor kept in placeholder attributes while it
		 * parsed raw_html (`<a{% if x %} class="on"{% endif %}>` would otherwise be
		 * broken into attributes by the browser). A safety net: the editor restores
		 * them itself before saving.
		 *
		 * @param string $html Template.
		 * @return string
		 */
		public static function restore_tag_placeholders( $html ) {
			if ( ! is_string( $html ) || false === strpos( $html, 'data-uich-tw-' ) ) {
				return $html;
			}
			return preg_replace_callback(
				'/\s?data-uich-tw-\d+="([^"]*)"/',
				function ( $m ) {
					return rawurldecode( $m[1] );
				},
				$html
			);
		}

		/**
		 * Undo percent-encoded Twig delimiters so an encoded token still resolves.
		 *
		 * A token used as an attribute VALUE — `src="{{ post.thumbnail.src('large') }}"`
		 * — can be run through a URL encoder before it is stored (the browser's
		 * encodeURI() turns it into "%7B%7B%20post.thumbnail.src('large')%20%7D%7D").
		 * The engine then finds no `{{`, leaves the value verbatim, and the browser
		 * requests a URL that cannot exist — the image simply never appears. No
		 * WordPress escaper produces that form, so the encoding happens client-side
		 * and the damaged value is what reaches the database; decoding here repairs
		 * existing content without a migration.
		 *
		 * Deliberately narrow: only a COMPLETE encoded token is touched, so an
		 * ordinary URL that merely contains %7B is left exactly as it is.
		 *
		 * @param string $html Template.
		 * @return string
		 */
		public static function restore_encoded_tokens( $html ) {
			if ( ! is_string( $html ) || false === stripos( $html, '%7b' ) ) {
				return $html;
			}
			return preg_replace_callback(
				'/%7b%7b.*?%7d%7d|%7b%25.*?%25%7d/is',
				function ( $m ) {
					$t = preg_replace( '/%7b%7b/i', '{{', $m[0] );
					$t = preg_replace( '/%7d%7d/i', '}}', $t );
					$t = preg_replace( '/%7b%25/i', '{%', $t );
					$t = preg_replace( '/%25%7d/i', '%}', $t );
					// Spaces inside the token were encoded by the same pass.
					return str_replace( '%20', ' ', $t );
				},
				$html
			);
		}

		/**
		 * Render a template string with the auto-built WordPress context merged with overrides.
		 *
		 * @param string $html      Template (raw_html).
		 * @param array  $overrides Extra context (e.g. a loop item, widget id).
		 * @return string
		 */
		public static function render_html( $html, array $overrides = array() ) {
			$html = self::restore_tag_placeholders( $html );
			if ( ! self::has_dynamic( $html ) ) {
				return $html;
			}
			$html = self::restore_encoded_tokens( (string) apply_filters( 'uich_dynamic_pre_render', $html, $overrides ) );
			self::boot();
			$context = array_merge( self::build_context(), $overrides );
			$out     = Uich_Twig::render( $html, $context );
			// Inside a template, tell string translation which text came from the template
			// and which was filled in at request time.
			if ( class_exists( 'UiChemy_I18n_Strings' ) ) {
				UiChemy_I18n_Strings::note_dynamic_render( $html, (string) $out );
			}
			return $out;
		}

		/**
		 * Build the root context based on the current query/page (Timber/UnblockWP style).
		 */
		/**
		 * Wrap a post in the provider this build ships.
		 *
		 * Free returns Uich_Post_Provider, which answers only the four free fields.
		 * Pro's Uich_Providers_Pro swaps in Uich_Post_Provider_Pro — or
		 * Uich_Product_Provider on a WooCommerce product. Both the render context and
		 * the editor preview go through here, so a previewed product behaves exactly
		 * like a rendered one.
		 *
		 * @param WP_Post $post Post to wrap.
		 * @return Uich_Post_Provider
		 */
		public static function post_provider( $post ) {
			/**
			 * Filter the provider used for a post.
			 *
			 * @param Uich_Post_Provider $provider The base (Free) provider.
			 * @param WP_Post            $post     The post being wrapped.
			 */
			return apply_filters( 'uich_dynamic_post_provider', new Uich_Post_Provider( $post ), $post );
		}

		public static function build_context() {
			// Free supplies `post` only. `site`, `request`, `user`, `author`, `term` and
			// the `product` alias are Pro providers added through the filter below by
			// includes/dynamic/class-uich-providers-pro.php, which Free does not ship —
			// so in Free those tokens resolve to nothing because the provider is simply
			// not in the context. See docs/free-pro-split-plan.md.
			$ctx = array();

			$post = get_post();
			if ( $post instanceof WP_Post ) {
				$ctx['post'] = self::post_provider( $post );
			}

			/**
			 * Allow extensions to add/replace root providers (e.g. cart on Woo pages).
			 *
			 * @param array $ctx Context map.
			 */
			return apply_filters( 'uich_dynamic_context', $ctx );
		}
	}
}
