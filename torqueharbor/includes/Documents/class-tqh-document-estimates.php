<?php
/**
 * Real issued repair proposal snapshots without fabricated charges or payments.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Copies a genuine immutable D07 proposal into a separately numbered document.
 *
 * @since 1.0.0
 */
final class TQH_Document_Estimates {

	/**
	 * Lists current genuine proposals for one actual financial account.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing consistent read unit.
	 * @param array            $account Actual authorized account.
	 * @return array Current issued, approved or rejected revisions in stable ID order.
	 */
	public static function tqh_choices_in_unit( TQH_Unit_Of_Work $unit, array $account ): array {
		$choices = array();
		$offset  = 0;
		do {
			$rows = $unit->tqh_find_records(
				'estimate_revision',
				array(
					'customer_id' => $account['customer_id'],
					'vehicle_id'  => $account['vehicle_id'],
				),
				500,
				$offset
			);
			foreach ( $rows as $row ) {
				if ( ( $row['data']['account_id'] ?? 0 ) !== $account['id'] || $row['currency'] !== $account['currency'] || ! in_array( $row['status'], array( 'issued', 'approved', 'rejected' ), true ) ) {
					continue;
				}
				$estimate = $unit->tqh_get_record( 'estimate', $row['parent_id'] );
				if ( null !== $estimate && ( $estimate['data']['current_revision_id'] ?? 0 ) === $row['id'] ) {
					$choices[] = $row;
				}
			}
			$count   = count( $rows );
			$offset += $count;
		} while ( 500 === $count );
		return $choices;
	}

	/**
	 * Handles a manager's explicit real proposal document action.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded write unit.
	 * @param array            $payload Account/current revision, proposal/current revision and correction.
	 * @param TQH_Actor        $actor Actual financial manager.
	 * @return array Real immutable issued identity, with no ledger mutation.
	 */
	public static function tqh_issue( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Finance::tqh_shape( $payload, array( 'account_id', 'revision', 'estimate_revision_id', 'estimate_revision', 'corrects', 'note' ) );
		return self::tqh_issue_in_unit( $unit, TQH_Finance::tqh_positive( $payload['account_id'] ), TQH_Finance::tqh_positive( $payload['revision'] ), TQH_Finance::tqh_positive( $payload['estimate_revision_id'] ), TQH_Finance::tqh_positive( $payload['estimate_revision'] ), $actor, TQH_Money::tqh_integer( $payload['corrects'], PHP_INT_MAX ), TQH_Finance::tqh_text( $payload['note'], 2000 ) );
	}

	/**
	 * Issues the current actual repair proposal, never its account's prior charges.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded write unit.
	 * @param int              $account_id Actual existing financial account.
	 * @param int              $account_revision Current account revision.
	 * @param int              $estimate_revision_id Actual D07 proposal revision.
	 * @param int              $estimate_revision Current immutable content/decision revision.
	 * @param TQH_Actor        $actor Actual issuing financial manager.
	 * @param int              $corrects Optional. Actual prior proposal document. Default zero.
	 * @param string           $note Optional. Required correction reason when correcting. Default empty.
	 * @return array Actual sequential issued identity or the same original proposal document.
	 */
	public static function tqh_issue_in_unit( TQH_Unit_Of_Work $unit, int $account_id, int $account_revision, int $estimate_revision_id, int $estimate_revision, TQH_Actor $actor, int $corrects = 0, string $note = '' ): array {
		$corrects = TQH_Money::tqh_integer( $corrects, PHP_INT_MAX );
		$note     = TQH_Finance::tqh_text( $note, 2000, 0 < $corrects );
		$account  = TQH_Finance::tqh_for_update(
			$unit,
			array(
				'account_id' => $account_id,
				'revision'   => $account_revision,
			),
			$actor
		);
		$row      = $unit->tqh_get_record( 'estimate_revision', TQH_Finance::tqh_positive( $estimate_revision_id ) );
		$data     = null === $row ? array() : $row['data'];
		$estimate = null === $row ? null : $unit->tqh_get_record( 'estimate', $row['parent_id'] );
		$job      = null === $estimate ? null : $unit->tqh_get_record( 'work_order', $estimate['parent_id'] );
		$target   = $unit->tqh_get_record( $account['data']['target_type'], $account['parent_id'] );
		if ( null !== $job && null !== $target && ( $job['parent_id'] !== $target['id'] || ( $target['data']['financial_account_id'] ?? 0 ) !== $account['id'] || $job['currency'] !== $account['currency'] || 0 !== $row['archived'] || 0 !== $estimate['archived'] || 0 !== $job['archived'] || 0 !== $target['archived'] || ( $data['assessment_request_id'] ?? null ) !== ( 'assessment_request' === $account['data']['target_type'] ? $target['id'] : 0 ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_document_estimate_source', TQH_Guarded_Messages::tqh_get( 'The repair proposal is not linked to this actual current financial source.', 'torqueharbor' ) );
		}
		if ( null === $row || null === $estimate || null === $job || null === $target || $row['revision'] !== $estimate_revision || ! in_array( $row['status'], array( 'issued', 'approved', 'rejected' ), true ) || ! in_array( $account['data']['target_type'], array( 'booking', 'assessment_request' ), true ) || ( $estimate['data']['current_revision_id'] ?? 0 ) !== $row['id'] || $row['customer_id'] !== $account['customer_id'] || $row['vehicle_id'] !== $account['vehicle_id'] || $row['currency'] !== $account['currency'] || ( $data['account_id'] ?? 0 ) !== $account['id'] || ( $data['work_order_id'] ?? 0 ) !== $job['id'] || ( $data['target_type'] ?? '' ) !== $account['data']['target_type'] || ( $data['target_id'] ?? 0 ) !== $target['id'] || ( $job['data']['financial_account_id'] ?? 0 ) !== $account['id'] || ( $job['data']['source_type'] ?? '' ) !== $account['data']['target_type'] || ( $job['data']['source_id'] ?? 0 ) !== $target['id'] || ( $job['data']['plan_digest'] ?? '' ) !== ( $data['plan_digest'] ?? null ) || ! is_string( $data['plan_digest'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $data['plan_digest'] ) || $job['customer_id'] !== $account['customer_id'] || $job['vehicle_id'] !== $account['vehicle_id'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_document_estimate_binding', TQH_Guarded_Messages::tqh_get( 'Choose a current repair proposal belonging to this actual job and financial account.', 'torqueharbor' ) );
		}
		$exponent = TQH_Pricing::tqh_known_currency_exponent( $account['currency'] );
		if ( 'approved' === $row['status'] ) {
			$approval = $data['approval'] ?? null;
			if ( ( $estimate['data']['approved_revision_id'] ?? 0 ) !== $row['id'] || ( $job['data']['approved_estimate_revision_id'] ?? 0 ) !== $row['id'] || ! is_array( $approval ) || ! is_string( $approval['actor_digest'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $approval['actor_digest'] ) || ! is_string( $approval['time'] ?? null ) || TQH_Data::tqh_date( $approval['time'] ) !== $approval['time'] || ( $approval['agreement_revision'] ?? null ) !== ( $data['agreement_revision'] ?? null ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_document_estimate_approval', TQH_Guarded_Messages::tqh_get( 'The approved document requires its actual verified current repair decision.', 'torqueharbor' ) );
			}
		}
		$pricing = $data['pricing'] ?? null;
		if ( null === $exponent || ! is_array( $pricing ) || ! is_array( $pricing['lines'] ?? null ) || array() === $pricing['lines'] || ! is_array( $data['customer_snapshot'] ?? null ) || ! is_array( $data['vehicle_snapshot'] ?? null ) || ! is_string( $data['issued_at'] ?? null ) || TQH_Data::tqh_date( $data['issued_at'] ) !== $data['issued_at'] || ! is_string( $data['agreement_text'] ?? null ) || ! is_int( $data['agreement_revision'] ?? null ) || 1 > $data['agreement_revision'] || ! is_int( $data['sequence'] ?? null ) || 1 > $data['sequence'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_document_estimate_snapshot', TQH_Guarded_Messages::tqh_get( 'The actual proposal snapshot is incomplete or invalid.', 'torqueharbor' ) );
		}
		$inputs = array();
		foreach ( $pricing['lines'] as $line ) {
			$input                 = $line;
			$input['amount_minor'] = $line['subtotal_minor'];
			unset( $input['subtotal_minor'], $input['net_minor'], $input['tax_minor'], $input['gross_minor'] );
			foreach ( $input['taxes'] as &$tax ) {
				unset( $tax['amount_minor'] );
			}
			unset( $tax );
			$inputs[] = $input;
		}
		$checked = TQH_Quote_Math::tqh_totals( $inputs );
		if ( $checked['gross_minor'] !== $row['amount_minor'] || TQH_Financial_State::tqh_digest( $checked ) !== TQH_Financial_State::tqh_digest( $pricing ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_document_estimate_totals', TQH_Guarded_Messages::tqh_get( 'The repair proposal totals do not match its immutable line and tax snapshot.', 'torqueharbor' ) );
		}
		$seller = TQH_Documents::tqh_seller_snapshot();
		if ( '' === ( $seller['seller_name'] ?? '' ) || '' === ( $seller['seller_address'] ?? '' ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_document_setup', TQH_Guarded_Messages::tqh_get( 'Complete the seller identity in Settings before issuing a document.', 'torqueharbor' ) );
		}
		$previous = 0 < $corrects ? $unit->tqh_get_document( $corrects ) : null;
		if ( 0 < $corrects && ( null === $previous || $previous['record_id'] !== $account['id'] || 'estimate' !== $previous['kind'] || 'proposed_repair' !== ( $previous['snapshot']['document_scope'] ?? '' ) || $previous['snapshot']['estimate']['id'] !== $estimate['id'] || '' === TQH_Finance::tqh_text( $note, 2000, true ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_document_estimate_correction', TQH_Guarded_Messages::tqh_get( 'A proposal correction must reference its own issued estimate document and explain the change.', 'torqueharbor' ) );
		}
		if ( 0 === $corrects ) {
			$offset = 0;
			do {
				$documents = $unit->tqh_find_documents( $account['id'], 500, $offset );
				foreach ( $documents as $document ) {
					if ( 'proposed_repair' === ( $document['snapshot']['document_scope'] ?? '' ) && ( $document['snapshot']['estimate']['revision_id'] ?? 0 ) === $row['id'] ) {
						return array_intersect_key( $document, array_flip( array( 'id', 'number', 'kind', 'revision' ) ) );
					}
				}
				$count   = count( $documents );
				$offset += $count;
			} while ( 500 === $count );
		}
		$lines = $checked['lines'];
		foreach ( $lines as &$line ) {
			$line['id']        = 'estimate:' . $row['id'] . ':' . $line['id'];
			$line['direction'] = 'debit';
		}
		unset( $line );
		$customer                   = array_replace(
			array(
				'id'              => $row['customer_id'],
				'name'            => '',
				'email'           => '',
				'phone'           => '',
				'company'         => '',
				'billing_address' => '',
			),
			array_intersect_key( $data['customer_snapshot'], array_flip( array( 'name', 'email', 'phone', 'company', 'billing_address' ) ) )
		);
		$vehicle                    = array_replace(
			array(
				'id'    => $row['vehicle_id'],
				'label' => '',
				'plate' => '',
				'vin'   => '',
				'make'  => '',
				'model' => '',
				'year'  => '',
			),
			array_intersect_key( $data['vehicle_snapshot'], array_flip( array( 'label', 'plate', 'vin', 'make', 'model', 'year' ) ) )
		);
		$snapshot                   = array(
			'version'            => 1,
			'document_scope'     => 'proposed_repair',
			'account_id'         => $account['id'],
			'account_revision'   => $account['revision'],
			'target'             => array_intersect_key( $target, array_flip( array( 'id', 'revision', 'label', 'start_at', 'end_at' ) ) ),
			'seller'             => $seller,
			'customer'           => $customer,
			'vehicle'            => $vehicle,
			'currency'           => $account['currency'],
			'exponent'           => $exponent,
			'charge_lines'       => $lines,
			'pricing'            => array(
				'state'         => 'estimate_proposed',
				'known_charges' => $checked,
				'rental_terms'  => null,
			),
			'agreement'          => array(
				'text'     => $data['agreement_text'],
				'revision' => $data['agreement_revision'],
				'accepted' => 'approved' === $row['status'],
			),
			'approved_estimates' => array(),
			'balance'            => array( 'estimated_total_minor' => $checked['gross_minor'] ),
			'estimate'           => array(
				'id'          => $estimate['id'],
				'revision_id' => $row['id'],
				'revision'    => $row['revision'],
				'sequence'    => $data['sequence'],
				'status'      => $row['status'],
				'issued_at'   => $data['issued_at'],
				'plan_digest' => $data['plan_digest'],
				'approval'    => $data['approval'] ?? null,
			),
			'corrects'           => $corrects,
			'correction_number'  => null === $previous ? '' : $previous['number'],
			'note'               => $note,
			'issuer_user_id'     => $actor->tqh_user_id(),
			'issuer_digest'      => $actor->tqh_identity(),
		);
		$snapshot['target']['type'] = $account['data']['target_type'];
		$snapshot['digest']         = TQH_Financial_State::tqh_digest( $snapshot );
		$document                   = $unit->tqh_issue_document(
			array(
				'record_id'   => $account['id'],
				'kind'        => 'estimate',
				'currency'    => $account['currency'],
				'total_minor' => $checked['gross_minor'],
				'revision'    => null === $previous ? 1 : $previous['revision'] + 1,
				'snapshot'    => $snapshot,
			)
		);
		$unit->tqh_enqueue(
			'document.issued',
			array(
				'version'     => 1,
				'document_id' => $document['id'],
				'account_id'  => $account['id'],
				'customer_id' => $account['customer_id'],
			),
			'document:' . $document['id']
		);
		return array_intersect_key( $document, array_flip( array( 'id', 'number', 'kind', 'revision' ) ) );
	}
}
