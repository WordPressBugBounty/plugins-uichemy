<?php
/**
 * Translation keys for Composer sections: the key guard.
 *
 * Every piece of translatable text in a section's `raw_html` carries a short,
 * stable `data-uich-t` key. A translation is addressed by the section uid plus
 * that key (`sec:{uid}:{key}`, `sec:{uid}:{key}@alt`), never by the text's
 * position, so the key has to survive every kind of edit: the editor, MCP
 * patches, AI rewrites, Layers duplicates.
 *
 * This class is the guard that runs on save. It is pure: HTML in, HTML and a
 * report out. It reads no option, touches no database, builder or hook, so the
 * builder drivers, the editor save hooks and later the native builder Store can
 * all call it the same way. Nothing loads it yet; see guard() for the contract.
 *
 * Per section and per save (N = incoming HTML, O = the HTML stored before it):
 *   1. Every valid key already in N stays on its element. A key is never moved.
 *   2. A key used by more than one unit: the unit whose fingerprint matches the
 *      one stored for that key in O keeps it. With no unique match, the first in
 *      document order keeps it and the choice is reported as ambiguous. The
 *      others are re-keyed, and the old key is reported as their origin.
 *   3. A unit without a usable key first gets back a key that O had and N lost,
 *      but only on an exact fingerprint match inside the same section.
 *   4. Anything left gets a key derived from (uid, fingerprint, occurrence), so
 *      an editor that re-sends the same keyless HTML gets the same key again.
 *
 * Key validation rule (the documented contract for "invalid"): a valid key
 * matches /^[A-Za-z0-9_-]{1,32}$/D (D: no trailing newline either). An empty or
 * valueless attribute, or one with any other character, or longer than 32, is
 * invalid. Keys are compared case-insensitively. Minted keys are lowercase
 * [a-z0-9]: a letter for the tag plus 4 characters (5, then 6, only after
 * repeated collisions).
 *
 * Fingerprints cover the unit's own text, the names of its inline tags, and its
 * translatable attribute values. class, style, wrappers and every other
 * attribute are ignored, so a design edit never looks like a text edit.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Keys' ) ) {

	/**
	 * Mints, keeps and re-attaches `data-uich-t` keys in one section's HTML.
	 */
	class Uich_L10n_Keys {

		/**
		 * The key attribute.
		 */
		const ATTR = 'data-uich-t';

		/**
		 * Bumped whenever the fingerprint input changes, so a stored hash from an
		 * older version is recognised as "recompute", never as "text changed".
		 */
		const FP_VERSION = 1;

		/**
		 * What counts as a valid key. See the class docblock.
		 */
		const KEY_PATTERN = '/^[A-Za-z0-9_-]{1,32}$/D';

		/**
		 * Queued attribute writes are applied every this many keys. The Tag
		 * Processor re-scans its whole update queue on every tag it passes, so an
		 * unflushed queue makes a large first-time mint quadratic.
		 */
		const FLUSH_EVERY = 16;

		/**
		 * Elements that own all the text beneath them (through inline tags only).
		 */
		const TEXT_BLOCKS = array(
			'H1'         => true,
			'H2'         => true,
			'H3'         => true,
			'H4'         => true,
			'H5'         => true,
			'H6'         => true,
			'P'          => true,
			'LI'         => true,
			'DT'         => true,
			'DD'         => true,
			'TD'         => true,
			'TH'         => true,
			'CAPTION'    => true,
			'FIGCAPTION' => true,
			'BLOCKQUOTE' => true,
			'LABEL'      => true,
			'LEGEND'     => true,
			'SUMMARY'    => true,
			'OPTION'     => true,
			'BUTTON'     => true,
		);

		/**
		 * Phrasing elements: their text belongs to the unit around them.
		 */
		const INLINE = array(
			'A'      => true,
			'ABBR'   => true,
			'B'      => true,
			'BDI'    => true,
			'BDO'    => true,
			'CITE'   => true,
			'CODE'   => true,
			'DATA'   => true,
			'DEL'    => true,
			'DFN'    => true,
			'EM'     => true,
			'FONT'   => true,
			'I'      => true,
			'INS'    => true,
			'KBD'    => true,
			'MARK'   => true,
			'Q'      => true,
			'S'      => true,
			'SAMP'   => true,
			'SMALL'  => true,
			'SPAN'   => true,
			'STRONG' => true,
			'SUB'    => true,
			'SUP'    => true,
			'TIME'   => true,
			'U'      => true,
			'VAR'    => true,
		);

		/**
		 * Subtrees that are never keyed and whose text is not translatable here.
		 * Every `<uichemy-*>` custom element is skipped as well.
		 */
		const SKIP_SUBTREE = array(
			'SVG'      => true,
			'MATH'     => true,
			'TEMPLATE' => true,
			'NOSCRIPT' => true,
			'OBJECT'   => true,
			'PRE'      => true,
		);

		/**
		 * Elements the Tag Processor returns as one token, contents included, so
		 * they never get a closer and never hold child tags.
		 */
		const ATOMIC = array(
			'SCRIPT'   => true,
			'STYLE'    => true,
			'TEXTAREA' => true,
			'TITLE'    => true,
			'IFRAME'   => true,
			'NOEMBED'  => true,
			'NOFRAMES' => true,
			'XMP'      => true,
		);

		/**
		 * Void elements: never opened on the stack.
		 */
		const VOID = array(
			'AREA'   => true,
			'BASE'   => true,
			'BR'     => true,
			'COL'    => true,
			'EMBED'  => true,
			'HR'     => true,
			'IMG'    => true,
			'INPUT'  => true,
			'KEYGEN' => true,
			'LINK'   => true,
			'META'   => true,
			'PARAM'  => true,
			'SOURCE' => true,
			'TRACK'  => true,
			'WBR'    => true,
		);

		/**
		 * Translatable attributes, in fingerprint order. `value` is added for
		 * input[type=submit|button|reset] only (see INPUT_VALUE_TYPES).
		 */
		const ATTRIBUTES = array( 'alt', 'title', 'aria-label', 'placeholder' );

		/**
		 * Input types whose `value` is visible button text.
		 */
		const INPUT_VALUE_TYPES = array(
			'submit' => true,
			'button' => true,
			'reset'  => true,
		);

		/**
		 * Opening one of these closes an open <p> (HTML "close a p element").
		 */
		const CLOSES_P = array(
			'ADDRESS'    => true,
			'ARTICLE'    => true,
			'ASIDE'      => true,
			'BLOCKQUOTE' => true,
			'DD'         => true,
			'DETAILS'    => true,
			'DIALOG'     => true,
			'DIV'        => true,
			'DL'         => true,
			'DT'         => true,
			'FIELDSET'   => true,
			'FIGCAPTION' => true,
			'FIGURE'     => true,
			'FOOTER'     => true,
			'FORM'       => true,
			'H1'         => true,
			'H2'         => true,
			'H3'         => true,
			'H4'         => true,
			'H5'         => true,
			'H6'         => true,
			'HEADER'     => true,
			'HGROUP'     => true,
			'HR'         => true,
			'LI'         => true,
			'MAIN'       => true,
			'MENU'       => true,
			'NAV'        => true,
			'OL'         => true,
			'P'          => true,
			'PRE'        => true,
			'SECTION'    => true,
			'TABLE'      => true,
			'UL'         => true,
		);

		/**
		 * Elements a <p> cannot be closed across ("button scope").
		 */
		const BUTTON_SCOPE = array(
			'APPLET'   => true,
			'BUTTON'   => true,
			'CAPTION'  => true,
			'MARQUEE'  => true,
			'OBJECT'   => true,
			'TABLE'    => true,
			'TD'       => true,
			'TEMPLATE' => true,
			'TH'       => true,
		);

		/**
		 * Start tags that close an open element of the same family, and where
		 * that search stops: opener => array( closes, boundaries ). For list items
		 * the boundaries are HTML's "special" elements other than address, div
		 * and p, so an item nested in a <section> does not close the outer one.
		 */
		const IMPLIED_END = array(
			'LI'       => array(
				array( 'LI' => true ),
				array(
					'UL'         => true,
					'OL'         => true,
					'MENU'       => true,
					'ARTICLE'    => true,
					'ASIDE'      => true,
					'BLOCKQUOTE' => true,
					'BUTTON'     => true,
					'DETAILS'    => true,
					'FIELDSET'   => true,
					'FIGURE'     => true,
					'FOOTER'     => true,
					'FORM'       => true,
					'H1'         => true,
					'H2'         => true,
					'H3'         => true,
					'H4'         => true,
					'H5'         => true,
					'H6'         => true,
					'HEADER'     => true,
					'MAIN'       => true,
					'NAV'        => true,
					'SECTION'    => true,
					'TABLE'      => true,
					'TD'         => true,
					'TEMPLATE'   => true,
					'TH'         => true,
				),
			),
			'DT'       => array(
				array(
					'DT' => true,
					'DD' => true,
				),
				array(
					'DL'         => true,
					'ARTICLE'    => true,
					'ASIDE'      => true,
					'BLOCKQUOTE' => true,
					'BUTTON'     => true,
					'DETAILS'    => true,
					'FIELDSET'   => true,
					'FIGURE'     => true,
					'FOOTER'     => true,
					'FORM'       => true,
					'H1'         => true,
					'H2'         => true,
					'H3'         => true,
					'H4'         => true,
					'H5'         => true,
					'H6'         => true,
					'HEADER'     => true,
					'MAIN'       => true,
					'NAV'        => true,
					'SECTION'    => true,
					'TABLE'      => true,
					'TD'         => true,
					'TEMPLATE'   => true,
					'TH'         => true,
				),
			),
			'DD'       => array(
				array(
					'DT' => true,
					'DD' => true,
				),
				array(
					'DL'         => true,
					'ARTICLE'    => true,
					'ASIDE'      => true,
					'BLOCKQUOTE' => true,
					'BUTTON'     => true,
					'DETAILS'    => true,
					'FIELDSET'   => true,
					'FIGURE'     => true,
					'FOOTER'     => true,
					'FORM'       => true,
					'H1'         => true,
					'H2'         => true,
					'H3'         => true,
					'H4'         => true,
					'H5'         => true,
					'H6'         => true,
					'HEADER'     => true,
					'MAIN'       => true,
					'NAV'        => true,
					'SECTION'    => true,
					'TABLE'      => true,
					'TD'         => true,
					'TEMPLATE'   => true,
					'TH'         => true,
				),
			),
			'TR'       => array(
				array( 'TR' => true ),
				array(
					'TABLE'    => true,
					'TBODY'    => true,
					'THEAD'    => true,
					'TFOOT'    => true,
					'TEMPLATE' => true,
				),
			),
			'TD'       => array(
				array(
					'TD' => true,
					'TH' => true,
				),
				array(
					'TR'       => true,
					'TABLE'    => true,
					'TEMPLATE' => true,
				),
			),
			'TH'       => array(
				array(
					'TD' => true,
					'TH' => true,
				),
				array(
					'TR'       => true,
					'TABLE'    => true,
					'TEMPLATE' => true,
				),
			),
			'TBODY'    => array(
				array(
					'TBODY' => true,
					'THEAD' => true,
					'TFOOT' => true,
				),
				array(
					'TABLE'    => true,
					'TEMPLATE' => true,
				),
			),
			'THEAD'    => array(
				array(
					'TBODY' => true,
					'THEAD' => true,
					'TFOOT' => true,
				),
				array(
					'TABLE'    => true,
					'TEMPLATE' => true,
				),
			),
			'TFOOT'    => array(
				array(
					'TBODY' => true,
					'THEAD' => true,
					'TFOOT' => true,
				),
				array(
					'TABLE'    => true,
					'TEMPLATE' => true,
				),
			),
			'OPTION'   => array(
				array( 'OPTION' => true ),
				array(
					'SELECT'   => true,
					'DATALIST' => true,
					'OPTGROUP' => true,
				),
			),
			'OPTGROUP' => array(
				array(
					'OPTION'   => true,
					'OPTGROUP' => true,
				),
				array(
					'SELECT'   => true,
					'DATALIST' => true,
				),
			),
		);

		/**
		 * Elements that never hold visible text (their title attribute is not
		 * content either). A key found on one is reported, never used.
		 */
		const NON_CONTENT = array(
			'BASE'   => true,
			'LINK'   => true,
			'META'   => true,
			'SCRIPT' => true,
			'STYLE'  => true,
			'TITLE'  => true,
		);

		/**
		 * Structural containers: text never belongs to them directly (a browser
		 * moves stray text out of a table, and list text lives in its items).
		 */
		const STRUCTURE = array(
			'COLGROUP' => true,
			'DATALIST' => true,
			'DL'       => true,
			'MENU'     => true,
			'OL'       => true,
			'OPTGROUP' => true,
			'SELECT'   => true,
			'TABLE'    => true,
			'TBODY'    => true,
			'TFOOT'    => true,
			'THEAD'    => true,
			'TR'       => true,
			'UL'       => true,
		);

		/**
		 * HTML integration points inside SVG / MathML: HTML tags inside them do
		 * not end the foreign content. (SVG <title> is not listed: the Tag
		 * Processor reads it as one token, so it never has a closer.)
		 */
		const FOREIGN_HTML = array(
			'ANNOTATION-XML' => true,
			'DESC'           => true,
			'FOREIGNOBJECT'  => true,
			'MI'             => true,
			'MN'             => true,
			'MO'             => true,
			'MS'             => true,
			'MTEXT'          => true,
		);

		/**
		 * HTML start tags that end SVG / MathML content in a browser (HTML "in
		 * foreign content" rules), so an unclosed <svg> cannot hide what follows.
		 */
		const FOREIGN_BREAKOUT = array(
			'B'          => true,
			'BIG'        => true,
			'BLOCKQUOTE' => true,
			'BODY'       => true,
			'BR'         => true,
			'CENTER'     => true,
			'CODE'       => true,
			'DD'         => true,
			'DIV'        => true,
			'DL'         => true,
			'DT'         => true,
			'EM'         => true,
			'EMBED'      => true,
			'H1'         => true,
			'H2'         => true,
			'H3'         => true,
			'H4'         => true,
			'H5'         => true,
			'H6'         => true,
			'HEAD'       => true,
			'HR'         => true,
			'I'          => true,
			'IMG'        => true,
			'LI'         => true,
			'LISTING'    => true,
			'MENU'       => true,
			'META'       => true,
			'NOBR'       => true,
			'OL'         => true,
			'P'          => true,
			'PRE'        => true,
			'RUBY'       => true,
			'S'          => true,
			'SMALL'      => true,
			'SPAN'       => true,
			'STRIKE'     => true,
			'STRONG'     => true,
			'SUB'        => true,
			'SUP'        => true,
			'TABLE'      => true,
			'TT'         => true,
			'U'          => true,
			'UL'         => true,
			'VAR'        => true,
		);

		/**
		 * Elements whose end tag HTML lets authors leave out. One left open inside
		 * a skipped subtree is normal markup, not a sign of broken nesting.
		 */
		const OPTIONAL_END = array(
			'CAPTION'  => true,
			'COLGROUP' => true,
			'DD'       => true,
			'DT'       => true,
			'LI'       => true,
			'OPTGROUP' => true,
			'OPTION'   => true,
			'P'        => true,
			'RB'       => true,
			'RP'       => true,
			'RT'       => true,
			'RTC'      => true,
			'TBODY'    => true,
			'TD'       => true,
			'TFOOT'    => true,
			'TH'       => true,
			'THEAD'    => true,
			'TR'       => true,
		);

		/**
		 * Inside a skipped subtree: opening the key tag ends an open sibling of
		 * one of these tags (a simplified implied-end rule, enough to tell
		 * balanced markup from unbalanced).
		 */
		const SIBLING_ENDS = array(
			'DD'     => array(
				'DD' => true,
				'DT' => true,
			),
			'DT'     => array(
				'DD' => true,
				'DT' => true,
			),
			'LI'     => array( 'LI' => true ),
			'OPTION' => array( 'OPTION' => true ),
			'P'      => array( 'P' => true ),
			'TD'     => array(
				'TD' => true,
				'TH' => true,
			),
			'TH'     => array(
				'TD' => true,
				'TH' => true,
			),
			'TR'     => array(
				'TD' => true,
				'TH' => true,
				'TR' => true,
			),
		);

		/**
		 * Headings: opening one while another is the current element closes it.
		 */
		const HEADINGS = array(
			'H1' => true,
			'H2' => true,
			'H3' => true,
			'H4' => true,
			'H5' => true,
			'H6' => true,
		);

		/**
		 * Element kinds in the parse table.
		 */
		const KIND_TEXT_BLOCK = 1;
		const KIND_INLINE     = 2;
		const KIND_GENERIC    = 3;
		const KIND_STRUCTURE  = 4;

		/*
		 * Parse state for one analyze() run. Parallel arrays keyed by element
		 * index (only elements outside skipped subtrees get an index).
		 */

		/**
		 * Upper-case tag name per element.
		 *
		 * @var string[]
		 */
		private $tag = array();

		/**
		 * Parent element index, -1 at the top level.
		 *
		 * @var int[]
		 */
		private $parent = array();

		/**
		 * KIND_* per element.
		 *
		 * @var int[]
		 */
		private $kind = array();

		/**
		 * Opening-tag ordinal per element (counts every opener in the document).
		 *
		 * @var int[]
		 */
		private $ord = array();

		/**
		 * Translatable attribute values per element: name => normalised value.
		 *
		 * @var array[]
		 */
		private $attrs = array();

		/**
		 * Elements with translatable text directly inside them.
		 *
		 * @var bool[]
		 */
		private $direct_text = array();

		/**
		 * Text and inline-tag events in document order:
		 * array( 'x', parent, text, translatable ) or array( 'm', element, marker ).
		 *
		 * @var array[]
		 */
		private $events = array();

		/**
		 * Every element carrying the key attribute, skipped subtrees included.
		 *
		 * @var array[]
		 */
		private $keyed = array();

		/**
		 * Parse warnings by code.
		 *
		 * @var int[]
		 */
		private $warnings = array();

		/**
		 * How many elements of each tag are open, so the implied-end search
		 * only walks the stack when something it could close is open.
		 *
		 * @var int[]
		 */
		private $open = array();

		/**
		 * The `resolve()` results by parent index.
		 *
		 * @var int[]
		 */
		private $owner_cache = array();

		/**
		 * Guard one section's HTML.
		 *
		 * Returns the HTML with keys added or repaired, byte-identical when no key
		 * had to change, and a report of what happened. A section is never
		 * restructured: the only edit is adding, or replacing an invalid or
		 * duplicated, `data-uich-t` attribute value on an element.
		 *
		 * Report status: `guarded`; `partial` when an unclosed skipped element (say
		 * a `<pre>` never closed) hid the rest of the section, which then got no
		 * keys; `skipped` (empty or truncated HTML) with the HTML returned as is.
		 *
		 * @param string      $html        Incoming section HTML (N).
		 * @param string|null $previous    The section HTML stored before this save (O), or null / '' for a new section.
		 * @param string      $section_uid The section uid; part of the minted-key seed.
		 * @param string[]    $reserved    Keys a new key must never take, e.g. every key that still has
		 *                                 stored translations for this section. Not used for re-attaching.
		 * @return array { html: string, report: array }
		 */
		public static function guard( $html, $previous = null, $section_uid = '', array $reserved = array() ) {
			$html        = is_string( $html ) ? $html : '';
			$previous    = is_string( $previous ) ? $previous : '';
			$section_uid = (string) $section_uid;
			$report      = self::empty_report( $section_uid );

			if ( '' === trim( $html ) ) {
				$report['status'] = 'skipped';
				$report['reason'] = 'empty';
				return array(
					'html'   => $html,
					'report' => $report,
				);
			}

			$now = self::analyze( $html );
			if ( ! $now['complete'] ) {
				$report['status']   = 'skipped';
				$report['reason']   = 'incomplete_html';
				$report['warnings'] = $now['warnings'];
				return array(
					'html'   => $html,
					'report' => $report,
				);
			}

			$taboo = array();
			foreach ( $reserved as $key ) {
				if ( self::is_valid_key( $key ) ) {
					$taboo[ strtolower( $key ) ] = true;
				}
			}

			$before = null;
			if ( $previous === $html ) {
				$before = $now;
			} elseif ( '' !== trim( $previous ) ) {
				$before = self::analyze( $previous );
				if ( ! $before['complete'] ) {
					// Unreadable stored HTML: no lost / re-attach decisions, but the
					// keys that did parse are still never handed to new text.
					foreach ( $before['keyed'] as $entry ) {
						if ( $entry['valid'] ) {
							$taboo[ strtolower( $entry['key'] ) ] = true;
						}
					}
					$before                                 = null;
					$now['warnings']['previous_incomplete'] = 1;
				}
			}

			$plan   = self::plan( $now, $before, $section_uid, $taboo );
			$report = array_merge( $report, $plan['report'] );

			if ( $now['partial'] ) {
				$report['status'] = 'partial';
				$report['reason'] = 'unclosed_skipped_subtree';
			}
			$report['warnings'] = $now['warnings'];
			$report['units']    = count( $now['units'] );
			$report['unkeyed']  = $now['unkeyed'];

			$out = $plan['writes'] ? self::write( $html, $plan['writes'] ) : $html;

			$report['html_changed'] = ( $out !== $html );

			return array(
				'html'   => $out,
				'report' => $report,
			);
		}

		/**
		 * Parse one section's HTML into units.
		 *
		 * A unit is an element that owns translatable text, or carries a
		 * translatable attribute. Public so the extractor (Phase 0) can read the
		 * same units the guard keyed.
		 *
		 * @param string $html Section HTML.
		 * @return array {
		 *     complete: bool,      false when the HTML ends inside a tag or comment.
		 *     partial:  bool,      true when an unclosed skipped subtree (e.g. <pre>) hid the rest.
		 *     units:    array[],   doc order; ord, tag, key (raw|null), valid, text, attrs, fp.
		 *     keyed:    array[],   every element with the key attribute; ord, tag, key, valid, unit (index|null), skipped.
		 *     unkeyed:  array[],   translatable text with no owning element; { text }.
		 *     warnings: int[],     code => count.
		 * }
		 */
		public static function analyze( $html ) {
			$self = new self();
			return $self->run( (string) $html );
		}

		/**
		 * Text fingerprint input for a unit. Exposed for tests and the extractor.
		 *
		 * @param string $text  Normalised text stream with inline markers.
		 * @param array  $attrs Translatable attribute values, name => value.
		 * @return string sha256 hex.
		 */
		public static function fingerprint( $text, array $attrs ) {
			$parts = array();
			foreach ( $attrs as $name => $value ) {
				$parts[] = $name . '=' . $value;
			}
			return hash( 'sha256', self::FP_VERSION . "\x1f" . $text . "\x1f" . implode( "\x1e", $parts ) );
		}

		/**
		 * Whether a key attribute value is a valid key (the documented rule).
		 *
		 * @param mixed $key Raw attribute value: string, true for a valueless attribute, or null.
		 * @return bool
		 */
		public static function is_valid_key( $key ) {
			return is_string( $key ) && 1 === preg_match( self::KEY_PATTERN, $key );
		}

		/**
		 * The report shape every guard() call returns.
		 *
		 * @param string $section_uid Section uid.
		 * @return array
		 */
		private static function empty_report( $section_uid ) {
			return array(
				'uid'          => $section_uid,
				'status'       => 'guarded',
				'reason'       => '',
				'fp_version'   => self::FP_VERSION,
				'units'        => 0,
				'kept'         => 0,
				'minted'       => array(),
				'reattached'   => array(),
				'rekeyed'      => array(),
				'changed'      => array(),
				'respelled'    => array(),
				'lost'         => array(),
				'orphan_keys'  => array(),
				'unkeyed'      => array(),
				'warnings'     => array(),
				'html_changed' => false,
			);
		}

		/**
		 * Decide every key: keep, re-key, re-attach or mint.
		 *
		 * Keys are compared case-insensitively ("Ab" and "ab" are the same key), so
		 * two units can never collide in a case-insensitive store; the report and
		 * the HTML always use the spelling found in the markup.
		 *
		 * @param array      $now         analyze() of N.
		 * @param array|null $before      analyze() of O, or null.
		 * @param string     $section_uid Section uid.
		 * @param array      $reserved    Keys a new key must never take, lowercase key => true.
		 * @return array { writes: array ord => key, report: array }
		 */
		private static function plan( array $now, $before, $section_uid, array $reserved ) {
			$report = array(
				'kept'        => 0,
				'minted'      => array(),
				'reattached'  => array(),
				'rekeyed'     => array(),
				'changed'     => array(),
				'respelled'   => array(),
				'lost'        => array(),
				'orphan_keys' => array(),
			);
			$writes = array();

			// O: every valid key it held (lowercase id => spelling), in document
			// order, and the stored fingerprint per key (first unit carrying it).
			$stored   = array();
			$old_keys = array();
			if ( $before ) {
				foreach ( $before['keyed'] as $entry ) {
					if ( ! $entry['valid'] ) {
						continue;
					}
					$id = strtolower( $entry['key'] );
					if ( ! isset( $old_keys[ $id ] ) ) {
						$old_keys[ $id ] = $entry['key'];
					}
					if ( null !== $entry['unit'] && ! isset( $stored[ $id ] ) ) {
						$stored[ $id ] = $before['units'][ $entry['unit'] ]['fp'];
					}
				}
			}

			// N: every valid key, grouped by id, in document order.
			$present = array();
			foreach ( $now['keyed'] as $entry ) {
				if ( $entry['valid'] ) {
					$present[ strtolower( $entry['key'] ) ][] = $entry;
				}
			}

			// Units that still need a key: unit index => array( reason, from, ambiguous, basis ).
			$needs = array();

			foreach ( $present as $id => $entries ) {
				$id       = (string) $id;
				$on_units = array();
				foreach ( $entries as $entry ) {
					if ( null !== $entry['unit'] ) {
						$on_units[] = $entry;
					}
				}
				foreach ( $entries as $entry ) {
					if ( null !== $entry['unit'] ) {
						continue;
					}
					if ( $entry['skipped'] ) {
						$reason = 'skipped';
					} elseif ( $on_units ) {
						$reason = 'duplicate';
					} else {
						$reason = 'no_text';
					}
					$report['orphan_keys'][] = array(
						'key'    => $entry['key'],
						'tag'    => strtolower( $entry['tag'] ),
						'reason' => $reason,
					);
				}
				if ( ! $on_units ) {
					continue;
				}

				$holder    = $on_units[0];
				$ambiguous = false;
				$basis     = 'unique';
				if ( count( $on_units ) > 1 ) {
					$basis     = 'document_order';
					$ambiguous = true;
					if ( isset( $stored[ $id ] ) ) {
						$matches = array();
						foreach ( $on_units as $entry ) {
							if ( $now['units'][ $entry['unit'] ]['fp'] === $stored[ $id ] ) {
								$matches[] = $entry;
							}
						}
						if ( 1 === count( $matches ) ) {
							$holder    = $matches[0];
							$basis     = 'stored_match';
							$ambiguous = false;
						} elseif ( $matches ) {
							// Several copies still carry the stored text: the first of them
							// keeps the key, and that choice stays ambiguous.
							$holder = $matches[0];
							$basis  = 'stored_match_first';
						}
					}
				}

				++$report['kept'];
				if ( isset( $old_keys[ $id ] ) && (string) $old_keys[ $id ] !== $holder['key'] ) {
					// Same key, other letter case: a case-sensitive store must follow it.
					$report['respelled'][] = array(
						'key'  => $holder['key'],
						'from' => (string) $old_keys[ $id ],
					);
				}
				if ( isset( $stored[ $id ] ) && $stored[ $id ] !== $now['units'][ $holder['unit'] ]['fp'] ) {
					$report['changed'][] = array( 'key' => $holder['key'] );
				}

				foreach ( $on_units as $entry ) {
					if ( $entry['ord'] === $holder['ord'] ) {
						continue;
					}
					$needs[ $entry['unit'] ] = array(
						'reason'    => 'duplicate',
						'from'      => $entry['key'],
						'ambiguous' => $ambiguous,
						'basis'     => $basis,
					);
				}
			}

			foreach ( $now['keyed'] as $entry ) {
				if ( $entry['valid'] ) {
					continue;
				}
				if ( null === $entry['unit'] ) {
					$report['orphan_keys'][] = array(
						'key'    => $entry['key'],
						'tag'    => strtolower( $entry['tag'] ),
						'reason' => $entry['skipped'] ? 'skipped' : 'invalid',
					);
					continue;
				}
				$needs[ $entry['unit'] ] = array(
					'reason'    => 'invalid',
					'from'      => $entry['key'],
					'ambiguous' => false,
					'basis'     => 'invalid',
				);
			}

			foreach ( $now['units'] as $index => $unit ) {
				if ( null === $unit['key'] ) {
					$needs[ $index ] = array(
						'reason'    => 'keyless',
						'from'      => null,
						'ambiguous' => false,
						'basis'     => '',
					);
				}
			}
			ksort( $needs );

			// Lost: keys O had that are nowhere in N. Grouped by fingerprint, in O order.
			$lost_by_fp = array();
			$lost       = array();
			foreach ( $old_keys as $id => $spelling ) {
				$id = (string) $id;
				if ( isset( $present[ $id ] ) ) {
					continue;
				}
				$fp          = isset( $stored[ $id ] ) ? $stored[ $id ] : null;
				$lost[ $id ] = array( (string) $spelling, $fp );
				if ( null !== $fp ) {
					$lost_by_fp[ $fp ][] = $id;
				}
			}

			// Re-attach: exact fingerprint only, i-th candidate to i-th lost key.
			$by_fp = array();
			foreach ( $needs as $index => $need ) {
				$by_fp[ $now['units'][ $index ]['fp'] ][] = $index;
			}
			$assigned = array();
			foreach ( $by_fp as $fp => $indexes ) {
				if ( empty( $lost_by_fp[ $fp ] ) ) {
					continue;
				}
				$pool    = $lost_by_fp[ $fp ];
				$pairing = count( $pool ) > 1 || count( $indexes ) > 1;
				$pairs   = min( count( $pool ), count( $indexes ) );
				for ( $i = 0; $i < $pairs; $i++ ) {
					$index = $indexes[ $i ];
					$id    = (string) $pool[ $i ];
					$need  = $needs[ $index ];

					$assigned[ $index ] = $lost[ $id ][0];
					unset( $lost[ $id ] );

					$report['reattached'][] = array(
						'key'       => $assigned[ $index ],
						'tag'       => strtolower( $now['units'][ $index ]['tag'] ),
						'reason'    => $need['reason'],
						'from'      => $need['from'],
						// Ambiguous when the pairing had more than one possibility, or when
						// this unit lost its key in an ambiguous duplicate choice.
						'ambiguous' => $pairing || $need['ambiguous'],
						'basis'     => $need['basis'],
					);
				}
			}

			// Mint the rest. Never reuse a key present in N, held by O, or reserved.
			$taken = $reserved;
			foreach ( array_keys( $old_keys ) as $id ) {
				$taken[ (string) $id ] = true;
			}
			foreach ( array_keys( $present ) as $id ) {
				$taken[ (string) $id ] = true;
			}
			$occurrence = array();
			foreach ( $needs as $index => $need ) {
				if ( isset( $assigned[ $index ] ) ) {
					continue;
				}
				$unit = $now['units'][ $index ];
				$fp   = $unit['fp'];
				$nth  = isset( $occurrence[ $fp ] ) ? $occurrence[ $fp ] : 0;

				$occurrence[ $fp ]  = $nth + 1;
				$key                = self::mint( $section_uid, $fp, $nth, $unit['tag'], $taken );
				$taken[ $key ]      = true;
				$assigned[ $index ] = $key;

				if ( 'keyless' === $need['reason'] ) {
					$report['minted'][] = array(
						'key' => $key,
						'tag' => strtolower( $unit['tag'] ),
					);
				} else {
					$report['rekeyed'][] = array(
						'key'       => $key,
						'tag'       => strtolower( $unit['tag'] ),
						'from'      => $need['from'],
						'reason'    => $need['reason'],
						'ambiguous' => $need['ambiguous'],
						'basis'     => $need['basis'],
					);
				}
			}

			foreach ( $lost as $row ) {
				$report['lost'][] = array(
					'key' => $row[0],
					'fp'  => $row[1],
				);
			}

			foreach ( $assigned as $index => $key ) {
				$writes[ $now['units'][ $index ]['ord'] ] = (string) $key;
			}

			return array(
				'writes' => $writes,
				'report' => $report,
			);
		}

		/**
		 * A deterministic key for (uid, fingerprint, occurrence), never in $taken.
		 *
		 * @param string $section_uid Section uid.
		 * @param string $fp          Unit fingerprint.
		 * @param int    $nth         How many units with this fingerprint were minted before it.
		 * @param string $tag         Upper-case tag name.
		 * @param array  $taken       key => true.
		 * @return string
		 */
		private static function mint( $section_uid, $fp, $nth, $tag, array $taken ) {
			$prefix = self::prefix( $tag );
			$seed   = $section_uid . '|' . $fp . '|' . $nth;

			// 4 characters after the letter; 5 after 8 collisions, 6 after 64. One
			// section can never fill the 6-character space (36^6 keys).
			for ( $salt = 0; ; $salt++ ) {
				$length = $salt < 8 ? 4 : ( $salt < 64 ? 5 : 6 );
				$hash   = base_convert( substr( md5( $seed . '#' . $salt ), 0, 12 ), 16, 36 );
				$key    = $prefix . substr( str_pad( $hash, $length, '0', STR_PAD_LEFT ), -$length );
				if ( ! isset( $taken[ $key ] ) ) {
					return $key;
				}
			}
		}

		/**
		 * The key's first letter, so a key hints at what it labels.
		 *
		 * @param string $tag Upper-case tag name.
		 * @return string
		 */
		private static function prefix( $tag ) {
			if ( 2 === strlen( $tag ) && 'H' === $tag[0] && ctype_digit( $tag[1] ) ) {
				return 'h';
			}
			switch ( $tag ) {
				case 'P':
					return 'p';
				case 'A':
				case 'BUTTON':
				case 'INPUT':
					return 'b';
				case 'IMG':
					return 'i';
				case 'LI':
					return 'l';
				default:
					return 't';
			}
		}

		/**
		 * Apply the key writes. Elements are addressed by opening-tag ordinal,
		 * which analyze() counted over the same token stream.
		 *
		 * @param string $html   Section HTML.
		 * @param array  $writes ord => key.
		 * @return string
		 */
		private static function write( $html, array $writes ) {
			$processor = new WP_HTML_Tag_Processor( $html );
			$ord       = -1;
			$todo      = count( $writes );
			$pending   = 0;

			while ( $todo > 0 && $processor->next_tag() ) {
				++$ord;
				if ( ! isset( $writes[ $ord ] ) ) {
					continue;
				}
				// Replaces an existing (invalid or duplicated) value in place, or adds
				// the attribute right after the tag name. A second copy of the
				// attribute on the same tag is left as it is: browsers and analyze()
				// only read the first, and removing it would leave stray whitespace.
				$processor->set_attribute( self::ATTR, $writes[ $ord ] );
				--$todo;
				if ( ++$pending >= self::FLUSH_EVERY ) {
					$processor->get_updated_html();
					$pending = 0;
				}
			}

			return $processor->get_updated_html();
		}

		/**
		 * One analyze() pass.
		 *
		 * @param string $html Section HTML.
		 * @return array See analyze().
		 */
		private function run( $html ) {
			$processor = new WP_HTML_Tag_Processor( $html );
			$stack     = array();
			$ord       = -1;

			// While inside a skipped subtree: its root tag, how many of that tag are
			// open, whether it is foreign content (SVG / MathML), how many HTML
			// integration points (foreignObject, desc, mtext, ...) are open in it,
			// and the other elements still open inside it (a stack of tags), so
			// their closers are never mistaken for the closer of an outer element.
			$skip = null;

			while ( $processor->next_token() ) {
				$type = $processor->get_token_type();

				if ( '#text' === $type ) {
					if ( null !== $skip ) {
						continue;
					}
					$text   = $processor->get_modifiable_text();
					$parent = $stack ? $stack[ count( $stack ) - 1 ] : -1;
					$is_t   = self::is_translatable( $text );
					if ( $is_t && $parent >= 0 ) {
						$this->direct_text[ $parent ] = true;
					}
					$this->events[] = array( 'x', $parent, $text, $is_t );
					continue;
				}

				if ( '#tag' !== $type ) {
					continue;
				}

				$tag    = $processor->get_tag();
				$closer = $processor->is_tag_closer();

				if ( null !== $skip ) {
					if ( $closer ) {
						if ( $tag === $skip['tag'] ) {
							if ( 0 === --$skip['depth'] ) {
								$this->check_balance( $skip );
								$skip = null;
							}
							continue;
						}
						$at = array_search( $tag, $skip['inner'], true );
						if ( false !== $at ) {
							// Also closes whatever was left open inside it.
							array_splice( $skip['inner'], $at );
							continue;
						}
						if ( 'TEMPLATE' === $skip['tag'] ) {
							// Template content is a separate document: nothing in it closes
							// an element outside it.
							continue;
						}
						if ( $skip['foreign'] && isset( self::FOREIGN_HTML[ $tag ] ) && $skip['html'] > 0 ) {
							--$skip['html'];
							continue;
						}
						if ( empty( $this->open[ $tag ] ) ) {
							continue;
						}
						// The closer of an element opened before the skipped one: the
						// skipped element was never closed, and a browser ends it here.
						// Handled below as a normal closer.
						$this->warn( 'unclosed_skipped_subtree' );
						$this->check_balance( $skip );
						$skip = null;
					} elseif ( $skip['foreign'] && 0 === $skip['html'] && isset( self::FOREIGN_BREAKOUT[ $tag ] ) ) {
						// An HTML start tag inside SVG / MathML: browsers leave foreign
						// content here. Handled below as a normal opener.
						$this->warn( 'unclosed_skipped_subtree' );
						$this->check_balance( $skip );
						$skip = null;
					} else {
						++$ord;
						$self_closing = $processor->has_self_closing_flag() && ( $skip['foreign'] || self::honours_self_closing( $tag ) );
						if ( $tag === $skip['tag'] ) {
							if ( ! $self_closing ) {
								++$skip['depth'];
							}
						} elseif ( $skip['foreign'] && isset( self::FOREIGN_HTML[ $tag ] ) ) {
							if ( ! $self_closing ) {
								++$skip['html'];
							}
						} elseif ( ! $self_closing && ! isset( self::VOID[ $tag ] ) && ! isset( self::ATOMIC[ $tag ] ) ) {
							// A new list item, cell, option or paragraph ends an open sibling.
							$top = $skip['inner'] ? $skip['inner'][ count( $skip['inner'] ) - 1 ] : '';
							if ( '' !== $top && isset( self::SIBLING_ENDS[ $tag ][ $top ] ) ) {
								array_pop( $skip['inner'] );
							}
							$skip['inner'][] = $tag;
						}
						$this->note_key( $processor, $ord, $tag, null, true );
						continue;
					}
				}

				if ( $closer ) {
					$this->close( $stack, $tag );
					continue;
				}

				++$ord;
				$self_closing = $processor->has_self_closing_flag() && self::honours_self_closing( $tag );

				// Elements that never hold visible text: a key on them is never used.
				if ( isset( self::NON_CONTENT[ $tag ] ) ) {
					$this->note_key( $processor, $ord, $tag, null, true );
					continue;
				}

				$this->imply_end( $stack, $tag );

				if ( isset( self::SKIP_SUBTREE[ $tag ] ) || 0 === strpos( $tag, 'UICHEMY-' ) ) {
					$this->note_key( $processor, $ord, $tag, null, true );
					if ( ! $self_closing ) {
						$foreign = ( 'SVG' === $tag || 'MATH' === $tag );
						$skip    = array(
							'tag'     => $tag,
							'depth'   => 1,
							'foreign' => $foreign,
							'html'    => 0,
							'inner'   => array(),
						);
					}
					continue;
				}

				$parent = $stack ? $stack[ count( $stack ) - 1 ] : -1;

				if ( 0 === strpos( $tag, 'UICHEMY:' ) ) {
					// A dynamic tag is a placeholder inside the surrounding text. Its
					// attributes are its parameters, so none of them is translatable,
					// and a key written on it would never be read.
					$index = $this->add_element( $processor, $ord, $tag, $parent, self::KIND_INLINE, false );
					$this->note_key( $processor, $ord, $tag, null, true );
					$this->events[] = array( 'm', $index, '<' . strtolower( $tag ) . '/>' );
					if ( ! $self_closing ) {
						$skip = array(
							'tag'     => $tag,
							'depth'   => 1,
							'foreign' => false,
							'html'    => 0,
							'inner'   => array(),
						);
					}
					continue;
				}

				if ( isset( self::TEXT_BLOCKS[ $tag ] ) ) {
					$kind = self::KIND_TEXT_BLOCK;
				} elseif ( isset( self::INLINE[ $tag ] ) ) {
					$kind = self::KIND_INLINE;
				} elseif ( isset( self::STRUCTURE[ $tag ] ) ) {
					$kind = self::KIND_STRUCTURE;
				} else {
					$kind = self::KIND_GENERIC;
				}

				$index = $this->add_element( $processor, $ord, $tag, $parent, $kind, true );

				if ( self::KIND_INLINE === $kind ) {
					$this->events[] = array( 'm', $index, '<' . strtolower( $tag ) . '>' );
				}

				if ( isset( self::VOID[ $tag ] ) || isset( self::ATOMIC[ $tag ] ) || $self_closing ) {
					if ( self::KIND_INLINE === $kind ) {
						$this->events[] = array( 'm', $index, '</' . strtolower( $tag ) . '>' );
					}
					continue;
				}

				$stack[]            = $index;
				$this->open[ $tag ] = isset( $this->open[ $tag ] ) ? $this->open[ $tag ] + 1 : 1;
			}

			$complete = ! $processor->paused_at_incomplete_token();
			$partial  = ( null !== $skip );
			if ( $partial ) {
				$this->warn( 'unclosed_skipped_subtree' );
			}
			// Elements still open at the end close implicitly; their inline closers
			// still belong in the fingerprint.
			while ( $stack ) {
				$this->pop( $stack );
			}

			return $this->collect( $complete, $partial );
		}

		/**
		 * Warn when a skipped subtree ends while an element opened inside it is
		 * still open (say `<uichemy-nav><ul></uichemy-nav>`). UiChemy's renderer
		 * and the editor's browser parser disagree on where such markup ends, so
		 * an editor round trip can move the content that follows into the
		 * skipped element.
		 *
		 * A browser cannot close a custom element (`<uichemy-*>`, `<uichemy:*>`)
		 * across any open element, so there everything left open counts. Under
		 * pre, template, noscript, object, SVG or MathML, elements whose end tag
		 * is optional are closed by the root's end tag and are not counted.
		 *
		 * @param array $skip The skip state being ended.
		 * @return void
		 */
		private function check_balance( array $skip ) {
			$custom = ( 0 === strpos( $skip['tag'], 'UICHEMY' ) );
			foreach ( $skip['inner'] as $tag ) {
				if ( $custom || ! isset( self::OPTIONAL_END[ $tag ] ) ) {
					$this->warn( 'unbalanced_skipped_subtree' );
					return;
				}
			}
		}

		/**
		 * Whether a self-closing flag ("<x />") closes this element. Browsers honour
		 * it only in foreign content (SVG, MathML); UiChemy also writes its own
		 * `<uichemy-*>` components and dynamic tags self-closed. On an HTML or other
		 * custom element ("<div/>", "<x-card/>") the flag is ignored.
		 *
		 * @param string $tag Upper-case tag name.
		 * @return bool
		 */
		private static function honours_self_closing( $tag ) {
			return 'SVG' === $tag || 'MATH' === $tag || 0 === strpos( $tag, 'UICHEMY-' ) || false !== strpos( $tag, ':' );
		}

		/**
		 * Register an element and read its key and translatable attributes.
		 *
		 * @param WP_HTML_Tag_Processor $processor Positioned on the opener.
		 * @param int                   $ord       Opening-tag ordinal.
		 * @param string                $tag       Upper-case tag name.
		 * @param int                   $parent    Parent index or -1.
		 * @param int                   $kind      KIND_*.
		 * @param bool                  $read      Read the key and translatable attributes.
		 * @return int Element index.
		 */
		private function add_element( $processor, $ord, $tag, $parent, $kind, $read ) {
			$index = count( $this->tag );

			$this->tag[ $index ]    = $tag;
			$this->parent[ $index ] = $parent;
			$this->kind[ $index ]   = $kind;
			$this->ord[ $index ]    = $ord;

			$attrs = array();
			$names = $read ? $processor->get_attribute_names_with_prefix( '' ) : null;
			if ( $names ) {
				$names = array_flip( $names );
				foreach ( self::ATTRIBUTES as $name ) {
					if ( isset( $names[ $name ] ) ) {
						$this->read_attribute( $processor, $name, $attrs );
					}
				}
				if ( 'INPUT' === $tag && isset( $names['value'] ) ) {
					$type = $processor->get_attribute( 'type' );
					if ( is_string( $type ) && isset( self::INPUT_VALUE_TYPES[ strtolower( trim( $type ) ) ] ) ) {
						$this->read_attribute( $processor, 'value', $attrs );
					}
				}
				if ( isset( $names[ self::ATTR ] ) ) {
					$this->note_key( $processor, $ord, $tag, $index, false );
				}
			}
			$this->attrs[ $index ] = $attrs;

			return $index;
		}

		/**
		 * Keep one translatable attribute value.
		 *
		 * @param WP_HTML_Tag_Processor $processor Positioned on the opener.
		 * @param string                $name      Attribute name.
		 * @param array                 $attrs     Collected values (by reference).
		 * @return void
		 */
		private function read_attribute( $processor, $name, array &$attrs ) {
			$value = $processor->get_attribute( $name );
			if ( is_string( $value ) && self::is_translatable( $value ) ) {
				$attrs[ $name ] = self::normalize( $value );
			}
		}

		/**
		 * Record an element that carries the key attribute.
		 *
		 * @param WP_HTML_Tag_Processor $processor Positioned on the opener.
		 * @param int                   $ord       Opening-tag ordinal.
		 * @param string                $tag       Upper-case tag name.
		 * @param int|null              $index     Element index, null inside a skipped subtree.
		 * @param bool                  $skipped   Inside (or at the root of) a skipped subtree.
		 * @return void
		 */
		private function note_key( $processor, $ord, $tag, $index, $skipped ) {
			$raw = $processor->get_attribute( self::ATTR );
			if ( null === $raw ) {
				return;
			}
			$this->keyed[] = array(
				'ord'     => $ord,
				'tag'     => $tag,
				'key'     => is_string( $raw ) ? $raw : '',
				'valid'   => self::is_valid_key( $raw ),
				'index'   => $index,
				'skipped' => $skipped,
			);
		}

		/**
		 * Close implied open elements before an opener, the way browsers do for
		 * unclosed <p>, <li>, <td>, <option> and friends.
		 *
		 * @param int[]  $stack Open element indexes (by reference).
		 * @param string $tag   Upper-case tag name being opened.
		 * @return void
		 */
		private function imply_end( array &$stack, $tag ) {
			if ( isset( self::HEADINGS[ $tag ] ) && $stack && isset( self::HEADINGS[ $this->tag[ $stack[ count( $stack ) - 1 ] ] ] ) ) {
				$this->warn( 'implied_close' );
				$this->pop( $stack );
			}
			if ( ! empty( $this->open['P'] ) && isset( self::CLOSES_P[ $tag ] ) ) {
				$this->close_in_scope( $stack, array( 'P' => true ), self::BUTTON_SCOPE );
			}
			if ( isset( self::IMPLIED_END[ $tag ] ) ) {
				foreach ( self::IMPLIED_END[ $tag ][0] as $target => $unused ) {
					if ( ! empty( $this->open[ $target ] ) ) {
						$this->close_in_scope( $stack, self::IMPLIED_END[ $tag ][0], self::IMPLIED_END[ $tag ][1] );
						break;
					}
				}
			}
		}

		/**
		 * Pop up to and including the nearest open element in $targets, unless a
		 * $boundaries element is reached first.
		 *
		 * @param int[] $stack      Open element indexes (by reference).
		 * @param array $targets    Tag names to close, name => true.
		 * @param array $boundaries Tag names that stop the search, name => true.
		 * @return void
		 */
		private function close_in_scope( array &$stack, array $targets, array $boundaries ) {
			for ( $i = count( $stack ) - 1; $i >= 0; $i-- ) {
				$tag = $this->tag[ $stack[ $i ] ];
				if ( isset( $targets[ $tag ] ) ) {
					while ( count( $stack ) > $i ) { // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- pop() shrinks the stack each pass.
						$this->pop( $stack );
					}
					return;
				}
				if ( isset( $boundaries[ $tag ] ) ) {
					return;
				}
			}
		}

		/**
		 * Handle a closing tag: pop through the matching open element, or ignore
		 * a closer nothing matches.
		 *
		 * @param int[]  $stack Open element indexes (by reference).
		 * @param string $tag   Upper-case tag name.
		 * @return void
		 */
		private function close( array &$stack, $tag ) {
			for ( $i = count( $stack ) - 1; $i >= 0; $i-- ) {
				if ( $this->tag[ $stack[ $i ] ] === $tag ) {
					if ( $i < count( $stack ) - 1 ) {
						$this->warn( 'implied_close' );
					}
					while ( count( $stack ) > $i ) { // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- pop() shrinks the stack each pass.
						$this->pop( $stack );
					}
					return;
				}
			}
			$this->warn( 'unmatched_closer' );
		}

		/**
		 * Pop one element, emitting its inline closing marker.
		 *
		 * @param int[] $stack Open element indexes (by reference).
		 * @return void
		 */
		private function pop( array &$stack ) {
			$index = array_pop( $stack );
			--$this->open[ $this->tag[ $index ] ];
			if ( self::KIND_INLINE === $this->kind[ $index ] ) {
				$this->events[] = array( 'm', $index, '</' . strtolower( $this->tag[ $index ] ) . '>' );
			}
		}

		/**
		 * Count a parse warning.
		 *
		 * @param string $code Warning code.
		 * @return void
		 */
		private function warn( $code ) {
			$this->warnings[ $code ] = isset( $this->warnings[ $code ] ) ? $this->warnings[ $code ] + 1 : 1;
		}

		/**
		 * Which unit owns content whose parent element is $parent.
		 *
		 * Walk up through inline elements. A text block owns everything beneath it.
		 * A generic container owns content only when it has translatable text of
		 * its own; otherwise the topmost inline element below it does, so two
		 * buttons or links side by side stay two units. A structural container
		 * (table, list, select) never owns text.
		 *
		 * @param int $parent Parent element index, -1 at the top level.
		 * @return int Owning element index, or -1.
		 */
		private function resolve( $parent ) {
			if ( isset( $this->owner_cache[ $parent ] ) ) {
				return $this->owner_cache[ $parent ];
			}

			$owner      = -1;
			$top_inline = -1;
			for ( $x = $parent; $x >= 0; $x = $this->parent[ $x ] ) {
				$kind = $this->kind[ $x ];
				if ( self::KIND_TEXT_BLOCK === $kind ) {
					$owner = $x;
					break;
				}
				if ( self::KIND_INLINE === $kind ) {
					$top_inline = $x;
					continue;
				}
				$owner = ( self::KIND_GENERIC === $kind && isset( $this->direct_text[ $x ] ) ) ? $x : $top_inline;
				break;
			}
			if ( $x < 0 ) {
				$owner = $top_inline;
			}

			$this->owner_cache[ $parent ] = $owner;
			return $owner;
		}

		/**
		 * Assign events to owners and build the units.
		 *
		 * @param bool $complete Whether the HTML parsed to the end.
		 * @param bool $partial  Whether a skipped subtree ran to the end unclosed.
		 * @return array See analyze().
		 */
		private function collect( $complete, $partial ) {
			$stream   = array();
			$has_text = array();
			$unkeyed  = array();

			foreach ( $this->events as $event ) {
				if ( 'x' === $event[0] ) {
					$owner = $this->resolve( $event[1] );
					if ( $owner < 0 ) {
						if ( $event[3] ) {
							$unkeyed[] = array( 'text' => self::excerpt( $event[2] ) );
						}
						continue;
					}
					$stream[ $owner ][] = $event[2];
					if ( $event[3] ) {
						$has_text[ $owner ] = true;
					}
					continue;
				}
				// An inline marker belongs to the unit around the element, never to
				// the element itself.
				$owner = $this->resolve( $this->parent[ $event[1] ] );
				if ( $owner >= 0 ) {
					$stream[ $owner ][] = $event[2];
				}
			}

			$key_of = array();
			foreach ( $this->keyed as $entry ) {
				if ( null !== $entry['index'] && ! isset( $key_of[ $entry['index'] ] ) ) {
					$key_of[ $entry['index'] ] = $entry;
				}
			}

			$units    = array();
			$unit_ref = array();
			foreach ( $this->tag as $index => $tag ) {
				$text_owner = isset( $has_text[ $index ] );
				if ( ! $text_owner && ! $this->attrs[ $index ] ) {
					continue;
				}
				$text = $text_owner ? self::normalize( implode( '', $stream[ $index ] ) ) : '';
				$key  = isset( $key_of[ $index ] ) ? $key_of[ $index ] : null;

				$unit_ref[ $index ] = count( $units );
				$units[]            = array(
					'ord'   => $this->ord[ $index ],
					'tag'   => $tag,
					'key'   => $key ? $key['key'] : null,
					'valid' => $key ? $key['valid'] : false,
					'text'  => $text,
					'attrs' => $this->attrs[ $index ],
					'fp'    => self::fingerprint( $text, $this->attrs[ $index ] ),
				);
			}

			$keyed = array();
			foreach ( $this->keyed as $entry ) {
				$keyed[] = array(
					'ord'     => $entry['ord'],
					'tag'     => $entry['tag'],
					'key'     => $entry['key'],
					'valid'   => $entry['valid'],
					'unit'    => ( null !== $entry['index'] && isset( $unit_ref[ $entry['index'] ] ) ) ? $unit_ref[ $entry['index'] ] : null,
					'skipped' => $entry['skipped'],
				);
			}

			return array(
				'complete' => $complete,
				'partial'  => $partial,
				'units'    => $units,
				'keyed'    => $keyed,
				'unkeyed'  => $unkeyed,
				'warnings' => $this->warnings,
			);
		}

		/**
		 * Whether text holds something to translate: a letter or digit once Twig
		 * tags, comments and output expressions are taken out.
		 *
		 * @param string $text Decoded text.
		 * @return bool
		 */
		private static function is_translatable( $text ) {
			if ( false !== strpos( $text, '{' ) ) {
				$text = (string) preg_replace( '/\{%.*?%\}|\{#.*?#\}|\{\{.*?\}\}/s', '', $text );
			}
			// Fast path: an ASCII letter or digit settles it; pure ASCII without
			// one cannot match. Only text with other bytes needs the Unicode regex.
			if ( false !== strpbrk( $text, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789' ) ) {
				return true;
			}
			if ( ! preg_match( '/[\x80-\xFF]/', $text ) ) {
				return false;
			}
			$match = preg_match( '/[\p{L}\p{N}]/u', $text );
			if ( false === $match ) {
				// Invalid UTF-8: fall back to ASCII letters and digits.
				$match = preg_match( '/[A-Za-z0-9]/', (string) $text );
			}
			return 1 === $match;
		}

		/**
		 * Collapse whitespace (including no-break and zero-width spaces) and trim.
		 *
		 * @param string $text Text.
		 * @return string
		 */
		private static function normalize( $text ) {
			$out = preg_replace( '/[\s\x{00A0}\x{200B}]+/u', ' ', $text );
			if ( null === $out ) {
				$out = preg_replace( '/\s+/', ' ', $text );
			}
			return trim( (string) $out );
		}

		/**
		 * A short sample of text for the report.
		 *
		 * @param string $text Text.
		 * @return string
		 */
		private static function excerpt( $text ) {
			$text = self::normalize( $text );
			return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 60 ) : substr( $text, 0, 60 );
		}
	}
}
