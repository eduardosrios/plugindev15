<?php
/**
 * Current coupon and fleet adjustments for genuine issued quotes.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Preserves existing discounts and reuses the actual guarded discount producer.
 *
 * @since 1.0.0
 */
final class TQH_Quote_Discounts {
	/**
	 * Prices a real package definition for its current customer before purchase.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual consistent purchase unit.
	 * @param array            $definition Current active package definition.
	 * @param int              $customer_id Actual authorized customer.
	 * @param string           $code Exact optional entered coupon.
	 * @param TQH_Actor        $actor Current purchaser or manager.
	 * @return array Current pricing, binding and package payment policy.
	 */
	public static function tqh_package( TQH_Unit_Of_Work $unit, array $definition, int $customer_id, string $code, TQH_Actor $actor ): array {
		TQH_Data::tqh_require( '' === $code || 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $code ) );
		$adjusted = TQH_Discounts::tqh_adjust_in_unit(
			$unit,
			array(
				'target_type' => 'package',
				'target_id'   => $definition['id'],
				'customer_id' => $customer_id,
				'currency'    => $definition['currency'],
				'lines'       => TQH_Discount_Values::tqh_lines( $definition['data']['pricing'] ),
				'code'        => $code,
				'at'          => gmdate( 'Y-m-d H:i:s' ),
			),
			$actor
		);
		$policy   = $definition['data']['checkout_policy'];
		if ( 'offline' === ( $adjusted['binding']['fleet']['payment_mode'] ?? '' ) ) {
			$policy['payment_mode'] = 'offline';
		}
		$adjusted['checkout_policy'] = $policy;
		return $adjusted;
	}

	/**
	 * Adjusts already server-priced lines against the actual current customer.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work  $unit Existing quote transaction or read snapshot.
	 * @param array             $built Current server-built pricing and authorized evaluation.
	 * @param TQH_Actor         $actor Actual requester.
	 * @param DateTimeImmutable $now Captured current UTC instant.
	 * @return array Adjusted pricing and immutable coupon/fleet binding.
	 */
	public static function tqh_apply( TQH_Unit_Of_Work $unit, array $built, TQH_Actor $actor, DateTimeImmutable $now ): array {
		$selection = $built['evaluation']['selection'];
		$binding   = array(
			'coupon' => null,
			'fleet'  => null,
		);
		$code      = $selection['coupon_code'] ?? '';
		if ( 0 === $selection['customer_id'] || ! class_exists( 'TQH_Discounts', false ) ) {
			if ( '' !== $code ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_coupon_customer', TQH_Guarded_Messages::tqh_get( 'Choose your customer profile before applying an available coupon.', 'torqueharbor' ) );
			}
			$built['discount_binding'] = $binding;
			return $built;
		}
		$lines = array();
		foreach ( $built['pricing']['known_charges']['lines'] as $line ) {
			$lines[] = array(
				'id'                => $line['id'],
				'label'             => $line['label'],
				'amount_minor'      => $line['subtotal_minor'],
				'discount_minor'    => $line['discount_minor'],
				'discount_eligible' => $line['discount_eligible'],
				'tax_mode'          => $line['tax_mode'],
				'taxes'             => array_map(
					static fn( array $tax ): array => array_intersect_key(
						$tax,
						array(
							'code'     => true,
							'label'    => true,
							'rate_bps' => true,
						)
					),
					$line['taxes']
				),
			);
		}
		$context = array(
			'target_type' => 'service',
			'target_id'   => $selection['service_id'],
			'customer_id' => $selection['customer_id'],
			'currency'    => $built['pricing']['currency'],
			'lines'       => $lines,
			'code'        => $code,
			'at'          => $now->format( 'Y-m-d H:i:s' ),
		);
		foreach ( array( 'booking', 'rental' ) as $type ) {
			if ( isset( $built['evaluation']['reschedule'][ $type ] ) ) {
				$context['existing_target'] = $built['evaluation']['reschedule'][ $type ];
				if ( isset( $built['evaluation']['compound_reschedule_context']['component_key'] ) ) {
					$context['existing_component'] = $built['evaluation']['compound_reschedule_context']['component_key'];
				}
				break;
			}
		}
		$adjusted                 = TQH_Discounts::tqh_adjust_in_unit( $unit, $context, $actor );
		$pricing                  = $built['pricing'];
		$pricing['known_charges'] = $adjusted['pricing'];
		if ( null !== $pricing['repair_total_minor'] ) {
			$pricing['repair_total_minor'] = $adjusted['pricing']['gross_minor'];
		}
		$pricing['collection_minor']  = TQH_Money::tqh_add( $adjusted['pricing']['gross_minor'], $pricing['security_minor'], $built['evaluation']['service']['data']['total_limit_minor'] );
		$pricing['secondary_display'] = TQH_Secondary_Currency::tqh_display( $pricing );
		$built['pricing']             = $pricing;
		$built['discount_binding']    = $adjusted['binding'];
		return $built;
	}
	/**
	 * Applies explicit customer-specific offline terms without changing approval.
	 *
	 * @since 1.0.0
	 * @param array $policy Validated booking or rental policy.
	 * @param array $binding Actual current immutable discount binding.
	 * @return array Effective policy with the same operational limits.
	 */
	public static function tqh_policy( array $policy, array $binding ): array {
		$fleet = $binding['fleet'] ?? null;
		if ( null !== $fleet && 'offline' === $fleet['payment_mode'] ) {
			$policy['payment_mode'] = 'offline';
			if ( 0 < $fleet['invoice_days'] ) {
				$policy['prepayment_kind']  = 'none';
				$policy['prepayment_value'] = 0;
			}
		}
		return $policy;
	}
}
