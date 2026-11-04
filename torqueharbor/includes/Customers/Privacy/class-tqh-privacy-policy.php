<?php
/**
 * Explicit personal-data projections and conservative retention decisions.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps ownership proof separate from an entered, unverified email address.
 *
 * @since 1.0.0
 */
final class TQH_Privacy_Policy {

	/**
	 * Checks current account ownership or an unchanged verified contact.
	 *
	 * @since 1.0.0
	 * @param array  $customer Current customer record.
	 * @param string $email Confirmed request email, never an ownership claim from a profile form.
	 * @param int    $account_id Account resolved by WordPress from that exact email, or zero.
	 * @return bool Whether this request may include the customer.
	 */
	public static function tqh_matches( array $customer, $email, $account_id ) {
		if ( 0 < $account_id && $account_id === $customer['owner_id'] ) {
			return true;
		}
		$data = $customer['data'];
		if ( ! isset( $data['name'], $data['email'], $data['email_verified'], $data['email_verified_contact_digest'] ) || true !== $data['email_verified'] || ! is_string( $data['email_verified_contact_digest'] ) || ! is_string( $data['email'] ) || 0 !== strcasecmp( $email, $data['email'] ) ) {
			return false;
		}
		$digest = hash(
			'sha256',
			TQH_Data::tqh_json(
				array(
					'name'  => $data['name'],
					'email' => $data['email'],
					'phone' => $data['phone'] ?? '',
				)
			)
		);
		return hash_equals( $digest, $data['email_verified_contact_digest'] );
	}

	/**
	 * Removes authentication, storage and staff-only material from a personal export.
	 *
	 * @since 1.0.0
	 * @param array $values Stored personal-data structure.
	 * @return array Data without secret locators, access hashes or private staff notes.
	 */
	public static function tqh_export_values( array $values ) {
		if ( null !== TQH_Command_Bus::tqh_receipt_subjects( $values ) ) {
			if ( true === ( $values['tqh_receipt_v1']['redacted'] ?? false ) ) {
				return array( 'redacted' => true );
			}
			return self::tqh_export_values( TQH_Data::tqh_decode( $values['tqh_receipt_v1']['value_json'] ) );
		}
		$account_fields = array(
			'access_profile'    => array( 'display_name', 'timezone' ),
			'external_identity' => array( 'provider', 'app_id' ),
			'identity_intent'   => array( 'mode' ),
			'access_permission' => array( 'grants', 'requested_at', 'observed_at' ),
		);
		if ( isset( $values['type'], $values['data'] ) && is_string( $values['type'] ) && isset( $account_fields[ $values['type'] ] ) && is_array( $values['data'] ) ) {
			$values['data'] = array_intersect_key( $values['data'], array_fill_keys( $account_fields[ $values['type'] ], true ) );
		}
		$result = array();
		foreach ( $values as $key => $value ) {
			if ( is_string( $key ) && ( in_array( $key, array( 'storage_id', 'code', 'token', 'api_key', 'secret', 'password', 'nonce', 'intake_fingerprint', 'customer_ids', 'notes', 'staff_notes', 'reference', 'actor_identity', 'command_identity', 'account' ), true ) || preg_match( '/_(?:secret|token|hash|digest|nonce|fingerprint|url)$/D', $key ) ) ) {
				continue;
			}
			$result[ $key ] = is_array( $value ) ? self::tqh_export_values( $value ) : $value;
		}
		return $result;
	}

	/**
	 * Chooses safe anonymization or explicit retention for a current linked record.
	 *
	 * Financial facts and issued snapshots are never rewritten here. Unfinished
	 * operations and unfamiliar domain records remain visible for manual review.
	 *
	 * @since 1.0.0
	 * @param array $record Current linked record.
	 * @param bool  $financial Whether immutable ledger entries or documents reference it.
	 * @return string erase, file, skip, minimize or retain.
	 */
	public static function tqh_disposition( array $record, $financial ) {
		if ( in_array( $record['type'], array( 'privacy_erasure', 'privacy_file_cleanup' ), true ) ) {
			return 'skip';
		}
		if ( $financial || in_array( $record['type'], array( 'financial_account', 'payment', 'payment_attempt', 'refund', 'security_hold', 'invoice', 'estimate_approval', 'agreement', 'voucher_spend', 'voucher_restore', 'coupon_redemption', 'wc_binding', 'marketing_contact', 'marketing_attempt' ), true ) ) {
			return 'retain';
		}
		if ( in_array( $record['type'], array( 'voucher', 'loyalty_reward' ), true ) ) {
			return 'minimize';
		}
		if ( 'private_file' === $record['type'] ) {
			return 'agreement' === $record['code'] ? 'retain' : 'file';
		}
		if ( in_array( $record['type'], array( 'vehicle', 'vehicle_reading', 'customer_verification', 'lead', 'driver_intake', 'booking_intake', 'customer_intake', 'access_link', 'feedback_request', 'fleet_terms', 'coupon' ), true ) ) {
			return 'erase';
		}
		return in_array( $record['status'], array( 'completed', 'returned', 'closed', 'canceled', 'cancelled', 'expired', 'anonymized', 'erased' ), true ) ? 'erase' : 'retain';
	}

	/**
	 * Identifies account-only data using a confirmed native account identity.
	 *
	 * @since 1.0.0
	 * @param array $record Actual current record.
	 * @param int   $account_id Exact WordPress account of the confirmed native request.
	 * @return bool Whether this record belongs to that account independently of a customer.
	 */
	public static function tqh_account_owned( array $record, int $account_id ): bool {
		return 0 < $account_id && $record['owner_id'] === $account_id && 0 === $record['customer_id'] && in_array( $record['type'], array( 'access_profile', 'external_identity', 'identity_intent', 'access_permission' ), true );
	}

	/**
	 * Minimizes mutable retained identities without breaking financial or reward deduplication.
	 *
	 * @since 1.0.0
	 * @param array $record Actual voucher or earned reward.
	 * @return array Exact minimal values; immutable columns and subject links stay unchanged.
	 */
	public static function tqh_retained_values( array $record ): array {
		$keys                     = 'voucher' === $record['type'] ? array( 'balance_minor' ) : array( 'ordinal', 'policy_revision', 'coupon_id', 'trigger_booking_id', 'issued_at' );
		$data                     = array_intersect_key( $record['data'], array_fill_keys( $keys, true ) );
		$data['privacy_redacted'] = true;
		return array(
			'id'       => $record['id'],
			'owner_id' => 0,
			'label'    => TQH_Guarded_Messages::tqh_get( 'Anonymized retained record', 'torqueharbor' ),
			'status'   => 'archived',
			'archived' => 1,
			'data'     => $data,
		);
	}

	/**
	 * Keeps non-personal vehicle facts while removing arbitrary free text and identifiers.
	 *
	 * @since 1.0.0
	 * @param array $record Current record selected for anonymization.
	 * @return array Minimal retained operational data and an explicit redaction marker.
	 */
	public static function tqh_anonymized_data( array $record ) {
		$keys = 'vehicle' === $record['type'] ? array( 'make', 'model', 'year', 'category_id', 'ownership', 'odometer_unit' ) : array();
		if ( 'vehicle_reading' === $record['type'] ) {
			$keys = array( 'unit', 'scale' );
		}
		$data                     = array_intersect_key( $record['data'], array_fill_keys( $keys, true ) );
		$data['privacy_redacted'] = true;
		return $data;
	}
}
