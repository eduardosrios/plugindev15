<?php
/**
 * Fixed same-origin public booking HTTP boundaries.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reuses actual domain commands without exposing a public command dispatcher.
 *
 * @since 1.0.0
 */
final class TQH_Public_API {
	/**
	 * Registers one guarded intake handler and the fixed REST routes.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual initialized services.
	 * @return void
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ): void {
		TQH_Public_Visits::tqh_bootstrap( $plugin );
		$plugin->tqh_commands()->tqh_register( 'public.profile', array( 'TQH_Public_Intake', 'tqh_profile' ), array( 'TQH_Bookings', 'tqh_authorize' ) );
		$plugin->tqh_commands()->tqh_register( 'public.intake', array( 'TQH_Public_Intake', 'tqh_save' ), array( 'TQH_Bookings', 'tqh_authorize' ) );
		$plugin->tqh_commands()->tqh_register( 'public.rental.quote', array( 'TQH_Public_Rental', 'tqh_quote' ), array( 'TQH_Rentals', 'tqh_authorize' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'tqh_routes' ) );
	}

	/**
	 * Registers only named booking actions with session-bound permission checks.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_routes(): void {
		register_rest_route(
			'torqueharbor/v1',
			'/public/session',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array( 'TQH_Public_Session', 'tqh_start' ),
			)
		);
		register_rest_route(
			'torqueharbor/v1',
			'/public/private-files',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( 'TQH_Public_Session', 'tqh_permission' ),
				'callback'            => static fn( WP_REST_Request $request ): WP_REST_Response => self::tqh_response( TQH_Private_Files::tqh_upload_for_actor( $request, TQH_Public_Session::tqh_actor() ) ),
			)
		);
		register_rest_route(
			'torqueharbor/v1',
			'/public/private-file-download',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( 'TQH_Public_Session', 'tqh_permission' ),
				'callback'            => array( __CLASS__, 'tqh_download_file' ),
			)
		);
		foreach ( array( 'model', 'fields', 'profile', 'challenge', 'intake', 'slots', 'maps-prepare', 'quote', 'verification-status', 'verification-issue', 'verification-check', 'booking', 'rental', 'rental-quote', 'visits-read', 'visits-preview', 'visits-verification', 'visits-mutate' ) as $action ) {
			register_rest_route(
				'torqueharbor/v1',
				'/public/' . $action,
				array(
					'methods'             => 'POST',
					'permission_callback' => array( 'TQH_Public_Session', 'tqh_permission' ),
					'callback'            => static fn( WP_REST_Request $request ): WP_REST_Response => self::tqh_request( $action, $request ),
				)
			);
		}
	}

	/**
	 * Delivers exact original evidence through the protected public session.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Actual session/CSRF-authorized request.
	 * @return WP_REST_Response Safe refusal; successful binary delivery exits.
	 */
	public static function tqh_download_file( WP_REST_Request $request ): WP_REST_Response {
		try {
			if ( 256 < strlen( $request->get_body() ) || ! $request->is_json_content_type() ) {
				return self::tqh_response( new WP_Error( 'tqh_file_request', __( 'Choose one valid private evidence file.', 'torqueharbor' ), array( 'status' => 400 ) ) );
			}
			$payload = $request->get_json_params();
			TQH_Data::tqh_require( is_array( $payload ) );
			TQH_Bookings::tqh_keys( $payload, array( 'id' ) );
			return self::tqh_response( TQH_Private_Files::tqh_download_for_actor( TQH_Bookings::tqh_id( $payload['id'] ), TQH_Public_Session::tqh_actor() ) );
		} catch ( TQH_Domain_Exception $failure ) {
			return self::tqh_response( $failure->tqh_error() );
		}
	}

	/**
	 * Parses a bounded JSON object and calls the fixed actual domain action.
	 *
	 * @since 1.0.0
	 * @param string          $action Server-selected registered action.
	 * @param WP_REST_Request $request Actual HTTP request.
	 * @return WP_REST_Response No-store result or safe domain error.
	 */
	public static function tqh_request( string $action, WP_REST_Request $request ): WP_REST_Response {
		try {
			if ( 131072 < strlen( $request->get_body() ) || ! $request->is_json_content_type() ) {
				return self::tqh_response( new WP_Error( 'tqh_public_body', __( 'Submit a booking JSON form smaller than 128 KB.', 'torqueharbor' ), array( 'status' => 400 ) ) );
			}
			$payload = $request->get_json_params();
			if ( ! is_array( $payload ) ) {
				return self::tqh_response( new WP_Error( 'tqh_public_body', __( 'Submit a valid booking form.', 'torqueharbor' ), array( 'status' => 400 ) ) );
			}
			$actor = TQH_Public_Session::tqh_actor();
			if ( 'model' === $action ) {
				TQH_Bookings::tqh_keys( $payload, array( 'attributes' ) );
				TQH_Data::tqh_require( is_array( $payload['attributes'] ) );
				$attributes = TQH_Public_Attributes::tqh_normalize( $payload['attributes'] );
				return self::tqh_response( is_wp_error( $attributes ) ? $attributes : TQH_Public_Model::tqh_read( $attributes, $actor ) );
			}
			if ( 'fields' === $action ) {
				return self::tqh_response( TQH_Public_Fields::tqh_render( $payload, $actor ) );
			}
			if ( 'slots' === $action ) {
				TQH_Bookings::tqh_keys( $payload, array( 'selection', 'date' ), array( 'cursor' ) );
				TQH_Data::tqh_require( is_array( $payload['selection'] ) && is_string( $payload['date'] ) && is_string( $payload['cursor'] ?? '' ) );
				return self::tqh_response( TQH_Available_Slots::tqh_find( $payload['selection'], $payload['date'], $actor, $payload['cursor'] ?? '' ) );
			}
			if ( 'maps-prepare' === $action ) {
				TQH_Bookings::tqh_keys( $payload, array( 'action', 'payload' ) );
				TQH_Data::tqh_require( in_array( $payload['action'], array( 'quote', 'rental-quote' ), true ) && is_array( $payload['payload'] ) );
				$prepared = self::tqh_prepare_mobile( $payload['action'], $payload['payload'], $actor );
				return self::tqh_response( $prepared instanceof WP_Error ? $prepared : array( 'payload' => $prepared ) );
			}
			if ( 'challenge' === $action ) {
				return self::tqh_response( TQH_Public_Challenge::tqh_prepare( $payload, $actor ) );
			}
			if ( in_array( $action, array( 'visits-read', 'visits-preview' ), true ) ) {
				return self::tqh_response( TQH_Public_Visits::tqh_request( $action, $payload, $actor, '' ) );
			}
			$key = $request->get_header( 'x-tqh-key' ) ?? '';
			if ( 'verification-status' !== $action && ( ! is_string( $key ) || 1 !== preg_match( '/^[a-zA-Z0-9_-]{16,128}$/D', $key ) ) ) {
				return self::tqh_response( new WP_Error( 'tqh_public_key', __( 'Keep the booking operation reference when retrying this form.', 'torqueharbor' ), array( 'status' => 400 ) ) );
			}
			if ( in_array( $action, array( 'verification-status', 'verification-issue', 'verification-check' ), true ) ) {
				return self::tqh_response( self::tqh_verification( $action, $payload, $actor, $key ) );
			}
			if ( in_array( $action, array( 'intake', 'booking', 'rental', 'visits-mutate' ), true ) ) {
				$proof = $payload['challenge_proof'] ?? null;
				unset( $payload['challenge_proof'] );
				$verified = TQH_Public_Challenge::tqh_verify( $action, $payload, $actor, $key, $proof );
				if ( is_wp_error( $verified ) ) {
					return self::tqh_response( $verified );
				}
			}
			if ( in_array( $action, array( 'visits-verification', 'visits-mutate' ), true ) ) {
				return self::tqh_response( TQH_Public_Visits::tqh_request( $action, $payload, $actor, $key ) );
			}
			if ( 'intake' === $action ) {
				$result = tqh_plugin()->tqh_commands()->tqh_execute( 'public.intake', $payload, $actor, $key );
			} elseif ( 'profile' === $action ) {
				$result = tqh_plugin()->tqh_commands()->tqh_execute( 'public.profile', $payload, $actor, $key );
			} elseif ( 'quote' === $action ) {
				$result = tqh_plugin()->tqh_commands()->tqh_execute( 'quotes.create', $payload, $actor, $key );
			} elseif ( 'booking' === $action ) {
				$result = tqh_plugin()->tqh_commands()->tqh_execute( 'bookings.create', $payload, $actor, $key );
			} elseif ( 'rental-quote' === $action ) {
				$result = tqh_plugin()->tqh_commands()->tqh_execute( 'public.rental.quote', $payload, $actor, $key );
			} elseif ( 'rental' === $action ) {
				$result = tqh_plugin()->tqh_commands()->tqh_execute( 'rentals.create', $payload, $actor, $key );
			} else {
				$result = new WP_Error( 'tqh_public_action', __( 'This booking action is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
			}
			return self::tqh_response( $result );
		} catch ( TQH_Domain_Exception $failure ) {
			return self::tqh_response( $failure->tqh_error() );
		}
	}

	/**
	 * Prepares current mobile address facts outside every command transaction.
	 *
	 * @since 1.0.0
	 * @param string    $action Fixed quote or rental-quote HTTP action.
	 * @param array     $payload Actual typed public form, never prices or actor claims.
	 * @param TQH_Actor $actor Actual session-bound selecting actor.
	 * @return array|WP_Error Original command payload with server-prepared selection.
	 */
	private static function tqh_prepare_mobile( string $action, array $payload, TQH_Actor $actor ): array|WP_Error {
		if ( 'rental-quote' === $action ) {
			$selection = tqh_plugin()->tqh_records()->tqh_snapshot( static fn( TQH_Unit_Of_Work $unit ): array => TQH_Public_Rental::tqh_selection_in_unit( $unit, $payload ) );
			if ( $selection instanceof WP_Error ) {
				return $selection;
			}
		} else {
			TQH_Bookings::tqh_keys( $payload, array( 'selection' ) );
			TQH_Data::tqh_require( is_array( $payload['selection'] ) );
			$selection = $payload['selection'];
		}
		if ( 'mobile' !== ( $selection['fulfillment'] ?? 'shop' ) ) {
			return $payload;
		}
		$prepared = TQH_Quote_Maps::tqh_prepare_selection( $selection, $actor );
		if ( $prepared instanceof WP_Error ) {
			return $prepared;
		}
		$payload['selection'] = $prepared['selection'];
		return $payload;
	}

	/**
	 * Derives verification scope from actual owned identities before quoting.
	 *
	 * A submitted email never selects an account. Service and vehicle ownership
	 * are resolved again in one read snapshot. No arbitrary scope is accepted.
	 *
	 * @since 1.0.0
	 * @param string    $action Fixed verification action.
	 * @param array     $payload Actual customer, vehicle, service and optional code.
	 * @param TQH_Actor $actor Server-established selecting actor.
	 * @param string    $key Stable operation retry key, empty for a status read.
	 * @return array|WP_Error Actual status, queued delivery reference or verified proof.
	 */
	private static function tqh_verification( string $action, array $payload, TQH_Actor $actor, string $key ): array|WP_Error {
		TQH_Bookings::tqh_keys( $payload, array( 'customer_id', 'vehicle_id', 'service_id' ), 'verification-check' === $action ? array( 'code' ) : array() );
		$context = tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $payload, $actor ): array {
				$customer = TQH_Catalog_Definitions::tqh_active( $unit, 'customer', TQH_Bookings::tqh_id( $payload['customer_id'] ) );
				$vehicle  = TQH_Catalog_Definitions::tqh_active( $unit, 'vehicle', TQH_Bookings::tqh_id( $payload['vehicle_id'] ) );
				$service  = TQH_Catalog_Definitions::tqh_active( $unit, 'service', TQH_Bookings::tqh_id( $payload['service_id'] ) );
				TQH_Data::tqh_require( TQH_Catalog::tqh_owns_customer( $customer, $actor ) && TQH_Catalog::tqh_visible( $unit, $service, $actor, array( $customer['id'] ) ) );
				TQH_Data::tqh_require( 'rental' === $service['data']['mode'] ? 0 === $vehicle['customer_id'] && 'company' === $vehicle['data']['ownership'] && true === $vehicle['data']['rentable'] : $customer['id'] === $vehicle['customer_id'] );
				$scope  = TQH_Booking_Policy::tqh_verification_scope( $payload, $actor );
				$policy = TQH_Booking_Policy::tqh_current( $unit );
				return array(
					'customer_id' => $customer['id'],
					'scope'       => $scope,
					'required'    => TQH_Customer_Verification::tqh_required( $unit, $customer, $policy['data']['email_verification'], $scope ),
				);
			}
		);
		if ( is_wp_error( $context ) ) {
			return $context;
		}
		if ( 'verification-status' === $action || ! $context['required'] ) {
			return array( 'required' => $context['required'] );
		}
		if ( 'verification-issue' === $action ) {
			return TQH_Customer_Verification::tqh_issue( $context['customer_id'], $context['scope'], $actor, $key );
		}
		TQH_Data::tqh_require( isset( $payload['code'] ) && is_string( $payload['code'] ) );
		return TQH_Customer_Verification::tqh_verify( $context['customer_id'], $context['scope'], $payload['code'], $actor, $key );
	}

	/**
	 * Prevents personalized discovery, verification and booking response caching.
	 *
	 * @since 1.0.0
	 * @param array|WP_Error $result Actual domain result.
	 * @return WP_REST_Response Safe standard REST response.
	 */
	public static function tqh_response( array|WP_Error $result ): WP_REST_Response {
		if ( is_array( $result ) && is_string( $result['hold_expires_at'] ?? null ) ) {
			$result['display_hold_expires_at'] = TQH_Time::tqh_label( $result['hold_expires_at'], 'UTC' );
		}
		$response = is_wp_error( $result ) ? rest_convert_error_to_response( $result ) : new WP_REST_Response( $result );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}
}
