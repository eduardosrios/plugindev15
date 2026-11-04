<?php
/**
 * Guarded waitlist limits and expiring current-owner capacity offers.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Makes an offer a review invitation, never an unallocated capacity promise.
 *
 * @since 1.0.0
 */
final class TQH_Waitlist {
	/**
	 * Registers actual policy, join, cancellation, offer and acceptance handlers.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Shared dispatcher.
	 * @return void
	 */
	public static function tqh_register( TQH_Command_Bus $bus ): void {
		$manager = static fn( array $payload, TQH_Actor $actor ): bool => $actor->tqh_can( 'tqh_manage_bookings' );
		$bus->tqh_register( 'waitlist.policy.save', array( __CLASS__, 'tqh_save_policy' ), $manager );
		$bus->tqh_register( 'waitlist.offer', array( __CLASS__, 'tqh_offer' ), $manager );
		foreach ( array(
			'join'   => 'tqh_join',
			'cancel' => 'tqh_cancel',
			'accept' => 'tqh_accept',
		) as $command => $method ) {
			$bus->tqh_register( 'waitlist.' . $command, array( __CLASS__, $method ), array( 'TQH_Visit_Values', 'tqh_authorize' ) );
		}
		$bus->tqh_register( 'waitlist.expire', array( __CLASS__, 'tqh_expire' ), static fn( array $payload, TQH_Actor $actor ): bool => array() === $payload && ( $actor->tqh_can( 'tqh_manage_bookings' ) || ( 'system' === $actor->tqh_kind() && 'waitlist.expire' === ( $actor->tqh_context()['purpose'] ?? '' ) ) ) );
		if ( method_exists( 'TQH_Bookings', 'tqh_register_state_consumer' ) ) {
			TQH_Bookings::tqh_register_state_consumer( array( __CLASS__, 'tqh_booking_changed_in_unit' ) );
		}
	}

	/**
	 * Saves a service-specific limit independent of physical service capacity.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guard.
	 * @param array            $payload Actual service/revision and policy values.
	 * @param TQH_Actor        $actor Actual booking manager.
	 * @return array Saved current policy.
	 */
	public static function tqh_save_policy( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'service_id', 'service_revision', 'revision', 'enabled', 'limit', 'offer_seconds' ) );
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_bookings' ) && is_bool( $payload['enabled'] ) );
		$service = TQH_Visit_Values::tqh_active( $unit, 'service', TQH_Visit_Values::tqh_int( $payload['service_id'] ) );
		TQH_Data::tqh_require( TQH_Visit_Values::tqh_int( $payload['service_revision'] ) === $service['revision'] && in_array( $service['data']['mode'], array( 'appointment', 'session' ), true ) );
		$rows = $unit->tqh_find_records(
			'waitlist_policy',
			array(
				'parent_id' => $service['id'],
				'archived'  => 0,
			),
			2
		);
		TQH_Data::tqh_require( 2 > count( $rows ) && TQH_Visit_Values::tqh_int( $payload['revision'], 0 ) === ( $rows[0]['revision'] ?? 0 ) );
		$values = array(
			'parent_id' => $service['id'],
			'label'     => $service['label'],
			'status'    => $payload['enabled'] ? 'active' : 'inactive',
			'quantity'  => TQH_Visit_Values::tqh_int( $payload['limit'], 1, 10000 ),
			'data'      => array( 'offer_seconds' => TQH_Visit_Values::tqh_int( $payload['offer_seconds'], 60, 1800 ) ),
		);
		if ( array() !== $rows ) {
			$values['id'] = $rows[0]['id'];
		}
		return $unit->tqh_save_record( 'waitlist_policy', $values, $rows[0]['revision'] ?? null );
	}

	/**
	 * Reads exactly one enabled actual service waitlist policy.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing unit.
	 * @param int              $service_id Actual service.
	 * @return array Current enabled policy.
	 */
	private static function tqh_policy( TQH_Unit_Of_Work $unit, int $service_id ): array {
		$rows = $unit->tqh_find_records(
			'waitlist_policy',
			array(
				'parent_id' => $service_id,
				'archived'  => 0,
			),
			2
		);
		TQH_Data::tqh_require( 1 === count( $rows ) && 'active' === $rows[0]['status'] );
		return $rows[0];
	}

	/**
	 * Joins one current service/window without reserving fictitious inventory.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guard.
	 * @param array            $payload Exact selection and desired start window.
	 * @param TQH_Actor        $actor Actual owner or manager.
	 * @return array New current waitlist entry.
	 */
	public static function tqh_join( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'selection', 'window_start', 'window_end' ) );
		TQH_Data::tqh_require( is_array( $payload['selection'] ) );
		TQH_Data::tqh_date( $payload['window_start'] );
		TQH_Data::tqh_date( $payload['window_end'] );
		TQH_Data::tqh_require( $payload['window_start'] < $payload['window_end'] && $payload['window_end'] > gmdate( 'Y-m-d H:i:s' ) && 31536000 >= TQH_Resource_Promises::tqh_time( $payload['window_end'] ) - TQH_Resource_Promises::tqh_time( $payload['window_start'] ) );
		$current   = TQH_Catalog::tqh_evaluate_in_unit( $unit, $payload['selection'], $actor );
		$selection = $current['selection'];
		TQH_Data::tqh_require( in_array( $current['service']['data']['mode'], array( 'appointment', 'session' ), true ) && 0 < $selection['vehicle_id'] && $selection['start_at'] >= $payload['window_start'] && $selection['start_at'] < $payload['window_end'] );
		$customer = TQH_Visit_Values::tqh_customer( $unit, $selection['customer_id'], $actor );
		$policy   = self::tqh_policy( $unit, $selection['service_id'] );
		$count    = 0;
		$offset   = 0;
		do {
			$page = $unit->tqh_find_records(
				'waitlist_entry',
				array(
					'parent_id' => $selection['service_id'],
					'archived'  => 0,
					'status'    => array( 'waiting', 'offered' ),
				),
				500,
				$offset
			);
			foreach ( $page as $entry ) {
				if ( $entry['end_at'] <= gmdate( 'Y-m-d H:i:s' ) ) {
					continue;
				}
				TQH_Data::tqh_require( $entry['customer_id'] !== $customer['id'] || $entry['vehicle_id'] !== $selection['vehicle_id'] || $entry['location_id'] !== $selection['location_id'] || $entry['start_at'] !== $payload['window_start'] || $entry['end_at'] !== $payload['window_end'] );
				++$count;
			}
			$offset += 500;
			$more    = 500 === count( $page );
		} while ( $more );
		TQH_Data::tqh_require( $count < $policy['quantity'] );
		$entry = $unit->tqh_save_record(
			'waitlist_entry',
			array(
				'parent_id'   => $selection['service_id'],
				'customer_id' => $customer['id'],
				'owner_id'    => $customer['owner_id'],
				'vehicle_id'  => $selection['vehicle_id'],
				'location_id' => $selection['location_id'],
				'staff_id'    => $selection['staff_id'],
				'label'       => $current['service']['label'],
				'status'      => 'waiting',
				'start_at'    => $payload['window_start'],
				'end_at'      => $payload['window_end'],
				'data'        => array(
					'selection'  => $selection,
					'policy_id'  => $policy['id'],
					'offer_id'   => 0,
					'booking_id' => 0,
				),
			)
		);
		TQH_Visit_Values::tqh_event( $unit, $entry, 'waitlist.joined', $actor );
		return $entry;
	}

	/**
	 * Cancels one current entry and its actual pending offer.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guard.
	 * @param array            $payload Exact entry id/revision.
	 * @param TQH_Actor        $actor Actual owner or manager.
	 * @return array Canceled entry.
	 */
	public static function tqh_cancel( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'id', 'revision' ) );
		$entry = TQH_Visit_Values::tqh_owned( $unit, 'waitlist_entry', TQH_Visit_Values::tqh_int( $payload['id'] ), $actor, TQH_Visit_Values::tqh_int( $payload['revision'] ) );
		TQH_Data::tqh_require( in_array( $entry['status'], array( 'waiting', 'offered' ), true ) );
		if ( 0 < $entry['data']['offer_id'] ) {
			$offer = $unit->tqh_get_record( 'waitlist_offer', $entry['data']['offer_id'] );
			TQH_Data::tqh_require( null !== $offer && $offer['parent_id'] === $entry['id'] );
			if ( 'offered' === $offer['status'] ) {
				$unit->tqh_save_record(
					'waitlist_offer',
					array(
						'id'     => $offer['id'],
						'status' => 'declined',
					),
					$offer['revision']
				);
			}
		}
		$entry = $unit->tqh_save_record(
			'waitlist_entry',
			array(
				'id'     => $entry['id'],
				'status' => 'canceled',
			),
			$entry['revision']
		);
		TQH_Visit_Values::tqh_event( $unit, $entry, 'waitlist.canceled', $actor );
		return $entry;
	}

	/**
	 * Offers a current actual vacancy with exact server pricing and short expiry.
	 *
	 * A manager cannot issue a customer-actor quote. Acceptance creates its own
	 * real quote under the actual owner after revalidating this exact snapshot.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guard.
	 * @param array            $payload Exact entry id/revision and current UTC start choice.
	 * @param TQH_Actor        $actor Actual manager.
	 * @return array Exact offer and updated entry.
	 */
	public static function tqh_offer( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'id', 'revision', 'start_at' ), array( 'maps_proof' ) );
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_bookings' ) );
		$entry = TQH_Visit_Values::tqh_owned( $unit, 'waitlist_entry', TQH_Visit_Values::tqh_int( $payload['id'] ), $actor, TQH_Visit_Values::tqh_int( $payload['revision'] ) );
		TQH_Data::tqh_date( $payload['start_at'] );
		TQH_Data::tqh_require( 'waiting' === $entry['status'] && $payload['start_at'] >= $entry['start_at'] && $payload['start_at'] < $entry['end_at'] );
		$policy                = self::tqh_policy( $unit, $entry['parent_id'] );
		$selection             = $entry['data']['selection'];
		$selection['start_at'] = $payload['start_at'];
		TQH_Data::tqh_require( is_string( $payload['maps_proof'] ?? '' ) && 8192 >= strlen( $payload['maps_proof'] ?? '' ) );
		$selection['maps_proof'] = $payload['maps_proof'] ?? ( $selection['maps_proof'] ?? '' );
		$current                 = TQH_Pricing::tqh_quote_in_unit( $unit, $selection, $actor, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) );
		TQH_Data::tqh_require( 'available' === $current['snapshot']['availability']['state'] );
		$snapshot = self::tqh_offer_snapshot( $current['snapshot'], $current['evaluation']['customer'] );
		$expires  = gmdate( 'Y-m-d H:i:s', min( time() + $policy['data']['offer_seconds'], TQH_Resource_Promises::tqh_time( $payload['start_at'] ) ) );
		TQH_Data::tqh_require( $expires > gmdate( 'Y-m-d H:i:s' ) );
		$offer            = $unit->tqh_save_record(
			'waitlist_offer',
			array(
				'parent_id'    => $entry['id'],
				'customer_id'  => $entry['customer_id'],
				'owner_id'     => $entry['owner_id'],
				'vehicle_id'   => $entry['vehicle_id'],
				'location_id'  => $entry['location_id'],
				'label'        => $entry['label'],
				'status'       => 'offered',
				'currency'     => $snapshot['pricing']['currency'],
				'amount_minor' => $snapshot['pricing']['known_charges']['gross_minor'],
				'start_at'     => gmdate( 'Y-m-d H:i:s' ),
				'end_at'       => $expires,
				'data'         => array(
					'snapshot'   => $snapshot,
					'digest'     => TQH_Visit_Values::tqh_digest( $snapshot ),
					'booking_id' => 0,
				),
			)
		);
		$data             = $entry['data'];
		$data['offer_id'] = $offer['id'];
		$entry            = $unit->tqh_save_record(
			'waitlist_entry',
			array(
				'id'     => $entry['id'],
				'status' => 'offered',
				'data'   => $data,
			),
			$entry['revision']
		);
		$unit->tqh_enqueue(
			'waitlist.offer',
			array(
				'offer_id'       => $offer['id'],
				'offer_revision' => $offer['revision'],
			),
			'waitlist.offer:' . $offer['id'] . ':' . $offer['revision']
		);
		TQH_Visit_Values::tqh_event( $unit, $offer, 'waitlist.offered', $actor );
		return array(
			'entry' => $entry,
			'offer' => $offer,
		);
	}

	/**
	 * Retains immutable meaningful quote facts, excluding volatile availability.
	 *
	 * @since 1.0.0
	 * @param array $snapshot Actual shared quote snapshot.
	 * @param array $customer Current actual contact and owner identity.
	 * @return array Stable review facts and revision bindings.
	 */
	private static function tqh_offer_snapshot( array $snapshot, array $customer ): array {
		unset( $snapshot['availability'], $snapshot['selection']['maps_proof'], $snapshot['maps']['expires_at'] );
		$snapshot['selection']['agreement_accepted'] = false;
		$snapshot['selection']['agreement_revision'] = $snapshot['agreement']['revision'];
		$snapshot['agreement']['accepted']           = false;
		$snapshot['references']                      = array_values( array_filter( $snapshot['references'], static fn( array $reference ): bool => 'customer' !== $reference['type'] ) );
		$snapshot['customer_contact_digest']         = TQH_Visit_Values::tqh_digest(
			array(
				'owner_id' => $customer['owner_id'],
				'name'     => $customer['data']['name'],
				'email'    => $customer['data']['email'],
				'phone'    => $customer['data']['phone'] ?? '',
			)
		);
		return $snapshot;
	}

	/**
	 * Claims a still-current offer by creating the actual owner's booking once.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guard.
	 * @param array            $payload Exact offer/revision/review/agreement/intake.
	 * @param TQH_Actor        $actor Actual owner or authorized manager.
	 * @return array Accepted offer and real booking projection.
	 */
	public static function tqh_accept( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'id', 'revision', 'review_digest', 'agreement_revision', 'accepted', 'booking_answers', 'symptoms' ), array( 'maps_proof' ) );
		$offer = TQH_Visit_Values::tqh_owned( $unit, 'waitlist_offer', TQH_Visit_Values::tqh_int( $payload['id'] ), $actor, TQH_Visit_Values::tqh_int( $payload['revision'] ) );
		$entry = TQH_Visit_Values::tqh_owned( $unit, 'waitlist_entry', $offer['parent_id'], $actor );
		TQH_Data::tqh_require( 'offered' === $offer['status'] && $offer['end_at'] > gmdate( 'Y-m-d H:i:s' ) && 'offered' === $entry['status'] && $entry['data']['offer_id'] === $offer['id'] && true === $payload['accepted'] && is_array( $payload['booking_answers'] ) && is_string( $payload['review_digest'] ) && hash_equals( $offer['data']['digest'], $payload['review_digest'] ) );
		self::tqh_policy( $unit, $entry['parent_id'] );
		$snapshot = $offer['data']['snapshot'];
		TQH_Data::tqh_require( $payload['agreement_revision'] === $snapshot['agreement']['revision'] );
		$selection                       = $snapshot['selection'];
		$selection['agreement_accepted'] = true;
		$selection['agreement_revision'] = $payload['agreement_revision'];
		TQH_Data::tqh_require( is_string( $payload['maps_proof'] ?? '' ) && 8192 >= strlen( $payload['maps_proof'] ?? '' ) );
		$selection['maps_proof'] = $payload['maps_proof'] ?? ( $selection['maps_proof'] ?? '' );
		$current                 = TQH_Pricing::tqh_quote_in_unit( $unit, $selection, $actor, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) );
		TQH_Data::tqh_require( 'available' === $current['snapshot']['availability']['state'] && hash_equals( $offer['data']['digest'], TQH_Visit_Values::tqh_digest( self::tqh_offer_snapshot( $current['snapshot'], $current['evaluation']['customer'] ) ) ) );
		$quote              = TQH_Quotes::tqh_create( $unit, array( 'selection' => $selection ), $actor );
		$booking            = TQH_Bookings::tqh_create_in_unit(
			$unit,
			array(
				'quote_id'        => $quote['id'],
				'quote_revision'  => $quote['revision'],
				'booking_answers' => $payload['booking_answers'],
				'symptoms'        => $payload['symptoms'],
			),
			$actor
		);
		$data               = $offer['data'];
		$data['booking_id'] = $booking['id'];
		$offer              = $unit->tqh_save_record(
			'waitlist_offer',
			array(
				'id'     => $offer['id'],
				'status' => 'accepted',
				'data'   => $data,
			),
			$offer['revision']
		);
		$data               = $entry['data'];
		$data['booking_id'] = $booking['id'];
		$entry              = $unit->tqh_save_record(
			'waitlist_entry',
			array(
				'id'     => $entry['id'],
				'status' => 'accepted',
				'data'   => $data,
			),
			$entry['revision']
		);
		TQH_Visit_Values::tqh_event( $unit, $offer, 'waitlist.accepted', $actor );
		return array(
			'entry'   => $entry,
			'offer'   => $offer,
			'booking' => TQH_Bookings::tqh_projection( $unit, $booking ),
		);
	}

	/**
	 * Expires a bounded due-offer page; late cron cannot make an expired claim valid.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guard.
	 * @param array            $payload Empty fixed input.
	 * @param TQH_Actor        $actor Actual manager or designated system actor.
	 * @return array Changed count and truthful continuation.
	 */
	public static function tqh_expire( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Data::tqh_require( array() === $payload && ( $actor->tqh_can( 'tqh_manage_bookings' ) || ( 'system' === $actor->tqh_kind() && 'waitlist.expire' === ( $actor->tqh_context()['purpose'] ?? '' ) ) ) );
		$rows    = $unit->tqh_find_records(
			'waitlist_offer',
			array(
				'status'   => 'offered',
				'order_by' => 'end_at',
				'order'    => 'ASC',
			),
			100
		);
		$changed = 0;
		foreach ( $rows as $offer ) {
			if ( $offer['end_at'] > gmdate( 'Y-m-d H:i:s' ) ) {
				break;
			}
			++$changed;
			$unit->tqh_save_record(
				'waitlist_offer',
				array(
					'id'     => $offer['id'],
					'status' => 'expired',
				),
				$offer['revision']
			);
			$entry = $unit->tqh_get_record( 'waitlist_entry', $offer['parent_id'] );
			if ( null !== $entry && 'offered' === $entry['status'] && $entry['data']['offer_id'] === $offer['id'] ) {
				$unit->tqh_save_record(
					'waitlist_entry',
					array(
						'id'     => $entry['id'],
						'status' => $entry['end_at'] > gmdate( 'Y-m-d H:i:s' ) ? 'waiting' : 'expired',
					),
					$entry['revision']
				);
			}
		}
		return array(
			'expired'  => $changed,
			'has_more' => 100 === $changed,
		);
	}

	/**
	 * Re-resolves the exact current offer before any transport is attempted.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Consistent read-only notification unit.
	 * @param array            $payload ID-only committed intent.
	 * @return array Ready actual-owner message or explicit suppression.
	 */
	public static function tqh_resolve_offer( TQH_Unit_Of_Work $unit, array $payload ): array {
		$offer = isset( $payload['offer_id'] ) && is_int( $payload['offer_id'] ) ? $unit->tqh_get_record( 'waitlist_offer', $payload['offer_id'] ) : null;
		if ( null === $offer || ( $payload['offer_revision'] ?? 0 ) !== $offer['revision'] || 'offered' !== $offer['status'] || 0 !== $offer['archived'] || $offer['end_at'] <= gmdate( 'Y-m-d H:i:s' ) ) {
			return array(
				'outcome' => 'suppressed',
				'reason'  => 'offer_obsolete',
			);
		}
		$entry    = $unit->tqh_get_record( 'waitlist_entry', $offer['parent_id'] );
		$customer = $unit->tqh_get_record( 'customer', $offer['customer_id'] );
		$vehicle  = $unit->tqh_get_record( 'vehicle', $offer['vehicle_id'] );

		$service  = null === $entry ? null : $unit->tqh_get_record( 'service', $entry['parent_id'] );
		$policies = null === $entry ? array() : $unit->tqh_find_records(
			'waitlist_policy',
			array(
				'parent_id' => $entry['parent_id'],
				'archived'  => 0,
			),
			2
		);
		if ( null === $entry || 'offered' !== $entry['status'] || 0 !== $entry['archived'] || $entry['data']['offer_id'] !== $offer['id'] || $entry['customer_id'] !== $offer['customer_id'] || $entry['vehicle_id'] !== $offer['vehicle_id'] || null === $customer || 'active' !== $customer['status'] || 0 !== $customer['archived'] || ! is_string( $customer['data']['email'] ?? null ) || ! TQH_Guarded_Text::tqh_email( $customer['data']['email'] ) || null === $vehicle || 'active' !== $vehicle['status'] || 0 !== $vehicle['archived'] || $vehicle['customer_id'] !== $customer['id'] || null === $service || 'active' !== $service['status'] || 0 !== $service['archived'] || 1 !== count( $policies ) || 'active' !== $policies[0]['status'] || $policies[0]['id'] !== $entry['data']['policy_id'] || ! hash_equals( $offer['data']['snapshot']['customer_contact_digest'], self::tqh_offer_snapshot( $offer['data']['snapshot'], $customer )['customer_contact_digest'] ) ) {
			return array(
				'outcome' => 'suppressed',
				'reason'  => 'offer_owner_unavailable',
			);
		}
		return array(
			'outcome'         => 'ready',
			'current_version' => $offer['id'] . ':' . $offer['revision'],
			'message'         => array(
				'to'      => $customer['data']['email'],
				'subject' => TQH_Guarded_Messages::tqh_get( 'A service visit is available to review', 'torqueharbor' ),
				/* translators: 1: Offer identifier, 2: Service label, 3: Offer expiry in UTC. */
				'text'    => sprintf( TQH_Guarded_Messages::tqh_get( 'Review waitlist offer %1$d for %2$s in your account before %3$s UTC. Availability is checked again when you accept; this invitation does not reserve a place.', 'torqueharbor' ), $offer['id'], $offer['label'], $offer['end_at'] ),
			),
		);
	}

	/**
	 * Enqueues bounded ID-only vacancy notices after a real capacity release.
	 *
	 * Notices invite a fresh review. They do not promise capacity or issue an
	 * owner quote under another actor. Every actual offer remains separately
	 * guarded and expires independently.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing booking mutation guard.
	 * @param array            $booking Current released booking.
	 * @param string           $event Actual state transition.
	 * @param TQH_Actor        $actor Original audit actor.
	 * @return void
	 */
	public static function tqh_booking_changed_in_unit( TQH_Unit_Of_Work $unit, array $booking, string $event, TQH_Actor $actor ): void {
		if ( ! in_array( $event, array( 'canceled', 'rejected', 'expired' ), true ) ) {
			return;
		}
		TQH_Data::tqh_require( $booking === $unit->tqh_get_record( 'booking', $booking['id'] ) && $booking['status'] === $event && '' !== $actor->tqh_identity() );
		$offset = 0;
		do {
			$rows = $unit->tqh_find_records(
				'waitlist_entry',
				array(
					'parent_id'   => is_array( $booking['data']['compound']['compiled']['components'] ?? null ) ? array_values( array_unique( array_column( array_column( $booking['data']['compound']['compiled']['components'], 'selection' ), 'service_id' ) ) ) : $booking['data']['service_id'],
					'location_id' => $booking['location_id'],
					'status'      => 'waiting',
					'archived'    => 0,
				),
				500,
				$offset
			);
			foreach ( $rows as $entry ) {
				if ( null !== self::tqh_released_interval( $booking, $entry ) ) {
					$unit->tqh_enqueue(
						'waitlist.vacancy',
						array(
							'entry_id'         => $entry['id'],
							'entry_revision'   => $entry['revision'],
							'booking_id'       => $booking['id'],
							'booking_revision' => $booking['revision'],
						),
						'waitlist.vacancy:' . $entry['id'] . ':' . $entry['revision'] . ':' . $booking['id'] . ':' . $booking['revision']
					);
				}
			}
			$offset += 500;
			$more    = 500 === count( $rows );
		} while ( $more );
	}

	/**
	 * Matches one real released component to a current desired service window.
	 *
	 * @since 1.0.0
	 * @param array $booking Actual current canceled/rejected/expired root.
	 * @param array $entry Actual waiting entry.
	 * @return array|null Exact matching component interval or no relevant release.
	 */
	private static function tqh_released_interval( array $booking, array $entry ): ?array {
		$requests = is_array( $booking['data']['compound']['compiled']['components'] ?? null ) ? array_column( $booking['data']['compound']['compiled']['components'], 'request' ) : array(
			array(
				'service_id'  => $booking['data']['service_id'],
				'location_id' => $booking['location_id'],
				'start_at'    => $booking['start_at'],
				'end_at'      => $booking['end_at'],
			),
		);
		foreach ( $requests as $request ) {
			if ( $request['service_id'] === $entry['parent_id'] && $request['location_id'] === $entry['location_id'] && $entry['start_at'] <= $request['start_at'] && $entry['end_at'] > $request['start_at'] && $request['start_at'] > gmdate( 'Y-m-d H:i:s' ) ) {
				return $request;
			}
		}
		return null;
	}
	/**
	 * Resolves a current cancellation notice without claiming a reserved place.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual read-only notification unit.
	 * @param array            $payload Committed ID-only intent.
	 * @return array Current invitation or explicit suppression.
	 */
	public static function tqh_resolve_vacancy( TQH_Unit_Of_Work $unit, array $payload ): array {
		$entry    = is_int( $payload['entry_id'] ?? null ) ? $unit->tqh_get_record( 'waitlist_entry', $payload['entry_id'] ) : null;
		$booking  = is_int( $payload['booking_id'] ?? null ) ? $unit->tqh_get_record( 'booking', $payload['booking_id'] ) : null;
		$released = null === $entry || null === $booking ? null : self::tqh_released_interval( $booking, $entry );
		$service  = null === $entry ? null : $unit->tqh_get_record( 'service', $entry['parent_id'] );
		$customer = null === $entry ? null : $unit->tqh_get_record( 'customer', $entry['customer_id'] );
		$vehicle  = null === $entry ? null : $unit->tqh_get_record( 'vehicle', $entry['vehicle_id'] );
		$policies = null === $entry ? array() : $unit->tqh_find_records(
			'waitlist_policy',
			array(
				'parent_id' => $entry['parent_id'],
				'archived'  => 0,
			),
			2
		);
		if ( null === $entry || ( $payload['entry_revision'] ?? 0 ) !== $entry['revision'] || 0 !== $entry['archived'] || 'waiting' !== $entry['status'] || $entry['end_at'] <= gmdate( 'Y-m-d H:i:s' ) || null === $booking || ( $payload['booking_revision'] ?? 0 ) !== $booking['revision'] || ! in_array( $booking['status'], array( 'canceled', 'rejected', 'expired' ), true ) || null === $released || null === $service || 'active' !== $service['status'] || 0 !== $service['archived'] || null === $customer || 'active' !== $customer['status'] || 0 !== $customer['archived'] || ! is_string( $customer['data']['email'] ?? null ) || ! TQH_Guarded_Text::tqh_email( $customer['data']['email'] ) || null === $vehicle || 'active' !== $vehicle['status'] || 0 !== $vehicle['archived'] || $vehicle['customer_id'] !== $customer['id'] || 1 !== count( $policies ) || 'active' !== $policies[0]['status'] || $policies[0]['id'] !== $entry['data']['policy_id'] ) {
			return array(
				'outcome' => 'suppressed',
				'reason'  => 'vacancy_obsolete',
			);
		}
		return array(
			'outcome'         => 'ready',
			'current_version' => $entry['id'] . ':' . $entry['revision'] . ':' . $booking['id'] . ':' . $booking['revision'],
			'message'         => array(
				'to'      => $customer['data']['email'],
				'subject' => TQH_Guarded_Messages::tqh_get( 'Service availability changed', 'torqueharbor' ),
				/* translators: 1: Waitlisted service label, 2: Released time in UTC. */
				'text'    => sprintf( TQH_Guarded_Messages::tqh_get( 'Availability changed for your %1$s waitlist around %2$s UTC. Review current times in your account or contact the service provider. This notice does not reserve a place.', 'torqueharbor' ), $entry['label'], $released['start_at'] ),
			),
		);
	}
	/**
	 * Derives the exact current offer or acceptance address choices before transport.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent read unit.
	 * @param string           $operation Literal waitlist.offer or waitlist.accept.
	 * @param array            $payload Original typed command input without a prepared proof.
	 * @param TQH_Actor        $actor Actual manager or accepting owner.
	 * @return array Actual selected choices; final command repeats all current checks.
	 */
	public static function tqh_maps_seed_in_unit( TQH_Unit_Of_Work $unit, string $operation, array $payload, TQH_Actor $actor ): array {
		if ( 'waitlist.offer' === $operation ) {
			TQH_Bookings::tqh_keys( $payload, array( 'id', 'revision', 'start_at' ) );
			TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_bookings' ) );
			$entry = TQH_Visit_Values::tqh_owned( $unit, 'waitlist_entry', TQH_Visit_Values::tqh_int( $payload['id'] ), $actor, TQH_Visit_Values::tqh_int( $payload['revision'] ) );
			TQH_Data::tqh_date( $payload['start_at'] );
			TQH_Data::tqh_require( 'waiting' === $entry['status'] && $payload['start_at'] >= $entry['start_at'] && $payload['start_at'] < $entry['end_at'] );
			self::tqh_policy( $unit, $entry['parent_id'] );
			$selection             = $entry['data']['selection'];
			$selection['start_at'] = $payload['start_at'];
			return $selection;
		}
		TQH_Data::tqh_require( 'waitlist.accept' === $operation );
		TQH_Bookings::tqh_keys( $payload, array( 'id', 'revision', 'review_digest', 'agreement_revision', 'accepted', 'booking_answers', 'symptoms' ) );
		$offer = TQH_Visit_Values::tqh_owned( $unit, 'waitlist_offer', TQH_Visit_Values::tqh_int( $payload['id'] ), $actor, TQH_Visit_Values::tqh_int( $payload['revision'] ) );
		$entry = TQH_Visit_Values::tqh_owned( $unit, 'waitlist_entry', $offer['parent_id'], $actor );
		TQH_Data::tqh_require( 'offered' === $offer['status'] && $offer['end_at'] > gmdate( 'Y-m-d H:i:s' ) && 'offered' === $entry['status'] && $entry['data']['offer_id'] === $offer['id'] && true === $payload['accepted'] && is_array( $payload['booking_answers'] ) && is_string( $payload['review_digest'] ) && hash_equals( $offer['data']['digest'], $payload['review_digest'] ) && $payload['agreement_revision'] === $offer['data']['snapshot']['agreement']['revision'] );
		self::tqh_policy( $unit, $entry['parent_id'] );
		$selection                       = $offer['data']['snapshot']['selection'];
		$selection['agreement_accepted'] = true;
		$selection['agreement_revision'] = $payload['agreement_revision'];
		return $selection;
	}
}
