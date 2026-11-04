<?php
/**
 * Resource and individual-vehicle elapsed-time reports.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reuses the actual availability calendar without reserving anything.
 *
 * @since 1.0.0
 */
final class TQH_Report_Utilization {

	/**
	 * Computes separately typed resource and actual individual-fleet utilization.
	 *
	 * @since 1.0.0
	 * @param array $data Coherent source maps.
	 * @param array $filters Validated criteria.
	 * @return array Safe resource, downtime and rental tables.
	 */
	public static function tqh_build( array $data, array $filters ): array {
		$tables = array(
			'resources' => array(),
			'downtime'  => array(),
			'rentals'   => array(),
		);
		foreach ( $data['resource'] as $definition ) {
			if ( 0 !== $definition['archived'] || ( 0 < $filters['resource_id'] && $definition['id'] !== $filters['resource_id'] ) || ( 0 < $filters['location_id'] && $definition['location_id'] !== $filters['location_id'] ) ) {
				continue;
			}
			$base      = self::tqh_open( $definition, $data, $filters );
			$downtime  = self::tqh_downtime( $definition, $data, $filters );
			$available = TQH_Availability_Calendar::tqh_subtract( $base, $downtime );
			$capacity  = self::tqh_capacity_seconds( $definition, $available );
			$reserved  = 0;
			$outside   = 0;
			foreach ( $data['allocations'] as $allocation ) {
				if ( 'resource' !== $allocation['resource_type'] || $allocation['resource_id'] !== $definition['id'] || ! self::tqh_allocation( $allocation, $data, $filters ) ) {
					continue;
				}
				$window   = self::tqh_window( $allocation['start_at'], $allocation['end_at'], $filters );
				$inside   = TQH_Report_Values::tqh_seconds( TQH_Availability_Calendar::tqh_intersect( $window, $available ) );
				$reserved = TQH_Money::tqh_add( $reserved, TQH_Money::tqh_multiply( $inside, $allocation['units'] ) );
				$outside  = TQH_Money::tqh_add( $outside, TQH_Money::tqh_multiply( TQH_Report_Values::tqh_seconds( $window ) - $inside, $allocation['units'] ) );
			}
			$down                  = TQH_Report_Values::tqh_seconds( $downtime );
			$tables['resources'][] = array(
				'resource_id'               => $definition['id'],
				'resource'                  => $definition['label'],
				'role'                      => $definition['code'],
				'location_id'               => $definition['location_id'],
				'physical_capacity'         => $definition['quantity'],
				'available_unit_seconds'    => $capacity,
				'reserved_unit_seconds'     => $reserved,
				'outside_open_unit_seconds' => $outside,
				'reserved_share_bps'        => TQH_Report_Values::tqh_ratio( $reserved, $capacity ),
				'basis'                     => 'retained_reservations_current_calendar',
			);
			$tables['downtime'][]  = array(
				'resource_id'              => $definition['id'],
				'resource'                 => $definition['label'],
				'role'                     => $definition['code'],
				'downtime_overlap_seconds' => $down,
				'open_time_lost_seconds'   => TQH_Report_Values::tqh_seconds( TQH_Availability_Calendar::tqh_intersect( $base, $downtime ) ),
				'period_seconds'           => $filters['end'] - $filters['start'],
				'basis'                    => 'union_of_retained_unavailable_intervals',
			);
		}
		foreach ( $data['rental_fleet_unit'] as $fleet ) {
			$definition = $data['resource'][ $fleet['data']['resource_id'] ] ?? null;
			if ( null === $definition || 'rental_unit' !== $definition['code'] || $fleet['vehicle_id'] !== $definition['vehicle_id'] || ( 0 < $filters['resource_id'] && $definition['id'] !== $filters['resource_id'] ) || ( 0 < $filters['location_id'] && $fleet['location_id'] !== $filters['location_id'] ) ) {
				continue;
			}
			$observed         = $filters;
			$observed['end']  = min( $filters['end'], $filters['as_of'] );
			$ready            = self::tqh_ready( $fleet, $data, $observed );
			$open             = $observed['start'] < $observed['end'] ? self::tqh_open( $definition, $data, $observed ) : array();
			$available        = TQH_Availability_Calendar::tqh_intersect( $ready['windows'], $open );
			$available        = TQH_Availability_Calendar::tqh_subtract( $available, self::tqh_downtime( $definition, $data, $filters ) );
			$hired            = array();
			$scheduled        = array();
			$conflicts        = 0;
			$selected_rentals = 0;
			foreach ( $data['rental'] as $rental ) {
				if ( $rental['parent_id'] !== $fleet['id'] || $rental['vehicle_id'] !== $fleet['vehicle_id'] || ! TQH_Report_Model::tqh_matches( $rental, $data, $filters ) ) {
					continue;
				}
				if ( ! in_array( $rental['status'], array( 'canceled', 'rejected', 'expired', 'no_show' ), true ) ) {
					$scheduled = array_merge( $scheduled, self::tqh_window( $rental['start_at'], $rental['end_at'], $filters ) );
				}
				$pickup = $rental['data']['actual_pickup_at'] ?? null;
				$return = $rental['data']['actual_return_at'] ?? ( 'started' === $rental['status'] ? gmdate( 'Y-m-d H:i:s', $filters['as_of'] ) : null );
				$hired  = array_merge( $hired, self::tqh_window( $pickup, $return, $observed ) );
				if ( TQH_Report_Model::tqh_selected( $rental, $data, $filters ) ) {
					++$selected_rentals;
					$conflicts += self::tqh_conflict( $rental, $data, $filters ) ? 1 : 0;
				}
			}
			$eligible            = TQH_Report_Values::tqh_seconds( $available );
			$inside              = TQH_Report_Values::tqh_seconds( TQH_Availability_Calendar::tqh_intersect( $hired, $available ) );
			$tables['rentals'][] = array(
				'fleet_unit_id'                   => $fleet['id'],
				'vehicle_id'                      => $fleet['vehicle_id'],
				'resource_id'                     => $definition['id'],
				'vehicle'                         => $fleet['label'],
				'current_state'                   => $fleet['status'],
				'state_history'                   => $ready['known'] ? ( 0 < $ready['unknown_seconds'] ? 'partial' : 'recorded' ) : 'unavailable',
				'unrecorded_state_seconds'        => $ready['unknown_seconds'],
				'available_vehicle_seconds'       => $ready['known'] ? $eligible : null,
				'physical_hired_seconds'          => TQH_Report_Values::tqh_seconds( $hired ),
				'hired_in_available_seconds'      => $inside,
				'hired_outside_available_seconds' => TQH_Report_Values::tqh_seconds( $hired ) - $inside,
				'physical_utilization_bps'        => $ready['known'] ? TQH_Report_Values::tqh_ratio( $inside, $eligible ) : null,
				'scheduled_seconds'               => TQH_Report_Values::tqh_seconds( $scheduled ),
				'selected_rentals'                => $selected_rentals,
				'overlap_conflicts'               => $conflicts,
			);
		}
		return $tables;
	}

	/**
	 * Resolves role-aware current resource and location opening restrictions.
	 *
	 * @since 1.0.0
	 * @param array $definition Actual resource record.
	 * @param array $data Source maps.
	 * @param array $filters UTC period.
	 * @return array Disjoint open UTC windows.
	 */
	public static function tqh_open( array $definition, array $data, array $filters ): array {
		$open = TQH_Resource_Policy::tqh_range( $definition['data']['schedule'], $filters['start'], $filters['end'] );
		if ( 'rental_unit' === $definition['code'] || 0 === $definition['location_id'] ) {
			return $open;
		}
		$location = $data['location'][ $definition['location_id'] ] ?? null;
		if ( null === $location ) {
			return array();
		}
		$open = TQH_Availability_Calendar::tqh_intersect( $open, TQH_Resource_Policy::tqh_range( TQH_Resource_Promises::tqh_location_policy( $location ), $filters['start'], $filters['end'] ) );
		foreach ( $data['schedule'] as $schedule ) {
			if ( 0 === $schedule['archived'] && 'location' === ( $schedule['data']['subject_type'] ?? '' ) && $schedule['parent_id'] === $location['id'] ) {
				$open = TQH_Availability_Calendar::tqh_intersect( $open, TQH_Resource_Policy::tqh_range( $schedule['data']['schedule'], $filters['start'], $filters['end'] ) );
			}
		}
		return $open;
	}

	/**
	 * Integrates per-local-day capacity over actual open elapsed seconds.
	 *
	 * @since 1.0.0
	 * @param array $definition Actual physical resource.
	 * @param array $windows Available disjoint UTC windows.
	 * @return int Available unit-seconds, preserving DST day length.
	 */
	public static function tqh_capacity_seconds( array $definition, array $windows ): int {
		$policy = $definition['data']['schedule'];
		$zone   = new DateTimeZone( $policy['timezone'] );
		$total  = 0;
		foreach ( $windows as $window ) {
			$cursor = ( new DateTimeImmutable( '@' . $window[0] ) )->setTimezone( $zone )->setTime( 0, 0 );
			while ( $cursor->getTimestamp() < $window[1] ) {
				$next     = $cursor->modify( '+1 day' );
				$seconds  = max( 0, min( $window[1], $next->getTimestamp() ) - max( $window[0], $cursor->getTimestamp() ) );
				$capacity = TQH_Resource_Policy::tqh_capacity( $policy, $cursor->format( 'Y-m-d' ), $definition['quantity'] );
				$total    = TQH_Money::tqh_add( $total, TQH_Money::tqh_multiply( $seconds, $capacity ) );
				$cursor   = $next;
			}
		}
		return $total;
	}

	/**
	 * Collects exact actual resource and rental-block overlap without double counting.
	 *
	 * @since 1.0.0
	 * @param array $definition Actual resource.
	 * @param array $data Source maps.
	 * @param array $filters UTC period and captured now.
	 * @return array Unioned unavailable UTC windows.
	 */
	public static function tqh_downtime( array $definition, array $data, array $filters ): array {
		$windows = array();
		foreach ( $data['resource_downtime'] as $row ) {
			if ( $row['parent_id'] === $definition['id'] && 0 === $row['archived'] && 'active' === $row['status'] ) {
				$windows = array_merge( $windows, self::tqh_window( $row['start_at'], $row['end_at'], $filters ) );
			}
		}
		if ( 'rental_unit' === $definition['code'] ) {
			foreach ( $data['rental_block'] as $block ) {
				if ( $block['vehicle_id'] === $definition['vehicle_id'] ) {
					$end     = $block['data']['cleared_at'] ?? $block['end_at'] ?? gmdate( 'Y-m-d H:i:s', $filters['as_of'] );
					$windows = array_merge( $windows, self::tqh_window( $block['start_at'], $end, $filters ) );
				}
			}
		}
		return TQH_Availability_Calendar::tqh_union( $windows );
	}

	/**
	 * Clips a valid actual interval to the requested period.
	 *
	 * @since 1.0.0
	 * @param mixed $start Actual UTC start.
	 * @param mixed $end Actual UTC end.
	 * @param array $filters Canonical period.
	 * @return array Zero or one nonempty UTC pair.
	 */
	public static function tqh_window( $start, $end, array $filters ): array {
		$first = TQH_Report_Values::tqh_time( $start );
		$last  = TQH_Report_Values::tqh_time( $end );
		if ( null === $first || null === $last ) {
			return array();
		}
		$first = max( $first, $filters['start'] );
		$last  = min( $last, $filters['end'] );
		return $first < $last ? array( array( $first, $last ) ) : array();
	}

	/**
	 * Reconstructs recorded ready state without inventing pre-history availability.
	 *
	 * @since 1.0.0
	 * @param array $fleet Actual individual fleet unit.
	 * @param array $data Source maps.
	 * @param array $filters Observed UTC period.
	 * @return array Known-history flag and recorded ready windows.
	 */
	public static function tqh_ready( array $fleet, array $data, array $filters ): array {
		$events = array();
		foreach ( $data['rental_fleet_event'] as $event ) {
			if ( $event['parent_id'] === $fleet['id'] && null !== TQH_Report_Values::tqh_time( $event['start_at'] ) ) {
				$events[] = $event;
			}
		}
		usort(
			$events,
			static function ( array $left, array $right ): int {
				return array( $left['start_at'], $left['id'] ) <=> array( $right['start_at'], $right['id'] );
			}
		);
		$windows = array();
		foreach ( $events as $index => $event ) {
			if ( 'ready' === $event['data']['state'] ) {
				$next    = $events[ $index + 1 ]['start_at'] ?? gmdate( 'Y-m-d H:i:s', $filters['end'] );
				$windows = array_merge( $windows, self::tqh_window( $event['start_at'], $next, $filters ) );
			}
		}
		$first   = $events ? TQH_Report_Values::tqh_time( $events[0]['start_at'] ) : $filters['end'];
		$unknown = max( 0, min( $filters['end'], $first ) - $filters['start'] );
		return array(
			'known'           => array() !== $events && $first < $filters['end'],
			'unknown_seconds' => $unknown,
			'windows'         => TQH_Availability_Calendar::tqh_union( $windows ),
		);
	}

	/**
	 * Requires reciprocal retained capacity and an actually occupying owner state.
	 *
	 * @since 1.0.0
	 * @param array $allocation Actual allocation row.
	 * @param array $data Source maps.
	 * @param array $filters Canonical criteria.
	 * @return bool Countable retained reservation interval.
	 */
	private static function tqh_allocation( array $allocation, array $data, array $filters ): bool {
		$capacity = $data['capacity_reservation'][ $allocation['record_id'] ] ?? null;
		$type     = $capacity['data']['owner_type'] ?? '';
		$owner    = $data[ $type ][ $capacity['parent_id'] ?? 0 ] ?? null;
		if ( null === $capacity || null === $owner || ( $owner['data']['capacity_reservation_id'] ?? 0 ) !== $capacity['id'] || $owner['customer_id'] !== $capacity['customer_id'] || $owner['vehicle_id'] !== $capacity['vehicle_id'] || ! TQH_Report_Model::tqh_matches( $owner, $data, $filters ) || in_array( $owner['status'], array( 'canceled', 'rejected', 'expired', 'no_show' ), true ) ) {
			return false;
		}
		if ( 'held' === $allocation['state'] ) {
			return ( TQH_Report_Values::tqh_time( $allocation['expires_at'] ) ?? 0 ) > $filters['as_of'];
		}
		return in_array( $allocation['state'], array( 'confirmed', 'started' ), true ) || ( 'released' === $allocation['state'] && in_array( $owner['status'], array( 'completed', 'returned' ), true ) );
	}

	/**
	 * Detects actual same-vehicle planned or physical overlap with another rental.
	 *
	 * @since 1.0.0
	 * @param array $rental Actual rental.
	 * @param array $data Source maps.
	 * @param array $filters Period and captured now.
	 * @return bool Another actual eligible rental overlaps inside this period.
	 */
	public static function tqh_conflict( array $rental, array $data, array $filters ): bool {
		if ( in_array( $rental['status'], array( 'canceled', 'rejected', 'expired', 'no_show' ), true ) ) {
			return false;
		}
		$first = self::tqh_window( $rental['start_at'], $rental['data']['actual_return_at'] ?? ( 'started' === $rental['status'] ? gmdate( 'Y-m-d H:i:s', max( $filters['as_of'], TQH_Report_Values::tqh_time( $rental['end_at'] ) ?? 0 ) ) : $rental['end_at'] ), $filters );
		foreach ( $data['rental'] as $other ) {
			if ( $other['id'] !== $rental['id'] && $other['vehicle_id'] === $rental['vehicle_id'] && ! in_array( $other['status'], array( 'canceled', 'rejected', 'expired', 'no_show' ), true ) ) {
				$last = self::tqh_window( $other['start_at'], $other['data']['actual_return_at'] ?? ( 'started' === $other['status'] ? gmdate( 'Y-m-d H:i:s', max( $filters['as_of'], TQH_Report_Values::tqh_time( $other['end_at'] ) ?? 0 ) ) : $other['end_at'] ), $filters );
				if ( TQH_Availability_Calendar::tqh_intersect( $first, $last ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
