# Page actions for AI (Copy page menu)

**Optional: build it only when the user asks for it, or approves it in step 6 of the Agent Ready playbook (improve-seo, section 9).** Agent Ready works without it.

A "Copy page" button with a menu, placed next to a page title (docs, blog, guides), so visitors can hand the page to their own AI. Four actions, nothing more unless the user asks:

| Action | Does |
|---|---|
| **Copy page** (main button + first item) | Copies the page's Markdown to the clipboard. |
| **View as Markdown** ↗ | Opens the page's `.md` address. |
| **Open in ChatGPT** ↗ | `https://chatgpt.com/?hints=search&q=` + *Read ‹page URL› so I can ask questions about it.* |
| **Open in Claude** ↗ | `https://claude.ai/new?q=` + the same prompt with the **`.md`** address. |

It adds nothing on the server. It reuses Agent Ready's existing `/page.md` addresses: each eligible page has `<link rel="alternate" type="text/markdown" href="….md">` in its head, and the block reads that link. With no link (Agent Ready off, page hidden, excluded, private or draft), the block removes the placeholder, so no broken button shows.

## Before you start

- `AgentReady::listSettings()`: Agent Ready on and `agent_pages.enabled` true. If `enabled` is `false`, ask the owner, then turn it on with `AgentReady::updateSettings(values: {enabled: true})`.
- `AgentReady::getPageMd(post_id: …)` shows what Copy page copies. Fix the page first if it reads badly.
- Tell the user that ChatGPT and Claude can only read a **public** page (not localhost, staging or members-only). Copy page and View as Markdown work everywhere.

## Steps

1. **Install the block once.** If `Platform::getSiteCode()` already contains `data-ai-actions`, skip. Otherwise fill in the two brand paths (see Brand icons) and add the block with `Platform::updateSiteCode(site_before_body: …)`. Change nothing else in it. For one page only, use that page's `body_end_code` instead.
2. **Place the button:** put `<div data-ai-actions></div>` (empty) on the title row, aligned right.
   - One page: in its HTML next to the H1 (`Page::patchCode`).
   - All posts or docs: once in the single template next to `{{ post.title }}` (`ThemeBuilder::list(type: 'single')`, then `Post::patchCode` with its `post_id`).
   - Elementor, Bricks or Gutenberg: an HTML widget or Custom HTML block next to the title.
3. **Match the site.** Read `Memory::readDesignMd()` and the page or template CSS. Use the site's font, colours, border and radius, like its secondary buttons. If the site defines none, choose a clean neutral style yourself. Set the menu colours in the site CSS (again for dark mode if the site has one): `.ai-actions { --ai-actions-bg: #fff; --ai-actions-fg: #111; }`. Restyle with `.ai-actions__main`, `__more`, `__menu`, `__item` and `__icon`. Never change the script.
4. **Check as a visitor.** The button shows and changes to "Copied". The menu opens fully on screen (desktop and phone) with four items, each with its icon and the three new-tab items with ↗ on the label line. Escape, a click outside and the arrow keys work. View as Markdown opens the `.md`, and both chat links carry the page address.

## Icons

- Every item keeps an icon. Copy page and View as Markdown use line icons in `currentColor`; you may swap them for the site's own set (16 px).
- New-tab items show ↗ on the same line as the label, and screen readers hear "opens in a new tab". Keep both when restyling.

### Brand icons (fill in before installing)

Replace `OPENAI_PATH` and `CLAUDE_PATH` in the block with the `d` value of each official mark's `<path>`, so you never draw a look-alike:

- **ChatGPT, the OpenAI Blossom:** <https://cdn.jsdelivr.net/npm/simple-icons@15/icons/openai.svg> (Simple Icons, taken from [openai.com/brand](https://openai.com/brand/)). OpenAI's rules: use it only for links to OpenAI services, exactly as provided, **no added colours**, never more prominent than the site's brand. The block keeps it in the menu's text colour.
- **Claude:** <https://cdn.jsdelivr.net/npm/simple-icons/icons/claude.svg> (Simple Icons, taken from [claude.ai](https://claude.ai)). It is shown in Claude's colour `#D97757`.
- Never recolour, outline, crop or redraw either mark. The official logo files are on each brand page; OpenAI asks you to accept its usage terms before downloading, which is the owner's decision.

## Rules

- Never hard-code or build a `.md` address; the block reads the head link.
- Never paste the Markdown into the page. Copy page fetches it on click.
- No libraries and no external requests at runtime.
- ChatGPT gets the page URL (it browses with search); Claude gets the `.md` URL. Don't swap them.
- Copying needs HTTPS and a real click. The block falls back to the older copy command, and otherwise shows "Copy failed".

## The block

```html
<style>
.ai-actions{position:relative;display:inline-flex;font:inherit;font-size:14px;line-height:1.2}
.ai-actions__main,.ai-actions__more{display:inline-flex;align-items:center;gap:6px;padding:7px 12px;border:1px solid color-mix(in srgb,currentColor 18%,transparent);background:transparent;color:inherit;font:inherit;cursor:pointer}
.ai-actions__main{border-radius:10px 0 0 10px}
.ai-actions__more{border-left:0;border-radius:0 10px 10px 0;padding:7px 9px}
.ai-actions__main:hover,.ai-actions__more:hover,.ai-actions__item:hover,.ai-actions__item:focus-visible{background:color-mix(in srgb,currentColor 7%,transparent);outline:none}
.ai-actions__menu{position:absolute;top:calc(100% + 6px);right:0;z-index:50;min-width:260px;max-width:calc(100vw - 24px);margin:0;padding:6px;list-style:none;border:1px solid color-mix(in srgb,currentColor 14%,transparent);border-radius:12px;background:var(--ai-actions-bg,#fff);color:var(--ai-actions-fg,#18181b);box-shadow:0 10px 30px rgba(0,0,0,.12)}
.ai-actions__menu[hidden]{display:none}
/* beats theme and page link rules (e.g. .page .content a) so the items keep the menu colour */
.ai-actions .ai-actions__menu a.ai-actions__item,.ai-actions .ai-actions__menu a.ai-actions__item:hover,.ai-actions .ai-actions__menu a.ai-actions__item:visited{color:inherit;text-decoration:none}
.ai-actions__item{display:flex;align-items:center;gap:10px;width:100%;padding:8px 10px;border:0;border-radius:8px;background:none;color:inherit;font:inherit;text-align:left;text-decoration:none;cursor:pointer}
.ai-actions__icon{display:grid;place-items:center;flex:none;width:32px;height:32px;border:1px solid color-mix(in srgb,currentColor 14%,transparent);border-radius:8px}
.ai-actions__text{display:flex;flex-direction:column;gap:2px;min-width:0}
.ai-actions__text small{opacity:.65;font-size:12px}
.ai-actions__title{display:inline-flex;align-items:center;gap:4px;white-space:nowrap}
.ai-actions__ext{display:inline-flex;opacity:.6}
.ai-actions svg{display:block;flex:none;width:16px;height:16px;fill:none;stroke:currentColor;stroke-width:1.75;stroke-linecap:round;stroke-linejoin:round}
.ai-actions__ext svg{width:12px;height:12px}
/* Brand marks: filled; OpenAI always in the text colour (no added colours), Claude in its brand colour. */
.ai-actions svg.ai-actions__brand{fill:currentColor;stroke:none}
.ai-actions .ai-actions__icon svg.ai-actions__brand--openai{color:var(--ai-actions-fg,#18181b)}
.ai-actions .ai-actions__icon svg.ai-actions__brand--claude{color:#D97757}
</style>
<script>
(function () {
  // Page actions for AI: copy this page's Markdown, open it, or ask ChatGPT / Claude about it.
  // Fills every <div data-ai-actions></div>. Needs the page's Markdown copy (UiChemy Agent Ready),
  // which the page advertises as <link rel="alternate" type="text/markdown">; without it the
  // placeholder is removed, so nothing broken is ever shown.
  function init() {
    var link = document.querySelector('link[rel="alternate"][type="text/markdown"]');
    var spots = document.querySelectorAll('[data-ai-actions]');
    if (!spots.length) return;
    if (!link) { spots.forEach(function (s) { s.remove(); }); return; }
    var md = link.href;
    var page = location.origin + location.pathname;
    var ask = function (url) { return 'Read ' + url + ' so I can ask questions about it.'; };
    var mdText = null; // fetched once, reused

    function getMd() {
      if (!mdText) {
        mdText = fetch(md, { credentials: 'omit' }).then(function (r) {
          if (!r.ok) throw new Error('HTTP ' + r.status);
          return r.text();
        });
        mdText.catch(function () { mdText = null; });
      }
      return mdText;
    }
    function legacyCopy(t) { // last resort for browsers that refuse the clipboard API
      var ta = document.createElement('textarea');
      ta.value = t; ta.setAttribute('readonly', '');
      ta.style.cssText = 'position:fixed;top:0;left:0;opacity:0';
      document.body.appendChild(ta); ta.select();
      var ok = false; try { ok = document.execCommand('copy'); } catch (e) {}
      ta.remove();
      if (!ok) throw new Error('copy refused');
    }
    function copy(btn) {
      var label = btn.querySelector('[data-label]') || btn;
      var old = label.textContent;
      var done = function (ok) {
        label.textContent = ok ? 'Copied' : 'Copy failed';
        setTimeout(function () { label.textContent = old; }, 2000);
      };
      // ClipboardItem with a promise keeps the click "user activation" while the text loads (Safari needs this).
      if (window.ClipboardItem && navigator.clipboard && navigator.clipboard.write) {
        var blob = getMd().then(function (t) { return new Blob([t], { type: 'text/plain' }); });
        navigator.clipboard.write([new ClipboardItem({ 'text/plain': blob })]).then(function () { done(true); }, function () {
          getMd().then(legacyCopy).then(function () { done(true); }, function () { done(false); });
        });
      } else {
        getMd().then(legacyCopy).then(function () { done(true); }, function () { done(false); });
      }
    }

    var svg = function (d) { return '<svg viewBox="0 0 24 24" aria-hidden="true">' + d + '</svg>'; };
    var brand = function (name, d) { // falls back to a plain chat icon until the real path is filled in
      if (/_PATH$/.test(d)) return svg('<path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12z"/>');
      return '<svg class="ai-actions__brand ai-actions__brand--' + name + '" viewBox="0 0 24 24" aria-hidden="true"><path d="' + d + '"/></svg>'; };
    var icons = {
      copy: svg('<rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V6a2 2 0 0 1 2-2h8"/>'),
      md: svg('<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M7 15V9l2.5 3L12 9v6M16 9v6m-2-2 2 2 2-2"/>'),
      openai: brand('openai', 'OPENAI_PATH'), // fill in: see "Brand icons" in the skill
      claude: brand('claude', 'CLAUDE_PATH'),
      ext: svg('<path d="M7 17 17 7M9 7h8v8"/>')
    };
    var items = [
      { act: 'copy', icon: 'copy', title: 'Copy page', note: 'Copy page as Markdown for AI' },
      { href: md, icon: 'md', title: 'View as Markdown', note: 'View this page as plain text' },
      { href: 'https://chatgpt.com/?hints=search&q=' + encodeURIComponent(ask(page)), icon: 'openai', title: 'Open in ChatGPT', note: 'Ask questions about this page' },
      { href: 'https://claude.ai/new?q=' + encodeURIComponent(ask(md)), icon: 'claude', title: 'Open in Claude', note: 'Ask questions about this page' }
    ];

    spots.forEach(function (spot, n) {
      var id = 'ai-actions-menu-' + n;
      spot.className = (spot.className + ' ai-actions').trim();
      spot.innerHTML = '<button type="button" class="ai-actions__main">' + icons.copy + '<span data-label>Copy page</span></button>' +
        '<button type="button" class="ai-actions__more" aria-label="More AI actions" aria-haspopup="menu" aria-expanded="false" aria-controls="' + id + '">' + svg('<path d="m6 9 6 6 6-6"/>') + '</button>' +
        '<ul class="ai-actions__menu" id="' + id + '" role="menu" hidden></ul>';
      var menu = spot.querySelector('ul');
      items.forEach(function (it) {
        var li = document.createElement('li');
        li.setAttribute('role', 'none');
        var el = document.createElement(it.href ? 'a' : 'button');
        el.className = 'ai-actions__item';
        el.setAttribute('role', 'menuitem');
        if (it.href) { el.href = it.href; el.target = '_blank'; el.rel = 'noopener noreferrer'; } else { el.type = 'button'; }
        el.innerHTML = '<span class="ai-actions__icon">' + icons[it.icon] + '</span>' +
          '<span class="ai-actions__text"><span class="ai-actions__title"><span data-label></span>' +
          (it.href ? '<span class="ai-actions__ext" aria-hidden="true">' + icons.ext + '</span>' : '') +
          '</span><small></small></span>';
        if (it.href) el.setAttribute('aria-label', it.title + ' (opens in a new tab)');
        el.querySelector('[data-label]').textContent = it.title;
        el.querySelector('small').textContent = it.note;
        if (it.act === 'copy') el.addEventListener('click', function () { copy(el); });
        el.addEventListener('click', function () { if (!it.act) close(); });
        li.appendChild(el);
        menu.appendChild(li);
      });
      var more = spot.querySelector('.ai-actions__more');
      function open() {
        menu.hidden = false; more.setAttribute('aria-expanded', 'true');
        // Opens to the left of the button; flip to the right when that would leave the screen (e.g. on phones).
        menu.style.left = ''; menu.style.right = '';
        if (menu.getBoundingClientRect().left < 8) { menu.style.left = '0'; menu.style.right = 'auto'; }
        getMd(); menu.querySelector('[role=menuitem]').focus(); }
      function close(focus) { menu.hidden = true; more.setAttribute('aria-expanded', 'false'); if (focus) more.focus(); }
      spot.querySelector('.ai-actions__main').addEventListener('click', function () { copy(this); });
      more.addEventListener('click', function () { menu.hidden ? open() : close(); });
      document.addEventListener('click', function (e) { if (!spot.contains(e.target)) close(); });
      spot.addEventListener('keydown', function (e) {
        var all = [].slice.call(menu.querySelectorAll('[role=menuitem]'));
        var i = all.indexOf(document.activeElement);
        if (e.key === 'Escape' && !menu.hidden) { close(true); }
        else if (!menu.hidden && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
          e.preventDefault();
          all[(i + (e.key === 'ArrowDown' ? 1 : all.length - 1)) % all.length].focus();
        }
      });
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
</script>
```
