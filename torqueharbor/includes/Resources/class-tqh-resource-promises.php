<?php
/**
 * Current reservation fences for resource and schedule definition commands.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Uses actual guarded allocations and pure calendar/capacity calculations.
 *
 * @since 1.0.0
 */
final class TQH_Resource_Promises {
	/**
	 * Applies occupying-state semantics using one captured command instant.
	 *
	 * @since 1.0.0
	 * @param array  $allocation Actual allocation row.
	 * @param string $now Captured exact UTC database timestamp.
	 * @return bool Whether this allocation still occupies capacity.
	 */
	public static function tqh_occupies( array $allocation, string $now ): bool {
		if ( in_array( $allocation['state'], array( 'released', 'canceled', 'expired' ), true ) ) {
			return false;
		}
		return 'held' !== $allocation['state'] || null === $allocation['expires_at'] || $allocation['expires_at'] > $now;
	}

	/**
	 * Loads every actual future/current resource allocation with bounded pages.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current reads.
	 * @param int              $id Actual resource identifier.
	 * @param string           $now Captured UTC command instant.
	 * @return array Occupying actual allocations, including unknown states.
	 */
	public static function tqh_allocations( TQH_Unit_Of_Work $unit, int $id, string $now ): array {
		$result = array();
		$offset = 0;
		do {
			$page = $unit->tqh_find_allocations(
				array(
					'resource_type' => 'resource',
					'resource_id'   => $id,
					'end_after'     => $now,
				),
				500,
				$offset
			);
			foreach ( $page as $allocation ) {
				if ( self::tqh_occupies( $allocation, $now ) ) {
					$result[] = $allocation;
				}
			}
			$offset = TQH_Money::tqh_add( $offset, 500, PHP_INT_MAX );
			$more   = 500 === count( $page );
		} while ( $more );
		return $result;
	}

	/**
	 * Converts an exact UTC storage timestamp into an integer instant.
	 *
	 * @since 1.0.0
	 * @param string $value Exact UTC database timestamp.
	 * @return int Actual timestamp; malformed historical data fails closed.
	 */
	public static function tqh_time( string $value ): int {
		TQH_Data::tqh_date( $value );
		return ( new DateTimeImmutable( $value, new DateTimeZone( 'UTC' ) ) )->getTimestamp();
	}

	/**
	 * Rejects a policy that no longer covers an actual promised interval.
	 *
	 * @since 1.0.0
	 * @param array $policy Validated editable policy.
	 * @param int   $start Inclusive UTC timestamp.
	 * @param int   $end Exclusive UTC timestamp.
	 * @return void
	 */
	public static function tqh_cover( array $policy, int $start, int $end ): void {
		if ( ! TQH_Availability_Calendar::tqh_covers( TQH_Resource_Policy::tqh_range( $policy, $start, $end ), $start, $end ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_resource_promised', TQH_Guarded_Messages::tqh_get( 'This schedule would close an existing reservation. Move or cancel the affected reservation first.', 'torqueharbor' ) );
		}
	}

	/**
	 * Converts location base hours into a closed-by-default editable policy.
	 *
	 * @since 1.0.0
	 * @param array $location Actual current location record.
	 * @return array Base hours; additional schedules always intersect these hours.
	 */
	public static function tqh_location_policy( array $location ): array {
		return array(
			'timezone'         => $location['data']['timezone'],
			'weekly'           => $location['data']['opening_hours'],
			'breaks'           => array(),
			'annual_closed'    => array(),
			'closed_dates'     => array(),
			'special_dates'    => array(),
			'special_breaks'   => array(),
			'weekday_capacity' => array(),
			'date_capacity'    => array(),
		);
	}

	/**
	 * Resolves actual future service intervals for one chosen allocation.
	 *
	 * Compound provenance is server-authored beside the strict allocation rows.
	 * A physical vehicle envelope never extends each component's service hours.
	 *
	 * @since 1.0.0
	 * @param array  $owner Actual capacity owner.
	 * @param array  $allocation Actual occupying allocation.
	 * @param string $now Captured current UTC instant.
	 * @return array Actual future service IDs and their promised UTC intervals.
	 */
	private static function tqh_service_intervals( array $owner, array $allocation, string $now ): array {
		if ( ! is_array( $owner['data']['compound'] ?? null ) ) {
			TQH_Data::tqh_require( is_int( $owner['data']['service_id'] ?? null ) && 0 < $owner['data']['service_id'] );
			return array(
				array(
					'service_id' => $owner['data']['service_id'],
					'start_at'   => $allocation['start_at'],
					'end_at'     => $allocation['end_at'],
				),
			);
		}
		$provenance = $owner['data']['compound_allocations'] ?? null;
		TQH_Data::tqh_require( is_array( $provenance ) && array_is_list( $provenance ) );
		$matches = array();
		foreach ( $provenance as $row ) {
			if ( $row['resource_type'] === $allocation['resource_type'] && $row['resource_id'] === $allocation['resource_id'] && $row['start_at'] === $allocation['start_at'] && $row['end_at'] === $allocation['end_at'] ) {
				$matches[] = $row;
			}
		}
		TQH_Data::tqh_require( 1 === count( $matches ) && is_array( $matches[0]['service_intervals'] ?? null ) && array_is_list( $matches[0]['service_intervals'] ) && array() !== $matches[0]['service_intervals'] );
		$services = array_column( array_column( $owner['data']['compound']['components'], 'selection' ), 'service_id' );
		$result   = array();
		foreach ( $matches[0]['service_intervals'] as $interval ) {
			TQH_Data::tqh_require( is_array( $interval ) && is_int( $interval['service_id'] ?? null ) && in_array( $interval['service_id'], $services, true ) && is_string( $interval['start_at'] ?? null ) && is_string( $interval['end_at'] ?? null ) );
			$start = self::tqh_time( $interval['start_at'] );
			$end   = self::tqh_time( $interval['end_at'] );
			TQH_Data::tqh_require( $start < $end && $start >= self::tqh_time( $allocation['start_at'] ) && $end <= self::tqh_time( $allocation['end_at'] ) );
			if ( $interval['end_at'] > $now ) {
				$result[] = $interval;
			}
		}
		return $result;
	}

	/**
	 * Checks new physical capacity and dated limits against all actual promises.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current reads.
	 * @param array            $old Current resource.
	 * @param array            $next Proposed complete resource values.
	 * @param string           $now Captured UTC command instant.
	 * @return void
	 */
	public static function tqh_resource( TQH_Unit_Of_Work $unit, array $old, array $next, string $now ): void {
		$allocations = self::tqh_allocations( $unit, $old['id'], $now );
		if ( array() === $allocations ) {
			return;
		}
		foreach ( array( 'location_id', 'staff_id', 'vehicle_id' ) as $link ) {
			if ( $old[ $link ] !== $next[ $link ] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_resource_promised', TQH_Guarded_Messages::tqh_get( 'A resource with current or future reservations cannot change its account, vehicle or base location.', 'torqueharbor' ) );
			}
		}
		if ( $old['data']['role'] !== $next['data']['role'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_resource_promised', TQH_Guarded_Messages::tqh_get( 'Move or cancel reservations before changing this resource role.', 'torqueharbor' ) );
		}
		$intervals = array();
		$limits    = array();
		$dates     = array();
		$zone      = new DateTimeZone( $next['data']['schedule']['timezone'] );
		$now_time  = self::tqh_time( $now );
		foreach ( $allocations as $allocation ) {
			$start = max( $now_time, self::tqh_time( $allocation['start_at'] ) );
			$end   = self::tqh_time( $allocation['end_at'] );
			TQH_Data::tqh_require( $start < $end );
			if ( $old['data']['schedule'] !== $next['data']['schedule'] ) {
				self::tqh_cover( $next['data']['schedule'], $start, $end );
			}
			if ( array() !== $next['data']['service_ids'] && ( array() === $old['data']['service_ids'] || array() !== array_diff( $old['data']['service_ids'], $next['data']['service_ids'] ) ) ) {
				$owner = $unit->tqh_get_record( 'capacity_reservation', $allocation['record_id'] );
				if ( null === $owner || ! isset( $owner['data']['service_id'] ) || array() !== array_diff( array_column( self::tqh_service_intervals( $owner, $allocation, $now ), 'service_id' ), $next['data']['service_ids'] ) ) {
					TQH_Domain_Exception::tqh_raise( 'tqh_resource_promised', TQH_Guarded_Messages::tqh_get( 'The new service eligibility would exclude an existing or unresolved reservation.', 'torqueharbor' ) );
				}
			}
			$intervals[] = array(
				'start' => $start,
				'end'   => $end,
				'units' => $allocation['units'],
			);
			$first       = ( new DateTimeImmutable( '@' . $start ) )->setTimezone( $zone )->format( 'Y-m-d' );
			$last        = ( new DateTimeImmutable( '@' . ( $end - 1 ) ) )->setTimezone( $zone )->format( 'Y-m-d' );
			$cursor      = new DateTimeImmutable( $first, new DateTimeZone( 'UTC' ) );
			while ( $cursor->format( 'Y-m-d' ) <= $last ) {
				$dates[ $cursor->format( 'Y-m-d' ) ] = true;
				$cursor                              = $cursor->modify( '+1 day' );
			}
		}
		foreach ( array_keys( $dates ) as $date ) {
			$capacity = TQH_Resource_Policy::tqh_capacity( $next['data']['schedule'], $date, $next['quantity'] );
			if ( $capacity < $next['quantity'] ) {
				foreach ( TQH_Availability_Calendar::tqh_wall_windows( $date, $next['data']['schedule']['timezone'], array( array( 0, 1440 ) ) ) as $window ) {
					$limits[] = array(
						'start'    => $window[0],
						'end'      => $window[1],
						'capacity' => $capacity,
					);
				}
			}
		}
		$check = TQH_Availability_Capacity::tqh_check( $intervals, $next['quantity'], $limits );
		if ( ! $check['available'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_resource_capacity', TQH_Guarded_Messages::tqh_get( 'The physical or dated capacity is below already reserved demand. Move or cancel reservations first.', 'torqueharbor' ) );
		}
	}

	/**
	 * Checks actual service/location promises before applying an extra restriction.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current reads.
	 * @param string           $type Fixed service or location subject type.
	 * @param array            $subject Actual active subject record.
	 * @param array            $policy Proposed additional editable policy.
	 * @param string           $now Captured UTC command instant.
	 * @param bool             $base_only Optional. Only base location hours are being changed.
	 * @return void
	 */
	public static function tqh_subject( TQH_Unit_Of_Work $unit, string $type, array $subject, array $policy, string $now, bool $base_only = false ): void {
		$offset = 0;
		do {
			$allocations = $unit->tqh_find_allocations( array( 'end_after' => $now ), 500, $offset );
			foreach ( $allocations as $allocation ) {
				if ( self::tqh_occupies( $allocation, $now ) ) {
					$owner   = $unit->tqh_get_record( 'capacity_reservation', $allocation['record_id'] );
					$known   = null !== $owner && isset( $owner['data']['service_id'] ) && is_int( $owner['data']['service_id'] ) && 0 < $owner['data']['service_id'];
					$located = null !== $owner && isset( $owner['location_id'] ) && 0 < $owner['location_id'];
					if ( 'service' === $type ) {
						$service_intervals = $known ? self::tqh_service_intervals( $owner, $allocation, $now ) : array();
						$relevant          = $known ? in_array( $subject['id'], array_column( $service_intervals, 'service_id' ), true ) : self::tqh_legacy_relevant( $unit, $allocation, $type, $subject );
					} else {
						$relevant = $located ? ( $subject['id'] === $owner['location_id'] || ( 'rental' === ( $owner['data']['mode'] ?? '' ) && ( $owner['data']['request']['return_location_id'] ?? 0 ) === $subject['id'] ) ) : self::tqh_legacy_relevant( $unit, $allocation, $type, $subject );
					}
					if ( ! $relevant ) {
						continue;
					}
					if ( ! $known || ( 'location' === $type && ! $located ) ) {
						TQH_Domain_Exception::tqh_raise( 'tqh_resource_unresolved', TQH_Guarded_Messages::tqh_get( 'Reconcile the owner and location of an affected legacy reservation before restricting this schedule. Its capacity remains occupied.', 'torqueharbor' ) );
					}
					if ( 0 !== $subject['archived'] ) {
						TQH_Domain_Exception::tqh_raise( 'tqh_resource_promised', TQH_Guarded_Messages::tqh_get( 'Move or cancel current and future reservations before archiving this location or service.', 'torqueharbor' ) );
					}
					if ( 'location' === $type && 'rental' === ( $owner['data']['mode'] ?? '' ) ) {
						self::tqh_rental_location_cover( $policy, $subject, $owner, $now, $base_only );
						continue;
					}
					if ( 'service' === $type && is_array( $owner['data']['compound'] ?? null ) ) {
						foreach ( $service_intervals as $interval ) {
							if ( $subject['id'] === $interval['service_id'] ) {
								self::tqh_cover( $policy, max( self::tqh_time( $now ), self::tqh_time( $interval['start_at'] ) ), self::tqh_time( $interval['end_at'] ) );
							}
						}
						continue;
					}
					$start = max( self::tqh_time( $now ), self::tqh_time( $allocation['start_at'] ) );
					$end   = self::tqh_time( $allocation['end_at'] );
					self::tqh_cover( $policy, $start, $end );
					if ( 'location' === $type ) {
						self::tqh_cover( self::tqh_location_policy( $subject ), $start, $end );
					}
				}
			}
			$offset = TQH_Money::tqh_add( $offset, 500, PHP_INT_MAX );
			$more   = 500 === count( $allocations );
		} while ( $more );
	}

	/**
	 * Excludes an unresolved legacy promise only through actual disjoint identities.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current reads.
	 * @param array            $allocation Actual unresolved allocation.
	 * @param string           $type Fixed schedule subject type.
	 * @param array            $subject Current actual service or location.
	 * @return bool Whether the legacy promise may affect this particular schedule.
	 */
	private static function tqh_legacy_relevant( TQH_Unit_Of_Work $unit, array $allocation, string $type, array $subject ): bool {
		if ( 'extra' === $allocation['resource_type'] && 'service' === $type && ! empty( $subject['data']['extra_ids'] ) && is_array( $subject['data']['extra_ids'] ) ) {
			return in_array( $allocation['resource_id'], $subject['data']['extra_ids'], true );
		}
		$definitions = array();
		if ( 'resource' === $allocation['resource_type'] ) {
			$definition  = $unit->tqh_get_record( 'resource', $allocation['resource_id'] );
			$definitions = null === $definition ? array() : array( $definition );
		} elseif ( in_array( $allocation['resource_type'], array( 'vehicle', 'staff' ), true ) ) {
			$column = 'vehicle' === $allocation['resource_type'] ? 'vehicle_id' : 'staff_id';
			$offset = 0;
			do {
				$page        = $unit->tqh_find_records( 'resource', array( $column => $allocation['resource_id'] ), 500, $offset );
				$definitions = array_merge( $definitions, $page );
				$offset      = TQH_Money::tqh_add( $offset, 500, PHP_INT_MAX );
				$more        = 500 === count( $page );
			} while ( $more );
		}
		if ( array() === $definitions ) {
			return true;
		}
		foreach ( $definitions as $definition ) {
			if ( ! isset( $definition['location_id'], $definition['data']['service_ids'] ) || ! is_array( $definition['data']['service_ids'] ) ) {
				return true;
			}
			if ( 'location' === $type ) {
				if ( 0 === $definition['location_id'] || $subject['id'] === $definition['location_id'] ) {
					return true;
				}
			} elseif ( array() === $definition['data']['service_ids'] || in_array( $subject['id'], $definition['data']['service_ids'], true ) ) {
				if ( 0 === $definition['location_id'] || empty( $subject['data']['location_ids'] ) || in_array( $definition['location_id'], $subject['data']['location_ids'], true ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Preserves rental pickup/return promises without requiring an open shop overnight.
	 *
	 * @since 1.0.0
	 * @param array  $policy Proposed additional location restriction.
	 * @param array  $subject Proposed current location definition.
	 * @param array  $owner Actual capacity owner with immutable request facts.
	 * @param string $now Captured command instant.
	 * @param bool   $base_only Whether this change affects only base hours.
	 * @return void
	 */
	private static function tqh_rental_location_cover( array $policy, array $subject, array $owner, string $now, bool $base_only ): void {
		$request = $owner['data']['request'] ?? array();
		TQH_Data::tqh_require( isset( $request['start_at'], $request['end_at'], $request['return_location_id'], $request['after_hours_allowed'] ) && is_bool( $request['after_hours_allowed'] ) );
		foreach ( array( array( $owner['location_id'], $request['start_at'], false ), array( $request['return_location_id'], $request['end_at'], true ) ) as $boundary ) {
			if ( $subject['id'] !== $boundary[0] || $boundary[1] < $now ) {
				continue;
			}
			$instant = self::tqh_time( $boundary[1] );
			if ( $boundary[2] ) {
				--$instant;
			}
			if ( ! $base_only && ! TQH_Resource_Policy::tqh_contains_instant( $policy, self::tqh_time( $boundary[1] ), $boundary[2] ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_resource_promised', TQH_Guarded_Messages::tqh_get( 'This location schedule would close an existing rental pickup or return.', 'torqueharbor' ) );
			}
			if ( ! $request['after_hours_allowed'] && true !== TQH_Locations::tqh_is_open( $subject, TQH_Catalog_Selection::tqh_instant( $boundary[1] ), $boundary[2] ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_resource_promised', TQH_Guarded_Messages::tqh_get( 'These hours would close an existing rental pickup or return. Move or cancel that reservation first.', 'torqueharbor' ) );
			}
		}
	}
}
