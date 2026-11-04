<?php
/**
 * Immutable-at-booking rental operational and payment policies.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps real rental decisions separate from pricing and provider execution.
 *
 * @since 1.0.0
 */
final class TQH_Rental_Policy {

	/**
	 * Defines the actual saved controls consumed by rentals.
	 *
	 * @since 1.0.0
	 * @return array Fixed typed schema with safe offline defaults.
	 */
	public static function tqh_fields(): array {
		return array(
			'default_approval'          => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Default rental approval', 'torqueharbor' ), array( 'approved', 'pending' ), 'approved' ),
			'hold_seconds'              => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Rental hold in seconds', 'torqueharbor' ), 900, 1800, 60 ),
			'cancel_cutoff_seconds'     => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Customer cancellation cutoff in seconds', 'torqueharbor' ), 0, 31536000 ),
			'reschedule_cutoff_seconds' => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Customer rental change cutoff in seconds', 'torqueharbor' ), 0, 31536000 ),
			'payment_mode'              => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Rental payment method', 'torqueharbor' ), array( 'offline', 'online' ), 'offline' ),
			'prepayment_kind'           => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Required rental prepayment', 'torqueharbor' ), array( 'none', 'fixed', 'percent' ), 'none' ),
			'prepayment_currency'       => TQH_Catalog_Definitions::tqh_currency_field(),
			'prepayment_value'          => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Prepayment in minor units or basis points', 'torqueharbor' ), 0, TQH_Money::TQH_MAX_AMOUNT ),
			'allow_tips'                => TQH_Catalog_Values::tqh_bool( TQH_Guarded_Messages::tqh_get( 'Allow an optional rental tip', 'torqueharbor' ) ),
			'weekly_multiple'           => TQH_Catalog_Values::tqh_bool( TQH_Guarded_Messages::tqh_get( 'Require complete seven-day rental periods', 'torqueharbor' ) ),
			'late_period_seconds'       => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Late charge period in seconds', 'torqueharbor' ), 3600, 31536000, 1 ),
			'late_amount_minor'         => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Charge per started late period; zero disables it', 'torqueharbor' ), 0, TQH_Money::TQH_MAX_AMOUNT ),
			'late_currency'             => TQH_Catalog_Definitions::tqh_currency_field(),
			'late_tax_treatment'        => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Late and excess-distance charge tax treatment', 'torqueharbor' ), array( 'rental_rate', 'untaxed' ), 'rental_rate' ),
			'pickup_checklist'          => self::tqh_checklist_field( TQH_Guarded_Messages::tqh_get( 'Pickup checklist', 'torqueharbor' ) ),
			'return_checklist'          => self::tqh_checklist_field( TQH_Guarded_Messages::tqh_get( 'Return checklist', 'torqueharbor' ) ),
		);
	}

	/**
	 * Defines meaningful named inspection requirements without arbitrary markup.
	 *
	 * @since 1.0.0
	 * @param string $label Prepared customer label.
	 * @return array Bounded checklist row schema.
	 */
	private static function tqh_checklist_field( string $label ): array {
		return TQH_Catalog_Values::tqh_rows(
			$label,
			array(
				'key'      => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Checklist key', 'torqueharbor' ), 64, false, true ),
				'label'    => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Checklist item', 'torqueharbor' ), 200, false, true ),
				'required' => TQH_Catalog_Values::tqh_bool( TQH_Guarded_Messages::tqh_get( 'Required before recording this event', 'torqueharbor' ), true ),
			),
			50
		);
	}

	/**
	 * Validates saved policy with no coercion or hidden currency fallback.
	 *
	 * @since 1.0.0
	 * @param array $policy Typed saved data.
	 * @return array Complete coherent policy.
	 */
	public static function tqh_validate( array $policy ): array {
		$fields = self::tqh_fields();
		$policy = TQH_Catalog_Values::tqh_validate( $policy, $fields );
		TQH_Data::tqh_require( null !== TQH_Pricing::tqh_known_currency_exponent( $policy['prepayment_currency'] ) && null !== TQH_Pricing::tqh_known_currency_exponent( $policy['late_currency'] ) );
		TQH_Data::tqh_require( ( 'percent' !== $policy['prepayment_kind'] || 10000 >= $policy['prepayment_value'] ) && ( 'none' !== $policy['prepayment_kind'] || 0 === $policy['prepayment_value'] ) );
		foreach ( array( 'pickup_checklist', 'return_checklist' ) as $field ) {
			$keys = array_column( $policy[ $field ], 'key' );
			TQH_Data::tqh_require( count( $keys ) === count( array_unique( $keys ) ) );
			foreach ( $keys as $key ) {
				TQH_Data::tqh_require( 1 === preg_match( '/^[a-z][a-z0-9_]{0,63}$/D', $key ) );
			}
		}
		return $policy;
	}

	/**
	 * Reads one real current policy or the same offline safe defaults.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @return array Policy identity, revision and validated data.
	 */
	public static function tqh_current( TQH_Unit_Of_Work $unit ): array {
		$rows = $unit->tqh_find_records(
			'rental_policy',
			array(
				'code'     => 'default',
				'archived' => 0,
			),
			2
		);
		TQH_Data::tqh_require( 2 > count( $rows ) );
		return array() === $rows ? array(
			'id'       => 0,
			'revision' => 0,
			'data'     => self::tqh_validate( array() ),
		) : array_merge( $rows[0], array( 'data' => self::tqh_validate( $rows[0]['data'] ) ) );
	}

	/**
	 * Saves a deliberate policy revision without rewriting previous rentals.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded unit.
	 * @param array            $payload Exact policy identity/revision/data.
	 * @param TQH_Actor        $actor Actual settings manager.
	 * @return array Saved actual policy.
	 */
	public static function tqh_save( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_settings' ) );
		TQH_Rental_Values::tqh_shape( $payload, array( 'id', 'revision', 'policy' ) );
		$current = self::tqh_current( $unit );
		TQH_Data::tqh_require( is_array( $payload['policy'] ) && TQH_Rental_Values::tqh_integer( $payload['id'] ) === $current['id'] && TQH_Rental_Values::tqh_integer( $payload['revision'] ) === $current['revision'] );
		$values = array(
			'code'   => 'default',
			'status' => 'active',
			'label'  => TQH_Guarded_Messages::tqh_get( 'Rental policy', 'torqueharbor' ),
			'data'   => self::tqh_validate( $payload['policy'] ),
		);
		if ( 0 < $current['id'] ) {
			$values['id'] = $current['id'];
		}
		$record = $unit->tqh_save_record( 'rental_policy', $values, 0 < $current['id'] ? $current['revision'] : null );
		$unit->tqh_enqueue(
			'rental.policy.changed',
			array(
				'id'       => $record['id'],
				'revision' => $record['revision'],
			),
			'rental-policy:' . $record['id'] . ':' . $record['revision']
		);
		return $record;
	}

	/**
	 * Binds actual review amounts and approval to the saved rental policy.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing consistent unit.
	 * @param array            $pricing Authoritative shared quote pricing.
	 * @param array|null       $rental Optional. Actual rescheduled rental with saved policy.
	 * @param array            $discount_binding Optional. Current customer-specific terms. Default empty.
	 * @return array Immutable checkout projection, including exact policy snapshot.
	 */
	public static function tqh_checkout( TQH_Unit_Of_Work $unit, array $pricing, ?array $rental = null, array $discount_binding = array() ): array {
		$record = null === $rental ? self::tqh_current( $unit ) : array(
			'id'       => $rental['data']['policy_id'],
			'revision' => $rental['data']['policy_revision'],
			'data'     => self::tqh_validate( $rental['data']['policy'] ),
		);
		$policy = null === $rental ? TQH_Quote_Discounts::tqh_policy( $record['data'], $discount_binding ) : $record['data'];
		if ( 0 < $policy['late_amount_minor'] && $policy['late_currency'] !== $pricing['currency'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_rental_late_currency', TQH_Guarded_Messages::tqh_get( 'The configured late rental charge uses another currency. Contact the business before reserving.', 'torqueharbor' ) );
		}
		if ( 'fixed' === $policy['prepayment_kind'] && $policy['prepayment_currency'] !== $pricing['currency'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_rental_prepayment_currency', TQH_Guarded_Messages::tqh_get( 'The rental fixed prepayment uses another currency. Contact the business before reserving.', 'torqueharbor' ) );
		}
		$money = TQH_Financial_State::tqh_policy(
			array(
				'payment_mode'     => $policy['payment_mode'],
				'prepayment_kind'  => $policy['prepayment_kind'],
				'prepayment_value' => $policy['prepayment_value'],
				'tip_minor'        => 0,
			),
			$pricing['known_charges']['gross_minor']
		);
		return array(
			'policy_id'        => $record['id'],
			'policy_revision'  => $record['revision'],
			'payment_mode'     => $policy['payment_mode'],
			'invoice_days'     => $discount_binding['fleet']['invoice_days'] ?? 0,
			'default_approval' => $policy['default_approval'],
			'prepayment_minor' => $money['prepayment_minor'],
			'allow_tips'       => $policy['allow_tips'],
			'hold_seconds'     => $policy['hold_seconds'],
			'policy'           => $policy,
		);
	}
}
