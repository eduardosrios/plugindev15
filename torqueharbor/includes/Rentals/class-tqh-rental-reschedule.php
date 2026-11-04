<?php
/**
 * Actual rental quote replacement preserving funds and prior issued contracts.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Changes only a live unstarted rental through its actual guarded dependencies.
 *
 * @since 1.0.0
 */
final class TQH_Rental_Reschedule {

	/**
	 * Replaces target, quote, financial revision and capacity in one guard.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded unit.
	 * @param array            $payload Actual rental/quote revisions and bounded reason/intake.
	 * @param TQH_Actor        $actor Actual renter or rental manager.
	 * @return array Actual current rental projection.
	 */
	public static function tqh_apply( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Rental_Values::tqh_shape( $payload, array( 'id', 'revision', 'quote_id', 'quote_revision', 'reason' ), array( 'booking_answers', 'driver_answers' ) );
		$current = TQH_Quotes::tqh_assert_current( $unit, TQH_Rental_Values::tqh_integer( $payload['quote_id'], 1 ), TQH_Rental_Values::tqh_integer( $payload['quote_revision'], 1 ), $actor );
		$context = $current['evaluation']['reschedule'];
		TQH_Data::tqh_require( is_array( $context ) && isset( $context['rental'], $context['capacity'] ) );
		$rental    = $context['rental'];
		$capacity  = $context['capacity'];
		$selection = $current['snapshot']['selection'];
		TQH_Data::tqh_require( TQH_Rental_Values::tqh_integer( $payload['id'], 1 ) === $rental['id'] && TQH_Rental_Values::tqh_integer( $payload['revision'], 1 ) === $rental['revision'] && 'scheduled' === $rental['status'] && 'rental' === $current['evaluation']['service']['data']['mode'] && $selection['reschedule_rental_id'] === $rental['id'] && $selection['reschedule_rental_revision'] === $rental['revision'] && $selection['vehicle_id'] === $rental['vehicle_id'] && $selection['customer_id'] === $rental['customer_id'] );
		TQH_Rentals::tqh_access( $unit, $rental['id'], $actor );
		$policy = TQH_Rental_Policy::tqh_validate( $rental['data']['policy'] );
		TQH_Data::tqh_require( ! $policy['weekly_multiple'] || 0 === $current['evaluation']['duration_seconds'] % 604800 );
		if ( ! $actor->tqh_can( 'tqh_manage_rentals' ) && time() >= TQH_Catalog_Selection::tqh_instant( $rental['start_at'] )->getTimestamp() - $policy['reschedule_cutoff_seconds'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_rental_change_cutoff', TQH_Guarded_Messages::tqh_get( 'The customer rental change deadline has passed. Contact the business.', 'torqueharbor' ) );
		}
		$reason = TQH_Rental_Values::tqh_text( $payload['reason'], 2000, true );
		TQH_Data::tqh_require( is_array( $payload['booking_answers'] ?? array() ) && is_array( $payload['driver_answers'] ?? array() ) );
		$booking_fields = TQH_Fields::tqh_validate( $unit, 'booking', array( $selection['service_id'] ), $payload['booking_answers'] ?? array(), $rental['data']['custom_fields'], $actor, $rental['customer_id'], $rental['vehicle_id'] );
		$driver_fields  = TQH_Fields::tqh_validate( $unit, 'driver', array( $selection['service_id'] ), $payload['driver_answers'] ?? array(), $rental['data']['driver_fields'], $actor, $rental['customer_id'], $rental['vehicle_id'] );
		$account        = TQH_Rental_Values::tqh_active( $unit, 'financial_account', $rental['data']['financial_account_id'] );
		TQH_Data::tqh_require( 'rental' === $account['data']['target_type'] && $account['parent_id'] === $rental['id'] && $account['customer_id'] === $rental['customer_id'] && $account['vehicle_id'] === $rental['vehicle_id'] && $account['currency'] === $current['snapshot']['pricing']['currency'] );
		$previous                      = $rental;
		$data                          = $rental['data'];
		$data['rescheduling']          = true;
		$data['quote_id']              = $current['quote']['id'];
		$data['discount_binding']      = $current['snapshot']['discount_binding'];
		$data['service_id']            = $selection['service_id'];
		$data['service_revision']      = $current['evaluation']['service']['revision'];
		$data['return_location_id']    = $selection['return_location_id'];
		$data['return_buffer_seconds'] = $current['evaluation']['service']['data']['buffer_after_seconds'];
		$data['custom_fields']         = $booking_fields['values'];
		$data['field_definitions']     = $booking_fields['definitions'];
		$data['driver_fields']         = $driver_fields['values'];
		$data['driver_definitions']    = $driver_fields['definitions'];
		if ( 0 < $data['contract_document_id'] ) {
			$data['contract_history'][]            = $data['contract_document_id'];
			$data['contract_previous_document_id'] = $data['contract_document_id'];
			$data['contract_document_id']          = 0;
			$data['contract_amendment_reason']     = $reason;
		}
		$rental   = $unit->tqh_save_record(
			'rental',
			array(
				'id'           => $rental['id'],
				'location_id'  => $selection['location_id'],
				'label'        => $current['evaluation']['service']['label'],
				'amount_minor' => $current['snapshot']['pricing']['known_charges']['gross_minor'],
				'start_at'     => $selection['start_at'],
				'end_at'       => $current['snapshot']['effective_end_at'],
				'data'         => $data,
			),
			$rental['revision']
		);
		$quote    = TQH_Quotes::tqh_consume_checked_in_unit( $unit, $current, $actor, 'rental', $rental['id'], $rental['revision'] );
		$funds    = TQH_Finance::tqh_replace_quote_in_unit( $unit, $account['id'], $account['revision'], $quote['id'], $quote['revision'], $actor );
		$state    = 'approved' === $data['approval'] && 0 === $funds['balance']['prepayment_due_minor'] ? 'confirmed' : 'held';
		$expires  = 'confirmed' === $state ? null : ( 'held' === $capacity['status'] ? $capacity['data']['expires_at'] : gmdate( 'Y-m-d H:i:s', time() + $policy['hold_seconds'] ) );
		$reserved = TQH_Reservations::tqh_reserve_in_unit(
			$unit,
			array( TQH_Quote_Availability::tqh_request( $current['evaluation'] ) ),
			array(
				array(
					'type' => 'rental',
					'id'   => $rental['id'],
				),
			),
			$actor,
			'rental.' . $rental['id'],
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
		$rental            = $unit->tqh_save_record(
			'rental',
			array(
				'id'   => $rental['id'],
				'data' => $data,
			),
			$rental['revision']
		);
		TQH_Rentals::tqh_event(
			$unit,
			$rental,
			'rescheduled',
			$actor,
			array(
				'reason'                  => $reason,
				'previous_revision'       => $previous['revision'],
				'previous_quote_id'       => $previous['data']['quote_id'],
				'previous_start_at'       => $previous['start_at'],
				'previous_end_at'         => $previous['end_at'],
				'previous_booking_fields' => $previous['data']['custom_fields'],
				'previous_driver_fields'  => $previous['data']['driver_fields'],
			)
		);
		return TQH_Rentals::tqh_projection( $unit, $rental );
	}
}
