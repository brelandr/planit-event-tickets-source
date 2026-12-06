/**
 * Door check-in: camera scanning (native BarcodeDetector or the bundled barcode-detector ponyfill), manual lookup, result panel.
 * Every value from the server is written with textContent, never as HTML.
 */
( function () {
	'use strict';

	var cfg = window.twtkCheckin;
	if ( ! cfg || ! cfg.eventId ) {
		return;
	}

	var $ = function ( id ) {
		return document.getElementById( id );
	};
	var video = $( 'twtk-ci-video' );
	var startBtn = $( 'twtk-ci-start' );
	var note = $( 'twtk-ci-camera-note' );
	var resultBox = $( 'twtk-ci-result' );
	var summary = $( 'twtk-ci-summary' );
	var query = $( 'twtk-ci-q' );
	var findBtn = $( 'twtk-ci-find' );
	var resultsList = $( 'twtk-ci-results' );
	var recent = $( 'twtk-ci-recent' );

	var stream = null;
	var timer = null;
	var busy = false;
	var scanning = false;
	var lastCode = '';
	var lastAt = 0;

	function fmt( template, a, b ) {
		return template.replace( '%1$s', a ).replace( '%2$s', b );
	}

	function el( tag, cls, text ) {
		var node = document.createElement( tag );
		if ( cls ) {
			node.className = cls;
		}
		if ( text !== undefined && text !== null ) {
			node.textContent = text;
		}
		return node;
	}

	function api( path, options ) {
		options = options || {};
		options.headers = Object.assign( { 'X-WP-Nonce': cfg.nonce, 'Content-Type': 'application/json' }, options.headers || {} );
		options.credentials = 'same-origin';
		if ( path.indexOf( '?' ) !== -1 && cfg.endpoint.indexOf( '?' ) !== -1 ) {
			path = path.replace( '?', '&' );
		}
		return fetch( cfg.endpoint + path, options ).then( function ( res ) {
			return res.json().then( function ( body ) {
				if ( ! res.ok ) {
					throw new Error( body && body.message ? body.message : 'error' );
				}
				return body;
			} );
		} );
	}

	function showResult( data ) {
		var kind = data.result || 'error';
		resultBox.className = 'twtk-ci-result twtk-ci-' + kind;
		resultBox.textContent = '';
		resultBox.appendChild( el( 'p', 'twtk-ci-label', cfg.labels[ kind ] || cfg.labels.error ) );
		if ( data.attendee ) {
			resultBox.appendChild( el( 'p', 'twtk-ci-name', data.attendee ) );
		}
		if ( data.type ) {
			resultBox.appendChild( el( 'p', 'twtk-ci-type', data.type + ( data.code ? ' (' + data.code + ')' : '' ) ) );
		}
		resultBox.appendChild( el( 'p', 'twtk-ci-msg', data.message || '' ) );
		if ( typeof data.used === 'number' ) {
			resultBox.appendChild( el( 'p', 'twtk-ci-used', fmt( cfg.text.used, String( data.used ), String( data.allowed ) ) ) );
		}
		if ( data.last && data.last.by && kind !== 'ok' ) {
			resultBox.appendChild( el( 'p', 'twtk-ci-msg', data.last.by + ( data.last.time ? ' (' + data.last.time + ' UTC)' : '' ) ) );
		}
		if ( data.door ) {
			var list = el( 'dl', 'twtk-ci-door' );
			Object.keys( data.door ).forEach( function ( label ) {
				list.appendChild( el( 'dt', '', label ) );
				list.appendChild( el( 'dd', '', data.door[ label ] ) );
			} );
			if ( list.childNodes.length ) {
				resultBox.appendChild( list );
			}
		}
		if ( navigator.vibrate ) {
			navigator.vibrate( kind === 'ok' ? 80 : [ 120, 60, 120 ] );
		}
		if ( data.summary && summary ) {
			summary.textContent = fmt( cfg.text.summary, String( data.summary.checked_in ), String( data.summary.tickets ) );
		}
	}

	function addRecent( data, source ) {
		if ( ! recent ) {
			return;
		}
		var row = document.createElement( 'tr' );
		row.appendChild( el( 'td', '', new Date().toLocaleTimeString() ) );
		row.appendChild( el( 'td', '', ( data.attendee || '' ) + ( data.code ? ' ' + data.code : '' ) ) );
		row.appendChild( el( 'td', '', data.result || '' ) );
		row.appendChild( el( 'td', '', source ) );
		row.appendChild( el( 'td', '', '' ) );
		if ( cfg.canUndo ) {
			var cell = document.createElement( 'td' );
			if ( data.result === 'ok' && data.checkin_id ) {
				cell.appendChild( undoButton( data.checkin_id ) );
			}
			row.appendChild( cell );
		}
		recent.insertBefore( row, recent.firstChild );
	}

	function undoButton( id ) {
		var btn = el( 'button', 'button-link twtk-ci-undo', cfg.text.undo );
		btn.type = 'button';
		btn.setAttribute( 'data-checkin', String( id ) );
		return btn;
	}

	function submit( code, source, reason ) {
		if ( busy ) {
			return Promise.resolve();
		}
		busy = true;
		return api( '', {
			method: 'POST',
			body: JSON.stringify( { event_id: cfg.eventId, code: code, source: source, note: reason || '' } ),
		} )
			.then( function ( data ) {
				showResult( data );
				addRecent( data, source );
				return data;
			} )
			.catch( function ( err ) {
				showResult( { result: 'error', message: err && err.message ? err.message : cfg.text.networkError } );
			} )
			.then( function () {
				busy = false;
			} );
	}

	/* Camera. Native BarcodeDetector when it reads QR codes, otherwise the bundled ponyfill (WebAssembly served from this plugin). */
	var detectorPromise = null;

	function getDetector() {
		if ( detectorPromise ) {
			return detectorPromise;
		}
		var lib = window.BarcodeDetectionAPI;
		if ( lib && lib.prepareZXingModule ) {
			lib.prepareZXingModule( {
				overrides: {
					locateFile: function ( path, prefix ) {
						return path.slice( -5 ) === '.wasm' ? cfg.wasmUrl : prefix + path;
					},
				},
			} );
		}
		var native = typeof window.BarcodeDetector === 'function' && window.BarcodeDetector.getSupportedFormats ?
			window.BarcodeDetector.getSupportedFormats().then( function ( formats ) {
				return formats.indexOf( 'qr_code' ) !== -1 ? new window.BarcodeDetector( { formats: [ 'qr_code' ] } ) : null;
			} ).catch( function () {
				return null;
			} ) :
			Promise.resolve( null );
		detectorPromise = native.then( function ( detector ) {
			if ( detector ) {
				return detector;
			}
			if ( ! lib || ! lib.BarcodeDetector ) {
				throw new Error( 'no detector' );
			}
			return new lib.BarcodeDetector( { formats: [ 'qr_code' ] } );
		} );
		return detectorPromise;
	}

	function tick() {
		if ( ! stream || busy || scanning || video.readyState < 2 ) {
			return;
		}
		scanning = true;
		getDetector()
			.then( function ( detector ) {
				return detector.detect( video );
			} )
			.then( function ( codes ) {
				scanning = false;
				if ( ! codes || ! codes.length || ! codes[ 0 ].rawValue ) {
					return;
				}
				var value = codes[ 0 ].rawValue;
				var now = Date.now();
				// The camera sees the same code many times a second; the server also ignores a repeat within a few seconds.
				if ( value === lastCode && now - lastAt < 4000 ) {
					return;
				}
				lastCode = value;
				lastAt = now;
				submit( value, 'scan' );
			} )
			.catch( function () {
				scanning = false;
			} );
	}

	function stopCamera() {
		if ( timer ) {
			window.clearInterval( timer );
			timer = null;
		}
		if ( stream ) {
			stream.getTracks().forEach( function ( t ) {
				t.stop();
			} );
			stream = null;
		}
		video.hidden = true;
		startBtn.textContent = cfg.text.start;
		note.textContent = '';
	}

	function startCamera() {
		if ( ! navigator.mediaDevices || ! navigator.mediaDevices.getUserMedia ) {
			note.textContent = cfg.text.noCamera;
			return;
		}
		navigator.mediaDevices
			.getUserMedia( { video: { facingMode: 'environment' }, audio: false } )
			.then( function ( s ) {
				stream = s;
				video.srcObject = s;
				video.hidden = false;
				return video.play();
			} )
			.then( function () {
				startBtn.textContent = cfg.text.stop;
				note.textContent = cfg.text.cameraOn;
				timer = window.setInterval( tick, 250 );
			} )
			.catch( function () {
				stopCamera();
				note.textContent = cfg.text.noCamera;
			} );
	}

	startBtn.addEventListener( 'click', function () {
		if ( stream ) {
			stopCamera();
		} else {
			startCamera();
		}
	} );

	/* Manual lookup */
	function renderResults( rows ) {
		resultsList.textContent = '';
		if ( ! rows.length ) {
			resultsList.appendChild( el( 'li', '', cfg.text.noResults ) );
			return;
		}
		rows.forEach( function ( row ) {
			var li = el( 'li', 'twtk-ci-row' );
			li.appendChild( el( 'strong', '', row.attendee || row.email ) );
			li.appendChild( el( 'span', 'twtk-ci-meta', ' ' + row.type + ' ' + row.code + ' (' + row.status + ', ' + fmt( cfg.text.used, String( row.used ), String( row.allowed ) ) + ')' ) );
			if ( row.status === 'valid' && row.remaining > 0 ) {
				var reason = el( 'input', 'twtk-ci-reason' );
				reason.type = 'text';
				reason.maxLength = 190;
				reason.setAttribute( 'aria-label', cfg.text.reason );
				reason.placeholder = cfg.text.reason;
				var btn = el( 'button', 'button button-primary', cfg.text.checkIn );
				btn.type = 'button';
				btn.addEventListener( 'click', function () {
					btn.disabled = true;
					submit( row.code, 'manual', reason.value ).then( function () {
						btn.disabled = false;
						search();
					} );
				} );
				li.appendChild( reason );
				li.appendChild( btn );
			}
			resultsList.appendChild( li );
		} );
	}

	function search() {
		var term = query.value.trim();
		if ( ! term ) {
			return;
		}
		// A scanner "typing" a QR payload checks in straight away.
		if ( term.indexOf( 'planit1t:' ) === 0 ) {
			query.value = '';
			submit( term, 'scan' );
			return;
		}
		api( '/search?event_id=' + encodeURIComponent( cfg.eventId ) + '&q=' + encodeURIComponent( term ), { method: 'GET' } )
			.then( function ( data ) {
				renderResults( data.results || [] );
			} )
			.catch( function ( err ) {
				showResult( { result: 'error', message: err && err.message ? err.message : cfg.text.networkError } );
			} );
	}

	findBtn.addEventListener( 'click', search );
	query.addEventListener( 'keydown', function ( e ) {
		if ( e.key === 'Enter' ) {
			e.preventDefault();
			search();
		}
	} );

	/* Undo (administrators) */
	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest ? e.target.closest( '.twtk-ci-undo' ) : null;
		if ( ! btn ) {
			return;
		}
		btn.disabled = true;
		api( '/undo', { method: 'POST', body: JSON.stringify( { checkin_id: parseInt( btn.getAttribute( 'data-checkin' ), 10 ) } ) } )
			.then( function () {
				var cell = btn.parentNode;
				cell.textContent = cfg.text.undone;
				api( '/summary?event_id=' + encodeURIComponent( cfg.eventId ), { method: 'GET' } ).then( function ( data ) {
					summary.textContent = fmt( cfg.text.summary, String( data.checked_in ), String( data.tickets ) );
				} );
			} )
			.catch( function ( err ) {
				btn.disabled = false;
				showResult( { result: 'error', message: err && err.message ? err.message : cfg.text.networkError } );
			} );
	} );

	window.addEventListener( 'pagehide', stopCamera );
}() );
