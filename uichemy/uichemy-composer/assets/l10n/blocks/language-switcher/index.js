/**
 * UiChemy Multilingual: the Language Switcher block in the editor.
 *
 * Plain JS on WordPress globals (no build). The block is dynamic: the server renders it
 * (Uich_L10n_Switcher::render_block), here and on the page. Each option can stay on
 * "Site default" (Multilingual > Settings > Switcher).
 */
( function ( blocks, element, blockEditor, components, ServerSideRender, i18n ) {
	'use strict';
	// The Navigation block accepts the switcher: its own list of allowed blocks is fixed.
	if ( window.wp && window.wp.hooks ) {
		window.wp.hooks.addFilter( 'blocks.registerBlockType', 'uichemy/l10n/switcher-in-navigation', function ( settings, name ) {
			if ( 'core/navigation' === name && Array.isArray( settings.allowedBlocks ) && settings.allowedBlocks.indexOf( 'uichemy/language-switcher' ) < 0 ) {
				return Object.assign( {}, settings, { allowedBlocks: settings.allowedBlocks.concat( 'uichemy/language-switcher' ) } );
			}
			return settings;
		} );
	}
	var el = element.createElement;
	var __ = i18n.__;
	var Fragment = element.Fragment;
	var InspectorControls = blockEditor.InspectorControls;
	var useBlockProps = blockEditor.useBlockProps;
	var PanelBody = components.PanelBody;
	var SelectControl = components.SelectControl;
	var Disabled = components.Disabled;

	var siteDefault = { label: __( 'Site default', 'uichemy' ), value: '' };
	var yesNo = [ siteDefault, { label: __( 'Yes', 'uichemy' ), value: 'yes' }, { label: __( 'No', 'uichemy' ), value: 'no' } ];

	function select( props, name, label, options, help ) {
		return el( SelectControl, {
			label: label,
			help: help,
			value: props.attributes[ name ] || '',
			options: options,
			onChange: function ( value ) {
				var next = {};
				next[ name ] = value;
				props.setAttributes( next );
			},
			__nextHasNoMarginBottom: true,
			__next40pxDefaultSize: true
		} );
	}

	blocks.registerBlockType( 'uichemy/language-switcher', {
		edit: function ( props ) {
			var blockProps = useBlockProps();
			return el(
				Fragment,
				null,
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __( 'Switcher', 'uichemy' ) },
						select( props, 'layout', __( 'Layout', 'uichemy' ), [
							siteDefault,
							{ label: __( 'Inline list', 'uichemy' ), value: 'inline' },
							{ label: __( 'Dropdown', 'uichemy' ), value: 'dropdown' }
						] ),
						select( props, 'names', __( 'Names', 'uichemy' ), [
							siteDefault,
							{ label: __( 'In their own language (Français)', 'uichemy' ), value: 'native' },
							{ label: __( 'In English (French)', 'uichemy' ), value: 'english' },
							{ label: __( 'Codes (FR)', 'uichemy' ), value: 'code' }
						] ),
						select( props, 'flags', __( 'Show flags', 'uichemy' ), yesNo, __( 'Flags come from the region of each language’s locale. A language without a region shows none.', 'uichemy' ) ),
						select( props, 'hideCurrent', __( 'Hide the current language', 'uichemy' ), yesNo )
					)
				),
				el(
					'div',
					blockProps,
					el( Disabled, null, el( ServerSideRender, { block: 'uichemy/language-switcher', attributes: props.attributes } ) )
				)
			);
		},
		save: function () {
			return null;
		}
	} );
} )( window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components, window.wp.serverSideRender, window.wp.i18n );
