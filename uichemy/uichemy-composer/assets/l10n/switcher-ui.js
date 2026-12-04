/**
 * UiChemy Multilingual: keyboard and closing for the dropdown language switcher.
 *
 * The dropdown is a `<details>` element (Uich_L10n_Switcher) and works without this file. With it:
 *   - Escape closes the open dropdown and gives focus back to its summary;
 *   - Arrow Down / Arrow Up open it and move through the languages (wrapping around);
 *   - a click outside, a click on a language, or focus leaving it closes it;
 *   - after a switch without reload (`uich:l10n:swapped`) open dropdowns close;
 *   - the open list starts where its trigger starts (left on left-to-right pages, right on
 *     right-to-left ones); one that would run past the screen's edge is moved back inside it, so a
 *     switcher at the end of a header opens inward.
 * Plain JS, no build, no jQuery.
 */
( function () {
	'use strict';
	const D = document;
	const SEL = 'details.uich-lang-switcher';

	function close( d, focus ) {
		if ( d && d.open ) {
			d.open = false;
			const s = focus ? d.querySelector( 'summary' ) : null;
			if ( s ) {
				s.focus();
			}
		}
	}

	function closest( el, sel ) {
		return el && el.closest ? el.closest( sel ) : null;
	}

	D.addEventListener( 'keydown', ( e ) => {
		const d = closest( e.target, SEL );
		if ( ! d ) {
			return;
		}
		if ( 'Escape' === e.key ) {
			if ( d.open ) {
				e.preventDefault();
				close( d, true );
			}
			return;
		}
		if ( 'ArrowDown' !== e.key && 'ArrowUp' !== e.key ) {
			return;
		}
		const links = Array.prototype.slice.call( d.querySelectorAll( 'ul a' ) );
		if ( ! links.length ) {
			return;
		}
		e.preventDefault();
		d.open = true;
		let i = links.indexOf( D.activeElement );
		if ( 'ArrowDown' === e.key ) {
			i = ( i + 1 ) % links.length;
		} else {
			i = i <= 0 ? links.length - 1 : i - 1;
		}
		links[ i ].focus();
	} );

	D.addEventListener( 'click', ( e ) => {
		D.querySelectorAll( SEL + '[open]' ).forEach( ( d ) => {
			if ( ! d.contains( e.target ) || closest( e.target, 'ul a' ) ) {
				close( d, false );
			}
		} );
	} );

	D.addEventListener( 'focusout', ( e ) => {
		const d = closest( e.target, SEL + '[open]' );
		if ( d && e.relatedTarget && ! d.contains( e.relatedTarget ) ) {
			close( d, false );
		}
	} );

	// `toggle` does not bubble: listen in the capture phase.
	D.addEventListener( 'toggle', ( e ) => {
		const d = e.target;
		if ( ! d || ! d.matches || ! d.matches( SEL ) ) {
			return;
		}
		const ul = d.querySelector( 'ul' );
		if ( ! ul ) {
			return;
		}
		ul.style.transform = '';
		if ( ! d.open ) {
			return;
		}
		const gap = 8;
		const box = ul.getBoundingClientRect();
		const width = D.documentElement.clientWidth || window.innerWidth;
		let dx = 0;
		if ( box.right > width - gap ) {
			dx = Math.max( width - gap - box.right, gap - box.left );
		} else if ( box.left < gap ) {
			dx = gap - box.left;
		}
		if ( dx ) {
			ul.style.transform = 'translateX(' + Math.round( dx ) + 'px)';
		}
	}, true );

	D.addEventListener( 'uich:l10n:swapped', () => {
		D.querySelectorAll( SEL + '[open]' ).forEach( ( d ) => close( d, false ) );
	} );
}() );
