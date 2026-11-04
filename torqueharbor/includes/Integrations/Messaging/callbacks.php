<?php
/**
 * Authenticated direct-provider callbacks with durable replay and destination binding.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Parses form bytes without losing duplicate keys or PHP-normalized signature names.
 *
 * @since 1.0.0
 * @param string $body Exact bounded form body.
 * @return array|WP_Error Exact decoded scalar parameters.
 */
function tqh_messaging_form( string $body ) {
	$params = array();
	foreach ( explode( '&', $body ) as $part ) {
		$pair = explode( '=', $part, 2 );
		$key  = urldecode( $pair[0] );
		if ( ! preg_match( '/^[A-Za-z0-9_.:-]{1,100}$/D', $key ) || isset( $params[ $key ] ) || 100 <= count( $params ) ) {
			return tqh_messaging_error( 'callback_format' ); }
		$params[ $key ] = urldecode( $pair[1] ?? '' );
	}
	return $params;
}

/**
 * Verifies exact sorted Twilio form bytes against the configured canonical URL.
 *
 * @since 1.0.0
 * @param array  $params Every received scalar POST parameter, including future additions.
 * @param string $url Exact installation-generated callback URL.
 * @param string $signature Actual X-Twilio-Signature header.
 * @param string $secret Current account Auth Token.
 * @return bool Whether HMAC-SHA1 matches in constant time.
 */
function tqh_messaging_verify_twilio( array $params, string $url, string $signature, string $secret ): bool {
	ksort( $params, SORT_STRING );
	$material = $url;
	foreach ( $params as $key => $value ) {
		if ( ! is_string( $value ) ) {
			return false;
		} $material .= $key . $value; }
	return hash_equals( tqh_messaging_base64( hash_hmac( 'sha1', $material, $secret, true ) ), $signature );
}

/**
 * Verifies Vonage's selected SHA-256 HMAC signed scalar callback protocol.
 *
 * @since 1.0.0
 * @param array  $params Actual decoded provider parameters including sig/timestamp.
 * @param string $secret Installation-owned signature secret.
 * @return bool Whether the fresh signed message authenticates.
 */
function tqh_messaging_verify_vonage( array $params, string $secret ): bool {
	$signature = $params['sig'] ?? '';
	if ( ! is_string( $signature ) || ! preg_match( '/^[a-fA-F0-9]{64}$/D', $signature ) || ! is_string( $params['timestamp'] ?? null ) || ! preg_match( '/^[0-9]{10,11}$/D', $params['timestamp'] ) || (int) $params['timestamp'] > time() + 300 || (int) $params['timestamp'] < time() - DAY_IN_SECONDS ) {
		return false; }
	unset( $params['sig'] );
	ksort( $params, SORT_STRING );
	$material = '';
	foreach ( $params as $key => $value ) {
		if ( ! is_scalar( $value ) ) {
			return false;
		} $material .= '&' . $key . '=' . str_replace( array( '&', '=' ), '_', (string) $value ); }
	return hash_equals( strtolower( hash_hmac( 'sha256', $material, $secret ) ), strtolower( $signature ) );
}

/**
 * Builds a bounded authenticated delivery status fact.
 *
 * @since 1.0.0
 * @param string $provider Actual provider.
 * @param array  $config Actual private account.
 * @param mixed  $message_id Actual provider message identity.
 * @param mixed  $state Actual provider delivery state.
 * @param mixed  $destination Optional. Actual provider recipient identity.
 * @param mixed  $sender Optional. Actual sender identity from the signed callback.
 * @param mixed  $event_id Canonical provider event identity.
 * @return array|WP_Error Safe fact to correlate under the guard.
 */
function tqh_messaging_status_fact( string $provider, array $config, $message_id, $state, $destination, $sender, $event_id ) {
	if ( ! is_string( $state ) || ! is_string( $event_id ) || 1024 < strlen( $event_id ) || ( null !== $destination && ! is_string( $destination ) ) || ( null !== $sender && ! is_string( $sender ) ) || ! tqh_messaging_is_id( $message_id ) || ! in_array( $state, array( 'accepted', 'queued', 'submitted', 'buffered', 'sent', 'failed', 'undelivered', 'rejected', 'expired', 'delivered', 'read', 'unknown' ), true ) ) {
		return tqh_messaging_error( 'callback_state' ); }
	return array(
		'provider'    => $provider,
		'account'     => tqh_messaging_account( $provider, $config ),
		'kind'        => 'status',
		'state'       => $state,
		'message_id'  => $message_id,
		'destination' => null === $destination ? null : hash( 'sha256', $destination ),
		'sender'      => null === $sender ? null : hash( 'sha256', $sender ),
		'event_id'    => $event_id,
	);
}

/**
 * Verifies actual callback authentication and normalizes only supported channel facts.
 *
 * @since 1.0.0
 * @param string $provider Fixed provider ID.
 * @param array  $config Current private verification setup, even when Off.
 * @param string $body Exact bounded request body.
 * @param array  $headers Lowercase trusted header values.
 * @param int    $binding_id Optional. Actual attempt reference from the signed Twilio URL. Default zero.
 * @return array|WP_Error Verified facts, with no durable effect yet.
 */
function tqh_messaging_verify_callback( string $provider, array $config, string $body, array $headers, int $binding_id = 0 ) {
	if ( 65536 < strlen( $body ) || '' === $body ) {
		return tqh_messaging_error( 'callback_size' ); }
	if ( in_array( $provider, array( 'twilio', 'vonage' ), true ) ) {
		$params = str_contains( $headers['content-type'] ?? '', 'application/json' ) ? json_decode( $body, true ) : tqh_messaging_form( $body );
		if ( ! is_array( $params ) || 100 < count( $params ) ) {
			return tqh_messaging_error( 'callback_format' ); }
		foreach ( $params as $key => $value ) {
			if ( ! is_string( $key ) || ! is_scalar( $value ) ) {
				return tqh_messaging_error( 'callback_format' ); }
			$params[ $key ] = (string) $value;
		}
		if ( 'twilio' === $provider ) {
			$url = rest_url( 'torqueharbor/v1/messaging/twilio' );
			if ( 0 < $binding_id ) {
				$url = add_query_arg( 'tqh_attempt', $binding_id, $url ); }
			if ( ! tqh_messaging_verify_twilio( $params, $url, $headers['x-twilio-signature'] ?? '', $config['auth_token'] ) || ( $params['AccountSid'] ?? null ) !== $config['account_sid'] ) {
				return tqh_messaging_error( 'callback_signature', 403 ); }
			$id    = $params['MessageSid'] ?? '';
			$state = $params['MessageStatus'] ?? '';
			$fact  = tqh_messaging_status_fact( $provider, $config, $id, $state, $params['To'] ?? null, $params['From'] ?? null, $id . '|' . $state . '|' . ( $params['ErrorCode'] ?? '' ) );
		} else {
			if ( ! tqh_messaging_verify_vonage( $params, $config['signature_secret'] ) || ( $params['api-key'] ?? null ) !== $config['api_key'] || ! preg_match( '/^[1-9][0-9]{6,14}$/D', $params['msisdn'] ?? '' ) ) {
				return tqh_messaging_error( 'callback_signature', 403 ); }
			$id    = $params['messageId'] ?? '';
			$state = $params['status'] ?? '';
			$fact  = tqh_messaging_status_fact( $provider, $config, $id, $state, '+' . $params['msisdn'], isset( $params['to'] ) ? ltrim( $params['to'], '+' ) : null, $id . '|' . $state . '|' . $params['timestamp'] . '|' . ( $params['nonce'] ?? '' ) );
		}
		if ( is_wp_error( $fact ) ) {
			return $fact; }
		if ( 'vonage' === $provider && preg_match( '/^tqh([1-9][0-9]{0,17})$/D', $params['client-ref'] ?? '', $matches ) ) {
			$binding_id = (int) $matches[1]; }
		$fact['binding_id'] = $binding_id;
		return array( $fact );
	}
	$data = json_decode( $body, true );
	if ( ! is_array( $data ) ) {
		return tqh_messaging_error( 'callback_format' ); }
	$account = tqh_messaging_account( $provider, $config );
	if ( 'telegram' === $provider ) {
		$chat = $data['message']['chat']['id'] ?? $data['channel_post']['chat']['id'] ?? null;
		if ( ! is_int( $chat ) || ! hash_equals( $config['webhook_secret'], $headers['x-telegram-bot-api-secret-token'] ?? '' ) || ! is_int( $data['update_id'] ?? null ) || 0 > $data['update_id'] || (string) $chat !== $config['chat_id'] ) {
			return tqh_messaging_error( 'callback_signature', 403 ); }
		return array(
			array(
				'provider' => $provider,
				'account'  => $account,
				'kind'     => 'update',
				'state'    => 'received',
				'event_id' => 'update:' . $data['update_id'],
			),
		);
	}
	$expected = 'sha256=' . hash_hmac( 'sha256', $body, $config['app_secret'] );
	if ( ! hash_equals( $expected, $headers['x-hub-signature-256'] ?? '' ) || 'whatsapp_business_account' !== ( $data['object'] ?? '' ) || ! is_array( $data['entry'] ?? null ) || 10 < count( $data['entry'] ) ) {
		return tqh_messaging_error( 'callback_signature', 403 ); }
	$facts = array();
	foreach ( $data['entry'] as $entry ) {
		if ( ( $entry['id'] ?? null ) !== $config['business_id'] || ! is_array( $entry['changes'] ?? null ) || 20 < count( $entry['changes'] ) ) {
			return tqh_messaging_error( 'callback_account', 403 ); }
		foreach ( $entry['changes'] as $change ) {
			$value = $change['value'] ?? array();
			if ( 'messages' !== ( $change['field'] ?? null ) || ( $value['metadata']['phone_number_id'] ?? null ) !== $config['phone_id'] ) {
				return tqh_messaging_error( 'callback_account', 403 ); }
			if ( ! is_array( $value ) || ! is_array( $value['statuses'] ?? array() ) || ! is_array( $value['messages'] ?? array() ) || 32 < count( $value['statuses'] ?? array() ) || 32 < count( $value['messages'] ?? array() ) ) {
				return tqh_messaging_error( 'callback_format' ); }
			foreach ( $value['statuses'] ?? array() as $status ) {
				if ( ! is_array( $status ) || ! is_string( $status['id'] ?? null ) || ! is_string( $status['status'] ?? null ) || ! is_string( $status['timestamp'] ?? null ) ) {
					return tqh_messaging_error( 'callback_format' ); }
				$fact = tqh_messaging_status_fact( 'whatsapp', $config, $status['id'] ?? '', $status['status'] ?? '', $status['recipient_id'] ?? null, null, ( $status['id'] ?? '' ) . '|' . ( $status['status'] ?? '' ) . '|' . ( $status['timestamp'] ?? '' ) );
				if ( is_wp_error( $fact ) ) {
					return $fact; }
				$facts[] = $fact;
			}
			foreach ( $value['messages'] ?? array() as $message ) {
				if ( ! is_array( $message ) || ! is_string( $message['from'] ?? null ) ) {
					return tqh_messaging_error( 'callback_format' ); }
				$from = '+' . $message['from'];
				if ( ! tqh_messaging_is_id( $message['id'] ?? null ) || ! is_string( $message['timestamp'] ?? null ) || ! preg_match( '/^[0-9]{10,11}$/D', $message['timestamp'] ) || (int) $message['timestamp'] > time() + 300 ) {
					return tqh_messaging_error( 'callback_format' ); }
				$facts[] = array(
					'provider'  => 'whatsapp',
					'account'   => $account,
					'kind'      => tqh_messaging_is_phone( $from ) ? 'inbound' : 'update',
					'state'     => 'received',
					'event_id'  => 'inbound:' . $message['id'],
					'from'      => $from,
					'timestamp' => (int) $message['timestamp'],
				);
			}
			if ( 32 < count( $facts ) ) {
				return tqh_messaging_error( 'callback_size' ); }
		}
	}
	return $facts;
}

/**
 * Serves verified Meta subscription challenge as exact plain text, not JSON.
 *
 * @since 1.0.0
 * @param bool             $served Existing response handling state.
 * @param WP_HTTP_Response $result Actual REST response.
 * @param WP_REST_Request  $request Actual request.
 * @param WP_REST_Server   $server Actual REST server.
 * @return bool Whether the exact challenge has been served.
 */
function tqh_messaging_serve_challenge( bool $served, WP_HTTP_Response $result, WP_REST_Request $request, WP_REST_Server $server ): bool {
	$data = $result->get_data();
	if ( '/torqueharbor/v1/messaging/whatsapp' === $request->get_route() && 200 === $result->get_status() && is_array( $data ) && isset( $data['tqh_challenge'] ) ) {
		$server->send_header( 'Content-Type', 'text/plain; charset=UTF-8' );
		echo esc_html( $data['tqh_challenge'] );
		return true;
	}
	return $served;
}

/**
 * Registers actual public callbacks whose authentication precedes guarded persistence.
 *
 * @since 1.0.0
 */
function tqh_messaging_register_routes(): void {
	foreach ( array( 'twilio', 'vonage', 'whatsapp', 'telegram' ) as $provider ) {
		register_rest_route(
			'torqueharbor/v1',
			'/messaging/' . $provider,
			array(
				'methods'             => 'whatsapp' === $provider ? array( 'GET', 'POST' ) : 'POST',
				'permission_callback' => '__return_true',
				'callback'            => static function ( WP_REST_Request $request ) use ( $provider ) {
					$config = tqh_messaging_config( $provider, true );
					if ( is_wp_error( $config ) ) {
						return tqh_messaging_error( 'callback_setup', 503 ); }
					if ( 'GET' === $request->get_method() ) {
						$query = $request->get_query_params();
						$mode = $query['hub.mode'] ?? $query['hub_mode'] ?? '';
						$token = $query['hub.verify_token'] ?? $query['hub_verify_token'] ?? '';
						$challenge = $query['hub.challenge'] ?? $query['hub_challenge'] ?? '';
						return 'subscribe' === $mode && is_string( $token ) && hash_equals( $config['verify_token'], $token ) && is_string( $challenge ) && preg_match( '/^[A-Za-z0-9_-]{1,200}$/D', $challenge ) ? new WP_REST_Response( array( 'tqh_challenge' => $challenge ), 200 ) : tqh_messaging_error( 'callback_signature', 403 );
					}
					$headers = array();
					foreach ( array( 'content-type', 'x-twilio-signature', 'x-hub-signature-256', 'x-telegram-bot-api-secret-token' ) as $name ) {
						$headers[ $name ] = $request->get_header( $name ); }
					$query = $request->get_query_params();
					$attempt = $query['tqh_attempt'] ?? '';
					if ( '' !== $attempt && ( 'twilio' !== $provider || ! is_string( $attempt ) || ! preg_match( '/^[1-9][0-9]{0,17}$/D', $attempt ) ) ) {
						return tqh_messaging_error( 'callback_format' ); }
					$facts = tqh_messaging_verify_callback( $provider, $config, $request->get_body(), $headers, '' === $attempt ? 0 : (int) $attempt );
					if ( is_wp_error( $facts ) ) {
						return $facts; }
					$result = TQH_Messaging::tqh_receive( $facts, 'whatsapp' === $provider && ! empty( $config['enabled'] ) && ! empty( $config['auto_reply'] ) );
					return is_wp_error( $result ) ? tqh_messaging_error( 'callback_reconciliation', 503 ) : new WP_REST_Response( array( 'received' => true ), 200 );
				},
			)
		);
	}
}
