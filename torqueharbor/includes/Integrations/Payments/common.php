<?php
/**
 * Bounded payment HTTP transport, money conversion and result validation.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates a safe error without returning provider bodies or credentials.
 *
 * @since 1.0.0
 * @param string $code Internal error identifier.
 * @param bool   $uncertain Optional. Whether a mutation may have reached the provider. Default false.
 * @param int    $status Optional. HTTP-facing error status. Default 400.
 * @return WP_Error Safe payment failure.
 */
function tqh_payments_error( string $code, bool $uncertain = false, int $status = 400 ): WP_Error {
	return new WP_Error(
		'tqh_payment_' . $code,
		TQH_Guarded_Messages::tqh_get( 'The payment operation could not be confirmed. Review its status before trying again.', 'torqueharbor' ),
		array(
			'status'    => $status,
			'retryable' => 500 <= $status,
			'uncertain' => $uncertain,
		)
	);
}

/**
 * Returns a provider-aware currency exponent.
 *
 * @since 1.0.0
 * @param string $currency Uppercase ISO currency.
 * @param string $provider Selected adapter.
 * @return int|WP_Error Decimal places, or invalid currency.
 */
function tqh_payments_exponent( string $currency, string $provider ) {
	if ( ! preg_match( '/^[A-Z]{3}$/D', $currency ) ) {
		return tqh_payments_error( 'currency' );
	}
	if ( ! class_exists( 'TQH_Pricing' ) ) {
		return tqh_payments_error( 'currency_resolver', false, 503 );
	}
	$exponent = TQH_Pricing::tqh_currency_exponent( $currency );
	if ( is_wp_error( $exponent ) ) {
		return tqh_payments_error( 'currency' );
	}
	if ( 'paypal' === $provider ) {
		$allowed = array( 'AUD', 'BRL', 'CAD', 'CNY', 'CZK', 'DKK', 'EUR', 'HKD', 'HUF', 'ILS', 'JPY', 'MYR', 'MXN', 'TWD', 'NZD', 'NOK', 'PHP', 'PLN', 'GBP', 'SGD', 'SEK', 'CHF', 'THB', 'USD' );
		if ( ! in_array( $currency, $allowed, true ) ) {
			return tqh_payments_error( 'currency' );
		}
	}
	if ( 'paypal' === $provider && in_array( $currency, array( 'HUF', 'TWD' ), true ) ) {
		return 0;
	}
	return $exponent;
}

/**
 * Formats integer ISO minor units without floating-point arithmetic.
 *
 * @since 1.0.0
 * @param string $currency Uppercase ISO currency.
 * @param int    $amount Nonnegative integer ISO minor units.
 * @param string $provider Selected adapter.
 * @return string|WP_Error Exact major-unit text, or invalid amount.
 */
function tqh_payments_money( string $currency, int $amount, string $provider ) {
	$exponent = tqh_payments_exponent( $currency, $provider );
	if ( is_wp_error( $exponent ) || 0 > $amount ) {
		return tqh_payments_error( 'amount' );
	}
	$iso_exponent = tqh_payments_exponent( $currency, 'iso' );
	if ( $exponent !== $iso_exponent && 0 !== $amount % 100 ) {
		return tqh_payments_error( 'fractional_currency' );
	}
	if ( $exponent !== $iso_exponent ) {
		$amount = intdiv( $amount, 100 );
	}
	$digits = (string) $amount;
	if ( 0 === $exponent ) {
		return $digits;
	}
	$digits = str_pad( $digits, $exponent + 1, '0', STR_PAD_LEFT );
	return substr( $digits, 0, -$exponent ) . '.' . substr( $digits, -$exponent );
}

/**
 * Converts an exact provider decimal string into integer ISO minor units.
 *
 * @since 1.0.0
 * @param mixed  $value Provider decimal string or integer.
 * @param string $currency Uppercase ISO currency.
 * @param string $provider Selected adapter.
 * @return int|WP_Error Exact integer amount, or malformed/overflowing amount.
 */
function tqh_payments_minor( $value, string $currency, string $provider ) {
	$exponent = tqh_payments_exponent( $currency, 'iso' );
	if ( is_wp_error( $exponent ) || ( ! is_string( $value ) && ! is_int( $value ) ) || ! preg_match( '/^([0-9]+)(?:\.([0-9]+))?$/D', (string) $value, $parts ) ) {
		return tqh_payments_error( 'response_amount', true, 502 );
	}
	$fraction = $parts[2] ?? '';
	if ( strlen( $fraction ) > $exponent && '' !== trim( substr( $fraction, $exponent ), '0' ) ) {
		return tqh_payments_error( 'response_amount', true, 502 );
	}
	$digits = ltrim( $parts[1] . str_pad( substr( $fraction, 0, $exponent ), $exponent, '0' ), '0' );
	$digits = '' === $digits ? '0' : $digits;
	$limit  = (string) PHP_INT_MAX;
	if ( strlen( $digits ) > strlen( $limit ) || ( strlen( $digits ) === strlen( $limit ) && 0 < strcmp( $digits, $limit ) ) ) {
		return tqh_payments_error( 'response_amount', true, 502 );
	}
	$amount = (int) $digits;
	return is_wp_error( tqh_payments_money( $currency, $amount, $provider ) ) ? tqh_payments_error( 'response_amount', true, 502 ) : $amount;
}

/**
 * Preserves JSON number tokens as text before decoding provider money.
 *
 * @since 1.0.0
 * @param string $body Raw provider JSON.
 * @return array|WP_Error Decoded associative object with exact number strings.
 */
function tqh_payments_decode( string $body ) {
	$body  = str_starts_with( $body, "\xEF\xBB\xBF" ) ? substr( $body, 3 ) : $body;
	$exact = preg_replace_callback(
		'/"(?:\\\\.|[^"\\\\])*"|-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?/',
		static function ( array $token_match ): string {
			return '"' === substr( $token_match[0], 0, 1 ) ? $token_match[0] : '"' . $token_match[0] . '"';
		},
		$body
	);
	$data  = is_string( $exact ) ? json_decode( $exact, true ) : null;
	return is_array( $data ) && JSON_ERROR_NONE === json_last_error() ? $data : tqh_payments_error( 'response', true, 502 );
}

/**
 * Sends only fixed-host provider requests with no redirect or secret disclosure.
 *
 * @since 1.0.0
 * @param string $provider Selected adapter.
 * @param array  $config Private validated configuration.
 * @param string $method HTTP method.
 * @param string $path Fixed relative API path, never a customer URL.
 * @param mixed  $body Optional. Encoded text or JSON array. Default null.
 * @param array  $headers Optional. Authentication/protocol headers. Default empty.
 * @param bool   $form Optional. Encode array as form fields. Default false.
 * @return array|WP_Error Provider JSON, or sanitized transport failure.
 */
function tqh_payments_http( string $provider, array $config, string $method, string $path, $body = null, array $headers = array(), bool $form = false ) {
	$bases       = array(
		'stripe'        => array(
			'sandbox' => 'https://api.stripe.com',
			'live'    => 'https://api.stripe.com',
		),
		'paypal'        => array(
			'sandbox' => 'https://api-m.sandbox.paypal.com',
			'live'    => 'https://api-m.paypal.com',
		),
		'authorize_net' => array(
			'sandbox' => 'https://apitest.authorize.net',
			'live'    => 'https://api.authorize.net',
		),
		'square'        => array(
			'sandbox' => 'https://connect.squareupsandbox.com',
			'live'    => 'https://connect.squareup.com',
		),
	);
	$environment = $config['environment'] ?? '';
	if ( ! isset( $bases[ $provider ][ $environment ] ) || ! preg_match( '#^/[A-Za-z0-9_/?=&%.-]+$#D', $path ) || str_contains( $path, '..' ) ) {
		return tqh_payments_error( 'endpoint' );
	}
	$args = array(
		'method'              => $method,
		'timeout'             => 20,
		'redirection'         => 0,
		'sslverify'           => true,
		'limit_response_size' => 1048576,
		'headers'             => $headers,
	);
	if ( null !== $body ) {
		$args['body']                    = is_array( $body ) ? ( $form ? http_build_query( $body, '', '&', PHP_QUERY_RFC3986 ) : wp_json_encode( $body ) ) : $body;
		$args['headers']['Content-Type'] = $form ? 'application/x-www-form-urlencoded' : 'application/json';
	}
	$response = wp_remote_request( $bases[ $provider ][ $environment ] . $path, $args );
	if ( is_wp_error( $response ) ) {
		return tqh_payments_error( 'transport', 'GET' !== $method, 503 );
	}
	$status = wp_remote_retrieve_response_code( $response );
	if ( 200 > $status || 300 <= $status ) {
		$uncertain = 'GET' !== $method && ( 500 <= $status || in_array( $status, array( 408, 409 ), true ) );
		return tqh_payments_error( 'provider', $uncertain, $uncertain || 429 === $status || 500 <= $status ? 503 : 422 );
	}
	if ( 204 === $status ) {
		return array();
	}
	return tqh_payments_decode( wp_remote_retrieve_body( $response ) );
}

/**
 * Returns a safe account/configuration binding without leaking secrets.
 *
 * @since 1.0.0
 * @param string $provider Selected adapter.
 * @param array  $config Private configuration.
 * @return string Configuration scope fingerprint.
 */
function tqh_payments_scope( string $provider, array $config ): string {
	$fields   = array(
		'stripe'        => array( 'account_id' ),
		'paypal'        => array( 'merchant_id' ),
		'authorize_net' => array( 'api_login_id', 'currency' ),
		'square'        => array( 'merchant_id', 'location_id' ),
	);
	$identity = array( $provider, $config['environment'] );
	foreach ( $fields[ $provider ] as $field ) {
		$identity[] = $config[ $field ];
	}
	return hash( 'sha256', wp_json_encode( $identity ) );
}

/**
 * Reads a bounded nonnegative provider integer without a lossy cast.
 *
 * @since 1.0.0
 * @param mixed $value Provider integer or exact JSON integer text.
 * @return int|WP_Error Bounded integer or malformed response.
 */
function tqh_payments_integer( $value ) {
	if ( ( ! is_string( $value ) && ! is_int( $value ) ) || ! preg_match( '/^[0-9]+$/D', (string) $value ) ) {
		return tqh_payments_error( 'response_amount', true, 502 );
	}
	$digits = ltrim( (string) $value, '0' );
	$limit  = (string) PHP_INT_MAX;
	if ( strlen( $digits ) > strlen( $limit ) || ( strlen( $digits ) === strlen( $limit ) && 0 < strcmp( $digits, $limit ) ) ) {
		return tqh_payments_error( 'response_amount', true, 502 );
	}
	return (int) $digits;
}

/**
 * Encodes protocol bytes with WordPress's bundled sodium compatibility API.
 *
 * @since 1.0.0
 * @param string $bytes Exact authentication or digest bytes.
 * @return string|WP_Error Padded RFC 4648 Base64 or unavailable core dependency.
 */
function tqh_payments_base64( string $bytes ) {
	if ( ! class_exists( 'ParagonIE_Sodium_Compat' ) ) {
		$autoload = ABSPATH . WPINC . '/sodium_compat/autoload.php';
		if ( ! is_readable( $autoload ) ) {
			return tqh_payments_error( 'encoding', false, 503 );
		}
		require_once $autoload;
	}
	return ParagonIE_Sodium_Compat::bin2base64( $bytes, ParagonIE_Sodium_Compat::BASE64_VARIANT_ORIGINAL );
}

/**
 * Exposes only safe account identity and supported adapter operations.
 *
 * @since 1.0.0
 * @param string $provider Selected adapter ID.
 * @return array|WP_Error Public account binding or incomplete configuration.
 */
function tqh_payments_describe( string $provider ) {
	$config = tqh_payments_config( $provider, true );
	if ( is_wp_error( $config ) ) {
		return $config;
	}
	return array(
		'provider'        => $provider,
		'environment'     => $config['environment'],
		'account_scope'   => tqh_payments_scope( $provider, $config ),
		'enabled'         => $config['enabled'],
		'operations'      => 'paypal' === $provider ? array( 'checkout', 'retrieve', 'authorize', 'capture', 'cancel', 'refund' ) : array( 'checkout', 'retrieve', 'capture', 'cancel', 'refund' ),
		'partial_capture' => 'conditional',
	);
}

/**
 * Creates the common normalized result envelope.
 *
 * @since 1.0.0
 * @param string $provider Selected adapter.
 * @param array  $config Private configuration.
 * @param array  $facts Provider facts only, excluding secrets/raw bodies.
 * @return array|WP_Error Normalized result or malformed provider facts.
 */
function tqh_payments_result( string $provider, array $config, array $facts ) {
	$result = array_merge(
		array(
			'provider'        => $provider,
			'environment'     => $config['environment'],
			'account_scope'   => tqh_payments_scope( $provider, $config ),
			'object_id'       => '',
			'object_type'     => 'payment',
			'parent_id'       => '',
			'reference'       => '',
			'currency'        => '',
			'amount'          => 0,
			'status'          => 'unknown',
			'provider_status' => '',
		),
		$facts
	);
	foreach ( array( 'object_id', 'object_type', 'parent_id', 'reference', 'currency', 'status', 'provider_status' ) as $key ) {
		if ( ! is_string( $result[ $key ] ) || 256 < strlen( $result[ $key ] ) ) {
			return tqh_payments_error( 'response', true, 502 );
		}
	}
	if ( ! preg_match( '/^[A-Za-z0-9_-]{1,128}$/D', $result['object_id'] ) || ! in_array( $result['object_type'], array( 'payment', 'session', 'order', 'authorization', 'capture', 'refund' ), true ) ) {
		return tqh_payments_error( 'response_object', true, 502 );
	}
	if ( ! is_int( $result['amount'] ) || 0 > $result['amount'] || ( isset( $result['captured_amount'] ) && ! is_int( $result['captured_amount'] ) ) ) {
		return tqh_payments_error( 'response_amount', true, 502 );
	}
	if ( is_wp_error( tqh_payments_exponent( $result['currency'], $provider ) ) ) {
		return tqh_payments_error( 'response_currency', true, 502 );
	}
	return $result;
}

/**
 * Validates the trusted domain request and invokes one selected direct adapter.
 *
 * @since 1.0.0
 * @param string $provider Selected adapter ID.
 * @param string $operation checkout, retrieve, authorize, capture, cancel or refund.
 * @param array  $context Persisted operation identity, server-priced money and stored IDs.
 * @return array|WP_Error Normalized provider result or explicit failure/uncertainty.
 */
function tqh_payments_execute( string $provider, string $operation, array $context ) {
	if ( ! in_array( $provider, array( 'stripe', 'paypal', 'authorize_net', 'square' ), true ) || ! in_array( $operation, array( 'checkout', 'retrieve', 'authorize', 'capture', 'cancel', 'refund' ), true ) || ( 'authorize' === $operation && 'paypal' !== $provider ) ) {
		return tqh_payments_error( 'operation' );
	}
	$initiating = 'checkout' === $operation || ( 'paypal' === $provider && 'order' === ( $context['object_type'] ?? '' ) && in_array( $operation, array( 'authorize', 'capture' ), true ) );
	$config     = tqh_payments_config( $provider, ! $initiating );
	if ( is_wp_error( $config ) ) {
		return $config;
	}
	if ( 'checkout' !== $operation && ( ! isset( $context['account_scope'], $context['environment'] ) || ! is_string( $context['account_scope'] ) || ! hash_equals( tqh_payments_scope( $provider, $config ), $context['account_scope'] ) || $config['environment'] !== $context['environment'] ) ) {
		return tqh_payments_error( 'account_scope' );
	}
	if ( 'retrieve' !== $operation && ( ! isset( $context['idempotency_key'], $context['reference'] ) || ! is_string( $context['idempotency_key'] ) || ! preg_match( '/^[A-Za-z0-9_-]{1,45}$/D', $context['idempotency_key'] ) || ! is_string( $context['reference'] ) || ! preg_match( '/^[A-Za-z0-9_-]{1,20}$/D', $context['reference'] ) ) ) {
		return tqh_payments_error( 'identity' );
	}
	if ( in_array( $operation, array( 'checkout', 'authorize', 'capture', 'refund' ), true ) && ( ! isset( $context['amount'], $context['currency'] ) || ! is_int( $context['amount'] ) || 0 >= $context['amount'] || ! is_string( $context['currency'] ) || is_wp_error( tqh_payments_money( $context['currency'], $context['amount'], $provider ) ) ) ) {
		return tqh_payments_error( 'amount' );
	}
	if ( 'checkout' !== $operation && ( ! isset( $context['object_id'] ) || ! is_string( $context['object_id'] ) || ! preg_match( '/^[A-Za-z0-9_-]{1,128}$/D', $context['object_id'] ) ) ) {
		return tqh_payments_error( 'object' );
	}
	if ( ( isset( $context['object_type'] ) && ! in_array( $context['object_type'], array( 'payment', 'session', 'order', 'authorization', 'capture', 'refund' ), true ) ) || ( isset( $context['parent_id'] ) && ( ! is_string( $context['parent_id'] ) || ! preg_match( '/^[A-Za-z0-9_-]{1,128}$/D', $context['parent_id'] ) ) ) || ( isset( $context['final_capture'] ) && ! is_bool( $context['final_capture'] ) ) ) {
		return tqh_payments_error( 'context' );
	}
	if ( isset( $context['final_capture'] ) && false === $context['final_capture'] && 'paypal' !== $provider ) {
		return tqh_payments_error( 'multiple_capture' );
	}
	if ( 'checkout' === $operation && 'square' !== $provider ) {
		foreach ( array( 'return_url', 'cancel_url' ) as $key ) {
			$origin = wp_parse_url( home_url() );
			$target = isset( $context[ $key ] ) && is_string( $context[ $key ] ) ? wp_parse_url( $context[ $key ] ) : false;
			if ( ! is_array( $target ) || isset( $target['user'] ) || isset( $target['pass'] ) || ( $origin['host'] ?? '' ) !== ( $target['host'] ?? '' ) || ( $origin['scheme'] ?? '' ) !== ( $target['scheme'] ?? '' ) || ( $origin['port'] ?? null ) !== ( $target['port'] ?? null ) || ! in_array( $target['scheme'] ?? '', array( 'https', 'http' ), true ) ) {
				return tqh_payments_error( 'return_url' );
			}
		}
	}
	if ( 'checkout' === $operation ) {
		$context['intent'] = $context['intent'] ?? 'collect';
		if ( ! in_array( $context['intent'], array( 'collect', 'authorize' ), true ) ) {
			return tqh_payments_error( 'intent' );
		}
	}
	$callbacks = array(
		'stripe'        => 'tqh_payments_stripe',
		'paypal'        => 'tqh_payments_paypal',
		'authorize_net' => 'tqh_payments_authorize_net',
		'square'        => 'tqh_payments_square',
	);
	try {
		return $callbacks[ $provider ]( $operation, $context, $config );
	} catch ( Throwable $error ) {
		return tqh_payments_error( 'malformed_response', 'retrieve' !== $operation, 502 );
	}
}
