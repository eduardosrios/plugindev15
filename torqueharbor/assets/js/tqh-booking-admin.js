/* global jQuery */
( function ( $ ) {
	'use strict';
	function tqhPolicy( form ) {
		var kind = form.find( '[name="tqh_policy[prepayment_kind]"]' ).val();
		form.find( '[data-tqh-prepayment]' ).each( function () {
			var section = $( this ), active = section.attr( 'data-tqh-prepayment' ) === kind;
			section.prop( 'hidden', ! active ).find( 'input' ).prop( 'disabled', ! active );
		} );
	}
	$( function () {
		$( '.tqh-booking-policy form' ).each( function () {
			var form = $( this );
			tqhPolicy( form );
			form.on( 'change', '[name="tqh_policy[prepayment_kind]"]', function () { tqhPolicy( form ); } );
		} );
	} );
}( jQuery ) );
