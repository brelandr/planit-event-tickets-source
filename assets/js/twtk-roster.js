/**
 * Roster page: the Print button.
 */
( function () {
	'use strict';
	var btn = document.getElementById( 'twtk-print' );
	if ( btn ) {
		btn.addEventListener( 'click', function () {
			window.print();
		} );
	}
}() );
