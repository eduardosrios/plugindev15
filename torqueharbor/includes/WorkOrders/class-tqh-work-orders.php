<?php
/**
 * Actual job provenance, scoped technician access and guarded repair operations.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Owns work orders while preserving separate booking occupancy and finance.
 *
 * @since 1.0.0
 */
final class TQH_Work_Orders {
	/**
	 * Registers fixed domain operations.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Actual guarded command bus.
	 */
	public static function tqh_register( TQH_Command_Bus $bus ): void {
		foreach ( array( 'create', 'link_booking', 'plan.save', 'progress.save', 'transition', 'evidence.attach', 'complete' ) as $command ) {
			$handlers = array(
				'create'          => 'tqh_create',
				'link_booking'    => 'tqh_link_booking',
				'plan.save'       => 'tqh_plan',
				'progress.save'   => 'tqh_progress',
				'transition'      => 'tqh_transition',
				'evidence.attach' => 'tqh_evidence',
				'complete'        => 'tqh_complete',
			);
			$bus->tqh_register( 'workorders.' . $command, array( __CLASS__, $handlers[ $command ] ), array( __CLASS__, in_array( $command, array( 'progress.save', 'transition', 'evidence.attach', 'complete' ), true ) ? 'tqh_authorize_staff' : 'tqh_authorize_manager' ) );
		}
	}

	/**
	 * Allows actual work-order managers through the outer boundary.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed operation.
	 * @param TQH_Actor $actor Captured identity.
	 * @return bool Manager capability.
	 */
	public static function tqh_authorize_manager( array $payload, TQH_Actor $actor ): bool {
		return is_array( $payload ) && $actor->tqh_can( 'tqh_manage_work_orders' );
	}

	/**
	 * Allows possible technicians, whose actual assignment is checked in-unit.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed operation.
	 * @param TQH_Actor $actor Captured identity.
	 * @return bool Whether scoped inspection may proceed.
	 */
	public static function tqh_authorize_staff( array $payload, TQH_Actor $actor ): bool {
		return self::tqh_authorize_manager( $payload, $actor ) || ( 0 < $actor->tqh_user_id() && $actor->tqh_can( 'tqh_view_own' ) );
	}

	/**
	 * Resolves the actual active current customer and vehicle, including transfers.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param array            $record Actual scoped record.
	 * @return array Actual current customer and vehicle.
	 */
	public static function tqh_identities( TQH_Unit_Of_Work $unit, array $record ): array {
		$customer = $unit->tqh_get_record( 'customer', $record['customer_id'] );
		$vehicle  = $unit->tqh_get_record( 'vehicle', $record['vehicle_id'] );
		TQH_Data::tqh_require( null !== $customer && null !== $vehicle && 'active' === $customer['status'] && 'active' === $vehicle['status'] && 0 === $customer['archived'] && 0 === $vehicle['archived'] && $vehicle['customer_id'] === $customer['id'] );
		return array(
			'customer' => $customer,
			'vehicle'  => $vehicle,
		);
	}

	/**
	 * Checks an actual current assigned staff resource rather than a copied user ID.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param array            $job Actual current job.
	 * @param TQH_Actor        $actor Captured identity.
	 * @return bool Actual active assignment.
	 */
	public static function tqh_assigned( TQH_Unit_Of_Work $unit, array $job, TQH_Actor $actor ): bool {
		if ( 0 >= $actor->tqh_user_id() || ! $actor->tqh_can( 'tqh_view_own' ) ) {
			return false;
		}
		foreach ( $job['data']['technician_resource_ids'] as $id ) {
			$resource = $unit->tqh_get_record( 'resource', $id );
			if ( null !== $resource && 0 === $resource['archived'] && 'active' === $resource['status'] && 'staff' === $resource['code'] && 'staff' === ( $resource['data']['role'] ?? null ) && $actor->tqh_user_id() === $resource['staff_id'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Resolves an actual job with current owner or assignment authorization.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param int              $id Job ID.
	 * @param TQH_Actor        $actor Captured identity.
	 * @param bool             $staff Whether owner-only access is insufficient.
	 * @return array Authorized current job.
	 */
	public static function tqh_access( TQH_Unit_Of_Work $unit, int $id, TQH_Actor $actor, bool $staff = false ): array {
		$job = $unit->tqh_get_record( 'work_order', TQH_Work_Order_Values::tqh_integer( $id, 1 ) );
		TQH_Data::tqh_require( null !== $job && 0 === $job['archived'] );
		$actual  = self::tqh_identities( $unit, $job );
		$manager = $actor->tqh_can( 'tqh_manage_work_orders' );
		$owns    = ! $staff && $actor->tqh_can( 'tqh_view_own' ) && TQH_Catalog::tqh_owns_customer( $actual['customer'], $actor );
		TQH_Data::tqh_require( $manager || $owns || self::tqh_assigned( $unit, $job, $actor ) );
		return $job;
	}

	/**
	 * Reads an exact mutable job and rejects terminal edits.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded unit.
	 * @param array            $payload ID and revision.
	 * @param TQH_Actor        $actor Captured identity.
	 * @return array Mutable authorized job.
	 */
	public static function tqh_update( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		$job = self::tqh_access( $unit, TQH_Work_Order_Values::tqh_integer( $payload['id'], 1 ), $actor, true );
		TQH_Data::tqh_require( TQH_Work_Order_Values::tqh_integer( $payload['revision'], 1 ) === $job['revision'] && ! in_array( $job['status'], array( 'completed', 'canceled' ), true ) );
		return $job;
	}

	/**
	 * Creates one job from an actual non-rental appointment or diagnostic request.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded unit.
	 * @param array            $payload Exact source type, identity and revision.
	 * @param TQH_Actor        $actor Captured manager.
	 * @return array Actual created job.
	 */
	public static function tqh_create( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Work_Order_Values::tqh_shape( $payload, array( 'source_type', 'source_id', 'source_revision' ) );
		TQH_Data::tqh_require( self::tqh_authorize_manager( $payload, $actor ) && in_array( $payload['source_type'], array( 'booking', 'assessment_request' ), true ) );
		$source = $unit->tqh_get_record( $payload['source_type'], TQH_Work_Order_Values::tqh_integer( $payload['source_id'], 1 ) );
		TQH_Data::tqh_require( null !== $source && 0 === $source['archived'] && TQH_Work_Order_Values::tqh_integer( $payload['source_revision'], 1 ) === $source['revision'] && ! in_array( $source['status'], array( 'canceled', 'no_show' ), true ) && in_array( $source['data']['mode'], array( 'appointment', 'session', 'request' ), true ) );
		$actual = self::tqh_identities( $unit, $source );
		TQH_Data::tqh_require(
			! $unit->tqh_find_records(
				'work_order',
				array(
					'parent_id' => $source['id'],
					'code'      => $payload['source_type'],
				),
				1
			)
		);
		if ( 'booking' === $payload['source_type'] && 0 < ( $source['data']['assessment_request_id'] ?? 0 ) ) {
			TQH_Data::tqh_require(
				! $unit->tqh_find_records(
					'work_order',
					array(
						'parent_id' => $source['data']['assessment_request_id'],
						'code'      => 'assessment_request',
					),
					1
				)
			);
		}
		$service = $unit->tqh_get_record( 'service', $source['data']['service_id'] );
		TQH_Data::tqh_require( null !== $service && 'rental' !== $service['data']['mode'] );
		$data                = array(
			'source_type'                     => $payload['source_type'],
			'source_id'                       => $source['id'],
			'financial_account_id'            => $source['data']['financial_account_id'],
			'approved_estimate_revision_id'   => 0,
			'source_revision'                 => $source['revision'],
			'source_snapshot'                 => $source,
			'booking_id'                      => 'booking' === $payload['source_type'] ? $source['id'] : 0,
			'assessment_request_id'           => 'assessment_request' === $payload['source_type'] ? $source['id'] : ( $source['data']['assessment_request_id'] ?? 0 ),
			'account_id'                      => $source['data']['financial_account_id'],
			'services'                        => array(
				array(
					'id'       => $service['id'],
					'revision' => $source['data']['service_revision'],
					'label'    => $source['label'],
				),
			),
			'technician_resource_ids'         => array(),
			'diagnosis'                       => '',
			'staff_notes'                     => '',
			'planned'                         => TQH_Work_Order_Values::tqh_lines( array() ),
			'actual'                          => TQH_Work_Order_Values::tqh_lines( array() ),
			'checklist'                       => array(),
			'replaced_parts'                  => array(),
			'warranty_terms'                  => '',
			'estimate_id'                     => 0,
			'authorized_estimate_revision_id' => 0,
			'completed_services'              => array(),
		);
		$data['plan_digest'] = TQH_Work_Order_Values::tqh_digest( $data );
		$job                 = $unit->tqh_save_record(
			'work_order',
			array(
				'parent_id'   => $source['id'],
				'code'        => $payload['source_type'],
				'customer_id' => $source['customer_id'],
				'vehicle_id'  => $source['vehicle_id'],
				'location_id' => $source['location_id'],
				'label'       => $source['label'],
				'currency'    => $source['currency'],
				'status'      => 'intake',
				'data'        => $data,
			)
		);
		self::tqh_event(
			$unit,
			$job,
			'created',
			$actor,
			array(
				'source_type'       => $payload['source_type'],
				'source_id'         => $source['id'],
				'customer_revision' => $actual['customer']['revision'],
			)
		);
		return $job;
	}

	/**
	 * Links only the actual reciprocal scheduled booking of a diagnostic request.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded unit.
	 * @param array            $payload Job/revision and actual booking/revision.
	 * @param TQH_Actor        $actor Captured manager.
	 * @return array Updated actual job.
	 */
	public static function tqh_link_booking( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Work_Order_Values::tqh_shape( $payload, array( 'id', 'revision', 'booking_id', 'booking_revision' ) );
		TQH_Data::tqh_require( self::tqh_authorize_manager( $payload, $actor ) );
		$job     = self::tqh_update( $unit, $payload, $actor );
		$request = $unit->tqh_get_record( 'assessment_request', $job['data']['assessment_request_id'] );
		$booking = $unit->tqh_get_record( 'booking', TQH_Work_Order_Values::tqh_integer( $payload['booking_id'], 1 ) );
		TQH_Data::tqh_require( 0 === $job['data']['booking_id'] && null !== $request && null !== $booking && TQH_Work_Order_Values::tqh_integer( $payload['booking_revision'], 1 ) === $booking['revision'] && 0 === $booking['archived'] && 'scheduled' === $request['status'] && ( $request['data']['booking_id'] ?? 0 ) === $booking['id'] && $booking['data']['assessment_request_id'] === $request['id'] && $booking['customer_id'] === $job['customer_id'] && $booking['vehicle_id'] === $job['vehicle_id'] );
		$data               = $job['data'];
		$data['booking_id'] = $booking['id'];
		return self::tqh_save(
			$unit,
			$job,
			$data,
			$job['status'],
			'booking_linked',
			$actor,
			array(
				'booking_id'       => $booking['id'],
				'booking_revision' => $booking['revision'],
			)
		);
	}

	/**
	 * Saves manager-defined material scope and validates actual technician resources.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded unit.
	 * @param array            $payload Exact editable plan.
	 * @param TQH_Actor        $actor Captured manager.
	 * @return array Updated job with invalidated material authorization when changed.
	 */
	public static function tqh_plan( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Work_Order_Values::tqh_shape( $payload, array( 'id', 'revision', 'diagnosis', 'services', 'technician_resource_ids', 'lines', 'checklist' ) );
		TQH_Data::tqh_require( self::tqh_authorize_manager( $payload, $actor ) && is_array( $payload['services'] ) && array_is_list( $payload['services'] ) && 0 < count( $payload['services'] ) && 50 >= count( $payload['services'] ) && is_array( $payload['technician_resource_ids'] ) && array_is_list( $payload['technician_resource_ids'] ) && 30 >= count( $payload['technician_resource_ids'] ) && is_array( $payload['lines'] ) && is_array( $payload['checklist'] ) );
		$job      = self::tqh_update( $unit, $payload, $actor );
		$services = array();
		$ids      = array();
		foreach ( $payload['services'] as $item ) {
			TQH_Data::tqh_require( is_array( $item ) );
			TQH_Work_Order_Values::tqh_shape( $item, array( 'id', 'revision' ) );
			$service = $unit->tqh_get_record( 'service', TQH_Work_Order_Values::tqh_integer( $item['id'], 1 ) );
			TQH_Data::tqh_require( null !== $service && 0 === $service['archived'] && 'active' === $service['status'] && 'rental' !== $service['data']['mode'] && TQH_Work_Order_Values::tqh_integer( $item['revision'], 1 ) === $service['revision'] && ! isset( $ids[ $service['id'] ] ) );
			$ids[ $service['id'] ] = $service['revision'];
			$services[]            = array(
				'id'       => $service['id'],
				'revision' => $service['revision'],
				'label'    => $service['label'],
			);
		}
		$techs = array();
		foreach ( $payload['technician_resource_ids'] as $id ) {
			$resource = $unit->tqh_get_record( 'resource', TQH_Work_Order_Values::tqh_integer( $id, 1 ) );
			TQH_Data::tqh_require( null !== $resource && 'staff' === $resource['code'] && 0 < $resource['staff_id'] && ! in_array( $id, $techs, true ) );
			foreach ( $services as $service ) {
				TQH_Data::tqh_require( TQH_Resources::tqh_eligible( $resource, $service['id'], $job['location_id'], 'staff' ) );
			}
			$techs[] = $id;
		}
		$data                            = $job['data'];
		$data['services']                = $services;
		$data['technician_resource_ids'] = $techs;
		$data['diagnosis']               = TQH_Work_Order_Values::tqh_text( $payload['diagnosis'], 10000 );
		$data['planned']                 = TQH_Work_Order_Values::tqh_lines( $payload['lines'] );
		foreach ( $data['planned']['lines'] as $line ) {
			TQH_Data::tqh_require( ( $ids[ $line['service_id'] ] ?? 0 ) === $line['service_revision'] );
		}
		$data['checklist']   = TQH_Work_Order_Values::tqh_checklist( $payload['checklist'] );
		$data['plan_digest'] = TQH_Work_Order_Values::tqh_digest( $data );
		$status              = $job['status'];
		if ( $data['plan_digest'] !== $job['data']['plan_digest'] ) {
			$data['authorized_estimate_revision_id'] = 0;
			$data['approved_estimate_revision_id']   = 0;
			if ( ! in_array( $status, array( 'intake', 'diagnosing' ), true ) ) {
				$status = 'awaiting_approval';
			}
		}
		return self::tqh_save( $unit, $job, $data, $status, 'plan_saved', $actor, array( 'plan_digest' => $data['plan_digest'] ) );
	}

	/**
	 * Saves actual work, required checklist flags, parts and explicit warranty terms.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded unit.
	 * @param array            $payload Exact progress inputs.
	 * @param TQH_Actor        $actor Actual manager or assigned technician.
	 * @return array Updated job.
	 */
	public static function tqh_progress( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Work_Order_Values::tqh_shape( $payload, array( 'id', 'revision', 'diagnosis', 'staff_notes', 'lines', 'checklist', 'replaced_parts', 'warranty_terms' ) );
		TQH_Data::tqh_require( is_array( $payload['lines'] ) && is_array( $payload['checklist'] ) && is_array( $payload['replaced_parts'] ) && array_is_list( $payload['replaced_parts'] ) && 100 >= count( $payload['replaced_parts'] ) );
		$job                 = self::tqh_update( $unit, $payload, $actor );
		$data                = $job['data'];
		$data['diagnosis']   = TQH_Work_Order_Values::tqh_text( $payload['diagnosis'], 10000 );
		$data['staff_notes'] = TQH_Work_Order_Values::tqh_text( $payload['staff_notes'], 10000 );
		$data['actual']      = TQH_Work_Order_Values::tqh_lines( $payload['lines'] );
		if ( array() !== $data['actual']['lines'] ) {
			TQH_Data::tqh_require( in_array( $job['status'], array( 'in_progress', 'waiting_parts', 'quality_check', 'ready' ), true ) && self::tqh_authorization( $unit, $job ) === $data['authorized_estimate_revision_id'] );
		}
		TQH_Work_Order_Values::tqh_within( $data['planned']['lines'], $data['actual']['lines'] );
		$checklist = TQH_Work_Order_Values::tqh_checklist( $payload['checklist'] );
		TQH_Data::tqh_require( count( $checklist ) === count( $data['checklist'] ) );
		foreach ( $checklist as $index => $item ) {
			$old = $data['checklist'][ $index ];
			TQH_Data::tqh_require( $old['id'] === $item['id'] && $old['label'] === $item['label'] && $old['required'] === $item['required'] );
		}
		$data['checklist']      = $checklist;
		$data['replaced_parts'] = array();
		$actual_parts           = array_column(
			array_filter(
				$data['actual']['lines'],
				static function ( array $line ): bool {
					return 'part' === $line['kind'];
				}
			),
			null,
			'id'
		);
		foreach ( $payload['replaced_parts'] as $part ) {
			TQH_Data::tqh_require( is_array( $part ) );
			TQH_Work_Order_Values::tqh_shape( $part, array( 'line_id', 'removed', 'installed', 'serial', 'warranty_terms' ) );
			TQH_Data::tqh_require( is_string( $part['line_id'] ) && isset( $actual_parts[ $part['line_id'] ] ) );
			foreach ( array( 'removed', 'installed', 'serial', 'warranty_terms' ) as $key ) {
				$part[ $key ] = TQH_Work_Order_Values::tqh_text( $part[ $key ], 'warranty_terms' === $key ? 2000 : 200, 'installed' === $key );
			}
			$data['replaced_parts'][] = $part;
		}
		$data['warranty_terms'] = TQH_Work_Order_Values::tqh_text( $payload['warranty_terms'], 10000 );
		return self::tqh_save( $unit, $job, $data, $job['status'], 'progress_saved', $actor, array() );
	}

	/**
	 * Enforces current exact estimate scope or unchanged original approved service.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded unit.
	 * @param array            $job Actual current job.
	 * @param bool             $completion Whether existing completed booking service may finish its report.
	 * @return int Actual approved estimate revision ID, or zero for original scope.
	 */
	public static function tqh_authorization( TQH_Unit_Of_Work $unit, array $job, bool $completion = false ): int {
		$booking = $unit->tqh_get_record( 'booking', $job['data']['booking_id'] );
		TQH_Data::tqh_require( null !== $booking && 0 === $booking['archived'] && $booking['customer_id'] === $job['customer_id'] && $booking['vehicle_id'] === $job['vehicle_id'] && in_array( $booking['status'], $completion ? array( 'scheduled', 'in_progress', 'completed' ) : array( 'scheduled', 'in_progress' ), true ) && 'approved' === $booking['data']['approval'] );
		if ( 0 < $job['data']['estimate_id'] ) {
			TQH_Estimates::tqh_binding( $unit, $job );
			$estimate = $unit->tqh_get_record( 'estimate', $job['data']['estimate_id'] );
			$revision = null === $estimate ? null : $unit->tqh_get_record( 'estimate_revision', $estimate['data']['approved_revision_id'] );
			TQH_Data::tqh_require( null !== $estimate && null !== $revision && 0 === $estimate['archived'] && 0 === $revision['archived'] && 'approved' === $estimate['status'] && $revision['currency'] === $job['currency'] && $revision['data']['work_order_id'] === $job['id'] && $revision['data']['account_id'] === $job['data']['financial_account_id'] && $estimate['data']['current_revision_id'] === $revision['id'] && $job['data']['approved_estimate_revision_id'] === $revision['id'] && 'approved' === $revision['status'] && $revision['data']['plan_digest'] === $job['data']['plan_digest'] && $revision['parent_id'] === $estimate['id'] && $estimate['parent_id'] === $job['id'] && $revision['customer_id'] === $job['customer_id'] && $revision['vehicle_id'] === $job['vehicle_id'] );
			return $revision['id'];
		}
		TQH_Data::tqh_require( array() === $job['data']['planned']['lines'] && 1 === count( $job['data']['services'] ) && $job['data']['services'][0]['id'] === $booking['data']['service_id'] && $job['data']['services'][0]['revision'] === $booking['data']['service_revision'] );
		return 0;
	}

	/**
	 * Requires the real D05 start facts before billable repair execution.
	 *
	 * D05 alone performs prepayment validation and changes capacity. This method
	 * reads its reciprocal persisted facts and never starts or releases a slot.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded unit.
	 * @param array            $job Actual authorized job.
	 */
	public static function tqh_assert_started( TQH_Unit_Of_Work $unit, array $job ): void {
		$booking = $unit->tqh_get_record( 'booking', $job['data']['booking_id'] );
		TQH_Data::tqh_require( null !== $booking && 0 === $booking['archived'] && 'in_progress' === $booking['status'] && 'started' === $booking['data']['occupancy'] && $booking['customer_id'] === $job['customer_id'] && $booking['vehicle_id'] === $job['vehicle_id'] );
		$capacity = TQH_Booking_Lifecycle::tqh_capacity( $unit, $booking );
		TQH_Data::tqh_require( 0 === $capacity['archived'] && 'started' === $capacity['status'] );
	}

	/**
	 * Returns the fixed repair-state transitions shared by domain and native UI.
	 *
	 * @since 1.0.0
	 * @param string $status Actual current repair status.
	 * @return array Allowed target statuses.
	 */
	public static function tqh_next_statuses( string $status ): array {
		$map = array(
			'intake'            => array( 'diagnosing', 'canceled' ),
			'diagnosing'        => array( 'awaiting_approval', 'authorized', 'canceled' ),
			'awaiting_approval' => array( 'diagnosing', 'authorized', 'canceled' ),
			'authorized'        => array( 'in_progress', 'awaiting_approval', 'canceled' ),
			'in_progress'       => array( 'waiting_parts', 'quality_check', 'awaiting_approval' ),
			'waiting_parts'     => array( 'in_progress', 'awaiting_approval' ),
			'quality_check'     => array( 'in_progress', 'ready', 'awaiting_approval' ),
			'ready'             => array( 'quality_check', 'awaiting_approval' ),
		);
		return $map[ $status ] ?? array();
	}

	/**
	 * Applies audited operational transitions without implicit capacity changes.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded unit.
	 * @param array            $payload Exact ID, revision, target status and reason.
	 * @param TQH_Actor        $actor Actual scoped staff identity.
	 * @return array Updated job.
	 */
	public static function tqh_transition( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Work_Order_Values::tqh_shape( $payload, array( 'id', 'revision', 'status', 'reason' ) );
		$job     = self::tqh_update( $unit, $payload, $actor );
		$targets = self::tqh_next_statuses( $job['status'] );
		TQH_Data::tqh_require( is_string( $payload['status'] ) && in_array( $payload['status'], $targets, true ) );
		TQH_Data::tqh_require( 'canceled' !== $payload['status'] || $actor->tqh_can( 'tqh_manage_work_orders' ) );
		$data = $job['data'];
		if ( 'in_progress' === $payload['status'] ) {
			self::tqh_assert_started( $unit, $job ); }
		if ( in_array( $payload['status'], array( 'authorized', 'in_progress', 'quality_check', 'ready' ), true ) ) {
			$data['authorized_estimate_revision_id'] = self::tqh_authorization( $unit, $job );
		}
		return self::tqh_save(
			$unit,
			$job,
			$data,
			$payload['status'],
			'status_changed',
			$actor,
			array(
				'from'   => $job['status'],
				'reason' => TQH_Work_Order_Values::tqh_text( $payload['reason'], 2000, true ),
			)
		);
	}

	/**
	 * Attaches an actual protected photo or diagnostic file to its matching job.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded unit.
	 * @param array            $payload Exact job and file revisions, stage and caption.
	 * @param TQH_Actor        $actor Actual scoped staff identity.
	 * @return array Actual saved evidence and updated job.
	 */
	public static function tqh_evidence( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Work_Order_Values::tqh_shape( $payload, array( 'id', 'revision', 'file_id', 'file_revision', 'stage', 'caption' ) );
		$job  = self::tqh_update( $unit, $payload, $actor );
		$file = $unit->tqh_get_record( 'private_file', TQH_Work_Order_Values::tqh_integer( $payload['file_id'], 1 ) );
		TQH_Data::tqh_require( null !== $file && 'active' === $file['status'] && 0 === $file['archived'] && TQH_Work_Order_Values::tqh_integer( $payload['file_revision'], 1 ) === $file['revision'] && $file['customer_id'] === $job['customer_id'] && $file['vehicle_id'] === $job['vehicle_id'] && in_array( $file['code'], array( 'diagnostic', 'vehicle_photo' ), true ) && in_array( $payload['stage'], array( 'before', 'after' ), true ) );
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_work_orders' ) || ( ( $file['data']['uploaded_by'] ?? null ) === $actor->tqh_user_id() && ( $file['data']['work_order_id'] ?? null ) === $job['id'] ) );
		$matches = $unit->tqh_find_records(
			'work_order_evidence',
			array(
				'parent_id' => $job['id'],
				'code'      => $payload['stage'] . ':' . $file['id'],
			),
			1
		);
		TQH_Data::tqh_require( ! $matches );
		$evidence = $unit->tqh_save_record(
			'work_order_evidence',
			array(
				'parent_id'   => $job['id'],
				'customer_id' => $job['customer_id'],
				'vehicle_id'  => $job['vehicle_id'],
				'code'        => $payload['stage'] . ':' . $file['id'],
				'label'       => TQH_Work_Order_Values::tqh_text( $payload['caption'], 500 ),
				'status'      => 'active',
				'data'        => array(
					'file_id'       => $file['id'],
					'file_revision' => $file['revision'],
					'sha256'        => $file['data']['sha256'],
					'stage'         => $payload['stage'],
					'actor_digest'  => $actor->tqh_identity(),
				),
			)
		);
		$saved    = self::tqh_save( $unit, $job, $job['data'], $job['status'], 'evidence_attached', $actor, array( 'evidence_id' => $evidence['id'] ) );
		return array(
			'job'      => $saved,
			'evidence' => $evidence,
		);
	}

	/**
	 * Checks the exact proposed upload context before parent-owned file storage.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current read or guarded unit.
	 * @param array            $job Actual current work-order record.
	 * @param TQH_Actor        $actor Captured staff identity.
	 * @return bool Whether the parent may accept job-bound diagnostic/photo bytes.
	 */
	public static function tqh_can_upload_evidence_in_unit( TQH_Unit_Of_Work $unit, array $job, TQH_Actor $actor ): bool {
		$current = $unit->tqh_get_record( 'work_order', $job['id'] ?? 0 );
		if ( null === $current || 0 !== $current['archived'] || in_array( $current['status'], array( 'completed', 'canceled' ), true ) || ( $job['revision'] ?? null ) !== $current['revision'] || ( $job['customer_id'] ?? null ) !== $current['customer_id'] || ( $job['vehicle_id'] ?? null ) !== $current['vehicle_id'] ) {
			return false;
		}
		$customer = $unit->tqh_get_record( 'customer', $current['customer_id'] );
		$vehicle  = $unit->tqh_get_record( 'vehicle', $current['vehicle_id'] );
		return null !== $customer && null !== $vehicle && 0 === $customer['archived'] && 0 === $vehicle['archived'] && 'active' === $customer['status'] && 'active' === $vehicle['status'] && $vehicle['customer_id'] === $customer['id'] && ( $actor->tqh_can( 'tqh_manage_work_orders' ) || self::tqh_assigned( $unit, $current, $actor ) );
	}

	/**
	 * Checks actual completed-job authority for the parent maintenance consumer.
	 *
	 * The consumer separately verifies real reciprocal performed-service history.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded unit.
	 * @param array            $work Actual completed work-order record.
	 * @param TQH_Actor        $actor Captured actual completion authority.
	 * @return bool Exact current manager or assigned-technician authority.
	 */
	public static function tqh_can_reconcile_completion_in_unit( TQH_Unit_Of_Work $unit, array $work, TQH_Actor $actor ): bool {
		$current = $unit->tqh_get_record( 'work_order', $work['id'] ?? 0 );
		if ( null === $current || 0 !== $current['archived'] || 'completed' !== $current['status'] || ( $work['revision'] ?? null ) !== $current['revision'] || ( $work['customer_id'] ?? null ) !== $current['customer_id'] || ( $work['vehicle_id'] ?? null ) !== $current['vehicle_id'] ) {
			return false;
		}
		$customer = $unit->tqh_get_record( 'customer', $current['customer_id'] );
		$vehicle  = $unit->tqh_get_record( 'vehicle', $current['vehicle_id'] );
		return null !== $customer && null !== $vehicle && 0 === $customer['archived'] && 0 === $vehicle['archived'] && 'active' === $customer['status'] && 'active' === $vehicle['status'] && $vehicle['customer_id'] === $customer['id'] && ( $actor->tqh_can( 'tqh_manage_work_orders' ) || self::tqh_assigned( $unit, $current, $actor ) );
	}

	/**
	 * Supplies the narrow parent Files authorization predicate for assigned staff.
	 *
	 * This never decrypts bytes, invokes callbacks or broadens other file purposes.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Consistent read unit.
	 * @param array            $file Actual private_file record.
	 * @param TQH_Actor        $actor Captured actual reader.
	 * @return bool Whether a real current job assignment permits this evidence.
	 */
	public static function tqh_can_read_evidence_in_unit( TQH_Unit_Of_Work $unit, array $file, TQH_Actor $actor ): bool {
		if ( 'private_file' !== ( $file['type'] ?? null ) || 'active' !== ( $file['status'] ?? null ) || 0 !== ( $file['archived'] ?? null ) || ! in_array( $file['code'] ?? null, array( 'diagnostic', 'vehicle_photo' ), true ) || 0 >= ( $file['customer_id'] ?? 0 ) || 0 >= ( $file['vehicle_id'] ?? 0 ) ) {
			return false;
		}
		$customer = $unit->tqh_get_record( 'customer', $file['customer_id'] );
		$vehicle  = $unit->tqh_get_record( 'vehicle', $file['vehicle_id'] );
		if ( null === $customer || null === $vehicle || 0 !== $customer['archived'] || 0 !== $vehicle['archived'] || 'active' !== $customer['status'] || 'active' !== $vehicle['status'] || $vehicle['customer_id'] !== $customer['id'] ) {
			return false;
		}
		$offset = 0;
		do {
			$rows = $unit->tqh_find_records(
				'work_order_evidence',
				array(
					'customer_id' => $file['customer_id'],
					'vehicle_id'  => $file['vehicle_id'],
					'archived'    => 0,
					'status'      => 'active',
				),
				100,
				$offset
			);
			foreach ( $rows as $evidence ) {
				if ( ( $evidence['data']['file_id'] ?? null ) !== $file['id'] ) {
					continue;
				}
				$job = $unit->tqh_get_record( 'work_order', $evidence['parent_id'] );
				if ( null !== $job && 0 === $job['archived'] && 'canceled' !== $job['status'] && $job['customer_id'] === $file['customer_id'] && $job['vehicle_id'] === $file['vehicle_id'] && ( $actor->tqh_can( 'tqh_manage_work_orders' ) || self::tqh_assigned( $unit, $job, $actor ) ) ) {
					return true;
				}
			}
			$page_count = count( $rows );
			$offset    += $page_count;
		} while ( 100 === $page_count );
		return false;
	}

	/**
	 * Completes actual services through the reciprocal D09 producer.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded unit.
	 * @param array            $payload Exact completion references and report.
	 * @param TQH_Actor        $actor Scoped staff identity.
	 * @return array Actual persisted completion and maintenance receipts.
	 */
	public static function tqh_complete( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		return TQH_Work_Order_Completion::tqh_complete( $unit, $payload, $actor );
	}

	/**
	 * Saves one optimistic job revision and a separate immutable audit event.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded unit.
	 * @param array            $job Current job.
	 * @param array            $data New job data.
	 * @param string           $status New operational status.
	 * @param string           $event Fixed event name.
	 * @param TQH_Actor        $actor Captured identity.
	 * @param array            $details Actual event details.
	 * @return array Saved job.
	 */
	public static function tqh_save( TQH_Unit_Of_Work $unit, array $job, array $data, string $status, string $event, TQH_Actor $actor, array $details ): array {
		$saved = $unit->tqh_save_record(
			'work_order',
			array(
				'id'           => $job['id'],
				'status'       => $status,
				'amount_minor' => $data['actual']['pricing']['gross_minor'],
				'cost_minor'   => $data['actual']['cost_minor'],
				'data'         => $data,
			),
			$job['revision']
		);
		self::tqh_event( $unit, $saved, $event, $actor, $details );
		return $saved;
	}

	/**
	 * Records append-only job history without inventing a notification consumer.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded unit.
	 * @param array            $job Actual saved job.
	 * @param string           $event Fixed event name.
	 * @param TQH_Actor        $actor Captured identity.
	 * @param array            $details Actual audit facts.
	 */
	public static function tqh_event( TQH_Unit_Of_Work $unit, array $job, string $event, TQH_Actor $actor, array $details ): void {
		$unit->tqh_save_record(
			'work_order_event',
			array(
				'parent_id'   => $job['id'],
				'customer_id' => $job['customer_id'],
				'vehicle_id'  => $job['vehicle_id'],
				'code'        => $event,
				'status'      => 'recorded',
				'start_at'    => gmdate( 'Y-m-d H:i:s' ),
				'data'        => array(
					'job_revision' => $job['revision'],
					'actor_digest' => $actor->tqh_identity(),
					'details'      => $details,
				),
			)
		);
		TQH_Domain_Notifications::tqh_changed_in_unit( $unit, 'work_order', $job, $event );
	}

	/**
	 * Redacts internal facts for actual customer readers.
	 *
	 * @since 1.0.0
	 * @param array     $job Actual job.
	 * @param TQH_Actor $actor Captured identity.
	 * @param bool      $assigned Actual current technician assignment.
	 * @return array Safe job projection.
	 */
	public static function tqh_project( array $job, TQH_Actor $actor, bool $assigned ): array {
		if ( ! $actor->tqh_can( 'tqh_manage_work_orders' ) && ! $assigned ) {
			unset( $job['cost_minor'], $job['data']['staff_notes'], $job['data']['source_snapshot'], $job['data']['technician_resource_ids'] );
			$job['data']['planned'] = TQH_Work_Order_Values::tqh_public_lines( $job['data']['planned'] );
			$job['data']['actual']  = TQH_Work_Order_Values::tqh_public_lines( $job['data']['actual'] );
		}
		return $job;
	}

	/**
	 * Returns a current job/detail through one actual read-only snapshot.
	 *
	 * @since 1.0.0
	 * @param int       $id Actual job ID.
	 * @param TQH_Actor $actor Captured reader.
	 * @param int       $event_offset Nonnegative staff history offset.
	 * @return array|WP_Error Authorized current detail or safe failure.
	 */
	public static function tqh_get( int $id, TQH_Actor $actor, int $event_offset = 0 ): array|WP_Error {
		return tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $id, $actor, $event_offset ): array {
				$job      = self::tqh_access( $unit, $id, $actor );
				$assigned = self::tqh_assigned( $unit, $job, $actor );
				$result   = array(
					'job'      => self::tqh_project( $job, $actor, $assigned ),
					'evidence' => $unit->tqh_find_records(
						'work_order_evidence',
						array(
							'parent_id' => $id,
							'archived'  => 0,
							'status'    => 'active',
						),
						100
					),
					'reports'  => $unit->tqh_find_records( 'work_order_report', array( 'parent_id' => $id ), 10 ),
				);
				if ( $actor->tqh_can( 'tqh_manage_work_orders' ) || $assigned ) {
					$result['events'] = $unit->tqh_query_records(
						'work_order_event',
						array(
							'parent_id' => $id,
							'order_by'  => 'id',
							'order'     => 'DESC',
						),
						50,
						TQH_Work_Order_Values::tqh_integer( $event_offset )
					);
				} else {
					foreach ( $result['evidence'] as &$evidence ) {
						unset( $evidence['data']['actor_digest'] );
					}
					unset( $evidence );
					foreach ( $result['reports'] as &$report ) {
						$report['data']['planned'] = TQH_Work_Order_Values::tqh_public_lines( $report['data']['planned'] );
						$report['data']['actual']  = TQH_Work_Order_Values::tqh_public_lines( $report['data']['actual'] );
						unset( $report['cost_minor'], $report['data']['cost_variance_minor'], $report['data']['actor_digest'] );
					}
					unset( $report );
				}
				return $result;
			}
		);
	}

	/**
	 * Pages real vehicle history and current maintenance without fabricating dates.
	 *
	 * @since 1.0.0
	 * @param int       $vehicle_id Actual vehicle ID.
	 * @param TQH_Actor $actor Captured reader.
	 * @param int       $offset Nonnegative page offset.
	 * @return array|WP_Error Actual authorized history.
	 */
	public static function tqh_vehicle_history( int $vehicle_id, TQH_Actor $actor, int $offset = 0 ): array|WP_Error {
		return tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $vehicle_id, $actor, $offset ): array {
				$vehicle = $unit->tqh_get_record( 'vehicle', TQH_Work_Order_Values::tqh_integer( $vehicle_id, 1 ) );
				TQH_Data::tqh_require( null !== $vehicle && 0 === $vehicle['archived'] );
				$actual = self::tqh_identities(
					$unit,
					array(
						'customer_id' => $vehicle['customer_id'],
						'vehicle_id'  => $vehicle_id,
					)
				);
				TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_work_orders' ) || ( $actor->tqh_can( 'tqh_view_own' ) && TQH_Catalog::tqh_owns_customer( $actual['customer'], $actor ) ) );
				$filters = array(
					'vehicle_id'  => $vehicle_id,
					'customer_id' => $vehicle['customer_id'],
					'status'      => 'completed',
					'archived'    => 0,
					'order_by'    => 'start_at',
					'order'       => 'DESC',
				);
				return array(
					'history'     => $unit->tqh_query_records( 'service_history', $filters, 50, TQH_Work_Order_Values::tqh_integer( $offset ) ),
					'maintenance' => $unit->tqh_find_records(
						'maintenance_schedule',
						array(
							'vehicle_id'  => $vehicle_id,
							'customer_id' => $vehicle['customer_id'],
							'archived'    => 0,
						),
						100
					),
				);
			}
		);
	}
}
