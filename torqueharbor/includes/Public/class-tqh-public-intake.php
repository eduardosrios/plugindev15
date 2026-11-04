<?php
/**
 * Fixed public customer and vehicle intake command.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Persists owned intake without email matching or client-selected ownership.
 *
 * @since 1.0.0
 */
final class TQH_Public_Intake {
	/**
	 * Saves current owned profile answers after identity-bound private uploads.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded unit.
	 * @param array            $payload Actual customer revision, service and typed answers.
	 * @param TQH_Actor        $actor Actual selecting identity.
	 * @return array Current customer identity and revision.
	 */
	public static function tqh_profile( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'customer_id', 'revision', 'service_id', 'answers' ) );
		$customer = TQH_Catalog_Definitions::tqh_active( $unit, 'customer', TQH_Bookings::tqh_id( $payload['customer_id'] ) );
		$service  = TQH_Catalog_Definitions::tqh_active( $unit, 'service', TQH_Bookings::tqh_id( $payload['service_id'] ) );
		TQH_Data::tqh_require( TQH_Catalog::tqh_owns_customer( $customer, $actor ) && is_array( $payload['answers'] ) && TQH_Catalog::tqh_visible( $unit, $service, $actor, array( $customer['id'] ) ) );
		$revision = TQH_Customers::tqh_revision( $payload, $customer );
		$answers  = TQH_Fields::tqh_validate( $unit, 'profile', array( $service['id'] ), $payload['answers'], $customer['data']['custom_fields'] ?? array(), $actor, $customer['id'] );
		if ( ( $customer['data']['custom_fields'] ?? array() ) !== $answers['values'] ) {
			$data                  = $customer['data'];
			$data['custom_fields'] = $answers['values'];
			$customer              = $unit->tqh_save_record(
				'customer',
				array(
					'id'   => $customer['id'],
					'data' => $data,
				),
				$revision
			);
			$unit->tqh_enqueue(
				'customer.changed',
				array(
					'customer_id' => $customer['id'],
					'revision'    => $customer['revision'],
				),
				'customer:' . $customer['id'] . ':' . $customer['revision']
			);
		}
		return array(
			'customer_id' => $customer['id'],
			'revision'    => $customer['revision'],
		);
	}

	/**
	 * Resolves the real selected service, customer and individual vehicle.
	 *
	 * New customer profiles always pass the current required profile fields.
	 * Existing identities must belong to the actual account or guest session.
	 * Rental inventory is selected separately from a customer's own vehicle.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded write unit.
	 * @param array            $payload Strict service, customer and vehicle choices.
	 * @param TQH_Actor        $actor Actual session or account actor.
	 * @return array Safe current identifiers for subsequent quote selection.
	 */
	public static function tqh_save( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'service_id', 'customer', 'vehicle' ), array() );
		TQH_Data::tqh_require( TQH_Bookings::tqh_authorize( $payload, $actor ) && is_array( $payload['customer'] ) && is_array( $payload['vehicle'] ) );
		$service = TQH_Catalog_Definitions::tqh_active( $unit, 'service', TQH_Bookings::tqh_id( $payload['service_id'] ) );
		if ( ! TQH_Catalog::tqh_visible( $unit, $service, $actor, TQH_Catalog::tqh_customer_ids( $unit, $actor ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_intake_service', TQH_Guarded_Messages::tqh_get( 'This service is unavailable.', 'torqueharbor' ) );
		}
		$input = $payload['customer'];
		if ( isset( $input['profile'] ) && is_array( $input['profile'] ) ) {
			$profile = $input['profile'];
			// Protected file answers require the actual customer identity first.
			// The following details step saves profile answers; final booking validates them.
			TQH_Data::tqh_require( array() === ( $profile['custom_fields'] ?? array() ) );
			unset( $profile['custom_fields'] );
			$input['profile'] = $profile;
		}
		$customer = TQH_Customer_Intake::tqh_resolve( $unit, $input, $actor, array( $service['id'] ) );
		$choice   = $payload['vehicle'];
		if ( isset( $choice['vehicle_id'] ) ) {
			TQH_Data::tqh_require( 1 === count( $choice ) );
			$vehicle = TQH_Catalog_Definitions::tqh_active( $unit, 'vehicle', TQH_Bookings::tqh_id( $choice['vehicle_id'] ) );
			if ( 'rental' === $service['data']['mode'] ) {
				TQH_Data::tqh_require( 0 === $vehicle['customer_id'] && 'company' === $vehicle['data']['ownership'] && true === $vehicle['data']['rentable'] );
			} else {
				TQH_Data::tqh_require( $customer['id'] === $vehicle['customer_id'] && 'customer' === $vehicle['data']['ownership'] );
			}
		} else {
			TQH_Data::tqh_require( 'rental' !== $service['data']['mode'] && ! array_key_exists( 'id', $choice ) && ! array_key_exists( 'revision', $choice ) && ! array_key_exists( 'customer_id', $choice ) );
			$choice['customer_id'] = $customer['id'];
			$vehicle               = TQH_Vehicles::tqh_save( $unit, $choice, $actor );
		}
		if ( class_exists( 'TQH_Marketing', false ) ) {
			TQH_Marketing::tqh_sync_customer( $unit, $customer );
		}
		return array(
			'customer_id'         => $customer['id'],
			'customer_revision'   => $customer['revision'],
			'vehicle_id'          => $vehicle['id'],
			'vehicle_revision'    => $vehicle['revision'],
			'vehicle_category_id' => $vehicle['parent_id'],
			'service_id'          => $service['id'],
			'service_revision'    => $service['revision'],
		);
	}
}
