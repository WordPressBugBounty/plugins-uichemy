<?php
/**
 * UiChemy Multilingual: the visible texts of JavaScript UiChemy prints
 * (a Composer section's own code, scripts inside a section, page and site
 * code).
 *
 * Nothing runs: the code is read with a small lexer (strings, template
 * literals, comments, regular expressions and code apart, nested `${}`
 * included) and each string that puts words on the page is a text, named by
 * its words like every other text (`t:{hash}`, Uich_L10n_Section_Units), so
 * "Show more" in a button and in the code that changes it share one
 * translation. On a page in another language the code is printed with the
 * translated string in place of the source one (same quotes, escaped for
 * that quote); the code itself is never changed otherwise.
 *
 * Which strings (texts()):
 *   - a string, template literal, or `'…' + value + '…'` chain written where
 *     the page shows it (a "sink"): `.textContent =`, `.innerText =`,
 *     `.innerHTML =`, `.placeholder =`, `.title =`, `.alt =`, `.ariaLabel =`,
 *     `document.title =`, `alert()`, `confirm()`, `prompt()`,
 *     `createTextNode()`, `insertAdjacentHTML()`, `append()`, `prepend()`,
 *     `before()`, `after()`, `replaceWith()`, `replaceChildren()`,
 *     `setAttribute('title' | 'aria-label' | 'placeholder' | 'alt', …)`,
 *     jQuery `.text()`, `.html()`, `.attr('title', …)`. A chain or a template
 *     literal is one text with its values as `{{ js0 }}`, `{{ js1 }}`… (kept
 *     as they are, like Twig, so a translation may move them); it is printed
 *     back as a template literal.
 *   - any other string that reads as words (prose()): a message in an object
 *     (`{ ok: 'Thanks for subscribing!' }`), a list of labels.
 *   - never: an object key, a selector, an event or attribute name, a class,
 *     an address, a storage key, CSS, a console message (the arguments of
 *     querySelector(), addEventListener(), classList.*(), fetch()… CODE_CALLS).
 *   - a string compared with `===`, `!==`, `==`, `!=` or in `case 'x':` only
 *     when the same words are translated (a text of the page or of this code
 *     elsewhere), so `btn.textContent === 'Show more'` keeps working once the
 *     button reads "Afficher plus".
 *   - HTML in a string (`'<strong>Added</strong> to cart'`) is read as HTML,
 *     tags kept.
 *
 * Opt out / in, in the code: a comment holding `no-translate` right before a
 * string leaves it as it is; `translate` (alone) makes it a text; a comment
 * `uichemy-no-translate` anywhere leaves the whole script alone.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Js' ) ) {

	/**
	 * JavaScript texts.
	 */
	class Uich_L10n_Js {

		/**
		 * Longest script read (bytes): longer code is printed as it is.
		 */
		const MAX_JS = 524288;

		/**
		 * Longest string read as a text.
		 */
		const MAX_TEXT = 4000;

		/**
		 * Properties whose assigned value the page shows.
		 */
		const SINK_PROPS = array( 'textContent', 'innerText', 'innerHTML', 'outerHTML', 'placeholder', 'title', 'alt', 'ariaLabel', 'ariaDescription', 'ariaPlaceholder', 'ariaValueText', 'ariaRoleDescription', 'label' );

		/**
		 * Calls whose arguments (all, or the listed 0-based ones) the page shows.
		 */
		const SINK_CALLS = array(
			'alert'              => null,
			'confirm'            => null,
			'prompt'             => array( 0 ),
			'createTextNode'     => null,
			'insertAdjacentHTML' => array( 1 ),
			'insertAdjacentText' => array( 1 ),
			'append'             => null,
			'prepend'            => null,
			'before'             => null,
			'after'              => null,
			'replaceWith'        => null,
			'replaceChildren'    => null,
			'write'              => null,
			'writeln'            => null,
			'text'               => array( 0 ),
			'html'               => array( 0 ),
			'Notification'       => array( 0 ),
		);

		/**
		 * Attributes whose value the page shows (setAttribute(), jQuery attr()).
		 */
		const VISIBLE_ATTRS = array( 'title', 'aria-label', 'aria-description', 'aria-placeholder', 'aria-valuetext', 'aria-roledescription', 'placeholder', 'alt', 'label' );

		/**
		 * Calls whose string arguments are code: never texts.
		 */
		const CODE_CALLS = array(
			'querySelector', 'querySelectorAll', 'getElementById', 'getElementsByClassName', 'getElementsByTagName', 'getElementsByName',
			'closest', 'matches', 'addEventListener', 'removeEventListener', 'dispatchEvent', 'Event', 'CustomEvent', 'KeyboardEvent',
			'add', 'remove', 'toggle', 'contains', 'replace', 'getAttribute', 'removeAttribute', 'hasAttribute', 'toggleAttribute',
			'setProperty', 'getPropertyValue', 'removeProperty', 'fetch', 'import', 'require', 'createElement', 'createElementNS',
			'getItem', 'setItem', 'removeItem', 'parse', 'stringify', 'RegExp', 'URL', 'URLSearchParams', 'Symbol', 'log', 'warn', 'error', 'info',
			'debug', 'trace', 'table', 'group', 'groupCollapsed', 'time', 'timeEnd', 'count', 'assert', 'getComputedStyle', 'matchMedia',
			'define', 'on', 'off', 'one', 'trigger', 'addClass', 'removeClass', 'toggleClass', 'hasClass', 'find', 'is', 'not', 'filter',
			'children', 'parents', 'siblings', 'next', 'prev', 'data', 'css', 'prop', 'removeData', '$', 'jQuery', 'postMessage', 'open',
			'send', 'setRequestHeader', 'getResponseHeader', 'Worker', 'importScripts', 'registerPaint', 'split', 'join', 'indexOf',
			'lastIndexOf', 'includes', 'startsWith', 'endsWith', 'padStart', 'padEnd', 'match', 'matchAll', 'search', 'replaceAll',
			'getContext', 'Date', 'toLocaleString', 'toLocaleDateString', 'toLocaleTimeString', 'NumberFormat', 'DateTimeFormat',
			'Intl', 'Function', 'eval', 'setTimeout', 'setInterval', 'requestAnimationFrame', 'go', 'track', 'gtag', 'dataLayer',
			'scrollTo', 'scrollIntoView', 'animate', 'to', 'from', 'fromTo', 'set', 'timeline', 'registerPlugin', 'create', 'utils',
		);

		/**
		 * Single words that are code even capitalised (keys, methods, headers).
		 */
		const CODE_WORDS = array(
			'Enter', 'Escape', 'Esc', 'Tab', 'Space', 'Spacebar', 'Backspace', 'Delete', 'Shift', 'Control', 'Alt', 'Meta', 'Home', 'End',
			'PageUp', 'PageDown', 'ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'Unidentified', 'Infinity', 'NaN', 'GET', 'POST',
			'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS', 'Authorization', 'Accept', 'Origin', 'Referer', 'Date', 'Object', 'Array',
			'String', 'Number', 'Boolean', 'Function', 'Promise', 'Map', 'Set', 'Error', 'TypeError', 'Symbol', 'Math', 'JSON',
			'Window', 'Document', 'Element', 'Node', 'Arial', 'Helvetica', 'Inter', 'Roboto',
		);

		/**
		 * Keywords after which `/` starts a regular expression.
		 */
		const REGEX_AFTER_WORDS = array( 'return', 'typeof', 'instanceof', 'in', 'of', 'new', 'delete', 'void', 'throw', 'case', 'do', 'else', 'yield', 'await' );

		/**
		 * Memo of apply(): md5 of code and translations => code.
		 *
		 * @var array<string,string>
		 */
		private static $memo = array();

		/* ------------------------------------------------------------------
		 * Lexer
		 * ------------------------------------------------------------------ */

		/**
		 * The tokens of a script: { t: str | tpl | regex | comment | ws | nl | ident | num | punct,
		 * s: start byte, e: end byte (exclusive), v: cooked value (str), q: quote (str),
		 * parts: static pieces (tpl, cooked), exprs: [ [ start, end ] ] of each `${}` (tpl) }.
		 *
		 * @param string $js Code.
		 * @return array[]|null Null when the code cannot be read (an unclosed string or template).
		 */
		public static function tokens( $js ) {
			$js  = (string) $js;
			$out = array();
			$end = self::lex( $js, 0, false, $out );
			return null === $end ? null : $out;
		}

		/**
		 * Lex from $i until the end, or (in a template expression) until its closing `}`.
		 *
		 * @param string $s       Code.
		 * @param int    $i       Start.
		 * @param bool   $in_expr Inside `${}`: stop at the `}` that closes it.
		 * @param array  $out     Tokens (appended).
		 * @return int|null Byte after the last token read (after the closing `}` in an expression), null on an error.
		 */
		private static function lex( $s, $i, $in_expr, array &$out ) {
			$n     = strlen( $s );
			$depth = 0;
			$prev  = null; // Last significant token.
			while ( $i < $n ) {
				$c = $s[ $i ];
				if ( "\n" === $c || "\r" === $c ) {
					$out[] = array( 't' => 'nl', 's' => $i, 'e' => $i + 1 );
					++$i;
					continue;
				}
				if ( ' ' === $c || "\t" === $c || "\f" === $c || "\v" === $c ) {
					$j = $i + 1;
					while ( $j < $n && false !== strpos( " \t\f\v", $s[ $j ] ) ) {
						++$j;
					}
					$out[] = array( 't' => 'ws', 's' => $i, 'e' => $j );
					$i     = $j;
					continue;
				}
				if ( '/' === $c && $i + 1 < $n && '/' === $s[ $i + 1 ] ) {
					$j     = strcspn( $s, "\r\n", $i );
					$out[] = array( 't' => 'comment', 's' => $i, 'e' => $i + $j, 'raw' => substr( $s, $i, $j ) );
					$i    += $j;
					continue;
				}
				if ( '/' === $c && $i + 1 < $n && '*' === $s[ $i + 1 ] ) {
					$j = strpos( $s, '*/', $i + 2 );
					$j = false === $j ? $n : $j + 2;
					$out[] = array( 't' => 'comment', 's' => $i, 'e' => $j, 'raw' => substr( $s, $i, $j - $i ) );
					$i     = $j;
					continue;
				}
				if ( '"' === $c || "'" === $c ) {
					$j = self::string_end( $s, $i, $c );
					if ( null === $j ) {
						return null;
					}
					$tok   = array( 't' => 'str', 's' => $i, 'e' => $j, 'q' => $c, 'v' => self::cook( substr( $s, $i + 1, $j - $i - 2 ) ) );
					$out[] = $tok;
					$prev  = $tok;
					$i     = $j;
					continue;
				}
				if ( '`' === $c ) {
					$tok = self::template( $s, $i );
					if ( null === $tok ) {
						return null;
					}
					$out[] = $tok;
					$prev  = $tok;
					$i     = $tok['e'];
					continue;
				}
				if ( '/' === $c && self::regex_allowed( $prev ) ) {
					$j = self::regex_end( $s, $i );
					if ( null !== $j ) {
						$tok   = array( 't' => 'regex', 's' => $i, 'e' => $j );
						$out[] = $tok;
						$prev  = $tok;
						$i     = $j;
						continue;
					}
				}
				if ( preg_match( '/\G[A-Za-z_$\x80-\xff][A-Za-z0-9_$\x80-\xff]*/', $s, $m, 0, $i ) ) {
					$tok   = array( 't' => 'ident', 's' => $i, 'e' => $i + strlen( $m[0] ), 'v' => $m[0] );
					$out[] = $tok;
					$prev  = $tok;
					$i     = $tok['e'];
					continue;
				}
				if ( preg_match( '/\G(?:0[xXbBoO][0-9a-fA-F_]+n?|\d[\d_]*(?:\.[\d_]*)?(?:[eE][+-]?\d+)?n?|\.\d[\d_]*(?:[eE][+-]?\d+)?)/', $s, $m, 0, $i ) ) {
					$tok   = array( 't' => 'num', 's' => $i, 'e' => $i + strlen( $m[0] ), 'v' => $m[0] );
					$out[] = $tok;
					$prev  = $tok;
					$i     = $tok['e'];
					continue;
				}
				if ( $in_expr && '}' === $c && 0 === $depth ) {
					return $i + 1;
				}
				if ( '{' === $c ) {
					++$depth;
				} elseif ( '}' === $c ) {
					--$depth;
				}
				preg_match( '/\G(?:>>>=|\.\.\.|===|!==|\*\*=|<<=|>>=|>>>|\?\?=|&&=|\|\|=|=>|==|!=|<=|>=|&&|\|\||\?\?|\?\.|\+\+|--|\+=|-=|\*=|\/=|%=|&=|\|=|\^=|\*\*|<<|>>|[\s\S])/', $s, $m, 0, $i );
				$tok   = array( 't' => 'punct', 's' => $i, 'e' => $i + strlen( $m[0] ), 'v' => $m[0] );
				$out[] = $tok;
				$prev  = $tok;
				$i     = $tok['e'];
			}
			return $in_expr ? null : $i;
		}

		/**
		 * End (exclusive) of a quoted string starting at $i.
		 *
		 * @param string $s Code.
		 * @param int    $i Opening quote.
		 * @param string $q Quote.
		 * @return int|null
		 */
		private static function string_end( $s, $i, $q ) {
			$n = strlen( $s );
			for ( $j = $i + 1; $j < $n; ++$j ) {
				$c = $s[ $j ];
				if ( '\\' === $c ) {
					++$j;
					continue;
				}
				if ( $c === $q ) {
					return $j + 1;
				}
				if ( "\n" === $c ) {
					return null; // A string never spans a line.
				}
			}
			return null;
		}

		/**
		 * A template literal at $i: { t: tpl, s, e, parts (cooked), raws, exprs: [ [ s, e ] ] }.
		 *
		 * @param string $s Code.
		 * @param int    $i Opening backtick.
		 * @return array|null
		 */
		private static function template( $s, $i ) {
			$n     = strlen( $s );
			$parts = array();
			$raws  = array();
			$exprs = array();
			$buf   = '';
			for ( $j = $i + 1; $j < $n; ++$j ) {
				$c = $s[ $j ];
				if ( '\\' === $c ) {
					$buf .= substr( $s, $j, 2 );
					++$j;
					continue;
				}
				if ( '`' === $c ) {
					$raws[]  = $buf;
					$parts[] = self::cook( $buf );
					return array(
						't'     => 'tpl',
						's'     => $i,
						'e'     => $j + 1,
						'parts' => $parts,
						'raws'  => $raws,
						'exprs' => $exprs,
					);
				}
				if ( '$' === $c && $j + 1 < $n && '{' === $s[ $j + 1 ] ) {
					$raws[]  = $buf;
					$parts[] = self::cook( $buf );
					$buf     = '';
					$inner   = array();
					$close   = self::lex( $s, $j + 2, true, $inner );
					if ( null === $close ) {
						return null;
					}
					$exprs[] = array( $j + 2, $close - 1 );
					$j       = $close - 1;
					continue;
				}
				$buf .= $c;
			}
			return null;
		}

		/**
		 * Whether a `/` after this token starts a regular expression.
		 *
		 * @param array|null $prev Last significant token.
		 * @return bool
		 */
		private static function regex_allowed( $prev ) {
			if ( null === $prev ) {
				return true;
			}
			if ( 'ident' === $prev['t'] ) {
				return in_array( $prev['v'], self::REGEX_AFTER_WORDS, true );
			}
			if ( 'punct' === $prev['t'] ) {
				return ! in_array( $prev['v'], array( ')', ']', '++', '--' ), true );
			}
			return false; // After a number, string, template or regex: division.
		}

		/**
		 * End (exclusive) of a regular expression literal at $i, flags included.
		 *
		 * @param string $s Code.
		 * @param int    $i The `/`.
		 * @return int|null
		 */
		private static function regex_end( $s, $i ) {
			$n     = strlen( $s );
			$class = false;
			for ( $j = $i + 1; $j < $n; ++$j ) {
				$c = $s[ $j ];
				if ( "\n" === $c || "\r" === $c ) {
					return null;
				}
				if ( '\\' === $c ) {
					++$j;
					continue;
				}
				if ( '[' === $c ) {
					$class = true;
				} elseif ( ']' === $c ) {
					$class = false;
				} elseif ( '/' === $c && ! $class ) {
					++$j;
					while ( $j < $n && ctype_alpha( $s[ $j ] ) ) {
						++$j;
					}
					return $j;
				}
			}
			return null;
		}

		/**
		 * The value of a string's source (escapes resolved).
		 *
		 * @param string $raw Characters between the quotes.
		 * @return string
		 */
		public static function cook( $raw ) {
			if ( false === strpos( (string) $raw, '\\' ) ) {
				return (string) $raw;
			}
			return (string) preg_replace_callback(
				'/\\\\(?:u\{([0-9a-fA-F]{1,6})\}|u([0-9a-fA-F]{4})|x([0-9a-fA-F]{2})|(\r\n|[\s\S]))/',
				static function ( $m ) {
					if ( isset( $m[1] ) && '' !== $m[1] ) {
						return self::chr( hexdec( $m[1] ) );
					}
					if ( isset( $m[2] ) && '' !== $m[2] ) {
						return self::chr( hexdec( $m[2] ) );
					}
					if ( isset( $m[3] ) && '' !== $m[3] ) {
						return self::chr( hexdec( $m[3] ) );
					}
					$map = array(
						'n' => "\n",
						't' => "\t",
						'r' => "\r",
						'b' => "\x08",
						'f' => "\f",
						'v' => "\v",
						'0' => "\0",
					);
					if ( "\n" === $m[4] || "\r\n" === $m[4] || "\r" === $m[4] ) {
						return ''; // A line continuation.
					}
					return isset( $map[ $m[4] ] ) ? $map[ $m[4] ] : $m[4];
				},
				(string) $raw
			);
		}

		/**
		 * UTF-8 of a code point (a lone surrogate gives U+FFFD).
		 *
		 * @param int $cp Code point.
		 * @return string
		 */
		private static function chr( $cp ) {
			$cp = (int) $cp;
			if ( $cp >= 0xD800 && $cp <= 0xDFFF ) {
				$cp = 0xFFFD;
			}
			return (string) mb_convert_encoding( pack( 'N', $cp ), 'UTF-8', 'UTF-32BE' );
		}

		/**
		 * A string literal for a value, in the given quote.
		 *
		 * @param string $value Value.
		 * @param string $q     Quote: ' or ".
		 * @return string
		 */
		public static function quote( $value, $q ) {
			$out = str_replace( array( '\\', $q, "\r", "\n", "\xE2\x80\xA8", "\xE2\x80\xA9" ), array( '\\\\', '\\' . $q, '\\r', '\\n', '\\u2028', '\\u2029' ), (string) $value );
			return $q . self::no_script_end( $out ) . $q;
		}

		/**
		 * The static piece of a template literal for a value.
		 *
		 * @param string $value Value.
		 * @return string
		 */
		private static function template_piece( $value ) {
			return self::no_script_end( str_replace( array( '\\', '`', '${' ), array( '\\\\', '\\`', '\\${' ), (string) $value ) );
		}

		/**
		 * `</script` can never close the script the code is printed in.
		 *
		 * @param string $code Code.
		 * @return string
		 */
		private static function no_script_end( $code ) {
			return (string) preg_replace( '#</(script)#i', '<\\/$1', (string) $code );
		}

		/* ------------------------------------------------------------------
		 * Which strings are texts
		 * ------------------------------------------------------------------ */

		/**
		 * The texts of a script, in order: { s, e (byte range in the code), kind: str | tpl | chain,
		 * q (quote of a str), frag (the text as an HTML fragment, values as `{{ jsN }}`),
		 * exprs (code of each value), html (the text holds tags), role: sink | prose | compare }.
		 *
		 * @param string $js Code.
		 * @return array[]
		 */
		public static function texts( $js ) {
			$js = (string) $js;
			if ( '' === trim( $js ) || strlen( $js ) > self::MAX_JS || false !== stripos( $js, 'uichemy-no-translate' ) ) {
				return array();
			}
			$tokens = self::tokens( $js );
			if ( null === $tokens ) {
				return array();
			}
			$sig = array(); // Significant tokens (no space, line or comment), with their index in $tokens.
			foreach ( $tokens as $x => $tok ) {
				if ( ! in_array( $tok['t'], array( 'ws', 'nl', 'comment' ), true ) ) {
					$tok['x'] = $x;
					$sig[]    = $tok;
				}
			}
			$calls = self::calls( $sig );
			$out   = array();
			$taken = array(); // Index in $sig => true, part of a chain already.
			$count = count( $sig );
			for ( $k = 0; $k < $count; ++$k ) {
				$tok = $sig[ $k ];
				if ( isset( $taken[ $k ] ) || ( 'str' !== $tok['t'] && 'tpl' !== $tok['t'] ) ) {
					continue;
				}
				$mark = self::mark_before( $tokens, $tok['x'] );
				if ( 'no' === $mark ) {
					continue;
				}
				$role = self::role( $sig, $k, $calls );
				if ( 'code' === $role && 'yes' !== $mark ) {
					continue;
				}
				if ( 'yes' === $mark && ( 'code' === $role || 'other' === $role ) ) {
					$role = 'sink';
				}
				$text = null;
				if ( 'sink' === $role ) {
					$text = self::chain( $js, $sig, $k, $taken );
				}
				if ( null === $text ) {
					$text = self::single( $js, $tok );
				}
				if ( null === $text ) {
					continue;
				}
				if ( 'other' === $role ) {
					if ( ! self::prose( $text ) ) {
						continue;
					}
					$role = 'prose';
				}
				$text['role'] = $role;
				$out[]        = $text;
			}
			return $out;
		}

		/**
		 * For each `(` / `[` of the code (index in $sig): { callee, dot (called as a method),
		 * object (name before the dot), args: [ first sig index of each argument ] }.
		 *
		 * @param array[] $sig Significant tokens.
		 * @return array<int,array>
		 */
		private static function calls( array $sig ) {
			$stack = array();
			$out   = array();
			foreach ( $sig as $k => $tok ) {
				if ( 'punct' !== $tok['t'] ) {
					continue;
				}
				if ( '(' === $tok['v'] || '[' === $tok['v'] || '{' === $tok['v'] ) {
					$callee = '';
					$dot    = false;
					$object = '';
					if ( '(' === $tok['v'] && $k > 0 ) {
						$before = $sig[ $k - 1 ];
						if ( 'ident' === $before['t'] ) {
							$callee = $before['v'];
							if ( $k > 1 && 'punct' === $sig[ $k - 2 ]['t'] && ( '.' === $sig[ $k - 2 ]['v'] || '?.' === $sig[ $k - 2 ]['v'] ) ) {
								$dot    = true;
								$object = $k > 2 && 'ident' === $sig[ $k - 3 ]['t'] ? $sig[ $k - 3 ]['v'] : '';
							} elseif ( $k > 1 && 'ident' === $sig[ $k - 2 ]['t'] && 'new' === $sig[ $k - 2 ]['v'] ) {
								$callee = $before['v'];
							}
						}
					}
					$out[ $k ] = array(
						'open'   => $tok['v'],
						'callee' => $callee,
						'dot'    => $dot,
						'object' => $object,
						'args'   => array( $k + 1 ),
					);
					$stack[]   = $k;
				} elseif ( ')' === $tok['v'] || ']' === $tok['v'] || '}' === $tok['v'] ) {
					array_pop( $stack );
				} elseif ( ',' === $tok['v'] && $stack ) {
					$top                   = end( $stack );
					$out[ $top ]['args'][] = $k + 1;
				}
			}
			return $out;
		}

		/**
		 * The innermost `(` (or `[`, `{`) holding significant token $k, and the argument it is in.
		 *
		 * @param array[] $sig   Significant tokens.
		 * @param int     $k     Index.
		 * @param array   $calls calls().
		 * @return array{0:int,1:int}|null [ open index, argument index ].
		 */
		private static function enclosing( array $sig, $k, array $calls ) {
			$depth = 0;
			for ( $j = $k - 1; $j >= 0; --$j ) {
				$tok = $sig[ $j ];
				if ( 'punct' !== $tok['t'] ) {
					continue;
				}
				if ( ')' === $tok['v'] || ']' === $tok['v'] || '}' === $tok['v'] ) {
					++$depth;
				} elseif ( '(' === $tok['v'] || '[' === $tok['v'] || '{' === $tok['v'] ) {
					if ( 0 === $depth ) {
						if ( ! isset( $calls[ $j ] ) ) {
							return null;
						}
						$arg = 0;
						foreach ( $calls[ $j ]['args'] as $a => $first ) {
							if ( $first <= $k ) {
								$arg = $a;
							}
						}
						return array( $j, $arg );
					}
					--$depth;
				}
			}
			return null;
		}

		/**
		 * What a string at $k is: sink (the page shows it), compare, code (never a text), or other.
		 *
		 * @param array[] $sig   Significant tokens.
		 * @param int     $k     Index of the string.
		 * @param array   $calls calls().
		 * @return string
		 */
		private static function role( array $sig, $k, array $calls ) {
			$prev  = $k > 0 ? $sig[ $k - 1 ] : null;
			$next  = isset( $sig[ $k + 1 ] ) ? $sig[ $k + 1 ] : null;
			$pv    = $prev && 'punct' === $prev['t'] ? $prev['v'] : '';
			$nv    = $next && 'punct' === $next['t'] ? $next['v'] : '';
			$where = self::enclosing( $sig, $k, $calls );
			// An object key: `{ 'Key': … }`, `, 'Key': …` inside braces.
			if ( ':' === $nv && ( '{' === $pv || ( ',' === $pv && $where && '{' === $calls[ $where[0] ]['open'] ) ) ) {
				return 'code';
			}
			// A computed member or key: `obj['name']`.
			if ( '[' === $pv && ']' === $nv && $k > 1 && in_array( $sig[ $k - 2 ]['t'], array( 'ident', 'str', 'tpl' ), true ) ) {
				return 'code';
			}
			if ( in_array( $pv, array( '===', '!==', '==', '!=' ), true ) || in_array( $nv, array( '===', '!==', '==', '!=' ), true )
				|| ( $prev && 'ident' === $prev['t'] && 'case' === $prev['v'] ) ) {
				return 'compare';
			}
			if ( $prev && 'ident' === $prev['t'] && in_array( $prev['v'], array( 'import', 'from', 'in', 'instanceof', 'typeof' ), true ) ) {
				return 'code';
			}
			if ( '=' === $pv || '+=' === $pv ) {
				if ( $k >= 2 && 'ident' === $sig[ $k - 2 ]['t'] && in_array( $sig[ $k - 2 ]['v'], self::SINK_PROPS, true )
					&& $k >= 3 && 'punct' === $sig[ $k - 3 ]['t'] && in_array( $sig[ $k - 3 ]['v'], array( '.', '?.' ), true ) ) {
					return 'sink';
				}
				if ( $k >= 2 && 'punct' === $sig[ $k - 2 ]['t'] && ']' === $sig[ $k - 2 ]['v'] ) {
					// `el['textContent'] = …`.
					$name = $k >= 3 && 'str' === $sig[ $k - 3 ]['t'] ? $sig[ $k - 3 ]['v'] : '';
					if ( in_array( $name, self::SINK_PROPS, true ) ) {
						return 'sink';
					}
				}
				return 'other';
			}
			if ( $where ) {
				$call = $calls[ $where[0] ];
				$arg  = $where[1];
				if ( '(' === $call['open'] && '' !== $call['callee'] ) {
					$name = $call['callee'];
					if ( in_array( $name, self::CODE_CALLS, true ) && ! ( 'replace' === $name && 1 === $arg && $call['dot'] && 'classList' !== $call['object'] ) ) {
						return 'code';
					}
					if ( 'setAttribute' === $name || 'attr' === $name ) {
						if ( 0 === $arg ) {
							return 'code';
						}
						$first = $sig[ $call['args'][0] ];
						return ( 1 === $arg && 'str' === $first['t'] && in_array( strtolower( $first['v'] ), self::VISIBLE_ATTRS, true ) ) ? 'sink' : 'code';
					}
					if ( array_key_exists( $name, self::SINK_CALLS ) ) {
						$which = self::SINK_CALLS[ $name ];
						if ( ( 'text' === $name || 'html' === $name ) && ! $call['dot'] ) {
							return 'other';
						}
						if ( in_array( $name, array( 'write', 'writeln' ), true ) && 'document' !== $call['object'] ) {
							return 'other';
						}
						if ( null === $which || in_array( $arg, $which, true ) ) {
							return 'sink';
						}
						return 'code';
					}
				}
			}
			return 'other';
		}

		/**
		 * A mark for the string at token $x: 'no' (`no-translate`), 'yes' (`translate`), or ''.
		 * The comment counts when it is right before the string, or earlier in the same statement
		 * or object entry (`// no-translate` on the line above `el.textContent = '…';`): the scan
		 * stops at `;`, `{`, `}`, `,` or another string, so a comment belongs to one place only.
		 *
		 * @param array[] $tokens All tokens.
		 * @param int     $x      Token index.
		 * @return string
		 */
		private static function mark_before( array $tokens, $x ) {
			for ( $j = $x - 1, $seen = 0; $j >= 0 && $seen < 60; --$j, ++$seen ) {
				$t = $tokens[ $j ]['t'];
				if ( 'comment' === $t ) {
					$note = strtolower( (string) substr( $tokens[ $j ]['raw'], 0, 200 ) );
					if ( false !== strpos( $note, 'no-translate' ) || false !== strpos( $note, 'notranslate' ) ) {
						return 'no';
					}
					if ( preg_match( '/\btranslate\b/', $note ) ) {
						return 'yes';
					}
					continue;
				}
				if ( 'str' === $t || 'tpl' === $t || ( 'punct' === $t && in_array( $tokens[ $j ]['v'], array( ';', '{', '}', ',' ), true ) ) ) {
					return '';
				}
			}
			return '';
		}

		/**
		 * One string or template literal as a text.
		 *
		 * @param string $js  Code.
		 * @param array  $tok Token.
		 * @return array|null
		 */
		private static function single( $js, array $tok ) {
			if ( 'str' === $tok['t'] ) {
				$pieces = array( $tok['v'] );
				$exprs  = array();
			} else {
				$pieces = $tok['parts'];
				$exprs  = array();
				foreach ( $tok['exprs'] as $range ) {
					$exprs[] = substr( $js, $range[0], $range[1] - $range[0] );
				}
			}
			return self::build( $tok['s'], $tok['e'], 'str' === $tok['t'] ? 'str' : 'tpl', 'str' === $tok['t'] ? $tok['q'] : '`', $pieces, $exprs );
		}

		/**
		 * A `'…' + value + '…'` chain from the string at $k (a sink), as one text; null when it is
		 * one string alone.
		 *
		 * @param string  $js    Code.
		 * @param array[] $sig   Significant tokens.
		 * @param int     $k     Index of the first string.
		 * @param array   $taken Indexes taken by a chain (filled).
		 * @return array|null
		 */
		private static function chain( $js, array $sig, $k, array &$taken ) {
			$count  = count( $sig );
			$pieces = array( '' );
			$exprs  = array();
			$add    = function ( array $tok ) use ( $js, &$pieces, &$exprs ) {
				if ( 'str' === $tok['t'] ) {
					$pieces[ count( $pieces ) - 1 ] .= $tok['v'];
					return;
				}
				foreach ( $tok['parts'] as $p => $piece ) {
					$pieces[ count( $pieces ) - 1 ] .= $piece;
					if ( isset( $tok['exprs'][ $p ] ) ) {
						$range    = $tok['exprs'][ $p ];
						$exprs[]  = substr( $js, $range[0], $range[1] - $range[0] );
						$pieces[] = '';
					}
				}
			};
			$add( $sig[ $k ] );
			$end   = $sig[ $k ]['e'];
			$j     = $k + 1;
			$parts = 0;
			while ( $j < $count && 'punct' === $sig[ $j ]['t'] && '+' === $sig[ $j ]['v'] ) {
				// One operand: up to the next `+`, or a token that ends the expression, at depth 0.
				$from  = $j + 1;
				$depth = 0;
				$x     = $from;
				for ( ; $x < $count; ++$x ) {
					$t = $sig[ $x ];
					if ( 'punct' === $t['t'] ) {
						if ( in_array( $t['v'], array( '(', '[', '{' ), true ) ) {
							++$depth;
						} elseif ( in_array( $t['v'], array( ')', ']', '}' ), true ) ) {
							if ( 0 === $depth ) {
								break;
							}
							--$depth;
						} elseif ( 0 === $depth && in_array( $t['v'], array( '+', '-', '?', ':', ',', ';', '||', '&&', '??', '===', '!==', '==', '!=', '<', '>', '<=', '>=', '=', '=>', '+=' ), true ) ) {
							break;
						}
					} elseif ( 0 === $depth && $x > $from && in_array( $sig[ $x - 1 ]['t'], array( 'ident', 'num', 'str', 'tpl', 'regex' ), true ) && ! ( 'punct' === $t['t'] ) ) {
						break; // Two operands in a row: a new statement (no semicolon).
					} elseif ( 0 === $depth && $x > $from && 'punct' === $sig[ $x - 1 ]['t'] && in_array( $sig[ $x - 1 ]['v'], array( ')', ']' ), true ) && 'ident' === $t['t'] ) {
						break;
					}
				}
				if ( $x === $from ) {
					break;
				}
				if ( $x === $from + 1 && ( 'str' === $sig[ $from ]['t'] || 'tpl' === $sig[ $from ]['t'] ) ) {
					$add( $sig[ $from ] );
					$taken[ $from ] = true;
				} else {
					$exprs[]  = substr( $js, $sig[ $from ]['s'], $sig[ $x - 1 ]['e'] - $sig[ $from ]['s'] );
					$pieces[] = '';
				}
				$end = $sig[ $x - 1 ]['e'];
				++$parts;
				$j = $x;
			}
			if ( 0 === $parts ) {
				return null;
			}
			return self::build( $sig[ $k ]['s'], $end, 'chain', '`', $pieces, $exprs );
		}

		/**
		 * A text from its static pieces (cooked) and the code of its values.
		 *
		 * @param int      $s      Start byte.
		 * @param int      $e      End byte.
		 * @param string   $kind   str | tpl | chain.
		 * @param string   $q      Quote.
		 * @param string[] $pieces Static pieces (count = values + 1).
		 * @param string[] $exprs  Values' code.
		 * @return array|null
		 */
		private static function build( $s, $e, $kind, $q, array $pieces, array $exprs ) {
			$joined = implode( '', $pieces );
			if ( strlen( $joined ) > self::MAX_TEXT || ! preg_match( '/\p{L}/u', $joined ) || false !== strpos( $joined, '{{' ) || false !== strpos( $joined, '{%' ) ) {
				return null;
			}
			$html = (bool) preg_match( '#<(?:[a-z][a-z0-9-]*|/[a-z][a-z0-9-]*|!--)[\s>/]#i', $joined . ' ' );
			$frag = '';
			foreach ( $pieces as $p => $piece ) {
				$frag .= $html ? $piece : nl2br( htmlspecialchars( $piece, ENT_NOQUOTES, 'UTF-8' ), false );
				if ( $p < count( $pieces ) - 1 ) {
					$frag .= '{{ js' . $p . ' }}';
				}
			}
			return array(
				's'     => (int) $s,
				'e'     => (int) $e,
				'kind'  => $kind,
				'q'     => $q,
				'frag'  => $frag,
				'exprs' => $exprs,
				'html'  => $html,
			);
		}

		/**
		 * Whether a text that is not shown by a sink reads as words, not code.
		 *
		 * @param array $text texts() entry.
		 * @return bool
		 */
		private static function prose( array $text ) {
			$plain = trim( (string) preg_replace( '/\{\{ js\d+ \}\}/', ' ', $text['html'] ? wp_strip_all_tags( $text['frag'] ) : html_entity_decode( wp_strip_all_tags( $text['frag'] ), ENT_QUOTES, 'UTF-8' ) ) );
			if ( '' === $plain || ! preg_match( '/\p{L}/u', $plain ) ) {
				return false;
			}
			if ( $text['html'] ) {
				return '' !== trim( wp_strip_all_tags( $text['frag'] ) ); // Markup with words in it.
			}
			// Addresses, paths, selectors, CSS, code.
			if ( preg_match( '#^(?:[a-z][a-z0-9+.-]*:(?://|[^\s]*$)|/|\./|\.\./|\#|\.[a-z_-]|\[|@|data:|mailto:|tel:)#i', $plain )
				|| preg_match( '/(?:var\(--|rgba?\(|hsla?\(|calc\(|translate[XYZ3d]*\(|cubic-bezier\(|\bpx\b|;\s*$|^\s*[a-z-]+\s*:\s*[^ ]+;)/i', $plain )
				|| preg_match( '/[{}=;|&$`\\\\]|=>|\(\)/', $plain ) ) {
				return false;
			}
			$non_ascii = (bool) preg_match( '/[^\x00-\x7F]/', $plain ) && (bool) preg_match( '/[\x{00C0}-\x{1FFF}\x{2C00}-\x{D7FF}]/u', $plain );
			if ( ! preg_match( '/\s/u', $plain ) ) {
				// One word.
				if ( in_array( $plain, self::CODE_WORDS, true ) ) {
					return false;
				}
				if ( preg_match( '/^\p{Lu}\p{Ll}+[.!?…:]*$/u', $plain ) || preg_match( '/^\p{L}+[.!?…]$/u', $plain ) ) {
					return true; // "Close", "Loading…", "Done!".
				}
				return $non_ascii && ! preg_match( '/[_.\-\/\d]/', $plain ) && preg_match( '/^\p{L}+$/u', $plain ) && ! preg_match( '/^[A-Za-z]+$/', $plain );
			}
			// Words: not a class list, a selector, a CSS value or an easing.
			$words = preg_split( '/\s+/u', $plain );
			$code  = 0;
			$real  = 0;
			foreach ( $words as $word ) {
				if ( preg_match( '/^(?:[a-z0-9]+(?:[-_][a-z0-9]+)+|[\d.]+(?:px|em|rem|%|s|ms|deg|vh|vw|fr)?|[a-z]+\d+[a-z\d.]*|[>+~*]|[.#][\w-]+|[a-z]+\.[a-z]+|solid|dashed|dotted|none|auto|inherit|initial|ease|linear|ease-in|ease-out|forwards|backwards|both|infinite|alternate|normal|bold|italic|block|flex|grid|absolute|relative|fixed|sticky|hidden|visible|center|left|right|top|bottom|transparent|important)$/', $word ) ) {
					++$code;
				} elseif ( preg_match( '/\p{L}{2,}|^\p{L}$/u', $word ) ) {
					++$real;
				}
			}
			if ( $code > 0 && $code >= $real ) {
				return false;
			}
			return $real >= 1 && ( $real >= 2 || preg_match( '/[.!?…:]\s*$/u', $plain ) || preg_match( '/\p{Lu}/u', $plain ) || $non_ascii );
		}

		/* ------------------------------------------------------------------
		 * Units and translation
		 * ------------------------------------------------------------------ */

		/**
		 * Units of a script's texts: key => value, as Uich_L10n_Section_Units reads them (so the
		 * same words share a key with the page's HTML). Strings only compared are not units.
		 *
		 * @param string $js Code.
		 * @return array<string,string>
		 */
		public static function units( $js ) {
			$out = array();
			if ( ! class_exists( 'Uich_L10n_Section_Units' ) ) {
				return $out;
			}
			foreach ( self::texts( $js ) as $text ) {
				if ( 'compare' === $text['role'] ) {
					continue;
				}
				foreach ( Uich_L10n_Section_Units::units( '', '<div>' . $text['frag'] . '</div>' ) as $key => $value ) {
					if ( ! isset( $out[ $key ] ) ) {
						$out[ $key ] = $value;
					}
				}
			}
			return $out;
		}

		/**
		 * Units of the scripts inside markup (`<script>` without a src, or a JavaScript type).
		 *
		 * @param string $html Markup.
		 * @return array<string,string>
		 */
		public static function units_in_html( $html ) {
			$out = array();
			foreach ( self::inline_scripts( $html ) as $one ) {
				$out += self::units( $one[2] );
			}
			return $out;
		}

		/**
		 * The inline scripts of markup: [ [ body start, body end, body ] ].
		 *
		 * @param string $html Markup.
		 * @return array[]
		 */
		private static function inline_scripts( $html ) {
			$out = array();
			if ( false === stripos( (string) $html, '<script' ) ) {
				return $out;
			}
			if ( ! preg_match_all( '#<script\b([^>]*)>(.*?)</script\s*>#is', (string) $html, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
				return $out;
			}
			foreach ( $m as $one ) {
				$attrs = (string) $one[1][0];
				if ( preg_match( '/\bsrc\s*=/i', $attrs ) ) {
					continue;
				}
				if ( preg_match( '/\btype\s*=\s*["\']?([^"\'\s>]+)/i', $attrs, $type ) && ! preg_match( '#^(?:text/javascript|application/javascript|module|text/babel)$#i', $type[1] ) ) {
					continue; // JSON, templates, ld+json: not code that runs.
				}
				$out[] = array( (int) $one[2][1], (int) $one[2][1] + strlen( $one[2][0] ), (string) $one[2][0] );
			}
			return $out;
		}

		/**
		 * Markup with its inline scripts translated (apply()).
		 *
		 * @param string $html   Markup.
		 * @param array  $values Unit key => value of the language.
		 * @return string
		 */
		public static function apply_in_html( $html, array $values ) {
			$html = (string) $html;
			foreach ( array_reverse( self::inline_scripts( $html ) ) as $one ) {
				$js = self::apply( $one[2], $values );
				if ( $js !== $one[2] ) {
					$html = substr( $html, 0, $one[0] ) . $js . substr( $html, $one[1] );
				}
			}
			return $html;
		}

		/**
		 * The code with each text in the language of $values (key => value; a text without a
		 * value stays as it is). Byte-identical when nothing is translated.
		 *
		 * @param string $js     Code.
		 * @param array  $values Unit key => value.
		 * @return string
		 */
		public static function apply( $js, array $values ) {
			$js = (string) $js;
			if ( '' === trim( $js ) || ! $values || ! class_exists( 'Uich_L10n_Section_Units' ) ) {
				return $js;
			}
			$t = array();
			foreach ( $values as $key => $value ) {
				if ( 0 === strpos( (string) $key, 't:' ) && false === strpos( (string) $key, '@' ) ) {
					$t[ (string) $key ] = (string) $value;
				}
			}
			if ( ! $t ) {
				return $js;
			}
			$memo = md5( $js ) . md5( (string) wp_json_encode( $t ) );
			if ( isset( self::$memo[ $memo ] ) ) {
				return self::$memo[ $memo ];
			}
			$texts = self::texts( $js );
			$out   = $js;
			foreach ( array_reverse( $texts ) as $text ) {
				$code = self::translate( $text, $t );
				if ( null !== $code ) {
					$out = substr( $out, 0, $text['s'] ) . $code . substr( $out, $text['e'] );
				}
			}
			if ( count( self::$memo ) > 200 ) {
				self::$memo = array();
			}
			self::$memo[ $memo ] = $out;
			return $out;
		}

		/**
		 * The code of one text in the language, or null when it has no translation (or the
		 * translation lost one of its values).
		 *
		 * @param array $text   texts() entry.
		 * @param array $values `t:` key => value.
		 * @return string|null
		 */
		private static function translate( array $text, array $values ) {
			$wrapped = '<div>' . $text['frag'] . '</div>';
			$done    = Uich_L10n_Section_Units::apply( $wrapped, $values );
			if ( $done === $wrapped || 0 !== strpos( $done, '<div>' ) || '</div>' !== substr( $done, -6 ) ) {
				return null;
			}
			$frag = substr( $done, 5, -6 );
			// Back to pieces and values: every `{{ jsN }}` exactly once.
			$seen = preg_match_all( '/\{\{ js(\d+) \}\}/', $frag, $m ) ? array_map( 'intval', $m[1] ) : array();
			sort( $seen );
			if ( ( $text['exprs'] ? range( 0, count( $text['exprs'] ) - 1 ) : array() ) !== $seen ) {
				return null;
			}
			$split  = preg_split( '/\{\{ js(\d+) \}\}/', $frag, -1, PREG_SPLIT_DELIM_CAPTURE );
			$pieces = array();
			$order  = array();
			foreach ( $split as $i => $part ) {
				if ( 1 === $i % 2 ) {
					$order[] = (int) $part;
				} elseif ( $text['html'] ) {
					$pieces[] = (string) $part;
				} else {
					// Plain text: a line break as it was, no tag, no entity, spaces kept.
					$part     = (string) preg_replace( '#<br\s*/?>[ \t]*\n?[ \t]?#i', "\n", (string) $part );
					$pieces[] = html_entity_decode( strip_tags( $part ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				}
			}
			if ( 'str' === $text['kind'] && 1 !== count( $pieces ) ) {
				return null;
			}
			// A plain-text source never had a tag, and the script may hand the
			// string to innerHTML. Decoding entities would turn a translation's
			// escaped `&lt;img …&gt;` into live markup there, so a translation that
			// decodes to a tag keeps the source text instead. "a < b" still goes.
			if ( ! $text['html'] && preg_match( '#<[a-z/!?]#i', implode( '', $pieces ) ) ) {
				return null;
			}
			if ( '' === trim( implode( '', $pieces ) ) && ! $order ) {
				return null; // Nothing left to show (a translation that was all markup): the source stays.
			}
			if ( 'str' === $text['kind'] ) {
				return self::quote( $pieces[0], $text['q'] );
			}
			$code = '`';
			foreach ( $pieces as $i => $piece ) {
				$code .= self::template_piece( $piece );
				if ( isset( $order[ $i ] ) ) {
					$code .= '${' . $text['exprs'][ $order[ $i ] ] . '}';
				}
			}
			return $code . '`';
		}

		/**
		 * Test seam.
		 *
		 * @return void
		 */
		public static function reset() {
			self::$memo = array();
		}
	}
}
