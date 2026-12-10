<?php
/**
 * Uich_Filters — the pipe ( | ) filter library for the dynamic-data engine.
 *
 * Mirrors the UnblockWP/Twig filter set: string, number, date, array, WordPress, WooCommerce,
 * plus a `raw` filter that opts a value out of auto-escaping. Register more via the
 * `uich_dynamic_filters` filter hook.
 *
 * @package Uichemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_Filters' ) ) {
	class Uich_Filters {

		const RAW_PREFIX = "\0UICH_RAW\0";

		/** @var array<string,callable> */
		private static $registry = null;

		/**
		 * Markup this request's own code marked raw (mark_raw()), by hash.
		 *
		 * The marker is a plain string prefix, so a stored field value could
		 * begin with the same bytes. Only a string recorded here carries markup
		 * authority; any other marked string is treated as data.
		 *
		 * @var array<string,bool>
		 */
		private static $issued = array();

		public static function apply( $name, $value, $args = array() ) {
			$reg = self::registry();
			if ( ! isset( $reg[ $name ] ) ) {
				return $value;
			}
			$out = call_user_func( $reg[ $name ], $value, $args );
			// Raw markup stays raw through further filters (|raw|replace, |raw|split
			// and so on). Only output derived from markup this request marked raw
			// itself carries that over; any other string that happens to start with
			// the marker is still data.
			if ( self::is_trusted_raw( $value ) ) {
				self::issue_derived( $out );
			}
			return $out;
		}

		/**
		 * Record marked strings a filter derived from trusted raw markup.
		 *
		 * @param mixed $v Filter output.
		 */
		private static function issue_derived( $v ) {
			if ( is_array( $v ) ) {
				foreach ( $v as $item ) {
					if ( self::is_marked_raw( $item ) ) {
						self::$issued[ self::issued_key( $item ) ] = true;
					}
				}
				return;
			}
			if ( self::is_marked_raw( $v ) ) {
				self::$issued[ self::issued_key( $v ) ] = true;
			}
		}

		/**
		 * Mark trusted markup as raw output. Engine filters and providers use
		 * this for HTML they produced themselves; a value read from a field is
		 * never passed through it.
		 *
		 * @param mixed $html Markup.
		 * @return string
		 */
		public static function mark_raw( $html ) {
			$marked = self::RAW_PREFIX . self::strip_marks( $html );
			self::$issued[ self::issued_key( $marked ) ] = true;
			return $marked;
		}

		/**
		 * Whether a marked string was produced by mark_raw() in this request.
		 *
		 * @param mixed $v Value.
		 * @return bool
		 */
		public static function is_trusted_raw( $v ) {
			return self::is_marked_raw( $v ) && isset( self::$issued[ self::issued_key( $v ) ] );
		}

		/**
		 * Registry key for a marked string.
		 *
		 * @param string $v Marked string.
		 * @return string
		 */
		private static function issued_key( $v ) {
			return hash( 'sha256', (string) $v ) . ':' . strlen( (string) $v );
		}

		public static function is_marked_raw( $v ) {
			return is_string( $v ) && 0 === strpos( $v, self::RAW_PREFIX );
		}
		public static function unmark_raw( $v ) {
			return self::strip_marks( substr( $v, strlen( self::RAW_PREFIX ) ) );
		}

		/**
		 * A value with every raw marker taken out. A filter that marks its
		 * output raw starts from this, so `price_html|raw` or `|kses_post|raw`
		 * never carries a second marker into the page, where its NUL bytes cut
		 * the HTML off (E-R2-01).
		 *
		 * A list or an object with no string form prints as nothing, as it does
		 * without the filter (Uich_Twig::stringify_output()); casting it raised
		 * "Array to string conversion" on every view (NEW-Q1-4).
		 *
		 * @param mixed $v Value.
		 * @return string
		 */
		public static function strip_marks( $v ) {
			if ( is_array( $v ) || ( is_object( $v ) && ! method_exists( $v, '__toString' ) ) ) {
				return '';
			}
			return str_replace( self::RAW_PREFIX, '', (string) $v );
		}

		/**
		 * A value as JavaScript string content (no surrounding quotes): quotes,
		 * `<`, `>`, `&` and line breaks are \u-escaped, so it cannot end a JS
		 * string or the script tag.
		 *
		 * @param mixed $v Value.
		 * @return string
		 */
		private static function js_string_content( $v ) {
			if ( $v instanceof Uich_Provider ) {
				$v = $v->uich_read( '__toString', array() );
			}
			if ( null === $v || false === $v || is_array( $v ) || is_object( $v ) ) {
				return '';
			}
			$v    = true === $v ? '1' : self::strip_marks( (string) $v );
			$json = wp_json_encode( $v, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE );
			if ( ! is_string( $json ) || strlen( $json ) < 2 ) {
				return '';
			}
			// Square brackets as \u escapes, so a value inside a script cannot form a
			// shortcode when the page is later run through shortcodes.
			return str_replace( array( '[', ']' ), array( '\\u005B', '\\u005D' ), substr( $json, 1, -1 ) );
		}

		/**
		 * Keep only plain data (scalars, arrays, plain objects) for encoding. WordPress
		 * objects such as users, posts and terms carry account and private fields, so
		 * they are dropped rather than encoded property by property.
		 *
		 * @param mixed $v Value.
		 * @return mixed
		 */
		private static function plain_data( $v ) {
			if ( is_array( $v ) ) {
				return array_map( array( __CLASS__, 'plain_data' ), $v );
			}
			if ( $v instanceof stdClass ) {
				return (object) array_map( array( __CLASS__, 'plain_data' ), get_object_vars( $v ) );
			}
			return is_object( $v ) ? null : $v;
		}

		private static function registry() {
			if ( null !== self::$registry ) {
				return self::$registry;
			}

			$f = array();

			/* raw / escaping --------------------------------------------------- */
			$f['raw']      = function ( $v ) {
				return self::mark_raw( $v );
			};
			// Twig's escape filter: HTML by default; |e('js') escapes for a
			// JavaScript string instead. Any other context keeps the HTML escaping
			// it always had, so existing templates print as before.
			$f['e']        = function ( $v, $a = array() ) {
				if ( isset( $a[0] ) && is_string( $a[0] ) && 'js' === strtolower( trim( $a[0] ) ) ) {
					return self::js_string_content( $v );
				}
				return esc_html( (string) $v );
			};
			$f['escape']   = $f['e'];
			// A value printed inside a <script>: escaped as JavaScript string content
			// (quotes, `<`, `&` and line breaks as \uXXXX), so it reads as text in a
			// JS string and cannot end it or the tag. Uich_Twig adds it to plain
			// {{ }} outputs inside script bodies (script_outputs_as_js()).
			$f['uich_js_string'] = function ( $v ) {
				if ( self::is_trusted_raw( $v ) ) {
					return $v; // The author asked for raw output.
				}
				return self::mark_raw( self::js_string_content( $v ) );
			};
			// The same, for an output inside a <script> whose own filters escaped it
			// for HTML (|e, |esc_html, |esc_attr, |esc_url). A script body is printed
			// entity-decoded, so the value is decoded back to the text it showed
			// before and then escaped for JavaScript: ordinary text and punctuation
			// read as they did, while quotes can no longer end the JS string.
			$f['uich_js_html_string'] = function ( $v ) {
				if ( $v instanceof Uich_Provider ) {
					$v = $v->uich_read( '__toString', array() );
				}
				if ( is_string( $v ) ) {
					$v = html_entity_decode( self::strip_marks( $v ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				}
				return self::mark_raw( self::js_string_content( $v ) );
			};
			$f['esc_attr'] = function ( $v ) {
				return esc_attr( (string) $v );
			};
			$f['esc_url']  = function ( $v ) {
				return esc_url( (string) $v );
			};

			/* string ----------------------------------------------------------- */
			$f['upper']      = function ( $v ) {
				return strtoupper( (string) $v );
			};
			$f['lower']      = function ( $v ) {
				return strtolower( (string) $v );
			};
			$f['capitalize'] = function ( $v ) {
				return ucfirst( strtolower( (string) $v ) );
			};
			$f['title']      = function ( $v ) {
				return ucwords( strtolower( (string) $v ) );
			};
			$f['trim']       = function ( $v ) {
				return trim( (string) $v );
			};
			$f['nl2br']      = function ( $v ) {
				// Text, so brackets print as entities, as a plain {{ }} prints them: the page
				// is run through shortcodes after the template renders.
				return self::mark_raw( str_replace( array( '[', ']' ), array( '&#x5B;', '&#x5D;' ), nl2br( esc_html( self::strip_marks( $v ) ) ) ) );
			};
			$f['striptags']  = function ( $v ) {
				return wp_strip_all_tags( (string) $v );
			};
			$f['slug']       = function ( $v ) {
				return sanitize_title( (string) $v );
			};
			$f['truncate']   = function ( $v, $a ) {
				$len = isset( $a[0] ) ? (int) $a[0] : 100;
				$end = isset( $a[1] ) ? (string) $a[1] : '…';
				$s   = (string) $v;
				return ( mb_strlen( $s ) > $len ) ? mb_substr( $s, 0, $len ) . $end : $s;
			};
			$f['excerpt']    = function ( $v, $a ) {
				$words = isset( $a[0] ) ? (int) $a[0] : 25;
				return wp_trim_words( (string) $v, $words, '…' );
			};
			$f['replace']    = function ( $v, $a ) {
				return ( isset( $a[0], $a[1] ) ) ? str_replace( (string) $a[0], (string) $a[1], (string) $v ) : $v;
			};
			$f['split']      = function ( $v, $a ) {
				$d = isset( $a[0] ) ? (string) $a[0] : ',';
				return explode( $d, (string) $v );
			};
			$f['default']    = function ( $v, $a ) {
				$fallback = isset( $a[0] ) ? $a[0] : '';
				if ( null === $v || '' === $v || ( is_array( $v ) && empty( $v ) ) ) {
					return $fallback;
				}
				return $v;
			};
			$f['format']     = function ( $v, $a ) {
				$fmt = (string) $v;

				// The format string is template-authored, so a width or precision
				// like %1$999999999d would make vsprintf allocate a ~gigabyte string
				// — a memory-exhaustion DoS. Refuse any conversion spec whose width
				// or precision exceeds a sane cap; the format is emitted literally.
				if ( preg_match_all( '/%(?:\d+\$)?(?:[-+ 0#]|\'.)*(\d+)?(?:\.(\d+))?[bcdeEfFgGosuxX]/', $fmt, $specs, PREG_SET_ORDER ) ) {
					foreach ( $specs as $spec ) {
						$width = isset( $spec[1] ) && '' !== $spec[1] ? (int) $spec[1] : 0;
						$prec  = isset( $spec[2] ) && '' !== $spec[2] ? (int) $spec[2] : 0;
						if ( $width > 4096 || $prec > 4096 ) {
							return $fmt;
						}
					}
				}

				return vsprintf( $fmt, $a );
			};

			/* number ----------------------------------------------------------- */
			$f['number_format'] = function ( $v, $a ) {
				$dec = isset( $a[0] ) ? (int) $a[0] : 0;
				return number_format( (float) $v, $dec );
			};
			$f['abs']           = function ( $v ) {
				return abs( (float) $v );
			};
			$f['round']         = function ( $v, $a ) {
				$prec = isset( $a[0] ) ? (int) $a[0] : 0;
				return round( (float) $v, $prec );
			};

			/* date ------------------------------------------------------------- */
			$f['date']     = function ( $v, $a ) {
				$format = isset( $a[0] ) ? (string) $a[0] : get_option( 'date_format' );
				$ts     = is_numeric( $v ) ? (int) $v : strtotime( (string) $v );
				if ( 'now' === (string) $v ) {
					$ts = time();
				}
				return $ts ? wp_date( $format, $ts ) : '';
			};
			$f['time_ago'] = function ( $v ) {
				$ts = is_numeric( $v ) ? (int) $v : strtotime( (string) $v );
				return $ts ? human_time_diff( $ts, time() ) . ' ' . __( 'ago', 'uichemy' ) : '';
			};

			/* array ------------------------------------------------------------ */
			$f['first']   = function ( $v ) {
				return is_array( $v ) ? reset( $v ) : $v;
			};
			$f['last']    = function ( $v ) {
				return is_array( $v ) ? end( $v ) : $v;
			};
			$f['length']  = function ( $v ) {
				return is_array( $v ) ? count( $v ) : mb_strlen( (string) $v );
			};
			$f['keys']    = function ( $v ) {
				return is_array( $v ) ? array_keys( $v ) : array();
			};
			$f['reverse'] = function ( $v ) {
				return is_array( $v ) ? array_reverse( $v ) : strrev( (string) $v );
			};
			$f['join']    = function ( $v, $a ) {
				$glue = isset( $a[0] ) ? (string) $a[0] : ', ';
				if ( ! is_array( $v ) ) {
					return (string) $v;
				}
				$parts = array_map(
					function ( $item ) {
						if ( $item instanceof Uich_Provider ) {
								return (string) $item->uich_read( '__toString', array() ); // Gated read: `post.tags|join` prints nothing in Free.
						}
						return is_scalar( $item ) ? (string) $item : '';
					},
					$v
				);
				return implode( $glue, $parts );
			};
			$f['slice']   = function ( $v, $a ) {
				$offset = isset( $a[0] ) ? (int) $a[0] : 0;
				$len    = isset( $a[1] ) ? (int) $a[1] : null;
				return is_array( $v ) ? array_slice( $v, $offset, $len ) : mb_substr( (string) $v, $offset, $len );
			};
			// NOTE: the callable argument to map/filter/sort/find MUST be a Closure
			// (produced by a template arrow function, e.g. `x => x.title`). Accepting
			// a plain `is_callable()` value would let a template pass a PHP function
			// NAME as a string (`|map('system')`, `|map('file_get_contents')`), which
			// array_map()/call_user_func() would then execute — a template-injection
			// RCE / arbitrary-file-read. Restricting to \Closure blocks string
			// callables while preserving every legitimate arrow-function template.
			$f['map']    = function ( $v, $a ) {
				$fn = isset( $a[0] ) ? $a[0] : null;
				if ( ! is_array( $v ) || ! ( $fn instanceof \Closure ) ) {
					return $v;
				}
				return array_map( $fn, $v );
			};
			$f['filter'] = function ( $v, $a ) {
				$fn = isset( $a[0] ) ? $a[0] : null;
				if ( ! is_array( $v ) || ! ( $fn instanceof \Closure ) ) {
					return $v;
				}
				return array_values( array_filter( $v, $fn ) );
			};
			$f['sort']   = function ( $v, $a ) {
				if ( ! is_array( $v ) ) {
					return $v;
				}
				$fn = isset( $a[0] ) ? $a[0] : null;
				if ( $fn instanceof \Closure ) {
					usort(
						$v,
						function ( $x, $y ) use ( $fn ) {
							$xa = $fn( $x );
							$yb = $fn( $y );
							return $xa <=> $yb;
						}
					);
				} else {
					sort( $v );
				}
				return $v;
			};
			$f['find']   = function ( $v, $a ) {
				$fn = isset( $a[0] ) ? $a[0] : null;
				if ( is_array( $v ) && $fn instanceof \Closure ) {
					foreach ( $v as $item ) {
						if ( $fn( $item ) ) {
							return $item;
						}
					}
				}
				return null;
			};

			/* WordPress -------------------------------------------------------- */
			// Paragraphs as HTML. A value already vouched for as HTML (rendered post
			// content, another raw filter) keeps its markup as before; a plain value
			// (a meta field, a request value) may hold a visitor's or contributor's
			// text, so its markup is filtered like post content.
			$f['wpautop']    = function ( $v ) {
				$html = wpautop( self::strip_marks( $v ) );
				return self::mark_raw( self::is_trusted_raw( $v ) ? $html : wp_kses_post( $html ) );
			};
			$f['shortcodes'] = function ( $v ) {
				/**
				 * Whether the `shortcodes` filter may execute shortcodes at render
				 * time. On by default — this mirrors how WordPress runs do_shortcode()
				 * on ordinary post content, within the same author trust boundary — but
				 * a site that does not want template-authored shortcodes executed can
				 * turn it off, in which case the value is rendered (kses'd) but inert.
				 *
				 * @param bool $allow Default true.
				 */
				if ( ! apply_filters( 'uich_dynamic_allow_shortcodes', true ) ) {
					return self::mark_raw( wp_kses_post( self::strip_marks( $v ) ) );
				}
				// The shortcodes in the value run here, once; text they print is not run again
				// by the page's own shortcode pass.
				$html = do_shortcode( self::strip_marks( $v ) );
				return self::mark_raw( class_exists( 'UiChemy_Inert_Shortcodes' ) ? UiChemy_Inert_Shortcodes::apply( $html ) : $html );
			};
			$f['kses_post']  = function ( $v ) {
				return self::mark_raw( wp_kses_post( self::strip_marks( $v ) ) );
			};

			/* WooCommerce ------------------------------------------------------ */
			$f['currency'] = function ( $v ) {
				if ( function_exists( 'wc_price' ) ) {
					return self::mark_raw( wc_price( (float) $v ) );
				}
				return number_format( (float) $v, 2 );
			};

			/* utility ---------------------------------------------------------- */
			// Hex-escaped < > & ' " so the JSON stays inert inside a <script> even
			// when it is printed with |raw (the same flags the SEO JSON-LD uses).
			$f['json_encode'] = function ( $v ) {
				return wp_json_encode( self::plain_data( $v ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
			};

			/**
			 * Allow extensions to register/override filters.
			 *
			 * @param array $f Map of name => callable( $value, array $args ).
			 */
			self::$registry = apply_filters( 'uich_dynamic_filters', $f );
			return self::$registry;
		}
	}
}
