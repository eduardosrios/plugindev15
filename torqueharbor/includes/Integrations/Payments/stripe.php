<?php
/**
 * Stripe-hosted Checkout and current PaymentIntent/refund transport.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sends one version-pinned Stripe v1 request.
 *
 * @since 1.0.0
 * @param array  $config Private Stripe settings.
 * @param string $method HTTP method.
 * @param string $path Fixed v1 resource path.
 * @param array  $body Optional. Form payload. Default empty.
 * @param string $key Optional. Persisted operation key. Default empty for reads.
 * @return array|WP_Error Stripe object or sanitized failure.
 */
function tqh_payments_stripe_request( array $config, string $method, string $path, array $body = array(), string $key = '' ) {
	$headers = array(
		'Authorization'  => 'Bearer ' . $config['secret_key'],
		'Stripe-Version' => '2026-09-30.endive',
	);
	if ( '' !== $key ) {
		$headers['Idempotency-Key'] = $key;
	}
	return tqh_payments_http( 'stripe', $config, $method, $path, 'GET' === $method ? null : $body, $headers, true );
}

/**
 * Converts Stripe integer representations into local ISO minor units.
 *
 * @since 1.0.0
 * @param mixed  $value Stripe integer amount.
 * @param string $currency Uppercase currency.
 * @return int|WP_Error Exact local amount or malformed response.
 */
function tqh_payments_stripe_amount( $value, string $currency ) {
	$amount = tqh_payments_integer( $value );
	if ( is_wp_error( $amount ) ) {
		return $amount;
	}
	if ( in_array( $currency, array( 'ISK', 'UGX' ), true ) ) {
		return 0 === $amount % 100 ? intdiv( $amount, 100 ) : tqh_payments_error( 'response_amount', true, 502 );
	}
	if ( 'MGA' === $currency ) {
		return intdiv( PHP_INT_MAX, 100 ) >= $amount ? $amount * 100 : tqh_payments_error( 'response_amount', true, 502 );
	}
	return $amount;
}

/**
 * Converts exact local minor units to the selected Stripe charge representation.
 *
 * @since 1.0.0
 * @param int    $amount Positive local ISO minor units.
 * @param string $currency Uppercase currency.
 * @return int|WP_Error Provider units or unsupported fractional/overflowing amount.
 */
function tqh_payments_stripe_units( int $amount, string $currency ) {
	if ( in_array( $currency, array( 'ISK', 'UGX' ), true ) ) {
		return intdiv( PHP_INT_MAX, 100 ) >= $amount ? $amount * 100 : tqh_payments_error( 'amount' );
	}
	if ( 'MGA' === $currency ) {
		return 0 === $amount % 100 ? intdiv( $amount, 100 ) : tqh_payments_error( 'fractional_currency' );
	}
	if ( 3 === tqh_payments_exponent( $currency, 'stripe' ) ) {
		return tqh_payments_error( 'currency' );
	}
	return $amount;
}

/**
 * Normalizes authoritative Stripe payment/refund facts.
 *
 * @since 1.0.0
 * @param array $provider_object Authenticated provider object.
 * @param array $config Private Stripe configuration.
 * @return array|WP_Error Safe provider facts or incomplete response.
 */
function tqh_payments_stripe_fact( array $provider_object, array $config ) {
	$type = $provider_object['object'] ?? '';
	if ( ! in_array( $type, array( 'payment_intent', 'refund' ), true ) || ! is_string( $provider_object['id'] ?? null ) || ! is_string( $provider_object['currency'] ?? null ) ) {
		return tqh_payments_error( 'response', true, 502 );
	}
	$currency        = strtoupper( $provider_object['currency'] );
	$provider_status = $provider_object['status'] ?? '';
	$states          = 'refund' === $type ? array(
		'succeeded'       => 'refunded',
		'pending'         => 'refund_pending',
		'requires_action' => 'refund_pending',
		'failed'          => 'failed',
		'canceled'        => 'failed',
	) : array(
		'requires_capture'        => 'authorized',
		'succeeded'               => 'captured',
		'processing'              => 'capture_pending',
		'canceled'                => 'released',
		'requires_payment_method' => 'failed',
		'requires_action'         => 'checkout_pending',
		'requires_confirmation'   => 'checkout_pending',
	);
	$amount          = tqh_payments_stripe_amount( 'captured' === ( $states[ $provider_status ] ?? '' ) ? ( $provider_object['amount_received'] ?? null ) : ( $provider_object['amount'] ?? null ), $currency );
	if ( is_wp_error( $amount ) || ! array_key_exists( $provider_status, $states ) ) {
		return tqh_payments_error( 'response', true, 502 );
	}
	$charge  = is_array( $provider_object['latest_charge'] ?? null ) ? $provider_object['latest_charge'] : array();
	$expires = isset( $charge['payment_method_details']['card']['capture_before'] ) ? tqh_payments_integer( $charge['payment_method_details']['card']['capture_before'] ) : null;
	if ( is_wp_error( $expires ) ) {
		return $expires;
	}
	$refunded = tqh_payments_stripe_amount( $charge['amount_refunded'] ?? '0', $currency );
	if ( is_wp_error( $refunded ) || $refunded > $amount ) {
		return tqh_payments_error( 'response_amount', true, 502 );
	}
	$status = $states[ $provider_status ];
	if ( 'payment_intent' === $type && 'captured' === $status && 0 < $refunded ) {
		$status = $refunded === $amount ? 'refunded' : 'partially_refunded';
	}
	return tqh_payments_result(
		'stripe',
		$config,
		array(
			'object_id'                => $provider_object['id'],
			'object_type'              => 'refund' === $type ? 'refund' : 'payment',
			'parent_id'                => 'refund' === $type ? ( $provider_object['payment_intent'] ?? $provider_object['charge'] ?? '' ) : '',
			'reference'                => $provider_object['metadata']['tqh_reference'] ?? '',
			'currency'                 => $currency,
			'amount'                   => $amount,
			'status'                   => $status,
			'provider_status'          => $provider_status,
			'authorization_expires_at' => null === $expires ? null : gmdate( 'c', $expires ),
			'captured_amount'          => tqh_payments_stripe_amount( $provider_object['amount_received'] ?? '0', $currency ),
			'refunded_amount'          => $refunded,
		)
	);
}

/**
 * Executes hosted checkout or a stored Stripe payment operation.
 *
 * @since 1.0.0
 * @param string $operation Validated operation.
 * @param array  $context Persisted domain operation context.
 * @param array  $config Private Stripe configuration.
 * @return array|WP_Error Hosted instruction or authoritative provider facts.
 */
function tqh_payments_stripe( string $operation, array $context, array $config ) {
	$key     = $context['idempotency_key'] ?? '';
	$account = tqh_payments_stripe_request( $config, 'GET', '/v1/account' );
	if ( is_wp_error( $account ) ) {
		return $account;
	}
	if ( ( $account['id'] ?? '' ) !== $config['account_id'] ) {
		return tqh_payments_error( 'account' );
	}
	if ( 'checkout' === $operation ) {
		if ( ! is_string( $account['country'] ?? null ) || ! preg_match( '/^[A-Z]{2}$/D', $account['country'] ) ) {
			return tqh_payments_error( 'account' );
		}
		$specification = tqh_payments_stripe_request( $config, 'GET', '/v1/country_specs/' . $account['country'] );
		if ( is_wp_error( $specification ) ) {
			return $specification;
		}
		if ( ! is_array( $specification['supported_payment_currencies'] ?? null ) || ! in_array( strtolower( $context['currency'] ), $specification['supported_payment_currencies'], true ) ) {
			return tqh_payments_error( 'currency' );
		}
		$amount = tqh_payments_stripe_units( $context['amount'], $context['currency'] );
		if ( is_wp_error( $amount ) ) {
			return $amount;
		}
		$metadata = array( 'tqh_reference' => $context['reference'] );
		$body     = array(
			'mode'                         => 'payment',
			'ui_mode'                      => 'hosted_page',
			'allowed_payment_method_types' => array( 'card' ),
			'success_url'                  => $context['return_url'],
			'cancel_url'                   => $context['cancel_url'],
			'client_reference_id'          => $context['reference'],
			'metadata'                     => $metadata,
			'payment_intent_data'          => array(
				'metadata'       => $metadata,
				'capture_method' => 'authorize' === $context['intent'] ? 'manual' : 'automatic',
			),
			'line_items'                   => array(
				array(
					'quantity'   => 1,
					'price_data' => array(
						'currency'     => strtolower( $context['currency'] ),
						'unit_amount'  => $amount,
						'product_data' => array( 'name' => TQH_Guarded_Messages::tqh_get( 'TorqueHarbor payment', 'torqueharbor' ) ),
					),
				),
			),
		);
		$session  = tqh_payments_stripe_request( $config, 'POST', '/v1/checkout/sessions', $body, $key );
		if ( is_wp_error( $session ) ) {
			return $session;
		}
		if ( ! is_string( $session['id'] ?? null ) || 'https' !== wp_parse_url( $session['url'] ?? '', PHP_URL_SCHEME ) || 'checkout.stripe.com' !== wp_parse_url( $session['url'] ?? '', PHP_URL_HOST ) ) {
			return tqh_payments_error( 'response', true, 502 );
		}
		return tqh_payments_result(
			'stripe',
			$config,
			array(
				'object_id'       => $session['id'],
				'object_type'     => 'session',
				'reference'       => $context['reference'],
				'currency'        => $context['currency'],
				'amount'          => $context['amount'],
				'status'          => 'checkout_pending',
				'provider_status' => $session['status'] ?? 'open',
				'redirect_url'    => $session['url'],
			)
		);
	}
	$id   = $context['object_id'];
	$type = $context['object_type'] ?? 'payment';
	if ( 'retrieve' === $operation && 'session' === $type ) {
		$session = tqh_payments_stripe_request( $config, 'GET', '/v1/checkout/sessions/' . rawurlencode( $id ) );
		if ( is_wp_error( $session ) ) {
			return $session;
		}
		if ( ! is_string( $session['payment_intent'] ?? null ) || ! preg_match( '/^pi_[A-Za-z0-9]+$/D', $session['payment_intent'] ) ) {
			return tqh_payments_error( 'not_ready', false, 503 );
		}
		$id   = $session['payment_intent'];
		$type = 'payment';
	}
	if ( 'retrieve' === $operation ) {
		$path     = 'refund' === $type ? '/v1/refunds/' : '/v1/payment_intents/';
		$response = tqh_payments_stripe_request( $config, 'GET', $path . rawurlencode( $id ) . ( 'refund' === $type ? '' : '?expand%5B%5D=latest_charge' ) );
	} elseif ( 'refund' === $operation ) {
		$amount = tqh_payments_stripe_units( $context['amount'], $context['currency'] );
		if ( is_wp_error( $amount ) ) {
			return $amount;
		}
		$current = tqh_payments_stripe_request( $config, 'GET', '/v1/payment_intents/' . rawurlencode( $id ) . '?expand%5B%5D=latest_charge' );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		$received = tqh_payments_integer( $current['amount_received'] ?? null );
		$refunded = tqh_payments_integer( $current['latest_charge']['amount_refunded'] ?? '0' );
		if ( 'succeeded' !== ( $current['status'] ?? '' ) || strtolower( $context['currency'] ) !== ( $current['currency'] ?? '' ) || is_wp_error( $received ) || is_wp_error( $refunded ) || $amount > $received - $refunded ) {
			return tqh_payments_error( 'refund_state' );
		}
		$response = tqh_payments_stripe_request(
			$config,
			'POST',
			'/v1/refunds',
			array(
				'payment_intent' => $id,
				'amount'         => $amount,
				'metadata'       => array( 'tqh_reference' => $context['reference'] ),
			),
			$key
		);
	} else {
		if ( ! in_array( $operation, array( 'capture', 'cancel' ), true ) || ! str_starts_with( $id, 'pi_' ) ) {
			return tqh_payments_error( 'operation' );
		}
		$current = tqh_payments_stripe_request( $config, 'GET', '/v1/payment_intents/' . rawurlencode( $id ) . '?expand%5B%5D=latest_charge' );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		if ( 'requires_capture' !== ( $current['status'] ?? '' ) ) {
			return tqh_payments_error( 'authorization_state' );
		}
		$expires = $current['latest_charge']['payment_method_details']['card']['capture_before'] ?? null;
		if ( 'capture' === $operation && ( null === $expires || is_wp_error( tqh_payments_integer( $expires ) ) || time() >= (int) $expires ) ) {
			return tqh_payments_error( 'authorization_expired' );
		}
		$body = array();
		if ( 'capture' === $operation ) {
			$capturable = tqh_payments_integer( $current['amount_capturable'] ?? null );
			$amount     = tqh_payments_stripe_units( $context['amount'], $context['currency'] );
			if ( is_wp_error( $amount ) ) {
				return $amount;
			}
			if ( is_wp_error( $capturable ) || $amount > $capturable || strtolower( $context['currency'] ) !== ( $current['currency'] ?? '' ) ) {
				return tqh_payments_error( 'capture_amount' );
			}
			$body['amount_to_capture'] = $amount;
		}
		$response = tqh_payments_stripe_request( $config, 'POST', '/v1/payment_intents/' . rawurlencode( $id ) . '/' . $operation, $body, $key );
	}
	return is_wp_error( $response ) ? $response : tqh_payments_stripe_fact( $response, $config );
}
