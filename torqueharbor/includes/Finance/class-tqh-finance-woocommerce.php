<?php
/**
 * Shared guarded financial reservation and actual WooCommerce host facts.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reuses the actual ledger and reservation namespace without another money engine.
 *
 * @since 1.0.0
 */
final class TQH_Finance_WooCommerce {
	/**
	 * Prepares one actual online payment reservation and ledger-derived collection.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded write unit.
	 * @param int              $account_id Actual owned account.
	 * @param int              $revision Exact current account revision.
	 * @param int              $amount_minor Selected positive collection amount.
	 * @param TQH_Actor        $actor Actual owner or financial manager.
	 * @return array Actual operation/account and exact authoritative collection lines.
	 */
	public static function tqh_prepare_in_unit( TQH_Unit_Of_Work $unit, int $account_id, int $revision, int $amount_minor, TQH_Actor $actor ): array {
		$account = TQH_Finance::tqh_access( $unit, $account_id, $actor );
		TQH_Data::tqh_require( $account['revision'] === $revision );
		self::tqh_payable( $unit, $account );
		$balance  = TQH_Finance::tqh_balance_in_unit( $unit, $account_id );
		$reserved = TQH_Financial_Reservations::tqh_reserved( $unit, $account_id, 'payment', 'incoming' );
		TQH_Data::tqh_require( 0 < $amount_minor && $reserved <= $balance['due_minor'] && $amount_minor <= $balance['due_minor'] - $reserved );
		$lines     = self::tqh_collection( $unit, $account, $amount_minor );
		$code      = hash( 'sha256', 'woocommerce|' . $account_id . '|' . $revision );
		$operation = $unit->tqh_save_record(
			'payment_operation',
			array(
				'parent_id'    => $account_id,
				'customer_id'  => $account['customer_id'],
				'owner_id'     => $account['owner_id'],
				'code'         => substr( $code, 0, 20 ),
				'status'       => 'prepared',
				'currency'     => $account['currency'],
				'amount_minor' => $amount_minor,
				'data'         => array(
					'provider'         => 'woocommerce',
					'action'           => 'checkout',
					'purpose'          => 'payment',
					'intent'           => 'collect',
					'source_id'        => 0,
					'captured_minor'   => 0,
					'refunded_minor'   => 0,
					'authorized_minor' => 0,
					'payment_entry_id' => 0,
					'order_id'         => 0,
					'collection_lines' => $lines,
					'charge_digest'    => self::tqh_charge_digest( $unit, $account ),
					'target_type'      => $account['data']['target_type'],
					'target_id'        => $account['parent_id'],
				),
			)
		);
		TQH_Finance::tqh_finish( $unit, $account, $actor );
		return array(
			'operation'        => $operation,
			'account'          => $unit->tqh_get_record( 'financial_account', $account_id ),
			'collection_lines' => $lines,
		);
	}

	/**
	 * Resolves the immutable reciprocal financial intent without requiring live capacity.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded or snapshot unit.
	 * @param array            $binding Actual current wc_binding row.
	 * @return array Actual account and original payment operation.
	 */
	private static function tqh_original( TQH_Unit_Of_Work $unit, array $binding ): array {
		$current   = $unit->tqh_get_record( 'wc_binding', $binding['id'] );
		$account   = $unit->tqh_get_record( 'financial_account', $binding['parent_id'] );
		$operation = $unit->tqh_get_record( 'payment_operation', $binding['data']['operation_id'] );
		TQH_Data::tqh_require( $current === $binding && null !== $account && null !== $operation && 'woocommerce' === ( $operation['data']['provider'] ?? null ) && 'payment' === $operation['data']['purpose'] && 'checkout' === $operation['data']['action'] && $operation['parent_id'] === $account['id'] && $binding['parent_id'] === $account['id'] && $operation['customer_id'] === $binding['customer_id'] && $account['customer_id'] === $binding['customer_id'] && $operation['currency'] === $binding['currency'] && $account['currency'] === $binding['currency'] && $operation['amount_minor'] === $binding['amount_minor'] && $operation['data']['collection_lines'] === $binding['data']['collection_lines'] && $operation['data']['target_type'] === $binding['data']['target_type'] && $operation['data']['target_id'] === $binding['data']['target_id'] && $account['data']['target_type'] === $binding['data']['target_type'] && $account['parent_id'] === $binding['data']['target_id'] );
		TQH_Data::tqh_require( hash( 'sha256', 'woocommerce|' . $account['id'] . '|' . $operation['id'] ) === $binding['data']['reference'] );
		return array( $account, $operation );
	}

	/**
	 * Validates the currently payable target and current financial basis before dispatch.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing read-only or guarded unit.
	 * @param array            $binding Actual current original binding.
	 */
	public static function tqh_validate_in_unit( TQH_Unit_Of_Work $unit, array $binding ): void {
		list( $account, $operation ) = self::tqh_original( $unit, $binding );
		TQH_Data::tqh_require( in_array( $operation['status'], array( 'prepared', 'dispatched', 'pending', 'review' ), true ) && 0 === $operation['data']['captured_minor'] && self::tqh_charge_digest( $unit, $account ) === $operation['data']['charge_digest'] );
		self::tqh_payable( $unit, $account );
		$balance  = TQH_Finance::tqh_balance_in_unit( $unit, $account['id'] );
		$reserved = TQH_Financial_Reservations::tqh_reserved( $unit, $account['id'], 'payment', 'incoming' );
		TQH_Data::tqh_require( $reserved >= $operation['amount_minor'] && $reserved <= $balance['due_minor'] );
	}

	/**
	 * Changes the shared reservation only for one real dispatch or safe cancellation.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing write unit.
	 * @param array            $binding Actual current original binding.
	 * @param string           $state dispatched or canceled.
	 * @param TQH_Actor        $actor Captured owner/manager or verified host identity.
	 */
	public static function tqh_transition_in_unit( TQH_Unit_Of_Work $unit, array $binding, string $state, TQH_Actor $actor ): void {
		list( $account, $operation ) = self::tqh_original( $unit, $binding );
		TQH_Data::tqh_require( 0 === $operation['data']['captured_minor'] && in_array( $state, array( 'dispatched', 'canceled' ), true ) );
		if ( 'dispatched' === $state ) {
			TQH_Finance::tqh_access( $unit, $account['id'], $actor );
			TQH_Data::tqh_require( 'prepared' === $operation['status'] && 'prepared' === $binding['status'] );
			self::tqh_validate_in_unit( $unit, $binding );
		} elseif ( 'prepared' === $operation['status'] && 'prepared' === $binding['status'] && 0 === $binding['data']['order_id'] ) {
			TQH_Finance::tqh_access( $unit, $account['id'], $actor );
			TQH_Data::tqh_require( false === $binding['data']['payment_started'] );
		} else {
			self::tqh_host_actor( $binding, $actor );
			TQH_Data::tqh_require( false === $binding['data']['payment_started'] && 0 < $binding['data']['order_id'] && in_array( $operation['status'], array( 'dispatched', 'pending', 'review' ), true ) );
		}
		$unit->tqh_save_record(
			'payment_operation',
			array(
				'id'     => $operation['id'],
				'status' => $state,
			),
			$operation['revision']
		);
	}

	/**
	 * Accepts only the exact trusted host identity already verified outside the guard.
	 *
	 * @since 1.0.0
	 * @param array     $binding Actual original binding.
	 * @param TQH_Actor $actor Captured host provider identity.
	 */
	private static function tqh_host_actor( array $binding, TQH_Actor $actor ): void {
		$context = $actor->tqh_context();
		TQH_Data::tqh_require( 'provider' === $actor->tqh_kind() && 'woocommerce' === ( $context['provider'] ?? null ) && ( $context['reference'] ?? null ) === $binding['data']['reference'] );
	}

	/**
	 * Applies exact original host payment/refund facts through the shared immutable ledger.
	 *
	 * Late genuine money is recorded even after capacity expiry. The shared producer
	 * decides its current lifecycle; this helper never creates or revives capacity.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing write unit.
	 * @param array            $binding Actual current reciprocal binding.
	 * @param array            $fact Exact trusted host payment or child refund projection.
	 * @param TQH_Actor        $actor Digest-bound host identity.
	 * @return array Actual current shared financial state.
	 */
	public static function tqh_apply_in_unit( TQH_Unit_Of_Work $unit, array $binding, array $fact, TQH_Actor $actor ): array {
		self::tqh_host_actor( $binding, $actor );
		list( $account, $operation ) = self::tqh_original( $unit, $binding );
		TQH_Finance::tqh_shape( $fact, array( 'kind', 'order_id', 'reference', 'currency', 'amount_minor', 'gateway_id', 'transaction_id', 'refund_id', 'api_refunded' ) );
		TQH_Data::tqh_require( in_array( $fact['kind'], array( 'payment', 'refund' ), true ) && 0 < $fact['order_id'] && $binding['data']['order_id'] === $fact['order_id'] && $binding['data']['reference'] === $fact['reference'] && $binding['currency'] === $fact['currency'] && is_string( $fact['gateway_id'] ) && 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $fact['gateway_id'] ) && ! in_array( $fact['gateway_id'], array( 'bacs', 'cod', 'cheque' ), true ) && is_string( $fact['transaction_id'] ) && 0 < strlen( $fact['transaction_id'] ) && 191 >= strlen( $fact['transaction_id'] ) );
		$amount = TQH_Finance::tqh_positive( $fact['amount_minor'], $operation['amount_minor'] );
		$data   = $operation['data'];
		TQH_Data::tqh_require( 0 === $data['order_id'] || $fact['order_id'] === $data['order_id'] );
		if ( isset( $data['gateway_id'] ) ) {
			TQH_Data::tqh_require( $data['gateway_id'] === $fact['gateway_id'] && $data['transaction_id'] === $fact['transaction_id'] );
		}
		$code   = hash( 'sha256', 'woocommerce|' . $fact['order_id'] . '|' . $fact['kind'] . '|' . ( 'refund' === $fact['kind'] ? $fact['refund_id'] : 'capture' ) );
		$digest = TQH_Financial_State::tqh_digest( $fact );
		$prior  = $unit->tqh_find_records( 'wc_finance_fact', array( 'code' => $code ), 2, 0 );
		if ( array() !== $prior ) {
			TQH_Data::tqh_require( 1 === count( $prior ) && $operation['id'] === $prior[0]['parent_id'] && $digest === $prior[0]['data']['digest'] );
			return array(
				'id'       => $account['id'],
				'revision' => $account['revision'],
				'balance'  => TQH_Finance::tqh_balance_in_unit( $unit, $account['id'] ),
			);
		}
		$audit = array(
			'method'           => 'online',
			'operation_id'     => $operation['id'],
			'binding_id'       => $binding['id'],
			'order_id'         => $fact['order_id'],
			'gateway_id'       => $fact['gateway_id'],
			'transaction_id'   => $fact['transaction_id'],
			'collection_lines' => $data['collection_lines'],
			'host_authority'   => 'woocommerce',
		);
		if ( 'payment' === $fact['kind'] ) {
			TQH_Data::tqh_require( $operation['amount_minor'] === $amount && 0 === $fact['refund_id'] && false === $fact['api_refunded'] && 0 === $data['captured_minor'] );
			$entry                    = TQH_Finance::tqh_append( $unit, $account, 'payment', 'credit', $amount, 'woocommerce:' . $operation['id'] . ':capture', $actor, $audit, 'woocommerce', (string) $fact['order_id'] );
			$data['payment_entry_id'] = $entry['id'];
			$data['captured_minor']   = $amount;
		} else {
			TQH_Data::tqh_require( true === $fact['api_refunded'] && is_int( $fact['refund_id'] ) && 0 < $fact['refund_id'] && 0 < $data['payment_entry_id'] && $amount <= $data['captured_minor'] - $data['refunded_minor'] );
			$refunded = 0;
			$original = null;
			foreach ( TQH_Finance::tqh_entries( $unit, $account['id'] ) as $entry ) {
				if ( $entry['id'] === $data['payment_entry_id'] && 'payment' === $entry['kind'] ) {
					$original = $entry;
				}
				if ( 'refund' === $entry['kind'] && ( $entry['data']['payment_entry_id'] ?? 0 ) === $data['payment_entry_id'] ) {
					$refunded = TQH_Money::tqh_add( $refunded, $entry['amount_minor'] );
				}
			}
			TQH_Data::tqh_require( null !== $original && $amount <= $original['amount_minor'] - $refunded );
			$audit['payment_entry_id'] = $data['payment_entry_id'];
			$audit['refund_id']        = $fact['refund_id'];
			TQH_Finance::tqh_append( $unit, $account, 'refund', 'debit', $amount, 'woocommerce:' . $operation['id'] . ':refund:' . $fact['refund_id'], $actor, $audit, 'woocommerce', (string) $fact['refund_id'] );
			$data['refunded_minor'] = TQH_Money::tqh_add( $data['refunded_minor'], $amount );
		}
		$data['order_id']       = $fact['order_id'];
		$data['gateway_id']     = $fact['gateway_id'];
		$data['transaction_id'] = $fact['transaction_id'];
		$unit->tqh_save_record(
			'payment_operation',
			array(
				'id'     => $operation['id'],
				'status' => 'completed',
				'data'   => $data,
			),
			$operation['revision']
		);
		$unit->tqh_save_record(
			'wc_finance_fact',
			array(
				'parent_id'   => $operation['id'],
				'customer_id' => $account['customer_id'],
				'code'        => $code,
				'status'      => 'applied',
				'data'        => array(
					'digest' => $digest,
					'fact'   => $fact,
				),
			)
		);
		return TQH_Finance::tqh_finish( $unit, $account, $actor );
	}

	/**
	 * Checks real current customer, target, service restrictions and active capacity.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing strict unit.
	 * @param array            $account Actual financial account.
	 */
	private static function tqh_payable( TQH_Unit_Of_Work $unit, array $account ): void {
		$type     = $account['data']['target_type'];
		$target   = in_array( $type, array( 'booking', 'rental', 'assessment_request', 'package_purchase' ), true ) ? $unit->tqh_get_record( $type, $account['parent_id'] ) : null;
		$customer = $unit->tqh_get_record( 'customer', $account['customer_id'] );
		TQH_Data::tqh_require( 0 === $account['archived'] && 'online' === $account['data']['policy']['payment_mode'] && null !== $target && 0 === $target['archived'] && $target['customer_id'] === $account['customer_id'] && $target['currency'] === $account['currency'] && $target['data']['financial_account_id'] === $account['id'] && ! in_array( $target['status'], array( 'canceled', 'rejected', 'expired' ), true ) && null !== $customer && 0 === $customer['archived'] && 'active' === $customer['status'] );
		if ( 'package_purchase' === $type ) {
			TQH_Data::tqh_require( 'awaiting_payment' === $target['status'] );
			return;
		}
		TQH_Data::tqh_require( $target['vehicle_id'] === $account['vehicle_id'] );
		$services = array( $target['data']['service_id'] );
		if ( is_array( $target['data']['compound']['compiled']['components'] ?? null ) ) {
			$services = array();
			foreach ( $target['data']['compound']['compiled']['components'] as $component ) {
				$services[] = $component['selection']['service_id'];
			}
		}
		foreach ( array_unique( $services ) as $id ) {
			$service = $unit->tqh_get_record( 'service', $id );
			TQH_Data::tqh_require( null !== $service && 0 === $service['archived'] && 'active' === $service['status'] && in_array( 'online', $service['data']['payment_methods'] ?? array(), true ) );
		}
		if ( in_array( $type, array( 'booking', 'rental' ), true ) && 'scheduled' === $target['status'] ) {
			$capacity = $unit->tqh_get_record( 'capacity_reservation', $target['data']['capacity_reservation_id'] );
			TQH_Data::tqh_require( null !== $capacity && 0 === $capacity['archived'] && $capacity['parent_id'] === $target['id'] && $capacity['data']['owner_type'] === $type && $capacity['customer_id'] === $target['customer_id'] && $capacity['vehicle_id'] === $target['vehicle_id'] && in_array( $capacity['status'], array( 'held', 'confirmed' ), true ) && ( 'held' !== $capacity['status'] || $capacity['data']['expires_at'] > gmdate( 'Y-m-d H:i:s' ) ) );
		}
	}

	/**
	 * Digests actual charge/coverage ledger facts and current financial quote revisions.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing strict unit.
	 * @param array            $account Actual financial account.
	 * @return string Stable actual charge-basis digest excluding settlement changes.
	 */
	private static function tqh_charge_digest( TQH_Unit_Of_Work $unit, array $account ): string {
		$basis = array(
			'quote_id'            => $account['data']['quote_id'],
			'financial_revisions' => $account['data']['financial_revisions'] ?? array(),
			'facts'               => array(),
		);
		foreach ( TQH_Finance::tqh_entries( $unit, $account['id'] ) as $entry ) {
			if ( in_array( $entry['kind'], array( 'charge', 'adjustment', 'tip', 'entitlement', 'entitlement_restore' ), true ) ) {
				$basis['facts'][] = $entry;
			}
		}
		return TQH_Financial_State::tqh_digest( $basis );
	}

	/**
	 * Reconstructs actual debits, credits, approved repairs, coverage and gratuities.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing strict unit.
	 * @param array            $account Actual account with immutable ledger history.
	 * @param int              $amount Selected bounded collection amount.
	 * @return array Exact selected allocation preserving actual noncompound tax parts.
	 */
	private static function tqh_collection( TQH_Unit_Of_Work $unit, array $account, int $amount ): array {
		$rows        = array();
		$entries     = TQH_Finance::tqh_entries( $unit, $account['id'] );
		$credits     = array();
		$replacement = null;
		foreach ( $account['data']['financial_revisions'] ?? array() as $id ) {
			$revision = $unit->tqh_get_record( 'financial_revision', $id );
			TQH_Data::tqh_require( null !== $revision && $account['id'] === $revision['parent_id'] && 'issued' === $revision['status'] );
			$replacement = $revision;
		}
		if ( null !== $replacement ) {
			TQH_Data::tqh_require( $account['data']['quote_id'] === $replacement['data']['new_quote_id'] );
		}
		foreach ( $entries as $entry ) {
			if ( ! in_array( $entry['kind'], array( 'charge', 'adjustment', 'tip' ), true ) ) {
				continue;
			}
			if ( 'tip' === $entry['kind'] ) {
				$lines = array(
					array(
						'id'          => 'gratuity',
						'label'       => TQH_Guarded_Messages::tqh_get( 'Gratuity', 'torqueharbor' ),
						'net_minor'   => $entry['amount_minor'],
						'gross_minor' => $entry['amount_minor'],
						'taxes'       => array(),
					),
				);
			} elseif ( isset( $entry['data']['financial_revision_id'] ) ) {
				TQH_Data::tqh_require( in_array( $entry['data']['financial_revision_id'], $account['data']['financial_revisions'] ?? array(), true ) );
				continue;
			} elseif ( null !== $replacement && isset( $entry['data']['quote_id'] ) && 'charge' === $entry['kind'] ) {
				$lines = array_values(
					array_filter(
						$replacement['data']['lines'],
						static function ( array $line ): bool {
							return 'debit' === $line['direction'];
						}
					)
				);
			} else {
				$lines = $entry['data']['lines']['lines'] ?? null;
				TQH_Data::tqh_require( is_array( $lines ) );
			}
			foreach ( $lines as $index => $line ) {
				$direction = $line['direction'] ?? $entry['direction'];
				if ( 'credit' === $direction ) {
					$credits[] = $line;
				} else {
					$key          = 'e' . $entry['id'] . ':' . $index;
					$rows[ $key ] = array(
						'key'         => $key,
						'source_id'   => $line['id'],
						'label'       => self::tqh_label( $line['label'] ?? $line['id'] ),
						'net_minor'   => $line['net_minor'],
						'taxes'       => $line['taxes'],
						'gross_minor' => $line['gross_minor'],
					);
				}
			}
		}
		foreach ( $credits as $credit ) {
			self::tqh_reduce( $rows, $credit );
		}
		$balance = TQH_Finance::tqh_balance_in_unit( $unit, $account['id'] );
		$covered = $balance['entitlement_covered_minor'];
		if ( 0 < $covered ) {
			foreach ( $rows as &$row ) {
				if ( in_array( $row['source_id'], array( 'service:base', 'component_0:service:base' ), true ) ) {
					$part                = min( $covered, $row['net_minor'] );
					$row['net_minor']   -= $part;
					$row['gross_minor'] -= $part;
					$covered            -= $part;
				}
			}
			unset( $row );
			TQH_Data::tqh_require( 0 === $covered );
		}
		$weights = array();
		$total   = 0;
		foreach ( $rows as $key => $row ) {
			$weights[ $key . ':net' ] = $row['net_minor'];
			foreach ( $row['taxes'] as $index => $tax ) {
				$weights[ $key . ':tax:' . $index ] = $tax['amount_minor'];
			}
			$total = TQH_Money::tqh_add( $total, $row['gross_minor'] );
		}
		TQH_Data::tqh_require( $total === $balance['total_minor'] - $balance['entitlement_covered_minor'] && $amount <= $balance['due_minor'] && $amount <= $total );
		$allocated = TQH_Money::tqh_apportion( $amount, $weights );
		$result    = array();
		foreach ( $rows as $key => $row ) {
			$row['net_minor']   = $allocated[ $key . ':net' ];
			$row['gross_minor'] = $row['net_minor'];
			foreach ( $row['taxes'] as $index => &$tax ) {
				$tax['amount_minor'] = $allocated[ $key . ':tax:' . $index ];
				$row['gross_minor']  = TQH_Money::tqh_add( $row['gross_minor'], $tax['amount_minor'] );
			}
			unset( $tax, $row['source_id'] );
			if ( 0 < $row['gross_minor'] ) {
				$result[] = $row;
			}
		}
		return $result;
	}

	/**
	 * Bounds readable labels without splitting a multibyte UTF-8 character.
	 *
	 * @since 1.0.0
	 * @param string $label Actual authored or customer-supplied line label.
	 * @return string Safe plain UTF-8 label within the exact storage bound.
	 */
	private static function tqh_label( string $label ): string {
		$label = TQH_Guarded_Text::tqh_plain( $label );
		$label = substr( $label, 0, 191 );
		while ( '' !== $label && 1 !== preg_match( '//u', $label ) ) {
			$label = substr( $label, 0, -1 );
		}
		return '' === $label ? TQH_Guarded_Messages::tqh_get( 'Payment towards existing charges', 'torqueharbor' ) : $label;
	}

	/**
	 * Subtracts actual credited net and tax buckets only from compatible real debits.
	 *
	 * @since 1.0.0
	 * @param array $rows Current positive collection rows, changed in place.
	 * @param array $credit Actual immutable authorized credit line.
	 */
	private static function tqh_reduce( array &$rows, array $credit ): void {
		$signature = static function ( array $line ): string {
			$taxes = array();
			foreach ( $line['taxes'] as $tax ) {
				$taxes[ $tax['code'] ] = $tax['rate_bps'];
			}
			ksort( $taxes );
			return TQH_Data::tqh_json( $taxes );
		};
		$wanted    = $signature( $credit );
		$parts     = array( 'net:base' => $credit['net_minor'] );
		foreach ( $credit['taxes'] as $tax ) {
			$parts[ 'tax:' . $tax['code'] ] = $tax['amount_minor'];
		}
		foreach ( $parts as $part => $amount ) {
			$weights = array();
			foreach ( $rows as $key => $row ) {
				if ( 'gratuity' !== $row['source_id'] && ( 'net:base' === $part || $signature( $row ) === $wanted ) ) {
					$weights[ $key ] = 'net:base' === $part ? $row['net_minor'] : 0;
					foreach ( $row['taxes'] as $tax ) {
						if ( 'tax:' . $tax['code'] === $part ) {
							$weights[ $key ] = $tax['amount_minor'];
						}
					}
				}
			}
			TQH_Data::tqh_require( $amount <= array_sum( $weights ) );
			$allocated = TQH_Money::tqh_apportion( $amount, $weights );
			foreach ( $allocated as $key => $reduction ) {
				if ( 'net:base' === $part ) {
					$rows[ $key ]['net_minor'] -= $reduction;
				} else {
					foreach ( $rows[ $key ]['taxes'] as &$tax ) {
						if ( 'tax:' . $tax['code'] === $part ) {
							$tax['amount_minor'] -= $reduction;
						}
					}
					unset( $tax );
				}
				$rows[ $key ]['gross_minor'] -= $reduction;
			}
		}
	}
}
