<?php
/**
 * Guarded staff, physical resources and schedule definitions.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps physical resource changes compatible with existing reservation promises.
 *
 * @since 1.0.0
 */
final class TQH_Resources {
	/**
	 * Request-local fixed schemas prepared outside transactions.
	 *
	 * @var array
	 */
	private static $tqh_schemas = array();

	/**
	 * Prepares fixed request-local schemas outside guarded attempts.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_bootstrap(): void {
		self::tqh_fields();
		self::tqh_schedule_fields();
		TQH_Resource_Policy::tqh_fields();
	}

	/**
	 * Returns fixed resource fields, including actual related-record selectors.
	 *
	 * @since 1.0.0
	 * @return array Server-owned typed resource schema.
	 */
	public static function tqh_fields(): array {
		if ( ! isset( self::$tqh_schemas['resource'] ) ) {
			$fields = array(
				'label'             => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Resource name', 'torqueharbor' ), 200, false, true ),
				'role'              => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Resource role', 'torqueharbor' ), array( 'staff', 'bay', 'lift', 'station', 'rental_unit' ), 'staff' ),
				'physical_capacity' => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Physical capacity', 'torqueharbor' ), 1, 100000, 1 ),
				'location_id'       => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Base location', 'torqueharbor' ), 0, PHP_INT_MAX ),
				'staff_id'          => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Staff account', 'torqueharbor' ), 0, PHP_INT_MAX ),
				'vehicle_id'        => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Individual company rental vehicle', 'torqueharbor' ), 0, PHP_INT_MAX ),
				'service_ids'       => TQH_Catalog_Values::tqh_ids( TQH_Guarded_Messages::tqh_get( 'Eligible services; empty allows all active services', 'torqueharbor' ), 'service' ),
				'specialty_label'   => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Staff specialty label', 'torqueharbor' ), 200 ),
				'color'             => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Staff calendar color', 'torqueharbor' ), 7 ),
				'use_staff_default' => TQH_Catalog_Values::tqh_bool( TQH_Guarded_Messages::tqh_get( 'Copy the current staff schedule default for this new staff member', 'torqueharbor' ), true ),
				'schedule'          => array(
					'type'    => 'object',
					'label'   => TQH_Guarded_Messages::tqh_get( 'Own schedule', 'torqueharbor' ),
					'default' => array(),
					'fields'  => TQH_Resource_Policy::tqh_fields(),
				),
			);
			foreach ( array(
				'location_id' => 'location',
				'staff_id'    => 'wp_user',
				'vehicle_id'  => 'vehicle',
			) as $key => $type ) {
				$fields[ $key ]['record_type'] = $type;
			}
			self::$tqh_schemas['resource'] = $fields;
		}
		return self::$tqh_schemas['resource'];
	}

	/**
	 * Returns typed service/location restriction fields.
	 *
	 * @since 1.0.0
	 * @return array Schedule fields; actual subject selector belongs to its explicit form section.
	 */
	public static function tqh_schedule_fields(): array {
		if ( ! isset( self::$tqh_schemas['schedule'] ) ) {
			self::$tqh_schemas['schedule'] = array(
				'schedule' => array(
					'type'    => 'object',
					'label'   => TQH_Guarded_Messages::tqh_get( 'Additional schedule restrictions', 'torqueharbor' ),
					'default' => array(),
					'fields'  => TQH_Resource_Policy::tqh_fields(),
				),
			);
		}
		return self::$tqh_schemas['schedule'];
	}

	/**
	 * Registers fixed definition handlers; allocation/slot commands remain parent-owned.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Shared dispatcher.
	 */
	public static function tqh_register( TQH_Command_Bus $bus ) {
		$commands = array(
			'resources.save'               => 'tqh_save',
			'resources.archive'            => 'tqh_archive',
			'schedules.save'               => 'tqh_save_schedule',
			'schedules.archive'            => 'tqh_archive_schedule',
			'resources.staff_default.save' => 'tqh_save_default',
			'resources.downtime.save'      => 'tqh_save_downtime',
			'resources.downtime.archive'   => 'tqh_archive_downtime',
		);
		foreach ( $commands as $command => $handler ) {
			$bus->tqh_register( $command, array( __CLASS__, $handler ), array( __CLASS__, 'tqh_authorize' ) );
		}
	}

	/**
	 * Preflights real account existence outside guarded handlers.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed resource/schedule request.
	 * @param TQH_Actor $actor Trusted actual manager.
	 * @return true|WP_Error Initial authorization; guarded handlers recheck role-specific authority.
	 */
	public static function tqh_authorize( array $payload, TQH_Actor $actor ) {
		if ( ! $actor->tqh_can( 'tqh_manage_catalog' ) && ! $actor->tqh_can( 'tqh_manage_staff' ) ) {
			return new WP_Error( 'tqh_resource_forbidden', TQH_Guarded_Messages::tqh_get( 'You cannot manage resources or schedules.', 'torqueharbor' ) );
		}
		if ( isset( $payload['staff_id'] ) && ( ! is_int( $payload['staff_id'] ) || 0 > $payload['staff_id'] || ( 0 < $payload['staff_id'] && false === get_userdata( $payload['staff_id'] ) ) ) ) {
			return new WP_Error( 'tqh_resource_staff', TQH_Guarded_Messages::tqh_get( 'Select an existing staff account or leave the resource unlinked.', 'torqueharbor' ) );
		}
		return true;
	}

	/**
	 * Tests actual active resource eligibility without changing schedules or capacity.
	 *
	 * @since 1.0.0
	 * @param array  $definition Current resource record.
	 * @param int    $service_id Actual selected service identifier.
	 * @param int    $location_id Actual selected location identifier.
	 * @param string $role Actual required role.
	 * @return bool Whether role, service and base-location restrictions allow selection.
	 */
	public static function tqh_eligible( array $definition, int $service_id, int $location_id, string $role ): bool {
		if ( ! isset( $definition['archived'], $definition['status'], $definition['location_id'], $definition['data']['role'], $definition['data']['service_ids'] ) || ! is_array( $definition['data']['service_ids'] ) ) {
			return false;
		}
		return 0 === $definition['archived'] && 'active' === $definition['status'] && $role === $definition['data']['role'] && ( 0 === $definition['location_id'] || $location_id === $definition['location_id'] ) && ( array() === $definition['data']['service_ids'] || in_array( $service_id, $definition['data']['service_ids'], true ) );
	}

	/**
	 * Exposes the calendar representation of one validated resource/schedule record.
	 *
	 * @since 1.0.0
	 * @param array $record Current validated resource or schedule record.
	 * @return array Pure calendar policy, without capacity mutation.
	 */
	public static function tqh_schedule( array $record ): array {
		return TQH_Resource_Policy::tqh_calendar( $record['data']['schedule'] );
	}

	/**
	 * Reconstructs editable fields without trusting client provenance.
	 *
	 * @since 1.0.0
	 * @param array $record Current resource record.
	 * @return array Typed resource form values.
	 */
	public static function tqh_values( array $record ): array {
		return array_merge(
			$record['data'],
			array(
				'label'             => $record['label'],
				'physical_capacity' => $record['quantity'],
				'location_id'       => $record['location_id'],
				'staff_id'          => $record['staff_id'],
				'vehicle_id'        => $record['vehicle_id'],
				'use_staff_default' => false,
			)
		);
	}

	/**
	 * Rechecks actual role-specific management authority under the guard.
	 *
	 * @since 1.0.0
	 * @param TQH_Actor $actor Trusted actual actor.
	 * @param string    $role Existing or proposed resource role.
	 * @return void
	 */
	public static function tqh_require_manager( TQH_Actor $actor, string $role ): void {
		if ( ! $actor->tqh_can( 'staff' === $role ? 'tqh_manage_staff' : 'tqh_manage_catalog' ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_resource_forbidden', TQH_Guarded_Messages::tqh_get( 'You cannot change this resource or schedule.', 'torqueharbor' ), array( 'status' => 403 ) );
		}
	}

	/**
	 * Loads an exact existing record and validates its optimistic revision.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current reads.
	 * @param string           $type Fixed record type.
	 * @param array            $payload Typed id/revision fields.
	 * @return array|null Existing record, or null for creation.
	 */
	public static function tqh_existing( TQH_Unit_Of_Work $unit, string $type, array $payload ): ?array {
		$id     = TQH_Customers::tqh_optional_id( $payload, 'id' );
		$record = 0 < $id ? $unit->tqh_get_record( $type, $id ) : null;
		if ( 0 < $id && null === $record ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_resource_missing', TQH_Guarded_Messages::tqh_get( 'The selected resource or schedule is unavailable.', 'torqueharbor' ) );
		}
		TQH_Customers::tqh_revision( $payload, $record );
		return $record;
	}

	/**
	 * Resolves an actual current active relationship inside the guarded attempt.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current reads.
	 * @param string           $type Fixed related record type.
	 * @param int              $id Actual positive identifier.
	 * @return array Active related record.
	 */
	public static function tqh_active( TQH_Unit_Of_Work $unit, string $type, int $id ): array {
		$record = $unit->tqh_get_record( $type, $id );
		if ( null === $record || 0 !== $record['archived'] || 'active' !== $record['status'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_resource_link', TQH_Guarded_Messages::tqh_get( 'Select an active service, location, resource or company vehicle.', 'torqueharbor' ) );
		}
		return $record;
	}

	/**
	 * Saves a resource after current links and all existing promises are checked.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded writable unit.
	 * @param array            $payload Typed editable fields and optional id/revision.
	 * @param TQH_Actor        $actor Actual authorized manager.
	 * @return array Saved resource record.
	 */
	public static function tqh_save( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		$existing = self::tqh_existing( $unit, 'resource', $payload );
		$revision = TQH_Customers::tqh_revision( $payload, $existing );
		unset( $payload['id'], $payload['revision'] );
		$old = null === $existing ? array() : self::tqh_values( $existing );
		unset( $old['default_schedule_id'], $old['default_schedule_revision'] );
		$data = TQH_Catalog_Values::tqh_validate( $payload, self::tqh_fields(), $old );
		self::tqh_require_manager( $actor, $data['role'] );
		if ( null !== $existing ) {
			self::tqh_require_manager( $actor, $existing['data']['role'] );
			TQH_Data::tqh_require( 0 === $existing['archived'] );
		}
		TQH_Data::tqh_require( 'rental_unit' !== $data['role'] || 1 === $data['physical_capacity'] );
		TQH_Data::tqh_require( 'staff' === $data['role'] || ( 0 === $data['staff_id'] && '' === $data['specialty_label'] && '' === $data['color'] ) );
		TQH_Data::tqh_require( 'rental_unit' === $data['role'] ? 0 < $data['vehicle_id'] : 0 === $data['vehicle_id'] );
		TQH_Data::tqh_require( '' === $data['color'] || 1 === preg_match( '/^#[0-9a-fA-F]{6}$/D', $data['color'] ) );
		if ( 0 < $data['location_id'] ) {
			self::tqh_active( $unit, 'location', $data['location_id'] );
		}
		foreach ( $data['service_ids'] as $service_id ) {
			$service = self::tqh_active( $unit, 'service', $service_id );
			if ( 0 < $data['location_id'] && ! empty( $service['data']['location_ids'] ) && ! in_array( $data['location_id'], $service['data']['location_ids'], true ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_resource_location', TQH_Guarded_Messages::tqh_get( 'A selected service does not permit this base location.', 'torqueharbor' ) );
			}
		}
		if ( 0 < $data['staff_id'] ) {
			foreach ( $unit->tqh_find_records(
				'resource',
				array(
					'staff_id' => $data['staff_id'],
					'archived' => 0,
				),
				2
			) as $staff_alias ) {
				if ( null === $existing || $staff_alias['id'] !== $existing['id'] ) {
					TQH_Domain_Exception::tqh_raise( 'tqh_resource_staff_duplicate', TQH_Guarded_Messages::tqh_get( 'This staff account already has an active scheduling resource.', 'torqueharbor' ) );
				}
			}
		}
		if ( 0 < $data['vehicle_id'] ) {
			$vehicle = self::tqh_active( $unit, 'vehicle', $data['vehicle_id'] );
			TQH_Data::tqh_require( 0 === $vehicle['customer_id'] && 'company' === $vehicle['data']['ownership'] && true === $vehicle['data']['rentable'] );
			foreach ( $unit->tqh_find_records(
				'resource',
				array(
					'vehicle_id' => $data['vehicle_id'],
					'archived'   => 0,
				),
				500
			) as $alias ) {
				if ( null === $existing || $alias['id'] !== $existing['id'] ) {
					TQH_Domain_Exception::tqh_raise( 'tqh_resource_vehicle', TQH_Guarded_Messages::tqh_get( 'This company vehicle already has an active rental resource.', 'torqueharbor' ) );
				}
			}
		}
		$provenance = null === $existing ? array(
			'default_schedule_id'       => 0,
			'default_schedule_revision' => 0,
		) : array_intersect_key(
			$existing['data'],
			array(
				'default_schedule_id'       => true,
				'default_schedule_revision' => true,
			)
		);
		if ( 'staff' === $data['role'] && $data['use_staff_default'] ) {
			if ( null !== $existing ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_resource_default', TQH_Guarded_Messages::tqh_get( 'Existing staff keep their own schedules. Edit this schedule directly.', 'torqueharbor' ) );
			}
			$defaults = $unit->tqh_find_records( 'staff_schedule_default', array( 'archived' => 0 ), 2 );
			TQH_Data::tqh_require( 2 > count( $defaults ) );
			if ( array() === $defaults ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_resource_default_missing', TQH_Guarded_Messages::tqh_get( 'No new-staff schedule default is configured. Turn off copying and enter an own schedule, or save the default first.', 'torqueharbor' ) );
			}
			if ( array() !== $defaults ) {
				$data['schedule'] = $defaults[0]['data']['schedule'];
				$provenance       = array(
					'default_schedule_id'       => $defaults[0]['id'],
					'default_schedule_revision' => $defaults[0]['revision'],
				);
			}
		}
		$data['schedule'] = TQH_Resource_Policy::tqh_validate( $data['schedule'], $data['physical_capacity'] );
		$record           = array(
			'label'       => $data['label'],
			'code'        => $data['role'],
			'quantity'    => $data['physical_capacity'],
			'location_id' => $data['location_id'],
			'staff_id'    => $data['staff_id'],
			'vehicle_id'  => $data['vehicle_id'],
			'status'      => 'active',
			'archived'    => 0,
		);
		unset( $data['label'], $data['physical_capacity'], $data['location_id'], $data['staff_id'], $data['vehicle_id'], $data['use_staff_default'] );
		$record['data'] = array_merge( $data, $provenance );
		if ( null !== $existing ) {
			$record['id'] = $existing['id'];
			TQH_Resource_Promises::tqh_resource( $unit, $existing, $record, gmdate( 'Y-m-d H:i:s' ) );
		}
		return $unit->tqh_save_record( 'resource', $record, $revision );
	}

	/**
	 * Archives only a resource without current or future occupying reservations.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded writable unit.
	 * @param array            $payload Exact id/revision.
	 * @param TQH_Actor        $actor Actual manager.
	 * @return array Archived record, with history preserved.
	 */
	public static function tqh_archive( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		$record = self::tqh_existing( $unit, 'resource', $payload );
		TQH_Data::tqh_require( null !== $record && array() === array_diff( array_keys( $payload ), array( 'id', 'revision' ) ) );
		self::tqh_require_manager( $actor, $record['data']['role'] );
		if ( array() !== TQH_Resource_Promises::tqh_allocations( $unit, $record['id'], gmdate( 'Y-m-d H:i:s' ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_resource_promised', TQH_Guarded_Messages::tqh_get( 'Move or cancel current and future reservations before archiving this resource.', 'torqueharbor' ) );
		}
		return $unit->tqh_save_record(
			'resource',
			array(
				'id'       => $record['id'],
				'archived' => 1,
				'status'   => 'archived',
			),
			$record['revision']
		);
	}

	/**
	 * Saves a service/location restriction through the guarded schedule owner.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded unit.
	 * @param array            $payload Typed schedule fields.
	 * @param TQH_Actor        $actor Actual manager.
	 * @return array Saved schedule.
	 */
	public static function tqh_save_schedule( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		return TQH_Resource_Schedules::tqh_save( $unit, $payload, $actor );
	}

	/**
	 * Archives a service/location restriction without deleting its history.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded unit.
	 * @param array            $payload Exact id/revision.
	 * @param TQH_Actor        $actor Actual manager.
	 * @return array Archived schedule.
	 */
	public static function tqh_archive_schedule( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		return TQH_Resource_Schedules::tqh_archive( $unit, $payload, $actor, 'schedule' );
	}

	/**
	 * Updates the one-time copy source without changing any existing staff member.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded unit.
	 * @param array            $payload Schedule and optional id/revision.
	 * @param TQH_Actor        $actor Actual staff manager.
	 * @return array Saved default.
	 */
	public static function tqh_save_default( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		return TQH_Resource_Schedules::tqh_default( $unit, $payload, $actor );
	}

	/**
	 * Saves actual resource downtime without invalidating a reservation promise.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded unit.
	 * @param array            $payload Resource, UTC interval and optional id/revision.
	 * @param TQH_Actor        $actor Actual resource manager.
	 * @return array Saved downtime.
	 */
	public static function tqh_save_downtime( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		return TQH_Resource_Schedules::tqh_downtime( $unit, $payload, $actor );
	}

	/**
	 * Archives downtime, removing only that future restriction.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded unit.
	 * @param array            $payload Exact id/revision.
	 * @param TQH_Actor        $actor Actual resource manager.
	 * @return array Archived downtime.
	 */
	public static function tqh_archive_downtime( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		return TQH_Resource_Schedules::tqh_archive( $unit, $payload, $actor, 'resource_downtime' );
	}
}
