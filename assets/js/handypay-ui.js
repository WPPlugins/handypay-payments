/**
 * Behaviour of HandyPay admin screens. No dependencies.
 *
 *   data-hpu-open="id"       opens the <dialog id="id"> (drawer or dialog)
 *   data-hpu-close           closes the dialog it is in
 *   data-hpu-copy="text"     copies the text and says so
 *   data-hpu-confirm="text"  on a link or form: asks first (data-hpu-confirm-title, -ok, -no)
 *   data-hpu-print           prints the page
 * Forms show progress and cannot be sent twice.
 *
 *   HandypayToast( message, { type: 'success' | 'error' | 'info' } )
 *   HandypayConfirm( { title, message, confirmText, cancelText, danger } ) -> Promise<boolean>
 */
( function () {
	'use strict';
	var app = window.HandypayApp || {};
	var L = app.i18n || {};
	var each = function ( sel, fn, root ) { Array.prototype.forEach.call( ( root || document ).querySelectorAll( sel ), fn ); };
	var make = function ( tag, cls, text ) { var n = document.createElement( tag ); if ( cls ) { n.className = cls; } if ( text ) { n.textContent = text; } return n; };

	// What is in front: an open dialog hides everything outside it.
	var front = function () { var d = document.querySelectorAll( 'dialog[open]' ); return d.length ? d[ d.length - 1 ] : document.body; };

	// ── Toasts ──────────────────────────────────────────────────────────────
	var toasts;
	function toast( message, opts ) {
		var type = ( opts && opts.type ) || 'success';
		toasts = toasts || make( 'div', 'hpu-toasts' );
		front().appendChild( toasts );
		var t = make( 'div', 'hpu-toast hpu-toast--' + type );
		t.setAttribute( 'role', 'error' === type ? 'alert' : 'status' );
		t.appendChild( make( 'span', '', message ) );
		var x = make( 'button', '', '\u00d7' );
		x.type = 'button';
		x.setAttribute( 'aria-label', L.close || 'Close' );
		x.addEventListener( 'click', function () { t.remove(); } );
		t.appendChild( x );
		toasts.appendChild( t );
		if ( 'error' !== type ) { setTimeout( function () { t.remove(); }, ( opts && opts.duration ) || 5000 ); } // errors stay until read
	}

	// ── Confirm ─────────────────────────────────────────────────────────────
	function confirmBox( o ) {
		return new Promise( function ( resolve ) {
			var d = make( 'dialog', 'hpu-dialog' );
			var body = make( 'div', 'hpu-dialog__body' );
			var h = make( 'h2', '', o.title || L.confirmTitle || 'Are you sure?' );
			h.id = 'hpu-confirm-title';
			d.setAttribute( 'aria-labelledby', h.id );
			body.appendChild( h );
			if ( o.message ) { body.appendChild( make( 'p', 'hpu-muted', o.message ) ); }
			var foot = make( 'div', 'hpu-dialog__foot' );
			var no = make( 'button', 'hpu-btn', o.cancelText || L.cancel || 'Cancel' );
			var yes = make( 'button', 'hpu-btn ' + ( o.danger ? 'hpu-btn--danger' : 'hpu-btn--primary' ), o.confirmText || L.confirm || 'Confirm' );
			no.type = yes.type = 'button';
			no.autofocus = true; // the safe answer first
			foot.appendChild( no ); foot.appendChild( yes ); body.appendChild( foot ); d.appendChild( body ); document.body.appendChild( d );
			var answer = false;
			no.addEventListener( 'click', function () { d.close(); } );
			yes.addEventListener( 'click', function () { answer = true; d.close(); } );
			d.addEventListener( 'close', function () { d.remove(); resolve( answer ); } );
			d.showModal();
		} );
	}

	// ── Clicks ──────────────────────────────────────────────────────────────
	document.addEventListener( 'click', function ( ev ) {
		var t = ev.target.closest ? ev.target : ev.target.parentElement;
		if ( ! t ) { return; }
		var el;
		if ( ( el = t.closest( '[data-hpu-open]' ) ) ) {
			var d = document.getElementById( el.getAttribute( 'data-hpu-open' ) );
			if ( d && d.showModal ) { ev.preventDefault(); d.showModal(); }
			return;
		}
		if ( ( el = t.closest( '[data-hpu-close]' ) ) ) { el.closest( 'dialog' ).close(); return; }
		if ( 'DIALOG' === t.tagName && ( t.classList.contains( 'hpu-drawer' ) || t.classList.contains( 'hpu-dialog' ) ) ) {
			var r = t.getBoundingClientRect(); // a click beside the panel closes it
			if ( ev.clientX && ( ev.clientX < r.left || ev.clientX > r.right || ev.clientY < r.top || ev.clientY > r.bottom ) ) { t.close(); }
			return;
		}
		if ( ( el = t.closest( '[data-hpu-copy]' ) ) ) { copy( el.getAttribute( 'data-hpu-copy' ) ); return; }
		if ( t.closest( '[data-hpu-print]' ) ) { window.print(); return; }
		if ( ( el = t.closest( 'a[data-hpu-confirm], a[data-handypay-confirm]' ) ) ) {
			ev.preventDefault();
			ask( el ).then( function ( ok ) { if ( ok ) { window.location.assign( el.href ); } } );
		}
	} );

	function ask( el ) {
		var get = function ( n ) { return el.getAttribute( 'data-hpu-' + n ) || el.getAttribute( 'data-handypay-' + n ); };
		return confirmBox( { title: get( 'confirm-title' ), message: get( 'confirm' ), confirmText: get( 'confirm-ok' ), cancelText: get( 'confirm-no' ), danger: el.hasAttribute( 'data-hpu-danger' ) || el.hasAttribute( 'data-handypay-danger' ) || 'FORM' === el.tagName } );
	}

	function copy( text ) {
		var done = function () { toast( L.copied || 'Copied' ); };
		var old = function () { var a = make( 'textarea' ); a.value = text; a.style.position = 'fixed'; a.style.opacity = '0'; front().appendChild( a ); a.select(); var ok = document.execCommand( 'copy' ); a.remove(); if ( ok ) { done(); } };
		if ( navigator.clipboard && window.isSecureContext ) { navigator.clipboard.writeText( text ).then( done, old ); } else { old(); }
	}

	// ── Forms ───────────────────────────────────────────────────────────────
	document.addEventListener( 'submit', function ( ev ) {
		var f = ev.target, by = ev.submitter;
		if ( ! document.body.classList.contains( 'hpu-app' ) ) { return; }
		if ( ( f.hasAttribute( 'data-hpu-confirm' ) || f.hasAttribute( 'data-handypay-confirm' ) ) && ! f.hpuOk ) {
			ev.preventDefault();
			ask( f ).then( function ( ok ) { if ( ok ) { f.hpuOk = true; f.requestSubmit( by && by.form === f ? by : undefined ); } } );
			return;
		}
		if ( ev.defaultPrevented ) { return; }
		if ( f.hpuSent ) { ev.preventDefault(); return; }
		if ( 'get' !== ( f.method || 'get' ).toLowerCase() && ! f.hasAttribute( 'data-hpu-download' ) ) {
			f.hpuSent = true;
			// After the browser has read the form, so the pressed button is still sent.
			setTimeout( function () { if ( by ) { by.classList.add( 'is-busy' ); by.setAttribute( 'aria-disabled', 'true' ); } }, 0 );
		}
	} );
	window.addEventListener( 'pageshow', function ( ev ) { // back button: undo the busy state
		if ( ev.persisted ) { each( 'form', function ( f ) { f.hpuSent = f.hpuOk = false; } ); each( '.is-busy', function ( b ) { b.classList.remove( 'is-busy' ); b.removeAttribute( 'aria-disabled' ); } ); }
	} );

	// ── Sidebar ─────────────────────────────────────────────────────────────
	var body = document.body, nav = document.querySelector( '.hpu-nav' ), toggle = document.querySelector( '.hpu-bar__toggle' );
	var phone = window.matchMedia( '(max-width: 782px)' );
	var keep = function ( key, value ) { try { if ( undefined === value ) { return localStorage.getItem( key ); } localStorage.setItem( key, value ); } catch ( e ) { return null; } };
	function shown() { return phone.matches ? body.classList.contains( 'hpu-nav-open' ) : ! body.classList.contains( 'hpu-nav-hidden' ); }
	function show( on ) {
		if ( phone.matches ) {
			body.classList.toggle( 'hpu-nav-open', on );
			( on ? nav.querySelector( 'summary' ) : toggle ).focus();
		} else {
			body.classList.toggle( 'hpu-nav-hidden', ! on );
			keep( 'hpuNav', on ? '1' : '0' );
		}
		toggle.setAttribute( 'aria-expanded', on ? 'true' : 'false' );
	}
	if ( nav && toggle ) {
		toggle.setAttribute( 'aria-expanded', shown() ? 'true' : 'false' );
		toggle.addEventListener( 'click', function () { show( ! shown() ); } );
		document.querySelector( '.hpu-scrim' ).addEventListener( 'click', function () { show( false ); } );
		document.addEventListener( 'keydown', function ( ev ) {
			if ( 'Escape' === ev.key ) {
				var open = nav.querySelector( '.hpu-menu[open]' );
				if ( open ) { open.open = false; open.querySelector( 'summary' ).focus(); } else if ( phone.matches && shown() ) { show( false ); }
			}
			var typing = /^(INPUT|TEXTAREA|SELECT)$/.test( ev.target.tagName ) || ev.target.isContentEditable;
			if ( 'b' === ev.key.toLowerCase() && ( ev.ctrlKey || ev.metaKey ) && ! ev.shiftKey && ! ev.altKey && ! typing ) { ev.preventDefault(); show( ! shown() ); }
		} );
		// Menus close when something else is clicked; groups stay the way they were left.
		document.addEventListener( 'click', function ( ev ) { each( '.hpu-menu[open]', function ( m ) { if ( ! m.contains( ev.target ) ) { m.open = false; } }, nav ); } );
		each( '[data-hpu-group]', function ( g ) {
			var key = 'hpuNav:' + g.getAttribute( 'data-hpu-group' );
			if ( '0' === keep( key ) && ! g.querySelector( '[aria-current]' ) ) { g.open = false; }
			g.addEventListener( 'toggle', function () { keep( key, g.open ? '1' : '0' ); } );
		}, nav );
	}

	// An open tab at the far end of a phone screen is brought into view.
	each( '.hpu-tabs [aria-current]', function ( a ) { a.parentNode.scrollLeft = a.offsetLeft - a.parentNode.offsetLeft - 40; } );

	window.HandypayToast = toast;
	window.HandypayConfirm = confirmBox;
	if ( app.flash && app.flash.message ) { toast( app.flash.message, { type: app.flash.type } ); }
} )();
