/**
 * Aviso de «te faltan X para el envío gratis» en los bloques de carrito y de pago.
 *
 * El importe lo calcula el servidor y llega en la respuesta del carrito de la Store API
 * (extensions.apg_free_shipping.aviso), ya limpio. Aquí sólo se escucha el almacén del carrito
 * y se pinta el aviso encima del bloque, fuera del árbol de React para que no lo borre al repintar.
 */
( function () {
	'use strict';

	var ALMACEN = 'wc/store/cart';
	var ultimo  = null;

	function pinta( html ) {
		var bloques = document.querySelectorAll( '.wp-block-woocommerce-cart, .wp-block-woocommerce-checkout' );

		Array.prototype.forEach.call( bloques, function ( bloque ) {
			var caja = bloque.previousElementSibling;

			if ( ! caja || ! caja.classList.contains( 'apg-free-shipping-aviso' ) ) {
				caja = document.createElement( 'div' );
				caja.className = 'apg-free-shipping-aviso';
				bloque.parentNode.insertBefore( caja, bloque );
			}

			caja.innerHTML = html ? '<div class="wc-block-components-notice-banner is-info" role="status"><div class="wc-block-components-notice-banner__content">' + html + '</div></div>' : '';
		} );
	}

	function lee() {
		var almacen = window.wp && window.wp.data ? window.wp.data.select( ALMACEN ) : null;
		if ( ! almacen || 'function' !== typeof almacen.getCartData ) {
			return;
		}

		var datos = almacen.getCartData();
		var html  = datos && datos.extensions && datos.extensions.apg_free_shipping && datos.extensions.apg_free_shipping.aviso ? String( datos.extensions.apg_free_shipping.aviso ) : '';

		if ( html !== ultimo ) {
			ultimo = html;
			pinta( html );
		}
	}

	if ( window.wp && window.wp.data ) {
		window.wp.data.subscribe( lee );
	}
	document.addEventListener( 'DOMContentLoaded', lee );
} )();
