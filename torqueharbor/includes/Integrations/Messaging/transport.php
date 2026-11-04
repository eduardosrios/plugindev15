<?php
/**
 * Direct fixed-endpoint SMS, template WhatsApp and Telegram staff transports.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Encodes authentication with WordPress's bundled cryptographic serialization API.
 *
 * @since 1.0.0
 * @param string $bytes Exact private authentication bytes.
 * @return string Padded RFC4648 value.
 */
function tqh_messaging_base64( string $bytes ): string {
	if ( ! class_exists( 'ParagonIE_Sodium_Compat' ) ) {
		require_once ABSPATH . WPINC . '/sodium_compat/autoload.php'; }
	return ParagonIE_Sodium_Compat::bin2base64( $bytes, ParagonIE_Sodium_Compat::BASE64_VARIANT_ORIGINAL );
}

/**
 * Produces an account identity without storing tokens or credentials in records.
 *
 * @since 1.0.0
 * @param string $provider Fixed provider ID.
 * @param array  $config Private actual account.
 * @return string Stable account/sender scope fingerprint.
 */
function tqh_messaging_account( string $provider, array $config ): string {
	$identity = match ( $provider ) {
		'twilio' => $config['account_sid'],
		'vonage' => $config['api_key'],
		'whatsapp' => $config['business_id'] . '|' . $config['phone_id'],
		'telegram' => strstr( $config['bot_token'], ':', true ) . '|' . $config['chat_id'],
	};
	return hash( 'sha256', $provider . '|' . $identity );
}

/**
 * Returns only safe transport facts, never the message body or credentials.
 *
 * @since 1.0.0
 * @param string $provider Actual provider.
 * @param string $state accepted, failed or uncertain.
 * @param string $reason Safe reason identifier.
 * @param bool   $retryable Optional. Known transient rejection. Default false.
 * @param array  $ids Optional. Actual provider acceptance IDs. Default empty.
 * @return array Typed provider outcome; acceptance is not delivery.
 */
function tqh_messaging_outcome( string $provider, string $state, string $reason, bool $retryable = false, array $ids = array() ): array {
	return array(
		'provider'    => $provider,
		'state'       => $state,
		'reason'      => $reason,
		'retryable'   => $retryable,
		'message_ids' => $ids,
		'message_id'  => $ids[0] ?? '',
	);
}

/**
 * Checks a bounded provider message identifier.
 *
 * @since 1.0.0
 * @param mixed $id Candidate provider ID.
 * @return bool Whether it is safe to correlate privately.
 */
function tqh_messaging_is_id( $id ): bool {
	return is_string( $id ) && 1 === preg_match( '/^[A-Za-z0-9_.:+\/=-]{1,256}$/D', $id );
}

/**
 * Builds a precise direct-provider request from validated trusted current content.
 *
 * @since 1.0.0
 * @param array $message Actual current channel message.
 * @param array $config Validated enabled account.
 * @param int   $binding_id Optional. Actual durable attempt reference. Default zero.
 * @return array Fixed URL and actual WordPress HTTP arguments.
 */
function tqh_messaging_request( array $message, array $config, int $binding_id = 0 ): array {
	$provider = $message['provider'];
	$args     = array(
		'timeout'             => 20,
		'redirection'         => 0,
		'sslverify'           => true,
		'limit_response_size' => 65536,
		'headers'             => array(),
	);
	$callback = rest_url( 'torqueharbor/v1/messaging/' . $provider );
	if ( 'twilio' === $provider ) {
		$url                              = 'https://api.twilio.com/2010-04-01/Accounts/' . $config['account_sid'] . '/Messages.json';
		$args['headers']['Authorization'] = 'Basic ' . tqh_messaging_base64( $config['account_sid'] . ':' . $config['auth_token'] );
		$args['body']                     = array(
			'To'             => $message['to'],
			'From'           => $config['from'],
			'Body'           => $message['text'],
			'StatusCallback' => 0 < $binding_id ? add_query_arg( 'tqh_attempt', $binding_id, $callback ) : $callback,
		);
	} elseif ( 'vonage' === $provider ) {
		$url                              = 'https://rest.nexmo.com/sms/json';
		$args['headers']['Authorization'] = 'Basic ' . tqh_messaging_base64( $config['api_key'] . ':' . $config['api_secret'] );
		$args['body']                     = array(
			'from'              => ltrim( $config['from'], '+' ),
			'to'                => substr( $message['to'], 1 ),
			'text'              => $message['text'],
			'type'              => 'unicode',
			'status-report-req' => 'true',
			'client-ref'        => 'tqh' . $binding_id,
		);
		if ( 100 >= strlen( $callback ) ) {
			$args['body']['callback'] = $callback; }
	} elseif ( 'whatsapp' === $provider ) {
		$url                              = 'https://graph.facebook.com/' . $config['api_version'] . '/' . $config['phone_id'] . '/messages';
		$args['headers']['Authorization'] = 'Bearer ' . $config['access_token'];
		$body                             = array(
			'messaging_product' => 'whatsapp',
			'recipient_type'    => 'individual',
			'to'                => substr( $message['to'], 1 ),
		);
		if ( isset( $message['auto_reply_id'] ) ) {
			$body['type'] = 'text';
			$body['text'] = array(
				'preview_url' => false,
				'body'        => $message['text'],
			);
		} else {
			$parameters = array();
			foreach ( $message['parameters'] as $text ) {
				$parameters[] = array(
					'type' => 'text',
					'text' => $text,
				); }
			$body['type']     = 'template';
			$body['template'] = array(
				'name'     => $config[ $message['template_kind'] . '_template' ],
				'language' => array( 'code' => $config['language'] ),
			);
			if ( $parameters ) {
				$body['template']['components'] = array(
					array(
						'type'       => 'body',
						'parameters' => $parameters,
					),
				); }
		}
		$args['body']                    = wp_json_encode( $body );
		$args['headers']['Content-Type'] = 'application/json';
	} else {
		$url                             = 'https://api.telegram.org/bot' . $config['bot_token'] . '/sendMessage';
		$args['headers']['Content-Type'] = 'application/json';
		$args['body']                    = wp_json_encode(
			array(
				'chat_id'              => $config['chat_id'],
				'text'                 => $message['text'],
				'link_preview_options' => array( 'is_disabled' => true ),
				'protect_content'      => true,
			)
		);
	}
	return array(
		'url'  => $url,
		'args' => $args,
	);
}

/**
 * Interprets actual provider acceptance without guessing handset delivery.
 *
 * @since 1.0.0
 * @param string         $provider Actual selected provider.
 * @param array          $config Current validated account.
 * @param array          $message Current destination/content.
 * @param array|WP_Error $response Actual bounded WordPress HTTP result.
 * @return array Known acceptance/rejection or explicit uncertainty.
 */
function tqh_messaging_response( string $provider, array $config, array $message, $response ): array {
	if ( is_wp_error( $response ) ) {
		return tqh_messaging_outcome( $provider, 'uncertain', 'acceptance_unconfirmed' ); }
	$code = wp_remote_retrieve_response_code( $response );
	$body = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( 400 <= $code && 500 > $code && ! in_array( $code, array( 408, 409 ), true ) ) {
		return tqh_messaging_outcome( $provider, 'failed', 'provider_rejected', 429 === $code ); }
	if ( 200 > $code || 300 <= $code || ! is_array( $body ) ) {
		return tqh_messaging_outcome( $provider, 'uncertain', 'acceptance_unconfirmed' ); }
	$ids = array();
	if ( 'twilio' === $provider && 201 === $code && ( $body['account_sid'] ?? null ) === $config['account_sid'] && ( $body['to'] ?? null ) === $message['to'] && ( $body['from'] ?? null ) === $config['from'] && is_string( $body['sid'] ?? null ) && preg_match( '/^SM[0-9a-fA-F]{32}$/D', $body['sid'] ) ) {
		$ids[] = $body['sid'];
	} elseif ( 'vonage' === $provider && is_array( $body['messages'] ?? null ) && $body['messages'] && 10 >= count( $body['messages'] ) ) {
		$rejected  = 0;
		$retryable = true;
		$unknown   = false;
		foreach ( $body['messages'] as $part ) {
			if ( ! is_array( $part ) ) {
				$unknown = true;
				continue; }
			if ( '0' === ( $part['status'] ?? null ) ) {
				if ( ! tqh_messaging_is_id( $part['message-id'] ?? null ) || ( $part['to'] ?? null ) !== substr( $message['to'], 1 ) ) {
					$unknown = true;
					continue; }
				$ids[] = $part['message-id'];
			} elseif ( ! is_string( $part['status'] ?? null ) || '5' === $part['status'] ) {
				$unknown = true;
			} else {
				++$rejected;
				$retryable = $retryable && '1' === $part['status'];
			}
		}
		if ( $unknown || ( $rejected && $ids ) ) {
			return tqh_messaging_outcome( $provider, 'uncertain', $ids ? 'partial_acceptance' : 'acceptance_unconfirmed', false, $ids ); }
		if ( $rejected ) {
			return tqh_messaging_outcome( $provider, 'failed', 'provider_rejected', $retryable ); }
	} elseif ( 'whatsapp' === $provider && tqh_messaging_is_id( $body['messages'][0]['id'] ?? null ) && ( $body['messaging_product'] ?? null ) === 'whatsapp' && ( $body['contacts'][0]['input'] ?? null ) === substr( $message['to'], 1 ) ) {
		$ids[] = $body['messages'][0]['id'];
	} elseif ( 'telegram' === $provider && true === ( $body['ok'] ?? null ) && is_int( $body['result']['message_id'] ?? null ) && 0 < $body['result']['message_id'] && is_int( $body['result']['chat']['id'] ?? null ) && (string) $body['result']['chat']['id'] === $config['chat_id'] ) {
		$ids[] = (string) $body['result']['message_id'];
	}
	if ( 'whatsapp' === $provider && $ids ) {
		$outcome   = tqh_messaging_outcome( $provider, 'accepted', 'provider_accepted', false, $ids );
		$recipient = $body['contacts'][0]['wa_id'] ?? substr( $message['to'], 1 );
		if ( ! is_string( $recipient ) || ! tqh_messaging_is_id( $recipient ) ) {
			return tqh_messaging_outcome( $provider, 'uncertain', 'recipient_unconfirmed', false, $ids ); }
		$outcome['recipient_id'] = $recipient;
		return $outcome; }
	return $ids ? tqh_messaging_outcome( $provider, 'accepted', 'provider_accepted', false, $ids ) : tqh_messaging_outcome( $provider, 'uncertain', 'acceptance_unconfirmed' );
}
