<?php
/**
 * Bounded domain serialization and validation.
 *
 * @package TorqueHarbor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Validates values shared by the persistence contracts.
 *
 * @since 1.0.0
 */
final class TQH_Data {
	/**
	 * Rejects invalid input with a safe explanation.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $valid Whether the required condition holds.
	 * @throws TQH_Domain_Exception When validation fails.
	 */
	public static function tqh_require( $valid ) {
		if ( ! $valid ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_invalid_input', TQH_Guarded_Messages::tqh_get( 'The supplied values are invalid.', 'torqueharbor' ) );
		}
	}

	/**
	 * Validates an internal bounded identifier.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Candidate identifier.
	 * @param int   $maximum Optional. Maximum byte length. Default 80.
	 * @return string Validated identifier.
	 */
	public static function tqh_key( $value, $maximum = 80 ) {
		self::tqh_require( is_string( $value ) && 0 < strlen( $value ) && strlen( $value ) <= $maximum && 1 === preg_match( '/^[a-zA-Z0-9_.:-]+$/D', $value ) );
		return $value;
	}

	/**
	 * Encodes JSON without accepting objects or nonfinite values.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value JSON-compatible value.
	 * @return string Deterministic JSON representation.
	 */
	public static function tqh_json( $value ) {
		$value = self::tqh_normalize( $value );
		$json  = wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION );
		self::tqh_require( is_string( $json ) && 1048576 >= strlen( $json ) );
		return $json;
	}

	/**
	 * Normalizes associative keys while preserving list order.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value JSON-compatible value.
	 * @param int   $depth Optional. Current nesting depth. Default 0.
	 * @return mixed Normalized value.
	 */
	private static function tqh_normalize( $value, $depth = 0 ) {
		self::tqh_require( 32 >= $depth && ( null === $value || is_scalar( $value ) || is_array( $value ) ) );
		self::tqh_require( ! is_float( $value ) || is_finite( $value ) );
		self::tqh_require( ! is_string( $value ) || 1 === preg_match( '//u', $value ) );
		if ( is_array( $value ) ) {
			if ( ! array_is_list( $value ) ) {
				ksort( $value, SORT_STRING );
			}
			foreach ( $value as $key => $item ) {
				self::tqh_require( ! is_string( $key ) || 1 === preg_match( '//u', $key ) );
				$value[ $key ] = self::tqh_normalize( $item, $depth + 1 );
			}
		}
		return $value;
	}

	/**
	 * Decodes a stored JSON array without unserializing PHP objects.
	 *
	 * @since 1.0.0
	 *
	 * @param string $json Stored JSON.
	 * @return array Decoded data.
	 * @throws TQH_Domain_Exception When stored data is malformed.
	 */
	public static function tqh_decode( $json ) {
		$value = json_decode( $json, true, 32 );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $value ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_invalid_storage', TQH_Guarded_Messages::tqh_get( 'A stored record could not be read safely.', 'torqueharbor' ) );
		}
		return $value;
	}

	/**
	 * Validates an optional UTC database timestamp.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Timestamp or null.
	 * @return string|null Valid timestamp or null.
	 */
	public static function tqh_date( $value ) {
		if ( null === $value ) {
			return null;
		}
		self::tqh_require( is_string( $value ) );
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new DateTimeZone( 'UTC' ) );
		self::tqh_require( false !== $date && $date->format( 'Y-m-d H:i:s' ) === $value );
		return $value;
	}
}
