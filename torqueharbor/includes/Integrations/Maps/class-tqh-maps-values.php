<?php
/**
 * Bounded native geometry and exact travel-charge validation.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps map-derived financial decisions independent of network and callbacks.
 *
 * @since 1.0.0
 */
final class TQH_Maps_Values {
	/**
	 * Rejects malformed map facts without invoking WordPress callbacks.
	 *
	 * @since 1.0.0
	 * @param bool $valid Required invariant.
	 * @throws TQH_Domain_Exception When the invariant fails.
	 */
	public static function tqh_require( bool $valid ): void {
		if ( ! $valid ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_maps_invalid', TQH_Guarded_Messages::tqh_get( 'The address, travel policy or travel quote is invalid or has changed.', 'torqueharbor' ) );
		}
	}

	/**
	 * Validates a complete owned location policy, without silently coercing input.
	 *
	 * @since 1.0.0
	 * @param array $value Exact typed policy.
	 * @return array Unchanged validated policy.
	 */
	public static function tqh_policy( array $value ): array {
		$keys = array( 'enabled', 'latitude_e7', 'longitude_e7', 'radius_m', 'max_route_m', 'included_m', 'base_minor', 'per_km_minor', 'currency', 'round_trip' );
		self::tqh_require( count( $keys ) === count( $value ) && ! array_diff( $keys, array_keys( $value ) ) );
		self::tqh_require( is_bool( $value['enabled'] ) && is_bool( $value['round_trip'] ) );
		self::tqh_require( is_int( $value['latitude_e7'] ) && -900000000 <= $value['latitude_e7'] && 900000000 >= $value['latitude_e7'] && is_int( $value['longitude_e7'] ) && -1800000000 <= $value['longitude_e7'] && 1800000000 >= $value['longitude_e7'] );
		foreach ( array( 'radius_m', 'max_route_m', 'included_m' ) as $key ) {
			self::tqh_require( is_int( $value[ $key ] ) && 0 <= $value[ $key ] && 40000000 >= $value[ $key ] );
		}
		self::tqh_require( ! $value['enabled'] || 1 < $value['radius_m'] );
		TQH_Money::tqh_integer( $value['base_minor'] );
		TQH_Money::tqh_integer( $value['per_km_minor'] );
		self::tqh_require( is_string( $value['currency'] ) && null !== TQH_Pricing::tqh_known_currency_exponent( $value['currency'] ) );
		return $value;
	}

	/**
	 * Validates a finite provider coordinate without treating strings as numbers.
	 *
	 * @since 1.0.0
	 * @param mixed $value Candidate latitude/longitude object.
	 * @return bool Whether both coordinates are bounded native JSON numbers.
	 */
	public static function tqh_coordinate( $value ): bool {
		if ( ! is_array( $value ) ) {
			return false;
		}
		foreach ( array(
			'latitude'  => 90,
			'longitude' => 180,
		) as $key => $bound ) {
			$number = $value[ $key ] ?? null;
			if ( ( ! is_int( $number ) && ! is_float( $number ) ) || ! is_finite( (float) $number ) || -$bound > $number || $bound < $number ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Tests the circular service area with a conservative one-metre boundary margin.
	 *
	 * @since 1.0.0
	 * @param array $policy Validated policy using administrator-entered coordinates.
	 * @param array $point Validated transient provider coordinate.
	 * @return bool Whether the point is strictly inside the configured circle.
	 */
	public static function tqh_inside( array $policy, array $point ): bool {
		self::tqh_policy( $policy );
		self::tqh_require( self::tqh_coordinate( $point ) );
		$latitude  = deg2rad( $policy['latitude_e7'] / 10000000 );
		$target    = deg2rad( $point['latitude'] );
		$d_lat     = $target - $latitude;
		$d_lng     = deg2rad( $point['longitude'] - $policy['longitude_e7'] / 10000000 );
		$haversine = sin( $d_lat / 2 ) ** 2 + cos( $latitude ) * cos( $target ) * sin( $d_lng / 2 ) ** 2;
		$metres    = 12742017.6 * asin( sqrt( max( 0.0, min( 1.0, $haversine ) ) ) );
		return $metres + 1 <= $policy['radius_m'];
	}

	/**
	 * Computes the actual configured fee with one exact half-up rounding operation.
	 *
	 * @since 1.0.0
	 * @param array $policy Current validated business policy.
	 * @param array $legs Actual route distances, one per separately requested direction.
	 * @return int Exact total minor-unit travel fee.
	 */
	public static function tqh_fee( array $policy, array $legs ): int {
		self::tqh_policy( $policy );
		self::tqh_require( ( $policy['round_trip'] ? 2 : 1 ) === count( $legs ) );
		$total = 0;
		foreach ( $legs as $metres ) {
			TQH_Money::tqh_integer( $metres, 40000000 );
			self::tqh_require( 0 === $policy['max_route_m'] || $metres <= $policy['max_route_m'] );
			$total = TQH_Money::tqh_add( $total, $metres, 80000000 );
		}
		return TQH_Money::tqh_add( $policy['base_minor'], TQH_Money::tqh_mul_div_half_up( $policy['per_km_minor'], max( 0, $total - $policy['included_m'] ), 1000 ) );
	}

	/**
	 * Validates server-established selection and actual manual address context.
	 *
	 * @since 1.0.0
	 * @param array $context Exact caller-established context.
	 */
	public static function tqh_context( array $context ): void {
		self::tqh_require( 4 === count( $context ) && ! array_diff( array( 'selection', 'actor', 'manual_address', 'currency' ), array_keys( $context ) ) );
		foreach ( $context as $value ) {
			self::tqh_require( is_string( $value ) );
		}
		self::tqh_require( 1 === preg_match( '/^[a-f0-9]{64}$/D', $context['selection'] ) && '' !== $context['actor'] && 2048 >= strlen( $context['actor'] ) );
		$address = $context['manual_address'];
		self::tqh_require( '' !== trim( $address ) && 8000 >= strlen( $address ) && 1 === preg_match( '//u', $address ) && ! preg_match( '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $address ) && TQH_Guarded_Text::tqh_plain( $address, true ) === $address );
		self::tqh_require( null !== TQH_Pricing::tqh_known_currency_exponent( $context['currency'] ) );
	}
}
