<?php
/**
 * Typed selection, current ownership and extra eligibility evaluation.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Resolves customer choices against current domain definitions.
 *
 * @since 1.0.0
 */
final class TQH_Catalog_Selection {
	/**
	 * Returns only the choices accepted from a customer-facing flow.
	 *
	 * Prices, tax rates, costs, discounts, capacity results and actor identities
	 * are deliberately absent. Browser numeric values must be parsed by their
	 * HTTP/form boundary before this strictly typed command representation.
	 *
	 * @since 1.0.0
	 * @return array Fixed selection fields.
	 */
	public static function tqh_fields(): array {
		return array(
			'maps_proof'                  => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Current mobile travel proof', 'torqueharbor' ), 8192 ),
			'coupon_code'                 => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Coupon code', 'torqueharbor' ), 64 ),
			'reschedule_rental_id'        => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Rental to reschedule', 'torqueharbor' ), 0, PHP_INT_MAX ),
			'reschedule_rental_revision'  => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Current rental revision', 'torqueharbor' ), 0, PHP_INT_MAX ),
			'reschedule_booking_id'       => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Booking to reschedule', 'torqueharbor' ), 0, PHP_INT_MAX ),
			'reschedule_booking_revision' => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Current booking revision', 'torqueharbor' ), 0, PHP_INT_MAX ),
			'participant_count'           => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Participants', 'torqueharbor' ), 1, 100000, 1 ),
			'service_id'                  => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Service', 'torqueharbor' ), 0, PHP_INT_MAX, 1 ),
			'location_id'                 => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Location', 'torqueharbor' ), 0, PHP_INT_MAX, 1 ),
			'return_location_id'          => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Return location', 'torqueharbor' ), 0, PHP_INT_MAX ),
			'customer_id'                 => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Customer', 'torqueharbor' ), 0, PHP_INT_MAX ),
			'vehicle_id'                  => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Vehicle', 'torqueharbor' ), 0, PHP_INT_MAX ),
			'vehicle_category_id'         => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Vehicle category', 'torqueharbor' ), 0, PHP_INT_MAX ),
			'staff_id'                    => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Staff resource', 'torqueharbor' ), 0, PHP_INT_MAX ),
			'fulfillment'                 => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Fulfillment', 'torqueharbor' ), array( 'shop', 'mobile' ), 'shop' ),
			'manual_address'              => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Mobile service address', 'torqueharbor' ), 2000, true ),
			'duration_seconds'            => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Selected duration in seconds', 'torqueharbor' ), 0, 31536000 ),
			'start_at'                    => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Start time in UTC', 'torqueharbor' ), 19 ),
			'end_at'                      => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Return time in UTC', 'torqueharbor' ), 19 ),
			'preferred_at'                => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Preferred diagnostic contact time in UTC', 'torqueharbor' ), 19 ),
			'driver_age'                  => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Driver age', 'torqueharbor' ), 0, 120 ),
			'insurance'                   => TQH_Catalog_Values::tqh_bool( TQH_Guarded_Messages::tqh_get( 'Include insurance', 'torqueharbor' ) ),
			'agreement_accepted'          => TQH_Catalog_Values::tqh_bool( TQH_Guarded_Messages::tqh_get( 'Agreement accepted', 'torqueharbor' ) ),
			'agreement_revision'          => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Agreement revision', 'torqueharbor' ), 0, PHP_INT_MAX ),
			'extras'                      => TQH_Catalog_Values::tqh_rows(
				TQH_Guarded_Messages::tqh_get( 'Selected extras', 'torqueharbor' ),
				array(
					'extra_id' => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Extra', 'torqueharbor' ), 0, PHP_INT_MAX, 1 ),
					'quantity' => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Quantity', 'torqueharbor' ), 0, 100000 ),
				)
			),
		);
	}

	/**
	 * Evaluates visibility, real current ownership, constraints and selected extras.
	 *
	 * This is an internal result containing domain records. It makes no capacity
	 * claim and performs no persistence, network requests or external callbacks.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing consistent read/write unit.
	 * @param array            $selection Typed customer choices.
	 * @param TQH_Actor        $actor Trusted current actor.
	 * @return array Internal records, canonical selection, effective duration and requirements.
	 * @throws TQH_Domain_Exception When the selection is unauthorized or ineligible.
	 */
	public static function tqh_evaluate( TQH_Unit_Of_Work $unit, array $selection, TQH_Actor $actor ): array {
		$selection = TQH_Catalog_Values::tqh_validate( $selection, self::tqh_fields() );
		$service   = TQH_Catalog_Definitions::tqh_active( $unit, 'service', $selection['service_id'] );
		$assigned  = false;
		if ( 0 < $selection['reschedule_booking_id'] && class_exists( 'TQH_Access', false ) ) {
			$original = $unit->tqh_get_record( 'booking', $selection['reschedule_booking_id'] );
			$assigned = null !== $original && $original['revision'] === $selection['reschedule_booking_revision'] && $original['customer_id'] === $selection['customer_id'] && $original['vehicle_id'] === $selection['vehicle_id'] && $original['location_id'] === $selection['location_id'] && $original['data']['service_id'] === $selection['service_id'] && $original['data']['staff_id'] === $selection['staff_id'] && TQH_Access::tqh_staff_booking( $unit, $original, $actor );
		}
		$customer_ids = TQH_Catalog::tqh_customer_ids( $unit, $actor );
		if ( ! $assigned && ! TQH_Catalog::tqh_visible( $unit, $service, $actor, $customer_ids ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_service_unavailable', TQH_Guarded_Messages::tqh_get( 'This service is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		if ( 'session' !== $service['data']['mode'] && 1 !== $selection['participant_count'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_service_participants', TQH_Guarded_Messages::tqh_get( 'Only a session can include more than one participant.', 'torqueharbor' ) );
		}
		$capacity_units = 'request' === $service['data']['mode'] ? 0 : ( 'session' === $service['data']['mode'] ? TQH_Money::tqh_multiply( $service['data']['session_units'], $selection['participant_count'], PHP_INT_MAX ) : 1 );
		$staff          = $assigned || $actor->tqh_can( 'tqh_manage_bookings' ) || $actor->tqh_can( 'tqh_manage_catalog' ) || ( 'rental' === $service['data']['mode'] && $actor->tqh_can( 'tqh_manage_rentals' ) );
		$location       = TQH_Catalog_Definitions::tqh_active( $unit, 'location', $selection['location_id'] );
		if ( 'private' === $location['data']['visibility'] && ! $staff ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_location_unavailable', TQH_Guarded_Messages::tqh_get( 'This location is unavailable.', 'torqueharbor' ) );
		}
		self::tqh_membership( $service['data']['location_ids'], $location['id'] );
		$fulfillment_key = $selection['fulfillment'] . '_enabled';
		if ( ! in_array( $selection['fulfillment'], $service['data']['fulfillment'], true ) || ! $location['data'][ $fulfillment_key ] || ( 'mobile' === $selection['fulfillment'] && '' === $selection['manual_address'] ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_fulfillment_unavailable', TQH_Guarded_Messages::tqh_get( 'Choose available shop or mobile fulfillment and enter the mobile address when required.', 'torqueharbor' ) );
		}
		$customer = null;
		if ( 0 < $selection['customer_id'] ) {
			$customer = TQH_Catalog_Definitions::tqh_active( $unit, 'customer', $selection['customer_id'] );
			if ( ! $staff && ! TQH_Catalog::tqh_owns_customer( $customer, $actor ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_customer_unavailable', TQH_Guarded_Messages::tqh_get( 'This customer profile is unavailable.', 'torqueharbor' ) );
			}
		}
		$vehicle = null;
		if ( 0 < $selection['vehicle_id'] ) {
			$vehicle = TQH_Catalog_Definitions::tqh_active( $unit, 'vehicle', $selection['vehicle_id'] );
			if ( 'rental' === $service['data']['mode'] ) {
				if ( 'company' !== $vehicle['data']['ownership'] || ! $vehicle['data']['rentable'] || 0 !== $vehicle['customer_id'] ) {
					TQH_Domain_Exception::tqh_raise( 'tqh_rental_vehicle', TQH_Guarded_Messages::tqh_get( 'Choose an individual company vehicle available for rental.', 'torqueharbor' ) );
				}
			} elseif ( 'customer' === $vehicle['data']['ownership'] ) {
				$vehicle_customer = TQH_Catalog_Definitions::tqh_active( $unit, 'customer', $vehicle['customer_id'] );
				if ( ( null !== $customer && $customer['id'] !== $vehicle_customer['id'] ) || ( ! $staff && ! TQH_Catalog::tqh_owns_customer( $vehicle_customer, $actor ) ) ) {
					TQH_Domain_Exception::tqh_raise( 'tqh_vehicle_unavailable', TQH_Guarded_Messages::tqh_get( 'This vehicle is unavailable for the selected customer.', 'torqueharbor' ) );
				}
				$customer                 = $vehicle_customer;
				$selection['customer_id'] = $customer['id'];
			} elseif ( ! $staff ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_vehicle_unavailable', TQH_Guarded_Messages::tqh_get( 'This vehicle is unavailable for this service.', 'torqueharbor' ) );
			}
			if ( 0 < $selection['vehicle_category_id'] && $selection['vehicle_category_id'] !== $vehicle['parent_id'] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_vehicle_category', TQH_Guarded_Messages::tqh_get( 'The selected vehicle category does not match the actual vehicle.', 'torqueharbor' ) );
			}
			$selection['vehicle_category_id'] = $vehicle['parent_id'];
		}
		$vehicle_category = null;
		if ( 0 < $selection['vehicle_category_id'] ) {
			$vehicle_category = TQH_Catalog_Definitions::tqh_active( $unit, 'vehicle_category', $selection['vehicle_category_id'] );
		}
		self::tqh_membership( $service['data']['vehicle_category_ids'], $selection['vehicle_category_id'] );
		if ( 0 < $selection['staff_id'] ) {
			$resource = TQH_Catalog_Definitions::tqh_active( $unit, 'resource', $selection['staff_id'] );
			if ( 'staff' !== ( $resource['data']['role'] ?? '' ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_staff_resource', TQH_Guarded_Messages::tqh_get( 'Choose an actual staff resource.', 'torqueharbor' ) );
			}
		}
		$requested_end  = $selection['end_at'];
		$duration       = self::tqh_duration( $selection, $service );
		$extras         = self::tqh_extras( $unit, $service, $selection );
		$extra_duration = 0;
		$requirements   = $service['data']['resource_requirements'];
		foreach ( $extras as $extra ) {
			$extra_duration = TQH_Money::tqh_add( $extra_duration, TQH_Money::tqh_multiply( $extra['record']['data']['duration_seconds_per_unit'], $extra['quantity'], 31536000 ), 31536000 );
			foreach ( $extra['record']['data']['resource_requirements'] as $requirement ) {
				$requirement['units'] = TQH_Money::tqh_multiply( $requirement['units'], $extra['quantity'], 100000 );
				$requirements[]       = $requirement;
			}
		}
		if ( in_array( $service['data']['mode'], array( 'appointment', 'session' ), true ) ) {
			$duration            = TQH_Money::tqh_add( $duration, $extra_duration, 31536000 );
			$selection['end_at'] = self::tqh_instant( $selection['start_at'] )->modify( '+' . $duration . ' seconds' )->format( 'Y-m-d H:i:s' );
			if ( '' !== $requested_end && $requested_end !== $selection['end_at'] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_service_duration', TQH_Guarded_Messages::tqh_get( 'The end time does not match the service and selected extra durations.', 'torqueharbor' ) );
			}
		}
		if ( 'request' === $service['data']['mode'] && ( 0 < $extra_duration || array() !== $requirements ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_request_capacity', TQH_Guarded_Messages::tqh_get( 'A diagnostic request cannot promise occupied resource time. Configure assessment scheduling as a separate service.', 'torqueharbor' ) );
		}
		$return_location = $location;
		if ( 'rental' === $service['data']['mode'] ) {
			$return_id       = 0 < $selection['return_location_id'] ? $selection['return_location_id'] : $location['id'];
			$return_location = TQH_Catalog_Definitions::tqh_active( $unit, 'location', $return_id );
			if ( 'private' === $return_location['data']['visibility'] && ! $staff ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_return_location', TQH_Guarded_Messages::tqh_get( 'The return location is unavailable.', 'torqueharbor' ) );
			}
			if ( $return_id !== $location['id'] && ! $service['data']['rental']['one_way_allowed'] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_one_way_unavailable', TQH_Guarded_Messages::tqh_get( 'This rental must return to its pickup location.', 'torqueharbor' ) );
			}
			if ( $return_id !== $location['id'] ) {
				self::tqh_membership( $location['data']['return_location_ids'], $return_id );
			}
			self::tqh_membership( $service['data']['location_ids'], $return_id );
			$selection['return_location_id'] = $return_id;
			$rental                          = $service['data']['rental'];
			if ( $selection['driver_age'] < $rental['minimum_driver_age'] || ( 0 < $rental['maximum_driver_age'] && $selection['driver_age'] > $rental['maximum_driver_age'] ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_driver_age', TQH_Guarded_Messages::tqh_get( 'The declared driver age does not meet this rental policy.', 'torqueharbor' ) );
			}
			if ( $rental['insurance_required'] ) {
				$selection['insurance'] = true;
			}
		}
		if ( $selection['agreement_accepted'] && $selection['agreement_revision'] !== $service['revision'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_agreement_changed', TQH_Guarded_Messages::tqh_get( 'The agreement changed. Review the current agreement before accepting it.', 'torqueharbor' ), array( 'status' => 409 ) );
		}
		TQH_Data::tqh_require( ( 0 === $selection['reschedule_booking_id'] ) === ( 0 === $selection['reschedule_booking_revision'] ) );
		TQH_Data::tqh_require( ( 0 === $selection['reschedule_rental_id'] ) === ( 0 === $selection['reschedule_rental_revision'] ) && ( 0 === $selection['reschedule_rental_id'] || 0 === $selection['reschedule_booking_id'] ) );
		$reschedule = 0 < $selection['reschedule_rental_id'] ? self::tqh_rental_reschedule_context( $unit, $selection, $service, $actor ) : array();
		if ( 0 < $selection['reschedule_booking_id'] ) {
			TQH_Data::tqh_require( class_exists( 'TQH_Booking_Reschedule', false ) );
			$reschedule = TQH_Booking_Reschedule::tqh_context( $unit, $selection, $service, $actor );
		}
		return array(
			'reschedule'               => $reschedule,
			'selection'                => $selection,
			'service'                  => $service,
			'location'                 => $location,
			'return_location'          => $return_location,
			'vehicle'                  => $vehicle,
			'customer'                 => $customer,
			'vehicle_category'         => $vehicle_category,
			'extras'                   => $extras,
			'duration_seconds'         => $duration,
			'requested_capacity_units' => $capacity_units,
			'extra_duration_seconds'   => $extra_duration,
			'resource_requirements'    => $requirements,
			'public_requirements'      => array(
				'vehicle_required'        => null === $vehicle,
				'agreement_required'      => $service['data']['agreement_required'],
				'agreement_revision'      => $service['revision'],
				'manual_address_required' => 'mobile' === $selection['fulfillment'],
			),
		);
	}


	/**
	 * Binds only an actual owned scheduled rental and reciprocal live capacity.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param array            $selection Validated actual rental selection.
	 * @param array            $service Current selected rental service.
	 * @param TQH_Actor        $actor Actual owner or rental manager.
	 * @return array Actual rental and current capacity.
	 */
	public static function tqh_rental_reschedule_context( TQH_Unit_Of_Work $unit, array $selection, array $service, TQH_Actor $actor ): array {
		TQH_Data::tqh_require( 'rental' === $service['data']['mode'] && class_exists( 'TQH_Rentals', false ) && 0 < $selection['reschedule_rental_id'] && 0 < $selection['reschedule_rental_revision'] && 0 === ( $selection['reschedule_booking_id'] ?? 0 ) );
		$rental = TQH_Rentals::tqh_access( $unit, $selection['reschedule_rental_id'], $actor );
		TQH_Data::tqh_require( $rental['revision'] === $selection['reschedule_rental_revision'] && 'scheduled' === $rental['status'] && $rental['customer_id'] === $selection['customer_id'] && $rental['vehicle_id'] === $selection['vehicle_id'] && $rental['currency'] === $service['data']['currency'] );
		$capacity = $unit->tqh_get_record( 'capacity_reservation', $rental['data']['capacity_reservation_id'] );
		TQH_Data::tqh_require( null !== $capacity && 0 === $capacity['archived'] && $capacity['parent_id'] === $rental['id'] && 'rental' === ( $capacity['data']['owner_type'] ?? '' ) && $capacity['customer_id'] === $rental['customer_id'] && $capacity['vehicle_id'] === $rental['vehicle_id'] && in_array( $capacity['status'], array( 'held', 'confirmed' ), true ) );
		$now = gmdate( 'Y-m-d H:i:s' );
		TQH_Data::tqh_require( 'held' !== $capacity['status'] || ( $capacity['data']['expires_at'] ?? '' ) > $now );
		$cutoff = $rental['data']['policy']['reschedule_cutoff_seconds'] ?? 0;
		TQH_Data::tqh_require( is_int( $cutoff ) && 0 <= $cutoff );
		if ( ! $actor->tqh_can( 'tqh_manage_rentals' ) && self::tqh_instant( $now )->getTimestamp() >= self::tqh_instant( $rental['start_at'] )->getTimestamp() - $cutoff ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_rental_cutoff', TQH_Guarded_Messages::tqh_get( 'The customer rescheduling deadline has passed. Contact the rental team.', 'torqueharbor' ), array( 'status' => 409 ) );
		}
		return array(
			'rental'   => $rental,
			'capacity' => $capacity,
		);
	}

	/**
	 * Resolves a strict UTC timestamp without PHP date normalization.
	 *
	 * @since 1.0.0
	 * @param string $value Canonical UTC year-month-day hour:minute:second.
	 * @return DateTimeImmutable Actual UTC instant.
	 * @throws TQH_Domain_Exception When the timestamp is malformed.
	 */
	public static function tqh_instant( string $value ): DateTimeImmutable {
		$instant = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new DateTimeZone( 'UTC' ) );
		if ( false === $instant || $instant->format( 'Y-m-d H:i:s' ) !== $value ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_catalog_time', TQH_Guarded_Messages::tqh_get( 'Choose a valid UTC date and time.', 'torqueharbor' ) );
		}
		return $instant;
	}

	/**
	 * Computes the selected base duration without assigning an available slot.
	 *
	 * @since 1.0.0
	 * @param array $selection Canonical selection, updated by reference.
	 * @param array $service Active validated service.
	 * @return int Selected elapsed seconds, or zero for a diagnostic request.
	 * @throws TQH_Domain_Exception When mode or duration choices conflict.
	 */
	private static function tqh_duration( array &$selection, array $service ): int {
		$data = $service['data'];
		if ( 'request' === $data['mode'] ) {
			if ( '' !== $selection['start_at'] || '' !== $selection['end_at'] || 0 !== $selection['duration_seconds'] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_request_interval', TQH_Guarded_Messages::tqh_get( 'A diagnostic request has no reserved time interval.', 'torqueharbor' ) );
			}
			if ( '' !== $selection['preferred_at'] ) {
				self::tqh_instant( $selection['preferred_at'] );
			}
			return 0;
		}
		$start = self::tqh_instant( $selection['start_at'] );
		if ( 'rental' === $data['mode'] ) {
			$end      = self::tqh_instant( $selection['end_at'] );
			$duration = $end->getTimestamp() - $start->getTimestamp();
			TQH_Money::tqh_integer( $duration, 31536000 );
			if ( $duration < $data['rental']['minimum_seconds'] || ( 0 < $data['rental']['maximum_seconds'] && $duration > $data['rental']['maximum_seconds'] ) || ( 0 < $selection['duration_seconds'] && $selection['duration_seconds'] !== $duration ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_rental_duration', TQH_Guarded_Messages::tqh_get( 'Choose a rental length within the permitted range.', 'torqueharbor' ) );
			}
		} else {
			$duration = 0 < $selection['duration_seconds'] ? $selection['duration_seconds'] : $data['duration_seconds'];
			if ( ( array() !== $data['duration_choices_seconds'] && ! in_array( $duration, $data['duration_choices_seconds'], true ) ) || ( array() === $data['duration_choices_seconds'] && $duration !== $data['duration_seconds'] ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_service_duration', TQH_Guarded_Messages::tqh_get( 'Choose one of the configured service durations.', 'torqueharbor' ) );
			}
			$end                 = $start->modify( '+' . $duration . ' seconds' )->format( 'Y-m-d H:i:s' );
			$selection['end_at'] = $end;
		}
		$selection['duration_seconds'] = $duration;
		return $duration;
	}

	/**
	 * Resolves mandatory/included/optional extras against actual eligibility.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing consistent unit.
	 * @param array            $service Selected service.
	 * @param array            $selection Canonical selection, updated by reference.
	 * @return array Selected extra records with quantity and included allowance.
	 * @throws TQH_Domain_Exception When quantity, stock or eligibility is invalid.
	 */
	private static function tqh_extras( TQH_Unit_Of_Work $unit, array $service, array &$selection ): array {
		$requested = array();
		foreach ( $selection['extras'] as $choice ) {
			if ( array_key_exists( $choice['extra_id'], $requested ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_extra_duplicate', TQH_Guarded_Messages::tqh_get( 'Choose each extra once.', 'torqueharbor' ) );
			}
			$requested[ $choice['extra_id'] ] = $choice['quantity'];
		}
		$allowed = array_column( $service['data']['extra_rules'], null, 'extra_id' );
		foreach ( array_keys( $requested ) as $id ) {
			if ( ! isset( $allowed[ $id ] ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_extra_unavailable', TQH_Guarded_Messages::tqh_get( 'An extra is unavailable for this service.', 'torqueharbor' ) );
			}
		}
		$resolved            = array();
		$selection['extras'] = array();
		foreach ( $allowed as $id => $rule ) {
			if ( ! $rule['required'] && 0 === $rule['included_quantity'] && ( ! array_key_exists( $id, $requested ) || 0 === $requested[ $id ] ) ) {
				continue;
			}
			$record   = TQH_Catalog_Definitions::tqh_active( $unit, 'service_extra', $id );
			$data     = $record['data'];
			$minimum  = max( $data['minimum'], $rule['minimum'], $rule['required'] ? 1 : 0 );
			$quantity = array_key_exists( $id, $requested ) ? $requested[ $id ] : max( $rule['included_quantity'], $rule['required'] ? $minimum : 0 );
			if ( 0 === $quantity && ! $rule['required'] && 0 === $rule['included_quantity'] ) {
				continue;
			}
			if ( $quantity < max( $minimum, $rule['included_quantity'] ) || $quantity > min( $data['maximum'], $rule['maximum'] ) || ( 'managed' === $data['stock_mode'] && $quantity > $data['stock_quantity'] ) || $data['currency'] !== $service['data']['currency'] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_extra_quantity', TQH_Guarded_Messages::tqh_get( 'An extra has an invalid quantity, stock limit or currency.', 'torqueharbor' ) );
			}
			self::tqh_membership( $data['vehicle_category_ids'], $selection['vehicle_category_id'] );
			self::tqh_membership( $data['location_ids'], $selection['location_id'] );
			$resolved[]            = array(
				'record'            => $record,
				'quantity'          => $quantity,
				'included_quantity' => min( $quantity, TQH_Money::tqh_add( $rule['included_quantity'], $data['free_quantity'], 200000 ) ),
			);
			$selection['extras'][] = array(
				'extra_id' => $id,
				'quantity' => $quantity,
			);
		}
		return $resolved;
	}

	/**
	 * Applies an explicit eligibility set; an empty set means unrestricted.
	 *
	 * @since 1.0.0
	 * @param array $allowed Validated positive identifiers.
	 * @param int   $selected Actual selection or zero when unresolved.
	 * @return void
	 * @throws TQH_Domain_Exception When the actual selection is ineligible.
	 */
	public static function tqh_membership( array $allowed, int $selected ): void {
		if ( array() !== $allowed && ! in_array( $selected, $allowed, true ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_catalog_ineligible', TQH_Guarded_Messages::tqh_get( 'This service or extra is unavailable for the selected vehicle or location.', 'torqueharbor' ) );
		}
	}
}
