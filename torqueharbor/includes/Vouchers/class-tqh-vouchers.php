<?php
/**
 * Customer-bound local stored value and atomic partial spending.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Preserves voucher history without claiming external cash or reducing taxes.
 *
 * @since 1.0.0
 */
final class TQH_Vouchers {
	/**
	 * Registers fixed issue/archive/tender commands.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Actual guarded command dispatcher.
	 */
	public static function tqh_register( TQH_Command_Bus $bus ): void {
		foreach ( array( 'issue', 'archive', 'spend' ) as $name ) {
			$bus->tqh_register( 'vouchers.' . $name, array( __CLASS__, 'tqh_' . $name ), array( __CLASS__, 'tqh_authorize' ) );
		}
	}

	/**
	 * Allows managers or a genuine account/enclosing customer context to be checked.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed command values.
	 * @param TQH_Actor $actor Actual captured current actor.
	 * @return bool Whether current object authority can be checked inside the guard.
	 */
	public static function tqh_authorize( array $payload, TQH_Actor $actor ): bool {
		return ! empty( $payload ) && ( $actor->tqh_can( 'tqh_manage_payments' ) || $actor->tqh_can( 'tqh_view_own' ) || ( 'public' === $actor->tqh_kind() && '' !== ( $actor->tqh_context()['fingerprint'] ?? '' ) ) );
	}

	/**
	 * Hashes a bounded opaque code using one explicit case-insensitive policy.
	 *
	 * @since 1.0.0
	 * @param mixed $code Actual provided voucher secret.
	 * @return string Lookup digest, never the bearer code.
	 */
	public static function tqh_digest( mixed $code ): string {
		TQH_Data::tqh_require( is_string( $code ) && 1 === preg_match( '/^[A-Za-z0-9_-]{16,64}$/D', $code ) );
		return hash( 'sha256', strtoupper( $code ) );
	}

	/**
	 * Issues authorized local value for a real current customer.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded writable unit.
	 * @param array            $payload Customer,label,code,currency,value_minor,expires_at.
	 * @param TQH_Actor        $actor Actual payment manager.
	 * @return array Safe actual voucher without its bearer code.
	 */
	public static function tqh_issue( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Discount_Values::tqh_shape( $payload, array( 'customer_id', 'label', 'code', 'currency', 'value_minor', 'expires_at' ) );
		TQH_Data::tqh_require( is_string( $payload['currency'] ) );
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_payments' ) && null !== TQH_Pricing::tqh_known_currency_exponent( $payload['currency'] ) );
		$customer_id = TQH_Discount_Values::tqh_int( $payload['customer_id'], 1, PHP_INT_MAX );
		TQH_Discount_Values::tqh_ids( $unit, 'customer', array( $customer_id ) );
		TQH_Data::tqh_require( self::tqh_customer_active( $unit, $customer_id ) );
		$amount = TQH_Discount_Values::tqh_int( $payload['value_minor'], 1 );
		$expiry = TQH_Discount_Values::tqh_date( $payload['expires_at'] );
		TQH_Data::tqh_require( null === $expiry || $expiry > gmdate( 'Y-m-d H:i:s' ) );
		$digest = self::tqh_digest( $payload['code'] );
		TQH_Data::tqh_require( 0 === $unit->tqh_count_records( 'voucher', array( 'code' => $digest ) ) );
		$row = $unit->tqh_save_record(
			'voucher',
			array(
				'customer_id'  => $customer_id,
				'label'        => TQH_Discount_Values::tqh_text( $payload['label'], 190 ),
				'code'         => $digest,
				'status'       => 'active',
				'currency'     => $payload['currency'],
				'amount_minor' => $amount,
				'end_at'       => $expiry,
				'data'         => array(
					'balance_minor' => $amount,
					'suffix'        => substr( $payload['code'], -4 ),
					'issued_by'     => $actor->tqh_user_id(),
					'issued_at'     => gmdate( 'Y-m-d H:i:s' ),
				),
			)
		);
		return self::tqh_projection( $row );
	}

	/**
	 * Archives remaining value without erasing history or asserting a refund.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded unit.
	 * @param array            $payload Current id/revision.
	 * @param TQH_Actor        $actor Actual payment manager.
	 * @return array Safe retained voucher state.
	 */
	public static function tqh_archive( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Discount_Values::tqh_shape( $payload, array( 'id', 'revision' ) );
		$row = $unit->tqh_get_record( 'voucher', TQH_Discount_Values::tqh_int( $payload['id'], 1, PHP_INT_MAX ) );
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_payments' ) && null !== $row && 0 === $row['archived'] && $row['revision'] === $payload['revision'] );
		$data = array_merge(
			$row['data'],
			array(
				'archived_by' => $actor->tqh_user_id(),
				'archived_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		return self::tqh_projection(
			$unit->tqh_save_record(
				'voucher',
				array(
					'id'       => $row['id'],
					'status'   => 'archived',
					'archived' => 1,
					'data'     => $data,
				),
				$row['revision']
			)
		);
	}

	/**
	 * Routes the fixed actual tender command through the same-unit producer.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded unit.
	 * @param array            $payload Exact code/account/revision/amount.
	 * @param TQH_Actor        $actor Current owner or payment manager.
	 * @return array Genuine voucher spend and financial account result.
	 */
	public static function tqh_spend( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		return self::tqh_spend_in_unit( $unit, $payload, $actor );
	}

	/**
	 * Spends at most the actual balance/due and appends real local tender atomically.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded writable unit.
	 * @param array            $payload Exact code,account_id,account_revision,amount_minor.
	 * @param TQH_Actor        $actor Actual Finance-authorized current actor.
	 * @return array Actual spend identity, remaining balance and updated account.
	 */
	public static function tqh_spend_in_unit( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Discount_Values::tqh_shape( $payload, array( 'code', 'account_id', 'account_revision', 'amount_minor' ) );
		if ( ! method_exists( 'TQH_Finance', 'tqh_apply_voucher_in_unit' ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_voucher_finance_unavailable', TQH_Guarded_Messages::tqh_get( 'Voucher payment is awaiting its authoritative financial connection. No value was spent.', 'torqueharbor' ) );
		}
		$account = TQH_Finance::tqh_access( $unit, TQH_Discount_Values::tqh_int( $payload['account_id'], 1, PHP_INT_MAX ), $actor );
		TQH_Data::tqh_require( self::tqh_customer_active( $unit, $account['customer_id'] ) );
		$revision = TQH_Discount_Values::tqh_int( $payload['account_revision'], 1, PHP_INT_MAX );
		$amount   = TQH_Discount_Values::tqh_int( $payload['amount_minor'], 1 );
		TQH_Data::tqh_require( $account['revision'] === $revision );
		$balance = TQH_Finance::tqh_balance_in_unit( $unit, $account['id'] );
		TQH_Data::tqh_require( $amount <= $balance['due_minor'] );
		$rows = $unit->tqh_find_records(
			'voucher',
			array(
				'code'        => self::tqh_digest( $payload['code'] ),
				'customer_id' => $account['customer_id'],
				'status'      => 'active',
				'archived'    => 0,
			),
			2
		);
		TQH_Data::tqh_require( 1 === count( $rows ) );
		$voucher = $rows[0];
		TQH_Data::tqh_require( true !== ( $voucher['data']['privacy_redacted'] ?? false ) && $voucher['currency'] === $account['currency'] && ( null === $voucher['end_at'] || $voucher['end_at'] > gmdate( 'Y-m-d H:i:s' ) ) && $amount <= $voucher['data']['balance_minor'] );
		$data                   = $voucher['data'];
		$data['balance_minor'] -= $amount;
		$updated                = $unit->tqh_save_record(
			'voucher',
			array(
				'id'   => $voucher['id'],
				'data' => $data,
			),
			$voucher['revision']
		);
		$spend                  = $unit->tqh_save_record(
			'voucher_spend',
			array(
				'parent_id'    => $voucher['id'],
				'customer_id'  => $account['customer_id'],
				'vehicle_id'   => $account['vehicle_id'],
				'status'       => 'prepared',
				'currency'     => $account['currency'],
				'amount_minor' => $amount,
				'data'         => array(
					'account_id'       => $account['id'],
					'account_revision' => $revision,
					'voucher_revision' => $updated['revision'],
					'applied_at'       => null,
					'ledger_id'        => 0,
				),
			)
		);
		$financial              = TQH_Finance::tqh_apply_voucher_in_unit( $unit, $account['id'], $revision, $spend['id'], $actor );
		TQH_Data::tqh_require( is_array( $financial['account'] ?? null ) && is_int( $financial['ledger_id'] ?? null ) && 0 < $financial['ledger_id'] && $financial['account']['id'] === $account['id'] );
		$spend_data = array_merge(
			$spend['data'],
			array(
				'applied_at' => gmdate( 'Y-m-d H:i:s' ),
				'ledger_id'  => $financial['ledger_id'],
			)
		);
		$spend      = $unit->tqh_save_record(
			'voucher_spend',
			array(
				'id'     => $spend['id'],
				'status' => 'applied',
				'data'   => $spend_data,
			),
			$spend['revision']
		);
		return array(
			'spend_id'         => $spend['id'],
			'voucher'          => self::tqh_projection( $updated ),
			'account_id'       => $account['id'],
			'account_revision' => $financial['account']['revision'],
			'ledger_id'        => $financial['ledger_id'],
		);
	}

	/**
	 * Removes code digests and internal issuance details from ordinary views.
	 *
	 * @since 1.0.0
	 * @param array $row Actual current voucher authorized by its caller.
	 * @return array Safe value/expiry/history identity.
	 */
	public static function tqh_projection( array $row ): array {
		return array_merge(
			array_intersect_key( $row, array_flip( array( 'id', 'revision', 'label', 'status', 'customer_id', 'currency', 'amount_minor', 'end_at', 'archived' ) ) ),
			array_intersect_key(
				$row['data'],
				array(
					'balance_minor' => true,
					'suffix'        => true,
				)
			)
		);
	}

	/**
	 * Reads a coherent owner/manager balance page without revealing voucher secrets.
	 *
	 * @since 1.0.0
	 * @param array     $filters Optional actual id/customer_id only.
	 * @param TQH_Actor $actor Actual current owner or payment manager.
	 * @param int       $limit Optional. Page size1..100. Default20.
	 * @param int       $offset Optional. Nonnegative offset. Default0.
	 * @return array|WP_Error Safe balances and, for an exact detail, audited partial uses.
	 */
	public static function tqh_read( array $filters, TQH_Actor $actor, int $limit = 20, int $offset = 0 ): array|WP_Error {
		return tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $filters, $actor, $limit, $offset ): array {
				TQH_Data::tqh_require( ! array_diff( array_keys( $filters ), array( 'id', 'customer_id' ) ) );
				TQH_Discount_Values::tqh_int( $limit, 1, 100 );
				TQH_Discount_Values::tqh_int( $offset, 0, 100000 );
				foreach ( $filters as $id ) {
					TQH_Discount_Values::tqh_int( $id, 1, PHP_INT_MAX );
				}
				$items = array();
				foreach ( TQH_Discount_Values::tqh_rows( $unit, 'voucher', $filters ) as $row ) {
					$customer = $unit->tqh_get_record( 'customer', $row['customer_id'] );
					if ( ! $actor->tqh_can( 'tqh_manage_payments' ) && ( null === $customer || 0 !== $customer['archived'] || 'active' !== $customer['status'] || ! TQH_Catalog::tqh_owns_customer( $customer, $actor ) ) ) {
						continue;
					}
					$item               = self::tqh_projection( $row );
					$item['usable_now'] = 0 === $row['archived'] && 'active' === $row['status'] && 0 < $row['data']['balance_minor'] && ( null === $row['end_at'] || $row['end_at'] > gmdate( 'Y-m-d H:i:s' ) );
					if ( isset( $filters['id'] ) ) {
						$item['history'] = array();
						foreach ( TQH_Discount_Values::tqh_rows(
							$unit,
							'voucher_spend',
							array(
								'parent_id' => $row['id'],
								'status'    => 'applied',
							)
						) as $spend ) {
							$restorations = array();
							foreach ( TQH_Discount_Values::tqh_rows(
								$unit,
								'voucher_restore',
								array(
									'parent_id' => $spend['id'],
									'status'    => 'applied',
								)
							) as $restore ) {
								$restorations[] = array(
									'id'               => $restore['id'],
									'amount_minor'     => $restore['amount_minor'],
									'refund_ledger_id' => $restore['data']['refund_ledger_id'],
									'restored_at'      => $restore['data']['restored_at'],
								);
							}
							$item['history'][] = array(
								'id'           => $spend['id'],
								'amount_minor' => $spend['amount_minor'],
								'account_id'   => $spend['data']['account_id'],
								'ledger_id'    => $spend['data']['ledger_id'],
								'applied_at'   => $spend['data']['applied_at'],
								'restorations' => $restorations,
							);
						}
					}
					$items[] = $item;
				}
				if ( isset( $filters['id'] ) && ! $items ) {
					TQH_Domain_Exception::tqh_raise( 'tqh_voucher_missing', TQH_Guarded_Messages::tqh_get( 'This voucher is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
				}
				return array(
					'items'  => array_slice( $items, $offset, $limit ),
					'total'  => count( $items ),
					'limit'  => $limit,
					'offset' => $offset,
				);
			}
		);
	}

	/**
	 * Restores only a genuine same-unit voucher-funded financial refund.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual existing guarded refund unit.
	 * @param int              $spend_id Actual original applied voucher spend.
	 * @param int              $amount_minor Actual positive refund amount.
	 * @param int              $refund_ledger_id Actual newly appended debit/refund identity.
	 * @param TQH_Actor        $actor Actual payment manager authorized by the refund producer.
	 * @return array Audited restored balance and explicit present usability.
	 */
	public static function tqh_restore_in_unit( TQH_Unit_Of_Work $unit, int $spend_id, int $amount_minor, int $refund_ledger_id, TQH_Actor $actor ): array {
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_payments' ) );
		$spend = $unit->tqh_get_record( 'voucher_spend', TQH_Discount_Values::tqh_int( $spend_id, 1, PHP_INT_MAX ) );
		TQH_Discount_Values::tqh_int( $amount_minor, 1 );
		TQH_Discount_Values::tqh_int( $refund_ledger_id, 1, PHP_INT_MAX );
		TQH_Data::tqh_require( null !== $spend && 'applied' === $spend['status'] && 0 === $spend['archived'] );
		$account         = TQH_Finance::tqh_access( $unit, $spend['data']['account_id'], $actor );
		$customer_active = self::tqh_customer_active( $unit, $account['customer_id'] );
		$voucher         = $unit->tqh_get_record( 'voucher', $spend['parent_id'] );
		TQH_Data::tqh_require( null !== $voucher && $voucher['customer_id'] === $account['customer_id'] && $spend['customer_id'] === $account['customer_id'] && $voucher['currency'] === $account['currency'] && $spend['currency'] === $account['currency'] );
		$refund  = null;
		$payment = null;
		foreach ( TQH_Finance::tqh_entries( $unit, $account['id'] ) as $entry ) {
			if ( $entry['id'] === $refund_ledger_id ) {
				$refund = $entry;
			}
			if ( $entry['id'] === $spend['data']['ledger_id'] ) {
				$payment = $entry;
			}
		}
		TQH_Data::tqh_require( null !== $refund && null !== $payment && 'refund' === $refund['kind'] && 'debit' === $refund['direction'] && $refund['amount_minor'] === $amount_minor && $refund['currency'] === $account['currency'] && 'payment' === $payment['kind'] && 'credit' === $payment['direction'] && $payment['amount_minor'] === $spend['amount_minor'] && ( $refund['data']['method'] ?? null ) === 'voucher' && ( $payment['data']['method'] ?? null ) === 'voucher' && ( $refund['data']['voucher_id'] ?? null ) === $voucher['id'] && ( $refund['data']['voucher_spend_id'] ?? null ) === $spend_id && ( $refund['data']['payment_entry_id'] ?? null ) === $payment['id'] && ( $payment['data']['voucher_spend_id'] ?? null ) === $spend_id );
		$restored = 0;
		TQH_Data::tqh_require( $payment['currency'] === $account['currency'] && ( $payment['data']['voucher_id'] ?? null ) === $voucher['id'] );
		foreach ( TQH_Discount_Values::tqh_rows(
			$unit,
			'voucher_restore',
			array(
				'parent_id' => $spend_id,
				'status'    => 'applied',
			)
		) as $row ) {
			if ( $row['data']['refund_ledger_id'] === $refund_ledger_id ) {
				TQH_Data::tqh_require( $row['amount_minor'] === $amount_minor && $row['currency'] === $account['currency'] );
				return array(
					'restore_id' => $row['id'],
					'voucher'    => self::tqh_projection( $voucher ),
					'usable_now' => $customer_active && true !== ( $voucher['data']['privacy_redacted'] ?? false ) && 0 === $voucher['archived'] && 'active' === $voucher['status'] && ( null === $voucher['end_at'] || $voucher['end_at'] > gmdate( 'Y-m-d H:i:s' ) ),
				);
			}
			$restored = TQH_Money::tqh_add( $restored, $row['amount_minor'] );
		}
		TQH_Data::tqh_require( TQH_Money::tqh_add( $restored, $amount_minor ) <= $spend['amount_minor'] );
		$data                  = $voucher['data'];
		$data['balance_minor'] = TQH_Money::tqh_add( $data['balance_minor'], $amount_minor );
		TQH_Data::tqh_require( $data['balance_minor'] <= $voucher['amount_minor'] );
		$voucher = $unit->tqh_save_record(
			'voucher',
			array(
				'id'   => $voucher['id'],
				'data' => $data,
			),
			$voucher['revision']
		);
		$row     = $unit->tqh_save_record(
			'voucher_restore',
			array(
				'parent_id'    => $spend_id,
				'customer_id'  => $account['customer_id'],
				'vehicle_id'   => $account['vehicle_id'],
				'status'       => 'applied',
				'currency'     => $account['currency'],
				'amount_minor' => $amount_minor,
				'data'         => array(
					'voucher_id'       => $voucher['id'],
					'account_id'       => $account['id'],
					'refund_ledger_id' => $refund_ledger_id,
					'restored_by'      => $actor->tqh_user_id(),
					'restored_at'      => gmdate( 'Y-m-d H:i:s' ),
				),
			)
		);
		return array(
			'restore_id' => $row['id'],
			'voucher'    => self::tqh_projection( $voucher ),
			'usable_now' => $customer_active && true !== ( $voucher['data']['privacy_redacted'] ?? false ) && 0 === $voucher['archived'] && 'active' === $voucher['status'] && ( null === $voucher['end_at'] || $voucher['end_at'] > gmdate( 'Y-m-d H:i:s' ) ),
		);
	}

	/**
	 * Separates a retained refund identity from permission to issue or spend value.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual current unit.
	 * @param int              $customer_id Actual customer link.
	 * @return bool Whether current active customer use remains permitted.
	 */
	private static function tqh_customer_active( TQH_Unit_Of_Work $unit, int $customer_id ): bool {
		$customer = $unit->tqh_get_record( 'customer', $customer_id );
		return null !== $customer && 0 === $customer['archived'] && 'active' === $customer['status'] && true !== ( $customer['data']['privacy_redacted'] ?? false );
	}
}
