<?php
/**
 * Fixed service, category, tag and extra definitions.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Owns the explicit catalog configuration contract.
 *
 * @since 1.0.0
 */
final class TQH_Catalog_Definitions {
	/**
	 * Returns only the fields of a supported domain definition.
	 *
	 * @since 1.0.0
	 * @param string $type Fixed record type.
	 * @return array Fixed field map used by typed commands and real forms.
	 * @throws TQH_Domain_Exception When the definition type is unsupported.
	 */
	public static function tqh_fields( string $type ): array {
		$fields = array(
			'label'       => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Name', 'torqueharbor' ), 200, false, true ),
			'description' => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Description', 'torqueharbor' ), 10000, true ),
			'archived'    => TQH_Catalog_Values::tqh_bool( TQH_Guarded_Messages::tqh_get( 'Archived', 'torqueharbor' ) ),
		);
		if ( in_array( $type, array( 'service_category', 'service_tag' ), true ) ) {
			$fields['visibility'] = TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Visibility', 'torqueharbor' ), array( 'public', 'private' ), 'public' );
			$fields['color']      = TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Color', 'torqueharbor' ), 7 );
			return $fields;
		}
		if ( 'service' === $type ) {
			return array_merge( $fields, self::tqh_service_fields() );
		}
		if ( 'service_extra' === $type ) {
			return array_merge( $fields, self::tqh_extra_fields() );
		}
		TQH_Domain_Exception::tqh_raise( 'tqh_catalog_type', TQH_Guarded_Messages::tqh_get( 'This catalog definition is unavailable.', 'torqueharbor' ) );
	}

	/**
	 * Defines service choices that change booking and quote behavior.
	 *
	 * Empty eligibility lists mean all active records of that kind. A private
	 * service remains limited to explicit current customer identities or staff.
	 *
	 * @since 1.0.0
	 * @return array Fixed service fields.
	 */
	private static function tqh_service_fields(): array {
		return array(
			'mode'                     => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Service mode', 'torqueharbor' ), array( 'appointment', 'session', 'request', 'rental' ), 'appointment' ),
			'visibility'               => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Visibility', 'torqueharbor' ), array( 'public', 'private' ), 'public' ),
			'customer_ids'             => TQH_Catalog_Values::tqh_ids( TQH_Guarded_Messages::tqh_get( 'Customers allowed to book private services', 'torqueharbor' ), 'customer' ),
			'category_id'              => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Service category', 'torqueharbor' ), 0, PHP_INT_MAX ),
			'tag_ids'                  => TQH_Catalog_Values::tqh_ids( TQH_Guarded_Messages::tqh_get( 'Tags', 'torqueharbor' ), 'service_tag' ),
			'vehicle_category_ids'     => TQH_Catalog_Values::tqh_ids( TQH_Guarded_Messages::tqh_get( 'Eligible vehicle categories', 'torqueharbor' ), 'vehicle_category' ),
			'location_ids'             => TQH_Catalog_Values::tqh_ids( TQH_Guarded_Messages::tqh_get( 'Eligible locations', 'torqueharbor' ), 'location' ),
			'payment_methods'          => array(
				'type'    => 'choices',
				'label'   => TQH_Guarded_Messages::tqh_get( 'Allowed payment methods', 'torqueharbor' ),
				'default' => array( 'offline', 'online' ),
				'choices' => array( 'offline', 'online' ),
			),
			'fulfillment'              => array(
				'type'    => 'choices',
				'label'   => TQH_Guarded_Messages::tqh_get( 'Fulfillment', 'torqueharbor' ),
				'default' => array( 'shop' ),
				'choices' => array( 'shop', 'mobile' ),
			),
			'duration_seconds'         => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Duration in seconds', 'torqueharbor' ), 3600, 31536000 ),
			'duration_choices_seconds' => array(
				'type'    => 'ints',
				'label'   => TQH_Guarded_Messages::tqh_get( 'Selectable durations in seconds', 'torqueharbor' ),
				'default' => array(),
				'min'     => 60,
				'max'     => 31536000,
			),
			'buffer_before_seconds'    => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Preparation time in seconds', 'torqueharbor' ), 0, 604800 ),
			'buffer_after_seconds'     => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Cleanup time in seconds', 'torqueharbor' ), 0, 604800 ),
			'minimum_notice_seconds'   => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Minimum booking notice in seconds', 'torqueharbor' ), 0, 31536000 ),
			'slot_interval_seconds'    => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Slot interval in seconds', 'torqueharbor' ), 900, 86400, 60 ),
			'assignment_strategy'      => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Automatic staff assignment', 'torqueharbor' ), array( 'workload', 'price' ), 'workload' ),
			'booking_horizon_seconds'  => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Booking horizon in seconds', 'torqueharbor' ), 31536000, 31536000, 1 ),
			'session_units'            => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Capacity units per participant', 'torqueharbor' ), 1, 100000, 1 ),
			'pricing_mode'             => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Pricing mode', 'torqueharbor' ), array( 'fixed', 'duration', 'calendar', 'staff', 'rental', 'estimate' ), 'fixed' ),
			'currency'                 => self::tqh_currency_field(),
			'base_minor'               => self::tqh_amount_field( TQH_Guarded_Messages::tqh_get( 'Base price', 'torqueharbor' ) ),
			'assessment_minor'         => self::tqh_amount_field( TQH_Guarded_Messages::tqh_get( 'Diagnostic assessment fee', 'torqueharbor' ) ),
			'pricing_period_seconds'   => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Price period in seconds', 'torqueharbor' ), 3600, 31536000, 1 ),
			'tax_mode'                 => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Tax treatment', 'torqueharbor' ), array( 'exclusive', 'inclusive' ), 'exclusive' ),
			'taxes'                    => self::tqh_taxes_field(),
			'extra_rules'              => TQH_Catalog_Values::tqh_rows(
				TQH_Guarded_Messages::tqh_get( 'Available and included extras', 'torqueharbor' ),
				array(
					'extra_id'          => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Extra', 'torqueharbor' ), 0, PHP_INT_MAX, 1 ),
					'required'          => TQH_Catalog_Values::tqh_bool( TQH_Guarded_Messages::tqh_get( 'Required', 'torqueharbor' ) ),
					'included_quantity' => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Included quantity', 'torqueharbor' ), 0, 100000 ),
					'minimum'           => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Minimum quantity', 'torqueharbor' ), 0, 100000 ),
					'maximum'           => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Maximum quantity', 'torqueharbor' ), 1, 100000, 1 ),
				)
			),
			'resource_requirements'    => self::tqh_resources_field(),
			'rental'                   => array(
				'type'    => 'object',
				'label'   => TQH_Guarded_Messages::tqh_get( 'Rental terms and rates', 'torqueharbor' ),
				'default' => array(),
				'fields'  => self::tqh_rental_fields(),
			),
			'faq'                      => TQH_Catalog_Values::tqh_rows(
				TQH_Guarded_Messages::tqh_get( 'Frequently asked questions', 'torqueharbor' ),
				array(
					'question' => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Question', 'torqueharbor' ), 500, false, true ),
					'answer'   => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Answer', 'torqueharbor' ), 4000, true, true ),
				),
				30
			),
			'agreement'                => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Agreement', 'torqueharbor' ), 30000, true ),
			'agreement_required'       => TQH_Catalog_Values::tqh_bool( TQH_Guarded_Messages::tqh_get( 'Agreement acceptance required', 'torqueharbor' ) ),
			'color'                    => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Color', 'torqueharbor' ), 7 ),
			'public_label'             => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Public button label', 'torqueharbor' ), 60 ),
			'quote_lifetime_seconds'   => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Quote validity in seconds', 'torqueharbor' ), 900, 86400, 60 ),
			'total_limit_minor'        => self::tqh_amount_field( TQH_Guarded_Messages::tqh_get( 'Maximum quote total', 'torqueharbor' ), TQH_Money::TQH_MAX_AMOUNT ),
		);
	}

	/**
	 * Defines rental rate periods, constraints and separately identified charges.
	 *
	 * Zero maximum duration/age/charge cap means no additional configured upper
	 * restriction; the hard arithmetic bound still applies. Zero stock never
	 * means unmanaged stock. Availability belongs to the allocation engine.
	 *
	 * @since 1.0.0
	 * @return array Fixed rental fields.
	 */
	private static function tqh_rental_fields(): array {
		return array(
			'rate_unit'                => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Rental rate unit', 'torqueharbor' ), array( 'hour', 'day', 'week', 'custom' ), 'day' ),
			'custom_period_seconds'    => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Custom rental period in seconds', 'torqueharbor' ), 86400, 31536000, 1 ),
			'minimum_seconds'          => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Minimum rental duration in seconds', 'torqueharbor' ), 3600, 31536000, 1 ),
			'maximum_seconds'          => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Maximum rental duration in seconds', 'torqueharbor' ), 0, 31536000 ),
			'grace_seconds'            => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Return grace period in seconds', 'torqueharbor' ), 0, 86400 ),
			'half_day_seconds'         => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Half-day threshold in seconds', 'torqueharbor' ), 0, 86400 ),
			'half_day_minor'           => self::tqh_amount_field( TQH_Guarded_Messages::tqh_get( 'Half-day price', 'torqueharbor' ) ),
			'one_way_allowed'          => TQH_Catalog_Values::tqh_bool( TQH_Guarded_Messages::tqh_get( 'Allow a different return location', 'torqueharbor' ) ),
			'one_way_minor'            => self::tqh_amount_field( TQH_Guarded_Messages::tqh_get( 'One-way charge', 'torqueharbor' ) ),
			'after_hours_allowed'      => TQH_Catalog_Values::tqh_bool( TQH_Guarded_Messages::tqh_get( 'Allow pickup or return outside opening hours', 'torqueharbor' ) ),
			'after_hours_minor'        => self::tqh_amount_field( TQH_Guarded_Messages::tqh_get( 'After-hours charge', 'torqueharbor' ) ),
			'mileage_included_per_day' => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Included distance per day', 'torqueharbor' ), 0, 1000000 ),
			'mileage_unit'             => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Distance unit', 'torqueharbor' ), array( 'km', 'mi' ), 'km' ),
			'excess_mileage_minor'     => self::tqh_amount_field( TQH_Guarded_Messages::tqh_get( 'Charge per excess distance unit', 'torqueharbor' ) ),
			'minimum_driver_age'       => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Minimum driver age', 'torqueharbor' ), 18, 120, 1 ),
			'maximum_driver_age'       => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Maximum driver age', 'torqueharbor' ), 0, 120 ),
			'insurance_minor_per_day'  => self::tqh_amount_field( TQH_Guarded_Messages::tqh_get( 'Insurance price per day', 'torqueharbor' ) ),
			'insurance_required'       => TQH_Catalog_Values::tqh_bool( TQH_Guarded_Messages::tqh_get( 'Insurance required', 'torqueharbor' ) ),
			'security_minor'           => self::tqh_amount_field( TQH_Guarded_Messages::tqh_get( 'Refundable security amount', 'torqueharbor' ) ),
			'charge_cap_minor'         => self::tqh_amount_field( TQH_Guarded_Messages::tqh_get( 'Rental base charge cap', 'torqueharbor' ) ),
		);
	}

	/**
	 * Defines explicit extra pricing, stock, eligibility and time effects.
	 *
	 * @since 1.0.0
	 * @return array Fixed extra fields.
	 */
	private static function tqh_extra_fields(): array {
		return array(
			'currency'                  => self::tqh_currency_field(),
			'price_minor'               => self::tqh_amount_field( TQH_Guarded_Messages::tqh_get( 'Price', 'torqueharbor' ) ),
			'price_unit'                => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Charge frequency', 'torqueharbor' ), array( 'booking', 'rental', 'day' ), 'booking' ),
			'minimum'                   => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Minimum selected quantity', 'torqueharbor' ), 1, 100000 ),
			'maximum'                   => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Maximum selected quantity', 'torqueharbor' ), 1, 100000, 1 ),
			'free_quantity'             => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Free quantity', 'torqueharbor' ), 0, 100000 ),
			'charge_cap_minor'          => self::tqh_amount_field( TQH_Guarded_Messages::tqh_get( 'Maximum extra charge', 'torqueharbor' ) ),
			'stock_mode'                => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Stock management', 'torqueharbor' ), array( 'unmanaged', 'managed' ), 'unmanaged' ),
			'stock_quantity'            => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Managed stock quantity', 'torqueharbor' ), 0, 100000 ),
			'vehicle_category_ids'      => TQH_Catalog_Values::tqh_ids( TQH_Guarded_Messages::tqh_get( 'Eligible vehicle categories', 'torqueharbor' ), 'vehicle_category' ),
			'location_ids'              => TQH_Catalog_Values::tqh_ids( TQH_Guarded_Messages::tqh_get( 'Eligible locations', 'torqueharbor' ), 'location' ),
			'duration_seconds_per_unit' => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Added time per item in seconds', 'torqueharbor' ), 0, 604800 ),
			'resource_requirements'     => self::tqh_resources_field(),
			'tax_mode'                  => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Tax treatment', 'torqueharbor' ), array( 'exclusive', 'inclusive' ), 'exclusive' ),
			'taxes'                     => self::tqh_taxes_field(),
		);
	}

	/**
	 * Defines non-compound tax rates in basis points.
	 *
	 * @since 1.0.0
	 * @return array Fixed tax-row control.
	 */
	public static function tqh_taxes_field(): array {
		return TQH_Catalog_Values::tqh_rows(
			TQH_Guarded_Messages::tqh_get( 'Taxes', 'torqueharbor' ),
			array(
				'code'     => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Tax code', 'torqueharbor' ), 64, false, true ),
				'label'    => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Tax name', 'torqueharbor' ), 100, false, true ),
				'rate_bps' => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Tax rate in basis points', 'torqueharbor' ), 0, 1000000 ),
			),
			20
		);
	}

	/**
	 * Defines allocation requirements without asserting current availability.
	 *
	 * @since 1.0.0
	 * @return array Fixed resource requirement rows.
	 */
	public static function tqh_resources_field(): array {
		return TQH_Catalog_Values::tqh_rows(
			TQH_Guarded_Messages::tqh_get( 'Resource requirements', 'torqueharbor' ),
			array(
				'role'             => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Resource role', 'torqueharbor' ), array( 'staff', 'bay', 'lift', 'station', 'rental_unit' ), 'staff' ),
				'resource_ids'     => TQH_Catalog_Values::tqh_ids( TQH_Guarded_Messages::tqh_get( 'Eligible resources', 'torqueharbor' ), 'resource' ),
				'units'            => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Required units', 'torqueharbor' ), 1, 100000, 1 ),
				'offset_seconds'   => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Offset from service start in seconds', 'torqueharbor' ), 0, 31536000 ),
				'duration_seconds' => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Resource duration in seconds; zero uses service duration', 'torqueharbor' ), 0, 31536000 ),
			)
		);
	}

	/**
	 * Defines an exact monetary amount interpreted using the selected currency.
	 *
	 * @since 1.0.0
	 * @param string $label Customer label.
	 * @param int    $initial Optional. Initial amount. Default zero.
	 * @return array Fixed monetary field.
	 */
	public static function tqh_amount_field( string $label, int $initial = 0 ): array {
		$field          = TQH_Catalog_Values::tqh_int( $label, $initial, TQH_Money::TQH_MAX_AMOUNT );
		$field['money'] = true;
		return $field;
	}

	/**
	 * Defines a canonical currency with no unsupported precision fallback.
	 *
	 * @since 1.0.0
	 * @return array Fixed currency field.
	 */
	public static function tqh_currency_field(): array {
		$field            = TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Currency', 'torqueharbor' ), 3, false, true );
		$field['default'] = 'USD';
		return $field;
	}

	/**
	 * Saves one authorized definition with relationships checked under the guard.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded unit.
	 * @param array            $payload Typed definition and optional id/revision.
	 * @param TQH_Actor        $actor Current trusted catalog manager.
	 * @param string           $type Fixed command-owned definition type.
	 * @return array Saved definition.
	 * @throws TQH_Domain_Exception When fields, relationships or revisions are invalid.
	 */
	public static function tqh_save( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor, string $type ): array {
		if ( ! $actor->tqh_can( 'tqh_manage_catalog' ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_catalog_forbidden', TQH_Guarded_Messages::tqh_get( 'You cannot change the catalog.', 'torqueharbor' ), array( 'status' => 403 ) );
		}
		$id       = TQH_Customers::tqh_optional_id( $payload, 'id' );
		$existing = 0 < $id ? $unit->tqh_get_record( $type, $id ) : null;
		if ( 0 < $id && null === $existing ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_catalog_missing', TQH_Guarded_Messages::tqh_get( 'The catalog record is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		$revision = TQH_Customers::tqh_revision( $payload, $existing );
		unset( $payload['id'], $payload['revision'] );
		$data = TQH_Catalog_Values::tqh_validate( $payload, self::tqh_fields( $type ), null === $existing ? array() : $existing['data'] );
		self::tqh_check( $unit, $type, $data );
		$record = array(
			'label'    => $data['label'],
			'archived' => $data['archived'] ? 1 : 0,
			'status'   => $data['archived'] ? 'archived' : 'active',
			'data'     => $data,
		);
		if ( null !== $existing ) {
			$record['id'] = $id;
		}
		if ( 'service' === $type ) {
			$record['parent_id'] = $data['category_id'];
		}
		if ( isset( $data['currency'] ) ) {
			$record['currency']     = $data['currency'];
			$record['amount_minor'] = 'service' === $type ? $data['base_minor'] : $data['price_minor'];
		}
		$saved = $unit->tqh_save_record( $type, $record, $revision );
		$unit->tqh_enqueue(
			'catalog.changed',
			array(
				'type'     => $type,
				'id'       => $saved['id'],
				'revision' => $saved['revision'],
			),
			$type . ':' . $saved['id'] . ':' . $saved['revision']
		);
		return $saved;
	}

	/**
	 * Checks semantic combinations and every selected relationship.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current read/write unit.
	 * @param string           $type Fixed record type.
	 * @param array            $data Complete validated definition.
	 * @return void
	 * @throws TQH_Domain_Exception When the configuration is contradictory.
	 */
	private static function tqh_check( TQH_Unit_Of_Work $unit, string $type, array $data ): void {
		if ( isset( $data['color'] ) && '' !== $data['color'] && 1 !== preg_match( '/^#[0-9a-fA-F]{6}$/D', $data['color'] ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_catalog_color', TQH_Guarded_Messages::tqh_get( 'Enter a six-digit hexadecimal color.', 'torqueharbor' ) );
		}
		if ( isset( $data['currency'] ) && null === TQH_Pricing::tqh_known_currency_exponent( $data['currency'] ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_currency', TQH_Guarded_Messages::tqh_get( 'Choose a supported currency with numeric minor units.', 'torqueharbor' ) );
		}
		if ( $data['archived'] ) {
			return;
		}
		self::tqh_check_links( $unit, self::tqh_fields( $type ), $data );
		if ( 'service' === $type ) {
			if ( $data['minimum_notice_seconds'] >= $data['booking_horizon_seconds'] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_service_notice', TQH_Guarded_Messages::tqh_get( 'The booking horizon must be longer than the minimum booking notice.', 'torqueharbor' ) );
			}
			if ( 0 < $data['category_id'] ) {
				self::tqh_active( $unit, 'service_category', $data['category_id'] );
			}
			if ( array() === $data['payment_methods'] || array() === $data['fulfillment'] || ( 'request' === $data['mode'] && ( 'estimate' !== $data['pricing_mode'] || 0 !== $data['duration_seconds'] || 0 !== $data['base_minor'] || array() !== $data['duration_choices_seconds'] ) ) || ( 'request' !== $data['mode'] && ( 'estimate' === $data['pricing_mode'] || 1 > $data['duration_seconds'] ) ) || ( 'rental' === $data['mode'] ) !== ( 'rental' === $data['pricing_mode'] ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_service_mode', TQH_Guarded_Messages::tqh_get( 'Choose coherent service mode, duration and pricing. Diagnostic requests require an estimate and no occupied duration.', 'torqueharbor' ) );
			}
			if ( $data['agreement_required'] && '' === $data['agreement'] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_service_agreement', TQH_Guarded_Messages::tqh_get( 'Enter the agreement customers must accept.', 'torqueharbor' ) );
			}
			if ( 'request' === $data['mode'] && ( array() !== $data['resource_requirements'] || 0 !== $data['buffer_before_seconds'] || 0 !== $data['buffer_after_seconds'] ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_request_capacity', TQH_Guarded_Messages::tqh_get( 'A diagnostic request cannot reserve resources or preparation and cleanup time.', 'torqueharbor' ) );
			}
			$seen = array();
			foreach ( $data['extra_rules'] as $rule ) {
				if ( isset( $seen[ $rule['extra_id'] ] ) || $rule['minimum'] > $rule['maximum'] || $rule['included_quantity'] > $rule['maximum'] ) {
					TQH_Domain_Exception::tqh_raise( 'tqh_extra_rules', TQH_Guarded_Messages::tqh_get( 'Choose one coherent quantity range for each extra.', 'torqueharbor' ) );
				}
				self::tqh_active( $unit, 'service_extra', $rule['extra_id'] );
				$seen[ $rule['extra_id'] ] = true;
			}
			$rental = $data['rental'];
			if ( ( 0 < $rental['maximum_seconds'] && $rental['minimum_seconds'] > $rental['maximum_seconds'] ) || ( 0 < $rental['maximum_driver_age'] && $rental['minimum_driver_age'] > $rental['maximum_driver_age'] ) || ( 0 < $rental['half_day_seconds'] && 'day' !== $rental['rate_unit'] ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_rental_terms', TQH_Guarded_Messages::tqh_get( 'Choose coherent rental duration, age and half-day limits.', 'torqueharbor' ) );
			}
		} elseif ( 'service_extra' === $type && ( $data['minimum'] > $data['maximum'] || $data['free_quantity'] > $data['maximum'] ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_extra_quantity', TQH_Guarded_Messages::tqh_get( 'Choose coherent minimum, maximum and free quantities.', 'torqueharbor' ) );
		}
		if ( isset( $data['taxes'] ) ) {
			$seen = array();
			foreach ( $data['taxes'] as $tax ) {
				if ( 1 !== preg_match( '/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $tax['code'] ) || isset( $seen[ $tax['code'] ] ) ) {
					TQH_Domain_Exception::tqh_raise( 'tqh_tax_code', TQH_Guarded_Messages::tqh_get( 'Each tax needs a unique plain identifier.', 'torqueharbor' ) );
				}
				$seen[ $tax['code'] ] = true;
			}
		}
	}

	/**
	 * Checks fixed related-record fields recursively without arbitrary queries.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param array            $fields Fixed field definitions.
	 * @param array            $data Complete typed values.
	 * @return void
	 * @throws TQH_Domain_Exception When a selected record is unavailable.
	 */
	public static function tqh_check_links( TQH_Unit_Of_Work $unit, array $fields, array $data ): void {
		foreach ( $fields as $key => $field ) {
			if ( 'ids' === $field['type'] ) {
				foreach ( $data[ $key ] as $id ) {
					self::tqh_active( $unit, $field['record_type'], $id );
				}
			} elseif ( 'object' === $field['type'] ) {
				self::tqh_check_links( $unit, $field['fields'], $data[ $key ] );
			} elseif ( 'rows' === $field['type'] ) {
				foreach ( $data[ $key ] as $row ) {
					self::tqh_check_links( $unit, $field['fields'], $row );
				}
			}
		}
	}

	/**
	 * Resolves an actual active linked record in the same unit.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param string           $type Trusted fixed record type.
	 * @param int              $id Validated positive identifier.
	 * @return array Active record.
	 * @throws TQH_Domain_Exception When the record is missing or archived.
	 */
	public static function tqh_active( TQH_Unit_Of_Work $unit, string $type, int $id ): array {
		$record = $unit->tqh_get_record( $type, $id );
		if ( null === $record || 0 !== $record['archived'] || 'active' !== $record['status'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_catalog_relation', TQH_Guarded_Messages::tqh_get( 'A selected catalog or eligibility record is unavailable.', 'torqueharbor' ) );
		}
		return $record;
	}
}
