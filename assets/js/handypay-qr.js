/**
 * QR codes, drawn in the browser. No library and no outside service: the link
 * never leaves the page.
 *
 * Follows ISO/IEC 18004 for what a payment link needs: text as bytes, error
 * level M (still readable with about 15% of it damaged), versions 1 to 10, which
 * is up to 213 characters.
 *
 *   data-handypay-qr="text"         the code is drawn in this element
 *   data-handypay-qr-save="png|svg" saves the page's code as a file
 *   HandypayQR.matrix( text )       rows of true (dark) and false, or null when the text is too long
 */
( function () {
	'use strict';

	// Per version: error codewords in a block, then blocks and their data codewords, for level M.
	var BLOCKS = [ null, [ 10, 1, 16 ], [ 16, 1, 28 ], [ 26, 1, 44 ], [ 18, 2, 32 ], [ 24, 2, 43 ], [ 16, 4, 27 ], [ 18, 4, 31 ], [ 22, 2, 38, 2, 39 ], [ 22, 3, 36, 2, 37 ], [ 26, 4, 43, 1, 44 ] ];
	// Per version: centres of the small squares.
	var ALIGN = [ null, [], [ 6, 18 ], [ 6, 22 ], [ 6, 26 ], [ 6, 30 ], [ 6, 34 ], [ 6, 22, 38 ], [ 6, 24, 42 ], [ 6, 26, 46 ], [ 6, 28, 50 ] ];

	// ── Error correction: arithmetic in GF(256), polynomial 0x11d ───────────
	function times( a, b ) {
		var r = 0;
		for ( ; b; b >>= 1, a = a << 1 ^ ( a & 128 ? 0x11d : 0 ) ) { if ( b & 1 ) { r ^= a; } }
		return r;
	}
	/** Remainder of the data divided by ( x - 1 )( x - 2 )( x - 4 )... with `count` factors. */
	function correction( data, count ) {
		var divisor = [ 1 ], root = 1, rest = [], i, j;
		for ( i = 0; i < count; i++, root = times( root, 2 ) ) {
			divisor.push( 0 );
			for ( j = divisor.length - 1; j > 0; j-- ) { divisor[ j ] ^= times( divisor[ j - 1 ], root ); }
			rest.push( 0 );
		}
		data.forEach( function ( byte ) {
			var factor = byte ^ rest.shift();
			rest.push( 0 );
			for ( j = 0; j < count; j++ ) { rest[ j ] ^= times( divisor[ j + 1 ], factor ); }
		} );
		return rest;
	}

	function dataSize( version ) {
		var b = BLOCKS[ version ];
		return b[ 1 ] * b[ 2 ] + ( b[ 3 ] ? b[ 3 ] * b[ 4 ] : 0 );
	}

	/** Text to codewords: mode, length, bytes, padding, error correction, interleaved. */
	function codewords( bytes, version ) {
		var size = dataSize( version ), bits = [], out = [], i, blocks = [], b = BLOCKS[ version ], at = 0;
		var put = function ( value, length ) { while ( length-- ) { bits.push( value >> length & 1 ); } };
		put( 4, 4 );
		put( bytes.length, version < 10 ? 8 : 16 );
		bytes.forEach( function ( byte ) { put( byte, 8 ); } );
		put( 0, Math.min( 4, size * 8 - bits.length ) );
		put( 0, ( 8 - bits.length % 8 ) % 8 );
		for ( i = 0; bits.length < size * 8; i++ ) { put( i % 2 ? 0x11 : 0xec, 8 ); }
		for ( i = 0; i < bits.length; i += 8 ) { out.push( parseInt( bits.slice( i, i + 8 ).join( '' ), 2 ) ); }

		[ 1, 3 ].forEach( function ( group ) {
			for ( i = 0; i < ( b[ group ] || 0 ); i++, at += b[ group + 1 ] ) {
				var data = out.slice( at, at + b[ group + 1 ] );
				blocks.push( { data: data, ec: correction( data, b[ 0 ] ) } );
			}
		} );
		var woven = [];
		[ 'data', 'ec' ].forEach( function ( part ) {
			for ( i = 0; i < 50; i++ ) { // no block is longer
				blocks.forEach( function ( block ) { if ( i < block[ part ].length ) { woven.push( block[ part ][ i ] ); } } );
			}
		} );
		return woven;
	}

	var MASKS = [
		function ( x, y ) { return ( x + y ) % 2; },
		function ( x, y ) { return y % 2; },
		function ( x ) { return x % 3; },
		function ( x, y ) { return ( x + y ) % 3; },
		function ( x, y ) { return ( Math.floor( x / 3 ) + Math.floor( y / 2 ) ) % 2; },
		function ( x, y ) { return x * y % 2 + x * y % 3; },
		function ( x, y ) { return ( x * y % 2 + x * y % 3 ) % 2; },
		function ( x, y ) { return ( ( x + y ) % 2 + x * y % 3 ) % 2; }
	];

	/** Value followed by its check bits. */
	function withCheck( value, divisor, bits ) {
		var rest = value;
		for ( var i = 0; i < bits; i++ ) { rest = rest << 1 ^ ( rest >> bits - 1 & 1 ? divisor : 0 ); }
		return value << bits | rest;
	}

	/** How hard a pattern is to scan, by the four rules of the standard. Lower is better. */
	function penalty( m ) {
		var n = m.length, score = 0, dark = 0, x, y;
		var lines = m.concat( m.map( function ( row, i ) { return m.map( function ( r ) { return r[ i ]; } ); } ) );
		lines.forEach( function ( line ) {
			var text = line.map( Number ).join( '' );
			( text.match( /0{5,}|1{5,}/g ) || [] ).forEach( function ( run ) { score += run.length - 2; } );
			for ( var i = 0; i + 11 <= n; i++ ) {
				var piece = text.substr( i, 11 );
				if ( '10111010000' === piece || '00001011101' === piece ) { score += 40; }
			}
		} );
		for ( y = 0; y < n; y++ ) {
			for ( x = 0; x < n; x++ ) {
				dark += m[ y ][ x ] ? 1 : 0;
				if ( x && y && m[ y ][ x ] === m[ y ][ x - 1 ] && m[ y ][ x ] === m[ y - 1 ][ x ] && m[ y ][ x ] === m[ y - 1 ][ x - 1 ] ) { score += 3; }
			}
		}
		return score + 10 * Math.floor( Math.abs( dark * 20 - n * n * 10 ) / ( n * n ) );
	}

	function matrix( text ) {
		var bytes = Array.prototype.slice.call( new TextEncoder().encode( text ) );
		var version = 1;
		while ( version <= 10 && bytes.length > dataSize( version ) - ( version < 10 ? 2 : 3 ) ) { version++; }
		if ( version > 10 ) { return null; }

		var n = 17 + 4 * version, m = [], fixed = [], x, y, i;
		for ( y = 0; y < n; y++ ) { m.push( new Array( n ).fill( false ) ); fixed.push( new Array( n ).fill( false ) ); }
		var set = function ( x, y, dark ) { if ( x >= 0 && y >= 0 && x < n && y < n ) { m[ y ][ x ] = !! dark; fixed[ y ][ x ] = true; } };

		// The dotted lines, the three big squares with their white edge, the small squares.
		for ( i = 0; i < n; i++ ) { set( 6, i, i % 2 === 0 ); set( i, 6, i % 2 === 0 ); }
		[ [ 3, 3 ], [ n - 4, 3 ], [ 3, n - 4 ] ].forEach( function ( c ) {
			for ( y = -4; y <= 4; y++ ) { for ( x = -4; x <= 4; x++ ) { i = Math.max( Math.abs( x ), Math.abs( y ) ); set( c[ 0 ] + x, c[ 1 ] + y, i !== 2 && i !== 4 ); } }
		} );
		ALIGN[ version ].forEach( function ( cy, row, all ) {
			all.forEach( function ( cx, col ) {
				if ( ( ! row && ! col ) || ( ! row && col === all.length - 1 ) || ( row === all.length - 1 && ! col ) ) { return; } // the big squares are there
				for ( y = -2; y <= 2; y++ ) { for ( x = -2; x <= 2; x++ ) { set( cx + x, cy + y, Math.max( Math.abs( x ), Math.abs( y ) ) !== 1 ); } }
			} );
		} );

		// Level and mask, twice. Level M is 00, so the value is the mask itself.
		var format = function ( mask ) {
			var bits = withCheck( mask, 0x537, 10 ) ^ 0x5412;
			for ( i = 0; i < 15; i++ ) {
				var bit = bits >> i & 1;
				if ( i < 8 ) { set( n - 1 - i, 8, bit ); } else { set( 8, n - 15 + i, bit ); }
				if ( i < 6 ) { set( 8, i, bit ); } else if ( i < 8 ) { set( 8, i + 1, bit ); } else if ( 8 === i ) { set( 7, 8, bit ); } else { set( 14 - i, 8, bit ); }
			}
			set( 8, n - 8, true );
		};
		format( 0 );
		if ( version > 6 ) {
			var info = withCheck( version, 0x1f25, 12 );
			for ( i = 0; i < 18; i++ ) { set( n - 11 + i % 3, Math.floor( i / 3 ), info >> i & 1 ); set( Math.floor( i / 3 ), n - 11 + i % 3, info >> i & 1 ); }
		}

		// The data, in columns of two from right to left, up and down in turn.
		var words = codewords( bytes, version ), at = 0, up = true;
		for ( x = n - 1; x > 0; x -= 2, up = ! up ) {
			if ( 6 === x ) { x--; }
			for ( i = 0; i < n; i++ ) {
				y = up ? n - 1 - i : i;
				[ x, x - 1 ].forEach( function ( col ) {
					if ( ! fixed[ y ][ col ] ) { m[ y ][ col ] = at < words.length * 8 && !! ( words[ at >> 3 ] >> 7 - ( at & 7 ) & 1 ); at++; }
				} );
			}
		}

		var plain = m, best = null, lowest = Infinity;
		MASKS.forEach( function ( mask, number ) {
			m = plain.map( function ( row, y ) { return row.map( function ( dark, x ) { return fixed[ y ][ x ] ? dark : dark !== ! mask( x, y ); } ); } );
			format( number );
			var score = penalty( m );
			if ( score < lowest ) { lowest = score; best = m; }
		} );
		return best;
	}

	// ── Drawing. Four empty squares around the code are part of it. ─────────

	/** Calls draw( x, y, length ) for every dark run. */
	function runs( m, draw ) {
		m.forEach( function ( row, y ) {
			for ( var x = 0, from; x < row.length; x++ ) {
				for ( from = x; row[ x ]; ) { x++; }
				if ( x > from ) { draw( from + 4, y + 4, x - from ); }
			}
		} );
	}

	function svg( m ) {
		var size = m.length + 8, path = '';
		runs( m, function ( x, y, length ) { path += 'M' + x + ' ' + y + 'h' + length + 'v1h-' + length + 'z'; } );
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' + size + ' ' + size + '" shape-rendering="crispEdges"><path fill="#fff" d="M0 0h' + size + 'v' + size + 'H0z"/><path fill="#000" d="' + path + '"/></svg>';
	}

	function png( m, done ) {
		var canvas = document.createElement( 'canvas' ), size = m.length + 8, scale = Math.ceil( 1200 / size ), c = canvas.getContext( '2d' );
		canvas.width = canvas.height = size * scale;
		c.fillStyle = '#fff';
		c.fillRect( 0, 0, canvas.width, canvas.height );
		c.fillStyle = '#000';
		runs( m, function ( x, y, length ) { c.fillRect( x * scale, y * scale, length * scale, scale ); } );
		canvas.toBlob( done );
	}

	window.HandypayQR = { matrix: matrix, svg: svg };

	var place = document.querySelector( '[data-handypay-qr]' );
	var code = place && matrix( place.getAttribute( 'data-handypay-qr' ) );
	if ( ! place ) { return; }
	if ( ! code ) {
		place.textContent = place.getAttribute( 'data-too-long' );
	} else {
		place.innerHTML = svg( code );
		place.firstChild.setAttribute( 'role', 'img' );
		place.firstChild.setAttribute( 'aria-label', place.getAttribute( 'data-label' ) );
	}
	Array.prototype.forEach.call( document.querySelectorAll( '[data-handypay-qr-save]' ), function ( button ) {
		button.disabled = ! code;
		button.addEventListener( 'click', function () {
			var type = button.getAttribute( 'data-handypay-qr-save' );
			var save = function ( blob ) {
				var a = document.createElement( 'a' );
				a.href = URL.createObjectURL( blob );
				a.download = button.closest( '[data-handypay-qr-file]' ).getAttribute( 'data-handypay-qr-file' ) + '.' + type;
				a.click();
				setTimeout( function () { URL.revokeObjectURL( a.href ); }, 1000 );
			};
			if ( 'png' === type ) { png( code, save ); } else { save( new Blob( [ svg( code ) ], { type: 'image/svg+xml' } ) ); }
		} );
	} );
} )();
