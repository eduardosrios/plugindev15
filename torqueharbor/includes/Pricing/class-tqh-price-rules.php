<?php
/**
 * Explicit vehicle, location, staff, calendar and rental price rules.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores typed rule predicates and effects without executable configuration.
 *
 * @since 1.0.0
 */
final class TQH_Price_Rules {
	/**
	 * Returns the fixed controls for a rule's actual customer decisions.
	 *
	 * An empty relationship or weekday list means unrestricted. Zero maximum
	 * lead/duration means no additional upper restriction. Only the highest
	 * priority matching override applies; a priority tie is rejected at quote
	 * time. Surcharges and discounts remain separate transparent lines/effects.
	 *
	 * @since 1.0.0
	 * @return array Fixed typed pricing-rule fields.
	 */
	public static function tqh_fields(): array {
		return array(
			'label'                => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Rule name', 'torqueharbor' ), 200, false, true ),
			'description'          => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Description', 'torqueharbor' ), 5000, true ),
			'archived'             => TQH_Catalog_Values::tqh_bool( TQH_Guarded_Messages::tqh_get( 'Archived', 'torqueharbor' ) ),
			'kind'                 => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Rule effect', 'torqueharbor' ), array( 'override', 'surcharge', 'discount', 'constraint' ), 'override' ),
			'pricing_mode'         => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Pricing mode', 'torqueharbor' ), array( 'fixed', 'duration', 'calendar', 'staff', 'rental', 'estimate' ), 'fixed' ),
			'priority'             => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Priority', 'torqueharbor' ), 0, 1000000 ),
			'service_ids'          => TQH_Catalog_Values::tqh_ids( TQH_Guarded_Messages::tqh_get( 'Services', 'torqueharbor' ), 'service' ),
			'vehicle_category_ids' => TQH_Catalog_Values::tqh_ids( TQH_Guarded_Messages::tqh_get( 'Vehicle categories', 'torqueharbor' ), 'vehicle_category' ),
			'location_ids'         => TQH_Catalog_Values::tqh_ids( TQH_Guarded_Messages::tqh_get( 'Locations', 'torqueharbor' ), 'location' ),
			'staff_ids'            => TQH_Catalog_Values::tqh_ids( TQH_Guarded_Messages::tqh_get( 'Staff resources', 'torqueharbor' ), 'resource' ),
			'weekdays'             => array(
				'type'    => 'ints',
				'label'   => TQH_Guarded_Messages::tqh_get( 'Weekdays; Sunday is zero', 'torqueharbor' ),
				'default' => array(),
				'min'     => 0,
				'max'     => 6,
			),
			'date_from'            => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Season starts on', 'torqueharbor' ), 10 ),
			'date_to'              => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Season ends on', 'torqueharbor' ), 10 ),
			'start_minute'         => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Time starts at minute after midnight', 'torqueharbor' ), 0, 1439 ),
			'end_minute'           => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Time ends at minute after midnight', 'torqueharbor' ), 1440, 1440, 1 ),
			'lead_min_seconds'     => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Minimum advance notice in seconds', 'torqueharbor' ), 0, 31536000 ),
			'lead_max_seconds'     => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Maximum advance notice in seconds', 'torqueharbor' ), 0, 31536000 ),
			'duration_min_seconds' => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Minimum selected duration in seconds', 'torqueharbor' ), 0, 31536000 ),
			'duration_max_seconds' => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Maximum selected duration in seconds', 'torqueharbor' ), 0, 31536000 ),
			'currency'             => TQH_Catalog_Definitions::tqh_currency_field(),
			'override_price'       => TQH_Catalog_Values::tqh_bool( TQH_Guarded_Messages::tqh_get( 'Override the base price', 'torqueharbor' ), true ),
			'amount_minor'         => TQH_Catalog_Definitions::tqh_amount_field( TQH_Guarded_Messages::tqh_get( 'Price or adjustment', 'torqueharbor' ) ),
			'override_half_day'    => TQH_Catalog_Values::tqh_bool( TQH_Guarded_Messages::tqh_get( 'Override the rental half-day price', 'torqueharbor' ) ),
			'half_day_minor'       => TQH_Catalog_Definitions::tqh_amount_field( TQH_Guarded_Messages::tqh_get( 'Half-day price override', 'torqueharbor' ) ),
			'charge_unit'          => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Charge frequency', 'torqueharbor' ), array( 'booking', 'day', 'hour' ), 'booking' ),
			'cap_minor'            => TQH_Catalog_Definitions::tqh_amount_field( TQH_Guarded_Messages::tqh_get( 'Adjustment cap', 'torqueharbor' ) ),
			'duration_seconds'     => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Override duration in seconds; zero retains the selected duration', 'torqueharbor' ), 0, 31536000 ),
			'override_taxes'       => TQH_Catalog_Values::tqh_bool( TQH_Guarded_Messages::tqh_get( 'Override tax treatment and rates', 'torqueharbor' ) ),
			'tax_mode'             => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Tax treatment', 'torqueharbor' ), array( 'exclusive', 'inclusive' ), 'exclusive' ),
			'taxes'                => TQH_Catalog_Definitions::tqh_taxes_field(),
			'allowed'              => TQH_Catalog_Values::tqh_bool( TQH_Guarded_Messages::tqh_get( 'Allow bookings matching this constraint', 'torqueharbor' ) ),
		);
	}

	/**
	 * Registers the one fixed guarded pricing-rule command.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Shared guarded command bus.
	 * @return void
	 */
	public static function tqh_register_commands( TQH_Command_Bus $bus ): void {
		$bus->tqh_register( 'pricing.rule.save', array( __CLASS__, 'tqh_save' ), array( 'TQH_Catalog', 'tqh_authorize_manage' ) );
	}

	/**
	 * Saves one rule with typed predicates, revisions and live relationships.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded persistence unit.
	 * @param array            $payload Typed rule values and optional id/revision.
	 * @param TQH_Actor        $actor Trusted catalog manager.
	 * @return array Saved rule.
	 * @throws TQH_Domain_Exception When values or relationships are invalid.
	 */
	public static function tqh_save( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		if ( ! $actor->tqh_can( 'tqh_manage_catalog' ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_catalog_forbidden', TQH_Guarded_Messages::tqh_get( 'You cannot change pricing rules.', 'torqueharbor' ), array( 'status' => 403 ) );
		}
		$id       = TQH_Customers::tqh_optional_id( $payload, 'id' );
		$existing = 0 < $id ? $unit->tqh_get_record( 'price_rule', $id ) : null;
		if ( 0 < $id && null === $existing ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_price_rule_missing', TQH_Guarded_Messages::tqh_get( 'The pricing rule is unavailable.', 'torqueharbor' ) );
		}
		$revision = TQH_Customers::tqh_revision( $payload, $existing );
		unset( $payload['id'], $payload['revision'] );
		$data = TQH_Catalog_Values::tqh_validate( $payload, self::tqh_fields(), null === $existing ? array() : $existing['data'] );
		if ( ( in_array( $data['pricing_mode'], array( 'rental', 'estimate' ), true ) && 0 < $data['duration_seconds'] ) || ( $data['override_half_day'] && ( 'rental' !== $data['pricing_mode'] || 'override' !== $data['kind'] ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_price_rule_mode', TQH_Guarded_Messages::tqh_get( 'Rental and assessment rules retain their interval. Half-day overrides apply only to rental price overrides.', 'torqueharbor' ) );
		}
		if ( null === TQH_Pricing::tqh_known_currency_exponent( $data['currency'] ) || $data['start_minute'] >= $data['end_minute'] || ( 0 < $data['lead_max_seconds'] && $data['lead_min_seconds'] > $data['lead_max_seconds'] ) || ( 0 < $data['duration_max_seconds'] && $data['duration_min_seconds'] > $data['duration_max_seconds'] ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_price_rule_limits', TQH_Guarded_Messages::tqh_get( 'Choose a supported currency and coherent time, lead and duration limits.', 'torqueharbor' ) );
		}
		foreach ( array( 'date_from', 'date_to' ) as $key ) {
			if ( '' !== $data[ $key ] ) {
				$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $data[ $key ], new DateTimeZone( 'UTC' ) );
				if ( false === $date || $date->format( 'Y-m-d' ) !== $data[ $key ] ) {
					TQH_Domain_Exception::tqh_raise( 'tqh_price_rule_date', TQH_Guarded_Messages::tqh_get( 'Enter a valid season date in year-month-day format.', 'torqueharbor' ) );
				}
			}
		}
		if ( '' !== $data['date_from'] && '' !== $data['date_to'] && $data['date_from'] > $data['date_to'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_price_rule_date', TQH_Guarded_Messages::tqh_get( 'The season end must not precede its start.', 'torqueharbor' ) );
		}
		TQH_Catalog_Definitions::tqh_check_links( $unit, self::tqh_fields(), $data );
		$tax_codes = array();
		foreach ( $data['taxes'] as $tax ) {
			if ( 1 !== preg_match( '/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $tax['code'] ) || isset( $tax_codes[ $tax['code'] ] ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_tax_code', TQH_Guarded_Messages::tqh_get( 'Each tax needs a unique plain identifier.', 'torqueharbor' ) );
			}
			$tax_codes[ $tax['code'] ] = true;
		}
		$record = array(
			'label'        => $data['label'],
			'currency'     => $data['currency'],
			'amount_minor' => $data['amount_minor'],
			'archived'     => $data['archived'] ? 1 : 0,
			'status'       => $data['archived'] ? 'archived' : 'active',
			'data'         => $data,
		);
		if ( null !== $existing ) {
			$record['id'] = $id;
		}
		$saved = $unit->tqh_save_record( 'price_rule', $record, $revision );
		$unit->tqh_enqueue(
			'pricing.changed',
			array(
				'rule_id'  => $saved['id'],
				'revision' => $saved['revision'],
			),
			'price_rule:' . $saved['id'] . ':' . $saved['revision']
		);
		return $saved;
	}
}
