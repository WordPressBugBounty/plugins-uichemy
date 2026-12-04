/**
 * UiChemy Multilingual: the visitor's language on the default language's pages.
 *
 * Loaded only on a default-language page that exists in other languages when the setting is
 * `banner` or `auto` (Uich_L10n_Soft_Switch; the versions come from the page data `alts`, so a
 * noindex page without hreflang links works too). Everything happens in the visitor's browser: the server's
 * page is the same for every visitor and crawler, so page caches need no Vary and nothing is
 * ever redirected on the server.
 *
 *   - crawlers, link previews and audit tools (user agent pattern `bots`) are left alone;
 *   - the language: the visitor's last choice (cookie `uich_l10n_lang`, else this tab's
 *     sessionStorage; switcher.js records it on every language link click, on every language's
 *     pages), else the browser's languages in order (exact tag, then primary subtag); the page's
 *     own language, or a language without a version of this page, means nothing to do;
 *   - `banner`: a small dismissible suggestion in that language, linking to this page in it
 *     (the link switches like any switcher link); closing it stores the page's language as the
 *     visitor's choice, so it does not come back;
 *   - `auto`: switches to that language (without reload when possible), replacing the history
 *     entry so Back does not bounce. When the browser can remember nothing (cookies and
 *     sessionStorage blocked), only on arrival from another site or no page: a visitor who came
 *     from a page of this site has already chosen where to be.
 * Plain JS, no build, no jQuery.
 */
( function () {
	'use strict';
	const D = document;
	const W = window;
	const N = navigator;
	const data = D.getElementById( 'uich-l10n-soft' );
	let cfg = null;
	try {
		cfg = data ? JSON.parse( data.textContent ) : null;
	} catch ( e ) {
		return;
	}
	if ( ! cfg || ! cfg.info || ( 'banner' !== cfg.detect && 'auto' !== cfg.detect ) ) {
		return;
	}
	try {
		if ( new RegExp( cfg.bots || 'bot', 'i' ).test( N.userAgent || '' ) ) {
			return;
		}
	} catch ( e ) {
		return;
	}

	const own = ( o, k ) => !! o && Object.prototype.hasOwnProperty.call( o, k );
	// This page in each language: code => URL (the page data; the hreflang links only without it).
	const alts = {};
	if ( cfg.alts && 'object' === typeof cfg.alts ) {
		Object.keys( cfg.alts ).forEach( ( code ) => {
			alts[ code ] = String( cfg.alts[ code ] );
		} );
	} else {
		D.head.querySelectorAll( 'link[rel="alternate"][hreflang]' ).forEach( ( l ) => {
			const tag = l.getAttribute( 'hreflang' );
			const code = own( cfg.langs, tag ) ? cfg.langs[ tag ] : '';
			if ( code ) {
				alts[ code ] = l.href;
			}
		} );
	}
	const tags = Object.keys( cfg.langs );
	function match( pref ) {
		const p = String( pref || '' ).toLowerCase();
		if ( ! p ) {
			return '';
		}
		let tag = tags.find( ( t ) => t.toLowerCase() === p );
		if ( ! tag ) {
			const primary = p.split( '-' )[ 0 ];
			tag = tags.find( ( t ) => t.toLowerCase().split( '-' )[ 0 ] === primary );
		}
		return tag ? cfg.langs[ tag ] : '';
	}

	// The visitor's last choice: the cookie, else this tab's memory (cookies blocked).
	let saved = '';
	try {
		saved = decodeURIComponent( ( D.cookie.match( /(?:^|;\s*)uich_l10n_lang=([^;]*)/ ) || [] )[ 1 ] || '' );
	} catch ( e ) {}
	if ( ! saved ) {
		try {
			saved = W.sessionStorage.getItem( 'uich_l10n_lang' ) || '';
		} catch ( e ) {}
	}
	// Whether this browser can keep the visitor's choice (a cookie or sessionStorage).
	function memory() {
		try {
			W.sessionStorage.setItem( 'uich_l10n_t', '1' );
			W.sessionStorage.removeItem( 'uich_l10n_t' );
			return true;
		} catch ( e ) {}
		try {
			D.cookie = 'uich_l10n_t=1; path=/; SameSite=Lax';
			const ok = /(?:^|;\s*)uich_l10n_t=1/.test( D.cookie );
			D.cookie = 'uich_l10n_t=; path=/; max-age=0; SameSite=Lax';
			return ok;
		} catch ( e ) {
			return false;
		}
	}
	// Whether the previous page was one of this site's.
	function sameSite() {
		try {
			return !! D.referrer && new URL( D.referrer ).origin === location.origin;
		} catch ( e ) {
			return false;
		}
	}
	let want = '';
	if ( saved ) {
		want = saved;
	} else {
		// The first of the browser's languages this site has: the page's own (nothing to do),
		// or another one with a version of this page.
		const prefs = N.languages && N.languages.length ? N.languages : [ N.language ];
		for ( let i = 0; i < prefs.length; i++ ) {
			const code = match( prefs[ i ] );
			if ( code && ( code === cfg.lang || own( alts, code ) ) ) {
				want = code;
				break;
			}
		}
	}
	if ( ! want || want === cfg.lang || ! own( alts, want ) || ! own( cfg.info, want ) ) {
		return;
	}

	if ( 'auto' === cfg.detect ) {
		if ( ! saved && sameSite() && ! memory() ) {
			return; // Nothing remembered (blocked): the visitor came here from this site, by choice.
		}
		if ( W.uichL10n && W.uichL10n.go ) {
			W.uichL10n.go( alts[ want ], 'replace' );
		} else {
			location.replace( alts[ want ] );
		}
		return;
	}

	const info = cfg.info[ want ];
	const style = D.createElement( 'style' );
	style.textContent = '.uich-l10n-banner{position:fixed;inset-inline-start:16px;bottom:16px;z-index:99991;display:flex;align-items:center;gap:.6em;max-width:calc(100% - 32px);box-sizing:border-box;background:#111827;color:#fff;font:15px/1.4 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;padding:.55em .55em .55em 1em;border-radius:10px;box-shadow:0 6px 20px rgba(0,0,0,.25)}.uich-l10n-banner.is-raised{bottom:auto;top:16px}.admin-bar .uich-l10n-banner.is-raised{top:62px}@media (min-width:783px){.admin-bar .uich-l10n-banner.is-raised{top:48px}}.uich-l10n-banner a{color:#fff;font-weight:700;text-decoration:underline}.uich-l10n-banner button{background:transparent;border:0;color:#fff;font:inherit;font-size:20px;line-height:1;cursor:pointer;padding:.15em .45em;border-radius:6px}.uich-l10n-banner button:hover{background:rgba(255,255,255,.15)}.uich-l10n-banner a:focus-visible,.uich-l10n-banner button:focus-visible{outline:2px solid #93c5fd;outline-offset:2px}@media print{.uich-l10n-banner{display:none}}';
	const box = D.createElement( 'aside' );
	// With a floating switcher (either bottom corner) the banner goes to the top: an RTL banner
	// starts on the right, a narrow screen's banner spans the width, and the switcher's list
	// opens upwards, so at the bottom they would overlap. Below the admin bar for logged-in
	// visitors (46 px high up to 782 px wide, 32 px above).
	box.className = 'uich-l10n-banner' + ( D.querySelector( '.uich-lang-float' ) ? ' is-raised' : '' );
	box.setAttribute( 'lang', info.tag );
	box.setAttribute( 'dir', info.rtl ? 'rtl' : 'ltr' );
	box.setAttribute( 'aria-label', info.text + ' ' + info.name );
	const text = D.createElement( 'span' );
	text.textContent = info.text;
	const link = D.createElement( 'a' );
	link.href = alts[ want ];
	link.setAttribute( 'hreflang', info.tag );
	link.textContent = info.name;
	const close = D.createElement( 'button' );
	close.type = 'button';
	close.setAttribute( 'aria-label', info.close );
	close.textContent = '\u00d7';
	close.addEventListener( 'click', () => {
		try {
			D.cookie = 'uich_l10n_lang=' + encodeURIComponent( cfg.lang ) + '; path=/; max-age=31536000; SameSite=Lax' + ( 'https:' === location.protocol ? '; Secure' : '' );
		} catch ( e ) {}
		try {
			W.sessionStorage.setItem( 'uich_l10n_lang', cfg.lang );
		} catch ( e ) {}
		box.remove();
	} );
	box.append( text, link, close );
	D.head.appendChild( style );
	D.body.insertBefore( box, D.body.firstChild ); // Early in the tab order.
	D.addEventListener( 'uich:l10n:swapped', () => box.remove(), { once: true } );
}() );
