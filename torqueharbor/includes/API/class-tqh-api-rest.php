<?php
/**
 * Bearer-only installation-owned REST transport.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps transport authorization distinct from real domain authorization.
 *
 * @since 1.0.0
 */
final class TQH_API_REST {

	/**
	 * Registers two fixed envelopes with no arbitrary command route.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_register(): void {
		foreach ( array( 'read', 'write' ) as $kind ) {
			register_rest_route(
				'torqueharbor/v1',
				'/local/' . $kind,
				array(
					'methods'             => 'POST',
					'permission_callback' => array( __CLASS__, 'tqh_permission' ),
					'callback'            => 'read' === $kind ? array( __CLASS__, 'tqh_read' ) : array( __CLASS__, 'tqh_write' ),
				)
			);
		}
	}

	/**
	 * Authenticates only a strict Authorization bearer header.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Current request.
	 * @return TQH_Actor|WP_Error Actual current scoped actor or refusal.
	 */
	public static function tqh_actor( WP_REST_Request $request ): TQH_Actor|WP_Error {
		$header = $request->get_header( 'authorization' );
		if ( ! is_string( $header ) || 1 !== preg_match( '/^Bearer (tqh_[a-f0-9]{32}_[a-f0-9]{64})$/D', $header, $match ) ) {
			return new WP_Error( 'tqh_api_auth', __( 'A valid local bearer credential is required.', 'torqueharbor' ), array( 'status' => 401 ) );
		}
		return TQH_API_Credentials::tqh_authenticate( $match[1] );
	}

	/**
	 * Checks transport credentials without substituting for current unit guards.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Current request.
	 * @return bool|WP_Error Authentication result.
	 */
	public static function tqh_permission( WP_REST_Request $request ): bool|WP_Error {
		$actor = self::tqh_actor( $request );
		return $actor instanceof WP_Error ? $actor : true;
	}

	/**
	 * Dispatches one exact read envelope.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Current authenticated request.
	 * @return WP_REST_Response|WP_Error Actual safe read result.
	 */
	public static function tqh_read( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::tqh_dispatch( $request, false );
	}

	/**
	 * Dispatches one exact write envelope.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Current authenticated request.
	 * @return WP_REST_Response|WP_Error Actual domain command result.
	 */
	public static function tqh_write( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::tqh_dispatch( $request, true );
	}

	/**
	 * Validates the envelope and disables response caching.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Current request.
	 * @param bool            $write Whether an exact idempotency key is required.
	 * @return WP_REST_Response|WP_Error Current operation result.
	 */
	private static function tqh_dispatch( WP_REST_Request $request, bool $write ): WP_REST_Response|WP_Error {
		$actor = self::tqh_actor( $request );
		if ( $actor instanceof WP_Error ) {
			return $actor;
		}
		$input = $request->get_json_params();
		if ( 1048576 < strlen( $request->get_body() ) || ! is_array( $input ) || ! is_string( $input['operation'] ?? null ) || ! is_array( $input['input'] ?? null ) || array_diff( array_keys( $input ), $write ? array( 'operation', 'input', 'key' ) : array( 'operation', 'input' ) ) || ( $write && ( ! is_string( $input['key'] ?? null ) || 1 !== preg_match( '/^[A-Za-z0-9._:-]{16,128}$/D', $input['key'] ) ) ) ) {
			return new WP_Error( 'tqh_api_input', __( 'Use the exact typed local operation envelope.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$result = $write ? TQH_Local_API::tqh_write( $input['operation'], $input['input'], $actor, $input['key'] ) : TQH_Local_API::tqh_read( $input['operation'], $input['input'], $actor );
		if ( $result instanceof WP_Error ) {
			return $result;
		}
		$response = new WP_REST_Response( $result );
		$response->header( 'Cache-Control', 'no-store, private' );
		$response->header( 'Referrer-Policy', 'no-referrer' );
		return $response;
	}
}
