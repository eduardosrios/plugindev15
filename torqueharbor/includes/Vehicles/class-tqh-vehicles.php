<?php
/**
 * Individual vehicle ownership, categories and attributed readings.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps customer vehicles separate from company rental inventory.
 *
 * @since 1.0.0
 */
final class TQH_Vehicles {
	/**
	 * Initialized domain services.
	 *
	 * @since 1.0.0
	 * @var TQH_Plugin|null
	 */
	private static $tqh_plugin = null;

	/**
	 * Registers vehicle callbacks outside guarded transactions.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Initialized plugin services.
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ) {
		self::$tqh_plugin = $plugin;
		add_action( 'tqh_register_commands', array( __CLASS__, 'tqh_register_commands' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'tqh_register_routes' ) );
	}

	/**
	 * Registers explicit vehicle commands without a public generic dispatcher.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Shared guarded dispatcher.
	 */
	public static function tqh_register_commands( TQH_Command_Bus $bus ) {
		$bus->tqh_register( 'vehicles.save', array( __CLASS__, 'tqh_save' ), array( __CLASS__, 'tqh_authorize_actor' ) );
		$bus->tqh_register( 'vehicles.archive', array( __CLASS__, 'tqh_archive' ), array( __CLASS__, 'tqh_authorize_manager' ) );
		$bus->tqh_register( 'vehicles.reading.add', array( __CLASS__, 'tqh_add_reading' ), array( __CLASS__, 'tqh_authorize_actor' ) );
		$bus->tqh_register( 'vehicle_categories.save', array( __CLASS__, 'tqh_save_category' ), array( __CLASS__, 'tqh_authorize_manager' ) );
	}

	/**
	 * Allows authenticated actors; ownership is checked under the guard.
	 *
	 * @since 1.0.0
	 * @param array     $payload Command values reserved for domain checks.
	 * @param TQH_Actor $actor Trusted requesting identity.
	 * @return true|WP_Error Initial authorization result.
	 */
	public static function tqh_authorize_actor( array $payload, TQH_Actor $actor ) {
		return $actor->tqh_can( 'tqh_manage_vehicles' ) || 0 < $actor->tqh_user_id() ? true : new WP_Error( 'tqh_vehicle_forbidden', TQH_Guarded_Messages::tqh_get( 'Sign in to manage your vehicles.', 'torqueharbor' ), array( 'status' => 403 ) );
	}

	/**
	 * Requires the actual vehicle-management capability.
	 *
	 * @since 1.0.0
	 * @param array     $payload Command values reserved for domain checks.
	 * @param TQH_Actor $actor Trusted requesting identity.
	 * @return true|WP_Error Initial authorization result.
	 */
	public static function tqh_authorize_manager( array $payload, TQH_Actor $actor ) {
		return $actor->tqh_can( 'tqh_manage_vehicles' ) ? true : new WP_Error( 'tqh_vehicle_forbidden', TQH_Guarded_Messages::tqh_get( 'You cannot manage vehicle inventory.', 'torqueharbor' ), array( 'status' => 403 ) );
	}

	/**
	 * Saves an individual vehicle and validates its current customer/category.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current database state.
	 * @param array            $payload Typed vehicle fields and current update revision.
	 * @param TQH_Actor        $actor Trusted authorized identity.
	 * @return array Saved individual vehicle.
	 * @throws TQH_Domain_Exception When ownership, identity or submitted values are invalid.
	 */
	public static function tqh_save( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ) {
		$id       = TQH_Customers::tqh_optional_id( $payload, 'id' );
		$existing = 0 < $id ? $unit->tqh_get_record( 'vehicle', $id ) : null;
		if ( 0 < $id && null === $existing ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_vehicle_missing', TQH_Guarded_Messages::tqh_get( 'The vehicle is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		$manager = $actor->tqh_can( 'tqh_manage_vehicles' );
		if ( null !== $existing ) {
			self::tqh_assert_owner( $unit, $existing, $actor );
		}
		$allowed = array( 'id', 'revision', 'customer_id', 'category_id', 'plate', 'vin', 'make', 'model', 'year', 'odometer_unit', 'color', 'custom_fields' );
		if ( $manager ) {
			$allowed = array_merge( $allowed, array( 'ownership', 'rentable', 'notes' ) );
		}
		foreach ( array_keys( $payload ) as $key ) {
			if ( ! in_array( $key, $allowed, true ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_vehicle_field', TQH_Guarded_Messages::tqh_get( 'The vehicle form contains an unsupported field.', 'torqueharbor' ), array( 'status' => 400 ) );
			}
		}
		$revision = TQH_Customers::tqh_revision( $payload, $existing );
		$data     = null === $existing ? array(
			'ownership'     => 'customer',
			'rentable'      => false,
			'odometer_unit' => 'km',
		) : $existing['data'];
		foreach ( array(
			'plate' => 32,
			'vin'   => 32,
			'make'  => 100,
			'model' => 100,
			'color' => 100,
			'notes' => 20000,
		) as $field => $limit ) {
			if ( array_key_exists( $field, $payload ) ) {
				$data[ $field ] = TQH_Customers::tqh_text( $payload[ $field ], $limit, 'notes' === $field );
			}
		}
		if ( array_key_exists( 'year', $payload ) ) {
			if ( null !== $payload['year'] && ( ! is_int( $payload['year'] ) || 1886 > $payload['year'] || 1 + (int) gmdate( 'Y' ) < $payload['year'] ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_vehicle_year', TQH_Guarded_Messages::tqh_get( 'Enter a valid vehicle year.', 'torqueharbor' ), array( 'status' => 400 ) );
			}
			$data['year'] = $payload['year'];
		}
		if ( array_key_exists( 'ownership', $payload ) ) {
			if ( ! in_array( $payload['ownership'], array( 'customer', 'company' ), true ) || ( null !== $existing && $payload['ownership'] !== $data['ownership'] ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_vehicle_ownership', TQH_Guarded_Messages::tqh_get( 'Create a separate company asset instead of converting a customer vehicle.', 'torqueharbor' ), array( 'status' => 400 ) );
			}
			$data['ownership'] = $payload['ownership'];
		}
		if ( array_key_exists( 'rentable', $payload ) ) {
			if ( ! is_bool( $payload['rentable'] ) || ( $payload['rentable'] && 'company' !== $data['ownership'] ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_vehicle_rental_inventory', TQH_Guarded_Messages::tqh_get( 'Only a company asset can be available for rental.', 'torqueharbor' ), array( 'status' => 400 ) );
			}
			$data['rentable'] = $payload['rentable'];
		}
		$customer_id = null === $existing ? 0 : $existing['customer_id'];
		if ( array_key_exists( 'customer_id', $payload ) ) {
			if ( ! is_int( $payload['customer_id'] ) || 0 > $payload['customer_id'] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_vehicle_customer', TQH_Guarded_Messages::tqh_get( 'Choose a valid vehicle owner.', 'torqueharbor' ), array( 'status' => 400 ) );
			}
			$customer_id = $payload['customer_id'];
		}
		$customer       = 0 < $customer_id ? $unit->tqh_get_record( 'customer', $customer_id ) : null;
		$retained_owner = $manager && null !== $existing && $customer_id === $existing['customer_id'] && null !== $customer
			&& 1 === $customer['archived'] && 'archived' === $customer['status']
			&& empty( $customer['data']['privacy_job'] ) && empty( $customer['data']['privacy_redacted'] );
		if ( 'customer' === $data['ownership'] && ( null === $customer || ( 1 === $customer['archived'] && ! $retained_owner ) || ( ! $manager && ! self::tqh_owns_customer( $customer, $actor ) ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_vehicle_customer', TQH_Guarded_Messages::tqh_get( 'Choose an active customer profile that you can manage.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		if ( 'company' === $data['ownership'] && ( ! $manager || 0 !== $customer_id ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_vehicle_company', TQH_Guarded_Messages::tqh_get( 'Company inventory must remain separate from customer ownership.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$category_id = null === $existing ? 0 : $existing['parent_id'];
		if ( array_key_exists( 'category_id', $payload ) ) {
			$category_id = TQH_Customers::tqh_optional_id( $payload, 'category_id' );
		}
		$category = 0 < $category_id ? $unit->tqh_get_record( 'vehicle_category', $category_id ) : null;
		if ( null === $category || ( 1 === $category['archived'] && ( null === $existing || $category_id !== $existing['parent_id'] ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_vehicle_category', TQH_Guarded_Messages::tqh_get( 'Choose an available vehicle category.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		if ( array_key_exists( 'odometer_unit', $payload ) ) {
			if ( ! in_array( $payload['odometer_unit'], array( 'km', 'mi' ), true ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_vehicle_units', TQH_Guarded_Messages::tqh_get( 'Choose kilometres or miles.', 'torqueharbor' ), array( 'status' => 400 ) );
			}
			if ( null !== $existing && $payload['odometer_unit'] !== $data['odometer_unit'] && 0 < $unit->tqh_count_records(
				'vehicle_reading',
				array(
					'vehicle_id' => $id,
					'code'       => 'odometer',
				)
			) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_vehicle_units_locked', TQH_Guarded_Messages::tqh_get( 'Keep the saved odometer unit after readings have been recorded.', 'torqueharbor' ), array( 'status' => 409 ) );
			}
			$data['odometer_unit'] = $payload['odometer_unit'];
		}
		if ( array_key_exists( 'custom_fields', $payload ) ) {
			$data['custom_fields'] = TQH_Customers::tqh_custom_fields( $payload['custom_fields'] );
		}
		if ( empty( $data['plate'] ) && empty( $data['vin'] ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_vehicle_identity', TQH_Guarded_Messages::tqh_get( 'Enter a plate or individual vehicle identifier.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$record = array(
			'customer_id' => $customer_id,
			'owner_id'    => null === $customer ? 0 : $customer['owner_id'],
			'parent_id'   => $category_id,
			'code'        => isset( $data['plate'] ) && '' !== $data['plate'] ? $data['plate'] : $data['vin'],
			'label'       => trim( ( isset( $data['make'] ) ? $data['make'] : '' ) . ' ' . ( isset( $data['model'] ) ? $data['model'] : '' ) ),
			'data'        => $data,
		);
		if ( '' === $record['label'] ) {
			$record['label'] = $record['code'];
		}
		if ( null !== $existing ) {
			$record['id'] = $id;
		} else {
			$record['status'] = 'active';
		}
		$saved = $unit->tqh_save_record( 'vehicle', $record, $revision );
		$unit->tqh_enqueue(
			'vehicle.changed',
			array(
				'vehicle_id' => $saved['id'],
				'revision'   => $saved['revision'],
			),
			'vehicle:' . $saved['id'] . ':' . $saved['revision']
		);
		return $saved;
	}

	/**
	 * Matches an actual account or the trusted public form fingerprint.
	 *
	 * Zero account IDs never establish ownership. Public forms have no direct
	 * authenticated vehicle endpoint; an enclosing validated intake operation
	 * may call the domain helper with its server-established form actor.
	 *
	 * @since 1.0.0
	 * @param array     $customer Current customer loaded under the guard.
	 * @param TQH_Actor $actor Trusted actor from the actual requesting boundary.
	 * @return bool Whether this identity currently owns the customer.
	 */
	private static function tqh_owns_customer( array $customer, TQH_Actor $actor ) {
		if ( 0 < $actor->tqh_user_id() && $actor->tqh_user_id() === $customer['owner_id'] ) {
			return true;
		}
		$context = $actor->tqh_context();
		return 'public' === $actor->tqh_kind() && 0 === $customer['owner_id'] && isset( $context['fingerprint'], $customer['data']['intake_fingerprint'] ) && is_string( $context['fingerprint'] ) && '' !== $context['fingerprint'] && is_string( $customer['data']['intake_fingerprint'] ) && hash_equals( $customer['data']['intake_fingerprint'], $context['fingerprint'] );
	}
	/**
	 * Requires current customer ownership rather than a stale copied user ID.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param array            $vehicle Current individual vehicle.
	 * @param TQH_Actor        $actor Trusted requesting identity.
	 * @throws TQH_Domain_Exception When the actor does not own or manage the vehicle.
	 */
	public static function tqh_assert_owner( TQH_Unit_Of_Work $unit, array $vehicle, TQH_Actor $actor ) {
		if ( $actor->tqh_can( 'tqh_manage_vehicles' ) ) {
			return;
		}
		$customer = 0 < $vehicle['customer_id'] ? $unit->tqh_get_record( 'customer', $vehicle['customer_id'] ) : null;
		if ( null === $customer || 1 === $customer['archived'] || ! self::tqh_owns_customer( $customer, $actor ) || 'customer' !== $vehicle['data']['ownership'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_vehicle_missing', TQH_Guarded_Messages::tqh_get( 'The vehicle is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
	}

	/**
	 * Appends an immutable attributed reading in integer thousandths of its unit.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param array            $payload Vehicle, reading kind, value_milli, unit and measured_at UTC.
	 * @param TQH_Actor        $actor Trusted requesting identity.
	 * @return array Recorded reading with original attribution and timestamp.
	 * @throws TQH_Domain_Exception When units, ordering or ownership are invalid.
	 */
	public static function tqh_add_reading( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ) {
		$allowed = array( 'vehicle_id', 'kind', 'value_milli', 'unit', 'measured_at' );
		if ( array_diff( array_keys( $payload ), $allowed ) || ! isset( $payload['kind'], $payload['value_milli'], $payload['unit'], $payload['measured_at'] ) || ! in_array( $payload['kind'], array( 'odometer', 'engine_hours' ), true ) || ! is_int( $payload['value_milli'] ) || 0 > $payload['value_milli'] || 9000000000000 < $payload['value_milli'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_reading_invalid', TQH_Guarded_Messages::tqh_get( 'Enter a valid vehicle reading.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$id      = TQH_Customers::tqh_optional_id( $payload, 'vehicle_id' );
		$vehicle = 0 < $id ? $unit->tqh_get_record( 'vehicle', $id ) : null;
		if ( null === $vehicle || 1 === $vehicle['archived'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_vehicle_missing', TQH_Guarded_Messages::tqh_get( 'Choose an active vehicle.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		self::tqh_assert_owner( $unit, $vehicle, $actor );
		return self::tqh_record_reading( $unit, $vehicle, $payload, $actor );
	}


	/**
	 * Records a rental inspection reading using the actual company unit.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded operation.
	 * @param int              $rental_id Actual saved rental identifier.
	 * @param int              $value_milli Odometer in integer thousandths.
	 * @param string           $measured_at Actual observation time in UTC.
	 * @param TQH_Actor        $actor Current rental manager.
	 * @return array Immutable attributed reading.
	 * @throws TQH_Domain_Exception When the current rental or asset is invalid.
	 */
	public static function tqh_add_rental_reading_in_unit( TQH_Unit_Of_Work $unit, int $rental_id, int $value_milli, string $measured_at, TQH_Actor $actor ): array {
		$rental = 0 < $rental_id ? $unit->tqh_get_record( 'rental', $rental_id ) : null;
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_rentals' ) && null !== $rental && 0 === $rental['archived'] && in_array( $rental['status'], array( 'scheduled', 'started' ), true ) );
		$customer = $unit->tqh_get_record( 'customer', $rental['customer_id'] );
		$vehicle  = $unit->tqh_get_record( 'vehicle', $rental['vehicle_id'] );
		$fleet    = $unit->tqh_get_record( 'rental_fleet_unit', $rental['parent_id'] );
		TQH_Data::tqh_require( null !== $customer && 0 === $customer['archived'] && null !== $vehicle && 0 === $vehicle['archived'] && 'active' === $vehicle['status'] && 0 === $vehicle['customer_id'] && 'company' === ( $vehicle['data']['ownership'] ?? '' ) && true === ( $vehicle['data']['rentable'] ?? false ) && null !== $fleet && 0 === $fleet['archived'] && $fleet['vehicle_id'] === $vehicle['id'] );
		return self::tqh_record_reading(
			$unit,
			$vehicle,
			array(
				'vehicle_id'  => $vehicle['id'],
				'kind'        => 'odometer',
				'value_milli' => $value_milli,
				'unit'        => $vehicle['data']['odometer_unit'],
				'measured_at' => $measured_at,
			),
			$actor
		);
	}

	/**
	 * Applies common reading validation after an exact authority check.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded operation.
	 * @param array            $vehicle Actual authorized vehicle.
	 * @param array            $payload Typed reading values.
	 * @param TQH_Actor        $actor Original attributed identity.
	 * @return array Immutable attributed reading.
	 * @throws TQH_Domain_Exception When units, time or ordering are invalid.
	 */
	private static function tqh_record_reading( TQH_Unit_Of_Work $unit, array $vehicle, array $payload, TQH_Actor $actor ): array {
		$allowed = array( 'vehicle_id', 'kind', 'value_milli', 'unit', 'measured_at' );
		if ( array_diff( array_keys( $payload ), $allowed ) || ! isset( $payload['kind'], $payload['value_milli'], $payload['unit'], $payload['measured_at'] ) || ! in_array( $payload['kind'], array( 'odometer', 'engine_hours' ), true ) || ! is_int( $payload['value_milli'] ) || 0 > $payload['value_milli'] || 9000000000000 < $payload['value_milli'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_reading_invalid', TQH_Guarded_Messages::tqh_get( 'Enter a valid vehicle reading.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$id            = $vehicle['id'];
		$expected_unit = 'engine_hours' === $payload['kind'] ? 'h' : $vehicle['data']['odometer_unit'];
		$date          = is_string( $payload['measured_at'] ) ? DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $payload['measured_at'], new DateTimeZone( 'UTC' ) ) : false;
		if ( $expected_unit !== $payload['unit'] || false === $date || $date->format( 'Y-m-d H:i:s' ) !== $payload['measured_at'] || $date->getTimestamp() > time() ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_reading_units_date', TQH_Guarded_Messages::tqh_get( 'Use the vehicle unit and a valid current or past UTC reading time.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$filters = array(
			'vehicle_id' => $id,
			'code'       => $payload['kind'],
		);
		$same    = $unit->tqh_find_records( 'vehicle_reading', array_merge( $filters, array( 'start_at' => $payload['measured_at'] ) ), 1 );
		if ( $same ) {
			if ( $same[0]['quantity'] !== $payload['value_milli'] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_reading_conflict', TQH_Guarded_Messages::tqh_get( 'A different reading is already recorded at this time.', 'torqueharbor' ), array( 'status' => 409 ) );
			}
			return $same[0];
		}
		$before = $unit->tqh_find_records(
			'vehicle_reading',
			array_merge(
				$filters,
				array(
					'start_before' => $payload['measured_at'],
					'order_by'     => 'start_at',
					'order'        => 'DESC',
				)
			),
			1
		);
		$after  = $unit->tqh_find_records(
			'vehicle_reading',
			array_merge(
				$filters,
				array(
					'start_after' => $payload['measured_at'],
					'order_by'    => 'start_at',
					'order'       => 'ASC',
				)
			),
			1
		);
		if ( ( $before && $before[0]['quantity'] > $payload['value_milli'] ) || ( $after && $after[0]['quantity'] < $payload['value_milli'] ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_reading_decreasing', TQH_Guarded_Messages::tqh_get( 'The reading conflicts with the vehicle reading history.', 'torqueharbor' ), array( 'status' => 409 ) );
		}
		$record = $unit->tqh_save_record(
			'vehicle_reading',
			array(
				'vehicle_id'  => $id,
				'customer_id' => $vehicle['customer_id'],
				'owner_id'    => $actor->tqh_user_id(),
				'code'        => $payload['kind'],
				'label'       => 'engine_hours' === $payload['kind'] ? TQH_Guarded_Messages::tqh_get( 'Engine hours', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Odometer', 'torqueharbor' ),
				'status'      => 'recorded',
				'quantity'    => $payload['value_milli'],
				'start_at'    => $payload['measured_at'],
				'data'        => array(
					'unit'        => $payload['unit'],
					'scale'       => 1000,
					'recorded_by' => $actor->tqh_user_id(),
					'recorded_at' => gmdate( 'Y-m-d H:i:s' ),
				),
			)
		);
		$unit->tqh_enqueue(
			'vehicle.reading.recorded',
			array(
				'vehicle_id' => $id,
				'reading_id' => $record['id'],
				'kind'       => $payload['kind'],
			),
			'vehicle-reading:' . $record['id']
		);
		return $record;
	}

	/**
	 * Archives/restores a vehicle while retaining all linked history.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param array            $payload Vehicle id, revision and archived boolean.
	 * @param TQH_Actor        $actor Authorized manager.
	 * @return array Saved archived/restored vehicle.
	 * @throws TQH_Domain_Exception When the request or revision is invalid.
	 */
	public static function tqh_archive( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ) {
		$id      = TQH_Customers::tqh_optional_id( $payload, 'id' );
		$vehicle = 0 < $id ? $unit->tqh_get_record( 'vehicle', $id ) : null;
		if ( ! $actor->tqh_can( 'tqh_manage_vehicles' ) || null === $vehicle || ! array_key_exists( 'archived', $payload ) || ! is_bool( $payload['archived'] ) || array_diff( array_keys( $payload ), array( 'id', 'revision', 'archived' ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_vehicle_archive', TQH_Guarded_Messages::tqh_get( 'Choose a valid vehicle archive action.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		return $unit->tqh_save_record(
			'vehicle',
			array(
				'id'       => $id,
				'archived' => $payload['archived'] ? 1 : 0,
				'status'   => $payload['archived'] ? 'archived' : 'active',
			),
			TQH_Customers::tqh_revision( $payload, $vehicle )
		);
	}

	/**
	 * Creates or updates a reusable arbitrary vehicle category.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param array            $payload Label, description and optional id/revision/archive flag.
	 * @param TQH_Actor        $actor Authorized manager.
	 * @return array Saved vehicle category.
	 * @throws TQH_Domain_Exception When category values are invalid.
	 */
	public static function tqh_save_category( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ) {
		$id       = TQH_Customers::tqh_optional_id( $payload, 'id' );
		$existing = 0 < $id ? $unit->tqh_get_record( 'vehicle_category', $id ) : null;
		if ( ! $actor->tqh_can( 'tqh_manage_vehicles' ) || ( 0 < $id && null === $existing ) || array_diff( array_keys( $payload ), array( 'id', 'revision', 'label', 'description', 'archived' ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_vehicle_category', TQH_Guarded_Messages::tqh_get( 'Choose a valid vehicle category action.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$label = array_key_exists( 'label', $payload ) ? TQH_Customers::tqh_text( $payload['label'], 200 ) : ( null === $existing ? '' : $existing['label'] );
		if ( '' === $label || ( array_key_exists( 'archived', $payload ) && ! is_bool( $payload['archived'] ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_vehicle_category_label', TQH_Guarded_Messages::tqh_get( 'Enter a category name and a valid archive choice.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$data = null === $existing ? array() : $existing['data'];
		if ( array_key_exists( 'description', $payload ) ) {
			$data['description'] = TQH_Customers::tqh_text( $payload['description'], 2000, true );
		}
		$record = array(
			'label' => $label,
			'data'  => $data,
		);
		if ( null !== $existing ) {
			$record['id'] = $id;
		} else {
			$record['status'] = 'active';
		}
		if ( array_key_exists( 'archived', $payload ) ) {
			$record['archived'] = $payload['archived'] ? 1 : 0;
			$record['status']   = $payload['archived'] ? 'archived' : 'active';
		}
		return $unit->tqh_save_record( 'vehicle_category', $record, TQH_Customers::tqh_revision( $payload, $existing ) );
	}

	/**
	 * Registers authenticated vehicle routes with actual object checks.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_register_routes() {
		register_rest_route(
			'torqueharbor/v1',
			'/vehicles/(?P<id>[1-9][0-9]*)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'tqh_rest_get' ),
				'permission_callback' => array( 'TQH_Customers', 'tqh_rest_permission' ),
			)
		);
		register_rest_route(
			'torqueharbor/v1',
			'/vehicles',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'tqh_rest_save' ),
				'permission_callback' => array( 'TQH_Customers', 'tqh_rest_permission' ),
			)
		);
		register_rest_route(
			'torqueharbor/v1',
			'/vehicle-readings',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'tqh_rest_reading' ),
				'permission_callback' => array( 'TQH_Customers', 'tqh_rest_permission' ),
			)
		);
	}

	/**
	 * Reads a vehicle only after checking its current customer ownership.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Positive route identifier.
	 * @return array|WP_Error Authorized vehicle or non-disclosing missing result.
	 */
	public static function tqh_rest_get( WP_REST_Request $request ) {
		$records = self::$tqh_plugin->tqh_records();
		$vehicle = $records->tqh_get_record( 'vehicle', (int) $request['id'] );
		if ( is_wp_error( $vehicle ) ) {
			return $vehicle;
		}
		$actor = TQH_Actor::tqh_current_user();
		if ( null === $vehicle ) {
			return new WP_Error( 'tqh_vehicle_missing', TQH_Guarded_Messages::tqh_get( 'The vehicle is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		if ( ! $actor->tqh_can( 'tqh_manage_vehicles' ) ) {
			$customer = 0 < $vehicle['customer_id'] ? $records->tqh_get_record( 'customer', $vehicle['customer_id'] ) : null;
			if ( is_wp_error( $customer ) ) {
				return $customer;
			}
			if ( null === $customer || $actor->tqh_user_id() !== $customer['owner_id'] || 'customer' !== $vehicle['data']['ownership'] ) {
				return new WP_Error( 'tqh_vehicle_missing', TQH_Guarded_Messages::tqh_get( 'The vehicle is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
			}
		}
		return self::tqh_projection( $vehicle, $actor );
	}

	/**
	 * Dispatches a vehicle save from a typed authenticated JSON request.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Authenticated request.
	 * @return array|WP_Error Saved vehicle or validation/permission failure.
	 */
	public static function tqh_rest_save( WP_REST_Request $request ) {
		return self::tqh_rest_command( $request, 'vehicles.save' );
	}

	/**
	 * Dispatches an attributed reading from an authenticated JSON request.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Authenticated request.
	 * @return array|WP_Error Saved reading or validation/permission failure.
	 */
	public static function tqh_rest_reading( WP_REST_Request $request ) {
		return self::tqh_rest_command( $request, 'vehicles.reading.add' );
	}

	/**
	 * Shares request validation without accepting a browser-supplied command.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Authenticated request.
	 * @param string          $command Fixed server-selected vehicle command.
	 * @return array|WP_Error Authorized result or safe failure.
	 */
	private static function tqh_rest_command( WP_REST_Request $request, $command ) {
		$payload = $request->get_json_params();
		$key     = $request->get_header( 'x-tqh-idempotency-key' );
		if ( ! is_array( $payload ) || ! is_string( $key ) || 1 !== preg_match( '/^[a-zA-Z0-9_-]{16,128}$/D', $key ) ) {
			return new WP_Error( 'tqh_vehicle_request', TQH_Guarded_Messages::tqh_get( 'Submit a valid vehicle form with its request identifier.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$actor  = TQH_Actor::tqh_current_user();
		$result = self::$tqh_plugin->tqh_commands()->tqh_execute( $command, $payload, $actor, $key );
		return is_wp_error( $result ) ? $result : self::tqh_projection( $result, $actor );
	}

	/**
	 * Keeps internal notes out of owner-facing responses.
	 *
	 * @since 1.0.0
	 * @param array     $record Vehicle or attributed reading.
	 * @param TQH_Actor $actor Current trusted identity.
	 * @return array Appropriate customer representation.
	 */
	private static function tqh_projection( array $record, TQH_Actor $actor ) {
		if ( ! $actor->tqh_can( 'tqh_manage_vehicles' ) ) {
			unset( $record['data']['notes'] );
		}
		return $record;
	}
}
