<?php
/**
 * Reviewed local iCalendar busy-time import through actual resource rules.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Preserves existing reservations and rechecks conflicts under the write guard.
 *
 * @since 1.0.0
 */
final class TQH_Calendar_Import {

	/**
	 * Saves a bounded owner-specific preview without changing availability.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded unit.
	 * @param array            $payload Exact resource binding and trusted parser result.
	 * @param TQH_Actor        $actor Actual resource-role manager.
	 * @return array Actual preview identity and current conflict rows.
	 */
	public static function tqh_preview( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Data::tqh_require( 'user' === $actor->tqh_kind() && TQH_Protocol_Policy::tqh_current( $unit )['data']['calendar_enabled'] );
		TQH_API_Values::tqh_shape( $payload, array( 'resource_id', 'resource_revision', 'parsed' ) );
		$resource = TQH_API_Values::tqh_record( $unit, 'resource', TQH_API_Values::tqh_integer( $payload['resource_id'], 1 ) );
		TQH_Resources::tqh_require_manager( $actor, $resource['data']['role'] );
		TQH_Data::tqh_require( 'active' === $resource['status'] && TQH_API_Values::tqh_integer( $payload['resource_revision'], 1 ) === $resource['revision'] && is_array( $payload['parsed'] ) );
		$parsed = $payload['parsed'];
		TQH_API_Values::tqh_shape( $parsed, array( 'source_digest', 'timezone', 'from', 'until', 'events' ) );
		TQH_Data::tqh_require( is_string( $parsed['source_digest'] ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $parsed['source_digest'] ) && is_string( $parsed['timezone'] ) && in_array( $parsed['timezone'], DateTimeZone::listIdentifiers( DateTimeZone::ALL_WITH_BC ), true ) && is_array( $parsed['events'] ) && array_is_list( $parsed['events'] ) && 1000 >= count( $parsed['events'] ) );
		$from  = new DateTimeImmutable( TQH_API_Values::tqh_instant( $parsed['from'] ), new DateTimeZone( 'UTC' ) );
		$until = new DateTimeImmutable( TQH_API_Values::tqh_instant( $parsed['until'] ), new DateTimeZone( 'UTC' ) );
		TQH_Data::tqh_require( $from < $until && 366 * 86400 >= $until->getTimestamp() - $from->getTimestamp() );
		foreach ( $parsed['events'] as $event ) {
			TQH_Data::tqh_require( is_array( $event ) );
			TQH_API_Values::tqh_shape( $event, array( 'uid_digest', 'start_at', 'end_at' ) );
			TQH_Data::tqh_require( is_string( $event['uid_digest'] ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $event['uid_digest'] ) && TQH_API_Values::tqh_instant( $event['start_at'] ) < TQH_API_Values::tqh_instant( $event['end_at'] ) && $event['start_at'] < $parsed['until'] && $event['end_at'] > $parsed['from'] );
		}
		$row = $unit->tqh_save_record(
			'calendar_import',
			array(
				'owner_id'  => $actor->tqh_user_id(),
				'parent_id' => $resource['id'],
				'label'     => TQH_Guarded_Messages::tqh_get( 'Calendar availability preview', 'torqueharbor' ),
				'status'    => 'preview',
				'end_at'    => gmdate( 'Y-m-d H:i:s', time() + 3600 ),
				'data'      => array(
					'resource_revision' => $resource['revision'],
					'parsed'            => $parsed,
				),
			)
		);
		return self::tqh_projection( $unit, $row );
	}

	/**
	 * Produces current conflicts for each exact parsed occurrence.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual consistent unit.
	 * @param array            $preview Actual authorized unexpired preview.
	 * @return array Review identity and typed occurrence conflict categories.
	 */
	public static function tqh_projection( TQH_Unit_Of_Work $unit, array $preview ): array {
		$events = array();
		foreach ( $preview['data']['parsed']['events'] as $index => $event ) {
			$event['index']     = $index;
			$event['conflicts'] = self::tqh_conflicts( $unit, $preview['parent_id'], $event );
			$events[]           = $event;
		}
		return array(
			'id'          => $preview['id'],
			'revision'    => $preview['revision'],
			'resource_id' => $preview['parent_id'],
			'expires_at'  => $preview['end_at'],
			'status'      => $preview['status'],
			'events'      => $events,
		);
	}

	/**
	 * Applies selected reviewed occurrences atomically without replacing promises.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded unit.
	 * @param array            $payload Exact preview id/revision and selected integer indices.
	 * @param TQH_Actor        $actor Actual current resource-role manager.
	 * @return array Actual applied downtime identities.
	 */
	public static function tqh_apply( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_API_Values::tqh_shape( $payload, array( 'id', 'revision', 'selected_indices' ) );
		$row      = TQH_API_Values::tqh_record( $unit, 'calendar_import', TQH_API_Values::tqh_integer( $payload['id'], 1 ) );
		$resource = TQH_API_Values::tqh_record( $unit, 'resource', $row['parent_id'] );
		TQH_Resources::tqh_require_manager( $actor, $resource['data']['role'] );
		TQH_Data::tqh_require( 'user' === $actor->tqh_kind() && $actor->tqh_user_id() === $row['owner_id'] && 'active' === $resource['status'] && 'preview' === $row['status'] && TQH_API_Values::tqh_integer( $payload['revision'], 1 ) === $row['revision'] && $row['end_at'] > gmdate( 'Y-m-d H:i:s' ) && $resource['revision'] === $row['data']['resource_revision'] && TQH_Protocol_Policy::tqh_current( $unit )['data']['calendar_enabled'] && is_array( $payload['selected_indices'] ) && array_is_list( $payload['selected_indices'] ) && 0 < count( $payload['selected_indices'] ) && count( array_unique( $payload['selected_indices'], SORT_REGULAR ) ) === count( $payload['selected_indices'] ) );
		$ids = array();
		foreach ( $payload['selected_indices'] as $index ) {
			TQH_API_Values::tqh_integer( $index, 0, count( $row['data']['parsed']['events'] ) - 1 );
			$event = $row['data']['parsed']['events'][ $index ];
			TQH_Data::tqh_require( array() === array_values( array_diff( self::tqh_conflicts( $unit, $resource['id'], $event ), array( 'existing_busy_time' ) ) ) );
			$busy = TQH_Resources::tqh_save_downtime(
				$unit,
				array(
					'resource_id' => $resource['id'],
					'label'       => TQH_Guarded_Messages::tqh_get( 'Imported calendar busy time', 'torqueharbor' ),
					'start_at'    => $event['start_at'],
					'end_at'      => $event['end_at'],
				),
				$actor
			);
			$unit->tqh_save_record(
				'calendar_import_item',
				array(
					'parent_id' => $resource['id'],
					'code'      => self::tqh_code( $resource['id'], $event ),
					'status'    => 'applied',
					'data'      => array(
						'downtime_id' => $busy['id'],
						'import_id'   => $row['id'],
					),
				)
			);
			$ids[] = $busy['id'];
		}
		$data                 = $row['data'];
		$data['downtime_ids'] = $ids;
		$row                  = $unit->tqh_save_record(
			'calendar_import',
			array(
				'id'     => $row['id'],
				'status' => 'applied',
				'data'   => $data,
			),
			$row['revision']
		);
		return array(
			'id'           => $row['id'],
			'revision'     => $row['revision'],
			'status'       => 'applied',
			'downtime_ids' => $ids,
		);
	}

	/**
	 * Checks actual current promises and already imported occurrence identities.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual current unit.
	 * @param int              $resource_id Actual resource.
	 * @param array            $event Exact parsed UTC occurrence.
	 * @return array Safe conflict categories, never private reservation details.
	 */
	private static function tqh_conflicts( TQH_Unit_Of_Work $unit, int $resource_id, array $event ): array {
		$conflicts = array();
		if ( array() !== $unit->tqh_find_records(
			'calendar_import_item',
			array(
				'code'     => self::tqh_code( $resource_id, $event ),
				'archived' => 0,
			),
			1
		) ) {
			$conflicts[] = 'already_imported';
		}
		foreach ( TQH_Resource_Promises::tqh_allocations( $unit, $resource_id, gmdate( 'Y-m-d H:i:s' ) ) as $allocation ) {
			if ( $event['start_at'] < $allocation['end_at'] && $allocation['start_at'] < $event['end_at'] ) {
				$conflicts[] = 'existing_reservation';
				break;
			}
		}
		foreach ( TQH_API_Values::tqh_rows(
			$unit,
			'resource_downtime',
			array(
				'parent_id' => $resource_id,
				'archived'  => 0,
				'status'    => 'active',
			)
		) as $busy ) {
			if ( $event['start_at'] < $busy['end_at'] && $busy['start_at'] < $event['end_at'] ) {
				$conflicts[] = 'existing_busy_time';
				break;
			}
		}
		return $conflicts;
	}

	/**
	 * Derives a deterministic occurrence identity without exposing original UID.
	 *
	 * @since 1.0.0
	 * @param int   $resource_id Actual resource.
	 * @param array $event Exact parsed UTC occurrence.
	 * @return string SHA256 import identity.
	 */
	private static function tqh_code( int $resource_id, array $event ): string {
		return hash( 'sha256', $resource_id . ':' . $event['uid_digest'] . ':' . $event['start_at'] . ':' . $event['end_at'] );
	}
}
