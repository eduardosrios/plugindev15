<?php
/**
 * Pure same-unit fleet safety predicate for actual rental resources.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Preserves physical truth independently of expected capacity intervals.
 *
 * @since 1.0.0
 */
final class TQH_Rental_Availability {

	/**
	 * Checks real fleet, maintenance, unreturned units and actual return buffers.
	 *
	 * The caller has already selected an actual rental_unit resource; this method
	 * neither accepts client modes nor promises/changes any allocation.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual same-unit read-only view.
	 * @param int              $vehicle_id Actual indexed company vehicle identity.
	 * @param string           $start_at Proposed exact UTC pickup.
	 * @param string           $end_at Proposed exact UTC return.
	 * @param string           $now Captured actual UTC evaluation time.
	 * @return array Typed blocked/reasons/current revision references.
	 */
	public static function tqh_check( TQH_Unit_Of_Work $unit, int $vehicle_id, string $start_at, string $end_at, string $now ): array {
		TQH_Rental_Values::tqh_integer( $vehicle_id, 1 );
		TQH_Rental_Values::tqh_instant( $start_at );
		TQH_Rental_Values::tqh_instant( $end_at );
		TQH_Rental_Values::tqh_instant( $now );
		TQH_Data::tqh_require( $end_at > $start_at );
		$result  = array(
			'blocked'    => false,
			'reasons'    => array(),
			'references' => array(),
		);
		$vehicle = $unit->tqh_get_record( 'vehicle', $vehicle_id );
		$rows    = $unit->tqh_find_records(
			'rental_fleet_unit',
			array(
				'vehicle_id' => $vehicle_id,
				'archived'   => 0,
			),
			2
		);
		if ( null === $vehicle || ! TQH_Rental_Fleet::tqh_vehicle( $vehicle ) || 1 !== count( $rows ) ) {
			return self::tqh_result( self::tqh_block( $result, 'fleet_configuration_required' ) );
		}
		$fleet_unit = $rows[0];
		$model      = $unit->tqh_get_record( 'rental_model', $fleet_unit['parent_id'] );
		$resource   = is_int( $fleet_unit['data']['resource_id'] ?? null ) ? $unit->tqh_get_record( 'resource', $fleet_unit['data']['resource_id'] ) : null;
		foreach ( array( $vehicle, $fleet_unit, $model, $resource ) as $record ) {
			if ( null !== $record && 0 === $record['archived'] ) {
				self::tqh_reference( $result, $record );
			}
		}
		if ( null === $model || 0 !== $model['archived'] || null === $resource || 0 !== $resource['archived'] || 'active' !== $resource['status'] || 'rental_unit' !== ( $resource['data']['role'] ?? '' ) || 1 !== $resource['quantity'] || $vehicle_id !== $resource['vehicle_id'] || $fleet_unit['location_id'] !== $resource['location_id'] || ! TQH_Rental_Fleet::tqh_matches( $vehicle, $model['parent_id'], $model['data']['make'] ?? '', $model['data']['model'] ?? '' ) || ! is_array( $model['data']['service_ids'] ?? null ) || ! TQH_Rental_Fleet::tqh_service_subset( $resource, $model['data']['service_ids'] ) ) {
			return self::tqh_result( self::tqh_block( $result, 'fleet_configuration_changed' ) );
		}
		if ( 'ready' !== $fleet_unit['status'] ) {
			$result = self::tqh_block( $result, 'fleet_not_ready' );
		}
		if ( ( $fleet_unit['data']['actual_location_id'] ?? null ) !== $fleet_unit['location_id'] ) {
			$result = self::tqh_block( $result, 'fleet_location_reconciliation_required' );
		}
		if ( ! class_exists( 'TQH_Maintenance', false ) ) {
			$result = self::tqh_block( $result, 'maintenance_status_unavailable' );
		} else {
			$maintenance = TQH_Maintenance::tqh_rental_block_in_unit( $unit, $vehicle_id, $now );
			TQH_Data::tqh_require( is_bool( $maintenance['blocked'] ?? null ) && is_bool( $maintenance['unknown'] ?? null ) && is_array( $maintenance['references'] ?? null ) && is_array( $maintenance['reasons'] ?? null ) );
			if ( $maintenance['blocked'] || $maintenance['unknown'] ) {
				$result = self::tqh_block( $result, $maintenance['unknown'] ? 'maintenance_reading_unknown' : 'maintenance_due' );
			}
			foreach ( TQH_Rental_Values::tqh_records(
				$unit,
				'maintenance_schedule',
				array(
					'vehicle_id' => $vehicle_id,
					'archived'   => 0,
					'status'     => 'active',
				)
			) as $schedule ) {
				if ( true !== ( $schedule['data']['config']['enabled'] ?? false ) || true !== ( $schedule['data']['config']['block_rentals'] ?? false ) ) {
					continue;
				}
				self::tqh_reference( $result, $schedule );
				foreach ( TQH_Rental_Values::tqh_records(
					$unit,
					'maintenance_due',
					array(
						'parent_id' => $schedule['id'],
						'archived'  => 0,
					)
				) as $due ) {
					self::tqh_reference( $result, $due );
				}
			}
		}
		foreach ( TQH_Rental_Values::tqh_records(
			$unit,
			'rental',
			array(
				'vehicle_id' => $vehicle_id,
				'archived'   => 0,
				'status'     => 'started',
			)
		) as $rental ) {
			self::tqh_reference( $result, $rental );
			$pickup = $rental['data']['actual_pickup_at'] ?? null;
			if ( ! is_string( $pickup ) || ! is_string( $rental['end_at'] ) || null !== ( $rental['data']['actual_return_at'] ?? null ) ) {
				$result = self::tqh_block( $result, 'physical_rental_status_unknown' );
				continue;
			}
			TQH_Rental_Values::tqh_instant( $pickup );
			TQH_Rental_Values::tqh_instant( $rental['end_at'] );
			if ( $rental['end_at'] <= $now || ( $start_at < $rental['end_at'] && $end_at > $pickup ) ) {
				$result = self::tqh_block( $result, $rental['end_at'] <= $now ? 'vehicle_overdue_unreturned' : 'vehicle_physically_out' );
			}
		}
		foreach ( TQH_Rental_Values::tqh_records(
			$unit,
			'rental_block',
			array(
				'vehicle_id' => $vehicle_id,
				'archived'   => 0,
				'status'     => 'active',
			)
		) as $block ) {
			self::tqh_reference( $result, $block );
			TQH_Data::tqh_require( in_array( $block['code'], array( 'maintenance', 'return_buffer' ), true ) && is_string( $block['start_at'] ) );
			TQH_Rental_Values::tqh_instant( $block['start_at'] );
			if ( null !== $block['end_at'] ) {
				TQH_Rental_Values::tqh_instant( $block['end_at'] );
				TQH_Data::tqh_require( $block['end_at'] > $block['start_at'] );
			}
			if ( ( null === $block['end_at'] || $start_at < $block['end_at'] ) && $end_at > $block['start_at'] ) {
				$result = self::tqh_block( $result, 'maintenance' === $block['code'] ? 'post_return_maintenance' : 'actual_return_buffer' );
			}
		}
		return self::tqh_result( $result );
	}

	/**
	 * Returns a stable typed list even for an early fail-closed result.
	 *
	 * @since 1.0.0
	 * @param array $result Current internal reference map and reasons.
	 * @return array Canonical public gate shape.
	 */
	private static function tqh_result( array $result ): array {
		ksort( $result['references'], SORT_STRING );
		$result['references'] = array_values( $result['references'] );
		$result['reasons']    = array_values( array_unique( $result['reasons'] ) );
		return $result;
	}

	/**
	 * Adds only a generic factual reason, never private maintenance notes.
	 *
	 * @since 1.0.0
	 * @param array  $result Current typed gate result.
	 * @param string $reason Fixed safe reason identifier.
	 * @return array Blocked gate result.
	 */
	private static function tqh_block( array $result, string $reason ): array {
		$result['blocked']   = true;
		$result['reasons'][] = $reason;
		return $result;
	}

	/**
	 * Binds every actual input revision without duplicates.
	 *
	 * @since 1.0.0
	 * @param array $result Current gate result, updated by reference.
	 * @param array $record Actual current nonarchived record.
	 * @return void
	 */
	private static function tqh_reference( array &$result, array $record ): void {
		$result['references'][ $record['type'] . ':' . $record['id'] ] = TQH_Rental_Values::tqh_reference( $record );
	}
}
