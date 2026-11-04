<?php
/**
 * Consumption of actual approved immutable repair estimate revisions.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adds authorized repairs without replacing assessment charges or payment history.
 *
 * @since 1.0.0
 */
final class TQH_Finance_Estimates {

	/**
	 * Registers the manager-only explicit approved-estimate consumption command.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Actual shared command bus.
	 */
	public static function tqh_register( TQH_Command_Bus $bus ): void {
		$bus->tqh_register( 'finance.estimate.apply', array( __CLASS__, 'tqh_apply' ), array( 'TQH_Finance', 'tqh_authorize_manager' ) );
	}

	/**
	 * Validates the fixed browser/server command shape before consumption.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded write unit.
	 * @param array            $payload Exact account/current estimate revision identifiers.
	 * @param TQH_Actor        $actor Actual authorized financial manager.
	 * @return array Current reconciled financial state.
	 */
	public static function tqh_apply( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Finance::tqh_shape( $payload, array( 'account_id', 'revision', 'estimate_revision_id', 'estimate_revision' ) );
		TQH_Finance::tqh_for_update( $unit, $payload, $actor );
		return self::tqh_apply_in_unit( $unit, TQH_Finance::tqh_positive( $payload['account_id'] ), TQH_Finance::tqh_positive( $payload['revision'] ), TQH_Finance::tqh_positive( $payload['estimate_revision_id'] ), TQH_Finance::tqh_positive( $payload['estimate_revision'] ), $actor );
	}

	/**
	 * Requires the actual reciprocal work order, source, account and approved plan.
	 *
	 * Original booked charges and assessment fees remain on their own account.
	 * A repair estimate never fabricates a diagnostic request for a booked job.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded unit.
	 * @param array            $account Actual authorized financial account.
	 * @param array|null       $approved Actual candidate immutable revision.
	 * @param array|null       $estimate Actual candidate estimate root.
	 * @return array Current actual booking or diagnostic source.
	 */
	private static function tqh_target( TQH_Unit_Of_Work $unit, array $account, ?array $approved, ?array $estimate ): array {
		$type = $account['data']['target_type'];
		TQH_Data::tqh_require( in_array( $type, array( 'booking', 'assessment_request' ), true ) && null !== $approved && null !== $estimate );
		$target = $unit->tqh_get_record( $type, $account['parent_id'] );
		$job_id = $approved['data']['work_order_id'] ?? 0;
		TQH_Data::tqh_require( is_int( $job_id ) && 0 < $job_id );
		$job = $unit->tqh_get_record( 'work_order', $job_id );
		TQH_Data::tqh_require( null !== $target && null !== $job && 0 === $target['archived'] && 0 === $job['archived'] && ! in_array( $target['status'], array( 'canceled', 'rejected', 'expired' ), true ) && 'canceled' !== $job['status'] );
		TQH_Data::tqh_require( $estimate['parent_id'] === $job['id'] && $job['parent_id'] === $target['id'] && ( $job['data']['source_type'] ?? null ) === $type && ( $job['data']['source_id'] ?? null ) === $target['id'] && ( $job['data']['financial_account_id'] ?? null ) === $account['id'] && ( $target['data']['financial_account_id'] ?? null ) === $account['id'] );
		TQH_Data::tqh_require( ( $approved['data']['target_type'] ?? null ) === $type && ( $approved['data']['target_id'] ?? null ) === $target['id'] && ( $approved['data']['assessment_request_id'] ?? null ) === ( 'assessment_request' === $type ? $target['id'] : 0 ) );
		TQH_Data::tqh_require( $job['customer_id'] === $target['customer_id'] && $job['vehicle_id'] === $target['vehicle_id'] && $job['customer_id'] === $account['customer_id'] && $job['vehicle_id'] === $account['vehicle_id'] && $job['currency'] === $account['currency'] );
		TQH_Data::tqh_require( ( $job['data']['approved_estimate_revision_id'] ?? null ) === $approved['id'] && is_string( $approved['data']['plan_digest'] ?? null ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $approved['data']['plan_digest'] ) && ( $job['data']['plan_digest'] ?? null ) === $approved['data']['plan_digest'] );
		return $target;
	}

	/**
	 * Charges additional repairs from the actual D07 producer's approved revision.
	 *
	 * The approval producer alone establishes verified owner/manager approval. A
	 * second revision of an already charged estimate requires explicit correction;
	 * it cannot silently replace or charge the same repair scope twice.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Producer's existing guarded write unit.
	 * @param int              $account_id Actual booking or assessment financial account.
	 * @param int              $account_revision Exact current financial account revision.
	 * @param int              $revision_id Actual immutable approved estimate_revision ID.
	 * @param int              $revision Exact immutable estimate record revision.
	 * @param TQH_Actor        $actor Actual approving owner or financial manager.
	 * @return array Current financial state after the additional repair charge.
	 */
	public static function tqh_apply_in_unit( TQH_Unit_Of_Work $unit, int $account_id, int $account_revision, int $revision_id, int $revision, TQH_Actor $actor ): array {
		$account  = TQH_Finance::tqh_access( $unit, $account_id, $actor );
		$approved = $unit->tqh_get_record( 'estimate_revision', $revision_id );
		$estimate = null === $approved ? null : $unit->tqh_get_record( 'estimate', $approved['parent_id'] );
		$request  = self::tqh_target( $unit, $account, $approved, $estimate );
		if ( $account['revision'] !== $account_revision || null === $approved || null === $estimate || null === $request || 'approved' !== $approved['status'] || $revision !== $approved['revision'] || 0 !== $approved['archived'] || 0 !== $estimate['archived'] || ( $estimate['data']['approved_revision_id'] ?? null ) !== $revision_id || ( $approved['data']['target_id'] ?? null ) !== $request['id'] || ( $approved['data']['account_id'] ?? null ) !== $account_id || $approved['customer_id'] !== $request['customer_id'] || $approved['vehicle_id'] !== $request['vehicle_id'] || $approved['customer_id'] !== $account['customer_id'] || $approved['currency'] !== $account['currency'] || ! is_array( $approved['data']['pricing'] ?? null ) || ! is_array( $approved['data']['customer_snapshot'] ?? null ) || ! is_array( $approved['data']['approval'] ?? null ) || ! is_string( $approved['data']['approval']['actor_digest'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $approved['data']['approval']['actor_digest'] ) || ! is_int( $approved['data']['approval']['agreement_revision'] ?? null ) || 1 > $approved['data']['approval']['agreement_revision'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_estimate', TQH_Guarded_Messages::tqh_get( 'This repair estimate does not match its actual approved work-order revision.', 'torqueharbor' ) );
		}
		if ( ! is_string( $approved['data']['approval']['time'] ?? null ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_estimate_time', TQH_Guarded_Messages::tqh_get( 'The actual estimate approval requires its exact UTC time.', 'torqueharbor' ) );
		}
		TQH_Data::tqh_date( $approved['data']['approval']['time'] );
		$data = $account['data'];
		foreach ( $data['approved_estimates'] ?? array() as $applied ) {
			if ( $applied['estimate_id'] === $estimate['id'] ) {
				if ( $applied['revision_id'] !== $revision_id || $applied['revision'] !== $revision ) {
					TQH_Domain_Exception::tqh_raise( 'tqh_finance_estimate_applied', TQH_Guarded_Messages::tqh_get( 'This estimate was already charged. Record an explicit audited correction.', 'torqueharbor' ) );
				}
				return array(
					'id'       => $account_id,
					'revision' => $account_revision,
					'balance'  => TQH_Finance::tqh_balance_in_unit( $unit, $account_id ),
				);
			}
		}
		$pricing = $approved['data']['pricing'];
		if ( ! is_array( $pricing['lines'] ?? null ) || array() === $pricing['lines'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_estimate_lines', TQH_Guarded_Messages::tqh_get( 'The approved repair estimate requires actual authorized lines.', 'torqueharbor' ) );
		}
		$inputs = array();
		foreach ( $pricing['lines'] as $line ) {
			if ( ! is_array( $line ) || ! array_key_exists( 'subtotal_minor', $line ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_finance_estimate_line', TQH_Guarded_Messages::tqh_get( 'The approved estimate requires the exact shared financial line snapshot.', 'torqueharbor' ) );
			}
			$line['amount_minor'] = $line['subtotal_minor'];
			unset( $line['subtotal_minor'], $line['net_minor'], $line['tax_minor'], $line['gross_minor'] );
			$inputs[] = $line;
		}
		$checked = TQH_Quote_Math::tqh_totals( $inputs );
		foreach ( array( 'subtotal_minor', 'discount_minor', 'gross_minor', 'net_minor', 'tax_minor' ) as $field ) {
			if ( ( $pricing[ $field ] ?? null ) !== $checked[ $field ] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_finance_estimate_totals', TQH_Guarded_Messages::tqh_get( 'The approved estimate line and tax totals do not reconcile.', 'torqueharbor' ) );
			}
		}
		if ( $approved['amount_minor'] !== $pricing['gross_minor'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_estimate_amount', TQH_Guarded_Messages::tqh_get( 'The approved estimate amount does not match its lines.', 'torqueharbor' ) );
		}
		if ( TQH_Data::tqh_json( $checked ) !== TQH_Data::tqh_json( $pricing ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_estimate_snapshot', TQH_Guarded_Messages::tqh_get( 'The approved estimate does not match its exact calculated line and tax snapshot.', 'torqueharbor' ) );
		}
		if ( 0 < $pricing['gross_minor'] ) {
			TQH_Finance::tqh_append(
				$unit,
				$account,
				'charge',
				'debit',
				$pricing['gross_minor'],
				'estimate:' . $revision_id,
				$actor,
				array(
					'estimate_revision_id' => $revision_id,
					'estimate_revision'    => $revision,
					'approval'             => $approved['data']['approval'],
					'customer_snapshot'    => $approved['data']['customer_snapshot'],
					'lines'                => $checked,
				)
			);
		}
		$data['approved_estimates'][] = array(
			'estimate_id' => $estimate['id'],
			'revision_id' => $revision_id,
			'revision'    => $revision,
			'approval'    => $approved['data']['approval'],
		);
		$account                      = $unit->tqh_save_record(
			'financial_account',
			array(
				'id'   => $account_id,
				'data' => $data,
			),
			$account_revision
		);
		return TQH_Finance::tqh_finish( $unit, $account, $actor );
	}
}
