<?php
/**
 * Location-local rental range review through the actual shared quote producer.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Converts explicit wall times without trusting the browser's local timezone.
 *
 * @since 1.0.0
 */
final class TQH_Public_Rental {
	/**
	 * Resolves a real local minute, rejecting clock gaps and selecting repetitions.
	 *
	 * @since 1.0.0
	 * @param string $local Strict local YYYY-MM-DDTHH:MM minute.
	 * @param string $timezone Actual saved IANA location timezone.
	 * @param string $occurrence Earlier or later occurrence during a repeated hour.
	 * @return string Exact UTC YYYY-MM-DD HH:MM:SS instant.
	 */
	public static function tqh_wall_time( string $local, string $timezone, string $occurrence = 'earlier' ): string {
		TQH_Data::tqh_require( in_array( $occurrence, array( 'earlier', 'later' ), true ) );
		$wall = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', $local, new DateTimeZone( 'UTC' ) );
		TQH_Data::tqh_require( false !== $wall && $wall->format( 'Y-m-d\TH:i' ) === $local );
		$zone        = new DateTimeZone( $timezone );
		$transitions = $zone->getTransitions( $wall->getTimestamp() - 172800, $wall->getTimestamp() + 172800 );
		TQH_Data::tqh_require( is_array( $transitions ) );
		$offsets = array_unique( array_column( $transitions, 'offset' ) );
		$matches = array();
		foreach ( $offsets as $offset ) {
			$candidate = $wall->setTimestamp( $wall->getTimestamp() - $offset );
			if ( $candidate->setTimezone( $zone )->format( 'Y-m-d\TH:i' ) === $local ) {
				$matches[] = $candidate->getTimestamp();
			}
		}
		if ( array() === $matches ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_rental_clock_gap', TQH_Guarded_Messages::tqh_get( 'This local time does not exist because the clock changes. Choose another pickup or return time.', 'torqueharbor' ) );
		}
		sort( $matches, SORT_NUMERIC );
		$instant = 'later' === $occurrence ? $matches[ count( $matches ) - 1 ] : $matches[0];
		return gmdate( 'Y-m-d H:i:s', $instant );
	}

	/**
	 * Normalizes the submitted range using the actual current location timezones.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual consistent read or writable unit.
	 * @param array            $payload Actual selection, local range and clock occurrences.
	 * @return array Selection with canonical UTC pickup and return times.
	 */
	public static function tqh_selection_in_unit( TQH_Unit_Of_Work $unit, array $payload ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'selection', 'pickup_local', 'return_local' ), array( 'pickup_occurrence', 'return_occurrence' ) );
		TQH_Data::tqh_require( is_array( $payload['selection'] ) && is_string( $payload['pickup_local'] ) && is_string( $payload['return_local'] ) && is_string( $payload['pickup_occurrence'] ?? 'earlier' ) && is_string( $payload['return_occurrence'] ?? 'earlier' ) );
		$selection = $payload['selection'];
		$service   = TQH_Catalog_Definitions::tqh_active( $unit, 'service', TQH_Bookings::tqh_id( $selection['service_id'] ?? null ) );
		$location  = TQH_Catalog_Definitions::tqh_active( $unit, 'location', TQH_Bookings::tqh_id( $selection['location_id'] ?? null ) );
		$return_id = $selection['return_location_id'] ?? 0;
		TQH_Data::tqh_require( is_int( $return_id ) && 0 <= $return_id && 'rental' === $service['data']['mode'] );
		$return_location               = 0 < $return_id ? TQH_Catalog_Definitions::tqh_active( $unit, 'location', $return_id ) : $location;
		$selection['start_at']         = self::tqh_wall_time( $payload['pickup_local'], $location['data']['timezone'], $payload['pickup_occurrence'] ?? 'earlier' );
		$selection['end_at']           = self::tqh_wall_time( $payload['return_local'], $return_location['data']['timezone'], $payload['return_occurrence'] ?? 'earlier' );
		$selection['duration_seconds'] = 0;
		return $selection;
	}
	/**
	 * Issues the actual quote after the shared local-range normalization.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual current writable unit.
	 * @param array            $payload Actual selection, local range and clock occurrences.
	 * @param TQH_Actor        $actor Actual selecting account or guest.
	 * @return array Real shared quote with canonical UTC selection.
	 */
	public static function tqh_quote( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		return TQH_Quotes::tqh_create( $unit, array( 'selection' => self::tqh_selection_in_unit( $unit, $payload ) ), $actor );
	}
}
