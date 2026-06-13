/**
 * HandyPay Payments — admin UX primitives: sonner-style toasts + a confirm
 * dialog for verifying destructive actions (refunds, dispute submission). No deps.
 *
 * Public API:
 *   HandypayToast(message, { type:'success'|'error'|'info', duration })
 *   HandypayConfirm({ title, message, confirmText, cancelText, danger }) -> Promise<bool>
 *
 * Auto-wiring:
 *   <a data-handypay-confirm="...">   → dialog then navigate
 *   <form data-handypay-confirm="..."> → dialog then submit
 *   [data-handypay-toast]              → toast on click
 */
( function () {
	'use strict';
	var L = ( window.HandypayApp && window.HandypayApp.i18n ) || {};
	var T = { confirm: L.confirm || 'Confirm', cancel: L.cancel || 'Cancel', title: L.confirmTitle || 'Are you sure?' };

	var wrap = null;
	function ensureWrap() { if ( !wrap ) { wrap = document.createElement( 'div' ); wrap.className = 'hp-toasts'; document.body.appendChild( wrap ); } return wrap; }
	function toast( message, opts ) {
		opts = opts || {};
		var type = opts.type || 'info';
		var t = document.createElement( 'div' ); t.className = 'hp-toast hp-toast--' + type; t.setAttribute( 'role', 'status' );
		var dot = document.createElement( 'span' ); dot.className = 'hp-toast__icon'; dot.innerHTML = icon( type );
		var msg = document.createElement( 'span' ); msg.className = 'hp-toast__msg'; msg.textContent = message;
		var x = document.createElement( 'button' ); x.className = 'hp-toast__x'; x.type = 'button'; x.setAttribute( 'aria-label', T.cancel ); x.innerHTML = '&times;';
		t.appendChild( dot ); t.appendChild( msg ); t.appendChild( x );
		ensureWrap().appendChild( t );
		requestAnimationFrame( function () { t.classList.add( 'is-in' ); } );
		var to = setTimeout( close, opts.duration || 4200 );
		function close() { clearTimeout( to ); t.classList.add( 'is-out' ); setTimeout( function () { if ( t.parentNode ) t.parentNode.removeChild( t ); }, 240 ); }
		x.addEventListener( 'click', close );
		return close;
	}
	function icon( type ) {
		if ( type === 'success' ) return '<svg viewBox="0 0 20 20" width="16" height="16" fill="currentColor"><path d="M7.5 13.6 3.8 9.9l1.3-1.32 2.4 2.4 6.4-6.4L15.2 6z"/></svg>';
		if ( type === 'error' ) return '<svg viewBox="0 0 20 20" width="16" height="16" fill="currentColor"><path d="M10 1a9 9 0 100 18A9 9 0 0010 1zm1 13H9v-2h2zm0-4H9V5h2z"/></svg>';
		return '<svg viewBox="0 0 20 20" width="16" height="16" fill="currentColor"><path d="M10 1a9 9 0 100 18A9 9 0 0010 1zm1 5H9V4h2zm0 9H9V8h2z"/></svg>';
	}

	function confirmDialog( opts ) {
		opts = opts || {};
		return new Promise( function ( resolve ) {
			var ov = document.createElement( 'div' ); ov.className = 'hp-dialog';
			var card = document.createElement( 'div' ); card.className = 'hp-dialog__card'; card.setAttribute( 'role', 'alertdialog' ); card.setAttribute( 'aria-modal', 'true' );
			var h = document.createElement( 'h2' ); h.className = 'hp-dialog__title'; h.textContent = opts.title || T.title;
			var p = document.createElement( 'p' ); p.className = 'hp-dialog__msg'; p.textContent = opts.message || '';
			var foot = document.createElement( 'div' ); foot.className = 'hp-dialog__foot';
			var cancel = document.createElement( 'button' ); cancel.type = 'button'; cancel.className = 'hp-dialog__btn'; cancel.textContent = opts.cancelText || T.cancel;
			var ok = document.createElement( 'button' ); ok.type = 'button'; ok.className = 'hp-dialog__btn hp-dialog__btn--primary' + ( opts.danger ? ' is-danger' : '' ); ok.textContent = opts.confirmText || T.confirm;
			foot.appendChild( cancel ); foot.appendChild( ok );
			card.appendChild( h ); if ( opts.message ) card.appendChild( p ); card.appendChild( foot );
			ov.appendChild( card ); document.body.appendChild( ov );
			requestAnimationFrame( function () { ov.classList.add( 'is-in' ); } );
			ok.focus();
			function done( v ) { ov.classList.remove( 'is-in' ); document.removeEventListener( 'keydown', onKey ); setTimeout( function () { if ( ov.parentNode ) ov.parentNode.removeChild( ov ); }, 200 ); resolve( v ); }
			function onKey( e ) { if ( e.key === 'Escape' ) done( false ); }
			cancel.addEventListener( 'click', function () { done( false ); } );
			ok.addEventListener( 'click', function () { done( true ); } );
			ov.addEventListener( 'click', function ( e ) { if ( e.target === ov ) done( false ); } );
			document.addEventListener( 'keydown', onKey );
		} );
	}

	document.addEventListener( 'click', function ( ev ) {
		var t = ev.target; if ( !t || !t.closest ) return;
		var a = t.closest( 'a[data-handypay-confirm]' );
		if ( a ) {
			ev.preventDefault();
			confirmDialog( {
				title: a.getAttribute( 'data-handypay-confirm-title' ) || T.title,
				message: a.getAttribute( 'data-handypay-confirm' ),
				confirmText: a.getAttribute( 'data-handypay-confirm-ok' ) || T.confirm,
				danger: a.hasAttribute( 'data-handypay-danger' )
			} ).then( function ( okq ) { if ( okq ) { window.location.assign( a.getAttribute( 'href' ) ); } } );
			return;
		}
		var tb = t.closest( '[data-handypay-toast]' );
		if ( tb ) { toast( tb.getAttribute( 'data-handypay-toast' ), { type: tb.getAttribute( 'data-handypay-toast-type' ) || 'success' } ); }
	} );

	document.addEventListener( 'submit', function ( ev ) {
		var f = ev.target;
		if ( !f || !f.getAttribute || !f.hasAttribute( 'data-handypay-confirm' ) || f.__hpOk ) return;
		ev.preventDefault();
		confirmDialog( {
			title: f.getAttribute( 'data-handypay-confirm-title' ) || T.title,
			message: f.getAttribute( 'data-handypay-confirm' ),
			confirmText: f.getAttribute( 'data-handypay-confirm-ok' ) || T.confirm,
			danger: true
		} ).then( function ( okq ) { if ( okq ) { f.__hpOk = true; f.submit(); } } );
	}, true );

	window.HandypayToast = toast;
	window.HandypayConfirm = confirmDialog;
	var flash = window.HandypayApp && window.HandypayApp.flash;
	if ( flash && flash.message ) { toast( flash.message, { type: flash.type || 'success' } ); }

	// ── Sortable tables ──────────────────────────────────────────────────────
	function numify( s ) { var n = String( s ).replace( /[^0-9.\-]/g, '' ); return n === '' ? null : parseFloat( n ); }
	function cellKey( row, idx ) {
		var c = row.children[ idx ];
		if ( !c ) { return ''; }
		var d = c.getAttribute( 'data-sort' );
		return ( d !== null && d !== undefined ) ? d : c.textContent.trim();
	}
	function makeSortable( table ) {
		var ths = [].slice.call( table.querySelectorAll( 'thead th' ) );
		ths.forEach( function ( th, idx ) {
			if ( th.hasAttribute( 'data-nosort' ) || !th.textContent.trim() ) { return; }
			th.classList.add( 'is-sortable' );
			th.addEventListener( 'click', function () {
				var tbody = table.querySelector( 'tbody' );
				if ( !tbody ) { return; }
				var rows = [].slice.call( tbody.querySelectorAll( 'tr' ) ).filter( function ( r ) { return r.children.length > idx; } );
				if ( rows.length < 2 ) { return; }
				var asc = th.getAttribute( 'data-dir' ) !== 'asc';
				ths.forEach( function ( t ) { if ( t !== th ) { t.removeAttribute( 'data-dir' ); } } );
				th.setAttribute( 'data-dir', asc ? 'asc' : 'desc' );
				var allNum = rows.every( function ( r ) { return numify( cellKey( r, idx ) ) !== null; } );
				rows.sort( function ( a, b ) {
					var ka = cellKey( a, idx ), kb = cellKey( b, idx );
					return allNum ? ( numify( ka ) - numify( kb ) ) : ka.localeCompare( kb, undefined, { numeric: true } );
				} );
				if ( !asc ) { rows.reverse(); }
				rows.forEach( function ( r ) { tbody.appendChild( r ); } );
			} );
		} );
	}
	[].slice.call( document.querySelectorAll( '.hp-table' ) ).forEach( makeSortable );
} )();
