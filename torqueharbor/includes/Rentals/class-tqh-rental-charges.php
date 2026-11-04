<?php
/**
 * Actual return charge review and explicit authorized financial application.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Never prevents physical return merely because a charge requires review.
 *
 * @since 1.0.0
 */
final class TQH_Rental_Charges {

	/**
	 * Calculates known late/distance charges using immutable rental conditions.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current same-unit reader.
	 * @param array            $rental Actual rental being returned.
	 * @param array            $pickup Actual immutable pickup inspection.
	 * @param array            $returned Actual immutable return inspection.
	 * @return array Pending exact amounts, or an explicit unresolved manual review.
	 */
	public static function tqh_preview( TQH_Unit_Of_Work $unit, array $rental, array $pickup, array $returned ): array {
		try {
			$account = TQH_Rental_Values::tqh_active( $unit, 'financial_account', $rental['data']['financial_account_id'] );
			TQH_Data::tqh_require( 'rental' === $account['data']['target_type'] && $account['parent_id'] === $rental['id'] && $account['customer_id'] === $rental['customer_id'] && $account['vehicle_id'] === $rental['vehicle_id'] && $account['currency'] === $rental['currency'] );
			$policy = TQH_Rental_Policy::tqh_validate( $rental['data']['policy'] );
			$terms  = $account['data']['pricing']['rental_terms'] ?? null;
			TQH_Data::tqh_require( is_array( $terms ) && $pickup['parent_id'] === $rental['id'] && $returned['parent_id'] === $rental['id'] && 'pickup' === $pickup['code'] && 'return' === $returned['code'] );
			$expected     = TQH_Catalog_Selection::tqh_instant( $rental['end_at'] )->getTimestamp();
			$actual       = TQH_Catalog_Selection::tqh_instant( $returned['start_at'] )->getTimestamp();
			$grace        = TQH_Rental_Values::tqh_integer( $terms['grace_seconds'] ?? null, 0, 86400 );
			$late_seconds = max( 0, $actual - $expected - $grace );
			$periods      = intdiv( $late_seconds, $policy['late_period_seconds'] ) + ( 0 < $late_seconds % $policy['late_period_seconds'] ? 1 : 0 );
			TQH_Data::tqh_require( 0 === $policy['late_amount_minor'] || $policy['late_currency'] === $rental['currency'] );
			$late = TQH_Money::tqh_multiply( $policy['late_amount_minor'], $periods );
			TQH_Data::tqh_require( $returned['quantity'] >= $pickup['quantity'] && ( $returned['data']['odometer_unit'] ?? null ) === ( $pickup['data']['odometer_unit'] ?? null ) );
			$distance = $returned['quantity'] - $pickup['quantity'];
			$included = TQH_Money::tqh_multiply( TQH_Rental_Values::tqh_integer( $terms['included_distance'] ?? null ), 1000, PHP_INT_MAX );
			$rate     = TQH_Rental_Values::tqh_integer( $terms['excess_distance_minor'] ?? null, 0, TQH_Money::TQH_MAX_AMOUNT );
			TQH_Data::tqh_require( 0 === $rate || ( $pickup['data']['odometer_unit'] ?? null ) === ( $terms['distance_unit'] ?? null ) );
			$excess  = max( 0, $distance - $included );
			$mileage = TQH_Money::tqh_mul_div_half_up( $rate, $excess, 1000 );
			TQH_Money::tqh_add( $late, $mileage );
			$tax_line = self::tqh_tax_line( $account, $policy['late_tax_treatment'] );
			$tax      = array(
				'tax_mode' => 'exclusive',
				'taxes'    => array(),
			);
			foreach ( $account['data']['pricing']['known_charges']['lines'] as $line ) {
				if ( $tax_line === $line['id'] ) {
					$tax = $line;
				}
			}
			$totals = array();
			foreach ( array(
				'late'    => $late,
				'mileage' => $mileage,
			) as $kind => $amount ) {
				$totals[ $kind ] = TQH_Quote_Math::tqh_totals(
					array(
						array(
							'id'                => 'rental:return:' . $kind,
							'label'             => $kind,
							'amount_minor'      => $amount,
							'discount_minor'    => 0,
							'discount_eligible' => false,
							'tax_mode'          => $tax['tax_mode'],
							'taxes'             => $tax['taxes'],
						),
					)
				);
			}
			TQH_Money::tqh_add( $totals['late']['gross_minor'], $totals['mileage']['gross_minor'] );
			return array(
				'state'                  => 'pending',
				'inspection_id'          => $returned['id'],
				'inspection_revision'    => $returned['revision'],
				'late_seconds'           => $late_seconds,
				'late_periods'           => $periods,
				'late_minor'             => $late,
				'distance_milli'         => $distance,
				'excess_distance_milli'  => $excess,
				'mileage_minor'          => $mileage,
				'totals'                 => $totals,
				'currency'               => $rental['currency'],
				'tax_source_line_id'     => $tax_line,
				'damage_review_required' => array() !== $returned['data']['damage'],
			);
		} catch ( TQH_Domain_Exception $error ) {
			return array(
				'state'               => 'manual_review',
				'inspection_id'       => $returned['id'],
				'inspection_revision' => $returned['revision'],
				'currency'            => $rental['currency'],
				'reason'              => 'return_charge_calculation_requires_review',
			);
		}
	}

	/**
	 * Resolves a real original rental-rate tax treatment, never a supplied total.
	 *
	 * @since 1.0.0
	 * @param array  $account Actual financial account and immutable pricing.
	 * @param string $treatment Server-fixed rental_rate or untaxed policy.
	 * @return string Actual original base-line identity, or explicit none.
	 */
	private static function tqh_tax_line( array $account, string $treatment ): string {
		if ( 'untaxed' === $treatment ) {
			return 'none';
		}
		TQH_Data::tqh_require( 'rental_rate' === $treatment );
		foreach ( $account['data']['pricing']['known_charges']['lines'] as $line ) {
			if ( str_starts_with( $line['id'], 'rental:base:' ) ) {
				return $line['id'];
			}
		}
		TQH_Domain_Exception::tqh_raise( 'tqh_rental_return_tax', TQH_Guarded_Messages::tqh_get( 'Review the original rental tax treatment before applying return charges.', 'torqueharbor' ) );
	}

	/**
	 * Applies reviewed late/distance and separately authorized damage once.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded unit.
	 * @param array            $payload Actual rental/return and explicit damage authorization.
	 * @param TQH_Actor        $actor Actual rental and payment manager.
	 * @return array Updated actual rental projection; no provider settlement.
	 */
	public static function tqh_apply( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Rental_Values::tqh_manager( $actor );
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_payments' ) );
		TQH_Rental_Values::tqh_shape( $payload, array( 'id', 'revision', 'return_inspection_id', 'damage_amount_minor', 'damage_reason', 'damage_tax_source_line_id' ) );
		$rental = TQH_Rentals::tqh_access( $unit, TQH_Rental_Values::tqh_integer( $payload['id'], 1 ), $actor );
		TQH_Data::tqh_require( TQH_Rental_Values::tqh_integer( $payload['revision'], 1 ) === $rental['revision'] && 'returned' === $rental['status'] && 'applied' !== ( $rental['data']['charge_review']['state'] ?? '' ) && TQH_Rental_Values::tqh_integer( $payload['return_inspection_id'], 1 ) === $rental['data']['return_inspection_id'] );
		$pickup   = TQH_Rental_Values::tqh_active( $unit, 'rental_inspection', $rental['data']['pickup_inspection_id'] );
		$returned = TQH_Rental_Values::tqh_active( $unit, 'rental_inspection', $rental['data']['return_inspection_id'] );
		$review   = self::tqh_preview( $unit, $rental, $pickup, $returned );
		TQH_Data::tqh_require( 'pending' === $review['state'] );
		$damage        = TQH_Rental_Values::tqh_integer( $payload['damage_amount_minor'], 0, TQH_Money::TQH_MAX_AMOUNT );
		$damage_reason = TQH_Rental_Values::tqh_text( $payload['damage_reason'], 2000, 0 < $damage );
		TQH_Data::tqh_require( is_string( $payload['damage_tax_source_line_id'] ) );
		$account = TQH_Rental_Values::tqh_active( $unit, 'financial_account', $rental['data']['financial_account_id'] );
		$before  = array_column( TQH_Finance::tqh_entries( $unit, $account['id'] ), 'id' );
		$charges = array(
			array( $review['late_minor'], TQH_Guarded_Messages::tqh_get( 'Late rental return', 'torqueharbor' ), $review['tax_source_line_id'] ),
			array( $review['mileage_minor'], TQH_Guarded_Messages::tqh_get( 'Excess rental distance', 'torqueharbor' ), $review['tax_source_line_id'] ),
			array( $damage, $damage_reason, $payload['damage_tax_source_line_id'] ),
		);
		foreach ( $charges as $charge ) {
			if ( 0 === $charge[0] ) {
				continue;
			}
			$account = TQH_Finance::tqh_adjust(
				$unit,
				array(
					'account_id'         => $account['id'],
					'revision'           => $account['revision'],
					'direction'          => 'increase',
					'amount_minor'       => $charge[0],
					'reason'             => $charge[1],
					'tax_source_line_id' => $charge[2],
				),
				$actor
			);
		}
		$review['state']                     = 'applied';
		$review['damage_minor']              = $damage;
		$review['damage_reason']             = $damage_reason;
		$review['damage_tax_source_line_id'] = $payload['damage_tax_source_line_id'];
		$review['ledger_entry_ids']          = array_values( array_diff( array_column( TQH_Finance::tqh_entries( $unit, $account['id'] ), 'id' ), $before ) );
		$review['actor_digest']              = $actor->tqh_identity();
		$review['applied_at']                = gmdate( 'Y-m-d H:i:s' );
		$data                                = $rental['data'];
		$data['charge_review']               = $review;
		$rental                              = $unit->tqh_save_record(
			'rental',
			array(
				'id'   => $rental['id'],
				'data' => $data,
			),
			$rental['revision']
		);
		TQH_Rentals::tqh_event(
			$unit,
			$rental,
			'return_charges_applied',
			$actor,
			array(
				'inspection_id'    => $returned['id'],
				'ledger_entry_ids' => $review['ledger_entry_ids'],
			)
		);
		return TQH_Rentals::tqh_projection( $unit, $rental );
	}
}
