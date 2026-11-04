<?php
/**
 * Square card token transport, conditional delayed capture and refunds.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sends a version-pinned Square request to the selected fixed environment.
 *
 * @since 1.0.0
 * @param array  $config Private account configuration.
 * @param string $method HTTP method.
 * @param string $path Fixed v2 resource path.
 * @param mixed  $body Optional. JSON payload. Default null for reads.
 * @return array|WP_Error Provider envelope or safe failure.
 */
function tqh_payments_square_request( array $config, string $method, string $path, $body = null ) {
	return tqh_payments_http(
		'square',
		$config,
		$method,
		$path,
		$body,
		array(
			'Authorization'  => 'Bearer ' . $config['access_token'],
			'Square-Version' => '2026-09-16',
		)
	);
}

/**
 * Confirms the configured seller, location and receiving currency.
 *
 * @since 1.0.0
 * @param array $config Private Square configuration.
 * @return array|WP_Error Authenticated location or account mismatch.
 */
function tqh_payments_square_location( array $config ) {
	$merchant = tqh_payments_square_request( $config, 'GET', '/v2/merchants/' . rawurlencode( $config['merchant_id'] ) );
	if ( is_wp_error( $merchant ) ) {
		return $merchant;
	}
	if ( ( $merchant['merchant']['id'] ?? '' ) !== $config['merchant_id'] ) {
		return tqh_payments_error( 'account' );
	}
	$response = tqh_payments_square_request( $config, 'GET', '/v2/locations/' . rawurlencode( $config['location_id'] ) );
	if ( is_wp_error( $response ) ) {
		return $response;
	}
	$location = $response['location'] ?? array();
	if ( ( $location['id'] ?? '' ) !== $config['location_id'] || ( $location['currency'] ?? '' ) !== $config['currency'] || 'ACTIVE' !== ( $location['status'] ?? '' ) ) {
		return tqh_payments_error( 'location' );
	}
	return $location;
}

/**
 * Normalizes authenticated Square payment/refund facts.
 *
 * @since 1.0.0
 * @param array  $provider_object Current payment or refund object.
 * @param string $type payment or refund.
 * @param array  $config Private account configuration.
 * @return array|WP_Error Correlatable provider fact or malformed response.
 */
function tqh_payments_square_fact( array $provider_object, string $type, array $config ) {
	$maps            = array(
		'payment' => array(
			'APPROVED'  => 'authorized',
			'COMPLETED' => 'captured',
			'PENDING'   => 'capture_pending',
			'CANCELED'  => 'released',
			'FAILED'    => 'failed',
		),
		'refund'  => array(
			'PENDING'   => 'refund_pending',
			'COMPLETED' => 'refunded',
			'REJECTED'  => 'failed',
			'FAILED'    => 'failed',
		),
	);
	$provider_status = $provider_object['status'] ?? '';
	$money           = $provider_object['amount_money'] ?? array();
	$amount          = tqh_payments_integer( $money['amount'] ?? null );
	$currency        = $money['currency'] ?? '';
	if ( ! is_string( $provider_object['id'] ?? null ) || ! isset( $maps[ $type ][ $provider_status ] ) || is_wp_error( $amount ) || $config['currency'] !== $currency || ( isset( $provider_object['location_id'] ) && $config['location_id'] !== $provider_object['location_id'] ) ) {
		return tqh_payments_error( 'response', true, 502 );
	}
	$refunded = tqh_payments_integer( $provider_object['refunded_money']['amount'] ?? '0' );
	if ( is_wp_error( $refunded ) || $refunded > $amount ) {
		return tqh_payments_error( 'response_amount', true, 502 );
	}
	$status = $maps[ $type ][ $provider_status ];
	if ( 'payment' === $type && 'captured' === $status && 0 < $refunded ) {
		$status = $refunded === $amount ? 'refunded' : 'partially_refunded';
	}
	return tqh_payments_result(
		'square',
		$config,
		array(
			'object_id'                => $provider_object['id'],
			'object_type'              => $type,
			'parent_id'                => $provider_object['payment_id'] ?? '',
			'reference'                => $provider_object['reference_id'] ?? '',
			'currency'                 => $currency,
			'amount'                   => $amount,
			'status'                   => $status,
			'provider_status'          => $provider_status,
			'authorization_expires_at' => $provider_object['delayed_until'] ?? null,
			'version_token'            => $provider_object['version_token'] ?? '',
			'capabilities'             => $provider_object['capabilities'] ?? array(),
			'refunded_amount'          => $refunded,
		)
	);
}

/**
 * Executes actual tokenized Square checkout and stored payment operations.
 *
 * @since 1.0.0
 * @param string $operation Validated operation.
 * @param array  $context Persisted server-priced operation context.
 * @param array  $config Private Square account configuration.
 * @return array|WP_Error Authenticated current facts or explicit uncertainty.
 */
function tqh_payments_square( string $operation, array $context, array $config ) {
	$location = tqh_payments_square_location( $config );
	if ( is_wp_error( $location ) ) {
		return $location;
	}
	if ( isset( $context['currency'] ) && $context['currency'] !== $config['currency'] ) {
		return tqh_payments_error( 'currency' );
	}
	if ( 'checkout' === $operation ) {
		if ( ! is_string( $context['source_token'] ?? null ) || '' === $context['source_token'] || 2048 < strlen( $context['source_token'] ) || preg_match( '/[\x00-\x20\x7F]/', $context['source_token'] ) ) {
			return tqh_payments_error( 'card_token' );
		}
		$body = array(
			'source_id'       => $context['source_token'],
			'idempotency_key' => $context['idempotency_key'],
			'amount_money'    => array(
				'amount'   => $context['amount'],
				'currency' => $context['currency'],
			),
			'location_id'     => $config['location_id'],
			'reference_id'    => $context['reference'],
			'autocomplete'    => 'authorize' !== $context['intent'],
		);
		if ( 'authorize' === $context['intent'] ) {
			$body['delay_action'] = 'CANCEL';
		}
		$response = tqh_payments_square_request( $config, 'POST', '/v2/payments', $body );
		return is_wp_error( $response ) ? $response : tqh_payments_square_fact( $response['payment'] ?? array(), 'payment', $config );
	}
	$type = $context['object_type'] ?? 'payment';
	if ( ! in_array( $type, array( 'payment', 'refund' ), true ) ) {
		return tqh_payments_error( 'object' );
	}
	$path     = ( 'refund' === $type ? '/v2/refunds/' : '/v2/payments/' ) . rawurlencode( $context['object_id'] );
	$response = tqh_payments_square_request( $config, 'GET', $path );
	if ( is_wp_error( $response ) ) {
		return $response;
	}
	$current = $response[ $type ] ?? array();
	$fact    = tqh_payments_square_fact( $current, $type, $config );
	if ( is_wp_error( $fact ) || 'retrieve' === $operation ) {
		return $fact;
	}
	if ( 'payment' !== $type ) {
		return tqh_payments_error( 'operation' );
	}
	if ( 'cancel' === $operation ) {
		if ( 'released' === $fact['status'] ) {
			return $fact;
		}
		if ( 'authorized' !== $fact['status'] ) {
			return tqh_payments_error( 'authorization_state' );
		}
		$response = tqh_payments_square_request( $config, 'POST', $path . '/cancel', '{}' );
	} elseif ( 'capture' === $operation ) {
		$expiry = is_string( $current['delayed_until'] ?? null ) ? strtotime( $current['delayed_until'] ) : false;
		if ( 'authorized' !== $fact['status'] || false === $expiry || time() >= $expiry || $context['amount'] > $fact['amount'] || ! is_string( $current['version_token'] ?? null ) ) {
			return tqh_payments_error( 'authorization_state' );
		}
		if ( $context['amount'] < $fact['amount'] ) {
			if ( 'JP' === ( $location['country'] ?? '' ) || ! is_string( $location['country'] ?? null ) || ! is_array( $current['capabilities'] ?? null ) || ! in_array( 'EDIT_AMOUNT_DOWN', $current['capabilities'], true ) ) {
				return tqh_payments_error( 'partial_capture' );
			}
			$updated = tqh_payments_square_request(
				$config,
				'PUT',
				$path,
				array(
					'idempotency_key' => substr( hash( 'sha256', $context['idempotency_key'] . '|adjust' ), 0, 36 ),
					'payment'         => array(
						'amount_money'  => array(
							'amount'   => $context['amount'],
							'currency' => $context['currency'],
						),
						'version_token' => $current['version_token'],
					),
				)
			);
			if ( is_wp_error( $updated ) ) {
				return $updated;
			}
			$current = $updated['payment'] ?? array();
			if ( ! is_string( $current['version_token'] ?? null ) || tqh_payments_integer( $current['amount_money']['amount'] ?? null ) !== $context['amount'] ) {
				return tqh_payments_error( 'reconcile', true, 503 );
			}
		}
		$response = tqh_payments_square_request( $config, 'POST', $path . '/complete', array( 'version_token' => $current['version_token'] ) );
	} elseif ( 'refund' === $operation ) {
		$created = is_string( $current['created_at'] ?? null ) ? strtotime( $current['created_at'] ) : false;
		if ( 'COMPLETED' !== $fact['provider_status'] || $context['amount'] > $fact['amount'] - $fact['refunded_amount'] || false === $created || $created < strtotime( '-1 year' ) || ( is_array( $current['refund_ids'] ?? null ) && 20 <= count( $current['refund_ids'] ) ) ) {
			return tqh_payments_error( 'refund_state' );
		}
		$response = tqh_payments_square_request(
			$config,
			'POST',
			'/v2/refunds',
			array(
				'idempotency_key' => $context['idempotency_key'],
				'payment_id'      => $context['object_id'],
				'amount_money'    => array(
					'amount'   => $context['amount'],
					'currency' => $context['currency'],
				),
			)
		);
		return is_wp_error( $response ) ? $response : tqh_payments_square_fact( $response['refund'] ?? array(), 'refund', $config );
	} else {
		return tqh_payments_error( 'operation' );
	}
	return is_wp_error( $response ) ? $response : tqh_payments_square_fact( $response['payment'] ?? array(), 'payment', $config );
}

/**
 * Enqueues Square only for an actually selected card-entry component.
 *
 * @since 1.0.0
 * @param int    $amount Server-quoted positive integer ISO minor units.
 * @param string $currency Server-quoted uppercase currency.
 * @return array|WP_Error Browser-safe card configuration, excluding all secrets.
 */
function tqh_payments_square_card_config( int $amount, string $currency ) {
	$config = tqh_payments_config( 'square' );
	if ( is_wp_error( $config ) ) {
		return $config;
	}
	$text = tqh_payments_money( $currency, $amount, 'square' );
	if ( 0 >= $amount || is_wp_error( $text ) || $config['currency'] !== $currency ) {
		return tqh_payments_error( 'amount' );
	}
	wp_enqueue_script( 'tqh-square-sdk', 'sandbox' === $config['environment'] ? 'https://sandbox.web.squarecdn.com/v1/square.js' : 'https://web.squarecdn.com/v1/square.js', array(), '1', true );
	wp_enqueue_script( 'tqh-payments-square', plugins_url( 'assets/js/payments/square.js', dirname( __DIR__, 3 ) . '/torqueharbor.php' ), array( 'tqh-square-sdk', 'wp-i18n' ), '1.0.0', true );
	wp_set_script_translations( 'tqh-payments-square', 'torqueharbor' );
	return array(
		'applicationId' => $config['application_id'],
		'locationId'    => $config['location_id'],
		'amount'        => $text,
		'currencyCode'  => $currency,
	);
}
