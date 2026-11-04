<?php
/**
 * Typed mapped contact and appointment rows using existing authoritative domains.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Prepares current row decisions without importing prices or fabricated capacity.
 *
 * @since 1.0.0
 */
final class TQH_Portability_Rows {
	/**
	 * Validates mapped contact fields and binds the explicit matching decision.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param array            $raw Explicit mapped strings.
	 * @param string           $policy Authorized skip or overwrite policy.
	 * @param TQH_Actor        $actor Actual contact/import manager.
	 * @return array Typed input, current match, dedupe identity and safe review.
	 */
	public static function tqh_contact( TQH_Unit_Of_Work $unit, array $raw, string $policy, TQH_Actor $actor ): array {
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_customers' ) && in_array( $policy, array( 'skip', 'overwrite' ), true ) );
		TQH_Portability_Values::tqh_shape( $raw, array( 'name', 'email' ), array( 'phone', 'company', 'billing_address', 'consent_marketing' ) );
		$input = array();
		foreach ( array(
			'name'            => 200,
			'email'           => 254,
			'phone'           => 64,
			'company'         => 200,
			'billing_address' => 2000,
		) as $field => $limit ) {
			if ( array_key_exists( $field, $raw ) ) {
				$input[ $field ] = TQH_Portability_Values::tqh_text( $raw[ $field ], $limit, 'billing_address' === $field ); }
		}
		TQH_Data::tqh_require( '' !== trim( $input['name'] ) && TQH_Guarded_Text::tqh_email( $input['email'] ) );
		if ( isset( $raw['consent_marketing'] ) ) {
			TQH_Data::tqh_require( in_array( $raw['consent_marketing'], array( 'true', 'false' ), true ) );
			$input['consent_marketing'] = 'true' === $raw['consent_marketing'];
		}
		$email   = strtolower( trim( $input['email'] ) );
		$matches = array();
		foreach ( TQH_Portability_Values::tqh_rows( $unit, 'customer', array( 'archived' => 0 ) ) as $customer ) {
			if ( strtolower( trim( $customer['data']['email'] ?? '' ) ) === $email ) {
				$matches[] = $customer; }
		}
		TQH_Data::tqh_require( 2 > count( $matches ) );
		$match = $matches[0] ?? null;
		return array(
			'input'  => $input,
			'match'  => null === $match ? null : array(
				'id'       => $match['id'],
				'revision' => $match['revision'],
			),
			'dedupe' => hash( 'sha256', $email ),
			'review' => array(
				'name'   => $input['name'],
				'email'  => $input['email'],
				'action' => null === $match ? 'create' : ( 'skip' === $policy ? 'skip' : 'overwrite' ),
			),
		);
	}

	/**
	 * Derives actual appointment duration/prices and previews current availability.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param array            $raw Explicit mapped strings.
	 * @param TQH_Actor        $actor Actual import/booking manager.
	 * @return array Real selection, exact quote-derived review and optional payment fact.
	 */
	public static function tqh_appointment( TQH_Unit_Of_Work $unit, array $raw, TQH_Actor $actor ): array {
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_bookings' ) );
		TQH_Portability_Values::tqh_shape( $raw, array( 'service_id', 'customer_id', 'vehicle_id', 'location_id', 'start_at' ), array( 'staff_id', 'participant_count', 'symptoms', 'payment_amount', 'payment_currency', 'payment_method', 'payment_reference' ) );
		$selection = array();
		foreach ( array( 'service_id', 'customer_id', 'vehicle_id', 'location_id' ) as $field ) {
			$selection[ $field ] = TQH_Portability_Values::tqh_number( $raw[ $field ], 1 ); }
		$selection['staff_id']           = TQH_Portability_Values::tqh_number( $raw['staff_id'] ?? '0' );
		$selection['participant_count']  = TQH_Portability_Values::tqh_number( $raw['participant_count'] ?? '1', 1, 100000 );
		$selection['start_at']           = TQH_Portability_Values::tqh_instant( $raw['start_at'] );
		$selection['agreement_accepted'] = false;
		$service                         = TQH_Portability_Values::tqh_record( $unit, 'service', $selection['service_id'] );
		TQH_Data::tqh_require( in_array( $service['data']['mode'], array( 'appointment', 'session' ), true ) && ! $service['data']['agreement_required'] );
		$evaluated = TQH_Quotes::tqh_evaluate( $unit, $selection, $actor, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) );
		$snapshot  = $evaluated['snapshot'];
		TQH_Fields::tqh_validate( $unit, 'booking', array( $selection['service_id'] ), array(), array(), $actor, $selection['customer_id'], $selection['vehicle_id'] );
		TQH_Data::tqh_require( 'available' === $snapshot['availability']['state'] );
		$payment = null;
		if ( isset( $raw['payment_amount'] ) && '' !== $raw['payment_amount'] ) {
			TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_payments' ) && isset( $raw['payment_currency'], $raw['payment_method'] ) && $snapshot['pricing']['currency'] === $raw['payment_currency'] && in_array( $raw['payment_method'], array( 'cash', 'bank', 'outside' ), true ) );
			$amount = TQH_Money::tqh_from_decimal( $raw['payment_amount'], $snapshot['pricing']['exponent'] );
			TQH_Data::tqh_require( 0 < $amount && $amount <= $snapshot['pricing']['known_charges']['gross_minor'] );
			$payment = array(
				'amount_minor' => $amount,
				'method'       => $raw['payment_method'],
				'reference'    => TQH_Portability_Values::tqh_text( $raw['payment_reference'] ?? '', 191 ),
				'note'         => TQH_Guarded_Messages::tqh_get( 'Offline collection explicitly recorded during appointment import.', 'torqueharbor' ),
			);
		} else {
			TQH_Data::tqh_require( ! isset( $raw['payment_method'] ) || '' === $raw['payment_method'] );
		}
		$symptoms = TQH_Portability_Values::tqh_text( $raw['symptoms'] ?? '', 20000, true );
		$identity = hash( 'sha256', TQH_Data::tqh_json( array_intersect_key( $snapshot['selection'], array_flip( array( 'service_id', 'customer_id', 'vehicle_id', 'location_id', 'staff_id', 'start_at', 'participant_count' ) ) ) ) );
		foreach ( TQH_Portability_Values::tqh_rows(
			$unit,
			'booking',
			array(
				'customer_id' => $selection['customer_id'],
				'archived'    => 0,
			)
		) as $existing ) {
			TQH_Data::tqh_require( ! ( $existing['vehicle_id'] === $selection['vehicle_id'] && $existing['start_at'] === $selection['start_at'] && ( $existing['data']['service_id'] ?? 0 ) === $selection['service_id'] && ! in_array( $existing['status'], array( 'canceled', 'expired', 'rejected', 'no_show' ), true ) ) );
		}
		return array(
			'input'   => array(
				'selection' => $snapshot['selection'],
				'symptoms'  => $symptoms,
				'payment'   => $payment,
			),
			'dedupe'  => $identity,
			'binding' => hash( 'sha256', TQH_Data::tqh_json( $snapshot ) ),
			'review'  => array(
				'service'       => $service['label'],
				'customer_id'   => $selection['customer_id'],
				'vehicle_id'    => $selection['vehicle_id'],
				'staff_id'      => $selection['staff_id'],
				'start_at'      => $selection['start_at'],
				'end_at'        => $snapshot['effective_end_at'],
				'currency'      => $snapshot['pricing']['currency'],
				'gross_minor'   => $snapshot['pricing']['known_charges']['gross_minor'],
				'payment_minor' => $payment['amount_minor'] ?? 0,
				'availability'  => 'available_at_preview',
			),
		);
	}

	/**
	 * Creates one real booking and optional actual offline fact in the same guard.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded row unit.
	 * @param array            $prepared Exact reviewed typed row.
	 * @param array            $metadata Trusted batch/row/notification metadata.
	 * @param TQH_Actor        $actor Actual current manager.
	 * @return array Actual final target and linked account identity.
	 */
	public static function tqh_create_appointment( TQH_Unit_Of_Work $unit, array $prepared, array $metadata, TQH_Actor $actor ): array {
		$quote               = TQH_Quotes::tqh_create( $unit, array( 'selection' => $prepared['selection'] ), $actor );
		$booking             = TQH_Bookings::tqh_create_in_unit(
			$unit,
			array(
				'quote_id'       => $quote['id'],
				'quote_revision' => $quote['revision'],
				'symptoms'       => $prepared['symptoms'],
			),
			$actor
		);
		$data                = $booking['data'];
		$data['portability'] = $metadata;
		$booking             = $unit->tqh_save_record(
			'booking',
			array(
				'id'   => $booking['id'],
				'data' => $data,
			),
			$booking['revision']
		);
		if ( null !== $prepared['payment'] ) {
			$account = TQH_Portability_Values::tqh_record( $unit, 'financial_account', $data['financial_account_id'] );
			TQH_Finance::tqh_record_payment(
				$unit,
				array(
					'account_id' => $account['id'],
					'revision'   => $account['revision'],
				) + $prepared['payment'],
				$actor
			);
			$booking = $unit->tqh_get_record( 'booking', $booking['id'] );
		}
		return $booking;
	}
}
