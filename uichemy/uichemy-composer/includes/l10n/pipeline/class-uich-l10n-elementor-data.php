<?php
/**
 * UiChemy Multilingual: Elementor's stored page data (`_elementor_data`) where a language needs it.
 *
 * Texts are never read from this data: a page's texts are read from what Elementor renders
 * (Uich_L10n_Native_Html). This class serves the places that work on the stored tree:
 *
 *   - the Elementor editor opened in a language (Uich_L10n_Editor_Lang): the builder's own
 *     widgets show their translation in their text controls, and on save every text control
 *     gets the original back (design changes stay). Which settings are text is asked of
 *     Elementor itself, per widget: its controls of type text, textarea and wysiwyg (and those
 *     inside repeaters), and on atomic (v4) widgets the props of type string and html. No
 *     widget is named here, so a third-party widget works the same way;
 *   - the global widgets and templates a page embeds (translated with it, Uich_L10n_Queue).
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Elementor_Data' ) ) {

	/**
	 * Elementor data helpers.
	 */
	class Uich_L10n_Elementor_Data {

		/**
		 * Elementor control types that hold text a visitor reads.
		 */
		const TEXT_CONTROLS = array( 'text', 'textarea', 'wysiwyg' );

		/**
		 * Atomic (v4) prop types that hold text.
		 */
		const ATOMIC_TEXT = array( 'string', 'html', 'html-v2', 'escaped-html', 'html-v3', 'rich-text' );

		/**
		 * Atomic prop keys that are never text even when typed as a string.
		 */
		const ATOMIC_NOT_TEXT = array( 'tag', 'classes', 'link', 'attributes', 'id', 'css_id', '_cssid', 'image', 'source', 'url', 'href' );

		/**
		 * Text settings per widget type (spec()).
		 *
		 * @var array<string,array>
		 */
		private static $specs = array();

		/**
		 * The decoded `_elementor_data` of a post, or null when it does not decode.
		 *
		 * @param int $post_id Post ID.
		 * @return array|null
		 */
		public static function tree( $post_id ) {
			$raw = get_post_meta( (int) $post_id, '_elementor_data', true );
			if ( is_array( $raw ) ) {
				return $raw;
			}
			if ( ! is_string( $raw ) || '' === $raw ) {
				return null;
			}
			$tree = json_decode( $raw, true );
			return is_array( $tree ) ? $tree : null;
		}

		/**
		 * The text settings of a widget type, from its controls: { fields: string[], repeaters: { key: string[] } }.
		 * Empty for an unknown widget (its plugin off): nothing of it is touched.
		 *
		 * @param string $type Widget type.
		 * @return array
		 */
		public static function spec( $type ) {
			$type = (string) $type;
			if ( isset( self::$specs[ $type ] ) ) {
				return self::$specs[ $type ];
			}
			$spec = array(
				'fields'    => array(),
				'repeaters' => array(),
			);
			$widget = null;
			if ( '' !== $type && 'uichemy-composer' !== $type && class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->widgets_manager ) ) {
				$widget = \Elementor\Plugin::$instance->widgets_manager->get_widget_types( $type );
			}
			$controls = array();
			if ( $widget && method_exists( $widget, 'get_controls' ) ) {
				try {
					$controls = (array) $widget->get_controls();
				} catch ( Throwable $e ) {
					$controls = array();
				}
			}
			foreach ( $controls as $key => $control ) {
				$ctype = is_array( $control ) && isset( $control['type'] ) ? (string) $control['type'] : '';
				if ( in_array( $ctype, self::TEXT_CONTROLS, true ) ) {
					$spec['fields'][] = (string) $key;
				} elseif ( ! empty( $control['fields'] ) && is_array( $control['fields'] ) ) {
					// A repeater: 'repeater', or a widget's own kind of it (Elementor Pro's Form: 'form-fields-repeater').
					foreach ( $control['fields'] as $sub_key => $sub ) {
						$name  = is_array( $sub ) && isset( $sub['name'] ) ? (string) $sub['name'] : (string) $sub_key;
						$stype = is_array( $sub ) && isset( $sub['type'] ) ? (string) $sub['type'] : '';
						if ( in_array( $stype, self::TEXT_CONTROLS, true ) ) {
							$spec['repeaters'][ (string) $key ][] = $name;
						}
					}
				}
			}
			self::$specs[ $type ] = $spec;
			return $spec;
		}

		/**
		 * Whether an atomic (v4) setting is a text prop: { $$type: string|html, value: string }.
		 *
		 * @param string $key   Setting key.
		 * @param mixed  $value Setting value.
		 * @return bool
		 */
		private static function atomic_text( $key, $value ) {
			if ( ! is_array( $value ) || ! isset( $value['$$type'], $value['value'] ) || in_array( strtolower( (string) $key ), self::ATOMIC_NOT_TEXT, true ) ) {
				return false;
			}
			$type = (string) $value['$$type'];
			if ( ! in_array( $type, self::ATOMIC_TEXT, true ) && false === strpos( $type, 'html' ) ) {
				return false;
			}
			return null !== self::atomic_path( $value );
		}

		/**
		 * Where an atomic text prop keeps its string: ['value'], or ['value','content'] /
		 * ['value','content','value'] (html-v2 holds { content, children }).
		 *
		 * @param array $value Prop.
		 * @return string[]|null
		 */
		private static function atomic_path( array $value ) {
			if ( is_string( $value['value'] ) ) {
				return array( 'value' );
			}
			if ( is_array( $value['value'] ) && isset( $value['value']['content'] ) ) {
				if ( is_string( $value['value']['content'] ) ) {
					return array( 'value', 'content' );
				}
				if ( is_array( $value['value']['content'] ) && isset( $value['value']['content']['value'] ) && is_string( $value['value']['content']['value'] ) ) {
					return array( 'value', 'content', 'value' );
				}
			}
			return null;
		}

		/**
		 * Call $fn on every text setting of the builder's own widgets (UiChemy widgets aside) and
		 * write back what it returns. $fn( string $value, string $path ): string.
		 *
		 * @param array    $elements Elements.
		 * @param callable $fn       Visitor.
		 * @return array
		 */
		public static function map_texts( array $elements, $fn ) {
			foreach ( $elements as $i => $el ) {
				if ( ! is_array( $el ) ) {
					continue;
				}
				$id = isset( $el['id'] ) ? (string) $el['id'] : (string) $i;
				if ( isset( $el['elType'], $el['settings'] ) && is_array( $el['settings'] ) && ! ( function_exists( 'uichemy_is_composer_widget_node' ) && uichemy_is_composer_widget_node( $el ) ) ) {
					$settings = $el['settings'];
					$spec     = 'widget' === $el['elType'] && isset( $el['widgetType'] ) ? self::spec( (string) $el['widgetType'] ) : array(
						'fields'    => array(),
						'repeaters' => array(),
					);
					foreach ( $spec['fields'] as $key ) {
						if ( isset( $settings[ $key ] ) && is_string( $settings[ $key ] ) && '' !== $settings[ $key ] ) {
							$settings[ $key ] = (string) $fn( $settings[ $key ], $id . '/' . $key );
						}
					}
					foreach ( $spec['repeaters'] as $rep => $keys ) {
						if ( empty( $settings[ $rep ] ) || ! is_array( $settings[ $rep ] ) ) {
							continue;
						}
						foreach ( $settings[ $rep ] as $n => $item ) {
							if ( ! is_array( $item ) ) {
								continue;
							}
							$row = isset( $item['_id'] ) ? (string) $item['_id'] : (string) $n;
							foreach ( (array) $keys as $key ) {
								if ( isset( $item[ $key ] ) && is_string( $item[ $key ] ) && '' !== $item[ $key ] ) {
									$settings[ $rep ][ $n ][ $key ] = (string) $fn( $item[ $key ], $id . '/' . $rep . '/' . $row . '/' . $key );
								}
							}
						}
					}
					// Atomic (v4) elements: their text props.
					foreach ( $settings as $key => $value ) {
						if ( ! self::atomic_text( $key, $value ) ) {
							continue;
						}
						$path = self::atomic_path( $value );
						$ref  = &$settings[ $key ];
						foreach ( $path as $step ) {
							$ref = &$ref[ $step ];
						}
						if ( '' !== $ref ) {
							$ref = (string) $fn( $ref, $id . '/' . $key . '/$' );
						}
						unset( $ref );
					}
					$elements[ $i ]['settings'] = $settings;
				}
				if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
					$elements[ $i ]['elements'] = self::map_texts( $el['elements'], $fn );
				}
			}
			return $elements;
		}

		/**
		 * Every text setting of a tree: path => value.
		 *
		 * @param array $tree Tree.
		 * @return array<string,string>
		 */
		public static function texts( array $tree ) {
			$out = array();
			self::map_texts(
				$tree,
				function ( $value, $path ) use ( &$out ) {
					$out[ $path ] = (string) $value;
					return $value;
				}
			);
			return $out;
		}

		/**
		 * A tree with each text setting shown in a language: its translation by its words.
		 *
		 * @param array                $tree   Tree (the original's text).
		 * @param array<string,string> $values The language's units.
		 * @return array
		 */
		public static function translate( array $tree, array $values ) {
			if ( ! $values || ! class_exists( 'Uich_L10n_Native_Html' ) ) {
				return $tree;
			}
			// A setting holds the words only, while the page shows them as text, in an attribute
			// (a form field's placeholder or label: `t:{hash}@placeholder`) or under a heading
			// (`t:{hash}~{ctx}`): each translation is also offered under its plain text key.
			foreach ( $values as $key => $value ) {
				if ( 0 === strpos( (string) $key, 't:' ) && preg_match( '/^t:([0-9a-f]{12})(?:~[0-9a-f]{8})?(?:@[a-z-]+)?$/', (string) $key, $m ) && ! isset( $values[ 't:' . $m[1] ] ) ) {
					$values[ 't:' . $m[1] ] = $value;
				}
			}
			return self::map_texts(
				$tree,
				function ( $value ) use ( $values ) {
					$next = Uich_L10n_Native_Html::apply( (string) $value, $values );
					return $next === $value ? $value : self::like_source( $next, (string) $value );
				}
			);
		}

		/**
		 * A tree edited in a language with the original's text back in every text setting the
		 * original has (styles, layout and every other setting stay as edited).
		 *
		 * @param array                $edited  The tree as the editor saved it.
		 * @param array                $source  The stored tree.
		 * @param array<string,string> $values  The language's units (what the editor showed).
		 * @param int                  $changed Set to the number of texts a person changed (not kept).
		 * @return array
		 */
		public static function restore( array $edited, array $source, array $values, &$changed = 0, $known = null ) {
			$own     = self::texts( $source );
			$shown   = self::texts( self::translate( $source, $values ) );
			$changed = 0;
			return self::map_texts(
				$edited,
				function ( $value, $path ) use ( $own, $shown, &$changed, $known ) {
					if ( ! array_key_exists( $path, $own ) ) {
						return $value; // A widget added in this editor: its text is the page's own.
					}
					// No key known (a page not read yet): every text control is the page's text.
					if ( is_array( $known ) && $known && ! self::is_page_text( $own[ $path ], $known ) ) {
						return $value; // Configuration (a form's e-mail fields, a message never on the page): as edited.
					}
					if ( $value !== $own[ $path ] && ( ! isset( $shown[ $path ] ) || $value !== $shown[ $path ] ) ) {
						++$changed;
					}
					return $own[ $path ];
				}
			);
		}

		/**
		 * The page's text keys in any state (base form: no heading context, no attribute).
		 *
		 * @param int $post_id Post ID.
		 * @return array<string,bool>
		 */
		public static function page_keys( $post_id ) {
			global $wpdb;
			if ( ! class_exists( 'Uich_L10n_Schema' ) ) {
				return array();
			}
			$table = Uich_L10n_Schema::units_table();
			$out   = array();
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT ukey FROM {$table} WHERE object_type = 'post' AND object_id = %d AND ukey LIKE %s", (int) $post_id, $wpdb->esc_like( 't:' ) . '%' ) ) as $key ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( preg_match( '/^t:([0-9a-f]{12})/', (string) $key, $m ) ) {
					$out[ 't:' . $m[1] ] = true;
				}
			}
			return $out;
		}

		/**
		 * Whether a setting's words are text the page shows (one of its keys).
		 *
		 * @param string             $value Setting value.
		 * @param array<string,bool> $known page_keys().
		 * @return bool
		 */
		public static function is_page_text( $value, array $known ) {
			if ( ! class_exists( 'Uich_L10n_Section_Units' ) ) {
				return true;
			}
			foreach ( array_keys( Uich_L10n_Section_Units::units( '', '<div>' . (string) $value . '</div>' ) ) as $key ) {
				if ( preg_match( '/^t:([0-9a-f]{12})/', (string) $key, $m ) && isset( $known[ 't:' . $m[1] ] ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * A translation written into a setting the way the source setting is written: plain text
		 * stays plain (no `&amp;` where the source had `&`).
		 *
		 * @param string $value  Written value (escaped text).
		 * @param string $source Source setting value.
		 * @return string
		 */
		public static function like_source( $value, $source ) {
			if ( false !== strpos( (string) $source, '<' ) || preg_match( '/&(?:#[0-9]+|#x[0-9a-f]+|[a-z][a-z0-9]*);/i', (string) $source ) ) {
				return (string) $value;
			}
			return html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}

		/**
		 * The library templates the global widgets of a tree point at, and those other widgets
		 * embed through a template setting (a switcher's `content_a_template`, tab items'
		 * `content_template`).
		 *
		 * @param array $tree Decoded `_elementor_data`.
		 * @return int[]
		 */
		public static function globals( array $tree ) {
			$out  = array();
			$walk = function ( array $elements ) use ( &$walk, &$out ) {
				$embedded = function ( $key, $value ) {
					return is_string( $key ) && preg_match( '/template(?:_id)?$/', $key ) && ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) && 'elementor_library' === get_post_type( (int) $value );
				};
				foreach ( $elements as $element ) {
					if ( ! is_array( $element ) ) {
						continue;
					}
					if ( isset( $element['elType'], $element['widgetType'], $element['templateID'] ) && 'widget' === $element['elType'] && 'global' === $element['widgetType'] && is_numeric( $element['templateID'] ) ) {
						$out[] = (int) $element['templateID'];
					} elseif ( isset( $element['elType'], $element['settings'] ) && 'widget' === $element['elType'] && is_array( $element['settings'] ) ) {
						foreach ( $element['settings'] as $key => $value ) {
							if ( $embedded( $key, $value ) ) {
								$out[] = (int) $value;
							} elseif ( is_array( $value ) && isset( $value[0] ) ) {
								foreach ( $value as $item ) {
									foreach ( is_array( $item ) ? $item : array() as $item_key => $item_value ) {
										if ( $embedded( $item_key, $item_value ) ) {
											$out[] = (int) $item_value;
										}
									}
								}
							}
						}
					}
					if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
						$walk( $element['elements'] );
					}
				}
			};
			$walk( $tree );
			return array_values( array_unique( array_filter( $out ) ) );
		}
	}
}
