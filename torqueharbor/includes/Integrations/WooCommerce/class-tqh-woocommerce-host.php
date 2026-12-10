<?php
/**
 * Optional WooCommerce CRUD adapter; called exclusively outside guarded units.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates and checks real host orders without owning domain financial facts.
 *
 * @since 1.0.0
 */
final class TQH_WooCommerce_Host {
	/**
	 * Checks actual loaded public host interfaces without installing anything.
	 *
	 * @since 1.0.0
	 * @return bool Whether the optional compatible API surface is loaded.
	 */
	public static function tqh_available(): bool {
		return class_exists( 'WC_Order' ) && class_exists( 'WC_Order_Item_Product' ) && class_exists( 'WC_Order_Item_Tax' ) && class_exists( 'WC_Tax' ) && function_exists( 'wc_get_order' ) && function_exists( 'wc_get_order_id_by_order_key' ) && function_exists( 'wc_get_price_decimals' ) && function_exists( 'WC' );
	}

	/**
	 * Validates explicit tax-code mappings against actual installed noncompound rates.
	 *
	 * @since 1.0.0
	 * @param array $lines Actual collection rows.
	 * @param array $mapping Configured source tax code to existing Woo rate ID.
	 * @return array Immutable source code to actual host rate ID mapping.
	 * @throws RuntimeException When an actual host tax rate does not match.
	 */
	public static function tqh_taxes( array $lines, array $mapping ): array {
		$result = array();
		foreach ( $lines as $line ) {
			foreach ( $line['taxes'] as $tax ) {
				$id   = $mapping[ $tax['code'] ] ?? 0;
				$rate = is_int( $id ) && 0 < $id ? WC_Tax::_get_tax_rate( $id ) : array();
				if ( ! is_array( $rate ) || ! isset( $rate['tax_rate'], $rate['tax_rate_compound'] ) || '0' !== (string) $rate['tax_rate_compound'] || TQH_WooCommerce_Map::tqh_minor( (string) $rate['tax_rate'], 2 ) !== $tax['rate_bps'] ) {
					throw new RuntimeException( 'Map every selected tax code to an existing noncompound WooCommerce rate with the same percentage.' );
				}
				$result[ $tax['code'] ] = $id;
			}
		}
		if ( count( array_unique( array_values( $result ) ) ) !== count( $result ) ) {
			throw new RuntimeException( 'Each distinct source tax code requires its own actual WooCommerce tax rate.' );
		}
		return $result;
	}

	/**
	 * Creates exactly one claimed order with exact reviewed item and tax totals.
	 *
	 * @since 1.0.0
	 * @param array $binding Actual successfully claimed binding, including collection rows.
	 * @return object Persisted real WC_Order after exact readback.
	 * @throws RuntimeException When setup, save or exact readback cannot be accepted.
	 */
	public static function tqh_create( array $binding ): object {
		$data     = $binding['data'];
		$exponent = TQH_Pricing::tqh_known_currency_exponent( $binding['currency'] );
		if ( ! self::tqh_available() || null === $exponent || wc_get_price_decimals() !== $exponent ) {
			throw new RuntimeException( 'WooCommerce currency precision must match the selected ISO currency.' );
		}
		$lines = TQH_WooCommerce_Map::tqh_lines( $data['collection_lines'], $binding['amount_minor'] );
		$rates = self::tqh_taxes( $lines, $data['tax_map'] );
		$order = new WC_Order();
		$order->set_created_via( 'torqueharbor' );
		$order->set_currency( $binding['currency'] );
		$order->set_status( 'pending' );
		$order->set_customer_id( $binding['owner_id'] );
		// WooCommerce stores at most 22 characters, including existing longer-key bindings.
		$order->set_order_key( substr( $data['order_key'], 0, 22 ) );
		$order->set_billing_email( $data['billing_email'] );
		$order->set_prices_include_tax( false );
		$order->update_meta_data( '_tqh_binding_id', $binding['id'] );
		$order->update_meta_data( '_tqh_reference', $data['reference'] );
		$order->update_meta_data( '_tqh_map_digest', $data['map_digest'] );
		$order->update_meta_data( '_tqh_account_id', $binding['parent_id'] );
		$order->update_meta_data( '_tqh_target_type', $data['target_type'] );
		$order->update_meta_data( '_tqh_target_id', $data['target_id'] );
		$tax_totals = array();
		foreach ( $lines as $line ) {
			$item = new WC_Order_Item_Product();
			$item->set_name( $line['label'] );
			$item->set_quantity( 1 );
			$item->set_subtotal( TQH_Money::tqh_to_decimal( $line['net_minor'], $exponent ) );
			$item->set_total( TQH_Money::tqh_to_decimal( $line['net_minor'], $exponent ) );
			$taxes = array();
			foreach ( $line['taxes'] as $tax ) {
				$id                = $rates[ $tax['code'] ];
				$taxes[ $id ]      = TQH_Money::tqh_to_decimal( $tax['amount_minor'], $exponent );
				$tax_totals[ $id ] = TQH_Money::tqh_add( $tax_totals[ $id ] ?? 0, $tax['amount_minor'] );
			}
			$item->set_taxes(
				array(
					'subtotal' => $taxes,
					'total'    => $taxes,
				)
			);
			$item->add_meta_data( '_tqh_line_key', $line['key'], true );
			$item->add_meta_data( '_tqh_account_id', $binding['parent_id'], true );
			$order->add_item( $item );
		}
		foreach ( $tax_totals as $id => $amount ) {
			$item = new WC_Order_Item_Tax();
			$item->set_rate( $id );
			$item->set_tax_total( TQH_Money::tqh_to_decimal( $amount, $exponent ) );
			$item->set_shipping_tax_total( '0' );
			$order->add_item( $item );
		}
		$order->set_cart_tax( TQH_Money::tqh_to_decimal( array_sum( $tax_totals ), $exponent ) );
		$order->set_total( TQH_Money::tqh_to_decimal( $binding['amount_minor'], $exponent ) );
		if ( ! $order->save() ) {
			throw new RuntimeException( 'The WooCommerce order outcome is uncertain. Recover this reference before any new checkout.' );
		}
		$saved = wc_get_order( $order->get_id() );
		if ( ! $saved instanceof WC_Order ) {
			throw new RuntimeException( 'The saved WooCommerce order must be recovered before another checkout.' );
		}
		self::tqh_assert( $binding, $saved );
		return $saved;
	}

	/**
	 * Checks every safe order/item/tax identity against the immutable binding.
	 *
	 * @since 1.0.0
	 * @param array  $binding Actual prepared or attached binding.
	 * @param object $order Actual current WC_Order outside a transaction.
	 * @throws RuntimeException When any immutable collection mapping changed.
	 */
	public static function tqh_assert( array $binding, object $order ): void {
		$data     = $binding['data'];
		$exponent = TQH_Pricing::tqh_known_currency_exponent( $binding['currency'] );
		if ( ! $order instanceof WC_Order || null === $exponent || ( 0 < $data['order_id'] && $data['order_id'] !== $order->get_id() ) || $data['reference'] !== $order->get_meta( '_tqh_reference', true, 'edit' ) || $data['map_digest'] !== $order->get_meta( '_tqh_map_digest', true, 'edit' ) || $binding['id'] !== (int) $order->get_meta( '_tqh_binding_id', true, 'edit' ) || $binding['parent_id'] !== (int) $order->get_meta( '_tqh_account_id', true, 'edit' ) || $binding['owner_id'] !== $order->get_customer_id( 'edit' ) || $binding['currency'] !== $order->get_currency( 'edit' ) || TQH_WooCommerce_Map::tqh_minor( $order->get_total( 'edit' ), $exponent ) !== $binding['amount_minor'] || substr( $data['order_key'], 0, 22 ) !== $order->get_order_key( 'edit' ) || $data['billing_email'] !== $order->get_billing_email( 'edit' ) || $data['target_type'] !== $order->get_meta( '_tqh_target_type', true, 'edit' ) || $data['target_id'] !== (int) $order->get_meta( '_tqh_target_id', true, 'edit' ) ) {
			throw new RuntimeException( 'The WooCommerce order no longer matches its original account and collection.' );
		}
		$expected = array_column( $data['collection_lines'], null, 'key' );
		$seen     = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$key  = $item->get_meta( '_tqh_line_key', true, 'edit' );
			$line = $expected[ $key ] ?? null;
			if ( null === $line || isset( $seen[ $key ] ) || 1 !== (int) $item->get_quantity( 'edit' ) || TQH_WooCommerce_Map::tqh_minor( $item->get_total( 'edit' ), $exponent ) !== $line['net_minor'] || TQH_WooCommerce_Map::tqh_minor( $item->get_subtotal( 'edit' ), $exponent ) !== $line['net_minor'] || $binding['parent_id'] !== (int) $item->get_meta( '_tqh_account_id', true, 'edit' ) ) {
				throw new RuntimeException( 'A WooCommerce item changed from the original reviewed collection.' );
			}
			$seen[ $key ] = true;
			$taxes        = array();
			foreach ( $line['taxes'] as $tax ) {
				$taxes[ $data['tax_map'][ $tax['code'] ] ] = $tax['amount_minor'];
			}
			$actual = $item->get_taxes( 'edit' );
			foreach ( array( 'total', 'subtotal' ) as $kind ) {
				$mapped = array();
				foreach ( $actual[ $kind ] ?? array() as $rate => $decimal ) {
					$mapped[ $rate ] = TQH_WooCommerce_Map::tqh_minor( $decimal, $exponent );
				}
				ksort( $mapped );
				ksort( $taxes );
				if ( $mapped !== $taxes ) {
					throw new RuntimeException( 'WooCommerce tax allocation differs from the reviewed collection.' );
				}
			}
		}
		if ( count( $seen ) !== count( $expected ) || $order->get_items( 'fee' ) || $order->get_items( 'shipping' ) || $order->get_items( 'coupon' ) || 0 !== TQH_WooCommerce_Map::tqh_minor( $order->get_discount_total( 'edit' ), $exponent ) || 0 !== TQH_WooCommerce_Map::tqh_minor( $order->get_shipping_total( 'edit' ), $exponent ) ) {
			throw new RuntimeException( 'WooCommerce added or removed an original collection component.' );
		}
		$expected_tax = array();
		foreach ( $data['collection_lines'] as $line ) {
			foreach ( $line['taxes'] as $tax ) {
				$rate                  = $data['tax_map'][ $tax['code'] ];
				$expected_tax[ $rate ] = TQH_Money::tqh_add( $expected_tax[ $rate ] ?? 0, $tax['amount_minor'] );
			}
		}
		$actual_tax = array();
		foreach ( $order->get_items( 'tax' ) as $tax ) {
			$rate         = $tax->get_rate_id( 'edit' );
			$shipping_tax = $tax->get_shipping_tax_total( 'edit' );
			// WooCommerce returns an integer zero when reading back a saved zero shipping tax.
			if ( isset( $actual_tax[ $rate ] ) || $tax->get_compound( 'edit' ) || 0 !== TQH_WooCommerce_Map::tqh_minor( 0 === $shipping_tax ? '0' : $shipping_tax, $exponent ) ) {
				throw new RuntimeException( 'The original WooCommerce tax rows changed.' );
			}
			$actual_tax[ $rate ] = TQH_WooCommerce_Map::tqh_minor( $tax->get_tax_total( 'edit' ), $exponent );
		}
		ksort( $expected_tax );
		ksort( $actual_tax );
		if ( $actual_tax !== $expected_tax || array_sum( $expected_tax ) !== TQH_WooCommerce_Map::tqh_minor( $order->get_cart_tax( 'edit' ), $exponent ) || array_sum( $expected_tax ) !== TQH_WooCommerce_Map::tqh_minor( $order->get_total_tax( 'edit' ), $exponent ) ) {
			throw new RuntimeException( 'The original WooCommerce tax totals changed.' );
		}
	}

	/**
	 * Finds an uncertain original order through the configured host storage API.
	 *
	 * @since 1.0.0
	 * @param array $binding Actual originally claimed binding.
	 * @return object|null One exact original order; no result never permits recreation.
	 * @throws RuntimeException When the original order does not match its binding.
	 */
	public static function tqh_recover( array $binding ): ?object {
		$id = wc_get_order_id_by_order_key( substr( $binding['data']['order_key'], 0, 22 ) );
		if ( 0 === $id ) {
			return null;
		}
		$order = wc_get_order( $id );
		if ( ! $order instanceof WC_Order ) {
			throw new RuntimeException( 'The original WooCommerce order is unavailable.' );
		}
		self::tqh_assert( $binding, $order );
		return $order;
	}

	/**
	 * Reads a safe immutable host projection after checking the actual current order.
	 *
	 * @since 1.0.0
	 * @param array  $binding Actual attached binding.
	 * @param object $order Current order.
	 * @return array Safe exact payment projection; caller supplies trusted lifecycle proof.
	 */
	public static function tqh_receipt( array $binding, object $order ): array {
		self::tqh_assert( $binding, $order );
		return array(
			'order_id'       => $order->get_id(),
			'reference'      => $binding['data']['reference'],
			'map_digest'     => $binding['data']['map_digest'],
			'currency'       => $order->get_currency( 'edit' ),
			'amount_minor'   => $binding['amount_minor'],
			'gateway_id'     => $order->get_payment_method( 'edit' ),
			'transaction_id' => $order->get_transaction_id( 'edit' ),
		);
	}
}
