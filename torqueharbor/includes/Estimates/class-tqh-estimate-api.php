<?php
/**
 * Same-origin estimate verification and decision endpoints.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Uses the actual public session and current ownership rather than posted actors.
 *
 * @since 1.0.0
 */
final class TQH_Estimate_API {
	/**
	 * Registers fixed routes, remaining load-safe without the optional public UI.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_routes(): void {
		foreach ( array( 'read', 'issue-code', 'verify-code', 'decide' ) as $operation ) {
			register_rest_route(
				'torqueharbor/v1',
				'/estimates/(?P<id>[1-9][0-9]*)/' . $operation,
				array(
					'methods'             => 'POST',
					'permission_callback' => array( __CLASS__, 'tqh_permission' ),
					'callback'            => array( __CLASS__, 'tqh_' . str_replace( '-', '_', $operation ) ),
				)
			);
		}
	}

	/**
	 * Requires the real same-origin session and CSRF proof before private access.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Actual request.
	 * @return true|WP_Error Actual permission result.
	 */
	public static function tqh_permission( WP_REST_Request $request ): true|WP_Error {
		if ( ! class_exists( 'TQH_Public_Session' ) ) {
			return new WP_Error( 'tqh_estimate_session_unavailable', __( 'The customer session is unavailable. Contact the service provider.', 'torqueharbor' ), array( 'status' => 503 ) );
		}
		return TQH_Public_Session::tqh_permission( $request );
	}

	/**
	 * Reads an exact positive route ID without numeric truncation.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Actual request.
	 * @return int Actual validated identifier.
	 */
	private static function tqh_id( WP_REST_Request $request ): int {
		$value = $request->get_url_params()['id'] ?? null;
		TQH_Data::tqh_require( is_string( $value ) && 1 === preg_match( '/^[1-9][0-9]{0,17}$/D', $value ) && (string) (int) $value === $value );
		return (int) $value;
	}

	/**
	 * Returns a safe no-cache response, preserving actual domain errors.
	 *
	 * @since 1.0.0
	 * @param array|WP_Error $result Actual result.
	 * @return WP_REST_Response|WP_Error Actual response.
	 */
	private static function tqh_response( array|WP_Error $result ): WP_REST_Response|WP_Error {
		if ( $result instanceof WP_Error ) {
			return $result;
		}
		$response = new WP_REST_Response( $result );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * Loads the actual authorized proposal.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Actual request.
	 * @return WP_REST_Response|WP_Error Current actual proposal.
	 */
	public static function tqh_read( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$result = TQH_Estimates::tqh_get( self::tqh_id( $request ), TQH_Public_Session::tqh_actor() );
			if ( ! $result instanceof WP_Error ) {
				$exponent = TQH_Pricing::tqh_currency_exponent( $result['revision']['currency'] );
				if ( $exponent instanceof WP_Error ) {
					return $exponent; }
				$result['exponent'] = $exponent;
			}
			return self::tqh_response( $result );
		} catch ( TQH_Domain_Exception $error ) {
			return new WP_Error( 'tqh_estimate_request', $error->getMessage(), array( 'status' => 400 ) );
		}
	}

	/**
	 * Issues a real per-revision verification intent through the D02 facade.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Actual request.
	 * @return WP_REST_Response|WP_Error Actual queued verification reference.
	 */
	public static function tqh_issue_code( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::tqh_verification( $request, false );
	}

	/**
	 * Verifies the entered code without accepting a client-chosen customer/scope.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Actual request.
	 * @return WP_REST_Response|WP_Error Actual committed verification result.
	 */
	public static function tqh_verify_code( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::tqh_verification( $request, true );
	}

	/**
	 * Dispatches only the fixed real issue/verify operation outside transactions.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Actual request.
	 * @param bool            $verify Whether an entered code is being verified.
	 * @return WP_REST_Response|WP_Error Actual result.
	 */
	private static function tqh_verification( WP_REST_Request $request, bool $verify ): WP_REST_Response|WP_Error {
		try {
			$actor    = TQH_Public_Session::tqh_actor();
			$proposal = TQH_Estimates::tqh_get( self::tqh_id( $request ), $actor );
			if ( $proposal instanceof WP_Error ) {
				return $proposal;
			}
			$raw = $request->get_json_params();
			TQH_Data::tqh_require( is_array( $raw ) && 'issued' === $proposal['revision']['status'] && $proposal['estimate']['data']['current_revision_id'] === $proposal['revision']['id'] );
			TQH_Work_Order_Values::tqh_shape( $raw, $verify ? array( 'code' ) : array() );
			$key = $request->get_header( 'x-tqh-idempotency-key' );
			TQH_Data::tqh_require( 1 === preg_match( '/^[A-Za-z0-9_-]{16,128}$/D', $key ) );
			$result = $verify ? TQH_Customer_Verification::tqh_verify( $proposal['customer_id'], $proposal['scope'], $raw['code'], $actor, $key ) : TQH_Customer_Verification::tqh_issue( $proposal['customer_id'], $proposal['scope'], $actor, $key );
			return self::tqh_response( $result );
		} catch ( TQH_Domain_Exception $error ) {
			return new WP_Error( 'tqh_estimate_verification', $error->getMessage(), array( 'status' => 400 ) );
		}
	}

	/**
	 * Captures the real owner/session actor and dispatches the fixed decision.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Actual request.
	 * @return WP_REST_Response|WP_Error Actual persisted decision.
	 */
	public static function tqh_decide( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$raw = $request->get_json_params();
			TQH_Data::tqh_require( is_array( $raw ) );
			TQH_Work_Order_Values::tqh_shape( $raw, array( 'revision', 'decision', 'agreement_revision', 'accepted', 'note' ) );
			$key = $request->get_header( 'x-tqh-idempotency-key' );
			TQH_Data::tqh_require( 1 === preg_match( '/^[A-Za-z0-9_-]{16,128}$/D', $key ) );
			$raw['revision_id'] = self::tqh_id( $request );
			$result             = tqh_plugin()->tqh_commands()->tqh_execute( 'estimates.decide', $raw, TQH_Public_Session::tqh_actor(), $key );
			if ( $result instanceof WP_Error ) {
				return $result;
			}
			return self::tqh_response(
				array(
					'decision'    => $result['revision']['status'],
					'revision_id' => $result['revision']['id'],
					'revision'    => $result['revision']['revision'],
				)
			);
		} catch ( TQH_Domain_Exception $error ) {
			return new WP_Error( 'tqh_estimate_decision', $error->getMessage(), array( 'status' => 400 ) );
		}
	}
}
