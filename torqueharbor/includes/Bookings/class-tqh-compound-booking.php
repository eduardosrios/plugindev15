<?php
/**
 * Genuine single-root compound booking and complete atomic rescheduling.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Retains every component while reusing the shared capacity and financial engines.
 *
 * @since 1.0.0
 */
final class TQH_Compound_Booking {
	/**
	 * Registers the actual compiler adapter outside all guarded units.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Actual shared dispatcher.
	 * @return void
	 */
	public static function tqh_register( TQH_Command_Bus $bus ): void {
		TQH_Compound_Visits::tqh_register_allocator( array( __CLASS__, 'tqh_plan' ), array( __CLASS__, 'tqh_commit' ) );
		$bus->tqh_register( 'compound.reschedule', array( __CLASS__, 'tqh_reschedule' ), array( 'TQH_Visit_Values', 'tqh_authorize' ) );
	}

	/**
	 * Plans current compiled component demand using the actual shared D04 search.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param array            $compiled Actual current server compiler output.
	 * @param TQH_Actor        $actor Actual owner/manager.
	 * @return array Actual complete capacity state plus exact verification scope.
	 */
	public static function tqh_plan( TQH_Unit_Of_Work $unit, array $compiled, TQH_Actor $actor ): array {
		TQH_Visit_Values::tqh_customer( $unit, $compiled['customer_id'], $actor );
		$result                       = TQH_Availability_Planner::tqh_plan_compound( $unit, $compiled, gmdate( 'Y-m-d H:i:s' ) );
		$result['verification_scope'] = TQH_Booking_Policy::tqh_group_verification_scope( array_column( $compiled['components'], 'selection' ), $actor );
		return $result;
	}

	/**
	 * Validates each actual current component's intake, profile and restrictions.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guard.
	 * @param array            $compiled Current server facts.
	 * @param array            $items Ordered actual component answers/symptoms.
	 * @param TQH_Actor        $actor Actual identity.
	 * @param array            $policy Actual current or immutable saved booking policy.
	 * @param int              $ignore Existing root during a full reschedule, otherwise zero.
	 * @param array|null       $booking Actual existing full-reschedule root, otherwise null.
	 * @param array|null       $capacity Current exact reciprocal capacity, otherwise null.
	 * @return array Current evaluation, validated components and current customer.
	 */
	private static function tqh_validate( TQH_Unit_Of_Work $unit, array $compiled, array $items, TQH_Actor $actor, array $policy, int $ignore = 0, ?array $booking = null, ?array $capacity = null ): array {
		TQH_Data::tqh_require( array_is_list( $items ) && count( $items ) === count( $compiled['components'] ) );
		$customer = TQH_Visit_Values::tqh_customer( $unit, $compiled['customer_id'], $actor );
		$vehicle  = TQH_Visit_Values::tqh_active( $unit, 'vehicle', $compiled['vehicle_id'] );
		TQH_Data::tqh_require( $vehicle['customer_id'] === $customer['id'] );
		$validated = array();
		$first     = null;
		foreach ( $compiled['components'] as $index => $component ) {
			TQH_Data::tqh_require( is_array( $items[ $index ] ) );
			TQH_Bookings::tqh_keys( $items[ $index ], array( 'booking_answers', 'symptoms' ) );
			TQH_Data::tqh_require( is_array( $items[ $index ]['booking_answers'] ) );
			$current = null === $booking ? TQH_Pricing::tqh_quote_in_unit( $unit, $component['selection'], $actor, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) ) : TQH_Quotes::tqh_evaluate_compound_component_in_unit( $unit, $component['selection'], $actor, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ), $booking, $capacity, $component['key'] );
			TQH_Data::tqh_require( $component['snapshot'] === $current['snapshot'] && TQH_Quote_Availability::tqh_request( $current['evaluation'] ) === $component['request'] && 0 === $component['selection']['reschedule_booking_id'] );
			$first ??= $current['evaluation'];
			TQH_Data::tqh_require( ! $component['snapshot']['agreement']['required'] || true === $component['selection']['agreement_accepted'] );
			$allowed = $current['evaluation']['service']['data']['payment_methods'] ?? array( $component['snapshot']['checkout']['payment_mode'] );
			TQH_Data::tqh_require( is_array( $allowed ) && in_array( $policy['payment_mode'], $allowed, true ) && $policy['payment_mode'] === $component['snapshot']['checkout']['payment_mode'] );
			$answers = TQH_Fields::tqh_validate( $unit, 'booking', array( $component['selection']['service_id'] ), $items[ $index ]['booking_answers'], array(), $actor, $customer['id'], $vehicle['id'] );
			if ( ! $actor->tqh_can( 'tqh_manage_bookings' ) ) {
				TQH_Fields::tqh_validate( $unit, 'profile', array( $component['selection']['service_id'] ), array(), $customer['data']['custom_fields'] ?? array(), $actor, $customer['id'] );
			}
			$validated[] = array(
				'key'               => $component['key'],
				'custom_fields'     => $answers['values'],
				'field_definitions' => $answers['definitions'],
				'symptoms'          => TQH_Booking_Lifecycle::tqh_reason( $items[ $index ]['symptoms'] ),
			);
		}
		TQH_Booking_Policy::tqh_limit( $unit, $policy, $first, gmdate( 'Y-m-d H:i:s' ), $ignore );
		return array(
			'evaluation' => $first,
			'items'      => $validated,
			'customer'   => $customer,
			'vehicle'    => $vehicle,
		);
	}

	/**
	 * Persists a server aggregate quote; ordinary single-service assertion is unused.
	 *
	 * The quote and subsequent consumed pointer never escape this same unit
	 * before the genuine root, financial account and complete allocation commit.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guard.
	 * @param array            $compiled Exact current compiler facts.
	 * @param TQH_Actor        $actor Actual selecting identity.
	 * @param array|null       $booking Existing root whose saved checkout policy must remain intact.
	 * @return array Genuine immutable aggregate quote record.
	 */
	private static function tqh_quote( TQH_Unit_Of_Work $unit, array $compiled, TQH_Actor $actor, ?array $booking = null ): array {
		$definition = TQH_Visit_Values::tqh_active( $unit, 'compound_definition', $compiled['definition_id'] );
		TQH_Data::tqh_require( $definition['revision'] === $compiled['definition_revision'] );
		$snapshot                                  = $compiled['components'][0]['snapshot'];
		$gross                                     = $compiled['pricing']['known_charges']['gross_minor'];
		$snapshot['pricing']['known_charges']      = $compiled['pricing']['known_charges'];
		$snapshot['pricing']['repair_total_minor'] = $gross;
		$snapshot['pricing']['collection_minor']   = $gross;
		$snapshot['pricing']['secondary_display']  = TQH_Secondary_Currency::tqh_display( $snapshot['pricing'] );
		$snapshot['checkout']                      = TQH_Booking_Policy::tqh_checkout( $unit, $snapshot['pricing'], $booking, $snapshot['discount_binding'] );
		$snapshot['effective_duration_seconds']    = TQH_Resource_Promises::tqh_time( $compiled['end_at'] ) - TQH_Resource_Promises::tqh_time( $compiled['start_at'] );
		$snapshot['effective_end_at']              = $compiled['end_at'];
		$snapshot['actor_digest']                  = $actor->tqh_identity();
		$snapshot['compound']                      = array(
			'definition_id'       => $definition['id'],
			'definition_revision' => $definition['revision'],
			'definition_snapshot' => $definition['data'],
			'compiled'            => $compiled,
		);
		$snapshot['agreement']['components']       = array_column( array_column( $compiled['components'], 'snapshot' ), 'agreement' );
		$snapshot['calculated_at']                 = gmdate( 'Y-m-d H:i:s' );
		$snapshot['expires_at']                    = gmdate( 'Y-m-d H:i:s', time() + 60 );
		$snapshot['binding_digest']                = $compiled['digest'];
		return $unit->tqh_save_record(
			'quote',
			array(
				'parent_id'    => $definition['id'],
				'owner_id'     => $actor->tqh_user_id(),
				'customer_id'  => $compiled['customer_id'],
				'vehicle_id'   => $compiled['vehicle_id'],
				'location_id'  => $compiled['location_id'],
				'label'        => $definition['label'],
				'status'       => 'issued',
				'currency'     => $compiled['pricing']['currency'],
				'amount_minor' => $gross,
				'start_at'     => $compiled['start_at'],
				'end_at'       => $compiled['end_at'],
				'data'         => $snapshot,
			)
		);
	}

	/**
	 * Binds the aggregate quote to its one actual root before financial opening.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guard.
	 * @param array            $quote Actual newly created aggregate quote.
	 * @param array            $booking Genuine persisted root.
	 * @param TQH_Actor        $actor Actual selecting identity.
	 * @return array Exact consumed immutable quote.
	 */
	private static function tqh_consume( TQH_Unit_Of_Work $unit, array $quote, array $booking, TQH_Actor $actor ): array {
		TQH_Data::tqh_require( $quote === $unit->tqh_get_record( 'quote', $quote['id'] ) && 'issued' === $quote['status'] && $booking === $unit->tqh_get_record( 'booking', $booking['id'] ) && $booking['data']['quote_id'] === $quote['id'] && $booking['data']['compound']['compiled'] === $quote['data']['compound']['compiled'] && hash_equals( $quote['data']['actor_digest'], $actor->tqh_identity() ) );
		$data                = $quote['data'];
		$data['consumption'] = array(
			'type'         => 'booking',
			'id'           => $booking['id'],
			'revision'     => $booking['revision'],
			'actor_digest' => $actor->tqh_identity(),
			'at'           => gmdate( 'Y-m-d H:i:s' ),
		);
		$consumed            = $unit->tqh_save_record(
			'quote',
			array(
				'id'     => $quote['id'],
				'status' => 'consumed',
				'data'   => $data,
			),
			$quote['revision']
		);
		foreach ( $booking['data']['compound']['compiled']['components'] as $component ) {
			TQH_Discounts::tqh_consume_in_unit( $unit, $component['snapshot']['discount_binding'], $booking, $actor, $component['key'] );
		}
		return $consumed;
	}
	/**
	 * Creates one root with exact component snapshots, account and vehicle envelope.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual existing compound command guard.
	 * @param array            $compiled Current server compiler DTO.
	 * @param array            $items Ordered actual component intake.
	 * @param TQH_Actor        $actor Actual owner/manager.
	 * @return array Actual root, component facts and genuine financial account ID.
	 */
	public static function tqh_commit( TQH_Unit_Of_Work $unit, array $compiled, array $items, TQH_Actor $actor ): array {
		$policy_record = TQH_Booking_Policy::tqh_current( $unit );
		$policy        = TQH_Quote_Discounts::tqh_policy( $policy_record['data'], $compiled['components'][0]['snapshot']['discount_binding'] );
		$current       = self::tqh_validate( $unit, $compiled, $items, $actor, $policy );
		$plan          = self::tqh_plan( $unit, $compiled, $actor );
		TQH_Data::tqh_require( 'available' === $plan['state'] );
		if ( ! $actor->tqh_can( 'tqh_manage_bookings' ) ) {
			TQH_Customer_Verification::tqh_consume( $unit, $current['customer'], $policy['email_verification'], $plan['verification_scope'] );
		}
		$quote                           = self::tqh_quote( $unit, $compiled, $actor );
		$selection                       = $compiled['components'][0]['selection'];
		$data                            = array(
			'custom_fields'           => $current['items'][0]['custom_fields'],
			'field_definitions'       => $current['items'][0]['field_definitions'],
			'symptoms'                => $current['items'][0]['symptoms'],
			'customer_snapshot'       => array_intersect_key( $current['customer']['data'], array_flip( array( 'name', 'email', 'phone', 'company', 'billing_address' ) ) ),
			'vehicle_snapshot'        => array_intersect_key( $current['vehicle']['data'], array_flip( array( 'plate', 'vin', 'make', 'model', 'year', 'color', 'odometer_unit' ) ) ),
			'mode'                    => $current['evaluation']['service']['data']['mode'],
			'quote_id'                => $quote['id'],
			'discount_binding'        => $quote['data']['discount_binding'],
			'service_id'              => $selection['service_id'],
			'service_revision'        => $current['evaluation']['service']['revision'],
			'staff_id'                => $selection['staff_id'],
			'participant_count'       => $selection['participant_count'],
			'actor_digest'            => $actor->tqh_identity(),
			'approval'                => $policy['default_approval'],
			'occupancy'               => 'none',
			'policy_id'               => $policy_record['id'],
			'policy_revision'         => $policy_record['revision'],
			'policy'                  => $policy,
			'assessment_request_id'   => 0,
			'financial_account_id'    => 0,
			'capacity_reservation_id' => 0,
			'booked_at'               => gmdate( 'Y-m-d H:i:s' ),
			'compound'                => array(
				'compiled' => $compiled,
				'items'    => $current['items'],
			),
		);
		$booking                         = $unit->tqh_save_record(
			'booking',
			array(
				'owner_id'     => $current['customer']['owner_id'],
				'customer_id'  => $compiled['customer_id'],
				'vehicle_id'   => $compiled['vehicle_id'],
				'location_id'  => $compiled['location_id'],
				'staff_id'     => $selection['staff_id'],
				'label'        => $quote['label'],
				'status'       => 'scheduled',
				'currency'     => $quote['currency'],
				'amount_minor' => $quote['amount_minor'],
				'start_at'     => $compiled['start_at'],
				'end_at'       => $compiled['end_at'],
				'data'         => $data,
			)
		);
		$quote                           = self::tqh_consume( $unit, $quote, $booking, $actor );
		$account                         = TQH_Finance::tqh_open_in_unit(
			$unit,
			'booking',
			$booking['id'],
			$quote['id'],
			array(
				'payment_mode'     => $policy['payment_mode'],
				'prepayment_kind'  => $policy['prepayment_kind'],
				'prepayment_value' => $policy['prepayment_value'],
				'tip_minor'        => 0,
			),
			$actor
		);
		$data['financial_account_id']    = $account['id'];
		$booking                         = $unit->tqh_save_record(
			'booking',
			array(
				'id'   => $booking['id'],
				'data' => $data,
			),
			$booking['revision']
		);
		$balance                         = TQH_Finance::tqh_balance_in_unit( $unit, $account['id'] );
		$state                           = 'approved' === $data['approval'] && 0 === $balance['prepayment_due_minor'] ? 'confirmed' : 'held';
		$capacity                        = TQH_Reservations::tqh_reserve_compound_in_unit(
			$unit,
			$compiled,
			array(
				'type' => 'booking',
				'id'   => $booking['id'],
			),
			$actor,
			'booking.' . $booking['id'],
			$state,
			'held' === $state ? gmdate( 'Y-m-d H:i:s', time() + $policy['hold_seconds'] ) : null
		);
		$data['capacity_reservation_id'] = $capacity['reservations'][0]['id'];
		$data['occupancy']               = $state;
		$booking                         = $unit->tqh_save_record(
			'booking',
			array(
				'id'   => $booking['id'],
				'data' => $data,
			),
			$booking['revision']
		);
		TQH_Bookings::tqh_event( $unit, 'booking', $booking, 'created', $actor );
		return array(
			'visit'      => TQH_Bookings::tqh_projection( $unit, $booking ),
			'components' => $current['items'],
			'account_id' => $account['id'],
		);
	}

	/**
	 * Reviews a whole replacement while ignoring only its exact old capacity.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual consistent unit.
	 * @param int              $id Actual existing compound booking.
	 * @param int              $revision Exact displayed root revision.
	 * @param int              $definition_id Current original definition.
	 * @param int              $definition_revision Current definition revision.
	 * @param array            $choices Complete current component selections.
	 * @param TQH_Actor        $actor Actual owner or manager.
	 * @return array Current complete compiler review and replacement availability.
	 */
	public static function tqh_preview_reschedule( TQH_Unit_Of_Work $unit, int $id, int $revision, int $definition_id, int $definition_revision, array $choices, TQH_Actor $actor ): array {
		$context  = self::tqh_maps_context_in_unit( $unit, $id, $revision, $actor );
		$booking  = $context['booking'];
		$capacity = $context['capacity'];
		$review   = TQH_Compound_Visits::tqh_plan_in_unit( $unit, $definition_id, $definition_revision, $choices, $actor, $booking, $capacity );
		$compiled = $review['compiled'];
		$old      = $booking['data']['compound']['compiled'];
		TQH_Data::tqh_require( $compiled['definition_id'] === $old['definition_id'] && array_column( $compiled['components'], 'key' ) === array_column( $old['components'], 'key' ) && array_column( array_column( $compiled['components'], 'selection' ), 'service_id' ) === array_column( array_column( $old['components'], 'selection' ), 'service_id' ) && $compiled['customer_id'] === $booking['customer_id'] && $compiled['vehicle_id'] === $booking['vehicle_id'] && $compiled['pricing']['currency'] === $booking['currency'] );
		$review['availability'] = TQH_Availability_Planner::tqh_plan_compound( $unit, $compiled, gmdate( 'Y-m-d H:i:s' ), array( $capacity['id'] ) );
		return $review;
	}
	/**
	 * Replaces every component and the whole vehicle envelope atomically.
	 *
	 * Paid/refund facts and old capacity survive any failed replacement. The
	 * original component identities, root mode and currency cannot be dropped.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual existing command guard.
	 * @param array            $payload Exact booking/revision, full compiler inputs, review and reason.
	 * @param TQH_Actor        $actor Actual owner/manager.
	 * @return array Genuine updated whole visit projection.
	 */
	public static function tqh_reschedule( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'id', 'revision', 'definition_id', 'definition_revision', 'choices', 'items', 'review_digest', 'reason' ) );
		$booking = TQH_Bookings::tqh_access( $unit, 'booking', TQH_Visit_Values::tqh_int( $payload['id'] ), $actor );
		TQH_Data::tqh_require( $booking['revision'] === $payload['revision'] && 'scheduled' === $booking['status'] && is_array( $booking['data']['compound'] ?? null ) && is_array( $payload['choices'] ) && is_array( $payload['items'] ) && 0 === ( $booking['data']['package_redemption_id'] ?? 0 ) );
		$capacity = TQH_Booking_Lifecycle::tqh_capacity( $unit, $booking );
		TQH_Data::tqh_require( in_array( $capacity['status'], array( 'held', 'confirmed' ), true ) && ( 'held' !== $capacity['status'] || $capacity['data']['expires_at'] > gmdate( 'Y-m-d H:i:s' ) ) );
		if ( ! $actor->tqh_can( 'tqh_manage_bookings' ) ) {
			TQH_Data::tqh_require( time() < TQH_Resource_Promises::tqh_time( $booking['start_at'] ) - $booking['data']['policy']['reschedule_cutoff_seconds'] );
		}
		$review   = TQH_Compound_Visits::tqh_plan_in_unit( $unit, TQH_Visit_Values::tqh_int( $payload['definition_id'] ), TQH_Visit_Values::tqh_int( $payload['definition_revision'] ), $payload['choices'], $actor, $booking, $capacity );
		$compiled = $review['compiled'];
		$old      = $booking['data']['compound']['compiled'];
		TQH_Data::tqh_require( is_string( $payload['review_digest'] ) && hash_equals( $compiled['digest'], $payload['review_digest'] ) && $compiled['definition_id'] === $old['definition_id'] && array_column( $compiled['components'], 'key' ) === array_column( $old['components'], 'key' ) && array_column( array_column( $compiled['components'], 'selection' ), 'service_id' ) === array_column( array_column( $old['components'], 'selection' ), 'service_id' ) && $compiled['customer_id'] === $booking['customer_id'] && $compiled['vehicle_id'] === $booking['vehicle_id'] && $compiled['pricing']['currency'] === $booking['currency'] );
		$plan = TQH_Availability_Planner::tqh_plan_compound( $unit, $compiled, gmdate( 'Y-m-d H:i:s' ), array( $capacity['id'] ) );
		TQH_Data::tqh_require( 'available' === $plan['state'] );
		$current = self::tqh_validate( $unit, $compiled, $payload['items'], $actor, $booking['data']['policy'], $booking['id'], $booking, $capacity );
		TQH_Data::tqh_require( $booking['data']['mode'] === $current['evaluation']['service']['data']['mode'] );
		$quote                     = self::tqh_quote( $unit, $compiled, $actor, $booking );
		$data                      = $booking['data'];
		$data['rescheduling']      = true;
		$data['compound']          = array(
			'compiled' => $compiled,
			'items'    => $current['items'],
		);
		$data['quote_id']          = $quote['id'];
		$data['discount_binding']  = $quote['data']['discount_binding'];
		$data['staff_id']          = $compiled['components'][0]['selection']['staff_id'];
		$data['participant_count'] = $compiled['components'][0]['selection']['participant_count'];
		$data['service_revision']  = $current['evaluation']['service']['revision'];
		$data['custom_fields']     = $current['items'][0]['custom_fields'];
		$data['field_definitions'] = $current['items'][0]['field_definitions'];
		$data['symptoms']          = $current['items'][0]['symptoms'];
		$previous                  = $booking;
		$booking                   = $unit->tqh_save_record(
			'booking',
			array(
				'id'           => $booking['id'],
				'location_id'  => $compiled['location_id'],
				'staff_id'     => $data['staff_id'],
				'amount_minor' => $quote['amount_minor'],
				'start_at'     => $compiled['start_at'],
				'end_at'       => $compiled['end_at'],
				'data'         => $data,
			),
			$booking['revision']
		);
		$quote                     = self::tqh_consume( $unit, $quote, $booking, $actor );
		$account                   = $unit->tqh_get_record( 'financial_account', $data['financial_account_id'] );
		TQH_Data::tqh_require( null !== $account );
		$funds   = TQH_Finance::tqh_replace_quote_in_unit( $unit, $account['id'], $account['revision'], $quote['id'], $quote['revision'], $actor );
		$state   = 'approved' === $data['approval'] && 0 === $funds['balance']['prepayment_due_minor'] ? 'confirmed' : 'held';
		$expires = 'confirmed' === $state ? null : ( 'held' === $capacity['status'] ? $capacity['data']['expires_at'] : gmdate( 'Y-m-d H:i:s', time() + $data['policy']['hold_seconds'] ) );
		TQH_Reservations::tqh_reserve_compound_in_unit(
			$unit,
			$compiled,
			array(
				'type' => 'booking',
				'id'   => $booking['id'],
			),
			$actor,
			'booking.' . $booking['id'],
			$state,
			$expires,
			array(
				'id'       => $capacity['id'],
				'revision' => $capacity['revision'],
			)
		);
		unset( $data['rescheduling'] );
		$data['occupancy'] = $state;
		$booking           = $unit->tqh_save_record(
			'booking',
			array(
				'id'   => $booking['id'],
				'data' => $data,
			),
			$booking['revision']
		);
		TQH_Bookings::tqh_event(
			$unit,
			'booking',
			$booking,
			'rescheduled',
			$actor,
			array(
				'reason'            => TQH_Booking_Lifecycle::tqh_reason( $payload['reason'] ),
				'previous_revision' => $previous['revision'],
				'previous_quote_id' => $previous['data']['quote_id'],
				'previous_start_at' => $previous['start_at'],
				'previous_end_at'   => $previous['end_at'],
			)
		);
		return array(
			'visit'      => TQH_Bookings::tqh_projection( $unit, $booking ),
			'components' => $current['items'],
			'account_id' => $account['id'],
		);
	}
	/**
	 * Reads the current whole-visit replacement authority before provider work.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent read unit.
	 * @param int              $id Actual existing compound booking.
	 * @param int              $revision Exact current root revision.
	 * @param TQH_Actor        $actor Actual owner or manager.
	 * @return array Actual booking and its exact current reciprocal capacity.
	 */
	public static function tqh_maps_context_in_unit( TQH_Unit_Of_Work $unit, int $id, int $revision, TQH_Actor $actor ): array {
		$booking = TQH_Bookings::tqh_access( $unit, 'booking', $id, $actor );
		TQH_Data::tqh_require( $booking['revision'] === $revision && 'scheduled' === $booking['status'] && is_array( $booking['data']['compound'] ?? null ) && 0 === ( $booking['data']['package_redemption_id'] ?? 0 ) );
		$capacity = TQH_Booking_Lifecycle::tqh_capacity( $unit, $booking );
		TQH_Data::tqh_require( in_array( $capacity['status'], array( 'held', 'confirmed' ), true ) && ( 'held' !== $capacity['status'] || $capacity['data']['expires_at'] > gmdate( 'Y-m-d H:i:s' ) ) );
		if ( ! $actor->tqh_can( 'tqh_manage_bookings' ) ) {
			TQH_Data::tqh_require( time() < TQH_Resource_Promises::tqh_time( $booking['start_at'] ) - $booking['data']['policy']['reschedule_cutoff_seconds'] );
		}
		return array(
			'booking'  => $booking,
			'capacity' => $capacity,
		);
	}
}
