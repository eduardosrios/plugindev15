<?php
/**
 * Purely guarded cumulative financial fact reconciliation.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Converts authenticated cumulative/child facts into immutable ledger deltas.
 *
 * @since 1.0.0
 */
final class TQH_Payment_Facts {

	/**
	 * Reconciles one correlated object without adding repeated provider snapshots.
	 *
	 * Cumulative payment totals and sums of authenticated child refunds overlap.
	 * Their maximum is authoritative; adding both would refund the same money twice.
	 * Unquantified PayPal partial refunds and reversals remain review states.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded write unit.
	 * @param array            $account Actual financial account.
	 * @param array            $source Existing original financial intent.
	 * @param array            $operation Actual prepared action or original intent.
	 * @param array            $fact Authenticated, correlated safe provider fact.
	 * @param TQH_Actor        $actor Actual digest-bound provider identity.
	 * @return array Source operation with updated cumulative accounting.
	 */
	public static function tqh_reconcile( TQH_Unit_Of_Work $unit, array $account, array $source, array $operation, array $fact, TQH_Actor $actor ): array {
		$data   = $source['data'];
		$status = $fact['status'];
		$amount = TQH_Money::tqh_integer( $fact['amount'] );
		if ( $amount > $source['amount_minor'] || ! in_array( $status, array( 'checkout_pending', 'authorized', 'capture_pending', 'captured', 'released', 'refund_pending', 'refunded', 'partially_refunded', 'failed', 'reversed', 'unknown', 'review' ), true ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_payment_fact_amount', TQH_Guarded_Messages::tqh_get( 'The authenticated amount exceeds its original financial intent.', 'torqueharbor' ) );
		}
		$identity = TQH_Payment_Operations::tqh_object_code( $fact['provider'], $fact['account_scope'], $fact['object_type'], $fact['object_id'] );
		$rows     = $unit->tqh_find_records( 'payment_fact', array( 'code' => $identity ), 2, 0 );
		if ( 1 < count( $rows ) || ( 1 === count( $rows ) && $rows[0]['parent_id'] !== $source['id'] ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_payment_object_conflict', TQH_Guarded_Messages::tqh_get( 'This provider object belongs to another financial intent.', 'torqueharbor' ) );
		}
		$old      = array() === $rows ? array(
			'captured_minor' => 0,
			'refunded_minor' => 0,
		) : $rows[0]['data'];
		$captured = 0;
		$refunded = 0;
		if ( array_key_exists( 'captured_amount', $fact ) ) {
			$captured = TQH_Money::tqh_integer( $fact['captured_amount'] );
		} elseif ( in_array( $status, array( 'captured', 'partially_refunded', 'refunded' ), true ) && 'refund' !== $fact['object_type'] ) {
			$captured = $amount;
		}
		if ( array_key_exists( 'refunded_amount', $fact ) ) {
			$refunded = TQH_Money::tqh_integer( $fact['refunded_amount'] );
		} elseif ( 'refunded' === $status ) {
			$refunded = $amount;
		}
		if ( $captured > $source['amount_minor'] || $refunded > $source['amount_minor'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_payment_fact_limit', TQH_Guarded_Messages::tqh_get( 'The provider totals exceed the original amount.', 'torqueharbor' ) );
		}
		$captured = max( $old['captured_minor'], $captured );
		$refunded = max( $old['refunded_minor'], $refunded );
		if ( 'capture' === $fact['object_type'] ) {
			$data['capture_children_minor'] = TQH_Money::tqh_add( $data['capture_children_minor'] ?? 0, $captured - $old['captured_minor'] );
		} else {
			$data['capture_aggregate_minor'] = max( $data['capture_aggregate_minor'] ?? 0, $captured );
		}
		if ( 'refund' === $fact['object_type'] ) {
			$data['refund_children_minor'] = TQH_Money::tqh_add( $data['refund_children_minor'] ?? 0, $refunded - $old['refunded_minor'] );
		} else {
			$data['refund_aggregate_minor'] = max( $data['refund_aggregate_minor'] ?? 0, $refunded );
		}
		if ( 'capture' === $operation['data']['action'] && in_array( $status, array( 'captured', 'partially_refunded', 'refunded' ), true ) ) {
			$data['capture_verified_floor_minor'] = max( $data['capture_verified_floor_minor'] ?? 0, TQH_Money::tqh_add( $operation['data']['source_captured_minor'], $operation['amount_minor'] ) );
		}
		if ( 'refund' === $operation['data']['action'] && 'refund' === $fact['object_type'] && 'refunded' === $status ) {
			$data['refund_verified_floor_minor'] = max( $data['refund_verified_floor_minor'] ?? 0, TQH_Money::tqh_add( $operation['data']['source_refunded_minor'], $operation['amount_minor'] ) );
		}
		$new_captured = max( $data['capture_children_minor'] ?? 0, $data['capture_aggregate_minor'] ?? 0, $data['capture_verified_floor_minor'] ?? 0 );
		$new_refunded = max( $data['refund_children_minor'] ?? 0, $data['refund_aggregate_minor'] ?? 0, $data['refund_verified_floor_minor'] ?? 0 );
		if ( $new_captured > $source['amount_minor'] || $new_refunded > $new_captured ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_payment_reconciliation', TQH_Guarded_Messages::tqh_get( 'Reconcile the original captured amount before applying this refund.', 'torqueharbor' ) );
		}
		$audit = array(
			'operation_id'         => $source['id'],
			'provider_object_id'   => $fact['object_id'],
			'provider_object_type' => $fact['object_type'],
			'method'               => 'online',
		);
		if ( 'authorized' === $status ) {
			$data['authorization_object_id'] = $fact['object_id'];
		}
		if ( 'authorized' === $status && 'security' === $data['purpose'] && $amount > $data['authorized_minor'] ) {
			TQH_Finance::tqh_append( $unit, $account, 'security_authorization', 'credit', $amount - $data['authorized_minor'], 'online:' . $source['id'] . ':authorized:' . $amount, $actor, $audit, $fact['provider'], $fact['object_id'] );
			$data['authorized_minor'] = $amount;
		}
		if ( $new_captured > $data['captured_minor'] ) {
			$entry                       = TQH_Finance::tqh_append( $unit, $account, 'security' === $data['purpose'] ? 'security_cash' : 'payment', 'credit', $new_captured - $data['captured_minor'], 'online:' . $source['id'] . ':captured:' . $new_captured, $actor, $audit, $fact['provider'], $fact['object_id'] );
			$data['payment_entry_ids'][] = $entry['id'];
			$data['captured_minor']      = $new_captured;
		}
		$final_capture = in_array( $status, array( 'captured', 'partially_refunded', 'refunded' ), true ) && ( 'paypal' !== $fact['provider'] || 'capture' === $operation['data']['action'] || 'authorization' === $fact['object_type'] );
		if ( $final_capture ) {
			$data['capture_final'] = true;
		}
		$released = 'released' === $status || $final_capture ? $data['authorized_minor'] : min( $data['authorized_minor'], $new_captured );
		if ( 'security' === $data['purpose'] && $released > $data['released_minor'] ) {
			TQH_Finance::tqh_append( $unit, $account, 'security_release', 'debit', $released - $data['released_minor'], 'online:' . $source['id'] . ':released:' . $released, $actor, $audit, $fact['provider'], $fact['object_id'] );
			$data['released_minor'] = $released;
		}
		if ( $new_refunded > $data['refunded_minor'] ) {
			$delta = $new_refunded - $data['refunded_minor'];
			if ( 'security' === $data['purpose'] ) {
				if ( $delta > TQH_Finance::tqh_balance_in_unit( $unit, $account['id'] )['security_liability_minor'] ) {
					TQH_Domain_Exception::tqh_raise( 'tqh_payment_refund_liability', TQH_Guarded_Messages::tqh_get( 'The provider refund exceeds refundable security still held.', 'torqueharbor' ) );
				}
				TQH_Finance::tqh_append( $unit, $account, 'security_refund', 'debit', $delta, 'online:' . $source['id'] . ':refunded:' . $new_refunded, $actor, $audit, $fact['provider'], $fact['object_id'] );
			} else {
				self::tqh_refund_entries( $unit, $account, $source['id'], $data['payment_entry_ids'] ?? array(), $delta, $new_refunded, $actor, $audit, $fact );
			}
			$data['refunded_minor'] = $new_refunded;
		}
		$values = array(
			'parent_id'   => $source['id'],
			'code'        => $identity,
			'customer_id' => $account['customer_id'],
			'data'        => array(
				'captured_minor' => $captured,
				'refunded_minor' => $refunded,
			),
		);
		if ( array() !== $rows ) {
			$values['id'] = $rows[0]['id'];
		}
		$unit->tqh_save_record( 'payment_fact', $values, array() === $rows ? null : $rows[0]['revision'] );
		$source['data'] = $data;
		return $source;
	}

	/**
	 * Allocates actual refunds to remaining immutable original payment facts.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded write unit.
	 * @param array            $account Actual financial account.
	 * @param int              $source_id Original operation identifier.
	 * @param array            $payment_ids Actual original payment ledger IDs.
	 * @param int              $amount Positive new refund delta.
	 * @param int              $cumulative New cumulative provider refund amount.
	 * @param TQH_Actor        $actor Digest-bound provider actor.
	 * @param array            $audit Safe immutable audit details.
	 * @param array            $fact Actual authenticated provider fact.
	 */
	private static function tqh_refund_entries( TQH_Unit_Of_Work $unit, array $account, int $source_id, array $payment_ids, int $amount, int $cumulative, TQH_Actor $actor, array $audit, array $fact ): void {
		$available = array();
		$entries   = TQH_Finance::tqh_entries( $unit, $account['id'] );
		foreach ( $entries as $entry ) {
			if ( 'payment' === $entry['kind'] && in_array( $entry['id'], $payment_ids, true ) ) {
				$available[ $entry['id'] ] = $entry['amount_minor'];
			}
		}
		foreach ( $entries as $entry ) {
			if ( 'refund' === $entry['kind'] && isset( $available[ $entry['data']['payment_entry_id'] ?? 0 ] ) ) {
				$available[ $entry['data']['payment_entry_id'] ] -= $entry['amount_minor'];
			}
		}
		foreach ( $available as $id => $remaining ) {
			$part = min( $amount, max( 0, $remaining ) );
			if ( 0 < $part ) {
				$audit['payment_entry_id'] = $id;
				TQH_Finance::tqh_append( $unit, $account, 'refund', 'debit', $part, 'online:' . $source_id . ':refunded:' . $cumulative . ':entry:' . $id, $actor, $audit, $fact['provider'], $fact['object_id'] );
				$amount -= $part;
			}
		}
		if ( 0 !== $amount ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_payment_refund_original', TQH_Guarded_Messages::tqh_get( 'This original payment was already refunded or cannot be reconciled.', 'torqueharbor' ) );
		}
	}
}
