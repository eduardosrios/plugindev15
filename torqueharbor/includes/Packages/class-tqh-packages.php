<?php
/**
 * Distinct prepaid package purchases and guarded entitlement accounting.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Retains immutable purchase terms independently of appointment status.
 *
 * @since 1.0.0
 */
final class TQH_Packages {
	/**
	 * Registers only fixed actual package commands.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Shared command dispatcher.
	 * @return void
	 */
	public static function tqh_register( TQH_Command_Bus $bus ): void {
		$manager = static fn( array $payload, TQH_Actor $actor ): bool => $actor->tqh_can( 'tqh_manage_catalog' );
		$bus->tqh_register( 'packages.definition.save', array( __CLASS__, 'tqh_save_definition' ), $manager );
		foreach ( array(
			'purchase' => 'tqh_purchase',
			'cancel'   => 'tqh_cancel',
			'redeem'   => 'tqh_redeem',
			'refresh'  => 'tqh_refresh',
		) as $command => $method ) {
			$bus->tqh_register( 'packages.' . $command, array( __CLASS__, $method ), array( 'TQH_Visit_Values', 'tqh_authorize' ) );
		}
		if ( method_exists( 'TQH_Bookings', 'tqh_register_state_consumer' ) ) {
			TQH_Bookings::tqh_register_state_consumer( array( __CLASS__, 'tqh_booking_changed_in_unit' ) );
		}
	}

	/**
	 * Stores a strictly versioned package and real shared service/provider pools.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded unit.
	 * @param array            $payload Exact definition input.
	 * @param TQH_Actor        $actor Actual catalog manager.
	 * @return array Saved definition.
	 */
	public static function tqh_save_definition( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'id', 'revision', 'label', 'active', 'currency', 'price_minor', 'tax_mode', 'taxes', 'validity_seconds', 'minimum_bookings', 'maximum_bookings', 'pools', 'payment_mode' ) );
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_catalog' ) && is_bool( $payload['active'] ) && null !== TQH_Pricing::tqh_known_currency_exponent( $payload['currency'] ) );
		$id       = TQH_Visit_Values::tqh_int( $payload['id'], 0 );
		$revision = TQH_Visit_Values::tqh_int( $payload['revision'], 0 );
		$old      = 0 < $id ? $unit->tqh_get_record( 'package_definition', $id ) : null;
		TQH_Data::tqh_require( 0 === $id ? 0 === $revision : null !== $old && $revision === $old['revision'] && 0 === $old['archived'] );
		$label = TQH_Visit_Values::tqh_text( $payload['label'], 190, true );
		TQH_Visit_Values::tqh_int( $payload['price_minor'], 0, TQH_Money::TQH_MAX_AMOUNT );
		TQH_Visit_Values::tqh_int( $payload['validity_seconds'], 60, 315360000 );
		$minimum = TQH_Visit_Values::tqh_int( $payload['minimum_bookings'], 0, 100 );
		$maximum = TQH_Visit_Values::tqh_int( $payload['maximum_bookings'], $minimum, 100 );
		TQH_Data::tqh_require( in_array( $payload['payment_mode'], array( 'offline', 'online' ), true ) && is_array( $payload['pools'] ) && array_is_list( $payload['pools'] ) && 0 < count( $payload['pools'] ) && 30 >= count( $payload['pools'] ) );
		$pools = array();
		$total = 0;
		foreach ( $payload['pools'] as $pool ) {
			TQH_Data::tqh_require( is_array( $pool ) );
			TQH_Bookings::tqh_keys( $pool, array( 'key', 'label', 'quantity', 'service_ids', 'provider_ids', 'cover_extras', 'cover_taxes' ) );
			TQH_Data::tqh_require( is_string( $pool['key'] ) && 1 === preg_match( '/^[a-z][a-z0-9_]{0,39}$/D', $pool['key'] ) && ! isset( $pools[ $pool['key'] ] ) && false === $pool['cover_extras'] && false === $pool['cover_taxes'] );
			$pool['label']        = TQH_Visit_Values::tqh_text( $pool['label'], 190, true );
			$pool['quantity']     = TQH_Visit_Values::tqh_int( $pool['quantity'], 1, 10000 );
			$pool['service_ids']  = TQH_Visit_Values::tqh_ids( $unit, 'service', $pool['service_ids'] );
			$pool['provider_ids'] = TQH_Visit_Values::tqh_ids( $unit, 'resource', $pool['provider_ids'] );
			TQH_Data::tqh_require( array() !== $pool['service_ids'] );
			$total                 = TQH_Money::tqh_add( $total, $pool['quantity'], 100000 );
			$pools[ $pool['key'] ] = $pool;
		}
		TQH_Data::tqh_require( $maximum <= $total );
		$pricing = TQH_Quote_Math::tqh_totals(
			array(
				array(
					'id'                => 'package',
					'label'             => $label,
					'amount_minor'      => $payload['price_minor'],
					'discount_minor'    => 0,
					'discount_eligible' => true,
					'tax_mode'          => $payload['tax_mode'],
					'taxes'             => $payload['taxes'],
				),
			)
		);
		$data    = array(
			'pools'            => array_values( $pools ),
			'pricing'          => $pricing,
			'validity_seconds' => $payload['validity_seconds'],
			'minimum_bookings' => $minimum,
			'maximum_bookings' => $maximum,
			'checkout_policy'  => array(
				'payment_mode'     => $payload['payment_mode'],
				'prepayment_kind'  => 'percent',
				'prepayment_value' => 10000,
				'tip_minor'        => 0,
			),
		);
		$values  = array(
			'label'        => $label,
			'status'       => $payload['active'] ? 'active' : 'inactive',
			'currency'     => $payload['currency'],
			'amount_minor' => $pricing['gross_minor'],
			'quantity'     => $total,
			'data'         => $data,
		);
		if ( 0 < $id ) {
			$values['id'] = $id;
		}
		return $unit->tqh_save_record( 'package_definition', $values, 0 < $id ? $revision : null );
	}

	/**
	 * Creates a separate actual purchase and a genuine package financial account.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded unit.
	 * @param array            $payload Exact definition/revision/customer and chosen bookings.
	 * @param TQH_Actor        $actor Actual current owner or manager.
	 * @return array Purchase and genuine account identity.
	 */
	public static function tqh_purchase( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'definition_id', 'definition_revision', 'customer_id', 'bookings' ), array( 'coupon_code' ) );
		$definition = TQH_Visit_Values::tqh_active( $unit, 'package_definition', TQH_Visit_Values::tqh_int( $payload['definition_id'] ) );
		TQH_Data::tqh_require( TQH_Visit_Values::tqh_int( $payload['definition_revision'] ) === $definition['revision'] && is_array( $payload['bookings'] ) && array_is_list( $payload['bookings'] ) );
		$customer = TQH_Visit_Values::tqh_customer( $unit, TQH_Visit_Values::tqh_int( $payload['customer_id'] ), $actor );
		$data     = $definition['data'];
		$code     = $payload['coupon_code'] ?? '';
		TQH_Data::tqh_require( is_string( $code ) );
		$adjusted = TQH_Quote_Discounts::tqh_package( $unit, $definition, $customer['id'], $code, $actor );
		TQH_Data::tqh_require( count( $payload['bookings'] ) >= $data['minimum_bookings'] && count( $payload['bookings'] ) <= $data['maximum_bookings'] );
		$selected_ids   = array();
		$selected_pools = array();
		foreach ( $payload['bookings'] as $selected ) {
			TQH_Data::tqh_require( is_array( $selected ) );
			TQH_Bookings::tqh_keys( $selected, array( 'id', 'revision', 'pool_key' ) );
			$booking = TQH_Bookings::tqh_access( $unit, 'booking', TQH_Visit_Values::tqh_int( $selected['id'] ), $actor );
			$pool    = self::tqh_pool( $definition, $selected['pool_key'] );
			TQH_Data::tqh_require( ! in_array( $booking['id'], $selected_ids, true ) && $booking['revision'] === $selected['revision'] && $booking['customer_id'] === $customer['id'] && 'scheduled' === $booking['status'] && $booking['currency'] === $definition['currency'] && 0 === ( $booking['data']['package_redemption_id'] ?? 0 ) );
			$service  = TQH_Visit_Values::tqh_active( $unit, 'service', $booking['data']['service_id'] );
			$provider = $booking['data']['staff_id'];
			TQH_Data::tqh_require( in_array( $service['id'], $pool['service_ids'], true ) && ( array() === $pool['provider_ids'] || in_array( $provider, $pool['provider_ids'], true ) ) );
			if ( 0 < $provider ) {
				TQH_Data::tqh_require( TQH_Resources::tqh_eligible( TQH_Visit_Values::tqh_active( $unit, 'resource', $provider ), $service['id'], $booking['location_id'], 'staff' ) );
			}
			$selected_ids[]                 = $booking['id'];
			$selected_pools[ $pool['key'] ] = 1 + ( $selected_pools[ $pool['key'] ] ?? 0 );
			TQH_Data::tqh_require( $selected_pools[ $pool['key'] ] <= $pool['quantity'] );
		}       self::tqh_require_finance( 'tqh_open_package_in_unit' );
		$purchase                     = $unit->tqh_save_record(
			'package_purchase',
			array(
				'parent_id'    => $definition['id'],
				'owner_id'     => $customer['owner_id'],
				'customer_id'  => $customer['id'],
				'label'        => $definition['label'],
				'status'       => 'awaiting_payment',
				'currency'     => $definition['currency'],
				'amount_minor' => $adjusted['pricing']['gross_minor'],
				'quantity'     => $definition['quantity'],
				'data'         => array(
					'definition_id'        => $definition['id'],
					'definition_revision'  => $definition['revision'],
					'definition_snapshot'  => $definition['data'],
					'pools'                => $data['pools'],
					'pricing'              => $adjusted['pricing'],
					'checkout_policy'      => $adjusted['checkout_policy'],
					'discount_binding'     => $adjusted['binding'],
					'coupon_code'          => $code,
					'booked_at'            => gmdate( 'Y-m-d H:i:s' ),
					'financial_account_id' => 0,
					'activated_at'         => null,
					'expires_at'           => null,
					'validity_seconds'     => $data['validity_seconds'],
					'selected_bookings'    => $payload['bookings'],
				),
			)
		);
		$account                      = TQH_Finance::tqh_open_package_in_unit( $unit, $purchase['id'], $purchase['revision'], $actor );
		$data                         = $purchase['data'];
		$data['financial_account_id'] = $account['id'];
		$purchase                     = $unit->tqh_save_record(
			'package_purchase',
			array(
				'id'   => $purchase['id'],
				'data' => $data,
			),
			$purchase['revision']
		);
		TQH_Discounts::tqh_consume_in_unit( $unit, $adjusted['binding'], $purchase, $actor );
		$purchase = self::tqh_reconcile_in_unit( $unit, $purchase, $actor );
		foreach ( $payload['bookings'] as $selected ) {
			TQH_Data::tqh_require( is_array( $selected ) );
			TQH_Bookings::tqh_keys( $selected, array( 'id', 'revision', 'pool_key' ) );
			$booking = TQH_Bookings::tqh_access( $unit, 'booking', TQH_Visit_Values::tqh_int( $selected['id'] ), $actor );
			TQH_Data::tqh_require( $booking['customer_id'] === $customer['id'] && TQH_Visit_Values::tqh_int( $selected['revision'] ) === $booking['revision'] );
			self::tqh_pool( $purchase, $selected['pool_key'] );
			if ( 'active' === $purchase['status'] ) {
				$result   = self::tqh_redeem_in_unit( $unit, $purchase['id'], $purchase['revision'], $selected['pool_key'], $booking['id'], $booking['revision'], $actor );
				$purchase = $result['purchase'];
			}
		}
		TQH_Visit_Values::tqh_event( $unit, $purchase, 'package.purchased', $actor );
		return array(
			'purchase'   => $purchase,
			'account_id' => $account['id'],
		);
	}

	/**
	 * Resolves real financial eligibility and records first activation/expiry.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing unit.
	 * @param array            $purchase Actual current purchase.
	 * @param TQH_Actor        $actor Actual audit identity.
	 * @return array Current reconciled purchase.
	 */
	public static function tqh_reconcile_in_unit( TQH_Unit_Of_Work $unit, array $purchase, TQH_Actor $actor ): array {
		if ( in_array( $purchase['status'], array( 'canceled', 'expired' ), true ) ) {
			return $purchase;
		}
		$account = $unit->tqh_get_record( 'financial_account', $purchase['data']['financial_account_id'] );
		TQH_Data::tqh_require( null !== $account && 'package_purchase' === $account['data']['target_type'] && $account['parent_id'] === $purchase['id'] && $account['customer_id'] === $purchase['customer_id'] && $account['currency'] === $purchase['currency'] );
		$balance = TQH_Finance::tqh_balance_in_unit( $unit, $account['id'] );
		$now     = gmdate( 'Y-m-d H:i:s' );
		$data    = $purchase['data'];
		$status  = $purchase['status'];
		if ( null !== $data['expires_at'] && $data['expires_at'] <= $now ) {
			$status = 'expired';
		} elseif ( 0 === $balance['due_minor'] ) {
			$status = 'active';
			if ( null === $data['activated_at'] ) {
				$data['activated_at'] = $now;
				$data['expires_at']   = gmdate( 'Y-m-d H:i:s', time() + $data['validity_seconds'] );
			}
		} else {
			$status = 'awaiting_payment';
		}
		if ( $status === $purchase['status'] && $data === $purchase['data'] ) {
			return $purchase;
		}
		$purchase = $unit->tqh_save_record(
			'package_purchase',
			array(
				'id'     => $purchase['id'],
				'status' => $status,
				'data'   => $data,
			),
			$purchase['revision']
		);
		TQH_Visit_Values::tqh_event( $unit, $purchase, 'package.' . $status, $actor );
		return $purchase;
	}

	/**
	 * Refreshes one exact owned purchase without inventing a payment fact.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing unit.
	 * @param array            $payload Exact purchase id/revision.
	 * @param TQH_Actor        $actor Actual owner/manager.
	 * @return array Current purchase and remaining uses.
	 */
	public static function tqh_refresh( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'id', 'revision' ) );
		$purchase = TQH_Visit_Values::tqh_owned( $unit, 'package_purchase', TQH_Visit_Values::tqh_int( $payload['id'] ), $actor, TQH_Visit_Values::tqh_int( $payload['revision'] ) );
		$purchase = self::tqh_reconcile_in_unit( $unit, $purchase, $actor );
		return array(
			'purchase'  => $purchase,
			'remaining' => self::tqh_remaining( $unit, $purchase ),
		);
	}

	/**
	 * Cancels future entitlement use without erasing usage or refunding money.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing unit.
	 * @param array            $payload Exact purchase id/revision/reason.
	 * @param TQH_Actor        $actor Actual owner/manager.
	 * @return array Canceled purchase.
	 */
	public static function tqh_cancel( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'id', 'revision', 'reason' ) );
		$purchase = TQH_Visit_Values::tqh_owned( $unit, 'package_purchase', TQH_Visit_Values::tqh_int( $payload['id'] ), $actor, TQH_Visit_Values::tqh_int( $payload['revision'] ) );
		TQH_Data::tqh_require( in_array( $purchase['status'], array( 'active', 'awaiting_payment' ), true ) );
		$purchase = $unit->tqh_save_record(
			'package_purchase',
			array(
				'id'     => $purchase['id'],
				'status' => 'canceled',
			),
			$purchase['revision']
		);
		TQH_Visit_Values::tqh_event( $unit, $purchase, 'package.canceled', $actor, array( 'reason' => TQH_Visit_Values::tqh_text( $payload['reason'] ) ) );
		return $purchase;
	}

	/**
	 * Resolves a named immutable purchase pool.
	 *
	 * @since 1.0.0
	 * @param array $purchase Actual purchase.
	 * @param mixed $key Typed pool key.
	 * @return array Exact purchased pool.
	 */
	public static function tqh_pool( array $purchase, mixed $key ): array {
		TQH_Data::tqh_require( is_string( $key ) );
		foreach ( $purchase['data']['pools'] as $pool ) {
			if ( $pool['key'] === $key ) {
				return $pool;
			}
		}
		TQH_Domain_Exception::tqh_raise( 'tqh_package_pool', TQH_Guarded_Messages::tqh_get( 'This package does not include the selected entitlement pool.', 'torqueharbor' ) );
	}

	/**
	 * Counts all current un-restored uses without a first-page truncation.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing unit.
	 * @param array            $purchase Actual purchase.
	 * @return array Pool keys mapped to exact remaining uses.
	 */
	public static function tqh_remaining( TQH_Unit_Of_Work $unit, array $purchase ): array {
		$remaining = array_column( $purchase['data']['pools'], 'quantity', 'key' );
		$offset    = 0;
		do {
			$page = $unit->tqh_find_records(
				'package_redemption',
				array(
					'parent_id' => $purchase['id'],
					'status'    => 'redeemed',
				),
				500,
				$offset
			);
			foreach ( $page as $row ) {
				$key = $row['data']['pool_key'];
				TQH_Data::tqh_require( isset( $remaining[ $key ] ) && 1 === $row['quantity'] && 0 < $remaining[ $key ] );
				--$remaining[ $key ];
			}
			$offset += 500;
			$more    = 500 === count( $page );
		} while ( $more );
		return $remaining;
	}

	/**
	 * Handles the exact customer-facing redemption payload.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing unit.
	 * @param array            $payload Exact purchase/pool/booking revisions.
	 * @param TQH_Actor        $actor Actual owner/manager.
	 * @return array Genuine redemption outcome.
	 */
	public static function tqh_redeem( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'purchase_id', 'purchase_revision', 'pool_key', 'booking_id', 'booking_revision' ) );
		return self::tqh_redeem_in_unit( $unit, TQH_Visit_Values::tqh_int( $payload['purchase_id'] ), TQH_Visit_Values::tqh_int( $payload['purchase_revision'] ), $payload['pool_key'], TQH_Visit_Values::tqh_int( $payload['booking_id'] ), TQH_Visit_Values::tqh_int( $payload['booking_revision'] ), $actor );
	}

	/**
	 * Atomically redeems one actual booking against one purchased pool.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing booking guard.
	 * @param int              $purchase_id Actual purchase.
	 * @param int              $purchase_revision Exact current purchase revision.
	 * @param string           $pool_key Actual purchased pool key.
	 * @param int              $booking_id Actual existing booking.
	 * @param int              $booking_revision Exact current booking revision.
	 * @param TQH_Actor        $actor Actual owner/manager.
	 * @return array Refreshed purchase, booking and redemption.
	 */
	public static function tqh_redeem_in_unit( TQH_Unit_Of_Work $unit, int $purchase_id, int $purchase_revision, string $pool_key, int $booking_id, int $booking_revision, TQH_Actor $actor ): array {
		$purchase = TQH_Visit_Values::tqh_owned( $unit, 'package_purchase', $purchase_id, $actor, $purchase_revision );
		$purchase = self::tqh_reconcile_in_unit( $unit, $purchase, $actor );
		TQH_Data::tqh_require( 'active' === $purchase['status'] && $purchase['data']['expires_at'] > gmdate( 'Y-m-d H:i:s' ) );
		$pool    = self::tqh_pool( $purchase, $pool_key );
		$booking = TQH_Bookings::tqh_access( $unit, 'booking', $booking_id, $actor );
		TQH_Data::tqh_require( $booking['revision'] === $booking_revision && $booking['customer_id'] === $purchase['customer_id'] && $booking['currency'] === $purchase['currency'] && 'scheduled' === $booking['status'] && 0 === ( $booking['data']['package_redemption_id'] ?? 0 ) );
		$capacity = TQH_Booking_Lifecycle::tqh_capacity( $unit, $booking );
		TQH_Data::tqh_require( in_array( $capacity['status'], array( 'held', 'confirmed' ), true ) && ( 'held' !== $capacity['status'] || $capacity['data']['expires_at'] > gmdate( 'Y-m-d H:i:s' ) ) );
		TQH_Data::tqh_require( $booking['start_at'] < $purchase['data']['expires_at'] );
		$service  = TQH_Visit_Values::tqh_active( $unit, 'service', $booking['data']['service_id'] );
		$provider = $booking['data']['staff_id'];
		TQH_Data::tqh_require( in_array( $service['id'], $pool['service_ids'], true ) && 0 < self::tqh_remaining( $unit, $purchase )[ $pool_key ] );
		if ( 0 < $provider ) {
			$resource = TQH_Visit_Values::tqh_active( $unit, 'resource', $provider );
			TQH_Data::tqh_require( TQH_Resources::tqh_eligible( $resource, $service['id'], $booking['location_id'], 'staff' ) );
		}
		TQH_Data::tqh_require( array() === $pool['provider_ids'] || in_array( $provider, $pool['provider_ids'], true ) );
		self::tqh_require_finance( 'tqh_apply_entitlement_in_unit' );
		$account = $unit->tqh_get_record( 'financial_account', $booking['data']['financial_account_id'] );
		TQH_Data::tqh_require( null !== $account && 'booking' === $account['data']['target_type'] && $account['parent_id'] === $booking['id'] && $account['customer_id'] === $purchase['customer_id'] );
		$redemption                    = $unit->tqh_save_record(
			'package_redemption',
			array(
				'parent_id'   => $purchase['id'],
				'customer_id' => $purchase['customer_id'],
				'vehicle_id'  => $booking['vehicle_id'],
				'owner_id'    => $purchase['owner_id'],
				'status'      => 'redeemed',
				'quantity'    => 1,
				'currency'    => $booking['currency'],
				'label'       => $pool['label'],
				'data'        => array(
					'purchase_id'          => $purchase['id'],
					'pool_key'             => $pool_key,
					'booking_id'           => $booking['id'],
					'booking_revision'     => $booking['revision'] + 1,
					'service_id'           => $service['id'],
					'provider_id'          => $provider,
					'quantity'             => 1,
					'financial_account_id' => $account['id'],
					'restored_at'          => null,
				),
			)
		);
		$data                          = $booking['data'];
		$data['package_redemption_id'] = $redemption['id'];
		$booking                       = $unit->tqh_save_record(
			'booking',
			array(
				'id'   => $booking['id'],
				'data' => $data,
			),
			$booking['revision']
		);
		$state                         = TQH_Finance::tqh_apply_entitlement_in_unit( $unit, $account['id'], $account['revision'], $redemption['id'], $actor );
		$purchase                      = $unit->tqh_save_record(
			'package_purchase',
			array(
				'id'       => $purchase['id'],
				'quantity' => max( 0, $purchase['quantity'] - 1 ),
			),
			$purchase['revision']
		);
		TQH_Visit_Values::tqh_event( $unit, $redemption, 'package.redeemed', $actor, array( 'account_id' => $account['id'] ) );
		return array(
			'purchase'        => $purchase,
			'booking'         => $unit->tqh_get_record( 'booking', $booking['id'] ),
			'redemption'      => $redemption,
			'financial_state' => $state,
		);
	}

	/**
	 * Restores a genuine canceled/rejected/expired booking use exactly once.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing booking mutation guard.
	 * @param array            $booking Actual freshly saved booking.
	 * @param string           $event Actual terminal booking event.
	 * @param TQH_Actor        $actor Original audit identity, never impersonated.
	 * @return void
	 */
	public static function tqh_booking_changed_in_unit( TQH_Unit_Of_Work $unit, array $booking, string $event, TQH_Actor $actor ): void {
		$id = $booking['data']['package_redemption_id'] ?? 0;
		if ( 0 === $id || ! in_array( $event, array( 'canceled', 'rejected', 'expired' ), true ) ) {
			return;
		}
		$current = $unit->tqh_get_record( 'booking', $booking['id'] );
		TQH_Data::tqh_require( $current === $booking && $booking['status'] === $event );
		$redemption = $unit->tqh_get_record( 'package_redemption', $id );
		TQH_Data::tqh_require( null !== $redemption && $redemption['data']['booking_id'] === $booking['id'] && $redemption['customer_id'] === $booking['customer_id'] && $redemption['vehicle_id'] === $booking['vehicle_id'] );
		if ( 'restored' === $redemption['status'] ) {
			return;
		}
		TQH_Data::tqh_require( 'redeemed' === $redemption['status'] );
		self::tqh_require_finance( 'tqh_restore_entitlement_in_unit' );
		$purchase = $unit->tqh_get_record( 'package_purchase', $redemption['parent_id'] );
		$account  = $unit->tqh_get_record( 'financial_account', $redemption['data']['financial_account_id'] );
		TQH_Data::tqh_require( null !== $purchase && null !== $account && $purchase['customer_id'] === $booking['customer_id'] && $account['parent_id'] === $booking['id'] && 'booking' === $account['data']['target_type'] );
		$data                = $redemption['data'];
		$data['restored_at'] = gmdate( 'Y-m-d H:i:s' );
		$redemption          = $unit->tqh_save_record(
			'package_redemption',
			array(
				'id'     => $id,
				'status' => 'restored',
				'data'   => $data,
			),
			$redemption['revision']
		);
		TQH_Finance::tqh_restore_entitlement_in_unit( $unit, $account['id'], $account['revision'], $id, $actor );
		$purchase = $unit->tqh_save_record(
			'package_purchase',
			array(
				'id'       => $purchase['id'],
				'quantity' => $purchase['quantity'] + 1,
			),
			$purchase['revision']
		);
		TQH_Visit_Values::tqh_event( $unit, $redemption, 'package.restored', $actor );
	}

	/**
	 * Revalidates an existing use against exact current rescheduled booking facts.
	 *
	 * It consumes no additional unit and cannot silently choose another pool.
	 * Finance separately rejects changes to the original covered service amount.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing reschedule guard.
	 * @param array            $booking Actual newly saved current booking.
	 * @param TQH_Actor        $actor Actual rescheduling actor.
	 * @return void
	 */
	public static function tqh_revalidate_booking_in_unit( TQH_Unit_Of_Work $unit, array $booking, TQH_Actor $actor ): void {
		$id = $booking['data']['package_redemption_id'] ?? 0;
		if ( 0 === $id ) {
			return;
		}
		TQH_Data::tqh_require( $booking === $unit->tqh_get_record( 'booking', $booking['id'] ) );
		TQH_Visit_Values::tqh_customer( $unit, $booking['customer_id'], $actor );
		$redemption = $unit->tqh_get_record( 'package_redemption', $id );
		TQH_Data::tqh_require( null !== $redemption && 'redeemed' === $redemption['status'] && $redemption['data']['booking_id'] === $booking['id'] && $redemption['customer_id'] === $booking['customer_id'] && $redemption['vehicle_id'] === $booking['vehicle_id'] && $redemption['data']['financial_account_id'] === $booking['data']['financial_account_id'] );
		$purchase = $unit->tqh_get_record( 'package_purchase', $redemption['parent_id'] );
		TQH_Data::tqh_require( null !== $purchase && 0 === $purchase['archived'] && 'active' === $purchase['status'] && $purchase['customer_id'] === $booking['customer_id'] && $purchase['currency'] === $booking['currency'] && $purchase['data']['expires_at'] > gmdate( 'Y-m-d H:i:s' ) && $booking['start_at'] < $purchase['data']['expires_at'] );
		$pool     = self::tqh_pool( $purchase, $redemption['data']['pool_key'] );
		$service  = TQH_Visit_Values::tqh_active( $unit, 'service', $booking['data']['service_id'] );
		$provider = $booking['data']['staff_id'];
		TQH_Data::tqh_require( $service['id'] === $redemption['data']['service_id'] && $provider === $redemption['data']['provider_id'] && in_array( $service['id'], $pool['service_ids'], true ) && ( array() === $pool['provider_ids'] || in_array( $provider, $pool['provider_ids'], true ) ) );
		if ( 0 < $provider ) {
			$resource = TQH_Visit_Values::tqh_active( $unit, 'resource', $provider );
			TQH_Data::tqh_require( TQH_Resources::tqh_eligible( $resource, $service['id'], $booking['location_id'], 'staff' ) );
		}
		$account = $unit->tqh_get_record( 'financial_account', $purchase['data']['financial_account_id'] );
		TQH_Data::tqh_require( null !== $account && 'package_purchase' === $account['data']['target_type'] && $account['parent_id'] === $purchase['id'] && 0 === TQH_Finance::tqh_balance_in_unit( $unit, $account['id'] )['due_minor'] );
	}

	/**
	 * Reconciles only a genuine reciprocal package account after financial facts.
	 *
	 * Coverage reconciliation changes only linked booking accounts, never its own.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing financial guard.
	 * @param array            $account Actual current account.
	 * @param TQH_Actor        $actor Original financial audit identity.
	 * @return void
	 */
	public static function tqh_finance_changed_in_unit( TQH_Unit_Of_Work $unit, array $account, TQH_Actor $actor ): void {
		TQH_Data::tqh_require( 'package_purchase' === $account['data']['target_type'] );
		$purchase = $unit->tqh_get_record( 'package_purchase', $account['parent_id'] );
		TQH_Data::tqh_require( null !== $purchase && $purchase['customer_id'] === $account['customer_id'] && $purchase['currency'] === $account['currency'] );
		if ( 0 === $purchase['data']['financial_account_id'] ) {
			return;
		}
		TQH_Data::tqh_require( $purchase['data']['financial_account_id'] === $account['id'] );
		$customer = $unit->tqh_get_record( 'customer', $purchase['customer_id'] );
		TQH_Data::tqh_require( null !== $customer );
		if ( in_array( $customer['status'], array( 'erasure_pending', 'redacted' ), true ) || ! empty( $customer['data']['privacy_redacted'] ) ) {
			$expired = null !== $purchase['data']['expires_at'] && $purchase['data']['expires_at'] <= gmdate( 'Y-m-d H:i:s' );
			$due     = TQH_Finance::tqh_balance_in_unit( $unit, $account['id'] )['due_minor'];
			$status  = $purchase['status'];
			if ( in_array( $status, array( 'active', 'awaiting_payment' ), true ) && $expired ) {
				$status = 'expired';
			} elseif ( 'active' === $status && 0 < $due ) {
				$status = 'awaiting_payment';
			}
			if ( $status !== $purchase['status'] ) {
				$purchase = $unit->tqh_save_record(
					'package_purchase',
					array(
						'id'     => $purchase['id'],
						'status' => $status,
					),
					$purchase['revision']
				);
			}
			TQH_Finance_Packages::tqh_reconcile_funding( $unit, $purchase, $account, $actor );
			return;
		}
		$purchase = self::tqh_reconcile_in_unit( $unit, $purchase, $actor );
		TQH_Finance_Packages::tqh_reconcile_funding( $unit, $purchase, $account, $actor );
	}

	/**
	 * Fails honestly when the actual parent-owned financial consumer is absent.
	 *
	 * @since 1.0.0
	 * @param string $method Fixed internal helper name.
	 * @return void
	 */
	private static function tqh_require_finance( string $method ): void {
		if ( ! method_exists( 'TQH_Finance', $method ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_package_finance', TQH_Guarded_Messages::tqh_get( 'Package accounting is unavailable. No entitlement or payment was accepted.', 'torqueharbor' ) );
		}
	}
}
