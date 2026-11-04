<?php
/**
 * Read-only cart validation of actual already-issued coupon-bound quotes.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Preserves reviewed child payloads and commits usage only with real bookings.
 *
 * @since 1.0.0
 */
final class TQH_Discount_Cart {
	/**
	 * Checks real current quotes without issuing or changing them in a snapshot.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual cart review/checkout unit.
	 * @param array            $items Original quote-based child booking payloads.
	 * @param string           $code Actual requested cart code.
	 * @param TQH_Actor        $actor Actual current owner or booking manager.
	 * @return array Unchanged real items and exact immutable binding receipt.
	 */
	public static function tqh_prepare( TQH_Unit_Of_Work $unit, array $items, string $code, TQH_Actor $actor ): array {
		TQH_Data::tqh_require( array_is_list( $items ) && 0 < count( $items ) && 100 >= count( $items ) && '' !== $code && 64 >= strlen( $code ) );
		$receipt = array();
		foreach ( $items as $item ) {
			$current = TQH_Cart::tqh_item_quote( $unit, $item, $actor );
			$quote   = $current['quote'];
			$binding = $quote['data']['discount_binding'] ?? null;
			if ( ! is_array( $binding ) || ! is_array( $binding['coupon'] ?? null ) || ! TQH_Discount_Values::tqh_same( $current['snapshot']['discount_binding'] ?? null, $binding ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_cart_fresh_discount_quote', TQH_Guarded_Messages::tqh_get( 'Request and review fresh quotes with this code for every cart item before checkout. No prices or usage were changed.', 'torqueharbor' ) );
			}
			$coupon = $unit->tqh_get_record( 'coupon', $binding['coupon']['id'] );
			TQH_Data::tqh_require( null !== $coupon && 0 === $coupon['archived'] && 'active' === $coupon['status'] && $coupon['revision'] === $binding['coupon']['revision'] && ( $coupon['data']['case_sensitive'] ? $code === $coupon['data']['code'] : strtolower( $code ) === strtolower( $coupon['data']['code'] ) ) && $binding['coupon']['customer_id'] === $quote['customer_id'] && $binding['coupon']['target_id'] === $current['snapshot']['selection']['service_id'] );
			$receipt[] = array(
				'quote_id' => $quote['id'],
				'binding'  => $binding,
			);
		}
		return array(
			'items'   => $items,
			'receipt' => $receipt,
		);
	}

	/**
	 * Consumes the exact reviewed bindings after all real child bookings succeed.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual existing atomic checkout guard.
	 * @param array            $receipt Exact prepared per-item bindings.
	 * @param array            $bookings Actual persisted child bookings in reviewed order.
	 * @param TQH_Actor        $actor Actual checkout owner or manager.
	 */
	public static function tqh_consume( TQH_Unit_Of_Work $unit, array $receipt, array $bookings, TQH_Actor $actor ): void {
		TQH_Data::tqh_require( array_is_list( $receipt ) && array_is_list( $bookings ) && count( $receipt ) === count( $bookings ) );
		foreach ( $bookings as $index => $booking ) {
			TQH_Data::tqh_require( ( $booking['data']['quote_id'] ?? null ) === $receipt[ $index ]['quote_id'] );
			TQH_Discounts::tqh_consume_in_unit( $unit, $receipt[ $index ]['binding'], $booking, $actor );
		}
	}
}
