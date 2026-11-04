<?php
/**
 * Trusted current coupon/fleet pricing and real target redemption.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Extends existing financial math without accepting browser prices.
 *
 * @since 1.0.0
 */
final class TQH_Discounts {
	/**
	 * Finds one immutable actual component on a persisted compound booking.
	 *
	 * @since 1.0.0
	 * @param array  $target Actual current booking, verified by the caller.
	 * @param string $key Exact server-owned component key.
	 * @return array Original component selection and financial snapshot.
	 */
	private static function tqh_component( array $target, string $key ): array {
		TQH_Data::tqh_require( 'booking' === $target['type'] && is_array( $target['data']['compound']['compiled']['components'] ?? null ) );
		$found = null;
		foreach ( $target['data']['compound']['compiled']['components'] as $component ) {
			if ( $component['key'] === $key ) {
				TQH_Data::tqh_require( null === $found );
				$found = $component;
			}
		}
		TQH_Data::tqh_require( null !== $found );
		return $found;
	}

	/**
	 * Registers the one bounded corporate customer-terms command.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Actual shared command dispatcher.
	 */
	public static function tqh_register( TQH_Command_Bus $bus ): void {
		$bus->tqh_register( 'discounts.fleet.save', array( __CLASS__, 'tqh_save_fleet' ), array( 'TQH_Coupons', 'tqh_authorize' ) );
	}

	/**
	 * Returns native typed corporate controls without a second rules platform.
	 *
	 * @since 1.0.0
	 * @return array Fixed fields for one actual customer's terms.
	 */
	public static function tqh_fleet_fields(): array {
		$base = TQH_Coupons::tqh_fields();
		return array_merge(
			array_intersect_key( $base, array_flip( array( 'label', 'active', 'currency', 'kind', 'value', 'min_total_minor' ) ) ),
			array(
				'customer_id'  => array_merge( TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Corporate or fleet customer', 'torqueharbor' ), 0, PHP_INT_MAX, 1 ), array( 'record_type' => 'customer' ) ),
				'payment_mode' => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Payment terms', 'torqueharbor' ), array( 'unchanged', 'offline' ), 'unchanged' ),
				'invoice_days' => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Invoice due in days', 'torqueharbor' ), 0, 365 ),
			)
		);
	}

	/**
	 * Saves one customer's explicit current corporate discount/payment terms.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded unit.
	 * @param array            $payload Exact id/revision plus native typed terms.
	 * @param TQH_Actor        $actor Current catalog manager.
	 * @return array Actual saved terms record.
	 */
	public static function tqh_save_fleet( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Discount_Values::tqh_shape( $payload, array_merge( array( 'id', 'revision' ), array_keys( self::tqh_fleet_fields() ) ) );
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_catalog' ) );
		$id       = TQH_Discount_Values::tqh_int( $payload['id'], 0, PHP_INT_MAX );
		$revision = TQH_Discount_Values::tqh_int( $payload['revision'], 0, PHP_INT_MAX );
		$old      = 0 < $id ? $unit->tqh_get_record( 'fleet_terms', $id ) : null;
		TQH_Data::tqh_require( 0 === $id ? 0 === $revision : null !== $old && 0 === $old['archived'] && $old['revision'] === $revision );
		unset( $payload['id'], $payload['revision'] );
		$data = TQH_Catalog_Values::tqh_validate( $payload, self::tqh_fleet_fields() );
		TQH_Data::tqh_require( 0 === $data['invoice_days'] || 'offline' === $data['payment_mode'] );
		TQH_Discount_Values::tqh_ids( $unit, 'customer', array( $data['customer_id'] ) );
		TQH_Data::tqh_require( null !== TQH_Pricing::tqh_known_currency_exponent( $data['currency'] ) && ( 'percent' !== $data['kind'] || 10000 >= $data['value'] ) );
		foreach ( TQH_Discount_Values::tqh_rows(
			$unit,
			'fleet_terms',
			array(
				'customer_id' => $data['customer_id'],
				'status'      => 'active',
				'archived'    => 0,
			)
		) as $other ) {
			TQH_Data::tqh_require( ! $data['active'] || $other['id'] === $id );
		}
		$values = array(
			'customer_id' => $data['customer_id'],
			'label'       => $data['label'],
			'status'      => $data['active'] ? 'active' : 'inactive',
			'currency'    => $data['currency'],
			'data'        => $data,
		);
		if ( 0 < $id ) {
			$values['id'] = $id;
		}
		return $unit->tqh_save_record( 'fleet_terms', $values, 0 < $id ? $revision : null );
	}

	/**
	 * Checks current typed customer/definition identities for a trusted price context.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current same unit.
	 * @param array            $context Fixed server-only context with actual financial inputs.
	 * @param TQH_Actor        $actor Actual owner or authorized operational manager.
	 * @return array Current active customer.
	 */
	private static function tqh_context( TQH_Unit_Of_Work $unit, array $context, TQH_Actor $actor ): array {
		$required = array( 'target_type', 'target_id', 'customer_id', 'currency', 'lines', 'code', 'at' );
		TQH_Data::tqh_require( ! array_diff( $required, array_keys( $context ) ) && ! array_diff( array_keys( $context ), array_merge( $required, array( 'existing_target', 'existing_component' ) ) ) && in_array( $context['target_type'], array( 'service', 'package' ), true ) && is_array( $context['lines'] ) && is_string( $context['code'] ) && 64 >= strlen( $context['code'] ) );
		TQH_Discount_Values::tqh_date( $context['at'] );
		TQH_Data::tqh_require( null !== $context['at'] && null !== TQH_Pricing::tqh_known_currency_exponent( $context['currency'] ) );
		$customer   = $unit->tqh_get_record( 'customer', TQH_Discount_Values::tqh_int( $context['customer_id'], 1, PHP_INT_MAX ) );
		$definition = $unit->tqh_get_record( 'service' === $context['target_type'] ? 'service' : 'package_definition', TQH_Discount_Values::tqh_int( $context['target_id'], 1, PHP_INT_MAX ) );
		TQH_Data::tqh_require( null !== $customer && 0 === $customer['archived'] && 'active' === $customer['status'] && null !== $definition && 0 === $definition['archived'] && 'active' === $definition['status'] && $context['currency'] === $definition['currency'] );
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_catalog' ) || $actor->tqh_can( 'tqh_manage_bookings' ) || $actor->tqh_can( 'tqh_manage_rentals' ) || $actor->tqh_can( 'tqh_manage_payments' ) || TQH_Catalog::tqh_owns_customer( $customer, $actor ) );
		return $customer;
	}

	/**
	 * Finds the exact current coupon without revealing unavailable private codes.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current same unit.
	 * @param string           $code Exact supplied code.
	 * @return array One unambiguous active definition.
	 */
	private static function tqh_coupon( TQH_Unit_Of_Work $unit, string $code ): array {
		$found = array();
		foreach ( TQH_Discount_Values::tqh_rows(
			$unit,
			'coupon',
			array(
				'code'     => strtolower( $code ),
				'status'   => 'active',
				'archived' => 0,
			)
		) as $row ) {
			if ( ! $row['data']['case_sensitive'] || $row['data']['code'] === $code ) {
				$found[] = $row;
			}
		}
		if ( 1 !== count( $found ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_coupon_unavailable', TQH_Guarded_Messages::tqh_get( 'This code is unavailable for the current selection.', 'torqueharbor' ) );
		}
		return $found[0];
	}

	/**
	 * Checks current eligibility/usage, excluding only a proven same-target use.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded or read unit.
	 * @param array            $coupon Actual current coupon record.
	 * @param array            $context Validated trusted price context.
	 * @param int              $eligible Current eligible amount before this coupon.
	 */
	private static function tqh_check( TQH_Unit_Of_Work $unit, array $coupon, array $context, int $eligible ): void {
		$data     = $coupon['data'];
		$valid    = $coupon['currency'] === $context['currency'] && ( null === $data['starts_at'] || $context['at'] >= $data['starts_at'] ) && ( null === $data['expires_at'] || $context['at'] < $data['expires_at'] ) && $eligible >= $data['min_total_minor'] && ( ! $data['customer_ids'] || in_array( $context['customer_id'], $data['customer_ids'], true ) ) && ( 'public' === $data['visibility'] || in_array( $context['customer_id'], $data['customer_ids'], true ) ) && ( 'all' === $data['scope'] || in_array( $context['target_id'], $data[ 'service' === $context['target_type'] ? 'service_ids' : 'package_ids' ], true ) );
		$excluded = 0;
		if ( isset( $context['existing_target'] ) ) {
			$target = $context['existing_target'];
			TQH_Data::tqh_require( is_array( $target ) && in_array( $target['type'] ?? null, array( 'booking', 'rental' ), true ) && TQH_Discount_Values::tqh_same( $target, $unit->tqh_get_record( $target['type'], $target['id'] ) ) && $target['customer_id'] === $context['customer_id'] && $target['currency'] === $context['currency'] && ( isset( $context['existing_component'] ) ? self::tqh_component( $target, $context['existing_component'] )['selection']['service_id'] : $target['data']['service_id'] ) === $context['target_id'] );
			foreach ( TQH_Discount_Values::tqh_rows(
				$unit,
				'coupon_redemption',
				array(
					'parent_id'   => $coupon['id'],
					'customer_id' => $context['customer_id'],
					'code'        => $target['type'],
					'status'      => 'applied',
				)
			) as $use ) {
				if ( $use['data']['target_id'] === $target['id'] && ( $use['data']['component_key'] ?? null ) === ( $context['existing_component'] ?? null ) && ( isset( $context['existing_component'] ) ? ( self::tqh_component( $target, $context['existing_component'] )['snapshot']['discount_binding']['coupon']['id'] ?? null ) : ( $target['data']['discount_binding']['coupon']['id'] ?? null ) ) === $coupon['id'] ) {
					++$excluded;
				}
			}
			TQH_Data::tqh_require( 1 >= $excluded );
		}
		$total = $unit->tqh_count_records(
			'coupon_redemption',
			array(
				'parent_id' => $coupon['id'],
				'status'    => 'applied',
			)
		) - $excluded;
		$own   = $unit->tqh_count_records(
			'coupon_redemption',
			array(
				'parent_id'   => $coupon['id'],
				'customer_id' => $context['customer_id'],
				'status'      => 'applied',
			)
		) - $excluded;
		if ( ! $valid || ( 0 < $data['global_limit'] && $total >= $data['global_limit'] ) || ( 0 < $data['per_customer_limit'] && $own >= $data['per_customer_limit'] ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_coupon_unavailable', TQH_Guarded_Messages::tqh_get( 'This code is unavailable for the current selection.', 'torqueharbor' ) );
		}
	}

	/**
	 * Applies real current fleet/coupon reductions through the shared financial math.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual existing consistent unit.
	 * @param array            $context Server-only current definitions, identities and input lines.
	 * @param TQH_Actor        $actor Actual current owner or operational manager.
	 * @return array Shared pricing output and immutable current bindings.
	 */
	public static function tqh_adjust_in_unit( TQH_Unit_Of_Work $unit, array $context, TQH_Actor $actor ): array {
		self::tqh_context( $unit, $context, $actor );
		$pricing = TQH_Quote_Math::tqh_totals( $context['lines'] );
		$lines   = TQH_Discount_Values::tqh_lines( $pricing );
		$binding = array(
			'coupon' => null,
			'fleet'  => null,
		);
		$fleets  = $unit->tqh_find_records(
			'fleet_terms',
			array(
				'customer_id' => $context['customer_id'],
				'status'      => 'active',
				'archived'    => 0,
			),
			2
		);
		TQH_Data::tqh_require( 2 > count( $fleets ) );
		if ( $fleets ) {
			$fleet = $fleets[0];
			TQH_Data::tqh_require( $fleet['currency'] === $context['currency'] );
			$eligible         = TQH_Discount_Values::tqh_eligible( $lines );
			$amount           = $eligible >= $fleet['data']['min_total_minor'] ? TQH_Discount_Values::tqh_amount( $fleet['data']['kind'], $fleet['data']['value'], $eligible ) : 0;
			$pricing          = TQH_Quote_Math::tqh_totals( $lines, $amount );
			$lines            = TQH_Discount_Values::tqh_lines( $pricing );
			$binding['fleet'] = array(
				'id'             => $fleet['id'],
				'revision'       => $fleet['revision'],
				'customer_id'    => $context['customer_id'],
				'discount_minor' => $amount,
				'payment_mode'   => $fleet['data']['payment_mode'],
				'invoice_days'   => $fleet['data']['invoice_days'],
			);
		}
		if ( '' !== $context['code'] ) {
			$coupon   = self::tqh_coupon( $unit, $context['code'] );
			$eligible = TQH_Discount_Values::tqh_eligible( $lines );
			self::tqh_check( $unit, $coupon, $context, $eligible );
			$amount = TQH_Discount_Values::tqh_amount( $coupon['data']['kind'], $coupon['data']['value'], $eligible );
			TQH_Data::tqh_require( 0 < $amount );
			$pricing           = TQH_Quote_Math::tqh_totals( $lines, $amount );
			$binding['coupon'] = array(
				'id'             => $coupon['id'],
				'revision'       => $coupon['revision'],
				'customer_id'    => $context['customer_id'],
				'target_type'    => $context['target_type'],
				'target_id'      => $context['target_id'],
				'discount_minor' => $amount,
				'currency'       => $context['currency'],
			);
		}
		return array(
			'pricing' => $pricing,
			'binding' => $binding,
		);
	}

	/**
	 * Records usage only for the actual same-unit persisted discounted target.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded writable unit after genuine target creation.
	 * @param array            $binding Exact current immutable quote/purchase binding.
	 * @param array            $target Actual saved booking, request, rental or package purchase.
	 * @param TQH_Actor        $actor Actual creator or authorized operator.
	 * @param string|null      $component_key Optional. Exact persisted compound component, otherwise null.
	 * @return array Applied redemption identity or explicit no-coupon result.
	 */
	public static function tqh_consume_in_unit( TQH_Unit_Of_Work $unit, array $binding, array $target, TQH_Actor $actor, ?string $component_key = null ): array {
		TQH_Discount_Values::tqh_shape( $binding, array( 'coupon', 'fleet' ) );
		TQH_Data::tqh_require( in_array( $target['type'] ?? null, array( 'booking', 'assessment_request', 'rental', 'package_purchase' ), true ) && TQH_Discount_Values::tqh_same( $target, $unit->tqh_get_record( $target['type'], $target['id'] ) ) && 0 === $target['archived'] );
		$component = null === $component_key ? null : self::tqh_component( $target, $component_key );
		TQH_Data::tqh_require( TQH_Discount_Values::tqh_same( null === $component ? ( $target['data']['discount_binding'] ?? null ) : $component['snapshot']['discount_binding'], $binding ) );
		if ( null !== $binding['fleet'] ) {
			$fleet = $unit->tqh_get_record( 'fleet_terms', $binding['fleet']['id'] );
			TQH_Data::tqh_require( null !== $fleet && 0 === $fleet['archived'] && 'active' === $fleet['status'] && $fleet['revision'] === $binding['fleet']['revision'] && $fleet['customer_id'] === $target['customer_id'] && $fleet['currency'] === $target['currency'] );
		}
		if ( null === $binding['coupon'] ) {
			return array( 'redemption_id' => 0 );
		}
		$use             = $binding['coupon'];
		$definition      = 'package_purchase' === $target['type'] ? $target['data']['definition_id'] : ( $component['selection']['service_id'] ?? $target['data']['service_id'] );
		$definition_type = 'package_purchase' === $target['type'] ? 'package' : 'service';
		TQH_Data::tqh_require( $use['customer_id'] === $target['customer_id'] && $use['currency'] === $target['currency'] && $use['target_id'] === $definition && $use['target_type'] === $definition_type );
		$existing_id = 0;
		$existing    = TQH_Discount_Values::tqh_rows(
			$unit,
			'coupon_redemption',
			array(
				'parent_id'   => $use['id'],
				'customer_id' => $target['customer_id'],
				'code'        => $target['type'],
				'status'      => 'applied',
			)
		);
		foreach ( $existing as $row ) {
			if ( $row['data']['target_id'] === $target['id'] && ( $row['data']['component_key'] ?? null ) === $component_key ) {
				TQH_Data::tqh_require( 0 === $existing_id );
				$existing_id = $row['id'];
			}
		}
		$coupon = $unit->tqh_get_record( 'coupon', $use['id'] );
		TQH_Data::tqh_require( null !== $coupon && 0 === $coupon['archived'] && 'active' === $coupon['status'] && $coupon['revision'] === $use['revision'] );
		if ( 'package_purchase' === $target['type'] ) {
			$pricing = $target['data']['pricing'];
		} else {
			$quote = $unit->tqh_get_record( 'quote', $target['data']['quote_id'] );
			TQH_Data::tqh_require( null !== $quote && 0 === $quote['archived'] && 'consumed' === $quote['status'] && $quote['customer_id'] === $target['customer_id'] && $quote['vehicle_id'] === $target['vehicle_id'] && $quote['currency'] === $target['currency'] && ( null === $component ? TQH_Discount_Values::tqh_same( $quote['data']['discount_binding'] ?? null, $binding ) : TQH_Discount_Values::tqh_same( $quote['data']['compound']['compiled'] ?? null, $target['data']['compound']['compiled'] ) ) );
			$pricing = null === $component ? $quote['data']['pricing']['known_charges'] : $component['snapshot']['pricing']['known_charges'];
		}
		$lines   = TQH_Discount_Values::tqh_lines( $pricing );
		$context = array(
			'target_type' => $use['target_type'],
			'target_id'   => $definition,
			'customer_id' => $target['customer_id'],
			'currency'    => $target['currency'],
			'lines'       => $lines,
			'code'        => $coupon['data']['code'],
			'at'          => gmdate( 'Y-m-d H:i:s' ),
		);
		if ( 0 < $existing_id ) {
			if ( ! in_array( $target['type'], array( 'booking', 'rental' ), true ) ) {
				self::tqh_context( $unit, $context, $actor );
				$original = $unit->tqh_get_record( 'coupon_redemption', $existing_id );
				TQH_Data::tqh_require( null !== $original && TQH_Discount_Values::tqh_same( $original['data']['binding'], $binding ) );
				return array( 'redemption_id' => $existing_id );
			}
			$context['existing_target'] = $target;
			if ( null !== $component_key ) {
				$context['existing_component'] = $component_key;
			}
		}
		self::tqh_context( $unit, $context, $actor );
		$eligible = TQH_Money::tqh_add( TQH_Discount_Values::tqh_eligible( $lines ), $use['discount_minor'] );
		self::tqh_check( $unit, $coupon, $context, $eligible );
		TQH_Data::tqh_require( TQH_Discount_Values::tqh_amount( $coupon['data']['kind'], $coupon['data']['value'], $eligible ) === $use['discount_minor'] );
		if ( 0 < $existing_id ) {
			return array( 'redemption_id' => $existing_id );
		}
		$row = $unit->tqh_save_record(
			'coupon_redemption',
			array(
				'parent_id'    => $coupon['id'],
				'customer_id'  => $target['customer_id'],
				'vehicle_id'   => $target['vehicle_id'],
				'code'         => $target['type'],
				'status'       => 'applied',
				'currency'     => $target['currency'],
				'amount_minor' => $use['discount_minor'],
				'data'         => array(
					'target_id'       => $target['id'],
					'component_key'   => $component_key,
					'target_revision' => $target['revision'],
					'binding'         => $binding,
					'applied_at'      => $context['at'],
				),
			)
		);
		return array( 'redemption_id' => $row['id'] );
	}
}
