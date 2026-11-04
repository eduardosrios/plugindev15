<?php
/**
 * Exact persisted performed-service consumption for maintenance recurrence.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Advances applicable schedules only from reciprocal actual completed records.
 *
 * @since 1.0.0
 */
final class TQH_Maintenance_Completion {
	/**
	 * Allows actual work-order managers or the fixed internal reconciliation actor.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed command payload.
	 * @param TQH_Actor $actor Captured current authority.
	 * @return bool Whether exact performed-history inspection may proceed.
	 */
	public static function tqh_authorize( array $payload, TQH_Actor $actor ): bool {
		return is_array( $payload ) && ( $actor->tqh_can( 'tqh_manage_work_orders' ) || ( 'system' === $actor->tqh_kind() && 'maintenance_completion' === ( $actor->tqh_context()['purpose'] ?? null ) ) );
	}

	/**
	 * Provides a replay-safe command wrapper around the same-unit consumer.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param array            $payload Exact history_id and history_revision.
	 * @param TQH_Actor        $actor Actual completion authority.
	 * @return array Actual applied and ignored schedule receipts.
	 */
	public static function tqh_command( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Data::tqh_require( self::tqh_authorize( $payload, $actor ) );
		TQH_Maintenance_Values::tqh_shape( $payload, array( 'history_id', 'history_revision' ) );
		return self::tqh_apply( $unit, TQH_Maintenance_Values::tqh_integer( $payload['history_id'], 1 ), TQH_Maintenance_Values::tqh_integer( $payload['history_revision'], 1 ), $actor );
	}

	/**
	 * Validates reciprocal exact work-order history before any maintenance write.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Parent completion or reconciliation unit.
	 * @param int              $history_id Real persisted history identity.
	 * @param int              $history_revision Exact expected persisted revision.
	 * @param TQH_Actor        $actor Captured completion authority.
	 * @return array Applied, ignored and replayed receipts.
	 */
	public static function tqh_apply( TQH_Unit_Of_Work $unit, int $history_id, int $history_revision, TQH_Actor $actor ): array {
		$history = $unit->tqh_get_record( 'service_history', TQH_Maintenance_Values::tqh_integer( $history_id, 1 ) );
		TQH_Data::tqh_require( null !== $history && TQH_Maintenance_Values::tqh_integer( $history_revision, 1 ) === $history['revision'] && 'completed' === $history['status'] && 0 === $history['archived'] );
		$data = $history['data'];
		foreach ( array( 'service_id', 'service_revision', 'work_order_revision', 'odometer_reading_id', 'engine_hours_reading_id' ) as $key ) {
			TQH_Maintenance_Values::tqh_integer( $data[ $key ] ?? null, str_ends_with( $key, '_reading_id' ) ? 0 : 1 );
		}
		$completed = TQH_Maintenance_Values::tqh_instant( $data['completed_at'] ?? null );
		TQH_Data::tqh_require( $completed->format( 'Y-m-d H:i:s' ) <= gmdate( 'Y-m-d H:i:s' ) );
		$vehicle = TQH_Maintenance::tqh_vehicle( $unit, $history['vehicle_id'] );
		$work    = $unit->tqh_get_record( 'work_order', $history['parent_id'] );
		$service = $unit->tqh_get_record( 'service', $data['service_id'] );
		TQH_Data::tqh_require( null !== $work && null !== $service && 'completed' === $work['status'] && 0 === $work['archived'] && $work['revision'] === $data['work_order_revision'] && $work['vehicle_id'] === $vehicle['id'] && $work['customer_id'] === $vehicle['customer_id'] && $history['customer_id'] === $vehicle['customer_id'] && is_array( $work['data']['completed_services'] ?? null ) );
		TQH_Data::tqh_require( self::tqh_authorize( array(), $actor ) || ( class_exists( 'TQH_Work_Orders', false ) && method_exists( 'TQH_Work_Orders', 'tqh_can_reconcile_completion_in_unit' ) && TQH_Work_Orders::tqh_can_reconcile_completion_in_unit( $unit, $work, $actor ) ) );
		$expected = array(
			'history_id'              => $history['id'],
			'history_revision'        => $history['revision'],
			'service_id'              => $service['id'],
			'service_revision'        => $data['service_revision'],
			'completed_at'            => $data['completed_at'],
			'odometer_reading_id'     => $data['odometer_reading_id'],
			'engine_hours_reading_id' => $data['engine_hours_reading_id'],
		);
		$matches  = 0;
		foreach ( $work['data']['completed_services'] as $entry ) {
			if ( is_array( $entry ) && TQH_Data::tqh_json( $expected ) === TQH_Data::tqh_json( $entry ) ) {
				++$matches;
			}
		}
		TQH_Data::tqh_require( 1 === $matches );
		$readings = array();
		foreach ( array( 'odometer', 'engine_hours' ) as $kind ) {
			$id                = $data[ $kind . '_reading_id' ];
			$readings[ $kind ] = 0 < $id ? $unit->tqh_get_record( 'vehicle_reading', $id ) : null;
			TQH_Data::tqh_require( 0 === $id || ( null !== $readings[ $kind ] && TQH_Maintenance::tqh_valid_reading( $readings[ $kind ], $vehicle, $kind, $data['completed_at'] ) ) );
		}
		$result = array(
			'applied'  => array(),
			'ignored'  => array(),
			'replayed' => array(),
		);
		$offset = 0;
		do {
			$rows = $unit->tqh_find_records(
				'maintenance_schedule',
				array(
					'vehicle_id' => $vehicle['id'],
					'archived'   => 0,
					'status'     => 'active',
				),
				100,
				$offset
			);
			foreach ( $rows as $schedule ) {
				if ( $schedule['data']['service_id'] !== $service['id'] ) {
					continue;
				}
				$key      = hash( 'sha256', 'completed:' . $history['id'] . ':' . $schedule['id'] );
				$receipts = $unit->tqh_find_records(
					'maintenance_completion',
					array(
						'parent_id' => $schedule['id'],
						'code'      => $key,
					),
					1
				);
				if ( isset( $receipts[0] ) ) {
					$result['replayed'][] = $receipts[0];
					continue;
				}
				$last    = $schedule['data']['last_completed_at'];
				$ignored = null !== $last && $data['completed_at'] <= $last;
				$changes = $ignored ? array(
					'schedule'   => $schedule,
					'unresolved' => array(),
				) : self::tqh_advance( $unit, $schedule, $history, $readings );
				$receipt = $unit->tqh_save_record(
					'maintenance_completion',
					array(
						'parent_id'   => $schedule['id'],
						'vehicle_id'  => $vehicle['id'],
						'customer_id' => $vehicle['customer_id'],
						'code'        => $key,
						'status'      => $ignored ? 'ignored' : 'applied',
						'start_at'    => $data['completed_at'],
						'data'        => array(
							'history_id'               => $history['id'],
							'history_revision'         => $history['revision'],
							'work_order_id'            => $work['id'],
							'work_order_revision'      => $work['revision'],
							'service_id'               => $service['id'],
							'service_revision'         => $data['service_revision'],
							'schedule_revision_before' => $schedule['revision'],
							'schedule_revision_after'  => $changes['schedule']['revision'],
							'unresolved'               => $changes['unresolved'],
						),
					)
				);
				$result[ $ignored ? 'ignored' : 'applied' ][] = $receipt;
			}
			$count   = count( $rows );
			$offset += $count;
		} while ( 100 === $count );
		return $result;
	}

	/**
	 * Advances only actual applicable thresholds and retains missing-baseline reasons.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Parent completion unit.
	 * @param array            $schedule Matching actual schedule.
	 * @param array            $history Authenticated completed history.
	 * @param array            $readings Validated at-completion readings or explicit null.
	 * @return array Saved schedule and unresolved usage triggers.
	 */
	private static function tqh_advance( TQH_Unit_Of_Work $unit, array $schedule, array $history, array $readings ): array {
		$data       = $schedule['data'];
		$config     = $data['config'];
		$completed  = TQH_Maintenance_Values::tqh_instant( $history['data']['completed_at'] );
		$unresolved = array();
		if ( null !== $config['date_due_on'] ) {
			$config['date_due_on'] = 0 < $config['date_repeat_days'] ? $completed->setTimezone( new DateTimeZone( $config['timezone'] ) )->modify( '+' . $config['date_repeat_days'] . ' days' )->format( 'Y-m-d' ) : null;
		}
		if ( 0 < $config['elapsed_seconds'] ) {
			$config['baseline_at'] = $history['data']['completed_at'];
		}
		foreach ( array(
			'odometer' => 'odometer',
			'engine'   => 'engine_hours',
		) as $key => $kind ) {
			if ( null === $config[ $key . '_due_milli' ] ) {
				continue;
			}
			if ( null === $readings[ $kind ] ) {
				$unresolved[] = $key . '_completion_reading_missing';
				continue;
			}
			$interval = $config[ $key . '_interval_milli' ];
			if ( 0 < $interval ) {
				TQH_Data::tqh_require( $readings[ $kind ]['quantity'] <= 9000000000000 - $interval );
				$config[ $key . '_due_milli' ] = $readings[ $kind ]['quantity'] + $interval;
			} else {
				$config[ $key . '_due_milli' ] = null;
			}
		}
		if ( null === $config['date_due_on'] && 0 === $config['elapsed_seconds'] && null === $config['odometer_due_milli'] && null === $config['engine_due_milli'] ) {
			$config['enabled'] = false;
		}
		$data['config']            = TQH_Maintenance_Values::tqh_config( $config );
		$data['cycle']             = $history['id'];
		$data['last_completed_at'] = $history['data']['completed_at'];
		$data['unresolved']        = $unresolved;
		$saved                     = $unit->tqh_save_record(
			'maintenance_schedule',
			array(
				'id'          => $schedule['id'],
				'customer_id' => $history['customer_id'],
				'data'        => $data,
			),
			$schedule['revision']
		);
		TQH_Maintenance::tqh_supersede( $unit, $schedule, '', 'completed_service' );
		TQH_Maintenance::tqh_evaluate_in_unit( $unit, $saved, gmdate( 'Y-m-d H:i:s' ) );
		return array(
			'schedule'   => $saved,
			'unresolved' => $unresolved,
		);
	}
}
