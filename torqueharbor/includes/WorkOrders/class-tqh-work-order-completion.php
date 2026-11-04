<?php
/**
 * Atomic performed-service history and immutable repair completion reports.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Produces the exact reciprocal completion facts consumed by maintenance.
 *
 * @since 1.0.0
 */
final class TQH_Work_Order_Completion {
	/**
	 * Validates an actual at-completion reading without substituting a later value.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded unit.
	 * @param array            $vehicle Actual current vehicle.
	 * @param mixed            $id Actual reading ID, or zero for missing.
	 * @param string           $kind Odometer or engine_hours.
	 * @param string           $completed_at Actual UTC completion.
	 * @return int Actual validated reference.
	 */
	public static function tqh_reading( TQH_Unit_Of_Work $unit, array $vehicle, $id, string $kind, string $completed_at ): int {
		TQH_Work_Order_Values::tqh_integer( $id );
		if ( 0 === $id ) {
			return 0;
		}
		$row       = $unit->tqh_get_record( 'vehicle_reading', $id );
		$unit_name = 'odometer' === $kind ? $vehicle['data']['odometer_unit'] : 'h';
		TQH_Data::tqh_require( null !== $row && 0 === $row['archived'] && 'recorded' === $row['status'] && $vehicle['id'] === $row['vehicle_id'] && $kind === $row['code'] && is_string( $row['start_at'] ) && $completed_at >= $row['start_at'] && ( $row['data']['unit'] ?? null ) === $unit_name && 1000 === ( $row['data']['scale'] ?? null ) && 0 <= $row['quantity'] );
		TQH_Data::tqh_date( $row['start_at'] );
		return $id;
	}

	/**
	 * Completes only explicitly performed services with actual authorized scope.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded unit.
	 * @param array            $payload Job/revision, performed IDs, readings and report.
	 * @param TQH_Actor        $actor Actual manager or assigned technician.
	 * @return array Actual job, report, histories and maintenance receipts.
	 */
	public static function tqh_complete( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Work_Order_Values::tqh_shape( $payload, array( 'id', 'revision', 'performed_service_ids', 'odometer_reading_id', 'engine_hours_reading_id', 'report' ) );
		$job = TQH_Work_Orders::tqh_update( $unit, $payload, $actor );
		TQH_Data::tqh_require( 'ready' === $job['status'] && is_array( $payload['performed_service_ids'] ) && array_is_list( $payload['performed_service_ids'] ) && 0 < count( $payload['performed_service_ids'] ) && 50 >= count( $payload['performed_service_ids'] ) );
		$authorization = TQH_Work_Orders::tqh_authorization( $unit, $job, true );
		TQH_Data::tqh_require( $authorization === $job['data']['authorized_estimate_revision_id'] );
		$actual = TQH_Work_Orders::tqh_identities( $unit, $job );
		$data   = $job['data'];
		TQH_Work_Order_Values::tqh_within( $data['planned']['lines'], $data['actual']['lines'] );
		foreach ( $data['checklist'] as $item ) {
			TQH_Data::tqh_require( ! $item['required'] || $item['done'] );
		}
		$report_text = TQH_Work_Order_Values::tqh_text( $payload['report'], 20000, true );
		$completed   = gmdate( 'Y-m-d H:i:s' );
		$odometer    = self::tqh_reading( $unit, $actual['vehicle'], $payload['odometer_reading_id'], 'odometer', $completed );
		$engine      = self::tqh_reading( $unit, $actual['vehicle'], $payload['engine_hours_reading_id'], 'engine_hours', $completed );
		$services    = array_column( $data['services'], null, 'id' );
		$histories   = array();
		$seen        = array();
		foreach ( $payload['performed_service_ids'] as $id ) {
			TQH_Work_Order_Values::tqh_integer( $id, 1 );
			TQH_Data::tqh_require( isset( $services[ $id ] ) && ! isset( $seen[ $id ] ) );
			$service = $unit->tqh_get_record( 'service', $id );
			TQH_Data::tqh_require( null !== $service );
			$seen[ $id ]                  = true;
			$history                      = $unit->tqh_save_record(
				'service_history',
				array(
					'parent_id'   => $job['id'],
					'customer_id' => $job['customer_id'],
					'vehicle_id'  => $job['vehicle_id'],
					'label'       => $services[ $id ]['label'],
					'status'      => 'completed',
					'start_at'    => $completed,
					'data'        => array(
						'service_id'              => $id,
						'service_revision'        => $services[ $id ]['revision'],
						'completed_at'            => $completed,
						'odometer_reading_id'     => $odometer,
						'engine_hours_reading_id' => $engine,
						'work_order_revision'     => $job['revision'] + 1,
					),
				)
			);
			$histories[]                  = $history;
			$data['completed_services'][] = array(
				'history_id'              => $history['id'],
				'history_revision'        => $history['revision'],
				'service_id'              => $id,
				'service_revision'        => $services[ $id ]['revision'],
				'completed_at'            => $completed,
				'odometer_reading_id'     => $odometer,
				'engine_hours_reading_id' => $engine,
			);
		}
		$evidence = $unit->tqh_find_records(
			'work_order_evidence',
			array(
				'parent_id' => $job['id'],
				'archived'  => 0,
				'status'    => 'active',
			),
			100
		);
		foreach ( $evidence as $row ) {
			$file = $unit->tqh_get_record( 'private_file', $row['data']['file_id'] );
			TQH_Data::tqh_require( null !== $file && 0 === $file['archived'] && 'active' === $file['status'] && $file['customer_id'] === $job['customer_id'] && $file['vehicle_id'] === $job['vehicle_id'] && $file['data']['sha256'] === $row['data']['sha256'] );
		}
		$report               = $unit->tqh_save_record(
			'work_order_report',
			array(
				'parent_id'    => $job['id'],
				'customer_id'  => $job['customer_id'],
				'vehicle_id'   => $job['vehicle_id'],
				'label'        => $job['label'],
				'status'       => 'completed',
				'start_at'     => $completed,
				'currency'     => $job['currency'],
				'amount_minor' => $data['actual']['pricing']['gross_minor'],
				'cost_minor'   => $data['actual']['cost_minor'],
				'data'         => array(
					'work_order_revision'           => $job['revision'] + 1,
					'completed_at'                  => $completed,
					'source_type'                   => $data['source_type'],
					'source_id'                     => $data['source_id'],
					'source_revision'               => $data['source_revision'],
					'customer_snapshot'             => TQH_Estimates::tqh_customer_snapshot( $actual['customer'] ),
					'vehicle_snapshot'              => array_intersect_key( $actual['vehicle']['data'], array_flip( array( 'plate', 'vin', 'make', 'model', 'year', 'color', 'odometer_unit' ) ) ),
					'report'                        => $report_text,
					'diagnosis'                     => $data['diagnosis'],
					'planned'                       => $data['planned'],
					'actual'                        => $data['actual'],
					'charge_variance_minor'         => $data['actual']['pricing']['gross_minor'] - $data['planned']['pricing']['gross_minor'],
					'cost_variance_minor'           => $data['actual']['cost_minor'] - $data['planned']['cost_minor'],
					'checklist'                     => $data['checklist'],
					'evidence_ids'                  => array_column( $evidence, 'id' ),
					'replaced_parts'                => $data['replaced_parts'],
					'warranty_terms'                => $data['warranty_terms'],
					'completed_services'            => $data['completed_services'],
					'approved_estimate_revision_id' => $authorization,
					'actor_digest'                  => $actor->tqh_identity(),
				),
			)
		);
		$data['report_id']    = $report['id'];
		$data['completed_at'] = $completed;
		$saved                = TQH_Work_Orders::tqh_save(
			$unit,
			$job,
			$data,
			'completed',
			'completed',
			$actor,
			array(
				'report_id'   => $report['id'],
				'history_ids' => array_column( $histories, 'id' ),
			)
		);
		$maintenance          = array();
		foreach ( $histories as $history ) {
			$maintenance[] = TQH_Maintenance::tqh_apply_completion_in_unit( $unit, $history['id'], $history['revision'], $actor );
		}
		return array(
			'job'         => $saved,
			'report'      => $report,
			'histories'   => $histories,
			'maintenance' => $maintenance,
		);
	}
}
