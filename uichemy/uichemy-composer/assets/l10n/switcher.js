/**
 * UiChemy Multilingual: language switch without a page reload (soft navigation).
 *
 * Loaded only on pages that exist in two or more languages (Uich_L10n_Soft_Switch), whether or
 * not they print hreflang links (a noindex page prints none): the page's versions come from the
 * page data (`alts`). A click on a link to one of the page's versions (any switcher, any markup)
 * fetches that real address and merges it into the live page instead of reloading:
 *   - three-way merge: the server HTML of the current address (base) against the new one; only
 *     what differs between the two is written into the live page (text, attributes, classes), so
 *     what other scripts did to the page (widgets, sliders, menus, bound events) stays;
 *   - where the markup itself differs, the element's content is replaced (events bound inside
 *     it are lost), unless it holds scripts, forms, frames, media or builder widgets: then the
 *     browser loads the page; a frame keeps its document, its `src` and `title` follow;
 *   - head: title, canonical, hreflang, description, robots, Open Graph, Twitter, JSON-LD are
 *     replaced; stylesheets the new page has are added (and loaded) before the merge, the old
 *     page's own ones removed after it; `<html>` lang/dir/class follow;
 *   - pushState to the real address; Back/Forward switch the same way; `window.uichL10n.go(url,
 *     'replace')` switches the same way without a new history entry (browser language rule);
 *   - the choice is remembered in the `uich_l10n_lang` cookie (1 year, SameSite=Lax) and this
 *     tab's sessionStorage, on every click on a language link, also with the soft switch off
 *     (data `soft` false: the script is then here only to record the choice for detect.js);
 *   - after a switch the new title is read out (polite live region), focus lost with replaced
 *     markup goes to the link of the language now shown, a link's #part is scrolled to;
 *   - `uich:l10n:swapped` { lang, url } is dispatched on document after each switch, and a
 *     `resize` on window so layouts measure the new texts.
 * A switch between a left-to-right and a right-to-left language happens in place too (`dir`,
 * `-rtl` stylesheets), except where scripts placed things for the old direction: the page has
 * a slider, carousel or script-laid grid (LAYOUT), or after the flip the page is wider than the
 * window. Then it is a normal page load. Page data `flip` false: always a normal page load.
 * Normal navigation instead when: fetch fails, not 200, not HTML, a redirect, code printed in
 * the page's language on either side (`#uich-l10n-code`, Uich_L10n_Js_Front), a script the page
 * does not have (the browser language script excepted), content this address does not render
 * the same twice where the new page changes it (a random order), the new page is a hard page (data `hard`, `<body data-uich-l10n-hard-switch>`,
 * WooCommerce's cart, checkout and account body classes),
 * modifier keys, another target, or anything throws. Plain JS, no build, no jQuery.
 */
( function () {
	'use strict';
	const D = document;
	const W = window;
	const H = W.history;
	if ( ! W.fetch || ! W.DOMParser || ! H.pushState || ! W.Map || ! D.head ) {
		return;
	}
	const ID = 'uich-l10n-soft';
	const SEO = 'meta[name="description"],meta[name="robots"],meta[property^="og:"],meta[name^="twitter:"],meta[property^="article:"],meta[property^="product:"],link[rel="canonical"],link[rel="alternate"][hreflang],link[rel="prev"],link[rel="next"],link[rel="shortlink"],script[type="application/ld+json"]';
	const RISKY = 'script,iframe,form,video,audio,canvas,object,embed,[data-widget_type],[data-element_type],.swiper,.slick-slider';
	const WHOLE = /^(STYLE|TEXTAREA|TITLE|NOSCRIPT)$/;
	const LEAF = /^(VIDEO|AUDIO|CANVAS|OBJECT|EMBED|TEMPLATE)$/;
	// A frame's own document is not merged: only these attributes follow (a video player's `hl=`).
	const FRAME = /^(src|title|lang)$/i;
	const LAYOUT = '.swiper,.swiper-container,.slick-slider,.owl-carousel,.flickity-enabled,.splide,.glide,[class*="isotope"],[data-isotope],[data-masonry],.masonry,.elementor-motion-effects-element';
	const cache = new Map();
	let cfg = read( D );
	let at = norm( location.href );
	let busy = false;
	let queued = null;
	let gen = 0;
	let hovered = null;
	if ( ! cfg ) {
		return;
	}

	function read( doc ) {
		const el = doc.getElementById( ID );
		try {
			return el ? JSON.parse( el.textContent ) : null;
		} catch ( e ) {
			return null;
		}
	}

	function norm( href ) {
		try {
			const u = new URL( href, location.href );
			u.hash = '';
			return u.href;
		} catch ( e ) {
			return '';
		}
	}

	// The page's versions on this site: URL => BCP 47 tag. From the page data (`alts`, code => URL),
	// which a noindex page carries too; the hreflang links (x-default left out) only without it.
	function alternates() {
		const out = {};
		// This site's addresses only: another domain (a language on its own domain) is a normal
		// page load, as fetch() could not read it.
		const add = ( url, tag ) => {
			if ( tag && 'x-default' !== tag && 0 === url.indexOf( location.origin + '/' ) ) {
				out[ url ] = tag;
			}
		};
		if ( cfg.alts && 'object' === typeof cfg.alts && cfg.langs ) {
			Object.keys( cfg.langs ).forEach( ( tag ) => {
				const c = cfg.langs[ tag ];
				if ( Object.prototype.hasOwnProperty.call( cfg.alts, c ) ) {
					add( norm( String( cfg.alts[ c ] ) ), tag );
				}
			} );
			return out;
		}
		D.head.querySelectorAll( 'link[rel="alternate"][hreflang]' ).forEach( ( l ) => add( norm( l.getAttribute( 'href' ) ), l.getAttribute( 'hreflang' ) ) );
		return out;
	}

	function code( tag ) {
		return tag && cfg.langs && Object.prototype.hasOwnProperty.call( cfg.langs, tag ) ? cfg.langs[ tag ] : '';
	}

	function link( e ) {
		const a = e.target && e.target.closest ? e.target.closest( 'a[href]' ) : null;
		return a && 'string' === typeof a.href ? a : null;
	}

	// { url, lang } when the link goes to this page in another language.
	function target( a ) {
		const url = norm( a.href );
		const tag = alternates()[ url ];
		// While a switch loads, the page's own address is a target too (the visitor changed their mind).
		return tag && ( busy || url !== norm( location.href ) ) ? { url, lang: code( tag ) || a.getAttribute( 'data-lang' ) || tag } : null;
	}

	// A page switched with a normal navigation: the page data, the body attribute, or one of
	// WooCommerce's cart, checkout and account pages (its body classes).
	function hard( doc, data ) {
		const b = doc.body;
		return ! data || !! data.hard || ! b || b.hasAttribute( 'data-uich-l10n-hard-switch' ) || /(^|\s)woocommerce-(cart|checkout|account)(\s|$)/.test( b.className || '' );
	}

	// An address with a query string switches with a normal navigation: fetching it again in the
	// background (a hover prefetch, a soft switch) would repeat what the query asked for, such as
	// WooCommerce's `?add-to-cart=ID` adding the product once more.
	function soft() {
		return false !== cfg.soft && ! location.search && ! hard( D, cfg );
	}

	// push: true = new history entry, 'replace' = replace this one, false = Back/Forward (none).
	function record( url, push ) {
		H[ 'replace' === push ? 'replaceState' : 'pushState' ]( { uichL10n: 1 }, '', url );
	}

	// The visitor's choice: cookie (1 year) and this tab's memory (when cookies are blocked).
	function remember( lang ) {
		if ( ! lang || ! cfg.langs || -1 === Object.keys( cfg.langs ).map( ( k ) => cfg.langs[ k ] ).indexOf( lang ) ) {
			return;
		}
		try {
			D.cookie = 'uich_l10n_lang=' + encodeURIComponent( lang ) + '; path=/; max-age=31536000; SameSite=Lax' + ( 'https:' === location.protocol ? '; Secure' : '' );
		} catch ( e ) {}
		try {
			W.sessionStorage.setItem( 'uich_l10n_lang', lang );
		} catch ( e ) {}
	}

	// pre: a hover or focus prefetch. A page view starts no translation (on-demand.js asks for it
	// after a full load), so a prefetched page is used as it is.
	function load( url, pre ) {
		let p = cache.get( url );
		if ( p ) {
			cache.delete( url );
			cache.set( url, p );
			return p;
		}
		// X-Uich-L10n-Swap marks the request; the server answers with the HTML of a visit.
		const ctl = W.AbortController ? new AbortController() : null;
		const timer = ctl ? setTimeout( () => ctl.abort(), 8000 ) : 0;
		p = fetch( url, { credentials: 'same-origin', headers: { 'X-Uich-L10n-Swap': pre ? 'prefetch' : '1' }, signal: ctl ? ctl.signal : undefined } )
			.then( ( res ) => {
				clearTimeout( timer );
				const type = res.headers.get( 'content-type' ) || '';
				if ( ! res.ok || -1 === type.indexOf( 'text/html' ) || ( res.redirected && norm( res.url ) !== url ) ) {
					throw new Error( 'not a page' );
				}
				return res.text();
			} )
			.then( ( html ) => new DOMParser().parseFromString( html, 'text/html' ) );
		p.catch( () => cache.delete( url ) );
		cache.set( url, p );
		while ( cache.size > 6 ) {
			cache.delete( cache.keys().next().value );
		}
		return p;
	}

	function toks( v ) {
		return ( v || '' ).split( /\s+/ ).filter( Boolean );
	}

	// Write into L what differs between B (old server HTML) and N (new server HTML), only where L
	// still holds B's value: a value that differs between two renders of the same address (random
	// ids, nonces) or that a script changed is left alone.
	function attrs( L, B, N, only ) {
		const names = new Set();
		[ B, N ].forEach( ( x ) => {
			for ( let i = 0; i < x.attributes.length; i++ ) {
				names.add( x.attributes[ i ].name );
			}
		} );
		names.forEach( ( name ) => {
			if ( /^on/i.test( name ) || ( only && ! only.test( name ) ) ) {
				return;
			}
			const b = B.getAttribute( name );
			const n = N.getAttribute( name );
			if ( b === n ) {
				return;
			}
			if ( 'class' === name ) {
				const bt = toks( b );
				const nt = toks( n );
				const gone = bt.filter( ( t ) => -1 === nt.indexOf( t ) );
				const stable = gone.every( ( t ) => L.classList.contains( t ) );
				if ( stable ) {
					gone.forEach( ( t ) => L.classList.remove( t ) );
					nt.forEach( ( t ) => -1 === bt.indexOf( t ) && L.classList.add( t ) );
				}
			} else if ( L.getAttribute( name ) !== b ) {
				return;
			} else if ( null === n ) {
				L.removeAttribute( name );
			} else {
				L.setAttribute( name, n );
			}
		} );
	}

	// Children that make the markup: elements and text (scripts are handled apart, see scripts()).
	function kids( x ) {
		return Array.prototype.filter.call( x.childNodes, ( c ) => ( 1 === c.nodeType && 'SCRIPT' !== c.nodeName ) || ( 3 === c.nodeType && /\S/.test( c.data ) ) );
	}

	function shape( a, b ) {
		return a.length === b.length && a.every( ( c, i ) => c.nodeType === b[ i ].nodeType && c.nodeName === b[ i ].nodeName );
	}

	function risky( el ) {
		return 1 === el.nodeType && ( el.matches( RISKY ) || !! el.querySelector( RISKY ) );
	}

	// The markup differs: replace L's content with N's, when that is safe.
	function redo( L, N, root ) {
		if ( root || risky( L ) || risky( N ) ) {
			throw new Error( 'structure' );
		}
		const fresh = Array.prototype.map.call( N.childNodes, ( c ) => D.importNode( c, true ) );
		// Inline event handlers are not copied, as attrs() never writes them either.
		fresh.forEach( ( c ) => {
			if ( 1 === c.nodeType ) {
				[ c, ...c.querySelectorAll( '*' ) ].forEach( ( el ) => {
					Array.prototype.slice.call( el.attributes ).forEach( ( a ) => /^on/i.test( a.name ) && el.removeAttribute( a.name ) );
				} );
			}
		} );
		L.replaceChildren( ...fresh );
	}

	// Inline scripts with an id: data (JSON) is updated; WordPress's data scripts
	// (wp_localize_script `-js-extra`, wp_set_script_translations `-js-translations`) run again
	// when new or changed. Other scripts never run twice.
	function scripts( B, N ) {
		// JSON-LD in the body without an id (WooCommerce's footer breadcrumb and product data): by
		// position, when the three pages have the same number of them.
		const ld = ( doc ) => Array.prototype.filter.call( doc.querySelectorAll( 'script[type="application/ld+json"]:not([id])' ), ( x ) => ! x.closest( 'head' ) );
		const lb = ld( B );
		const ln = ld( N );
		const ll = ld( D );
		if ( lb.length === ln.length && ln.length === ll.length ) {
			ln.forEach( ( n, i ) => {
				if ( lb[ i ].textContent !== n.textContent ) {
					ll[ i ].textContent = n.textContent;
				}
			} );
		}
		N.querySelectorAll( 'script[id]:not([src])' ).forEach( ( n ) => {
			if ( n.closest( 'head' ) && ! /json/.test( n.type || '' ) && ! /-js-(extra|translations)$/.test( n.id ) ) {
				return;
			}
			const b = B.getElementById( n.id );
			if ( b && b.textContent === n.textContent ) {
				return;
			}
			const l = D.getElementById( n.id );
			if ( /json/.test( n.type || '' ) ) {
				if ( l ) {
					l.textContent = n.textContent;
				}
			} else if ( /-js-(extra|translations)$/.test( n.id ) ) {
				const s = D.createElement( 'script' );
				Array.prototype.forEach.call( n.attributes, ( a ) => s.setAttribute( a.name, a.value ) );
				s.text = n.textContent;
				if ( l ) {
					l.replaceWith( s );
				} else {
					D.body.appendChild( s );
				}
			}
		} );
	}

	function morph( L, B, N, root ) {
		const tag = B.nodeName;
		if ( B.isEqualNode( N ) || LEAF.test( tag ) ) {
			return;
		}
		attrs( L, B, N, 'IFRAME' === tag ? FRAME : null );
		if ( 'IFRAME' === tag ) {
			return;
		}
		if ( WHOLE.test( tag ) ) {
			if ( B.textContent !== N.textContent ) {
				L.textContent = N.textContent;
			}
			return;
		}
		const bk = kids( B );
		const nk = kids( N );
		if ( ! shape( bk, nk ) ) {
			return redo( L, N, root );
		}
		const lk = kids( L );
		let j = 0;
		for ( let i = 0; i < bk.length; i++ ) {
			const b = bk[ i ];
			const n = nk[ i ];
			if ( 3 === b.nodeType ) {
				const l = lk[ j ];
				if ( l && 3 === l.nodeType ) {
					j++;
					if ( b.data !== n.data ) {
						if ( l.data !== b.data ) {
							// The live text is not this address's server text, and the new page changes
							// it: content the server does not render the same twice (a random order,
							// e.g. related products) or text a script rewrote. A merge would leave the
							// old language there: load the page instead.
							throw new Error( 'not reproducible' );
						}
						l.data = n.data;
					}
				} else if ( b.data !== n.data ) {
					return redo( L, N, root );
				}
				continue;
			}
			// Elements: the live page may hold extra nodes other scripts added; skip them. Same tag
			// and id; else same tag and first class (an id made fresh on every render).
			const end = Math.min( lk.length, j + 12 );
			const same = ( c ) => 1 === c.nodeType && c.nodeName === b.nodeName;
			let k = b.id ? j : end;
			while ( k < end && ! ( same( lk[ k ] ) && lk[ k ].id === b.id ) ) {
				k++;
			}
			if ( k >= end ) {
				const cls = toks( b.getAttribute( 'class' ) )[ 0 ];
				k = j;
				while ( k < end && ! ( same( lk[ k ] ) && !! lk[ k ].id === !! b.id && toks( lk[ k ].getAttribute( 'class' ) )[ 0 ] === cls ) ) {
					k++;
				}
			}
			const l = k < end ? lk[ k ] : null;
			if ( ! l ) {
				if ( ! b.isEqualNode( n ) ) {
					return redo( L, N, root );
				}
				continue;
			}
			j = k + 1;
			morph( l, b, n, false );
		}
	}

	// Text that scripts built from their (now re-run) translated data: build it again.
	function rebuild() {
		const $ = W.jQuery;
		if ( $ && W.wc_single_product_params && D.getElementById( 'rating' ) ) {
			$( '#respond p.stars' ).remove();
			$( '#rating' ).trigger( 'init' );
		}
	}

	function sheets( doc ) {
		return Array.prototype.map.call( doc.head.querySelectorAll( 'link[rel~="stylesheet"],style' ), ( el ) => [
			'LINK' === el.nodeName ? 'l' + norm( el.getAttribute( 'href' ) ) : 's' + ( el.id ? '#' + el.id : el.textContent ),
			el,
		] );
	}

	// Add the new page's stylesheets (resolves once they loaded); returns the old page's own ones.
	function styles( B, N ) {
		const live = new Map( sheets( D ) );
		const base = new Map( sheets( B ) );
		const next = new Map( sheets( N ) );
		const wait = [];
		let prev = null;
		next.forEach( ( el, key ) => {
			let l = live.get( key );
			if ( l ) {
				if ( 'STYLE' === el.nodeName && base.has( key ) && base.get( key ).textContent !== el.textContent ) {
					l.textContent = el.textContent;
				}
			} else {
				l = D.importNode( el, true );
				if ( prev ) {
					prev.after( l );
				} else {
					D.head.insertBefore( l, live.size ? live.values().next().value : null );
				}
				if ( 'LINK' === l.nodeName ) {
					wait.push( new Promise( ( ok ) => {
						l.onload = l.onerror = ok;
						setTimeout( ok, 3000 );
					} ) );
				}
			}
			prev = l;
		} );
		const drop = [];
		live.forEach( ( el, key ) => base.has( key ) && ! next.has( key ) && drop.push( el ) );
		return Promise.all( wait ).then( () => drop );
	}

	function dir( doc ) {
		return ( doc.documentElement.getAttribute( 'dir' ) || 'ltr' ).toLowerCase();
	}

	function head( N ) {
		const old = D.head.querySelectorAll( SEO );
		const anchor = old.length ? old[ 0 ] : null;
		N.head.querySelectorAll( SEO ).forEach( ( el ) => D.head.insertBefore( D.importNode( el, true ), anchor ) );
		old.forEach( ( el ) => el.remove() );
	}

	function swap( B, N, url, push, hash, mine ) {
		const next = read( N );
		if ( hard( N, next ) ) {
			throw new Error( 'hard' );
		}
		// Left-to-right <-> right-to-left: positions scripts computed (sliders, script-laid grids)
		// would stay mirrored wrong, so such a page is laid out again by the browser.
		const flip = dir( D ) !== dir( N );
		if ( flip && ( ! cfg.flip || D.querySelector( LAYOUT ) ) ) {
			throw new Error( 'direction' );
		}
		const wide = () => D.documentElement.scrollWidth > D.documentElement.clientWidth + 1;
		const wasWide = flip && wide();
		// Every script the new page loads must be here already (nothing new to start). The browser
		// language script is the exception: it acts on arrival only, and this switch is the
		// visitor's own choice (secondary -> default language stays in place).
		const have = new Set( Array.prototype.map.call( D.querySelectorAll( 'script[src]' ), ( s ) => norm( s.getAttribute( 'src' ) ) ) );
		N.querySelectorAll( 'script[src]' ).forEach( ( s ) => {
			if ( ! have.has( norm( s.getAttribute( 'src' ) ) ) && 'uich-l10n-detect-js' !== s.id ) {
				throw new Error( 'script' );
			}
		} );
		// Code printed in the page's language (a section's script showing words): it already ran
		// in this language and cannot run again, so either side holding it loads normally.
		if ( D.getElementById( 'uich-l10n-code' ) || N.getElementById( 'uich-l10n-code' ) ) {
			throw new Error( 'code' );
		}
		const sel = cfg.root || 'body';
		const L = D.querySelector( sel );
		const b = B.querySelector( sel );
		const n = N.querySelector( sel );
		if ( ! L || ! b || ! n ) {
			throw new Error( 'root' );
		}
		return styles( B, N ).then( ( drop ) => {
			const focused = D.activeElement;
			attrs( D.documentElement, B.documentElement, N.documentElement );
			if ( L !== D.body ) {
				attrs( D.body, B.body, N.body );
			}
			morph( L, b, n, true );
			scripts( B, N );
			rebuild();
			head( N );
			D.title = N.title;
			drop.forEach( ( el ) => el.remove() );
			if ( flip && ! wasWide && wide() ) {
				throw new Error( 'direction' ); // Something now sticks out sideways: load the page.
			}
			if ( push && mine === gen ) {
				record( url + ( hash || '' ), push );
			}
			if ( url !== at ) {
				settle( focused, url, push && hash );
			}
			at = url;
			cfg = next;
			cache.set( url, Promise.resolve( N ) );
			remember( next.lang );
			W.dispatchEvent( new Event( 'resize' ) ); // Texts changed length: let layouts measure again.
			D.dispatchEvent( new CustomEvent( 'uich:l10n:swapped', { detail: { lang: next.lang, url } } ) );
		} );
	}

	// After a switch: focus that was in replaced markup goes to the link of the language now shown,
	// screen readers hear the new page's title, and a link's #part is scrolled to.
	function settle( focused, url, hash ) {
		if ( focused && focused !== D.body && ! focused.isConnected ) {
			// A link to the page itself (not a #part such as "Skip to content"), a language link first.
			const all = Array.prototype.filter.call( D.querySelectorAll( 'a[href]' ), ( x ) => ! x.hash && norm( x.href ) === url && x.getClientRects().length );
			const a = all.find( ( x ) => x.hasAttribute( 'hreflang' ) ) || all[ 0 ];
			if ( a ) {
				a.focus( { preventScroll: true } );
			}
		}
		let live = D.getElementById( 'uich-l10n-said' );
		if ( ! live ) {
			live = D.createElement( 'div' );
			live.id = 'uich-l10n-said';
			live.setAttribute( 'aria-live', 'polite' );
			live.setAttribute( 'aria-atomic', 'true' );
			live.style.cssText = 'position:absolute;width:1px;height:1px;margin:-1px;padding:0;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0';
			D.body.appendChild( live );
		}
		live.textContent = D.title;
		if ( hash && hash.length > 1 ) {
			let el = null;
			try {
				el = D.getElementById( decodeURIComponent( hash.slice( 1 ) ) );
			} catch ( e ) {}
			if ( el ) {
				el.scrollIntoView();
			}
		}
	}

	function go( url, push, hash ) {
		if ( busy ) {
			queued = { url, push, hash }; // The last click or Back/Forward wins.
			return;
		}
		busy = true;
		const mine = gen;
		D.documentElement.setAttribute( 'aria-busy', 'true' );
		Promise.all( [ load( at ), load( url ) ] )
			.then( ( r ) => swap( r[ 0 ], r[ 1 ], url, push, hash, mine ) )
			.catch( ( err ) => {
				W.console && console.info( '[UiChemy] language switch: full page load (' + ( err && err.message ) + ')' );
				if ( norm( location.href ) === url ) {
					location.reload();
				} else {
					location[ 'replace' === push ? 'replace' : 'assign' ]( url + ( hash || '' ) );
				}
			} )
			.then( () => {
				busy = false;
				D.documentElement.removeAttribute( 'aria-busy' );
				const q = queued;
				queued = null;
				if ( q ) {
					if ( q.url !== at ) {
						go( q.url, q.push, q.hash );
					} else if ( q.push ) {
						record( q.url + ( q.hash || '' ), q.push );
					}
				}
			} );
	}

	D.addEventListener( 'click', ( e ) => {
		if ( e.defaultPrevented || 0 !== e.button || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey ) {
			return;
		}
		const a = link( e );
		if ( ! a || ( a.target && '_self' !== a.target ) || a.hasAttribute( 'download' ) ) {
			return;
		}
		const t = target( a );
		if ( ! t ) {
			if ( a.origin === location.origin ) {
				remember( code( a.getAttribute( 'hreflang' ) ) || a.getAttribute( 'data-lang' ) );
			}
			return;
		}
		remember( t.lang );
		if ( ! soft() ) {
			return;
		}
		e.preventDefault();
		go( t.url, true, a.hash );
	} );

	// Prefetch on hover / focus: the target and (once) this page's own server HTML.
	function warm( e ) {
		const a = link( e );
		if ( ! a || a === hovered ) {
			return;
		}
		hovered = a;
		const t = target( a );
		if ( t && soft() && ! ( navigator.connection && navigator.connection.saveData ) ) {
			load( at );
			load( t.url, true );
		}
	}
	D.addEventListener( 'pointerover', warm, { passive: true } );
	D.addEventListener( 'focusin', warm );

	// For the browser language rule (detect.js): switch to a URL the way a click would.
	// For translate-on-first-visit (on-demand.js): prime() keeps this page's server HTML now;
	// refresh() later fetches the page again and merges what changed (else reloads).
	W.uichL10n = Object.assign( W.uichL10n || {}, {
		prime() {
			if ( soft() ) {
				load( at );
			}
		},
		refresh() {
			if ( location.search ) {
				return; // Reloading would repeat what the query asked for (`?add-to-cart`): the next visit shows it.
			}
			const url = at;
			const base = cache.get( url );
			if ( busy || ! soft() || ! base ) {
				location.reload();
				return;
			}
			cache.delete( url );
			busy = true;
			Promise.all( [ base, load( url ) ] )
				.then( ( r ) => {
					// Same page as before (a cache still serving it): reloading would only show it again.
					if ( r[ 0 ].body.isEqualNode( r[ 1 ].body ) ) {
						return;
					}
					return swap( r[ 0 ], r[ 1 ], url, false, '', gen );
				} )
				.then( () => {
					// Free only once the merge is done, so a click meanwhile cannot merge alongside it;
					// that click waited in the queue and runs now.
					busy = false;
					const q = queued;
					queued = null;
					if ( q ) {
						if ( q.url !== at ) {
							go( q.url, q.push, q.hash );
						} else if ( q.push ) {
							record( q.url + ( q.hash || '' ), q.push );
						}
					}
				} )
				.catch( () => {
					busy = false;
					location.reload();
				} );
		},
		go( url, push ) {
			const u = norm( url );
			if ( ! u || 0 !== u.indexOf( location.origin + '/' ) ) {
				return; // This site's pages only.
			}
			if ( soft() && alternates()[ u ] ) {
				go( u, push || true );
			} else {
				location[ 'replace' === push ? 'replace' : 'assign' ]( u );
			}
		},
	} );

	H.replaceState( Object.assign( {}, 'object' === typeof H.state && H.state ? H.state : {}, { uichL10n: 1 } ), '' );
	W.addEventListener( 'popstate', ( e ) => {
		gen++; // A switch still loading must not push over the entry the visitor went to.
		const url = norm( location.href );
		if ( url === at ) {
			return;
		}
		// Not our entry, or back to an address with a query string (its reload fallback would repeat it).
		if ( ! e.state || ! e.state.uichL10n || ! soft() ) {
			at = url;
			return;
		}
		go( url, false );
	} );
}() );
