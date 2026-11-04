<?php
/**
 * Exact financial state derived from immutable ledger facts.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Separates revenue settlement, gratuity, cash liability and authorization.
 *
 * @since 1.0.0
 */
final class TQH_Financial_State {
	/**
	 * Computes an immutable canonical financial snapshot digest without callbacks.
	 *
	 * @since 1.0.0
	 * @param array $snapshot Validated scalar financial snapshot.
	 * @return string Stable canonical JSON SHA256 digest.
	 */
	public static function tqh_digest( array $snapshot ): string {
		return hash( 'sha256', TQH_Data::tqh_json( $snapshot ) );
	}
	/**
	 * Reconciles trusted ledger entries without changing any paid fact.
	 *
	 * Direction is interpreted within its explicitly named bucket. Authorizations
	 * do not count as cash, payments or revenue. Retained cash security is paired
	 * with a separate payment transfer by the guarded command, never counted twice.
	 *
	 * @since 1.0.0
	 * @param array $account Current financial account and immutable policy.
	 * @param array $entries Complete ordered ledger facts for that account.
	 * @return array Exact charged/paid/due and security balances in ISO minor units.
	 * @throws TQH_Domain_Exception When a ledger is inconsistent or exceeds bounds.
	 */
	public static function tqh_balance( array $account, array $entries ): array {
		$currency = $account['currency'];
		$exponent = TQH_Pricing::tqh_known_currency_exponent( $currency );
		if ( null === $exponent ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_currency', TQH_Guarded_Messages::tqh_get( 'The financial currency is unsupported.', 'torqueharbor' ) );
		}
		$totals = array(
			'charges_minor'              => 0,
			'tip_minor'                  => 0,
			'payments_minor'             => 0,
			'refunds_minor'              => 0,
			'entitlement_applied_minor'  => 0,
			'entitlement_restored_minor' => 0,
			'security_received_minor'    => 0,
			'security_refunded_minor'    => 0,
			'security_retained_minor'    => 0,
			'security_authorized_minor'  => 0,
			'security_released_minor'    => 0,
		);
		foreach ( $entries as $entry ) {
			if ( $entry['record_id'] !== $account['id'] || $entry['currency'] !== $currency || ! in_array( $entry['direction'], array( 'debit', 'credit' ), true ) || ! is_int( $entry['amount_minor'] ) || 1 > $entry['amount_minor'] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_finance_ledger', TQH_Guarded_Messages::tqh_get( 'Financial facts do not reconcile to this account.', 'torqueharbor' ) );
			}
			$amount = TQH_Money::tqh_integer( $entry['amount_minor'] );
			$kind   = $entry['kind'];
			if ( in_array( $kind, array( 'charge', 'adjustment' ), true ) ) {
				if ( 'debit' === $entry['direction'] ) {
					$totals['charges_minor'] = TQH_Money::tqh_add( $totals['charges_minor'], $amount );
				} elseif ( $totals['charges_minor'] >= $amount ) {
					$totals['charges_minor'] -= $amount;
				} else {
					TQH_Domain_Exception::tqh_raise( 'tqh_finance_credit', TQH_Guarded_Messages::tqh_get( 'A charge credit exceeds the current authorized charges.', 'torqueharbor' ) );
				}
				continue;
			}
			$map = array(
				'tip'                    => array( 'tip_minor', 'debit' ),
				'payment'                => array( 'payments_minor', 'credit' ),
				'refund'                 => array( 'refunds_minor', 'debit' ),
				'entitlement'            => array( 'entitlement_applied_minor', 'credit' ),
				'entitlement_restore'    => array( 'entitlement_restored_minor', 'debit' ),
				'security_cash'          => array( 'security_received_minor', 'credit' ),
				'security_refund'        => array( 'security_refunded_minor', 'debit' ),
				'security_retained'      => array( 'security_retained_minor', 'debit' ),
				'security_authorization' => array( 'security_authorized_minor', 'credit' ),
				'security_release'       => array( 'security_released_minor', 'debit' ),
			);
			if ( ! isset( $map[ $kind ] ) || $entry['direction'] !== $map[ $kind ][1] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_finance_kind', TQH_Guarded_Messages::tqh_get( 'A financial fact has an unsupported kind or direction.', 'torqueharbor' ) );
			}
			$key            = $map[ $kind ][0];
			$totals[ $key ] = TQH_Money::tqh_add( $totals[ $key ], $amount );
		}
		$security_out = TQH_Money::tqh_add( $totals['security_refunded_minor'], $totals['security_retained_minor'] );
		if ( $totals['refunds_minor'] > $totals['payments_minor'] || $security_out > $totals['security_received_minor'] || $totals['security_released_minor'] > $totals['security_authorized_minor'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_balance', TQH_Guarded_Messages::tqh_get( 'Refunds, security or authorizations exceed their original facts.', 'torqueharbor' ) );
		}
		TQH_Data::tqh_require( $totals['entitlement_restored_minor'] <= $totals['entitlement_applied_minor'] );
		$covered = $totals['entitlement_applied_minor'] - $totals['entitlement_restored_minor'];
		TQH_Data::tqh_require( $covered <= $totals['charges_minor'] );
		$charged    = TQH_Money::tqh_add( $totals['charges_minor'], $totals['tip_minor'] );
		$paid       = $totals['payments_minor'] - $totals['refunds_minor'];
		$prepayment = $account['data']['prepayment_minor'];
		return array_merge(
			array(
				'account_id' => $account['id'],
				'currency'   => $currency,
				'exponent'   => $exponent,
			),
			$totals,
			array(
				'total_minor'                  => $charged,
				'paid_minor'                   => $paid,
				'entitlement_covered_minor'    => $covered,
				'due_minor'                    => max( 0, $charged - $covered - $paid ),
				'credit_minor'                 => max( 0, $paid - ( $charged - $covered ) ),
				'prepayment_minor'             => $prepayment,
				'prepayment_due_minor'         => max( 0, min( $prepayment, $charged ) - $covered - $paid ),
				'security_liability_minor'     => $totals['security_received_minor'] - $security_out,
				'security_authorization_minor' => $totals['security_authorized_minor'] - $totals['security_released_minor'],
				'payment_mode'                 => $account['data']['policy']['payment_mode'],
			)
		);
	}

	/**
	 * Validates the exact server-selected payment policy before opening an account.
	 *
	 * @since 1.0.0
	 * @param array $policy Typed payment mode, prepayment kind/value and optional tip.
	 * @param int   $service_total Authoritative known service gross, excluding security/tip.
	 * @return array Validated policy and exact prepayment amount.
	 * @throws TQH_Domain_Exception When policy values are invalid.
	 */
	public static function tqh_policy( array $policy, int $service_total ): array {
		$keys = array( 'payment_mode', 'prepayment_kind', 'prepayment_value', 'tip_minor' );
		if ( count( $keys ) !== count( $policy ) || array_diff( array_keys( $policy ), $keys ) || ! in_array( $policy['payment_mode'] ?? null, array( 'offline', 'online' ), true ) || ! in_array( $policy['prepayment_kind'] ?? null, array( 'none', 'fixed', 'percent' ), true ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_policy', TQH_Guarded_Messages::tqh_get( 'Choose a valid payment and prepayment policy.', 'torqueharbor' ) );
		}
		$value = TQH_Money::tqh_integer( $policy['prepayment_value'] );
		TQH_Money::tqh_integer( $policy['tip_minor'] );
		if ( ( 'none' === $policy['prepayment_kind'] && 0 !== $value ) || ( 'fixed' === $policy['prepayment_kind'] && $value > $service_total ) || ( 'percent' === $policy['prepayment_kind'] && 10000 < $value ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_prepayment', TQH_Guarded_Messages::tqh_get( 'Prepayment must stay within the selected service total or one hundred percent.', 'torqueharbor' ) );
		}
		$prepayment = 'percent' === $policy['prepayment_kind'] ? TQH_Money::tqh_mul_div_half_up( $service_total, $value, 10000 ) : $value;
		TQH_Money::tqh_add( $service_total, $policy['tip_minor'] );
		return array(
			'policy'           => $policy,
			'prepayment_minor' => $prepayment,
		);
	}
}
