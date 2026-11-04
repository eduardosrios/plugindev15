<?php
/**
 * Genuine package accounts and noncash booking coverage.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Preserves paid facts, gross charges and tax while applying actual entitlements.
 *
 * @since 1.0.0
 */
final class TQH_Finance_Packages {
	/**
	 * Opens an account from the actual current purchased definition snapshot.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing purchase guard.
	 * @param int              $purchase_id Actual saved purchase.
	 * @param int              $revision Exact purchase revision.
	 * @param TQH_Actor        $actor Actual owner or package manager.
	 * @return array Genuine persisted financial account.
	 */
	public static function tqh_open( TQH_Unit_Of_Work $unit, int $purchase_id, int $revision, TQH_Actor $actor ): array {
		$purchase = $unit->tqh_get_record( 'package_purchase', TQH_Finance::tqh_positive( $purchase_id ) );
		TQH_Data::tqh_require( null !== $purchase && 0 === $purchase['archived'] && $revision === $purchase['revision'] && 'awaiting_payment' === $purchase['status'] );
		$customer = $unit->tqh_get_record( 'customer', $purchase['customer_id'] );
		TQH_Data::tqh_require( null !== $customer && 0 === $customer['archived'] && 'active' === $customer['status'] && ( TQH_Catalog::tqh_owns_customer( $customer, $actor ) || $actor->tqh_can( 'tqh_manage_catalog' ) || $actor->tqh_can( 'tqh_manage_bookings' ) ) );
		$data       = $purchase['data'];
		$definition = $unit->tqh_get_record( 'package_definition', $purchase['parent_id'] );
		TQH_Data::tqh_require( null !== $definition && 0 === $definition['archived'] && 'active' === $definition['status'] && $definition['id'] === $data['definition_id'] && $definition['revision'] === $data['definition_revision'] && $definition['data'] === $data['definition_snapshot'] && $definition['currency'] === $purchase['currency'] && $definition['quantity'] === $purchase['quantity'] && $definition['data']['pools'] === $data['pools'] );
		$adjusted = TQH_Quote_Discounts::tqh_package( $unit, $definition, $purchase['customer_id'], $data['coupon_code'], $actor );
		TQH_Data::tqh_require( TQH_Data::tqh_json( $adjusted['pricing'] ) === TQH_Data::tqh_json( $data['pricing'] ) && TQH_Data::tqh_json( $adjusted['binding'] ) === TQH_Data::tqh_json( $data['discount_binding'] ) && $adjusted['checkout_policy'] === $data['checkout_policy'] );
		$policy = TQH_Financial_State::tqh_policy( $data['checkout_policy'], $purchase['amount_minor'] );
		TQH_Data::tqh_require( $data['pricing']['gross_minor'] === $purchase['amount_minor'] && 0 === $data['checkout_policy']['tip_minor'] && 'percent' === $data['checkout_policy']['prepayment_kind'] && 10000 === $data['checkout_policy']['prepayment_value'] );
		$existing = $unit->tqh_find_records( 'financial_account', array( 'parent_id' => $purchase_id ), 2, 0 );
		if ( array() !== $existing ) {
			TQH_Data::tqh_require( 1 === count( $existing ) && 0 === $existing[0]['archived'] && 'package_purchase' === $existing[0]['data']['target_type'] && $existing[0]['customer_id'] === $purchase['customer_id'] && $existing[0]['currency'] === $purchase['currency'] && $existing[0]['data']['pricing']['known_charges'] === $data['pricing'] && $existing[0]['data']['policy'] === $data['checkout_policy'] );
			return $existing[0];
		}
		$account = $unit->tqh_save_record(
			'financial_account',
			array(
				'parent_id'    => $purchase_id,
				'customer_id'  => $purchase['customer_id'],
				'owner_id'     => $customer['owner_id'],
				'label'        => $purchase['label'],
				'status'       => 'open',
				'currency'     => $purchase['currency'],
				'amount_minor' => $purchase['amount_minor'],
				'data'         => array(
					'target_type'      => 'package_purchase',
					'mode'             => 'package',
					'target_revision'  => $revision,
					'quote_id'         => 0,
					'quote_revision'   => 0,
					'service_id'       => 0,
					'pricing'          => array(
						'state'              => 'priced',
						'currency'           => $purchase['currency'],
						'exponent'           => TQH_Pricing::tqh_known_currency_exponent( $purchase['currency'] ),
						'known_charges'      => $data['pricing'],
						'repair_total_minor' => $purchase['amount_minor'],
						'security_minor'     => 0,
						'collection_minor'   => $purchase['amount_minor'],
						'rental_terms'       => array(),
						'secondary_display'  => null,
					),
					'agreement'        => array(
						'definition_id'       => $definition['id'],
						'definition_revision' => $definition['revision'],
						'definition_snapshot' => $data['definition_snapshot'],
					),
					'policy'           => $data['checkout_policy'],
					'prepayment_minor' => $policy['prepayment_minor'],
					'fleet_terms'      => $data['discount_binding']['fleet'],
					'invoice_due_at'   => 0 < ( $data['discount_binding']['fleet']['invoice_days'] ?? 0 ) ? gmdate( 'Y-m-d H:i:s', TQH_Resource_Promises::tqh_time( $data['booked_at'] ) + $data['discount_binding']['fleet']['invoice_days'] * 86400 ) : null,
				),
			)
		);
		if ( 0 < $purchase['amount_minor'] ) {
			TQH_Finance::tqh_append(
				$unit,
				$account,
				'charge',
				'debit',
				$purchase['amount_minor'],
				'open:package',
				$actor,
				array(
					'purchase_id'         => $purchase_id,
					'definition_id'       => $definition['id'],
					'definition_revision' => $definition['revision'],
					'lines'               => $data['pricing'],
				)
			);
		}
		TQH_Finance::tqh_finish( $unit, $account, $actor );
		return $unit->tqh_get_record( 'financial_account', $account['id'] );
	}

	/**
	 * Resolves the original service base net, or only the first compound component.
	 *
	 * Every other component, extra, tax and tip remains outside package coverage.
	 *
	 * @since 1.0.0
	 * @param array $pricing Server-issued pricing snapshot.
	 * @return int Original eligible service net in currency minor units.
	 */
	public static function tqh_service_net( array $pricing ): int {
		$found = null;
		foreach ( $pricing['known_charges']['lines'] as $line ) {
			if ( in_array( $line['id'], array( 'service:base', 'component_0:service:base' ), true ) ) {
				TQH_Data::tqh_require( null === $found );
				$found = TQH_Money::tqh_integer( $line['net_minor'] );
			}
		}
		TQH_Data::tqh_require( null !== $found );
		return $found;
	}

	/**
	 * Resolves the exact reciprocal booking, redemption, purchase and account.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing producer guard.
	 * @param int              $account_id Actual booking account.
	 * @param int              $revision Exact account revision.
	 * @param int              $redemption_id Actual saved redemption.
	 * @return array Current account, booking, redemption and purchase.
	 */
	private static function tqh_binding( TQH_Unit_Of_Work $unit, int $account_id, int $revision, int $redemption_id ): array {
		$account    = $unit->tqh_get_record( 'financial_account', TQH_Finance::tqh_positive( $account_id ) );
		$redemption = $unit->tqh_get_record( 'package_redemption', TQH_Finance::tqh_positive( $redemption_id ) );
		TQH_Data::tqh_require( null !== $account && 0 === $account['archived'] && $account['revision'] === $revision && 'booking' === $account['data']['target_type'] && null !== $redemption && 0 === $redemption['archived'] && 1 === $redemption['quantity'] && 1 === $redemption['data']['quantity'] && $redemption['data']['financial_account_id'] === $account_id );
		$booking  = $unit->tqh_get_record( 'booking', $account['parent_id'] );
		$purchase = $unit->tqh_get_record( 'package_purchase', $redemption['parent_id'] );
		TQH_Data::tqh_require( null !== $booking && 0 === $booking['archived'] && null !== $purchase && 0 === $purchase['archived'] && $booking['id'] === $redemption['data']['booking_id'] && $booking['data']['financial_account_id'] === $account_id && $booking['data']['package_redemption_id'] === $redemption_id && $purchase['id'] === $redemption['data']['purchase_id'] && $account['customer_id'] === $booking['customer_id'] && $booking['customer_id'] === $redemption['customer_id'] && $redemption['customer_id'] === $purchase['customer_id'] && $account['vehicle_id'] === $booking['vehicle_id'] && $booking['vehicle_id'] === $redemption['vehicle_id'] && $account['currency'] === $booking['currency'] && $booking['currency'] === $redemption['currency'] && $redemption['currency'] === $purchase['currency'] );
		return array( $account, $booking, $redemption, $purchase );
	}

	/**
	 * Applies one genuine purchased use without inventing a cash payment.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing redemption guard.
	 * @param int              $account_id Actual booking account.
	 * @param int              $revision Exact current account revision.
	 * @param int              $redemption_id Actual saved reciprocal redemption.
	 * @param TQH_Actor        $actor Actual owner or booking manager.
	 * @return array Current account revision and reconciled financial state.
	 */
	public static function tqh_apply( TQH_Unit_Of_Work $unit, int $account_id, int $revision, int $redemption_id, TQH_Actor $actor ): array {
		list( $account, $booking, $redemption, $purchase ) = self::tqh_binding( $unit, $account_id, $revision, $redemption_id );
		TQH_Bookings::tqh_access( $unit, 'booking', $booking['id'], $actor );
		TQH_Data::tqh_require( 'scheduled' === $booking['status'] && 'redeemed' === $redemption['status'] && $booking['revision'] === $redemption['data']['booking_revision'] && 'active' === $purchase['status'] && $purchase['data']['expires_at'] > gmdate( 'Y-m-d H:i:s' ) && $booking['start_at'] < $purchase['data']['expires_at'] );
		$capacity = TQH_Booking_Lifecycle::tqh_capacity( $unit, $booking );
		TQH_Data::tqh_require( 0 === $capacity['archived'] && in_array( $capacity['status'], array( 'held', 'confirmed' ), true ) && ( 'held' !== $capacity['status'] || $capacity['data']['expires_at'] > gmdate( 'Y-m-d H:i:s' ) ) );
		$pool = null;
		foreach ( $purchase['data']['pools'] as $candidate ) {
			if ( $candidate['key'] === $redemption['data']['pool_key'] ) {
				$pool = $candidate;
			}
		}
		TQH_Data::tqh_require( null !== $pool && false === $pool['cover_extras'] && false === $pool['cover_taxes'] && $booking['data']['service_id'] === $redemption['data']['service_id'] && $booking['data']['staff_id'] === $redemption['data']['provider_id'] && in_array( $booking['data']['service_id'], $pool['service_ids'], true ) && ( array() === $pool['provider_ids'] || in_array( $booking['data']['staff_id'], $pool['provider_ids'], true ) ) );
		$purchase_account = $unit->tqh_get_record( 'financial_account', $purchase['data']['financial_account_id'] );
		TQH_Data::tqh_require( null !== $purchase_account && 0 === $purchase_account['archived'] && 'package_purchase' === $purchase_account['data']['target_type'] && $purchase_account['parent_id'] === $purchase['id'] && $purchase_account['customer_id'] === $purchase['customer_id'] && $purchase_account['currency'] === $purchase['currency'] && 0 === TQH_Finance::tqh_balance_in_unit( $unit, $purchase_account['id'] )['due_minor'] );
		$amount = self::tqh_service_net( $account['data']['pricing'] );
		foreach ( TQH_Finance::tqh_entries( $unit, $account_id ) as $entry ) {
			if ( 'entitlement' === $entry['kind'] ) {
				TQH_Data::tqh_require( $entry['data']['redemption_id'] === $redemption_id && $entry['amount_minor'] === $amount );
				return array(
					'id'       => $account_id,
					'revision' => $revision,
					'balance'  => TQH_Finance::tqh_balance_in_unit( $unit, $account_id ),
				);
			}
		}
		if ( 0 < $amount ) {
			TQH_Finance::tqh_append(
				$unit,
				$account,
				'entitlement',
				'credit',
				$amount,
				'entitlement:' . $redemption_id,
				$actor,
				array(
					'redemption_id'     => $redemption_id,
					'purchase_id'       => $purchase['id'],
					'pool_key'          => $pool['key'],
					'booking_id'        => $booking['id'],
					'service_id'        => $booking['data']['service_id'],
					'provider_id'       => $booking['data']['staff_id'],
					'service_net_minor' => $amount,
				)
			);
		}
		return TQH_Finance::tqh_finish( $unit, $account, $actor );
	}

	/**
	 * Restores exactly the original noncash fact after an actual terminal event.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing terminal booking guard.
	 * @param int              $account_id Actual booking account.
	 * @param int              $revision Exact current account revision.
	 * @param int              $redemption_id Actual already-restored redemption.
	 * @param TQH_Actor        $actor Original audit actor, including trusted expiry execution.
	 * @return array Current account revision and reconciled financial state.
	 */
	public static function tqh_restore( TQH_Unit_Of_Work $unit, int $account_id, int $revision, int $redemption_id, TQH_Actor $actor ): array {
		list( $account, $booking, $redemption, $purchase ) = self::tqh_binding( $unit, $account_id, $revision, $redemption_id );
		TQH_Data::tqh_require( in_array( $booking['status'], array( 'canceled', 'rejected', 'expired' ), true ) && 'restored' === $redemption['status'] && is_string( $redemption['data']['restored_at'] ) );
		$coverage = self::tqh_coverage( $unit, $account_id, $redemption_id );
		if ( 0 < $coverage['minor'] ) {
			TQH_Finance::tqh_append(
				$unit,
				$account,
				'entitlement_restore',
				'debit',
				$coverage['minor'],
				'entitlement-restore:' . $redemption_id,
				$actor,
				array(
					'redemption_id'         => $redemption_id,
					'purchase_id'           => $purchase['id'],
					'entitlement_entry_ids' => $coverage['entry_ids'],
					'booking_status'        => $booking['status'],
				)
			);
			return TQH_Finance::tqh_finish( $unit, $account, $actor );
		}
		return array(
			'id'       => $account_id,
			'revision' => $revision,
			'balance'  => TQH_Finance::tqh_balance_in_unit( $unit, $account_id ),
		);
	}

	/**
	 * Reconciles exact noncash coverage after package funding changes.
	 *
	 * An actual refund remains an immutable financial fact. Lost funding removes
	 * its linked booking coverage without erasing the redemption or occupancy.
	 * Repayment restores coverage only for the same unreturned use of an active
	 * purchase. Terminal cancellation still restores the entitlement quota once.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing package financial transaction.
	 * @param array            $purchase Actual current reciprocal purchase.
	 * @param array            $funding Actual current package financial account.
	 * @param TQH_Actor        $actor Original financial audit identity.
	 * @return void
	 */
	public static function tqh_reconcile_funding( TQH_Unit_Of_Work $unit, array $purchase, array $funding, TQH_Actor $actor ): void {
		$customer = $unit->tqh_get_record( 'customer', $purchase['customer_id'] );
		TQH_Data::tqh_require( null !== $customer );
		$private = in_array( $customer['status'], array( 'erasure_pending', 'redacted' ), true ) || ! empty( $customer['data']['privacy_redacted'] );
		$funded  = 0 === TQH_Finance::tqh_balance_in_unit( $unit, $funding['id'] )['due_minor'];
		$offset  = 0;
		do {
			$rows = $unit->tqh_find_records(
				'package_redemption',
				array(
					'parent_id' => $purchase['id'],
					'status'    => 'redeemed',
					'archived'  => 0,
				),
				500,
				$offset
			);
			foreach ( $rows as $redemption ) {
				$account = $unit->tqh_get_record( 'financial_account', $redemption['data']['financial_account_id'] );
				TQH_Data::tqh_require( null !== $account );
				list( $account, $booking, $actual, $bound_purchase ) = self::tqh_binding( $unit, $account['id'], $account['revision'], $redemption['id'] );
				TQH_Data::tqh_require( $actual === $redemption && $bound_purchase === $purchase );
				$coverage = self::tqh_coverage( $unit, $account['id'], $redemption['id'] );
				$desired  = $funded && 'active' === $purchase['status'] && ! in_array( $booking['status'], array( 'canceled', 'rejected', 'expired' ), true ) ? self::tqh_service_net( $account['data']['pricing'] ) : 0;
				if ( $funded && 'active' !== $purchase['status'] ) {
					continue;
				}
				if ( $private ) {
					$desired = min( $desired, $coverage['minor'] );
				}
				if ( $desired === $coverage['minor'] ) {
					continue;
				}
				TQH_Data::tqh_require( 0 === $desired || 0 === $coverage['minor'] );
				$restoring = $desired > $coverage['minor'];
				TQH_Finance::tqh_append(
					$unit,
					$account,
					$restoring ? 'entitlement' : 'entitlement_restore',
					$restoring ? 'credit' : 'debit',
					$restoring ? $desired : $coverage['minor'],
					'package-funding:' . $funding['revision'] . ':' . $redemption['id'],
					$actor,
					array(
						'redemption_id'         => $redemption['id'],
						'purchase_id'           => $purchase['id'],
						'funding_account_id'    => $funding['id'],
						'funding_revision'      => $funding['revision'],
						'entitlement_entry_ids' => $coverage['entry_ids'],
						'funding_restored'      => $restoring,
						'service_net_minor'     => self::tqh_service_net( $account['data']['pricing'] ),
					)
				);
				TQH_Finance::tqh_finish( $unit, $account, $actor );
			}
			$offset += 500;
			$count   = count( $rows );
		} while ( 500 === $count );
	}

	/**
	 * Derives remaining coverage from every original and restoring ledger fact.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing consistent unit.
	 * @param int              $account_id Actual booking account.
	 * @param int              $redemption_id Actual linked redemption.
	 * @return array Exact remaining minor units and original entry identifiers.
	 */
	private static function tqh_coverage( TQH_Unit_Of_Work $unit, int $account_id, int $redemption_id ): array {
		$applied  = 0;
		$restored = 0;
		$ids      = array();
		foreach ( TQH_Finance::tqh_entries( $unit, $account_id ) as $entry ) {
			if ( ( $entry['data']['redemption_id'] ?? 0 ) !== $redemption_id ) {
				continue;
			}
			if ( 'entitlement' === $entry['kind'] ) {
				$applied = TQH_Money::tqh_add( $applied, $entry['amount_minor'] );
				$ids[]   = $entry['id'];
			} elseif ( 'entitlement_restore' === $entry['kind'] ) {
				$restored = TQH_Money::tqh_add( $restored, $entry['amount_minor'] );
			}
		}
		TQH_Data::tqh_require( $restored <= $applied );
		return array(
			'minor'     => $applied - $restored,
			'entry_ids' => $ids,
		);
	}
}
