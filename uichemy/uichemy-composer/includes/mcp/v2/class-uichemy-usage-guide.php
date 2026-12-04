<?php
/**
 * UiChemy Usage Guide
 *
 * Contributes UiChemy's briefing to the UiChemy MCP v2 discovery document
 * (the `usage_guide` key returned by `uichemy/discover-abilities`), and opts
 * the `uichemy` namespace into that endpoint's ability list.
 *
 * The briefing is the text a user would otherwise have to type into every
 * session: what UiChemy is, which entry point matches which kind of request,
 * and the build order that the individual tool descriptions can only hint at.
 * Delivering it once at discovery is what lets the tool descriptions
 * themselves stay short.
 *
 * A no-op when UiChemy is not active: the filters simply never fire.
 *
 * @link       https://posimyth.com/
 * @since      5.1.0
 *
 * @package    UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'UiChemy_Usage_Guide' ) ) {

	/**
	 * Supplies UiChemy's namespace, usage-guide block and skill index.
	 */
	class UiChemy_Usage_Guide {

		/**
		 * Ability namespace UiChemy registers under.
		 */
		const NAMESPACE_SLUG = 'uichemy-composer';

		/**
		 * Ability that serves the briefing.
		 *
		 * The briefing used to be reachable only through UiChemy's own gateway,
		 * which returns it as the `instructions` key of `discover-abilities`. Any
		 * OTHER MCP gateway on the site — a third-party MCP plugin, core's
		 * mcp-adapter default server, anything future — serves our abilities
		 * automatically (they are registered with meta.mcp.public), but knows
		 * nothing about `uichemy_mcp_usage_guide`, so on those hosts the model got
		 * the tools and none of the sequence.
		 *
		 * Serving the same text as an ordinary ability fixes every host at once:
		 * an ability IS the portable unit, so no gateway needs UiChemy-specific
		 * code to expose it.
		 */
		const ABILITY_NAME = 'uichemy-composer/instructions';

		/**
		 * Hook onto UiChemy's gateway filters.
		 */
		public static function init() {
			add_filter( 'uichemy_mcp_discover_namespaces', array( __CLASS__, 'add_namespace' ) );
			add_filter( 'uichemy_mcp_discover_exclude', array( __CLASS__, 'add_exclusions' ) );
			add_filter( 'uichemy_mcp_usage_guide', array( __CLASS__, 'add_guide' ) );
			add_filter( 'uichemy_mcp_skills', array( __CLASS__, 'add_skills' ) );

			if ( function_exists( 'wp_register_ability' ) ) {
				// Priority 10 so UiChemy_Abilities (priority 5) has registered the
				// `uichemy-composer` category first.
				add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_ability' ), 10 );
			}
		}

		/**
		 * Register the briefing as an ability, so every gateway serves it.
		 */
		public static function register_ability() {
			if ( ! function_exists( 'wp_register_ability' ) ) {
				return;
			}
			if ( function_exists( 'wp_has_ability' ) && wp_has_ability( self::ABILITY_NAME ) ) {
				return;
			}

			wp_register_ability(
				self::ABILITY_NAME,
				array(
					'label'               => 'UiChemy Builder: Instructions',
					// Paid on every discovery call on every host, so it says only
					// what a model needs to decide to call this FIRST.
					'description'         => self::mode_text( 'START HERE before any other uichemy-composer call. Returns this site\'s UiChemy briefing: what the UiChemy widget is and what one section means, which entry point matches the request (a Figma URL, code the user already has, or only a description), the exact two-level call envelope, the required order - read the matching skill, then uichemy-composer/describe-site, then uichemy-composer/dynamic "list-fields" before any dynamic binding, then uichemy-composer/audit before you call a build finished - and the design-system rules. The other uichemy-composer descriptions are deliberately short and do NOT teach that sequence, so a build that skips this one gets the order wrong.' ),
					'category'            => self::NAMESPACE_SLUG,
					'input_schema'        => array(
						'type'        => 'object',
						'description' => 'No parameters. Call it with an empty object.',
						'properties'  => array(),
						'required'    => array(),
					),
					'execute_callback'    => array( __CLASS__, 'execute' ),
					'permission_callback' => array( 'UiChemy_Abilities', 'permission_check' ),
					'meta'                => array(
						'show_in_rest' => true,
						'mcp'          => array( 'public' => true ),
						'annotations'  => array(
							'title'       => 'UiChemy Builder: Instructions',
							'readonly'    => true,
							'destructive' => false,
							'idempotent'  => true,
						),
					),
				)
			);
		}

		/**
		 * Serve the briefing.
		 *
		 * Same markdown, same embedded-resource shape as UiChemy_Skills::execute,
		 * so a client that can read a skill can read this without special casing.
		 *
		 * @param array $arguments Unused.
		 * @return array|WP_Error
		 */
		public static function execute( $arguments = array() ) {
			$instructions = self::instructions();

			if ( '' === $instructions ) {
				return new WP_Error(
					'uichemy_no_instructions',
					'No UiChemy instructions are registered on this site.'
				);
			}

			return array(
				'type'     => 'resource',
				'uri'      => 'uichemy://instructions',
				'mimeType' => 'text/markdown',
				'text'     => $instructions,
			);
		}

		/**
		 * The assembled briefing: every registered block, joined.
		 *
		 * The single source for both surfaces — this ability and the `instructions`
		 * key of UiChemy's own `discover-abilities`. One assembler, so a host can
		 * never be served a different briefing than the gateway is.
		 *
		 * @return string Markdown, or '' when nothing is registered.
		 */
		public static function instructions( $with_inventory = true ) {
			/**
			 * Filters the markdown blocks that make up the MCP discovery briefing.
			 *
			 * @since 5.0.2
			 *
			 * @param array<int,string> $blocks Markdown blocks, joined with a blank line.
			 */
			// Seeded EMPTY, not with add_guide(): init() has already hooked
			// add_guide() onto this filter, so passing its output in as the seed
			// would emit the briefing twice over.
			$blocks = apply_filters( 'uichemy_mcp_usage_guide', array() );

			if ( ! is_array( $blocks ) ) {
				return '';
			}

			$blocks = array_filter(
				array_map( 'trim', array_filter( $blocks, 'is_string' ) ),
				static function ( $block ) {
					return '' !== $block;
				}
			);

			$document = self::for_builder_mode( implode( "\n\n", $blocks ) );

			// Appended here rather than inside guide() on purpose: a sibling plugin
			// may serve its own briefing block in place of ours (see the Pro build),
			// and the inventory has to survive that — it describes the site, not the
			// briefing.
			if ( $with_inventory ) {
				$inventory = self::inventory_section();

				if ( '' !== $inventory ) {
					$document = ( '' === $document ) ? $inventory : $document . "\n\n" . $inventory;
				}
			}

			// The owner's context and the AI's memory (Settings > MCP) go LAST, on
			// both surfaces: whatever briefing is served, the site's own instructions
			// are the final word the model reads.
			if ( class_exists( 'UiChemy_MCP_Context' ) ) {
				$context = UiChemy_MCP_Context::briefing_section();

				if ( '' !== $context ) {
					$document = ( '' === $document ) ? $context : $document . "\n\n" . $context;
				}
			}

			return $document;
		}

		/**
		 * The ability + action map, generated from the live registry.
		 *
		 * Why this travels with the briefing instead of being left to the host:
		 * gateways disagree about how much of an ability they reveal at discovery.
		 * Ours lists each ability's action names. Others copy only three keys per
		 * row — name, label, description — dropping `meta`, where `actions` lives,
		 * so on such a host a model has to call get-ability-info once per ability
		 * just to learn what actions exist. Carrying the map here makes one call
		 * answer it on every host, however thin that host's own discovery is.
		 *
		 * Generated, never hand-maintained: a renamed or added action shows up here
		 * the moment it is registered, so this cannot drift the way a written list
		 * would.
		 *
		 * @return string Markdown, or '' when nothing is registered.
		 */
		public static function inventory_section() {
			if ( ! function_exists( 'wp_get_abilities' ) ) {
				return '';
			}

			// The briefing does not list itself — whoever is reading this already
			// has it.
			$skip = self::hidden_from_own_gateway();
			$rows = array();

			foreach ( wp_get_abilities() as $ability ) {
				$name = $ability->get_name();

				if ( 0 !== strpos( (string) $name, self::NAMESPACE_SLUG . '/' ) ) {
					continue;
				}

				$meta = $ability->get_meta();

				// Same three gates the catalogues use, so this can never advertise
				// something a gateway will refuse to run.
				if ( ! UiChemy_MCP_Server_V2::is_served_meta( $meta ) || UiChemy_MCP_Server_V2::is_code_mode_ability( (string) $name ) ) {
					continue;
				}
				if ( ( isset( $meta['mcp']['type'] ) ? $meta['mcp']['type'] : 'tool' ) !== 'tool' ) {
					continue;
				}
				if ( in_array( (string) $name, $skip, true ) ) {
					continue;
				}

				$actions = array();

				if ( ! empty( $meta['actions'] ) && is_array( $meta['actions'] ) ) {
					foreach ( $meta['actions'] as $action ) {
						if ( is_array( $action ) && isset( $action['name'] ) ) {
							$actions[] = (string) $action['name'];
						} elseif ( is_string( $action ) ) {
							$actions[] = $action;
						}
					}
				}

				$rows[ (string) $name ] = $actions;
			}

			if ( empty( $rows ) ) {
				return '';
			}

			ksort( $rows );

			$lines = array(
				'## Abilities on this site',
				'',
				'Generated from what is registered right now. Some MCP hosts show this in their own discovery and some do not - several copy only an ability\'s name, label and description - so it travels with the briefing and is correct either way.',
				'',
				'Each line is one ability and the actions it accepts. Pass one of those as "action" inside the envelope\'s arguments object ("arguments" or "parameters", see the envelope rules above). What this list deliberately leaves out is the parameter schema for each action: call `get-ability-info` on the ability once you have picked an action, and read the schema for that action rather than guessing parameter names.',
				'',
			);

			foreach ( $rows as $name => $actions ) {
				$lines[] = empty( $actions )
					? sprintf( '- `%s` - NOT action routed: its parameters go straight into the arguments object, with no "action" and no "action_parameters".', $name )
					: sprintf( '- `%s` - %s', $name, implode( ', ', $actions ) );
			}

			return implode( "\n", $lines );
		}

		/**
		 * Opt the `uichemy` namespace into v2 discovery.
		 *
		 * @param array<int,string> $namespaces Existing namespace slugs.
		 * @return array<int,string>
		 */
		public static function add_namespace( $namespaces ) {
			if ( ! is_array( $namespaces ) ) {
				$namespaces = array();
			}

			$namespaces[] = self::NAMESPACE_SLUG;

			return $namespaces;
		}

		/**
		 * Abilities held back from UiChemy's OWN v2 surface.
		 *
		 * Two tiers, deliberately kept apart:
		 *
		 * - hidden_everywhere() is a real retirement — no gateway should offer it.
		 *   It drives meta.mcp.public, so it applies on every host.
		 * - hidden_from_own_gateway() is redundancy, not retirement. Our own
		 *   discover-abilities already returns the briefing in its `instructions`
		 *   key, so listing the ability that returns the same text would be a
		 *   second door to one room. Other gateways have no `instructions` key,
		 *   which is the entire reason that ability exists — so it stays public
		 *   there.
		 *
		 * Net: 15 abilities on our own gateway, 16 on every other MCP gateway.
		 *
		 * @param array<int,string> $excluded Existing exclusions.
		 * @return array<int,string>
		 */
		public static function add_exclusions( $excluded ) {
			if ( ! is_array( $excluded ) ) {
				$excluded = array();
			}

			return array_merge( $excluded, self::hidden_everywhere(), self::hidden_from_own_gateway() );
		}

		/**
		 * Retired from MCP on EVERY host.
		 *
		 * Empty today: convert / convert-code / start-site-build, the last
		 * entries, were removed with the legacy v1 endpoint - their jobs are
		 * skills served through uichemy-composer/read-skill. Kept as the hook for
		 * the next ability that must stay registered but off MCP.
		 *
		 * Read by UiChemy_Abilities::is_mcp_public().
		 *
		 * @return array<int,string>
		 */
		public static function hidden_everywhere() {
			return array();
		}

		/**
		 * Hidden from our own catalogue only — still public, still executable.
		 *
		 * Hidden, not unserved: the briefing tells the model it can re-read itself
		 * with this ability after a compaction, and that has to work on this
		 * endpoint too. UiChemy_MCP_Server_V2 keeps it resolvable for
		 * get-ability-info and execute-ability while leaving it out of the list.
		 *
		 * @return array<int,string>
		 */
		public static function hidden_from_own_gateway() {
			return array( self::ABILITY_NAME );
		}

		/**
		 * Append UiChemy's briefing block.
		 *
		 * @param array<int,string> $blocks Existing markdown blocks.
		 * @return array<int,string>
		 */
		public static function add_guide( $blocks ) {
			if ( ! is_array( $blocks ) ) {
				$blocks = array();
			}

			$blocks[] = self::guide();

			$off = self::switched_off_section();
			if ( '' !== $off ) {
				$blocks[] = $off;
			}

			return $blocks;
		}

		/**
		 * What the user switched off under Settings > Features, and what that
		 * means for a build. Generated from the live switches, so the briefing
		 * never describes a module that is not loaded as if it were.
		 *
		 * @return string Markdown, or '' when every feature is on.
		 */
		public static function switched_off_section() {
			if ( ! function_exists( 'uich_feature_enabled' ) ) {
				return '';
			}

			$notes = array(
				'seo'           => '**SEO is switched off.** `uichemy-composer/seo` and the `improve-seo` skill are not available, and SEO tags written into page or site head code (`<title>`, meta description, canonical, robots, Open Graph, JSON-LD) are STRIPPED and never printed, so another SEO plugin can own them without duplicates. Do not write SEO tags; if the user asks for SEO work, tell them UiChemy SEO is off and that it is switched on under UiChemy > Settings > Features.',
				'custom_fields' => '**Custom Fields is switched off.** UiChemy\'s own post types, taxonomies and field groups are not loaded yet. When the user wants a post type, taxonomy or field group, create it with `uichemy-composer/cpt` as usual: the first write switches Custom Fields on by itself (unless ACF or JetEngine is active and no provider is named - then the write goes there). Tell the user it was switched on.',
			);

			$lines = array();
			foreach ( $notes as $slug => $note ) {
				if ( ! uich_feature_enabled( $slug ) ) {
					$lines[] = '- ' . $note;
				}
			}

			if ( ! $lines ) {
				return '';
			}

			return "## Switched off on this site\n\nThese features are off under Settings > Features. Custom Fields and Module Studio switch on by themselves on your first write to them; SEO is the user's call, so never switch it on yourself.\n\n" . implode( "\n", $lines );
		}

		/**
		 * Advertise UiChemy's skills.
		 *
		 * @param array<int,array> $skills Existing skill records.
		 * @return array<int,array>
		 */
		public static function add_skills( $skills ) {
			if ( ! is_array( $skills ) ) {
				$skills = array();
			}

			if ( ! class_exists( 'UiChemy_Skills' ) ) {
				return $skills;
			}

			return array_merge( $skills, UiChemy_Skills::index() );
		}
		/**
		 * The briefing.
		 *
		 * The Skills section is generated from UiChemy_Skills so the list can
		 * never drift from what read-skill will actually serve.
		 *
		 * @return string Markdown.
		 */
		private static function guide() {
			$guide = <<<'GUIDE'
# UiChemy: build real WordPress pages from figma designs, code, or a brief

This WordPress site is powered by the UiChemy plugin, which provides the Composer Elementor widget. The widget holds any HTML, CSS and JS, and gives the user a friendly editing interface for it directly inside the Elementor editor.

One Composer widget is meant to hold one section of a webpage, and the `uichemy/*` abilities are how you create and edit them.
	- **Conversion is meant to take place with per section code only**, because that is the only way the Composer editor can hand editability back to the user.

Apart from widget scoped code:
- UiChemy can also add, update and read HTML placed before the `</head>` and `</body>` of a single page, and site wide code through `uichemy-composer/platform`.
- UiChemy can also extend WordPress itself, from a small snippet to a complete plugin (admin dashboards, REST APIs, database tables, scheduled jobs, automations, integrations, anything the user or you can think of), with Module Studio (requires UiChemy Pro). It is not available on this site, so when the user needs code beyond a page, tell them Module Studio in UiChemy Pro does this.
- Images, video and fonts go to the WordPress media library through `uichemy-composer/media`, which returns a URL to reference from your markup.
- On a WooCommerce site, the cart, checkout and account pages are STYLED, never replaced: UiChemy refuses to put a theme-builder template over them because that breaks the purchase flow. Build the page around `uichemy-composer/dynamic` (`action: "add-tag"`) tags instead - `woo-cart`, `woo-checkout`, `woo-my-account`, `woo-order-tracking`, and `woo-notices`, which any custom cart or checkout layout must include or the customer never sees an error.
- A custom `single_product` template IS allowed, and two tags are mandatory in one: `woo-add-to-cart` (the quantity box, the button, and the variation form for a variable product) and `woo-reviews` (the review list and form). Those are the only two parts of a product page with no token equivalent - everything else comes from `product.*`. A single_product template built from tokens alone renders a page that looks complete and cannot take an order, and nothing errors.
- FILTERS AND SORTING are ordinary loop arguments, not a separate feature. `get_products()` passes its arguments to WP_Query, so `tax_query`, `meta_query`, `meta_key`/`orderby: "meta_value_num"` and `s` all work, and `request.get("x")` reads the URL - that is a price slider (`meta_query` on `_price`), a colour filter (`tax_query` on `pa_color`), a rating filter (`_wc_average_rating`), an on-sale filter (`_sale_price` != ""), and sort-by-price/popularity/rating (`_price` / `total_sales` / `_wc_average_rating`). Give the loop container an id and put `data-uich-filter="#results,#filters"` on the filter form or link - a COMMA-SEPARATED list of every region to refresh, and it should include the sidebar as well as the grid, because the swatches carry active states and counts that go stale the moment the grid changes. The runtime swaps them from one fetch, pushes the new URL, and re-syncs the form fields; with JS off it still navigates. Do NOT invent an AJAX endpoint - a filter is always a URL the visitor could open. Three helpers exist for the UI itself: `filter_url({ color: 'red' })` returns this URL with args changed (an empty value REMOVES one, so it builds apply, clear, reset and sort links alike); `get_filter_terms({ taxonomy: 'pa_color', filters: { pa_size: request.get('size') } })` returns each term with `name`, `slug`, `count`, `active` and `url` where the count is measured against the OTHER active filters (a term's stored count is the whole catalogue and is the wrong number next to a filter); and `price_range()` returns `{ min, max }` for a slider's bounds. A reset control is `<a data-uich-filter="..." data-uich-filter-reset="color,size">`.
- Reviews are data too: `product.reviews` (and `get_comments({ post_id: ... , min_rating: 4 })`) return comment providers with `author`, `rating`, `content`, `verified` and `date`, so a review list can be designed. `woo-reviews` remains the quick route to Woo's own thread plus its submit form - the tokens are read-only and do not include a form.
- On the thank-you page, `order_received` is a real template type and `order.*` carries the receipt (`number`, `status_label`, `total`, `items` with `parent_name`/`quantity`/`variation`, `billing_address`, `downloads`). It resolves ONLY for a request entitled to that order - the order-received key, or the customer's own order - so it is safe on a public page. Always include the `woo-thankyou` tag as well: it is the only thing that fires WooCommerce's thankyou hook. `user.orders` lists a customer's orders for a My Account layout.
- The cart itself is readable as data: `cart.count`, `cart.total`, `cart.items` and `cart.free_shipping_progress` (see `action: "list-fields"`, provider `cart`) are what a header badge, a slide-in drawer or a "spend X more" bar should be built from. `woo-mini-cart` is the quick route when Woo's own markup is acceptable.

## Do these two things before you build anything

1. **Read the matching skill**: call `uichemy-composer/read-skill` with `name: "<skill-name>"` - for example `{ "name": "code-to-wordpress" }`. The skill is the build process - section planning, naming, ordering, the media flow, the verification steps. Nothing below teaches you that, and a build that skips it gets the sequence wrong. Match on the user's intent using the Skills list at the end of this briefing.
2. **Call `uichemy-composer/describe-site`.** Its `platform` block decides how you build (`builder` names the page builder every write lands in - elementor, bricks, gutenberg or composer; stop if `ready` is false and read `builders` for the reason), and the rest is the real content model - post types, taxonomies, and the field `metaKey`s any dynamic binding must use. Never guess a field name.

Then, the moment you are about to write a dynamic binding, call **`uichemy-composer/dynamic` with `action: "list-fields"`**. `describe-site` carries the site's CUSTOM fields; that carries the BUILT-IN tokens - `post.*`, `product.*` (WooCommerce), `user.*`, `term.*`, `image.*`, `site.*`, `request.*`. An unknown token renders EMPTY rather than failing, so a guessed accessor produces a page that looks built and is blank, with nothing in the output to tell you.

When the site needs a content type it does not have - "case studies", "team members", "properties" - the content MODEL comes before any markup. `uichemy-composer/cpt` with `action: "describe"` reports every post type and taxonomy, the plugin that registered it, and which field groups reach it; `register-post-type`, `register-taxonomy`, `register-field-group` and `add-fields` create them through a modelling provider: UiChemy Custom Fields (built in, `provider: "uichemy"`), ACF or JetEngine. With ONE active it is used; with MORE than one active every write refuses until you pass `provider` - ask the user which one they want their model in rather than choosing, and tell them where the existing model already lives; with NONE active (Custom Fields switched off under Settings > Features, no ACF or JetEngine) it refuses and names the ways forward. Field VALUES are `uichemy-composer/custom-fields`: `list` before you bind (an unknown field name renders empty rather than failing), `get` to read, `update` to write - batched, with `dry_run` and a revert token. Read `uichemy-composer/read-skill` `{ "name": "custom-fields-and-cpt" }` first: the storage rules differ between the providers in places that all fail silently.

When the ask is "what is this site missing", call **`uichemy-composer/theme-builder` with `action: "architecture"`** rather than `list`. `list` reports the templates that exist; `architecture` reports every slot the site HAS, which of them still fall through to the theme, and the exact call that fills each gap.

## How to call an ability - there are TWO levels of nesting

The `execute-ability` envelope has two fixed keys, and which two depends on the endpoint you are connected through: `name` and `arguments` on UiChemy's own endpoint (`/wp-json/uichemy/v2/mcp`), `ability_name` and `parameters` on a generic WordPress MCP adapter (an `mcp-adapter-execute-ability` tool). Use the pair your execute tool's schema declares - never `ability` or `action_parameters` at that level. The examples below use `name` / `arguments`.

Most abilities are then **action routed** *inside* `arguments`: they take an `action` plus that action's own `action_parameters`. So a page call is:

```json
{ "name": "uichemy-composer/page",
  "arguments": {
    "action": "append-section",
    "action_parameters": { "post_id": 123, "label": "Features", "html": "…" }
  } }
```

`action` and `action_parameters` live INSIDE `arguments`. They are never envelope keys.

A few abilities are **not** action routed - `uichemy-composer/read-skill` is one. Their parameters go straight into `arguments`, with no `action` and no `action_parameters`:

```json
{ "name": "uichemy-composer/read-skill",
  "arguments": { "name": "code-to-wordpress" } }
```

Discovery lists each ability's actions, or shows none when it is not action routed. `get-ability-info` returns the exact parameter schema for the action you picked - read that instead of guessing parameter names.

Before telling the user a build is finished, run `uichemy-composer/audit`. Each finding names the ability that fixes it.

SEO lives in head code: a page's `<title>`, `<meta name="description">`, `<link rel="canonical">`, `<meta name="robots">`, `og:*` / `twitter:*` tags and `<script type="application/ld+json">` go in that page's before-`</head>` code (`uichemy-composer/page` `update-page-code`), with site-wide fallbacks in the site head code. UiChemy prints each one once, page over site. `uichemy-composer/seo` audits pages and the whole site and runs site settings, schema templates, redirects and permalinks - read the `improve-seo` skill before any SEO work.

Translations: `uichemy-composer/multilingual`, five actions: `get-settings` (start here), `set-settings`, `get-status`, `get-translations`, `translate` (queue, next / submit, set, review, retranslate). In Code Mode: `Multilingual::getSettings()` and so on. A translation never changes the original. Read the `multilingual` skill before translating.

## Design system

The site design system is one plain CSS block with the id `uichemy-globals`, and it is the source of truth for global tokens. Read it with `uichemy-composer/design-system` (`action: "get"`) before you write section CSS, and reference its `var(--token)` names rather than repeating literal values.

When writing it: custom properties go in `:root {}`, one per line. Group related properties under a plain section comment naming the collection (`/* Colors */`, `/* Spacing */`, `/* Fonts */`); that comment is the only thing that classifies them. Never rename an existing token, because that breaks every `var()` referring to it. Reusable text styles go in `.text-*` classes and components in `.pr-*` classes, after `:root`. No `@layer`, no @-metadata.

Replace the whole block with `action: "set"` (send the complete merged file) or patch it with `action: "patch"` using exact find/replace.
GUIDE;

			return $guide . "\n\n" . self::skills_section();
		}

		/**
		 * Shape the assembled briefing to the SELECTED builder.
		 *
		 * Applied to the whole document, not inside guide(): a sibling plugin may
		 * serve its own briefing block in place of ours (see the Pro build), and
		 * Composer Builder mode has to reach the model whichever text is served.
		 *
		 * In Composer Builder mode a page is one document, so the section-first
		 * intro would teach the wrong model: it is swapped for a document one, and
		 * the Composer Builder rules go in before the design-system section. In
		 * every other mode nothing changes - none of those actions are offered.
		 *
		 * @param string $document The assembled briefing.
		 * @return string
		 */
		private static function for_builder_mode( $document ) {
			$composer = class_exists( 'UiChemy_Builder_Context' )
				&& method_exists( 'UiChemy_Builder_Context', 'is_composer_mode' )
				&& UiChemy_Builder_Context::is_composer_mode();

			if ( ! $composer || '' === $document ) {
				return $document;
			}

			// Call names written for sections (update-page-code, page_before_head)
			// become the document actions before the mode notes go in - those
			// notes name both vocabularies on purpose.
			$document = UiChemy_Builder_Context::for_mode( $document );

			$intro = "This WordPress site builds with the **UiChemy Composer Builder**: where each page is ONE document of HTML, CSS and JS that the user edits in the Composer Builder Editor. Read \"Composer Builder mode\" below before anything else - where another part of this briefing describes building a page in pieces, that section wins.";

			// The stock intro describes one Composer widget per section.
			$intro_start = strpos( $document, 'This WordPress site is powered by' );
			$intro_end   = strpos( $document, 'Apart from widget scoped code:' );
			if ( false !== $intro_start && false !== $intro_end && $intro_end > $intro_start ) {
				$document = substr( $document, 0, $intro_start ) . $intro . "\n\n" . str_replace( 'Apart from widget scoped code:', 'Apart from the page document:', substr( $document, $intro_end ) );
			} else {
				// Some other briefing: put the note straight under its title.
				$eol      = strpos( $document, "\n" );
				$document = false === $eol
					? $intro . "\n\n" . $document
					: substr( $document, 0, $eol + 1 ) . "\n" . $intro . "\n" . substr( $document, $eol + 1 );
			}

			$section = self::composer_mode_section();
			$at      = strpos( $document, "## Design system\n" );

			return false === $at
				? $document . "\n\n" . $section
				: substr( $document, 0, $at ) . $section . "\n\n" . substr( $document, $at );
		}

		/**
		 * Text in Composer Builder terms when that mode is selected.
		 *
		 * @param string $text Text written for sections.
		 * @return string
		 */
		private static function mode_text( $text ) {
			return class_exists( 'UiChemy_Builder_Context' ) ? UiChemy_Builder_Context::for_mode( $text ) : $text;
		}

		/**
		 * The Composer Builder rules, served in Composer Builder mode only.
		 *
		 * @return string Markdown.
		 */
		private static function composer_mode_section() {
			return <<<'SECTION'
## Composer Builder mode

**This site builds with the UiChemy Composer Builder** (`describe-site` reports `platform.builder: "composer"`). Every page is **one document** - `html`, `css`, `js`, `head_code` (before `</head>`), `body_end_code` (before `</body>`) - and the whole page lives in it: its markup, its styles, its scripts, page-wide effects and scroll timelines.
- `uichemy-composer/page` / `post` offer: `list`, `grep`, `create`, `update`, `get-code`, `set-code`, `patch-code`.
- `create` takes the WHOLE page's code in one call: plan the regions, generate them all, then send the page once. Only a page too large for one call is finished with `patch-code` - one call per field, several regions at a time, anchored on code that stays (in `html`, `</main>`). With `post_id`, `create` converts an existing page (a page another builder owns needs `confirm: true` - ask the user first).
- `get-code` before every edit - it returns the code and a `hash`; pass that back as `expected_hash` on `set-code` / `patch-code`.
- `patch-code` for small find/replace edits; `set-code` to replace whole parts. To add a block, put its markup into `html`.
- Publish, rename or set the page template with `action: "update"`.
- Header, footer and single templates: `uichemy-composer/theme-builder` `action: "create"` - it builds them as documents too - then edit them with `uichemy-composer/post` by `post_id`.
- Read the matching skill as usual: where a step differs here, the skill gives its Composer Builder version - the build skills plan the page as regions of the ONE document.
- Animation: the page has ONE `uichemy_controller_bridge` declaration, first in its `js`, shared by every region - never one per region.
- Without `unfiltered_html`, `js` is not stored and `html` is filtered - every write reports this under `stripped`.
SECTION;
		}

		/**
		 * Render the Skills section from the registry.
		 *
		 * Public because a sibling plugin may serve its own briefing in place of
		 * this one (see the Pro build) and still needs THIS list: it is generated
		 * from UiChemy_Skills, so a copy frozen into another document would start
		 * advertising skills that `read-skill` no longer serves. Exposing the
		 * renderer keeps one source for the list however many briefings exist.
		 *
		 * @return string Markdown, or '' when no skills are registered.
		 */
		public static function skills_section() {
			if ( ! class_exists( 'UiChemy_Skills' ) ) {
				return '';
			}

			$skills = UiChemy_Skills::index();
			if ( empty( $skills ) ) {
				return '';
			}

			$lines = array(
				'## Skills:',
				'',
				'A skill is the build PROCESS for one kind of job. Read the matching one with `'
					. UiChemy_Skills::ABILITY_NAME . '` BEFORE you plan or call any building ability - not after, and not only when you feel stuck.',
				'',
				'Call it as `' . UiChemy_Skills::ABILITY_NAME . '` with `name: "<skill-name>"`, using a name exactly as listed below. Add `part: "<part-name>"` to load one of a skill\'s extra documents once you have its main body.',
				'',
				'Match on the user\'s intent, without being asked. If more than one looks close, read the one whose description names what the user actually supplied (a design URL, their own code, or only a description). If none matches, say so rather than inventing a process.',
				'',
				'Keep this list, and any skill you have read, in memory for the whole task - including across a context compaction. If you lose it, re-read this briefing with `' . self::ABILITY_NAME . '`.',
				'',
			);

			foreach ( $skills as $skill ) {
				$lines[] = sprintf(
					'- %s: %s',
					isset( $skill['name'] ) ? (string) $skill['name'] : '',
					isset( $skill['description'] ) ? (string) $skill['description'] : ''
				);
				$lines[] = '';
			}

			return rtrim( implode( "\n", $lines ) );
		}
	}
}
