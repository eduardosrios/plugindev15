<?php
/**
 * Strict native rental form parsing and shared typed control schemas.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Converts human form amounts once without accepting browser totals.
 *
 * @since 1.0.0
 */
final class TQH_Rental_Form {

	/**
	 * Bounds a submitted form tree before any domain parser examines its values.
	 *
	 * @since 1.0.0
	 * @param mixed $value Original form value.
	 * @param int   $depth Optional. Current nesting depth. Default 0.
	 * @return array|string Original bounded strings/arrays, with no coercion.
	 */
	public static function tqh_tree( mixed $value, int $depth = 0 ): array|string {
		TQH_Data::tqh_require( 8 >= $depth );
		if ( is_string( $value ) ) {
			TQH_Data::tqh_require( 16000 >= strlen( $value ) );
			return $value;
		}
		TQH_Data::tqh_require( is_array( $value ) && 500 >= count( $value ) );
		foreach ( $value as $key => $item ) {
			TQH_Data::tqh_require( is_int( $key ) || ( is_string( $key ) && 100 >= strlen( $key ) ) );
			$value[ $key ] = self::tqh_tree( $item, $depth + 1 );
		}
		return $value;
	}

	/**
	 * Requires an actual scalar string rather than silently replacing arrays.
	 *
	 * @since 1.0.0
	 * @param mixed $value Original scalar.
	 * @return string Exact original string.
	 */
	public static function tqh_scalar( mixed $value ): string {
		TQH_Data::tqh_require( is_string( $value ) );
		return $value;
	}

	/**
	 * Defines actual rental selection controls without internal replacement IDs.
	 *
	 * @since 1.0.0
	 * @return array Fixed schema consumed by shared form parser and renderer.
	 */
	public static function tqh_selection_fields(): array {
		$fields = TQH_Catalog_Selection::tqh_fields();
		foreach ( array( 'reschedule_booking_id', 'reschedule_booking_revision', 'reschedule_rental_id', 'reschedule_rental_revision', 'participant_count', 'vehicle_category_id', 'staff_id', 'preferred_at', 'duration_seconds', 'agreement_revision' ) as $key ) {
			unset( $fields[ $key ] );
		}
		foreach ( array(
			'service_id'         => 'service',
			'customer_id'        => 'customer',
			'vehicle_id'         => 'vehicle',
			'location_id'        => 'location',
			'return_location_id' => 'location',
		) as $key => $type ) {
			$fields[ $key ]['record_type']  = $type;
			$fields[ $key ]['lookup_scope'] = 'rental';
		}
		$fields['extras']['fields']['extra_id']['record_type']  = 'service_extra';
		$fields['extras']['fields']['extra_id']['lookup_scope'] = 'rental';
		return $fields;
	}

	/**
	 * Defines a real model group rather than fictitious quantity stock.
	 *
	 * @since 1.0.0
	 * @return array Native typed model schema.
	 */
	public static function tqh_model_fields(): array {
		$fields                                = array(
			'label'       => TQH_Catalog_Values::tqh_text( __( 'Model group name', 'torqueharbor' ), 200, false, true ),
			'make'        => TQH_Catalog_Values::tqh_text( __( 'Make', 'torqueharbor' ), 100, false, true ),
			'model'       => TQH_Catalog_Values::tqh_text( __( 'Model', 'torqueharbor' ), 100, false, true ),
			'category_id' => TQH_Catalog_Values::tqh_int( __( 'Vehicle category', 'torqueharbor' ), 0, PHP_INT_MAX, 1 ),
			'service_ids' => TQH_Catalog_Values::tqh_ids( __( 'Permitted rental services; empty allows all eligible services', 'torqueharbor' ), 'service' ),
			'archived'    => TQH_Catalog_Values::tqh_bool( __( 'Archive model group', 'torqueharbor' ) ),
		);
		$fields['category_id']['record_type']  = 'vehicle_category';
		$fields['category_id']['lookup_scope'] = 'rental';
		$fields['service_ids']['lookup_scope'] = 'rental';
		return $fields;
	}

	/**
	 * Defines actual individually linked fleet controls.
	 *
	 * @since 1.0.0
	 * @return array Typed native unit schema.
	 */
	public static function tqh_unit_fields(): array {
		$fields = array();
		foreach ( array(
			'vehicle_id'  => array( __( 'Company rental vehicle', 'torqueharbor' ), 'vehicle' ),
			'model_id'    => array( __( 'Model group', 'torqueharbor' ), 'rental_model' ),
			'location_id' => array( __( 'Promised pickup location', 'torqueharbor' ), 'location' ),
			'resource_id' => array( __( 'Individual rental resource', 'torqueharbor' ), 'resource' ),
		) as $key => $definition ) {
			$fields[ $key ]                 = TQH_Catalog_Values::tqh_int( $definition[0], 0, PHP_INT_MAX, 1 );
			$fields[ $key ]['record_type']  = $definition[1];
			$fields[ $key ]['lookup_scope'] = 'rental';
		}
		$fields['state']  = TQH_Catalog_Values::tqh_enum( __( 'Fleet status', 'torqueharbor' ), array( 'ready', 'maintenance', 'inactive' ), 'ready' );
		$fields['reason'] = TQH_Catalog_Values::tqh_text( __( 'Reason for fleet change', 'torqueharbor' ), 2000, true );
		return $fields;
	}

	/**
	 * Parses the two independently bound currencies and human percentages exactly.
	 *
	 * @since 1.0.0
	 * @param array $raw Original native policy fields.
	 * @return array Complete typed policy without form-only amount controls.
	 */
	public static function tqh_policy( array $raw ): array {
		$fields = TQH_Rental_Policy::tqh_fields();
		unset( $fields['prepayment_value'], $fields['late_amount_minor'] );
		TQH_Data::tqh_require( array() === array_diff( array_keys( $raw ), array_merge( array_keys( $fields ), array( 'fixed_amount', 'percent_amount', 'late_amount' ) ) ) );
		$policy        = TQH_Catalog_Form::tqh_parse( array_intersect_key( $raw, $fields ), $fields );
		$exponent      = TQH_Pricing::tqh_known_currency_exponent( $policy['prepayment_currency'] );
		$late_exponent = TQH_Pricing::tqh_known_currency_exponent( $policy['late_currency'] );
		TQH_Data::tqh_require( null !== $exponent && null !== $late_exponent );
		$policy['prepayment_value']  = 'none' === $policy['prepayment_kind'] ? 0 : TQH_Money::tqh_from_decimal( self::tqh_scalar( $raw[ 'fixed' === $policy['prepayment_kind'] ? 'fixed_amount' : 'percent_amount' ] ?? '' ), 'fixed' === $policy['prepayment_kind'] ? $exponent : 2 );
		$policy['late_amount_minor'] = TQH_Money::tqh_from_decimal( self::tqh_scalar( $raw['late_amount'] ?? '0' ), $late_exponent );
		return TQH_Rental_Policy::tqh_validate( $policy );
	}

	/**
	 * Parses explicit event answers, actual thousandths and human fuel percentage.
	 *
	 * @since 1.0.0
	 * @param array $raw Original inspection form tree.
	 * @return array Typed observation DTO for guarded inspection validation.
	 */
	public static function tqh_observation( array $raw ): array {
		TQH_Rental_Values::tqh_shape( $raw, array( 'occurred_at', 'odometer', 'fuel', 'checklist', 'damage', 'photo_ids' ) );
		TQH_Data::tqh_require( is_array( $raw['checklist'] ) && is_array( $raw['damage'] ) && is_array( $raw['photo_ids'] ) );
		$answers = array();
		foreach ( $raw['checklist'] as $key => $value ) {
			TQH_Data::tqh_require( is_string( $value ) && in_array( $value, array( '', '0', '1' ), true ) );
			if ( '' !== $value ) {
				$answers[ $key ] = '1' === $value;
			}
		}
		$damage_fields = array(
			'area'        => TQH_Catalog_Values::tqh_enum( __( 'Area', 'torqueharbor' ), array( 'front', 'rear', 'left', 'right', 'roof', 'interior', 'wheels' ), 'front' ),
			'x_milli'     => TQH_Catalog_Values::tqh_int( __( 'Horizontal position (0–1000)', 'torqueharbor' ), 500, 1000 ),
			'y_milli'     => TQH_Catalog_Values::tqh_int( __( 'Vertical position (0–1000)', 'torqueharbor' ), 500, 1000 ),
			'description' => TQH_Catalog_Values::tqh_text( __( 'Observed condition', 'torqueharbor' ), 1000, true, true ),
		);
		$marks         = array();
		foreach ( $raw['damage'] as $mark ) {
			TQH_Data::tqh_require( is_array( $mark ) );
			$marks[] = TQH_Catalog_Form::tqh_parse( $mark, $damage_fields );
		}
		return array(
			'occurred_at'    => self::tqh_scalar( $raw['occurred_at'] ),
			'odometer_milli' => TQH_Money::tqh_from_decimal( self::tqh_scalar( $raw['odometer'] ), 3, 9000000000000 ),
			'fuel_milli'     => TQH_Money::tqh_from_decimal( self::tqh_scalar( $raw['fuel'] ), 1, 1000 ),
			'checklist'      => $answers,
			'damage'         => $marks,
			'photo_ids'      => array_map( array( 'TQH_Catalog_Form', 'tqh_integer' ), array_values( $raw['photo_ids'] ) ),
		);
	}
}
