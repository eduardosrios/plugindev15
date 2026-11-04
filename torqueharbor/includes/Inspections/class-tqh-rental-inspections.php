<?php
/**
 * Immutable pickup/return observations linked to actual rental evidence.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Records physical events without replacing them with planned times.
 *
 * @since 1.0.0
 */
final class TQH_Rental_Inspections {

	/**
	 * Validates one event's actual readings, answers and original diagram marks.
	 *
	 * @since 1.0.0
	 * @param array  $payload Event observation fields.
	 * @param array  $definitions Immutable checklist definitions for this rental.
	 * @param string $now Exact UTC current time.
	 * @return array Complete pure observation DTO.
	 */
	public static function tqh_validate( array $payload, array $definitions, string $now ): array {
		TQH_Rental_Values::tqh_shape( $payload, array( 'occurred_at', 'checklist', 'odometer_milli', 'fuel_milli', 'damage', 'photo_ids' ) );
		$at = TQH_Rental_Values::tqh_instant( $payload['occurred_at'] );
		TQH_Data::tqh_require( $at <= $now && is_array( $payload['checklist'] ) && is_array( $payload['damage'] ) && array_is_list( $payload['damage'] ) && 100 >= count( $payload['damage'] ) );
		$answers = array();
		$keys    = array_column( $definitions, 'key' );
		TQH_Data::tqh_require( array() === array_diff( array_keys( $payload['checklist'] ), $keys ) );
		foreach ( $definitions as $definition ) {
			$key     = $definition['key'];
			$present = array_key_exists( $key, $payload['checklist'] );
			TQH_Data::tqh_require( ( ! $definition['required'] || $present ) && ( ! $present || is_bool( $payload['checklist'][ $key ] ) ) );
			$answers[] = array(
				'key'      => $key,
				'label'    => $definition['label'],
				'required' => $definition['required'],
				'result'   => $present ? $payload['checklist'][ $key ] : null,
			);
		}
		$damage = array();
		foreach ( $payload['damage'] as $mark ) {
			TQH_Data::tqh_require( is_array( $mark ) );
			TQH_Rental_Values::tqh_shape( $mark, array( 'area', 'x_milli', 'y_milli', 'description' ) );
			TQH_Data::tqh_require( in_array( $mark['area'], array( 'front', 'rear', 'left', 'right', 'roof', 'interior', 'wheels' ), true ) );
			$damage[] = array(
				'area'        => $mark['area'],
				'x_milli'     => TQH_Rental_Values::tqh_integer( $mark['x_milli'], 0, 1000 ),
				'y_milli'     => TQH_Rental_Values::tqh_integer( $mark['y_milli'], 0, 1000 ),
				'description' => TQH_Rental_Values::tqh_text( $mark['description'], 1000, true ),
			);
		}
		$photos = TQH_Catalog_Values::tqh_value( $payload['photo_ids'], TQH_Catalog_Values::tqh_ids( TQH_Guarded_Messages::tqh_get( 'Rental inspection photographs', 'torqueharbor' ), 'private_file' ) );
		TQH_Data::tqh_require( 25 >= count( $photos ) );
		return array(
			'occurred_at'    => $at,
			'checklist'      => $answers,
			'odometer_milli' => TQH_Rental_Values::tqh_integer( $payload['odometer_milli'], 0, 9000000000000 ),
			'fuel_milli'     => TQH_Rental_Values::tqh_integer( $payload['fuel_milli'], 0, 1000 ),
			'damage'         => $damage,
			'photo_ids'      => $photos,
		);
	}

	/**
	 * Appends a genuine immutable event and the shared validated odometer fact.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual lifecycle guard.
	 * @param array            $rental Actual current authorized rental.
	 * @param string           $event Server-fixed pickup or return.
	 * @param array            $payload Exact observation fields.
	 * @param TQH_Actor        $actor Actual rental manager.
	 * @return array Saved inspection with actual reading/photo links.
	 */
	public static function tqh_record( TQH_Unit_Of_Work $unit, array $rental, string $event, array $payload, TQH_Actor $actor ): array {
		TQH_Rental_Values::tqh_manager( $actor );
		TQH_Data::tqh_require( in_array( $event, array( 'pickup', 'return' ), true ) && 'rental' === $rental['type'] && 0 === $rental['archived'] && ( 'pickup' === $event ? 'scheduled' : 'started' ) === $rental['status'] );
		$observations = self::tqh_validate( $payload, $rental['data']['policy'][ $event . '_checklist' ], gmdate( 'Y-m-d H:i:s' ) );
		$existing     = $unit->tqh_find_records(
			'rental_inspection',
			array(
				'parent_id' => $rental['id'],
				'code'      => $event,
			),
			1
		);
		TQH_Data::tqh_require( array() === $existing );
		$vehicle = TQH_Rental_Values::tqh_active( $unit, 'vehicle', $rental['vehicle_id'] );
		TQH_Data::tqh_require( TQH_Rental_Fleet::tqh_vehicle( $vehicle ) && in_array( $vehicle['data']['odometer_unit'] ?? '', array( 'km', 'mi' ), true ) );
		if ( 'pickup' === $event ) {
			TQH_Data::tqh_require( $observations['occurred_at'] >= $rental['start_at'] && $observations['occurred_at'] < $rental['end_at'] );
		} else {
			$pickup = TQH_Rental_Values::tqh_active( $unit, 'rental_inspection', $rental['data']['pickup_inspection_id'] );
			TQH_Data::tqh_require( $pickup['parent_id'] === $rental['id'] && 'pickup' === $pickup['code'] && $observations['occurred_at'] >= $pickup['start_at'] && $observations['odometer_milli'] >= $pickup['quantity'] );
		}
		$photo_snapshots = array();
		foreach ( $observations['photo_ids'] as $file_id ) {
			$file = TQH_Rental_Values::tqh_active( $unit, 'private_file', $file_id );
			TQH_Data::tqh_require( 'active' === $file['status'] && $file['customer_id'] === $rental['customer_id'] && $file['vehicle_id'] === $rental['vehicle_id'] && ( $file['data']['rental_id'] ?? 0 ) === $rental['id'] && in_array( $file['code'], array( 'vehicle_photo', 'diagnostic' ), true ) && in_array( $file['data']['mime'] ?? '', array( 'image/jpeg', 'image/png', 'image/webp' ), true ) );
			$photo_snapshots[] = array(
				'id'       => $file['id'],
				'revision' => $file['revision'],
				'filename' => $file['data']['filename'],
				'mime'     => $file['data']['mime'],
				'sha256'   => $file['data']['sha256'],
			);
		}
		$reading                          = TQH_Vehicles::tqh_add_rental_reading_in_unit( $unit, $rental['id'], $observations['odometer_milli'], $observations['occurred_at'], $actor );
		$observations['odometer_unit']    = $vehicle['data']['odometer_unit'];
		$observations['scale']            = 1000;
		$observations['reading_id']       = $reading['id'];
		$observations['reading_revision'] = $reading['revision'];
		$observations['photos']           = $photo_snapshots;
		$observations['actor_digest']     = $actor->tqh_identity();
		$observations['recorded_at']      = gmdate( 'Y-m-d H:i:s' );
		$observations['rental_revision']  = $rental['revision'];
		$observations['rental_snapshot']  = array(
			'id'                   => $rental['id'],
			'revision'             => $rental['revision'],
			'label'                => $rental['label'],
			'customer_id'          => $rental['customer_id'],
			'vehicle_id'           => $rental['vehicle_id'],
			'customer'             => $rental['data']['customer_snapshot'],
			'vehicle'              => $rental['data']['vehicle_snapshot'],
			'start_at'             => $rental['start_at'],
			'end_at'               => $rental['end_at'],
			'pickup_location_id'   => $rental['location_id'],
			'return_location_id'   => $rental['data']['return_location_id'],
			'contract_document_id' => $rental['data']['contract_document_id'],
		);
		return $unit->tqh_save_record(
			'rental_inspection',
			array(
				'parent_id'   => $rental['id'],
				'customer_id' => $rental['customer_id'],
				'vehicle_id'  => $rental['vehicle_id'],
				'location_id' => 'pickup' === $event ? $rental['location_id'] : $rental['data']['return_location_id'],
				'code'        => $event,
				'status'      => 'recorded',
				'start_at'    => $observations['occurred_at'],
				'quantity'    => $observations['odometer_milli'],
				'label'       => $rental['label'],
				'data'        => $observations,
			)
		);
	}
}
