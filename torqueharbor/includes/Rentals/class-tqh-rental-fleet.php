<?php
/**
 * Actual model groups and individually located company rental vehicles.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Never substitutes a group quantity for real vehicle/resource identities.
 *
 * @since 1.0.0
 */
final class TQH_Rental_Fleet {

	/**
	 * Creates or revises a descriptive group of genuinely matching models.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded unit.
	 * @param array            $payload Complete model definition and revision.
	 * @param TQH_Actor        $actor Actual fleet manager.
	 * @return array Real saved model group.
	 */
	public static function tqh_save_model( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Rental_Values::tqh_manager( $actor );
		TQH_Rental_Values::tqh_shape( $payload, array( 'id', 'revision', 'label', 'make', 'model', 'category_id', 'service_ids', 'archived' ) );
		$id       = TQH_Rental_Values::tqh_integer( $payload['id'] );
		$revision = TQH_Rental_Values::tqh_integer( $payload['revision'] );
		$existing = 0 < $id ? $unit->tqh_get_record( 'rental_model', $id ) : null;
		TQH_Data::tqh_require( ( 0 === $id || null !== $existing ) && ( null === $existing ? 0 : $existing['revision'] ) === $revision && is_bool( $payload['archived'] ) );
		$category_id = TQH_Rental_Values::tqh_integer( $payload['category_id'], 1 );
		TQH_Rental_Values::tqh_active( $unit, 'vehicle_category', $category_id );
		$make     = TQH_Rental_Values::tqh_text( $payload['make'], 100, true );
		$model    = TQH_Rental_Values::tqh_text( $payload['model'], 100, true );
		$services = TQH_Catalog_Values::tqh_value( $payload['service_ids'], TQH_Catalog_Values::tqh_ids( TQH_Guarded_Messages::tqh_get( 'Rental services', 'torqueharbor' ), 'service' ) );
		foreach ( $services as $service_id ) {
			$service = TQH_Rental_Values::tqh_active( $unit, 'service', $service_id );
			TQH_Data::tqh_require( 'rental' === ( $service['data']['mode'] ?? '' ) && ( array() === $service['data']['vehicle_category_ids'] || in_array( $category_id, $service['data']['vehicle_category_ids'], true ) ) );
		}
		if ( null !== $existing ) {
			foreach ( TQH_Rental_Values::tqh_records(
				$unit,
				'rental_fleet_unit',
				array(
					'parent_id' => $id,
					'archived'  => 0,
				)
			) as $fleet_unit ) {
				$vehicle = TQH_Rental_Values::tqh_active( $unit, 'vehicle', $fleet_unit['vehicle_id'] );
				TQH_Data::tqh_require( ! $payload['archived'] && self::tqh_matches( $vehicle, $category_id, $make, $model ) );
				$resource = TQH_Rental_Values::tqh_active( $unit, 'resource', $fleet_unit['data']['resource_id'] );
				TQH_Data::tqh_require( self::tqh_service_subset( $resource, $services ) );
			}
		}
		$values = array(
			'parent_id' => $category_id,
			'label'     => TQH_Rental_Values::tqh_text( $payload['label'], 200, true ),
			'archived'  => $payload['archived'] ? 1 : 0,
			'status'    => 'active',
			'data'      => array(
				'make'        => $make,
				'model'       => $model,
				'service_ids' => $services,
			),
		);
		if ( 0 < $id ) {
			$values['id'] = $id;
		}
		return $unit->tqh_save_record( 'rental_model', $values, 0 < $id ? $revision : null );
	}

	/**
	 * Binds one active company vehicle to its actual model/location/resource.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded unit.
	 * @param array            $payload Exact current identities and operational state.
	 * @param TQH_Actor        $actor Actual rental manager.
	 * @return array Saved individual fleet unit.
	 */
	public static function tqh_save_unit( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Rental_Values::tqh_manager( $actor );
		TQH_Rental_Values::tqh_shape( $payload, array( 'id', 'revision', 'vehicle_id', 'vehicle_revision', 'model_id', 'location_id', 'resource_id', 'state', 'reason' ) );
		$id       = TQH_Rental_Values::tqh_integer( $payload['id'] );
		$revision = TQH_Rental_Values::tqh_integer( $payload['revision'] );
		$existing = 0 < $id ? TQH_Rental_Values::tqh_active( $unit, 'rental_fleet_unit', $id ) : null;
		TQH_Data::tqh_require( ( null === $existing ? 0 : $existing['revision'] ) === $revision && in_array( $payload['state'], array( 'ready', 'maintenance', 'inactive' ), true ) );
		$vehicle  = TQH_Rental_Values::tqh_active( $unit, 'vehicle', TQH_Rental_Values::tqh_integer( $payload['vehicle_id'], 1 ) );
		$group    = TQH_Rental_Values::tqh_active( $unit, 'rental_model', TQH_Rental_Values::tqh_integer( $payload['model_id'], 1 ) );
		$location = TQH_Rental_Values::tqh_active( $unit, 'location', TQH_Rental_Values::tqh_integer( $payload['location_id'], 1 ) );
		$resource = TQH_Rental_Values::tqh_active( $unit, 'resource', TQH_Rental_Values::tqh_integer( $payload['resource_id'], 1 ) );
		TQH_Data::tqh_require( TQH_Rental_Values::tqh_integer( $payload['vehicle_revision'], 1 ) === $vehicle['revision'] && self::tqh_vehicle( $vehicle ) && self::tqh_matches( $vehicle, $group['parent_id'], $group['data']['make'], $group['data']['model'] ) );
		TQH_Data::tqh_require( 'rental_unit' === ( $resource['data']['role'] ?? '' ) && 'active' === $resource['status'] && 1 === $resource['quantity'] && $vehicle['id'] === $resource['vehicle_id'] && $location['id'] === $resource['location_id'] && self::tqh_service_subset( $resource, $group['data']['service_ids'] ) );
		foreach ( TQH_Rental_Values::tqh_records(
			$unit,
			'rental_fleet_unit',
			array(
				'vehicle_id' => $vehicle['id'],
				'archived'   => 0,
			)
		) as $other ) {
			TQH_Data::tqh_require( $other['id'] === $id );
		}
		$reason = TQH_Rental_Values::tqh_text( $payload['reason'], 2000, null !== $existing || 'ready' !== $payload['state'] );
		if ( null !== $existing && ( $existing['vehicle_id'] !== $vehicle['id'] || $existing['location_id'] !== $location['id'] || $existing['data']['resource_id'] !== $resource['id'] || 'ready' !== $payload['state'] ) ) {
			self::tqh_require_no_promises( $unit, $existing['vehicle_id'], gmdate( 'Y-m-d H:i:s' ) );
		}
		if ( null !== $existing ) {
			TQH_Data::tqh_require( ( $existing['data']['actual_location_id'] ?? $existing['location_id'] ) === $location['id'] );
		}
		$values = array(
			'parent_id'   => $group['id'],
			'vehicle_id'  => $vehicle['id'],
			'location_id' => $location['id'],
			'label'       => $vehicle['label'],
			'status'      => $payload['state'],
			'data'        => array(
				'resource_id'        => $resource['id'],
				'actual_location_id' => $location['id'],
				'state_reason'       => $reason,
				'actor_digest'       => $actor->tqh_identity(),
			),
		);
		if ( 0 < $id ) {
			$values['id'] = $id;
		}
		$record = $unit->tqh_save_record( 'rental_fleet_unit', $values, 0 < $id ? $revision : null );
		self::tqh_event( $unit, $record, 'configured', $actor, $reason );
		return $record;
	}

	/**
	 * Resolves exactly one current fleet identity for the actual vehicle.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current reader.
	 * @param int              $vehicle_id Actual company vehicle.
	 * @return array Unique fleet unit.
	 */
	public static function tqh_for_vehicle( TQH_Unit_Of_Work $unit, int $vehicle_id ): array {
		$rows = $unit->tqh_find_records(
			'rental_fleet_unit',
			array(
				'vehicle_id' => $vehicle_id,
				'archived'   => 0,
			),
			2
		);
		if ( 1 !== count( $rows ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_rental_unit_setup', TQH_Guarded_Messages::tqh_get( 'Configure this individual fleet unit and its actual location before reserving it.', 'torqueharbor' ) );
		}
		return $rows[0];
	}

	/**
	 * Checks immutable company inventory boundaries without inferring ownership.
	 *
	 * @since 1.0.0
	 * @param array $vehicle Actual D02 vehicle record.
	 * @return bool Whether it remains actual eligible company inventory.
	 */
	public static function tqh_vehicle( array $vehicle ): bool {
		return 0 === $vehicle['archived'] && 'active' === $vehicle['status'] && 0 === $vehicle['customer_id'] && 'company' === ( $vehicle['data']['ownership'] ?? '' ) && true === ( $vehicle['data']['rentable'] ?? false );
	}

	/**
	 * Matches actual make/model/category, preserving individual identity.
	 *
	 * @since 1.0.0
	 * @param array  $vehicle Actual vehicle.
	 * @param int    $category_id Actual category.
	 * @param string $make Required model make.
	 * @param string $model Required model name.
	 * @return bool Whether this asset belongs to this identical model group.
	 */
	public static function tqh_matches( array $vehicle, int $category_id, string $make, string $model ): bool {
		return $category_id === $vehicle['parent_id'] && mb_strtolower( $make, 'UTF-8' ) === mb_strtolower( $vehicle['data']['make'] ?? '', 'UTF-8' ) && mb_strtolower( $model, 'UTF-8' ) === mb_strtolower( $vehicle['data']['model'] ?? '', 'UTF-8' );
	}

	/**
	 * Ensures resource eligibility cannot broaden a restricted model group.
	 *
	 * @since 1.0.0
	 * @param array $definition Actual resource definition.
	 * @param array $services Actual model's permitted service IDs; empty unrestricted.
	 * @return bool Whether all resource services remain eligible for this group.
	 */
	public static function tqh_service_subset( array $definition, array $services ): bool {
		$resource_services = $definition['data']['service_ids'] ?? null;
		return is_array( $resource_services ) && ( array() === $services || ( array() !== $resource_services && array() === array_diff( $resource_services, $services ) ) );
	}

	/**
	 * Preserves actual current/future promises before identity/status changes.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded unit.
	 * @param int              $vehicle_id Actual asset.
	 * @param string           $now Captured exact UTC now.
	 * @return void
	 */
	public static function tqh_require_no_promises( TQH_Unit_Of_Work $unit, int $vehicle_id, string $now ): void {
		foreach ( TQH_Rental_Values::tqh_records(
			$unit,
			'capacity_reservation',
			array(
				'vehicle_id' => $vehicle_id,
				'archived'   => 0,
				'status'     => array( 'held', 'confirmed', 'started' ),
			)
		) as $promise ) {
			$expired = 'held' === $promise['status'] && ( $promise['data']['expires_at'] ?? '' ) <= $now;
			if ( ! $expired && ( 'started' === $promise['status'] || null === $promise['end_at'] || $promise['end_at'] > $now ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_rental_fleet_promises', TQH_Guarded_Messages::tqh_get( 'Reconcile current and future reservations before changing this fleet unit or its location.', 'torqueharbor' ) );
			}
		}
	}

	/**
	 * Retains immutable operational configuration history and committed intent.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded unit.
	 * @param array            $record Actual saved fleet unit.
	 * @param string           $event Server-fixed event.
	 * @param TQH_Actor        $actor Actual manager.
	 * @param string           $reason Validated reason.
	 * @return void
	 */
	public static function tqh_event( TQH_Unit_Of_Work $unit, array $record, string $event, TQH_Actor $actor, string $reason ): void {
		$unit->tqh_save_record(
			'rental_fleet_event',
			array(
				'parent_id'   => $record['id'],
				'vehicle_id'  => $record['vehicle_id'],
				'location_id' => $record['location_id'],
				'code'        => $event,
				'start_at'    => gmdate( 'Y-m-d H:i:s' ),
				'data'        => array(
					'unit_revision' => $record['revision'],
					'state'         => $record['status'],
					'reason'        => $reason,
					'actor_digest'  => $actor->tqh_identity(),
				),
			)
		);
		$unit->tqh_enqueue(
			'rental.fleet.changed',
			array(
				'id'       => $record['id'],
				'revision' => $record['revision'],
			),
			'rental-fleet:' . $record['id'] . ':' . $record['revision']
		);
	}
}
