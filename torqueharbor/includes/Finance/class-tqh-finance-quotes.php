<?php
/**
 * Audited replacement of a real target's immutable quoted charge basis.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Records exact signed line revisions while retaining actual paid/refund facts.
 *
 * @since 1.0.0
 */
final class TQH_Finance_Quotes {

	/**
	 * Replaces quoted charges only within the actual producer's existing unit.
	 *
	 * Equal-gross revisions still retain changed lines and taxes. The insert-only
	 * financial_revision stores those exact signed facts; a nonzero gross change
	 * also appends its actual net ledger adjustment. No fictitious money is added.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded producer transaction.
	 * @param int              $account_id Actual existing financial account.
	 * @param int              $account_revision Exact current financial account revision.
	 * @param int              $quote_id Actual new issued/consumed quote identifier.
	 * @param int              $quote_revision Exact current new quote revision at this call.
	 * @param TQH_Actor        $actor Actual authorized owner or financial manager.
	 * @return array Reconciled account state after the explicit immutable revision.
	 */
	public static function tqh_replace_in_unit( TQH_Unit_Of_Work $unit, int $account_id, int $account_revision, int $quote_id, int $quote_revision, TQH_Actor $actor ): array {
		$account = $unit->tqh_get_record( 'financial_account', TQH_Finance::tqh_positive( $account_id ) );
		TQH_Data::tqh_require( null !== $account && 0 === $account['archived'] && in_array( $account['data']['target_type'] ?? '', array( 'booking', 'rental', 'assessment_request' ), true ) );
		$target           = $unit->tqh_get_record( $account['data']['target_type'], $account['parent_id'] );
		$producer_manager = ( 'booking' === $account['data']['target_type'] && ( $actor->tqh_can( 'tqh_manage_bookings' ) || ( null !== $target && class_exists( 'TQH_Access', false ) && TQH_Access::tqh_staff_booking( $unit, $target, $actor ) ) ) ) || ( 'rental' === $account['data']['target_type'] && $actor->tqh_can( 'tqh_manage_rentals' ) );
		$producer_manager = $producer_manager && null !== $target && 0 === $target['archived'] && 'scheduled' === $target['status'] && true === ( $target['data']['rescheduling'] ?? false ) && ( $target['data']['financial_account_id'] ?? 0 ) === $account_id;
		if ( ! $producer_manager ) {
			$account = TQH_Finance::tqh_access( $unit, $account_id, $actor );
		}
		$quote = $unit->tqh_get_record( 'quote', $quote_id );
		if ( $account['revision'] !== $account_revision || null === $target || null === $quote || 0 !== $target['archived'] || 0 !== $quote['archived'] || $quote['revision'] !== $quote_revision || ! in_array( $quote['status'], array( 'issued', 'consumed' ), true ) || $quote['currency'] !== $account['currency'] || $quote['customer_id'] !== $account['customer_id'] || $quote['vehicle_id'] !== $account['vehicle_id'] || $target['customer_id'] !== $account['customer_id'] || $target['vehicle_id'] !== $account['vehicle_id'] || $target['currency'] !== $account['currency'] || ( $target['data']['quote_id'] ?? null ) !== $quote_id || $target['amount_minor'] !== $quote['data']['pricing']['known_charges']['gross_minor'] || $target['start_at'] !== $quote['start_at'] || $target['end_at'] !== $quote['end_at'] || $target['location_id'] !== $quote['location_id'] || ( $target['data']['service_id'] ?? null ) !== $quote['data']['selection']['service_id'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_requote', TQH_Guarded_Messages::tqh_get( 'The replacement quote does not match the actual current financial target.', 'torqueharbor' ) );
		}
		if ( 'issued' === $quote['status'] ) {
			TQH_Quotes::tqh_assert_current( $unit, $quote_id, $quote_revision, $actor );
		} elseif ( ( $quote['data']['consumption']['type'] ?? null ) !== $account['data']['target_type'] || ( $quote['data']['consumption']['id'] ?? null ) !== $target['id'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_requote_consumption', TQH_Guarded_Messages::tqh_get( 'The replacement quote was not consumed by this actual target.', 'torqueharbor' ) );
		}
		$service = $unit->tqh_get_record( 'service', $quote['data']['selection']['service_id'] );
		$mode    = $account['data']['mode'];
		if ( null === $service || $mode !== $service['data']['mode'] || ( 'booking' === $account['data']['target_type'] && ( $target['data']['mode'] ?? null ) !== $mode ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_requote_mode', TQH_Guarded_Messages::tqh_get( 'A financial quote replacement cannot change booking mode or currency.', 'torqueharbor' ) );
		}
		if ( $quote_id === $account['data']['quote_id'] ) {
			return array(
				'id'       => $account_id,
				'revision' => $account_revision,
				'balance'  => TQH_Finance::tqh_balance_in_unit( $unit, $account_id ),
			);
		}
		$old     = $account['data']['pricing']['known_charges'];
		$new     = $quote['data']['pricing']['known_charges'];
		$balance = TQH_Finance::tqh_balance_in_unit( $unit, $account_id );
		if ( $old['gross_minor'] > $balance['charges_minor'] && $old['gross_minor'] - $balance['charges_minor'] > $new['gross_minor'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_requote_credit', TQH_Guarded_Messages::tqh_get( 'Review existing manual charge reductions before applying this lower quote.', 'torqueharbor' ) );
		}
		if ( 0 < $balance['entitlement_covered_minor'] ) {
			TQH_Data::tqh_require( TQH_Finance_Packages::tqh_service_net( $account['data']['pricing'] ) === TQH_Finance_Packages::tqh_service_net( $quote['data']['pricing'] ) );
		}
		$increases = $new['gross_minor'] >= $old['gross_minor'];
		$delta     = $increases ? $new['gross_minor'] - $old['gross_minor'] : $old['gross_minor'] - $new['gross_minor'];
		if ( $increases ) {
			TQH_Money::tqh_add( TQH_Money::tqh_add( $balance['charges_minor'], $delta ), $balance['tip_minor'] );
		}
		$lines = array();
		foreach ( array(
			'credit' => $old['lines'],
			'debit'  => $new['lines'],
		) as $direction => $basis ) {
			foreach ( $basis as $line ) {
				$line['direction'] = $direction;
				$lines[]           = $line;
			}
		}
		$audit           = array(
			'old_quote_id'       => $account['data']['quote_id'],
			'new_quote_id'       => $quote_id,
			'new_quote_revision' => $quote_revision,
			'account_revision'   => $account_revision,
			'target_type'        => $account['data']['target_type'],
			'target_id'          => $target['id'],
			'target_revision'    => $target['revision'],
			'lines'              => $lines,
			'actor_user_id'      => $actor->tqh_user_id(),
			'actor_digest'       => $actor->tqh_identity(),
			'time'               => gmdate( 'Y-m-d H:i:s' ),
		);
		$audit['digest'] = TQH_Financial_State::tqh_digest( $audit );
		$revision        = $unit->tqh_save_record(
			'financial_revision',
			array(
				'parent_id'    => $account_id,
				'customer_id'  => $account['customer_id'],
				'vehicle_id'   => $account['vehicle_id'],
				'currency'     => $account['currency'],
				'amount_minor' => $delta,
				'status'       => 'issued',
				'data'         => $audit,
			)
		);
		if ( 0 < $delta ) {
			TQH_Finance::tqh_append(
				$unit,
				$account,
				'adjustment',
				$increases ? 'debit' : 'credit',
				$delta,
				'quote-revision:' . $revision['id'],
				$actor,
				array(
					'financial_revision_id' => $revision['id'],
					'old_quote_id'          => $account['data']['quote_id'],
					'new_quote_id'          => $quote_id,
				)
			);
		}
		$data                          = $account['data'];
		$data['financial_revisions'][] = $revision['id'];
		$data['quote_id']              = $quote_id;
		$data['quote_revision']        = $quote_revision;
		$data['target_revision']       = $target['revision'];
		$data['service_id']            = $service['id'];
		$data['pricing']               = $quote['data']['pricing'];
		$data['agreement']             = $quote['data']['agreement'];
		$data['prepayment_minor']      = 'percent' === $data['policy']['prepayment_kind'] ? TQH_Money::tqh_mul_div_half_up( $new['gross_minor'], $data['policy']['prepayment_value'], 10000 ) : min( $data['policy']['prepayment_value'], $new['gross_minor'] );
		$account                       = $unit->tqh_save_record(
			'financial_account',
			array(
				'id'          => $account_id,
				'data'        => $data,
				'location_id' => $target['location_id'],
			),
			$account_revision
		);
		return TQH_Finance::tqh_finish( $unit, $account, $actor );
	}
}
