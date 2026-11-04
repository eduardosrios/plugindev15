<?php
/**
 * Physical rental handover, return, safety blocks and location reconciliation.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Preserves real observation times even when future promises conflict.
 *
 * @since 1.0.0
 */
final class TQH_Rental_Returns {

	/**
	 * Records actual pickup only against approved, funded, live capacity.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing lifecycle guard.
	 * @param array            $payload Exact rental/revision and observation fields.
	 * @param TQH_Actor        $actor Actual rental manager.
	 * @return array Actual started rental projection.
	 */
	public static function tqh_pickup( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Rental_Values::tqh_manager( $actor );
		TQH_Rental_Values::tqh_shape( $payload, array( 'id', 'revision', 'occurred_at', 'checklist', 'odometer_milli', 'fuel_milli', 'damage', 'photo_ids' ) );
		$current  = TQH_Rental_Lifecycle::tqh_current( $unit, $payload, $actor );
		$rental   = $current['rental'];
		$capacity = $current['capacity'];
		TQH_Data::tqh_require( 'scheduled' === $rental['status'] && 'approved' === $rental['data']['approval'] && 'confirmed' === $capacity['status'] && 0 === $rental['data']['pickup_inspection_id'] );
		$now  = gmdate( 'Y-m-d H:i:s' );
		$gate = TQH_Rentals::tqh_vehicle_availability_in_unit( $unit, $rental['vehicle_id'], $rental['start_at'], $rental['end_at'], $now );
		TQH_Data::tqh_require( ! $gate['blocked'] );
		$started = $unit->tqh_find_records(
			'rental',
			array(
				'vehicle_id' => $rental['vehicle_id'],
				'archived'   => 0,
				'status'     => 'started',
			),
			1
		);
		TQH_Data::tqh_require( array() === $started );
		$account  = TQH_Rental_Values::tqh_active( $unit, 'financial_account', $rental['data']['financial_account_id'] );
		$balance  = TQH_Finance::tqh_balance_in_unit( $unit, $account['id'] );
		$security = TQH_Money::tqh_add( $balance['security_liability_minor'], $balance['security_authorization_minor'] );
		$security = max( 0, $security - TQH_Financial_Reservations::tqh_reserved( $unit, $account['id'], 'security', 'outgoing' ) );
		if ( 0 < $account['data']['pricing']['security_minor'] ) {
			foreach ( TQH_Financial_Reservations::tqh_operations( $unit, $account['id'] ) as $operation ) {
				if ( 'security' === ( $operation['data']['purpose'] ?? '' ) && 'cancel' === ( $operation['data']['action'] ?? '' ) && in_array( $operation['status'], array( 'prepared', 'dispatched', 'pending', 'review' ), true ) ) {
					TQH_Domain_Exception::tqh_raise( 'tqh_rental_security_pending', TQH_Guarded_Messages::tqh_get( 'Reconcile the pending security cancellation before handing over the vehicle.', 'torqueharbor' ) );
				}
			}
		}
		TQH_Data::tqh_require( 0 === $balance['prepayment_due_minor'] && $security >= $account['data']['pricing']['security_minor'] );
		$inspection = TQH_Rental_Inspections::tqh_record( $unit, $rental, 'pickup', self::tqh_observation( $payload ), $actor );
		TQH_Reservations::tqh_transition_in_unit( $unit, $capacity['id'], $capacity['revision'], 'started', $actor );
		$data                         = $rental['data'];
		$data['actual_pickup_at']     = $inspection['start_at'];
		$data['pickup_inspection_id'] = $inspection['id'];
		$data['occupancy']            = 'started';
		$rental                       = $unit->tqh_save_record(
			'rental',
			array(
				'id'     => $rental['id'],
				'status' => 'started',
				'data'   => $data,
			),
			$rental['revision']
		);
		TQH_Rentals::tqh_event(
			$unit,
			$rental,
			'picked_up',
			$actor,
			array(
				'inspection_id' => $inspection['id'],
				'occurred_at'   => $inspection['start_at'],
			)
		);
		return TQH_Rentals::tqh_projection( $unit, $rental );
	}

	/**
	 * Records actual return without changing time to evade a future conflict.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual existing lifecycle guard.
	 * @param array            $payload Typed observations and explicit maintenance decision.
	 * @param TQH_Actor        $actor Actual rental manager.
	 * @return array Returned rental, real conflicts and outstanding financial review.
	 */
	public static function tqh_return( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Rental_Values::tqh_manager( $actor );
		TQH_Rental_Values::tqh_shape( $payload, array( 'id', 'revision', 'occurred_at', 'checklist', 'odometer_milli', 'fuel_milli', 'damage', 'photo_ids', 'maintenance_required', 'maintenance_reason' ) );
		$current  = TQH_Rental_Lifecycle::tqh_current( $unit, $payload, $actor );
		$rental   = $current['rental'];
		$capacity = $current['capacity'];
		TQH_Data::tqh_require( 'started' === $rental['status'] && 'started' === $capacity['status'] && 0 === $rental['data']['return_inspection_id'] && is_bool( $payload['maintenance_required'] ) );
		$reason     = TQH_Rental_Values::tqh_text( $payload['maintenance_reason'], 2000, $payload['maintenance_required'] );
		$inspection = TQH_Rental_Inspections::tqh_record( $unit, $rental, 'return', self::tqh_observation( $payload ), $actor );
		$pickup     = TQH_Rental_Values::tqh_active( $unit, 'rental_inspection', $rental['data']['pickup_inspection_id'] );
		$fleet_unit = TQH_Rental_Values::tqh_active( $unit, 'rental_fleet_unit', $rental['parent_id'] );
		TQH_Data::tqh_require( $fleet_unit['vehicle_id'] === $rental['vehicle_id'] );
		$buffer                       = TQH_Rental_Values::tqh_integer( $rental['data']['return_buffer_seconds'], 0, 31536000 );
		$returned_at                  = TQH_Catalog_Selection::tqh_instant( $inspection['start_at'] );
		$buffer_until                 = $returned_at->modify( '+' . $buffer . ' seconds' )->format( 'Y-m-d H:i:s' );
		$conflicts                    = self::tqh_conflicts( $unit, $fleet_unit['data']['resource_id'], $capacity['id'], $pickup['start_at'], $buffer_until );
		$data                         = $rental['data'];
		$data['actual_return_at']     = $inspection['start_at'];
		$data['return_inspection_id'] = $inspection['id'];
		$data['occupancy']            = 'released';
		$data['charge_review']        = TQH_Rental_Charges::tqh_preview( $unit, $rental, $pickup, $inspection );
		$data['future_conflicts']     = $conflicts;
		$data['actual_buffer_until']  = $buffer_until;
		$data['maintenance_block_id'] = 0;
		if ( 0 < $buffer ) {
			self::tqh_block( $unit, $rental, $fleet_unit, $inspection, 'return_buffer', $buffer_until, '', $actor );
		}
		if ( $payload['maintenance_required'] ) {
			$block                        = self::tqh_block( $unit, $rental, $fleet_unit, $inspection, 'maintenance', null, $reason, $actor );
			$data['maintenance_block_id'] = $block['id'];
		}
		$unit_data                              = $fleet_unit['data'];
		$unit_data['actual_location_id']        = $rental['data']['return_location_id'];
		$unit_data['last_return_rental_id']     = $rental['id'];
		$unit_data['last_return_inspection_id'] = $inspection['id'];
		$unit_data['actor_digest']              = $actor->tqh_identity();
		$fleet_unit                             = $unit->tqh_save_record(
			'rental_fleet_unit',
			array(
				'id'     => $fleet_unit['id'],
				'status' => $payload['maintenance_required'] ? 'maintenance' : $fleet_unit['status'],
				'data'   => $unit_data,
			),
			$fleet_unit['revision']
		);
		TQH_Rental_Fleet::tqh_event( $unit, $fleet_unit, 'returned', $actor, $reason );
		TQH_Reservations::tqh_transition_in_unit( $unit, $capacity['id'], $capacity['revision'], 'released', $actor );
		$rental = $unit->tqh_save_record(
			'rental',
			array(
				'id'     => $rental['id'],
				'status' => 'returned',
				'data'   => $data,
			),
			$rental['revision']
		);
		TQH_Rentals::tqh_event(
			$unit,
			$rental,
			'returned',
			$actor,
			array(
				'inspection_id'        => $inspection['id'],
				'occurred_at'          => $inspection['start_at'],
				'future_conflicts'     => $conflicts,
				'maintenance_block_id' => $data['maintenance_block_id'],
			)
		);
		return TQH_Rentals::tqh_projection( $unit, $rental );
	}

	/**
	 * Selects the exact observation DTO without leaking command-only flags.
	 *
	 * @since 1.0.0
	 * @param array $payload Validated action shape.
	 * @return array Exact inspection boundary fields.
	 */
	private static function tqh_observation( array $payload ): array {
		return array_intersect_key( $payload, array_flip( array( 'occurred_at', 'checklist', 'odometer_milli', 'fuel_milli', 'damage', 'photo_ids' ) ) );
	}

	/**
	 * Retains a physical fact as a domain restriction without rewriting promises.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guard.
	 * @param array            $rental Actual rental.
	 * @param array            $fleet_unit Actual reciprocal unit.
	 * @param array            $inspection Actual return inspection.
	 * @param string           $kind Fixed maintenance or return_buffer.
	 * @param string|null      $until Actual buffer end; null for explicit maintenance clearance.
	 * @param string           $reason Validated reason.
	 * @param TQH_Actor        $actor Actual recording manager.
	 * @return array Real persisted physical restriction.
	 */
	private static function tqh_block( TQH_Unit_Of_Work $unit, array $rental, array $fleet_unit, array $inspection, string $kind, ?string $until, string $reason, TQH_Actor $actor ): array {
		return $unit->tqh_save_record(
			'rental_block',
			array(
				'parent_id'   => $rental['id'],
				'vehicle_id'  => $rental['vehicle_id'],
				'customer_id' => $rental['customer_id'],
				'location_id' => $rental['data']['return_location_id'],
				'code'        => $kind,
				'status'      => 'active',
				'start_at'    => $inspection['start_at'],
				'end_at'      => $until,
				'data'        => array(
					'unit_id'       => $fleet_unit['id'],
					'inspection_id' => $inspection['id'],
					'reason'        => $reason,
					'actor_digest'  => $actor->tqh_identity(),
				),
			)
		);
	}

	/**
	 * Detects actual other resource promises against the physical occupied range.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent reader.
	 * @param int              $resource_id Actual individually linked resource.
	 * @param int              $own_capacity Own reservation to exclude.
	 * @param string           $from Actual physical pickup.
	 * @param string           $until Actual physical return plus buffer.
	 * @return array Actual conflicting allocation/owner identities; never mutated.
	 */
	private static function tqh_conflicts( TQH_Unit_Of_Work $unit, int $resource_id, int $own_capacity, string $from, string $until ): array {
		if ( $from >= $until ) {
			return array();
		}
		$result = array();
		$offset = 0;
		$now    = gmdate( 'Y-m-d H:i:s' );
		do {
			$page  = $unit->tqh_find_allocations(
				array(
					'resource_type' => 'resource',
					'resource_id'   => $resource_id,
				),
				500,
				$offset
			);
			$count = count( $page );
			foreach ( $page as $allocation ) {
				$expired = 'held' === $allocation['state'] && null !== $allocation['expires_at'] && $allocation['expires_at'] <= $now;
				if ( $allocation['record_id'] === $own_capacity || $expired || in_array( $allocation['state'], array( 'released', 'expired', 'canceled' ), true ) || $allocation['start_at'] >= $until || $allocation['end_at'] <= $from ) {
					continue;
				}
				$owner    = $unit->tqh_get_record( 'capacity_reservation', $allocation['record_id'] );
				$result[] = array(
					'allocation_id'           => $allocation['id'],
					'capacity_reservation_id' => $allocation['record_id'],
					'owner_type'              => $owner['data']['owner_type'] ?? 'unresolved',
					'owner_id'                => $owner['parent_id'] ?? 0,
					'start_at'                => $allocation['start_at'],
					'end_at'                  => $allocation['end_at'],
				);
			}
			$offset = TQH_Money::tqh_add( $offset, 500, PHP_INT_MAX );
		} while ( 500 === $count );
		return $result;
	}

	/**
	 * Explicitly clears one physical maintenance hold without clearing D09 safety.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual current guard.
	 * @param array            $payload Unit/block identities, revisions and reason.
	 * @param TQH_Actor        $actor Actual manager.
	 * @return array Actual cleared block and current unit.
	 */
	public static function tqh_clear( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Rental_Values::tqh_manager( $actor );
		TQH_Rental_Values::tqh_shape( $payload, array( 'unit_id', 'revision', 'block_id', 'block_revision', 'reason' ) );
		$fleet_unit = TQH_Rental_Values::tqh_active( $unit, 'rental_fleet_unit', TQH_Rental_Values::tqh_integer( $payload['unit_id'], 1 ) );
		$block      = TQH_Rental_Values::tqh_active( $unit, 'rental_block', TQH_Rental_Values::tqh_integer( $payload['block_id'], 1 ) );
		TQH_Data::tqh_require( TQH_Rental_Values::tqh_integer( $payload['revision'], 1 ) === $fleet_unit['revision'] && TQH_Rental_Values::tqh_integer( $payload['block_revision'], 1 ) === $block['revision'] && 'maintenance' === $block['code'] && 'active' === $block['status'] && $block['vehicle_id'] === $fleet_unit['vehicle_id'] && $block['data']['unit_id'] === $fleet_unit['id'] );
		$reason               = TQH_Rental_Values::tqh_text( $payload['reason'], 2000, true );
		$data                 = $block['data'];
		$data['cleared_at']   = gmdate( 'Y-m-d H:i:s' );
		$data['clear_reason'] = $reason;
		$data['cleared_by']   = $actor->tqh_identity();
		$block                = $unit->tqh_save_record(
			'rental_block',
			array(
				'id'     => $block['id'],
				'status' => 'cleared',
				'data'   => $data,
			),
			$block['revision']
		);
		$remaining            = $unit->tqh_find_records(
			'rental_block',
			array(
				'vehicle_id' => $fleet_unit['vehicle_id'],
				'code'       => 'maintenance',
				'status'     => 'active',
				'archived'   => 0,
			),
			1
		);
		if ( array() === $remaining && 'maintenance' === $fleet_unit['status'] ) {
			$unit_data                 = $fleet_unit['data'];
			$unit_data['state_reason'] = $reason;
			$fleet_unit                = $unit->tqh_save_record(
				'rental_fleet_unit',
				array(
					'id'     => $fleet_unit['id'],
					'status' => 'ready',
					'data'   => $unit_data,
				),
				$fleet_unit['revision']
			);
		}
		TQH_Rental_Fleet::tqh_event( $unit, $fleet_unit, 'maintenance_cleared', $actor, $reason );
		return array(
			'unit'  => $fleet_unit,
			'block' => $block,
		);
	}

	/**
	 * Reconciles actual fleet location only after existing promises are preserved.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guard.
	 * @param array            $payload Actual unit/revision/location/reason.
	 * @param TQH_Actor        $actor Actual rental manager.
	 * @return array Saved actually located unit.
	 */
	public static function tqh_relocate( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Rental_Values::tqh_manager( $actor );
		TQH_Rental_Values::tqh_shape( $payload, array( 'unit_id', 'revision', 'location_id', 'reason' ) );
		$fleet_unit = TQH_Rental_Values::tqh_active( $unit, 'rental_fleet_unit', TQH_Rental_Values::tqh_integer( $payload['unit_id'], 1 ) );
		TQH_Data::tqh_require( TQH_Rental_Values::tqh_integer( $payload['revision'], 1 ) === $fleet_unit['revision'] );
		$location = TQH_Rental_Values::tqh_active( $unit, 'location', TQH_Rental_Values::tqh_integer( $payload['location_id'], 1 ) );
		$resource = TQH_Rental_Values::tqh_active( $unit, 'resource', $fleet_unit['data']['resource_id'] );
		TQH_Data::tqh_require( $resource['location_id'] === $location['id'] && $resource['vehicle_id'] === $fleet_unit['vehicle_id'] );
		TQH_Rental_Fleet::tqh_require_no_promises( $unit, $fleet_unit['vehicle_id'], gmdate( 'Y-m-d H:i:s' ) );
		$reason                     = TQH_Rental_Values::tqh_text( $payload['reason'], 2000, true );
		$data                       = $fleet_unit['data'];
		$data['actual_location_id'] = $location['id'];
		$data['state_reason']       = $reason;
		$fleet_unit                 = $unit->tqh_save_record(
			'rental_fleet_unit',
			array(
				'id'          => $fleet_unit['id'],
				'location_id' => $location['id'],
				'data'        => $data,
			),
			$fleet_unit['revision']
		);
		TQH_Rental_Fleet::tqh_event( $unit, $fleet_unit, 'relocated', $actor, $reason );
		return $fleet_unit;
	}
}
