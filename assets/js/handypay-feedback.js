/**
 * Feedback panel: sends the message to HandyPay through admin-ajax. Opening and
 * closing is done by handypay-ui.js (data-hpu-open, data-hpu-close).
 */
( function () {
	'use strict';
	var cfg = window.HandypayFeedback || {};
	var get = function ( id ) { return document.getElementById( 'hpfb-' + id ); };
	var panel = get( 'panel' );
	if ( ! panel ) { return; }

	var form = get( 'form' ), success = get( 'success' ), message = get( 'message' ), error = get( 'error' ), submit = get( 'submit' );
	// One key per message: trying the same one again files one case, not two.
	var idem = '';

	function fail( text, withMail ) {
		error.textContent = text + ( withMail && cfg.mailto ? ' ' : '' );
		if ( withMail && cfg.mailto ) {
			var a = error.appendChild( document.createElement( 'a' ) );
			a.href = 'mailto:' + cfg.mailto;
			a.textContent = cfg.mailto;
		}
		error.hidden = false;
		message.setAttribute( 'aria-invalid', 'true' );
	}

	function clear() {
		error.hidden = true;
		error.textContent = '';
		message.removeAttribute( 'aria-invalid' );
	}

	function done( sent ) {
		form.hidden = sent;
		success.hidden = ! sent;
		if ( sent ) { success.focus(); }
	}

	function again() {
		form.reset();
		clear();
		idem = '';
		done( false );
	}

	get( 'again' ).addEventListener( 'click', function () { again(); message.focus(); } );
	panel.addEventListener( 'close', function () { if ( ! success.hidden ) { again(); } } ); // a message not sent yet stays

	function busy( on ) {
		submit.disabled = on;
		submit.classList.toggle( 'is-busy', on );
	}

	form.addEventListener( 'submit', function ( ev ) {
		ev.preventDefault();
		clear();
		var text = message.value.trim();
		if ( text.length < 10 ) {
			fail( cfg.i18n.tooShort );
			message.focus();
			return;
		}
		idem = idem || ( window.crypto && window.crypto.randomUUID ? window.crypto.randomUUID() : 'wpfb-' + Date.now() + '-' + Math.random().toString( 36 ).slice( 2 ) );
		busy( true );

		fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: new URLSearchParams( {
				action: cfg.action,
				nonce: cfg.nonce,
				type: get( 'type' ).value,
				message: text,
				email: get( 'email' ).value,
				website: get( 'website' ).value,
				screen: new URLSearchParams( window.location.search ).get( 'page' ) || '',
				viewport: window.innerWidth + 'x' + window.innerHeight,
				locale: navigator.language || '',
				idem: idem
			} )
		} ).then( function ( res ) {
			return res.json().catch( function () { return {}; } ).then( function ( body ) {
				var data = ( body && body.data ) || {};
				if ( body && body.success ) {
					idem = '';
					get( 'ref' ).textContent = data.caseId || '';
					get( 'case' ).hidden = ! data.caseId;
					done( true );
				} else if ( 429 === res.status || 'rate_limited' === data.code ) {
					fail( cfg.i18n.rateLimited );
				} else {
					fail( data.message || cfg.i18n.generic, ! data.message );
				}
			} );
		} ).catch( function () {
			fail( cfg.i18n.generic, true );
		} ).finally( function () { busy( false ); } );
	} );

	if ( cfg.autoOpen ) { panel.showModal(); }
} )();
