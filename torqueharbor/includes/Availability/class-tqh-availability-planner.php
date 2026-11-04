<?php
/**
 * Same-snapshot planning for quotes and guarded grouped reservations.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Selects a complete compatible group before allocations are persisted.
 *
 * @since 1.0.0
 */
final class TQH_Availability_Planner {
	/**
	 * Plans ordinary independent visits through the shared bounded search.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param array            $requests Canonical server requests.
	 * @param string           $now Captured UTC instant.
	 * @param array            $ignore Authorized replaced capacity IDs.
	 * @return array Complete actual plan.
	 */
	public static function tqh_plan( TQH_Unit_Of_Work $unit, array $requests, string $now, array $ignore = array() ): array {
		return self::tqh_plan_requests( $unit, $requests, $now, $ignore, null );
	}

	/**
	 * Plans every compound component with one physical vehicle envelope.
	 *
	 * Only the trusted compound compiler calls this facade. Component services,
	 * windows, resource eligibility, stock and explicit processing holds remain
	 * real tasks in the same existing bounded search as ordinary appointments.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded or read-only unit.
	 * @param array            $compiled Actual server-compiled current compound DTO.
	 * @param string           $now Captured UTC instant.
	 * @param array            $ignore Actual authorized replaced capacity IDs.
	 * @return array Actual complete root-indexed plan.
	 */
	public static function tqh_plan_compound( TQH_Unit_Of_Work $unit, array $compiled, string $now, array $ignore = array() ): array {
		TQH_Data::tqh_require( is_array( $compiled['components'] ?? null ) && array_is_list( $compiled['components'] ) && 0 < count( $compiled['components'] ) && 30 >= count( $compiled['components'] ) && is_array( $compiled['processing'] ?? null ) );
		$digest = $compiled['digest'] ?? null;
		$facts  = $compiled;
		unset( $facts['digest'] );
		TQH_Data::tqh_require( is_string( $digest ) && hash_equals( TQH_Visit_Values::tqh_digest( $facts ), $digest ) );
		$requests = array();
		foreach ( $compiled['components'] as $component ) {
			$request = $component['request'];
			foreach ( array( 'customer_id', 'vehicle_id', 'location_id' ) as $key ) {
				TQH_Data::tqh_require( is_int( $compiled[ $key ] ) && 0 < $compiled[ $key ] && $compiled[ $key ] === $request[ $key ] );
			}
			TQH_Data::tqh_require( in_array( $request['mode'], array( 'appointment', 'session' ), true ) && $request['start_at'] >= $compiled['start_at'] && $request['end_at'] <= $compiled['end_at'] );
			$requests[] = $request;
		}
		$result = self::tqh_plan_requests( $unit, $requests, $now, $ignore, $compiled );
		foreach ( $result['allocations'] as &$allocation ) {
			$allocation['request_index'] = 0;
		}
		unset( $allocation );
		return $result;
	}

	/**
	 * Trusted rental physical-state checker registered outside every unit.
	 *
	 * @var callable|null
	 */
	private static $tqh_rental_gate = null;

	/**
	 * Registers one fixed same-unit rental checker during bootstrap.
	 *
	 * @since 1.0.0
	 * @param callable $gate Actual rental physical-state producer.
	 * @throws LogicException When the checker is already registered.
	 */
	public static function tqh_register_rental_gate( callable $gate ): void {
		if ( null !== self::$tqh_rental_gate ) {
			throw new LogicException( 'The rental physical-state checker is already registered.' );
		}
		self::$tqh_rental_gate = $gate;
	}

	/**
	 * Checks a current eligible rental resource without external effects.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param array            $rental_resource Actual eligible resource.
	 * @param array            $request Canonical current request.
	 * @param string           $now Captured UTC evaluation instant.
	 * @param array            $references Current checked revision map.
	 * @return bool Whether actual fleet and physical facts permit this interval.
	 */
	private static function tqh_rental_open( TQH_Unit_Of_Work $unit, array $rental_resource, array $request, string $now, array &$references ): bool {
		if ( 'rental_unit' !== ( $rental_resource['data']['role'] ?? '' ) ) {
			return true;
		}
		if ( null === self::$tqh_rental_gate ) {
			return false;
		}
		$result = call_user_func( self::$tqh_rental_gate, $unit, $rental_resource['vehicle_id'], $request['start_at'], $request['end_at'], $now );
		TQH_Data::tqh_require( is_array( $result ) && is_bool( $result['blocked'] ?? null ) && is_array( $result['reasons'] ?? null ) && is_array( $result['references'] ?? null ) );
		$fleet_matches = false;
		foreach ( $result['references'] as $reference ) {
			TQH_Data::tqh_require( is_array( $reference ) && 3 === count( $reference ) && in_array( $reference['type'] ?? '', array( 'vehicle', 'resource', 'rental_fleet_unit', 'rental_model', 'rental', 'rental_block', 'maintenance_schedule', 'maintenance_due' ), true ) && is_int( $reference['id'] ?? null ) && 0 < $reference['id'] && is_int( $reference['revision'] ?? null ) && 0 < $reference['revision'] );
			$record = $unit->tqh_get_record( $reference['type'], $reference['id'] );
			TQH_Data::tqh_require( null !== $record && 0 === $record['archived'] && $record['revision'] === $reference['revision'] );
			self::tqh_reference( $references, $record );
			if ( 'rental_fleet_unit' === $record['type'] && $record['vehicle_id'] === $rental_resource['vehicle_id'] && $record['location_id'] === $request['location_id'] && ( $record['data']['resource_id'] ?? 0 ) === $rental_resource['id'] ) {
				$fleet_matches = true;
			}
		}
		return ! $result['blocked'] && $fleet_matches;
	}

	/**
	 * Finds actual resource assignments without writes or external effects.
	 *
	 * Requests are canonical server-produced availability DTOs. Ignored owner
	 * IDs belong to the internal authorized reschedule contract, never HTTP.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing consistent unit.
	 * @param array            $requests Canonical requests in stable visit order.
	 * @param string           $now Captured UTC instant for hold expiry.
	 * @param array            $ignore Optional. Authorized replaced reservation IDs.
	 * @param array|null       $compound Trusted compound compiler facts, or ordinary requests.
	 * @return array State, reason, revision references and complete assignments.
	 */
	private static function tqh_plan_requests( TQH_Unit_Of_Work $unit, array $requests, string $now, array $ignore, ?array $compound ): array {
		TQH_Data::tqh_date( $now );
		TQH_Data::tqh_require( array_is_list( $requests ) && 0 < count( $requests ) && 100 >= count( $requests ) );
		foreach ( $ignore as $id ) {
			TQH_Data::tqh_require( is_int( $id ) && 0 < $id );
		}
		$tasks      = array();
		$references = array();
		foreach ( $requests as $index => $request ) {
			$service = TQH_Resources::tqh_active( $unit, 'service', $request['service_id'] );
			TQH_Data::tqh_require( $request['service_revision'] === $service['revision'] && $request['mode'] === $service['data']['mode'] && 'request' !== $request['mode'] );
			$start   = TQH_Resource_Promises::tqh_time( $request['start_at'] );
			$end     = TQH_Resource_Promises::tqh_time( $request['end_at'] );
			$instant = TQH_Resource_Promises::tqh_time( $now );
			TQH_Data::tqh_require( $start < $end && 31536000 >= $end - $start );
			$lead    = $service['data']['minimum_notice_seconds'] ?? 0;
			$horizon = $service['data']['booking_horizon_seconds'] ?? 31536000;
			if ( $start < $instant + $lead || $start > $instant + $horizon ) {
				return self::tqh_result( 'unavailable', TQH_Guarded_Messages::tqh_get( 'Choose a time within the service booking notice and horizon.', 'torqueharbor' ) );
			}
			$first    = $start - $request['buffer_before_seconds'];
			$last     = $end + $request['buffer_after_seconds'];
			$location = TQH_Resources::tqh_active( $unit, 'location', $request['location_id'] );
			if ( ! self::tqh_subject_open( $unit, $request, $service, $location, $first, $last, $references ) ) {
				return self::tqh_result( 'unavailable', TQH_Guarded_Messages::tqh_get( 'The service or location is closed for this interval.', 'torqueharbor' ) );
			}
			$requirements = $request['resource_requirements'];
			if ( 'rental' === $request['mode'] && ! in_array( 'rental_unit', array_column( $requirements, 'role' ), true ) ) {
				$requirements[] = array(
					'role'             => 'rental_unit',
					'resource_ids'     => array(),
					'units'            => 1,
					'offset_seconds'   => 0,
					'duration_seconds' => 0,
				);
			}
			if ( 0 < $request['staff_id'] && ! in_array( 'staff', array_column( $requirements, 'role' ), true ) ) {
				$requirements[] = array(
					'role'             => 'staff',
					'resource_ids'     => array( $request['staff_id'] ),
					'units'            => 1,
					'offset_seconds'   => 0,
					'duration_seconds' => 0,
				);
			}
			if ( array() === $requirements ) {
				return self::tqh_result( 'configuration_required', TQH_Guarded_Messages::tqh_get( 'Configure an actual scheduling resource for this service.', 'torqueharbor' ) );
			}
			$primary_staff = true;
			foreach ( $requirements as $requirement ) {
				$requirement['selected_staff'] = 'staff' === $requirement['role'] && $primary_staff;
				if ( 'staff' === $requirement['role'] ) {
					$primary_staff = false;
				}
				$component_start = $start + $requirement['offset_seconds'];
				$component_end   = 0 < $requirement['duration_seconds'] ? $component_start + $requirement['duration_seconds'] : $end;
				TQH_Data::tqh_require( $start <= $component_start && $component_start < $component_end && $component_end <= $end );
				$units      = TQH_Money::tqh_multiply( $requirement['units'], 'session' === $request['mode'] ? $request['requested_capacity_units'] : 1, 100000 );
				$candidates = self::tqh_resources( $unit, $request, $requirement );
				if ( array() === $candidates ) {
					return self::tqh_result( 'configuration_required', TQH_Guarded_Messages::tqh_get( 'No eligible resource is configured for a required role.', 'torqueharbor' ) );
				}
				$choices = array();
				foreach ( $candidates as $definition ) {
					$window_start = $component_start - $request['buffer_before_seconds'];
					$window_end   = $component_end + $request['buffer_after_seconds'];
					if ( ! self::tqh_rental_open( $unit, $definition, $request, $now, $references ) || ! self::tqh_resource_open( $unit, $definition, $window_start, $window_end, $references ) ) {
						continue;
					}
					$existing       = self::tqh_existing( $unit, 'resource', $definition['id'], $window_start, $window_end, $now, $ignore );
					$staff_existing = 0 < $definition['staff_id'] ? self::tqh_staff_existing( $unit, $definition['staff_id'], $window_start, $window_end, $now, $ignore ) : array();
					$choices[]      = array(
						'resource_type'     => 'resource',
						'resource_id'       => $definition['id'],
						'start'             => $window_start,
						'end'               => $window_end,
						'units'             => $units,
						'physical'          => $definition['quantity'],
						'limits'            => self::tqh_limits( $definition, $window_start, $window_end ),
						'existing'          => $existing,
						'physical_staff_id' => $definition['staff_id'],
						'staff_existing'    => $staff_existing,
						'workload'          => self::tqh_workload( $unit, $definition, $first, $last, $now, $ignore ),
						'request_index'     => $index,
					);
				}
				usort(
					$choices,
					static function ( array $left, array $right ): int {
						return array( $left['workload'], $left['resource_id'] ) <=> array( $right['workload'], $right['resource_id'] );
					}
				);
				$tasks[] = $choices;
			}
			foreach ( $request['managed_extras'] as $extra ) {
				$current = TQH_Resources::tqh_active( $unit, 'service_extra', $extra['id'] );
				TQH_Data::tqh_require( $current['revision'] === $extra['revision'] && 'managed' === $current['data']['stock_mode'] && $current['data']['stock_quantity'] === $extra['stock_quantity'] );
				$tasks[] = array( self::tqh_fixed( $unit, 'extra', $extra['id'], $extra['quantity'], $extra['stock_quantity'], $first, $last, $now, $ignore, $index ) );
			}
			if ( null === $compound && 0 < $request['vehicle_id'] ) {
				$vehicle = $unit->tqh_get_record( 'vehicle', $request['vehicle_id'] );
				TQH_Data::tqh_require( null !== $vehicle && 0 === $vehicle['archived'] && 'active' === $vehicle['status'] );
				$vehicle_task             = self::tqh_fixed( $unit, 'vehicle', $vehicle['id'], 1, 1, $first, $last, $now, $ignore, $index );
				$vehicle_task['existing'] = self::tqh_vehicle_existing( $unit, $vehicle['id'], $vehicle_task['existing'], $first, $last, $now, $ignore );
				$tasks[]                  = array( $vehicle_task );
			}
		}
		if ( null !== $compound ) {
			$first      = TQH_Resource_Promises::tqh_time( $compound['start_at'] );
			$last       = TQH_Resource_Promises::tqh_time( $compound['end_at'] );
			$components = array();
			foreach ( $compound['components'] as $component ) {
				$components[ $component['key'] ] = $component;
				$first                           = min( $first, TQH_Resource_Promises::tqh_time( $component['request']['start_at'] ) - $component['request']['buffer_before_seconds'] );
				$last                            = max( $last, TQH_Resource_Promises::tqh_time( $component['request']['end_at'] ) + $component['request']['buffer_after_seconds'] );
			}
			$vehicle = TQH_Resources::tqh_active( $unit, 'vehicle', $compound['vehicle_id'] );
			TQH_Data::tqh_require( $vehicle['customer_id'] === $compound['customer_id'] );
			$vehicle_task             = self::tqh_fixed( $unit, 'vehicle', $vehicle['id'], 1, 1, $first, $last, $now, $ignore, 0 );
			$vehicle_task['existing'] = self::tqh_vehicle_existing( $unit, $vehicle['id'], $vehicle_task['existing'], $first, $last, $now, $ignore );
			$tasks[]                  = array( $vehicle_task );
			foreach ( $compound['processing'] as $processing ) {
				TQH_Data::tqh_require( isset( $components[ $processing['component_key'] ], $components[ $processing['after_key'] ] ) && is_int( $processing['seconds'] ) && 0 < $processing['seconds'] );
				$current = $components[ $processing['component_key'] ]['request'];
				$start   = TQH_Resource_Promises::tqh_time( $components[ $processing['after_key'] ]['request']['end_at'] );
				$end     = TQH_Resource_Promises::tqh_time( $current['start_at'] );
				TQH_Data::tqh_require( $end - $start === $processing['seconds'] && is_array( $processing['hold_resource_ids'] ) );
				foreach ( $processing['hold_resource_ids'] as $id ) {
					$resource = TQH_Resources::tqh_active( $unit, 'resource', $id );
					TQH_Data::tqh_require( TQH_Resources::tqh_eligible( $resource, $current['service_id'], $current['location_id'], $resource['data']['role'] ) );
					if ( ! self::tqh_resource_open( $unit, $resource, $start, $end, $references ) ) {
						return self::tqh_result( 'unavailable', TQH_Guarded_Messages::tqh_get( 'A required processing resource is unavailable during the gap.', 'torqueharbor' ) );
					}
					$task                        = self::tqh_fixed( $unit, 'resource', $id, 1, $resource['quantity'], $start, $end, $now, $ignore, 0 );
					$task['limits']              = self::tqh_limits( $resource, $start, $end );
					$task['compound_processing'] = true;
					$task['component_keys']      = array( $processing['component_key'] );
					$task['physical_staff_id']   = $resource['staff_id'];
					$task['staff_existing']      = 0 < $resource['staff_id'] ? self::tqh_staff_existing( $unit, $resource['staff_id'], $start, $end, $now, $ignore ) : array();
					$tasks[]                     = array( $task );
				}
			}
		}
		$selected = array();
		$attempts = 0;
		if ( ! self::tqh_search( $tasks, 0, $selected, $attempts ) ) {
			return self::tqh_result( 'unavailable', TQH_Guarded_Messages::tqh_get( 'The complete selection no longer has enough available capacity.', 'torqueharbor' ) );
		}
		if ( null !== $compound ) {
			$selected = self::tqh_processing_demands( $selected );
		}
		$result               = self::tqh_result( 'available', '' );
		$result['references'] = array_values( $references );
		if ( null !== $compound ) {
			$result['compound_allocations'] = array();
		}
		foreach ( $selected as $assignment ) {
			if ( null !== $compound ) {
				$keys              = 'vehicle' === $assignment['resource_type'] ? array_column( $compound['components'], 'key' ) : ( $assignment['component_keys'] ?? array( $compound['components'][ $assignment['request_index'] ]['key'] ) );
				$services          = array();
				$service_intervals = array();
				foreach ( $keys as $key ) {
					$request = $components[ $key ]['request'];
					$from    = max( $assignment['start'], TQH_Resource_Promises::tqh_time( $request['start_at'] ) - $request['buffer_before_seconds'] );
					$until   = min( $assignment['end'], TQH_Resource_Promises::tqh_time( $request['end_at'] ) + $request['buffer_after_seconds'] );
					if ( $from < $until ) {
						$services[]          = $request['service_id'];
						$service_intervals[] = array(
							'service_id' => $request['service_id'],
							'start_at'   => gmdate( 'Y-m-d H:i:s', $from ),
							'end_at'     => gmdate( 'Y-m-d H:i:s', $until ),
						);
					}
				}
				if ( 'resource' === $assignment['resource_type'] ) {
					foreach ( $compound['processing'] as $processing ) {
						if ( ! in_array( $assignment['resource_id'], $processing['hold_resource_ids'], true ) ) {
							continue;
						}
						$from  = max( $assignment['start'], TQH_Resource_Promises::tqh_time( $components[ $processing['after_key'] ]['request']['end_at'] ) );
						$until = min( $assignment['end'], TQH_Resource_Promises::tqh_time( $components[ $processing['component_key'] ]['request']['start_at'] ) );
						if ( $from < $until ) {
							$service_id          = $components[ $processing['component_key'] ]['request']['service_id'];
							$services[]          = $service_id;
							$keys[]              = $processing['component_key'];
							$service_intervals[] = array(
								'service_id' => $service_id,
								'start_at'   => gmdate( 'Y-m-d H:i:s', $from ),
								'end_at'     => gmdate( 'Y-m-d H:i:s', $until ),
							);
						}
					}
				}
				$result['compound_allocations'][] = array(
					'resource_type'     => $assignment['resource_type'],
					'resource_id'       => $assignment['resource_id'],
					'start_at'          => gmdate( 'Y-m-d H:i:s', $assignment['start'] ),
					'end_at'            => gmdate( 'Y-m-d H:i:s', $assignment['end'] ),
					'component_keys'    => array_values( array_unique( $keys ) ),
					'service_intervals' => $service_intervals,
					'service_ids'       => array_values( array_unique( $services ) ),
				);
			}
			$result['allocations'][] = array(
				'resource_type' => $assignment['resource_type'],
				'resource_id'   => $assignment['resource_id'],
				'start_at'      => gmdate( 'Y-m-d H:i:s', $assignment['start'] ),
				'end_at'        => gmdate( 'Y-m-d H:i:s', $assignment['end'] ),
				'units'         => $assignment['units'],
				'request_index' => $assignment['request_index'],
			);
		}
		return $result;
	}

	/**
	 * Creates a fixed shared-pool candidate with actual occupying demand.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param string           $type Fixed resource kind.
	 * @param int              $id Actual resource.
	 * @param int              $units Requested weight.
	 * @param int              $physical Actual stock or physical limit.
	 * @param int              $start Inclusive UTC timestamp.
	 * @param int              $end Exclusive UTC timestamp.
	 * @param string           $now Captured UTC instant.
	 * @param array            $ignore Authorized replaced reservation IDs.
	 * @param int              $index Current visit index.
	 * @return array Fixed candidate.
	 */
	private static function tqh_fixed( TQH_Unit_Of_Work $unit, string $type, int $id, int $units, int $physical, int $start, int $end, string $now, array $ignore, int $index ): array {
		return array(
			'resource_type' => $type,
			'resource_id'   => $id,
			'start'         => $start,
			'end'           => $end,
			'units'         => $units,
			'physical'      => $physical,
			'limits'        => array(),
			'existing'      => self::tqh_existing( $unit, $type, $id, $start, $end, $now, $ignore ),
			'workload'      => 0,
			'request_index' => $index,
		);
	}

	/**
	 * Produces an explicit result without claiming a partial assignment.
	 *
	 * @since 1.0.0
	 * @param string $state Available, unavailable or configuration_required.
	 * @param string $reason Safe customer reason.
	 * @return array Complete planner result.
	 */
	private static function tqh_result( string $state, string $reason ): array {
		return array(
			'state'       => $state,
			'reason'      => $reason,
			'references'  => array(),
			'allocations' => array(),
		);
	}

	/**
	 * Records a unique current definition revision.
	 *
	 * @since 1.0.0
	 * @param array $references Current map, by reference.
	 * @param array $record Actual resource or schedule.
	 * @return void
	 */
	private static function tqh_reference( array &$references, array $record ): void {
		$references[ $record['type'] . ':' . $record['id'] ] = array(
			'type'     => $record['type'],
			'id'       => $record['id'],
			'revision' => $record['revision'],
		);
	}

	/**
	 * Reads an optional unique additional service/location schedule.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param string           $type Fixed subject type.
	 * @param int              $id Actual subject.
	 * @param array            $references Current revision map.
	 * @return array|null Additional schedule or absent.
	 */
	private static function tqh_schedule( TQH_Unit_Of_Work $unit, string $type, int $id, array &$references ): ?array {
		$rows = $unit->tqh_find_records(
			'schedule',
			array(
				'parent_id' => $id,
				'code'      => $type,
				'archived'  => 0,
				'status'    => 'active',
			),
			2
		);
		TQH_Data::tqh_require( 2 > count( $rows ) );
		if ( array() === $rows ) {
			return null;
		}
		self::tqh_reference( $references, $rows[0] );
		return $rows[0];
	}

	/**
	 * Intersects actual base hours with additional schedule restrictions.
	 *
	 * Rental inventory remains occupied overnight; only pickup/return use desk
	 * opening hours. Resource calendars and downtime cover the full range.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param array            $request Canonical request.
	 * @param array            $service Current service.
	 * @param array            $location Current pickup location.
	 * @param int              $start Inclusive buffered timestamp.
	 * @param int              $end Exclusive buffered timestamp.
	 * @param array            $references Current revision map.
	 * @return bool Whether required location/service windows are covered.
	 */
	private static function tqh_subject_open( TQH_Unit_Of_Work $unit, array $request, array $service, array $location, int $start, int $end, array &$references ): bool {
		$service_schedule = self::tqh_schedule( $unit, 'service', $service['id'], $references );
		if ( null !== $service_schedule && ! TQH_Availability_Calendar::tqh_covers( TQH_Resource_Policy::tqh_range( $service_schedule['data']['schedule'], $start, $end ), $start, $end ) ) {
			return false;
		}
		if ( 'rental' === $request['mode'] ) {
			foreach ( array( array( $location, $request['start_at'], false ), array( TQH_Resources::tqh_active( $unit, 'location', $request['return_location_id'] ), $request['end_at'], true ) ) as $boundary ) {
				$schedule = self::tqh_schedule( $unit, 'location', $boundary[0]['id'], $references );
				$time     = TQH_Resource_Promises::tqh_time( $boundary[1] );
				if ( $boundary[2] ) {
					--$time;
				}
				if ( null !== $schedule && ! TQH_Resource_Policy::tqh_contains_instant( $schedule['data']['schedule'], TQH_Resource_Promises::tqh_time( $boundary[1] ), $boundary[2] ) ) {
					return false;
				}
				if ( ! $service['data']['rental']['after_hours_allowed'] && true !== TQH_Locations::tqh_is_open( $boundary[0], TQH_Catalog_Selection::tqh_instant( $boundary[1] ), $boundary[2] ) ) {
					return false;
				}
			}
			return true;
		}
		$schedule = self::tqh_schedule( $unit, 'location', $location['id'], $references );
		$windows  = TQH_Resource_Policy::tqh_range( TQH_Resource_Promises::tqh_location_policy( $location ), $start, $end );
		if ( null !== $schedule ) {
			$windows = TQH_Resource_Schedules::tqh_location_windows( $location, $schedule, $start, $end );
		}
		return TQH_Availability_Calendar::tqh_covers( $windows, $start, $end );
	}

	/**
	 * Lists actual eligible resources without truncating the candidate pool.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param array            $request Canonical request.
	 * @param array            $requirement Current role and membership restriction.
	 * @return array Current eligible definitions in identity order.
	 */
	private static function tqh_resources( TQH_Unit_Of_Work $unit, array $request, array $requirement ): array {
		$resources = array();
		$offset    = 0;
		do {
			$page = $unit->tqh_find_records(
				'resource',
				array(
					'code'     => $requirement['role'],
					'archived' => 0,
					'status'   => 'active',
				),
				500,
				$offset
			);
			foreach ( $page as $definition ) {
				if ( ! TQH_Resources::tqh_eligible( $definition, $request['service_id'], $request['location_id'], $requirement['role'] ) || ( array() !== $requirement['resource_ids'] && ! in_array( $definition['id'], $requirement['resource_ids'], true ) ) || ( $requirement['selected_staff'] && 0 < $request['staff_id'] && $definition['id'] !== $request['staff_id'] ) || ( 'rental_unit' === $requirement['role'] && $definition['vehicle_id'] !== $request['vehicle_id'] ) ) {
					continue;
				}
				$resources[] = $definition;
			}
			$offset = TQH_Money::tqh_add( $offset, 500, PHP_INT_MAX );
			$more   = 500 === count( $page );
		} while ( $more );
		return $resources;
	}

	/**
	 * Checks a resource calendar and retained actual downtime.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param array            $definition Current eligible resource.
	 * @param int              $start Inclusive buffered timestamp.
	 * @param int              $end Exclusive buffered timestamp.
	 * @param array            $references Current revision map.
	 * @return bool Whether the whole resource interval is open.
	 */
	private static function tqh_resource_open( TQH_Unit_Of_Work $unit, array $definition, int $start, int $end, array &$references ): bool {
		self::tqh_reference( $references, $definition );
		if ( ! TQH_Availability_Calendar::tqh_covers( TQH_Resource_Policy::tqh_range( $definition['data']['schedule'], $start, $end ), $start, $end ) ) {
			return false;
		}
		$rows = $unit->tqh_find_records(
			'resource_downtime',
			array(
				'parent_id'    => $definition['id'],
				'archived'     => 0,
				'status'       => 'active',
				'start_before' => gmdate( 'Y-m-d H:i:s', $end ),
				'end_after'    => gmdate( 'Y-m-d H:i:s', $start ),
			),
			1
		);
		if ( array() !== $rows ) {
			self::tqh_reference( $references, $rows[0] );
			return false;
		}
		return true;
	}

	/**
	 * Loads overlapping occupying allocations using one expiry instant.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param string           $type Actual pool type.
	 * @param int              $id Actual pool identity.
	 * @param int              $start Inclusive UTC timestamp.
	 * @param int              $end Exclusive UTC timestamp.
	 * @param string           $now Captured UTC instant.
	 * @param array            $ignore Authorized replaced reservation IDs.
	 * @return array Existing weighted intervals.
	 */
	private static function tqh_existing( TQH_Unit_Of_Work $unit, string $type, int $id, int $start, int $end, string $now, array $ignore ): array {
		$intervals = array();
		$offset    = 0;
		do {
			$page = $unit->tqh_find_allocations(
				array(
					'resource_type' => $type,
					'resource_id'   => $id,
					'start_before'  => gmdate( 'Y-m-d H:i:s', $end ),
					'end_after'     => gmdate( 'Y-m-d H:i:s', $start ),
				),
				500,
				$offset
			);
			foreach ( $page as $allocation ) {
				if ( ! in_array( $allocation['record_id'], $ignore, true ) && TQH_Resource_Promises::tqh_occupies( $allocation, $now ) ) {
					$intervals[] = array(
						'start'     => max( $start, TQH_Resource_Promises::tqh_time( $allocation['start_at'] ) ),
						'end'       => min( $end, TQH_Resource_Promises::tqh_time( $allocation['end_at'] ) ),
						'units'     => $allocation['units'],
						'record_id' => $allocation['record_id'],
					);
				}
			}
			$offset = TQH_Money::tqh_add( $offset, 500, PHP_INT_MAX );
			$more   = 500 === count( $page );
		} while ( $more );
		return $intervals;
	}

	/**
	 * Fences every resource alias of one physical staff account.
	 *
	 * Existing allocation windows union per capacity owner so legacy staff rows
	 * and resource aliases never count the same visit twice. New selected tasks
	 * still consume the physical person's single concurrent capacity.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param int              $id Actual linked WordPress staff account identity.
	 * @param int              $start Inclusive buffered timestamp.
	 * @param int              $end Exclusive buffered timestamp.
	 * @param string           $now Captured hold-expiry instant.
	 * @param array            $ignore Actual authorized replaced capacity IDs.
	 * @return array Per-owner physical staff demand.
	 */
	private static function tqh_staff_existing( TQH_Unit_Of_Work $unit, int $id, int $start, int $end, string $now, array $ignore ): array {
		$intervals = self::tqh_existing( $unit, 'staff', $id, $start, $end, $now, $ignore );
		$offset    = 0;
		do {
			$page = $unit->tqh_find_records( 'resource', array( 'staff_id' => $id ), 500, $offset );
			foreach ( $page as $definition ) {
				$intervals = array_merge( $intervals, self::tqh_existing( $unit, 'resource', $definition['id'], $start, $end, $now, $ignore ) );
			}
			$offset = TQH_Money::tqh_add( $offset, 500, PHP_INT_MAX );
			$more   = 500 === count( $page );
		} while ( $more );
		$owners = array();
		foreach ( $intervals as $interval ) {
			$owners[ $interval['record_id'] ][] = array( $interval['start'], $interval['end'] );
		}
		$result = array();
		foreach ( $owners as $windows ) {
			foreach ( TQH_Availability_Calendar::tqh_union( $windows ) as $window ) {
				$result[] = array(
					'start' => $window[0],
					'end'   => $window[1],
					'units' => 1,
				);
			}
		}
		return $result;
	}
	/**
	 * Fences physical vehicle aliases without counting a trip twice.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param int              $id Actual vehicle identity.
	 * @param array            $intervals Existing vehicle allocations.
	 * @param int              $start Inclusive UTC timestamp.
	 * @param int              $end Exclusive UTC timestamp.
	 * @param string           $now Captured UTC instant.
	 * @param array            $ignore Authorized replaced reservation IDs.
	 * @return array Per-owner interval unions with physical capacity one.
	 */
	private static function tqh_vehicle_existing( TQH_Unit_Of_Work $unit, int $id, array $intervals, int $start, int $end, string $now, array $ignore ): array {
		$offset = 0;
		do {
			$page = $unit->tqh_find_records( 'resource', array( 'vehicle_id' => $id ), 500, $offset );
			foreach ( $page as $definition ) {
				$intervals = array_merge( $intervals, self::tqh_existing( $unit, 'resource', $definition['id'], $start, $end, $now, $ignore ) );
			}
			$offset = TQH_Money::tqh_add( $offset, 500, PHP_INT_MAX );
			$more   = 500 === count( $page );
		} while ( $more );
		$owners = array();
		foreach ( $intervals as $interval ) {
			$owners[ $interval['record_id'] ][] = array( $interval['start'], $interval['end'] );
		}
		$result = array();
		foreach ( $owners as $windows ) {
			foreach ( TQH_Availability_Calendar::tqh_union( $windows ) as $window ) {
				$result[] = array(
					'start' => $window[0],
					'end'   => $window[1],
					'units' => 1,
				);
			}
		}
		return $result;
	}

	/**
	 * Builds local-day limits without assuming 24-hour UTC days.
	 *
	 * @since 1.0.0
	 * @param array $definition Current resource.
	 * @param int   $start Inclusive UTC timestamp.
	 * @param int   $end Exclusive UTC timestamp.
	 * @return array Lower capacities across actual timezone transitions.
	 */
	private static function tqh_limits( array $definition, int $start, int $end ): array {
		$policy = $definition['data']['schedule'];
		$zone   = new DateTimeZone( $policy['timezone'] );
		$first  = ( new DateTimeImmutable( '@' . $start ) )->setTimezone( $zone )->format( 'Y-m-d' );
		$last   = ( new DateTimeImmutable( '@' . ( $end - 1 ) ) )->setTimezone( $zone )->format( 'Y-m-d' );
		$cursor = new DateTimeImmutable( $first, new DateTimeZone( 'UTC' ) );
		$limits = array();
		while ( $cursor->format( 'Y-m-d' ) <= $last ) {
			$date     = $cursor->format( 'Y-m-d' );
			$capacity = TQH_Resource_Policy::tqh_capacity( $policy, $date, $definition['quantity'] );
			if ( $capacity < $definition['quantity'] ) {
				foreach ( TQH_Availability_Calendar::tqh_wall_windows( $date, $policy['timezone'], array( array( 0, 1440 ) ) ) as $window ) {
					$first_second = max( $start, $window[0] );
					$last_second  = min( $end, $window[1] );
					if ( $first_second < $last_second ) {
						$limits[] = array(
							'start'    => $first_second,
							'end'      => $last_second,
							'capacity' => $capacity,
						);
					}
				}
			}
			$cursor = $cursor->modify( '+1 day' );
		}
		return $limits;
	}

	/**
	 * Backtracks across whole-group demand instead of a greedy dead end.
	 *
	 * @since 1.0.0
	 * @param array $tasks Ordered candidate lists.
	 * @param int   $index Current task.
	 * @param array $selected Current candidate stack.
	 * @param int   $attempts Shared bounded search work.
	 * @return bool Whether a complete compatible assignment exists.
	 */
	private static function tqh_search( array $tasks, int $index, array &$selected, int &$attempts ): bool {
		if ( count( $tasks ) === $index ) {
			return true;
		}
		foreach ( $tasks[ $index ] as $candidate ) {
			++$attempts;
			if ( 10000 < $attempts ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_capacity_search', TQH_Guarded_Messages::tqh_get( 'Narrow the resource choices or split this group before checking availability.', 'torqueharbor' ) );
			}
			$own = array();
			foreach ( $selected as $previous ) {
				if ( $candidate['resource_type'] === $previous['resource_type'] && $candidate['resource_id'] === $previous['resource_id'] ) {
					$own[] = $previous;
				}
			}
			$own[]  = $candidate;
			$demand = array_merge( $candidate['existing'], self::tqh_processing_demands( $own ) );
			if ( ! TQH_Availability_Capacity::tqh_check( $demand, $candidate['physical'], $candidate['limits'] )['available'] ) {
				continue;
			}
			if ( 0 < ( $candidate['physical_staff_id'] ?? 0 ) ) {
				$staff_demand = array();
				foreach ( array_merge( $selected, array( $candidate ) ) as $assignment ) {
					if ( ( $assignment['physical_staff_id'] ?? 0 ) === $candidate['physical_staff_id'] ) {
						$assignment['resource_type'] = 'staff';
						$assignment['resource_id']   = $candidate['physical_staff_id'];
						$assignment['units']         = 1;
						$staff_demand[]              = $assignment;
					}
				}
				if ( ! TQH_Availability_Capacity::tqh_check( array_merge( $candidate['staff_existing'], self::tqh_processing_demands( $staff_demand ) ), 1, array() )['available'] ) {
					continue;
				}
			}
			$selected[] = $candidate;
			if ( self::tqh_search( $tasks, $index + 1, $selected, $attempts ) ) {
				return true;
			}
			array_pop( $selected );
		}
		return false;
	}

	/**
	 * Keeps one explicit processing hold from double-counting its own buffers.
	 *
	 * Normal simultaneous component demand remains additive. Only processing
	 * occupancy is unioned and clipped against the same visit's already allocated
	 * physical resource windows, using the existing pure interval operations.
	 * The identical normalization is used for search and persisted allocations.
	 *
	 * @since 1.0.0
	 * @param array $assignments Server-created candidate assignments.
	 * @return array Actual weighted component demand plus uncovered held windows.
	 */
	private static function tqh_processing_demands( array $assignments ): array {
		$normal  = array();
		$holds   = array();
		$windows = array();
		foreach ( $assignments as $assignment ) {
			$key = $assignment['resource_type'] . ':' . $assignment['resource_id'];
			if ( true === ( $assignment['compound_processing'] ?? false ) ) {
				$holds[ $key ][] = $assignment;
			} else {
				$normal[]          = $assignment;
				$windows[ $key ][] = array( $assignment['start'], $assignment['end'] );
			}
		}
		foreach ( $holds as $key => $group ) {
			$held           = array_map( static fn( array $assignment ): array => array( $assignment['start'], $assignment['end'] ), $group );
			$component_keys = array();
			foreach ( $group as $held_assignment ) {
				$component_keys = array_merge( $component_keys, $held_assignment['component_keys'] ?? array() );
			}
			foreach ( TQH_Availability_Calendar::tqh_subtract( $held, $windows[ $key ] ?? array() ) as $window ) {
				$assignment                   = $group[0];
				$assignment['component_keys'] = array_values( array_unique( $component_keys ) );
				$assignment['start']          = $window[0];
				$assignment['end']            = $window[1];
				$normal[]                     = $assignment;
			}
		}
		return $normal;
	}

	/**
	 * Computes actual resource workload across the local days of a proposed visit.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param array            $definition Current resource definition.
	 * @param int              $start Proposed inclusive timestamp.
	 * @param int              $end Proposed exclusive timestamp.
	 * @param string           $now Captured UTC instant.
	 * @param array            $ignore Optional. Authorized replaced owner IDs.
	 * @return int Actual checked occupied weighted seconds.
	 */
	public static function tqh_workload( TQH_Unit_Of_Work $unit, array $definition, int $start, int $end, string $now, array $ignore = array() ): int {
		$zone          = new DateTimeZone( $definition['data']['schedule']['timezone'] );
		$first         = ( new DateTimeImmutable( '@' . $start ) )->setTimezone( $zone )->format( 'Y-m-d' );
		$last          = ( new DateTimeImmutable( '@' . ( $end - 1 ) ) )->setTimezone( $zone )->format( 'Y-m-d' );
		$first_windows = TQH_Availability_Calendar::tqh_wall_windows( $first, $zone->getName(), array( array( 0, 1440 ) ) );
		$last_windows  = TQH_Availability_Calendar::tqh_wall_windows( $last, $zone->getName(), array( array( 0, 1440 ) ) );
		TQH_Data::tqh_require( array() !== $first_windows && array() !== $last_windows );
		$from      = $first_windows[0][0];
		$to        = $last_windows[ count( $last_windows ) - 1 ][1];
		$intervals = self::tqh_existing( $unit, 'resource', $definition['id'], $from, $to, $now, $ignore );
		if ( 0 < $definition['staff_id'] ) {
			$intervals = array_merge( $intervals, self::tqh_existing( $unit, 'staff', $definition['staff_id'], $from, $to, $now, $ignore ) );
		}
		return TQH_Availability_Capacity::tqh_workload( $intervals, $from, $to );
	}
}
