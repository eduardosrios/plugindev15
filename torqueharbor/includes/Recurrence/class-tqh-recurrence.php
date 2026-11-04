<?php
/**
 * Finite reviewed recurring visits using the actual shared booking producer.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores explicit schedule/payment scope without silently accepting a subset.
 *
 * @since 1.0.0
 */
final class TQH_Recurrence {
	/**
	 * Registers fixed series preparation, complete commit and scoped cancel.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Actual dispatcher.
	 * @return void
	 */
	public static function tqh_register( TQH_Command_Bus $bus ): void {
		foreach ( array(
			'prepare' => 'tqh_prepare',
			'commit'  => 'tqh_commit',
			'cancel'  => 'tqh_cancel',
		) as $command => $method ) {
			$bus->tqh_register( 'recurrence.' . $command, array( __CLASS__, $method ), array( 'TQH_Visit_Values', 'tqh_authorize' ) );
		}
	}

	/**
	 * Previews the complete calendar and actual per-occurrence pricing/conflicts.
	 *
	 * Alternatives are supplied only as explicit customer-reviewed UTC choices.
	 * Each preserves the original ordinal/local value; none is auto-selected.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing consistent unit.
	 * @param array            $spec Exact finite calendar specification.
	 * @param array            $selection Actual base service/customer/vehicle choices.
	 * @param array            $alternatives Explicit ordinal/start_at alternatives.
	 * @param TQH_Actor        $actor Actual current owner/manager.
	 * @param array            $maps_proofs Optional. Exact ordinal/proof rows prepared outside units.
	 * @return array Complete actual review and canonical selections.
	 */
	public static function tqh_preview_in_unit( TQH_Unit_Of_Work $unit, array $spec, array $selection, array $alternatives, TQH_Actor $actor, array $maps_proofs = array() ): array {
		$calendar = TQH_Recurrence_Calendar::tqh_expand( $spec );
		TQH_Data::tqh_require( array_is_list( $alternatives ) && count( $alternatives ) <= count( $calendar['occurrences'] ) );
		$overrides = array();
		$ordinals  = array_column( $calendar['occurrences'], 'ordinal' );
		$proofs    = TQH_Maps_Consumers::tqh_proof_rows( $maps_proofs, 'ordinal' );
		TQH_Data::tqh_require( array() === array_diff( array_keys( $proofs ), $ordinals ) );
		foreach ( $alternatives as $alternative ) {
			TQH_Data::tqh_require( is_array( $alternative ) );
			TQH_Bookings::tqh_keys( $alternative, array( 'ordinal', 'start_at' ) );
			$ordinal = TQH_Visit_Values::tqh_int( $alternative['ordinal'] );
			TQH_Data::tqh_require( in_array( $ordinal, $ordinals, true ) && ! isset( $overrides[ $ordinal ] ) );
			TQH_Data::tqh_date( $alternative['start_at'] );
			$overrides[ $ordinal ] = $alternative['start_at'];
		}
		$now         = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$occurrences = array();
		$requests    = array();
		$customer_id = null;
		$currency    = null;
		$available   = true;
		foreach ( $calendar['occurrences'] as $occurrence ) {
			$choice             = $selection;
			$choice['start_at'] = $overrides[ $occurrence['ordinal'] ] ?? $occurrence['start_at'];
			$choice['end_at']   = '';
			if ( class_exists( 'TQH_Availability', false ) ) {
				$evaluation = TQH_Catalog::tqh_evaluate_in_unit( $unit, $choice, $actor );
				TQH_Data::tqh_require( in_array( $evaluation['service']['data']['mode'], array( 'appointment', 'session' ), true ) && $evaluation['location']['data']['timezone'] === $spec['timezone'] );
				$candidate = TQH_Availability::tqh_staff_candidate( $unit, $evaluation, $now );
				if ( null === $candidate ) {
					$customer_id ??= $evaluation['selection']['customer_id'];
					$currency    ??= $evaluation['service']['currency'];
					TQH_Data::tqh_require( 0 < $customer_id && $customer_id === $evaluation['selection']['customer_id'] && $currency === $evaluation['service']['currency'] );
					$available     = false;
					$occurrences[] = array(
						'ordinal'           => $occurrence['ordinal'],
						'original_local'    => $occurrence['local'],
						'original_start_at' => $occurrence['start_at'],
						'alternative'       => isset( $overrides[ $occurrence['ordinal'] ] ),
						'selection'         => $evaluation['selection'],
						'end_at'            => $evaluation['end_at'],
						'pricing'           => null,
						'checkout'          => null,
						'availability'      => array(
							'state'  => 'unavailable',
							'reason' => TQH_Guarded_Messages::tqh_get( 'No eligible staff member is available. Review another time for this occurrence.', 'torqueharbor' ),
						),
					);
					continue;
				}
				$choice = $candidate['selection'];
			}
			$choice['maps_proof'] = $proofs[ $occurrence['ordinal'] ] ?? ( $choice['maps_proof'] ?? '' );
			$current              = TQH_Pricing::tqh_quote_in_unit( $unit, $choice, $actor, $now );
			TQH_Data::tqh_require( in_array( $current['evaluation']['service']['data']['mode'], array( 'appointment', 'session' ), true ) && $current['evaluation']['location']['data']['timezone'] === $spec['timezone'] );
			$snapshot      = $current['snapshot'];
			$customer_id ??= $snapshot['selection']['customer_id'];
			$currency    ??= $snapshot['pricing']['currency'];
			TQH_Data::tqh_require( 0 < $customer_id && $customer_id === $snapshot['selection']['customer_id'] && $currency === $snapshot['pricing']['currency'] );
			$available     = $available && 'available' === $snapshot['availability']['state'];
			$requests[]    = TQH_Quote_Availability::tqh_request( $current['evaluation'] );
			$occurrences[] = array(
				'ordinal'           => $occurrence['ordinal'],
				'original_local'    => $occurrence['local'],
				'original_start_at' => $occurrence['start_at'],
				'alternative'       => isset( $overrides[ $occurrence['ordinal'] ] ),
				'selection'         => $snapshot['selection'],
				'end_at'            => $snapshot['effective_end_at'],
				'pricing'           => $snapshot['pricing'],
				'checkout'          => $snapshot['checkout'],
				'availability'      => array(
					'state'  => $snapshot['availability']['state'],
					'reason' => $snapshot['availability']['reason'],
				),
			);
		}
		$joint            = array() === $requests ? array(
			'state'  => 'unavailable',
			'reason' => TQH_Guarded_Messages::tqh_get( 'Review the unavailable occurrences before continuing.', 'torqueharbor' ),
		) : TQH_Availability_Planner::tqh_plan( $unit, $requests, $now->format( 'Y-m-d H:i:s' ) );
		$review           = array(
			'specification'      => $spec,
			'verification_scope' => array() === $occurrences ? null : TQH_Booking_Policy::tqh_group_verification_scope( array_column( $occurrences, 'selection' ), $actor ),
			'skipped'            => $calendar['skipped'],
			'occurrences'        => $occurrences,
			'customer_id'        => $customer_id,
			'currency'           => $currency,
			'available'          => $available && 'available' === $joint['state'],
			'joint_availability' => array(
				'state'  => $joint['state'],
				'reason' => $joint['reason'],
			),
		);
		$review['digest'] = TQH_Visit_Values::tqh_digest( $review );
		return $review;
	}

	/**
	 * Persists an explicitly reviewed finite series and real per-visit quotes.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guard.
	 * @param array            $payload Exact specification/selection/alternatives/review/intake/scope.
	 * @param TQH_Actor        $actor Actual current owner/manager.
	 * @return array Draft series and exact issued child quote identities.
	 */
	public static function tqh_prepare( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'specification', 'selection', 'alternatives', 'review_digest', 'payment_scope', 'booking_answers', 'symptoms' ), array( 'maps_proofs' ) );
		TQH_Data::tqh_require( is_array( $payload['specification'] ) && is_array( $payload['selection'] ) && is_array( $payload['alternatives'] ) && is_array( $payload['booking_answers'] ) && in_array( $payload['payment_scope'], array( 'per_occurrence', 'first_only', 'all_upfront' ), true ) );
		TQH_Data::tqh_require( is_array( $payload['maps_proofs'] ?? array() ) );
		$review = self::tqh_preview_in_unit( $unit, $payload['specification'], $payload['selection'], $payload['alternatives'], $actor, $payload['maps_proofs'] ?? array() );
		TQH_Data::tqh_require( is_string( $payload['review_digest'] ) && hash_equals( $review['digest'], $payload['review_digest'] ) && $review['available'] );
		$customer = TQH_Visit_Values::tqh_customer( $unit, $review['customer_id'], $actor );
		$symptoms = TQH_Visit_Values::tqh_text( $payload['symptoms'] );
		$items    = array();
		foreach ( $review['occurrences'] as $occurrence ) {
			$quote   = TQH_Quotes::tqh_create( $unit, array( 'selection' => $occurrence['selection'] ), $actor );
			$items[] = array(
				'ordinal'    => $occurrence['ordinal'],
				'booking'    => array(
					'quote_id'        => $quote['id'],
					'quote_revision'  => $quote['revision'],
					'booking_answers' => $payload['booking_answers'],
					'symptoms'        => $symptoms,
				),
				'booking_id' => 0,
			);
		}
		$series = $unit->tqh_save_record(
			'recurrence_series',
			array(
				'customer_id' => $customer['id'],
				'owner_id'    => $customer['owner_id'],
				'vehicle_id'  => $review['occurrences'][0]['selection']['vehicle_id'],
				'location_id' => $review['occurrences'][0]['selection']['location_id'],
				'label'       => TQH_Guarded_Messages::tqh_get( 'Recurring service visits', 'torqueharbor' ),
				'status'      => 'draft',
				'currency'    => $review['currency'],
				'data'        => array(
					'review'        => $review,
					'items'         => $items,
					'payment_scope' => $payload['payment_scope'],
					'cancellations' => array(),
				),
			)
		);
		return array(
			'series' => $series,
			'items'  => $items,
		);
	}

	/**
	 * Commits every required occurrence in one actual command unit.
	 *
	 * Payment scope selects actual accounts presented for collection. Future
	 * unpaid holds retain their actual deadlines; no future payment is inferred.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guard.
	 * @param array            $payload Exact draft id/revision and review digest.
	 * @param TQH_Actor        $actor Actual owner/manager.
	 * @return array Series, actual booking projections and scoped account IDs.
	 */
	public static function tqh_commit( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'id', 'revision', 'review_digest' ) );
		$series = TQH_Visit_Values::tqh_owned( $unit, 'recurrence_series', TQH_Visit_Values::tqh_int( $payload['id'] ), $actor, TQH_Visit_Values::tqh_int( $payload['revision'] ) );
		TQH_Data::tqh_require( 'draft' === $series['status'] && is_string( $payload['review_digest'] ) && hash_equals( $series['data']['review']['digest'], $payload['review_digest'] ) );
		$bookings    = TQH_Cart::tqh_book_group_in_unit( $unit, array_column( $series['data']['items'], 'booking' ), $actor );
		$data        = $series['data'];
		$account_ids = array();
		foreach ( $bookings as $index => $booking ) {
			$data['items'][ $index ]['booking_id'] = $booking['id'];
			if ( 'all_upfront' === $data['payment_scope'] || 0 === $index ) {
				$account_ids[] = $booking['data']['financial_account_id'];
			}
		}
		$data['collection_account_ids'] = $account_ids;
		$series                         = $unit->tqh_save_record(
			'recurrence_series',
			array(
				'id'     => $series['id'],
				'status' => 'active',
				'data'   => $data,
			),
			$series['revision']
		);
		TQH_Visit_Values::tqh_event( $unit, $series, 'recurrence.committed', $actor );
		return array(
			'series'                 => $series,
			'bookings'               => array_map( static fn( array $booking ): array => TQH_Bookings::tqh_projection( $unit, $booking ), $bookings ),
			'collection_account_ids' => $account_ids,
			'payment_scope'          => $data['payment_scope'],
		);
	}

	/**
	 * Cancels one or every remaining selected occurrence atomically.
	 *
	 * Each actual booking applies its saved cutoff and entitlement restoration.
	 * Started/completed/no-show occurrences remain immutable historical facts.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guard.
	 * @param array            $payload Exact series/revision/ordinal/scope/reason.
	 * @param TQH_Actor        $actor Actual owner/manager.
	 * @return array Updated series and actual canceled booking identifiers.
	 */
	public static function tqh_cancel( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'id', 'revision', 'ordinal', 'scope', 'reason' ) );
		$series = TQH_Visit_Values::tqh_owned( $unit, 'recurrence_series', TQH_Visit_Values::tqh_int( $payload['id'] ), $actor, TQH_Visit_Values::tqh_int( $payload['revision'] ) );
		TQH_Data::tqh_require( 'active' === $series['status'] && in_array( $payload['scope'], array( 'single', 'from_here' ), true ) );
		$ordinal = TQH_Visit_Values::tqh_int( $payload['ordinal'], 1, 100 );
		TQH_Data::tqh_require( in_array( $ordinal, array_column( $series['data']['items'], 'ordinal' ), true ) );
		$ids = array();
		foreach ( $series['data']['items'] as $item ) {
			if ( $item['ordinal'] < $ordinal || ( 'single' === $payload['scope'] && $item['ordinal'] !== $ordinal ) ) {
				continue;
			}
			$booking = TQH_Bookings::tqh_access( $unit, 'booking', $item['booking_id'], $actor );
			if ( in_array( $booking['status'], array( 'canceled', 'rejected', 'expired' ), true ) ) {
				continue;
			}
			TQH_Data::tqh_require( 'scheduled' === $booking['status'] );
			TQH_Booking_Lifecycle::tqh_cancel(
				$unit,
				array(
					'type'     => 'booking',
					'id'       => $booking['id'],
					'revision' => $booking['revision'],
					'reason'   => $payload['reason'],
				),
				$actor
			);
			$ids[] = $booking['id'];
		}
		TQH_Data::tqh_require( array() !== $ids );
		$data                    = $series['data'];
		$data['cancellations'][] = array(
			'ordinal'      => $ordinal,
			'scope'        => $payload['scope'],
			'booking_ids'  => $ids,
			'at'           => gmdate( 'Y-m-d H:i:s' ),
			'actor_digest' => $actor->tqh_identity(),
		);
		$series                  = $unit->tqh_save_record(
			'recurrence_series',
			array(
				'id'   => $series['id'],
				'data' => $data,
			),
			$series['revision']
		);
		TQH_Visit_Values::tqh_event( $unit, $series, 'recurrence.canceled', $actor, array( 'booking_ids' => $ids ) );
		return array(
			'series'      => $series,
			'booking_ids' => $ids,
		);
	}
	/**
	 * Derives actual finite occurrence/staff choices before address preparation.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param array            $spec Actual finite calendar specification.
	 * @param array            $selection Original base domain choices.
	 * @param array            $alternatives Explicit ordinal/start choices.
	 * @param TQH_Actor        $actor Actual current selecting actor.
	 * @return array Actual available-staff occurrence seeds; no final price promise.
	 */
	public static function tqh_maps_seeds_in_unit( TQH_Unit_Of_Work $unit, array $spec, array $selection, array $alternatives, TQH_Actor $actor ): array {
		$calendar = TQH_Recurrence_Calendar::tqh_expand( $spec );
		TQH_Data::tqh_require( array_is_list( $alternatives ) && count( $alternatives ) <= count( $calendar['occurrences'] ) );
		$overrides = array();
		$ordinals  = array_column( $calendar['occurrences'], 'ordinal' );
		foreach ( $alternatives as $alternative ) {
			TQH_Data::tqh_require( is_array( $alternative ) );
			TQH_Bookings::tqh_keys( $alternative, array( 'ordinal', 'start_at' ) );
			$ordinal = TQH_Visit_Values::tqh_int( $alternative['ordinal'] );
			TQH_Data::tqh_require( in_array( $ordinal, $ordinals, true ) && ! isset( $overrides[ $ordinal ] ) );
			TQH_Data::tqh_date( $alternative['start_at'] );
			$overrides[ $ordinal ] = $alternative['start_at'];
		}
		$result = array();
		$now    = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		foreach ( $calendar['occurrences'] as $occurrence ) {
			$choice             = $selection;
			$choice['start_at'] = $overrides[ $occurrence['ordinal'] ] ?? $occurrence['start_at'];
			$choice['end_at']   = '';
			$evaluation         = TQH_Catalog::tqh_evaluate_in_unit( $unit, $choice, $actor );
			TQH_Data::tqh_require( in_array( $evaluation['service']['data']['mode'], array( 'appointment', 'session' ), true ) && $evaluation['location']['data']['timezone'] === $spec['timezone'] );
			$candidate = TQH_Availability::tqh_staff_candidate( $unit, $evaluation, $now );
			if ( null !== $candidate ) {
				$result[] = array(
					'ordinal'   => $occurrence['ordinal'],
					'selection' => $candidate['selection'],
				);
			}
		}
		return $result;
	}
}
