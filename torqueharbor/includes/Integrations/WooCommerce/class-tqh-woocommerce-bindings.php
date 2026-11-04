<?php
/**
 * Durable guarded Woo checkout bindings and immutable host receipts.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Owns dispatch identity while the shared Finance module owns all money.
 *
 * @since 1.0.0
 */
final class TQH_WooCommerce_Bindings {
	/**
	 * Registers fixed domain commands without invoking host callbacks in a unit.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Actual application command bus.
	 */
	public static function tqh_register( TQH_Command_Bus $bus ): void {
		foreach ( array( 'prepare', 'claim', 'attach', 'attempt', 'fact', 'cancel', 'abandon', 'review' ) as $action ) {
			$bus->tqh_register( 'woocommerce.' . $action, array( __CLASS__, 'tqh_' . $action ), array( 'TQH_WooCommerce', 'tqh_authorize' ) );
		}
	}

	/**
	 * Reads an exact current binding under real account authority.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded or snapshot unit.
	 * @param int              $id Actual binding identifier.
	 * @param TQH_Actor        $actor Captured owning customer or financial manager.
	 * @return array Actual authorized binding.
	 */
	public static function tqh_access( TQH_Unit_Of_Work $unit, int $id, TQH_Actor $actor ): array {
		$row = $unit->tqh_get_record( 'wc_binding', TQH_Finance::tqh_positive( $id ) );
		TQH_Data::tqh_require( null !== $row && 0 === $row['archived'] );
		TQH_Finance::tqh_access( $unit, $row['parent_id'], $actor );
		return $row;
	}

	/**
	 * Prepares genuine shared financial reservation and immutable collection mapping.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing write unit.
	 * @param array            $payload Exact account, revision and selected integer amount.
	 * @param TQH_Actor        $actor Actual owning customer or financial manager.
	 * @return array Prepared binding identity.
	 */
	public static function tqh_prepare( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Finance::tqh_shape( $payload, array( 'account_id', 'revision', 'amount_minor' ) );
		$config = TQH_WooCommerce::tqh_configuration();
		TQH_Data::tqh_require( true === $config['enabled'] && true === $config['host_available'] && class_exists( 'TQH_Finance_WooCommerce', false ) );
		$prepared = TQH_Finance_WooCommerce::tqh_prepare_in_unit( $unit, TQH_Finance::tqh_positive( $payload['account_id'] ), TQH_Finance::tqh_positive( $payload['revision'] ), TQH_Finance::tqh_positive( $payload['amount_minor'] ), $actor );
		$account  = $prepared['account'];
		$customer = $unit->tqh_get_record( 'customer', $account['customer_id'] );
		TQH_Data::tqh_require( null !== $customer && is_string( $customer['data']['email'] ?? null ) && TQH_Guarded_Text::tqh_email( $customer['data']['email'] ) );
		$operation = $prepared['operation'];
		$lines     = TQH_WooCommerce_Map::tqh_lines( $prepared['collection_lines'], $operation['amount_minor'] );
		$reference = hash( 'sha256', 'woocommerce|' . $account['id'] . '|' . $operation['id'] );
		$mapping   = array(
			'collection_lines' => $lines,
			'tax_map'          => $config['tax_rate_map'],
		);
		$data      = array_merge(
			$mapping,
			array(
				'operation_id'     => $operation['id'],
				'reference'        => $reference,
				'target_type'      => $account['data']['target_type'],
				'target_id'        => $account['parent_id'],
				'account_revision' => $account['revision'],
				'pricing'          => $account['data']['pricing'],
				'policy'           => $account['data']['policy'],
				'order_id'         => 0,
				'order_key'        => TQH_WooCommerce::tqh_order_key(),
				'billing_email'    => $customer['data']['email'],
				'gateway_id'       => '',
				'transaction_id'   => '',
				'payment_started'  => false,
				'refunded_minor'   => 0,
				'map_digest'       => TQH_Financial_State::tqh_digest( $mapping ),
			)
		);
		$row       = $unit->tqh_save_record(
			'wc_binding',
			array(
				'parent_id'    => $account['id'],
				'customer_id'  => $account['customer_id'],
				'owner_id'     => $account['owner_id'],
				'code'         => $reference,
				'status'       => 'prepared',
				'currency'     => $operation['currency'],
				'amount_minor' => $operation['amount_minor'],
				'data'         => $data,
			)
		);
		return array(
			'binding_id' => $row['id'],
			'revision'   => $row['revision'],
		);
	}

	/**
	 * Claims once before host construction; a repeated claim never permits dispatch.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing write unit.
	 * @param array            $payload Actual binding identifier.
	 * @param TQH_Actor        $actor Actual owning customer or manager.
	 * @return array Dispatch permission and current binding.
	 */
	public static function tqh_claim( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Finance::tqh_shape( $payload, array( 'binding_id' ) );
		$row = self::tqh_access( $unit, TQH_Finance::tqh_positive( $payload['binding_id'] ), $actor );
		if ( 'prepared' !== $row['status'] ) {
			return array(
				'dispatch' => false,
				'binding'  => $row,
			);
		}
		TQH_Finance_WooCommerce::tqh_transition_in_unit( $unit, $row, 'dispatched', $actor );
		$row = $unit->tqh_save_record(
			'wc_binding',
			array(
				'id'     => $row['id'],
				'status' => 'dispatched',
			),
			$row['revision']
		);
		return array(
			'dispatch' => true,
			'binding'  => $row,
		);
	}

	/**
	 * Attaches one server-verified original order without permitting rebinding.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing write unit.
	 * @param array            $payload Actual binding and host order ID.
	 * @param TQH_Actor        $actor Original owner or manager.
	 * @return array Attached binding identity.
	 */
	public static function tqh_attach( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Finance::tqh_shape( $payload, array( 'binding_id', 'order_id' ) );
		$row   = self::tqh_access( $unit, TQH_Finance::tqh_positive( $payload['binding_id'] ), $actor );
		$order = TQH_Finance::tqh_positive( $payload['order_id'] );
		TQH_Data::tqh_require( in_array( $row['status'], array( 'dispatched', 'uncertain', 'pending' ), true ) && in_array( $row['data']['order_id'], array( 0, $order ), true ) );
		$matches = $unit->tqh_find_records( 'wc_order', array( 'code' => (string) $order ), 2, 0 );
		TQH_Data::tqh_require( array() === $matches || ( 1 === count( $matches ) && $matches[0]['parent_id'] === $row['id'] ) );
		if ( array() === $matches ) {
			$unit->tqh_save_record(
				'wc_order',
				array(
					'parent_id'   => $row['id'],
					'code'        => (string) $order,
					'customer_id' => $row['customer_id'],
				)
			);
		}
		$data             = $row['data'];
		$data['order_id'] = $order;
		$saved            = $unit->tqh_save_record(
			'wc_binding',
			array(
				'id'     => $row['id'],
				'status' => 'pending',
				'data'   => $data,
			),
			$row['revision']
		);
		return array(
			'binding_id' => $saved['id'],
			'revision'   => $saved['revision'],
			'order_id'   => $order,
		);
	}

	/**
	 * Applies a trusted host receipt under its immutable exact payload digest.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing write unit.
	 * @param array            $payload Current binding and server-captured fixed fact.
	 * @param TQH_Actor        $actor Host-fact provider identity captured outside the unit.
	 * @return array Shared Finance result and durable receipt disposition.
	 */
	public static function tqh_fact( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Finance::tqh_shape( $payload, array( 'binding_id', 'kind', 'receipt' ) );
		$row = $unit->tqh_get_record( 'wc_binding', TQH_Finance::tqh_positive( $payload['binding_id'] ) );
		TQH_Data::tqh_require( null !== $row );
		self::tqh_host_actor( $row, $actor );
		$fact   = TQH_WooCommerce_Map::tqh_fact( $row, $payload['receipt'], $payload['kind'] );
		$code   = hash( 'sha256', $row['id'] . '|' . $fact['kind'] . '|' . ( 'refund' === $fact['kind'] ? $fact['refund_id'] : 'capture' ) );
		$digest = TQH_Financial_State::tqh_digest( $fact );
		$prior  = $unit->tqh_find_records( 'wc_receipt', array( 'code' => $code ), 2, 0 );
		if ( array() !== $prior ) {
			TQH_Data::tqh_require( 1 === count( $prior ) && $prior[0]['parent_id'] === $row['id'] && $prior[0]['data']['digest'] === $digest );
			return array(
				'accepted'    => true,
				'disposition' => 'replayed',
			);
		}
		$result = TQH_Finance_WooCommerce::tqh_apply_in_unit( $unit, $row, $fact, $actor );
		$unit->tqh_save_record(
			'wc_receipt',
			array(
				'parent_id'   => $row['id'],
				'customer_id' => $row['customer_id'],
				'code'        => $code,
				'status'      => 'applied',
				'data'        => array(
					'digest' => $digest,
					'fact'   => $fact,
				),
			)
		);
		$data                   = $row['data'];
		$data['gateway_id']     = $fact['gateway_id'];
		$data['transaction_id'] = $fact['transaction_id'];
		$status                 = 'paid';
		if ( 'refund' === $fact['kind'] ) {
			$data['refunded_minor'] = TQH_Money::tqh_add( $data['refunded_minor'], $fact['amount_minor'] );
			TQH_Data::tqh_require( $data['refunded_minor'] <= $row['amount_minor'] );
			$status = $data['refunded_minor'] === $row['amount_minor'] ? 'refunded' : 'partially_refunded';
		}
		$unit->tqh_save_record(
			'wc_binding',
			array(
				'id'     => $row['id'],
				'status' => $status,
				'data'   => $data,
			),
			$row['revision']
		);
		return array(
			'accepted'    => true,
			'disposition' => 'applied',
			'account'     => $result,
		);
	}

	/**
	 * Retains unknown external outcomes without releasing incoming reservations.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing write unit.
	 * @param array            $payload Actual binding ID.
	 * @param TQH_Actor        $actor Current owner or manager.
	 * @return array Current uncertain binding identity.
	 */
	public static function tqh_review( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Finance::tqh_shape( $payload, array( 'binding_id' ) );
		$row = self::tqh_access( $unit, TQH_Finance::tqh_positive( $payload['binding_id'] ), $actor );
		if ( in_array( $row['status'], array( 'dispatched', 'pending' ), true ) ) {
			$row = $unit->tqh_save_record(
				'wc_binding',
				array(
					'id'     => $row['id'],
					'status' => 'uncertain',
				),
				$row['revision']
			);
		}
		return array(
			'binding_id' => $row['id'],
			'status'     => $row['status'],
		);
	}

	/**
	 * Releases a definitively canceled original host intent, never an unknown one.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing write unit.
	 * @param array            $payload Exact binding and server-verified cancellation proof.
	 * @param TQH_Actor        $actor Host-fact provider identity.
	 * @return array Actual cancellation disposition.
	 */
	public static function tqh_cancel( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Finance::tqh_shape( $payload, array( 'binding_id', 'order_id', 'reference' ) );
		$row = $unit->tqh_get_record( 'wc_binding', TQH_Finance::tqh_positive( $payload['binding_id'] ) );
		TQH_Data::tqh_require( null !== $row && false === $row['data']['payment_started'] && in_array( $row['status'], array( 'pending', 'uncertain', 'canceled' ), true ) && 0 < $payload['order_id'] && $row['data']['order_id'] === $payload['order_id'] && $row['data']['reference'] === $payload['reference'] );
		self::tqh_host_actor( $row, $actor );
		if ( 'canceled' !== $row['status'] ) {
			TQH_Finance_WooCommerce::tqh_transition_in_unit( $unit, $row, 'canceled', $actor );
			$unit->tqh_save_record(
				'wc_binding',
				array(
					'id'     => $row['id'],
					'status' => 'canceled',
				),
				$row['revision']
			);
		}
		return array(
			'accepted'    => true,
			'disposition' => 'canceled',
		);
	}

	/**
	 * Marks a validated actual host payment attempt before gateway execution.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing write unit.
	 * @param array            $payload Exact original binding ID.
	 * @param TQH_Actor        $actor Trusted host identity captured by the controller.
	 * @return array Durable payment-attempt disposition.
	 */
	public static function tqh_attempt( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Finance::tqh_shape( $payload, array( 'binding_id' ) );
		$row = $unit->tqh_get_record( 'wc_binding', TQH_Finance::tqh_positive( $payload['binding_id'] ) );
		TQH_Data::tqh_require( null !== $row && 'pending' === $row['status'] && false === $row['data']['payment_started'] );
		self::tqh_host_actor( $row, $actor );
		TQH_Finance_WooCommerce::tqh_validate_in_unit( $unit, $row );
		$data                    = $row['data'];
		$data['payment_started'] = true;
		$unit->tqh_save_record(
			'wc_binding',
			array(
				'id'     => $row['id'],
				'status' => 'uncertain',
				'data'   => $data,
			),
			$row['revision']
		);
		return array( 'accepted' => true );
	}

	/**
	 * Requires the exact captured host identity even for an immutable receipt replay.
	 *
	 * @since 1.0.0
	 * @param array     $binding Actual original binding.
	 * @param TQH_Actor $actor Captured host identity outside the transaction.
	 */
	private static function tqh_host_actor( array $binding, TQH_Actor $actor ): void {
		$context = $actor->tqh_context();
		TQH_Data::tqh_require( 'provider' === $actor->tqh_kind() && 'woocommerce' === ( $context['provider'] ?? null ) && ( $context['reference'] ?? null ) === $binding['data']['reference'] );
	}

	/**
	 * Cancels a definitively undispatched preparation after actual setup validation fails.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing write unit.
	 * @param array            $payload Actual prepared binding identifier.
	 * @param TQH_Actor        $actor Actual owning customer or manager.
	 * @return array Safe undispatched cancellation disposition.
	 */
	public static function tqh_abandon( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Finance::tqh_shape( $payload, array( 'binding_id' ) );
		$row = self::tqh_access( $unit, TQH_Finance::tqh_positive( $payload['binding_id'] ), $actor );
		TQH_Data::tqh_require( 'prepared' === $row['status'] && 0 === $row['data']['order_id'] && false === $row['data']['payment_started'] );
		TQH_Finance_WooCommerce::tqh_transition_in_unit( $unit, $row, 'canceled', $actor );
		$unit->tqh_save_record(
			'wc_binding',
			array(
				'id'     => $row['id'],
				'status' => 'canceled',
			),
			$row['revision']
		);
		return array(
			'accepted'    => true,
			'disposition' => 'canceled',
		);
	}
}
