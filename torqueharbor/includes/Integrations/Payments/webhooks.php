<?php
/**
 * Raw-byte webhook authentication and retriable domain-consumer handoff.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Installs the domain's durable receipt and reconciliation consumer.
 *
 * @since 1.0.0
 * @param callable $handler Verified event consumer returning accepted=true only after persistence.
 */
function tqh_payments_set_event_handler( callable $handler ): void {
	$GLOBALS['tqh_payments_event_handler'] = $handler;
}

/**
 * Registers signed provider POST routes, without exposing money commands.
 *
 * @since 1.0.0
 */
function tqh_payments_register_routes(): void {
	register_rest_route(
		'torqueharbor/v1',
		'/payments/(?P<provider>stripe|paypal|authorize_net|square)/webhook',
		array(
			'methods'             => 'POST',
			'callback'            => 'tqh_payments_webhook',
			'permission_callback' => '__return_true',
		)
	);
}

/**
 * Verifies provider authenticity before interpreting any monetary facts.
 *
 * @since 1.0.0
 * @param string          $provider Selected adapter.
 * @param WP_REST_Request $request Original request including raw bytes.
 * @param array           $config Private account settings.
 * @param array           $event Parsed original JSON for PayPal verification postback only.
 * @return true|WP_Error Verified authenticity or a safe rejection.
 */
function tqh_payments_verify_event( string $provider, WP_REST_Request $request, array $config, array $event ) {
	$raw = $request->get_body();
	if ( 'stripe' === $provider ) {
		$timestamp  = '';
		$signatures = array();
		foreach ( explode( ',', $request->get_header( 'stripe-signature' ) ) as $part ) {
			$pair = explode( '=', trim( $part ), 2 );
			if ( 2 !== count( $pair ) ) {
				continue;
			}
			if ( 't' === $pair[0] && preg_match( '/^[0-9]{1,12}$/D', $pair[1] ) ) {
				$timestamp = $pair[1];
			}
			if ( 'v1' === $pair[0] && preg_match( '/^[a-fA-F0-9]{64}$/D', $pair[1] ) ) {
				$signatures[] = strtolower( $pair[1] );
			}
		}
		if ( '' !== $timestamp && 300 >= abs( time() - (int) $timestamp ) ) {
			$expected = hash_hmac( 'sha256', $timestamp . '.' . $raw, $config['webhook_secret'] );
			foreach ( $signatures as $signature ) {
				if ( hash_equals( $expected, $signature ) ) {
					return true;
				}
			}
		}
	} elseif ( 'authorize_net' === $provider ) {
		$header = $request->get_header( 'x-anet-signature' );
		$key    = hex2bin( $config['signature_key'] );
		if ( false !== $key && preg_match( '/^(?:sha512|512)=([a-fA-F0-9]{128})$/Di', $header, $token_match ) && hash_equals( hash_hmac( 'sha512', $raw, $key ), strtolower( $token_match[1] ) ) ) {
			return true;
		}
	} elseif ( 'square' === $provider ) {
		$url      = rest_url( 'torqueharbor/v1/payments/square/webhook' );
		$expected = tqh_payments_base64( hash_hmac( 'sha256', $url . $raw, $config['signature_key'], true ) );
		if ( is_wp_error( $expected ) ) {
			return $expected;
		}
		if ( hash_equals( $expected, $request->get_header( 'x-square-hmacsha256-signature' ) ) ) {
			return true;
		}
	} elseif ( 'paypal' === $provider ) {
		$body = array(
			'webhook_id'    => $config['webhook_id'],
			'webhook_event' => $event,
		);
		foreach ( array(
			'auth_algo'         => 'paypal-auth-algo',
			'cert_url'          => 'paypal-cert-url',
			'transmission_id'   => 'paypal-transmission-id',
			'transmission_sig'  => 'paypal-transmission-sig',
			'transmission_time' => 'paypal-transmission-time',
		) as $key => $header ) {
			$value = $request->get_header( $header );
			if ( '' === $value || 4096 < strlen( $value ) || preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
				return tqh_payments_error( 'signature', false, 401 );
			}
			$body[ $key ] = $value;
		}
		$response = tqh_payments_paypal_request( $config, 'POST', '/v1/notifications/verify-webhook-signature', $body );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( 'SUCCESS' === ( $response['verification_status'] ?? '' ) ) {
			return true;
		}
	}
	return tqh_payments_error( 'signature', false, 401 );
}

/**
 * Extracts a bounded provider event identity and current-state lookup target.
 *
 * @since 1.0.0
 * @param string $provider Selected adapter.
 * @param array  $event Authenticated event body.
 * @param array  $config Private account settings.
 * @return array|WP_Error Verified identity and supported lookup, or mismatch.
 */
function tqh_payments_event_target( string $provider, array $event, array $config ) {
	$id          = $event['id'] ?? '';
	$type        = $event['event_type'] ?? $event['type'] ?? '';
	$object_id   = '';
	$object_type = '';
	if ( 'stripe' === $provider ) {
		if ( '2026-09-30.endive' !== ( $event['api_version'] ?? '' ) ) {
			return tqh_payments_error( 'webhook_version' );
		}
		if ( ! isset( $event['livemode'] ) || ! is_bool( $event['livemode'] ) || ( 'live' === $config['environment'] ) !== $event['livemode'] || ( isset( $event['account'] ) && $event['account'] !== $config['account_id'] ) ) {
			return tqh_payments_error( 'account' );
		}
		$provider_object = $event['data']['object'] ?? array();
		$types           = array(
			'payment_intent'   => 'payment',
			'checkout.session' => 'session',
			'refund'           => 'refund',
		);
		$object_type     = $types[ $provider_object['object'] ?? '' ] ?? '';
		$object_id       = $provider_object['id'] ?? '';
	} elseif ( 'paypal' === $provider ) {
		$provider_object = $event['resource'] ?? array();
		$types           = array(
			'capture'        => 'capture',
			'refund'         => 'refund',
			'authorization'  => 'authorization',
			'checkout-order' => 'order',
			'order'          => 'order',
		);
		$object_type     = $types[ $event['resource_type'] ?? '' ] ?? '';
		$object_id       = $provider_object['id'] ?? '';
	} elseif ( 'authorize_net' === $provider ) {
		$id   = $event['notificationId'] ?? '';
		$type = $event['eventType'] ?? '';
		if ( ( $event['webhookId'] ?? '' ) !== $config['webhook_id'] ) {
			return tqh_payments_error( 'webhook' );
		}
		if ( 'transaction' === ( $event['payload']['entityName'] ?? '' ) ) {
			$object_id   = $event['payload']['id'] ?? '';
			$object_type = 'payment';
		}
	} else {
		$id = $event['event_id'] ?? '';
		if ( ( $event['merchant_id'] ?? '' ) !== $config['merchant_id'] ) {
			return tqh_payments_error( 'account' );
		}
		foreach ( array( 'payment', 'refund' ) as $candidate ) {
			if ( isset( $event['data']['object'][ $candidate ]['id'] ) ) {
				$object_id   = $event['data']['object'][ $candidate ]['id'];
				$object_type = $candidate;
			}
		}
	}
	if ( ! is_string( $id ) || ! preg_match( '/^[A-Za-z0-9_.:-]{1,160}$/D', $id ) || ! is_string( $type ) || ! preg_match( '/^[A-Za-z0-9_.-]{1,160}$/D', $type ) || ! is_string( $object_id ) || ( '' !== $object_id && ! preg_match( '/^[A-Za-z0-9_-]{1,128}$/D', $object_id ) ) ) {
		return tqh_payments_error( 'event', false, 400 );
	}
	return array(
		'event_id'    => $id,
		'event_type'  => $type,
		'object_id'   => $object_id,
		'object_type' => $object_type,
	);
}

/**
 * Hands verified current facts to the durable domain consumer or retries safely.
 *
 * @since 1.0.0
 * @param WP_REST_Request $request Signed provider request.
 * @return WP_REST_Response|WP_Error Durable acceptance or explicit retriable/rejected failure.
 */
function tqh_payments_webhook( WP_REST_Request $request ) {
	$handler = $GLOBALS['tqh_payments_event_handler'] ?? null;
	if ( ! is_callable( $handler ) ) {
		return tqh_payments_error( 'consumer_unavailable', false, 503 );
	}
	$provider = $request->get_param( 'provider' );
	if ( ! is_string( $provider ) || ! in_array( $provider, array( 'stripe', 'paypal', 'authorize_net', 'square' ), true ) || 1048576 < strlen( $request->get_body() ) ) {
		return tqh_payments_error( 'event', false, 400 );
	}
	$config = tqh_payments_config( $provider, true );
	if ( is_wp_error( $config ) ) {
		return $config;
	}
	$event = json_decode( $request->get_body(), true );
	if ( ! is_array( $event ) || JSON_ERROR_NONE !== json_last_error() ) {
		return tqh_payments_error( 'event', false, 400 );
	}
	try {
		$verified = tqh_payments_verify_event( $provider, $request, $config, $event );
		if ( is_wp_error( $verified ) ) {
			return $verified;
		}
		$target = tqh_payments_event_target( $provider, $event, $config );
	} catch ( Throwable $error ) {
		return tqh_payments_error( 'event_shape', false, 400 );
	}
	if ( is_wp_error( $target ) ) {
		return $target;
	}
	$receipt = array_merge(
		$target,
		array(
			'provider'      => $provider,
			'environment'   => $config['environment'],
			'account_scope' => tqh_payments_scope( $provider, $config ),
			'fact'          => null,
		)
	);
	if ( '' !== $target['object_type'] && '' !== $target['object_id'] ) {
		$fact = tqh_payments_execute(
			$provider,
			'retrieve',
			array_merge(
				$target,
				array(
					'environment'   => $config['environment'],
					'account_scope' => $receipt['account_scope'],
				)
			)
		);
		if ( is_wp_error( $fact ) ) {
			return $fact;
		}
		$receipt['fact'] = $fact;
	}
	try {
		$result = $handler( $receipt );
	} catch ( Throwable $error ) {
		return tqh_payments_error( 'consumer_failure', true, 503 );
	}
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	if ( ! is_array( $result ) || true !== ( $result['accepted'] ?? false ) ) {
		return tqh_payments_error( 'receipt_unconfirmed', true, 503 );
	}
	return new WP_REST_Response( array( 'accepted' => true ), 200 );
}
