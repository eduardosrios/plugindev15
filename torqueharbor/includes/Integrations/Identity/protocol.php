<?php
/**
 * Official Facebook code, token-debug and subject verification outside transactions.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Returns the fixed exact native callback registered in the installation's Meta app.
 *
 * @since 1.0.0
 * @return string Installation callback, never a browser-selected redirect.
 */
function tqh_identity_facebook_callback_url(): string {
	return admin_url( 'admin-post.php?action=tqh_facebook_callback' );
}

/**
 * Returns a local explicit link or already-linked-login entry point.
 *
 * @since 1.0.0
 * @param string $mode login or link.
 * @return string Local URL, or an empty string for an invalid mode.
 */
function tqh_identity_facebook_url( string $mode = 'login' ): string {
	if ( ! in_array( $mode, array( 'login', 'link' ), true ) ) {
		return '';
	}
	$url = add_query_arg( 'mode', $mode, admin_url( 'admin-post.php?action=tqh_facebook_begin' ) );
	return 'link' === $mode ? wp_nonce_url( $url, 'tqh_facebook_link' ) : $url;
}

/**
 * Performs only fixed TLS Graph reads and never exposes raw provider errors.
 *
 * @since 1.0.0
 * @param array  $config Complete private app setup.
 * @param string $path Fixed official endpoint.
 * @param array  $parameters Exact server-generated request parameters.
 * @param string $bearer Optional. Private access token. Default empty.
 * @return array|WP_Error Bounded actual JSON object or safe failure.
 */
function tqh_identity_facebook_get( array $config, string $path, array $parameters, string $bearer = '' ) {
	if ( ! in_array( $path, array( 'oauth/access_token', 'debug_token', 'me' ), true ) ) {
		return tqh_d18_error( 'facebook_endpoint' );
	}
	$url  = 'https://graph.facebook.com/' . $config['api_version'] . '/' . $path . '?' . http_build_query( $parameters, '', '&', PHP_QUERY_RFC3986 );
	$args = array(
		'timeout'             => 15,
		'redirection'         => 0,
		'sslverify'           => true,
		'reject_unsafe_urls'  => true,
		'limit_response_size' => 32768,
	);
	if ( '' !== $bearer ) {
		$args['headers'] = array( 'Authorization' => 'Bearer ' . $bearer );
	}
	try {
		$response = wp_remote_get( $url, $args );
	} catch ( Throwable $error ) {
		return tqh_d18_error( 'facebook_verification' );
	}
	if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
		return tqh_d18_error( 'facebook_verification' );
	}
	$body = json_decode( wp_remote_retrieve_body( $response ), true );
	return is_array( $body ) && ! isset( $body['error'] ) ? $body : tqh_d18_error( 'facebook_verification' );
}

/**
 * Checks token authenticity, exact app and current user/data-access expiry.
 *
 * @since 1.0.0
 * @param array  $data Actual debug_token data object.
 * @param string $app_id Exact installation app.
 * @param int    $now Captured UTC verification time.
 * @return bool Whether a current user token belongs to this exact app.
 */
function tqh_identity_facebook_metadata( array $data, string $app_id, int $now ): bool {
	return true === ( $data['is_valid'] ?? false ) && ( $data['app_id'] ?? null ) === $app_id && 'USER' === ( $data['type'] ?? null ) && is_string( $data['user_id'] ?? null ) && 1 === preg_match( '/^[1-9][0-9]{0,29}$/D', $data['user_id'] ) && is_int( $data['expires_at'] ?? null ) && $data['expires_at'] > $now && ( ! isset( $data['data_access_expires_at'] ) || ( is_int( $data['data_access_expires_at'] ) && ( 0 === $data['data_access_expires_at'] || $data['data_access_expires_at'] > $now ) ) );
}

/**
 * Exchanges a real code then independently verifies app, token and exact /me subject.
 *
 * @since 1.0.0
 * @param array  $config Complete current enabled installation app.
 * @param string $code Exact OAuth authorization code, never persisted or logged.
 * @return array|WP_Error Verified subject digest only; never an email or raw access token.
 */
function tqh_identity_facebook_verify( array $config, string $code ) {
	$token = tqh_identity_facebook_get(
		$config,
		'oauth/access_token',
		array(
			'client_id'     => $config['app_id'],
			'client_secret' => $config['app_secret'],
			'redirect_uri'  => tqh_identity_facebook_callback_url(),
			'code'          => $code,
		)
	);
	if ( is_wp_error( $token ) || ! is_string( $token['access_token'] ?? null ) || ! preg_match( '/^[\x21-\x7e]{1,8192}$/D', $token['access_token'] ) ) {
		return tqh_d18_error( 'facebook_token' );
	}
	$debug = tqh_identity_facebook_get( $config, 'debug_token', array( 'input_token' => $token['access_token'] ), $config['app_id'] . '|' . $config['app_secret'] );
	if ( is_wp_error( $debug ) || ! is_array( $debug['data'] ?? null ) || ! tqh_identity_facebook_metadata( $debug['data'], $config['app_id'], time() ) ) {
		return tqh_d18_error( 'facebook_token' );
	}
	$user = tqh_identity_facebook_get(
		$config,
		'me',
		array(
			'fields'          => 'id',
			'appsecret_proof' => hash_hmac( 'sha256', $token['access_token'], $config['app_secret'] ),
		),
		$token['access_token']
	);
	if ( is_wp_error( $user ) || ( $user['id'] ?? null ) !== $debug['data']['user_id'] ) {
		return tqh_d18_error( 'facebook_subject' );
	}
	if ( ! tqh_identity_facebook_metadata( $debug['data'], $config['app_id'], time() ) ) {
		return tqh_d18_error( 'facebook_token' );
	}
	$expires = $debug['data']['expires_at'];
	if ( 0 < ( $debug['data']['data_access_expires_at'] ?? 0 ) ) {
		$expires = min( $expires, $debug['data']['data_access_expires_at'] );
	}
	return array(
		'code'           => hash( 'sha256', $config['app_id'] . '|' . $user['id'] ),
		'verified_until' => $expires,
	);
}
