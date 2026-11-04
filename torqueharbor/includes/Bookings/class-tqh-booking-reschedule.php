<?php
/**
 * Owned booking rescheduling with immutable repricing and atomic capacity moves.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reuses the actual quote, financial account and reservation in one guard.
 *
 * @since 1.0.0
 */
final class TQH_Booking_Reschedule {
	/**
	 * Resolves only an actual owned live booking for a replacement selection.
	 *
	 * The original booking revision and capacity revision become quote bindings.
	 * Clients cannot nominate an arbitrary allocation to ignore.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual consistent unit.
	 * @param array            $selection Canonical typed customer choices.
	 * @param array            $service Actual current selected service.
	 * @param TQH_Actor        $actor Trusted current actor.
	 * @return array Actual original booking and capacity, or an empty context.
	 */
	public static function tqh_context( TQH_Unit_Of_Work $unit, array $selection, array $service, TQH_Actor $actor ): array {
		$id       = $selection['reschedule_booking_id'];
		$revision = $selection['reschedule_booking_revision'];
		TQH_Data::tqh_require( ( 0 === $id ) === ( 0 === $revision ) );
		if ( 0 === $id ) {
			return array();
		}
		$record = TQH_Bookings::tqh_access( $unit, 'booking', $id, $actor );
		if ( is_array( $record['data']['compound'] ?? null ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_compound_reschedule_required', TQH_Guarded_Messages::tqh_get( 'Reschedule the complete compound visit to preserve every service and resource interval.', 'torqueharbor' ), array( 'status' => 409 ) );
		}
		TQH_Data::tqh_require( $record['revision'] === $revision && 'scheduled' === $record['status'] && $record['customer_id'] === $selection['customer_id'] && $record['vehicle_id'] === $selection['vehicle_id'] && $record['data']['mode'] === $service['data']['mode'] && $record['currency'] === $service['data']['currency'] );
		$capacity = $unit->tqh_get_record( 'capacity_reservation', $record['data']['capacity_reservation_id'] );
		TQH_Data::tqh_require( null !== $capacity && 0 === $capacity['archived'] && $capacity['parent_id'] === $record['id'] && 'booking' === $capacity['data']['owner_type'] && $capacity['customer_id'] === $record['customer_id'] && $capacity['vehicle_id'] === $record['vehicle_id'] && in_array( $capacity['status'], array( 'held', 'confirmed' ), true ) );
		$now = gmdate( 'Y-m-d H:i:s' );
		TQH_Data::tqh_require( 'held' !== $capacity['status'] || $capacity['data']['expires_at'] > $now );
		if ( ! $actor->tqh_can( 'tqh_manage_bookings' ) && ! TQH_Access::tqh_staff_booking( $unit, $record, $actor ) && TQH_Catalog_Selection::tqh_instant( $now )->getTimestamp() >= TQH_Catalog_Selection::tqh_instant( $record['start_at'] )->getTimestamp() - $record['data']['policy']['reschedule_cutoff_seconds'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_booking_cutoff', TQH_Guarded_Messages::tqh_get( 'The customer rescheduling deadline has passed. Contact the service team.', 'torqueharbor' ), array( 'status' => 409 ) );
		}
		return array(
			'booking'  => $record,
			'capacity' => $capacity,
		);
	}

	/**
	 * Replaces a real booking, preserving all old financial and allocation facts.
	 *
	 * Any stale quote, ownership, price, limit or capacity failure rolls back
	 * target changes, quote consumption, financial revision and allocations.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded write unit.
	 * @param array            $payload Exact booking/quote revisions and bounded reason.
	 * @param TQH_Actor        $actor Actual owner or permitted booking manager.
	 * @return array Current actual booking projection.
	 */
	public static function tqh_apply( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'id', 'revision', 'quote_id', 'quote_revision', 'reason' ), array( 'booking_answers' ) );
		$current = TQH_Quotes::tqh_assert_current( $unit, TQH_Bookings::tqh_id( $payload['quote_id'] ), TQH_Bookings::tqh_id( $payload['quote_revision'] ), $actor );
		$context = $current['evaluation']['reschedule'];
		TQH_Data::tqh_require( array() !== $context );
		$record   = $context['booking'];
		$capacity = $context['capacity'];
		TQH_Data::tqh_require( TQH_Bookings::tqh_id( $payload['id'] ) === $record['id'] && TQH_Bookings::tqh_id( $payload['revision'] ) === $record['revision'] );
		$reason = TQH_Booking_Lifecycle::tqh_reason( $payload['reason'] );
		TQH_Booking_Policy::tqh_limit( $unit, $record['data']['policy'], $current['evaluation'], gmdate( 'Y-m-d H:i:s' ), $record['id'] );
		$account = $unit->tqh_get_record( 'financial_account', $record['data']['financial_account_id'] );
		TQH_Data::tqh_require( null !== $account && 0 === $account['archived'] && 'booking' === $account['data']['target_type'] && $account['parent_id'] === $record['id'] && $account['customer_id'] === $record['customer_id'] && $account['vehicle_id'] === $record['vehicle_id'] && $account['currency'] === $record['currency'] );
		$before    = $record;
		$selection = $current['snapshot']['selection'];
		$data      = $record['data'];
		TQH_Data::tqh_require( is_array( $payload['booking_answers'] ?? array() ) );
		$answers                   = TQH_Fields::tqh_validate( $unit, 'booking', array( $selection['service_id'] ), $payload['booking_answers'] ?? array(), $data['custom_fields'] ?? array(), $actor, $record['customer_id'], $record['vehicle_id'] );
		$data['custom_fields']     = $answers['values'];
		$data['field_definitions'] = $answers['definitions'];
		$data['rescheduling']      = true;
		$data['quote_id']          = $current['quote']['id'];
		$data['discount_binding']  = $current['snapshot']['discount_binding'];
		$data['service_id']        = $selection['service_id'];
		$data['service_revision']  = $current['evaluation']['service']['revision'];
		$data['staff_id']          = $selection['staff_id'];
		$data['participant_count'] = $selection['participant_count'];
		$record                    = $unit->tqh_save_record(
			'booking',
			array(
				'id'           => $record['id'],
				'location_id'  => $selection['location_id'],
				'staff_id'     => $selection['staff_id'],
				'label'        => $current['evaluation']['service']['label'],
				'amount_minor' => $current['snapshot']['pricing']['known_charges']['gross_minor'],
				'start_at'     => $selection['start_at'],
				'end_at'       => $current['snapshot']['effective_end_at'],
				'data'         => $data,
			),
			$record['revision']
		);
		if ( 0 < ( $record['data']['package_redemption_id'] ?? 0 ) ) {
			TQH_Data::tqh_require( class_exists( 'TQH_Packages', false ) );
			TQH_Packages::tqh_revalidate_booking_in_unit( $unit, $record, $actor );
		}
		$quote    = TQH_Quotes::tqh_consume_checked_in_unit( $unit, $current, $actor, 'booking', $record['id'], $record['revision'] );
		$funds    = TQH_Finance::tqh_replace_quote_in_unit( $unit, $account['id'], $account['revision'], $quote['id'], $quote['revision'], $actor );
		$state    = 'approved' === $data['approval'] && 0 === $funds['balance']['prepayment_due_minor'] ? 'confirmed' : 'held';
		$expires  = 'confirmed' === $state ? null : ( 'held' === $capacity['status'] ? $capacity['data']['expires_at'] : gmdate( 'Y-m-d H:i:s', time() + $data['policy']['hold_seconds'] ) );
		$reserved = TQH_Reservations::tqh_reserve_in_unit(
			$unit,
			array( TQH_Quote_Availability::tqh_request( $current['evaluation'] ) ),
			array(
				array(
					'type' => 'booking',
					'id'   => $record['id'],
				),
			),
			$actor,
			'booking.' . $record['id'],
			$state,
			$expires,
			array(
				array(
					'id'       => $capacity['id'],
					'revision' => $capacity['revision'],
				),
			)
		);
		unset( $data['rescheduling'] );
		$data['occupancy'] = $reserved['reservations'][0]['status'];
		$record            = $unit->tqh_save_record(
			'booking',
			array(
				'id'   => $record['id'],
				'data' => $data,
			),
			$record['revision']
		);
		TQH_Bookings::tqh_event(
			$unit,
			'booking',
			$record,
			'rescheduled',
			$actor,
			array(
				'reason'            => $reason,
				'previous_revision' => $before['revision'],
				'previous_quote_id' => $before['data']['quote_id'],
				'previous_start_at' => $before['start_at'],
				'previous_end_at'   => $before['end_at'],
			)
		);
		return TQH_Bookings::tqh_projection( $unit, $record );
	}
}
