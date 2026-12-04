<?php
/**
 * UiChemy Multilingual: the Translations list, its edits and bulk actions, and
 * "Don't translate this page".
 *
 * One page of unit rows (<= 100), filtered by language, state, kind of
 * content, object and a search in the original and the translation. Kinds that
 * are one object type use Uich_L10n_Units::search(); kinds that are a group of
 * post types (pages and posts, products, menus, templates) select the page of
 * row IDs with a join on the posts table, then read the rows with by_ids().
 * Each row gets its object's title and links (one query per object type), and
 * rows whose source text is not stored yet are filled by reading their objects
 * (<= 50 per page) and storing it (remember_sources()).
 *
 * Every value a person saves goes through Uich_L10n_Human::save() (the one gate:
 * clean_value(), human state, memory, hooks). Callers check permissions; per-row
 * checks for edits and bulk actions are here (object_cap()).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Admin_List' ) ) {

	/**
	 * Translations list.
	 */
	class Uich_L10n_Admin_List {

		/**
		 * Rows per page by default, and at most.
		 */
		const PER_PAGE = 50;
		const MAX_PAGE = 100;

		/**
		 * Rows per bulk action at most.
		 */
		const MAX_BULK = 500;

		/**
		 * Objects read per page to fill missing source texts.
		 */
		const BACKFILL = 50;

		/**
		 * Kinds of content shown as filters => the object type they are.
		 */
		const KINDS = array(
			'pages'     => 'post',
			'products'  => 'post',
			'menus'     => 'post',
			'templates' => 'post',
			'terms'     => 'term',
			'options'   => 'option',
			'strings'   => 'string',
			'fields'    => 'post',
			'media'     => 'post',
			'labels'    => 'option',
		);

		/**
		 * Kinds that are a family of units across objects: kind =>
		 * Uich_L10n_Units::search() `family`.
		 */
		const FAMILIES = array(
			'fields'  => 'fields',
			'media'   => 'media',
			'labels'  => 'labels',
			// Site text without the content type labels, which have their own kind.
			'options' => 'site',
		);

		/**
		 * States as filters: all, not translated, AI, approved,
		 * edited by a person, needs review, outdated; `person` is approved and edited together.
		 */
		const STATES = array( 'untranslated', 'machine', 'reviewed', 'human', 'person', 'needs-review', 'stale' );

		/**
		 * Stored state names a row shows, taken as the filter they mean: an agent that
		 * reads `state: pending` on a row may filter by `pending`.
		 */
		const STATE_ALIASES = array(
			'pending' => 'untranslated',
			'review'  => 'needs-review',
		);

		/**
		 * Every state a filter takes: the filter names and the stored names a row shows.
		 *
		 * @return string[]
		 */
		public static function state_filters() {
			return array_merge( self::STATES, array_keys( self::STATE_ALIASES ) );
		}

		/**
		 * The template post type.
		 */
		const TEMPLATE_TYPE = 'uichemy_template';

		/**
		 * The kinds this site has, for the filter.
		 *
		 * @return array[] { kind, label }
		 */
		public static function kinds() {
			$out     = array(
				array(
					'kind'  => 'pages',
					'label' => __( 'Pages and posts', 'uichemy' ),
				),
			);
			$overlay = Uich_L10n_Languages::overlay_post_types();
			if ( in_array( 'product', $overlay, true ) || class_exists( 'WooCommerce' ) ) {
				$out[] = array(
					'kind'  => 'products',
					'label' => __( 'Products', 'uichemy' ),
				);
			}
			// Menus and templates: also block-theme navigation and builder templates, which are
			// posts too. Listed whenever they hold text (kinds_in_use() drops an empty kind), so
			// they never show under Pages and posts.
			if ( in_array( 'nav_menu_item', $overlay, true ) || in_array( 'wp_navigation', $overlay, true ) || post_type_exists( 'wp_navigation' ) ) {
				$out[] = array(
					'kind'  => 'menus',
					'label' => __( 'Menus', 'uichemy' ),
				);
			}
			if ( in_array( self::TEMPLATE_TYPE, $overlay, true ) || in_array( Uich_L10n_Languages::BRICKS_TEMPLATE, $overlay, true ) || post_type_exists( 'wp_template' ) || post_type_exists( 'elementor_library' ) ) {
				$out[] = array(
					'kind'  => 'templates',
					'label' => __( 'Templates', 'uichemy' ),
				);
			}
			if ( Uich_L10n_Languages::taxonomies() ) {
				$out[] = array(
					'kind'  => 'terms',
					'label' => __( 'Categories and tags', 'uichemy' ),
				);
			}
			$fields = class_exists( 'Uich_L10n_Fields' ) && Uich_L10n_Fields::available();
			if ( $fields && Uich_L10n_Fields::active_providers() ) {
				$out[] = array(
					'kind'  => 'fields',
					'label' => __( 'Custom fields', 'uichemy' ),
				);
			}
			if ( Uich_L10n_Languages::media() ) {
				$out[] = array(
					'kind'  => 'media',
					'label' => __( 'Media', 'uichemy' ),
				);
			}
			if ( $fields ) {
				$out[] = array(
					'kind'  => 'labels',
					'label' => __( 'Content type labels', 'uichemy' ),
				);
			}
			$out[] = array(
				'kind'  => 'options',
				'label' => __( 'Site text', 'uichemy' ),
			);
			$out[] = array(
				'kind'  => 'strings',
				'label' => __( 'Theme and plugin text', 'uichemy' ),
			);
			return $out;
		}

		/**
		 * The kinds of kinds() that hold at least one translation, each with its
		 * count, for the Translations filter: a kind with nothing in it is left
		 * out, so picking a filter never shows an empty list.
		 *
		 * @return array[] { kind, label, count }
		 */
		public static function kinds_in_use() {
			$out = array();
			foreach ( self::kinds() as $kind ) {
				$query = array(
					'kind'     => $kind['kind'],
					'per_page' => 1,
					'page'     => 1,
				);
				$found = self::query_kind( $query );
				$total = is_wp_error( $found ) ? 0 : (int) $found['total'];
				if ( $total > 0 ) {
					$out[] = $kind + array( 'count' => $total );
				}
			}
			return $out;
		}

		/**
		 * Find the rows of one page without reading or decorating them further.
		 *
		 * @param array $args { lang?, state?, kind?, type?, id?, q?, orderby?, page?, per_page? }.
		 * @return array|WP_Error Uich_L10n_Units::search() shape.
		 */
		private static function query_kind( array $args ) {
			$args = self::args( $args );
			if ( is_wp_error( $args ) ) {
				return $args;
			}
			if ( '' !== $args['builder'] ) {
				// One builder's pages: its posts' rows only (whatever kind of post they are).
				$args['ids'] = self::builder_posts( $args['builder'] );
				if ( empty( $args['id'] ) ) {
					$args['live'] = true;
					if ( '' === $args['lang'] ) {
						$args['langs'] = array_keys( Uich_L10n_Languages::secondary( false ) );
					}
				}
				return self::post_kind_page( $args );
			}
			if ( empty( $args['id'] ) ) {
				// Across the site the list counts what the Multilingual screen counts: no content in
				// the trash, deleted or set to "Don't translate", no post type or site text switched
				// off, and only languages that are set up.
				$args['live'] = true;
				if ( '' === $args['lang'] ) {
					$args['langs'] = array_keys( Uich_L10n_Languages::secondary( false ) );
				}
			}
			if ( '' !== $args['kind'] && isset( self::FAMILIES[ $args['kind'] ] ) ) {
				$args['family'] = self::FAMILIES[ $args['kind'] ];
				return Uich_L10n_Units::search( $args );
			}
			if ( '' !== $args['kind'] && 'post' === self::KINDS[ $args['kind'] ] && empty( $args['id'] ) ) {
				return self::post_kind_page( $args );
			}
			return Uich_L10n_Units::search( $args );
		}

		/**
		 * Builders a page can be made with on this site, for the Translations filter: the
		 * UiChemy page builder, and every page builder UiChemy has a driver for that is active.
		 *
		 * @return array<string,string> builder => label.
		 */
		private static function builders_map() {
			$out = array( Uich_L10n_Document::CB => __( 'UiChemy page builder', 'uichemy' ) );
			$labels = array(
				'elementor' => 'Elementor',
				'gutenberg' => __( 'Block editor (Gutenberg)', 'uichemy' ),
				'bricks'    => 'Bricks',
			);
			if ( class_exists( 'UiChemy_Builder_Registry' ) ) {
				foreach ( array_keys( UiChemy_Builder_Registry::all() ) as $slug ) {
					$out[ (string) $slug ] = isset( $labels[ $slug ] ) ? $labels[ $slug ] : ucfirst( (string) $slug );
				}
			}
			return $out;
		}

		/**
		 * The builders of builders_map() that have at least one translated page, with counts.
		 *
		 * @return array[] { builder, label, count }
		 */
		public static function builders() {
			$out = array();
			foreach ( self::builders_map() as $slug => $label ) {
				$ids = self::builder_posts( $slug );
				if ( $ids ) {
					$out[] = array(
						'builder' => $slug,
						'label'   => $label,
						'count'   => count( $ids ),
					);
				}
			}
			return $out;
		}

		/**
		 * The posts with translations made with one builder (Uich_L10n_Document::builder()).
		 *
		 * @param string $builder Builder.
		 * @return int[]
		 */
		private static function builder_posts( $builder ) {
			global $wpdb;
			if ( null === self::$by_builder ) {
				self::$by_builder = array();
				$table            = Uich_L10n_Schema::units_table();
				$ids              = $wpdb->get_col( "SELECT DISTINCT u.object_id FROM {$table} u INNER JOIN {$wpdb->posts} p ON p.ID = u.object_id WHERE u.object_type = 'post' AND p.post_status NOT IN ('trash','auto-draft') AND p.post_type NOT IN ('attachment','nav_menu_item','revision')" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				foreach ( array_map( 'intval', (array) $ids ) as $id ) {
					$b = class_exists( 'Uich_L10n_Document' ) ? (string) Uich_L10n_Document::builder( $id ) : '';
					if ( '' === $b && use_block_editor_for_post_type( (string) get_post_type( $id ) ) ) {
						$b = 'gutenberg'; // Plain block content (no builder of its own).
					}
					if ( '' !== $b ) {
						self::$by_builder[ $b ][] = $id;
					}
				}
			}
			return isset( self::$by_builder[ $builder ] ) ? self::$by_builder[ $builder ] : array();
		}

		/**
		 * The pages with translations, for the list's page picker: one row per post, with the
		 * builder it is made with (builders_map()), sorted by title.
		 *
		 * @return array[] { id, title, kind, builder, builder_label }
		 */
		public static function pages() {
			$labels = self::builders_map();
			$out    = array();
			foreach ( $labels as $slug => $label ) {
				foreach ( self::builder_posts( $slug ) as $id ) {
					$post = get_post( (int) $id );
					if ( ! $post || 'nav_menu_item' === $post->post_type ) {
						continue;
					}
					$pto   = get_post_type_object( $post->post_type );
					$out[] = array(
						'id'            => (int) $id,
						'title'         => Uich_L10n_Admin_Objects::title( 'post', (int) $id ),
						'kind'          => $pto ? (string) $pto->labels->singular_name : (string) $post->post_type,
						'builder'       => (string) $slug,
						'builder_label' => (string) $label,
					);
				}
			}
			usort(
				$out,
				static function ( $a, $b ) {
					return strcasecmp( $a['title'], $b['title'] );
				}
			);
			return array_slice( $out, 0, 2000 );
		}

		/**
		 * One page the list is narrowed to: its title, builder, and its builder's editor open in
		 * the language (UiChemy sections are edited there).
		 *
		 * @param int    $id   Post ID.
		 * @param string $lang Language code.
		 * @return array|null { type, id, title, kind, builder, builder_label, edit_in }
		 */
		public static function page_info( $id, $lang ) {
			$post = get_post( (int) $id );
			if ( ! $post ) {
				return null;
			}
			$builder = class_exists( 'Uich_L10n_Document' ) ? (string) Uich_L10n_Document::builder( (int) $id ) : '';
			if ( '' === $builder && use_block_editor_for_post_type( $post->post_type ) ) {
				$builder = 'gutenberg';
			}
			$labels  = self::builders_map();
			$context = in_array( $builder, array( 'elementor', 'bricks', 'gutenberg' ), true ) ? $builder : ( class_exists( 'Uich_L10n_Document' ) && Uich_L10n_Document::CB === $builder ? 'builder' : 'gutenberg' );
			$pto     = get_post_type_object( $post->post_type );
			return array(
				'type'          => 'post',
				'id'            => (int) $id,
				'title'         => Uich_L10n_Admin_Objects::title( 'post', (int) $id ),
				'kind'          => $pto ? (string) $pto->labels->singular_name : (string) $post->post_type,
				'builder'       => $builder,
				'builder_label' => isset( $labels[ $builder ] ) ? (string) $labels[ $builder ] : '',
				'edit_in'       => current_user_can( 'edit_post', (int) $id ) && class_exists( 'Uich_L10n_Editor_Lang' ) ? Uich_L10n_Editor_Lang::editor_url( (int) $id, $context, (string) $lang ) : '',
			);
		}

		/**
		 * Memo of builder_posts(): builder => post IDs.
		 *
		 * @var array<string,int[]>|null
		 */
		private static $by_builder = null;

		/**
		 * Post types of a post kind (and whether the list is "every other type").
		 *
		 * @param string $kind Kind.
		 * @return array { types: string[], not: bool }
		 */
		private static function kind_types( $kind ) {
			$groups = array(
				'products'  => array( 'product', 'product_variation' ),
				'menus'     => array( 'nav_menu_item', 'wp_navigation' ), // Classic menus and block-theme navigation.
				// Theme Builder, Bricks, block-theme and Elementor templates.
				'templates' => array( self::TEMPLATE_TYPE, Uich_L10n_Languages::BRICKS_TEMPLATE, 'wp_template', 'wp_template_part', 'elementor_library' ),
			);
			if ( isset( $groups[ $kind ] ) ) {
				return array(
					'types' => $groups[ $kind ],
					'not'   => false,
				);
			}
			// Pages and posts: every translated post type that is not one of the
			// groups above (media has its own kind).
			return array(
				'types' => array_merge( $groups['products'], $groups['menus'], $groups['templates'], array( 'attachment' ) ),
				'not'   => true,
			);
		}

		/**
		 * One page of the list.
		 *
		 * @param array $args { lang?, state?, kind?, type?, id?, q?, orderby?, page?, per_page? }.
		 * @return array|WP_Error { rows, total, page, per_page, pages, kinds, filled }
		 */
		public static function query( array $args ) {
			$found = self::query_kind( $args );
			if ( is_wp_error( $found ) ) {
				return $found;
			}
			$filled = self::backfill( $found['rows'] );
			$rows   = self::decorate( $found['rows'] );
			if ( isset( $args['type'], $args['id'] ) && 'post' === $args['type'] && (int) $args['id'] > 0 && ( ! isset( $args['orderby'] ) || 'updated' !== $args['orderby'] ) ) {
				$rows = self::in_page_order( (int) $args['id'], $rows ); // One page: its texts as the page shows them.
			}
			return array(
				'rows'     => $rows,
				'total'    => (int) $found['total'],
				'page'     => (int) $found['page'],
				'per_page' => (int) $found['per_page'],
				'pages'    => max( 1, (int) ceil( (int) $found['total'] / max( 1, (int) $found['per_page'] ) ) ),
				'filled'   => $filled,
			);
		}

		/**
		 * Post types a page's loops can show that have no texts of their own in the list.
		 */
		const NOT_SHOWN_TYPES = array( 'attachment', 'revision', 'nav_menu_item', 'product_variation', 'customize_changeset', 'oembed_cache', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'wp_block', 'elementor_library', 'bricks_template', 'uichemy_template' );

		/**
		 * The products, posts and categories a page's loops show (a UiChemy section's
		 * {% for product in get_products() %}, a Bricks query loop, a Query Loop block): their
		 * text is translated on those items, so the page's list shows it beside the page's own.
		 * Read by rendering the page's sections and its builder content in the site's language.
		 *
		 * @param int $post_id Post ID.
		 * @return array{posts:int[],terms:int[]}
		 */
		public static function shown_items( $post_id ) {
			static $memo = array();
			$post_id = (int) $post_id;
			if ( isset( $memo[ $post_id ] ) ) {
				return $memo[ $post_id ];
			}
			$out  = array(
				'posts' => array(),
				'terms' => array(),
			);
			$post = get_post( $post_id );
			if ( ! $post || ! class_exists( 'Uich_L10n_Document' ) ) {
				return $memo[ $post_id ] = $out; // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments.Found
			}
			$posts    = array();
			$terms    = array();
			$on_posts = static function ( $list ) use ( &$posts, $post_id ) {
				foreach ( (array) $list as $p ) {
					if ( $p instanceof WP_Post && (int) $p->ID !== $post_id && ! in_array( $p->post_type, self::NOT_SHOWN_TYPES, true ) ) {
						$posts[ (int) $p->ID ] = true;
					}
				}
				return $list;
			};
			$on_terms = static function ( $list ) use ( &$terms ) {
				foreach ( (array) $list as $t ) {
					if ( $t instanceof WP_Term && 'nav_menu' !== $t->taxonomy ) {
						$terms[ (int) $t->term_id ] = true;
					}
				}
				return $list;
			};
			$builder   = (string) Uich_L10n_Document::builder( $post_id );
			$keep_post = isset( $GLOBALS['post'] ) ? $GLOBALS['post'] : null;
			$pushed    = class_exists( 'Uich_L10n_Context' ) && class_exists( 'Uich_L10n_Languages' );
			if ( $pushed ) {
				Uich_L10n_Context::push( Uich_L10n_Languages::default_code() );
			}
			add_filter( 'the_posts', $on_posts, 999 );
			add_filter( 'get_terms', $on_terms, 999 );
			ob_start();
			try {
				$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
				setup_postdata( $post );
				if ( class_exists( 'Uich_Dynamic' ) ) {
					foreach ( Uich_L10n_Document::html_by_uid( $post_id ) as $uid => $html ) {
						if ( Uich_Dynamic::has_dynamic( $html ) ) {
							Uich_Dynamic::render_authored( $html, array( 'widget_id' => (string) $uid ), $post_id );
						}
					}
				}
				// The builder's own loops (a Bricks query loop, a Query Loop block, a shortcode).
				if ( Uich_L10n_Document::CB !== $builder && class_exists( 'Uich_L10n_Native_Html' ) ) {
					Uich_L10n_Native_Html::render( $post, '' === $builder ? 'gutenberg' : $builder );
				}
			} catch ( Throwable $e ) {
				unset( $e ); // What was read so far still counts.
			} finally {
				ob_end_clean();
				remove_filter( 'the_posts', $on_posts, 999 );
				remove_filter( 'get_terms', $on_terms, 999 );
				$GLOBALS['post'] = $keep_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
				if ( $keep_post instanceof WP_Post ) {
					setup_postdata( $keep_post );
				}
				if ( $pushed ) {
					Uich_L10n_Context::pop();
				}
			}
			$out['posts'] = array_slice( array_keys( $posts ), 0, 60 );
			$out['terms'] = array_slice( array_keys( $terms ), 0, 60 );
			return $memo[ $post_id ] = $out; // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments.Found
		}

		/**
		 * A page's rows plus the rows of what its loops show (shown_items()), each of those
		 * marked `via: loop`, in the order the page lists them.
		 *
		 * @param array $out  query() result for the page.
		 * @param array $args The page's query args (lang, state, q).
		 * @return array
		 */
		public static function with_shown_items( array $out, array $args ) {
			$items = self::shown_items( (int) $args['id'] );
			$added = 0;
			foreach ( array( 'post' => $items['posts'], 'term' => $items['terms'] ) as $type => $ids ) {
				foreach ( $ids as $id ) {
					$one = self::query(
						array(
							'lang'     => isset( $args['lang'] ) ? $args['lang'] : '',
							'state'    => isset( $args['state'] ) ? $args['state'] : '',
							'q'        => isset( $args['q'] ) ? $args['q'] : '',
							'type'     => $type,
							'id'       => (int) $id,
							'per_page' => 200,
						)
					);
					if ( is_wp_error( $one ) || empty( $one['rows'] ) ) {
						continue;
					}
					foreach ( $one['rows'] as $row ) {
						$row['via']    = 'loop';
						$out['rows'][] = $row;
						++$added;
					}
				}
			}
			$out['total'] += $added;
			$out['shown']  = count( $items['posts'] ) + count( $items['terms'] );
			return $out;
		}

		/**
		 * One page's rows in the order the page shows them: its title, address and excerpt,
		 * then its texts as the last save read them (Uich_L10n_Units::TEXT_ORDER_META; a text's
		 * attributes and heading-specific rows beside it), then anything else (images, links).
		 *
		 * @param int     $post_id Post ID.
		 * @param array[] $rows    Rows of that page.
		 * @return array[]
		 */
		private static function in_page_order( $post_id, array $rows ) {
			$order = get_post_meta( (int) $post_id, Uich_L10n_Units::TEXT_ORDER_META, true );
			$at    = array();
			foreach ( is_array( $order ) ? array_values( $order ) : array() as $i => $key ) {
				$at[ (string) $key ] = $i;
			}
			$fields = array(
				'f:post_title'   => -3,
				'f:slug'         => -2,
				'f:post_excerpt' => -1,
			);
			$rank = static function ( array $row, $i ) use ( $at, $fields ) {
				$key = (string) $row['ukey'];
				if ( isset( $fields[ $key ] ) ) {
					return array( $fields[ $key ], 0, $i );
				}
				$base = (string) preg_replace( '/~[0-9a-f]+/', '', $key ); // A heading-specific row sits with its text.
				if ( isset( $at[ $base ] ) ) {
					return array( $at[ $base ], 0, $i );
				}
				$text = (string) preg_replace( '/@.*$/', '', $base ); // An attribute (alt…) sits with its element.
				if ( isset( $at[ $text ] ) ) {
					return array( $at[ $text ], 1, $i );
				}
				return array( PHP_INT_MAX, 0, $i );
			};
			$keyed = array();
			foreach ( array_values( $rows ) as $i => $row ) {
				$keyed[] = array( $rank( $row, $i ), $row );
			}
			usort(
				$keyed,
				static function ( $a, $b ) {
					return $a[0] <=> $b[0];
				}
			);
			return array_column( $keyed, 1 );
		}

		/**
		 * Checked list arguments.
		 *
		 * @param array $args Input.
		 * @return array|WP_Error
		 */
		private static function args( array $args ) {
			$out = array(
				'lang'     => '',
				'state'    => '',
				'kind'     => '',
				'builder'  => '',
				'q'        => isset( $args['q'] ) ? trim( (string) $args['q'] ) : '',
				'orderby'  => isset( $args['orderby'] ) && 'updated' === $args['orderby'] ? 'updated' : 'object',
				'page'     => isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1,
				// One page's texts come at once (up to 500), so they read in the page's order.
				'per_page' => isset( $args['per_page'] ) ? max( 1, min( ! empty( $args['id'] ) ? 500 : self::MAX_PAGE, (int) $args['per_page'] ) ) : self::PER_PAGE,
			);
			if ( ! empty( $args['lang'] ) ) {
				if ( null === Uich_L10n_Languages::language( (string) $args['lang'], false ) || Uich_L10n_Languages::is_default( (string) $args['lang'] ) ) {
					return Uich_L10n_Admin_Objects::error( 'uich_l10n_lang', __( 'Unknown language.', 'uichemy' ), 400 );
				}
				$out['lang'] = (string) $args['lang'];
			}
			if ( ! empty( $args['state'] ) && 'all' !== $args['state'] ) {
				$state = (string) $args['state'];
				if ( isset( self::STATE_ALIASES[ $state ] ) ) {
					$state = self::STATE_ALIASES[ $state ];
				}
				if ( ! in_array( $state, self::STATES, true ) ) {
					return Uich_L10n_Admin_Objects::error( 'uich_l10n_state', __( 'Unknown state.', 'uichemy' ), 400 );
				}
				$out['state'] = $state;
			}
			if ( ! empty( $args['kind'] ) && 'all' !== $args['kind'] ) {
				if ( ! isset( self::KINDS[ $args['kind'] ] ) ) {
					return Uich_L10n_Admin_Objects::error( 'uich_l10n_kind', __( 'Unknown kind of content.', 'uichemy' ), 400 );
				}
				$out['kind'] = (string) $args['kind'];
				$out['type'] = self::KINDS[ $out['kind'] ];
			}
			if ( ! empty( $args['builder'] ) && 'all' !== $args['builder'] ) {
				if ( ! isset( self::builders_map()[ (string) $args['builder'] ] ) ) {
					return Uich_L10n_Admin_Objects::error( 'uich_l10n_builder', __( 'Unknown builder.', 'uichemy' ), 400 );
				}
				$out['builder'] = (string) $args['builder'];
			}
			if ( ! empty( $args['type'] ) ) {
				if ( ! in_array( $args['type'], Uich_L10n_Units::TYPES, true ) ) {
					return Uich_L10n_Admin_Objects::error( 'uich_l10n_type', __( 'Unknown object type.', 'uichemy' ), 400 );
				}
				$out['type'] = (string) $args['type'];
				if ( isset( $args['id'] ) && '' !== (string) $args['id'] ) {
					$id        = (int) $args['id'];
					$out['id'] = $id;
				}
			}
			if ( '' !== $out['q'] ) {
				$out['q'] = function_exists( 'mb_substr' ) ? mb_substr( $out['q'], 0, 200 ) : substr( $out['q'], 0, 200 );
			}
			return $out;
		}

		/**
		 * One page of rows of a post kind: IDs through a join on posts, rows by ID.
		 *
		 * @param array $args Checked arguments.
		 * @return array { rows, total, page, per_page }
		 */
		private static function post_kind_page( array $args ) {
			global $wpdb;
			$table  = Uich_L10n_Schema::units_table();
			$where  = "u.object_type = 'post'";
			$params = array();
			if ( '' !== $args['kind'] ) {
				$group   = self::kind_types( $args['kind'] );
				$in      = implode( ',', array_fill( 0, count( $group['types'] ), '%s' ) );
				$where  .= ' AND p.post_type ' . ( $group['not'] ? 'NOT IN' : 'IN' ) . " ({$in})";
				$params  = $group['types'];
			}
			if ( isset( $args['ids'] ) ) {
				// One builder's posts (builder_posts()); none: nothing matches.
				$ids     = $args['ids'] ? array_map( 'intval', $args['ids'] ) : array( 0 );
				$where  .= ' AND u.object_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
				$params  = array_merge( $params, $ids );
			}
			if ( ! empty( $args['type'] ) && 'post' === $args['type'] && ! empty( $args['id'] ) ) {
				$where   .= ' AND u.object_id = %d';
				$params[] = (int) $args['id'];
			}
			if ( '' !== $args['lang'] ) {
				$where   .= ' AND u.lang = %s';
				$params[] = $args['lang'];
			} elseif ( isset( $args['langs'] ) ) {
				$langs   = $args['langs'] ? array_values( array_map( 'strval', $args['langs'] ) ) : array( '' );
				$where  .= ' AND u.lang IN (' . implode( ',', array_fill( 0, count( $langs ), '%s' ) ) . ')';
				$params  = array_merge( $params, $langs );
			}
			if ( ! empty( $args['live'] ) ) {
				// As Uich_L10n_Units::search() with `live`: content in the trash, post types switched
				// off and pages set to "Don't translate" are left out.
				$where .= " AND p.post_status NOT IN ('trash','auto-draft')";
				$off    = is_callable( array( 'Uich_L10n_Admin_Service', 'off_post_types' ) ) ? Uich_L10n_Admin_Service::off_post_types() : array();
				if ( $off ) {
					$where .= ' AND p.post_type NOT IN (' . implode( ',', array_fill( 0, count( $off ), '%s' ) ) . ')';
					$params = array_merge( $params, $off );
				}
				list( $where, $params ) = Uich_L10n_Units::included( array( $where, $params ), array( 'type' => 'post' ), 'u.' );
			}
			if ( '' !== $args['state'] ) {
				$map    = array(
					'needs-review' => array( 'review' ),
					'untranslated' => array( 'pending' ),
					'person'       => array( 'reviewed', 'human' ),
				);
				$in     = isset( $map[ $args['state'] ] ) ? $map[ $args['state'] ] : array( (string) $args['state'] );
				$where .= ' AND u.state IN (' . implode( ',', array_fill( 0, count( $in ), '%s' ) ) . ')';
				$params = array_merge( $params, $in );
			}
			if ( '' !== $args['q'] ) {
				$like     = '%' . $wpdb->esc_like( $args['q'] ) . '%';
				$where   .= Uich_L10n_Schema::current() ? ' AND ( u.value LIKE %s OR u.source LIKE %s )' : ' AND u.value LIKE %s';
				$params[] = $like;
				if ( Uich_L10n_Schema::current() ) {
					$params[] = $like;
				}
			}
			$order = 'updated' === $args['orderby'] ? 'u.updated_at DESC, u.id DESC' : 'u.object_id, u.lang, u.ukey';
			$from  = "{$table} u INNER JOIN {$wpdb->posts} p ON p.ID = u.object_id";
			$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$from} WHERE {$where}", $params ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$ids   = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT u.id FROM {$from} WHERE {$where} ORDER BY {$order} LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					array_merge( $params, array( $args['per_page'], ( $args['page'] - 1 ) * $args['per_page'] ) )
				)
			);
			$by    = $ids ? Uich_L10n_Units::by_ids( array_map( 'intval', $ids ) ) : array();
			$rows  = array();
			foreach ( (array) $ids as $id ) {
				if ( isset( $by[ (int) $id ] ) ) {
					$rows[] = $by[ (int) $id ];
				}
			}
			return array(
				'rows'     => $rows,
				'total'    => $total,
				'page'     => $args['page'],
				'per_page' => $args['per_page'],
			);
		}

		/**
		 * Fill the source text of rows that have none stored yet: read their
		 * objects (at most BACKFILL per page) and store it for every language.
		 *
		 * @param array $rows Rows (by reference): `source` and `outdated` are set.
		 * @return int Objects read.
		 */
		private static function backfill( array &$rows ) {
			if ( ! Uich_L10n_Schema::current() || ! class_exists( 'Uich_L10n_Pipeline' ) || ! is_callable( array( 'Uich_L10n_Pipeline', 'extract' ) ) ) {
				return 0;
			}
			$need = array();
			foreach ( $rows as $row ) {
				if ( null === $row['source'] && 'string' !== $row['object_type'] ) {
					$need[ $row['object_type'] . ':' . $row['object_id'] ] = array( $row['object_type'], (int) $row['object_id'] );
				}
			}
			if ( ! $need ) {
				return 0;
			}
			$texts = array();
			foreach ( array_slice( $need, 0, self::BACKFILL, true ) as $k => $obj ) {
				$units = Uich_L10n_Pipeline::extract( $obj[0], $obj[1] );
				if ( is_wp_error( $units ) || ! is_array( $units ) ) {
					continue;
				}
				$units = array_map( 'strval', array_filter( $units, 'is_scalar' ) );
				Uich_L10n_Units::remember_sources( $obj[0], $obj[1], $units );
				$texts[ $k ] = $units;
			}
			foreach ( $rows as &$row ) {
				$k = $row['object_type'] . ':' . $row['object_id'];
				if ( null === $row['source'] && isset( $texts[ $k ][ $row['ukey'] ] ) ) {
					$row['source']   = $texts[ $k ][ $row['ukey'] ];
					$row['outdated'] = 'pending' !== $row['state'] && 'f:slug' !== $row['ukey'] && Uich_L10n_Hash::of( $row['source'] ) !== $row['source_hash'];
				}
			}
			unset( $row );
			return count( $texts );
		}

		/**
		 * Rows as the screen shows them: object title, kind, links, field label.
		 * One query per object type for titles.
		 *
		 * @param array $rows Rows from search()/by_ids().
		 * @return array[]
		 */
		public static function decorate( array $rows ) {
			$posts = array();
			$terms = array();
			foreach ( $rows as $row ) {
				if ( 'post' === $row['object_type'] ) {
					$posts[] = (int) $row['object_id'];
				} elseif ( 'term' === $row['object_type'] ) {
					$terms[] = (int) $row['object_id'];
				}
			}
			if ( $posts ) {
				_prime_post_caches( array_values( array_unique( $posts ) ), false, false );
			}
			if ( $terms ) {
				get_terms(
					array(
						'include'    => array_values( array_unique( $terms ) ),
						'hide_empty' => false,
						'taxonomy'   => Uich_L10n_Languages::taxonomies(),
					)
				);
			}
			$objects = array();
			$caps    = array();
			$out     = array();
			// Addresses made from the translated title: shown as written by the title's engine.
			$slugs = array();
			foreach ( $rows as $row ) {
				if ( 'post' === $row['object_type'] && 'f:slug' === (string) $row['ukey'] && Uich_L10n_Admin_Objects::SLUG_ENGINE === (string) $row['engine'] ) {
					$slugs[ (int) $row['object_id'] . ':' . (string) $row['lang'] ] = true;
				}
			}
			$title_engines = $slugs ? Uich_L10n_Admin_Objects::title_engines( $slugs ) : array();
			foreach ( $rows as $row ) {
				$k = $row['object_type'] . ':' . $row['object_id'] . ':' . $row['lang'] . ( 'string' === $row['object_type'] ? ':' . $row['context'] : '' );
				$c = $row['object_type'] . ':' . $row['object_id'];
				if ( ! isset( $objects[ $k ] ) ) {
					$objects[ $k ] = self::object_info( (string) $row['object_type'], (int) $row['object_id'], (string) $row['lang'], (string) $row['context'] );
				}
				if ( ! isset( $caps[ $c ] ) ) {
					$caps[ $c ] = true === self::object_cap( (string) $row['object_type'], (int) $row['object_id'] );
				}
				$row['label']      = 'string' === $row['object_type'] ? __( 'Text', 'uichemy' ) : self::row_label( $row );
				$row['title']      = $objects[ $k ]['title'];
				$row['kind']       = $objects[ $k ]['kind'];
				$row['edit_url']   = $objects[ $k ]['edit_url'];
				$row['view_url']   = $objects[ $k ]['view_url'];
				$row['editor_url'] = $objects[ $k ]['editor_url'];
				$row['memory']     = Uich_L10n_Units::ENGINE_MEMORY === $row['engine'];
				$pair              = (int) $row['object_id'] . ':' . (string) $row['lang'];
				if ( isset( $slugs[ $pair ] ) && 'post' === $row['object_type'] && 'f:slug' === (string) $row['ukey'] ) {
					// "Test translation" when the test engine wrote the title, not "Translated by AI".
					$row['origin'] = 'title';
					$row['engine'] = Uich_L10n_Admin_Objects::slug_engine( isset( $title_engines[ $pair ] ) ? $title_engines[ $pair ] : '' );
				}
				$row['held']       = ! empty( $row['held'] ) && in_array( (string) $row['state'], array( 'pending', 'stale' ), true ); // Waits for an Editor.
				$row['can_edit']   = $caps[ $c ];
				$row['updated_at'] = $row['updated_at'] ? mysql_to_rfc3339( (string) $row['updated_at'] ) : null;
				// A slug may be stored percent-encoded (Arabic, Hindi...): show the letters.
				if ( 'f:slug' === (string) $row['ukey'] && isset( $row['value'] ) ) {
					$row['value'] = Uich_L10n_Admin_Objects::readable_slug( (string) $row['value'] );
				}
				// Code never leaves through this list: values and sources are text.
				unset( $row['source_hash'], $row['updated_by'] );
				$out[] = $row;
			}
			return $out;
		}

		/**
		 * A row's name: field labels for custom fields and labels,
		 * plain names for media text, the generic names otherwise.
		 *
		 * @param array $row Row.
		 * @return string
		 */
		private static function row_label( array $row ) {
			$key = (string) $row['ukey'];
			if ( ( 0 === strpos( $key, 'fld:' ) || 0 === strpos( $key, 'lbl:' ) ) && class_exists( 'Uich_L10n_Admin_Fields' ) ) {
				$label = Uich_L10n_Admin_Fields::unit_label( $key, 'post' === $row['object_type'] ? (int) $row['object_id'] : 0 );
				if ( '' !== $label ) {
					return $label;
				}
			}
			if ( 'post' === $row['object_type'] && 'attachment' === get_post_type( (int) $row['object_id'] ) ) {
				$media = array(
					'f:meta:_wp_attachment_image_alt' => __( 'Alt text', 'uichemy' ),
					'f:post_excerpt'                  => __( 'Caption', 'uichemy' ),
					'f:post_title'                    => __( 'Title', 'uichemy' ),
				);
				if ( isset( $media[ $key ] ) ) {
					return $media[ $key ];
				}
			}
			return Uich_L10n_Admin_Objects::label( $key );
		}

		/**
		 * What the list shows about one object in one language.
		 *
		 * @param string $type    Object type.
		 * @param int    $id      Object ID.
		 * @param string $lang    Language code.
		 * @param string $context Where a string was seen (strings).
		 * @return array { title, kind, edit_url, view_url, editor_url }
		 */
		private static function object_info( $type, $id, $lang, $context ) {
			$out = array(
				'title'      => '',
				'kind'       => '',
				'edit_url'   => '',
				'view_url'   => '',
				'editor_url' => '',
			);
			if ( 'string' === $type ) {
				$out['title'] = '' !== $context ? $context : __( 'Seen on the site', 'uichemy' );
				$out['kind']  = __( 'Theme or plugin text', 'uichemy' );
				if ( '' !== $context && '/' === $context[0] ) {
					$out['view_url'] = home_url( $context );
				}
				return $out;
			}
			if ( 'option' === $type ) {
				$out['title']      = __( 'Site text', 'uichemy' ); // No kind: "Site text · Site text" said it twice.
				$out['editor_url'] = Uich_L10n_Admin::editor_url( 'option', 0, $lang );
				return $out;
			}
			$out['title'] = Uich_L10n_Admin_Objects::title( $type, $id );
			if ( 'term' === $type ) {
				$term = get_term( $id );
				if ( $term && ! is_wp_error( $term ) ) {
					$tax         = get_taxonomy( $term->taxonomy );
					$out['kind'] = $tax ? (string) $tax->labels->singular_name : (string) $term->taxonomy;
				}
				$out['edit_url']   = (string) get_edit_term_link( $id );
				$out['editor_url'] = Uich_L10n_Admin::editor_url( 'term', $id, $lang );
				return $out;
			}
			$post = get_post( $id );
			if ( ! $post ) {
				$out['title'] = __( '(deleted)', 'uichemy' );
				return $out;
			}
			$pto         = get_post_type_object( $post->post_type );
			$out['kind'] = 'nav_menu_item' === $post->post_type ? __( 'Menu item', 'uichemy' ) : ( Uich_L10n_Languages::BRICKS_TEMPLATE === $post->post_type ? Uich_L10n_Admin_Service::bricks_label( true ) : ( $pto ? (string) $pto->labels->singular_name : $post->post_type ) );
			$mode        = Uich_L10n_Languages::mode_for_post_type( $post->post_type );
			if ( 'posts' === $mode ) {
				// A page: the UiChemy editor on its address in this language (published), else the dashboard editor.
				$out['edit_url']   = (string) get_edit_post_link( $id, 'raw' );
				$out['editor_url'] = Uich_L10n_Admin::editor_url( 'post', $id, $lang );
				if ( 'publish' === $post->post_status && '' !== (string) $lang && class_exists( 'Uich_L10n_Links_Filter' ) ) {
					$out['view_url'] = (string) Uich_L10n_Links_Filter::permalink_in( $id, (string) $lang );
					$out['live_url'] = Uich_L10n_Columns::edit_url( $id, (string) $lang );
				}
			} else {
				$out['edit_url']   = 'nav_menu_item' === $post->post_type ? admin_url( 'nav-menus.php' ) : (string) get_edit_post_link( $id, 'raw' );
				$out['editor_url'] = Uich_L10n_Admin::editor_url( 'post', $id, $lang );
				if ( Uich_L10n_Languages::BRICKS_TEMPLATE === $post->post_type && '' !== (string) get_permalink( $id ) ) {
					// A Bricks template opens in the Bricks builder, in this language (its Composer sections show it).
					$args            = array(
						'bricks'    => 'run',
						'uich-lang' => (string) $lang,
					);
					$out['edit_url'] = add_query_arg( array_filter( $args ), (string) get_permalink( $id ) );
				}
				if ( in_array( $post->post_type, array( 'wp_navigation', 'nav_menu_item' ), true ) && '' !== (string) $lang && class_exists( 'Uich_L10n_Links_Filter' ) ) {
					// A menu has no page of its own: preview it on the home page in this language,
					// where the header shows it translated (name and arrow open the same).
					$out['view_url'] = (string) Uich_L10n_Links_Filter::url_for( Uich_L10n_Links_Filter::raw_home() . '/', (string) $lang );
				}
			}
			return $out;
		}

		/**
		 * The current user's right to change an object's translations: the
		 * object's own capability; site texts and theme/plugin texts need manage_options.
		 *
		 * @param string $type Object type.
		 * @param int    $id   Object ID.
		 * @return true|WP_Error
		 */
		public static function object_cap( $type, $id ) {
			if ( ! is_user_logged_in() ) {
				return new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'uichemy' ), array( 'status' => 401 ) );
			}
			if ( 'string' === $type ) {
				return current_user_can( 'manage_options' ) ? true : Uich_L10n_Admin_Objects::error( 'rest_forbidden', __( 'You cannot edit this content.', 'uichemy' ), 403 );
			}
			$obj = Uich_L10n_Admin_Objects::resolve( $type, $id );
			if ( ! is_wp_error( $obj ) ) {
				return true;
			}
			if ( in_array( $obj->get_error_code(), array( 'uich_l10n_not_translated', 'uich_l10n_not_found' ), true ) ) {
				// Rows of content that is gone or no longer translated: only a site
				// manager may still tidy them.
				return current_user_can( 'manage_options' ) ? true : Uich_L10n_Admin_Objects::error( 'rest_forbidden', __( 'You cannot edit this content.', 'uichemy' ), 403 );
			}
			return $obj;
		}

		/**
		 * One row by ID, or an error.
		 *
		 * @param int $id Row ID.
		 * @return array|WP_Error
		 */
		public static function row( $id ) {
			$rows = Uich_L10n_Units::by_ids( array( (int) $id ) );
			return isset( $rows[ (int) $id ] ) ? $rows[ (int) $id ] : Uich_L10n_Admin_Objects::error( 'uich_l10n_not_found', __( 'This translation no longer exists. Reload the list.', 'uichemy' ), 404 );
		}

		/**
		 * Save a person's text for one row (inline edit).
		 *
		 * @param int    $id    Row ID.
		 * @param string $value Text.
		 * @return array|WP_Error The row as the list shows it, + { adopted }.
		 */
		public static function save( $id, $value ) {
			$row = self::row( $id );
			if ( is_wp_error( $row ) ) {
				return $row;
			}
			$cap = self::object_cap( $row['object_type'], $row['object_id'] );
			if ( is_wp_error( $cap ) ) {
				return $cap;
			}
			if ( ! class_exists( 'Uich_L10n_Human' ) || ! class_exists( 'Uich_L10n_Pipeline' ) || ( 'string' !== $row['object_type'] && ! is_callable( array( 'Uich_L10n_Pipeline', 'extract' ) ) ) ) {
				return Uich_L10n_Admin_Objects::missing( __( 'The translation tools are not loaded, so translations cannot be saved right now.', 'uichemy' ) );
			}
			if ( 'f:slug' === $row['ukey'] && in_array( $row['object_type'], array( 'post', 'term' ), true ) ) {
				// An address: the same rules as the object route (reserved and taken
				// slugs refused, the old address answered with a 301, caches told).
				$saved = Uich_L10n_Admin_Objects::set_units( $row['object_type'], (int) $row['object_id'], $row['lang'], array( 'f:slug' => $value ) );
				if ( is_wp_error( $saved ) ) {
					return $saved;
				}
				$saved = array( 'adopted' => 0 );
			} else {
				$saved = Uich_L10n_Human::save( $row['object_type'], (int) $row['object_id'], $row['lang'], $row['ukey'], $value, get_current_user_id() );
			}
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
			$fresh = self::row( $id );
			if ( is_wp_error( $fresh ) ) {
				return $fresh;
			}
			$list               = self::decorate( array( $fresh ) );
			$list[0]['adopted'] = isset( $saved['adopted'] ) ? (int) $saved['adopted'] : 0;
			return $list[0];
		}

		/**
		 * A bulk action on rows: approve, lock, re-translate, delete (theme and
		 * plugin texts only). Rows the person may not change are left as they are
		 * and reported as `denied`.
		 *
		 * @param int[]  $ids    Row IDs (<= 500).
		 * @param string $action approve | lock | retranslate | delete.
		 * @return array|WP_Error { changed, skipped, denied, queued }
		 */
		public static function bulk( array $ids, $action ) {
			$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
			if ( ! $ids || count( $ids ) > self::MAX_BULK ) {
				return Uich_L10n_Admin_Objects::error( 'uich_l10n_bulk', __( 'Choose between 1 and 500 translations.', 'uichemy' ), 400 );
			}
			if ( 'retranslate' === $action && Uich_L10n_Admin_Service::needs_pro() ) {
				return Uich_L10n_Admin_Service::pro_error();
			}
			$rows    = Uich_L10n_Units::by_ids( $ids );
			$allowed = array();
			$denied  = array();
			$caps    = array();
			foreach ( $rows as $rid => $row ) {
				$k = $row['object_type'] . ':' . $row['object_id'];
				if ( ! isset( $caps[ $k ] ) ) {
					// Re-translate asks the AI again: also the AI permission (Editors and up).
					$caps[ $k ] = true === self::object_cap( $row['object_type'], (int) $row['object_id'] )
						&& ( 'retranslate' !== $action || Uich_L10n_Admin_Objects::can_ai( (string) $row['object_type'], (int) $row['object_id'] ) );
				}
				if ( $caps[ $k ] ) {
					$allowed[ $rid ] = $row;
				} else {
					$denied[] = (int) $rid;
				}
			}
			if ( ! $allowed ) {
				return Uich_L10n_Admin_Objects::error( 'rest_forbidden', __( 'You cannot change these translations.', 'uichemy' ), $rows ? 403 : 404 );
			}
			$out = array(
				'changed' => 0,
				'skipped' => array(),
				'denied'  => $denied,
				'queued'  => 0,
			);
			if ( 'delete' === $action ) {
				$keys = array();
				foreach ( $allowed as $rid => $row ) {
					if ( 'string' === $row['object_type'] ) {
						$keys[] = (string) $row['ukey'];
					} else {
						$out['skipped'][] = (int) $rid;
					}
				}
				$out['changed'] = $keys && class_exists( 'Uich_L10n_Strings' ) ? Uich_L10n_Strings::delete( array_values( array_unique( $keys ) ) ) : 0;
				return $out;
			}
			$map = array(
				'approve'     => 'reviewed',
				'lock'        => 'human',
				'retranslate' => 'stale',
			);
			if ( ! isset( $map[ $action ] ) ) {
				return Uich_L10n_Admin_Objects::error( 'uich_l10n_bulk', __( 'Unknown action.', 'uichemy' ), 400 );
			}
			$none = array(
				'changed' => 0,
				'skipped' => array(),
				'already' => 0,
				'objects' => array(),
			);
			$ids  = array_keys( $allowed );
			$kept = $none;
			if ( 'approve' === $action ) {
				// Approving a "Needs review" text keeps it as a person's text, like Keep in the editor.
				$review = array_keys( wp_list_filter( $allowed, array( 'state' => 'review' ) ) );
				if ( $review ) {
					$kept = Uich_L10n_Units::bulk_state( $review, 'human', get_current_user_id() );
					$ids  = array_values( array_diff( $ids, $review ) );
				}
				// A person's text is final already: nothing to approve, say so (not "could not change").
				$human        = array_keys( wp_list_filter( $allowed, array( 'state' => 'human' ) ) );
				$out['human'] = count( $human );
				$ids          = array_values( array_diff( $ids, $human ) );
			}
			$result         = $ids ? Uich_L10n_Units::bulk_state( $ids, $map[ $action ], get_current_user_id() ) : $none;
			$out['changed'] = (int) $result['changed'] + (int) $kept['changed'];
			$out['skipped'] = array_values( array_map( 'intval', array_merge( $result['skipped'], $kept['skipped'] ) ) );
			$out['already'] = (int) $result['already'] + (int) $kept['already'];
			if ( 'retranslate' === $action && Uich_L10n_Core::active() ) {
				foreach ( $result['objects'] as $obj ) {
					if ( true === Uich_L10n_Admin_Objects::enqueue( $obj['type'], $obj['id'], $obj['lang'] ) ) {
						++$out['queued'];
					}
				}
			}
			return $out;
		}

		/*
		 * ------------------------------------------------------------------
		 * "Don't translate this page"
		 * ------------------------------------------------------------------
		 */

		/**
		 * Mark or unmark a page as never translated.
		 *
		 * @param int  $id       Post ID.
		 * @param bool $excluded Excluded.
		 * @return array|WP_Error { id, excluded, by_rule, changed }
		 */
		public static function exclude_post( $id, $excluded ) {
			$source = (int) $id;
			$post   = get_post( $source );
			if ( ! $post ) {
				return Uich_L10n_Admin_Objects::error( 'uich_l10n_not_found', __( 'Page not found.', 'uichemy' ), 404 );
			}
			if ( 'posts' !== Uich_L10n_Languages::mode_for_post_type( $post->post_type ) ) {
				return Uich_L10n_Admin_Objects::error( 'uich_l10n_not_translated', __( 'Only translated pages, posts and other page types can be left out.', 'uichemy' ), 400 );
			}
			$changed = Uich_L10n_Exclusions::set_post( $source, (bool) $excluded );
			return self::exclusion_state( $source ) + array( 'changed' => (bool) $changed );
		}

		/**
		 * Whether a page is left out, and why.
		 *
		 * @param int $source Source post ID.
		 * @return array { id, title, edit_url, excluded, by_rule }
		 */
		public static function exclusion_state( $source ) {
			$flag = '1' === (string) get_post_meta( (int) $source, Uich_L10n_Exclusions::META, true );
			return array(
				'id'       => (int) $source,
				'title'    => Uich_L10n_Admin_Objects::title( 'post', (int) $source ),
				'edit_url' => (string) get_edit_post_link( (int) $source, 'raw' ),
				'excluded' => $flag,
				'by_rule'  => ! $flag && Uich_L10n_Exclusions::post_excluded( (int) $source ),
			);
		}

		/**
		 * Pages marked "Don't translate" (at most 200).
		 *
		 * @return array[] exclusion_state() rows.
		 */
		public static function excluded_posts() {
			$ids = get_posts(
				array(
					'post_type'        => 'any',
					'post_status'      => array( 'publish', 'future', 'draft', 'pending', 'private' ),
					'meta_key'         => Uich_L10n_Exclusions::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value'       => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'fields'           => 'ids',
					'posts_per_page'   => 200,
					'orderby'          => 'title',
					'order'            => 'ASC',
					'suppress_filters' => true,
				)
			);
			$out = array();
			foreach ( (array) $ids as $id ) {
				$out[] = self::exclusion_state( (int) $id );
			}
			return $out;
		}

		/**
		 * Most items the setup wizard lists for "Which pages to translate".
		 */
		const SETUP_PAGES_MAX = 500;

		/**
		 * Every page, post and other item of every kind that can be translated (custom post
		 * types too, also those not switched on yet under Settings), for the setup wizard's
		 * checklist: whether each one is translated or left out. `extra`: the rest the person
		 * chooses (taxonomies, image texts, site text) and the menus.
		 *
		 * @return array { items: [ { id, title, type, status, excluded, by_rule } ], types: [ { name, label, on } ], extra: array, more: bool }
		 */
		public static function setup_pages() {
			$types = array();
			foreach ( Uich_L10n_Admin_Service::post_type_choices() as $choice ) {
				$types[] = array(
					'name'  => (string) $choice['name'],
					'label' => (string) $choice['label'],
					'on'    => ! empty( $choice['on'] ),
				);
			}
			$extra = self::setup_extra();
			if ( ! $types ) {
				return array(
					'items' => array(),
					'types' => array(),
					'extra' => $extra,
					'more'  => false,
				);
			}
			$ids  = get_posts(
				array(
					'post_type'        => wp_list_pluck( $types, 'name' ),
					'post_status'      => array( 'publish', 'future', 'draft', 'pending', 'private' ),
					'fields'           => 'ids',
					'posts_per_page'   => self::SETUP_PAGES_MAX + 1,
					'orderby'          => array(
						'menu_order' => 'ASC',
						'title'      => 'ASC',
					),
					'no_found_rows'    => true,
					'suppress_filters' => true,
				)
			);
			$more = count( $ids ) > self::SETUP_PAGES_MAX;
			$out  = array();
			foreach ( array_slice( (array) $ids, 0, self::SETUP_PAGES_MAX ) as $id ) {
				$state = self::exclusion_state( (int) $id );
				$out[] = array(
					'id'       => $state['id'],
					'title'    => $state['title'],
					'type'     => (string) get_post_type( (int) $id ),
					'status'   => (string) get_post_status( (int) $id ),
					'excluded' => $state['excluded'],
					'by_rule'  => $state['by_rule'],
				);
			}
			return array(
				'items' => $out,
				'types' => $types,
				'extra' => $extra,
				'more'  => $more,
			);
		}

		/**
		 * The rest of what can be translated, for the wizard, each the person's choice: every
		 * public taxonomy (Settings' taxonomies_off), image texts (media) and the site's own text
		 * (site_text). Menus are translated with their pages: listed by name, not a choice.
		 *
		 * @return array { choices: [ { key, label, desc, on } ], menus: string[] }
		 */
		private static function setup_extra() {
			$choices = array();
			$off     = (array) Uich_L10n_Languages::get( 'taxonomies_off' );
			$where   = array(
				'public'  => true,
				'show_ui' => true,
			);
			foreach ( get_taxonomies( $where, 'objects' ) as $tax ) {
				if ( in_array( $tax->name, array( 'nav_menu', 'link_category', 'post_format', 'wp_theme', 'wp_template_part_area' ), true ) ) {
					continue;
				}
				$choices[] = array(
					'key'   => 'tax:' . $tax->name,
					'label' => (string) $tax->labels->name,
					'desc'  => '',
					'on'    => ! in_array( $tax->name, $off, true ),
				);
			}
			$choices[] = array(
				'key'   => 'media',
				'label' => __( 'Image texts', 'uichemy' ),
				'desc'  => __( 'Alt text and captions of images', 'uichemy' ),
				'on'    => Uich_L10n_Languages::media(),
			);
			$choices[] = array(
				'key'   => 'site_text',
				'label' => __( 'Site text', 'uichemy' ),
				'desc'  => __( 'Site title and tagline', 'uichemy' ),
				'on'    => Uich_L10n_Languages::site_text(),
			);
			$menus = array();
			foreach ( (array) wp_get_nav_menus() as $menu ) {
				$menus[] = html_entity_decode( (string) $menu->name, ENT_QUOTES, 'UTF-8' );
			}
			return array(
				'choices' => $choices,
				'menus'   => $menus,
			);
		}

		/**
		 * The setup wizard's checklist saved: these pages are left out, those
		 * are translated again. Each goes through exclude_post().
		 *
		 * @param int[]         $exclude Post IDs to leave out.
		 * @param int[]         $include Post IDs to translate.
		 * @param string[]|null $types   The kinds of content to translate (Settings' post types), null = unchanged.
		 * @param string[]|null $extra   The extra choices ticked (setup_extra() keys), null = unchanged.
		 * @return array|WP_Error setup_pages(), or the first error.
		 */
		public static function save_setup_pages( array $exclude, array $include, $types = null, $extra = null ) {
			if ( is_array( $extra ) ) {
				$on   = array_map( 'strval', $extra );
				$taxo = array();
				foreach ( self::setup_extra()['choices'] as $choice ) {
					if ( 0 === strpos( $choice['key'], 'tax:' ) && ! in_array( $choice['key'], $on, true ) ) {
						$taxo[] = substr( $choice['key'], 4 );
					}
				}
				$saved = Uich_L10n_Admin_Service::save_settings(
					array(
						'taxonomies_off' => $taxo,
						'media'          => in_array( 'media', $on, true ),
						'site_text'      => in_array( 'site_text', $on, true ),
					)
				);
				if ( is_wp_error( $saved ) ) {
					return $saved;
				}
			}
			if ( is_array( $types ) ) {
				$offered = wp_list_pluck( Uich_L10n_Admin_Service::post_type_choices(), 'name' );
				$kept    = array_values( array_diff( (array) Uich_L10n_Languages::get( 'post_types' ), $offered ) ); // Kinds not offered here stay as they are.
				$want    = array_values( array_unique( array_merge( $kept, array_intersect( array_map( 'strval', $types ), $offered ) ) ) );
				$saved   = Uich_L10n_Admin_Service::save_settings( array( 'post_types' => $want ) );
				if ( is_wp_error( $saved ) ) {
					return $saved;
				}
			}
			$jobs = array();
			foreach ( array_slice( array_map( 'absint', $exclude ), 0, 1000 ) as $id ) {
				$jobs[ $id ] = true;
			}
			foreach ( array_slice( array_map( 'absint', $include ), 0, 1000 ) as $id ) {
				$jobs[ $id ] = false;
			}
			foreach ( $jobs as $id => $excluded ) {
				if ( ! $id ) {
					continue;
				}
				if ( ! current_user_can( 'edit_post', $id ) ) {
					return Uich_L10n_Admin_Objects::error( 'uich_l10n_forbidden', __( 'You cannot change this page.', 'uichemy' ), 403, array( 'id' => $id ) );
				}
				$done = self::exclude_post( $id, $excluded );
				if ( is_wp_error( $done ) ) {
					return $done;
				}
			}
			return self::setup_pages();
		}
	}
}
