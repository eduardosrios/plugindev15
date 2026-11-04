<?php
/**
 * Same-origin customer sessions for public booking forms.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Establishes an opaque guest identity without matching email addresses.
 *
 * @since 1.0.0
 */
final class TQH_Public_Session {
	/**
	 * Uses a host-only cookie and an explicit same-origin request boundary.
	 *
	 * The signed random token remains HttpOnly. Its one-way fingerprint is the
	 * only identity passed into domain records. The separate CSRF value is
	 * returned only to same-origin JavaScript, never embedded in shared pages.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Actual public request.
	 * @return WP_REST_Response|WP_Error Session context or a safe refusal.
	 */
	public static function tqh_start( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$allowed = self::tqh_origin( $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		if ( '1' !== $request->get_header( 'x-tqh-session' ) ) {
			return new WP_Error( 'tqh_session_header', __( 'Start booking from the service provider website.', 'torqueharbor' ), array( 'status' => 403 ) );
		}
		$token = self::tqh_cookie();
		if ( '' === $token ) {
			if ( headers_sent() ) {
				return new WP_Error( 'tqh_session_headers', __( 'The booking session could not start. Reload this page.', 'torqueharbor' ), array( 'status' => 503 ) );
			}
			$body  = bin2hex( random_bytes( 32 ) ) . '.' . ( time() + 7200 );
			$token = $body . '.' . hash_hmac( 'sha256', $body, wp_salt( 'auth' ) );
			$sent  = setcookie(
				'tqh_booking_session',
				$token,
				array(
					'expires'  => time() + 7200,
					'path'     => self::tqh_path(),
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Lax',
				)
			);
			if ( ! $sent ) {
				return new WP_Error( 'tqh_session_cookie', __( 'Allow cookies to start your booking session.', 'torqueharbor' ), array( 'status' => 503 ) );
			}
		}
		$response = new WP_REST_Response(
			array(
				'csrf'         => self::tqh_csrf( $token ),
				'expires_at'   => (int) explode( '.', $token )[1],
				'signed_in'    => is_user_logged_in(),
				'rest_nonce'   => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
				'session_only' => ! is_user_logged_in(),
			)
		);
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * Verifies origin and the session-bound CSRF value before a private request.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Actual request.
	 * @return true|WP_Error Permission result.
	 */
	public static function tqh_permission( WP_REST_Request $request ): true|WP_Error {
		$allowed = self::tqh_origin( $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$token = self::tqh_cookie();
		$csrf  = $request->get_header( 'x-tqh-csrf' );
		if ( '' === $token || ! is_string( $csrf ) || ! hash_equals( self::tqh_csrf( $token ), $csrf ) ) {
			return new WP_Error( 'tqh_session_expired', __( 'Your booking session expired. Reload this page before continuing.', 'torqueharbor' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Captures the actual account or verified guest fingerprint outside a unit.
	 *
	 * @since 1.0.0
	 * @return TQH_Actor Actual trusted reader.
	 */
	public static function tqh_actor(): TQH_Actor {
		if ( is_user_logged_in() ) {
			return TQH_Actor::tqh_current_user();
		}
		$token = self::tqh_cookie();
		return TQH_Actor::tqh_public( '' === $token ? '' : hash( 'sha256', $token ) );
	}

	/**
	 * Checks the actual request origin against the current REST origin.
	 *
	 * A custom request header prevents cross-site form submission. Browsers that
	 * omit Origin must supply the exact same origin through Referer; an absent
	 * provenance is refused. No wildcard or suffix domain comparison is used.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Actual request.
	 * @return true|WP_Error Origin decision.
	 */
	public static function tqh_origin( WP_REST_Request $request ): true|WP_Error {
		$source = $request->get_header( 'origin' );
		if ( ! is_string( $source ) || '' === $source ) {
			$source = $request->get_header( 'referer' );
		}
		$source   = is_string( $source ) ? $source : '';
		$expected = self::tqh_url_origin( rest_url() );
		$actual   = self::tqh_url_origin( $source );
		$fetch    = $request->get_header( 'sec-fetch-site' );
		$fetch    = is_string( $fetch ) ? $fetch : '';
		if ( '' === $actual || $expected !== $actual || ( '' !== $fetch && 'same-origin' !== $fetch && 'none' !== $fetch ) ) {
			return new WP_Error( 'tqh_session_origin', __( 'Continue booking on the service provider website.', 'torqueharbor' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Resolves an exact scheme, host and effective port.
	 *
	 * @since 1.0.0
	 * @param string $url Actual URL.
	 * @return string Canonical origin or empty for unsupported URLs.
	 */
	private static function tqh_url_origin( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}
		$scheme = strtolower( $parts['scheme'] );
		$port   = $parts['port'] ?? ( 'https' === $scheme ? 443 : 80 );
		return $scheme . '://' . strtolower( $parts['host'] ) . ':' . $port;
	}

	/**
	 * Restricts the host-only cookie to the installation path.
	 *
	 * @since 1.0.0
	 * @return string Absolute cookie path.
	 */
	private static function tqh_path(): string {
		$path = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		return is_string( $path ) && str_starts_with( $path, '/' ) ? $path : '/';
	}

	/**
	 * Accepts only a current, correctly signed opaque session token.
	 *
	 * @since 1.0.0
	 * @return string Verified token or empty.
	 */
	private static function tqh_cookie(): string {
		$token = isset( $_COOKIE['tqh_booking_session'] ) && is_string( $_COOKIE['tqh_booking_session'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['tqh_booking_session'] ) ) : '';
		if ( 1 !== preg_match( '/^([a-f0-9]{64})\.([0-9]{10})\.([a-f0-9]{64})$/D', $token, $parts ) ) {
			return '';
		}
		$expires = (int) $parts[2];
		if ( time() >= $expires || time() + 7200 < $expires || ! hash_equals( hash_hmac( 'sha256', $parts[1] . '.' . $parts[2], wp_salt( 'auth' ) ), $parts[3] ) ) {
			return '';
		}
		return $token;
	}

	/**
	 * Derives the public CSRF value without revealing the HttpOnly token.
	 *
	 * @since 1.0.0
	 * @param string $token Verified session token.
	 * @return string Session-specific request proof.
	 */
	private static function tqh_csrf( string $token ): string {
		return hash_hmac( 'sha256', 'tqh_public_csrf:' . $token, wp_salt( 'nonce' ) );
	}
}
