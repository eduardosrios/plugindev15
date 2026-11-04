<?php
/**
 * Authorize.net Accept Hosted, reporting and transaction lifecycle adapter.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sends one authenticated classic JSON v1 request.
 *
 * @since 1.0.0
 * @param array  $config Private account configuration.
 * @param string $request Exact classic API request name.
 * @param array  $payload Operation fields excluding authentication.
 * @return array|WP_Error Provider object or safe failure.
 */
function tqh_payments_authorize_net_request( array $config, string $request, array $payload ) {
	$payload  = array_merge(
		array(
			'merchantAuthentication' => array(
				'name'           => $config['api_login_id'],
				'transactionKey' => $config['transaction_key'],
			),
		),
		$payload
	);
	$response = tqh_payments_http( 'authorize_net', $config, 'POST', '/xml/v1/request.api', array( $request => $payload ) );
	if ( is_wp_error( $response ) ) {
		return $response;
	}
	$transaction = $response['transactionResponse'] ?? array();
	if ( ! is_array( $transaction ) ) {
		return tqh_payments_error( 'response', 'createTransactionRequest' === $request, 502 );
	}
	if ( 'createTransactionRequest' === $request ) {
		if ( '4' === ( $transaction['responseCode'] ?? '' ) ) {
			return tqh_payments_error( 'review', true, 503 );
		}
		$errors = $transaction['errors']['error'] ?? $transaction['errors'] ?? array();
		if ( ! is_array( $errors ) ) {
			return tqh_payments_error( 'response', true, 502 );
		}
		$errors = isset( $errors['errorCode'] ) ? array( $errors ) : $errors;
		foreach ( $errors as $transaction_error ) {
			if ( is_array( $transaction_error ) && '11' === ( $transaction_error['errorCode'] ?? '' ) ) {
				return tqh_payments_error( 'duplicate_reconcile', true, 503 );
			}
		}
	}
	if ( 'Ok' !== ( $response['messages']['resultCode'] ?? '' ) ) {
		$unknown = 'createTransactionRequest' === $request && ! in_array( $transaction['responseCode'] ?? '', array( '2', '3' ), true );
		return tqh_payments_error( 'provider', $unknown, $unknown ? 503 : 422 );
	}
	return $response;
}

/**
 * Reads a current transaction through the authenticated reporting API.
 *
 * @since 1.0.0
 * @param array  $config Private account settings.
 * @param string $id Stored transaction ID.
 * @return array|WP_Error Current transaction details.
 */
function tqh_payments_authorize_net_details( array $config, string $id ) {
	if ( ! preg_match( '/^[0-9]{1,32}$/D', $id ) ) {
		return tqh_payments_error( 'object' );
	}
	$response = tqh_payments_authorize_net_request( $config, 'getTransactionDetailsRequest', array( 'transId' => $id ) );
	return is_wp_error( $response ) ? $response : ( is_array( $response['transaction'] ?? null ) ? $response['transaction'] : tqh_payments_error( 'response', false, 502 ) );
}

/**
 * Normalizes current Authorize.net settlement and authorization facts.
 *
 * @since 1.0.0
 * @param array $transaction Current reporting response.
 * @param array $config Private merchant configuration.
 * @return array|WP_Error Correlatable payment/refund facts or malformed response.
 */
function tqh_payments_authorize_net_fact( array $transaction, array $config ) {
	$states          = array(
		'authorizedPendingCapture'   => 'authorized',
		'capturedPendingSettlement'  => 'captured',
		'settledSuccessfully'        => 'captured',
		'refundPendingSettlement'    => 'refund_pending',
		'refundSettledSuccessfully'  => 'refunded',
		'voided'                     => 'released',
		'expired'                    => 'released',
		'declined'                   => 'failed',
		'generalError'               => 'failed',
		'failedReview'               => 'failed',
		'underReview'                => 'review',
		'FDSPendingReview'           => 'review',
		'FDSAuthorizedPendingReview' => 'review',
		'couldNotVoid'               => 'unknown',
		'communicationError'         => 'unknown',
		'settlementError'            => 'unknown',
	);
	$provider_status = $transaction['transactionStatus'] ?? '';
	if ( ! isset( $states[ $provider_status ] ) || ! is_string( $transaction['transId'] ?? null ) ) {
		return tqh_payments_error( 'response', true, 502 );
	}
	$currency = $transaction['currencyCode'] ?? $config['currency'];
	if ( $currency !== $config['currency'] ) {
		return tqh_payments_error( 'currency' );
	}
	$is_refund = str_starts_with( $provider_status, 'refund' );
	$value     = in_array( $states[ $provider_status ], array( 'captured', 'refund_pending', 'refunded' ), true ) ? ( $transaction['settleAmount'] ?? $transaction['authAmount'] ?? null ) : ( $transaction['authAmount'] ?? null );
	$amount    = tqh_payments_minor( $value, $currency, 'authorize_net' );
	if ( is_wp_error( $amount ) ) {
		return $amount;
	}
	$submitted = $transaction['submitTimeUTC'] ?? null;
	$expires   = is_string( $submitted ) ? strtotime( $submitted . ' +30 days' ) : false;
	return tqh_payments_result(
		'authorize_net',
		$config,
		array(
			'object_id'                => $transaction['transId'],
			'object_type'              => $is_refund ? 'refund' : 'payment',
			'parent_id'                => $transaction['refTransId'] ?? '',
			'reference'                => $transaction['order']['invoiceNumber'] ?? '',
			'currency'                 => $currency,
			'amount'                   => $amount,
			'status'                   => $states[ $provider_status ],
			'provider_status'          => $provider_status,
			'authorization_expires_at' => false === $expires ? null : gmdate( 'c', $expires ),
			'capabilities'             => array(
				'refund'          => 'settledSuccessfully' === $provider_status,
				'void'            => in_array( $provider_status, array( 'authorizedPendingCapture', 'capturedPendingSettlement' ), true ),
				'partial_capture' => 'authorizedPendingCapture' === $provider_status,
			),
		)
	);
}

/**
 * Executes hosted initiation or a supported stored Authorize.net transaction.
 *
 * @since 1.0.0
 * @param string $operation Validated operation.
 * @param array  $context Persisted local operation and stored provider IDs.
 * @param array  $config Private merchant configuration.
 * @return array|WP_Error Hosted form instruction or authenticated current facts.
 */
function tqh_payments_authorize_net( string $operation, array $context, array $config ) {
	if ( isset( $context['currency'] ) && $config['currency'] !== $context['currency'] ) {
		return tqh_payments_error( 'currency' );
	}
	if ( 'checkout' === $operation ) {
		$merchant = tqh_payments_authorize_net_request( $config, 'getMerchantDetailsRequest', array() );
		if ( is_wp_error( $merchant ) ) {
			return $merchant;
		}
		if ( ! is_array( $merchant['currencies'] ?? null ) || ! in_array( $context['currency'], $merchant['currencies'], true ) || ( 'live' === $config['environment'] && true === ( $merchant['isTestMode'] ?? false ) ) ) {
			return tqh_payments_error( 'merchant_currency' );
		}
		$transaction                                     = array(
			'transactionType'     => 'authorize' === $context['intent'] ? 'authOnlyTransaction' : 'authCaptureTransaction',
			'amount'              => tqh_payments_money( $context['currency'], $context['amount'], 'authorize_net' ),
			'currencyCode'        => $context['currency'],
			'order'               => array( 'invoiceNumber' => $context['reference'] ),
			'transactionSettings' => array(
				'setting' => array(
					array(
						'settingName'  => 'duplicateWindow',
						'settingValue' => '28800',
					),
				),
			),
		);
		$transaction['transactionSettings']['setting'][] = array(
			'settingName'  => 'allowPartialAuth',
			'settingValue' => 'false',
		);
		$settings                                        = array(
			array(
				'settingName'  => 'hostedPaymentReturnOptions',
				'settingValue' => wp_json_encode(
					array(
						'showReceipt' => true,
						'url'         => $context['return_url'],
						'cancelUrl'   => $context['cancel_url'],
					)
				),
			),
			array(
				'settingName'  => 'hostedPaymentPaymentOptions',
				'settingValue' => wp_json_encode(
					array(
						'cardCodeRequired' => true,
						'showCreditCard'   => true,
						'showBankAccount'  => false,
					)
				),
			),
			array(
				'settingName'  => 'hostedPaymentCustomerOptions',
				'settingValue' => wp_json_encode( array( 'addPaymentProfile' => false ) ),
			),
		);
		$response                                        = tqh_payments_authorize_net_request(
			$config,
			'getHostedPaymentPageRequest',
			array(
				'refId'                 => $context['reference'],
				'transactionRequest'    => $transaction,
				'hostedPaymentSettings' => array( 'setting' => $settings ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( ! is_string( $response['token'] ?? null ) || '' === $response['token'] ) {
			return tqh_payments_error( 'response', false, 502 );
		}
		return tqh_payments_result(
			'authorize_net',
			$config,
			array(
				'object_id'           => $context['reference'],
				'object_type'         => 'session',
				'reference'           => $context['reference'],
				'currency'            => $context['currency'],
				'amount'              => $context['amount'],
				'status'              => 'checkout_pending',
				'provider_status'     => 'hosted_token',
				'form_action'         => 'sandbox' === $config['environment'] ? 'https://test.authorize.net/payment/payment' : 'https://accept.authorize.net/payment/payment',
				'form_fields'         => array( 'token' => $response['token'] ),
				'checkout_expires_at' => gmdate( 'c', time() + 900 ),
			)
		);
	}
	$current = tqh_payments_authorize_net_details( $config, $context['object_id'] );
	if ( is_wp_error( $current ) ) {
		return $current;
	}
	$fact = tqh_payments_authorize_net_fact( $current, $config );
	if ( is_wp_error( $fact ) || 'retrieve' === $operation ) {
		return $fact;
	}
	$transaction = array( 'refTransId' => $context['object_id'] );
	if ( 'cancel' === $operation && true === $fact['capabilities']['void'] ) {
		$transaction['transactionType'] = 'voidTransaction';
	} elseif ( 'capture' === $operation && 'authorized' === $fact['status'] && $context['amount'] <= $fact['amount'] ) {
		$transaction['transactionType'] = 'priorAuthCaptureTransaction';
		$transaction['amount']          = tqh_payments_money( $context['currency'], $context['amount'], 'authorize_net' );
	} elseif ( 'refund' === $operation && true === $fact['capabilities']['refund'] && $context['amount'] <= $fact['amount'] ) {
		$masked = $current['payment']['creditCard']['cardNumber'] ?? '';
		if ( ! is_string( $masked ) || ! preg_match( '/([0-9]{4})$/D', $masked, $last_four ) ) {
			return tqh_payments_error( 'masked_card' );
		}
		$transaction['transactionType'] = 'refundTransaction';
		$transaction['amount']          = tqh_payments_money( $context['currency'], $context['amount'], 'authorize_net' );
		$transaction['payment']         = array(
			'creditCard' => array(
				'cardNumber'     => $last_four[1],
				'expirationDate' => 'XXXX',
			),
		);
	} else {
		return tqh_payments_error( 'operation_state' );
	}
	$response = tqh_payments_authorize_net_request(
		$config,
		'createTransactionRequest',
		array(
			'refId'              => $context['reference'],
			'transactionRequest' => $transaction,
		)
	);
	if ( is_wp_error( $response ) ) {
		return $response;
	}
	$transaction_response = $response['transactionResponse'] ?? array();
	if ( '4' === (string) ( $transaction_response['responseCode'] ?? '' ) ) {
		return tqh_payments_error( 'review', false, 409 );
	}
	$id = $transaction_response['transId'] ?? null;
	if ( '1' !== (string) ( $transaction_response['responseCode'] ?? '' ) || ! is_string( $id ) || ! preg_match( '/^[0-9]{1,32}$/D', $id ) || '0' === $id ) {
		return tqh_payments_error( 'provider', false, 422 );
	}
	$updated = tqh_payments_authorize_net_details( $config, $id );
	if ( is_wp_error( $updated ) ) {
		return tqh_payments_error( 'reconcile', true, 503 );
	}
	return tqh_payments_authorize_net_fact( $updated, $config );
}
