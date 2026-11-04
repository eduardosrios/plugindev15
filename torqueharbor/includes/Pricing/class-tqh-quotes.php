<?php
/**
 * Immutable server-priced quote issuance, revalidation and guarded consumption.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Binds current catalog, rule, agreement and availability revisions to an actor.
 *
 * @since 1.0.0
 */
final class TQH_Quotes {
	/**
	 * Registers the fixed issuance command; no public generic dispatcher exists.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Shared guarded command bus.
	 * @return void
	 */
	public static function tqh_register_commands( TQH_Command_Bus $bus ): void {
		$bus->tqh_register( 'quotes.create', array( __CLASS__, 'tqh_create' ), array( __CLASS__, 'tqh_authorize' ) );
	}

	/**
	 * Requires a real account or a server-established nonempty public fingerprint.
	 *
	 * Authorization runs outside the unit; current domain ownership is evaluated
	 * again within the unit. A shared zero user ID never establishes ownership.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed issuance request.
	 * @param TQH_Actor $actor Trusted actor, never built from client identity.
	 * @return true|WP_Error Whether issuance can enter its guarded handler.
	 */
	public static function tqh_authorize( array $payload, TQH_Actor $actor ): true|WP_Error {
		$context  = $actor->tqh_context();
		$identity = 0 < $actor->tqh_user_id() || ( 'public' === $actor->tqh_kind() && is_string( $context['fingerprint'] ?? null ) && '' !== $context['fingerprint'] );
		return $identity && 1 === count( $payload ) && is_array( $payload['selection'] ?? null ) ? true : new WP_Error( 'tqh_quote_identity', TQH_Guarded_Messages::tqh_get( 'Start a valid booking session before saving a quote.', 'torqueharbor' ), array( 'status' => 403 ) );
	}

	/**
	 * Evaluates one selection and all financial bindings in the supplied unit.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work  $unit Existing consistent unit.
	 * @param array             $selection Strict customer choices, without prices.
	 * @param TQH_Actor         $actor Trusted current actor.
	 * @param DateTimeImmutable $now Server UTC calculation instant.
	 * @return array Internal immutable snapshot and current evaluated records.
	 */
	public static function tqh_evaluate( TQH_Unit_Of_Work $unit, array $selection, TQH_Actor $actor, DateTimeImmutable $now ): array {
		return self::tqh_evaluate_selection( $unit, $selection, $actor, $now, array() );
	}

	/**
	 * Returns actual slot availability while a configured travel price is pending.
	 *
	 * This discovery result is never an issuable or consumable quote snapshot.
	 * Ordinary priced discovery retains the complete authoritative evaluation.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work  $unit Current consistent discovery unit.
	 * @param array             $selection Strict actual customer choices.
	 * @param TQH_Actor         $actor Actual selecting actor.
	 * @param DateTimeImmutable $now Captured current server instant.
	 * @return array Availability preview; pending financial projection is null.
	 */
	public static function tqh_discover_slot_in_unit( TQH_Unit_Of_Work $unit, array $selection, TQH_Actor $actor, DateTimeImmutable $now ): array {
		$evaluation = TQH_Catalog::tqh_evaluate_in_unit( $unit, $selection, $actor );
		if ( ! TQH_Quote_Maps::tqh_pending_in_unit( $unit, $evaluation ) ) {
			return self::tqh_evaluate( $unit, $selection, $actor, $now );
		}
		TQH_Data::tqh_require( in_array( $evaluation['service']['data']['mode'], array( 'appointment', 'session' ), true ) );
		$evaluation = TQH_Availability::tqh_assign_staff( $unit, $evaluation, $now );
		$rules      = TQH_Rule_Evaluation::tqh_read( $unit, $evaluation );
		$built      = TQH_Quote_Builder::tqh_build( $evaluation, $rules['rules'], $now );
		$evaluation = $built['evaluation'];
		return array(
			'snapshot'   => array(
				'selection'                  => $evaluation['selection'],
				'effective_duration_seconds' => $evaluation['duration_seconds'],
				'effective_end_at'           => $evaluation['end_at'],
				'availability'               => TQH_Quote_Availability::tqh_check( $unit, $evaluation, $actor ),
				'pricing'                    => null,
				'pricing_pending'            => 'mobile_travel',
			),
			'evaluation' => $evaluation,
		);
	}
	/**
	 * Evaluates one component of an authorized complete compound replacement.
	 *
	 * Context comes only from the actual producer, never customer quote fields.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work  $unit Actual existing unit.
	 * @param array             $selection Typed component choices.
	 * @param TQH_Actor         $actor Actual owner or authorized manager.
	 * @param DateTimeImmutable $now Captured evaluation instant.
	 * @param array             $booking Actual current compound root.
	 * @param array             $capacity Actual reciprocal live capacity.
	 * @param string            $component_key Original immutable component key.
	 * @return array Current authoritative component snapshot and evaluation.
	 */
	public static function tqh_evaluate_compound_component_in_unit( TQH_Unit_Of_Work $unit, array $selection, TQH_Actor $actor, DateTimeImmutable $now, array $booking, array $capacity, string $component_key ): array {
		$context = self::tqh_compound_context( $unit, $selection, $actor, $booking, $capacity, $component_key );
		return self::tqh_evaluate_selection( $unit, $selection, $actor, $now, $context );
	}

	/**
	 * Rechecks exact physical exclusion authority in the caller's current unit.
	 *
	 * No arbitrary allocation can be excluded by a public selection or context.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing current unit.
	 * @param array            $selection Actual component identity choices.
	 * @param TQH_Actor        $actor Trusted current requester.
	 * @param array            $booking Actual current compound root.
	 * @param array            $capacity Actual current reciprocal reservation.
	 * @param string           $component_key Original immutable component key.
	 * @return array Verified producer-only context.
	 */
	public static function tqh_compound_context( TQH_Unit_Of_Work $unit, array $selection, TQH_Actor $actor, array $booking, array $capacity, string $component_key ): array {
		TQH_Data::tqh_require( is_int( $booking['id'] ?? null ) && is_int( $capacity['id'] ?? null ) );
		$current = TQH_Bookings::tqh_access( $unit, 'booking', $booking['id'], $actor );
		TQH_Data::tqh_require( $booking === $current && $capacity === $unit->tqh_get_record( 'capacity_reservation', $capacity['id'] ) && 'scheduled' === $booking['status'] && is_array( $booking['data']['compound']['compiled'] ?? null ) && 0 === $capacity['archived'] && $booking['data']['capacity_reservation_id'] === $capacity['id'] && $capacity['parent_id'] === $booking['id'] && 'booking' === $capacity['data']['owner_type'] && $capacity['customer_id'] === $booking['customer_id'] && $capacity['vehicle_id'] === $booking['vehicle_id'] && in_array( $capacity['status'], array( 'held', 'confirmed' ), true ) );
		$now = gmdate( 'Y-m-d H:i:s' );
		TQH_Data::tqh_require( 'held' !== $capacity['status'] || $capacity['data']['expires_at'] > $now );
		TQH_Data::tqh_require( ( $selection['customer_id'] ?? null ) === $booking['customer_id'] && ( $selection['vehicle_id'] ?? null ) === $booking['vehicle_id'] && 0 === ( $selection['reschedule_booking_id'] ?? 0 ) && 0 === ( $selection['reschedule_rental_id'] ?? 0 ) );
		$matched = false;
		foreach ( $booking['data']['compound']['compiled']['components'] as $component ) {
			if ( $component_key === $component['key'] && ( $selection['service_id'] ?? null ) === $component['selection']['service_id'] ) {
				$matched = true;
				break;
			}
		}
		TQH_Data::tqh_require( $matched );
		if ( ! $actor->tqh_can( 'tqh_manage_bookings' ) && TQH_Resource_Promises::tqh_time( $now ) >= TQH_Resource_Promises::tqh_time( $booking['start_at'] ) - $booking['data']['policy']['reschedule_cutoff_seconds'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_booking_cutoff', TQH_Guarded_Messages::tqh_get( 'The customer rescheduling deadline has passed. Contact the service team.', 'torqueharbor' ), array( 'status' => 409 ) );
		}
		return array(
			'booking'       => $booking,
			'capacity'      => $capacity,
			'component_key' => $component_key,
		);
	}

	/**
	 * Reuses the ordinary catalog, price, assignment and availability compiler.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work  $unit Current unit.
	 * @param array             $selection Strict component or ordinary choices.
	 * @param TQH_Actor         $actor Trusted requester.
	 * @param DateTimeImmutable $now Captured evaluation instant.
	 * @param array             $compound_context Verified producer-only context.
	 * @return array Actual immutable snapshot and evaluated records.
	 */
	private static function tqh_evaluate_selection( TQH_Unit_Of_Work $unit, array $selection, TQH_Actor $actor, DateTimeImmutable $now, array $compound_context ): array {
		$evaluation = TQH_Catalog::tqh_evaluate_in_unit( $unit, $selection, $actor );
		if ( array() !== $compound_context ) {
			$evaluation['reschedule']                  = array_intersect_key(
				$compound_context,
				array(
					'booking'  => true,
					'capacity' => true,
				)
			);
			$evaluation['compound_reschedule_context'] = $compound_context;
		}
		if ( class_exists( 'TQH_Availability', false ) ) {
			$evaluation = TQH_Availability::tqh_assign_staff( $unit, $evaluation, $now );
		}
		$rules        = TQH_Rule_Evaluation::tqh_read( $unit, $evaluation );
		$evaluation   = TQH_Quote_Maps::tqh_apply_in_unit( $unit, $evaluation, $actor, $now );
		$built        = TQH_Quote_Builder::tqh_build( $evaluation, $rules['rules'], $now );
		$built        = TQH_Quote_Discounts::tqh_apply( $unit, $built, $actor, $now );
		$evaluation   = $built['evaluation'];
		$availability = TQH_Quote_Availability::tqh_check( $unit, $evaluation, $actor );
		$references   = array();
		foreach ( array( 'service', 'location', 'return_location', 'vehicle', 'customer', 'vehicle_category' ) as $key ) {
			if ( null !== $evaluation[ $key ] ) {
				self::tqh_reference( $references, $evaluation[ $key ] );
			}
		}
		foreach ( $evaluation['reschedule'] ?? array() as $bound ) {
			self::tqh_reference( $references, $bound );
		}
		if ( 0 < $evaluation['service']['parent_id'] ) {
			self::tqh_reference( $references, TQH_Catalog_Definitions::tqh_active( $unit, 'service_category', $evaluation['service']['parent_id'] ) );
		}
		if ( 0 < $evaluation['selection']['staff_id'] ) {
			self::tqh_reference( $references, TQH_Catalog_Definitions::tqh_active( $unit, 'resource', $evaluation['selection']['staff_id'] ) );
		}
		foreach ( $evaluation['extras'] as $extra ) {
			self::tqh_reference( $references, $extra['record'] );
		}
		foreach ( array_merge( $built['references'], $availability['references'] ) as $reference ) {
			$references[ $reference['type'] . ':' . $reference['id'] ] = $reference;
		}
		ksort( $references, SORT_STRING );
		$data     = $evaluation['service']['data'];
		$checkout = 'rental' === $data['mode']
			? ( class_exists( 'TQH_Rental_Policy', false ) ? TQH_Rental_Policy::tqh_checkout( $unit, $built['pricing'], $evaluation['reschedule']['rental'] ?? null, $built['discount_binding'] ) : null )
			: ( class_exists( 'TQH_Booking_Policy', false ) ? TQH_Booking_Policy::tqh_checkout( $unit, $built['pricing'], $evaluation['reschedule']['booking'] ?? null, $built['discount_binding'] ) : null );
		if ( null !== $checkout && ! in_array( $checkout['payment_mode'], $data['payment_methods'] ?? array( 'offline', 'online' ), true ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_service_payment_method', TQH_Guarded_Messages::tqh_get( 'The current checkout method is not available for this service. Contact the business to review the payment setup.', 'torqueharbor' ), array( 'status' => 409 ) );
		}
		$snapshot = array(
			'maps'                       => $evaluation['maps'] ?? array( 'state' => 'not_applicable' ),
			'selection'                  => $evaluation['selection'],
			'effective_duration_seconds' => $evaluation['duration_seconds'],
			'effective_end_at'           => $evaluation['end_at'],
			'pricing'                    => $built['pricing'],
			'checkout'                   => $checkout,
			'discount_binding'           => $built['discount_binding'],
			'coupon_code'                => $evaluation['selection']['coupon_code'],
			'agreement'                  => array(
				'text'     => $data['agreement'],
				'required' => $data['agreement_required'],
				'revision' => $evaluation['service']['revision'],
				'accepted' => $evaluation['selection']['agreement_accepted'],
			),
			'references'                 => array_values( $references ),
			'rules_digest'               => $rules['digest'],
			'availability'               => $availability,
		);
		return array(
			'snapshot'   => $snapshot,
			'evaluation' => $evaluation,
		);
	}

	/**
	 * Adds one current typed record to the immutable revision set.
	 *
	 * @since 1.0.0
	 * @param array $references Fixed typed reference map.
	 * @param array $record Existing current record.
	 * @return void
	 */
	private static function tqh_reference( array &$references, array $record ): void {
		$references[ $record['type'] . ':' . $record['id'] ] = array(
			'type'     => $record['type'],
			'id'       => $record['id'],
			'revision' => $record['revision'],
		);
	}

	/**
	 * Issues a quote once through the command bus's durable idempotent receipt.
	 *
	 * Retrying an already committed key returns the original expiry and snapshot.
	 * Financial/selection bindings never refresh silently on an issuance replay.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded write unit.
	 * @param array            $payload Exactly one typed selection object.
	 * @param TQH_Actor        $actor Trusted issuing actor.
	 * @return array Customer-safe issued quote, without actor or internal references.
	 * @throws TQH_Domain_Exception When issuance identity or values are invalid.
	 */
	public static function tqh_create( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		$context = $actor->tqh_context();
		if ( 1 !== count( $payload ) || ! is_array( $payload['selection'] ?? null ) || ( 0 === $actor->tqh_user_id() && ( 'public' !== $actor->tqh_kind() || ! is_string( $context['fingerprint'] ?? null ) || '' === $context['fingerprint'] ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_quote_identity', TQH_Guarded_Messages::tqh_get( 'Start a valid booking session before saving a quote.', 'torqueharbor' ) );
		}
		$now                       = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$result                    = self::tqh_evaluate( $unit, $payload['selection'], $actor, $now );
		$snapshot                  = $result['snapshot'];
		$snapshot['actor_digest']  = $actor->tqh_identity();
		$snapshot['calculated_at'] = $now->format( 'Y-m-d H:i:s' );
		$snapshot['expires_at']    = $now->modify( '+' . $result['evaluation']['service']['data']['quote_lifetime_seconds'] . ' seconds' )->format( 'Y-m-d H:i:s' );
		if ( isset( $snapshot['maps']['expires_at'] ) ) {
			$snapshot['expires_at'] = min( $snapshot['expires_at'], gmdate( 'Y-m-d H:i:s', $snapshot['maps']['expires_at'] ) );
		}
		$snapshot['binding_digest'] = self::tqh_digest( $result['snapshot'] );
		$selection                  = $snapshot['selection'];
		$record                     = $unit->tqh_save_record(
			'quote',
			array(
				'owner_id'     => $actor->tqh_user_id(),
				'customer_id'  => $selection['customer_id'],
				'vehicle_id'   => $selection['vehicle_id'],
				'location_id'  => $selection['location_id'],
				'parent_id'    => $selection['service_id'],
				'label'        => $result['evaluation']['service']['label'],
				'status'       => 'issued',
				'currency'     => $snapshot['pricing']['currency'],
				'amount_minor' => $snapshot['pricing']['known_charges']['gross_minor'],
				'start_at'     => '' === $selection['start_at'] ? null : $selection['start_at'],
				'end_at'       => $snapshot['effective_end_at'],
				'data'         => $snapshot,
			)
		);
		return self::tqh_projection( $record );
	}

	/**
	 * Hashes only deterministic immutable values, without core JSON callbacks.
	 *
	 * @since 1.0.0
	 * @param array $snapshot Deterministically ordered internal quote snapshot.
	 * @return string SHA-256 binding digest.
	 * @throws JsonException When an invalid internal value cannot be encoded.
	 */
	private static function tqh_digest( array $snapshot ): string {
		return hash( 'sha256', wp_json_encode( $snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * Rechecks identity, expiry, present definitions, prices and availability.
	 *
	 * Call from the final booking/rental/request command using its current guard.
	 * A cached available result never substitutes for this fresh evaluation.
	 * This method does not allocate, consume or modify the quote.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Final command's existing guarded unit.
	 * @param int              $id Issued quote ID.
	 * @param int              $revision Expected quote revision.
	 * @param TQH_Actor        $actor Actual consuming actor.
	 * @return array Current internal quote, snapshot and evaluated records.
	 * @throws TQH_Domain_Exception When any binding changed or a prerequisite is absent.
	 */
	public static function tqh_assert_current( TQH_Unit_Of_Work $unit, int $id, int $revision, TQH_Actor $actor ): array {
		$quote = $unit->tqh_get_record( 'quote', $id );
		if ( null === $quote || 'issued' !== $quote['status'] || 0 !== $quote['archived'] || $revision !== $quote['revision'] || ! hash_equals( $quote['data']['actor_digest'] ?? '', $actor->tqh_identity() ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_quote_unavailable', TQH_Guarded_Messages::tqh_get( 'This quote is unavailable. Request a current quote.', 'torqueharbor' ), array( 'status' => 409 ) );
		}
		$now = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		if ( $now >= TQH_Catalog_Selection::tqh_instant( $quote['data']['expires_at'] ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_quote_expired', TQH_Guarded_Messages::tqh_get( 'This quote expired. Review a current quote before booking.', 'torqueharbor' ), array( 'status' => 409 ) );
		}
		$current = self::tqh_evaluate( $unit, $quote['data']['selection'], $actor, $now );
		if ( ! hash_equals( $quote['data']['binding_digest'], self::tqh_digest( $current['snapshot'] ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_quote_changed', TQH_Guarded_Messages::tqh_get( 'Prices, terms or availability changed. Review a current quote before booking.', 'torqueharbor' ), array( 'status' => 409 ) );
		}
		$selection = $current['snapshot']['selection'];
		$mode      = $current['evaluation']['service']['data']['mode'];
		if ( 0 === $selection['vehicle_id'] || 0 === $selection['customer_id'] || ( $current['snapshot']['agreement']['required'] && ! $selection['agreement_accepted'] ) || ( 'request' !== $mode && 'available' !== $current['snapshot']['availability']['state'] ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_quote_incomplete', TQH_Guarded_Messages::tqh_get( 'Choose the customer and vehicle, accept the required agreement and verify availability before booking.', 'torqueharbor' ) );
		}
		$current['quote'] = $quote;
		return $current;
	}

	/**
	 * Consumes an issued quote against one actual newly persisted domain target.
	 *
	 * The producer persists its target, consumes the quote, then rechecks and
	 * allocates capacity under this same guard. Checking after inserting its own
	 * allocations would incorrectly count them as another booking. Any later
	 * allocation failure rolls both target and quote consumption back.
	 * Only consumption metadata/status changes; the financial snapshot is retained.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Producer's guarded unit.
	 * @param int              $id Quote identifier.
	 * @param int              $revision Expected issued quote revision.
	 * @param TQH_Actor        $actor Trusted current actor.
	 * @param string           $target_type Server-fixed booking, rental or assessment_request.
	 * @param int              $target_id Actual existing target identifier.
	 * @param int              $target_revision Expected current target revision.
	 * @return array Saved consumed quote with unchanged financial/selection snapshot.
	 * @throws TQH_Domain_Exception When the target does not match the bound selection.
	 */
	public static function tqh_consume( TQH_Unit_Of_Work $unit, int $id, int $revision, TQH_Actor $actor, string $target_type, int $target_id, int $target_revision ): array {
		return self::tqh_consume_checked_in_unit( $unit, self::tqh_assert_current( $unit, $id, $revision, $actor ), $actor, $target_type, $target_id, $target_revision );
	}

	/**
	 * Consumes a quote already fully checked in this same producer guard.
	 *
	 * Rescheduling changes its target's revision before consumption. Rebuilding
	 * the quote after that change would reject its own original target binding.
	 * The caller supplies the original same-unit assertion; exact stored quote,
	 * actor, expiry, digest and newly saved target are still verified here.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing producer guard.
	 * @param array            $current Original successful same-unit assertion.
	 * @param TQH_Actor        $actor Actual consuming actor.
	 * @param string           $target_type Fixed actual producer type.
	 * @param int              $target_id Actual saved target.
	 * @param int              $target_revision Exact current target revision.
	 * @return array Consumed quote retaining its immutable pricing snapshot.
	 */
	public static function tqh_consume_checked_in_unit( TQH_Unit_Of_Work $unit, array $current, TQH_Actor $actor, string $target_type, int $target_id, int $target_revision ): array {
		$verified = $current['quote'];
		$id       = $verified['id'];
		$revision = $verified['revision'];
		$actual   = $unit->tqh_get_record( 'quote', $id );
		TQH_Data::tqh_require( $actual === $verified && 'issued' === $actual['status'] && 0 === $actual['archived'] && hash_equals( $actual['data']['actor_digest'], $actor->tqh_identity() ) && $actual['data']['expires_at'] > gmdate( 'Y-m-d H:i:s' ) && hash_equals( $actual['data']['binding_digest'], self::tqh_digest( $current['snapshot'] ) ) );
		$mode      = $current['evaluation']['service']['data']['mode'];
		$expected  = 'request' === $mode ? 'assessment_request' : ( 'rental' === $mode ? 'rental' : 'booking' );
		$target    = $expected === $target_type ? $unit->tqh_get_record( $target_type, $target_id ) : null;
		$selection = $current['snapshot']['selection'];
		$start     = '' === $selection['start_at'] ? null : $selection['start_at'];
		if ( null === $target || $target_revision !== $target['revision'] || 0 !== $target['archived'] || $target['customer_id'] !== $selection['customer_id'] || $target['vehicle_id'] !== $selection['vehicle_id'] || $target['location_id'] !== $selection['location_id'] || $target['currency'] !== $current['snapshot']['pricing']['currency'] || $target['amount_minor'] !== $current['snapshot']['pricing']['known_charges']['gross_minor'] || $target['start_at'] !== $start || $target['end_at'] !== $current['snapshot']['effective_end_at'] || ( $target['data']['quote_id'] ?? null ) !== $id || ( $target['data']['service_id'] ?? null ) !== $selection['service_id'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_quote_target', TQH_Guarded_Messages::tqh_get( 'The booking record does not match this quote.', 'torqueharbor' ) );
		}
		$quote               = $current['quote'];
		$data                = $quote['data'];
		$data['consumption'] = array(
			'type'     => $target_type,
			'id'       => $target_id,
			'revision' => $target_revision,
		);
		$consumed            = $unit->tqh_save_record(
			'quote',
			array(
				'id'     => $id,
				'status' => 'consumed',
				'data'   => $data,
			),
			$revision
		);
		if ( class_exists( 'TQH_Discounts', false ) ) {
			TQH_Discounts::tqh_consume_in_unit( $unit, $current['snapshot']['discount_binding'], $target, $actor );
		}
		return $consumed;
	}

	/**
	 * Returns only customer-safe issued quote data.
	 *
	 * @since 1.0.0
	 * @param array $quote Authorized issued quote record.
	 * @return array Safe quote DTO without actor digest or internal revision sets.
	 */
	public static function tqh_projection( array $quote ): array {
		$data = $quote['data'];
		return array(
			'id'               => $quote['id'],
			'revision'         => $quote['revision'],
			'status'           => $quote['status'],
			'expires_at'       => $data['expires_at'],
			'selection'        => $data['selection'],
			'duration_seconds' => $data['effective_duration_seconds'],
			'end_at'           => $data['effective_end_at'],
			'pricing'          => $data['pricing'],
			'checkout'         => $data['checkout'] ?? null,
			'discount_binding' => $data['discount_binding'],
			'coupon_code'      => $data['coupon_code'],
			'agreement'        => $data['agreement'],
			'availability'     => array(
				'state'  => $data['availability']['state'],
				'reason' => $data['availability']['reason'],
			),
		);
	}
	/**
	 * Derives trusted timing and staff without issuing a priced quote.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work  $unit Current consistent unit.
	 * @param array             $selection Actual typed component choices.
	 * @param TQH_Actor         $actor Actual owner or manager.
	 * @param DateTimeImmutable $now Current server instant.
	 * @param array|null        $booking Actual whole-reschedule root, otherwise null.
	 * @param array|null        $capacity Exact reciprocal capacity, otherwise null.
	 * @param string            $component_key Original component identity when replacing.
	 * @return array Actual rule-adjusted evaluation, without an issuable snapshot.
	 */
	public static function tqh_maps_seed_in_unit( TQH_Unit_Of_Work $unit, array $selection, TQH_Actor $actor, DateTimeImmutable $now, ?array $booking = null, ?array $capacity = null, string $component_key = '' ): array {
		TQH_Data::tqh_require( ( null === $booking ) === ( null === $capacity ) );
		$context    = null === $booking ? array() : self::tqh_compound_context( $unit, $selection, $actor, $booking, $capacity, $component_key );
		$evaluation = TQH_Catalog::tqh_evaluate_in_unit( $unit, $selection, $actor );
		if ( array() !== $context ) {
			$evaluation['reschedule']                  = array_intersect_key(
				$context,
				array(
					'booking'  => true,
					'capacity' => true,
				)
			);
			$evaluation['compound_reschedule_context'] = $context;
		}
		$evaluation = TQH_Availability::tqh_assign_staff( $unit, $evaluation, $now );
		$rules      = TQH_Rule_Evaluation::tqh_read( $unit, $evaluation );
		$choice     = $evaluation['selection'];
		$data       = $evaluation['service']['data'];
		$instant    = '' !== $choice['start_at'] ? TQH_Catalog_Selection::tqh_instant( $choice['start_at'] ) : ( '' !== $choice['preferred_at'] ? TQH_Catalog_Selection::tqh_instant( $choice['preferred_at'] ) : $now );
		$effects    = TQH_Rule_Evaluation::tqh_effects( $rules['rules'], $evaluation, $instant, $now );
		$override   = $effects['override'];
		if ( null !== $override && 0 < $override['data']['duration_seconds'] ) {
			if ( in_array( $data['mode'], array( 'rental', 'request' ), true ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_quote_duration_rule', TQH_Guarded_Messages::tqh_get( 'A rental or diagnostic rule cannot replace the selected interval.', 'torqueharbor' ) );
			}
			$evaluation['duration_seconds'] = TQH_Money::tqh_add( $override['data']['duration_seconds'], $evaluation['extra_duration_seconds'], 31536000 );
		}
		$evaluation['end_at'] = 'request' === $data['mode'] ? null : $instant->modify( '+' . $evaluation['duration_seconds'] . ' seconds' )->format( 'Y-m-d H:i:s' );
		return $evaluation;
	}
}
