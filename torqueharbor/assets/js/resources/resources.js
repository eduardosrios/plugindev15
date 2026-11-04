/* global jQuery */
( function ( $ ) {
	'use strict';

	/** Updates role-specific fields while preserving server-owned validation. */
	function tqhUpdate( form, changed ) {
		var role = form.find( '[name="tqh_resource_values[role]"]' ).val(),
			staff = role === 'staff',
			rental = role === 'rental_unit',
			existing = form.attr( 'data-tqh-existing' ) === '1',
			copy = form.find( '[name="tqh_resource_values[use_staff_default]"][type="checkbox"]' );
		if ( ! role ) {
			return;
		}
		$.each( [ 'staff_id', 'specialty_label', 'color', 'vehicle_id' ], function ( index, key ) {
			var field = form.find( '[name="tqh_resource_values[' + key + ']"]' ),
				visible = key === 'vehicle_id' ? rental : staff;
			field.closest( '.tqh-catalog-field' ).prop( 'hidden', ! visible );
			if ( changed && ! visible ) {
				field.val( key === 'staff_id' || key === 'vehicle_id' ? '0' : '' );
			}
		} );
		copy.closest( '.tqh-catalog-field' ).prop( 'hidden', ! staff || existing );
		if ( ! staff || existing ) {
			copy.prop( 'checked', false );
		}
		form.find( '[name="tqh_resource_values[physical_capacity]"]' ).prop( 'readOnly', rental );
		if ( rental ) {
			form.find( '[name="tqh_resource_values[physical_capacity]"]' ).val( '1' );
		}
		form.find( '[name="tqh_resource_values[schedule][timezone]"]' ).closest( '.tqh-catalog-group' ).prop( 'hidden', staff && ! existing && copy.prop( 'checked' ) );
		form.find( '[name="tqh_resource_values[color]"]' ).attr( 'placeholder', '#2563eb' ).attr( 'pattern', '#[0-9a-fA-F]{6}' );
	}

	$( function () {
		$( '.tqh-resource-form' ).each( function () {
			tqhUpdate( $( this ), false );
		} ).on( 'change', '[name="tqh_resource_values[role]"]', function () {
			tqhUpdate( $( this ).closest( 'form' ), true );
		} ).on( 'change', '[name="tqh_resource_values[use_staff_default]"]', function () {
			tqhUpdate( $( this ).closest( 'form' ), false );
		} );
	} );
}( jQuery ) );
