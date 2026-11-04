<?php
/**
 * Guarded service/location restrictions, staff defaults and resource downtime.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps definition changes separate from actual reservation allocation commands.
 *
 * @since 1.0.0
 */
final class TQH_Resource_Schedules {
	/**
	 * Request-local fixed schemas prepared outside guarded attempts.
	 *
	 * @var array
	 */
	private static $tqh_schemas = array();

	/**
	 * Returns native form fields for a fixed schedule section.
	 *
	 * @since 1.0.0
	 * @param string $section Fixed service, location, default or downtime section.
	 * @return array Typed fields and actual single-record selectors.
	 */
	public static function tqh_fields( string $section ): array {
		if ( isset( self::$tqh_schemas[ $section ] ) ) {
			return self::$tqh_schemas[ $section ];
		}
		if ( 'downtime' === $section ) {
			$fields                               = array(
				'label'       => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Downtime reason', 'torqueharbor' ), 200, false, true ),
				'resource_id' => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Resource', 'torqueharbor' ), 0, PHP_INT_MAX, 1 ),
				'start_at'    => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Start in UTC: YYYY-MM-DD HH:MM:SS', 'torqueharbor' ), 19, false, true ),
				'end_at'      => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'End in UTC: YYYY-MM-DD HH:MM:SS', 'torqueharbor' ), 19, false, true ),
			);
			$fields['resource_id']['record_type'] = 'resource';
		} else {
			TQH_Data::tqh_require( in_array( $section, array( 'service', 'location', 'default' ), true ) );
			$fields = TQH_Resources::tqh_schedule_fields();
			if ( 'default' !== $section ) {
				unset( $fields['schedule']['fields']['weekday_capacity'], $fields['schedule']['fields']['date_capacity'] );
				$fields                              = array_merge( array( 'subject_id' => TQH_Catalog_Values::tqh_int( 'service' === $section ? TQH_Guarded_Messages::tqh_get( 'Service', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Location', 'torqueharbor' ), 0, PHP_INT_MAX, 1 ) ), $fields );
				$fields['subject_id']['record_type'] = $section;
			}
		}
		self::$tqh_schemas[ $section ] = $fields;
		return $fields;
	}

	/**
	 * Saves one actual service/location restriction without expanding base hours.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded writable unit.
	 * @param array            $payload Subject type/id, schedule and optional id/revision.
	 * @param TQH_Actor        $actor Actual catalog manager.
	 * @return array Saved restriction.
	 */
	public static function tqh_save( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Resources::tqh_require_manager( $actor, 'bay' );
		$type = $payload['subject_type'] ?? '';
		TQH_Data::tqh_require( in_array( $type, array( 'service', 'location' ), true ) );
		$existing = TQH_Resources::tqh_existing( $unit, 'schedule', $payload );
		$revision = TQH_Customers::tqh_revision( $payload, $existing );
		unset( $payload['id'], $payload['revision'], $payload['subject_type'] );
		$old     = null === $existing ? array() : array(
			'subject_id' => $existing['parent_id'],
			'schedule'   => $existing['data']['schedule'],
		);
		$data    = TQH_Catalog_Values::tqh_validate( $payload, self::tqh_fields( $type ), $old );
		$subject = TQH_Resources::tqh_active( $unit, $type, $data['subject_id'] );
		foreach ( $unit->tqh_find_records(
			'schedule',
			array(
				'parent_id' => $subject['id'],
				'code'      => $type,
				'archived'  => 0,
			),
			2
		) as $duplicate ) {
			if ( null === $existing || $existing['id'] !== $duplicate['id'] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_schedule_duplicate', TQH_Guarded_Messages::tqh_get( 'Edit the existing additional schedule for this service or location.', 'torqueharbor' ) );
			}
		}
		$policy = TQH_Resource_Policy::tqh_validate( $data['schedule'], 0 );
		TQH_Resource_Promises::tqh_subject( $unit, $type, $subject, $policy, gmdate( 'Y-m-d H:i:s' ) );
		$record = array(
			'parent_id' => $subject['id'],
			'code'      => $type,
			'label'     => $subject['label'],
			'status'    => 'active',
			'archived'  => 0,
			'data'      => array(
				'subject_type' => $type,
				'schedule'     => $policy,
			),
		);
		if ( null !== $existing ) {
			$record['id'] = $existing['id'];
		}
		return $unit->tqh_save_record( 'schedule', $record, $revision );
	}

	/**
	 * Saves the one-time staff copy source; existing staff are never rewritten.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded writable unit.
	 * @param array            $payload Typed schedule and optional id/revision.
	 * @param TQH_Actor        $actor Actual staff manager.
	 * @return array Saved default record.
	 */
	public static function tqh_default( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Resources::tqh_require_manager( $actor, 'staff' );
		$existing = TQH_Resources::tqh_existing( $unit, 'staff_schedule_default', $payload );
		$revision = TQH_Customers::tqh_revision( $payload, $existing );
		foreach ( $unit->tqh_find_records( 'staff_schedule_default', array( 'archived' => 0 ), 2 ) as $current ) {
			if ( null === $existing || $existing['id'] !== $current['id'] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_schedule_duplicate', TQH_Guarded_Messages::tqh_get( 'Reload and edit the current new-staff schedule default.', 'torqueharbor' ) );
			}
		}
		unset( $payload['id'], $payload['revision'] );
		$data             = TQH_Catalog_Values::tqh_validate( $payload, self::tqh_fields( 'default' ), null === $existing ? array() : $existing['data'] );
		$data['schedule'] = TQH_Resource_Policy::tqh_validate( $data['schedule'], 100000 );
		$record           = array(
			'code'     => 'new_staff',
			'label'    => TQH_Guarded_Messages::tqh_get( 'New staff schedule default', 'torqueharbor' ),
			'status'   => 'active',
			'archived' => 0,
			'data'     => $data,
		);
		if ( null !== $existing ) {
			$record['id'] = $existing['id'];
		}
		return $unit->tqh_save_record( 'staff_schedule_default', $record, $revision );
	}

	/**
	 * Rejects downtime intersecting an actual occupying reservation interval.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded writable unit.
	 * @param array            $payload Typed UTC downtime and optional id/revision.
	 * @param TQH_Actor        $actor Actual resource-role manager.
	 * @return array Saved downtime record.
	 */
	public static function tqh_downtime( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		$existing = TQH_Resources::tqh_existing( $unit, 'resource_downtime', $payload );
		$revision = TQH_Customers::tqh_revision( $payload, $existing );
		$old      = null === $existing ? array() : array(
			'label'       => $existing['label'],
			'resource_id' => $existing['parent_id'],
			'start_at'    => $existing['start_at'],
			'end_at'      => $existing['end_at'],
		);
		unset( $payload['id'], $payload['revision'] );
		$data       = TQH_Catalog_Values::tqh_validate( $payload, self::tqh_fields( 'downtime' ), $old );
		$definition = TQH_Resources::tqh_active( $unit, 'resource', $data['resource_id'] );
		TQH_Resources::tqh_require_manager( $actor, $definition['data']['role'] );
		if ( null !== $existing && $existing['parent_id'] !== $definition['id'] ) {
			$previous = $unit->tqh_get_record( 'resource', $existing['parent_id'] );
			TQH_Data::tqh_require( null !== $previous );
			TQH_Resources::tqh_require_manager( $actor, $previous['data']['role'] );
		}
		$start = TQH_Resource_Promises::tqh_time( $data['start_at'] );
		$end   = TQH_Resource_Promises::tqh_time( $data['end_at'] );
		TQH_Data::tqh_require( $start < $end );
		$now = gmdate( 'Y-m-d H:i:s' );
		foreach ( TQH_Resource_Promises::tqh_allocations( $unit, $definition['id'], $now ) as $allocation ) {
			if ( $data['start_at'] < $allocation['end_at'] && $allocation['start_at'] < $data['end_at'] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_resource_promised', TQH_Guarded_Messages::tqh_get( 'This downtime overlaps an existing reservation. Move or cancel that reservation first.', 'torqueharbor' ) );
			}
		}
		$record = array(
			'parent_id' => $definition['id'],
			'label'     => $data['label'],
			'start_at'  => $data['start_at'],
			'end_at'    => $data['end_at'],
			'status'    => 'active',
			'archived'  => 0,
			'data'      => array(),
		);
		if ( null !== $existing ) {
			$record['id'] = $existing['id'];
		}
		return $unit->tqh_save_record( 'resource_downtime', $record, $revision );
	}

	/**
	 * Removes an additional restriction while retaining its history and revision.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded writable unit.
	 * @param array            $payload Exact id/revision fields.
	 * @param TQH_Actor        $actor Actual role-specific manager.
	 * @param string           $type Fixed schedule or resource_downtime type.
	 * @return array Archived restriction.
	 */
	public static function tqh_archive( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor, string $type ): array {
		TQH_Data::tqh_require( in_array( $type, array( 'schedule', 'resource_downtime' ), true ) && array() === array_diff( array_keys( $payload ), array( 'id', 'revision' ) ) );
		$record = TQH_Resources::tqh_existing( $unit, $type, $payload );
		TQH_Data::tqh_require( null !== $record );
		$role = 'bay';
		if ( 'resource_downtime' === $type ) {
			$definition = $unit->tqh_get_record( 'resource', $record['parent_id'] );
			TQH_Data::tqh_require( null !== $definition );
			$role = $definition['data']['role'];
		}
		TQH_Resources::tqh_require_manager( $actor, $role );
		return $unit->tqh_save_record(
			$type,
			array(
				'id'       => $record['id'],
				'status'   => 'archived',
				'archived' => 1,
			),
			$record['revision']
		);
	}

	/**
	 * Intersects additional location hours with the actual location base hours.
	 *
	 * @since 1.0.0
	 * @param array $location Current location record.
	 * @param array $schedule Current additional schedule record.
	 * @param int   $start Inclusive UTC timestamp.
	 * @param int   $end Exclusive UTC timestamp.
	 * @return array Effective UTC windows; extra dates can never expand base hours.
	 */
	public static function tqh_location_windows( array $location, array $schedule, int $start, int $end ): array {
		TQH_Data::tqh_require( 'location' === $schedule['data']['subject_type'] && $location['id'] === $schedule['parent_id'] );
		return TQH_Availability_Calendar::tqh_intersect( TQH_Resource_Policy::tqh_range( TQH_Resource_Promises::tqh_location_policy( $location ), $start, $end ), TQH_Resource_Policy::tqh_range( $schedule['data']['schedule'], $start, $end ) );
	}
}
