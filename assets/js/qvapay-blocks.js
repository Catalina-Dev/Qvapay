( function () {
	'use strict';

	var settings = window.wc.wcSettings.getSetting( 'qvapay_data', {} );
	var decodeEntities = window.wp.htmlEntities.decodeEntities;
	var labelText = decodeEntities( settings.title || 'Pagar con QvaPay' );
	var description = decodeEntities(
		settings.description || 'Serás redirigido a QvaPay para completar el pago de forma segura.'
	);
	var label = settings.icon
		? window.wp.element.createElement(
				'span',
				{ style: { display: 'inline-flex', alignItems: 'center', gap: '8px' } },
				window.wp.element.createElement( 'img', {
					src: settings.icon,
					alt: '',
					width: 22,
					height: 22,
				} ),
				labelText
		  )
		: labelText;
	var content = window.wp.element.createElement(
		'p',
		{ className: 'wc-qvapay-blocks__description' },
		description
	);

	window.wc.wcBlocksRegistry.registerPaymentMethod( {
		name: 'qvapay',
		label: label,
		ariaLabel: labelText,
		content: content,
		edit: content,
		canMakePayment: function () {
			return true;
		},
		supports: {
			features: settings.supports || [ 'products' ],
		},
	} );
} )();
