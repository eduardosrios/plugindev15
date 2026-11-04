<?php
/**
 * Exact discount and non-compound tax totals for server-priced lines.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Applies the agreed financial order without floating-point arithmetic.
 *
 * @since 1.0.0
 */
final class TQH_Quote_Math {
	/**
	 * Discounts eligible lines before one half-up tax calculation per line.
	 *
	 * Callers construct amounts from trusted catalog/rule definitions. This is
	 * a pure internal arithmetic API, never a browser price-acceptance boundary.
	 * Inclusive input amounts are gross; exclusive input amounts are net. Tax
	 * components share the aggregate rounded tax by largest remainder. Liability
	 * amounts, including refundable security, must stay outside these lines.
	 *
	 * @since 1.0.0
	 * @param array $lines Unique stable line ids, amount_minor, discount_minor,
	 *                     discount_eligible, tax_mode and non-compound tax rows.
	 * @param mixed $order_discount Exact authorized order discount, in minor units.
	 * @param mixed $limit Configured maximum charged amount.
	 * @return array Rounded lines and exact subtotal, discount, net, tax and gross sums.
	 * @throws TQH_Domain_Exception When shapes, discounts or arithmetic are invalid.
	 */
	public static function tqh_totals( array $lines, $order_discount = 0, $limit = TQH_Money::TQH_MAX_AMOUNT ): array {
		TQH_Money::tqh_integer( $limit );
		TQH_Money::tqh_integer( $order_discount, $limit );
		$weights        = array();
		$seen           = array();
		$eligible_total = 0;
		foreach ( $lines as $line ) {
			self::tqh_check_line( $line, $limit );
			$id = $line['id'];
			if ( isset( $seen[ $id ] ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_price_line_id', TQH_Guarded_Messages::tqh_get( 'Each price line needs a unique stable identifier.', 'torqueharbor' ) );
			}
			$seen[ $id ] = true;
			if ( $line['discount_eligible'] ) {
				$weights[ $id ] = $line['amount_minor'] - $line['discount_minor'];
				$eligible_total = TQH_Money::tqh_add( $eligible_total, $weights[ $id ], $limit );
			}
		}
		if ( $order_discount > $eligible_total ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_discount_exceeds_price', TQH_Guarded_Messages::tqh_get( 'The discount exceeds the eligible price.', 'torqueharbor' ) );
		}
		$allocated = TQH_Money::tqh_apportion( $order_discount, $weights );
		$result    = array(
			'lines'          => array(),
			'subtotal_minor' => 0,
			'discount_minor' => 0,
			'net_minor'      => 0,
			'tax_minor'      => 0,
			'gross_minor'    => 0,
		);
		foreach ( $lines as $line ) {
			$discount   = TQH_Money::tqh_add( $line['discount_minor'], $allocated[ $line['id'] ] ?? 0, $limit );
			$amount     = $line['amount_minor'] - $discount;
			$rates      = array();
			$rate_total = 0;
			foreach ( $line['taxes'] as $tax ) {
				$rates[ 'tax:' . $tax['code'] ] = $tax['rate_bps'];
				$rate_total                     = TQH_Money::tqh_add( $rate_total, $tax['rate_bps'], PHP_INT_MAX );
			}
			$inclusive   = 'inclusive' === $line['tax_mode'];
			$denominator = $inclusive ? TQH_Money::tqh_add( 10000, $rate_total, PHP_INT_MAX ) : 10000;
			$tax_total   = TQH_Money::tqh_mul_div_half_up( $amount, $rate_total, $denominator, $limit );
			$tax_parts   = TQH_Money::tqh_apportion( $tax_total, $rates );
			$net         = $inclusive ? $amount - $tax_total : $amount;
			$gross       = $inclusive ? $amount : TQH_Money::tqh_add( $net, $tax_total, $limit );
			$taxes       = array();
			foreach ( $line['taxes'] as $tax ) {
				$tax['amount_minor'] = $tax_parts[ 'tax:' . $tax['code'] ];
				$taxes[]             = $tax;
			}
			$line['subtotal_minor'] = $line['amount_minor'];
			$line['discount_minor'] = $discount;
			$line['net_minor']      = $net;
			$line['tax_minor']      = $tax_total;
			$line['gross_minor']    = $gross;
			$line['taxes']          = $taxes;
			unset( $line['amount_minor'] );
			$result['lines'][] = $line;
			foreach ( array( 'subtotal_minor', 'discount_minor', 'net_minor', 'tax_minor', 'gross_minor' ) as $key ) {
				$result[ $key ] = TQH_Money::tqh_add( $result[ $key ], $line[ $key ], $limit );
			}
		}
		return $result;
	}

	/**
	 * Validates exact line inputs before any subtraction or multiplication.
	 *
	 * @since 1.0.0
	 * @param mixed $line Server-built line.
	 * @param int   $limit Configured monetary bound.
	 * @return void
	 * @throws TQH_Domain_Exception When a line is malformed.
	 */
	private static function tqh_check_line( $line, int $limit ): void {
		if ( ! is_array( $line ) || ! isset( $line['id'], $line['amount_minor'], $line['discount_minor'], $line['discount_eligible'], $line['tax_mode'], $line['taxes'] ) || ! is_string( $line['id'] ) || 1 !== preg_match( '/^[A-Za-z][A-Za-z0-9:_-]{0,127}$/D', $line['id'] ) || ! is_bool( $line['discount_eligible'] ) || ! in_array( $line['tax_mode'], array( 'inclusive', 'exclusive' ), true ) || ! is_array( $line['taxes'] ) || ! array_is_list( $line['taxes'] ) || 20 < count( $line['taxes'] ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_price_line', TQH_Guarded_Messages::tqh_get( 'A price line is invalid.', 'torqueharbor' ) );
		}
		TQH_Money::tqh_integer( $line['amount_minor'], $limit );
		TQH_Money::tqh_integer( $line['discount_minor'], $limit );
		if ( $line['discount_minor'] > $line['amount_minor'] || ( ! $line['discount_eligible'] && 0 !== $line['discount_minor'] ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_price_discount', TQH_Guarded_Messages::tqh_get( 'The price line discount is invalid.', 'torqueharbor' ) );
		}
		$seen = array();
		foreach ( $line['taxes'] as $tax ) {
			if ( ! is_array( $tax ) || ! isset( $tax['code'], $tax['label'], $tax['rate_bps'] ) || ! is_string( $tax['code'] ) || ! is_string( $tax['label'] ) || 1 !== preg_match( '/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $tax['code'] ) || isset( $seen[ $tax['code'] ] ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_price_tax', TQH_Guarded_Messages::tqh_get( 'A price line tax is invalid.', 'torqueharbor' ) );
			}
			TQH_Money::tqh_integer( $tax['rate_bps'], 1000000 );
			$seen[ $tax['code'] ] = true;
		}
	}
}
