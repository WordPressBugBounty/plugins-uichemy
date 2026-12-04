/**
 * UiChemy Multilingual: translate on first visit, from the browser.
 *
 * Loaded on a page that may still be translated on a visit (Uich_L10n_On_Demand); the page HTML
 * is the same for everyone and may be cached. In a browser (crawlers by user agent pattern get
 * nothing) it asks for the page's translation once (`POST` to the route, which checks the
 * visitor and the limits). `waiting`: shows a small polite status message in the page's
 * language, asks the read-only route for the page's state every 6 seconds (at most 3 minutes,
 * paused while the tab is hidden) and, when the translation is done, refreshes the page in place
 * (soft switch) or reloads it; `missing`, or a final error answer (a 4xx such as 404: the page
 * went away), hides it and stops. `done` (a cached copy older than the translation): refreshes
 * once. Anything else: nothing is shown. Plain JS, no build.
 */
( function () {
	'use strict';
	const D = document;
	const W = window;
	const el = D.getElementById( 'uich-l10n-pending' );
	let cfg = null;
	try {
		cfg = el ? JSON.parse( el.textContent ) : null;
	} catch ( e ) {
		return;
	}
	if ( ! cfg || ! cfg.id || ! cfg.rest || ! W.fetch ) {
		return;
	}
	try {
		if ( new RegExp( cfg.bots || 'bot', 'i' ).test( navigator.userAgent || '' ) ) {
			return;
		}
	} catch ( e ) {
		return;
	}
	if ( W.uichL10n && W.uichL10n.prime ) {
		W.uichL10n.prime(); // This page's HTML as it is now, to merge the translation into later.
	}

	let box = null;
	function show() {
		const style = D.createElement( 'style' );
		style.textContent = '.uich-l10n-toast{position:fixed;inset-inline-start:16px;bottom:calc(16px + env(safe-area-inset-bottom,0px));z-index:99991;display:flex;align-items:center;gap:.6em;max-width:calc(100% - 32px);box-sizing:border-box;background:#111827;color:#fff;font:15px/1.4 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;padding:.6em 1em;border-radius:10px;box-shadow:0 6px 20px rgba(0,0,0,.25)}.uich-l10n-toast i{width:14px;height:14px;flex:none;border:2px solid rgba(255,255,255,.35);border-top-color:#fff;border-radius:50%;animation:uich-l10n-spin 1s linear infinite}@keyframes uich-l10n-spin{to{transform:rotate(360deg)}}@media (prefers-reduced-motion:reduce){.uich-l10n-toast i{animation:none}}@media print{.uich-l10n-toast{display:none}}';
		box = D.createElement( 'div' );
		box.className = 'uich-l10n-toast';
		box.setAttribute( 'role', 'status' );
		box.setAttribute( 'aria-live', 'polite' );
		const spin = D.createElement( 'i' );
		spin.setAttribute( 'aria-hidden', 'true' );
		const text = D.createElement( 'span' );
		text.textContent = cfg.text;
		box.append( spin, text );
		D.head.appendChild( style );
		D.body.appendChild( box );
	}
	function hide() {
		if ( box ) {
			box.remove();
		}
	}

	const url = cfg.rest + ( -1 === cfg.rest.indexOf( '?' ) ? '?' : '&' ) + 'id=' + encodeURIComponent( cfg.id ) + '&lang=' + encodeURIComponent( cfg.lang );
	let tries = 0;
	function done() {
		hide();
		// At most one refresh per page and tab: a cache still serving the waiting page must not
		// make it reload again and again.
		const key = 'uich_l10n_od_' + cfg.id + '_' + cfg.lang;
		try {
			if ( W.sessionStorage.getItem( key ) ) {
				return;
			}
			W.sessionStorage.setItem( key, '1' );
		} catch ( e ) {
			// Storage blocked: the tab's name outlives a reload, so it holds the mark instead.
			if ( -1 !== String( W.name ).indexOf( key ) ) {
				return;
			}
			W.name = String( W.name ) + ' ' + key;
		}
		if ( W.uichL10n && W.uichL10n.refresh ) {
			W.uichL10n.refresh();
		} else if ( ! location.search ) {
			location.reload(); // Not with a query string: it would run again (`?add-to-cart`).
		}
	}
	function poll() {
		if ( ++tries > 30 ) {
			hide(); // Taking longer than usual: the next visit shows it.
			return;
		}
		if ( D.hidden ) {
			setTimeout( poll, 6000 ); // A hidden tab waits too, within the same 3 minutes.
			return;
		}
		fetch( url, { credentials: 'omit', cache: 'no-store' } )
			.then( ( r ) => {
				if ( r.ok ) {
					return r.json();
				}
				// A final answer: the page went away or is no longer eligible (404, 400,
				// 403...): stop, no reload. A busy or failing server (408, 429, 5xx) is asked again.
				return r.status >= 400 && r.status < 500 && 408 !== r.status && 429 !== r.status ? { state: 'missing' } : null;
			} )
			.then( ( r ) => {
				if ( r && 'done' === r.state ) {
					done();
				} else if ( r && 'missing' === r.state ) {
					hide(); // No open request any more (not queued, expired, or the page went away): stop.
				} else {
					setTimeout( poll, 6000 );
				}
			} )
			.catch( () => setTimeout( poll, 6000 ) ); // Network error: asked again, within the 30 tries.
	}
	// The ask: the page view wrote nothing (it may come from a page cache).
	fetch( cfg.rest, {
		method: 'POST',
		credentials: 'omit',
		cache: 'no-store',
		headers: { 'Content-Type': 'application/json' },
		body: JSON.stringify( { id: cfg.id, lang: cfg.lang, token: cfg.token || '' } ),
	} )
		.then( ( r ) => ( r.ok ? r.json() : null ) )
		.then( ( r ) => {
			if ( r && 'waiting' === r.state ) {
				show();
				setTimeout( poll, 6000 );
			} else if ( r && 'done' === r.state ) {
				done(); // A cached copy older than the translation: refresh once.
			}
		} )
		.catch( () => {} );
}() );
