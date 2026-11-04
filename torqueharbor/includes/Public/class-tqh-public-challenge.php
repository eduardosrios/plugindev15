<?php
/**
 * Command-bound security challenge proofs for safe mutation retries.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Verifies provider tokens once before guarded work and binds the exact retry.
 *
 * @since 1.0.0
 */
final class TQH_Public_Challenge {
	/**
	 * Exchanges the one-use provider result for a short exact-operation proof.
	 *
	 * This runs outside every domain unit. An unchanged command may retry with
	 * the same key and proof; another command, payload, session or key cannot
	 * reuse it. Provider-disabled behavior is evaluated by the real D18 helper.
	 *
	 * @since 1.0.0
	 * @param array     $input Strict action, payload, key and provider token.
	 * @param TQH_Actor $actor Actual session or account actor.
	 * @return array|WP_Error Short-lived proof or actual verification failure.
	 */
	public static function tqh_prepare( array $input, TQH_Actor $actor ): array|WP_Error {
		TQH_Bookings::tqh_keys( $input, array( 'action', 'payload', 'key', 'token' ) );
		TQH_Data::tqh_require( in_array( $input['action'], array( 'intake', 'booking', 'rental', 'visits-mutate' ), true ) && is_array( $input['payload'] ) && is_string( $input['key'] ) && 1 === preg_match( '/^[a-zA-Z0-9_-]{16,128}$/D', $input['key'] ) && is_string( $input['token'] ) && 8192 >= strlen( $input['token'] ) );
		if ( ! function_exists( 'tqh_antispam_verify' ) ) {
			return new WP_Error( 'tqh_public_security', __( 'Booking security services are temporarily unavailable. Try again shortly.', 'torqueharbor' ), array( 'status' => 503 ) );
		}
		$result = tqh_antispam_verify( $input['token'], 'tqh_booking' );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$expires = time() + 120;
		$body    = $expires . '.' . self::tqh_digest( $input['action'], $input['payload'], $actor, $input['key'] );
		return array(
			'proof'      => $body . '.' . hash_hmac( 'sha256', $body, wp_salt( 'auth' ) ),
			'expires_at' => $expires,
		);
	}

	/**
	 * Checks only the signed command binding, with no provider effect or hook.
	 *
	 * @since 1.0.0
	 * @param string    $action Fixed actual mutation.
	 * @param array     $payload Exact typed payload without the proof.
	 * @param TQH_Actor $actor Actual current identity.
	 * @param string    $key Stable mutation retry identity.
	 * @param mixed     $proof Previously prepared proof.
	 * @return true|WP_Error Whether this exact mutation is verified.
	 */
	public static function tqh_verify( string $action, array $payload, TQH_Actor $actor, string $key, mixed $proof ): true|WP_Error {
		if ( ! is_string( $proof ) || 1 !== preg_match( '/^([0-9]{10})\.([a-f0-9]{64})\.([a-f0-9]{64})$/D', $proof, $parts ) ) {
			return self::tqh_error();
		}
		$expires = (int) $parts[1];
		$body    = $parts[1] . '.' . $parts[2];
		if ( time() >= $expires || time() + 120 < $expires || ! hash_equals( self::tqh_digest( $action, $payload, $actor, $key ), $parts[2] ) || ! hash_equals( hash_hmac( 'sha256', $body, wp_salt( 'auth' ) ), $parts[3] ) ) {
			return self::tqh_error();
		}
		return true;
	}

	/**
	 * Binds the operation to the exact ordered JSON sent to the domain adapter.
	 *
	 * @since 1.0.0
	 * @param string    $action Fixed intake, booking or rental operation.
	 * @param array     $payload Exact typed mutation values.
	 * @param TQH_Actor $actor Actual established identity.
	 * @param string    $key Stable mutation key.
	 * @return string SHA-256 operation digest.
	 */
	private static function tqh_digest( string $action, array $payload, TQH_Actor $actor, string $key ): string {
		return hash( 'sha256', TQH_Data::tqh_json( array( $action, $payload, $actor->tqh_identity(), $key ) ) );
	}

	/**
	 * Returns a safe recoverable verification refusal.
	 *
	 * @since 1.0.0
	 * @return WP_Error Explicit expired or mismatched proof.
	 */
	private static function tqh_error(): WP_Error {
		return new WP_Error( 'tqh_public_challenge', __( 'Complete the booking security check again, keeping the same operation reference when retrying.', 'torqueharbor' ), array( 'status' => 403 ) );
	}
}
