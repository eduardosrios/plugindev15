<?php
/**
 * Bounded authoritative appointment and session slot discovery.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads real priced availability without issuing quotes or reserving capacity.
 *
 * Rental customers check their chosen pickup/return interval through the same
 * authoritative quote API. Diagnostic requests do not promise an occupied slot.
 *
 * @since 1.0.0
 */
final class TQH_Available_Slots {
	/**
	 * Enumerates one local day through the current actor's consistent snapshot.
	 *
	 * Cursor values identify the next UTC grid point, never trusted availability.
	 * Every page reevaluates current policy, prices, durations and occupancy.
	 * A result is a preview; final booking still rechecks under the write guard.
	 *
	 * @since 1.0.0
	 * @param array     $selection Strict customer choices without authoritative prices.
	 * @param string    $date Exact date in the selected location's time zone.
	 * @param TQH_Actor $actor Actual established selecting actor.
	 * @param string    $cursor Optional. Next UTC grid point. Default empty.
	 * @param int       $limit Optional. At most 50 returned slots. Default 20.
	 * @return array|WP_Error Safe slots and continuation, or a safe input failure.
	 */
	public static function tqh_find( array $selection, string $date, TQH_Actor $actor, string $cursor = '', int $limit = 20 ): array|WP_Error {
		$now    = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$result = tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $selection, $date, $actor, $cursor, $limit, $now ): array {
				return self::tqh_find_in_unit( $unit, $selection, $date, $actor, $now, $cursor, $limit );
			}
		);
		if ( is_array( $result ) ) {
			$result['slots'] = TQH_Time::tqh_labels( $result['slots'], $result['timezone'] );
		}
		return $result;
	}

	/**
	 * Reuses an actual caller-owned snapshot without nested units or callbacks.
	 *
	 * The 240-candidate work bound applies even when no available slot exists.
	 * A continuation can therefore accompany an empty page.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work  $unit Current consistent read unit.
	 * @param array             $selection Strict selection; start/end are supplied by discovery.
	 * @param string            $date Exact location-local calendar date.
	 * @param TQH_Actor         $actor Actual selecting actor.
	 * @param DateTimeImmutable $now Captured UTC server instant.
	 * @param string            $cursor Optional. Next exact UTC grid point.
	 * @param int               $limit Optional. Maximum returned slots, 1 through 50.
	 * @return array Bounded preview slots with safe local labels and continuation.
	 */
	public static function tqh_find_in_unit( TQH_Unit_Of_Work $unit, array $selection, string $date, TQH_Actor $actor, DateTimeImmutable $now, string $cursor = '', int $limit = 20 ): array {
		TQH_Data::tqh_require( 1 <= $limit && 50 >= $limit );
		$selection = TQH_Catalog_Values::tqh_validate( $selection, TQH_Catalog_Selection::tqh_fields() );
		$service   = TQH_Catalog_Definitions::tqh_active( $unit, 'service', $selection['service_id'] );
		$location  = TQH_Catalog_Definitions::tqh_active( $unit, 'location', $selection['location_id'] );
		if ( ! in_array( $service['data']['mode'], array( 'appointment', 'session' ), true ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_slot_mode', TQH_Guarded_Messages::tqh_get( 'Choose an appointment or session for available times. Rental availability uses the selected pickup and return interval; diagnostic requests do not reserve time.', 'torqueharbor' ) );
		}
		$timezone = $location['data']['timezone'];
		$windows  = TQH_Availability_Calendar::tqh_wall_windows( $date, $timezone, array( array( 0, 1440 ) ) );
		$interval = $service['data']['slot_interval_seconds'] ?? 900;
		$grid     = self::tqh_grid( $windows, $interval );
		$position = 0;
		if ( '' !== $cursor ) {
			$instant  = TQH_Catalog_Selection::tqh_instant( $cursor )->getTimestamp();
			$position = array_search( $instant, $grid, true );
			TQH_Data::tqh_require( false !== $position );
		}
		// Check ownership and every non-time choice even for a skipped local day.
		$seed                  = $grid[0] ?? TQH_Catalog_Selection::tqh_instant( $date . ' 12:00:00' )->getTimestamp();
		$selection['start_at'] = gmdate( 'Y-m-d H:i:s', $seed );
		$selection['end_at']   = '';
		TQH_Catalog::tqh_evaluate_in_unit( $unit, $selection, $actor );
		$slots    = array();
		$examined = 0;
		$zone     = new DateTimeZone( $timezone );
		$count    = count( $grid );
		$found    = 0;
		for ( ; $position < $count && 240 > $examined && $found < $limit; ++$position ) {
			++$examined;
			$selection['start_at'] = gmdate( 'Y-m-d H:i:s', $grid[ $position ] );
			$evaluation            = TQH_Catalog::tqh_evaluate_in_unit( $unit, $selection, $actor );
			$evaluation            = TQH_Availability::tqh_staff_candidate( $unit, $evaluation, $now );
			if ( null === $evaluation ) {
				continue;
			}
			$result = TQH_Quotes::tqh_discover_slot_in_unit( $unit, $evaluation['selection'], $actor, $now );
			$data   = $result['snapshot'];
			if ( 'available' !== $data['availability']['state'] ) {
				continue;
			}
			$start = TQH_Catalog_Selection::tqh_instant( $data['selection']['start_at'] );
			$end   = TQH_Catalog_Selection::tqh_instant( $data['effective_end_at'] );
			++$found;
			$slots[] = array(
				'start_at'         => $start->format( 'Y-m-d H:i:s' ),
				'end_at'           => $end->format( 'Y-m-d H:i:s' ),
				'local_start'      => $start->setTimezone( $zone )->format( 'Y-m-d H:i:s P' ),
				'local_end'        => $end->setTimezone( $zone )->format( 'Y-m-d H:i:s P' ),
				'staff_id'         => $data['selection']['staff_id'],
				'duration_seconds' => $data['effective_duration_seconds'],
				'pricing'          => $data['pricing'],
				'pricing_pending'  => $data['pricing_pending'] ?? '',
			);
		}
		return array(
			'date'                  => $date,
			'timezone'              => $timezone,
			'slot_interval_seconds' => $interval,
			'slots'                 => $slots,
			'next_cursor'           => $position < $count ? gmdate( 'Y-m-d H:i:s', $grid[ $position ] ) : null,
			'examined'              => $examined,
		);
	}

	/**
	 * Produces distinct elapsed-time grid points across actual local-day windows.
	 *
	 * Nonexistent wall times never appear. Repeated times retain distinct UTC
	 * instants and their display offsets. A skipped date has an empty grid.
	 *
	 * @since 1.0.0
	 * @param array $windows Actual UTC windows from the pure calendar resolver.
	 * @param int   $interval Configured elapsed seconds between candidate starts.
	 * @return array Ascending unique UTC timestamps.
	 */
	public static function tqh_grid( array $windows, int $interval ): array {
		TQH_Data::tqh_require( 60 <= $interval && 86400 >= $interval );
		$grid = array();
		foreach ( TQH_Availability_Calendar::tqh_union( $windows ) as $window ) {
			for ( $at = $window[0]; $at < $window[1]; $at += $interval ) {
				$grid[] = $at;
			}
		}
		return $grid;
	}
}
