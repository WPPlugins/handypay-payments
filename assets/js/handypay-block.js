/**
 * HandyPay pay-button — Gutenberg block editor script (no build step).
 * Dynamic block: the markup is rendered server-side via the [handypay_pay]
 * shortcode; here we only provide the editor controls + a live preview.
 */
( function ( blocks, element, blockEditor, components, serverSideRender, i18n ) {
	'use strict';
	var e = element.createElement;
	var __ = i18n.__;
	var InspectorControls = blockEditor.InspectorControls;
	var useBlockProps = blockEditor.useBlockProps;
	var PanelBody = components.PanelBody;
	var TextControl = components.TextControl;
	var SelectControl = components.SelectControl;
	var SSR = serverSideRender;
	var blockData = window.HandypayBlockData || {};
	var defaultCurrency = blockData.currency || 'USD';
	var currencyOptions = blockData.currencyOptions || [ 'USD' ];

	/**
	 * What the server will charge for the typed amount, or '' when the way it is
	 * written could be read two ways (50,00 would become 5,000.00).
	 */
	function readAmount( typed ) {
		var plain = String( typed ).replace( /[^0-9.,]/g, '' );
		if ( ! /^(\d+|\d{1,3}(,\d{3})+)(\.\d{1,2})?$/.test( plain ) ) { return ''; }
		return parseFloat( plain.replace( /,/g, '' ) ).toFixed( 2 );
	}

	blocks.registerBlockType( 'handypay/pay-button', {
		apiVersion: 2,
		title: __( 'HandyPay Button', 'handypay' ),
		description: __( 'A pay button powered by HandyPay.', 'handypay' ),
		icon: 'cart',
		category: 'widgets',
		keywords: [ 'pay', 'payment', 'checkout', 'handypay' ],
		supports: { align: [ 'left', 'center', 'right' ], html: false },
		attributes: {
			amount: { type: 'string', default: '' },
			// No real default: the editor leaves out a value that equals the default.
			currency: { type: 'string', default: '' },
			description: { type: 'string', default: '' },
			buttonText: { type: 'string', default: '' },
			link: { type: 'string', default: '' },
			bgColor: { type: 'string', default: '' },
			textColor: { type: 'string', default: '' },
			hoverBg: { type: 'string', default: '' },
			radius: { type: 'string', default: '' },
			paddingX: { type: 'string', default: '' },
			paddingY: { type: 'string', default: '' },
			fontSize: { type: 'string', default: '' },
			fontWeight: { type: 'string', default: '' },
			font: { type: 'string', default: '' },
			size: { type: 'string', default: '' },
			align: { type: 'string', default: '' }
		},

		edit: function ( props ) {
			var a = props.attributes;
			var set = props.setAttributes;
			var blockProps = useBlockProps();
			// A new block writes its currency into the page at once. An older block
			// that has a price but no currency is left for a person to decide: it
			// may have changed currency by itself in an earlier version.
			element.useEffect( function () {
				if ( ! a.currency && ! a.amount && ! a.link ) {
					var editor = window.wp.data && window.wp.data.dispatch( 'core/block-editor' );
					if ( editor && editor.__unstableMarkNextChangeAsNotPersistent ) {
						editor.__unstableMarkNextChangeAsNotPersistent(); // not a step of its own in Undo
					}
					set( { currency: defaultCurrency } );
				}
			}, [] );
			var charges = '';
			if ( a.link ) {
				charges = __( 'Charges the price and currency of the saved button', 'handypay' ) + ' "' + a.link + '".';
			} else if ( a.amount && ! readAmount( a.amount ) ) {
				charges = __( 'Write the amount like 50.00, with a point before the cents.', 'handypay' );
			} else if ( a.amount && a.currency ) {
				charges = __( 'Charges', 'handypay' ) + ' ' + readAmount( a.amount ) + ' ' + a.currency;
			} else if ( a.amount ) {
				charges = __( 'No currency is saved with this button. It charges your default currency:', 'handypay' ) + ' ' + readAmount( a.amount ) + ' ' + defaultCurrency + '. ' + __( 'Choose the currency under Payment, then update the page.', 'handypay' );
			}
			var field = function ( label, key, help ) {
				return e( TextControl, {
					label: label,
					help: help,
					value: a[ key ],
					onChange: function ( v ) { var o = {}; o[ key ] = v; set( o ); }
				} );
			};

			return e(
				'div',
				blockProps,
				e(
					InspectorControls,
					{},
					e(
						PanelBody,
						{ title: __( 'Payment', 'handypay' ), initialOpen: true },
						field( __( 'Amount', 'handypay' ), 'amount', __( 'e.g. 50.00. Leave blank if using a saved link.', 'handypay' ) ),
						e( SelectControl, {
							label: __( 'Currency', 'handypay' ),
							value: a.currency,
							options: ( a.currency ? [] : [ { label: __( 'Choose a currency', 'handypay' ), value: '' } ] ).concat( currencyOptions.map( function ( c ) { return { label: c, value: c }; } ) ),
							onChange: function ( v ) { set( { currency: v } ); }
						} ),
						field( __( 'Description', 'handypay' ), 'description' ),
						field( __( 'Saved link slug', 'handypay' ), 'link', __( 'Optional. Use a Payment Button you created under HandyPay → Buttons.', 'handypay' ) )
					),
					e(
						PanelBody,
						{ title: __( 'Appearance', 'handypay' ), initialOpen: false },
						field( __( 'Button text', 'handypay' ), 'buttonText' ),
						e( SelectControl, {
							label: __( 'Size', 'handypay' ),
							value: a.size,
							options: [
								{ label: __( 'Default', 'handypay' ), value: '' },
								{ label: __( 'Small', 'handypay' ), value: 'sm' },
								{ label: __( 'Medium', 'handypay' ), value: 'md' },
								{ label: __( 'Large', 'handypay' ), value: 'lg' }
							],
							onChange: function ( v ) { set( { size: v } ); }
						} ),
						field( __( 'Background colour (hex)', 'handypay' ), 'bgColor', '#11ac35' ),
						field( __( 'Text colour (hex)', 'handypay' ), 'textColor', '#ffffff' ),
						field( __( 'Hover background (hex)', 'handypay' ), 'hoverBg' ),
						field( __( 'Corner radius (px)', 'handypay' ), 'radius' ),
						field( __( 'Padding X (px)', 'handypay' ), 'paddingX' ),
						field( __( 'Padding Y (px)', 'handypay' ), 'paddingY' ),
						field( __( 'Font size (px)', 'handypay' ), 'fontSize' ),
						field( __( 'Font weight', 'handypay' ), 'fontWeight', __( 'e.g. 600', 'handypay' ) ),
						e( SelectControl, {
							label: __( 'Font', 'handypay' ),
							value: a.font,
							options: ( window.HandypayBlockData && window.HandypayBlockData.fonts ) || [ { label: __( 'Default', 'handypay' ), value: '' } ],
							onChange: function ( v ) { set( { font: v } ); }
						} )
					)
				),
				// Not clickable here: a click selects the block instead of opening the payment page.
				e( components.Disabled, {}, e( SSR, {
					block: 'handypay/pay-button',
					attributes: a,
					httpMethod: 'POST'
				} ) ),
				charges ? e( 'p', { style: { margin: '6px 0 0', fontSize: '12px', opacity: 0.75 } }, charges ) : null
			);
		},

		save: function () { return null; }
	} );
} )( window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components, window.wp.serverSideRender, window.wp.i18n );
