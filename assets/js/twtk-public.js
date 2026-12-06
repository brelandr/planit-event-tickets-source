/**
 * PlanIt Event Tickets - front end.
 *
 * Progressive enhancement only: the purchase flow works with JavaScript off.
 * This file (1) polls the order status after Stripe returns, (2) enables the Print
 * button, (3) fills "same as buyer", and (4) fetches a reCAPTCHA v3 token on submit.
 */
( function () {
	'use strict';

	var data = window.twtkPublic || { statusUrl: '', strings: {} };

	/* 1. Poll order status with back-off (seconds): 2, 3, 5, 8, 13, then every 15 until ~3 minutes. */
	function initPolling() {
		var box = document.querySelector( '[data-twtk-poll]' );
		if ( ! box || ! data.statusUrl || ! window.fetch ) {
			return;
		}
		var key = box.getAttribute( 'data-twtk-poll' );
		var delays = [ 2000, 3000, 5000, 8000, 13000 ];
		var attempt = 0;
		var startedAt = Date.now();
		var maxMs = 3 * 60 * 1000;

		function schedule() {
			var wait = attempt < delays.length ? delays[ attempt ] : 15000;
			attempt++;
			window.setTimeout( check, wait );
		}

		function check() {
			if ( Date.now() - startedAt > maxMs ) {
				var text = box.querySelector( '.twtk-processing-text' );
				if ( text && data.strings.stillProcessing ) {
					text.textContent = data.strings.stillProcessing;
				}
				return;
			}
			var url = data.statusUrl + ( data.statusUrl.indexOf( '?' ) > -1 ? '&' : '?' ) + 'order_key=' + encodeURIComponent( key );
			window.fetch( url, { credentials: 'omit', headers: { Accept: 'application/json' } } )
				.then( function ( response ) {
					return response.ok ? response.json() : null;
				} )
				.then( function ( json ) {
					if ( json && json.status && 'pending' !== json.status ) {
						window.location.reload();
						return;
					}
					schedule();
				} )
				.catch( schedule );
		}

		schedule();
	}

	/* 2. Print button is hidden until JS confirms it can work. */
	function initPrint() {
		var buttons = document.querySelectorAll( '[data-twtk-print]' );
		Array.prototype.forEach.call( buttons, function ( button ) {
			button.hidden = false;
			button.addEventListener( 'click', function () {
				window.print();
			} );
		} );
	}

	/* 3. "Same as buyer" copies the buyer details into the first attendee. */
	function initSameAsBuyer() {
		var box = document.querySelector( '[data-twtk-same]' );
		if ( ! box ) {
			return;
		}
		var form = box.closest( 'form' );
		var prefix = box.getAttribute( 'data-twtk-same' );
		box.addEventListener( 'change', function () {
			var name = document.getElementById( prefix + '-name' );
			var email = document.getElementById( prefix + '-email' );
			var buyerName = form.querySelector( '[name="twtk_buyer[name]"]' );
			var buyerEmail = form.querySelector( '[name="twtk_buyer[email]"]' );
			if ( box.checked && name && buyerName ) {
				name.value = buyerName.value;
				if ( email && buyerEmail ) {
					email.value = buyerEmail.value;
				}
			}
		} );
	}

	/* 4. reCAPTCHA v3: fetch a token right before the form is submitted. */
	function initRecaptcha() {
		var field = document.querySelector( '[data-twtk-recaptcha]' );
		if ( ! field ) {
			return;
		}
		var form = field.closest( 'form' );
		var siteKey = field.getAttribute( 'data-twtk-recaptcha' );
		var busy = false;
		form.addEventListener( 'submit', function ( event ) {
			if ( busy || field.value || ! window.grecaptcha || ! window.grecaptcha.ready ) {
				return;
			}
			event.preventDefault();
			busy = true;
			window.grecaptcha.ready( function () {
				window.grecaptcha.execute( siteKey, { action: 'rsvp' } ).then( function ( token ) {
					field.value = token;
					form.submit();
				}, function () {
					busy = false;
					form.submit();
				} );
			} );
		} );
	}

	/* Prevent double submits on the pay button. */
	function initSubmitLock() {
		var forms = document.querySelectorAll( '.twtk-details' );
		Array.prototype.forEach.call( forms, function ( form ) {
			form.addEventListener( 'submit', function () {
				var button = form.querySelector( '[data-twtk-submit]' );
				if ( button ) {
					window.setTimeout( function () {
						button.disabled = true;
					}, 0 );
				}
			} );
		} );
	}

	function ready( fn ) {
		if ( 'loading' !== document.readyState ) {
			fn();
		} else {
			document.addEventListener( 'DOMContentLoaded', fn );
		}
	}

	ready( function () {
		initPolling();
		initPrint();
		initSameAsBuyer();
		initRecaptcha();
		initSubmitLock();
	} );
}() );
