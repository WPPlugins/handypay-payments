/**
 * Floating Feedback widget — open/close, character counter, and submission to
 * the HandyPay support API via the plugin's admin-ajax relay.
 */
( function () {
	'use strict';

	var cfg = window.HandypayFeedback || {};
	var root = document.getElementById( 'hpfb-root' );
	if ( ! root ) {
		return;
	}

	var trigger = document.getElementById( 'hpfb-trigger' );
	var panel   = document.getElementById( 'hpfb-panel' );
	var closeBt = document.getElementById( 'hpfb-close' );
	var form    = document.getElementById( 'hpfb-form' );
	var success = document.getElementById( 'hpfb-success' );
	var message = document.getElementById( 'hpfb-message' );
	var count   = document.getElementById( 'hpfb-count' );
	var errorEl = document.getElementById( 'hpfb-error' );
	var submit  = document.getElementById( 'hpfb-submit' );
	var refEl   = document.getElementById( 'hpfb-ref' );

	// One idempotency key per attempt: retries of the same submit reuse it,
	// a fresh message gets a fresh key.
	var idem = '';
	function newIdem() {
		if ( window.crypto && window.crypto.randomUUID ) {
			return window.crypto.randomUUID();
		}
		return 'wpfb-' + Date.now() + '-' + Math.random().toString( 36 ).slice( 2 );
	}

	function setOpen( open ) {
		panel.hidden = ! open;
		trigger.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		if ( open ) {
			message.focus();
		}
	}

	function showError( text, withMailto ) {
		errorEl.textContent = text;
		if ( withMailto && cfg.mailto ) {
			errorEl.appendChild( document.createTextNode( ' ' ) );
			var a = document.createElement( 'a' );
			a.href = 'mailto:' + cfg.mailto;
			a.textContent = cfg.mailto;
			errorEl.appendChild( a );
		}
		errorEl.hidden = false;
	}

	function clearError() {
		errorEl.hidden = true;
		errorEl.textContent = '';
	}

	function resetForm() {
		form.reset();
		clearError();
		count.textContent = '0/4000';
		idem = '';
		form.hidden = false;
		success.hidden = true;
	}

	trigger.addEventListener( 'click', function () {
		setOpen( panel.hidden );
	} );
	closeBt.addEventListener( 'click', function () {
		setOpen( false );
	} );
	document.addEventListener( 'keydown', function ( e ) {
		if ( 'Escape' === e.key && ! panel.hidden ) {
			setOpen( false );
		}
	} );

	message.addEventListener( 'input', function () {
		count.textContent = message.value.length + '/4000';
	} );

	document.getElementById( 'hpfb-again' ).addEventListener( 'click', resetForm );
	document.getElementById( 'hpfb-done' ).addEventListener( 'click', function () {
		resetForm();
		setOpen( false );
	} );

	form.addEventListener( 'submit', function ( e ) {
		e.preventDefault();
		clearError();

		var text = message.value.trim();
		if ( text.length < 10 ) {
			showError( cfg.i18n.tooShort, false );
			return;
		}
		if ( ! idem ) {
			idem = newIdem();
		}

		submit.disabled = true;
		submit.textContent = cfg.i18n.sending;

		var params = new URLSearchParams();
		params.set( 'action', cfg.action );
		params.set( 'nonce', cfg.nonce );
		params.set( 'type', document.getElementById( 'hpfb-type' ).value );
		params.set( 'message', text );
		params.set( 'email', document.getElementById( 'hpfb-email' ).value );
		params.set( 'website', document.getElementById( 'hpfb-website' ).value );
		params.set( 'screen', new URLSearchParams( window.location.search ).get( 'page' ) || '' );
		params.set( 'viewport', window.innerWidth + 'x' + window.innerHeight );
		params.set( 'locale', navigator.language || '' );
		params.set( 'idem', idem );

		fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: params.toString()
		} ).then( function ( res ) {
			return res.json().catch( function () {
				return {};
			} ).then( function ( body ) {
				return { status: res.status, body: body };
			} );
		} ).then( function ( r ) {
			if ( r.body && r.body.success ) {
				idem = '';
				form.hidden = true;
				success.hidden = false;
				refEl.textContent = r.body.data && r.body.data.caseId ? r.body.data.caseId : '';
				return;
			}
			if ( 429 === r.status || ( r.body && r.body.data && 'rate_limited' === r.body.data.code ) ) {
				showError( cfg.i18n.rateLimited, false );
				return;
			}
			var detail = r.body && r.body.data && r.body.data.message ? r.body.data.message : '';
			showError( detail || cfg.i18n.generic, ! detail );
		} ).catch( function () {
			showError( cfg.i18n.generic, true );
		} ).finally( function () {
			submit.disabled = false;
			submit.textContent = cfg.i18n.send;
		} );
	} );

	if ( cfg.autoOpen ) {
		setOpen( true );
	}
} )();
