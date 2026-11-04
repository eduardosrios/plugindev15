<?php
/**
 * Atomic appointments, capacity sessions and unscheduled diagnostic requests.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps approval, financial facts and actual occupancy as distinct state.
 *
 * @since 1.0.0
 */
final class TQH_Bookings {
	/**
	 * Trusted outcome consumers registered outside guarded units.
	 *
	 * @var array
	 */
	private static array $tqh_state_consumers = array();

	/**
	 * Registers a trusted same-unit booking outcome consumer during bootstrap.
	 *
	 * @since 1.0.0
	 * @param callable $consumer Actual fixed domain callback.
	 * @return void
	 */
	public static function tqh_register_state_consumer( callable $consumer ): void {
		self::$tqh_state_consumers[] = $consumer;
	}

	/**
	 * Creates a bounded atomic group with one exact reviewed contact proof.
	 *
	 * Every quote, profile and typed booking answer is revalidated in this unit.
	 * The private producer context cannot be supplied through a public payload.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing group command transaction.
	 * @param array            $items Ordered actual quote-based booking payloads.
	 * @param TQH_Actor        $actor Actual owner or booking manager.
	 * @return array Actual persisted booking rows in input order.
	 */
	public static function tqh_create_group_in_unit( TQH_Unit_Of_Work $unit, array $items, TQH_Actor $actor ): array {
		TQH_Data::tqh_require( array_is_list( $items ) && 0 < count( $items ) && 100 >= count( $items ) );
		$selections = array();
		$seen       = array();
		$customer   = null;
		foreach ( $items as $item ) {
			TQH_Data::tqh_require( is_array( $item ) );
			self::tqh_keys( $item, array( 'quote_id', 'quote_revision' ), array( 'tip_minor', 'booking_answers', 'symptoms' ) );
			$id = self::tqh_id( $item['quote_id'] );
			TQH_Data::tqh_require( ! isset( $seen[ $id ] ) );
			$seen[ $id ] = true;
			$current     = TQH_Quotes::tqh_assert_current( $unit, $id, self::tqh_id( $item['quote_revision'] ), $actor );
			$evaluation  = $current['evaluation'];
			$selection   = $current['snapshot']['selection'];
			TQH_Data::tqh_require( in_array( $evaluation['service']['data']['mode'], array( 'appointment', 'session' ), true ) && 0 === $selection['reschedule_booking_id'] && 0 === $selection['reschedule_rental_id'] && is_array( $evaluation['customer'] ) && ( null === $customer || $customer === $evaluation['customer'] ) );
			$customer     = $evaluation['customer'];
			$selections[] = $selection;
			TQH_Data::tqh_require( is_array( $item['booking_answers'] ?? array() ) );
			TQH_Fields::tqh_validate( $unit, 'booking', array( $selection['service_id'] ), $item['booking_answers'] ?? array(), array(), $actor, $selection['customer_id'], $selection['vehicle_id'] );
			TQH_Booking_Lifecycle::tqh_reason( $item['symptoms'] ?? '' );
			if ( ! $actor->tqh_can( 'tqh_manage_bookings' ) ) {
				TQH_Fields::tqh_validate( $unit, 'profile', array( $selection['service_id'] ), array(), $customer['data']['custom_fields'] ?? array(), $actor, $selection['customer_id'] );
			}
		}
		$scope = TQH_Booking_Policy::tqh_group_verification_scope( $selections, $actor );
		if ( ! $actor->tqh_can( 'tqh_manage_bookings' ) ) {
			$policy = TQH_Booking_Policy::tqh_current( $unit );
			TQH_Customer_Verification::tqh_consume( $unit, $customer, $policy['data']['email_verification'], $scope );
		}
		$records = array();
		foreach ( $items as $item ) {
			$records[] = self::tqh_create_record( $unit, $item, $actor, 0, $scope );
		}
		return $records;
	}

	/**
	 * Registers fixed domain commands after required classes are loaded.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual shared services.
	 * @return void
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ): void {
		$bus = $plugin->tqh_commands();
		TQH_Reservations::tqh_register_expiry_consumer( 'booking', array( __CLASS__, 'tqh_expired_in_unit' ) );
		TQH_Booking_Lifecycle::tqh_register( $bus );
		$bus->tqh_register( 'bookings.reschedule', array( 'TQH_Booking_Reschedule', 'tqh_apply' ), array( __CLASS__, 'tqh_authorize' ) );
		$bus->tqh_register( 'bookings.create', array( __CLASS__, 'tqh_create' ), array( __CLASS__, 'tqh_authorize' ) );
		$bus->tqh_register( 'bookings.schedule_request', array( __CLASS__, 'tqh_schedule_request' ), array( __CLASS__, 'tqh_authorize' ) );
		$bus->tqh_register( 'bookings.policy.save', array( 'TQH_Booking_Policy', 'tqh_save' ), static fn( array $payload, TQH_Actor $actor ): bool => $actor->tqh_can( 'tqh_manage_settings' ) );
		add_action( 'tqh_register_commands', array( __CLASS__, 'tqh_register_finance' ) );
	}

	/**
	 * Connects explicit trusted financial consumers outside every domain unit.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_register_finance(): void {
		if ( class_exists( 'TQH_Finance', false ) ) {
			foreach ( array( 'booking', 'assessment_request' ) as $type ) {
				TQH_Finance::tqh_register_balance_consumer( $type, array( __CLASS__, 'tqh_finance_changed_in_unit' ) );
			}
		}
	}

	/**
	 * Requires an actual account or the established guest session identity.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed domain input; validation remains in the handler.
	 * @param TQH_Actor $actor Actual actor captured outside the transaction.
	 * @return bool Whether the identity may enter a booking command.
	 */
	public static function tqh_authorize( array $payload, TQH_Actor $actor ): bool {
		return array() !== $payload && ( 0 < $actor->tqh_user_id() || ( 'public' === $actor->tqh_kind() && '' !== ( $actor->tqh_context()['fingerprint'] ?? '' ) ) );
	}

	/**
	 * Creates a real target, consumes its quote and allocates atomically.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded write unit.
	 * @param array            $payload Quote identity/revision and optional integer tip.
	 * @param TQH_Actor        $actor Actual customer or permitted staff actor.
	 * @return array Current authorized booking projection.
	 */
	public static function tqh_create( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		$record = self::tqh_create_in_unit( $unit, $payload, $actor );
		return self::tqh_projection( $unit, $record );
	}

	/**
	 * Implements the shared producer used by actual scheduled-request progression.
	 *
	 * No transport, hook or WordPress error construction occurs inside the unit.
	 * Missing financial source is a safe unavailable result, never a free booking.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded write unit.
	 * @param array            $payload Exact quote id/revision plus optional tip_minor.
	 * @param TQH_Actor        $actor Trusted current actor.
	 * @param int              $request_id Optional. Validated original diagnostic request.
	 * @return array Actual persisted booking or assessment_request.
	 */
	public static function tqh_create_in_unit( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor, int $request_id = 0 ): array {
		return self::tqh_create_record( $unit, $payload, $actor, $request_id, null );
	}

	/**
	 * Persists a single booking using only a private verified group context.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded unit.
	 * @param array            $payload Exact quote-based booking payload.
	 * @param TQH_Actor        $actor Actual current actor.
	 * @param int              $request_id Actual original diagnostic request or zero.
	 * @param string|null      $verified_group Private already-consumed exact group scope.
	 * @return array Actual persisted booking or assessment request.
	 */
	private static function tqh_create_record( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor, int $request_id, ?string $verified_group ): array {
		self::tqh_keys( $payload, array( 'quote_id', 'quote_revision' ), array( 'tip_minor', 'booking_answers', 'symptoms' ) );
		TQH_Data::tqh_require( self::tqh_authorize( $payload, $actor ) );
		if ( ! class_exists( 'TQH_Finance', false ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_booking_finance', TQH_Guarded_Messages::tqh_get( 'Booking financial services are unavailable. Try again when service is restored.', 'torqueharbor' ) );
		}
		$current    = TQH_Quotes::tqh_assert_current( $unit, self::tqh_id( $payload['quote_id'] ), self::tqh_id( $payload['quote_revision'] ), $actor );
		$evaluation = $current['evaluation'];
		$mode       = $evaluation['service']['data']['mode'];
		TQH_Data::tqh_require( in_array( $mode, array( 'appointment', 'session', 'request' ), true ) && ( 0 === $request_id || 'request' !== $mode ) );
		$type          = 'request' === $mode ? 'assessment_request' : 'booking';
		$policy_record = TQH_Booking_Policy::tqh_current( $unit );
		$policy        = TQH_Quote_Discounts::tqh_policy( $policy_record['data'], $current['snapshot']['discount_binding'] );
		$tip           = $payload['tip_minor'] ?? 0;
		TQH_Money::tqh_integer( $tip );
		TQH_Data::tqh_require( 0 === $tip || $policy['allow_tips'] );
		$now = gmdate( 'Y-m-d H:i:s' );
		TQH_Booking_Policy::tqh_limit( $unit, $policy, $evaluation, $now );
		$selection = $current['snapshot']['selection'];
		TQH_Data::tqh_require( 0 === $selection['reschedule_booking_id'] );
		TQH_Data::tqh_require( is_array( $evaluation['customer'] ) && is_array( $evaluation['vehicle'] ) && is_array( $payload['booking_answers'] ?? array() ) );
		$answers  = TQH_Fields::tqh_validate( $unit, 'booking', array( $selection['service_id'] ), $payload['booking_answers'] ?? array(), array(), $actor, $selection['customer_id'], $selection['vehicle_id'] );
		$symptoms = TQH_Booking_Lifecycle::tqh_reason( $payload['symptoms'] ?? '' );
		if ( ! $actor->tqh_can( 'tqh_manage_bookings' ) ) {
			TQH_Fields::tqh_validate( $unit, 'profile', array( $selection['service_id'] ), array(), $evaluation['customer']['data']['custom_fields'] ?? array(), $actor, $selection['customer_id'] );
			if ( null === $verified_group ) {
				TQH_Customer_Verification::tqh_consume( $unit, $evaluation['customer'], $policy['email_verification'], TQH_Booking_Policy::tqh_verification_scope( $selection, $actor ) );
			}
		}
		$data                         = array(
			'custom_fields'           => $answers['values'],
			'field_definitions'       => $answers['definitions'],
			'symptoms'                => $symptoms,
			'customer_snapshot'       => array_intersect_key( $evaluation['customer']['data'], array_flip( array( 'name', 'email', 'phone', 'company', 'billing_address' ) ) ),
			'vehicle_snapshot'        => array_intersect_key( $evaluation['vehicle']['data'], array_flip( array( 'plate', 'vin', 'make', 'model', 'year', 'color', 'odometer_unit' ) ) ),
			'mode'                    => $mode,
			'quote_id'                => $current['quote']['id'],
			'discount_binding'        => $current['snapshot']['discount_binding'],
			'service_id'              => $selection['service_id'],
			'service_revision'        => $evaluation['service']['revision'],
			'staff_id'                => $selection['staff_id'],
			'participant_count'       => $selection['participant_count'],
			'actor_digest'            => $actor->tqh_identity(),
			'approval'                => $policy['default_approval'],
			'occupancy'               => 'none',
			'policy_id'               => $policy_record['id'],
			'policy_revision'         => $policy_record['revision'],
			'policy'                  => $policy,
			'assessment_request_id'   => $request_id,
			'financial_account_id'    => 0,
			'capacity_reservation_id' => 0,
			'booked_at'               => $now,
		);
		$record                       = $unit->tqh_save_record(
			$type,
			array(
				'owner_id'     => $evaluation['customer']['owner_id'],
				'customer_id'  => $selection['customer_id'],
				'vehicle_id'   => $selection['vehicle_id'],
				'location_id'  => $selection['location_id'],
				'staff_id'     => $selection['staff_id'],
				'label'        => $evaluation['service']['label'],
				'status'       => 'request' === $mode ? 'requested' : 'scheduled',
				'currency'     => $current['snapshot']['pricing']['currency'],
				'amount_minor' => $current['snapshot']['pricing']['known_charges']['gross_minor'],
				'start_at'     => 'request' === $mode ? null : $selection['start_at'],
				'end_at'       => $current['snapshot']['effective_end_at'],
				'data'         => $data,
			)
		);
		$financial_policy             = array(
			'payment_mode'     => $policy['payment_mode'],
			'prepayment_kind'  => $policy['prepayment_kind'],
			'prepayment_value' => $policy['prepayment_value'],
			'tip_minor'        => $tip,
		);
		$account                      = TQH_Finance::tqh_open_in_unit( $unit, $type, $record['id'], $current['quote']['id'], $financial_policy, $actor );
		$data['financial_account_id'] = $account['id'];
		TQH_Quotes::tqh_consume( $unit, $current['quote']['id'], $current['quote']['revision'], $actor, $type, $record['id'], $record['revision'] );
		if ( 'booking' === $type ) {
			$balance                         = TQH_Finance::tqh_balance_in_unit( $unit, $account['id'] );
			$confirmed                       = 'approved' === $data['approval'] && 0 === $balance['prepayment_due_minor'];
			$state                           = $confirmed ? 'confirmed' : 'held';
			$expires                         = $confirmed ? null : gmdate( 'Y-m-d H:i:s', time() + $policy['hold_seconds'] );
			$request                         = TQH_Quote_Availability::tqh_request( $evaluation );
			$capacity                        = TQH_Reservations::tqh_reserve_in_unit(
				$unit,
				array( $request ),
				array(
					array(
						'type' => 'booking',
						'id'   => $record['id'],
					),
				),
				$actor,
				'booking.' . $record['id'],
				$state,
				$expires
			);
			$data['capacity_reservation_id'] = $capacity['reservations'][0]['id'];
			$data['occupancy']               = $state;
		}
		$record = $unit->tqh_save_record(
			$type,
			array(
				'id'   => $record['id'],
				'data' => $data,
			),
			$record['revision']
		);
		self::tqh_event( $unit, $type, $record, 'created', $actor );
		return $record;
	}

	/**
	 * Converts an actual unscheduled request into a linked real appointment.
	 *
	 * The assessment fee remains on its original account. Scheduling creates
	 * the separately quoted service account; it never invents a fee credit.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded write unit.
	 * @param array            $payload Current request id/revision and newly issued quote.
	 * @param TQH_Actor        $actor Actual permitted actor.
	 * @return array Linked request and actual new booking projections.
	 */
	public static function tqh_schedule_request( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		self::tqh_keys( $payload, array( 'request_id', 'revision', 'quote_id', 'quote_revision' ), array( 'tip_minor', 'booking_answers', 'symptoms' ) );
		$request = self::tqh_access( $unit, 'assessment_request', self::tqh_id( $payload['request_id'] ), $actor );
		TQH_Data::tqh_require( self::tqh_id( $payload['revision'] ) === $request['revision'] && 'requested' === $request['status'] && 0 === ( $request['data']['booking_id'] ?? 0 ) );
		$quote = TQH_Quotes::tqh_assert_current( $unit, self::tqh_id( $payload['quote_id'] ), self::tqh_id( $payload['quote_revision'] ), $actor );
		TQH_Data::tqh_require( 'request' !== $quote['evaluation']['service']['data']['mode'] && 'rental' !== $quote['evaluation']['service']['data']['mode'] && $quote['quote']['customer_id'] === $request['customer_id'] && $quote['quote']['vehicle_id'] === $request['vehicle_id'] );
		$booking_payload    = array_intersect_key( $payload, array_fill_keys( array( 'quote_id', 'quote_revision', 'tip_minor', 'booking_answers', 'symptoms' ), true ) );
		$booking            = self::tqh_create_in_unit( $unit, $booking_payload, $actor, $request['id'] );
		$data               = $request['data'];
		$data['booking_id'] = $booking['id'];
		$request            = $unit->tqh_save_record(
			'assessment_request',
			array(
				'id'     => $request['id'],
				'status' => 'scheduled',
				'data'   => $data,
			),
			$request['revision']
		);
		self::tqh_event( $unit, 'assessment_request', $request, 'scheduled', $actor );
		return array(
			'request' => self::tqh_projection( $unit, $request ),
			'booking' => self::tqh_projection( $unit, $booking ),
		);
	}

	/**
	 * Checks actual current ownership without accepting zero user equality.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param string           $type Fixed booking or assessment_request type.
	 * @param int              $id Actual requested object.
	 * @param TQH_Actor        $actor Trusted current actor.
	 * @return array Authorized current record.
	 */
	public static function tqh_access( TQH_Unit_Of_Work $unit, string $type, int $id, TQH_Actor $actor ): array {
		TQH_Data::tqh_require( in_array( $type, array( 'booking', 'assessment_request' ), true ) );
		$record   = $unit->tqh_get_record( $type, $id );
		$customer = null === $record ? null : $unit->tqh_get_record( 'customer', $record['customer_id'] );
		if ( null === $record || 0 !== $record['archived'] || ( ! $actor->tqh_can( 'tqh_manage_bookings' ) && ! TQH_Access::tqh_staff_booking( $unit, $record, $actor ) && ( null === $customer || ! TQH_Catalog::tqh_owns_customer( $customer, $actor ) ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_booking_unavailable', TQH_Guarded_Messages::tqh_get( 'This booking or diagnostic request is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		return $record;
	}

	/**
	 * Reconciles funds only against an approved, still-live actual capacity hold.
	 *
	 * This is called solely by the explicit registered financial consumer.
	 * Late payment remains a financial fact without reviving expired capacity.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded financial mutation unit.
	 * @param array            $account Actual saved financial account.
	 * @param TQH_Actor        $actor Actual financial mutation actor retained in audit.
	 * @return void
	 */
	public static function tqh_finance_changed_in_unit( TQH_Unit_Of_Work $unit, array $account, TQH_Actor $actor ): void {
		if ( 'booking' !== $account['data']['target_type'] ) {
			return;
		}
		$record = $unit->tqh_get_record( 'booking', $account['parent_id'] );
		if ( null === $record || ! empty( $record['data']['rescheduling'] ) || 'scheduled' !== $record['status'] || ( $record['data']['financial_account_id'] ?? 0 ) !== $account['id'] || 'approved' !== $record['data']['approval'] ) {
			return;
		}
		$customer = $unit->tqh_get_record( 'customer', $record['customer_id'] );
		if ( null === $customer || in_array( $customer['status'], array( 'erasure_pending', 'redacted' ), true ) || ! empty( $customer['data']['privacy_redacted'] ) ) {
			return;
		}
		$capacity = $unit->tqh_get_record( 'capacity_reservation', $record['data']['capacity_reservation_id'] );
		if ( null === $capacity || 'held' !== $capacity['status'] || ( $capacity['data']['expires_at'] ?? '' ) <= gmdate( 'Y-m-d H:i:s' ) ) {
			return;
		}
		$balance = TQH_Finance::tqh_balance_in_unit( $unit, $account['id'] );
		if ( 0 < $balance['prepayment_due_minor'] ) {
			return;
		}
		TQH_Data::tqh_require( $capacity['parent_id'] === $record['id'] && 'booking' === $capacity['data']['owner_type'] && $capacity['customer_id'] === $record['customer_id'] && $capacity['vehicle_id'] === $record['vehicle_id'] );
		TQH_Reservations::tqh_transition_in_unit( $unit, $capacity['id'], $capacity['revision'], 'confirmed', TQH_Actor::tqh_system( 'bookings.finance' ) );
		$data              = $record['data'];
		$data['occupancy'] = 'confirmed';
		$record            = $unit->tqh_save_record(
			'booking',
			array(
				'id'   => $record['id'],
				'data' => $data,
			),
			$record['revision']
		);
		self::tqh_event( $unit, 'booking', $record, 'payment_confirmed', $actor );
	}

	/**
	 * Reconciles only its actual expired reciprocal capacity in the same unit.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current expiry command guard.
	 * @param array            $capacity Actual newly expired capacity record.
	 * @param TQH_Actor        $actor Actual expiry actor retained for audit.
	 * @return void
	 */
	public static function tqh_expired_in_unit( TQH_Unit_Of_Work $unit, array $capacity, TQH_Actor $actor ): void {
		$record = $unit->tqh_get_record( 'booking', $capacity['parent_id'] );
		if ( null === $record || 'scheduled' !== $record['status'] ) {
			return;
		}
		TQH_Data::tqh_require( 'expired' === $capacity['status'] && 'booking' === $capacity['data']['owner_type'] && $record['data']['capacity_reservation_id'] === $capacity['id'] && $capacity['customer_id'] === $record['customer_id'] && $capacity['vehicle_id'] === $record['vehicle_id'] );
		$data               = $record['data'];
		$data['occupancy']  = 'expired';
		$data['expired_at'] = $capacity['data']['expired_at'];
		$record             = $unit->tqh_save_record(
			'booking',
			array(
				'id'     => $record['id'],
				'status' => 'expired',
				'data'   => $data,
			),
			$record['revision']
		);
		self::tqh_event( $unit, 'booking', $record, 'expired', $actor );
	}

	/**
	 * Projects elapsed holds honestly even before delayed cron reconciliation.
	 *
	 * @since 1.0.0
	 * @param array       $record Actual current booking.
	 * @param array|null  $capacity Actual reciprocal reservation, or null for a request.
	 * @param string|null $at Optional. One captured UTC evaluation instant. Default current time.
	 * @return string Current operational status without changing financial facts.
	 */
	public static function tqh_operational_status( array $record, ?array $capacity, ?string $at = null ): string {
		$at ??= gmdate( 'Y-m-d H:i:s' );
		if ( 'scheduled' === $record['status'] && null !== $capacity && ( 'expired' === $capacity['status'] || ( 'held' === $capacity['status'] && ( $capacity['data']['expires_at'] ?? '' ) <= $at ) ) ) {
			return 'expired';
		}
		return $record['status'];
	}

	/**
	 * Projects current actual occupancy and funds without private actor data.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param array            $record Authorized booking or request.
	 * @param string|null      $at Optional. One captured UTC evaluation instant. Default current time.
	 * @return array Customer-safe operational and financial state.
	 */
	public static function tqh_projection( TQH_Unit_Of_Work $unit, array $record, ?string $at = null ): array {
		$at        ??= gmdate( 'Y-m-d H:i:s' );
		$capacity_id = $record['data']['capacity_reservation_id'] ?? 0;
		$capacity    = 0 < $capacity_id ? $unit->tqh_get_record( 'capacity_reservation', $capacity_id ) : null;
		$occupancy   = null === $capacity ? 'none' : $capacity['status'];
		if ( 'held' === $occupancy && ( $capacity['data']['expires_at'] ?? '' ) <= $at ) {
			$occupancy = 'expired';
		}
		return array(
			'id'                   => $record['id'],
			'revision'             => $record['revision'],
			'type'                 => $record['type'],
			'label'                => $record['label'],
			'status'               => self::tqh_operational_status( $record, $capacity, $at ),
			'mode'                 => $record['data']['mode'],
			'customer_id'          => $record['customer_id'],
			'vehicle_id'           => $record['vehicle_id'],
			'location_id'          => $record['location_id'],
			'start_at'             => $record['start_at'],
			'end_at'               => $record['end_at'],
			'approval'             => $record['data']['approval'],
			'occupancy'            => $occupancy,
			'hold_expires_at'      => 'held' === $occupancy ? $capacity['data']['expires_at'] : null,
			'financial_account_id' => $record['data']['financial_account_id'],
			'balance'              => TQH_Finance::tqh_balance_in_unit( $unit, $record['data']['financial_account_id'] ),
		);
	}

	/**
	 * Appends immutable operational history and an ID-only committed intent.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded write unit.
	 * @param string           $type Actual booking/request type.
	 * @param array            $record Newly persisted operational revision.
	 * @param string           $event Fixed domain outcome.
	 * @param TQH_Actor        $actor Actual outcome actor.
	 * @param array            $details Optional. Validated bounded operational reasons.
	 * @return void
	 */
	public static function tqh_event( TQH_Unit_Of_Work $unit, string $type, array $record, string $event, TQH_Actor $actor, array $details = array() ): void {
		if ( 'booking' === $type ) {
			TQH_Data::tqh_require( $record === $unit->tqh_get_record( 'booking', $record['id'] ) );
			foreach ( self::$tqh_state_consumers as $consumer ) {
				$consumer( $unit, $record, $event, $actor );
			}
		}
		$unit->tqh_save_record(
			'booking_event',
			array(
				'parent_id'   => $record['id'],
				'customer_id' => $record['customer_id'],
				'vehicle_id'  => $record['vehicle_id'],
				'owner_id'    => $actor->tqh_user_id(),
				'code'        => $event,
				'label'       => $record['label'],
				'start_at'    => gmdate( 'Y-m-d H:i:s' ),
				'data'        => array(
					'target_type'     => $type,
					'target_revision' => $record['revision'],
					'status'          => $record['status'],
					'approval'        => $record['data']['approval'],
					'occupancy'       => $record['data']['occupancy'],
					'actor_digest'    => $actor->tqh_identity(),
					'details'         => $details,
				),
			)
		);
		$unit->tqh_enqueue(
			'booking.changed',
			array(
				'type'     => $type,
				'id'       => $record['id'],
				'revision' => $record['revision'],
				'event'    => $event,
			),
			$type . ':' . $record['id'] . ':' . $record['revision']
		);
		TQH_Domain_Notifications::tqh_changed_in_unit( $unit, $type, $record, $event );
		TQH_Booking_Action_Links::tqh_changed( $unit, $record, $actor );
	}

	/**
	 * Requires exactly the fixed required and optional command keys.
	 *
	 * @since 1.0.0
	 * @param array $payload Typed command object.
	 * @param array $required Fixed required keys.
	 * @param array $optional Optional. Explicitly allowed additional keys.
	 * @return void
	 */
	public static function tqh_keys( array $payload, array $required, array $optional = array() ): void {
		TQH_Data::tqh_require( array() === array_diff( $required, array_keys( $payload ) ) && array() === array_diff( array_keys( $payload ), array_merge( $required, $optional ) ) );
	}

	/**
	 * Requires a positive typed record id or revision.
	 *
	 * @since 1.0.0
	 * @param mixed $value Untrusted typed boundary value.
	 * @return int Actual positive integer.
	 */
	public static function tqh_id( mixed $value ): int {
		TQH_Data::tqh_require( is_int( $value ) && 0 < $value );
		return $value;
	}
}
