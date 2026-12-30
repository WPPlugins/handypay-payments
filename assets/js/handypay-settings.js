/**
 * Live preview of the pay button, in Settings and in the setup steps.
 *
 *   data-hp-look="name"   a field; name is the setting it changes
 *   data-hp-color="id"    colour picker for the text field with that id
 *   data-hp-preset="{}"   button that fills in several fields at once
 */
( function () {
	'use strict';
	var preview = document.querySelector( '[data-hp-preview]' );
	if ( ! preview ) { return; }

	var each = function ( sel, fn ) { Array.prototype.forEach.call( document.querySelectorAll( sel ), fn ); };
	var field = function ( name ) { return document.querySelector( '[data-hp-look="' + name + '"]' ); };
	var sizes = { button_radius: '--handypay-radius', button_padding_y: '--handypay-padding-y', button_padding_x: '--handypay-padding-x', button_font_size: '--handypay-font-size' };
	var plain = { button_bg: '--handypay-bg', button_text_color: '--handypay-text', button_hover_bg: '--handypay-hover-bg', button_font_weight: '--handypay-font-weight' };
	var sheet;

	function font( option ) {
		preview.style.setProperty( '--handypay-font-family', option.getAttribute( 'data-family' ) );
		if ( ! sheet ) { sheet = document.head.appendChild( document.createElement( 'link' ) ); sheet.rel = 'stylesheet'; }
		sheet.href = option.getAttribute( 'data-stylesheet' );
	}

	function show( el ) {
		var name = el.getAttribute( 'data-hp-look' );
		if ( ! el.checkValidity() ) { return; } // half a colour, or a size out of range
		if ( 'button_text' === name ) { preview.querySelector( '.handypay-button__label' ).textContent = el.value; }
		if ( 'button_font_family' === name ) { font( el.options[ el.selectedIndex ] ); }
		if ( sizes[ name ] ) { preview.style.setProperty( sizes[ name ], el.value + 'px' ); }
		if ( plain[ name ] ) { preview.style.setProperty( plain[ name ], el.value ); }
	}

	// Which of Small, Medium and Large the sizes add up to, if any.
	function mark() {
		each( '[data-hp-preset]', function ( b ) {
			var want = JSON.parse( b.getAttribute( 'data-hp-preset' ) );
			b.setAttribute( 'aria-pressed', Object.keys( want ).every( function ( k ) { return field( k ).value === String( want[ k ] ); } ) ? 'true' : 'false' );
		} );
	}

	each( '[data-hp-look]', function ( el ) { el.addEventListener( 'input', function () { show( el ); mark(); } ); } );
	each( '[data-hp-color]', function ( picker ) {
		var text = document.getElementById( picker.getAttribute( 'data-hp-color' ) );
		picker.addEventListener( 'input', function () { text.value = picker.value; show( text ); } );
		text.addEventListener( 'input', function () {
			var hex = text.value.replace( /^#(.)(.)(.)$/, '#$1$1$2$2$3$3' );
			if ( /^#[0-9a-f]{6}$/i.test( hex ) ) { picker.value = hex.toLowerCase(); }
		} );
	} );
	each( '[data-hp-preset]', function ( b ) {
		b.addEventListener( 'click', function () {
			var want = JSON.parse( b.getAttribute( 'data-hp-preset' ) );
			Object.keys( want ).forEach( function ( k ) { field( k ).value = want[ k ]; show( field( k ) ); } );
			mark();
		} );
	} );

	// A browser cannot point at a wrong value inside a closed section.
	document.addEventListener( 'invalid', function ( ev ) { var d = ev.target.closest( 'details' ); if ( d ) { d.open = true; } }, true );

	mark();
	if ( field( 'button_font_family' ) ) { show( field( 'button_font_family' ) ); }
} )();
