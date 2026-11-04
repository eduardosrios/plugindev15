<?php
/**
 * Atomic individual-vehicle rental identity, finance and capacity producer.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps rental approval, physical custody, capacity and funds independent.
 *
 * @since 1.0.0
 */
final class TQH_Rentals {

	/**
	 * Registers only fixed rental domain commands and explicit consumers.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Initialized shared application.
	 * @return void
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ): void {
		$bus = $plugin->tqh_commands();
		$bus->tqh_register( 'rentals.create', array( __CLASS__, 'tqh_create' ), array( __CLASS__, 'tqh_authorize' ) );
		foreach ( array(
			'models.save' => array( 'TQH_Rental_Fleet', 'tqh_save_model' ),
			'units.save'  => array( 'TQH_Rental_Fleet', 'tqh_save_unit' ),
			'policy.save' => array( 'TQH_Rental_Policy', 'tqh_save' ),
		) as $name => $handler ) {
			$bus->tqh_register( 'rentals.' . $name, $handler, static fn( array $payload, TQH_Actor $actor ): bool => 'policy.save' === $name ? $actor->tqh_can( 'tqh_manage_settings' ) : $actor->tqh_can( 'tqh_manage_rentals' ) );
		}
		TQH_Rental_Lifecycle::tqh_register( $bus );
		TQH_Reservations::tqh_register_expiry_consumer( 'rental', array( __CLASS__, 'tqh_expired_in_unit' ) );
		add_action( 'tqh_register_commands', array( __CLASS__, 'tqh_register_finance' ) );
		add_action( 'tqh_portal_ready', array( __CLASS__, 'tqh_register_portal' ) );
	}

	/**
	 * Registers one trusted balance consumer outside every transaction.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_register_finance(): void {
		TQH_Finance::tqh_register_balance_consumer( 'rental', array( __CLASS__, 'tqh_finance_changed_in_unit' ) );
	}

	/**
	 * Registers the fixed rental reader after shared portal initialization.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_register_portal(): void {
		if ( class_exists( 'TQH_Portal_Model', false ) ) {
			TQH_Portal_Model::tqh_register_reader( 'rentals', array( 'TQH_Rental_Query', 'tqh_portal' ) );
		}
	}

	/**
	 * Allows an actual authenticated account or trusted public intake identity.
	 *
	 * @since 1.0.0
	 * @param array     $payload Fixed typed command payload.
	 * @param TQH_Actor $actor Actual server-created actor.
	 * @return bool Whether an established identity may enter ownership validation.
	 */
	public static function tqh_authorize( array $payload, TQH_Actor $actor ): bool {
		return array() !== $payload && ( 0 < $actor->tqh_user_id() || ( 'public' === $actor->tqh_kind() && is_string( $actor->tqh_context()['fingerprint'] ?? null ) && '' !== $actor->tqh_context()['fingerprint'] ) );
	}

	/**
	 * Creates one real rental with consumed quote, account and reserved unit.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded unit.
	 * @param array            $payload Actual quote/revision and optional typed intake.
	 * @param TQH_Actor        $actor Actual authorized renter or rental manager.
	 * @return array Actual saved rental projection.
	 */
	public static function tqh_create( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Rental_Values::tqh_shape( $payload, array( 'quote_id', 'quote_revision' ), array( 'tip_minor', 'booking_answers', 'driver_answers' ) );
		TQH_Data::tqh_require( self::tqh_authorize( $payload, $actor ) );
		$current    = TQH_Quotes::tqh_assert_current( $unit, TQH_Rental_Values::tqh_integer( $payload['quote_id'], 1 ), TQH_Rental_Values::tqh_integer( $payload['quote_revision'], 1 ), $actor );
		$evaluation = $current['evaluation'];
		$selection  = $current['snapshot']['selection'];
		TQH_Data::tqh_require( 'rental' === $evaluation['service']['data']['mode'] && 0 === $selection['reschedule_booking_id'] && 0 === ( $selection['reschedule_rental_id'] ?? 0 ) && is_array( $evaluation['customer'] ) && is_array( $evaluation['vehicle'] ) );
		$customer = $evaluation['customer'];
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_rentals' ) || TQH_Catalog::tqh_owns_customer( $customer, $actor ) );
		$fleet_unit = TQH_Rental_Fleet::tqh_for_vehicle( $unit, $selection['vehicle_id'] );
		$group      = TQH_Rental_Values::tqh_active( $unit, 'rental_model', $fleet_unit['parent_id'] );
		TQH_Data::tqh_require( $fleet_unit['location_id'] === $selection['location_id'] && ( array() === $group['data']['service_ids'] || in_array( $selection['service_id'], $group['data']['service_ids'], true ) ) );
		$policy_record = TQH_Rental_Policy::tqh_current( $unit );
		$policy        = TQH_Quote_Discounts::tqh_policy( $policy_record['data'], $current['snapshot']['discount_binding'] );
		$checkout      = TQH_Rental_Policy::tqh_checkout( $unit, $current['snapshot']['pricing'], null, $current['snapshot']['discount_binding'] );
		TQH_Data::tqh_require( ( $current['snapshot']['checkout'] ?? null ) === $checkout && ( ! $policy['weekly_multiple'] || 0 === $evaluation['duration_seconds'] % 604800 ) );
		$tip = TQH_Rental_Values::tqh_integer( $payload['tip_minor'] ?? 0, 0, TQH_Money::TQH_MAX_AMOUNT );
		TQH_Data::tqh_require( 0 === $tip || $policy['allow_tips'] );
		TQH_Data::tqh_require( is_array( $payload['booking_answers'] ?? array() ) && is_array( $payload['driver_answers'] ?? array() ) );
		$booking_fields = TQH_Fields::tqh_validate( $unit, 'booking', array( $selection['service_id'] ), $payload['booking_answers'] ?? array(), array(), $actor, $customer['id'], $selection['vehicle_id'] );
		$driver_fields  = TQH_Fields::tqh_validate( $unit, 'driver', array( $selection['service_id'] ), $payload['driver_answers'] ?? array(), array(), $actor, $customer['id'], $selection['vehicle_id'] );
		if ( ! $actor->tqh_can( 'tqh_manage_rentals' ) ) {
			TQH_Fields::tqh_validate( $unit, 'profile', array( $selection['service_id'] ), array(), $customer['data']['custom_fields'] ?? array(), $actor, $customer['id'] );
			$contact_policy = TQH_Booking_Policy::tqh_current( $unit );
			TQH_Customer_Verification::tqh_consume( $unit, $customer, $contact_policy['data']['email_verification'], TQH_Booking_Policy::tqh_verification_scope( $selection, $actor ) );
		}
		$now  = gmdate( 'Y-m-d H:i:s' );
		$gate = self::tqh_vehicle_availability_in_unit( $unit, $selection['vehicle_id'], $selection['start_at'], $evaluation['end_at'], $now );
		if ( $gate['blocked'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_rental_unavailable', TQH_Guarded_Messages::tqh_get( 'This individual vehicle is unavailable. Check current fleet and maintenance status.', 'torqueharbor' ) );
		}
		$data                         = array(
			'mode'                    => 'rental',
			'service_id'              => $selection['service_id'],
			'service_revision'        => $evaluation['service']['revision'],
			'quote_id'                => $current['quote']['id'],
			'discount_binding'        => $current['snapshot']['discount_binding'],
			'return_location_id'      => $selection['return_location_id'],
			'model_id'                => $group['id'],
			'model_revision'          => $group['revision'],
			'fleet_unit_revision'     => $fleet_unit['revision'],
			'customer_snapshot'       => array_intersect_key( $customer['data'], array_flip( array( 'name', 'email', 'phone', 'company', 'billing_address' ) ) ),
			'vehicle_snapshot'        => array_intersect_key( $evaluation['vehicle']['data'], array_flip( array( 'plate', 'vin', 'make', 'model', 'year', 'color', 'odometer_unit' ) ) ),
			'model_snapshot'          => $group['data'],
			'policy_id'               => $policy_record['id'],
			'policy_revision'         => $policy_record['revision'],
			'policy'                  => $policy,
			'custom_fields'           => $booking_fields['values'],
			'field_definitions'       => $booking_fields['definitions'],
			'driver_fields'           => $driver_fields['values'],
			'driver_definitions'      => $driver_fields['definitions'],
			'approval'                => $policy['default_approval'],
			'occupancy'               => 'none',
			'financial_account_id'    => 0,
			'capacity_reservation_id' => 0,
			'actor_digest'            => $actor->tqh_identity(),
			'booked_at'               => $now,
			'actual_pickup_at'        => null,
			'actual_return_at'        => null,
			'pickup_inspection_id'    => 0,
			'return_inspection_id'    => 0,
			'contract_document_id'    => 0,
			'return_buffer_seconds'   => $evaluation['service']['data']['buffer_after_seconds'],
		);
		$record                       = $unit->tqh_save_record(
			'rental',
			array(
				'parent_id'    => $fleet_unit['id'],
				'owner_id'     => $customer['owner_id'],
				'customer_id'  => $customer['id'],
				'vehicle_id'   => $selection['vehicle_id'],
				'location_id'  => $selection['location_id'],
				'label'        => $evaluation['service']['label'],
				'status'       => 'scheduled',
				'currency'     => $current['snapshot']['pricing']['currency'],
				'amount_minor' => $current['snapshot']['pricing']['known_charges']['gross_minor'],
				'start_at'     => $selection['start_at'],
				'end_at'       => $evaluation['end_at'],
				'data'         => $data,
			)
		);
		$account                      = TQH_Finance::tqh_open_in_unit(
			$unit,
			'rental',
			$record['id'],
			$current['quote']['id'],
			array(
				'payment_mode'     => $policy['payment_mode'],
				'prepayment_kind'  => $policy['prepayment_kind'],
				'prepayment_value' => $policy['prepayment_value'],
				'tip_minor'        => $tip,
			),
			$actor
		);
		$data['financial_account_id'] = $account['id'];
		TQH_Quotes::tqh_consume_checked_in_unit( $unit, $current, $actor, 'rental', $record['id'], $record['revision'] );
		$balance                         = TQH_Finance::tqh_balance_in_unit( $unit, $account['id'] );
		$confirmed                       = 'approved' === $data['approval'] && 0 === $balance['prepayment_due_minor'];
		$state                           = $confirmed ? 'confirmed' : 'held';
		$expires                         = $confirmed ? null : gmdate( 'Y-m-d H:i:s', time() + $policy['hold_seconds'] );
		$capacity                        = TQH_Reservations::tqh_reserve_in_unit(
			$unit,
			array( TQH_Quote_Availability::tqh_request( $evaluation ) ),
			array(
				array(
					'type' => 'rental',
					'id'   => $record['id'],
				),
			),
			$actor,
			'rental.' . $record['id'],
			$state,
			$expires
		);
		$data['capacity_reservation_id'] = $capacity['reservations'][0]['id'];
		$data['occupancy']               = $state;
		$record                          = $unit->tqh_save_record(
			'rental',
			array(
				'id'   => $record['id'],
				'data' => $data,
			),
			$record['revision']
		);
		self::tqh_event( $unit, $record, 'created', $actor );
		return self::tqh_projection( $unit, $record );
	}

	/**
	 * Exposes the accepted fixed pure fleet gate to the shared allocator.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual same-unit reader.
	 * @param int              $vehicle_id Actual resource-linked vehicle.
	 * @param string           $start_at Proposed UTC pickup.
	 * @param string           $end_at Proposed UTC return.
	 * @param string           $now Captured UTC evaluation time.
	 * @return array Blocked/reasons/current revision references.
	 */
	public static function tqh_vehicle_availability_in_unit( TQH_Unit_Of_Work $unit, int $vehicle_id, string $start_at, string $end_at, string $now ): array {
		return TQH_Rental_Availability::tqh_check( $unit, $vehicle_id, $start_at, $end_at, $now );
	}

	/**
	 * Checks actual current rental/customer ownership, never copied owner IDs.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param int              $id Actual rental ID.
	 * @param TQH_Actor        $actor Actual established actor.
	 * @return array Authorized rental record.
	 */
	public static function tqh_access( TQH_Unit_Of_Work $unit, int $id, TQH_Actor $actor ): array {
		$record   = TQH_Rental_Values::tqh_active( $unit, 'rental', $id );
		$customer = $unit->tqh_get_record( 'customer', $record['customer_id'] );
		if ( ! $actor->tqh_can( 'tqh_manage_rentals' ) && ( null === $customer || ! TQH_Catalog::tqh_owns_customer( $customer, $actor ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_rental_access', TQH_Guarded_Messages::tqh_get( 'This rental is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		return $record;
	}

	/**
	 * Confirms only approved actual live holds after sufficient real payment.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing financial guard.
	 * @param array            $account Actual saved financial account.
	 * @param TQH_Actor        $actor Actual financial mutation actor, retained in audit.
	 * @return void
	 */
	public static function tqh_finance_changed_in_unit( TQH_Unit_Of_Work $unit, array $account, TQH_Actor $actor ): void {
		if ( 'rental' !== $account['data']['target_type'] ) {
			return;
		}
		$record = $unit->tqh_get_record( 'rental', $account['parent_id'] );
		if ( null === $record || ! empty( $record['data']['rescheduling'] ) || 'scheduled' !== $record['status'] || ( $record['data']['financial_account_id'] ?? 0 ) !== $account['id'] || 'approved' !== $record['data']['approval'] ) {
			return;
		}
		$customer = $unit->tqh_get_record( 'customer', $record['customer_id'] );
		if ( null === $customer || in_array( $customer['status'], array( 'erasure_pending', 'redacted' ), true ) || ! empty( $customer['data']['privacy_redacted'] ) ) {
			return;
		}
		$capacity = $unit->tqh_get_record( 'capacity_reservation', $record['data']['capacity_reservation_id'] );
		if ( null === $capacity || 'held' !== $capacity['status'] || ( $capacity['data']['expires_at'] ?? '' ) <= gmdate( 'Y-m-d H:i:s' ) || 0 < TQH_Finance::tqh_balance_in_unit( $unit, $account['id'] )['prepayment_due_minor'] ) {
			return;
		}
		TQH_Data::tqh_require( 'rental' === $capacity['data']['owner_type'] && $record['id'] === $capacity['parent_id'] && $record['vehicle_id'] === $capacity['vehicle_id'] && $record['customer_id'] === $capacity['customer_id'] );
		TQH_Reservations::tqh_transition_in_unit( $unit, $capacity['id'], $capacity['revision'], 'confirmed', TQH_Actor::tqh_system( 'rentals.finance' ) );
		$data              = $record['data'];
		$data['occupancy'] = 'confirmed';
		$record            = $unit->tqh_save_record(
			'rental',
			array(
				'id'   => $record['id'],
				'data' => $data,
			),
			$record['revision']
		);
		self::tqh_event( $unit, $record, 'payment_confirmed', $actor );
	}

	/**
	 * Persists actual hold expiry without reviving payment or physical custody.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing expiry guard.
	 * @param array            $capacity Newly expired reciprocal capacity.
	 * @param TQH_Actor        $actor Actual expiry actor.
	 * @return void
	 */
	public static function tqh_expired_in_unit( TQH_Unit_Of_Work $unit, array $capacity, TQH_Actor $actor ): void {
		$record = $unit->tqh_get_record( 'rental', $capacity['parent_id'] );
		if ( null === $record || 'scheduled' !== $record['status'] ) {
			return;
		}
		TQH_Data::tqh_require( 'expired' === $capacity['status'] && 'rental' === $capacity['data']['owner_type'] && $capacity['id'] === $record['data']['capacity_reservation_id'] && $record['vehicle_id'] === $capacity['vehicle_id'] && $record['customer_id'] === $capacity['customer_id'] );
		$data               = $record['data'];
		$data['occupancy']  = 'expired';
		$data['expired_at'] = $capacity['data']['expired_at'];
		$record             = $unit->tqh_save_record(
			'rental',
			array(
				'id'     => $record['id'],
				'status' => 'expired',
				'data'   => $data,
			),
			$record['revision']
		);
		self::tqh_event( $unit, $record, 'expired', $actor );
	}

	/**
	 * Returns truthful operational state and actual independent financial facts.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param array            $record Authorized actual rental.
	 * @return array Customer-safe operational projection.
	 */
	public static function tqh_projection( TQH_Unit_Of_Work $unit, array $record ): array {
		$capacity  = $unit->tqh_get_record( 'capacity_reservation', $record['data']['capacity_reservation_id'] );
		$occupancy = null === $capacity ? 'none' : $capacity['status'];
		if ( 'held' === $occupancy && ( $capacity['data']['expires_at'] ?? '' ) <= gmdate( 'Y-m-d H:i:s' ) ) {
			$occupancy = 'expired';
		}
		return array(
			'id'                   => $record['id'],
			'revision'             => $record['revision'],
			'type'                 => 'rental',
			'mode'                 => 'rental',
			'label'                => $record['label'],
			'status'               => 'scheduled' === $record['status'] && 'expired' === $occupancy ? 'expired' : $record['status'],
			'approval'             => $record['data']['approval'],
			'occupancy'            => $occupancy,
			'hold_expires_at'      => 'held' === $occupancy ? $capacity['data']['expires_at'] : null,
			'customer_id'          => $record['customer_id'],
			'vehicle_id'           => $record['vehicle_id'],
			'fleet_unit_id'        => $record['parent_id'],
			'model_id'             => $record['data']['model_id'],
			'location_id'          => $record['location_id'],
			'return_location_id'   => $record['data']['return_location_id'],
			'start_at'             => $record['start_at'],
			'end_at'               => $record['end_at'],
			'actual_pickup_at'     => $record['data']['actual_pickup_at'],
			'actual_return_at'     => $record['data']['actual_return_at'],
			'overdue'              => 'started' === $record['status'] && $record['end_at'] <= gmdate( 'Y-m-d H:i:s' ),
			'pickup_inspection_id' => $record['data']['pickup_inspection_id'],
			'return_inspection_id' => $record['data']['return_inspection_id'],
			'contract_document_id' => $record['data']['contract_document_id'],
			'financial_account_id' => $record['data']['financial_account_id'],
			'balance'              => TQH_Finance::tqh_balance_in_unit( $unit, $record['data']['financial_account_id'] ),
			'charge_review'        => $record['data']['charge_review'] ?? null,
			'future_conflicts'     => $record['data']['future_conflicts'] ?? array(),
		);
	}

	/**
	 * Appends immutable event provenance and an ID-only durable dispatch intent.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded unit.
	 * @param array            $record Actual saved rental revision.
	 * @param string           $event Server-fixed outcome.
	 * @param TQH_Actor        $actor Actual actor.
	 * @param array            $details Optional. Validated event-specific facts.
	 * @return void
	 */
	public static function tqh_event( TQH_Unit_Of_Work $unit, array $record, string $event, TQH_Actor $actor, array $details = array() ): void {
		$unit->tqh_save_record(
			'rental_event',
			array(
				'parent_id'   => $record['id'],
				'customer_id' => $record['customer_id'],
				'vehicle_id'  => $record['vehicle_id'],
				'location_id' => $record['location_id'],
				'code'        => $event,
				'start_at'    => gmdate( 'Y-m-d H:i:s' ),
				'data'        => array(
					'rental_revision' => $record['revision'],
					'status'          => $record['status'],
					'approval'        => $record['data']['approval'],
					'occupancy'       => $record['data']['occupancy'],
					'actor_digest'    => $actor->tqh_identity(),
					'details'         => $details,
				),
			)
		);
		$unit->tqh_enqueue(
			'rental.changed',
			array(
				'id'       => $record['id'],
				'revision' => $record['revision'],
				'event'    => $event,
			),
			'rental:' . $record['id'] . ':' . $record['revision']
		);
		TQH_Domain_Notifications::tqh_changed_in_unit( $unit, 'rental', $record, $event );
	}
}
