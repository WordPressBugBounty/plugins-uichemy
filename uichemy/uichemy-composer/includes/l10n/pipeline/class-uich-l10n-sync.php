<?php
/**
 * UiChemy Multilingual: keeping units in step with their sources.
 *
 * One page for every language: every post is its own source; there
 * is nothing per language to read back, follow, trash or patch.
 *
 * Saves are collected during the request and handled once at shutdown (or by
 * flush()), so an editor save that writes the post row and its builder meta in
 * several steps is read once, complete:
 *
 *   - a SOURCE of a translated type (page or overlay), a term of a translated
 *     taxonomy, a translated option: extract -> hashes -> Units::mark_stale()
 *     (machine/reviewed -> stale, human -> review, text kept) ->
 *     Units::queue() for every enabled language -> one job per language when
 *     `auto` is on;
 *   - a custom-field value written or removed on a SOURCE outside a post save
 *     (update_post_meta(), ACF update_field(), the fields API, MCP, an
 *     importer) syncs that source once at the end of the request, like a save
 *     (resolve_field_meta()); keys that cannot hold a field value cost no
 *     query, and a save of the same post in the request is not doubled.
 *
 * Before a post source is read, its Composer sections that have units without
 * a translation key (saved while the module was off) get their keys
 * (Uich_L10n_Pipeline::prepare_keys()).
 *
 * Objects saved in this request that no longer exist when the request ends
 * (deleted, or a rolled-back test transaction) are skipped.
 *
 * Ignored: revisions, autosaves, auto-drafts, trashed posts, and every save the
 * module makes itself (begin_write()). Restoring a revision updates the post
 * itself, so it is seen like any other save.
 *
 * Page caches (Uich_L10n_Writer_Overlay::purge()): a page trashed or restored,
 * and the pages that took a person's text from translation memory
 * (`uichemy/l10n/memory_adopted`), are announced with their language
 * addresses.
 *
 * Also:
 *   - every units write carries the source texts (schema 2 `source`);
 *   - an excluded source ("Don't translate" flag or an address rule)
 *     queues nothing; once it is no longer excluded what waits is
 *     queued. A change of the address rules runs that over every source in
 *     the background (fan-out job `exclusions`);
 *   - units whose key is no longer in the source (a section or text removed
 *     after it was translated) are pruned on every sync and every job
 *     (prune()): no job could translate them, so they never wait.
 *
 * Also:
 *   - media: attachments are overlay objects whose status is
 *     `inherit`, so they are collected on `add_attachment`, `edit_attachment`
 *     and writes of their alt text instead of on_post(); nothing while the
 *     `media` setting is off; switching it back on re-reads every attachment
 *     in the background (fan-out job `media`);
 *   - labels: saving, trashing, restoring or deleting a UiChemy Custom
 *     Fields definition or an ACF field group re-reads the option object
 *     (`lbl:` units); prune() removes `lbl:` keys that are gone;
 *   - per-field overrides (`uichemy/l10n/fields_changed`): every source
 *     of a page type is re-read in the background (fan-out job `fields`): a
 *     field switched to "Same in every language" loses its units (a person's
 *     text is kept).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Sync' ) ) {

	/**
	 * Sync hooks.
	 */
	class Uich_L10n_Sync {

		/**
		 * Builder meta whose write is a content change.
		 */
		const WATCHED_META = array( '_elementor_data', '_uichemy_seo_head', '_uichemy_seo', '_uichemy_content' ); // The SEO record: its derived description is a unit. `_uichemy_content`: a Composer builder document.

		/**
		 * Writer saves in progress.
		 *
		 * @var int
		 */
		private static $writing = 0;

		/**
		 * Sources to sync: "type:id" => array( type, id ).
		 *
		 * @var array
		 */
		private static $dirty = array();

		/**
		 * Field-like meta written on sources outside a post save, waiting for
		 * flush(): post ID => meta key => true.
		 *
		 * @var array<int,array<string,bool>>
		 */
		private static $field_meta = array();

		/**
		 * Meta key of an image's alt text (an attachment unit).
		 */
		const ALT_META = '_wp_attachment_image_alt';

		/**
		 * Prefix of UiChemy Custom Fields value keys on posts (uich_get_meta_key_prefix()).
		 */
		const UICHEMY_FIELD_PREFIX = '_uichemy_gf_';

		/**
		 * Definition changes of UiChemy Custom Fields (verified in
		 * includes/fields/content-types/class-uich-fields-admin-logic.php) and
		 * ACF field groups (acf/{update,trash,untrash,delete}_field_group):
		 * the label units of the option object are re-read.
		 */
		const LABEL_HOOKS = array( 'uich/definition_saved', 'uich/definition_changed', 'uich/definition_deleted', 'uich/definition_deleted_permanently', 'uich/definition_restored', 'acf/update_field_group', 'acf/trash_field_group', 'acf/untrash_field_group', 'acf/delete_field_group', 'acf/update_field_group_active_status' );

		/**
		 * Hooks.
		 *
		 * @return void
		 */
		public static function init() {
			add_action( 'wp_after_insert_post', array( __CLASS__, 'on_post' ), 20, 1 );
			add_action( 'added_post_meta', array( __CLASS__, 'on_meta' ), 20, 4 );
			add_action( 'updated_post_meta', array( __CLASS__, 'on_meta' ), 20, 4 );
			add_action( 'deleted_post_meta', array( __CLASS__, 'on_meta' ), 20, 4 ); // ACF delete_row() and the like.
			add_action( 'created_term', array( __CLASS__, 'on_term' ), 20, 3 );
			add_action( 'edited_term', array( __CLASS__, 'on_term' ), 20, 3 );
			add_action( 'wp_trash_post', array( __CLASS__, 'before_trash' ), 10, 1 );
			add_action( 'trashed_post', array( __CLASS__, 'on_trashed' ), 10, 1 );
			add_action( 'untrashed_post', array( __CLASS__, 'on_trashed' ), 10, 1 );
			add_action( 'untrash_post', array( __CLASS__, 'on_untrash' ), 10, 1 );
			add_action( 'transition_post_status', array( __CLASS__, 'on_status_from_trash' ), 15, 3 );
			add_action( 'shutdown', array( __CLASS__, 'flush' ), 1 );
			add_action( self::LATER_HOOK, array( __CLASS__, 'sync_later' ), 10, 2 );
			add_action( self::READ_HOOK, array( __CLASS__, 'read_site' ), 10, 0 );
			add_action( 'uich_l10n_sweep', array( __CLASS__, 'read_site_due' ), 25, 0 );
			add_action( 'uichemy/l10n/memory_adopted', array( __CLASS__, 'on_memory_adopted' ), 10, 2 );
			add_action( 'update_option_' . Uich_L10n_Core::OPTION, array( __CLASS__, 'on_settings_updated' ), 20, 2 );
			// media, labels, per-field overrides.
			add_action( 'add_attachment', array( __CLASS__, 'on_attachment' ), 20, 1 );
			add_action( 'edit_attachment', array( __CLASS__, 'on_attachment' ), 20, 1 );
			add_action( 'deleted_post_meta', array( __CLASS__, 'on_meta_deleted' ), 20, 3 );
			// wp_delete_post() hands attachments to wp_delete_attachment(), which never fires
			// before_delete_post (where L1 removes a deleted post's units).
			add_action( 'delete_attachment', array( __CLASS__, 'on_attachment_deleted' ), 10, 1 );
			foreach ( self::LABEL_HOOKS as $hook ) {
				add_action( $hook, array( __CLASS__, 'on_option' ), 20, 0 );
			}
			add_action( 'uichemy/l10n/fields_changed', array( __CLASS__, 'on_fields_changed' ), 10, 1 );
			// Options: the list is final once every lane (and WooCommerce, after
			// woocommerce_init) has added its own, so it is read at wp_loaded.
			if ( did_action( 'wp_loaded' ) ) {
				self::watch_options();
			} else {
				add_action( 'wp_loaded', array( __CLASS__, 'watch_options' ), 1 );
			}
		}

		/**
		 * Hook the translated options.
		 *
		 * @return void
		 */
		public static function watch_options() {
			$names = array();
			foreach ( Uich_L10n_Languages::options() as $entry ) {
				$names[ strtok( (string) $entry, '.' ) ] = true;
			}
			$names['uichemy_composer_site_custom_code'] = true; // Site code: the words its scripts show.
			foreach ( array_keys( $names ) as $name ) {
				add_action( 'update_option_' . $name, array( __CLASS__, 'on_option' ), 20, 0 );
				add_action( 'add_option_' . $name, array( __CLASS__, 'on_option' ), 20, 0 );
			}
		}

		/**
		 * The writer is saving: ignore every save until end_write().
		 *
		 * @return void
		 */
		public static function begin_write() {
			++self::$writing;
		}

		/**
		 * The writer finished a save.
		 *
		 * @return void
		 */
		public static function end_write() {
			self::$writing = max( 0, self::$writing - 1 );
		}

		/**
		 * Whether the writer is saving.
		 *
		 * @return bool
		 */
		public static function writing() {
			return self::$writing > 0;
		}

		/**
		 * A post was saved.
		 *
		 * @param int $post_id Post ID.
		 * @return void
		 */
		public static function on_post( $post_id ) {
			if ( self::$writing ) {
				return;
			}
			$post = get_post( (int) $post_id );
			if ( ! $post || 'revision' === $post->post_type || wp_is_post_autosave( $post ) || in_array( $post->post_status, array( 'auto-draft', 'inherit', 'trash' ), true ) ) {
				return;
			}
			if ( '' === Uich_L10n_Languages::mode_for_post( $post ) ) {
				return;
			}
			self::$dirty[ 'post:' . $post->ID ] = array( 'post', (int) $post->ID );
		}

		/**
		 * Builder meta written outside a post save (Elementor, Bricks, SEO head), and translated custom fields.
		 *
		 * @param int|int[] $meta_id    Meta ID (IDs when deleted).
		 * @param int       $object_id  Post ID.
		 * @param string    $meta_key   Meta key.
		 * @param mixed     $meta_value Meta value.
		 * @return void
		 */
		public static function on_meta( $meta_id, $object_id, $meta_key, $meta_value = null ) {
			$meta_key  = (string) $meta_key;
			$object_id = (int) $object_id;
			if ( self::$writing ) {
				return;
			}
			$watched = in_array( $meta_key, self::WATCHED_META, true ) || 0 === strpos( $meta_key, '_bricks_page_' );
			if ( ! $watched && '' !== $meta_key && class_exists( 'Uich_L10n_Meta_Fields' ) ) {
				if ( '_' !== $meta_key[0] ) {
					$watched = Uich_L10n_Meta_Fields::is_field( (int) $object_id, $meta_key ); // A translated custom field.
				} elseif ( is_string( $meta_value ) && 0 === strpos( $meta_value, 'field_' ) ) {
					// An ACF reference, written after a new value (a repeater row).
					$watched = Uich_L10n_Meta_Fields::is_field( (int) $object_id, substr( $meta_key, 1 ) );
				}
			}
			if ( $watched ) {
				self::on_post( (int) $object_id );
				if ( did_action( 'shutdown' ) ) {
					self::flush(); // Written after this request's flush (the SEO record is rebuilt at shutdown 5).
				}
				return;
			}
			if ( self::ALT_META === $meta_key ) {
				self::on_attachment( $object_id );
				return;
			}
			// A SOURCE's field value written outside a post save: its field
			// units are re-read at the end of the request, once per post, unless
			// a save of the same post already queued it. Cheapest tests first:
			// the key itself (no query; caches a page view writes, such as
			// Elementor's CSS, cost nothing), then the post cache.
			if ( isset( self::$dirty[ 'post:' . $object_id ] ) || ! self::may_be_field_key( $meta_key ) || ! class_exists( 'Uich_L10n_Fields' ) ) {
				return;
			}
			if ( 'posts' === Uich_L10n_Languages::mode_for_post_type( (string) get_post_type( $object_id ) ) ) {
				self::$field_meta[ $object_id ][ $meta_key ] = true;
			}
		}

		/**
		 * Sources whose field-like meta was written in this request outside a
		 * post save: each one that really holds a field value under one of
		 * those keys is synced like a save (units stale, a job per language
		 * when `auto` is on). A post a save already queued, or that is no
		 * longer a source, is skipped. Runs from flush(), before the collected
		 * saves are handled.
		 *
		 * @return int Sources added.
		 */
		public static function resolve_field_meta() {
			$pending          = self::$field_meta;
			self::$field_meta = array();
			if ( ! $pending || ! class_exists( 'Uich_L10n_Fields' ) ) {
				return 0;
			}
			$n = 0;
			foreach ( $pending as $post_id => $keys ) {
				$post_id = (int) $post_id;
				if ( isset( self::$dirty[ 'post:' . $post_id ] ) ) {
					continue;
				}
				foreach ( array_keys( $keys ) as $meta_key ) {
					if ( Uich_L10n_Fields::is_field_meta( $post_id, (string) $meta_key ) ) {
						self::on_post( $post_id );
						$n += isset( self::$dirty[ 'post:' . $post_id ] ) ? 1 : 0;
						break;
					}
				}
			}
			return $n;
		}

		/**
		 * Whether a meta key can hold a custom-field value, judged from the key
		 * alone: no key starting with `_` (hidden meta: builder storage, caches,
		 * edit locks, `_uich_l10n_*`) can, except UiChemy Custom Fields values
		 * (`_uichemy_gf_…`). ACF writes a field's value under its
		 * name and only the reference row under `_name`, so the value row is
		 * still seen.
		 *
		 * @param string $meta_key Meta key.
		 * @return bool
		 */
		public static function may_be_field_key( $meta_key ) {
			$meta_key = (string) $meta_key;
			if ( '' === $meta_key ) {
				return false;
			}
			return '_' !== $meta_key[0] || 0 === strpos( $meta_key, self::UICHEMY_FIELD_PREFIX );
		}

		/**
		 * An image's alt text was removed.
		 *
		 * @param int[]|int $meta_ids  Meta IDs.
		 * @param int       $object_id Post ID.
		 * @param string    $meta_key  Meta key.
		 * @return void
		 */
		public static function on_meta_deleted( $meta_ids, $object_id, $meta_key ) {
			if ( self::ALT_META === (string) $meta_key ) {
				self::on_attachment( (int) $object_id );
				return;
			}
			// A source's field value removed outside a post save: its units
			// are pruned at the end of the request.
			$object_id = (int) $object_id;
			if ( self::$writing || isset( self::$dirty[ 'post:' . $object_id ] ) || ! self::may_be_field_key( (string) $meta_key ) || ! class_exists( 'Uich_L10n_Fields' ) ) {
				return;
			}
			if ( 'posts' === Uich_L10n_Languages::mode_for_post_type( (string) get_post_type( $object_id ) ) ) {
				self::$field_meta[ $object_id ][ (string) $meta_key ] = true;
			}
		}

		/**
		 * An attachment was added or edited, or its alt text written:
		 * its text is re-read at the end of the request. Nothing while
		 * media translation is off.
		 *
		 * @param int $post_id Attachment ID.
		 * @return void
		 */
		public static function on_attachment( $post_id ) {
			$post_id = (int) $post_id;
			if ( self::$writing || $post_id <= 0 || 'overlay' !== Uich_L10n_Languages::mode_for_post_type( Uich_L10n_Languages::MEDIA_TYPE ) ) {
				return;
			}
			if ( Uich_L10n_Languages::MEDIA_TYPE === get_post_type( $post_id ) ) {
				self::$dirty[ 'post:' . $post_id ] = array( 'post', $post_id );
			}
		}

		/**
		 * An attachment is being deleted: its units go with it (whatever the
		 * `media` setting is now).
		 *
		 * @param int $post_id Attachment ID.
		 * @return void
		 */
		public static function on_attachment_deleted( $post_id ) {
			$post_id = (int) $post_id;
			unset( self::$dirty[ 'post:' . $post_id ] );
			if ( $post_id > 0 ) {
				Uich_L10n_Units::delete_object( 'post', $post_id );
			}
		}

		/**
		 * The per-field "translate" / "same in every language" settings changed:
		 * re-read every source of a page type in the background.
		 *
		 * @param array $overrides The stored overrides.
		 * @return void
		 */
		public static function on_fields_changed( $overrides = array() ) {
			if ( ! Uich_L10n_Core::active() ) {
				return;
			}
			Uich_L10n_Queue::schedule_fanout(
				array(
					'job'    => 'fields',
					'scope'  => array(),
					'states' => array(),
					'after'  => '0',
				)
			);
		}

		/**
		 * A term was created or edited.
		 *
		 * @param int    $term_id  Term ID.
		 * @param int    $tt_id    Term taxonomy ID.
		 * @param string $taxonomy Taxonomy.
		 * @return void
		 */
		public static function on_term( $term_id, $tt_id = 0, $taxonomy = '' ) {
			if ( ! self::$writing && in_array( (string) $taxonomy, Uich_L10n_Languages::taxonomies(), true ) ) {
				self::$dirty[ 'term:' . (int) $term_id ] = array( 'term', (int) $term_id );
			}
		}

		/**
		 * A translated option changed.
		 *
		 * @return void
		 */
		public static function on_option() {
			if ( ! self::$writing ) {
				self::$dirty['option:0'] = array( 'option', 0 );
			}
		}

		/**
		 * Handle what this request saved.
		 *
		 * @return void
		 */
		public static function flush() {
			if ( ! Uich_L10n_Core::active() ) {
				return;
			}
			self::resolve_field_meta();
			$dirty       = self::$dirty;
			self::$dirty = array();
			$done        = 0;
			foreach ( $dirty as $item ) {
				// A post is read by rendering it (Uich_L10n_Native_Html): a bulk import or a
				// WP-CLI loop saving hundreds of posts reads the first ones now and the rest in
				// the background, one job each, never all of them at the end of one request.
				if ( 'post' === $item[0] && $done >= self::FLUSH_NOW && function_exists( 'as_enqueue_async_action' ) && class_exists( 'Uich_L10n_Queue' ) ) {
					as_enqueue_async_action( self::LATER_HOOK, array( 'post', (int) $item[1] ), Uich_L10n_Queue::GROUP, true );
					continue;
				}
				if ( self::exists( $item[0], (int) $item[1] ) ) {
					self::sync_source( $item[0], $item[1], null );
					if ( 'post' === $item[0] ) {
						++$done;
					}
				}
			}
		}

		/**
		 * Action Scheduler hook: read the site's content that was never read (read_site()).
		 */
		const READ_HOOK = 'uich_l10n_read_site';

		/**
		 * Option: the read pass, { at: position in the object list, done: bool }.
		 */
		const READ_AT = 'uich_l10n_read_at';

		/**
		 * Objects one read_site() batch reads.
		 */
		const READ_BATCH = 20;

		/**
		 * Content saved before Multilingual was on (or before a language or post type was added)
		 * was never read: no unit, so no estimate, no relay text, nothing in progress. Start a
		 * pass that reads every translatable object with no unit yet, in the background. Reading
		 * never translates and never starts the AI: the texts wait (pending) for "Translate site",
		 * a queue or the relay.
		 *
		 * @return void
		 */
		public static function start_read() {
			update_option(
				self::READ_AT,
				array(
					'at'   => 0,
					'done' => false,
				),
				false
			);
			self::schedule_read();
		}

		/**
		 * Queue the next read batch (one waiting at a time).
		 *
		 * @return void
		 */
		private static function schedule_read() {
			if ( function_exists( 'as_enqueue_async_action' ) && function_exists( 'as_has_scheduled_action' ) && class_exists( 'Uich_L10n_Queue' ) ) {
				// From inside a running batch, Action Scheduler counts that batch as scheduled (and
				// a unique enqueue refuses): the next one is queued without the check.
				if ( doing_action( self::READ_HOOK ) ) {
					as_enqueue_async_action( self::READ_HOOK, array(), Uich_L10n_Queue::GROUP, false );
				} elseif ( ! as_has_scheduled_action( self::READ_HOOK, null, Uich_L10n_Queue::GROUP ) ) {
					as_enqueue_async_action( self::READ_HOOK, array(), Uich_L10n_Queue::GROUP, true );
				}
			} elseif ( ! wp_next_scheduled( self::READ_HOOK ) ) {
				wp_schedule_single_event( time() + 5, self::READ_HOOK );
			}
		}

		/**
		 * Hourly sweep: a site that never had a read pass (set up before this existed) gets one.
		 *
		 * @return void
		 */
		public static function read_site_due() {
			$at = get_option( self::READ_AT, null );
			if ( ! is_array( $at ) && Uich_L10n_Core::active() ) {
				self::start_read();
			} elseif ( is_array( $at ) && empty( $at['done'] ) ) {
				self::schedule_read(); // A pass cut short: go on.
			}
		}

		/**
		 * Whether a read pass is under way (status, the relay).
		 *
		 * @return bool
		 */
		public static function reading() {
			$at = get_option( self::READ_AT, null );
			return is_array( $at ) && empty( $at['done'] );
		}

		/**
		 * One read batch: the next READ_BATCH objects of the site list, each read (no queue, no AI)
		 * when it has no unit yet. Schedules the next batch until the list is done.
		 *
		 * @param int $batch Objects to look at (default READ_BATCH).
		 * @return int Objects read.
		 */
		public static function read_site( $batch = 0 ) {
			global $wpdb;
			if ( ! Uich_L10n_Core::active() || ! class_exists( 'Uich_L10n_Admin_Service' ) || ! Uich_L10n_Schema::ready() ) {
				return 0;
			}
			$at = get_option( self::READ_AT, array() );
			$at = is_array( $at ) ? $at : array();
			if ( ! empty( $at['done'] ) ) {
				return 0;
			}
			$from  = isset( $at['at'] ) ? max( 0, (int) $at['at'] ) : 0;
			$size  = $batch > 0 ? (int) $batch : self::READ_BATCH;
			$all   = Uich_L10n_Admin_Service::source_objects();
			$slice = array_slice( $all, $from, $size );
			$table = Uich_L10n_Schema::units_table();
			$langs = count( Uich_L10n_Languages::secondary() );
			$read  = 0;
			foreach ( $slice as $obj ) {
				$type = (string) $obj['type'];
				$id   = (int) $obj['id'];
				if ( 'post' === $type && ! in_array( get_post_status( $id ), array( 'publish', 'future', 'private' ), true ) ) {
					continue; // Drafts are read when they are saved or published.
				}
				// Read when the object has no row in one of the languages (never read, or a
				// language added since): reading queues its texts in every language.
				$has = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT lang) FROM {$table} WHERE object_type = %s AND object_id = %d", $type, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( $has >= $langs ) {
					continue;
				}
				Uich_L10n_Pipeline::as_system(
					static function () use ( $type, $id ) {
						self::sync_source( $type, $id, false );
					}
				);
				++$read;
			}
			$next = $from + count( $slice );
			$done = $next >= count( $all );
			update_option(
				self::READ_AT,
				array(
					'at'   => $done ? 0 : $next,
					'done' => $done,
				),
				false
			);
			if ( ! $done && $batch <= 0 ) {
				self::schedule_read();
			}
			return $read;
		}

		/**
		 * The objects this request changed that are read at its end (flush()): [ type, id ] each.
		 *
		 * @return array[]
		 */
		public static function touched() {
			self::resolve_field_meta(); // Field values saved in this request join the list first.
			return array_values( self::$dirty );
		}

		/**
		 * Posts one request reads at its end (flush()); the rest are read in the background.
		 */
		const FLUSH_NOW = 25;

		/**
		 * Action Scheduler hook reading one saved post later (flush()).
		 */
		const LATER_HOOK = 'uich_l10n_sync_later';

		/**
		 * LATER_HOOK: read a saved post in the background.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @return void
		 */
		public static function sync_later( $type = 'post', $id = 0 ) {
			if ( Uich_L10n_Core::active() && self::exists( (string) $type, (int) $id ) ) {
				Uich_L10n_Pipeline::as_system(
					static function () use ( $type, $id ) {
						self::sync_source( (string) $type, (int) $id, null );
					}
				);
			}
		}

		/**
		 * Whether an object is still in the database (not only in the object
		 * cache, which outlives a rolled-back transaction).
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @return bool
		 */
		public static function exists( $type, $id ) {
			global $wpdb;
			if ( 'post' === $type ) {
				return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d", (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			if ( 'term' === $type ) {
				return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT term_id FROM {$wpdb->terms} WHERE term_id = %d", (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			return 'option' === $type;
		}

		/**
		 * Re-read a source: mark changed units stale (or review), queue new ones
		 * for every enabled language, enqueue a job per language.
		 *
		 * @param string    $type    Object type.
		 * @param int       $id      Object ID.
		 * @param bool|null $enqueue Enqueue jobs (null: the `auto` setting).
		 * @return array|WP_Error { units, stale, review, queued, langs, prepared, unprepared }
		 */
		public static function sync_source( $type, $id, $enqueue = null ) {
			if ( 'post' === $type && ! Uich_L10n_Pipeline::is_source( (int) $id ) ) {
				return new WP_Error( 'uich_l10n_not_source', __( 'This post is not translated.', 'uichemy' ) );
			}
			if ( 'post' === $type && Uich_L10n_Pipeline::excluded( (int) $id ) ) {
				// Not translated: nothing queued (its units are kept).
				return array(
					'units'      => 0,
					'stale'      => 0,
					'review'     => 0,
					'queued'     => 0,
					'langs'      => array(),
					'prepared'   => 0,
					'unprepared' => 0,
					'excluded'   => true,
				);
			}
			$prepared = 'post' === $type ? Uich_L10n_Pipeline::prepare_keys( (int) $id ) : array(
				'sections' => 0,
				'failed'   => 0,
			);
			$units    = Uich_L10n_Pipeline::extract( $type, $id );
			if ( is_wp_error( $units ) ) {
				return $units;
			}
			$hashes = Uich_L10n_Pipeline::hashes( $units );
			$pruned = self::prune( $type, $id, $units );
			// The AI hold is written on the units this save changes: a person
			// without AI permission holds them for an Editor, one with it frees them; background
			// work (no person) leaves the hold as it is.
			$holder = Uich_L10n_Units::holder();
			$texts  = array_map( 'strval', array_filter( $units, 'is_scalar' ) );
			// The current source text goes on every language's row with the comparison (schema 2).
			$marked = Uich_L10n_Units::mark_stale( $type, $id, $hashes, $texts, $holder );
			$langs  = array_keys( Uich_L10n_Languages::secondary() );
			$queued = 0;
			foreach ( $langs as $lang ) {
				$queued += Uich_L10n_Units::queue( $type, $id, $lang, $hashes, array(), $holder );
			}
			Uich_L10n_Units::remember_sources( $type, $id, $units );
			// A save by an Editor or Administrator approves what waits on the object. Site texts
			// are one object for many settings screens: there only the texts this save changed
			// are freed (mark_stale() above), never another person's.
			if ( 0 === $holder && 'option' !== $type ) {
				Uich_L10n_Units::set_held( $type, $id, 0 );
			}
			if ( null === $enqueue ) {
				$enqueue = (bool) Uich_L10n_Languages::get( 'auto' );
			}
			// A person without AI permission never starts a job; background work and the others do.
			if ( $enqueue && Uich_L10n_Core::may_start_ai() ) {
				foreach ( $langs as $lang ) {
					Uich_L10n_Queue::enqueue( $type, $id, $lang );
				}
				// With the Local CLI the relay translates only the last Translate site's picks: a saved
				// object joins them (whatever waits on it), else it would wait for the next Translate site.
				if ( class_exists( 'Uich_L10n_Relay' ) ) {
					Uich_L10n_Relay::add_to_scope( $type, $id );
				}
			}
			return array(
				'units'      => count( $units ),
				'stale'      => $marked['stale'],
				'review'     => $marked['review'],
				'queued'     => $queued,
				'langs'      => $langs,
				'prepared'   => (int) $prepared['sections'],
				'unprepared' => (int) $prepared['failed'],
				'excluded'   => false,
				'pruned'     => (int) $pruned['deleted'],
			);
		}

		/**
		 * Remove the units of keys the source no longer has, from what an
		 * extractor just returned. Only key families the extractor could read
		 * are pruned: Composer section keys only when the post's builder is
		 * known and registered (a builder plugin switched off reads no
		 * sections), SEO keys only when the SEO head module is loaded, never
		 * option keys (the option list depends on active plugins) or strings.
		 * An empty extraction prunes nothing. Human rows are always kept
		 * (Uich_L10n_Units::prune()).
		 *
		 * @param string $type  Object type.
		 * @param int    $id    Object ID.
		 * @param array  $units key => source text, the complete extraction.
		 * @return array{deleted:int,to_human:int}
		 */
		public static function prune( $type, $id, array $units ) {
			$none = array(
				'deleted'  => 0,
				'to_human' => 0,
			);
			if ( 'option' === $type ) {
				return self::prune_labels( $units );
			}
			if ( ! $units || ! in_array( $type, array( 'post', 'term' ), true ) ) {
				return $none;
			}
			$skip = array();
			Uich_L10n_Units::repair_moved( $type, (int) $id, $units ); // Texts reordered inside one field (a list in a rich-text setting): translations follow them.
			if ( 'post' === $type ) {
				Uich_L10n_Units::carry_texts( 'post', (int) $id, Uich_L10n_Pipeline::text_order(), $units ); // A Composer text changed in place: its translations go to the new text.
				$skip[]  = 'ovr:'; // Per-language overrides (Uich_L10n_Overrides): not extracted, never pruned.
				$builder = Uich_L10n_Extract_Post::builder( (int) $id );
				if ( ! Uich_L10n_Document::readable( $builder ) ) {
					$skip[] = 't:';
				} elseif ( Uich_L10n_Extract_Post::sections_unread( (int) $id, $builder ) ) {
					$skip[] = 't:'; // An area that could not be read now (broken Bricks or Elementor data): keep its texts.
				}
				// The builder's own widgets are read from what they render (Uich_L10n_Native_Html).
				// A read that threw, rendered nothing, or met a widget whose plugin is off is not the
				// page: drop none of its texts (machine and reviewed translations stay), read again later.
				if ( class_exists( 'Uich_L10n_Native_Html' ) && in_array( Uich_L10n_Native_Html::status( (int) $id ), array( 'failed', 'empty', 'partial' ), true ) ) {
					$skip[] = 't:';
				}
				if ( ! class_exists( 'Uich_SEO_Head' ) ) {
					$skip[] = 'f:meta:_uichemy_seo.';
				}
				// Custom fields of a provider whose plugin is off (or no field layer)
				// read as nothing: never prune them.
				if ( ! class_exists( 'Uich_L10n_Fields' ) || ! Uich_L10n_Fields::available() ) {
					$skip[] = 'fld:';
				} else {
					foreach ( Uich_L10n_Fields::inactive_providers() as $provider ) {
						$skip[] = 'fld:' . $provider . ':';
					}
				}
			}
			$out = Uich_L10n_Units::prune( $type, (int) $id, array_keys( $units ), '', $skip );
			if ( 'post' === $type && class_exists( 'Uich_L10n_Overrides' ) ) {
				// Overrides are not extracted (skipped above); one whose element left the page is
				// deleted in every language. It was never applied, nothing else reads it.
				$gone = Uich_L10n_Overrides::orphans( (int) $id );
				if ( $gone ) {
					Uich_L10n_Units::delete_keys( 'post', (int) $id, $gone );
					$out['deleted'] += count( $gone );
				}
			}
			return $out;
		}

		/**
		 * Option object: only label keys (`lbl:`) are pruned, and only the
		 * families whose definitions can be read now. Option keys
		 * are never pruned (the option list depends on active plugins). A
		 * readable source with no labels left prunes them all.
		 *
		 * @param array $units key => source text, the complete extraction of the option object.
		 * @return array{deleted:int,to_human:int}
		 */
		public static function prune_labels( array $units ) {
			$skip  = array();
			$known = false;
			if ( class_exists( 'Uich_Fields_Definitions_Repository' ) ) {
				$known = true;
			} else {
				$skip = array( 'lbl:pt:', 'lbl:tax:', 'lbl:ch:uichemy:' );
			}
			if ( function_exists( 'acf_get_field_groups' ) && function_exists( 'acf_get_fields' ) ) {
				$known = true;
			} else {
				$skip[] = 'lbl:ch:acf:';
			}
			if ( ! $known ) {
				return array(
					'deleted'  => 0,
					'to_human' => 0,
				);
			}
			$keys   = array_keys( $units );
			$keys[] = 'lbl:'; // Never a key: lets an empty label list prune what is left.
			return Uich_L10n_Units::prune( 'option', 0, $keys, 'lbl:', $skip );
		}

		/**
		 * One source after the exclusion rules changed: not excluded any more ->
		 * what waits is queued (requeue_included()). Either way page caches are
		 * told its language addresses changed.
		 *
		 * @param int $source_id Source post ID.
		 * @return int Jobs queued.
		 */
		public static function apply_exclusion( $source_id ) {
			$source_id = (int) $source_id;
			if ( $source_id <= 0 || ! get_post( $source_id ) ) {
				return 0;
			}
			Uich_L10n_Writer_Overlay::purge( $source_id );
			return Uich_L10n_Pipeline::excluded( $source_id ) ? 0 : self::requeue_included( $source_id );
		}

		/**
		 * A source that is no longer excluded: its units kept while it was excluded
		 * (pending, or stale from a re-translate) count again, and with automatic
		 * translation on they are queued. Nothing when none wait.
		 *
		 * @param int $source_id Source post ID.
		 * @return int Jobs queued.
		 */
		public static function requeue_included( $source_id ) {
			$source_id = (int) $source_id;
			if ( $source_id <= 0 || ! Uich_L10n_Languages::get( 'auto' ) || Uich_L10n_Pipeline::excluded( $source_id ) ) {
				return 0;
			}
			$scope = array(
				'type' => 'post',
				'id'   => $source_id,
			);
			if ( Uich_L10n_Units::count( array_merge( $scope, array( 'unheld' => true ) ), array( 'pending', 'stale' ) ) <= 0 ) {
				return 0;
			}
			$out = Uich_L10n_Queue::fan_out( $scope );
			return (int) $out['queued'];
		}

		/**
		 * Media translation was switched back on: alt texts and captions
		 * changed while it was off were never read, so every attachment with
		 * text (or with units) is re-read in the background (fan-out job
		 * `media`): changed text goes stale and, with automatic translation
		 * on, gets a job. Settings saved by older versions have no `media` entry
		 * and read as on.
		 *
		 * @param mixed $old Previous settings.
		 * @param mixed $new New settings.
		 * @return bool Whether a re-read was scheduled.
		 */
		public static function on_media_switched( $old, $new ) {
			$on = function ( $settings ) {
				return ! is_array( $settings ) || ! array_key_exists( 'media', $settings ) || (bool) $settings['media'];
			};
			if ( $on( $old ) || ! $on( $new ) || ! Uich_L10n_Core::active() ) {
				return false;
			}
			return Uich_L10n_Queue::schedule_fanout(
				array(
					'job'    => 'media',
					'scope'  => array(),
					'states' => array(),
					'after'  => '0',
				)
			);
		}

		/**
		 * The settings changed: when the excluded addresses changed, every page
		 * is looked at again in the background (apply_exclusion()).
		 *
		 * @param mixed $old Previous settings.
		 * @param mixed $new New settings.
		 * @return void
		 */
		public static function on_settings_updated( $old, $new ) {
			self::on_media_switched( $old, $new );
			$paths = function ( $settings ) {
				$list = is_array( $settings ) && isset( $settings['exclude']['paths'] ) && is_array( $settings['exclude']['paths'] ) ? array_values( array_map( 'strval', $settings['exclude']['paths'] ) ) : array();
				sort( $list );
				return $list;
			};
			if ( $paths( $old ) === $paths( $new ) || ! Uich_L10n_Core::active() ) {
				return;
			}
			if ( class_exists( 'Uich_L10n_Exclusions' ) ) {
				Uich_L10n_Exclusions::reset();
			}
			Uich_L10n_Queue::schedule_fanout(
				array(
					'job'    => 'exclusions',
					'scope'  => array(),
					'states' => array(),
					'after'  => '0',
				)
			);
		}

		/**
		 * Translation memory gave a person's text to other units: the pages
		 * among them are announced to page caches in that language (their
		 * translated text is shown at once; nothing is written).
		 *
		 * @param array[] $objects { type, id, lang }.
		 * @param string  $lang    Language code.
		 * @return int Pages announced.
		 */
		public static function on_memory_adopted( $objects, $lang = '' ) {
			$n = 0;
			foreach ( (array) $objects as $obj ) {
				if ( ! is_array( $obj ) || ! isset( $obj['type'], $obj['id'] ) || 'post' !== $obj['type'] ) {
					continue;
				}
				$code = isset( $obj['lang'] ) ? (string) $obj['lang'] : (string) $lang;
				if ( 'posts' === Uich_L10n_Pipeline::mode( 'post', (int) $obj['id'] ) ) {
					$n += Uich_L10n_Writer_Overlay::purge( (int) $obj['id'], array( $code ) );
				}
			}
			return $n;
		}

		/**
		 * A page went to the trash or came back: page caches are told its
		 * language addresses changed.
		 *
		 * @param int $post_id Post ID.
		 * @return void
		 */
		public static function on_trashed( $post_id ) {
			$post_id = (int) $post_id;
			if ( 'posts' !== Uich_L10n_Languages::mode_for_post( $post_id ) || ! Uich_L10n_Core::active() ) {
				return;
			}
			if ( isset( self::$trash_urls[ $post_id ] ) && 'trash' === get_post_status( $post_id ) ) {
				// Trashed: its address is `?p=ID` now; page caches hold the one it had.
				foreach ( self::$trash_urls[ $post_id ] as $lang => $url ) {
					/** This action is documented in includes/l10n/pipeline/class-uich-l10n-queue.php */
					do_action( 'uichemy/l10n/strings_translated', (string) $lang, array( (string) wp_parse_url( $url, PHP_URL_PATH ) ), array( $url ) );
				}
				unset( self::$trash_urls[ $post_id ] );
				return;
			}
			Uich_L10n_Writer_Overlay::purge( $post_id );
		}

		/**
		 * `untrash_post`: wp_untrash_post() is restoring this post; untrashed_post() purges it.
		 *
		 * @param int $post_id Post ID.
		 * @return void
		 */
		public static function on_untrash( $post_id ) {
			self::$untrashing[ (int) $post_id ] = true;
		}

		/**
		 * `transition_post_status` (15): a page out of the trash by a plain status change (not
		 * wp_untrash_post(), which fires untrashed_post): page caches are told too.
		 *
		 * @param string  $new  New status.
		 * @param string  $old  Old status.
		 * @param WP_Post $post Post.
		 * @return void
		 */
		public static function on_status_from_trash( $new, $old, $post ) {
			if ( 'trash' !== $old || $new === $old || ! $post instanceof WP_Post || in_array( $new, array( 'auto-draft', 'inherit' ), true ) ) {
				return;
			}
			if ( isset( self::$untrashing[ (int) $post->ID ] ) ) {
				unset( self::$untrashing[ (int) $post->ID ] );
				return;
			}
			self::on_trashed( (int) $post->ID );
		}

		/**
		 * Posts wp_untrash_post() is restoring in this request (on_untrash()).
		 *
		 * @var array<int,bool>
		 */
		private static $untrashing = array();

		/**
		 * `wp_trash_post` (before the status changes): a page's address in each
		 * language, for on_trashed().
		 *
		 * @param int $post_id Post ID.
		 * @return void
		 */
		public static function before_trash( $post_id ) {
			$post_id = (int) $post_id;
			if ( $post_id <= 0 || 'posts' !== Uich_L10n_Languages::mode_for_post( $post_id ) || ! Uich_L10n_Core::active() || Uich_L10n_Languages::is_global_widget( $post_id ) ) {
				return;
			}
			self::$trash_urls[ $post_id ] = array();
			foreach ( array_keys( Uich_L10n_Languages::secondary() ) as $lang ) {
				$url = (string) Uich_L10n_Links_Filter::permalink_in( $post_id, (string) $lang );
				if ( '' !== $url ) {
					self::$trash_urls[ $post_id ][ (string) $lang ] = $url;
				}
			}
		}

		/**
		 * Addresses of posts being trashed: post ID => lang => URL (before_trash()).
		 *
		 * @var array<int,array<string,string>>
		 */
		private static $trash_urls = array();

		/**
		 * What this request collected so far (tests, debugging).
		 *
		 * @return array { sources: string[] ("type:id"), fields: int[] (sources with field-like meta written outside a save, not resolved yet) }
		 */
		public static function collected() {
			return array(
				'sources' => array_keys( self::$dirty ),
				'fields'  => array_keys( self::$field_meta ),
			);
		}

		/**
		 * Test seam: forget collected saves.
		 *
		 * @return void
		 */
		public static function reset() {
			self::$dirty      = array();
			self::$field_meta = array();
			self::$writing    = 0;
		}

		/**
		 * Option: how far the missing source texts were filled ("type:id" of the
		 * last object read), 'done' once none is left.
		 */
		const SOURCES_FILLED = 'uich_l10n_sources_filled';

		/**
		 * Objects read per request by fill_sources().
		 */
		const FILL_BATCH = 10;

		/**
		 * On admin page loads, cron and WP-CLI, until done: rows saved before the
		 * source column (or by an older flow) have no source text, so a title or
		 * description taken from the page's H1 (Uich_L10n_Overlay_Raw::translate_text())
		 * finds nothing to match and stays in the source language. Fill them, a
		 * batch per request (one request at a time), as a save would
		 * (remember_sources()), where the stored hash shows the text is the one
		 * translated.
		 *
		 * @return int Objects read.
		 */
		public static function maybe_fill_sources() {
			$at = (string) get_option( self::SOURCES_FILLED, '' );
			if ( 'done' === $at || ! Uich_L10n_Schema::current() ) {
				return 0;
			}
			$cli = defined( 'WP_CLI' ) && WP_CLI;
			if ( wp_doing_ajax() || ! ( is_admin() || wp_doing_cron() || $cli ) ) {
				return 0; // Not on REST or AJAX calls: those are the editor's.
			}
			if ( get_transient( self::SOURCES_FILLED . '_lock' ) ) {
				return 0; // Another request is filling.
			}
			set_transient( self::SOURCES_FILLED . '_lock', '1', MINUTE_IN_SECONDS );
			$read = self::fill_sources( self::FILL_BATCH, is_admin() && ! $cli ? 1.0 : 5.0 );
			delete_transient( self::SOURCES_FILLED . '_lock' );
			return $read;
		}

		/**
		 * Body of `fill_sources()` (tests call it directly): read up to $limit objects
		 * after the stored cursor that have rows without source text, and store
		 * their current text on those rows only (a stored source is the text the
		 * translation was made from and is kept).
		 *
		 * @param int   $limit  Objects to read.
		 * @param float $budget Seconds; no further object is read once spent.
		 * @return int Objects read.
		 */
		public static function fill_sources( $limit, $budget = 5.0 ) {
			global $wpdb;
			if ( ! Uich_L10n_Schema::current() || ! class_exists( 'Uich_L10n_Pipeline' ) ) {
				return 0;
			}
			$table = Uich_L10n_Schema::units_table();
			$at    = (string) get_option( self::SOURCES_FILLED, '' );
			$at    = 'done' === $at ? '' : $at;
			$pos   = strrpos( $at, ':' );
			$type  = false === $pos ? '' : substr( $at, 0, $pos );
			$after = false === $pos ? 0 : (int) substr( $at, $pos + 1 );
			$limit = max( 1, (int) $limit );
			$objs  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT DISTINCT object_type, object_id FROM {$table} WHERE source IS NULL AND object_type <> 'string' AND ( object_type > %s OR ( object_type = %s AND object_id > %d ) ) ORDER BY object_type, object_id LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$type,
					$type,
					$after,
					$limit
				),
				ARRAY_A
			);
			$read  = 0;
			$start = microtime( true );
			foreach ( (array) $objs as $obj ) {
				if ( $read && microtime( true ) - $start > (float) $budget ) {
					return $read; // Time budget: the rest on a later request.
				}
				$o_type = (string) $obj['object_type'];
				$o_id   = (int) $obj['object_id'];
				// The cursor moves first: an object that cannot be read is not read again.
				update_option( self::SOURCES_FILLED, $o_type . ':' . $o_id, false );
				++$read;
				$units = Uich_L10n_Pipeline::extract( $o_type, $o_id );
				if ( is_array( $units ) && $units ) {
					$units = array_map( 'strval', array_filter( $units, 'is_scalar' ) );
					if ( Uich_L10n_Units::remember_sources( $o_type, $o_id, $units, true ) ) {
						/** This action is documented in includes/l10n/core/class-uich-l10n-units.php */
						do_action( 'uichemy/l10n/units_changed', $o_type, $o_id, '' ); // Cached pages show the new match.
					}
				}
			}
			if ( count( (array) $objs ) < $limit ) {
				update_option( self::SOURCES_FILLED, 'done', true ); // Read on every back-end request.
			}
			return $read;
		}
	}
}
