<?php
/**
 * Customer resolution for an already authorized guarded booking/intake operation.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates explicit identities without treating an entered email as account ownership.
 *
 * @since 1.0.0
 */
final class TQH_Customer_Intake {
	/**
	 * Resolves one current owned profile or creates one new unverified identity.
	 *
	 * This internal helper has no independent HTTP route or registered command.
	 * The enclosing domain operation verifies its form/token and availability,
	 * then calls this helper in the same guarded transaction. Entered details
	 * never select an existing profile by email. Per-booking answers do not
	 * belong in the profile payload.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded business operation.
	 * @param array            $input Either customer_id alone or a new profile object.
	 * @param TQH_Actor        $actor Actual user or server-verified public form identity.
	 * @param array            $service_ids Optional. Actual enclosing operation services. Default empty.
	 * @return array Explicit owned or newly created customer record.
	 * @throws TQH_Domain_Exception When the submitted identity or ownership is invalid.
	 */
	public static function tqh_resolve( TQH_Unit_Of_Work $unit, array $input, TQH_Actor $actor, array $service_ids = array() ) {
		if ( array_diff( array_keys( $input ), array( 'customer_id', 'profile' ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_intake_identity', TQH_Guarded_Messages::tqh_get( 'Choose an existing profile or enter one new customer profile.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$context = $actor->tqh_context();
		$public  = 'public' === $actor->tqh_kind() && isset( $context['fingerprint'] ) && is_string( $context['fingerprint'] ) && '' !== $context['fingerprint'];
		$manager = $actor->tqh_can( 'tqh_manage_customers' );
		if ( ! $manager && 0 >= $actor->tqh_user_id() && ! $public ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_intake_actor', TQH_Guarded_Messages::tqh_get( 'Restart the customer form before continuing.', 'torqueharbor' ), array( 'status' => 403 ) );
		}
		$id = TQH_Customers::tqh_optional_id( $input, 'customer_id' );
		if ( 0 < $id ) {
			if ( array_key_exists( 'profile', $input ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_intake_profile_update', TQH_Guarded_Messages::tqh_get( 'Save profile changes separately before selecting this customer.', 'torqueharbor' ), array( 'status' => 400 ) );
			}
			$customer  = $unit->tqh_get_record( 'customer', $id );
			$owns      = null !== $customer && 0 < $actor->tqh_user_id() && $actor->tqh_user_id() === $customer['owner_id'];
			$owns_form = $public && null !== $customer && 0 === $customer['owner_id'] && isset( $customer['data']['intake_fingerprint'] ) && is_string( $customer['data']['intake_fingerprint'] ) && hash_equals( $customer['data']['intake_fingerprint'], $context['fingerprint'] );
			if ( null === $customer || 1 === $customer['archived'] || ( ! $manager && ! $owns && ! $owns_form ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_intake_customer', TQH_Guarded_Messages::tqh_get( 'The selected customer profile is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
			}
			return $customer;
		}
		if ( ! isset( $input['profile'] ) || ! is_array( $input['profile'] ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_intake_profile', TQH_Guarded_Messages::tqh_get( 'Enter a new customer profile.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$profile = $input['profile'];
		if ( array_diff( array_keys( $profile ), array( 'name', 'email', 'phone', 'company', 'billing_address', 'consent_marketing', 'custom_fields' ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_intake_field', TQH_Guarded_Messages::tqh_get( 'The customer profile contains an unsupported field.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$data = array(
			'email_verified'    => false,
			'consent_marketing' => false,
		);
		foreach ( array(
			'name'            => 200,
			'email'           => 254,
			'phone'           => 64,
			'company'         => 200,
			'billing_address' => 2000,
		) as $field => $limit ) {
			if ( array_key_exists( $field, $profile ) ) {
				$data[ $field ] = TQH_Customers::tqh_text( $profile[ $field ], $limit, 'billing_address' === $field );
			}
		}
		if ( ! isset( $data['name'], $data['email'] ) || '' === $data['name'] || ! TQH_Guarded_Text::tqh_email( $data['email'] ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_intake_contact', TQH_Guarded_Messages::tqh_get( 'Enter a customer name and a valid email address.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		if ( array_key_exists( 'consent_marketing', $profile ) ) {
			if ( ! is_bool( $profile['consent_marketing'] ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_intake_consent', TQH_Guarded_Messages::tqh_get( 'Choose a valid marketing consent value.', 'torqueharbor' ), array( 'status' => 400 ) );
			}
			$data['consent_marketing'] = $profile['consent_marketing'];
		}
		if ( array_key_exists( 'custom_fields', $profile ) ) {
			TQH_Data::tqh_require( is_array( $profile['custom_fields'] ) );
			$validated             = TQH_Fields::tqh_validate( $unit, 'profile', $service_ids, $profile['custom_fields'], array(), $actor, 0 );
			$data['custom_fields'] = $validated['values'];
		}
		if ( $public ) {
			$data['intake_fingerprint'] = $context['fingerprint'];
		}
		$saved = $unit->tqh_save_record(
			'customer',
			array(
				'owner_id' => $manager ? 0 : $actor->tqh_user_id(),
				'label'    => $data['name'],
				'status'   => 'active',
				'data'     => $data,
			)
		);
		$unit->tqh_enqueue(
			'customer.changed',
			array(
				'customer_id' => $saved['id'],
				'revision'    => $saved['revision'],
			),
			'customer:' . $saved['id'] . ':' . $saved['revision']
		);
		return $saved;
	}
}
