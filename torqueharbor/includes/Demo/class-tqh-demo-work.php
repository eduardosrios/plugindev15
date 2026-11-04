<?php
/**
 * Genuine training work orders, approved scope and completion histories.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reuses actual requests, bookings, estimates, jobs and performed-service facts.
 *
 * @since 1.0.0
 */
final class TQH_Demo_Work {
	/**
	 * Executes the selected real workflow for one unchanged training source.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded unit.
	 * @param array            $example Actual training registry.
	 * @param array            $target Current unchanged training target.
	 * @param TQH_Actor        $actor Actual manager.
	 * @return array Actual diagnosed or completed work order.
	 */
	public static function tqh_run( TQH_Unit_Of_Work $unit, array $example, array $target, TQH_Actor $actor ): array {
		$metadata = $example['data']['metadata'];
		$type     = $target['type'];
		if ( 'pending' === $target['data']['approval'] ) {
			TQH_Booking_Lifecycle::tqh_decision(
				$unit,
				array(
					'type'     => $type,
					'id'       => $target['id'],
					'revision' => $target['revision'],
					'decision' => 'approved',
					'reason'   => 'Explicit training approval.',
				),
				$actor
			);
			$target = TQH_Portability_Values::tqh_record( $unit, $type, $target['id'] );
		}
		$job = TQH_Work_Orders::tqh_create(
			$unit,
			array(
				'source_type'     => $type,
				'source_id'       => $target['id'],
				'source_revision' => $target['revision'],
			),
			$actor
		);
		$job = TQH_Demo_Definitions::tqh_tag( $unit, $job, $metadata );
		$job = self::tqh_transition( $unit, $job, 'diagnosing', $actor );
		if ( 'request-1' === $example['code'] ) {
			return TQH_Work_Orders::tqh_progress(
				$unit,
				array(
					'id'             => $job['id'],
					'revision'       => $job['revision'],
					'diagnosis'      => 'Training: diagnostic assessment in progress; repair scope and occupied appointment are not yet promised.',
					'staff_notes'    => 'Demo only. No messages or external collection.',
					'lines'          => array(),
					'checklist'      => array(),
					'replaced_parts' => array(),
					'warranty_terms' => '',
				),
				$actor
			);
		}
		$booking = $target;
		if ( 'assessment_request' === $type ) {
			$booking = self::tqh_followup( $unit, $example, $target, $actor );
			$job     = TQH_Work_Orders::tqh_link_booking(
				$unit,
				array(
					'id'               => $job['id'],
					'revision'         => $job['revision'],
					'booking_id'       => $booking['id'],
					'booking_revision' => $booking['revision'],
				),
				$actor
			);
		}
		if ( 'pending' === $booking['data']['approval'] ) {
			TQH_Booking_Lifecycle::tqh_decision(
				$unit,
				array(
					'type'     => 'booking',
					'id'       => $booking['id'],
					'revision' => $booking['revision'],
					'decision' => 'approved',
					'reason'   => 'Explicit training follow-up approval.',
				),
				$actor
			);
			$booking = TQH_Portability_Values::tqh_record( $unit, 'booking', $booking['id'] );
		}
		$service = TQH_Portability_Values::tqh_record( $unit, 'service', $booking['data']['service_id'] );
		$lines   = array();
		if ( 'appointment-2' === $example['code'] ) {
			$lines[] = array(
				'id'                => 'demo_labor',
				'kind'              => 'labor',
				'label'             => 'Demo – inspection labor',
				'service_id'        => $service['id'],
				'service_revision'  => $service['revision'],
				'quantity_milli'    => 1000,
				'seconds'           => 3600,
				'charge_rate_minor' => 0,
				'cost_rate_minor'   => 0,
				'tax_mode'          => 'exclusive',
				'taxes'             => array(),
			);
		}
		$checklist = array(
			array(
				'id'       => 'demo_inspected',
				'label'    => 'Demo – training inspection recorded',
				'required' => true,
				'done'     => false,
			),
		);
		$job       = TQH_Work_Orders::tqh_plan(
			$unit,
			array(
				'id'                      => $job['id'],
				'revision'                => $job['revision'],
				'diagnosis'               => 'Training vehicle service with explicitly recorded scope.',
				'services'                => array(
					array(
						'id'       => $service['id'],
						'revision' => $service['revision'],
					),
				),
				'technician_resource_ids' => array(),
				'lines'                   => $lines,
				'checklist'               => $checklist,
			),
			$actor
		);
		if ( array() !== $lines ) {
			$issued = TQH_Estimates::tqh_issue(
				$unit,
				array(
					'id'                 => $job['id'],
					'revision'           => $job['revision'],
					'agreement_revision' => 1,
					'agreement_text'     => 'Demo – explicit zero-price training scope. No external charge.',
					'evidence_ids'       => array(),
				),
				$actor
			);
			TQH_Estimates::tqh_decide(
				$unit,
				array(
					'revision_id'        => $issued['revision']['id'],
					'revision'           => $issued['revision']['revision'],
					'decision'           => 'approved',
					'agreement_revision' => 1,
					'accepted'           => true,
					'note'               => 'Manager-approved demonstration scope.',
				),
				$actor
			);
			$job = TQH_Portability_Values::tqh_record( $unit, 'work_order', $job['id'] );
		}
		$job = self::tqh_transition( $unit, $job, 'authorized', $actor );
		TQH_Booking_Lifecycle::tqh_operate(
			$unit,
			array(
				'id'       => $booking['id'],
				'revision' => $booking['revision'],
				'reason'   => 'Explicit training start.',
			),
			$actor,
			'start'
		);
		$job                  = self::tqh_transition( $unit, $job, 'in_progress', $actor );
		$checklist[0]['done'] = true;
		$job                  = TQH_Work_Orders::tqh_progress(
			$unit,
			array(
				'id'             => $job['id'],
				'revision'       => $job['revision'],
				'diagnosis'      => $job['data']['diagnosis'],
				'staff_notes'    => 'Demonstration observations, not a claim of work on a real customer vehicle.',
				'lines'          => $lines,
				'checklist'      => $checklist,
				'replaced_parts' => array(),
				'warranty_terms' => 'Demo only; no real warranty issued.',
			),
			$actor
		);
		$job                  = self::tqh_transition( $unit, $job, 'quality_check', $actor );
		$job                  = self::tqh_transition( $unit, $job, 'ready', $actor );
		$completed            = TQH_Work_Orders::tqh_complete(
			$unit,
			array(
				'id'                      => $job['id'],
				'revision'                => $job['revision'],
				'performed_service_ids'   => array( $service['id'] ),
				'odometer_reading_id'     => 0,
				'engine_hours_reading_id' => 0,
				'report'                  => 'Demo – training service completed with explicit checklist and performed-service history. No physical real-customer work, payment or message is represented.',
			),
			$actor
		);
		$booking              = TQH_Portability_Values::tqh_record( $unit, 'booking', $booking['id'] );
		TQH_Booking_Lifecycle::tqh_operate(
			$unit,
			array(
				'id'       => $booking['id'],
				'revision' => $booking['revision'],
				'reason'   => 'Explicit training completion.',
			),
			$actor,
			'complete'
		);
		return $completed['job'];
	}

	/**
	 * Performs one normal audited job transition with its actual revision.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual current guard.
	 * @param array            $job Actual current job.
	 * @param string           $status Fixed real workflow state.
	 * @param TQH_Actor        $actor Current manager.
	 * @return array Actual transitioned job.
	 */
	private static function tqh_transition( TQH_Unit_Of_Work $unit, array $job, string $status, TQH_Actor $actor ): array {
		return TQH_Work_Orders::tqh_transition(
			$unit,
			array(
				'id'       => $job['id'],
				'revision' => $job['revision'],
				'status'   => $status,
				'reason'   => 'Explicit training workflow.',
			),
			$actor
		);
	}

	/**
	 * Schedules a real new follow-up, retaining the original assessment account.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual atomic demo unit.
	 * @param array            $example Actual request demonstration registry.
	 * @param array            $request Actual current approved unoccupied request.
	 * @param TQH_Actor        $actor Current manager.
	 * @return array Actual current linked new booking.
	 */
	private static function tqh_followup( TQH_Unit_Of_Work $unit, array $example, array $request, TQH_Actor $actor ): array {
		$links   = $example['data']['links'];
		$service = TQH_Demo_Definitions::tqh_service( $unit, $example['label'] . ' / follow-up', 'appointment', $request['currency'], $links['location'], $links['category'], $actor );
		$weekly  = array();
		for ( $weekday = 0; 7 > $weekday; ++$weekday ) {
			$weekly[] = array(
				'weekday'      => $weekday,
				'start_minute' => 0,
				'end_minute'   => 1440,
			); }
		$resource  = TQH_Resources::tqh_save(
			$unit,
			array(
				'label'             => $example['label'] . ' / follow-up bay',
				'role'              => 'bay',
				'physical_capacity' => 1,
				'location_id'       => $links['location'],
				'service_ids'       => array( $service['id'] ),
				'use_staff_default' => false,
				'schedule'          => array(
					'timezone' => 'UTC',
					'weekly'   => $weekly,
				),
			),
			$actor
		);
		$service   = TQH_Catalog_Definitions::tqh_save(
			$unit,
			array(
				'id'                    => $service['id'],
				'revision'              => $service['revision'],
				'resource_requirements' => array(
					array(
						'role'             => 'bay',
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
		$quote     = TQH_Quotes::tqh_create(
			$unit,
			array(
				'selection' => array(
					'service_id'  => $service['id'],
					'customer_id' => $request['customer_id'],
					'vehicle_id'  => $request['vehicle_id'],
					'location_id' => $links['location'],
					'start_at'    => gmdate( 'Y-m-d H:i:s', ( intdiv( time(), 60 ) + 1 ) * 60 ),
				),
			),
			$actor
		);
		$scheduled = TQH_Bookings::tqh_schedule_request(
			$unit,
			array(
				'request_id'     => $request['id'],
				'revision'       => $request['revision'],
				'quote_id'       => $quote['id'],
				'quote_revision' => $quote['revision'],
			),
			$actor
		);
		$booking   = TQH_Portability_Values::tqh_record( $unit, 'booking', $scheduled['booking']['id'] );
		return TQH_Demo_Definitions::tqh_tag( $unit, $booking, $example['data']['metadata'] );
	}
}
