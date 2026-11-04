<?php
/**
 * Immutable proposed repair revisions and exact verified customer decisions.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Authorizes real repair scope without turning payments into approval.
 *
 * @since 1.0.0
 */
final class TQH_Estimates {
	/**
	 * Registers fixed issue and decision operations.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Actual command bus.
	 */
	public static function tqh_register( TQH_Command_Bus $bus ): void {
		$bus->tqh_register( 'estimates.issue', array( __CLASS__, 'tqh_issue' ), array( 'TQH_Work_Orders', 'tqh_authorize_manager' ) );
		$bus->tqh_register( 'estimates.decide', array( __CLASS__, 'tqh_decide' ), array( __CLASS__, 'tqh_authorize' ) );
	}

	/**
	 * Allows a captured manager, account owner or server-established guest identity.
	 *
	 * The guard still checks exact current ownership and guest verification proof.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed operation.
	 * @param TQH_Actor $actor Actual captured identity.
	 * @return bool Whether current object inspection may proceed.
	 */
	public static function tqh_authorize( array $payload, TQH_Actor $actor ): bool {
		$context = $actor->tqh_context();
		return is_array( $payload ) && ( $actor->tqh_can( 'tqh_manage_work_orders' ) || ( 0 < $actor->tqh_user_id() && $actor->tqh_can( 'tqh_view_own' ) ) || ( 'public' === $actor->tqh_kind() && is_string( $context['fingerprint'] ?? null ) && '' !== $context['fingerprint'] ) );
	}

	/**
	 * Builds the exact safe actual customer snapshot consumed by finance.
	 *
	 * @since 1.0.0
	 * @param array $customer Actual current customer.
	 * @return array Immutable customer identity/contact snapshot.
	 */
	public static function tqh_customer_snapshot( array $customer ): array {
		$result = array();
		foreach ( array( 'name', 'email', 'phone', 'company', 'billing_address' ) as $key ) {
			$result[ $key ] = $customer['data'][ $key ] ?? '';
		}
		return $result;
	}

	/**
	 * Binds a verification proof to the exact immutable proposed revision.
	 *
	 * @since 1.0.0
	 * @param array $revision Actual estimate revision.
	 * @return string Server-derived transaction scope.
	 */
	public static function tqh_scope( array $revision ): string {
		return hash( 'sha256', TQH_Data::tqh_json( array( 'estimate', $revision['id'], $revision['data']['plan_digest'], $revision['data']['customer_snapshot'], $revision['data']['agreement_revision'] ) ) );
	}

	/**
	 * Validates actual job/source/account/customer/vehicle/currency reciprocity.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param array            $job Actual job.
	 * @return array Actual financial account and source.
	 */
	public static function tqh_binding( TQH_Unit_Of_Work $unit, array $job ): array {
		$type = $job['data']['source_type'];
		TQH_Data::tqh_require( in_array( $type, array( 'booking', 'assessment_request' ), true ) );
		$source  = $unit->tqh_get_record( $type, $job['data']['source_id'] );
		$account = $unit->tqh_get_record( 'financial_account', $job['data']['financial_account_id'] );
		TQH_Data::tqh_require( null !== $source && null !== $account && 0 === $source['archived'] && 0 === $account['archived'] && $job['parent_id'] === $source['id'] && $account['parent_id'] === $source['id'] && $account['data']['target_type'] === $type && $source['data']['financial_account_id'] === $account['id'] && $source['customer_id'] === $job['customer_id'] && $account['customer_id'] === $job['customer_id'] && $source['vehicle_id'] === $job['vehicle_id'] && $account['vehicle_id'] === $job['vehicle_id'] && $account['currency'] === $job['currency'] && $source['currency'] === $job['currency'] );
		return array(
			'source'  => $source,
			'account' => $account,
		);
	}

	/**
	 * Issues an immutable additional repair proposal from the actual current plan.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded unit.
	 * @param array            $payload Job/revision, agreement revision/text and evidence.
	 * @param TQH_Actor        $actor Actual manager.
	 * @return array Actual root, revision and updated job.
	 */
	public static function tqh_issue( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Work_Order_Values::tqh_shape( $payload, array( 'id', 'revision', 'agreement_revision', 'agreement_text', 'evidence_ids' ) );
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_work_orders' ) && is_array( $payload['evidence_ids'] ) && array_is_list( $payload['evidence_ids'] ) && 100 >= count( $payload['evidence_ids'] ) );
		$job     = TQH_Work_Orders::tqh_update( $unit, $payload, $actor );
		$actual  = TQH_Work_Orders::tqh_identities( $unit, $job );
		$binding = self::tqh_binding( $unit, $job );
		TQH_Data::tqh_require( array() !== $job['data']['planned']['lines'] );
		$agreement          = TQH_Work_Order_Values::tqh_text( $payload['agreement_text'], 10000, true );
		$agreement_revision = TQH_Work_Order_Values::tqh_integer( $payload['agreement_revision'], 1 );
		$evidence_ids       = array();
		foreach ( $payload['evidence_ids'] as $id ) {
			$evidence = $unit->tqh_get_record( 'work_order_evidence', TQH_Work_Order_Values::tqh_integer( $id, 1 ) );
			$file     = null === $evidence ? null : $unit->tqh_get_record( 'private_file', $evidence['data']['file_id'] );
			TQH_Data::tqh_require( null !== $evidence && null !== $file && 0 === $evidence['archived'] && 0 === $file['archived'] && 'active' === $file['status'] && $evidence['parent_id'] === $job['id'] && $evidence['customer_id'] === $job['customer_id'] && $evidence['vehicle_id'] === $job['vehicle_id'] && $file['customer_id'] === $job['customer_id'] && $file['vehicle_id'] === $job['vehicle_id'] && ! in_array( $id, $evidence_ids, true ) );
			$evidence_ids[] = $id;
		}
		$estimate = 0 < $job['data']['estimate_id'] ? $unit->tqh_get_record( 'estimate', $job['data']['estimate_id'] ) : null;
		if ( null === $estimate ) {
			TQH_Data::tqh_require( 0 === $job['data']['estimate_id'] );
			$estimate = $unit->tqh_save_record(
				'estimate',
				array(
					'parent_id'   => $job['id'],
					'customer_id' => $job['customer_id'],
					'vehicle_id'  => $job['vehicle_id'],
					'currency'    => $job['currency'],
					'label'       => $job['label'],
					'status'      => 'open',
					'data'        => array(
						'sequence'             => 0,
						'current_revision_id'  => 0,
						'approved_revision_id' => 0,
					),
				)
			);
		} else {
			TQH_Data::tqh_require( $estimate['parent_id'] === $job['id'] && 0 === $estimate['archived'] );
			$old = $unit->tqh_get_record( 'estimate_revision', $estimate['data']['current_revision_id'] );
			if ( null !== $old && 'issued' === $old['status'] ) {
				$unit->tqh_save_record(
					'estimate_revision',
					array(
						'id'     => $old['id'],
						'status' => 'superseded',
					),
					$old['revision']
				);
			}
		}
		$sequence         = $estimate['data']['sequence'] + 1;
		$vehicle_snapshot = array();
		foreach ( array( 'plate', 'vin', 'make', 'model', 'year', 'color', 'odometer_unit' ) as $key ) {
			$vehicle_snapshot[ $key ] = $actual['vehicle']['data'][ $key ] ?? '';
		}
		$revision                                = $unit->tqh_save_record(
			'estimate_revision',
			array(
				'parent_id'    => $estimate['id'],
				'customer_id'  => $job['customer_id'],
				'vehicle_id'   => $job['vehicle_id'],
				'currency'     => $job['currency'],
				'amount_minor' => $job['data']['planned']['pricing']['gross_minor'],
				'label'        => $job['label'],
				'status'       => 'issued',
				'start_at'     => gmdate( 'Y-m-d H:i:s' ),
				'data'         => array(
					'work_order_id'         => $job['id'],
					'target_type'           => $job['data']['source_type'],
					'target_id'             => $binding['source']['id'],
					'assessment_request_id' => 'assessment_request' === $job['data']['source_type'] ? $binding['source']['id'] : 0,
					'account_id'            => $binding['account']['id'],
					'plan_digest'           => $job['data']['plan_digest'],
					'pricing'               => $job['data']['planned']['pricing'],
					'planned'               => TQH_Work_Order_Values::tqh_public_lines( $job['data']['planned'] ),
					'customer_snapshot'     => self::tqh_customer_snapshot( $actual['customer'] ),
					'vehicle_snapshot'      => $vehicle_snapshot,
					'agreement_revision'    => $agreement_revision,
					'agreement_text'        => $agreement,
					'issued_at'             => gmdate( 'Y-m-d H:i:s' ),
					'sequence'              => $sequence,
					'evidence_ids'          => $evidence_ids,
					'approval'              => null,
				),
			)
		);
		$root_data                               = $estimate['data'];
		$root_data['sequence']                   = $sequence;
		$root_data['current_revision_id']        = $revision['id'];
		$root_data['approved_revision_id']       = 0;
		$estimate                                = $unit->tqh_save_record(
			'estimate',
			array(
				'id'     => $estimate['id'],
				'status' => 'open',
				'data'   => $root_data,
			),
			$estimate['revision']
		);
		$data                                    = $job['data'];
		$data['estimate_id']                     = $estimate['id'];
		$data['approved_estimate_revision_id']   = 0;
		$data['authorized_estimate_revision_id'] = 0;
		$job                                     = TQH_Work_Orders::tqh_save(
			$unit,
			$job,
			$data,
			'awaiting_approval',
			'estimate_issued',
			$actor,
			array(
				'estimate_revision_id' => $revision['id'],
				'sequence'             => $sequence,
			)
		);
		return array(
			'job'      => $job,
			'estimate' => $estimate,
			'revision' => $revision,
		);
	}

	/**
	 * Resolves a current revision for its actual owner without technician privilege.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param int              $id Actual estimate revision.
	 * @param TQH_Actor        $actor Actual owner, guest or manager.
	 * @return array Actual job/root/revision/customer binding.
	 */
	public static function tqh_access( TQH_Unit_Of_Work $unit, int $id, TQH_Actor $actor ): array {
		TQH_Data::tqh_require( self::tqh_authorize( array(), $actor ) );
		$revision = $unit->tqh_get_record( 'estimate_revision', TQH_Work_Order_Values::tqh_integer( $id, 1 ) );
		$estimate = null === $revision ? null : $unit->tqh_get_record( 'estimate', $revision['parent_id'] );
		$job      = null === $estimate ? null : $unit->tqh_get_record( 'work_order', $estimate['parent_id'] );
		TQH_Data::tqh_require( null !== $revision && null !== $estimate && null !== $job && 0 === $revision['archived'] && 0 === $estimate['archived'] && 0 === $job['archived'] && $revision['customer_id'] === $job['customer_id'] && $revision['vehicle_id'] === $job['vehicle_id'] );
		$actual = TQH_Work_Orders::tqh_identities( $unit, $job );
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_work_orders' ) || TQH_Catalog::tqh_owns_customer( $actual['customer'], $actor ) );
		return array(
			'job'      => $job,
			'estimate' => $estimate,
			'revision' => $revision,
			'customer' => $actual['customer'],
		);
	}

	/**
	 * Persists an exact current approval or rejection with a one-use guest proof.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded unit.
	 * @param array            $payload Exact revision/decision/agreement fields.
	 * @param TQH_Actor        $actor Actual owner or authorized manager.
	 * @return array Immutable decided revision, audit and updated job.
	 */
	public static function tqh_decide( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Work_Order_Values::tqh_shape( $payload, array( 'revision_id', 'revision', 'decision', 'agreement_revision', 'accepted', 'note' ) );
		$actual   = self::tqh_access( $unit, TQH_Work_Order_Values::tqh_integer( $payload['revision_id'], 1 ), $actor );
		$revision = $actual['revision'];
		$estimate = $actual['estimate'];
		$job      = $actual['job'];
		self::tqh_binding( $unit, $job );
		TQH_Data::tqh_require( TQH_Work_Order_Values::tqh_integer( $payload['revision'], 1 ) === $revision['revision'] && 'issued' === $revision['status'] && $estimate['data']['current_revision_id'] === $revision['id'] && ! in_array( $job['status'], array( 'completed', 'canceled' ), true ) && $revision['data']['plan_digest'] === $job['data']['plan_digest'] && TQH_Data::tqh_json( self::tqh_customer_snapshot( $actual['customer'] ) ) === TQH_Data::tqh_json( $revision['data']['customer_snapshot'] ) && TQH_Work_Order_Values::tqh_integer( $payload['agreement_revision'], 1 ) === $revision['data']['agreement_revision'] && in_array( $payload['decision'], array( 'approved', 'rejected' ), true ) && is_bool( $payload['accepted'] ) && ( 'rejected' === $payload['decision'] || $payload['accepted'] ) );
		if ( 'public' === $actor->tqh_kind() ) {
			TQH_Customer_Verification::tqh_consume( $unit, $actual['customer'], 'always', self::tqh_scope( $revision ) );
		}
		$proof                                       = array(
			'actor_digest'       => $actor->tqh_identity(),
			'time'               => gmdate( 'Y-m-d H:i:s' ),
			'agreement_revision' => $payload['agreement_revision'],
		);
		$note                                        = TQH_Work_Order_Values::tqh_text( $payload['note'], 2000 );
		$data                                        = $revision['data'];
		$data['approval']                            = 'approved' === $payload['decision'] ? $proof : null;
		$revision                                    = $unit->tqh_save_record(
			'estimate_revision',
			array(
				'id'     => $revision['id'],
				'status' => $payload['decision'],
				'data'   => $data,
			),
			$revision['revision']
		);
		$decision                                    = $unit->tqh_save_record(
			'estimate_decision',
			array(
				'parent_id'   => $revision['id'],
				'customer_id' => $job['customer_id'],
				'vehicle_id'  => $job['vehicle_id'],
				'status'      => $payload['decision'],
				'start_at'    => $proof['time'],
				'data'        => array(
					'revision'          => $revision['revision'],
					'proof'             => $proof,
					'note'              => $note,
					'customer_snapshot' => $data['customer_snapshot'],
				),
			)
		);
		$root_data                                   = $estimate['data'];
		$root_data['approved_revision_id']           = 'approved' === $payload['decision'] ? $revision['id'] : 0;
		$estimate                                    = $unit->tqh_save_record(
			'estimate',
			array(
				'id'     => $estimate['id'],
				'status' => $payload['decision'],
				'data'   => $root_data,
			),
			$estimate['revision']
		);
		$job_data                                    = $job['data'];
		$job_data['approved_estimate_revision_id']   = $root_data['approved_revision_id'];
		$job_data['authorized_estimate_revision_id'] = 0;
		$job = TQH_Work_Orders::tqh_save(
			$unit,
			$job,
			$job_data,
			'awaiting_approval',
			'estimate_decided',
			$actor,
			array(
				'estimate_revision_id' => $revision['id'],
				'decision_id'          => $decision['id'],
				'decision'             => $payload['decision'],
			)
		);
		return array(
			'job'      => $job,
			'estimate' => $estimate,
			'revision' => $revision,
			'decision' => $decision,
		);
	}

	/**
	 * Pages retained immutable proposals and their actual electronic decisions.
	 *
	 * @since 1.0.0
	 * @param int       $work_order_id Actual work-order identity.
	 * @param TQH_Actor $actor Captured current reader.
	 * @param int       $offset Explicit nonnegative proposal offset.
	 * @return array|WP_Error Actual authorized proposal and decision history.
	 */
	public static function tqh_history( int $work_order_id, TQH_Actor $actor, int $offset = 0 ): array|WP_Error {
		return tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $work_order_id, $actor, $offset ): array {
				$job     = TQH_Work_Orders::tqh_access( $unit, $work_order_id, $actor );
				$filters = array(
					'parent_id' => $job['data']['estimate_id'],
					'order_by'  => 'id',
					'order'     => 'DESC',
				);
				$page    = 0 < $job['data']['estimate_id'] ? $unit->tqh_query_records( 'estimate_revision', $filters, 50, TQH_Work_Order_Values::tqh_integer( $offset ) ) : array(
					'items'  => array(),
					'total'  => 0,
					'limit'  => 50,
					'offset' => $offset,
				);
				$staff   = $actor->tqh_can( 'tqh_manage_work_orders' ) || TQH_Work_Orders::tqh_assigned( $unit, $job, $actor );
				foreach ( $page['items'] as &$revision ) {
					$revision['decisions'] = $unit->tqh_find_records( 'estimate_decision', array( 'parent_id' => $revision['id'] ), 1 );
					if ( ! $staff ) {
						unset( $revision['data']['approval']['actor_digest'] );
						foreach ( $revision['decisions'] as &$decision ) {
							unset( $decision['data']['proof']['actor_digest'] );
						}
						unset( $decision );
					}
				}
				unset( $revision );
				return $page;
			}
		);
	}

	/**
	 * Returns a safe current proposal for its actual owner or manager.
	 *
	 * @since 1.0.0
	 * @param int       $id Actual revision ID.
	 * @param TQH_Actor $actor Captured identity.
	 * @return array|WP_Error Actual authorized proposal.
	 */
	public static function tqh_get( int $id, TQH_Actor $actor ): array|WP_Error {
		return tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $id, $actor ): array {
				$actual = self::tqh_access( $unit, $id, $actor );
				$result = array(
					'revision'              => $actual['revision'],
					'estimate'              => $actual['estimate'],
					'job_id'                => $actual['job']['id'],
					'customer_id'           => $actual['customer']['id'],
					'scope'                 => self::tqh_scope( $actual['revision'] ),
					'verification_required' => 'public' === $actor->tqh_kind() && TQH_Customer_Verification::tqh_required( $unit, $actual['customer'], 'always', self::tqh_scope( $actual['revision'] ) ),
				);
				if ( ! $actor->tqh_can( 'tqh_manage_work_orders' ) ) {
					unset( $result['revision']['data']['approval']['actor_digest'] );
				}
				return $result;
			}
		);
	}
}
