<?php
/**
 * Direct current Google Geocoding v4 and Routes v2 request construction.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Returns an actionable safe failure without personal data, keys or provider bodies.
 *
 * @since 1.0.0
 * @param string $reason Fixed internal reason.
 * @return WP_Error Safe failure for use outside transactions only.
 */
function tqh_maps_error( string $reason ): WP_Error {
	return new WP_Error( 'tqh_maps_' . $reason, TQH_Guarded_Messages::tqh_get( 'The address or travel calculation could not be confirmed. Check the address or use the manual booking process.', 'torqueharbor' ) );
}

/**
 * Makes a bounded fixed-endpoint request outside a guarded transaction.
 *
 * @since 1.0.0
 * @param string     $url Internally constructed fixed Google endpoint.
 * @param array      $config Current validated installation account.
 * @param string     $mask Fixed minimal response field mask.
 * @param array|null $body Optional. Actual route request. Default null uses GET.
 * @return array|WP_Error Actual decoded response, never fabricated provider facts.
 */
function tqh_maps_request( string $url, array $config, string $mask, ?array $body = null ) {
	if ( empty( $config['enabled'] ) || tqh_maps_status( $config )['missing'] || tqh_maps_validate_config( $config ) instanceof WP_Error ) {
		return tqh_maps_error( 'setup' );
	}
	$geocode = 'https://geocode.googleapis.com/v4/geocode/address/';
	$route   = 'https://routes.googleapis.com/directions/v2:computeRoutes';
	if ( 16384 < strlen( $url ) || ( null === $body ? ! str_starts_with( $url, $geocode ) || ! in_array( $mask, array( 'results.placeId,results.location,results.granularity' ), true ) : $route !== $url || 'routes.distanceMeters,routes.duration' !== $mask ) ) {
		return tqh_maps_error( 'endpoint' );
	}
	$args = array(
		'method'              => null === $body ? 'GET' : 'POST',
		'timeout'             => 12,
		'redirection'         => 0,
		'sslverify'           => true,
		'reject_unsafe_urls'  => true,
		'limit_response_size' => 65536,
		'headers'             => array(
			'X-Goog-Api-Key'   => $config['server_key'],
			'X-Goog-FieldMask' => $mask,
			'Accept'           => 'application/json',
		),
	);
	if ( null !== $body ) {
		$args['headers']['Content-Type'] = 'application/json';
		$args['body']                    = TQH_Data::tqh_json( $body );
	}
	$response = wp_remote_request( $url, $args );
	if ( $response instanceof WP_Error || 200 !== wp_remote_retrieve_response_code( $response ) ) {
		return tqh_maps_error( 'provider_unavailable' );
	}
	$raw = wp_remote_retrieve_body( $response );
	if ( ! is_string( $raw ) || 65536 <= strlen( $raw ) ) {
		return tqh_maps_error( 'provider_response' );
	}
	$value = json_decode( $raw, true, 32 );
	return JSON_ERROR_NONE === json_last_error() && is_array( $value ) && ! isset( $value['error'] ) ? $value : tqh_maps_error( 'provider_response' );
}

/**
 * Resolves one precise address without persisting provider address or coordinates.
 *
 * @since 1.0.0
 * @param string $address Current user-entered manual address.
 * @param array  $config Current validated account.
 * @return array|WP_Error One actual coordinate or an explicit lookup failure.
 */
function tqh_maps_geocode( string $address, array $config ) {
	$url      = 'https://geocode.googleapis.com/v4/geocode/address/' . rawurlencode( $address );
	$response = tqh_maps_request( $url, $config, 'results.placeId,results.location,results.granularity' );
	if ( $response instanceof WP_Error ) {
		return $response;
	}
	$results = $response['results'] ?? null;
	if ( ! is_array( $results ) || ! array_is_list( $results ) || 1 !== count( $results ) ) {
		return tqh_maps_error( 'address_ambiguous_or_missing' );
	}
	$result = $results[0];
	if ( ! is_array( $result ) || ! in_array( $result['granularity'] ?? null, array( 'ROOFTOP', 'RANGE_INTERPOLATED' ), true ) || ! TQH_Maps_Values::tqh_coordinate( $result['location'] ?? null ) || ! is_string( $result['placeId'] ?? null ) || '' === $result['placeId'] ) {
		return tqh_maps_error( 'address_imprecise' );
	}
	return $result['location'];
}

/**
 * Requests a single actual directed driving leg with no traffic-time prediction.
 *
 * @since 1.0.0
 * @param array $origin Validated latitude/longitude.
 * @param array $destination Validated latitude/longitude.
 * @param array $config Current validated account.
 * @return array|WP_Error Actual bounded metres and rounded-up duration seconds.
 */
function tqh_maps_route( array $origin, array $destination, array $config ) {
	if ( ! TQH_Maps_Values::tqh_coordinate( $origin ) || ! TQH_Maps_Values::tqh_coordinate( $destination ) ) {
		return tqh_maps_error( 'coordinate' );
	}
	$response = tqh_maps_request(
		'https://routes.googleapis.com/directions/v2:computeRoutes',
		$config,
		'routes.distanceMeters,routes.duration',
		array(
			'origin'                   => array( 'location' => array( 'latLng' => $origin ) ),
			'destination'              => array( 'location' => array( 'latLng' => $destination ) ),
			'travelMode'               => 'DRIVE',
			'routingPreference'        => 'TRAFFIC_UNAWARE',
			'computeAlternativeRoutes' => false,
		)
	);
	if ( $response instanceof WP_Error ) {
		return $response;
	}
	$routes = $response['routes'] ?? null;
	if ( ! is_array( $routes ) || ! array_is_list( $routes ) || 1 !== count( $routes ) || ! is_array( $routes[0] ) ) {
		return tqh_maps_error( 'route_missing' );
	}
	$route    = $routes[0];
	$distance = $route['distanceMeters'] ?? null;
	$duration = $route['duration'] ?? null;
	if ( ! is_int( $distance ) || 0 > $distance || 40000000 < $distance || ! is_string( $duration ) || 1 !== preg_match( '/^(0|[1-9][0-9]{0,7})(?:\.([0-9]{1,9}))?s$/D', $duration, $parts ) ) {
		return tqh_maps_error( 'route_malformed' );
	}
	return array(
		'metres'  => $distance,
		'seconds' => (int) $parts[1] + ( isset( $parts[2] ) && '' !== trim( $parts[2], '0' ) ? 1 : 0 ),
	);
}
