/**
 * UiChemy dashboard boot data, without inline JavaScript (strict CSP, S2-NEW-2).
 *
 * The server prints each payload as <script type="application/json" data-uich-boot="name">
 * (Uich_ND_Enqueue::localize_json()); this file runs before the dashboard bundle and sets
 * window[ name ] from it, as wp_localize_script() would have.
 */
( function () {
	var nodes = document.querySelectorAll( 'script[type="application/json"][data-uich-boot]' );
	for ( var i = 0; i < nodes.length; i++ ) {
		var name = nodes[ i ].getAttribute( 'data-uich-boot' ) || '';
		if ( ! /^[A-Za-z_$][A-Za-z0-9_$]*$/.test( name ) ) {
			continue;
		}
		try {
			window[ name ] = JSON.parse( nodes[ i ].textContent );
		} catch ( e ) {
			if ( window.console ) {
				window.console.error( 'UiChemy: the dashboard data "' + name + '" could not be read.' );
			}
		}
	}
} )();
