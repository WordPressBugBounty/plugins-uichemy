/**
 * UiChemy Multilingual: "Edit in {language}" in the block editor's Options menu.
 *
 * Each item opens the page's address in that language with the live translation editor on
 * (?uich-edit=1), in a new tab. Loaded only on the edit screen of a published page the user may
 * edit (Uich_L10n_Live_Tools::editor_script()); the items come from the server
 * (window.uichL10nLiveEntry.items: { code, label, url }). Plain JS, no build, no jQuery.
 */
( function ( wp ) {
	'use strict';

	var data = window.uichL10nLiveEntry;
	if ( ! wp || ! wp.plugins || ! wp.element || ! data || ! data.items || ! data.items.length ) {
		return;
	}
	var Item = ( wp.editor && wp.editor.PluginMoreMenuItem ) || ( wp.editPost && wp.editPost.PluginMoreMenuItem );
	if ( ! Item ) {
		return;
	}
	var el = wp.element.createElement;

	wp.plugins.registerPlugin( 'uich-l10n-live-entry', {
		render: function () {
			return el(
				wp.element.Fragment,
				null,
				data.items.map( function ( item ) {
					return el(
						Item,
						{
							key: item.code,
							icon: 'translation',
							href: item.url,
							target: '_blank',
							rel: 'noopener'
						},
						item.label
					);
				} )
			);
		}
	} );
}( window.wp ) );
