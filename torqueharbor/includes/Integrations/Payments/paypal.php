<?php
/**
 * PayPal hosted approval and Orders v2/Payments v2 operations.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Obtains and request-locally caches the matching account OAuth token.
 *
 * @since 1.0.0
 * @param array $config Private PayPal configuration.
 * @return string|WP_Error Short-lived server-only token or safe failure.
 */
function tqh_payments_paypal_token( array $config ) {
	static $tqh_tokens = array();
	$scope             = tqh_payments_scope( 'paypal', $config );
	if ( isset( $tqh_tokens[ $scope ] ) && time() < $tqh_tokens[ $scope ]['expires'] ) {
		return $tqh_tokens[ $scope ]['token'];
	}
	$authentication = tqh_payments_base64( $config['client_id'] . ':' . $config['client_secret'] );
	if ( is_wp_error( $authentication ) ) {
		return $authentication;
	}
	$response = tqh_payments_http( 'paypal', $config, 'POST', '/v1/oauth2/token', array( 'grant_type' => 'client_credentials' ), array( 'Authorization' => 'Basic ' . $authentication ), true );
	if ( is_wp_error( $response ) ) {
		return $response;
	}
	$expires = tqh_payments_integer( $response['expires_in'] ?? null );
	if ( ! is_string( $response['access_token'] ?? null ) || '' === $response['access_token'] || is_wp_error( $expires ) || 0 >= $expires ) {
		return tqh_payments_error( 'authentication', false, 503 );
	}
	$tqh_tokens[ $scope ] = array(
		'token'   => $response['access_token'],
		'expires' => time() + max( 1, min( $expires, 3600 ) - 60 ),
	);
	return $response['access_token'];
}

/**
 * Sends an authenticated fixed-environment PayPal request.
 *
 * @since 1.0.0
 * @param array  $config Private account settings.
 * @param string $method HTTP method.
 * @param string $path Fixed resource path.
 * @param mixed  $body Optional. JSON array/text. Default null for GET.
 * @param string $key Optional. Persisted operation UUID. Default empty for reads.
 * @return array|WP_Error Provider object or safe failure.
 */
function tqh_payments_paypal_request( array $config, string $method, string $path, $body = null, string $key = '' ) {
	$token = tqh_payments_paypal_token( $config );
	if ( is_wp_error( $token ) ) {
		return $token;
	}
	$headers = array(
		'Authorization' => 'Bearer ' . $token,
		'Prefer'        => 'return=representation',
	);
	if ( '' !== $key ) {
		$headers['PayPal-Request-Id'] = $key;
	}
	return tqh_payments_http( 'paypal', $config, $method, $path, $body, $headers );
}

/**
 * Normalizes a current PayPal order, authorization, capture or refund.
 *
 * @since 1.0.0
 * @param array  $provider_object Authenticated current provider resource.
 * @param string $type Actual resource type.
 * @param array  $config Private PayPal configuration.
 * @param string $parent_id Optional. Known original parent ID. Default empty.
 * @return array|WP_Error Correlatable current facts or malformed response.
 */
function tqh_payments_paypal_fact( array $provider_object, string $type, array $config, string $parent_id = '' ) {
	if ( ! is_string( $provider_object['id'] ?? null ) || ! is_string( $provider_object['status'] ?? null ) ) {
		return tqh_payments_error( 'response', true, 502 );
	}
	if ( 'refund' === $type ) {
		foreach ( $provider_object['links'] ?? array() as $link ) {
			$path = is_string( $link['href'] ?? null ) ? wp_parse_url( $link['href'], PHP_URL_PATH ) : '';
			if ( 'up' === ( $link['rel'] ?? '' ) && is_string( $path ) && preg_match( '#^/v2/payments/captures/([A-Za-z0-9_-]+)$#D', $path, $related ) ) {
				if ( '' !== $parent_id && $parent_id !== $related[1] ) {
					return tqh_payments_error( 'object_relationship' );
				}
				$parent_id = $related[1];
			}
		}
	}
	if ( 'order' === $type ) {
		if ( 1 !== count( $provider_object['purchase_units'] ?? array() ) ) {
			return tqh_payments_error( 'response', true, 502 );
		}
		$unit = $provider_object['purchase_units'][0];
		if ( isset( $unit['payee']['merchant_id'] ) && $config['merchant_id'] !== $unit['payee']['merchant_id'] ) {
			return tqh_payments_error( 'account' );
		}
		foreach ( array(
			'captures'       => 'capture',
			'authorizations' => 'authorization',
		) as $collection => $child_type ) {
			if ( isset( $unit['payments'][ $collection ][0] ) && 1 === count( $unit['payments'][ $collection ] ) ) {
				$child              = $unit['payments'][ $collection ][0];
				$child['custom_id'] = $unit['custom_id'] ?? '';
				return tqh_payments_paypal_fact( $child, $child_type, $config, $provider_object['id'] );
			}
		}
		$money     = $unit['amount'] ?? array();
		$reference = $unit['custom_id'] ?? '';
		$status    = 'checkout_pending';
	} else {
		$money     = $provider_object['amount'] ?? array();
		$reference = $provider_object['custom_id'] ?? '';
		$maps      = array(
			'authorization' => array(
				'CREATED'            => 'authorized',
				'PARTIALLY_CAPTURED' => 'authorized',
				'CAPTURED'           => 'captured',
				'VOIDED'             => 'released',
				'EXPIRED'            => 'released',
				'PENDING'            => 'capture_pending',
				'DENIED'             => 'failed',
			),
			'capture'       => array(
				'COMPLETED'          => 'captured',
				'PENDING'            => 'capture_pending',
				'DECLINED'           => 'failed',
				'DENIED'             => 'failed',
				'REFUNDED'           => 'refunded',
				'PARTIALLY_REFUNDED' => 'partially_refunded',
				'FAILED'             => 'failed',
			),
			'refund'        => array(
				'COMPLETED' => 'refunded',
				'PENDING'   => 'refund_pending',
				'FAILED'    => 'failed',
				'CANCELLED' => 'failed',
			),
		);
		if ( ! isset( $maps[ $type ][ $provider_object['status'] ] ) ) {
			return tqh_payments_error( 'response', true, 502 );
		}
		$status = $maps[ $type ][ $provider_object['status'] ];
		if ( isset( $provider_object['payee']['merchant_id'] ) && $config['merchant_id'] !== $provider_object['payee']['merchant_id'] ) {
			return tqh_payments_error( 'account' );
		}
	}
	$currency = $money['currency_code'] ?? '';
	$amount   = is_string( $currency ) ? tqh_payments_minor( $money['value'] ?? null, $currency, 'paypal' ) : tqh_payments_error( 'response_amount', true, 502 );
	if ( is_wp_error( $amount ) ) {
		return $amount;
	}
	return tqh_payments_result(
		'paypal',
		$config,
		array(
			'object_id'                => $provider_object['id'],
			'object_type'              => $type,
			'parent_id'                => $parent_id,
			'reference'                => $reference,
			'currency'                 => $currency,
			'amount'                   => $amount,
			'status'                   => $status,
			'provider_status'          => $provider_object['status'],
			'authorization_expires_at' => $provider_object['expiration_time'] ?? null,
		)
	);
}

/**
 * Executes actual hosted PayPal initiation and stored-object operations.
 *
 * @since 1.0.0
 * @param string $operation Validated operation.
 * @param array  $context Authoritative domain operation context.
 * @param array  $config Private PayPal account settings.
 * @return array|WP_Error Hosted approval or authenticated current facts.
 */
function tqh_payments_paypal( string $operation, array $context, array $config ) {
	$key = $context['idempotency_key'] ?? '';
	if ( 'checkout' === $operation ) {
		$body  = array(
			'intent'         => 'authorize' === $context['intent'] ? 'AUTHORIZE' : 'CAPTURE',
			'purchase_units' => array(
				array(
					'reference_id' => $context['reference'],
					'custom_id'    => $context['reference'],
					'invoice_id'   => $context['reference'],
					'payee'        => array( 'merchant_id' => $config['merchant_id'] ),
					'amount'       => array(
						'currency_code' => $context['currency'],
						'value'         => tqh_payments_money( $context['currency'], $context['amount'], 'paypal' ),
					),
				),
			),
			'payment_source' => array(
				'paypal' => array(
					'experience_context' => array(
						'return_url'  => $context['return_url'],
						'cancel_url'  => $context['cancel_url'],
						'user_action' => 'PAY_NOW',
					),
				),
			),
		);
		$order = tqh_payments_paypal_request( $config, 'POST', '/v2/checkout/orders', $body, $key );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$redirect = '';
		foreach ( $order['links'] ?? array() as $link ) {
			if ( in_array( $link['rel'] ?? '', array( 'payer-action', 'approve' ), true ) ) {
				$redirect = $link['href'] ?? '';
			}
		}
		$host = 'sandbox' === $config['environment'] ? 'www.sandbox.paypal.com' : 'www.paypal.com';
		if ( ! is_string( $order['id'] ?? null ) || ! is_string( $redirect ) || wp_parse_url( $redirect, PHP_URL_HOST ) !== $host || 'https' !== wp_parse_url( $redirect, PHP_URL_SCHEME ) ) {
			return tqh_payments_error( 'response', true, 502 );
		}
		return tqh_payments_result(
			'paypal',
			$config,
			array(
				'object_id'       => $order['id'],
				'object_type'     => 'order',
				'reference'       => $context['reference'],
				'currency'        => $context['currency'],
				'amount'          => $context['amount'],
				'status'          => 'checkout_pending',
				'provider_status' => $order['status'] ?? '',
				'redirect_url'    => $redirect,
			)
		);
	}
	$type  = $context['object_type'] ?? 'capture';
	$paths = array(
		'order'         => '/v2/checkout/orders/',
		'authorization' => '/v2/payments/authorizations/',
		'capture'       => '/v2/payments/captures/',
		'refund'        => '/v2/payments/refunds/',
	);
	if ( ! isset( $paths[ $type ] ) ) {
		return tqh_payments_error( 'object' );
	}
	$path    = $paths[ $type ] . rawurlencode( $context['object_id'] );
	$current = tqh_payments_paypal_request( $config, 'GET', $path );
	if ( is_wp_error( $current ) ) {
		return $current;
	}
	$fact = tqh_payments_paypal_fact( $current, $type, $config, $context['parent_id'] ?? '' );
	if ( is_wp_error( $fact ) || 'retrieve' === $operation ) {
		return $fact;
	}
	if ( 'order' === $type && in_array( $operation, array( 'authorize', 'capture' ), true ) ) {
		$expected_intent = 'authorize' === $operation ? 'AUTHORIZE' : 'CAPTURE';
		if ( 'APPROVED' !== ( $current['status'] ?? '' ) || ( $current['intent'] ?? '' ) !== $expected_intent || $fact['currency'] !== $context['currency'] || $fact['amount'] !== $context['amount'] ) {
			return tqh_payments_error( 'approval_state' );
		}
		$response = tqh_payments_paypal_request( $config, 'POST', $path . '/' . $operation, '{}', $key );
		return is_wp_error( $response ) ? $response : tqh_payments_paypal_fact( $response, 'order', $config );
	}
	if ( 'cancel' === $operation && 'authorization' === $type ) {
		if ( 'released' === $fact['status'] ) {
			return $fact;
		}
		if ( 'authorized' !== $fact['status'] ) {
			return tqh_payments_error( 'authorization_state' );
		}
		$response = tqh_payments_paypal_request( $config, 'POST', $path . '/void', '{}', $key );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$fact['status']          = 'released';
		$fact['provider_status'] = 'VOIDED';
		return $fact;
	}
	if ( ! in_array( $operation, array( 'capture', 'refund' ), true ) ) {
		return tqh_payments_error( 'operation' );
	}
	if ( $fact['currency'] !== $context['currency'] || $context['amount'] > $fact['amount'] ) {
		return tqh_payments_error( 'operation_amount' );
	}
	$body = array(
		'amount' => array(
			'currency_code' => $context['currency'],
			'value'         => tqh_payments_money( $context['currency'], $context['amount'], 'paypal' ),
		),
	);
	if ( 'capture' === $operation && 'authorization' === $type && 'authorized' === $fact['status'] ) {
		$body['final_capture'] = $context['final_capture'] ?? true;
		$response              = tqh_payments_paypal_request( $config, 'POST', $path . '/capture', $body, $key );
		$result_type           = 'capture';
	} elseif ( 'refund' === $operation && 'capture' === $type && in_array( $fact['status'], array( 'captured', 'partially_refunded' ), true ) ) {
		$response    = tqh_payments_paypal_request( $config, 'POST', $path . '/refund', $body, $key );
		$result_type = 'refund';
	} else {
		return tqh_payments_error( 'operation' );
	}
	return is_wp_error( $response ) ? $response : tqh_payments_paypal_fact( $response, $result_type, $config, $context['object_id'] );
}
