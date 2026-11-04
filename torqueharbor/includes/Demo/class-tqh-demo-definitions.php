<?php
/**
 * New isolated training definitions produced through actual domain validators.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Never overwrites existing customers, inventory, schedules or policies.
 *
 * @since 1.0.0
 */
final class TQH_Demo_Definitions {
	/**
	 * Returns the eight fixed functional examples, independent of activation.
	 *
	 * @since 1.0.0
	 * @return array Fixed keys, actual modes and descriptive labels.
	 */
	public static function tqh_examples(): array {
		return array(
			'appointment-1' => array(
				'mode'  => 'appointment',
				'label' => TQH_Guarded_Messages::tqh_get( 'Demo – Oil service', 'torqueharbor' ),
			),
			'appointment-2' => array(
				'mode'  => 'appointment',
				'label' => TQH_Guarded_Messages::tqh_get( 'Demo – Safety inspection', 'torqueharbor' ),
			),
			'session-1'     => array(
				'mode'  => 'session',
				'label' => TQH_Guarded_Messages::tqh_get( 'Demo – Vehicle care workshop', 'torqueharbor' ),
			),
			'session-2'     => array(
				'mode'  => 'session',
				'label' => TQH_Guarded_Messages::tqh_get( 'Demo – Fleet briefing', 'torqueharbor' ),
			),
			'request-1'     => array(
				'mode'  => 'request',
				'label' => TQH_Guarded_Messages::tqh_get( 'Demo – Noise diagnosis', 'torqueharbor' ),
			),
			'request-2'     => array(
				'mode'  => 'request',
				'label' => TQH_Guarded_Messages::tqh_get( 'Demo – Warning light assessment', 'torqueharbor' ),
			),
			'rental-1'      => array(
				'mode'  => 'rental',
				'label' => TQH_Guarded_Messages::tqh_get( 'Demo – Compact day hire', 'torqueharbor' ),
			),
			'rental-2'      => array(
				'mode'  => 'rental',
				'label' => TQH_Guarded_Messages::tqh_get( 'Demo – Utility hire', 'torqueharbor' ),
			),
		);
	}

	/**
	 * Adds accepted communication metadata to one actual newly created record.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded unit.
	 * @param array            $row Actual new training-owned row.
	 * @param array            $metadata Trusted exact batch/key and all-communications-off policy.
	 * @return array Actual current tagged row.
	 */
	public static function tqh_tag( TQH_Unit_Of_Work $unit, array $row, array $metadata ): array {
		$data                = $row['data'];
		$data['portability'] = $metadata;
		return $unit->tqh_save_record(
			$row['type'],
			array(
				'id'   => $row['id'],
				'data' => $data,
			),
			$row['revision']
		);
	}

	/**
	 * Creates real linked location, customer, vehicle, service and capacity.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current atomic demo unit.
	 * @param string           $key Fixed stable example key.
	 * @param array            $definition Actual fixed example.
	 * @param array            $metadata Trusted import metadata.
	 * @param TQH_Actor        $actor Current manager of every affected domain.
	 * @return array Actual created identities and canonical selection.
	 */
	public static function tqh_create( TQH_Unit_Of_Work $unit, string $key, array $definition, array $metadata, TQH_Actor $actor ): array {
		$label  = $definition['label'];
		$mode   = $definition['mode'];
		$weekly = array();
		for ( $weekday = 0; 7 > $weekday; ++$weekday ) {
			$weekly[] = array(
				'weekday'      => $weekday,
				'start_minute' => 0,
				'end_minute'   => 1440,
			); }
		$category = TQH_Vehicles::tqh_save_category(
			$unit,
			array(
				'label'       => $label . ' / vehicle class',
				'description' => 'Isolated demonstration inventory.',
			),
			$actor
		);
		$location = TQH_Locations::tqh_save(
			$unit,
			array(
				'label'         => $label . ' / training desk',
				'timezone'      => 'UTC',
				'visibility'    => 'private',
				'address'       => 'Demo training site (fictional)',
				'opening_hours' => $weekly,
			),
			$actor
		);
		$customer = TQH_Customers::tqh_save(
			$unit,
			array(
				'name'              => $label . ' / customer',
				'email'             => 'demo-' . $key . '@example.invalid',
				'consent_marketing' => false,
			),
			$actor
		);
		$customer = self::tqh_tag( $unit, $customer, $metadata );
		$vehicle  = TQH_Vehicles::tqh_save(
			$unit,
			array(
				'customer_id'   => 'rental' === $mode ? 0 : $customer['id'],
				'category_id'   => $category['id'],
				'ownership'     => 'rental' === $mode ? 'company' : 'customer',
				'rentable'      => 'rental' === $mode,
				'plate'         => 'DEMO-' . strtoupper( $key ),
				'make'          => 'TorqueHarbor',
				'model'         => $key,
				'odometer_unit' => 'km',
				'color'         => 'Blue',
			),
			$actor
		);
		$policy   = 'rental' === $mode ? TQH_Rental_Policy::tqh_current( $unit ) : TQH_Booking_Policy::tqh_current( $unit );
		$currency = $policy['data']['prepayment_currency'];
		$service  = self::tqh_service( $unit, $label, $mode, $currency, $location['id'], $category['id'], $actor );
		$resource = null;
		$fleet    = null;
		$model    = null;
		if ( 'request' !== $mode ) {
			$role     = 'rental' === $mode ? 'rental_unit' : 'bay';
			$resource = TQH_Resources::tqh_save(
				$unit,
				array(
					'label'             => $label . ' / capacity',
					'role'              => $role,
					'physical_capacity' => 'session' === $mode ? 10 : 1,
					'location_id'       => $location['id'],
					'vehicle_id'        => 'rental' === $mode ? $vehicle['id'] : 0,
					'service_ids'       => array( $service['id'] ),
					'use_staff_default' => false,
					'schedule'          => array(
						'timezone' => 'UTC',
						'weekly'   => $weekly,
					),
				),
				$actor
			);
			$service  = TQH_Catalog_Definitions::tqh_save(
				$unit,
				array(
					'id'                    => $service['id'],
					'revision'              => $service['revision'],
					'resource_requirements' => array(
						array(
							'role'             => $role,
							'resource_ids'     => array( $resource['id'] ),
							'units'            => 1,
							'offset_seconds'   => 0,
							'duration_seconds' => 0,
						),
					),
				),
				$actor,
				'service'
			);
		}
		if ( 'rental' === $mode ) {
			$model = TQH_Rental_Fleet::tqh_save_model(
				$unit,
				array(
					'id'          => 0,
					'revision'    => 0,
					'label'       => $label . ' / model',
					'make'        => 'TorqueHarbor',
					'model'       => $key,
					'category_id' => $category['id'],
					'service_ids' => array( $service['id'] ),
					'archived'    => false,
				),
				$actor
			);
			$fleet = TQH_Rental_Fleet::tqh_save_unit(
				$unit,
				array(
					'id'               => 0,
					'revision'         => 0,
					'vehicle_id'       => $vehicle['id'],
					'vehicle_revision' => $vehicle['revision'],
					'model_id'         => $model['id'],
					'location_id'      => $location['id'],
					'resource_id'      => $resource['id'],
					'state'            => 'ready',
					'reason'           => '',
				),
				$actor
			);
		}
		$start     = gmdate( 'Y-m-d H:i:s', ( intdiv( time(), 60 ) + 1 ) * 60 );
		$selection = array(
			'service_id'        => $service['id'],
			'customer_id'       => $customer['id'],
			'vehicle_id'        => $vehicle['id'],
			'location_id'       => $location['id'],
			'participant_count' => 'session' === $mode ? 3 : 1,
		);
		if ( 'request' !== $mode ) {
			$selection['start_at'] = $start; }
		if ( 'rental' === $mode ) {
			$selection += array(
				'end_at'             => gmdate( 'Y-m-d H:i:s', strtotime( $start . ' UTC' ) + ( $policy['data']['weekly_multiple'] ? 604800 : 86400 ) ),
				'return_location_id' => $location['id'],
				'driver_age'         => 30,
			); }
		return array(
			'customer'  => $customer,
			'vehicle'   => $vehicle,
			'service'   => $service,
			'location'  => $location,
			'category'  => $category,
			'resource'  => $resource,
			'model'     => $model,
			'fleet'     => $fleet,
			'selection' => $selection,
		);
	}

	/**
	 * Creates a zero-price private service through the actual fixed catalog schema.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded unit.
	 * @param string           $label Actual descriptive training label.
	 * @param string           $mode Actual service mode.
	 * @param string           $currency Current policy-bound currency.
	 * @param int              $location_id Actual isolated location.
	 * @param int              $category_id Actual isolated vehicle category.
	 * @param TQH_Actor        $actor Current catalog manager.
	 * @return array Actual saved service.
	 */
	public static function tqh_service( TQH_Unit_Of_Work $unit, string $label, string $mode, string $currency, int $location_id, int $category_id, TQH_Actor $actor ): array {
		return TQH_Catalog_Definitions::tqh_save(
			$unit,
			array(
				'label'                 => $label,
				'description'           => 'Training example. No external collection or messages.',
				'mode'                  => $mode,
				'visibility'            => 'private',
				'currency'              => $currency,
				'base_minor'            => 0,
				'assessment_minor'      => 0,
				'location_ids'          => array( $location_id ),
				'vehicle_category_ids'  => array( $category_id ),
				'duration_seconds'      => 'request' === $mode ? 0 : 3600,
				'pricing_mode'          => 'request' === $mode ? 'estimate' : ( 'rental' === $mode ? 'rental' : 'fixed' ),
				'slot_interval_seconds' => 60,
				'rental'                => array(
					'security_minor'     => 0,
					'minimum_driver_age' => 18,
				),
			),
			$actor,
			'service'
		);
	}
}
