/**
 * Admin helpers: question-set preset inserter, waiver PDF picker, confirm prompts, manual check-in reason prompt.
 */
( function () {
	'use strict';

	var cfg = window.twtkAdmin || {};

	/* Question set presets: append questions whose id is not already in the JSON. */
	var addBtn = document.getElementById( 'twtk-preset-add' );
	var area = document.getElementById( 'twtk-set-json' );
	var pick = document.getElementById( 'twtk-preset' );
	if ( addBtn && area && pick && cfg.presets ) {
		addBtn.addEventListener( 'click', function () {
			var preset = cfg.presets[ pick.value ];
			if ( ! preset ) {
				return;
			}
			var list;
			try {
				list = area.value.trim() === '' ? [] : JSON.parse( area.value );
			} catch ( e ) {
				// Leave an invalid draft alone: the server explains the error on save.
				window.alert( cfg.invalidJson || '' );
				return;
			}
			if ( ! Array.isArray( list ) ) {
				return;
			}
			var seen = {};
			list.forEach( function ( q ) {
				if ( q && q.id ) {
					seen[ q.id ] = true;
				}
			} );
			preset.questions.forEach( function ( q ) {
				if ( ! seen[ q.id ] ) {
					list.push( q );
				}
			} );
			area.value = JSON.stringify( list, null, 2 );
		} );
	}

	/* Waiver PDF picker. */
	var pdfBtn = document.getElementById( 'twtk-waiver-pick' );
	var pdfField = document.getElementById( 'twtk-waiver-attachment' );
	var pdfName = document.getElementById( 'twtk-waiver-file' );
	var pdfClear = document.getElementById( 'twtk-waiver-clear' );
	if ( pdfBtn && pdfField && window.wp && window.wp.media ) {
		var frame = null;
		pdfBtn.addEventListener( 'click', function () {
			if ( ! frame ) {
				frame = window.wp.media( {
					title: cfg.media ? cfg.media.title : '',
					button: { text: cfg.media ? cfg.media.button : '' },
					library: { type: 'application/pdf' },
					multiple: false,
				} );
				frame.on( 'select', function () {
					var file = frame.state().get( 'selection' ).first().toJSON();
					pdfField.value = file.id;
					pdfName.textContent = file.title || file.filename || '';
				} );
			}
			frame.open();
		} );
		if ( pdfClear ) {
			pdfClear.addEventListener( 'click', function () {
				pdfField.value = '0';
				pdfName.textContent = '';
			} );
		}
	}

	/* Links that need a confirmation. */
	document.addEventListener( 'click', function ( e ) {
		var link = e.target.closest ? e.target.closest( '[data-twtk-confirm]' ) : null;
		if ( link && ! window.confirm( link.getAttribute( 'data-twtk-confirm' ) ) ) {
			e.preventDefault();
		}
	} );

	/* Manual check-in from the attendees list: ask for a reason and send it with the request. */
	document.addEventListener( 'click', function ( e ) {
		var link = e.target.closest ? e.target.closest( '[data-twtk-reason]' ) : null;
		if ( ! link ) {
			return;
		}
		var reason = window.prompt( link.getAttribute( 'data-twtk-reason' ), '' );
		if ( reason === null ) {
			e.preventDefault();
			return;
		}
		var url = new URL( link.href );
		url.searchParams.set( 'reason', reason );
		link.href = url.toString();
	} );
}() );
