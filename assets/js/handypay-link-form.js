/**
 * Payment button form: colour pickers, and a preview that is the real payment
 * page, kept in step with what is typed. Which fields belong to which choice is
 * done in CSS.
 */
( function () {
	'use strict';
	var form = document.querySelector( '.hpu-linkform' );
	var frame = form && form.querySelector( '[data-handypay-preview-of]' );
	if ( ! frame ) { return; }
	var look = JSON.parse( frame.getAttribute( 'data-handypay-preview-of' ) );

	// ── Colour picker and its text field ────────────────────────────────────
	Array.prototype.forEach.call( form.querySelectorAll( '[data-color-for]' ), function ( picker ) {
		var text = document.getElementById( picker.getAttribute( 'data-color-for' ) );
		picker.addEventListener( 'input', function () { text.value = picker.value; } );
		text.addEventListener( 'input', function () { if ( /^#[0-9a-f]{6}$/i.test( text.value ) ) { picker.value = text.value; } } );
	} );

	// ── Preview ─────────────────────────────────────────────────────────────
	function typed( name ) { var el = form.elements[ name ]; return el ? el.value.trim() : ''; }
	/** What is typed, or the default from Settings that the empty field shows. */
	function orDefault( name ) { return typed( name ) || form.elements[ name ].placeholder; }
	/** Cents, or 0 while it is not an amount. The server has the last word. */
	function cents( text ) { return /^(\d{1,12}|[1-9]\d{0,2}(,\d{3})+)(\.\d{1,2})?$/.test( text ) ? Math.round( parseFloat( text.replace( /,/g, '' ) ) * 100 ) : 0; }
	function money( value, short ) {
		var parts = ( value / 100 ).toFixed( short && 0 === value % 100 ? 0 : 2 ).split( '.' );
		return look.symbols[ typed( 'currency' ) ] + parts[ 0 ].replace( /\B(?=(\d{3})+$)/g, look.comma ) + ( parts[ 1 ] ? look.point + parts[ 1 ] : '' );
	}

	function paint() {
		var doc = frame.contentDocument;
		if ( ! doc || ! doc.querySelector( '[data-part="name"]' ) ) { return; }
		var part = function ( name ) { return doc.querySelector( '[data-part="' + name + '"]' ); };
		var custom = '1' === typed( 'custom_amount' );
		var currency = typed( 'currency' );
		var about = typed( 'description' );

		part( 'name' ).textContent = typed( 'name' ) || look.name;
		part( 'description' ).hidden = ! about;
		part( 'description' ).innerHTML = about.indexOf( '<' ) < 0 ? about.replace( /\n/g, '<br>' ) : about; // the frame runs no scripts
		part( 'fixed' ).hidden = custom;
		part( 'fixed' ).children[ 0 ].textContent = money( cents( typed( 'amount' ) ) );
		part( 'fixed' ).children[ 1 ].textContent = currency;

		part( 'custom' ).hidden = ! custom;
		part( 'symbol' ).textContent = look.symbols[ currency ].trim();
		part( 'currency' ).textContent = currency;
		part( 'min' ).hidden = ! cents( typed( 'min' ) );
		part( 'min' ).textContent = look.min.replace( '%s', money( cents( typed( 'min' ) ) ) + ' ' + currency );
		var suggested = cents( typed( 'suggested' ) );
		doc.getElementById( 'handypay-amount' ).value = suggested ? ( suggested / 100 ).toFixed( 2 ) : '';
		var quick = Array.prototype.map.call( form.querySelectorAll( '[name="quick[]"]' ), function ( el ) { return cents( el.value.trim() ); } )
			.filter( function ( n, i, all ) { return n && all.indexOf( n ) === i; } ).sort( function ( a, b ) { return a - b; } );
		part( 'quick' ).hidden = ! quick.length;
		part( 'quick' ).textContent = '';
		quick.forEach( function ( n ) {
			var b = doc.createElement( 'button' );
			b.textContent = money( n, true );
			b.setAttribute( 'aria-pressed', n === suggested ? 'true' : 'false' );
			part( 'quick' ).appendChild( b );
		} );

		part( 'email' ).hidden = ! form.elements.require_email.checked;
		part( 'fees' ).hidden = '1' !== typed( 'pass_fees' );
		doc.querySelector( '.handypay-button__label' ).textContent = orDefault( 'button_text' );
		var css = doc.querySelector( '.handypay-pay' ).style;
		css.setProperty( '--handypay-bg', orDefault( 'button_bg' ) );
		css.setProperty( '--handypay-text', orDefault( 'button_text_color' ) );
		css.setProperty( '--handypay-hover-bg', orDefault( 'button_hover_bg' ) );
		css.setProperty( '--handypay-radius', Math.min( 40, Math.max( 0, parseInt( orDefault( 'button_radius' ), 10 ) || 0 ) ) + 'px' );
		frame.style.height = doc.querySelector( 'main' ).offsetHeight + 48 + 'px';
	}

	form.addEventListener( 'input', paint );
	form.addEventListener( 'change', paint );
	frame.addEventListener( 'load', paint );
	window.addEventListener( 'resize', paint );
	paint();
} )();
