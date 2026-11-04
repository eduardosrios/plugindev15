<?php
/**
 * Fixed Mailchimp audience contact protocol with minimal consented data.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Applies only a previously guarded add/update or archive operation.
 *
 * @since 1.0.0
 * @param array  $config Complete enabled private account.
 * @param string $prefix Validated API-key server suffix.
 * @param array  $claim Guarded current contact and desired state.
 * @return array Actual provider acceptance or explicit failure/uncertainty.
 */
function tqh_mailchimp_transport( array $config, string $prefix, array $claim ): array {
	$removing = 'remove' === $claim['desired'];
	$url      = 'https://' . $prefix . '.api.mailchimp.com/3.0/lists/' . rawurlencode( $config['audience_id'] ) . '/members/' . $claim['member_hash'];
	$args     = array(
		'method'              => $removing ? 'DELETE' : 'PUT',
		'timeout'             => 20,
		'redirection'         => 0,
		'sslverify'           => true,
		'reject_unsafe_urls'  => true,
		'limit_response_size' => 32768,
		'headers'             => array(
			'Authorization' => 'Bearer ' . $config['api_key'],
			'Content-Type'  => 'application/json',
		),
	);
	if ( ! $removing ) {
		$args['body'] = wp_json_encode(
			array(
				'email_address' => $claim['email'],
				'status_if_new' => 'pending',
			)
		);
	}
	try {
		$response = wp_remote_request( $url, $args );
	} catch ( Throwable $error ) {
		return array(
			'state'     => 'uncertain',
			'reason'    => 'mailchimp_acceptance_unconfirmed',
			'retryable' => false,
		);
	}
	if ( is_wp_error( $response ) ) {
		return array(
			'state'     => 'uncertain',
			'reason'    => 'mailchimp_acceptance_unconfirmed',
			'retryable' => false,
		);
	}
	$code = wp_remote_retrieve_response_code( $response );
	if ( $removing && 204 === $code ) {
		return array(
			'state'           => 'accepted',
			'reason'          => 'contact_archived',
			'retryable'       => false,
			'provider_status' => 'archived',
		);
	}
	$body = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( ! $removing && 200 === $code && is_array( $body ) && ( $body['id'] ?? null ) === $claim['member_hash'] && ( $body['list_id'] ?? null ) === $config['audience_id'] && in_array( $body['status'] ?? null, array( 'pending', 'subscribed', 'unsubscribed', 'cleaned', 'transactional' ), true ) ) {
		return array(
			'state'           => 'accepted',
			'reason'          => 'contact_state_recorded',
			'retryable'       => false,
			'provider_status' => $body['status'],
		);
	}
	if ( 429 === $code ) {
		return array(
			'state'     => 'failed',
			'reason'    => 'mailchimp_rate_limited',
			'retryable' => true,
		);
	}
	if ( 400 <= $code && 500 > $code && ! in_array( $code, array( 408, 409 ), true ) ) {
		return array(
			'state'     => 'failed',
			'reason'    => 'mailchimp_rejected',
			'retryable' => false,
		);
	}
	return array(
		'state'     => 'uncertain',
		'reason'    => 'mailchimp_acceptance_unconfirmed',
		'retryable' => false,
	);
}
