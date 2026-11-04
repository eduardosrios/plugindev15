<?php
/**
 * Exact mapping between authoritative collection rows and Woo decimal amounts.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps host serialization separate from pricing and capacity engines.
 *
 * @since 1.0.0
 */
final class TQH_WooCommerce_Map {

	/**
	 * Validates a native Woo decimal without accepting floating point amounts.
	 *
	 * @since 1.0.0
	 * @param mixed $value Host raw edit-context decimal.
	 * @param int   $exponent Actual ISO currency exponent.
	 * @return int Exact nonnegative minor units.
	 */
	public static function tqh_minor( $value, int $exponent ): int {
		TQH_Data::tqh_require( is_string( $value ) && 1 === preg_match( '/^(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $value ) );
		$parts = explode( '.', $value );
		$tail  = $parts[1] ?? '';
		TQH_Data::tqh_require( strlen( $tail ) <= $exponent || '' === trim( substr( $tail, $exponent ), '0' ) );
		return TQH_Money::tqh_from_decimal( $parts[0] . ( 0 < $exponent ? '.' . str_pad( substr( $tail, 0, $exponent ), $exponent, '0' ) : '' ), $exponent );
	}

	/**
	 * Checks the actual collection allocation without inventing taxes or discounts.
	 *
	 * @since 1.0.0
	 * @param array $rows Parent Finance's immutable actual collection allocation.
	 * @param int   $amount Exact reserved collection amount.
	 * @return array Validated unique collection rows.
	 */
	public static function tqh_lines( array $rows, int $amount ): array {
		TQH_Data::tqh_require( array_is_list( $rows ) && 0 < count( $rows ) && 500 >= count( $rows ) );
		$total = 0;
		$seen  = array();
		foreach ( $rows as $row ) {
			TQH_Data::tqh_require( is_array( $row ) && is_string( $row['key'] ?? null ) && 1 === preg_match( '/^[A-Za-z0-9:_-]{1,128}$/D', $row['key'] ) && ! isset( $seen[ $row['key'] ] ) && is_string( $row['label'] ?? null ) && 0 < strlen( $row['label'] ) && 191 >= strlen( $row['label'] ) && is_array( $row['taxes'] ?? null ) && array_is_list( $row['taxes'] ) && 20 >= count( $row['taxes'] ) );
			$seen[ $row['key'] ] = true;
			$net                 = TQH_Money::tqh_integer( $row['net_minor'] ?? null );
			$gross               = TQH_Money::tqh_integer( $row['gross_minor'] ?? null );
			$tax_total           = 0;
			$codes               = array();
			foreach ( $row['taxes'] as $tax ) {
				TQH_Data::tqh_require( is_array( $tax ) && is_string( $tax['code'] ?? null ) && 1 === preg_match( '/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $tax['code'] ) && ! isset( $codes[ $tax['code'] ] ) && is_string( $tax['label'] ?? null ) );
				TQH_Money::tqh_integer( $tax['rate_bps'] ?? null, 1000000 );
				$codes[ $tax['code'] ] = true;
				$tax_total             = TQH_Money::tqh_add( $tax_total, TQH_Money::tqh_integer( $tax['amount_minor'] ?? null ) );
			}
			TQH_Data::tqh_require( TQH_Money::tqh_add( $net, $tax_total ) === $gross );
			$total = TQH_Money::tqh_add( $total, $gross );
		}
		TQH_Data::tqh_require( $total === $amount && 0 < $amount );
		return $rows;
	}

	/**
	 * Projects an external receipt to the fixed trusted Finance fact contract.
	 *
	 * @since 1.0.0
	 * @param array  $binding Actual current bridge binding record.
	 * @param array  $receipt Server-captured Woo order/refund projection.
	 * @param string $kind payment or refund.
	 * @return array Exact amount, parent, reference and installed-gateway fact.
	 */
	public static function tqh_fact( array $binding, array $receipt, string $kind ): array {
		$data = $binding['data'];
		TQH_Data::tqh_require( in_array( $kind, array( 'payment', 'refund' ), true ) && ( $receipt['order_id'] ?? null ) === $data['order_id'] && 0 < $data['order_id'] && ( $receipt['reference'] ?? null ) === $data['reference'] && ( $receipt['currency'] ?? null ) === $binding['currency'] && ( $receipt['map_digest'] ?? null ) === $data['map_digest'] );
		TQH_Data::tqh_require( is_string( $receipt['gateway_id'] ?? null ) && 1 === preg_match( '/^[a-zA-Z0-9_-]{1,64}$/D', $receipt['gateway_id'] ) && ! in_array( $receipt['gateway_id'], array( 'bacs', 'cod', 'cheque' ), true ) && is_string( $receipt['transaction_id'] ?? null ) && 0 < strlen( $receipt['transaction_id'] ) && 191 >= strlen( $receipt['transaction_id'] ) );
		$amount = TQH_Money::tqh_integer( $receipt['amount_minor'] ?? null );
		TQH_Data::tqh_require( '' === $data['gateway_id'] || ( $data['gateway_id'] === $receipt['gateway_id'] && $data['transaction_id'] === $receipt['transaction_id'] ) );
		TQH_Data::tqh_require( 0 < $amount && $amount <= $binding['amount_minor'] );
		if ( 'payment' === $kind ) {
			TQH_Data::tqh_require( $binding['amount_minor'] === $amount && true === ( $receipt['payment_complete'] ?? false ) );
		} else {
			TQH_Data::tqh_require( true === ( $receipt['api_refunded'] ?? false ) && is_int( $receipt['refund_id'] ?? null ) && 0 < $receipt['refund_id'] );
		}
		return array(
			'kind'           => $kind,
			'order_id'       => $data['order_id'],
			'reference'      => $data['reference'],
			'currency'       => $binding['currency'],
			'amount_minor'   => $amount,
			'gateway_id'     => $receipt['gateway_id'],
			'transaction_id' => $receipt['transaction_id'],
			'refund_id'      => 'refund' === $kind ? $receipt['refund_id'] : 0,
			'api_refunded'   => 'refund' === $kind,
		);
	}
}
